<?php
function gd_init(): void { if (empty($_SESSION['csrf_gd'])) $_SESSION['csrf_gd']=bin2hex(random_bytes(32)); }
function gd_e($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function gd_token(): string {gd_init();return '<input type="hidden" name="csrf_gd" value="'.gd_e($_SESSION['csrf_gd']).'">';}
function gd_size_field(mysqli $db): void {
 echo '<div class="mb-3 d-none" id="gd-size-wrap"><label class="form-label fw-bold">Ukuran Kawat (mm) *</label><select multiple size="5" class="form-select" name="id_kawat_list[]" id="gd-size" disabled>';
 $r=$db->query('SELECT id_kawat,ukuran FROM master_kawat WHERE ukuran>0 ORDER BY ukuran');
 while($v=$r->fetch_assoc()) echo '<option value="'.(int)$v['id_kawat'].'">'.gd_e($v['ukuran']).' mm</option>';
 echo '</select><small class="text-muted">Pilih satu atau beberapa ukuran (Ctrl + klik untuk beberapa ukuran).</small></div>';
}
function gd_size_script(): void { ?>
<script>
let gdHistory=false;
function gdRefresh(history, values){
 if(typeof history==='boolean')gdHistory=history;
 const c=document.getElementById('kondisi_mesin'),s=document.getElementById('gd-size');
 if(!c||!s)return;
 if(Array.isArray(values))for(const o of s.options)o.selected=values.map(String).includes(o.value);
 const show=c.value==='GULUNG DINAMO'||gdHistory;
 document.getElementById('gd-size-wrap').classList.toggle('d-none',!show);s.disabled=!show;s.required=show;
}
document.getElementById('kondisi_mesin')?.addEventListener('change',()=>gdRefresh());gdRefresh();
</script>
<?php }
function gd_reply($s,$m,$extra=[]): void {echo json_encode(array_merge(['status'=>$s,'message'=>$m],$extra));exit;}
function gd_auth(): void {header('Content-Type: application/json');if(($_SESSION['status']??'')!=='login'||($_SERVER['REQUEST_METHOD']??'')!=='POST'||!is_string($_POST['csrf_gd']??null)||empty($_SESSION['csrf_gd'])||!hash_equals($_SESSION['csrf_gd'],$_POST['csrf_gd']))gd_reply('error','Akses ditolak. Muat ulang halaman.');}
function gd_date($v): bool {return is_string($v)&&($d=DateTimeImmutable::createFromFormat('!Y-m-d',$v))&&$d->format('Y-m-d')===$v;}
function gd_condition($v): bool {return in_array($v,['BAIK','DISERVICE','DIBONGKAR','DIPOLES','DI POPOK','DI BUBUT','SPEI','STELL','GULUNG DINAMO','DI COR','SELEP','DI GANTI'],true);}
function gd_exec(mysqli $db,string $sql,string $types='',...$args): mysqli_stmt {$s=$db->prepare($sql);if(!$s)throw new RuntimeException('prepare');if($types!=='')$s->bind_param($types,...$args);if(!$s->execute())throw new RuntimeException('execute');return $s;}
function gd_row(mysqli $db,string $sql,string $types='',...$args): ?array {$s=gd_exec($db,$sql,$types,...$args);$r=$s->get_result()->fetch_assoc();$s->close();return $r?:null;}
function gd_sizes(mysqli $db,int $id): array {$s=gd_exec($db,'SELECT id_kawat FROM kondisi_mesin_kawat WHERE id_kondisi_mesin=? ORDER BY id_kawat','i',$id);$r=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();return array_map('intval',array_column($r,'id_kawat'));}
function gd_input_sizes(mysqli $db): array {$a=$_POST['id_kawat_list']??[];if(!is_array($a)||!$a||count($a)>200)throw new DomainException('Pilih minimal satu ukuran kawat.');$ids=[];foreach($a as $v){$id=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id||!gd_row($db,'SELECT id_kawat FROM master_kawat WHERE id_kawat=? AND ukuran>0','i',$id))throw new DomainException('Ukuran kawat tidak valid.');$ids[$id]=$id;}return array_values($ids);}
function gd_save_sizes(mysqli $db,int $id,array $ids,string $user): void {foreach(gd_sizes($db,$id) as $old){if(!in_array($old,$ids,true))gd_exec($db,'DELETE FROM kondisi_mesin_kawat WHERE id_kondisi_mesin=? AND id_kawat=?','ii',$id,$old)->close();}foreach($ids as $v)gd_exec($db,'INSERT INTO kondisi_mesin_kawat (id_kondisi_mesin,id_kawat,created_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE id_kawat=VALUES(id_kawat)','iis',$id,$v,$user)->close();}
function gd_linked(mysqli $db,int $id): bool {return (bool)gd_row($db,'SELECT (EXISTS(SELECT 1 FROM transaksi_kawat WHERE id_kondisi_mesin=?) OR EXISTS(SELECT 1 FROM tr_request_detail WHERE id_kondisi_mesin=?)) AS linked','ii',$id,$id)['linked'];}
function gd_error(mysqli $db,Throwable $e): void {$db->rollback();error_log($e->getMessage());gd_reply('error',$e instanceof DomainException?$e->getMessage():'Gagal memproses data kondisi mesin.');}
