// Exercise the production material picker with synthetic rows and no network.
const assert = require('node:assert/strict');
const window = {initStudioPatientPickers() {}};
const document = {querySelectorAll: () => [], getElementById: () => null};
require('node:vm').runInNewContext(require('node:fs').readFileSync('public/assets/js/studio-treatment-form.js','utf8'), {window, document});
function row(value, textContent, available) {
    const option = {value, textContent, dataset:{quantity:String(available)}};
    const picker = Object.assign(new EventTarget(), {options:[{},option], selectedOptions:[option], dataset:{}});
    const quantity = Object.assign(new EventTarget(), {value:'1'});
    const fields = {'.item-select':picker, '.quantity-input':quantity, '[data-remove-usage]':new EventTarget()};
    return {quantity, querySelector:key => fields[key] ?? null, cloneNode:() => row('', '', 0)};
}
for (const label of ['Stock below zero', 'كمية المخزون سالبة']) {
    const children = [row('1','<Gauze>',1), row('1','<Gauze>',1), row('2','قطن',0)];
    const warning = {textContent:label};
    const fields = {
        '[data-material-shortage]':warning, '#usageItemsContainer,[data-usage-items-container]':{children, firstElementChild:children[0]},
        '#usageEnabled,[data-usage-toggle]':new EventTarget(), '#addUsageItem,[data-add-usage-item]':new EventTarget()
    };
    window.initTreatmentStock(Object.assign(new EventTarget(), {querySelector:key => fields[key]}));
    assert.equal(warning.hidden, false);
    assert.equal(warning.textContent, label + ' <Gauze> · \u20661 − 2 → -1\u2069 قطن · \u20660 − 1 → -1\u2069');
    children[1].quantity.value = children[2].quantity.value = '';
    children[2].quantity.dispatchEvent(new Event('input'));
    assert.equal(warning.hidden, true);
    assert.equal(warning.textContent, label);
}
console.log('Treatment shortage detail and recovery passed.');
