// Patient access is enforced by the kiosk controller. Keep each response tied to the presented form.
(() => {
'use strict';
const kioskI18n = JSON.parse(document.getElementById('kiosk-labels').textContent);
const phone = document.getElementById('kioskPhoneInput');
if (phone) {
    document.querySelector('.kiosk-keypad').hidden = false;
    document.querySelectorAll('[data-key]').forEach(key => key.addEventListener('click', () => {
        const value = key.dataset.key;
        if (value === 'back') phone.value = phone.value.slice(0, -1);
        else if (value === 'clear') phone.value = '';
        else if (phone.value.length < phone.maxLength) phone.value += value;
        phone.dispatchEvent(new Event('input', {bubbles:true}));
    }));
}

const kioskSessionRoot = document.getElementById('kioskSessionRoot');
let endPatientSession;
if (kioskSessionRoot?.dataset.pinVerified === '1') {
    const resetUrl = kioskSessionRoot.dataset.resetUrl || '';
    const timeoutMs = Number(kioskSessionRoot.dataset.timeoutMs);
    const remaining = kioskSessionRoot.dataset.remainingMs;
    // Subtract navigation time and renewal latency so local activity cannot extend a grant.
    const started = Date.now();
    const fallback = document.getElementById('kioskPrivacyFallback');
    const duration = remaining ? Math.min(Number(remaining), timeoutMs) - performance.now() : timeoutMs;
    let deadline = started + duration;
    let timer;
    let pending = false;
    let lastRefresh = started;
    const conceal = () => {
        kioskSessionRoot.hidden = true;
        if (fallback) fallback.hidden = false;
        document.querySelector('dialog[open]')?.close();
    };
    const reset = endPatientSession = () => {
        clearTimeout(timer);
        conceal();
        window.location.replace(resetUrl);
    };
    const arm = () => {
        clearTimeout(timer);
        const delay = deadline - Date.now();
        if (!(delay > 0)) {
            reset();
            return false;
        }
        timer = setTimeout(reset, delay);
        return true;
    };
    window.addEventListener('pagehide', conceal);
    window.addEventListener('pageshow', event => { if (event.persisted) reset(); });
    document.addEventListener('visibilitychange', arm);
    const refresh = async () => {
        const now = Date.now();
        if (now >= deadline) return reset();
        const key = kioskSessionRoot.dataset.activityKey;
        if (!key || pending || now - lastRefresh < timeoutMs / 3) return;
        pending = true;
        lastRefresh = now;
        const body = new FormData();
        body.set('activity_key', key);
        body.set(document.querySelector('meta[name="csrf-name"]').content,
            document.querySelector('meta[name="csrf-token"]').content);
        try {
            const response = await fetch(kioskSessionRoot.dataset.activityUrl, {
                method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await response.json();
            if (key !== kioskSessionRoot.dataset.activityKey) return;
            const duration = (data.deadline - data.server_time) * 1000;
            if (!response.ok || !data.success || !(duration > 0) || Date.now() >= deadline) return reset();
            deadline = now + Math.min(duration, timeoutMs);
            arm();
        } catch {
            if (key === kioskSessionRoot.dataset.activityKey) reset();
        } finally {
            pending = false;
        }
    };
    ['pointerdown', 'keydown', 'scroll', 'touchstart', 'input'].forEach(name => {
        window.addEventListener(name, refresh, { passive: true, capture: name === 'scroll' });
    });
    // Reveal private data only when expiry and history handling are active.
    if (!Number.isFinite(Number(remaining)) || !Number.isFinite(deadline) || deadline <= Date.now()) {
        reset();
        return;
    }
    if (!arm()) return;
    if (fallback) fallback.hidden = true;
    kioskSessionRoot.hidden = false;
}


document.querySelector('.kiosk-note')?.focus();
// A second native submission can consume another lookup or overwrite the
// confirmation message. Keep the name/value of the original submitter intact.
let navigating = false;
kioskSessionRoot?.addEventListener('submit', event => {
    const form = event.target;
    if (event.defaultPrevented || form.method !== 'post') return;
    if (navigating) {
        event.preventDefault();
        return;
    }
    navigating = true;
    form.setAttribute('aria-busy', 'true');
    if (event.submitter) event.submitter.setAttribute('aria-disabled', 'true');
    queueMicrotask(() => {
        if (!event.defaultPrevented) return;
        navigating = false;
        form.removeAttribute('aria-busy');
        event.submitter?.removeAttribute('aria-disabled');
    });
});
const detailsForm = document.getElementById('kioskDetailsForm');
const kioskModal = document.getElementById('kioskContractModal');
const kioskForm = document.getElementById('kioskContractForm');
const kioskSignatureCanvas = document.getElementById('kioskSignatureCanvas');
const kioskSignatureData = document.getElementById('kioskSignatureData');
const kioskClearSignature = document.getElementById('kioskClearSignature');
const signMessage = document.getElementById('signMessage');
const signatureContext = kioskSignatureCanvas?.getContext('2d');
let drawing = false;
const signatureChanged = () => {
    kioskSignatureData.value = '';
    if (signMessage.textContent === kioskI18n.required || signMessage.textContent === kioskI18n.unreadable) {
        signMessage.textContent = '';
    }
};
const clearSignature = () => {
    drawing = false;
    signatureContext?.clearRect(0, 0, kioskSignatureCanvas.width, kioskSignatureCanvas.height);
    signatureChanged();
};

const openContractModal = () => {
    if (!kioskForm || !kioskModal.isConnected || kioskModal.open) return;
    if (!kioskForm.dataset.locked) {
        clearSignature();
        kioskForm.reset();
        signMessage.textContent = '';
    }
    kioskModal.showModal();
    document.getElementById('kioskContractTitle').focus();
    kioskModal.scrollTop = 0;
};
const review = document.getElementById('kiosk-open-review');
if (review && kioskModal && !kioskSessionRoot?.hidden) {
    review.addEventListener('click', openContractModal);
    kioskModal.addEventListener('close', () => {
        if (kioskModal.open) return;
        // Discard private input immediately, including after an uncertain response.
        // The lock and reconciliation notice must survive closing the dialog.
        clearSignature();
        kioskForm.reset();
        if (review.isConnected && kioskForm.dataset.locked !== 'review') review.focus();
    });
    kioskModal.addEventListener('cancel', event => {
        if (kioskForm.getAttribute('aria-busy') === 'true') event.preventDefault();
    });
    openContractModal();
}

function syncToken(data) {
    if (!data?.csrf_name || !data.csrf_token) return;
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) meta.content = data.csrf_token;
    for (const input of document.querySelectorAll('input[type=hidden]')) {
        if (input.name === data.csrf_name) input.value = data.csrf_token;
    }
}

async function saveOnce(form, feedback) {
    if (form.dataset.locked) return;
    const signing = form === kioskForm;
    const body = new FormData(form);
    const controls = [...form.querySelectorAll('button,input:not([type=hidden])')];
    if (signing) {
        controls.push(kioskModal.querySelector('header button'));
        kioskSignatureCanvas.inert = true;
    }
    form.dataset.locked = 'pending';
    form.setAttribute('aria-busy', 'true');
    controls.forEach(control => { control.disabled = true; });
    feedback.textContent = kioskI18n.pending;
    try {
        const response = await fetch(form.action, {
            method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body, signal: AbortSignal.timeout(18000), credentials:'same-origin'
        });
        if (response.redirected || [401,403,404].includes(response.status)) return endPatientSession();
        const data = await response.json();
        if (data?.success === false && data.recovery === 'reset') return endPatientSession();
        syncToken(data);
        if (data?.success === false && response.status < 500 && !response.redirected) {
            feedback.textContent = data.message || (signing ? kioskI18n.signUncertain : kioskI18n.saveUncertain);
            if (data.recovery === 'correct') {
                delete form.dataset.locked;
            } else if (signing && data.recovery === 'review') {
                // Review must resolve the active draft again. Never carry ink to another revision.
                form.dataset.locked = 'review';
                clearSignature();
                form.reset();
                kioskModal.close();
                kioskModal.remove();
                review.removeEventListener('click', openContractModal);
                review.removeAttribute('aria-haspopup');
                review.type = 'submit';
                review.textContent = kioskI18n.openLatest;
                const notice = document.getElementById('kioskPlanChanged');
                notice.textContent = feedback.textContent;
                notice.hidden = false;
                notice.focus();
                return;
            } else {
                // The server may have recorded consent even if publication failed.
                form.dataset.locked = 'reception';
            }
        } else if (response.ok && !response.redirected && data?.success === true
            && (!signing || String(data.contract_id) === body.get('contract_id'))) {
            if (signing) {
                form.dataset.locked = 'saved';
                kioskModal.close();
                const result = document.getElementById('kioskContractList');
                result.textContent = data.message || kioskI18n.signed;
                result.focus();
                clearSignature();
                form.reset();
                kioskModal.remove();
                return;
            }
            const digits = String(body.get('phone') || '')
                .replace(/[٠-٩۰-۹]/g, digit => String(digit.charCodeAt(0) & 15)).replace(/\D/g,'');
            if (digits) document.getElementById('kiosk-masked-phone').textContent =
                digits.length < 3 ? '*'.repeat(digits.length) : '*'.repeat(digits.length - 2) + digits.slice(-2);
            delete form.dataset.locked;
            feedback.textContent = data.message || kioskI18n.updated;
            form.reset();
        } else throw new Error('No confirmation');
    } catch {
        form.dataset.locked = 'unknown';
        feedback.textContent = signing ? kioskI18n.signUncertain : kioskI18n.saveUncertain;
    } finally {
        form.removeAttribute('aria-busy');
        if (!form.dataset.locked) controls.forEach(control => { control.disabled = false; });
        if (signing && kioskModal.isConnected) {
            kioskSignatureData.value = '';
            kioskModal.querySelector('header button').disabled = false;
            kioskSignatureCanvas.inert = Boolean(form.dataset.locked);
        }
    }
    feedback.focus();
}

detailsForm?.addEventListener('submit', event => {
    event.preventDefault();
    saveOnce(detailsForm, document.getElementById('detailsMessage'));
});

if (signatureContext) {
    const ctx = signatureContext;
    kioskSignatureCanvas.style.touchAction = 'none';
    const getPos = (e) => {
        const rect = kioskSignatureCanvas.getBoundingClientRect();
        const point = e.touches ? e.touches[0] : e;
        const scaleX = kioskSignatureCanvas.width / rect.width;
        const scaleY = kioskSignatureCanvas.height / rect.height;
        return {
            x: (point.clientX - rect.left) * scaleX,
            y: (point.clientY - rect.top) * scaleY,
        };
    };
    const start = (e) => {
        if (e.cancelable) e.preventDefault();
        if (kioskForm.dataset.locked) return;
        drawing = true;
        const pos = getPos(e);
        ctx.beginPath();
        ctx.moveTo(pos.x, pos.y);
    };
    const draw = (e) => {
        if (e.cancelable) e.preventDefault();
        if (!drawing || kioskForm.dataset.locked) return;
        const pos = getPos(e);
        ctx.lineWidth = 2;
        ctx.lineCap = 'round';
        ctx.strokeStyle = '#111827';
        ctx.lineTo(pos.x, pos.y);
        ctx.stroke();
        signatureChanged();
    };
    const end = (e) => {
        if (e && e.cancelable) e.preventDefault();
        drawing = false;
    };

    kioskSignatureCanvas.addEventListener('mousedown', start);
    kioskSignatureCanvas.addEventListener('mousemove', draw);
    kioskSignatureCanvas.addEventListener('mouseup', end);
    kioskSignatureCanvas.addEventListener('mouseleave', end);
    kioskSignatureCanvas.addEventListener('touchstart', start, { passive: false });
    kioskSignatureCanvas.addEventListener('touchmove', draw, { passive: false });
    kioskSignatureCanvas.addEventListener('touchend', end, { passive: false });
    kioskSignatureCanvas.addEventListener('touchcancel', end, { passive: false });

    kioskClearSignature?.addEventListener('click', clearSignature);
}

if (kioskForm) {
    kioskForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (kioskForm.dataset.locked) return;
        const message = signMessage;
        kioskSignatureData.value = '';
        try {
            const pixels = signatureContext.getImageData(0, 0, kioskSignatureCanvas.width, kioskSignatureCanvas.height).data;
            const hasInk = pixels.some((alpha, i) => i % 4 === 3 && alpha > 0
                && Math.min(pixels[i - 3], pixels[i - 2], pixels[i - 1]) < 255);
            const png = hasInk ? kioskSignatureCanvas.toDataURL('image/png') : '';
            if (!png.startsWith('data:image/png;base64,')) {
                message.textContent = hasInk ? kioskI18n.unreadable : kioskI18n.required;
                kioskSignatureCanvas.focus();
                message.scrollIntoView({block: 'nearest'});
                return;
            }
            kioskSignatureData.value = png;
        } catch {
            message.textContent = kioskI18n.unreadable;
            message.scrollIntoView({block: 'nearest'});
            return;
        }
        await saveOnce(kioskForm, message);
    });
}
})();
