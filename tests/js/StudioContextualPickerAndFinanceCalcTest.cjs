'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

// Method defaults follow the current selection until an operator chooses an account.
for (const editing of [false,true]) {
  const field = value => Object.assign(new EventTarget(), {value});
  const method = field('cash'), status = field('partial'), account = field('');
  const wrapper = {};
  method.closest = selector => selector === '.form-field' ? wrapper : null;
  const inputs = {'select[name=payment_status]':status, '#expenseLiquidityAccount':account,
    '#expenseLiquidityAccountField':{}, '[data-expense-paid-amount]':{}};
  const form = Object.assign(new EventTarget(), {dataset:{}, hasAttribute:key=>editing && key==='data-expense-edit',
    elements:{payment_method:method,liquidity_account:account,amount_paid:field('40'),paid_date:field('')}, querySelector:key=>inputs[key]});
  const source = {classList:{remove() {}}}, warning = {}, checkSource = {};
  account.closest = () => source;
  const hints = {
    dataset:{expenseFunding:JSON.stringify({cash:'safe_cash',bank_transfer:'bank',card:'bank',check:'bank'})},
    closest:()=>form, querySelector:key=>key==='[data-check-source]' ? checkSource : warning
  };
  const document = {querySelectorAll:key=>key==='[data-expense-funding]' ? [hints] : [], querySelector:key=>key==='[data-studio-finance-entry]'?form:key==='#finance-entry-labels'?{textContent:'{}'}:null};
  vm.runInNewContext(fs.readFileSync(path.join(root,'public/assets/js/studio-finance-entry.js'),'utf8'),{window:{},document});
  function select(input,value,expected) {
    input.value=value;
    input.dispatchEvent(new Event('change'));
    assert.equal(account.value, expected);
  }
  assert.equal(account.value,'safe_cash');
  select(method,'bank_transfer','bank');
  select(method,'cash','safe_cash');
  select(method,'card','bank');
  select(account,'undeposited_checks','undeposited_checks');
  assert.equal(warning.hidden,false);
  select(method,'check','undeposited_checks');
  assert.equal(warning.hidden,true);
  assert.equal(checkSource.hidden,false);
  select(account,'','bank');
  select(status,'pending','');
  assert.equal(wrapper.hidden,true);
  assert.equal(method.disabled,true);
  assert.equal(method.required,false);
  for (const state of ['partial','paid']) {
    select(status,state,'bank');
    assert.equal(wrapper.hidden,false);
    assert.equal(method.disabled,false);
    assert.equal(method.required,true);
    assert.equal(method.value,'check');
  }
}

// The supplier's canonical name wins only for a linked bill.
{
  const supplier = new EventTarget();
  const category = new EventTarget();
  const employee = new EventTarget();
  const manual = {};
  const payee = { value: 'Manual vendor', dataset: {}, closest: s => s === '.form-field' ? manual : null };
  category.value = 'rent';
  supplier.value = '7';
  supplier.selectedOptions = [{ textContent: 'Clinic supplies' }];
  const form = Object.assign(new EventTarget(), {
    dataset: {},
    elements: { supplier_id: supplier, expense_category: category, counterparty_name: payee, employee_id: employee },
    querySelector: key => key === '[data-employee-selection]' ? {} : null,
    hasAttribute: () => false,
  });
  const document = { querySelectorAll: () => [], querySelector: key => key === '[data-studio-finance-entry]' ? form :
    key === '#finance-entry-labels' ? { textContent: '{}' } : null };
  vm.runInNewContext(fs.readFileSync(path.join(root, 'public/assets/js/studio-finance-entry.js'), 'utf8'), { window: {}, document });
  assert.equal(payee.value, 'Clinic supplies');
  assert.equal(payee.readOnly, true);
  supplier.value = '';
  supplier.dispatchEvent(new Event('change'));
  assert.equal(payee.value, 'Manual vendor');
  assert.equal(payee.readOnly, false);
  category.value = 'salaries';
  employee.value = '15';
  category.dispatchEvent(new Event('change'));
  assert.equal(supplier.disabled, true);
  assert.equal(payee.disabled, true);
  assert.equal(manual.hidden,true);
  employee.value = '';
  employee.dispatchEvent(new Event('change'));
  assert.equal(payee.required, true);
  assert.equal(manual.hidden,false);
  assert.equal(payee.value,'Manual vendor');
}

class MockClassList {
  constructor() { this.set = new Set(); }
  add(...names) { names.forEach(n => this.set.add(n)); }
  remove(...names) { names.forEach(n => this.set.delete(n)); }
  toggle(name, force) {
    const active = force === undefined ? !this.set.has(name) : Boolean(force);
    if (active) this.set.add(name);
    else this.set.delete(name);
    return active;
  }
  contains(name) { return this.set.has(name); }
}

class MockNode {
  constructor(tag = 'div', attrs = {}) {
    this.tagName = tag.toUpperCase();
    this.children = [];
    this.listeners = {};
    this.attrs = {};
    this.dataset = {};
    this.style = {};
    this.classList = new MockClassList();
    this.hidden = false;
    this.disabled = false;
    this.readOnly = false;
    this.required = false;
    this.checked = false;
    this.value = '';
    this.textContent = '';
    this.isConnected = true;
    this.options = [];
    for (const [k, v] of Object.entries(attrs)) {
      if (k === 'id' || k === 'name' || k === 'type' || k === 'value' || k === 'checked' || k === 'required') {
        this[k] = v;
      }
      this.setAttribute(k, v === true ? '' : String(v));
    }
  }
  getAttribute(k) { return Object.hasOwn(this.attrs, k) ? this.attrs[k] : null; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  hasAttribute(k) { return Object.hasOwn(this.attrs, k); }
  removeAttribute(k) { delete this.attrs[k]; }
  toggleAttribute(k, force = !this.hasAttribute(k)) {
    if (force) this.setAttribute(k, '');
    else this.removeAttribute(k);
    return force;
  }
  addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
  removeEventListener(type, fn) { this.listeners[type] = (this.listeners[type] || []).filter(f => f !== fn); }
  dispatchEvent(ev) {
    ev.target = ev.target || this;
    ev.currentTarget = this;
    for (const fn of this.listeners[ev.type] || []) fn(ev);
    if (ev.bubbles && this.parentElement) this.parentElement.dispatchEvent(ev);
  }
  fire(type, extra = {}) {
    const ev = {
      type,
      bubbles: true,
      defaultPrevented: false,
      preventDefault() { this.defaultPrevented = true; },
      stopPropagation() { this.stopped = true; },
      ...extra,
    };
    this.dispatchEvent(ev);
    return ev;
  }
  append(...nodes) {
    for (const node of nodes) {
      if (typeof node === 'object' && node) {
        node.parentElement = this;
        this.children.push(node);
      }
    }
  }
  replaceChildren(...nodes) { this.children = []; this.append(...nodes); }
  before(node) {
    if (!this.parentElement) return;
    const idx = this.parentElement.children.indexOf(this);
    if (idx >= 0) {
      node.parentElement = this.parentElement;
      this.parentElement.children.splice(idx, 0, node);
    }
  }
  after(node) {
    if (!this.parentElement) return;
    const idx = this.parentElement.children.indexOf(this);
    if (idx >= 0) {
      node.parentElement = this.parentElement;
      this.parentElement.children.splice(idx + 1, 0, node);
    }
  }
  remove() {
    if (!this.parentElement) return;
    const idx = this.parentElement.children.indexOf(this);
    if (idx >= 0) this.parentElement.children.splice(idx, 1);
  }
  contains(node) {
    return node === this || this.children.some(c => typeof c.contains === 'function' && c.contains(node));
  }
  _matches(sel) {
    return sel.split(',').some(part => {
      const s = part.trim();
      if (!s) return false;
      if (['fieldset','label','bdi'].includes(s)) return this.tagName === s.toUpperCase();
      if (s === 'output bdi') return this.tagName === 'BDI' && this.parentElement?.tagName === 'OUTPUT';
      if (s === '[type="checkbox"]') return this.type === 'checkbox';
      if (s === '[role="status"]') return this.getAttribute('role') === 'status';
      if (s.startsWith('[name="initial_credit[')) return s === '[name="' + this.name + '"]';
      if (s === 'form' || s === 'p' || s === 'ul' || s === 'a' || s === 'button' || s === 'input' || s === 'select' || s === 'textarea' || s === 'dialog') return this.tagName === s.toUpperCase();
      if (s.startsWith('#')) return this.id === s.slice(1);
      if (s.startsWith('.')) return this.classList.contains(s.slice(1));
      if (s === '[data-invoice-label]') return this.hasAttribute('data-invoice-label');
      if (s === '[data-finance-calc]') return this.hasAttribute('data-finance-calc');
      if (s === '[data-clinical-charge-picker]') return this.hasAttribute('data-clinical-charge-picker');
      if (s === '[data-clinical-charge-total]') return this.hasAttribute('data-clinical-charge-total');
      if (s === '[data-clinical-charge-line]') return this.hasAttribute('data-clinical-charge-line');
      if (s === '[data-finance-converted]') return this.hasAttribute('data-finance-converted');
      if (s === '[data-finance-total]') return this.hasAttribute('data-finance-total');
      if (s === '[data-studio-create-dialog]') return this.hasAttribute('data-studio-create-dialog');
      if (s === '[data-studio-patient-picker]') return this.hasAttribute('data-studio-patient-picker');
      if (s === '[data-studio-local-picker]') return this.hasAttribute('data-studio-local-picker');
      if (s === '[data-booking-create-open]') return this.hasAttribute('data-booking-create-open');
      if (s === '[data-patient-create-open]') return this.hasAttribute('data-patient-create-open');
      if (s === '[data-create-feedback]') return this.hasAttribute('data-create-feedback');
      if (s === '[data-create-discard]') return this.hasAttribute('data-create-discard');
      if (s === '[data-create-success]') return this.hasAttribute('data-create-success');
      if (s === '[data-create-reconcile]') return this.hasAttribute('data-create-reconcile');
      if (s === '[data-intake-instructions]') return this.hasAttribute('data-intake-instructions');
      if (s === '[data-intake-keep]') return this.hasAttribute('data-intake-keep');
      if (s === '[data-intake-discard]') return this.hasAttribute('data-intake-discard');
      if (s === '[data-intake-another]') return this.hasAttribute('data-intake-another');
      if (s === '[data-intake-close]') return this.hasAttribute('data-intake-close');
      if (s === 'footer>a') return this.tagName === 'A' && this.parentElement?.tagName === 'FOOTER';
      if (s === 'button[type=submit]') return this.tagName === 'BUTTON' && this.type === 'submit';
      if (s === 'input:not([type=hidden])') return this.tagName === 'INPUT' && this.type !== 'hidden';
      if (s === 'input:not([type=hidden]):not([disabled])') return this.tagName === 'INPUT' && this.type !== 'hidden' && !this.disabled;
      if (s === 'select:not([disabled])') return this.tagName === 'SELECT' && !this.disabled;
      if (s === 'textarea:not([disabled])') return this.tagName === 'TEXTAREA' && !this.disabled;
      if (s === '[name="discount_mode"]') return this.name === 'discount_mode';
      if (s === '[name="transaction_type"]') return this.name === 'transaction_type';
      if (s === '[name="source_modal"]') return this.name === 'source_modal';
      if (s === '[name="service_type"]') return this.name === 'service_type';
      if (s === '[name="service_details"]') return this.name === 'service_details';
      if (s === '[name="transaction_type"][type="hidden"]') return this.name === 'transaction_type' && this.type === 'hidden';
      const attrMatch = s.match(/^\[([a-zA-Z0-9_-]+)\]$/);
      if (attrMatch) return this.hasAttribute(attrMatch[1]);
      return false;
    });
  }
  matches(sel) { return this._matches(sel); }
  closest(sel) {
    if (this._matches(sel)) return this;
    return this.parentElement?.closest(sel) || null;
  }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  querySelectorAll(sel) {
    const out = [];
    const walk = (node) => {
      for (const child of node.children) {
        if (child._matches(sel)) out.push(child);
        walk(child);
      }
    };
    walk(this);
    return out;
  }
  focus() {
    if (this.owner && this.owner.activeElement !== this) {
      this.owner.activeElement = this;
      this.fire('focus', { bubbles: false });
    }
  }
  select() { this.selectionWasHighlighted = true; }
  setCustomValidity(msg) { this.validation = msg; }
  scrollIntoView() {}
  getBoundingClientRect() { return { top: 200, bottom: 244, left: 24, right: 356, width: 332 }; }
  showModal() { this.open = true; }
  close() { this.open = false; this.fire('close', { bubbles: false }); }
  reset() {}
}

// 1. Regression test for public/assets/js/finance-calc.js preselected charge preservation
{
  const financeCalcSource = fs.readFileSync(path.join(root, 'public/assets/js/finance-calc.js'), 'utf8');

  function runFinanceCalc(initialType, credit = null) {
    const doc = new MockNode('document');
    doc.readyState = 'complete';
    const form = new MockNode('form', { 'data-finance-calc': '', 'data-base-currency': 'ILS' });
    const typeSelect = new MockNode('select', { name: 'transaction_type' });
    typeSelect.value = initialType;
    const amount = new MockNode('input', { id: 'amountOriginal', name: 'amount_original' });
    const currency = new MockNode('select', { id: 'currencySelect', name: 'currency' });
    currency.value = 'ILS';
    currency.options = [{ value: 'ILS' }, { value: 'USD' }];
    const rate = new MockNode('input', { id: 'exchangeRate', name: 'exchange_rate' });
    rate.value = '1';
    const discount = new MockNode('input', {id:'discountAmount', name:'discount_amount', type:'number'});
    discount.setSelectionRange = () => {};
    discount.setCustomValidity = message => { discount.validationMessage = message; };
    const mode = new MockNode('select', {name:'discount_mode'});
    mode.value = 'amount';
    mode.dataset.lineDiscount = 'Existing discount';
    mode.dataset.invalid = 'Invalid discount';
    if (initialType === 'invoice') form.append(discount, mode);
    const tax = new MockNode('input', { id: 'taxPercentage', name: 'tax_percentage' });
    const converted = new MockNode('input', { id: 'amountConverted', 'data-finance-converted': '' });
    const total = new MockNode('input', { id: 'totalAmountLive', 'data-finance-total': '' });
    const serviceType = new MockNode('select', { name: 'service_type' });
    const serviceDetails = new MockNode('textarea', { name: 'service_details' });

    if (initialType === 'expense') {
      amount.readOnly = true;
      amount.value = '82.35';
      serviceDetails.value = 'Booked details';
    }
    const chargePicker = new MockNode('section', { 'data-clinical-charge-picker': '' });
    const chargeTotal = new MockNode('span', { 'data-clinical-charge-total': '' });
    const checkbox = new MockNode('input', {
      type: 'checkbox',
      name: 'clinical_charge_line_ids[]',
      value: '1',
      'data-clinical-charge-line': '',
      checked: true,
    });
    checkbox.checked = true;
    checkbox.setCustomValidity = message => { checkbox.validationMessage = message; };
    checkbox.dataset = { amount: '120.00', currency: 'ILS', label: 'Composite Filling' };
    const source = new MockNode('input', { name: 'source_modal', value: 'patientChargeDrawer' });
    chargePicker.dataset.currencyError = 'Selection required';
    amount.setCustomValidity = message => { amount.validationMessage = message; };
    chargePicker.append(chargeTotal, checkbox, source);

    const receive = new MockNode('input', {'data-initial-receipt':'',type:'checkbox'});
    const paid = new MockNode('input', {'data-initial-payment-amount':'',type:'number'});
    paid.setSelectionRange = () => {};
    paid.setCustomValidity = value => { paid.validationMessage = value; };
    const balance = new MockNode('output', {'data-checkout-balance':''});
    balance.dataset.error = 'Excess';
    const section = new MockNode('fieldset', {'data-initial-receipt-section':''});
    section.append(receive, paid, balance, new MockNode('bdi', {'data-receipt-unit':''}));
    if (credit) {
      const node = (tag, attrs) => new MockNode(tag, attrs);
      const offer = node('div', {'data-credit-offer':''});
      offer.dataset = {creditOffer:'/finance/checkout-credit', draft:JSON.stringify(credit.draft || {}), error:'Excess'};
      const label = node('label'), output = node('output');
      const toggle = node('input', {'data-use-credit':'',type:'checkbox'});
      const panel = node('fieldset'), rows = node('div', {'data-credit-rows':''});
      const confirm = node('input', {type:'checkbox'});
      label.append(toggle, node('bdi'));
      output.append(node('bdi'), node('bdi'));
      panel.append(rows, output, confirm, node('p', {'data-credit-limit':''}),
        node('input', {name:'initial_credit[total]'}), node('input', {name:'initial_credit[used]'}));
      offer.append(node('span', {role:'status'}), node('button'), label, panel);
      section.append(offer);
      form.elements = {transaction_type:typeSelect, patient_id:node('select', {value:'8'})};
      doc.createElement = node;
      const submit = node('button', {'data-invoice-label':''});
      submit.dataset.invoiceLabel = 'Issue invoice';
      offer.dataset.submit = 'Use credit';
      form.append(submit);
      Object.assign(credit, {toggle, panel, rows, confirm, output, submit});
    }
    form.append(typeSelect, amount, currency, rate, tax, converted, total, serviceType, serviceDetails, chargePicker, section);
    doc.append(form);

    const timers = [];
    const window = {};
    vm.runInNewContext(financeCalcSource, {
      fetch:credit?.fetch,
      document: doc,
      window,
      CustomEvent: class { constructor(type) { this.type = type; } },
      Event: class { constructor(type, opts = {}) { this.type = type; this.bubbles = !!opts.bubbles; } },
      setTimeout: (fn) => { timers.push(fn); return timers.length; },
    });
    while (timers.length) timers.shift()();

    return { receive, paid, balance, receipt: window.financeReceiptPreview, discount, mode, source, form, typeSelect, amount, currency, rate, tax, total, serviceType, serviceDetails, chargePicker, chargeTotal, checkbox };
  }

  (async () => {
    const requests = [];
    const credit = {fetch:async url => {
      requests.push(url);
      return {ok:true, json:async () => ({unit:'ILS', rows:[{id:7,free:5000,revision:'a'},{id:9,free:9000,revision:'b'}]})};
    }};
    const form = runFinanceCalc('invoice', credit);
    await new Promise(resolve => setImmediate(resolve));
    const {toggle, panel, rows, confirm, output} = credit;
    assert.equal(panel.disabled, true);
    toggle.checked = true;
    toggle.fire('change');
    const [first, second] = rows.children.map(field => field.querySelector('input'));
    assert.equal(panel.disabled, false);
    assert.deepEqual([first.value, second.value], ['50.00','70.00']);
    assert.equal(output.children[1].textContent, '0.00 ILS');
    confirm.checked = true;
    first.value = '10.50';
    first.fire('input');
    assert.equal(confirm.checked, false);
    assert.equal(output.children[1].textContent, '39.50 ILS');
    assert.equal(form.form.dataset.appliedCredit, '80.50');
    const patient = form.form.elements.patient_id;
    confirm.checked = true;
    patient.value = '';
    patient.fire('patientselection');
    assert.equal(panel.disabled, true);
    assert.equal(form.form.dataset.appliedCredit, '');
    patient.value = '8';
    patient.fire('patientselection');
    assert.equal(toggle.checked, true);
    assert.equal(panel.disabled, false);
    assert.equal(confirm.checked, true);
    assert.deepEqual([first.value, second.value], ['10.50','70.00']);
    assert.deepEqual(requests, ['/finance/checkout-credit/8']);
    first.value = '40.00';
    second.value = '80.01';
    second.fire('input');
    assert.equal(second.validation, 'Excess');
    assert.equal(form.form.dataset.appliedCredit, '');
    second.value = '80.00';
    second.fire('input');
    assert.equal(second.validation, '');
    first.value = '50.01';
    first.fire('input');
    assert.equal(first.validation, 'Excess');
    form.receive.checked = true;
    form.receive.fire('change');
    assert.equal(panel.disabled, true);
    assert.equal(toggle.checked, false);
    toggle.checked = true;
    toggle.fire('change');
    assert.equal(form.receive.checked, false);
    assert.equal(form.paid.disabled, true);
    patient.value = '10';
    patient.fire('change');
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(toggle.checked, false);
    assert.equal(rows.children[0].querySelector('input').value, '');
    assert.deepEqual(requests, ['/finance/checkout-credit/8','/finance/checkout-credit/10']);
    toggle.checked = true;
    toggle.fire('change');
    confirm.checked = true;
    assert.equal(credit.submit.textContent, 'Use credit');
    patient.value = '';
    patient.fire('change');
    assert.equal(credit.submit.textContent, 'Issue invoice');
    assert.equal(toggle.checked, false);
    assert.equal(confirm.checked, false);
    assert.equal(rows.children.length, 0);
    assert.equal(form.form.dataset.appliedCredit, '');
    patient.value = '10';
    patient.fire('change');
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(requests.slice(1), ['/finance/checkout-credit/10','/finance/checkout-credit/10']);
    assert.equal(rows.children[0].querySelector('input').value, '');
    const stale = {fetch:credit.fetch, draft:{7:{revision:'a',amount:'4.00'}, 9:{revision:'old',amount:'12.00'}}};
    runFinanceCalc('invoice', stale);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(stale.toggle.checked, false);
    assert.equal(stale.panel.disabled, true);
    form.typeSelect.value = 'payment';
    form.typeSelect.fire('change');
    assert.equal(panel.disabled, true);
    assert.equal(rows.children.length, 0);
  })().catch(error => { console.error(error); process.exitCode = 1; });

  const checkout = runFinanceCalc('invoice');
  assert.equal(checkout.paid.disabled, true);
  checkout.receive.checked = true;
  checkout.receive.fire('change');
  checkout.paid.value = '٧٥٫٠٠';
  checkout.paid.fire('input');
  assert.equal(checkout.paid.value, '75.00');
  assert.match(checkout.balance.textContent, /45\.00 ILS/);
  checkout.paid.value = '121';
  checkout.paid.fire('input');
  assert.equal(checkout.paid.validationMessage, 'Excess');
  checkout.receive.checked = false;
  checkout.receive.fire('change');
  assert.equal(checkout.paid.validationMessage, '');
  const quote = runFinanceCalc('invoice');
  quote.discount.value = '5';
  quote.mode.value = 'percent';
  quote.mode.fire('change');
  assert.equal(quote.discount.value, '');
  quote.discount.value = '١٢٫٥٠';
  quote.tax.value = '10';
  quote.discount.fire('input');
  assert.equal(quote.total.value, '115.50');
  quote.typeSelect.value = 'payment';
  quote.typeSelect.fire('change');
  assert.equal(quote.discount.value, '');
  quote.typeSelect.value = 'invoice';
  quote.typeSelect.fire('change');
  assert.equal(quote.mode.value, 'percent');
  assert.equal(quote.discount.value, '12.50');
  quote.discount.value = '100.01';
  quote.discount.fire('input');
  assert.equal(quote.total.value, '');
  assert.equal(quote.discount.validationMessage, 'Invalid discount');
  quote.mode.value = 'amount';
  quote.mode.fire('change');
  assert.equal(quote.discount.value, '5');
  assert.equal(quote.total.value, '126.50');
  quote.checkbox.dataset.discounted = '1';
  quote.checkbox.fire('change');
  assert.equal(quote.total.value, '');
  assert.equal(quote.discount.validationMessage, 'Existing discount');
  quote.discount.value = '';
  quote.discount.fire('input');
  assert.equal(quote.total.value, '132.00');

  const bill = runFinanceCalc('expense');
  assert.equal(bill.receipt('1', '1.005'), '');
  assert.equal(bill.receipt('10000', '3.123456'), '');
  assert.equal(bill.receipt('1', '0'), '');
  assert.equal(bill.receipt('1', '1000000'), '1000000.00');
  bill.currency.value = 'USD';
  for (const [amount, rate, tax, expected] of [
    ['1.00', '1.005', '0', ''],
    ['1.005', '1', '0', ''],
    ['100.00', '3.46', '0', '346.00'],
    ['1.04', '3.6', '10', '4.11'],
    ['25000', '3.0000004', '0', ''],
    ['0.05', '1', '10', '0.06'],
    ['90909090.90', '1', '10', '99999999.99'],
    ['90909090.91', '1', '10', ''],
    ['10000000000', '0.009999', '0', ''],
    ['1', '1000000', '0', ''],
    ['1', '0', '0', ''],
    ['-1', '1', '0', ''],
    ['1', '1', '100.001', ''],
  ]) {
    bill.amount.value = amount;
    bill.rate.value = rate;
    bill.tax.value = tax;
    bill.amount.fire('input');
    assert.equal(bill.total.value, expected);
  }
  bill.rate.value = '3.6';
  bill.currency.value = 'ILS';
  bill.currency.fire('change');
  assert.equal(bill.rate.value, '1.00');

  const foreign = runFinanceCalc('');
  foreign.checkbox.dataset.currency = 'USD';
  foreign.typeSelect.value = 'invoice';
  foreign.typeSelect.fire('change');
  assert.equal(foreign.currency.value, 'USD');
  assert.equal(foreign.rate.required, true);
  assert.equal(foreign.rate.value, '');
  assert.equal(foreign.total.value, '');
  foreign.rate.value = '3.60';
  foreign.rate.fire('input');
  assert.equal(foreign.total.value, '432.00');

  assert.equal(foreign.currency.options[0].disabled, true);
  foreign.currency.value = 'ILS';
  foreign.currency.fire('change');
  assert.equal(foreign.currency.value, 'USD');
  assert.equal(foreign.rate.value, '3.60');
  assert.equal(foreign.total.value, '432.00');
  foreign.checkbox.checked = false;
  foreign.checkbox.fire('change');
  assert.equal(foreign.source.value, 'patientChargeDrawer_reselect');
  assert.equal(foreign.amount.validationMessage, 'Selection required');
  foreign.typeSelect.value = 'payment';
  foreign.typeSelect.fire('change');
  assert.equal(foreign.amount.validationMessage, '');
  foreign.typeSelect.value = 'invoice';
  foreign.typeSelect.fire('change');
  assert.equal(foreign.amount.validationMessage, 'Selection required');
  assert.equal(foreign.currency.options[0].disabled, false);
  foreign.currency.value = 'ILS';
  foreign.currency.fire('change');
  assert.equal(foreign.rate.value, '1.00');

  const edit = runFinanceCalc('payment');
  Object.assign(edit.form.dataset, { bookedCurrency: 'USD', bookedRate: '', bookedOriginal: '100',
    bookedAmount: '345.68', bookedTotal: '345.68', bookedTax: '0', bookedDiscount: '0' });
  const switchTo = code => { edit.currency.value = code; edit.currency.fire('change'); };
  edit.amount.value = '100';
  switchTo('USD');
  switchTo('ILS');
  switchTo('USD');
  assert.equal(edit.rate.value, '');
  assert.equal(edit.total.value, '345.68');
  edit.amount.value = edit.amount.defaultValue = '110';
  edit.amount.fire('input');
  assert.equal(edit.rate.required, true);
  assert.equal(edit.total.value, '');
  edit.rate.value = '3.62';
  switchTo('ILS');
  switchTo('USD');
  assert.equal(edit.total.value, '398.20');
  Object.assign(edit.form.dataset, { bookedCurrency: 'ILS', bookedRate: '1.00', bookedOriginal: '17.15',
    bookedAmount: '17.15', bookedTotal: '18.86', bookedTax: '10' });
  edit.amount.value = '17.15';
  edit.tax.value = '10';
  switchTo('ILS');
  assert.equal(edit.total.value, '18.86');

  edit.form.dataset.bookedRate = '';
  switchTo('ILS');
  assert.equal(edit.rate.value, '');
  assert.equal(edit.total.value, '18.86');

  const legacy = runFinanceCalc('expense');
  assert.equal(legacy.amount.value, '82.35');
  assert.equal(legacy.amount.readOnly, true);
  assert.equal(legacy.serviceDetails.value, 'Booked details');

  // Starting blank must preserve checked state (via disabled) so selecting Invoice restores 120.00
  const blank = runFinanceCalc('');
  assert.equal(blank.chargePicker.classList.contains('hidden'), true);
  assert.equal(blank.checkbox.disabled, true);
  assert.equal(blank.checkbox.checked, true, 'Blank initial transaction_type must not wipe checked charge line');
  assert.equal(blank.total.value, '0.00');
  assert.equal(blank.amount.readOnly, false);

  blank.typeSelect.value = 'invoice';
  blank.typeSelect.fire('change');
  assert.equal(blank.chargePicker.classList.contains('hidden'), false);
  assert.equal(blank.checkbox.disabled, false);
  assert.equal(blank.checkbox.checked, true);
  assert.equal(blank.chargeTotal.textContent, 'ILS 120.00');
  assert.equal(blank.amount.value, '120.00');
  assert.equal(blank.amount.readOnly, true);
  assert.equal(blank.serviceType.value, 'treatment');
  assert.equal(blank.serviceDetails.value, 'Composite Filling');
  assert.equal(blank.total.value, '120.00');

  // Starting directly in invoice mode pre-populates 120.00 and survives temporary payment switch
  const direct = runFinanceCalc('invoice');
  assert.equal(direct.chargePicker.classList.contains('hidden'), false);
  assert.equal(direct.checkbox.disabled, false);
  assert.equal(direct.checkbox.checked, true);
  assert.equal(direct.amount.value, '120.00');
  assert.equal(direct.total.value, '120.00');

  direct.typeSelect.value = 'payment';
  direct.typeSelect.fire('change');
  assert.equal(direct.chargePicker.classList.contains('hidden'), true);
  assert.equal(direct.checkbox.disabled, true);
  assert.equal(direct.checkbox.checked, true);
  assert.equal(direct.amount.readOnly, false);

  direct.typeSelect.value = 'invoice';
  direct.typeSelect.fire('change');
  assert.equal(direct.chargePicker.classList.contains('hidden'), false);
  assert.equal(direct.checkbox.disabled, false);
  assert.equal(direct.amount.value, '120.00');
  assert.equal(direct.total.value, '120.00');
}

// The real picker clears its submitted value during a search, and silently restores it on Escape.
for (const [dir, selected, replacement] of [['ltr', 'Amal', 'Salma'], ['rtl', 'أمل', 'سلمى']]) {
  const doc = new MockNode('document');
  doc.documentElement = { dir };
  doc.createElement = tag => new MockNode(tag);
  doc.createElementNS = (_, tag) => doc.createElement(tag);
  doc.getElementById = () => null;
  const form = new MockNode('form', { 'data-finance-calc': '' });
  const type = new MockNode('select', { name: 'transaction_type', value: 'payment' });
  const patient = new MockNode('select', { id: 'patientSelect', name: 'patient_id', 'data-studio-patient-picker': '', value: '263' });
  patient.form = form;
  patient.options = [{ value: '', textContent: '' }, { value: '263', textContent: selected }, { value: '264', textContent: replacement }];
  Object.defineProperty(patient, 'selectedOptions', { get: () => patient.options.filter(o => o.value === patient.value) });
  const help = new MockNode('p', { 'data-payment-only': '' });
  const link = new MockNode('a', { 'data-patient-statement': '' });
  link.href = 'https://example.test/finance/statements?kind=patient&account=263';
  help.append(link);
  form.append(help, patient, type);
  const dialog = new MockNode('dialog', { 'data-native-create-dialog': '' });
  const full = new MockNode('a', { 'data-native-fullpage': '' });
  full.href = 'https://example.test/finance/create?transaction_type=payment';
  dialog.append(form, full);
  doc.append(dialog);
  const timers = [];
  const sandbox = {
    document: doc, URL, queueMicrotask,
    window: { addEventListener() {}, visualViewport: { width: 390, height: 760, addEventListener() {} } },
    Event: class { constructor(type, opts = {}) { this.type = type; this.bubbles = !!opts.bubbles; } },
    setTimeout: (fn, ms) => { if (!ms) timers.push(fn); },
    clearTimeout() {},
  };
  for (const script of ['finance-calc.js', 'studio-patient-picker.js']) {
    vm.runInNewContext(fs.readFileSync(path.join(root, 'public/assets/js', script), 'utf8'), sandbox);
  }
  const check = (id) => {
    while (timers.length) timers.shift()();
    assert.equal(link.href, 'https://example.test/finance/statements?kind=patient&task=receive' + (id ? '&account=' + id : ''), dir);
    assert.equal(full.href, 'https://example.test/finance/create?transaction_type=payment' + (id ? '&patient_id=' + id : ''), dir);
  };
  const [search, clear] = patient.parentElement.children;
  check('263');
  search.value = replacement;
  search.fire('input');
  assert.equal(patient.value, '');
  check('');
  search.fire('keydown', { key: 'Escape' });
  assert.equal(patient.value, '263');
  check('263');
  patient.value = '264';
  patient.fire('change');
  check('264');
  clear.fire('click');
  check('');
  type.value = 'invoice';
  type.fire('change');
  assert.equal(help.hidden, true);
  type.value = 'payment';
  type.fire('change');
  assert.equal(help.hidden, false);
}

// 2. Regression test for studio-create-dialog autofocus + studio-patient-picker remote/local separation
{
  const dialogSource = fs.readFileSync(path.join(root, 'public/assets/js/studio-create-dialog.js'), 'utf8');
  const pickerSource = fs.readFileSync(path.join(root, 'public/assets/js/studio-patient-picker.js'), 'utf8');

  for (const preselectedPatient of ['', '263']) {
    const doc = new MockNode('document');
    doc.documentElement = { dir: 'rtl' };
    doc.createElement = (tag) => { const n = new MockNode(tag); n.owner = doc; return n; };
    doc.createElementNS = (_ns, tag) => doc.createElement(tag);
    doc.getElementById = () => null;

    const trigger = new MockNode('a', { 'data-booking-create-open': '' });
    const dialog = new MockNode('dialog', { id: 'booking-create-dialog', 'data-studio-create-dialog': '' });
    dialog.dataset = { createKind: 'appointment', recordBase: 'https://example.test/appointment/', returnContext: 'dashboard' };
    const form = new MockNode('form');
    const feedback = new MockNode('div', { 'data-create-feedback': '' });
    const feedbackP = new MockNode('p');
    const feedbackUl = new MockNode('ul');
    const reconcile = new MockNode('a', { 'data-create-reconcile': '' });
    feedback.append(feedbackP, feedbackUl, reconcile);
    const discard = new MockNode('section', { 'data-create-discard': '' });
    discard.hidden = true;
    discard.append(new MockNode('button', { 'data-intake-keep': '' }), new MockNode('button', { 'data-intake-discard': '' }));
    const success = new MockNode('section', { 'data-create-success': '' });
    success.hidden = true;
    const footer = new MockNode('footer');
    footer.append(new MockNode('a'));

    const patientSelect = new MockNode('select', { id: 'patientSelect', name: 'patient_id', 'data-studio-patient-picker': '', required: true });
    patientSelect.dataset = { url: 'https://example.test/api/search/patients', placeholder: 'ابحث عن المريض' };
    patientSelect.labels = [{ textContent: 'المريض *' }];
    const pEmpty = new MockNode('option', { value: '' });
    pEmpty.textContent = 'اختر المريض';
    const pSelected = new MockNode('option', { value: '263' });
    pSelected.textContent = 'Amal QA · 0599000001';
    patientSelect.options = [pEmpty, pSelected];
    patientSelect.value = preselectedPatient;
    Object.defineProperty(patientSelect, 'selectedOptions', {
      get() { return patientSelect.options.filter(o => o.value === patientSelect.value); },
    });

    const doctorSelect = new MockNode('select', { id: 'providerSelect', name: 'provider_user_id', 'data-studio-local-picker': '', required: true });
    doctorSelect.dataset = { placeholder: 'ابحث باسم الطبيب' };
    doctorSelect.labels = [{ textContent: 'الطبيب *' }];
    const dEmpty = new MockNode('option', { value: '' });
    dEmpty.textContent = 'اختر الطبيب';
    const d1 = new MockNode('option', { value: '1010' });
    d1.textContent = '#1010 - Amal QA Nasser 01';
    doctorSelect.options = [dEmpty, d1];
    doctorSelect.value = '';
    Object.defineProperty(doctorSelect, 'selectedOptions', {
      get() { return doctorSelect.options.filter(o => o.value === doctorSelect.value); },
    });

    form.append(feedback, patientSelect, doctorSelect, footer);
    Object.defineProperty(form, 'elements', { get() { return form.querySelectorAll('input,select,textarea,button'); } });
    dialog.append(form, discard, success);
    dialog.append(new MockNode('button', { 'data-intake-another': '' }));
    doc.append(trigger, dialog);

    let fetchCount = 0;
    const timers = [];
    let lastDelay;
    const windowObj = {
      visualViewport: { width: 768, height: 900, addEventListener() {} },
      addEventListener() {},
    };

    const sandbox = {
      window: windowObj,
      document: doc,
      AbortController,
      queueMicrotask,
      URL,
      location: { origin: 'https://example.test' },
      setTimeout: (fn, delay) => { lastDelay = delay; timers.push(fn); return timers.length; },
      clearTimeout() {},
      Event: class { constructor(type, opts = {}) { this.type = type; this.bubbles = !!opts.bubbles; } },
      CustomEvent: class { constructor(type, opts = {}) { this.type = type; this.detail = opts.detail; } },
      fetch: () => {
        fetchCount++;
        return Promise.resolve({
          ok: true,
          status: 200,
          redirected: false,
          url: 'https://example.test/api/search/patients',
          json: async () => ({ results: [{ id: 263, text: 'Amal QA · 0599000001' }], pagination: { more: false } }),
        });
      },
    };
    vm.runInNewContext(pickerSource, sandbox);
    vm.runInNewContext(dialogSource, sandbox);

    const [patientSearch] = patientSelect.parentElement.children;
    const [doctorSearch] = doctorSelect.parentElement.children;
    patientSelect.form = form;
    doctorSelect.form = form;
    patientSearch.owner = doc;
    doctorSearch.owner = doc;

    // Open contextual booking dialog
    doc.fire('click', { button: 0, target: trigger });
    assert.equal(dialog.open, true);
    assert.equal(doc.activeElement, patientSearch, 'Initial focus lands on patient search input');
    assert.equal(patientSearch.getAttribute('aria-expanded'), 'false', 'Autofocus must not auto-open patient popup over doctor field');
    assert.equal(fetchCount, 0, 'Autofocus must not fire an unrequested patient lookup');

    // Keyboard ArrowDown on focused remote patient picker still opens search
    const arrowEv = patientSearch.fire('keydown', { key: 'ArrowDown' });
    assert.equal(arrowEv.defaultPrevented, true);
    assert.equal(patientSearch.getAttribute('aria-expanded'), 'true');
    assert.equal(fetchCount, 1);

    // Escape closes remote patient popup
    patientSearch.fire('keydown', { key: 'Escape' });
    assert.equal(patientSearch.getAttribute('aria-expanded'), 'false');

    // Short prefixes keep the longer debounce. A precise term still schedules just one read.
    patientSearch.value = 'أم';
    patientSearch.fire('input');
    assert.equal(lastDelay, 250);
    assert.equal(fetchCount, 1);
    timers.length = 0;
    patientSearch.value = 'Amal';
    patientSearch.fire('input');
    assert.equal(lastDelay, 160);
    assert.equal(fetchCount, 1);
    while (timers.length) timers.shift()();
    assert.equal(patientSearch.getAttribute('aria-expanded'), 'true');
    assert.equal(fetchCount, 2);

    // Manual click when closed opens remote search
    patientSearch.fire('keydown', { key: 'Escape' });
    assert.equal(patientSearch.getAttribute('aria-expanded'), 'false');
    patientSearch.fire('click');
    assert.equal(patientSearch.getAttribute('aria-expanded'), 'true');
    assert.equal(fetchCount, 3);

    // Local doctor picker still opens on manual focus and keeps cancellation behavior
    patientSearch.fire('keydown', { key: 'Escape' });
    doctorSearch.focus();
    assert.equal(doctorSearch.getAttribute('aria-expanded'), 'true');
  }
}

// 3. CSS touch-target regression check for tablet/mobile contextual doctor input
{
  const createDialogCss = fs.readFileSync(path.join(root, 'public/assets/css/studio-create-dialog.css'), 'utf8');
  const controlsCss = fs.readFileSync(path.join(root, 'public/assets/css/studio-controls.css'), 'utf8');

  assert.match(
    createDialogCss,
    /@media\(max-width:800px\)\{[^\n]*\.studio-create-dialog input:not\(\[type=checkbox\]\):not\(\[type=radio\]\):not\(\[type=hidden\]\),\.studio-create-dialog select,[^\n]*min-height:44px/,
    'studio-create-dialog.css must enforce 44px min-height for inputs/selects at <=800px'
  );
  assert.match(
    createDialogCss,
    /@media\(pointer:coarse\)\{[^\n]*\.studio-create-dialog input:not\(\[type=checkbox\]\):not\(\[type=radio\]\):not\(\[type=hidden\]\),\.studio-create-dialog select,[^\n]*min-height:44px/,
    'studio-create-dialog.css must enforce 44px min-height for inputs/selects on coarse pointers'
  );
  assert.match(
    controlsCss,
    /@media\(max-width:800px\),\(pointer:coarse\)\{[^\n]*\.studio \.studio-combobox>input\[role=combobox\]\{min-height:44px;font-size:max\(1rem,var\(--studio-font-16,1rem\)\)\}\.studio \.studio-combobox>\.patient-picker-clear\{inset-block:0;inset-inline-end:0\}/,
    'studio-controls.css must enforce 44px min-height on combobox input and flush 44px clear target at <=800px and coarse pointers'
  );
  const desktopClearOffsetIdx = controlsCss.indexOf('.studio .studio-combobox>.patient-picker-clear{position:absolute;inset-inline-end:3px;inset-block-start:3px}');
  const responsiveClearOffsetIdx = controlsCss.indexOf('.studio .studio-combobox>.patient-picker-clear{inset-block:0;inset-inline-end:0}');
  assert.ok(desktopClearOffsetIdx >= 0 && responsiveClearOffsetIdx > desktopClearOffsetIdx, 'Responsive clear-target offset must follow desktop offset so it is not overridden');
}

// 4. Studio booking modal reconciliation link binds validated submitted ISO date BEFORE request
(async () => {
  const dialogSource = fs.readFileSync(path.join(root, 'public/assets/js/studio-create-dialog.js'), 'utf8');

  function buildBookingModalHarness({ initialHref = 'https://example.test/appointments?date=2026-12-08', reconcileBase = 'https://example.test/appointments', kind = 'appointment', fetchImpl }) {
    const doc = new MockNode('document');
    doc.documentElement = { dir: 'ltr' };
    doc.createElement = (tag) => { const n = new MockNode(tag); n.owner = doc; return n; };
    const trigger = new MockNode('a', { [kind === 'patient' ? 'data-patient-create-open' : 'data-booking-create-open']: '' });
    const dialog = new MockNode('dialog', { id: kind === 'patient' ? 'patient-intake-dialog' : 'booking-create-dialog', 'data-studio-create-dialog': '' });
    dialog.dataset = {
      createKind: kind,
      recordBase: kind === 'patient' ? 'https://example.test/patient/' : 'https://example.test/appointment/',
      bookBase: 'https://example.test/appointment/create',
      returnContext: kind === 'patient' ? 'patients' : 'appointments?date=2026-12-08',
      uncertain: 'Unconfirmed write',
      failed: 'Check fields',
      denied: 'Request denied',
    };
    const form = new MockNode('form', { action: kind === 'patient' ? 'https://example.test/patient/store' : 'https://example.test/appointment/store' });
    form.action = kind === 'patient' ? 'https://example.test/patient/store' : 'https://example.test/appointment/store';
    form.reportValidity = () => true;

    const feedback = new MockNode('div', { 'data-create-feedback': '' });
    feedback.hidden = true;
    const feedbackP = new MockNode('p');
    const feedbackUl = new MockNode('ul');
    const reconcile = new MockNode('a', { 'data-create-reconcile': '', href: initialHref });
    reconcile.href = initialHref;
    if (reconcileBase) reconcile.dataset.reconcileBase = reconcileBase;
    reconcile.hidden = true;
    reconcile.owner = doc;
    feedback.append(feedbackP, feedbackUl, reconcile);

    const discard = new MockNode('section', { 'data-create-discard': '' });
    discard.hidden = true;
    discard.append(new MockNode('button', { 'data-intake-keep': '' }), new MockNode('button', { 'data-intake-discard': '' }));

    const success = new MockNode('section', { 'data-create-success': '' });
    success.hidden = true;
    const savedNameNode = new MockNode('p', { 'data-intake-saved-name': '' });
    const recordLink = new MockNode('a', { 'data-intake-record': '' });
    const anotherBtn = new MockNode('button', { 'data-intake-another': '' });
    success.append(savedNameNode, recordLink);
    if (kind === 'patient') {
      dialog.append(new MockNode('div', { 'data-intake-instructions': '' }), new MockNode('h2', {id: 'intake-success-title'}));
      success.append(new MockNode('a', { 'data-intake-book': '' }));
    }

    const footer = new MockNode('footer');
    const fallbackLink = new MockNode('a', { href: 'https://example.test/appointment/create' });
    const submitBtn = new MockNode('button', { type: 'submit' });
    footer.append(fallbackLink, submitBtn);

    const dateInput = new MockNode('input', { id: 'appointmentDate', type: 'date', name: 'appointment_date', value: '2026-12-08' });
    const timeSelect = new MockNode('select', { id: 'appointmentTime', name: 'appointment_time', value: '10:00' });
    timeSelect.value = '10:00';
    const firstName = new MockNode('input', { id: 'firstName', type: 'text', name: 'first_name', value: 'Test' });
    if (kind === 'patient') form.append(feedback, firstName, footer);
    else form.append(feedback, dateInput, timeSelect, footer);
    Object.defineProperty(form, 'elements', { get() {
      const controls = form.querySelectorAll('input,select,textarea,button');
      controls.patient_id = controls.find(field => field.name === 'patient_id');
      return controls;
    } });

    dialog.append(form, discard, success, anotherBtn);
    doc.append(trigger, dialog);

    const events = [];
    const beforeUnloadListeners = [];
    const sandbox = {
      window: { addEventListener: (t, fn) => { if (t === 'beforeunload') beforeUnloadListeners.push(fn); } },
      document: {
        ...doc,
        createElement: tag => new MockNode(tag),
        querySelector: (sel) => doc.querySelector(sel),
        querySelectorAll: (sel) => doc.querySelectorAll(sel),
        addEventListener: (type, fn) => doc.addEventListener(type, fn),
        dispatchEvent: (ev) => events.push(ev),
        get activeElement() { return doc.activeElement; },
        set activeElement(v) { doc.activeElement = v; },
      },
      location: { origin: 'https://example.test' },
      URL,
      FormData: class {
        constructor(f) {
          this.map = new Map();
          for (const el of f.elements) {
            if (el.name) this.map.set(el.name, el.value);
          }
        }
        get(k) { return this.map.has(k) ? this.map.get(k) : null; }
        set(k, v) { this.map.set(k, String(v)); }
      },
      AbortSignal: { timeout: () => ({}) },
      Event: class { constructor(type, opts = {}) { this.type = type; this.bubbles = !!opts.bubbles; } },
      CustomEvent: class { constructor(type, opts = {}) { this.type = type; this.detail = opts.detail; } },
      fetch: fetchImpl,
    };

    vm.runInNewContext(dialogSource, sandbox);
    return { doc, trigger, dialog, form, feedback, feedbackP, reconcile, fallbackLink, success, recordLink, anotherBtn, dateInput, events };
  }

  // (a) Lost response after commit on yesterday binds reconcile link BEFORE fetch, keeps uncertain write lock, and focuses reconcile link
  let hrefSeenBeforeFetch = null;
  let fetchCalls = 0;
  const lostHarness = buildBookingModalHarness({
    fetchImpl: () => {
      fetchCalls++;
      hrefSeenBeforeFetch = lostHarness.reconcile.getAttribute('href');
      return Promise.reject(new Error('network drop after commit'));
    },
  });
  lostHarness.doc.fire('click', { button: 0, target: lostHarness.trigger });
  lostHarness.dateInput.value = '2026-12-07';
  lostHarness.form.fire('submit');
  await new Promise(setImmediate);

  assert.equal(fetchCalls, 1, 'No automatic retry on uncertain write');
  assert.equal(hrefSeenBeforeFetch, 'https://example.test/appointments?date=2026-12-07', 'Reconciliation link must bind submitted yesterday ISO date BEFORE fetch');
  assert.equal(lostHarness.reconcile.getAttribute('href'), 'https://example.test/appointments?date=2026-12-07');
  assert.equal(lostHarness.reconcile.hidden, false, 'Reconciliation link must be visible/discoverable after lost response');
  assert.equal(lostHarness.doc.activeElement, lostHarness.reconcile, 'Reconciliation link must receive focus');
  assert.equal(lostHarness.dateInput.disabled, true, 'Uncertain write must keep form fields locked');
  assert.equal(lostHarness.fallbackLink.hidden, true, 'Fallback link must stay hidden on uncertain write');

  // Re-opening while uncertain preserves locked uncertain state and yesterday reconciliation link
  lostHarness.dialog.close();
  lostHarness.doc.fire('click', { button: 0, target: lostHarness.trigger });
  assert.equal(lostHarness.reconcile.getAttribute('href'), 'https://example.test/appointments?date=2026-12-07');
  assert.equal(lostHarness.reconcile.hidden, false);

  for (const error of [{message:'Review'}, {errors:{patient_id:'Review'}}, {errors:{patient_id:'Review',room_id:'Room'}}]) {
    const booking = buildBookingModalHarness({fetchImpl: async () => ({
      ok:false, status:422, headers:{get:()=>'application/json'},
      json: async () => ({success:false, code:'PATIENT_REVIEW', ...error}),
    })});
    booking.doc.fire('click', {button:0, target:booking.trigger});
    const selected = new MockNode('select', {name:'patient_id'});
    selected.value = 'new-' + 'a'.repeat(32);
    let removed = false, ready = true;
    selected.selectedOptions = [{remove:()=>{removed=true;}}];
    selected.addEventListener('change', ()=>{ready=false;});
    booking.form.append(selected);
    booking.form.fire('submit');
    await new Promise(setImmediate);
    assert.deepEqual([selected.value, removed, ready, booking.dateInput.value, booking.reconcile.hidden],
      ['', true, false, '2026-12-08', true]);
    assert.equal(booking.feedback.hidden, false);
    selected.value = 'new-' + 'b'.repeat(32);
    selected.fire('change');
    assert.equal(booking.feedback.hidden, !error.errors?.room_id);
    assert.deepEqual(booking.feedback.querySelector('ul').children.map(item=>item.textContent), error.errors?.room_id ? ['Room'] : []);
  }

  // (b) Invalid submitted date (e.g. 2026-02-31) does NOT overwrite valid default reconciliation date, and EXECUTION_ERROR triggers uncertain lock
  const invalidHarness = buildBookingModalHarness({
    fetchImpl: async () => ({
      ok: false,
      status: 500,
      headers: { get: () => 'application/json' },
      json: async () => ({ success: false, code: 'EXECUTION_ERROR', message: 'Failed' }),
    }),
  });
  invalidHarness.doc.fire('click', { button: 0, target: invalidHarness.trigger });
  invalidHarness.dateInput.value = '2026-02-31';
  invalidHarness.form.fire('submit');
  await new Promise(setImmediate);
  assert.equal(invalidHarness.reconcile.getAttribute('href'), 'https://example.test/appointments?date=2026-12-08', 'Non-ISO calendar date must not corrupt reconcile link');
  assert.equal(invalidHarness.reconcile.hidden, false, 'EXECUTION_ERROR must trigger uncertain reconciliation lock');
  assert.equal(invalidHarness.dateInput.disabled, true);

  // (c) Successful yesterday booking keeps detail navigation and "Book another" resets reconcile link back to default date
  const okHarness = buildBookingModalHarness({
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      headers: { get: () => 'application/json' },
      json: async () => ({ success: true, id: 247 }),
    }),
  });
  okHarness.doc.fire('click', { button: 0, target: okHarness.trigger });
  okHarness.dateInput.value = '2026-12-07';
  const review = new MockNode('p', {'data-booking-review': ''});
  const lines = ['ريم · F-006', 'متابعة · Doctor · Room one', '7 ديسمبر 2026 · 10:00'];
  review.childNodes = lines.map(textContent => ({
    cloneNode: deep => {
      assert.equal(deep, true);
      return Object.assign(new MockNode('span'), {textContent});
    },
  }));
  review.childElementCount = lines.length;
  okHarness.form.append(review);
  okHarness.form.fire('submit');
  await new Promise(setImmediate);
  assert.equal(okHarness.success.hidden, false);
  const saved = okHarness.success.querySelector('[data-intake-saved-name]');
  assert.deepEqual(saved.children.map(node => node.textContent), lines);
  assert.equal(okHarness.recordLink.href, 'https://example.test/appointment/247?return_to=appointments%3Fdate%3D2026-12-08');
  assert.equal(okHarness.events.at(-1).type, 'studio:appointment-created');
  okHarness.anotherBtn.fire('click');
  assert.equal(okHarness.reconcile.getAttribute('href'), 'https://example.test/appointments?date=2026-12-08');

  // (d) Patient intake dialog retains /patients reconciliation link and patient->appointment booking link
  const patientHarness = buildBookingModalHarness({
    kind: 'patient',
    initialHref: 'https://example.test/patients',
    reconcileBase: '',
    fetchImpl: () => Promise.reject(new Error('network drop')),
  });
  patientHarness.doc.fire('click', { button: 0, target: patientHarness.trigger });
  patientHarness.form.fire('submit');
  await new Promise(setImmediate);
  assert.equal(patientHarness.reconcile.getAttribute('href'), 'https://example.test/patients');
  assert.equal(patientHarness.reconcile.hidden, false);

  console.log('StudioContextualPickerAndFinanceCalcTest: finance-calc charge preservation, contextual booking non-auto-open, keyboard/manual search, >=44px CSS touch-target rules, and modal reconciliation date binding passed.');
})().catch(err => { console.error(err); process.exitCode = 1; });

// The shared list control renders a single 100-row default for all consumers.
{
  const { execFileSync } = require('node:child_process');
  const sizes = execFileSync('php', [path.join(root, 'app/Views/components/page_sizes.php')], { encoding: 'utf8' });
  assert.equal((sizes.match(/selected/g) || []).length, 1);
  assert.match(sizes, /value="100" selected/);
  for (const view of ['examination/index', 'treatment/index']) {
    assert.ok(fs.readFileSync(path.join(root, 'app/Views', view + '.php'), 'utf8').includes('components/studio_clinical_registry.php'), view);
  }
  for (const view of ['patient/index', 'components/studio_clinical_registry', 'prescription/index', 'components/studio_money_table']) {
    assert.ok(fs.readFileSync(path.join(root, 'app/Views', view + '.php'), 'utf8').includes('components/page_sizes'), view);
  }
}
