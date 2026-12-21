'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function element(properties = {}) {
    return {
        dataset:{}, listeners:{},
        addEventListener(name, fn) { this.listeners[name] = fn; },
        focus() { this.focused = true; },
        removeAttribute(key) { delete this[key]; },
        ...properties,
    };
}

function page(context = 'clinic') {
    const location = {origin:'https://clinic.invalid', href:'https://clinic.invalid/', reload(){this.reloaded = true;}};
    const token = {content:'old'};
    const nodes = {
        'meta[name="studio-context"]':{content:context},
        'meta[name="csrf-header"]':{content:'X-CSRF-TOKEN'},
        'meta[name="csrf-token"]':token,
        '[data-search-status]':{dataset:{denied:'Denied'}},
    };
    const ids = {}, groups = {}, requests = [];
    const document = element({
        documentElement:{lang:'ar'},
        querySelector:key=>nodes[key] || null, querySelectorAll:key=>groups[key] || [],
        getElementById:key=>ids[key] || null,
    });
    const window = element({location});
    const sandbox = vm.createContext({
        location, window, document, URL, AbortSignal, AbortController, setTimeout, clearTimeout,
        FormData:class extends Map { constructor(){ super([['adjustment','1']]); } },
        fetch:(url, request)=>new Promise((resolve, reject)=>requests.push({
            url, request, reject,
            respond:(status, result)=>resolve({status, ok:status===200, json:async()=>result}),
        })),
    });
    function run(script) {
        const file = path.join(__dirname, '../../public/assets/js', script+'.js');
        vm.runInContext(fs.readFileSync(file, 'utf8'), sandbox, {filename:file});
    }
    return {run, location, nodes, ids, groups, requests, token};
}

const changed = {error:{code:'tenant_context_changed', message:'تغيّرت العيادة أو الحساب.'}};

function exam(context) {
    const app = page(context);
    const patient = element({value:'9'});
    const examination = element({value:'14', dataset:{url:'/api/search/examinations'}});
    const controls = Object.fromEntries(['find','search','feedback','prev','next'].map(key=>['[data-exam-'+key+']', element()]));
    const form = element({elements:{patient_id:patient, examination_id:examination}, querySelector:key=>controls[key]});
    app.nodes['[data-studio-finance-entry]'] = form;
    app.nodes['#finance-entry-labels'] = {textContent:JSON.stringify({failed:'Failed', loading:'Loading'})};
    app.run('studio-finance-entry');
    return {...app, form, patient, examination, find:controls['[data-exam-find]'], feedback:controls['[data-exam-feedback]']};
}

test('exam lookup before Studio initialization, late response and stale draft submission', async () => {
    const {run, form, patient, examination, find, feedback, requests} = exam();
    find.listeners.click();
    run('studio');
    find.listeners.click();
    assert.equal(requests[0].request.signal.aborted, true);
    for (const {request, url} of requests) {
        assert.equal(request.headers['X-Studio-Context'], 'clinic');
        assert.equal(url.searchParams.get('patient_id'), '9');
    }
    requests[1].respond(403, changed);
    await new Promise(resolve=>setImmediate(resolve));
    requests[0].respond(200, {results:[]});
    await new Promise(resolve=>setImmediate(resolve));
    patient.listeners.change();
    find.listeners.click();
    assert.equal(requests.length, 2);
    assert.equal(examination.value, '14');
    assert.equal(examination.disabled, true);
    assert.equal(feedback.textContent, changed.error.message);
    assert.ok(feedback.focused);
    let blocked = false;
    form.listeners.submit({preventDefault(){blocked = true;}});
    assert.ok(blocked);
});

test('exam lookup never sends an unmarked request', () => {
    const {find, requests, feedback} = exam('');
    find.listeners.click();
    assert.equal(requests.length, 0);
    assert.equal(feedback.textContent, 'Denied');
});

function ledger(context) {
    const app = page(context);
    app.run('studio');
    const confirm = app.ids['delivery-confirm'] = element({showModal(){}});
    app.ids['delivery-config'] = {textContent:JSON.stringify({retryUrl:'/notifications/ledger/retry/', working:'Checking', unconfirmed:'لم تتأكد النتيجة. حدّث القائمة.'})};
    const feedback = [element({hidden:true}), element({hidden:true})];
    const retries = app.groups['[data-delivery-retry]'] = feedback.map((notice, index)=>element({
        dataset:{deliveryRetry:String(index+1)}, closest:()=>({querySelector:()=>notice}),
    }));
    app.run('studio-notifications');
    function choose(index, decision='retry') {
        retries[index].listeners.click();
        confirm.returnValue = decision;
        return confirm.listeners.close();
    }
    return {...app, choose, feedback, retries};
}

test('ledger requires confirmation and retires all retries on a changed session', async () => {
    const {choose, feedback, retries, requests, location} = ledger();
    await choose(0, 'cancel');
    assert.equal(requests.length, 0);
    const operation = choose(0);
    await choose(1);
    assert.equal(requests.length, 1);
    const {request, url, respond} = requests[0];
    assert.equal(url.pathname, '/notifications/ledger/retry/1');
    assert.equal(request.method, 'POST');
    assert.equal(request.headers['X-Studio-Context'], 'clinic');
    assert.equal(request.headers['X-CSRF-TOKEN'], 'old');
    assert.equal(request.redirect, 'error');
    respond(403, changed);
    await operation;
    assert.ok(retries.every(button=>button.disabled));
    assert.ok(feedback.every(notice=>!notice.hidden && notice.textContent===changed.error.message));
    await choose(0);
    assert.equal(requests.length, 1);
    assert.ok(!location.reloaded);
});

test('a lost acknowledgement locks only that record and a confirmed retry refreshes the ledger', async () => {
    const {choose, feedback, retries, requests, location, token} = ledger();
    const first = choose(0);
    requests[0].reject(Error('offline'));
    await first;
    assert.match(feedback[0].textContent, /تأك|تتأكد/);
    assert.ok(retries[0].disabled);
    await choose(0);
    assert.equal(requests.length, 1);
    const second = choose(1);
    requests[1].respond(200, {success:true, message:'Queued', csrf_token:'fresh'});
    await second;
    assert.equal(token.content, 'fresh');
    assert.ok(location.reloaded);
    assert.ok(retries[0].disabled);
});

test('ledger never retries without the page marker', async () => {
    const {choose, retries, requests} = ledger('');
    await choose(0);
    assert.equal(requests.length, 0);
    assert.ok(retries.every(button=>button.disabled));
});

test('late stock acknowledgement cannot navigate after another action reports a clinic switch', async () => {
    const {run, nodes, ids, groups, location, requests} = page();
    nodes['meta[name=csrf-header]'] = nodes['meta[name="csrf-header"]'];
    nodes['meta[name=csrf-token]'] = nodes['meta[name="csrf-token"]'];
    ids['stock-config'] = {textContent:JSON.stringify({stockUnconfirmed:'Check movement history'})};
    ids['stock-feedback'] = element();
    const actions = groups['[data-stock-action]'] = ['adjust','delete'].map(stockAction=>{
        const submit = element(), error = element({hidden:true}), review = element({hidden:true});
        return element({
            submit, error, review, dataset:{stockAction}, elements:{record_revision:{value:'revision'}},
            reportValidity:()=>true, querySelector:key=>key==='[type=submit]' ? submit : error,
            querySelectorAll:key=>key==='[data-stock-review]' ? [review] : [],
        });
    });
    run('studio');
    const send = form=>form.listeners.submit({preventDefault(){}});
    run('studio-item-detail');
    const adjustment = send(actions[0]);
    const removal = send(actions[1]);
    assert.equal(requests.length, 2);
    assert.equal(requests[1].request.headers['X-CSRF-TOKEN'], 'old');
    requests[1].respond(403, changed);
    await removal;
    requests[0].respond(200, {success:true});
    await adjustment;
    assert.ok(!location.reloaded);
    assert.ok(actions.every(form=>form.submit.disabled && !form.review.hidden));
    assert.equal(actions[0].error.textContent, 'Check movement history');
    assert.equal(ids['stock-feedback'].textContent, changed.error.message);
});
