// Native form navigation intercepted in Chromium and passed to the isolated PHP fixture.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const origin = 'https://fixture.invalid';
async function run(browser, locale, width) {
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:800}});
    page.setDefaultTimeout(4000);
    const errors=[], posts=[];
    page.on('pageerror', e=>errors.push(e.message));
    await page.route('**/*',route=>{
        const request=route.request(), url=new URL(request.url());
        if(url.origin!==origin) return route.abort();
        if(/^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname))
            return route.fulfill({path:'public'+url.pathname});
        let mode=url.searchParams.get('mode')||'initial';
        if(request.method()==='POST'){
            assert.equal(url.pathname,'/settings/notifications/update');
            posts.push(request.postData());
            mode='submit';
        }
        const form=execFileSync('php',['tests/standalone/MembershipAlerts.php',locale,mode],
            {input:JSON.stringify(posts),encoding:'utf8'});
        const css=['studio','studio-theme','studio-workspace','studio-scale','studio-controls','studio-forms','studio-settings'];
        return route.fulfill({contentType:'text/html;charset=utf-8', body:`<!doctype html>
          <html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}">
          <base href="${origin}/">${css.map(name=>'<link rel="stylesheet" href="/assets/css/'+name+'.css">').join('')}
          <body class="studio"><main class="settings-content">${form}</main>
          <dialog id="settings-confirm"><button id="settings-confirm-proceed"></button></dialog>
          <dialog id="settings-discard"><button id="settings-discard-go"></button></dialog>
          <script type="application/json" id="settings-ui-config">{"labels":{}}</script>
          <script src="/assets/js/studio-settings.js"></script></body></html>`});
    });
    await page.goto(origin);
    const switches=page.getByRole('switch'), save=page.locator('button[type=submit]');
    const values=()=>switches.evaluateAll(nodes=>nodes.map(n=>n.checked));
    assert.deepEqual(await values(),[true,false,true,true]);
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    for(let i=0;i<4;i++){
        await page.keyboard.press('Tab');
        assert(await switches.nth(i).evaluate(el=>el===document.activeElement));
        if(i!==1) await page.keyboard.press('Space');
    }
    const submit=async (role,expected)=>{
        await Promise.all([page.waitForNavigation(),save.press('Enter')]);
        await page.locator(`[role="${role}"]:focus`).waitFor();
        assert.deepEqual(await values(),expected);
    };
    const off=[false,false,false,false], smsOnly=[false,true,false,false];
    await submit('alert',off);
    await submit('status',off);
    assert.equal(posts.length,2);
    assert.equal(posts[0],posts[1]);
    await switches.nth(1).press('Space');
    await submit('status',smsOnly);
    assert.equal(posts.length,3);
    const edit=new URLSearchParams(posts[2]);
    assert.notEqual(edit.get('settings_revision'),new URLSearchParams(posts[1]).get('settings_revision'));
    assert.deepEqual(edit.getAll('preferences[sms_notifications]'),['0','1']);
    await page.goto(origin+'/?mode=reopen');
    assert.deepEqual(await values(),smsOnly);
    assert.equal(await page.locator('.form-notice').count(),0);
    await page.goto(origin+'/?mode=viewer');
    assert.equal(await save.count(),0);
    assert.equal(await page.locator('[role=switch]:disabled').count(),4);
    assert.deepEqual(await values(),smsOnly);
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS',locale,width);
}
(async()=>{
    const browser=await chromium.launch({chromiumSandbox:true,executablePath:process.env.CHROMIUM});
    try {for(const locale of ['en','ar']) for(const width of [360,768,1366]) await run(browser,locale,width);}
    finally {await browser.close();}
})();
