'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-finance-controls.js'), 'utf8');

class El extends EventTarget {
  constructor(tag, attrs = {}) {
    super();
    this.tagName = tag.toUpperCase();
    this.dataset = {};
    this.children = [];
    this.parentElement = null;
    this.attributes = {};
    this.captureListeners = new Map();
    this.value = '';
    this.checked = false;
    this.disabled = false;
    this.hidden = false;
    this.open = false;
    this.required = false;
    this.options = [];
    this.selectedOptions = [];
    this.customError = '';
    this.validityReported = 0;
    this.focused = 0;
    Object.assign(this, attrs);
  }
  addEventListener(type, cb, options) {
    if (options === true || options?.capture) {
      if (!this.captureListeners.has(type)) this.captureListeners.set(type, []);
      this.captureListeners.get(type).push(cb);
    }
    return super.addEventListener(type, cb, options);
  }
  dispatchCapture(type, target) {
    const chain = [];
    for (let cur = target; cur; cur = cur.parentElement) chain.unshift(cur);
    const ev = new Event(type, { cancelable: true });
    Object.defineProperty(ev, 'target', { value: target });
    for (const node of chain) {
      for (const cb of node.captureListeners.get(type) || []) cb(ev);
    }
    return ev;
  }
  setAttribute(k, v) { this.attributes[k] = String(v); }
  getAttribute(k) { return this.attributes[k] ?? null; }
  removeAttribute(k) { delete this.attributes[k]; }
  append(...nodes) {
    for (const n of nodes) {
      if (typeof n === 'object' && n) {
        n.parentElement = this;
        this.children.push(n);
      }
    }
  }
  prepend(...nodes) {
    for (const n of [...nodes].reverse()) {
      if (typeof n === 'object' && n) {
        n.parentElement = this;
        this.children.unshift(n);
      }
    }
  }
  replaceChildren(...nodes) {
    this.children = [];
    this.append(...nodes);
  }
  add(opt) {
    opt.parentElement = this;
    this.options.push(opt);
    this.children.push(opt);
    if (this.options.length === 1 && !this.value) {
      this.value = opt.value;
    }
  }
  set value(v) {
    this._value = String(v ?? '');
    if (this.options) {
      this.selectedOptions = this.options.filter(o => o.value === this._value);
    }
  }
  get value() { return this._value ?? ''; }
  setCustomValidity(msg) { this.customError = String(msg ?? ''); }
  reportValidity() { this.validityReported++; return !this.customError; }
  focus() { this.focused++; }
  closest(sel) {
    let cur = this;
    while (cur) {
      if (sel === 'details' && cur.tagName === 'DETAILS') return cur;
      if (sel.startsWith('[') && cur.attributes[sel.slice(1, -1)] !== undefined) return cur;
      cur = cur.parentElement;
    }
    return null;
  }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  querySelectorAll(sel) {
    const parts = sel.split(',').map(s => s.trim());
    const out = [];
    const match = (el, s) => {
      if (s === 'input[name="classification"]') return el.tagName === 'INPUT' && el.name === 'classification';
      if (s === 'select[name="from"]') return el.tagName === 'SELECT' && el.name === 'from';
      if (s === 'select[name="target"]') return el.tagName === 'SELECT' && el.name === 'target';
      if (s === 'select[name="second"]') return el.tagName === 'SELECT' && el.name === 'second';
      if (s === 'input[name="amount"]') return el.tagName === 'INPUT' && el.name === 'amount';
      if (s === 'input[name="split"]') return el.tagName === 'INPUT' && el.name === 'split';
      if (s === '[data-rl-feedback]') return el.dataset.rlFeedback !== undefined;
      if (s === '[data-rl-refund-help]') return el.dataset.rlRefundHelp !== undefined;
      if (s === '[data-rl-submit]') return el.dataset.rlSubmit !== undefined;
      if (s === '[data-rl-reason-container]') return el.dataset.rlReasonContainer !== undefined;
      if (s === '[data-rl-reason-input]') return el.dataset.rlReasonInput !== undefined;
      if (s === '[data-rl-confirm-form]') return el.dataset.rlConfirmForm !== undefined;
      if (s === '[data-rl-back-to-actions]') return el.dataset.rlBackToActions !== undefined;
      if (s === 'form[data-rl-form]') return el.tagName === 'FORM' && el.dataset.rlForm !== undefined;
      if (s === 'nav.rl-pager a') return el.tagName === 'A' && el.dataset.rlPagerLink !== undefined;
      if (s === '[data-rl-pager-link]') return el.dataset.rlPagerLink !== undefined;
      if (s === '[data-rl-cancel="edit"]') return el.dataset.rlCancel === 'edit';
      if (s === 'label') return el.tagName === 'LABEL';
      if (s === '.rl-field') return el.className === 'rl-field';
      return false;
    };
    const walk = node => {
      if (!node || !Array.isArray(node.children)) return;
      for (const c of node.children) {
        if (!c || typeof c !== 'object') continue;
        if (parts.some(p => match(c, p))) out.push(c);
        walk(c);
      }
    };
    walk(this);
    return out;
  }
}

function buildHarness({ mode = 'edit', draft = null, preservesDraft = '0', confirmResponse = true } = {}) {
  const docCallbacks = new Map();
  const winCallbacks = new Map();
  const assignedUrls = [];
  const confirmCalls = [];

  const root = new El('section', { id: 'receipt-links' });
  const config = {
    unit: 'ILS',
    maxReasonLen: 240,
    labels: {
      chooseReason: 'Choose a reason',
      reasonLabel: 'Reason',
      reasonOther: 'Other reason',
      noteOptional: 'Optional detail',
      savedReasonPreview: 'Saved: {text}',
      reasonCounter: '{used} / {max}',
      reasonRequired: 'Choose a reason',
      invalidAmount: 'Invalid amount',
      amountExceedsFree: 'Exceeds free',
      amountExceedsDue: 'Exceeds due',
      splitExceedsDue: 'Split exceeds due',
      splitInvoiceRequired: 'Pick second invoice',
      splitAmountRequired: 'Enter second amount',
      applyNextStep: 'Left: {amount}',
      discardDraftTitle: 'Discard edits?',
      discardDraftMessage: 'Lose draft?',
      discardPreviewMessage: 'Lose review?',
      keepEditing: 'Keep editing',
      discardAndContinue: 'Discard & continue',
    },
    reasonOptions: {
      apply: ['Originally recorded separately', 'Other reason'],
    },
  };
  const configEl = new El('script', { id: 'receipt-link-config', textContent: JSON.stringify(config) });

  let outerDetails, splitDetails, form, targetSelect, amountInput, secondSelect, splitInput, reasonInput, pagerLink, cancelLink, submitBtn;
  let confirmForm, backLink;

  if (mode === 'edit') {
    pagerLink = new El('a', { href: 'https://clinic.test/finance/42?correct=1&page=2#receipt-links' });
    pagerLink.dataset.rlPagerLink = '';
    cancelLink = new El('a', { href: 'https://clinic.test/finance/42#receipt-links' });
    cancelLink.dataset.rlCancel = 'edit';

    outerDetails = new El('details', { open: true });
    form = new El('form');
    form.dataset.rlForm = 'apply';
    form.dataset.rlFreeCents = '20000';
    if (draft) form.dataset.rlHasDraft = '1';
    form.reportValidity = () => true;

    targetSelect = new El('select', { name: 'target', required: true });
    const optEmpty = new El('option', { value: '' });
    const opt101 = new El('option', { value: '101' });
    opt101.dataset.dueCents = '15000';
    targetSelect.add(optEmpty);
    targetSelect.add(opt101);
    targetSelect.value = draft?.target ?? '';

    amountInput = new El('input', { name: 'amount', required: true, value: draft?.amount ?? '' });

    splitDetails = new El('details', { open: false });
    secondSelect = new El('select', { name: 'second' });
    const optEmpty2 = new El('option', { value: '' });
    const opt102 = new El('option', { value: '102' });
    opt102.dataset.dueCents = '10000';
    secondSelect.add(optEmpty2);
    secondSelect.add(opt102);

    splitInput = new El('input', { name: 'split', value: '' });
    splitDetails.append(secondSelect, splitInput);

    const reasonWrap = new El('div');
    reasonWrap.dataset.rlReasonContainer = '';
    const rawField = new El('div', { className: 'rl-field' });
    reasonInput = new El('input', { name: 'reason', value: draft?.reason ?? '' });
    reasonInput.dataset.rlReasonInput = '';
    rawField.append(reasonInput);
    reasonWrap.append(rawField);

    const feedback = new El('p');
    feedback.dataset.rlFeedback = '';
    submitBtn = new El('button', { type: 'submit' });
    submitBtn.dataset.rlSubmit = '';

    form.append(targetSelect, amountInput, splitDetails, reasonWrap, feedback, submitBtn);
    outerDetails.append(form);
    root.append(pagerLink, outerDetails, cancelLink);
  } else {
    confirmForm = new El('form');
    confirmForm.dataset.rlConfirmForm = '';
    submitBtn = new El('button', { type: 'submit' });
    submitBtn.dataset.rlSubmit = '';
    backLink = new El('a', { href: 'https://clinic.test/finance/42?correct=1#receipt-links' });
    backLink.dataset.rlBackToActions = '';
    backLink.dataset.rlPreservesDraft = preservesDraft;
    confirmForm.append(submitBtn, backLink);
    root.append(confirmForm);
  }

  const windowObj = {
    StudioDialogs: {
      confirm: async (msg, opts) => {
        confirmCalls.push({ msg, opts });
        return confirmResponse;
      },
    },
    addEventListener: (name, cb) => {
      if (!winCallbacks.has(name)) winCallbacks.set(name, []);
      winCallbacks.get(name).push(cb);
    },
  };

  vm.runInNewContext(source, {
    URL,
    Event,
    location: {
      href: 'https://clinic.test/finance/42?correct=1',
      origin: 'https://clinic.test',
      pathname: '/finance/42',
      search: '?correct=1',
      hash: '',
      assign: url => assignedUrls.push(url),
    },
    history: { state: null, replaceState: () => {} },
    requestAnimationFrame: cb => cb(),
    document: {
      body: {},
      activeElement: {},
      referrer: 'https://clinic.test/finance/42?correct=1&page=3',
      addEventListener: (name, cb) => {
        if (!docCallbacks.has(name)) docCallbacks.set(name, []);
        docCallbacks.get(name).push(cb);
      },
      getElementById: id => id === 'receipt-links' ? root : id === 'receipt-link-config' ? configEl : null,
      querySelector: () => null,
      querySelectorAll: () => [],
      createElement: tag => new El(tag),
    },
    window: windowObj,
    Option: function Option(text, value) { return new El('option', { textContent: text, value }); },
  });

  for (const cb of docCallbacks.get('DOMContentLoaded') || []) cb();

  return {
    root, outerDetails, splitDetails, form, targetSelect, amountInput, secondSelect, splitInput,
    reasonInput, pagerLink, cancelLink, submitBtn, confirmForm, backLink,
    winCallbacks, assignedUrls, confirmCalls,
  };
}

test('changing the first invoice drops only an untouched suggested split', () => {
  for (const amount of ['0.01','3.00']) {
    const h = buildHarness();
    h.targetSelect.add(new El('option', {value:'102'}));
    h.secondSelect.value = '102';
    h.splitInput.defaultValue = '0.01';
    h.splitInput.value = amount;
    h.targetSelect.value = '102';
    h.targetSelect.dispatchEvent(new Event('change'));
    assert.equal(h.secondSelect.value, '');
    assert.equal(h.splitInput.value, amount === '0.01' ? '' : amount);
  }
});

test('capturing invalid event opens collapsed nested details before focus', () => {
  const h = buildHarness();
  h.secondSelect.value = '102';
  h.splitInput.value = '999.00';
  h.splitInput.dispatchEvent(new Event('input'));
  assert.equal(h.splitInput.customError, 'Split exceeds due');

  // Collapse both split <details> and outer op <details>, then simulate native invalid capture on splitInput.
  h.splitDetails.open = false;
  h.outerDetails.open = false;
  h.form.dispatchCapture('invalid', h.splitInput);

  assert.equal(h.splitDetails.open, true, 'Nested split details opens on captured invalid');
  assert.equal(h.outerDetails.open, true, 'Outer operation details opens on captured invalid');
});

test('pagination navigates without prompt when clean and warns before discarding material edits', async () => {
  const flush = () => new Promise(resolve => setImmediate(resolve));
  const clean = buildHarness();
  const cleanClick = new Event('click', { cancelable: true });
  cleanClick.button = 0;
  clean.pagerLink.dispatchEvent(cleanClick);
  assert.equal(cleanClick.defaultPrevented, false, 'Clean form allows pagination with zero prompt');
  assert.equal(clean.confirmCalls.length, 0);

  const dirtyStay = buildHarness({ confirmResponse: false });
  dirtyStay.amountInput.value = '50.00';
  dirtyStay.amountInput.dispatchEvent(new Event('input'));
  const stayClick = new Event('click', { cancelable: true });
  stayClick.button = 0;
  dirtyStay.pagerLink.dispatchEvent(stayClick);
  await flush();
  assert.equal(stayClick.defaultPrevented, true, 'Dirty form intercepts pagination');
  assert.equal(dirtyStay.confirmCalls.length, 1);
  assert.equal(dirtyStay.assignedUrls.length, 0, 'Canceling warning stays on page');

  const dirtyLeave = buildHarness({ confirmResponse: true });
  dirtyLeave.amountInput.value = '50.00';
  dirtyLeave.amountInput.dispatchEvent(new Event('input'));
  const leaveClick = new Event('click', { cancelable: true });
  leaveClick.button = 0;
  dirtyLeave.pagerLink.dispatchEvent(leaveClick);
  await flush();
  assert.equal(dirtyLeave.assignedUrls.length, 1);
  assert.match(dirtyLeave.assignedUrls[0], /page=2/);
});

test('routine submit skips discard warnings and beforeunload protects dirty edits only', () => {
  const h = buildHarness();
  const fireBeforeUnload = () => {
    const ev = new Event('beforeunload', { cancelable: true });
    for (const cb of h.winCallbacks.get('beforeunload') || []) cb(ev);
    return ev;
  };

  assert.equal(fireBeforeUnload().defaultPrevented, false, 'Clean form does not trigger beforeunload');

  h.targetSelect.value = '101';
  h.amountInput.value = '50.00';
  h.amountInput.dispatchEvent(new Event('input'));
  const reasonSelect = h.form.querySelectorAll('select')[0];
  // Find progressive-enhanced reasonSelect
  const rSel = h.form.children.flatMap(c => c.children).flatMap(c => c.children).find(el => el.dataset?.rlReasonSelect === '1');
  rSel.value = 'Originally recorded separately';
  rSel.dispatchEvent(new Event('change'));

  assert.equal(fireBeforeUnload().defaultPrevented, true, 'Dirty form prevents unload');

  const submitEv = new Event('submit', { cancelable: true });
  h.form.dispatchEvent(submitEv);
  assert.equal(submitEv.defaultPrevented, false, 'Routine save submits without extra prompt');
  assert.equal(h.confirmCalls.length, 0);
  assert.equal(fireBeforeUnload().defaultPrevented, false, 'Submitting clears beforeunload');
});

test('preview Back warns when server draft is not preserved and skips prompt when preserved', async () => {
  const unpreserved = buildHarness({ mode: 'preview', preservesDraft: '0', confirmResponse: false });
  assert.match(unpreserved.backLink.href, /page=3/, 'Preserves page=3 from referrer');
  const backEv = new Event('click', { cancelable: true });
  backEv.button = 0;
  unpreserved.backLink.dispatchEvent(backEv);
  await Promise.resolve();
  assert.equal(backEv.defaultPrevented, true);
  assert.equal(unpreserved.confirmCalls.length, 1);
  assert.equal(unpreserved.assignedUrls.length, 0);

  const preserved = buildHarness({ mode: 'preview', preservesDraft: '1' });
  const okEv = new Event('click', { cancelable: true });
  okEv.button = 0;
  preserved.backLink.dispatchEvent(okEv);
  assert.equal(okEv.defaultPrevented, false, 'Server-preserved Back navigates directly');
  assert.equal(preserved.confirmCalls.length, 0);
});

test('hydrated draft reason populates choice + detail and triggers dirty guard on pagination', async () => {
  const h = buildHarness({
    draft: { target: '101', amount: '50.00', reason: 'Originally recorded separately — Follow-up' },
    confirmResponse: false,
  });
  const rSel = h.form.children.flatMap(c => c.children).flatMap(c => c.children).find(el => el.dataset?.rlReasonSelect === '1');
  const dInp = h.form.children.flatMap(c => c.children).flatMap(c => c.children).find(el => el.dataset?.rlDetailInput === '1');
  assert.equal(rSel.value, 'Originally recorded separately');
  assert.equal(dInp.value, 'Follow-up');
  rSel.value = 'Other reason';
  rSel.dispatchEvent(new Event('change'));
  assert.equal(h.reasonInput.value, '', 'Inactive detail is not submitted');
  rSel.value = 'Originally recorded separately';
  rSel.dispatchEvent(new Event('change'));
  assert.equal(h.reasonInput.value, 'Originally recorded separately — Follow-up');
  assert.ok(!dInp.placeholder, 'Optional detail relies on its persistent label rather than a truncating placeholder');
  const dLabel = dInp.parentElement.querySelector('label');
  assert.equal(dLabel?.htmlFor, dInp.id, 'Optional detail label is associated with input');
  assert.equal(dLabel?.textContent, 'Optional detail');

  const pageEv = new Event('click', { cancelable: true });
  pageEv.button = 0;
  h.pagerLink.dispatchEvent(pageEv);
  await Promise.resolve();
  assert.equal(pageEv.defaultPrevented, true, 'Hydrated draft is protected by discard warning on pagination');
});

test('classify radio selection marks form dirty without pre-checking attestation', () => {
  const docCallbacks = new Map();
  const winCallbacks = new Map();
  const root = new El('section', { id: 'receipt-links' });
  const configEl = new El('script', {
    id: 'receipt-link-config',
    textContent: JSON.stringify({
      unit: 'ILS',
      maxReasonLen: 240,
      labels: { chooseReason: 'Choose a reason', reasonLabel: 'Reason', reasonOther: 'Other reason', noteOptional: 'Detail', savedReasonPreview: '{text}', reasonCounter: '{used}/{max}' },
      reasonOptions: { classify: ['Confirmed separate clinic income', 'Other reason'] },
    }),
  });
  const form = new El('form');
  form.dataset.rlForm = 'classify';
  const r1 = new El('input', { type: 'radio', name: 'classification', value: 'patient_advance', checked: false });
  const r2 = new El('input', { type: 'radio', name: 'classification', value: 'separate_income', checked: false });
  const reasonWrap = new El('div');
  reasonWrap.dataset.rlReasonContainer = '';
  const rawField = new El('div', { className: 'rl-field' });
  const reasonInput = new El('input', { name: 'reason', value: '' });
  reasonInput.dataset.rlReasonInput = '';
  rawField.append(reasonInput);
  reasonWrap.append(rawField);
  form.append(r1, r2, reasonWrap);
  root.append(form);

  vm.runInNewContext(source, {
    URL,
    Event,
    location: { href: 'https://clinic.test/finance/42?correct=1', origin: 'https://clinic.test', pathname: '/finance/42', search: '?correct=1', hash: '', assign: () => {} },
    history: { state: null, replaceState: () => {} },
    requestAnimationFrame: cb => cb(),
    document: {
      body: {},
      activeElement: {},
      referrer: '',
      addEventListener: (name, cb) => { if (!docCallbacks.has(name)) docCallbacks.set(name, []); docCallbacks.get(name).push(cb); },
      getElementById: id => id === 'receipt-links' ? root : id === 'receipt-link-config' ? configEl : null,
      querySelector: () => null,
      querySelectorAll: () => [],
      createElement: tag => new El(tag),
    },
    window: {
      addEventListener: (name, cb) => { if (!winCallbacks.has(name)) winCallbacks.set(name, []); winCallbacks.get(name).push(cb); },
    },
    Option: function Option(text, value) { return new El('option', { textContent: text, value }); },
  });
  for (const cb of docCallbacks.get('DOMContentLoaded') || []) cb();

  const beforeUnload = () => {
    const ev = new Event('beforeunload', { cancelable: true });
    for (const cb of winCallbacks.get('beforeunload') || []) cb(ev);
    return ev;
  };
  assert.equal(beforeUnload().defaultPrevented, false, 'Clean classify form does not block unload');
  r2.checked = true;
  assert.equal(beforeUnload().defaultPrevented, true, 'Selecting a classification radio marks form dirty');
  r2.checked = false;
  assert.equal(beforeUnload().defaultPrevented, false, 'Clearing selection restores clean state');
});

test('R7 refund help and validation track unassigned vs each selected invoice in EN and AR', () => {
  const nodeText = node => {
    if (typeof node === 'string') return node;
    if (!node) return '';
    return (node.children || []).map(child => typeof child === 'string' ? child : (child.children?.length ? nodeText(child) : (child.textContent || ''))).join('');
  };

  const locales = [
    {
      name: 'en',
      labels: {
        refundAmountHelp: 'Up to remaining refundable balance.',
        refundUnassignedLimitHelp: 'Unassigned limit: {amount}. Choose a linked invoice to use it instead, or remove links first for a larger refund.',
        refundChooseSourceHelp: 'Choose one linked invoice to see its limit. Remove links first for a larger refund.',
        refundSelectedInvoiceLimitHelp: 'Invoice limit: {amount}. Remove links first for a larger refund.',
        refundFromRequired: 'Choose the linked invoice to release and refund from.',
        amountExceedsRefundable: 'Amount exceeds what can still be refunded from this receipt.',
        amountExceedsLinked: 'Amount exceeds the amount linked to this invoice.',
        invalidAmount: 'Invalid amount',
      },
    },
    {
      name: 'ar',
      labels: {
        refundAmountHelp: 'حتى المتبقي القابل للردّ.',
        refundUnassignedLimitHelp: 'حدّ غير المربوط: {amount}. اختر فاتورة مربوطة بدلًا من ذلك، أو ألغِ الروابط أولًا لردّ أكبر.',
        refundChooseSourceHelp: 'اختر فاتورة مربوطة لعرض حدّها. ألغِ الروابط أولًا لردّ أكبر.',
        refundSelectedInvoiceLimitHelp: 'حدّ الفاتورة: {amount}. ألغِ الروابط أولًا لردّ أكبر.',
        refundFromRequired: 'اختر الفاتورة المربوطة لإلغاء ربطها وردّ المبلغ منها.',
        amountExceedsRefundable: 'المبلغ يتجاوز المتبقي القابل للردّ من هذا الإيصال.',
        amountExceedsLinked: 'المبلغ يتجاوز المبلغ المربوط بهذه الفاتورة.',
        invalidAmount: 'أدخل مبلغًا صحيحًا بحد أقصى خانتين عشريتين.',
      },
    },
  ];

  const mountRefund = ({ labels, freeCents, withReleaseCents, linked, fromRequired = false }) => {
    const docCallbacks = new Map();
    const root = new El('section', { id: 'receipt-links' });
    const configEl = new El('script', {
      id: 'receipt-link-config',
      textContent: JSON.stringify({ unit: 'ILS', maxReasonLen: 240, labels, reasonOptions: {} }),
    });
    const form = new El('form');
    form.dataset.rlForm = 'refund';
    form.dataset.rlRefundableCents = String(freeCents);
    form.dataset.rlRefundableWithReleaseCents = String(withReleaseCents);

    let fromSelect = null;
    if (linked.length) {
      fromSelect = new El('select', { name: 'from', required: fromRequired });
      fromSelect.add(new El('option', { value: '', textContent: '—' }));
      for (const [id, cents] of linked) {
        const opt = new El('option', { value: String(id), textContent: `INV-${id}` });
        opt.dataset.linkedCents = String(cents);
        fromSelect.add(opt);
      }
      fromSelect.value = '';
      form.append(fromSelect);
    }

    const amountInput = new El('input', { name: 'amount', required: true, value: '' });
    const helpEl = new El('small', { id: 'rl-refund-amount-help' });
    helpEl.dataset.rlRefundHelp = '';
    helpEl.replaceChildren = function (...nodes) { this.children = nodes; };
    const feedback = new El('p');
    feedback.dataset.rlFeedback = '';
    const submitBtn = new El('button', { type: 'submit' });
    submitBtn.dataset.rlSubmit = '';
    form.append(amountInput, helpEl, feedback, submitBtn);
    root.append(form);

    vm.runInNewContext(source, {
      URL,
      Event,
      location: { href: 'https://clinic.test/finance/42?correct=1', origin: 'https://clinic.test', pathname: '/finance/42', search: '?correct=1', hash: '', assign: () => {} },
      history: { state: null, replaceState: () => {} },
      requestAnimationFrame: cb => cb(),
      document: {
        body: {},
        activeElement: {},
        referrer: '',
        addEventListener: (name, cb) => { if (!docCallbacks.has(name)) docCallbacks.set(name, []); docCallbacks.get(name).push(cb); },
        getElementById: id => id === 'receipt-links' ? root : id === 'receipt-link-config' ? configEl : null,
        querySelector: () => null,
        querySelectorAll: () => [],
        createElement: tag => new El(tag),
      },
      window: { addEventListener: () => {} },
      Option: function Option(text, value) { return new El('option', { textContent: text, value }); },
    });
    for (const cb of docCallbacks.get('DOMContentLoaded') || []) cb();
    return { fromSelect, amountInput, helpEl, feedback };
  };

  for (const { name, labels } of locales) {
    // 1. Exact R7 scenario: 50 free + 100 INV-101 + 50 INV-102 (200 total across sources)
    const r7 = mountRefund({
      labels, freeCents: 5000, withReleaseCents: 20000,
      linked: [[101, 10000], [102, 5000]], fromRequired: false,
    });
    assert.equal(nodeText(r7.helpEl), labels.refundUnassignedLimitHelp.replace('{amount}', '50.00 ILS'), `Initial help shows unassigned 50.00 ILS (${name})`);
    assert.ok(!nodeText(r7.helpEl).includes('200.00 ILS'), `Initial help never advertises combined 200.00 ILS (${name})`);
    assert.equal(r7.helpEl.children.find(c => c?.tagName === 'BDI')?.dir, 'ltr', `Amount wrapped in LTR bdi (${name})`);

    r7.amountInput.value = '75.00';
    r7.amountInput.dispatchEvent(new Event('input'));
    assert.equal(r7.amountInput.customError, labels.amountExceedsRefundable, `Blocks 75.00 on unassigned 50.00 (${name})`);

    // Select INV-101 (100.00 ILS)
    r7.fromSelect.value = '101';
    r7.fromSelect.dispatchEvent(new Event('change'));
    assert.equal(nodeText(r7.helpEl), labels.refundSelectedInvoiceLimitHelp.replace('{amount}', '100.00 ILS'), `INV-101 shows 100.00 ILS limit (${name})`);
    assert.equal(r7.amountInput.customError, '', `75.00 allowed when INV-101 selected (${name})`);
    r7.amountInput.value = '120.00';
    r7.amountInput.dispatchEvent(new Event('input'));
    assert.equal(r7.amountInput.customError, labels.amountExceedsLinked, `Blocks 120.00 on INV-101 100.00 (${name})`);

    // Select INV-102 (50.00 ILS)
    r7.fromSelect.value = '102';
    r7.fromSelect.dispatchEvent(new Event('change'));
    assert.equal(nodeText(r7.helpEl), labels.refundSelectedInvoiceLimitHelp.replace('{amount}', '50.00 ILS'), `INV-102 shows 50.00 ILS limit (${name})`);
    assert.equal(r7.amountInput.customError, labels.amountExceedsLinked, `Blocks 120.00 on INV-102 50.00 (${name})`);
    r7.amountInput.value = '50.00';
    r7.amountInput.dispatchEvent(new Event('input'));
    assert.equal(r7.amountInput.customError, '', `Allows 50.00 on INV-102 (${name})`);

    // Switch back to unassigned ('')
    r7.amountInput.value = '75.00';
    r7.fromSelect.value = '';
    r7.fromSelect.dispatchEvent(new Event('change'));
    assert.equal(nodeText(r7.helpEl), labels.refundUnassignedLimitHelp.replace('{amount}', '50.00 ILS'), `Resetting selection restores unassigned 50.00 ILS limit (${name})`);
    assert.equal(r7.amountInput.customError, labels.amountExceedsRefundable, `Blocks 75.00 after clearing selection (${name})`);

    // 2. Zero free + 2 linked invoices (100 + 50 = 150 total): hides 150.00 ILS until one invoice is chosen
    const zeroMulti = mountRefund({
      labels, freeCents: 0, withReleaseCents: 15000,
      linked: [[101, 10000], [102, 5000]], fromRequired: true,
    });
    assert.equal(nodeText(zeroMulti.helpEl), labels.refundChooseSourceHelp, `Zero-free multi-invoice hides combined cap (${name})`);
    assert.ok(!nodeText(zeroMulti.helpEl).includes('150.00 ILS'), `Never shows 150.00 ILS before selecting invoice (${name})`);
    assert.equal(zeroMulti.fromSelect.customError, labels.refundFromRequired, `Requires invoice selection before refund (${name})`);

    zeroMulti.fromSelect.value = '101';
    zeroMulti.fromSelect.dispatchEvent(new Event('change'));
    assert.equal(nodeText(zeroMulti.helpEl), labels.refundSelectedInvoiceLimitHelp.replace('{amount}', '100.00 ILS'), `Zero-free INV-101 shows 100.00 ILS (${name})`);

    zeroMulti.fromSelect.value = '102';
    zeroMulti.fromSelect.dispatchEvent(new Event('change'));
    assert.equal(nodeText(zeroMulti.helpEl), labels.refundSelectedInvoiceLimitHelp.replace('{amount}', '50.00 ILS'), `Zero-free INV-102 shows 50.00 ILS (${name})`);

    // 3. Single linked invoice (free=0, INV-101=200): 200.00 ILS IS valid single-action cap
    const singleLinked = mountRefund({
      labels, freeCents: 0, withReleaseCents: 20000,
      linked: [[101, 20000]], fromRequired: true,
    });
    assert.ok(nodeText(singleLinked.helpEl).includes('200.00 ILS'), `Single linked invoice shows 200.00 ILS (${name})`);
    assert.ok(nodeText(singleLinked.helpEl).startsWith(labels.refundFromRequired), `Single linked invoice prompts selection (${name})`);
    singleLinked.fromSelect.value = '101';
    singleLinked.fromSelect.dispatchEvent(new Event('change'));
    assert.ok(nodeText(singleLinked.helpEl).startsWith(labels.refundAmountHelp) && nodeText(singleLinked.helpEl).includes('200.00 ILS'), `Single linked invoice keeps clean 200.00 ILS cap (${name})`);

    // 4. Single unassigned source (free=200, no linked invoices)
    const singleFree = mountRefund({
      labels, freeCents: 20000, withReleaseCents: 20000,
      linked: [], fromRequired: false,
    });
    assert.ok(nodeText(singleFree.helpEl).startsWith(labels.refundAmountHelp) && nodeText(singleFree.helpEl).includes('200.00 ILS'), `Single free source keeps 200.00 ILS help (${name})`);
  }
});

test('R12 syncChoices never re-enables ineligible destinations and validation blocks forced selection', () => {
  for (const op of ['move', 'apply']) {
    const docCallbacks = new Map();
    const root = new El('section', { id: 'receipt-links' });
    const configEl = new El('script', {
      id: 'receipt-link-config',
      textContent: JSON.stringify({
        unit: 'ILS',
        maxReasonLen: 240,
        labels: {
          destRestricted: 'Cannot receive a receipt link',
          invalidAmount: 'Invalid amount',
          sameInvoiceError: 'Choose a different destination invoice.',
        },
        reasonOptions: {},
      }),
    });
    const form = new El('form');
    form.dataset.rlForm = op;
    if (op === 'apply') form.dataset.rlFreeCents = '20000';

    const primary = new El('select', { name: op === 'move' ? 'from' : 'target', required: true });
    primary.add(new El('option', { value: '' }));
    const pOpt1 = new El('option', { value: '101' });
    pOpt1.dataset.linkedCents = '10000';
    pOpt1.dataset.dueCents = '15000';
    primary.add(pOpt1);

    const secondary = new El('select', { name: op === 'move' ? 'target' : 'second', required: op === 'move' });
    secondary.add(new El('option', { value: '' }));
    const okOpt = new El('option', { value: '101' });
    okOpt.dataset.dueCents = '15000';
    const badOpt = new El('option', { value: '102', disabled: true });
    badOpt.dataset.dueCents = '20000';
    badOpt.dataset.rlIneligible = '1';
    badOpt.dataset.rlIneligibleReason = 'Linked to a provider payout';
    secondary.add(okOpt);
    secondary.add(badOpt);

    const amountInput = new El('input', { name: 'amount', required: true, value: '20.00' });
    const feedback = new El('p');
    feedback.dataset.rlFeedback = '';
    const submitBtn = new El('button', { type: 'submit' });
    submitBtn.dataset.rlSubmit = '';
    form.append(primary, secondary, amountInput, feedback, submitBtn);
    if (op === 'apply') {
      const splitInput = new El('input', { name: 'split', value: '10.00' });
      form.append(splitInput);
    }
    root.append(form);

    vm.runInNewContext(source, {
      URL,
      Event,
      location: { href: 'https://clinic.test/finance/42?correct=1', origin: 'https://clinic.test', pathname: '/finance/42', search: '?correct=1', hash: '', assign: () => {} },
      history: { state: null, replaceState: () => {} },
      requestAnimationFrame: cb => cb(),
      document: {
        body: {},
        activeElement: {},
        referrer: '',
        addEventListener: (name, cb) => { if (!docCallbacks.has(name)) docCallbacks.set(name, []); docCallbacks.get(name).push(cb); },
        getElementById: id => id === 'receipt-links' ? root : id === 'receipt-link-config' ? configEl : null,
        querySelector: () => null,
        querySelectorAll: () => [],
        createElement: tag => new El(tag),
      },
      window: { addEventListener: () => {} },
      Option: function Option(text, value) { return new El('option', { textContent: text, value }); },
    });
    for (const cb of docCallbacks.get('DOMContentLoaded') || []) cb();

    assert.equal(badOpt.disabled, true, `${op}: ineligible stays disabled on init`);
    primary.value = '101';
    primary.dispatchEvent(new Event('change'));
    assert.equal(okOpt.disabled, true, `${op}: same invoice disabled`);
    assert.equal(badOpt.disabled, true, `${op}: ineligible stays disabled after primary selection`);

    primary.value = '';
    primary.dispatchEvent(new Event('change'));
    assert.equal(okOpt.disabled, false, `${op}: eligible re-enabled after clearing primary`);
    assert.equal(badOpt.disabled, true, `${op}: ineligible MUST stay disabled after clearing primary`);

    // Programmatically forced selection still blocked by validation with localized reason.
    secondary.value = '102';
    secondary.dispatchEvent(new Event('change'));
    assert.equal(secondary.customError, 'Linked to a provider payout', `${op}: forced ineligible selection reports localized reason`);
  }
});
