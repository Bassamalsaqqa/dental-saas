const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const script = readFileSync(join(__dirname, '../../public/assets/js/studio-forms.js'), 'utf8');

function fixture(recovered = true) {
    const events = () => ({
        listeners: {},
        addEventListener(name, handler) { this.listeners[name] = handler; },
        emit(name, detail = {}) {
            const event = {defaultPrevented:false, preventDefault(){this.defaultPrevented = true;}, ...detail};
            this.listeners[name](event);
            return event.defaultPrevented;
        },
    });
    const field = {type:'text', name:'notes', value:'Returned work'};
    const form = {
        ...events(), elements:[field], dataset:{}, matches:()=>false,
        hasAttribute:name=>name==='data-recovered' && recovered,
        removeAttribute(name) { if (name==='data-recovered') recovered=false; },
    };
    const dialog = {
        ...events(), open:false, querySelector:()=>null,
        showModal() { this.open = true; },
    };
    const document = {...events(), querySelector:()=>form, getElementById:()=>dialog};
    const window = events();
    vm.runInNewContext(script, {document, window, queueMicrotask, setTimeout});
    const click = (selector, args = {}) => {
        const link = {href:'/fixture', closest:query => query.includes(selector) ? link : null};
        return document.emit('click', {target:link, ...args});
    };
    return {form, field, window, dialog, document, click, warns:()=>window.emit('beforeunload')};
}

test('a recovered draft is unsaved before input and after widget initialization', () => {
    const {dialog, document, form, click, warns} = fixture();
    document.emit('DOMContentLoaded');
    form.emit('studio:initial-values-ready');
    assert.equal(warns(), true);
    assert.equal(click('[data-form-cancel]'), true);
    assert.equal(dialog.open, true);
    form.emit('studio:form-saved');
    assert.equal(warns(), false);
});

test('language switch transfers only an unchanged draft and only in the current tab', async () => {
    const {window, field, click, warns, form} = fixture();
    click('[data-retry-language]', {ctrlKey:true});
    await Promise.resolve();
    assert.equal(warns(), true);
    assert.equal(click('[data-retry-language]'), false);
    await Promise.resolve();
    assert.equal(warns(), false);
    window.emit('pageshow');
    assert.equal(warns(), true);
    field.value = 'Changed after recovery';
    form.emit('input');
    form.emit('studio:initial-values-ready');
    assert.equal(click('[data-retry-language]'), true);
    assert.equal(warns(), true);
});

test('fresh forms remain clean until edited and returning from a submission restores the guard', async () => {
    const {form, field, window, warns} = fixture(false);
    field.value = 'Automatic prefill';
    form.emit('studio:initial-values-ready');
    assert.equal(warns(), false);
    field.value = 'Operator edit';
    form.emit('input');
    assert.equal(warns(), true);
    form.emit('submit', {defaultPrevented:true});
    await new Promise(resolve => setTimeout(resolve, 0));
    assert.equal(warns(), true);
    form.emit('submit');
    await new Promise(resolve => setTimeout(resolve, 0));
    assert.equal(warns(), false);
    window.emit('pageshow');
    assert.equal(warns(), true);
});
