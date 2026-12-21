'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const script = fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-appearance.js'), 'utf8');

function element() {
  return {
    listeners: {}, children: [],
    addEventListener(name, handler) { this.listeners[name] = handler; },
    replaceChildren() { this.children = []; },
    append(child) { this.children.push(child); }
  };
}

async function interruptedPreview(dir, labels, outcome, action, platform = false) {
  const ids = Object.fromEntries(['appearance-form', 'appearance-config', 'theme-preview-style',
    'theme-status', 'theme-preview', 'theme-contrast-errors', 'theme-confirm', 'theme-confirm-cancel',
    'theme-confirm-go'].map(id => [id, element()]));
  const form = ids['appearance-form'];
  const preview = ids['theme-preview'];
  const style = ids['theme-preview-style'];
  const errors = ids['theme-contrast-errors'];
  const status = ids['theme-status'];
  const initial = { colors: {}, preset: 'clinic', density: 'normal', scale: '100', text_size: 'medium' };
  ids['appearance-config'].textContent = JSON.stringify({ labels, initial });
  style.textContent = '#theme-sample{--color:green}';
  const token = { name: 'csrf', type: 'hidden', value: 'old' };
  const sibling = { ...token };
  const meta = { content: 'old' };
  form.elements = [token, ...['density', 'scale', 'text_size', 'reason'].map(name => ({ name, value: 'draft' }))];
  form.elements.namedItem = name => form.elements.find(field => field.name === name);
  form.querySelectorAll = () => [];
  const publish = {type:'submit'};
  form.elements.push(publish);
  if (platform) ids['appearance-catalog-form'] = {...element(), elements:[]};
  const document = { dir, getElementById: id => ids[id], querySelectorAll: () => [token, sibling],
    querySelector: key => key === 'meta[name=csrf-token]' ? meta : null, createElement: element };
  let resolve, reject, request, calls = 0;
  const fetch = (_, options) => new Promise((ok, fail) => { calls++; request = options; resolve = ok; reject = fail; });
  const window = {...element(), StudioHeaders:platform || outcome === 'missing' ? {} : {'X-Studio-Context':'clinic'}};
  vm.runInNewContext(script, { document, window, fetch, FormData: class { set() {} } });
  const respond = ok => resolve({ ok, headers: { get: () => 'application/json' },
    json: async () => ({ csrf: { name: 'csrf', hash: 'fresh' }, css: ':root{--color:red}',
      contrast: [{ roles: ['primary'], message: labels.invalid }] }) });
  const pending = preview.listeners.click();
  assert.equal(preview.disabled, true);
  if (outcome === 'missing') {
    await pending;
    assert.equal(calls, 0);
    assert.equal(publish.disabled, true);
    return;
  }
  assert.equal(request.headers['X-Studio-Context'], platform ? undefined : 'clinic');
  assert.equal(request.headers['X-Requested-With'], 'XMLHttpRequest');
  if (action === 'cancel') {
    form.listeners.reset({ preventDefault() {} });
  } else {
    const density = form.elements.namedItem('density');
    density.value = 'compact';
    form.listeners.change({ target: { matches: selector => selector === '[name=density]' } });
    assert.equal(density.value, 'compact');
  }
  if (outcome === 'changed') {
    const message = dir === 'rtl' ? 'تغيّرت العيادة' : 'Clinic changed';
    resolve({ok:false, status:403, headers:{get:()=> 'application/json'},
      json:async()=>({error:{code:'tenant_context_changed', message}})});
    await pending;
    assert.equal(status.textContent, message);
    assert.equal(style.textContent, '#theme-sample{--color:green}');
    assert.equal(preview.disabled, true);
    assert.equal(publish.disabled, true);
    await preview.listeners.click();
    assert.equal(calls, 1);
    let prevented = false;
    form.listeners.submit({preventDefault(){prevented=true;}, target:form, submitter:publish});
    assert.ok(prevented);
    form.listeners.reset({preventDefault(){}});
    assert.equal(status.textContent, message);
    return;
  }
  if (outcome === 'network') reject(new Error('offline'));
  else respond(outcome === 'success');
  await pending;
  assert.equal(style.textContent, '#theme-sample{--color:green}');
  assert.equal(status.textContent, labels.unchanged);
  assert.equal(errors.hidden, true);
  assert.equal(errors.children.length, 0);
  assert.equal(form.elements.namedItem('reason').value, action === 'cancel' ? '' : 'draft');
  assert.equal(preview.disabled, false);
  const expected = outcome === 'network' ? 'old' : 'fresh';
  assert.deepEqual([token.value, sibling.value, meta.content], [expected, expected, expected]);
  const next = preview.listeners.click();
  respond(true);
  await next;
  assert.equal(status.textContent, labels.ready);
  assert.equal(style.textContent, '#theme-sample{--color:red}');
}

(async () => {
  for (const [dir, labels] of [
    ['ltr', { unchanged: 'No changes saved', ready: 'Preview updated.', invalid: 'Invalid appearance' }],
    ['rtl', { unchanged: 'لم تُحفظ تغييرات', ready: 'تم تحديث المعاينة', invalid: 'هذا المظهر غير صالح' }]
  ]) {
    for (const action of ['cancel', 'edit']) {
      for (const outcome of ['success', 'contrast', 'network', 'changed', 'missing']) await interruptedPreview(dir, labels, outcome, action);
      await interruptedPreview(dir, labels, 'success', action, true);
    }
  }
  console.log('Appearance preview cancellation and draft changes passed in EN and AR.');
})().catch(error => { console.error(error); process.exitCode = 1; });
