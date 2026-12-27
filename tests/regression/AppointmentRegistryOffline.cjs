// Run from the project root with playwright-core and sandboxed Chromium. No listener or database.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const {chromium} = require('playwright-core');

const audit = readFileSync('tests/regression/StudioWorkflowBrowser.js','utf8');
const origin = 'http://127.0.0.1:57526';
const today = '2026-12-19';
const date = '2026-12-17';

function render(locale, role, query) {
    const html = execFileSync('php', ['-r', String.raw`
        ob_start();
        require 'tests/_support/fixtures/PatientWorkflowPresenter.php';
        ob_end_clean();
        require APPPATH.'Libraries/DirectoryReturn.php';
        require APPPATH.'Services/NavigationService.php';
        function uri_string() { return 'appointments'; }
        function current_url($object) { return new class { function __toString() { return base_url('appointments'); } }; }
        foreach (['Inventory','UserRole','ClinicRooms','DoctorScheduling','DoctorSchedulingOutcome'] as $file) {
            $translations[$file] = require APPPATH."Language/$locale/$file.php";
        }
        $pageType = 'visit';
        $params = json_decode(stream_get_contents(STDIN), true);
        $rows = [];
        foreach (['no_show','cancelled','scheduled','completed','no_show'] as $i => $status) {
            if ($params['status'] === 'recent_missed' && !in_array($status,['no_show','cancelled'],true)) continue;
            $rows[] = ['id'=>301+$i, 'appointment_id'=>'APT-'.(301+$i), 'patient_id'=>$i === 4 ? null : 101+$i,
                'status'=>$params['status'] === 'booked' ? 'confirmed' : $status,
                'first_name'=>$locale === 'ar' ? 'تجريبي' : 'Demo', 'last_name'=>"Example $i",
                'appointment_date'=>$params['date'], 'appointment_time'=>'09:00', 'appointment_type'=>'consultation',
                'next_appointment'=>$i === 0 ? ['appointment_date'=>'2026-12-21','appointment_time'=>'14:30'] : null,
                'room_id'=>3, 'room_name_snapshot'=>'Room 3', 'schedule_revision'=>1];
        }
        if ($params['status'] === 'recent_missed') {
            $rows[] = ['id'=>306, 'appointment_id'=>'APT-306', 'status'=>'cancelled', 'appointment_date'=>'2026-12-13'] + $rows[0];
        }
        echo view('appointment/index', [
            'clinic_today'=>$params['today'], 'selected_date'=>$params['date'],
            'view_mode'=>$params['view'], 'selected_status'=>$params['status'],
            'search_term'=>$params['search'], 'search_ref'=>$params['search_ref'] ?? null,
            'appointments'=>$params['empty'] ? [] : $rows,
            'pagination'=>['current_page'=>$params['page'], 'has_more'=>!$params['empty'], 'total_count'=>$params['empty'] ? 0 : 209],
            'booking_context'=>['providers'=>[['user_id'=>7,'name'=>'Demo Doctor']], 'rooms'=>[['id'=>3,'name'=>'Room 3']]],
        ]), $GLOBALS['reviewScripts'] ?? '';
    `, locale, 'registry', role], {input:JSON.stringify({today, ...query}), encoding:'utf8'});
    const css = names => names.map(name => `<link rel="stylesheet" href="/assets/css/studio${name}.css">`).join('');
    return `<!doctype html><html lang="${locale}" dir="${locale === 'ar' ? 'rtl' : 'ltr'}">
        ${css(['','-theme','-workspace','-scale'])}<body class="studio"><main class="canvas">
        ${html}${css(['-security','-controls'])}
        <script defer src="/assets/js/studio-controls.js"></script>
        <script defer src="/assets/js/studio-grid.js"></script></main></body></html>`;
}

async function check(browser, locale, javaScriptEnabled) {
    const page = await browser.newPage({offline:true, serviceWorkers:'block', javaScriptEnabled});
    page.setDefaultTimeout(4000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    let role = 'all';
    const searchRef = 'a'.repeat(32);
    const submissions = [];
    await page.route('**/*', route => {
        const request = route.request(), url = new URL(request.url());
        if (url.href === origin+'/appointments/filter' && request.method() === 'POST') {
            const fields = Object.fromEntries(new URLSearchParams(request.postData()));
            submissions.push(fields);
            const filters = new URLSearchParams({date:fields.date, status:fields.status, search_ref:searchRef});
            // Model filterVisits' 303 with a fresh, interceptable GET even without JavaScript.
            return route.fulfill({contentType:'text/html', body:'', headers:{Refresh:'0; url=/appointments?'+filters}});
        }
        if (url.origin !== origin || request.method() !== 'GET') return route.abort();
        if (url.pathname === '/appointment/305') {
            const body = execFileSync('php', ['tests/_support/fixtures/PatientWorkflowPresenter.php',
                locale, 'visit-detail', role, 'visit-return', url.searchParams.get('return_to')], {encoding:'utf8'});
            return route.fulfill({body, contentType:'text/html;charset=utf-8'});
        }
        if (url.pathname === '/appointments') {
            const query = {view:'', date:today, status:'', page:1, empty:false, ...Object.fromEntries(url.searchParams)};
            query.search = query.search_ref === searchRef ? submissions.at(-1)?.search ?? '' : '';
            return route.fulfill({body:render(locale, role, query), contentType:'text/html;charset=utf-8'});
        }
        if (/^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
        return route.abort();
    });

    const fits = async () => {
        // The partial shell loads Studio controls last, transitioning the earlier button fills.
        await page.evaluate(() => Promise.allSettled(document.getAnimations().map(animation => animation.finished)));
        for (const width of [1366,768,390,320]) {
            await page.setViewportSize({width, height:840});
            const overflow = await page.evaluate(width => {
                document.documentElement.style.fontSize = width === 320 ? '200%' : '';
                return [...document.querySelectorAll('html,main,.visit-desk,.visit-desk .button,.visit-card,.visit-lane,.visit-registry,.visit-next-booking,.visit-rebook')]
                    .filter(el => el.scrollWidth > el.clientWidth + 1)
                    .map(el => [el.className || el.nodeName, el.scrollWidth - el.clientWidth]);
            }, width);
            assert.deepEqual(overflow, [], locale + ' ' + width + 'px ' + page.url() + ' ' + JSON.stringify(overflow));
            const result = await page.evaluate(audit);
            assert.deepEqual(result.failures, [], JSON.stringify(result));
            const context = page.locator('.visit-rebook-context').first();
            if (await context.count()) assert.equal(await context.isVisible(), width <= 768);
        }
        await page.evaluate(() => document.documentElement.style.fontSize = '');
        await page.setViewportSize({width:390,height:844});
    };
    const search = locale === 'ar' ? 'اسم، تجريبي' : "Demo O'Neil";
    await page.goto(origin+'/appointments');
    assert.equal(await page.locator('.visit-desk .primary').count(), 1);
    assert.equal(await page.locator('.visit-current time').getAttribute('datetime'), today);
    assert.equal(await page.locator('.visit-total').innerText(), '5');
    assert.equal(await page.locator('#visit-search').isHidden(), javaScriptEnabled);
    await fits();
    if (javaScriptEnabled) {
        const button = page.locator('.visit-options');
        await button.press('Enter');
        await page.keyboard.press('Tab');
        assert(await page.locator('#visit-date:focus-visible').count());
        await page.fill('#visit-search',search);
        await page.keyboard.press('Escape');
        assert(await page.locator('.visit-options:focus-visible[aria-expanded=false]').count());
        await button.press('Space');
        assert.equal(await page.locator('#visit-search').inputValue(),search);
    }
    await page.fill('#visit-date',date);
    await page.fill('#visit-search', search);
    await page.selectOption('#visit-status','booked');
    const marker = await page.locator('.visit-filters [name=rendered_context]').inputValue();
    assert.match(marker, /^[a-f0-9]{64}$/);
    await page.locator('.visit-filters button[type=submit]').press('Enter');
    await page.waitForURL(url => url.searchParams.get('status') === 'booked');
    assert.deepEqual(submissions, [{csrf_test_name:'synthetic', rendered_context:marker, view:'', date, search, status:'booked'}]);
    const filtered = {date,search_ref:searchRef,status:'booked'};
    assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), filtered);
    assert.equal(await page.locator('#visit-search').inputValue(),search);
    assert(await page.locator('#visit-status').isVisible());
    const booking = new URL(await page.locator('[data-booking-create-open]').getAttribute('href'));
    assert.equal(booking.searchParams.get('date'), date);
    const fullPage = new URL(await page.locator('#booking-create-dialog form footer>a').getAttribute('href'));
    assert.equal(fullPage.pathname, booking.pathname);
    assert.deepEqual(Object.fromEntries(fullPage.searchParams), Object.fromEntries(booking.searchParams));
    assert.equal(booking.searchParams.get('return_to'), await page.locator('#booking-create-dialog').getAttribute('data-return-context'));
    assert.deepEqual(Object.fromEntries(new URL(booking.searchParams.get('return_to'),origin).searchParams), {view:'',...filtered});
    const calendar = new URL(await page.locator('a[href*="/appointment/calendar"]').getAttribute('href'));
    assert.deepEqual(Object.fromEntries(calendar.searchParams),filtered);
    await fits();

    await page.locator('.visit-views a[href*="status=recent_missed"]').press('Enter');
    await page.waitForURL(url => url.searchParams.get('status') === 'recent_missed');
    const recent = {view:'all',date,search_ref:searchRef,status:'recent_missed',page:'1'};
    assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), recent);
    assert.equal(await page.locator('#visit-status').inputValue(),'recent_missed');
    assert.equal(await page.locator('.visit-total').innerText(),'209');
    assert.equal(await page.locator('.visit-scope').innerText(), locale === 'ar'
        ? 'المواعيد الفائتة والملغاة خلال آخر 30 يومًا' : 'Missed and cancelled in the last 30 days');
    await page.locator('.visit-pagination a').press('Enter');
    await page.waitForURL(url => url.searchParams.get('page') === '2');
    assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {...recent,page:'2'});
    assert.equal(await page.locator('#visit-search').inputValue(),search);
    await fits();
    assert((await page.locator('.visit-registry tbody tr').first().innerText()).includes('#3 - Room 3'));
    const rebooks = page.locator('a.visit-rebook');
    assert.equal(await rebooks.count(), 3);
    assert.equal(await page.locator('.visit-next-booking').count(), 2);
    for (const [i, id] of [[0,301], [2,306]]) {
        const next = page.locator('#visit-next-'+id);
        assert.equal((await next.innerText()).replace(/\s+/g,' ').trim(),
            (locale === 'ar' ? 'الموعد القادم' : 'Next Appointment')+' 2026-12-21 · 14:30');
        assert.equal((await rebooks.nth(i).innerText()).trim(),
            locale === 'ar' ? 'حجز موعد آخر' : 'Book another appointment');
        assert((await rebooks.nth(i).getAttribute('aria-describedby')).split(' ').includes('visit-next-'+id));
        assert(await next.evaluate(el => el.nextElementSibling.matches('a.visit-rebook')));
    }
    assert.equal((await rebooks.nth(1).innerText()).trim(), locale === 'ar' ? 'حجز موعد بديل' : 'Book a replacement');
    assert.equal(await page.locator('#visit-next-302').count(), 0);
    const info = await page.locator('.visit-rebook-context').first().innerText();
    assert(info.includes(date) && info.includes('09:00') && info.includes(locale === 'ar' ? 'لم يحضر' : 'No show'));
    const context = await page.locator('#booking-create-dialog').getAttribute('data-return-context');
    assert.deepEqual(Object.fromEntries(new URL(context,origin).searchParams), {...recent,page:'2'});
    for (const [i,href] of (await rebooks.evaluateAll(links => links.map(a => a.href))).entries()) {
        const url = new URL(href);
        assert.equal(url.pathname,'/appointment/create');
        const target = i === 1 ? ['rebook_from','302'] : ['patient_id','101'];
        assert.deepEqual([...url.searchParams], [target, ['return_to',context]]);
    }
    await page.locator('[data-record-link]').first().focus();
    await page.keyboard.press('Tab');
    assert(await rebooks.first().evaluate(a => a.matches(':focus-visible') && a.querySelector('svg') && a.innerText.trim()));
    await page.locator('.visit-views a[href*="view=&"]').press('Enter');
    await page.waitForURL(url => url.searchParams.get('view') === '');
    assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {view:'',date,search_ref:searchRef,status:'',page:'1'});
    await page.locator('.visit-filters + a').press('Enter');
    await page.waitForURL(url => !url.searchParams.has('search_ref'));
    assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), {view:'',date,status:''});
    assert.equal(await page.locator('#visit-search').inputValue(),'');
    assert.equal(await page.locator('.visit-current time').getAttribute('datetime'),date);
    assert.equal(await page.locator('#visit-search').isHidden(), javaScriptEnabled);

    await page.goto(origin+'/appointments?view=all');
    assert.equal(await page.locator('.visit-rebook').count(),2);
    assert.equal(await page.locator('.visit-next-booking').count(),0);
    await page.locator('.visit-views a[href*="status=recent_missed"]').press('Enter');
    await page.waitForURL(url => url.searchParams.get('status') === 'recent_missed');
    assert.equal(await page.locator('#visit-status').isHidden(), javaScriptEnabled);
    assert.equal(await page.locator('.visit-rebook').count(),3);
    await fits();

    if (javaScriptEnabled) {
        for (const [width, view, selector] of [[390,'','.visit-agenda'],[820,'','.visit-board'],[390,'all','.visit-registry']]) {
            await page.setViewportSize({width,height:844});
            const params = {view, date, search_ref:searchRef, status:'booked', ...(view ? {page:'2'} : {})};
            await page.goto(origin+'/appointments?'+new URLSearchParams(params));
            await page.locator(selector+' a[href*="/appointment/305?"]').press('Enter');
            await page.waitForURL(url => url.pathname === '/appointment/305');
            assert(!decodeURIComponent(page.url()).includes(search));
            await page.locator('nav.care-actions a[href*="/appointments?"]').press('Enter');
            await page.waitForURL(url => url.pathname === '/appointments' && url.hash === '#visit-305');
            assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), params);
            assert.equal(await page.locator('#visit-search').inputValue(),search);
            const target = page.locator(selector+' a[href*="/appointment/305?"]:focus');
            await target.waitFor();
            assert(await target.evaluate(link => {
                const box = link.getBoundingClientRect();
                return link.contains(document.elementFromPoint(box.x + box.width/2, box.y + box.height/2));
            }), 'Returned visit should remain on screen after stacking');
        }
        await page.goto(origin+'/appointments?view=all&empty=1#visit-305');
        await page.locator('.visit-heading h1:focus').waitFor();
    }

    role = 'none';
    await page.goto(origin+'/appointments?view=all&status=recent_missed');
    assert.equal(await page.locator('.visit-next-booking,.visit-rebook,[data-booking-create-open],a[href*="/appointment/calendar"],[data-clinical-print],a[href*="/edit"]').count(),0);
    await page.goto(origin+'/appointments?view=all&status=recent_missed&empty=1');
    assert(await page.locator('.records-note').isVisible());
    assert.equal(await page.locator('.visit-next-booking,.visit-rebook').count(),0);
    assert(await page.locator('.visit-filters + a').isVisible());
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS appointment registry',locale,javaScriptEnabled ? 'JS' : 'no JS');
}

(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM, chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) for (const js of [true,false]) await check(browser,locale,js);
    } finally { await browser.close(); }
})();
