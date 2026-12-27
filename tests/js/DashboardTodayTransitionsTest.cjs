'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const jsPath = path.join(__dirname, '../../public/assets/js/studio-today-transitions.js');
const source = fs.readFileSync(jsPath, 'utf8');
const freshRevision = 'b'.repeat(64);

// Simple DOM element mock for headless testing
function createElement(tagName, attributes = {}) {
  const children = [];
  const classList = new Set();
  const dataset = {};
  const attrs = {};
  const listeners = new Map();

  if (attributes.className) {
    attributes.className.split(/\s+/).filter(Boolean).forEach(c => classList.add(c));
  }
  if (attributes.dataset) {
    Object.assign(dataset, attributes.dataset);
  }

  const el = {
    tagName: tagName.toUpperCase(),
    nodeType: 1,
    children,
    dataset,
    disabled: false,
    type: attributes.type || '',
    name: attributes.name || '',
    value: attributes.value || '',
    action: attributes.action || '',
    method: attributes.method || 'POST',
    textContent: attributes.textContent || '',
    hidden: false,
    parentNode: null,
    _focused: false,

    get parentElement() {
      return this.parentNode;
    },

    get firstElementChild() {
      return children[0] || null;
    },

    append(child) {
      child.remove();
      this.appendChild(child);
    },

    contains(node) {
      return node === this || children.some(child => child.contains(node));
    },

    get className() {
      return Array.from(classList).join(' ');
    },
    set className(val) {
      classList.clear();
      if (val) val.split(/\s+/).filter(Boolean).forEach(c => classList.add(c));
    },

    classList: {
      add: (...tokens) => tokens.forEach(t => classList.add(t)),
      remove: (...tokens) => tokens.forEach(t => classList.delete(t)),
      toggle: (token, force) => {
        if (force === undefined) {
          classList.has(token) ? classList.delete(token) : classList.add(token);
        } else if (force) {
          classList.add(token);
        } else {
          classList.delete(token);
        }
      },
      contains: token => classList.has(token),
    },

    addEventListener(event, fn) {
      if (!listeners.has(event)) listeners.set(event, []);
      listeners.get(event).push(fn);
    },

    removeEventListener(event, fn) {
      if (!listeners.has(event)) return;
      const list = listeners.get(event);
      const idx = list.indexOf(fn);
      if (idx !== -1) list.splice(idx, 1);
    },

    dispatchEvent(evt) {
      const type = typeof evt === 'string' ? evt : evt.type;
      const list = listeners.get(type);
      if (list) {
        list.forEach(fn => fn.call(el, evt));
      }
    },

    click() {
      this.dispatchEvent({ type: 'click', target: el, preventDefault() {} });
    },

    getAttribute(name) {
      if (name === 'aria-busy') return attrs['aria-busy'] || null;
      if (name === 'aria-label') return attrs['aria-label'] || null;
      if (name === 'aria-disabled') return attrs['aria-disabled'] || null;
      if (name === 'content') return attrs['content'] || null;
      if (name === 'hidden') return this.hidden ? '' : null;
      return attrs[name] || null;
    },

    setAttribute(name, val) {
      attrs[name] = String(val);
      if (name === 'aria-busy') this['aria-busy'] = String(val);
      if (name === 'content') this.content = String(val);
      if (name === 'hidden') this.hidden = true;
    },

    removeAttribute(name) {
      delete attrs[name];
      if (name === 'aria-busy') delete this['aria-busy'];
      if (name === 'hidden') this.hidden = false;
    },

    hasAttribute(name) {
      return name in attrs;
    },

    cloneNode() {
      const copy = createElement(this.tagName, {className: this.className, textContent: this.textContent});
      copy.href = this.href;
      copy.setAttribute('aria-label', this.getAttribute('aria-label'));
      return copy;
    },

    appendChild(child) {
      child.parentNode = el;
      children.push(child);
      return child;
    },

    insertBefore(newNode, referenceNode) {
      const idx = children.indexOf(referenceNode);
      newNode.parentNode = el;
      if (idx !== -1) {
        children.splice(idx, 0, newNode);
      } else {
        children.push(newNode);
      }
      return newNode;
    },

    remove() {
      if (this.parentNode) {
        const idx = this.parentNode.children.indexOf(this);
        if (idx !== -1) {
          this.parentNode.children.splice(idx, 1);
        }
        this.parentNode = null;
      }
    },

    replaceChildren(...newChildren) {
      children.length = 0;
      newChildren.forEach(c => {
        c.parentNode = el;
        children.push(c);
      });
    },

    focus() {
      this._focused = true;
    },

    closest(selector) {
      let current = this;
      while (current) {
        if (current.matches && current.matches(selector)) return current;
        current = current.parentNode;
      }
      return null;
    },

    matches(selector) {
      if (!selector) return false;
      if (selector === '[hidden]') return this.hidden;
      if (selector === 'form[data-appointment-transition]') {
        return this.tagName === 'FORM' && ('appointmentTransition' in dataset || 'data-appointment-transition' in attrs);
      }
      if (selector === 'tr.visit-entry') {
        return this.tagName === 'TR' && classList.has('visit-entry');
      }
      if (selector.startsWith('.')) {
        return classList.has(selector.slice(1));
      }
      if (selector.startsWith('#')) {
        return attrs.id === selector.slice(1);
      }
      return this.tagName === selector.toUpperCase();
    },

    querySelector(selector) {
      return querySelector(this, selector);
    },

    querySelectorAll(selector) {
      return querySelectorAll(this, selector);
    }
  };

  return el;
}

function querySelector(root, selector) {
  const matches = querySelectorAll(root, selector);
  return matches.length > 0 ? matches[0] : null;
}

function querySelectorAll(root, selector) {
  const matches = [];

  function walk(node) {
    if (!node || !node.children) return;
    for (const child of node.children) {
      if (matchesSelector(child, selector)) {
        matches.push(child);
      }
      walk(child);
    }
  }

  function matchesSelector(el, sel) {
    if (/^\[data-[\w-]+\]$/.test(sel)) return el.hasAttribute(sel.slice(1, -1));
    if (sel === '[data-encounter-link] span') {
      return el.tagName === 'SPAN' && el.parentElement.hasAttribute('data-encounter-link');
    }
    if (sel.includes('tr.visit-entry:not([hidden])') || sel.includes('.visit-entry:not([hidden])')) {
      const tr = el.closest && el.closest('.visit-entry');
      return tr && !tr.hidden && el.closest && el.closest('.visit-action') && (el.tagName === 'BUTTON' || el.tagName === 'A');
    }
    if (sel === '[role="tabpanel"]' || sel === '[role=tabpanel]') {
      return el.getAttribute('role') === 'tabpanel';
    }
    if (sel === '[role="tabpanel"]:not([hidden])' || sel === '[role=tabpanel]:not([hidden])') {
      return el.getAttribute('role') === 'tabpanel' && !el.hidden;
    }
    if (sel === 'form[data-appointment-transition]') {
      return el.tagName === 'FORM' && ('appointmentTransition' in el.dataset || el.hasAttribute('data-appointment-transition'));
    }
    if (sel === 'button[type="submit"]' || sel === 'form button[type="submit"]') {
      return el.tagName === 'BUTTON' && el.type === 'submit';
    }
    const input = sel.match(/^input\[name="(\w+)"\]$/);
    if (input) return el.tagName === 'INPUT' && el.name === input[1];
    if (sel === 'a:not([hidden])') return el.tagName === 'A' && !el.hidden;
    if (sel === 'button, a:not([hidden])') return el.tagName === 'BUTTON' || (el.tagName === 'A' && !el.hidden);
    if (sel === 'button, a') {
      return el.tagName === 'BUTTON' || el.tagName === 'A';
    }
    if (sel === 'input') {
      return el.tagName === 'INPUT';
    }
    if (sel.includes('data-filter=')) {
      const m = sel.match(/data-filter="?([^"\]]+)"?/);
      const matchesFilter = Boolean(m && el.dataset.filter === m[1]);
      if (sel.includes('.filter-btn')) {
        return matchesFilter && Boolean(el.classList && el.classList.contains('filter-btn'));
      }
      return matchesFilter;
    }
    if (sel.includes('.filter-btn.active')) {
      return el.classList && el.classList.contains('filter-btn') && el.classList.contains('active');
    }
    if (sel.includes('.filter-btn')) {
      return el.classList && el.classList.contains('filter-btn');
    }
    if (sel.includes('.filter-count')) {
      return el.classList && el.classList.contains('filter-count');
    }
    if (sel.includes('.filter-empty')) {
      return el.classList && el.classList.contains('filter-empty');
    }
    if (sel.includes('.visit-filters-bar')) {
      return el.classList && el.classList.contains('visit-filters-bar');
    }
    if (sel.startsWith('.')) {
      return el.classList && el.classList.contains(sel.slice(1));
    }
    if (sel.includes('.')) {
      const [tag, cls] = sel.split('.');
      return el.tagName === tag.toUpperCase() && el.classList && el.classList.contains(cls);
    }
    return el.tagName === sel.toUpperCase();
  }

  walk(root);
  return matches;
}

function addInspector(container) {
  for (const row of container.querySelectorAll('.visit-entry')) {
    const meta = row.appendChild(createElement('DIV', {className: 'visit-card-meta'}));
    const person = meta.appendChild(createElement('A', {className: 'visit-person'}));
    person.appendChild(createElement('STRONG', {className: 'patient-name', textContent: row.dataset.patientName}));
    const details = meta.appendChild(createElement('A', {className: 'visit-link'}));
    details.href = '/appointment/' + row.dataset.visitId;
    details.appendChild(createElement('SPAN', {className: 'visit-time-val', textContent: '09:00'}));
    const slot = row.appendChild(createElement('DIV', {className: 'visit-action-slot'}));
    slot.append(row.querySelector('.visit-action'));
  }
  const dock = container.appendChild(createElement('DIV'));
  const pane = dock.appendChild(createElement('SECTION'));
  pane.setAttribute('data-visit-pane', '');
  pane.hidden = true;
  const names = [];
  const title = pane.appendChild(createElement('H2'));
  Object.defineProperty(title, 'textContent', {
    get: () => names.at(-1) || '',
    set: name => names.push(name),
  });
  for (const key of ['visit-tools', 'visit-more', 'dismiss-visit', 'status', 'time', 'date', 'duration', 'type',
    'code', 'phone', 'doctor', 'room', 'details-link', 'encounter-link']) {
    const field = pane.appendChild(createElement(key.endsWith('-link') ? 'A' : 'DIV'));
    field.setAttribute('data-' + key, '');
    if (key === 'encounter-link') field.appendChild(createElement('SPAN'));
  }
  const sheet = container.appendChild(createElement('DIALOG'));
  sheet.id = 'visit-sheet';
  sheet.showModal = () => assert.fail('Startup must not open a visit sheet');
  return {pane, sheet, names, styleReads: []};
}

// Harness to run script in synthetic sandbox
function setupHarness(fetchHandler, options = {}) {
  const eventListeners = new Map();

  const configEl = createElement('DIV', {
    dataset: {
      visitStarted: 'Visit started', visitDetails: 'Appointment details',
      actionArrival: 'Arrival',
      actionReady: 'Ready',
      actionStartVisit: 'Start visit',
      finishCare: 'Finish care',
      actionView: 'View',
      statusUpdating: 'Updating...',
      reviewChanged: 'Reopen this booking',
      statusStale: 'The appointment status has changed. Please review the updated status.',
      statusError: 'Unable to update status. Please review and refresh before trying again.',
      statusUncertain: 'Cannot confirm change. Please review or refresh before another change.',
      baseUrl: '/appointment/',
      canEdit: options.canEdit !== undefined ? String(options.canEdit) : '1',
      labelScheduled: 'Scheduled',
      labelConfirmed: 'Confirmed',
      labelArrived: 'Arrived',
      labelReady: 'Ready',
      labelIn_chair: 'In chair',
      labelCheckout: 'Checkout',
      labelCompleted: 'Completed',
    }
  });

  const metaCsrfToken = createElement('META');
  metaCsrfToken.name = 'csrf-token';
  metaCsrfToken.setAttribute('content', 'token-initial-111');

  const metaCsrfName = createElement('META');
  metaCsrfName.name = 'csrf-name';
  metaCsrfName.setAttribute('content', 'csrf_test_name');

  const metaCsrfHeader = createElement('META');
  metaCsrfHeader.name = 'csrf-header';
  metaCsrfHeader.setAttribute('content', 'X-CSRF-TOKEN');

  const container = createElement('DIV', { className: 'dashboard-workspace' });

  const filterBar = createElement('DIV', { className: 'visit-filters-bar' });
  const filterGroup = createElement('DIV', { className: 'filter-group' });
  const btnAll = createElement('BUTTON', { className: 'filter-btn active', dataset: { filter: 'all' } });
  const countAll = createElement('SPAN', { className: 'filter-count', textContent: '(1)' });
  btnAll.appendChild(countAll);
  const btnWait = createElement('BUTTON', { className: 'filter-btn', dataset: { filter: 'waiting' } });
  const countWait = createElement('SPAN', { className: 'filter-count', textContent: '(0)' });
  btnWait.appendChild(countWait);
  const btnInChair = createElement('BUTTON', { className: 'filter-btn', dataset: { filter: 'in_chair' } });
  const countInChair = createElement('SPAN', { className: 'filter-count', textContent: '(0)' });
  btnInChair.appendChild(countInChair);
  const btnOther = createElement('BUTTON', { className: 'filter-btn', dataset: { filter: 'other' } });
  btnOther.hidden = true;
  const countOther = createElement('SPAN', { className: 'filter-count', textContent: '(0)' });
  btnOther.appendChild(countOther);

  filterGroup.appendChild(btnAll);
  filterGroup.appendChild(btnWait);
  filterGroup.appendChild(btnInChair);
  filterGroup.appendChild(btnOther);
  filterBar.appendChild(filterGroup);
  container.appendChild(filterBar);

  const panelToday = createElement('DIV', { className: 'tabpanel-today' });
  panelToday.setAttribute('id', 'panel-today');
  panelToday.setAttribute('role', 'tabpanel');

  const todayCount = createElement('SPAN');
  const completedLink = panelToday.appendChild(createElement('A'));
  const completedCount = completedLink.appendChild(createElement('SPAN', {textContent: String(options.completed || 0)}));
  const finished = panelToday.appendChild(createElement('DIV'));
  const tableScroll = createElement('DIV', { className: 'visit-deck visit-table-scroll' });
  const table = createElement('TABLE', { className: 'visit-table' });
  const tbody = createElement('TBODY');
  table.appendChild(tbody);
  tableScroll.appendChild(table);
  const handoff = createElement('DIV');
  panelToday.appendChild(handoff);
  panelToday.appendChild(tableScroll);

  const filterEmpty = createElement('P', { className: 'filter-empty', textContent: 'No matching records.' });
  filterEmpty.hidden = true;
  panelToday.appendChild(filterEmpty);

  container.appendChild(panelToday);

  const patientName1 = options.patientName !== undefined ? options.patientName : 'Sarah Jenkins';
  const initialStage = options.initialStage || 'scheduled';
  const initialTargetStatus = options.initialTargetStatus || 'arrived';
  const initialButtonText = options.initialButtonText || 'Arrival';

  const row = createElement('TR', {
    className: 'visit-entry',
    dataset: {
      visitId: '42',
      recordRevision: 'a'.repeat(64),
      stage: initialStage,
      patientName: patientName1,
      encounterType: options.encounterType !== undefined ? options.encounterType : 'view',
      encounterUrl: options.encounterUrl !== undefined ? options.encounterUrl : '/examination/801?return_to=dashboard',
      encounterLabel: options.encounterLabel !== undefined ? options.encounterLabel : 'Open examination',
      encounterAriaLabel: options.encounterAriaLabel !== undefined ? options.encounterAriaLabel : ('Open examination - ' + patientName1),
    }
  });
  const idCell1 = createElement('TD', { className: 'visit-identity' });
  const idStrong1 = createElement('STRONG', { textContent: patientName1 });
  idCell1.appendChild(idStrong1);
  if (options.code) idCell1.appendChild(createElement('SMALL', { className: 'patient-code', textContent: options.code }));
  row.appendChild(idCell1);
  tbody.appendChild(row);

  let secondRow = null;
  let secondBtn = null;
  let secondForm = null;
  if (options.addSecondRow) {
    const patientName2 = options.secondPatientName !== undefined ? options.secondPatientName : 'Tariq Mansour';
    secondRow = createElement('TR', {
      className: 'visit-entry',
      dataset: { visitId: '43', stage: 'scheduled', patientName: patientName2 }
    });
    const idCell2 = createElement('TD', { className: 'visit-identity' });
    const idStrong2 = createElement('STRONG', { textContent: patientName2 });
    idCell2.appendChild(idStrong2);
    secondRow.appendChild(idCell2);

    const secondStatusCell = createElement('TD', { className: 'visit-status' });
    const secondStatusBadge = createElement('SPAN', { className: 'status-badge status-scheduled' });
    const secondStatusBadgeText = createElement('SPAN', { className: 'status-badge-text', textContent: 'Scheduled' });
    secondStatusBadge.appendChild(secondStatusBadgeText);
    secondStatusCell.appendChild(secondStatusBadge);
    secondRow.appendChild(secondStatusCell);

    const secondActionCell = createElement('TD', { className: 'visit-action' });
    const secondActionGroup = createElement('DIV', { className: 'visit-action-group' });
    secondForm = createElement('FORM', {
      method: 'POST',
      action: '/appointment/43/transition',
      dataset: { appointmentTransition: '1' }
    });
    const secondCsrf = createElement('INPUT', { type: 'hidden', name: 'csrf_test_name', value: 'token-initial-111' });
    const secondStatus = createElement('INPUT', { type: 'hidden', name: 'status', value: 'arrived' });
    const secondExpected = createElement('INPUT', { type: 'hidden', name: 'expected_status', value: 'scheduled' });
    secondBtn = createElement('BUTTON', { type: 'submit', className: 'button primary transition-btn', textContent: 'Arrival' });
    secondBtn.setAttribute('aria-label', 'Arrival - ' + patientName2);
    secondForm.appendChild(secondCsrf);
    secondForm.appendChild(secondStatus);
    secondForm.appendChild(secondExpected);
    secondForm.appendChild(secondBtn);
    secondActionGroup.appendChild(secondForm);
    secondActionCell.appendChild(secondActionGroup);
    secondRow.appendChild(secondActionCell);
    tbody.appendChild(secondRow);
  }

  const statusCell = createElement('TD', { className: 'visit-status' });
  const statusBadge = createElement('SPAN', { className: 'status-badge status-scheduled' });
  const statusBadgeText = createElement('SPAN', { className: 'status-badge-text', textContent: 'Scheduled' });
  statusBadge.appendChild(statusBadgeText);
  statusCell.appendChild(statusBadge);
  row.appendChild(statusCell);

  const actionCell = createElement('TD', { className: 'visit-action' });
  const actionGroup = createElement('DIV', { className: 'visit-action-group' });
  const form = createElement('FORM', {
    method: 'POST',
    action: '/appointment/42/transition',
    dataset: { appointmentTransition: '1' }
  });

  const csrfInput = createElement('INPUT', { type: 'hidden', name: 'csrf_test_name', value: 'token-initial-111' });
  const statusInput = createElement('INPUT', { type: 'hidden', name: 'status', value: initialTargetStatus });
  const expectedInput = createElement('INPUT', { type: 'hidden', name: 'expected_status', value: initialStage });
  const button = createElement('BUTTON', {
    type: 'submit',
    className: 'button primary transition-btn',
    textContent: initialButtonText
  });
  button.setAttribute('aria-label', initialButtonText + ' - ' + patientName1);

  form.appendChild(csrfInput);
  form.appendChild(statusInput);
  form.appendChild(expectedInput);
  form.appendChild(button);
  actionGroup.appendChild(form);
  actionCell.appendChild(actionGroup);
  row.appendChild(actionCell);

  let visitFilter = null;
  if (options.filterValue !== undefined) {
    visitFilter = createElement('SELECT', { value: options.filterValue });
    visitFilter.setAttribute('id', 'visit-filter');
  }
  let panelUpcoming;
  if (options.upcoming) {
    panelUpcoming = container.appendChild(createElement('DIV'));
    panelUpcoming.hidden = true;
    panelUpcoming.appendChild(createElement('ARTICLE', {className: 'visit-entry', dataset: {stage: 'scheduled'}}));
    visitFilter.appendChild(createElement('OPTION', {value: 'waiting'})).setAttribute('data-today-only', '');
  }

  const inspector = options.inspector ? addInspector(container) : null;
  const documentMock = {
    addEventListener(event, fn) {
      if (!eventListeners.has(event)) eventListeners.set(event, []);
      eventListeners.get(event).push(fn);
    },
    getElementById(id) {
      if (id === 'today-transitions-config') return configEl;
      if (id === 'visit-filter') return visitFilter;
      if (id === 'visit-handoff') return handoff;
      if (id === 'visit-sheet') return inspector?.sheet;
      if (id === 'panel-today') return panelToday;
      if (id === 'panel-upcoming') return panelUpcoming;
      if (id === 'count-tab-today') return todayCount;
      if (id === 'today-completed') return completedLink;
      if (id === 'count-completed') return completedCount;
      if (id === 'today-finished') return finished;
      return null;
    },
    querySelector(selector) {
      if (selector === 'meta[name="csrf-token"]') return metaCsrfToken;
      if (selector === 'meta[name="csrf-name"]') return metaCsrfName;
      if (selector === 'meta[name="csrf-header"]') return metaCsrfHeader;
      if (selector.startsWith('#')) return this.getElementById(selector.slice(1));
      return querySelector(container, selector);
    },
    querySelectorAll(selector) {
      if (selector === 'input[name="csrf_test_name"]') {
        return [csrfInput];
      }
      return querySelectorAll(container, selector);
    },
    createElement(tagName) {
      return createElement(tagName);
    }
  };

  let refreshedToken = null;
  const windowMock = {
    refreshCsrfToken(t) {
      refreshedToken = t;
    }
  };

  class MockFormData {
    constructor(formEl) {
      this.data = new Map();
      if (formEl) {
        querySelectorAll(formEl, 'input').forEach(inp => {
          if (inp.name) this.data.set(inp.name, inp.value);
        });
      }
    }
    set(key, val) {
      this.data.set(key, val);
    }
    get(key) {
      return this.data.get(key);
    }
  }

  const context = {
    document: documentMock,
    window: windowMock,
    FormData: MockFormData,
    fetch: fetchHandler,
    setTimeout: (fn, ms) => setTimeout(fn, ms),
    console: console,
  };

  if (inspector) {
    windowMock.matchMedia = () => ({matches: Boolean(options.narrow), addEventListener() {}});
    context.getComputedStyle = button => {
      inspector.styleReads.push(button.dataset.filter);
      return {display: button.hidden ? 'none' : 'inline-flex'};
    };
  }
  vm.runInNewContext(source, context);

  return {
    inspector,
    row,
    secondRow,
    secondBtn,
    secondForm,
    container,
    visitFilter,
    form,
    button,
    actionCell,
    statusBadge,
    statusBadgeText,
    metaCsrfToken,
    csrfInput,
    filterBar,
    btnAll,
    btnWait,
    btnInChair,
    btnOther,
    handoff, panelToday, panelUpcoming, todayCount, completedLink, completedCount, finished, tableScroll,
    filterEmpty,
    context,
    getRefreshedToken: () => refreshedToken,
    submitForm: (targetBtn) => {
      const btnToSubmit = targetBtn || button;
      let defaultPrevented = false;
      const event = {
        target: btnToSubmit,
        preventDefault: () => { defaultPrevented = true; }
      };
      const submitHandlers = eventListeners.get('submit') || [];
      submitHandlers.forEach(h => h(event));
      return defaultPrevented;
    }
  };
}

async function runTests() {
  for (const initialStage of ['scheduled','confirmed','arrived']) {
    const h = setupHarness(null, {initialStage});
    h.context.window.StudioFilterVisits('booked');
    assert.equal(h.row.hidden, initialStage === 'arrived');
  }
  {
    const h = setupHarness(null, {initialStage: 'ready', filterValue: 'waiting', upcoming: true});
    const switchTab = upcoming => {
      h.panelToday.hidden = upcoming;
      h.panelUpcoming.hidden = !upcoming;
      h.context.window.StudioFilterVisits();
    };
    switchTab(true);
    assert.equal(h.filterBar.hidden, true);
    assert.equal(h.visitFilter.value, 'all');
    assert.equal(h.panelUpcoming.firstElementChild.hidden, false);
    assert.equal(h.btnWait.hidden, true);
    assert.equal(h.visitFilter.firstElementChild.disabled, true);
    h.context.window.StudioFilterVisits('confirmed');
    assert.equal(h.panelUpcoming.firstElementChild.hidden, true);
    switchTab(false);
    assert.equal(h.filterBar.hidden, false);
    assert.equal(h.visitFilter.value, 'waiting');
    assert.equal(h.btnWait.hidden, false);
    assert.equal(h.visitFilter.firstElementChild.disabled, false);
    assert.equal(h.row.hidden, false);
    switchTab(true);
    assert.equal(h.visitFilter.value, 'confirmed');
  }

  // A colleague completed the same booking. Refiltering must never count it twice or revive its action.
  for (const another of [true, false]) {
    const h = setupHarness(async () => ({
      ok: false, status: 409,
      json: async () => ({success: false, current_status: 'completed', record_revision: freshRevision})
    }), {inspector: true, initialStage: 'ready', addSecondRow: another, completed: another ? 2 : 0, code: 'P-042'});
    assert.equal(h.completedLink.hidden, !another);
    h.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));
    const notice = h.panelToday.querySelector('.visit-stale-notice--global');
    assert.equal(notice._focused, true);
    assert.match(notice.textContent, /Sarah Jenkins · P-042 · Completed/);
    assert.match(notice.querySelector('a').href, /appointment\/42\?return_to=dashboard$/);
    for (const value of ['other', 'all', 'completed']) {
      h.context.window.StudioFilterVisits(value);
      assert.equal(h.row.hidden, true);
      assert.equal(h.row.querySelector('form'), null);
      assert.equal(h.completedLink.hidden, false);
      assert.equal(h.completedCount.textContent, another ? '3' : '1');
      assert.equal(h.todayCount.textContent, another ? '1' : '0');
      assert.equal(h.btnAll.querySelector('.filter-count').textContent, another ? '(1)' : '(0)');
      assert.equal(h.btnOther.querySelector('.filter-count').textContent, another ? '(1)' : '(0)');
      assert.equal(h.filterBar.hidden, !another);
      assert.equal(h.finished.hidden, another);
      assert.equal(h.tableScroll.hidden, !another);
      assert.equal(h.filterEmpty.hidden, true);
    }
  }

  // A different patient or schedule needs review. The response cannot establish the new date.
  {
    const h = setupHarness(async () => ({
      ok: false, status: 409,
      json: async () => ({success: false, current_status: 'completed', requires_review: true, error: 'APPOINTMENT_REVIEW_CHANGED'})
    }));
    h.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(h.row.dataset.recordRevision, undefined);
    assert.equal(h.completedCount.hidden, true);
    assert.equal(h.finished.hidden, true);
    assert.equal(h.completedLink.hidden, false);
    assert.equal(h.panelToday.querySelector('.visit-stale-notice--global')._focused, true);
  }

  // A restored stage can exclude the ready visit that would otherwise win selection.
  {
    const options = {inspector: true, initialStage: 'ready', addSecondRow: true, secondPatientName: 'طارق'};
    const usual = setupHarness(null, options);
    assert.deepEqual(usual.inspector.names, [usual.row.dataset.patientName], 'Describe the initial visit once');
    assert.deepEqual(usual.inspector.styleReads, [], 'The default filter needs no computed style');

    const restored = setupHarness(null, {...options, filterValue: 'scheduled'});
    assert.deepEqual(restored.inspector.names, ['طارق'], 'Never describe a filtered-out patient');
    assert.equal(restored.inspector.pane.querySelector('form'), restored.secondForm);
    assert.equal(restored.row.querySelector('form'), restored.form);
    restored.btnWait.click();
    assert.deepEqual(restored.inspector.names, ['طارق', restored.row.dataset.patientName]);
    assert.equal(restored.inspector.pane.querySelector('form'), restored.form);
    assert.equal(restored.secondRow.querySelector('form'), restored.secondForm);
    assert.deepEqual(restored.inspector.styleReads, []);

    const empty = setupHarness(null, {...options, filterValue: 'in_chair'});
    assert.deepEqual(empty.inspector.names, []);
    const mobile = setupHarness(null, {...options, narrow: true});
    assert.deepEqual(mobile.inspector.names, []);
    assert.equal(mobile.row.querySelector('.visit-person').getAttribute('aria-haspopup'), 'dialog');
  }

  // Test 1: Successful Transition (scheduled -> arrived)
  {
    let fetchCalled = false;
    let fetchUrl = '';
    let fetchHeaders = {};

    const harness = setupHarness(async (url, opts) => {
      fetchCalled = true;
      fetchUrl = url;
      fetchHeaders = opts.headers;

      assert.equal(harness.button.disabled, true, 'Button must be disabled during pending request');
      assert.equal(harness.button.getAttribute('aria-busy'), 'true', 'Button aria-busy must be true during pending request');
      assert.equal(harness.button.textContent, 'Updating...', 'Button text must show Updating... indicator');

      return {
        ok: true,
        status: 200,
        json: async () => ({
          success: true, record_revision: freshRevision,
          status: 'arrived',
          current_status: 'arrived',
          csrf_token: 'token-refreshed-222'
        })
      };
    });

    const prevented = harness.submitForm();
    assert.equal(prevented, true, 'Form submit must be intercepted with preventDefault()');

    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(fetchCalled, true, 'Fetch must be invoked');
    assert.equal(fetchUrl, '/appointment/42/transition');
    assert.equal(fetchHeaders['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(fetchHeaders['X-CSRF-TOKEN'], 'token-initial-111');

    assert.equal(harness.metaCsrfToken.content, 'token-refreshed-222');
    assert.equal(harness.csrfInput.value, 'token-refreshed-222');
    assert.equal(harness.getRefreshedToken(), 'token-refreshed-222');

    assert.equal(harness.row.dataset.stage, 'arrived');
    assert.equal(harness.statusBadge.className, 'status-badge status-arrived');
    assert.equal(harness.statusBadgeText.textContent, 'Arrived');

    const nextForm = harness.actionCell.querySelector('form[data-appointment-transition]');
    assert.ok(nextForm, 'Arrived stage must render next transition form');
    const nextStatus = nextForm.querySelector('input[name="status"]');
    assert.equal(nextStatus.value, 'in_chair');
    const nextExpected = nextForm.querySelector('input[name="expected_status"]');
    assert.equal(nextExpected.value, 'arrived');
    assert.equal(nextForm.querySelector('input[name="record_revision"]').value, freshRevision);
    assert.equal(harness.row.dataset.recordRevision, freshRevision);
    const nextBtn = nextForm.querySelector('button[type="submit"]');
    assert.ok(nextBtn);
    assert.equal(nextBtn.getAttribute('aria-label'), 'Start visit - Sarah Jenkins', 'Replacement Start visit button must preserve patient-scoped aria-label');
  }

  // Test 2: HTTP 409 Conflict / Stale Status Handling (uses localized message, synchronizes actual stage)
  {
    const harness = setupHarness(async () => {
      return {
        ok: false,
        status: 409,
        json: async () => ({
          success: false,
          error: 'CONFLICT',
          message: 'The appointment status has changed.',
          record_revision: freshRevision,
          current_status: 'ready',
          allowed_statuses: ['in_chair', 'cancelled'],
          csrf_token: 'token-after-409'
        })
      };
    });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.actionCell.querySelector('input[name="record_revision"]').value, freshRevision);
    assert.equal(harness.actionCell.querySelector('button').getAttribute('aria-busy'), null);

    assert.equal(harness.metaCsrfToken.content, 'token-after-409');

    // Stale notice must use localized config text, never raw server English
    const notice = harness.actionCell.querySelector('.visit-stale-notice');
    assert.ok(notice, 'Stale notice element must be created on 409 conflict');
    assert.equal(notice.textContent, 'Sarah Jenkins · Ready · The appointment status has changed. Please review the updated status.');

    // Row synchronized to server actual current status
    assert.equal(harness.row.dataset.stage, 'ready');
    assert.equal(harness.statusBadge.className, 'status-badge status-ready');
    assert.equal(harness.statusBadgeText.textContent, 'Ready');

    const conflictAction = harness.actionCell.querySelector('button, a');
    assert.ok(conflictAction, 'Replacement action element must exist after 409 sync');
    assert.equal(conflictAction.getAttribute('aria-label'), 'Start visit - Sarah Jenkins', 'Conflict replacement button must preserve patient-scoped aria-label');
  }

  // Reschedules and incomplete acknowledgements can only offer the exact visit.
  for (const data of [
    {error:'APPOINTMENT_REVIEW_CHANGED', current_status:'ready', requires_review:true, message:'raw'},
    {error:'APPOINTMENT_REVIEW_CHANGED', record_revision:freshRevision, current_status:'in_chair'},
    {current_status:'in_chair', record_revision:'invalid'},
    {},
    {success:true, status:'in_chair'}
  ]) {
    const harness = setupHarness(async () => ({
      ok:Boolean(data.success), status:data.success ? 200 : 409, json:async () => data
    }), {initialStage:'ready', initialTargetStatus:'in_chair', code:'C-091'});
    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(harness.row.dataset.recordRevision, undefined);
    assert.equal(harness.actionCell.querySelector('button'), null);
    assert.equal(harness.actionCell.querySelector('.encounter-btn'), null);
    assert.equal(harness.actionCell.querySelector('a').href, '/appointment/42?return_to=dashboard');
    if (!data.success) {
      const notice = harness.actionCell.querySelector('.visit-stale-notice').textContent;
      assert.match(notice, /Sarah Jenkins · C-091.*Reopen this booking/);
      assert.ok(!notice.includes('raw'));
    }
  }

  // Test 3: HTTP 500 Failure Handling (No blind retry, localized statusError)
  {
    let fetchCount = 0;
    const harness = setupHarness(async () => {
      fetchCount++;
      return {
        ok: false,
        status: 500,
        json: async () => ({
          success: false,
          message: 'Database query syntax error near SELECT',
          csrf_token: 'token-after-500'
        })
      };
    });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(fetchCount, 1, 'Script must never blind-retry on failure');
    assert.equal(harness.button.disabled, false, 'Button must be re-enabled after 500');
    assert.equal(harness.button.getAttribute('aria-busy'), null);
    assert.equal(harness.button.textContent, 'Arrival', 'Original button text must be restored');

    // Must NOT expose raw technical error
    const notice = harness.actionCell.querySelector('.visit-stale-notice');
    assert.ok(notice);
    assert.equal(notice.textContent, 'Unable to update status. Please review and refresh before trying again.');
  }

  // Test 4: Focus management when row disappears due to active filter on success
  {
    const harness = setupHarness(async () => {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          success: true, record_revision: freshRevision,
          status: 'arrived',
          csrf_token: 'tok-filter'
        })
      };
    }, { filterValue: 'scheduled', addSecondRow: true });

    assert.equal(harness.visitFilter.value, 'scheduled');
    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    // Row stage changed from scheduled to arrived, filter is 'scheduled', so row must be hidden
    assert.equal(harness.row.hidden, true, 'Row must be hidden when stage mismatches active filter');

    // Filter value must be preserved intact
    assert.equal(harness.visitFilter.value, 'scheduled', 'Active filter value must be preserved');

    // Focus must NOT be on hidden row's action button; it must move to next visible row
    const hiddenBtn = harness.actionCell.querySelector('button, a');
    assert.equal(hiddenBtn._focused, false, 'Hidden button must not receive focus');
    assert.equal(harness.secondBtn._focused, true, 'Focus must move to next visible row action');
  }

  const encounter = 'https://clinic.test/examination/create?patient_id=12&appointment_id=42';
  for (const [status, url, revision, expected] of [
    [200, encounter, freshRevision, encounter],
    [409, encounter, freshRevision, null],
    [200, encounter, '', null],
    [200, 'https://clinic.test.example/examination/1', freshRevision, null]
  ]) {
    const h = setupHarness(async () => ({
      ok: status === 200, status, json: async () => ({
        success: status === 200, record_revision: revision, status: 'in_chair', current_status: 'in_chair', encounter_url: url
      })
    }), {initialStage: 'ready', initialTargetStatus: 'in_chair', filterValue: 'waiting'});
    let destination = null;
    h.context.window.location = {origin: 'https://clinic.test', assign(value) { destination = value; }};
    h.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(destination, expected);
  }

  for (const status of [200, 409, 500]) {
    for (const encounterType of ['view', 'fallback']) {
      const harness = setupHarness(async () => ({
        ok: status === 200, status, json: async () => ({success: status === 200, record_revision: freshRevision, status: 'in_chair', current_status: 'in_chair'})
      }), {initialStage: 'ready', initialTargetStatus: 'in_chair', filterValue: 'waiting', encounterType, patientName: '<Test>', code: 'F-046'});
      harness.submitForm();
      await new Promise(resolve => setTimeout(resolve, 20));
      assert.equal(harness.visitFilter.value, 'waiting');
      if (status === 200) {
        assert.equal(harness.row.hidden, true);
        assert.equal(harness.handoff.children[0].textContent, 'Visit started - <Test> · F-046');
        const link = harness.handoff.querySelector('a');
        assert.equal(link.href, encounterType === 'view' ? '/examination/801?return_to=dashboard' : '/appointment/42?return_to=dashboard');
        assert.equal(link._focused, true);
        harness.btnAll.click();
      }
      assert.equal(harness.handoff.hidden, true);
      assert.equal(harness.handoff.children.length, 0);
    }
  }

  // A late success must not move focus back after a deliberate filter change.
  {
    let finish;
    const harness = setupHarness(() => new Promise(resolve => { finish = resolve; }),
      {initialStage: 'ready', initialTargetStatus: 'in_chair', filterValue: 'waiting'});
    harness.submitForm();
    harness.btnAll.click();
    finish({ok: true, status: 200, json: async () => ({success: true, record_revision: freshRevision, status: 'in_chair'})});
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(harness.row.dataset.stage, 'in_chair');
    assert.equal(harness.handoff.children.length, 0);
    assert.equal(harness.actionCell.querySelector('a')._focused, false);
  }

  // Recovery and validation remain available without pulling focus from the new filter.
  for (const status of [409, 422, 503, 0]) {
    let finish;
    const harness = setupHarness(() => new Promise((resolve, reject) => {
      finish = () => status ? resolve({ok:false, status, json:async () =>
        status === 503 ? null : {current_status:'in_chair', message:'Review'}}) : reject(new Error('offline'));
    }), {initialStage:'ready', initialTargetStatus:'in_chair', filterValue:'waiting'});
    harness.submitForm();
    harness.btnAll.click();
    finish();
    await new Promise(resolve => setTimeout(resolve, 20));
    const notice = harness.actionCell.querySelector('.visit-stale-notice');
    assert.ok(notice);
    assert.equal(notice._focused, false);
    assert.ok(!harness.actionCell.querySelector('a')?._focused);
    if (status === 409) assert.equal(harness.row.dataset.stage, 'in_chair');
  }

  // Test 5: Focus management when row disappears on 409 conflict
  {
    const harness = setupHarness(async () => {
      return {
        ok: false,
        status: 409,
        json: async () => ({
          success: false,
          error: 'CONFLICT',
          message: 'Conflict',
          record_revision: freshRevision,
          current_status: 'ready',
          csrf_token: 'tok-409-filter'
        })
      };
    }, { filterValue: 'scheduled', addSecondRow: false });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    // Stale row stage updated to 'ready', filter is 'scheduled', so row is hidden
    assert.equal(harness.row.hidden, true, 'Row must be hidden on 409 when updated status mismatches filter');
    assert.equal(harness.visitFilter.value, 'scheduled', 'Filter value must be preserved');

    // Global notice in visible table container must be displayed and focused
    const globalNotice = harness.container.querySelector('.visit-stale-notice--global');
    assert.ok(globalNotice, 'Global visible notice must be appended when row is hidden');
    assert.equal(globalNotice._focused, true, 'Visible global notice must receive focus');
    assert.equal(globalNotice.textContent, 'Sarah Jenkins · Ready · The appointment status has changed. Please review the updated status.');
  }

  // Test 6: Uncertain outcome on network failure / timeout (no silent retry, prevent accidental repeat, localized message)
  {
    const harness = setupHarness(async () => {
      throw new Error('Failed to fetch / network drop');
    });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    // Busy cleared consistently
    assert.equal(harness.button.getAttribute('aria-busy'), null, 'aria-busy must be removed on network failure');
    // Accidental repeat submission prevented by disabling button until reconciliation
    assert.equal(harness.button.disabled, true, 'Button must remain disabled on uncertain outcome');
    assert.equal(harness.button.getAttribute('aria-disabled'), 'true');

    // Must NOT expose raw technical err.message
    const notice = harness.actionCell.querySelector('.visit-uncertain-notice');
    assert.ok(notice, 'Uncertain outcome notice must be created');
    assert.equal(notice.textContent, 'Cannot confirm change. Please review or refresh before another change.');

    // Clear review action link provided
    const reviewLink = harness.actionCell.querySelector('a.button');
    assert.ok(reviewLink, 'Review link must be provided for reconciliation');
    assert.equal(reviewLink.textContent, 'View');
    assert.equal(reviewLink.getAttribute('aria-label'), 'View - Sarah Jenkins', 'Uncertain review link must preserve patient-scoped aria-label');
    assert.equal(reviewLink._focused, true, 'Review action must receive focus');
  }

  // Test 7: Uncertain outcome on broken / non-JSON response body
  {
    const harness = setupHarness(async () => {
      return {
        ok: false,
        status: 502,
        json: async () => { throw new SyntaxError('Unexpected token < in JSON at position 0'); }
      };
    });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.button.getAttribute('aria-busy'), null);
    assert.equal(harness.button.disabled, true);
    const notice = harness.actionCell.querySelector('.visit-uncertain-notice');
    assert.ok(notice);
    assert.equal(notice.textContent, 'Cannot confirm change. Please review or refresh before another change.');
  }

  // Test 8: Multi-row regression test in EN and AR (preserves patient-scoped accessible names without cross-bleed)
  {
    const responses = {
      '/appointment/42/transition': { success: true, record_revision: freshRevision, status: 'arrived' },
      '/appointment/43/transition': { success: true, record_revision: freshRevision, status: 'ready' },
    };

    const harness = setupHarness(async (url) => {
      const data = responses[url] || { success: true, record_revision: freshRevision, status: 'arrived' };
      return {
        ok: true,
        status: 200,
        json: async () => data
      };
    }, {
      addSecondRow: true,
      patientName: 'Sarah Jenkins',
      secondPatientName: 'طارق منصور'
    });

    // Initial check: SSR buttons have respective patient-scoped aria-labels
    assert.equal(harness.button.textContent, 'Arrival');
    assert.equal(harness.secondBtn.getAttribute('aria-label'), 'Arrival - طارق منصور');

    // Submit row 1 (Sarah Jenkins)
    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    // Submit row 2 (طارق منصور)
    harness.submitForm(harness.secondBtn);
    await new Promise(resolve => setTimeout(resolve, 20));

    // Verify row 1 replaced button has 'Start visit - Sarah Jenkins'
    const row1Btn = harness.actionCell.querySelector('button[type="submit"]');
    assert.ok(row1Btn);
    assert.equal(row1Btn.getAttribute('aria-label'), 'Start visit - Sarah Jenkins', 'Row 1 replacement button must retain Row 1 patient name');

    // Verify row 2 replaced button has 'Start visit - طارق منصور'
    const row2ActionCell = harness.secondRow.querySelector('.visit-action');
    const row2Btn = row2ActionCell.querySelector('button[type="submit"]');
    assert.ok(row2Btn);
    assert.equal(row2Btn.getAttribute('aria-label'), 'Start visit - طارق منصور', 'Row 2 replacement button must retain Row 2 Arabic patient name');
  }

  // Test 9: Ready -> In-chair -> Checkout transitions with clinical encounter action link
  {
    let step = 1;
    const harness = setupHarness(async () => {
      if (step === 1) {
        step = 2;
        return {
          ok: true,
          status: 200,
          json: async () => ({
            success: true, record_revision: freshRevision,
            status: 'in_chair',
            message: 'Visit stage updated',
            csrf_token: 'token-step2-222'
          })
        };
      }
      return {
        ok: true,
        status: 200,
        json: async () => ({
          success: true, record_revision: freshRevision,
          status: 'checkout',
          message: 'Visit stage updated',
          csrf_token: 'token-step3-333'
        })
      };
    }, {
      initialStage: 'ready',
      initialTargetStatus: 'in_chair',
      initialButtonText: 'Start visit',
      patientName: 'Maya Haddad',
      encounterUrl: '/examination/777?return_to=dashboard',
      encounterLabel: 'Open examination',
      encounterAriaLabel: 'Open examination - Maya Haddad',
    });

    assert.equal(harness.button.textContent, 'Start visit');
    assert.equal(harness.button.getAttribute('aria-label'), 'Start visit - Maya Haddad');

    // Submit 'Start visit' -> transitions to in_chair
    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    // Confirm badge updated to In chair
    assert.equal(harness.row.dataset.stage, 'in_chair');

    // Confirm both encounter link and Finish care button are rendered
    const encounterLink = harness.actionCell.querySelector('a.encounter-btn');
    assert.ok(encounterLink, 'Encounter action link must be rendered for in_chair visit');
    assert.equal(encounterLink.href, '/examination/777?return_to=dashboard');
    assert.equal(encounterLink.textContent, 'Open examination');
    assert.equal(encounterLink.getAttribute('aria-label'), 'Open examination - Maya Haddad');

    const checkoutForm = harness.actionCell.querySelector('form[data-appointment-transition]');
    assert.ok(checkoutForm, 'Finish care transition form must be rendered');
    assert.equal(checkoutForm.querySelector('input[name="finish_if_clear"]').value, '1');
    const checkoutBtn = checkoutForm.querySelector('button[type="submit"]');
    assert.ok(checkoutBtn);
    assert.equal(checkoutBtn.textContent, 'Finish care');
    assert.equal(checkoutBtn.getAttribute('aria-label'), 'Finish care - Maya Haddad');

    // Submit 'Finish care' -> transitions to checkout
    harness.submitForm(checkoutBtn);
    await new Promise(resolve => setTimeout(resolve, 20));

    // Confirm badge updated to Checkout
    assert.equal(harness.row.dataset.stage, 'checkout');

    // Confirm replaced with View link for later checkout stage
    const viewLink = harness.actionCell.querySelector('a.button');
    assert.ok(viewLink);
    assert.equal(viewLink.textContent, 'View');
    assert.equal(viewLink.getAttribute('aria-label'), 'View - Maya Haddad');
  }

  // Test 10: 409 conflict reconciliation to in_chair renders both encounter action and reception button
  {
    const harness = setupHarness(async () => {
      return {
        ok: false,
        status: 409,
        json: async () => ({
          error: 'CONFLICT',
          message: 'The appointment status has changed.',
          record_revision: freshRevision,
          current_status: 'in_chair',
          allowed_statuses: ['checkout', 'completed'],
          csrf_token: 'token-409-resolved'
        })
      };
    }, {
      patientName: 'Maya Haddad',
      encounterUrl: '/examination/777?return_to=dashboard',
      encounterLabel: 'Open examination',
      encounterAriaLabel: 'Open examination - Maya Haddad',
    });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.row.dataset.stage, 'in_chair');
    const encounterLink = harness.actionCell.querySelector('a.encounter-btn');
    assert.ok(encounterLink, '409 reconciliation to in_chair must render encounter action link');
    assert.equal(encounterLink.textContent, 'Open examination');

    const checkoutBtn = harness.actionCell.querySelector('form button[type="submit"]');
    assert.ok(checkoutBtn, '409 reconciliation to in_chair must render Finish care button');
    assert.equal(checkoutBtn.textContent, 'Finish care');

    const staleNotice = harness.actionCell.querySelector('.visit-stale-notice');
    assert.ok(staleNotice, 'Stale notice must be displayed');
  }

  // Test 11: Doctor role without appointments.edit (canEdit=0) can open owned examination at in_chair without mutation controls
  {
    const harness = setupHarness(async () => {
      return {
        ok: true,
        json: async () => ({
          success: true, record_revision: freshRevision,
          status: 'in_chair',
          csrf_token: 'token-doctor-200'
        })
      };
    }, {
      canEdit: '0',
      initialStage: 'ready',
      initialTargetStatus: 'in_chair',
      initialButtonText: 'Start visit',
      patientName: 'Kareem Tahan',
      encounterType: 'view',
      encounterUrl: '/examination/909?return_to=dashboard',
      encounterLabel: 'Open examination',
      encounterAriaLabel: 'Open examination - Kareem Tahan',
    });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.row.dataset.stage, 'in_chair');

    // Doctor can open owned examination
    const encounterLink = harness.actionCell.querySelector('a.encounter-btn');
    assert.ok(encounterLink, 'Doctor without appointments.edit can open owned existing exam');
    assert.equal(encounterLink.textContent, 'Open examination');
    assert.equal(encounterLink.href, '/examination/909?return_to=dashboard');

    // Doctor without appointments.edit must have zero mutation forms
    const forms = harness.actionCell.querySelectorAll('form');
    assert.equal(forms.length, 0, 'Doctor without appointments.edit must have zero mutation forms');

    // No duplicate view link
    const allLinks = harness.actionCell.querySelectorAll('a');
    assert.equal(allLinks.length, 1, 'Only one link (the encounter action link) must be rendered');
    const viewLinks = allLinks.filter(a => a.textContent === 'View');
    assert.equal(viewLinks.length, 0, 'Must not duplicate generic View button when encounter link is present');
  }

  // Test 12: User with appointments.edit (canEdit=1) but WITHOUT examination permissions sees stage control + detail
  {
    const harness = setupHarness(async () => {
      return {
        ok: true,
        json: async () => ({
          success: true, record_revision: freshRevision,
          status: 'in_chair',
          csrf_token: 'token-in-chair-no-exam'
        })
      };
    }, {
      canEdit: '1',
      initialStage: 'ready',
      initialTargetStatus: 'in_chair',
      initialButtonText: 'Start visit',
      patientName: 'Farah Zaid',
      encounterType: 'fallback',
      encounterUrl: '',
      encounterLabel: '',
      encounterAriaLabel: '',
    });

    // Submit Start visit -> transitions to in_chair
    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.row.dataset.stage, 'in_chair');

    // Must NOT render encounter link
    const encounterLink = harness.actionCell.querySelector('a.encounter-btn');
    assert.equal(encounterLink, null, 'Must NOT render misleading Open examination when user lacks exam permission');

    // Must render stage control (Finish care)
    const checkoutBtn = harness.actionCell.querySelector('form button[type="submit"]');
    assert.ok(checkoutBtn, 'Must render Finish care button for canEdit=1');
    assert.equal(checkoutBtn.textContent, 'Finish care');

    // Must render detail link (View)
    const allLinks = harness.actionCell.querySelectorAll('a');
    const viewLinks = allLinks.filter(a => a.textContent === 'View');
    assert.equal(viewLinks.length, 1, 'Must render View detail link when lacking exam permission');
  }

  // Test 13: 409 conflict reconciliation to in_chair for user without exam permissions preserves SSR parity
  {
    const harness = setupHarness(async () => {
      return {
        ok: false,
        status: 409,
        json: async () => ({
          error: 'CONFLICT',
          message: 'The appointment status has changed.',
          record_revision: freshRevision,
          current_status: 'in_chair',
          allowed_statuses: ['checkout', 'completed'],
          csrf_token: 'token-409-no-exam'
        })
      };
    }, {
      canEdit: '1',
      patientName: 'Rami Qasem',
      encounterType: 'fallback',
      encounterUrl: '',
      encounterLabel: '',
      encounterAriaLabel: '',
    });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.row.dataset.stage, 'in_chair');

    // Must NOT auto-create exams or render encounter link
    const encounterLink = harness.actionCell.querySelector('a.encounter-btn');
    assert.equal(encounterLink, null, '409 reconciliation must NOT auto-create or invent exam link without exam permissions');

    // Must render Finish care button
    const checkoutBtn = harness.actionCell.querySelector('form button[type="submit"]');
    assert.ok(checkoutBtn);
    assert.equal(checkoutBtn.textContent, 'Finish care');

    // Must render View detail link
    const allLinks = harness.actionCell.querySelectorAll('a');
    const viewLinks = allLinks.filter(a => a.textContent === 'View');
    assert.equal(viewLinks.length, 1, 'Must render View detail link');

    // Stale notice displayed
    const staleNotice = harness.actionCell.querySelector('.visit-stale-notice');
    assert.ok(staleNotice);
  }

  // Test 14: Read-only user (canEdit=0) on 409 reconciliation to in_chair with exam permissions sees Open exam without mutation buttons
  {
    const harness = setupHarness(async () => {
      return {
        ok: false,
        status: 409,
        json: async () => ({
          error: 'CONFLICT',
          message: 'The appointment status has changed.',
          record_revision: freshRevision,
          current_status: 'in_chair',
          allowed_statuses: ['checkout'],
          csrf_token: 'token-409-doctor'
        })
      };
    }, {
      canEdit: '0',
      patientName: 'Dr. Consultation Patient',
      encounterType: 'view',
      encounterUrl: '/examination/555?return_to=dashboard',
      encounterLabel: 'Open examination',
      encounterAriaLabel: 'Open examination - Dr. Consultation Patient',
    });

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.row.dataset.stage, 'in_chair');

    const encounterLink = harness.actionCell.querySelector('a.encounter-btn');
    assert.ok(encounterLink, 'Read-only doctor can open owned exam after 409 reconciliation to in_chair');
    assert.equal(encounterLink.textContent, 'Open examination');

    const forms = harness.actionCell.querySelectorAll('form');
    assert.equal(forms.length, 0, 'No mutation forms rendered without canEdit');
  }

  // Test 15: Filter Buttons switching and row visibility with exact waiting stage ['arrived', 'ready']
  {
    const harness = setupHarness(async () => ({ ok: true, status: 200, json: async () => ({ success: true }) }), {
      initialStage: 'arrived',
      addSecondRow: true, // secondRow has stage: 'scheduled'
    });

    // Add a 3rd row with stage in_chair
    const thirdRow = createElement('TR', {
      className: 'visit-entry',
      dataset: { visitId: '44', stage: 'in_chair', patientName: 'InChair Patient' }
    });
    harness.panelToday.querySelector('tbody').appendChild(thirdRow);

    // Initial counts on buttons
    harness.context.window.StudioFilterVisits();
    const allBtn = harness.container.querySelector('.filter-btn[data-filter="all"]');
    const waitBtn = harness.container.querySelector('.filter-btn[data-filter="waiting"]');
    const inChairBtn = harness.container.querySelector('.filter-btn[data-filter="in_chair"]');
    const otherBtn = harness.container.querySelector('.filter-btn[data-filter="other"]');

    assert.equal(allBtn.querySelector('.filter-count').textContent, '(3)');
    assert.equal(waitBtn.querySelector('.filter-count').textContent, '(1)', 'Waiting count must only include arrived (not scheduled)');
    assert.equal(inChairBtn.querySelector('.filter-count').textContent, '(1)');
    assert.equal(otherBtn.querySelector('.filter-count').textContent, '(1)', 'Other count includes scheduled row');

    // Click 'waiting' filter: arrived row must be visible, scheduled and in_chair must be hidden
    waitBtn.click();
    assert.equal(harness.row.hidden, false, 'Arrived row must be visible under waiting filter');
    assert.equal(harness.secondRow.hidden, true, 'Scheduled row must NOT be visible under waiting filter');
    assert.equal(thirdRow.hidden, true, 'In_chair row must NOT be visible under waiting filter');

    // Click 'in_chair' filter
    inChairBtn.click();
    assert.equal(harness.row.hidden, true);
    assert.equal(harness.secondRow.hidden, true);
    assert.equal(thirdRow.hidden, false, 'In_chair row must be visible under in_chair filter');

    // Click 'other' filter
    otherBtn.click();
    assert.equal(harness.row.hidden, true);
    assert.equal(harness.secondRow.hidden, false, 'Scheduled row must be visible under other filter');
    assert.equal(thirdRow.hidden, true);

    // Click 'all' filter
    allBtn.click();
    assert.equal(harness.row.hidden, false);
    assert.equal(harness.secondRow.hidden, false);
    assert.equal(thirdRow.hidden, false);
  }

  for (const ok of [true, false]) {
    const desk = setupHarness(async () => ({
      ok, status: ok ? 200 : 422,
      json: async () => ok ? {success:true, status:'completed', record_revision:freshRevision}
        : {success:false, message:'Open the examination first'}
    }), {initialStage:'in_chair', initialTargetStatus:'checkout', initialButtonText:'Finish care'});
    desk.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(desk.row.dataset.stage, ok ? 'completed' : 'in_chair');
    if (ok) assert.match(desk.handoff.textContent, /Completed/);
    else assert.equal(desk.actionCell.querySelector('.visit-stale-notice').textContent,'Open the examination first');
  }

  // Test 16: Dynamic count badge update and 'Other' button unhiding after transition to checkout
  {
    const harness = setupHarness(async () => ({
      ok: true,
      status: 200,
      json: async () => ({
        success: true, record_revision: freshRevision,
        status: 'checkout',
        current_status: 'checkout',
        csrf_token: 'tok-chk'
      })
    }), {
      initialStage: 'in_chair',
      initialTargetStatus: 'checkout',
      initialButtonText: 'Finish care',
    });

    harness.context.window.StudioFilterVisits();
    const otherBtn = harness.container.querySelector('.filter-btn[data-filter="other"]');
    assert.equal(otherBtn.hidden, true, 'Other button initially hidden when countOther is 0');

    // Perform transition in_chair -> checkout
    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.row.dataset.stage, 'checkout');

    assert.equal(harness.handoff.hidden, false);
    assert.match(harness.handoff.textContent, /Checkout/);

    // Check counts dynamically refreshed from confirmed DOM row
    const inChairBtn = harness.container.querySelector('.filter-btn[data-filter="in_chair"]');
    const otherBtnEl = harness.container.querySelector('.filter-btn[data-filter="other"]');
    const inChairCount = inChairBtn.querySelector('.filter-count');
    const otherCount = otherBtnEl.querySelector('.filter-count');

    assert.equal(inChairCount.textContent, '(0)', 'In-chair count decremented to 0');
    assert.equal(otherCount.textContent, '(1)', 'Other count incremented to 1');
    assert.equal(otherBtn.hidden, false, 'Other button must be unhidden and available when checkout appears');
  }

  // Test 17: Dynamic count badge update on 409 Conflict
  {
    const harness = setupHarness(async () => ({
      ok: false,
      status: 409,
      json: async () => ({
        error: 'CONFLICT',
        message: 'The appointment status has changed.',
        record_revision: freshRevision,
        current_status: 'ready',
        csrf_token: 'tok-409-cnt'
      })
    }), {
      initialStage: 'scheduled',
    });

    harness.context.window.StudioFilterVisits();
    const waitBtn = harness.container.querySelector('.filter-btn[data-filter="waiting"]');
    const otherBtn = harness.container.querySelector('.filter-btn[data-filter="other"]');
    const waitCount = waitBtn.querySelector('.filter-count');
    const otherCount = otherBtn.querySelector('.filter-count');
    assert.equal(waitCount.textContent, '(0)');
    assert.equal(otherCount.textContent, '(1)');

    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    assert.equal(harness.row.dataset.stage, 'ready');
    assert.equal(waitCount.textContent, '(1)', 'Waiting count incremented to 1 after 409 reconciliation to ready');
    assert.equal(otherCount.textContent, '(0)', 'Other count decremented to 0');
  }

  // Test 18: Keyboard navigation between filter buttons skips hidden buttons
  {
    const harness = setupHarness(async () => ({ ok: true, status: 200, json: async () => ({ success: true }) }), {
      initialStage: 'arrived',
    });
    const allBtn = harness.container.querySelector('.filter-btn[data-filter="all"]');
    const waitBtn = harness.container.querySelector('.filter-btn[data-filter="waiting"]');
    const inChairBtn = harness.container.querySelector('.filter-btn[data-filter="in_chair"]');
    const otherBtn = harness.container.querySelector('.filter-btn[data-filter="other"]');

    otherBtn.hidden = true;

    let focusedEl = null;
    allBtn.focus = () => { focusedEl = allBtn; };
    waitBtn.focus = () => { focusedEl = waitBtn; };
    inChairBtn.focus = () => { focusedEl = inChairBtn; };
    otherBtn.focus = () => { focusedEl = otherBtn; };

    // Navigate ArrowRight from inChairBtn: since otherBtn is hidden, must wrap to allBtn
    inChairBtn.dispatchEvent({
      type: 'keydown',
      key: 'ArrowRight',
      preventDefault() {}
    });

    assert.equal(focusedEl, allBtn, 'ArrowRight from in_chair must wrap to all when other is hidden');

    // Navigate ArrowLeft from allBtn: must wrap to inChairBtn
    allBtn.dispatchEvent({
      type: 'keydown',
      key: 'ArrowLeft',
      preventDefault() {}
    });

    assert.equal(focusedEl, inChairBtn, 'ArrowLeft from all must wrap to in_chair when other is hidden');
  }

  // Test 19: studio.js tab and unified filter interop
  {
    const studioJsSource = fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio.js'), 'utf8');
    assert.ok(studioJsSource.includes('StudioFilterVisits'), 'studio.js must coordinate with window.StudioFilterVisits');
    assert.ok(!studioJsSource.includes("row.dataset.stage!==value"), 'studio.js must NOT use naive exact comparison that hides all rows on waiting');
  }

  // Test 20: Other button zero-count behavior when selected vs not selected and scoped [hidden] stylesheet rule
  {
    // Part A: Other button remains visible if currently active even if count drops to 0
    const harness = setupHarness(async () => ({
      ok: true,
      status: 200,
      json: async () => ({
        success: true, record_revision: freshRevision,
        status: 'arrived',
        current_status: 'arrived',
        csrf_token: 'tok-other-to-arrived'
      })
    }), {
      initialStage: 'scheduled', // initially counts as 'other'
    });

    const otherBtn = harness.container.querySelector('.filter-btn[data-filter="other"]');
    const allBtn = harness.container.querySelector('.filter-btn[data-filter="all"]');

    // User switches to 'other' filter
    otherBtn.click();
    assert.equal(otherBtn.classList.contains('active'), true);
    assert.equal(otherBtn.hidden, false);

    // Row transitions scheduled -> arrived
    harness.submitForm();
    await new Promise(resolve => setTimeout(resolve, 20));

    // countOther is now 0, but otherBtn is currently active/selected -> must NOT be hidden
    const otherCount = otherBtn.querySelector('.filter-count');
    assert.equal(otherCount.textContent, '(0)');
    assert.equal(otherBtn.hidden, false, 'Other button must remain visible when active even if count is 0');

    // User clicks 'all' filter -> now otherBtn should hide because count is 0 and it is no longer active
    allBtn.click();
    assert.equal(otherBtn.hidden, true, 'Other button must hide once deactivated if count is 0');

    // Part B: Scoped [hidden] stylesheet authority check
    const cssPath = path.join(__dirname, '../../public/assets/css/studio-dashboard.css');
    const cssSource = fs.readFileSync(cssPath, 'utf8');
    const studioSource = fs.readFileSync(path.join(__dirname, '../../public/assets/css/studio.css'), 'utf8');
    assert.match(studioSource, /\[hidden\]\s*\{\s*display:\s*none\s*!important/, 'Studio must hide inactive panels and rows across layouts');
    assert.ok(!cssSource.match(/(?:^|\n)\[hidden\]\s*\{/), 'Stylesheet must not declare unscoped global [hidden] override');
  }

  console.log('All DashboardTodayTransitionsTest unit tests passed successfully.');
}

runTests().catch(err => {
  console.error('Test failure:', err);
  process.exit(1);
});
