<?php
// Paket 2: helper operasional ban luar. Tidak mencatat pembayaran atau realisasi.
function ban2Query($db, $sql) {
    $q = mysqli_query($db, $sql);
    if ($q === false) throw new RuntimeException(mysqli_error($db));
    return $q;
}
function ban2Row($db, $sql) { return mysqli_fetch_assoc(ban2Query($db, $sql)); }
function ban2Esc($db, $s) { return mysqli_real_escape_string($db, (string)$s); }
function ban2Date($s) {
    if (!is_string($s)) return false;
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s && $s <= date('Y-m-d');
}
function ban2Token() {
    if (empty($_SESSION['csrf_ban2'])) $_SESSION['csrf_ban2'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_ban2'];
}
function ban2CheckToken() {
    $v = $_POST['csrf_ban2'] ?? null;
    if (!is_string($v) || !hash_equals(ban2Token(), $v)) throw new DomainException('Token tidak valid. Refresh halaman.');
}
function ban2Pending($r) {
    return $r['kategori_pr'] === 'BESAR' && $r['status_approval'] === 'APPROVED'
        && $r['status_request'] === 'PROSES' && empty($r['void_by'])
        && $r['status_bayar'] === 'MENUNGGU_FINANCE';
}
function ban2Legacy($r) {
    return $r['kategori_pr'] === 'BESAR' && $r['status_approval'] === 'APPROVED'
        && in_array($r['status_request'], ['PROSES','SELESAI'], true) && empty($r['void_by'])
        && $r['status_item'] === 'TERBELI' && !empty($r['id_pembelian'])
        && ($r['status_bayar'] === 'LUNAS' || $r['status_bayar'] === null);
}
function ban2StockCondition($detailAlias='d') {
    return "(s.id_detail = $detailAlias.id_detail OR (s.id_detail IS NULL AND EXISTS (
        SELECT 1 FROM pembelian px WHERE px.id_pembelian=s.id_pembelian
        AND px.id_request_detail=$detailAlias.id_detail AND px.no_request COLLATE utf8mb4_general_ci = s.no_request COLLATE utf8mb4_general_ci)))";
}
// Lock payment/header first, consistent with proses_bayar.php, then detail.
function ban2Lock($db, $id) {
    $ref = ban2Row($db, "SELECT id_request FROM tr_request_detail WHERE id_detail=$id");
    if (!$ref) throw new DomainException('Detail tidak ditemukan.');
    $req = (int)$ref['id_request'];
    ban2Query($db, "SELECT id_request FROM tr_prb_pembayaran WHERE id_request=$req FOR UPDATE");
    $r = ban2Row($db, "SELECT * FROM tr_request WHERE id_request=$req FOR UPDATE");
    $d = ban2Row($db, "SELECT * FROM tr_request_detail WHERE id_detail=$id AND id_request=$req FOR UPDATE");
    if (!$r || !$d || (int)$d['is_ban'] !== 1 || in_array($d['status_item'], ['REJECTED','RETUR'],true))
        throw new DomainException('Detail ban tidak aktif.');
    $q = ban2Row($db, "SELECT status_bayar FROM tr_prb_pembayaran WHERE id_request=$req FOR UPDATE");
    $p = ban2Row($db, "SELECT * FROM pembelian WHERE id_request_detail=$id AND (id_request=$req OR no_request='".ban2Esc($db,$r['no_request'])."') ORDER BY id_pembelian DESC LIMIT 1 FOR UPDATE");
    return array_merge($r,$d,['status_bayar'=>$q['status_bayar']??null,'id_pembelian'=>$p['id_pembelian']??null,'purchase'=>$p]);
}
function ban2Stock($db,$id) {
    $cond=ban2StockCondition();
    $rows=ban2Query($db,"SELECT s.id_stok,s.qty,s.tgl_transaksi
        FROM stok_ban_luar s JOIN tr_request_detail d ON d.id_detail=$id
        WHERE s.tipe_transaksi='MASUK' AND $cond FOR UPDATE");
    $out=['n'=>0,'qty'=>0,'tgl'=>null];
    while ($row=mysqli_fetch_assoc($rows)) { $out['n']++; $out['qty']+=(float)$row['qty']; $out['tgl']=max($out['tgl']??'', $row['tgl_transaksi']); }
    return $out;
}
function ban2Complete($stock,$qty) { return (float)$qty > 0 && abs((float)$stock['qty']-(float)$qty)<0.00001; }
