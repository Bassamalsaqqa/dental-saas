// Supply a preflighted, loopback-only Playwright page and an independent
// fixture reader. Never log the request, activation path, headers or body.
'use strict';
const assert = require('node:assert/strict');

module.exports = async function confirm(page, snapshot, verifySaved) {
    const url = new URL(page.url());
    const email = /^\/auth\/activate\/\d+\/[a-f0-9]+\.[a-f0-9]+$/.test(url.pathname);
    const activation = email || /^\/auth\/activate\/\d+$/.test(url.pathname);
    assert(url.hostname === '127.0.0.1' && (activation || /^\/examinations?\/\d+\/duplicate$/.test(url.pathname)));
    assert(typeof snapshot === 'function' && typeof verifySaved === 'function');
    const before = await snapshot();
    if (activation) {
        assert(/^\?lang=(en|ar)$/.test(await page.locator('.access-language').getAttribute('href')));
    }
    const check = require('node:fs').readFileSync(__dirname + '/ConfirmationBrowser.js', 'utf8');
    assert.equal(await page.evaluate(check + '({submit:true})'), 'ready for native Enter');
    assert(before !== undefined);
    assert(require('node:util').isDeepStrictEqual(await snapshot(), before), 'denial changed fixture');
    const [response] = await Promise.all([
        page.waitForResponse(r => r.request().isNavigationRequest() && r.request().method() === 'POST'
            && new URL(r.url()).origin === url.origin && new URL(r.url()).pathname === url.pathname),
        page.keyboard.press('Enter'),
    ]);
    assert([302, 303].includes(response.status()));
    const request = response.request();
    const headers = await request.allHeaders();
    assert(headers.origin === url.origin);
    if (activation) assert(!headers.referer || headers.referer === url.origin + '/');
    const saved = await snapshot();
    await verifySaved(before, saved);
    // Replay only the submitted form against its original loopback path.
    const retry = await page.request.post(request.url(), {
        data: request.postDataBuffer(), maxRedirects: 0,
        headers: { 'content-type': headers['content-type'], origin: url.origin },
    });
    assert.equal(retry.status(), 403);
    assert(require('node:util').isDeepStrictEqual(await snapshot(), saved), 'replay changed fixture');
};
