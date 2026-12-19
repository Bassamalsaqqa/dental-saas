// Run from the repository root with playwright-core and sandbox-capable CHROMIUM.
const { chromium } = require('playwright-core');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');

async function events(browser, locale, width) {
    const html = execFileSync('php', ['tests/standalone/WhatsAppEventConsole.php', locale], {encoding:'utf8'});
    assert.doesNotMatch(html, /private_|Warning:|Fatal error:/);
    const page = await browser.newPage({viewport:{width, height:800}, offline:true, serviceWorkers:'block'});
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.setDefaultTimeout(3000);
    await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', {
        value: {writeText: async value => { window.copied = value; }}
    }));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== 'https://fixture.invalid') return route.abort();
        if (url.pathname === '/') return route.fulfill({contentType:'text/html', body:html});
        if (/^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname)) {
            return route.fulfill({path:'public' + url.pathname});
        }
        return route.abort();
    });
    await page.goto('https://fixture.invalid/?tab=webhooks');
    assert.deepEqual(errors, []);
    const pane = page.locator('#pane-webhooks');
    assert.ok(await pane.isVisible());
    assert.doesNotMatch(await pane.innerText(), /Studio\.|private_/);
    assert.equal(await pane.evaluate(el => el.scrollWidth <= el.clientWidth), true);
    const button = pane.locator('[data-copy-reference]').first();
    await button.focus();
    await page.keyboard.press('Enter');
    assert.equal(await page.evaluate(() => window.copied), 'WA-41');
    await page.evaluate(() => navigator.clipboard.writeText = async () => { throw Error(); });
    await page.keyboard.press('Enter');
    assert.match(await page.locator('#messaging-feedback').innerText(), /manually|يدوي/);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale, width, 'event copy and recovery passed');
}

async function exercise(browser, locale, width, role, evidence = 'pending') {
    const html = execFileSync('php', ['tests/standalone/WhatsAppClinicSettings.php', locale, role, evidence], {encoding:'utf8'});
    assert.doesNotMatch(html, /private_|phone_number_id|body_param_keys|Warning:|Fatal error:/);
    const page = await browser.newPage({viewport:{width, height:800}, offline:true, serviceWorkers:'block'});
    page.setDefaultTimeout(3000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin === 'https://fixture.invalid' && /^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname)) {
            return route.fulfill({path:'public' + url.pathname});
        }
        return route.abort();
    });
    await page.setContent(html);
    assert.equal(await page.evaluate(() => document.dir), locale === 'ar' ? 'rtl' : 'ltr');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, locale + width);
    assert.doesNotMatch(await page.locator('.settings-content').innerText(), /Studio\.|UI\./);
    const expected = {
        recorded: {ar:'سُجّل الإرسال ولم يتأكد وصول الرسالة بعد.', en:'Send recorded. Delivery is unconfirmed.'},
        blocked: {ar:'تم إيقاف الاختبار قبل إرسال الرسالة.', en:'Test blocked before sending.'},
        failed: {ar:'فشلت العملية. تواصل مع الدعم إذا تكرر ذلك.', en:'Failed. Contact support if this continues.'},
        pending: {ar:'قيد الانتظار. تحقّق مجددًا قبل إعادة المحاولة.', en:'Pending. Check again before retrying.'},
        delivered: {ar:'تم تأكيد وصول الرسالة', en:'Delivery confirmed'},
        empty: {ar:'لا توجد محاولة مسجّلة', en:'No attempt recorded'},
    };
    const attempt = role === 'editor' ? 'recorded' : ['recorded','delivered'].includes(evidence) ? evidence : 'empty';
    assert.equal(await page.locator('[data-wa-attempt]').innerText(), expected[attempt][locale]);
    const testStatus = await page.locator('[data-wa-test]').innerText();
    if (evidence === 'empty') assert.equal(testStatus, locale === 'ar' ? 'لا توجد رسالة اختبار مسجّلة' : 'No test message recorded');
    else assert.equal(testStatus, expected[evidence][locale]);
    const switches = page.getByRole('switch');
    assert.equal(await switches.count(), 5);
    assert.ok(await switches.nth(1).isDisabled());
    const check = page.locator('[data-settings-test]');
    const save = page.locator('button[type=submit]');
    if (role === 'viewer') {
        assert.equal(await page.locator('[role=switch]:enabled').count(), 0);
        assert.equal(await check.count() + await save.count(), 0);
    } else {
        await page.evaluate(() => {
            window.closes = 0;
            document.querySelector('#settings-confirm').addEventListener('close', () => window.closes++);
            let first = true;
            window.fetch = async (url, options) => {
                window.checkRequest = [url, options.method, options.headers['X-CSRF'], options.body.get('csrf'), options.body.get('rendered_clinic_id')];
                if (first) {
                    first = false;
                    return {ok:true, json:async () => ({success:false, message:'retry', csrf_token:'rotated'})};
                }
                return {ok:true, json:async () => ({success:true, message:'offline', csrf_token:'fresh'})};
            };
            document.addEventListener('submit', event => {
                event.preventDefault();
                window.submission = Object.fromEntries(new FormData(event.target));
            });
        });
        await check.focus();
        await page.keyboard.press('Enter');
        await page.locator('#settings-confirm[open]').waitFor();
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => window.closes === 1);
        await page.waitForSelector('[data-settings-test]:focus');
        await page.keyboard.press('Enter');
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        assert.equal(await page.evaluate(() => document.activeElement.id), "settings-confirm-proceed");
        await page.keyboard.press('Enter');
        await page.locator('#settings-confirm-error').waitFor();
        assert.equal(await page.locator('#settings-confirm-error').innerText(), 'retry');
        assert.deepEqual(await page.evaluate(() => window.checkRequest.slice(2)), ['synthetic','synthetic','7']);
        await page.locator('#settings-confirm-proceed').press('Enter');
        await page.waitForSelector('[data-test-feedback]:not(:empty)');
        await page.waitForFunction(() => window.closes === 2);
        assert.deepEqual(await page.evaluate(() => window.checkRequest),
            ['https://fixture.invalid/settings/testWhatsAppChannel','POST','rotated','rotated','7']);
        await page.waitForSelector('[data-settings-test]:focus');
        await page.keyboard.press('Tab');
        assert.ok(await switches.first().evaluate(el => el.matches(':focus-visible')));
        await page.keyboard.press('Space');
        assert.ok(await switches.first().isChecked());
        await page.keyboard.press('Tab');
        assert.ok(await switches.nth(2).isChecked());
        await page.keyboard.press('Space');
        assert.ok(!(await switches.nth(2).isChecked()));
        await save.focus();
        await page.keyboard.press('Enter');
        const form = await page.evaluate(() => window.submission);
        assert.equal(form.csrf, 'fresh');
        assert.match(form.workflow_revision, /^[a-f0-9]{64}$/);
        assert.equal(form.rendered_clinic_id, '7');
        assert.equal(form['trigger_toggles[appointment_reminder]'], '1');
        assert.equal(form['trigger_toggles[follow_up]'], '0');
        assert.equal(form['trigger_toggles[appointment_confirmation]'], undefined);
    }
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale, width, role, evidence, 'passed');
}

(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM});
    try {
        for (const locale of ['en','ar']) {
            for (const width of [360,768,1366]) await events(browser, locale, width);
            for (const width of [360,768,1366]) await exercise(browser, locale, width, 'editor');
            for (const status of ['empty','recorded','blocked','failed','pending','delivered']) {
                await exercise(browser, locale, 360, 'viewer', status);
            }
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
