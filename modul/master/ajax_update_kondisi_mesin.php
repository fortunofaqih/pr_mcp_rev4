<?php
session_start();
require_once __DIR__.'/../../config/koneksi.php';
require_once __DIR__.'/../../auth/check_session.php';
require_once __DIR__.'/gd_mesin_helper.php';
gd_auth();
$id=(int)($_POST['id_edit_kondisi']??0);$k=$_POST['kondisi_mesin']??'';$ket=$_POST['keterangan_service_mesin']??'';$start=$_POST['start_date']??'';$user=$_SESSION['username']??'System';
if($id<=0||!gd_condition($k)||!gd_date($start)||!is_string($ket))gd_reply('error','Data tidak lengkap atau tidak valid.');
try{$koneksi->begin_transaction();$old=gd_row($koneksi,'SELECT * FROM kondisi_mesin WHERE id_kondisi_mesin=? FOR UPDATE','i',$id);if(!$old)throw new DomainException('Kondisi tidak ditemukan.');$end=$old['end_date'];if(($_SESSION['role']??'')==='admin'&&array_key_exists('end_date',$_POST))$end=$_POST['end_date']?:null;if($end!==null&&(!gd_date($end)||$end<$start))throw new DomainException('Tanggal selesai tidak valid.');$prev=gd_sizes($koneksi,$id);$hist=$prev||$old['kondisi_mesin']==='GULUNG DINAMO';if($hist&&$old['end_date']===null&&$k!=='GULUNG DINAMO'&&$end===null)throw new DomainException('Gunakan tombol Selesaikan untuk menutup Gulung Dinamo.');if($hist||$k==='GULUNG DINAMO'){$ids=gd_input_sizes($koneksi);gd_save_sizes($koneksi,$id,$ids,$user);}gd_exec($koneksi,'UPDATE kondisi_mesin SET kondisi_mesin=?,keterangan_service_mesin=?,start_date=?,end_date=?,updated_by=?,updated_at=NOW() WHERE id_kondisi_mesin=?','sssssi',$k,$ket,$start,$end,$user,$id)->close();$koneksi->commit();gd_reply('success','Data kondisi berhasil diupdate');}catch(Throwable $e){gd_error($koneksi,$e);}
