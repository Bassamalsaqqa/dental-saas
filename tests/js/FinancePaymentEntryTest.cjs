'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../public/assets/js/studio-finance-controls.js'), 'utf8');

// Execute the production bindings: opening an existing dialog must never submit a payment.
function openFromHash({ hash = '#record-payment', trigger = true, modal = true, disabled = false, ariaDisabled = null, confirmed = false, reviewing = false, pending = false } = {}) {
  const callbacks = new Map(), calls = [], replacements = [], focused = [];
  const body = {};
  const current = confirmed ? 'settlement-result' : reviewing ? 'payment-history' : null;
  const notice = current && {
    focus() { focused.push(current); },
    scrollIntoView() {}
  };
  const location = { hash, pathname: '/finance/17', search: '?return_to=patient%2F3%3Ftab%3Dfinances' };
  const button = trigger ? { disabled, getAttribute: () => ariaDisabled,
    dataset: pending ? { settlementReview: 'review-91' } : {},
    closest: () => ({ focus() { focused.push('earlier-receipt'); }, scrollIntoView() {} })
  } : null;
  vm.runInNewContext(source, {
    location, requestAnimationFrame: callback => callback(),
    history: { state: { retained: true }, replaceState: (...args) => { replacements.push(args); location.hash = ""; } },
    document: {
      body, activeElement: body,
      addEventListener: (name, callback) => callbacks.set(name, callback),
      querySelector: selector => current && selector.split(',').some(part => part.trim() === '#' + current + '[autofocus]') ? notice : selector === '[data-finance-open="paymentModal"]' ? button : null,
      getElementById: id => id === 'paymentModal' && modal ? { matches: selector => selector === '[data-finance-modal-root]' } : null,
    },
    window: { addEventListener: (name, callback) => callbacks.set(name, callback), openFinanceModal: (...args) => calls.push(args) },
  });
  assert.equal(calls.length, 0, 'Wait for deferred task and form initialization');
  callbacks.get('DOMContentLoaded')();
  callbacks.get('pageshow')({ persisted: false });
  return { calls, button, replacements, focused };
}
const retained = openFromHash({pending:true});
assert.deepEqual(retained.calls, []);
assert.deepEqual(retained.focused, ['earlier-receipt', 'earlier-receipt']);
const permitted = openFromHash();
assert.deepEqual(permitted.calls, [['paymentModal', permitted.button]]);
assert.equal(permitted.replacements.length, 1);
assert.equal(permitted.replacements[0][2], '/finance/17?return_to=patient%2F3%3Ftab%3Dfinances', 'Consume the entry fragment so success reload does not reopen a payment; preserve return context');
for (const options of [
  { hash: '' }, { hash: '#refundModal' }, { trigger: false }, { modal: false },
  { disabled: true }, { ariaDisabled: 'true' },
]) assert.equal(openFromHash(options).calls.length, 0, JSON.stringify(options));
for (const options of [{confirmed:true}, {reviewing:true}]) {
  const recovered = openFromHash(options);
  assert.equal(recovered.calls.length, 0, 'No new payment context can cover an outstanding receipt or history review');
  assert.equal(recovered.replacements.length, 1);
  assert.deepEqual(recovered.focused, [options.confirmed ? 'settlement-result' : 'payment-history']);
}
console.log('FinancePaymentEntryTest: permitted entry opens once; missing/disabled controls and unrelated fragments do not open.');
