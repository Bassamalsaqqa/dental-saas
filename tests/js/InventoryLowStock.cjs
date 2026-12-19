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
        URL, URLSearchParams, AbortController,
        location: {origin:'https://clinic.invalid', search:'?size=25&page=2&search='+encodeURIComponent(search)},
        document: {
            getElementById: key => nodes[key] || null, createElement: element, querySelector: () => null,
            querySelectorAll: selector => selector === '.records-table' ? [table] : [],
        },
        DOMParser: class { parseFromString(textContent) { return {body:{textContent,querySelectorAll:()=>[]}}; } },
        fetch: async (url, request) => {
            requests.push({url, ...Object.fromEntries(request.body)});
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
    const fields = {
        '[type=submit]': submit, '[data-stock-error]': error, '[data-reorder-pending]': pending,
        '[data-reorder-supplier]': supplier, '[data-reorder-total]': output,
    };
    let closed = false, requests = 0;
    feedback.scrollIntoView = () => {};
    pending.textContent = '12';
    Object.assign(form, {
        dataset:{stockAction:'reorder'}, elements:{requested_qty:input}, reportValidity:()=>input.validity.valid,
        querySelector:key=>fields[key], closest:()=>({close:()=>{closed=true;}}),
    });
    const result = {success:true, requested_qty:18, reorder_supplier:'Confirmed <A>', message:'Saved 18'};
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-item-detail.js'), 'utf8'), {
        document: {
            getElementById:key=>key==='stock-feedback' ? feedback : {textContent:'{}'},
            querySelector:key=>key==='#stock-reorder form' ? form : null,
            querySelectorAll:key=>key==='[data-stock-action]' ? [form] : [],
        },
        FormData:class {},
        fetch:async ()=>{ requests++; return {ok:true, json:async ()=>result}; },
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
});
