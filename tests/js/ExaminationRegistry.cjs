const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const script = readFileSync(join(__dirname, '../../public/assets/js/studio-clinical-registry.js'), 'utf8');
let records;
const page = () => records ??= JSON.parse(execFileSync('php', [join(__dirname, '../standalone/ExaminationRegistry.php'), '--json']));

// Render the actual registry and open each drawer against an offline list response.
async function registry(kind, edit, data = page().data, selection = null) {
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
            scrollIntoView() { this.scrolled = true; },
        };
    }
    const body = element('tbody');
    const drawer = get('clinical-context');
    const base = 'https://clinic.invalid/' + kind;
    const returnTo = kind + 's' + (selection && kind === 'treatment' ? '?accepted_page=2' : '');
    const location = {href:'https://clinic.invalid/'+returnTo};
    const language = get('a.language-switch:not([data-retry-language])');
    language.href = 'https://clinic.invalid/language/switch/ar';
    const create = get(kind+'-create-dialog');
    create.querySelector('footer a[href]').href = base+'/create';
    get('[data-registry-create]').href = base+'/create';
    let posted;
    const list_ref = selection ? 'b'.repeat(32) : null;
    get('clinical-config').textContent = JSON.stringify({
        kind, base, returnTo, selection, can: {edit, print: true}, statuses: {}, types: {}, documentation: {},
        labels: {reviewRecord: 'Review', openRecord: 'View', editRecord: 'Edit'},
    });
    get('clinical-table').tBodies = [body];
    get('clinical-table').tHead = {rows: [{cells: []}]};
    get('clinical-size').value = '100';
    get('clinical-sort').value = '0:desc';
    get(kind === 'examination' ? 'exam-print' : 'clinical-print').content = element('template');
    runInNewContext(script, {
        location, history:{replaceState(state, title, url) { location.href = url.href; }},
        document: {getElementById: get, createElement: element, querySelector: get, querySelectorAll: () => []},
        window: {StudioHeaders: {'X-Studio-Context':'fixture'}, StudioLoading: {begin: () => () => {}}},
        URL, URLSearchParams, AbortController, setTimeout, clearTimeout,
        fetch: async (url, options) => {
            posted = options.body;
            return {ok:true,json:async () => ({data,list_ref,recordsFiltered: (selection?.start || 0) + data.length})};
        },
    });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(get('clinical-error').hidden, true);
    assert.equal(body.children.length, data.length);

    if (selection) {
        assert.equal(posted.get('registry_return'),'1');
        assert.equal(posted.get('search[value]'),selection.search);
        assert.equal(posted.get('start'),String(selection.start));
        assert.equal(posted.get('length'),String(selection.length));
        assert.equal(posted.get(kind==='examination'?'documentation_filter':'status'),selection.filter);
        assert.equal(posted.get('order[0][column]')+':'+posted.get('order[0][dir]'),selection.sort);
        const url = new URL(location.href);
        assert.equal(url.searchParams.get('list_ref'),list_ref);
        assert.equal(url.searchParams.get('row'),String(selection.row));
        assert.equal(new URL(language.href).searchParams.get('return_to'),location.href);
        const target = returnTo + (returnTo.includes('?')?'&':'?') + 'list_ref=' + list_ref;
        assert.equal(create.querySelector('input[name=return_to]').value,target);
        assert.equal(new URL(create.querySelector('footer a[href]').href).searchParams.get('return_to'),target);
        assert.equal(new URL(get('[data-registry-create]').href).searchParams.get('return_to'),target);
        assert(!decodeURIComponent(location.href).includes(selection.search));
        const restored = get('tbody [data-registry-row="' + selection.row + '"]').querySelector('a[data-registry-record]');
        assert(restored.focused && restored.scrolled);
    }
    return (id, editable) => {
        const row = body.children[data.findIndex(record => record.id === id)];
        const actions = row.children.at(-1).children;
        const target = list_ref ? returnTo + (returnTo.includes('?')?'&':'?') + 'list_ref=' + list_ref + '&row=' + id : returnTo;
        const href = suffix => base + '/' + id + suffix + '?return_to=' + encodeURIComponent(target);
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
            const error = data.find(record => record.id === id).status === 'entered_in_error';
            assert.deepEqual(items.filter(item => item.action).map(item => item.action), error ? [] : [href('/print')]);
        }
        drawer.close();
        assert.ok(review.focused);
    };
}

test('only unsigned examinations offer Edit in both the row and the reused drawer', async () => {
    const check = await registry('examination', true);
    check(12, true);  // completed, unsigned
    check(11, false); // entered in error
    const additional = await registry('examination', true, [
        {id:15, status:'completed', documentation_state:'signed'},
        {id:16, status:'entered_in_error', documentation_state:'draft'},
    ]);
    additional(15, false);
    additional(16, false);
    check(13, true);  // overdue draft
    check(14, true);  // draft
});

test('view-only access and unknown examination states never offer Edit', async () => {
    const readOnly = await registry('examination', false);
    for (const row of page().data) readOnly(row.id, false);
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

test('EN/AR registry return restores filters by POST and uses opaque navigation links', async () => {
    for (const search of ['Lina Gray','ليلى حسن']) for (const kind of ['examination','treatment']) {
        const exam = kind === 'examination';
        const check = await registry(kind,true,[{id:22,documentation_state:'overdue_draft'}],{
            search,start:100,length:50,sort:exam?'1:asc':'3:desc',filter:exam?'overdue_draft':'on_hold',row:22
        });
        check(22,true);
    }
});
