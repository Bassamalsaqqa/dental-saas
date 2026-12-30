// Synthetic PHP views and intercepted local assets only.
const {chromium} = require('playwright-core');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const origin = 'http://127.0.0.1:57526';

async function check(browser, locale, width) {
    const render = (variant, grant='treatment-only') => execFileSync('php',
        ['tests/_support/fixtures/PatientWorkflowPresenter.php',locale,'drawer',grant,variant], {encoding:'utf8'});
    assert(!render('draft','none').includes('patientTreatmentDrawer'));
    const page = await browser.newPage({offline:true,serviceWorkers:'block',viewport:{width,height:840}});
    page.setDefaultTimeout(3000);
    const errors=[], queries=[];
    page.on('pageerror',error=>errors.push(error.message));
    let html;
    await page.route('**/*',route=>{
        const url = new URL(route.request().url());
        if(url.origin!==origin || route.request().method()!=='GET') return route.abort();
        if(url.pathname==='/') return route.fulfill({contentType:'text/html;charset=utf-8',body:html});
        if(/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
        if(url.pathname!=='/treatment/create' || url.searchParams.get('lookup')!=='stock') return route.abort();
        const q=url.searchParams.get('q'), second=url.searchParams.get('page')==='2';
        queries.push(q);
        if (q==='denied') return route.fulfill({status:403,json:{}});
        if (q==='retry' && queries.filter(value=>value===q).length===1) return route.fulfill({status:503,json:{}});
        if (q==='empty') return route.fulfill({json:{results:[]}});
        const count=second || q ? 1 : 5;
        return route.fulfill({json:{results:Array.from({length:count},(_,i)=>({
            id:second?6:i+1,text:(locale==='ar'?'علبة':'Box')+(i+1),price:'2.50'
        })),pagination:{more:count===5}}});
    });
    const load=async (variant,grant='treatment-only')=>{
        html=render(variant,grant);
        await page.goto(origin);
        assert.deepEqual(errors,[]);
        assert.equal(await page.inputValue('#patientTreatmentDrawerForm [name=patient_id]'),'101');
    };
    const open=async index=>{
        await page.locator('#treatments-content').evaluate(el=>el.classList.remove('hidden'));
        const trigger=page.locator('[data-app-drawer-open=patientTreatmentDrawer]').nth(index);
        await trigger.click();
        await page.waitForSelector('#patientTreatmentDrawer.is-settled');
        assert.equal(await page.getAttribute('#patientTreatmentDrawer','dir'),locale==='ar'?'rtl':'ltr');
        return trigger;
    };
    for (const variant of ['wrong','other','blank']) {
        await load(variant);
        assert.equal(await page.inputValue('[name=description]'),'');
        assert.equal(await page.inputValue('#usage-item-0'),'');
        assert.equal(await page.inputValue('[name=treating_user_id]'),'');
        assert(!await page.isChecked('[data-charge-toggle]'));
    }
    const trigger=await open(0);
    assert.equal(queries.length,0);
    assert.equal(await trigger.evaluate(el=>!!el.closest('[inert]')),true,'Background controls must be inert');
    assert.equal(await page.evaluate(()=>!!document.activeElement.closest('#patientTreatmentDrawer')),true);
    // Escape from a nested review must leave the underlying drawer and its draft alone.
    await page.evaluate(()=>{
        const dialog=document.createElement('dialog');
        const button=document.createElement('button');
        button.textContent='Review';
        dialog.append(button);
        document.body.append(dialog);
        dialog.showModal();
    });
    await page.keyboard.press('Escape');
    await page.locator('dialog').last().waitFor({state:'hidden'});
    assert(await page.isVisible('#patientTreatmentDrawer.is-open'));

    await page.locator('[data-usage-toggle]').press('Space');
    const item=page.locator('#usage-item-0-search');
    await item.focus();
    await page.waitForSelector('#usage-item-0-options [role=option]:nth-child(5)');
    await item.press('Escape');
    assert(await page.isVisible('#patientTreatmentDrawer.is-open'));
    await item.press('Escape');
    await page.waitForSelector('#patientTreatmentDrawer.hidden',{state:'attached'});
    assert(await trigger.evaluate(el=>el===document.activeElement && !el.closest('[inert]')));
    assert.equal(await page.evaluate(()=>document.documentElement.classList.contains('app-drawer-lock')),false);
    await page.evaluate(()=>{
        // A canceled opening must leave no queued callbacks that steal focus.
        const opener=document.querySelector('[data-app-drawer-open="patientTreatmentDrawer"]');
        window.AppDrawer.open('patientTreatmentDrawer',opener);
        window.AppDrawer.open('patientTreatmentDrawer',opener);
        window.AppDrawer.closeTop();
    });
    await page.waitForSelector('#patientTreatmentDrawer.hidden',{state:'attached'});
    assert(await trigger.evaluate(el=>el===document.activeElement && !el.closest('[inert]')));

    assert.equal(await page.locator('[data-usage-grand-total]').count(),0);
    await load('blank','treatment-with-stock');
    await open(1);
    await page.locator('[data-usage-toggle]').press('Space');
    await item.click();
    await page.waitForSelector('#usage-item-0-options [role=option]:nth-child(5)');
    await Promise.all([page.waitForResponse(r=>r.url().includes('page=2')),item.press('PageDown')]);
    await page.waitForSelector('#usage-item-0-options [role=option]:only-child');
    await item.press('ArrowDown');
    await item.press('Enter');
    assert.equal(await page.inputValue('#usage-item-0'),'6');
    await page.fill('.quantity-input','3');
    assert.equal(await page.textContent('[data-usage-grand-total]'),'7.50');
    await page.click('[data-add-usage-item]');
    const extra=page.locator('#usage-item-1-search');
    const term=locale==='ar'?'علبة':'Box';
    await Promise.all([page.waitForResponse(r=>new URL(r.url()).searchParams.get('q')===term),extra.fill(term)]);
    await page.waitForSelector('#usage-item-1-options [role=option]:only-child');
    await extra.press('ArrowDown');
    await extra.press('Enter');
    await page.fill('[name="usage_items[1][quantity]"]','2');
    assert.equal(await page.textContent('[data-usage-grand-total]'),'12.50');
    await page.locator('[data-remove-usage]').first().click();
    await page.locator('[data-remove-usage]').click();
    assert.equal(await page.textContent('[data-usage-grand-total]'),'0.00');
    const reset=()=>page.locator('#patientTreatmentDrawerForm').evaluate(form=>form.reset());
    await reset();
    assert(!await page.isVisible('[data-usage-section]'));
    await load('off');
    assert(!await page.isChecked('[data-usage-toggle]'));
    await load('draft','treatment-with-stock');
    await open(0);
    assert.equal(await page.inputValue('[name=description]'),'Test <draft>');
    assert.equal(await page.inputValue('[name=treating_user_id]'),'8');
    assert.equal(await page.inputValue('[name=charge_provider_name_snapshot]'),'Guest');
    assert.equal(await page.inputValue('[name=usage_date]'),'2026-12-01');
    assert.equal(await page.inputValue('#usage-item-0'),'5');
    assert.equal(await page.inputValue('#usage-item-1'),'');
    assert.equal(await extra.getAttribute('aria-describedby'),'usage-unavailable-1');
    assert.equal(await page.textContent('[data-usage-grand-total]'),'7.50');
    assert(await extra.evaluate(el=>{
        const bounds=el.getBoundingClientRect();
        return bounds.left>=0 && bounds.right<=innerWidth;
    }));
    const panel=page.locator('.usage-item').nth(1).locator('.studio-combobox-panel');
    for (const term of ['empty','denied','retry']) {
        await Promise.all([page.waitForResponse(r=>new URL(r.url()).searchParams.get('q')===term),extra.fill(term)]);
        if (term==='empty') await panel.getByText(await page.getAttribute('#usage-item-1','data-search-empty')).waitFor();
        if (term==='denied') {
            await panel.getByText(locale==='ar'?/صلاحية/:/denied/).waitFor();
            assert.equal(await panel.locator('button:visible').count(),0);
        }
    }
    await panel.locator('button:visible').click();
    await page.waitForSelector('#usage-item-1-options [role=option]:only-child');
    await extra.press('ArrowDown');
    await extra.press('Enter');
    assert.equal(await extra.getAttribute('aria-describedby'),null);
    assert.equal(await page.textContent('[data-usage-grand-total]'),'17.50');
    await page.selectOption('[data-charge-provider-type]','none');
    assert(await page.isDisabled('[name=charge_provider_name_snapshot]'));
    await reset();
    assert.equal(await page.inputValue('[name=charge_provider_name_snapshot]'),'Guest');
    html=render('missing');
    await page.goto(origin);
    const opener=await open(0);
    const drawer=page.locator('#patientTreatmentDrawer');
    assert.equal(await drawer.locator('form').count(),0);
    assert.equal(await drawer.locator('fieldset:disabled [name=description]').inputValue(),'Test <draft>');
    for (const key of ['Shift+Tab','Tab','Tab','Shift+Tab']) {
        await drawer.locator(':focus:not(:disabled)').waitFor();
        await page.keyboard.press(key);
    }
    await drawer.locator(':focus:not(:disabled)').waitFor();
    await page.keyboard.press('Escape');
    await drawer.waitFor({state:'hidden'});
    assert(await opener.evaluate(button=>document.activeElement===button));
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS',locale,width);
}
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for(const locale of ['en','ar']) for(const width of [320,390,768,1366]) await check(browser,locale,width);
    } finally {await browser.close();}
})();
