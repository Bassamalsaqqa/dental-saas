// Exercise native form submission without patient records, a server or external assets.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');

(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM, chromiumSandbox: true});
    try {
        for (const [lang, text] of [['en','Original details'], ['ar','تفاصيل سابقة']]) {
            const page = await browser.newPage();
            await page.setContent(`<html lang="${lang}" dir="${lang === 'ar' ? 'rtl' : 'ltr'}">
                <form id="examination-form">
                <select id="patientSelect"><option value="1" data-gender="male">1</option><option value="2" data-gender="female">2</option></select>
                <div data-pregnancy-only><input type="hidden" name="health_update_pregnancy" value="0">
                <input type="checkbox" class="health-update-toggle" name="health_update_pregnancy" checked></div>
                <input type="checkbox" class="health-update-toggle" id="other">
                <div id="healthUpdateDetailsWrap"><textarea id="health_update_details" name="health_update_details">${text}</textarea></div>
                </form></html>`);
            await page.addScriptTag({path: 'public/assets/js/studio-clinical-form.js'});
            const fields = () => page.locator('form').evaluate(form => Object.fromEntries(new FormData(form)));
            assert.deepEqual(await fields(), {});
            await page.check('#other');
            assert.deepEqual(await fields(), {health_update_details: text});
            await page.fill('textarea', text + ' 2');
            await page.uncheck('#other');
            assert.deepEqual(await fields(), {});
            await page.check('#other');
            assert.deepEqual(await fields(), {health_update_details: text + ' 2'});
            await page.selectOption('#patientSelect', '2');
            assert.equal(await page.inputValue('textarea'), '');
            await page.check('[data-pregnancy-only] input[type=checkbox]');
            await page.uncheck('#other');
            await page.fill('textarea', text);
            await page.selectOption('#patientSelect', '1');
            assert.deepEqual(await fields(), {});
            await page.check('#other');
            assert.deepEqual(await fields(), {health_update_details: ''});
            await page.close();
        }
        console.log('Examination details EN/AR passed');
    } finally {
        await browser.close();
    }
})();
