const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const script = readFileSync(join(__dirname, '../../public/assets/js/studio-platform-directory.js'), 'utf8');

// Exercise the real table, drawer and confirmation handlers without a browser or network.
async function directory(mode, rows, unavailable = 'Unavailable') {
    const nodes = new Map();
    function element(tag) {
        return {
            tag, children: [], events: {}, value: '', textContent: '',
            append(...items) { this.children.push(...items); },
            replaceChildren() { this.children = []; },
            addEventListener(key, fn) { this.events[key] = fn; },
            click() { return this.events.click({currentTarget: this}); },
            showModal() { this.open = true; },
            requestSubmit() { this.submitted = true; },
            setAttribute() {}, removeAttribute() {},
            querySelector: key => get(tag + ' ' + key),
        };
    }
    function get(id) {
        if (!nodes.has(id)) nodes.set(id, element(id));
        return nodes.get(id);
    }
    const labels = { open: 'Open', review: 'Review', impersonate: 'Enter', toggleUser: 'Toggle',
        suspend: 'Suspend', reactivate: 'Reactivate', terminate: 'Terminate' };
    get('platform-directory-config').textContent = JSON.stringify({
        mode, url: '/controlplane/' + mode, base: '/controlplane', columns: ['name'], labels, statuses: {},
    });
    const tbody = element('tbody');
    get('platform-directory-table').tBodies = [tbody];
    get('platform-directory-length').value = '100';
    get('platform-directory-order').value = '0:asc';
    get('meta[name=csrf-name]').content = 'csrf';
    get('meta[name=csrf-token]').content = 'fixture';
    const document = {
        body: element('body'), currentScript: {dataset: {entryUnavailable: unavailable}},
        createElement: element, getElementById: get, querySelector: get,
    };
    runInNewContext(script, {
        document, URLSearchParams, FormData: class {},
        fetch: async () => ({ok: true, json: async () => ({data: rows, recordsFiltered: rows.length})}),
    });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(tbody.children.length, rows.length);
    const drawer = get('platform-directory-review');
    return {
        document, confirm: get('platform-directory-confirm'),
        review(index) {
            tbody.children[index].children.at(-1).children[0].click();
            assert.equal(drawer.open, true);
            const actions = drawer.querySelector('nav').children;
            return { actions, labels: actions.map(a => a.textContent),
                facts: drawer.querySelector('dl').children.map(f => f.children[1].textContent) };
        },
    };
}

test('reopening the drawer removes stale entry controls and preserves lifecycle actions', async () => {
    const rows = [
        {id: 1, status: 'active', can_impersonate: true},
        {id: 2, status: 'suspended', can_impersonate: false},
        {id: 3, status: 'inactive', can_impersonate: true},
        {id: 4, status: 'active', can_impersonate: false},
        {id: 5, status: 'active'},
        {id: 6, status: 'active', can_impersonate: 'true'},
    ];
    const page = await directory('clinics', rows, 'غير متاح');
    assert.deepEqual(page.review(0).labels, ['Open', 'Suspend', 'Enter', 'Terminate']);
    for (let i = 1; i < rows.length; i++) {
        const {labels, facts, actions} = page.review(i);
        assert.deepEqual(labels, ['Open', rows[i].status === 'active' ? 'Suspend' : 'Reactivate', 'Terminate']);
        assert.equal(actions[0].href, '/controlplane/clinics/' + rows[i].id);
        assert.ok(facts.includes('غير متاح'));
    }
    const enabled = page.review(0);
    assert.ok(!enabled.facts.includes('غير متاح'));
    enabled.actions[2].click();
    assert.equal(page.confirm.open, true);
    assert.equal(page.document.body.children.length, 0);
    await page.confirm.querySelector('[data-directory-proceed]').click();
    const [form] = page.document.body.children;
    assert.equal(form.submitted, true);
    assert.equal(form.method, 'post');
    assert.equal(form.action, '/controlplane/impersonate');
    assert.deepEqual(form.children.map(i => [i.name, i.value]), [['csrf', 'fixture'], ['clinic_id', 1]]);
});

test('the shared user directory keeps only its own actions', async () => {
    const page = await directory('users', [{id: 7, status: 'active', can_impersonate: true}]);
    assert.deepEqual(page.review(0).labels, ['Open', 'Toggle']);
});
