// Benchmark the shared local picker using synthetic bilingual supplier names. No network.
const assert = require('node:assert/strict');
const {chromium} = require('playwright-core');

(async () => {
    const browser = await chromium.launch({chromiumSandbox: true, executablePath: process.env.CHROMIUM});
    try {
        for (const lang of ['en', 'ar']) for (const count of [100, 1000]) {
            const page = await browser.newPage({offline: true, serviceWorkers: 'block',
                viewport: {width: lang === 'ar' ? 390 : 1280, height: 800}});
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.setContent(`<html lang="${lang}" dir="${lang === 'ar' ? 'rtl' : 'ltr'}"><body class="studio">
                <form><label for="suppliers">Supplier</label><select id="suppliers" data-studio-local-picker>
                <option value=""></option></select></form></body></html>`);
            for (const sheet of ['studio-forms', 'studio-controls']) {
                await page.addStyleTag({path: 'public/assets/css/' + sheet + '.css'});
            }
            await page.evaluate(count => {
                const list = document.querySelector('select');
                for (let i = 1; i <= count; i++) {
                    const choice = new Option('مُوَرِّد الأَسْنَان ' + i, String(i));
                    choice.dataset.alias = 'Dental supplier ' + i;
                    list.append(choice);
                }
            }, count);
            await page.addScriptTag({path: 'public/assets/js/studio-patient-picker.js'});
            const input = page.getByRole('combobox');
            await input.focus();
            assert.equal(await page.getByRole('option').count(), count);
            const stats = await input.evaluate((input, lang) => {
                const times = [];
                for (let i = 0; i < 35; i++) {
                    const number = 51 + i;
                    input.value = (lang === 'ar' ? 'اسنان مـورد ' : 'SUPPLIER dental ') + number;
                    const start = performance.now();
                    input.dispatchEvent(new Event('input', {bubbles: true}));
                    const option = document.querySelector('[role=option]');
                    if (!option?.getBoundingClientRect().width || !option.textContent.endsWith(' ' + number)) {
                        throw Error('Wrong option or invisible match');
                    }
                    if (i >= 5) times.push(performance.now() - start);
                }
                times.sort((a,b) => a-b);
                return {p50: times[14], p95: times[28]};
            }, lang);
            await input.press('ArrowDown');
            await input.press('Enter');
            assert.equal(await page.locator('#suppliers').inputValue(), '85');
            assert.deepEqual(errors, []);
            console.log(lang, count, stats);
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => {console.error(error); process.exitCode = 1;});
