'use strict';
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { test } = require('node:test');

const presenter = path.join(__dirname, '../_support/fixtures/FinanceReceiptPresenter.php');
for (const locale of ['en', 'ar']) {
    const render = mode => execFileSync('php', [presenter, locale, mode], { encoding: 'utf8' })
        .replace(/<script\b[^>]*>[^]*?<\/script>/g, '');
    test(locale + ' invoice shows the current due and one payment entry before document details', () => {
        const html = render('invoice');
        const [intro, details] = html.split('<dl class="fr-context">');
        assert.ok(details && details.includes('id="payment-history"'));
        assert.match(intro, /SYN-17[^]*id="finance-settlement"[^]*dir="ltr">80\.00 ILS<[^]*id="record-payment"[^]*data-finance-open="paymentModal"/);
        for (const marker of ['id="finance-settlement"', 'id="record-payment"', 'data-finance-open="paymentModal"', 'id="paymentModal"']) {
            assert.equal(html.split(marker).length, 2, marker);
        }
        assert.match(details, /data-finance-open="refundModal"/);
        const reviewed = render('converted').split('<dl class="fr-context">')[0];
        assert.match(reviewed, /F-42[^]*id="settlement-result"[^]*id="finance-settlement"[^]*data-review-entry[^]*id="record-payment"[^]*data-settlement-review="synthetic"/);
    });

    test(locale + ' viewers and unresolved invoices retain the summary without payment entry', () => {
        const viewer = render('viewer');
        const unresolved = render('unverified');
        assert.match(viewer.split('<dl class="fr-context">')[0], /80\.00 ILS/);
        assert.match(unresolved.split('<dl class="fr-context">')[0], /Check the currency and payments|راجع عملة الفاتورة/);
        for (const html of [viewer, unresolved]) {
            assert.doesNotMatch(html, /id="record-payment"|data-finance-open="paymentModal"|id="paymentModal"/);
        }
        assert.match(render('expense'), /class="fr-side"[^]*id="finance-settlement"[^]*id="record-payment"/);
    });
}
