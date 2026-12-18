// Synthetic chart views only. No listener, database or requests outside the fixture.
const {chromium} = require('playwright-core');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');

async function check(browser, locale, mode, width) {
    const html = execFileSync('php', ['tests/_support/fixtures/PatientWorkflowPresenter.php', locale, mode],
        {encoding:'utf8', maxBuffer:8*1024*1024});
    const origin = 'http://127.0.0.1:57526';
    const exam = mode === 'chart-exam';
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:840}});
    page.setDefaultTimeout(3000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (request.method() !== 'GET') errors.push(request.method());
        if (url.origin !== origin || request.method() !== 'GET') return route.abort();
        if (url.pathname === '/') return route.fulfill({contentType:'text/html;charset=utf-8', body:html});
        if (/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
        if (url.pathname + url.search === '/odontogram/101/data' + (exam ? '?examination_id=42' : '')) {
            return route.fulfill({json:{patient:{id:101}, examination_id:exam ? 42 : null,
                odontogram:[{tooth_number:9, condition_type:'healthy', inherited_from_baseline:true}]}});
        }
        return route.abort();
    });
    await page.goto(origin);
    assert.deepEqual(errors, []);
    const tooth = locale === 'ar' ? 'السن' : 'Tooth';
    const names = await page.locator('.tooth-hit[role=button][tabindex="0"]').evaluateAll(nodes =>
        nodes.map(n => [Number(n.parentElement.dataset.tooth), n.getAttribute('aria-label')]));
    assert.equal(names.length, 32);
    const labels = new Map(names);
    await page.locator('.chart-svg-scroll').focus();
    await page.keyboard.press('Tab');
    assert.equal(await page.locator('.tooth-hit:focus').count(), 1);
    for (let key=1; key<=32; key++) {
        // Check agreement with existing display notation only, never clinical correctness.
        const secondary = key + 10 + 2*Math.floor((key-1)/8);
        assert.ok(labels.get(key)?.startsWith(tooth+' '+key+' (FDI '+secondary+') · '), String(key));
    }
    const dialog = page.getByRole('dialog', {name:tooth+' 9',exact:true});
    const hit = page.locator('#tooth-9 .tooth-hit');
    const edit = page.locator('#teethTableBody button');
    for (const [trigger,key] of [[hit,'Enter'],[hit,'Space'],[edit,'Enter']]) {
        await trigger.focus();
        if (trigger === hit) assert.ok(await page.evaluate(label => tooltipEl.textContent.startsWith(label), tooth+" 9 (FDI 21) - "));
        await page.keyboard.press(key);
        await dialog.waitFor();
        await dialog.locator(':focus').waitFor();
        assert.equal(await dialog.locator('#toothNumber').inputValue(),'9');
        assert.equal(await dialog.locator('#condition_description').inputValue(),'');
        await dialog.locator('#condition_description').fill('discard');
        if (trigger === hit) await page.keyboard.press('Escape');
        else await dialog.locator('form button[onclick="closeToothModal()"]').press('Enter');
        await dialog.waitFor({state:'hidden'});
        await page.waitForFunction(node => document.activeElement === node, await trigger.elementHandle());
    }
    assert.equal(await page.locator('button[aria-describedby="chart-bulk-unavailable"]:disabled').count(),2);
    assert.ok(await page.locator('#batchApplyBtn').isDisabled());
    const toggle = page.locator('#batchModeToggleBtn');
    await toggle.press('Enter');
    await hit.press('Space');
    assert.ok(await dialog.isHidden());
    assert.ok(await page.locator('#batchApplyBtn').isEnabled());
    await toggle.press('Enter');
    assert.ok(await page.locator('#batchApplyBtn').isDisabled());
    assert.equal(await page.locator('button[aria-describedby="chart-bulk-unavailable"]:disabled').count(),2);
    for (const refresh of [false,true]) {
        if (refresh) await page.evaluate(() => refreshChart());
        assert.equal(await page.getByRole('button',{name:(await edit.innerText()).trim()+' '+tooth+' 9 (FDI 21)',exact:true}).count(),1);
    }
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale,mode,width,'passed');
}

(async()=>{
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['ar','en']) for (const mode of ['chart','chart-exam'])
            for (const width of [390,1366]) await check(browser,locale,mode,width);
    } finally { await browser.close(); }
})();
