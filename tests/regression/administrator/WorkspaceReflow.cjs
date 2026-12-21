// Receives the authenticated synthetic HTML via stdin after the fixture shuts down.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright-core');

// Measure natural (unscrolled) placement on the signed-in synthetic manager's pages.
const primary = {
    // This editor has one doctor but no room. Its next permitted booking step is room setup.
    dashboard: '.desk-setup a.primary[href*="/settings?tab=hours&resume_booking="][href$="#setting-room-name-new"]',
    appointments: '[data-booking-create-open]',
    finance: '.money-task-choice[href*="kind=patient"]',
    'finance/create': '[data-entry-submit]',
    reports: '#report-filters button[type=submit]',
    'settings?tab=communications&subtab=whatsapp': '#wa-status',
    'patient/create': '[value=save_only]',
    ...Object.fromEntries(['examination/create', 'treatment/create', 'prescription/create',
        'inventory/create', 'inventory/usage', 'roles/create'].map(route => [route, 'main form .form-actions button.primary'])),
};
const taskForms = ['finance/create', 'patient/create', 'examination/create', 'treatment/create',
    'prescription/create', 'inventory/create', 'inventory/usage', 'roles/create'];
const checkActions = process.env.DENTA_VALIDATE_ACTIONS === '1';

async function checkTaskAction(page, action, route, lang, width) {
    const result = await action.evaluate(async (button, width) => {
        const frame = () => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
        const visible = node => {
            const r = node.getBoundingClientRect();
            const center = document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2);
            return r.top >= 0 && r.bottom <= innerHeight + 1 && center && node.contains(center);
        };
        const footer = button.closest('.task-actions');
        if (!footer || !button.form) return 'missing form actions';
        if (width >= 390 && !visible(button)) return 'primary action obscured before scroll';
        const controls = [...button.form.querySelectorAll('input,select,textarea')]
            .filter(node => node.matches(':enabled') && node.tabIndex >= 0 && node.getClientRects().length);
        const last = controls.at(-1);
        if (!last) return 'no editable controls';
        // Keyboard navigation can leave a partially visible field behind a
        // multi-row footer. Let the application reveal each field on focus.
        if (width === 390 && getComputedStyle(footer).position === 'sticky') {
            for (const field of controls) {
                if (footer.contains(field) || field.closest('[inert], [hidden], .sr-only')
                    || !field.checkVisibility({visibilityProperty:true, opacityProperty:true})) continue;
                field.focus();
                await frame();
                if (document.activeElement !== field) continue;
                const rect = field.getBoundingClientRect();
                if (rect.bottom > footer.getBoundingClientRect().top + 1 || rect.top < -1) {
                    return 'focused field obscured: ' + (field.id || field.name || field.type);
                }
            }
        }
        last.focus();
        last.scrollIntoView({block:'nearest', behavior:'instant'});
        await frame();
        const error = document.activeElement !== last || !visible(last)
            ? 'final field obscured: ' + (last.id || last.name) : '';
        last.blur();
        button.form.scrollIntoView({block:'start', behavior:'instant'});
        document.querySelector('main').scrollTop = 0;
        window.scrollTo({top:0, behavior:'instant'});
        await frame();
        return error;
    }, width);
    assert.equal(result, '', [route, lang, width, result].join(' '));
}

(async () => {
    const screens = JSON.parse(fs.readFileSync(0, 'utf8'));
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM, chromiumSandbox: true,
        args: ['--host-resolver-rules=MAP * ~NOTFOUND']});
    const origin = 'http://127.0.0.1:57591';
    const failures = [];
    let checked = 0;
    try {
        const page = await browser.newPage({offline: true, serviceWorkers: 'block'});
        let content;
        await page.route('**/*', route => {
            const req = route.request(), url = new URL(req.url());
            if (url.origin === origin && req.method() === 'GET') {
                if (req.isNavigationRequest() && req.url() === content.url)
                    return route.fulfill({body: content.html, contentType: 'text/html; charset=utf-8'});
                if (/^\/assets\/(css|js)\/[\w.-]+\.(css|js)$/.test(url.pathname))
                    return route.fulfill({path: 'public' + url.pathname});
            }
            return route.abort();
        });
        for (const [lang, route, html] of screens) {
            content = {html, url: origin + '/' + route};
            await page.setViewportSize({width: 1366, height: 850});
            await page.goto(content.url);
            assert.equal(await page.locator('html').getAttribute('lang'), lang);
            assert.ok(await page.locator('main h1').first().isVisible(), route);
            assert.ok(await page.evaluate(() => [...document.styleSheets].some(sheet => sheet.href?.includes('/studio.css?'))));
            for (const width of [1366, 768, 390, 320]) {
                await page.setViewportSize({width, height: width === 320 ? 640 : width === 390 ? 844 : 850});
                const overflow = await page.evaluate(async large => {
                    if (large) document.documentElement.style.fontSize = '200%';
                    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                    // The rounded application shell clips descendants. Check inside it as well.
                    const scopes = ['html', 'main.canvas', '.toolbar'].map(s => document.querySelector(s));
                    const excess = Math.max(...scopes.map(el => el.scrollWidth - el.clientWidth));
                    if (excess <= 1) return;
                    const outside = [...document.querySelectorAll('main *, .toolbar *')].filter(el => {
                        const box = el.getBoundingClientRect();
                        return box.width && (box.left < -1 || box.right > innerWidth + 1);
                    }).slice(0, 3).map(el => el.id || el.classList[0] || el.localName);
                    return [excess, scopes.findIndex(el => el.scrollWidth - el.clientWidth === excess), ...outside];
                }, width === 320);
                if (overflow) failures.push([route, lang, width, ...overflow]);
                if (primary[route]) {
                    const action = page.locator(primary[route]).first();
                    const box = await action.count() ? await action.boundingBox() : null;
                    if (process.env.DENTA_ACTION_METRICS && (width === 1366 || width === 390)) {
                        console.log('Action', lang, width, route, box ? Math.round(box.y) : 'absent');
                    }
                    if (checkActions) {
                        assert.ok(box, 'Missing action for ' + [route,lang,width]);
                        if (route === 'dashboard') {
                            assert.equal(await page.locator(primary.dashboard).count(), 1, 'One room setup action');
                            assert.equal(await page.locator('[data-booking-create-open]').count(), 0, 'Cannot book without a room');
                        }
                        if (route === 'examination/create') {
                            const picker = page.locator('[name=treating_user_id]').locator('..');
                            const clear = picker.locator('.patient-picker-clear');
                            assert.ok(await clear.isVisible(), 'The sole doctor must be selected');
                            // A Latin name in the Arabic UI changes the input direction but not its clear button.
                            const space = await picker.evaluate(node => {
                                const input = node.querySelector('input[role=combobox]');
                                const field = input.getBoundingClientRect();
                                const button = node.querySelector('.patient-picker-clear').getBoundingClientRect();
                                const style = getComputedStyle(input);
                                return button.left < field.x + field.width / 2
                                    ? field.left + parseFloat(style.paddingLeft) - button.right
                                    : button.left - field.right + parseFloat(style.paddingRight);
                            });
                            assert.ok(space >= 0, 'Doctor name overlaps clear button ' + [lang,width,space]);
                        }
                        if (taskForms.includes(route)) await checkTaskAction(page, action, route, lang, width);
                        else if (width >= 390) {
                            assert.ok(box.y >= 0 && box.y + box.height <= page.viewportSize().height + 1,
                                'Primary action outside the viewport ' + [route,lang,width,Math.round(box.y + box.height)]);
                        }
                    }
                }
                checked++;
            }
        }
    } finally {
        await browser.close();
    }
    for (const item of failures) console.log('Overflow', ...item);
    console.log(checked, 'layouts checked,', failures.length, 'overflows');
    assert.ok(checked && !failures.length);
})().catch(error => { console.error(error.message); process.exitCode = 1; });
