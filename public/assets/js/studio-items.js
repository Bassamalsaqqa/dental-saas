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
    select.addEventListener('change', () => { notice.hidden = true; });
    select.form.addEventListener('reset', () => {
        revision++;
        notice.hidden = true;
        form.reset();
    });
    form.querySelector('[data-item-supplier-cancel]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        revision++;
        feedback.hidden = true;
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
                headers: {'X-Requested-With': 'XMLHttpRequest'}, body: data,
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
            if (!response.ok || !result?.success || !result.supplier) {
                throw Error(typeof result?.message === 'string' ? result.message : form.dataset.failed);
            }
            const {id: rawId, name: label} = result.supplier;
            const id = typeof rawId === 'string' && /^[1-9]\d*$/.test(rawId) ? Number(rawId) : rawId;
            if (!Number.isSafeInteger(id) || id <= 0 || typeof label !== 'string' || !label.trim()) {
                throw Error(form.dataset.failed);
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
        } catch (error) {
            if (!dialog.open || submitted !== revision) return;
            feedback.textContent = error.message || form.dataset.failed;
            feedback.classList.add('is-error');
            feedback.hidden = false;
        } finally {
            button.disabled = false;
        }
    });
})();
