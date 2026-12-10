<?php
session_start();
require_once __DIR__.'/../../config/koneksi.php';
require_once __DIR__.'/../../auth/check_session.php';
require_once __DIR__.'/gd_mesin_helper.php';
gd_auth();
$id=(int)($_POST['id']??0);if($id<=0)gd_reply('error','ID tidak valid');try{$data=gd_row($koneksi,'SELECT * FROM kondisi_mesin WHERE id_kondisi_mesin=?','i',$id);if(!$data)gd_reply('error','Data tidak ditemukan');$data['id_kawat_list']=gd_sizes($koneksi,$id);$data['gd_history']=(bool)$data['id_kawat_list'];gd_reply('success','Data ditemukan',['data'=>$data]);}catch(Throwable $e){error_log($e->getMessage());gd_reply('error','Gagal mengambil data.');}
