<?php
/* =========================================================
   master oli
   ========================================================= */
session_start();

require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';
require_once __DIR__ . '/oli_helper.php';
require_once __DIR__ . '/oli_kendaraan_helper.php';

if (($_SESSION['status'] ?? '') !== 'login') {
    header("location:../../login.php?pesan=belum_login");
    exit;
}

$user = $_SESSION['username'] ?? 'system';

function h($v)
{
    return htmlspecialchars(
        (string)$v,
        ENT_QUOTES,
        'UTF-8'
    );
}

function labelMutasi($jenis)
{
    return [
        'STOK_AWAL' => 'Stok Awal',
        'PEMBELIAN' => 'Pembelian',
        'PEMAKAIAN' => 'Pemakaian Operasional'
    ][$jenis] ?? $jenis;
}

$syncMaster = oli_sync_master_barang($koneksi, $user);
$syncBeli   = oli_sync_pembelian($koneksi, $user);

/* =========================================================
   HAPUS TRANSAKSI MANUAL
   ========================================================= */
if (isset($_POST['delete_transaksi'])) {

    $idRiwayat = (int)($_POST['id_riwayat'] ?? 0);

    if ($idRiwayat <= 0) {
        $_SESSION['error'] = 'ID transaksi tidak valid.';
        header("Location: master_oli.php");
        exit;
    }

    // Cek keberadaan & proteksi pembelian
    $stmt = $koneksi->prepare("
        SELECT id_riwayat, source_type
        FROM riwayat_oli
        WHERE id_riwayat = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $idRiwayat);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$existing) {
        $_SESSION['error'] = 'Transaksi tidak ditemukan.';
        header("Location: master_oli.php");
        exit;
    }

    if (($existing['source_type'] ?? '') === 'PEMBELIAN') {
        $_SESSION['error'] =
            'Transaksi pembelian otomatis tidak boleh dihapus dari modul oli.';
        header("Location: master_oli.php");
        exit;
    }

    $stmt = $koneksi->prepare("
        DELETE FROM riwayat_oli
        WHERE id_riwayat = ?
          AND COALESCE(source_type, '') <> 'PEMBELIAN'
    ");
    $stmt->bind_param("i", $idRiwayat);

    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $_SESSION['success'] = 'Transaksi oli berhasil dihapus.';
    } else {
        $_SESSION['error'] =
            'Gagal menghapus: ' . $stmt->error;
    }

    $stmt->close();

    header("Location: master_oli.php");
    exit;
}

/* =========================================================
   EDIT TRANSAKSI MANUAL
   ========================================================= */

if (isset($_POST['update_transaksi'])) {

    $idRiwayat  = (int)($_POST['id_riwayat'] ?? 0);
    $tanggal     = $_POST['tanggal'] ?? date('Y-m-d');
    $idOli       = (int)($_POST['id_oli'] ?? 0);
    $jenisMutasi = $_POST['jenis_mutasi'] ?? '';
    $jumlah      = (float)str_replace(',', '.', $_POST['jumlah'] ?? 0);
    $tujuanTipe  = $_POST['tujuan_tipe'] ?? null;
    $tujuanNama  = trim($_POST['tujuan_nama'] ?? '');
    $noRef       = trim($_POST['no_referensi'] ?? '');
    $ket         = trim($_POST['keterangan'] ?? '');

    $stmt = $koneksi->prepare("
        SELECT *
        FROM riwayat_oli
        WHERE id_riwayat = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $idRiwayat);
    $stmt->execute();

    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$existing) {
        $_SESSION['error'] = 'Transaksi tidak ditemukan.';
        header("Location: master_oli.php");
        exit;
    }

    if (($existing['source_type'] ?? '') === 'PEMBELIAN') {
        $_SESSION['error'] =
            'Transaksi pembelian otomatis tidak boleh diedit dari modul oli.';
        header("Location: master_oli.php");
        exit;
    }

    if (!in_array(
        $jenisMutasi,
        ['STOK_AWAL', 'PEMAKAIAN'],
        true
    ) || !$idOli || $jumlah <= 0) {
        $_SESSION['error'] = 'Data edit belum lengkap.';
        header("Location: master_oli.php");
        exit;
    }

    if ($jenisMutasi === 'STOK_AWAL') {

        if (oli_has_stok_awal(
            $koneksi,
            $idOli,
            $idRiwayat
        )) {
            $_SESSION['error'] =
                'Stok awal untuk oli tersebut sudah ada.';
            header("Location: master_oli.php");
            exit;
        }

        $jenisTransaksi = 'MASUK';
        $tujuanTipe = null;
        $tujuanNama = '';

    } else {

        $jenisTransaksi = 'KELUAR';

        $saldoTanpaTransaksi =
            oli_get_saldo(
                $koneksi,
                $idOli,
                $idRiwayat
            );

        if ($jumlah > $saldoTanpaTransaksi + 0.000001) {
            $_SESSION['error'] =
                'Jumlah pemakaian melebihi stok tersedia. ' .
                'Stok tersedia: ' .
                number_format($saldoTanpaTransaksi, 2) .
                ' Liter.';
            header("Location: master_oli.php");
            exit;
        }

        if (!in_array(
            $tujuanTipe,
            ['MESIN', 'KENDARAAN', 'LAINNYA'],
            true
        )) {
            $_SESSION['error'] =
                'Tujuan pemakaian wajib diisi.';
            header("Location: master_oli.php");
            exit;
        }
        if (in_array($tujuanTipe, ['MESIN', 'KENDARAAN'], true)) {
            $pilihan = $_POST['tujuan_id'] ?? '';
            $tujuanNama = '';
            if ($pilihan === 'historis' && $existing['jenis_mutasi'] === 'PEMAKAIAN'
                && $existing['tujuan_tipe'] === $tujuanTipe) {
                $tujuanNama = trim((string)$existing['tujuan_nama']);
            } else {
                $idTujuan = filter_var($pilihan, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($idTujuan !== false) {
                    $sqlTujuan = $tujuanTipe === 'MESIN'
                        ? "SELECT CONCAT(id_mesin, ' - ', name) FROM master_mesin WHERE id = ? AND active = 1"
                        : "SELECT plat_nomor FROM master_mobil WHERE id_mobil = ? AND status_aktif = 'AKTIF'";
                    $st = $koneksi->prepare($sqlTujuan);
                    $st->bind_param('i', $idTujuan);
                    $st->execute();
                    $st->bind_result($namaMaster);
                    if ($st->fetch()) $tujuanNama = trim((string)$namaMaster);
                    $st->close();
                }
            }
        }
        if ($tujuanNama === '') {
            $_SESSION['error'] = 'Pilih tujuan pemakaian yang valid.';
            header("Location: master_oli.php");
            exit;
        }
    }

    try {
        $km = oli_km_fields($koneksi, $jenisMutasi, $tujuanTipe, $tanggal, $existing);
    } catch (InvalidArgumentException $e) {
        $_SESSION['error'] = $e->getMessage();
        header("Location: master_oli.php"); exit;
    }

    $stmt = $koneksi->prepare("
        UPDATE riwayat_oli
        SET
            id_oli = ?,
            tanggal = ?,
            jenis_mutasi = ?,
            jenis_transaksi = ?,
            jumlah = ?,
            no_referensi = ?,
            tujuan_tipe = ?,
            tujuan_nama = ?,
            id_mobil = ?,
            driver_tetap = ?,
            terakhir_ganti_oli = ?,
            km_sebelumnya = ?,
            ganti_oli_baru = ?,
            km_saat_ini = ?,
            selisih_km = ?,

            keterangan = ?,
            updated_by = ?,
            updated_at = NOW()
        WHERE id_riwayat = ?
          AND COALESCE(source_type, '') <> 'PEMBELIAN'
    ");

    $stmt->bind_param(
        "isssdsssissisiissi",
        $idOli,
        $tanggal,
        $jenisMutasi,
        $jenisTransaksi,
        $jumlah,
        $noRef,
        $tujuanTipe,
        $tujuanNama,
        $km['id_mobil'],
        $km['driver_tetap'],
        $km['terakhir_ganti_oli'],
        $km['km_sebelumnya'],
        $km['ganti_oli_baru'],
        $km['km_saat_ini'],
        $km['selisih_km'],
        $ket,
        $user,
        $idRiwayat
    );

    if ($stmt->execute()) {
        $_SESSION['success'] =
            'Transaksi oli berhasil diperbaiki.';
    } else {
        $_SESSION['error'] =
            'Gagal mengupdate: ' .
            $stmt->error;
    }

    $stmt->close();

    header("Location: master_oli.php");
    exit;
}

/* =========================================================
   FILTER DEFAULT BULAN BERJALAN
   ========================================================= */

$startDate =
    isset($_GET['start_date']) &&
    $_GET['start_date'] !== ''
    ? $_GET['start_date']
    : date('Y-m-01');

$endDate =
    isset($_GET['end_date']) &&
    $_GET['end_date'] !== ''
    ? $_GET['end_date']
    : date('Y-m-t');

$idOliFilter =
    isset($_GET['id_oli'])
    ? (int)$_GET['id_oli']
    : 0;

$jenisFilter =
    isset($_GET['jenis'])
    ? trim($_GET['jenis'])
    : '';

if ($startDate > $endDate) {
    [$startDate, $endDate] =
        [$endDate, $startDate];
}

$where = [
    "r.tanggal BETWEEN ? AND ?"
];

$params = [
    $startDate,
    $endDate
];

$types = 'ss';

if ($idOliFilter > 0) {
    $where[] = "r.id_oli = ?";
    $params[] = $idOliFilter;
    $types .= 'i';
}

if ($jenisFilter !== '') {
    $where[] = "r.jenis_mutasi = ?";
    $params[] = $jenisFilter;
    $types .= 's';
}

$whereSql =
    'WHERE ' .
    implode(' AND ', $where);

$sql = "
    SELECT
        r.*,
        o.nama_oli
    FROM riwayat_oli r

    JOIN master_oli o
        ON o.id_oli = r.id_oli

    $whereSql

    ORDER BY
        r.tanggal DESC,
        r.id_riwayat DESC

    LIMIT 500
";

$stmt = $koneksi->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();

$result = $stmt->get_result();

/* =========================================================
   MASTER OLI + SALDO
   ========================================================= */

$masterOli = [];

$resMaster = $koneksi->query("
    SELECT
        o.id_oli,
        o.nama_oli,

        COALESCE(
            SUM(
                CASE
                    WHEN r.status_transaksi = 'AKTIF'
                     AND r.jenis_transaksi = 'MASUK'
                    THEN r.jumlah

                    WHEN r.status_transaksi = 'AKTIF'
                     AND r.jenis_transaksi = 'KELUAR'
                    THEN -r.jumlah

                    ELSE 0
                END
            ),
            0
        ) AS saldo

    FROM master_oli o

    LEFT JOIN riwayat_oli r
        ON r.id_oli = o.id_oli

    GROUP BY
        o.id_oli,
        o.nama_oli

    ORDER BY
        o.nama_oli
");

// Master tujuan aktif, dimuat sekali untuk semua modal edit.
$mesinOli = [];
$q = $koneksi->query("SELECT id, id_mesin, name FROM master_mesin WHERE active = 1 ORDER BY id_mesin, name");
while ($m = $q->fetch_assoc()) $mesinOli[] = ['id'=>(int)$m['id'], 'nama'=>$m['id_mesin'].' - '.$m['name'], 'label'=>$m['id_mesin'].' - '.$m['name']];
$mobilOli = [];
$q = $koneksi->query("SELECT id_mobil, plat_nomor, jenis_kendaraan, merk_tipe, driver_tetap FROM master_mobil WHERE status_aktif = 'AKTIF' ORDER BY plat_nomor");
while ($m = $q->fetch_assoc()) $mobilOli[] = ['id'=>(int)$m['id_mobil'], 'nama'=>$m['plat_nomor'], 'driver'=>$m['driver_tetap'], 'label'=>implode(' - ', array_filter([$m['plat_nomor'], $m['jenis_kendaraan'], $m['merk_tipe'], $m['driver_tetap']]))];

$driverByPlate = [];
$qDriver = $koneksi->query("SELECT plat_nomor, MAX(driver_tetap) AS driver FROM master_mobil GROUP BY plat_nomor HAVING COUNT(*)=1");
while ($d = $qDriver->fetch_assoc()) $driverByPlate[$d['plat_nomor']] = $d['driver'] ? $d['driver'] : '-';
$totalStok = 0;

while ($row = $resMaster->fetch_assoc()) {
    $masterOli[] = $row;
    $totalStok += (float)$row['saldo'];
}

$totalPemakaianBulan = 0;

$stmtPakai = $koneksi->prepare("
    SELECT COALESCE(SUM(jumlah), 0) AS total
    FROM riwayat_oli
    WHERE jenis_mutasi = 'PEMAKAIAN'
      AND status_transaksi = 'AKTIF'
      AND tanggal BETWEEN ? AND ?
");
$stmtPakai->bind_param(
    "ss",
    $startDate,
    $endDate
);
$stmtPakai->execute();

$totalPemakaianBulan =
    (float)(
        $stmtPakai
            ->get_result()
            ->fetch_assoc()['total']
        ?? 0
    );

$stmtPakai->close();

/* =========================================================
   REKAP KELUAR SESUAI FILTER (SELURUH DATA AKTIF)
   ========================================================= */

// Gunakan filter yang sama dengan detail, tetapi tanpa LIMIT 500.
$whereKeluar = $where;
if (!in_array("r.status_transaksi = 'AKTIF'", $whereKeluar, true)) {
    $whereKeluar[] = "r.status_transaksi = 'AKTIF'";
}
$whereKeluar[] = "r.jenis_transaksi = 'KELUAR'";
$whereKeluarSql = 'WHERE ' . implode(' AND ', $whereKeluar);

// Kelompokkan berdasarkan ID kendaraan agar perubahan plat tidak
// memecah rekap. Data lama tanpa ID dicocokkan ke master hanya
// jika plat tersebut unik; jika tidak, tetap memakai plat riwayat.
$sqlKeluar = "
    SELECT
        x.kelompok,
        x.kendaraan_id,
        MAX(x.plat) AS plat,
        SUM(x.jumlah) AS total_keluar
    FROM (
        SELECT
            CASE WHEN r.tujuan_tipe = 'KENDARAAN'
                 THEN 'KENDARAAN' ELSE 'NON_KENDARAAN' END AS kelompok,
            CASE WHEN r.tujuan_tipe = 'KENDARAAN'
                 THEN COALESCE(NULLIF(r.id_mobil, 0), mp.id_mobil)
                 ELSE NULL END AS kendaraan_id,
            CASE WHEN r.tujuan_tipe = 'KENDARAAN' THEN
                COALESCE(
                    NULLIF(TRIM(mi.plat_nomor), '') COLLATE utf8mb4_general_ci,
                    NULLIF(TRIM(mp.plat_nomor), '') COLLATE utf8mb4_general_ci,
                    NULLIF(TRIM(r.tujuan_nama), '') COLLATE utf8mb4_general_ci,
                    'Plat tidak tercatat'
                )
                ELSE NULL END AS plat,
            r.jumlah
        FROM riwayat_oli r
        JOIN master_oli o ON o.id_oli = r.id_oli
        LEFT JOIN master_mobil mi
            ON r.tujuan_tipe = 'KENDARAAN' AND mi.id_mobil = r.id_mobil
        LEFT JOIN (
            SELECT
                TRIM(plat_nomor) COLLATE utf8mb4_general_ci AS plat_nomor,
                MAX(id_mobil) AS id_mobil
            FROM master_mobil
            WHERE NULLIF(TRIM(plat_nomor), '') IS NOT NULL
            GROUP BY TRIM(plat_nomor) COLLATE utf8mb4_general_ci
            HAVING COUNT(*) = 1
        ) mp
            ON r.tujuan_tipe = 'KENDARAAN'
           AND (r.id_mobil IS NULL OR r.id_mobil = 0)
           AND mp.plat_nomor = TRIM(r.tujuan_nama) COLLATE utf8mb4_general_ci
        $whereKeluarSql
    ) x
    GROUP BY x.kelompok, x.kendaraan_id,
             CASE WHEN x.kendaraan_id IS NULL THEN x.plat ELSE NULL END
    ORDER BY x.kelompok, plat, x.kendaraan_id
";

$stmtKeluar = $koneksi->prepare($sqlKeluar);
$stmtKeluar->bind_param($types, ...$params);
$stmtKeluar->execute();
$resKeluar = $stmtKeluar->get_result();

$rekapKeluarKendaraan = [];
$totalKeluarKendaraan = 0.0;
$totalKeluarNonKendaraan = 0.0;

while ($rekap = $resKeluar->fetch_assoc()) {
    if ($rekap['kelompok'] === 'KENDARAAN') {
        $rekapKeluarKendaraan[] = $rekap;
        $totalKeluarKendaraan += (float)$rekap['total_keluar'];
    } else {
        $totalKeluarNonKendaraan += (float)$rekap['total_keluar'];
    }
}
$stmtKeluar->close();

// Normalisasi khusus kode forklift F + angka pada rekap.
// Contoh: F 1 [JULIANTO], F 1, dan F1 adalah kode yang sama.
// Tidak mengubah master/riwayat, tidak menggabungkan plat kendaraan umum.
$rekapKendaraanNormal = [];
$indexForklift = [];

foreach ($rekapKeluarKendaraan as $rekap) {
    $plat = trim((string)($rekap['plat'] ?? ''));

    if (preg_match('/^F\s*([0-9]+)(?:\s*\[[^\[\]]*\])?$/iD', $plat, $match)) {
        $kodeForklift = 'F' . $match[1];

        if (isset($indexForklift[$kodeForklift])) {
            $index = $indexForklift[$kodeForklift];
            $rekapKendaraanNormal[$index]['total_keluar'] +=
                (float)$rekap['total_keluar'];
        } else {
            $indexForklift[$kodeForklift] = count($rekapKendaraanNormal);
            $rekap['plat'] = $kodeForklift;
            $rekap['total_keluar'] = (float)$rekap['total_keluar'];
            $rekapKendaraanNormal[] = $rekap;
        }
    } else {
        // Pertahankan hasil pengelompokan berdasarkan ID/plat yang sudah ada.
        $rekapKendaraanNormal[] = $rekap;
    }
}

$rekapKeluarKendaraan = $rekapKendaraanNormal;
usort($rekapKeluarKendaraan, static function ($a, $b) {
    return strnatcasecmp((string)$a['plat'], (string)$b['plat']);
});

$totalKeluarKeseluruhan = $totalKeluarKendaraan + $totalKeluarNonKendaraan;

?>
<!doctype html>
<html lang="id">

<head>

<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Stok Oli</title>

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css"
    rel="stylesheet"
>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"
>

<style>

body {
    background: #f4f7fb;
}

.wrap {
    max-width: 1500px;
    margin: 22px auto;
}

.hero {
    background: linear-gradient(135deg, #d97706, #92400e);
    color: white;
    padding: 18px 22px;
    border-radius: 14px 14px 0 0;
}

.body-card {
    background: white;
    padding: 22px;
    border-radius: 0 0 14px 14px;
    box-shadow: 0 5px 18px rgba(0,0,0,.08);
}

.stat {
    border: 1px solid #ececec;
    border-radius: 12px;
    padding: 15px;
    height: 100%;
}

.stat .n {
    font-size: 24px;
    font-weight: 700;
}

.stat .l {
    font-size: 12px;
    color: #6c757d;
    text-transform: uppercase;
}

.table thead th {
    background: #3f3f46;
    color: white;
    font-size: 11px;
    text-transform: uppercase;
    white-space: nowrap;
}

.table td {
    vertical-align: middle;
    font-size: 13px;
}

.saldo-card {
    background: #fff8e8;
    border: 1px solid #f5d28b;
    border-radius: 10px;
    padding: 12px;
}


.rekap-keluar-wrap { margin: 12px 0 18px; }
.rekap-keluar-judul { font-weight: bold; font-size: 12px; margin-bottom: 3px; }
.rekap-keluar-info { font-size: 11px; margin-bottom: 6px; }
.rekap-keluar-wrap table { border-collapse: collapse; width: 100%; }
.rekap-keluar-wrap th { background: #8a4b08; color: #fff; }
.rekap-keluar-wrap th, .rekap-keluar-wrap td { border: 1px solid #aaa; padding: 5px 8px; font-size: 11px; }
.rekap-keluar-wrap tfoot td { font-weight: bold; background: #fff8e8; }
.rekap-keluar-wrap .rekap-keluar-total td { background: #f5d28b; }

</style>

</head>


<body>

<div class="container-fluid wrap">

    <div class="hero">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">

            <div>

                <h4 class="mb-1">
                    <i class="fas fa-oil-can me-2"></i>
                    Stok Oli
                </h4>

                <div class="opacity-75">
                    Pembelian → Stok → Pemakaian Mesin / Kendaraan
                </div>

            </div>


           <div class="d-flex gap-2">

    <a
        href="master_oli_list.php"
        class="btn btn-light btn-sm"
    >
        Rekap Stok
    </a>

    <a
        href="tambah_riwayat_oli.php"
        class="btn btn-warning btn-sm"
    >
        Input Mutasi
    </a>
       <a
        href="laporan_oli_pdf.php?start_date=<?= h($startDate) ?>&end_date=<?= h($endDate) ?>&id_oli=<?= (int)$idOliFilter ?>&jenis=<?= h($jenisFilter) ?>"
        target="_blank"
        class="btn btn-danger btn-sm"
    >
        <i class="fas fa-file-pdf me-1"></i>
        Cetak PDF
    </a>

    <a
        href="laporan_oli.php?start_date=<?= h($startDate) ?>&end_date=<?= h($endDate) ?>&id_oli=<?= (int)$idOliFilter ?>&jenis=<?= h($jenisFilter) ?>"
        class="btn btn-success btn-sm"
    >
        <i class="fas fa-file-excel me-1"></i>
        Export Laporan Excel
    </a>

    <button
        type="button"
        class="btn btn-info btn-sm"
        hidden
        title="Fitur Solar Excel sementara dinonaktifkan"
    >
        <i class="fas fa-gas-pump me-1"></i>
        Solar Excel
    </button>

    <a
        href="../../index.php"
        class="btn btn-outline-light btn-sm"
    >
        Home
    </a>

</div>

        </div>

    </div>


    <div class="body-card">

        <?php if (($syncBeli['inserted'] ?? 0) > 0): ?>

            <div class="alert alert-success">
                <?= (int)$syncBeli['inserted'] ?>
                pembelian oli otomatis masuk ke stok.
            </div>

        <?php endif; ?>


        <?php if (isset($_SESSION['success'])): ?>

            <div class="alert alert-success">
                <?= h($_SESSION['success']) ?>
            </div>

            <?php unset($_SESSION['success']); ?>

        <?php endif; ?>


        <?php if (isset($_SESSION['error'])): ?>

            <div class="alert alert-danger">
                <?= h($_SESSION['error']) ?>
            </div>

            <?php unset($_SESSION['error']); ?>

        <?php endif; ?>


        <div class="row g-3 mb-4">

            <div class="col-md-4">

                <div class="stat">

                    <div class="n">
                        <?= number_format($totalStok, 2) ?> L
                    </div>

                    <div class="l">
                        Total Stok Oli
                    </div>

                </div>

            </div>


            <div class="col-md-4">

                <div class="stat">

                    <div class="n">
                        <?= count($masterOli) ?>
                    </div>

                    <div class="l">
                        Jenis Oli
                    </div>

                </div>

            </div>


            <div class="col-md-4">

                <div class="stat">

                    <div class="n">
                        <?= number_format($totalPemakaianBulan, 2) ?> L
                    </div>

                    <div class="l">
                        Pemakaian Periode Filter
                    </div>

                </div>

            </div>

        </div>


        <div class="row g-2 mb-4">

            <?php foreach ($masterOli as $o): ?>

                <div class="col-md-4">

                    <div class="saldo-card">

                        <div class="fw-bold">
                            <?= h($o['nama_oli']) ?>
                        </div>

                        <div style="font-size:22px;font-weight:700;">
                            <?= number_format((float)$o['saldo'], 2) ?> Liter
                        </div>

                    </div>

                </div>

            <?php endforeach; ?>

        </div>


<div class="rekap-keluar-wrap mb-4">
    <div class="rekap-keluar-judul">REKAP PENGELUARAN OLI PER KENDARAAN</div>
    <div class="rekap-keluar-info">Periode <?= date('d/m/Y', strtotime($startDate)) ?> s/d <?= date('d/m/Y', strtotime($endDate)) ?> | Sesuai filter jenis oli dan transaksi (hanya transaksi aktif).</div>
    <table class="table table-bordered table-sm mb-0">
        <thead>
            <tr><th style="width:10%;text-align:center;">No</th><th>KENDARAAN</th><th style="width:28%;text-align:right;">Keluar (L)</th></tr>
        </thead>
        <tbody>
        <?php foreach ($rekapKeluarKendaraan as $i => $rekap): ?>
            <tr>
                <td style="text-align:center;"><?= $i + 1 ?></td>
                <td><?= h($rekap['plat']) ?></td>
                <td style='text-align:right;'><?= number_format((float)$rekap['total_keluar'], 2) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rekapKeluarKendaraan): ?>
            <tr><td colspan="3" style="text-align:center;">Tidak ada pengeluaran untuk kendaraan pada filter ini.</td></tr>
        <?php endif; ?>
        </tbody>
        <tfoot>
            <tr><td colspan="2">TOTAL KELUAR KENDARAAN</td><td style='text-align:right;'><?= number_format((float)$totalKeluarKendaraan, 2) ?></td></tr>
            <tr><td colspan="2">TOTAL KELUAR NONKENDARAAN</td><td style='text-align:right;'><?= number_format((float)$totalKeluarNonKendaraan, 2) ?></td></tr>
            <tr class="rekap-keluar-total"><td colspan="2">TOTAL PENGELUARAN KESELURUHAN</td><td style='text-align:right;'><?= number_format((float)$totalKeluarKeseluruhan, 2) ?></td></tr>
        </tfoot>
    </table>
</div>

        <form
            class="row g-2 mb-3"
            method="get"
        >

            <div class="col-lg-2 col-md-6">

                <label class="small fw-bold">
                    Start Date
                </label>

                <input
                    type="date"
                    name="start_date"
                    class="form-control"
                    value="<?= h($startDate) ?>"
                >

            </div>


            <div class="col-lg-2 col-md-6">

                <label class="small fw-bold">
                    End Date
                </label>

                <input
                    type="date"
                    name="end_date"
                    class="form-control"
                    value="<?= h($endDate) ?>"
                >

            </div>


            <div class="col-lg-3 col-md-6">

                <label class="small fw-bold">
                    Jenis Oli
                </label>

                <select
                    name="id_oli"
                    class="form-select"
                >

                    <option value="">
                        Semua Oli
                    </option>

                    <?php foreach ($masterOli as $o): ?>

                        <option
                            value="<?= (int)$o['id_oli'] ?>"
                            <?= $idOliFilter === (int)$o['id_oli']
                                ? 'selected'
                                : ''
                            ?>
                        >
                            <?= h($o['nama_oli']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <div class="col-lg-3 col-md-6">

                <label class="small fw-bold">
                    Jenis Transaksi
                </label>

                <select
                    name="jenis"
                    class="form-select"
                >

                    <option value="">
                        Semua
                    </option>

                    <?php
                    foreach (
                        ['STOK_AWAL','PEMBELIAN','PEMAKAIAN']
                        as $j
                    ):
                    ?>

                        <option
                            value="<?= h($j) ?>"
                            <?= $jenisFilter === $j
                                ? 'selected'
                                : ''
                            ?>
                        >
                            <?= h(labelMutasi($j)) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <div class="col-lg-2 d-flex align-items-end gap-2">

                <button class="btn btn-warning">
                    Tampilkan
                </button>

                <a
                    href="master_oli.php"
                    class="btn btn-outline-secondary"
                >
                    Reset
                </a>

            </div>

        </form>


        <div class="small text-muted mb-3">
            Menampilkan transaksi
            <?= date('d/m/Y', strtotime($startDate)) ?>
            s/d
            <?= date('d/m/Y', strtotime($endDate)) ?>.
            Saldo bagian atas tetap saldo keseluruhan saat ini.
        </div>


        <div class="table-responsive">

            <table class="table table-bordered table-hover">

                <thead>

                <tr>
                    <th>Tanggal</th>
                    <th>Jenis Oli</th>
                    <th>Transaksi</th>
                    <th>Masuk</th>
                    <th>Keluar</th>
                    <th>Tujuan</th>
                    <th>Referensi</th><th>Terakhir Ganti Oli</th><th>KM Sebelumnya</th><th>Ganti Oli Baru</th><th>KM Saat Ini</th><th>Selisih KM</th>
                    <th>Keterangan</th>
                    <th>User</th>
                    <th>Aksi</th>
                </tr>

                </thead>


                <tbody>

                <?php $oliEditModals = []; ?>
                <?php if ($result->num_rows): ?>

                    <?php while ($r = $result->fetch_assoc()): ?>

                        <?php
                        $isPembelian =
                            ($r['source_type'] ?? '') === 'PEMBELIAN';
                        ?>

                        <tr>

                            <td>
                                <?= date('d/m/Y', strtotime($r['tanggal'])) ?>
                            </td>

                            <td>
                                <b><?= h($r['nama_oli']) ?></b>
                            </td>

                            <td>
                                <?= h(labelMutasi($r['jenis_mutasi'])) ?>
                            </td>

                            <td class="text-success fw-bold">
                                <?= $r['jenis_transaksi'] === 'MASUK'
                                    ? '+ ' . number_format((float)$r['jumlah'], 2) . ' L'
                                    : '-'
                                ?>
                            </td>

                            <td class="text-danger fw-bold">
                                <?= $r['jenis_transaksi'] === 'KELUAR'
                                    ? '- ' . number_format((float)$r['jumlah'], 2) . ' L'
                                    : '-'
                                ?>
                            </td>

                            <td>
                                <?php if ($r['jenis_mutasi'] === 'PEMAKAIAN'): ?>
                                    <?= h($r['tujuan_tipe'] ?: '-') ?>
                                    <br>
                                    <small><?= h($r['tujuan_nama'] ?: '-') ?></small><?php if ($r['tujuan_tipe']==='KENDARAAN'): ?><br><small><?= h($r['driver_tetap'] ?? ($driverByPlate[$r['tujuan_nama']] ?? '-')) ?></small><?php endif; ?>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= h($r['no_referensi'] ?: '-') ?>
                            </td>

                            <td><?= $r['tujuan_tipe']==='KENDARAAN' && $r['terakhir_ganti_oli']!==null ? date('d/m/Y', strtotime($r['terakhir_ganti_oli'])) : '-' ?></td>
                            <td><?= $r['tujuan_tipe']==='KENDARAAN' && $r['km_sebelumnya']!==null ? number_format((int)$r['km_sebelumnya'],0,',','.') : '-' ?></td>
                            <td><?= $r['tujuan_tipe']==='KENDARAAN' && $r['ganti_oli_baru']!==null ? date('d/m/Y', strtotime($r['ganti_oli_baru'])) : '-' ?></td>
                            <td><?= $r['tujuan_tipe']==='KENDARAAN' && $r['km_saat_ini']!==null ? number_format((int)$r['km_saat_ini'],0,',','.') : '-' ?></td>
                            <td><?= $r['tujuan_tipe']==='KENDARAAN' && $r['selisih_km']!==null ? number_format((int)$r['selisih_km'],0,',','.') : '-' ?></td>
                            <td>
                                <?= h($r['keterangan'] ?: '-') ?>
                            </td>

                            <td>
                                <?= h($r['created_by'] ?: '-') ?>
                            </td>

                            <td>

                                <?php if ($isPembelian): ?>

                                    <button
                                        class="btn btn-outline-secondary btn-sm"
                                        disabled
                                    >
                                        Pembelian
                                    </button>

                                <?php else: ?>

                                    <div class="d-flex gap-1">

                                        <button
                                            class="btn btn-warning btn-sm"
                                            data-bs-toggle="modal"
                                            data-bs-target="#editModal<?= (int)$r['id_riwayat'] ?>"
                                        >
                                            Edit
                                        </button>

                                        <!-- ===== TOMBOL DELETE ===== -->
                                        <form
                                            method="post"
                                            class="d-inline"
                                            onsubmit="return confirm('Hapus transaksi ini?\n\nOli: <?= h(addslashes($r['nama_oli'])) ?>\nJumlah: <?= number_format((float)$r['jumlah'], 2) ?> L\nTanggal: <?= date('d/m/Y', strtotime($r['tanggal'])) ?>\n\nTindakan ini tidak dapat dibatalkan.');"
                                        >
                                            <input
                                                type="hidden"
                                                name="id_riwayat"
                                                value="<?= (int)$r['id_riwayat'] ?>"
                                            >
                                            <button
                                                type="submit"
                                                name="delete_transaksi"
                                                class="btn btn-danger btn-sm"
                                            >
                                                Hapus
                                            </button>
                                        </form>

                                    </div>

                                <?php endif; ?>

                            </td>

                        </tr>


                        <?php if (!$isPembelian): ob_start(); ?>

                        <div
                            class="modal fade"
                            id="editModal<?= (int)$r['id_riwayat'] ?>"
                            tabindex="-1"
                        >

                            <div class="modal-dialog modal-lg">

                                <div class="modal-content">

                                    <form method="post">

                                        <div class="modal-header bg-warning">

                                            <h5 class="modal-title">
                                                Edit Transaksi Oli
                                            </h5>

                                            <button
                                                type="button"
                                                class="btn-close"
                                                data-bs-dismiss="modal"
                                            ></button>

                                        </div>


                                        <div class="modal-body">

                                            <input
                                                type="hidden"
                                                name="id_riwayat"
                                                value="<?= (int)$r['id_riwayat'] ?>"
                                            >

                                            <div class="row g-3">

                                                <div class="col-md-6">

                                                    <label class="fw-bold">
                                                        Tanggal
                                                    </label>

                                                    <input
                                                        type="date"
                                                        name="tanggal"
                                                        class="form-control"
                                                        value="<?= h($r['tanggal']) ?>"
                                                        required
                                                    >

                                                </div>


                                                <div class="col-md-6">

                                                    <label class="fw-bold">
                                                        Jenis Oli
                                                    </label>

                                                    <select
                                                        name="id_oli"
                                                        class="form-select"
                                                        required
                                                    >

                                                        <?php foreach ($masterOli as $o): ?>

                                                            <option
                                                                value="<?= (int)$o['id_oli'] ?>"
                                                                <?= (int)$r['id_oli'] === (int)$o['id_oli']
                                                                    ? 'selected'
                                                                    : ''
                                                                ?>
                                                            >
                                                                <?= h($o['nama_oli']) ?>
                                                            </option>

                                                        <?php endforeach; ?>

                                                    </select>

                                                </div>


                                                <div class="col-md-6">

                                                    <label class="fw-bold">
                                                        Transaksi
                                                    </label>

                                                    <select
                                                        name="jenis_mutasi"
                                                        class="form-select editJenis"
                                                        required
                                                    >

                                                        <option
                                                            value="STOK_AWAL"
                                                            <?= $r['jenis_mutasi'] === 'STOK_AWAL'
                                                                ? 'selected'
                                                                : ''
                                                            ?>
                                                        >
                                                            Stok Awal
                                                        </option>

                                                        <option
                                                            value="PEMAKAIAN"
                                                            <?= $r['jenis_mutasi'] === 'PEMAKAIAN'
                                                                ? 'selected'
                                                                : ''
                                                            ?>
                                                        >
                                                            Pemakaian Operasional
                                                        </option>

                                                    </select>

                                                </div>


                                                <div class="col-md-6">

                                                    <label class="fw-bold">
                                                        Jumlah (Liter)
                                                    </label>

                                                    <input
                                                        type="number"
                                                        step="0.01"
                                                        min="0.01"
                                                        name="jumlah"
                                                        class="form-control"
                                                        value="<?= h($r['jumlah']) ?>"
                                                        required
                                                    >

                                                </div>


                                                <div class="col-md-6 editTujuanWrap">
                                                    <label class="fw-bold">Dipakai Untuk</label>
                                                    <select name="tujuan_tipe" class="form-select editTujuanTipe">
                                                        <option value="">-- Pilih --</option>
                                                        <?php foreach (['MESIN'=>'Mesin Pabrik','KENDARAAN'=>'Kendaraan','LAINNYA'=>'Lainnya'] as $t=>$label): ?>
                                                            <option value="<?= h($t) ?>" <?= $r['tujuan_tipe'] === $t ? 'selected' : '' ?>><?= h($label) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div class="col-md-6 editTujuanWrap">
                                                    <label class="fw-bold editTujuanLabel">Nama Tujuan</label>
                                                    <select name="tujuan_id" class="form-select editTujuanMaster" data-id-lama="<?= (int)($r['id_mobil'] ?? 0) ?>" data-driver-lama="<?= h($r['driver_tetap'] ?? '') ?>" data-tipe-lama="<?= h($r['tujuan_tipe']) ?>" data-nama-lama="<?= h($r['tujuan_nama']) ?>" disabled></select>
                                                    <input name="tujuan_nama" class="form-control editTujuanManual" value="<?= $r['tujuan_tipe'] === 'LAINNYA' ? h($r['tujuan_nama']) : '' ?>" disabled hidden>
                                                </div>

<div class="col-12 oliKmPanel" hidden><div class="border rounded p-3"><div class="row g-3"><div class="col-md-6"><input class="form-control oliDriver" aria-label="Nama pengemudi" readonly></div><div class="col-md-6"><label class="fw-bold">Terakhir Ganti Oli</label><input type="date" name="terakhir_ganti_oli" class="form-control" value="<?= h($r['terakhir_ganti_oli'] ?? '') ?>"></div><div class="col-md-6"><label class="fw-bold">KM Sebelumnya</label><input type="number" name="km_sebelumnya" class="form-control" min="0" step="1" max="2147483647" value="<?= h($r['km_sebelumnya'] ?? '') ?>"></div><div class="col-md-6"><label class="fw-bold">Ganti Oli Baru</label><input type="date" name="ganti_oli_baru" class="form-control" value="<?= h($r['ganti_oli_baru'] ?? '') ?>"></div><div class="col-md-6"><label class="fw-bold">KM Saat Ini</label><input type="number" name="km_saat_ini" class="form-control" min="0" step="1" max="2147483647" value="<?= h($r['km_saat_ini'] ?? '') ?>"></div><div class="col-md-6"><label class="fw-bold">Selisih KM</label><input type="number" name="selisih_km" class="form-control" min="0" step="1" max="2147483647" readonly value="<?= h($r['selisih_km'] ?? '') ?>"></div><div class="col-12 small text-danger oliKmError" role="status"></div></div></div></div>
                                                <div class="col-md-6">

                                                    <label class="fw-bold">
                                                        Referensi
                                                    </label>

                                                    <input
                                                        name="no_referensi"
                                                        class="form-control"
                                                        value="<?= h($r['no_referensi']) ?>"
                                                    >

                                                </div>


                                                <div class="col-md-6">

                                                    <label class="fw-bold">
                                                        Keterangan
                                                    </label>

                                                    <input
                                                        name="keterangan"
                                                        class="form-control"
                                                        value="<?= h($r['keterangan']) ?>"
                                                    >

                                                </div>

                                            </div>

                                        </div>


                                        <div class="modal-footer">

                                            <button
                                                type="button"
                                                class="btn btn-secondary"
                                                data-bs-dismiss="modal"
                                            >
                                                Batal
                                            </button>

                                            <button
                                                name="update_transaksi"
                                                class="btn btn-warning"
                                            >
                                                Simpan Perubahan
                                            </button>

                                        </div>

                                    </form>

                                </div>

                            </div>

                        </div>

                        <?php $oliEditModals[] = ob_get_clean(); endif; ?>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td
                            colspan="15"
                            class="text-center text-muted py-4"
                        >
                            Tidak ada transaksi pada periode ini.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>


<?php echo implode("\n", $oliEditModals); ?>

<script
    src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"
></script>

<script>
const oliTujuanMaster = <?= json_encode(['MESIN'=>$mesinOli,'KENDARAAN'=>$mobilOli], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
document.querySelectorAll('.modal form').forEach(form => {
    const jenis = form.querySelector('.editJenis');
    const tipe = form.querySelector('.editTujuanTipe');
    const master = form.querySelector('.editTujuanMaster');
    const manual = form.querySelector('.editTujuanManual');
    const label = form.querySelector('.editTujuanLabel');
    if (!jenis || !tipe || !master || !manual) return;
    let previousType = null;
    function refresh() {
        const previousValue = master.value;
        const pakai = jenis.value === 'PEMAKAIAN';
        form.querySelectorAll('.editTujuanWrap').forEach(el => el.hidden = !pakai);
        tipe.disabled = !pakai; tipe.required = pakai;
        const dariMaster = pakai && ['MESIN','KENDARAAN'].includes(tipe.value);
        const lainnya = pakai && tipe.value === 'LAINNYA';
        master.style.display = dariMaster ? '' : 'none';
        manual.style.display = lainnya ? '' : 'none';
        master.hidden = !dariMaster; master.disabled = !dariMaster; master.required = dariMaster;
        manual.hidden = !lainnya; manual.disabled = !lainnya; manual.required = lainnya;
        label.textContent = tipe.value === 'MESIN' ? 'Pilih Mesin Pabrik' : tipe.value === 'KENDARAAN' ? 'Pilih Kendaraan' : 'Nama Tujuan';
        master.replaceChildren(new Option('-- Pilih --', ''));
        if (dariMaster) {
            const data = oliTujuanMaster[tipe.value] || [];
            const lama = master.dataset.tipeLama === tipe.value ? master.dataset.namaLama : '';
            let cocok = false;
            data.forEach(m => {
                const selected = tipe.value === 'KENDARAAN' && Number(master.dataset.idLama) > 0 ? master.dataset.tipeLama === tipe.value && String(m.id) === master.dataset.idLama : !!lama && m.nama === lama;
                if (selected) cocok = true;
                master.add(new Option(m.label, String(m.id), false, selected));
            });
            if (lama && !cocok) master.add(new Option(lama + ' (data historis)', 'historis', false, true));
            if (previousType === tipe.value && Array.from(master.options).some(o => o.value === previousValue)) master.value = previousValue;
        }
        previousType = dariMaster ? tipe.value : null;
    }
    tipe.addEventListener('change', refresh);
    jenis.addEventListener('change', refresh);
    form.closest('.modal').addEventListener('show.bs.modal', refresh);
    refresh();
});
</script>
<script src="oli_kendaraan.js?v=20261210-2"></script>
</body>
</html>