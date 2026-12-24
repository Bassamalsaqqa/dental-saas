// Exercise the deployed handlers without a browser, HTTP or patient records.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = name => fs.readFileSync(__dirname + '/../../public/assets/js/studio-' + name + '.js', 'utf8');
const slice = (source, start, end) => {
    const i = source.indexOf(start);
    const j = source.indexOf(end, i);
    assert.ok(i >= 0 && j > i);
    return source.slice(i, j);
};

function element() {
    return {
        style:{}, dataset:{}, events:{}, children:[], isConnected:true,
        addEventListener(type, handler) { this.events[type] = handler; },
        append(...items) { this.children.push(...items); },
        remove() { this.isConnected = false; },
        showModal() { this.open = true; },
        focus() { this.focused = true; }
    };
}

async function checkContext() {
    const body = element(), document = element(), window = element();
    document.body = body;
    document.createElement = element;
    const meta = {content:'clinicA',dataset:{context:'Clinic changed',reload:'Reload'}};
    document.querySelector = name => name.startsWith('meta') ? meta
        : name === '[data-patient-create-form]' ? {action:'https://example.test/patient/store'} : null;
    const queue = [];
    const location = {origin:'https://example.test', href:'https://example.test/patient/create', reload() { this.reloaded = true; }};
    const fetch = (url, options) => {
        assert.equal(url.pathname + url.search, '/patient/create?verify_context=1');
        assert.equal(options.headers['X-Studio-Context'], 'clinicA');
        assert.equal(options.cache, 'no-store');
        return new Promise(resolve => queue.push(resolve));
    };
    vm.runInNewContext(slice(script('patient-context'), 'function guardPatientContext()', "document.addEventListener('DOMContentLoaded'")
        + 'guardPatientContext();', {document, window, location, fetch, URL, AbortSignal});
    const switchTab = hidden => { document.hidden = hidden; return document.events.visibilitychange(); };
    const reply = (context, status = 200) => queue.shift()({ok:status === 200, status, json:async () => ({context})});
    switchTab(true);
    assert.equal(body.style.visibility, 'hidden');
    const late = switchTab(false);
    switchTab(true);
    reply('clinicA');
    await late;
    assert.equal(body.style.visibility, 'hidden');
    const same = switchTab(false);
    reply('clinicA');
    await same;
    assert.equal(body.style.visibility, '');
    window.events.pagehide();
    window.events.pageshow({persisted:true});
    reply(null,503);
    await new Promise(setImmediate);
    assert.equal(body.style.visibility, 'hidden');
    const retry = body.children.at(-1).children.at(-1);
    retry.events.click();
    reply('clinicB');
    await new Promise(setImmediate);
    assert.equal(body.style.visibility, 'hidden');
    const warning = body.children.at(-1);
    assert.equal(warning.children[0], 'Clinic changed');
    warning.children.at(-1).events.click();
    assert.equal(location.reloaded,true);
}

function checkKiosk() {
    const kiosk = script('kiosk-access');
    const root = element(), modal = element(), form = element(), review = element();
    let ink = true;
    const data = {value:'private'}, message = {textContent:''};
    form.reset = () => { form.name = ''; };
    const document = {
        querySelector:()=>null,
        getElementById: id => ({
            kioskContractModal:modal, kioskContractForm:form, 'kiosk-open-review':review,
            kioskContractTitle:element(), kioskSignatureData:data, signMessage:message,
            kioskSignatureCanvas:{getContext:()=>({clearRect:()=>{ink=false;}})}
        })[id] || null
    };
    vm.runInNewContext(slice(kiosk, "document.querySelector('.kiosk-note')", 'function syncToken'),
        {document, kioskSessionRoot:root, kioskI18n:{}, queueMicrotask});
    for (const locked of ['', 'unknown']) {
        form.dataset.locked = locked;
        form.name = 'Example';
        data.value = 'temporary';
        message.textContent = locked ? 'Check with reception' : '';
        ink = true;
        modal.open = false;
        modal.events.close();
        assert.equal(form.name, '');
        assert.equal(data.value, '');
        assert.equal(ink,false);
        assert.equal(review.focused,true);
        assert.equal(form.dataset.locked, locked);
        if (locked) assert.equal(message.textContent, 'Check with reception');
    }
    const submit = {target:{method:'post', setAttribute(){}}, preventDefault() { this.defaultPrevented = true; }};
    root.events.submit(submit);
    assert.ok(!submit.defaultPrevented);
    const repeat = {...submit};
    root.events.submit(repeat);
    assert.ok(repeat.defaultPrevented);
}

checkKiosk();
checkContext().then(() => console.log('Patient context, retry, kiosk cancellation and repeat checks passed.'));
