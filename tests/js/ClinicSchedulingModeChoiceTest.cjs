'use strict';
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
// Execute the shipped Settings script with inert DOM controls. No network or browser service.
for (const initial of ['legacy', 'clinic_only', 'advanced']) {
  const listeners = {};
  const select = { value: initial, addEventListener: (name, callback) => listeners[name] = callback };
  const legacy = { disabled: false, hidden: false };
  const inert = { addEventListener() {} };
  const nodes = {
    'settings-ui-config': { textContent: JSON.stringify({ labels: {} }) },
    'settings-confirm': inert, 'settings-confirm-proceed': inert,
    'settings-discard': inert, 'settings-discard-go': inert,
    schedulingMode: select,
  };
  vm.runInNewContext(fs.readFileSync('public/assets/js/studio-settings.js', 'utf8'), {
    document: {
      getElementById: id => nodes[id] || null,
      querySelector: () => null,
      querySelectorAll: selector => selector === '[data-legacy-scheduling]' ? [legacy] : [],
    }, window: { addEventListener() {} },
  });
  for (const mode of [initial, 'clinic_only', 'legacy', 'advanced', 'legacy']) {
    select.value = mode;
    listeners.change();
    assert.equal(legacy.disabled, mode !== 'legacy');
    assert.equal(legacy.hidden, mode !== 'legacy');
  }
}
console.log('Settings canonical mode choice: 30 assertions passed');
