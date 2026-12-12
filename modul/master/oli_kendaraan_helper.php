<?php
function oli_km_date($v) {
    if ($v === null || $v === '') return null;
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) || !checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4))) throw new InvalidArgumentException('Tanggal penggantian oli tidak valid.');
    return $v;
}
function oli_km_number($v) {
    if ($v === null || $v === '') return null;
    $n = filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
    if ($n === false) throw new InvalidArgumentException('KM harus berupa bilangan bulat nonnegatif.');
    return $n;
}
function oli_km_mobil($db,$id,$active=true) {
    $s=$db->prepare('SELECT id_mobil, plat_nomor, driver_tetap FROM master_mobil WHERE id_mobil=?'.($active?" AND status_aktif='AKTIF'":''));
    $s->bind_param('i',$id); $s->execute(); $r=$s->get_result()->fetch_assoc(); $s->close(); return $r;
}
function oli_km_previous($db,$id,$tanggal,$exclude=0) {
    // Same-day records ordered by ID; new entries follow existing same-day entries.
    $out=['km_sebelumnya'=>null,'terakhir_ganti_oli'=>null];
    foreach (['km_saat_ini'=>'km_sebelumnya','ganti_oli_baru'=>'terakhir_ganti_oli'] as $col=>$key) {
        $s=$db->prepare("SELECT $col AS nilai FROM riwayat_oli WHERE id_mobil=? AND status_transaksi='AKTIF' AND jenis_mutasi='PEMAKAIAN' AND tujuan_tipe='KENDARAAN' AND $col IS NOT NULL AND id_riwayat<>? AND (tanggal<? OR (tanggal=? AND (?=0 OR id_riwayat<?))) ORDER BY tanggal DESC,id_riwayat DESC LIMIT 1");
        $s->bind_param('iissii',$id,$exclude,$tanggal,$tanggal,$exclude,$exclude); $s->execute(); $r=$s->get_result()->fetch_assoc(); $s->close(); $out[$key]=$r['nilai']??null;
    } return $out;
}
function oli_km_fields($db,$jenis,$tipe,$tanggal,$existing=null) {
    $out=array_fill_keys(['id_mobil','driver_tetap','terakhir_ganti_oli','km_sebelumnya','ganti_oli_baru','km_saat_ini','selisih_km'],null);
    if ($jenis!=='PEMAKAIAN'||$tipe!=='KENDARAAN') return $out;
    $pilihan=$_POST['tujuan_id']??'';
    $sameHistorical=$pilihan==='historis' && ($existing['tujuan_tipe']??'')==='KENDARAAN';
    $id=$sameHistorical?(int)($existing['id_mobil']??0):filter_var($pilihan,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $same=$id && $id===(int)($existing['id_mobil']??0);
    if ($id) {
        $m=oli_km_mobil($db,$id,!$same);
        if (!$m && !$sameHistorical) throw new InvalidArgumentException('Kendaraan tidak valid.');
        $out['id_mobil']=$id;
        $out['driver_tetap']=$same && $existing['driver_tetap']!==null?$existing['driver_tetap']:($m['driver_tetap']??null);
    } elseif (!$sameHistorical) throw new InvalidArgumentException('Pilih kendaraan yang valid.');
    $out['terakhir_ganti_oli']=oli_km_date($_POST['terakhir_ganti_oli']??null);
    $out['ganti_oli_baru']=oli_km_date($_POST['ganti_oli_baru']??null);
    $out['km_sebelumnya']=oli_km_number($_POST['km_sebelumnya']??null);
    $out['km_saat_ini']=oli_km_number($_POST['km_saat_ini']??null);
    if ($out['terakhir_ganti_oli'] && $out['ganti_oli_baru'] && $out['ganti_oli_baru']<$out['terakhir_ganti_oli']) throw new InvalidArgumentException('Tanggal ganti oli baru tidak boleh sebelum tanggal terakhir ganti oli.');
    if ($out['km_sebelumnya']!==null && $out['km_saat_ini']!==null) {
        $out['selisih_km']=$out['km_saat_ini']-$out['km_sebelumnya'];
        if ($out['selisih_km']<0) throw new InvalidArgumentException('KM saat ini tidak boleh lebih kecil dari KM sebelumnya.');
    } return $out;
}
