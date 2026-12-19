const {statSync} = require('node:fs');
const {chromium} = require('playwright-core');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const patients = JSON.parse(execFileSync('php',['tests/_support/fixtures/PatientSearchResults.php']));

(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM, chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['ar','en']) for (const width of [360,768,1366])
        for (const shell of ['login','studio']) {
            const html = execFileSync('php',['tests/_support/fixtures/StudioSearchShell.php',locale,shell],{encoding:'utf8'});
            const page = await browser.newPage({offline:true,serviceWorkers:'block',viewport:{width,height:850}});
            const errors = [], blocked = [];
            let bytes = 0;
            const delayed = width === 360;
            let release;
            const heldResponse = new Promise(resolve => { release = resolve; });
            page.on('pageerror', error => errors.push(error.message));
            page.setDefaultTimeout(4000);
            const origin = 'http://127.0.0.1:57526';
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) {
                    blocked.push(url.href);
                    if (delayed && url.hostname === 'fonts.googleapis.com') {
                        return heldResponse.then(() => route.fulfill({contentType:'text/css',body:':root{--delayed-sheet:applied}'}));
                    }
                    return route.abort();
                }
                if (url.pathname === '/') return route.fulfill({body:html,contentType:'text/html'});
                if (url.pathname === '/assets/images/favicon.png') {
                    assert(statSync('public'+url.pathname).size <= 17000);
                    return route.fulfill({path:'public'+url.pathname});
                }
                if (/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) {
                    bytes += statSync('public'+url.pathname).size;
                    return route.fulfill({path:'public'+url.pathname});
                }
                if (url.pathname !== '/api/search/patients') {
                    errors.push(url.pathname);
                    return route.abort();
                }
                if (url.searchParams.get('q') === 'empty') return route.fulfill({json:{results:[]}});
                if (url.searchParams.get('q') === 'fail') return route.fulfill({status:503});
                return route.fulfill({json:patients});
            });
            await page.goto(origin, {waitUntil:'commit'});
            if (delayed) {
                // Keep the external stylesheet pending through the first genuine keyboard interaction.
                try {
                    await page.waitForLoadState('domcontentloaded');
                    const action = page.locator(shell==='login'?'#identity':'[data-nav-open]');
                    await action.focus();
                    assert(await action.evaluate(el=>document.activeElement === el));
                    if (shell==='studio') {
                        await action.press('Enter');
                        await page.locator('[data-nav-open][aria-expanded=true]').waitFor({state:'attached'});
                        await page.keyboard.press('Escape');
                        await page.locator('[data-nav-open][aria-expanded=false]').waitFor({state:'attached'});
                    }
                    await page.waitForFunction(() => performance.getEntriesByName('first-contentful-paint').length > 0);
                } finally { release(); }
                await page.waitForFunction(() => getComputedStyle(document.documentElement).getPropertyValue('--delayed-sheet') === 'applied');
            }
            await page.waitForLoadState('load');
            const ar = locale === 'ar';
            assert.equal(await page.locator('html').getAttribute('dir'),ar?'rtl':'ltr');
            await page.waitForFunction(() => performance.getEntriesByName('first-contentful-paint').length > 0);
            assert.equal(blocked.length,1);
            assert.match(blocked[0], /^https:\/\/fonts\.googleapis\.com\/css2\?family=Manrope:.*Noto\+Sans\+Arabic/);
            assert(await page.locator('svg:visible').count());
            assert.deepEqual(errors,[]);
            if (shell === 'studio' && width < 801) await page.locator('[data-nav-open]').press('Enter');
            const session = await page.context().newCDPSession(page);
            await session.send('DOM.enable');
            await session.send('CSS.enable');
            const {root} = await session.send('DOM.getDocument');
            const selector = shell === 'login' ? '#login-title' : '.nav-link[href$="/reports"] span';
            const {nodeId} = await session.send('DOM.querySelector',{nodeId:root.nodeId,selector});
            const {fonts} = await session.send('CSS.getPlatformFontsForNode',{nodeId});
            assert(fonts.some(font => font.glyphCount > 0 && !font.isCustomFont));
            console.log(shell,locale,width,bytes,'local CSS/JS bytes',fonts.map(f => f.familyName));
            await session.detach();
            if (shell === 'login') {
                assert(bytes > 0 && bytes <= 23000);
                assert(await page.locator('#login-title').isVisible());
                const ratios = await page.evaluate(() => {
                    function luminance(rgb) {
                        const channels = rgb.match(/\d+/g).map(n => n / 255)
                            .map(c => c <= .04045 ? c / 12.92 : ((c + .055) / 1.055) ** 2.4);
                        return .2126 * channels[0] + .7152 * channels[1] + .0722 * channels[2];
                    }
                    return ['#login-title','.access-button'].map(sel => {
                        const el = document.querySelector(sel);
                        const fg = luminance(getComputedStyle(el).color);
                        const bg = luminance(getComputedStyle(sel === '#login-title' ? el.closest('.access-workspace') : el).backgroundColor);
                        return (Math.max(fg,bg) + .05) / (Math.min(fg,bg) + .05);
                    });
                });
                console.log('heading and submit contrast',ratios);
                assert(ratios.every(ratio => ratio >= 4.5));
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),true);
                await page.locator('#identity').focus();
                await page.keyboard.press('Tab');
                assert(await page.locator('#password:focus').count());
                await page.close();
                continue;
            }
            assert(bytes > 0 && bytes <= 136000);
            const reports = page.locator('.nav-link[href$="/reports"]');
            assert.equal((await reports.textContent()).trim(),ar?'التقارير':'Reports');
            assert(await page.locator('.nav-link span').evaluateAll(nodes =>
                nodes.length && nodes.every(n => n.clientWidth && n.scrollWidth <= n.clientWidth + 1)));
            if (width < 801) await page.keyboard.press('Escape');
            await page.keyboard.press('Control+k');
            const input = page.locator('#patient-search:focus');
            const results = page.locator('#search-results[aria-busy="false"]');
            async function assertPatients() {
                await results.waitFor();
                const links = results.locator('a.command-result');
                assert.equal(await links.count(),3);
                for (const [index,name,phone,dir] of [
                    [0,'اختبار Test','+970 000-0123','ltr'],
                    [1,'اختبار Test','+970 000-0123','ltr'],
                    [2,'Test اختبار',ar?'لا يوجد هاتف':'No phone','auto'],
                ]) {
                    const link = links.nth(index);
                    assert(await link.isVisible());
                    assert.equal(await link.getAttribute('href'),origin+'/patient/'+(101+index));
                    const label = link.locator('span[dir="auto"]');
                    assert.equal(await label.innerText(),name+' ('+phone+')'+([' · PAT9002',' · PAT9001',''][index]));
                    assert.equal(await label.locator('bdi').first().innerText(),phone);
                    assert.equal(await label.locator('bdi').first().getAttribute('dir'),dir);
                }
            }
            await assertPatients();
            const failure = page.waitForResponse(response => {
                const url = new URL(response.url());
                return url.origin === origin && url.pathname === '/api/search/patients'
                    && url.searchParams.get('q') === 'fail';
            });
            await input.fill('fail');
            assert.equal((await failure).status(),503);
            await results.waitFor();
            assert.equal(await page.locator('[data-search-status]').textContent(),ar
                ? 'تعذّر البحث. حاول مرة أخرى. ما زالت النتائج السابقة ظاهرة.'
                : 'Search failed. Try again. Previous results are still shown.');
            await assertPatients();
            assert(await page.locator('#search-dialog').evaluate(d => d.scrollWidth <= d.clientWidth && d.offsetWidth <= innerWidth));
            await page.keyboard.press('Tab');
            assert(await page.locator('.command-result:focus').count());
            await page.locator('#patient-search').fill('empty');
            await page.locator('#search-results p').filter({hasText:ar?'لا توجد نتائج':'No matches'}).waitFor();
            assert.equal(await page.locator('.command-result').count(),0);
            await page.keyboard.press('Escape');
            await page.locator('.search-trigger:focus').waitFor();
            assert.deepEqual(errors,[]);
            await page.close();
            console.log('PASS',locale,width);
        }
    } finally { await browser.close(); }
})();
