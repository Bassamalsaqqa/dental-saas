/* Register in context using the existing authenticated endpoint. No automatic retries after uncertain writes. */
(() => {
 'use strict';
 document.querySelectorAll('[data-studio-create-dialog]').forEach(dialog=>{if(dialog.dataset.createBound)return;dialog.dataset.createBound='true';
 const form=dialog.querySelector('form'),feedback=dialog.querySelector('[data-create-feedback]'),discard=dialog.querySelector('[data-create-discard]'),success=dialog.querySelector('[data-create-success]');
 const patient=dialog.dataset.createKind==='patient';
 const arrival = !patient && form.querySelector('#bookingWalkIn');
 if (arrival?.dataset?.queueReady === '1') {
    document.querySelectorAll('[data-walk-in-open]').forEach(button => button.hidden = false);
 }
 const focusFirst=()=>{const first=form.querySelector('input:not([type=hidden]):not([disabled]),select:not([disabled]),textarea:not([disabled])');if(!first)return;form.dataset.studioAutofocus='1';try{first.focus();}finally{delete form.dataset.studioAutofocus;}};
 const fields=()=>Array.from(form.elements).filter(e=>e.name&&!['hidden','submit','button'].includes(e.type));
 const snapshot=()=>JSON.stringify(fields().map(e=>[e.name,e.type==='checkbox'||e.type==='radio'?e.checked:e.value]));
 let original=snapshot(),busy=false,uncertain=false,denied=false,opener=null,lastFocused=null,disabled=[];
 const controls=()=>form.querySelectorAll('button[type=submit]');
 const recovery=feedback.querySelector('[data-create-reconcile]'),fallback=form.querySelector('footer>a');
 const defaultFullPage = !patient && fallback?.href;
 function syncBookingLink() {
    if (!defaultFullPage) return;
    const room = form.querySelector('[data-appointment-room]');
    const url = new URL(defaultFullPage, location.href);
    const day = form.elements.namedItem?.('appointment_date');
    if (day) {
        const selected = arrival?.checked && !arrival.disabled ? arrival.dataset.today : day.value;
        if (isValidIsoDate(selected) && (arrival?.checked || (!day.disabled && day.validity.valid))) {
            url.searchParams.set('date', selected);
        } else url.searchParams.delete('date');
    }
    const option = room?.selectedOptions?.[0];
    if (option && !room.disabled && !option.disabled && !option.hasAttribute('data-picker-retired') && option.value) {
        url.searchParams.set('room_id', option.value);
    } else url.searchParams.delete('room_id');
    fallback.href = url.href;
 }
 const expand = !patient && form.querySelector('[data-expand-booking]');
 function resizeBooking(full) {
    if (!expand) return;
    dialog.classList.toggle('is-expanded', full);
    expand.textContent = full ? expand.dataset.compact : expand.dataset.expandBooking;
 }
 if (defaultFullPage) {
    form.addEventListener('change', syncBookingLink);
    form.addEventListener('input', event => {
        if (event.target.name === 'appointment_date') syncBookingLink();
    });
    form.addEventListener('reset', () => Promise.resolve().then(syncBookingLink));
    // Keep the original control tree, draft, focus and pending slot request together.
    if (expand) {
        fallback.hidden = true;
        expand.hidden = false;
        expand.addEventListener('click', () => {
            if (busy || denied || uncertain) return;
            resizeBooking(!dialog.classList.contains('is-expanded'));
        });
    }
 }
 const isValidIsoDate=value=>{if(!/^\d{4}-\d{2}-\d{2}$/.test(value))return false;const[y,m,d]=value.split('-').map(Number);const dt=new Date(Date.UTC(y,m-1,d));return dt.getUTCFullYear()===y&&dt.getUTCMonth()===m-1&&dt.getUTCDate()===d;};
 const defaultReconcileHref=(!patient&&recovery)?(recovery.getAttribute('href')||recovery.href||''):'';
 const syncReconcileDate=submittedDate=>{if(patient||!recovery||recovery.dataset?.noDirectory!==undefined)return;const base=recovery.dataset?.reconcileBase||defaultReconcileHref||recovery.getAttribute('href')||recovery.href||'';if(!base)return;try{const url=new URL(base,location.origin);if(isValidIsoDate(submittedDate)){url.searchParams.set('date',submittedDate);recovery.href=url.href;recovery.setAttribute('href',url.href);}else if(defaultReconcileHref){recovery.href=defaultReconcileHref;recovery.setAttribute('href',defaultReconcileHref);}}catch(_){}};
 function unresolved(){if(fallback)fallback.hidden=true;feedback.hidden=false;feedback.querySelector('p').textContent=denied?dialog.dataset.denied:dialog.dataset.uncertain;recovery.hidden=false;recovery.focus();}
 function lockFields(){fallback?.setAttribute('aria-disabled','true');disabled=Array.from(form.querySelectorAll('input:not([type=hidden]),select,textarea,button')).map(field=>[field,field.disabled]);for(const[field]of disabled)field.disabled=true;}
 function unlockFields(){fallback?.removeAttribute('aria-disabled');for(const[field,wasDisabled]of disabled)field.disabled=wasDisabled;}
 // A full-page fallback must not quietly abandon an in-flight or unconfirmed create.
 fallback?.addEventListener('click',event=>{syncBookingLink();if(busy||uncertain||denied){event.preventDefault();if(!busy)unresolved();}});
 const refreshSlots = feedback.querySelector('[data-refresh-booking]');
 refreshSlots?.addEventListener('click', () => {
    if (busy || uncertain || denied) return;
    clearFeedback();
    form.dispatchEvent(new Event('studio:refresh-slots'));
 });
 const fieldErrors=[];
 function clearFeedback(){if(refreshSlots)refreshSlots.hidden=true;if(fallback)fallback.hidden=!!expand || (!!bookingButton && opener===bookingButton);recovery.hidden=true;feedback.hidden=true;feedback.querySelector('p').textContent='';feedback.querySelector('ul').replaceChildren();while(fieldErrors.length)fieldErrors.pop()();}
 function showIntakeResult(saved) {
    dialog.classList.toggle('is-saved', saved);
    dialog.querySelector('[data-intake-instructions]').hidden = saved;
    dialog.querySelector('#intake-success-title').hidden = !saved;
    dialog.setAttribute('aria-labelledby', saved ? 'intake-success-title' : 'patient-intake-title');
 }
 function reset(){
    if (patient) showIntakeResult(false);
    resizeBooking(false);
    const title = dialog.querySelector('#booking-create-title');
    if (title) {
        title.hidden = false;
        dialog.setAttribute('aria-labelledby', title.id);
    }
    form.reset();form.querySelector('#optionalEnabled')?.setAttribute('aria-expanded','false');window.initPatientCreateForms?.(form);form.__syncPatientCreateForm?.();clearFeedback();if(!patient&&recovery&&defaultReconcileHref){recovery.href=defaultReconcileHref;recovery.setAttribute('href',defaultReconcileHref);}uncertain=false;denied=false;controls().forEach(b=>b.disabled=false);form.hidden=false;success.hidden=true;discard.hidden=true;dialog.classList.remove('is-confirming');original=snapshot();}
 // Restore focus now. A queued close event can steal the next keystroke.
 function closeDialog(target=opener){dialog.close();target?.focus();opener=null;}
 function askClose(){if(busy)return;if(uncertain||denied){unresolved();return;}if(!discard.hidden){afterDiscard=null;discard.hidden=true;dialog.classList.remove('is-confirming');lastFocused?.focus();return;}if(form.hidden||snapshot()===original){closeDialog();return;}lastFocused=document.activeElement;discard.hidden=false;dialog.classList.add('is-confirming');discard.querySelector('[data-intake-keep]').focus();}
 const bookingButton = patient && document.querySelector('[data-booking-patient]');
 const stagePatient = () => bookingButton && opener === bookingButton && bookingButton.dataset.pendingIntake;
 const picker = bookingButton && bookingButton.form.elements.namedItem('patient_id');
 async function restoreIntake(reference) {
    busy = true;
    dialog.setAttribute('aria-busy','true');
    lockFields();
    let draft;
    try {
        const response = await fetch(bookingButton.dataset.intakeUrl, {
            credentials:'same-origin', cache:'no-store', signal:AbortSignal.timeout(12000),
            headers:{...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', 'X-Booking-Intake':reference}
        });
        if (response.ok) draft = (await response.json()).fields;
    } catch (_) {
        // No write occurred. Keep the booking and allow another lookup.
    } finally {
        unlockFields();
        busy = false;
        dialog.removeAttribute('aria-busy');
    }
    if (!dialog.open || bookingButton.dataset.reviewIntake !== reference) return;
    if (!draft) {
        feedback.querySelector('p').textContent = bookingButton.dataset.intakeFailed;
        feedback.hidden = false;
        feedback.focus();
        return;
    }
    for (const field of fields()) {
        if (!Object.hasOwn(draft, field.name)) continue;
        const value = draft[field.name];
        if (field.type === 'checkbox') field.checked = [true,1,'1'].includes(value);
        else field.value = value ?? '';
        if (value && field.closest('#optionalSection')) form.querySelector('#optionalEnabled')?.setAttribute('aria-expanded','true');
        if (field.type === 'date' || field.name === 'gender') field.dispatchEvent(new Event('change', {bubbles:true}));
    }
    form.__syncPatientCreateForm?.();
    const phone = form.elements.namedItem('phone');
    phone.dispatchEvent(new Event('input', {bubbles:true}));
    phone.focus();
 }
 function prefillBookingPhone() {
    const query = picker.studioBookingQuery?.();
    if (!query) return;
    const phone = form.elements.namedItem('phone');
    phone.value = window.StudioDigits?.(query) ?? query;
    if (!phone.validity.valid) {
        phone.value = '';
        return;
    }
    // Run the normal intake lookup. The untouched number still belongs to
    // the booking search, so cancelling it alone needs no discard prompt.
    phone.dispatchEvent(new Event('input', {bubbles:true}));
    original = snapshot();
    return form.querySelector('[required]:enabled:invalid');
 }
 const saveBook = patient && form.querySelector('[value="save_and_book"]');
 const saveOnly = patient && form.querySelector('[value="save_only"]');
 const saveOnlyLabel = saveOnly?.textContent;
 let afterDiscard = null;
 // A match can be used immediately when only the lookup number is typed.
 // Any other answers must go through the same discard confirmation as closing.
 function proceedWithExisting(action) {
    if (busy || uncertain || denied || !dialog.open || !discard.hidden || form.hidden) return;
    if (!fields().some(field => field.name !== 'phone' &&
        (['checkbox','radio'].includes(field.type) ? field.checked : field.value !== ''))) {
        action();
        return;
    }
    afterDiscard = action;
    askClose();
 }
 if (patient) {
    form.addEventListener('click', event => {
        const file = event.target.closest('[data-phone-search] a');
        if (!file || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        proceedWithExisting(() => {
            closeDialog();
            location.assign(file.href);
        });
    });
 }
 document.addEventListener('click', event => {
    const link = event.target.closest(patient ? '[data-patient-create-open]' : '[data-booking-create-open]')
        || (arrival && event.target.closest('[data-walk-in-open]'));
    if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
    const fromBooking = link === bookingButton;
    if (patient && dialog.hasAttribute('data-booking-only') && !fromBooking) return;
    event.preventDefault();
    if (dialog.open) return;
    opener = link;
    afterDiscard = null;
    if (patient) {
        form.toggleAttribute('data-select-for-booking', fromBooking);
    }
    const parent = link.closest('dialog');
    if (parent?.open && !fromBooking) parent.close();
    if (bookingButton) {
        dialog.querySelector('[data-intake-context]').hidden = fromBooking;
        dialog.querySelector('[data-booking-context]').hidden = !fromBooking;
    }
    if (!patient && form.querySelector('[data-booking-unavailable]:not([hidden])')) {
        // A cancelled draft must never be shown as a fresh, authorised booking.
        form.hidden = true;
        const recheck = dialog.querySelector('[data-booking-recheck]');
        recheck.hidden = false;
        dialog.showModal();
        recheck.querySelector('button').focus();
        return;
    }
    if (uncertain || denied) { dialog.showModal(); unresolved(); return; }
    if (bookingButton && saveOnly && saveBook) {
        // A hidden submit still receives Enter. Nested intake must only
        // save the patient and return to the appointment already open.
        if (fromBooking) saveBook.remove();
        else saveOnly.before(saveBook);
        saveOnly.textContent = fromBooking ? saveOnly.dataset.patientLabel : saveOnlyLabel;
        saveOnly.classList.toggle('primary', fromBooking);
        saveOnly.classList.toggle('secondary', !fromBooking);
    }
    if (saveOnly && !saveBook) saveOnly.textContent = saveOnlyLabel;
    if (saveOnly && stagePatient()) {
        saveOnly.textContent = bookingButton.form.querySelector('#bookingWalkIn')?.checked
            ? bookingButton.dataset.pendingArrival : bookingButton.dataset.pendingIntake;
    }
    reset();
    if (arrival && link.hasAttribute('data-walk-in-open')) {
        arrival.checked = true;
        original = snapshot();
    }
    // A room chosen on the board is the initial context, not an unsaved edit.
    if (!patient && link.dataset.prefillRoom) {
        const room = form.querySelector('[data-appointment-room]');
        const id = link.dataset.prefillRoom;
        if (room && !room.disabled && [...room.options].some(o => o.value === id && !o.disabled)) {
            room.value = id;
            room.dispatchEvent(new Event('studio:choices'));
            original = snapshot();
        }
    }
    const review = fromBooking && bookingButton.dataset.reviewIntake;
    const nextField = fromBooking && !review && prefillBookingPhone();
    dialog.showModal();
    if (nextField) nextField.focus();
    else focusFirst();
    dialog.dispatchEvent(new Event('studio:create-open'));
    syncBookingLink();
    if (review) restoreIntake(review);
 });
 let selectPatient;
 function stopBooking() {
    // The patient was saved separately. Leave the original draft available for review and cancellation.
    const booking = bookingButton.form;
    const notice = booking.querySelector('[data-booking-unavailable]');
    notice.hidden = false;
    for (const control of booking.querySelectorAll('[data-booking-patient], button[type="submit"]')) {
        control.disabled = true;
        control.hidden = true;
    }
    const fullPage = booking.querySelector('footer > a:not([data-form-cancel])');
    if (fullPage) fullPage.hidden = true;
    booking.addEventListener('submit', event => {
        event.preventDefault();
        event.stopImmediatePropagation();
        notice.focus();
    }, true);
    opener = notice;
 }
 if (bookingButton) {
    bookingButton.hidden = false;
    const identity = bookingButton.form.querySelector('[data-booking-identity]');
    if (identity) {
        // Intake-only users can book the returned patient without a directory lookup.
        picker.required = true;
        picker.addEventListener('invalid', event => {
            event.preventDefault();
            identity.value = picker.options[0].textContent;
            bookingButton.focus();
        });
        picker.addEventListener('change', () => {
            identity.value = picker.value ? picker.selectedOptions[0].textContent : '';
        });
    }
    const confirmation = bookingButton.form.querySelector('[data-booking-confirmation]');
    const clearConfirmation = () => {
        delete bookingButton.dataset.reviewIntake;
        confirmation.hidden = true;
        bookingButton.removeAttribute('aria-describedby');
    };
    picker.addEventListener('change', () => {
        clearConfirmation();
        const notice = bookingButton.form.previousElementSibling;
        if (picker.value && notice?.hasAttribute('data-intake-review-error')) notice.hidden = true;
    });
    bookingButton.form.addEventListener('reset', clearConfirmation);
    const walkIn = bookingButton.form.querySelector('#bookingWalkIn');
    const savedNotice = () => walkIn?.checked && !walkIn.disabled ? confirmation.dataset.arrival : confirmation.dataset.booked;
    walkIn?.addEventListener('change', () => {
        if (!confirmation.hidden && confirmation.textContent !== confirmation.dataset.existing) confirmation.textContent = savedNotice();
    });
    selectPatient = (id, label, existing, pending = false) => {
        if (opener !== bookingButton || !dialog.open || (!pending && (!Number.isSafeInteger(id) || id <= 0)) || !label) return;
        const prior = Array.from(picker.options).find(option => option.value === String(id));
        if (prior) {
            prior.textContent = label;
            prior.selected = true;
        } else {
            picker.add(new Option(label, String(id), false, true));
        }
        picker.dispatchEvent(new Event('change', {bubbles:true}));
        confirmation.textContent = existing ? confirmation.dataset.existing : savedNotice();
        confirmation.hidden = false;
        bookingButton.setAttribute('aria-describedby', confirmation.id);
        // Native close can briefly restore focus to the picker before the next
        // booking field. That focus isn't a request to browse patient files.
        bookingButton.form.dataset.studioAutofocus = '1';
        try {
            closeDialog(picker.studioNextBookingField?.() || bookingButton);
        } finally {
            delete bookingButton.form.dataset.studioAutofocus;
        }
    }
    form.addEventListener('studio:existing-patient', event => {
        if (opener !== bookingButton) return;
        const {id, label} = event.detail;
        proceedWithExisting(() => selectPatient(id, label, true));
    });
 }
 dialog.querySelector('[data-booking-recheck] button')?.addEventListener('click', () => location.reload());
 dialog.addEventListener('cancel',event=>{event.preventDefault();askClose();});
 dialog.addEventListener('studio:request-close',event=>{event.preventDefault();askClose();});
 dialog.querySelectorAll('[data-intake-close]').forEach(button=>button.addEventListener('click',askClose));
 dialog.querySelector('[data-intake-keep]').addEventListener('click', askClose);
 dialog.querySelector('[data-intake-discard]').addEventListener('click', () => {
    const finish = afterDiscard || closeDialog;
    afterDiscard = null;
    reset();
    finish();
 });
 dialog.querySelector('[data-intake-another]').addEventListener('click',() => {
    const again = arrival && arrival.checked;
    reset();
    if (again) {
        arrival.checked = true;
        original = snapshot();
    }
    focusFirst();
    dialog.dispatchEvent(new Event('studio:create-open'));
    syncBookingLink();
 });

 window.addEventListener('beforeunload',event=>{if(busy||uncertain||(dialog.open&&!form.hidden&&snapshot()!==original)){event.preventDefault();event.returnValue='';}});
 form.addEventListener('submit',async event=>{
  if(event.defaultPrevented)return;event.preventDefault();if(busy||uncertain||denied)return;
  if(!form.reportValidity())return;
  const data=new FormData(form);if(event.submitter?.name)data.set(event.submitter.name,event.submitter.value);
  if (stagePatient()) data.set('booking_only','1');
  const name=document.querySelector('meta[name=csrf-name]')?.content,token=document.querySelector('meta[name=csrf-token]')?.content;if(name&&token)data.set(name,token);
  busy=true;clearFeedback();if(!patient)syncReconcileDate(data.get('walk_in') === '1' ? arrival.dataset.today : String(data.get('appointment_date')??'').trim());dialog.querySelectorAll('[data-intake-close]').forEach(button=>button.setAttribute('aria-disabled','true'));dialog.setAttribute('aria-busy','true');lockFields();
  if (patient) form.dispatchEvent(new Event('studio:patient-saving'));
  let rejectedPatient = null, reviewIntake = false;
  const savedName=patient?[data.get('first_name'),data.get('last_name')].filter(Boolean).join(' '):[data.get('appointment_date'),data.get('appointment_time')].filter(Boolean).join(' ');
  try{
   const response=await fetch(form.action,{method:'POST',body:data,credentials:'same-origin',headers:{...window.StudioHeaders,'X-Requested-With':'XMLHttpRequest',Accept:'application/json'},signal:AbortSignal.timeout(20000)});
   if(!response.headers.get('content-type')?.includes('application/json'))throw new Error('unconfirmed');
   const payload=await response.json();if(!response.ok&&payload.success===true)throw new Error('unconfirmed');
   if(typeof payload.csrf_token==='string'&&name){document.querySelectorAll('input[type=hidden]').forEach(input=>{if(input.name===name)input.value=payload.csrf_token;});const meta=document.querySelector('meta[name=csrf-token]');if(meta)meta.content=payload.csrf_token;}
   if([401,403].includes(response.status)){denied=true;unresolved();return;}
   if(payload.uncertain===true)throw new Error('unconfirmed');
   if(payload.success!==true){
    if (!patient && response.status === 422 && payload.code === 'PATIENT_REVIEW'
        && /^new-[a-f0-9]{32}$/.test(data.get('patient_id'))) {
        rejectedPatient = data.get('patient_id');
        reviewIntake = payload.review_intake === true;
    }
    // Patient store returns db_errors only after confirming rollback.
    let errors = payload.errors;
    if (rejectedPatient && !errors && typeof payload.message === 'string') {
        errors = {patient_id:payload.message};
    }
    if(patient&&response.ok&&payload.success===false&&payload.db_errors){
     errors=payload.db_errors;
     if(!Object.values(errors).some(value=>typeof value==='string'&&value.trim()))throw new Error('unconfirmed');
    }
    if(errors&&typeof errors==='object'&&!Array.isArray(errors)){
     if(patient && errors.confirm_shared_phone && form.elements.confirm_shared_phone){
      const confirmation = form.elements.confirm_shared_phone;
      confirmation.value = data.get('phone');
      confirmation.checked = false;
      confirmation.closest('[data-shared-phone]').hidden = false;
     }
     feedback.querySelector('p').textContent=dialog.dataset.failed;
     for(const[key,message]of Object.entries(errors)){
      if(typeof message!=='string')continue;
      const li=document.createElement('li');
      let releaseError;
      const node=disabled.find(([input,locked])=>!locked&&(input.name===key||input.id===key))?.[0];
      if(node?.id){
       const link=document.createElement('a');
       link.href='#'+node.id;
       link.textContent=message;
       if(window.StudioControls?.bindFieldError) {
           releaseError = window.StudioControls.bindFieldError(link,node);
           fieldErrors.push(releaseError);
       }
       else link.addEventListener('click',event=>{
        event.preventDefault();
        if(node.closest('#optionalSection'))form.querySelector('#optionalEnabled[aria-expanded="false"]')?.click();
        node.focus();
       });
       li.append(link);
      }else li.textContent=message;
      const list = feedback.querySelector('ul');
      list.append(li);
      if (rejectedPatient && key === 'patient_id' && node) {
        const resolved = () => {
            if (!node.value || node.value === rejectedPatient) return;
            node.removeEventListener('change', resolved);
            li.remove();
            if (!list.children.length) clearFeedback();
            else if (releaseError) {
                fieldErrors.splice(fieldErrors.indexOf(releaseError), 1);
                releaseError();
            }
        };
        node.addEventListener('change', resolved);
        fieldErrors.push(() => node.removeEventListener('change', resolved));
      }
     }
     feedback.hidden=false;feedback.focus();return;
    }
    if (response.status === 422 && payload.code !== 'EXECUTION_ERROR' && typeof payload.message === 'string') {
        feedback.querySelector('p').textContent = payload.message;
        if (!patient && data.get('walk_in') !== '1' && payload.code === 'SLOT_UNAVAILABLE' && refreshSlots) refreshSlots.hidden = false;
        feedback.hidden = false;
        feedback.focus();
        return;
    }
    throw new Error('unconfirmed');
   }
   if (stagePatient()) {
       if (!/^new-[a-f0-9]{32}$/.test(payload.pending_patient) || !/^[a-f0-9]{32}$/.test(payload.registration_key)) throw new Error('unconfirmed');
       form.elements.namedItem('registration_key').defaultValue = payload.registration_key;
       selectPatient(payload.pending_patient, savedName, false, true);
       return;
   }
   const id=Number(patient?payload.patient_id:payload.id);if(!Number.isSafeInteger(id)||id<=0)throw new Error('unconfirmed');
   // Only a confirmed save starts a new registration when this dialog is reused.
   const registrationKey = patient && form.querySelector('[name="registration_key"]');
   if (registrationKey) registrationKey.defaultValue = payload.registration_key || '';
   const confirmation = dialog.querySelector('[data-intake-saved-name]');
   const review = !patient && form.querySelector('[data-booking-review]');
   const bookingTitle = !patient && dialog.querySelector('#booking-created-title');
   if (bookingTitle) {
       const title = dialog.querySelector('#booking-create-title');
       if (title) {
           title.hidden = true;
           dialog.setAttribute('aria-labelledby', bookingTitle.id);
       }
       bookingTitle.dataset.booked ??= bookingTitle.textContent;
       const arrived = data.get('walk_in') === '1';
       bookingTitle.textContent = arrived ? payload.message : bookingTitle.dataset.booked;
       for (const action of success.querySelectorAll('[data-arrival]')) {
           action.dataset.booked ??= action.textContent;
           action.textContent = arrived ? action.dataset.arrival : action.dataset.booked;
       }
       const calendar = success.querySelector('[data-intake-schedule]');
       if (calendar) calendar.hidden = arrived;
   }
   if (review && !review.hidden && review.childElementCount) {
       confirmation.replaceChildren(...Array.from(review.childNodes, node => node.cloneNode(true)));
   } else {
       if (patient) {
           confirmation.firstElementChild.textContent = savedName;
           confirmation.lastElementChild.textContent = '#' + id;
       } else confirmation.textContent = savedName;
   }
   // Permissions may have changed while the form was open. A save alone cannot authorize a handoff.
   const canBook = patient && payload.can_book === true;
   const nested = patient && bookingButton && opener === bookingButton;
   const requested = patient && saveBook && event.submitter === saveBook;
   if (patient) {
       const unavailable = !canBook && Boolean(nested || requested);
       if (nested && !canBook) stopBooking();
       showIntakeResult(true);
       success.querySelector('[data-intake-no-booking]').hidden = !unavailable;
       success.querySelector('[data-intake-another]').hidden = unavailable;
   }
   const recordLink = dialog.querySelector('[data-intake-record]');
   if (recordLink) {
       recordLink.hidden = patient && payload.can_view_patient !== true;
       if (recordLink.hidden) recordLink.removeAttribute('href');
       else {
           const record = new URL(dialog.dataset.recordBase.replace(/\/$/, '') + '/' + id, location.origin);
           record.searchParams.set('return_to', dialog.dataset.returnContext || 'patients');
           recordLink.href = record.href;
       }
   }
   const schedule = dialog.querySelector('[data-intake-schedule]');
   if (schedule && recovery) schedule.href = recovery.href;
   const book = dialog.querySelector('[data-intake-book]');
   if (book) {
       book.hidden = !canBook;
       book.removeAttribute('href');
   }
   if (book && canBook) {
       const url = new URL(dialog.dataset.bookBase, location.origin);
       url.searchParams.set('patient_id', String(id));
       url.searchParams.set('return_to', recordLink && !recordLink.hidden ? 'patient/' + id : 'dashboard');
       book.href = url.href;
   }
   form.hidden = true;
   success.hidden = false;
   success.focus();
   original = snapshot();
   document.dispatchEvent(new CustomEvent(patient ? 'studio:patient-created' : 'studio:appointment-created', {detail:{id}}));
   if (canBook && nested) selectPatient(id, confirmation.textContent, false);
   else if (canBook && requested && book) location.assign(book.href);
  }catch(_){uncertain=true;unresolved();}
  finally {
    busy=false;
    dialog.querySelectorAll('[data-intake-close]').forEach(button=>button.removeAttribute('aria-disabled'));
    dialog.removeAttribute('aria-busy');
    if (!uncertain && !denied) {
        unlockFields();
        if (rejectedPatient) {
            const selection = form.elements.patient_id;
            if (selection?.value === rejectedPatient) {
                const expired = selection.selectedOptions[0];
                selection.value = '';
                expired?.remove();
                selection.dispatchEvent(new Event('change', {bubbles:true}));
                const reopen = form.querySelector('[data-booking-patient]');
                if (reviewIntake && reopen?.dataset.intakeUrl) reopen.dataset.reviewIntake = rejectedPatient;
            }
        }
        if (patient && !form.hidden && dialog.open) form.dispatchEvent(new Event('studio:patient-rejected'));
    }
  }
 });
});
})();
