// Keep history out of search responses. The server authorizes each read afresh.
(() => {
    'use strict';
    // This deferred component can run before studio.js initializes StudioHeaders.
    const context = document.querySelector('meta[name="studio-context"]')?.content ?? '';
    for (const box of document.querySelectorAll('[data-clinical-alerts][data-patient-url]')) {
        if (box.dataset.bound) continue;
        const picker = box.hasAttribute('data-alert-picker');
        const select = picker && box.closest('form')?.querySelector('select[name="patient_id"]');
        if (picker && !select) continue;
        const fixedId = box.dataset.clinicalAlerts;
        const patientId = () => select ? select.value : fixedId;
        const dialog = box.closest('dialog');
        const drawer = box.closest('.app-drawer');
        const active = () => box.isConnected && !document.hidden && (!dialog || dialog.open)
            && (!drawer || drawer.getAttribute('aria-hidden') === 'false');
        const list = box.querySelector('ul'), status = box.querySelector('[data-assessment]');
        const refresh = box.querySelector('[data-alert-retry]');
        const previous = box.querySelectorAll('[data-earlier]');
        const exam = box.querySelector('[data-earlier-exam]');
        box.dataset.bound = 'true';
        refresh.hidden = false;
        let pending;

        function finish(abort = false) {
            if (!pending) return;
            clearTimeout(pending.timer);
            if (abort) pending.controller.abort();
            pending = null;
            refresh.removeAttribute('aria-disabled');
            box.removeAttribute('aria-busy');
        }
        function clear() {
            finish(true);
            box.dataset.clinicalAlerts = '';
            list.replaceChildren();
            status.textContent = '';
            for (const row of previous) {
                row.hidden = true;
                row.querySelector('bdi').textContent = '';
            }
            if (exam) exam.hidden = true;
        }
        async function update(force = false) {
            const id = patientId();
            if (!active() || !/^[1-9]\d*$/.test(id)) {
                clear();
                box.hidden = true;
                return;
            }
            if (!force && (id === box.dataset.clinicalAlerts || id === pending?.id)) return;
            clear();
            box.hidden = false;
            status.textContent = box.dataset.loading;
            // Keep keyboard focus on the same button throughout the read.
            refresh.setAttribute('aria-disabled', 'true');
            box.setAttribute('aria-busy', 'true');
            const request = pending = {id, controller:new AbortController()};
            const current = () => pending === request && patientId() === id && active();
            request.timer = setTimeout(() => {
                if (!current()) return;
                finish(true);
                status.textContent = box.dataset.timeout;
            }, 12000);
            try {
                const response = await fetch(box.dataset.patientUrl + '/' + id + '/clinical-alerts', {
                    headers:{'X-Studio-Context':context, ...window.StudioHeaders,
                        Accept:'application/json', 'X-Requested-With':'XMLHttpRequest'},
                    credentials:'same-origin', cache:'no-store', redirect:'error', signal:request.controller.signal
                });
                if (!current()) return;
                if ([401, 403, 422].includes(response.status)) {
                    const error = await response.json().catch(() => null);
                    if (!current()) return;
                    const changed = ['tenant_context_changed','tenant_context_missing'].includes(error?.error?.code);
                    status.textContent = changed ? box.dataset.context
                        : response.status === 422 ? box.dataset.unavailable : box.dataset.denied;
                    return;
                }
                if (!response.ok || response.redirected) throw Error();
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
                if (exam) exam.hidden = false;
                status.textContent = data.alerts.length ? '' : box.dataset.unconfirmed;
                box.dataset.clinicalAlerts = id;
            } catch {
                if (current()) status.textContent = box.dataset.unavailable;
            } finally {
                if (pending === request) finish();
            }
        }
        refresh.addEventListener('click', () => { if (!pending) update(true); });
        if (select) {
            select.addEventListener('change', () => update());
            select.addEventListener('patientselection', () => update());
            // Wait for the browser to restore the native field defaults.
            select.form.addEventListener('reset', () => {
                clear();
                box.hidden = true;
                setTimeout(() => update(), 0);
            });
        }
        const container = dialog || drawer;
        if (container) {
            new MutationObserver(() => update(!picker)).observe(container, {
                attributes:true, attributeFilter:[dialog ? 'open' : 'aria-hidden']
            });
        }
        // Tab switches often deliver both focus and visibility events. Consume each absence once.
        let away = document.hidden;
        function leave() {
            away = true;
            finish(true);
        }
        function resume() {
            if (!away || document.hidden) return;
            away = false;
            update(true);
        }
        window.addEventListener('blur', leave);
        window.addEventListener('focus', resume);
        window.addEventListener('pagehide', leave);
        window.addEventListener('pageshow', resume);
        document.addEventListener('visibilitychange', () => document.hidden ? leave() : resume());
        if (patientId() !== box.dataset.clinicalAlerts) update();
    }
})();
