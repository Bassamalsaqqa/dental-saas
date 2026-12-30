/* Availability is advisory. Existing locked server mutations remain authoritative. */
(() => {
const normalizeValidTime=value=>{const raw=String(value??'').trim();const match=raw.match(/^((?:[01]\d|2[0-3]):[0-5]\d)(?::00)?$/);return match?match[1]:'';};
// One day of advice serves both selection orders. Never choose a resource for the operator.
window.bookingChoices = (doctor, room, time, feedback, labels, updated = () => {}) => {
    let rows = [];
    let dayKey;
    const restricted = new Set();
    const permits = (ids, field) => !field.value || ids.some(id => String(id) === field.value);
    function restrict(field, ids) {
        const available = new Set(ids?.map(String));
        let changed = false;
        for (const option of field.options || []) {
            if (!option.value || option.hasAttribute?.('data-picker-retired')) continue;
            const busy = ids && !available.has(option.value);
            if (busy && !option.disabled) {
                restricted.add(option);
                option.disabled = true;
                changed = true;
            } else if (!busy && restricted.delete(option)) {
                option.disabled = false;
                changed = true;
            }
        }
        if (changed) field.dispatchEvent(new Event('studio:choices'));
        const hint = document.getElementById(field.id + '-available');
        if (!hint) return;
        const names = ids && !available.has(field.value) ? Array.from(field.options)
            .filter(option => available.has(option.value) && !option.disabled)
            .map(option => '\u2068' + option.textContent.trim() + '\u2069') : [];
        const more = names.length > 2 ? ' · \u2066+' + (names.length - 2) + '\u2069' : '';
        const text = names.length ? hint.dataset.label + ' · ' + names.slice(0, 2).join(' · ') + more : '';
        hint.hidden = !text;
        if (hint.textContent !== text) hint.textContent = text;
    }
    function sync() {
        const slot = rows.find(row => row.value === time.value);
        restrict(doctor, slot?.available_provider_ids);
        restrict(room, slot?.available_room_ids);
        const conflicts = [];
        for (const [field, ids, message] of [[doctor, slot?.available_provider_ids, labels.doctorBusy],
                [room, slot?.available_room_ids, labels.roomBusy]]) {
            if (ids && !permits(ids, field)) {
                conflicts.push(field.selectedOptions[0].textContent.trim() + ' · ' + message);
            }
        }
        const message = conflicts.join(' ');
        time.setCustomValidity?.(message);
        if (slot || !rows.length || !time.value) {
            feedback.hidden = !message;
            feedback.textContent = message;
        }
        updated(slot, message);
    }
    function filter(slots, desired, key) {
        rows = slots.map(row => {
            const value = row.value || row.time || row;
            return {...row, value: normalizeValidTime(value) || value};
        });
        desired = normalizeValidTime(desired);
        dayKey = key;
        return rows.filter(row => row.value === desired || !row.available_provider_ids ||
            (permits(row.available_provider_ids, doctor) && permits(row.available_room_ids, room)));
    }
    function reuse(key) {
        if (dayKey !== key || !rows.length || !rows[0].available_provider_ids) return false;
        const selected = time.value;
        const visible = filter(rows, selected, key);
        time.replaceChildren(new Option(visible.length ? labels.select : labels.empty, ''),
            ...visible.map(row => new Option(row.display || row.label || row.value, row.value, false, row.value === selected)));
        sync();
        return true;
    }
    return {filter, sync, reuse, clear() { rows = []; dayKey = null; sync(); }};
};
const node=document.getElementById('booking-config');if(!node)return;
const config=JSON.parse(node.textContent),date=document.getElementById('appointmentDate'),duration=document.getElementById('duration'),resource=document.querySelector('[data-appointment-provider]'),room=document.querySelector('[data-appointment-room]'),feedback=document.getElementById('booking-slot-feedback'),retry=document.getElementById('booking-slot-retry'),pastHint=document.getElementById('booking-past-date-hint');
// Without scripting the full form submits a native time to the same locked availability check.
let time = document.getElementById('appointmentTime');
if (time?.hasAttribute?.('data-slot-input')) {
    const select = document.createElement('select');
    select.id = time.id;
    select.name = time.name;
    select.dir = 'auto';
    select.required = true;
    if (time.hasAttribute('aria-invalid')) select.setAttribute('aria-invalid', 'true');
    select.add(new Option(config.labels.select, ''));
    time.replaceWith(select);
    time = select;
    time.labels[0].querySelector('span').hidden = false;
}
let request=0,abort,initialized=false;
const booking = time.form;
// Native reset restores values, but leaves disabled controls untouched.
const walkInFields = new Map();
function restoreSchedule() {
    for (const [field, prior] of walkInFields) {
        field.disabled = prior.disabled;
        field.closest('.form-field').hidden = prior.hidden;
    }
    walkInFields.clear();
}
const walkIn = booking?.querySelector?.('[data-walk-in] input');
const submit = walkIn && booking.querySelector('button[type="submit"]');
const bookLabel = submit?.textContent;
let offerRoom = () => {};
const preferredRoom = document.getElementById('booking-preferred-room');
if (preferredRoom && resource && room) {
    offerRoom = () => {
        const id = resource.selectedOptions[0]?.dataset.preferredRoom;
        const option = id && Array.from(room.options).find(o => o.value === id && !o.disabled && !o.hasAttribute('data-picker-retired'));
        preferredRoom.hidden = !option || resource.selectedOptions[0]?.disabled || Boolean(room.value) || room.disabled || resource.disabled;
        preferredRoom.value = preferredRoom.hidden ? '' : id;
        preferredRoom.querySelector('bdi').textContent = preferredRoom.hidden ? '' : option.textContent;
    };
    preferredRoom.addEventListener('click', () => {
        offerRoom();
        if (preferredRoom.hidden) return;
        room.value = preferredRoom.value;
        room.dispatchEvent(new Event('change', {bubbles:true}));
        date.focus();
    });
    resource.addEventListener('change', offerRoom);
    room.addEventListener('change', offerRoom);
    booking?.addEventListener('reset', () => queueMicrotask(offerRoom));
    offerRoom();
}
const conflictSummary = document.getElementById('booking-conflict');
const choices = !config.editing && !config.manualTime && resource && room
    ? window.bookingChoices(resource, room, time, feedback, config.labels, (slot, message) => {
        offerRoom();
        if (!slot || !conflictSummary) return;
        conflictSummary.querySelector('p').textContent = message ||
            (!resource.value ? config.labels.chooseDoctor : !room.value ? config.labels.chooseRoom : '');
        conflictSummary.hidden = !message && Boolean(resource.value && room.value);
        if (conflictSummary.hidden) time.removeAttribute('aria-invalid');
    }) : null;
// A short row of shortcuts mirrors the authoritative select, including resource changes.
const times = document.getElementById('booking-time-choices');
if (times) {
    const markTime = () => {
        for (const button of times.children) {
            const selected = button.value === time.value;
            button.setAttribute('aria-pressed', String(selected));
            button.className = selected ? 'button primary' : 'button secondary';
        }
    };
    const refreshTimes = () => {
        const slots = time.disabled ? [] : Array.from(time.options)
            .filter(option => !option.disabled && normalizeValidTime(option.value)).slice(0, 4);
        times.hidden = !slots.length;
        times.replaceChildren(...slots.map(option => {
            const button = document.createElement('button');
            button.type = 'button';
            button.dir = 'auto';
            button.value = option.value;
            button.textContent = option.textContent;
            return button;
        }));
        markTime();
    };
    times.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button || time.disabled || !Array.from(time.options).some(option =>
            !option.disabled && option.value === button.value)) return;
        time.value = button.value;
        time.dispatchEvent(new Event('change', {bubbles:true}));
    });
    time.addEventListener('change', markTime);
    new MutationObserver(refreshTimes).observe(time, {childList:true, attributes:true, attributeFilter:['disabled']});
    refreshTimes();
}
const suggestion = document.getElementById('booking-slot-suggestion');
suggestion?.addEventListener('click', () => {
    if (time.disabled || suggestion.hidden) return;
    time.value = suggestion.value;
    time.dispatchEvent(new Event('change', {bubbles: true}));
    time.focus();
});
const review = booking?.querySelector?.('[data-booking-review]');
const patient = booking?.elements?.namedItem?.('patient_id');
const appointmentType = booking?.elements?.namedItem?.('appointment_type');
function reviewLine(tag, parts) {
    const line = document.createElement(tag);
    line.className = 'booking-review-line';
    for (const part of parts) {
        const value = document.createElement('bdi');
        value.textContent = part;
        if (line.childElementCount) line.append(' · ');
        line.append(value);
    }
    return line;
}
function describeBooking() {
    if (!review) return;
    const label = field => field?.value && field.selectedOptions?.[0]?.textContent.trim();
    const identity = patient?.dataset?.bookingPatientLabel || label(patient);
    const now = walkIn?.checked && !walkIn.disabled;
    const visit = [label(appointmentType)];
    if (!now || walkIn.dataset.queueReady !== '1') visit.push(label(resource), label(room));
    const span = duration.value && duration.value + ' ' + duration.dataset.unit;
    const slot = now ? [span] : [config.manualTime ? time.value : label(time), span];
    review.hidden = time.validity?.customError || duration.validity?.valid === false || (!now && (time.disabled || !date.value || date.validity?.valid === false)) || !identity || !visit.every(Boolean) || !slot.every(Boolean);
    if (review.hidden) {
        review.replaceChildren();
        return;
    }
    const day = new Date(date.value + 'T12:00:00');
    const dayLabel = now ? walkIn.parentElement.textContent.trim() : day.toLocaleDateString(document.documentElement.lang === 'ar' ? 'ar-PS-u-nu-latn' : 'en-GB',
        {year:'numeric', month:'long', day:'numeric', weekday:'short'});
    review.replaceChildren(
        reviewLine('strong', [identity]),
        reviewLine('span', visit),
        reviewLine('span', [dayLabel, ...slot])
    );
}
booking?.addEventListener?.('change', describeBooking);
patient?.addEventListener('patientselection', describeBooking);

const originalTime=normalizeValidTime(config.originalTime);
let preferredTime=normalizeValidTime(config.selectedTime)||String(config.selectedTime||'');
const markReady=()=>{if(!initialized){initialized=true;time.form?.dispatchEvent(new Event('studio:initial-values-ready'));}};
const hasClinicalProcedure=()=>{if(config.requiresUpcoming||Number(config.clinicalProcedureId)>0)return true;const procInput=(time.form||date?.form)?.querySelector?.('input[name="clinical_procedure_id"]');return /^[1-9]\d*$/.test(String(procInput?.value??'').trim());};
function refreshCsrf(data){if(!data||typeof data.csrf_token!=='string'||!data.csrf_token)return;if(typeof window.refreshCsrfToken==='function')window.refreshCsrfToken(data.csrf_token);const name=document.querySelector('meta[name=csrf-name]')?.content,meta=document.querySelector('meta[name=csrf-token]');if(meta)meta.content=data.csrf_token;if(name)document.querySelectorAll('input[type=hidden]').forEach(input=>{if(input.name===name)input.value=data.csrf_token;});}
function extractSlots(data){if(Array.isArray(data))return data;if(data&&Array.isArray(data.slots))return data.slots;if(data&&typeof data==='object')return Object.values(data).filter(row=>row&&typeof row==='object'&&'value'in row&&('display'in row||'label'in row));return [];}
function options(rows,selected=''){const normSelected=normalizeValidTime(selected)||String(selected||'');time.replaceChildren(...rows.map(row=>new Option(row.label||row.display||'',row.value||'',false,String(row.value)===normSelected)));}
function syncPastDateHint(){if(!pastHint)return;const isPast=Boolean(!config.editing&&date?.value&&config.today&&date.value<config.today);if(!isPast){pastHint.textContent='';pastHint.hidden=true;return;}const msg=hasClinicalProcedure()?String(config.labels?.procedureRequiresUpcoming||''):String(config.labels?.pastHint||'');pastHint.textContent=msg;pastHint.hidden=msg==='';}
// Historical visits may have no recorded assignment. Keep a notes-only
// edit possible, without making a new schedule bookable with missing fields.
function sameResources() {
    return date.value === config.originalDate && Number(duration.value) === Number(config.originalDuration)
        && String(resource?.value ?? '') === String(config.originalResource ?? '')
        && String(room?.value ?? '') === String(config.originalRoom ?? '');
}
function requireAssignments() {
    if (!config.editing || !config.reschedulable || !room || !resource) return;
    const changed = !sameResources() || (time.value && normalizeValidTime(time.value) !== originalTime);
    if (!config.originalRoom) room.required = Boolean(changed);
    if (!config.originalResource) resource.required = Boolean(changed);
}
time.addEventListener('change', requireAssignments);
async function load(event) {
 requireAssignments();
 const owner=node.closest('dialog');if(owner&&!owner.open)return;
 const key = date.value + '/' + duration.value;
 if ((event?.target === resource || event?.target === room) && !walkIn?.checked && choices?.reuse(key)) {
    if (suggestion) suggestion.hidden = true;
    describeBooking();
    return;
 }
 if (walkIn && submit) {
    const available = !hasClinicalProcedure();
    walkIn.disabled = !available;
    walkIn.parentElement.hidden = !available;
    const now = available && walkIn.checked;
    submit.textContent = now ? walkIn.dataset.save : bookLabel;
    const title = owner?.querySelector?.('#booking-create-title');
    const typeLabel = appointmentType?.labels?.[0];
    for (const [element, label] of [[title, walkIn.dataset.save], [typeLabel, walkIn.dataset.typeLabel]]) {
        if (!element || !label) continue;
        element.dataset.bookingLabel ??= element.textContent;
        element.textContent = now ? label : element.dataset.bookingLabel;
    }
    const heading = booking.querySelector('[data-booking-schedule]');
    if (heading) heading.hidden = now && walkIn.dataset.queueReady === '1';
    const fields = walkIn.dataset.queueReady === '1' ? [date, time, resource, room] : [date, time];
    if (!now) restoreSchedule();
    if (now) {
        for (const field of fields) {
            const group = field.closest('.form-field');
            if (!walkInFields.has(field)) walkInFields.set(field, {disabled: field.disabled, hidden: group.hidden});
            field.disabled = true;
            group.hidden = true;
        }
        request++;
        abort?.abort();
        choices?.clear();
        for (const block of [suggestion, pastHint, feedback, retry]) if (block) block.hidden = true;
        describeBooking();
        markReady();
        return;
    }
 }
 syncPastDateHint();
 if(config.editing&&config.reschedulable===false&&time.disabled){markReady();return;}
 const checkingConflict = event?.type === 'studio:refresh-slots';
 if (suggestion) {
    suggestion.hidden = true;
    suggestion.removeAttribute('aria-describedby');
 }
 const rejectedTime = checkingConflict ? normalizeValidTime(time.value) : '';
 // Availability is a view-only endpoint. Staff granted create alone can
 // submit an explicit time to the same locked availability check on save.
 if (config.manualTime) {
    if (checkingConflict) { time.value = ''; time.focus(); }
    markReady();
    describeBooking();
    return;
 }
 if (checkingConflict) {
    time.value = '';
    preferredTime = '';
 }
 if (review) review.hidden = true;
 const desiredTime=initialized?(normalizeValidTime(time.value)||preferredTime):preferredTime;
 const version=++request;abort?.abort();abort=new AbortController();feedback.hidden=true;retry.hidden=true;
 const unchangedContext = config.editing && config.reschedulable === true && originalTime !== '' && sameResources();
 const retired = field => field?.selectedOptions?.[0]?.hasAttribute?.('data-picker-retired');
 const currentSlot={value:originalTime,display:originalTime+' ('+config.labels.current+')'};
 function showAvailabilityError(message,resourceUnavailable=false){
  const preserveSavedTime=unchangedContext&&resourceUnavailable;
  options(preserveSavedTime?[currentSlot]:[{value:'',label:message}],preserveSavedTime?originalTime:'');
  time.disabled=!preserveSavedTime;feedback.textContent=message;feedback.hidden=false;retry.hidden=false;
  if(preserveSavedTime)markReady();
 }
 choices?.clear();
 if(!date.value||date.validity?.valid===false||!duration.value||duration.validity?.valid===false||!resource||resource.disabled||!room||room.disabled||
    (config.editing && (!resource.value || !room.value || retired(resource) || retired(room)))){
  if(unchangedContext){options([{value:'',label:config.labels.select},currentSlot],desiredTime||originalTime);time.disabled=false;markReady();return;}
  options([{value:'',label:config.labels.prerequisites}]);time.disabled=true;return;
 }
 options([{value:'',label:config.labels.loading}]);time.disabled=true;
 try{
  const url=new URL(config.url,location.origin);url.searchParams.set('date',date.value);url.searchParams.set('duration',duration.value);
  if (choices) url.searchParams.set('partial','1');
  else {
    if(resource.value)url.searchParams.set('provider_user_id',resource.value);
    if(room.value)url.searchParams.set('room_id',room.value);
  }
  if(config.editing)url.searchParams.set('intent','edit');
  else if(hasClinicalProcedure()){url.searchParams.set('intent','upcoming');const procInput=(time.form||date?.form)?.querySelector?.('input[name="clinical_procedure_id"]');const procVal=String(procInput?.value??config.clinicalProcedureId??'').trim();if(/^[1-9]\d*$/.test(procVal))url.searchParams.set('clinical_procedure_id',procVal);}
  if(config.editing&&Number(config.id)>0&&typeof config.slotEditContext==='string'&&/^[a-f0-9]{64}$/.test(config.slotEditContext)){url.searchParams.set('exclude_id',String(config.id));url.searchParams.set('edit_context',config.slotEditContext);}
  const signal = typeof AbortSignal !== 'undefined' && AbortSignal.any && AbortSignal.timeout
    ? AbortSignal.any([abort.signal, AbortSignal.timeout(12000)]) : abort.signal;
  const response=await fetch(url,{credentials:'same-origin',headers:{...window.StudioHeaders,'X-Requested-With':'XMLHttpRequest'},signal});
  let data=null;try{data=await response.json();}catch(_){data=null;}
  if(version!==request)return;
  if(data===null||typeof data!=='object')throw new Error('Invalid availability response');
  refreshCsrf(data);
  if(!response.ok||(data&&typeof data.error==='string'&&data.error!=='')){const msg=(data&&typeof data.error==='string'&&data.error)?data.error:config.labels.failed;showAvailabilityError(msg,data.code==='RESOURCE_UNAVAILABLE');return;}
  let slots=extractSlots(data);
  if (choices) slots = choices.filter(slots, desiredTime, key);
  else slots=slots.map(row=>{const norm=normalizeValidTime(row.value);return norm?{...row,value:norm}:row;});
  if(unchangedContext&&!slots.some(row=>normalizeValidTime(row.value)===originalTime))slots.push(currentSlot);
  options([{value:'',label:slots.length?config.labels.select:config.labels.empty},...slots],desiredTime);time.disabled=false;choices?.sync();markReady();
  if((checkingConflict || desiredTime) && !time.value){
   feedback.textContent=slots.length ? config.labels.timeUnavailable : config.labels.empty;
   feedback.hidden=false;
   if (suggestion && slots.length) {
    const requested = rejectedTime || desiredTime;
    const choices = slots.filter(slot => normalizeValidTime(slot.value) && slot.value !== requested);
    const next = choices.find(slot => slot.value > requested) || choices.at(-1);
    if (next) {
     suggestion.value = next.value;
     suggestion.textContent = config.labels.suggest + ' · \u2066' + (next.label || next.display || next.value) + '\u2069';
     suggestion.hidden = false;
     // Keep the rejection in the announcement and leave the choice to the operator.
     const notice = config.editing && version === 1 && document.getElementById('edit-time-error');
     if (notice && document.activeElement === notice) {
        suggestion.setAttribute('aria-describedby', notice.id);
        suggestion.focus();
     }
    }
   }
  }
 }catch(error){
  if(error.name==='AbortError'||version!==request)return;
  showAvailabilityError(config.labels.failed);
 } finally {
    if (version === request) {
        describeBooking();
        if (checkingConflict && owner?.open) (time.disabled ? retry : time).focus();
    }
 }
}
time.addEventListener('change',()=>{
 if(suggestion) suggestion.hidden=true;
 if(time.value)feedback.hidden=true;
 preferredTime=normalizeValidTime(time.value);
 choices?.sync();
});
booking?.addEventListener?.('reset', () => {
 restoreSchedule();
 request++;
 abort?.abort();
 choices?.clear();
 initialized = false;
 preferredTime = normalizeValidTime(config.selectedTime) || String(config.selectedTime || '');
});
walkIn?.addEventListener('change', load);
booking?.addEventListener?.('studio:refresh-slots',load);
node.closest('dialog')?.addEventListener('studio:create-open',load);document.addEventListener('studio:appointment-created',()=>{const notice=document.getElementById('booking-created-refresh');if(notice)notice.hidden=false;});
duration.addEventListener('input',load);
[date,resource,room].forEach(element=>element?.addEventListener('change',load));retry.addEventListener('click',load);load();
})();
