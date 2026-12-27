'use strict';
const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../public/assets/js/studio-finance-controls.js'), 'utf8');

// Execute the production bindings: opening an existing dialog must never submit a payment.
function openFromHash({ credit = false, hash = '#record-payment', trigger = true, modal = true, disabled = false, ariaDisabled = null, confirmed = false, reviewing = false, pending = false } = {}) {
  const callbacks = new Map(), calls = [], replacements = [], focused = [];
  const body = {};
  const current = confirmed ? 'settlement-result' : reviewing ? 'payment-history' : null;
  const notice = current && {
    focus() { focused.push(current); },
    scrollIntoView() {}
  };
  const location = { hash, pathname: '/finance/17', search: '?return_to=patient%2F3%3Ftab%3Dfinances' };
  const button = trigger ? { disabled, getAttribute: () => ariaDisabled,
    parentElement: {querySelector: selector => credit && (selector === '[data-credit-offer]' || (credit === true && selector === 'a[data-credit-offer][href]')) ?
      {focus() { focused.push('credit'); }} : null},
    dataset: pending ? { settlementReview: 'review-91' } : {},
    closest: () => ({ focus() { focused.push('earlier-receipt'); }, scrollIntoView() {} })
  } : null;
  vm.runInNewContext(source, {
    location, URLSearchParams, requestAnimationFrame: callback => callback(),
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
test('credit precedes the cash modal while recovery keeps focus', () => {
  assert.deepEqual(openFromHash({credit:true, ariaDisabled:'true'}).focused, []);
  const readOnly = openFromHash({credit:'span'});
  assert.deepEqual(readOnly.calls, [['paymentModal', readOnly.button]]);
  assert.deepEqual(readOnly.focused, []);
  const result = openFromHash({credit:true});
  assert.deepEqual(result.calls, []);
  assert.deepEqual(result.focused, ['credit']);
  for (const state of ['pending', 'confirmed', 'reviewing']) {
    const recovered = openFromHash({credit:true, [state]:true});
    assert.deepEqual(recovered.calls, []);
    assert.ok(recovered.focused.length && !recovered.focused.includes('credit'));
  }
});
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

// The browser focuses a fragment before the first responsive grid pass.
function landOnReceipt(search, { confirmed = false, initial = 'row', moveFocus = false, persisted = false, followHistory = false, standalone = false } = {}) {
  const callbacks = new Map(), frames = [], events = [];
  const hash = standalone ? '#receipt-links' : '#receipt-31';
  const location = { hash, search };
  const target = name => ({
    id: name,
    focus() { events.push(['focus', name]); },
    scrollIntoView(options) { events.push(['scroll', name, options.block]); },
  });
  const row = target('row'), panel = target('actions'), result = target('settlement-result'), body = {};
  panel.querySelector = selector => selector === '[data-finance-void-payment]' ? target('void') : target('refund');
  const document = {
    body, activeElement: {row, result, body}[initial],
    addEventListener() {}, querySelectorAll: () => [],
    querySelector: selector => confirmed && selector.includes('#settlement-result[autofocus]') ? result : null,
    getElementById: id => ({'receipt-31': row, 'selected-receipt-actions': panel,
      'receipt-links': row, 'receipt-correction-heading': panel})[id],
  };
  vm.runInNewContext(source, {
    document, URLSearchParams, location,
    requestAnimationFrame: callback => frames.push(callback),
    window: { addEventListener: (name, callback) => callbacks.set(name, callback) },
  });
  callbacks.get('pageshow')({persisted});
  if (moveFocus) document.activeElement = {};
  if (followHistory) location.hash = '#receipt-32';
  frames.forEach(callback => callback());
  assert.equal(location.search, search);
  assert.equal(location.hash, followHistory ? '#receipt-32' : hash);
  return events;
}
test('receipt action focuses only the selected permitted control and never covers a posted result', () => {
  for (const op of ['refund','void']) {
    const query = '?receipt_action=' + op + '&correct_receipt=31';
    assert.deepEqual(landOnReceipt(query)[0], ['focus',op]);
    assert.deepEqual(landOnReceipt(query, {confirmed:true})[0], ['focus','settlement-result']);
  }
});
test('standalone Correct brings the choice heading into view without stealing focus', () => {
  const query = '?correct=1&return_to=patient%2F3%3Ftab%3Dfinances';
  assert.deepEqual(landOnReceipt(query, {standalone:true}), [['focus','actions'], ['scroll','actions','start']]);
  for (const option of ['moveFocus', 'persisted', 'followHistory']) {
    assert.deepEqual(landOnReceipt(query, {standalone:true, [option]:true}), []);
  }
});
assert.deepEqual(landOnReceipt('?correct_receipt=31'), [['focus','actions'], ['scroll','actions','start']]);
for (const query of ['', '?correct_receipt=32']) {
  assert.deepEqual(landOnReceipt(query), [['focus','row'], ['scroll','row','start']]);
}
const selected = '?correct_receipt=31&return_to=patient%2F3%3Ftab%3Dfinances';
for (const initial of ['row', 'result', 'body']) {
  test('Show the posted result when native focus starts on ' + initial, () => {
    assert.deepEqual(landOnReceipt(selected, { confirmed: true, initial }), [
      ['focus', 'settlement-result'], ['scroll', 'settlement-result', 'start'],
    ]);
  });
}
test('A confirmation does not override an explicit history row', () => {
  assert.deepEqual(landOnReceipt('?correct_receipt=32', { confirmed: true }), [['focus','row'], ['scroll','row','start']]);
});
test('Respect a history link followed before the queued frame', () => {
  assert.deepEqual(landOnReceipt(selected, { confirmed: true, followHistory: true }), []);
});
for (const confirmed of [false, true]) {
  assert.deepEqual(landOnReceipt(selected, { confirmed, moveFocus: true }), [], 'Keep focus if the user moved on');
  assert.deepEqual(landOnReceipt(selected, { confirmed, persisted: true }), [], 'Preserve a restored tab');
}
console.log('FinancePaymentEntryTest: permitted entry opens once; missing/disabled controls and unrelated fragments do not open.');

test('editing a reviewed credit invalidates confirmation, exact recovery stays read-only', () => {
  const script = fs.readFileSync(require('node:path').join(__dirname, '../../app/Views/patient/credit.php'), 'utf8')
    .split('<script>')[1].split('</script>')[0];
  for (const retry of [false, true]) {
    const form = new EventTarget();
    const preview = {closest: () => form, hidden:false};
    const button = {value:'1', dataset:{reviewLabel:'review'}};
    const changed = {hidden:true}, suggest = {hidden:true};
    form.querySelector = key => ({'input[readonly]':retry, '[data-review-label]':button,
      '[data-credit-changed]':changed, '[data-suggest]':suggest})[key];
    vm.runInNewContext(script, {document:{querySelector: () => preview}});
    form.dispatchEvent(new Event('input'));
    assert.equal(button.value, retry ? '1' : '0');
    assert.equal(preview.hidden, !retry);
    assert.equal(changed.hidden, retry);
    assert.equal(suggest.hidden, retry);
  }
});
