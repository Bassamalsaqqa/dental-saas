const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');

(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM, chromiumSandbox:true});
    try {
        for (const language of ['ar','en']) for (const width of [390,1366]) {
            const page = await browser.newPage({viewport:{width,height:844}, serviceWorkers:'block'});
            page.setDefaultTimeout(4000);
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            const source = execFileSync('php',['tests/standalone/ContractSigningView.php','--render',language]);
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== 'https://fixture.invalid' || route.request().method() !== 'GET') return route.abort();
                if (url.pathname === '/') return route.fulfill({contentType:'text/html;charset=utf-8',
                    body:'<html lang="'+language+'" dir="'+(language === 'ar' ? 'rtl' : 'ltr')+'"><head><meta name="viewport" content="width=device-width"></head><body>'+source+'</body></html>'});
                if (/^\/assets\/css\/studio-[a-z-]+\.css$/.test(url.pathname)) {
                    return route.fulfill({contentType:'text/css',body:readFileSync('public'+url.pathname)});
                }
                return route.abort();
            });
            await page.goto('https://fixture.invalid/');
            await page.evaluate(() => {
                window.accepted = [];
                document.querySelector('#signatureForm').addEventListener('submit', event => {
                    if (!event.defaultPrevented) window.accepted.push(new FormData(event.target).get('signature_data'));
                    event.preventDefault();
                });
            });
            const canvas = page.locator('#signatureCanvas'), submit = page.locator('#signatureForm [type=submit]');
            const draw = async () => {
                await canvas.scrollIntoViewIfNeeded();
                const {x,y,width,height} = await canvas.boundingBox();
                await page.mouse.move(x + width*.1, y + height*.5);
                await page.mouse.down();
                await page.mouse.move(x + width*.7, y + height*.75, {steps:8});
                await page.mouse.up();
            };
            const empty = [];
            for (const cleared of [false,true]) {
                if (cleared) { await draw(); await page.locator('#clearSignatureBtn').click(); }
                empty.push(await canvas.evaluate(el => el.toDataURL()));
                await submit.focus();
                await submit.press('Enter');
                assert(await page.locator('#signatureError').evaluate(el => el.textContent && el.textContent === el.dataset.required));
                assert(await canvas.evaluate(el => el === document.activeElement));
                assert.equal(await page.locator('#signatureData').inputValue(), '');
                assert.deepEqual(await page.evaluate(() => window.accepted), []);
            }
            await draw();
            await submit.click();
            const accepted = await page.evaluate(() => window.accepted);
            assert.equal(accepted.length, 1);
            assert.deepEqual(errors, []);
            execFileSync('php',['tests/standalone/ContractSigningInk.php','--canvas'],{input:JSON.stringify([...empty,...accepted])});
            console.log('PASS staff signature and server PNG check',language,width);
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode=1; });
