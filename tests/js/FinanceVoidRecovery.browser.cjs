'use strict';
const assert = require('node:assert/strict');

// A dedicated, authenticated page on the preflighted private copy only. This commits one void.
// The harness supplies the 0.30 payment after a linked 0.10 refund and an independent DB reader.
module.exports = async (page, {invoice, payment, locale, readReversals}) => {
    const base = 'http://127.0.0.1:57591';
    assert(Number.isSafeInteger(invoice) && Number.isSafeInteger(payment));
    assert.deepEqual(await readReversals(), []);
    const path = '/finance/' + invoice;
    let contexts = 0, posts = 0, reversal;
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin !== base) return route.abort();
        if (url.pathname === '/finance/settlement-context') {
            contexts++;
            await new Promise(resolve => setTimeout(resolve, 400));
        }
        if (route.request().method() !== 'POST') return route.continue();
        posts++;
        if (posts !== 1 || url.pathname !== path + '/payments/' + payment + '/void') return route.abort();
        const response = await route.fetch({maxRetries:0, maxRedirects:0});
        const data = await response.json();
        assert(response.ok() && data.success);
        reversal = Number(data.settlement_result.receipts.finance[0].id);
        assert.deepEqual(await readReversals(), [{id:reversal, amount:'0.20'}]);
        return route.abort('failed');
    });
    await page.goto(base + path, {waitUntil:'domcontentloaded'});
    assert.equal(await page.locator('html').getAttribute('dir'), locale === 'ar' ? 'rtl' : 'ltr');
    const correct = page.locator('#receipt-' + payment + ' a[href*="correct_receipt=' + payment + '"][href$="#receipt-' + payment + '"]');
    await correct.press('Enter');
    await page.locator('#selected-receipt-actions:focus').waitFor();
    const selected = new URL(page.url());
    assert.equal(selected.pathname, path);
    assert.equal(selected.searchParams.get('correct_receipt'), String(payment));
    assert.equal(selected.hash, '#receipt-' + payment);
    const trigger = page.locator('[data-finance-void-payment="' + payment + '"]');
    assert.equal(await trigger.count(), 1);
    const dialog = page.locator('#studio-action-dialog[open]');
    const focused = element => element === document.activeElement;
    for (const choice of ['escape', 'cancel', 'confirm']) {
        await trigger.focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await dialog.waitFor();
        if (choice === 'confirm') {
            await dialog.locator('#action-dialog-reason').fill('Synthetic correction');
            await dialog.locator('[data-action-dialog-confirm]').press('Enter');
            break;
        }
        if (choice === 'escape') await page.keyboard.press('Escape');
        else await dialog.locator('[data-action-dialog-cancel]').press('Enter');
        await page.waitForFunction(selector => document.activeElement.matches(selector),
            '[data-finance-void-payment="' + payment + '"]:enabled');
        assert.equal(posts, 0);
    }
    const link = page.locator('#void-task a');
    await link.waitFor();
    assert(await link.evaluate(focused));
    const review = new URL(base + path + '?review=payments');
    if (selected.searchParams.has('return_to')) {
        review.searchParams.set('return_to', selected.searchParams.get('return_to'));
    }
    assert.equal(await link.evaluate(a => a.href), review.href + '#payment-history');
    const refreshed = page.waitForResponse(response => response.request().isNavigationRequest()
        && response.url().split('#')[0] === review.href);
    await page.keyboard.press('Enter');
    assert((await refreshed).ok());
    await page.locator('#receipt-' + reversal).waitFor({state:'attached'});
    await page.waitForLoadState('domcontentloaded');
    assert(await page.locator('#payment-history').evaluate(focused));
    assert.equal(await trigger.count(), 0);
    assert.equal(await correct.count(), 0);
    assert.equal(await page.locator('#receipt-' + reversal).count(), 1);
    assert.equal(contexts, 3);
    assert.equal(posts, 1);
    assert.deepEqual(await readReversals(), [{id:reversal, amount:'0.20'}]);
};
