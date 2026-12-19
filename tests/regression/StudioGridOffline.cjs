// Exercise a populated, scrollable Studio table without contacting an application.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');

async function check(browser, lang, width) {
    const ar = lang === 'ar', name = ar ? 'الإجراء' : 'Procedure';
    const full = (ar ? 'مراجعة الإجراء والمتابعة ' : 'Procedure and follow up ').repeat(6).trim();
    const page = await browser.newPage({offline:true,serviceWorkers:'block',viewport:{width,height:844}});
    page.setDefaultTimeout(6000);
    const errors = [];
    page.on('pageerror',error => errors.push(error.message));
    const trace = await page.context().newCDPSession(page);
    await trace.send('Performance.enable');
    const layouts = async () => (await trace.send('Performance.getMetrics')).metrics.find(x=>x.name==='LayoutCount').value;
    const row = '<tr><td><time>'+full+'</time></td><td><strong>50</strong></td><td>OK</td>' +
        '<td><a href="#next">25</a></td><td><input size="3"></td><td><button>Open</button></td></tr>';
    const frame = () => page.evaluate(() => new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done()))));
    await page.setContent('<!doctype html><html lang="'+lang+'" dir="'+(ar?'rtl':'ltr')+'"><body class="studio"><main id="main">' +
        '<table class="studio-grid" aria-label="Records" data-grid-widths="26,12,12,10,20,20"><thead><tr><th>'+name+'</th>'+
        '<th>1</th><th>2</th><th>3</th><th>4</th><th>5</th></tr></thead><tbody>'+row.repeat(100)+
        '<tr hidden><td>Later</td></tr><tr><td colspan="6">Tail</td></tr></tbody></table></main></body></html>');
    for (const name of ['studio','studio-theme','studio-workspace','studio-scale','studio-controls']) await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    await frame();
    const before = await layouts();
    await page.addScriptTag({path:'public/assets/js/studio-grid.js'});
    await frame();
    const count = (await layouts()) - before;
    const timing = await page.evaluate(()=>Math.round(StudioGrid.metrics.totalMs));
    console.log(lang,width,'100x6 grid layouts',count,'preparation ms',timing);
    assert.equal(await page.locator('tbody td > .grid-cell').count(),600);
    assert.equal(await page.locator('tr[hidden] .grid-cell,[colspan] .grid-cell').count(),0);
    assert.equal(await page.locator('tbody td:first-child .grid-cell-reader').count(),100);
    assert.equal(await page.locator('td:has(input) .grid-cell-reader,td:has(button:not(.grid-cell-reader)) .grid-cell-reader').count(),0);
    await page.evaluate(()=>StudioGrid.refresh());
    await frame();
    assert.equal(await page.locator('.grid-cell .grid-cell,.grid-scroll .grid-scroll').count(),0);
    const first = page.locator('tbody tr:first-child .grid-cell-reader').first();
    assert((await first.getAttribute('aria-label')).includes(name));
    await first.focus();
    await page.keyboard.press('Enter');
    await page.locator('dialog[open]').waitFor();
    assert.equal(await page.locator('dialog p').textContent(),full);
    await page.keyboard.press('Escape');
    await page.locator('tbody tr:first-child .grid-cell-reader:focus').waitFor();
    await page.locator('tr[hidden]').evaluate(row=>row.hidden=false);
    await page.locator('tr:nth-last-child(2) .grid-cell').waitFor();
    assert.deepEqual(errors,[]);
    await page.close();
    return count;
}

(async()=>{
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true});
    try {
        const samples = [];
        for (const lang of ['en','ar']) for (const width of [1366,390]) samples.push(await check(browser,lang,width));
        assert(Math.max(...samples) < 15, 'Layout should not run once per grid cell');
    } finally { await browser.close(); }
})();
