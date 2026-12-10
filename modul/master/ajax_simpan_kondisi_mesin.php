<?php
session_start();
require_once __DIR__.'/../../config/koneksi.php';
require_once __DIR__.'/../../auth/check_session.php';
require_once __DIR__.'/gd_mesin_helper.php';
gd_auth();
$m=(int)($_POST['id_mesin']??0);$k=$_POST['kondisi_mesin']??'';$ket=$_POST['keterangan_service_mesin']??'';$start=$_POST['start_date']??'';$user=$_SESSION['username']??'System';
if($m<=0||!gd_condition($k)||!gd_date($start)||!is_string($ket))gd_reply('error','Data tidak lengkap atau tidak valid.');
try{$koneksi->begin_transaction();if(!gd_row($koneksi,'SELECT id FROM master_mesin WHERE id=? AND active=1 FOR UPDATE','i',$m))throw new DomainException('Mesin tidak ditemukan atau nonaktif.');if(gd_row($koneksi,'SELECT id_kondisi_mesin FROM kondisi_mesin WHERE id_mesin=? AND end_date IS NULL','i',$m))throw new DomainException('Mesin ini masih memiliki kondisi aktif yang belum selesai!');$ids=$k==='GULUNG DINAMO'?gd_input_sizes($koneksi):[];$s=gd_exec($koneksi,'INSERT INTO kondisi_mesin (id_mesin,kondisi_mesin,keterangan_service_mesin,start_date,created_by) VALUES (?,?,?,?,?)','issss',$m,$k,$ket,$start,$user);$id=$s->insert_id;$s->close();if($ids)gd_save_sizes($koneksi,$id,$ids,$user);$koneksi->commit();gd_reply('success','Data kondisi berhasil disimpan');}catch(Throwable $e){gd_error($koneksi,$e);}
