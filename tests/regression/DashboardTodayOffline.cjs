// Synthetic presenter, local Studio assets and intercepted transition responses only.
const { chromium } = require('playwright-core');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');

async function check(browser, locale, width, scenario, role, status, supersede) {
    const fixture = execFileSync('php', ['tests/_support/fixtures/DashboardTodayTablePresenter.php',
        locale, 'allowed', scenario, role], {encoding:'utf8'});
    const dir = locale === 'ar' ? 'rtl' : 'ltr';
    const styles = ['studio','studio-theme','studio-workspace','studio-forms','studio-create-dialog',
        'studio-dashboard','studio-scale','studio-security','studio-controls'];
    const html = `<!doctype html><html lang="${locale}" dir="${dir}"><meta charset="utf-8">
        ${styles.map(name => `<link rel="stylesheet" href="/assets/css/${name}.css">`).join('')}
        <script defer src="/assets/js/studio.js"></script>
        <body id="application"><nav id="studio-nav"></nav><main id="studio-workspace">${fixture}</main></body></html>`;
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:850}});
    page.setDefaultTimeout(3500);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    let posts = 0, release, started;
    const pending = new Promise(resolve => { release = resolve; });
    const submitted = new Promise(resolve => { started = resolve; });
    const origin = 'http://127.0.0.1:57526';
    await page.route('**/*', async route => {
        const req = route.request(), url = new URL(req.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/') return route.fulfill({contentType:'text/html',body:html});
        if (/^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname))
            return route.fulfill({path:'public' + url.pathname});
        if (req.method() === 'POST' && url.pathname === '/appointment/105/transition' && supersede === 'patient') {
            posts++;
            return route.fulfill({json:{success:true,status:posts === 2 ? 'ready' : 'in_chair'}});
        }
        if (req.method() === 'POST' && url.pathname === '/appointment/104/transition') {
            posts++;
            started();
            if (supersede) await pending;
            return route.fulfill({status, json:{success:status === 200,status:'in_chair',current_status:'in_chair'}});
        }
        errors.push(url.pathname);
        return route.abort();
    });
    await page.goto(origin);
    assert.deepEqual(errors, []);
    assert.equal(await page.evaluate(() => getComputedStyle(document.body).direction), dir);
    assert.equal(await page.locator('#tab-today').getAttribute('aria-selected'), 'true');
    if (scenario === 'completed_only') {
        const bar = page.locator('.visit-filters-bar');
        assert(await bar.isHidden());
        await page.locator('#tab-today').press('End');
        assert(await page.locator('#tab-upcoming:focus').count());
        assert(await bar.isVisible());
        assert.equal(await bar.locator('[data-filter=all] .filter-count').innerText(), '(1)');
        await page.keyboard.press('Home');
        assert(await page.locator('#tab-today:focus').count());
        assert(await bar.isHidden());
        assert.equal(await page.locator('#count-tab-today').innerText(), '3');
        assert.match(await page.locator('#panel-today').innerText(), /Completed visits today: 3|الزيارات المكتملة اليوم: 3/);
        assert.equal(await page.locator('[href*="appointment/create"]').count(), 0);
    } else {
        const waiting = page.locator('[data-filter=waiting]');
        await waiting.press('Enter');
        const row = page.locator('[data-visit-id="104"]');
        const restricted = role === 'appointments_only';
        assert.equal(await row.locator('.visit-person').getAttribute('href'),
            origin + (restricted ? '/appointment/104' : '/patient/504') + '?return_to=dashboard');
        await row.locator('.transition-btn').press('Enter');
        if (supersede) {
            await Promise.race([submitted, page.waitForTimeout(3000).then(() => assert.fail('No submission'))]);
            if (supersede === 'patient') {
                await page.locator('[data-visit-id="105"] .transition-btn').press('Enter');
                await page.locator('[data-visit-id="105"][data-stage=ready] .transition-btn').press('Enter');
                await page.locator('#visit-handoff a:focus').waitFor();
            } else {
                await page.locator(supersede).press('Enter');
            }
            release();
            await page.locator('.visit-stale-notice').waitFor({state:'attached'});
            assert.equal(await row.getAttribute('data-stage'), 'in_chair');
            if (supersede === 'patient') {
                assert.equal(await page.locator('#visit-handoff a:focus').getAttribute('href'),
                    origin + '/appointment/105?return_to=dashboard');
                assert.equal(await waiting.locator('.filter-count').innerText(), '(0)');
            } else {
                assert(await page.locator(supersede + ':focus').count());
            }
            assert.equal(posts, supersede === 'patient' ? 3 : 1);
            assert.deepEqual(errors, []);
            await page.close();
            return;
        }
        await page.waitForSelector('[data-visit-id="104"][data-stage=in_chair]', {state:'attached'});
        assert.equal(await waiting.getAttribute('aria-checked'), 'true');
        assert(await row.isHidden());
        assert(await page.locator('[data-visit-id="105"]').isVisible());
        const notice = page.locator('#visit-handoff');
        if (status === 200) {
            const link = notice.locator('a:focus');
            assert.equal(await link.getAttribute('aria-describedby'), 'visit-handoff-message');
            assert.equal(await link.getAttribute('href'),
                origin + (restricted ? '/appointment/104' : '/examination/801') + '?return_to=dashboard');
            assert.equal(await notice.locator('p').innerText(),
                (locale === 'ar' ? 'بدأت الزيارة' : 'Visit started') + ' - <Test> Patient');
            assert(await link.evaluate(el => el.getBoundingClientRect().left >= 0 && el.getBoundingClientRect().right <= innerWidth));
            await page.locator('#tab-upcoming').press('Enter');
            assert(await page.locator('#panel-upcoming').isVisible());
        } else {
            assert(await page.locator('.visit-stale-notice').isVisible());
        }
        assert.equal(await notice.locator('a').count(), 0);
        assert(await notice.isHidden());
    }
    assert.equal(posts, scenario === 'handoff' ? 1 : 0);
    assert.deepEqual(errors, []);
    await page.close();
}

(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) for (const width of [390,768,1366]) {
            await check(browser, locale, width, 'handoff', 'full_exam', 200);
            await check(browser, locale, width, 'handoff', 'appointments_only', 200);
            await check(browser, locale, width, 'handoff', 'appointments_only', 409);
            await check(browser, locale, width, 'completed_only', 'appointments_only');
            if (width === 390) for (const next of ['patient', '[data-filter=all]', '#tab-upcoming']) {
                await check(browser, locale, width, 'handoff', 'appointments_only', 409, next);
            }
            console.log('PASS', locale, width);
        }
    } finally { await browser.close(); }
})();
