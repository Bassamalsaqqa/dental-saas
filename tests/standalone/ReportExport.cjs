// Run with Node. Exercise the deferred workspace script without a browser or network.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const read = path => fs.readFileSync(__dirname + '/../../' + path, 'utf8');
const view = read('app/Views/reports/content.php');
const shared = read('public/assets/js/studio.js');
const accessHelper = shared.slice(shared.indexOf('window.StudioAccessMessage ='), shared.indexOf('window.StudioCommand ='));
assert.match(view, /'exportUrl'\s*=>\s*base_url\('reports\/export'\)/);
const actions = [...view.matchAll(/data-report-export="(\w+)"/g)].map(match => match[1]);
assert.deepEqual(actions, ['pdf', 'excel']);
const period = {date_mode:'custom', date_range:'30', custom_from:'2026-01-01', custom_to:'2026-01-31'};
let focused;
const control = (dataset = {}) => ({
    dataset, attributes:{},
    addEventListener(event, handler) { this[event] = handler; },
    setAttribute(name, value) { this.attributes[name] = value; },
    removeAttribute(name) { delete this.attributes[name]; },
    focus() { focused = this; },
    get validity() { return {valid:!(this.badInput || this.required && !this.value)}; }
});
const event = (key = '') => ({key, defaultPrevented:false, preventDefault() { this.defaultPrevented = true; }});
const buttons = actions.map(reportExport => control({reportExport}));
const range = control(), mode = control(), from = control(), to = control();
const options = {open:true}, periodError = {id:'report-period-error', hidden:true};
const applied = [];
const form = {
    ...control(),
    querySelector: selector => ({'[name=date_range]':range, '[name=date_mode]':mode, '.report-options':options})[selector],
    querySelectorAll: selector => selector === '[type=date]' ? [from, to] : [],
    requestSubmit() {
        const invalid = [from, to].filter(input => !input.validity.valid);
        if (invalid.length) {
            for (const input of invalid) {
                const attempt = event();
                input.invalid(attempt);
                assert(attempt.defaultPrevented);
            }
            return;
        }
        const attempt = event();
        this.submit(attempt);
        if (!attempt.defaultPrevented) applied.push([mode.value, range.value, from.value, to.value]);
    }
};
const next = control(), search = {...control(), value:'Example'}, printButton = control();
const pageInfo = control(), pageNumber = control(), context = control(), retry = control(), feedback = control();
const element = tag => ({
    tagName:tag.toUpperCase(), children:[],
    append(child) { this.children.push(child); },
    replaceChildren(fragment) { this.children = fragment.children; }
});
const tbody = element('tbody');
const drill = {...control({reportDrill:'overview_appointments', query:'confirmed'}),
    querySelector: () => ({textContent:'مؤكد'})};
const drillNotice = control(), clearDrill = control();
const panels = [], tabs = [];
const prints = [];
const panel = {
    dataset: {panel:'appointments'}, setAttribute() {}, removeAttribute() {}, scrollIntoView() {},
    querySelectorAll: () => [],
    querySelector: selector => ({
        '[data-report-size]': {...control(), value:'100'}, '[data-report-search]':search,
        '[data-report-next]':next, '[data-report-page-info]':pageInfo, '[data-report-page]':pageNumber,
        '[data-report-print-context]':context, '[data-report-retry]':retry, '.report-feedback':feedback, tbody
    })[selector] ?? control()
};
panels.push(panel);
const submissions = [];
const accessChanges = [];
const notice = control();
const access = {...control({session:'Sign in', disabled:'Disabled', context:'Changed', forbidden:'Forbidden'}),
    querySelector: () => notice};
const readerText = {};
const reader = {close() { this.open = false; }, querySelector: () => readerText};
const workspace = {...control(), replaceChildren(...nodes) {
    assert.deepEqual(nodes, [access]);
    accessChanges.push('cleared');
}};
const config = {verifyUrl:'/reports?verify_context=1', exportUrl:'/reports/export', detailUrl:'/reports/detail-data',
    valueLabels:{treatment_type:{crown:'تلبيسة'}, status:{active:'نشط'}},
    labels:{failed:'Try again', search:'بحث', drill:'المجموعة المحددة', showing:'Showing', page:'Page', of:'of', rows:'rows', descending:'Descending'}};
const document = {
    addEventListener() {},
    getElementById: id => ({'reports-ui-config':config.filters && {textContent:JSON.stringify(config)},
        'report-filters':form, 'report-period-error':periodError, 'report-access':access})[id],
    querySelectorAll: selector => ({'[data-report-export]':buttons, '.report-detail-panel':panels,
        '[data-report-table]':tabs, '[data-report-drill]':[drill]})[selector] ?? [],
    querySelector: selector => ({
        '.reports-workspace':workspace, '[data-report-print]':printButton, '.grid-reader':reader,
        '.report-drill-notice':drillNotice, '[data-report-clear]':clearDrill,
        'meta[name=csrf-name]':{content:'fixture_csrf'},
        'meta[name=csrf-token]':{content:'synthetic'}
    })[selector] ?? control(),
    body:{style:{}, append(element) { element.connected = true; }},
    createDocumentFragment: () => element('fragment'),
    createElement(tag) {
        if (['tr', 'td', 'span', 'a'].includes(tag)) return element(tag);
        if (tag === 'input') return {};
        assert.equal(tag, 'form');
        const fields = {};
        return {
            append(input) {
                assert.equal(input.type, 'hidden');
                assert(!Object.hasOwn(fields, input.name));
                fields[input.name] = input.value;
            },
            submit() {
                assert(this.connected);
                assert.equal(this.method, 'POST');
                assert.equal(this.action, config.exportUrl);
                assert.equal(this.target, '_blank');
                submissions.push(fields);
            },
            remove() { this.connected = false; }
        };
    }
};
const requests = [], signals = [];
let responseStatus = 503, responseData;
function openReport(filters, marker = true) {
    for (const target of [form, range, from, to, next, ...buttons]) {
        for (const listener of ['input','change','keydown','invalid','click','submit']) delete target[listener];
    }
    config.filters = filters;
    access.hidden = true;
    notice.textContent = 'Denied';
    mode.value = 'custom';
    range.value = '';
    from.value = filters?.custom_from ?? '2026-01-01';
    to.value = filters?.custom_to ?? '';
    from.required = to.required = true;
    periodError.hidden = !!filters;
    const draft = {...filters};
    class FormData extends Map {
        constructor(source) {
            super(Object.entries(draft));
            assert.equal(source, form);
        }
    }
    vm.runInNewContext(accessHelper + '\n' + read('public/assets/js/studio-reports.js'), {
        window:{addEventListener() {}, StudioHeaders:marker ? {'X-Studio-Context':'clinic-a'} : {}},
        document, FormData, URL, AbortSignal, AbortController, clearTimeout, setTimeout, matchMedia:() => ({matches:true}),
        print() {
            prints.push(panels.filter(p => !p.hidden).map(p => [
                p.dataset.panel, p.querySelector('[data-report-print-context]').textContent,
                p.querySelector('[data-report-page-info]').textContent, p.querySelector('[data-report-page]').textContent
            ]));
        },
        location:{origin:'https://fixture.invalid', reload() { accessChanges.push('reload'); }},
        fetch(url, options) {
            assert.equal(options.credentials, 'same-origin');
            assert.equal(options.headers['X-Studio-Context'], 'clinic-a');
            assert.equal(options.headers['X-Requested-With'], 'XMLHttpRequest');
            assert.equal(options.headers.Accept, 'application/json');
            assert.equal(options.cache, 'no-store');
            if (url === config.verifyUrl) return {ok:true, json:async () => ({context:'clinic-a'})};
            requests.push(url);
            signals.push(options.signal);
            const data = responseData;
            return Promise.resolve({ok:responseStatus === 200, status:responseStatus, json:async () => data ?? {}});
        }
    });
    return draft;
}
const filters = {report_type:'patients', ...period};
const formDraft = openReport(filters);
range.value = '7';
range.change();
assert.equal(mode.value, 'relative');
from.value = formDraft.custom_from = '2025-07-01';
from.input(); // A keyboard edit can submit before blur/change.
assert.equal(mode.value, 'custom');
assert.equal(range.value, '');
assert(to.required);
options.open = false;
const enter = event('Enter');
from.keydown(enter);
assert(enter.defaultPrevented && options.open && !periodError.hidden);
assert.equal(focused, to);
assert.equal(to.attributes['aria-invalid'], 'true');
assert.equal(to.attributes['aria-describedby'], periodError.id);
assert.equal(from.value, '2025-07-01');
assert.deepEqual(applied, []);
assert.equal(submissions.length, 0);
for (const button of buttons) button.click();
assert.deepEqual(submissions, actions.map(format => ({...filters, format, rendered_context:'clinic-a', fixture_csrf:'synthetic'})));
const result = require('node:child_process').spawnSync('php', ['-n', __dirname + '/ReportExport.php'],
    {input:JSON.stringify(submissions), stdio:['pipe','inherit','inherit']});
if (result.error) throw result.error;
assert.equal(result.status, 0);

to.value = '2025-07-07';
to.input();
assert(periodError.hidden && !to.attributes['aria-invalid']);
to.keydown(event('Tab'));
to.keydown({...event('Enter'), isComposing:true});
assert.deepEqual(applied, []);
to.keydown(event('Enter'));
assert.deepEqual(applied, [['custom', '', '2025-07-01', '2025-07-07']]);
from.value = '';
from.change();
const incomplete = event();
form.submit(incomplete);
assert(incomplete.defaultPrevented && !periodError.hidden);
assert.equal(focused, from);
range.value = '90';
range.change();
assert(periodError.hidden && !from.required && !to.required && !from.attributes['aria-invalid']);
form.requestSubmit();
assert.deepEqual(applied.at(-1), ['relative','90','','']);
from.badInput = true;
form.requestSubmit();
assert.equal(applied.length, 2);
assert.equal(mode.value, 'custom');
assert(!periodError.hidden);
from.badInput = false;

// The 422 response has the same controls but no report configuration or actions.
openReport(null);
to.value = '2026-01-02';
to.input();
to.keydown(event('Enter'));
assert(periodError.hidden);
assert.deepEqual(applied.at(-1), ['custom', '', '2026-01-01', '2026-01-02']);

// Typing a replacement temporarily clears the underlying select. Explicitly
// clearing it, or picking another patient, also stays a draft until Apply.
const scoped = {report_type:'appointments', ...period, patient_id:71,
    appointment_status:'confirmed', appointment_type:'consultation'};
const draft = openReport(scoped);
assert.equal(requests.length, 0);
for (const patient of ['', '82']) {
    Object.assign(draft, {patient_id:patient, date_mode:'relative', date_range:'365', appointment_status:''});
    for (const button of buttons) button.click();
    next.click();
}
const expected = {...scoped, patient_id:'71'};
const exportsForPatient = actions.map(format => ({...expected, format, rendered_context:'clinic-a', fixture_csrf:'synthetic'}));
assert.deepEqual(submissions.slice(2), [...exportsForPatient, ...exportsForPatient]);
assert.equal(requests.length, 2);
for (const url of requests) {
    assert.equal(url.pathname, config.detailUrl);
    assert.deepEqual(Object.fromEntries(url.searchParams), {
        ...expected, table_id:'appointments', page:'2', per_page:'100', q:''
    });
}
(async () => {
    await next.click();
    assert.deepEqual(accessChanges, [], 'transient failure retains the current page');
    assert.equal(feedback.textContent, 'Try again');
    assert(!retry.hidden);
    const failedUrl = requests.at(-1).href;
    responseStatus = 200;
    responseData = {table:{id:panel.dataset.panel, columns:[]}, rows:[], pagination:{page:1}};
    await retry.click();
    assert.equal(requests.at(-1).href, failedUrl);
    assert(retry.hidden && feedback.hidden);
    const printCss = read('public/assets/css/studio-reports.css').split('@media print')[1];
    assert.match(printCss, /\.report-detail-panel\[hidden\][^{]*\{\s*display:\s*none/);
    assert.doesNotMatch(printCss, /\.report-pagination\s*(?:,[^{]*)?\{\s*display:\s*none/);
    assert.match(printCss, /\.report-print-context[^{]*\{\s*display:\s*block/);

    panel.dataset.panel = 'treatments';
    openReport({report_type:'treatments', ...period});
    responseStatus = 200;
    responseData = {
        table:{id:panel.dataset.panel, columns:[{key:'patient_id'}, {key:'treatment_type'}, {key:'status', label:'Status'}]},
        rows:[{patient_id:'crown', treatment_type:'crown', status:'active'}],
        pagination:{page:2, last_page:2, from:101, to:101, total_rows:101},
        search:'Example', sorting:{sort_by:'status', sort_dir:'desc'}
    };
    await next.click();
    assert.deepEqual(tbody.children[0].children.map(cell => cell.children[0].textContent), ['crown','تلبيسة','نشط']);
    search.value = 'Draft';
    responseStatus = 503;
    const failed = next.click();
    await printButton.click();
    await failed;
    assert.equal(requests.at(-1).searchParams.get('q'), 'Example', 'paging ignores an unapplied search');
    assert.equal(requests.at(-1).searchParams.get('sort_dir'), 'desc');
    await printButton.click();
    assert.deepEqual(prints[0], prints[1], 'loading and retry keep the applied print context');
    assert.deepEqual(prints[0], [['treatments','بحث · \u2068Example\u2069 | Status · Descending','Showing 101–101 of 101 rows','Page 2 of 2']]);

    search.value = '';
    responseStatus = 200;
    responseData = {table:{id:panel.dataset.panel, columns:[{key:'status'}]}, rows:[], pagination:{page:1}, search:''};
    await next.click();
    assert.equal(context.textContent, '', 'a successful reset clears the printed search and sort');

    panel.dataset.panel = 'overview_appointments';
    const other = { ...panel, hidden:true, dataset:{panel:'overview_examinations'},
        querySelector:selector => control() };
    panels.push(other);
    tabs.push({...control({reportTable:other.dataset.panel}), classList:{toggle() {}}});
    openReport({report_type:'overview', ...period});
    search.value = '';
    responseStatus = 200;
    responseData = {table:{id:panel.dataset.panel, columns:[{key:'status'}]}, rows:[], pagination:{page:1}, drill:{table:panel.dataset.panel, query:'confirmed'}};
    drill.click();
    await new Promise(setImmediate);
    assert.equal(requests.at(-1).searchParams.get('drill_query'), 'confirmed');
    await printButton.click();
    assert.deepEqual(prints.at(-1), [['overview_appointments','المجموعة المحددة · مؤكد','Showing 0–0 of 0 rows','Page 1 of 1']]);
    responseStatus = 503;
    await clearDrill.click();
    assert(!drillNotice.hidden, 'failed clear leaves the displayed drill in place');
    await next.click();
    assert.equal(requests.at(-1).searchParams.get('drill_query'), 'confirmed');
    tabs[0].click();
    assert(drillNotice.hidden && panel.hidden && !other.hidden);
    assert(!requests.at(-1).searchParams.has('drill_query'));
    await printButton.click();
    assert.equal(prints.at(-1).length, 1);
    assert.equal(prints.at(-1)[0][0], 'overview_examinations');
    // Abort can arrive after the body has started. A late reply cannot restore old clinic rows.
    let finishOldPage;
    responseStatus = 200;
    responseData = new Promise(resolve => { finishOldPage = resolve; });
    const oldPage = next.click();
    const oldSignal = signals.at(-1);
    const previousRows = tbody.children;
    await new Promise(setImmediate);
    responseStatus = 403;
    responseData = {error:{code:'tenant_context_changed'}};
    tabs[0].click();
    await new Promise(setImmediate);
    assert(oldSignal.aborted && notice.textContent === 'Changed');
    finishOldPage({table:{id:panel.dataset.panel, columns:[{key:'status'}]}, rows:[{status:'late'}],
        pagination:{page:2}, drill:{query:'confirmed'}});
    await oldPage;
    assert.equal(tbody.children, previousRows);
    assert.deepEqual(accessChanges.splice(0), ['cleared']);
    panels.pop();
    panel.hidden = false;
    panel.dataset.panel = 'overview_finance_transactions';
    for (const [status, code, message] of [
        [401, 'unauthenticated', 'Sign in'], [401, 'account_disabled', 'Disabled'],
        [403, 'forbidden', 'Forbidden'], [403, 'tenant_context_changed', 'Changed'],
        [422, 'tenant_context_missing', 'Changed'], [404, '', 'Denied']
    ]) {
        openReport({report_type:'overview', ...period});
        reader.open = true;
        readerText.textContent = 'Old receipt';
        responseStatus = status;
        responseData = {error:{code}};
        await next.click();
        assert.deepEqual(accessChanges.splice(0), ['cleared'], 'recovery cannot replay the old clinic URL');
        assert(!reader.open && !readerText.textContent && !access.hidden);
        assert.equal(focused, notice);
        assert.equal(notice.textContent, message);
        const counts = [prints.length, submissions.length, requests.length];
        await printButton.click();
        buttons[0].click();
        await next.click();
        const stale = event();
        form.submit(stale);
        assert(stale.defaultPrevented);
        assert.deepEqual([prints.length, submissions.length, requests.length], counts, 'retired controls stay inert');
    }
    openReport(scoped, false);
    assert.deepEqual(accessChanges, ['cleared'], 'missing context cannot issue unbound page requests');
    console.log('Date correction, keyboard submit, draft dates, empty/replaced patient, status, export, localized detail, print context, paging and access loss passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
