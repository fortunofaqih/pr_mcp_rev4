<?php
session_start();
require_once __DIR__.'/../../config/koneksi.php';
require_once __DIR__.'/../../auth/check_session.php';
require_once __DIR__.'/gd_mesin_helper.php';
gd_auth();
$id=(int)($_POST['id_kondisi_selesai']??0);$end=$_POST['end_date']??'';$k=$_POST['kondisi_mesin']??'BAIK';$user=$_SESSION['username']??'System';if($id<=0||!gd_date($end)||!gd_condition($k))gd_reply('error','Data tidak lengkap atau tidak valid.');
try{$koneksi->begin_transaction();$old=gd_row($koneksi,'SELECT * FROM kondisi_mesin WHERE id_kondisi_mesin=? FOR UPDATE','i',$id);if(!$old||$old['end_date']!==null)throw new DomainException('Service tidak ditemukan atau sudah selesai.');if($end<$old['start_date'])throw new DomainException('Tanggal selesai tidak boleh sebelum tanggal mulai.');if($old['kondisi_mesin']==='GULUNG DINAMO'&&!gd_sizes($koneksi,$id))throw new DomainException('Ukuran kawat belum diisi. Edit kondisi dahulu, lalu selesaikan service.');gd_exec($koneksi,'UPDATE kondisi_mesin SET end_date=?,kondisi_mesin=?,updated_by=?,updated_at=NOW() WHERE id_kondisi_mesin=?','sssi',$end,$k,$user,$id)->close();$koneksi->commit();gd_reply('success','Service berhasil diselesaikan');}catch(Throwable $e){gd_error($koneksi,$e);}
