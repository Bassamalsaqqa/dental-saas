'use strict';
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

function run(name, globals) {
    const source = readFileSync(join(__dirname, '../../public/assets/js', name + '.js'), 'utf8');
    vm.runInNewContext(source, {URL, queueMicrotask, ...globals}, {filename:name});
}

function node(props = {}) {
    const listeners = {}, attributes = new Set();
    return {
        dataset:{}, querySelector:()=>null, querySelectorAll:()=>[], closest:()=>null,
        hasAttribute:key=>attributes.has(key), setAttribute:key=>attributes.add(key),
        removeAttribute:key=>attributes.delete(key), focus(){}, ...props,
        addEventListener(type, fn) { (listeners[type] ??= []).push(fn); },
        emit(type, extra = {}) {
            const event = {target:this, button:0, defaultPrevented:false, ...extra,
                preventDefault() { this.defaultPrevented = true; }};
            for (const fn of listeners[type] ?? []) fn(event);
            return event;
        },
    };
}

const field = () => node({type:'text', name:'name', value:'Draft', defaultValue:'Draft', matches:s=>s==='input'});
const warns = window => window.emit('beforeunload').defaultPrevented;

function settings({recovered = true, retry = true} = {}) {
    const window = node(), proceed = node(), cancel = node(), list = node({replaceChildren(){}, append(){}});
    const dialog = node({
        open:false, showModal(){ this.open = true; }, close(){ this.open = false; this.emit('close'); },
        querySelector:s=>({'[data-settings-proceed]':proceed, '[data-settings-cancel]':cancel, dl:list}[s] ?? node()),
    });
    const form = node({elements:[field()]}), other = node({elements:[field()]});
    if (recovered) form.setAttribute('data-recovered');
    const language = node({href:'https://example.invalid/settings?lang=ar' + (retry ? '&result=next' : '')});
    const section = node({href:'https://example.invalid/settings?tab=governance'});
    const document = node({
        getElementById:id=>id === 'settings-confirm' ? dialog : {textContent:'{}'},
        querySelector:s=>retry && s === 'a.language-switch[data-retry-language]' ? language : null,
        querySelectorAll:s=>s === 'form[data-settings-form]' ? [form,other] :
            [s.includes('.settings-navigation') && section, s.includes('a.language-switch') && language].filter(Boolean),
    });
    const assigned = [];
    run('studio-platform-settings', {window,document,location:{assign:href=>assigned.push(href)}});
    return {window,form,other,language,section,dialog,proceed,cancel,assigned};
}

test('only the unchanged recovered section can continue once in the same tab', () => {
    const {window,language,section,dialog,cancel} = settings();
    assert.ok(warns(window));
    for (const options of [{ctrlKey:true}, {button:1}, {defaultPrevented:true}]) {
        language.emit('click', options);
        assert.ok(warns(window));
    }
    language.addEventListener('click', event => { if (event.cancelLater) event.preventDefault(); });
    language.emit('click', {cancelLater:true});
    assert.ok(warns(window));
    assert.equal(language.emit('click').defaultPrevented, false);
    assert.equal(dialog.open, false);
    assert.equal(warns(window), false);
    assert.ok(warns(window));
    assert.ok(section.emit('click').defaultPrevented);
    cancel.emit('click');
    assert.ok(warns(window));
    assert.ok(settings({retry:false}).language.emit('click').defaultPrevented);
});

test('a second recovered form or changed link cannot use the language exception', () => {
    const {other,language,cancel} = settings();
    other.setAttribute('data-recovered');
    assert.ok(language.emit('click').defaultPrevented);
    cancel.emit('click');
    other.removeAttribute('data-recovered');
    language.href = 'https://example.invalid/settings?lang=ar';
    assert.ok(language.emit('click').defaultPrevented);
});

test('WhatsApp selectors follow the browser default and a late change still warns', () => {
    const {form,language,window} = settings();
    // An invalid value and its matching catalogue option can both carry selected.
    const select = {name:'button_type', type:'select-one', selectedIndex:1,
        options:[{defaultSelected:true}, {defaultSelected:true}, {defaultSelected:false}]};
    form.elements.push(select);
    assert.equal(language.emit('click').defaultPrevented, false);
    assert.equal(warns(window), false);
    language.emit('click');
    select.selectedIndex = 2;
    assert.ok(warns(window));
    assert.ok(language.emit('click').defaultPrevented);
});

test('edits in either form require one discard decision and never post', () => {
    for (const key of ['form','other']) {
        const fixture = settings();
        const {window,language,dialog,cancel,proceed,assigned} = fixture;
        const input = fixture[key].elements[0];
        input.value = 'New edit';
        assert.ok(language.emit('click').defaultPrevented);
        assert.ok(dialog.open);
        cancel.emit('click');
        proceed.emit('click');
        assert.deepEqual(assigned, []);
        assert.equal(input.value, 'New edit');
        assert.ok(warns(window));
        language.emit('click');
        proceed.emit('click');
        assert.deepEqual(assigned, [language.href]);
        assert.equal(warns(window), false);
        window.emit('pageshow', {persisted:true});
        assert.ok(warns(window));
    }
});

test('clean settings navigate directly and sensitive saves still require review', async () => {
    const {window,other,language,section,dialog,cancel,proceed,assigned} = settings({recovered:false});
    assert.equal(language.emit('click').defaultPrevented, false);
    assert.equal(section.emit('click').defaultPrevented, false);
    assert.equal(warns(window), false);
    other.setAttribute('data-sensitive-settings');
    other.elements[0].value = 'changed';
    let saves = 0;
    other.requestSubmit = () => { if (!other.emit('submit').defaultPrevented) saves++; };
    assert.ok(other.emit('submit').defaultPrevented);
    assert.ok(dialog.open);
    cancel.emit('click');
    assert.ok(language.emit('click').defaultPrevented);
    cancel.emit('click');
    assert.equal(saves, 0);
    assert.ok(other.emit('submit').defaultPrevented);
    proceed.emit('click');
    await Promise.resolve();
    assert.equal(saves, 1);
    assert.equal(warns(window), false);
    assert.deepEqual(assigned, []);
});

function plan() {
    const window = node(), input = field(), keep = node(), discard = node(), errors = node();
    const form = node({elements:[input], reset(){ input.value = input.defaultValue; }});
    const base = 'https://example.invalid/controlplane/plans';
    const language = node({href:base + '?lang=en&retry=next'});
    const full = node({href:base + '/create?retry=full', after(link){ this.next = link; }});
    const confirmation = node({hidden:true, querySelector:()=>keep});
    const dialog = node({
        dataset:{openOnLoad:'true'}, classList:{add(){},remove(){}},
        showModal(){ this.open = true; }, close(){ this.open = false; this.emit('close'); },
        querySelector:s=>({'footer > a':full, form, '[data-native-errors]':errors,
            '[data-native-discard]':confirmation, '[data-native-keep]':keep,
            '[data-native-confirm-discard]':discard}[s] ?? null),
    });
    const document = node({
        getElementById:id=>id === 'platform-plan-create-dialog' ? dialog : form,
        querySelectorAll:s=>s === '[data-native-create-dialog]' ? [dialog] : [],
        querySelector:s=>s === 'a.language-switch[data-retry-language]' ? {cloneNode:()=>language} : null,
    });
    const location = {href:base + '?q=Test&retry=used#plan-create', replace(href){ this.href = href; }};
    run('studio-native-create', {window,document,location});
    run('studio-plan-recovery', {window,document,location});
    assert.equal(full.next, language);
    return {window,input,form,language,full,dialog,confirmation,keep,discard,location};
}

test('plan language and full page links preserve the native edit guard even after cancelling Back', () => {
    const {window,input,language,full} = plan();
    for (const link of [language,full]) {
        assert.ok(warns(window));
        link.emit('click', {metaKey:true});
        assert.ok(warns(window));
        link.emit('click');
        assert.equal(warns(window), false);
        input.value = 'changed';
        link.emit('click');
        assert.ok(warns(window));
        input.value = input.defaultValue;
        assert.ok(warns(window), 'staying and reverting must still protect the original draft');
    }
});

test('plan close keeps the edits until explicit discard and retains the list filters', () => {
    const {window,input,dialog,confirmation,keep,discard,location} = plan();
    input.value = 'changed';
    dialog.emit('cancel');
    assert.equal(confirmation.hidden, false);
    keep.emit('click');
    assert.equal(input.value, 'changed');
    assert.ok(warns(window));
    dialog.emit('cancel');
    discard.emit('click');
    assert.equal(dialog.open, false);
    assert.equal(warns(window), false);
    assert.equal(location.href, 'https://example.invalid/controlplane/plans?q=Test#plan-create');
});

test('Enter in a recovered input cannot resubmit, while composition and explicit controls still work', () => {
    const page = node({elements:[field()]});
    page.setAttribute('data-recovered');
    const document = {getElementById:id=>id === 'platform-plan-form' ? page : null};
    const location = {href:'https://example.invalid/plans/create?q=test&retry=used'};
    const history = {replaceState(state, title, url){ location.href = url.href; }};
    run('studio-plan-recovery', {document,location,history});
    assert.equal(location.href, 'https://example.invalid/plans/create?q=test');
    for (const form of [plan().form, settings().form, page]) {
        const key = {key:'Enter', target:form.elements[0]};
        assert.ok(form.emit('keydown', key).defaultPrevented);
        assert.equal(form.emit('keydown', {...key,isComposing:true}).defaultPrevented, false);
        assert.equal(form.emit('keydown', {...key,target:{matches:()=>false}}).defaultPrevented, false);
    }
});
