const assert = require('node:assert/strict');
const launchOfflineBrowser = require('./StudioOfflineBrowser.cjs');

async function checkAccount(page, platform) {
    const avatar = page.locator('.toolbar-actions .avatar');
    const menu = page.locator('.account-popover');
    const close = menu.locator('.popover-close');
    const profile = menu.locator('a');
    const last = platform ? profile : menu.locator('button[type=submit]');
    const focused = element => element === document.activeElement;
    async function checkPlacement() {
        assert(await menu.isVisible());
        assert(await menu.evaluate(el => el.matches(':popover-open')
            && el.scrollWidth <= el.clientWidth && el.scrollHeight <= el.clientHeight));
        assert(await close.isVisible() && await profile.isVisible() && await last.isVisible());
        // Read the computed rectangle directly. Subtracting rounded Firefox
        // protocol corner coordinates can change an exact 240px width.
        const box = await menu.evaluate(el => el.getBoundingClientRect().toJSON());
        const anchor = await avatar.boundingBox();
        const {width, height} = page.viewportSize();
        assert.equal(box.width, 240);
        assert(box.height > 0 && box.y >= 11 && box.y + box.height <= height - 11);
        const start = await page.locator('html').getAttribute('dir') === 'rtl'
            ? anchor.x + anchor.width - box.width : anchor.x;
        const left = Math.max(12, Math.min(start, width - box.width - 12));
        assert(Math.abs(box.x - left) < 1 && Math.abs(box.y - anchor.y - anchor.height - 6) < 1,
            JSON.stringify({box, anchor, left}));
    }
    async function escape() {
        await page.keyboard.press('Escape');
        await page.locator('.avatar[aria-expanded=false]').waitFor();
        assert(await menu.isHidden());
        assert(await avatar.evaluate(focused));
    }
    assert(await menu.isHidden());
    await avatar.click();
    await page.locator('.avatar[aria-expanded=true]').waitFor();
    await checkPlacement();
    const viewport = page.viewportSize();
    await page.setViewportSize({...viewport, width:viewport.width + 64});
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => resolve())));
    await checkPlacement();
    await escape();
    await page.setViewportSize(viewport);

    await avatar.press('ArrowDown');
    assert(await close.evaluate(focused));
    await page.keyboard.press('ArrowDown');
    assert(await profile.evaluate(el => el.matches(':focus-visible') && getComputedStyle(el).outlineStyle !== 'none'));
    await page.keyboard.press('End');
    assert(await last.evaluate(focused));
    await page.keyboard.press('ArrowDown');
    assert(await close.evaluate(focused));
    await escape();
    await avatar.press('ArrowUp');
    assert(await last.evaluate(focused));
    await page.keyboard.press('Home');
    assert(await close.evaluate(focused));
    await page.keyboard.press('Enter');
    await page.locator('.avatar[aria-expanded=false]').waitFor();
    assert(await menu.isHidden());
    assert(await avatar.evaluate(focused));
}

(async () => {
    const browser = await launchOfflineBrowser();
    try {
        for (const platform of [false,true]) for (const lang of ['en','ar']) for (const width of [360,900,1366]) {
            const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:800}});
            const errors = [];
            page.on('pageerror', e => errors.push(e.message));
            page.setDefaultTimeout(3000);
            const ar = lang === 'ar', name = ar ? 'مثال' : 'Example';
            const shell = platform ? 'platform' : 'clinic';
            const account = platform ? 'platform-account-menu' : 'account-menu';
            const tag = platform ? 'div' : 'form';
            console.log(shell,lang,width);
            await page.setContent(`<!doctype html><html lang="${lang}" dir="${ar?'rtl':'ltr'}"><body class="studio">
                <div id="application" class="application ${shell}-shell"><div id="studio-workspace" class="workspace">
                <header class="toolbar">
                  <div class="brand-row"><span class="brand" dir="ltr">denta+</span></div>
                  <div class="toolbar-actions">
                    <button type="button" class="avatar avatar--light" popovertarget="${account}"
                      aria-label="${ar?'حسابك':'Your account'} · ${name}">${name[0]}</button>
                    ${platform ? `<form class="platform-exit"><button type="button" class="button secondary">
                      <span>${ar?'خروج':'Exit'}</span><small>${name}</small></button></form>` : ''}
                  </div>
                </header>
                <main id="main" class="canvas">
                <div class="workspace-action-menu" id="initial">
                  <button popovertarget="actions">Open</button><nav popover id="actions"><button>Item</button></nav>
                </div>
                <input type="search"><table><tbody></tbody></table>
                </main></div></div>
                <${tag} id="${account}" popover class="popover account-popover" data-studio-menu-panel>
                  <div class="account-intro">
                    <div class="popover-heading">
                      <strong><bdi>${name}</bdi></strong>
                      <button type="button" class="icon-button popover-close" popovertarget="${account}"
                        popovertargetaction="hide" aria-label="${ar?'إغلاق':'Close'}">×</button>
                    </div>
                    <small>example@example.test</small>
                  </div>
                  <a href="#profile"><span>${ar?'ملفي الشخصي':'My profile'}</span></a>
                  ${platform ? '' : `<button type="button" data-dialog="help-dialog"><span>${ar?'اختصارات لوحة المفاتيح':'Keyboard shortcuts'}</span></button>
                  <button type="submit"><span>${ar?'تسجيل الخروج':'Sign out'}</span></button>`}
                </${tag}>
                <template><tr><td>${name}</td><td>123</td><td>${name}</td><td><div class="workspace-action-menu">
                <button class="studio-row-menu-trigger">…</button><nav><button>A</button><button>B</button></nav>
                </div></td></tr></template></body></html>`);
            const styles = ['studio', platform && 'studio-platform', 'studio-theme', 'studio-workspace',
                'studio-scale', !platform && 'studio-security', 'studio-controls'];
            for (const style of styles.filter(Boolean)) await page.addStyleTag({path:`public/assets/css/${style}.css`});
            await page.addScriptTag({path:'public/assets/js/studio.js'});
            await page.addScriptTag({path:'public/assets/js/studio-controls.js'});
            const initial = page.locator('#initial > button');
            await initial.click();
            await page.waitForSelector('#initial > button[aria-expanded=true]');
            const position = await page.evaluate(() => {
                const trigger = document.querySelector('#initial > button');
                const rect = trigger.getBoundingClientRect.bind(trigger);
                let reads = 0;
                trigger.getBoundingClientRect = () => { reads++; return rect(); };
                trigger.style.transform = 'translateY(40px)';
                window.dispatchEvent(new Event('scroll'));
                const box = document.querySelector('#actions').getBoundingClientRect();
                const aligned = Math.abs(box.top - rect().bottom - 6) < 1 && box.left >= 11 && box.right <= innerWidth - 11;
                window.dispatchEvent(new Event('resize'));
                const open = reads;
                trigger.parentElement.remove();
                window.dispatchEvent(new Event('scroll'));
                return {open, aligned, detached:reads-open};
            });
            console.log('position',position);
            await checkAccount(page, platform);
            const stats = await page.evaluate(async () => {
                const list = document.querySelector('tbody'), template = document.querySelector('template');
                const input = document.querySelector('input');
                const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
                let scans = 0, bindings = 0, queries = 0;
                const all = Element.prototype.querySelectorAll, listen = EventTarget.prototype.addEventListener;
                Element.prototype.querySelectorAll = function(...args) { scans++; return all.apply(this,args); };
                EventTarget.prototype.addEventListener = function(type,...args) {
                    if (type === 'keydown') bindings++;
                    return listen.call(this,type,...args);
                };
                input.focus();
                for (let i=0; i<2; i++) {
                    list.replaceChildren(...Array.from({length:100}, (_,index) => {
                        const row = template.content.cloneNode(true);
                        row.querySelector('nav').id = 'actions-'+index;
                        row.querySelector('button').setAttribute('popovertarget','actions-'+index);
                        return row;
                    }));
                    await frame(); await frame();
                }
                list.prepend(list.lastElementChild);
                await frame(); await frame();
                for (const key of ['querySelector','querySelectorAll']) {
                    const original = document[key];
                    document[key] = function(...args) { queries++; return original.apply(this,args); };
                }
                const times = [];
                for (let i=0; i<31; i++) {
                    const start = performance.now();
                    for (let j=0; j<100; j++) input.dispatchEvent(new KeyboardEvent('keydown',{key:input.ownerDocument.documentElement.lang==='ar'?'م':'a',bubbles:true}));
                    if (i) times.push(performance.now()-start);
                }
                times.sort((a,b)=>a-b);
                const typing = queries;
                for (let i=0; i<100; i++) document.dispatchEvent(new Event('scroll'));
                return {scans,bindings,typing,scroll:queries-typing,p50:times[14],p95:times[28],focused:document.activeElement===input};
            });
            console.log(lang,width,JSON.stringify(stats));
            assert.equal(stats.bindings,200);
            assert(stats.focused);
            const trigger = page.locator('tr').first().locator('.studio-row-menu-trigger');
            await trigger.press('ArrowDown');
            assert.equal(await page.locator(':focus').textContent(),'A');
            await page.keyboard.press('End');
            assert.equal(await page.locator(':focus').textContent(),'B');
            await page.keyboard.press('Home');
            assert.equal(await page.locator(':focus').textContent(),'A');
            await page.keyboard.press('Escape');
            assert(await trigger.evaluate(el=>el===document.activeElement));
            await trigger.press('ArrowUp');
            assert.equal(await page.locator(':focus').textContent(),'B');
            await page.keyboard.press('Enter');
            assert.equal(await page.locator(':popover-open').count(),0);
            await trigger.press('ArrowUp');
            await page.keyboard.press('Tab');
            assert.equal(await page.locator(':popover-open').count(),0);
            await trigger.click();
            await page.locator('input').focus();
            await page.keyboard.press('Escape');
            assert(await trigger.evaluate(el=>el===document.activeElement));
            assert.equal(await page.locator(':popover-open').count(),0);
            assert.deepEqual(errors,[]);
            assert.equal(stats.typing,0);
            assert.deepEqual(position,{open:2,aligned:true,detached:0});
            assert.equal(stats.scroll,0);
            await page.close();
        }
    } finally { await browser.close(); }
})();
