// Local PHP partials only. No connection to a database, gateway or mail server.
const {chromium} = require('playwright-core');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');

async function fixture(browser, lang, section, javaScriptEnabled = true, state = '') {
    const html = execFileSync('php', ['tests/regression/settings-schedule-ui.php', lang, section, state], {encoding:'utf8'});
    assert.doesNotMatch(html, /private_|Warning:|Fatal error:|(?:Studio|TenantMisc|UI)\.[a-z]/);
    const page = await browser.newPage({
        viewport:{width:390, height:844}, javaScriptEnabled, offline:true, serviceWorkers:'block'
    });
    page.setDefaultTimeout(4000);
    const posts = [], errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const request = route.request(), url = new URL(request.url());
        if (url.origin !== 'https://synthetic.invalid') return route.abort();
        if (request.method() === 'POST') {
            posts.push(new URLSearchParams(request.postData()));
            if (url.pathname === '/settings/updateChannelConfig' && request.headers()['x-requested-with'] === 'XMLHttpRequest') {
                if (posts.length === 1) return route.fulfill({status:422, json:{success:false, message:'retry', csrf_token:'rotated'}});
                return route.fulfill({json:{success:true, message:'saved', revision:'saved-' + posts.length, validated:false}});
            }
            return route.fulfill({contentType:'text/html',body:'<p>Recorded by fixture</p>'});
        }
        if (url.pathname === '/' || url.pathname === '/settings') return route.fulfill({contentType:'text/html',body:html});
        if (url.pathname === '/switch' && url.searchParams.get('retry') === 'b'.repeat(32)) {
            return route.fulfill({contentType:'text/html', body:'<h1>Continued</h1>'});
        }
        if (/^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname)) {
            return route.fulfill({path:'public' + url.pathname});
        }
        return route.abort();
    });
    const path = section === 'hours' ? '?tab=hours&retry=' + 'a'.repeat(32) + '#rooms'
        : ['email','sms'].includes(section) ? 'settings?tab=communications&subtab=' + section
            + (state === 'unrelated' ? '' : '&retry=' + 'a'.repeat(32)) : '';
    await page.goto('https://synthetic.invalid/' + path);
    assert.deepEqual(errors, []);
    return {page, posts, errors};
}

async function correctConnection(browser, locale, type) {
    const {page, posts, errors} = await fixture(browser, locale, type);
    const form = page.locator('[data-settings-config]');
    const save = form.locator('button[type=submit]');
    const summary = page.locator('[data-settings-errors]');
    const language = page.locator('.language-switch');
    const returnTo = async () => new URL(await language.evaluate(link => link.href)).searchParams.get('return_to');
    assert.equal(await summary.getAttribute('data-connection-error'), type);
    assert.ok(await summary.evaluate(node => node.matches(':focus')));
    const original = await returnTo();
    assert.equal(original, page.url() + '&retry=' + 'b'.repeat(32));
    if (type === 'sms') await page.fill('#sms_base_url', 'https://b.invalid');
    await save.click();
    const feedback = form.locator('[data-settings-feedback]');
    await feedback.filter({hasText:'retry'}).waitFor();
    assert.ok(await summary.isVisible());
    assert.ok(await form.locator('[data-channel-retry]').isVisible());
    assert.equal(await returnTo(), original);
    await form.locator('[type=password]').fill('replacement');
    await save.click();
    await feedback.filter({hasText:'saved'}).waitFor();
    assert.ok(await feedback.evaluate(node => node.matches(':focus')));
    assert.equal(await page.locator('[data-settings-errors],[data-recovered],[data-channel-retry],[data-retry-language]').count(), 0);
    assert.equal(await returnTo(), page.url());
    assert.equal(await form.locator('[type=password]').inputValue(), '');
    assert.equal(posts[1].get('csrf_test'), 'rotated');
    assert.equal(posts[1].get('channel_revision'), 'fixture');
    await form.locator(type === 'email' ? '#smtp_user' : '#sms_sender_id').fill('Desk2');
    assert.equal(await feedback.textContent(), '');
    await page.locator('#settings-menu').click();
    await page.locator('.settings-navigation a').first().click();
    await page.locator('#settings-discard[open]').waitFor();
    await page.keyboard.press('Escape');
    await save.click();
    await feedback.filter({hasText:'saved'}).waitFor();
    assert.equal(posts.length, 3);
    assert.equal(posts[2].get('channel_revision'), 'saved-2');
    assert.equal(posts[2].get(type === 'email' ? 'config[smtp_user]' : 'config[sender_id]'), 'Desk2');
    assert.deepEqual(errors, []);
    await page.close();
}

async function recover(browser, locale) {
    const unrelated = await fixture(browser, locale, 'email', true, 'unrelated');
    const notice = unrelated.page.locator('[data-settings-errors]');
    const text = await notice.innerText();
    assert.equal(await notice.getAttribute('data-connection-error'), null);
    for (const message of ['retry', 'saved']) {
        await unrelated.page.click('button[type=submit]');
        await unrelated.page.locator('[data-settings-feedback]').filter({hasText:message}).waitFor();
        assert.equal(await notice.innerText(), text);
    }
    assert.deepEqual(unrelated.errors, []);
    await unrelated.page.close();
    for (const type of ['email','sms']) {
        await correctConnection(browser, locale, type);
        const {page, posts} = await fixture(browser, locale, type, false);
        assert.equal(await page.locator('[data-recovered]').count(), 1);
        assert.equal(await page.locator('[type=password]').inputValue(), '');
        if (type === 'email') {
            assert.equal(await page.inputValue('#smtp_host'), 'b.invalid');
        } else {
            assert.equal(await page.inputValue('#sms_sender_id'), 'Desk');
            assert.equal(await page.inputValue('#sms_base_url'), '');
            assert.equal(await page.locator('#sms_base_url').getAttribute('required'), '');
            await page.fill('#sms_base_url', 'https://b.invalid');
        }
        await page.fill('[type=password]', 'replacement');
        await Promise.all([page.waitForRequest(r => r.method() === 'POST'), page.click('button[type=submit]')]);
        assert.equal(posts.length, 1);
        const email = type === 'email';
        assert.equal(posts[0].get(email ? 'config[smtp_host]' : 'config[base_url]'), email ? 'b.invalid' : 'https://b.invalid');
        assert.equal(posts[0].get(email ? 'config[smtp_pass]' : 'config[api_key]'), 'replacement');
        assert.equal(posts[0].has(email ? 'config[smtp_crypto]' : 'config[provider]'), false, 'Legacy value retained');
        await page.close();
    }
    const {page, posts, errors} = await fixture(browser, locale, 'hours');
    const name = page.locator('#setting-room-name-new');
    const hours = page.locator('form[action$="/save-schedule"] [type=submit]');
    assert.equal(await name.inputValue(), 'Room “A” & B');
    for (const button of [hours, page.locator('.settings-navigation a').last()]) {
        if (!(await button.isVisible())) await page.click('#settings-menu');
        await button.click();
        assert.ok(await page.isVisible('#settings-discard[open]'));
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => !document.querySelector('dialog[open]'));
        assert.equal(await name.inputValue(), 'Room “A” & B');
        assert.equal(posts.length, 0);
    }
    assert.equal(page.url(), 'https://synthetic.invalid/?tab=hours#rooms');
    const original = await name.inputValue();
    const warnings = [];
    page.on('dialog', async notice => {
        warnings.push(notice.type());
        await notice.dismiss();
    });
    const language = page.locator('[data-retry-language]');
    await name.fill('Room C');
    await language.click();
    assert.deepEqual(warnings, ['beforeunload']);
    assert.equal(await name.inputValue(), 'Room C');
    await name.fill(original);
    await language.click();
    await page.locator('h1').filter({hasText:'Continued'}).waitFor();
    assert.deepEqual(warnings, ['beforeunload']);
    assert.equal(posts.length, 0);
    assert.deepEqual(errors, []);
    await page.close();
    const kiosk = await fixture(browser, locale, 'kiosk');
    assert.match(await kiosk.page.locator('.settings-summary').innerText(), /English|إنجليز|انجليز/);
    const enable = kiosk.page.locator('[name=kiosk_enabled]');
    const save = kiosk.page.locator('form[data-kiosk-pin] [type=submit]');
    const pin = kiosk.page.locator('[name=kiosk_pin]');
    const confirm = kiosk.page.locator('[name=kiosk_pin_confirm]');
    await enable.check();
    await save.click();
    assert.equal(await pin.evaluate(el=>el===document.activeElement),true);
    assert.equal(kiosk.posts.length,0);
    await pin.fill('٠١٢٣');
    await confirm.fill('0111');
    await save.click();
    assert.equal(await confirm.evaluate(el=>el===document.activeElement),true);
    assert.equal(kiosk.posts.length,0);
    assert.equal(await enable.isChecked(),true);
    await confirm.fill('۰۱۲۳');
    await Promise.all([kiosk.page.waitForRequest(r=>r.method()==='POST'), save.click()]);
    assert.equal(kiosk.posts.length,1);
    assert.equal(kiosk.posts[0].get('kiosk_enabled'),'1');
    assert.equal(kiosk.posts[0].get('rendered_clinic_id'),'18');
    assert.equal(kiosk.posts[0].get('kiosk_revision'),'fixture');
    assert.deepEqual(kiosk.errors,[]);
    await kiosk.page.close();
    for (const state of ['view','plan','recovered','changed','saved']) {
        const {page,posts,errors} = await fixture(browser,locale,'kiosk',state!=='recovered',state);
        const form = page.locator('form[data-kiosk-pin]');
        if (['view','plan'].includes(state)) {
            assert.equal(await form.count(),0);
        } else {
            const button = form.locator('[name=kiosk_enabled]');
            assert.equal(await button.isChecked(),state==='recovered');
            assert.equal(await form.locator('[type=password]').evaluateAll(fields=>fields.every(f=>!f.value)),true);
            assert.equal(await form.evaluate(el=>el.hasAttribute('data-recovered')),state==='recovered');
            if (state==='saved') {
                await button.check();
                await Promise.all([page.waitForRequest(r=>r.method()==='POST'), form.locator('[type=submit]').click()]);
                assert.equal(posts.length,1);
                assert.equal(posts[0].get('kiosk_pin'),'');
            }
        }
        assert.deepEqual(errors,[]);
        await page.close();
    }
    console.log(locale, 'Recovered rooms, native and AJAX email and SMS, kiosk language, enablement, PIN validation, revision and read-only roles passed.');
}

(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const lang of ['en','ar']) await recover(browser, lang);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
