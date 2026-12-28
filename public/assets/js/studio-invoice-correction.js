(() => {
    'use strict';
    const panel = document.getElementById('invoice-correction');
    if (!panel || !window.StudioFinanceTask) return;
    const find = selector => panel.querySelector(selector);
    const form = find('form');
    const inputs = find('[data-inputs]');
    const preview = find('[data-preview]');
    const review = find('[data-review]');
    const confirm = find('[data-confirm]');
    const confirmEdit = confirm.textContent;
    const back = find('[data-back]');
    const status = find('[role="status"].rl-live-feedback');
    const history = find('[data-correction-history]');
    const historyBase = history.href;
    const actions = document.querySelectorAll('[data-correct-payment]');
    const isolate = value => '\u2068' + value + '\u2069';
    const method = key => Array.from(form.elements.new_method.options).find(option => option.value === key).text;
    const receipt = (amount, unit, date, key) => [
        amount + ' ' + unit, window.formatClinicDateFromIso?.(date) || date, method(key)
    ].map(isolate).join(' · ');
    let trigger, url, reviewed, busy = false, uncertain = false;

    function edit() {
        reviewed = null;
        inputs.hidden = inputs.disabled = review.hidden = false;
        preview.hidden = confirm.hidden = status.hidden = history.hidden = true;
        clearAmountError();
        find('h3').focus();
        panel.scrollIntoView({block:'nearest'});
    }
    actions.forEach(button => button.addEventListener('click', () => {
        if (busy || uncertain || trigger) return;
        trigger = button;
        actions.forEach(item => item.disabled = true);
        form.reset();
        const {correctPayment, kind, amount, date, method:key} = button.dataset;
        const recovery = new URL(historyBase);
        recovery.searchParams.set('correct_receipt', correctPayment);
        recovery.hash = 'receipt-' + correctPayment;
        history.href = recovery.href;
        url = panel.dataset.base + '/' + correctPayment + '/correct';
        find('h3').textContent = button.textContent.trim() + ' · ' + paymentReference(correctPayment);
        find('[data-original]').textContent = receipt(amount, financeBaseCurrency, date, key);
        for (const type of ['replace','transfer']) {
            const group = find('[data-' + type + ']');
            group.disabled = group.hidden = type !== kind;
        }
        confirm.textContent = kind === 'transfer' ? confirm.dataset.transferLabel : confirmEdit;
        form.elements.new_amount.value = amount;
        form.elements.new_date.value = date;
        form.elements.new_method.value = key;
        form.elements.notes.value = document.getElementById('linked-reasons').options[kind === 'transfer' ? 1 : 0].value;
        panel.hidden = false;
        edit();
    }));
    back.addEventListener('click', () => {
        if (busy || uncertain) return;
        if (reviewed) return edit();
        panel.hidden = true;
        actions.forEach(item => item.disabled = false);
        trigger.focus();
        trigger = null;
    });

    function present(p) {
        const money = value => isolate(value + ' ' + p.unit);
        const line = (field, text) => {
            const target = find('[data-value="' + field + '"]');
            target.parentElement.hidden = !text;
            target.textContent = text || '';
        };
        const person = identity => identity.map(isolate).join(' · ');
        line('before', [paymentReference(trigger.dataset.correctPayment), person(p.source), isolate(p.invoice), receipt(p.amount, p.unit, p.date, p.method)].join(' · '));
        line('after', [person(p.new.identity), receipt(p.new.amount, p.unit, p.new.date, p.new.method)].join(' · '));
        for (const key of ['due_before','due_after','credit_before','credit_after']) line(key, money(p[key]));
        line('advance', p.new.kind === 'transfer' ? money(p.new.amount) : '');
        line('reason', p.reason);
        const shares = find('[data-shares]');
        shares.replaceChildren();
        find('[data-earnings]').hidden = !p.earnings?.length;
        find('[data-private-earnings]').hidden = Array.isArray(p.earnings);
        for (const change of p.earnings || []) {
            const item = document.createElement('p');
            const figure = value => isolate(value + ' ' + change.currency);
            item.textContent = [change.name && isolate(change.name), shares.dataset.before + ' ' + figure(change.earned),
                shares.dataset.after + ' ' + figure(change.revised_share), shares.dataset.paid + ' ' + figure(change.paid),
                change.warning].filter(Boolean).join(' · ');
            shares.append(item);
        }
        inputs.hidden = review.hidden = status.hidden = true;
        confirm.hidden = preview.hidden = false;
        preview.focus();
    }

    async function submit(save) {
        if (busy || !trigger || save !== !!reviewed) return;
        const data = reviewed || new FormData(form);
        if (!save) {
            if (data.has('new_amount') && window.StudioDigits) {
                data.set('new_amount', window.StudioDigits(data.get('new_amount')).replace(/٫/g, '.').trim());
            }
            const detail = data.get('detail')?.trim();
            if (detail && data.get('notes')?.trim()) data.set('notes', data.get('notes').trim() + ' — ' + detail);
            data.delete('detail');
        }
        data.set('operation', trigger.dataset.kind);
        data.set('stage', save ? 'confirm' : 'review');
        busy = inputs.disabled = review.disabled = confirm.disabled = back.disabled = true;
        status.hidden = false;
        status.dataset.error = 'false';
        status.textContent = panel.dataset.pending;
        try {
            const {response, result} = await window.StudioFinanceTask.post(url, data, window.getCsrfToken?.() || '');
            if (result?.csrf_token) window.refreshCsrfToken?.(result.csrf_token);
            if (response.status >= 500) throw Error();
            if (!response.ok || !result?.success) {
                if (!uncertain) edit();
                status.hidden = false;
                status.dataset.error = 'true';
                status.textContent = result?.message || (result ? panel.dataset.failed : panel.dataset.denied);
                if (!uncertain && trigger.dataset.kind === 'replace'
                    && ['RECEIPT_INVALID_AMOUNT', 'RECEIPT_DUE_EXCEEDED'].includes(result?.error)) {
                    form.elements.new_amount.setAttribute('aria-invalid', 'true');
                    form.elements.new_amount.setAttribute('aria-describedby', status.id);
                    form.elements.new_amount.focus();
                }
                return;
            }
            if (save) {
                const target = new URL(location.href);
                target.searchParams.set('correct_receipt', trigger.dataset.correctPayment);
                target.hash = 'settlement-result';
                if (target.search === location.search) location.reload();
                else location.replace(target);
                return;
            }
            present(result.preview);
            for (const [key,value] of Object.entries(result.wire)) data.set(key, value);
            reviewed = data;
        } catch {
            uncertain = save;
            status.hidden = false;
            status.dataset.error = 'true';
            status.textContent = save ? panel.dataset.uncertain : panel.dataset.failed;
            if (save) confirm.textContent = panel.dataset.retry;
            history.hidden = !save;
        } finally {
            busy = review.disabled = confirm.disabled = false;
            inputs.disabled = !!reviewed;
            back.disabled = uncertain;
        }
    }
    function clearAmountError() {
        form.elements.new_amount.removeAttribute('aria-invalid');
        form.elements.new_amount.removeAttribute('aria-describedby');
    }
    form.elements.new_amount.addEventListener('input', clearAmountError);
    form.addEventListener('submit', event => { event.preventDefault(); submit(false); });
    confirm.addEventListener('click', () => submit(true));
})();
