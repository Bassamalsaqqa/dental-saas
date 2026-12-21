/* Supplier selection/creation only. Item writes remain native, canonical form POSTs. */
(() => {
    'use strict';
    const select = document.getElementById('supplier_id');
    const text = document.getElementById('supplier');
    if (!select || !text) return;

    const terms = document.getElementById('reorder-terms');
    if (terms) {
        const syncTerms = () => {
            terms.hidden = terms.disabled = select.value !== terms.dataset.supplier;
        };
        select.addEventListener('change', syncTerms);
        select.form.addEventListener('reset', () => queueMicrotask(syncTerms));
        syncTerms();
    }

    // A search, reset or unlink must not overwrite the separately entered name.
    select.addEventListener('change', () => {
        const label = select.selectedOptions[0]?.textContent.trim();
        if (select.value && label) text.value = label;
    });

    const form = document.getElementById('item-supplier-form');
    const dialog = document.getElementById('item-supplier-dialog');
    if (!form || !dialog) return;

    const button = form.querySelector('[type=submit]');
    const feedback = document.getElementById('item-supplier-feedback');
    const notice = document.getElementById('item-supplier-success');
    const trigger = document.querySelector('[data-dialog="item-supplier-dialog"]');
    if (trigger) trigger.hidden = false;
    let revision = 0;
    let contextChanged = false;
    function showError(message) {
        feedback.textContent = message;
        feedback.classList.add('is-error');
        feedback.hidden = false;
        feedback.focus();
    }
    select.addEventListener('change', () => { notice.hidden = true; });
    select.form.addEventListener('reset', () => {
        revision++;
        notice.hidden = true;
        form.reset();
    });
    form.querySelector('[data-item-supplier-cancel]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        revision++;
        feedback.hidden = !contextChanged;
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled) return;
        const submitted = revision;
        button.disabled = true;
        feedback.hidden = true;
        try {
            const data = new FormData(form);
            const token = document.querySelector('meta[name=csrf-token]');
            const name = document.querySelector('meta[name=csrf-name]')?.content;
            if (name && token?.content) data.set(name, token.content);
            const response = await fetch(form.action, {
                method: 'POST', credentials: 'same-origin',
                headers: {...window.StudioHeaders, 'X-Requested-With': 'XMLHttpRequest'}, body: data,
            });
            const result = await response.json();
            if (typeof result?.csrf_token === 'string') {
                if (token) token.content = result.csrf_token;
                document.querySelectorAll('input').forEach(input => {
                    if (input.name === name) input.value = result.csrf_token;
                });
            }
            // A late response must not change a discarded or reopened item draft.
            if (!dialog.open || submitted !== revision) return;
            if (response.status === 403 && result?.error?.code === 'tenant_context_changed') {
                contextChanged = true;
                return showError(form.dataset.contextChanged);
            }
            if (!response.ok || result?.success !== true || !result.supplier) {
                if (response.status >= 500 || result?.success !== false || typeof result.message !== 'string') {
                    return showError(form.dataset.uncertain);
                }
                return showError(result.message || form.dataset.uncertain);
            }
            const {id: rawId, name: label} = result.supplier;
            const id = typeof rawId === 'string' && /^[1-9]\d*$/.test(rawId) ? Number(rawId) : rawId;
            if (!Number.isSafeInteger(id) || id <= 0 || typeof label !== 'string' || !label.trim()) {
                return showError(form.dataset.uncertain);
            }
            const value = String(id);
            if (!Array.from(select.options).some(option => option.value === value)) {
                select.add(new Option(label, value));
            }
            select.value = value;
            select.dispatchEvent(new Event('change', {bubbles: true}));
            notice.textContent = result.duplicate ? notice.dataset.duplicate : form.dataset.success;
            notice.hidden = false;
            form.reset();
            dialog.close();
        } catch {
            if (!dialog.open || submitted !== revision) return;
            showError(form.dataset.uncertain);
        } finally {
            button.disabled = contextChanged;
        }
    });
})();
