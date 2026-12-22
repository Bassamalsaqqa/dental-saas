const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-records.js'), 'utf8');

function element() {
    return {
        children: [], dataset: {}, listeners: {},
        get cells() { return this.children; },
        get rows() { return this.children; },
        append(...items) { this.children.push(...items); },
        replaceChildren() { this.children = []; },
        addEventListener(key, fn) { this.listeners[key] = fn; },
        setAttribute(key, value) { this[key] = value; },
        getAttribute(key) { return this[key]; },
        removeAttribute(key) { delete this[key]; },
        querySelectorAll() { return []; },
    };
}

async function lowStock({reorder, actions, search}) {
    const body = element(), table = element(), field = element(), size = element();
    Object.assign(size, {value: '100', options: ['10','25','50','100'].map(value => ({value}))});
    table.tBodies = [body];
    table.dataset = {lowStockSource: '/inventory/getLowStockData', recordBase: '/inventory/'};
    table.after = footer => { table.footer = footer; };
    const nodes = {
        'records-config': {textContent: JSON.stringify({reorder, actions})},
        'records-search': field, 'records-size': size,
    };
    const requests = [];
    vm.runInNewContext(script, {
        URL, URLSearchParams, AbortController, setTimeout, clearTimeout,
        window: {StudioHeaders:{'X-Studio-Context':'clinic-a'}, StudioAccessMessage:()=>''},
        location: {origin:'https://clinic.invalid', search:'?size=25&page=2&search='+encodeURIComponent(search)},
        document: {
            getElementById: key => nodes[key] || null, createElement: element, querySelector: () => null,
            querySelectorAll: selector => selector === '.records-table' ? [table] : [],
        },
        DOMParser: class { parseFromString(textContent) { return {body:{textContent,querySelectorAll:()=>[]}}; } },
        fetch: async (url, request) => {
            requests.push({url, headers:request.headers, ...Object.fromEntries(request.body)});
            return {ok:true, json:async () => ({
                recordsFiltered: 70, data: [[7, 'Test <A>', 'supplies', '1', '3', '$9.00', 'Record', ''], [0, 'Invalid']],
            })};
        },
    });
    await new Promise(resolve => setImmediate(resolve));
    return {body, table, field, size, requests};
}

for (const labels of [
    {reorder:'Reorder', actions:'View Details', search:'Gloves (M)'},
    {reorder:'إعادة الطلب', actions:'عرض التفاصيل', search:'قفازات 3/4، أزرق'},
]) {
    for (const editor of [true,false]) {
        test(labels.search + (editor ? ' editor' : ' viewer'), async () => {
            const {body, table, field, size, requests} = await lowStock({...labels, reorder:editor ? labels.reorder : null});
            assert.equal(requests.length, 1);
            assert.equal(requests[0].url, '/inventory/getLowStockData');
            assert.equal(requests[0].headers['X-Studio-Context'], 'clinic-a');
            assert.equal(requests[0]['search[value]'], labels.search);
            assert.equal(requests[0].start, '25');
            assert.equal(size.value, '25');
            assert.equal(field.value, labels.search);
            function checkLinks(page) {
                assert.equal(body.rows.length, 1);
                const [name, action] = [0,7].map(i => body.rows[0].cells[i].children[0]);
                assert.equal(name.textContent, 'Test <A>');
                assert.equal(action.textContent, editor ? labels.reorder : labels.actions);
                assert.equal(action['aria-label'], action.textContent + ' · Test <A>');
                const detail = new URL(name.href);
                assert.equal(detail.pathname, '/inventory/7');
                assert.equal(detail.hash, '');
                assert.equal(action.href, detail.href + (editor ? '#reorder' : ''));
                const back = new URL(detail.searchParams.get('return_to'), detail.origin);
                assert.equal(back.pathname, '/inventory/low-stock');
                assert.deepEqual(Object.fromEntries(back.searchParams), {search:labels.search, size:'25', page});
            }
            checkLinks('2');
            table.footer.children[1].children[1].listeners.click();
            await new Promise(resolve => setImmediate(resolve));
            assert.equal(requests[1].start, '50');
            checkLinks('3');
        });
    }
}

test('draft preview uses the increment, then the confirmed total on the next edit', async () => {
    const form = element(), input = element(), pending = element(), supplier = element();
    const output = element(), submit = element(), error = element(), feedback = element();
    const refresh = element(), revision = {value:'a'.repeat(64)};
    let focused = false;
    error.focus = () => { focused = true; };
    const fields = {
        '[data-reorder-refresh]': refresh,
        '[type=submit]': submit, '[data-stock-error]': error, '[data-reorder-pending]': pending,
        '[data-reorder-supplier]': supplier, '[data-reorder-total]': output,
    };
    let closed = false, requests = 0;
    feedback.scrollIntoView = () => {};
    pending.textContent = '12';
    Object.assign(form, {
        dataset:{stockAction:'reorder'}, elements:{requested_qty:input, record_revision:revision}, reportValidity:()=>input.validity.valid,
        querySelector:key=>fields[key], closest:()=>({close:()=>{closed=true;}}),
    });
    const result = {success:true, record_revision:'b'.repeat(64), requested_qty:18, reorder_supplier:'Confirmed <A>', message:'Saved 18'};
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-item-detail.js'), 'utf8'), {
        document: {
            getElementById:key=>key==='stock-feedback' ? feedback : {textContent:'{}'},
            querySelector:key=>key==='#stock-reorder form' ? form : null,
            querySelectorAll:key=>key==='[data-stock-action]' ? [form] : [],
        },
        window:{StudioHeaders:{'X-Studio-Context':'clinic'}},
        location:{hash:''}, FormData:class {}, AbortController, setTimeout, clearTimeout,
        fetch:async (_, request)=>{
            assert.equal(request.headers['X-Studio-Context'], 'clinic');
            requests++;
            return requests === 1 ? {ok:true, json:async ()=>result} : {ok:false, status:409, json:async ()=>({success:false,message:'Review changes'})};
        },
    });
    const edit = (number, valid=true) => {
        input.valueAsNumber = number;
        input.validity = {valid};
        input.listeners.input();
        return output.value;
    };
    const save = () => form.listeners.submit({preventDefault(){}});
    assert.equal(edit(0, false), '—');
    await save();
    assert.equal(requests, 0);
    assert.equal(edit(2), '14');
    await Promise.all([save(), save()]);
    assert.equal(requests, 1);
    assert.ok(closed);
    assert.equal(feedback.textContent, result.message);
    assert.equal(pending.textContent, '18');
    assert.equal(supplier.textContent, result.reorder_supplier);
    assert.equal(edit(1), '19');
    assert.equal(revision.value, result.record_revision);
    await save();
    assert.ok(focused);
    assert.equal(error.textContent, 'Review changes');
    assert.equal(refresh.hidden, false);
    assert.equal(submit.disabled, true);
    await save();
    assert.equal(requests, 2);
    assert.equal(output.value, '19');
});

for (const scenario of ['receive', 'adjust', 'delete', 'correction']) {
    const correcting = scenario === 'correction';
    const action = correcting ? 'adjust' : scenario;
    test(scenario + ' stops on stale or unconfirmed writes and keeps review links available', async () => {
        for (const outcome of ['stale', 'lost', 'invalid', 'accepted', 'clinic', 'missing']) {
            const form = element(), submit = element(), error = element(), review = element();
            const revision = '7'.repeat(64);
            const requests = [], visits = [];
            error.focus = () => { error.focused = true; };
            review.hidden = true;
            Object.assign(form, {
                action:'/inventory/7/' + action, dataset:{stockAction:action, correction:correcting ? '-1' : ''}, reportValidity:()=>true,
                elements:{record_revision:{value:revision}},
                querySelector:key=>key === '[type=submit]' ? submit : error,
                querySelectorAll:key=>key === '[data-stock-review]' ? [review] : [],
            });
            const response = outcome === 'clinic' ? {error:{code:'tenant_context_changed', message:'تغيّرت العيادة'}}
                : outcome === 'stale' ? {success:false, message:'Review', review_required:true}
                : outcome === 'invalid' ? {success:false, message:'Correct', review_required:false}
                : {success:true, movement_id:42};
            vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-item-detail.js'), 'utf8'), {
                AbortController, setTimeout, clearTimeout, URL,
                window:{StudioHeaders:outcome==='missing' ? {} : {'X-Studio-Context':'clinic'}},
                document:{
                    getElementById:()=>({textContent:JSON.stringify({context:'Reload',stockUnconfirmed:'Check', deleteUnconfirmed:'Check', inventoryUrl:'/inventory'})}),
                    querySelector:()=>null, querySelectorAll:key=>key==='[data-stock-action]' ? [form] : [],
                },
                location:{href:'https://clinic.invalid/inventory/7#receive', hash:'', assign:url=>visits.push(url), reload:()=>visits.push('reload')},
                FormData:class extends Map { constructor(){super([['record_revision', revision], ['quantity','2'], ['adjustment','1'], ...(correcting ? [['source_movement_id','39'], ['correction_reason','return'], ['reason','']] : [])]);} },
                fetch:async (url, request)=>{
                    requests.push(request);
                    if (outcome === 'lost') throw Error('Network');
                    return {ok:!['stale','clinic'].includes(outcome), status:outcome==='stale' ? 409 : outcome==='clinic' ? 403 : 200, json:async()=>response};
                },
            });
            const send = () => form.listeners.submit({preventDefault(){}});
            await Promise.all([send(), send()]);
            if (outcome === 'missing' || outcome === 'clinic') {
                assert.equal(error.textContent, outcome === 'clinic' ? 'تغيّرت العيادة' : 'Reload');
                if (outcome === 'clinic') assert.equal(review.hidden, false);
                assert.equal(error.focused, true);
                assert.equal(submit.disabled, true);
                await send();
                assert.equal(requests.length, outcome === 'clinic' ? 1 : 0);
                assert.deepEqual(visits, []);
                continue;
            }
            assert.equal(requests.length, 1);
            const request = requests[0];
            assert.equal(request.headers['X-Studio-Context'], 'clinic');
            if (action === 'delete') {
                assert.equal(request.method, 'DELETE');
                assert.equal(request.headers['X-Record-Revision'], revision);
            } else {
                assert.equal(JSON.parse(request.body).record_revision, revision);
                if (correcting) {
                    assert.equal(JSON.parse(request.body).source_movement_id, '39');
                    assert.equal(JSON.parse(request.body).reason, '');
                }
            }
            if (outcome === 'invalid') {
                assert.equal(submit.disabled, false);
                assert.equal(review.hidden, true);
                assert.equal(error.textContent, 'Correct');
                continue;
            }
            assert.equal(submit.disabled, true);
            await send();
            assert.equal(requests.length, 1);
            if (outcome === 'accepted') {
                assert.deepEqual(visits, [action === 'receive' ? 'https://clinic.invalid/inventory/7?received=42#stock-received'
                    : correcting ? 'https://clinic.invalid/inventory/7?corrected=42#stock-corrected'
                    : action === 'adjust' ? 'reload' : '/inventory']);
            } else {
                assert.equal(visits.length, 0);
                assert.equal(error.textContent, outcome === 'stale' ? 'Review' : 'Check');
                assert.equal(error.focused, true);
                assert.equal(review.hidden, false);
            }
        }
    });
}

test('mapping loads reviewed terms and never carries them to another supplier', () => {
    const picker = element(), fields = {link_supplier_id:picker, is_preferred:element(), link_currency:element()};
    for (const key of ['supplier_sku', 'pack_size_label', 'preferred_order_qty', 'last_unit_price', 'link_notes']) fields[key] = element();
    const mapping = {elements:fields, querySelector:()=>null};
    const terms = {supplier_sku:'0', last_unit_price:'2.50', link_currency:'USD', is_preferred:false, link_notes:'A <B>'};
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-item-detail.js'), 'utf8'), {
        document:{
            getElementById:()=>({textContent:JSON.stringify({mappingTerms:{12:terms}})}),
            querySelector:key=>key==='#stock-mapping form' ? mapping : null, querySelectorAll:()=>[],
        }, location:{hash:''},
    });
    picker.value = '12';
    picker.listeners.change();
    assert.equal(fields.supplier_sku.value, '0');
    assert.equal(fields.link_notes.value, 'A <B>');
    assert.equal(fields.last_unit_price.value, '2.50');
    assert.equal(fields.link_currency.value, 'USD');
    assert.equal(fields.is_preferred.checked, false);
    picker.value = '14';
    picker.listeners.change();
    assert.equal(fields.supplier_sku.value, '');
    assert.equal(fields.link_notes.value, '');
    assert.equal(fields.last_unit_price.value, '');
    assert.equal(fields.link_currency.value, 'ILS');
    assert.equal(fields.is_preferred.checked, true);
});

test('correction previews item and lot balances and clears invalid quantities', () => {
    const form = element(), after = element(), lot = element(), replace = element();
    const guides = ['wrongLot', 'expiry', 'cost', 'unit'].map(code => {
        const node = element();
        node.dataset = {replaceGuide: code};
        node.hidden = true;
        return node;
    });
    const adjustment = {valueAsNumber:2, validity:{valid:true}};
    Object.assign(form, {
        dataset:{correction:'-1', before:'9', balance:'4', replaceReasons:'wrongLot,expiry,cost,unit'},
        elements:{adjustment, correction_reason:{value:'wrongLot'}},
        querySelector:key=>({'[data-after]':after, '[data-lot-after]':lot, '[data-replace]':replace})[key],
        querySelectorAll:key=>key === '[data-replace-guide]' ? guides : [],
    });
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-item-detail.js'), 'utf8'), {
        location:{hash:''},
        document:{
            getElementById:()=>({textContent:'{}'}),
            querySelector:key=>key==='[data-correction]' ? form : null, querySelectorAll:()=>[],
        },
    });
    assert.deepEqual([after.value, lot.value, replace.hidden], ['7', '2', false]);
    for (const [selected, expectedHidden] of [
        ['wrongLot', [false, true, true, true]],
        ['expiry', [true, false, true, true]],
        ['cost', [true, true, false, true]],
        ['unit', [true, true, true, false]],
    ]) {
        form.elements.correction_reason.value = selected;
        form.listeners.input();
        assert.equal(replace.hidden, false);
        assert.deepEqual(guides.map(g => g.hidden), expectedHidden);
    }
    adjustment.validity.valid = false;
    form.listeners.input();
    assert.deepEqual([after.value, lot.value], ['—', '—']);
    form.dataset.correction = '1';
    adjustment.validity.valid = true;
    form.elements.correction_reason.value = 'unused';
    form.listeners.input();
    assert.deepEqual([after.value, lot.value, replace.hidden], ['11', '6', true]);
    assert.deepEqual(guides.map(g => g.hidden), [true, true, true, true]);
});

test('correction redirect forwards only allowlisted reentry next step', async () => {
    for (const [responseReason, reentryRequired, expected] of [
        ['wrongLot', true, 'https://clinic.invalid/inventory/7?corrected=42&next=wrongLot#stock-corrected'],
        ['expiry', true, 'https://clinic.invalid/inventory/7?corrected=42&next=expiry#stock-corrected'],
        ['cost', true, 'https://clinic.invalid/inventory/7?corrected=42&next=cost#stock-corrected'],
        ['unit', true, 'https://clinic.invalid/inventory/7?corrected=42&next=unit#stock-corrected'],
        ['return', false, 'https://clinic.invalid/inventory/7?corrected=42#stock-corrected'],
        ['injected', true, 'https://clinic.invalid/inventory/7?corrected=42#stock-corrected'],
    ]) {
        const form = element(), submit = element(), error = element(), review = element();
        const revision = '7'.repeat(64);
        const visits = [];
        error.focus = () => {};
        review.hidden = true;
        Object.assign(form, {
            action:'/inventory/7/adjust',
            dataset:{stockAction:'adjust', correction:'-1', replaceReasons:'wrongLot,expiry,cost,unit'},
            reportValidity:()=>true,
            elements:{record_revision:{value:revision}, correction_reason:{value:responseReason}},
            querySelector:key=>key === '[type=submit]' ? submit : error,
            querySelectorAll:key=>key === '[data-stock-review]' ? [review] : [],
        });
        vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-item-detail.js'), 'utf8'), {
            AbortController, setTimeout, clearTimeout, URL,
            window:{StudioHeaders:{'X-Studio-Context':'clinic'}},
            document:{
                getElementById:()=>({textContent:JSON.stringify({stockUnconfirmed:'Check', inventoryUrl:'/inventory'})}),
                querySelector:()=>null, querySelectorAll:key=>key==='[data-stock-action]' ? [form] : [],
            },
            location:{href:'https://clinic.invalid/inventory/7?movement=39#stock-correction', hash:'', assign:url=>visits.push(url), reload:()=>visits.push('reload')},
            FormData:class extends Map { constructor(){super([['record_revision', revision], ['adjustment','1'], ['source_movement_id','39'], ['correction_reason', responseReason], ['reason','']]);} },
            fetch:async ()=>({ok:true, status:200, json:async()=>({success:true, movement_id:42, correction_reason:responseReason, reentry_required:reentryRequired})}),
        });
        await form.listeners.submit({preventDefault(){}});
        assert.deepEqual(visits, [expected]);
    }
});

test('stock-corrected hash focuses confirmation without auto-opening receive dialog', () => {
    const events = [];
    const nodes = {
        'stock-config': {textContent: '{}'},
        'stock-corrected': {dataset: {}, focus() { events.push('focus:stock-corrected'); }, click() { events.push('click:stock-corrected'); }},
        receive: {dataset: {dialog: 'stock-receive'}, focus() { events.push('focus:receive'); }, click() { events.push('click:receive'); }},
    };
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-item-detail.js'), 'utf8'), {
        location: {hash: '#stock-corrected'},
        document: {
            getElementById: id => nodes[id] || null,
            querySelector: () => null,
            querySelectorAll: () => [],
        },
    });
    assert.deepEqual(events, ['focus:stock-corrected']);
});
