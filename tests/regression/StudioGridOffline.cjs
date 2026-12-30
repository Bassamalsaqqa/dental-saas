// Exercise a populated, scrollable Studio table without contacting an application.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');

async function check(browser, lang, width) {
    const ar = lang === 'ar', name = ar ? 'الإجراء' : 'Procedure';
    const full = (ar ? 'مراجعة الإجراء والمتابعة ' : 'Procedure and follow up ').repeat(6).trim();
    const page = await browser.newPage({offline:true,serviceWorkers:'block',viewport:{width,height:844}});
    page.setDefaultTimeout(6000);
    const errors = [];
    page.on('pageerror',error => errors.push(error.message));
    const trace = await page.context().newCDPSession(page);
    await trace.send('Performance.enable');
    const layouts = async () => (await trace.send('Performance.getMetrics')).metrics.find(x=>x.name==='LayoutCount').value;
    const row = '<tr><td><time>'+full+'</time></td><td><strong>50</strong></td><td>OK</td>' +
        '<td><a href="#next">25</a></td><td><input size="3"></td><td><button>Open</button></td></tr>';
    const frame = () => page.evaluate(() => new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done()))));
    await page.setContent('<!doctype html><html lang="'+lang+'" dir="'+(ar?'rtl':'ltr')+'"><body class="studio"><main id="main">' +
        '<table class="studio-grid" aria-label="Records" data-grid-widths="26,12,12,10,20,20"><thead><tr><th>'+name+'</th>'+
        '<th>1</th><th>2</th><th>3</th><th>4</th><th>5</th></tr></thead><tbody>'+row.repeat(100)+
        '<tr hidden><td>Later</td></tr><tr><td colspan="6">Tail</td></tr></tbody></table></main></body></html>');
    for (const name of ['studio','studio-theme','studio-workspace','studio-scale','studio-controls']) await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    await frame();
    await page.addScriptTag({path:'public/assets/js/studio.js'});
    const selected = page.locator('tbody tr:nth-child(3) a');
    await selected.focus();
    const before = await layouts();
    await page.addScriptTag({path:'public/assets/js/studio-grid.js'});
    await frame();
    const count = (await layouts()) - before;
    const timing = await page.evaluate(()=>Math.round(StudioGrid.metrics.totalMs));
    console.log(lang,width,'100x6 grid layouts',count,'preparation ms',timing);
    assert(await selected.evaluate(el => document.activeElement === el), 'Restored directory row keeps focus when its table is wrapped');
    assert.equal(await page.locator('tbody td > .grid-cell').count(),600);
    assert.equal(await page.locator('tr[hidden] .grid-cell,[colspan] .grid-cell').count(),0);
    assert.equal(await page.locator('tbody td:first-child .grid-cell-reader').count(),100);
    assert.equal(await page.locator('td:has(input) .grid-cell-reader,td:has(button:not(.grid-cell-reader)) .grid-cell-reader').count(),0);
    await page.evaluate(()=>StudioGrid.refresh());
    await frame();
    assert.equal(await page.locator('.grid-cell .grid-cell,.grid-scroll .grid-scroll').count(),0);
    const first = page.locator('tbody tr:first-child .grid-cell-reader').first();
    assert((await first.getAttribute('aria-label')).includes(name));
    await first.focus();
    await page.keyboard.press('Enter');
    await page.locator('dialog[open]').waitFor();
    assert.equal(await page.locator('dialog p').textContent(),full);
    await page.keyboard.press('Escape');
    await page.locator('tbody tr:first-child .grid-cell-reader:focus').waitFor();
    await first.evaluate(button => {
        button.click();
        document.querySelector('dialog').close();
        document.querySelector('tbody tr:nth-child(3) a').focus();
    });
    await frame();
    assert(await selected.evaluate(el => document.activeElement === el), 'A delayed close cannot reclaim the previous row');
    await page.locator('tr[hidden]').evaluate(row=>row.hidden=false);
    await page.locator('tr:nth-last-child(2) .grid-cell').waitFor();
    assert.deepEqual(errors,[]);
    await page.close();
    return count;
}

async function checkRecords(browser, lang) {
    const ar = lang === 'ar';
    const labels = ar ? ['الرقم','المريض','الإجراءات'] : ['Number','Patient','Actions'];
    const open = ar ? 'فتح السجل' : 'Open record';
    const patient = ar ? 'اسم تجريبي طويل للمريض' : 'Long example patient name';
    const page = await browser.newPage({offline:true,serviceWorkers:'block',viewport:{width:1366,height:844}});
    page.setDefaultTimeout(6000);
    const errors = [];
    page.on('pageerror',error => errors.push(error.message));
    const row = id => `<tr ${id === 103 ? 'hidden' : ''}><td>${id}</td><td><strong>${patient} ${id}</strong></td>
        <td><a class="button secondary" data-record-link href="#record-${id}">${open}</a></td></tr>`;
    await page.setContent(`<!doctype html><html lang="${lang}" dir="${ar?'rtl':'ltr'}"><body class="studio">
        <main id="main" class="canvas"><section class="records-surface">
        <table class="studio-grid directory-table records-nav-table" data-stack-records data-grid-widths="20,55,25">
        <thead><tr><th scope="col" aria-sort="descending"><button type="button">${labels[0]}</button></th>
        <th scope="col">${labels[1]}</th><th scope="col">${labels[2]}</th></tr></thead>
        <tbody>${row(102)}${row(101)}${row(103)}</tbody></table></section></main>
        <script id="records-config" type="application/json">{}</script></body></html>`);
    for (const name of ['studio','studio-theme','studio-workspace','studio-scale','studio-directory','studio-records','studio-controls'])
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    // Lists own sorting. Bind the fixture's two-row sort before grid enhancement moves the controls.
    const original = await page.evaluateHandle(() => {
        const table = document.querySelector('table'), body = table.tBodies[0];
        const sort = table.querySelector('button'), action = body.rows[1].querySelector('a');
        sort.addEventListener('click', () => {
            body.prepend(body.rows[1]);
            sort.closest('th').setAttribute('aria-sort','ascending');
        }, {once:true});
        return {table, sort, action, rows:[...body.rows]};
    });
    for (const name of ['studio','studio-records','studio-controls','studio-grid'])
        await page.addScriptTag({path:'public/assets/js/'+name+'.js'});
    await page.locator('.record-scroll tbody tr:nth-child(2) .grid-cell').first().waitFor();
    const sort = page.getByRole('button',{name:labels[0],exact:true});
    const action = page.getByRole('link',{name:open,exact:true}).first();
    let visibleRows = 2;
    await sort.focus();
    for (const [width,scale] of [[390,100],[320,100],[320,200],[390,200],[1366,100]]) {
        const step = `${lang} ${width}px ${scale}%`;
        await page.setViewportSize({width,height:844});
        await page.evaluate(scale => {
            document.documentElement.style.fontSize = scale+'%';
            return new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done())));
        },scale);
        await sort.click({trial:true});
        if (width === 390 && scale === 100) {
            await page.keyboard.press('Enter');
            assert.equal(await page.locator('th').first().getAttribute('aria-sort'),'ascending',step);
            assert.equal(await action.getAttribute('href'),'#record-101',step);
            assert(await sort.evaluate(button=>button === document.activeElement),step+' sort keeps focus');
            await page.keyboard.press('Tab');
        }
        if (width === 320 && scale === 200) {
            await page.locator('tbody tr[hidden]').evaluate(row=>row.hidden=false);
            await page.locator('tbody tr:last-child .grid-cell').first().waitFor();
            visibleRows++;
        }
        assert(await original.evaluate(({table,sort,action,rows}) =>
            table === document.querySelector('table') && table.contains(sort) && rows.every(row=>table.contains(row))
            && table.tBodies[0].rows[0] === rows[1] && rows[1].contains(action) && action === document.activeElement
        ),step+' preserves native rows, sort button and focused action');
        const stacked = width < 1366;
        const layout = await page.locator('.record-scroll').evaluate(scroll => {
            const table = scroll.querySelector('table'), cells = [...table.querySelectorAll('tbody tr:not([hidden]) td')];
            const overflow = [document.documentElement,scroll,...cells,...table.querySelectorAll('a,button,.grid-cell')]
                .filter(el=>el.scrollWidth > el.clientWidth+1).map(el=>[el.className || el.tagName,el.scrollWidth-el.clientWidth]);
            return {display:getComputedStyle(table).display, row:getComputedStyle(table.tBodies[0].rows[0]).display,
                labels:cells.map(td=>td.dataset.fieldLabel),
                visible:cells.every(td=>getComputedStyle(td,'::before').content === JSON.stringify(td.dataset.fieldLabel)
                    && getComputedStyle(td,'::before').display !== 'none'), overflow};
        });
        assert.equal(layout.display,stacked?'grid':'table',step);
        assert.equal(layout.row,stacked?'grid':'table-row',step);
        assert.equal(await page.getByRole('cell').count(),visibleRows*labels.length,step);
        assert.deepEqual(layout.labels,Array(visibleRows).fill(labels).flat(),step);
        if (stacked) assert(layout.visible,step+' shows the column labels');
        assert.deepEqual(layout.overflow,[],step);
        await action.click({trial:true});
        if (width === 320 && scale === 200) {
            await action.evaluate(link=>link.addEventListener('click',event=>{
                event.preventDefault();
                link.dataset.opened = link.hash;
            },{once:true}));
            await page.keyboard.press('Enter');
            assert.equal(await action.getAttribute('data-opened'),'#record-101',step+' opens the sorted record');
        }
    }
    assert.deepEqual(errors,[]);
    await page.close();
}

// Use the actual ALL registry and paid invoice views, including permission-dependent actions.
// Only mount the relevant panel. The surrounding page scripts and submit handlers stay inert.
function renderPanel(lang, invoice) {
    const args = invoice ? ['-r', `
        ob_start();
        require 'tests/_support/fixtures/FinanceReceiptPresenter.php';
        ob_end_clean();
        (new class extends ReceiptView {
            public function paidInvoice() {
                $examination = null;
                $patient = ['id'=>42, 'first_name'=>'Demo', 'last_name'=>'One', 'patient_id'=>'F-42'];
                $booked_unit = 'ILS';
                $net_cash = $paid_total = 100;
                $finance = ['id'=>17, 'transaction_id'=>'SYN-17', 'transaction_date'=>'2026-12-18',
                    'transaction_type'=>'invoice', 'currency'=>'ILS', 'amount'=>100, 'discount_amount'=>0,
                    'tax_amount'=>0, 'amount_paid'=>100, 'payment_method'=>'cash', 'payment_status'=>'paid'];
                $payments = [['id'=>3107, 'type'=>'payment', 'payment_method'=>'cash', 'payment_date'=>'2026-12-18',
                    'amount'=>100, 'amount_original'=>100, 'currency'=>'ILS', 'booked_unit'=>'ILS',
                    'liquidity_account'=>'safe_cash', 'creator_first_name'=>'Demo']];
                $liquidity_account_options = ['safe_cash'=>lang('Finance.liquidityAccount.safe_cash')];
                $receipt_balances = [3107=>0];
                $can_reverse = true;
                $voidable = $reversible = [3107=>['amount'=>100]];
                include APPPATH.'Views/finance/show.php';
            }
        })->paidInvoice();
    `,lang,'invoice'] : ['tests/_support/fixtures/PatientWorkflowPresenter.php',lang,'visit-all','all','cancelled'];
    return execFileSync('php',args,{encoding:'utf8',timeout:5000});
}

async function checkPanel(browser, lang, invoice) {
    const ar = lang === 'ar';
    const page = await browser.newPage({offline:true,serviceWorkers:'block',viewport:{width:1366,height:844}});
    page.setDefaultTimeout(3000);
    const errors = [];
    page.on('pageerror',error=>errors.push(error.message));
    await page.setContent(`<!doctype html><html lang="${lang}" dir="${ar?'rtl':'ltr'}"><body class="studio">
        <div class="application clinic-shell"><div class="workspace"><main id="main" class="canvas"></main></div></div>
        <template>${renderPanel(lang,invoice)}</template></body></html>`);
    await page.evaluate(invoice => {
        const source = document.querySelector('template').content, main = document.querySelector('main');
        if (invoice) {
            const record = document.createElement('div');
            record.className = 'finance-record';
            record.append(source.querySelector('#payment-history').closest('.fr-panel'));
            main.append(record);
        } else main.append(source.querySelector('.visit-registry'),source.querySelector('#records-config'));
    },invoice);
    const styles = invoice ? ['finance-record'] : ['create-dialog','forms','directory','records','care'];
    for (const name of ['studio','studio-theme','studio-workspace','studio-scale',...styles.map(s=>'studio-'+s),'studio-security','studio-controls'])
        await page.addStyleTag({path:'public/assets/css/'+name+'.css'});
    for (const name of ['studio',...(invoice?[]:['studio-records']),'studio-controls','studio-grid'])
        await page.addScriptTag({path:'public/assets/js/'+name+'.js'});
    const region = page.locator('.record-scroll');
    await region.waitFor();
    const identity = invoice ? (ar?'التاريخ':'Date') : (ar?'المريض':'Patient');
    assert.equal(await region.locator('tbody td').first().getAttribute('data-field-label'),identity);
    assert.equal(await region.locator('tbody td').last().getAttribute('data-field-label'),ar?'الإجراءات':'Actions');
    if (invoice) {
        assert.equal(await region.locator('#receipt-3107 td:first-child > .grid-cell > bdi:first-child').innerText(),'2026-12-18');
        assert.equal(await region.locator('#receipt-3107 td:first-child bdi[dir=ltr]').innerText(),'#3107');
    }
    const actions = invoice ? [
        ['.receipt-copy[href="/finance/17/invoice?receipt=3107"]',ar?'عرض الإيصال':'Open receipt'],
        ['[data-finance-void-payment="3107"]',ar?'إلغاء دفعة سُجّلت بالخطأ':'Cancel mistaken payment']
    ] : [
        ['[data-record-link][href*="appointment/301"]',ar?'Demo One APT-301 · عرض':'Demo One APT-301 · View'],
        ['.visit-rebook[href*="rebook_from=301"]',ar?'حجز موعد بديل':'Book a replacement'],
        ['.care-actions a[href*="appointment/301/edit"]',ar?'تعديل':'Edit'],
        ['[data-clinical-print] button',ar?'طباعة':'Print']
    ];
    for (const width of [1366,390,320]) for (const scale of [100,200]) {
        const step = `${invoice?'invoice':'visits'} ${lang} ${width}px ${scale}%`;
        await page.setViewportSize({width,height:844});
        await page.evaluate(scale=>{
            document.documentElement.style.fontSize = scale+'%';
            return new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done())));
        },scale);
        const layout = await region.evaluate(scroll => {
            const table = scroll.querySelector('table'), cells = [...table.tBodies[0].rows[0].cells];
            const labels = [...table.tHead.rows[0].cells].map(th=>th.textContent.trim());
            const stacked = getComputedStyle(table).display === 'grid';
            const missing = cells.filter((cell,i)=>{
                const label = getComputedStyle(cell,'::before');
                return !labels[i] || cell.dataset.fieldLabel !== labels[i] || (stacked &&
                    (label.display === 'none' || label.content !== JSON.stringify(labels[i])));
            }).map(cell=>cell.cellIndex);
            const overflow = [document.documentElement,scroll,table,...cells,...table.querySelectorAll('.grid-cell')]
                .filter(el=>el.scrollWidth > el.clientWidth+1).map(el=>[el.className || el.tagName,el.scrollWidth-el.clientWidth]);
            return {stacked,columns:cells.length,missing,overflow};
        });
        assert.deepEqual(layout,{stacked:width < 1366 || scale === 200,columns:invoice?10:6,missing:[],overflow:[]},step);
        await region.focus();
        for (const [selector,text] of actions) {
            // Full-value readers may also be in the tab sequence. Never focus the action directly.
            for (let i=0; i<=layout.columns; i++) {
                await page.keyboard.press('Tab');
                if (!await page.locator('.grid-cell-reader:focus').count()) break;
            }
            const target = region.locator(selector);
            assert.equal(await region.locator(selector+':focus').count(),1,step+' Tab reaches '+text);
            assert((await target.innerText()).replace(/\s+/g,' ').includes(text),step+' visible text '+text);
            const blocked = await target.evaluate(el=>{
                el.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'});
                const box = el.getBoundingClientRect(), scroll = el.closest('.record-scroll');
                if (scroll.scrollLeft || window.scrollX || box.left < -1 || box.right > innerWidth+1) return 'sideways scroll';
                for (const part of [el,...el.querySelectorAll('strong,small,bdi')]) {
                    if (!part.clientWidth || getComputedStyle(part).display === 'none') continue;
                    if (part.scrollWidth > part.clientWidth+1 || part.scrollHeight > part.clientHeight+1)
                        return 'clipped '+part.textContent.trim();
                }
                for (const x of [box.left+5,box.left+box.width/2,box.right-5])
                    for (const y of [box.top+5,box.top+box.height/2,box.bottom-5])
                        if (!el.contains(document.elementFromPoint(x,y))) return 'obscured';
                return null;
            });
            assert.equal(blocked,null,step+' '+text+' '+blocked);
        }
    }
    assert.deepEqual(errors,[]);
    await page.close();
}

(async()=>{
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true});
    try {
        const samples = [];
        for (const lang of ['en','ar']) for (const width of [1366,390]) samples.push(await check(browser,lang,width));
        assert(Math.max(...samples) < 15, 'Layout should not run once per grid cell');
        for (const lang of ['en','ar']) await checkRecords(browser,lang);
        for (const lang of ['en','ar']) for (const invoice of [false,true]) await checkPanel(browser,lang,invoice);
    } finally { await browser.close(); }
})();
