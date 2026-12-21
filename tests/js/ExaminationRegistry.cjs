const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const script = readFileSync(join(__dirname, '../../public/assets/js/studio-clinical-registry.js'), 'utf8');
const page = JSON.parse(execFileSync('php', [join(__dirname, '../standalone/ExaminationRegistry.php'), '--json']));

// Render the actual registry and open each drawer against an offline list response.
async function registry(kind, edit, data = page.data) {
    const nodes = new Map();
    function get(key) {
        if (!nodes.has(key)) nodes.set(key, element(key));
        return nodes.get(key);
    }
    function element(tag) {
        return {
            tag, value: '', dataset: {}, events: {}, children: [], textContent: '',
            addEventListener(name, fn) { this.events[name] = fn; },
            setAttribute(name, value) { this[name] = value; },
            append(...items) { this.children.push(...items); },
            replaceChildren() { this.children = []; },
            querySelector: selector => get(tag + ' ' + selector),
            cloneNode: () => element(tag),
            showModal() { this.open = true; },
            close() { this.open = false; this.events.close(); },
            focus() { this.focused = true; },
        };
    }
    const body = element('tbody');
    const drawer = get('clinical-context');
    const base = 'https://clinic.invalid/' + kind;
    const returnTo = kind + 's';
    get('clinical-config').textContent = JSON.stringify({
        kind, base, returnTo, can: {edit, print: true}, statuses: {}, types: {}, documentation: {},
        labels: {reviewRecord: 'Review', openRecord: 'View', editRecord: 'Edit'},
    });
    get('clinical-table').tBodies = [body];
    get('clinical-table').tHead = {rows: [{cells: []}]};
    get('clinical-size').value = '100';
    get('clinical-sort').value = '0:desc';
    get(kind === 'examination' ? 'exam-print' : 'clinical-print').content = element('template');
    runInNewContext(script, {
        document: {getElementById: get, createElement: element, querySelector: get, querySelectorAll: () => []},
        window: {StudioHeaders: {'X-Studio-Context':'fixture'}, StudioLoading: {begin: () => () => {}}},
        URL, URLSearchParams, AbortController, setTimeout, clearTimeout,
        fetch: async () => ({ok: true, json: async () => ({data, recordsFiltered: data.length})}),
    });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(get('clinical-error').hidden, true);
    assert.equal(body.children.length, data.length);

    return (id, editable) => {
        const row = body.children[data.findIndex(record => record.id === id)];
        const actions = row.children.at(-1).children;
        const href = suffix => base + '/' + id + suffix + '?return_to=' + returnTo;
        const edits = editable ? [href('/edit')] : [];
        const links = items => items.filter(item => item.tag === 'a').map(item => item.href);
        assert.equal(row.dataset.recordHref, href(''));
        const exam = kind === 'examination';
        assert.deepEqual(links(actions), exam ? [href(''), ...edits] : edits, 'row ' + id);
        if (exam) {
            const record = actions[0];
            assert.equal(record.textContent, 'View');
            assert.equal(record.dataset.studioIcon, 'eye');
            assert.equal(record.dataset.studioLabel, '');
        }
        const review = actions.find(item => item.tag === 'button');
        review.events.click();
        assert.ok(drawer.open);
        const nav = drawer.querySelector('nav').children;
        assert.deepEqual(links(nav), [href(''), ...edits], 'drawer ' + id);
        for (const items of [actions, nav]) {
            assert.equal(items.find(item => item.action)?.action, href('/print'));
        }
        drawer.close();
        assert.ok(review.focused);
    };
}

test('only unsigned examinations offer Edit in both the row and the reused drawer', async () => {
    const check = await registry('examination', true);
    check(12, true);  // completed, unsigned
    check(11, false); // completed, signed
    check(13, true);  // overdue draft
    check(14, true);  // draft
});

test('view-only access and unknown examination states never offer Edit', async () => {
    const readOnly = await registry('examination', false);
    for (const row of page.data) readOnly(row.id, false);
    const unknown = await registry('examination', true, [{id: 1}, {id: 2, documentation_state: 'unknown'}]);
    unknown(1, false);
    unknown(2, false);
});

test('treatment actions continue to follow the treatment grant alone', async () => {
    for (const grant of [true, false]) {
        const check = await registry('treatment', grant, [{id: 7}]);
        check(7, grant);
    }
});
