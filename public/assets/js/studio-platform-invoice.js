/* Project the platform formula in cents. The server still calculates the posted totals. */
(() => {
    'use strict';
    const form = document.getElementById('invoiceForm');
    if (!form) return;

    const payload = form.elements.line_items_json;
    const original = payload.value;
    const lines = document.getElementById('lineItemsBody');
    const template = document.getElementById('invoice-line-template');
    const taxes = form.elements.tax_percentage;
    const currency = form.elements.currency;
    const notes = form.querySelector('.platform-compose-notes');
    const notesOpen = notes.open;
    const add = form.querySelector('[data-line-add]');
    const blank = {description: '', quantity: 1, unit_price: 0};

    function append(data) {
        const line = template.content.firstElementChild.cloneNode(true);
        for (const input of line.querySelectorAll('[data-line-field]')) {
            const key = input.dataset.lineField;
            input.defaultValue = data?.[key] ?? blank[key];
        }
        lines.append(line);
        return line;
    }

    const digits = value => (window.StudioDigits?.(value) ?? value).replaceAll('٫', '.');
    function hundredths(input) {
        const text = digits(input.value);
        if (!input.validity.valid || text.length > 18 || !/^(?:\d+|\d*\.\d{1,2})$/.test(text)) return null;
        const [whole, fraction = ''] = text.split('.');
        return BigInt(whole + fraction.padEnd(2, '0'));
    }

    function update(changed = true) {
        const unit = currency.value.toUpperCase();
        const format = cents => cents === null || !/^[A-Z]{3}$/.test(unit)
            ? '—' : unit + ' ' + (cents / 100n) + '.' + String(cents % 100n).padStart(2, '0');
        let subtotal = 0n;
        const items = [...lines.children].map((line, index) => {
            const [description, quantity, price] = line.querySelectorAll('[data-line-field]');
            const each = hundredths(price);
            const count = quantity.value.length <= 15 && /^\d+$/.test(quantity.value) ? BigInt(quantity.value) : null;
            const amount = count === null || each === null ? null : count * each;
            description.setCustomValidity(amount === 0n && !description.value.trim()
                ? form.querySelector('.platform-invoice-compose').dataset.lineEmpty : '');
            subtotal = subtotal === null || amount === null ? null : subtotal + amount;
            line.querySelector('[data-line-number]').textContent = index + 1;
            line.querySelector('[data-line-remove]').disabled = lines.childElementCount === 1;
            line.querySelector('[data-line-total]').textContent = format(amount);
            return {
                description: description.value,
                quantity: count === null ? quantity.value : Number(count),
                unit_price: each === null ? price.value : Number(price.value),
            };
        });
        const rate = hundredths(taxes);
        const tax = subtotal === null || rate === null ? null : (subtotal * rate + 5000n) / 10000n;
        document.getElementById('subtotalValue').textContent = format(subtotal);
        document.getElementById('taxValue').textContent = format(tax);
        document.getElementById('totalValue').textContent = format(tax === null ? null : subtotal + tax);
        if (changed) payload.value = JSON.stringify(items);
    }

    function restore() {
        // Parse a fresh copy every time. No edited row becomes the next blank invoice.
        lines.replaceChildren();
        for (const item of JSON.parse(original)) append(item);
        payload.value = original;
        notes.open = notesOpen;
        update(false);
    }

    form.addEventListener('input', event => {
        const input = event.target;
        if (input === currency) input.value = input.value.toUpperCase();
        if (input.inputMode === 'numeric' || input.inputMode === 'decimal') {
            const value = digits(input.value);
            if (value !== input.value) {
                const caret = input.selectionStart;
                input.value = value;
                input.setSelectionRange(caret, caret);
            }
        }
        if (lines.contains(input) || input === currency || input === taxes) update();
    });
    add.addEventListener('click', () => {
        const line = append(blank);
        update();
        line.querySelector('input').focus();
    });
    lines.addEventListener('click', event => {
        const remove = event.target.closest('[data-line-remove]');
        if (!remove || lines.childElementCount < 2) return;
        const line = remove.closest('fieldset');
        const target = line.nextElementSibling || line.previousElementSibling;
        line.remove();
        update();
        target.querySelector('input').focus();
    });
    form.addEventListener('submit', () => update());
    form.addEventListener('reset', () => {
        restore();
        queueMicrotask(() => update(false));
    });
    restore();
})();
