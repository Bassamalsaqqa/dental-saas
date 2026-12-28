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

async function openClinic(browser, locale, width, role, evidence, scenario, contact = '', workspace, touch = false) {
    const html = workspace || execFileSync('php', ['tests/standalone/WhatsAppClinicSettings.php', locale, role, evidence, scenario, contact], {encoding:'utf8'});
    assert.doesNotMatch(html, /private_|phone_number_id|body_param_keys|Warning:|Fatal error:/);
    const page = await browser.newPage({viewport:{width, height:800}, hasTouch:touch, offline:true, serviceWorkers:'block'});
    page.setDefaultTimeout(3000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        const origin = workspace?.includes('http://127.0.0.1:57591') ? 'http://127.0.0.1:57591' : 'https://fixture.invalid';
        if (url.origin === origin && /^\/assets\/(css|js)\/(studio[-\w]*|search-recovery)\.(css|js)$/.test(url.pathname)) {
            return route.fulfill({path:'public' + url.pathname});
        }
        return route.abort();
    });
    await page.setContent(html);
    await page.evaluate(() => {
        document.addEventListener('submit', event => {
            event.preventDefault();
            window.submission = Object.fromEntries(new FormData(event.target));
        });
    });
    assert.equal(await page.evaluate(() => document.dir), locale === 'ar' ? 'rtl' : 'ltr');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, locale + width);
    assert.doesNotMatch(await page.locator('.settings-content').textContent(), /Studio\.|UI\./);
    return {page, errors};
}

async function settingsReflow(browser, locale, workspace) {
    const {page, errors} = await openClinic(browser, locale, 320, 'editor', 'delivered', 'setup', '', workspace);
    const links = page.locator('.settings-navigation a');
    const menu = page.locator('#settings-menu');
    assert.ok(await menu.isVisible());
    assert.equal(await menu.getAttribute('aria-expanded'), 'false');
    assert.ok(await links.first().isHidden());
    assert.ok(await page.locator('#wa-status').evaluate(el => el.getBoundingClientRect().bottom < innerHeight));
    const next = page.locator('[data-wa-copy]');
    assert.ok(await next.isVisible());
    assert.ok(await next.evaluate(button => {
        const {bottom} = button.getBoundingClientRect();
        return bottom <= innerHeight && bottom <= document.querySelector('[data-wa-attempt]').getBoundingClientRect().top;
    }), 'Inactive clinic can act before reading delivery history');
    const staff = page.locator('section[aria-labelledby="wa-staff"]');
    assert.match(await staff.innerText(), locale === 'ar' ? /غير متاح حالياً/ : /assistant is unavailable/);
    assert.equal(await staff.locator('input, button, a').count(), 0);
    const example = staff.locator('summary');
    await example.press('Enter');
    assert.match(await staff.innerText(), /2026-06-01[\s\S]*100\.00 ILS[\s\S]*300\.00 ILS/);
    await example.press('Enter');
    if (workspace) {
        assert.ok(await page.locator('body.studio main.canvas .settings-content').isVisible());
        assert.equal(await page.locator('.settings-content [role=switch]').count(), 0);
        assert.ok(await page.locator('#wa-status').isVisible());
    }
    const labelSize = () => links.first().evaluate(el => parseFloat(getComputedStyle(el).fontSize));
    const normal = await labelSize();
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
    assert.equal(await labelSize(), normal * 2);

    for (const width of [1280,820,390,320]) {
        await page.setViewportSize({width, height:800});
        await page.waitForFunction(() => document.getElementById('settings-menu').hidden === (innerWidth > 850));
        if (await links.first().isHidden()) await menu.press('Enter');
        assert.ok(await links.first().isVisible());
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
        assert.equal(overflow, 0, `${locale} ${width}px at 200% text overflowed by ${overflow}px`);
        const labels = page.locator('.settings-heading :is(h1,p), .settings-navigation a span');
        const clipped = await labels.evaluateAll(nodes => nodes.filter(el => {
            const rect = el.getBoundingClientRect();
            const parent = el.parentElement.getBoundingClientRect();
            return !rect.width || !rect.height || el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1
                || rect.left < parent.left - 1 || rect.right > parent.right + 1
                || rect.top < parent.top - 1 || rect.bottom > parent.bottom + 1;
        }).map(el => el.textContent.trim()));
        assert.deepEqual(clipped, [], `${locale} ${width}px clipped labels`);
    }

    await menu.focus();
    for (const [index, link] of (await links.all()).entries()) {
        const steps = workspace && index === 0 ? 35 : 1;
        for (let i = 0; i < steps; i++) {
            await page.keyboard.press('Tab');
            if (await link.evaluate(el => el.matches(':focus'))) break;
        }
        assert.ok(await link.evaluate(el => {
            const rect = el.getBoundingClientRect();
            const style = getComputedStyle(el);
            const ring = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset);
            return el.matches(':focus-visible') && parseFloat(style.outlineWidth) > 0
                && rect.left >= ring && rect.right <= innerWidth - ring
                && rect.top >= ring && rect.bottom <= innerHeight - ring;
        }), await link.innerText());
    }
    await page.keyboard.press('Escape');
    assert.ok(await menu.evaluate(el => el.matches(':focus') && el.getAttribute('aria-expanded') === 'false'));
    await menu.press('Space');
    await links.and(page.locator('[aria-current=page]')).press('Enter');
    assert.ok(await links.first().isHidden());
    assert.ok(await menu.evaluate(el => el.matches(':focus')));
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale, 'Settings labels and keyboard at 200% text passed');
}

async function channelReflow(browser, locale) {
    const {page, errors} = await openClinic(browser, locale, 390, 'editor', 'empty', 'channels');
    const rows = page.locator('a.settings-channel');
    assert.deepEqual(await rows.evaluateAll(links => links.map(link => new URL(link.href).searchParams.get('subtab'))),
        ['whatsapp', 'email', 'sms']);
    for (const width of [390, 320]) {
        await page.setViewportSize({width, height:800});
        for (const scale of [100, 200]) {
            await page.evaluate(size => { document.documentElement.style.fontSize = size + '%'; }, scale);
            const failures = await rows.evaluateAll((links, open) => links.filter(link => {
                const label = link.querySelector('.settings-channel-open');
                const target = link.getBoundingClientRect();
                const text = document.createRange();
                text.selectNodeContents(label);
                return label.innerText !== open || text.getClientRects().length !== 1
                    || label.scrollWidth > label.clientWidth + 1 || link.scrollWidth > link.clientWidth + 1
                    || target.width < 44 || target.height < 44 || target.left < 0 || target.right > innerWidth;
            }).map(link => link.innerText), locale === 'ar' ? 'فتح' : 'Open');
            assert.deepEqual(failures, [], `${locale} ${width}px channels at ${scale}% text`);
        }
    }
    assert.deepEqual(errors, []);
    await page.close();
}

async function unavailable(browser, locale, width, scenario, contact = '', role = 'editor') {
    const {page, errors} = await openClinic(browser, locale, width, role, 'delivered', scenario, contact);
    const pane = page.locator('.settings-content');
    const status = await pane.locator('#wa-status').innerText();
    const warning = pane.locator('.settings-warning:visible');
    const blocked = ['setup', 'incomplete', 'inactivePlan', 'paused', 'validation'].includes(scenario);
    assert.match(status, scenario === 'paused' ? /paused|متوقّف/ :
        blocked ? /not enabled|غير مفعّل/ : /needs attention|بحاجة لمراجعة/);
    assert.equal(/unavailable right now|ما في إرسال تلقائي/.test(await warning.innerText()), blocked);
    const reasons = {
        setup: /No sender number|ما تحدّد رقم المرسِل/,
        incomplete: /Sending setup is incomplete|إعداد الإرسال مش مكتمل/,
        webhook: /Setup is incomplete|الإعداد مش مكتمل/,
        plan: /whether your plan includes|اشتراك العيادة/,
        limits: /sending limits|حدود الإرسال/,
        validation: /checked by support|يتأكّد من رقم المرسِل/,
        restricted: /No message types|ما في أنواع رسائل/,
    };
    const lines = await warning.locator('p:visible').allInnerTexts();
    assert.equal(lines.length, Number(blocked) + Number(scenario !== 'paused'), scenario);
    if (scenario !== 'paused') assert.match(lines.at(-1), reasons[scenario === 'inactivePlan' ? 'plan' : scenario]);
    if (blocked) assert.doesNotMatch(await warning.innerText(), /can’t confirm|ما بنقدر نأكّد/);
    assert.equal(await pane.locator('[role=switch],:checked,.settings-success,[data-wa-pause]').count(), 0);
    assert.ok(await pane.locator('[data-wa-attempt]').isVisible());
    assert.ok(await pane.locator('[data-wa-test]').isVisible());
    assert.ok(await pane.locator('[data-settings-test]').isHidden());
    const disclosure = pane.locator('[data-wa-preferences] summary');
    assert.ok(await disclosure.isVisible());
    assert.ok(await pane.locator('button[type=submit]').isHidden());
    if (role === 'viewer') {
        assert.equal(await pane.locator('form,input,button,a').count(), 0);
    } else if (contact) {
        const target = new URL(await pane.locator('[data-wa-support]').getAttribute('href'));
        assert.equal(target.href.split('?')[0], {
            chat:'https://wa.me/12025550147', email:'mailto:support+desk@example.invalid', phone:'tel:+12025550147',
            website:'https://example.invalid/support'
        }[contact]);
        if (contact === 'chat' || contact === 'email') {
            const message = target.searchParams.get(contact === 'chat' ? 'text' : 'body');
            assert.match(message, locale === 'ar' ? /واتساب/ : /WhatsApp/);
            if (scenario === 'webhook') assert.match(message, /check whether|تتأكّدوا/);
        }
        assert.equal(await pane.locator('[data-wa-copy]').count(), 0);
    } else {
        const request = pane.locator('#wa-request');
        if (scenario === 'webhook') assert.match(await request.inputValue(), /check whether|تتأكّدوا/);
        assert.ok(await request.evaluate(el => el.readOnly && el.scrollHeight <= el.clientHeight + 1));
        await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', {
            value:{writeText:async value => { window.copied = value; }}
        }));
        const copy = pane.locator('[data-wa-copy]');
        await copy.press('Enter');
        assert.equal(await page.evaluate(() => window.copied), await request.inputValue());
        assert.match(await pane.locator('[data-wa-copy-feedback]').innerText(), /still need to send|تبعت الطلب/);
        await page.evaluate(() => navigator.clipboard.writeText = async () => { throw Error(); });
        await copy.press('Space');
        assert.match(await pane.locator('[data-wa-copy-feedback]').innerText(), /manually|يدوي/);
        assert.ok(await request.evaluate(el => el.matches(':focus') && el.selectionEnd - el.selectionStart === el.value.length));
    }
    await disclosure.press('Enter');
    assert.equal(await pane.locator('[data-wa-preferences] strong').count(), 5);
    if (scenario === 'webhook') {
        assert.match(await pane.locator('[data-wa-saved]').innerText(), /Automatic delivery is off|الإرسال التلقائي متوقّف/);
        const labels = await pane.locator('[data-wa-preferences] small,[data-wa-preferences] p').allInnerTexts();
        assert.equal(labels.length, 5);
        for (const label of labels) assert.match(label, /^Saved choice|^خيار محفوظ/);
        assert.doesNotMatch(await pane.innerText(), /Saved for later|لوقت التفعيل|activation request|طلب تفعيل/);
    }
    assert.equal(await pane.locator(':checked').count(), 0);
    if (role === 'editor') {
        const disable = pane.getByRole('checkbox');
        assert.equal(await disable.count(), 5);
        assert.equal(await page.evaluate(() => window.submission), undefined);
        const save = pane.locator('button[type=submit]');
        assert.ok(await save.isDisabled());
        await page.keyboard.press('Tab');
        assert.ok(await disable.first().evaluate(el => el.matches(':focus-visible')));
        await page.keyboard.press('Space');
        assert.ok(await save.isEnabled());
        await page.keyboard.press('Space');
        assert.ok(await save.isDisabled());
        await page.keyboard.press('Space');
        await save.press('Enter');
        const {csrf, rendered_clinic_id, workflow_revision, ...changes} = await page.evaluate(() => window.submission);
        assert.deepEqual([csrf, rendered_clinic_id], ['synthetic','7']);
        assert.match(workflow_revision, /^[a-f0-9]{64}$/);
        assert.deepEqual(changes, {'trigger_toggles[appointment_reminder]':'0'});
    }
    await pane.locator('[data-wa-history] summary').press('Enter');
    assert.ok(await pane.locator('[data-wa-history] dl').isVisible());
    assert.ok(await pane.locator('[data-wa-attempt]').isVisible());
    assert.equal(await pane.evaluate(el => el.scrollWidth <= el.clientWidth), true);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale, width, role, scenario, contact || 'no contact', 'passed');
}

async function pause(browser, locale, width) {
    const {page, errors} = await openClinic(browser, locale, width, 'editor', 'pending', 'checked');
    assert.equal(await page.locator('.settings-message-status .settings-warning:visible').count(), 0);
    const switches = page.getByRole('switch');
    assert.equal(await switches.count(), 2);
    assert.equal(await page.locator('[role=switch]:checked').count(), 2);
    assert.ok(await page.locator('[data-wa-attempt]').isVisible());
    await page.locator('[data-wa-pause]').press('Enter');
    assert.equal(await page.locator(':checked').count(), 0);
    assert.match(await page.locator('[data-wa-pause-feedback]').innerText(), /Queued messages remain on hold|الرسائل المنتظرة بتظلّ متوقّفة/);
    assert.ok(await page.locator('[data-wa-saved]').isVisible());
    assert.equal(await page.evaluate(() => window.submission), undefined);
    const opener = page.locator('.settings-navigation a').first();
    if (await opener.isHidden()) await page.locator('#settings-menu').press('Enter');
    await opener.click();
    await page.locator('#settings-discard[open]').evaluate(dialog => {
        dialog.addEventListener('close', () => { window.discardClosed = true; }, {once:true});
    });
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => window.discardClosed);
    assert.ok(await opener.evaluate(el => el.matches(':focus')));
    await page.locator('button[type=submit]').press('Enter');
    const form = await page.evaluate(() => window.submission);
    assert.equal(form['trigger_toggles[appointment_reminder]'], '0');
    assert.equal(form['trigger_toggles[appointment_confirmation]'], '0');
    assert.equal(form['trigger_toggles[follow_up]'], undefined);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale, width, 'pause and review passed');
}

async function staleCheck(browser, locale, scenario) {
    const {page, errors} = await openClinic(browser, locale, 390, 'editor', 'pending', scenario);
    const conflict = JSON.parse(execFileSync('php', ['tests/standalone/WhatsAppClinicSettings.php', locale, 'stale-response']));
    assert.match(conflict.message, locale === 'ar' ? /حدّث الصفحة/ : /Reload and review/);
    const check = page.locator('[data-settings-test]');
    const revision = await check.getAttribute('data-setup-revision');
    assert.match(revision, /^[a-f0-9]{64}$/);
    const form = page.locator('[data-wa-form]');
    const workflow = form.locator('[name=workflow_revision]');
    const original = await workflow.inputValue();
    const input = form.locator('input[type=checkbox]').first();
    if (scenario === 'setup') {
        await page.locator('[data-wa-preferences] summary').click();
        await page.locator('[data-wa-history] summary').click();
    }
    await input.press('Space');
    assert.ok(await input.isChecked());
    await page.evaluate(conflict => {
        window.checks = [];
        window.fetch = async (url, options) => {
            window.checks.push(Object.fromEntries(options.body));
            if (window.checks.length === 1 && document.querySelector('[role=switch]')) {
                return {ok:true, json:async () => ({success:true, message:'previous result'})};
            }
            return {ok:false, status:409, json:async () => conflict};
        };
    }, conflict);
    if (scenario === 'off') {
        await check.press('Enter');
        await page.locator('#settings-confirm-proceed').press('Enter');
        await page.waitForSelector('[data-settings-test]:focus');
        assert.equal(await page.locator('[data-test-feedback]').textContent(), 'previous result');
        assert.ok(await input.isChecked());
    }
    await check.press('Enter');
    await page.locator('#settings-confirm-proceed').press('Enter');
    const reload = page.locator('[data-wa-reload]');
    await page.waitForSelector('[data-wa-reload]:focus');
    assert.equal(await page.locator('#wa-review-message').innerText(), conflict.message);
    assert.equal(await page.locator('[data-test-feedback]').textContent(), '');
    assert.equal(await page.locator('[data-wa-current]:visible').count(), 0);
    assert.equal(await reload.getAttribute('href'), 'https://fixture.invalid/settings?tab=communications&subtab=whatsapp');
    assert.equal(await workflow.inputValue(), original);
    assert.ok(await input.isChecked() && await input.isDisabled());
    assert.ok(await form.locator('[type=submit]').isDisabled());
    const requests = await page.evaluate(() => window.checks);
    assert.equal(requests.length, scenario === 'off' ? 2 : 1);
    for (const request of requests) {
        assert.deepEqual(request, {csrf:'synthetic', rendered_clinic_id:'7', setup_revision:revision});
    }
    await reload.press('Enter');
    await page.locator('#settings-discard[open]').waitFor();
    await page.keyboard.press('Escape');
    await page.waitForSelector('[data-wa-reload]:focus');
    assert.ok(await input.isChecked());
    assert.equal(await page.evaluate(() => window.submission), undefined);
    assert.deepEqual(errors, []);
    await page.close();
}

async function exercise(browser, locale, width, role, evidence = 'pending') {
    const {page, errors} = await openClinic(browser, locale, width, role, evidence, 'off');
    assert.equal(await page.locator('.settings-message-status .settings-warning:visible').count(), 0);
    assert.match(await page.locator('[data-wa-hold]').innerText(), /Automatic patient messages are off|رسائل المرضى التلقائية متوقّفة/);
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
    assert.equal(await page.locator('[data-wa-attempt] + .settings-help').count(), attempt === 'empty' ? 0 : 1);
    const testStatus = await page.locator('[data-wa-test]').innerText();
    if (evidence === 'empty') assert.equal(testStatus, locale === 'ar' ? 'لا توجد رسالة اختبار مسجّلة' : 'No test message recorded');
    else assert.equal(testStatus, expected[evidence][locale]);
    const switches = page.getByRole('switch');
    assert.equal(await switches.count(), 1);
    assert.ok(!(await switches.first().isChecked()));
    assert.equal(await page.locator('[data-wa-pause],[data-wa-copy],[data-wa-support]').count(), 0);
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
                    return Response.json({success:false, message:'retry', csrf_token:'rotated'});
                }
                return Response.json({success:true, message:'offline', csrf_token:'fresh'});
            };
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
        await switches.first().focus();
        assert.ok(await switches.first().evaluate(el => el.matches(':focus-visible')));
        await page.keyboard.press('Space');
        assert.ok(await switches.first().isChecked());
        await page.keyboard.press('Tab');
        assert.ok(await page.locator('[data-wa-preferences] summary').evaluate(el => el.matches(':focus-visible')));
        await page.keyboard.press('Enter');
        await page.keyboard.press('Tab');
        const disable = page.getByRole('checkbox').first();
        assert.ok(await disable.evaluate(el => el.name === 'trigger_toggles[follow_up]' && el.matches(':focus-visible')));
        await page.keyboard.press('Space');
        assert.ok(await disable.isChecked());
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

async function rehearse(browser, locale, width, outcome) {
    const steps = [];
    const role = 'editor';
    for (const action of ['connect','choose','permit',outcome,null]) {
        const html = execFileSync('php', ['tests/standalone/WhatsAppClinicSettings.php', locale, role, 'pending', 'off', '', JSON.stringify(steps)], {encoding:'utf8'});
        const {page, errors} = await openClinic(browser, locale, width, role, 'pending', 'off', '', html, width === 390);
        const pane = page.locator('[aria-labelledby="wa-practice"]');
        assert.ok(await pane.isVisible());
        assert.ok(await pane.evaluate(el => el.scrollWidth <= el.clientWidth));
        if (action === 'choose') await pane.locator('#wa-language').selectOption(locale);
        if (action === 'permit') {
            assert.equal(await pane.locator('blockquote').getAttribute('lang'), locale);
            assert.match(await pane.locator('blockquote').innerText(), /STOP|توقف/);
        }
        if (action) {
            await page.evaluate(() => document.addEventListener('submit', e => {
                window.practice = Object.fromEntries(new FormData(e.target, e.submitter));
            }));
            const button = pane.locator('button[value="'+action+'"]');
            if (width === 390) await button.tap();
            else await button.press('Enter');
            const data = await page.evaluate(() => window.practice);
            assert.equal(data.action, action);
            steps.push(data);
        } else {
            const expected = {send:/confirmed delivery|وصلت الرسالة/, reschedule:/appointment changed|الموعد تغيّر/,
                pause:/Sending paused|الإرسال متوقّف/, withdraw:/Permission withdrawn|انسحبت الموافقة/};
            assert.match(await pane.getByRole('status').innerText(), expected[outcome]);
        }
        assert.deepEqual(errors, []);
        await page.close();
    }
    console.log(locale, width, 'rehearsal', outcome, 'passed');
}

(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM});
    try {
        if (process.argv[2] === '--workspace') {
            const html = require('node:fs').readFileSync(0, 'utf8');
            assert.ok(html.includes('data-wa-attempt'));
            await settingsReflow(browser, process.argv[3], html);
            return;
        }
        for (const locale of ['en','ar']) {
            for (const [width, outcome] of [[320,'send'],[390,'reschedule'],[820,'withdraw'],[1280,'pause']]) {
                await rehearse(browser, locale, width, outcome);
            }
            for (const scenario of ['off','setup']) await staleCheck(browser, locale, scenario);
            await settingsReflow(browser, locale);
            await channelReflow(browser, locale);
            for (const width of [320,390,820,1280]) await unavailable(browser, locale, width, 'setup');
            await unavailable(browser, locale, 390, 'incomplete', 'chat');
            await unavailable(browser, locale, 390, 'inactivePlan', 'email');
            await unavailable(browser, locale, 320, 'setup', 'chat', 'viewer');
            await unavailable(browser, locale, 390, 'paused', 'chat');
            await unavailable(browser, locale, 390, 'webhook', 'chat');
            await unavailable(browser, locale, 320, 'webhook');
            await unavailable(browser, locale, 390, 'webhook', '', 'viewer');
            await unavailable(browser, locale, 820, 'plan', 'email');
            await unavailable(browser, locale, 1280, 'validation', 'phone');
            await unavailable(browser, locale, 320, 'limits', 'website');
            await unavailable(browser, locale, 320, 'restricted');
            for (const width of [320,820,1280]) await pause(browser, locale, width);
            for (const width of [360,768,1366]) await events(browser, locale, width);
            for (const width of [360,768,1366]) await exercise(browser, locale, width, 'editor');
            for (const status of ['empty','recorded','blocked','failed','pending','delivered']) {
                await exercise(browser, locale, 360, 'viewer', status);
            }
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
