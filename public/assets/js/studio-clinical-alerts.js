// Keep history out of search responses. The server authorizes each selection afresh.
(() => {
    'use strict';
    for (const box of document.querySelectorAll('[data-clinical-alerts][data-patient-url]')) {
        const select = box.closest('form')?.querySelector('select[name="patient_id"]');
        if (!select || box.dataset.bound) continue;
        box.dataset.bound = 'true';
        const list = box.querySelector('ul'), status = box.querySelector('[data-assessment]');
        const retry = box.querySelector('[data-alert-retry]');
        const previous = box.querySelectorAll('[data-earlier]');
        let pending;
        function clear() {
            pending?.abort();
            pending = null;
            box.hidden = true;
            box.dataset.clinicalAlerts = '';
            retry.hidden = true;
            list.replaceChildren();
            status.textContent = '';
            for (const row of previous) {
                row.hidden = true;
                row.querySelector('bdi').textContent = '';
            }
        }
        async function update() {
            const id = select.value;
            if (id && id === box.dataset.clinicalAlerts) return;
            clear();
            if (!/^[1-9]\d*$/.test(id)) return;
            box.hidden = false;
            status.textContent = box.dataset.loading;
            const request = pending = new AbortController();
            const current = () => request === pending && select.value === id && box.isConnected;
            try {
                const response = await fetch(box.dataset.patientUrl + '/' + id + '/clinical-alerts', {
                    headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},
                    credentials:'same-origin', cache:'no-store', redirect:'error', signal:request.signal
                });
                if (!response.ok) throw Error();
                const data = await response.json();
                if (!current()) return;
                if (String(data.patient_id) !== id || !Array.isArray(data.alerts)
                    || typeof data.medical_history !== 'string' || typeof data.allergies !== 'string') throw Error();
                list.replaceChildren(...data.alerts.map(alert => {
                    if (!alert || typeof alert.label !== 'string' || typeof alert.details !== 'string') throw Error();
                    const item = document.createElement('li'), title = document.createElement('strong');
                    title.textContent = alert.label + ' · ' + box.dataset.yes;
                    item.append(title);
                    if (alert.details) {
                        const detail = document.createElement('bdi');
                        detail.textContent = alert.details;
                        item.append(' ', detail);
                    }
                    return item;
                }));
                for (const row of previous) {
                    const text = data[row.dataset.earlier];
                    row.querySelector('bdi').textContent = text;
                    row.hidden = !text;
                }
                status.textContent = data.alerts.length ? '' : box.dataset.unconfirmed;
                box.dataset.clinicalAlerts = id;
            } catch {
                if (!current()) return;
                clear();
                box.hidden = false;
                status.textContent = box.dataset.unavailable;
                retry.hidden = false;
            }
        }
        retry.addEventListener('click', () => {
            // The initial server render can know the selection without a successful read.
            box.dataset.clinicalAlerts = '';
            update();
        });
        select.addEventListener('change', update);
        select.addEventListener('patientselection', update);
        // A native reset button can run microtasks before the browser restores field defaults.
        select.form.addEventListener('reset', () => {
            clear();
            setTimeout(() => { if (select.isConnected && (!dialog || dialog.open)) update(); }, 0);
        });
        const dialog = select.closest('dialog');
        if (dialog) {
            dialog.addEventListener('close', clear);
            new MutationObserver(() => { if (dialog.open) update(); }).observe(dialog, {attributes:true,attributeFilter:['open']});
        }
        if (select.value !== box.dataset.clinicalAlerts) update();
    }
})();
