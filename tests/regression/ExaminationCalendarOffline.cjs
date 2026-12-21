// Uses the exact pinned FullCalendar script from the isolated browser cache. No live site or HTTP server.
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {createHash} = require('node:crypto');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');

const origin = 'http://127.0.0.1:57526';
const source = readFileSync(process.env.FULLCALENDAR_V6_JS);
assert.equal(createHash('sha256').update(source).digest('hex'),
    'f0471f209456caf9eefd4d0eb1f0a4d39c75246566782d9aeec2501eb6d66120');

async function run(browser, locale, width, editable) {
    const body = execFileSync('php', ['tests/_support/fixtures/PatientWorkflowPresenter.php',locale,'exam-calendar',
        editable?'all':'history-view'], {encoding:'utf8'}).replace('<head>', '<head><meta name="studio-context" content="synthetic">');
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:850}});
    page.setDefaultTimeout(4000);
    const errors = [], reads = [], writes = [];
    let fail = false;
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const req = route.request();
        const url = new URL(req.url());
        if (req.method() !== 'GET') {
            writes.push(url.pathname);
            return route.abort();
        }
        if (url.href === 'https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js') {
            return route.fulfill({body:source, contentType:'text/javascript'});
        }
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/examination/calendar') return route.fulfill({body, contentType:'text/html;charset=utf-8'});
        if (/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
        if (url.pathname !== '/examination/calendar-events') return route.abort();
        reads.push([url.searchParams.get('start'),url.searchParams.get('end'),req.headers()['x-studio-context']]);
        if (fail === 'stalled') return;
        if (fail) return route.fulfill({status:fail,json:{error:{code:fail===401?'unauthenticated':
            fail===403?'tenant_context_changed':'failed'}}});
        const row = {title:'نور Sample <R>',patient_number:'OLV-101',status:'completed',patient_id:21,
            start:'2026-12-10',end:'2026-12-10',allDay:true,examination_type:'periodic',date_label:'10/12/2026'};
        return route.fulfill({json:{0:{...row,id:31,examination_id:'CODE-31',signed:true},
            1:{...row,id:32,examination_id:'CODE-32',signed:false},csrf_token:'example'}});
    });
    const initial = origin+'/examination/calendar';
    const visit = path => page.goto(path,{waitUntil:'load'});
    const modal = page.locator('#examinationModal');
    const edit = modal.locator('#editExaminationBtn');
    const link = id => page.locator('#calendar a[href*="/examination/'+id+'?"]').first();
    await visit(initial);
    await page.waitForSelector('#exam-calendar-count:not(:empty)');
    assert.equal(reads.length,1);
    assert.equal(reads[0][2],'synthetic');
    assert(reads[0][0].slice(0,10) <= '2026-12-10' && reads[0][1].slice(0,10) > '2026-12-10');
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true,'Populated calendar reflow');
    if (locale === 'ar') {
        const toolbar = await page.locator('.fc-toolbar button').evaluateAll(els=>els.map(b=>b.title).join(' '));
        assert.doesNotMatch(toolbar,/Previous|Next|This|view/);
        if (width<650) assert.doesNotMatch(await page.locator('.fc-list thead').textContent(),/Time|Event/);
    }
    let saved;
    for (const id of [32,31,32]) {
        const button = link(id);
        await button.press('Enter');
        await modal.waitFor();
        assert.equal(await modal.evaluate(d=>d.contains(document.activeElement)),true);
        const copy = await modal.innerText();
        if (!copy.includes('نور Sample <R>') || !copy.includes('OLV-101') || !copy.includes('CODE-'+id)) {
            if (process.env.DENTA_CALENDAR_EVIDENCE) await page.screenshot({
                path:process.env.DENTA_CALENDAR_EVIDENCE+'/'+locale+'-'+width+'-'+id+'.png'
            });
            assert.fail(JSON.stringify({locale,width,id,copy,reads,errors,focus:await page.evaluate(()=>document.activeElement.id)}));
        }
        assert(copy.includes('10/12/2026'));
        if (locale==='ar') assert(!/Examination|periodic|completed|Clinical note/.test(copy));
        assert.equal(await edit.isVisible(), editable && id===32);
        assert.equal(await modal.locator('a[href*="/edit"]').count(),editable && id===32 ? 1 : 0);
        assert.equal(await modal.evaluate(d=>d.scrollWidth<=d.clientWidth+1),true);
        const open = new URL(await modal.locator('#openExaminationBtn').getAttribute('href'),origin);
        assert.equal(open.pathname,'/examination/'+id);
        saved = open.searchParams.get('return_to');
        assert.equal(saved,'examination/calendar?date=2026-12-10&view='+(width<650?'list':'month')+'&record='+id);
        await page.keyboard.press('Escape');
        await modal.waitFor({state:'hidden'});
        assert(await button.evaluate(el=>document.activeElement===el));
    }
    // Native dialog close events arrive after the next focus move. A fast operator can
    // already have chosen a second record before that event runs.
    await link(32).press('Enter');
    await modal.waitFor();
    const focused = await page.evaluate(()=>new Promise(resolve=>{
        const dialog = document.getElementById('examinationModal');
        dialog.addEventListener('close',()=>resolve(document.activeElement?.dataset.examRecord),{once:true});
        dialog.close();
        document.querySelector('[data-exam-record="31"]').focus();
    }));
    assert.equal(focused,'31','Closing the previous examination must not reclaim the next selection');
    await page.keyboard.press('Enter');
    await modal.waitFor();
    assert.equal(new URL(await modal.locator('#openExaminationBtn').getAttribute('href'),origin).pathname,'/examination/31');
    await page.keyboard.press('Escape');
    await modal.waitFor({state:'hidden'});
    assert.equal(reads.length,1,'Opening a record preview should use the list response');
    await visit(origin+'/'+saved);
    await page.waitForFunction(()=>document.activeElement?.href?.includes('/examination/32?'));
    fail=503;
    await page.locator('.fc-next-button').click();
    await page.locator('#exam-calendar-error').waitFor();
    assert.equal(await page.locator('#exam-calendar-count').innerText(),'');
    fail=false;
    await page.locator('#exam-calendar-retry').click();
    await page.waitForSelector('#exam-calendar-count:not(:empty)');
    assert.equal(await page.locator('#exam-calendar-error').isVisible(),false);
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
    if (width < 650) {
        await visit(initial+'?date=2026-12-10&view=month');
        const day = page.locator('.fc-daygrid-day[data-date="2026-12-10"] .fc-more-link');
        await day.waitFor();
        if (width === 390) {
            const count = reads.length;
            await day.focus();
            await page.setViewportSize({width:320,height:850});
            const fit = await page.evaluate(async () => {
                await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                const left = document.querySelector('#calendar').getBoundingClientRect().left;
                const right = document.querySelector('#calendar').getBoundingClientRect().right;
                return [...document.querySelectorAll('.fc-col-header, .fc-scrollgrid-sync-table')].every(table => {
                    const box = table.getBoundingClientRect();
                    return box.width > 0 && box.left >= left - 1 && box.right <= right + 1;
                });
            });
            assert(fit, 'The month header and days fit after a compact resize');
            assert(await day.evaluate(el => el === document.activeElement));
            assert.equal(reads.length, count, 'Reflow does not request records');
            await page.setViewportSize({width,height:850});
        }
        const bounds = await day.boundingBox();
        assert(bounds && bounds.width >= 24 && bounds.height >= 44,'Touch area for dates with multiple records');
        await day.press('Enter');
        await page.waitForSelector('.fc-list-event a:focus');
        assert.equal(await page.locator('.fc-list-event').count(),2);
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
    }
    if (width === 390 || width === 1366) {
        await page.clock.install();
        for (const reason of [401,403,'stalled']) {
            await visit(initial+'?date=2026-12-10&view=list');
            await link(31).click();
            await modal.waitFor();
            fail=reason;
            const busy = page.waitForRequest(req=>req.url().includes('/calendar-events?'));
            await page.locator('.fc-next-button').evaluate(button=>button.click());
            await busy;
            if (reason==='stalled') await page.clock.fastForward(12050);
            const notice = page.locator('#exam-calendar-error');
            await notice.waitFor();
            assert.equal(await modal.isVisible(),false);
            assert.equal(await page.locator('#calendar [data-exam-record], #examinationModal a[href]').count(),0);
            assert.equal(await page.locator('#examinationDetails').innerText(),'');
            if (reason!=='stalled') {
                assert.equal(await notice.locator('p').innerText(),await notice.getAttribute(reason===401?'data-session':'data-context'));
            }
            fail=false;
            await page.locator('#exam-calendar-retry').click();
            await page.waitForSelector('#exam-calendar-count:not(:empty)');
        }
    }
    assert.deepEqual(errors,[]);
    assert.deepEqual(writes,[]);
    await page.close();
    console.log('PASS',locale,width,editable?'editor':'reader');
}

(async()=>{
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) for (const width of [320,390,768,1366])
            await run(browser,locale,width,width!==390);
    } finally {await browser.close();}
})().catch(error=>{ console.error(error); process.exitCode=1; });
