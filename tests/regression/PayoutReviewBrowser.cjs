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
        await drawer.locator('a[href$="#provider-payouts"]').waitFor();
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

    // Only use a dedicated context. Expire its cookies while the drawer is open.
    await page.context().clearCookies();
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await page.locator('.money-workspace .money-retry:visible').waitFor();
    assert.equal(await page.locator('[data-payout-reviews],#money-record-drawer,#money-rows').count(), 0);
};
