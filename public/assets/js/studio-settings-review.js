(() => {
    'use strict';
    const form = document.querySelector('form[data-review-profile], form[data-plan-request]');
    const dialog = document.getElementById('settings-change-review');
    if (!form || !dialog) return;
    const plan = form.hasAttribute('data-plan-request');
    const list = dialog.querySelector('dl');
    const labels = dialog.dataset;
    let pending, approved;

    function changes() {
        const rows = [];
        const fields = plan ? [form.elements.plan_id, form.elements.duration, form.elements.reason]
            : form.querySelectorAll('[data-saved]');
        for (const field of fields) {
            const saved = field.dataset.saved;
            let value = field.selectedOptions?.[0]?.textContent.trim() ?? field.value;
            if (field.type === 'file') {
                // The server gives a replacement upload precedence over removal.
                value = field.files[0]?.name || (form.elements.clinic_logo_remove?.checked ? field.dataset.removed : saved);
            }
            if (plan ? !value : value === saved && !field.files?.length) continue;
            rows.push([field.labels[0].textContent.trim(), saved, value]);
        }
        return rows;
    }

    function row(title, value) {
        const group = document.createElement('div');
        const term = document.createElement('dt');
        const entry = document.createElement('dd');
        const text = document.createElement('bdi');
        term.textContent = title;
        text.textContent = value || labels.empty;
        entry.append(text);
        group.append(term, entry);
        list.append(group);
    }

    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        const rows = changes();
        if (!rows.length || approved === JSON.stringify(rows)) return;
        event.preventDefault();
        pending = {button:event.submitter, snapshot:JSON.stringify(rows)};
        list.replaceChildren();
        for (const [title, saved, value] of rows) {
            if (saved !== undefined) row(title + ' · ' + labels.current, saved);
            row(saved === undefined ? title : title + ' · ' + labels.proposed, value);
        }
        if (!dialog.open) dialog.showModal();
        dialog.scrollTop = 0;
    });
    dialog.addEventListener('close', () => { if (!dialog.open) pending = null; });
    dialog.querySelector('[data-accept]').addEventListener('click', () => {
        if (!dialog.open || !pending) return;
        const {button, snapshot} = pending;
        dialog.close();
        approved = snapshot;
        try { form.requestSubmit(button || undefined); }
        finally { approved = null; }
    });
})();
