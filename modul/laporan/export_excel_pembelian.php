<?php
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

// Tangkap filter existing + petugas dari Buku Pembelian Admin/Finance.
$abjad = isset($_GET['abjad']) ? mysqli_real_escape_string($koneksi, (string)$_GET['abjad']) : '';
$tgl_min = isset($_GET['tgl_min']) ? mysqli_real_escape_string($koneksi, (string)$_GET['tgl_min']) : '';
$tgl_max = isset($_GET['tgl_max']) ? mysqli_real_escape_string($koneksi, (string)$_GET['tgl_max']) : '';
$keyword = isset($_GET['keyword']) ? mysqli_real_escape_string($koneksi, (string)$_GET['keyword']) : '';
$filter_petugas = isset($_GET['id_user_beli']) ? (int)$_GET['id_user_beli'] : 0;

$esc = static function ($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

// SQL Filter: tetap menggunakan tanggal nota dan seluruh data sesuai filter.
$filter_sql = " WHERE 1=1 ";
if ($abjad != '' && $abjad != 'ALL') { $filter_sql .= " AND p.nama_barang_beli LIKE '$abjad%' "; }
if ($tgl_min != '' && $tgl_max != '') { $filter_sql .= " AND p.tgl_beli_barang BETWEEN '$tgl_min' AND '$tgl_max' "; }
if ($keyword != '') { $filter_sql .= " AND (p.nama_barang_beli LIKE '%$keyword%' OR p.supplier LIKE '%$keyword%' OR p.plat_nomor LIKE '%$keyword%') "; }
if ($filter_petugas > 0) { $filter_sql .= " AND p.id_user_beli = $filter_petugas "; }

// REV3: p.* mencakup prb_satuan_aktual.
// Ambil maksimal satu master untuk setiap baris pembelian agar nama master ganda
// tidak menggandakan transaksi atau GRAND TOTAL. Satuan master hanya yang aktif,
// sesuai Buku Pembelian Admin/Finance. Merk lama tetap dapat memakai master nonaktif.
$sql = "SELECT p.*,
               (SELECT m.merk FROM master_barang m
                WHERE m.nama_barang = p.nama_barang_beli
                ORDER BY (m.status_aktif = 'AKTIF') DESC, m.id_barang ASC LIMIT 1) AS merk_master,
               (SELECT m.satuan FROM master_barang m
                WHERE m.nama_barang = p.nama_barang_beli AND m.status_aktif = 'AKTIF'
                ORDER BY m.id_barang ASC LIMIT 1) AS satuan_master
        FROM pembelian p
        $filter_sql
        ORDER BY p.tgl_beli_barang DESC";
$query = mysqli_query($koneksi, $sql);
if (!$query) {
    http_response_code(500);
    exit('Gagal mengambil data pembelian.');
}

// Header untuk Excel (format HTML .xls existing).
header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
header("Content-Disposition: attachment; filename=Laporan_Pembelian_MCP_" . date('Ymd') . ".xls");
header("Pragma: no-cache");
header("Expires: 0");
?>

<meta http-equiv="content-type" content="application/xhtml+xml; charset=UTF-8" />

<style>
    .text{ mso-number-format:"\@"; }
    .angka{ mso-number-format:"\#\,\#\#0"; }
    .desimal{ mso-number-format:"\#\,\#\#0\.00"; }
    .qty4{ mso-number-format:"\#\,\#\#0\.0000"; }
</style>

<center>
    <h3>REKAP DATA PEMBELIAN BARANG</h3>
    <p>Periode: <?= $esc($tgl_min ?: '-') ?> s/d <?= $esc($tgl_max ?: '-') ?></p>
</center>

<table border="1">
    <thead>
        <tr style="background-color: #0000FF; color: white; font-weight: bold;">
            <th>TGL NOTA</th>
            <th>SUPPLIER</th>
            <th>NAMA BARANG</th>
            <th>MERK</th>
            <th>QTY</th>
            <th>SATUAN</th>
            <th>HARGA SATUAN</th>
            <th>TOTAL BAYAR</th>
            <th>ALOKASI</th>
            <th>UNIT/PLAT</th>
            <th>DRIVER</th>
            <th>KETERANGAN</th>
        </tr>
    </thead>
    <tbody>
        <?php
        $grand_total = 0;
        while ($d = mysqli_fetch_assoc($query)) {
            $total = $d['qty'] * $d['harga'];
            $grand_total += $total;
            $merk = !empty($d['merk_beli']) ? $d['merk_beli'] : ($d['merk_master'] ?? '-');

            // Prioritas sama dengan Buku Pembelian REV3.
            $satuan_aktual = trim((string)($d['prb_satuan_aktual'] ?? ''));
            $satuan = $satuan_aktual !== ''
                ? $satuan_aktual
                : (!empty($d['satuan_master']) ? $d['satuan_master'] : 'PCS');

            // Tetap numerik; tampilkan tambahan presisi bila memang diperlukan.
            $qty = (float)$d['qty'];
            $qty_class = abs($qty - round($qty, 2)) > 0.0000001 ? 'qty4' : 'desimal';
            $harga_class = abs((float)$d['harga'] - round((float)$d['harga'])) > 0.0000001 ? 'desimal' : 'angka';
            $total_class = abs($total - round($total)) > 0.0000001 ? 'desimal' : 'angka';
        ?>
        <tr>
            <td class="text">
                <?php
                    if ($d['tgl_beli_barang'] == '0000-00-00' || empty($d['tgl_beli_barang'])) {
                        echo "-";
                    } else {
                        echo date('d/m/Y', strtotime($d['tgl_beli_barang']));
                    }
                ?>
            </td>
            <td class="text"><?= $esc(strtoupper((string)($d['supplier'] ?? ''))) ?></td>
            <td class="text"><?= $esc(strtoupper((string)($d['nama_barang_beli'] ?? ''))) ?></td>
            <td class="text"><?= $esc(strtoupper((string)$merk)) ?></td>
            <td class="<?= $qty_class ?>"><?= $qty ?></td>
            <td class="text"><?= $esc(strtoupper($satuan)) ?></td>
            <td class="<?= $harga_class ?>"><?= $esc($d['harga']) ?></td>
            <td class="<?= $total_class ?>" style="background-color: #e2efda; font-weight: bold;"><?= $total ?></td>
            <td class="text"><?= $esc($d['alokasi_stok']) ?></td>
            <td class="text"><?= $esc($d['plat_nomor']) ?></td>
            <td class="text"><?= $esc(strtoupper((string)($d['driver'] ?? ''))) ?></td>
            <td class="text"><?= $esc(strtoupper((string)($d['keterangan'] ?? ''))) ?></td>
        </tr>
        <?php } ?>
    </tbody>
    <tfoot>
        <?php $grand_class = abs($grand_total - round($grand_total)) > 0.0000001 ? 'desimal' : 'angka'; ?>
        <tr style="font-weight: bold; background-color: #f2f2f2;">
            <td colspan="7" align="right">GRAND TOTAL</td>
            <td class="<?= $grand_class ?>" style="background-color: #ffff00;"><?= $grand_total ?></td>
            <td colspan="4"></td>
        </tr>
    </tfoot>
</table>
