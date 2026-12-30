// Synthetic chart views only. No listener, database or requests outside the fixture.
const launchOfflineBrowser = require('./StudioOfflineBrowser.cjs');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');

async function checkRecovery(page, fixture, reset) {
    const {posts, replies, reads, data} = fixture;
    const result = page.locator('#chartOutcome');
    const reload = page.locator('#chartReload');
    const action = reset ? 'reset' : 'update';
    const confirmed = reset ? 'removed' : 'saved';
    const hit = tooth => page.locator('#tooth-' + tooth + ' .tooth-hit');
    const control = form => page.locator('#' + form + ' ' + (reset ? 'button[onclick*="reset" i]' : 'button[type=submit]'));
    const outcome = async expected => {
        await page.locator('#chartOutcome:not(.hidden)').waitFor();
        assert.deepEqual(await result.locator('[data-outcome]:visible').evaluateAll(rows =>
            Object.fromEntries(rows.map(row => [row.dataset.outcome, row.querySelector('bdi').textContent]))), expected);
        assert.doesNotMatch(await result.textContent(), /Studio\./);
        assert.ok(await result.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
    };
    const recover = async () => {
        await page.locator('#chartReload:focus:enabled').waitFor();
        const before = posts.length;
        const count = reads.length;
        await reload.press('Enter');
        await page.locator('#chartResult:focus').waitFor();
        assert.ok(await reload.isHidden());
        assert.equal(posts.length, before);
        assert.equal(reads.length, count + 1);
    };

    // A recognized rejection keeps the draft editable. Hold the next POST through repeated input.
    await hit(9).press('Enter');
    await page.locator('#condition_type').selectOption('cavity');
    await page.locator('#condition_description').fill('single draft');
    replies.push({status:400, json:{success:false, csrf_token:'after-rejection'}});
    await control('toothForm').press('Enter');
    await page.locator('#toothForm [data-chart-feedback]:visible').waitFor();
    await page.locator('#toothForm [type=submit]:enabled').waitFor();
    assert.equal(await page.locator('#condition_description').inputValue(), 'single draft');
    assert.equal(await page.locator('#toothForm [data-chart-feedback]').innerText(),
        await result.locator('[data-outcome=rejected] strong').textContent());
    assert.equal(reads.length, 0);
    let release;
    const hold = new Promise(resolve => { release = resolve; });
    replies.push({hold, json:{success:true}});
    fixture.nextRead = {status:503, body:''};
    await control('toothForm').press('Enter');
    await page.locator('#toothForm [type=submit]:disabled').waitFor();
    assert.ok(await page.locator('#toothForm [onclick="resetTooth()"]').isDisabled());
    await page.keyboard.press('Control+s');
    await page.keyboard.press('Escape');
    await page.evaluate(() => { document.getElementById('toothForm').requestSubmit(); resetTooth(); });
    assert.ok(await page.locator('#toothModal').isVisible());
    release();
    await page.locator('#chartReload:focus:enabled').waitFor();
    assert.equal(posts.length, 2);
    assert.equal(posts[1].csrf_test_name, 'after-rejection');
    assert.equal(reads.length, 1);
    assert.ok(await page.locator('#toothModal').isHidden());
    await outcome({[confirmed]:'#9'});
    const failedRead = await page.locator('#chartReadResult').textContent();
    assert.ok(failedRead);
    await hit(9).press('Enter');
    assert.ok(await page.locator('#toothModal').isHidden());
    fixture.nextRead = {json:{...data, examination_id:data.examination_id ? null : 42}};
    await reload.press('Enter');
    await page.locator('#chartReload:focus:enabled').waitFor();
    assert.equal(reads.length, 2);
    await outcome({[confirmed]:'#9'});
    if (!reset) {
        data.odontogram = [{tooth_number:9, condition_type:'cavity', condition_description:'single draft'}];
    } else if (!data.examination_id) {
        data.odontogram = [];
    }
    data.tooth_revisions[9] = 'b'.repeat(64);
    await recover();
    assert.notEqual(await page.locator('#chartReadResult').textContent(), failedRead);
    assert.equal(await page.locator('#teethTableBody tr[data-tooth="9"]').count(), data.odontogram.length);
    await outcome({[confirmed]:'#9'});

    // A lost response remains unconfirmed after a successful read.
    await hit(9).press('Enter');
    assert.equal(await page.locator('#condition_type').inputValue(), data.odontogram[0]?.condition_type ?? '');
    replies.push({abort:true});
    await control('toothForm').press('Enter');
    await page.locator('#chartReload:focus:enabled').waitFor();
    await outcome({unknown:'#9'});
    assert.equal(posts[2].tooth_revision, data.tooth_revisions[9]);
    await recover();
    await outcome({unknown:'#9'});

    const apply = page.locator('#batchApplyBtn');
    await page.locator('#batchModeToggleBtn').press('Enter');
    for (const tooth of [9,10,11,12]) await hit(tooth).press('Space');
    await apply.press('Enter');
    await page.locator('#batch_condition_type').selectOption('filling');
    await page.locator('#batch_condition_description').fill('batch draft');
    const review = page.locator('#batchForm [data-chart-review]');
    replies.push({status:409, json:{success:false, review_required:true, csrf_token:'batch-next'}});
    fixture.nextRead = {status:503, body:''};
    await control('batchForm').press('Enter');
    await review.locator('button').waitFor();
    assert.ok(await control('batchForm').isDisabled());
    assert.equal(posts.length, 4);
    assert.equal(posts[3].tooth_count, '4');
    assert.equal(posts[3]['tooth_revision[0]'], data.tooth_revisions[9]);
    assert.equal(posts[3]['tooth_revision[1]'], data.tooth_revisions[10]);
    data.tooth_revisions[10] = 'c'.repeat(64);
    data.odontogram.push({tooth_number:10, condition_type:'crown', treatment_notes:'new <b>finding</b>'});
    await review.locator('button').press('Enter');
    await review.getByText('new <b>finding</b>', {exact:false}).waitFor();
    assert.equal(await review.locator('b').count(), 0);
    assert.equal(await page.locator('#batch_condition_description').inputValue(),'batch draft');
    assert.ok(await control('batchForm').isDisabled());
    await review.locator('button').press('Enter');
    assert.equal(posts.length, 4);
    assert.ok(await control('batchForm').isEnabled());
    replies.push(reset ? {status:500, json:{success:false}} : {body:'invalid'});
    await control('batchForm').press('Enter');
    await page.locator('#chartReload:focus:enabled').waitFor();
    await outcome({unknown:'#9, #10, #11, #12'});
    assert.equal(posts[4].csrf_test_name,'batch-next');
    assert.equal(posts[4]['tooth_revision[1]'], data.tooth_revisions[10]);
    assert.equal(posts.length,5);
    await recover();
    assert.ok(await apply.isDisabled());
    assert.ok(await page.locator('#chartReviewSelection').isVisible());
    for (const tooth of [9,10,11,12]) {
        assert.equal(await hit(tooth).getAttribute('aria-pressed'), 'true');
        await hit(tooth).press('Space');
        assert.ok(await apply.isDisabled());
    }
    for (const tooth of [10,12]) await hit(tooth).press('Space');
    await apply.press('Enter');
    assert.equal(await page.locator('#batchModalCount').textContent(),'2');
    assert.equal(await page.locator('#batch_condition_description').inputValue(),'batch draft');
    replies.push({json:{success:true}});
    fixture.nextRead = {status:503, body:''};
    await control('batchForm').press('Enter');
    await page.locator('#chartReload:focus:enabled').waitFor();
    await outcome({[confirmed]:'#10, #12'});
    await recover();
    assert.ok(await apply.isDisabled());
    assert.equal(await hit(10).getAttribute('aria-pressed'),'false');
    assert.equal(await hit(12).getAttribute('aria-pressed'),'false');
    assert.deepEqual(posts.slice(0,3).map(p => p.tooth_number), ['9','9','9']);
    assert.deepEqual(posts.slice(3).map(p => p.tooth_count), ['4','4','2']);
    assert.ok(posts.every(p => p.action === action && p.patient_id === '101'
        && p.examination_id === String(data.examination_id ?? '') && p.csrf_test_name));
    if (!reset) {
        assert.ok(posts.slice(0,3).every(p => p.condition_type === 'cavity' && p.condition_description === 'single draft'));
        assert.ok(posts.slice(3).every(p => p.condition_type === 'filling' && p.condition_description === 'batch draft'));
    }
    assert.deepEqual(replies, []);
}

async function check(browser, locale, mode, width, viewOnly = false) {
    const html = execFileSync('php', ['tests/_support/fixtures/PatientWorkflowPresenter.php', locale, mode, viewOnly ? 'history-view' : 'all'],
        {encoding:'utf8', maxBuffer:8*1024*1024});
    const origin = 'http://127.0.0.1:57526';
    const exam = mode === 'chart-exam';
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:840}});
    page.setDefaultTimeout(3000);
    const errors = [];
    const fixture = {posts:[], replies:[], reads:[], data:{
        clinic_id:1, patient:{id:101}, examination_id:exam ? 42 : null, scope:exam ? 'current_visit' : 'current_baseline',
        tooth_revisions:Object.fromEntries(Array.from({length:32}, (_,i) => [i+1,(i+1).toString(16).padStart(64,'0')])),
        odontogram:[{tooth_number:9, condition_type:'healthy', inherited_from_baseline:true}]
    }};
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        const write = /^\/odontogram\/(update|reset)-tooth$/.exec(url.pathname);
        if (url.origin === origin && write && request.method() === 'POST' && fixture.replies.length) {
            const {hold, abort, ...reply} = fixture.replies.shift();
            const form = await new Response(request.postDataBuffer(), {headers:request.headers()}).formData();
            fixture.posts.push({action:write[1], ...Object.fromEntries(form)});
            if (hold) await hold;
            return abort ? route.abort() : route.fulfill(reply);
        }
        if (request.method() !== 'GET') errors.push(request.method());
        if (url.origin !== origin || request.method() !== 'GET') return route.abort();
        if (url.pathname === '/') return route.fulfill({contentType:'text/html;charset=utf-8', body:html});
        if (/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
        if (url.pathname + url.search === '/odontogram/101/data' + (exam ? '?examination_id=42' : '')) {
            fixture.reads.push(url.search);
            const reply = fixture.nextRead || {json:fixture.data};
            fixture.nextRead = null;
            return route.fulfill(reply);
        }
        return route.abort();
    });
    await page.goto(origin);
    assert.deepEqual(errors, []);
    const tooth = locale === 'ar' ? 'سنّ المخطط' : 'Chart tooth';
    const names = await page.locator('.tooth-hit[role=button][tabindex="0"]').evaluateAll(nodes =>
        nodes.map(n => [Number(n.parentElement.dataset.tooth), n.getAttribute('aria-label')]));
    assert.equal(names.length, 32);
    const labels = new Map(names);
    await page.locator('.chart-svg-scroll').focus();
    await page.keyboard.press('Tab');
    assert.equal(await page.locator('.tooth-hit:focus').count(), 1);
    for (let key=1; key<=32; key++) {
        // Check agreement with existing display notation only, never clinical correctness.
        const secondary = key + 10 + 2*Math.floor((key-1)/8);
        assert.ok(labels.get(key)?.startsWith(tooth+' '+key+' (FDI '+secondary+') · '), String(key));
    }
    const dialog = page.getByRole('dialog', {name:tooth+' 9 (FDI 21)',exact:true});
    const hit = page.locator('#tooth-9 .tooth-hit');
    const edit = page.locator('#teethTableBody button');
    await hit.focus();
    await hit.dispatchEvent('mouseleave');
    const cue = page.locator('#odontogramTooltip');
    assert.ok((await cue.innerText()).startsWith(tooth+' 9 (FDI 21) - '));
    assert.ok(await cue.evaluate(el =>
        el.getBoundingClientRect().bottom <= document.querySelector('.chart-svg-scroll').getBoundingClientRect().top
    ), 'the tooth name and condition must stay clear of the dental drawing');
    if (viewOnly) {
        assert.equal(await page.locator('#batchModeToggleBtn, #batchModal, #toothForm [type=submit], #toothForm [onclick*="reset"]').count(),0);
        await hit.press('Enter');
        await dialog.waitFor();
        assert.equal(await dialog.locator('select:enabled, textarea:not([readonly])').count(),0);
        await page.keyboard.press('Escape');
        await dialog.waitFor({state:'hidden'});
        assert.ok(await hit.evaluate(el => el === document.activeElement));
        assert.deepEqual(fixture.posts, []);
        assert.deepEqual(errors, []);
        await page.close();
        console.log(locale, mode, width, 'read only passed');
        return;
    }
    for (const [trigger,key] of [[hit,'Enter'],[hit,'Space'],[edit,'Enter']]) {
        await trigger.focus();
        if (trigger === hit) assert.ok(await page.evaluate(label => tooltipEl.textContent.startsWith(label), tooth+" 9 (FDI 21) - "));
        await page.keyboard.press(key);
        await dialog.waitFor();
        await dialog.locator(':focus').waitFor();
        assert.equal(await dialog.locator('#toothNumber').inputValue(),'9');
        assert.equal(await dialog.locator('#condition_description').inputValue(),'');
        await dialog.locator('#condition_description').fill('discard');
        if (trigger === hit) await page.keyboard.press('Escape');
        else await dialog.locator('form button[onclick="closeToothModal()"]').press('Enter');
        await dialog.waitFor({state:'hidden'});
        await page.waitForFunction(node => document.activeElement === node, await trigger.elementHandle());
    }
    assert.equal(await page.locator('button[aria-describedby="chart-bulk-unavailable"]:disabled').count(),2);
    assert.ok(await page.locator('#batchApplyBtn').isDisabled());
    const toggle = page.locator('#batchModeToggleBtn');
    await toggle.press('Enter');
    await hit.press('Space');
    assert.ok(await dialog.isHidden());
    assert.ok(await page.locator('#batchApplyBtn').isEnabled());
    await toggle.press('Enter');
    assert.ok(await page.locator('#batchApplyBtn').isDisabled());
    assert.equal(await page.locator('button[aria-describedby="chart-bulk-unavailable"]:disabled').count(),2);
    for (const refresh of [false,true]) {
        if (refresh) await page.evaluate(() => refreshChart());
        assert.equal(await page.getByRole('button',{name:(await edit.innerText()).trim()+' '+tooth+' 9 (FDI 21)',exact:true}).count(),1);
    }
    fixture.reads.length = 0;
    await checkRecovery(page, fixture, width === 390);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale,mode,width,'passed');
}

(async()=>{
    const browser = await launchOfflineBrowser();
    try {
        for (const locale of ['ar','en']) for (const mode of ['chart','chart-exam'])
            for (const width of [390,1366]) await check(browser,locale,mode,width);
        for (const locale of ['ar','en']) await check(browser,locale,'chart-exam',320,true);
    } finally { await browser.close(); }
})();
