// From repo root with playwright-core and sandbox-capable Chromium installed.
// CHROMIUM may point to the trusted local browser executable.
'use strict';
const { chromium } = require('playwright-core');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');
const modes = ['assign', 'fallback', 'replace', 'other', 'restore', 'outside'];
const choices = ['demote_to_staff', 'keep_role', 'deactivate_membership'];

async function exercise(browser, locale, state, width, missing = false) {
    const html = execFileSync('php', ['tests/regression/administrator/render.php', locale, state], {encoding:'utf8'});
    assert(!/Warning:|Fatal error:/.test(html));
    const page = await browser.newPage({viewport:{width, height:800}, serviceWorkers:'block', offline:true});
    page.setDefaultTimeout(2500);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (missing && url.pathname.endsWith('/studio-admin-review.js')) return route.abort();
        if (url.origin === 'https://localhosttests' && /^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname)) {
            return route.fulfill({path:'public' + url.pathname});
        }
        return route.abort();
    });
    await page.setContent(html);
    assert.deepEqual(errors, []);
    assert.equal(await page.locator('html').getAttribute('dir'), locale === 'ar' ? 'rtl' : 'ltr');
    await page.evaluate(() => {
        window.events = [];
        window.addEventListener('submit', event => {
            const blocked = event.defaultPrevented;
            event.preventDefault();
            const form = event.target;
            if (!form.action.includes('/admin/')) return;
            events.push({blocked, action:form.action, button:event.submitter?.value ?? null,
                data:[...new FormData(form, event.submitter)]});
        });
    });
    const profile = state === 'profile';
    const review = page.locator(profile ? '#platform-account-confirm' : '#clinic-final-review');
    const proceed = review.locator('[data-clinic-proceed],[data-account-proceed]');
    const enter = async locator => { await locator.focus(); await page.keyboard.press('Enter'); };
    const confirmLabel = (await proceed.textContent()).trim();
    if (!profile && !missing) {
        const title = review.locator('h2');
        const initialTitle = (await title.textContent()).trim();
        const renewal = page.locator('form[action$="/subscription/extend"]');
        const label = await renewal.locator('[data-term-review]').getAttribute('data-term-review');
        assert.notEqual(label, confirmLabel);
        assert.equal(await renewal.locator('[name=renew_today]').inputValue(), '1');
        await renewal.locator('select').selectOption('monthly');
        const submit = renewal.locator('button[type=submit]');
        await enter(submit);
        assert.equal(await title.textContent(), label);
        assert.equal(await proceed.textContent(), label);
        await review.locator('[data-clinic-cancel]').click();
        await page.waitForFunction(label => document.querySelector('[data-clinic-proceed]').textContent === label, confirmLabel);
        assert.equal(await title.textContent(), initialTitle);
        assert(await submit.evaluate(b => b === document.activeElement));
    }
    const accepted = () => page.evaluate(() => events.filter(e => !e.blocked));
    for (const item of profile ? modes : [state]) {
        const outside = item === 'outside';
        const mode = outside ? 'restore' : item;
        const replacement = ['other','replace'].includes(mode);
        const id = outside ? 'restore-clinic-76' : profile ? 'membership-' + (51 + modes.indexOf(item))
            : 'clinic-admin-' + (mode === 'fallback' ? 'assign' : mode);
        const launcher = page.locator('[data-dialog="' + id + '"]').first();
        await enter(launcher);
        const source = page.locator('#' + id);
        const form = source.locator('form[action*="/admin/"]');
        const button = form.locator('button[type=submit]');
        if (profile) await form.locator('[name=reason]').fill('سبب <reason>');
        else if (mode !== 'restore') await form.locator('select').evaluate(s => {
            s.value = '41';
            s.dispatchEvent(new Event('change',{bubbles:true}));
        });
        assert(await source.evaluate(d => d.scrollWidth <= d.clientWidth + 1));
        if (missing) {
            assert.equal(await form.getAttribute('method'), 'dialog');
            assert(await button.isDisabled());
            const notice = form.locator('[role=status][data-review-unavailable]');
            assert(await notice.isVisible());
            assert.equal(/[\u0600-\u06ff]/.test(await notice.textContent()), locale === 'ar');
            await button.evaluate(b => b.click());
            if (profile) await form.locator('[name=reason]').press('Enter');
            else if (mode !== 'restore') await form.locator('select').press('Enter');
            assert.equal(await page.evaluate(() => events.length), 0);
            assert(!(await review.isVisible()));
            await source.evaluate(d => d.close());
            await page.waitForFunction(id => document.activeElement.dataset.dialog === id, id);
            continue;
        }
        assert.equal(await form.getAttribute('method'), 'post');
        assert(!(await form.locator('[data-review-unavailable]').isVisible()));
        await button.evaluate(b => { b.name = 'intent'; b.value = 'reviewed'; });
        for (const choice of replacement ? choices : [null]) {
            if (choice) await form.locator('[value="' + choice + '"]').check();
            await enter(button);
            await review.waitFor({state:'visible'});
            assert.equal((await proceed.textContent()).trim(), confirmLabel);
            assert.equal(await page.evaluate(() => events.at(-1).blocked), true);
            await review.evaluate((dialog, {mode, choice, profile, clinic, locale}) => {
                const check = (ok, message) => { if (!ok) throw Error(message); };
                const ui = JSON.parse(document.querySelector('#admin-review-config').textContent);
                const title = ui[mode === 'fallback' ? 'confirm' : choice ? 'replace' : mode];
                check(dialog.querySelector('h2').textContent === title && /[\u0600-\u06ff]/.test(title) === (locale === 'ar'), 'operation');
                const values = [...dialog.querySelectorAll('dd')].map(node => node.textContent);
                for (const id of [clinic,41,...(choice ? [42] : [])]) {
                    check(values.some(v => v.startsWith('\u2066#' + id + '\u2069 · \u2068') &&
                        v.endsWith(id === clinic ? 'West\u2069' : 'Smith\u2069')), 'identity ' + id);
                }
                check(values.includes(mode === 'restore' ? ui.repair : ui.promotion), 'effect');
                if (profile) check(values.includes('سبب <reason>'), 'reason');
                if (choice) {
                    const caption = document.querySelector('dialog[open] input[type=radio]:checked').closest('label').textContent.trim();
                    check(values.includes(caption) && values.includes(ui[choice]) && !values.includes(choice), 'selected terms');
                }
                check(!dialog.querySelector('dd *') && dialog.scrollWidth <= dialog.clientWidth + 1, 'review fit and text');
            }, {mode,choice,profile,clinic:profile ? 71 + modes.indexOf(item) : 71,locale});
            await page.keyboard.press('Escape');
            await review.waitFor({state:'hidden'});
            assert(await button.evaluate(b => b === document.activeElement));
            await enter(button);
            await form.evaluate(f => { f.elements.fixture_nonce.value = 'refreshed'; });
            const expected = await button.evaluate(b => ({blocked:false, action:b.form.action,
                button:b.value, data:[...new FormData(b.form,b)]}));
            const count = (await accepted()).length;
            await enter(proceed);
            const actual = await accepted();
            assert.equal(actual.length,count+1);
            assert.deepEqual(actual.at(-1), expected);
            const fields = Object.fromEntries(expected.data);
            assert.equal(fields.fixture_nonce,'refreshed');
            assert.equal(fields.intent,'reviewed');
            if (profile) {
                assert.equal(fields.clinic_id, String(71 + modes.indexOf(item)));
                assert.equal(fields.reason, 'سبب <reason>');
                assert(expected.action.endsWith('/users/41/admin/' + (mode === 'restore' ? 'restore' : 'designate')));
            } else {
                assert.equal(fields.user_id, '41');
                assert(expected.action.endsWith('/clinics/71/admin/' + (mode === 'fallback' ? 'assign' : mode)));
            }
            if (choice) {
                assert.equal(fields.previous_admin_action,choice);
                assert.equal(fields.expected_admin_id,'42');
            } else if (mode === 'restore') assert.equal(fields.expected_designated_admin_id,'41');
            else if (profile) assert.equal(fields.expected_admin_id,'');
        }
        if (profile && mode === 'assign') {
            await enter(button);
            await source.evaluate(d => d.close());
            await review.waitFor({state:'hidden'});
            await page.waitForFunction(() => document.activeElement.dataset.dialog === 'membership-51');
            continue;
        }
        if (mode === 'replace') await staleChecks(form, review, profile);
        if (profile && mode === 'restore' && !outside) {
            const unrelated = source.locator('form[action$="/remove"]');
            await unrelated.locator('button').press('Enter');
            assert.equal(await review.locator('h2').textContent(), await unrelated.getAttribute('data-account-confirm'));
            await page.keyboard.press('Escape');
        }
        await source.evaluate(d => { window.closedSource = new Promise(resolve =>
            d.addEventListener('close', () => resolve(true), {once:true})); });
        await page.keyboard.press('Escape');
        await page.evaluate(() => window.closedSource);
        assert(await launcher.evaluate(b => document.activeElement === b));
    }
    if (state === 'replace') {
        await enter(page.locator('[data-dialog="clinic-admin-password"]'));
        const password = page.locator('#clinic-new-password');
        await password.fill('synthetic-only');
        await password.press('Enter');
        assert.equal(await review.locator('dd').last().textContent(), await page.evaluate(() =>
            JSON.parse(document.querySelector('#clinic-ui').textContent).hidden));
        assert(!(await review.textContent()).includes('synthetic-only'));
        assert((await review.textContent()).includes('synthetic@example.test'));
        assert.equal(await page.locator('#clinic-admin-password input[name=expected_admin_id]').inputValue(),'42');
        assert.equal(await page.locator('#clinic-admin-password input[name=expected_email]').inputValue(),'synthetic@example.test');
        await page.keyboard.press('Escape');
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => document.querySelector('#clinic-new-password').value === '');
        const dateForm = page.locator('form[action$="/subscription/update-dates"]');
        await dateForm.locator('..').locator('summary').click();
        assert.equal(await dateForm.locator('input[name=time_basis]').inputValue(), 'UTC');
        assert.equal(await dateForm.locator('input[name=expected_start_at]').inputValue(),'2026-10-25 01:30:00');
        await dateForm.locator('input[name=end_at]').fill('2028-11-05T11:30');
        await enter(dateForm.locator('button[type=submit]'));
        assert((await review.textContent()).includes('2026-10-25 01:30'));
        assert((await review.textContent()).includes('UTC'));
        await page.keyboard.press('Escape');
    }
    assert.deepEqual(errors, []);
    await page.close();
}

async function staleChecks(form, review, profile) {
    const page = form.page();
    const button = form.locator('button[type=submit]');
    await button.press('Enter');
    await review.locator('footer button').first().click();
    assert(await button.evaluate(b => b === document.activeElement));
    await button.press('Enter');
    await page.mouse.click(1,1);
    await review.waitFor({state:'hidden'});
    await form.evaluate(async (f, profile) => {
        const dialog = document.querySelector('#platform-account-confirm,#clinic-final-review');
        const proceed = dialog.querySelector('[data-account-proceed],[data-clinic-proceed]');
        const source = f.closest('dialog');
        const button = f.querySelector('button[type=submit]');
        const expected = f.elements.expected_admin_id;
        const pause = () => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        const check = (ok, label) => { if (!ok) throw Error(label); };
        const accepted = () => events.filter(event => !event.blocked).length;
        const start = accepted();
        function open() {
            f.requestSubmit(button);
            check(dialog.open && events.at(-1).blocked, 'new review');
        }
        function stale(label, change, repair) {
            open();
            change();
            proceed.click();
            check(!dialog.open && accepted() === start, label);
            repair();
        }
        const action = f.action;
        stale('route', () => f.action += '?different', () => f.action = action);
        stale('method', () => f.method = 'get', () => f.method = 'post');
        stale('review identity', () => dialog.querySelector('dd').textContent = 'changed', () => {});
        stale('incumbent', () => expected.value = '77', () => expected.value = '42');
        stale('submitter', () => button.value = 'different', () => button.value = 'reviewed');
        stale('disabled', () => button.disabled = true, () => button.disabled = false);
        const parent = button.parentElement;
        stale('removed', () => button.remove(), () => parent.append(button));
        stale('choice', () => f.elements.previous_admin_action.value = 'keep_role',
            () => f.elements.previous_admin_action.value = 'deactivate_membership');
        const extra = document.createElement('input');
        extra.name = 'extra';
        extra.type = 'hidden';
        stale('added', () => f.append(extra), () => extra.remove());
        f.append(extra);
        stale('order', () => f.prepend(extra), () => extra.remove());
        if (profile) {
            stale('clinic', () => f.elements.clinic_id.value = '72', () => f.elements.clinic_id.value = '73');
            stale('reason', () => f.elements.reason.value += '!', () => f.elements.reason.value = 'سبب <reason>');
        } else {
            const select = f.elements.user_id;
            stale('candidate', () => select.value = '43', () => select.value = '41');
            const option = select.selectedOptions[0];
            stale('option identity', () => option.value = '43', () => option.value = '41');
            stale('required', () => select.value = '', () => select.value = '41');
        }
        expected.value = '77';
        f.requestSubmit(button);
        check(!dialog.open && events.at(-1).blocked, 'mismatched initial identity');
        expected.value = '42';
        stale('native validity', () => button.setCustomValidity('invalid'), () => button.setCustomValidity(''));
        open();
        window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}));
        proceed.click();
        check(!dialog.open && accepted() === start, 'pageshow');
        open();
        source.close();
        await pause();
        check(!dialog.open && accepted() === start, 'source dismissed');
        check(document.activeElement.dataset.dialog === source.id, 'focus returned outside closed dialogs');
        source.showModal();
        open();
        dialog.close();
        f.requestSubmit();
        await pause();
        check(dialog.open && events.at(-1).blocked && accepted() === start, 'rapid reopen');
        proceed.click();
        check(accepted() === start+1 && events.at(-1).button === null &&
            !events.at(-1).data.some(([key]) => key === 'intent'), 'submitterless');
        open();
        dialog.close();
        await pause();
    }, profile);
}


(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM});
    let pid;
    try {
        const session = await browser.newBrowserCDPSession();
        const {processInfo} = await session.send('SystemInfo.getProcessInfo');
        pid = processInfo.find(process => process.type === 'browser').id;
        for (const locale of ['en','ar']) for (const state of ['profile','replace','assign','restore']) {
            console.log(locale,'missing script',state);
            await exercise(browser,locale,state,390,true);
        }
        for (const locale of ['en','ar']) for (const width of [390,820,1366]) {
            for (const state of ['profile','replace','fallback','assign','restore']) {
                console.log(locale,width,state);
                await exercise(browser,locale,state,width);
            }
        }
    } finally {
        await browser.close();
        if (pid) assert.throws(() => process.kill(pid, 0), {code:'ESRCH'});
    }
})();
