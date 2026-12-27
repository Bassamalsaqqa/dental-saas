const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { execFileSync } = require('node:child_process');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-money.js'), 'utf8');
const start = source.indexOf("document.querySelector('[data-money-print]')");
const end = source.indexOf('load();stats();', start);
assert(start >= 0 && end > start);

function exercise(c, name, allowed, retired = false) {
    const mode = c.mode;
    const handlers = {};
    let prints = 0, clicks = 0, csv, revoked;
    const link = { click() { clicks++; } };
    vm.runInNewContext(source.slice(start, end), {
        c,
        rows: retired ? null : [{ transaction_id: 'T1', patient_name: name, supplier_name: name,
            counterparty_name: 'hidden fallback', supplier_email: 'hidden contact' }],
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
    handlers['[data-money-print]']({currentTarget: {}});
    handlers['[data-money-export]']();
    assert.equal(prints, Number(allowed));
    if (!allowed) {
        assert.equal(csv, undefined);
        assert.equal(clicks, 0);
        return;
    }
    assert.equal(clicks, 1);
    assert.equal(link.download, 'finance-current-page.csv');
    assert.equal(link.href, 'blob:fixture');
    assert.equal(revoked, link.href);
    const [header, row] = csv.split('\r\n');
    assert(header.startsWith(mode === 'payables' ? '\ufeff"supplier_name"' : '\ufeff"transaction_id","patient_name"'));
    assert(row.includes('"' + name.replaceAll('"', '""') + '"'));
    assert(!csv.includes('hidden'));
}

for (const mode of ['ledger', 'payables']) {
    for (const permissions of [undefined, {}, { export: false }, { export: 1 }, { export: 'true' }]) {
        exercise({ mode, permissions }, 'Denied', false);
    }
    exercise({ mode, permissions: { export: true } }, 'Retired', false, true);
    for (const locale of ['en', 'ar']) {
        if (mode === 'ledger') {
            const cashier = execFileSync('php', [path.join(__dirname, '../_support/fixtures/MoneyConfigPresenter.php'),
                locale, mode, 'cashier'], { encoding:'utf8' });
            assert.doesNotMatch(cashier, /finance\\?\/stats|money-overview-title|data-money-stat|data-money-export/);
            assert.equal(JSON.parse(cashier.match(/id="money-workspace-config">(.+?)<\/script>/s)[1]).statsUrl, null);
        }
        for (const scenario of ['allowed', 'no-role', 'no-view', 'no-plan', 'missing-plan', 'invalid-plan']) {
            const html = execFileSync('php', [path.join(__dirname, '../_support/fixtures/MoneyConfigPresenter.php'),
                locale, mode, scenario], { encoding: 'utf8' });
            const config = JSON.parse(html.match(/id="money-workspace-config">(.+?)<\/script>/s)[1]);
            const allowed = scenario === 'allowed';
            assert.equal(config.permissions.export, allowed);
            if (mode === 'ledger') {
                assert.equal(!!config.statsUrl, scenario !== 'no-view');
                assert.equal(html.includes('money-overview-title'), !!config.statsUrl);
            }
            for (const action of ['data-money-print', 'data-money-export']) {
                assert.equal(html.split(action).length - 1, Number(allowed));
            }
            assert.equal(html.includes('id="money-invoice-print"'), mode === 'ledger' && scenario !== 'no-view');
            assert(!html.includes('hidden contact'));
            if (mode === 'payables') {
                assert.equal(config.localRows.length, Number(scenario !== 'no-view'));
                if (scenario !== 'no-view') assert.equal(config.localRows[0].balance_due, 1000);
            }
            exercise(config, locale === 'ar' ? 'مورد تجريبي' : 'Sample, "One"', allowed);
        }
    }
}
console.log('PASS Studio current-page print and CSV handlers without vendor globals');
