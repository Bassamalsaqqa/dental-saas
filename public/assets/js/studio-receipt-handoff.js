// Stay in the standalone form until the operator explicitly chooses a specific invoice.
window.initReceiptHandoff = (form, panel) => {
    'use strict';
    const labels = JSON.parse(panel.dataset.receiptHandoff);
    const {patient_id: patient, transaction_type: type, amount_original: amount, rendered_context: context} = form.elements;
    const control = key => panel.querySelector('[data-invoice-' + key + ']');
    const status = control('status'), options = control('options'), list = options.querySelector('ul');
    const choose = panel.querySelector('[data-patient-statement]'), review = control('review');
    const keep = control('continue'), retry = control('retry'), prev = control('prev'), next = control('next');
    const offer = control('offer'), apply = offer.querySelector('a');
    // Keep the choice before the amount in both the patient drawer and full payment form.
    const amountSection = amount.closest('.finance-entry-amount, .form-section, .form-grid');
    if (amountSection) amountSection.prepend(offer);
    else form.prepend(offer);
    offer.querySelector('button').addEventListener('click', () => amount.focus());
    const distribution = form.elements.after_payment && control('distribution');
    const editor = distribution && control('editor');
    const separate = distribution && control('separate');
    function fallback(show) {
        control('fallback').hidden = separate.disabled = !show;
        if (!show) separate.checked = false;
    }
    let splits = [], missingSplit = false, edited = false, splitValid = false, expanded = false;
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
        offer.hidden = true;
        apply.removeAttribute('href');
        choose.hidden = keep.hidden = retry.hidden = review.hidden = options.hidden = true;
        if (distribution) {
            fallback(false);
            control('limited').hidden = distribution.hidden = distribution.disabled = true;
            control('rows').replaceChildren();
            splits = [];
            missingSplit = expanded = edited = splitValid = false;
        }
        list.replaceChildren();
    }

    const adjusted = () => form.elements.provider_split_enabled?.checked ||
        ['discount_amount', 'tax_percentage'].some(name => Number(decimal(form.elements[name]?.value || '0')) !== 0);

    const cents = value => {
        const match = /^(\d{1,10})(?:\.(\d{1,2}))?$/.exec(decimal(value).replace(/^\./, '0.'));
        return match ? Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0')) : NaN;
    };
    const money = value => Math.floor(value / 100) + '.' + String(value % 100).padStart(2, '0');

    function invoiceLabel(row) {
        const parts = [isolate(row.number), isolate(row.date), labels.remaining + ' ' + isolate(row.due + ' ' + result.currency)];
        if (row.source_review) parts.push(labels.sourceReview);
        return parts.join(' · ');
    }

    function prepareSplit() {
        const saved = labels.draft?.patient === current ? labels.draft.rows : null;
        const rows = control('rows');
        edited = !!saved;
        for (const row of result.rows) {
            if (row.eligible !== true || !(cents(row.due) > 0)) continue;
            const label = document.createElement('label'), input = document.createElement('input');
            const due = document.createElement('input');
            label.className = 'form-field';
            label.textContent = invoiceLabel(row);
            input.inputMode = 'decimal';
            input.dir = 'ltr';
            input.value = saved?.[row.id]?.amount ?? '';
            input.addEventListener('input', () => { edited = true; });
            due.type = 'hidden';
            due.value = row.due;
            label.append(input, due);
            rows.append(label);
            splits.push({label, input, due, id:row.id, limit:cents(row.due)});
        }
        const eligible = new Set(splits.map(row => String(row.id)));
        missingSplit = Object.keys(saved || {}).some(id => !eligible.has(id) && saved[id].amount);
    }

    function preview() {
        const total = cents(amount.value);
        let left = total, invalid = !(total > 0);
        const more = control('more');
        let hidden = false;
        splits.forEach(({label, input, due, id, limit}, index) => {
            if (!edited) {
                const suggested = Math.min(limit, left);
                input.value = suggested > 0 ? money(suggested) : '';
            }
            const value = input.value ? cents(input.value) : 0;
            left -= value;
            invalid ||= !Number.isFinite(value) || value > limit || left < 0;
            const name = 'distribution[rows][' + id + ']';
            input.name = value > 0 ? name + '[amount]' : '';
            due.name = value > 0 ? name + '[due]' : '';
            label.hidden = !expanded && index > 1 && !input.value && document.activeElement !== input;
            hidden ||= label.hidden;
        });
        more.hidden = !hidden;
        splitValid = !missingSplit && !invalid && left < total;
        control('credit').value = splitValid ? money(left) : '';
        control('summary').textContent = missingSplit ? labels.missingSplit : splitValid
            ? labels.applied + ' ' + isolate(money(total - left) + ' ' + result.currency) + ' · ' +
                labels.creditLeft + ' ' + isolate(money(left) + ' ' + result.currency)
            : total > 0 && left < 0 ? labels.splitExcess
                .replace('{payment}', isolate(money(total) + ' ' + result.currency))
                .replace('{excess}', isolate(money(-left) + ' ' + result.currency))
            : amount.value ? labels.invalidSplit : '';
    }

    function paymentOptions() {
        if (!distribution || !result?.count) return;
        const {payment_method, currency, examination_id, check_scan} = form.elements;
        const limited = !splits.length || !!(adjusted() || examination_id?.value || check_scan?.files?.length ||
            (currency?.value && currency.value !== result.currency) ||
            (payment_method?.value && !['cash','bank_transfer','card'].includes(payment_method.value)));
        control('limited').hidden = !limited;
        distribution.hidden = distribution.disabled = limited;
        fallback(limited);
        editor.hidden = editor.disabled = limited || form.elements.after_payment.value !== 'distribute';
        if (!editor.disabled) preview();
        choose.hidden = choosing || (!limited && result.pages <= 1 && splits.length === result.rows.length);
        keep.hidden = true;
        if (choosing) keep.hidden = options.hidden = false;
    }
    if (distribution) {
        control('suggest').addEventListener('click', () => {
            missingSplit = edited = false;
            preview();
            splits[0].input.focus();
        });
        control('more').addEventListener('click', () => {
            expanded = true;
            const first = splits.find(row => row.label.hidden);
            preview();
            first?.input.focus();
        });
        form.addEventListener('change', paymentOptions);
        form.addEventListener('input', paymentOptions);
    }

    function showCredit(data) {
        const credit = data.creditOffer;
        if (!credit || String(credit.patient) !== current || credit.unit !== data.currency ||
            !Array.isArray(credit.targets) || !credit.targets.length ||
            !credit.targets.every(id => data.rows.some(row => row.id === id)) ||
            (credit.available !== null && !(cents(credit.available) > 0))) return;
        offer.querySelector('bdi').textContent = credit.available === null ? labels.unavailable : credit.available + ' ' + credit.unit;
        apply.hidden = credit.canApply !== true;
        offer.querySelector('span').hidden = !apply.hidden;
        if (!apply.hidden) {
            const url = new URL(apply.dataset.creditBase + '/' + current + '/credit', location.href);
            url.searchParams.set('invoice', credit.targets[0]);
            apply.href = url.href;
        }
        offer.hidden = false;
    }

    function warnings(data) {
        return [data.rows.some(row => row.source_review) && labels.sourceReview, data.uncertain && labels.uncertain, data.incompatible && labels.incompatible].filter(Boolean);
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
            button.textContent = invoiceLabel(row);
            button.addEventListener('click', () => switchTo(row.id));
            if (!offer.hidden && !apply.hidden && result.creditOffer.targets.includes(row.id)) {
                const link = apply.cloneNode(true);
                const url = new URL(apply.href);
                url.searchParams.set('invoice', row.id);
                link.href = url.href;
                link.textContent += ' · ' + isolate(row.number);
                item.append(link);
            }
            item.append(button);
            list.append(item);
        }
        (list.querySelector('a[href]') || list.querySelector('button'))?.focus();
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
        if (distribution) url.searchParams.set('distribute', '1');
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
                showCredit(data);
                if (dismissed !== current) messages.push(labels.summary.replace('%COUNT%', data.count)
                    .replace('%TOTAL%', isolate(data.total + ' ' + data.currency)));
                if (distribution) {
                    prepareSplit();
                    paymentOptions();
                    if (labels.draft?.patient === current) messages.push(labels.changedSplit);
                } else {
                    choose.hidden = false;
                    keep.hidden = dismissed === current;
                }
            }
            messages.push(...warnings(data));
            review.hidden = !!data.count && !data.uncertain && !data.incompatible;
            retry.hidden = !!data.count || (!data.uncertain && !data.incompatible);
            status.textContent = messages.join(' ') || (data.count ? '' : labels.none);
            if (distribution && !data.count) {
                fallback(true);
                separate.checked = !data.uncertain && !data.incompatible && labels.draft?.patient !== current;
            }
            choosing = expand && !!data.count && (!distribution || distribution.disabled || data.pages > 1);
            if (choosing) showChoices();
            else if (expand) status.focus();
        } catch {
            if (!valid(pending)) return;
            clear();
            if (distribution) fallback(true);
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
        if (distribution && distribution.disabled) separate.checked = true;
        if (distribution && !distribution.disabled) {
            form.elements.after_payment.value = 'credit';
            paymentOptions();
        }
        dismissed = current;
        options.hidden = keep.hidden = true;
        choose.hidden = false;
        status.textContent = warnings(result).join(' ');
        amount.focus();
    });
    retry.addEventListener('click', () => lookup(1, !distribution));
    prev.addEventListener('click', () => lookup(result.page - 1, true));
    next.addEventListener('click', () => lookup(result.page + 1, true));
    patient.addEventListener('change', sync);
    patient.addEventListener('patientselection', sync);
    type.addEventListener('change', sync);
    form.addEventListener('input', event => { if (event.target.id === patient.id + '-search') sync(); });
    form.addEventListener('reset', () => setTimeout(() => {
        edited = false;
        sync();
        paymentOptions();
    }, 0));
    form.addEventListener('submit', event => {
        if (distribution && type.value === 'payment' && (!current || current !== selected() ||
            (distribution.disabled ? separate.disabled || !separate.checked :
                !result || !['distribute','credit'].includes(form.elements.after_payment.value)))) {
            event.preventDefault();
            (separate.disabled ? status : separate).focus();
        } else if (staging || choosing) {
            event.preventDefault();
            if (!staging) (keep.hidden ? status : keep).focus();
        } else if (editor && !distribution.disabled && !editor.disabled) {
            preview();
            if (!splitValid) {
                event.preventDefault();
                control('summary').focus();
            } else {
                for (const {input} of splits) {
                    if (input.name) input.value = money(cents(input.value));
                }
            }
        }
    }, true);
    dialog?.addEventListener('close', () => {
        current = '';
        clear();
    });
    dialog?.addEventListener('toggle', () => { if (dialog.open) sync(); });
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
