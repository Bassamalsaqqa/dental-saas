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
    const head = `<html lang="<?= $locale ?>" dir="<?= $is_rtl ? 'rtl' : 'ltr' ?>">` + (rx
        ? fragment('<link ', '<?= $this->endSection()', view.indexOf("section('styles')"))
        : view.match(/<link rel="stylesheet"[^\n]+/g).join('\n'));
    const footer = rx ? fragment('<script ', '<?= $this->endSection()', view.indexOf("section('scripts')"))
        : view.match(/<script src=[^\n]+?(?:>\s*<\/script>)/g).join('\n');
    const fields = source('app/Views/prescription/partials/studio_form_fields.php');
    const identity = fields.slice(fields.indexOf('<section class="form-section">'), fields.indexOf('<?php if (!$needsDoctor):'));
    return execFileSync('php', [], { encoding: 'utf8', input: `<?php
        define('FCPATH', getcwd().'/public/');
        require 'app/Helpers/asset_helper.php';
        function base_url($path) { return '/'.$path; }
        function esc($text) { return htmlspecialchars($text); }
        $locale = '${locale}';
        $is_rtl = $locale === 'ar';
        function uri_string() { return 'finance/corrections/1'; }
        function has_permission($module, $action) { return $module === '${mode}'; }
        function old($key, $default) { return $default; }
        function lang($key) { global $locale; [$file,$name] = explode('.', $key); return (require 'app/Language/'.$locale.'/'.$file.'.php')[$name]; }
        $visit = ${mode === 'visit' ? "['id'=>1]" : '[]'};
        $prescription = ${mode === 'linked' ? "['source_appointment_id'=>1]" : '[]'};
        $patientId = '9'; $patient = ['id'=>9,'first_name'=>'Sample'];
        $doctors = [['user_id'=>1,'name'=>'One'],['user_id'=>2,'name'=>'Two']];
        $labels = require 'app/Language/'.$locale.'/Studio.php';
        ?><!doctype html>
        ${head}
        <body>
        <button id="open" data-dialog="dialog">+</button><dialog id="dialog"><input autofocus></dialog>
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
    assert.deepEqual(remote, []);
    const tenant = layout === 'studio';
    const expected = rx ? ['css/studio-items.css', 'css/studio-forms.css', 'css/studio-directory.css',
        'css/studio-records.css', 'css/studio-care.css', 'js/studio-prescriptions.js',
        'js/studio-patient-picker.js', 'js/studio-forms.js'] : [
        'css/studio.css','css/studio-theme.css','css/studio-workspace.css','css/studio-scale.css','css/studio-controls.css',
        'js/studio-loading.js','js/studio.js','js/studio-dialogs.js','js/studio-controls.js','js/studio-grid.js',
        ...(tenant ? ['css/studio-security.css','js/search-recovery.js'] : ['css/studio-platform.css','js/studio-platform.js'])
    ];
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
    if (!rx) {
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
            for (const layout of ['studio','studio_control_plane']) await check(browser, layout, 'default', locale, width);
            for (const mode of ['visit', 'linked', 'editable']) await check(browser, 'prescription', mode, locale, width);
            console.log('PASS', locale, width, 'five offline asset scenarios');
        }
    } finally {
        await browser.close();
    }
})();
