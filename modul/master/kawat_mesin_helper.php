<?php
// Tambahan untuk kawat_helper.php existing. Tidak mengubah perhitungan stok.
function km_data(mysqli $db): array {
    return [
        $db->query('SELECT id,id_mesin,name,active FROM master_mesin ORDER BY id_mesin')->fetch_all(MYSQLI_ASSOC),
        $db->query("SELECT id_kondisi_mesin,id_mesin,start_date,end_date FROM kondisi_mesin WHERE (kondisi_mesin='GULUNG DINAMO' OR EXISTS (SELECT 1 FROM kondisi_mesin_kawat g WHERE g.id_kondisi_mesin=kondisi_mesin.id_kondisi_mesin)) ORDER BY start_date DESC,id_kondisi_mesin DESC")->fetch_all(MYSQLI_ASSOC)
    ];
}
function km_validate(mysqli $db, array $post, bool $required = false): array {
    $m = filter_var($post['id_mesin'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $c = filter_var($post['id_kondisi_mesin'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ((!$m && ($post['id_mesin'] ?? '') !== '') || (!$c && ($post['id_kondisi_mesin'] ?? '') !== '')) throw new InvalidArgumentException('Referensi mesin tidak valid.');
    if (!$m && ($required || $c)) throw new InvalidArgumentException('Pilih mesin terlebih dahulu.');
    if ($m) {
        $s=$db->prepare('SELECT id FROM master_mesin WHERE id=?'); $s->bind_param('i',$m); $s->execute(); $ok=$s->get_result()->fetch_assoc(); $s->close();
        if (!$ok) throw new InvalidArgumentException('Mesin tidak ditemukan.');
    }
    if ($c) {
        $s=$db->prepare("SELECT id_kondisi_mesin FROM kondisi_mesin WHERE id_kondisi_mesin=? AND id_mesin=? AND (kondisi_mesin='GULUNG DINAMO' OR EXISTS (SELECT 1 FROM kondisi_mesin_kawat g WHERE g.id_kondisi_mesin=kondisi_mesin.id_kondisi_mesin))"); $s->bind_param('ii',$c,$m); $s->execute(); $ok=$s->get_result()->fetch_assoc(); $s->close();
        if (!$ok) throw new InvalidArgumentException('Referensi gulung dinamo tidak sesuai dengan mesin.');
    }
    return [$m ?: null,$c ?: null];
}
function km_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function km_fields(array $data, $m=null, $c=null): void {
    echo '<div class="km-fields"><label class="form-label">Mesin</label><select class="form-select form-select-sm km-machine" name="id_mesin"><option value="">-- Pilih Mesin --</option>';
    foreach ($data[0] as $r) {
        if (!(int)$r['active'] && (int)$m !== (int)$r['id']) continue;
        echo '<option value="'.(int)$r['id'].'"'.((int)$m===(int)$r['id']?' selected':'').'>'.km_e($r['id_mesin'].' - '.$r['name'].(!(int)$r['active']?' (NONAKTIF)':'')).'</option>';
    }
    echo '</select><label class="form-label mt-1">Referensi Gulung Dinamo (opsional)</label><select name="id_kondisi_mesin" class="form-select form-select-sm km-condition"><option value="">-- Tanpa referensi --</option>';
    foreach ($data[1] as $r) echo '<option data-machine="'.(int)$r['id_mesin'].'" value="'.(int)$r['id_kondisi_mesin'].'"'.((int)$c===(int)$r['id_kondisi_mesin']?' selected':'').'>'.km_e('#'.$r['id_kondisi_mesin'].' | '.$r['start_date'].' s/d '.($r['end_date'] ?: 'aktif')).'</option>';
    echo '</select></div>';
}
function km_script(): void { ?>
<script>
(function(){
function refresh(w){ const m=w.querySelector('.km-machine'), c=w.querySelector('.km-condition'); const form=w.closest('form'); const j=form?.querySelector('[name="jenis_mutasi"]');
for(const o of c.options){ if(!o.value)continue; o.hidden=o.disabled=o.dataset.machine!==m.value; if(o.disabled&&o.selected)c.value=''; }
if(j && form.id==='formMutasi') m.required=j.value==='PEMAKAIAN';
}
document.querySelectorAll('.km-fields').forEach(w=>{refresh(w);w.querySelector('.km-machine').addEventListener('change',()=>refresh(w));w.closest('form')?.querySelector('[name="jenis_mutasi"]')?.addEventListener('change',()=>refresh(w));});
})();
</script>
<?php }
// Isi referensi dari PR untuk transaksi pembelian aktif yang kedua referensinya masih NULL.
// Dipanggil eksplisit setelah sinkronisasi; tidak mengubah qty maupun harga.
function km_sync_pr(mysqli $db): void {
    $db->query("UPDATE transaksi_kawat t JOIN pembelian p ON p.id_pembelian=t.source_id
      JOIN tr_request_detail d ON d.id_detail=p.id_request_detail AND d.id_request=p.id_request
      JOIN master_mesin m ON m.id=d.id_mesin
      LEFT JOIN kondisi_mesin k ON k.id_kondisi_mesin=d.id_kondisi_mesin AND k.id_mesin=m.id AND (k.kondisi_mesin='GULUNG DINAMO' OR EXISTS (SELECT 1 FROM kondisi_mesin_kawat g WHERE g.id_kondisi_mesin=k.id_kondisi_mesin))
      SET t.id_mesin=m.id,t.id_kondisi_mesin=k.id_kondisi_mesin
      WHERE t.source_type='PEMBELIAN' AND t.status_transaksi='AKTIF' AND t.id_mesin IS NULL AND t.id_kondisi_mesin IS NULL
      AND (d.id_kondisi_mesin IS NULL OR k.id_kondisi_mesin IS NOT NULL)");
}
