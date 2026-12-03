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
    this.classList = { add() {}, toggle() {} };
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

function mount(locale, names) {
  const select = new Element();
  select.setAttribute('data-studio-local-picker', '');
  select.id = 'providerSelect';
  select.name = 'provider_user_id';
  select.required = true;
  select.options = ['', ...names, 'Retired doctor'].map((name, index) => {
    const option = new Element();
    option.value = index ? String(index) : '';
    option.textContent = name || 'Select doctor';
    if (index > names.length) option.setAttribute('data-picker-retired', '');
    return option;
  });
  select.value = '2';
  Object.defineProperty(select, 'selectedOptions', {
    get() { return select.options.filter(option => option.value === select.value); },
  });
  select.labels = [{ textContent: locale === 'ar' ? 'الطبيب' : 'Doctor' }];
  select.dataset = {
    placeholder: locale === 'ar' ? 'ابحث باسم الطبيب' : 'Search by doctor name',
    searchEmpty: locale === 'ar' ? 'لا نتائج' : 'No results',
    clearLabel: locale === 'ar' ? 'امسح اختيار الطبيب' : 'Clear selected doctor',
  };
  select.dialog = new Element();
  const document = {
    documentElement: { dir: locale === 'ar' ? 'rtl' : 'ltr' },
    createElement() { const el = new Element(); el.owner = this; return el; },
    createElementNS() { return this.createElement(); },
    querySelectorAll() { return [select]; },
    getElementById() { return null; },
    addEventListener() {},
  };
  const window = {
    visualViewport: { width: 360, height: 555, addEventListener() {} },
    jQuery: { fn: { select2() { assert.fail('Local picker invoked Select2'); } } },
    addEventListener() {},
  };
  vm.runInNewContext(source, {
    window, document, AbortController, queueMicrotask,
    Event: class { constructor(type) { this.type = type; } },
    fetch() { assert.fail('Local picker made a network request'); },
  });
  return { document, select };
}

const variants = ['Amal Ali', 'Amal Alia', 'Amal Aliah', 'Amal Anas', 'Amaal Ali', 'Amal','Amal Al', 'Amal Atif',
  'أمل علي', 'أمل عليا', 'أمل علياء', 'أمل أنس', 'أمل عماد', 'أمل', 'آمال علي', 'أمل عاطف'];

for (const locale of ['en', 'ar']) {
  const presenter = scenario => execFileSync(process.env.PHP_BINARY || 'php',
    ['tests/_support/fixtures/BookingPresenter.php', locale, scenario], { encoding: 'utf8' });
  const single = presenter('clinic-create');
  assert.match(single, /id="providerSelect"[^>]*>\s*<option value="">[^<]+<\/option><option value="11" selected/);
  assert.match(single, /id="roomSelect"[^>]*>[\s\S]*?<option value="31" selected/);
  assert.doesNotMatch(single, /data-studio-local-picker/);
  assert.match(presenter('clinic-multiple'), /id="providerSelect"[^>]*data-studio-local-picker/);

  const { select, document } = mount(locale, variants);
  const [search, clear, value, panel] = select.wrapper.children;
  const [list, status] = panel.children;
  assert.equal(select.value, '2');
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

  search.value = locale === 'ar' ? 'امل عَلي' : 'AMAL ALI';
  search.fire('input');
  const filtered = list.children.map(option => option.textContent);
  assert.deepEqual(filtered, locale === 'ar' ? variants.slice(8, 11) : variants.slice(0, 3));
  assert.equal(select.value, '');
  assert.ok(search.validation);
  assert.equal(search.fire('keydown', { key: 'ArrowDown' }).prevented, true);
  assert.equal(search.getAttribute('aria-activedescendant'), list.children[0].id);
  search.fire('keydown', { key: 'ArrowDown' });
  assert.equal(search.fire('keydown', { key: 'Enter' }).prevented, true);
  assert.equal(select.value, locale === 'ar' ? '10' : '2');
  assert.equal(changes, 2);
  assert.equal(search.validation, '');
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  assert.equal(document.activeElement, search);

  search.fire('click');
  assert.equal(search.fire('keydown', { key: 'Escape' }).stopped, true);
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  search.fire('click');
  assert.equal(search.fire('keydown', { key: 'Tab' }).prevented, undefined);
  assert.equal(search.getAttribute('aria-expanded'), 'false');
  search.value = 'no match';
  search.fire('input');
  assert.equal(status.textContent, select.dataset.searchEmpty);
  search.value = locale === 'ar' ? 'أمل عليا' : 'Amal Alia';
  search.fire('input');
  list.children[0].fire('click');
  assert.equal(select.value, locale === 'ar' ? '10' : '2');
  assert.equal(document.activeElement, search);
  select.dialog.fire('close');
  assert.equal(search.getAttribute('aria-expanded'), 'false');
}
console.log('Studio doctor picker: EN/AR search, 16 similar names, keyboard/focus, mobile viewport and pointer selection passed.');
