<?php
// Paket 3: gunakan definisi stok yang sama dengan Paket 2 (fix collation).
require_once __DIR__ . '/../ban/ban_luar_operasional_common.php';
function prbBanFinanceStatus($db, $id, $lock = false) {
    $id = (int)$id;
    $q = ban2Query($db, "SELECT id_detail, jumlah, status_item, status_pasang, tgl_pasang
        FROM tr_request_detail WHERE id_request=$id AND is_ban=1
        AND COALESCE(status_item,'') <> 'REJECTED' ORDER BY id_detail" . ($lock ? ' FOR UPDATE' : ''));
    $out = ['total'=>0,'stok'=>0,'pasang'=>0,'ready'=>true,'issues'=>[],'ids'=>[]];
    while ($d = mysqli_fetch_assoc($q)) {
        $detail = (int)$d['id_detail'];
        if ($lock) {
            $s = ban2Stock($db,$detail);
        } else {
            $cond = ban2StockCondition();
            $s = ban2Row($db,"SELECT COALESCE(SUM(s.qty),0) AS qty FROM stok_ban_luar s
                JOIN tr_request_detail d ON d.id_detail=$detail WHERE s.tipe_transaksi='MASUK' AND $cond");
        }
        $stockOK = ban2Complete($s,$d['jumlah']);
        $installOK = $d['status_pasang']==='TERPASANG' && ban2Date($d['tgl_pasang']);
        $out['total']++;
        $out['stok'] += (int)$stockOK;
        $out['pasang'] += (int)$installOK;
        $out['ids'][] = $detail;
        if (!$stockOK || !$installOK || $d['status_item']==='RETUR') {
            $out['ready']=false;
            $out['issues'][]='Detail #'.$detail.': '.implode(', ',array_filter([
                !$stockOK?'qty stok ban bekas belum sesuai':'',
                !$installOK?'pemasangan belum valid':'',
                $d['status_item']==='RETUR'?'item RETUR perlu diperiksa':''
            ]));
        }
    }
    return $out;
}
