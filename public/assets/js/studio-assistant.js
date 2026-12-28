(() => {
    'use strict';
    const panel = document.querySelector('[data-assistant]');
    if (!panel) return;
    const find = selector => panel.querySelector(selector);
    const form = find('form'), input = find('input[type=text]'), csrf = find('input[type=hidden]');
    const log = find('[role=log]'), status = find('[role=status]'), actions = find('[data-actions]');
    const purchase = find('[data-document]');
    const labels = panel.dataset, file = find('input[type=file]'), preview = find('img');
    let token = '', generation = 0, busy = false, timer;
    // Offer dictation only for an already-installed local language pack.
    const voice = find('[data-voice]'), transcript = find('[data-transcript]');
    let listening = null, voiceTimeout;
    function cancelVoice() {
        const active = listening;
        listening = null;
        clearTimeout(voiceTimeout);
        voice.setAttribute('aria-pressed', 'false');
        transcript.replaceChildren();
        if (active) {
            if (active.draft === input.value) input.value = '';
            active.abort();
            status.textContent = '';
        }
    }
    function showTranscript(text) {
        transcript.replaceChildren();
        const value = document.createElement('bdi');
        value.dir = 'auto';
        value.textContent = text;
        transcript.append(labels.verify + ' ', value);
    }
    input.addEventListener('input', () => {
        if (listening) {
            listening.draft = null;
            cancelVoice();
        }
        if (proposed && input.value !== proposed.prompt) forgetBill();
        if (transcript.childNodes.length) showTranscript(input.value);
    });
    async function enableVoice() {
        const Speech = window.SpeechRecognition;
        if (!Speech || !('processLocally' in Speech.prototype) || typeof Speech.available !== 'function') return;
        const lang = document.documentElement.lang === 'ar' ? 'ar-PS' : 'en-US';
        try {
            if (await Speech.available({langs:[lang], processLocally:true}) !== 'available') return;
        } catch { return; }
        voice.hidden = false;
        function start() {
            if (busy || listening || document.hidden) return;
            if (input.value.trim()) { input.focus(); return; }
            try {
                const mic = listening = new Speech();
                mic.lang = lang;
                mic.processLocally = true;
                if (mic.processLocally !== true) throw new Error();
                mic.continuous = mic.interimResults = false;
                mic.onresult = event => {
                    if (listening !== mic || document.hidden) return;
                    const result = event.results[0];
                    const text = result?.[0]?.transcript?.trim();
                    if (!result?.isFinal || !text || text.length > input.maxLength || input.value.trim()) return;
                    mic.draft = input.value = text;
                    showTranscript(text);
                };
                mic.onend = () => {
                    if (listening !== mic) return;
                    listening = null;
                    clearTimeout(voiceTimeout);
                    voice.setAttribute('aria-pressed','false');
                    status.textContent = input.value ? '' : labels.typeinstead;
                    input.focus();
                };
                mic.onerror = () => {
                    if (listening === mic) { cancelVoice(); status.textContent = labels.typeinstead; }
                };
                voice.setAttribute('aria-pressed', 'true');
                status.textContent = labels.listening;
                voiceTimeout = setTimeout(cancelVoice, 15000);
                mic.start();
            } catch { cancelVoice(); status.textContent = labels.typeinstead; }
        }
        function stop() {
            if (!listening || voice.getAttribute('aria-pressed') !== 'true') return;
            voice.setAttribute('aria-pressed','false');
            status.textContent = labels.pending;
            try { listening.stop(); } catch { cancelVoice(); }
        }
        voice.addEventListener('pointerdown', event => {
            if (!event.isPrimary || event.button !== 0) return;
            voice.setPointerCapture(event.pointerId);
            start();
        });
        voice.addEventListener('pointerup', stop);
        voice.addEventListener('pointercancel', cancelVoice);
        voice.addEventListener('keydown', event => {
            if (![' ', 'Enter'].includes(event.key)) return;
            event.preventDefault();
            if (!event.repeat) start();
        });
        voice.addEventListener('keyup', stop);
        voice.addEventListener('blur', stop);
        window.addEventListener('blur', () => { if (listening) cancelVoice(); });
    }
    enableVoice();
    // Only labelled, single-line stock bills. Never send source text or treat it as a command.
    const source = find('[data-bill-text]'), feedback = find('[data-bill-status]');
    let proposed = null;
    function readBill(raw) {
        const labels = {
            supplier:['supplier','المورد'], reference:['reference','رقم الفاتورة'], date:['date','تاريخ الفاتورة'],
            item:['item','الصنف'], quantity:['quantity','الكمية'], price:['unit price','سعر الوحدة'],
            currency:['currency','العملة'], total:['total','الإجمالي'], paid:['paid','المدفوع'],
            tax:['tax','الضريبة'], discount:['discount','الخصم'], due:['outstanding','المتبقي']
        };
        const bill = {};
        if (raw.length > 2000) return null;
        for (const line of raw.trim().split(/\r?\n/)) {
            const match = /^([^:]+):\s*([^:]+)$/.exec(line);
            if (!match) return null;
            const key = Object.keys(labels).find(k => labels[k].includes(match[1].trim().toLowerCase()));
            if (!key || key in bill || !match[2].trim()) return null;
            bill[key] = match[2].trim();
        }
        const latin = text => text.replace(/[٠-٩۰-۹]/g,d=>String(d.charCodeAt(0) & 15)).replace(/٫/g,'.');
        for (const key of ['date','quantity','price','tax','discount','paid','total','due']) {
            if (key in bill) bill[key] = latin(bill[key]);
        }
        if (!bill.supplier || !bill.item || bill.supplier.length > 150 || bill.item.length > 150
            || !/^[a-zA-Z0-9-]{1,48}$/.test(bill.reference || '') || !/^\d{4}-\d\d-\d\d$/.test(bill.date || '')
            || !/^[1-9]\d{0,8}$/.test(bill.quantity || '') || !/^(ILS|USD|EUR|GBP|JOD)$/.test(bill.currency || '')) return null;
        const money = {};
        for (const key of ['price','tax','discount','paid','total','due']) {
            if (['tax','discount','due'].includes(key) && !(key in bill)) continue;
            if (!/^\d{1,9}(\.\d{1,2})?$/.test(bill[key] || '')) return null;
            const [whole,fraction=''] = bill[key].split('.');
            money[key] = BigInt(whole + fraction.padEnd(2,'0'));
        }
        if (!money.total || money.total !== money.price * BigInt(bill.quantity) + (money.tax || 0n) - (money.discount || 0n)
            || money.paid > money.total || ('due' in money && money.total - money.paid !== money.due)) return null;
        return bill;
    }
    function forgetBill() {
        proposed = null;
        source.value = feedback.textContent = '';
    }
    find('[data-read-bill]').addEventListener('click', () => {
        const bill = readBill(source.value);
        if (!bill || input.value.trim() || busy || listening || !purchase.hidden) {
            feedback.textContent = labels.billerror;
            return;
        }
        const prompt = document.documentElement.lang === 'ar'
            ? 'شراء مخزون ' + bill.total + ' ' + bill.currency + ' دفعت ' + bill.paid
            : 'Stock purchase ' + bill.total + ' ' + bill.currency + ' paid ' + bill.paid;
        proposed = {bill,prompt};
        input.value = prompt;
        feedback.textContent = labels.billready;
        input.focus();
    });
    source.addEventListener('input', () => {
        if (proposed && input.value === proposed.prompt) input.value = '';
        proposed = null;
        feedback.textContent = '';
    });
    function line(text, question = false) {
        const item = document.createElement('p');
        item.dir = 'auto';
        item.textContent = text;
        if (question) item.className = 'question';
        log.append(item);
        log.scrollTop = log.scrollHeight;
    }
    function action(label, handler) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'button secondary';
        button.textContent = label;
        button.addEventListener('click', handler);
        actions.append(button);
    }
    function resetPreview() {
        if (preview.src) URL.revokeObjectURL(preview.src);
        preview.removeAttribute('src');
        preview.hidden = true;
    }
    file.addEventListener('change', () => {
        resetPreview();
        const image = file.files[0];
        if (image && ['image/jpeg','image/png'].includes(image.type)) {
            preview.src = URL.createObjectURL(image);
            preview.hidden = false;
        }
    });
    function clear() {
        cancelVoice();
        forgetBill();
        purchase.reset();
        purchase.hidden = true;
        generation++;
        clearTimeout(timer);
        token = '';
        busy = false;
        log.replaceChildren();
        actions.replaceChildren();
        status.textContent = find('[data-patient]').textContent = input.value = file.value = '';
        resetPreview();
        input.disabled = find('button[type=submit]').disabled = false;
        line(labels.example);
    }
    async function send(fields, payment = false) {
        if (busy) return;
        cancelVoice();
        if (fields.message !== undefined) {
            purchase.reset();
            purchase.hidden = true;
        }
        const started = generation;
        if (fields.message !== undefined) {
            const imported = proposed && fields.message === proposed.prompt;
            purchase.elements.namedItem('quantity').readOnly = Boolean(imported);
            if (imported) {
                for (const key of ['quantity','price','tax','discount']) fields['bill[' + key + ']'] = proposed.bill[key] ?? '0';
            }
        }
        const request = new URLSearchParams({...fields, marker:labels.marker, token, [csrf.name]:csrf.value});
        busy = input.disabled = find('button[type=submit]').disabled = true;
        status.textContent = labels.pending;
        actions.replaceChildren();
        try {
            const response = await fetch(payment ? labels.payment : labels.turn, {
                method:'POST', body:request, cache:'no-store', redirect:'error',
                headers:{'X-Requested-With':'XMLHttpRequest','X-Studio-Context':labels.marker}
            });
            const result = await response.json();
            if (generation !== started) return;
            if (result.csrf_token) csrf.value = result.csrf_token;
            if (response.status === 403) { clear(); status.textContent = labels.unavailable; return; }
            if (payment) {
                const receipt = result.settlement_result?.receipts?.finance?.[0]?.id;
                if (response.status === 409 || (response.ok && result.success === false)) {
                    line(result.message || labels.unavailable);
                    await clearServer();
                    token = '';
                    find('[data-patient]').textContent = '';
                    return;
                }
                if (!response.ok || !result.success) throw new Error();
                if (result.settlement_result?.outcome?.already_paid) line(labels.settled);
                else if (receipt) line(labels.receipt + ' #' + receipt);
                else throw new Error();
                await clearServer(true);
                token = '';
                find('[data-patient]').textContent = '';
                return;
            }
            if (!result.text) throw new Error();
            purchase.hidden = !result.document;
            if (proposed && result.document && fields.message === proposed.prompt) {
                for (const key of ['supplier','reference','item','quantity','date']) {
                    purchase.elements.namedItem(key).value = proposed.bill[key];
                }
            }
            if (fields.message) forgetBill();
            if (purchase.hidden) purchase.reset();
            if (fields.message) line(fields.message, true);
            input.value = '';
            line(result.text);
            token = result.token || '';
            find('[data-patient]').textContent = result.patient || '';
            result.choices?.forEach((label, choice) => action(label, () => send({choice})));
            if (result.confirm) action(labels.confirm, () => send({}, true));
            if (result.path && new URL(result.path).origin === location.origin) {
                const link = document.createElement('a');
                link.className = 'button secondary';
                link.href = result.path;
                link.textContent = labels.open;
                actions.append(link);
            }
            if (result.dismiss) action(labels.checked, () => {
                clear();
                send({message:'', acknowledged:result.dismiss});
            });
        } catch {
            if (generation !== started) return;
            line(labels.unavailable);
            if (payment) action(labels.retry, () => send({}, true));
        } finally {
            if (generation === started) {
                busy = input.disabled = find('button[type=submit]').disabled = false;
                status.textContent = '';
                (purchase.hidden ? input : purchase.querySelector('input')).focus();
                clearTimeout(timer);
                timer = setTimeout(clear, 600000);
            }
        }
    }
    async function clearServer(acknowledged = false) {
        const request = new URLSearchParams({message:'', marker:labels.marker, token, [csrf.name]:csrf.value});
        if (acknowledged) request.set('acknowledged', token);
        try {
            const response = await fetch(labels.turn, {method:'POST', body:request, redirect:'error',
                headers:{'X-Requested-With':'XMLHttpRequest','X-Studio-Context':labels.marker}});
            const result = await response.json();
            if (result.csrf_token) csrf.value = result.csrf_token;
        } catch { status.textContent = labels.unavailable; }
    }
    purchase.addEventListener('submit', event => {
        event.preventDefault();
        const fields = {};
        for (const [name,value] of new FormData(purchase)) fields['document[' + name + ']'] = value;
        send(fields);
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!listening && input.value.trim()) send({message:input.value.trim()});
    });
    find('[data-clear]').addEventListener('click', () => {
        clear();
        send({message:''});
    });
    window.addEventListener('pagehide', clear);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clear();
        else send({message:''});
    });
    clear();
    send({message:''});
})();
