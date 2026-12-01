<?php
session_start();
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $id_bon     = (int)$_POST['id_bon'];
    $id_log     = (int)$_POST['id_log'];
    $penerima   = strtoupper(mysqli_real_escape_string($koneksi, $_POST['penerima']));
    $qty_baru   = (float)$_POST['qty_baru'];
    $qty_lama   = (float)$_POST['qty_lama'];
    $keperluan  = strtoupper(mysqli_real_escape_string($koneksi, $_POST['keperluan']));
    $tgl_keluar = $_POST['tgl_keluar'];
    $now        = date('H:i:s');

    // 1. Ambil ID Barang berdasarkan ID Log (lebih akurat)
    $sql_barang = mysqli_query($koneksi, "SELECT id_barang FROM tr_stok_log WHERE id_log = '$id_log'");
    $db_barang  = mysqli_fetch_array($sql_barang);
    $id_barang  = $db_barang['id_barang'];

    if(!$id_barang) {
        echo "<script>alert('Data Barang Tidak Ditemukan!'); window.location='pengambilan.php';</script>";
        exit;
    }

    mysqli_begin_transaction($koneksi);

    try {
        // Validasi relasi kendaraan sebelum mengubah stok.
        if (!isset($_POST['plat_nomor']) || !is_string($_POST['plat_nomor'])) {
            throw new Exception('Unit kendaraan tidak terkirim. Silakan pilih ulang unit atau UMUM.');
        }
        $plat_input = strtoupper(trim($_POST['plat_nomor']));
        $plat_nomor = mysqli_real_escape_string($koneksi, $plat_input);
        $id_mobil_sql = 'NULL';

        // Baca relasi lama agar identitas kendaraan tetap dipertahankan
        // jika plat historis tidak diubah saat mengedit transaksi.
        $q_bon_lama = mysqli_query($koneksi, "SELECT id_mobil, plat_nomor FROM bon_permintaan WHERE id_bon = '$id_bon' AND id_log = '$id_log' FOR UPDATE");
        if (!$q_bon_lama || mysqli_num_rows($q_bon_lama) !== 1) {
            throw new Exception('Data bon pengambilan tidak ditemukan atau tidak sesuai.');
        }
        $bon_lama = mysqli_fetch_assoc($q_bon_lama);

        if ($plat_input !== '') {
            if ((int)$bon_lama['id_mobil'] > 0 && $plat_input === strtoupper(trim((string)$bon_lama['plat_nomor']))) {
                $id_lama = (int)$bon_lama['id_mobil'];
                $q_mobil = mysqli_query($koneksi, "SELECT id_mobil FROM master_mobil WHERE id_mobil = $id_lama LIMIT 2");
            } else {
                $q_mobil = mysqli_query($koneksi, "SELECT id_mobil FROM master_mobil WHERE plat_nomor = '$plat_nomor' AND status_aktif = 'AKTIF' LIMIT 2");
            }
            if (!$q_mobil || mysqli_num_rows($q_mobil) !== 1) {
                throw new Exception('Unit kendaraan tidak ditemukan atau tidak unik. Silakan pilih ulang unit.');
            }
            $mobil = mysqli_fetch_assoc($q_mobil);
            $id_mobil_sql = (string)(int)$mobil['id_mobil'];
            if ((int)$id_mobil_sql <= 0) {
                throw new Exception('ID kendaraan tidak valid.');
            }
        }

        // 2. CEK STOK DI GUDANG SAAT INI
        $res_cek = mysqli_fetch_array(mysqli_query($koneksi, "SELECT stok_akhir FROM master_barang WHERE id_barang='$id_barang' FOR UPDATE"));

        // RUMUS KRUSIAL: Sisa di Gudang + Barang yang mau diedit
        $stok_tersedia_real = $res_cek['stok_akhir'] + $qty_lama;

        // Validasi
        if($qty_baru > $stok_tersedia_real){
            throw new Exception("Gagal! Stok tidak cukup. Maksimal yang bisa diambil: " . $stok_tersedia_real);
        }

        // 3. UPDATE MASTER_BARANG (Logika Netralisasi)
        $final_stok = $stok_tersedia_real - $qty_baru;
        $u1 = mysqli_query($koneksi, "UPDATE master_barang SET stok_akhir = '$final_stok' WHERE id_barang = '$id_barang'");

        // 4. UPDATE bon_permintaan (Tabel Transaksi)
        $u2 = mysqli_query($koneksi, "UPDATE bon_permintaan SET
                                qty_keluar  = '$qty_baru',
                                penerima    = '$penerima',
                                keperluan   = '$keperluan',
                                plat_nomor  = '$plat_nomor',
                                id_mobil    = $id_mobil_sql,
                                tgl_keluar  = '$tgl_keluar'
                                WHERE id_bon = '$id_bon'");

        // 5. UPDATE tr_stok_log (Tabel Kartu Stok)
        $info_plat    = ($plat_nomor != "") ? " [UNIT: $plat_nomor]" : "";
        $ket_baru     = "EDIT PENGAMBILAN: $penerima ($keperluan)$info_plat";
        $tgl_log_baru = $tgl_keluar . ' ' . $now;

        $u3 = mysqli_query($koneksi, "UPDATE tr_stok_log SET
                            qty        = '$qty_baru',
                            keterangan = '$ket_baru',
                            tgl_log    = '$tgl_log_baru'
                            WHERE id_log = '$id_log'");

        if(!$u1 || !$u2 || !$u3) {
            throw new Exception("Gagal update database. Periksa query.");
        }

        mysqli_commit($koneksi);
        echo "<script>alert('Berhasil Koreksi Data!'); window.location='pengambilan.php';</script>";

    } catch (Exception $e) {
        mysqli_rollback($koneksi);
        echo "<script>alert(" . json_encode($e->getMessage(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . "); window.location='pengambilan.php';</script>";
    }
}
