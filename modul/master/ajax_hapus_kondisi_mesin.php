<?php
session_start();
require_once __DIR__.'/../../config/koneksi.php';
require_once __DIR__.'/../../auth/check_session.php';
require_once __DIR__.'/gd_mesin_helper.php';
gd_auth();
$id=(int)($_POST['id']??0);if($id<=0)gd_reply('error','ID tidak valid');try{$koneksi->begin_transaction();if(!gd_row($koneksi,'SELECT id_kondisi_mesin FROM kondisi_mesin WHERE id_kondisi_mesin=? FOR UPDATE','i',$id))throw new DomainException('Kondisi tidak ditemukan.');if(gd_linked($koneksi,$id))throw new DomainException('Kondisi sudah terhubung transaksi kawat / PR. Tidak dapat dihapus.');gd_exec($koneksi,'DELETE FROM kondisi_mesin_kawat WHERE id_kondisi_mesin=?','i',$id)->close();gd_exec($koneksi,'DELETE FROM kondisi_mesin WHERE id_kondisi_mesin=?','i',$id)->close();$koneksi->commit();gd_reply('success','Data kondisi berhasil dihapus');}catch(Throwable $e){gd_error($koneksi,$e);}
