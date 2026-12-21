'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const root = resolve(__dirname, '../..');
const asset = name => readFileSync(resolve(root, 'public/assets/js', name + '.js'), 'utf8');

function render(partial, locale) {
    // CLI-only rendering with identical synthetic names. No application bootstrap.
    return execFileSync('php', ['-r', `
        $translations = require 'app/Language/' . $argv[1] . '/Finance.php';
        function lang($key) { return $GLOBALS['translations'][substr($key, 8)] ?? $key; }
        function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
        function base_url($path) { return $path; }
        function asset_version($path) { return 'test'; }
        function getCurrencySymbol() { return 'ILS'; }
        $base_currency = 'ILS';
        $is_rtl = $argv[1] === 'ar';
        $clinic_providers = [];
        foreach ([41, 82] as $id) {
            $clinic_providers[] = ['id' => $id, 'first_name' => 'نور & Test', 'last_name' => 'Same'];
        }
        require 'app/Views/finance/partials/' . $argv[2] . '.php';
    `, locale, partial], {cwd: root, encoding: 'utf8'});
}

// Exercise both real initializers and their event handlers with only the DOM they use.
function mount(drawer, initial = [{}]) {
    let focused;
    const control = () => ({
        value: '', checked: false, style: {}, classList: {toggle() {}, add() {}, remove() {}},
        listeners: {}, addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); },
        emit(type) { this.listeners[type]?.forEach(fn => fn()); },
        focus() { focused = this; }, setCustomValidity() {},
    });
    const rows = [];
    function cloneNode() {
        const fields = {};
        const row = {
            get nextElementSibling() { return rows[rows.indexOf(this) + 1]; },
            get previousElementSibling() { return rows[rows.indexOf(this) - 1]; },
            remove() { rows.splice(rows.indexOf(this), 1); },
            querySelector(key) {
                if (key === '.provider-split-value:enabled') return fields['.provider-split-value'].disabled
                    ? null : fields['.provider-split-value'];
                return fields[key] || null;
            },
            querySelectorAll(key) { return key.startsWith('[name') ? Object.values(fields).filter(f => f.name) : []; },
        };
        for (const [name, cls] of Object.entries({
            payout_id: '', type: 'type-select', user_id: 'user-select', name_snapshot: 'guest-input',
            split_mode: 'split-mode', split_value: 'split-value', split_notes: '', mark_paid_now: 'mark-paid-input',
            paid_amount: 'paid-amount', paid_method: 'paid-method', paid_date: 'paid-date',
        })) {
            const field = control();
            field.name = 'provider_' + name + '[]';
            fields['[name="' + field.name + '"]'] = field;
            if (cls) fields['.provider-' + cls] = field;
        }
        fields['.provider-paid-method'].selectedOptions = [{value: 'cash'}];
        for (const cls of ['paid-toggle', 'row-share-value', 'remove-row']) fields['.provider-' + cls] = control();
        return row;
    }
    const gross = control(), form = control(), add = control(), toggle = control();
    gross.value = '10.10';
    toggle.checked = true;
    form.querySelector = key => key.includes('data-finance-total') ? gross : null;
    const parts = {
        '[name="provider_split_enabled"]': toggle, '[id$="providerSplitFields"]': control(),
        '[id$="providerAllocationsList"]': {children: rows, appendChild: row => rows.push(row), querySelectorAll: () => rows},
        '[id$="addProviderAllocationBtn"]': add,
        '[data-provider-allocation-template]': {content: {firstElementChild: {cloneNode}}},
    };
    const totals = ['Gross', 'Provider', 'Clinic'].map(name => parts['[id$="split' + name + 'Preview"]'] = control());
    const section = {
        dataset: {[drawer ? 'contextSplitRows' : 'providerRows']: JSON.stringify(initial)},
        closest: key => key === 'form' ? form : null,
        querySelector: key => parts[key] || null,
    };
    const document = control();
    document.readyState = 'interactive';
    document.querySelectorAll = key => key === (drawer ? '[data-context-split-rows]' : '[data-provider-rows]') ? [section] : [];
    const sandbox = vm.createContext({window: {}, document, console: {error(message, error) { throw error; }}});
    const run = name => vm.runInContext(asset(name), sandbox, {filename: name + '.js'});
    if (!drawer) run('studio-provider-allocations');
    run('finance-calc');
    if (drawer) run('context-provider-split');
    document.emit('DOMContentLoaded');
    assert.equal(rows.length, initial.length);
    return {rows, gross, form, add, totals: () => totals.map(field => field.textContent), focused: () => focused};
}

const field = (row, key) => row.querySelector('.provider-' + key);
function change(row, key, value) {
    const input = field(row, key);
    if (key === 'paid-toggle') input.checked = value;
    else input.value = value;
    input.emit(['paid-toggle', 'split-mode'].includes(key) ? 'change' : 'input');
}

for (const [name, drawer] of [['studio_provider_allocations', false], ['provider_split_section', true]]) {
    test(name + ' distinguishes duplicate payees in both locales', () => {
        for (const locale of ['en', 'ar']) {
            const html = render(name, locale);
            for (const id of [41, 82]) {
                assert.ok(html.includes(`<option value="${id}">نور &amp; Test Same · #${id}</option>`));
            }
        }
    });

    test(name + ' rounds each share before summing and prefills only once', () => {
        const ui = mount(drawer);
        const [first] = ui.rows;
        change(first, 'split-value', '25');
        change(first, 'paid-toggle', true);
        assert.equal(field(first, 'row-share-value').textContent, '2.53');
        assert.equal(field(first, 'paid-amount').value, '2.53');
        assert.deepEqual(ui.totals(), ['10.10', '2.53', '7.57']);
        change(first, 'paid-amount', '1.21');
        change(first, 'paid-toggle', false);
        ui.add.emit('click');
        change(ui.rows[1], 'split-value', '25.00');
        assert.deepEqual(ui.totals(), ['10.10', '5.06', '5.04']);
        ui.gross.value = '0.04';
        ui.form.emit('finance:totalsUpdated');
        change(first, 'split-value', '12.5');
        change(first, 'paid-toggle', true);
        assert.deepEqual(ui.totals(), ['0.04', '0.02', '0.02']);
        assert.equal(field(first, 'paid-amount').value, '1.21');
        change(first, 'paid-amount', '');
        change(first, 'paid-toggle', false);
        change(first, 'paid-toggle', true);
        assert.equal(field(first, 'paid-amount').value, '');
    });

    test(name + ' keeps percentage precision through the final cent', () => {
        const ui = mount(drawer);
        const [row] = ui.rows;
        for (const [gross, percent, expected] of [
            ['10.00', '33.35', '3.34'], ['80.00', '33.335', '26.67'],
            ['99999999.99', '1e-7', '0.10'], ['99999999.99', '99.99', '99989999.99'],
        ]) {
            ui.gross.value = gross;
            change(row, 'split-value', percent);
            assert.equal(field(row, 'row-share-value').textContent, expected);
            assert.equal(field(row, 'split-value').value, percent);
        }
    });

    test(name + ' preserves submitted amounts, fixed caps and input text', () => {
        const ui = mount(drawer, [{amountSubmitted: true}, {provider_paid_amount: '0.70', mark_paid_now: true}]);
        const [a, b] = ui.rows;
        change(a, 'split-mode', 'fixed');
        for (const [value, expected] of [['', '0.00'], ['-1', '0.00'], ['1.23', '1.23'], ['1.234', '1.23'], ['90', '10.10']]) {
            change(a, 'split-value', value);
            assert.equal(field(a, 'row-share-value').textContent, expected);
            assert.equal(field(a, 'split-value').value, value);
        }
        change(a, 'paid-toggle', true);
        assert.equal(field(a, 'paid-amount').value, '');
        change(b, 'split-value', '101');
        assert.deepEqual(ui.totals(), ['10.10', '10.10', '0.00']);
        assert.equal(field(b, 'split-value').value, '101');
        ui.gross.value = '';
        ui.form.emit('finance:totalsUpdated');
        assert.deepEqual(ui.totals(), ['0.00', '0.00', '0.00']);
        assert.equal(field(b, 'paid-amount').value, '0.70');
    });

    test(name + ' moves focus to a surviving field or Add and reindexes rows', () => {
        const ui = mount(drawer, [{}, {}, {}]);
        const [a, b, c] = ui.rows;
        field(b, 'remove-row').emit('click');
        assert.equal(ui.focused(), field(c, 'split-value'));
        assert.equal(field(c, 'split-value').name, 'provider_split_value[1]');
        field(c, 'remove-row').emit('click');
        assert.equal(ui.focused(), field(a, 'split-value'));
        assert.equal(field(a, 'remove-row').disabled, true);
        ui.add.emit('click');
        field(a, 'split-value').disabled = true;
        field(ui.rows[1], 'remove-row').emit('click');
        assert.equal(ui.focused(), ui.add);
    });
}
