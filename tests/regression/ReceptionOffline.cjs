// Synthetic PHP views and intercepted responses only. No listener or database.
const {chromium} = require('playwright-core');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const patients = JSON.parse(execFileSync('php',['tests/_support/fixtures/PatientSearchResults.php']));
const origin = 'http://127.0.0.1:57526';
const render = (name,...args) => execFileSync('php', ['tests/_support/fixtures/'+name+'Presenter.php',...args], {encoding:'utf8'});
const visit = (...args) => render('PatientWorkflow', ...args);
const registration = (...args) => render('RegistrationSearch', ...args);

function parity(locale) {
    for (const status of ['no_show','cancelled','completed','confirmed']) {
        for (const role of ['all','none']) {
            const html = visit(locale,'visit-detail',role,status);
            const links = [...html.matchAll(/href="([^"]+appointment\/create\?[^"]+)"/g)];
            const canRebook = role === 'all' && ['no_show','cancelled'].includes(status);
            assert.equal(links.length, Number(canRebook), status + '/' + role);
            if (canRebook) {
                const url = new URL(links[0][1].replaceAll('&amp;', '&'));
                const expected = [['patient_id','101']];
                if (status === 'no_show') expected.push(['return_to','appointments?view=all&status=recent_missed&page=2']);
                assert.deepEqual([...url.searchParams], expected);
                assert(html.includes(locale === 'ar' ? 'حجز موعد جديد' : 'Book a new appointment'));
            }
        }
    }
    for (const type of ['visit-detail','visit-exam']) for (const role of ['all','none']) {
        const html = variant => visit(locale,type,role,variant)
            .replace(/name="print_request" value="[a-f0-9]{32}"/g,'name="print_request"');
        const before = html('stock');
        assert.equal(before, html('missing'));
        assert.equal(before.includes('treatment/create?'),role==='all');
        assert.equal(before.includes('data-clinical-print'),type==='visit-detail'||role==='all');
    }
}

async function enlargedControls(page,locale,anchor,scope) {
    const viewport = page.viewportSize();
    await page.setViewportSize({width:320,height:640});
    assert.equal(await page.evaluate(() => document.dir), locale === 'ar' ? 'rtl' : 'ltr');
    const size = () => page.locator(anchor).evaluate(el => parseFloat(getComputedStyle(el).fontSize));
    const normal = await size();
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
    assert.equal(await size(), normal * 2);
    const fits = async () => {
        const overflow = await page.locator(scope)
            .evaluateAll(nodes => nodes.filter(el => el.scrollWidth > el.clientWidth + 1)
                .map(el => [el.id || el.className || el.tagName, el.scrollWidth - el.clientWidth]));
        assert.deepEqual(overflow, [], locale + ' 320px at 200% text');
    };
    const focused = async selector => {
        assert(await page.locator(selector).evaluate(el => {
            const r = el.getBoundingClientRect(), style = getComputedStyle(el);
            const ring = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset);
            const x = r.left + r.width / 2;
            return el.matches(':focus-visible') && parseFloat(style.outlineWidth) > 0 &&
                r.left >= ring && r.right <= innerWidth - ring && r.top >= ring && r.bottom <= innerHeight - ring &&
                [r.top + 1, r.bottom - 1].every(y => el.contains(document.elementFromPoint(x, y))) &&
                (!el.matches('.button') || el.scrollWidth <= el.clientWidth + 1);
        }), locale + ' 200% focus or clipping on ' + selector);
    };
    const tabTo = async selector => {
        // Allow for native date segments and the calendar trigger.
        for (let i = 0; i < 8; i++) {
            await page.keyboard.press('Tab');
            if (await page.locator(selector + ':focus').count()) break;
        }
        await focused(selector);
    };
    const fillPatient = async () => {
        for (const [id,value] of Object.entries({first_name:'Demo',last_name:'New',phone:'0590000000',date_of_birth:'1990-01-01'})) {
            await tabTo('#'+id);
            await page.fill('#'+id,value);
        }
        await tabTo('#gender');
        await page.selectOption('#gender','male');
        await tabTo('#optionalEnabled');
    };
    return {viewport,fits,focused,tabTo,fillPatient};
}

async function enlargedIntake(page,locale,respond) {
    const open = '[data-booking-create-open]';
    const {viewport,fits,focused,tabTo,fillPatient} = await enlargedControls(page,locale,open,
        'html, dialog[open], dialog[open] :is(.studio-create-dialog-body, [data-create-success])');
    await fits();
    await page.keyboard.press('Shift+Tab');
    await tabTo(open);
    await page.keyboard.press('Enter');
    await focused('#patientSelect-search');
    await fits();
    await page.keyboard.press('Shift+Tab');
    await focused('[data-booking-patient]');
    await page.keyboard.press('Enter');
    await focused('#first_name');
    await fits();
    await page.keyboard.press('Shift+Tab');
    await focused('#patient-intake-dialog [data-dialog="search-dialog"]');
    await fillPatient();
    await tabTo('#patient-intake-form button[type=submit]');
    respond({success:true,patient_id:9017});
    await page.keyboard.press('Enter');
    await page.waitForSelector('[data-booking-confirmation]:visible');
    await focused('[data-booking-patient]');
    await tabTo('#appointmentType');
    await page.selectOption('#appointmentType','consultation');
    for (const id of ['providerSelect','roomSelect','appointmentDate','duration','appointmentTime']) await tabTo('#'+id);
    await page.selectOption('#appointmentTime','10:00');
    await tabTo('#booking-create-dialog button[type=submit]');
    respond({success:true,id:802});
    await page.keyboard.press('Enter');
    await page.waitForSelector('#booking-create-dialog [data-create-success]:focus');
    await fits();
    for (const action of ['record','another','close']) await tabTo('#booking-create-dialog [data-create-success] [data-intake-'+action+']');
    await page.keyboard.press('Enter');
    await focused(open);
    await page.setViewportSize(viewport);
}

async function enlargedRegistration(page,locale,action,back) {
    const pairedNames = () => page.evaluate(() => document.getElementById('first_name').offsetTop === document.getElementById('last_name').offsetTop);
    assert(await pairedNames(),locale + ' paired names at normal text');
    const {viewport,fits,focused,tabTo,fillPatient} = await enlargedControls(page,locale,'#optionalEnabled',
        'html, .toolbar, .toolbar-actions, main, main *');
    const dismiss = async opener => {
        // Native focus returns before the queued close handler restores the opener again.
        await page.locator('dialog[open]').evaluate(dialog => {
            window.registrationDialogClosed = false;
            dialog.addEventListener('close', () => { window.registrationDialogClosed = true; }, {once:true});
        });
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => window.registrationDialogClosed);
        await focused(opener);
    };
    await fits();
    assert(!await pairedNames(),locale + ' stacked names at 200% text');
    assert(await page.locator('.form-field--date').evaluate(field => field.offsetWidth === field.parentElement.clientWidth),
        locale + ' room for date segments and calendar at 200% text');
    await tabTo('.toolbar .language-switch');
    await tabTo('.toolbar .avatar');
    await tabTo('.registration-heading .button');
    const search = '.registration-basics [data-dialog="search-dialog"]';
    await tabTo(search);
    await page.keyboard.press('Enter');
    await focused('#patient-search');
    await dismiss(search);
    await fillPatient();
    await page.keyboard.press('Enter');
    await fits();
    await tabTo('#email');
    await page.fill('#email','a@demo.test');
    await page.keyboard.press('Shift+Tab');
    await focused('#optionalEnabled');
    await page.keyboard.press('Enter');
    await tabTo('[value=save_only]');
    await page.keyboard.press('Tab');
    await focused('[value=save_and_book]');
    await page.keyboard.press('Tab');
    await focused('[data-form-cancel]');
    await page.keyboard.press('Enter');
    await tabTo('[data-discard-stay]');
    await tabTo('[data-discard-confirm]');
    await dismiss('[data-form-cancel]');
    await page.keyboard.press('Shift+Tab');
    if (action === 'save_only') await page.keyboard.press('Shift+Tab');
    await focused('[value=' + action + ']');
    const [result] = await Promise.all([page.waitForResponse(origin+'/patient/store'),page.keyboard.press('Enter')]);
    const data = new URLSearchParams(result.request().postData());
    assert.deepEqual(data.getAll('post_submit_action'),[action]);
    assert.equal(data.get('return_to') || '',back);
    assert.equal(data.get('email'),'a@demo.test');
    await page.setViewportSize(viewport);
}

async function check(browser,locale,width) {
    const page = await browser.newPage({offline:true,serviceWorkers:'block',viewport:{width,height:840}});
    page.setDefaultTimeout(3000);
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    let html, posts=0, response, patientSearch;
    const writes = [];
    await page.route('**/*',route=>{
        const url=new URL(route.request().url());
        if(url.origin!==origin) return route.abort();
        if(url.pathname==='/' || url.pathname==='/appointment/create') return route.fulfill({contentType:'text/html;charset=utf-8',body:html});
        if(/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
        if(['/treatment/create','/treatment/301/edit'].includes(url.pathname) && url.searchParams.get('lookup')==='stock'){
            const second = url.searchParams.get('page')==='2';
            const search = url.searchParams.get('q');
            const text = locale==='ar' ? 'علبة' : 'Box';
            return route.fulfill({json:{results:[{id:second?6:5,text:text+' · 10',price:'2.50'}],
                pagination:{more:!second && !search}}});
        }
        if(url.pathname==='/api/search/patients') return route.fulfill(patientSearch ? patientSearch(url) : {json:patients});
        if(url.pathname==='/appointment/available-time-slots') return route.fulfill({json:[{value:'10:00',display:'10:00'},{value:'11:00',display:'11:00'}]});
        if(url.pathname==='/appointment/store' || url.pathname==='/patient/store'){
            assert.equal(route.request().method(),'POST');
            const body = route.request().postData();
            const field = key => body.split('name="'+key+'"\r\n\r\n')[1]?.split('\r\n')[0];
            writes.push([url.pathname,field('patient_id'),field('appointment_time')]);
            posts++;
            return route.fulfill(response);
        }
        return route.abort();
    });
    const load=async body=>{html=body;await page.goto(origin);};
    if ([390,768,1366].includes(width)) {
        const draft = execFileSync('php',['tests/standalone/TreatmentRecovery.php',locale,'recovery','render'],{encoding:'utf8'});
        await load(`<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}">
          <link rel="stylesheet" href="/assets/css/studio.css"><body class="studio">${draft}</body></html>`);
        const patient = page.locator('#patientSelect-search');
        const fields = () => patient.evaluate(el => {
            const data = new FormData(el.form);
            return [data.get('patient_id'), data.get('description'), data.get('usage_notes')];
        });
        const notes = [locale==='ar'?'حشو':'Fill','<draft>'];
        assert.deepEqual(await fields(), ['',...notes]);
        await page.locator('[role=alert] a[href="#treatment-patient"]').press('Enter');
        await page.waitForSelector('#treatment-patient:focus');
        await page.keyboard.press('Tab');
        assert(await patient.evaluate(el => el===document.activeElement && !el.validity.valid));
        await patient.fill('Test');
        await page.locator('#patientSelect-options [role=option]').first().waitFor();
        await patient.press('ArrowDown');
        await patient.press('ArrowDown');
        await patient.press('Enter');
        assert((await patient.inputValue()).includes('PAT9001'));
        assert.deepEqual(await fields(), ['102',...notes]);
        assert.match(await page.inputValue('#usage-total-0'), /7[.]00/);
        assert.equal(await page.inputValue('#usage-item-1'),'');
        const stock = page.locator('#usage-item-1-search');
        const warning = page.locator('#usage-unavailable-1');
        assert(await warning.isVisible());
        assert.equal(await stock.getAttribute('aria-describedby'),'usage-unavailable-1');
        assert((await warning.textContent()).includes(locale==='ar'?'اختر صنفًا آخر':'Choose another item'));
        await stock.focus();
        await page.locator('#usage-item-1-options [role=option]').waitFor();
        await Promise.all([page.waitForResponse(r=>r.url().includes('page=2')),stock.press('PageDown')]);
        await page.locator('#usage-item-1-options [role=option]').waitFor();
        await stock.press('ArrowDown');
        await stock.press('Enter');
        assert.equal(await page.inputValue('#usage-item-1'),'6');
        assert(await warning.isHidden());
        assert.equal(await stock.getAttribute('aria-describedby'),null);
        assert.match(await page.inputValue('#usage-total-1'), /17[.]50/);
        assert.deepEqual(await fields(), ['102',...notes]);
    }
    // Start after the calendar has supplied a slot. Count choices separately from typing or physical taps.
    const slot = visit(locale, 'visit-create', 'all', 'slot');
    const calendar = 'appointment/calendar?date=2030-06-17';
    html = `<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}"><head>
        <link rel="stylesheet" href="/assets/css/studio.css"></head><body class="studio">
        <main id="studio-workspace">${slot}</main></body></html>`;
    await page.goto(origin + '/appointment/create?appointment_date=2030-06-17&appointment_time=10:00&return_to=' + encodeURIComponent(calendar));
    const slotForm = page.locator('form[action$="/appointment/store"]');
    const patient = slotForm.locator('#patientSelect-search');
    const chosen = slotForm.locator('[role=option]').filter({hasText:'PAT9001'});
    await patient.click();
    await patient.fill('000');
    await chosen.click();
    await slotForm.locator('#appointmentType').selectOption('consultation');
    await page.waitForFunction(() => document.querySelector('#appointmentTime').value === '10:00');
    const url = origin + '/appointment/store';
    await page.route(url, route=>route.fulfill({status:204}), {times:1});
    const [sent] = await Promise.all([page.waitForRequest(url), slotForm.locator('button[type=submit]').click()]);
    assert.equal(sent.method(), 'POST');
    const posted = new URLSearchParams(sent.postData());
    for (const [key, value] of Object.entries({patient_id:'102', provider_user_id:'7', room_id:'3',
        appointment_type:'consultation', appointment_date:'2030-06-17', appointment_time:'10:00', duration:'30', return_to:calendar})) {
        assert.deepEqual(posted.getAll(key), [value], key);
    }
    console.log('Free slot',locale,width,'patient, type, confirm');

    if (width === 390) {
        const bookingPage = visit(locale, 'visit-create');
        assert.doesNotMatch(bookingPage, /jquery|select2@/i);
        let expired = false;
        const queries = [];
        patientSearch = url => {
            if (expired) return {status:401, json:{error:'expired'}};
            const query = Object.fromEntries(url.searchParams);
            if (query.q !== 'Test') return {json:patients};
            queries.push(query);
            const first = query.page === '1';
            return {json:{results:[patients.results[first ? 0 : 1]], pagination:{more:first}}};
        };
        html = `<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}"><head>
          <script src="/assets/js/search-recovery.js"></script></head><body class="studio">` + bookingPage + '</body></html>';
        await page.goto(origin + '/appointment/create');
        await require('./SessionPicker.cjs')(page, () => { expired = true; });
        expired = false;
        const picker = page.locator('#patientSelect-search');
        const options = page.locator('#patientSelect-options [role=option]');
        await picker.fill('Test');
        await options.filter({hasText:'PAT9002'}).waitFor();
        await picker.press('PageDown');
        await options.filter({hasText:'PAT9001'}).waitFor();
        assert.deepEqual(queries, ['1','2'].map(page => ({q:'Test', limit:'5', page})));
        await picker.press('ArrowDown');
        await picker.press('Enter');
        assert.equal(await page.inputValue('#patientSelect'), '102');
        assert.match(await picker.inputValue(), /PAT9001/);
        patientSearch = null;
    }
    const focus=async selector=>assert(await page.locator(selector).evaluate(e=>e===document.activeElement),selector);
    for (const type of ['visit','visit-calendar','dashboard']) {
        const dashboard = type === 'dashboard';
        if (!dashboard) {
            const restricted = visit(locale,type,'book-only');
            assert(restricted.includes('data-booking-create-open') && !restricted.includes('data-booking-patient') &&
                !restricted.includes('data-patient-intake-dialog') && restricted.includes('studio-create-dialog.js'));
        }
        const content = dashboard ? render('DashboardTodayTable',locale,'allowed','booking') : visit(locale,type);
        await load(`<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}">
            <meta name="csrf-name" content="csrf_test_name"><meta name="csrf-token" content="synthetic">
            <link rel="stylesheet" href="/assets/css/studio.css"><script defer src="/assets/js/studio.js"></script>
            <body class="studio" id="application"><nav id="studio-nav"></nav><main id="studio-workspace">
            ${content}<script defer src="/assets/js/studio-controls.js"></script></main></body></html>`);
        assert.equal(await page.locator('script[src*="studio-create-dialog.js"]').count(),1);
        assert(await page.evaluate(()=>{
            const ids=[...document.querySelectorAll('[id]')].map(el=>el.id);
            return new Set(ids).size===ids.length;
        }),type);
        const booking = page.locator('#booking-create-dialog');
        const draft = () => booking.locator('form').evaluate(form=>Object.fromEntries(new FormData(form)));
        const intake = page.locator('#patient-intake-dialog');
        const add = booking.locator('[data-booking-patient]');
        const register = async id => {
            for(const [key,value] of Object.entries({first_name:'Demo',last_name:'New',phone:'0590000000',date_of_birth:'1990-01-01'}))
                await intake.locator('#'+key).fill(value);
            await intake.locator('#gender').selectOption('male');
            response={json:{success:true,patient_id:id}};
            await intake.locator('button[type=submit]').press('Enter');
        };
        const open = page.locator('[data-booking-create-open]');
        await open.press('Enter');
        await page.selectOption('#appointmentType','consultation');
        await page.selectOption('#appointmentTime','10:00');
        await page.fill('#booking-notes','Draft');
        await page.fill('#patientSelect-search','Test');
        await page.waitForSelector('#patientSelect-options [role=option]');
        await page.locator('#patientSelect-search').press('ArrowDown');
        await page.keyboard.press('Enter');
        const before = await draft();
        assert(before.patient_id);
        const start = writes.length;
        for (const cancel of ['escape','discard']) {
            await add.press('Enter');
            await focus('#first_name');
            assert(await booking.isVisible() && await intake.locator('footer>a').isHidden());
            if (cancel==='escape') await page.keyboard.press('Escape');
            else {
                await page.fill('#first_name','Discard');
                await intake.locator('footer [data-intake-close]').press('Enter');
                await intake.locator('[data-intake-discard]').press('Enter');
            }
            await page.waitForSelector('[data-booking-patient]:focus');
            assert.deepEqual(await draft(),before);
        }
        await add.press('Enter');
        assert.equal(await page.inputValue('#first_name'),'');
        await register(9017);
        await page.waitForSelector('[data-booking-confirmation]:visible');
        await focus('[data-booking-patient]');
        const confirmed = {...before,patient_id:'9017'};
        assert.deepEqual(await draft(),confirmed);
        assert.deepEqual(writes.slice(start),[['/patient/store',undefined,undefined]]);
        const submit = booking.locator('button[type=submit]');
        response={status:422,json:{success:false,code:'SLOT_UNAVAILABLE',message:'Choose another time'}};
        await submit.press('Enter');
        await booking.locator('[data-create-feedback]').waitFor().catch(async error => {
            console.error(type,locale,width,writes.slice(start),await draft(),errors);
            throw error;
        });
        assert.deepEqual(await draft(),confirmed);
        await page.selectOption('#appointmentTime','11:00');
        response={json:{success:true,id:802}};
        await submit.press('Enter');
        await booking.locator('[data-create-success]').waitFor();
        assert.deepEqual(writes.slice(start),[['/patient/store',undefined,undefined],
            ['/appointment/store','9017','10:00'],['/appointment/store','9017','11:00']]);
        await page.keyboard.press('Escape');
        await booking.waitFor({state:'hidden'});
        if (dashboard) {
            const saved = await draft();
            await page.locator('a[data-patient-create-open]').press('Enter');
            assert(await intake.locator('footer>a').isVisible());
            await register(9018);
            await intake.locator('[data-create-success]').waitFor();
            assert.deepEqual(await draft(),saved);
            await page.keyboard.press('Escape');
        }
        await open.press('Enter');
        assert.equal((await draft()).patient_id,'');
        assert(await booking.locator('[data-booking-confirmation]').isHidden());
    }
    const styles=names=>names.map(n=>`<link rel="stylesheet" href="/assets/css/studio${n}.css">`).join('');
    for (const type of ['visit','visit-all','visit-empty']) {
        await load(`<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}">
          ${styles(['','-theme','-workspace','-scale'])}<body class="studio"><main class="canvas">
          ${visit(locale,type,type==='visit-empty'?'none':'all')}${styles(['-security','-controls'])}
          <script defer src="/assets/js/studio-controls.js"></script>
          <script defer src="/assets/js/studio-grid.js"></script></main></body></html>`);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth &&
            new Set([...document.querySelectorAll('[id]')].map(e=>e.id)).size===document.querySelectorAll('[id]').length),type+' '+width);
        assert.equal(await page.inputValue('#visit-search'),locale==='ar'?'بحث تجريبي':'Demo One');
        const reset=page.locator('.visit-filters + a');
        const cleared=new URL(await reset.getAttribute('href')).searchParams;
        assert.equal(cleared.get('date'),'2026-12-18');
        assert.equal(cleared.get('search'),'');
        assert.equal(cleared.get('status'),'');
        if(type==='visit-empty'){
            assert.equal(await page.locator('[data-booking-create-open],.visit-card,a[href$="/appointment/calendar"]').count(),0);
            continue;
        }
        const all=type==='visit-all';
        const link=all?'[data-record-link]':'.visit-card:visible';
        assert.equal(await page.locator(link).count(),1);
        if(!all) assert.equal(await page.locator('.visit-agenda').isVisible(),width<=768);
        const target=await page.locator('#booking-create-dialog').getAttribute('data-return-context');
        const params=new URL(target,origin).searchParams;
        assert.equal(params.get('search'),locale==='ar'?'بحث تجريبي':'Demo One');
        assert.equal(params.get('status'),'confirmed');
        assert.equal(params.get('page'),all?'2':null);
        for(const href of await page.locator('.visit-card,[data-record-link],a[href*="/301/edit"],[data-booking-create-open]').evaluateAll(a=>a.map(e=>e.href)))
            assert.equal(new URL(href).searchParams.get('return_to'),target);
        await reset.focus();
        await page.keyboard.press('Tab');
        if(all && await page.locator('.grid-scroll:focus').count()) await page.keyboard.press('Tab');
        await focus(link);
        await page.locator('[data-booking-create-open]').press('Enter');
        await page.waitForSelector('#booking-create-dialog[open]');
        if (!all) {
            const input=page.locator('#patientSelect-search');
            await input.fill('000');
            const options=page.locator('#patientSelect-options [role=option]');
            await options.nth(2).waitFor();
            for (const [i,code] of ['PAT9002','PAT9001'].entries()) {
                assert((await options.nth(i).innerText()).includes('اختبار Test (+970 000-0123) · '+String.fromCharCode(0x2066)+code));
                assert(await options.nth(i).evaluate(el=>el.scrollWidth<=el.clientWidth));
            }
            assert((await options.nth(2).innerText()).includes(locale==='ar'?'لا يوجد هاتف':'No phone'));
            const value=()=>input.evaluate(el=>new FormData(el.form).get('patient_id'));
            assert.equal(await value(),'');
            await input.press('ArrowDown');
            await input.press('ArrowDown');
            await input.press('Enter');
            assert.equal(await value(),'102');
            assert((await input.inputValue()).includes('PAT9001'));
            if ([390,768,1366].includes(width)) {
                await page.selectOption('#appointmentType','consultation');
                await page.selectOption('#appointmentTime',{index:1});
                await input.evaluate(el=>{
                    const hint=document.createElement('small');
                    hint.id='existing-help';
                    hint.textContent=el.placeholder;
                    el.after(hint);
                    el.setAttribute('aria-describedby',hint.id);
                });
                const message=locale==='ar'?'راجع اختيار المريض':'Check the selected patient';
                response={status:422,json:{success:false,errors:{patient_id:message,unknown:'<unknown>'}}};
                const submit=page.locator('#booking-create-dialog button[type=submit]');
                const feedback=page.locator('#booking-create-dialog [data-create-feedback]');
                await submit.press('Enter');
                await feedback.waitFor();
                await focus('#booking-create-dialog [data-create-feedback]');
                assert.equal(await feedback.locator('li a').count(),1);
                assert.equal(await feedback.locator('li a').textContent(),message);
                await page.keyboard.press('Tab');
                await page.keyboard.press('Enter');
                await focus('#patientSelect-search');
                assert.equal(await value(),'102');
                assert.equal(await input.getAttribute('aria-invalid'),'true');
                const id=await feedback.locator('li a').getAttribute('id');
                assert(id && (await input.getAttribute('aria-describedby')).split(' ').includes(id));
                response={status:422,json:{success:false,errors:{appointment_type:message}}};
                await submit.press('Enter');
                await feedback.locator('li a[href="#appointmentType"]').waitFor();
                assert.equal(await input.getAttribute('aria-invalid'),null);
                assert.equal(await input.getAttribute('aria-describedby'),'existing-help');
                await page.selectOption('#appointmentType','');
                await page.selectOption('#appointmentTime','');
            }
            await page.locator('#booking-create-dialog .patient-picker-clear:visible').first().click();
        }
        await page.keyboard.press('Escape');
        await page.waitForSelector('#booking-create-dialog:not([open])',{state:'attached'});
        await focus('[data-booking-create-open]');
        if (!all && width === 320) {
            const start = writes.length;
            await enlargedIntake(page,locale,json => { response = {json}; });
            assert.deepEqual(writes.slice(start), [['/patient/store',undefined,undefined],['/appointment/store','9017','10:00']]);
        }
    }
    for (const [role,context] of [['none',''],['all','fixed'],['all','exam'],['all','procedure']])
        assert(!visit(locale,'visit-create',role,context).includes('data-patient-create-open'));
    await load(`<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}">
        <meta name="csrf-name" content="csrf_test_name"><meta name="csrf-token" content="synthetic">
        ${styles(['','-theme','-workspace','-scale'])}<body class="studio"><main class="canvas">
        ${visit(locale,'visit-create')}${styles(['-security','-controls'])}
        <script defer src="/assets/js/studio-controls.js"></script></main></body></html>`);
    assert.equal(await page.textContent('label[for=providerSelect]'),locale==='ar'?'الطبيب *':'Doctor *');
    if (width === 320) {
        assert(await page.evaluate(() => {
            const root = document.documentElement;
            root.style.fontSize = '200%';
            const submit = document.querySelector('[data-unsaved-form] button[type=submit]');
            const fits = root.scrollWidth <= innerWidth && submit.scrollWidth <= submit.clientWidth + 1;
            root.style.removeProperty('font-size');
            return fits;
        }), locale + ' standalone booking at 200% text');
    }
    const add = page.locator('[data-booking-patient]');
    assert(await page.evaluate(() => {
        const ids = [...document.querySelectorAll('[id]')].map(e=>e.id);
        const global = document.createElement('a');
        global.setAttribute('data-patient-create-open','');
        document.body.append(global);
        return new Set(ids).size === ids.length && global.dispatchEvent(new MouseEvent('click',{bubbles:true,cancelable:true}));
    }));
    const draft = () => page.locator('[data-unsaved-form]').evaluate(form=>Object.fromEntries(new FormData(form)));
    await page.selectOption('#appointmentType','consultation');
    await page.selectOption('#appointmentTime','10:00');
    await page.fill('#patientSelect-search','Test');
    await page.waitForSelector('#patientSelect-options [role=option]');
    await page.locator('#patientSelect-search').press('ArrowDown');
    await page.keyboard.press('Enter');
    const before = await draft();
    assert(before.patient_id && before.notes === 'Recovered booking');
    const count = posts;
    await add.press('Enter');
    await focus('#first_name');
    assert.equal(await page.inputValue('#notes'),'');
    await page.fill('#first_name','Discard');
    await page.keyboard.press('Escape');
    await page.locator('[data-intake-discard]').press('Enter');
    await page.waitForSelector('[data-booking-patient]:focus');
    assert.deepEqual(await draft(),before);
    await add.press('Enter');
    for(const [id,value] of Object.entries({first_name:'Demo',last_name:'New',phone:'0590000000',date_of_birth:'1990-01-01'}))
        await page.fill('#'+id,value);
    await page.selectOption('#gender','male');
    const save = page.locator('#patient-intake-form button[type=submit]');
    response={json:{success:false,db_errors:{phone:'Check phone'},csrf_token:'retry'}};
    await save.press('Enter');
    await page.waitForSelector('#intake-feedback a[href="#phone"]');
    assert.deepEqual(await draft(),{...before,csrf_test_name:'retry'});
    const shared = page.locator('#confirm_shared_phone');
    assert(!await shared.isVisible());
    response={json:{success:false,errors:{confirm_shared_phone:'Shared number'}}};
    await save.press('Enter');
    const warning = page.locator('#intake-feedback a[href="#confirm_shared_phone"]');
    await warning.press('Enter');
    await focus('#confirm_shared_phone');
    await shared.press('Space');
    assert.equal(await shared.evaluate(c=>new FormData(c.form).get(c.name)), '0590000000');
    await page.fill('#phone','0590000001');
    assert(!await shared.isVisible() && !await shared.isChecked());
    assert.equal(await warning.count(),0);
    assert(await page.isHidden('#intake-feedback'));
    assert.equal(await shared.getAttribute('aria-invalid'),null);
    assert.equal(await shared.getAttribute('aria-describedby'),null);
    await save.press('Enter');
    await warning.press('Enter');
    await shared.press('Space');
    assert.equal(await shared.evaluate(c=>new FormData(c.form).get(c.name)), '0590000001');
    response={json:{success:true,patient_id:9017,csrf_token:'rotated'}};
    await save.press('Enter');
    await page.waitForSelector('[data-booking-confirmation]:visible');
    await focus('[data-booking-patient]');
    assert.deepEqual(await draft(),{...before,patient_id:'9017',csrf_test_name:'rotated'});
    assert.equal(await page.inputValue('#patientSelect-search'),'Demo New · #9017');
    assert.equal(posts,count+4);
    assert.equal(page.url(),origin+'/');
    assert.equal(await add.getAttribute('aria-describedby'),'booking-confirmation');
    if (width === 390) {
        const confirmed = await draft();
        await add.press('Enter');
        for(const [id,value] of Object.entries({first_name:'Demo',last_name:'Other',phone:'0590000001',date_of_birth:'1990-01-01'}))
            await page.fill('#'+id,value);
        await page.selectOption('#gender','male');
        response={json:{success:true,uncertain:true,patient_id:9018}};
        await save.press('Enter');
        await page.waitForSelector('#intake-feedback [data-create-reconcile]:focus');
        await save.evaluate(button=>button.form.requestSubmit());
        assert(await save.isDisabled());
        assert.deepEqual(await draft(),confirmed);
        assert.equal(posts,count+5);
    }
    for(const [access,back,action] of [['denied','','save_only'],['allowed','','save_only'],['allowed','appointment/create','save_and_book']]){
        await load(registration(locale,'fullshell','allowed','allowed',access,back));
        assert.equal(await page.locator('[name=post_submit_action].primary').getAttribute('value'),action);
        assert.equal(await page.locator('[value=save_and_book]').count(),Number(access==='allowed'));
        if (width===320 && access==='allowed') {
            response={status:204};
            await enlargedRegistration(page,locale,action,back);
        }
    }
    html=visit(locale,'treatment-reopen');
    await page.goto(origin+'/?status=active&retry='+('a'.repeat(32)));
    await focus('[data-native-errors]');
    await page.keyboard.press('Escape');
    html='<main>Registry</main>';
    await Promise.all([
        page.waitForURL(origin+'/?status=active'),
        page.locator('[data-native-confirm-discard]:visible').click()
    ]);
    await load(visit(locale,'treatment-reopen'));
    await focus('[data-native-errors]');
    const originalPatient=await page.inputValue('#patientSelect');
    assert(originalPatient);
    await page.keyboard.press('Tab');
    await focus('[data-native-errors] a');
    await page.keyboard.press('Enter');
    await focus('#patientSelect-search');
    assert.equal(await page.getAttribute('#patientSelect-search','aria-invalid'),'true');
    assert.equal(await page.inputValue('#patientSelect'),originalPatient);
    await page.locator('#usageEnabled').press('Space');
    await page.locator('#addUsageItem').press('Enter');
    const item = page.locator('#usage-item-1-search');
    await focus('#usage-item-1-search');
    const term = locale==='ar'?'علبة':'Box';
    await Promise.all([page.waitForResponse(r=>new URL(r.url()).searchParams.get('q')===term),item.fill(term)]);
    await page.locator('#usage-item-1-options [role=option]').waitFor();
    await item.press('ArrowDown');
    await item.press('Enter');
    await page.fill('#usage-quantity-1','3');
    assert.match(await page.textContent('#usageGrandTotal'),/7[.]50/);
    await page.locator('[data-remove-usage]').first().press('Enter');
    await page.locator('[data-remove-usage]').press('Enter');
    assert.equal(await item.inputValue(),'');
    await page.locator('#addUsageItem').press('Enter');
    await page.evaluate(()=>document.getElementById('treatment-form').reset());
    assert.equal(await page.locator('.item-select').count(),1);
    assert(await page.isHidden('#usageSection'));
    await load(registration(locale,'fullshell','allowed','allowed','allowed','','errors'));
    assert.equal(await page.getAttribute('#optionalEnabled','aria-expanded'),'false');
    const summary = page.locator('[aria-labelledby=form-error-title]');
    const duplicate = summary.locator('a[href="#confirm_shared_phone"]');
    await duplicate.press('Enter');
    await focus('#confirm_shared_phone');
    await page.fill('#phone','0590000002');
    assert.equal(await duplicate.count(),0);
    assert.equal(await page.getAttribute('#confirm_shared_phone','aria-invalid'),null);
    assert.equal(await page.getAttribute('#confirm_shared_phone','aria-describedby'),null);
    await summary.locator('a[href="#email"]').press('Enter');
    await focus('#email');
    assert.equal(await page.getAttribute('#optionalEnabled','aria-expanded'),'true');
    await page.locator('#optionalEnabled').press('Enter');
    const switchLink = summary.locator('a[href="#alert_diabetes"]');
    await switchLink.press('Enter');
    await focus('#alert_diabetes');
    assert.equal(await page.getAttribute('#alert_diabetes','aria-invalid'),'true');
    assert.equal(await page.getAttribute('[type=hidden][name=alert_diabetes]','aria-invalid'),null);
    assert.equal(await page.isChecked('#alert_diabetes'),false);
    assert((await page.getAttribute('#alert_diabetes','aria-describedby')).split(' ').includes(await switchLink.getAttribute('id')));
    for(const status of [401,403,500]){
        await load(registration(locale,'dialog')+'<script defer src="/assets/js/studio-controls.js"></script>');
        await page.locator('[data-patient-create-open]').press('Enter');
        for(const [id,value] of Object.entries({first_name:'Demo',last_name:'Test',phone:'0590000000',date_of_birth:'1990-01-01'}))
            await page.locator('#'+id).fill(value);
        await page.selectOption('#gender','male');
        const submit=page.locator('[data-studio-create-dialog] button[type=submit]');
        const count=posts;
        response={json:{success:false,db_errors:{phone:'Check phone'}}};
        await submit.press('Enter');
        await page.waitForSelector('#intake-feedback a[href="#phone"]');
        await focus('#intake-feedback');
        await page.keyboard.press('Tab');
        await page.keyboard.press('Enter');
        await focus('#phone');
        assert.equal(await page.getAttribute('#optionalEnabled','aria-expanded'),'false');
        assert.equal(await page.getAttribute('#phone','aria-describedby'),await page.getAttribute('#intake-feedback li a','id'));
        assert.equal(await page.getAttribute('#phone','aria-invalid'),'true');
        assert.equal(await page.inputValue('#first_name'),'Demo');
        await page.fill('#phone','0590000001');
        response={status,json:{success:false,uncertain:status===500,db_errors:{phone:'ignored'}}};
        await submit.press('Enter');
        await page.waitForSelector('[data-studio-create-dialog]:not([aria-busy]) #phone:disabled');
        await submit.evaluate(e=>e.form.requestSubmit());
        assert.equal(posts,count+2);
        assert(await submit.isDisabled());
    }
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS',locale,width);
}

(async()=>{
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for(const locale of ['en','ar']){
            parity(locale);
            for(const width of [320,390,768,769,1366]) await check(browser,locale,width);
        }
    } finally {await browser.close();}
})();
