// Signed-in, preflighted disposable fixture only. Supply two fresh sibling pairs.
// Hold responses after the real writer returns. No financial request is retried.
const assert = require('node:assert/strict');

module.exports = async function payoutReview(page, [[alpha, beta], [gamma, delta]]) {
    assert.equal(new URL(page.url()).origin, 'http://127.0.0.1:57591');
    const row = id => page.locator('#money-rows [data-money-review="'+id+'"]');
    const reviews = page.locator('[data-payout-reviews]');
    const drawer = page.locator('#money-record-drawer');
    const submit = async id => {
        await row(id).press('Enter');
        await drawer.locator('a[href$="?return_to=finance%2Fpayouts#provider-allocation-'+id+'"]').waitFor();
        assert(await drawer.locator('form').evaluate((form, id) => form.dataset.settlementUrl.endsWith('/'+id+'/payments'), id));
        await drawer.locator('.money-record-actions button:enabled').press('Enter');
        await page.locator('#money-confirm[open] [data-money-confirm-go]').press('Enter');
    };
    const writes = [];
    const count = request => { if (request.url().endsWith('/mark-paid')) writes.push(request.url().split('/').at(-2)); };
    page.on('request', count);
    async function hold(path) {
        let resume, ready, done;
        const gate = new Promise(resolve => { resume = resolve; });
        const waiting = new Promise(resolve => { ready = resolve; });
        const finished = new Promise(resolve => { done = resolve; });
        await page.route('**/payouts/'+path, async route => {
            const response = await route.fetch({maxRetries:0, maxRedirects:0});
            assert.equal((await response.json()).success, true);
            ready();
            await gate;
            try { await route.fulfill({response}); }
            catch (error) { if (!path.endsWith('/mark-paid')) throw error; }
            finally { done(); }
        }, {times:1});
        return {waiting, release:async () => { resume(); await finished; }};
    }
    const late = await hold(alpha+'/mark-paid');
    await submit(alpha);
    await late.waiting;
    await page.keyboard.press('Escape');
    await Promise.all([page.waitForNavigation(), submit(beta)]);
    await late.release();
    await reviews.locator('a[href$="-'+alpha+'"]').waitFor();
    assert.equal(await reviews.locator('a').count(), 1);
    const ack = await hold(gamma+'/reviewed');
    await submit(gamma);
    await ack.waiting;
    await page.keyboard.press('Escape');
    await row(delta).press('Enter');
    const focus = drawer.locator('.money-record-actions button:enabled');
    await focus.focus();
    await ack.release();
    await reviews.locator('a[href$="-'+gamma+'"]').waitFor({state:'detached'});
    assert(await focus.evaluate(el => el === document.activeElement));
    assert.equal(await reviews.locator('a').count(), 1);
    assert.deepEqual(writes, [alpha,beta,gamma].map(String));
    assert(await page.evaluate(() => document.body.scrollWidth <= innerWidth));
    page.off('request', count);

    // An ambiguous rejection must revalidate. A network failure must leave
    // the session reminder available when the operator chooses to reload.
    await page.keyboard.press('Escape');
    await page.route('**/payouts/'+alpha+'/reviewed', route => route.fulfill({
        status:404, json:{success:false}
    }), {times:1});
    const checked = page.waitForResponse('**/payouts/review-scope');
    await reviews.locator('button').press('Enter');
    assert.equal((await checked).status(), 200);
    await reviews.locator('button:enabled').waitFor();
    await page.route('**/payouts/review-scope', route => route.abort(), {times:1});
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    const retry = page.locator('.money-workspace .money-retry:visible');
    await retry.waitFor();
    assert.equal(await reviews.count(), 0);
    await Promise.all([page.waitForNavigation(), retry.press('Enter')]);
    await reviews.locator('a[href$="-'+alpha+'"]').waitFor();
    await row(delta).press('Enter');
    await focus.waitFor();

    // Only use a dedicated context. Expire its cookies while the drawer is open.
    await page.context().clearCookies();
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await page.locator('.money-workspace .money-retry:visible').waitFor();
    assert.equal(await page.locator('[data-payout-reviews],#money-record-drawer,#money-rows').count(), 0);
};

// Same synthetic operator in two independently signed-in contexts, each at the
// original clinic. The first account must have finance access at both clinics.
module.exports.switchClinic = async function switchClinic(page, otherSession, payout, original, alternate) {
    const base = 'http://127.0.0.1:57591';
    for (const tab of [page,otherSession]) assert.equal(tab.url(),base+'/finance/payouts');
    assert.notEqual(page.context(),otherSession.context());
    const post = (tab, path, fields, csrf = true) => tab.evaluate(async ({path,fields,csrf}) => {
        const data = new URLSearchParams(fields);
        if (csrf) data.set(document.querySelector('meta[name=csrf-name]').content,
            document.querySelector('meta[name=csrf-token]').content);
        const response = await fetch('/finance/payouts/'+path, {
            method:'POST', body:data, headers:{'X-Requested-With':'XMLHttpRequest'}
        });
        return {status:response.status, data:await response.json().catch(()=>null)};
    }, {path,fields,csrf});
    const scope = await page.evaluate(() => JSON.parse(document.querySelector('#money-workspace-config').textContent).reviewScope);
    assert.equal((await post(page,'review-scope',{scope},false)).status,403);
    const prepared = await post(page,payout+'/prepare',{scope});
    assert.equal(prepared.status,200);
    const fields = {scope,attempt:prepared.data.attempt};
    assert.equal((await post(otherSession,'review-scope',fields)).status,404);
    assert.equal((await post(otherSession,payout+'/reviewed',fields)).status,404);
    await page.reload();
    const link = page.locator('[data-payout-reviews] a');
    await link.waitFor();
    const switcher = await page.context().newPage();
    const choose = async clinic => {
        await switcher.goto(base+'/clinic/select');
        await Promise.all([switcher.waitForNavigation(),switcher.locator('button[name=clinic_id][value="'+clinic+'"]').click()]);
        await switcher.goto(base+'/finance/payouts');
    };
    try {
        await choose(alternate);
        const checked = page.waitForResponse('**/payouts/review-scope');
        await page.evaluate(() => window.dispatchEvent(new Event('focus')));
        assert.equal((await checked).status(),404);
        await page.locator('.money-retry:visible').waitFor();
        assert.equal(await link.count(),0);
        assert.equal((await post(switcher,payout+'/reviewed',fields)).status,404);
        await choose(original);
        await switcher.locator('[data-payout-reviews] a').waitFor();
        assert.equal((await post(switcher,payout+'/verify',fields)).status,200);
        assert.equal((await post(switcher,payout+'/reviewed',fields)).status,200);
    } finally { await switcher.close(); }
};
