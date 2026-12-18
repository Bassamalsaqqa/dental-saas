const assert = require('node:assert/strict');
const {chromium} = require('playwright-core');

(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const lang of ['en','ar']) for (const width of [360,1366]) {
            const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:800}});
            const errors = [];
            page.on('pageerror', e => errors.push(e.message));
            page.setDefaultTimeout(3000);
            const name = lang === 'ar' ? 'مثال' : 'Example';
            await page.setContent(`<html lang="${lang}" dir="${lang==='ar'?'rtl':'ltr'}"><body class="studio">
                <main id="application"><div id="studio-nav"></div><div id="studio-workspace">
                <button popovertarget="account">Account</button><aside popover id="account" class="account-popover">Menu</aside>
                <div class="workspace-action-menu" id="initial">
                  <button popovertarget="actions">Open</button><nav popover id="actions"><button>Item</button></nav>
                </div></div></main>
                <input type="search"><table><tbody></tbody></table>
                <template><tr><td>${name}</td><td>123</td><td>${name}</td><td><div class="workspace-action-menu">
                <button class="studio-row-menu-trigger">…</button><nav><button>A</button><button>B</button></nav>
                </div></td></tr></template></body></html>`);
            await page.addStyleTag({path:'public/assets/css/studio-controls.css'});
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
            await page.locator('[popovertarget=account]').click();
            await page.evaluate(() => window.dispatchEvent(new Event('resize')));
            assert.equal(await page.locator('#account').evaluate(el=>el.style.width),'240px');
            await page.keyboard.press('Escape');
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
