// Sandboxed Chromium. Intercept every request, including the synthetic supplier POST.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');

async function check(browser, locale, surface, width, scenario = '') {
    const noJS = scenario === 'no-js';
    const page = await browser.newPage({offline: true, serviceWorkers: 'block', javaScriptEnabled: !noJS,
        viewport: {width, height: 800}});
    const html = execFileSync('php', ['tests/standalone/InventorySupplierPicker.php', '--render', locale, surface, scenario]);
    const errors = [], requests = [];
    const origin = 'https://inventory.invalid';
    const newSupplier = {id: 33, name: 'Clinic <Tools> & أدوات'};
    page.setDefaultTimeout(5000);
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin === origin && request.method() === 'GET') {
            if (url.pathname === '/inventory') return route.fulfill({contentType: 'text/html', body: html});
            if (/^\/assets\/(js|css)\/studio[\w-]*\.(js|css)$/.test(url.pathname)) {
                return route.fulfill({path: 'public' + url.pathname});
            }
        }
        if (url.href === origin + '/inventory/suppliers/quick-create' && request.method() === 'POST') {
            requests.push(request.postData());
            return requests.length === 1
                ? route.fulfill({status: 400, json: {success: false, message: 'Check name', csrf_token: 'updated'}})
                : route.fulfill({json: {success: true, supplier: newSupplier}});
        }
        errors.push(request.method() + ' ' + request.url());
        return route.abort();
    });
    await page.goto(origin + '/inventory');
    const search = page.locator('#supplier_id-search');
    const manual = page.locator('#supplier');
    const trigger = page.locator('[data-dialog="item-supplier-dialog"]');
    const open = page.locator('[data-native-create="inventory-create-dialog"]');
    const values = () => page.locator('#supplier_id').evaluate(select => {
        const data = new FormData(select.form);
        return [data.getAll('supplier_id'), data.get('supplier')];
    });
    if (noJS) {
        assert.equal(await trigger.isVisible(), false);
        await page.selectOption('#supplier_id', '22');
        await manual.fill('Fallback');
        assert.deepEqual(await values(), [['22'], 'Fallback']);
    } else if (scenario === 'retry') {
        await page.locator('a[href="#supplier_id-search"]').click();
        assert.equal(await search.evaluate(el => el === document.activeElement), true);
        assert.equal(await search.getAttribute('aria-invalid'), 'true');
        assert.deepEqual(await values(), [['22'], 'A & B "local"']);
    } else {
        if (surface === 'dialog') await open.click();
        const original = await values();
        const terms = () => page.locator('#supplier_id').evaluate(select => new FormData(select.form).get('purchasing_link_id'));
        if (scenario === 'retired') assert.deepEqual(original, [['88'], 'Earlier & <Co>']);
        if (scenario === 'bound') assert.equal(await terms(), '97');
        await search.click();
        const options = page.locator('#supplier_id-options [role=option]');
        assert.deepEqual(await options.allTextContents(), ['Alpha & <Co>', 'مُوَرِّد الأسنان']);
        const panel = page.locator('.studio-combobox-panel');
        const box = await panel.boundingBox();
        assert.ok(box && box.width && box.height && box.x >= -1 && box.x + box.width <= width + 1);
        assert.equal(await panel.getAttribute('dir'), locale === 'ar' ? 'rtl' : 'ltr');
        await search.fill('Missing');
        assert.equal(await options.count(), 0);
        assert.ok(await panel.locator('[role=status]').innerText());
        await search.press('Escape');
        assert.deepEqual(await values(), original);
        if (surface === 'dialog') assert.equal(await page.locator('#inventory-create-dialog').isVisible(), true);
        await search.fill('اسنان');
        await search.press('ArrowDown');
        await search.press('Enter');
        assert.deepEqual(await values(), [['22'], 'مُوَرِّد الأسنان']);
        if (scenario === 'bound') {
            assert.equal(await terms(), null);
            assert.equal(await page.locator('#supplier_sku').isVisible(), false);
        }
        await manual.fill('Retain & edit');
        await search.fill('Alpha');
        await search.press('Tab');
        assert.deepEqual(await values(), [['22'], 'Retain & edit']);
        await trigger.click();
        await page.click('[data-item-supplier-cancel]');
        assert.equal(requests.length, 0);
        assert.deepEqual(await values(), [['22'], 'Retain & edit']);
        await trigger.click();
        await page.fill('#quick-supplier-name', newSupplier.name);
        const save = page.locator('#item-supplier-form [type=submit]');
        await save.click();
        await page.locator('#item-supplier-feedback').waitFor({state: 'visible'});
        assert.deepEqual(await values(), [['22'], 'Retain & edit']);
        await save.click();
        await page.locator('#item-supplier-success').waitFor({state: 'visible'});
        assert.equal(requests.length, 2);
        assert.match(requests[1], /updated/);
        assert.deepEqual(await values(), [['33'], newSupplier.name]);
        assert.equal(await search.inputValue(), newSupplier.name);
        await page.click('.studio-combobox .patient-picker-clear');
        assert.deepEqual(await values(), [[''], newSupplier.name]);
        await search.fill('tools');
        assert.deepEqual(await options.allTextContents(), [newSupplier.name]);
        await options.first().click();
        assert.deepEqual(await values(), [['33'], newSupplier.name]);
        if (surface === 'dialog') {
            await page.click('#inventory-create-dialog [data-native-close]');
            await page.click('[data-native-confirm-discard]');
            await open.click();
        } else {
            await manual.evaluate(input => input.form.reset());
        }
        await page.waitForFunction(() => document.querySelector('#supplier_id-search').value ===
            (document.querySelector('#supplier_id').value ? document.querySelector('#supplier_id').selectedOptions[0].textContent.trim() : ''));
        if (scenario === 'bound') assert.equal(await terms(), '97');
        assert.deepEqual(await values(), original);
    }
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale, surface, width, scenario || 'new', 'passed');
}

(async () => {
    const browser = await chromium.launch({chromiumSandbox: true, executablePath: process.env.CHROMIUM});
    try {
        for (const locale of ['en', 'ar']) {
            await check(browser, locale, 'create', 1280);
            await check(browser, locale, 'edit', 768, 'retired');
            await check(browser, locale, 'edit', 390, 'bound');
            await check(browser, locale, 'dialog', 320);
            await check(browser, locale, 'dialog', 390, 'retry');
            await check(browser, locale, 'create', 390, 'no-js');
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
