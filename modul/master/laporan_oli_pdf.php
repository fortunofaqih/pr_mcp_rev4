<?php
// laporan oli - versi cetak / PDF
session_start();

require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';
require_once __DIR__ . '/oli_helper.php';

if (($_SESSION['status'] ?? '') !== 'login') {
    header("location:../../login.php?pesan=belum_login");
    exit;
}

$user = $_SESSION['username'] ?? 'system';

oli_sync_master_barang($koneksi, $user);
oli_sync_pembelian($koneksi, $user);

/* =========================================================
   FILTER (sama persis dengan laporan_oli.php)
   ========================================================= */

$startDate = $_GET['start_date'] ?? '';
$endDate   = $_GET['end_date']   ?? '';

$bulan = isset($_GET['bulan'])
    ? max(1, min(12, (int)$_GET['bulan']))
    : (int)date('m');

$tahun = isset($_GET['tahun'])
    ? (int)$_GET['tahun']
    : (int)date('Y');

if ($startDate === '' || $endDate === '') {
    $startDate = sprintf('%04d-%02d-01', $tahun, $bulan);
    $endDate   = date('Y-m-t', strtotime($startDate));
}

if ($startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}

$idOliFilter = isset($_GET['id_oli'])
    ? (int)$_GET['id_oli']
    : 0;

$jenisFilter = isset($_GET['jenis'])
    ? trim($_GET['jenis'])
    : '';

/* =========================================================
   LABEL PERIODE & FILTER
   ========================================================= */

$periodeText = date('d/m/Y', strtotime($startDate))
    . ' s/d '
    . date('d/m/Y', strtotime($endDate));

$filterText = 'Semua Oli';

if ($idOliFilter > 0) {

    $stmt = $koneksi->prepare("
        SELECT nama_oli
        FROM master_oli
        WHERE id_oli = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $idOliFilter);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();

    if ($row) {
        $filterText = $row['nama_oli'];
    }

    $stmt->close();
}

/* =========================================================
   SALDO AKHIR PER OLI
   ========================================================= */

$saldoAkhirList = [];

$sqlSaldo = "
    SELECT
        o.id_oli,
        o.nama_oli,
        COALESCE(SUM(
            CASE
                WHEN r.jenis_transaksi = 'MASUK'  THEN  r.jumlah
                WHEN r.jenis_transaksi = 'KELUAR' THEN -r.jumlah
                ELSE 0
            END
        ), 0) AS saldo_akhir
    FROM master_oli o

    LEFT JOIN riwayat_oli r
        ON r.id_oli = o.id_oli
       AND r.status_transaksi = 'AKTIF'
       AND r.tanggal <= ?

    GROUP BY
        o.id_oli,
        o.nama_oli

    ORDER BY
        o.nama_oli ASC
";

$stmtSaldo = $koneksi->prepare($sqlSaldo);
$stmtSaldo->bind_param("s", $endDate);
$stmtSaldo->execute();

$resSaldo = $stmtSaldo->get_result();

while ($row = $resSaldo->fetch_assoc()) {
    $saldoAkhirList[] = $row;
}

$stmtSaldo->close();

/* =========================================================
   QUERY TRANSAKSI SESUAI FILTER
   ========================================================= */

$where = [
    "r.tanggal BETWEEN ? AND ?",
    "r.status_transaksi = 'AKTIF'"
];

$params = [$startDate, $endDate];
$types  = 'ss';

if ($idOliFilter > 0) {
    $where[]  = "r.id_oli = ?";
    $params[] = $idOliFilter;
    $types   .= 'i';
}

if ($jenisFilter !== '') {
    $where[]  = "r.jenis_mutasi = ?";
    $params[] = $jenisFilter;
    $types   .= 's';
}

$whereSql = 'WHERE ' . implode(' AND ', $where);

$sql = "
    SELECT
        r.*,
        o.nama_oli,
        COALESCE(NULLIF(TRIM(r.driver_tetap), ''), mm_id.driver_tetap, mm_plat.driver) AS driver_laporan
    FROM riwayat_oli r

    JOIN master_oli o
        ON o.id_oli = r.id_oli
    LEFT JOIN master_mobil mm_id
        ON r.tujuan_tipe = 'KENDARAAN' AND mm_id.id_mobil = r.id_mobil
    LEFT JOIN (
        SELECT plat_nomor, MAX(driver_tetap) AS driver
        FROM master_mobil GROUP BY plat_nomor HAVING COUNT(*) = 1
    ) mm_plat ON r.tujuan_tipe = 'KENDARAAN' AND r.id_mobil IS NULL
        AND mm_plat.plat_nomor COLLATE utf8mb4_general_ci = r.tujuan_nama COLLATE utf8mb4_general_ci

    $whereSql

    ORDER BY
        o.nama_oli ASC,
        r.tanggal ASC,
        r.id_riwayat ASC
";

$stmt = $koneksi->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();

$result = $stmt->get_result();

$rows = [];

while ($row = $result->fetch_assoc()) {
    $rows[] = $row;
}

$stmt->close();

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

/* =========================================================
   HELPERS
   ========================================================= */

function h($v)
{
    return htmlspecialchars(
        (string)$v,
        ENT_QUOTES,
        'UTF-8'
    );
}

function oliReportDate($v) {
    return $v === null || $v === '' || $v === '0000-00-00' ? '-' : date('d/m/Y', strtotime($v));
}
function oliReportKm($v) {
    return $v === null || $v === '' ? '-' : number_format((int)$v, 0, '', '.');
}

function labelOliMutasi($jenis)
{
    return [
        'STOK_AWAL' => 'Stok Awal',
        'PEMBELIAN' => 'Pembelian',
        'PEMAKAIAN' => 'Pemakaian Operasional'
    ][$jenis] ?? $jenis;
}
?>
<!doctype html>
<html lang="id">

<head>

<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Cetak Laporan Oli</title>

<style>

/* =========================================================
   PENGATURAN HALAMAN CETAK — A4 LANDSCAPE
   ========================================================= */
@page {
    size: A4 landscape;
    margin: 12mm 10mm 12mm 10mm;
}

* {
    box-sizing: border-box;
}

body {
    font-family: Calibri, Arial, sans-serif;
    font-size: 11px;
    color: #000;
    background: #fff;
    margin: 0;
    padding: 0;
}

/* Toolbar (hanya tampil di layar, tidak ikut tercetak) */
.no-print {
    background: #f4f7fb;
    border-bottom: 1px solid #d0d7e2;
    padding: 10px 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
}

.no-print .info {
    font-size: 12px;
    color: #555;
}

.no-print button,
.no-print a {
    border: none;
    border-radius: 6px;
    padding: 8px 14px;
    font-size: 13px;
    cursor: pointer;
    text-decoration: none;
    color: #fff;
    background: #8a4b08;
}

.no-print a.btn-secondary {
    background: #6c757d;
}

.no-print button:hover {
    opacity: .9;
}

/* Konten utama */
.page {
    padding: 10mm 10mm;
    max-width: 297mm;
    margin: 0 auto;
}

.title {
    text-align: center;
    font-size: 16px;
    font-weight: bold;
}

.sub {
    text-align: center;
    font-size: 12px;
}

/* ---------- Info saldo per kolom ---------- */
.saldo-table {
    border-collapse: collapse;
    width: 100%;
    margin: 12px 0 16px 0;
    table-layout: fixed;
}

.saldo-table td {
    border: 1px solid #8a4b08;
    background: #fff8e8;
    padding: 6px 4px;
    font-weight: bold;
    text-align: center;
    font-size: 11px;
    word-wrap: break-word;
}

/* ---------- Tabel detail ---------- */
.t thead { display: table-header-group; }
.t td, .t th { overflow-wrap: anywhere; }
.t {
    border-collapse: collapse;
    width: 100%;
    table-layout: fixed;
}

.t th {
    background: #8a4b08;
    color: #fff;
    border: 1px solid #000;
    padding: 4px 2px;
    text-align: center;
    font-size: 9px;
}

.t td {
    border: 1px solid #000;
    padding: 3px 2px;
    vertical-align: middle;
    font-size: 9px;
    word-wrap: break-word;
}

.center {
    text-align: center;
}

.right {
    text-align: right;
}

.bold {
    font-weight: bold;
}

.in {
    color: #008000;
    font-weight: bold;
}

.out {
    color: #c00000;
    font-weight: bold;
}

/* =========================================================
   SEMBUNYIKAN TOOLBAR SAAT CETAK
   ========================================================= */
@media print {
    .no-print {
        display: none !important;
    }

    .page {
        padding: 0;
        max-width: none;
    }

    body {
        font-size: 11px;
    }
}


.rekap-keluar-wrap { margin: 12px 0 18px; }
.rekap-keluar-judul { font-weight: bold; font-size: 12px; margin-bottom: 3px; }
.rekap-keluar-info { font-size: 11px; margin-bottom: 6px; }
.rekap-keluar-wrap table { border-collapse: collapse; width: 100%; }
.rekap-keluar-wrap th { background: #8a4b08; color: #fff; }
.rekap-keluar-wrap th, .rekap-keluar-wrap td { border: 1px solid #aaa; padding: 5px 8px; font-size: 11px; }
.rekap-keluar-wrap .rekap-keluar-totals td { font-weight: bold; background: #fff8e8; }
.rekap-keluar-wrap .rekap-keluar-total td { background: #f5d28b; }

/* Pisahkan bagian detail hanya pada cetak/PDF, bukan pratinjau layar. */
.detail-transaksi { margin-top: 18px; }
.detail-judul { font-size: 13px; margin: 0 0 4px; font-weight: bold; }
.detail-periode { font-size: 11px; margin: 0 0 8px; }

@media print {
    .detail-transaksi {
        page-break-before: always;
        break-before: page;
        margin-top: 0;
    }

    /* Tabel boleh berlanjut ke halaman baru, tetapi baris tetap utuh. */
    .rekap-keluar-wrap, .rekap-keluar-wrap table, .t, .t tbody {
        page-break-inside: auto;
        break-inside: auto;
    }
    .rekap-keluar-wrap thead, .t thead {
        display: table-header-group;
    }
    .rekap-keluar-wrap tr, .t tr, .saldo-table tr {
        page-break-inside: avoid;
        break-inside: avoid;
    }

    /* Tiga total hanya tampil sekali dan diupayakan tetap satu blok. */
    .rekap-keluar-totals {
        page-break-inside: avoid;
        break-inside: avoid;
    }
    .rekap-keluar-judul, .rekap-keluar-info, .detail-judul, .detail-periode {
        page-break-after: avoid;
        break-after: avoid;
    }
}

</style>

</head>

<body>


<!-- ===================================================== -->
<!-- TOOLBAR (tidak ikut tercetak)                          -->
<!-- ===================================================== -->
<div class="no-print">

    <div class="info">
        Pratinjau cetak — atur ukuran kertas <b>A4 Landscape</b>,
        lalu klik <b>Cetak / Save as PDF</b>.
    </div>

    <div style="display:flex;gap:8px;">

        <a
            href="master_oli.php"
            class="btn-secondary"
        >
            Kembali
        </a>

        <button onclick="window.print();">
            🖨 Cetak / Save as PDF
        </button>

    </div>

</div>


<!-- ===================================================== -->
<!-- HALAMAN LAPORAN                                        -->
<!-- ===================================================== -->
<div class="page">

    <div class="title">
        PT MUTIARA CAHAYA PLASTINDO
    </div>

    <div class="title">
        LAPORAN STOK & PEMAKAIAN OLI
    </div>

    <div class="sub">
        Periode <?= h($periodeText) ?>
    </div>

    <div class="sub">
        Filter: <?= h($filterText) ?>
        <?= $jenisFilter !== ''
            ? ' | Jenis: ' . h(labelOliMutasi($jenisFilter))
            : ''
        ?>
    </div>

    <br>


    <!-- ================================================= -->
    <!-- INFO SALDO AKHIR                                   -->
    <!-- ================================================= -->
    <?php if (count($saldoAkhirList)): ?>

    <table class="saldo-table">

    <tr>

        <?php foreach ($saldoAkhirList as $s): ?>

            <td>
                <?= h($s['nama_oli']) ?>
                =
                <?= number_format((float)$s['saldo_akhir'], 2) ?> L
            </td>

        <?php endforeach; ?>

    </tr>

    </table>

    <?php endif; ?>


<div class="rekap-keluar-wrap">
    <div class="rekap-keluar-judul">REKAP PENGELUARAN OLI PER KENDARAAN</div>
    <div class="rekap-keluar-info">Periode <?= date('d/m/Y', strtotime($startDate)) ?> s/d <?= date('d/m/Y', strtotime($endDate)) ?> | Sesuai filter jenis oli dan transaksi (hanya transaksi aktif).</div>
    <table class="rekap-keluar">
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
        <tbody class="rekap-keluar-totals">
            <tr><td colspan="2">TOTAL KELUAR KENDARAAN</td><td style='text-align:right;'><?= number_format((float)$totalKeluarKendaraan, 2) ?></td></tr>
            <tr><td colspan="2">TOTAL KELUAR NONKENDARAAN</td><td style='text-align:right;'><?= number_format((float)$totalKeluarNonKendaraan, 2) ?></td></tr>
            <tr class="rekap-keluar-total"><td colspan="2">TOTAL PENGELUARAN KESELURUHAN</td><td style='text-align:right;'><?= number_format((float)$totalKeluarKeseluruhan, 2) ?></td></tr>
        </tbody>
    </table>
</div>

    <!-- ================================================= -->
    <!-- DETAIL TRANSAKSI                                   -->
    <!-- ================================================= -->
    <section class="detail-transaksi">
        <div class="detail-judul">DETAIL TRANSAKSI OLI</div>
        <div class="detail-periode">Periode <?= h($periodeText) ?> | Filter: <?= h($filterText) ?><?= $jenisFilter !== '' ? ' | Jenis: ' . h(labelOliMutasi($jenisFilter)) : '' ?></div>
    <table class="t">

    <colgroup>
        <col style="width:3%;">
        <col style="width:7%;">
        <col style="width:9%;">
        <col style="width:10%;">
        <col style="width:6%;">
        <col style="width:6%;">
        <col style="width:11%;">
        <col style="width:8%;">
        <col style="width:7%;">
        <col style="width:6%;">
        <col style="width:7%;">
        <col style="width:6%;">
        <col style="width:6%;">
        <col style="width:8%;">
    </colgroup>

    <thead>
<tr>
    <th>No</th>
    <th>Tanggal</th>
    <th>Jenis Oli</th>
    <th>Jenis</th>
    <th>Masuk (L)</th>
    <th>Keluar (L)</th>
    <th>Tujuan</th>
    <th>Referensi</th>
    <th>Terakhir Ganti Oli</th>
    <th>KM Sebelumnya</th>
    <th>Ganti Oli Baru</th>
    <th>KM Saat Ini</th>
    <th>Selisih KM</th>
    <th>Keterangan</th>
</tr>
</thead>

    <tbody>

    <?php

    $no = 0;
    $lastIdOli = null;

    if (count($rows)):

        foreach ($rows as $r):

            $idOli = (int)$r['id_oli'];

            if ($lastIdOli !== $idOli) {
                $no = 1;
                $lastIdOli = $idOli;
            } else {
                $no++;
            }

            $tujuan = '-';

            if ($r['jenis_mutasi'] === 'PEMAKAIAN') {
                $tujuan = trim(
                    ($r['tujuan_tipe'] ?: '')
                    . ' - '
                    . ($r['tujuan_nama'] ?: ''),
                    ' -'
                );

                if ($r['tujuan_tipe'] === 'KENDARAAN' && trim((string)($r['driver_laporan'] ?? '')) !== '') {
                $tujuan .= ' / ' . $r['driver_laporan'];
            }
            if ($tujuan === '') {
                    $tujuan = '-';
                }
            }

    ?>

    <tr>

        <td class="center">
            <?= $no ?>
        </td>

        <td class="center">
            <?= date('d/m/Y', strtotime($r['tanggal'])) ?>
        </td>

        <td class="bold center">
            <?= h($r['nama_oli']) ?>
        </td>

        <td>
            <?= h(labelOliMutasi($r['jenis_mutasi'])) ?>
        </td>

        <td class="right in">
            <?= $r['jenis_transaksi'] === 'MASUK'
                ? number_format((float)$r['jumlah'], 2)
                : '-'
            ?>
        </td>

        <td class="right out">
            <?= $r['jenis_transaksi'] === 'KELUAR'
                ? number_format((float)$r['jumlah'], 2)
                : '-'
            ?>
        </td>

        <td>
            <?= h($tujuan) ?>
        </td>

        <td><?= h($r['no_referensi'] ?: '-') ?></td>
        <td class="center"><?= $r['tujuan_tipe'] === 'KENDARAAN' ? h(oliReportDate($r['terakhir_ganti_oli'])) : '-' ?></td>
        <td class="right"><?= $r['tujuan_tipe'] === 'KENDARAAN' ? h(oliReportKm($r['km_sebelumnya'])) : '-' ?></td>
        <td class="center"><?= $r['tujuan_tipe'] === 'KENDARAAN' ? h(oliReportDate($r['ganti_oli_baru'])) : '-' ?></td>
        <td class="right"><?= $r['tujuan_tipe'] === 'KENDARAAN' ? h(oliReportKm($r['km_saat_ini'])) : '-' ?></td>
        <td class="right"><?= $r['tujuan_tipe'] === 'KENDARAAN' ? h(oliReportKm($r['selisih_km'])) : '-' ?></td>
        <td>
            <?= h($r['keterangan'] ?: '-') ?>
        </td>

    </tr>

    <?php
        endforeach;

    else:
    ?>

    <tr>
        <td colspan="14" class="center">
            Tidak ada transaksi untuk filter yang dipilih.
        </td>
    </tr>

    <?php endif; ?>

    </tbody>

    </table>
    </section>

</div>


<!-- ===================================================== -->
<!-- AUTO PRINT (opsional)                                  -->
<!-- Aktifkan kalau mau langsung muncul dialog print        -->
<!-- ===================================================== -->
<!--
<script>
    window.addEventListener('load', function () {
        setTimeout(function () { window.print(); }, 400);
    });
</script>
-->

</body>

</html>