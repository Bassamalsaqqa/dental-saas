/* Settings presentation: native navigation/forms, no automatic channel tests or configuration writes. */
(()=>{'use strict';const node=document.getElementById('settings-ui-config');if(!node)return;const c=JSON.parse(node.textContent),L=c.labels,dialog=document.getElementById('settings-confirm'),proceed=document.getElementById('settings-confirm-proceed');
const validation = document.querySelector('[data-settings-errors]');
if (validation) {
    for (const link of validation.querySelectorAll('a[href^="#"]')) {
        const field = document.getElementById(link.hash.slice(1));
        if (field) {
            field.setAttribute('aria-invalid', 'true');
            link.addEventListener('click', () => field.focus());
        } else {
            link.replaceWith(document.createTextNode(link.textContent));
        }
    }
    validation.focus();
}
const logo = document.querySelector('[data-current-logo]');
if (logo) {
    const showLogo = () => {
        if (!logo.naturalWidth) return;
        logo.hidden = false;
        document.querySelector('[data-logo-state]').textContent = logo.alt;
    };
    logo.addEventListener('load', showLogo);
    if (logo.complete) showLogo();
}
function feedback(node,text,error=false){if(!node)return;node.textContent=text;node.classList.toggle('settings-danger',error);}
function csrf(){return{header:document.querySelector('meta[name=csrf-header]').content,token:document.querySelector('meta[name=csrf-token]').content,name:document.querySelector('meta[name=csrf-name]').content};}
function refresh(data){if(typeof data.csrf_token!=='string')return;const security=csrf();document.querySelector('meta[name=csrf-token]').content=data.csrf_token;document.querySelectorAll('input[type=hidden]').forEach(input=>{if(input.name===security.name)input.value=data.csrf_token;});}
async function post(url, body) {
    const security = csrf();
    body.set(security.name, security.token);
    const response = await fetch(url, {
        method:'POST', credentials:'same-origin', signal:AbortSignal.timeout(18000),
        headers:{...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', [security.header]:security.token},
        body
    });
    const data = response.redirected ? null : await response.json().catch(() => null);
    if (!data) throw Object.assign(new Error(L.failed), {status:response.redirected ? 401 : response.status});
    refresh(data);
    if (!response.ok || !data.success) {
        const error = new Error(data.message || data.error?.message || L.failed);
        error.status = response.status;
        throw error;
    }
    return data;
}
// Unsaved changes remain in memory only, never persisted to local/session storage.
const forms = [...document.querySelectorAll('[data-settings-form]')];
const snapshot = form => JSON.stringify([...form.elements]
    .filter(field => field.name && !['hidden', 'submit', 'button'].includes(field.type))
    .map(field => [field.name, ['checkbox','radio'].includes(field.type) ? field.checked : field.value]));
const initial = new Map(forms.map(form => [form, snapshot(form)]));
let leaving = false, target, opener;
const dirty = except => forms.some(form => form !== except
    && (form.hasAttribute('data-recovered') || snapshot(form) !== initial.get(form)));
const recoveredForm = forms.find(form => form.hasAttribute('data-recovered'));
const languageLink = document.querySelector('a[data-retry-language]');
if (recoveredForm && languageLink) {
    languageLink.addEventListener('click', event => {
        // The rotated language link can restore the original draft only.
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        if (!recoveredForm.hasAttribute('data-recovered') || snapshot(recoveredForm) !== initial.get(recoveredForm) || dirty(recoveredForm)) return;
        queueMicrotask(() => { if (!event.defaultPrevented) leaving = true; });
    });
}
let submitted = null;
const discard = document.getElementById('settings-discard');
const discardGo = discard.querySelector('#settings-discard-go');
const discardLabel = discardGo.textContent;
function confirmDiscard() {
    discard.querySelector('[data-other-edits]').hidden = !submitted;
    discardGo.textContent = submitted ? discardGo.dataset.saveOnly : discardLabel;
    discard.showModal();
}
document.querySelectorAll('.settings-navigation a, [data-wa-reload]').forEach(link => link.addEventListener('click', event => {
    if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || !dirty()) return;
    event.preventDefault();
    submitted = null;
    target = link.href;
    opener = link;
    confirmDiscard();
}));
discard.addEventListener('close', () => opener?.focus());
discardGo.addEventListener('click', () => {
    if (submitted) {
        const {form, button} = submitted;
        discard.close();
        leaving = true;
        try {
            form.requestSubmit(button || undefined);
        } finally {
            // The submit listener restores this only after a valid, unprevented submission.
            leaving = false;
            submitted = null;
        }
    } else {
        leaving = true;
        location.assign(target);
    }
});
window.addEventListener('beforeunload', event => {
    if (dirty() && !leaving) {
        event.preventDefault();
        event.returnValue = '';
    }
});
const planButton = document.querySelector('[data-plan-request] button[type=submit]');
window.addEventListener('pageshow', () => {
    leaving = false;
    if (planButton) planButton.disabled = false;
});

const kioskForm = document.querySelector('form[data-kiosk-pin]');
if (kioskForm && window.StudioDigits) {
    const {kiosk_pin: pin, kiosk_pin_confirm: confirm, kiosk_enabled: enabled} = kioskForm.elements;
    const error = document.getElementById('kiosk-pin-error');
    function resetPinError() {
        error.hidden = true;
        pin.removeAttribute('aria-invalid');
        confirm.removeAttribute('aria-invalid');
    }
    kioskForm.addEventListener('input', resetPinError);
    kioskForm.addEventListener('submit', event => {
        resetPinError();
        const required = enabled.checked && kioskForm.dataset.kioskPin === 'needed' && !pin.value;
        const mismatch = window.StudioDigits(pin.value) !== window.StudioDigits(confirm.value);
        if (!required && !mismatch) return;
        event.preventDefault();
        const field = !pin.value ? pin : confirm;
        field.setAttribute('aria-invalid', 'true');
        error.textContent = required ? kioskForm.dataset.required : kioskForm.dataset.mismatch;
        error.hidden = false;
        field.focus();
    });
}

for (const form of forms) {
    if (form.hasAttribute('data-settings-config')) {
        const message = form.querySelector('[data-settings-feedback]');
        form.addEventListener('input', () => {
            if (message && !form.hasAttribute('aria-busy') && !message.classList.contains('settings-danger')) feedback(message, '');
        });
    }
    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        if (form.hasAttribute('data-wa-stale')) {
            event.preventDefault();
            document.querySelector('[data-wa-reload]').focus();
            return;
        }
        if (!form.hasAttribute('data-settings-config')) {
            if (!leaving && dirty(form)) {
                event.preventDefault();
                opener = event.submitter || document.activeElement;
                submitted = {form, button:event.submitter};
                confirmDiscard();
                return;
            }
            if (planButton && form === planButton.form && planButton.disabled) {
                event.preventDefault();
                return;
            }
            queueMicrotask(() => {
                if (event.defaultPrevented) return;
                leaving = true;
                if (planButton && form === planButton.form) planButton.disabled = true;
            });
            return;
        }
        event.preventDefault();
        saveConnection(form);
    });
}

async function saveConnection(form) {
    const button = form.querySelector('[type=submit]');
    const fields = form.querySelector('fieldset');
    if (!button || fields.disabled || button.disabled) return;
    const body = new URLSearchParams(new FormData(form));
    const message = form.querySelector('[data-settings-feedback]');
    let stale = false;
    fields.disabled = button.disabled = true;
    form.setAttribute('aria-busy', 'true');
    feedback(message, L.saving);
    try {
        const result = await post(form.getAttribute('action'), body);
        form.elements.channel_revision.value = result.revision;
        form.querySelectorAll('[type=password]').forEach(field => { field.value = ''; });
        const protectedNote = form.querySelector('#saved-address');
        if (protectedNote) protectedNote.hidden = !result.protectedAddress;
        if (result.protectedAddress) form.querySelector('#smtp_host, #sms_base_url').value = '';
        const confirmation = form.querySelector('[data-confirm-change]');
        if (confirmation) {
            confirmation.querySelector('input').checked = false;
            if (!result.validated) confirmation.remove();
        }
        if (form === recoveredForm && languageLink) {
            // An AJAX save stays on this page. Its language action must open the saved settings.
            const next = new URL(languageLink.href);
            next.searchParams.set('return_to', location.href);
            languageLink.href = next.href;
            languageLink.removeAttribute('data-retry-language');
        }
        if (form === recoveredForm && validation?.dataset.connectionError === form.dataset.settingsConfig) {
            validation.remove();
        }
        form.removeAttribute('data-recovered');
        form.querySelector('[data-channel-retry]')?.remove();
        form.querySelector('#smtp_host, #sms_base_url')?.removeAttribute('required');
        initial.set(form, snapshot(form));
        feedback(message, result.message || L.saved);
    } catch (error) {
        stale = [401, 403, 409].includes(error.status);
        feedback(message, error.status ? error.message : L.saveFailed, true);
    } finally {
        fields.disabled = false;
        button.disabled = stale;
        form.removeAttribute('aria-busy');
        message.focus();
    }
}
const check = document.querySelector('[data-settings-test]');
if (check) {
    const message = document.querySelector('[data-test-feedback]');
    const review = document.querySelector('[data-wa-review]');
    const reload = review.querySelector('[data-wa-reload]');
    const failure = document.getElementById('settings-confirm-error');
    const pending = window.StudioCommand?.pending(dialog, document.getElementById('settings-check-progress'));
    dialog.addEventListener('close', () => (review.hidden ? check : reload).focus());
    check.addEventListener('click', () => {
        document.getElementById('settings-confirm-message').textContent = L.sendingConfirm;
        failure.hidden = true;
        dialog.showModal();
    });
    proceed.addEventListener('click', async () => {
        proceed.disabled = true;
        pending?.(true);
        failure.hidden = true;
        feedback(message, '');
        try {
            const result = await post(c.testUrl, new URLSearchParams({
                rendered_clinic_id: check.dataset.clinicId, setup_revision: check.dataset.setupRevision
            }));
            feedback(message, result.message);
        } catch (error) {
            if (error.status !== 409) {
                failure.textContent = error.status ? error.message : L.failed;
                failure.hidden = false;
                return;
            }
            // Keep the draft and its original revision for comparison. Never rebase it on a check.
            document.querySelectorAll('[data-wa-current]').forEach(node => { node.hidden = true; });
            const form = document.querySelector('[data-wa-form]');
            if (form) {
                form.setAttribute('data-wa-stale', '');
                form.querySelectorAll('button, input[type=checkbox]').forEach(field => { field.disabled = true; });
            }
            document.getElementById('wa-review-message').textContent = error.message;
            review.hidden = false;
        } finally {
            pending?.(false);
            proceed.disabled = false;
            if (!failure.hidden) proceed.focus();
        }
        dialog.close();
    });
}
const requestCopy = document.querySelector('[data-wa-copy]');
if (requestCopy) {
    requestCopy.hidden = false;
    requestCopy.addEventListener('click', async () => {
        const request = document.getElementById('wa-request');
        const message = document.querySelector('[data-wa-copy-feedback]');
        try {
            await navigator.clipboard.writeText(request.value);
            feedback(message, requestCopy.dataset.copied);
        } catch {
            request.focus();
            request.select();
            feedback(message, requestCopy.dataset.failed, true);
        }
    });
}
const disableSave = document.querySelector('[data-wa-disable-save]');
if (disableSave) {
    const sync = () => { disableSave.disabled = disableSave.form.hasAttribute('data-wa-stale') || !disableSave.form.querySelector('input[type=checkbox]:checked'); };
    disableSave.form.addEventListener('change', sync);
    window.addEventListener('pageshow', sync);
    sync();
}
const pause = document.querySelector('[data-wa-pause]');
if (pause) {
    // This only stages edits to available preferences. The normal save checks still apply.
    const switches = pause.form.querySelectorAll('input[role=switch]:enabled');
    const message = pause.form.querySelector('[data-wa-pause-feedback]');
    pause.hidden = false;
    pause.addEventListener('click', () => {
        switches.forEach(input => { input.checked = false; });
        feedback(message, message.dataset.message);
    });
    pause.form.addEventListener('change', () => feedback(message, ''));
}
const copy=document.querySelector('[data-copy-kiosk]');copy?.addEventListener('click',async()=>{const input=document.getElementById('kioskLinkInput'),message=document.querySelector('[data-kiosk-feedback]');try{if(navigator.clipboard?.writeText)await navigator.clipboard.writeText(input.value);else{input.select();if(!document.execCommand('copy'))throw Error();}feedback(message,L.copy);}catch{feedback(message,L.copyFailed,true);}});
const qr=document.getElementById('kioskQrCode'),download=document.querySelector('[data-download-kiosk]'),status=document.getElementById('kioskQrStatus');if(qr?.dataset.ready==='1'){try{if(typeof QRCode!=='function')throw Error();const styles=getComputedStyle(document.documentElement);new QRCode(qr,{text:document.getElementById('kioskLinkInput').value,width:220,height:220,colorDark:styles.getPropertyValue('--color-ink').trim(),colorLight:styles.getPropertyValue('--color-surface').trim(),correctLevel:QRCode.CorrectLevel.H});download.disabled=false;status.textContent=status.dataset.ready;}catch{status.textContent=status.dataset.failed;download.disabled=true;}}download?.addEventListener('click',()=>{const canvas=qr.querySelector('canvas'),image=qr.querySelector('img'),url=canvas?.toDataURL('image/png')||image?.src;if(!url)return;const link=document.createElement('a');link.href=url;link.download='kiosk-qr.png';link.click();});
})();
