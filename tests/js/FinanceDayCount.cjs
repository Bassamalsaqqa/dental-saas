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
console.log('Finance day local cash count checks passed');
