'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const scriptPath = path.join(__dirname, '../../public/assets/js/studio-money.js');
const scriptSource = fs.readFileSync(scriptPath, 'utf8');

function makeNode(tag = 'div') {
    const node = {
        tagName: tag.toUpperCase(),
        textContent: '',
        className: '',
        dataset: {},
        attributes: {},
        children: [],
        hidden: false,
        open: false,
        listeners: {},
        value: '100',
        append(...items) {
            for (const item of items) {
                if (item && item.isFragment) {
                    this.children.push(...item.children);
                } else {
                    this.children.push(typeof item === 'string' ? { textContent: item, children: [] } : item);
                }
            }
        },
        replaceChildren(...items) {
            this.children = [];
            this.append(...items);
        },
        setAttribute(k, v) { this.attributes[k] = String(v); },
        getAttribute(k) { return this.attributes[k]; },
        removeAttribute(k) { delete this.attributes[k]; },
        addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); },
        querySelector() { return makeNode(); },
        querySelectorAll() { return []; },
        closest() { return makeNode('table'); },
        contains() { return false; },
        remove() {},
        focus() {},
        showModal() { this.open = true; },
        close() { this.open = false; },
    };
    return node;
}

function textOf(node) {
    if (!node) return '';
    return [node.textContent || '', ...(node.children || []).map(textOf)].join(' ').replace(/\s+/g, ' ').trim();
}

async function runLocale(locale, observe = false, focusDate = false) {
    const ar = locale === 'ar';
    const labels = ar
        ? {
            showing: 'عرض', of: 'من', open: 'فتح', review: 'مراجعة', edit: 'تعديل', delete: 'حذف',
            amount: 'المبلغ', originalAmount: 'المبلغ الأصلي', linkedRefund: 'المبلغ المسترد',
            linkedVoid: 'المبلغ الملغى', netReceived: 'الصافي المقبوض', reference: 'المرجع', date: 'التاريخ',
            patient: 'المريض', empty: 'فارغ', loading: 'جارٍ التحميل', failed: 'فشل', denied: 'مرفوض',
            previousResults: '', statsFailed: 'summary unavailable', payment: 'دفع',
        }
        : {
            showing: 'Showing', of: 'of', open: 'Open', review: 'Review', edit: 'Edit', delete: 'Delete',
            amount: 'Amount', originalAmount: 'Original Amount', linkedRefund: 'Amount refunded',
            linkedVoid: 'Amount voided', netReceived: 'Net received', reference: 'Reference', date: 'Date',
            patient: 'Patient', empty: 'Empty', loading: 'Loading', failed: 'Failed', denied: 'Denied',
            previousResults: '', statsFailed: 'summary unavailable', payment: 'Pay',
        };
    const statuses = ar
        ? { paid: 'مدفوع', void: 'ملغى', partially_refunded: 'رُدّ جزء من المبلغ', refunded: 'رُدّ المبلغ بالكامل', unknown: 'غير متوفر' }
        : { paid: 'Paid', void: 'Void', partially_refunded: 'Partially refunded', refunded: 'Refunded in full', unknown: 'Unavailable' };

    const sampleRows = [
        {
            id: 554, transaction_id: 'REC-WALK-PARTIAL', patient_name: 'Kareem Saeed', patient_number: 'WALK-P-001',
            transaction_type: 'payment', amount: 200, amount_formatted: '200.00 ILS',
            payment_status: 'partially_refunded', payment_status_label: statuses.partially_refunded,
            receipt_refunded_formatted: '50.00 ILS', receipt_net_formatted: '150.00 ILS',
            can_record_payment: false, created_at: '2026-12-23 06:08:00', created_at_formatted: '23/12/2026',
        },
        {
            id: 555, transaction_id: 'REC-WALK-VOID', patient_name: 'Kareem Saeed', patient_number: 'WALK-P-001',
            transaction_type: 'payment', amount: 200, amount_formatted: '200.00 ILS',
            payment_status: 'void', payment_status_label: ar ? 'أُلغيت الدفعة ولم يُردّ أي مبلغ' : 'Voided — no money was returned',
            receipt_voided_formatted: '200.00 ILS', receipt_net_formatted: '0.00 ILS',
            can_record_payment: false, created_at: '2026-12-23 06:10:00', created_at_formatted: '23/12/2026',
        },
        {
            id: 556, transaction_id: 'REC-WALK-UNKNOWN', patient_name: 'Kareem Saeed', patient_number: 'WALK-P-001',
            transaction_type: 'payment', amount: 200, amount_formatted: '200.00 ILS',
            payment_status: 'unknown', payment_status_label: statuses.unknown,
            receipt_net_formatted: statuses.unknown,
            can_record_payment: false, created_at: '2026-12-23 06:12:00', created_at_formatted: '23/12/2026',
        },
        {
            id: 557, transaction_id: 'REC-NORMAL', patient_name: 'Kareem Saeed', patient_number: 'WALK-P-001',
            transaction_type: 'payment', amount: 100, amount_formatted: '100.00 ILS',
            payment_status: 'paid', can_record_payment: false,
            created_at: '2026-12-23 06:14:00', created_at_formatted: '23/12/2026',
        },
    ];

    const statsUrl = '/finance/stats?start_date=2026-12-01&end_date=2026-12-25';
    const configNode = {
        textContent: JSON.stringify({
            mode: 'ledger', dataUrl: '/finance/getFinancesData', base: '/finance', statsUrl,
            currencyUnknown: 'UNK', permissions: { view: true, edit: false, delete: false, export: observe },
            types: { payment: 'Payment' }, statuses, labels, access: {},
        }),
    };
    const fakeTable = Object.assign(makeNode('table'), { tHead: { rows: [{ cells: new Array(7) }] } });
    const tbody = Object.assign(makeNode('tbody'), { closest: () => fakeTable });
    const drawerIdentity = makeNode('div');
    const drawerFacts = makeNode('dl');
    const drawerActions = makeNode('div');
    const drawer = makeNode('dialog');
    drawer.querySelector = (sel) => {
        if (sel === '[data-money-record-identity]') return drawerIdentity;
        if (sel === '.money-record-facts') return drawerFacts;
        if (sel === '.money-record-actions') return drawerActions;
        return makeNode();
    };
    const byId = {
        'money-workspace-config': configNode,
        'money-rows': tbody,
        'money-record-drawer': drawer,
        'money-confirm': makeNode('dialog'),
        'money-search': Object.assign(makeNode('input'), { value: '' }),
        'money-length': Object.assign(makeNode('select'), { value: '100' }),
        'money-order': Object.assign(makeNode('select'), { value: '0:desc' }),
    };
    const feedback = makeNode('p');
    const workspace = makeNode('div');
    const queryMap = {
        '.money-ledger-panel>.money-feedback': feedback,
        '.money-results': makeNode(),
        '.money-retry': makeNode('button'),
        '.money-stats-feedback': makeNode('p'),
        '.money-stats-retry': makeNode('button'),
        '[data-money-range]': makeNode('span'),
        '[data-money-page]': makeNode('span'),
        '[data-money-prev]': makeNode('button'),
        '[data-money-next]': makeNode('button'),
        '.money-workspace': workspace,
        'meta[name=csrf-name]': { content: 'csrf_test' },
        'meta[name=csrf-header]': { content: 'X-CSRF-TOKEN' },
        'meta[name=csrf-token]': { content: 'tok' },
        '[data-money-export]': null,
        '[data-money-print]': observe ? makeNode('button') : null,
        '[data-payout-reviews]': null,
        '#money-order': byId['money-order'],
        '#money-status': null,
    };

    let notify, disconnected = false, debounce, reveal;
    const calls = [], frames = [];
    const sandbox = {
        console, URL, URLSearchParams, AbortSignal, DOMException, Promise, Set, Map, JSON, Number, String, Array, Object, Error, RegExp, Math,
        location: { href: 'https://clinic.test/finance?start_date=2026-12-01&end_date=2026-12-25&day_page=2' },
        getSelection: () => '',
        AbortController: class { constructor() { this.signal = { aborted: false, reason: null, addEventListener() {} }; } abort(r) { this.signal.aborted = true; this.signal.reason = r; } },
        setTimeout: () => 0,
        clearTimeout: () => {},
        encodeURIComponent,
        fetch: async url => url === statsUrl ? {
            status: 403, redirected: false, json: async () => ({error:'TEAM_SUMMARY_FORBIDDEN'}),
        } : ({
            ok: true, status: 200, redirected: false,
            async json() { return { draw: 1, recordsTotal: sampleRows.length, recordsFiltered: sampleRows.length, data: sampleRows }; },
        }),
        window: {
            requestAnimationFrame(fn) { frames.push(fn); },
            StudioGrid: {refresh() { frames.push(() => { queryMap['.money-results'].scrollTop = 600; }); }},
            StudioHeaders: { 'X-Studio-Context': 'synthetic-clinic' },
            StudioLoading: { begin: () => () => {} },
            addEventListener() {},
        },
        document: {
            activeElement: null,
            documentElement: { hidden: false },
            getElementById: (id) => byId[id] || null,
            querySelector: (sel) => Object.prototype.hasOwnProperty.call(queryMap, sel) ? queryMap[sel] : null,
            querySelectorAll: () => [],
            createElement: (tag) => makeNode(tag),
            createDocumentFragment: () => {
                const frag = { isFragment: true, children: [], append(...items) { this.children.push(...items); } };
                return frag;
            },
            addEventListener() {},
        },
    };
    if (observe) {
        const panel = queryMap['.money-summary-panel'] = makeNode('section');
        sandbox.window.IntersectionObserver = class {
            constructor(callback) { notify = isIntersecting => callback([{ isIntersecting }]); }
            observe(target) { assert.equal(target, panel); }
            disconnect() { disconnected = true; }
        };
        sandbox.setTimeout = (fn, ms) => {
            if (ms === 300) debounce = fn;
            if (ms === 250) reveal = fn;
            return 1;
        };
        const fetch = sandbox.fetch;
        sandbox.fetch = url => { calls.push(url); return fetch(url); };
    }
    sandbox.globalThis = sandbox;
    vm.runInNewContext(scriptSource, sandbox, { filename: scriptPath });

    if (observe) {
        notify(false);
        await new Promise(setImmediate);
        const rowsUrl = '/finance/getFinancesData';
        assert.deepEqual(calls, [rowsUrl]);
        queryMap['.money-results'].scrollTop = 1800;
        const search = byId['money-search'];
        search.value = 'filtered';
        search.listeners.input[0]();
        const panel = queryMap['.money-summary-panel'];
        const date = makeNode('input');
        panel.querySelector = () => date;
        date.value = '2026-12-27'; // Unsubmitted edits must not change the requested period.
        notify(true);
        if (focusDate) {
            panel.listeners.focusin[0]();
            notify(false);
        }
        assert.deepEqual(calls, [rowsUrl]);
        const filtered = debounce();
        notify(true);
        if (focusDate) notify(false);
        assert.deepEqual(calls, [rowsUrl, rowsUrl]);
        await filtered;
        assert.equal(queryMap['.money-results'].scrollTop, 0, 'new filter starts at the first record');
        if (!focusDate) {
            assert.deepEqual(calls, [rowsUrl, rowsUrl]);
            reveal();
        }
        assert.deepEqual(calls, [rowsUrl, rowsUrl, statsUrl]);
        assert.equal(disconnected, true);
        notify(true);
        assert.equal(calls.length, 3);
        queryMap['.money-results'].scrollTop = 1800;
        await queryMap['.money-retry'].listeners.click[0]();
        assert.equal(frames.length, 2);
        frames.shift()();
        assert.equal(queryMap['.money-results'].scrollTop, 600);
        frames.shift()();
        assert.equal(queryMap['.money-results'].scrollTop, 1800, 'same-page refresh retains the mobile reading position');
    }
    await new Promise((resolve, reject) => {
        setImmediate(() => {
            try {
                assert.equal(queryMap['.money-stats-feedback'].textContent, labels.statsFailed);
                assert.equal(tbody.children.length, 4, `${locale}: expected 4 ledger rows`);
                const partialRowText = textOf(tbody.children[0]);
                const voidRowText = textOf(tbody.children[1]);
                const unknownRowText = textOf(tbody.children[2]);
                const normalRowText = textOf(tbody.children[3]);

                assert.match(partialRowText, /200\.00 ILS/);
                assert.match(partialRowText, /50\.00 ILS/);
                assert.match(partialRowText, /150\.00 ILS/);
                assert.ok(partialRowText.includes(statuses.partially_refunded), `${locale}: partial status missing`);
                assert.ok(!partialRowText.includes(statuses.paid), `${locale}: partial row must not say Paid`);

                // BiDi isolation: <small> wrapper must NOT carry dir="ltr"; monetary value must sit inside <bdi dir="ltr">.
                const partialSmalls = tbody.children[0].children[3].children.filter((n) => n.tagName === 'SMALL');
                assert.equal(partialSmalls.length, 2, `${locale}: expected refund and net small lines`);
                for (const sm of partialSmalls) {
                    assert.notEqual(sm.dir, 'ltr', `${locale}: small wrapper must not force dir=ltr on localized label`);
                    const bdi = (sm.children || []).find((n) => n.tagName === 'BDI');
                    assert.equal(bdi.className, 'money-native-amount', 'keep digits and currency on the same line');
                    assert.ok(bdi && bdi.dir === 'ltr', `${locale}: monetary substring must be isolated in <bdi dir="ltr">`);
                }

                const voidSmalls = tbody.children[1].children[3].children.filter((n) => n.tagName === 'SMALL');
                assert.equal(voidSmalls.length, 1, `${locale}: expected net small line on void row`);
                assert.notEqual(voidSmalls[0].dir, 'ltr', `${locale}: void net small wrapper must not force dir=ltr`);
                const voidBdi = (voidSmalls[0].children || []).find((n) => n.tagName === 'BDI');
                assert.ok(voidBdi && voidBdi.dir === 'ltr' && voidBdi.textContent === '0.00 ILS', `${locale}: void net must be isolated in <bdi dir="ltr">`);

                const unkSmalls = tbody.children[2].children[3].children.filter((n) => n.tagName === 'SMALL');
                assert.equal(unkSmalls.length, 1, `${locale}: expected unavailable small line on unknown row`);
                assert.notEqual(unkSmalls[0].dir, 'ltr', `${locale}: unknown small wrapper must not force dir=ltr`);
                const unkBdi = (unkSmalls[0].children || []).find((n) => n.tagName === 'BDI');
                assert.ok(unkBdi && unkBdi.dir !== 'ltr', `${locale}: localized unavailable text must not force dir=ltr`);

                assert.match(voidRowText, /200\.00 ILS/);
                assert.match(voidRowText, /0\.00 ILS/);
                assert.ok(voidRowText.includes(sampleRows[1].payment_status_label), `${locale}: void status missing`);
                assert.ok(!voidRowText.includes(statuses.paid), `${locale}: void row must not say Paid`);

                assert.ok(unknownRowText.includes(statuses.unknown), `${locale}: unknown row must show unavailable`);
                assert.ok(!unknownRowText.includes(statuses.void), `${locale}: unknown row must not guess Void`);
                assert.ok(!unknownRowText.includes(statuses.paid), `${locale}: unknown row must not guess Paid`);

                assert.match(normalRowText, /100\.00 ILS/);
                assert.ok(normalRowText.includes(statuses.paid), `${locale}: normal row retains Paid`);

                // Verify drawer renders original, refunded/voided, net, and effective status via open click.
                const clickHandlers = tbody.listeners.click || [];
                assert.ok(clickHandlers.length > 0, `${locale}: missing row click handler`);
                const makeTarget = (rowId, idx) => ({
                    closest(sel) {
                        if (sel === '[data-money-review]' || sel === 'a,button') return { dataset: { moneyReview: String(rowId) }, tagName: 'BUTTON', isConnected: true };
                        if (sel === 'tr[data-review-key]') return { dataset: { reviewKey: String(idx) } };
                        return null;
                    },
                });
                clickHandlers[0]({ target: makeTarget(554, 0), button: 0, preventDefault() {} });
                const links = drawerActions.children.filter(node => node.href);
                assert.equal(links.length, 1, 'A viewer may only open the record');
                const documentUrl = new URL(links[0].href);
                assert.equal(documentUrl.pathname, '/finance/554');
                assert.equal(documentUrl.searchParams.get('return_to'), 'finance?start_date=2026-12-01&end_date=2026-12-25&day_page=2');
                const partialDrawerText = textOf(drawerIdentity) + ' | ' + textOf(drawerFacts);
                assert.ok(partialDrawerText.includes(statuses.partially_refunded), `${locale}: drawer partial status missing`);
                assert.ok(partialDrawerText.includes(labels.originalAmount), `${locale}: drawer original label missing`);
                assert.ok(partialDrawerText.includes(labels.linkedRefund), `${locale}: drawer refund label missing`);
                assert.ok(partialDrawerText.includes(labels.netReceived), `${locale}: drawer net label missing`);
                assert.match(partialDrawerText, /200\.00 ILS/);
                assert.match(partialDrawerText, /50\.00 ILS/);
                assert.match(partialDrawerText, /150\.00 ILS/);

                clickHandlers[0]({ target: makeTarget(555, 1), button: 0, preventDefault() {} });
                const voidDrawerText = textOf(drawerIdentity) + ' | ' + textOf(drawerFacts);
                assert.ok(voidDrawerText.includes(labels.linkedVoid), `${locale}: drawer void amount label missing`);
                assert.match(voidDrawerText, /0\.00 ILS/);
                assert.ok(voidDrawerText.includes(sampleRows[1].payment_status_label), `${locale}: drawer void status missing`);

                clickHandlers[0]({ target: makeTarget(556, 2), button: 0, preventDefault() {} });
                const unknownDrawerText = textOf(drawerIdentity) + ' | ' + textOf(drawerFacts);
                assert.ok(unknownDrawerText.includes(statuses.unknown), `${locale}: drawer unknown status missing`);
                assert.ok(!unknownDrawerText.includes(statuses.void), `${locale}: drawer must not guess Void`);

                resolve();
            } catch (err) {
                reject(err);
            }
        });
    });
    if (observe) {
        const retry = queryMap['.money-stats-retry'];
        assert.equal(retry.hidden, false);
        const panel = queryMap['.money-summary-panel'];
        const date = panel.querySelector('input');
        date.focus = () => { sandbox.document.activeElement = date; };
        sandbox.document.activeElement = retry;
        assert.equal(panel.getAttribute('data-stats-ready'), undefined);
        let complete, prints = 0;
        sandbox.fetch = () => new Promise(resolve => { complete = resolve; });
        sandbox.print = () => { prints++; };
        retry.focus = () => { sandbox.document.activeElement = retry; };
        const button = queryMap['[data-money-print]'];
        const printPage = () => button.listeners.click[0]({currentTarget: button});
        sandbox.document.activeElement = null;
        await printPage();
        assert.equal(prints, 0);
        assert.equal(sandbox.document.activeElement, retry);
        sandbox.document.querySelectorAll = selector => selector === '[data-money-stat]' ? [{dataset:{moneyStat:'money_received_formatted'}}] : [];
        const incomplete = retry.listeners.click[0]();
        complete({ok:true, status:200, json:async () => ({start_date:'2026-12-01',end_date:'2026-12-25'})});
        await incomplete;
        await printPage();
        assert.equal(prints, 0);
        assert.equal(retry.hidden, false);
        const stale = retry.listeners.click[0]();
        complete({ok:true, status:200, json:async () => ({start_date:'2026-11-01',end_date:'2026-12-25',money_received_formatted:'12.00 ILS'})});
        await stale;
        await printPage();
        assert.equal(prints, 0);
        assert.equal(retry.hidden, false);
        const pending = retry.listeners.click[0]();
        const printing = printPage();
        const duplicate = printPage();
        const disabledWhileLoading = button.disabled;
        assert.equal(sandbox.document.activeElement, date);
        assert.equal(panel.getAttribute('data-stats-ready'), undefined);
        assert.equal(prints, 0);
        complete({ ok: true, status: 200, json: async () => ({ start_date:'2026-12-01',end_date:'2026-12-25',money_received_formatted: '25.00 ILS' }) });
        await Promise.all([pending, printing, duplicate]);
        assert.equal(prints, 1);
        assert.equal(disabledWhileLoading, true);
        assert.equal(button.disabled, false);
        await printPage();
        assert.equal(prints, 2, 'a later intentional print is allowed');
        assert.equal(panel.getAttribute('data-stats-ready'), 'true');
        assert.equal(queryMap['.money-stats-feedback'].textContent, '');
        assert.equal(retry.hidden, true);
    }
}

(async () => {
    await runLocale('en');
    await runLocale('ar');
    await runLocale('en', true);
    await runLocale('ar', true);
    await runLocale('en', true, true);
    await runLocale('ar', true, true);
    const css = fs.readFileSync(path.join(__dirname, '../../public/assets/css/studio-money.css'), 'utf8');
    assert.match(css, /@media print\s*\{\s*\.money-summary-panel:not\(\[data-stats-ready\]\) \.money-print-unavailable\{display:block!important/);
    console.log('StudioMoneyStatusTest passed (EN/AR list and drawer).');
})().catch((err) => {
    console.error(err);
    process.exit(1);
});
