'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require('node:path').join(__dirname, '../../public/assets/js/studio-dialogs.js'), 'utf8');

class Control extends EventTarget {
    dataset = {};
    children = [];
    value = '';
    before(group) { this.suggestions = group; }
    append(child) { this.children.push(child); }
    replaceChildren() { this.children = []; }
    removeAttribute(key) { if (key === 'maxlength') delete this.maxLength; }
    setCustomValidity(text) { this.error = text; }
    focus() { this.focused = true; }
    querySelector(key) { return controls[key] ??= new Control(); }
    showModal() { this.open = true; }
    close(value) { this.returnValue = value; this.open = false; this.dispatchEvent(new Event('close')); }
}
const controls = {};
test('required correction reasons reject blank input, preserve details and reset for ordinary dialogs', async () => {
    const dialog = new Control(), form = dialog.querySelector('form');
    const field = dialog.querySelector('action-dialog-reason');
    field.form = form;
    form.reportValidity = () => !field.error;
    const refund = new Control();
    refund.form = new Control();
    refund.dataset = {reasonChoices:'["ردّ مبلغ زائد"]', requiredMessage:'مطلوب'};
    const window = {};
    vm.runInNewContext(source, {window, Event, queueMicrotask, requestAnimationFrame: cb => cb(), document:{
        getElementById: id => id === 'studio-action-dialog' ? dialog : dialog.querySelector(id),
        querySelectorAll: () => [refund], createElement: () => new Control(),
    }});
    const submit = () => form.dispatchEvent(new Event('submit'));
    const review = window.StudioDialogs.reason('Void?', 'Reason', {
        requiredMessage:'Required', reasonLimit:2000, reasonChoices:['Duplicate', 'Not received'],
    });
    assert(field.focused && field.required);
    for (const input of ['', '  ', '\u200B']) {
        field.value = input;
        field.dispatchEvent(new Event('input'));
        submit();
        assert(dialog.open);
        assert.equal(field.error, 'Required');
    }
    field.suggestions.children[0].dispatchEvent(new Event('click'));
    assert.equal(field.value, 'Duplicate');
    field.value += ' on Tuesday';
    field.dispatchEvent(new Event('input'));
    assert(field.suggestions.hidden);
    submit();
    assert.equal(await review, 'Duplicate on Tuesday');

    const optional = window.StudioDialogs.reason('Ordinary action', 'Optional');
    assert(!field.required && !field.error && field.suggestions.hidden);
    assert.equal(field.maxLength, undefined);
    submit();
    assert.equal(await optional, '');
    const plain = window.StudioDialogs.confirm('Proceed?');
    assert(field.disabled);
    submit();
    assert(await plain);

    assert.equal(refund.error, 'مطلوب');
    refund.suggestions.children[0].dispatchEvent(new Event('click'));
    assert.equal(refund.value, 'ردّ مبلغ زائد');
    assert.equal(refund.error, '');
    refund.value = '';
    refund.form.dispatchEvent(new Event('reset'));
    await Promise.resolve();
    assert.equal(refund.error, 'مطلوب');
});

test('transfer language switches replace the spent entry, keeping Back and Forward safe', () => {
    const script = require('node:fs').readFileSync('public/assets/js/studio-corrections.js', 'utf8');
    const invoice = 'https://example.test/finance/42';
    const entries = [invoice, invoice + '/corrections'];
    const history = {replaceState: (_, title, url) => { entries[1] = url.href; }};
    const location = {get href() { return entries[1]; }, replace(url) { entries[1] = new URL(url).searchParams.get('return_to'); }};
    const open = token => {
        const link = new Control();
        link.href = invoice + '/language?return_to=' + encodeURIComponent(invoice + '/corrections?retry=' + token);
        vm.runInNewContext(script, {history, location, URL, document: {
            querySelector: selector => selector.startsWith('a.') ? link : selector === '[data-transfer-retry]' && token ? {dataset:{transferRetry:token}} : null,
            querySelectorAll: () => [],
        }});
        return link;
    };
    const click = (link, ctrlKey = false) => link.dispatchEvent(Object.assign(new Event('click', {cancelable:true}), {button:0, ctrlKey}));
    assert(click(open(null)));
    for (const key of ['a','b']) {
        const link = open(key.repeat(32));
        assert(click(link, true));
        assert(!click(link));
    }
    open('c'.repeat(32));
    assert.deepEqual(entries, [invoice, invoice + '/corrections?retry=' + 'c'.repeat(32)]);
});

test('history resets restored values, cached pages reload hidden, language discard respects edits', async () => {
    const script = require('node:fs').readFileSync('public/assets/js/studio-corrections.js', 'utf8');
    const view = require('node:fs').readFileSync('app/Views/finance/corrections/index.php', 'utf8');
    assert.match(view, /id="ic-transfer" autocomplete="off"/);
    for (const retry of [false, true]) {
        const window = new EventTarget(), link = new Control(), form = new Control();
        const reason = {value:'entered', defaultValue:'server'};
        const destination = {value:'9', querySelector:() => ({value:'2'})};
        form.elements = {reason, destination_patient:destination};
        form.reset = () => { reason.value = reason.defaultValue; destination.value = '2'; };
        const documentElement = {}, calls = [], timers = [];
        const controls = {'#ic-transfer':form, 'a.language-switch':link, '[data-transfer-retry]':retry ? {dataset:{transferRetry:'next'}} : null};
        link.href = '/language';
        let discard = false;
        window.StudioDialogs = {confirm:async () => discard};
        vm.runInNewContext(script, {window, URL, history:{replaceState(){}},
            location:{href:'https://example.test/', reload:()=>calls.push('reload'), assign:url=>calls.push('assign'+url), replace:url=>calls.push('replace'+url)},
            performance:{getEntriesByType:()=>[{type:retry?'back_forward':'navigate'}]}, setTimeout:fn=>timers.push(fn),
            document:{documentElement, querySelector:key=>controls[key], querySelectorAll:()=>[]}});
        window.dispatchEvent(new Event('pageshow'));
        while (timers.length) timers.shift()();
        assert.equal(reason.value, retry?'server':'entered');
        assert.equal(destination.value, retry?'2':'9');
        form.reset();
        const click = async () => {
            assert(!link.dispatchEvent(Object.assign(new Event('click', {cancelable:true}), {button:0})));
            await new Promise(resolve=>setImmediate(resolve));
        };
        reason.value = 'private';
        await click();
        assert(link.focused);
        assert.equal(reason.value, 'private');
        reason.value = reason.defaultValue;
        destination.value = '4';
        await click();
        assert.deepEqual(calls, []);
        assert.equal(destination.value, '4');
        discard = true;
        await click();
        assert.deepEqual(calls, [retry?'replace/language':'assign/language']);
        window.dispatchEvent(new Event('pagehide'));
        window.dispatchEvent(Object.assign(new Event('pageshow'), {persisted:true}));
        assert(documentElement.hidden);
        assert.equal(calls.at(-1), 'reload');
    }
});
