/* Patient tabs and filters live in studio-patient-sections and the server-rendered history. */
(() => {
    'use strict';

    for (const button of document.querySelectorAll('.patient-workspace button,.app-drawer button')) {
        if (button.textContent.trim() || button.querySelector('svg')) continue;
        const label = button.getAttribute('aria-label') || button.title;
        if (label) button.textContent = label;
    }
    for (const table of document.querySelectorAll('.patient-record-table')) {
        const count = table.tHead?.rows[0]?.cells.length || 0;
        if (count > 1 && !table.dataset.gridWidths) {
            const widths = Array(count).fill(72 / (count - 1));
            widths[1] = 28;
            table.dataset.gridWidths = widths.join(',');
        }
    }
    for (const nav of document.querySelectorAll('.patient-workspace nav[aria-label]')) {
        if (!nav.closest('.patient-shell-nav')) nav.classList.add('patient-history-navigation');
    }
    for (const tab of document.querySelectorAll('.patient-workspace .tab-button')) {
        tab.addEventListener('click', () => requestAnimationFrame(() => window.dispatchEvent(new Event('resize'))));
    }

    // Keep native links, text selection and embedded actions independent from the row shortcut.
    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.altKey) return;
        const row = event.target.closest('.patient-record-row[data-href]');
        if (!row?.dataset.href || event.target.closest('a,button,input,select,textarea,label,form,summary,[contenteditable]')
            || window.getSelection()?.toString()) return;
        const target = new URL(row.dataset.href, location.href);
        if (target.origin !== location.origin) return;
        if (event.ctrlKey || event.metaKey || event.shiftKey) window.open(target.href, '_blank', 'noopener');
        else if (row.dataset.ledgerRow) row.querySelector('[data-ledger-action="view"]')?.click();
        else location.assign(target.href);
    });

    // Stock and charge rows can be added after the drawer is opened.
    let nextId = 0;
    function connectLabels(root) {
        for (const field of root.querySelectorAll('input:not([type=hidden]),select,textarea')) {
            if (field.labels?.length || field.hasAttribute('aria-label') || field.hasAttribute('aria-labelledby')) continue;
            const label = Array.from(field.parentElement.children).find(n => n.tagName === 'LABEL'
                && !n.querySelector('input,select,textarea') && n.textContent.trim() && !n.htmlFor);
            if (label) {
                if (!field.id) field.id = 'context-field-' + (++nextId);
                label.htmlFor = field.id;
            } else if (field.tagName === 'SELECT') {
                const text = field.dataset.placeholder || field.options[0]?.textContent;
                if (text) field.setAttribute('aria-label', text.trim());
            }
        }
    }
    for (const root of document.querySelectorAll('.contextual-fields')) {
        connectLabels(root);
        new MutationObserver(() => connectLabels(root)).observe(root, {childList:true, subtree:true});
    }

    const paymentDrawer = document.getElementById('patientPaymentDrawer');
    const reminder = paymentDrawer?.querySelector('[data-receipt-handoff]');
    if (reminder) {
        let handoff, loading = false, failures = 0;
        const labels = JSON.parse(reminder.dataset.receiptHandoff);
        const status = reminder.querySelector('[data-invoice-status]');
        const retry = reminder.querySelector('[data-invoice-retry]');
        const open = () => paymentDrawer.getAttribute('aria-hidden') === 'false';
        const sync = async () => {
            if (!open()) return handoff?.close();
            if (handoff) return handoff.open();
            if (loading) return;
            loading = true;
            status.textContent = labels.loading;
            if (document.activeElement === retry) status.focus();
            retry.hidden = true;
            try {
                // A failed module fetch can be cached for the lifetime of the page.
                const url = new URL(reminder.dataset.module, document.baseURI);
                if (failures) url.searchParams.set('retry', failures);
                await import(url.href);
                if (!open()) return;
                handoff = window.initReceiptHandoff(reminder.closest('form'), reminder);
                retry.removeEventListener('click', sync);
            } catch {
                failures++;
                status.textContent = labels.loadFailed;
                retry.hidden = false;
            } finally {
                loading = false;
            }
        };
        retry.addEventListener('click', sync);
        new MutationObserver(sync).observe(paymentDrawer, { attributes:true, attributeFilter:['aria-hidden'] });
        sync();
    }

    const dialog = document.getElementById('patient-whatsapp');
    if (!dialog || !window.StudioCommand) return;
    const form = dialog.querySelector('form');
    const input = form.elements.wa_number;
    const revision = form.elements.record_revision;
    const reviewed = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
    const submit = form.querySelector('[type=submit]');
    const review = form.querySelector('[data-command-review]');
    const dismiss = form.querySelector('[data-close]');
    const cancel = dismiss.textContent;
    const error = document.getElementById('patient-wa-error');
    const current = form.querySelector('[data-wa-current]');
    const saved = form.querySelector('[data-wa-saved]');
    const busy = window.StudioCommand.pending(dialog, form.querySelector('[data-wa-pending]'));

    function clearError() {
        error.hidden = true;
        error.textContent = '';
        input.removeAttribute('aria-invalid');
    }
    function invalid() {
        input.setAttribute('aria-invalid', 'true');
        error.textContent = form.dataset.invalid;
        error.hidden = false;
        input.focus();
    }
    input.addEventListener('input', () => { if (!input.readOnly) clearError(); });
    dialog.addEventListener('close', () => {
        if (dialog.open || !review.hidden) return;
        clearError();
        input.value = input.defaultValue;
        input.readOnly = false;
        submit.hidden = false;
        submit.disabled = !reviewed(revision?.value);
        dismiss.textContent = cancel;
        saved.hidden = true;
    });
    form.noValidate = true;
    submit.disabled = !reviewed(revision?.value);
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!dialog.open || submit.disabled) return;
        const typed = window.StudioDigits(input.value).trim();
        const digits = typed.replace(/\D/g, '');
        if (!/^\+?[\d\s().-]+$/.test(typed) || digits.length < 8 || digits.length > 15) {
            invalid();
            return;
        }

        clearError();
        const number = '+' + digits;
        const body = new FormData(form);
        body.set('wa_number', number);
        submit.disabled = true;
        input.readOnly = true;
        busy(true);
        let message = form.dataset.unknown;
        try {
            const {response, result} = await window.StudioCommand.send(form.action, 'POST', body);
            busy(false);
            if (response.ok && result?.success === true && result.wa_number === number
                && typeof result.stopped === 'boolean' && reviewed(result.record_revision)) {
                revision.value = result.record_revision;
                if (window.StudioDigits(input.defaultValue).replace(/\D/g, '') !== digits) {
                    form.querySelector('[data-wa-detach]')?.remove();
                }
                for (const warning of document.querySelectorAll('[data-wa-stopped]')) warning.hidden = !result.stopped;
                input.value = input.defaultValue = number;
                current.querySelector('bdi').dir = 'ltr';
                current.querySelector('bdi').textContent = number;
                current.querySelector('span').textContent = form.dataset.pendingLabel;
                current.hidden = false;
                const label = input.labels[0].textContent;
                document.getElementById('patient-wa-title').textContent = label;
                submit.hidden = true;
                dismiss.textContent = dismiss.dataset.done;
                saved.hidden = false;
                saved.focus();
                return;
            }
            if (response.ok && result?.success === false && result.message === form.dataset.invalid) {
                input.readOnly = submit.disabled = false;
                invalid();
                return;
            }
            const denial = window.StudioAccessMessage(dialog, response.status, result);
            if (denial) message = denial;
            else if (response.status === 409 && result?.requires_review === true) message = form.dataset.stale;
            else if (response.ok && result?.success === false) message = form.dataset.failed;
        } catch {
            busy(false);
        }
        // A changed account or an uncertain write needs a fresh read before a second attempt.
        error.textContent = message;
        error.hidden = false;
        submit.hidden = true;
        review.hidden = false;
        error.focus();
    });
})();
