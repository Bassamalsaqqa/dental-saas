// Run with Node. Exercise the deferred workspace script without a browser or network.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const read = path => fs.readFileSync(__dirname + '/../../' + path, 'utf8');
const view = read('app/Views/reports/content.php');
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
const next = control();
const panel = {
    dataset: {panel:'appointments'}, setAttribute() {}, removeAttribute() {},
    querySelectorAll: () => [],
    querySelector: selector => ({
        '[data-report-size]': {...control(), value:'100'}, '[data-report-search]': {...control(), value:'Example'},
        '[data-report-next]': next
    })[selector] ?? control()
};
const submissions = [];
const accessChanges = [];
const workspace = {...control(), replaceChildren() { accessChanges.push('cleared'); }};
const config = {exportUrl:'/reports/export', detailUrl:'/reports/detail-data', labels:{}};
const document = {
    getElementById: id => ({'reports-ui-config':config.filters && {textContent:JSON.stringify(config)},
        'report-filters':form, 'report-period-error':periodError})[id],
    querySelectorAll: selector => ({'[data-report-export]':buttons, '.report-detail-panel':[panel]})[selector] ?? [],
    querySelector: selector => ({
        '.reports-workspace':workspace,
        'meta[name=csrf-name]':{content:'fixture_csrf'},
        'meta[name=csrf-token]':{content:'synthetic'}
    })[selector] ?? control(),
    body:{append(element) { element.connected = true; }},
    createElement(tag) {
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
const requests = [];
let responseStatus = 503;
function openReport(filters) {
    for (const target of [form, range, from, to, next, ...buttons]) {
        for (const listener of ['input','change','keydown','invalid','click','submit']) delete target[listener];
    }
    config.filters = filters;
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
    vm.runInNewContext(read('public/assets/js/studio-reports.js'), {
        document, FormData, URL, AbortController,
        location:{origin:'https://fixture.invalid', reload() { accessChanges.push('reload'); }},
        fetch(url) { requests.push(url); return Promise.resolve({ok:false, status:responseStatus, json:async () => ({})}); }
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
assert.deepEqual(submissions, actions.map(format => ({...filters, format, fixture_csrf:'synthetic'})));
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
const exportsForPatient = actions.map(format => ({...expected, format, fixture_csrf:'synthetic'}));
assert.deepEqual(submissions.slice(2), [...exportsForPatient, ...exportsForPatient]);
assert.equal(requests.length, 2);
for (const url of requests) {
    assert.equal(url.pathname, config.detailUrl);
    assert.deepEqual(Object.fromEntries(url.searchParams), {
        ...expected, table_id:'appointments', page:'2', per_page:'100', q:'Example'
    });
}
(async () => {
    await next.click();
    assert.deepEqual(accessChanges, [], 'transient failure retains the current page');
    panel.dataset.panel = 'overview_finance_transactions';
    openReport({report_type:'overview', ...period});
    responseStatus = 404;
    await next.click();
    assert.deepEqual(accessChanges, ['cleared', 'reload'], 'lost receipt access clears printable data before reload');
    console.log('Date correction, keyboard submit, draft dates, empty/replaced patient, status, export, paging and access loss passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
