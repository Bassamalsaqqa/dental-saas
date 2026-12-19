'use strict';
// Both real scripts, with options rendered by the PHP views. No browser or network.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {readFileSync} = require('node:fs');
const vm = require('node:vm');

const catalog = JSON.parse(execFileSync('php', ['tests/standalone/TreatmentCatalogPicker.php', '--json']));
const picker = readFileSync('public/assets/js/studio-patient-picker.js', 'utf8');
const treatment = readFileSync('public/assets/js/studio-treatment-form.js', 'utf8');

class Element extends EventTarget {
    attrs = new Map();
    dataset = {};
    children = [];
    style = {};
    classList = {add() {}, toggle() {}};
    isConnected = true;
    setAttribute(name, value) { this.attrs.set(name, value); }
    getAttribute(name) { return this.attrs.get(name); }
    hasAttribute(name) { return this.attrs.has(name); }
    removeAttribute(name) { this.attrs.delete(name); }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    before(wrapper) { this.wrapper = wrapper; }
    after() {}
    remove() {}
    closest() { return this.form; }
    matches(query) { return query === ':disabled' && this.disabled; }
    setCustomValidity(message) { this.validation = message; }
    getBoundingClientRect() { return {left: 10, right: 310, top: 100, bottom: 144, width: 300}; }
    scrollIntoView() {}
    select() {}
    focus() { this.focused = true; this.dispatchEvent(new Event('focus')); }
    fire(type, key) {
        const event = Object.assign(new Event(type, {cancelable: true}), {key});
        this.dispatchEvent(event);
        return event.defaultPrevented;
    }
}

for (const locale of ['en', 'ar']) {
    const rows = catalog[locale];
    const form = new Element();
    const select = Object.assign(new Element(), {id: 'treatment_type', required: true, form, value: 'crown'});
    select.setAttribute('data-studio-local-picker', '');
    select.options = [Object.assign(new Element(), {value: '', textContent: 'Choose'})];
    for (const [value, row] of Object.entries(rows)) {
        select.options.push(Object.assign(new Element(), {
            value, textContent: row.label, dataset: {alias: row.alias, procedureGroup: row.group},
        }));
    }
    Object.defineProperty(select, 'selectedOptions', {get: () => select.options.filter(o => o.value === select.value)});
    select.parentElement = {
        querySelectorAll: () => [select],
        querySelector: key => key === '[role="combobox"]' ? select.wrapper.children[0] : null,
    };
    const group = Object.assign(new Element(), {form, hidden: true});
    form.querySelector = key => key === '#treatment_type' ? select : null;
    const document = Object.assign(new Element(), {
        documentElement: {dir: locale === 'ar' ? 'rtl' : 'ltr'},
        currentScript: {hasAttribute: () => true}, getElementById: () => null,
        createElement: () => new Element(), createElementNS: () => new Element(),
        querySelectorAll: key => key === '[data-treatment-shortcuts]' ? [group] : [],
    });
    let changes = 0;
    select.addEventListener('change', () => ++changes);
    const context = vm.createContext({window: new Element(), document, innerWidth: 320, innerHeight: 650,
        Event, AbortController, clearTimeout, queueMicrotask});
    vm.runInContext(picker, context);
    if (locale === 'ar') context.window.initStudioPatientPickers(select.parentElement);
    vm.runInContext(treatment, context);
    vm.runInContext(treatment, context);
    const [search, , , panel] = select.wrapper.children;
    const [list] = panel.children;
    assert.equal(group.hidden, false);
    assert.equal(group.children.length, 4);
    for (const button of group.children) {
        assert.equal(button.type, 'button');
        assert.equal(button.getAttribute('aria-controls'), search.id);
        button.fire('click');
        assert.equal(search.focused, true);
        assert.equal(search.getAttribute('aria-expanded'), 'true');
        const matches = Object.values(rows).filter(row => row.group === button.textContent);
        assert.ok(matches.length >= 3);
        assert.deepEqual(list.children.map(o => o.textContent), matches.map(row => row.label));
        assert.equal(select.value, 'crown');
        assert.equal(search.fire('keydown', 'Escape'), true);
        assert.equal(search.value, rows.crown.label);
        assert.equal(changes, 0);
    }
    search.value = locale === 'en' ? 'عَصَب ضرس' : 'Root Canal Molar';
    search.fire('input');
    // The shared substring search also matches "premolar". Always choose deliberately.
    assert.equal(list.children.length, locale === 'ar' ? 2 : 1);
    assert.equal(list.children.at(-1).textContent, rows.root_canal_molar.label);
    assert.equal(search.fire('keydown', 'End'), true);
    assert.equal(search.fire('keydown', 'Enter'), true);
    assert.equal(select.value, 'root_canal_molar');
    assert.equal(changes, 1);
    group.children[0].fire('click');
    assert.equal(search.fire('keydown', 'Tab'), false);
    assert.equal(search.value, rows.root_canal_molar.label);
    assert.equal(changes, 1);
    select.value = '';
    select.fire('change');
    group.children[1].fire('click');
    assert.equal(select.value, '');
    assert.ok(search.validation);
    assert.equal(search.fire('keydown', 'Escape'), true);
    assert.equal(search.value, '');
    assert.equal(changes, 2);
}
console.log('Treatment shortcuts passed EN/AR filtering, cancellation and explicit keyboard selection.');
