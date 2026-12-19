/* Register in context using the existing authenticated endpoint. No automatic retries after uncertain writes. */
(() => {
 'use strict';
 document.querySelectorAll('[data-studio-create-dialog]').forEach(dialog=>{if(dialog.dataset.createBound)return;dialog.dataset.createBound='true';
 const form=dialog.querySelector('form'),feedback=dialog.querySelector('[data-create-feedback]'),discard=dialog.querySelector('[data-create-discard]'),success=dialog.querySelector('[data-create-success]');
 const patient=dialog.dataset.createKind==='patient';
 const focusFirst=()=>{const first=form.querySelector('input:not([type=hidden]):not([disabled]),select:not([disabled]),textarea:not([disabled])');if(!first)return;form.dataset.studioAutofocus='1';try{first.focus();}finally{delete form.dataset.studioAutofocus;}};
 const fields=()=>Array.from(form.elements).filter(e=>e.name&&!['hidden','submit','button'].includes(e.type));
 const snapshot=()=>JSON.stringify(fields().map(e=>[e.name,e.type==='checkbox'||e.type==='radio'?e.checked:e.value]));
 let original=snapshot(),busy=false,uncertain=false,denied=false,opener=null,lastFocused=null,disabled=[];
 const controls=()=>form.querySelectorAll('button[type=submit]');
 const recovery=feedback.querySelector('[data-create-reconcile]'),fallback=form.querySelector('footer>a');
 const isValidIsoDate=value=>{if(!/^\d{4}-\d{2}-\d{2}$/.test(value))return false;const[y,m,d]=value.split('-').map(Number);const dt=new Date(Date.UTC(y,m-1,d));return dt.getUTCFullYear()===y&&dt.getUTCMonth()===m-1&&dt.getUTCDate()===d;};
 const defaultReconcileHref=(!patient&&recovery)?(recovery.getAttribute('href')||recovery.href||''):'';
 const syncReconcileDate=submittedDate=>{if(patient||!recovery)return;const base=recovery.dataset?.reconcileBase||defaultReconcileHref||recovery.getAttribute('href')||recovery.href||'';if(!base)return;try{const url=new URL(base,location.origin);if(isValidIsoDate(submittedDate)){url.searchParams.set('date',submittedDate);recovery.href=url.href;recovery.setAttribute('href',url.href);}else if(defaultReconcileHref){recovery.href=defaultReconcileHref;recovery.setAttribute('href',defaultReconcileHref);}}catch(_){}};
 function unresolved(){if(fallback)fallback.hidden=true;feedback.hidden=false;feedback.querySelector('p').textContent=denied?dialog.dataset.denied:dialog.dataset.uncertain;recovery.hidden=false;recovery.focus();}
 function lockFields(){fallback?.setAttribute('aria-disabled','true');disabled=Array.from(form.querySelectorAll('input:not([type=hidden]),select,textarea,button')).map(field=>[field,field.disabled]);for(const[field]of disabled)field.disabled=true;}
 function unlockFields(){fallback?.removeAttribute('aria-disabled');for(const[field,wasDisabled]of disabled)field.disabled=wasDisabled;}
 // A full-page fallback must not quietly abandon an in-flight or unconfirmed create.
 fallback?.addEventListener('click',event=>{if(busy||uncertain||denied){event.preventDefault();if(!busy)unresolved();}});
 const fieldErrors=[];
 function clearFeedback(){if(fallback)fallback.hidden=!!bookingButton && opener===bookingButton;recovery.hidden=true;feedback.hidden=true;feedback.querySelector('p').textContent='';feedback.querySelector('ul').replaceChildren();while(fieldErrors.length)fieldErrors.pop()();}
 function reset(){form.reset();form.querySelector('#optionalEnabled')?.setAttribute('aria-expanded','false');window.initPatientCreateForms?.(form);form.__syncPatientCreateForm?.();clearFeedback();if(!patient&&recovery&&defaultReconcileHref){recovery.href=defaultReconcileHref;recovery.setAttribute('href',defaultReconcileHref);}uncertain=false;denied=false;controls().forEach(b=>b.disabled=false);form.hidden=false;success.hidden=true;discard.hidden=true;dialog.classList.remove('is-confirming');original=snapshot();}
 // Restore focus now. A queued close event can steal the next keystroke.
 function closeDialog(){dialog.close();opener?.focus();opener=null;}
 function askClose(){if(busy)return;if(uncertain||denied){unresolved();return;}if(!discard.hidden){discard.hidden=true;dialog.classList.remove('is-confirming');lastFocused?.focus();return;}if(form.hidden||snapshot()===original){closeDialog();return;}lastFocused=document.activeElement;discard.hidden=false;dialog.classList.add('is-confirming');discard.querySelector('[data-intake-keep]').focus();}
 const bookingButton = patient && document.querySelector('[data-booking-patient]');
 document.addEventListener('click', event => {
    const link = event.target.closest(patient ? '[data-patient-create-open]' : '[data-booking-create-open]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
    const fromBooking = link === bookingButton;
    if (patient && dialog.hasAttribute('data-booking-only') && !fromBooking) return;
    event.preventDefault();
    if (dialog.open) return;
    opener = link;
    const parent = link.closest('dialog');
    if (parent?.open && !fromBooking) parent.close();
    if (bookingButton) {
        dialog.querySelector('[data-intake-context]').hidden = fromBooking;
        dialog.querySelector('[data-booking-context]').hidden = !fromBooking;
    }
    if (uncertain || denied) { dialog.showModal(); unresolved(); return; }
    reset();
    dialog.showModal();
    focusFirst();
    dialog.dispatchEvent(new Event('studio:create-open'));
 });
 if (bookingButton) {
    const picker = bookingButton.form.elements.namedItem('patient_id');
    const confirmation = bookingButton.form.querySelector('[data-booking-confirmation]');
    const clearConfirmation = () => {
        confirmation.hidden = true;
        bookingButton.removeAttribute('aria-describedby');
    };
    picker.addEventListener('change', clearConfirmation);
    bookingButton.form.addEventListener('reset', clearConfirmation);
    document.addEventListener('studio:patient-created', event => {
        if (opener !== bookingButton || !dialog.open || success.hidden) return;
        const id = event.detail?.id;
        if (!Number.isSafeInteger(id) || id <= 0) return;
        const label = success.querySelector('[data-intake-saved-name]').textContent;
        picker.add(new Option(label, String(id), false, true));
        picker.dispatchEvent(new Event('change', {bubbles:true}));
        confirmation.hidden = false;
        bookingButton.setAttribute('aria-describedby', confirmation.id);
        closeDialog();
    });
 }
 dialog.addEventListener('cancel',event=>{event.preventDefault();askClose();});
 dialog.addEventListener('studio:request-close',event=>{event.preventDefault();askClose();});
 dialog.querySelectorAll('[data-intake-close]').forEach(button=>button.addEventListener('click',askClose));
 dialog.querySelector('[data-intake-keep]').addEventListener('click',()=>{discard.hidden=true;dialog.classList.remove('is-confirming');lastFocused?.focus();});
 dialog.querySelector('[data-intake-discard]').addEventListener('click',()=>{reset();closeDialog();});
 dialog.querySelector('[data-intake-another]').addEventListener('click',()=>{reset();focusFirst();dialog.dispatchEvent(new Event('studio:create-open'));});

 window.addEventListener('beforeunload',event=>{if(busy||uncertain||(dialog.open&&!form.hidden&&snapshot()!==original)){event.preventDefault();event.returnValue='';}});
 form.addEventListener('submit',async event=>{
  if(event.defaultPrevented)return;event.preventDefault();if(busy||uncertain||denied)return;
  if(!form.reportValidity())return;
  const data=new FormData(form);if(event.submitter?.name)data.set(event.submitter.name,event.submitter.value);
  const name=document.querySelector('meta[name=csrf-name]')?.content,token=document.querySelector('meta[name=csrf-token]')?.content;if(name&&token)data.set(name,token);
  busy=true;clearFeedback();if(!patient)syncReconcileDate(String(data.get('appointment_date')??'').trim());dialog.querySelectorAll('[data-intake-close]').forEach(button=>button.setAttribute('aria-disabled','true'));dialog.setAttribute('aria-busy','true');lockFields();
  const savedName=patient?[data.get('first_name'),data.get('last_name')].filter(Boolean).join(' '):[data.get('appointment_date'),data.get('appointment_time')].filter(Boolean).join(' ');
  try{
   const response=await fetch(form.action,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',Accept:'application/json'},signal:AbortSignal.timeout(20000)});
   if(!response.headers.get('content-type')?.includes('application/json'))throw new Error('unconfirmed');
   const payload=await response.json();if(!response.ok&&payload.success===true)throw new Error('unconfirmed');
   if(typeof payload.csrf_token==='string'&&name){document.querySelectorAll('input[type=hidden]').forEach(input=>{if(input.name===name)input.value=payload.csrf_token;});const meta=document.querySelector('meta[name=csrf-token]');if(meta)meta.content=payload.csrf_token;}
   if([401,403].includes(response.status)){denied=true;unresolved();return;}
   if(payload.uncertain===true)throw new Error('unconfirmed');
   if(payload.success!==true){
    // Patient store returns db_errors only after confirming rollback.
    let errors=payload.errors;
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
      const node=disabled.find(([input,locked])=>!locked&&(input.name===key||input.id===key))?.[0];
      if(node?.id){
       const link=document.createElement('a');
       link.href='#'+node.id;
       link.textContent=message;
       if(window.StudioControls?.bindFieldError)fieldErrors.push(window.StudioControls.bindFieldError(link,node));
       else link.addEventListener('click',event=>{
        event.preventDefault();
        if(node.closest('#optionalSection'))form.querySelector('#optionalEnabled[aria-expanded="false"]')?.click();
        node.focus();
       });
       li.append(link);
      }else li.textContent=message;
      feedback.querySelector('ul').append(li);
     }
     feedback.hidden=false;feedback.focus();return;
    }
    if(response.status===422&&payload.code!=='EXECUTION_ERROR'&&typeof payload.message==='string'){feedback.querySelector('p').textContent=payload.message;feedback.hidden=false;feedback.focus();return;}
    throw new Error('unconfirmed');
   }
   const id=Number(patient?payload.patient_id:payload.id);if(!Number.isSafeInteger(id)||id<=0)throw new Error('unconfirmed');
   dialog.querySelector('[data-intake-saved-name]').textContent=savedName+' \u00b7 #'+id;
   const record=new URL(dialog.dataset.recordBase.replace(/\/$/,'')+'/'+id,location.origin);record.searchParams.set('return_to',dialog.dataset.returnContext||'patients');dialog.querySelector('[data-intake-record]').href=record.href;
   const book=dialog.querySelector('[data-intake-book]');if(book){const url=new URL(dialog.dataset.bookBase,location.origin);url.searchParams.set('patient_id',String(id));url.searchParams.set('return_to','patient/'+id);book.href=url.href;}
   form.hidden=true;success.hidden=false;success.focus();original=snapshot();document.dispatchEvent(new CustomEvent(patient?'studio:patient-created':'studio:appointment-created',{detail:{id}}));
  }catch(_){uncertain=true;unresolved();}
  finally{busy=false;dialog.querySelectorAll('[data-intake-close]').forEach(button=>button.removeAttribute('aria-disabled'));dialog.removeAttribute('aria-busy');if(!uncertain&&!denied)unlockFields();}
 });
});
})();
