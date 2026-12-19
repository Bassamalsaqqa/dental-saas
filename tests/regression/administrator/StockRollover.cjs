// Only synthetic HTML from run.py --workspace on stdin. All requests intercepted.
const {chromium} = require('playwright-core');
const fs = require('node:fs');
const assert = require('node:assert/strict');

(async () => {
    const html = fs.readFileSync(0, 'utf8').replace(/<script(?![^>]*application\/json)[^>]*>[\s\S]*?<\/script>/gi, '');
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM, chromiumSandbox: true});
    try {
        const page = await browser.newPage({viewport: {width: 390, height: 850}});
        page.setDefaultTimeout(4000);
        let calls = 0, stats = 0, release;
        const hold = new Promise(resolve => { release = resolve; });
        await page.route('**/*', async route => {
            const path = new URL(route.request().url()).pathname;
            if (path === '/inventory') return route.fulfill({contentType: 'text/html', body: html});
            if (path.endsWith('getInventoryData')) {
                const day = ['2030-01-07', '2030-01-08'][calls++] || '2030-01-09';
                return route.fulfill({json: {
                    recordsTotal: 1, recordsFiltered: 1, clinic_today: day,
                    data: [[11, 'Item'+calls, 'supplies', '2 pieces', '$1.00', '', '2030-01-07', 'active', '']]
                }});
            }
            if (path.endsWith('getInventoryStats')) {
                const first = ++stats === 1;
                if (first) await hold;
                if (stats === 3) return route.fulfill({status: 503});
                return route.fulfill({json: {expired_items: first ? 0 : 1}});
            }
            return route.abort();
        });
        await page.goto('http://127.0.0.1:57591/inventory');
        const label = await page.evaluate(() => {
            window.StudioLoading = {begin: () => () => {}};
            const el = document.querySelector('#stock-config');
            const config = JSON.parse(el.textContent);
            el.textContent = JSON.stringify({...config, today: '2030-01-07'});
            return config.labels.stockExpired;
        });
        await page.addScriptTag({content: fs.readFileSync('public/assets/js/studio-stock-pilot.js', 'utf8')});
        await page.getByText('Item1', {exact: true}).waitFor();
        const badge = page.locator('#stock-rows .stock-tag');
        assert.equal(await badge.count(), 0);
        await page.fill('#stock-search', 'Item');
        await page.getByText('Item2', {exact: true}).waitFor();
        assert.equal(await badge.textContent(), label);
        release();
        await page.waitForFunction(() => document.querySelector('[data-stock-stat=expired_items]').textContent === '1');
        assert.equal(stats, 2);
        await page.fill('#stock-search', 'different');
        await page.locator('#stock-stats-error').waitFor();
        assert.equal(await page.locator('[data-stock-stat=expired_items]').textContent(), '—');
        assert.equal(await page.locator('.stock-alert--rust.is-clear').count(), 0);
        await page.fill('#stock-search', 'retry');
        await page.waitForFunction(() => document.querySelector('[data-stock-stat=expired_items]').textContent === '1');
        assert.equal(stats, 4);
        assert.equal(await page.locator('#stock-stats-error').isVisible(), false);
        console.log('Stock badge and count refresh passed');
    } finally {
        await browser.close();
    }
})();
