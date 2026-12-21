// Real EN/AR draft editor, synthetic PHP records. All HTTP responses are intercepted in Chromium.
'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');

const origin = 'http://127.0.0.1:57526';
async function trial(browser, locale, stage, width) {
    const html = execFileSync('php', ['tests/_support/fixtures/PatientWorkflowPresenter.php', locale, 'agreement-' + stage],
        {encoding:'utf8', maxBuffer:8*1024*1024});
    const page = await browser.newPage({viewport:{width,height:820}, offline:true, serviceWorkers:'block'});
    page.setDefaultTimeout(4000);
    const failures = [], posts = [], replies = [];
    const el = s => page.locator(s);
    const pending = () => el('#odontogramJson').inputValue().then(JSON.parse);
    page.on('pageerror', error => failures.push(String(error)));
    await page.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (request.method() === 'GET') {
            if (url.pathname === '/') return route.fulfill({body:html, contentType:'text/html;charset=utf-8'});
            if (/^\/assets\/(css|js)\/[-\w]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
            return route.abort();
        }
        if (url.pathname === '/contracts/77/update' && request.method() === 'POST' && replies.length) {
            const data = await new Response(request.postDataBuffer(),{headers:request.headers()}).formData();
            posts.push(Object.fromEntries(data));
            if ([...data.keys()].at(-1) !== 'draft_complete' || data.get('draft_complete') !== '1') failures.push('Incomplete editor post');
            const {status, hold, field} = replies.shift();
            if (hold) await hold;
            if (!status) return route.abort();
            if (status === 403) return route.fulfill({status, json:{error:{code:'tenant_context_changed'}}});
            return route.fulfill({status, json:{saved:false, message:'Test refusal ' + status, field}});
        }
        failures.push(request.method() + ' ' + url.pathname);
        return route.abort();
    });
    try {
        await page.goto(origin);
        if (stage === 'orphan') {
            assert.equal(await el('#contractForm, #save-contract, .tooth-hit').count(), 0);
            assert.ok((await el('section[role=alert]').innerText()).length > 25);
            assert.deepEqual(failures, []);
            console.log(locale,stage,width,'passed');
            return;
        }
        assert.equal(await el('#save-contract:enabled').count(), 1);
        assert.doesNotMatch(await el('#contractForm').innerText(), /Studio\.|UI\./);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
        if (stage !== 'new') {
            assert.equal(await el('#contract-cost_details').inputValue(), '\nTerms & شروط\n0');
            assert.equal(await el('#contract-duration_plan').inputValue(), 'Week 1\nWeek 2');
            assert.equal(await el('#contractTotalInput').inputValue(), '55.00');
            assert.equal(await el('.contract-line').count(), 2);
            assert.equal(await el('#itemTotal').innerText(), stage === 'zero' ? '40.00 ILS' : '60.00 ILS');
            if (stage === 'invalid') assert.equal(await el('#odontogramJson').inputValue(), '');
            else assert.deepEqual(await pending(), []);
            assert.equal(await el('[data-edit-tooth="25"]').count(), 0);
        }
        const open = async key => {
            await el('#contract-tooth-choice').selectOption(String(key));
            await el('#contract-tooth-open').press('Enter');
            await el('#condition_type:focus').waitFor();
        };
        const apply = async type => {
            await el('#condition_type').selectOption(type);
            await el('#toothForm [type=submit]').click();
            await el('#toothModal').waitFor({state:'hidden'});
        };
        if (stage === 'zero') {
            assert.equal(await el('#contract-0-qty').inputValue(), '0');
            assert.equal(await el('#contract-1-qty').getAttribute('min'), '1');
            await el('#contract-notes').fill('Notes only');
            replies.push({status:422, field:'contract-1-qty'});
            await el('#save-contract').click();
            await el('#draft-problem:focus').waitFor();
            assert.equal(posts[0]['items[0][qty]'], '0');
            assert.equal(posts[0].total_cost, '55.00');
            assert.equal(await el('#contract-1-qty').getAttribute('aria-invalid'), 'true');
            await el('[data-correct-line]').click();
            await el('#contract-1-qty:focus').waitFor();
            assert.ok((await el('#contract-1-qty').boundingBox()).y > 100);
            assert.equal(await el('[data-reconcile-draft]').isVisible(), false);
            await el('#contract-1-qty').fill('1.0');
            assert.equal(await el('#contract-1-qty').getAttribute('aria-invalid'), null);
            assert.equal(await el('#draft-problem').isVisible(), false);
            assert.equal(await el('#itemTotal').innerText(), '20.00 ILS');
            replies.push({status:409});
            await el('#save-contract').click();
            await el('#draft-problem:focus').waitFor();
            assert.equal(posts[1].draft_revision, posts[0].draft_revision);
            assert.equal(posts[1].notes,'Notes only');
            assert.equal(posts[1].total_cost, '55.00');
            assert.equal(await el('[data-correct-line]').isVisible(),false);
            assert.equal(await el('[data-reconcile-draft]').isVisible(), true);
        } else if (stage === 'context') {
            await el('#contract-notes').fill('Original workspace');
            replies.push({status:403});
            await el('#save-contract').click();
            await el('#draft-problem:focus').waitFor();
            assert.equal(posts.length, 1);
            assert.match(posts[0].rendered_context, /^[a-f0-9]{64}$/);
            assert.equal(await el('#contract-notes').inputValue(), 'Original workspace');
            assert.equal(await el('#save-contract').isDisabled(), true);
            assert.equal(await el('[data-check-clinic]').isVisible(), true);
            assert.equal(await el('[data-reconcile-draft]').isVisible(), false);
            assert.match(await el('#draft-problem p').innerText(), locale === 'ar' ? /لم تُحفظ/ : /Nothing saved/);
        } else if (stage === 'invalid') {
            assert.equal(await el('#toothModal,.tooth-hit').count(), 0);
            await el('#contract-notes').fill('Still here');
            replies.push({status:0});
            await el('#save-contract').click();
            await el('#draft-problem:focus').waitFor();
            assert.equal(posts.length, 1);
            assert.equal(posts[0].changed_teeth, '');
            assert.equal(posts[0].odontogram_json, undefined);
            assert.equal(posts[0].odontogram_svg, undefined);
            assert.equal(await el('#save-contract').isDisabled(), true);
            assert.equal(await el('#contract-notes').inputValue(), 'Still here');
        } else if (stage === 'new') {
            assert.equal(await el('.contract-line').count(), 1);
            await el('.contract-line button').click();
            assert.equal(await el('#addItemBtn:focus').count(), 1);
            await open(7);
            assert.equal(await el('#condition_type').inputValue(), '');
            await apply('other');
            assert.equal(await el('.contract-line').count(), 1);
            assert.equal(await el('#contract-0-tooth').inputValue(), '7');
            await el('#contract-0-price').fill('7.15');
            await el('#contract-0-qty').fill('2');
            assert.equal(await el('#contractTotalInput').inputValue(), '14.30');
            await el('#contractTotalInput').fill('0');
            await open(7);
            await apply('healthy');
            assert.equal(await el('#contract-0-price').inputValue(), '7.15');
            assert.equal(await el('#contractTotalInput').inputValue(), '0');
            await el('#useItemTotal').click();
            assert.equal(await el('#contractTotalInput').inputValue(), '14.30');
            await el('#contract-0-qty').fill('1.5');
            assert.equal(await el('#contractForm').evaluate(f => f.checkValidity()), false);
            await el('#contract-0-qty').fill('2');
            await el('#batchModeToggleBtn').click();
            for (const key of [1,32]) {
                await el('#contract-tooth-choice').selectOption(String(key));
                await el('#contract-tooth-open').press('Enter');
                assert.equal(await el('#tooth-' + key + ' .tooth-hit').getAttribute('aria-pressed'), 'true');
            }
            await el('#batchApplyBtn').click();
            await el('#batch_condition_type:focus').waitFor();
            await el('#batch_condition_type').selectOption('filling');
            await el('#batchForm [type=submit]').click();
            await el('#batchModeToggleBtn:focus').waitFor();
            assert.equal(await el('.contract-line').count(), 3);
            assert.equal(posts.length,0);
        } else if (stage === 'image' || stage === 'missing') {
            assert.equal(await el('#teethTableBody button').count(),0);
            await open(9);
            await apply('crown');
            assert.equal(await el('.contract-line').count(),2);
            assert.equal((await pending())[0].tooth_number,9);
            assert.equal(await el('#contractForm').evaluate(f => f.checkValidity()),stage !== 'image');
            if (stage === 'image') {
                await el('[name=replace_drawing]').check();
                assert.equal(await el('#contractForm').evaluate(f => f.checkValidity()),true);
                await open(12);
                await apply('other');
                assert.equal(await el('[name=replace_drawing]').isChecked(),false);
            }
        } else {
            assert.equal(await el('.tooth-hit').count(),32);
            assert.equal(await el('#teethTableBody button').count(),2);
            if (locale === 'ar') assert.doesNotMatch(await el('#teethTableBody').innerText(), /Completed|Healthy|Filling|Upper|Lower/);
            await el('[data-edit-tooth="12"]').press('Enter');
            assert.equal(await el('#treatment_status').inputValue(), 'keep');
            await page.keyboard.press('Escape');
            await el('[data-edit-tooth="12"]:focus').waitFor();
            assert.deepEqual(await pending(), []);
            await el('[data-edit-tooth="9"]').click();
            assert.equal(await el('#treatment_notes').inputValue(), 'Test note');
            await el('#treatment_notes').fill('New note');
            await apply('filling');
            await el('[data-edit-tooth="9"]:focus').waitFor();
            assert.deepEqual((await pending()).map(x=>x.tooth_number),[9]);
            await el('[data-edit-tooth="12"]').click();
            await el('#treatment_notes').fill('Keep previous status');
            await el('#toothForm [type=submit]').click();
            await el('[data-edit-tooth="12"]:focus').waitFor();
            assert.equal((await pending()).find(row=>row.tooth_number === 12).treatment_status,'legacy');
            await el('.contract-line button').first().click();
            await el('#contract-0-code:focus').waitFor();
            await open(8);
            await apply('other');
            assert.equal(await el('.contract-line').count(),2);
            assert.equal(await el('[name="removed_item_ids[]"]').inputValue(),'31');
            assert.equal(await el('#contractTotalInput').inputValue(),'55.00');
            await el('#contract-notes').fill('Review required');
            await el('footer [data-form-cancel]').click();
            await el('[data-discard-stay]').click();
            await el('footer [data-form-cancel]:focus').waitFor();
            let release;
            replies.push({status:422, hold:new Promise(resolve=>{ release=resolve; })});
            await el('#save-contract').click();
            await el('#contractForm[aria-busy=true]').waitFor();
            await el('#contractForm').evaluate(f => f.requestSubmit());
            release();
            await el('#draft-problem:focus').waitFor();
            assert.equal(await el('#save-contract').isEnabled(),true);
            assert.equal(posts.length,1);
            assert.equal(posts[0]['items[0][id]'],'32');
            assert.equal(posts[0]['removed_item_ids[]'],'31');
            assert.equal(posts[0].odontogram_json,undefined);
            assert.equal(posts[0].total_cost,'55.00');
            assert.equal(posts[0].cost_details,'\r\nTerms & شروط\r\n0');
            assert.equal(posts[0].duration_plan,'Week 1\r\nWeek 2');
            assert.deepEqual(JSON.parse(posts[0].changed_teeth).map(r=>r.tooth_number),[8,9,12]);
            replies.push({status:409});
            await el('#save-contract').click();
            await el('#draft-problem:focus').waitFor();
            assert.equal(await el('#save-contract').isDisabled(),true);
            assert.equal(await el('#contract-notes').inputValue(),'Review required');
            assert.equal(posts.length,2);
        }
        assert.deepEqual(failures,[]);
        console.log(locale,stage,width,'passed');
    } finally {
        await page.close();
    }
}

(async()=>{
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['ar','en']) {
            for (const width of [320,390,850,1366]) await trial(browser, locale, 'edit', width);
            for (const state of ['image','invalid','missing','orphan','new','zero','context']) await trial(browser, locale, state, 390);
        }
    } finally { await browser.close(); }
})();
