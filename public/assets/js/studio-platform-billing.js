/* Platform subscription invoices. Only the server records payments and closes invoices. */
(() => {
    'use strict';

    document.querySelector('[data-billing-print]')?.addEventListener('click', () => window.print());
    const table = document.getElementById('platform-invoices');
    table?.addEventListener('click', event => {
        const row = event.target.closest('[data-billing-record]');
        if (!row || event.defaultPrevented || event.button !== 0 || String(getSelection()).length
            || event.target.closest('a,button,input,select,textarea,label,summary,[popover]')) return;
        const link = row.querySelector('a');
        if (event.ctrlKey || event.metaKey) window.open(link.href, '_blank', 'noopener');
        else location.assign(link.href);
    });
    function csvValue(cell) {
        const copy = cell.cloneNode(true);
        copy.querySelectorAll('button').forEach(button => button.remove());
        const value = copy.textContent.trim().replace(/\s+/gu, ' ').replace(/^([=+@-])/u, "'$1");
        return '"' + value.replaceAll('"', '""') + '"';
    }
    document.querySelector('[data-billing-export]')?.addEventListener('click', () => {
        const rows = [...table.rows].map(row => [...row.cells].map(csvValue).join(','));
        const blob = new Blob(['\uFEFF' + rows.join('\r\n')], {type: 'text/csv;charset=utf-8'});
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'platform-invoices-filtered.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    });

    const dialog = document.getElementById('platform-billing-confirm');
    if (!dialog) return;
    const payment = document.querySelector('[data-billing-payment]');
    const proceed = dialog.querySelector('[data-billing-proceed]');
    const title = dialog.querySelector('h2');
    const typed = document.getElementById('invoiceDeleteConfirm');
    const wait = dialog.querySelector('[data-billing-wait]');
    const amount = payment?.elements.payment_amount;
    const due = BigInt(payment?.dataset.due || 0);
    const preview = payment?.querySelector('[data-preview-balance]');
    let opener, confirmed, submitting;

    const decimal = cents => String(cents / 100n) + '.' + String(cents % 100n).padStart(2, '0');
    const money = cents => payment.dataset.currency + ' ' + decimal(cents);

    function updateAmount() {
        const digits = (window.StudioDigits?.(amount.value) ?? amount.value).replaceAll('٫', '.');
        if (amount.value !== digits) {
            const caret = amount.selectionStart;
            amount.value = digits;
            amount.setSelectionRange(caret, caret);
        }
        const match = digits.trim().match(/^(?=\d|\.\d)(\d{0,12})(?:\.(\d{1,2}))?$/);
        const cents = match ? BigInt(match[1] + (match[2] || '').padEnd(2, '0')) : 0n;
        const valid = cents > 0n && cents <= due;
        amount.setCustomValidity(valid || !digits ? '' :
            (cents > due ? payment.dataset.over : payment.dataset.invalid));
        preview.textContent = valid ? money(due - cents) : '';
        preview.closest('output').hidden = !valid;
        return valid ? cents : null;
    }
    if (payment) {
        amount.addEventListener('input', updateAmount);
        const fill = payment.querySelector('[data-use-due]');
        fill.hidden = false;
        fill.addEventListener('click', () => {
            amount.value = decimal(due);
            updateAmount();
            payment.elements.payment_method.focus();
        });
        updateAmount();
    }

    function reviewPayment() {
        const cents = updateAmount();
        if (cents === null) {
            amount.reportValidity();
            return false;
        }
        const fields = payment.elements;
        const reference = fields.transaction_reference.value;
        const values = {
            amount: money(cents),
            method: fields.payment_method.selectedOptions[0].textContent.trim(),
            reference,
            balance: money(due - cents),
        };
        for (const [name, value] of Object.entries(values)) {
            const node = dialog.querySelector('[data-confirm-' + name + ']');
            node.textContent = value;
            node.closest('div').hidden = !value;
        }
        return true;
    }

    function showReview(button) {
        const kind = button.dataset.billingReview;
        if (kind === 'payment' && !reviewPayment()) return;
        opener = button;
        dialog.querySelectorAll('[data-review-for]').forEach(block => {
            block.hidden = block.dataset.reviewFor !== kind;
        });
        const deleting = kind === 'delete';
        if (typed) {
            typed.value = '';
            typed.disabled = !deleting;
        }
        title.textContent = button.textContent.trim();
        proceed.textContent = kind === 'payment' ? proceed.dataset.payment : title.textContent;
        proceed.className = 'button ' + (deleting ? 'destructive' : 'primary');
        dialog.showModal();
        dialog.scrollTop = 0;
        title.focus({preventScroll: true});
    }

    document.querySelectorAll('[data-billing-review]').forEach(button => {
        if (button.dataset.reviewLabel) button.textContent = button.dataset.reviewLabel;
        button.form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (submitting || confirmed !== button) {
                event.preventDefault();
                if (!submitting && !dialog.open) showReview(button);
                return;
            }
            submitting = true;
            dialog.setAttribute('aria-busy', 'true');
            proceed.textContent = proceed.dataset.pending;
            dialog.querySelectorAll('button').forEach(node => node.disabled = true);
            setTimeout(() => {
                dialog.removeAttribute('aria-busy');
                wait.hidden = false;
                wait.focus();
            }, 20000);
        });
    });
    for (const eventName of ['cancel','studio:request-close']) {
        dialog.addEventListener(eventName, event => {
            if (submitting) event.preventDefault();
        });
    }
    dialog.querySelectorAll('[data-billing-close]').forEach(button => {
        button.addEventListener('click', () => dialog.close());
    });
    dialog.addEventListener('close', () => {
        if (typed) typed.disabled = true;
        opener?.focus();
    });
    proceed.addEventListener('click', () => {
        if (!opener || submitting) return;
        confirmed = opener;
        opener.form.requestSubmit(opener);
        confirmed = null;
    });
    // A new GET is essential here, even when the user already has the history fragment open.
    wait.querySelector('a').addEventListener('click', event => {
        event.preventDefault();
        const url = new URL(event.currentTarget.href);
        url.searchParams.set('review', 'payments');
        if (url.search === location.search) location.reload();
        else location.assign(url.href);
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted && submitting) location.reload();
    });
})();
