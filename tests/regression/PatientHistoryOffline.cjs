// Intercept every request. Render the controller and workspace with synthetic model doubles.
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const origin = 'http://127.0.0.1:57526';

function fixture() {
    let session = {};
    return (url, locale, role = '') => {
        assert.equal(url.origin, origin);
        const output = execFileSync('php', ['tests/_support/fixtures/PatientHistory.php', locale, url.search.slice(1), role, url.pathname],
            {input:JSON.stringify(session), maxBuffer:5*1024*1024});
        const result = JSON.parse(output);
        session = result.session;
        return result.body;
    };
}

function recordReturn(record, tab) {
    const target = record.searchParams.get('return_to');
    assert.deepEqual([...record.searchParams.keys()], ['return_to']);
    assert.match(target, new RegExp('^patient/101[?]tab='+tab+'&history_ref=[a-f0-9]{32}$'));
    return new URL('/'+target, origin);
}

// Exercise actual PHP producers, destination controllers, and Back links without a browser.
function sourceChecks(locale) {
    const render = fixture();
    const q = locale === 'ar' ? 'موعد' : 'rare';
    const link = (html, pattern) => new URL(html.match(pattern)[1].replaceAll('&amp;', '&'));
    const otherLocale = locale === 'ar' ? 'en' : 'ar';
    const role = 'contracts';
    const backLink = /class="(?:contract-top-actions|clinical-actions)">\s*<a [^>]*href="([^"]+)"/;
    const cursor = {event_at:'2023-11-14 22:14:11',source_rank:0,source_order:0,id:51};
    for (const tab of ['timeline', 'examinations']) {
        const url = new URL('/patient/101', origin);
        url.search = new URLSearchParams({tab, history_start:'2023-11-14', history_end:'2023-11-15',
            history_q:q, history_before:Buffer.from(JSON.stringify(cursor)).toString('base64url')});
        const panel = body => body.split('id="'+tab+'-content"')[1].split(/<div id="\w+-content"/)[0];
        const body = panel(render(url, locale, role));
        const record = link(body, tab === 'timeline' ? /<a href="([^"]+)" class="patient-timeline-link"/ : /data-href="([^"]+)"/);
        assert.equal(record.pathname, tab === 'timeline' ? '/contracts/5' : '/examination/4');
        const expected = recordReturn(record, tab);
        const back = link(render(record, otherLocale, role), backLink);
        assert.equal(back.href, expected.href);
        const returned = render(back, otherLocale, role);
        assert(returned.includes('id="historySearch" maxlength="200" value="'+q+'"'));
        for (const [id, date] of [['startDate','2023-11-14'],['endDate','2023-11-15']]) {
            assert.match(returned, new RegExp('id="'+id+'"[^>]*value="'+date+'"'));
        }
        assert(panel(returned).includes('rare موعد'));
        assert(!panel(returned).includes('history_q'));
        const latest = link(panel(returned), /<nav[^>]*>[\s\S]*?<a href="([^"]+)"/);
        const first = panel(render(latest, otherLocale, role));
        assert(!first.includes('rare موعد'));
        const older = link(first, /rel="next" href="([^"]+)"/);
        assert(older.searchParams.has('history_before') && !older.searchParams.has('history_q'));
        const expired = fixture()(back, locale, role);
        assert.match(panel(expired), /<p role="status">[^<]+<\/p>/);
        assert(!panel(expired).includes('rare موعد'));
        if (tab === 'timeline') {
            const fallback = origin+'/examination/4';
            // A restricted user cannot use a former patient or exam link as their recovery route.
            assert.equal(link(render(record, locale, 'restricted'), backLink).href, origin+'/profile');
            for (const value of ['patient/102?tab=timeline','//foreign.invalid/','patient/101?tab=timeline&return_to=users']) {
                record.searchParams.set('return_to', value);
                assert.equal(link(render(record, locale, role), backLink).href, fallback);
            }
        }
    }
    const visits = new URL('/patient/101?tab=appointments&history_start=2023-11-14',origin);
    const related = render(visits,locale,'related');
    const appointments = related.split('id="appointments-content"')[1].split('</table>')[0];
    const visit = link(appointments,/data-href="([^"]+)"/);
    const exam = link(appointments,/href="([^"]+\/examination\/4[?][^"]+)"/);
    const treatment = link(appointments,/href="([^"]+\/treatment\/6[?][^"]+)"/);
    const visitBack = recordReturn(visit,'appointments');
    assert.equal(recordReturn(exam,'appointments').href,visitBack.href);
    assert.equal(recordReturn(treatment,'appointments').href,visitBack.href);
    const back = link(render(exam,locale,'related'),backLink);
    assert.equal(back.href,visitBack.href);
    const resumed = render(back,locale,'related');
    assert.match(resumed,/id="startDate"[^>]*value="2023-11-14"/);
    assert.match(resumed.split('id="appointments-content"')[1],/Exam 4/);
    const treatments = related.split('id="treatments-content"')[1].split('</table>')[0];
    recordReturn(link(treatments,/data-href="([^"]+)"/),'treatments');
    console.log('PASS', locale, 'history source, record Back, locale change, continuation and expiry');
}

async function check(browser, locale, width, javaScriptEnabled) {
    const page = await browser.newPage({offline:true, serviceWorkers:'block', javaScriptEnabled, viewport:{width,height:840}});
    page.setDefaultTimeout(4000);
    const errors = [];
    const render = fixture();
    page.on('pageerror', e => errors.push(e.message));
    let loads = 0, role = "";
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || route.request().method() !== 'GET') return route.abort();
        if (['/patient/101','/examination/4'].includes(url.pathname)) {
            assert(++loads < 20, 'navigation loop');
            const body = render(url, locale, role);
            return route.fulfill({contentType:'text/html;charset=utf-8',body});
        }
        if (/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
        return route.abort();
    });
    const q = locale === 'ar' ? 'موعد' : 'rare';
    const url = origin+'/patient/101?return_to=patient&history_start=2023-11-14&history_end=2023-11-15&history_q='+encodeURIComponent(q);
    await page.goto(url);
    const reads = () => page.getAttribute('body','data-reads');
    assert.equal(await reads(),'1');
    assert.equal(await page.locator('[data-deferred-history]').count(),3);
    assert.equal(await page.locator('#finances-tab,#contracts-tab,#attachments-tab').count(),0);
    const selected = async name => {
        await page.locator('#'+name+'-content').waitFor({state:'visible'});
        assert.equal(new URL(page.url()).searchParams.get('tab'),name);
        if (javaScriptEnabled) assert.equal(await page.getAttribute('#'+name+'-tab','aria-selected'),'true');
    };
    if (javaScriptEnabled) {
        await page.focus('#timeline-tab');
        await page.keyboard.press(locale === 'ar' ? 'ArrowLeft' : 'ArrowRight');
        assert.equal(await page.evaluate(()=>document.activeElement.id),'examinations-tab');
        await Promise.all([page.waitForNavigation(),page.keyboard.press('Enter')]);
        assert.equal(await page.evaluate(()=>document.activeElement.id),'examinations-tab');
    } else {
        await page.locator('noscript a[href*="tab=examinations"]').click();
    }
    await selected('examinations');
    assert.equal(await reads(),'2');
    for (let i=0;i<4;i++) {
        assert.equal(await page.locator('#examinations-content tbody tr').count(),0);
        await Promise.all([page.waitForNavigation(),page.locator('#examinations-content [rel=next]').click()]);
        await selected('examinations');
    }
    const deep = page.url();
    const params = new URL(deep).searchParams;
    assert(params.has('history_before'));
    for (const [key,value] of new URL(url).searchParams) assert.equal(params.get(key),value);
    assert.match(await page.locator('#examinations-content tbody').innerText(), /rare موعد/);
    const row = page.locator('#examinations-content tbody tr').first();
    const record = new URL(await row.getAttribute('data-href'));
    const back = recordReturn(record, 'examinations');
    assert.equal(await row.locator('a').getAttribute('href'),record.href);
    await Promise.all([page.waitForNavigation(), row.locator(javaScriptEnabled ? 'td:first-child' : 'a').click()]);
    assert.equal(page.url(),record.href);
    const backLink = page.locator('.clinical-actions a').first();
    assert.equal(await backLink.getAttribute('href'), back.href);
    await Promise.all([page.waitForNavigation(),backLink.click()]);
    await selected('examinations');
    assert.equal(page.url(),back.href);
    assert.equal(await page.inputValue('#historySearch'),q);
    for (const [id, iso] of [['startDate','2023-11-14'],['endDate','2023-11-15']]) {
        const shown = await page.inputValue('#'+id);
        if (javaScriptEnabled) {
            assert.equal(shown, await page.evaluate(value => window.formatClinicDateFromIso(value), iso));
            assert.equal(await page.evaluate(value => window.parseClinicDateToIso(value), shown), iso);
        } else {
            assert.equal(shown, iso);
        }
    }
    assert.match(await row.innerText(),/rare موعد/);
    if (javaScriptEnabled) {
        assert.equal(await page.evaluate(()=>document.activeElement.id),'examinations-tab');
        await Promise.all([page.waitForNavigation(),page.click('[data-patient-history-clear]')]);
        assert(!new URL(page.url()).searchParams.has('history_ref'));
        assert.equal(await page.inputValue('#historySearch'),'');
        assert.equal(await page.locator('#examinations-content tbody tr').count(),100);
        await page.goto(deep);
        await page.click('#timeline-tab');
        await selected('timeline');
        assert(!new URL(page.url()).searchParams.has('history_before'));
        await page.click('#examinations-tab');
        assert.equal(page.url(),deep);
        await Promise.all([page.waitForNavigation(),page.click('#appointments-tab')]);
        await selected('appointments');
        assert(!new URL(page.url()).searchParams.has('history_before'));
        await page.goBack();
        await selected('examinations');
        assert.equal(page.url(),deep);
        await page.goto(url+'&fixture=short');
        const before = loads;
        assert.equal(await reads(),'1');
        for (const name of ['appointments','treatments','examinations']) {
            await page.click('#'+name+'-tab');
            await selected(name);
        }
        assert.equal(loads,before);

        role = 'ledger';
        await page.goto(origin+'/patient/101?tab=finances&ledger_page=2&ledger_sort=2&ledger_dir=asc');
        await selected('finances');
        const ledger = page.locator('#ledger-pages');
        const prior = await ledger.getAttribute('data-ledger-return');
        assert.equal(prior,'patient/101?tab=finances&ledger_sort=2&ledger_dir=asc&ledger_page=2');
        const lastRow = await page.locator('#finances-content tbody tr').first().innerText();
        for (const name of ['examinations','finances']) {
            await Promise.all([page.waitForNavigation(),page.click('#'+name+'-tab')]);
            await selected(name);
        }
        assert.equal(await ledger.getAttribute('data-ledger-return'),prior);
        assert.equal(await page.locator('#finances-content tbody tr').first().innerText(),lastRow);
    }
    role = '';
    await page.goto(origin+'/patient/101?tab=timeline');
    await selected('timeline');
    const cards = page.locator('.patient-timeline-node');
    assert.equal(await cards.count(), 100);
    const completed = locale === 'ar' ? 'مكتمل' : 'Completed';
    for (const [position, id] of [[0,450], [99,351]]) {
        const card = cards.nth(position);
        assert.equal(await card.locator('.patient-timeline-status-label').innerText(), completed);
        const link = card.locator('a');
        assert.equal(new URL(await link.getAttribute('href')).pathname, '/examination/'+id);
        assert.equal((await card.innerText()).match(/routine/g)?.length, 1);
    }
    if (width === 390) {
        await page.setViewportSize({width:320,height:780});
        await page.evaluate(()=>document.documentElement.style.setProperty('font-size', '200%', 'important'));
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= 321));
        assert(await cards.evaluateAll(rows=>rows.every(r=>r.scrollWidth<=r.clientWidth+1)));
        const last = cards.last().locator('a');
        await last.focus();
        assert(await last.evaluate(link=>link===document.activeElement && link.getBoundingClientRect().top < innerHeight
            && link.getBoundingClientRect().bottom > 0));
    }
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('PASS',locale,width,{javaScriptEnabled});
}
(async()=>{
    for (const locale of ['en','ar']) sourceChecks(locale);
    if (process.argv.includes('--source-only')) return;
    const {chromium} = require('playwright-core');
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) {
            for (const width of [390,768,1366]) await check(browser,locale,width,true);
            await check(browser,locale,390,false);
        }
    } finally { await browser.close(); }
})();
