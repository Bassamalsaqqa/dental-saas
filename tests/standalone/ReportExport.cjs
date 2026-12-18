// Run with Node. Exercise the deferred workspace script without a browser or network.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const read = path => fs.readFileSync(__dirname + '/../../' + path, 'utf8');
const view = read('app/Views/reports/content.php');
assert.match(view, /'exportUrl'\s*=>\s*base_url\('reports\/export'\)/);
const actions = [...view.matchAll(/data-report-export="(\w+)"/g)].map(match => match[1]);
assert.deepEqual(actions, ['pdf', 'excel']);
const filters = {report_type:'patients', date_mode:'custom', date_range:'30',
    custom_from:'2026-01-01', custom_to:'2026-01-31', compare_mode:'none'};
const inert = {addEventListener() {}};
const form = {querySelector: () => inert, querySelectorAll: () => []};
const buttons = actions.map(reportExport => ({
    dataset:{reportExport}, addEventListener(event, handler) { this[event] = handler; }
}));
const submissions = [];
const config = {exportUrl:'/reports/export', labels:{}};
const document = {
    getElementById: id => ({'reports-ui-config':{textContent:JSON.stringify(config)}, 'report-filters':form})[id],
    querySelectorAll: selector => selector === '[data-report-export]' ? buttons : [],
    querySelector: selector => ({
        'meta[name=csrf-name]':{content:'fixture_csrf'},
        'meta[name=csrf-token]':{content:'synthetic'}
    })[selector] ?? inert,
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
class FormData extends Map {
    constructor(source) {
        super(Object.entries(filters));
        assert.equal(source, form);
    }
}
vm.runInNewContext(read('public/assets/js/studio-reports.js'), {document, FormData});
assert.equal(submissions.length, 0);
for (const button of buttons) button.click();
assert.deepEqual(submissions, actions.map(format => ({...filters, format, fixture_csrf:'synthetic'})));
const result = require('node:child_process').spawnSync('php', ['-n', __dirname + '/ReportExport.php'],
    {input:JSON.stringify(submissions), stdio:['pipe','inherit','inherit']});
if (result.error) throw result.error;
assert.equal(result.status, 0);
