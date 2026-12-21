// Native platform invoice forms, print and export. No server, database or live submission.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');
const origin = 'https://fixture.invalid';
const root = '/controlplane/invoices';
const assets = /^\/assets\/(?:(?:css|js)\/[a-z-]+\.(?:css|js)|fonts\/[a-zA-Z0-9_./-]+\.(?:woff2?|ttf))$/;
const fixture = (locale, state) => execFileSync('php',
    ['tests/standalone/PlatformBilling.php', locale, state], {encoding:'utf8'});

(async () => {
    assert(process.env.CHROMIUM);
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM, chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) {
            const page = await browser.newPage({offline:true, serviceWorkers:'block'});
            page.setDefaultTimeout(5000);
            const issues = [];
            page.on('pageerror', error => issues.push(error.message));
            const documents = Object.fromEntries(['list','partial','disputed','draft'].map(k => [k, fixture(locale,k)]));
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin === origin && route.request().method() === 'GET') {
                    if (url.pathname === root && documents[url.searchParams.get('state')]) {
                        return route.fulfill({contentType:'text/html', body:documents[url.searchParams.get('state')]});
                    }
                    if (assets.test(url.pathname) && !url.pathname.includes('..') && fs.existsSync('public' + url.pathname)) {
                        return route.fulfill({path:'public' + url.pathname});
                    }
                }
                issues.push(url.pathname);
                return route.abort();
            });
            const open = state => page.goto(origin + root + '?state=' + state);
            const widths = [320,390,800,1050,1051,1366];
            const fit = async () => {
                for (const width of widths) {
                    await page.setViewportSize({width, height:855});
                    for (const size of ['200%', '']) {
                        const layout = await page.evaluate(async size => {
                            document.documentElement.style.fontSize = size;
                            await document.fonts.ready;
                            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                            const box = document.querySelector('dialog[open]') || document.documentElement;
                            const width = box.clientWidth;
                            const outside = box.scrollWidth <= width + 1 ? [] : [...box.querySelectorAll('*')].filter(element => {
                                const rect = element.getBoundingClientRect();
                                return rect.width && !element.closest('.grid-scroll') && (rect.left < -1 || rect.right > innerWidth + 1);
                            }).map(element => element.localName + '.' + element.className + '/' + element.offsetWidth);
                            return [box.scrollWidth, width, ...outside.slice(0,15)];
                        },size);
                        assert(layout[0] <= layout[1] + 1, [locale,width,size,layout].join('/'));
                    }
                }
            };

            await open('list');
            await fit();
            await page.evaluate(() => {
                const create = URL.createObjectURL;
                URL.createObjectURL = blob => { window.download = blob.text(); return create.call(URL,blob); };
                HTMLAnchorElement.prototype.click = function () {
                    if (!this.href.startsWith('blob:')) throw Error('Unexpected link');
                };
            });
            await page.click('[data-billing-export]');
            const csv = await page.evaluate(() => window.download);
            assert(csv.includes("'=Demo") && csv.includes('""Clinic""'));
            assert(csv.includes('"ILS 100.00","ILS 60.00","ILS 40.00"'));
            assert(!/Read full|قراءة القيمة/.test(csv));
            await page.click('[data-native-create]');
            await page.fill('[data-line-field=quantity]','0');
            await page.fill('[data-line-field=unit_price]','100');
            const description = page.locator('[data-line-field=description]');
            assert.equal(await description.evaluate(input => input.checkValidity()),false);
            await page.fill('[data-line-field=description]','توثيق "فاتورة"');
            assert.equal(await description.evaluate(input => input.checkValidity()),true);
            await page.fill('[data-line-field=quantity]','٢');
            await page.fill('[data-line-field=unit_price]','٧٥٫٥٠');
            await page.fill('#taxPercentage','16');
            assert.equal(await page.innerText('#totalValue'),'USD 175.16');
            await page.click('[data-line-add]');
            assert(await page.locator('fieldset:last-child input:focus').count());
            await page.keyboard.press('Escape');
            await page.click('[data-native-confirm-discard]');
            await page.click('[data-native-create]');
            assert.equal(await page.locator('#lineItemsBody fieldset').count(),1);
            assert.equal(await page.innerText('#totalValue'),'USD 0.00');

            await open('partial');
            await fit();
            const amount = page.locator('#payment-amount');
            const review = page.locator('[data-billing-review=payment]');
            await page.click('[data-use-due]');
            assert.equal(await amount.inputValue(),'40.00');
            assert(await page.locator('#payment-method:focus').count());
            await page.selectOption('#payment-method','card');
            for (const bad of ['0','-2','٤٠٫٠١','3.111','5e-1']) {
                await amount.fill(bad);
                assert(await amount.evaluate(node => !node.checkValidity()), bad);
                assert(await page.locator('output').isHidden());
            }
            await amount.fill('١٠٫٥٠');
            await page.fill('#payment-reference','<partial> رقم 2');
            await review.press('Enter');
            await page.waitForSelector('#billing-confirm-title:focus');
            assert.equal(await page.innerText('[data-confirm-amount]'),'ILS 10.50');
            assert.equal(await page.innerText('[data-confirm-balance]'),'ILS 29.50');
            assert.equal(await page.innerText('[data-confirm-reference]'),'<partial> رقم 2');
            await fit();
            await page.keyboard.press('Escape');
            await page.waitForSelector('[data-billing-review=payment]:focus');
            assert.equal(await amount.inputValue(),'10.50');
            await page.locator('.platform-payment-list summary').click();
            await page.emulateMedia({media:'print'});
            const printed = await page.locator('body').innerText();
            for (const term of ['SAAS-2026-0042','ILS 60.00','ILS 40.00','ILS 100.00','Example-60','Example public note']) {
                assert(printed.includes(term), term);
            }
            assert(!printed.includes('Internal'));
            assert.equal(await page.locator('button:visible, input:visible, textarea:visible').count(),0);
            const pdf = await page.pdf({format:'A4',margin:{top:'12mm',right:'12mm',bottom:'12mm',left:'12mm'}});
            assert(pdf.byteLength>4000);
            if (process.env.DENTA_BILLING_PROOF) {
                fs.writeFileSync(process.env.DENTA_BILLING_PROOF + '/platform-' + locale + '.pdf',pdf,{flag:'wx'});
            }
            await page.emulateMedia({media:'screen'});
            await open('disputed');
            assert.equal(await review.count(),0);
            assert.equal(await page.locator('.platform-billing-warning').count(),1);
            await open('draft');
            await page.click('.platform-invoice-sidebar summary');
            await page.click('[data-billing-review=delete]');
            await page.fill('#invoiceDeleteConfirm','X');
            await page.click('[data-billing-proceed]');
            assert(await page.locator('#platform-billing-confirm').isVisible());
            await page.keyboard.press('Escape');
            await page.waitForSelector('[data-billing-review=delete]:focus');
            assert.deepEqual(issues,[]);
            await page.close();
        }
        console.log('Platform billing EN/AR checkout, review, keyboard return, print privacy, CSV and composition passed');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode=1; });
