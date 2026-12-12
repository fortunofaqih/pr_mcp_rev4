<?php
session_start();
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

if ($_SESSION['status'] != "login") {
    header("location:../../login.php");
    exit;
}

$user_login = $_SESSION['nama'] ?? 'Unknown';

// ═══════════════════════════════════════════════════════════════
// PROSES: Keluar Stok Ban (dirombeng / dijual)
// ═══════════════════════════════════════════════════════════════
$pesan      = '';
$pesan_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aksi']) && $_POST['aksi'] === 'keluar_stok') {

    $nama_barang   = mysqli_real_escape_string($koneksi, trim($_POST['nama_barang']));
    $qty_keluar    = (float)  $_POST['qty_keluar'];
    $alasan_keluar = mysqli_real_escape_string($koneksi, trim($_POST['alasan_keluar']));
    $tgl_keluar    = mysqli_real_escape_string($koneksi, trim($_POST['tgl_keluar']));
    $keterangan    = mysqli_real_escape_string($koneksi, trim($_POST['keterangan'] ?? ''));

    // Validasi stok mencukupi untuk nama barang tsb
    $sql_cek_stok = "
        SELECT 
            COALESCE(SUM(CASE WHEN tipe_transaksi='MASUK'  THEN qty ELSE 0 END), 0) -
            COALESCE(SUM(CASE WHEN tipe_transaksi='KELUAR' THEN qty ELSE 0 END), 0) AS stok_nama
        FROM stok_ban_luar
        WHERE nama_barang = '$nama_barang'
    ";
    $res_cek   = mysqli_query($koneksi, $sql_cek_stok);
    $row_cek   = mysqli_fetch_assoc($res_cek);
    $stok_nama = $row_cek['stok_nama'] ?? 0;

    if ($qty_keluar <= 0) {
        $pesan      = 'Qty keluar harus lebih dari 0.';
        $pesan_type = 'danger';
    } elseif ($qty_keluar > $stok_nama) {
        $pesan      = "Stok <strong>$nama_barang</strong> tidak mencukupi. Stok tersedia: <strong>$stok_nama pcs</strong>.";
        $pesan_type = 'danger';
    } else {
        $sql_ins = "INSERT INTO stok_ban_luar
                        (no_request, nama_barang, qty, tipe_transaksi, alasan_keluar,
                         tgl_transaksi, input_oleh, keterangan)
                    VALUES
                        (NULL, '$nama_barang', $qty_keluar, 'KELUAR', '$alasan_keluar',
                         '$tgl_keluar', '$user_login', '$keterangan')";

        if (mysqli_query($koneksi, $sql_ins)) {
            $pesan      = "Pengurangan stok <strong>$nama_barang</strong> sejumlah <strong>$qty_keluar pcs</strong> berhasil dicatat.";
            $pesan_type = 'success';
        } else {
            $pesan      = 'Gagal menyimpan: ' . mysqli_error($koneksi);
            $pesan_type = 'danger';
        }
    }
}

// ═══════════════════════════════════════════════════════════════
// FILTER TANGGAL
// ═══════════════════════════════════════════════════════════════
$filter_dari  = $_GET['dari']  ?? date('Y-m-01');
$filter_sampai = $_GET['sampai'] ?? date('Y-m-d');
$filter_tipe   = $_GET['tipe']   ?? '';

function banReportValidDate($value) {
    if (!is_string($value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value && $value !== '0000-00-00';
}
if (!banReportValidDate($filter_dari)) $filter_dari = date('Y-m-01');
if (!banReportValidDate($filter_sampai)) $filter_sampai = date('Y-m-d');
if (!in_array($filter_tipe, ['', 'MASUK', 'KELUAR'], true)) $filter_tipe = '';
$where_tgl = "WHERE s.tgl_transaksi BETWEEN '$filter_dari' AND '$filter_sampai'";
$where_tipe = $filter_tipe ? " AND s.tipe_transaksi = '$filter_tipe'" : '';

// ═══════════════════════════════════════════════════════════════
// QUERY LAPORAN LOG - dengan info dari tabel pembelian
// ═══════════════════════════════════════════════════════════════
$sql_log = "
    SELECT s.*, m.plat_nomor AS plat_mobil, m.driver_tetap,
           m.jenis_kendaraan, m.merk_tipe,
           CASE WHEN r.id_request IS NOT NULL THEN d.id_detail END AS detail_terkait,
           CASE WHEN r.id_request IS NOT NULL THEN d.tgl_terakhir_beli END AS tgl_terakhir_beli,
           CASE WHEN r.id_request IS NOT NULL THEN d.status_pasang END AS status_pasang,
           CASE WHEN r.id_request IS NOT NULL THEN d.tgl_pasang END AS tgl_pasang,
           p.id_pembelian AS realisasi_id,
           p.tgl_beli_barang AS tgl_beli_aktual,
           COALESCE(NULLIF(TRIM(p.supplier), ''), ms.nama_supplier) AS supplier_terakhir
    FROM stok_ban_luar s
    LEFT JOIN pembelian legacy ON s.tipe_transaksi='MASUK'
        AND s.id_detail IS NULL AND legacy.id_pembelian=s.id_pembelian
        AND legacy.no_request COLLATE utf8mb4_general_ci = s.no_request COLLATE utf8mb4_general_ci
        AND (COALESCE(s.id_mobil,0)=0 OR legacy.id_mobil=s.id_mobil)
    LEFT JOIN tr_request_detail d ON s.tipe_transaksi='MASUK' AND d.is_ban=1
        AND d.id_detail=COALESCE(s.id_detail,legacy.id_request_detail)
        AND (COALESCE(s.id_mobil,0)=0 OR d.id_mobil=s.id_mobil)
    LEFT JOIN tr_request r ON r.id_request=d.id_request
        AND (s.no_request IS NULL OR r.no_request COLLATE utf8mb4_general_ci = s.no_request COLLATE utf8mb4_general_ci)
    LEFT JOIN pembelian p ON p.id_pembelian=(
        SELECT px.id_pembelian FROM pembelian px
        WHERE px.id_request_detail=d.id_detail AND px.id_request=r.id_request
        ORDER BY px.id_pembelian DESC LIMIT 1
    )
    LEFT JOIN tr_purchase_order po ON po.id_po=(
        SELECT pp.id_po FROM tr_purchase_order pp
        WHERE pp.id_request=r.id_request AND pp.status_po<>'BATAL'
        ORDER BY pp.id_po DESC LIMIT 1
    )
    LEFT JOIN master_supplier ms ON ms.id_supplier=po.id_supplier
    LEFT JOIN master_mobil m ON m.id_mobil=s.id_mobil
    $where_tgl $where_tipe
    ORDER BY s.tgl_transaksi DESC, s.id_stok DESC
";
$res_log  = mysqli_query($koneksi, $sql_log);
$list_log = [];
while ($row = mysqli_fetch_assoc($res_log)) {
    $list_log[] = $row;
}
mysqli_free_result($res_log);

// ═══════════════════════════════════════════════════════════════
// STATISTIK STOK KESELURUHAN (tidak terpengaruh filter tanggal)
// ═══════════════════════════════════════════════════════════════
$sql_stat = "
    SELECT
        COALESCE(SUM(CASE WHEN tipe_transaksi='MASUK'  THEN qty ELSE 0 END), 0) AS total_masuk,
        COALESCE(SUM(CASE WHEN tipe_transaksi='KELUAR' THEN qty ELSE 0 END), 0) AS total_keluar
    FROM stok_ban_luar
";
$res_stat    = mysqli_query($koneksi, $sql_stat);
$row_stat    = mysqli_fetch_assoc($res_stat);
$total_masuk  = $row_stat['total_masuk']  ?? 0;
$total_keluar = $row_stat['total_keluar'] ?? 0;
$stok_akhir   = $total_masuk - $total_keluar;

// ═══════════════════════════════════════════════════════════════
// REKAP STOK PER NAMA BARANG - dengan info dari tabel pembelian
// ═══════════════════════════════════════════════════════════════
$sql_per_nama = "
    SELECT
        s.nama_barang,
        COALESCE(SUM(CASE WHEN s.tipe_transaksi='MASUK'  THEN s.qty ELSE 0 END), 0) AS s_masuk,
        COALESCE(SUM(CASE WHEN s.tipe_transaksi='KELUAR' THEN s.qty ELSE 0 END), 0) AS s_keluar,
        COALESCE(SUM(CASE WHEN s.tipe_transaksi='MASUK'  THEN s.qty ELSE 0 END), 0) -
        COALESCE(SUM(CASE WHEN s.tipe_transaksi='KELUAR' THEN s.qty ELSE 0 END), 0) AS s_akhir
    FROM stok_ban_luar s
    GROUP BY s.nama_barang
    ORDER BY s.nama_barang ASC
";
$res_per_nama  = mysqli_query($koneksi, $sql_per_nama);
$list_per_nama = [];
while ($r = mysqli_fetch_assoc($res_per_nama)) {
    $list_per_nama[] = $r;
}
mysqli_free_result($res_per_nama);

// Fungsi helper untuk styling tanggal
function getTglClass($tgl) {
    if (empty($tgl)) return 'tgl-badge';
    $diff_days = (strtotime(date('Y-m-d')) - strtotime($tgl)) / (60 * 60 * 24);
    if ($diff_days > 180) {
        return 'tgl-badge danger';
    } elseif ($diff_days > 90) {
        return 'tgl-badge warning';
    }
    return 'tgl-badge';
}

function getTglLabel($tgl) {
    if (empty($tgl)) return '';
    $diff_days = (strtotime(date('Y-m-d')) - strtotime($tgl)) / (60 * 60 * 24);
    if ($diff_days > 180) {
        return '<span class="badge bg-danger ms-1" style="font-size:0.55rem;">LAMA</span>';
    } elseif ($diff_days > 90) {
        return '<span class="badge bg-warning text-dark ms-1" style="font-size:0.55rem;">>3BLN</span>';
    }
    return '';
}

// Estimasi umur ban: tanggal pemasangan baru dikurangi tanggal beli ban lama.
function hitungUmurBan($tgl_tb, $tgl_pasang, $status_pasang) {
    if (!banReportValidDate($tgl_tb)) return ['hari'=>'Belum ada riwayat', 'warna'=>'text-muted'];
    if ($status_pasang !== 'TERPASANG') return ['hari'=>'Belum pasang', 'warna'=>'text-muted'];
    if (!banReportValidDate($tgl_pasang) || $tgl_pasang < $tgl_tb || $tgl_pasang > date('Y-m-d'))
        return ['hari'=>'Periksa tanggal', 'warna'=>'text-danger'];
    $days = (new DateTimeImmutable($tgl_tb))->diff(new DateTimeImmutable($tgl_pasang))->days;
    return ['hari'=>$days . ' hari', 'warna'=>''];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Stok Ban Luar - MCP System</title>
    <link rel="icon" type="image/png" href="/pr_mcp/assets/img/logo_mcp.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.4/css/dataTables.bootstrap5.min.css">
    <style>
        :root { --mcp-blue: #0000FF; }
        body { background-color: #f0f2f5; font-family: 'Segoe UI', sans-serif; }
        .navbar-mcp { background: var(--mcp-blue); }

        .stat-card {
            border: none; border-radius: 14px;
            box-shadow: 0 4px 18px rgba(0,0,0,0.09);
            transition: transform 0.25s; overflow: hidden; position: relative;
        }
        .stat-card:hover { transform: translateY(-4px); }
        .stat-icon { font-size: 3rem; opacity: 0.13; position: absolute; right: 18px; bottom: 8px; }

        .main-card { border: none; border-radius: 14px; box-shadow: 0 4px 18px rgba(0,0,0,0.07); }

        table.dataTable thead th {
            vertical-align: middle; text-align: center;
            background-color: #eef1f8;
            font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.03em;
        }
        table.dataTable tbody td { vertical-align: middle; font-size: 0.82rem; }

        /* Badge tipe transaksi */
        .badge-masuk  { background:#d4edda; color:#155724; border:1px solid #c3e6cb; border-radius:20px; padding:4px 12px; font-size:0.72rem; font-weight:700; }
        .badge-keluar { background:#f8d7da; color:#721c24; border:1px solid #f5c6cb; border-radius:20px; padding:4px 12px; font-size:0.72rem; font-weight:700; }

        .tr-masuk  { background-color: #f6fff8 !important; }
        .tr-keluar { background-color: #fff8f8 !important; }
        .table-hover tbody tr.tr-masuk:hover  { background-color: #e6f9ea !important; }
        .table-hover tbody tr.tr-keluar:hover { background-color: #fde8e8 !important; }

        /* Filter bar */
        .filter-bar { background: #fff; border-radius: 12px; padding: 16px 20px; box-shadow: 0 2px 12px rgba(0,0,0,0.06); margin-bottom: 1.2rem; }

        /* Rekap per nama */
        .rekap-card { border: none; border-radius: 12px; box-shadow: 0 2px 12px rgba(0,0,0,0.07); }
        .rekap-card .table thead th { background: #f1f4f9; font-size: 0.75rem; text-transform: uppercase; }
        .stok-ok      { color: #198754; font-weight: 700; }
        .stok-tipis   { color: #856404; font-weight: 700; }
        .stok-kosong  { color: #dc3545; font-weight: 700; }

        /* Style untuk tanggal terakhir beli */
        .tgl-badge {
            background: #e0e7ff;
            padding: 2px 10px;
            border-radius: 15px;
            font-size: 0.7rem;
            font-weight: 600;
            color: #1e3a8a;
            white-space: nowrap;
            display: inline-block;
        }
        .tgl-badge i {
            margin-right: 4px;
        }
        .tgl-badge.warning {
            background: #fef3c7;
            color: #92400e;
        }
        .tgl-badge.danger {
            background: #fee2e2;
            color: #991b1b;
        }

        /* Style untuk tanggal beli aktual */
        .tgl-beli-aktual {
            background: #d1fae5;
            padding: 2px 10px;
            border-radius: 15px;
            font-size: 0.7rem;
            font-weight: 600;
            color: #065f46;
            white-space: nowrap;
            display: inline-block;
        }
        .tgl-beli-aktual i {
            margin-right: 4px;
        }

        /* Supplier badge */
        .supplier-badge {
            background: #e0f2fe;
            padding: 2px 10px;
            border-radius: 15px;
            font-size: 0.7rem;
            font-weight: 600;
            color: #0369a1;
            white-space: nowrap;
            display: inline-block;
        }

        /* Modal */
        .modal-header-keluar { background: linear-gradient(135deg,#dc3545,#8b0000); color:#fff; border-radius:12px 12px 0 0; }
        .modal-content { border-radius: 14px; border: none; }
        .form-label { font-size: 0.82rem; font-weight: 600; color: #444; }
        .form-control, .form-select { font-size: 0.83rem; border-radius: 8px; }

        .btn-keluar-stok {
            background: linear-gradient(135deg,#dc3545,#c0392b);
            color: #fff; border: none; border-radius: 8px;
            font-size: 0.75rem; font-weight: 600; padding: 6px 12px;
            transition: opacity 0.2s; white-space: nowrap;
        }
        .btn-keluar-stok:hover { opacity: 0.85; color:#fff; }

        /* Responsive */
        @media (max-width: 768px) {
            .table-responsive {
                font-size: 0.7rem;
            }
            .tgl-badge, .tgl-beli-aktual, .supplier-badge {
                font-size: 0.6rem;
                padding: 1px 6px;
            }
        }
    </style>
</head>
<body>

<!-- ═══ NAVBAR ═══ -->
<nav class="navbar navbar-mcp mb-4 py-2">
    <div class="container-fluid px-4">
        <span class="navbar-brand fw-bold text-white fs-6">
            <i class="fas fa-warehouse me-2"></i> LAPORAN STOK BAN LUAR
        </span>
        <div class="d-flex gap-2">
            <a href="cek_status_ban_luar.php" class="btn btn-sm btn-warning fw-bold px-3">
                <i class="fas fa-tire me-1"></i> CEK PEMBELIAN BAN
            </a>
            <a href="../../index.php" class="btn btn-sm btn-danger fw-bold px-3">
                <i class="fas fa-rotate-left me-1"></i> KEMBALI
            </a>
        </div>
    </div>
</nav>

<div class="container-fluid px-4">

    <!-- ═══ ALERT ═══ -->
    <?php if ($pesan): ?>
    <div class="alert alert-<?= $pesan_type ?> alert-dismissible fade show shadow-sm rounded-3 mb-3" role="alert">
        <i class="fas fa-<?= $pesan_type === 'success' ? 'check-circle' : 'circle-xmark' ?> me-2"></i>
        <?= $pesan ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <!-- ═══ STAT CARDS ═══ -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="stat-card card text-white h-100" style="background:linear-gradient(135deg,#198754,#0f5132);">
                <div class="card-body py-3">
                    <div class="small fw-bold text-uppercase opacity-75">Stok Ban di Gudang</div>
                    <h2 class="fw-bold mb-0 mt-1">
                        <?= number_format($stok_akhir, 0, ',', '.') ?>
                        <small class="fs-6 fw-normal">pcs</small>
                    </h2>
                    <i class="fas fa-warehouse stat-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card card text-white h-100" style="background:linear-gradient(135deg,#0000FF,#003399);">
                <div class="card-body py-3">
                    <div class="small fw-bold text-uppercase opacity-75">Total Masuk (Kumulatif)</div>
                    <h2 class="fw-bold mb-0 mt-1">
                        <?= number_format($total_masuk, 0, ',', '.') ?>
                        <small class="fs-6 fw-normal">pcs</small>
                    </h2>
                    <i class="fas fa-arrow-down stat-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card card text-white h-100" style="background:linear-gradient(135deg,#dc3545,#8b0000);">
                <div class="card-body py-3">
                    <div class="small fw-bold text-uppercase opacity-75">Total Keluar (Kumulatif)</div>
                    <h2 class="fw-bold mb-0 mt-1">
                        <?= number_format($total_keluar, 0, ',', '.') ?>
                        <small class="fs-6 fw-normal">pcs</small>
                    </h2>
                    <i class="fas fa-arrow-up stat-icon"></i>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card card text-dark h-100" style="background:linear-gradient(135deg,#ffc107,#e0a800);">
                <div class="card-body py-3">
                    <div class="small fw-bold text-uppercase opacity-75">Jenis Ban Berbeda</div>
                    <h2 class="fw-bold mb-0 mt-1">
                        <?= count($list_per_nama) ?>
                        <small class="fs-6 fw-normal">item</small>
                    </h2>
                    <i class="fas fa-tire stat-icon"></i>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">

        <!-- ═══ REKAP STOK PER NAMA BARANG ═══ -->
        <div class="col-lg-7 col-md-12">
            <div class="rekap-card card h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0 text-primary">
                            <i class="fas fa-boxes-stacked me-2"></i>Rekap Stok per Jenis Ban
                        </h6>
                        <button type="button" class="btn-keluar-stok btn"
                                data-bs-toggle="modal" data-bs-target="#modalKeluarStok">
                            <i class="fas fa-arrow-up me-1"></i> KELUAR STOK
                        </button>
                    </div>
                    <div class="table-responsive" style="max-height:400px; overflow-y:auto;">
                        <table class="table table-bordered table-hover table-sm align-middle">
                            <thead class="sticky-top">
                                <tr>
                                    <th>Nama Ban</th>
                                    <th class="text-center">Masuk</th>
                                    <th class="text-center">Keluar</th>
                                    <th class="text-center">Stok</th>

                                </tr>
                            </thead>
                            <tbody class="small">
                            <?php if (empty($list_per_nama)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">
                                    <i class="fas fa-inbox fa-2x mb-2 d-block"></i>Belum ada data stok ban.
                                </td></tr>
                            <?php else: ?>
                                <?php foreach ($list_per_nama as $n): 
                                    $cls_stok = 'stok-ok';
                                    if ($n['s_akhir'] <= 0)    $cls_stok = 'stok-kosong';
                                    elseif ($n['s_akhir'] <= 3) $cls_stok = 'stok-tipis';
                                ?>
                                <tr>
                                    <td class="fw-bold text-uppercase" style="font-size:0.75rem;">
                                        <?= htmlspecialchars($n['nama_barang']) ?>
                                    </td>
                                    <td class="text-center text-primary fw-bold">
                                        <?= rtrim(rtrim(number_format($n['s_masuk'], 4, ',', '.'), '0'), ',') ?>
                                    </td>
                                    <td class="text-center text-danger fw-bold">
                                        <?= rtrim(rtrim(number_format($n['s_keluar'], 4, ',', '.'), '0'), ',') ?>
                                    </td>
                                    <td class="text-center <?= $cls_stok ?>">
                                        <?= rtrim(rtrim(number_format($n['s_akhir'], 4, ',', '.'), '0'), ',') ?>
                                        <?php if ($n['s_akhir'] <= 0): ?>
                                            <span class="d-block badge bg-danger" style="font-size:0.6rem;">KOSONG</span>
                                        <?php elseif ($n['s_akhir'] <= 3): ?>
                                            <span class="d-block badge bg-warning text-dark" style="font-size:0.6rem;">TIPIS</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ═══ FILTER LOG ═══ -->
        <div class="col-lg-5 col-md-12 d-flex flex-column">
            <div class="filter-bar mb-0 flex-shrink-0">
                <form method="GET" action="laporan_stok_ban_luar.php" class="row g-2 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label mb-1 small fw-bold">Dari Tanggal</label>
                        <input type="date" name="dari" class="form-control form-control-sm"
                               value="<?= htmlspecialchars($filter_dari) ?>">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label mb-1 small fw-bold">Sampai Tanggal</label>
                        <input type="date" name="sampai" class="form-control form-control-sm"
                               value="<?= htmlspecialchars($filter_sampai) ?>">
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="fas fa-filter me-1"></i> Filter
                        </button>
                    </div>
                </form>
            </div>

            <!-- Ringkasan periode filter -->
            <?php
                $sum_masuk_filter  = 0;
                $sum_keluar_filter = 0;
                foreach ($list_log as $l) {
                    if ($l['tipe_transaksi'] === 'MASUK')  $sum_masuk_filter  += $l['qty'];
                    if ($l['tipe_transaksi'] === 'KELUAR') $sum_keluar_filter += $l['qty'];
                }
            ?>
            <div class="row g-2 mt-1 flex-grow-1">
                <div class="col-6">
                    <div class="card border-0 shadow-sm h-100 text-center" style="border-radius:10px; background:#f0fff4;">
                        <div class="card-body py-2">
                            <div class="small text-muted text-uppercase fw-bold">Masuk (Periode)</div>
                            <div class="fw-bold text-success fs-5"><?= number_format($sum_masuk_filter, 0, ',', '.') ?> pcs</div>
                        </div>
                    </div>
                </div>
                <div class="col-6">
                    <div class="card border-0 shadow-sm h-100 text-center" style="border-radius:10px; background:#fff5f5;">
                        <div class="card-body py-2">
                            <div class="small text-muted text-uppercase fw-bold">Keluar (Periode)</div>
                            <div class="fw-bold text-danger fs-5"><?= number_format($sum_keluar_filter, 0, ',', '.') ?> pcs</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Info tambahan -->
            <div class="mt-2">
                <div class="card border-0 shadow-sm" style="border-radius:10px; background:#f8f9fa;">
                    <div class="card-body py-2 px-3">
                        <div class="small text-muted">
                            <i class="fas fa-info-circle me-1"></i>
                            Umur ban adalah estimasi dari Tgl TB sampai Tgl Pasang ban baru.
                            Riwayat ditampilkan per detail PRB, bukan per jenis ban.
                            Tgl Beli mengikuti realisasi Finance.
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══ TABEL LOG TRANSAKSI ═══ -->
    <div class="main-card card mb-5">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0 text-primary">
                    <i class="fas fa-clock-rotate-left me-2"></i>
                    Log Transaksi Stok Ban Luar
                    <span class="badge bg-secondary ms-2"><?= count($list_log) ?> transaksi</span>
                </h6>
                <small class="text-muted">
                    Periode: <?= date('d/m/Y', strtotime($filter_dari)) ?>
                    — <?= date('d/m/Y', strtotime($filter_sampai)) ?>
                </small>
            </div>

            <div class="table-responsive">
                <table id="tabelLog" class="table table-hover table-bordered align-middle w-100">
                    <thead>
                        <tr>
                            <th width="3%">No</th>
                            <th>Tgl Transaksi</th>
                            <th class="text-center">Tipe</th>
                            <th>No. PR</th>
                            <th>Nama Ban</th>
                            <th class="text-center">Terakhir Beli (TB)</th>
                            <th class="text-center">Tgl Bayar</th>
                            <th class="text-center">Tgl Pasang</th>
                            <th class="text-center">Umur Ban (Hari)</th>
                            <th>Supplier</th>
                            <th class="text-center">Qty</th>
                            <th>Plat / Kendaraan</th>
                            <th>Driver</th>
                            <th>Alasan</th>
                            <th>Keterangan</th>
                            <th>Input Oleh</th>
                        </tr>
                    </thead>
                    <tbody class="small">
                    <?php if (!empty($list_log)): ?>
                        <?php $no = 1; foreach ($list_log as $l):
                            $tr_cls = ($l['tipe_transaksi'] === 'MASUK') ? 'tr-masuk' : 'tr-keluar';
                            $plat_tampil = $l['plat_nomor'] ?: $l['plat_mobil'] ?: '';
                            $driver_tampil = $l['driver'] ?: $l['driver_tetap'] ?: '-';
                            $tgl_class = getTglClass($l['tgl_terakhir_beli'] ?? null);
                            $tgl_label = getTglLabel($l['tgl_terakhir_beli'] ?? null);
                            $ada_detail = !empty($l['detail_terkait']);
                            $selisih = $ada_detail ? hitungUmurBan($l['tgl_terakhir_beli'], $l['tgl_pasang'], $l['status_pasang']) : ['hari'=>'—', 'warna'=>'text-muted'];
                        ?>
                        <tr class="<?= $tr_cls ?>">
                            <td class="text-center text-muted"><?= $no++ ?></td>
                            <td><?= date('d/m/Y', strtotime($l['tgl_transaksi'])) ?></td>
                            <td class="text-center">
                                <?php if ($l['tipe_transaksi'] === 'MASUK'): ?>
                                    <span class="badge-masuk"><i class="fas fa-arrow-down me-1"></i>MASUK</span>
                                <?php else: ?>
                                    <span class="badge-keluar"><i class="fas fa-arrow-up me-1"></i>KELUAR</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= $l['no_request']
                                    ? '<span class="badge bg-primary rounded-pill px-2">' . htmlspecialchars($l['no_request']) . '</span>'
                                    : '<span class="text-muted">-</span>' ?>
                            </td>
                            <td class="fw-bold text-uppercase"><?= htmlspecialchars($l['nama_barang']) ?></td>
                            <td class="text-center">
                                <?php if ($ada_detail && banReportValidDate($l['tgl_terakhir_beli'])): ?>
                                    <span class="<?= $tgl_class ?>">
                                        <i class="fas fa-calendar-alt me-1"></i>
                                        <?= date('d/m/Y', strtotime($l['tgl_terakhir_beli'])) ?>
                                        <?= $tgl_label ?>
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted"><?= $ada_detail ? 'Belum ada riwayat' : ($l['tipe_transaksi'] === 'MASUK' ? 'Relasi tidak tersedia' : '—') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <?php if ($ada_detail && banReportValidDate($l['tgl_beli_aktual'])): ?>
                                    <span class="tgl-beli-aktual">
                                        <i class="fas fa-shopping-cart me-1"></i>
                                        <?= date('d/m/Y', strtotime($l['tgl_beli_aktual'])) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted"><?= $ada_detail ? 'Belum realisasi' : '—' ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <?php if ($ada_detail && $l['status_pasang'] === 'TERPASANG' && banReportValidDate($l['tgl_pasang'])): ?>
                                    <?= date('d/m/Y', strtotime($l['tgl_pasang'])) ?>
                                <?php else: ?>
                                    <span class="text-muted"><?= !$ada_detail ? '—' : ($l['status_pasang'] === 'TERPASANG' ? 'Periksa tanggal' : 'Belum pasang') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center fw-bold <?= $selisih['warna'] ?>">
                                <?= $selisih['hari'] ?>
                            </td>
                            <td>
                                <?php if (!empty($l['supplier_terakhir'])): ?>
                                    <span class="supplier-badge">
                                        <i class="fas fa-building me-1"></i>
                                        <?= htmlspecialchars($l['supplier_terakhir']) ?>
                                    </span>
                                <?php else: ?>
                                    <span style="color:var(--slate);font-size:0.7rem;">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center fw-bold <?= $l['tipe_transaksi'] === 'MASUK' ? 'text-success' : 'text-danger' ?>">
                                <?= ($l['tipe_transaksi'] === 'KELUAR' ? '-' : '+') ?>
                                <?= rtrim(rtrim(number_format($l['qty'], 4, ',', '.'), '0'), ',') ?> pcs
                            </td>
                            <td>
                                <?= $plat_tampil
                                    ? '<span class="badge bg-dark rounded-pill px-2">' . htmlspecialchars($plat_tampil) . '</span>'
                                    : '<span class="text-muted">-</span>' ?>
                                <?php if ($l['merk_tipe']): ?>
                                    <div class="small text-muted mt-1"><?= htmlspecialchars($l['merk_tipe']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($driver_tampil) ?></td>
                            <td>
                                <?php if ($l['alasan_keluar']): ?>
                                    <span class="badge bg-danger"><?= htmlspecialchars($l['alasan_keluar']) ?></span>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-muted" style="max-width:150px; white-space:normal;">
                                <?= htmlspecialchars($l['keterangan'] ?: '-') ?>
                            </td>
                            <td>
                                <small class="text-muted">
                                    <i class="fas fa-user-circle me-1"></i>
                                    <?= htmlspecialchars($l['input_oleh'] ?: '-') ?>
                                </small>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     MODAL: Keluar Stok (Rombeng / Dijual)
════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="modalKeluarStok" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-md">
        <div class="modal-content shadow-lg">
            <div class="modal-header modal-header-keluar">
                <h6 class="modal-title fw-bold">
                    <i class="fas fa-arrow-up me-2"></i> Pengurangan Stok Ban Luar
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="laporan_stok_ban_luar.php<?= http_build_query(['dari' => $filter_dari, 'sampai' => $filter_sampai, 'tipe' => $filter_tipe]) ? '?' . http_build_query(['dari' => $filter_dari, 'sampai' => $filter_sampai, 'tipe' => $filter_tipe]) : '' ?>" id="formKeluarStok">
                <div class="modal-body px-4 py-3">
                    <input type="hidden" name="aksi" value="keluar_stok">

                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Nama Ban / Barang <span class="text-danger">*</span></label>
                            <select name="nama_barang" id="sel_nama_barang" class="form-select" required>
                                <option value="">-- Pilih Nama Ban --</option>
                                <?php foreach ($list_per_nama as $n): ?>
                                    <?php if ($n['s_akhir'] > 0): ?>
                                    <option value="<?= htmlspecialchars($n['nama_barang']) ?>"
                                            data-stok="<?= (float)$n['s_akhir'] ?>">
                                        <?= htmlspecialchars($n['nama_barang']) ?>
                                        (Stok: <?= rtrim(rtrim(number_format($n['s_akhir'], 4, ',', '.'), '0'), ',') ?> pcs)
                                    </option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text" id="info_stok_nama">
                                Pilih nama ban untuk melihat stok tersedia.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Jumlah Keluar <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="number" name="qty_keluar" id="inp_qty_keluar"
                                       class="form-control" min="0.01" step="0.01" required>
                                <span class="input-group-text">pcs</span>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Alasan Keluar <span class="text-danger">*</span></label>
                            <select name="alasan_keluar" class="form-select" required>
                                <option value="">-- Pilih --</option>
                                <option value="DIROMBENG">DIROMBENG</option>
                                <option value="DIJUAL">DIJUAL</option>
                                <option value="LAINNYA">LAINNYA</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Tanggal Keluar <span class="text-danger">*</span></label>
                            <input type="date" name="tgl_keluar" class="form-control"
                                   value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Petugas Input</label>
                            <input type="text" class="form-control bg-light"
                                   value="<?= htmlspecialchars($user_login) ?>" readonly>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Keterangan</label>
                            <textarea name="keterangan" class="form-control" rows="2"
                                      placeholder="Misal: Ban dikarenakan sudah tidak layak pakai..."></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 px-4 pb-4">
                    <button type="button" class="btn btn-secondary rounded-3" data-bs-dismiss="modal">
                        <i class="fas fa-times me-1"></i> Batal
                    </button>
                    <button type="submit" class="btn btn-danger rounded-3 fw-bold px-4">
                        <i class="fas fa-arrow-up me-1"></i> KURANGI STOK
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══ SCRIPTS ═══ -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>
<script>
$(document).ready(function () {

    // ── DataTable ──────────────────────────────────────────────
    $('#tabelLog').DataTable({
        pageLength : 25,
        language   : { url: '//cdn.datatables.net/plug-ins/1.10.24/i18n/Indonesian.json', emptyTable: 'Tidak ada data transaksi pada periode yang dipilih.' },
        order      : [[1, 'desc']],
        columnDefs : [{ orderable: false, targets: [0, 2, 9, 10, 11, 12, 13, 14] }],
        scrollX    : true,
        autoWidth  : false
    });

    // ── Info stok saat pilih nama ban ────────────────────────
    $('#sel_nama_barang').on('change', function () {
        const stok = $(this).find('option:selected').data('stok') || 0;
        const nama = $(this).find('option:selected').text();
        if ($(this).val()) {
            $('#info_stok_nama').html(
                '<i class="fas fa-info-circle text-success me-1"></i>' +
                'Stok tersedia: <strong class="text-success">' + stok + ' pcs</strong>. ' +
                'Masukkan jumlah yang akan dikeluarkan.'
            );
            $('#inp_qty_keluar').attr('max', stok);
        } else {
            $('#info_stok_nama').text('Pilih nama ban untuk melihat stok tersedia.');
        }
    });

    // ── Validasi sebelum submit keluar stok ──────────────────
    $('#formKeluarStok').on('submit', function (e) {
        const stok = parseFloat($('#sel_nama_barang').find('option:selected').data('stok') || 0);
        const qty  = parseFloat($('#inp_qty_keluar').val() || 0);
        const nama = $('#sel_nama_barang').find('option:selected').val();

        if (!nama) {
            e.preventDefault();
            alert('Pilih nama ban terlebih dahulu.');
            return;
        }
        if (qty <= 0) {
            e.preventDefault();
            alert('Jumlah keluar harus lebih dari 0.');
            return;
        }
        if (qty > stok) {
            e.preventDefault();
            alert('Jumlah keluar (' + qty + ') melebihi stok tersedia (' + stok + ' pcs).');
            return;
        }
        if (!confirm('Kurangi stok ban sebanyak ' + qty + ' pcs?\nPastikan data sudah benar.')) {
            e.preventDefault();
        }
    });
});
</script>

<!-- ── Idle Timeout ── -->
<script>
let idleTime = 0;
const maxIdleMinutes = 15;
let lastServerUpdate = Date.now();

function resetTimer() {
    idleTime = 0;
    let now = Date.now();
    if (now - lastServerUpdate > 300000) {
        const depth  = window.location.pathname.split('/').length - 2;
        const prefix = '../'.repeat(Math.max(0, depth - 1));
        fetch(prefix + 'auth/keep_alive.php').catch(() => {});
        lastServerUpdate = now;
    }
}
window.onload = resetTimer;
document.onmousemove = document.onkeypress = document.onmousedown =
document.onclick = document.onscroll = resetTimer;

setInterval(function () {
    idleTime++;
    if (idleTime >= maxIdleMinutes) {
        alert('Sesi Anda telah berakhir karena tidak ada aktivitas selama 15 menit.');
        const depth  = window.location.pathname.split('/').length - 2;
        const prefix = '../'.repeat(Math.max(0, depth - 1));
        window.location.href = prefix + 'login.php?pesan=timeout';
    }
}, 60000);
</script>
</body>
</html>