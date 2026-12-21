// Supervised synthetic session only. Permit only the patient document and its upload.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright-core');
const origin = 'http://127.0.0.1:57591';

(async () => {
    assert(process.env.CLINICAL_HTTP === '1' && process.env.PERF_KEY);
    const { patient, locale, width, fault, cookies, files, prior } = JSON.parse(fs.readFileSync(0));
    const target = '/patient/' + patient;
    const upload = target + '/attachments/upload';
    const assets = fs.realpathSync('public/assets');
    const browser = await chromium.launch({ chromiumSandbox: true, executablePath: process.env.CHROMIUM });
    try {
        const page = await browser.newPage({ viewport: { width, height: 850 }, serviceWorkers: 'block' });
        page.setDefaultTimeout(5000);
        await page.context().addCookies(cookies.map(line => {
            const [, , , , , name, value] = line.split('\t');
            return { url: origin, name, value };
        }));
        const attempts = [];
        await page.context().route('**/*', route => {
            const request = route.request();
            const url = new URL(request.url());
            if (request.method() === 'POST') attempts.push(url.pathname);
            if (url.origin !== origin) return route.abort();
            if (request.method() === 'GET' && url.pathname.startsWith('/assets/')) {
                const file = path.resolve('public' + url.pathname);
                if (fs.existsSync(file) && fs.realpathSync(file).startsWith(assets + path.sep)
                    && /\.(css|js|woff2?|png|svg)$/.test(file)) return route.fulfill({ path: file });
            }
            const post = request.method() === 'POST' && url.pathname === upload;
            if (!request.isNavigationRequest() || !(post || (request.method() === 'GET' && url.pathname === target))) {
                return route.abort();
            }
            const headers = { ...request.headers(), 'x-perf': process.env.PERF_KEY };
            if (post) headers['x-upload-outcome'] = fault;
            return route.continue({ headers });
        });
        const document = await page.goto(origin + target + '?lang=' + locale);
        assert.equal(document.status(), 200);
        assert.equal(await page.locator('html').getAttribute('dir'), locale === 'ar' ? 'rtl' : 'ltr');
        await page.locator('#attachments-tab').press('Enter');
        const panel = page.locator('#attachments-content');
        const form = panel.locator('form[enctype="multipart/form-data"]');
        await form.waitFor();
        await form.locator('input[type=file]').setInputFiles(files.map(({ name, mimeType, bytes }) => ({
            name, mimeType, buffer: Buffer.from(bytes, 'base64')
        })));
        await form.locator('textarea').fill('Synthetic');
        await page.keyboard.press('Tab');
        assert(await form.locator('button[type=submit]:focus').count());
        const [response, landing] = await Promise.all([
            page.waitForResponse(r => r.request().method() === 'POST'),
            page.waitForNavigation(), page.keyboard.press('Enter')
        ]);
        if (fault === 'deny') {
            assert.equal(response.status(), 404);
            assert.equal(landing.status(), 404);
            assert.deepEqual(attempts, [upload]);
            process.stdout.write('{}');
            return;
        }
        assert.equal(response.status(), 303);
        assert.equal(landing.status(), 200);
        const result = new URL(landing.url());
        assert.equal(result.pathname, target);
        assert.deepEqual([...result.searchParams.keys()], ['tab','file_result']);
        assert.equal(result.searchParams.get('tab'), 'attachments');
        assert.match(result.searchParams.get('file_result'), /^[a-f0-9]{32}$/);
        await page.waitForURL(origin + target + '?tab=attachments');
        await panel.waitFor();
        const alert = panel.locator('[data-file-feedback]');
        await page.waitForFunction(() => document.activeElement?.hasAttribute('data-file-feedback'));
        const message = (await alert.innerText()).trim();
        assert(await alert.isVisible());
        assert(await alert.evaluate(el => {
            const rect = el.getBoundingClientRect();
            return rect.left >= 0 && rect.right <= innerWidth && el.scrollWidth <= el.clientWidth;
        }), 'Recovery text fits the viewport');
        const downloads = panel.locator('a[href*="/file/download/"]');
        const links = await downloads.evaluateAll(nodes => nodes.map(a => a.pathname));
        assert(links.includes('/file/download/' + prior));
        assert.equal(links.length, ['lost', 'retry'].includes(fault) ? 1 + files.length : 1);
        assert.equal((await page.reload()).status(), 200);
        await panel.waitFor();
        assert.equal(await panel.getByText(message, { exact: true }).count(), 0);
        assert.deepEqual(await downloads.evaluateAll(nodes => nodes.map(a => a.pathname)), links);
        assert.deepEqual(attempts, [upload]);
        process.stdout.write(JSON.stringify({ message, downloads: links.map(link => Number(link.split('/').pop())) }));
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
