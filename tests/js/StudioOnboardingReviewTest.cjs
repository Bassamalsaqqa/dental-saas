'use strict';
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

// Run both deferred scripts in page order, with local timers and controlled responses.
function fixture(withLookup = true) {
    const form = new EventTarget();
    const email = Object.assign(new EventTarget(), {
        form, value:'', validity:{}, getAttribute:()=>null, setAttribute(){}, setCustomValidity(){}, focus(){},
        dataset:{existingNoteTarget:'#onboarding-email-exists-note', passwordTargets:'#admin_password'},
    });
    const retry = new EventTarget();
    const note = {dataset:{}, querySelector:s=>s === '[data-email-retry]' ? retry : {}};
    const welcome = {textContent:'Manual', dataset:{existingWelcome:'Existing'}, hidden:false};
    const summary = {dataset:{planSummary:'{}'}, querySelectorAll:()=>[]};
    const name = {dataset:{onboardingReview:'admin_name'}};
    const password = {closest:()=>({})};
    form.elements = {admin_email:email, admin_name:{value:'Draft'}, reviewed_admin:{disabled:true}, plan_id:{value:''}};
    form.querySelector = s=>({
        '#onboarding-email-exists-note':note, '[data-plan-summary]':summary, '[data-existing-welcome]':welcome,
    }[s]);
    form.querySelectorAll = s=>s === '#admin_password' ? [password] : [name];
    const document = {
        currentScript:{dataset:{endpoint:'/check-email', labels:JSON.stringify({link:'Link'})}},
        getElementById:()=>form, querySelectorAll:()=>[email], querySelector:()=>({content:'fixture'}),
    };
    let startLookup, respond;
    const globals = {
        document, window:{}, location:new URL('https://example.invalid/'), URL, URLSearchParams, Event, AbortController,
        setTimeout(fn, ms) { if (ms < 10000) startLookup = fn; }, clearTimeout(){},
        fetch:(_, {signal})=>new Promise(resolve=>{
            respond = {signal, finish:(body, status = 200)=>resolve({ok:status === 200, status, json:()=>body})};
        }),
    };
    function run(asset) {
        const path = join(__dirname, '../../public/assets/js', asset + '.js');
        vm.runInNewContext(readFileSync(path, 'utf8'), globals, {filename:path});
    }
    if (withLookup) run('studio-email-check');
    run('studio-platform-onboarding');
    function lookup(value) {
        if (value === undefined) {
            retry.dispatchEvent(new Event('click'));
        } else {
            email.value = value;
            email.dispatchEvent(new Event('input'));
        }
        const done = startLookup();
        return {...respond, done};
    }
    return {form, email, welcome, name, note, lookup};
}

test('review keeps the manual fallback when account lookup is unavailable', () => {
    const {welcome} = fixture(false);
    assert.equal(welcome.hidden, false);
    assert.equal(welcome.textContent, 'Manual');
});

test('only the current confirmed account determines handoff guidance', async () => {
    const {form, email, welcome, name, note, lookup} = fixture();
    const existing = {exists:true, user_id:42, name:'Existing administrator'};
    assert.equal(welcome.hidden, true);
    const linked = lookup('linked@example.test');
    assert.equal(welcome.hidden, true);
    linked.finish(existing);
    await linked.done;
    assert.equal(welcome.hidden, false);
    assert.equal(welcome.textContent, 'Existing');
    assert.equal(name.textContent, existing.name);
    assert.equal(form.elements.reviewed_admin.value, '42');

    const stale = lookup('stale@example.test');
    assert.equal(welcome.hidden, true);
    assert.equal(name.textContent, 'Draft');
    const fresh = lookup('new@example.test');
    assert.equal(stale.signal.aborted, true);
    fresh.finish({exists:false});
    await fresh.done;
    stale.finish(existing);
    await stale.done;
    assert.equal(welcome.hidden, false);
    assert.equal(welcome.textContent, 'Manual');
    assert.equal(form.elements.reviewed_admin.value, 'new');

    for (const [state, body, status] of [
        ['blocked', {...existing, issue:'USER_INACTIVE'}, 200],
        ['invalid', {error:{code:'invalid_email'}}, 422],
        ['failed', {}, 503],
    ]) {
        const attempt = lookup('check@example.test');
        assert.equal(welcome.hidden, true);
        attempt.finish(body, status);
        await attempt.done;
        assert.equal(note.dataset.state, state);
        assert.equal(welcome.hidden, true);
    }
    const retried = lookup();
    assert.equal(welcome.hidden, true);
    retried.finish(existing);
    await retried.done;
    assert.equal(welcome.hidden, false);
    assert.equal(welcome.textContent, 'Existing');
    email.value = '';
    email.dispatchEvent(new Event('input'));
    assert.equal(welcome.hidden, true);
});
