// On a preflighted synthetic appointment form, using a dedicated browser context.
'use strict';
const assert = require('node:assert/strict');

module.exports = async function verifyPicker(page, expire) {
    const url = new URL(page.url());
    assert.equal(url.hostname, '127.0.0.1');
    assert.equal(url.pathname, '/appointment/create');
    const lang = await page.locator('html').getAttribute('lang');
    const picker = '#patientSelect + .select2 .select2-selection';
    async function open() {
        const [response] = await Promise.all([
            page.waitForResponse(r => new URL(r.url()).pathname === '/api/search/patients'),
            page.press(picker, 'Enter'),
        ]);
        assert.equal(new URL(response.url()).origin, url.origin);
        assert(!response.request().headers().authorization);
        return response.status();
    }

    assert.equal(await open(), 200);
    await page.waitForSelector('.select2-results__option--selectable');
    await page.keyboard.press('Enter');
    const patient = await page.inputValue('#patientSelect');
    assert(Number(patient) > 0);
    await expire();
    assert.equal(await open(), 401);
    const message = await page.innerText('.select2-results__message');
    assert.match(message, lang === 'ar' ? /انتهت الجلسة/ : /Session expired/);
    assert.equal(await page.inputValue('#patientSelect'), patient);
    assert.equal(page.url(), url.href);
    await page.keyboard.press('Escape');
};
