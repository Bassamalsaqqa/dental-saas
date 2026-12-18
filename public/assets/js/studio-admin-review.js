// Local confirmation only. Lifecycle permissions and eligibility remain server decisions.
(() => {
    'use strict';
    const ui = JSON.parse(document.getElementById('admin-review-config').textContent);
    const profile = !!ui.account;
    const review = document.getElementById(profile ? 'platform-account-confirm' : 'clinic-final-review');
    const proceed = review.querySelector('[data-account-proceed],[data-clinic-proceed]');
    const csrf = document.querySelector('meta[name="csrf-name"]').content;
    const identity = text => /^\u2066#([1-9]\d*)\u2069 · \u2068.*\u2069$/su.exec(text)?.[1];
    const selector = profile ? 'form[action$="/admin/designate"],form[action$="/admin/restore"]'
        : '#clinic-admin-assign form,#clinic-admin-replace form,#clinic-admin-restore form';
    const heading = review.querySelector('h2');
    const defaultTitle = heading.textContent;
    let pending, approval;

    function dismiss() {
        if (!pending) return;
        const {source, trigger} = pending;
        pending = null;
        if (review.open) review.close();
        heading.textContent = defaultTitle;
        if (source.open && trigger?.isConnected) trigger.focus();
    }
    window.addEventListener('pageshow', dismiss);
    review.addEventListener('close', () => { if (!review.open) dismiss(); });

    function show(title, rows) {
        review.classList.remove('is-destructive');
        heading.textContent = title;
        const list = review.querySelector('dl');
        list.replaceChildren();
        for (const [caption, value] of rows) {
            const key = document.createElement('dt');
            const detail = document.createElement('dd');
            key.textContent = caption;
            detail.textContent = value;
            detail.dir = 'auto';
            if (profile) {
                const group = document.createElement('div');
                group.append(key, detail);
                list.append(group);
            } else list.append(key, detail);
        }
        review.showModal();
        review.scrollTop = 0;
        list.parentElement.scrollTop = 0;
    }

    const ready = [];
    for (const form of document.querySelectorAll(selector)) {
        const submit = form.querySelector('button[data-review-enable]');
        if (!submit) continue;
        const source = form.closest('dialog');
        const action = form.action;
        const route = new URL(action).pathname.match(/\/(users|clinics)\/(\d+)\/admin\/(\w+)$/);
        const clinic = profile ? source.querySelector('h2') : form.querySelector('h3');
        const outgoing = form.querySelector('[data-outgoing]');
        const fixed = form.querySelector('[data-review-admin]');
        const select = form.querySelector('select[name=user_id]');
        const options = new Map(Array.from(select?.options || [], option =>
            [option, [option.dataset.adminLabel, option.textContent]]));
        const radios = new Map(Array.from(form.querySelectorAll('input[type=radio]'), radio =>
            [radio, [radio.value, radio.closest('label').textContent.trim()]]));
        const fallback = profile ? form.dataset.fallback === '1' : select && !outgoing && ui.fallback;
        const title = route?.[3] === 'restore' ? ui.restore
            : outgoing ? ui.replace : fallback ? ui.confirm : ui.assign;
        const original = [clinic, outgoing, fixed].map(node => node?.textContent.trim());
        const error = document.createElement('p');
        error.setAttribute('role', 'alert');
        error.className = 'form-notice';
        error.hidden = true;
        form.prepend(error);

        function snapshot(button) {
            if (!route || !source.open || !form.isConnected || form.closest('dialog') !== source ||
                form.action !== action || form.method !== 'post' || Array.from(form.elements).some(control => control.type === 'password') ||
                (button && (!button.isConnected || button.form !== form || button.type !== 'submit' ||
                    button.matches(':disabled,[formaction],[formmethod],[formnovalidate]')))) return;
            const data = new FormData(form, button);
            if (data.getAll(csrf).length !== 1) return;
            const single = name => data.getAll(name).length === 1 ? data.get(name) : null;
            const [location, previous, restored] = original;
            if ([clinic, outgoing, fixed].some((node, i) => node &&
                (!source.contains(node) || node.textContent.trim() !== original[i]))) return;
            const option = select?.selectedOptions[0];
            const [label, text] = options.get(option) || [];
            const incoming = profile ? ui.account : select ? label : restored;
            const id = identity(incoming);
            if (!id || !identity(location) || identity(location) !== (profile ? single('clinic_id') : route[2]) ||
                id !== (profile ? route[2] : single('user_id')) ||
                (select && (select.form !== form || option.textContent !== text || option.dataset.adminLabel !== label)) ||
                (!profile && fallback && id !== String(fallback)) ||
                (profile && !outgoing && route[3] === 'designate' && single('expected_admin_id') !== '') ||
                (route[3] === 'restore' && single('expected_designated_admin_id') !== id)) return;
            const rows = [[ui.clinic, location], [ui.incoming, incoming],
                [ui.effect, route[3] === 'restore' ? ui.repair : ui.promotion]];
            if (outgoing) {
                const radio = form.querySelector('input[type=radio]:checked');
                const [value, caption] = radios.get(radio) || [];
                if (!identity(previous) || identity(previous) === id || identity(previous) !== single('expected_admin_id') ||
                    !value || value !== single('previous_admin_action') || radio.closest('label')?.textContent.trim() !== caption) return;
                rows.push([ui.outgoing, previous], [ui.previous, caption], [ui.effect, ui[value]]);
            }
            if (profile) {
                const reason = single('reason');
                if (typeof reason !== 'string') return;
                if (reason.trim()) rows.push([ui.reason, reason.trim()]);
            }
            const entries = Array.from(data).filter(([name]) => name !== csrf);
            if (entries.some(([,value]) => typeof value !== 'string')) return;
            return {rows, key: JSON.stringify([action, form.method, entries, rows]), option};
        }

        function changed() {
            error.textContent = ui.changed;
            error.hidden = false;
        }
        form.addEventListener('submit', event => {
            const button = event.submitter;
            const ticket = approval;
            approval = null;
            // A failed snapshot must never fall through to native submission.
            let current;
            try {
                current = snapshot(button);
            } catch {
                event.preventDefault();
                return changed();
            }
            if (ticket && ticket.form === form && ticket.button === button && current &&
                ticket.key === current.key && ticket.option === current.option) return;
            event.preventDefault();
            if (review.open) return;
            if (pending) dismiss();
            observer.takeRecords();
            if (!current) return changed();
            error.hidden = true;
            pending = {...current, form, source, button, trigger: button || document.activeElement, snapshot, changed};
            show(title, current.rows);
        });
        ready.push({form, submit});
    }

    // A close event is queued and can arrive after a synchronous reopen.
    const closed = record => record.oldValue !== null &&
        (record.target === pending?.source || record.target === review);
    const observer = new MutationObserver(records => {
        if (pending && records.some(closed)) dismiss();
    });
    const sources = Array.from(document.querySelectorAll(selector), form => form.closest('dialog'));
    for (const dialog of new Set([review, ...sources])) {
        observer.observe(dialog, {attributes:true, attributeFilter:['open'], attributeOldValue:true});
    }
    proceed.addEventListener('click', () => {
        if (!pending) return;
        const ticket = pending;
        const open = review.isConnected && review.open && !observer.takeRecords().some(closed);
        const shown = Array.from(review.querySelectorAll('dl dt,dl dd'), node => node.textContent);
        dismiss();
        if (!open) return;
        const current = ticket.snapshot(ticket.button);
        if (JSON.stringify(shown) !== JSON.stringify(ticket.rows.flat()) ||
            !current || current.key !== ticket.key || current.option !== ticket.option) return ticket.changed();
        approval = ticket;
        try {
            ticket.form.requestSubmit(ticket.button || undefined);
        } finally {
            approval = null;
        }
    });

    // Only server-eligible forms become POST forms after both handlers are installed.
    for (const {form, submit} of ready) {
        form.querySelector('[data-review-unavailable]').hidden = true;
        form.method = 'post';
        submit.disabled = false;
    }
})();
