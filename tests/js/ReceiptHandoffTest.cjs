'use strict';
const {test} = require('node:test');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');
const root = join(__dirname, '../..');
const source = readFileSync(join(root, 'public/assets/js/studio-receipt-handoff.js'), 'utf8');
const calculator = readFileSync(join(root, 'public/assets/js/finance-calc.js'), 'utf8');
const sections = readFileSync(join(root, 'public/assets/js/studio-patient-sections.js'), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));

function setup(returning = '', {drawer = false, finance = false, allocation = false, draft, approvedReturn} = {}) {
    const requests = [], drafts = [], nodes = {};
    let focused, destination;
    const element = (value = '') => Object.assign(new EventTarget(), {
        value, children: [], dataset: {},
        focus() { focused = this; },
        setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; },
        click() { this.dispatchEvent(Object.assign(new Event('click', {cancelable: true}), {button: 0})); },
        closest() { return null; },
        cloneNode() { return Object.assign(element(), {textContent:this.textContent}); },
        prepend(child) { this.children.unshift(child); },
        removeAttribute(name) { delete this[name]; },
        append(...children) { this.children.push(...children); },
        replaceChildren() { this.children = []; },
        querySelector(selector) {
            if (selector === 'a[href]') return this.children.flatMap(item => item.children).find(node => node.href);
            if (selector === 'button') return this.children[0]?.children[0];
            return nodes[selector] ??= element();
        }
    });
    const panel = element(), form = element();
    panel.dataset = {returned: returning ? '1' : '0', receiptHandoff: JSON.stringify({summary:'%COUNT% / %TOTAL%', none:'none',
        draft, sourceReview:'Review this charge', unavailable:'unavailable', applied:'applied', creditLeft:'credit', invalidSplit:'invalid', splitExcess:'Payment {payment} reduce by {excess}', changedSplit:'review', missingSplit:'missing invoice', failed:'failed', loadFailed:'load failed', loading:'loading', uncertain:'uncertain', incompatible:'incompatible', remaining:'due',
        fields:['patient_id', 'amount_original', 'exchange_rate', 'payment_method', 'notes', 'paid_date']}),
        financeUrl:'https://clinic.invalid/finance', draftUrl:'/finance/receipt-draft'};
    const fields = form.elements = {
        namedItem(key) { return this[key]; }, transaction_type:element('payment'), rendered_context:element('scope'),
        patient_id:element(returning), amount_original:element('74.00'), exchange_rate:element(''), payment_method:element('card'),
        notes:element('private reference'), paid_date:element('2026-09-11')
    };
    if (allocation) Object.assign(fields, {after_payment:element('distribute'), payment_preview:element('1')});
    fields.amount_original.type = fields.exchange_rate.type = 'number';
    form.dataset.baseCurrency = 'ILS';
    form.isConnected = true;
    form.closest = () => null;
    const offer = panel.querySelector('[data-invoice-offer]');
    offer.append({children:[element()]});
    offer.querySelector('a').dataset.creditBase = 'https://clinic.invalid/patient';
    const choose = panel.querySelector('[data-patient-statement]');
    choose.href = 'https://clinic.invalid/finance/statements?kind=patient&task=receive';
    const sandbox = {
        URL, URLSearchParams, Event, AbortController, setTimeout, clearTimeout,
        document:{createElement: () => element(), querySelectorAll:()=>[]}, location:{replace(url) { destination = url; }},
        fetch:(url, opts) => new Promise((resolve, reject) => requests.push({url, opts, reject,
            respond(data) { resolve({ok:true, json:async () => data}); }})),
        window:{StudioDigits: value => value.replace(/[٠-٩۰-۹]/gu, d => String(d.charCodeAt(0) & 15)), StudioCommand:{send:async (path, method, body, headers) => {
            drafts.push({path, method, body, headers});
            return {response:{ok:true}, result:{token:'a'.repeat(32), return_to:approvedReturn}};
        }}}
    };
    vm.runInNewContext(calculator.replace('import(', 'loadModule('), sandbox);
    vm.runInNewContext(source, sandbox);
    const app = {requests, drafts, form, fields, choose, focus:()=>focused, destination:()=>destination,
        node:key=>nodes['[data-invoice-' + key + ']'], first:()=>nodes.ul.querySelector('button'),
        pick(id) { fields.patient_id.value = id; fields.patient_id.dispatchEvent(new Event('change')); }};
    if (!drawer && !finance) return {...app, handoff:sandbox.window.initReceiptHandoff(form, panel)};

    let sync, hidden = true;
    const loads = [];
    const container = {querySelector:()=>panel, getAttribute:()=>String(hidden), querySelectorAll:()=>[form]};
    Object.assign(form, {id:'patientPaymentDrawerForm', matches:()=>true, getAttribute:()=>null, hasAttribute:()=>false,
        setAttribute(){}, removeAttribute(){}, querySelectorAll:()=>[],
        querySelector:selector=>selector.includes('amount_original') ? fields.amount_original :
            selector.includes('exchange_rate') ? fields.exchange_rate : null});
    panel.closest = () => form;
    panel.dataset.module = 'https://clinic.invalid/handoff.js?v=1';
    panel.querySelector('[data-invoice-status]').textContent = '';
    choose.hidden = panel.querySelector('[data-invoice-retry]').hidden = true;
    fields.patient_id.value = '7';
    Object.assign(sandbox.document, {querySelectorAll:()=>[], addEventListener(){},
        getElementById:id=>id === 'patientPaymentDrawer' ? container : null});
    sandbox.MutationObserver = class { constructor(fn) { sync = fn; } observe() {} };
    sandbox.loadModule = url => new Promise((resolve, reject) => loads.push({url, resolve, reject}));
    if (finance) {
        sandbox.window.loadReceiptHandoff(panel);
        return {...app, loads};
    }
    const workspace = readFileSync(join(root, 'public/assets/js/studio-patient-workspace.js'), 'utf8');
    vm.runInNewContext(workspace.replace('import(', 'loadModule('), sandbox);
    return {...app, loads, sandbox, toggle(show) {
        hidden = !show;
        if (show) sandbox.window.initFinanceCalculators(container);
        sync();
    }};
}

const page = (patient, overrides = {}) => ({patient, count:101, page:1, pages:2, total:'350.01', currency:'ILS',
    uncertain:false, incompatible:false, rows:[{id:81, eligible:true, number:'INV-81', date:'2026-09-01', due:'15.50'}], ...overrides});

test('existing credit precedes new money, clears on change and never links finance-only users', async () => {
    const app = setup('', {allocation:true});
    const offer = app.node('offer'), apply = offer.querySelector('a');
    const creditOffer = {patient:7, targets:[81], unit:'ILS', available:'130.00', canApply:true};
    app.pick('7');
    app.requests[0].respond(page(7, {creditOffer}));
    await settle();
    assert.equal(app.form.children[0], offer);
    assert.equal(offer.hidden, false);
    assert.equal(apply.href, 'https://clinic.invalid/patient/7/credit?invoice=81');
    assert.equal(offer.querySelector('bdi').textContent, '130.00 ILS');
    offer.querySelector('button').click();
    assert.equal(app.focus(), app.fields.amount_original);
    assert.equal(app.fields.amount_original.value, '74.00');
    app.choose.click();
    assert.equal(app.focus().href, 'https://clinic.invalid/patient/7/credit?invoice=81');
    app.node('next').click();
    app.requests[1].respond(page(7, {page:2, rows:[{...invoices[0], id:2}, invoices[1]],
        creditOffer:{...creditOffer, targets:[2,9], available:null}}));
    await settle();
    assert.equal(app.focus().href, 'https://clinic.invalid/patient/7/credit?invoice=2');
    assert.equal(apply.href, app.focus().href);
    assert.equal(offer.querySelector('bdi').textContent, 'unavailable');
    app.pick('8');
    assert.equal(offer.hidden, true);
    assert.equal(apply.href, undefined);
    app.requests[2].respond(page(8, {creditOffer:{...creditOffer, patient:8, canApply:false}}));
    await settle();
    assert.equal(offer.hidden, false);
    assert.equal(apply.hidden, true);
    assert.equal(apply.href, undefined);
    app.pick('9');
    app.requests[3].respond(page(9, {creditOffer}));
    await settle();
    assert.equal(offer.hidden, true);
});

test('source warning follows only the affected invoice without preventing distribution', async () => {
    const app = setup('', {allocation:true});
    app.pick('7');
    app.requests[0].respond(page(7, {rows:[{...invoices[0], source_review:true}, invoices[1]]}));
    await settle();
    assert.match(app.node('status').textContent, /Review this charge/);
    assert.match(app.node('rows').children[0].textContent, /Review this charge/);
    assert.doesNotMatch(app.node('rows').children[1].textContent, /Review this charge/);
    assert.equal(app.node('distribution').disabled, false);
});

test('distribution follows verified invoices and cannot carry over to a different patient', async () => {
    const app = setup('', {allocation:true});
    app.pick('7');
    app.requests[0].respond(page(7));
    await settle();
    assert.equal(app.node('distribution').disabled, false);
    assert.equal(app.choose.hidden, false);
    app.fields.payment_method.value = 'check';
    app.form.dispatchEvent(new Event('change'));
    assert.equal(app.node('distribution').disabled, true);
    assert.equal(app.choose.hidden, false);
    app.fields.payment_method.value = 'cash';
    app.form.dispatchEvent(new Event('change'));
    assert.equal(app.node('distribution').disabled, false);
    app.pick('8');
    assert.equal(app.node('distribution').disabled, true);
    app.requests[1].respond(page(8, {count:0, rows:[]}));
    await settle();
    assert.equal(app.node('distribution').hidden, true);
});

const invoices = [
    {id:8, number:'INV-8', due:'500.00', eligible:true},
    {id:9, number:'INV-9', due:'1000.00', eligible:true},
    {id:10, number:'INV-10', due:'8.00', eligible:true},
].map(row => ({date:'2026-10-01', ...row}));

test('suggests oldest eligible amounts, retains edits, checks cents and allows explicit credit', async () => {
    const app = setup('', {allocation:true});
    app.fields.amount_original.value = '700.00';
    app.pick('7');
    const submit = () => app.form.dispatchEvent(new Event('submit', {cancelable:true}));
    assert.equal(submit(), false);
    assert.equal(app.requests[0].url.searchParams.get('distribute'), '1');
    app.requests[0].respond(page(7, {rows:[{...invoices[0], id:6, eligible:false}, ...invoices]}));
    await settle();
    const rows = app.node('rows').children;
    const [first, second, third] = rows.map(row => row.children[0]);
    assert.deepEqual([first.value,second.value,third.value], ['500.00','200.00','']);
    assert.equal(rows[2].hidden, true);
    app.node('more').click();
    assert.equal(app.focus(), third);
    assert.equal(rows[2].hidden, false);
    const edit = (field,value) => {
        field.value = value;
        field.dispatchEvent(new Event('input'));
        app.form.dispatchEvent(new Event('input'));
    };
    edit(first, '٤٠٠٫٠٠');
    edit(second, '400.00');
    assert.match(app.node('summary').textContent, /Payment .*700\.00 ILS.*reduce by .*100\.00 ILS/);
    assert.equal(submit(), false);
    edit(second, '299.99');
    assert.equal(app.node('credit').value, '0.01');
    assert.equal(submit(), true);
    assert.equal(first.value, '400.00');
    assert.equal(first.name, 'distribution[rows][8][amount]');
    assert.equal(rows[1].children[1].value, '1000.00');
    assert.equal(third.name, '');
    edit(third, '0.001');
    assert.equal(submit(), false);
    edit(third, '0.02');
    assert.equal(submit(), false);
    edit(third, '0.01');
    assert.equal(app.node('credit').value, '0.00');
    edit(app.fields.amount_original, '600.00');
    assert.equal(submit(), false);
    assert.equal(first.value, '400.00');
    app.fields.after_payment.value = 'credit';
    app.form.dispatchEvent(new Event('change'));
    assert.equal(app.node('editor').disabled, true);
    assert.equal(submit(), true);
    app.fields.after_payment.value = 'distribute';
    app.form.dispatchEvent(new Event('change'));
    app.node('suggest').click();
    assert.equal(second.value,'100.00');
    assert.equal(submit(), true);
});

test('missing or ineligible saved invoices cannot silently become leftover credit', async () => {
    for (const rows of [invoices.slice(1), [{...invoices[0], eligible:false}, ...invoices.slice(1)]]) {
        const app = setup('7', {allocation:true, draft:{patient:'7', rows:{8:{amount:'40.00'},9:{amount:'20.00'}}}});
        app.fields.amount_original.value = '60.00';
        app.requests[0].respond(page(7, {rows}));
        await settle();
        const submit = () => app.form.dispatchEvent(new Event('submit', {cancelable:true}));
        assert.equal(submit(), false);
        assert.equal(app.node('credit').value, '');
        assert.equal(app.node('summary').textContent, 'missing invoice');
        assert.equal(app.node('rows').children[0].children[0].value, '20.00');
        app.node('suggest').click();
        assert.equal(submit(), true);
        assert.equal(app.node('credit').value, '0.00');
    }
});

test('retry keeps entered amounts against fresh dues without silently moving them', async () => {
    const app = setup('7', {allocation:true, draft:{patient:'7', rows:{8:{due:'600.00',amount:'550.00'}}}});
    app.fields.amount_original.value = '600.00';
    app.requests[0].respond(page(7, {rows:invoices}));
    await settle();
    assert.equal(app.node('rows').children[0].children[0].value, '550.00');
    assert.equal(app.node('rows').children[1].children[0].value, '');
    assert.equal(app.form.dispatchEvent(new Event('submit', {cancelable:true})), false);
    assert.match(app.node('status').textContent, /review/);
});

for (const failure of ['offline','wrong patient','restored']) {
    test(failure + ' requires explicit credit or a new verified invoice lookup', async () => {
        const draft = failure === 'restored' ? {patient:'7', rows:{8:{amount:'22.00',due:'500.00'}}} : null;
        const app = setup('', {allocation:true, draft});
        const submit = () => app.form.dispatchEvent(new Event('submit', {cancelable:true}));
        app.pick('7');
        if (failure === 'wrong patient') app.requests[0].respond(page(8));
        else app.requests[0].reject(Error('offline'));
        await settle();
        assert.equal(app.node('retry').hidden, false);
        assert.equal(app.node('fallback').hidden, false);
        assert.equal(submit(), false);
        assert.equal(app.focus(), app.node('separate'));
        app.node('separate').checked = true;
        assert.equal(submit(), true);
        app.node('retry').click();
        assert.equal(submit(), false);
        app.requests[1].respond(page(7, {rows:invoices}));
        await settle();
        assert.equal(app.node('separate').disabled, true);
        assert.equal(app.node('separate').checked, false);
        assert.equal(app.node('rows').children[0].children[0].value, draft ? '22.00' : '74.00');
        assert.equal(submit(), true);
        app.fields.patient_id.value = '9';
        assert.equal(submit(), false);
    });
}

test('payment fallback requires consent and clears it across type changes before import and after failure', async () => {
    const app = setup('', {finance:true, allocation:true});
    const submit = () => app.form.dispatchEvent(new Event('submit', {cancelable:true}));
    const type = app.fields.transaction_type;
    const separate = app.node('separate');
    for (const failed of [false, true]) {
        if (failed) {
            app.loads[0].reject(new Error('offline'));
            await settle();
        }
        assert.equal(submit(), false);
        separate.checked = true;
        assert.equal(submit(), true);
        type.value = 'invoice';
        type.dispatchEvent(new Event('change'));
        assert.equal(separate.disabled, true);
        assert.equal(app.fields.payment_preview.disabled, true);
        assert.equal(separate.checked, false);
        assert.equal(submit(), true);
        type.value = 'payment';
        type.dispatchEvent(new Event('change'));
    }
    app.node('retry').click();
    assert.match(app.loads[1].url, /retry=1/);
});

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

test('drawer normalizes local decimals before focus, through failed import and retry, with one listener', async () => {
    const app = setup('', {drawer:true});
    const {amount_original:amount, exchange_rate:rate} = app.fields;
    const input = (field, value, expected) => {
        assert.equal(field.type, 'text');
        assert.equal(field.inputMode, 'decimal');
        field.value = value;
        field.selectionStart = 2;
        field.dispatchEvent(new Event('input'));
        assert.equal(field.value, expected);
        assert.equal(field.selectionStart, 2);
    };
    const {getEventListeners} = require('node:events');
    const digits = app.sandbox.window.StudioDigits;
    delete app.sandbox.window.StudioDigits;
    app.toggle(true);
    input(amount, '٢٣٫٤٥', '23.45');
    app.sandbox.window.StudioDigits = digits;
    const count = getEventListeners(amount, 'input').length;
    app.loads[0].reject(new Error('offline'));
    await settle();
    input(rate, '۳٫۷۷', '3.77');
    for (const field of [amount, rate]) {
        const valid = new RegExp('^(?:' + field.pattern + ')$');
        assert.ok(valid.test(field.value));
        for (const invalid of ['-1','1.234','1e2','1.']) assert.ok(!valid.test(invalid));
        assert.equal(valid.test('0.00'), field === amount);
    }
    app.node('retry').click();
    app.loads[1].resolve();
    await settle();
    assert.equal(getEventListeners(amount, 'input').length, count);
    assert.equal(amount.value, '23.45');
    input(amount, '12.75', '12.75');
    app.requests[0].respond(page(7));
    await settle();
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

async function ledgerDrawer({paged=false, restored='', proceed=false, send} = {}) {
    const app = setup('', {drawer:true});
    const {sandbox, fields} = app;
    const {document, window, location} = sandbox;
    const applied = {q:'PGTEST',start:'',end:''}, filters = {...applied};
    const base = 'patient/7?tab=finances';
    const ref = 'b'.repeat(32);
    const origin = base + (paged ? '&ledger_sort=2&ledger_dir=asc' : '') + '&history_ref=' + ref + (paged ? '&ledger_page=2' : '');
    const workspace = Object.assign(new EventTarget(), {dataset:{patientReturnBase:'patient/7'},querySelector(){},
        querySelectorAll:key=>key === '.tab-button' ? [{dataset:{patientTab:'finances'},getAttribute:()=> 'true'}] : []});
    const panel = {dataset:{historyRef:ref, historyReference:'/patient/7/history-reference'}};
    if (restored) panel.dataset.ledgerDraft = JSON.stringify({...filters,q:'pending'});
    const ids = {'finances-content':panel, patientPaymentDrawerForm:app.form,
        'ledger-pages':paged ? Object.assign(new EventTarget(), {dataset:{ledgerReturn:origin}}) : null,
        historySearch:{},startDate:{},endDate:{}};
    const calls = [], notices = [];
    fields.return_to = {value:'', hasAttribute:()=>false};
    Object.assign(document, {getElementById:id=>ids[id],querySelector:key=>key === '.patient-workspace' ? workspace : {content:'scope',dataset:{}},
        querySelectorAll:key=>key === '[data-patient-return]' ? [fields.return_to] : []});
    Object.assign(location, {href:'https://clinic.invalid/' + origin + (restored ? '&ledger_draft=' + restored : '')});
    Object.assign(window, {addEventListener(){},StudioHeaders:{'X-Studio-Context':'scope'},
        StudioDialogs:{confirm:async()=>proceed,notice:()=>notices.push(true)}});
    window.StudioCommand.send = async (path,method,body) => {
        calls.push({path,method,body});
        if (send) return send(path,body);
        return {response:{ok:true},result:path === panel.dataset.historyReference
            ? {history_ref:'c'.repeat(32)} : {token:'a'.repeat(32),return_to:body.get('return_to')}};
    };
    sandbox.historyFilters = defaults => ({...(defaults ? applied : filters)});
    sandbox.MutationObserver = class {observe(){}};
    vm.runInNewContext(sections, sandbox);
    app.toggle(true);
    app.loads[0].resolve();
    await settle();
    app.requests[0].respond(page(7));
    await settle();
    app.choose.click();
    return {...app,origin,base,filters,calls,notices,workspace};
}

test('drawer uses opaque live filters or pending edits while retaining applied sort and page', async () => {
    for (const paged of [false,true]) {
        for (const change of ['unchanged','new','clear','restored']) {
            const restored = change === 'restored' ? 'd'.repeat(32) : '';
            const app = await ledgerDrawer({paged,restored});
            if (change === 'new') Object.assign(app.filters,{q:'PGTEST-43',start:'2026-10-01'});
            if (change === 'clear') app.filters.q = '';
            if (restored) app.filters.q = 'pending';
            app.first().click();
            await settle();
            if (change === 'new') {
                const capture = app.calls.shift();
                assert.equal(capture.path, '/patient/7/history-reference');
                assert.equal(capture.method, 'POST');
                assert.deepEqual(Object.fromEntries(capture.body), {...app.filters,rendered_context:'scope'});
            }
            assert.equal(app.calls.length, 1);
            const expected = change === 'unchanged' ? app.origin : restored ? app.origin + '&ledger_draft=' + restored :
                paged ? app.origin + '&ledger_draft=' + (change === 'clear' ? 'clear' : 'c'.repeat(32)) :
                app.base + (change === 'clear' ? '' : '&history_ref=' + 'c'.repeat(32));
            assert.equal(app.calls[0].body.get('return_to'), expected);
            assert.equal(new URL(app.destination()).searchParams.get('return_to'), expected);
            assert.doesNotMatch(app.destination(), /PGTEST|2026-/);
            assert.equal(app.fields.return_to.value, app.origin);
        }
    }
});

test('drawer reference denial or cancelled fallback preserves selection and allows retry', async () => {
    for (const status of [403,500]) {
        let fail = true;
        const app = await ledgerDrawer({proceed:status === 403,send:(path,body)=>fail
            ? {response:{ok:false,status},result:{}}
            : {response:{ok:true},result:{history_ref:'c'.repeat(32),token:'a'.repeat(32),return_to:body.get('return_to')}}});
        app.filters.q = 'new';
        app.first().click();
        await settle();
        assert.equal(app.destination(), undefined);
        assert.equal(app.form.inert, false);
        assert.equal(app.notices.length, Number(status === 403));
        assert.equal(app.fields.amount_original.value, '74.00');
        assert.notEqual(app.node('status').textContent, 'loading');
        fail = false;
        app.first().click();
        await settle();
        assert.deepEqual(app.calls.map(call=>call.path), ['/patient/7/history-reference','/patient/7/history-reference','/finance/receipt-draft']);
        assert.equal(new URL(app.destination()).searchParams.get('return_to'), app.base + '&history_ref=' + 'c'.repeat(32));
    }
});

test('explicit fallback on malformed reference retains the applied page without leaking pending filters', async () => {
    const app = await ledgerDrawer({paged:true,proceed:true,send:(path,body)=>({
        response:{ok:true},result:{history_ref:'bad',token:'a'.repeat(32),return_to:body.get('return_to')}
    })});
    app.filters.q = 'private';
    app.first().click();
    await settle();
    assert.equal(app.calls.length, 2);
    assert.equal(new URL(app.destination()).searchParams.get('return_to'), app.origin);
    assert.doesNotMatch(app.destination(), /private/);
});

test('closed drawer or superseded filters cannot stage or navigate a stale invoice', async () => {
    for (const step of ['history','draft']) for (const cancel of ['close','edit']) {
        let resolve;
        const delayed = new Promise(done=>{resolve=done;});
        const response = {response:{ok:true},result:{history_ref:'a'.repeat(32),token:'b'.repeat(32)}};
        const app = await ledgerDrawer({send:path=>path.includes(step) ? delayed : response});
        app.filters.q = 'new';
        app.first().click();
        await settle();
        if (cancel === 'close') app.toggle(false);
        else app.workspace.dispatchEvent(new Event('input'));
        resolve(response);
        await settle();
        assert.equal(app.calls.length, step === 'history' ? 1 : 2);
        assert.equal(app.form.inert, false);
        assert.equal(app.destination(), undefined);
    }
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
        assert.equal(app.node('retry').hidden, expected === 'none');
        assert.equal(app.node('review').hidden, false);
    }
});

for (const locale of ['en', 'ar']) test(locale + ' scoped credit links and finance-only focus', () => {
    const render = mode => execFileSync('php', [join(root, 'tests/_support/fixtures/FinanceReceiptPresenter.php'), locale, mode], {encoding:'utf8'});
    assert.match(render('visit-credit'), /patient\/42\/credit\?invoice=17"/);
    const allowed = render('receive-credit');
    assert.match(allowed, /aria-describedby="receive-patient receive-invoice-17"\s+data-credit-offer[^>]*autofocus/);
    const restricted = render('receive-restricted');
    assert.doesNotMatch(restricted, /patient\/42\/credit|currency mismatch|اختلاف العملات/);
    assert.match(restricted, locale === 'en' ? /Current balance unavailable/ : /الرصيد الحالي غير متاح/);
    assert.match(restricted, /class="button primary"[^>]*#record-payment" autofocus/);
    assert.equal(restricted.match(/autofocus/g).length, 1);
});

for (const locale of ['en', 'ar']) test(locale + ' existing payment form receives only the compatible draft', () => {
    const html = execFileSync('php', [join(root, 'tests/_support/fixtures/FinanceReceiptPresenter.php'), locale, 'receipt-draft'],
        {encoding:'utf8'}).split('<form id="invoicePaymentForm"')[1].split('</form>')[0];
    assert.match(html, /type="radio" name="payment_method" required value="card"\s+checked/);
    assert.equal(html.match(/name="payment_method"[^>]*checked/g).length, 1);
    for (const value of ['value="25.35"', 'value="USD" selected', 'value="3.77"',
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
    assert.equal(html.match(/type="radio" name="payment_method" required/g).length, 5);
    assert.doesNotMatch(html, /name="payment_method"[^>]*checked/);
});
