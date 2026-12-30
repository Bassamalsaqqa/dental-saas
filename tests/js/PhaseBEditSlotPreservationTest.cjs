const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const vm = require('node:vm');

const phpBin = process.env.PHP_BINARY || 'php';
const studioBookingSource = fs.readFileSync('public/assets/js/studio-booking.js', 'utf8');

class MockOption {
  constructor(text = '', value = '', defaultSelected = false, selected = false) {
    this.text = text;
    this.textContent = text;
    this.value = String(value);
    this.defaultSelected = Boolean(defaultSelected);
    this.selected = Boolean(selected);
  }
}

class MockElement {
  constructor(id = '', value = '', attrs = {}) {
    this.id = id;
    this.value = String(value);
    this.disabled = Boolean(attrs.disabled);
    this.hidden = Boolean(attrs.hidden);
    this.name = attrs.name || '';
    this.textContent = '';
    this.options = [];
    this.attributes = { ...attrs };
    this.listeners = {};
    this.form = attrs.form || null;
  }
  removeAttribute(name) { delete this.attributes[name]; }
  hasAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attributes, name) && this.attributes[name] !== false && this.attributes[name] !== null; }
  getAttribute(name) { return this.hasAttribute(name) ? String(this.attributes[name]) : null; }
  addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
  dispatchEvent(ev) { (this.listeners[ev.type] || []).forEach(fn => fn(ev)); }
  closest() { return null; }
  get selectedOptions() { return this.options.filter(option => option.value === this.value); }
  replaceChildren(...nodes) {
    this.options = nodes;
    const sel = nodes.find(o => o.selected);
    this.value = sel ? sel.value : (nodes[0] ? nodes[0].value : '');
  }
}

class ReviewNode {
  constructor(tag) { this.tag = tag; this.children = []; }
  get childElementCount() { return this.children.length; }
  append(node) { if (typeof node !== 'string') this.children.push(node); }
  replaceChildren(...nodes) { this.children = nodes; }
}

function renderScenario(locale, scenario) {
  return execFileSync(phpBin, ['tests/_support/fixtures/BookingPresenter.php', locale, scenario], { encoding: 'utf8' });
}

function parseBookingHtml(html) {
  const cfgMatch = html.match(/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/);
  assert.ok(cfgMatch, 'booking-config JSON must be rendered');
  const configText = cfgMatch[1];
  const config = JSON.parse(configText);

  const selectTag = (id) => {
    const m = html.match(new RegExp(`<select[^>]*id="${id}"[^>]*>([\\s\\S]*?)<\\/select>`));
    return m ? { open: m[0].slice(0, m[0].indexOf('>') + 1), body: m[1] } : null;
  };
  const inputTag = (id) => {
    const m = html.match(new RegExp(`<input[^>]*id="${id}"[^>]*>`));
    return m ? m[0] : null;
  };
  const selectedOptValue = (body) => {
    const m = body.match(/<option[^>]*value="([^"]*)"[^>]*\bselected\b/);
    return m ? m[1] : '';
  };

  const formEvents = [];
  const form = { dispatchEvent: (ev) => formEvents.push(ev.type) };
  const dateTag = inputTag('appointmentDate') || '';
  const dateMatch = dateTag.match(/value="([^"]*)"/);
  const dateEl = new MockElement('appointmentDate', dateMatch ? dateMatch[1] : '', {
    disabled: /\bdisabled\b/.test(dateTag),
    form,
  });

  const duration = inputTag('duration');
  const durEl = new MockElement('duration', duration.match(/value="([^"]*)"/)[1], {
    disabled: /\bdisabled\b/.test(duration), form,
  });
  durEl.dataset = {unit: duration.match(/data-unit="([^"]*)"/)[1]};

  const resTag = selectTag('providerSelect');
  const resId = 'providerSelect';
  const resAttr = { 'data-appointment-provider': '' };
  let resVal = resTag ? selectedOptValue(resTag.body) : '';
  if (resId === 'providerSelect' && resVal === '' && resTag) {
    const firstOpt = resTag.body.match(/<option[^>]*value="([^"]*)"/);
    if (firstOpt && /\bdisabled\b/.test(resTag.open)) resVal = firstOpt[1];
  }
  const resourceEl = new MockElement(resId, resVal, {
    ...resAttr,
    disabled: resTag ? /\bdisabled\b/.test(resTag.open) : false,
    form,
  });

  const roomTag = selectTag('roomSelect');
  const roomEl = roomTag ? new MockElement('roomSelect',selectedOptValue(roomTag.body),{disabled:/\bdisabled\b/.test(roomTag.open),form}) : null;
  const timeSelect = selectTag('appointmentTime');
  const timeEl = new MockElement('appointmentTime', timeSelect ? selectedOptValue(timeSelect.body) : '', {
    disabled: timeSelect ? /\bdisabled\b/.test(timeSelect.open) : false,
    'aria-invalid': timeSelect && /aria-invalid="true"/.test(timeSelect.open) ? 'true' : null,
    form,
  });

  const feedbackEl = new MockElement('booking-slot-feedback', '', { hidden: true });
  const retryEl = new MockElement('booking-slot-retry', '', { hidden: true });
  const noticeEl = new MockElement('booking-created-refresh', '', { hidden: true });
  const pastHintEl = new MockElement('booking-past-date-hint', '', { hidden: true });
  const csrfMeta = { content: 'initial_csrf' };
  const csrfNameMeta = { content: 'csrf_test_name' };
  const csrfHidden = { name: 'csrf_test_name', value: 'initial_csrf' };

  return {
    html, config, configText, form, formEvents, selectTag,
    dateEl, durEl, resourceEl, roomEl, timeEl, feedbackEl, retryEl, noticeEl, pastHintEl,
    csrfMeta, csrfNameMeta, csrfHidden,
  };
}

function mountStudioBooking(parsed, fetchImpl) {
  const elementsById = {
    'booking-config': { textContent: parsed.configText, closest: () => null },
    appointmentDate: parsed.dateEl,
    duration: parsed.durEl,
    appointmentTime: parsed.timeEl,
    'booking-conflict': parsed.summary,
    'providerSelect-available': parsed.doctorHint,
    'roomSelect-available': parsed.roomHint,
    'booking-slot-feedback': parsed.feedbackEl,
    'booking-slot-retry': parsed.retryEl,
    'booking-created-refresh': parsed.noticeEl,
    'booking-past-date-hint': parsed.pastHintEl,
  };
  const doc = {
    documentElement: {lang: parsed.html.match(/<html lang="([^"]+)"/)?.[1]},
    createElement: tag => new ReviewNode(tag),
    getElementById: (id) => elementsById[id] || null,
    querySelector: (sel) => {
      if (sel === '[data-appointment-room]') return parsed.roomEl;
      if (sel === '[data-appointment-provider]') return parsed.resourceEl;
      if (sel === 'meta[name=csrf-name]') return parsed.csrfNameMeta;
      if (sel === 'meta[name=csrf-token]') return parsed.csrfMeta;
      return null;
    },
    querySelectorAll: (sel) => (sel === 'input[type=hidden]' ? [parsed.csrfHidden] : []),
    addEventListener: () => {},
  };

  class AbortControllerMock {
    constructor() { this.signal = { aborted: false }; }
    abort() { this.signal.aborted = true; }
  }

  const ctx = {
    document: doc,
    location: { origin: 'https://example.test' },
    URL,
    Option: MockOption,
    Event: class { constructor(type) { this.type = type; } },
    AbortController: AbortControllerMock,
    fetch: fetchImpl,
    window: {},
    console,
  };
  vm.runInNewContext(studioBookingSource, ctx);
  return ctx;
}

const flush = () => new Promise(r => setImmediate(r));

(async () => {
  let checks = 0;
  for (const locale of ['en', 'ar']) {
    // 1. Authorized dynamic edit: transports edit_context, normalizes HH:mm:ss without duplicate, handles 0 slots & changed context & errors & CSRF & latest request
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'edit-dynamic'));
      assert.equal(parsed.config.slotEditContext, 'a'.repeat(64)); checks++;
      assert.equal(parsed.config.reschedulable, true); checks++;
      assert.equal(parsed.config.originalTime, '10:00'); checks++;

      const requests = [];
      mountStudioBooking(parsed, (url) => new Promise((resolve, reject) => requests.push({ url: new URL(url), resolve, reject })));
      assert.equal(requests.length, 1); checks++;
      assert.equal(requests[0].url.searchParams.get('exclude_id'), '12'); checks++;
      assert.equal(requests[0].url.searchParams.get('edit_context'), 'a'.repeat(64)); checks++;

      // Server returns 10:00:00 + csrf_token in object wrapper -> no duplicate 10:00, csrf refreshed, selected
      requests[0].resolve({ ok: true, json: async () => ({ slots: [{ value: '10:00:00', display: '10:00' }, { value: '11:00', display: '11:00' }], csrf_token: 'csrf_1' }) });
      await flush();
      assert.equal(parsed.timeEl.options.filter(o => o.value === '10:00').length, 1); checks++;
      assert.equal(parsed.timeEl.value, '10:00'); checks++;
      assert.equal(parsed.timeEl.disabled, false); checks++;
      assert.equal(parsed.csrfMeta.content, 'csrf_1'); checks++;
      assert.equal(parsed.csrfHidden.value, 'csrf_1'); checks++;
      assert.deepEqual(parsed.formEvents, ['studio:initial-values-ready']); checks++;

      // Zero alternative slots on unchanged context -> still preserves original 10:00
      parsed.retryEl.listeners.click[0]();
      assert.equal(requests.length, 2); checks++;
      requests[1].resolve({ ok: true, json: async () => [] });
      await flush();
      assert.equal(parsed.timeEl.options.some(o => o.value === '10:00'), true); checks++;
      assert.equal(parsed.timeEl.value, '10:00'); checks++;

      // Numeric-keyed object with csrf_token wrapper -> works
      parsed.retryEl.listeners.click[0]();
      requests[2].resolve({ ok: true, json: async () => ({ 0: { value: '10:00:00', display: '10:00' }, csrf_token: 'csrf_2' }) });
      await flush();
      assert.equal(parsed.timeEl.options.filter(o => o.value === '10:00').length, 1); checks++;
      assert.equal(parsed.csrfMeta.content, 'csrf_2'); checks++;

      // Changed date -> drops original 10:00 when 0 slots returned
      parsed.dateEl.value = '2026-12-08';
      parsed.dateEl.listeners.change[0]();
      requests[3].resolve({ ok: true, json: async () => [] });
      await flush();
      assert.equal(parsed.timeEl.options.some(o => o.value === '10:00'), false); checks++;

      // Changed duration -> drops original 10:00
      parsed.dateEl.value = parsed.config.originalDate;
      parsed.durEl.value = '60';
      parsed.durEl.listeners.input[0]();
      requests[4].resolve({ ok: true, json: async () => [] });
      await flush();
      assert.equal(parsed.timeEl.options.some(o => o.value === '10:00'), false); checks++;

      // Changed resource + stale response race -> latest request wins, original 10:00 dropped
      parsed.durEl.value = String(parsed.config.originalDuration);
      parsed.resourceEl.value = '12';
      parsed.resourceEl.listeners.change[0]();
      parsed.dateEl.value = '2026-12-09';
      parsed.dateEl.listeners.change[0]();
      requests[6].resolve({ ok: true, json: async () => [{ value: '15:00', display: '15:00' }] });
      await flush();
      requests[5].resolve({ ok: true, json: async () => [{ value: '09:00', display: '09:00' }] });
      await flush();
      assert.equal(parsed.timeEl.options.some(o => o.value === '09:00'), false); checks++;
      assert.equal(parsed.timeEl.options.some(o => o.value === '15:00'), true); checks++;

      // Advice error (HTTP 422 JSON error) on unchanged context -> must NOT inject 10:00
      parsed.dateEl.value = parsed.config.originalDate;
      parsed.resourceEl.value = parsed.config.originalResource;
      parsed.resourceEl.listeners.change[0]();
      requests[7].resolve({ ok: false, status: 422, json: async () => ({ error: 'Invalid scheduling resource' }) });
      await flush();
      assert.equal(parsed.timeEl.options.some(o => o.value === '10:00'), false); checks++;
      assert.equal(parsed.timeEl.disabled, true); checks++;
      assert.equal(parsed.feedbackEl.hidden, false); checks++;
      assert.equal(parsed.feedbackEl.textContent, 'Invalid scheduling resource'); checks++;
      // Invalid successful responses are advice failures, never empty-slot success.
      for (const json of [async () => { throw new SyntaxError('Invalid JSON'); }, async () => null, async () => 'invalid']) {
        parsed.resourceEl.listeners.change[0]();
        requests[requests.length - 1].resolve({ ok: true, status: 200, json });
        await flush();
        assert.equal(parsed.timeEl.options.some(o => o.value === '10:00'), false); checks++;
        assert.equal(parsed.timeEl.disabled, true); checks++;
        assert.equal(parsed.feedbackEl.textContent, parsed.config.labels.failed); checks++;
        assert.equal(parsed.retryEl.hidden, false); checks++;
      }
    }

    // 2. Dynamic unassigned edit: preserves original time on unchanged date/duration/unassigned without calling advice or assigning doctor
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'edit-unassigned'));
      assert.equal(parsed.resourceEl.value, ''); checks++;
      const requests = [];
      mountStudioBooking(parsed, (url) => new Promise((resolve) => requests.push({ url: new URL(url), resolve })));
      assert.equal(requests.length, 0); checks++;
      assert.equal(parsed.timeEl.disabled, false); checks++;
      assert.equal(parsed.timeEl.value, '10:00'); checks++;
      assert.equal(parsed.resourceEl.value, ''); checks++;

      // Selecting an active doctor fetches slots and does NOT inject original 10:00
      parsed.resourceEl.value = '11';
      parsed.resourceEl.listeners.change[0]();
      assert.equal(requests.length, 1); checks++;
      requests[0].resolve({ ok: true, json: async () => [] });
      await flush();
      assert.equal(parsed.timeEl.options.some(o => o.value === '10:00'), false); checks++;
    }

    // 3. Disabled providerSelect (no eligible doctors): preserves original time on unchanged date/duration for notes-only edit; drops on changed date
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'edit-unavailable'));
      assert.equal(parsed.resourceEl.disabled, true); checks++;
      const requests = [];
      mountStudioBooking(parsed, (url) => new Promise((resolve) => requests.push({ url, resolve })));
      assert.equal(requests.length, 0); checks++;
      assert.equal(parsed.timeEl.disabled, false); checks++;
      assert.equal(parsed.timeEl.value, '10:00'); checks++;

      parsed.dateEl.value = '2026-12-08';
      parsed.dateEl.listeners.change[0]();
      assert.equal(parsed.timeEl.disabled, true); checks++;
      assert.equal(parsed.timeEl.value, ''); checks++;
    }

    // 4. Past/locked edit: reschedulable=false, slotEditContext=null, hidden inputs preserve locked values, and JS never injects unavailable originalTime
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'edit-locked'));
      assert.equal(parsed.config.reschedulable, false); checks++;
      assert.equal(parsed.config.slotEditContext, null); checks++;
      assert.match(parsed.html, /<input type="hidden" name="appointment_time" value="10:00">/); checks++;
      assert.equal(parsed.timeEl.disabled, true); checks++;
      const requests = [];
      mountStudioBooking(parsed, (url) => new Promise((resolve) => requests.push({ url, resolve })));
      assert.equal(requests.length, 0); checks++;

      // Even if a locked config is executed with enabled controls, reschedulable=false prevents injecting originalTime
      parsed.timeEl.disabled = false;
      parsed.resourceEl.disabled = false;
      parsed.dateEl.disabled = false;
      parsed.durEl.disabled = false;
      parsed.roomEl.disabled = false;
      mountStudioBooking(parsed, (url) => new Promise((resolve) => requests.push({ url: new URL(url), resolve })));
      assert.equal(requests.length, 1); checks++;
      assert.equal(requests[0].url.searchParams.has('exclude_id'), false); checks++;
      assert.equal(requests[0].url.searchParams.has('edit_context'), false); checks++;
      requests[0].resolve({ ok: true, json: async () => [] });
      await flush();
      assert.equal(parsed.timeEl.options.some(o => o.value === '10:00'), false); checks++;
    }

    // 5. Unassigned historical booking needs real resources before requesting slots
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'edit-legacy'));
      const requests = [];
      mountStudioBooking(parsed, (url) => new Promise((resolve) => requests.push({ url: new URL(url), resolve })));
      assert.equal(requests.length, 0); checks++;
      assert.equal(parsed.roomEl.value, ''); checks++;
      assert.equal(parsed.resourceEl.value, ''); checks++;
      assert.ok(parsed.html.includes('Column A')); checks++;
    }

    // A create-only user may submit a time but cannot read availability.
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'create-only'));
      assert.doesNotMatch(parsed.html, /data-studio-patient-picker|api\/search\/patients/); checks++;
      assert.match(parsed.html, /<input type="time" id="appointmentTime" name="appointment_time" required/); checks++;
      assert.equal(parsed.config.manualTime, true); checks++;
      parsed.resourceEl.value = '11';
      parsed.roomEl.value = '31';
      parsed.timeEl.value = '11:15';
      const requests = [];
      mountStudioBooking(parsed, url => requests.push(url));
      assert.equal(requests.length, 0); checks++;
      assert.equal(parsed.timeEl.value, '11:15'); checks++;
    }

    // 6. New booking: no edit proof, no intent=edit, never injects originalTime, toggles past-date hint when date < today
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'create-dynamic'));
      assert.equal(parsed.config.editing, false); checks++;
      assert.equal(parsed.config.slotEditContext, null); checks++;
      parsed.resourceEl.value = '11';
      parsed.roomEl.value = '31';
      const requests = [];
      mountStudioBooking(parsed, (url) => new Promise((resolve) => requests.push({ url: new URL(url), resolve })));
      assert.equal(requests.length, 1); checks++;
      assert.equal(requests[0].url.searchParams.has('intent'), false); checks++;
      assert.equal(requests[0].url.searchParams.has('exclude_id'), false); checks++;
      assert.equal(requests[0].url.searchParams.has('edit_context'), false); checks++;
      requests[0].resolve({ ok: true, json: async () => [] });
      await flush();
      assert.equal(parsed.timeEl.value, ''); checks++;
      parsed.dateEl.value = '2020-01-01';
      parsed.dateEl.listeners.change[0]();
      assert.equal(parsed.pastHintEl.hidden, false); checks++;
      assert.ok(parsed.pastHintEl.textContent.length > 0); checks++;
      assert.equal(parsed.pastHintEl.textContent, parsed.config.labels.pastHint); checks++;
    }

    // Booking review uses the selected labels and clears while availability changes.
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'create-dynamic'));
      const {form, selectTag, timeEl, dateEl} = parsed;
      const patient = new MockElement('patientSelect', '5');
      const type = new MockElement('appointmentType');
      const review = new ReviewNode('p');
      assert.match(parsed.html, /role="status" data-booking-review/); checks++;
      assert.ok(selectTag(patient.id).open.includes(locale === 'ar' ? 'الاسم أو الهاتف أو رقم الملف' : 'Name, phone or file number')); checks++;
      for (const control of [type, parsed.resourceEl, parsed.roomEl]) {
        control.options = Array.from(selectTag(control.id).body.matchAll(/<option[^>]*value="([^"]*)"[^>]*>([^<]*)<\/option>/g),
          ([,value,text]) => new MockOption(text, value));
      }
      parsed.resourceEl.value = '11';
      parsed.roomEl.value = '31';
      patient.options = ['5','6'].map(id => new MockOption('ريم (0500000000) · \u2066F-00' + id + '\u2069', id));
      form.elements = {namedItem: name => ({patient_id:patient, appointment_type:type})[name]};
      form.querySelector = selector => selector === '[data-booking-review]' ? review : null;
      const listeners = {};
      form.addEventListener = (event, fn) => { listeners[event] = fn; };
      const requests = [];
      mountStudioBooking(parsed, () => new Promise(resolve => requests.push(resolve)));
      const available = {ok:true, json:async () => [{value:'11:00', display:'11:00'}]};
      requests[0](available);
      await flush();
      timeEl.value = '11:00';
      listeners.change();
      assert.equal(review.hidden, true); checks++;
      type.value = 'treatment';
      listeners.change();
      const row = index => review.children[index].children.map(node => node.textContent);
      assert.equal(review.hidden, false); checks++;
      assert.deepEqual(row(0), [patient.options[0].text]); checks++;
      assert.deepEqual(row(1), [locale === 'ar' ? 'علاج' : 'Treatment', 'Synthetic Doctor - #11', 'Room one']); checks++;
      assert.equal(row(2)[1], '11:00'); checks++;
      assert.equal(row(2)[2], locale === 'ar' ? '30 دقيقة' : '30 minutes'); checks++;
      type.value = 'follow_up';
      listeners.change();
      assert.equal(row(1)[0], locale === 'ar' ? 'متابعة' : 'Follow-up'); checks++;
      patient.value = '6';
      patient.dispatchEvent({type:'patientselection'});
      assert.deepEqual(row(0), [patient.options[1].text]); checks++;
      assert.equal(requests.length, 1); checks++;
      const previousDay = row(2)[0];
      dateEl.value = '2026-12-08';
      dateEl.dispatchEvent({type:'change'});
      assert.equal(review.hidden, true); checks++;
      requests[1](available);
      await flush();
      assert.equal(review.hidden, false); checks++;
      assert.notEqual(row(2)[0], previousDay); checks++;
      assert.match(row(2)[0], /8.*2026/); checks++;
      assert.equal(row(1)[0], locale === 'ar' ? 'متابعة' : 'Follow-up'); checks++;
      listeners['studio:refresh-slots']({type:'studio:refresh-slots'});
      requests[2]({ok:true, json:async () => []});
      await flush();
      assert.equal(review.hidden, true); checks++;
      assert.equal(review.childElementCount, 0); checks++;
    }

    // Returning from doctor setup carries an intended time, never a reserved slot.
    {
      const html = execFileSync(phpBin, ['tests/standalone/AppointmentDoctorSetup.php', '--render', locale], {encoding:'utf8'});
      const parsed = parseBookingHtml(html);
      parsed.resourceEl.value = "77"; parsed.roomEl.value = "31";
      assert.equal(parsed.config.selectedTime, '10:15'); checks++;
      assert.match(html, /name="resume_booking" value="[0-9a-f]{48}"/); checks++;
      const requests = [];
      mountStudioBooking(parsed, url => new Promise(resolve => requests.push({url: new URL(url), resolve})));
      assert.deepEqual(Object.fromEntries(requests[0].url.searchParams),
        {date:'2027-05-07', duration:'30', partial:'1'}); checks++;
      requests[0].resolve({ok:true, json:async () => [{value:'11:00', display:'11:00'}]});
      await flush();
      assert.equal(parsed.timeEl.value, ''); checks++;
      assert.equal(parsed.timeEl.options.some(option => option.value === '10:15'), false); checks++;
      assert.equal(parsed.feedbackEl.hidden, false); checks++;
      assert.equal(parsed.feedbackEl.textContent, parsed.config.labels.timeUnavailable); checks++;
      parsed.timeEl.value = '11:00';
      parsed.timeEl.dispatchEvent({type:'change'});
      assert.equal(parsed.feedbackEl.hidden, true); checks++;
      assert.equal(parsed.durEl.value, '30'); checks++;

      const available = parseBookingHtml(html);
      available.resourceEl.value = "77"; available.roomEl.value = "31";
      mountStudioBooking(available, async () => ({ok:true, json:async () => [{value:'10:15:00', display:'10:15'}]}));
      await flush();
      assert.equal(available.timeEl.value, '10:15'); checks++;
      assert.equal(available.feedbackEl.hidden, true); checks++;
      available.timeEl.value = '';
      available.timeEl.dispatchEvent({type:'change'});
      available.dateEl.value = '2027-05-08';
      available.dateEl.dispatchEvent({type:'change'});
      await flush();
      assert.equal(available.timeEl.value, ''); checks++;
    }

    // 6b. Procedure-linked booking: sends intent=upcoming + clinical_procedure_id without edit/exclusion params, and shows upcoming-only hint on past date
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'create-procedure'));
      assert.equal(parsed.config.editing, false); checks++;
      assert.equal(parsed.config.requiresUpcoming, true); checks++;
      assert.equal(parsed.config.clinicalProcedureId, 44); checks++;
      assert.equal(parsed.config.slotEditContext, null); checks++;
      parsed.resourceEl.value = '11';
      parsed.roomEl.value = '31';
      const requests = [];
      mountStudioBooking(parsed, (url) => new Promise((resolve) => requests.push({ url: new URL(url), resolve })));
      assert.equal(requests.length, 1); checks++;
      assert.equal(requests[0].url.searchParams.get('intent'), 'upcoming'); checks++;
      assert.equal(requests[0].url.searchParams.get('clinical_procedure_id'), '44'); checks++;
      assert.equal(requests[0].url.searchParams.has('exclude_id'), false); checks++;
      assert.equal(requests[0].url.searchParams.has('edit_context'), false); checks++;
      requests[0].resolve({ ok: true, json: async () => [] });
      await flush();
      assert.equal(parsed.pastHintEl.hidden, true); checks++;
      parsed.dateEl.value = '2026-12-06';
      parsed.dateEl.listeners.change[0]();
      assert.equal(requests.length, 2); checks++;
      assert.equal(requests[1].url.searchParams.get('date'), '2026-12-06'); checks++;
      assert.equal(requests[1].url.searchParams.get('intent'), 'upcoming'); checks++;
      assert.equal(requests[1].url.searchParams.get('clinical_procedure_id'), '44'); checks++;
      assert.equal(requests[1].url.searchParams.has('exclude_id'), false); checks++;
      assert.equal(requests[1].url.searchParams.has('edit_context'), false); checks++;
      assert.equal(parsed.pastHintEl.hidden, false); checks++;
      assert.equal(parsed.pastHintEl.textContent, parsed.config.labels.procedureRequiresUpcoming); checks++;
      assert.notEqual(parsed.pastHintEl.textContent, parsed.config.labels.pastHint); checks++;
    }


    for (const scenario of ['clinic-create','clinic-multiple','clinic-edit','clinic-locked']) {
      const parsed=parseBookingHtml(renderScenario(locale,scenario));
      assert.ok(parsed.roomEl);checks++;
      const requests=[];
      mountStudioBooking(parsed,url=>new Promise(resolve=>requests.push({url:new URL(url),resolve})));
      if (scenario==='clinic-multiple' || scenario==='clinic-create') {
        assert.equal(parsed.resourceEl.value,'');assert.equal(parsed.roomEl.value,'');assert.equal(requests.length,1);checks+=3;
        const first = requests[0].url.searchParams;
        assert.equal(first.get('partial'),'1');
        assert.ok(!first.has('provider_user_id') && !first.has('room_id')); checks+=2;
        const available = {ok:true,json:async()=>[{value:'10:15',display:'10:15'}]};
        requests[0].resolve(available); await flush();
        parsed.timeEl.value = '10:15';
        parsed.timeEl.dispatchEvent({type:'change'});
        const choices = [[parsed.resourceEl,'11','provider_user_id'], [parsed.roomEl,'31','room_id']];
        if (scenario === 'clinic-create') choices.reverse();
        parsed.durEl.value = '37';
        for (const [field, value] of choices) {
          field.value = value;
          field.dispatchEvent({type:'change'});
        }
        assert.equal(requests.length,3);
        assert.equal(requests[1].url.searchParams.get('partial'), '1');
        assert.ok(choices.every(([, , key]) => !requests[1].url.searchParams.has(key)));
        assert.equal(requests[2].url.searchParams.get('duration'),'37'); checks+=4;
        requests[2].resolve(available); await flush();
        requests[1].resolve({ok:true,json:async()=>[]}); await flush();
        assert.equal(parsed.timeEl.value,'10:15'); checks++;
        parsed.durEl.value = '481';
        parsed.durEl.validity = {valid:false};
        parsed.durEl.dispatchEvent({type:'input'});
        assert.equal(parsed.timeEl.disabled,true);assert.equal(requests.length,3);checks+=2;
      }
      else if (scenario==='clinic-locked') { assert.equal(requests.length,0);assert.equal(parsed.roomEl.disabled,true);assert.equal(parsed.roomEl.value,'31');assert.ok(parsed.html.includes('Original room'));checks+=4; }
      else {
        assert.equal(requests.length,1);assert.equal(requests[0].url.searchParams.get('room_id'),'31');assert.equal(requests[0].url.searchParams.get('provider_user_id'),'11');checks+=3;
        requests[0].resolve({ok:true,json:async()=>[]});await flush();
        if (scenario==='clinic-edit') {
          assert.equal(parsed.timeEl.value,'10:00');checks++;
          parsed.roomEl.value='32';parsed.roomEl.dispatchEvent({type:'change'});
          assert.equal(requests[1].url.searchParams.get('room_id'),'32');checks++;
          requests[1].resolve({ok:true,json:async()=>[]});await flush();
          assert.equal(parsed.timeEl.options.some(o=>o.value==='10:00'),false);checks++;
        }
      }
    }

    // Whole-interval choices, including a rejected room after another operator books it.
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'clinic-multiple'));
      const warning = {};
      parsed.summary = {querySelector:()=>warning};
      parsed.doctorHint = {dataset:{label:'Doctors'}};
      parsed.roomHint = {dataset:{label:'Rooms'}};
      const {resourceEl: doctor, roomEl: room, timeEl: time, feedbackEl: feedback} = parsed;
      doctor.options = [new MockOption('Plain','11'), new MockOption('Extra','13')];
      room.options = [new MockOption('A','31'), new MockOption('B','32')];
      time.setCustomValidity = message => time.error = message;
      const requests = [];
      mountStudioBooking(parsed, url => new Promise(resolve => requests.push({url, resolve})));
      const reply = (rooms, doctors = [11]) => ({ok:true, json:async()=>[
        {value:'09:00',display:'09:00',available_provider_ids:doctors,available_room_ids:rooms},
        {value:'11:00',display:'11:00',available_provider_ids:[11,13],available_room_ids:[31,32]},
      ]});
      requests[0].resolve(reply([32])); await flush();
      time.value='09:00'; time.dispatchEvent({type:'change'});
      assert.equal(doctor.value,''); assert.equal(room.value,'');
      assert.ok(doctor.options[1].disabled && room.options[0].disabled);
      assert.match(parsed.doctorHint.textContent, /Plain/);
      assert.doesNotMatch(parsed.doctorHint.textContent, /Extra/);
      assert.match(parsed.roomHint.textContent, /Rooms.*B/);
      const order = locale === 'ar' ? [room,doctor] : [doctor,room];
      for (const field of order) {
        field.value = field === room ? '32' : '11';
        field.dispatchEvent({type:'change',target:field});
      }
      assert.equal(requests.length,1);
      assert.equal(time.value,'09:00');
      assert.ok(parsed.doctorHint.hidden && parsed.roomHint.hidden);
      parsed.durEl.dispatchEvent({type:'input'});
      requests[1].resolve(reply([31])); await flush();
      assert.equal(time.value,'09:00'); assert.equal(doctor.value,'11'); assert.equal(room.value,'32');
      assert.equal(feedback.textContent, 'B · ' + parsed.config.labels.roomBusy);
      assert.ok(time.error && !feedback.hidden && !room.options[0].disabled);
      assert.match(parsed.roomHint.textContent, /Rooms.*A/);
      assert.equal(warning.textContent, time.error); assert.equal(parsed.summary.hidden, false);
      room.value=''; room.dispatchEvent({type:'change',target:room});
      assert.equal(warning.textContent, parsed.config.labels.chooseRoom);
      assert.ok(!time.error && feedback.hidden && !parsed.summary.hidden);
      room.value='31'; room.dispatchEvent({type:'change',target:room});
      assert.ok(!time.error && feedback.hidden && parsed.summary.hidden);
      assert.equal(time.value,'09:00');
      parsed.durEl.dispatchEvent({type:'input'});
      requests[2].resolve(reply([31], [13])); await flush();
      assert.equal(feedback.textContent, 'Plain · ' + parsed.config.labels.doctorBusy);
      doctor.value=''; doctor.dispatchEvent({type:'change',target:doctor});
      assert.equal(warning.textContent, parsed.config.labels.chooseDoctor);
      doctor.value='13'; doctor.dispatchEvent({type:'change',target:doctor});
      assert.ok(parsed.summary.hidden && feedback.hidden && !time.error);
      time.value='11:00'; time.dispatchEvent({type:'change'});
      assert.ok(!time.error && feedback.hidden && !doctor.options[0].disabled && !room.options[1].disabled);
      checks += 25;
    }

    // Missing historical rooms are valid for notes only. An inactive choice
    // cannot produce new slots and should never start a futile retry cycle.
    for (const missing of [true, false]) {
      const parsed = parseBookingHtml(renderScenario(locale, 'clinic-edit'));
      const requests = [];
      if (missing) {
        parsed.roomEl.value = parsed.config.originalRoom = '';
        parsed.configText = JSON.stringify(parsed.config);
      } else {
        parsed.resourceEl.options = [new MockElement('former', parsed.resourceEl.value, {'data-picker-retired':''})];
      }
      mountStudioBooking(parsed, url => new Promise(resolve => requests.push({url, resolve})));
      assert.equal(parsed.timeEl.value, '10:00');
      assert(parsed.retryEl.hidden && parsed.feedbackEl.hidden);
      assert.equal(requests.length, 0);
      parsed.dateEl.value = '2026-12-08';
      parsed.dateEl.dispatchEvent({type:'change'});
      assert(parsed.timeEl.disabled);
      assert.equal(parsed.timeEl.value, '');
      if (missing) { assert.equal(parsed.roomEl.required, true); checks++; }
      parsed.dateEl.value = parsed.config.originalDate;
      parsed.dateEl.dispatchEvent({type:'change'});
      assert.equal(parsed.timeEl.value, '10:00');
      if (missing) { assert.equal(parsed.roomEl.required, false); checks++; }
      assert.equal(requests.length, 0);
      checks += 7;
    }

    // Failed availability leaves the saved slot usable for notes on the original schedule only.
    {
      const parsed = parseBookingHtml(renderScenario(locale, 'clinic-edit'));
      const requests = [];
      mountStudioBooking(parsed, () => new Promise(resolve => requests.push(resolve)));
      const unavailable = { ok: false, json: async () => ({error: 'Resource unavailable', code: 'RESOURCE_UNAVAILABLE'}) };
      requests[0](unavailable);
      await flush();
      assert.equal(parsed.timeEl.value, '10:00'); checks++;
      assert.equal(parsed.timeEl.disabled, false); checks++;
      parsed.roomEl.value = '32';
      parsed.roomEl.dispatchEvent({type: 'change'});
      requests[1](unavailable);
      await flush();
      assert.equal(parsed.timeEl.value, ''); checks++;
      assert.equal(parsed.timeEl.disabled, true); checks++;
    }

    // 7. A rejected booking belongs to its own retry even if another tab has flashed input.
    {
      const html = renderScenario(locale, 'create-errors');
      assert.ok(html.includes('Preserved old note') && !html.includes('Other booking')); checks++;
      assert.ok(html.includes('name="resume_booking" value="' + 'a'.repeat(48) + '"')); checks++;
      const parsed = parseBookingHtml(html);
      assert.equal(parsed.timeEl.getAttribute('aria-invalid'), 'true'); checks++;
      assert.equal(parsed.durEl.value, '45'); checks++;
      assert.equal(parsed.resourceEl.value, '11'); checks++;
    }
  }
  console.log(`Phase B reproducible edit slot preservation: ${checks} assertions passed (EN/AR, production JS + BookingPresenter).`);
})().catch(err => { console.error(err); process.exitCode = 1; });
