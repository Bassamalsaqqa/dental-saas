// Offline. Requests may finish after cancellation to exercise out-of-order responses.
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');
const source = name => readFileSync(__dirname + '/../../public/assets/js/studio' + name + '.js', 'utf8');
const shared = source('');
const access = shared.slice(shared.indexOf('window.StudioAccessMessage ='), shared.indexOf('window.StudioCommand ='));
const flush = () => new Promise(resolve => setImmediate(resolve));
const changed = {error:{code:'tenant_context_changed', message:'تغيّرت العيادة'}};

function fixture(kind, marker = true, rtl = false, canFinance = false) {
    const chart = kind === 'chart', usage = kind === 'usage';
    const nodes = {}, requests = [];
    let reviews = 0, prints = 0;
    class Element {
        constructor(tag) {
            Object.assign(this, {tag, children:[], dataset:{}, events:{}, textContent:'', options:[]});
        }
        get rows() { return this.children; }
        get cells() { return this.children; }
        append(...children) { this.children.push(...children); }
        after(footer) { this.footer = footer; main.append(footer); }
        replaceChildren(...children) { this.children = children; }
        contains(target) { return this === target || this.children.some(child => child.contains(target)); }
        setAttribute(key, value) { this[key] = value; }
        getAttribute(key) { return this[key]; }
        removeAttribute(key) { delete this[key]; }
        focus() { document.activeElement = this; }
        addEventListener(type, fn) { (this.events[type] ??= []).push(fn); }
        fire(type, target = this) { for (const fn of this.events[type] || []) fn({target}); }
        showModal() { this.open = true; this.focus(); }
        close() { this.open = false; this.fire('close'); }
        closest(selector) { return selector === '[data-usage-id]' ? this : main; }
        querySelector(key) { return get(key); }
        querySelectorAll() { return []; }
    }
    const get = key => nodes[key] ??= new Element(key);
    const main = get('main'), search = get(chart ? 'chart-patient-search' : 'records-search');
    const size = get(chart ? 'chart-patient-size' : 'records-size');
    const rows = get('chart-patient-rows'), cards = get('chart-patient-cards'), table = get('table');
    const retry = get(chart ? 'chart-patient-refresh' : '[data-records-retry]');
    const feedback = get(chart ? 'chart-patient-feedback' : '[data-records-error]');
    const csv = get('[data-records-csv]'), print = get('[data-records-print]');
    const draft = get('prescription-create-dialog'), dialog = get('usage-details');
    const document = Object.assign(new Element('document'), {
        body:get('body'), activeElement:get('body'), getElementById:key => nodes[key] || null,
        createElement:tag => new Element(tag), createDocumentFragment:() => new Element('fragment'),
        querySelector:key => nodes[key] || null,
        querySelectorAll:key => ({
            '.records-table':[table], '[data-records-csv]':[csv], '[data-records-print]':[print],
            '[data-records-csv],[data-records-print]':[csv, print]
        })[key] || []
    });
    main.append(rows, cards, search, feedback, retry, draft, dialog);
    get('meta[name=csrf-token]').content = 'csrf';
    get('meta[name=csrf-name]').content = 'token';
    get('meta[name=csrf-header]').content = 'X-CSRF';
    get('[data-search-status]').dataset = {denied:'Denied', previous:'Previous'};
    search.value = '';
    size.value = '100';
    get('chart-patient-order').value = '0:asc';
    if (chart) main.append(get('chart-patient-prev'), get('chart-patient-next'), get('chart-patient-summary'), get('chart-patient-page'));
    get('meta[name="studio-context"]').dataset = {reload:'Reload this page'};
    const labels = {failed:'Failed', listFailed:'Failed', previousResults:'Previous', requestDenied:'Denied',
        listSummary:'_START_–_END_ / _TOTAL_', loading:'Loading', listReady:'Ready'};
    get('chart-directory-config').textContent = JSON.stringify({url:'/rows', recordBase:'/chart', rtl,
        labels:{...labels, unknown:'?', chartLastVisit:'Appointment date', chartNever:'No appointment'}});
    get('records-config').textContent = JSON.stringify(labels);
    table.tBodies = [rows];
    table.dataset = usage ? {usageHistorySource:'/rows'} : {rxSource:'/rows', recordBase:'/rx', view:'View'};
    if (usage) {
        get('usage-config').textContent = JSON.stringify({
            url:'/details/', print:'/print/', finance:'/finance/', canFinance,
            viewDetails:rtl ? 'عرض التفاصيل' : 'View details', unknownUnit:'Currency unknown',
            warning:'Check items', failed:'Failed',
            fields:{patient:'Patient', treatment_name:'Treatment', treatment_reference:'Treatment reference',
                recorded_by_name:'Recorded by', usage_date:'Date', total_cost:'Total cost', notes:'Notes'}
        });
        get('records-config').textContent = JSON.stringify({...labels, actions:'Actions', unknown:'Unknown'});
        get('usage-print').content = {querySelector:() => ({cloneNode:() =>
            Object.assign(new Element('form'), {elements:{namedItem:()=>null}})})};
    }
    const context = {
        document, location:{origin:'https://clinic.invalid', search:''},
        URL, URLSearchParams, FormData, AbortController, clearTimeout, setTimeout,
        window:{StudioCommand:{review:()=>reviews++}, print:()=>prints++, StudioLoading:{begin:()=>()=>{}},
            StudioReturnFocus:(dialog, opener, fallback) => { dialog.returnFocus = {opener, fallback}; },
            StudioHeaders:marker ? {'X-Studio-Context':'clinic-a'} : {}},
        fetch:(url, options) => new Promise(resolve => requests.push({url, ...options,
            send:(data, status = 200, redirected = false) =>
                resolve({status, ok:status === 200, redirected, json:async()=>data})}))
    };
    runInNewContext(access + '\n' + source(chart ? '-chart-directory' : '-records'), context);
    const row = usage ? ['Date','Patient','','','','','viewUsageDetails(7)'] :
        {id:7, name:'Patient', patient_name:'Patient', prescription_id:'Rx7', has_patient:true};
    const page = {data:[row], recordsFiltered:120};
    const next = chart ? get('chart-patient-next') : table.footer.children[1].children[1];
    const prev = chart ? get('chart-patient-prev') : table.footer.children[1].children[0];
    function checkRetired(message) {
        assert.equal(feedback.textContent, message);
        assert.equal(retry.textContent, 'Reload this page');
        assert.equal(rows.children.length, 0);
        assert.equal(cards.children.length, 0);
        assert.equal(document.activeElement, retry);
        assert.equal(dialog.open || false, false);
        if (!chart) {
            assert.ok(csv.disabled && print.disabled);
            print.fire('click');
            assert.equal(prints, 0);
        }
        const count = requests.length;
        search.fire('input');
        size.fire('change');
        next.fire('click');
        retry.fire('click');
        assert.equal(requests.length, count);
        assert.equal(reviews, 1);
    }
    const open = () => document.fire('click', rows.children[0].cells.at(-1).children[0].children[0]);
    return {get, requests, rows, cards, document, page, checkRetired, size, search, draft, retry, dialog, open, next, prev, feedback};
}

for (const rtl of [false, true]) {
    test('chart table and cards share localized ages and appointment dates in ' + (rtl ? 'Arabic' : 'English'), async () => {
        const f = fixture('chart', true, rtl);
        const ages = ['0 years', '1 years', '3 years', '38 years', 'N/A', 'legacy'];
        const expected = rtl ? ['0 سنة', 'سنة', '3 سنوات', '38 سنة', '?', 'legacy']
            : ['0 years', '1 year', '3 years', '38 years', '?', 'legacy'];
        const data = ages.map((age, i) => ({id:i + 1, age, last_visit:i ? 'Never' : 'Dec 01, 2031'}));
        f.requests[0].send({data, recordsFiltered:data.length});
        await flush();
        const rows = f.rows.children[0].children, cards = f.cards.children[0].children;
        expected.forEach((age, i) => {
            const [years, appointment] = cards[i].children.find(node => node.tag === 'dl').children;
            assert.equal(rows[i].cells[3].textContent, age);
            assert.equal(years.children[1].textContent, age);
            assert.equal(appointment.children[0].textContent, 'Appointment date');
            assert.equal(appointment.children[1].textContent, rows[i].cells[4].textContent);
            if (i) assert.equal(rows[i].cells[4].textContent, 'No appointment');
            else assert.match(rows[i].cells[4].textContent, /2031/);
        });
    });
}

for (const kind of ['chart', 'rx', 'usage']) {
    test(kind + ' refuses reads without a page context', () => {
        const f = fixture(kind, false);
        assert.equal(f.requests.length, 0);
        f.checkRetired('Denied');
    });
    test(kind + ' keeps the query on retry and retires only the active response', async () => {
        const f = fixture(kind);
        const first = f.requests[0];
        f.search.value = 'زيارة';
        f.search.fire('input');
        f.size.fire('change');
        const latest = f.requests.at(-1);
        assert.equal(latest.headers['X-Studio-Context'], 'clinic-a');
        assert.equal(latest.headers['X-CSRF'], 'csrf');
        assert.equal(latest.body.get('token'), 'csrf');
        assert.equal(latest.body.get('search[value]'), 'زيارة');
        latest.send(f.page); await flush();
        first.send(changed, 403); await flush();
        assert.equal(f.rows.children.length, 1);
        if (kind === 'chart') assert.equal(f.cards.children.length, 1);
        f.next.focus(); f.next.fire('click'); f.next.fire('click');
        assert.equal(f.requests.length, 3);
        assert.equal(f.document.activeElement, f.next);
        f.requests.at(-1).send({}, 503); await flush();
        assert.equal(f.feedback.textContent, 'Failed Previous');
        assert.equal(f.document.activeElement, f.retry);
        f.retry.fire('click');
        const retry = f.requests.at(-1);
        assert.equal(retry.body.get('search[value]'), 'زيارة');
        assert.equal(retry.body.get('start'), '100');
        retry.send(f.page); await flush();
        f.prev.focus(); f.prev.fire('click');
        f.requests.at(-1).send(changed, 403); await flush();
        f.checkRetired(changed.error.message);
    });
    test(kind + ' distinguishes ordinary validation from missing clinic context', async () => {
        const f = fixture(kind);
        f.requests[0].send({error:{code:'invalid'}}, 422); await flush();
        f.retry.fire('click');
        f.requests[1].send({error:{code:'tenant_context_missing'}}, 422); await flush();
        f.checkRetired('Denied');
    });
}

test('usage denial closes the dialog and wins over a late list response', async () => {
    const f = fixture('usage');
    f.requests[0].send(f.page); await flush();
    f.next.fire('click');
    const list = f.requests.at(-1);
    f.open();
    const detail = f.requests.at(-1);
    assert.equal(detail.url, '/details/7');
    assert.equal(detail.headers['X-Studio-Context'], 'clinic-a');
    detail.send(changed, 403); await flush();
    list.send(f.page); await flush();
    f.checkRetired(changed.error.message);
});

test('usage details isolate display names and the clinical reference, then clear them on reopen', async () => {
    const f = fixture('usage', true, true);
    f.requests[0].send(f.page); await flush();
    const button = f.rows.children[0].cells.at(-1).children[0].children[0];
    assert.equal(button.textContent, 'عرض التفاصيل');
    const facts = f.get('[data-usage-facts]'), links = f.get('[data-usage-links]');
    function value(label) {
        const dd = facts.children.find(pair => pair.children[0].textContent === label).children[1];
        assert.equal(dd.children.length, 1);
        assert.equal(dd.children[0].tag, 'bdi');
        return dd.children[0].textContent;
    }
    f.open();
    f.requests.at(-1).send({success:true, usage:{
        first_name:' ليلى ', last_name:'<Test>', treatment_name:'حشوة', treatment_reference:'TR-17',
        recorded_by_name:'Alex', recorder_last_name:'زيد', treatment_id:81, finance_entry_id:4,
        total_cost:'2.5', items_used:'[{"item_name":"Test","quantity":1,"unit_cost":"bad"}]'
    }}); await flush();
    assert.equal(value('Patient'), 'ليلى <Test>');
    assert.equal(value('Treatment'), 'حشوة');
    assert.equal(value('Treatment reference'), 'TR-17');
    assert.equal(value('Recorded by'), 'Alex زيد');
    assert.equal(value('Total cost'), '2.50 Currency unknown');
    assert.equal(f.get('[data-usage-message]').textContent, 'Check items');
    assert.deepEqual(links.children.map(link => link.action), ['/print/7']);
    f.dialog.close();
    assert.equal(f.dialog.returnFocus.opener, button);
    assert.equal(f.dialog.returnFocus.fallback, f.search);
    f.open();
    assert.equal(facts.children.length, 0);
    assert.equal(links.children.length, 0);
    f.requests.at(-1).send({success:true, usage:{
        first_name:null, last_name:' ', treatment_name:'Linked treatment unavailable',
        treatment_id:81, treatment_reference:null, recorded_by:91, recorder_last_name:'Only', items_used:'[]'
    }}); await flush();
    assert.equal(value('Patient'), 'Unknown');
    assert.equal(value('Treatment'), 'Linked treatment unavailable');
    assert.equal(value('Treatment reference'), 'Unknown');
    assert.equal(value('Recorded by'), 'Only');
});

test('usage finance access still requires a valid returned entry alongside print', async () => {
    const f = fixture('usage', true, false, true);
    f.requests[0].send(f.page); await flush();
    assert.equal(f.rows.children[0].cells.at(-1).children[0].children[0].textContent, 'View details');
    const links = f.get('[data-usage-links]');
    for (const entry of ['24', null]) {
        f.open();
        f.requests.at(-1).send({success:true, usage:{finance_entry_id:entry, items_used:'[]'}}); await flush();
        assert.deepEqual(links.children.map(link => link.href || link.action),
            entry ? ['/print/7', '/finance/24'] : ['/print/7']);
        f.dialog.close();
    }
});

test('usage details never restore facts or print controls after access loss', async () => {
    const f = fixture('usage');
    f.requests[0].send(f.page); await flush();
    f.next.fire('click');
    const list = f.requests.at(-1);
    f.open();
    f.requests.at(-1).send({success:true, usage:{notes:'Test', items_used:'[]', finance_entry_id:4}}); await flush();
    assert.equal(f.get('[data-usage-links]').children.length, 1);
    assert.equal(f.get('[data-usage-facts]').children.length, 7);
    list.send({}, 401); await flush();
    assert.equal(f.get('[data-usage-links]').children.length, 0);
    assert.equal(f.get('[data-usage-facts]').children.length, 0);
    f.checkRetired('Denied');
});

test('prescription draft stays mounted but inert when the list redirects', async () => {
    const f = fixture('rx');
    const input = f.get('input');
    input.value = 'draft';
    f.draft.append(input);
    f.draft.showModal();
    f.requests[0].send({}, 200, true); await flush();
    assert.ok(f.draft.open && input.hidden && input.inert);
    assert.equal(input.value, 'draft');
    f.checkRetired('Denied');
});

test('appointment rows keep direct links, selected text and modified clicks independent without a list request', () => {
    const visits = [], handlers = {};
    const table = {addEventListener:(type, fn) => handlers[type] = fn};
    const link = {href:'/appointment/7?return_to=appointments'};
    const row = {querySelector:key => key === '[data-record-link]' ? link : null};
    let selection = '';
    runInNewContext(source('-records'), {
        document:{
            getElementById:id=>id === 'records-config' ? {textContent:'{}'} : null,
            querySelector:()=>null,
            querySelectorAll:key=>key === '.records-table,.records-nav-table' ? [table] : []
        },
        clearTimeout, getSelection:()=>selection, location:{assign:href=>visits.push(href)},
        window:{open:(...args)=>visits.push(args)}
    });
    const event = {button:0, target:{closest:key=>key === 'tbody tr' ? row : null}, preventDefault(){}};
    handlers.click({...event, target:{closest:()=>link}});
    selection = 'Patient';
    handlers.click(event);
    selection = '';
    handlers.auxclick({...event, button:2});
    assert.deepEqual(visits, []);
    handlers.click(event);
    handlers.auxclick({...event, button:1});
    assert.deepEqual(visits, [link.href, [link.href, '_blank', 'noopener']]);
});
