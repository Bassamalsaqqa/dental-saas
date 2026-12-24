/* Existing stock endpoints, explicit dialogs; no inventory accounting in the browser. */
(() => {
const config=JSON.parse(document.getElementById('stock-config').textContent);let pendingMapping=null;
document.querySelectorAll('[data-stock-cancel]').forEach(b=>b.addEventListener('click',()=>b.closest('dialog').close()));
const reorder = document.querySelector('#stock-reorder form');
const refresh = reorder?.querySelector('[data-reorder-refresh]');
refresh?.addEventListener('click', () => {
    history.replaceState(history.state, '', '#reorder');
    location.reload();
});
const correction = document.querySelector('[data-correction]');
const replaceReasons = (correction?.dataset.replaceReasons || '').split(',').filter(Boolean);
if (correction) {
    const quantity = correction.elements.adjustment;
    const preview = () => {
        const delta = Number(correction.dataset.correction) * quantity.valueAsNumber;
        for (const [selector, before] of [['[data-after]', correction.dataset.before], ['[data-lot-after]', correction.dataset.balance]]) {
            const output = correction.querySelector(selector);
            if (output) output.value = quantity.validity.valid && Number.isSafeInteger(delta) ? String(Number(before) + delta) : '—';
        }
        const selectedReason = correction.elements.correction_reason?.value || '';
        const replaceNotice = correction.querySelector('[data-replace]');
        if (replaceNotice) {
            replaceNotice.hidden = !replaceReasons.includes(selectedReason);
        }
        correction.querySelectorAll('[data-replace-guide]').forEach(node => {
            node.hidden = node.dataset.replaceGuide !== selectedReason;
        });
    };
    correction.addEventListener('input', preview);
    preview();
}
if (['#stock-correction', '#stock-corrected', '#reorder', '#receive', '#stock-received', '#delete-item'].includes(location.hash)) {
    const target = document.getElementById(location.hash.slice(1));
    target?.focus();
    if (target?.dataset.dialog) target.click();
}
function previewReorder(confirmation) {
    const pending = reorder.querySelector('[data-reorder-pending]');
    if (confirmation) {
        reorder.elements.record_revision.value = confirmation.record_revision;
        pending.textContent = Number.isSafeInteger(confirmation.requested_qty) ? String(confirmation.requested_qty) : '—';
        reorder.querySelector('[data-reorder-supplier]').textContent = confirmation.reorder_supplier || '—';
    }
    const input = reorder.elements.requested_qty;
    const total = Number(pending.textContent) + input.valueAsNumber;
    reorder.querySelector('[data-reorder-total]').value =
        input.validity.valid && Number.isSafeInteger(total) ? String(total) : '—';
}
reorder?.elements.requested_qty.addEventListener('input', () => previewReorder());
const mapping = document.querySelector('#stock-mapping form');
if (mapping) {
    const picker = mapping.elements.link_supplier_id;
    picker.addEventListener('change', () => {
        const terms = config.mappingTerms[picker.value];
        for (const key of ['supplier_sku', 'pack_size_label', 'preferred_order_qty', 'last_unit_price', 'link_notes']) {
            mapping.elements[key].value = terms?.[key] ?? '';
        }
        mapping.elements.link_currency.value = terms?.link_currency ?? 'ILS';
        mapping.elements.is_preferred.checked = terms?.is_preferred ?? true;
    });
    const notice = mapping.querySelector('[data-mapping-error]');
    if (notice) {
        const opener = document.querySelector('[data-dialog="stock-mapping"]');
        opener?.click();
        if (!mapping.closest('dialog').open) mapping.closest('dialog').showModal();
        notice.focus();
    }
    // A consumed retry URL cannot be loaded again after an adjustment or a receipt.
    if (location.search) {
        const url = new URL(location.href);
        if (url.searchParams.has('retry')) {
            url.searchParams.delete('retry');
            history.replaceState(history.state, '', url.href);
        }
    }
}
document.querySelectorAll('[data-confirm-mapping]').forEach(form=>form.addEventListener('submit',e=>{e.preventDefault();pendingMapping=form;document.getElementById('stock-mapping-confirm').showModal();}));
document.querySelector('[data-mapping-remove]')?.addEventListener('click',e=>{if(!pendingMapping)return;e.currentTarget.disabled=true;pendingMapping.submit();});
const actions = document.querySelectorAll('[data-stock-action]');
let retired = false;
function retire(message) {
    if (retired) return;
    retired = true;
    pendingMapping = null;
    const notice = message || config.context || document.querySelector('[data-search-status]')?.dataset.denied || config.failed;
    const feedback = document.getElementById('stock-feedback');
    feedback.textContent = notice;
    feedback.hidden = false;
    for (const form of actions) {
        form.querySelector('[type=submit]').disabled = true;
        const error = form.querySelector('[data-stock-error]');
        if (!error.hidden && error.textContent) continue; // Keep previous unconfirmed outcomes.
        error.textContent = notice;
        error.hidden = false;
    }
    for (const form of document.querySelectorAll('#stock-mapping form, [data-confirm-mapping]')) {
        form.addEventListener('submit', event => { event.preventDefault(); event.stopImmediatePropagation(); }, true);
        form.querySelector('[type=submit]').disabled = true;
    }
    if (refresh) refresh.hidden = false;
}
actions.forEach(form=>{
form.querySelectorAll('input, select').forEach(input=>{
input.addEventListener('invalid',()=>{input.setAttribute('aria-invalid','true');});
input.addEventListener('input',()=>{if(input.validity.valid)input.removeAttribute('aria-invalid');});
});
form.addEventListener('submit',async e=>{
e.preventDefault();if(!form.reportValidity())return;
const action=form.dataset.stockAction,button=form.querySelector('[type=submit]'),error=form.querySelector('[data-stock-error]');
if(retired||button.disabled)return;
if(!window.StudioHeaders?.['X-Studio-Context']){retire();error.focus();return;}
button.disabled=true;error.hidden=true;
let reviewRequired = true;
let failureMessage = action === 'reorder' ? config.reorderUnconfirmed
    : action === 'delete' ? config.deleteUnconfirmed : config.stockUnconfirmed;
const controller = new AbortController();
const timeout = setTimeout(() => controller.abort(), 30000);
try {
    const data = new FormData(form);
    const token = document.querySelector('meta[name=csrf-token]')?.content;
    const name = document.querySelector('meta[name=csrf-name]')?.content;
    const headers = {...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', Accept:'application/json'};
    if (token) headers[document.querySelector('meta[name=csrf-header]')?.content || 'X-CSRF-TOKEN'] = token;
    if (name && token) data.set(name, token);
    let body = data;
    if (action === 'delete') {
        headers['X-Record-Revision'] = form.elements.record_revision.value;
        body = undefined;
    } else if (action === 'receive' || action === 'adjust') {
        headers['Content-Type'] = 'application/json';
        const values = Object.fromEntries(data);
        if (action === 'receive') {
            values.quantity = Number(values.quantity);
            values.reason ||= 'Stock received';
        } else {
            values.adjustment = Number(values.adjustment);
            if (!form.dataset.correction) values.reason ||= 'Manual adjustment';
        }
        body = JSON.stringify(values);
    }
    const response = await fetch(form.action, {
        method:action === 'delete' ? 'DELETE' : 'POST', credentials:'same-origin', redirect:'error', headers, body,
        signal:controller.signal,
    });
    const result = await response.json();
    if (['tenant_context_changed','tenant_context_missing'].includes(result?.error?.code)) {
        retire(result.error.code === 'tenant_context_changed' ? result.error.message : '');
        form.querySelectorAll('[data-stock-review]').forEach(link => { link.hidden = false; });
        error.focus();
        return;
    }
    // Another dialog may have detected a clinic switch while this write was pending.
    if (retired) throw Error(failureMessage);
    if (typeof result.csrf_token === 'string' && result.csrf_token) {
        const meta = document.querySelector('meta[name=csrf-token]');
        if (meta) meta.content = result.csrf_token;
        document.querySelectorAll('input[type=hidden]').forEach(input => {
            if (input.name === name) input.value = result.csrf_token;
        });
    }
    if (action === 'reorder' && result.success === false && typeof result.message === 'string') {
        failureMessage = result.message;
        reviewRequired = response.status !== 400;
    }
    if (action !== 'reorder' && result.success === false && typeof result.message === 'string') {
        failureMessage = result.message;
        reviewRequired = !response.ok || result.review_required !== false;
    }
    if (!response.ok || result.success !== true) throw Error(failureMessage);
    if (action === 'receive') {
        if (!Number.isSafeInteger(result.movement_id) || result.movement_id < 1) throw Error(failureMessage);
        const target = new URL(location.href);
        target.searchParams.set('received', String(result.movement_id));
        target.hash = 'stock-received';
        location.assign(target.href);
        return;
    }
    if (form.dataset.correction) {
        if (!Number.isSafeInteger(result.movement_id) || result.movement_id < 1) throw Error(failureMessage);
        const target = new URL(location.href);
        target.searchParams.delete('movement');
        target.searchParams.set('corrected', String(result.movement_id));
        const allowedNext = (form.dataset.replaceReasons || '').split(',').filter(Boolean);
        if (result.reentry_required === true && typeof result.correction_reason === 'string' && allowedNext.includes(result.correction_reason)) {
            target.searchParams.set('next', result.correction_reason);
        } else {
            target.searchParams.delete('next');
        }
        target.hash = 'stock-corrected';
        location.assign(target.href);
        return;
    }
    if(action==='delete'){location.assign(config.inventoryUrl);return;}
    if (action === 'reorder') {
        if (!/^[a-f0-9]{64}$/.test(result.record_revision)) throw Error(config.reorderUnconfirmed);
        previewReorder(result);
        reviewRequired = false;
        const feedback = document.getElementById('stock-feedback');
        feedback.textContent = result.message || config.reorderDone;
        feedback.hidden = false;
        form.closest('dialog').close();
        feedback.scrollIntoView({block:'nearest'});
        return;
    }
    location.reload();
} catch {
    error.textContent = failureMessage || config.failed;
    error.hidden = false;
    if (reviewRequired && action === 'reorder') refresh.hidden = false;
    form.querySelectorAll('[data-stock-review]').forEach(link => { link.hidden = !reviewRequired; });
    error.focus();
} finally {
    clearTimeout(timeout);
    button.disabled = retired || reviewRequired;
}
});});
})();
