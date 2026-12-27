/* Patient drawers opt out of automatic picker setup. Scope this pass to the type field. */
document.querySelectorAll('[data-treatment-shortcuts]').forEach(group => {
    if (!group.hidden) return;
    const select = group.closest('form')?.querySelector('#treatment_type');
    if (!select || select.matches(':disabled')) return;
    const field = select.parentElement;
    window.initStudioPatientPickers?.(field);
    const search = field.querySelector('[role="combobox"]');
    if (!search) return;
    const labels = new Set(Array.from(select.options, option => option.dataset.procedureGroup).filter(Boolean));
    for (const label of labels) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'button secondary';
        button.textContent = label;
        button.setAttribute('aria-controls', search.id);
        button.addEventListener('click', () => {
            if (search.matches(':disabled')) return;
            // Only filter the unnamed search input. Escape restores the committed choice.
            search.value = label;
            search.dispatchEvent(new Event('input'));
            search.focus();
            search.select();
        });
        group.append(button);
    }
    group.hidden = labels.size === 0;
});

/* Existing charge/stock field visibility and advisory estimates. Persistence stays server-owned. */
window.initTreatmentStock = function (form, config) {
'use strict';
config ??= {symbol:''};
const usage = form.querySelector('#usageEnabled,[data-usage-toggle]');
const section = form.querySelector('#usageSection,[data-usage-section]');
const container = form.querySelector('#usageItemsContainer,[data-usage-items-container]');
const add = form.querySelector('#addUsageItem,[data-add-usage-item]');
const grandTotal = form.querySelector('#usageGrandTotal,[data-usage-grand-total]');
const shortage = form.querySelector('[data-material-shortage]');
const shortageMessage = shortage?.textContent;
if (!usage || !container) return;
let serial = container.children.length;
function money(n) {
    const value = Number.isFinite(n) ? n.toFixed(2) : '0.00';
    return config.position === 'after' ? value + ' ' + config.symbol : config.symbol + value;
}
function total() {
    if (shortage) {
        const used = new Map();
        for (const row of container.children) {
            const choice = row.querySelector('.item-select').selectedOptions[0];
            const value = row.querySelector('.quantity-input').value;
            if (!choice?.value || !/^[1-9]\d{0,9}$/.test(value) || !/^-?\d+$/.test(choice.dataset.quantity)) continue;
            const count = (used.get(choice.value)?.count || 0) + Number(value);
            used.set(choice.value, {choice, count});
        }
        const details = [];
        for (const {choice, count} of used.values()) {
            const before = Number(choice.dataset.quantity);
            if (count <= 2147483647 && count > before) {
                details.push(choice.textContent + ' · \u2066' + before + ' − ' + count + ' → ' + (before - count) + '\u2069');
            }
        }
        shortage.hidden = !details.length;
        shortage.textContent = [shortageMessage, ...details].join(' ');
    }
    if (!grandTotal) return;
    let sum = 0;
    container.querySelectorAll('.total-cost').forEach(field => sum += Number(field.dataset.value) || 0);
    grandTotal.textContent = money(sum);
}
// Capture plain controls before Studio adds search fields, labels and result panels.
const template = container.firstElementChild.cloneNode(true);
template.querySelector('.item-select').options.length = 1;
template.querySelector('[data-stock-unavailable]')?.remove();
template.querySelector('.quantity-input').defaultValue = '';

function bind(row) {
    const select = row.querySelector('.item-select');
    const quantity = row.querySelector('.quantity-input');
    const warning = row.querySelector('[data-stock-unavailable]');
    const expiry = row.querySelector('[data-stock-warning]');
    function update() {
        const text = select.selectedOptions[0]?.dataset.warning || '';
        if (expiry && expiry.textContent !== text) expiry.textContent = text;
        if (warning) {
            warning.hidden = !!select.value || !quantity.value;
            const picker = row.querySelector('[role="combobox"]');
            if (warning.hidden) picker.removeAttribute('aria-describedby');
            else picker.setAttribute('aria-describedby', warning.id);
        }
        if (!grandTotal) return total();
        const price = Number(select.selectedOptions[0]?.dataset.price) || 0;
        const amount = price * (Number(quantity.value) || 0);
        row.querySelector('.unit-cost').value = price ? money(price) : '';
        row.querySelector('.total-cost').value = amount ? money(amount) : '';
        row.querySelector('.total-cost').dataset.value = String(amount);
        total();
    }
    select.addEventListener('change', update);
    quantity.addEventListener('input', update);
    row.querySelector('[data-remove-usage]').addEventListener('click', () => {
        if (container.children.length === 1) {
            quantity.value = '';
            select.value = '';
            select.dispatchEvent(new Event('change', {bubbles:true}));
        } else {
            row.remove();
            total();
        }
        add.focus();
    });
    select.dataset.studioRemotePicker = '';
    window.initStudioPatientPickers(row);
    update();
}
const initialRows = Array.from(container.children);
initialRows.forEach(bind);
usage.addEventListener('change', () => section.hidden = !usage.checked);
add.addEventListener('click', () => {
    const row = template.cloneNode(true);
    const index = serial++;
    row.querySelectorAll('input,select').forEach(input => {
        const label = row.querySelector('label[for="' + input.id + '"]');
        input.name = input.name.replace(/usage_items\[\d+\]/, 'usage_items[' + index + ']');
        input.id = input.id.replace(/-\d+$/, '-' + index);
        if (label) label.htmlFor = input.id;
    });
    container.append(row);
    bind(row);
    row.querySelector('[role="combobox"]').focus();
});
form.addEventListener('reset', () => {
    container.replaceChildren(...initialRows);
    queueMicrotask(() => {
        section.hidden = !usage.checked;
        for (const row of initialRows) row.querySelector('.quantity-input').dispatchEvent(new Event('input'));
    });
});
};
(()=>{'use strict';const form=document.getElementById('treatment-form') || document.getElementById('treatment-complete-form');if(!form)return;const toggle=form.querySelector('[data-charge-toggle]'),body=form.querySelector('[data-charge-body]'),provider=form.querySelector('[data-charge-provider-type]'),user=form.querySelector('[data-provider-user-wrap]'),guest=form.querySelector('[data-provider-guest-wrap]');function charge(){body.classList.toggle('hidden',!toggle.checked);}function providers(){for(const[wrap,type]of[[user,'user'],[guest,'guest']]){const on=provider.value===type;wrap.classList.toggle('hidden',!on);wrap.querySelectorAll('input,select,textarea').forEach(input=>{input.disabled=!on;if(!on)input.value='';});}}if(toggle&&body){toggle.addEventListener('change',charge);charge();}
if(provider&&user&&guest){provider.addEventListener('change',providers);providers();}
if (!form.querySelector('#usageEnabled')) return;
const config = JSON.parse(document.getElementById('treatment-form-config').textContent);
window.initTreatmentStock(form, config);
})();
