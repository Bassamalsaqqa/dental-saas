'use strict';
// Real CI4 invoice controls, native dialogs and settlement loader. No payment or external requests.
const launchOfflineBrowser = require('./StudioOfflineBrowser.cjs');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');

async function checkReviewReference(browser, locale) {
    const html = execFileSync('php', ['tests/_support/fixtures/FinanceReceiptPresenter.php', locale, 'unverified'], {encoding:'utf8'});
    const page = await browser.newPage({viewport:{width:360,height:740}});
    await page.setContent(html.match(/<section id="currency-review"[\s\S]*?<\/section>/)[0]);
    await page.addScriptTag({content:html.match(/<script>\s*(const financeBaseCurrency[\s\S]*?)<\/script>/)[1]});
    const button = page.locator('[data-review-reference]');
    await button.press('Enter');
    assert.equal(await page.evaluate(()=>getSelection().toString()), 'SYN-17');
    await page.evaluate(()=>Object.defineProperty(navigator,'clipboard',{value:{writeText:async text=>{window.copied=text;}}}));
    await button.click();
    assert.equal(await page.evaluate(()=>window.copied), 'SYN-17');
    assert.equal(await page.locator('[data-reference-feedback]').textContent(), await button.getAttribute('data-copied'));
    await page.close();
    console.log(locale, 'cashier review reference and manual fallback passed');
}

async function check(browser, locale, width) {
    const html = execFileSync('php', ['tests/_support/fixtures/FinanceReceiptPresenter.php', locale, 'invoice'], {encoding:'utf8'});
    const payment = html.match(/<dialog id="paymentModal"[\s\S]*?<\/dialog>/)[0];
    const provider = html.match(/<dialog id="providerPayoutModal9"[\s\S]*?<\/dialog>/)[0];
    const reference = provider.match(/data-allocation-reference="([a-f0-9]{64})"/)[1];
    let reassigned = true;
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width,height:820}});
    page.setDefaultTimeout(5000);
    const origin = 'http://127.0.0.1:57526';
    const errors = [];
    const requests = [];
    const arrivals = Array.from({length:4}, () => Promise.withResolvers());
    const frame = () => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        if (url.origin !== origin || request.method() !== 'GET') {
            errors.push('Unexpected contact or write');
            return route.abort();
        }
        if (url.pathname === '/finance/17') {
            return route.fulfill({contentType:'text/html;charset=utf-8',body:
                '<!doctype html><html lang="'+locale+'" dir="'+(locale === 'ar'?'rtl':'ltr')+'"><body class="studio">' +
                '<button id="open">Open</button><button id="next">Next</button>' + payment + provider +
                '<script type="application/json" id="finance-task-config">{}</script>' +
                '<script type="application/json" id="studio-settlement-config">{"base":"/finance","url":"/context","labels":{"settlementLoading":"…","settlementReady":"✓","settlementConflictHelp":"Review the payee"}}</script>' +
                '</body></html>'});
        }
        if (url.pathname === '/context' && url.searchParams.get('operation') === 'provider_payment' && url.searchParams.get('targets') === '9') {
            return route.fulfill({json:{success:true, context:{
                finance_id:17, request_key:'provider-9', settlement_revision:'fresh', transaction_id:'SYN-17', currency:'ILS',
                allocation_reference:reassigned?'b'.repeat(64):reference, facts:{paid:'0.00', total:'10.00', due:'10.00'}
            }}});
        }
        if (url.pathname === '/context' && url.searchParams.get('operation') === 'payment' && url.searchParams.get('targets') === '17') {
            arrivals[requests.length]?.resolve();
            requests.push(route);
            return;
        }
        errors.push(url.pathname);
        return route.abort();
    });
    await page.goto(origin+'/finance/17');
    for (const name of ['studio','studio-theme','studio-forms','studio-finance-record','studio-finance-task','studio-controls']) {
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    }
    for (const name of ['studio','studio-settlement','studio-finance-task']) {
        await page.addScriptTag({path:'public/assets/js/'+name+'.js'});
    }
    await page.addScriptTag({path:'public/assets/js/finance-calc.js'});
    await page.addScriptTag({content:html.match(/<script>\s*(const financeBaseCurrency[\s\S]*?)<\/script>/)[1]});
    await page.evaluate(() => {
        const open = document.getElementById('open');
        document.getElementById('invoicePaymentForm').dataset.url = '/finance/17/payments';
        open.onclick = () => window.StudioFinanceTask.open('paymentModal', open);
    });
    async function issue(index, due) {
        const expiry = AbortSignal.timeout(3000);
        await Promise.race([arrivals[index].promise, new Promise((_, reject) => {
            expiry.addEventListener('abort', () => reject(Error('No invoice context for opening ' + index)), {once:true});
        })]);
        await requests[index].fulfill({json:{success:true, context:{
            finance_id:17, currency:'ILS', request_key:'synthetic-'+index, settlement_revision:'review-'+index,
            facts:{total:'100.00', paid:(100-Number(due)).toFixed(2), due}
        }}});
    }
    const amount = page.locator('[data-receipt-amount]');
    const modal = page.locator('#paymentModal');
    async function reopen() {
        await page.evaluate(() => {
            window.StudioFinanceTask.requestClose('paymentModal');
            document.getElementById('open').click();
        });
        await frame();
    }
    await page.locator('#open').click();
    await issue(0, '80.00');
    await page.locator('[data-receipt-amount]:focus').waitFor();
    assert.equal(await modal.locator('input[name=payment_method]').count(), 5);
    assert.equal(await modal.locator('input[name=payment_method]:checked').inputValue(), 'cash');
    assert.equal(await modal.locator('button[data-finance-close]').count(), 1);
    const originalAmount = await amount.inputValue();
    assert.equal(await modal.locator('[data-settlement-fx]').isVisible(), false);
    await amount.fill(locale === 'ar' ? '٧٥٫٥٠' : '75.50');
    await modal.locator('input[name=payment_method][value=card]').check();
    assert.equal(await modal.locator('[data-receipt-preview] bdi').textContent(), '4.50 ILS');
    if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
        path:process.env.DENTA_FOCUS_EVIDENCE+'/ready-'+locale+'-'+width+'.png'
    });
    await modal.locator('input[name=payment_method][value=cash]').check();
    await amount.fill(originalAmount);
    await reopen();
    if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
        path:process.env.DENTA_FOCUS_EVIDENCE+'/payment-'+locale+'-'+width+'.png'
    });
    assert(await modal.evaluate(el => el.open && !el.classList.contains('hidden')), 'Previous close hid the new payment');
    await issue(1, '65.00');
    await page.locator('form[data-verified-limit="65.00"] [data-receipt-amount]:focus').waitFor();
    assert(await amount.isEnabled());
    await reopen();
    await reopen(); // close again before the previous response is received
    await issue(3, '40.00');
    await page.locator('form[data-verified-limit="40.00"] [data-receipt-amount]:focus').waitFor();
    await issue(2, '60.00');
    await frame();
    assert.equal(await page.inputValue('[name=request_key]'), 'synthetic-3');
    assert.equal(await modal.locator('#invoicePaymentForm').getAttribute('data-verified-limit'), '40.00');
    await page.evaluate(() => {
        window.StudioFinanceTask.requestClose('paymentModal');
        document.getElementById('next').focus();
    });
    await frame();
    assert.equal(await page.evaluate(() => document.activeElement.id), 'next');
    // A different payee can have exactly the same invoice, allocation ID, currency and amount.
    const payout = page.locator('#providerPayoutModal9');
    const openPayout = () => page.evaluate(() => window.StudioFinanceTask.open('providerPayoutModal9', document.getElementById('next')));
    await openPayout();
    await payout.locator('.finance-task-feedback:visible').filter({hasText:'Review the payee'}).waitFor();
    assert.equal(await payout.locator('button[type="submit"]').isDisabled(), true);
    assert.equal(await payout.locator('[name=request_key]').count(), 0);
    assert.equal(await payout.locator('[data-finance-reconcile]').getAttribute('href'), '/finance/17#provider-allocation-9');
    if (process.env.DENTA_FOCUS_EVIDENCE) await page.screenshot({
        path:process.env.DENTA_FOCUS_EVIDENCE+'/stale-payee-'+locale+'-'+width+'.png'
    });
    await page.evaluate(() => window.StudioFinanceTask.requestClose('providerPayoutModal9'));
    await frame();
    reassigned = false;
    await openPayout();
    await payout.locator('button[type="submit"]:enabled').waitFor();
    assert.equal(await payout.locator('[name=request_key]').inputValue(), 'provider-9');
    assert.equal(await payout.locator('[name=amount]').inputValue(), '10.00');
    assert.equal(await payout.locator('[data-settlement-fact=due]').innerText(), '10.00 ILS');
    assert.equal(await payout.locator('[data-settlement-fact=paid]').innerText(), '0.00 ILS');
    assert.deepEqual(errors, []);
    assert.equal(requests.length, 4);
    await page.close();
    console.log(locale, width, 'payment reopen, late response and keyboard focus passed');
}

async function checkRefund(browser, locale) {
    const html = execFileSync('php', ['tests/_support/fixtures/FinanceReceiptPresenter.php', locale, 'selected'], {encoding:'utf8'});
    const trigger = html.match(/<button[^>]*data-preselect-receipt="31"[^]*?<\/button>/)[0];
    const dialog = html.match(/<dialog id="refundModal"[^]*?<\/dialog>/)[0];
    const actions = html.match(/<dialog id="studio-action-dialog"[^]*?<\/dialog>/)[0];
    const runtime = html.match(/<script>(\s*const financeBaseCurrency[^]*?)<\/script>/)[1];
    const page = await browser.newPage({offline:true, serviceWorkers:'block'});
    page.setDefaultTimeout(5000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const origin = 'http://127.0.0.1:57526';
    await page.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        if (url.origin === origin && request.method() === 'GET') {
            if (url.pathname === '/finance/17') return route.fulfill({contentType:'text/html;charset=utf-8',body:
                '<!doctype html><html lang="'+locale+'" dir="'+(locale === 'ar'?'rtl':'ltr')+'"><body class="studio">'+trigger+dialog+actions+
                '<script type="application/json" id="finance-task-config">{}</script>'+
                '<script type="application/json" id="studio-settlement-config">{"base":"/finance","url":"/context","labels":{}}</script></body></html>'});
            if (url.pathname === '/context' && url.searchParams.get('operation') === 'refund'
                && url.searchParams.get('targets') === '17' && request.headers()['x-studio-target-receipt'] === '31') {
                return route.fulfill({json:{success:true, context:{
                    finance_id:17, request_key:'synthetic', settlement_revision:'review', currency:'ILS',
                    facts:{total:'100.00', paid:'20.00', due:'80.00', refundable:'13.00', patient_credit:'0.00'},
                    reversible:{31:{amount:'8.00', date:'2026-02-15'}, 32:{amount:'5.00', date:'2026-02-15'}}
                }}});
            }
        }
        errors.push('Unexpected request');
        return route.abort();
    });
    await page.goto(origin+'/finance/17');
    for (const name of ['studio','studio-theme','studio-forms','studio-scale','studio-finance-record','studio-finance-task','studio-controls']) {
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    }
    for (const name of ['studio','studio-dialogs','finance-calc','studio-settlement','studio-finance-task','studio-finance-controls']) {
        await page.addScriptTag({path:'public/assets/js/'+name+'.js'});
    }
    await page.addScriptTag({content:runtime});
    const open = page.locator('button[data-preselect-receipt]');
    const modal = page.locator('#refundModal');
    const hit = selector => modal.locator(selector).evaluate(async el => {
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        const box = el.getBoundingClientRect();
        const panel = el.closest('.finance-inline-modal-panel');
        const bounds = panel.getBoundingClientRect();
        return box.top >= bounds.top && box.bottom <= bounds.bottom && box.height > 0
            && box.left >= bounds.left && box.right <= bounds.right
            && panel.scrollWidth <= panel.clientWidth + 1
            && el.contains(document.elementFromPoint(box.x + box.width/2, box.y + box.height/2));
    });
    for (const [width,height,zoom] of [[320,800,100],[320,800,150],[320,800,200],[320,850,200],[390,844,200],[1366,768,100]]) {
        const tag = [locale, width, height, zoom].join(' ');
        await page.setViewportSize({width,height});
        await page.evaluate(scale => document.documentElement.style.fontSize = scale+'%', zoom);
        await open.press('Enter');
        await modal.locator('#refundModalField1:focus').waitFor();
        assert.equal(await modal.locator('#refundReceipt').inputValue(), '31');
        assert.match(await modal.locator('#refundReceiptDetails').innerText(), /8\.00 ILS/);
        for (const selector of ['#refundReceipt','#refundReceiptDetails','#refundModalField1']) {
            assert(await hit(selector), tag+' on open '+selector);
        }
        await page.keyboard.press('Shift+Tab');
        assert(await hit('#refundReceipt:focus'), tag+' original receipt');
        const controls = ['#refundModalField1','#refundModalField2','#refundModalField4','#refundAccount',
            '#refundModalField5','.fr-field button:first-child','.fr-field button:last-child',
            '#refundModalField6','.finance-inline-modal-actions button[type=button]','button[type=submit]'];
        for (const selector of controls) {
            await page.keyboard.press('Tab');
            assert(await hit(selector+':focus'), tag+' keyboard '+selector);
        }
        for (const selector of controls.slice(0, -1).reverse().concat('#refundReceipt','.finance-inline-modal-header button')) {
            await page.keyboard.press('Shift+Tab');
            assert(await hit(selector+':focus'), tag+' reverse keyboard '+selector);
        }
        await page.keyboard.press('Escape');
        await page.locator('button[data-preselect-receipt]:focus').waitFor();
    }
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale, 'receipt, refund fields, Notes and actions reachable through 200% text');
}

async function checkMetadataActions(browser, locale) {
    const html = execFileSync('php', ['-r', `
        ob_start();
        require 'tests/_support/fixtures/FinanceReceiptPresenter.php';
        ob_end_clean();
        require APPPATH.'Services/ReceiptAllocation.php';
        $studioEditing = true;
        $payment_edit_lock = 'posted';
        $finance = ['id'=>1701, 'transaction_id'=>'SYN-1701', 'transaction_type'=>'payment',
            'service_type'=>'treatment', 'amount'=>100, 'currency'=>'ILS', 'transaction_date'=>'2026-12-25',
            'notes'=>'Verified reference only'];
        require APPPATH.'Views/finance/partials/studio_transaction_form.php';
    `, locale], {encoding:'utf8'});
    const page = await browser.newPage({offline:true, serviceWorkers:'block'});
    await page.setContent('<!doctype html><html lang="'+locale+'" dir="'+(locale === 'ar'?'rtl':'ltr')+
        '"><body class="studio"><main class="canvas">'+html.split('<dialog')[0]+'</main></body></html>');
    for (const name of ['studio','studio-theme','studio-workspace','studio-scale','studio-forms','studio-money','studio-finance-entry','studio-controls']) {
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    }
    await page.addScriptTag({path:'public/assets/js/studio-finance-entry.js'});
    for (const [width,height,zoom] of [[320,800,100],[320,800,150],[320,800,200],[390,844,200],[1366,768,100]]) {
        const tag = [locale, width, height, zoom].join(' ');
        await page.setViewportSize({width,height});
        await page.evaluate(scale => {
            document.documentElement.style.fontSize = scale+'%';
            window.scrollTo(0, 0);
        }, zoom);
        await page.focus('#entry-notes');
        for (const selector of ['#entry-notes','footer [data-entry-submit]','footer [data-form-cancel]']) {
            if (selector !== '#entry-notes') await page.keyboard.press('Tab');
            const visible = await page.evaluate(async selector => {
                await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                const el = document.activeElement;
                const r = el.getBoundingClientRect();
                const footer = document.querySelector('.finance-entry-footer');
                return el.matches(selector) && r.height >= 44 && r.top >= 0 && r.bottom <= innerHeight
                    && r.left >= 0 && r.right <= innerWidth && document.documentElement.scrollWidth <= innerWidth
                    && el.contains(document.elementFromPoint(r.x+r.width/2, r.y+r.height/2))
                    && getComputedStyle(footer).position === 'static' && footer.scrollWidth <= footer.clientWidth;
            }, selector);
            assert(visible, tag+' visible focus '+selector);
        }
        const broken = await page.locator('.finance-entry-footer .button').evaluateAll(buttons => {
            const range = document.createRange();
            const split = [];
            for (const button of buttons) {
                const label = button.firstChild;
                for (const word of label.textContent.matchAll(/\S+/g)) {
                    range.setStart(label, word.index);
                    range.setEnd(label, word.index + word[0].length);
                    if (range.getClientRects().length !== 1) split.push(word[0]);
                }
            }
            return split;
        });
        assert.deepEqual(broken, [], tag+' metadata action word wrapping');
    }
    await page.close();
    console.log(locale, 'metadata Notes, Update and Cancel visible with intact words through 200% text');
}

async function checkFinanceRecordReflow(browser, locale) {
    const ar = locale === 'ar';
    const labels = ar
        ? ['الحالة', 'مدفوع', 'التاريخ', 'طريقة الدفع', 'نقد', 'العملة', 'ملخص المعاملة', 'إجمالي المبلغ', 'المدفوع حتى الآن', 'الرصيد المستحق']
        : ['Status', 'Paid', 'Date', 'Payment Method', 'Cash', 'Currency', 'Transaction Summary', 'Total Amount', 'Paid So Far', 'Amount Left'];
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width:320,height:640}});
    page.setDefaultTimeout(5000);
    const origin = 'http://127.0.0.1:57526';
    await page.route('**/*', route => route.abort());
    await page.setContent(
        '<!doctype html><html lang="'+locale+'" dir="'+(ar?'rtl':'ltr')+'"><body class="studio">' +
        '<div class="application"><main class="canvas"><div class="finance-record">' +
        '<dl class="fr-context">' +
        '<div><dt>'+labels[0]+'</dt><dd>'+labels[1]+'</dd></div>' +
        '<div><dt>'+labels[2]+'</dt><dd>23/12/2026</dd></div>' +
        '<div><dt>'+labels[3]+'</dt><dd>'+labels[4]+'</dd></div>' +
        '<div><dt>'+labels[5]+'</dt><dd>ILS</dd></div>' +
        '</dl>' +
        '<section class="fr-panel fr-settlement"><h2>'+labels[6]+'</h2><dl class="fr-position">' +
        '<div><dt>'+labels[7]+'</dt><dd dir="ltr">200.00 ILS</dd></div>' +
        '<div><dt>'+labels[8]+'</dt><dd dir="ltr">200.00 ILS</dd></div>' +
        '<div><dt>'+labels[9]+'</dt><dd dir="ltr">0.00 ILS</dd></div>' +
        '</dl></section>' +
        '<section class="fr-panel"><div class="fr-person"><div class="fr-avatar">KS</div><div>Kareem Saeed</div></div></section>' +
        '</div></main></div></body></html>'
    );
    for (const name of ['studio-theme','studio-scale','studio','studio-forms','studio-finance-record','studio-controls']) {
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    }
    for (const [width, height, enlarged] of [[1366, 768, false], [390, 844, false], [320, 640, true]]) {
        await page.setViewportSize({width, height});
        const state = await page.evaluate(async large => {
            document.documentElement.style.fontSize = large ? '200%' : '';
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            const ctx = document.querySelector('.fr-context');
            const ctxRect = ctx.getBoundingClientRect();
            const dds = [...ctx.querySelectorAll('dd')];
            const dateDd = dds[1];
            const dateRange = document.createRange();
            dateRange.selectNodeContents(dateDd);
            const dateLines = [...dateRange.getClientRects()].filter(r => r.width > 0);
            const amountDd = document.querySelector('.fr-position dd');
            const amtRange = document.createRange();
            amtRange.setStart(amountDd.firstChild, 0);
            amtRange.setEnd(amountDd.firstChild, 6); // "200.00"
            const amtLines = [...amtRange.getClientRects()].filter(r => r.width > 0);
            const avatar = document.querySelector('.fr-avatar');
            const avRange = document.createRange();
            avRange.selectNodeContents(avatar);
            const avLines = [...avRange.getClientRects()].filter(r => r.width > 0);
            return {
                docOverflow: document.documentElement.scrollWidth - innerWidth,
                ctxOverflow: ctx.scrollWidth - ctx.clientWidth,
                ddOutside: dds.some(el => {
                    const r = el.getBoundingClientRect();
                    return r.left < ctxRect.left - 1 || r.right > ctxRect.right + 1;
                }),
                dateSingleLine: dateLines.length > 0 && dateLines.every(r => Math.abs(r.top - dateLines[0].top) < 2),
                amtSingleLine: amtLines.length > 0 && amtLines.every(r => Math.abs(r.top - amtLines[0].top) < 2),
                avatarSingleLine: avLines.length > 0 && avLines.every(r => Math.abs(r.top - avLines[0].top) < 2),
                ctxClipped: getComputedStyle(ctx).overflowX === 'hidden' || getComputedStyle(ctx).overflowX === 'clip',
            };
        }, enlarged);
        assert.ok(state.docOverflow <= 1, `Finance record overflow ${locale} ${width}${enlarged?'@200%':''}: ${JSON.stringify(state)}`);
        assert.ok(state.ctxOverflow <= 1 && !state.ddOutside, `fr-context overflow/outside ${locale} ${width}${enlarged?'@200%':''}: ${JSON.stringify(state)}`);
        assert.equal(state.ctxClipped, false, `fr-context must not clip overflow ${locale} ${width}`);
        assert.equal(state.dateSingleLine, true, `Date split mid-value ${locale} ${width}${enlarged?'@200%':''}`);
        assert.equal(state.amtSingleLine, true, `Amount split mid-value ${locale} ${width}${enlarged?'@200%':''}`);
        assert.equal(state.avatarSingleLine, true, `Avatar split ${locale} ${width}${enlarged?'@200%':''}`);
    }
    await page.close();
    console.log(locale, 'finance record 1366/390/320@200% reflow passed');
}

async function checkTransferReversalReflow(browser, locale) {
    const ar = locale === 'ar';
    const labels = ar
        ? ['التاريخ', 'نوع التحويل', 'من حساب', 'إلى حساب', 'المبلغ', 'ملاحظات', 'الحالة', 'الإجراءات', 'عكس التحويل', 'سبب العكس', 'مراجعة العكس', 'تحويل داخلي', 'نقد الصندوق', 'الرصيد البنكي', 'ساري']
        : ['Date', 'Transfer Type', 'From Account', 'To Account', 'Amount', 'Notes', 'Status', 'Actions', 'Reverse transfer', 'Reason for reversal', 'Review reversal', 'Internal Transfer', 'Cash Box', 'Bank', 'Active'];
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width:1366, height:768}});
    page.setDefaultTimeout(5000);
    await page.setContent(
        '<!doctype html><html lang="'+locale+'" dir="'+(ar?'rtl':'ltr')+'"><body class="studio">' +
        '<div class="application"><main class="canvas"><div class="record-workspace">' +
        '<section class="record-panel"><header><h2>Recent transfers</h2></header>' +
        '<table data-stack-records class="studio-grid treasury-transfers-table" data-grid-widths="11,17,13,13,11,12,11,12">' +
        '<thead><tr>' + labels.slice(0, 8).map(h => '<th scope="col">'+h+'</th>').join('') + '</tr></thead>' +
        '<tbody><tr>' +
        '<td><bdi dir="ltr">2026-12-23</bdi></td>' +
        '<td>'+labels[11]+'</td>' +
        '<td>'+labels[12]+'</td>' +
        '<td>'+labels[13]+'</td>' +
        '<td><bdi dir="ltr">120.00 ILS</bdi></td>' +
        '<td><bdi>Synthetic transfer</bdi></td>' +
        '<td><span>'+labels[14]+'</span></td>' +
        '<td><details class="transfer-reverse-disclosure">' +
        '<summary>'+labels[8]+'</summary>' +
        '<form method="post" action="/finance/transfers/1/reverse" class="studio-form transfer-reverse-form">' +
        '<div class="transfer-reverse-field">' +
        '<label for="reverse-reason-1">'+labels[9]+'</label>' +
        '<input id="reverse-reason-1" type="text" name="reason" dir="auto" maxlength="240" required>' +
        '</div>' +
        '<div class="transfer-reverse-actions">' +
        '<button type="submit" class="button secondary">'+labels[10]+'</button>' +
        '</div></form></details></td>' +
        '</tr></tbody></table></section></div></main></div></body></html>'
    );
    for (const name of ['studio-theme','studio-scale','studio','studio-workspace','studio-forms','studio-reports','studio-controls']) {
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    }
    await page.addScriptTag({path:'public/assets/js/studio-grid.js'});
    await page.evaluate(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))));

    for (const [width, height, enlarged] of [[1366, 768, false], [820, 1180, false], [390, 844, false], [320, 640, true]]) {
        await page.setViewportSize({width, height});
        const summary = page.locator('table details > summary').first();
        await summary.focus();
        await page.keyboard.press('Enter');
        const state = await page.evaluate(async large => {
            document.documentElement.style.fontSize = large ? '200%' : '';
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            const details = document.querySelector('table details');
            const panel = details.closest('section.record-panel');
            const scroll = details.closest('.grid-scroll');
            const cell = details.closest('.grid-cell') || details.closest('td');
            const form = details.querySelector('form');
            const label = form.querySelector('label');
            const input = form.querySelector('input[name="reason"]');
            const btn = form.querySelector('button[type="submit"]');
            const boundsOf = el => {
                const r = el.getBoundingClientRect();
                return {left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width};
            };
            const panelRect = boundsOf(panel);
            const cellRect = boundsOf(cell);
            const row = details.closest('tr');
            const statusCell = row.cells[row.cells.length - 2];
            const rowEnd = getComputedStyle(row).direction === 'rtl' ? 'left' : 'right';
            const controls = [label, input, btn].map(el => ({
                tag: el.tagName,
                rect: boundsOf(el),
                clippedByPanel: el.getBoundingClientRect().left < panelRect.left - 1 || el.getBoundingClientRect().right > panelRect.right + 1 || el.getBoundingClientRect().bottom > panelRect.bottom + 1,
                clippedByCell: el.getBoundingClientRect().left < cellRect.left - 1 || el.getBoundingClientRect().right > cellRect.right + 1 || el.getBoundingClientRect().bottom > cellRect.bottom + 1,
                textOverflow: el.tagName === 'BUTTON' || el.tagName === 'LABEL' ? el.scrollWidth - el.clientWidth : 0,
            }));
            return {
                open: details.open,
                statusEndGap: Math.abs(boundsOf(row)[rowEnd] - boundsOf(statusCell)[rowEnd]),
                docOverflow: document.documentElement.scrollWidth - innerWidth,
                scrollOverflow: scroll ? scroll.scrollWidth - scroll.clientWidth : 0,
                panelRect,
                cellRect,
                inputWidth: input.getBoundingClientRect().width,
                labelForMatch: label.htmlFor === input.id && label.textContent.trim().length > 0,
                hasPlaceholder: Boolean(input.getAttribute('placeholder')),
                btnRect: boundsOf(btn),
                controls,
            };
        }, enlarged);
        const tag = `${locale} ${width}x${height}${enlarged ? '@200%' : ''}`;
        if (width === 1366) assert.ok(state.statusEndGap <= 1, `Expanded transfer leaves a gap after status (${tag})`);
        assert.equal(state.open, true, `Transfer reversal did not open via keyboard (${tag})`);
        assert.equal(state.labelForMatch, true, `Transfer reversal label not associated with input (${tag})`);
        assert.equal(state.hasPlaceholder, false, `Transfer reversal input must omit truncating placeholder (${tag})`);
        assert.ok(state.docOverflow <= 1, `Transfer reversal doc overflow (${tag}): ${JSON.stringify(state)}`);
        assert.ok(state.scrollOverflow <= 1, `Transfer reversal table horizontal overflow (${tag}): ${JSON.stringify(state)}`);
        for (const c of state.controls) {
            assert.equal(c.clippedByPanel, false, `Control ${c.tag} clipped by panel (${tag}): ${JSON.stringify(c)} vs ${JSON.stringify(state.panelRect)}`);
            assert.equal(c.clippedByCell, false, `Control ${c.tag} clipped by cell (${tag}): ${JSON.stringify(c)} vs ${JSON.stringify(state.cellRect)}`);
            assert.ok(c.textOverflow <= 1, `Control ${c.tag} text clipped (${tag}): ${JSON.stringify(c)}`);
        }
        assert.ok(state.inputWidth >= 140, `Reason input too narrow (${tag}): ${state.inputWidth}`);
        await summary.focus();
        await page.keyboard.press('Enter');
        const closed = await page.evaluate(() => !document.querySelector('table details').open);
        assert.equal(closed, true, `Transfer reversal did not close via keyboard (${tag})`);
    }
    await page.close();
    console.log(locale, 'transfer reversal 1366/820/390/320@200% reflow passed');
}

async function checkMoneyOverviewSummaryReflow(browser, locale) {
    const ar = locale === 'ar';
    const items = ar
        ? [
            ['الأموال المستلمة', '01/12/2026 · 23/12/2026', '2,330.00 ILS'],
            ['الأموال المدفوعة', '01/12/2026 · 23/12/2026', '130.00 ILS'],
            ['الأموال المسجلة', 'حتى 23/12/2026', '2,200.00 ILS'],
            ['مستحقات على المرضى', 'حتى 23/12/2026', '11,610.00 ILS'],
            ['مستحقات على العيادة', 'حتى 23/12/2026', '0.00 ILS'],
        ]
        : [
            ['Money received', '01/12/2026 · 23/12/2026', '2,330.00 ILS'],
            ['Money paid', '01/12/2026 · 23/12/2026', '130.00 ILS'],
            ['Recorded funds', 'As of 23/12/2026', '2,200.00 ILS'],
            ['Patients owe', 'As of 23/12/2026', '11,610.00 ILS'],
            ['Clinic owes', 'As of 23/12/2026', '0.00 ILS'],
        ];
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width:1366, height:768}});
    page.setDefaultTimeout(5000);
    await page.setContent(
        '<!doctype html><html lang="'+locale+'" dir="'+(ar?'rtl':'ltr')+'"><body class="studio">' +
        '<div id="application" class="application clinic-shell with-dock"><div id="studio-workspace" class="workspace">' +
        '<main id="main" class="canvas"><div class="money-workspace money-overview">' +
        '<section class="money-summary-panel" aria-labelledby="money-overview-title">' +
        '<header><h2 id="money-overview-title">'+(ar?'ملخص مالية العيادة':'Clinic finances')+'</h2></header>' +
        '<dl>' + items.map(([label, date, amount]) =>
            '<div><dt>'+label+'<small class="money-summary-date">'+date+'</small></dt><dd dir="ltr">'+amount+'</dd></div>'
        ).join('') + '</dl>' +
        '</section></div></main></div></div></body></html>'
    );
    for (const name of ['studio-theme','studio-scale','studio','studio-workspace','studio-money']) {
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    }
    for (const [width, height, enlarged, expectedCols] of [[1366, 768, false, 5], [390, 844, false, 2], [320, 640, true, 1]]) {
        await page.setViewportSize({width, height});
        const state = await page.evaluate(async large => {
            document.documentElement.style.fontSize = large ? '200%' : '';
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            const panel = document.querySelector('.money-summary-panel');
            const dl = panel.querySelector('dl');
            const cards = [...dl.children];
            const cols = getComputedStyle(dl).gridTemplateColumns.trim().split(/\s+/).length;
            const range = document.createRange();
            const textViolations = [];
            const cardOverflows = [];
            for (const card of cards) {
                const cr = card.getBoundingClientRect();
                const dd = card.querySelector('dd');
                if (card.scrollWidth > card.clientWidth + 1 || dd.scrollWidth > dd.clientWidth + 1) {
                    cardOverflows.push({text: dd.textContent.trim(), cardSw: card.scrollWidth, cardCw: card.clientWidth, ddSw: dd.scrollWidth, ddCw: dd.clientWidth});
                }
                for (const el of [card.querySelector('dt'), card.querySelector('.money-summary-date'), dd]) {
                    if (!el) continue;
                    for (const child of el.childNodes) {
                        if (child.nodeType !== 3 || !child.nodeValue.trim()) continue;
                        range.selectNodeContents(child);
                        for (const tr of range.getClientRects()) {
                            if (tr.left < cr.left - 1 || tr.right > cr.right + 1 || tr.left < -1 || tr.right > innerWidth + 1) {
                                textViolations.push({text: child.nodeValue.trim(), left: Math.round(tr.left*10)/10, right: Math.round(tr.right*10)/10, cardLeft: Math.round(cr.left*10)/10, cardRight: Math.round(cr.right*10)/10, innerWidth});
                                break;
                            }
                        }
                    }
                }
            }
            const beforeX = document.scrollingElement.scrollLeft;
            window.scrollTo(50, 0);
            const scrolledX = window.scrollX;
            window.scrollTo(0, 0);
            return {
                cols,
                docOverflow: document.documentElement.scrollWidth - innerWidth,
                bodyOverflow: document.body.scrollWidth - innerWidth,
                panelOverflow: panel.scrollWidth - panel.clientWidth,
                dlOverflow: dl.scrollWidth - dl.clientWidth,
                scrolledX,
                beforeX,
                cardOverflows,
                textViolations,
            };
        }, enlarged);
        const tag = `${locale} ${width}x${height}${enlarged ? '@200%' : ''}`;
        assert.ok(state.docOverflow <= 1, `Money summary doc overflow (${tag}): ${JSON.stringify(state)}`);
        assert.ok(state.bodyOverflow <= 1, `Money summary body overflow (${tag}): ${JSON.stringify(state)}`);
        assert.equal(state.scrolledX, 0, `Money summary horizontally scrollable (${tag}): ${JSON.stringify(state)}`);
        assert.ok(state.panelOverflow <= 1, `Money summary panel overflow (${tag}): ${JSON.stringify(state)}`);
        assert.ok(state.dlOverflow <= 1, `Money summary dl overflow (${tag}): ${JSON.stringify(state)}`);
        assert.deepEqual(state.cardOverflows, [], `Money summary card/dd overflow (${tag}): ${JSON.stringify(state.cardOverflows)}`);
        assert.deepEqual(state.textViolations, [], `Money summary text outside bounds (${tag}): ${JSON.stringify(state.textViolations)}`);
        assert.equal(state.cols, expectedCols, `Money summary column count mismatch (${tag}): ${state.cols} !== ${expectedCols}`);
    }
    await page.close();
    console.log(locale, 'money overview summary 1366/390/320@200% reflow passed');
}

(async () => {
    const browser = await launchOfflineBrowser();
    try {
        for (const locale of ['en','ar']) {
            for (const width of [390,1366]) await check(browser, locale, width);
            await checkReviewReference(browser, locale);
            await checkRefund(browser, locale);
            await checkMetadataActions(browser, locale);
            await checkFinanceRecordReflow(browser, locale);
            await checkTransferReversalReflow(browser, locale);
            await checkMoneyOverviewSummaryReflow(browser, locale);
        }
    } finally { await browser.close(); }
})();
