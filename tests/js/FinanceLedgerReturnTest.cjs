'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const script = name => fs.readFileSync(path.join(__dirname, '../../public/assets/js', name + '.js'), 'utf8');
const render = (locale, mode) => execFileSync('php', [
    path.join(__dirname, '../_support/fixtures/FinanceReceiptPresenter.php'), locale, mode
], {encoding:'utf8'});
const plain = html => html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();

for (const locale of ['en', 'ar']) {
    test(locale + ' reviewed invoice conceals the service and retains payment history', () => {
        assert.match(render(locale, 'ordinary-source'), /PrivateProcedure/);
        const reviewed = render(locale, 'review-source');
        assert.doesNotMatch(reviewed, /PrivateProcedure/);
        assert.match(reviewed, /href="#payment-history"/);
    });
    test(locale + ' identifies affected charges and preserves unrelated work', () => {
        const full = render(locale, 'charge-full');
        assert.match(plain(full), /#73 · 15\.00 ILS/);
        assert.match(full, locale === 'ar' ? /لم يُلغِ الدين/ : /did not cancel the debt/);
        assert.doesNotMatch(full, /\/corrections/);
        const mixed = render(locale, 'charge-mixed');
        assert.match(mixed, /Unaffected service/);
        assert.match(mixed, /corrections#issued-history/);
        assert.doesNotMatch(mixed, /charge=73/);
        const preview = render(locale, 'charge-preview');
        assert.equal(preview.match(/corrections\?charge=73%3A15.00#ic-line/g).length, 1);
        assert.doesNotMatch(preview, /charge=74/);
    });
    test(locale + ' one review action targets the uncertain payment and preserves missing evidence', () => {
        const ledger = render(locale, 'ledger-unknown');
        const label = locale === 'ar' ? 'مراجعة العملة' : 'Review currency';
        assert.equal(ledger.split('>' + label + '</a>').length, 2);
        assert.match(ledger, new RegExp('href="/finance/17#receipt-31" data-ledger-action="view"[^>]*>' + label));
        const selectedEvidence = render(locale, 'selected-unknown');
        assert.match(selectedEvidence, /href="[^"]*correct_receipt=31#currency-review"/);
        assert.match(selectedEvidence, /data-review-reference="SYN-17 \/ #31"/);
        assert.doesNotMatch(render(locale,'selected-same'), /#currency-review"/);
        const refund = plain(render(locale, 'unknown-refund').split('id="receipt-31"')[1].split('</section>')[0]);
        assert.match(refund, /10\.00 USD.*4\.00.*40\.00 (Unknown currency|عملة غير معروفة)/);
        const evidence = mode => plain(render(locale, mode).split('id="currency-review"')[1].split('</section>')[0]);
        assert.match(evidence('currency-fx'), /25\.00 USD.*4\.00/);
        assert.doesNotMatch(evidence('currency-missing'), /0\.00|1\.00|ILS/);
        assert.match(render(locale, 'selected-unknown'), locale === 'ar' ? /سعر الصرف المسجّل/ : /Recorded exchange rate/);
    });
    test(locale + ' removed-only ledger has a hidden no-match message for filters', () => {
        const html = render(locale, 'ledger-removed');
        assert.match(html, /data-ledger-empty[^>]*hidden>/);
        assert.match(html, locale === 'ar' ? /لا توجد سجلات مطابقة/ : /No matching records/);
    });
    test(locale + ' ledger sorts amounts numerically before pagination without sources', () => {
        const html = render(locale, 'ledger-amount');
        const ids = Array.from(html.matchAll(/data-ledger-row="settlement-(\d+)"/g), m => Number(m[1]));
        assert.deepEqual(ids, Array.from({length:100}, (_,i)=>131-i));
        assert.match(html, /data-without-source/);
        assert.match(html, /ledger_sort=4&amp;ledger_dir=asc.*ledger_page=2/);
    });
    const ar = locale === 'ar';
    const note = ar ? 'ملاحظة داخلية' : 'Internal note';
    test(locale + ' selected receipt distinguishes original, booked and reversible funds', () => {
        const facts = mode => plain(render(locale, mode).split('class="fr-selected-facts">')[1].split('</div>')[0]);
        const fx = facts('selected-fx');
        assert.match(fx, /10\.00 USD.*36\.00 ILS.*30\.00 ILS/);
        assert.match(fx, ar ? /المبلغ الأصلي 10\.00 USD/ : /Original Amount 10\.00 USD/);
        assert.match(fx, ar ? /المبلغ المتاح للإلغاء 30\.00 ILS/ : /Available to reverse 30\.00 ILS/);
        assert.equal(facts('selected-same').match(/36\.00 ILS/g).length, 1);
        assert.match(facts('selected'), ar ? /المبلغ الأصلي غير معروف.*10\.00 ILS/ : /Original Amount Unknown.*10\.00 ILS/);
        const unknown = facts('selected-unknown');
        assert.match(unknown, /10\.00 USD.*36\.00 (Unknown currency|عملة غير معروفة)/);
        assert.doesNotMatch(unknown, /ILS|30\.00/);
    });
    test(locale + ' invoice editor appends a note, ordinary payment edits still update the transaction', () => {
        const invoice = render(locale, 'edit-invoice');
        assert.ok(invoice.includes('<h1>' + note + '</h1>'));
        assert.match(invoice, /data-entry-submit>(Save internal note|حفظ الملاحظة الداخلية)<\/button>/);
        assert.match(render(locale, 'edit-payment'), /<h1>(Edit Transaction|تعديل المعاملة)<\/h1>.*data-entry-submit>(Update Transaction|تحديث المعاملة)/s);
    });
    test(locale + ' drawer edit action follows transaction type and permission', () => {
        const js = script('studio-money');
        const actionFor = (transaction_type, edit_mode, edit = true) => {
            const labels = [];
            vm.runInNewContext(js.slice(js.indexOf('function showTransaction('), js.indexOf('function showPartner('))
                + '\nshowTransaction(row, identity);', {
                row:{id:17,transaction_type,edit_mode}, identity:{append(){}}, status(){}, element(){}, facts(){},
                c:{base:'/finance',permissions:{edit}}, L:{edit:'edit', editDetailsOnly:'details', internalNote:note},
                ledgerRef:'', location:{href:'https://studio.invalid/finance'}, URL, URLSearchParams,
                action(label) {labels.push(label);}
            });
            return labels;
        };
        assert.deepEqual(actionFor('invoice'), [note]);
        assert.deepEqual(actionFor('invoice', '', false), []);
        assert.deepEqual(actionFor('payment', 'locked'), []);
        assert.deepEqual(actionFor('payment', 'details'), ['details']);
        assert.deepEqual(actionFor('payment'), ['edit']);
    });
}

test('two standalone refunds have distinct stable identities and a shared document link', () => {
    const html = render('en', 'ledger-refunds');
    assert.equal(html.match(/data-href="\/finance\/17#receipt-links"/g).length, 2);
    for (const id of [31,32]) assert.ok(html.includes('data-ledger-row="settlement-' + id + '"'));
});

test('Arabic ledger guidance uses the clinic filtering terminology', () => {
    const html = render('ar','ledger-refunds');
    assert.match(html,/id="ledger-pending"[^>]*>[^<]*الفلترة/);
    assert.match(html,/data-filter-failed="[^"]*الفلترة/);
    assert.doesNotMatch(html,/تصفية/);
});

// Exercise the actual delegated handlers, including an explicit Back with a fresh DOM.
function ledger({compact = false, stored = new Map(), ref = '', paged = false, draft, draftRef, alias = false, hidden = [], context = 'operator', send, proceed = false} = {}) {
    const listeners = {}, windowEvents = {}, focus = [], navigated = [];
    const location = new URL('https://studio.invalid/patient/42?tab=finances');
    location.assign = url => navigated.push(new URL(url));
    const bind = events => (name, fn) => (events[name] ??= []).push(fn);
    const emit = (events, name, event) => Promise.all((events[name] || []).map(fn => fn(event)));
    const control = (value = '') => ({value, defaultValue:value, addEventListener:bind(listeners)});
    const target = 'patient/42?tab=finances' + (paged ? '&ledger_sort=1&ledger_dir=desc' : '') + (ref ? '&history_ref=' + ref : '') + (paged ? '&ledger_page=2' : '');
    const panel = {dataset:{historyRef:ref, historyUrl:'/patient/42', historyReference:'/patient/42/history-reference'},querySelector(){return null;}};
    if (draft) panel.dataset.ledgerDraft = JSON.stringify(draft);
    location.href = 'https://studio.invalid/' + target + (draft ? '&ledger_draft=' + draftRef : '');
    if (alias) location.pathname='/patients/42';
    const ids = {'finances-tab':{id:'finances-tab'}, 'finances-content':panel,'ledger-pending':{hidden:true}, historySearch:control(ref ? 'applied' : ''), startDate:control(), endDate:control(),
        'ledger-pages':paged ? Object.assign(new EventTarget(), {
            dataset:{ledgerReturn:target},isConnected:true,setAttribute(){},removeAttribute(){}
        }) : null};
    const sort = {value:paged?'1-desc':'',options:[{value:'1-desc'}],dispatchEvent(){this.sorted=true;}};
    const table = {querySelector:()=>sort};
    const rows = [31,32].map(id => {
        const href = 'https://studio.invalid/finance/17?return_to=' + encodeURIComponent(target) + '#receipt-links';
        const row = {
            dataset:{href,ledgerRow:'settlement-'+id},closest:()=>table,
            querySelectorAll:()=>row.links,querySelector:()=>row.links[0],
            getClientRects:()=>hidden.includes(id)?[]:[{}]
        };
        row.links = ['view','correct'].map(action => ({
            href:action==='view'?href:href.replace('#','&correct=1#'),dataset:{ledgerAction:action},isConnected:true,
            getAttribute(name){return name==='href'?this.href:null;},
            matches:()=>true, getClientRects:row.getClientRects,hasAttribute:()=>false,
            setAttribute(){},removeAttribute(){},
            closest(selector){
                if(selector.includes('timeline'))return null;
                if(selector.includes('tr[')||selector.includes('data-ledger-row'))return row;
                if(selector==='#finances-content')return panel;
                return selector.startsWith('a') ? this : null;
            },
            focus(){focus.push([id,action]);},scrollIntoView(){}
        }));
        return row;
    });
    if (compact) ids['patient-section'] = Object.assign(new EventTarget(), {
        id:'patient-section', parentElement:{hidden:true,before(){}}, getClientRects:()=>[{}], options:[],
        add(option){this.options.push(option);}
    });
    const root = {dataset:{patientReturnBase:'patient/42'}, addEventListener:bind(listeners),
        querySelector(selector){return selector === '#patient-section' ? ids['patient-section'] : {};},
        querySelectorAll(selector){return selector==='.tab-button'?[{textContent:'Finances',dataset:{patientTab:'finances'},getAttribute:()=>'true'}]
            :selector==='[data-href]'?rows:rows.flatMap(r=>r.links);}};
    const document = {createElement:()=>Object.assign(new EventTarget(),{dataset:{},append(){}}),body:{style:{}}, addEventListener:bind(listeners), dispatchEvent:e=>emit(listeners,e.type,e), getElementById:id=>ids[id],
        querySelector:selector=>selector==='.patient-workspace'?root:{content:context},querySelectorAll:()=>[]};
    document.activeElement=document.body;
    const window = {location,addEventListener:bind(windowEvents),scrollTo(){},scrollY:50,StudioHeaders:{'X-Studio-Context':context},
        StudioCommand:{send},StudioDialogs:{confirm:async()=>proceed}};
    const history = fs.readFileSync(path.join(__dirname, '../../app/Views/patient/partials/history_runtime.php'), 'utf8');
    const filters = history.slice(history.indexOf('function isBoundedHistoryTab('), history.indexOf('function filterTable('));
    const clear = history.slice(history.indexOf('function clearFilters('), history.indexOf('function getSortableCellValue('));
    const navigation = history.slice(history.indexOf('function patientSectionTarget('), history.indexOf('function showTab('));
    const sorting = history.slice(history.indexOf('function sortPatientRecordTable('),history.indexOf('function initializePatientRecordTables('));
    vm.runInNewContext("let currentTab='finances';" + navigation + filters + clear + sorting + 'window.sortPatientRecordTable=sortPatientRecordTable;'
        + "window.applyHistoryFilters=applyHistoryFilters;window.clearFilters=clearFilters;"
        + script('studio-patient-sections'), {
        document,window,location,URL,URLSearchParams,Event,CustomEvent,requestAnimationFrame:fn=>fn(),MutationObserver:class {observe(){}},
        Option:class {constructor(text,value){this.text=text;this.value=value;}},
        sessionStorage:{setItem:(k,v)=>stored.set(k,v),getItem:k=>stored.get(k),removeItem:k=>stored.delete(k)}
    });
    return {rows,stored,navigated,ids,focus,sort,document,window,
        emit:name=>emit(listeners,name,{}),
        click: (i=0, extra={})=>emit(listeners,'click',{button:0,target:rows[1].links[i],preventDefault(){this.defaultPrevented=true;},...extra}),
        back:(persisted=false)=>emit(windowEvents,'pageshow',{persisted})};
}

test('return targets the second event and exact action even if the first is hidden', async () => {
    for (const hidden of [[],[31],[32]]) {
        const before = ledger();
        before.sort.value = '1-desc';
        await before.click(1);
        const after = ledger({stored:before.stored, hidden});
        await after.back();
        assert.deepEqual(after.focus,hidden.includes(32)?[]:[[32,'correct']]);
        assert.equal(after.sort.sorted,true);
    }
});

test('compact ledger restores from section navigation and respects active editing', async () => {
    for (const editing of [false, true]) {
        const before = ledger();
        await before.click(1);
        const after = ledger({stored:before.stored, compact:true});
        assert.equal(after.ids['patient-section'].options[0].value,'finances');
        after.document.activeElement = after.ids[editing ? 'historySearch' : 'patient-section'];
        await after.back();
        assert.deepEqual(after.focus, editing ? [] : [[32,'correct']]);
    }
});

test('removed history reopens on a same-record return and respects hidden matches', async () => {
    for (const hidden of [false,true]) {
        const before = ledger();
        const source = before.rows[1].links[0];
        source.dataset.removedRow = 'finance-17';
        source.closest = selector => selector.includes('data-removed-row') ? source
            : selector.startsWith('a') || selector === '#finances-content' ? source : null;
        await before.click();
        const after = ledger({stored:before.stored});
        const link = after.rows[1].links[0];
        const details = {hidden,open:false};
        link.dataset.removedRow = 'finance-17';
        link.style = {display:hidden ? 'none' : ''};
        link.closest = selector => selector.includes('details.ledger-removed') ? details : null;
        link.getClientRects = () => details.open ? [{}] : [];
        await after.back();
        assert.equal(details.open,!hidden);
        assert.deepEqual(after.focus,hidden ? [] : [[32,'view']]);
    }
});

test('a secondary action reopens before visibility and focus checks', async () => {
    const before = ledger();
    await before.click(1);
    const after = ledger({stored:before.stored});
    const link = after.rows[1].links[1];
    const details = {open:false};
    link.style = {};
    link.closest = selector => selector.includes('details.ledger-payment-actions') ? details : null;
    link.getClientRects = () => details.open ? [{}] : [];
    await after.back();
    assert.equal(details.open,true);
    assert.deepEqual(after.focus,[[32,'correct']]);
});

test('a filtered row keeps its secondary actions closed on return', async () => {
    const before = ledger();
    await before.click(1);
    const after = ledger({stored:before.stored, hidden:[32]});
    const link = after.rows[1].links[1];
    const details = {open:false};
    link.style = {};
    link.closest = selector => selector.includes('details.ledger-payment-actions') ? details : null;
    await after.back();
    assert.equal(details.open,false);
    assert.deepEqual(after.focus,[]);
});

test('an invalid clinic date keeps the user on the ledger before saving a return reference', async () => {
    const page = ledger({send:()=>assert.fail('invalid dates must not be posted')});
    page.window.validateClinicDates = () => false;
    page.ids.startDate.value = '2026-02-30';
    let prevented = false;
    await page.click(0, {preventDefault(){ prevented = true; }});
    assert.equal(prevented, true);
    assert.deepEqual(page.navigated, []);
});

test('a live search and clinic dates travel only in the POST, even without Enter', async () => {
    const ref = 'b'.repeat(32), sent = [];
    const before = ledger({ref:'a'.repeat(32),send:async (url,method,body) => {
        sent.push([url,method,Object.fromEntries(body)]);
        return {response:{ok:true},result:{history_ref:ref}};
    }});
    before.ids.historySearch.value=' طلب خاص ';
    before.ids.startDate.value='2026-10-01';
    before.ids.endDate.value='2026-10-07';
    await before.click();
    assert.deepEqual(sent,[['/patient/42/history-reference','POST',{
        q:'طلب خاص',start:'2026-10-01',end:'2026-10-07',rendered_context:'operator'
    }]]);
    assert.equal(before.navigated[0].searchParams.get('return_to'),'patient/42?tab=finances&history_ref='+ref);
    assert.equal(before.navigated[0].hash,'#receipt-links');
    assert.doesNotMatch(JSON.stringify([...before.stored]),/طلب|%D8|2026-/);
    const after = ledger({stored:before.stored,ref});
    await after.back();
    assert.deepEqual(after.focus,[[32,'view']]);
});

test('unchanged and modified links remain native. Clearing a live filter removes the old reference locally', async () => {
    const ref = 'a'.repeat(32);
    let calls = 0;
    const send = () => { calls++; };
    const ordinary = ledger({ref,send});
    await ordinary.click();
    assert.equal(ordinary.navigated.length,0);
    ordinary.ids.historySearch.value='changed';
    await ordinary.click(0,{ctrlKey:true});
    assert.equal(ordinary.navigated.length,0);
    ordinary.ids.historySearch.value='';
    await ordinary.click();
    assert.equal(ordinary.navigated[0].searchParams.get('return_to'),'patient/42?tab=finances');
    const page = ledger({ref,paged:true,send});
    await page.click();
    assert.equal(page.navigated.length,0);
    const second = ledger({ref,paged:true,stored:page.stored});
    await second.back();
    assert.deepEqual(second.focus,[[32,'view']]);
    assert.equal(calls,0);
});

test('a late response cannot act on a new click, even for the same row and same search', async () => {
    const pending = [];
    const before = ledger({send:()=>new Promise(resolve=>pending.push(resolve))});
    before.ids.historySearch.value='query';
    const first = before.click();
    await before.click();
    assert.equal(pending.length,1);
    await before.emit('input');
    const second = before.click();
    const success = history_ref => ({response:{ok:true},result:{history_ref}});
    pending[0](success('a'.repeat(32)));
    await first;
    assert.equal(before.navigated.length,0);
    pending[1](success('b'.repeat(32)));
    await second;
    assert.equal(before.navigated.length,1);
    assert.match(before.navigated[0].href,/b{32}/);
});

test('failed or malformed reference does not navigate without a deliberate fallback', async () => {
    for (const ok of [false,true]) {
        const send = async () => ({response:{ok},result:{history_ref:ok?'bad':'a'.repeat(32)}});
        const before = ledger({send});
        before.ids.historySearch.value='keep';
        await before.click();
        assert.equal(before.ids.historySearch.value,'keep');
        assert.equal(before.navigated.length,0);
        assert.equal(before.stored.size,0);
        const fallback = ledger({send,proceed:true,ref:'a'.repeat(32)});
        fallback.ids.historySearch.value='changed';
        await fallback.click();
        assert.equal(fallback.navigated[0].searchParams.get('return_to'),'patient/42?tab=finances');
    }
});

test('browser Back waits for context verification. Correct can fall back only to the same visible View in the same context', async () => {
    const before = ledger({send:async()=>({response:{ok:true},result:{history_ref:'b'.repeat(32)}})});
    before.ids.historySearch.value='live';
    await before.click(1);
    const changed = ledger({stored:new Map(before.stored),context:'other'});
    await changed.back();
    assert.deepEqual(changed.focus,[]);
    const restricted = ledger({stored:new Map(before.stored),ref:'b'.repeat(32)});
    restricted.rows[1].links.pop();
    await restricted.back();
    assert.deepEqual(restricted.focus,[[32,'view']]);
    const removed = ledger({stored:new Map(before.stored),ref:'b'.repeat(32)});
    removed.rows[1].links.length = 0;
    await removed.back();
    assert.deepEqual(removed.focus,[]);
    const back = ledger({stored:before.stored});
    back.document.body.style.visibility='hidden';
    await back.back(true);
    assert.deepEqual(back.focus,[]);
    back.document.body.style.visibility='';
    await back.emit('studio:patient-context-verified');
    assert.deepEqual(back.focus,[[32,'correct']]);
});

test('permission denial never offers to continue, even with a well-formed reference', async () => {
    const send = async () => ({response:{ok:false,status:403},result:{history_ref:'b'.repeat(32)}});
    const before = ledger({send,proceed:true});
    const notices = [];
    before.window.StudioAccessMessage = () => 'denied';
    before.window.StudioDialogs.notice = message => notices.push(message);
    before.ids.historySearch.value='private';
    await before.click();
    assert.deepEqual(notices,['denied']);
    assert.equal(before.stored.size,0);
    assert.equal(before.navigated.length,0);
});

test('Enter and reset supersede an outstanding document request before pagehide', async () => {
    for (const intent of ['applyHistoryFilters', 'clearFilters']) {
        let finish;
        const page = ledger({paged:false,ref:'a'.repeat(32),send:()=>new Promise(resolve=>{finish=resolve;})});
        page.ids.historySearch.value='new';
        const earlier = page.click();
        page.window[intent]();
        finish({response:{ok:true},result:{history_ref:'b'.repeat(32)}});
        await earlier;
        assert.deepEqual(page.navigated.map(url=>url.pathname),['/patient/42']);
        assert.equal(page.stored.size,0);
    }
});

test('a visible event keeps its action across the 100 row boundary without crossing filters', async () => {
    for (const paged of [true,false]) {
        const ref = 'a'.repeat(32);
        const before = ledger({ref,paged});
        await before.click(1);
        const wrong = ledger({stored:new Map(before.stored),paged:!paged,ref:'c'.repeat(32)});
        await wrong.back();
        assert.deepEqual(wrong.focus,[]);
        const after = ledger({stored:before.stored,paged:!paged,ref});
        await after.back();
        assert.deepEqual(after.focus,[[32,'correct']]);
        if (paged) assert.equal(after.sort.sorted,true);
    }
});

test('paged pending text and dates stay separate from the applied page and sort, even after shrinking', async () => {
    const ref = 'a'.repeat(32), draftRef = 'b'.repeat(32), sent = [];
    const draft = {q:'غير مطبق',start:'2026-11-07',end:'2026-12-01'};
    const send = async (url,method,body) => {
        sent.push(Object.fromEntries(body));
        return {response:{ok:true},result:{history_ref:draftRef}};
    };
    const page = ledger({ref,paged:true,send});
    page.ids.historySearch.value=draft.q;
    page.ids.startDate.value=draft.start;
    page.ids.endDate.value=draft.end;
    await page.emit('input');
    assert.equal(sent.length,0);
    await page.click();
    assert.deepEqual(sent,[{...draft,rendered_context:'operator'}]);
    assert.equal(page.navigated[0].searchParams.get('return_to'),
        'patient/42?tab=finances&ledger_sort=1&ledger_dir=desc&history_ref='+ref+'&ledger_page=2&ledger_draft='+draftRef);
    assert.doesNotMatch(JSON.stringify([...page.stored,page.navigated[0].href]),/غير|%D8|2026-/);
    for (const paged of [true,false]) {
        const next = ledger({stored:new Map(page.stored),ref,paged,draft,draftRef,send});
        await next.back();
        assert.deepEqual(next.focus,[[32,'view']]);
        assert.equal(next.ids.historySearch.defaultValue,'applied');
        assert.equal(next.ids.historySearch.value,draft.q);
        assert.equal(next.ids.startDate.value,draft.start);
        assert.equal(next.ids.endDate.value,draft.end);
        assert.equal(next.ids['ledger-pending'].hidden,false);
        next.window.applyHistoryFilters();
        assert.equal(next.navigated[0].searchParams.get('history_q'),draft.q);
        for (const key of ['history_ref','ledger_page','ledger_draft']) assert.equal(next.navigated[0].searchParams.has(key),false);
    }
});

test('clearing pending filters keeps the applied page with an explicit clear marker and no POST', async () => {
    const ref = 'a'.repeat(32);
    let calls = 0;
    const page = ledger({ref,paged:true,send:()=>{calls++;}});
    page.ids.historySearch.value='';
    await page.click();
    assert.equal(calls,0);
    assert.equal(page.navigated[0].searchParams.get('return_to'),
        'patient/42?tab=finances&ledger_sort=1&ledger_dir=desc&history_ref='+ref+'&ledger_page=2&ledger_draft=clear');
});

for (const withoutSource of [false, true]) {
const hasAttribute = key => key === 'data-without-source' && withoutSource;
test('pager and sorting preserve filters and the amount column, withoutSource=' + withoutSource, async () => {
    const ref = 'a'.repeat(32), draftRef = 'b'.repeat(32), sent = [];
    const send = async (url,method,body) => {
        sent.push([url,body.get('q')]);
        return {response:{ok:true},result:{history_ref:draftRef}};
    };
    const page = ledger({ref,paged:true,alias:true,send});
    const next = {
        href:'https://studio.invalid/patient/42?tab=finances&ledger_sort=1&ledger_dir=desc&history_ref='+ref+'&ledger_page=3#finances-tab',
        dataset:{},isConnected:true,setAttribute(){},removeAttribute(){},hasAttribute:()=>false,
        closest:selector=>['a[href]','#finances-content','#ledger-pages'].includes(selector)?next:null
    };
    await page.click(0,{target:next});
    assert.equal(page.navigated.length,0);
    assert.equal(sent.length,0);
    page.ids.historySearch.value='secret phrase';
    await page.click(0,{target:next});
    assert.equal(page.navigated[0].searchParams.get('ledger_page'),'3');
    assert.equal(page.navigated[0].searchParams.get('ledger_sort'),'1');
    const table = {hasAttribute,dataset:{recordType:'finances'},querySelector:()=>({})};
    page.window.sortPatientRecordTable(table,withoutSource ? 3 : 4,'asc');
    await new Promise(resolve=>setImmediate(resolve));
    assert.equal(page.navigated.length,2);
    assert.equal(page.navigated[1].searchParams.has('ledger_page'),false);
    assert.equal(page.navigated[1].searchParams.get('ledger_sort'),'4');
    assert.equal(page.navigated[1].searchParams.get('ledger_dir'),'asc');
    for (const url of page.navigated) {
        assert.equal(url.pathname,'/patient/42');
        assert.equal(url.searchParams.get('history_ref'),ref);
        assert.equal(url.searchParams.get('ledger_draft'),draftRef);
        assert.equal(url.hash,'#finances-tab');
        assert.doesNotMatch(url.href,/secret/);
    }
    assert.deepEqual(sent,Array(2).fill(['/patient/42/history-reference','secret phrase']));
    assert.equal(page.stored.size,0);
});

test('server sorting keeps the applied direction and chooser, withoutSource=' + withoutSource, () => {
    const history = fs.readFileSync(path.join(__dirname, '../../app/Views/patient/partials/history_runtime.php'), 'utf8');
    const init = history.slice(history.indexOf('function initializePatientRecordTables('),history.lastIndexOf("document.addEventListener('DOMContentLoaded'"))
        .replace(/<\?=.+?\?>/g,'label');
    const control = () => Object.assign(new EventTarget(), {
        attrs:{},textContent:'field', add(){},replaceChildren(button){this.button=button;},
        getAttribute(name){return this.attrs[name];},setAttribute(name,value){this.attrs[name]=value;},
        removeAttribute(name){delete this.attrs[name];}
    });
    const cells = Array.from({length:withoutSource ? 7 : 8}, control);
    let select;
    const table = {hasAttribute,dataset:{recordType:'finances'},tHead:{rows:[{cells}]},
        createCaption:()=>({append(node){select=node;}})};
    const attempts = [];
    vm.runInNewContext(init+'\ninitializePatientRecordTables();',{
        document:{querySelectorAll:()=>[table],createElement:control,
            getElementById:()=>({dataset:{ledgerReturn:'patient/42?tab=finances&ledger_sort=4&ledger_dir=desc'}})},
        location:{origin:'https://studio.invalid'},URL,Option:class {},
        sortPatientRecordTable:(_,index,dir)=>attempts.push([index,dir])
    });
    select.value='1-asc';
    select.dispatchEvent(new Event('change'));
    cells[1].button.dispatchEvent(new Event('click'));
    assert.deepEqual(attempts,[[1,'asc'],[1,'asc']]);
    const amount = withoutSource ? 3 : 4;
    assert.equal(select.value,amount+'-desc');
    assert.equal(cells[amount].getAttribute('aria-sort'),'descending');
    assert.equal(cells[1].getAttribute('aria-sort'),undefined);
});
}

test('unchanged restored draft uses its existing reference without POST and Search drops it', async () => {
    let calls = 0;
    const draftRef = 'c'.repeat(32);
    const page = ledger({paged:true,alias:true,draft:{q:'pending',start:'',end:''},draftRef,send:()=>calls++});
    await page.click();
    assert.equal(calls,0);
    assert.equal(page.navigated[0].searchParams.get('return_to'),
        'patient/42?tab=finances&ledger_sort=1&ledger_dir=desc&ledger_page=2&ledger_draft='+draftRef);
    page.window.applyHistoryFilters();
    assert.equal(page.navigated[1].pathname,'/patient/42');
    assert.equal(page.navigated[1].searchParams.has('ledger_draft'),false);
});

test('local finance search excludes the action column', () => {
    const history = fs.readFileSync(path.join(__dirname, '../../app/Views/patient/partials/history_runtime.php'), 'utf8');
    const source = history.slice(history.indexOf('function filterTable('), history.indexOf('function clearFilters('));
    const row = {dataset:{}, style:{}, querySelectorAll:selector=>selector === ':scope > td:not(:last-child)'
        ? [{textContent:'ACTIVE',dataset:{}}] : [{textContent:'Move',dataset:{}}]};
    const sandbox = {document:{getElementById:()=>({dataset:{}}),querySelector:s=>s.endsWith('tbody') ? {querySelectorAll:()=>[row]} : null},
        isBoundedHistoryTab:()=>false,historyFilters:()=>({q:sandbox.term})};
    vm.runInNewContext(source,sandbox);
    for (const term of ['Move','active']) {
        sandbox.term = term;
        sandbox.filterTable('finances');
        assert.equal(row.style.display,term === 'Move' ? 'none' : '');
    }
});

test('removed payments follow search and clinic dates independently of ordinary ledger paging', () => {
    const history = fs.readFileSync(path.join(__dirname, '../../app/Views/patient/partials/history_runtime.php'), 'utf8');
    const source = history.slice(history.indexOf('function filterTable('), history.indexOf('function clearFilters('));
    const rows = ['2026-12-01','2026-12-03'].map((date,i)=>({dataset:{date}, style:{}, textContent:'VOID-'+i}));
    const count = {};
    const section = {querySelectorAll:()=>rows, querySelector:()=>count};
    for (const paged of [true,false]) {
        const sandbox = {document:{getElementById:()=>({dataset:{}}), querySelector:s=>s.endsWith('.ledger-removed') ? section : null},
            isBoundedHistoryTab:()=>paged, historyFilters:defaults=>{assert.equal(defaults,paged); return sandbox.filters;}};
        vm.runInNewContext(source, sandbox);
        for (const [filters, expected] of [[{q:'void-0'},['','none']], [{q:'',start:'2026-12-02'},['none','']],
            [{q:'',end:'2026-11-30'},['none','none']], [{q:''},['','']]]) {
            sandbox.filters = filters;
            sandbox.filterTable('finances');
            assert.deepEqual(rows.map(row=>row.style.display), expected);
            assert.equal(count.textContent, String(expected.filter(value=>!value).length));
            assert.equal(section.hidden, !expected.includes(''));
            assert.equal(section.open, expected.includes('') && !!(filters.q || filters.start || filters.end));
        }
    }
});
