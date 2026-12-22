// From repository root with trusted NODE_PATH and CHROMIUM. No server or downloads.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const {chromium} = require('playwright-core');
const origin = 'https://fixture.invalid';
const platform = process.argv.includes('--platform');
const path = platform ? '/controlplane/activity-log' : '/activity-log';
const script = platform ? 'PlatformActivityExport' : 'ActivityLogExport';
const fixture = (locale, arg) => execFileSync('php',
    [`tests/standalone/${script}.php`, locale, arg], {encoding:'utf8'});
const css = ['studio', 'studio-theme', 'studio-workspace', 'studio-scale', 'studio-security',
    'studio-controls', 'studio-forms', 'studio-management', 'studio-activity']
    .map(name => readFileSync('public/assets/css/' + name + '.css', 'utf8')).join('\n');

(async () => {
    assert(process.env.CHROMIUM);
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM, chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en', 'ar']) {
            const dir = locale === 'ar' ? 'rtl' : 'ltr';
            const html = `<!doctype html><html lang="${locale}" dir="${dir}"><meta charset="utf-8">
                <style>${css}</style><body class="studio"><main>${fixture(locale, 'workspace')}</main>
                <script src="/grid.js"></script><script src="/activity.js"></script></body></html>`;
            for (const width of [320, 390, 768, 1280]) {
                const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width, height:900}});
                page.setDefaultTimeout(4000);
                const errors = [];
                page.on('pageerror', error => errors.push(error.message));
                let apiQuery;
                let attempts = 0;
                await page.route('**/*', route => {
                    const url = new URL(route.request().url());
                    if (url.origin === origin && route.request().method() === 'GET') {
                        switch (url.pathname) {
                            case path:
                                return route.fulfill({contentType:'text/html', body:html});
                            case '/grid.js':
                                return route.fulfill({contentType:'text/javascript', path:'public/assets/js/studio-grid.js'});
                            case '/activity.js':
                                return route.fulfill({contentType:'text/javascript', path:'public/assets/js/studio-activity.js'});
                            case path + '/api':
                                if ([1, 4].includes(++attempts)) return route.fulfill({status:503});
                                apiQuery = url.searchParams;
                                const activities = apiQuery.get(platform ? 'event_type' : 'action') === 'update'
                                    ? [{user_name:'Test تجربة', action:'update', entity_type:'patient', title:'Edit', record:'Record #17', ip_address:'2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd', description:'PRIVATE'}] : [];
                                return route.fulfill({json:{success:true, activities, ...(platform ? {total:activities.length} : {total_filtered:activities.length, total_all:5})}});
                            case path + '/export':
                                return route.fulfill({contentType:'text/plain; charset=utf-8', body:fixture(locale, url.search.slice(1))});
                        }
                    }
                    if (route.request().resourceType() !== 'font') errors.push(url.pathname);
                    return route.abort();
                });
                await page.goto(origin + path);
                await page.locator('#activity-error button').press('Enter');
                await page.locator('#emptyState').waitFor();
                if (platform) {
                    await page.selectOption('#eventTypeFilter', 'update');
                } else {
                    await page.selectOption('#entityTypeFilter', 'patient');
                    await page.selectOption('#actionFilter', 'update');
                }
                await page.fill('#userFilter', 'تجربة');
                assert.equal(await page.locator('[data-activity-export]').getAttribute('href'), null);
                const loaded = page.waitForResponse(response => response.url().includes('/activity-log/api?'));
                await page.locator('#userFilter').press('Enter');
                await loaded;
                await page.locator('#activitiesTableBody').getByText('Test تجربة').waitFor();
                const link = page.locator('[data-activity-export]');
                const row = page.locator('tbody tr');
                const address = row.locator('.activity-ip bdi');
                assert.equal(await address.textContent(), '2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd');
                assert.equal(await address.getAttribute('dir'), 'ltr');
                await row.locator('.activity-ip[data-field-label]').waitFor();
                assert(await address.evaluate(el => el.scrollWidth <= el.clientWidth + 1 && el.scrollHeight <= el.clientHeight + 1));
                assert(!(await row.innerText()).includes('PRIVATE'));
                const detail = row.locator('.activity-read');
                await detail.press('Enter');
                await page.locator('dialog[open]').getByText('Edit', {exact:true}).waitFor();
                await page.keyboard.press('Escape');
                await page.locator('dialog').waitFor({state:'hidden'});
                assert(await detail.evaluate(el => document.activeElement === el));
                await page.locator('header [data-activity-refresh]').press('Enter');
                await page.locator('#activity-error').waitFor();
                assert(await row.isVisible());
                assert.equal(await link.getAttribute('href'), null);
                await page.locator('#activity-error button').press('Enter');
                await page.locator('[data-activity-export][href]').waitFor();
                assert.equal(attempts, 5);
                const url = new URL(await link.getAttribute('href'));
                assert.equal(url.pathname, path + '/export');
                const filters = platform ? {event_type:'update', user:'تجربة'} : {entity_type:'patient', action:'update', user:'تجربة'};
                assert.deepEqual(Object.fromEntries(url.searchParams), {...filters, format:'readable'});
                assert.deepEqual(Object.fromEntries(apiQuery), {...filters, limit:'100', offset:'0'});
                assert.equal(await link.evaluate(el => getComputedStyle(el).direction), dir);
                const box = await link.boundingBox();
                assert(box && box.x >= 0 && box.x + box.width <= width);
                await link.press('Enter');
                await page.waitForURL(url.href);
                assert((await page.innerText('body')).includes('Test تجربة'));
                assert.deepEqual(errors, []);
                await page.close();
            }
        }
        console.log(script, 'activity export passed EN/AR at 320, 390, 768 and 1280');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
