// Render both native views in an isolated browser. No authentication, database or network.
const launchOfflineBrowser = require('./StudioOfflineBrowser.cjs');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const negative = require('./StudioSubscriptionNegative.cjs');
const origin = 'http://127.0.0.1:57526';
const path = '/controlplane/clinics/23';
const fixture = {stored_status:'active', subscription_state:'active', bounded:false,
    renew_today:false, start_at:'2026-10-25 01:30:17', end_at:null};
const audit = readFileSync('tests/regression/StudioWorkflowBrowser.js','utf8').trim().slice(0,-2)
    + '(location.pathname,'+JSON.stringify(fixture)+')';
const render = (...args) => execFileSync('php', args, {encoding:'utf8'});

(async () => {
    const browser = await launchOfflineBrowser();
    try {
        for (const locale of ['en', 'ar']) {
            const content = render('tests/regression/ControlPlaneClinicDetailStandalone.php','--screen',locale);
            const shell = render('tests/_support/fixtures/StudioSearchShell.php',locale,'clinic');
            let html = shell.replace('</main>', () => content + '</main>');
            const page = await browser.newPage({offline:true, hasTouch:true, serviceWorkers:'block'});
            const issues = [];
            page.on('pageerror', err => issues.push(err.message));
            page.setDefaultTimeout(4000);
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (route.request().method() !== 'GET') issues.push('Unexpected write');
                if (url.origin !== origin) return route.abort();
                if (url.pathname === path) return route.fulfill({contentType:'text/html;charset=utf-8',body:html});
                if (/^\/assets\/(css|js|fonts\/studio)\/[\w-]+\.(css|js|woff2|ttf)$/.test(url.pathname)) {
                    return route.fulfill({path:'public'+url.pathname});
                }
                return route.abort();
            });
            await page.goto(origin + path);
            await page.evaluate(() => document.fonts.ready);
            const links = page.locator('.clinic-sections a');
            assert.equal(await links.count(),6);
            const shown = page.locator('.clinic-main>section:visible');
            assert.equal(await shown.getAttribute('id'),'clinic-overview');
            for (const width of [1528,1440,1366,1100,768,390,320]) {
                await page.setViewportSize({width,height:732});
                for (const i of [1,2,3,4,5,0]) {
                    const link = links.nth(i);
                    if (width < 768) await link.tap();
                    else await link.press('Enter');
                    assert.equal('#' + await shown.getAttribute('id'),await link.getAttribute('href'));
                    assert.equal(await link.getAttribute('aria-current'),'location');
                    const buttons = shown.locator('.clinic-tasks button');
                    if (i === 2 || i === 4) {
                        assert((await buttons.count()) >= 2);
                        for (const button of [...await buttons.all(),buttons.first()]) {
                            if (width < 768) await button.tap();
                            else await button.press('Enter');
                            assert.equal(await button.getAttribute('aria-pressed'),'true');
                            const active = shown.locator('[data-clinic-task]:visible');
                            assert.equal(await active.count(), 1);
                            assert.equal(await active.getAttribute('id'), await button.getAttribute('aria-controls'));
                            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
                        }
                    }
                    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
                }
                const result = await page.evaluate(audit);
                assert.deepEqual(result.failures,[],JSON.stringify(result));
            }
            await page.setViewportSize({width:1366,height:900});
            await negative(page,fixture);
            await links.nth(2).click();
            const picker = await page.locator('#clinic-duration').evaluate(el => {
                const style = getComputedStyle(el);
                return [style.appearance, style.backgroundImage, style.borderInlineStartWidth];
            });
            assert.deepEqual(picker, ['none','none','3px'], 'native choices use a leading edge without a disclosure or menu glyph');
            await page.locator('#clinic-duration').selectOption('yearly');
            await links.nth(4).click();
            await page.goBack();
            await page.locator('#clinic-subscription').waitFor();
            assert.equal(await page.locator('#clinic-duration').inputValue(),'yearly');
            await page.goto(origin + path + '#clinic-duration');
            await page.reload();
            assert.equal(await shown.getAttribute('id'),'clinic-subscription');
            await page.emulateMedia({media:'print'});
            assert.equal(await shown.count(),6);
            assert.equal(await page.locator('.clinic-sections:visible').count(),0);
            for (const panel of await shown.all()) {
                const heading = panel.locator('h2').first();
                assert(await heading.isVisible() && (await heading.innerText()).trim());
            }
            const printText = await page.locator('main').innerText();
            for (const value of ['Clinic <A>', 'Original <B>', 'ILS 125.00', '2026-10-25 01:30:17 UTC']) {
                assert(printText.includes(value), locale + ' print missing ' + value);
            }
            await page.emulateMedia({media:'screen'});
            assert.equal(await shown.count(),1);
            await page.goto(origin + path + '#clinic-lifecycle');
            await page.reload();
            assert.equal(await shown.getAttribute('id'),'clinic-lifecycle');
            const support = render('tests/regression/ControlPlaneClinicDetailStandalone.php','--screen',locale,'support');
            html = shell.replace('</main>', () => support + '</main>');
            await page.reload();
            await page.evaluate(() => document.fonts.ready);
            await links.first().click();
            const entry = page.locator('#clinic-support [action$="/impersonate"] button[type=submit]');
            const review = page.locator('#clinic-support [action$="/support"] [value=start]');
            assert.equal(await review.getAttribute('aria-describedby'),'clinic-review-scope');
            assert(await page.locator('#clinic-review-scope').isVisible());
            assert.equal(await page.locator('.clinic-heading details, #clinic-support details').count(),0);
            for (const width of [320,390,768,1100,1528]) {
                await page.setViewportSize({width,height:732});
                await page.waitForFunction(w => innerWidth === w, width);
                await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => resolve())));
                const [a,b] = await Promise.all([entry.boundingBox(),review.boundingBox()]);
                assert(a && b && a.height >= 44 && b.height >= 44, JSON.stringify({locale,width,a,b}));
                assert(a.x + a.width <= b.x || b.x + b.width <= a.x || a.y + a.height <= b.y || b.y + b.height <= a.y);
                const term = await page.locator('.clinic-plan').boundingBox();
                const admin = await page.locator('.clinic-summary').boundingBox();
                assert(term.y < a.y && admin.y < a.y, 'show plan and administrator before support');
                if (width === 1528) assert(term.y + term.height <= 732, 'term action is in the first screen');
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
            }
            assert.deepEqual(issues,[]);
            await page.close();
            console.log('PASS',locale,'clinic sections, negative controls, Back, draft and deep link');
        }
    } finally { await browser.close(); }
})();
