// Synthetic DOM and deferred responses. The transport deliberately ignores cancellation.
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');
const script = readFileSync(__dirname + '/../../public/assets/js/studio-clinical-alerts.js', 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));
const profile = (details, patient_id = 17) => ({
    patient_id, medical_history:'History', allergies:'0',
    alerts:details ? [{label:'Allergy', details}] : []
});

class Element extends EventTarget {
    dataset = {};
    children = [];
    textContent = '';
    isConnected = true;
    fire(name) { this.dispatchEvent(new Event(name)); }
    setAttribute(k, v) { this[k] = v; }
    getAttribute(k) { return this[k]; }
    removeAttribute(k) { delete this[k]; }
    append(...items) { this.children.push(...items); }
    replaceChildren(...items) { this.children = items; }
}

function fixture({picker = false, container = ''} = {}) {
    const [window, document, box, button, status, list, exam, form, select, panel, draft] =
        Array.from({length:11}, () => new Element());
    const rows = ['allergies','medical_history'].map(earlier => {
        const row = new Element(), text = new Element();
        row.dataset.earlier = earlier;
        row.querySelector = () => text;
        return row;
    });
    draft.value = 'Unfinished prescription';
    document.activeElement = draft;
    window.StudioHeaders = {'X-Studio-Context':'original'};
    document.createElement = () => new Element();
    document.querySelector = key => key === 'meta[name="studio-context"]' ? {content:'initial'} : null;
    document.querySelectorAll = () => [box];
    select.value = '17';
    select.form = form;
    form.querySelector = key => key === 'select[name="patient_id"]' ? select : draft;
    box.dataset = {clinicalAlerts:'17', patientUrl:'/patient', yes:'Yes', loading:'Loading', denied:'Denied',
        context:'Changed', timeout:'Timeout', unavailable:'Unavailable', unconfirmed:'Unconfirmed'};
    box.hasAttribute = key => key === 'data-alert-picker' && picker;
    box.closest = key => key === 'form' ? form : key === container ? panel : null;
    box.querySelectorAll = () => rows;
    box.querySelector = key => ({ul:list, '[data-alert-retry]':button, '[data-assessment]':status,
        '[data-earlier-exam]':picker ? null : exam})[key];
    exam.textContent = 'Earlier exam';
    button.hidden = true;
    const calls = [], timers = new Set();
    const environment = {
        window, document, AbortController,
        setTimeout(fn) { timers.add(fn); return fn; },
        clearTimeout(fn) { timers.delete(fn); },
        MutationObserver:class { constructor(fn) { this.fn = fn; } observe(el) { el.changed = this.fn; } },
        fetch:(url, options) => new Promise((resolve, reject) => calls.push({
            url, ...options, reject,
            send:(data, status = 200) => resolve({ok:status === 200, status, json:async () => data})
        }))
    };
    runInNewContext(script, environment);
    runInNewContext(script, environment); // Shared drawer markup can include the asset twice.
    function toggle(open) {
        panel.open = open;
        panel.setAttribute('aria-hidden', String(!open));
        panel.changed();
    }
    function visible(value) {
        document.hidden = !value;
        document.fire('visibilitychange');
    }
    return {window, document, box, select, draft, button, status, list, exam, rows, calls, timers, toggle, visible};
}

test('fixed patient refreshes once per return and retires even a late same-patient reply', async () => {
    const {calls, button, box, status, list, rows, exam, window, document, draft, visible} = fixture();
    assert.equal(button.hidden, false);
    window.fire('focus');
    window.fire('pageshow');
    visible(true);
    assert.equal(calls.length, 0);
    button.fire('click');
    button.fire('click');
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/patient/17/clinical-alerts');
    assert.equal(calls[0].headers['X-Studio-Context'], 'original');
    assert.equal(calls[0].headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(calls[0].cache, 'no-store');
    assert.equal(calls[0].credentials, 'same-origin');
    assert.equal(button['aria-disabled'], 'true');
    assert.equal(box['aria-busy'], 'true');
    assert.equal(status.textContent, 'Loading');
    window.fire('blur');
    visible(false);
    window.fire('focus');
    assert.equal(calls.length, 1);
    visible(true);
    window.fire('focus');
    assert.equal(calls.length, 2);
    assert.ok(calls[0].signal.aborted);
    calls[1].send(profile('<new>'));
    await flush();
    calls[0].send(profile('obsolete'));
    await flush();
    assert.equal(list.children[0].children.at(-1).textContent, '<new>');
    assert.equal(rows[0].querySelector().textContent, '0');
    assert.equal(exam.textContent, 'Earlier exam');
    assert.equal(exam.hidden, false);
    assert.equal(box['aria-busy'], undefined);
    assert.equal(button['aria-disabled'], undefined);
    window.fire('blur');
    window.fire('focus');
    calls[2].send(profile(''));
    await flush();
    assert.equal(status.textContent, 'Unconfirmed');
    assert.equal(list.children.length, 0);
    window.fire('pagehide');
    window.fire('pageshow');
    window.fire('focus');
    assert.equal(calls.length, 4);
    assert.equal(document.activeElement, draft);
    assert.equal(draft.value, 'Unfinished prescription');
});

test('an early read uses the rendered context before StudioHeaders initializes', () => {
    const {window, button, calls} = fixture();
    delete window.StudioHeaders;
    button.fire('click');
    assert.equal(calls[0].headers['X-Studio-Context'], 'initial');
});

test('denial, stale clinic, concealed record, malformed data, timeout and recovery are distinct', async () => {
    const {button, calls, status, rows, list, timers, exam} = fixture();
    for (const [http, body, message] of [
        [200,profile('old'),''], [403,{error:{code:'tenant_context_changed'}},'Changed'],
        [422,{error:{code:'tenant_context_missing'}},'Changed'], [422,{},'Unavailable'],
        [401,{},'Denied'], [403,{},'Denied'], [404,[],'Unavailable'], [500,{},'Unavailable'],
        [200,profile('wrong', 99),'Unavailable'], [200,{...profile(''), alerts:[{}]},'Unavailable']
    ]) {
        button.fire('click');
        calls.at(-1).send(body, http);
        await flush();
        assert.equal(status.textContent, message);
        if (message) {
            assert.equal(list.children.length, 0);
            assert.equal(rows[1].querySelector().textContent, '');
            assert.ok(exam.hidden);
        }
    }
    button.fire('click');
    calls.at(-1).reject(new Error('offline'));
    await flush();
    assert.equal(status.textContent, 'Unavailable');
    button.fire('click');
    const late = calls.at(-1);
    assert.equal(timers.size, 1);
    for (const timeout of timers) timeout();
    assert.ok(late.signal.aborted);
    assert.equal(status.textContent, 'Timeout');
    button.fire('click');
    late.send(profile('late'));
    calls.at(-1).send(profile('recovered'));
    await flush();
    assert.equal(list.children[0].children.at(-1).textContent, 'recovered');
    assert.equal(timers.size, 0);
});

test('picker events coalesce and switching, clearing or resetting retires reads', async () => {
    const {calls, select, box, list, timers, visible} = fixture({picker:true});
    select.fire('change');
    assert.equal(calls.length, 0);
    select.value = '23';
    select.fire('change');
    select.fire('patientselection');
    assert.equal(calls.length, 1);
    visible(false);
    visible(true);
    assert.equal(calls[1].url, '/patient/23/clinical-alerts');
    select.value = '';
    select.fire('patientselection');
    assert.ok(box.hidden && calls[1].signal.aborted);
    calls[1].send(profile('stale',23));
    await flush();
    assert.equal(list.children.length, 0);
    select.value = '42';
    select.fire('change');
    select.form.fire('reset');
    assert.ok(calls[2].signal.aborted);
    select.value = '17';
    [...timers][0]();
    assert.equal(calls[3].url, '/patient/17/clinical-alerts');
});

for (const container of ['dialog', '.app-drawer']) {
    test(container + ' refreshes only when open and retires reads on close', async () => {
        const {calls, toggle, visible, list} = fixture({container});
        visible(false);
        visible(true);
        assert.equal(calls.length, 0);
        toggle(true);
        assert.equal(calls.length, 1);
        toggle(false);
        assert.ok(calls[0].signal.aborted);
        calls[0].send(profile('closed'));
        await flush();
        assert.equal(list.children.length, 0);
        toggle(true);
        visible(false);
        visible(true);
        assert.equal(calls.length, 3);
    });
}
