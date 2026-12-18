// Synthetic edit page only. Return successful controls for a routed fixture POST.
const assert = require('node:assert/strict');

module.exports = async function serializeTreatment(page, locale, mode = 'billed') {
    const form = page.locator('#treatment-form');
    assert.equal(await page.locator('html').getAttribute('dir'),locale==='ar'?'rtl':'ltr');
    if (mode === 'drawer' || mode === 'picker') {
        const invoice = page.locator(mode === 'drawer' ? '#patientChargeDrawerForm' : 'form:has(.finance-charge-picker)');
        const line = amount => invoice.locator('[data-clinical-charge-line][data-amount="'+amount+'.00"]');
        if (mode === 'drawer') {
            await page.locator('#treatments-tab').click();
            const id = await line(30).getAttribute('value');
            await page.locator('[data-patient-charge-line-open][data-charge-line-id="'+id+'"]').click();
        } else {
            await line(30).check();
        }
        for (const amount of [4,6,7]) assert(await line(amount).isDisabled());
        const total = invoice.locator('[data-clinical-charge-total]');
        assert.equal(await total.textContent(),'USD 30.00');
        await line(100).check();
        assert.equal(await invoice.locator('[name="amount_original"]').inputValue(),'');
        assert(await invoice.locator(':invalid[data-clinical-charge-line]').count());
        await line(100).uncheck();
        await line(10).press('Space');
        assert.equal(await total.textContent(),'USD 40.00');
        return invoice.evaluate(form=>new URLSearchParams(new FormData(form)).toString());
    }
    if (mode === 'billed' || mode === 'history') {
        assert.equal(await form.locator('[name^="charge_"]').count(),0);
        if (mode === 'billed') await form.getByText('Synthetic charge',{exact:false}).waitFor();
    } else {
        const toggle = form.locator('[data-charge-toggle]');
        assert(await toggle.isChecked());
        if (mode !== 'unchanged') {
            await form.locator('[name="charge_unit_price"]').fill(({price:'60.00',floor:'1.00'})[mode] || '42.00');
        }
        if (mode === 'void') await toggle.press('Space');
    }
    await form.locator('#description').fill('Unrelated description '+locale);
    const usage = form.locator('#usageEnabled');
    await usage.press('Space');
    await form.locator('#usageSection').waitFor();
    await usage.press('Space');
    await form.locator('#usageSection').waitFor({state:'hidden'});
    assert(await page.evaluate(()=>document.body.scrollWidth<=innerWidth));
    return form.evaluate(form=>new URLSearchParams(new FormData(form)).toString());
};

// Optional safe-runner bridge. Never send fixture HTML or cookies to a server.
if (require.main === module) (async () => {
    const fs = require('node:fs');
    const path = require('node:path');
    const [locale, mode] = process.argv.slice(2);
    const [, scenario, width] = mode.split(':');
    const recovery = mode.startsWith('provider:') && require('./ProviderRecoveryBrowser.cjs');
    const cache = process.env.DENTA_CHARGE_BROWSER;
    const map = JSON.parse(fs.readFileSync(path.join(cache,'static-map.json')));
    const html = fs.readFileSync(0,'utf8');
    const browser = await require('playwright').chromium.launch({chromiumSandbox:true});
    try {
        const page = await browser.newPage({viewport:{width:recovery ? Number(width) : mode==='history'?820:locale==='ar'?390:1366,height:900},serviceWorkers:'block'});
        page.setDefaultTimeout(recovery ? 60000 : 5000);
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (route.request().isNavigationRequest()) return route.fulfill({contentType:'text/html',body:html});
            const asset = map[url.href];
            if (asset) return route.fulfill({path:path.join(cache,'static-cache',path.basename(asset))});
            if (/^\/assets\/[\w./-]+\.(css|js|woff2?|png|svg)$/.test(url.pathname)) {
                const file = path.join(process.cwd(),'public',url.pathname);
                if (fs.existsSync(file)) return route.fulfill({path:file});
            }
            return route.abort();
        });
        if (recovery) await recovery.install(page, scenario);
        await page.goto('http://127.0.0.1:57591/treatment/edit');
        process.stdout.write(recovery ? await recovery.serialize(page,locale,scenario) : await module.exports(page,locale,mode));
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
