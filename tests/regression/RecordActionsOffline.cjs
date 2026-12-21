// php renders the actual controls. Offline Chromium receives synthetic replies only.
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const {chromium} = require('playwright-core');

const origin = 'https://fixture.invalid';
function pageMarkup(locale, number = "+1110000000", stopped = true) {
    return execFileSync('php', ['-r', String.raw`
        define('APPPATH', getcwd().'/app/');
        $locale = $argv[1];
        foreach (['UserRole','Studio','UI'] as $group) $strings[$group] = require APPPATH."Language/$locale/$group.php";
        function lang($key) { [$group,$field] = explode('.', $key, 2); return $GLOBALS['strings'][$group][$field] ?? $key; }
        function base_url($path) { return '/'.$path; }
        function esc($value, $context='html') { return htmlspecialchars($value, ENT_QUOTES); }
        function csrf_header() { return 'X-CSRF-TEST'; }
        function csrf_hash() { return 'stub'; }
        function csrf_field() { return '<input type="hidden" name="example" value="stub">'; }
        echo '<!doctype html><html lang="'.$locale.'" dir="'.($locale==='ar'?'rtl':'ltr').'"><head><meta charset="utf-8">';
        echo '<meta name="csrf-token" content="stub"><meta name="csrf-name" content="example">';
        echo '<meta name="csrf-header" content="X-CSRF-TEST"><meta name="studio-context" content="local">';
        foreach (['studio','studio-theme','studio-forms','studio-management','studio-controls','studio-patient-workspace'] as $asset) {
            echo '<link rel="stylesheet" href="/assets/css/'.$asset.'.css">';
        }
        echo '</head><body class="studio">';
        foreach ([1,2] as $id) {
            $member = (object) ['first_name'=>'ريم','last_name'=>"O'Neil & <Saleh>",'id'=>$id,
                'email'=>$id===1?'one@example.test':null];
            $change = $id===1 ? 'deactivate' : 'remove';
            require APPPATH.'Views/users/partials/membership_action.php';
        }
        require APPPATH.'Views/users/partials/studio_action_dialog.php';
        foreach (['DELETE','POST'] as $method) {
            $key = strtolower($method);
            $command = ['id'=>$key, 'method'=>$method, 'prompt'=>'Review', 'label'=>'Submit',
                'revision'=>str_repeat($method==='POST'?'a':'b', 64),'url'=>'/command/'.$key,'identity'=>['ريم','PT-101','RX-13'], 'return'=>'/done',
                'failed'=>'Not saved', 'headerOnly'=>$method==='POST'];
            echo '<button type="button" data-dialog="'.$key.'-dialog">'.$key.'</button>';
            require APPPATH.'Views/components/record_action_dialog.php';
        }
        $patient = ['id'=>22, 'first_name'=>'نور', 'last_name'=>"O'Neil & <Saleh>", 'patient_id'=>'PT-108'];
        $patient_whatsapp = ['wa_number'=>$argv[2], 'resolution_status'=>'verified','bsuid'=>'PRIVATE_TEST'];
        $patient_wa_revision = str_repeat('c', 64);
        $patient_whatsapp_optout = $argv[3] === '1';
        echo '<strong data-wa-stopped'.($patient_whatsapp_optout?'':' hidden').'>STOP</strong>';
        echo '<button data-dialog="patient-whatsapp">WhatsApp</button>';
        require APPPATH.'Views/patient/partials/whatsapp_identity.php';
        foreach (['studio','studio-management','studio-record-actions','studio-patient-workspace'] as $asset) {
            echo '<script src="/assets/js/'.$asset.'.js" defer></script>';
        }
        echo '</body></html>';
    `, locale, number, stopped?'1':'0'], {encoding:'utf8'});
}

async function verify(browser, locale) {
    let markup = pageMarkup(locale);
    const page = await browser.newPage({offline:true, serviceWorkers:'block',
        viewport:{width:320,height:700}});
    page.setDefaultTimeout(3500);
    const errors = [], requests = [];
    page.on('pageerror', e => errors.push(e.message));
    let waiting;
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (request.method() === 'GET') {
            if (request.isNavigationRequest()) return route.fulfill({contentType:'text/html',
                body:url.pathname === '/done' ? '<h1>Done</h1>' : markup});
            if (/^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname))
                return route.fulfill({path:'public'+url.pathname});
            return route.abort();
        }
        requests.push(request);
        if (!waiting) return route.abort();
        waiting(route);
        waiting = undefined;
    });

    async function pending(dialog, submit, type, path) {
        const count = requests.length;
        const reply = new Promise(resolve => { waiting = resolve; });
        await submit.click();
        await page.waitForFunction(() => !!document.querySelector('dialog[open][aria-busy="true"]'));
        const route = await reply;
        const request = requests.at(-1);
        assert.equal(new URL(request.url()).pathname, path);
        assert.equal(request.method(), type);
        assert.match(request.headers().accept, /application\/json/);
        assert.equal(request.headers()['x-studio-context'], 'local');
        assert.equal(request.headers()['x-csrf-test'], 'stub');
        assert.equal(await submit.isDisabled(), true);
        assert.equal(await dialog.locator('[data-close]:enabled').count(), 0);
        await page.keyboard.press('Escape');
        await page.mouse.click(1, 1);
        await dialog.evaluate(el => {
            el.dispatchEvent(new Event('cancel',{cancelable:true}));
            el.querySelector('form')?.requestSubmit();
            el.querySelector('[data-close]').click();
        });
        assert.equal(await dialog.isVisible(), true);
        assert.equal(await dialog.evaluate(el => el.dispatchEvent(new Event('studio:request-close',{cancelable:true}))), false);
        assert.equal(requests.length, count+1);
        assert.equal(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true);
        return route;
    }
    const dismissed = async (dialog, from) => {
        await page.keyboard.press('Escape');
        await dialog.waitFor({state:'hidden'});
        await page.waitForFunction(el => document.activeElement === el, await from.elementHandle());
    };
    await page.goto(origin);
    const staff = page.locator('[data-management-action]');
    const confirm = page.locator('#management-confirm');
    const apply = confirm.locator('[data-management-confirm]');
    for (let index = 0; index < 2; index++) {
        if (index === 0) {
            await staff.first().click();
        } else {
            // Queue a native close, then open the next person's confirmation in the same turn.
            await staff.evaluateAll(buttons => {
                buttons[0].click();
                document.querySelector('#management-confirm').close();
                buttons[1].focus();
                buttons[1].click();
            });
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
            if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
                path: process.env.DENTA_FOCUS_EVIDENCE + '/staff-' + locale + '.png'
            });
        }
        assert.equal(await confirm.locator('[data-close][autofocus]').evaluate(el => el === document.activeElement),true);
        assert.equal(await confirm.locator('[data-member-name]').textContent(), "ريم O'Neil & <Saleh>");
        assert.equal(await confirm.locator('[data-member-identifier]').textContent(),index?'#2':'one@example.test');
        const route = await pending(confirm, apply, index?'DELETE':'POST', index?'/users/2':'/users/1/toggle-status');
        if (index) await route.abort();
        else {
            assert.deepEqual(route.request().postDataJSON(), {status:0});
            await route.fulfill({status:403,json:{success:false,message:'Permission changed'}});
        }
        const error = confirm.locator('[data-management-error]');
        await error.waitFor();
        assert.equal(await error.evaluate(el => el === document.activeElement),true);
        assert.equal(await error.innerText(), index?await confirm.getAttribute('data-unknown'):'Permission changed');
        if (!index) {
            assert.equal(await confirm.locator('[data-management-confirm]').isEnabled(),true);
        }
        await dismissed(confirm,staff.nth(index));
    }
    assert.equal(await staff.last().isDisabled(), true);
    await staff.last().evaluate(button => button.click());
    assert.equal(await confirm.isVisible(),false);
    // A second choice supersedes an unfinished financial review, even if the old reply wins the race.
    await page.evaluate(() => {
        window.payoutReplies = {};
        window.StudioSettlement = {
            scope:url => url.includes('/payouts/'),
            fields:() => {},
            forUrl:url => new Promise(resolve => { window.payoutReplies[new URL(url).pathname.split('/')[3]] = resolve; }),
            describe:context => context.transaction_id + ' · ' + context.facts.due + ' ' + context.currency,
        };
        for (const id of ['51','52']) {
            const button = document.createElement('button');
            button.id = 'payout-' + id;
            button.textContent = 'Payout ' + id;
            Object.assign(button.dataset, {managementAction:'', method:'POST', paymentMethod:'cash',
                url:'/finance/payouts/'+id+'/mark-paid',financeUrl:'/finance/7#provider-allocation-'+id,
                memberName:'Provider '+id,
                memberIdentifier:'Invoice '+id, confirm:'Mark paid?'});
            document.body.append(button);
        }
    });
    for (const id of ['51','52']) await page.locator('#payout-'+id).click();
    await page.evaluate(() => {
        for (const id of ['51','52']) window.payoutReplies[id]?.({
            transaction_id:'INV-'+id, facts:{due:id+'.75'}, currency:'ILS'
        });
    });
    await confirm.waitFor();
    if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
        path: process.env.DENTA_FOCUS_EVIDENCE + '/staff-payout-' + locale + '.png'
    });
    assert.equal(await confirm.locator('[data-member-name]').textContent(), 'Provider 52',
        'an obsolete receipt preparation must not open a confirmation for the wrong row');
    assert.match(await confirm.innerText(), /INV-52/);
    assert.match(await confirm.innerText(), /52\.75/);
    assert.equal(await page.locator('[aria-busy="true"]').count(),0);
    const conflict = await pending(confirm,apply,'POST','/finance/payouts/52/mark-paid');
    await conflict.fulfill({status:409,json:{success:false,error:'SETTLEMENT_STALE',message:'Review the payout'}});
    const payoutReview = confirm.locator('[data-command-review]');
    await payoutReview.waitFor();
    assert.equal(await payoutReview.getAttribute('data-destination'),'/finance/7#provider-allocation-52');
    assert.equal(await apply.isVisible(),false);
    assert.equal(await page.locator('#payout-52').isDisabled(),true);
    await page.keyboard.press('Escape');
    await confirm.waitFor({state:'hidden'});

    // Closing a failed submission queues a close event. A new typed confirmation must already be usable.
    await page.evaluate(() => {
        const button = document.createElement('button');
        button.id = 'typed-plan';
        button.textContent = 'Delete plan';
        Object.assign(button.dataset, {managementAction:'', method:'DELETE', url:'/plans/7',requireTyping:'DELETE', confirm:'Review'});
        document.body.append(button);
    });
    await page.locator('#typed-plan').click();
    const typed = page.locator('#management-typed');
    await typed.fill('DELETE');
    const refused = await pending(confirm,apply,'DELETE','/plans/7');
    await refused.fulfill({status:422,json:{success:false,message:'Plan in use'}});
    await confirm.locator('[data-management-error]').waitFor();
    await page.evaluate(() => {
        document.querySelector('#management-confirm').close();
        document.querySelector('#typed-plan').click();
    });
    assert.equal(await typed.isEnabled(), true);
    assert.equal(await typed.inputValue(), '');
    assert.equal(await apply.isDisabled(), true);
    await typed.fill('DELETE');
    assert.equal(await apply.isEnabled(), true);
    await page.keyboard.press('Escape');

    for (const [key,outcome] of [['post','unconfirmed'],['delete','rejected'],['delete','missing'],['delete','success']]) {
        await page.goto(origin);
        const opener = page.locator('[data-dialog="'+key+'-dialog"]');
        const dialog = page.locator('#'+key+'-dialog');
        await opener.click();
        assert.match(await dialog.innerText(), /PT-101/);
        assert.match(await dialog.innerText(), /RX-13/);
        const submit = dialog.locator('[type=submit]');
        const route = await pending(dialog, submit, key.toUpperCase(), '/command/'+key);
        assert.equal(route.request().headers()['x-record-revision'], (key === 'post' ? 'a' : 'b').repeat(64),
            'Confirm only the revision presented at page load');
        if (outcome === 'success') {
            await route.fulfill({json:{success:true}});
            await page.waitForURL(origin+'/done');
            continue;
        }
        if (outcome === 'missing') await route.abort();
        else if (outcome === 'unconfirmed') await route.fulfill({status:503,json:{success:false,unconfirmed:true,message:'Verify first'}});
        else await route.fulfill({status:422,json:{success:false,message:'Invalid change'}});
        const error = dialog.locator('[data-command-error]');
        await error.waitFor();
        assert.equal(await error.evaluate(el => el === document.activeElement),true);
        assert.equal(await submit.isDisabled(),outcome!=='rejected');
        if (outcome !== 'missing') assert.equal(await error.innerText(),outcome==='rejected'?'Invalid change':'Verify first');
        await dismissed(dialog,opener);
        if (outcome === 'unconfirmed') {
            const conflict = page.locator('#delete-dialog [type=submit]');
            assert.equal(await conflict.isDisabled(), true, 'A lost completion must block deletion of the same stale treatment');
        }
        await opener.click();
        assert.equal(await submit.isDisabled(),outcome!=='rejected');
        await dismissed(dialog,opener);
    }
    assert.equal(requests.length,8, 'two membership requests, one payout conflict, one typed rejection and four record submissions');
    // Auth, Permission and Tenant filters return nested JSON without success, even in Arabic.
    const denials = [
        [401, 'unauthenticated', 'Authentication required.', 'session'],
        [401, 'account_disabled', 'User account is disabled.', 'disabled'],
        [422, 'tenant_context_missing', 'Tenant context required.', 'context'],
        [403, 'forbidden', 'Forbidden.', 'forbidden'],
        [403, 'tenant_context_changed', 'The clinic or signed-in account has changed.', 'context'],
    ];
    for (const member of [false, true]) {
        for (const [status, code, message, label] of denials) {
            await page.goto(origin);
            const dialog = member ? confirm : page.locator('#delete-dialog');
            const opener = member ? staff.first() : page.locator('[data-dialog="delete-dialog"]');
            const submit = member ? apply : dialog.locator('[type=submit]');
            await opener.click();
            const route = await pending(dialog, submit, member?'POST':'DELETE', member?'/users/1/toggle-status':'/command/delete');
            await route.fulfill({status, json:{error:{code, message}}});
            const error = dialog.locator('[role=alert]');
            await error.waitFor();
            const actual = await error.innerText();
            assert.equal(actual, await dialog.getAttribute('data-'+label), code);
            if (locale === 'ar') assert.match(actual, /[\u0600-\u06ff]/);
            assert.equal(await submit.isDisabled(),true);
            assert.equal(await dialog.locator('[data-command-review]').isVisible(),true);
            assert.equal(await error.evaluate(el => document.activeElement === el),true);
            await dismissed(dialog,opener);
        }
    }
    await page.goto(origin+'/?tab=profile&retry='+('a'.repeat(32))+'#post');
    const complete = page.locator('#post-dialog');
    await page.locator('[data-dialog="post-dialog"]').click();
    const route = await pending(complete, complete.locator('[type=submit]'), 'POST', '/command/post');
    await route.fulfill({status:409, json:{success:false, requires_review:true, message:'Review the updated record'}});
    const review = complete.locator('[data-command-review]');
    await review.waitFor();
    assert.equal(await complete.locator('[data-command-error]').innerText(), 'Review the updated record');
    assert.equal(await page.locator('[data-record-command] [type=submit]:enabled').count(),0);
    await Promise.all([page.waitForEvent('load'),review.click()]);
    assert.equal(page.url(), origin+'/?tab=profile#post');
    assert.equal(await page.locator('[data-record-command] [type=submit]:enabled').count(),2);
    assert.equal(requests.length,9 + 2 * denials.length, 'Review must not replay a command');
    for (const status of [200,404]) {
        const count = requests.length;
        await page.goto(origin+'/detail');
        const dialog = page.locator('#delete-dialog');
        await page.locator('[data-dialog="delete-dialog"]').click();
        const remove = await pending(dialog, dialog.locator('[type=submit]'), 'DELETE', '/command/delete');
        await remove.fulfill({status, json:{success:false, requires_review:true, unavailable:true, message:'Gone'}});
        await dialog.locator('[data-command-review]').click();
        await page.waitForURL(origin+'/done');
        assert.equal(requests.length, count+1, 'A missing record cannot trigger a second removal');
    }
    // Finishing reloads the current record. Successful deletion replaces the stale history entry.
    await page.goto(origin+'/treatment/7');
    await page.locator('[data-dialog="post-dialog"]').click();
    const finish = await pending(complete, complete.locator('[type=submit]'), 'POST', '/command/post');
    await Promise.all([page.waitForEvent('load'),finish.fulfill({json:{success:true}})]);
    assert.equal(page.url(),origin+'/treatment/7');
    assert.equal(await complete.isVisible(),false);
    await page.goto(origin+'/list');
    await page.goto(origin+'/detail');
    const removeDialog = page.locator('#delete-dialog');
    await page.locator('[data-dialog="delete-dialog"]').click();
    const deleted = await pending(removeDialog, removeDialog.locator('[type=submit]'), 'DELETE', '/command/delete');
    await deleted.fulfill({json:{success:true}});
    await page.waitForURL(origin+'/done');
    await page.goBack();
    assert.equal(page.url(),origin+'/list');

    const phoneDialog = page.locator('#patient-whatsapp');
    const phoneOpen = page.locator('[data-dialog="patient-whatsapp"]');
    const input = page.locator('#patient-wa-number');
    const problem = page.locator('#patient-wa-error');
    const save = phoneDialog.locator('[type=submit]');
    const phonePath = '/patient/22/whatsapp-identity';
    assert.equal(markup.includes('PRIVATE_TEST'),false);
    for (const outcome of ['denied','stale','lost','mismatch','unreadable','no-stamp','success']) {
        await page.goto(origin+'/patient/22');
        const before = requests.length;
        await phoneOpen.click();
        assert.match(await phoneDialog.innerText(),/PT-108/);
        assert.equal(await input.evaluate(el=>document.activeElement===el),true);
        await input.fill('٠٠٠۰oops12345');
        assert.equal(await save.isEnabled(),true);
        await save.click();
        assert.equal(await input.getAttribute('aria-invalid'),'true');
        assert.equal(await input.evaluate(el=>document.activeElement===el),true);
        assert.equal(await problem.innerText(),await phoneDialog.locator('form').getAttribute('data-invalid'));
        assert.equal(requests.length,before);
        await dismissed(phoneDialog, phoneOpen);
        await phoneOpen.click();
        assert.equal(await input.inputValue(),'+1110000000');
        assert.equal(await problem.isVisible(),false);
        await input.fill('+١١١ (۱٢۳) ٤٥-۶٧');
        const contact = await pending(phoneDialog,save,'POST',phonePath);
        assert.equal(contact.request().headers()['x-requested-with'],'XMLHttpRequest');
        assert.match(contact.request().postData(),/name="wa_number"\s+\+1111234567\s/);
        assert.match(contact.request().postData(),/name="example"\s+stub\s/);
        assert.match(contact.request().postData(),/name="record_revision"\s+c{64}\s/);
        assert.equal(await phoneDialog.locator('[data-wa-detach]').isVisible(), true);
        assert.equal(await input.isEditable(),false);
        if (outcome === 'lost') await contact.abort();
        else if (outcome === 'denied') await contact.fulfill({status:403,json:{error:{code:'tenant_context_changed'}}});
        else if (outcome === 'stale') await contact.fulfill({status:409,json:{success:false,requires_review:true}});
        else if (outcome === 'no-stamp') await contact.fulfill({json:{success:true,wa_number:'+1111234567',stopped:true}});
        else if (outcome === 'unreadable') await contact.fulfill({json:{success:true,wa_number:'+1111234567'}});
        else await contact.fulfill({json:{success:true,wa_number:outcome==='success'?'+1111234567':'+1119999999',stopped:true,record_revision:'d'.repeat(64)}});
        if (outcome === 'success') {
            await phoneDialog.locator('[data-wa-saved]').waitFor();
            await dismissed(phoneDialog,phoneOpen);
            await phoneOpen.click();
            assert.equal(await input.inputValue(),'+1111234567');
            assert.equal(await phoneDialog.locator('[data-wa-detach]').count(),0);
            assert.equal(await phoneDialog.locator('[name=record_revision]').inputValue(),'d'.repeat(64));
            assert.equal(await phoneDialog.locator('[data-wa-current] bdi').innerText(),'+1111234567');
            assert.equal(await phoneDialog.locator('[data-wa-saved]').isVisible(),false);
            assert.equal(await phoneDialog.locator('.form-notice:not([role=alert])').isVisible(),true);
        } else {
            await problem.waitFor();
            assert.equal(await save.isDisabled(),true);
            assert.equal(await problem.innerText(),outcome==='denied'?await phoneDialog.getAttribute('data-context')
                :await phoneDialog.locator('form').getAttribute(outcome==='stale'?'data-stale':'data-unknown'));
            await dismissed(phoneDialog,phoneOpen);
            await phoneOpen.click();
            assert.equal(await save.isDisabled(),true);
            const refresh = phoneDialog.locator('[data-command-review]');
            await Promise.all([page.waitForEvent('load'),refresh.click()]);
        }
        assert.equal(requests.length,before+1);
    }
    for (const stopped of [false,true]) {
        markup = pageMarkup(locale, '', !stopped);
        await page.goto(origin+'/patient/22');
        await phoneOpen.click();
        const status = phoneDialog.locator('[data-wa-current]');
        assert.equal(await status.isVisible(),true,'Keep a provider-only identity visible');
        assert.equal(await status.locator('bdi').innerText(),locale==='ar'?'حساب واتساب مرتبط':'Linked WhatsApp account');
        assert.equal((await phoneDialog.innerText()).includes('PRIVATE_TEST'),false);
        assert.equal(await page.locator('strong[data-wa-stopped]').isVisible(),!stopped);
        await input.fill('1111234567');
        const contact = await pending(phoneDialog,save,'POST',phonePath);
        await contact.fulfill({json:{success:true,wa_number:'+1111234567',stopped,record_revision:'d'.repeat(64)}});
        await phoneDialog.locator('[data-wa-saved]').waitFor();
        assert.equal(await phoneDialog.locator('[data-wa-stopped]').isVisible(),stopped);
        assert.equal(await page.locator('strong[data-wa-stopped]').isVisible(),stopped);
        await dismissed(phoneDialog,phoneOpen);
    }
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(locale, 'staff, record confirmations and patient WhatsApp passed');
}

(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try { for (const locale of ['en','ar']) await verify(browser,locale); }
    finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode=1; });
