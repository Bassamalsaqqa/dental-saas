const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const recovery = require('../ProviderRecoveryBrowser.cjs');
const origin = 'http://127.0.0.1:57591';
const input = require('node:readline').createInterface({input:process.stdin})[Symbol.asyncIterator]();
async function verify(step) {
    console.log(step);
    return JSON.parse((await input.next()).value);
}

(async () => {
    const {locale,width,password,email,patient,alternate,line,manual,csrf,csrfCookie} = JSON.parse((await input.next()).value);
    const browser = await require('playwright-core').chromium.launch({
        chromiumSandbox:true, executablePath:process.env.CHROMIUM
    });
    try {
        const page = await browser.newPage({viewport:{width,height:900},serviceWorkers:'block'});
        page.setDefaultTimeout(60000);
        const errors = [];
        await page.context().route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin === origin) return route.continue();
            errors.push('Unexpected external request');
            return route.abort();
        });
        page.on('response', response => {
            const url = new URL(response.url());
            if (url.pathname.startsWith('/assets/') && response.status() >= 400) {
                errors.push('Asset ' + response.status() + ' ' + url.pathname);
            }
        });
        page.on('pageerror', e=>errors.push(e.message));
        const checks = async () => {
            for (const file of ['StudioWorkflowBrowser','StudioInteractionBrowser']) {
                if (file==='StudioInteractionBrowser' && page.url().includes('/finance/create')) continue;
                const result = await page.evaluate(fs.readFileSync(path.join(__dirname,'..',file+'.js'),'utf8'));
                assert.deepEqual(result.failures,[]);
                if (file==='StudioInteractionBrowser') {
                    // The real workspace loads the ledger only after the first selection.
                    assert.equal(result.destination,'finances');
                    await page.waitForURL(url=>url.pathname==='/patient/'+patient && url.searchParams.get('tab')==='finances');
                    const empty = page.locator('#finances-content [data-ledger-empty][role=status]');
                    await empty.waitFor({state:'visible'});
                    assert.equal(await empty.locator('p').innerText(), locale==='ar'
                        ? 'لا توجد سجلات مالية لهذا المريض.' : 'No financial records found for this patient.');
                    assert.equal(await page.locator('#ledger-pages, #finances-content .patient-record-row').count(),0);
                }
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
                const cookies = await page.context().cookies(origin+'/finance/store');
                const [response,request] = await Promise.all([page.waitForNavigation(),
                    page.waitForRequest(r=>r.isNavigationRequest() && r.frame()===page.mainFrame() && r.method()==='POST' && r.url()===origin+'/finance/store'),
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
                        form.append(document.querySelector('form[action*="/finance/store"] input[name="rendered_context"]').cloneNode());
                        document.body.append(form);
                        form.requestSubmit();
                    },{data,csrf})]);
                assert.equal(response.status(),200);
                const redirect = await request.response();
                assert([302,303].includes(redirect.status()));
                const location = await redirect.headerValue('location');
                assert(location);
                const destination = new URL(location,request.url());
                assert.equal(destination.origin,origin);
                const final = response.request();
                assert(final.redirectedFrom()===request && request.redirectedTo()===final);
                assert(final.isNavigationRequest() && final.frame()===page.mainFrame() && final.method()==='GET');
                const address = new URL(destination);
                if (await page.locator('a[data-retry-language]').count()) {
                    // Studio retires one-use references from history after the server receives them.
                    for (const key of ['retry','result']) {
                        if (!address.searchParams.has(key)) continue;
                        assert.match(address.searchParams.get(key),/^[a-f0-9]{32}$/);
                        address.searchParams.delete(key);
                    }
                }
                assert(page.url()===address.href, 'Unexpected address after validation recovery');
                destination.hash='';
                assert(response.url()===destination.href, 'Redirect target did not match the response');
                const sent = await new Response(request.postDataBuffer(),{headers:request.headers()}).formData();
                const wire = (await request.headerValue('cookie') || '').split(/;\s*/);
                for (const name of ['ci_session_saas',csrfCookie]) {
                    const matches = cookies.filter(c=>c.name===name);
                    assert(matches.length===1 && matches[0].value && wire.includes(name+'='+matches[0].value));
                }
                assert.match(sent.get('rendered_context'), /^[a-f0-9]{64}$/);
                assert.equal(sent.getAll('rendered_context').length, 1);
                const token = sent.get(csrf);
                assert(sent.getAll(csrf).length===1 && /^[a-f0-9]{64}$/.test(token));
                const bytes = Buffer.from(token,'hex');
                for (let i=0;i<16;i++) bytes[i] ^= bytes[i+16];
                assert(bytes.subarray(0,16).toString('hex')===cookies.find(c=>c.name===csrfCookie).value);
                if (!step || step==='interrupt' || step==='paymentInterrupt') {
                    assert.equal(destination.pathname, new URL(url,origin).pathname);
                }
                if (data?.provider_paid_method[1]==='car' && data.provider_mark_paid_now[1]==='1') {
                    assert.deepEqual(sent.getAll('provider_paid_method[]'),['cash','car']);
                    assert.deepEqual(sent.getAll('provider_mark_paid_now[]'),['0','1']);
                    assert.match(destination.searchParams.get('retry'), /^[a-f0-9]{32}$/);
                    const conflict = locale === 'ar' ? /تغيّرت الحالة المالية/ : /The financial state changed/;
                    await page.locator('[data-native-errors]:visible').filter({hasText:conflict}).first().waitFor();
                    assert.equal(await page.locator('[name=provider_recovery_pending]').count(),0);
                }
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
                if (scenario==='type') await page.selectOption('#entry-type','invoice');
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
                const pending = await form.locator('[name=provider_recovery_pending]').inputValue();
                assert(pending);
                const partial = await send(null,clinical?'interrupt':'paymentInterrupt');
                if (clinical) assert.equal(partial.get('clinical_charge_line_ids[]'),String(lineId));
                else assert.equal(partial.get('amount_original'),'100');
                assert.deepEqual([...partial.keys()].filter(k=>k.startsWith('provider_')),['provider_recovery_pending']);
                assert(partial.get('provider_recovery_pending')===pending);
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
            assert(['/patient/'+patient,'/finance/'+saved.bill].includes(new URL(page.url()).pathname));
            if (scenario==='drawerMethod') {
                await page.goto(origin+'/finance/'+saved.bill);
                const ids = await page.locator('.fr-provider-record[id^="provider-allocation-"]').evaluateAll(
                    rows => rows.map(row=>row.id.slice('provider-allocation-'.length)));
                assert.deepEqual(ids,saved.ids);
                await page.goto(origin+'/finance/'+saved.bill+'/edit');
                // A posted payment exposes only the versioned metadata editor.
                assert.match(await page.inputValue('input[name=parent_version]'),/^[a-f0-9]{64}$/);
                assert.equal(await page.locator('[name^=provider_payout_id], [name=provider_split_version], [name=amount_original], [name=exchange_rate], [name=patient_id]').count(),0);
                await verify('reject');
            }
        }
        assert.deepEqual(errors,[]);
    } finally {
        await browser.close();
        process.stdin.destroy();
    }
    console.log('done');
})().catch(e=>{console.error(e);process.exitCode=1;process.stdin.destroy()});
