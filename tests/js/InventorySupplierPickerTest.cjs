'use strict';
// Real local picker and inventory handlers. No browser, network, or application boot.
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {test} = require('node:test');
const vm = require('node:vm');

class Element extends EventTarget {
    attrs = new Map();
    dataset = {};
    children = [];
    style = {};
    classList = {add() {}, toggle() {}};
    isConnected = true;
    setAttribute(name, value) { this.attrs.set(name, value); }
    hasAttribute(name) { return this.attrs.has(name); }
    getAttribute(name) { return this.attrs.get(name); }
    removeAttribute(name) { this.attrs.delete(name); }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    before(wrapper) { this.wrapper = wrapper; }
    after() {}
    remove() {}
    closest() { return null; }
    setCustomValidity(message) { this.validation = message; }
    getBoundingClientRect() { return {left: 10, right: 310, top: 100, bottom: 144, width: 300}; }
    scrollIntoView() {}
    focus() {}
    fire(type, key) { return this.dispatchEvent(Object.assign(new Event(type, {cancelable: true}), {key})); }
}
class Option extends Element {
    constructor(textContent, value) { super(); Object.assign(this, {textContent, value}); }
}
class MutationObserver {
    constructor(notify) { this.notify = notify; }
    observe(node, config) { if (config.childList) node.appended = () => this.notify([{type: 'childList'}]); }
}

function setup(editor = true) {
    const item = new Element(), manual = {value: 'Manual & محفوظ'};
    const select = Object.assign(new Element(), {id: 'supplier_id', form: item, value: '77',
        options: [new Option('Unlinked', ''), new Option('Alpha', '11'), new Option('Earlier', '77')],
        add(option) { this.options.push(option); queueMicrotask(() => this.appended?.()); },
    });
    select.options[2].setAttribute('data-picker-retired', '');
    select.setAttribute('data-studio-local-picker', '');
    Object.defineProperty(select, 'selectedOptions', {get: () => select.options.filter(o => o.value === select.value)});
    const cancel = new Element(), save = {}, trigger = {hidden: true}, feedback = new Element();
    const notice = {dataset: {duplicate: 'Existing'}, hidden: true}, token = {content: 'original'};
    const dialog = Object.assign(new Element(), {open: true, close() { this.open = false; this.fire('close'); }});
    const form = Object.assign(new Element(), {action: '/inventory/suppliers/quick-create',
        dataset: {failed: 'Failed', success: 'Created'}, reset() { this.fire('reset'); },
        querySelector: key => ({'[type=submit]': save, '[data-item-supplier-cancel]': cancel})[key],
    });
    const nodes = {supplier_id: select, supplier: manual};
    if (editor) Object.assign(nodes, {'item-supplier-form': form, 'item-supplier-dialog': dialog,
        'item-supplier-feedback': feedback, 'item-supplier-success': notice});
    const inputs = [{name: 'csrf'}, {name: 'csrf'}, {name: 'other', value: 'keep'}];
    const document = Object.assign(new Element(), {
        getElementById: key => nodes[key], documentElement: {dir: 'rtl'},
        querySelector: key => ({'[data-dialog="item-supplier-dialog"]': trigger,
            'meta[name=csrf-token]': token, 'meta[name=csrf-name]': {content: 'csrf'}})[key],
        querySelectorAll: key => key === 'input' ? inputs : [select],
        createElement: () => new Element(), createElementNS: () => new Element(),
    });
    const requests = [], changes = [];
    select.addEventListener('change', event => changes.push([select.value, event.bubbles]));
    const context = vm.createContext({window: new Element(), document, Event, Option, MutationObserver,
        innerWidth: 320, innerHeight: 700, AbortController, clearTimeout, setTimeout: queueMicrotask,
        FormData: class extends Map { constructor(source) { super(); assert.equal(source, form); } },
        fetch: (url, options) => new Promise(resolve => requests.push({url, ...options, resolve})),
    });
    for (const file of ['studio-patient-picker', 'studio-items']) {
        vm.runInContext(readFileSync('public/assets/js/' + file + '.js', 'utf8'), context);
    }
    const [search, clear, , panel] = select.wrapper.children;
    const filter = value => {
        search.value = value;
        search.fire('input');
        return panel.children[0].children.map(row => row.textContent);
    };
    const respond = async result => {
        requests.at(-1).resolve({ok: result.success, json: async () => result});
        await new Promise(resolve => setImmediate(resolve));
    };
    return {select, manual, search, clear, filter, form, dialog, cancel, trigger, feedback, notice, save, changes,
        inputs, requests, respond};
}

test('create-only selection, cancellation, manual names and retired values', () => {
    const {select, manual, search, clear, filter, changes, requests, trigger} = setup(false);
    assert.equal(trigger.hidden, true);
    assert.equal(search.value, 'Earlier');
    assert.deepEqual(filter(''), ['Alpha']);
    assert.equal(search.fire('keydown', 'Escape'), false);
    assert.deepEqual([select.value, search.value, manual.value], ['77', 'Earlier', 'Manual & محفوظ']);
    filter('ALPHA');
    search.fire('keydown', 'ArrowDown');
    search.fire('keydown', 'Enter');
    assert.deepEqual([select.value, manual.value], ['11', 'Alpha']);
    manual.value = 'Manual';
    clear.fire('click');
    assert.deepEqual([select.value, manual.value], ['', 'Manual']);
    assert.deepEqual(changes, [['11', true], ['', true]]);
    assert.equal(requests.length, 0);
});

test('quick add, CSRF refresh, retry, duplicate and indexed option after reset', async () => {
    const ui = setup();
    const {select, manual, search, filter, form, dialog, requests, changes, inputs, notice, respond} = ui;
    assert.equal(ui.trigger.hidden, false);
    assert.equal(form.fire('submit'), false);
    form.fire('submit');
    assert.equal(requests.length, 1);
    const post = requests[0];
    assert.deepEqual([post.url, post.method, post.credentials, post.headers['X-Requested-With'], post.body.get('csrf')],
        [form.action, 'POST', 'same-origin', 'XMLHttpRequest', 'original']);
    await respond({success: false, csrf_token: 'updated', message: 'Check <name>'});
    assert.equal(ui.feedback.textContent, 'Check <name>');
    assert.deepEqual(inputs.map(input => input.value), ['updated', 'updated', 'keep']);
    assert.equal(ui.save.disabled, false);
    for (const supplier of [{id: 0, name: 'Bad'}, {id: [22], name: 'Bad'}, {id: 22, name: ''}]) {
        form.fire('submit');
        await respond({success: true, supplier});
    }
    assert.equal(dialog.open, true);
    assert.deepEqual(changes, []);
    const supplier = {id: 22, name: 'مُوَرِّد الأسنان & <Co>'};
    form.fire('submit');
    assert.equal(requests.at(-1).body.get('csrf'), 'updated');
    await respond({success: true, supplier});
    assert.deepEqual([select.value, manual.value, search.value], ['22', supplier.name, supplier.name]);
    assert.equal(notice.textContent, 'Created');
    assert.equal(dialog.open, false);
    dialog.open = true;
    form.fire('submit');
    await respond({success: true, duplicate: true, supplier: {...supplier, id: '22'}});
    assert.equal(notice.textContent, 'Existing');
    assert.equal(select.options.length, 4);
    assert.deepEqual(changes, [['22', true], ['22', true]]);
    select.form.fire('reset');
    select.value = '77';
    manual.value = 'Original';
    await Promise.resolve();
    assert.equal(notice.hidden, true);
    assert.deepEqual([search.value, manual.value], ['Earlier', 'Original']);
    assert.deepEqual(filter('اسنان مـورد'), [supplier.name]);
});

test('a cancelled submission cannot overwrite a reopened item', async () => {
    const ui = setup();
    ui.form.fire('submit');
    ui.cancel.fire('click');
    assert.equal(ui.dialog.open, false);
    ui.dialog.open = true;
    await ui.respond({success: true, supplier: {id: 22, name: 'Late'}});
    assert.deepEqual(ui.changes, []);
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.select.value, '77');
    assert.equal(ui.save.disabled, false);
});
