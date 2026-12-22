<?php
// ============================================================
// proses_simpan_besar.php
// Simpan PR Besar (kategori_pr=BESAR) + draft PO
// Mendukung alur 2-3 approval manager + kolom ban
// + Upload file penawaran supplier (PDF, opsional, maks 5MB)
// + Menyimpan tanggal terakhir beli ban
// ============================================================
session_start();
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

if ($_SESSION['status'] != "login") { header("location:../../login.php?pesan=belum_login"); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("location:tambah_request_besar.php"); exit; }

// REVISI MATA UANG PRB: wajib ditetapkan di server, tidak hanya di browser.
$mata_uang = strtoupper(trim((string)($_POST['mata_uang'] ?? '')));
if (!in_array($mata_uang, ['IDR', 'USD'], true)) {
    header('location:tambah_request_besar.php?pesan=gagal_mata_uang');
    exit;
}

// ── 1. GENERATE NOMOR REQUEST ────────────────────────────────
$bulan_romawi = ['','I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'];
$bln    = (int)date('n');
$thn    = date('y');
$prefix = "PRB/" . $bulan_romawi[$bln] . "/" . $thn;
$cek_no = mysqli_query($koneksi, "SELECT no_request FROM tr_request WHERE no_request LIKE '$prefix/%' AND kategori_pr='BESAR' ORDER BY id_request DESC LIMIT 1");
$urut   = 1;
if (mysqli_num_rows($cek_no) > 0) {
    $last  = mysqli_fetch_array($cek_no);
    $parts = explode('/', $last['no_request']);
    $urut  = (int)end($parts) + 1;
}
$no_request = $prefix . '/' . str_pad($urut, 4, '0', STR_PAD_LEFT);

// ── 2. SANITASI HEADER PR ────────────────────────────────────
$tgl_request  = mysqli_real_escape_string($koneksi, $_POST['tgl_request']  ?? date('Y-m-d'));
$nama_pemesan = mysqli_real_escape_string($koneksi, strtoupper($_POST['nama_pemesan'] ?? ''));
$nama_pembeli = mysqli_real_escape_string($koneksi, strtoupper($_POST['nama_pembeli'] ?? ''));
$keterangan   = mysqli_real_escape_string($koneksi, strtoupper($_POST['keterangan']   ?? ''));
$created_by   = mysqli_real_escape_string($koneksi, $_SESSION['username']  ?? 'SYSTEM');

// ── 3. HANDLE UPLOAD FILE PENAWARAN (OPSIONAL) ───────────────
$nama_file_penawaran = NULL;

if (isset($_FILES['file_penawaran']) && $_FILES['file_penawaran']['error'] === UPLOAD_ERR_OK) {
    $file     = $_FILES['file_penawaran'];
    $ekstensi = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $ukuran   = $file['size'];

    // Validasi format — hanya PDF
    if ($ekstensi !== 'pdf') {
        header("location:tambah_request_besar.php?pesan=gagal_format");
        exit;
    }

    // Validasi ukuran — maks 5MB
    if ($ukuran > 5 * 1024 * 1024) {
        header("location:tambah_request_besar.php?pesan=gagal_ukuran");
        exit;
    }

    // Buat folder jika belum ada
    $folder = 'C:/uploads_pr/penawaran/';
    if (!is_dir($folder)) {
        mkdir($folder, 0755, true);
    }

    // Nama file unik: penawaran_PRB-I-25-0001_20250602_143022_ab12cd34.pdf
    $no_safe             = preg_replace('/[^A-Za-z0-9_-]/', '-', $no_request);
    $nama_file_penawaran = 'penawaran_' . $no_safe . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';

    if (!move_uploaded_file($file['tmp_name'], $folder . $nama_file_penawaran)) {
        // Gagal pindah file — lanjut simpan tanpa lampiran
        $nama_file_penawaran = NULL;
    }
}

// Siapkan value SQL untuk kolom file_penawaran
$file_penawaran_sql = $nama_file_penawaran
    ? "'" . mysqli_real_escape_string($koneksi, $nama_file_penawaran) . "'"
    : "NULL";

// ── 4. MULAI TRANSAKSI ───────────────────────────────────────
mysqli_begin_transaction($koneksi);
try {
    require_once __DIR__ . "/prb_input_common.php";
    [$jenis_prb,$metode_bayar_prb,$nominal_dp_prb] = prbInput($_POST);
    $dp_sql = $nominal_dp_prb === null ? "NULL" : $nominal_dp_prb;

    // INSERT header tr_request
    $sql_header = "INSERT INTO tr_request
        (no_request, tgl_request, nama_pemesan, nama_pembeli,
         status_request, kategori_pr, status_approval,
         approve1_by, approve1_at, approve2_by, approve2_at,
         approve3_by, approve3_at, need_approve3, approve3_target,
         keterangan, file_penawaran, created_by, jenis_prb, metode_bayar_prb, nominal_dp_prb)
        VALUES
        ('$no_request','$tgl_request','$nama_pemesan','$nama_pembeli',
         'PENDING','BESAR','MENUNGGU APPROVAL',
         NULL, NULL, NULL, NULL,
         NULL, NULL, 0, NULL,
         '$keterangan', $file_penawaran_sql, '$created_by', '$jenis_prb', '$metode_bayar_prb', $dp_sql)";

    if (!mysqli_query($koneksi, $sql_header)) {
        throw new Exception("Gagal simpan header: " . mysqli_error($koneksi));
    }
    $id_request = mysqli_insert_id($koneksi);

    // ── 5. SIMPAN DETAIL ITEM ────────────────────────────────
    $id_barang_arr   = $_POST['id_barang']          ?? [];
    $nama_arr        = $_POST['nama_barang_manual'] ?? [];
    $kategori_arr    = $_POST['kategori_request']   ?? [];
    $kwalifikasi_arr = $_POST['kwalifikasi']        ?? [];
    $id_mobil_arr    = $_POST['id_mobil']           ?? [];
    $tipe_arr        = $_POST['tipe_request']       ?? [];
    $jumlah_arr      = $_POST['jumlah']             ?? [];
    $satuan_arr      = $_POST['satuan']             ?? [];
    $harga_arr       = $_POST['harga']              ?? [];
    $ket_item_arr    = $_POST['keterangan_item']    ?? [];
    // is_ban_val: hidden field yang selalu ada (0 atau 1)
    $is_ban_arr      = $_POST['is_ban_val']         ?? [];
    // TAMBAHAN: ambil tanggal terakhir beli ban
    $tgl_terakhir_beli_arr = $_POST['tgl_terakhir_beli_ban'] ?? [];

    $subtotal_total = 0;
    for ($i = 0; $i < count($id_barang_arr); $i++) {
        $id_barang   = (int)($id_barang_arr[$i]   ?? 0);
        $nama_manual = mysqli_real_escape_string($koneksi, strtoupper($nama_arr[$i]        ?? ''));
        $kategori    = mysqli_real_escape_string($koneksi, strtoupper($kategori_arr[$i]    ?? ''));
        $kwalifikasi = mysqli_real_escape_string($koneksi, strtoupper($kwalifikasi_arr[$i] ?? ''));
        $id_mobil    = (int)($id_mobil_arr[$i]    ?? 0);
        $tipe        = mysqli_real_escape_string($koneksi, strtoupper($tipe_arr[$i]        ?? 'LANGSUNG'));
        $jumlah      = (float)($jumlah_arr[$i]    ?? 0);
        $satuan      = mysqli_real_escape_string($koneksi, strtoupper($satuan_arr[$i]      ?? ''));
        $harga       = (float)($harga_arr[$i]     ?? 0);
        $subtotal    = $jumlah * $harga;
        $ket_item_raw = strtoupper((string)($ket_item_arr[$i] ?? ''));
        if ($mata_uang === 'USD' && !preg_match('/(?:^|\r?\n)USD(?:\r?\n|$)/i', $ket_item_raw)) {
            // Pastikan report lama yang membaca kolom keterangan tetap mendeteksi USD.
            $ket_item_raw = rtrim($ket_item_raw) . (trim($ket_item_raw) !== '' ? "\n" : '') . 'USD';
        }
        $ket_item    = mysqli_real_escape_string($koneksi, $ket_item_raw);
        // is_ban: 1 jika checkbox ban dicentang
        $is_ban      = (int)($is_ban_arr[$i] ?? 0) === 1 ? 1 : 0;
        // status_pasang: jika ban → BELUM_TERPASANG, jika bukan → NULL
        $status_pasang_sql = $is_ban ? "'BELUM_TERPASANG'" : "NULL";
        
        // TAMBAHAN: Ambil tanggal terakhir beli ban jika item adalah ban
        $tgl_terakhir_beli = NULL;
        if ($is_ban && isset($tgl_terakhir_beli_arr[$i]) && !empty($tgl_terakhir_beli_arr[$i])) {
            $tgl_terakhir_beli = mysqli_real_escape_string($koneksi, $tgl_terakhir_beli_arr[$i]);
            // Validasi format tanggal
            if (!strtotime($tgl_terakhir_beli)) {
                throw new Exception("Format tanggal terakhir beli ban tidak valid untuk baris ke-" . ($i+1));
            }
        }
        $tgl_terakhir_beli_sql = $tgl_terakhir_beli ? "'$tgl_terakhir_beli'" : "NULL";

        if ($jumlah <= 0) continue;
        prbCheckJasa($jenis_prb,$tipe,$is_ban);

        // Auto-fill nama dari master jika kosong
        if ($id_barang > 0 && empty($nama_manual)) {
            $qn = mysqli_query($koneksi, "SELECT nama_barang FROM master_barang WHERE id_barang=$id_barang");
            if ($rn = mysqli_fetch_array($qn)) {
                $nama_manual = mysqli_real_escape_string($koneksi, strtoupper($rn['nama_barang']));
            }
        }

        // MODIFIKASI: Tambahkan kolom tgl_terakhir_beli pada INSERT
        $sql_detail = "INSERT INTO tr_request_detail
            (id_request, nama_barang_manual, id_barang, id_mobil,
             jumlah, satuan, harga_satuan_estimasi, subtotal_estimasi,
             kategori_barang, kwalifikasi, tipe_request, keterangan,
             status_item, is_ban, status_pasang, is_dibeli, tgl_terakhir_beli)
            VALUES
            ('$id_request','$nama_manual','$id_barang','$id_mobil',
             '$jumlah','$satuan','$harga','$subtotal',
             '$kategori','$kwalifikasi','$tipe','$ket_item',
             'PENDING', '$is_ban', $status_pasang_sql, 0, $tgl_terakhir_beli_sql)";

        if (!mysqli_query($koneksi, $sql_detail)) {
            throw new Exception("Gagal simpan detail: " . mysqli_error($koneksi));
        }
        $subtotal_total += $subtotal;
    }

    // ── 6. SIMPAN DRAFT PO ───────────────────────────────────
    $id_supplier = (int)($_POST['id_supplier']  ?? 0);
    $tgl_po      = mysqli_real_escape_string($koneksi, $_POST['tgl_po']     ?? date('Y-m-d'));
    $diskon      = (float)($_POST['diskon']     ?? 0);
    $ppn_persen  = (float)($_POST['ppn_persen'] ?? 0);
    $catatan_po  = mysqli_real_escape_string($koneksi, $_POST['catatan_po'] ?? '');

    $total_po    = $subtotal_total - $diskon;
    $ppn_nominal = $total_po * ($ppn_persen / 100);
    $grand_total = $total_po + $ppn_nominal;
    prbCheckTotal($grand_total,$nominal_dp_prb);

    // ── GENERATE NOMOR PO (RESET KE 1 SETIAP BULAN) ──────────
    // Format: MCP-0001/IX/26
    // 🔥 NOMOR AKAN RESET KE 1 SETIAP PERGANTIAN BULAN
    
    $bln_po  = (int)date('n', strtotime($tgl_po));
    $thn_po  = date('y', strtotime($tgl_po));
    $romawi_po = $bulan_romawi[$bln_po];
    $suffix_po = "/" . $romawi_po . "/" . $thn_po;
    
    // 🔥 CARI NOMOR URUT TERTINGGI UNTUK BULAN DAN TAHUN YANG SAMA
    // Contoh: jika sekarang Agustus 2026, cari pola 'MCP-%/VIII/26'
    $cek_po = mysqli_query($koneksi,
        "SELECT no_po FROM tr_purchase_order 
         WHERE no_po LIKE 'MCP-%/" . $romawi_po . "/" . $thn_po . "'
         ORDER BY id_po DESC LIMIT 1"
    );
    
    $urut_po = 1;
    if ($cek_po && mysqli_num_rows($cek_po) > 0) {
        $last_po = mysqli_fetch_array($cek_po);
        // Ekstrak nomor urut dari MCP-XXXX/IX/26
        // Contoh: MCP-0067/VIII/26 → ambil 0067
        preg_match('/MCP-(\d+)\/' . $romawi_po . '\/' . $thn_po . '/', $last_po['no_po'], $match_po);
        if (isset($match_po[1])) {
            $urut_po = (int)$match_po[1] + 1;
        } else {
            // Fallback: jika pattern tidak match, coba cara alternatif
            $parts_po = explode('/', $last_po['no_po']);
            if (isset($parts_po[0])) {
                $mcp_part = $parts_po[0]; // MCP-0067
                $num_part = explode('-', $mcp_part);
                if (isset($num_part[1])) {
                    $urut_po = (int)$num_part[1] + 1;
                }
            }
        }
    }
    
    // Format nomor urut dengan 4 digit (0001, 0002, dst)
    $no_po = "MCP-" . str_pad($urut_po, 4, '0', STR_PAD_LEFT) . $suffix_po;

    // PO status DRAFT saat simpan, berubah OPEN saat semua approval selesai
    $sql_po = "INSERT INTO tr_purchase_order
        (no_po, id_request, id_supplier, tgl_po,
         subtotal, diskon, total, ppn_persen, ppn_nominal, grand_total,
         catatan, prepared_by, approved_by, status_po, created_by)
        VALUES
        ('$no_po','$id_request','$id_supplier','$tgl_po',
         '$subtotal_total','$diskon','$total_po','$ppn_persen','$ppn_nominal','$grand_total',
         '$catatan_po','$nama_pembeli','','DRAFT','$created_by')";

    if (!mysqli_query($koneksi, $sql_po)) {
        throw new Exception("Gagal simpan PO: " . mysqli_error($koneksi));
    }

    // REVISI PRB: daftarkan antrean otorisasi pembayaran, tanpa mengubah approval PR/PO.
    // Insert masih dalam transaksi yang sama; bila gagal seluruh simpan PR/PO di-rollback.
    $sql_bayar = "INSERT INTO tr_prb_pembayaran
                 (id_request, total_tagihan, total_terbayar, status_bayar)
                 VALUES ($id_request, $grand_total, 0, 'MENUNGGU_VERIFIKASI')";
    if (!mysqli_query($koneksi, $sql_bayar)) {
        throw new Exception('Gagal membuat antrean verifikasi pembayaran PRB: ' . mysqli_error($koneksi));
    }

    mysqli_commit($koneksi);
    header("location:tambah_request_besar.php?pesan=berhasil_kirim");
    exit;

} catch (Exception $e) {
    mysqli_rollback($koneksi);

    // Hapus file yang sudah terlanjur diupload jika transaksi DB gagal
    if ($nama_file_penawaran) {
        $path_file = 'C:/uploads_pr/penawaran/' . $nama_file_penawaran;
        if (file_exists($path_file)) {
            unlink($path_file);
        }
    }

    error_log("proses_simpan_besar.php ERROR: " . $e->getMessage());
    header("location:tambah_request_besar.php?pesan=gagal");
    exit;
}