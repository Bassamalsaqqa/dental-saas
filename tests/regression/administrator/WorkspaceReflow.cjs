// Receives the authenticated synthetic HTML via stdin after the fixture shuts down.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright-core');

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
                await page.setViewportSize({width, height: width === 320 ? 640 : 850});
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
