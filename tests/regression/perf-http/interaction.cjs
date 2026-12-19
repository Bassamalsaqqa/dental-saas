// Read-only Studio interactions on the disposable mixed-v1 profile. No external requests.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright-core');
const {focus, count, language, key, cookies, size, ids, showCode} = JSON.parse(fs.readFileSync(0, 'utf8'));
assert.equal(typeof showCode, 'boolean');
const origin = 'http://127.0.0.1:57591';
const assets = fs.realpathSync('public/assets') + path.sep;
const tasks = {
    dashboard: '/dashboard',
    registry: '/patients',
    timeline: '/patient/' + focus + '?tab=timeline',
    statement: '/finance/statements?kind=patient&account=' + focus,
    examination: '/examination/create',
};
const endpoints = new Set([...Object.values(tasks).map(url => url.split('?')[0]), '/patient/get-statistics', '/api/search/patients']);
const term = 'Focus' + (size - 1);
const registry = Array.from({length:100}, (_, index) => size - index - 1);
const picker = [0,1,2,3,4];
const match = [size - 1];
const code = i => 'PERFP' + i;
const patient = i => 'Synthetic Focus' + i;
const id = i => String(ids[code(i)]);
assert.equal(id(0), String(focus));
for (const i of [...picker, ...registry]) assert.match(id(i), /^[1-9]\d*$/);

// Avoid the variable polling interval of locator.waitFor() when measuring short, debounced searches.
// Verify the complete text and underlying patient IDs against the response again outside the stopwatch.
async function waitForPicker(page, indices) {
    await page.waitForFunction(expected => {
        const options = document.querySelectorAll('#patientSelect-options [role=option]');
        return options.length === expected.length && expected.every((prefix, i) => {
            const option = options[i];
            return option.textContent.startsWith(prefix)
                && option.checkVisibility({checkOpacity:true, checkVisibilityCSS:true})
                && option.getBoundingClientRect().height > 0;
        });
    }, indices.map(i => patient(i) + ' ('), {polling:'raf'});
}

async function waitForRegistry(page, width, indices) {
    const expected = indices.map(i => ({name:patient(i), code:code(i), path:'/patient/' + id(i)}));
    await page.waitForFunction(({mobile, expected, size}) => {
        const get = selector => document.querySelector(selector);
        const visible = node => node?.checkVisibility({checkOpacity:true, checkVisibilityCSS:true})
            && node.getBoundingClientRect().width > 0 && node.getBoundingClientRect().height > 0;
        const total = expected.length === 1 ? 1 : size;
        if (!get('#directory-panel[aria-busy="false"]') || !get('.directory-summary[aria-busy="false"]')
            || !get('#directory-loading.is-idle') || get('.directory-error:not([hidden])') || !get('#directory-retry[hidden]')
            || get('#directory-count')?.textContent !== '1–' + expected.length + ' / ' + total
            || !get('#directory-prev').disabled || get('#directory-next').disabled !== (total <= 100)) return false;
        for (const stat of ['total_patients', 'active_patients']) {
            const node = get('[data-stat="' + stat + '"]');
            if (!visible(node) || node.textContent !== String(size)) return false;
        }
        const rows = document.querySelectorAll(mobile
            ? '#directory-mobile-records > .directory-mobile-record' : '#directory-table tbody > tr');
        return rows.length === expected.length && expected.every((entry, index) => {
            const row = rows[index];
            const name = row.querySelector(mobile ? ':scope > h2' : '.directory-record-link strong');
            const code = row.querySelector(mobile ? ':scope > h2 + p' : '.directory-record-link small');
            const link = row.querySelector(mobile ? 'nav a' : '.directory-record-link');
            return visible(row) && visible(name) && visible(code) && link?.pathname === entry.path
                && name.textContent === entry.name && code.textContent === entry.code;
        });
    }, {mobile:width === 390, expected, size});
}

// Validate payloads after timing. Both compared session search endpoints expose total.
async function verify(page, name, responses) {
    function payload(path) {
        const matches = responses.filter(response => response.url.pathname === path);
        assert.equal(matches.length, 1);
        const {url, body, request} = matches[0];
        const data = JSON.parse(body);
        assert(!data.error);
        return {data, params:request.method() === 'POST' ? new URLSearchParams(request.postData()) : url.searchParams};
    }
    const searching = name.endsWith('-search');
    if (name.startsWith('timeline-')) {
        const visible = page.locator('#timeline-content .patient-timeline-node:visible');
        const visits = size === 100 ? 24 : 98;
        assert.equal(await visible.count(), visits + 2);
        assert.match(await visible.first().innerText(), /Partner00000 Clinical/);
        for (const i of [0, 1]) assert.match(await visible.nth(i).locator('a').getAttribute('href'), /\/finance\//);
        const descriptions = await visible.locator('.patient-timeline-description').allTextContents();
        assert.deepEqual(descriptions.slice(2), Array.from({length:visits}, (_, i) => 'VisitPerf' + i));
    } else if (name.startsWith('registry-')) {
        if (!searching) {
            const {data} = payload('/patient/get-statistics');
            assert.equal(data.total_patients, size);
            assert.equal(data.active_patients, size);
        }
        const {data, params} = payload('/patient/get-data');
        assert.equal(params.get('search[value]'), searching ? term : '');
        assert.equal(params.get('start'), '0');
        assert.equal(params.get('length'), '100');
        assert.equal(params.get('order[0][dir]'), 'desc');
        assert.equal(data.draw, Number(params.get('draw')));
        assert.equal(data.recordsTotal, size);
        assert.equal(data.recordsFiltered, searching ? 1 : size);
        const indices = searching ? match : registry;
        assert.equal(data.data.length, indices.length);
        indices.forEach((i, index) => {
            const row = data.data[index];
            assert.equal(row.patient_id, code(i));
            assert.equal(row.name, patient(i));
            assert.equal(String(row.id), id(i));
            assert.equal(row.status, 'active');
        });
    } else if (name.startsWith('picker-')) {
        const {data, params} = payload('/api/search/patients');
        assert.equal(params.get('q'), searching ? term : '');
        assert.equal(params.get('page'), '1');
        assert.equal(params.get('limit'), '5');
        assert.equal(data.total, searching ? 1 : size);
        assert.equal(data.pagination.more, !searching);
        const indices = searching ? match : picker;
        assert.equal(data.results.length, indices.length);
        indices.forEach((i, index) => {
            const row = data.results[index];
            assert.equal(String(row.id), id(i));
            assert.equal(String(row.value), id(i));
            assert.equal(row.patient_code, code(i));
            assert([patient(i) + ' (No Phone)', patient(i) + ' ()'].includes(row.text));
        });
        const options = page.locator('#patientSelect-options [role=option]:visible');
        const phone = language === 'ar' ? 'لا يوجد هاتف' : 'No phone';
        assert.deepEqual(await options.allTextContents(), data.results.map((row, index) => showCode
            ? patient(indices[index]) + ' (' + phone + ') · \u2066' + row.patient_code + '\u2069' : row.text));
        const pager = page.locator('#patientSelect-options ~ .patient-picker-pages button');
        assert.equal(await pager.count(), 2);
        assert.equal(await pager.first().isVisible(), false);
        assert.equal(await pager.last().isVisible(), !searching);
    }
}

async function measure(browser, width) {
    const context = await browser.newContext({viewport:{width,height:width === 390 ? 844 : 768}, serviceWorkers:'block'});
    await context.addCookies(cookies.map(({name,value}) => ({name,value,url:origin})));
    let calls, bytes, blocked, requests;
    const errors = [], results = [];
    try {
        await context.route('**/*', async route => {
            const req = route.request(), url = new URL(req.url());
            if (url.origin !== origin) {
                blocked++;
                return route.abort();
            }
            if (url.pathname.startsWith('/assets/') && req.method() === 'GET') {
                const file = fs.realpathSync('public' + url.pathname);
                assert(file.startsWith(assets));
                bytes += fs.statSync(file).size;
                return route.fulfill({path:file});
            }
            if (!(req.method() === 'GET' && endpoints.has(url.pathname)
                  || req.method() === 'POST' && url.pathname === '/patient/get-data')) {
                errors.push('Unexpected request ' + req.method() + ' ' + url.pathname);
                return route.abort();
            }
            calls.push(url.pathname);
            await route.continue({headers:{...req.headers(), 'X-Perf':key, 'X-Interaction':'1'}});
        });
        const page = await context.newPage();
        page.setDefaultTimeout(12000);
        page.on('pageerror', e => errors.push(e.name));
        page.on('response', r => {
            const url = new URL(r.url());
            if (url.origin !== origin || url.pathname.startsWith('/assets/')) return;
            if (r.status() !== 200) {
                errors.push(r.status() + ' ' + url.pathname);
                return;
            }
            requests.push(r.body().then(body => ({url, body, request:r.request()}))
                .catch(() => { errors.push('Missing response body'); }));
        });
        async function task(name, action) {
            calls = []; requests = []; bytes = blocked = 0;
            const start = performance.now();
            try {
                await action();
                const overflow = await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() =>
                    requestAnimationFrame(() => resolve(document.documentElement.scrollWidth - innerWidth)))));
                const elapsed = performance.now() - start;
                const responses = await Promise.all(requests);
                assert.deepEqual(errors, []);
                assert(responses.every(({body}) => body.length && !body.includes('ForeignSentinel')));
                const received = responses.reduce((sum, {body}) => sum + body.length, 0);
                assert(calls.length && calls.length === requests.length && received > 0);
                await verify(page, name, responses);
                results.push({name, width, language, elapsed, calls, received, assets:bytes, blocked, overflow});
            } catch (e) {
                console.error('Interaction failed', name, language, width, e.name);
                throw e;
            }
        }
        for (const [screen, url] of Object.entries(tasks)) {
            for (const mode of ['first','repeat']) {
                await task(screen + '-' + mode, async () => {
                    const document = await page.goto(origin + url);
                    assert.equal(document.status(), 200);
                    assert.equal(await page.locator('html').getAttribute('lang'), language);
                    assert.equal(await page.locator('html').getAttribute('dir'), language === 'ar' ? 'rtl' : 'ltr');
                    await page.locator('main').waitFor();
                    if (screen === 'registry') {
                        await waitForRegistry(page, width, registry);
                    } else if (screen === 'statement') {
                        await page.locator('.statement-documents').filter({hasText:'PERF0I0'}).first().waitFor();
                    } else if (screen === 'timeline') {
                        await page.getByText('VisitPerf0', {exact:false}).first().waitFor();
                    } else if (screen === 'examination') {
                        await page.locator('#patientSelect-options').waitFor({state:'attached'});
                    } else {
                        await page.locator('main h1').first().waitFor();
                    }
                });
            }
            if (screen === 'registry') await task('registry-search', async () => {
                await page.locator('#directory-search').fill(term);
                await waitForRegistry(page, width, match);
            });
            if (screen === 'examination') {
                const search = page.locator('[aria-controls="patientSelect-options"]');
                await task('picker-open', async () => {
                    await search.focus();
                    await waitForPicker(page, picker);
                });
                await task('picker-search', async () => {
                    await search.fill(term);
                    await waitForPicker(page, match);
                });
            }
        }
        return results;
    } finally { await context.close(); }
}
(async()=>{
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1']});
    try {
        console.log(JSON.stringify({node:process.versions.node, chromium:browser.version(),
            playwright:require('playwright-core/package.json').version}));
        for (let i=0; i<count; i++) {
            for (const width of [1366,390]) {
                console.log(JSON.stringify(await measure(browser, width)));
            }
        }
    } finally { await browser.close(); }
})().catch(() => { process.exitCode=1; });
