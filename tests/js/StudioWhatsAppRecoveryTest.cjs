'use strict';
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const read = path => readFileSync(join(__dirname, '../..', path), 'utf8');
const view = read('app/Views/control_plane/whatsapp/send.php');

function node(props = {}) {
    const listeners = {}, attributes = new Set();
    return {
        dataset:{}, isConnected:true, focus(){}, scrollIntoView(){},
        hasAttribute:key=>attributes.has(key), setAttribute:key=>attributes.add(key),
        closest(selector) {
            return [...attributes].some(key=>selector.includes('[' + key + ']')) ? this : null;
        },
        addEventListener(type, fn) { (listeners[type] ??= []).push(fn); },
        emit(type, extra = {}) {
            const event = {target:this, defaultPrevented:false, ...extra,
                preventDefault() { this.defaultPrevented = true; }};
            for (const listener of listeners[type] ?? []) listener(event);
            return event.defaultPrevented;
        },
        ...props,
    };
}

function editor(recovered, {invalidField, unavailable = false} = {}) {
    const assigned = [], window = node({location:{assign:href=>assigned.push(href)}});
    const fields = [];
    for (const [name,value] of Object.entries({
        target_number:recovered ? 'invalid' : '', message:recovered ? 'اختبار' : '',
        send_mode:'text', template_source:'explicit', trigger_key:'', template_name:'',
        template_components_json:'', template_button_value:'',
    })) {
        fields[name] = node({name,value,type:'text'});
        fields.push(fields[name]);
    }
    const form = node({elements:fields, matches:()=>false, querySelectorAll:()=>[]});
    if (recovered && view.includes('data-recovered')) form.setAttribute('data-recovered');
    const language = node({href:'/whatsapp?lang=ar' + (recovered ? '&result=rotated' : '')});
    if (recovered) language.setAttribute('data-retry-language');
    const reset = node({href:'/whatsapp?tab=send&clinic_id=17'});
    const allClinics = node({href:'/whatsapp?tab=send'});
    const clinic = node();
    const error = invalidField && node({id:'messaging-error',querySelector:()=>({hash:'#message-' + invalidField})});
    const stay = node(), discard = node();
    const dialog = node({
        open:false, showModal(){ this.open = true; }, close(){ this.open = false; this.emit('close'); },
        querySelector:selector=>({'[data-discard-stay]':stay,'[data-discard-confirm]':discard}[selector]),
    });
    const document = node({
        getElementById:id=>({'messaging-ui':{textContent:'{}'}, 'messaging-test-form':unavailable ? null : form,
            'message-clinic_id':clinic, 'message-target_number':fields.target_number,
            'form-discard-dialog':unavailable ? null : dialog}[id]),
        querySelector:s=>s === '[data-console-error]' ? error :
            s === '[data-unsaved-form]' && !unavailable && view.includes('data-unsaved-form') ? form : null,
        querySelectorAll:s=>s.includes('a.language-switch') && s.includes('#main a[href]') ? [language,reset,allClinics] : [],
    });
    for (const field of fields) field.form = form;
    for (const el of [language,reset,allClinics,clinic,...fields]) {
        el.focus = () => { document.activeElement = el; };
        el.getClientRects = () => [{}];
    }
    const context = vm.createContext({window,document,queueMicrotask, setTimeout});
    for (const name of ['studio-forms.js','studio-whatsapp-ops.js']) {
        if (name === 'studio-forms.js' && !view.includes(name)) continue;
        vm.runInContext(read('public/assets/js/' + name), context, {filename:name});
    }
    document.emit('DOMContentLoaded');
    return {form,fields,language,reset,allClinics,clinic,assigned,window,document,dialog,stay,discard,
        click:(target,extra)=>document.emit('click',{target,...extra}),
        warns:()=>window.emit('beforeunload')};
}

test('clinic errors focus the visible identity or notice, including when no form remains', () => {
    for (const unavailable of [false,true]) {
        const {window,document,clinic} = editor(false, {invalidField:'clinic_id', unavailable});
        window.emit('pageshow');
        assert.equal(document.activeElement, clinic);
        assert.ok(clinic.hasAttribute('aria-describedby'));
        assert.equal(clinic.hasAttribute('aria-invalid'), false);
    }
});

test('field validation takes priority over restored message focus', () => {
    const invalid = editor(true, {invalidField:'target_number'});
    invalid.window.emit('pageshow');
    assert.equal(invalid.document.activeElement, invalid.fields.target_number);
    assert.ok(invalid.fields.target_number.hasAttribute('aria-invalid'));
    const restored = editor(true);
    restored.window.emit('pageshow');
    assert.equal(restored.document.activeElement, restored.fields.message);
});

test('leaving the selected clinic requires discarding the draft', () => {
    const {click,allClinics,dialog,stay,discard,document,assigned} = editor(true);
    assert.ok(click(allClinics));
    assert.ok(dialog.open);
    stay.emit('click');
    assert.equal(document.activeElement, allClinics);
    assert.deepEqual(assigned, []);
    assert.ok(click(allClinics));
    discard.emit('click');
    assert.deepEqual(assigned, [allClinics.href]);
});

test('the editable test form uses Studio recovery and posts only to review', () => {
    assert.match(view, /data-unsaved-form/);
    assert.match(view, /!empty\(\$input\).*data-recovered/);
    assert.match(view, /components\/form_discard_dialog/);
    assert.match(view, /assets\/js\/studio-forms\.js/);
    assert.match(view, /method="post"\s+action="[^"]*whatsapp\/review-test/);
    assert.doesNotMatch(view, /send-test/);
});

test('untouched recovery can switch language, while ordinary exits remain guarded', async () => {
    const {click,language,reset,dialog,window,warns} = editor(true);
    assert.ok(warns());
    assert.equal(click(language, {ctrlKey:true}), false);
    await Promise.resolve();
    assert.ok(warns());
    assert.equal(click(language), false);
    await Promise.resolve();
    assert.equal(dialog.open, false);
    assert.equal(warns(), false);
    window.emit('pageshow', {persisted:true});
    assert.ok(warns());
    assert.ok(click(reset));
    assert.ok(dialog.open);
});

for (const recovered of [false,true]) {
    test(`${recovered ? 'corrected' : 'new'} number and message require an explicit discard`, () => {
        for (const field of ['target_number','message']) {
            const {fields,form,language,dialog,document,stay,discard,click,warns,assigned} = editor(recovered);
            if (!recovered) {
                assert.equal(warns(), false);
                assert.equal(click(language), false);
            }
            const value = field === 'message' ? 'رسالة جديدة' : '1234567';
            fields[field].value = value;
            form.emit('input');
            assert.ok(click(language));
            assert.ok(dialog.open);
            assert.ok(stay.autofocus);
            stay.emit('click');
            assert.equal(document.activeElement, language);
            assert.equal(fields[field].value, value);
            assert.deepEqual(assigned, []);
            assert.ok(warns());
            assert.ok(click(language));
            discard.emit('click');
            assert.deepEqual(assigned, [language.href]);
            assert.equal(warns(), false);
        }
    });
}

test('cancelled review keeps the guard and deliberate review does not prompt', async () => {
    const {form,fields,warns,window} = editor(true);
    fields.message.value = 'Corrected';
    form.emit('submit', {defaultPrevented:true});
    await new Promise(resolve => setTimeout(resolve, 0));
    assert.ok(warns());
    assert.equal(form.emit('submit'), false);
    await new Promise(resolve => setTimeout(resolve, 0));
    assert.equal(warns(), false);
    window.emit('pageshow', {persisted:true});
    assert.ok(warns());
});
