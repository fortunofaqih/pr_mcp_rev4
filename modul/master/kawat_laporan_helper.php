<?php
// Paket 2: metadata laporan saja; tidak mengubah mutasi qty/stok.
require_once __DIR__ . '/kawat_mesin_helper.php';
function kl_init(mysqli $db): void {
    if (empty($_SESSION['csrf_kawat_laporan'])) $_SESSION['csrf_kawat_laporan']=bin2hex(random_bytes(32));
    km_sync_pr($db);
}
function kl_token(): string {return '<input type="hidden" name="csrf_kl" value="'.km_e($_SESSION['csrf_kawat_laporan']).'">';}
// Kunci periode kanonik: awal|akhir. Bulan penuh tetap memakai tabel lama.
function kl_period(bool $range, string $start, string $end, int $year, int $month): ?string {
    if (!$range) {
        if ($year < 1000 || $year > 9999 || $month < 1 || $month > 12) return null;
        $start=sprintf('%04d-%02d-01',$year,$month);
        $end=(new DateTimeImmutable($start))->format('Y-m-t');
    }
    foreach ([$start,$end] as $date) {
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if (!$d || $d->format('Y-m-d')!==$date || (int)$d->format('Y')<1000) return null;
    }
    return $start <= $end ? $start.'|'.$end : null;
}
function kl_monthly(string $start,string $end): bool {
    return substr($start,8,2)==='01' && (new DateTimeImmutable($start))->format('Y-m-t')===$end;
}
function kl_read_notes(mysqli $db,string $period): mysqli_result {
    [$start,$end]=explode('|',$period);
    if (kl_monthly($start,$end)) {
        $s=$db->prepare('SELECT ukuran_mm,keterangan,mesin_manual FROM laporan_kawat_keterangan WHERE periode=?');
        $s->bind_param('s',$start);
    } else {
        $s=$db->prepare('SELECT ukuran_mm,keterangan,mesin_manual FROM laporan_kawat_catatan_rentang WHERE tanggal_awal=? AND tanggal_akhir=?');
        $s->bind_param('ss',$start,$end);
    }
    if (!$s->execute()) throw new RuntimeException($s->error);
    $res=$s->get_result(); $s->close(); return $res;
}
function kl_save_notes(mysqli $db,string $user,string $period,array $rekap,array $post): void {
    if (($post['periode']??null)!==$period) throw new InvalidArgumentException('Periode berubah. Muat ulang laporan.');
    $changes=[];
    foreach (['catatan_manual'=>'keterangan','mesin_manual'=>'mesin_manual'] as $field=>$col) {
        $values=$post[$field]??[];
        if (!is_array($values)) throw new InvalidArgumentException('Isian rekap tidak valid.');
        foreach ($values as $uk=>$val) {
            if (!isset($rekap[$uk]) || !is_string($val) || mb_strlen($val)>1000) throw new InvalidArgumentException('Ukuran atau isian tidak valid (maksimal 1000 karakter).');
            $val=trim($val); if ($col==='keterangan' && $val==='Alasan selisih:') $val='';
            $changes[]=[$col,(string)$uk,$val];
        }
    }
    [$start,$end]=explode('|',$period);
    if (!$db->begin_transaction()) throw new RuntimeException('Gagal memulai transaksi.');
    try {
        foreach ($changes as [$col,$uk,$val]) {
            // Kolom hanya berasal dari daftar tetap di atas. Update satu kolom saja.
            $fields=$col==='keterangan'?'keterangan':'keterangan,mesin_manual';
            $place=$col==='keterangan'?'?':"'',?";
            if (kl_monthly($start,$end)) {
                $s=$db->prepare("INSERT INTO laporan_kawat_keterangan (periode,ukuran_mm,$fields,updated_by) VALUES (?,?,$place,?) ON DUPLICATE KEY UPDATE $col=VALUES($col),updated_by=VALUES(updated_by)");
                $s->bind_param('ssss',$start,$uk,$val,$user);
            } else {
                $s=$db->prepare("INSERT INTO laporan_kawat_catatan_rentang (tanggal_awal,tanggal_akhir,ukuran_mm,$fields,updated_by) VALUES (?,?,?,$place,?) ON DUPLICATE KEY UPDATE $col=VALUES($col),updated_by=VALUES(updated_by)");
                $s->bind_param('sssss',$start,$end,$uk,$val,$user);
            }
            if (!$s->execute()) throw new RuntimeException($s->error); $s->close();
        }
        if (!$db->commit()) throw new RuntimeException('Gagal commit catatan.');
    } catch (Throwable $e) { $db->rollback(); throw $e; }
}
function kl_bulk_form(?string $period): void {
    if (!$period) return;
    echo '<form id="kl-bulk" method="post" class="screen-only">'.kl_token().'<input type="hidden" name="kl_action" value="bulk_rekap"><input type="hidden" name="periode" value="'.km_e($period).'"><button class="kl-save-all" type="submit">Simpan Semua Keterangan &amp; Mesin</button></form>';
}
function kl_handle(mysqli $db, string $user, array $rekap, ?string $periode, string $url, array $allowed, array $needs, array $needsStatus = []): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['kl_action'])) return;
    if (!is_string($_POST['csrf_kl']??null) || !hash_equals($_SESSION['csrf_kawat_laporan'],$_POST['csrf_kl'])) {http_response_code(403);exit('Permintaan tidak valid.');}
    try {
        if ($_POST['kl_action']==='bulk_rekap') {
            if (!$periode) throw new InvalidArgumentException('Penyimpanan periode tidak tersedia.');
            kl_save_notes($db,$user,$periode,$rekap,$_POST);
        } elseif ($_POST['kl_action']==='detail') {
            $id=filter_var($_POST['id_transaksi']??null,FILTER_VALIDATE_INT);
            if (!$id || !isset($allowed[$id])) throw new InvalidArgumentException('Transaksi tidak tersedia dalam laporan ini.');
            [$m,$c]=km_validate($db,$_POST);
            $s=$db->prepare("UPDATE transaksi_kawat SET id_mesin=?,id_kondisi_mesin=?,updated_by=? WHERE id_transaksi=? AND status_transaksi='AKTIF'");
            $s->bind_param('iisi',$m,$c,$user,$id);
            if (!$s->execute()) throw new RuntimeException($s->error); $s->close();
        } elseif ($_POST['kl_action']==='rencana_beli') {
            $id=filter_var($_POST['id_transaksi']??null,FILTER_VALIDATE_INT);
            if (!$id || !isset($needs[$id])) throw new InvalidArgumentException('Transaksi tidak tersedia pada kelompok bekas tanpa pembelian.');
            $plan=$_POST['rencana_pembelian']??''; $reason=$_POST['alasan_tidak_beli']??'';
            if (!in_array($plan,['YA','TIDAK'],true)||!is_string($reason)||mb_strlen($reason)>1000||($plan==='TIDAK'&&trim($reason)==='')) throw new InvalidArgumentException('Rencana beli wajib dipilih; alasan wajib jika Tidak.');
            $reason=$plan==='TIDAK'?trim($reason):null;
            $s=$db->prepare("UPDATE transaksi_kawat SET rencana_pembelian=?,alasan_tidak_beli=?,rencana_pembelian_by=?,rencana_pembelian_at=NOW(),updated_by=? WHERE id_transaksi=? AND status_transaksi='AKTIF' AND jenis_mutasi='RETURN_BEKAS'");
            $s->bind_param('ssssi',$plan,$reason,$user,$user,$id);
            if (!$s->execute()) throw new RuntimeException($s->error); $s->close();
        } elseif ($_POST['kl_action']==='status_bekas') {
            $id=filter_var($_POST['id_transaksi']??null,FILTER_VALIDATE_INT);
            $status=$_POST['status_bekas']??null;
            if (!$id || !isset($needsStatus[$id]) || !is_string($status) || mb_strlen($status)>1000) throw new InvalidArgumentException('Status bekas tidak valid.');
            $status=trim($status); $status=$status!==''?$status:null;
            $s=$db->prepare("UPDATE transaksi_kawat SET status_bekas=?,updated_by=? WHERE id_transaksi=? AND status_transaksi='AKTIF' AND jenis_mutasi='PEMBELIAN'");
            $s->bind_param('ssi',$status,$user,$id);
            if (!$s->execute()) throw new RuntimeException($s->error); $s->close();
        } else throw new InvalidArgumentException('Aksi tidak valid.');
        $_SESSION['kl_flash']='Data laporan berhasil disimpan.';
    } catch (InvalidArgumentException $e) {$_SESSION['kl_flash']=$e->getMessage();}
      catch (Throwable $e) {error_log('Kawat laporan: '.$e->getMessage());$_SESSION['kl_flash']='Gagal menyimpan data laporan.';}
    header('Location: '.$url,true,303);exit;
}
function kl_flash(): void {if(isset($_SESSION['kl_flash'])) {echo '<p class="screen-only kl-flash" role="status">'.km_e($_SESSION['kl_flash']).'</p>';unset($_SESSION['kl_flash']);}}
function kl_machine_summary(array $r): string {return trim((string)($r['mesin_otomatis']??'')) ?: '-';}
function kl_rekap_fields(array $r, ?string $periode, string $manual): void {
    echo '<div>'.km_e(kl_machine_summary($r)).'</div>';
    // Tabel stok bekas seluruh periode tetap read-only (detail sumber terpisah).
    if (!$periode) { if ($manual!=='') echo '<div>Manual: '.nl2br(km_e($manual)).'</div>'; return; }
    echo '<textarea form="kl-bulk" class="note-input kl-bulk-input" name="mesin_manual['.km_e($r['ukuran']).']" maxlength="1000" placeholder="Mesin tambahan" aria-label="Mesin tambahan">'.km_e($manual).'</textarea><div class="note-print">'.km_e($manual).'</div>';
}
function kl_note_fields(array $r, ?string $periode, string $ket): void {
    if ($periode) echo '<textarea form="kl-bulk" class="note-input kl-bulk-input" name="catatan_manual['.km_e($r['ukuran']).']" aria-label="Keterangan" maxlength="1000">'.km_e($ket).'</textarea><div class="note-print">'.km_e($ket).'</div>';
    else echo '<div>'.nl2br(km_e($ket)).'</div>';
}
function kl_detail_fields(array $r, array $data, bool $need): void {
    echo '<div>'.km_e($r['kode_mesin']??'-').'</div>';
    if (!empty($r['id_kondisi_mesin'])) echo '<small>Gulung dinamo #'.(int)$r['id_kondisi_mesin'].'</small>';
    echo '<details class="screen-only"><summary>Edit / isi mesin</summary><form method="post" class="kl-form">'.kl_token().'<input type="hidden" name="kl_action" value="detail"><input type="hidden" name="id_transaksi" value="'.(int)$r['id_transaksi'].'">';
    km_fields($data,$r['id_mesin'],$r['id_kondisi_mesin']);
    echo '<button type="submit">Simpan Mesin</button></form></details>';
}
function kl_exception_fields(array $r, string $group): void {
    if ($group==='hanya_bekas') {
        echo '<div><b>Rencana beli:</b> '.km_e($r['rencana_pembelian']??'BELUM DIISI').'</div>';
        if (($r['rencana_pembelian']??'')==='TIDAK') echo '<div><b>Alasan:</b> '.nl2br(km_e($r['alasan_tidak_beli']??'')).'</div>';
        echo '<details class="screen-only"><summary>Edit rencana beli</summary><form method="post" class="kl-form">'.kl_token().'<input type="hidden" name="kl_action" value="rencana_beli"><input type="hidden" name="id_transaksi" value="'.(int)$r['id_transaksi'].'">';
        echo '<label>Rencana beli *<select name="rencana_pembelian" class="kl-plan" required><option value="">-- Pilih --</option>';
        foreach(['YA','TIDAK'] as $v) echo '<option'.(($r['rencana_pembelian']??'')===$v?' selected':'').'>'.$v.'</option>';
        echo '</select></label><label>Alasan jika Tidak<textarea name="alasan_tidak_beli" maxlength="1000">'.km_e($r['alasan_tidak_beli']??'').'</textarea></label><button type="submit">Simpan Rencana Beli</button></form></details>';
    } elseif ($group==='hanya_beli') {
        $status=trim((string)($r['status_bekas']??''));
        echo '<div><b>Status bekas:</b> '.($status!==''?nl2br(km_e($status)):'BELUM DIISI').'</div>';
        echo '<details class="screen-only"><summary>Edit status bekas</summary><form method="post" class="kl-form">'.kl_token().'<input type="hidden" name="kl_action" value="status_bekas"><input type="hidden" name="id_transaksi" value="'.(int)$r['id_transaksi'].'"><label>Status bekas<textarea name="status_bekas" maxlength="1000" placeholder="Jelaskan mengapa kawat bekas belum kembali ke gudang">'.km_e($status).'</textarea></label><button type="submit">Simpan Status Bekas</button></form></details>';
    }
}
function kl_assets(): void { km_script(); ?>
<style>.kl-save-all{background:#244a7c;color:#fff;border:0;border-radius:4px;padding:8px 14px;cursor:pointer;margin:8px 0}.kl-bulk-input{width:100%;box-sizing:border-box;font:inherit;min-height:40px}.note-print{display:none}.kl-form{display:grid;gap:4px;min-width:0}.kl-form label,.kl-form select,.kl-form textarea{display:block;width:100%;box-sizing:border-box;font:inherit}.kl-form button{background:#244a7c;color:white;border:0;border-radius:4px;padding:5px;cursor:pointer}.kl-flash{background:#eef4ff;padding:8px}details summary{cursor:pointer;color:#244a7c;font-weight:bold}.kl-form textarea{min-height:45px}@media print{.screen-only,.note-input{display:none!important}.note-print{display:block;white-space:pre-wrap;overflow-wrap:anywhere}}</style>
<script>const bulk=document.getElementById('kl-bulk');if(bulk)bulk.addEventListener('formdata',e=>{document.querySelectorAll('.kl-bulk-input').forEach(a=>{if(a.value===a.defaultValue)e.formData.delete(a.name);});});document.querySelectorAll('.note-input').forEach(a=>{const sync=()=>{if(a.nextElementSibling)a.nextElementSibling.textContent=a.value;};a.addEventListener('input',sync);window.addEventListener('beforeprint',sync);});document.querySelectorAll('.kl-plan').forEach(s=>{let a=s.form.querySelector('[name="alasan_tidak_beli"]');function sync(){a.required=s.value==='TIDAK';a.disabled=s.value!=='TIDAK';}s.addEventListener('change',sync);sync();});</script>
<?php }

// Informasi servis saja. Tidak ditulis ke catatan manual atau transaksi stok.
function kl_gd_report(mysqli $db, ?string $period): array {
    if (!$period) return [];
    [$start,$end]=explode('|',$period);
    // Sertakan referensi eksplisit meskipun periode servis berbeda dari tanggal transaksi.
    $s=$db->prepare('SELECT g.id_kondisi_mesin,g.id_kawat,k.ukuran,km.id_mesin,m.id_mesin AS kode_mesin,km.start_date,km.end_date, (km.start_date<=? AND (km.end_date IS NULL OR km.end_date>=?)) AS overlap_period FROM kondisi_mesin_kawat g JOIN kondisi_mesin km ON km.id_kondisi_mesin=g.id_kondisi_mesin JOIN master_kawat k ON k.id_kawat=g.id_kawat JOIN master_mesin m ON m.id=km.id_mesin WHERE (km.start_date<=? AND (km.end_date IS NULL OR km.end_date>=?)) OR EXISTS (SELECT 1 FROM transaksi_kawat t WHERE t.id_kondisi_mesin=g.id_kondisi_mesin AND t.status_transaksi=\'AKTIF\' AND t.tanggal BETWEEN ? AND ?) ORDER BY m.id_mesin,km.start_date,g.id_kondisi_mesin');
    $s->bind_param('ssssss',$end,$start,$end,$start,$start,$end);$s->execute();$r=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();return $r;
}
function kl_gd_line(array $r,string $prefix=''): void {
    $txt=$r['end_date']?'Gulung dinamo selesai ('.date('d-m-Y',strtotime($r['end_date'])).')':'Mesin masih diservice (gulung dinamo)';
    echo '<div style="font-size:11px; margin-bottom:4px; overflow-wrap:anywhere"><strong>'.km_e($prefix.$r['kode_mesin']).':</strong> '.km_e($txt).' <small>(#'.(int)$r['id_kondisi_mesin'].', mulai '.km_e(date('d-m-Y',strtotime($r['start_date']))).')</small></div>';
}
function kl_gd_rekap(array $rows,$size): void {foreach($rows as $r)if($r['overlap_period']&&(float)$r['ukuran']===(float)$size)kl_gd_line($r);}
function kl_gd_detail(array $rows,array $t): void {
    if(empty($t['id_mesin']))return;
    foreach($rows as $r){if((int)$r['id_mesin']!==(int)$t['id_mesin']||(float)$r['ukuran']!==(float)$t['ukuran'])continue;
        if(!empty($t['id_kondisi_mesin'])){if((int)$t['id_kondisi_mesin']===(int)$r['id_kondisi_mesin'])kl_gd_line($r);}
        elseif($r['overlap_period'])kl_gd_line($r,'Info servis terkait — ');
    }
}
