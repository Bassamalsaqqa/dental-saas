// Local PHP presenters and intercepted requests only. Run at the project root with sandboxed Chromium.
'use strict';
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const origin = 'http://127.0.0.1:57526';
const audit = readFileSync('tests/regression/StudioWorkflowBrowser.js', 'utf8');

function render(locale) {
    const php = (...args) => execFileSync('php', args, {encoding:'utf8'});
    const shell = php('tests/_support/fixtures/StudioSearchShell.php', locale, 'studio');
    const [content, scripts] = JSON.parse(php('-r', `
        ob_start();
        require 'tests/_support/fixtures/PatientWorkflowPresenter.php';
        ob_end_clean();
        $html = view('patient/index');
        echo json_encode([$html, $reviewScripts], JSON_THROW_ON_ERROR);
    `, locale, 'directory'));
    const styles = content.slice(0, content.indexOf('<header'));
    return shell.replace(/<link [^>]*https:\/\/fonts\.[^>]*>/g, '')
        .replace(/<link [^>]*studio-security\.css/, match => styles + match)
        .replace('</main>', () => content.slice(styles.length) + '</main>')
        .replace('<template id="studio-action-icons">', match => scripts + match);
}

async function check(browser, locale, width) {
    const html = render(locale);
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:844}});
    const rows = Array.from({length:101}, (_, i) => ({
        id:i+1, name:(locale === 'ar' ? 'مريض تجريبي ' : 'Test patient ') + (i+1), patient_id:'TEST-'+(i+1),
        phone:'+000 000-0000', email:'test@example.invalid', status:'active', examinations:3, created_at:'2026-12-19',
    }));
    const errors = [], requests = [];
    page.setDefaultTimeout(6000);
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const req = route.request(), url = new URL(req.url());
        if (url.origin === origin && req.method() === 'GET') {
            if (url.pathname === '/patients') return route.fulfill({body:html,contentType:'text/html;charset=utf-8'});
            if (/^\/assets\/(css|js)\/[\w-]+\.(css|js)$/.test(url.pathname) || url.pathname === '/assets/images/favicon.png')
                return route.fulfill({path:'public'+url.pathname});
            if (url.pathname === '/patient/get-statistics') return route.fulfill({json:{total_patients:rows.length}});
        }
        if (url.href === origin+'/patient/get-data' && req.method() === 'POST') {
            const params = new URLSearchParams(req.postData());
            const start = Number(params.get('start')), length = Number(params.get('length')), term = params.get('search[value]');
            requests.push([start,length,term]);
            if (term === 'denied') return route.fulfill({status:403});
            const filtered = rows.filter(row => row.patient_id.includes(term));
            return route.fulfill({json:{recordsFiltered:filtered.length, data:filtered.slice(start,start+length)}});
        }
        errors.push(req.method()+' '+url.pathname);
        return route.abort();
    });
    // Count live cell wrapping directly, without a machine-specific stopwatch threshold.
    await page.addInitScript(() => {
        window.liveWraps = 0;
        new MutationObserver(changes => {
            for (const {target,addedNodes} of changes) {
                if (target.matches?.('#directory-table tr:not(.studio-skeleton) > td'))
                    for (const node of addedNodes) if (node.classList?.contains('grid-cell')) window.liveWraps++;
            }
        }).observe(document,{childList:true,subtree:true});
    });
    const table = page.locator('#directory-table'), cards = page.locator('#directory-mobile-records');
    const resize = w => page.setViewportSize({width:w,height:844});
    async function ready(first, count) {
        const narrow = page.viewportSize().width <= 750;
        await page.waitForFunction(({first,count,narrow}) =>
            document.querySelector('#directory-panel[aria-busy=false]') &&
            document.querySelector('#directory-table [data-record]')?.dataset.record === String(first) &&
            document.querySelectorAll('#directory-table [data-record]').length === count &&
            document.querySelectorAll('.directory-mobile-record').length === (narrow ? count : 0) &&
            document.querySelectorAll('#directory-panel .studio-icon-action svg').length === count * (narrow ? 2 : 3),
        {first,count,narrow});
        assert.equal(await table.isVisible(), !narrow);
        assert.equal(await cards.isVisible(), narrow);
        assert.equal(await table.locator('tbody td > .grid-cell').count(), 5*count);
        assert.equal(await page.evaluate(() => window.liveWraps), 0);
        // Paging transitions the enabled button from the muted to the active fill.
        await page.evaluate(() => Promise.allSettled(document.getAnimations().map(a => a.finished)));
        assert.deepEqual((await page.evaluate(audit)).failures, []);
        const record = narrow ? cards.locator('article').first() : table.locator('tbody tr').first();
        assert((await record.textContent()).includes(rows[first-1].name));
        assert.deepEqual(await record.locator('a').evaluateAll(links => links.map(a => a.href)), [
            origin+'/patient/'+first+'?return_to=patients', origin+'/patient/'+first+'/edit?return_to=patients',
            origin+'/appointment/create?patient_id='+first+'&return_to=patients',
        ]);
    }
    await page.goto(origin+'/patients');
    await ready(1,100);
    const trigger = () => page.locator('#directory-table .directory-action:visible, .directory-mobile-record nav button:visible').first();
    await trigger().press('Enter');
    await page.locator('#directory-actions[open]').waitFor();
    assert.equal(await page.textContent('#directory-record-title'), rows[0].name);
    await resize(width > 750 ? 750 : 751);
    await ready(1,100);
    await page.keyboard.press('Escape');
    await page.locator('#directory-table .directory-action:focus, .directory-mobile-record nav button:focus').waitFor();
    await resize(390);
    await ready(1,100);
    await page.emulateMedia({media:'print'});
    assert(await cards.isHidden());
    assert.equal(await table.locator('tbody tr:visible').count(), 100);
    assert.equal(await table.locator('.row-actions:visible').count(), 0);
    await page.emulateMedia({media:'screen'});
    await page.locator('#directory-next').press('Enter');
    await ready(101,1);
    await resize(768);
    await ready(101,1);
    await page.locator('#directory-prev').press('Enter');
    await ready(1,100);
    // A single typing burst must send only the final patient query.
    await page.locator('#directory-search').evaluate(input => {
        for (const prefix of ['T', 'TE', 'TEST-', 'TEST-7', 'TEST-73']) {
            input.value = prefix;
            input.dispatchEvent(new Event('input', {bubbles:true}));
        }
    });
    await ready(73,1);
    await resize(390);
    await ready(73,1);
    await page.fill('#directory-search','denied');
    await page.locator('#directory-retry').waitFor();
    assert.equal(await cards.locator('article').count(), 0);
    assert.equal(await table.locator('[data-record]').count(), 0);
    await resize(1366);
    assert.equal(await table.locator('[data-record]').count(), 0);
    await resize(390);
    await page.fill('#directory-search','empty');
    await cards.locator('p').waitFor();
    assert.equal(await cards.textContent(), await table.locator('tbody').textContent());
    assert(await page.locator('#directory-retry').isHidden());
    assert.deepEqual(requests, [[0,100,''], [100,100,''], [0,100,''], [0,100,'TEST-73'], [0,100,'denied'], [0,100,'empty']]);
    assert.deepEqual(errors, []);
    await page.close();
    console.log('PASS patient registry', locale, width);
}

(async () => {
    const {chromium} = require('playwright-core');
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM, chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        await check(browser, 'en', 1366);
        await check(browser, 'ar', 390);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
