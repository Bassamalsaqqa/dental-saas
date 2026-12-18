// Run only on a preflighted disposable fixture. Check examination/user snapshots
// before and after each call. supply a valid form (including the chosen doctor)
// for submit, or a signed-in Studio page for restricted/cross-clinic probes.
(async function checkConfirmation({path = location.pathname, submit = false, denied = false} = {}) {
    if (location.hostname !== '127.0.0.1' || !/^\/(examinations?\/\d+\/duplicate|auth\/activate\/\d+(\/[a-f0-9]+\.[a-f0-9]+)?)$/.test(path)) {
        throw Error('Expected synthetic confirmation route');
    }
    const check = (ok, label) => { if (!ok) throw Error(label); };
    const request = async (method, body) => fetch(path, {method, body, redirect: 'manual'});
    const head = await request('HEAD');
    check([0, 200, 404, 405].includes(head.status), 'HEAD');
    const get = await request('GET');
    if (denied) {
        const data = new FormData();
        const meta = key => document.querySelector('meta[name="csrf-' + key + '"]').content;
        data.set(meta('name'), meta('token'));
        const post = await request('POST', data);
        check([0, 403, 404, 409].includes(get.status) && [0, 403, 404, 409].includes(post.status), 'denial');
        return [head.status, get.status, post.status];
    }
    check(get.status === 200 && path === location.pathname, 'confirmation GET');
    const form = document.querySelector('#examination-form, form:has([name=confirm])');
    const button = form.querySelector('[name=confirm],button.primary');
    const data = new FormData(form, button);
    check(form.method === 'post' && data.has('csrf_test_name'), 'protected form');
    const missing = new FormData(form, button);
    missing.delete('csrf_test_name');
    check([0, 403].includes((await request('POST', missing)).status), 'missing CSRF');
    if (!submit) return [head.status, get.status];
    const field = path.startsWith('/auth/') ? 'confirm' : 'copy_token';
    for (const value of [null, 'invalid']) {
        const invalid = new FormData(form, button);
        if (value === null) invalid.delete(field);
        else invalid.set(field, value);
        check((await request('POST', invalid)).status === 403, 'invalid confirmation');
    }
    check(form.checkValidity(), 'complete the form first');
    // The driver must press Enter, observe the actual navigation response and
    // verify persisted changes independently. An opaque redirect proves neither.
    button.focus();
    check(document.activeElement === button, 'native confirmation focus');
    return 'ready for native Enter';
})
