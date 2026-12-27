// Local command palette scripts, synthetic markup and intercepted requests only.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');
const read = path => require('node:fs').readFileSync(path,'utf8');
async function check(browser, locale) {
    const page = await browser.newPage({offline:true,serviceWorkers:'block'});
    page.setDefaultTimeout(3000);
    const origin = 'https://fixture.invalid';
    const script = read('public/assets/js/studio-platform.js');
    const markup = `<dialog open id="platform-search-dialog"><input id="platform-search"
        data-base="${origin}/" data-url="/search" data-start="Start" data-recent-label="Recent" data-error="Unavailable">
        <p data-search-status data-denied="Denied"></p><div id="platform-search-results"></div></dialog>`;
    const term = locale==='ar'?'عيادة تجريبية':'Demo clinic';
    await page.route('**/*',route=>{
        const url = new URL(route.request().url());
        if(url.origin!==origin) return route.abort();
        if(url.pathname==='/') return route.fulfill({contentType:'text/html;charset=utf-8',body:
            `<html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}"><body>${markup}
            <script>localStorage.setItem('cp_command_recent','["Previous operator"]');
            window.StudioLoading={begin:()=>()=>{}};</script><script>${script}</script></body></html>`});
        if(url.searchParams.get('q')==='failure') return route.fulfill({status:503,json:{}});
        if(url.searchParams.get('q')==='deny') return route.fulfill({status:403,json:{}});
        return route.fulfill({json:{results:{clinics:[{id:7,name:'Match'}]}}});
    });
    await page.goto(origin);
    const input = page.locator('input');
    const results = page.locator('#platform-search-results');
    const recent = async () => {
        await input.fill('x');
        await page.waitForFunction(()=>/Start|cpTypeToSearch/.test(document.body.innerText));
        return results.innerText();
    };
    assert(!(await recent()).includes('Previous operator'));
    {
        await input.fill(term);
        await results.getByText('Match',{exact:true}).waitFor();
        await input.fill('failure');
        assert.equal(await results.locator('a').count(), 0);
        await input.press('Enter');
        await page.getByText('Unavailable',{exact:true}).waitFor();
        assert.equal(await results.locator('a').count(), 0);
        await input.press('Enter');
        assert.equal(page.url(),origin+'/');
    }
    for(const action of ['deny','pagehide']){
        await input.fill(term);
        await results.getByText('Match',{exact:true}).waitFor();
        assert((await recent()).includes(term));
        assert.equal(await page.evaluate(()=>localStorage.getItem('cp_command_recent')),'["Previous operator"]');
        if(action==='deny'){
            await input.fill('deny');
            await page.getByText('Denied',{exact:true}).first().waitFor();
        }else{
            await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true})));
            assert.equal(await input.inputValue(),'');
            assert.equal(await results.innerText(),'');
        }
        assert(!(await recent()).includes(term));
    }
    await page.close();
    console.log('PASS','Studio',locale);
}
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true});
    try {for(const locale of ['en','ar']) await check(browser,locale);}
    finally {await browser.close();}
})();
