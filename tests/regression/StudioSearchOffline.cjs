const {statSync} = require('node:fs');
const launchOfflineBrowser = require('./StudioOfflineBrowser.cjs');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const patients = JSON.parse(execFileSync('php',['tests/_support/fixtures/PatientSearchResults.php']));

(async () => {
    const browser = await launchOfflineBrowser();
    try {
        // Intake can be permitted independently of directory access. A first
        // picker denial must leave this tab and the adjacent booking usable.
        for (const reason of ['forbidden', 'tenant_context_changed']) {
            const context = await browser.newContext({offline:true,serviceWorkers:'block'});
            const html = execFileSync('php',['tests/_support/fixtures/StudioSearchShell.php','ar','studio','intake-only'],{encoding:'utf8'});
            let allowed = false;
            await context.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== 'http://127.0.0.1:57526') return route.abort();
                if (url.pathname === '/') return route.fulfill({body:html,contentType:'text/html'});
                if (/^\/assets\/(css|js|fonts\/studio)\/[\w-]+\.(css|js|woff2|ttf)$/.test(url.pathname)) {
                    return route.fulfill({path:'public'+url.pathname});
                }
                if (url.pathname === '/api/search/patients') return route.fulfill(allowed
                    ? {json:{results:[{id:1, text:'Example'}]}}
                    : {status:403, json:{error:{code:reason}}});
                return route.abort();
            });
            const pages = [await context.newPage(), await context.newPage()];
            for (const p of pages) {
                await p.goto('http://127.0.0.1:57526/');
                assert.equal(await p.locator('#patient-search').count(), 0);
            }
            const lookup = () => pages[1].evaluate(async () => {
                try { return (await window.StudioPatients.find('/api/search/patients','example')).rows.length; }
                catch (error) { return error.message; }
            });
            assert.equal(await lookup(),'denied');
            if (reason === 'forbidden') {
                for (const p of pages) assert.ok(await p.locator('#visit-changed').isHidden());
                allowed = true;
                assert.equal(await lookup(),1);
                allowed = false;
                assert.equal(await lookup(),'denied');
            }
            for (const p of pages) await p.locator('#visit-changed:modal').waitFor({timeout:4000});
            await context.close();
        }
        for (const locale of ['ar','en']) for (const width of [360,768,1366])
        for (const shell of ['login','studio']) {
            const html = execFileSync('php',['tests/_support/fixtures/StudioSearchShell.php',locale,shell],{encoding:'utf8'});
            const page = await browser.newPage({offline:true,serviceWorkers:'block',viewport:{width,height:850}});
            const errors = [], blocked = [];
            let bytes = 0;
            const notifications = [];
            let denyVerification = false;
            const delayed = width === 360;
            let release;
            let holdSearch;
            const heldResponse = new Promise(resolve => { release = resolve; });
            page.on('pageerror', error => errors.push(error.message));
            page.setDefaultTimeout(4000);
            const origin = 'http://127.0.0.1:57526';
            await page.route('**/*', async route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) {
                    blocked.push(url.href);
                    return route.abort();
                }
                if (/^\/assets\/fonts\/studio\/[\w-]+\.(woff2|ttf)$/.test(url.pathname)) {
                    return route.fulfill({path:'public'+url.pathname});
                }
                if (url.pathname === '/assets/css/studio-fonts.css' && delayed) {
                    bytes += statSync('public'+url.pathname).size;
                    return heldResponse.then(() => route.fulfill({path:'public'+url.pathname}));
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
                if (url.pathname === '/api/notifications') {
                    notifications.push(route.request().headers()['x-studio-context']);
                    if (notifications.length === 2) return route.fulfill({status:403, json:{success:false}});
                    return route.fulfill({json:{success:true, notifications:[{title:'Fixture', message:'Clinic A', entity_url:notifications.length === 1 ? url.origin+'/patient/75' : 'https://unrelated.invalid/', created_at:'2026-12-01 08:00:00'}]}});
                }
                if (url.pathname !== '/api/search/patients') {
                    errors.push(url.pathname);
                    return route.abort();
                }
                if (url.searchParams.get('studio') === 'verify') {
                    return route.fulfill(denyVerification
                        ? {status:403, json:{error:{code:'tenant_context_changed'}}}
                        : {json:{current:true}});
                }
                if (url.searchParams.get('q') === 'empty') return route.fulfill({json:{results:[]}});
                if (url.searchParams.get('q') === 'fail') return route.fulfill({status:503});
                if (url.searchParams.get('q') === 'more') {
                    const next = url.searchParams.get('page') === '2';
                    if (holdSearch) await holdSearch;
                    return route.fulfill({json:{results:[{id:next?44:33, text:next?'Demo Two':'Demo One'}], pagination:{more:!next}}});
                }
                return route.fulfill({json:patients,headers:{'X-Studio-Search':'current'}});
            });
            await page.goto(origin, {waitUntil:'commit'});
            if (delayed) {
                // Keep the local font stylesheet pending through the first genuine keyboard interaction.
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
                    if (await page.evaluate(() => PerformanceObserver.supportedEntryTypes.includes('paint'))) {
                await page.waitForFunction(() => performance.getEntriesByName('first-contentful-paint').length > 0);
            } else {
                await page.locator(shell === 'login' ? '#login-title' : '.brand svg').waitFor();
            }
                } finally { release(); }
                await page.waitForFunction(() => document.getElementById('studio-fonts').media === 'all');
            }
            await page.waitForLoadState('load');
            const ar = locale === 'ar';
            assert.equal(await page.locator('html').getAttribute('dir'),ar?'rtl':'ltr');
            if (await page.evaluate(() => PerformanceObserver.supportedEntryTypes.includes('paint'))) {
                await page.waitForFunction(() => performance.getEntriesByName('first-contentful-paint').length > 0);
            } else {
                await page.locator(shell === 'login' ? '#login-title' : '.brand svg').waitFor();
            }
            assert.deepEqual(blocked, []);
            await page.evaluate(() => document.fonts.ready);
            assert(await page.locator('svg:visible').count());
            assert.deepEqual(errors,[]);
            const returnFocus = width >= 1280 ? '[data-sidebar-toggle]' : '[data-nav-open]';
            if (shell === 'studio') {
                const more = page.locator('[data-nav-open]');
                if (width >= 1280) {
                    assert.equal(await more.isVisible(), false);
                    assert.equal(await page.locator('#studio-nav a.nav-link:visible').count(), 14);
                    await page.locator(returnFocus).focus();
                } else {
                    await more.press('Enter');
                    await page.locator('#more-clinic-links:popover-open').waitFor();
                }
                assert.equal(await page.locator('#studio-nav [aria-current=page]').count(), 1);
                assert.equal(await page.locator('#studio-nav a.nav-link').count(), 14);
            }
            const selector = shell === 'login' ? '#login-title' : '.nav-link[href$="/reports"] span';
            // A newly opened popover can request a face absent from the initial viewport.
            await page.locator(selector).waitFor({state:'visible'});
            await page.evaluate(async () => {
                await new Promise(resolve => requestAnimationFrame(resolve));
                await document.fonts.ready;
            });
            if (!process.env.DENTA_TEST_ENGINE || process.env.DENTA_TEST_ENGINE === 'chromium') {
                const session = await page.context().newCDPSession(page);
                await session.send('DOM.enable');
                await session.send('CSS.enable');
                const {root} = await session.send('DOM.getDocument');
                const {nodeId} = await session.send('DOM.querySelector',{nodeId:root.nodeId,selector});
                const {fonts} = await session.send('CSS.getPlatformFontsForNode',{nodeId});
                assert(fonts.some(font => font.glyphCount > 0 && font.isCustomFont));
                console.log(shell,locale,width,bytes,'local CSS/JS bytes',fonts.map(f => f.familyName));
                await session.detach();
            } else {
                // Firefox and WebKit have no CDP. Check the loaded web face against
                // the rendered label and compare its measured text with fallback.
                const custom = await page.locator(selector).evaluate(node => {
                    const style = getComputedStyle(node);
                    const sample = node.textContent.trim();
                    const context = document.createElement('canvas').getContext('2d');
                    const measure = family => {
                        context.font = style.fontWeight + ' 32px ' + family;
                        return context.measureText(sample).width;
                    };
                    const name = document.documentElement.lang === 'ar' ? 'IBM Plex Sans Arabic' : 'Manrope';
                    return style.fontFamily.includes(name) && [...document.fonts].some(
                        font => font.family.includes(name) && font.status === 'loaded')
                        && measure(style.fontFamily) !== measure('monospace');
                });
                assert(custom, 'Expected a local Studio face on ' + selector);
            }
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
            assert.equal(await page.evaluate(() => !!window.StudioGrid), false, 'No table, no grid script');
            await page.evaluate(() => {
                const table = document.createElement('table');
                table.className = 'studio-grid';
                table.insertRow().insertCell().textContent = 'Sample';
                document.querySelector('#main').append(table);
            });
            await page.locator('.grid-scroll table.studio-grid').waitFor();
            assert.equal(await page.locator('script[src*="/studio-grid.js"]').count(),1);
            assert(bytes <= 136000 + statSync('public/assets/js/studio-grid.js').size);
            const reports = page.locator('.nav-link[href$="/reports"]');
            assert.equal((await reports.textContent()).trim(),ar?'التقارير':'Reports');
            assert(await page.locator('.nav-link span').evaluateAll(nodes =>
                nodes.length && nodes.every(n => n.clientWidth && n.scrollWidth <= n.clientWidth + 1)));
            await page.keyboard.press('Escape');
            await page.locator(returnFocus + ':focus').waitFor();
            await page.keyboard.press('/');
            await page.locator('#patient-search:focus').waitFor();
            await page.keyboard.press('Escape');
            await page.locator(returnFocus + ':focus').waitFor();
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
            await page.locator('#patient-search').fill('more');
            await results.locator('a.command-result').filter({hasText:'Demo One'}).waitFor();
            let releasePage;
            holdSearch = new Promise(resolve => { releasePage=resolve; });
            await page.locator('#search-dialog [data-page-next]').click();
            await page.keyboard.press('Tab');
            releasePage();
            await results.locator('a.command-result').filter({hasText:'Demo Two'}).waitFor();
            if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
                path: process.env.DENTA_FOCUS_EVIDENCE + '/readonly-search-' + locale + '-' + width + '.png'
            });
            assert.equal(await page.locator('#patient-search:focus').count(),1,
                'replacing the focused search result must not drop focus or open a different patient');
            holdSearch = null;
            await page.locator('#patient-search').fill('empty');
            await page.locator('#search-results p').filter({hasText:ar?'لا توجد نتائج':'No matches'}).waitFor();
            assert.equal(await page.locator('.command-result').count(),0);
            await input.fill('fail');
            await page.locator('[data-search-status]').filter({hasText:ar?'تعذّر البحث. حاول مرة أخرى.':'Search failed. Try again.'}).waitFor();
            assert.equal(await results.locator('p').count(),0,'a failed search cannot claim there are no matches');
            const digits = page.waitForRequest(r => new URL(r.url()).searchParams.get('q') === '٠٥٩٩٠٠٧٠٢٠');
            await input.fill('٠٥٩٩٠٠٧٠٢٠');
            await digits;
            await results.locator('a.command-result').first().waitFor();
            await page.keyboard.press('Escape');
            await page.locator(returnFocus + ':focus').waitFor();
            await page.locator('.search-trigger').press('Enter');
            await input.waitFor();
            await page.keyboard.press('Escape');
            await page.locator('.search-trigger:focus').waitFor();
            // The same search opened by intake offers actions, not read-only links.
            // A denied or failed next query must invalidate the previous choice.
            await page.evaluate(() => {
                const intake = document.createElement('dialog');
                const form = document.createElement('form');
                form.setAttribute('data-select-for-booking', '');
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.dialog = 'search-dialog';
                button.dataset.phoneSearch = '';
                button.dataset.select = 'Choose';
                button.textContent = 'Choose';
                form.append(button);
                intake.append(form);
                document.body.append(intake);
                form.addEventListener('studio:existing-patient', () => { window.wrongPatient = true; });
                intake.showModal();
                button.click();
            });
            assert.equal(await page.locator('#search-dialog [data-directory-link]').isVisible(), false);
            await input.fill('more');
            await results.locator('button.command-result').filter({hasText:'Demo One'}).waitFor();
            await page.locator('#search-dialog [data-page-next]').click();
            await page.locator('button.command-result:focus').filter({hasText:'Demo Two'}).waitFor();
            await page.locator('#search-dialog [data-page-prev]').click();
            await page.locator('button.command-result:focus').filter({hasText:'Demo One'}).waitFor();
            let releaseSearch;
            holdSearch = new Promise(resolve => { releaseSearch = resolve; });
            await page.locator('#search-dialog [data-page-next]').click();
            const close = page.locator('#search-dialog button[data-close]').first();
            await close.focus();
            releaseSearch();
            await results.locator('button.command-result').filter({hasText:'Demo Two'}).waitFor();
            if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
                path: process.env.DENTA_FOCUS_EVIDENCE + '/paging-' + locale + '-' + width + '.png'
            });
            assert(await close.evaluate(el => el === document.activeElement), 'Paging must respect a new target');
            await page.locator('#patient-search').fill('Demo');
            const old = await results.locator('button.command-result').first().elementHandle();
            await input.fill('fail');
            await results.waitFor();
            await old.evaluate(button => button.click());
            assert.equal(await results.locator('button.command-result').count(),0);
            assert.equal(await page.evaluate(() => !!window.wrongPatient), false);
            await page.keyboard.press('Escape');
            await page.keyboard.press('Escape');
            const bell = page.locator('.notification-trigger');
            await bell.click();
            await page.locator('.notification-item').waitFor();
            assert.equal(new URL(await page.locator('.notification-item a').getAttribute('href')).pathname, '/patient/75');
            assert.equal(await page.locator('.notification-item small').textContent(), '2026-12-01 08:00:00');
            await page.keyboard.press('Escape');
            assert.equal(await page.locator('.notification-item').count(), 0);
            await bell.click();
            await page.locator('.notification-retry').waitFor();
            assert.equal(await page.locator('.notification-item').count(), 0);
            await page.locator('.notification-retry').click();
            await page.locator('.notification-item').waitFor();
            const marker = await page.locator('meta[name=studio-context]').getAttribute('content');
            assert.match(marker, /^[0-9a-f]{64}$/);
            assert.equal(await page.locator('.notification-item a').count(), 0);
            assert.deepEqual(notifications,[marker,marker,marker]);
            await page.evaluate(() => dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true})));
            assert.equal(await page.locator('.notification-item').count(), 0);
            // The permission check fails after the first successful result response.
            denyVerification = true;
            await page.keyboard.press('Control+k');
            await input.fill('Demo');
            await page.locator('#visit-changed:modal a:focus').waitFor();
            assert.equal(await results.locator('.command-result').count(),0);
            assert.equal(await page.locator('[data-directory-link]').isVisible(),false);
            await page.keyboard.press('Escape');
            assert(await page.locator('#visit-changed:modal').isVisible());
            assert.deepEqual(errors,[]);
            await page.close();
            console.log('PASS',locale,width);
        }
        // Browser-native menus are also the fallback for a failed script load.
        for (const locale of ['ar','en']) for (const shell of ['platform','secondary']) {
            const html = execFileSync('php',['tests/_support/fixtures/StudioSearchShell.php',locale,shell],{encoding:'utf8'});
            const page = await browser.newPage({offline:true,serviceWorkers:'block',javaScriptEnabled:false});
            page.setDefaultTimeout(4000);
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== 'http://127.0.0.1:57526') return route.abort();
                if (url.pathname === '/') return route.fulfill({
                    body:html.replace('</head>', '<style>html { font-size:200%!important }</style></head>'), contentType:'text/html'
                });
                if (/^\/assets\/css\/[\w-]+\.css$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
                return route.abort();
            });
            await page.goto('http://127.0.0.1:57526');
            const more = page.locator('[data-nav-open]');
            for (const width of [320,800,801,1151]) {
                await page.setViewportSize({width,height:720});
                const current = page.locator('#more-clinic-links [aria-current=page]');
                const label = locale === 'ar' ? 'المزيد' : 'More';
                assert.equal((await more.textContent()).trim(), label);
                assert.equal(await more.getAttribute('aria-label'), label + ' · ' + (await current.textContent()).trim());
                assert(await more.evaluate(button => button.classList.contains('section-active')));
                assert(await more.isVisible());
                assert.equal(await more.getAttribute('aria-expanded'), null);
                await more.press('Enter');
                await current.waitFor();
                await page.keyboard.press('Tab');
                await page.locator('#more-clinic-links button:focus').waitFor();
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1 &&
                    [...document.querySelectorAll('.nav-link')].every(n => n.scrollWidth <= n.clientWidth + 1)));
                await page.keyboard.press('Escape');
                await page.locator('[data-nav-open]:focus').waitFor();
                if (shell === 'platform') assert(await page.locator('.platform-exit button').isVisible());
            }
            await page.close();
            console.log('PASS native menus at 200%',locale,shell);
        }
    } finally { await browser.close(); }
})();
