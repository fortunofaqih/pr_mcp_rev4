<?php
// Validasi input baru pada header PRB. Tidak melakukan mutasi stok/pembayaran.
function prbInput($post) {
    $jenis = $post['jenis_prb'] ?? null;
    $metode = $post['metode_bayar_prb'] ?? null;
    if (!in_array($jenis, ['BARANG','JASA'], true) || !in_array($metode, ['DP','FULL'], true)) throw new DomainException('Pilih jenis PRB dan metode pembayaran.');
    $dp = null;
    if ($metode === 'DP') {
        $raw = $post['nominal_dp_prb'] ?? '';
        if (!is_string($raw) || !preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $raw) || (float)$raw <= 0) throw new DomainException('Nominal DP tidak valid.');
        $dp = number_format((float)$raw, 2, '.', '');
    }
    return [$jenis,$metode,$dp];
}
function prbCheckTotal($total,$dp) {
    $total = round((float)$total,2);
    if (!is_finite($total) || $total <= 0 || $total >= 1e13) throw new DomainException('Grand total PO tidak valid.');
    if ($dp !== null && (float)$dp >= $total) throw new DomainException('DP harus lebih kecil dari grand total PO.');
}
function prbCheckJasa($jenis,$tipe,$ban) {
    if ($jenis === 'JASA' && ($tipe !== 'LANGSUNG' || (int)$ban !== 0)) throw new DomainException('PRB jasa harus LANGSUNG PAKAI dan bukan ban.');
}
