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
            replaceChildren(...items) { this.children = items; },
            focus() { this.focused = true; },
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
    const labels = { disable:'Disable', enable:'Enable', enter:'Visit', unassigned:'No administrator', failed:'Failed', unconfirmed:'Unknown', open: 'Open', review: 'Review', impersonate: 'Enter',
        enableHelp:'Enable login.', restoreAccess:'Restores platform access.', noLogin:'No login',
        disableHelp:'Disable login.', disableAccess:'Disables platform access.',
        suspend: 'Suspend', reactivate: 'Reactivate', terminate: 'Terminate' };
    get('platform-directory-config').textContent = JSON.stringify({
        mode, actorId: 5, url: '/controlplane/' + mode, base: '/controlplane', columns: ['name'], labels, statuses: {},
    });
    const calls = [];
    const search = get('platform-directory-search');
    search.name = 'q';
    get('platform-directory-filters').elements = [search];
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
    const location = {pathname:'/controlplane/' + mode, search:'', reload() { this.reloaded = true; }};
    const history = {
        replaceState(a, b, url) { location.search = new URL(url, 'https://example.test').search; },
        pushState(a, b, url) { this.replaceState(a, b, url); }
    };
    const handlers = {};
    const result = {respond: async (url, {body}) => ({
        ok:true, json:async () => ({data:rows, recordsFiltered:rows.length, draw:Number(body.get('draw'))})
    })};
    runInNewContext(script, {
        document, URLSearchParams, AbortController, clearTimeout, setTimeout, history, location,
        window:{addEventListener(event, fn) { handlers[event] = fn; }},
        FormData:class { constructor(form) { return form.elements.map(input => [input.name,input.value]); } },
        fetch:async (url, options) => { calls.push([url, options]); return result.respond(url, options); },
    });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(tbody.children.length, rows.length);
    const drawer = get('platform-directory-review');
    return {
        document, get, handlers, location, calls, result, tbody, confirm: get('platform-directory-confirm'),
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
    for (const row of rows) {
        row.status_reviews = {[row.status === 'active' ? 'suspend' : 'reactivate']:'a'.repeat(64), terminate:'b'.repeat(64)};
    }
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
    const page = await directory('users', [
        {id: 7, status:'active', can_impersonate:true, has_login:true, account_review:'b'.repeat(48)},
        {id: 8, status:'inactive', has_login:false, account_review:'c'.repeat(48)},
        {id: 9, status:'active', has_login:true, account_review:''},
        {id: 10, status:'inactive', has_login:false},
    ]);
    assert.deepEqual(page.review(0).labels, ['Open', 'Disable']);
    for (const index of [1, 2, 3]) assert.deepEqual(page.review(index).labels, ['Open']);
});

const settle = () => new Promise(resolve => setImmediate(resolve));

test('clinic names are links, support is confirmed, missing administrators are localized', async () => {
    const page = await directory('clinics', [
        {id:3, status:'active', can_impersonate:true, name:'Clinic A', admin_state:'unassigned', admin_name:'None'},
        {id:4, status:'suspended', can_impersonate:true},
    ]);
    const [first, second] = page.tbody.children;
    assert.equal(first.children[0].children[0].href, '/controlplane/clinics/3');
    assert.equal(first.children[0].children[0].events.click, undefined);
    assert.deepEqual(first.children[3].children.map(node => node.textContent), ['No administrator']);
    assert.equal(second.children.at(-1).children.length, 1);
    first.children.at(-1).children[1].click();
    assert.equal(page.confirm.open, true);
    assert.equal(page.document.body.children.length, 0);
    assert.match(page.confirm.querySelector('[data-directory-confirm-name]').textContent, /Clinic A.*#3/);
});

test('self-disable is absent, stale access change locks the button and retains the server reason', async () => {
    const page = await directory('users', [
        {id:5, status:'active', has_login:true, account_review:'b'.repeat(48)},
        {id:8, status:'inactive', email:'clinic@example.test', has_login:true, account_review:'a'.repeat(48)},
    ]);
    assert.deepEqual(page.review(0).labels, ['Open']);
    const other = page.review(1);
    assert.deepEqual(other.labels, ['Open', 'Enable']);
    page.result.respond = async () => ({ok:false, status:409, json:async () => ({success:false, message:'Stale'})});
    other.actions[1].click();
    const button = page.confirm.querySelector('[data-directory-proceed]');
    await button.click();
    await button.click();
    assert.equal(page.calls.length, 2);
    assert.equal(page.calls[1][0], '/controlplane/users/8/toggle-status');
    assert.equal(page.calls[1][1].body.get('expected_active'), '0');
    assert.equal(page.calls[1][1].body.get('account_review'), 'a'.repeat(48));
    assert.equal(button.disabled, true);
    assert.equal(page.confirm.querySelector('[data-directory-confirm-error]').textContent, 'Stale');
});

test('a failed refresh cannot leave old exports, actions or an earlier response active', async () => {
    const page = await directory('users', [{id:7,status:'active'}]);
    const root = page.get('platform-directory');
    let finish;
    page.result.respond = () => new Promise(resolve => { finish = resolve; });
    root.querySelector('[data-directory-refresh]').click();
    assert.equal(page.tbody.children.length, 0);
    page.result.respond = async () => { throw Error('network failure'); };
    page.get('platform-directory-search').value = 'مختبر';
    page.get('platform-directory-filters').events.submit({preventDefault() {}});
    await settle();
    finish({ok:true, json:async () => ({draw:2,data:[{id:12}], recordsFiltered:1})});
    await settle();
    assert.equal(page.tbody.children.length, 0);
    assert.equal(root.querySelector('[data-directory-feedback]').textContent, 'Failed');
    assert.equal(root.querySelector('[data-directory-csv]').disabled, true);
    assert.equal(root.querySelector('[data-directory-print]').disabled, true);
    assert.equal(root.querySelector('[data-directory-retry]').hidden, false);
    assert.equal(new URLSearchParams(page.location.search).get('q'), 'مختبر');
    root.querySelector('[data-directory-reset]').click();
    assert.equal(page.location.search, '');
});

test('clinic actions carry the selected review and open just the saved record', async () => {
    const status_reviews = {suspend:'a'.repeat(64), reactivate:'b'.repeat(64), terminate:'c'.repeat(64)};
    for (const kind of Object.keys(status_reviews)) {
        const page = await directory('clinics', [
            {id:7, status:'active'},
            {id:8, name:'عيادة', status:kind === 'reactivate' ? 'inactive' : 'active',
                status_reviews, plan_name:'Plus', subscription_summary:'Subscription #51'},
        ]);
        assert.deepEqual(page.review(0).labels, ['Open']);
        const result = 'e'.repeat(32);
        page.location.assign = url => { page.location.destination = url; };
        page.result.respond = async () => ({ok:true, json:async () => ({success:true, result})});
        page.review(1).actions[kind === 'terminate' ? 2 : 1].click();
        assert.match(page.confirm.querySelector('[data-directory-confirm-help]').textContent, /Plus.*#51/);
        const button = page.confirm.querySelector('[data-directory-proceed]');
        if (kind === 'terminate') {
            await button.click();
            assert.equal(page.calls.length, 1);
            page.get('platform-terminate-name').value = 'عيادة';
            page.get('platform-terminate-name').events.input();
        }
        await button.click();
        assert.equal(page.calls[1][0], '/controlplane/clinics/8/' + kind);
        assert.equal(page.calls[1][1].body.get('expected_clinic_review'), status_reviews[kind]);
        assert.equal(page.location.destination, '/controlplane/clinics/8?retry=' + result);
    }
});

test('stale clinic confirmation shows the rejection and blocks a second post', async () => {
    const page = await directory('clinics', [{id:8, status:'suspended', status_reviews:{reactivate:'a'.repeat(64)}}]);
    page.result.respond = async () => ({ok:false, status:409, json:async () => ({success:false, message:'تغيّرت الحالة'})});
    page.review(0).actions[1].click();
    const button = page.confirm.querySelector('[data-directory-proceed]');
    await button.click();
    await button.click();
    assert.equal(page.calls.length, 2);
    assert.equal(button.disabled, true);
    assert.equal(page.confirm.querySelector('[data-directory-confirm-error]').textContent, 'تغيّرت الحالة');
});


test('administrator access is explained before changing login and results stay on the reviewed user', async () => {
    for (const status of ['active','inactive']) {
        const page = await directory('users', [{
            id:18, status, has_login:true, account_review:'c'.repeat(48),
            platform_access:status === 'active', restores_platform_access:status === 'inactive',
        }]);
        page.location.assign = url => { page.location.destination = url; };
        const result = 'd'.repeat(32);
        page.result.respond = async () => ({ok:true, json:async () => ({success:true, result})});
        page.review(0).actions[1].click();
        const help = page.confirm.querySelector('[data-directory-confirm-help]').textContent;
        assert.equal(help, status === 'active' ? 'Disable login. Disables platform access.' : 'Enable login. Restores platform access.');
        await page.confirm.querySelector('[data-directory-proceed]').click();
        assert.equal(page.location.destination, '/controlplane/users/18?result=' + result);
    }
});
