<?php
session_start();
require_once __DIR__.'/../../config/koneksi.php';
require_once __DIR__.'/../../auth/check_session.php';
require_once __DIR__.'/oli_kendaraan_helper.php';
header('Content-Type: application/json; charset=utf-8');
if (($_SESSION['status']??'')!=='login') {http_response_code(403); echo json_encode(['status'=>'error']); exit;}
try {
    $id=filter_var($_GET['id_mobil']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $tanggal=oli_km_date($_GET['tanggal']??null);
    $exclude=filter_var($_GET['exclude']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if (!$id || !$tanggal || $exclude===false || !($m=oli_km_mobil($koneksi,$id,false))) throw new InvalidArgumentException('Kendaraan atau tanggal tidak valid.');
    echo json_encode(['status'=>'success','data'=>oli_km_previous($koneksi,$id,$tanggal,$exclude)+['driver_tetap'=>$m['driver_tetap']]],JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {http_response_code(400); echo json_encode(['status'=>'error','message'=>'Riwayat kendaraan gagal diambil.']);}
