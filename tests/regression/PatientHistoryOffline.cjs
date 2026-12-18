// Intercept every request. Render the controller and workspace with synthetic model doubles.
const {chromium} = require('playwright-core');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const origin = 'http://127.0.0.1:57526';

async function check(browser, locale, width, javaScriptEnabled) {
    const page = await browser.newPage({offline:true, serviceWorkers:'block', javaScriptEnabled, viewport:{width,height:840}});
    page.setDefaultTimeout(4000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    let loads = 0, role = "";
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || route.request().method() !== 'GET') return route.abort();
        if (url.pathname === '/patient/101') {
            assert(++loads < 16, 'navigation loop');
            const body = execFileSync('php',['tests/_support/fixtures/PatientHistory.php',locale,url.search.slice(1),role],
                {maxBuffer:5*1024*1024});
            return route.fulfill({contentType:'text/html;charset=utf-8',body});
        }
        if (/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
        return route.abort();
    });
    const q = locale === 'ar' ? 'موعد' : 'rare';
    const url = origin+'/patient/101?return_to=patient&history_start=2023-11-14&history_end=2023-11-15&history_q='+encodeURIComponent(q);
    await page.goto(url);
    const reads = () => page.getAttribute('body','data-reads');
    assert.equal(await reads(),'1');
    assert.equal(await page.locator('[data-deferred-history]').count(),3);
    assert.equal(await page.locator('#finances-tab,#contracts-tab,#attachments-tab').count(),0);
    const selected = async name => {
        await page.locator('#'+name+'-content').waitFor({state:'visible'});
        assert.equal(new URL(page.url()).searchParams.get('tab'),name);
        if (javaScriptEnabled) assert.equal(await page.getAttribute('#'+name+'-tab','aria-selected'),'true');
    };
    if (javaScriptEnabled) {
        await page.focus('#timeline-tab');
        await page.keyboard.press(locale === 'ar' ? 'ArrowLeft' : 'ArrowRight');
        assert.equal(await page.evaluate(()=>document.activeElement.id),'examinations-tab');
        await Promise.all([page.waitForNavigation(),page.keyboard.press('Enter')]);
        assert.equal(await page.evaluate(()=>document.activeElement.id),'examinations-tab');
    } else {
        await page.locator('noscript a[href*="tab=examinations"]').click();
    }
    await selected('examinations');
    assert.equal(await reads(),'2');
    for (let i=0;i<4;i++) {
        assert.equal(await page.locator('#examinations-content tbody tr').count(),0);
        await Promise.all([page.waitForNavigation(),page.locator('#examinations-content [rel=next]').click()]);
        await selected('examinations');
    }
    const deep = page.url();
    const params = new URL(deep).searchParams;
    assert(params.has('history_before'));
    for (const [key,value] of new URL(url).searchParams) assert.equal(params.get(key),value);
    assert.match(await page.locator('#examinations-content tbody').innerText(), /rare موعد/);
    if (javaScriptEnabled) {
        await page.click('#timeline-tab');
        await selected('timeline');
        assert(!new URL(page.url()).searchParams.has('history_before'));
        await page.click('#examinations-tab');
        assert.equal(page.url(),deep);
        await Promise.all([page.waitForNavigation(),page.click('#appointments-tab')]);
        await selected('appointments');
        assert(!new URL(page.url()).searchParams.has('history_before'));
        await page.goBack();
        await selected('examinations');
        assert.equal(page.url(),deep);
        await page.goto(url+'&fixture=short');
        const before = loads;
        assert.equal(await reads(),'1');
        for (const name of ['appointments','treatments','examinations']) {
            await page.click('#'+name+'-tab');
            await selected(name);
        }
        assert.equal(loads,before);

        role = 'ledger';
        await page.goto(origin+'/patient/101?tab=finances&ledger_page=2&ledger_sort=2&ledger_dir=asc');
        await selected('finances');
        const ledger = page.locator('#ledger-pages');
        const prior = await ledger.getAttribute('data-ledger-return');
        assert.equal(prior,'patient/101?tab=finances&ledger_sort=2&ledger_dir=asc&ledger_page=2');
        const lastRow = await page.locator('#finances-content tbody tr').first().innerText();
        for (const name of ['examinations','finances']) {
            await Promise.all([page.waitForNavigation(),page.click('#'+name+'-tab')]);
            await selected(name);
        }
        assert.equal(await ledger.getAttribute('data-ledger-return'),prior);
        assert.equal(await page.locator('#finances-content tbody tr').first().innerText(),lastRow);
    }
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS',locale,width,{javaScriptEnabled});
}
(async()=>{
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) {
            for (const width of [390,768,1366]) await check(browser,locale,width,true);
            await check(browser,locale,390,false);
        }
    } finally { await browser.close(); }
})();
