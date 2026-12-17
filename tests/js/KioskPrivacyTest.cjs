const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const view = fs.readFileSync(path.join(__dirname, '../../app/Views/kiosk/check_in.php'), 'utf8');
const script = view.split('<script>')[1].split('</script>')[0];
new vm.Script(script.replace(/<\?=[\s\S]*?\?>/g, '{}'));
const start = script.indexOf('const kioskSessionRoot =');
const end = script.indexOf('\nconst patientSelect =', start);
assert.ok(start > 0 && end > start);

function fixture() {
    let now = 0;
    const events = {};
    const requests = [];
    const replacements = [];
    const root = { dataset: { pinVerified: '1', timeoutMs: '90000', resetUrl: '/reset',
        activityUrl: '/activity', activityKey: 'first' } };
    const form = { dataset: { csrfName: 'csrf', csrfToken: 'synthetic' } };
    const addEventListener = (name, fn) => { events[name] = fn; };
    vm.runInNewContext(script.slice(start, end), {
        Date: { now: () => now }, FormData,
        setTimeout: (fn, ms) => { assert.equal(ms, 90000); events.timeout = fn; },
        clearTimeout: () => {},
        window: { addEventListener, location: { replace: url => replacements.push(url) } },
        document: { addEventListener, getElementById: id => id === 'kioskSessionRoot' ? root : form },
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
