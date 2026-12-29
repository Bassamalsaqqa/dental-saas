// From the repository root with playwright-core installed and CHROMIUM set. No server or sign-in.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const launchOfflineBrowser = require('./StudioOfflineBrowser.cjs');

const origin = 'https://desk.invalid';
const assets = new Map(['css/studio-fonts.css', 'css/studio-theme.css', 'css/studio-access.css', 'css/studio-scale.css', 'js/studio-access.js']
    .map(path => [origin + '/assets/' + path + '?v=test', 'public/assets/' + path]));

async function checkLayout(page, label) {
    for (const width of [320, 390, 1366]) {
        await page.setViewportSize({width, height:844});
        for (const size of ['100%', '200%']) {
            const overflow = await page.evaluate(async size => {
                const root = document.documentElement;
                root.style.fontSize = size;
                await document.fonts.ready;
                await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                return root.scrollWidth - root.clientWidth;
            }, size);
            assert(overflow <= 1, `${label} ${width}px ${size} overflows by ${overflow}px`);
        }
    }
}

async function checkReset(page, ar, error) {
    const form = page.getByRole('form', {name:ar ? 'تغيير كلمة المرور' : 'Change Password', exact:true});
    assert(await form.getByRole('button', {name:ar ? 'تغيير' : 'Change', exact:true}).isVisible());
    if (error) {
        await page.getByRole('alert').getByRole('link', {name:/\S/}).press('Enter');
        await form.locator('#new_confirm[aria-invalid="true"]:focus').waitFor();
    }
    for (const id of ['new', 'new_confirm']) {
        const label = await form.locator(`label[for="${id}"]`).innerText();
        assert.match(label, ar ? /كلمة المرور/ : /Password/);
        const field = form.getByLabel(label, {exact:true});
        assert.equal(await field.getAttribute('id'), id);
        const toggle = action => form.getByRole('button', {name:action + ' — ' + label, exact:true});
        const show = toggle(ar ? 'إظهار كلمة المرور' : 'Show password');
        const hide = toggle(ar ? 'إخفاء كلمة المرور' : 'Hide password');
        assert(await show.evaluate((el, id) => el.matches('button[type="button"]:not([aria-pressed])')
            && el.getAttribute('aria-controls') === id, id));
        assert.equal(await field.inputValue(), '');
        assert.equal(await field.getAttribute('type'), 'password');
        await show.press('Space');
        assert.equal(await field.getAttribute('type'), 'text');
        await hide.press('Enter');
        assert(await show.isVisible());
        assert.equal(await field.getAttribute('type'), 'password');
        assert.equal(await field.inputValue(), '');
    }
}

async function checkScreen(browser, locale, view, error) {
    const label = [locale, view, error ? 'error' : 'normal'].join(' ');
    const args = ['tests/standalone/AccountAccess.php', '--render', locale, view];
    if (error) args.push('error');
    // Remove preconnects and remote font sheets before parsing, including the noscript fallback.
    const html = execFileSync('php', args, {encoding:'utf8', env:{}})
        .replace(/<link\b[^>]*href="https:\/\/fonts\.(?:googleapis|gstatic)\.com[^"]*"[^>]*>/g, '')
        .replace('<link rel="icon" href="https://desk.invalid/assets/images/favicon.png">', '<link rel="icon" href="data:,">');
    const context = await browser.newContext({offline:true, serviceWorkers:'block'});
    context.setDefaultTimeout(4000);
    const issues = [], missing = new Set(assets.keys()), submissions = [];
    await context.route('**/*', route => {
        const request = route.request(), url = request.url();
        if (url === origin + '/test/repeat' && request.method() === 'POST' && request.isNavigationRequest()) {
            submissions.push(request.postData());
            return route.fulfill({status:204});
        }
        if (request.method() === 'GET') {
            if (url === origin + '/' && request.isNavigationRequest()) {
                return route.fulfill({contentType:'text/html; charset=utf-8', body:html});
            }
            const asset = new URL(url);
            if (asset.origin === origin && /^\/assets\/fonts\/studio\/[\w-]+\.(woff2|ttf)$/.test(asset.pathname)) {
                return route.fulfill({path:'public'+asset.pathname});
            }
            if (assets.has(url)) {
                missing.delete(url);
                return route.fulfill({path:assets.get(url)});
            }
        }
        issues.push('Blocked ' + request.method() + ' ' + request.resourceType());
        return route.abort();
    });
    try {
        const page = await context.newPage();
        page.on('pageerror', err => issues.push(err.message));
        await page.goto(origin + '/');
        assert.deepEqual([...missing], []);
        const ar = locale === 'ar';
        assert.deepEqual(await page.evaluate(() => [document.documentElement.lang, document.dir]), [locale, ar ? 'rtl' : 'ltr']);
        const main = page.getByRole('main');
        assert.equal(await main.getByRole('alert').count(), Number(error));
        if (error) await main.locator('[role="alert"]:focus').waitFor();
        if (view === 'reset_password') {
            await checkReset(page, ar, error);
        } else if (view === 'account_result') {
            assert(await main.getByRole('heading', {name:ar ? 'تحديث الحساب' : 'Account update'}).isVisible());
            assert(await main.getByRole('link', {name:ar ? 'فتح مساحة العمل' : 'Open workspace'}).isVisible());
            assert(await main.getByRole('button', {name:ar ? 'تسجيل الخروج' : 'Sign out'}).isVisible());
            if (!error) assert(await main.getByRole('status').isVisible());
        } else {
            const name = ar ? 'تفعيل الحساب' : 'Activate account';
            assert(await main.getByRole('heading', {name}).isVisible());
            assert(await main.getByRole('link', {name:ar ? 'العودة إلى تسجيل الدخول' : 'Back to sign in'}).isVisible());
            if (error) assert.equal(await main.locator('form').count(), 0);
            else assert(await main.getByRole('form', {name}).getByRole('button', {name}).isVisible());
        }
        if (view === 'reset_password' && !error) {
            const result = await page.evaluate(async () => {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '/test/repeat';
                const field = document.createElement('select');
                field.name = 'method';
                field.append(new Option('Cash', 'cash'));
                const button = document.createElement('button');
                button.textContent = 'Continue';
                form.append(field, button);
                document.body.append(form);
                // Use the browser's submission algorithm. Synthetic submit events
                // alone can navigate Firefox but do not submit on other engines.
                const send = () => {
                    let submission;
                    window.addEventListener('submit', event => { submission = event; }, {capture:true, once:true});
                    form.requestSubmit(button);
                    return !submission.defaultPrevented;
                };
                form.addEventListener('submit', event => event.preventDefault(), {once:true});
                const sequence = [form.method === field, send(), send(), send()];
                await new Promise(resolve => setTimeout(resolve, 20));
                sequence.push(form.getAttribute('aria-busy'), send(), new FormData(form).get('method'));
                window.dispatchEvent(new Event('pageshow'));
                sequence.push(form.getAttribute('aria-busy'), button.textContent);
                form.remove();
                return sequence;
            });
            assert.deepEqual(result, [true, false, true, false, 'true', false, 'cash', null, 'Continue']);
        }
        await checkLayout(page, label);
        assert.deepEqual(submissions, view === 'reset_password' && !error ? ['method=cash'] : []);
        assert.deepEqual(issues, []);
    } catch (err) {
        throw new Error(label, {cause:err});
    } finally {
        await context.close();
    }
}

(async () => {
    assert(process.env.CHROMIUM, 'Set CHROMIUM to an installed Chromium executable');
    const browser = await launchOfflineBrowser();
    try {
        for (const locale of ['en', 'ar']) {
            for (const view of ['reset_password', 'account_result', 'activate']) {
                for (const error of [false, true]) await checkScreen(browser, locale, view, error);
            }
        }
        console.log('Account access passed (12 offline screens, 72 layout checks)');
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exitCode = 1; });
