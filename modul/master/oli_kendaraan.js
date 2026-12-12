(() => {
    document.querySelectorAll('form').forEach(form => {
        const panel = form.querySelector('.oliKmPanel');
        if (!panel) return;
        const edit = !!form.querySelector('.editJenis');
        const jenis = form.querySelector('[name=jenis_mutasi]');
        const tipe = form.querySelector('[name=tujuan_tipe]');
        const mobil = form.querySelector(edit ? '.editTujuanMaster' : '#tujuanMobil');
        const tanggal = form.querySelector('[name=tanggal]');
        const driver = panel.querySelector('.oliDriver');
        const error = panel.querySelector('.oliKmError');
        const fields = Object.fromEntries(Array.from(panel.querySelectorAll('[name]')).map(el=>[el.name,el]));
        const previous = fields.km_sebelumnya, current = fields.km_saat_ini;
        const oldDate = fields.terakhir_ganti_oli, newDate = fields.ganti_oli_baru;
        let lastKey = null, seq = 0, controller;
        let pending = false;
        const original = Object.fromEntries(Object.entries(fields).map(([k,v])=>[k,v.value]));
        const originalDate = tanggal.value;
        const originalVehicle = edit && mobil.dataset.tipeLama === 'KENDARAAN' ? mobil.value : '';
        const originalIsVehicle = edit && jenis.value === 'PEMAKAIAN' && tipe.value === 'KENDARAAN';
        function calc() {
            const has = previous.value !== '' && current.value !== '';
            const diff = has ? Number(current.value)-Number(previous.value) : null;
            fields.selisih_km.value = diff !== null && diff >= 0 ? diff : '';
            current.setCustomValidity(diff !== null && diff < 0 ? 'KM saat ini tidak boleh lebih kecil dari KM sebelumnya.' : '');
            newDate.setCustomValidity(oldDate.value && newDate.value && newDate.value < oldDate.value ? 'Tanggal ganti oli baru tidak boleh sebelum tanggal terakhir ganti oli.' : '');
        }
        function clear() { Object.values(fields).forEach(el=>el.value=''); driver.value=''; calc(); }
        function restore() { Object.entries(original).forEach(([k,v])=>fields[k].value=v); calc(); }
        function refresh() {
            const active = jenis.value === 'PEMAKAIAN' && tipe.value === 'KENDARAAN';
            panel.hidden = !active;
            Object.values(fields).forEach(el=>el.disabled=!active);
            const key = active ? mobil.value+'|'+tanggal.value : '';
            if (key === lastKey) { calc(); return; }
            const initial = lastKey === null;
            const oldVehicle = lastKey === null ? '' : lastKey.split('|')[0];
            lastKey = key;
            const token = ++seq;
            if (controller) controller.abort();
            pending = false; error.textContent='';
            if (!active) { clear(); return; }
            const sameOriginal = originalIsVehicle && mobil.value === originalVehicle && !!originalVehicle;
            if (sameOriginal && tanggal.value === originalDate) {
                if (!initial) restore();
                driver.value = mobil.dataset.driverLama || (mobil.value !== 'historis' ? (typeof oliTujuanMaster !== 'undefined' ? (oliTujuanMaster.KENDARAAN.find(m=>String(m.id)===mobil.value)?.driver || '') : '') : '');
                // Preserve saved snapshots on ordinary edits, including intentionally empty fields.
                if (Number(mobil.dataset.idLama)>0 || mobil.value==='historis') return;
            } else {
                if (oldVehicle !== mobil.value) clear();
                else { previous.value=''; oldDate.value=''; calc(); }
            }
            if (!/^\d+$/.test(mobil.value) || !tanggal.value) return;
            const option = mobil.options[mobil.selectedIndex];
            driver.value = sameOriginal && mobil.dataset.driverLama ? mobil.dataset.driverLama : (option?.dataset.driver || (typeof oliTujuanMaster !== 'undefined' ? (oliTujuanMaster.KENDARAAN.find(m=>String(m.id)===mobil.value)?.driver || '') : ''));
            controller = new AbortController();
            const qs = new URLSearchParams({id_mobil:mobil.value,tanggal:tanggal.value,exclude:form.querySelector('[name=id_riwayat]')?.value || '0'});
            pending = true;
            fetch('ajax_riwayat_km_oli.php?'+qs,{signal:controller.signal,credentials:'same-origin',cache:'no-store'})
                .then(r=>{if(!r.ok) throw Error('HTTP');return r.json();})
                .then(r=>{
                    if(token!==seq) return;
                    if(r.status!=='success') throw Error('data');
                    if(!previous.value) previous.value=r.data.km_sebelumnya??'';
                    if(!oldDate.value) oldDate.value=r.data.terakhir_ganti_oli??'';
                    if(!(sameOriginal && mobil.dataset.driverLama)) driver.value=r.data.driver_tetap??'';
                    calc();
                }).catch(e=>{if(token===seq && e.name!=='AbortError') error.textContent='Riwayat KM gagal dimuat. Periksa data atau isi secara manual.';})
                .finally(()=>{if(token===seq) pending=false;});
        }
        [jenis,tipe,mobil,tanggal].forEach(el=>el.addEventListener('change',refresh));
        // Delegated events also work with Bootstrap edit modals.
        ['input','change','keyup'].forEach(event => panel.addEventListener(event, e => {
            if ([previous,current,oldDate,newDate].includes(e.target)) calc();
        }));
        form.addEventListener('submit',e=>{calc();if(pending){e.preventDefault();error.textContent='Riwayat KM sedang dimuat. Silakan simpan kembali setelah selesai.';} });
        if(edit) {
            form.closest('.modal').addEventListener('show.bs.modal',refresh);
            form.closest('.modal').addEventListener('shown.bs.modal',calc);
            refresh();
        } else refresh();
        calc();
    });
})();
