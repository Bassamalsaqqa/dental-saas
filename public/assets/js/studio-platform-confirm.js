/* Clinic and account actions. Administrator assignment and restoration have their own guarded review. */
(() => {
    'use strict';
    const account = document.getElementById('platform-account-config');
    const config = JSON.parse((account || document.getElementById('clinic-ui')).textContent);
    const review = document.getElementById(account ? 'platform-account-confirm' : 'clinic-final-review');
    const proceed = review.querySelector('[data-account-proceed],[data-clinic-proceed]');
    const list = review.querySelector('dl');
    const heading = review.querySelector('h2');
    const actionLabel = heading.textContent.trim();
    const confirmLabel = proceed.textContent.trim();
    const labels = config.labels || {};
    const excluded = /\/admin\/(assign|replace|designate|restore)$/;
    let pending, approved;

    function values(form) {
        const rows = [];
        if (account) {
            rows.push([labels.account, config.account]);
            const source = form.closest('.platform-membership-review');
            if (source) rows.push([labels.clinic_id, source.querySelector('h2').textContent.trim()]);
        } else if (form.querySelector('[data-term-review]')) {
            for (const item of form.querySelectorAll('[data-term-label]')) {
                if (item.hasAttribute('data-term-projection') && item.hidden) continue;
                rows.push([item.dataset.termLabel, item.textContent.trim(), item]);
            }
        } else {
            rows.push([actionLabel, form.querySelector('h3').textContent.trim()]);
            const person = form.querySelector('[data-review-admin]');
            if (person) rows.push([person.dataset.reviewAdmin, person.textContent.trim()]);
        }
        const effect = form.dataset.accountEffect || form.querySelector('[data-review-note]')?.textContent;
        if (effect) rows.push([config.effect, effect.trim().replace(/\s+/g, ' ')
            .replace(/\b\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC\b/g, '\u2066$&\u2069')]);
        for (const field of form.elements) {
            if (!field.name || field.type === 'hidden' || field.disabled || field.type === 'submit') continue;
            if (field.type === 'radio' && !field.checked) continue;
            const title = field.dataset.reviewLabel || field.labels?.[0]?.textContent.trim() || labels[field.name] || field.name;
            let value;
            if (field.type === 'password' || field.autocomplete === 'new-password') value = config.hidden;
            else if (field.type === 'radio' && field.name === 'extra_intent') value = field.labels[0].textContent.trim();
            else if (field.type === 'checkbox') value = field.checked
                ? field.dataset.reviewOn || config.yes : field.dataset.reviewOff || config.no;
            else if (field.tagName === 'SELECT') value = field.selectedOptions[0]?.textContent.trim() || field.value;
            else if (field.type === 'datetime-local') value = field.value.replace('T', ' ') || config.unchanged;
            else value = field.value;
            rows.push([title, value]);
        }
        return rows;
    }

    const duration = document.getElementById('clinic-duration');
    if (duration) {
        const projection = duration.form.querySelector('[data-term-projection]');
        function showProjection() {
            const end = duration.selectedOptions[0]?.dataset.termEnd;
            projection.hidden = !duration.value;
            projection.replaceChildren();
            if (!duration.value) return;
            if (!end) {
                projection.textContent = projection.dataset.relative;
                return;
            }
            const time = document.createElement('time');
            time.dateTime = end.replace(' ', 'T') + 'Z';
            time.dir = 'ltr';
            time.textContent = end + ' UTC';
            const local = document.createElement('bdi');
            local.textContent = new Date(time.dateTime).toLocaleString(document.documentElement.lang, {
                year:'numeric', month:'long', day:'numeric', hour:'numeric', minute:'2-digit',
                second:'2-digit', timeZoneName:'short'
            });
            projection.append(time, ' · ', projection.dataset.localLabel, ' ', local);
        }
        duration.addEventListener('change', showProjection);
        duration.form.addEventListener('reset', () => queueMicrotask(showProjection));
        window.addEventListener('pageshow', showProjection);
        showProjection();
    }

    function show(form, button) {
        const rows = values(form);
        const dialog = form.closest('dialog');
        pending = {form, button, dialog, url:form.action, rows, trigger:button || document.activeElement};
        if (account) heading.textContent = form.dataset.accountConfirm;
        else {
            const term = form.querySelector('[data-term-review]')?.dataset.termReview;
            heading.textContent = term || actionLabel;
            proceed.textContent = term || confirmLabel;
        }
        review.classList.toggle('is-destructive', /\/(terminate|suspend|cancel|remove)$/.test(new URL(form.action).pathname));
        list.replaceChildren();
        for (const [key, value, source] of rows) {
            const term = document.createElement('dt');
            const detail = document.createElement('dd');
            term.textContent = key;
            if (source) {
                // Preserve the server-rendered bdi boundaries around plan, reference and UTC dates.
                for (const node of source.childNodes) detail.append(node.cloneNode(true));
            } else {
                detail.textContent = value;
                detail.dir = 'auto';
            }
            if (account) {
                const group = document.createElement('div');
                group.append(term, detail);
                list.append(group);
            } else list.append(term, detail);
        }
        review.showModal();
        review.scrollTop = 0;
        list.parentElement.scrollTop = 0;
    }

    for (const form of document.querySelectorAll('form[data-clinic-review],form[data-account-confirm]')) {
        if (excluded.test(new URL(form.action).pathname)) continue;
        form.addEventListener('submit', event => {
            if (approved === form) return;
            event.preventDefault();
            if (!review.open && form.reportValidity()) show(form, event.submitter);
        });
        form.closest('dialog')?.addEventListener('close', () => {
            if (pending?.form === form) review.close();
            for (const field of form.querySelectorAll('input[autocomplete=new-password]')) field.value = '';
        });
        form.addEventListener('input', () => { if (pending?.form === form) review.close(); });
    }
    review.querySelector('[data-clinic-cancel]')?.addEventListener('click', () => review.close());
    review.addEventListener('close', () => {
        if (review.open || !pending) return;
        const {trigger} = pending;
        pending = null;
        heading.textContent = actionLabel;
        proceed.textContent = confirmLabel;
        if (trigger?.isConnected) trigger.focus();
    });
    proceed.addEventListener('click', () => {
        if (!pending || !review.open) return;
        const {form, dialog, url, button, rows} = pending;
        review.close();
        if (!form.isConnected || (dialog && !dialog.open) || form.action !== url ||
                JSON.stringify(values(form)) !== JSON.stringify(rows)) return;
        approved = form;
        try { form.requestSubmit(button || undefined); }
        finally { approved = null; }
    });
    window.addEventListener('pagehide', () => {
        if (pending) review.close();
        for (const field of document.querySelectorAll('input[autocomplete=new-password]')) field.value = '';
    });
})();
