// Offline rendered synthetic payout page. The harness serves only local assets and
// the supplied HTML. Simulate visibility explicitly for headless Chromium.
const assert = require('node:assert/strict');

module.exports = async function checkVisibility(page, stage) {
    const base = 'http://127.0.0.1:57591/finance/payouts';
    let release, reached;
    const held = new Promise(resolve => { release = resolve; });
    const ready = new Promise(resolve => { reached = resolve; });
    const writes = [];
    let switched = false;
    const row = page.locator('[data-money-review="1"]');
    const drawer = page.locator('#money-record-drawer');
    const change = hidden => page.evaluate(hidden => {
        Object.defineProperty(document,'hidden',{value:hidden,configurable:true});
        document.dispatchEvent(new Event('visibilitychange'));
    },hidden);
    await page.route('**/finance/settlement-context?*', route => route.fulfill({json:{success:true,context:{
        allocation_reference:'b'.repeat(64),request_key:'test',settlement_revision:'test',transaction_id:'TEST',currency:'ILS',facts:{total:10,paid:0,due:10}
    }}}));
    await page.route('**/finance/payouts/**', async route => {
        const request = route.request();
        const action = request.url().split('/').pop();
        const fields = new URLSearchParams(request.postData());
        if (['data','review-scope'].includes(action)) {
            assert.ok(fields.get('scope'));
            if (switched) return route.fulfill({status:action==='data'?403:404,json:{success:false}});
            if (action==='review-scope') return route.fulfill({json:{success:true}});
            const paid = writes.length>0;
            return route.fulfill({json:{recordsFiltered:1,data:[{id:1,finance_id:2,provider_name:'Synthetic',allocation_reference:'b'.repeat(64),gross_amount:30,clinic_share_amount:20,
                transaction_id:'TEST',currency:'ILS',status:paid?'paid':'unpaid',provider_share_amount:10,
                provider_paid_amount:paid?10:0,provider_balance_due:paid?0:10}]}});
        }
        if (action==='mark-paid') writes.push(request.url());
        if (stage===action) { reached(); await held; }
        return route.fulfill({json:{success:true,attempt:'a'.repeat(32),payout:1,finance:2}});
    });
    await page.goto(base);
    await row.press('Enter');
    await drawer.waitFor();
    if (stage.startsWith('reader')) {
        assert.equal(await drawer.locator('.money-record-actions button').count(),0);
        switched=true;
        if (stage==='reader-focus') {
            await change(true);
            assert.equal(await drawer.isVisible(),false);
            await change(false);
        } else {
            await page.keyboard.press('Escape');
            await page.locator('#money-search').fill('Synthetic');
        }
        await page.locator('.money-workspace .money-retry:visible').waitFor();
        assert.equal(await page.locator('#money-rows,#money-record-drawer,[data-payout-reviews]').count(),0);
        assert.equal(await page.locator('.money-workspace').getByText('Synthetic').count(),0);
    } else {
        await drawer.locator('.money-record-actions button:enabled').press('Enter');
        await page.locator('#money-confirm[open] [data-money-confirm-go]').press('Enter');
        await ready;
        await change(true);
        const received = page.waitForResponse('**/payouts/1/'+stage);
        release();
        await (await received).finished();
        await page.waitForFunction(()=>document.querySelector('.money-workspace').inert);
        await Promise.all([page.waitForNavigation(),change(false)]);
        await row.press('Enter');
        await drawer.waitFor();
        const paid = ['reviewed','mark-paid'].includes(stage);
        assert.equal(writes.length,paid?1:0);
        if (paid) assert.equal(await drawer.locator('.money-record-actions button').count(),0);
        if (!paid) {
            await drawer.locator('.money-record-actions button:enabled').press('Enter');
            await page.locator('#money-confirm[open] [data-money-confirm-go]:enabled').waitFor();
        }
    }
    assert.equal(await page.evaluate(()=>document.body.scrollWidth>innerWidth),false);
};
