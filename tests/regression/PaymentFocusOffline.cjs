'use strict';
// Real CI4 invoice controls, native dialogs and settlement loader. No payment or external requests.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');

async function check(browser, locale, width) {
    const html = execFileSync('php', ['tests/_support/fixtures/FinanceReceiptPresenter.php', locale, 'invoice'], {encoding:'utf8'});
    const payment = html.match(/<dialog id="paymentModal"[\s\S]*?<\/dialog>/)[0];
    const provider = html.match(/<dialog id="providerPayoutModal9"[\s\S]*?<\/dialog>/)[0];
    const reference = provider.match(/data-allocation-reference="([a-f0-9]{64})"/)[1];
    let reassigned = true;
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:820}});
    page.setDefaultTimeout(5000);
    const origin = 'http://127.0.0.1:57526';
    const errors = [];
    const requests = [];
    const arrivals = Array.from({length:4}, () => Promise.withResolvers());
    const frame = () => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        if (url.origin !== origin || request.method() !== 'GET') {
            errors.push('Unexpected contact or write');
            return route.abort();
        }
        if (url.pathname === '/finance/17') {
            return route.fulfill({contentType:'text/html;charset=utf-8',body:
                '<!doctype html><html lang="'+locale+'" dir="'+(locale === 'ar'?'rtl':'ltr')+'"><body class="studio">' +
                '<button id="open">Open</button><button id="next">Next</button>' + payment + provider +
                '<script type="application/json" id="finance-task-config">{}</script>' +
                '<script type="application/json" id="studio-settlement-config">{"base":"/finance","url":"/context","labels":{"settlementLoading":"…","settlementReady":"✓","settlementConflictHelp":"Review the payee"}}</script>' +
                '</body></html>'});
        }
        if (url.pathname === '/context' && url.searchParams.get('operation') === 'provider_payment' && url.searchParams.get('targets') === '9') {
            return route.fulfill({json:{success:true, context:{
                finance_id:17, request_key:'provider-9', settlement_revision:'fresh', transaction_id:'SYN-17', currency:'ILS',
                allocation_reference:reassigned?'b'.repeat(64):reference, facts:{paid:'0.00', total:'10.00', due:'10.00'}
            }}});
        }
        if (url.pathname === '/context' && url.searchParams.get('operation') === 'payment' && url.searchParams.get('targets') === '17') {
            arrivals[requests.length]?.resolve();
            requests.push(route);
            return;
        }
        errors.push(url.pathname);
        return route.abort();
    });
    await page.goto(origin+'/finance/17');
    for (const name of ['studio','studio-theme','studio-forms','studio-finance-record','studio-finance-task','studio-controls']) {
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    }
    for (const name of ['studio','studio-settlement','studio-finance-task']) {
        await page.addScriptTag({path:'public/assets/js/'+name+'.js'});
    }
    await page.evaluate(() => {
        const open = document.getElementById('open');
        document.getElementById('invoicePaymentForm').dataset.url = '/finance/17/payments';
        open.onclick = () => window.StudioFinanceTask.open('paymentModal', open);
    });
    async function issue(index, due) {
        const expiry = AbortSignal.timeout(3000);
        await Promise.race([arrivals[index].promise, new Promise((_, reject) => {
            expiry.addEventListener('abort', () => reject(Error('No invoice context for opening ' + index)), {once:true});
        })]);
        await requests[index].fulfill({json:{success:true, context:{
            finance_id:17, currency:'ILS', request_key:'synthetic-'+index, settlement_revision:'review-'+index,
            facts:{total:'100.00', due}
        }}});
    }
    const amount = page.locator('[data-receipt-amount]');
    const modal = page.locator('#paymentModal');
    async function reopen() {
        await page.evaluate(() => {
            window.StudioFinanceTask.requestClose('paymentModal');
            document.getElementById('open').click();
        });
        await frame();
    }
    await page.locator('#open').click();
    await issue(0, '80.00');
    await page.locator('[data-receipt-amount]:focus').waitFor();
    await reopen();
    if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
        path:process.env.DENTA_FOCUS_EVIDENCE+'/payment-'+locale+'-'+width+'.png'
    });
    assert(await modal.evaluate(el => el.open && !el.classList.contains('hidden')), 'Previous close hid the new payment');
    await issue(1, '65.00');
    await page.locator('form[data-verified-limit="65.00"] [data-receipt-amount]:focus').waitFor();
    assert(await amount.isEnabled());
    await reopen();
    await reopen(); // close again before the previous response is received
    await issue(3, '40.00');
    await page.locator('form[data-verified-limit="40.00"] [data-receipt-amount]:focus').waitFor();
    await issue(2, '60.00');
    await frame();
    assert.equal(await page.inputValue('[name=request_key]'), 'synthetic-3');
    assert.equal(await modal.locator('#invoicePaymentForm').getAttribute('data-verified-limit'), '40.00');
    await page.evaluate(() => {
        window.StudioFinanceTask.requestClose('paymentModal');
        document.getElementById('next').focus();
    });
    await frame();
    assert.equal(await page.evaluate(() => document.activeElement.id), 'next');
    // A different payee can have exactly the same invoice, allocation ID, currency and amount.
    const payout = page.locator('#providerPayoutModal9');
    const openPayout = () => page.evaluate(() => window.StudioFinanceTask.open('providerPayoutModal9', document.getElementById('next')));
    await openPayout();
    await payout.locator('.finance-task-feedback:visible').filter({hasText:'Review the payee'}).waitFor();
    assert.equal(await payout.locator('button[type="submit"]').isDisabled(), true);
    assert.equal(await payout.locator('[name=request_key]').count(), 0);
    assert.equal(await payout.locator('[data-finance-reconcile]').getAttribute('href'), '/finance/17#provider-allocation-9');
    if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
        path:process.env.DENTA_FOCUS_EVIDENCE+'/stale-payee-'+locale+'-'+width+'.png'
    });
    await page.evaluate(() => window.StudioFinanceTask.requestClose('providerPayoutModal9'));
    await frame();
    reassigned = false;
    await openPayout();
    await payout.locator('button[type="submit"]:enabled').waitFor();
    assert.equal(await payout.locator('[name=request_key]').inputValue(), 'provider-9');
    assert.equal(await payout.locator('[name=amount]').inputValue(), '10.00');
    assert.equal(await payout.locator('[data-settlement-fact=due]').innerText(), '10.00 ILS');
    assert.equal(await payout.locator('[data-settlement-fact=paid]').innerText(), '0.00 ILS');
    assert.deepEqual(errors, []);
    assert.equal(requests.length, 4);
    await page.close();
    console.log(locale, width, 'payment reopen, late response and keyboard focus passed');
}

(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM});
    try {
        for (const locale of ['en','ar']) for (const width of [390,1366]) await check(browser, locale, width);
    } finally { await browser.close(); }
})();
