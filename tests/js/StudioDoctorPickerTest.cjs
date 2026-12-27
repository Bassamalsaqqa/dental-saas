const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('public/assets/js/studio-patient-picker.js', 'utf8');

class Element {
  constructor() {
    this.children = [];
    this.attrs = {};
    this.listeners = {};
    this.style = {};
    this.dataset = {};
    this.value = '';
    this.classes = new Set();
    this.classList = {
      add: (...names) => names.forEach(name => this.classes.add(name)),
      toggle: (name, force) => {
        const active = force === undefined ? !this.classes.has(name) : Boolean(force);
        if (active) this.classes.add(name);
        else this.classes.delete(name);
        return active;
      },
      contains: name => this.classes.has(name),
    };
    this.isConnected = true;
  }
  setAttribute(key, value) { this.attrs[key] = String(value); }
  hasAttribute(key) { return Object.hasOwn(this.attrs, key); }
  getAttribute(key) { return this.attrs[key]; }
  removeAttribute(key) { delete this.attrs[key]; }
  addEventListener(type, listener) { (this.listeners[type] ||= []).push(listener); }
  dispatchEvent(event) {
    for (const listener of this.listeners[event.type] || []) listener(event);
  }
  fire(type, options = {}) {
    const event = {
      type,
      preventDefault() { this.prevented = true; },
      stopPropagation() { this.stopped = true; },
      ...options,
    };
    this.dispatchEvent(event);
    return event;
  }
  contains(node) {
    return node === this || this.children.some(child => typeof child.contains === 'function' && child.contains(node));
  }
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children = children; }
  before(element) { this.wrapper = element; }
  after() {}
  remove() {}
  closest() { return this.dialog || null; }
  setCustomValidity(message) { this.validation = message; }
  scrollIntoView() {}
  focus() {
    if (this.owner.activeElement === this) return;
    this.owner.activeElement = this;
    this.fire('focus');
  }
  select() { this.selectionWasHighlighted = true; }
  getBoundingClientRect() { return { top: 430, bottom: 474, left: 22, right: 352, width: 330 }; }
  get scrollHeight() { return 400; }
}

function mount(locale, names, { lookup, local = true, initialValue = '2', required = true } = {}) {
  const select = new Element();
  if (local) {
    select.setAttribute('data-studio-local-picker', '');
  } else {
    select.setAttribute('data-studio-patient-picker', '');
  }
  select.id = local ? 'providerSelect' : 'patientSelect';
  select.name = local ? 'provider_user_id' : 'patient_id';
  select.required = required;
  select.options = ['', ...names, ...(local ? ['Retired doctor'] : [])].map((name, index) => {
    const option = new Element();
    option.value = index ? String(index) : '';
    option.textContent = name || (local ? 'Select doctor' : 'Select patient');
    if (local && index > names.length) option.setAttribute('data-picker-retired', '');
    return option;
  });
  select.value = initialValue;
  Object.defineProperty(select, 'selectedOptions', {
    get() { return select.options.filter(option => option.value === select.value); },
  });
  select.labels = [{ textContent: locale === 'ar' ? (local ? 'الطبيب' : 'المريض') : (local ? 'Doctor' : 'Patient') }];
  select.dataset = {
    placeholder: locale === 'ar' ? 'ابحث باسم الطبيب' : 'Search by doctor name',
    searchEmpty: locale === 'ar' ? 'لا نتائج' : 'No results',
    searchLoading: locale === 'ar' ? 'جاري البحث' : 'Searching',
    searchFailed: locale === 'ar' ? 'تعذر البحث' : 'Search failed',
    clearLabel: locale === 'ar' ? 'امسح اختيار الطبيب' : 'Clear selected doctor',
    url: 'https://synthetic.invalid/api/search/patients',
  };
  select.dialog = new Element();
  const docListeners = {};
  const document = {
    documentElement: { dir: locale === 'ar' ? 'rtl' : 'ltr' },
    createElement() { const el = new Element(); el.owner = this; return el; },
    createElementNS() { return this.createElement(); },
    querySelectorAll() { return [select]; },
    getElementById() { return null; },
    addEventListener(type, listener) { (docListeners[type] ||= []).push(listener); },
    fire(type, options = {}) {
      const event = { type, preventDefault() { this.prevented = true; }, stopPropagation() { this.stopped = true; }, ...options };
      for (const listener of docListeners[type] || []) listener(event);
      return event;
    },
  };
  const window = {
    searchRecovery: code => String(code || 'offline'),
    visualViewport: { width: 360, height: 555, addEventListener() {} },
    jQuery: local ? { fn: { select2() { assert.fail('Local picker invoked Select2'); } } } : undefined,
    addEventListener() {},
  };
  const timers = [];
  vm.runInNewContext(source, {
    window, document, AbortController, queueMicrotask, URL,
    location: { origin: 'https://synthetic.invalid' },
    setTimeout: (fn) => { timers.push(fn); return timers.length; },
    clearTimeout() {},
    Event: class { constructor(type) { this.type = type; } },
    fetch: local
      ? () => { assert.fail('Local picker made a network request'); }
      : lookup || (() => Promise.resolve({ ok: true, status: 200, redirected: false, url: 'https://synthetic.invalid/api/search/patients', json: async () => ({ results: [{ id: 99, text: 'Remote Match' }], pagination: { more: false } }) })),
  });
  return { document, select, timers };
}

const variants = ['Amal Ali', 'Amal Alia', 'Amal Aliah', 'Amal Anas', 'Amaal Ali', 'Amal','Amal Al', 'Amal Atif',
  'أمل علي', 'أمل عليا', 'أمل علياء', 'أمل أنس', 'أمل عماد', 'أمل', 'آمال علي', 'أمل عاطف'];

for (const locale of ['en', 'ar']) {
  const presenter = scenario => execFileSync(process.env.PHP_BINARY || 'php',
    ['tests/_support/fixtures/BookingPresenter.php', locale, scenario], { encoding: 'utf8' });
  const single = presenter('clinic-create');
  assert.match(single, /id="providerSelect"[^>]*>\s*<option value="">[^<]+<\/option><option value="11"\s*>/);
  assert.match(single, /id="roomSelect"[^>]*>[\s\S]*?<option value="31"\s*>/);
  assert.doesNotMatch(single, /data-studio-local-picker/);
  assert.match(presenter('clinic-multiple'), /id="providerSelect"[^>]*data-studio-local-picker/);
  assert.match(presenter('edit-dynamic'), /id="providerSelect"[^>]*data-studio-local-picker[\s\S]*<option value="11" selected/);

  const initialId = locale === 'ar' ? '10' : '2';
  const initialName = variants[Number(initialId) - 1];
  const replacementId = locale === 'ar' ? '9' : '1';
  const replacementName = variants[Number(replacementId) - 1];
  const secondReplacementId = locale === 'ar' ? '11' : '3';
  const secondReplacementName = variants[Number(secondReplacementId) - 1];

  const { select, document } = mount(locale, variants, { initialValue: initialId });
  const [search, clear, value, panel] = select.wrapper.children;
  const [list, status] = panel.children;
  assert.equal(select.value, initialId);
  assert.equal(search.value, initialName);
  assert.equal(search.validation, '');
  assert.equal(clear.hidden, false);
  assert.equal(select.wrapper.classList.contains('has-selection'), true);
  assert.equal(value.name, 'provider_user_id');
  assert.equal(search.name, undefined);
  assert.equal(select.labels[0].htmlFor, search.id);
  assert.equal(search.placeholder, select.dataset.placeholder);
  assert.equal(clear.getAttribute('aria-label'), select.dataset.clearLabel);
  let changes = 0;
  select.addEventListener('change', () => changes++);

  search.focus();
  assert.equal(search.selectionWasHighlighted, true);
  assert.equal(search.getAttribute('aria-expanded'), 'true');
  assert.equal(list.children.length, variants.length);
  assert.equal(panel.dir, document.documentElement.dir);
  assert.equal(panel.style.width, '330px');
  assert.ok(parseFloat(panel.style.left) + parseFloat(panel.style.width) <= 348);
  assert.ok(parseFloat(panel.style.top) < 430, 'Mobile picker opens above the input when space is limited');

  const staleOption = list.children[Number(replacementId) - 1];
  select.options[Number(replacementId)].disabled = true;
  select.fire('studio:choices');
  assert.ok(!list.children.some(entry => entry.textContent === replacementName));
  staleOption.fire('click');
  assert.equal(select.value, initialId);
  select.options[Number(replacementId)].disabled = false;
  select.fire('studio:choices');
  assert.equal(list.children.length, variants.length);

  // Typing to browse keeps committed doctor ID and fires zero change events
  search.value = locale === 'ar' ? 'امل عَلي' : 'AMAL ALI';
  search.fire('input');
  const filtered = list.children.map(option => option.textContent);
  assert.deepEqual(filtered, locale === 'ar' ? variants.slice(8, 11) : variants.slice(0, 3));
  assert.equal(select.value, initialId);
  assert.equal(changes, 0);
  assert.equal(search.validation, '');
  assert.equal(list.children[1].getAttribute('aria-selected'), 'true');

  // Escape resets displayed query to committed name with no resource change
  const escapeEv = search.fire('keydown', { key: 'Escape' });
  assert.equal(escapeEv.prevented, true);
  assert.equal(escapeEv.stopped, true);
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  assert.equal(select.value, initialId);
  assert.equal(search.value, initialName);
  assert.equal(changes, 0);

  // Reopening with an arrow activates an option without committing a change.
  for (const [key, index] of [['ArrowDown', 0], ['ArrowUp', variants.length - 1]]) {
    assert.equal(search.fire('keydown', { key }).prevented, true);
    assert.equal(search.getAttribute('aria-activedescendant'), list.children[index].id);
    search.fire('keydown', { key: key === 'ArrowDown' ? 'ArrowUp' : 'ArrowDown' });
    assert.equal(list.children[index].classList.contains('is-active'), false);
    assert.equal(list.children.filter(node => node.classList.contains('is-active')).length, 1);
    search.fire('keydown', { key: 'Escape' });
    assert.equal(select.value, initialId);
    assert.equal(changes, 0);
  }

  // Typing no-match then outside click resets displayed query to committed name with no change
  search.fire('click');
  search.value = 'no match';
  search.fire('input');
  assert.equal(status.textContent, select.dataset.searchEmpty);
  assert.equal(select.value, initialId);
  assert.equal(changes, 0);
  const insideNode = new Element();
  panel.append(insideNode);
  document.fire('pointerdown', { target: insideNode });
  assert.equal(search.getAttribute('aria-expanded'), 'true', 'Pointerdown inside panel keeps picker open');
  const outsideNode = new Element();
  document.fire('pointerdown', { target: outsideNode });
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  assert.equal(select.value, initialId);
  assert.equal(search.value, initialName);
  assert.equal(changes, 0);

  // Tab closes and resets displayed query to committed name with no change
  search.fire('click');
  search.value = 'other doctor query';
  search.fire('input');
  assert.equal(search.fire('keydown', { key: 'Tab' }).prevented, undefined);
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  assert.equal(select.value, initialId);
  assert.equal(search.value, initialName);
  assert.equal(changes, 0);

  // Focus moving outside wrapper (e.g. mobile Next) and dialog close reset query with no change
  search.fire('click');
  search.value = 'another query';
  search.fire('input');
  select.wrapper.fire('focusout', { relatedTarget: outsideNode });
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  assert.equal(search.value, initialName);
  assert.equal(select.value, initialId);
  assert.equal(changes, 0);

  search.fire('click');
  search.value = 'dialog close query';
  search.fire('input');
  select.dialog.fire('close');
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  assert.equal(search.value, initialName);
  assert.equal(select.value, initialId);
  assert.equal(changes, 0);

  // Choosing the already-committed doctor restores query without firing a spurious change
  search.fire('click');
  search.value = locale === 'ar' ? 'امل' : 'Amal';
  search.fire('input');
  const sameOption = list.children.find(option => option.textContent === initialName);
  sameOption.fire('click');
  assert.equal(select.value, initialId);
  assert.equal(search.value, initialName);
  assert.equal(changes, 0);
  assert.equal(search.getAttribute('aria-expanded'), 'false');

  // Selecting a replacement doctor via keyboard fires exactly one change event
  search.fire('click');
  search.value = locale === 'ar' ? 'امل عَلي' : 'AMAL ALI';
  search.fire('input');
  assert.equal(search.fire('keydown', { key: 'ArrowDown' }).prevented, true);
  assert.equal(search.getAttribute('aria-activedescendant'), list.children[0].id);
  assert.equal(search.fire('keydown', { key: 'Enter' }).prevented, true);
  assert.equal(select.value, replacementId);
  assert.equal(search.value, replacementName);
  assert.equal(changes, 1);
  assert.equal(search.validation, '');
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  assert.equal(document.activeElement, search);

  // Pointer selection of another replacement doctor fires one change event
  search.fire('click');
  search.value = secondReplacementName;
  search.fire('input');
  list.children[0].fire('click');
  assert.equal(select.value, secondReplacementId);
  assert.equal(search.value, secondReplacementName);
  assert.equal(changes, 2);
  assert.equal(document.activeElement, search);

  // Explicit clear button clears selection with one change event and restores required validation
  clear.focus();
  clear.fire('click');
  assert.equal(select.value, '');
  assert.equal(search.value, '');
  assert.equal(clear.hidden, true);
  assert.equal(select.wrapper.classList.contains('has-selection'), false);
  assert.ok(search.validation, 'Required validation fails after explicit clear');
  assert.equal(changes, 3);
  assert.equal(document.activeElement, search);
  assert.equal(search.getAttribute('aria-expanded'), 'true');
  assert.equal(list.children.length, variants.length);

  // When empty and required, typing then cancelling with Escape leaves no misleading query and stays invalid
  search.value = 'uncommitted query';
  search.fire('input');
  assert.equal(select.value, '');
  assert.ok(search.validation);
  assert.equal(changes, 3);
  search.fire('keydown', { key: 'Escape' });
  assert.equal(search.value, '');
  assert.equal(select.value, '');
  assert.ok(search.validation);
  assert.equal(changes, 3);

  // Retired committed doctor stays preserved across search + cancel
  const retired = mount(locale, variants, { initialValue: String(variants.length + 1) });
  const [retiredSearch, , , retiredPanel] = retired.select.wrapper.children;
  const [retiredList] = retiredPanel.children;
  let retiredChanges = 0;
  retired.select.addEventListener('change', () => retiredChanges++);
  assert.equal(retiredSearch.value, 'Retired doctor');
  retiredSearch.focus();
  assert.equal(retiredList.children.length, variants.length);
  retiredSearch.value = locale === 'ar' ? 'أمل' : 'Amal';
  retiredSearch.fire('input');
  assert.equal(retired.select.value, String(variants.length + 1));
  assert.equal(retiredChanges, 0);
  retiredSearch.fire('keydown', { key: 'Escape' });
  assert.equal(retiredSearch.value, 'Retired doctor');
  assert.equal(retired.select.value, String(variants.length + 1));
  assert.equal(retiredChanges, 0);

  // Patient replacement cannot submit the previous ID or notify clinical listeners before selection
  const remote = mount(locale, ['Patient One'], { local: false, initialValue: '1' });
  const [remoteSearch] = remote.select.wrapper.children;
  let remoteChanges = 0;
  remote.select.addEventListener('change', () => remoteChanges++);
  remoteSearch.value = 'Patient Two';
  remoteSearch.fire('input');
  assert.equal(remote.select.value, '');
  assert.equal(remoteChanges, 0);
  assert.equal(remoteSearch.value, 'Patient Two');
  remoteSearch.fire('keydown', { key: 'Escape' });
  assert.equal(remote.select.value, '1');
  assert.equal(remoteSearch.value, 'Patient One');
  assert.equal(remoteChanges, 0);
  remoteSearch.value = 'Next';
  remoteSearch.fire('input');
  remote.select.wrapper.children[1].fire('click');
  remoteSearch.fire('keydown', { key: 'Escape' });
  assert.equal(remote.select.value, '');
  assert.equal(remoteChanges, 1);
}
async function patientRecovery(locale) {
  const names = locale === 'ar' ? ['أمل', 'ليلى'] : ['Amal', 'Leila'];
  const response = { ok: true, status: 200, json: async () => ({ results: [{ id: 2, text: names[1] }] }) };
  let mode, finish, calls = 0, expectedQuery = names[1];
  const lookup = async url => {
    calls++;
    assert.equal(url.searchParams.get('q'), expectedQuery);
    if (mode === 'late') return new Promise(resolve => { finish = resolve; });
    if (mode === 'offline') throw Error('offline');
    return mode === 200 ? response : { status: mode };
  };
  const { document, select, timers } = mount(locale, names, { local: false, initialValue: '1', lookup });
  const [search, , , panel] = select.wrapper.children;
  const [list, status, retry] = panel.children;
  const flush = () => new Promise(resolve => setImmediate(resolve));
  const key = key => search.fire('keydown', { key });
  const replace = async () => {
    search.value = names[1];
    search.fire('input');
    assert.equal(select.value, '');
    timers.pop()();
    await flush();
  };
  const optional = mount(locale, names, { local:false, initialValue:'1', required:false }).select;
  const [filter, clearFilter] = optional.wrapper.children;
  filter.value = names[1];
  filter.fire('input');
  filter.fire('keydown', {key:'Tab'});
  assert.ok(filter.validation);
  clearFilter.fire('click');
  assert.equal(filter.validation, '');
  assert.equal(optional.value, '');
  let changes = 0;
  select.addEventListener('change', () => changes++);
  for (mode of [401, 403, 'offline']) {
    await replace();
    assert.equal(status.textContent, String(mode));
    assert.equal(retry.hidden, mode === 403);
    assert.equal(search.value, names[1]);
    assert.equal(select.value, '');
    if (mode === 403) {
      const before = calls;
      key('Enter');
      assert.equal(calls, before);
    }
    document.fire('pointerdown', { target: document.createElement('button') });
    assert.equal(select.value, '');
    key('Escape');
    assert.equal(select.value, '1');
  }
  mode = 'late';
  await replace();
  key('Escape');
  finish(response);
  await flush();
  assert.equal(list.children.length, 0);
  assert.equal(search.value, names[0]);
  assert.equal(changes, 0);
  mode = 401;
  await replace();
  mode = 200;
  key('Enter');
  await flush();
  key('ArrowDown');
  key('Enter');
  assert.equal(select.value, '2');
  assert.equal(search.value, names[1]);
  assert.equal(changes, 1);
  mode = 'late';
  await replace();
  select.wrapper.children[1].fire('click');
  finish(response);
  await flush();
  assert.equal(list.children.length, 0);
  assert.equal(select.value, '');

  // A remote arrow-open waits for its own results and respects cancellation.
  expectedQuery = '';
  key('ArrowDown');
  key('Escape');
  finish(response);
  await flush();
  assert.equal(list.children.length, 0);
  key('ArrowUp');
  finish(response);
  await flush();
  assert.equal(search.getAttribute('aria-activedescendant'), list.children[0].id);
  assert.equal(select.value, '');
  key('Enter');
  assert.equal(select.value, '2');
}
Promise.all(['en', 'ar'].map(patientRecovery)).then(() => {
  console.log('Studio doctor and patient pickers passed EN/AR selection, cancellation, recovery and delayed response checks.');
}).catch(error => { console.error(error); process.exitCode = 1; });
