/* Native forms retain canonical POST/redirect contracts. The component owns only focus, dirty state and mounting. */
(()=>{'use strict';
const routes={'/inventory/create':'inventory-create-dialog','/users/create':'users-create-dialog','/prescription/create':'prescription-create-dialog','/treatment/create':'treatment-create-dialog','/examination/create':'examination-create-dialog','/finance/create':'finance-create-dialog','/finance/expenses/create':'finance-create-dialog','/roles/create':'role-create-dialog','/controlplane/roles/create':'role-create-dialog','/controlplane/plans/create':'platform-plan-create-dialog','/controlplane/invoices/create':'platform-invoice-create-dialog'};
const transactionTypes=['invoice','payment','refund','adjustment'];
document.querySelectorAll('[data-native-create-dialog]').forEach(dialog=>{
 if(dialog.dataset.createBound)return;dialog.dataset.createBound='true';
 const discard=dialog.querySelector('[data-native-discard]'),body=dialog.querySelector('[data-native-body]'),cached=new Map(),bound=new WeakSet();
 const fullpageEl=dialog.querySelector('[data-native-fullpage]');
 let form=dialog.querySelector('form'),original='',opener=null,submitting=false,lastFocus=null,mode=null;const pendingLabels=new Map();
 function pending(active){dialog.querySelectorAll('[data-native-close],[data-form-cancel]').forEach(node=>{if(active)node.setAttribute('aria-disabled','true');else node.removeAttribute('aria-disabled');});dialog.toggleAttribute('aria-busy',active);if(active)dialog.setAttribute('aria-busy','true');else dialog.removeAttribute('aria-busy');form?.toggleAttribute('aria-busy',active);if(active)form?.setAttribute('aria-busy','true');for(const button of Array.from(form?.elements||[]).filter(e=>e.type==='submit')){if(active){pendingLabels.set(button,[...button.childNodes]);button.setAttribute('aria-disabled','true');button.textContent=dialog.dataset.pending;}else{const nodes=pendingLabels.get(button);if(nodes)button.replaceChildren(...nodes);button.removeAttribute('aria-disabled');}}if(!active)pendingLabels.clear();}
 const snapshot=()=>form?JSON.stringify(Array.from(form.elements).filter(e=>e.name&&!['submit','button'].includes(e.type)&&e.name!==document.querySelector('meta[name=csrf-name]')?.content&&!['source_modal','return_to','csrf_test_name'].includes(e.name)).map(e=>[e.name,['checkbox','radio'].includes(e.type)?e.checked:e.value])):'';
 function bind(){if(!form||bound.has(form))return;bound.add(form);form.addEventListener('submit',e=>{if(e.defaultPrevented)return;if(submitting){e.preventDefault();return;}submitting=true;queueMicrotask(()=>{if(e.defaultPrevented)submitting=false;else pending(true);});});}
 function syncChrome(){
  if(!form)return;
  const cat=form.elements.namedItem('expense_category');
  const isSalary=mode==='expense'&&cat?.value==='salaries';
  const titleEl=dialog.querySelector('[data-native-title]'),
        submitEl=dialog.querySelector('[data-native-submit]');
  if(titleEl){
   titleEl.textContent=isSalary?(dialog.dataset.salaryTitle||dialog.dataset.expenseTitle):(mode==='expense'?dialog.dataset.expenseTitle:dialog.dataset.transactionTitle);
  }
  if(submitEl){
   submitEl.textContent=isSalary?(dialog.dataset.salarySubmit||dialog.dataset.expenseSubmit):(mode==='expense'?dialog.dataset.expenseSubmit:dialog.dataset.transactionSubmit);
  }
  if(fullpageEl){
   let dest=dialog.dataset.fullPage;
   if(mode==='expense'){
    const destination=new URL(dialog.dataset.expenseFullPage||dialog.dataset.fullPage,location.href);
    const currentCat=cat&&Array.from(cat.options).some(option=>option.value===cat.value)?cat.value:'';
    if(currentCat)destination.searchParams.set('category',currentCat);
    else destination.searchParams.delete('category');
    if(!destination.searchParams.get('return_to'))destination.searchParams.set('return_to','finance');
    dest=destination.href;
   }else if(mode==='transaction'){
    // Keep the patient_id synchronized by the form when the type changes.
    const destination=new URL(fullpageEl.href),type=form.elements.namedItem('transaction_type')?.value;
    if(transactionTypes.includes(type))destination.searchParams.set('transaction_type',type);
    else destination.searchParams.delete('transaction_type');
    dest=destination.href;
   }
   fullpageEl.href=dest;
  }
 }
 function mount(trigger){
  if(!body)return;
  const url=trigger?new URL(trigger.href,location.href):null;mode=url?(url.pathname.endsWith('/expenses/create')?'expense':'transaction'):(dialog.dataset.reopenMode||'transaction');
  let content=cached.get(mode);
  if(!content){
   content=document.createElement('div');content.className='studio-native-content';content.append(dialog.querySelector('template[data-native-template="'+mode+'"]').content.cloneNode(true));content.querySelector('#form-discard-dialog')?.remove();cached.set(mode,content);
  }
  body.replaceChildren(content);form=content.querySelector('form');form.id='finance-create-form';form.removeAttribute('data-unsaved-form');
  let marker=form.elements.namedItem('source_modal');if(!marker){marker=document.createElement('input');marker.type='hidden';marker.name='source_modal';form.append(marker);}
  // A redirected clinical invoice must still require a selection after remount.
  if(mode!=='transaction'||marker.value!=='studio_finance_transaction_reselect')marker.value='studio_finance_'+mode;
  const csrfName=document.querySelector('meta[name=csrf-name]')?.content,csrfToken=document.querySelector('meta[name=csrf-token]')?.content;if(csrfName)form.querySelectorAll('input[type=hidden]').forEach(e=>{if(e.name===csrfName)e.value=csrfToken;});
  // Start each transaction with the dialog's canonical route and return target.
  if(mode==='transaction'&&fullpageEl)fullpageEl.href=dialog.dataset.fullPage;
  window.initFinanceCalculators?.(content);window.initStudioPatientPickers?.(content);window.initStudioFinanceEntry?.(content);window.initStudioProviderAllocations?.(content);
  const preset=url?.searchParams.get('transaction_type'),type=form.elements.namedItem('transaction_type');if(type&&transactionTypes.includes(preset)){type.value=preset;type.dispatchEvent(new Event('change',{bubbles:true}));}
  type?.addEventListener('change',syncChrome);
  const catSelect=form.elements.namedItem('expense_category');
  if(catSelect){
   catSelect.addEventListener('change',syncChrome);
   const presetCat=url?.searchParams.get('category');
   if(dialog.dataset.openOnLoad!=='true'&&presetCat&&!catSelect.value){
    if(Array.from(catSelect.options).some(o=>o.value===presetCat)){
     catSelect.value=presetCat;
     catSelect.dispatchEvent(new Event('change',{bubbles:true}));
    }
   }
  }
  syncChrome();
  bind();original=snapshot();setTimeout(()=>{original=snapshot();},0);
 }
 function close(){if(submitting)return;if(!discard.hidden){discard.hidden=true;dialog.classList.remove('is-confirming');lastFocus?.focus();return;}if(dialog.dataset.openOnLoad!=='true'&&snapshot()===original){dialog.close();return;}lastFocus=document.activeElement;discard.hidden=false;dialog.classList.add('is-confirming');discard.querySelector('[data-native-keep]').focus();}
 function open(trigger){if(dialog.open)return;opener=trigger||document.activeElement;const parent=trigger?.closest('dialog');if(parent?.open)parent.close();mount(trigger);dialog.showModal();const isSal=mode==='expense'&&form?.elements.namedItem('expense_category')?.value==='salaries';(dialog.querySelector('[data-native-errors]')||(isSal?form?.elements.namedItem('counterparty_name'):null)||form?.querySelector('input:not([type=hidden]),select,textarea'))?.focus();}
 bind();original=snapshot();
 document.addEventListener('click',e=>{const a=e.target.closest('a[href]');if(!a||a.closest('dialog')===dialog||e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;const url=new URL(a.href,location.href);if(url.origin!==location.origin||(a.dataset.nativeCreate||routes[url.pathname])!==dialog.id)return;
  if (dialog.id === 'users-create-dialog' && url.searchParams.has('from')) return;
  e.preventDefault();open(a);});
 dialog.addEventListener('click',e=>{if(e.target.closest('[data-native-close],[data-form-cancel]')){e.preventDefault();close();}});
 dialog.addEventListener('studio:request-close',e=>{e.preventDefault();close();});dialog.addEventListener('cancel',e=>{e.preventDefault();close();});
 dialog.querySelector('[data-native-keep]').addEventListener('click',()=>{discard.hidden=true;dialog.classList.remove('is-confirming');lastFocus?.focus();});
 dialog.querySelector('[data-native-confirm-discard]').addEventListener('click',()=>{
  const clearServerDraft=dialog.dataset.openOnLoad==='true';
  form?.reset();
  cached.clear();
  if(body)body.replaceChildren();
  original=snapshot();
  discard.hidden=true;
  dialog.classList.remove('is-confirming');
  dialog.close();
  if(clearServerDraft){
   const registry=new URL(location.href);
   registry.searchParams.delete('retry');
   location.replace(registry.href);
  }
 });
 dialog.addEventListener('close',()=>{
  if(dialog.open)return;
  if(body)body.replaceChildren();
  cached.clear();
  opener?.isConnected&&opener.focus();
 });
 window.addEventListener('beforeunload',e=>{if(dialog.open&&!submitting&&snapshot()!==original){e.preventDefault();e.returnValue='';}});
 window.addEventListener('pageshow',()=>{submitting=false;pending(false);});
 if(dialog.dataset.openOnLoad==='true')open(null);
});})();
