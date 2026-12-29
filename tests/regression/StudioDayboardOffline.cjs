// No database or listener. Only the synthetic presenter and local assets run.
const launchOfflineBrowser = require('./StudioOfflineBrowser.cjs');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');

async function check(browser, locale, width) {
    const markup = execFileSync('php', ['tests/_support/fixtures/StudioDayboard.php',locale], {encoding:'utf8'});
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:800}});
    page.setDefaultTimeout(4000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const origin = 'http://127.0.0.1:57526';
    const slots = ['09:00','10:00','11:00','12:00','13:00'].map(value=>({display:value,value}));
    await page.route('**/*', route => {
        if (route.request().method() !== 'GET') errors.push('Unexpected write');
        if (route.request().url() === origin+'/') {
            return route.fulfill({contentType:'text/html;charset=utf-8',
                body:'<!doctype html><html lang="'+locale+'" dir="'+(locale==='ar'?'rtl':'ltr')+
                    '"><body class="studio"><main id="calendar-daily">'+markup+'</main></body></html>'});
        }
        if (route.request().resourceType() === 'fetch') return route.fulfill({json:slots});
        return route.abort();
    });
    await page.goto(origin);
    for (const file of ['studio','studio-theme','studio-workspace','studio-scale','studio-security',
        'studio-controls','studio-forms','studio-create-dialog','studio-care','studio-calendar']) {
        await page.addStyleTag({path:'public/assets/css/'+file+'.css'});
    }
    for (const file of ['patient-picker','booking','create-dialog','dayboard']) {
        await page.addScriptTag({path:'public/assets/js/studio-'+file+'.js'});
    }
    await page.locator('[data-group=room]').press('Enter');
    for (const [group, id] of [['7','7'],['8','8'],['historical','99'],['0','0']]) {
        const column = page.locator('[data-board-room="'+group+'"]');
        assert.equal(await column.locator('article:visible').count(),1);
        assert.equal(await column.locator('article').getAttribute('data-room-id'),id);
        assert.equal(await column.locator('[data-room-count]').innerText(),'1');
        assert.equal(await column.locator('button').count(), Number(group==='7'||group==='8'));
    }
    assert.equal(await page.locator('[data-visit-doctor]:visible').count(),4);
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await page.locator('[data-group=doctor]').click();
    assert.equal(await page.locator('[data-provider-user-id] article:visible').count(),4);
    await page.locator('[data-group=room]').click();
    await page.locator('[data-board-room="7"] button').click();
    assert.equal(await page.locator('#roomSelect').inputValue(),'7');
    await page.locator('#bookingWalkIn').check();
    assert(await page.locator('#roomSelect').isDisabled());
    await page.keyboard.press('Escape');
    await page.locator('[data-create-discard] [data-intake-discard]').click();
    const opener = page.locator('[data-board-room="8"] button');
    await opener.click();
    assert.equal(await page.locator('#roomSelect').inputValue(),'8');
    assert(await page.locator('#roomSelect').isEnabled());
    const fullPage = await page.locator('#booking-create-dialog form footer>a').evaluate(link=>link.href);
    assert.equal(new URL(fullPage).searchParams.get('room_id'),'8');
    assert.equal(await page.locator('#providerSelect').inputValue(),'');
    const day = page.locator('#appointmentDate');
    const notes = page.locator('#booking-notes');
    const expand = page.locator('[data-expand-booking]');
    const link = page.locator('#booking-create-dialog form footer>a');
    const before = new URL(fullPage);
    await day.fill('2026-12-31');
    await page.locator('#duration').fill('37');
    await notes.fill('Keep this note in the form');
    await page.locator('#providerSelect').selectOption({index:1});
    await page.locator('#booking-time-choices button').nth(1).click();
    const draft = () => page.locator('#booking-create-dialog form').evaluate(form=>[...new FormData(form)]);
    const values = await draft();
    await expand.click();
    assert(await page.locator('#booking-create-dialog.is-expanded').isVisible());
    assert.deepEqual(await draft(),values);
    const changed = new URL(await link.evaluate(a=>a.href));
    assert.equal(changed.searchParams.get('room_id'),'8');
    assert.equal(changed.searchParams.get('date'),'2026-12-31');
    assert.equal(changed.searchParams.get('return_to'),before.searchParams.get('return_to'));
    assert(!changed.searchParams.has('notes'));
    assert.equal(await notes.inputValue(),'Keep this note in the form');
    await expand.click();
    await page.keyboard.press('Escape');
    await page.locator('[data-create-discard] [data-intake-discard]').click();
    await opener.click();
    assert.equal(await day.inputValue(),'2026-12-30');
    assert.equal(await link.evaluate(a=>a.href),fullPage);
    assert.equal(await notes.inputValue(),'');
    await page.keyboard.press('Escape');
    await page.locator('#booking-create-dialog').waitFor({state:'hidden'});
    assert(await opener.evaluate(node=>node === document.activeElement));
    await opener.press('Enter');
    await page.locator('#booking-time-choices button').nth(1).click();
    assert.equal(await page.locator('#appointmentTime').inputValue(),'10:00');
    await page.locator('#appointmentTime').selectOption('13:00');
    assert.equal(await page.locator('#booking-time-choices [aria-pressed=true]').count(),0);
    await page.keyboard.press('Escape');
    await page.locator('[data-create-discard]').waitFor();
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(locale,width,'room grouping, initial state and draft protection passed');
}

(async () => {
    const browser = await launchOfflineBrowser();
    try {
        for (const locale of ['en','ar']) for (const width of [320,390,768,1366]) await check(browser,locale,width);
    } finally { await browser.close(); }
})();
