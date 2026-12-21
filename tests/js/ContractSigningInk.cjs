const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Run the actual staff and kiosk handlers with controlled pixel readback. No browser or HTTP.
const png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAD0lEQVR4nGNgAAJBCfX/AAHiAVDDH9pGAAAAAElFTkSuQmCC';
const ink = [17, 24, 39, 255];
const clear = [0, 0, 0, 0];
function fixture(kiosk) {
    const script = kiosk
        ? fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-kiosk-access.js'), 'utf8')
        : fs.readFileSync(path.join(__dirname, '../../app/Views/contracts/show.php'), 'utf8').split('<script>')[1].split('</script>')[0];
    const elements = new Map();
    const requests = [];
    const element = () => ({
        dataset: { required: 'required', unreadable: 'unreadable' }, style: {}, events: {},
        children: [], value: '', textContent: '', focus() {}, scrollIntoView() {},
        classList: { add() {}, remove() {} }, appendChild() {},
        isConnected:true, showModal() { this.open = true; }, reset() {},
        setAttribute() {}, removeAttribute() {}, querySelector() { return get('child'); }, querySelectorAll() { return []; },
        addEventListener(name, fn) { this.events[name] = fn; }
    });
    const get = id => {
        if (!elements.has(id)) elements.set(id, element());
        return elements.get(id);
    };
    const form = get(kiosk ? 'kioskContractForm' : 'signatureForm');
    const data = get(kiosk ? 'kioskSignatureData' : 'signatureData');
    const message = get(kiosk ? 'signMessage' : 'signatureError');
    const reset = get(kiosk ? 'kioskClearSignature' : 'clearSignatureBtn');
    const canvas = get(kiosk ? 'kioskSignatureCanvas' : 'signatureCanvas');
    const pixels = new Uint8ClampedArray(8);
    let mark;
    const ctx = {
        beginPath() {}, moveTo() {}, lineTo() {}, stroke() { pixels.set(mark, 4); },
        clearRect() { pixels.fill(0); }, getImageData() { return { data: pixels }; }
    };
    Object.assign(canvas, {
        width: 2, height: 1, getContext: () => ctx, toDataURL: () => png,
        getBoundingClientRect: () => ({ left: 0, top: 0, width: 2, height: 1 })
    });
    if (kiosk) {
        get('kiosk-labels').textContent = JSON.stringify({ required:'required', unreadable:'unreadable' });
        elements.set('kioskPhoneInput', null);
    }
    const scope = vm.createContext({
        AbortSignal,
        document: { getElementById: get, querySelector: () => null, querySelectorAll: () => [], createElement: element },
        window: { addEventListener() {} }, kioskI18n: { required: 'required', unreadable: 'unreadable' },
        FormData: class { constructor() { this.signature = data.value; } },
        fetch: async (url, options) => {
            requests.push(options.body.signature);
            return { ok: false, status:400, json: async () => ({ success:false, message: 'retry', recovery:'correct' }) };
        }
    });
    vm.runInContext(script, scope);
    return {
        requests, message, data, ctx, canvas, clear: () => reset.events.click(),
        reopen() {
            get('kioskContractModal').open = false;
            get('kiosk-open-review').events.click();
        },
        draw(color = ink, touch = false) {
            mark = color;
            const point = { clientX: 1, clientY: 0 };
            canvas.events[touch ? 'touchstart' : 'mousedown'](touch ? { touches: [point] } : point);
            if (color) canvas.events[touch ? 'touchmove' : 'mousemove'](touch ? { touches: [point] } : point);
            canvas.events[touch ? 'touchend' : 'mouseup']({});
        },
        async submit() {
            let cancelled = false;
            await form.events.submit({ preventDefault() { cancelled = true; } });
            if (!cancelled) requests.push(data.value);
        }
    };
}

for (const actor of ['staff', 'kiosk']) {
    const page = () => fixture(actor === 'kiosk');
    for (const [name, action] of Object.entries({
        untouched() {}, tap: p => p.draw(null), 'no painted pixels': p => p.draw(clear),
        'transparent RGB': p => p.draw([1, 2, 3, 0]), 'white': p => p.draw([255, 255, 255, 255]),
        'cleared': p => { p.draw(); p.clear(); },
    })) {
        test(actor + ' rejects ' + name, async () => {
            const p = page();
            action(p);
            await p.submit();
            assert.deepEqual(p.requests, []);
            assert.equal(p.message.textContent, 'required');
            assert.equal(p.data.value, '');
        });
    }
    for (const touch of [false, true]) {
        test(actor + (touch ? ' touch' : ' mouse') + ' can retry and clear previously serialized ink', async () => {
            const p = page();
            await p.submit();
            p.draw(ink, touch);
            assert.equal(p.message.textContent, '');
            await p.submit();
            assert.deepEqual(p.requests, [png]);
            p.clear();
            assert.equal(p.data.value, '');
            await p.submit();
            assert.deepEqual(p.requests, [png]);
        });
    }
    for (const step of ['read', 'export']) {
        test(actor + ' fails closed on ' + step + ' failure', async () => {
            const p = page();
            p.draw();
            if (step === 'read') p.ctx.getImageData = () => { throw new Error('unavailable'); };
            else p.canvas.toDataURL = () => 'data:,';
            await p.submit();
            assert.deepEqual(p.requests, []);
            assert.equal(p.message.textContent, 'unreadable');
            assert.equal(p.data.value, '');
        });
    }
}
test('kiosk drawing preserves a server warning', async () => {
    const p = fixture(true);
    p.draw();
    await p.submit();
    p.clear();
    p.draw();
    assert.equal(p.message.textContent, 'retry');
});
test('kiosk reopening clears prior input and error', async () => {
    const p = fixture(true);
    p.draw();
    await p.submit();
    p.reopen();
    assert.equal(p.message.textContent, '');
    assert.equal(p.data.value, '');
    await p.submit();
    assert.deepEqual(p.requests, [png]);
});
