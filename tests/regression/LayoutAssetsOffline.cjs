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
    const rx = layout === 'prescription';
    const view = source('app/Views/' + (rx ? 'prescription/studio_form_page' : 'layouts/' + layout) + '.php');
    function fragment(from, to, start = 0) {
        const a = view.indexOf(from, start), b = view.indexOf(to, a);
        assert(a >= 0 && b > a);
        return view.slice(a, b);
    }
    const setup = layout === 'main_auth'
        ? fragment('$layoutQuickCreateUri =', '$resolvedPageTitle =') : '';
    const head = rx ? `<html lang="<?= $locale ?>" dir="<?= $is_rtl ? 'rtl' : 'ltr' ?>">
        ${fragment('<link ', '<?= $this->endSection()', view.indexOf("section('styles')"))}`
        : view.split('\n').filter(line => /^\s*<(html |link |script src=)/.test(line)
            && !/preconnect|assets\/js|select2@|code\.jquery/.test(line)).join('\n')
        + fragment('<?php if (', '<meta name=', view.lastIndexOf('<?php if (', view.indexOf('select2@')));
    const footer = rx ? fragment('<script ', '<?= $this->endSection()', view.indexOf("section('scripts')"))
        : view.slice(view.lastIndexOf('<?php if (', view.indexOf("assets/js/search-recovery.js")));
    assert(footer.startsWith(rx ? '<script ' : '<?php if ('));
    const fields = source('app/Views/prescription/partials/studio_form_fields.php');
    const identity = fields.slice(fields.indexOf('<section class="form-section">'), fields.indexOf('<?php if (!$needsDoctor):'));
    return execFileSync('php', [], { encoding: 'utf8', input: `<?php
        define('FCPATH', getcwd().'/public/');
        require 'app/Helpers/asset_helper.php';
        function base_url($path) { return '/'.$path; }
        function esc($text) { return htmlspecialchars($text); }
        $locale = '${locale}';
        $is_rtl = $locale === 'ar';
        $loadSelect2 = ${mode === 'explicit'};
        function uri_string() { return 'finance/corrections/1'; }
        function has_permission($module, $action) { return $module === '${mode}'; }
        function old($key, $default) { return $default; }
        function lang($key) { global $locale; [$file,$name] = explode('.', $key); return (require 'app/Language/'.$locale.'/'.$file.'.php')[$name]; }
        $visit = ${mode === 'visit' ? "['id'=>1]" : '[]'};
        $prescription = ${mode === 'linked' ? "['source_appointment_id'=>1]" : '[]'};
        $patientId = '9'; $patient = ['id'=>9,'first_name'=>'Sample'];
        $doctors = [['user_id'=>1,'name'=>'One'],['user_id'=>2,'name'=>'Two']];
        ${setup}
        $labels = require 'app/Language/'.$locale.'/Studio.php';
        ?><!doctype html>
        ${head}
        <body>
        ${rx ? '' : layout === 'main_auth' ? '<i class="fas fa-tooth"></i>' : '<i class="fas fa-shield-alt"></i><i class="fab fa-whatsapp"></i>'}
        <button id="open">+</button><div id="dialog" class="hidden"><input></div>
        <button data-money-export><?= esc($labels['exportPage']) ?></button>
        <button data-money-print><?= esc($labels['printPage']) ?></button>
        ${rx ? identity + "<?php include 'app/Views/components/treating_doctor.php'; ?>" : ''}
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
        if (!/^\/assets\/[\w./-]+\.(js|css|png|woff2)$/.test(url.pathname)
            || !fs.existsSync(file) || !fs.realpathSync(file).startsWith(fs.realpathSync('public/assets') + '/')) {
            errors.push(url.pathname);
            return route.abort();
        }
        const body = fs.readFileSync(file);
        if (!file.endsWith('.png')) {
            local.push(url.pathname);
            if (!file.endsWith('.woff2') && url.searchParams.get('v') !== createHash('sha256').update(body).digest('hex')) errors.push(file);
        }
        return route.fulfill({ path: file });
    });
    await page.goto(origin);
    assert.equal(await page.evaluate(() => getComputedStyle(document.body).direction), locale === 'ar' ? 'rtl' : 'ltr');
    const rx = layout === 'prescription';
    const vendors = !rx && mode !== 'default';
    assert.equal(remote.filter(url => url.startsWith('https://fonts.googleapis.com/css2?')).length, rx ? 0 : 1);
    assert.deepEqual(remote.filter(url => !url.startsWith('https://fonts.googleapis.com/')).sort(), vendors ? [
        'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css',
        'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js',
        'https://code.jquery.com/jquery-3.7.1.min.js',
    ] : []);
    const tenant = layout === 'main_auth';
    const expected = rx ? ['css/studio-items.css', 'css/studio-forms.css', 'css/studio-directory.css',
        'css/studio-records.css', 'css/studio-care.css', 'js/studio-prescriptions.js',
        'js/studio-patient-picker.js', 'js/studio-forms.js'] : ['css/tailwind.css', 'vendor/fontawesome/css/all.min.css'];
    if (tenant) expected.push('css/app-drawer.css', 'css/studio-security.css', 'js/app-modal.js',
        'js/navigation-context.js', 'js/app-drawer.js', 'js/contextual-workspace.js');
    if (!rx && vendors) expected.push('js/search-recovery.js', 'js/select2-init.js');
    if (!rx) {
        await page.evaluate(() => document.fonts.ready.then(() => true));
        expected.push('vendor/fontawesome/webfonts/fa-solid-900.woff2');
        if (!tenant) expected.push('vendor/fontawesome/webfonts/fa-brands-400.woff2');
        const iconBytes = local.filter(path => path.includes('/fontawesome/'))
            .reduce((sum, path) => sum + fs.statSync('public' + path).size, 0);
        assert(iconBytes <= (tenant ? 253000 : 361000));
    }
    assert.deepEqual(local.sort(), expected.map(path => '/assets/' + path).sort());
    if (rx) {
        assert.equal(await page.locator('[data-studio-patient-picker][data-show-patient-code]').count(), Number(mode === 'editable'));
        assert.equal(await page.locator('#patientSelect-search').count(), Number(mode === 'editable'));
        assert.equal(await page.locator('input[type=hidden][name=patient_id]').count(), Number(mode !== 'editable'));
        assert.equal(await page.locator('[name=patient_id]').inputValue(), '9');
        const doctor = page.locator('#treating_user_id-search');
        await doctor.press('ArrowDown');
        await page.waitForSelector('#treating_user_id-options [role=option]');
        await doctor.press('Home');
        await doctor.press('Enter');
        assert.equal(await page.locator('#treating_user_id').inputValue(), '1');
        assert.equal(await page.locator('[name=patient_id]').inputValue(), '9');
    }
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
        window.c = { mode: document.documentElement.lang === 'ar' ? 'payables' : 'ledger', permissions: { export: true } };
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
                for (const mode of ['default', 'explicit', ...(layout === 'main_auth' ? ['patients', 'appointments', 'examinations'] : [])]) {
                    await check(browser, layout, mode, locale, width);
                }
            }
            for (const mode of ['visit', 'linked', 'editable']) await check(browser, 'prescription', mode, locale, width);
            console.log('PASS', locale, width, 'ten offline asset scenarios');
        }
    } finally {
        await browser.close();
    }
})();
