// Stay in the standalone form until the operator explicitly chooses a specific invoice.
window.initReceiptHandoff = (form, panel) => {
    'use strict';
    const labels = JSON.parse(panel.dataset.receiptHandoff);
    const {patient_id: patient, transaction_type: type, amount_original: amount, rendered_context: context} = form.elements;
    const control = key => panel.querySelector('[data-invoice-' + key + ']');
    const status = control('status'), options = control('options'), list = options.querySelector('ul');
    const choose = panel.querySelector('[data-patient-statement]'), review = control('review');
    const keep = control('continue'), retry = control('retry'), prev = control('prev'), next = control('next');
    const distribution = form.elements.after_payment && control('distribution');
    const dialog = form.closest('dialog');
    let current = '', dismissed = panel.dataset.returned === '1' ? patient.value : '';
    let result, request, staging = false, choosing = false;
    const selected = () => type.value === 'payment' && !patient.disabled && /^[1-9]\d*$/.test(patient.value)
        ? patient.value : '';
    const valid = pending => request === pending && form.isConnected && selected() === current;
    const isolate = value => '\u2066' + value + '\u2069';
    const headers = () => {
        if (!context?.value) throw Error('Missing context');
        return {'X-Studio-Context': context.value, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'};
    };

    window.initReceiptMoneyInputs?.(form);
    const decimal = value => (window.StudioDigits?.(value) ?? value).replace(/٫/g, '.');

    function clear() {
        request?.abort();
        request = result = null;
        if (staging) form.inert = staging = false;
        choosing = false;
        status.textContent = '';
        choose.hidden = keep.hidden = retry.hidden = review.hidden = options.hidden = true;
        if (distribution) control('limited').hidden = distribution.hidden = distribution.disabled = true;
        list.replaceChildren();
    }

    const adjusted = () => form.elements.provider_split_enabled?.checked ||
        ['discount_amount', 'tax_percentage'].some(name => Number(decimal(form.elements[name]?.value || '0')) !== 0);

    function paymentOptions() {
        if (!distribution || !result?.count) return;
        const {payment_method, currency, examination_id, check_scan} = form.elements;
        const limited = !!(adjusted() || examination_id?.value || check_scan?.files?.length ||
            (currency?.value && currency.value !== result.currency) ||
            (payment_method?.value && !['cash','bank_transfer','card'].includes(payment_method.value)));
        control('limited').hidden = !limited;
        distribution.hidden = distribution.disabled = limited;
        choose.hidden = !limited || choosing;
        keep.hidden = !limited || dismissed === current;
        if (!limited) {
            choosing = false;
            options.hidden = true;
        }
    }
    if (distribution) {
        form.addEventListener('change', paymentOptions);
        form.addEventListener('input', paymentOptions);
    }

    function warnings(data) {
        return [data.uncertain && labels.uncertain, data.incompatible && labels.incompatible].filter(Boolean);
    }

    function showChoices() {
        choosing = true;
        options.hidden = false;
        choose.hidden = true;
        keep.hidden = false;
        prev.hidden = result.page <= 1;
        next.hidden = result.page >= result.pages;
        list.replaceChildren();
        for (const row of result.rows) {
            const item = document.createElement('li'), button = document.createElement('button');
            button.type = 'button';
            button.className = 'button secondary';
            button.textContent = [isolate(row.number), isolate(row.date), labels.remaining + ' ' +
                isolate(row.due + ' ' + result.currency)].join(' · ');
            button.addEventListener('click', () => switchTo(row.id));
            item.append(button);
            list.append(item);
        }
        list.querySelector('button')?.focus();
    }

    async function lookup(page = 1, expand = false) {
        clear();
        if (!current) return;
        choosing = expand;
        const pending = request = new AbortController();
        const timeout = setTimeout(() => pending.abort(), 15000);
        status.textContent = labels.loading;
        const url = new URL(choose.href);
        url.searchParams.set('account', current);
        url.searchParams.delete('task');
        review.href = url.href;
        url.searchParams.set('task', 'receive');
        url.searchParams.set('lookup', 'invoices');
        url.searchParams.set('page', page);
        try {
            const response = await fetch(url, {signal: pending.signal, credentials: 'same-origin',
                cache: 'no-store', redirect: 'error', headers: headers()});
            if (!response.ok || response.redirected) throw Error('Unavailable');
            const data = await response.json();
            if (!valid(pending)) return;
            if (String(data.patient) !== current || !Array.isArray(data.rows) ||
                !Number.isSafeInteger(data.count) || data.count < 0 || !!data.rows.length !== !!data.count ||
                !data.rows.every(row => Number.isSafeInteger(row.id) && row.id > 0 && /^\d+\.\d{2}$/.test(row.due)) ||
                typeof data.uncertain !== 'boolean' || typeof data.incompatible !== 'boolean' ||
                (data.count && (data.currency !== form.dataset.baseCurrency || !/^\d+\.\d{2}$/.test(data.total)))) {
                throw Error('Unverified result');
            }
            result = data;
            const messages = [];
            if (data.count) {
                if (dismissed !== current) messages.push(labels.summary.replace('%COUNT%', data.count)
                    .replace('%TOTAL%', isolate(data.total + ' ' + data.currency)));
                if (distribution) {
                    paymentOptions();
                } else {
                    choose.hidden = false;
                    keep.hidden = dismissed === current;
                }
            }
            messages.push(...warnings(data));
            review.hidden = !!data.count && !data.uncertain && !data.incompatible;
            retry.hidden = !!data.count || (!data.uncertain && !data.incompatible);
            status.textContent = messages.join(' ') || (data.count ? '' : labels.none);
            choosing = expand && !!data.count;
            if (choosing) showChoices();
            else if (expand) status.focus();
        } catch {
            if (!valid(pending)) return;
            choosing = false;
            status.textContent = labels.failed;
            retry.hidden = review.hidden = false;
            if (expand) retry.focus();
        } finally {
            clearTimeout(timeout);
        }
    }

    async function switchTo(invoice) {
        if (staging || !current || selected() !== current || !result?.rows.some(row => row.id === invoice)) return;
        if (form.elements.check_scan?.files?.length) {
            status.textContent = labels.attachment;
            status.focus();
            return;
        }
        if (adjusted()) {
            status.textContent = labels.separate;
            status.focus();
            return;
        }
        const pending = request = new AbortController();
        const body = new URLSearchParams();
        for (const field of [...labels.fields, 'rendered_context', 'transaction_type', 'return_to']) {
            body.set(field, form.elements.namedItem(field)?.value ?? '');
        }
        body.set('invoice_id', invoice);
        body.set('base_currency', form.dataset.baseCurrency);
        const previousStatus = status.textContent;
        const trigger = document.activeElement;
        let ledger, restoreChoice = true;
        const active = () => valid(pending) && (!ledger || ledger.current());
        staging = true;
        status.textContent = labels.loading;
        form.inert = true;
        try {
            ledger = form.prepareLedgerReturn?.(body.get('return_to'), pending.signal);
            if (ledger) {
                const target = await ledger.target;
                if (!target || !active()) return;
                body.set('return_to', target);
            }
            const {response, result: data} = await window.StudioCommand.send(panel.dataset.draftUrl, 'POST', body, headers());
            if (!active()) return;
            if (!response.ok) throw Error('Unavailable');
            if (!/^[a-f0-9]{32}$/.test(data.token)) throw Error('Missing draft');
            const target = new URL(panel.dataset.financeUrl + '/' + invoice);
            target.searchParams.set('receipt_draft', data.token);
            if (data.return_to && data.return_to === body.get('return_to')) {
                target.searchParams.set('return_to', data.return_to);
            }
            target.hash = 'record-payment';
            // The server has retained the draft. The invoice still requires an explicit save.
            restoreChoice = false;
            if (dialog) dialog.close();
            else form.dispatchEvent(new Event('studio:form-saved'));
            location.replace(target.href);
        } catch {
            if (!active()) return;
            restoreChoice = false;
            status.textContent = labels.draftFailed;
            form.inert = false;
            status.focus();
        } finally {
            ledger?.finish();
            if (request === pending) {
                form.inert = staging = false;
                if (restoreChoice) {
                    status.textContent = previousStatus;
                    if (document.activeElement === document.body && form.contains?.(trigger)) trigger.focus();
                }
            }
        }
    }

    function sync() {
        if (current === selected()) return;
        current = selected();
        if (current && dismissed !== current) dismissed = '';
        lookup();
    }
    choose.addEventListener('click', event => {
        if (!result?.count || !current || current !== selected() || event.ctrlKey || event.metaKey ||
            event.shiftKey || event.altKey || event.button !== 0) return;
        event.preventDefault();
        showChoices();
    });
    keep.addEventListener('click', () => {
        choosing = false;
        dismissed = current;
        options.hidden = keep.hidden = true;
        choose.hidden = false;
        status.textContent = warnings(result).join(' ');
        amount.focus();
    });
    retry.addEventListener('click', () => lookup(1, true));
    prev.addEventListener('click', () => lookup(result.page - 1, true));
    next.addEventListener('click', () => lookup(result.page + 1, true));
    patient.addEventListener('change', sync);
    patient.addEventListener('patientselection', sync);
    type.addEventListener('change', sync);
    form.addEventListener('input', event => { if (event.target.id === patient.id + '-search') sync(); });
    form.addEventListener('reset', () => setTimeout(sync, 0));
    form.addEventListener('submit', event => {
        if (staging || choosing) {
            event.preventDefault();
            if (!staging) (keep.hidden ? status : keep).focus();
        }
    }, true);
    dialog?.addEventListener('close', clear, {once: true});
    clear();
    sync();
    if (panel.dataset.returned === '1') amount.focus();

    // Patient drawers retain the same form between openings. Retire the lookup, not the entered values.
    return {
        open: sync,
        close() {
            current = dismissed = '';
            clear();
        }
    };
};
