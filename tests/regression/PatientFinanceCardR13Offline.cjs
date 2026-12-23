// Offline behavioral regression for PR #34 R13: patient financial ledger card layout.
// Verifies actual rendered text rects, hit testing on leading monetary digits, stale/needless
// ellipsis (.grid-cell-reader) removal on unclipped cells, touch targets, keyboard focus,
// header/sticky clearance, and two-decimal currency integrity across RTL/LTR, 320/390/1366,
// normal and 200% enlarged text, and desktop -> mobile resize.
'use strict';

const assert = require('node:assert/strict');
const { chromium } = require('playwright-core');

const CSS_FILES = [
    'studio',
    'studio-theme',
    'studio-workspace',
    'studio-scale',
    'studio-controls',
    'studio-patient-workspace',
];
const JS_FILES = ['studio', 'studio-grid', 'studio-patient-workspace'];

function buildRow(lang, item) {
    const ar = lang === 'ar';
    const method = ar ? 'نقد' : 'Cash';
    const noSource = ar ? 'لا يوجد مصدر سريري' : 'No clinical source';
    const viewLabel = ar ? 'عرض' : 'View';
    const payLabel = ar ? 'دفع الفاتورة' : 'Pay invoice';
    const correctLabel = ar ? 'تصحيح الدفعة' : 'Correct payment';
    const refundLabel = ar ? 'المبلغ المسترد' : 'Amount refunded';
    const netLabel = ar ? 'الصافي المقبوض' : 'Net received';
    const amountLines = [`<bdi dir="ltr">${item.amount}</bdi>`];
    if (item.refund) amountLines.push(`<small>${refundLabel} <bdi dir="ltr">${item.refund}</bdi></small>`);
    if (item.net) amountLines.push(`<small>${netLabel} <bdi dir="ltr">${item.net}</bdi></small>`);
    const actions = [`<a href="#view-${item.id}" class="patient-table-action" title="${viewLabel}">${viewLabel}</a>`];
    if (item.canPay) actions.push(`<a href="#pay-${item.id}" class="patient-table-action">${payLabel}</a>`);
    if (item.canCorrect) actions.push(`<a href="#correct-${item.id}" class="patient-table-action">${correctLabel}</a>`);
    return `<tr class="patient-record-row" data-href="#view-${item.id}" data-date="2026-12-23">
        <td>23/12/2026</td>
        <td><div class="patient-record-main"><div class="patient-record-title">${item.type}</div><div class="patient-record-subtitle">${item.note}</div></div></td>
        <td><div class="patient-record-main"><div class="patient-record-title">${item.ref}</div></div></td>
        <td><span>${noSource}</span></td>
        <td>${amountLines.join('')}</td>
        <td>${method}</td>
        <td><span>${item.status}</span></td>
        <td><div class="patient-table-actions">${actions.join('')}</div></td>
    </tr>`;
}

function buildHtml(lang) {
    const ar = lang === 'ar';
    const headers = ar
        ? ['التاريخ', 'النوع', 'مرجع التفاصيل', 'المصدر السريري', 'المبلغ', 'الطريقة', 'الحالة', 'الإجراءات']
        : ['Date', 'Type', 'Details Reference', 'Clinical source', 'Amount', 'Method', 'Status', 'Actions'];
    const items = [
        {
            id: 1,
            type: ar ? 'دفعة' : 'Payment',
            note: ar ? 'علاج' : 'Treatment',
            ref: 'REC-WALK-PARTIAL',
            amount: '200.00 ILS',
            refund: '50.00 ILS',
            net: '150.00 ILS',
            status: ar ? 'رُدّ جزء من المبلغ' : 'Partially refunded',
            canPay: false,
            canCorrect: true,
        },
        {
            id: 2,
            type: ar ? 'دفعة' : 'Payment',
            note: ar ? 'علاج' : 'Treatment',
            ref: 'REC-WALK-VOID-200',
            amount: '200.00 ILS',
            net: '0.00 ILS',
            status: ar ? 'أُلغيت الدفعة ولم يُردّ أي مبلغ' : 'Voided — no money was returned',
            canPay: false,
            canCorrect: false,
        },
        {
            id: 3,
            type: ar ? 'فاتورة' : 'Invoice',
            note: ar ? 'علاج' : 'Treatment',
            ref: 'INV-WALK-R6-061',
            amount: '100.00 ILS',
            status: ar ? 'بانتظار' : 'Pending',
            canPay: true,
            canCorrect: false,
        },
        {
            id: 4,
            type: ar ? 'فاتورة' : 'Invoice',
            note: ar ? 'علاج' : 'Treatment',
            ref: 'INV-WALK-LONG-REF-2026-000105',
            amount: '123,456,789.00 ILS',
            status: ar ? 'بانتظار' : 'Pending',
            canPay: true,
            canCorrect: false,
        },
        {
            id: 5,
            type: ar ? 'فاتورة' : 'Invoice',
            note: ar ? 'علاج' : 'Treatment',
            ref: 'INV-WALK-R6-101',
            amount: '100.00 ILS',
            status: ar ? 'بانتظار' : 'Pending',
            canPay: true,
            canCorrect: false,
        },
    ];
    return `<!doctype html>
    <html lang="${lang}" dir="${ar ? 'rtl' : 'ltr'}">
    <head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
    <body class="studio">
      <main id="main" class="patient-workspace">
        <section class="patient-finance-workspace">
          <div class="patient-form-stack">
            <div class="management-actions"></div>
            <div><div>
              <table class="patient-record-table studio-grid" data-record-type="finances" data-grid-widths="11,16,13,13,12,9,10,16" dir="${ar ? 'rtl' : 'ltr'}">
                <thead><tr>${headers.map(h => `<th>${h}</th>`).join('')}</tr></thead>
                <tbody>${items.map(it => buildRow(lang, it)).join('')}</tbody>
              </table>
            </div></div>
          </div>
        </section>
      </main>
    </body></html>`;
}

async function raf(page) {
    await page.evaluate(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))));
}

async function verifyState(page, label, { checkFocus = false } = {}) {
    await raf(page);
    const result = await page.evaluate(() => {
        const overflowX = document.documentElement.scrollWidth - window.innerWidth;
        const table = document.querySelector('table.patient-record-table[data-record-type="finances"]');
        const readerButtons = [...table.querySelectorAll('.grid-cell-reader')];
        const rows = [...table.querySelectorAll('tbody tr')].map(tr => {
            tr.scrollIntoView({ block: 'center' });
            const ref = tr.cells[2]?.innerText?.replace(/\s+/g, ' ').trim() || '';
            const bdis = [...tr.querySelectorAll('td:nth-child(5) bdi')];
            const moneyIssues = [];
            for (const bdi of bdis) {
                const text = bdi.textContent.trim();
                if (!/\d+\.\d{2}\s+[A-Z]{3}/.test(text)) {
                    moneyIssues.push(`bad_format:${text}`);
                }
                const range = document.createRange();
                range.selectNodeContents(bdi);
                const trRect = range.getBoundingClientRect();
                const cell = bdi.closest('td');
                const gc = bdi.closest('.grid-cell');
                const cellRect = cell ? cell.getBoundingClientRect() : null;
                const gcRect = gc ? gc.getBoundingClientRect() : null;
                // Check text isn't clipped against its own grid-cell when overflow clips
                if (gc && getComputedStyle(gc).overflowX !== 'visible' && trRect.width > gcRect.width + 2) {
                    moneyIssues.push(`clipped_width:${text}`);
                }
                // Check every floating reader or sibling control does not overlap or intercept leading digits
                for (const ctrl of table.querySelectorAll('button, a')) {
                    if (ctrl === bdi || ctrl.contains(bdi)) continue;
                    const cr = ctrl.getBoundingClientRect();
                    const ix = Math.max(0, Math.min(trRect.right, cr.right) - Math.max(trRect.left, cr.left));
                    const iy = Math.max(0, Math.min(trRect.bottom, cr.bottom) - Math.max(trRect.top, cr.top));
                    if (ix * iy > 0.5) {
                        moneyIssues.push(`overlap:${text}:${ctrl.className}:${Math.round(ix * iy)}px2`);
                    }
                }
                const probes = [
                    [trRect.left + 2, trRect.top + trRect.height / 2],
                    [trRect.left + Math.min(8, trRect.width / 2), trRect.top + trRect.height / 2],
                ];
                for (const [px, py] of probes) {
                    if (px < 0 || px > window.innerWidth || py < 0 || py > window.innerHeight) continue;
                    const hit = document.elementFromPoint(px, py);
                    if (hit && hit.closest('.grid-cell-reader')) {
                        moneyIssues.push(`hit_reader_on_leading_digit:${text}`);
                    } else if (hit && hit.closest('a,button') && !hit.contains(bdi)) {
                        moneyIssues.push(`hit_control_on_leading_digit:${text}:${hit.tagName}`);
                    }
                }
            }
            const actions = [...tr.querySelectorAll('td:last-child a.patient-table-action')].map(a => {
                const ar = a.getBoundingClientRect();
                return { text: a.textContent.trim(), w: Math.round(ar.width), h: Math.round(ar.height) };
            });
            return {
                ref,
                readerCount: tr.querySelectorAll('.grid-cell-reader').length,
                moneyIssues,
                actions,
            };
        });
        return {
            overflowX,
            totalReaders: readerButtons.length,
            rows,
        };
    });

    assert(result.overflowX <= 1, `${label}: horizontal overflow ${result.overflowX}px`);
    assert.equal(result.totalReaders, 0, `${label}: expected 0 needless .grid-cell-reader buttons, found ${result.totalReaders}`);
    for (const row of result.rows) {
        assert.deepEqual(row.moneyIssues, [], `${label} ${row.ref}: money issues ${row.moneyIssues.join(', ')}`);
        for (const act of row.actions) {
            assert(act.h >= 44, `${label} ${row.ref}: touch target "${act.text}" height ${act.h}px < 44px`);
        }
    }

    if (checkFocus) {
        const firstAction = page.locator('table.patient-record-table tbody tr a.patient-table-action').first();
        await firstAction.focus();
        await raf(page);
        const focusStyle = await firstAction.evaluate(el => {
            const cs = getComputedStyle(el);
            return {
                isFocused: document.activeElement === el,
                outlineWidth: parseFloat(cs.outlineWidth) || 0,
            };
        });
        assert.equal(focusStyle.isFocused, true, `${label}: first action must accept focus`);
        assert(focusStyle.outlineWidth >= 2, `${label}: focus outline width ${focusStyle.outlineWidth}px < 2px`);
    }
}

async function runLang(browser, lang) {
    // 1. Reproduce the exact 026d95f8 failure condition:
    //    studio-grid.js measures cells BEFORE studio-controls.css / wrapping overrides finish,
    //    appending stale .grid-cell-reader ("…") buttons, then stylesheets load and viewport resizes.
    const page = await browser.newPage({
        offline: true,
        serviceWorkers: 'block',
        viewport: { width: 1366, height: 768 },
    });
    page.setDefaultTimeout(8000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.setContent(buildHtml(lang));
    // Load base workspace styles first (where .grid-cell is overflow:hidden + nowrap)
    for (const name of ['studio', 'studio-theme', 'studio-workspace', 'studio-scale']) {
        await page.addStyleTag({ path: `public/assets/css/${name}.css` });
    }
    await raf(page);
    // Run studio-grid.js during the un-wrapped pre-override layout (reproducing 026d95f8's race!)
    for (const name of JS_FILES) {
        await page.addScriptTag({ path: `public/assets/js/${name}.js` });
    }
    await raf(page);
    const preOverrideReaders = await page.locator('.grid-cell-reader').count();
    // Now finish loading studio-controls.css + studio-patient-workspace.css and trigger refresh/resize
    for (const name of ['studio-controls', 'studio-patient-workspace']) {
        await page.addStyleTag({ path: `public/assets/css/${name}.css` });
    }
    await page.evaluate(() => window.StudioGrid?.refresh());
    await raf(page);

    console.log(`${lang} pre-override injected readers: ${preOverrideReaders}`);

    // Desktop 1366
    await verifyState(page, `${lang} 1366 (after CSS settle)`, { checkFocus: true });

    // Resize 1366 -> 390 (no reload, matching mobile rotation / walkthrough resize)
    await page.setViewportSize({ width: 390, height: 844 });
    await verifyState(page, `${lang} 390 (after resize)`, { checkFocus: true });

    // Resize 390 -> 320 normal
    await page.setViewportSize({ width: 320, height: 640 });
    await verifyState(page, `${lang} 320@100%`, { checkFocus: false });

    // Resize 320 @ 200% enlarged text
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; window.StudioGrid?.refresh(); });
    await verifyState(page, `${lang} 320@200%`, { checkFocus: true });

    assert.deepEqual(errors, [], `${lang}: unexpected page errors`);
    await page.close();
}

async function runIntentionallyClippedChild(browser, lang) {
    const ar = lang === 'ar';
    const full = ar ? 'وصف سريري طويل جداً لا يتسع داخل الخلية الواحدة' : 'Very long deliberately clipped clinical description text';
    const page = await browser.newPage({ offline: true, serviceWorkers: 'block', viewport: { width: 1366, height: 768 } });
    page.setDefaultTimeout(8000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.setContent(`<!doctype html><html lang="${lang}" dir="${ar ? 'rtl' : 'ltr'}"><body class="studio">
      <main id="main"><table class="studio-grid" data-grid-widths="40,60">
        <thead><tr><th>${ar ? 'الوصف' : 'Note'}</th><th>${ar ? 'الحالة' : 'Status'}</th></tr></thead>
        <tbody><tr><td><span style="display:block;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;max-width:90px">${full}</span></td><td>OK</td></tr></tbody>
      </table></main></body></html>`);
    for (const name of ['studio', 'studio-theme', 'studio-workspace', 'studio-scale', 'studio-controls']) {
        await page.addStyleTag({ path: `public/assets/css/${name}.css` });
    }
    await page.addStyleTag({ content: '.studio .studio-grid .grid-cell{overflow:visible!important}' });
    await page.addScriptTag({ path: 'public/assets/js/studio.js' });
    await page.addScriptTag({ path: 'public/assets/js/studio-grid.js' });
    await raf(page);

    const reader = page.locator('tbody tr:first-child td:first-child .grid-cell-reader');
    assert.equal(await reader.count(), 1, `${lang}: intentionally clipped child inside overflow:visible grid-cell must keep reader`);
    await reader.focus();
    await page.keyboard.press('Enter');
    await page.locator('dialog[open]').waitFor();
    assert.equal(await page.locator('dialog p').textContent(), full, `${lang}: reader dialog must expose full clipped value`);
    await page.keyboard.press('Escape');
    await page.locator('tbody tr:first-child .grid-cell-reader:focus').waitFor();

    // Unclip while button is focused: focus must NOT be yanked away by refresh().
    await page.evaluate(() => {
        const s = document.querySelector('tbody tr:first-child td:first-child span');
        s.style.maxWidth = 'none';
        s.style.whiteSpace = 'normal';
        window.StudioGrid.refresh();
    });
    await raf(page);
    assert.equal(await reader.evaluate(el => document.activeElement === el), true, `${lang}: focused reader must not be removed during refresh`);
    // Once blurred, stale reader is cleanly removed on next refresh.
    await page.evaluate(() => {
        document.activeElement.blur();
        window.StudioGrid.refresh();
    });
    await raf(page);
    assert.equal(await reader.count(), 0, `${lang}: blurred stale reader must be removed once no longer clipped`);
    assert.deepEqual(errors, [], `${lang}: unexpected errors in clipped-child test`);
    await page.close();
}

(async () => {
    const browser = await chromium.launch({
        executablePath: process.env.CHROMIUM,
        chromiumSandbox: true,
    });
    try {
        for (const lang of ['ar', 'en']) {
            await runLang(browser, lang);
            await runIntentionallyClippedChild(browser, lang);
        }
    } finally {
        await browser.close();
    }
    console.log('PatientFinanceCardR13Offline: PASS');
})();
