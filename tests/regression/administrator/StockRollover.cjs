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
                if (calls === 5) {
                    return route.fulfill({json: {
                        recordsTotal: 4, recordsFiltered: 4, clinic_today: day,
                        data: [11,12,13,14].map(id => [id, 'Lot'+id, 'supplies', '2 pieces', '$1.00', '',
                            id === 14 ? '2030-01-10' : '', 'active', '']),
                        batch_dates: {
                            11: {batch_expiry: '2030-01-07'},
                            12: {review_expiry: '2030-01-08'},
                            13: {stock_changed: true},
                            14: {batch_expiry: '2030-01-06', review_expiry: '2030-01-05'},
                        }
                    }});
                }
                return route.fulfill({json: {
                    recordsTotal: 1, recordsFiltered: 1, clinic_today: day,
                    data: [[11, 'Item'+calls, 'supplies', '2 pieces', '$1.00', '', '2030-01-07', 'active', '']]
                }});
            }
            if (path.endsWith('getInventoryStats')) {
                const first = ++stats === 1;
                if (first) await hold;
                if (stats === 3) return route.fulfill({status: 503});
                return route.fulfill({json: {expired_items: first ? 0 : 1, batch_review_items: first ? 0 : 1}});
            }
            return route.abort();
        });
        await page.goto('http://127.0.0.1:57591/inventory');
        const {labels, locale} = await page.evaluate(() => {
            window.StudioLoading = {begin: () => () => {}};
            const el = document.querySelector('#stock-config');
            const config = JSON.parse(el.textContent);
            el.textContent = JSON.stringify({...config, today: '2030-01-07'});
            return config;
        });
        await page.addScriptTag({content: fs.readFileSync('public/assets/js/studio-stock-pilot.js', 'utf8')});
        await page.getByText('Item1', {exact: true}).waitFor();
        const badge = page.locator('#stock-rows .stock-tag');
        assert.equal(await badge.count(), 0);
        await page.fill('#stock-search', 'Item');
        await page.getByText('Item2', {exact: true}).waitFor();
        assert.equal(await badge.textContent(), labels.stockExpired);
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
        assert.equal(await page.locator('[data-stock-stat=batch_review_items]').textContent(), '1');
        await page.fill('#stock-search', 'Lot');
        await page.getByText('Lot11', {exact: true}).waitFor();
        const cases = [
            [11, '', '2030-01-07', ''],
            [12, '', '', '2030-01-08'],
            [13, '', '', labels.batchStockChanged],
            [14, '2030-01-10', '2030-01-06', '2030-01-05'],
        ];
        const dialog = page.locator('#stock-item-dialog');
        const format = new Intl.DateTimeFormat(locale, {day:'numeric', month:'short', year:'numeric',
            numberingSystem:'latn', timeZone:'UTC', calendar:'gregory'});
        for (const [id, item, confirmed, review] of cases) {
            const row = page.locator('[data-stock-id="' + id + '"]');
            const dates = [[labels.itemExpiry, item], [labels.batchExpiry, confirmed], [labels.batchReviewDate, review]]
                .filter(([, value]) => value && value !== labels.batchStockChanged);
            const states = [confirmed && labels.batchExpired, review && (id === 13 ? labels.batchStockChanged : labels.batchReview)].filter(Boolean);
            assert.ok(states.length && states.every(state => !state.startsWith('Inventory.')));
            assert.deepEqual(await row.locator('.stock-tag').allTextContents(), states);
            assert.equal(await row.locator('time').count(), dates.length);
            for (const [label, value] of dates) {
                const date = row.locator('time[datetime="' + value + '"]');
                assert.ok(await date.isVisible());
                assert.equal(await date.innerText(), format.format(new Date(value)));
                assert.equal(await date.evaluate(el => el.previousElementSibling.innerText), label);
            }
            const button = row.locator('.stock-manage');
            await button.press('Enter');
            await dialog.waitFor({state: 'visible'});
            assert.equal(await dialog.locator('#stock-item-title').innerText(), 'Lot' + id);
            assert.deepEqual(await dialog.locator('.stock-tag').allTextContents(), states);
            for (const [label, value] of dates) {
                const term = dialog.getByText(label, {exact: true});
                assert.ok(await term.isVisible());
                assert.equal(await term.evaluate(el => el.nextElementSibling.innerText), format.format(new Date(value)));
            }
            await page.keyboard.press('Escape');
            await dialog.waitFor({state: 'hidden'});
            await row.locator('.stock-manage:focus').waitFor();
        }
        // Capture the generated blob before download, without writing a file.
        const csv = await page.evaluate(async () => {
            let file;
            URL.createObjectURL = blob => { file = blob; return 'blob:synthetic'; };
            document.addEventListener('click', event => {
                if (event.target.matches('a[download]')) event.preventDefault();
            });
            document.querySelector('[data-stock-export=csv]').click();
            return file.text();
        });
        const lines = csv.replace(/^\uFEFF/, '').split('\r\n').map(line => line.slice(1, -1).split('","'));
        assert.equal(lines.length, cases.length + 1);
        assert.ok(lines.every(fields => fields.length === 10));
        assert.deepEqual(lines[0].slice(6, 9), [labels.itemExpiry, labels.batchExpiry, labels.batchReviewDate]);
        assert.deepEqual(lines.slice(1).map(fields => [Number(fields[0]), ...fields.slice(6, 9)]), cases);
        console.log('Stock rollover, lot dates, keyboard drawer and CSV passed');
    } finally {
        await browser.close();
    }
})();
