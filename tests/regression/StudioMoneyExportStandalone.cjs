const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-money.js'), 'utf8');
const start = source.indexOf("document.querySelector('[data-money-print]')");
const end = source.indexOf('load();stats();', start);
assert(start >= 0 && end > start);

for (const [mode, name] of [[undefined, 'Sample, "One"'], ['payables', 'مورد تجريبي']]) {
    const handlers = {};
    let prints = 0, clicks = 0, csv, revoked;
    const link = { click() { clicks++; } };
    vm.runInNewContext(source.slice(start, end), {
        c: { mode },
        rows: [{ transaction_id: 'T1', patient_name: name, supplier_name: name }],
        document: {
            querySelector: selector => ({ addEventListener(event, fn) {
                assert.equal(event, 'click');
                handlers[selector] = fn;
            } }),
            createElement(tag) { assert.equal(tag, 'a'); return link; },
        },
        print() { prints++; },
        Blob: class {
            constructor(parts, options) {
                assert.equal(options.type, 'text/csv;charset=utf-8');
                csv = parts.join('');
            }
        },
        URL: {
            createObjectURL: () => 'blob:fixture',
            revokeObjectURL(url) { revoked = url; },
        },
        setTimeout(fn) { fn(); },
    });
    handlers['[data-money-print]']();
    assert.equal(prints, 1);
    handlers['[data-money-export]']();
    assert.equal(clicks, 1);
    assert.equal(link.download, 'finance-current-page.csv');
    assert.equal(link.href, 'blob:fixture');
    assert.equal(revoked, link.href);
    const [header, row] = csv.split('\r\n');
    assert(header.startsWith(mode === 'payables' ? '\ufeff"supplier_name"' : '\ufeff"transaction_id","patient_name"'));
    assert(row.includes('"' + name.replaceAll('"', '""') + '"'));
}
console.log('PASS Studio current-page print and CSV handlers without vendor globals');
