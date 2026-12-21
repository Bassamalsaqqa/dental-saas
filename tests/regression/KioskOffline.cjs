// Actual PHP views and browser code. Synthetic readback only, without any external or signing endpoint.
const {strict: assert} = require('node:assert');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');

async function render(browser, locale, stage, width = 390, blockScript = false) {
    const html = execFileSync('php', ['tests/standalone/KioskScreen.php', locale, stage], {encoding:'utf8'});
    assert.doesNotMatch(html, /Fatal error:|Warning:|Kiosk\.\w+|Studio\.\w+|UI\.\w+/);
    const page = await browser.newPage({viewport:{width, height:844}, offline:true, serviceWorkers:'block'});
    page.setDefaultTimeout(3000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (blockScript && url.pathname.endsWith('/studio-kiosk-access.js')) return route.abort();
        if (url.origin === 'https://fixture.invalid' && /^\/assets\/(css|js)\/studio[-\w]+\.(css|js)$/.test(url.pathname)) {
            return route.fulfill({path:'public' + url.pathname});
        }
        if (route.request().method() !== 'GET') errors.push('Unexpected submission');
        return route.abort();
    });
    if (stage === 'review') await page.clock.install();
    await page.setContent(html);
    await page.evaluate(() => {
        window.requests = [];
        window.fetch = (_, options) => {
            const data = options.body;
            window.requests.push({clinic:data.get('activity_key'), id:data.get('patient_id'),
                plan:data.get('contract_id'), revision:data.get('revision'), ink:data.get('signature_data')?.startsWith('data:image/png;base64,')});
            return new Promise((resolve,reject) => {
                window.finish = result => result === null ? reject(new Error('offline')) : resolve({ok:true,status:200,json:async()=>result});
            });
        };
        document.addEventListener('submit', e => { if (e.target.method !== 'dialog') e.preventDefault(); });
    });
    assert.equal(await page.evaluate(() => document.dir), locale === 'ar' ? 'rtl' : 'ltr');
    if (!blockScript) {
        assert.equal(await page.locator('#kioskPrivacyFallback').isVisible(),false);
        assert.equal(await page.locator('a[href$="/reset"]:visible').count(), ['unlock','phone'].includes(stage) ? 0 : 1);
    }
    assert.equal(await page.locator('#kioskContractForm').count(), stage === 'review' ? 1 : 0);
    return {page, done:async () => {
        assert.deepEqual(errors, []);
        await page.close();
    }};
}

async function checkScreens(browser, lang) {
    for (const stage of ['unlock','phone','choose','selected','review','nodraft','confirmed']) {
        const {page, done} = await render(browser, lang, stage);
        if (stage === 'phone') {
            assert.equal(await page.locator('#kioskLookupForm button[type=submit]').evaluate(el => el.getBoundingClientRect().bottom <= innerHeight),true);
            for (const key of ['0','1','0','back','2']) await page.locator('[data-key="' + key + '"]').click();
            assert.equal(await page.locator('#kioskPhoneInput').inputValue(), '012');
        }
        if (stage === 'choose') {
            assert.equal(await page.locator('#kioskPatientSelect').inputValue(),'');
            assert.equal(await page.locator('#kioskDetailsForm').count(),0);
        }
        if (stage === 'confirmed') {
            assert.match(await page.locator('h1').innerText(), lang === 'ar' ? /تأكيد/ : /confirmed/);
            assert.match(await page.locator('main').innerText(), lang === 'ar' ? /موظف الاستقبال/ : /reception/);
        }
        if (stage === 'review') {
            assert.equal(await page.evaluate(() => document.activeElement.id), 'kioskContractTitle');
            assert.match(await page.locator('dialog').innerText(), /<safe> & visible/);
            assert.equal(await page.locator('dialog safe').count(),0);
            assert.equal(await page.locator('#kioskContractForm [name=revision]').inputValue(),'test-revision');
        }
        for (const width of [320,390,768,1366]) {
            await page.setViewportSize({width,height:844});
            for (const size of ['100%', '200%']) {
                const problems = await page.evaluate(size => {
                    document.documentElement.style.fontSize = size;
                    return [...document.querySelectorAll('html,dialog[open],button,input,select,a,summary')].filter(el =>
                        el.getClientRects().length && (el.scrollWidth > el.clientWidth + 2 || el.getBoundingClientRect().right > innerWidth + 1
                        || el.getBoundingClientRect().left < -1)).map(el => el.id || el.tagName);
                },size);
                assert.deepEqual(problems, [], [lang,stage,width,size].join(' '));
            }
        }
        if (stage === 'review') {
            const reset = page.waitForRequest('**/check-in/reset');
            await page.clock.fastForward(91000);
            assert.equal((await reset).method(),'GET');
        }
        await done();
    }
}

async function checkSaves(browser, lang, reply, signing) {
    const {page,done} = await render(browser, lang, signing ? 'review' : 'selected');
    if (signing) {
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => document.activeElement.id === 'kiosk-open-review');
        assert.equal(await page.evaluate(() => document.activeElement.id),'kiosk-open-review');
        await page.keyboard.press('Enter');
        await page.locator('#kioskSignerName').fill('Synthetic');
        await page.locator('#kioskSignatureCanvas').evaluate(el => el.getContext('2d').fillRect(1,1,4,4));
    } else {
        await page.locator('summary').press('Enter');
        await page.locator('#kioskPhoneUpdate').fill('٠١٢٣٤٥٦٧');
    }
    const form = page.locator(signing ? '#kioskContractForm' : '#kioskDetailsForm');
    await form.evaluate(el => { el.requestSubmit(); el.requestSubmit(); });
    assert.equal(await form.getAttribute('aria-busy'), 'true');
    assert.equal(await form.locator('[type=submit]').isDisabled(), true);
    const calls = await page.evaluate(() => window.requests);
    assert.equal(calls.length,1);
    assert.equal(calls[0].id,'7');
    assert.equal(calls[0].clinic,'test-key');
    if (signing) {
        assert.equal(calls[0].plan,'317');
        assert.equal(calls[0].revision,'test-revision');
        assert.ok(calls[0].ink);
    }
    if (reply?.recovery === 'reset') {
        const reset = page.waitForRequest('**/check-in/reset');
        await page.evaluate(result=>window.finish(result),reply);
        assert.equal((await reset).method(),'GET');
        assert.equal(await page.locator('#kioskSessionRoot').isVisible(),false);
        assert.equal(await page.locator('dialog').isVisible(),false);
        await done();
        return;
    }
    await page.evaluate(result=>window.finish(result),reply);
    await page.waitForFunction(()=>!document.querySelector('form[aria-busy=true]'));
    if (reply?.success === false && reply.recovery === 'review') {
        assert.equal(await page.locator('#kioskContractModal').count(),0);
        assert.equal(await page.locator('#kioskPlanChanged').innerText(),reply.message);
        assert.equal(await page.evaluate(()=>document.activeElement.id),'kioskPlanChanged');
        const reload = page.locator('#kiosk-open-review');
        assert.equal(await reload.getAttribute('type'),'submit');
        await page.evaluate(()=>{
            document.addEventListener('submit', e => {
                window.lookup = {url:e.target.action, data:Object.fromEntries(new FormData(e.target))};
            });
        });
        await reload.click();
        const lookup = await page.evaluate(()=>window.lookup);
        assert.equal(lookup.url, 'https://fixture.invalid/kiosk/synthetic/lookup');
        assert.deepEqual(lookup.data,{synthetic:'fixture',activity_key:'test-key',patient_id:'7',step:'review'});
        assert.equal(await page.evaluate(()=>window.requests.length),1);
        const fresh = execFileSync('php', ['tests/standalone/KioskScreen.php', lang, 'review'],{encoding:'utf8'})
            .replace('test-revision','latest-version').replace('115.25','178.15');
        await page.setContent(fresh);
        assert.equal(await page.locator('#kioskContractForm [name=revision]').inputValue(),'latest-version');
        assert.equal(await page.locator('#kioskSignatureData').inputValue(),'');
        assert.equal(await page.locator('#kioskSignerName').inputValue(),'');
        assert.match(await page.locator('dialog').innerText(),/178\.15/);
        assert.equal(await page.locator('canvas').evaluate(el => el.getContext('2d').getImageData(0,0,300,160).data.some(Boolean)),false);
    } else if (reply?.success === false && reply.recovery === 'correct') {
        assert.equal(await form.locator('[type=submit]').isEnabled(),true);
        assert.equal(await form.locator('[role=status]').innerText(),reply.message);
    } else if (reply?.success && (!signing || reply.contract_id === 317)) {
        if (signing) {
            assert.equal(await page.evaluate(()=>document.activeElement.id),'kioskContractList');
            assert.equal(await page.locator('#kioskContractModal').count(),0);
        } else {
            assert.equal(await page.locator('#kiosk-masked-phone').textContent(),'******67');
            assert.equal(await form.locator('[type=submit]').isEnabled(), true);
        }
    } else {
        assert.equal(await form.getAttribute('data-locked'),reply?.success===false?'reception':'unknown');
        if (reply?.success === false) assert.equal(await form.locator('[role=status]').innerText(),reply.message);
        assert.equal(await form.locator('[type=submit]').isDisabled(),true);
        await form.evaluate(el=>el.requestSubmit());
        assert.equal(await page.evaluate(()=>window.requests.length),1);
        assert.match(await form.locator('[role=status]').innerText(), lang==='ar' ? /الاستقبال/ : /reception/);
        if (signing) {
            await page.locator('dialog header button').click();
            await page.locator('#kiosk-open-review').click();
            assert.equal(await form.locator('[type=submit]').isDisabled(),true);
            assert.equal(await page.evaluate(()=>window.requests.length),1);
        }
    }
    await done();
}

(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM});
    try {
        for (const lang of ['en','ar']) {
            await checkScreens(browser,lang);
            for (const sign of [false,true]) {
                await checkSaves(browser,lang,{success:true,contract_id:317},sign);
                await checkSaves(browser,lang,null,sign);
                await checkSaves(browser,lang,{success:false,recovery:'reset'},sign);
            }
            await checkSaves(browser,lang,{success:true,contract_id:318},true);
            for (const stage of ['choose','selected','review','confirmed']) {
                const {page,done} = await render(browser,lang,stage,390,true);
                assert.equal(await page.locator('#kioskSessionRoot').isVisible(),false);
                assert.equal(await page.locator('#kioskPrivacyFallback a[href$="/reset"]').isVisible(),true);
                assert.doesNotMatch(await page.locator('body').innerText(), /نور|Nour|LAB-8|\*{4}/);
                await done();
            }
            const words = JSON.parse(execFileSync('php',['-r',
                'echo json_encode(require "app/Language/".$argv[1]."/Kiosk.php");',lang],{encoding:'utf8'}));
            for (const label of ['msgContractPublishFailed','msgContractPartialState','signUncertain']) {
                await checkSaves(browser,lang,{success:false,recovery:'reception',message:words[label]},true);
            }
            await checkSaves(browser,lang,{success:false,recovery:'correct',message:words.msgSignatureRequired},true);
            await checkSaves(browser,lang,{success:false,recovery:'review',message:words.draftChanged},true);
            const {page,done} = await render(browser,lang,'review');
            await page.clock.fastForward(31000);
            await page.locator('dialog').evaluate(el=>{ el.scrollTop=120; });
            await page.waitForFunction(()=>window.requests.length===1);
            await page.evaluate(()=>window.finish({success:true,deadline:190,server_time:100}));
            await page.clock.fastForward(62000);
            assert.equal(await page.locator('dialog').isVisible(),true);
            const reset = page.waitForRequest('**/check-in/reset');
            await page.clock.fastForward(30000);
            assert.equal((await reset).method(),'GET');
            await done();
            console.log(lang, '56 kiosk layouts, 12 controlled saves, 4 script failures, renewal and idle expiry passed');
        }
    } finally { await browser.close(); }
})().catch(error=>{ console.error(error); process.exitCode=1; });
