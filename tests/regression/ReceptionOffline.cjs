// Synthetic PHP views and intercepted responses only. No listener or database.
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const patients = JSON.parse(execFileSync('php',['tests/_support/fixtures/PatientSearchResults.php']));
const origin = 'http://127.0.0.1:57526';
const render = (name,...args) => execFileSync('php', ['tests/_support/fixtures/'+name+'Presenter.php',...args], {encoding:'utf8'});
const visit = (...args) => render('PatientWorkflow', ...args);
const registration = (...args) => render('RegistrationSearch', ...args);

const stagedPatient = {success:true,pending_patient:'new-'+'a'.repeat(32),registration_key:'b'.repeat(32)};
async function chooseResources(page, tabTo) {
    for (const [selector,id] of [['#providerSelect','7'],['#roomSelect','3']]) {
        if (tabTo) await tabTo(selector);
        assert.equal(await page.inputValue(selector),'');
        await page.selectOption(selector,id);
    }
}

function arrivalLabel(locale, queued) {
    if (queued) return locale === 'ar' ? 'إضافة إلى الانتظار' : 'Add to queue';
    return locale === 'ar' ? 'تسجيل وصول المريض' : 'Record arrival';
}

// A native Save and book redirect must be submittable with scripting disabled.
async function nativeBooking(browser, locale) {
    const page = await browser.newPage({javaScriptEnabled:false, viewport:{width:390,height:844}});
    try {
        const html = visit(locale,'visit-create','all','fixed');
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== origin) return route.abort();
            if (url.pathname === '/appointment/create') return route.fulfill({contentType:'text/html',body:html});
            if (url.pathname === '/appointment/store' && route.request().method()==='POST') return route.fulfill({status:200,body:'Received'});
            if (/^\/assets\/css\/[\w-]+\.css$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
            return route.abort();
        });
        await page.goto(origin+'/appointment/create');
        const nativeTime = page.locator('input[type=time][name=appointment_time]');
        assert(await nativeTime.isVisible() && await nativeTime.isEnabled());
        assert.equal(await page.locator('[name=appointment_time]').count(),1);
        assert.equal(await nativeTime.getAttribute('id'),'appointmentTime');
        await page.selectOption('#appointmentType','consultation');
        await chooseResources(page);
        await page.fill('#appointmentDate','2030-06-17');
        await nativeTime.fill('10:15');
        assert.equal(await page.locator('.booking-form :invalid').count(),0);
        const [request] = await Promise.all([
            page.waitForRequest(origin+'/appointment/store'),
            page.locator('.booking-form button[type=submit]').click(),
        ]);
        const data = new URLSearchParams(request.postData());
        for (const [key,value] of Object.entries({patient_id:'101',room_id:'3',provider_user_id:'7',
            appointment_date:'2030-06-17',appointment_time:'10:15'})) assert.deepEqual(data.getAll(key),[value]);
    } finally { await page.close(); }
}

function parity(locale) {
    for (const queued of [true, false]) {
        const dialog = visit(locale,'visit-empty','book-only',queued ? 'queue' : 'direct');
        const input = dialog.match(/<input[^>]+id="bookingWalkIn"[^>]*>/)?.[0];
        assert(input?.includes('data-queue-ready="' + Number(queued) + '"'));
        assert(input.includes('data-save="' + arrivalLabel(locale,queued) + '"'), 'walk-in title and submit label');
        const label = queued ? (locale === 'ar' ? 'عرض المريض المنتظر' : 'View waiting patient')
            : (locale === 'ar' ? 'عرض الزيارة' : 'View visit');
        assert(dialog.includes('data-intake-record data-arrival="' + label + '"'), 'walk-in destination');
    }
    const booking = visit(locale, 'visit-create');
    const [button] = booking.match(/<button\b[^>]*\sdata-booking-patient(?=[\s>])[^>]*>/g) || [];
    assert.match(button, /\shidden(?=[\s>])/);
    assert.match(button, /\sdata-pending-arrival="[^"]+"/);
    assert.match(button, /\sdata-pending-intake="[^"]+"/);
    const manual = visit(locale, 'visit-create', 'create-only');
    assert.match(manual, /<input\b(?=[^>]*\stype="time")(?=[^>]*\sid="appointmentTime")(?=[^>]*\srequired\b)[^>]*>/);
    assert.doesNotMatch(manual, /\sdata-booking-patient(?=[\s>])|name="walk_in"/);
    const intakeLink = /<noscript><a [^>]*href="([^"]*\/patient\/create\?return_to=[^"]+)"/;
    const fallback = new URL(booking.match(intakeLink)[1]);
    const day = booking.match(/<input[^>]+name="appointment_date"[^>]+value="(\d{4}-\d\d-\d\d)"/)[1];
    assert.deepEqual([...fallback.searchParams],[['return_to','appointment/create?date='+day]]);
    assert.doesNotMatch(visit(locale, 'visit-create', 'book-only'), /patient\/create\?return_to=/);
    const treatmentIds = html => [...html.matchAll(/treatment\/create\?examination_id=(\d+)/g)].map(match => match[1]);
    const exams = (variant, role='all') => visit(locale, 'visit-detail', role, variant);
    assert.deepEqual(treatmentIds(exams('contextual')), []);
    assert(exams('contextual').includes('examination/create?patient_id=101&amp;appointment_id=301'));
    assert.deepEqual(treatmentIds(exams('mixed-exams')), ['201']);
    assert.deepEqual(treatmentIds(exams('multiple')), ['201', '202']);
    assert.deepEqual(treatmentIds(exams('multiple','treatment-only')), []);
    assert.deepEqual(treatmentIds(exams('mixed-exams','treatment-only')), ['201']);
    assert(!exams('mixed-exams','none').includes('EXAM-203'));
    for (const status of ['no_show','cancelled','completed','confirmed']) {
        for (const role of ['all','none']) {
            const html = visit(locale,'visit-detail',role,status);
            const links = [...html.matchAll(/href="([^"]+appointment\/create\?[^"]+)"/g)];
            const canRebook = role === 'all' && ['no_show','cancelled'].includes(status);
            assert.equal(links.length, Number(canRebook), status + '/' + role);
            if (canRebook) {
                const url = new URL(links[0][1].replaceAll('&amp;', '&'));
                const back = status === 'no_show' ? 'appointments?view=all&status=recent_missed&page=2' : 'appointment/301';
                assert.deepEqual([...url.searchParams], [['rebook_from','301'], ['return_to',back]]);
                assert(html.includes(locale === 'ar' ? 'حجز موعد بديل' : 'Book a replacement'));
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

function keyboardControls(page,locale) {
    const focused = async selector => {
        // Hit-test the painted focus ring after the browser has scrolled the newly focused control.
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
        assert(await page.locator(selector).evaluate(el => {
            const field = el.closest('.studio-date-field,.studio-time-field,.studio-password') || el;
            const r = field.getBoundingClientRect(), style = getComputedStyle(field);
            const input = el.getBoundingClientRect();
            const ring = parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset);
            const x = input.left + input.width / 2;
            return el.matches(':focus-visible') && input.width > 0 && input.height > 0 && style.outlineStyle === 'solid'  && parseFloat(style.outlineWidth) > 0 &&
                r.left >= ring && r.right <= innerWidth - ring && r.top >= ring && r.bottom <= innerHeight - ring &&
                [input.top + 1, input.bottom - 1].every(y => el.contains(document.elementFromPoint(x, y))) &&
                (!el.matches('.button') || el.scrollWidth <= el.clientWidth + 1);
        }), locale + ' focus or clipping on ' + selector + ' ' + JSON.stringify(await page.evaluate(
            () => [document.activeElement.id || document.activeElement.className, document.activeElement.getBoundingClientRect()])));
    };
    const tabTo = async selector => {
        // Allow the primary toolbar links and native date segments.
        for (let i = 0; i < 14; i++) {
            await page.keyboard.press('Tab');
            if (await page.locator(selector + ':focus').count()) break;
        }
        await focused(selector);
    };
    return {focused,tabTo};
}

async function compactIntake(page,locale,nested) {
    const viewport = page.viewportSize();
    await page.setViewportSize({width:390,height:844});
    const form = page.locator(nested ? '#patient-intake-form' : 'form[data-patient-create-form]');
    assert.deepEqual(await form.locator('[required]').evaluateAll(fields => fields.map(field => field.id)),
        ['phone','first_name','last_name','date_of_birth','gender']);
    assert.equal(await form.locator('[type=submit]').count(),nested ? 1 : 2);
    const issues = await form.evaluate(form => {
        const problems = [];
        const grid = form.querySelector('.registration-fields');
        const rect = selector => form.querySelector(selector).getBoundingClientRect();
        const phone = rect('#phone'), first = rect('#first_name'), last = rect('#last_name');
        if (phone.bottom > first.top || Math.abs(phone.width - grid.clientWidth) > 1) problems.push('phone row');
        if (Math.abs(first.top - last.top) > 1) problems.push('name pair');
        for (const el of form.querySelectorAll('[required], .studio-date-trigger, [data-dialog="search-dialog"], #optionalEnabled, [type=submit]')) {
            const r = el.getBoundingClientRect();
            const x = r.left + r.width / 2;
            if (r.width < 44 || r.height < 44 || r.left < 0 || r.right > innerWidth ||
                r.top < 0 || r.bottom > innerHeight ||
                ![r.top + 2,r.bottom - 2].every(y => el.contains(document.elementFromPoint(x,y)))) {
                problems.push([el.id || el.value || el.textContent,r.toJSON()]);
            }
        }
        return problems;
    });
    assert.deepEqual(issues,[],locale + ' compact intake before scrolling');
    // A reduced viewport exercises keyboard traversal with little vertical space.
    await page.setViewportSize({width:390,height:420});
    await form.locator('#phone').focus();
    const {tabTo} = keyboardControls(page,locale);
    for (const selector of ['#first_name','#last_name','#date_of_birth','#gender','#optionalEnabled',
        ...(nested ? ['#patient-intake-form [value=save_only]'] : ['[value=save_only]','[value=save_and_book]'])]) {
        await tabTo(selector);
    }
    await page.setViewportSize(viewport);
}

async function enlargedControls(page,locale,anchor,scope) {
    const {focused,tabTo} = keyboardControls(page,locale);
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
    const fillPatient = async (releaseAt, candidate) => {
        // Exercise the application even when the browser does not anchor the field.
        await page.evaluate(() => {
            const find = window.StudioPatients.find;
            window.StudioPatients.find = async (...args) => {
                window.StudioPatients.find = find;
                const response = await find(...args);
                await new Promise(resolve => { window.finishPhoneLookup = resolve; });
                return response;
            };
        });
        const finishLookup = async () => {
            await page.waitForFunction(() => typeof window.finishPhoneLookup === 'function');
            const field = page.locator(releaseAt);
            const top = await field.evaluate(el => {
                const owner = el.closest('dialog') || document.scrollingElement;
                owner.style.overflowAnchor = 'none';
                const top = el.getBoundingClientRect().top;
                window.finishPhoneLookup();
                return top;
            });
            await page.locator('[data-phone-search]:not([aria-busy]) .phone-candidates ' + candidate).first().waitFor({state:'attached'});
            await focused(releaseAt);
            const after = await field.evaluate(el => {
                (el.closest('dialog') || document.scrollingElement).style.removeProperty('overflow-anchor');
                return el.getBoundingClientRect().top;
            });
            assert(Math.abs(after - top) <= 1, locale + ' delayed lookup moved ' + releaseAt + ' from ' + top + ' to ' + after);
        };
        for (const [id,value] of Object.entries({phone:'0590000000',first_name:'Demo',last_name:'New',date_of_birth:'1990-01-01'})) {
            await tabTo('#'+id);
            await page.fill('#'+id,value);
            if (releaseAt === '#'+id) await finishLookup();
        }
        await tabTo('#gender');
        await page.selectOption('#gender','male');
        await tabTo('#optionalEnabled');
        if (releaseAt === '#optionalEnabled') await finishLookup();
    };
    return {viewport,fits,focused,tabTo,fillPatient};
}

async function enlargedIntake(page,locale,respond) {
    const open = '[data-booking-create-open]:not([data-prefill-room])';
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
    await focused('#phone');
    await fits();
    await page.keyboard.press('Shift+Tab');
    await focused('#patient-intake-dialog [data-dialog="search-dialog"]');
    await fillPatient('#first_name', 'button');
    await tabTo('#patient-intake-form [value=save_only]');
    respond(stagedPatient);
    await page.keyboard.press('Enter');
    await page.waitForSelector('[data-booking-confirmation]:visible');
    await focused('#appointmentType');
    await page.selectOption('#appointmentType','consultation');
    await chooseResources(page,tabTo);
    await page.waitForSelector('#appointmentTime:enabled option[value="10:00"]',{state:'attached'});
    for (const id of ['appointmentDate','duration','appointmentTime']) await tabTo('#'+id);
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
    assert(!await pairedNames(),locale + ' full-width names on narrow phones');
    assert(await page.locator('#phone').evaluate(e => e.compareDocumentPosition(document.getElementById('first_name')) & Node.DOCUMENT_POSITION_FOLLOWING));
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
    // Registration starts at the phone field. Tab through the form and back to the toolbar.
    await tabTo('[name=post_submit_action].primary');
    await tabTo('.skip');
    await tabTo('.toolbar .language-switch');
    await tabTo('.toolbar .avatar');
    await tabTo('.registration-heading .button');
    const search = '.registration-basics [data-dialog="search-dialog"]';
    await tabTo(search);
    await page.keyboard.press('Enter');
    await focused('#patient-search');
    await dismiss(search);
    await fillPatient('#optionalEnabled', 'a');
    await page.keyboard.press('Enter');
    await fits();
    await tabTo('#email');
    await page.fill('#email','a@demo.test');
    await page.keyboard.press('Shift+Tab');
    await focused('#optionalEnabled');
    await page.keyboard.press('Enter');
    await tabTo('[value=' + action + ']');
    await page.keyboard.press('Tab');
    await focused('[value=' + (action === 'save_only' ? 'save_and_book' : 'save_only') + ']');
    await page.keyboard.press('Tab');
    const cancel = 'footer.task-actions [data-form-cancel]';
    await focused(cancel);
    await page.keyboard.press('Enter');
    await tabTo('[data-discard-stay]');
    await tabTo('[data-discard-confirm]');
    await dismiss(cancel);
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Shift+Tab');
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
    // Bound Playwright's actionability waits even on a busy test host.
    page.setDefaultTimeout(10000);
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    let html, posts=0, response, patientSearch;
    const writes = [];
    const submissions = [];
    let slotReads = 0;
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
        if(url.pathname==='/appointment/available-time-slots') {
            slotReads++;
            return route.fulfill({json:[{value:'10:00',display:'10:00'},{value:'11:00',display:'11:00'}]});
        }
        if(url.pathname==='/appointment/store' || url.pathname==='/patient/store'){
            assert.equal(route.request().method(),'POST');
            const body = route.request().postData();
            const field = key => body.split('name="'+key+'"\r\n\r\n')[1]?.split('\r\n')[0];
            submissions.push({key:field('registration_key'), doctor:field('provider_user_id'), room:field('room_id')});
            writes.push([url.pathname,field('patient_id'),field('appointment_time')]);
            posts++;
            return route.fulfill(response);
        }
        return route.abort();
    });
    const load=async body=>{html=body;await page.goto(origin);};
    if (width === 390) {
        await load(execFileSync('php', ['tests/standalone/PatientProfileEditors.php', locale, 'render'], {encoding:'utf8'}));
        for (const prefix of ['profile_edit_', '']) {
            const phone = page.locator('#' + prefix + 'phone');
            assert.equal(await page.inputValue('#' + prefix + 'notes'), '\nسجل <older>\nsecond\n0\n ');
            for (const digits of ['٠٥٩١٢٣٤٥٦٧', '۰۵۹۱۲۳۴۵۶۷']) {
                await phone.fill(digits);
                assert.equal(await phone.inputValue(), '0591234567');
                assert(await phone.evaluate(input => input.validity.valid));
            }
            await phone.fill('٠٥٩١٢٣٤٥٦x');
            assert(!await phone.evaluate(input => input.validity.valid));
        }
    }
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
    const readsBeforeManual = slotReads;
    await load(visit(locale, 'visit-create', 'create-only'));
    assert.equal(await page.locator('#patientSelect-search,[data-studio-patient-picker]').count(), 0);
    assert(await page.locator('[data-booking-identity] + [role=status]').isVisible());
    await load(visit(locale, 'visit-create', 'book-existing'));
    const url = origin + '/appointment/store';
    async function submitBooking(form, expected) {
        await page.route(url, route=>route.fulfill({status:204}), {times:1});
        // A 204 is deliberately not a navigation. Wait for the intercepted response itself.
        const [accepted] = await Promise.all([
            page.waitForResponse(url), form.locator('button[type=submit]').click({noWaitAfter:true})
        ]);
        assert.equal(accepted.status(),204);
        const sent = accepted.request();
        assert.equal(sent.method(),'POST');
        const posted = new URLSearchParams(sent.postData());
        for (const [key,value] of Object.entries({patient_id:'102', provider_user_id:'7', room_id:'3',
            appointment_type:'consultation', duration:'30', csrf_test_name:'synthetic', ...expected})) {
            assert.deepEqual(posted.getAll(key), [value], key);
        }
        assert(!posted.has('walk_in'));
    }
    const manualForm = page.locator('form[action$="/appointment/store"]');
    await manualForm.locator('#patientSelect-search').fill('000');
    await manualForm.locator('[role=option]').filter({hasText:'PAT9001'}).click();
    await manualForm.locator('#appointmentType').selectOption('consultation');
    await chooseResources(page);
    await manualForm.locator('#appointmentDate').fill('2030-06-17');
    await manualForm.locator('input#appointmentTime[type=time]').fill('10:15');
    await submitBooking(manualForm,{appointment_date:'2030-06-17',appointment_time:'10:15'});
    assert.equal(slotReads,readsBeforeManual);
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
    assert(await slotForm.locator('#appointmentType:focus').count());
    await slotForm.locator('#appointmentType').selectOption('consultation');
    await chooseResources(page);
    await page.waitForFunction(() => document.querySelector('#appointmentTime').value === '10:00');
    await submitBooking(slotForm,{appointment_date:'2030-06-17',appointment_time:'10:00',return_to:calendar});
    console.log('Free slot',locale,width,'patient, type, doctor, room, confirm');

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
    const loadBooking = async content => {
        await load(`<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}">
            <meta name="csrf-name" content="csrf_test_name"><meta name="csrf-token" content="synthetic">
            <link rel="stylesheet" href="/assets/css/studio.css"><script defer src="/assets/js/studio.js"></script>
            <body class="studio" id="application"><nav id="studio-nav"></nav><main id="studio-workspace">
            ${content}<script defer src="/assets/js/studio-controls.js"></script></main></body></html>`);
    };
    for (const queued of [true, false]) {
        await loadBooking(visit(locale,'visit-empty','book-only',queued ? 'queue' : 'direct'));
        await page.locator('[data-booking-create-open]:not([data-prefill-room])').press('Enter');
        const dialog = page.locator('#booking-create-dialog');
        const labels = dialog.locator('#booking-create-title,button[type=submit]');
        const original = await labels.allTextContents();
        await dialog.locator('#bookingWalkIn').check();
        const label = arrivalLabel(locale,queued);
        assert.deepEqual(await labels.allTextContents(), [label,label]);
        assert.equal(await dialog.locator('#booking-create-title:visible,button[type=submit]:visible').count(),2);
        await dialog.locator('#bookingWalkIn').uncheck();
        assert.deepEqual(await labels.allTextContents(),original);
    }
    for (const type of ['visit','visit-calendar','dashboard']) {
        const dashboard = type === 'dashboard';
        if (!dashboard) {
            const restricted = visit(locale,type,'book-only');
            assert(restricted.includes('data-booking-create-open') && !restricted.includes('data-booking-patient') &&
                !restricted.includes('data-patient-intake-dialog') && restricted.includes('studio-create-dialog.js'));
        }
        const content = dashboard ? render('DashboardTodayTable',locale,'allowed','booking') : visit(locale,type);
        await loadBooking(content);
        assert.equal(await page.locator('script[src*="studio-create-dialog.js"]').count(),1);
        assert(await page.evaluate(()=>{
            const ids=[...document.querySelectorAll('[id]')].map(el=>el.id);
            return new Set(ids).size===ids.length;
        }),type);
        const booking = page.locator('#booking-create-dialog');
        const draft = () => booking.locator('form').evaluate(form=>Object.fromEntries(new FormData(form)));
        const intake = page.locator('#patient-intake-dialog');
        const add = booking.locator('[data-booking-patient]');
        const register = async (id, action, explicit = false, access = {can_book:true,can_view_patient:true}) => {
            if (!await intake.locator('#phone').inputValue()) await intake.locator('#phone').fill('0590000000');
            for(const [key,value] of Object.entries({first_name:'Demo',last_name:'New',date_of_birth:'1990-01-01'}))
                await intake.locator('#'+key).fill(value);
            await intake.locator('#gender').selectOption('male');
            const staging = await booking.isVisible() && await add.getAttribute('data-pending-intake') !== null;
            response={json:staging ? stagedPatient : {success:true,patient_id:id,registration_key:id.toString(16).padStart(32,'0'),...access}};
            const count = posts;
            const [result] = await Promise.all([
                page.waitForResponse(origin+'/patient/store'),
                explicit ? intake.locator('[value=save_only]').click() : intake.locator('#last_name').press('Enter')
            ]);
            assert.equal(result.request().postData().includes('name="booking_only"\r\n\r\n1\r\n'),staging);
            const actions = [...result.request().postData().matchAll(/name="post_submit_action"\r\n\r\n([^\r]+)/g)];
            assert.deepEqual(actions.map(match => match[1]), [action]);
            assert.equal(posts, count + 1);
        };
        const open = page.locator('[data-booking-create-open]:not([data-prefill-room])');
        const direct = page.locator('a[data-patient-create-open]');
        const savedWithoutBooking = async (id, canView, expectedDraft) => {
            const success = intake.locator('[data-create-success]');
            await success.waitFor({state:'visible'});
            assert(await success.evaluate(node=>node===document.activeElement));
            assert(await intake.locator('#intake-success-title').isVisible());
            assert(await intake.locator('[data-intake-instructions]').isHidden());
            assert.equal(await intake.getAttribute('aria-labelledby'),'intake-success-title');
            assert.equal(await success.locator('[data-intake-saved-name]').innerText(),'Demo New · #'+id);
            assert.match(await success.innerText(),locale==='ar' ? /لم يُحجز موعد.*صلاحية الحجز/ : /No appointment was booked.*booking access/);
            assert.equal(await success.locator('[data-intake-book]:visible, [data-intake-book][href], [data-intake-another]:visible').count(),0);
            assert.equal(await success.locator('[data-intake-record][href]:visible').count(),Number(canView));
            assert.equal(await success.locator('[data-intake-record][href]').count(),Number(canView));
            assert.deepEqual(await draft(),expectedDraft);
            assert(await booking.locator('[data-booking-confirmation]').isHidden());
            assert.equal(new URL(page.url()).pathname,'/');
            await success.locator('[data-intake-close]').press('Enter');
            await intake.waitFor({state:'hidden'});
        };
        const checkDirect = async () => {
            assert.equal(await intake.locator('#patient-intake-title').isVisible(), await intake.isVisible());
            assert.equal(await intake.locator('[data-intake-instructions]').evaluate(el=>el.hidden),false);
            assert.equal(await intake.getAttribute('aria-labelledby'),'patient-intake-title');
            assert.equal(await intake.locator('button[type=submit]').first().getAttribute('value'), 'save_and_book');
            assert.equal(await intake.locator('button[type=submit].primary').getAttribute('value'), 'save_and_book');
            assert.equal(await intake.locator('[value=save_only]').textContent(), locale === 'ar' ? 'حفظ فقط' : 'Save only');
        };
        if (dashboard) await checkDirect();
        await open.press('Enter');
        const search = booking.locator('#patientSelect-search');
        const typedPhone = locale === 'ar' ? '٠٥٩۰۰٠٠٠٠٠' : '0590000000';
        await chooseResources(page);
        if (dashboard) {
            await booking.locator('#appointmentTime:enabled').waitFor();
            const original = await draft();
            const initialPosts = posts;
            if (width === 390) {
                for (const query of ['Test', 'PAT9001', '#123456789', '05900000', '0590000000123456', '0590000000x']) {
                    await search.fill(query);
                    await add.click();
                    await focus('#phone');
                    assert.equal(await page.inputValue('#phone'), '');
                    await page.keyboard.press('Escape');
                    await focus('[data-booking-patient]');
                    assert.equal(await search.inputValue(), query);
                }
            }
            await search.fill(typedPhone);
            await search.press('Shift+Tab');
            await focus('[data-booking-patient]');
            await page.keyboard.press('Enter');
            await focus('#first_name');
            assert.equal(await page.inputValue('#phone'), '0590000000');
            await intake.locator('footer [data-intake-close]').click();
            await focus('[data-booking-patient]');
            assert.equal(await search.inputValue(), typedPhone);
            assert.deepEqual(await draft(), original);

            if (width === 390) {
                // Simulate opening intake without moving focus off the search box.
                await search.focus();
                await search.dispatchEvent('keydown', {key:'Tab'});
                await add.evaluate(button => button.click());
            } else await add.click();
            const match = intake.locator('.phone-candidates button').filter({hasText:'PAT9001'});
            await match.waitFor();
            await focus('#first_name');
            assert(!await intake.locator('#confirm_shared_phone').isChecked());
            await page.evaluate(() => {
                const fetch = window.fetch;
                window.emptyPatientReads = 0;
                window.fetch = (input, options) => {
                    const url = new URL(input, location.href);
                    if (url.pathname === '/api/search/patients' && url.searchParams.get('q') === '') window.emptyPatientReads++;
                    return fetch(input, options);
                };
            });
            await match.press('Enter');
            await focus('#appointmentType');
            assert.equal(await page.evaluate(() => window.emptyPatientReads), 0);
            assert.deepEqual(await draft(), {...original,patient_id:'102'});
            assert.match(await search.inputValue(), /PAT9001/);
            await search.focus();
            assert.equal(await page.evaluate(() => window.emptyPatientReads), 1);

            // Editing a selection temporarily blanks its submitted ID. It is
            // still a replacement until cleared or cancelled with Escape.
            await search.fill('0590000001');
            await add.press('Enter');
            await focus('#phone');
            assert.equal(await page.inputValue('#phone'), '');
            await page.keyboard.press('Escape');
            await focus('[data-booking-patient]');
            assert.equal(await search.inputValue(), '0590000001');
            assert.equal((await draft()).patient_id, '');
            await search.press('Escape');
            assert.match(await search.inputValue(), /PAT9001/);
            assert.deepEqual(await draft(), {...original,patient_id:'102'});
            assert.equal(posts, initialPosts);
        }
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
            await focus('#phone');
            assert.equal(await page.inputValue('#phone'), '');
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
        if (dashboard) {
            await add.press('Enter');
            patientSearch = () => ({json:{...patients, pagination:{more:true}}});
            const queried = page.waitForRequest(req => new URL(req.url()).searchParams.get('q') === '0590000000');
            await page.fill('#phone', '٠٥٩۰۰٠٠٠٠٠');
            const searchQuery = new URL((await queried).url());
            assert.equal(searchQuery.searchParams.get('limit'), '5');
            assert.equal(await page.inputValue('#phone'), '0590000000');
            const matches = intake.locator('.phone-candidates button');
            await matches.first().waitFor();
            assert.equal(await matches.count(),3);
            assert.match(await matches.nth(1).innerText(), /PAT9001/);
            const acknowledge = intake.locator('#confirm_shared_phone');
            assert(await acknowledge.isVisible() && !await acknowledge.isChecked());
            assert.equal(await acknowledge.inputValue(), '0590000000');
            patientSearch = null;
            await page.evaluate(() => {
                const find = window.StudioPatients.find;
                window.StudioPatients.find = async (...args) => {
                    window.StudioPatients.find = find;
                    await new Promise(resolve => { window.releasePage = resolve; });
                    return find(...args);
                };
            });
            await intake.locator('[data-phone-search] [data-next]').press('Enter');
            await page.locator('#first_name').focus();
            await page.evaluate(() => window.releasePage());
            await matches.nth(1).waitFor();
            if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
                path: process.env.DENTA_FOCUS_EVIDENCE + '/intake-' + locale + '-' + width + '.png'
            });
            await focus('#first_name');
            await intake.locator('#confirm_shared_phone').check();
            await page.fill('#phone', '0590000001');
            assert(!await intake.locator('#confirm_shared_phone').isChecked());
            assert(await intake.locator('#confirm_shared_phone').isHidden());
            await matches.nth(1).waitFor();
            await page.fill('#first_name','Unfinished');
            await matches.nth(1).press('Enter');
            await intake.locator('[data-intake-keep]').press('Enter');
            assert.equal(await page.inputValue('#first_name'),'Unfinished');
            await matches.nth(1).press('Enter');
            await intake.locator('[data-intake-discard]').press('Enter');
            await intake.waitFor({state:'hidden'});
            await focus('#booking-create-dialog [data-booking-review]');
            assert.deepEqual(await draft(),{...before,patient_id:'102'});
            assert.equal(writes.length,start);
            assert.match(await booking.locator('[data-booking-confirmation]').innerText(), /Existing patient|ملف موجود/);
        }
        if (type === 'visit') {
            await booking.locator('.booking-person .patient-picker-clear').click();
            await page.selectOption('#appointmentTime','');
            await search.fill(typedPhone);
        }
        await add.press('Enter');
        if (type === 'visit') {
            await focus('#first_name');
            assert.equal(await page.inputValue('#phone'), '0590000000');
        } else assert.equal(await page.inputValue('#phone'), '');
        assert.equal(await page.inputValue('#first_name'),'');
        assert.equal(await intake.locator('button[type=submit]').count(), 1);
        assert.equal(await intake.locator('button[type=submit].primary').getAttribute('value'), 'save_only');
        await register(9017, 'save_only');
        await intake.waitFor({state:'hidden'});
        await page.waitForSelector('[data-booking-confirmation]:visible');
        if (type === 'visit') {
            await focus('#appointmentTime');
            await page.selectOption('#appointmentTime','10:00');
        } else await focus('#booking-create-dialog [data-booking-review]');
        const confirmed = {...before,patient_id:stagedPatient.pending_patient};
        assert.deepEqual(await draft(),confirmed);
        assert.deepEqual(writes.slice(start),[['/patient/store',undefined,undefined]]);
        const submit = booking.locator('button[type=submit]');
        const conflict = locale === 'ar'
            ? 'الطبيب أو الغرفة المحددة غير متاحة في هذا الوقت. اختار وقت أو مورد آخر.'
            : 'The selected doctor or room is unavailable at this time. Please choose another time or resource.';
        response={status:422,json:{success:false,code:'SLOT_UNAVAILABLE',message:conflict}};
        await submit.press('Enter');
        await booking.locator('[data-create-feedback]').waitFor().catch(async error => {
            console.error(type,locale,width,writes.slice(start),await draft(),errors);
            throw error;
        });
        assert.deepEqual(await draft(),confirmed);
        assert.equal(await booking.locator('[data-create-feedback] p').innerText(),conflict);
        await booking.locator('[data-refresh-booking]').press('Enter');
        await page.waitForSelector('#appointmentTime:focus:enabled');
        assert.deepEqual(await draft(),{...confirmed,appointment_time:''});
        assert.equal(writes.length, start + 2);
        await page.selectOption('#appointmentTime','11:00');
        assert((await booking.locator('[data-booking-review]').innerText()).includes('11:00'));
        response={json:{success:true,id:802}};
        await submit.press('Enter');
        await booking.locator('[data-create-success]').waitFor();
        const confirmation = await booking.locator('[data-intake-saved-name]').innerText();
        assert(confirmation.includes('11:00') && confirmation.includes('Demo New'), confirmation);
        const record = booking.locator('[data-create-success] [data-intake-record]');
        assert(await record.isVisible());
        const target = new URL(await record.getAttribute('href'));
        assert.equal(target.origin, origin);
        assert.equal(target.pathname, '/appointment/802');
        assert.equal(target.searchParams.get('return_to'), await booking.getAttribute('data-return-context'));
        assert.deepEqual(submissions.slice(start+1).map(({doctor,room})=>[doctor,room]), [['7','3'],['7','3']]);
        assert.deepEqual(writes.slice(start),[['/patient/store',undefined,undefined],
            ['/appointment/store',stagedPatient.pending_patient,'10:00'],['/appointment/store',stagedPatient.pending_patient,'11:00']]);
        await page.keyboard.press('Escape');
        await booking.waitFor({state:'hidden'});
        if (dashboard) {
            const saved = await draft();
            await direct.press('Enter');
            await checkDirect();
            assert(await intake.locator('footer>a').isVisible());
            await register(9018, 'save_only', true);
            await intake.locator('[data-create-success]').waitFor();
            assert.deepEqual(await draft(),saved);
            await page.keyboard.press('Escape');
        }
        await open.press('Enter');
        assert.equal((await draft()).patient_id,'');
        assert(await booking.locator('[data-booking-confirmation]').isHidden());
        if (dashboard) {
            // Snapshot only after the asynchronous slot list has enabled the time field.
            await booking.locator('#appointmentTime:enabled option[value="10:00"]').waitFor({state:'attached'});
            await page.keyboard.press('Escape');
            await booking.waitFor({state:'hidden'});
            for (const canView of [true,false]) {
                const previous = await draft();
                await direct.press('Enter');
                await register(9020, 'save_and_book', false, {can_book:false,can_view_patient:canView});
                await savedWithoutBooking(9020, canView, previous);
            }
            await direct.press('Enter');
            await checkDirect();
            await Promise.all([
                page.waitForURL(url => url.pathname === '/appointment/create' && url.searchParams.get('patient_id') === '9019'),
                register(9019, 'save_and_book')
            ]);
            assert.equal(new URL(page.url()).searchParams.get('return_to'), 'patient/9019');
            // An operator without directory access registers immediately from inside booking.
            const prepareIntakeOnly = async () => {
                await loadBooking(visit(locale,'visit-empty','intake-only'));
                await open.press('Enter');
                await chooseResources(page);
                await booking.locator('#appointmentTime:enabled option[value="10:00"]').waitFor({state:'attached'});
                await booking.locator('#appointmentTime').selectOption('10:00');
                return draft();
            };
            const previous = await prepareIntakeOnly();
            await add.press('Enter');
            await register(9021, 'save_only', false, {can_book:false,can_view_patient:false});
            await savedWithoutBooking(9021, false, previous);
            const unavailable = booking.locator('[data-booking-unavailable]');
            assert(await unavailable.isVisible() && await unavailable.evaluate(node=>node===document.activeElement));
            assert.match(await unavailable.innerText(),locale==='ar' ? /لم يُحجز موعد.*صلاحية الحجز/ : /No appointment was booked.*booking access/);
            assert(await add.isHidden() && await add.isDisabled());
            const book = booking.locator('button[type=submit]');
            assert(await book.isHidden() && await book.isDisabled());
            assert(await booking.locator('form footer > a').isHidden());
            assert.equal(await booking.locator('form').evaluate(node=>node.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}))),false);
            assert.deepEqual(await draft(),previous);
            await booking.locator('form footer [data-intake-close]').press('Enter');
            if (await booking.locator('[data-intake-discard]').isVisible()) await booking.locator('[data-intake-discard]').click();
            await booking.waitFor({state:'hidden'});
            await open.press('Enter');
            const reload = booking.locator('[data-booking-recheck] button');
            assert(await reload.isVisible() && await reload.evaluate(node=>node===document.activeElement));
            assert(await booking.locator('form').isHidden() && await unavailable.isHidden());
            await Promise.all([page.waitForEvent('load'),reload.press('Enter')]);
            assert(await booking.isHidden());
            // A fresh authorised page can hand off normally. It must not reuse the denied result.
            await open.press('Enter');
            assert(await add.isVisible() && await add.isEnabled());
            await chooseResources(page);
            await booking.locator('#appointmentTime:enabled option[value="10:00"]').waitFor({state:'attached'});
            await booking.locator('#appointmentTime').selectOption('10:00');
            const nextDraft = await draft();
            await add.press('Enter');
            await register(9022, 'save_only', false, {can_book:true,can_view_patient:false});
            await intake.waitFor({state:'hidden'});
            assert.deepEqual(await draft(),{...nextDraft,patient_id:'9022'});
            assert(await booking.locator('[data-booking-confirmation]').isVisible());
        }
    }
    const styles=names=>names.map(n=>`<link rel="stylesheet" href="/assets/css/studio${n}.css">`).join('');
    for (const type of ['visit','visit-all','visit-empty']) {
        await load(`<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}">
          <script defer src="/assets/js/studio.js"></script>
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
        assert(!cleared.has('search') && !cleared.has('search_ref'));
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
        assert(!params.has('search'));
        assert.equal(params.get('search_ref'),'e'.repeat(32));
        assert.equal(params.get('status'),'confirmed');
        assert.equal(params.get('page'),all?'2':null);
        for(const href of await page.locator('.visit-card,[data-record-link],a[href*="/301/edit"],a[data-booking-create-open]').evaluateAll(a=>a.map(e=>e.href)))
            assert.equal(new URL(href).searchParams.get('return_to'),target);
        await reset.focus();
        await page.keyboard.press('Tab');
        if(all && await page.locator('.grid-scroll:focus').count()) await page.keyboard.press('Tab');
        await focus(link);
        await page.locator('[data-booking-create-open]:not([data-prefill-room])').press('Enter');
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
                await chooseResources(page);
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
                await page.selectOption('#providerSelect','');
                await page.selectOption('#roomSelect','');
            }
            await page.locator('#booking-create-dialog .patient-picker-clear:visible').first().click();
        }
        await page.keyboard.press('Escape');
        await page.waitForSelector('#booking-create-dialog:not([open])',{state:'attached'});
        await focus('[data-booking-create-open]:not([data-prefill-room])');
        if (!all && width === 320) {
            const start = writes.length;
            await enlargedIntake(page,locale,json => { response = {json}; });
            assert.deepEqual(writes.slice(start), [['/patient/store',undefined,undefined],['/appointment/store',stagedPatient.pending_patient,'10:00']]);
        }
    }
    for (const [role,context] of [['none',''],['all','fixed'],['all','exam'],['all','procedure']])
        assert(!visit(locale,'visit-create',role,context).includes('data-patient-create-open'));
    await load(`<!doctype html><html lang="${locale}" dir="${locale==='ar'?'rtl':'ltr'}">
        <meta name="csrf-name" content="csrf_test_name"><meta name="csrf-token" content="synthetic">
        <script defer src="/assets/js/studio.js"></script>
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
    await chooseResources(page);
    await page.selectOption('#appointmentTime','10:00');
    await page.fill('#patientSelect-search','Test');
    await page.waitForSelector('#patientSelect-options [role=option]');
    await page.locator('#patientSelect-search').press('ArrowDown');
    await page.keyboard.press('Enter');
    const before = await draft();
    assert(before.patient_id && before.notes === 'Recovered booking');
    const count = posts;
    await add.press('Enter');
    await focus('#phone');
    if (width === 390) await compactIntake(page,locale,true);
    assert.equal(await page.inputValue('#notes'),'');
    await page.fill('#first_name','Discard');
    await page.keyboard.press('Escape');
    await page.locator('[data-intake-discard]').press('Enter');
    await page.waitForSelector('[data-booking-patient]:focus');
    assert.deepEqual(await draft(),before);
    await add.press('Enter');
    // No match during lookup. Only the later server response reports a shared
    // number, as when another receptionist registers the family meanwhile.
    patientSearch = () => ({json:{results:[], pagination:{more:false}}});
    for(const [id,value] of Object.entries({phone:'0590000000',first_name:'Demo',last_name:'New',date_of_birth:'1990-01-01'}))
        await page.fill('#'+id,value);
    await page.selectOption('#gender','male');
    const save = page.locator('#patient-intake-form [value=save_only]');
    const keyField = page.locator('#patient-intake-form [name=registration_key]');
    const key = await keyField.inputValue();
    assert.match(key,/^[a-f0-9]{32}$/);
    assert.notEqual(key,stagedPatient.registration_key);
    response={json:{success:false,db_errors:{phone:'Check phone'},csrf_token:'retry'}};
    await save.press('Enter');
    await page.waitForSelector('#intake-feedback a[href="#phone"]');
    assert.equal(await keyField.inputValue(),key);
    assert.deepEqual(await draft(),{...before,csrf_test_name:'retry'});
    const shared = page.locator('#confirm_shared_phone');
    assert(!await shared.isVisible());
    response={json:{success:false,errors:{confirm_shared_phone:'Shared number'}}};
    await save.press('Enter');
    const warning = page.locator('#intake-feedback a[href="#confirm_shared_phone"]');
    await warning.press('Enter');
    assert.equal(await keyField.inputValue(),key);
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
    assert.equal(await keyField.inputValue(),key);
    await shared.press('Space');
    assert.equal(await shared.evaluate(c=>new FormData(c.form).get(c.name)), '0590000001');
    response={json:{...stagedPatient,csrf_token:'rotated'}};
    await save.press('Enter');
    await page.waitForSelector('[data-booking-confirmation]:visible');
    patientSearch = null;
    await focus('[data-unsaved-form] [data-booking-review]');
    assert.deepEqual(await draft(),{...before,patient_id:stagedPatient.pending_patient,csrf_test_name:'rotated'});
    assert.equal(await page.inputValue('#patientSelect-search'),'Demo New');
    assert.equal(posts,count+4);
    assert.deepEqual(submissions.slice(count).map(item=>item.key),Array(4).fill(key));
    assert.equal(await keyField.inputValue(),stagedPatient.registration_key);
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
        assert.equal(await page.locator('[data-patient-create-form] button[type=submit]').first().getAttribute('value'),action);
        assert.equal(await page.locator('[value=save_and_book]').count(),Number(access==='allowed'));
        if (width===320 && access==='allowed') {
            response={status:204};
            await enlargedRegistration(page,locale,action,back);
        } else if (width === 390) {
            if (access === 'allowed' && !back) await compactIntake(page,locale,false);
            for (const [id,value] of Object.entries({phone:'0590000000',first_name:'Demo',last_name:'New',date_of_birth:'1990-01-01'}))
                await page.fill('#'+id,value);
            await page.selectOption('#gender','male');
            response={status:204};
            const start = posts;
            // A 204 acknowledges the form without navigating to a new document.
            await page.locator('#last_name').focus();
            const [result] = await Promise.all([page.waitForResponse(origin+'/patient/store'), page.keyboard.press('Enter')]);
            const data = new URLSearchParams(result.request().postData());
            assert.deepEqual(data.getAll('post_submit_action'), [action]);
            assert.equal(data.get('return_to') || '', back);
            assert.equal(posts, start + 1);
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
    await page.locator('#addUsageItem').waitFor().catch(async error => {
        console.error('usage after enabling', locale, width, errors, await page.evaluate(() => [
            location.pathname, document.activeElement.id, document.querySelector('#usageEnabled')?.checked,
            document.querySelector('#usageSection')?.hidden, document.querySelector('dialog[open]')?.id,
        ]));
        throw error;
    });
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
    // An email error opens optional details. Collapse them to exercise summary recovery.
    assert.equal(await page.getAttribute('#optionalEnabled','aria-expanded'),'true');
    assert(await page.isVisible('#email'));
    await page.locator('#optionalEnabled').press('Enter');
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
        await page.evaluate(() => {
            const find = window.StudioPatients.find;
            window.StudioPatients.find = async (...args) => {
                window.StudioPatients.find = find;
                window.pendingPhoneRead = args[2];
                await new Promise(resolve => { window.releaseOldPhoneRead = resolve; });
                return {rows:[], more:false};
            };
        });
        for(const [id,value] of Object.entries({first_name:'Demo',last_name:'Test',phone:'0590000000',date_of_birth:'1990-01-01'}))
            await page.locator('#'+id).fill(value);
        await page.selectOption('#gender','male');
        const submit=page.locator('[data-studio-create-dialog] [value=save_only]');
        const count=posts;
        await page.waitForSelector('[data-phone-search][aria-busy=true]');
        await page.locator('#intake-feedback').evaluate(summary => {
            summary.addEventListener('focus', () => { window.summaryFocused = true; }, {once:true});
        });
        response={json:{success:false,db_errors:{phone:'Check phone',confirm_shared_phone:'Shared number'}}};
        await submit.press('Enter');
        await page.waitForSelector('#intake-feedback a[href="#phone"]');
        const matches = page.locator('[data-phone-search]:not([aria-busy]) .phone-candidates a');
        await matches.first().waitFor();
        assert(await page.evaluate(() => {
            window.releaseOldPhoneRead();
            return window.pendingPhoneRead.aborted;
        }));
        assert.equal(await matches.count(), patients.results.length);
        assert.equal(await page.inputValue('#phone'), '0590000000');
        assert(await page.isVisible('#confirm_shared_phone'));
        assert(!await page.isChecked('#confirm_shared_phone'));
        assert.equal(posts,count+1);
        // Keyed intake announces the summary, then moves to the first invalid field.
        assert(await page.evaluate(() => window.summaryFocused));
        await focus('#phone');
        for (let i=0; i<3; i++) await page.keyboard.press('Shift+Tab');
        await focus('#intake-feedback a[href="#phone"]');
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
    await patientValidationBounds(page, locale, width);
    await page.close();
    console.log('PASS',locale,width);
}

async function patientValidationBounds(page, locale, width) {
    if (![320, 390, 768, 1366].includes(width)) return;
    const viewport = page.viewportSize();
    const height = width === 1366 ? 768 : (width === 320 ? 640 : 844);
    await page.setViewportSize({width, height});
    const baseFull = registration(locale, 'fullshell', 'allowed', 'allowed', 'allowed', '', 'errors');
    // Simulate out-of-order error links (first_name before phone) + inline field errors + sticky impersonation header.
    const injectFieldError = (html, id, text) => html.replace(
        id === 'gender'
            ? new RegExp(`(<select\\b[^>]*\\bid="${id}"[^>]*>[\\s\\S]*?<\\/select>)`)
            : new RegExp(`(<input\\b[^>]*\\bid="${id}"[^>]*>)`),
        `$1<p class="field-error" id="${id}-error">${text}</p>`
    );
    let orderedBody = baseFull
        .replace('<header class="toolbar">', '<section class="studio-security-banner" data-studio-impersonation><div class="studio-security-identity"><div class="studio-security-details"><strong><span class="studio-security-label">Viewing clinic</span></strong><div class="studio-security-clinic"><bdi dir="ltr">#1</bdi><bdi class="studio-security-name">Synthetic</bdi></div></div></div><form><button type="button" class="studio-security-return">Exit</button></form></section><header class="toolbar">')
        .replace(
            /(<section class="form-notice form-notice--error"[^>]*>[\s\S]*?<ul>)[\s\S]*?(<\/ul>)/,
            '$1<li><a href="#first_name">First</a></li><li><a href="#last_name">Last</a></li><li><a href="#phone">Phone</a></li><li><a href="#date_of_birth">DOB</a></li><li><a href="#gender">Gender</a></li>$2'
        );
    for (const [id, msg] of [['phone', 'Phone error'], ['first_name', 'First error'], ['last_name', 'Last error'], ['date_of_birth', 'DOB error'], ['gender', 'Gender error']]) {
        orderedBody = injectFieldError(orderedBody, id, msg);
    }
    const loadHtml = async html => {
        const scaled = width === 320 ? html.replace('<head>', '<head><style>html{font-size:200%!important}</style>') : html;
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin === origin && url.pathname === '/patient/create') {
                return route.fulfill({contentType:'text/html;charset=utf-8', body:scaled});
            }
            return route.fallback();
        });
        await page.goto(origin + '/patient/create');
    };
    await loadHtml(orderedBody);
    assert.deepEqual(
        await page.locator('.form-notice--error ul li a').evaluateAll(links => links.map(a => a.getAttribute('href'))),
        ['#phone', '#first_name', '#last_name', '#date_of_birth', '#gender'],
        locale + ' ' + width + ' fullshell summary order'
    );
    assert.equal(await page.evaluate(() => document.activeElement?.id), 'phone', locale + ' ' + width + ' fullshell initial focus');
    const assertControlClear = async (label) => {
        const check = await page.evaluate(() => {
            const el = document.activeElement;
            if (!el || !el.closest('form[data-patient-create-form]') || el.closest('.task-actions')) return {skip:true};
            const r = el.getBoundingClientRect();
            const style = getComputedStyle(el);
            const ring = parseFloat(style.outlineWidth || '0') + Math.max(0, parseFloat(style.outlineOffset || '0'));
            const footer = document.querySelector('form[data-patient-create-form] > .task-actions');
            const fRect = footer?.getBoundingClientRect();
            const stickyFooter = footer && getComputedStyle(footer).position === 'sticky' && fRect.height > 0;
            const banner = document.querySelector('.studio-security-banner')?.getBoundingClientRect();
            const stickyBanner = banner && banner.height > 0;
            const clippedFooter = stickyFooter && r.bottom + ring > fRect.top + 1 && r.top < fRect.bottom;
            const errEl = el.id ? document.getElementById(el.id + '-error') : null;
            const er = (errEl && errEl.getClientRects().length) ? errEl.getBoundingClientRect() : null;
            const errorClippedFooter = Boolean(stickyFooter && er && er.bottom > fRect.top + 1 && er.top < fRect.bottom);
            const clippedBanner = stickyBanner && r.top - ring < banner.bottom - 1;
            const clippedViewport = r.top < 0 || r.bottom > innerHeight;
            return {
                id: el.id || el.name,
                top: Math.round(r.top), bottom: Math.round(r.bottom), ring,
                errorBottom: er ? Math.round(er.bottom) : null,
                fTop: fRect ? Math.round(fRect.top) : null, stickyFooter,
                bBottom: banner ? Math.round(banner.bottom) : null,
                clippedFooter, errorClippedFooter, clippedBanner, clippedViewport,
            };
        });
        if (!check.skip) {
            assert(!check.clippedFooter && !check.errorClippedFooter && !check.clippedBanner && !check.clippedViewport,
                locale + ' ' + width + ' ' + label + ' obscured: ' + JSON.stringify(check));
        }
    };
    await assertControlClear('initial-phone');
    if (width === 1366) {
        // Reproduce the baseline sticky-footer overlap (field + inline error starting at/below footerTop)
        // and verify preventScroll focus still scrolls both control AND inline error clear of the footer.
        await page.evaluate(() => {
            window.scrollTo(0, 0);
            const heading = document.querySelector('.registration-heading');
            if (heading) heading.style.marginTop = '160px';
            document.getElementById('date_of_birth')?.focus({preventScroll:true});
        });
        await page.waitForTimeout(80);
        await assertControlClear('baseline-overlap-dob');
        await page.evaluate(() => {
            const heading = document.querySelector('.registration-heading');
            if (heading) heading.style.marginTop = '';
            window.scrollTo(0, 0);
        });
    }
    for (const href of ['#first_name', '#last_name', '#date_of_birth', '#gender']) {
        await page.locator(`.form-notice--error a[href="${href}"]`).click();
        await page.waitForTimeout(60);
        assert.equal(await page.evaluate(() => document.activeElement?.id), href.slice(1));
        await assertControlClear('click-' + href);
    }
    await page.locator('#optionalEnabled').click();
    await page.locator('#phone').focus();
    for (let i = 0; i < 20; i++) {
        await page.keyboard.press('Tab');
        await page.waitForTimeout(50);
        await assertControlClear('tab-' + i);
        if (await page.evaluate(() => !!document.activeElement?.closest('.task-actions'))) break;
    }
    for (let i = 0; i < 20; i++) {
        await page.keyboard.press('Shift+Tab');
        await page.waitForTimeout(50);
        await assertControlClear('shift-tab-' + i);
        if (await page.evaluate(() => document.activeElement?.id === 'phone')) break;
    }

    // Disclosure-only error on full page must expand #optionalSection and focus #email clearly.
    const emailOnlyHtml = baseFull.replace(
        /(<section class="form-notice form-notice--error"[^>]*>[\s\S]*?<ul>)[\s\S]*?(<\/ul>)/,
        '$1<li><a href="#email">Email invalid</a></li>$2'
    );
    await loadHtml(emailOnlyHtml);
    assert.equal(await page.getAttribute('#optionalEnabled', 'aria-expanded'), 'true', locale + ' ' + width + ' disclosure opened');
    assert.equal(await page.evaluate(() => document.activeElement?.id), 'email', locale + ' ' + width + ' disclosure focused #email');
    await assertControlClear('disclosure-email');

    // Dialog Tab/Shift+Tab bounds including #notes textarea at bottom of scroll body.
    const dlgBase = registration(locale, 'dialog') + '<script defer src="/assets/js/studio-controls.js"></script>';
    const dlgHtml = width === 320 ? dlgBase.replace('<head>', '<head><style>html{font-size:200%!important}</style>') : dlgBase;
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin === origin && url.pathname === '/patients') {
            return route.fulfill({contentType:'text/html;charset=utf-8', body:dlgHtml});
        }
        return route.fallback();
    });
    await page.goto(origin + '/patients');
    await page.locator('[data-patient-create-open]').click();
    await page.locator('#optionalEnabled').click();
    await page.locator('#phone').focus();
    const assertDialogClear = async (label) => {
        const check = await page.evaluate(() => {
            const el = document.activeElement;
            const dlg = document.getElementById('patient-intake-dialog');
            if (!el || !dlg?.contains(el)) return {skip:true};
            const hdr = dlg.querySelector(':scope > header');
            const ftr = dlg.querySelector('form > footer');
            if (hdr?.contains(el) || ftr?.contains(el)) return {skip:true};
            const r = el.getBoundingClientRect();
            const body = dlg.querySelector('.studio-create-dialog-body');
            const bodyScrolls = body && ['auto','scroll'].includes(getComputedStyle(body).overflowY) && body.scrollHeight > body.clientHeight;
            const bRect = bodyScrolls ? body.getBoundingClientRect() : dlg.getBoundingClientRect();
            const topBound = bodyScrolls ? bRect.top : Math.max(0, bRect.top);
            const botBound = bodyScrolls ? bRect.bottom : Math.min(innerHeight, bRect.bottom);
            return {
                id: el.id || el.name,
                top: Math.round(r.top), bottom: Math.round(r.bottom),
                topBound: Math.round(topBound), botBound: Math.round(botBound),
                clippedTop: r.top < topBound - 1,
                clippedBot: r.bottom > botBound + 1,
            };
        });
        if (!check.skip) {
            assert(!check.clippedTop && !check.clippedBot,
                locale + ' ' + width + ' dialog ' + label + ' obscured: ' + JSON.stringify(check));
        }
    };
    for (let i = 0; i < 20; i++) {
        await page.keyboard.press('Tab');
        await page.waitForTimeout(50);
        await assertDialogClear('tab-' + i);
        if (await page.evaluate(() => !!document.activeElement?.closest('footer'))) break;
    }
    for (let i = 0; i < 20; i++) {
        await page.keyboard.press('Shift+Tab');
        await page.waitForTimeout(50);
        await assertDialogClear('shift-tab-' + i);
        if (await page.evaluate(() => document.activeElement?.id === 'phone')) break;
    }
    await page.setViewportSize(viewport);
}

(async()=>{
    if(process.argv.includes('--source-only')) { for(const locale of ['en','ar']) parity(locale); return; }
    const {chromium} = require('playwright-core');
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for(const locale of ['en','ar']){
            parity(locale);
            await nativeBooking(browser,locale);
            for(const width of [320,390,768,769,1366]) await check(browser,locale,width);
        }
    } finally {await browser.close();}
})();
