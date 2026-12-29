// Synthetic presenter, local Studio assets and intercepted transition responses only.
const { chromium } = require('playwright-core');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');

async function check(browser, locale, width, scenario, role, status, supersede) {
    const fixture = language => execFileSync('php', ['tests/_support/fixtures/DashboardTodayTablePresenter.php',
        language, 'allowed', scenario, role], {encoding:'utf8'});
    const dir = locale === 'ar' ? 'rtl' : 'ltr';
    const styles = ['studio','studio-theme','studio-workspace','studio-forms','studio-create-dialog',
        'studio-dashboard','studio-scale','studio-security','studio-controls'];
    const render = language => `<!doctype html><html lang="${language}" dir="${language === 'ar' ? 'rtl' : 'ltr'}"><meta charset="utf-8">
        ${styles.map(name => `<link rel="stylesheet" href="/assets/css/${name}.css">`).join('')}
        <meta name="studio-context" content="fixture-one">
        <script defer src="/assets/js/studio.js"></script>
        <body id="application"><a class="language-switch" lang="${language === 'ar' ? 'en' : 'ar'}" href="/translated">Language</a><nav id="studio-nav"></nav><main id="studio-workspace">${fixture(language)}</main></body></html>`;
    const html = render(locale);
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:850}});
    page.setDefaultTimeout(3500);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const nextRevision = 'a'.repeat(64);
    const revisions = new Map();
    let posts = 0, release, started;
    const pending = new Promise(resolve => { release = resolve; });
    const submitted = new Promise(resolve => { started = resolve; });
    const origin = 'http://127.0.0.1:57526';
    await page.route('**/*', async route => {
        const req = route.request(), url = new URL(req.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/detail') return route.fulfill({contentType:'text/html',body:'<main>Detail</main>'});
        if (url.pathname === '/translated') return route.fulfill({contentType:'text/html',
            body:render(locale === 'ar' ? 'en' : 'ar')});
        if (url.pathname === '/dashboard') return route.fulfill({contentType:'text/html',body:html});
        if (/^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname))
            return route.fulfill({path:'public' + url.pathname});
        if (req.method() === 'POST') {
            const revision = req.postData()?.match(/name="record_revision"\r?\n\r?\n([a-f0-9]{64})\r?\n/)?.[1];
            if (!revision || revision !== revisions.get(url.pathname)) errors.push('Missing or stale review ' + url.pathname);
            revisions.set(url.pathname, nextRevision);
        }
        if (req.method() === 'POST' && url.pathname === '/appointment/105/transition' && supersede === 'conflict') {
            posts++;
            return route.fulfill({status:409,json:{success:false,current_status:'in_chair',record_revision:nextRevision}});
        }
        if (req.method() === 'POST' && url.pathname === '/appointment/105/transition' && supersede === 'patient') {
            posts++;
            return route.fulfill({json:{success:true,record_revision:nextRevision,status:posts === 2 ? 'ready' : 'in_chair'}});
        }
        if (req.method() === 'POST' && url.pathname === '/appointment/104/transition') {
            posts++;
            started();
            if (supersede) await pending;
            if (status === 'changed') return route.fulfill({status:409, json:{
                success:false, error:'APPOINTMENT_REVIEW_CHANGED', requires_review:true, current_status:'ready'
            }});
            return route.fulfill({status, json:{success:status === 200,status:'in_chair',current_status:'in_chair',record_revision:nextRevision}});
        }
        errors.push(url.pathname);
        return route.abort();
    });
    await page.goto(origin + '/dashboard');
    assert.deepEqual(errors, []);
    assert.equal(await page.evaluate(() => getComputedStyle(document.body).direction), dir);
    if (role === 'no_appointments') {
        assert.equal(await page.locator('#tab-today, #today-completed, [data-visit-id], [href*="status=completed"]').count(), 0);
        await page.close();
        return;
    }
    assert.equal(await page.locator('#tab-today').getAttribute('aria-selected'), 'true');
    assert.equal(await page.locator('#visit-filter option[value=completed]').count(), 0);
    if (scenario === 'mixed' || scenario === 'completed_only') {
        const completed = page.locator('#today-completed');
        assert(await completed.isVisible());
        assert.equal(await completed.getAttribute('href'), origin + '/appointments?date=2026-03-17&status=completed');
        assert.equal(await completed.locator('#count-completed').innerText(), scenario === 'mixed' ? '1' : '3');
        assert(await completed.evaluate(el => el.getBoundingClientRect().left >= 0 && el.getBoundingClientRect().right <= innerWidth));
        assert.equal(await page.locator('#count-tab-today').innerText(), scenario === 'mixed' ? '8' : '0');
    }
    if (scenario === 'completed_only') {
        const bar = page.locator('.visit-filters-bar');
        assert(await bar.isHidden());
        await page.locator('#tab-today').press('End');
        assert(await page.locator('#tab-upcoming:focus').count());
        assert(await page.locator('#today-completed').isHidden());
        assert(await bar.locator('[data-filter=waiting]').isHidden());
        assert.deepEqual(await bar.locator('option:enabled').evaluateAll(options => options.map(o => o.value)),
            ['all', 'booked']);
        assert(await bar.isHidden());
        const unique = page.locator('[data-visit-id="200"] .visit-person');
        assert(await unique.isVisible());
        assert.equal(await unique.locator('.patient-code').textContent(), '#200');
        assert.equal(await unique.locator('.patient-code').isVisible(), width === 1600);
        assert.equal(await bar.locator('[data-filter=all] .filter-count').textContent(), '(1)');
        await page.keyboard.press('Home');
        assert(await page.locator('#tab-today:focus').count());
        assert(await bar.isHidden());
        assert.equal(await page.locator('#count-tab-today').innerText(), '0');
        assert(await page.locator('#today-finished').isVisible());
        assert.equal(await page.locator('#count-completed').innerText(), '3');
        assert.equal(await page.locator('[href*="appointment/create"]').count(), 0);
    } else if (scenario === 'mixed') {
        assert.equal(await page.locator('#panel-today .visit-entry:visible').count(), 8);
        await page.locator('[data-filter=waiting]').press('Enter');
        assert.equal(await page.locator('#panel-today .visit-entry:visible').count(), 2);
        assert.equal(await page.locator('#count-completed').innerText(), '1');
        assert(await page.locator('#today-finished').isHidden());
        if (width === 390) {
            await page.locator('#tab-upcoming').press('Enter');
            await page.goto(origin + '/detail');
            await page.goBack();
            assert.equal(await page.locator('#tab-upcoming').getAttribute('aria-selected'), 'true');
            await page.locator('#tab-today').press('Enter');
            assert.equal(await page.locator('#visit-filter').inputValue(), 'waiting');
            await page.locator('.language-switch').click();
            await page.waitForURL(origin + '/translated');
            assert.equal(await page.locator('#visit-filter').inputValue(), 'waiting');
            assert.equal(await page.evaluate(() => sessionStorage.getItem('studio.today.language')), null);
            await page.evaluate(locale => sessionStorage.setItem('studio.today.language',JSON.stringify({
                marker:'fixture-other-clinic', locale, expires:Date.now()+30000, upcoming:true
            })),locale);
            await page.goto(origin + '/dashboard');
            assert.equal(await page.locator('#tab-today').getAttribute('aria-selected'),'true');
            assert.equal(await page.locator('#visit-filter').inputValue(),'all');
        }
    } else {
        const waiting = page.locator('[data-filter=waiting]');
        await waiting.press('Enter');
        const row = page.locator('[data-visit-id="104"]');
        assert.equal(await row.locator('.status-badge-text').innerText(), locale === 'ar' ? 'جاهز للطبيب' : 'Ready for doctor');
        if (width === 390) {
            const time = await row.locator('.visit-link').boundingBox();
            assert(time.width >= 44 && time.height >= 44, 'Appointment detail target stays usable on a phone');
        }
        const restricted = role === 'appointments_only';
        const name = locale === 'ar' ? 'سارة خليل' : '<Test> Patient';
        const codes = restricted ? {104:'#104', 105:'#105'} : {104:'P-0504', 105:'P-0505'};
        for (const id of ['104','105']) {
            const visit = page.locator('[data-visit-id="' + id + '"]');
            const revision = await visit.getAttribute('data-record-revision');
            assert.match(revision, /^[a-f0-9]{64}$/);
            revisions.set('/appointment/' + id + '/transition', revision);
            const person = visit.locator('.visit-person');
            const code = person.locator('.patient-code');
            assert(await person.locator('.patient-name').isVisible());
            assert.equal(await person.locator('.patient-name').textContent(), name);
            assert(await code.isVisible(), 'Distinguish both patients before selection at ' + width);
            assert.equal(await code.innerText(), codes[id]);
            assert((await person.getAttribute('aria-label')).includes(codes[id]));
            assert.equal(await code.getAttribute('id'), 'file-today-' + id);
            assert.equal(await visit.locator('.visit-link').getAttribute('aria-describedby'), await code.getAttribute('id'));
        }
        const identity = name + ' · ' + codes[104];
        assert.equal(await row.locator('.visit-person').getAttribute('href'),
            origin + (restricted ? '/appointment/104' : '/patient/504') + '?return_to=dashboard');
        const other = page.locator('[data-visit-id="105"]');
        assert.equal(await other.locator('.transition-btn').count(), 1);
        assert.equal(await other.locator('.transition-btn').isVisible(), width === 1600);
        if (width === 1600) {
            assert.notEqual(await row.locator('.patient-code').textContent(), await other.locator('.patient-code').textContent());
            await page.locator('[data-filter=in_chair]').click();
            await page.setViewportSize({width:1366,height:850});
            await page.locator('[data-filter=in_chair][aria-checked=true]:visible').waitFor();
            assert(await page.locator('[data-stage-filter]').isHidden());
            assert.equal(await page.locator('.filter-btn[tabindex="0"]:visible').count(),1);
            assert.equal(await page.locator('#visit-filter').inputValue(), 'in_chair');
            await waiting.press('Enter');
        }
        const person = row.locator('.visit-person');
        const pane = page.locator('[data-visit-pane]');
        const sheet = page.locator('#visit-sheet');
        const form = await page.locator('form[action$="/appointment/104/transition"]').elementHandle();
        await person.press('Enter');
        assert(await pane.locator('h2:focus').count());
        assert.equal(await pane.locator('h2').textContent(), name);
        assert.equal(await pane.locator('[data-code]').innerText(), codes[104]);
        assert.equal(await pane.locator('[data-file-link]:visible').count(), restricted ? 0 : 1);
        assert.equal(await sheet.isVisible(), width < 992);
        assert(await form.evaluate(node => node.closest('[data-visit-pane]') !== null));
        if (role === 'full_exam' && status === 200 && !supersede) {
            const checker = require('node:fs').readFileSync('tests/regression/StudioWorkflowBrowser.js', 'utf8');
            const rejected = async () => (await page.evaluate(checker)).failures.includes('dashboard visit actions and secondary links');
            const dismiss = pane.locator('[data-dismiss-visit]');
            const name = await dismiss.getAttribute('aria-label');
            assert.equal(await rejected(), false);
            await dismiss.evaluate(node => node.removeAttribute('aria-label'));
            assert.equal(await rejected(), true);
            await dismiss.evaluate((node, label) => node.setAttribute('aria-label', label), name);
            await dismiss.evaluate(node => node.style.display = node.closest('dialog') ? 'none' : 'inline-flex');
            assert.equal(await rejected(), true);
            await dismiss.evaluate(node => node.style.removeProperty('display'));
            assert.equal(await rejected(), false);
        }
        const details = pane.locator('.visit-focus-links > [data-details-link]');
        assert.equal(await pane.locator('.visit-focus-links details').count(), 0);
        assert(await details.isVisible());
        assert.equal(await details.getAttribute('href'), origin + '/appointment/104?return_to=dashboard');
        await details.focus();
        assert(await details.evaluate(node => node.matches(':focus') && node.tabIndex === 0));
        assert(await pane.locator('.transition-btn').isVisible());
        await page.keyboard.press('Escape');
        await row.locator('.visit-person:focus').waitFor();
        assert.equal(await sheet.isVisible(), false);
        assert.equal(posts, 0);
        await person.press('Enter');
        assert.equal(posts, 0);
        await pane.locator('.transition-btn').press('Enter');
        if (status === 'changed') {
            const recovery = pane.locator('.visit-action-group a:focus');
            assert.equal(await recovery.getAttribute('href'), origin + '/appointment/104?return_to=dashboard');
            assert.equal(await person.getAttribute('href'), await recovery.getAttribute('href'));
            assert.equal(await pane.locator('form, a[href]').count(), 1);
            assert.equal(await row.getAttribute('data-record-revision'), null);
            const notice = await pane.locator('[role=alert]').innerText();
            assert(notice.includes(identity));
            assert(notice.includes(await page.locator('[data-review-changed]').getAttribute('data-review-changed')));
            await page.keyboard.press('Escape');
            await person.press('Enter');
            assert.equal(await pane.locator('form, a[href]').count(), 1);
            assert.equal(posts, 1);
            assert.deepEqual(errors, []);
            await page.close();
            return;
        }
        if (supersede) {
            await Promise.race([submitted, page.waitForTimeout(3000).then(() => assert.fail('No submission'))]);
            if (await sheet.isVisible()) {
                await page.keyboard.press('Escape');
                await row.locator('.visit-person:focus').waitFor();
            }
            if (supersede === 'file') {
                const link = pane.locator('[data-file-link]');
                await link.focus();
                assert.equal(await link.getAttribute('href'), origin + '/patient/504?return_to=dashboard');
                release();
                await page.locator('[data-visit-id="105"][data-selected]').waitFor();
                assert.equal(await pane.locator('[data-code]').innerText(), codes[105]);
                assert.equal(await link.getAttribute('href'), origin + '/patient/505?return_to=dashboard');
                if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
                    path: process.env.DENTA_FOCUS_EVIDENCE + '/file-focus-' + locale + '-' + status + '.png'
                });
                assert.equal(await page.locator('[data-file-link]:focus').count(),0,
                    'a pending response changed the patient underneath the focused file link');
                assert(await waiting.evaluate(el => document.activeElement === el), 'focus stays on the current waiting filter');
                assert.equal(posts,1);
                assert.deepEqual(errors,[]);
                await page.close();
                return;
            }
            if (supersede === 'focus') {
                const next = page.locator('[data-visit-id="105"] .visit-person');
                await next.focus();
                release();
                await page.waitForSelector('[data-visit-id="104"][data-stage=in_chair]', {state:'attached'});
                if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
                    path: process.env.DENTA_FOCUS_EVIDENCE + '/today-' + locale + '-' + status + '.png'
                });
                assert(await next.evaluate(el => el === document.activeElement), 'A delayed transition must respect a later keyboard choice');
                assert.equal(posts, 1);
                assert.deepEqual(errors, []);
                await page.close();
                return;
            }
            if (supersede === 'conflict') {
                await page.locator('[data-visit-id="105"] .visit-person').press('Enter');
                await pane.locator('.transition-btn').press('Enter');
                const later = page.locator('[data-conflict-for="105"]');
                await later.locator('a').focus();
                release();
                await page.locator('[data-conflict-for="104"]').waitFor();
                assert.equal(await later.locator('a:focus').getAttribute('href'), origin + '/appointment/105?return_to=dashboard');
                assert.equal(posts, 2);
                assert.deepEqual(errors, []);
                await page.close();
                return;
            }
            if (supersede === 'patient') {
                await page.locator('[data-visit-id="105"] .visit-person').press('Enter');
                assert.equal(await pane.locator('[data-code]').innerText(), codes[105]);
                await pane.locator('.transition-btn').press('Enter');
                await page.locator('[data-visit-id="105"][data-stage=ready]').waitFor();
                await pane.locator('.transition-btn').press('Enter');
                await page.locator('#visit-handoff a:focus').waitFor();
            } else {
                await page.locator(supersede).press('Enter');
            }
            release();
            await page.locator('.visit-stale-notice').waitFor({state:'attached'});
            assert.equal(await row.getAttribute('data-stage'), 'in_chair');
            if (supersede === 'patient') {
                const file = await page.locator('[data-visit-id="105"] .patient-code').textContent();
                assert((await page.locator('#visit-handoff p').textContent()).includes(file.trim()));
                assert.equal(await page.locator('#visit-handoff a:focus').getAttribute('href'),
                    origin + '/appointment/105?return_to=dashboard');
                assert.equal(await waiting.locator('.filter-count').innerText(), '(0)');
            } else {
                assert(await page.locator(supersede + ':focus').count(), supersede + ' lost focus to ' +
                    await page.evaluate(() => document.activeElement.id || document.activeElement.className));
            }
            assert.equal(posts, supersede === 'patient' ? 3 : 1);
            assert.deepEqual(errors, []);
            await page.close();
            return;
        }
        await page.waitForSelector('[data-visit-id="104"][data-stage=in_chair]', {state:'attached'});
        assert.equal(await waiting.getAttribute('aria-checked'), 'true');
        assert(await row.isHidden());
        assert(await page.locator('[data-visit-id="105"]').isVisible());
        const notice = page.locator('#visit-handoff');
        if (status === 200) {
            const link = notice.locator('a:focus');
            assert.equal(await link.getAttribute('aria-describedby'), 'visit-handoff-message');
            assert.equal(await link.getAttribute('href'),
                origin + (restricted ? '/appointment/104' : '/examination/801') + '?return_to=dashboard');
            assert.equal(await notice.locator('p').innerText(),
                (locale === 'ar' ? 'بدأت الزيارة' : 'Visit started') + ' - ' + identity);
            assert(await link.evaluate(el => el.getBoundingClientRect().left >= 0 && el.getBoundingClientRect().right <= innerWidth));
            await page.locator('#tab-upcoming').press('Enter');
            assert(await page.locator('#panel-upcoming').isVisible());
            assert(await page.locator('[data-visit-id="200"]').isVisible());
            assert.equal(await page.locator('#visit-filter').inputValue(), 'all');
            await page.locator('#tab-today').press('Enter');
            assert.equal(await page.locator('#visit-filter').inputValue(), 'waiting');
            assert(await other.isVisible());
            assert(await row.isHidden());
        } else {
            const stale = page.locator('.visit-stale-notice');
            assert(await stale.isVisible());
            assert(await stale.evaluate(node => node === document.activeElement));
            assert((await stale.textContent()).includes(identity));
            assert((await stale.textContent()).includes(await row.locator('.status-badge-text').textContent()));
            assert.equal(await stale.locator('a').getAttribute('href'), origin + '/appointment/104?return_to=dashboard');
        }
        assert.equal(await notice.locator('a').count(), 0);
        assert(await notice.isHidden());
    }
    assert.equal(posts, scenario === 'handoff' ? 1 : 0);
    assert.deepEqual(errors, []);
    await page.close();
}

(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) for (const width of [390,768,1366]) {
            await check(browser, locale, width, 'handoff', 'full_exam', 200);
            await check(browser, locale, width, 'handoff', 'full_exam', 'changed');
            await check(browser, locale, width, 'handoff', 'appointments_only', 200);
            await check(browser, locale, width, 'handoff', 'appointments_only', 409);
            await check(browser, locale, width, 'completed_only', 'appointments_only');
            await check(browser, locale, width, 'mixed', 'appointments_only');
            if (width === 390) await check(browser, locale, width, 'mixed', 'no_appointments');
            if (width === 1366) for (const status of [200,409]) {
                await check(browser, locale, width, 'handoff', 'full_exam', status, 'focus');
                await check(browser, locale, width, 'handoff', 'full_exam', status, 'file');
            }
            if (width === 1366) {
                await check(browser, locale, 1600, 'handoff', 'full_exam', 200);
                await check(browser, locale, 1600, 'completed_only', 'appointments_only');
            }
            if (width === 390) for (const next of ['conflict', 'patient', '[data-filter=all]', '#tab-upcoming']) {
                await check(browser, locale, width, 'handoff', 'appointments_only', 409, next);
            }
            console.log('PASS', locale, width);
        }
    } finally { await browser.close(); }
})();
