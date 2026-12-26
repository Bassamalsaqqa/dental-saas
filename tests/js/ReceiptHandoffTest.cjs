'use strict';
const {test} = require('node:test');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');
const root = join(__dirname, '../..');
const source = readFileSync(join(root, 'public/assets/js/studio-receipt-handoff.js'), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));

function setup(returning = '', {drawer = false, approvedReturn} = {}) {
    const requests = [], drafts = [], nodes = {};
    let focused, destination;
    const element = (value = '') => Object.assign(new EventTarget(), {
        value, children: [], dataset: {},
        focus() { focused = this; },
        setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; },
        click() { this.dispatchEvent(Object.assign(new Event('click', {cancelable: true}), {button: 0})); },
        append(child) { this.children.push(child); },
        replaceChildren() { this.children = []; },
        querySelector(selector) {
            if (selector === 'button') return this.children[0]?.children[0];
            return nodes[selector] ??= element();
        }
    });
    const panel = element(), form = element();
    panel.dataset = {returned: returning ? '1' : '0', receiptHandoff: JSON.stringify({summary:'%COUNT% / %TOTAL%', none:'none',
        failed:'failed', loadFailed:'load failed', loading:'loading', uncertain:'uncertain', incompatible:'incompatible', remaining:'due',
        fields:['patient_id', 'amount_original', 'exchange_rate', 'payment_method', 'notes', 'paid_date']}),
        financeUrl:'https://clinic.invalid/finance', draftUrl:'/finance/receipt-draft'};
    const fields = form.elements = {
        namedItem(key) { return this[key]; }, transaction_type:element('payment'), rendered_context:element('scope'),
        patient_id:element(returning), amount_original:element('74.00'), exchange_rate:element(''), payment_method:element('card'),
        notes:element('private reference'), paid_date:element('2026-09-11')
    };
    fields.amount_original.type = fields.exchange_rate.type = 'number';
    form.dataset.baseCurrency = 'ILS';
    form.isConnected = true;
    form.closest = () => null;
    const choose = panel.querySelector('[data-patient-statement]');
    choose.href = 'https://clinic.invalid/finance/statements?kind=patient&task=receive';
    const sandbox = {
        URL, URLSearchParams, Event, AbortController, setTimeout, clearTimeout,
        document:{createElement: () => element()}, location:{replace(url) { destination = url; }},
        fetch:(url, opts) => new Promise(resolve => requests.push({url, opts,
            respond(data) { resolve({ok:true, json:async () => data}); }})),
        window:{StudioDigits: value => value.replace(/[٠-٩۰-۹]/gu, d => String(d.charCodeAt(0) & 15)), StudioCommand:{send:async (path, method, body, headers) => {
            drafts.push({path, method, body, headers});
            return {response:{ok:true}, result:{token:'a'.repeat(32), return_to:approvedReturn}};
        }}}
    };
    vm.runInNewContext(source, sandbox);
    const app = {requests, drafts, form, fields, choose, focus:()=>focused, destination:()=>destination,
        node:key=>nodes['[data-invoice-' + key + ']'], first:()=>nodes.ul.querySelector('button'),
        pick(id) { fields.patient_id.value = id; fields.patient_id.dispatchEvent(new Event('change')); }};
    if (!drawer) return {...app, handoff:sandbox.window.initReceiptHandoff(form, panel)};

    let sync, hidden = true;
    const loads = [];
    const container = {querySelector:()=>panel, getAttribute:()=>String(hidden)};
    panel.closest = () => form;
    panel.dataset.module = 'https://clinic.invalid/handoff.js?v=1';
    panel.querySelector('[data-invoice-status]').textContent = '';
    choose.hidden = panel.querySelector('[data-invoice-retry]').hidden = true;
    fields.patient_id.value = '7';
    Object.assign(sandbox.document, {querySelectorAll:()=>[], addEventListener(){},
        getElementById:id=>id === 'patientPaymentDrawer' ? container : null});
    sandbox.MutationObserver = class { constructor(fn) { sync = fn; } observe() {} };
    sandbox.loadModule = url => new Promise((resolve, reject) => loads.push({url, resolve, reject}));
    const workspace = readFileSync(join(root, 'public/assets/js/studio-patient-workspace.js'), 'utf8');
    vm.runInNewContext(workspace.replace('import(', 'loadModule('), sandbox);
    return {...app, loads, toggle(show) { hidden = !show; sync(); }};
}

const page = (patient, overrides = {}) => ({patient, count:101, page:1, pages:2, total:'350.01', currency:'ILS',
    uncertain:false, incompatible:false, rows:[{id:81, number:'INV-81', date:'2026-09-01', due:'15.50'}], ...overrides});

test('drawer waits for module and verified lookup, recovers in place after failed import', async () => {
    const app = setup('', {drawer:true});
    app.toggle(true);
    app.fields.amount_original.value = '23.50';
    assert.equal(app.choose.hidden, true);
    assert.equal(app.node('status').textContent, 'loading');
    app.loads[0].reject(new Error('offline'));
    await settle();
    assert.equal(app.node('status').textContent, 'load failed');
    assert.equal(app.node('retry').hidden, false);
    assert.equal(app.choose.hidden, true);
    assert.equal(app.form.dispatchEvent(new Event('submit', {cancelable:true})), true);
    app.node('retry').click();
    assert.equal(app.node('retry').hidden, true);
    assert.notEqual(String(app.loads[0].url), String(app.loads[1].url));
    app.loads[1].resolve();
    await settle();
    assert.equal(app.choose.hidden, true);
    app.requests[0].respond(page(7));
    await settle();
    assert.equal(app.choose.hidden, false);
    assert.equal(app.fields.amount_original.value, '23.50');
    assert.equal(app.destination(), undefined);
});

test('late import ignores closed drawer, reopening delegates retry to the invoice lookup', async () => {
    const app = setup('', {drawer:true});
    app.toggle(true);
    app.toggle(false);
    app.loads[0].resolve();
    await settle();
    assert.equal(app.requests.length, 0);
    app.toggle(true);
    app.loads[1].resolve();
    await settle();
    app.requests[0].respond(page(8));
    await settle();
    assert.equal(app.choose.hidden, true);
    app.node('retry').click();
    assert.equal(app.loads.length, 2);
    assert.equal(app.requests.length, 2);
    app.requests[1].respond(page(7));
    await settle();
    assert.equal(app.focus(), app.first());
});

test('invoice URL carries only the approved patient return with opaque history and page', async () => {
    const ledger = 'patient/7?tab=finances&ledger_sort=2&ledger_dir=desc&history_ref=' + 'b'.repeat(32) + '&ledger_page=2';
    for (const [submitted, approvedReturn] of [[ledger, ledger], [ledger + '&q=private', undefined]]) {
        const app = setup('', {approvedReturn});
        app.fields.return_to = {value:submitted};
        app.pick('7');
        app.requests[0].respond(page(7));
        await settle();
        app.choose.click();
        app.first().click();
        await settle();
        assert.equal(app.drafts[0].body.get('return_to'), submitted);
        const url = new URL(app.destination());
        assert.equal(url.pathname, '/finance/81');
        assert.equal(url.hash, '#record-payment');
        assert.ok(url.searchParams.has('receipt_draft'));
        assert.equal(url.searchParams.get('return_to'), approvedReturn ?? null);
        assert.ok(!url.href.includes('private'));
    }
});

test('patient drawer refreshes on reopen without stale results, duplicate handlers or losing typed money', async () => {
    const app = setup();
    app.pick('7');
    app.fields.amount_original.value = '12.00';
    app.handoff.close();
    assert.equal(app.requests[0].opts.signal.aborted, true);
    app.handoff.open();
    app.handoff.open();
    assert.equal(app.requests.length, 2);
    app.requests[1].respond(page(7, {count:2, total:'185.00'}));
    app.requests[0].respond(page(7, {total:'999.00'}));
    await settle();
    assert.match(app.node('status').textContent, /2 .*185\.00 ILS/);
    assert.equal(app.focus(), undefined);
    app.choose.click();
    app.node('continue').click();
    assert.equal(app.focus(), app.fields.amount_original);
    assert.equal(app.fields.amount_original.value, '12.00');
    assert.equal(app.form.dispatchEvent(new Event('submit', {cancelable:true})), true);
    assert.equal(app.drafts.length, 0);
    app.handoff.close();
    app.handoff.open();
    app.requests[2].respond(page(7));
    await settle();
    assert.equal(app.node('continue').hidden, false);
    app.choose.click();
    app.first().click();
    await settle();
    assert.equal(app.drafts.length, 1);
});

test('confirmed patient only, stale results ignored, no standalone save while selecting, reversible inline choice', async () => {
    const app = setup();
    assert.equal(app.requests.length, 0);
    app.pick('7');
    app.pick('7');
    app.pick('8');
    assert.equal(app.requests.length, 2);
    assert.equal(app.requests[0].opts.signal.aborted, true);
    assert.equal(app.requests[1].opts.headers['X-Studio-Context'], 'scope');
    assert.equal(app.requests[1].url.searchParams.get('account'), '8');
    assert.equal(app.requests[1].url.searchParams.get('task'), 'receive');
    app.requests[1].respond(page(8));
    app.requests[0].respond(page(7, {total:'666.00'}));
    await settle();
    assert.match(app.node('status').textContent, /101 .*350\.01 ILS/);
    assert.equal(app.first(), undefined);
    app.choose.click();
    assert.match(app.first().textContent, /INV-81.*2026-09-01.*15\.50 ILS/);
    assert.equal(app.focus(), app.first());
    assert.equal(app.form.dispatchEvent(new Event('submit', {cancelable:true})), false);
    app.node('continue').click();
    assert.equal(app.focus(), app.fields.amount_original);
    assert.equal(app.form.dispatchEvent(new Event('submit', {cancelable:true})), true);
    assert.equal(app.fields.notes.value, 'private reference');
    assert.equal(app.drafts.length, 0);
    app.choose.click();
    app.node('next').click();
    assert.equal(app.requests[2].url.searchParams.get('page'), '2');
    app.requests[2].respond(page(8, {page:2, rows:[{id:2, number:'INV-2', date:'2019-02-02', due:'100.00'}]}));
    await settle();
    assert.equal(app.node('next').hidden, true);
    app.first().click();
    app.first().click();
    await settle();
    assert.equal(app.drafts.length, 1);
    const draft = app.drafts[0];
    assert.equal(draft.method, 'POST');
    assert.equal(draft.body.get('patient_id'), '8');
    assert.equal(draft.body.get('invoice_id'), '2');
    assert.equal(draft.body.get('notes'), 'private reference');
    assert.equal(draft.body.get('amount_original'), '74.00');
    assert.equal(app.destination(), 'https://clinic.invalid/finance/2?receipt_draft=' + 'a'.repeat(32) + '#record-payment');
});

test('unavailable, uncertain, incompatible and zero are distinct and offer recovery', async () => {
    const app = setup();
    for (const [id, expected, flags] of [[1,'failed',{patient:9}], [2,'uncertain',{uncertain:true}],
        [3,'incompatible',{incompatible:true}], [4,'none',{}]]) {
        app.pick(String(id));
        assert.equal(app.node('status').textContent, 'loading');
        app.requests.at(-1).respond(page(id, {rows:[], count:0, total:'0.00', ...flags}));
        await settle();
        assert.equal(app.node('status').textContent, expected);
        assert.equal(app.choose.hidden, true);
        assert.equal(app.node('retry').hidden, false);
        assert.equal(app.node('review').hidden, false);
    }
});

for (const locale of ['en', 'ar']) test(locale + ' existing payment form receives only the compatible draft', () => {
    const html = execFileSync('php', [join(root, 'tests/_support/fixtures/FinanceReceiptPresenter.php'), locale, 'receipt-draft'],
        {encoding:'utf8'}).split('<form id="invoicePaymentForm"')[1].split('</form>')[0];
    for (const value of ['value="25.35"', 'value="USD" selected', 'value="3.77"', 'value="card" selected',
        'value="2026-12-11"', '&lt;safe&gt; &amp; نور', 'data-receipt-back="/finance/create?retry=synthetic"']) {
        assert.ok(html.includes(value), value);
    }
});

test('return and dismissal hide only the verified summary, retaining both review warnings', async () => {
    for (const returning of ['', '8']) {
        const app = setup(returning);
        if (!returning) app.pick('8');
        app.requests[0].respond(page(8, {uncertain:true, incompatible:true}));
        await settle();
        if (!returning) app.node('continue').click();
        assert.equal(app.node('status').textContent, 'uncertain incompatible');
        assert.equal(app.node('review').hidden, false);
        assert.equal(app.node('continue').hidden, true);
        assert.equal(app.choose.hidden, false);
        app.pick('9');
        app.requests[1].respond(page(9));
        await settle();
        assert.match(app.node('status').textContent, /350.01/);
    }
});

test('Arabic adjustments cannot be silently dropped on an invoice switch', async () => {
    const app = setup();
    app.pick('8');
    app.requests[0].respond(page(8));
    await settle();
    app.choose.click();
    app.fields.discount_amount = {value:'٠٫٥٠'};
    app.first().click();
    assert.equal(app.drafts.length, 0);
    app.fields.discount_amount.value = '٠٫٠٠';
    app.fields.tax_percentage = {value:'۲'};
    app.first().click();
    assert.equal(app.drafts.length, 0);
    app.fields.tax_percentage.value = '۰';
    app.first().click();
    await settle();
    assert.equal(app.drafts.length, 1);
});

test('Arabic money input retains the caret, exact decimals and unset method through handoff', async () => {
    const app = setup();
    app.pick('8');
    app.requests[0].respond(page(8));
    await settle();
    app.fields.payment_method.value = '';
    for (const [field, input, expected] of [[app.fields.amount_original, '٧٤٫٠٠', '74.00'],
        [app.fields.exchange_rate, '۳٫۷۷', '3.77']]) {
        assert.equal(field.type, 'text');
        field.value = input;
        field.selectionStart = 2;
        field.dispatchEvent(new Event('input'));
        assert.equal(field.selectionStart, 2);
        assert.equal(field.value, expected);
        const valid = new RegExp('^(?:' + field.pattern + ')$');
        assert.ok(valid.test(expected));
        assert.ok(!valid.test(expected + '1'));
    }
    app.choose.click();
    app.first().click();
    await settle();
    assert.equal(app.drafts[0].body.get('amount_original'), '74.00');
    assert.equal(app.drafts[0].body.get('exchange_rate'), '3.77');
    assert.equal(app.drafts[0].body.get('payment_method'), '');
});

test('payment dialog only binds a draft to the same server invoice version', async () => {
    const noop = () => {};
    const task = readFileSync(join(root, 'public/assets/js/studio-finance-task.js'), 'utf8');
    for (const version of ['original', 'changed', undefined]) {
        let bound = false;
        const link = {focus:noop, getAttribute:noop};
        const feedback = {querySelector:key => key === 'a' ? link : {}, setAttribute:noop, scrollIntoView:noop};
        const field = {disabled:false, matches:()=>false};
        const form = {
            dataset:{invoiceRecord:'81', bookingCurrency:'ILS', receiptVersion:'original', settlementUrl:'/finance/81/payments'},
            querySelector:key => key.startsWith('.finance-task-feedback') ? feedback : key === '[data-finance-reconcile]' ? link : null,
            querySelectorAll:()=>[], setAttribute:noop, removeAttribute:noop, closest:()=>modal
        };
        const modal = {querySelector:()=>form, querySelectorAll:()=>[field], classList:{remove:noop},
            showModal(){this.open = true;}, dispatchEvent:noop};
        const sandbox = {Event, FormData:class { constructor() { return []; } }, addEventListener:noop,
            document:{getElementById:id => id === 'finance-task-config' ? {textContent:'{}'} : modal,
                body:{append:noop, classList:{add:noop}}, querySelector:()=>null, querySelectorAll:()=>[], addEventListener:noop},
            StudioSettlement:{labels:{}, bind:()=>{bound = true;}, present:noop,
                forUrl:async()=>({finance_id:81,currency:'ILS',facts:{due:'30.00'},parent_version:version})}};
        sandbox.window = sandbox;
        vm.runInNewContext(task, sandbox);
        await sandbox.StudioFinanceTask.open('paymentModal');
        assert.equal(bound, version === 'original');
        assert.equal(field.disabled, version !== 'original');
    }
});

for (const locale of ['en', 'ar']) test(locale + ' an unset method stays required and never defaults to cash', () => {
    const html = execFileSync('php', ['-r', `
        ob_start();
        require $argv[2];
        ob_end_clean();
        $isInvoice = $supportsPaymentExchangeFields = true;
        $isExpense = false;
        $finance = ['id'=>81];
        $relatedPartyValue = 'Synthetic';
        $baseCurrency = 'ILS';
        $totalAmount = $balanceDue = 100;
        $paidSoFar = 0;
        $ui = array_fill_keys(['paymentKicker','recordPayment','amountRequired','methodRequired','optionalNote','savePayment'], '');
        $receiptDraft = ['base'=>'ILS', 'invoice_version'=>'original', 'draft'=>['payment_method'=>'']];
        include APPPATH . 'Views/finance/partials/modal_paymentModal.php';
    `, locale, join(root, 'tests/_support/fixtures/FinanceReceiptPresenter.php')], {encoding:'utf8'});
    assert.match(html, /data-receipt-version="original"/);
    assert.match(html, /name="payment_method" required[^>]*>\s*<option value="" selected>[^<]+<\/option>/);
    assert.doesNotMatch(html, /value="cash" selected/);
});
