<?php
// Semua pemanggil wajib menggunakan transaksi dan lock pembayaran sebelum header.
function prbQ($db,$sql){$q=mysqli_query($db,$sql);if($q===false)throw new RuntimeException(mysqli_error($db));return $q;}
function prbRow($db,$sql){return mysqli_fetch_assoc(prbQ($db,$sql));}
function prbE($db,$s){return mysqli_real_escape_string($db,(string)$s);}
function prbLock($db,$id){
    $id=(int)$id;
    $b=prbRow($db,"SELECT * FROM tr_prb_pembayaran WHERE id_request=$id FOR UPDATE");
    $r=prbRow($db,"SELECT * FROM tr_request WHERE id_request=$id FOR UPDATE");
    if(!$b||!$r||$r['kategori_pr']!=='BESAR'||!empty($r['void_by']))throw new DomainException('PRB tidak valid.');
    return array_merge($r,$b);
}
function prbReady($r){return $r['status_approval']==='APPROVED' && $r['status_request']==='PROSES' && !empty($r['approve1_by']) && !empty($r['approve2_by']) && (empty($r['need_approve3'])||!empty($r['approve3_by']));}
function prbAmount($r){
    $total=(int)round((float)$r['total_tagihan']*100);
    if($total<=0 || (float)$r['total_terbayar']!=0 || $r['status_bayar']!=='MENUNGGU_VERIFIKASI')throw new DomainException('Tagihan sudah diproses atau tidak valid.');
    if($r['metode_bayar_prb']==='FULL')return ['LUNAS',number_format($total/100,2,'.','')];
    $dp=(int)round((float)$r['nominal_dp_prb']*100);
    if($r['metode_bayar_prb']!=='DP'||$dp<=0||$dp>=$total)throw new DomainException('Metode/nominal DP tidak valid.');
    return ['DP',number_format($dp/100,2,'.','')];
}
function prbAuthorize($db,$r,$actor,$note){
    if(!prbReady($r))throw new DomainException('Approval final belum lengkap.');
    [$jenis,$amount]=prbAmount($r);$id=(int)$r['id_request'];
    $po=prbRow($db,"SELECT * FROM tr_purchase_order WHERE id_request=$id ORDER BY id_po DESC LIMIT 1 FOR UPDATE");
    if(!$po||$po['status_po']!=='OPEN'||(int)$po['id_supplier']<=0||round((float)$po['grand_total']*100)!==round((float)$r['total_tagihan']*100))throw new DomainException('PO dan tagihan tidak sesuai.');
    $a=prbE($db,$actor);$n=prbE($db,$note);
    prbQ($db,"UPDATE tr_prb_pembayaran SET status_bayar='MENUNGGU_FINANCE', jenis_disetujui='$jenis', nominal_disetujui=$amount, verified_by='$a', verified_at=NOW(), catatan_verifikasi='$n' WHERE id_request=$id AND status_bayar='MENUNGGU_VERIFIKASI'");
    if(mysqli_affected_rows($db)!==1)throw new DomainException('Otorisasi sudah diproses.');
    prbQ($db,"INSERT INTO tr_prb_pembayaran_log(id_request,aksi,nominal,catatan,actor) VALUES($id,'VERIFIKASI_$jenis',$amount,'$n','$a')");
}
function prbAfterApproval($db,$id,$actor){
    $r=prbLock($db,$id);
    if($r['jenis_prb']===null)return; // legacy tidak ditebak
    if($r['jenis_prb']==='JASA'){
        $count=prbRow($db,"SELECT COUNT(*) n FROM tr_request_detail WHERE id_request=$id AND COALESCE(status_item,'')<>'REJECTED'");
        if(!(int)$count['n'])throw new DomainException('Detail jasa kosong.');
        $bad=prbRow($db,"SELECT COUNT(*) n FROM tr_request_detail WHERE id_request=$id AND COALESCE(status_item,'')<>'REJECTED' AND (COALESCE(tipe_request,'')<>'LANGSUNG' OR is_ban=1)");
        if((int)$bad['n'])throw new DomainException('Jasa tidak boleh masuk stok atau ban.');
        prbAuthorize($db,$r,$actor,'Otomatis setelah approval final (JASA).');
    }else{prbAuthorize($db,$r,$actor,'Otomatis setelah approval final (BARANG).');}
}
// Validasi angka sesuai presisi kolom MySQL; tanpa konversi float.
function prbDecimal($v,$whole,$scale,$label){
    if(!is_string($v)||!preg_match('/^([0-9]+)(?:\.([0-9]+))?$/D',$v,$m))
        throw new DomainException($label.' harus angka desimal positif atau nol, tanpa pemisah ribuan.');
    $a=ltrim($m[1],'0');if($a==='')$a='0';$b=$m[2]??'';
    if(strlen($a)>$whole||strlen($b)>$scale)throw new DomainException($label.' melebihi presisi yang diizinkan.');
    return $a.'.'.str_pad($b,$scale,'0');
}
function prbText($v,$max,$label,$required=true){
    if(!is_string($v)||!preg_match('//u',$v))throw new DomainException($label.' tidak valid.');
    $v=trim($v);$n=preg_match_all('/./us',$v);
    if(($required&&$v==='')||$n>$max)throw new DomainException($label.' kosong atau melebihi '.$max.' karakter.');
    return $v;
}
function prbActualOriginal($d){
    return [
        'nama'=>trim((string)$d['nama_awal']),
        'qty'=>prbDecimal((string)$d['jumlah'],11,4,'Qty awal'),
        'satuan'=>trim((string)$d['satuan']),
        'harga'=>prbDecimal((string)$d['harga_satuan_estimasi'],13,2,'Harga awal'),
        'alokasi'=>$d['tipe_request']==='STOK'?'MASUK STOK':'LANGSUNG PAKAI'
    ];
}
function prbReceiptTotals($db,$id){
    $id=(int)$id;
    return prbRow($db,"SELECT t.*, (t.awal=t.aktual) cocok FROM (SELECT
      (SELECT COALESCE(SUM(ROUND(jumlah*harga_satuan_estimasi,2)),0) FROM tr_request_detail WHERE id_request=$id AND COALESCE(status_item,'')<>'REJECTED') awal,
      (SELECT COALESCE(SUM(ROUND(st.qty*st.harga,2)),0) FROM pembelian_staging st JOIN tr_request_detail d ON d.id_detail=st.id_request_detail AND d.id_request=st.id_request WHERE st.id_request=$id AND st.status_staging='DISETUJUI' AND COALESCE(d.status_item,'')<>'REJECTED') aktual) t");
}
function prbWarehouse($db,$id,$actor,$note,$tglNota,$items){
    $r=prbLock($db,$id);
    if(!prbReady($r)||$r['jenis_prb']!=='BARANG'||!empty($r['gudang_verified_at']))throw new DomainException('PRB belum siap atau sudah diverifikasi Gudang.');
    if(!in_array($r['status_bayar'],['MENUNGGU_FINANCE','DP_TERBAYAR','LUNAS'],true))throw new DomainException('Antrean Finance belum diotorisasi.');
    $date=DateTime::createFromFormat('!Y-m-d',$tglNota);if(!$date||$date->format('Y-m-d')!==$tglNota||$tglNota>date('Y-m-d'))throw new DomainException('Tanggal nota tidak valid.');
    $po=prbRow($db,"SELECT po.*,ms.nama_supplier FROM tr_purchase_order po LEFT JOIN master_supplier ms ON ms.id_supplier=po.id_supplier WHERE po.id_request=$id ORDER BY po.id_po DESC LIMIT 1 FOR UPDATE");
    if(!$po||!trim((string)$po['nama_supplier'])||$po['status_po']!=='OPEN'||(string)$po['grand_total']!==(string)$r['total_tagihan'])throw new DomainException('PO, supplier atau total tagihan tidak valid.');
    // Jangan otomatis mengambil alih PRB yang sudah memiliki realisasi/staging lama.
    $old=prbRow($db,"SELECT COUNT(*) n FROM pembelian WHERE id_request=$id OR no_request='".prbE($db,$r['no_request'])."'");
    $stg=prbRow($db,"SELECT COUNT(*) n FROM pembelian_staging WHERE (id_request=$id OR no_request='".prbE($db,$r['no_request'])."') AND status_staging IN ('MENUNGGU','DISETUJUI')");
    if((int)$old['n']||(int)$stg['n'])throw new DomainException('Ada realisasi/staging lama. Rekonsiliasi dahulu agar stok tidak ganda.');
    if(!is_array($items)||!$items)throw new DomainException('Data aktual belum lengkap. Muat ulang form.');
    $submitted=[];
    foreach($items as $item){
        if(!is_array($item)||!is_string($item['id_detail']??null)||!preg_match('/^[1-9][0-9]{0,9}$/D',$item['id_detail']))throw new DomainException('ID detail tidak valid.');
        $det=(int)$item['id_detail'];
        if(isset($submitted[$det]))throw new DomainException('Detail ganda.');
        $submitted[$det]=$item;
    }
    $q=prbQ($db,"SELECT d.*, LEFT(COALESCE(NULLIF(TRIM(d.nama_barang_manual),''),TRIM(mb.nama_barang)),150) nama_awal, mb.satuan satuan_master, mm.plat_nomor FROM tr_request_detail d LEFT JOIN master_barang mb ON mb.id_barang=d.id_barang LEFT JOIN master_mobil mm ON mm.id_mobil=d.id_mobil WHERE d.id_request=$id AND COALESCE(d.status_item,'')<>'REJECTED' ORDER BY d.id_detail FOR UPDATE");
    $n=0;$a=prbE($db,$actor);$cat=prbE($db,$note);$no=prbE($db,$r['no_request']);$sup=prbE($db,$po['nama_supplier']);$pem=prbE($db,$r['nama_pemesan']);$driver=prbE($db,$r['nama_pembeli']);
    $stock=[];
    while($d=mysqli_fetch_assoc($q)){
        $n++;$det=(int)$d['id_detail'];$brg=(int)$d['id_barang'];$mobil=(int)$d['id_mobil'];
        if(!isset($submitted[$det])||!in_array($d['tipe_request'],['STOK','LANGSUNG'],true)||!in_array($d['status_item'],['PENDING','APPROVED','MENUNGGU VERIFIKASI'],true)||(int)$d['is_dibeli'])throw new DomainException('Detail #'.$det.' tidak valid atau sudah direalisasi.');
        $x=$submitted[$det];unset($submitted[$det]);
        $original=prbActualOriginal($d);
        $actual=[
            'nama'=>prbText($x['nama']??null,150,'Nama barang'),
            'qty'=>prbDecimal($x['qty']??null,11,4,'Qty'),
            'satuan'=>prbText($x['satuan']??null,20,'Satuan',(int)$d['is_ban']!==1),
            'harga'=>prbDecimal($x['harga']??null,13,2,'Harga'),
            'alokasi'=>$x['alokasi']??null
        ];
        if($actual['qty']==='0.0000'||!in_array($actual['alokasi'],['MASUK STOK','LANGSUNG PAKAI'],true))throw new DomainException('Qty atau alokasi detail #'.$det.' tidak valid.');
        $changed=$actual!==$original;
        if((int)$d['is_ban']===1&&$changed)throw new DomainException('Detail ban luar tidak boleh dikoreksi melalui form ini.');
        if($changed){
            $reason=prbText($x['alasan']??null,500,'Alasan koreksi detail #'.$det);
            // Satuan baru hanya satuan resmi; satuan asal/master tetap tersedia.
            if($actual['satuan']!==$original['satuan'] && strcasecmp($actual['satuan'],trim((string)$d['satuan_master']))!==0){
                $u=prbE($db,$actual['satuan']);
                if(!prbRow($db,"SELECT nama_satuan FROM master_satuan WHERE nama_satuan='$u' LIMIT 1"))throw new DomainException('Satuan koreksi tidak ditemukan di master satuan.');
            }
            $json=json_encode(['sebelum'=>$original,'sesudah'=>$actual,'alasan'=>$reason],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $auditSql="'".prbE($db,$json)."'";
        }else{$auditSql='NULL';}
        $qty=$actual['qty'];$harga=$actual['harga'];$nama=prbE($db,$actual['nama']);$unit=prbE($db,$actual['satuan']);$alok=$actual['alokasi'];
        $ket=prbE($db,$d['keterangan']);$kategori=prbE($db,$d['kategori_barang']);$plat=prbE($db,$d['plat_nomor']??'-');
        if($alok==='MASUK STOK'){
            if($brg<=0)throw new DomainException('Master barang wajib untuk alokasi stok. Detail #'.$det);
            // Ban luar tetap mengikuti rule operasional existing, tanpa koreksi.
            if((int)$d['is_ban']!==1 && (trim((string)$d['satuan_master'])===''||strcasecmp($actual['satuan'],trim((string)$d['satuan_master']))!==0))
                throw new DomainException('Satuan stok detail #'.$det.' wajib sama dengan satuan master barang. Konversi otomatis tidak tersedia.');
            $stock[]=['brg'=>$brg,'qty'=>$qty,'det'=>$det];
        }
        prbQ($db,"INSERT INTO pembelian_staging(id_request,id_request_detail,no_request,tgl_beli_barang,tgl_beli,supplier,nama_barang_beli,id_barang,id_mobil,qty,harga,kategori_beli,alokasi_stok,nama_pemesan,driver,plat_nomor,keterangan,status_staging,catatan_verifikasi,verified_by,verified_at,prb_satuan_aktual,prb_koreksi) VALUES($id,$det,'$no','$tglNota',CURDATE(),'$sup','$nama',$brg,$mobil,$qty,$harga,'$kategori','$alok','$pem','$driver','$plat','$ket','DISETUJUI','$cat','$a',NOW(),'$unit',$auditSql)");
    }
    if(!$n||$submitted)throw new DomainException('Detail aktif tidak lengkap atau berubah. Muat ulang form.');
    // Bandingkan subtotal sebelum diskon/PPN secara DECIMAL (bukan float).
    // PO yang disetujui, pajak, diskon, tagihan, dan pembayaran tidak diubah.
    $amount=prbReceiptTotals($db,$id);
    if(!(int)$amount['cocok'])throw new DomainException('Total barang aktual berbeda dari data Purchasing (awal '.$amount['awal'].', aktual '.$amount['aktual'].'). Koreksi nilai harus diproses melalui Purchasing/Manager/Finance.');
    // Mutasi stok dilakukan sesudah validasi total, satu kali pada transaksi yang sama.
    foreach($stock as $st){
        $brg=$st['brg'];$qty=$st['qty'];$det=$st['det'];
        prbQ($db,"UPDATE master_barang SET stok_akhir=COALESCE(stok_akhir,0)+$qty WHERE id_barang=$brg");
        if(mysqli_affected_rows($db)!==1)throw new DomainException('Master barang tidak ditemukan.');
        prbQ($db,"INSERT INTO tr_stok_log(id_barang,tgl_log,tipe_transaksi,qty,keterangan,user_input) VALUES($brg,NOW(),'MASUK',$qty,'PRB GUDANG $no DETAIL $det','$a')");
    }
    prbQ($db,"UPDATE tr_prb_pembayaran SET gudang_verified_by='$a',gudang_verified_at=NOW(),gudang_catatan='$cat' WHERE id_request=$id AND gudang_verified_at IS NULL");
    if(mysqli_affected_rows($db)!==1)throw new DomainException('Verifikasi Gudang sudah tercatat.');
    return prbFinalize($db,$id);
}

// Finalisasi hanya setelah dua syarat terpenuhi; pemanggil memegang lock pembayaran/header.
function prbFinalize($koneksi,$id){
    $b=prbLock($koneksi,$id);
    if($b['status_bayar']!=='LUNAS') return 0;
    if(!prbReady($b)||(float)$b['total_tagihan']<=0||(string)$b['total_tagihan']!==(string)$b['total_terbayar']) throw new DomainException('Status/nominal finalisasi tidak konsisten.');
    if($b['jenis_prb']==='BARANG' && empty($b['gudang_verified_at'])) return 0;
    if($b['jenis_prb']==='BARANG'){
        $missing=prbRow($koneksi,"SELECT COUNT(*) n FROM tr_request_detail d WHERE d.id_request=$id AND COALESCE(d.status_item,'')<>'REJECTED' AND (SELECT COUNT(*) FROM pembelian_staging st WHERE st.id_request=d.id_request AND st.id_request_detail=d.id_detail AND st.status_staging='DISETUJUI')<>1");
        if((int)$missing['n'])throw new DomainException('Riwayat penerimaan Gudang belum lengkap atau ganda.');
        $amount=prbReceiptTotals($koneksi,$id);
        if(!(int)$amount['cocok'])throw new DomainException('Subtotal penerimaan Gudang berbeda dari data Purchasing. Rekonsiliasi sebelum finalisasi.');
    }
    $total=(int)round((float)$b['total_tagihan']*100);
    $ban=['total'=>0,'ids'=>[],'ready'=>true];
    $cek=prbRow($koneksi,"SELECT COUNT(*) n FROM tr_request_detail WHERE id_request=$id AND is_ban=1 AND COALESCE(status_item,'')<>'REJECTED'");
    if((int)$cek['n']){require_once __DIR__.'/../finance/prb_ban_finance_common.php';$ban=prbBanFinanceStatus($koneksi,$id,true);if(!$ban['ready'])throw new DomainException('Operasional ban belum lengkap.');}
    $jumlahBarisBaru=0;$idUserBeli=null;
        // PO yang sama dengan yang ditampilkan pada halaman Finance (id_po terbaru).
        $po = mysqli_fetch_assoc(prbQ($koneksi, "SELECT po.id_po, po.grand_total, po.status_po, ms.nama_supplier
            FROM tr_purchase_order po
            LEFT JOIN master_supplier ms ON ms.id_supplier=po.id_supplier
            WHERE po.id_request=$id ORDER BY po.id_po DESC LIMIT 1 FOR UPDATE"));
        if (!$po || $po['status_po'] === 'BATAL' || trim((string)$po['nama_supplier']) === '') {
            throw new DomainException('PO aktif atau supplier tidak ditemukan untuk Buku Realisasi.');
        }
        if ((int)round((float)$po['grand_total'] * 100) !== $total) {
            throw new DomainException('Grand total PO berbeda dari tagihan yang diotorisasi. Periksa PO dan tagihan sebelum mencatat pelunasan.');
        }
        $idPo = (int)$po['id_po'];

        // Laporan membaca users melalui id_user_beli, bukan teks pada driver.
        // PRB lama bisa menyimpan nama lengkap atau username. Jangan menebak jika ambigu.
        $namaPembeli = trim((string)($b['nama_pembeli'] ?? ''));
        if ($namaPembeli !== '') {
            $petugas = mysqli_prepare($koneksi, "SELECT id_user FROM users
                WHERE id_user > 0
                  AND (role='bagian_pembelian' OR bagian='Pembelian')
                  AND (UPPER(TRIM(nama_lengkap))=UPPER(?) OR UPPER(TRIM(username))=UPPER(?))
                LIMIT 2");
            if (!$petugas || !mysqli_stmt_bind_param($petugas, 'ss', $namaPembeli, $namaPembeli) ||
                !mysqli_stmt_execute($petugas) || !mysqli_stmt_store_result($petugas)) {
                throw new RuntimeException('Gagal mencari ID petugas pembelian.');
            }
            if (mysqli_stmt_num_rows($petugas) === 1) {
                if (!mysqli_stmt_bind_result($petugas, $idPetugas) || mysqli_stmt_fetch($petugas) !== true) {
                    throw new RuntimeException('Gagal membaca ID petugas pembelian.');
                }
                $idUserBeli = (int)$idPetugas;
            }
            mysqli_stmt_close($petugas);
        }
        $idUserBeliSql = $idUserBeli === null ? 'NULL' : (string)$idUserBeli;

        $detail = mysqli_fetch_assoc(prbQ($koneksi, "SELECT COUNT(*) AS jumlah,
            SUM(CASE WHEN d.jumlah IS NULL OR d.jumlah <= 0 OR d.harga_satuan_estimasi IS NULL
                OR d.harga_satuan_estimasi < 0
                OR COALESCE(NULLIF(TRIM(d.nama_barang_manual), ''), NULLIF(TRIM(mb.nama_barang), '')) IS NULL
                THEN 1 ELSE 0 END) AS tidak_valid
            FROM tr_request_detail d LEFT JOIN master_barang mb ON mb.id_barang=d.id_barang
            WHERE d.id_request=$id AND COALESCE(d.status_item, '') <> 'REJECTED'"));
        if ((int)$detail['jumlah'] === 0 || (int)$detail['tidak_valid'] > 0) {
            throw new DomainException('Detail PRB kosong atau nama barang, qty, atau harga belum valid.');
        }

        // Baris lama tanpa tautan detail tidak bisa dipasangkan otomatis tanpa risiko duplikat.
        $lama = prbQ($koneksi, "SELECT p.id_pembelian
            FROM tr_request r
            JOIN pembelian p ON p.id_request=r.id_request OR p.no_request COLLATE utf8mb4_general_ci=r.no_request COLLATE utf8mb4_general_ci
            LEFT JOIN tr_request_detail d ON d.id_detail=p.id_request_detail AND d.id_request=r.id_request
            WHERE r.id_request=$id AND d.id_detail IS NULL LIMIT 1");
        if (mysqli_fetch_assoc($lama)) {
            throw new DomainException('Ada realisasi lama tanpa tautan detail PRB yang valid. Cocokkan data lama sebelum mencatat pelunasan.');
        }

        // Satu baris per item yang belum tercatat. Tidak mengubah stok, status item,
        // atau status penerimaan barang. Tanggal realisasi mengikuti konfirmasi Finance.
        prbQ($koneksi, "INSERT INTO pembelian
            (id_request, id_request_detail, no_request, tgl_beli_barang, tgl_beli,
             supplier, nama_barang_beli, merk_beli, qty, harga, kategori_beli,
             alokasi_stok, nama_pemesan, driver, plat_nomor, id_mobil, keterangan, id_user_beli, sumber_data, prb_satuan_aktual)
            SELECT r.id_request, d.id_detail, r.no_request, CASE WHEN r.jenis_prb='BARANG' THEN st.tgl_beli_barang ELSE CURDATE() END, CURDATE(),
                ms.nama_supplier,
                CASE WHEN r.jenis_prb='BARANG' THEN st.nama_barang_beli ELSE LEFT(COALESCE(NULLIF(TRIM(d.nama_barang_manual), ''), mb.nama_barang), 150) END,
                LEFT(COALESCE(NULLIF(TRIM(d.kwalifikasi), ''), mb.merk), 100),
                CASE WHEN r.jenis_prb='BARANG' THEN st.qty ELSE d.jumlah END, CASE WHEN r.jenis_prb='BARANG' THEN st.harga ELSE d.harga_satuan_estimasi END,
                LEFT(COALESCE(NULLIF(TRIM(d.kategori_barang), ''), mb.kategori), 100),
                CASE WHEN r.jenis_prb='BARANG' THEN st.alokasi_stok WHEN d.tipe_request='STOK' THEN 'MASUK STOK' ELSE 'LANGSUNG PAKAI' END,
                r.nama_pemesan, r.nama_pembeli, COALESCE(mm.plat_nomor, '-'), COALESCE(d.id_mobil, 0),
                CASE WHEN UPPER(COALESCE(d.keterangan, '')) NOT LIKE '%USD%'
                     AND (UPPER(COALESCE(r.keterangan, '')) LIKE '%USD%' OR EXISTS (
                          SELECT 1 FROM tr_request_detail usd
                          WHERE usd.id_request=r.id_request AND UPPER(COALESCE(usd.keterangan, '')) LIKE '%USD%'
                     ))
                     THEN CONCAT_WS(CHAR(10), NULLIF(d.keterangan, ''), 'USD')
                     ELSE d.keterangan END,
                $idUserBeliSql, 'SISTEM', CASE WHEN r.jenis_prb='BARANG' THEN COALESCE(st.prb_satuan_aktual,d.satuan) ELSE NULL END
            FROM tr_request r
            JOIN tr_request_detail d ON d.id_request=r.id_request
            JOIN tr_purchase_order po ON po.id_po=$idPo AND po.id_request=r.id_request
            JOIN master_supplier ms ON ms.id_supplier=po.id_supplier
            LEFT JOIN master_barang mb ON mb.id_barang=d.id_barang
            LEFT JOIN master_mobil mm ON mm.id_mobil=d.id_mobil
            LEFT JOIN pembelian_staging st ON r.jenis_prb='BARANG' AND st.id_request=r.id_request AND st.id_request_detail=d.id_detail AND st.status_staging='DISETUJUI'
            LEFT JOIN pembelian p ON p.id_request_detail=d.id_detail
                AND (p.id_request=r.id_request OR p.no_request COLLATE utf8mb4_general_ci=r.no_request COLLATE utf8mb4_general_ci)
            WHERE r.id_request=$id AND COALESCE(d.status_item, '') <> 'REJECTED'
              AND p.id_pembelian IS NULL");
        $jumlahBarisBaru = mysqli_affected_rows($koneksi);

        // Paket 3: hanya sinkronisasi flag; jangan INSERT stok lagi.
        if ($ban['total'] > 0) {
            $banIds = implode(',', $ban['ids']);
            prbQ($koneksi, "UPDATE pembelian
                SET is_masuk_stok_ban=1
                WHERE id_request=$id AND id_request_detail IN ($banIds)");
        }

        // ── REVISI: Tutup PO saat lunas ──────────────────────────
        // Semua PO pada request ini yang masih OPEN ditutup (termasuk PO lama
        // jika ada revisi). Guard status_po='OPEN' agar tidak menimpa
        // CLOSE/BATAL/DRAFT yang sudah ada.
        prbQ($koneksi, "UPDATE tr_purchase_order
            SET status_po='CLOSE'
            WHERE id_request=$id AND status_po='OPEN'");

        // Pastikan tidak ada lagi PO OPEN tersisa untuk request ini.
        $cekClose = mysqli_fetch_assoc(prbQ($koneksi,
            "SELECT COUNT(*) AS sisa FROM tr_purchase_order
             WHERE id_request=$id AND status_po='OPEN'"));
        if ((int)$cekClose['sisa'] > 0) {
            throw new DomainException('PO gagal ditutup otomatis. Periksa status PO sebelum melanjutkan.');
        }

        // ── Sinkronisasi status PRB ketika LUNAS ─────────────────
        // Jangan tandai item sebagai TERBELI bila belum ada pembelian final.
        // Semua validasi dan perubahan berada dalam transaksi yang sama.
        $qBelum = prbQ($koneksi, "
            SELECT COUNT(*) AS jumlah
            FROM tr_request_detail d
            WHERE d.id_request = $id
              AND COALESCE(d.status_item, '') <> 'REJECTED'
              AND NOT EXISTS (
                  SELECT 1 FROM pembelian p
                  WHERE p.id_request_detail = d.id_detail
                    AND p.id_request = d.id_request
              )
        ");
        $belum = mysqli_fetch_assoc($qBelum);
        if ((int)$belum['jumlah'] > 0) {
            throw new DomainException('Masih ada item PRB yang belum tercatat di Buku Realisasi.');
        }

        // PO yang dipakai untuk Buku Realisasi harus sudah tertutup.
        $qPoFinal = prbQ($koneksi, "
            SELECT status_po FROM tr_purchase_order
            WHERE id_po = $idPo AND id_request = $id
        ");
        $poFinal = mysqli_fetch_assoc($qPoFinal);
        if (!$poFinal || $poFinal['status_po'] !== 'CLOSE') {
            throw new DomainException('PO belum CLOSE. PRB tidak dapat diselesaikan.');
        }

        // Hanya detail aktif; item REJECTED tidak disentuh.
        prbQ($koneksi, "
            UPDATE tr_request_detail
            SET status_item = 'TERBELI', is_dibeli = 1
            WHERE id_request = $id
              AND COALESCE(status_item, '') <> 'REJECTED'
        ");

        $qSisa = prbQ($koneksi, "
            SELECT COUNT(*) AS jumlah
            FROM tr_request_detail
            WHERE id_request = $id
              AND COALESCE(status_item, '') <> 'REJECTED'
              AND (
                  COALESCE(status_item, '') <> 'TERBELI'
                  OR COALESCE(is_dibeli, 0) <> 1
              )
        ");
        $sisa = mysqli_fetch_assoc($qSisa);
        if ((int)$sisa['jumlah'] > 0) {
            throw new DomainException('Sinkronisasi status item PRB gagal.');
        }

        // Header PRB diselesaikan hanya setelah seluruh item aktif
        // memiliki realisasi final dan PO telah CLOSE.
        prbQ($koneksi, "
            UPDATE tr_request
            SET status_request = 'SELESAI', updated_at = NOW()
            WHERE id_request = $id
              AND kategori_pr = 'BESAR'
              AND status_request = 'PROSES'
        ");
        if (mysqli_affected_rows($koneksi) !== 1) {
            throw new DomainException('Status header PRB tidak dapat diselesaikan. Periksa status request.');
        }
        // ── /REVISI ──────────────────────────────────────────────

    return $jumlahBarisBaru;
}
