const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const view = fs.readFileSync(path.join(__dirname, '../../app/Views/kiosk/check_in.php'), 'utf8');
const script = view.split('<script>')[1].split('</script>')[0];
new vm.Script(script.replace(/<\?=[\s\S]*?\?>/g, '{}'));
const start = script.indexOf('const kioskSessionRoot =');
const end = script.indexOf('\nconst detailsForm =', start);
assert.ok(start > 0 && end > start);

function fixture(remainingMs = '90000', activityKey = 'first') {
    let now = 0;
    const events = {};
    const requests = [];
    const replacements = [];
    const root = { dataset: { pinVerified: '1', timeoutMs: '90000', resetUrl: '/reset',
        activityUrl: '/activity', activityKey, remainingMs } };

    const addEventListener = (name, fn) => { events[name] = fn; };
    vm.runInNewContext(script.slice(start, end), {
        Date: { now: () => now }, performance: { now: () => 0 }, FormData,
        setTimeout: (fn, ms) => { events.delay = ms; events.timeout = fn; },
        clearTimeout: () => {},
        window: { addEventListener, location: { replace: url => replacements.push(url) } },
        document: {
            addEventListener, getElementById: () => root,
            querySelector: s => ({ content: s.includes('csrf-name') ? 'csrf' : 'synthetic' }),
        },
        fetch: (url, options) => new Promise(resolve => requests.push({ url, options, resolve })),
    });
    return { root, events, requests, replacements, advance: ms => { now += ms; } };
}

(async () => {
    const page = fixture();
    page.advance(30000);
    assert.equal(page.requests.length, 0);
    page.events.keydown();
    page.events.input();
    assert.equal(page.requests.length, 1);
    const { url, options, resolve } = page.requests[0];
    assert.equal(url, '/activity');
    assert.equal(options.method, 'POST');
    assert.equal(options.body.get('activity_key'), 'first');
    assert.equal(options.body.get('csrf'), 'synthetic');
    page.root.dataset.activityKey = 'second';
    resolve({ json: async () => ({ success: false }) });
    await new Promise(setImmediate);
    assert.deepEqual(page.replacements, []);
    page.advance(90000);
    page.events.pointerdown();
    assert.equal(page.root.hidden, true);
    assert.deepEqual(page.replacements, ['/reset']);
    assert.equal(page.requests.length, 1);

    const completion = fixture('4200', '');
    completion.advance(2000);
    completion.events.keydown();
    assert.equal(completion.events.delay, 4200);
    assert.equal(completion.requests.length, 0);

    const renewed = fixture();
    renewed.advance(30000);
    const renewal = renewed.events.input();
    renewed.advance(2000);
    renewed.requests[0].resolve({ ok: true, json: async () => ({
        success: true, deadline: 150, server_time: 80,
    }) });
    await renewal;
    assert.equal(renewed.events.delay, 68000);
    renewed.advance(68001);
    renewed.events.visibilitychange();
    assert.deepEqual(renewed.replacements, ['/reset']);

    const failed = fixture();
    failed.advance(30000);
    const attempt = failed.events.keydown();
    failed.requests[0].resolve({ ok: false, json: async () => ({ success: false }) });
    await attempt;
    assert.deepEqual(failed.replacements, ['/reset']);

    const pending = fixture();
    pending.advance(31000);
    pending.events.input();
    pending.advance(60000);
    pending.events.visibilitychange();
    assert.deepEqual(pending.replacements, ['/reset']);

    const history = fixture();
    history.events.pagehide();
    assert.equal(history.root.hidden, true);
    history.events.pageshow({ persisted: true });
    assert.deepEqual(history.replacements, ['/reset']);
    const idle = fixture();
    idle.events.timeout();
    assert.deepEqual(idle.replacements, ['/reset']);
    console.log('Kiosk activity, stale response, idle expiry and history reset passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
