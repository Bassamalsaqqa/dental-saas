// Node only. No browser, network or storage.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const script = fs.readFileSync(require.resolve('../../public/assets/js/studio-finance-day.js'), 'utf8');

function input(id) {
    return {
        id, value: '', checked: false,
        setAttribute(key, value) { this[key] = value; },
        addEventListener(name, callback) { this[name] = callback; },
        enter(value) { this.value = value; this.input(); },
    };
}

const opening = input('day-opening');
const counted = input('day-counted');
const confirm = input('day-confirm');
const expected = {};
const difference = {};
const nodes = {
    '#day-opening': opening, '#day-counted': counted, '#day-confirm': confirm,
    '#day-expected': expected, '#day-difference': difference,
    '#day-opening-error': {}, '#day-counted-error': {},
};
const panel = {
    hidden: true,
    dataset: { dayCount: '-10001', unit: 'ILS', verify: 'verify', pending: 'pending' },
    querySelector: key => nodes[key],
};

vm.runInNewContext(script, { document: { querySelector: () => null } });
vm.runInNewContext(script, { document: { querySelector: () => panel } });
assert.equal(panel.hidden, false);
assert.equal(confirm.disabled, true);
assert.equal(expected.textContent, 'verify');
counted.enter('۹۹٫۹۸');
opening.enter('٢٠٠٫٠٠');
assert.equal(confirm.disabled, false);
assert.equal(expected.textContent, 'verify');
confirm.checked = true;
confirm.change();
assert.equal(expected.textContent, '99.99 ILS');
assert.equal(difference.textContent, '-0.01 ILS');
counted.enter('100.09');
assert.equal(difference.textContent, '0.10 ILS');
opening.enter('0');
assert.equal(confirm.checked, false);
assert.equal(expected.textContent, 'verify');
confirm.checked = true;
confirm.change();
assert.equal(expected.textContent, '-100.01 ILS');
assert.equal(difference.textContent, '200.10 ILS');
for (const value of ['0.009', '1e2', '-1', '1,000', '1.2.3', '10000000000000']) {
    counted.enter(value);
    assert.equal(difference.textContent, 'pending');
    assert.equal(counted['aria-invalid'], 'true');
    assert.equal(nodes['#day-counted-error'].hidden, false);
}
counted.enter('');
assert.equal(counted['aria-invalid'], 'false');
assert.equal(difference.textContent, 'pending');
opening.enter('9999999999999.99');
confirm.checked = true;
confirm.change();
assert.equal(expected.textContent, '9,999,999,999,899.98 ILS');
const save = {form: input('form')};
nodes['button[form="save-cash-count"]'] = save;
const window = input('window');
vm.runInNewContext(script, {document: {querySelector: () => panel}, window});
assert.equal(save.disabled, true);
assert.equal(opening['aria-invalid'], 'true');
opening.enter('٢٠٠٫٠٠');
counted.enter('۹۹٫۹۸');
confirm.checked = true;
confirm.change();
assert.equal(save.disabled, false);
save.form.submit();
assert.deepEqual([opening.value, counted.value, save.disabled], ['200.00','99.98',true]);
window.pageshow();
assert.equal(save.disabled, false);
panel.dataset.dayCount = '8000';
opening.enter('50.00');
counted.enter('130.00');
vm.runInNewContext(script, {document: {querySelector: () => panel}, window});
confirm.checked = false;
confirm.change();
assert.equal(expected.textContent, 'verify');
confirm.checked = true;
confirm.change();
assert.equal(expected.textContent, '130.00 ILS');
assert.equal(difference.textContent, '0.00 ILS');
opening.enter('٦٩٫٥٠');
counted.enter('١٤٨٫٠٠');
confirm.checked = true;
confirm.change();
assert.equal(expected.textContent, '149.50 ILS');
assert.equal(difference.textContent, '-1.50 ILS');
assert.equal(counted.value, '١٤٨٫٠٠');
console.log('Finance day cash count checks passed');
