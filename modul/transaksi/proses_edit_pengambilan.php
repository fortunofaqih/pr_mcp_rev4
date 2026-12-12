<?php
session_start();
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $id_bon     = (int)($_POST['id_bon'] ?? 0);
    $id_log     = (int)($_POST['id_log'] ?? 0);
    $penerima   = mysqli_real_escape_string($koneksi, strtoupper($_POST['penerima']));
    $qty_input  = $_POST['qty_baru'] ?? null;
    $keperluan  = mysqli_real_escape_string($koneksi, strtoupper($_POST['keperluan']));
    $tgl_keluar = mysqli_real_escape_string($koneksi, $_POST['tgl_keluar']);
    $now        = date('H:i:s');

    mysqli_begin_transaction($koneksi);
    try {
        if (!is_numeric($qty_input) || !is_finite((float)$qty_input) || (float)$qty_input <= 0 || round((float)$qty_input, 4) != (float)$qty_input) {
            throw new Exception('Qty baru harus lebih dari nol dan maksimal 4 angka desimal.');
        }
        $qty_baru = (float)$qty_input;

        // Ambil qty lama dari database, bukan dari hidden input form.
        $q_bon_lama = mysqli_query($koneksi, "SELECT id_mobil, plat_nomor, qty_keluar, id_barang FROM bon_permintaan WHERE id_bon = '$id_bon' AND id_log = '$id_log' FOR UPDATE");
        if (!$q_bon_lama || mysqli_num_rows($q_bon_lama) !== 1) {
            throw new Exception('Data bon pengambilan tidak ditemukan atau tidak sesuai.');
        }
        $bon_lama = mysqli_fetch_assoc($q_bon_lama);
        $qty_lama = (float)$bon_lama['qty_keluar'];

        // Pastikan log stok benar-benar milik bon yang sedang diedit.
        $sql_barang = mysqli_query($koneksi, "SELECT id_barang FROM tr_stok_log WHERE id_log = '$id_log' FOR UPDATE");
        $db_barang = $sql_barang ? mysqli_fetch_assoc($sql_barang) : null;
        $id_barang = (int)($db_barang['id_barang'] ?? 0);
        if (!$id_barang || $id_barang !== (int)$bon_lama['id_barang']) {
            throw new Exception('Data Barang Tidak Ditemukan atau tidak sesuai dengan bon!');
        }

        // Pertahankan identitas kendaraan jika plat historis tidak diubah.
        if (!isset($_POST['plat_nomor']) || !is_string($_POST['plat_nomor'])) {
            throw new Exception('Unit kendaraan tidak terkirim. Silakan pilih ulang unit atau UMUM.');
        }
        $plat_input = strtoupper(trim($_POST['plat_nomor']));
        $plat_nomor = mysqli_real_escape_string($koneksi, $plat_input);
        $id_mobil_sql = 'NULL';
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
        $q_stok = mysqli_query($koneksi, "SELECT stok_akhir FROM master_barang WHERE id_barang='$id_barang' FOR UPDATE");
        $res_cek = $q_stok ? mysqli_fetch_assoc($q_stok) : null;
        if (!$res_cek) throw new Exception('Master barang tidak ditemukan.');
        $stok_tersedia_real = round((float)$res_cek['stok_akhir'] + $qty_lama, 4);
        if ($qty_baru > $stok_tersedia_real) {
            throw new Exception('Gagal! Stok tidak cukup. Maksimal yang bisa diambil: ' . $stok_tersedia_real);
        }

        // 3. UPDATE MASTER_BARANG (Logika Netralisasi)
        $final_stok = round($stok_tersedia_real - $qty_baru, 4);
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
        $info_plat    = ($plat_nomor != '') ? " [UNIT: $plat_nomor]" : '';
        $ket_baru     = "EDIT PENGAMBILAN: $penerima ($keperluan)$info_plat";
        $tgl_log_baru = $tgl_keluar . ' ' . $now;
        $u3 = mysqli_query($koneksi, "UPDATE tr_stok_log SET
                            qty        = '$qty_baru',
                            keterangan = '$ket_baru',
                            tgl_log    = '$tgl_log_baru'
                            WHERE id_log = '$id_log'");

        if (!$u1 || !$u2 || !$u3) {
            throw new Exception('Gagal update database. Periksa query.');
        }
        if (!mysqli_commit($koneksi)) throw new Exception('Gagal menyimpan perubahan.');
        echo "<script>alert('Berhasil Koreksi Data!'); window.location='pengambilan.php';</script>";
    } catch (Throwable $e) {
        mysqli_rollback($koneksi);
        echo "<script>alert(" . json_encode($e->getMessage(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) . "); window.location='pengambilan.php';</script>";
    }
}
