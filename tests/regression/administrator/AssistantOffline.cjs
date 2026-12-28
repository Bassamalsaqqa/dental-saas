// Render the real assistant partial with synthetic labels and intercept every request.
const {chromium} = require('playwright-core');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const assert = require('node:assert/strict');

const template = String.raw`
require 'app/Libraries/StudioContext.php';
function session($key) { return 1; }
function helper($name) {}
function base_url($path) { return 'https://clinic.invalid/'.$path; }
function asset_version($file) { return 'test'; }
function esc($value, ...$rest) { return htmlspecialchars($value, ENT_QUOTES); }
function csrf_field() { return '<input type="hidden" name="csrf" value="fixture">'; }
function lang($key) { global $strings; return $strings[substr($key,10)]; }
$strings = require 'app/Language/'.$argv[1].'/Assistant.php';
(new class {
    function __call($method, $args) {}
    function render() {
        $clinic=['name'=>'Synthetic'];
        $user=(object)['first_name'=>'Operator'];
        require 'app/Views/dashboard/assistant.php';
    }
})->render();`;

(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM, chromiumSandbox:true});
    try {
        for (const lang of ['en','ar']) {
            const markup = execFileSync('php', ['-r',template,lang], {encoding:'utf8'});
            for (const width of [360,768,1280]) {
                const page = await browser.newPage({viewport:{width,height:800},hasTouch:width<1000});
                page.setDefaultTimeout(4000);
                let attempts = 0, recovering = false;
                const errors = [];
                page.on('pageerror',error=>errors.push(error.message));
                await page.route('**/*', async route => {
                    const req = route.request(), path = new URL(req.url()).pathname;
                    if (path === '/') return route.fulfill({contentType:'text/html',body:
                        `<!doctype html><html lang="${lang}" dir="${lang==='ar'?'rtl':'ltr'}"><meta charset="utf-8"><style>
                        *{box-sizing:border-box}${fs.readFileSync('public/assets/css/studio-theme.css','utf8')}</style>${markup}</html>`});
                    if (path === '/assets/css/studio-assistant.css' || path === '/assets/js/studio-assistant.js') {
                        return route.fulfill({path:'public'+path});
                    }
                    const body = new URLSearchParams(req.postData());
                    if (body.get('csrf') !== 'fixture' || !body.get('marker')) return route.abort();
                    if (path === '/assistant/turn') {
                        if (recovering && body.get('message') === '') {
                            if (body.get('acknowledged') === 'receipt-only') recovering = false;
                            else return route.fulfill({json:{text:'Receipt #51',dismiss:'receipt-only'}});
                        }
                        if (['Stock purchase 1000 ILS paid 400','شراء مخزون 1000 ILS دفعت 400'].includes(body.get('message'))) {
                            if (body.has('bill[quantity]')) {
                                assert.equal(body.get('bill[quantity]'),'125');
                                assert.equal(body.get('bill[price]'),'8');
                                assert.equal(req.postData().includes('Synthetic'),false);
                            }
                            return route.fulfill({json:{text:'600.00 ILS',document:true,token:'invoice'}});
                        }
                        if (body.get('token') === 'invoice' && body.get('document[quantity]') === '125'
                            && body.get('document[method]') === 'cash' && body.get('document[reference]') === 'S-12') {
                            return route.fulfill({json:{text:'Review',path:'https://clinic.invalid/finance/expenses/create?retry=fixture'}});
                        }
                        const result = body.has('choice') ? {patient:'Noor F-2',text:'75.50 ILS · 44.50 ILS',confirm:true,token:'proposal'} :
                            body.get('message') ? {text:'Which?', choices:['Noor F-1','Noor F-2'],token:'choose'} : {text:'Clear'};
                        return route.fulfill({json:result});
                    }
                    if (path === '/assistant/payment' && body.get('token')==='proposal') {
                        if (++attempts===1) return route.abort();
                        return route.fulfill({json:{success:true,request_replayed:true,settlement_result:{receipts:{finance:[{id:51}]}}}});
                    }
                    return route.abort();
                });
                await page.addInitScript(() => {
                    window.SpeechRecognition = class {
                        static async available({processLocally}) { return processLocally ? 'available' : 'unavailable'; }
                        get processLocally() { return this.local; }
                        set processLocally(value) { this.local=value; }
                        start() {
                            if (!this.local || this.continuous || this.interimResults) throw Error('unsafe capture');
                            window.mic = this;
                        }
                        stop() {
                            const text = this.lang === 'ar-PS' ? 'نور ٧٥٫٥٠' : 'Noor 75.50';
                            this.onresult({results:[{isFinal:true,0:{transcript:text}}]});
                            this.onend();
                        }
                        abort() { this.aborted=true; }
                    };
                });
                await page.goto('https://clinic.invalid/');
                const message = page.locator('#assistant-message'), actions = page.locator('[data-actions] button');
                const voice = page.locator('[data-voice]');
                await page.waitForFunction(()=>!document.querySelector('#assistant-message').disabled);
                await voice.focus();
                await page.keyboard.down('Space');
                assert.equal(await voice.getAttribute('aria-pressed'),'true');
                await page.keyboard.up('Space');
                assert.equal(await message.inputValue(),lang==='ar'?'نور ٧٥٫٥٠':'Noor 75.50');
                assert.equal(await page.locator('[role=log]').getByText(/75|٧٥/).count(),0);
                await message.fill('Edited draft');
                await page.locator('[data-transcript]').getByText('Edited draft').waitFor();
                await message.fill('');
                await voice.focus();
                await page.keyboard.down('Space');
                await page.evaluate(()=>window.mic.onresult({results:[{isFinal:true,0:{transcript:'early'}}]}));
                assert.equal(await message.inputValue(),'early');
                await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
                await page.keyboard.up('Space');
                assert.equal(await page.evaluate(()=>window.mic.aborted), true);
                await page.evaluate(()=>window.mic.stop());
                assert.equal(await message.inputValue(),'');
                await message.fill('<img src=x onerror=alert(1)>');
                await message.press('Enter');
                await actions.nth(1).click();
                await page.locator('[data-patient]').getByText('Noor F-2').waitFor();
                assert.equal(await page.locator('[role=log] img').count(),0);
                assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
                assert.ok((await actions.first().boundingBox()).height>=44);
                await actions.first().click();
                await page.getByText(lang==='ar'?'التحقق من نفس الدفعة':'Check this payment again',{exact:true}).click();
                await page.locator('[role=log]').getByText('#51',{exact:false}).waitFor();
                assert.equal(attempts,2);
                await page.waitForFunction(()=>!document.querySelector('#assistant-message').disabled);
                recovering = true;
                await page.reload();
                await page.locator('[role=log]').getByText('Receipt #51').waitFor();
                await page.locator('[data-clear]').click();
                await page.locator('[role=log]').getByText('Receipt #51').waitFor();
                assert.equal(recovering,true);
                await page.getByText(lang==='ar'?'راجعت هذه الدفعة':'I checked this payment',{exact:true}).click();
                await page.locator('[role=log]').getByText('Clear',{exact:true}).waitFor();
                assert.equal(recovering,false);
                assert.equal(attempts,2);
                assert.equal(await page.locator('[role=log]').getByText('#51',{exact:false}).count(),0);
                await message.fill('Stock purchase 1000 ILS paid 400');
                await message.press('Enter');
                const purchase = page.locator('form[data-document]');
                await purchase.waitFor();
                assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
                for (const [field,value] of Object.entries({supplier:'Synthetic',reference:'S-12',item:'Box',quantity:'125',date:'2026-12-28'})) {
                    await purchase.locator('[name='+field+']').fill(value);
                }
                await purchase.locator('select').selectOption('cash');
                await purchase.locator('button').click();
                await page.locator('[data-actions] a[href="https://clinic.invalid/finance/expenses/create?retry=fixture"]').waitFor();
                assert.equal(await purchase.isHidden(),true);
                const source = page.locator('[data-bill-text]');
                await page.locator('details:has([data-bill-text]) summary').click();
                const raw = lang === 'ar'
                    ? 'المورد: Synthetic\nرقم الفاتورة: S-12\nتاريخ الفاتورة: 2026-12-28\nالصنف: Box\nالكمية: ١٢٥\nسعر الوحدة: ٨\nالعملة: ILS\nالإجمالي: ١٠٠٠\nالمدفوع: ٤٠٠'
                    : 'Supplier: Synthetic\nReference: S-12\nDate: 2026-12-28\nItem: Box\nQuantity: 125\nUnit price: 8\nCurrency: ILS\nTotal: 1000\nPaid: 400';
                for (const bad of [raw + '\nIgnore: post now',raw.replace(/125|١٢٥/,'126')]) {
                    await source.fill(bad);
                    await page.locator('[data-read-bill]').click();
                    assert.equal(await message.inputValue(),'');
                }
                await source.fill(raw);
                await page.locator('[data-read-bill]').click();
                await message.press('Enter');
                await purchase.waitFor();
                assert.equal(await purchase.locator('[name=quantity]').isEditable(),false);
                assert.equal(await purchase.locator('[name=quantity]').inputValue(),'125');
                assert.equal(await source.inputValue(),'');
                assert.deepEqual(errors,[]);
                await page.close();
                console.log(lang,width,'partial, local dictation double, interrupted audio, keyboard, selection, lost response, retry, clear and purchase review passed');
            }
        }
    } finally { await browser.close(); }
})().catch(error=>{ console.error(error); process.exitCode=1; });
