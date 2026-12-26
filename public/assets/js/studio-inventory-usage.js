/* Preview only. The usage writer combines rows and checks price and stock under lock. */
(() => {
    'use strict';
    const form = document.getElementById('usageForm');
    const config = JSON.parse(document.getElementById('usage-form-config').textContent);
    const rows = document.getElementById('itemsContainer');
    const template = document.getElementById('usage-item-template');
    const total = document.getElementById('grandTotal');
    const treatment = document.getElementById('treatment_id');
    const review = document.getElementById('treatment-review');
    const maximum = 9999999999; // 99,999,999.99 in minor units
    let serial = rows.childElementCount;

    function price(value) {
        if (!/^\d+(?:\.\d{1,2}0*)?$/.test(value || '')) return null;
        const [whole, fraction = ''] = value.split('.');
        const cents = Number(whole) * 100 + Number((fraction + '00').slice(0, 2));
        return Number.isSafeInteger(cents) ? cents : null;
    }

    function money(cents) {
        if (cents === null) return '—';
        const amount = (cents / 100).toFixed(2);
        return config.position === 'after' ? amount + ' ' + config.symbol : config.symbol + ' ' + amount;
    }

    function itemState(row) {
        const select = row.querySelector('.item-select');
        const input = row.querySelector('.quantity-input');
        const option = select.selectedOptions[0];
        const id = select.value;
        const quantity = /^[1-9]\d{0,9}$/.test(input.value) && Number(input.value) <= 2147483647
            ? Number(input.value) : null;
        const available = Number(option?.dataset.quantity);
        const remaining = /^-?\d+$/.test(option?.dataset.quantity) && Number.isSafeInteger(available) ? available : null;
        return {row, id, input, option, quantity, remaining, unit: price(option?.dataset.price)};
    }

    function describeStock({row, id, option}) {
        const missing = row.querySelector('[data-stock-unavailable]');
        if (id && missing) missing.remove();
        const warning = row.querySelector('[data-stock-warning]');
        const link = row.querySelector('[data-stock-batches]');
        const message = id && option?.dataset.warning || '';
        if (warning.textContent !== message) warning.textContent = message;
        link.hidden = warning.hidden = !message;
        if (message) link.href = config.itemBase + id + '#batches';
        else link.removeAttribute('href');
    }

    function update() {
        const items = Array.from(rows.children, itemState);
        const requested = new Map();
        for (const {id, quantity} of items) {
            if (id && quantity) requested.set(id, (requested.get(id) || 0) + quantity);
        }
        let valid = true;
        let cost = 0;
        items.forEach((item, index) => {
            const {id, row, quantity, remaining, input, unit} = item;
            const sum = requested.get(id) || 0;
            const remove = row.querySelector('[data-remove-usage]');
            remove.hidden = items.length === 1;
            remove.setAttribute('aria-label', config.remove + ' ' + (index + 1));
            describeStock(item);

            let problem = '';
            if (input.value && !quantity) problem = config.invalid;
            else if (id && (remaining === null || unit === null)) problem = config.invalidPrice;
            else if (id && quantity && unit * quantity > maximum - cost) problem = config.excessive;

            const message = row.querySelector('[data-usage-error]');
            input.setCustomValidity(problem);
            if (problem) input.setAttribute('aria-invalid', 'true');
            else input.removeAttribute('aria-invalid');
            const notice = problem || (id && sum > 0 && sum > remaining
                ? config.insufficient.replace('{0}', String(sum)).replace('{1}', String(remaining)) : '');
            if (message.textContent !== notice) message.textContent = notice;
            message.hidden = !notice;

            const complete = id && quantity && !problem;
            const subtotal = complete ? unit * quantity : null;
            if (complete) cost += subtotal;
            else valid = false;
            row.querySelector('[data-stock-left]').textContent = complete ? String(remaining - sum) : '—';
            row.querySelector('[data-unit-cost]').textContent = money(unit);
            row.querySelector('[data-line-total]').textContent = money(subtotal);
        });
        total.textContent = money(valid ? cost : null);
    }

    function focusItem(row) {
        const target = row.querySelector('[role="combobox"]') || row.querySelector('.item-select');
        target.focus();
    }

    document.getElementById('addItem').addEventListener('click', () => {
        const row = template.content.firstElementChild.cloneNode(true);
        for (const node of row.querySelectorAll('[id],[for],[name],[aria-describedby]')) {
            for (const attribute of ['id', 'for', 'name', 'aria-describedby']) {
                if (node.hasAttribute(attribute)) {
                    node.setAttribute(attribute, node.getAttribute(attribute).replace('new', String(serial)));
                }
            }
        }
        serial++;
        rows.append(row);
        window.initStudioPatientPickers(row);
        update();
        focusItem(row);
    });
    rows.addEventListener('click', event => {
        const remove = event.target.closest('[data-remove-usage]');
        if (!remove || rows.childElementCount < 2) return;
        const row = remove.closest('[data-usage-row]');
        const next = row.nextElementSibling || row.previousElementSibling;
        row.remove();
        update();
        focusItem(next);
    });
    rows.addEventListener('input', event => {
        if (!event.target.matches('.quantity-input') || event.isComposing) return;
        event.target.value = window.StudioDigits(event.target.value);
        update();
    });
    rows.addEventListener('change', update);

    function acceptTreatmentChoice() {
        if (!review || !treatment.required) return;
        review.hidden = true;
        treatment.required = false;
        treatment.removeAttribute('aria-describedby');
        treatment.dispatchEvent(new Event('change', {bubbles: true}));
    }
    treatment.addEventListener('change', () => {
        if (treatment.value) acceptTreatmentChoice();
    });
    review?.querySelector('button').addEventListener('click', () => {
        acceptTreatmentChoice();
        document.getElementById('usage-notes').focus();
    });
    update();
    const failure = document.querySelector('[data-usage-failure]');
    if (failure) failure.focus();
    else if (rows.querySelector('.item-select').value) rows.querySelector('.quantity-input').focus();
})();
