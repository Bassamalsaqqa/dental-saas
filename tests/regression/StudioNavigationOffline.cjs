// Native shell fixtures and intercepted loopback requests only. No session or database.
const {chromium} = require('playwright-core');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const assert = require('node:assert/strict');
const origin = 'http://127.0.0.1:57526';
const workflow = readFileSync('tests/regression/StudioWorkflowBrowser.js', 'utf8');

(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM, chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['ar','en']) for (const shell of ['secondary','platform','studio']) {
            const html = execFileSync('php',['tests/_support/fixtures/StudioSearchShell.php',locale,shell,'changed'],{encoding:'utf8'});
            const page = await browser.newPage({offline:true,hasTouch:true,serviceWorkers:'block',viewport:{width:1536,height:740}});
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            page.setDefaultTimeout(3500);
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) return route.abort();
                if (route.request().isNavigationRequest()) return route.fulfill({contentType:'text/html',body:html});
                if (/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
                return route.abort();
            });
            const path = {secondary:'/settings',platform:'/controlplane/plan-requests',studio:'/patients'}[shell];
            await page.goto(origin + path + '?page=2');
            const nav = page.locator('#studio-nav');
            const toggle = page.locator('[data-sidebar-toggle]');
            const menu = page.locator('[data-nav-open]');
            const current = nav.locator('[aria-current=page]');
            const links = () => nav.locator('a').evaluateAll(nodes => nodes.map(a=>a.pathname).sort());
            const initial = await links();
            assert(initial.length > 4 && new Set(initial).size === initial.length);
            assert(initial.every(path=>path.startsWith('/controlplane/') === (shell === 'platform')));
            assert.equal(await current.count(),1);
            assert.equal(await nav.locator('a:visible').count(),initial.length);
            assert.equal(await toggle.getAttribute('aria-expanded'),'true');
            async function geometry() {
                await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
                if (await toggle.getAttribute('aria-expanded') === 'true' && await toggle.isVisible()) {
                    const cap = await page.locator('.brand').boundingBox(), rail = await nav.boundingBox();
                    assert.equal(cap.x,rail.x);
                    assert.equal(cap.width,rail.width);
                    assert.equal(cap.y + cap.height,rail.y);
                    assert(await page.locator('.brand').evaluate(el => el.scrollHeight <= el.clientHeight && !!el.querySelector('svg')));
                    const control = await toggle.boundingBox();
                    assert(control.width >= 44 && control.height >= 44 && (control.x >= rail.x + rail.width || control.x + control.width <= rail.x));
                }
                const result = await page.evaluate(workflow);
                // The fixture renders the toolbar only. Module-specific controls are absent.
                assert.deepEqual(result.failures.filter(f=>/toolbar|sidebar|dock|shell/.test(f)),[], JSON.stringify(result));
                assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth + 1));
            }
            await geometry();
            if (shell === 'platform') {
                const alert = page.locator('#studio-workspace > [role=alert]');
                assert(await alert.isVisible());
                const a = await alert.boundingBox(), n = await nav.boundingBox();
                assert(locale === 'ar' ? a.x+a.width <= n.x : a.x >= n.x+n.width);
            }
            const palette = await nav.evaluate(el => [getComputedStyle(el).backgroundColor,
                getComputedStyle(el.querySelector('a:not([aria-current])')).color,
                getComputedStyle(el.querySelector('[aria-current]')).backgroundColor]);
            assert.deepEqual(palette, ['rgb(16, 62, 54)','rgb(255, 255, 255)','rgb(201, 244, 167)']);
            await page.mouse.move(700,300);
            await page.waitForFunction(bg => getComputedStyle(document.querySelector(".brand")).backgroundColor === bg, palette[0]);
            assert.equal(await page.locator(".brand").evaluate(el=>getComputedStyle(el).backgroundColor),palette[0]);
            await page.evaluate(() => {
                document.getElementById('main').style.minHeight = '200vh';
                document.querySelector('.toolbar').style.minHeight = '120px';
            });
            await page.waitForFunction(() => document.querySelector('#studio-nav').getBoundingClientRect().top === 80);
            await page.evaluate(() => scrollTo(0, 200));
            await page.waitForFunction(() => document.querySelector('#studio-nav').getBoundingClientRect().top === 80);
            await page.evaluate(() => scrollTo(0, 0));
            await page.waitForFunction(() => document.querySelector('#studio-nav').getBoundingClientRect().top === 80);
            await current.click();
            assert.equal(page.url(),origin + path + '?page=2');
            await toggle.press('Enter');
            await page.reload();
            assert.equal(await toggle.getAttribute('aria-expanded'),'false');
            assert.equal((await nav.boundingBox()).width,84);
            assert.equal(await nav.locator('a:visible').count(),initial.length);
            assert(await page.locator('.brand svg').isVisible());
            assert(!await page.locator('.brand>span').isVisible());
            await geometry();
            await toggle.click();
            for (const width of [1280,1366,1100,1051,1050,1024,390,320,1536]) {
                await page.setViewportSize({width,height:720});
                if (width >= 1051) {
                    await nav.locator('section').first().waitFor();
                    assert.equal(await nav.locator('a:visible').count(),initial.length);
                } else {
                    await menu.waitFor();
                    await page.waitForFunction(n=>document.querySelectorAll('.studio-nav-list a').length === n,4);
                    assert.equal(await toggle.isVisible(),false);
                    if (shell !== 'studio') assert((await menu.getAttribute('aria-label')).includes((await current.textContent()).trim()));
                    if (width === 390) await menu.tap();
                    else await menu.press('Enter');
                    await page.locator('#more-clinic-links:popover-open').waitFor();
                    assert.equal(await nav.locator('a:visible').count(),initial.length);
                    await page.keyboard.press('Tab');
                    await page.keyboard.press('Escape');
                    await page.locator('[data-nav-open]:focus').waitFor();
                }
                assert.deepEqual(await links(),initial);
                await geometry();
            }
            await page.evaluate(()=>document.documentElement.style.fontSize='200%');
            await geometry();
            await page.setViewportSize({width:390,height:720});
            await menu.waitFor();
            await page.waitForFunction(()=>document.querySelectorAll('.studio-nav-list a').length===4);
            await geometry();
            await page.evaluate(()=>document.documentElement.style.fontSize='');
            await page.evaluate(()=>{
                const main = document.getElementById('main');
                for (const type of ['password','date','time','text']) {
                    const input = document.createElement('input');
                    input.type = type;
                    input.id = 'check-' + type;
                    input.setAttribute('aria-invalid','true');
                    main.append(input);
                }
            });
            await page.locator('.studio-time-field').waitFor();
            assert.equal(await page.locator('.studio-time-trigger').getAttribute('aria-label'),
                locale === 'ar' ? 'اختيار الوقت' : 'Choose time');
            for (const forcedColors of ['none','active']) {
                await page.emulateMedia({forcedColors});
                for (const type of ['password','date','time','text']) {
                    const input = page.locator('#check-'+type);
                    await input.focus();
                    const result = await input.evaluate(el=>{
                        const field = getComputedStyle(el), wrapper = getComputedStyle(el.parentElement);
                        return [field.outlineStyle,wrapper.outlineStyle,field.boxShadow,parseFloat(field.fontSize)];
                    });
                    assert.deepEqual(result.slice(0,3),type==='text'?['solid','none','none']:['none','solid','none']);
                    assert(result[3]>=16);
                }
            }
            if (shell === 'studio') {
                assert.equal(await nav.isVisible(),true,'Focusing a field must keep navigation available');
                await page.locator('#check-text').blur();
                assert.equal(await nav.isVisible(),true);
            }
            assert(await page.evaluate(()=>{
                const dialog = document.querySelector('dialog');
                const hidden = document.getElementById('check-text');
                hidden.hidden = true;
                document.activeElement.blur();
                const fallback = document.querySelector('.language-switch');
                StudioReturnFocus(dialog,hidden,fallback);
                if (document.activeElement !== fallback) return false;
                const next = document.querySelector('.brand');
                next.focus();
                StudioReturnFocus(dialog,hidden,fallback);
                return document.activeElement === next;
            }));
            assert.deepEqual(errors,[]);
            await page.close();
            console.log('PASS',locale,shell);
        }
    } finally { await browser.close(); }
})();
