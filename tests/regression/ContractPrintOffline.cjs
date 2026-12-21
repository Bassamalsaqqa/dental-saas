// From repo root with trusted NODE_PATH (playwright-core) and CHROMIUM.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { chromium } = require('playwright-core');
const origin = 'https://fixture.invalid';
const source = path => readFileSync(path, 'utf8');
const anchor = (view, suffix) => {
    const html = source('app/Views/' + view + '.php');
    const at = html.indexOf(suffix);
    assert(at > 0);
    return html.slice(html.lastIndexOf('<a ', at), html.indexOf('</a>', at) + 4);
};

function links(locale) {
    const print = "'/print')";
    return execFileSync('php', [], {encoding:'utf8', input:`<?php
        $contract = ['id'=>317, 'signed_attachment_id'=>55];
        $labels = require 'app/Language/${locale}/Kiosk.php';
        $ui = require 'app/Language/${locale}/UI.php';
        function base_url($path) { return '/'.$path; }
        function esc($value) { return htmlspecialchars($value); }
        function lang($key) { global $labels, $ui; return $key === 'UI.patientPrint' ? $ui['patientPrint'] : $labels[substr($key, 6)]; }
        ?><!doctype html><meta charset="utf-8"><body dir="${locale === 'ar' ? 'rtl' : 'ltr'}">
        ${anchor('contracts/show', print)}
        ${anchor('contracts/show', "'file/download/'")}
        ${anchor('patient/partials/workspace_contracts', print)}`});
}

(async () => {
    assert(process.env.CHROMIUM);
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM, chromiumSandbox: true,
        args: ['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en', 'ar']) {
            const html = execFileSync('php', ['tests/standalone/ContractPrint.php', locale], {encoding:'utf8'});
            const controls = links(locale);
            for (const width of [320, 390, 768, 1280]) {
                const page = await browser.newPage({viewport:{width, height:900}, offline:true, serviceWorkers:'block'});
                const unexpected = [];
                await page.route('**/*', route => {
                    const url = route.request().url();
                    if (url === origin + '/') return route.fulfill({contentType:'text/html', body:controls});
                    if (url === origin + '/contracts/317/print' && route.request().method() === 'GET')
                        return route.fulfill({contentType:'text/html', body:html});
                    if (url.startsWith(origin + '/assets/css/tailwind.css?v='))
                        return route.fulfill({contentType:'text/css', body:source('public/assets/css/tailwind.css')});
                    unexpected.push(url);
                    return route.abort();
                });
                for (const index of [0, 2]) {
                    await page.goto(origin);
                    const anchors = page.getByRole('link');
                    assert.equal(await anchors.count(), 3);
                    assert.equal(await anchors.nth(1).getAttribute('href'), '/file/download/55');
                    const copy = (await anchors.first().innerText()).trim();
                    assert(copy);
                    await anchors.nth(index).press('Enter');
                    await page.waitForURL(origin + '/contracts/317/print', {timeout:3000});
                    assert.equal(await page.locator('body > p strong').innerText(), copy);
                    assert.equal(await page.locator('body > p').evaluate(e => getComputedStyle(e).direction),
                        locale === 'ar' ? 'rtl' : 'ltr');
                    assert.equal(await page.locator('h1').evaluate(e => getComputedStyle(e).fontSize), '30px');
                    assert((await page.locator('body').innerText()).includes('Terms & شروط'));
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
                    await page.emulateMedia({media:'print'});
                    assert.equal(await page.locator('h1').evaluate(e => getComputedStyle(e).fontSize), '22px');
                    await page.emulateMedia({media:'screen'});
                }
                assert.deepEqual(unexpected, []);
                await page.close();
            }
        }
        console.log('Contract links and local styles passed in eight offline pages');
    } finally { await browser.close(); }
})();
