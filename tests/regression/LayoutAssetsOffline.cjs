// From repo root with trusted NODE_PATH (playwright-core) and CHROMIUM.
// Render only tracked asset fragments. No application bootstrap, server or CDN bytes.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { createHash } = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright-core');
const origin = 'https://fixture.invalid';
const source = file => fs.readFileSync(file, 'utf8');
const money = source('public/assets/js/studio-money.js');
const start = money.indexOf("document.querySelector('[data-money-print]')");
const end = money.indexOf('load();stats();', start);
assert(start >= 0 && end > start);

function render(layout, mode, locale) {
    const view = source('app/Views/layouts/' + layout + '.php');
    const head = view.split('\n').filter(line => /^\s*<(html |link |script src=)/.test(line)
        && !line.includes('preconnect') && !line.includes("assets/js/"));
    const footer = view.slice(view.lastIndexOf('<?php if (', view.indexOf("assets/js/search-recovery.js")));
    assert(footer.startsWith('<?php if (') && footer.includes('loadSelect2'));
    return execFileSync('php', [], { encoding: 'utf8', input: `<?php
        define('FCPATH', getcwd().'/public/');
        require 'app/Helpers/asset_helper.php';
        function base_url($path) { return '/'.$path; }
        function esc($text) { return htmlspecialchars($text); }
        $locale = '${locale}';
        $is_rtl = $locale === 'ar';
        $loadSelect2 = ${mode === 'explicit'};
        $layoutRendersQuickCreateModals = ${mode === 'quick'};
        $labels = require 'app/Language/'.$locale.'/Studio.php';
        ?><!doctype html>
        ${head.join('\n')}
        <body><button id="open">+</button><div id="dialog" class="hidden"><input></div>
        <button data-money-export><?= esc($labels['exportPage']) ?></button>
        <button data-money-print><?= esc($labels['printPage']) ?></button>
        ${footer}` });
}

async function check(browser, layout, mode, locale, width) {
    const html = render(layout, mode, locale);
    const page = await browser.newPage({ offline: true, serviceWorkers: 'block', viewport: { width, height: 820 } });
    page.setDefaultTimeout(4000);
    const errors = [], remote = [], local = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.context().route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) {
            remote.push(url.href);
            return route.abort();
        }
        if (url.pathname === '/') return route.fulfill({ contentType: 'text/html', body: html });
        const file = 'public' + url.pathname;
        if (!/^\/assets\/[\w./-]+\.(js|css|png)$/.test(url.pathname)
            || !fs.existsSync(file) || !fs.realpathSync(file).startsWith(fs.realpathSync('public/assets') + '/')) {
            errors.push(url.pathname);
            return route.abort();
        }
        const body = fs.readFileSync(file);
        if (!file.endsWith('.png')) {
            local.push(url.pathname);
            if (url.searchParams.get('v') !== createHash('sha256').update(body).digest('hex')) errors.push(file);
        }
        return route.fulfill({ path: file });
    });
    await page.goto(origin);
    assert.equal(await page.evaluate(() => getComputedStyle(document.body).direction), locale === 'ar' ? 'rtl' : 'ltr');
    assert.equal(remote.filter(url => url.startsWith('https://fonts.googleapis.com/css2?')).length, 1);
    assert.deepEqual(remote.filter(url => !url.startsWith('https://fonts.googleapis.com/')).sort(), [
        'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css',
        'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js',
        'https://code.jquery.com/jquery-3.7.1.min.js',
    ]);
    const tenant = layout === 'main_auth';
    const expected = ['css/tailwind.css', 'vendor/fontawesome/css/all.min.css'];
    if (tenant) expected.push('css/app-drawer.css', 'css/studio-security.css', 'js/app-modal.js',
        'js/navigation-context.js', 'js/app-drawer.js', 'js/contextual-workspace.js');
    if (mode !== 'default') expected.push('js/search-recovery.js', 'js/select2-init.js');
    assert.deepEqual(local.sort(), expected.map(path => '/assets/' + path).sort());
    if (tenant) {
        await page.evaluate(() => AppModal.bind({ id: 'dialog', openSelector: '#open' }));
        await page.locator('#open').press('Enter');
        await page.waitForSelector('#dialog input:focus');
        await page.keyboard.press('Escape');
        await page.waitForSelector('#open:focus');
    }

    // Independent Studio handler probe on synthetic controls and a single current-page row.
    const name = locale === 'ar' ? 'مورد تجريبي' : 'Sample, "One"';
    await page.evaluate(value => {
        window.print = () => window.printed = true;
        window.rows = [{ patient_name: value, supplier_name: value }];
        window.c = { mode: document.documentElement.lang === 'ar' ? 'payables' : 'index' };
    }, name);
    await page.evaluate(money.slice(start, end));
    await page.locator('[data-money-print]').press('Enter');
    assert(await page.evaluate(() => window.printed));
    const pending = page.waitForEvent('download');
    await page.locator('[data-money-export]').press('Enter');
    const download = await pending;
    assert.equal(download.suggestedFilename(), 'finance-current-page.csv');
    const csv = source(await download.path());
    assert(csv.startsWith(locale === 'ar' ? '\ufeff"supplier_name"' : '\ufeff"transaction_id"'));
    assert(csv.includes('"' + name.replaceAll('"', '""') + '"'));
    assert.deepEqual(errors, []);
    await page.close();
}

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM, chromiumSandbox: true,
        args: ['--host-resolver-rules=MAP * ~NOTFOUND'] });
    try {
        for (const width of [390, 768, 1280]) for (const locale of ['en', 'ar']) {
            for (const layout of ['main_auth', 'main_control_plane']) {
                for (const mode of ['default', 'explicit', ...(layout === 'main_auth' ? ['quick'] : [])]) {
                    await check(browser, layout, mode, locale, width);
                }
            }
            console.log('PASS', locale, width, 'five offline asset scenarios');
        }
    } finally {
        await browser.close();
    }
})();
