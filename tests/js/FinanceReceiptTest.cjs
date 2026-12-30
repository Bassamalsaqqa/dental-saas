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
    const labels = new Map([...body.matchAll(/<input type="radio" name="payment_method" required value="([^"]+)"[^>]*data-receiving-account="([^"]+)"/g)]
        .map(([, key, label]) => [key, label]));
    const outgoing = new Map([...options.matchAll(/<option value="([^"]+)" data-accounts="([^"]+)"/g)]
        .map(([, key, accounts]) => [key, accounts]));
    const refundAccount = outgoing.size ? {options: ['', 'bank', 'safe_cash', 'undeposited_checks'].map(value => ({value}))} : null;
    Object.defineProperty(method, 'selectedOptions', {get: () => [{dataset: {
        receivingAccount: labels.get(method.value), accounts: outgoing.get(method.value),
    }}]});
    const left = {};
    const preview = body.includes('data-receipt-preview') ? {querySelector: () => left} : null;
    const receipt = id === 'invoiceRefundForm' ? Object.assign(control(), {
        options: [], selectedOptions: [], focus() { this.focused = true; },
        replaceChildren() { this.options = []; this.selectedOptions = []; this.value = ''; },
        add(option) {
            this.options.push(option);
            if (option.selected) { this.value = option.value; this.selectedOptions = [option]; }
        },
    }) : null;
    const fields = {
        '[name="related_payment_id"]': receipt, '#refundAccount': refundAccount,
        '#refundReceiptDetails': {}, '[data-targeted-receipt-stale]': {}, '[data-expected-receipt-id]': {},
        'button[type="submit"]': {},
        '[data-receipt-preview]': preview,
        '[data-settlement-rate]': rate, '[data-settlement-currency]': currency, '[data-settlement-base]': base,
        '[data-settlement-fx]': fx, 'input[name="amount_original"], input[name="amount"]': amount,
        'select[name="payment_method"]': method, '[data-receiving-account-label]': body.includes('data-receiving-account-label') ? account : null,
        'input[data-clinic-date="1"]': date,
    };
    form.id = id;
    if (body.includes('data-suggest-due')) form.dataset.suggestDue = '1';
    form.contains = () => false;
    form.querySelector = key => key === 'input[name="payment_method"]:checked' ? method.selectedOptions[0] : fields[key] || null;
    form.querySelectorAll = key => key.includes('clinic-date') ? [date] : [amount, currency, rate];
    form.reportValidity = () => date.reportValidity() && rate.reportValidity();
    const context = vm.createContext({
        queueMicrotask,
        Option: function(text, value, _, selected) { Object.assign(this, {text, value, selected, dataset:{}}); },
        document: {
            readyState: 'complete', documentElement: {getAttribute: () => locale === 'ar' ? 'rtl' : 'ltr'},
            getElementById: key => key === id ? form : key === 'clinic-dates-config'
                ? {textContent: JSON.stringify({...JSON.parse(html.split('id="clinic-dates-config">')[1].split('</script>')[0]), format})} : null,
            querySelector: () => null,
            querySelectorAll: key => key === 'form' || (provider && key === '.provider-payout-payment-form')
                ? [form] : key.includes('clinic-date') ? [date] : [],
        },
        StudioFinanceTask: {canSubmit: target => target === form, submit: (target, url) => {
            assert.equal(target, form);
            submitted.push([url, date.value, currency.value, rate.value, amount.value]);
        }},
    });
    context.window = context;
    vm.runInContext(asset('finance-calc'), context);
    vm.runInContext(html.match(/<script>(\s*const financeBaseCurrency[^]*?)<\/script>/)[1], context);
    vm.runInContext(asset('studio-clinic-dates'), context);
    return {dates: context, form, submitted, date, amount, rate, currency, base, fx, method, account, body, preview, left, receipt, refundAccount, sync: data => context.syncSettlementForm(form, data)};
}

for (const locale of ['en', 'ar']) {
    test(locale + ' affected invoice warning remains visible inside payment dialog', () => {
        const dialog = mode => render(locale, mode).match(/<dialog id="paymentModal"[^]*?<\/dialog>/)[0];
        assert.match(dialog('review-source'), /id="paymentModalDescription"[^]*?<strong class="money-warning">[^<]+<\/strong>/);
        assert.doesNotMatch(dialog('ordinary-source'), /class="money-warning"/);
    });

    test(locale + ' linked expense cannot invent a missing method', () => {
        const detail = render(locale, 'expense-linked-blank');
        assert.doesNotMatch(detail, /Finance\.<|\/finance\/17\/edit/);
        assert.ok(detail.includes(locale === 'ar' ? 'لم تُسجّل طريقة الدفع' : 'No payment method was recorded'));
        const edit = render(locale, 'expense-linked-edit');
        assert.doesNotMatch(edit, /<form/);
        assert.match(edit, /href="\/finance\/17"/);
        assert.ok(render(locale, 'expense-blank').includes('/finance/17/edit'));
    });

    test(locale + ' expense source review explains why editing is unavailable', () => {
        const detail = render(locale, 'expense-review');
        assert.ok(!detail.includes('/finance/17/edit'));
        assert.ok(detail.includes(locale === 'ar' ? 'مراجعة مصدره' : 'source is reviewed'));
        assert.ok(render(locale, 'expense').includes('/finance/17/edit'));
    });

    test(locale + ' corrected earnings retain original gross and recorded clinic share', () => {
        const detail = text(render(locale, 'corrected-share'));
        assert.ok(detail.includes(locale === 'ar' ? 'المبلغ الإجمالي الأصلي' : 'Original gross amount'));
        for (const amount of ['1,000.00', '240.00', '300.00', '560.00']) assert.ok(detail.includes(amount + ' ILS'));
        assert.ok(!detail.includes('760.00 ILS'));
        assert.ok(text(render(locale)).includes('90.00 ILS'));
    });

    const html = render(locale);
    test(locale + ' invalid credit stays editable with its limit, and review follows edit order', () => {
        const error = render(locale, 'credit-error');
        assert.match(error, /name="amounts\[9\]" value="99999"\s+aria-invalid="true" aria-describedby="credit-error-9" autofocus/);
        assert.match(error, /id="credit-error-9">[^<]*390\.00 ILS/);
        assert.match(error, /name="amounts\[2\]" value="300"/);
        const review = render(locale, 'credit-review');
        for (const page of [review, error]) assert.match(page, /name="rendered_clinic_id" value="42"/);
        assert.match(review, /data-credit-preview[^]*10\.00 ILS[^]*200\.00 ILS[^]*OLD[^]*NEW[^]*<details[^]*OLD[^]*NEW/);
        const settled = render(locale, 'settled');
        assert.match(settled, /id="credit-status">[^<]*(Nothing due|ما في مبلغ مستحق)/);
        assert.match(settled, /class="button secondary"[^>]*data-app-drawer-open="patientPaymentDrawer"/);
    });
    test(locale + ' equal payment copies keep a separate reference and the same issued number', () => {
        for (const id of [31,32]) {
            const copy = JSON.parse(render(locale, 'copy' + id));
            assert.equal(copy.reference, 'SYN-17');
            assert.equal(copy.sections[1][1]['Finance.paymentRecordReference'], '#' + id);
        }
        const rows = render(locale, 'ledger-25');
        assert.equal(rows.match(/data-ledger-row=/g).length, 25);
        for (let id=31; id<=55; id++) assert.ok(rows.includes('correct_receipt=' + id + '#receipt-' + id + '"'));
    });
    test(locale + ' credit covers the balance and an advance remains available', () => {
        const account = render(locale, 'covered');
        assert.match(account, /data-credit-offer/);
        assert.doesNotMatch(account, /#record-payment/);
        assert.match(account, /class="button secondary"[^>]*data-app-drawer-open="patientPaymentDrawer"/);
    });
    test(locale + ' suggest only a verified invoice amount and preserve edits and drafts', () => {
        const {form, amount, currency, sync} = fixture(html, locale);
        const context = {currency:'ILS', facts:{due:'42.55'}};
        amount.value = '';
        sync(context);
        assert.equal(amount.value, '');
        form.dataset.verifiedLimit = '42.55';
        sync(context);
        assert.equal(amount.value, '42.55');
        context.facts.due = form.dataset.verifiedLimit = '80.00';
        sync(context);
        assert.equal(amount.value, '80.00');
        amount.emit('input');
        context.facts.due = form.dataset.verifiedLimit = '95.00';
        sync(context);
        assert.equal(amount.value, '80.00');
        amount.value = '';
        sync(context);
        assert.equal(amount.value, '95.00');
        currency.value = 'USD';
        currency.emit('change');
        assert.equal(amount.value, '');
        currency.value = 'ILS';
        amount.value = '10.50';
        amount.emit('input');
        sync(context);
        assert.equal(amount.value, '10.50');
        currency.value = 'USD';
        amount.value = '';
        sync(context);
        assert.equal(amount.value, '');
        for (const mode of ['receipt-draft','expense','converted']) assert.doesNotMatch(render(locale, mode), /data-suggest-due/);
    });
    test(locale + ' keeps equal payments searchable by their visible references and limits cancellation', () => {
        const ledger = render(locale, 'ledger');
        for (const id of [31, 32]) {
            const row = ledger.split('#receipt-' + id + '" data-date=')[1].split('</tr>')[0];
            assert.match(row, new RegExp('<bdi dir="ltr">#' + id + '</bdi>'));
            assert.match(row, /SYN-17[^]*<details class="ledger-payment-actions"><summary class="patient-table-action">[^<]+<\/summary>[^]*data-ledger-action="refund"[^]*<\/details>/);
            assert.match(row, new RegExp('receipt_action=refund&amp;correct_receipt=' + id + '#receipt-' + id));
            assert.equal(row.includes('receipt_action=void'), id === 31);
        }
        const filtered = render(locale, 'ledger-search');
        assert.match(filtered, /correct_receipt=31#receipt-31/);
        assert.doesNotMatch(filtered, /correct_receipt=32#receipt-32/);
        assert.match(filtered, /1–1 \/ 1</);
    });
    test(locale + ' limits selected refunds to one entry, keeping prior review and sibling access', () => {
        const refundButtons = /<button\b[^>]*data-finance-open="refundModal"/g;
        assert.equal(html.match(refundButtons)?.length, 2);
        for (const mode of ['selected', 'selected-review']) {
            const selected = render(locale, mode);
            assert.equal(selected.match(refundButtons)?.length, 1);
            assert.match(selected, /correct_receipt=32#receipt-32/);
            if (mode === 'selected-review') {
                assert.match(selected, /data-review-entry[^]*href="#receipt-34"/);
                assert.match(selected, /data-preselect-receipt="31"\s+data-settlement-review="synthetic"/);
            }
        }
        const blocked = render(locale, 'selected-blocked');
        assert.match(blocked, /data-review-entry/);
        assert.doesNotMatch(blocked, refundButtons);
    });
    test(locale + ' shows the current targeted limit outside the select and clears stale details', () => {
        const {form, receipt, sync} = fixture(render(locale, 'selected'), locale, 'invoiceRefundForm');
        form.dataset.verifiedLimit = '13.00';
        form.dataset.preselectReceipt = '31';
        const context = {currency:'ILS', facts:{due:'30.00', patient_credit:'0.00'},
            reversible:{31:{amount:'8.00', method:'Card', date:'2026-03-01'}, 32:{amount:'5.00', date:'2026-03-01'}}};
        const details = form.querySelector('#refundReceiptDetails');
        sync(context);
        assert.equal(receipt.value, '31');
        assert.equal(receipt.options.length, 1);
        assert.equal(receipt.options[0].text, '01/03/2026');
        assert.match(details.textContent, /^Card · 8\.00 ILS · .*#31/);
        assert.equal(details.hidden, false);
        delete context.reversible[31];
        sync(context);
        assert.equal(receipt.value, '');
        assert.equal(details.textContent, '');
        assert.equal(details.hidden, true);
        assert.equal(form.querySelector('button[type="submit"]').disabled, true);
        assert.equal(form.querySelector('[data-targeted-receipt-stale]').hidden, false);
        assert.equal(form.querySelector('[data-expected-receipt-id]').value, '31');
    });
    const [receive, remaining, received, equivalent, after, unavailable, unknown, unknownUnit] = locale === 'ar'
        ? ['استلام دفعة', 'المتبقي الآن', 'المبلغ المستلم', 'ما يعادله بالعملة الأساسية', 'المتبقي بعد هذه الدفعة',
            'الرصيد التاريخي غير متاح', 'غير معروف', 'عملة غير معروفة']
        : ['Receive payment', 'Remaining now', 'Amount received', 'Base currency equivalent', 'Balance after this payment',
            'Historical balance unavailable', 'Unknown', 'Unknown currency'];
    test(locale + ' separates the current balance from the payment action and preserves outgoing payments', () => {
        for (const mode of ['receive', 'patient', 'provider']) {
            const choice = render(locale, mode);
            const link = choice.match(/<a [^>]*href="\/finance\/17#(record-[^"]+)"[^>]*>([^]*?)<\/a>/);
            assert.equal(link[1], mode === 'provider' ? 'record-provider-payment-17' : 'record-payment');
            assert.equal(text(link[2]), mode === 'provider' ? (locale === 'ar' ? 'تسجيل دفعة' : 'Record Payment') : receive);
            assert.ok(text(choice).includes(remaining));
            assert.ok(choice.slice(0, link.index).includes('<bdi dir="ltr">174.50 ILS</bdi>'));
        }
        assert.doesNotMatch(render(locale, 'print'), /174\.50|record-payment|<a /);
    });
    test(locale + ' keeps the patient in the invoice heading and out of payee details', () => {
        const record = render(locale, 'converted');
        const heading = record.split('</header>')[0];
        assert.match(heading, /SYN-17[^]*نور Test &amp; Co[^]*F-42[^]*href="\/patient\/42"/);
        assert.equal(record.match(/href="\/patient\/42"/g).length, 1);
        for (const id of ['paymentModal', 'refundModal']) {
            const dialog = record.split('<dialog id="' + id + '"')[1].split('</dialog>')[0];
            assert.match(dialog, /finance-task-identity[^]*نور Test &amp; Co[^]*F-42[^]*SYN-17/);
            assert.ok(dialog.includes('data-settlement-fact="' + (id === 'paymentModal' ? 'due' : 'refundable') + '"'));
            if (id === 'paymentModal') assert.ok(text(dialog).includes(remaining + ' 80.00 ILS'));
        }
        const expense = render(locale, 'expense');
        assert.doesNotMatch(expense.split('</header>')[0], /F-42|نور Test/);
        const identity = expense.match(/class="finance-task-identity">([^]*?)<\/div>/)[1];
        assert.match(identity, /Supplier/);
        assert.doesNotMatch(identity, /F-42|نور Test/);
    });
    test(locale + ' confirmation and prior payment separate received, booked, historical and current amounts', () => {
        for (const mode of ['converted', 'same-unit', 'legacy', 'unknown-unit']) {
            const record = render(locale, mode);
            const confirmation = record.split('id="settlement-result"')[1].split('</section>')[0];
            const review = record.split('data-review-entry')[1].split('</button>')[0];
            if (mode === 'converted') {
                assert.ok(text(confirmation).includes(after + ' 90.00 ILS'));
            } else {
                assert.ok(!text(confirmation).includes(after) && !text(confirmation).includes(unavailable));
            }
            assert.ok(text(review).includes(after + ' ' + (mode === 'converted' ? '90.00 ILS' : unavailable)));
            for (const summary of [text(confirmation), text(review)]) {
                assert.ok(summary.includes('F-42') && summary.includes('SYN-17'));
                assert.ok(summary.includes(remaining + ' 80.00 ILS'));
                if (mode === 'same-unit') {
                    assert.ok(summary.includes(received + ' 10.00 ILS') && !summary.includes(equivalent));
                } else {
                    const original = mode === 'legacy' ? unknown : '2.75 ' + (mode === 'converted' ? 'USD' : unknownUnit);
                    const booked = '10.00 ' + (mode === 'unknown-unit' ? unknownUnit : 'ILS');
                    assert.ok(summary.includes(received + ' ' + original));
                    assert.ok(summary.indexOf(equivalent + ' ' + booked) > summary.indexOf(received));
                }
            }
        }
    });
    test(locale + ' replay and reprint preserve unavailable posting history', () => {
        const replay = text(render(locale, 'replay').split('id="settlement-result"')[1].split('</section>')[0]);
        assert.ok(replay.includes(after + ' ' + unavailable));
        assert.ok(replay.includes(received + ' 10.00 ILS') && replay.includes(remaining + ' 80.00 ILS'));
        const copy = JSON.parse(render(locale, 'copy31'));
        assert.equal(copy.sections[1][1]['Finance.dueAfterPayment'], unavailable);
    });
    test(locale + ' shows the remaining invoice amount only from current, cent-exact receipt facts', () => {
        const {form, amount, preview, left, currency, rate} = fixture(html, locale);
        assert.ok(preview.hidden);
        assert.ok(fixture(html, locale, 'invoiceRefundForm').preview.hidden);
        assert.equal(fixture(render(locale, 'expense'), locale).preview, null);
        form.dataset.verifiedLimit = '250.00';
        for (const [value, expected] of [['75.50', '174.50 ILS'], ['250.01', ''], ['250', '0.00 ILS'], ['0', ''], ['1.333', '']]) {
            amount.value = value;
            amount.emit('input');
            assert.equal(preview.hidden, !expected);
            assert.equal(left.textContent, expected);
            assert.equal(Boolean(amount.message), !expected);
        }
        form.dataset.verifiedLimit = '23.00';
        currency.value = 'USD';
        currency.emit('change');
        amount.value = '1.50';
        amount.emit('input');
        assert.ok(preview.hidden);
        rate.value = '3.57';
        rate.emit('input');
        assert.equal(left.textContent, '17.64 ILS');
        assert.match(html, /invoicePaymentForm[^]*?review=payments#payment-history/);
    });
    test(locale + ' refund account follows the outgoing method and checks require an explicit choice', () => {
        const {method, refundAccount} = fixture(html, locale, 'invoiceRefundForm');
        for (const [value, selected, accounts] of [
            ['card', 'bank', ['bank']], ['cash', 'safe_cash', ['safe_cash']],
            ['check', '', ['bank', 'undeposited_checks']], ['', '', []],
        ]) {
            method.value = value;
            method.emit('change');
            assert.equal(refundAccount.value, selected);
            assert.deepEqual(refundAccount.options.filter(item => item.value && !item.disabled).map(item => item.value), accounts);
        }
    });
    test(locale + ' refund identifies one receipt, caps each choice and previews only the reopened debt', () => {
        const {form, receipt, body, amount, left, sync} = fixture(html, locale, 'invoiceRefundForm');
        assert.match(body, /name="related_payment_id" required/);
        assert.match(body, /name="liquidity_account"[^>]*required/);
        assert.match(body, /name="notes"[^>]*required/);
        form.dataset.verifiedLimit = '25.00';
        const context = {currency:'ILS', facts:{due:'30.00', patient_credit:'0.00'},
            reversible:{31:{amount:'10.00', method:'Card', date:'2026-03-01'}}};
        sync(context);
        assert.equal(receipt.value, '31');
        assert.match(receipt.options[0].text, /01\/03\/2026.*Card.*10.00 ILS/);
        assert.equal(left.textContent, '40.00 ILS');
        amount.value = '10.01';
        amount.emit('input');
        assert.ok(amount.message);
        assert.equal(left.textContent, '—');
        context.reversible[32] = {...context.reversible[31]};
        sync(context);
        assert.notEqual(receipt.options[1].text, receipt.options[2].text);
        context.reversible[32] = {amount:'15.00', date:'2026-03-02'};
        sync(context);
        assert.equal(receipt.value, '');
        assert.equal(left.textContent, '—');
        assert.ok(receipt.focused);
        receipt.value = '32';
        receipt.selectedOptions = [receipt.options[2]];
        receipt.emit('change');
        assert.equal(amount.message, '');
        assert.equal(left.textContent, '40.01 ILS');
        delete context.reversible[31];
        context.facts = {due:'0.00', patient_credit:'5.00'};
        sync(context);
        assert.equal(left.textContent, '5.01 ILS');
        amount.value = '4.99';
        amount.emit('input');
        assert.equal(left.textContent, '0.00 ILS');
    });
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
        test(locale + ' ' + id + ' uses the refreshed cap, rejects zero-rounded conversions and permits an exact payoff', () => {
            const {form, currency, rate, amount, base} = fixture(html, locale, id);
            form.dataset.verifiedLimit = '10.00';
            currency.value = 'USD';
            currency.emit('change');
            rate.value = '0.01';
            amount.value = '0.01';
            amount.emit('input');
            assert.ok(amount.message);
            assert.equal(base.value, '');
            amount.value = '5.01';
            rate.value = '2';
            rate.emit('input');
            assert.ok(amount.message);
            assert.equal(base.value, '10.02');
            amount.value = '5';
            amount.emit('input');
            assert.equal(base.value, '10.00');
            assert.equal(amount.message, '');
        });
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
    test(locale + ' discard restores the original draft rate after switching currency', () => {
        const {form, currency, rate, base} = fixture(render(locale, 'receipt-draft'), locale);
        currency.value = 'EUR';
        currency.emit('change');
        rate.value = '1.42';
        rate.emit('input');
        form.emit('reset');
        currency.value = 'USD';
        rate.value = '3.77';
        currency.emit('change');
        assert.equal(rate.value, '3.77');
        assert.equal(base.value, '37.70');
        currency.value = 'EUR';
        currency.emit('change');
        assert.equal(rate.value, '');
    });
    test(locale + ' shared history and finance dates preserve invalid input and normalize together', () => {
        const {dates, date} = fixture(html, locale);
        const start = control('29/02/2024');
        date.value = '2026-02-30';
        date.emit('click');
        assert.equal(date.type, 'text');
        assert.equal(dates.validateClinicDates([start, date], true), false);
        assert.equal(start.value, '29/02/2024');
        assert.equal(date.value, '2026-02-30');
        assert.match(date.message, language);
        date.value = '28/02/2026';
        date.emit('input');
        assert.equal(dates.validateClinicDates([start, date]), true);
        assert.equal(date.value, '28/02/2026');
        assert.equal(dates.validateClinicDates([start, date], true), true);
        assert.equal(start.value, '2024-02-29');
        assert.equal(date.value, '2026-02-28');
    });

    test(locale + ' repeated submit while pending does not restore a preview or send money again', () => {
        const {form, dates, submitted, preview} = fixture(html, locale);
        dates.StudioFinanceTask.canSubmit = () => false;
        preview.hidden = true;
        form.emit('submit');
        assert.equal(preview.hidden, true);
        assert.deepEqual(submitted, []);
    });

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
    test(locale + ' linked correction keeps the selected payment, cancellation and refund distinct', () => {
        const record = render(locale, 'correctable');
        assert.equal(record.match(/id="invoice-correction"/g)?.length, 1);
        assert.match(record, /data-correct-payment="31" data-kind="replace"/);
        assert.match(record, /data-correct-payment="31" data-kind="transfer"/);
        assert.match(record, /data-finance-void-payment="31"/);
        assert.match(record, /data-preselect-receipt="31"/);
        assert.doesNotMatch(record, /data-correct-payment="(32|33)"/);
        const panel = record.split('id="invoice-correction"')[1].split('</section>')[0];
        assert.match(panel, /name="new_date" readonly max="2026-02-15"/);
        assert.match(panel, /name="destination_patient".*data-studio-patient-picker/);
        assert.match(panel, /data-confirm .* hidden/);
        assert.match(panel, /F-42/);
        assert.match(panel, /data-private-earnings hidden/);
        assert.match(panel, /data-earnings hidden/);
        assert.doesNotMatch(panel, /(ReceiptLink|Finance|Studio|InvoiceCorrections)\.[a-zA-Z]+/);
        for (const mode of ['viewer','selected-fx','unverified','selected-blocked']) {
            assert.doesNotMatch(render(locale, mode), /data-correct-payment=|id="invoice-correction"/);
        }
    });
    test(locale + ' account preview is read-only and history only uses recorded custody', () => {
        const {method, account, body, form} = fixture(html, locale);
        const [cash, bank, checks, invoice, unknown] = locale === 'ar'
            ? ['نقد الصندوق', 'الرصيد البنكي', 'شيكات في الحيازة', 'الطريقة عند إصدار الفاتورة', 'غير معروف']
            : ['Cash Box', 'Bank', 'Checks on Hand', 'Method listed when invoiced', 'Unknown'];
        assert.doesNotMatch(body, /name="liquidity_account"/);
        assert.equal(account.textContent, cash);
        for (const [value, label] of [['card', bank], ['bank_transfer', bank], ['check', checks], ['other', bank], ['missing', '']]) {
            method.value = value;
            form.emit('change');
            assert.equal(account.textContent, label);
            assert.equal(account.parentElement.hidden, !label);
        }
        const unverified = render(locale, 'unverified');
        assert.doesNotMatch(unverified, /correct_receipt=|data-finance-void-payment="|id="void-task"|id="record-payment"|id="refundModal"/);
        assert.match(unverified, /Check the currency and payments|راجع عملة الفاتورة/);
        assert.match(html, /data-preselect-receipt="31"/);
        assert.match(html, /data-finance-void-payment="31"/);
        assert.doesNotMatch(html, /data-(preselect-receipt|finance-void-payment)="(32|33)"/);
        const selected = render(locale, 'selected');
        assert.equal(selected.match(/data-finance-void-payment="31"/g)?.length, 1);
        assert.equal(selected.match(/data-preselect-receipt="31"/g)?.length, 1);
        assert.doesNotMatch(selected, /correct_receipt=31/);
        const panel = selected.split('id="selected-receipt-actions"')[1].split('</section>')[0];
        assert.match(text(panel), /SYN-17.*2026-02-15.*10\.00 ILS.*8\.00 ILS/);
        assert.match(panel, /data-finance-void-payment="31"/);
        assert.match(panel, /data-preselect-receipt="31"/);
        const viewer = render(locale, 'viewer');
        assert.doesNotMatch(viewer, /<form id="invoicePaymentForm"|correct_receipt=|data-finance-void-payment="/);
        for (const record of [html, viewer]) {
            assert.ok(text(record.split('<dl class="fr-context">')[1].split('</dl>')[0]).includes(invoice));
            const cells = id => record.split('<tr id="receipt-' + id + '"')[1].split('</tr>')[0]
                .split('</td>').slice(0, -1).map(text);
            assert.equal(cells(31).length, record === viewer ? 9 : 10);
            assert.equal(cells(31)[3], cash);
            assert.equal(cells(32)[3], unknown);
            assert.equal(cells(33)[3], '—');
        }
        const expense = render(locale, 'expense');
        assert.match(expense, /<select [^>]*name="liquidity_account"/);
        assert.doesNotMatch(expense, /data-receiving-account="/);
    });
}

test('correction errors retain the draft and focus the editable amount', async () => {
    const nodes = new Map();
    let focused;
    const find = selector => {
        if (!nodes.has(selector)) nodes.set(selector, Object.assign(control(), {
            focus() { focused = this; }, removeAttribute(key) { delete this[key]; }, scrollIntoView() {},
        }));
        return nodes.get(selector);
    };
    const panel = find('invoice-correction'), form = find('form'), button = find('button');
    panel.querySelector = find;
    form.elements = {new_amount:find('amount'), new_date:control(), new_method:control(), notes:control()};
    form.reset = () => {};
    form.elements.new_method.options = [{value:'cash', text:'Cash'}];
    button.dataset = {kind:'replace', amount:'200', method:'cash', correctPayment:'31'};
    button.textContent = 'Correct';
    find('linked-reasons').options = [{value:'Reason'}];
    find('[role="status"].rl-live-feedback').id = 'invoice-correction-feedback';
    let error;
    find('[data-correction-history]').href = 'https://studio.invalid/finance/17?review=payments&return_to=patient%2F5#payment-history';
    vm.runInNewContext(asset('studio-invoice-correction'), {
        URL,
        window:{StudioFinanceTask:{post:async () => ({response:{ok:false,status:409},result:{error,message:'Check amount'}})}},
        document:{getElementById:find,querySelectorAll:()=>[button]}, financeBaseCurrency:'ILS', paymentReference:String,
        FormData:class extends Map { constructor() { super(); } },
    });
    button.emit('click');
    assert.equal(find('[data-correction-history]').href,
        'https://studio.invalid/finance/17?review=payments&return_to=patient%2F5&correct_receipt=31#receipt-31');
    for (const [value, code] of [['150.010','RECEIPT_INVALID_AMOUNT'],['450.01','RECEIPT_DUE_EXCEEDED']]) {
        error = code;
        const amount = form.elements.new_amount;
        amount.value = value;
        form.emit('submit');
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(focused, amount);
        assert.equal(amount.value, value);
        assert.equal(form.elements.notes.value, 'Reason');
        assert.equal(find('[data-inputs]').disabled, false);
        assert.equal(amount['aria-invalid'], 'true');
        assert.equal(amount['aria-describedby'], 'invoice-correction-feedback');
        amount.emit('input');
        assert.equal(amount['aria-invalid'], undefined);
        assert.equal(amount['aria-describedby'], undefined);
    }
});
