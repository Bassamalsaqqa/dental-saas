const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const recovery = require('../ProviderRecoveryBrowser.cjs');
const origin = 'http://127.0.0.1:57591';
const cache = process.env.DENTA_LIVE;
const map = JSON.parse(fs.readFileSync(path.join(cache,'static-map.json')));
const input = require('node:readline').createInterface({input:process.stdin})[Symbol.asyncIterator]();
async function verify(step) {
    console.log(step);
    return JSON.parse((await input.next()).value);
}

(async () => {
    const {locale,width,password,email,patient,alternate,line,manual,csrf} = JSON.parse((await input.next()).value);
    const browser = await require('playwright').chromium.launch({chromiumSandbox:true});
    try {
        const page = await browser.newPage({viewport:{width,height:900},serviceWorkers:'block'});
        page.setDefaultTimeout(60000);
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin === origin) return route.continue();
            const asset = map[url.href];
            if (asset) return route.fulfill({path:path.join(cache,'static-cache',path.basename(asset))});
            return route.abort();
        });
        const errors = [];
        page.on('pageerror', e=>errors.push(e.message));
        const checks = async () => {
            for (const file of ['StudioWorkflowBrowser','StudioInteractionBrowser']) {
                if (file==='StudioInteractionBrowser' && page.url().includes('/finance/create')) continue;
                const result = await page.evaluate(fs.readFileSync(path.join(__dirname,'..',file+'.js'),'utf8'));
                // The generic ledger checks require 100+ bills. This fixture starts with none.
                const emptyLedger = file==='StudioInteractionBrowser' && !await page.locator('#ledger-pages').count();
                assert.deepEqual(result.failures,emptyLedger?['first ledger page','ledger return']:[]);
            }
        };
        await page.goto(origin+'/auth/login');
        await page.locator('#identity').fill(email);
        await page.locator('#password').fill(password);
        await Promise.all([page.waitForNavigation(),page.locator('#password').press('Enter')]);
        assert((await page.context().cookies()).some(c=>c.name==='ci_session_saas'));
        await page.goto(origin+'/language/switch/'+locale);
        await page.goto(origin+'/patient/'+patient);
        await checks();
        await page.goto(origin+'/finance/create?patient_id='+patient);
        await checks();
        await verify('start');
        await recovery.install(page, 'interrupt');
        for (const scenario of ['interrupt','studioInterrupt','drawerMethod','date','paymentOff','splitOff','studioMethod','type','patient']) {
            const studio = ['studioInterrupt','studioMethod','type','patient'].includes(scenario);
            const clinical = scenario === 'interrupt' || scenario === 'studioInterrupt';
            const lineId = studio ? manual : line;
            const method = scenario.endsWith('Method');
            const source = studio ? 'finance_create' : clinical ? 'patientChargeDrawer' : 'patientPaymentDrawer';
            const url = studio ? '/finance/create?patient_id='+patient : '/patient/'+patient;
            await page.goto(origin+url);
            if (clinical || scenario==='date') await page.evaluate(()=>sessionStorage.removeItem('providerInterrupted'));
            const post = {patient_id:patient,transaction_type:clinical?'invoice':'payment',source_modal:source,
                amount_original:'',currency:'ILS',exchange_rate:'1',payment_method:'cash',service_type:'treatment',
                provider_split_enabled:'1',provider_type:['guest','guest'],provider_name_snapshot:['First','Second'],
                provider_split_mode:['fixed','fixed'],provider_split_value:['12','9'],provider_mark_paid_now:['0',method?'0':'1'],
                provider_paid_amount:['','5.25'],provider_paid_method:['cash',method?'car':'card'],provider_paid_date:['','2026-04-30']};
            async function send(data, step) {
                const [response,request] = await Promise.all([page.waitForNavigation(),
                    page.waitForRequest(r=>r.method()==='POST' && r.url()===origin+'/finance/store'),
                    step ? recovery.serialize(page,locale,step,true,lineId) : page.evaluate(({data,csrf})=>{
                        const form = document.createElement('form');
                        form.method='post';
                        form.action='/finance/store';
                        const entries = Object.entries(data);
                        for (const [name,value] of entries) {
                            if (name===csrf) continue;
                            for (const v of [].concat(value)) {
                                const field = document.createElement('input');
                                field.type='hidden';
                                field.name=name+(Array.isArray(value)?'[]':'');
                                field.value=v;
                                form.append(field);
                            }
                        }
                        form.append(document.querySelector('input[name="'+csrf+'"]').cloneNode());
                        document.body.append(form);
                        form.requestSubmit();
                    },{data,csrf})]);
                assert.equal(response.status(),200);
                assert([302,303].includes((await request.response()).status()));
                const sent = await new Response(request.postDataBuffer(),{headers:request.headers()}).formData();
                assert(sent.get(csrf));
                assert((await request.allHeaders()).cookie.includes('ci_session_saas='));
                return sent;
            }
            if (method) {
                await send({...post,amount_original:'100',provider_mark_paid_now:['0','1']});
                await verify('reject');
            }
            await send(post);
            await verify('reject');
            const form = page.locator('form:has([name=provider_recovery_pending])');
            assert.equal(await form.count(),1);
            if (!studio) {
                const sibling = page.locator(clinical?'#patientPaymentDrawerForm':'#patientChargeDrawerForm');
                assert.equal(await sibling.locator('[name=provider_recovery_pending]').count(),0);
                assert.equal(await sibling.locator('[name=provider_split_enabled]').isChecked(),false);
                assert(!(await sibling.evaluate(f=>[...new FormData(f).values()].includes('First'))));
            }
            if (scenario==='type' || scenario==='patient') {
                if (scenario==='type') await page.selectOption('#entry-type','refund');
                else {
                    await page.fill('#patientSelect-search','Alternate');
                    await page.locator('#patientSelect-options [role=option]').filter({hasText:'Alternate'}).click();
                    assert.equal(await page.inputValue('#patientSelect'),String(alternate));
                }
                assert.equal(await form.locator('[name=provider_split_enabled]').isChecked(),false);
                assert.equal(await form.locator('.provider-allocation-row').count(),1);
                assert(await form.locator('[data-provider-cleared]').isVisible());
                assert(!(await form.evaluate(f=>[...new FormData(f).values()].includes('Second'))));
                await verify('reject');
                continue;
            }
            if (clinical || scenario==='date') {
                const partial = await send(null,clinical?'interrupt':'paymentInterrupt');
                if (clinical) assert.equal(partial.get('clinical_charge_line_ids[]'),String(lineId));
                else assert.equal(partial.get('amount_original'),'100');
                assert(partial.get('provider_recovery_pending'));
                assert(![...partial.keys()].some(k=>k.startsWith('provider_type')));
                await verify('reject');
            }
            const sent = await send(null,clinical?'retry':scenario);
            assert.equal(sent.get('source_modal'),source+(clinical?'_reselect':''));
            assert(!sent.has('provider_recovery_pending'));
            if (!studio) {
                assert(!sent.has('provider_paid_date[0]'));
                assert.equal(sent.get('provider_paid_date[1]'),scenario.endsWith('Off')?null:'2026-04-30');
            }
            const saved = await verify(scenario);
            if (scenario==='drawerMethod') {
                await page.goto(origin+'/finance/'+saved.bill+'/edit');
                const ids = await page.locator('form:has([data-provider-version])').evaluate(form=>
                    [...new FormData(form)].filter(([key])=>key.startsWith('provider_payout_id')).map(([,id])=>id));
                assert.deepEqual(ids,saved.ids);
                await verify('reject');
            }
        }
        assert.deepEqual(errors,[]);
    } finally {
        await browser.close();
        process.stdin.destroy();
    }
})().catch(e=>{console.error(e);process.exitCode=1;process.stdin.destroy()});
