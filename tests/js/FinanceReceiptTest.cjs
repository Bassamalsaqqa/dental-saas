'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const render = (locale, mode = 'invoice') => execFileSync('php', [
    path.join(__dirname, '../_support/fixtures/FinanceReceiptPresenter.php'), locale, mode,
], {encoding: 'utf8'});
const asset = name => fs.readFileSync(path.join(__dirname, '../../public/assets/js', name + '.js'), 'utf8');
const text = html => html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();

// The page installs the AJAX listener first. The deferred date widget validates in capture phase.
function control(value = '') {
    const listeners = new Map();
    return {
        value, dataset: {}, style: {removeProperty() {}}, message: '',
        setAttribute(key, val) { this[key] = val; },
        addEventListener(name, cb, capture) {
            if (!listeners.has(name)) listeners.set(name, []);
            listeners.get(name)[capture ? 'unshift' : 'push'](cb);
        },
        emit(name, defaultPrevented = false) {
            const event = {target: this, defaultPrevented, preventDefault() { this.defaultPrevented = true; }};
            for (const cb of listeners.get(name) || []) cb(event);
        },
        setCustomValidity(message) { this.message = message; },
        reportValidity() {
            if (this.message || (this.required && !this.value)) {
                this.emit('invalid');
                return false;
            }
            return true;
        },
    };
}
function fixture(html, locale, id = 'invoicePaymentForm', format = 'd/m/Y') {
    const provider = id === 'provider';
    const body = html.split(provider ? 'provider-payout-payment-form"' : '<form id="' + id + '"')[1].split('</form>')[0];
    const submitted = [];
    const form = control(), amount = control('10.00'), rate = control('1.00'), currency = control('ILS');
    const method = control('cash'), date = control('2026-02-15'), base = control(), fx = {}, account = {parentElement: {}};
    date.required = /<input [^>]*name="payment_date"[^>]*\brequired\b/.test(body);
    date.form = form;
    if (provider) form.dataset.url = body.match(/data-url="([^"]+)"/)[1];
    const options = body.split('name="payment_method"')[1].split('</select>')[0];
    const labels = new Map([...options.matchAll(/<option value="([^"]+)"[^>]*data-receiving-account="([^"]+)"/g)]
        .map(([, key, label]) => [key, label]));
    Object.defineProperty(method, 'selectedOptions', {get: () => [{dataset: {receivingAccount: labels.get(method.value)}}]});
    const fields = {
        '[data-settlement-rate]': rate, '[data-settlement-currency]': currency, '[data-settlement-base]': base,
        '[data-settlement-fx]': fx, 'input[name="amount_original"], input[name="amount"]': amount,
        'select[name="payment_method"]': method, '[data-receiving-account-label]': body.includes('data-receiving-account-label') ? account : null,
        'input[data-clinic-date="1"]': date,
    };
    form.querySelector = key => fields[key] || null;
    form.querySelectorAll = key => key.includes('clinic-date') ? [date] : [amount, currency, rate];
    form.reportValidity = () => date.reportValidity() && rate.reportValidity();
    const context = vm.createContext({
        document: {
            readyState: 'complete', documentElement: {getAttribute: () => locale === 'ar' ? 'rtl' : 'ltr'},
            getElementById: key => key === id ? form : key === 'studio-finance-fields-config'
                ? {textContent: JSON.stringify({value0: format})} : null,
            querySelector: () => null,
            querySelectorAll: key => key === 'form' || (provider && key === '.provider-payout-payment-form')
                ? [form] : key.includes('clinic-date') ? [date] : [],
        },
        StudioFinanceTask: {submit: (target, url) => {
            assert.equal(target, form);
            submitted.push([url, date.value, currency.value, rate.value, amount.value]);
        }},
    });
    context.window = context;
    vm.runInContext(asset('finance-calc'), context);
    vm.runInContext(html.match(/<script>(\s*const financeBaseCurrency[^]*?)<\/script>/)[1], context);
    vm.runInContext(asset('studio-finance-fields'), context);
    return {form, submitted, date, amount, rate, currency, base, fx, method, account, body};
}

for (const locale of ['en', 'ar']) {
    const html = render(locale);
    const language = locale === 'ar' ? /\p{Script=Arabic}/u : /Enter/;
    for (const [id, target] of [['invoicePaymentForm', '/finance/17/payments'], ['invoiceRefundForm', '/finance/17/payments/refund'],
        ['provider', '/finance/payouts/9/payments']]) {
        test(locale + ' ' + id + ' blocks cancelled, empty and impossible dates, then sends the corrected ISO date once', () => {
            const {form, submitted, date} = fixture(html, locale, id);
            form.emit('submit', true);
            assert.equal(submitted.length, 0);
            assert.equal(date.required, true);
            date.value = '';
            assert.equal(date.reportValidity(), false);
            assert.match(date.message, language);
            for (const raw of ['31/02/2026', '2026-02-31', '29/02/2026', ' ', '']) {
                date.value = raw;
                date.emit('input');
                form.emit('submit');
                assert.equal(submitted.length, 0, raw);
                assert.equal(date.value, raw);
                assert.match(date.message, language);
                assert.match(date.message, /DD\/MM\/YYYY/);
            }
            date.value = '29/02/2024';
            date.emit('input');
            assert.equal(date.message, '');
            form.emit('submit');
            assert.deepEqual(submitted.map(call => call.slice(0, 2)), [[target, '2024-02-29']]);
        });
        if (id === 'provider') continue;
        test(locale + ' ' + id + ' requires a new rate only when the receipt currency changes', () => {
            const {form, submitted, currency, rate, amount, fx, base} = fixture(html, locale, id);
            assert.ok(rate.readOnly && fx.hidden && !rate.required);
            for (const unit of ['USD', 'EUR', 'USD']) {
                currency.value = unit;
                currency.emit('input');
                currency.emit('change');
                assert.equal(rate.value, '');
                assert.equal(base.value, '');
                assert.ok(rate.required && !rate.readOnly && !fx.hidden);
                assert.equal(rate.reportValidity(), false);
                assert.match(rate.message, language);
                form.emit('submit');
                assert.equal(submitted.length, 0);
                rate.value = '3.57';
                rate.emit('input');
                currency.emit('change');
                amount.emit('input');
                assert.equal(rate.message, '');
                assert.equal(rate.value, '3.57');
                assert.equal(base.value, '35.70');
            }
            form.emit('submit');
            assert.deepEqual(submitted[0].slice(2), ['USD', '3.57', '10.00']);
            currency.value = 'ILS';
            currency.emit('change');
            assert.ok(fx.hidden && rate.readOnly && !rate.required);
            assert.equal(rate.value, '1.00');
        });
    }
    test(locale + ' clinic date formats and discard clear stale validation', () => {
        for (const [format, invalid, valid] of [['m/d/Y', '02/30/2026', '02/28/2026'], ['Y-m-d', '2026-02-30', '2026-02-28']]) {
            const {form, date, rate, currency, submitted} = fixture(html, locale, 'invoicePaymentForm', format);
            date.value = invalid;
            form.emit('submit');
            assert.match(date.message, language);
            currency.value = 'USD';
            currency.emit('change');
            assert.equal(rate.reportValidity(), false);
            form.emit('reset');
            assert.equal(rate.message, '');
            assert.equal(date.message, '');
            currency.value = 'ILS';
            currency.emit('change');
            date.value = valid;
            form.emit('submit');
            assert.deepEqual(submitted, [['/finance/17/payments', '2026-02-28', 'ILS', '1.00', '10.00']]);
        }
    });
    test(locale + ' account preview is read-only and history only uses recorded custody', () => {
        const {method, account, body} = fixture(html, locale);
        const [cash, bank, checks, invoice, unknown] = locale === 'ar'
            ? ['نقد الصندوق', 'الرصيد البنكي', 'شيكات في الحيازة', 'طريقة الدفع في الفاتورة', 'غير معروف']
            : ['Cash Box', 'Bank', 'Checks on Hand', 'Payment method on invoice', 'Unknown'];
        assert.doesNotMatch(body, /name="liquidity_account"/);
        assert.equal(account.textContent, cash);
        for (const [value, label] of [['card', bank], ['bank_transfer', bank], ['check', checks], ['other', bank], ['missing', '']]) {
            method.value = value;
            method.emit('change');
            assert.equal(account.textContent, label);
            assert.equal(account.parentElement.hidden, !label);
        }
        const viewer = render(locale, 'viewer');
        assert.doesNotMatch(viewer, /<form id="invoicePaymentForm"/);
        for (const record of [html, viewer]) {
            assert.ok(text(record.split('<dl class="fr-context">')[1].split('</dl>')[0]).includes(invoice));
            const cells = id => record.split('<tr id="receipt-' + id + '"')[1].split('</tr>')[0]
                .split('</td>').slice(0, -1).map(text);
            assert.equal(cells(31).length, record === viewer ? 8 : 9);
            assert.equal(cells(31)[3], cash);
            assert.equal(cells(32)[3], unknown);
            assert.equal(cells(33)[3], '—');
        }
        const expense = render(locale, 'expense');
        assert.match(expense, /<select [^>]*name="liquidity_account"/);
        assert.doesNotMatch(expense, /data-receiving-account="/);
    });
}
