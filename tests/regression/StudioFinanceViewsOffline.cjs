// Synthetic native presenters, real Studio fonts and styles. No ledger or database connection.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const origin = 'http://127.0.0.1:57526';

async function check(browser, lang) {
    const page = await browser.newPage({offline:true,serviceWorkers:'block',reducedMotion:'reduce'});
    page.setDefaultTimeout(4000);
    const errors = [], drills = [];
    let html;
    page.on('pageerror',e=>errors.push(e.message));
    await page.addInitScript(()=>{ window.StudioHeaders = {'X-Studio-Context':'synthetic'}; });
    await page.route('**/*',route=>{
        const request = route.request(), url = new URL(request.url());
        if (url.origin !== origin || request.method() !== 'GET') {
            errors.push('Unexpected request');
            return route.abort();
        }
        if (request.isNavigationRequest()) return route.fulfill({contentType:'text/html;charset=utf-8',body:html});
        if (/^\/assets\/(css|js|fonts\/studio)\/[\w-]+\.(js|css|woff2|ttf)$/.test(url.pathname)) {
            return route.fulfill({path:'public'+url.pathname});
        }
        const query = url.searchParams.get('drill_query');
        if (!query) return route.abort();
        drills.push(query);
        return route.fulfill({json:{table:{id:url.searchParams.get('drill_table'),columns:[]},
            pagination:{page:1,total:0,per_page:10},rows:[],drill:{query}}});
    });
    const css = ['studio','studio-fonts','studio-theme','studio-workspace','studio-forms','studio-finance-record',
        'studio-reports','studio-scale','studio-security','studio-controls'];
    for (const type of ['single','multiple','replace','reverse','series']) {
        const report = type === 'series';
        const args = report ? ['-n','tests/standalone/ReportWorkspace.php','--series',lang]
            : ['tests/_support/fixtures/ExpenseCorrectionPresenter.php',lang,type];
        const body = execFileSync('php',args,{encoding:'utf8'});
        html = '<!doctype html><html lang="'+lang+'" dir="'+(lang==='ar'?'rtl':'ltr')+'"><head><meta charset="utf-8">'+
            css.map(name=>'<link rel="stylesheet" href="/assets/css/'+name+'.css">').join('')+
            '</head><body class="studio"><main class="canvas '+(report?'':'finance-record')+'">'+body+'</main>'+
            (report?'<script src="/assets/js/studio-grid.js"></script><script src="/assets/js/studio-reports.js"></script>':'')+'</body></html>';
        await page.goto(origin+(report?'/reports':'/finance/17'));
        await page.evaluate(()=>document.fonts.ready);
        assert(await page.evaluate(()=>[...document.fonts].some(f=>f.status==='loaded')));
        if (report) {
            const rows = page.locator('.report-points').first().locator('tbody tr');
            assert.equal(await rows.count(),4);
            for (const [i,amount] of ['125.00','-75.00','0.00'].entries()) {
                assert((await rows.nth(i).locator('td').innerText()).includes(amount));
            }
            assert.equal(await rows.nth(1).locator('.report-bar.negative').count(),1);
            assert.equal(await rows.nth(2).locator('.report-bar span').evaluate(el=>el.style.width),'0%');
            assert.equal(await rows.nth(3).locator('.report-bar').count(),0);
            assert(!/\d/.test(await rows.nth(3).locator('td').innerText()));
            const point = rows.nth(1).locator('button');
            await point.press('Enter');
            await rows.nth(1).locator('button[aria-pressed=true]').waitFor();
            assert.deepEqual(drills,['2026-02']);
            assert.equal(await point.getAttribute('aria-describedby'),'report-value-2');
            await page.emulateMedia({media:'print'});
            assert.equal(await rows.locator('td:visible').count(),4);
            await page.emulateMedia({media:'screen'});
        } else {
            const forms = page.locator('#expense-correction form');
            assert.equal(await forms.count(),type==='multiple'?2:1);
            for (const form of await forms.all()) {
                assert.equal(await form.getAttribute('action'),'/finance/17/expense-correction');
                assert.equal(await form.getAttribute('method'),'post');
                assert.equal(await form.locator('[name=rendered_clinic_id]').inputValue(),'1');
                assert.equal(await form.locator('[name=csrf],[name=rendered_context]').count(),2);
            }
            if (['single','multiple'].includes(type)) {
                for (let i=0;i<await forms.count();i++) {
                    const form = forms.nth(i), summary = page.locator('.correction-identity').nth(i);
                    assert.equal(await summary.evaluate(el=>getComputedStyle(el).listStyleType),'none');
                    if (type==='multiple') await summary.press('Enter');
                    assert(await form.isVisible());
                    assert.equal(await form.locator('[name=receipt]').inputValue(),String(31+i));
                    assert.equal(await form.locator('[name=amount]').inputValue(),'2100.00');
                    assert.equal(await form.locator('[name=reason]:required').count(),1);
                    assert.equal(await form.locator('button[name=operation]').count(),2);
                }
            } else {
                const facts = page.locator('.correction-comparison dd');
                assert.equal(await facts.count(),2);
                const recorded = lang === 'ar' ? 'تحويل بنكي · الرصيد البنكي' : 'Bank Transfer · Bank';
                const corrected = lang === 'ar' ? 'نقد · نقد الصندوق' : 'Cash · Cash Box';
                assert.equal(await facts.first().textContent(),'2026-12-17 · 2100.00 · '+recorded);
                if (type === 'replace') {
                    assert.equal(await facts.last().textContent(),'2026-12-17 · 2100.00 · '+corrected);
                }
                assert.equal((await facts.last().innerText()).includes('2100.00'),type==='replace');
                assert.equal(await forms.locator('[name=confirm]').inputValue(),'synthetic-revision');
                assert.equal(await forms.locator('[name=preview]').inputValue(),'synthetic-preview');
                assert.equal(await forms.locator('button[name=cancel]').count(),1);
            }
        }
        for (const width of [320,390,768,1100,1366,1440]) {
            await page.setViewportSize({width,height:850});
            await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
            assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),[lang,width,type].join(' '));
        }
        console.log(lang,type,'passed');
    }
    assert.deepEqual(errors,[]);
    await page.close();
}

(async()=>{
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM});
    try { for (const lang of ['en','ar']) await check(browser,lang); }
    finally { await browser.close(); }
})();
