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
        page.on('pageerror', error => console.error('Browser error', error.message));
        let calls = 0, stats = 0, release;
        const hold = new Promise(resolve => { release = resolve; });
        await page.route('**/*', async route => {
            const {origin, pathname: path} = new URL(route.request().url());
            if (origin === 'http://127.0.0.1:57591' && /^\/assets\/css\/[\w.-]+\.css$/.test(path)) {
                return route.fulfill({path: 'public' + path});
            }
            if (path === '/inventory') return route.fulfill({contentType: 'text/html', body: html});
            if (path.endsWith('getInventoryData')) {
                const input = new URLSearchParams(route.request().postData());
                assert.equal(route.request().method(), 'POST');
                assert.equal(input.get('presentation'), 'studio');
                assert.equal(input.get('order[0][column]'), '1');
                assert.equal(input.get('order[0][dir]'), 'asc');
                const day = ['2030-01-07', '2030-01-08'][calls++] || '2030-01-09';
                if (calls >= 9) {
                    const clear = calls === 9;
                    const item = clear ? 14 : 21;
                    return route.fulfill({json: {
                        recordsTotal: 9, recordsFiltered: 1, clinic_today: day,
                        data: [[item, 'Shelf'+item, 'supplies', '1 piece', '$1.00', '',
                            clear ? '2030-01-19' : '2030-01-06', 'active', '']],
                        expiry_alerts: clear ? {} : {21: {expiry_date: 'expiredLabel', review_expiry: 'batchReview'}},
                        batch_dates: clear ? {} : {21: {review_expiry: '2030-01-06'}}
                    }});
                }
                if (calls >= 5) {
                    const depleted = calls >= 6;
                    return route.fulfill({json: {
                        recordsTotal: 8, recordsFiltered: 8, clinic_today: day,
                        data: [11,12,13,14,15,16,17,18].map(id => [id, 'Lot'+id, 'supplies',
                            id === 15 || (depleted && id === 11) ? '0 pieces' : '2 pieces', '$1.00', '',
                            id === 14 ? '2030-01-10' : id < 13 ? 'N/A' : '2029-12-30', id === 16 ? 'inactive' : 'active', '']),
                        batch_dates: {
                            11: {batch_expiry: '2030-01-07'},
                            12: {review_expiry: '2030-01-08'},
                            ...((calls === 5 || calls === 8) && {13: {stock_changed: true}}),
                            14: {batch_expiry: '2030-01-06', review_expiry: '2030-01-05'},
                            16: {batch_expiry: '2030-01-06', review_expiry: '2030-01-05'},
                            17: {batch_expiry: '2030-02-01'},
                            18: {batch_expiry: '2030-02-01'},
                        },
                        expiry_alerts: {
                            ...(!depleted && {11: {batch_expiry: 'batchExpired'}}),
                            12: {review_expiry: 'batchReview'},
                            14: {batch_expiry: 'batchExpired', review_expiry: 'batchReview'},
                            18: {expiry_date: 'itemExpiryReview'},
                        }
                    }});
                }
                return route.fulfill({json: {
                    recordsTotal: 1, recordsFiltered: 1, clinic_today: day,
                    expiry_alerts: day > '2030-01-07' ? {11: {expiry_date: 'expiredLabel'}} : {},
                    data: [[11, 'Item'+calls, 'supplies', '2 pieces', '$1.00', '', '2030-01-07', 'active', '']]
                }});
            }
            if (path.endsWith('getInventoryStats')) {
                const first = ++stats === 1;
                if (first) await hold;
                if (stats === 3) return route.fulfill({status: 503});
                if (calls >= 9) return route.fulfill({json: {expired_items: +(calls > 9), batch_review_items: +(calls > 9)}});
                return route.fulfill({json: {expired_items: first ? 0 : calls === 5 || calls === 8 ? 2 : 1, batch_review_items: calls >= 5 ? 3 : 0}});
            }
            return route.abort();
        });
        await page.goto('http://127.0.0.1:57591/inventory');
        const {labels, locale} = await page.evaluate(() => {
            window.StudioHeaders = {'X-Studio-Context':'fixture'};
            window.StudioLoading = {begin: () => () => {}};
            const el = document.querySelector('#stock-config');
            const config = JSON.parse(el.textContent);
            el.textContent = JSON.stringify({...config, today: '2030-01-07'});
            return config;
        });
        await page.addScriptTag({content: fs.readFileSync('public/assets/js/studio-grid.js', 'utf8')});
        await page.addScriptTag({content: fs.readFileSync('public/assets/js/studio-stock-pilot.js', 'utf8')});
        await page.getByText('Item1', {exact: true}).waitFor();
        const badge = page.locator('#stock-rows .stock-tag');
        assert.equal(await badge.count(), 0);
        await page.fill('#stock-search', 'Item');
        await page.getByText('Item2', {exact: true}).waitFor();
        assert.equal(await badge.textContent(), labels.expiredLabel);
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
        assert.equal(await page.locator('[data-stock-stat=batch_review_items]').textContent(), '0');
        for (const [stat, path] of [['expired_items','/inventory/expired'], ['batch_review_items','/inventory/expired?scope=review']]) {
            const target = await page.locator('[data-stock-stat=' + stat + ']').evaluate(el => el.closest('a').href);
            assert.equal(new URL(target).pathname + new URL(target).search, path);
        }
        await page.fill('#stock-search', 'Lot');
        await page.getByText('Lot11', {exact: true}).waitFor();
        const queues = async (expired, review) => {
            for (const [key, ids, names] of [
                ['expired_items', expired, [labels.batchExpired, labels.expiredLabel]],
                ['batch_review_items', review, [labels.batchReview, labels.itemExpiryReview]]
            ]) {
                await page.waitForFunction(([stat, count]) =>
                    document.querySelector('[data-stock-stat=' + stat + ']').textContent === String(count), [key, ids.length]);
                const found = await page.locator('#stock-rows [data-stock-id]').evaluateAll((rows, names) =>
                    rows.filter(row => [...row.querySelectorAll('.stock-tag')].some(tag => names.includes(tag.textContent)))
                        .map(row => Number(row.dataset.stockId)), names);
                assert.deepEqual(found, ids);
            }
        };
        await queues([11, 14], [12, 14, 18]);
        const mixed = page.locator('[data-stock-id="14"] .stock-expiry .grid-cell');
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        assert.ok(await mixed.evaluate(cell => {
            const box = cell.getBoundingClientRect();
            return [...cell.querySelectorAll('.stock-tag')].every(tag => {
                const rect = tag.getBoundingClientRect();
                return rect.top >= box.top && rect.bottom <= box.bottom;
            });
        }), 'Both alerts remain visible above the full date details');
        const cases = [
            [11, 'N/A', '2030-01-07', '', [labels.batchExpired]],
            [12, 'N/A', '', '2030-01-08', [labels.batchReview]],
            [13, '2029-12-30', '', '', [labels.batchStockChanged]],
            [14, '2030-01-10', '2030-01-06', '2030-01-05', [labels.batchExpired, labels.batchReview]],
            [15, '2029-12-30', '', '', [labels.stockZero]],
            [16, '2029-12-30', '2030-01-06', '2030-01-05', []],
            [17, '2029-12-30', '2030-02-01', '', []],
            [18, '2029-12-30', '2030-02-01', '', [labels.itemExpiryReview]],
        ];
        const dialog = page.locator('#stock-item-dialog');
        const format = new Intl.DateTimeFormat(locale, {day:'numeric', month:'short', year:'numeric',
            numberingSystem:'latn', timeZone:'UTC', calendar:'gregory'});
        for (const width of [320, 768, 1366, 390]) {
            await page.setViewportSize({width, height: 844});
            const read = mixed.locator('.grid-cell-reader');
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            // Phone cards can expand in place. A clipped cell needs the shared keyboard reader.
            const clipped = await mixed.evaluate(cell => cell.scrollHeight > cell.clientHeight + 2 ||
                [...cell.children].some(el => el.scrollWidth > el.clientWidth + 2));
            if (clipped) assert.ok(await read.isVisible(), 'Clipped dates have a reader at ' + width);
            const hasReader = await read.isVisible();
            if (hasReader) await read.press('Enter');
            const reader = hasReader ? page.locator('.grid-reader[open]') : mixed;
            await reader.waitFor();
            const text = await reader.textContent();
            for (const value of ['2030-01-10', '2030-01-06', '2030-01-05']) {
                assert.ok(text.includes(format.format(new Date(value))));
            }
            for (const label of [labels.batchExpired, labels.batchReview, labels.batchExpiry, labels.batchReviewDate]) {
                assert.ok(text.includes(label));
            }
            assert.ok(await reader.evaluate(el => [document.documentElement, document.querySelector('main'), el, ...el.querySelectorAll('p')]
                .every(node => node.scrollWidth <= node.clientWidth + 1)), 'Stock page and full date reader fit at ' + width);
            if (hasReader) {
                await page.keyboard.press('Escape');
                await mixed.locator('.grid-cell-reader:focus').waitFor();
            }
        }
        for (const [id, item, confirmed, review, states] of cases) {
            const row = page.locator('[data-stock-id="' + id + '"]');
            const dates = [[labels.itemExpiry, item], [labels.batchExpiry, confirmed], [labels.batchReviewDate, review]]
                .filter(([, value]) => value && value !== 'N/A');
            assert.ok(states.every(state => state && !state.startsWith('Inventory.')));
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
            assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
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
        assert.ok(lines.every(fields => fields.length === 11));
        assert.deepEqual(lines[0].slice(6, 9), [labels.itemExpiry, labels.batchExpiry, labels.batchReviewDate]);
        assert.equal(lines[0][10], labels.expiryAlerts);
        assert.deepEqual(lines.slice(1).map(fields => [Number(fields[0]), ...fields.slice(6, 9)]), cases.map(row => row.slice(0, 4)));
        assert.deepEqual(lines.slice(1).map(fields => fields[10]), cases.map(row => row[4].filter(tag => tag !== labels.stockZero).join(' · ')));
        // An operator at another desk used the last unit. Same clinic date, new eligibility.
        await page.fill('#stock-search', 'Lots');
        await page.locator('[data-stock-id="11"]').getByText(labels.stockZero, {exact:true}).waitFor();
        await queues([14], [12, 14, 18]);
        assert.equal(stats, 6);
        // Identical rows shouldn't cause a recount. Stale-read warnings must.
        const previous = await page.locator('[data-stock-id="13"]').elementHandle();
        await page.fill('#stock-search', 'Lots 2');
        await previous.waitForElementState('hidden');
        await queues([14], [12, 14, 18]);
        assert.equal(stats, 6);
        await page.fill('#stock-search', 'Lots 3');
        await page.locator('[data-stock-id="13"]').getByText(labels.batchStockChanged, {exact:true}).waitFor();
        await page.waitForFunction(() => document.querySelector('[data-stock-stat=expired_items]').textContent === '2');
        assert.equal(stats, 7);
        await page.fill('#stock-search', 'Shelf14');
        await page.getByText('Shelf14', {exact:true}).waitFor();
        await queues([], []);
        assert.equal(await page.locator('.stock-alert--rust.is-clear').count(), 1);
        await page.fill('#stock-search', 'Shelf21');
        await page.getByText('Shelf21', {exact:true}).waitFor();
        await queues([21], [21]);
        assert.equal(await page.locator('.stock-alert--rust.is-clear').count(), 0);
        assert.equal(stats, 9);
        console.log('Stock rollover, lot dates, keyboard drawer and CSV passed');
    } finally {
        await browser.close();
    }
})();
