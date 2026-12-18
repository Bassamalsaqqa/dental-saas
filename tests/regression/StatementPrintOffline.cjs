// From repo root with trusted NODE_PATH and CHROMIUM. No server or print dialog.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');
const origin = 'https://fixture.invalid';
const path = '/finance/statements';
const fixture = (locale, part) => execFileSync('php',
    ['tests/standalone/StatementPrint.php', locale, part], {encoding:'utf8'});
const assets = ['/assets/js/search-recovery.js', '/assets/css/studio-forms.css', '/assets/css/studio-money.css', '/assets/js/studio-patient-picker.js'];

(async () => {
    assert(process.env.CHROMIUM);
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM, chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) {
            const dir = locale === 'ar' ? 'rtl' : 'ltr';
            const screen = `<!doctype html><html lang="${locale}" dir="${dir}"><meta charset="utf-8">
                <body class="studio"><script src="/assets/js/search-recovery.js"></script>${fixture(locale,'screen')}</body></html>`;
            const csv = fixture(locale,'csv');
            const print = fixture(locale,'print');
            for (const width of [390,768,1280]) {
                const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:900}});
                page.setDefaultTimeout(4000);
                const errors = [];
                page.on('pageerror', e => errors.push(e.message));
                await page.route('**/*', route => {
                    const url = new URL(route.request().url());
                    if (url.origin === origin && route.request().method() === 'GET') {
                        if (assets.includes(url.pathname)) return route.fulfill({path:'public' + url.pathname});
                        if (url.pathname === path) return route.fulfill({contentType:'text/html',body:screen});
                        if (url.pathname === path + '/export') return route.fulfill({
                            contentType:'text/csv', headers:{'Content-Disposition':'attachment; filename=account-statement.csv'}, body:csv});
                        if (url.pathname === path + '/print') return route.fulfill({contentType:'text/html',body:print});
                    }
                    errors.push(url.pathname);
                    return route.abort();
                });
                const link = page.locator('a[href*="/statements/print?"]');
                const download = page.locator('a[href*="/statements/export?"]');
                await page.goto(origin + path);
                await page.selectOption('#statement-kind','patient');
                assert.equal(await link.count(),0);
                assert.equal(await download.count(),0);
                assert.equal(await page.locator('#statement-currency').count(),0);
                await page.goto(origin + path);
                const cells = () => page.locator('tbody tr').evaluateAll(rows =>
                    rows.map(row => Array.from(row.cells, cell => cell.textContent.trim())));
                const expected = await cells();
                assert.deepEqual(expected[0],['USD','15.00','-2.75','12.25']);
                assert.deepEqual(expected.map(row => row[0]),['USD','DOC-A','DOC-B','PAY-A']);
                const csvBox = await download.boundingBox();
                assert(csvBox && csvBox.x >= 0 && csvBox.x + csvBox.width <= width);
                const [file] = await Promise.all([page.waitForEvent('download'), download.press('Enter')]);
                assert.equal(new URL(file.url()).search, new URL(await link.evaluate(a => a.href)).search);
                const chunks = [];
                for await (const chunk of await file.createReadStream()) chunks.push(chunk);
                assert.equal(Buffer.concat(chunks).toString(),csv);
                await file.delete();
                const box = await link.boundingBox();
                assert(box && box.x >= 0 && box.x + box.width <= width);
                await link.press('Enter');
                await page.waitForURL('**/statements/print?*');
                assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams),{
                    kind:'provider', account:'42', q:'Test & تجربة', start_date:'2026-01-01', end_date:'2026-01-31', currency:'USD'});
                await page.emulateMedia({media:'print'});
                assert.equal(await page.locator('html').getAttribute('dir'),dir);
                assert.equal(await page.locator('html').getAttribute('lang'),locale);
                assert.deepEqual(await cells(),expected);
                assert.deepEqual(errors,[]);
                await page.close();
            }
        }
        console.log('Statement print and CSV passed EN/AR at 390, 768 and 1280');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
