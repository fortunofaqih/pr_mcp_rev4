<?php
/**
 * report_asset.php
 * Export Data Aset IT (banyak aset, hasil filter) ke Excel
 * Format: XML Spreadsheet 2003 (murni PHP, tanpa library, tanpa HTML)
 *
 * REVISI: Filter tanggal sekarang berbasis tr_it_asset_history.tgl_kejadian
 *         (Interpretasi A - aset yang punya riwayat aktivitas di rentang tanggal)
 *         Sinkron dengan index.php
 */

session_start();
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

// Pastikan koneksi UTF-8 (opsional tapi disarankan untuk XML)
if (function_exists('mysqli_set_charset')) {
    @mysqli_set_charset($koneksi, 'utf8');
}

$role = $_SESSION['role'];
$nama = $_SESSION['nama'];

if (!in_array($role, ['administrator', 'it'])) {
    header("Location: ../../index.php");
    exit;
}

// ============================================================
// 1. LOGIKA FILTER
// ============================================================
$filter_kondisi   = $_GET['kondisi'] ?? '';
$filter_status    = $_GET['status'] ?? '';
$filter_lokasi    = $_GET['lokasi'] ?? '';
$filter_keyword   = $_GET['keyword'] ?? '';
$filter_tgl_awal  = $_GET['tanggal_awal'] ?? '';
$filter_tgl_akhir = $_GET['tanggal_akhir'] ?? '';

// Sanitasi filter tanggal
$safe_tgl_awal  = mysqli_real_escape_string($koneksi, $filter_tgl_awal);
$safe_tgl_akhir = mysqli_real_escape_string($koneksi, $filter_tgl_akhir);

$where = "WHERE 1=1";
if ($filter_kondisi) {
    $where .= " AND a.kondisi = '" . mysqli_real_escape_string($koneksi, $filter_kondisi) . "'";
}
if ($filter_status) {
    $where .= " AND a.status_asset = '" . mysqli_real_escape_string($koneksi, $filter_status) . "'";
}
if ($filter_lokasi) {
    $where .= " AND a.lokasi = '" . mysqli_real_escape_string($koneksi, $filter_lokasi) . "'";
}
if ($filter_keyword) {
    $kw = mysqli_real_escape_string($koneksi, $filter_keyword);
    $where .= " AND (a.kode_asset LIKE '%$kw%' OR a.nama_asset LIKE '%$kw%'
                  OR a.merk LIKE '%$kw%' OR a.serial_number LIKE '%$kw%'
                  OR a.pengguna LIKE '%$kw%')";
}

// ===== FILTER TANGGAL: Berdasarkan RIWAYAT (tr_it_asset_history.tgl_kejadian) =====
$where_history_date = "";
if ($filter_tgl_awal && $filter_tgl_akhir) {
    $where_history_date = " AND h.tgl_kejadian BETWEEN '$safe_tgl_awal' AND '$safe_tgl_akhir'";
    $where .= " AND EXISTS (
        SELECT 1 FROM tr_it_asset_history h
        WHERE h.id_asset = a.id_asset
        $where_history_date
    )";
} elseif ($filter_tgl_awal) {
    $where_history_date = " AND h.tgl_kejadian >= '$safe_tgl_awal'";
    $where .= " AND EXISTS (
        SELECT 1 FROM tr_it_asset_history h
        WHERE h.id_asset = a.id_asset
        $where_history_date
    )";
} elseif ($filter_tgl_akhir) {
    $where_history_date = " AND h.tgl_kejadian <= '$safe_tgl_akhir'";
    $where .= " AND EXISTS (
        SELECT 1 FROM tr_it_asset_history h
        WHERE h.id_asset = a.id_asset
        $where_history_date
    )";
}

// ============================================================
// 2. AMBIL DATA MASTER ASET
// ============================================================
$query_asset = "SELECT
                    a.id_asset, a.kode_asset, a.nama_asset, a.merk, a.model,
                    a.lokasi, a.keterangan_penempatan, a.pengguna,
                    a.kondisi, a.status_asset, a.keterangan,
                    a.departemen, a.serial_number
                FROM master_it_asset a
                $where
                ORDER BY a.nama_asset ASC, a.id_asset ASC";

$result_asset = mysqli_query($koneksi, $query_asset);

$assets = [];
while ($row = mysqli_fetch_assoc($result_asset)) {
    $assets[] = $row;
}

// ============================================================
// 3. AMBIL SELURUH RIWAYAT UNTUK SEMUA ASET (1x query)
// ============================================================
// Jika filter tanggal aktif, hanya ambil riwayat dalam rentang itu saja,
// supaya isi sheet Excel konsisten dengan filter yang dipilih user.
$history_map = [];
if (!empty($assets)) {
    $id_list = array_column($assets, 'id_asset');
    $id_list_str = implode(',', array_map('intval', $id_list));

    $history_date_clause = "";
    if ($filter_tgl_awal && $filter_tgl_akhir) {
        $history_date_clause = " AND h.tgl_kejadian BETWEEN '$safe_tgl_awal' AND '$safe_tgl_akhir'";
    } elseif ($filter_tgl_awal) {
        $history_date_clause = " AND h.tgl_kejadian >= '$safe_tgl_awal'";
    } elseif ($filter_tgl_akhir) {
        $history_date_clause = " AND h.tgl_kejadian <= '$safe_tgl_akhir'";
    }

    $query_history = "SELECT
                        h.id_history, h.id_asset, h.kondisi_sesudah,
                        h.tgl_kejadian, h.keterangan,
                        h.lokasi_sesudah, h.pengguna_sesudah,
                        h.keterangan_penempatan_sesudah
                      FROM tr_it_asset_history h
                      WHERE h.id_asset IN ($id_list_str)
                      $history_date_clause
                      ORDER BY h.id_asset ASC, h.tgl_kejadian ASC, h.id_history ASC";

    $result_history = mysqli_query($koneksi, $query_history);
    while ($h = mysqli_fetch_assoc($result_history)) {
        $history_map[$h['id_asset']][] = $h;
    }
}

// ============================================================
// 4. HEADER DOWNLOAD EXCEL
// ============================================================
$filename = 'Laporan_Aset_IT_' . date('Ymd_His') . '.xls';
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');
header('Pragma: public');

function xval($v)
{
    return htmlspecialchars((string) ($v ?? ''), ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

// ============================================================
// 5. SUSUN LABEL FILTER (di-escape untuk XML)
// ============================================================
$filter_labels = [];
if ($filter_kondisi)    $filter_labels[] = "Kondisi: $filter_kondisi";
if ($filter_status)     $filter_labels[] = "Status: $filter_status";
if ($filter_lokasi)     $filter_labels[] = "Lokasi: $filter_lokasi";
if ($filter_keyword)    $filter_labels[] = "Keyword: $filter_keyword";

// Label tanggal khusus: sekarang berbasis riwayat
if ($filter_tgl_awal && $filter_tgl_akhir) {
    $filter_labels[] = "Tgl Riwayat: " . date('d/m/Y', strtotime($filter_tgl_awal)) . " s/d " . date('d/m/Y', strtotime($filter_tgl_akhir));
} elseif ($filter_tgl_awal) {
    $filter_labels[] = "Tgl Riwayat Sejak: " . date('d/m/Y', strtotime($filter_tgl_awal));
} elseif ($filter_tgl_akhir) {
    $filter_labels[] = "Tgl Riwayat Sampai: " . date('d/m/Y', strtotime($filter_tgl_akhir));
}

$filter_text = $filter_labels ? implode(' | ', $filter_labels) : 'Semua data';

// ============================================================
// 6. OUTPUT XML (semua via echo, TANPA closing tag PHP)
// ============================================================
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<?mso-application progid="Excel.Sheet"?>' . "\n";
?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
          xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"
          xmlns:x="urn:schemas-microsoft-com:office:excel"
          xmlns:o="urn:schemas-microsoft-com:office:office">

<Styles>
  <!-- Filter bar: tanpa warna -->
  <Style ss:ID="s_filter">
    <Font ss:Bold="1" ss:Size="10" ss:FontName="Arial"></Font>
    <Alignment ss:Vertical="Center"/>
    <Borders>
      <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
    </Borders>
  </Style>

  <!-- Header aset: SATU-SATUNYA yang berwarna (kuning muda) -->
  <Style ss:ID="s_asset_header">
    <Font ss:Bold="1" ss:Size="11" ss:FontName="Arial"/>
    <Interior ss:Color="#FFF2CC" ss:Pattern="Solid"/>
    <Alignment ss:Vertical="Center"/>
    <Borders>
      <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
    </Borders>
  </Style>

  <!-- Label info: tanpa warna -->
  <Style ss:ID="s_info_label">
    <Font ss:Bold="1" ss:Size="9" ss:FontName="Arial"/>
    <Alignment ss:Vertical="Center"/>
    <Borders>
      <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
    </Borders>
  </Style>

  <!-- Value info: tanpa warna -->
  <Style ss:ID="s_info_value">
    <Font ss:Size="9" ss:FontName="Arial"/>
    <Alignment ss:Vertical="Center"/>
    <Borders>
      <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
    </Borders>
  </Style>

  <!-- Judul section (riwayat): tanpa warna, hanya bold -->
  <Style ss:ID="s_section_title">
    <Font ss:Bold="1" ss:Size="9" ss:FontName="Arial"/>
    <Alignment ss:Vertical="Center"/>
    <Borders>
      <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
    </Borders>
  </Style>

  <!-- Header tabel riwayat: tanpa warna, teks hitam bold -->
  <Style ss:ID="s_th">
    <Font ss:Bold="1" ss:Size="9" ss:FontName="Arial"/>
    <Alignment ss:Horizontal="Center" ss:Vertical="Center" ss:WrapText="1"/>
    <Borders>
      <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
      <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#999"/>
    </Borders>
  </Style>

  <!-- Sel tabel: tanpa warna -->
  <Style ss:ID="s_td">
    <Font ss:Size="9" ss:FontName="Arial"/>
    <Alignment ss:Vertical="Top" ss:WrapText="1"/>
    <Borders>
      <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
      <Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CCC"/>
    </Borders>
  </Style>

  <!-- Spacer: tanpa warna -->
  <Style ss:ID="s_spacer">
    <Interior ss:Color="#FFFFFF" ss:Pattern="Solid"/>
  </Style>
</Styles>

<Worksheet ss:Name="Laporan Aset IT">
<Table ss:DefaultColumnWidth="80">

  <Column ss:Index="1" ss:Width="120"/>
  <Column ss:Index="2" ss:Width="200"/>
  <Column ss:Index="3" ss:Width="200"/>
  <Column ss:Index="4" ss:Width="200"/>
  <Column ss:Index="5" ss:Width="120"/>
  <Column ss:Index="6" ss:Width="200"/>

  <!-- Ringkasan filter yang diterapkan (di-escape untuk XML) -->
  <Row ss:Height="20">
    <Cell ss:StyleID="s_filter" ss:MergeAcross="5">
      <Data ss:Type="String">Filter diterapkan: <?= xval($filter_text) ?></Data>
    </Cell>
  </Row>
  <Row ss:Height="8"><Cell ss:StyleID="s_spacer" ss:MergeAcross="5"><Data ss:Type="String"></Data></Cell></Row>

  <?php
  $no_asset = 1;
  foreach ($assets as $asset):
      $id_asset = $asset['id_asset'];
      $riwayat  = $history_map[$id_asset] ?? [];
  ?>

  <!-- ================= HEADER ASET (KUNING MUDA) ================= -->
  <Row ss:Height="22">
    <Cell ss:StyleID="s_asset_header" ss:MergeAcross="5">
      <Data ss:Type="String"><?= $no_asset++ ?>. <?= xval($asset['nama_asset'] ?: '-') ?> (<?= xval($asset['kode_asset'] ?: '-') ?>)<?php if (!empty($asset['merk'])): ?> — <?= xval($asset['merk']) ?> <?= xval($asset['model'] ?: '') ?><?php endif; ?></Data>
    </Cell>
  </Row>

  <!-- ================= INFO UTAMA ASET ================= -->
  <Row ss:Height="18">
    <Cell ss:StyleID="s_info_label"><Data ss:Type="String">Status</Data></Cell>
    <Cell ss:StyleID="s_info_value" ss:MergeAcross="5"><Data ss:Type="String"><?= xval($asset['status_asset'] ?: '-') ?></Data></Cell>
  </Row>
  <Row ss:Height="18">
    <Cell ss:StyleID="s_info_label"><Data ss:Type="String">Lokasi Saat Ini</Data></Cell>
    <Cell ss:StyleID="s_info_value" ss:MergeAcross="5"><Data ss:Type="String"><?= xval($asset['lokasi'] ?: '-') ?></Data></Cell>
  </Row>
  <Row ss:Height="18">
    <Cell ss:StyleID="s_info_label"><Data ss:Type="String">Keterangan Penempatan</Data></Cell>
    <Cell ss:StyleID="s_info_value" ss:MergeAcross="5"><Data ss:Type="String"><?= xval($asset['keterangan_penempatan'] ?: '-') ?></Data></Cell>
  </Row>

  <!-- Pengguna + Departemen: 3 kolom + 3 kolom = 6 kolom -->
  <Row ss:Height="18">
    <Cell ss:StyleID="s_info_label"><Data ss:Type="String">Pengguna</Data></Cell>
    <Cell ss:StyleID="s_info_value" ss:MergeAcross="1"><Data ss:Type="String"><?= xval($asset['pengguna'] ?: '-') ?></Data></Cell>
    <Cell ss:StyleID="s_info_label"><Data ss:Type="String">Departemen</Data></Cell>
    <Cell ss:StyleID="s_info_value" ss:MergeAcross="1"><Data ss:Type="String"><?= xval($asset['departemen'] ?: '-') ?></Data></Cell>
  </Row>

  <!-- Kondisi + Serial Number: 3 kolom + 3 kolom = 6 kolom -->
  <Row ss:Height="18">
    <Cell ss:StyleID="s_info_label"><Data ss:Type="String">Kondisi Saat Ini</Data></Cell>
    <Cell ss:StyleID="s_info_value" ss:MergeAcross="1"><Data ss:Type="String"><?= xval($asset['kondisi'] ?: '-') ?></Data></Cell>
    <Cell ss:StyleID="s_info_label"><Data ss:Type="String">Serial Number</Data></Cell>
    <Cell ss:StyleID="s_info_value" ss:MergeAcross="1"><Data ss:Type="String"><?= xval($asset['serial_number'] ?: '-') ?></Data></Cell>
  </Row>

  <Row ss:Height="18">
    <Cell ss:StyleID="s_info_label"><Data ss:Type="String">Keterangan</Data></Cell>
    <Cell ss:StyleID="s_info_value" ss:MergeAcross="5"><Data ss:Type="String"><?= xval($asset['keterangan'] ?: '-') ?></Data></Cell>
  </Row>

  <!-- ================= RIWAYAT MUTASI ================= -->
  <Row ss:Height="18">
    <Cell ss:StyleID="s_section_title" ss:MergeAcross="5">
      <Data ss:Type="String">Riwayat Mutasi / Perubahan Kondisi &amp; Perpindahan<?php if ($filter_tgl_awal || $filter_tgl_akhir): ?> (dalam rentang filter)<?php endif; ?></Data>
    </Cell>
  </Row>
  <Row ss:Height="20">
    <Cell ss:StyleID="s_th"><Data ss:Type="String">No</Data></Cell>
    <Cell ss:StyleID="s_th"><Data ss:Type="String">Tanggal</Data></Cell>
    <Cell ss:StyleID="s_th"><Data ss:Type="String">Kondisi</Data></Cell>
    <Cell ss:StyleID="s_th"><Data ss:Type="String">Lokasi</Data></Cell>
    <Cell ss:StyleID="s_th" ss:MergeAcross="2"><Data ss:Type="String">Pengguna / Keterangan</Data></Cell>
  </Row>

  <?php if (empty($riwayat)): ?>
    <Row ss:Height="18">
      <Cell ss:StyleID="s_td" ss:MergeAcross="5">
        <Data ss:Type="String"><?php if ($filter_tgl_awal || $filter_tgl_akhir): ?>Tidak ada riwayat dalam rentang tanggal filter.<?php else: ?>Tidak ada riwayat mutasi.<?php endif; ?></Data>
      </Cell>
    </Row>
  <?php else: ?>
    <?php $no_riwayat = 1; ?>
    <?php foreach ($riwayat as $r): ?>
      <Row ss:Height="18">
        <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $no_riwayat++ ?></Data></Cell>
        <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $r['tgl_kejadian'] ? date('d/m/Y', strtotime($r['tgl_kejadian'])) : '-' ?></Data></Cell>
        <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= xval($r['kondisi_sesudah'] ?: '-') ?></Data></Cell>
        <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= xval($r['lokasi_sesudah'] ?: '-') ?></Data></Cell>
        <Cell ss:StyleID="s_td" ss:MergeAcross="2">
          <Data ss:Type="String"><?php
            $ket = [];
            if (!empty($r['pengguna_sesudah'])) {
                $ket[] = 'Pengguna: ' . $r['pengguna_sesudah'];
            }
            if (!empty($r['keterangan_penempatan_sesudah'])) {
                $ket[] = 'Penempatan: ' . $r['keterangan_penempatan_sesudah'];
            }
            if (!empty($r['keterangan'])) {
                $ket[] = $r['keterangan'];
            }
            echo xval(implode(' | ', $ket) ?: '-');
          ?></Data>
        </Cell>
      </Row>
    <?php endforeach; ?>
  <?php endif; ?>

  <!-- Spacer antar aset -->
  <Row ss:Height="10"><Cell ss:StyleID="s_spacer" ss:MergeAcross="5"><Data ss:Type="String"></Data></Cell></Row>

  <?php endforeach; ?>

</Table>
</Worksheet>
</Workbook>