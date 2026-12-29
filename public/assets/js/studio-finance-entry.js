/* Native finance form interaction. Canonical calculator owns monetary previews; server owns persistence. */
(()=>{'use strict';
let outdated='';
window.initStudioFinanceEntry=(root=document)=>{
  for (const hints of root.querySelectorAll('[data-expense-funding]')) {
    if (hints.dataset.bound) continue;
    hints.dataset.bound='true';
    const form=hints.closest('form'), method=form.elements.payment_method, account=form.elements.liquidity_account;
    const field=account.closest('#expenseLiquidityAccountField, #settlementLiquidityAccountField');
    const status=form.querySelector('select[name=payment_status]');
    const defaults=JSON.parse(hints.dataset.expenseFunding);
    let manual=Boolean(account.value && account.id!=='settlementLiquidityAccount');
    function syncFunding(){
      const pending=status?.value==='pending';
      field.classList.remove('hidden');
      field.hidden=account.disabled=pending;
      if(pending) manual=false;
      if(!manual) account.value=pending ? '' : defaults[method.value] || '';
      const check=method.value==='check';
      hints.querySelector('[data-check-source]').hidden=!check;
      hints.querySelector('[data-source-warning]').hidden=!account.value || defaults[method.value]===account.value ||
        (check && account.value==='undeposited_checks');
    }
    account.addEventListener('change',()=>{manual=Boolean(account.value);syncFunding();});
    status?.addEventListener('change',syncFunding);
    method.addEventListener('change',syncFunding);
    form.addEventListener('reset',()=>{manual=false;queueMicrotask(syncFunding);});
    syncFunding();
  }
  // WebKit may reveal only the insertion caret when returning to long notes.
  const metadata = root.querySelector('.finance-entry-form[data-prevent-repeat]:not([data-studio-finance-entry])');
  if (metadata && !metadata.dataset.notesBound) {
    metadata.dataset.notesBound = 'true';
    metadata.querySelector('#entry-notes')?.addEventListener('focus', ({target}) => {
      requestAnimationFrame(() => {
        if (document.activeElement === target) target.scrollIntoView({block:'nearest',behavior:'instant'});
      });
    });
  }
  const form=root.querySelector('[data-studio-finance-entry]');
  if(!form||form.dataset.entryBound)return;
  form.dataset.entryBound='true';
  const L=JSON.parse(root.querySelector('#finance-entry-labels').textContent),
    method=form.elements.payment_method,
    status=form.querySelector('select[name=payment_status]'),
    paid=form.elements.amount_paid,
    supplier=form.elements.supplier_id,
    payee=form.elements.counterparty_name,
    category=form.elements.expense_category,
    employee=form.elements.employee_id,
    employeeField=form.querySelector('[data-employee-selection]'),
    payeeLabel=form.querySelector('#expenseCounterpartyLabel'),
    payeeHelp=form.querySelector('#expensePayeeHelp'),
    totalLive=form.querySelector('[data-finance-total]'),
    submitBtn=form.querySelector('button[data-entry-submit]'),
    heading=document.querySelector('.finance-entry-workspace .money-heading h1'),
    methodHelp=form.querySelector('[data-expense-method-help]'),
    paidAmountField=form.querySelector('[data-expense-paid-amount]'),
    paidDate=form.elements.paid_date,
    newBill=Boolean(status && !form.hasAttribute('data-expense-edit'));

  function syncBillPayment() {
    if (!status || paid.readOnly) return;
    const paidNow = status.value !== 'pending';
    method.closest('.form-field').hidden = !paidNow;
    method.disabled = !paidNow;
    if (newBill) {
      paidAmountField.hidden = !paidNow;
      paid.disabled = !paidNow;
    }
    paid.required = paidNow;
    method.required = paidNow;
    paidDate.required = paidNow;
  }

  function isPaidLocked(){
    return !paid||paid.readOnly||paid.disabled;
  }

  // A linked supplier owns the saved name. Keep the manual name for deselection.
  let manualName = payee?.value ?? '';
  if (supplier?.value && manualName === supplier.selectedOptions[0].textContent.trim()) manualName = '';
  let showingSupplier = Boolean(supplier?.value);
  function syncSupplier() {
    if (!supplier || !payee) return;
    if (!showingSupplier) manualName = payee.value;
    showingSupplier = Boolean(supplier.value && !supplier.disabled);
    payee.readOnly = showingSupplier;
    payee.value = payee.readOnly ? supplier.selectedOptions[0].textContent.trim() : manualName;
  }

  function clearPayeeLink(field) {
    if (!field?.value) return;
    field.value = '';
    field.dispatchEvent(new Event('change', {bubbles:true}));
  }
  function syncCategory(event){
    if(!category)return;
    const isSal=category.value==='salaries';
    if(employee){
      // Never carry a linked payee into a different kind of expense.
      // Synchronize the visible picker as well as the submitted select.
      if (event?.target === category) {
        if (isSal) clearPayeeLink(supplier);
        else clearPayeeLink(employee);
      }
      const linked=isSal&&Boolean(employee.value);
      if (linked) clearPayeeLink(supplier);
      employee.disabled=!isSal;
      employeeField.hidden=!isSal;
      payee.disabled=linked;
      const manualField = payee.closest('.form-field');
      if (manualField) manualField.hidden = linked;
      payee.required=!linked;
      if(supplier)supplier.disabled=linked;
    }
    if(payeeLabel)payeeLabel.textContent=isSal?(L.staffPayee||payeeLabel.dataset.labelSalary||payeeLabel.textContent):(L.vendorPayee||payeeLabel.dataset.labelPayee||payeeLabel.textContent);
    if(payee)payee.placeholder=isSal?(L.staffPayeePlaceholder||payee.dataset.placeholderSalary||''):(L.vendorPayeePlaceholder||payee.dataset.placeholderPayee||'');
    if(payeeHelp)payeeHelp.textContent=isSal?(L.staffPayeeHelp||payeeHelp.dataset.helpSalary||''):'';
    syncSupplier();
    if(submitBtn&&!form.hasAttribute('data-settlement-edit')){
      submitBtn.textContent=isSal?(L.salarySubmit||submitBtn.textContent):(L.expenseSubmit||submitBtn.textContent);
    }
    if(heading&&!form.hasAttribute('data-settlement-edit')){
      heading.textContent=isSal?(L.salaryTitle||heading.textContent):(L.expenseTitle||heading.textContent);
    }
  }
  category?.addEventListener('change',syncCategory);
  employee?.addEventListener('change',syncCategory);
  syncCategory();

  function syncPaid(){
    if(newBill||isPaidLocked()||!status)return;
    if(status.value==='paid'&&totalLive){
      paid.value=totalLive.value;
    }else if(status.value==='pending'){
      paid.value='0.00';
    }
  }

  const quantity = form.elements.purchase_quantity;
  const estimate = form.querySelector('[data-unit-preview]');
  function unitPrice() {
    if (!estimate) return;
    const units = Number(quantity.value);
    const cents = Math.round(Number(totalLive.value) * 100);
    estimate.hidden = !(Number.isSafeInteger(units) && units > 0 && cents > 0);
    estimate.querySelector('bdi').textContent = estimate.hidden ? '' :
      (Math.round(cents / units) / 100).toFixed(2) + ' ' + form.dataset.baseCurrency;
  }
  quantity?.addEventListener('input', unitPrice);
  unitPrice();
  form.addEventListener('finance:totalsUpdated',()=>{
    unitPrice();
    if(!newBill&&!isPaidLocked()&&status?.value==='paid'&&totalLive){
      paid.value=totalLive.value;
    }
  });

  // Restored and explicitly selected accounts belong to the operator.
  function syncStatusHelp(){
    if(!methodHelp||!status)return;
    const s=status.value;
    if(s==='pending'){
      methodHelp.textContent=L.pendingMethodHelp||methodHelp.dataset.helpPending||'';
    }else if(s==='partial'){
      methodHelp.textContent=L.partialMethodHelp||methodHelp.dataset.helpPartial||'';
    }else{
      methodHelp.textContent=L.paidMethodHelp||methodHelp.dataset.helpPaid||'';
    }
  }
  status?.addEventListener('change',()=>{syncPaid();syncStatusHelp();syncBillPayment();});
  syncStatusHelp();
  syncBillPayment();

  supplier?.addEventListener('change', syncSupplier);

  const patient=form.elements.patient_id,examination=form.elements.examination_id;
  if(patient && form.querySelector('[data-payment-only]')) {
    const type=form.elements.transaction_type;
    patient.studioNextBookingField=()=>type.value==='payment' ? form.elements.amount_original : !type.value ? type : null;
  }
  const handoff=form.querySelector('[data-receipt-handoff]');
  if(handoff) window.loadReceiptHandoff(handoff);
  if(!patient||!examination)return;
  const query=form.querySelector('[data-exam-search]'),
    find=form.querySelector('[data-exam-find]'),
    feedback=form.querySelector('[data-exam-feedback]'),
    prev=form.querySelector('[data-exam-prev]'),
    next=form.querySelector('[data-exam-next]');
  let page=1,pendingReq=null,version=0;
  function retire(message){
    outdated=message||L.context||document.querySelector('[data-search-status]')?.dataset.denied||L.failed;
    version++;
    pendingReq?.abort();
    for(const control of [query,find,prev,next,examination,submitBtn])if(control)control.disabled=true;
    feedback.textContent=outdated;
    feedback.tabIndex=-1;
    feedback.focus();
  }
  // The drawer submits from outside the form and can remount a fresh copy.
  form.addEventListener('submit',event=>{
    if(outdated){event.preventDefault();retire(outdated);}
  });
  if(outdated)return retire(outdated);
  async function load(){
    if(outdated)return;
    if(!patient.value){feedback.textContent=L.empty;return;}
    // The ledger embeds the deferred drawer scripts before studio.js.
    const context=window.StudioHeaders?.['X-Studio-Context']||document.querySelector('meta[name="studio-context"]')?.content;
    if(!context)return retire();
    pendingReq?.abort();
    pendingReq=new AbortController();
    const id=++version;
    feedback.textContent=L.loading;
    try{
      const url=new URL(examination.dataset.url,location.origin);
      url.searchParams.set('patient_id',patient.value);
      url.searchParams.set('status','all');
      url.searchParams.set('q',query.value);
      url.searchParams.set('limit','5');
      url.searchParams.set('page',String(page));
      const response=await fetch(url,{credentials:'same-origin',signal:pendingReq.signal,redirect:'error',cache:'no-store',
        headers:{...window.StudioHeaders,'X-Studio-Context':context,'X-Requested-With':'XMLHttpRequest',Accept:'application/json'}});
      const data=await response.json();
      if(data?.error?.code==='tenant_context_changed')return retire(data.error.message);
      if(data?.error?.code==='tenant_context_missing')return retire();
      if(id!==version)return;
      if(!response.ok||!Array.isArray(data.results))throw Error();
      const placeholder=examination.options[0].cloneNode(true),current=examination.value?examination.selectedOptions[0].cloneNode(true):null;
      examination.replaceChildren(placeholder);
      if(current)examination.append(current);
      for(const record of data.results){
        if(String(record.id)===current?.value)continue;
        examination.append(new Option(String(record.text),String(record.id)));
      }
      if(current)current.selected=true;
      feedback.textContent=data.results.length?'':L.empty;
      prev.hidden=page===1;
      next.hidden=!data.pagination?.more;
    }catch(e){
      if(e.name!=='AbortError'&&id===version)feedback.textContent=L.failed;
    }
  }
  find?.addEventListener('click',()=>{page=1;load();});
  query?.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();page=1;load();}});
  prev?.addEventListener('click',()=>{page=Math.max(1,page-1);load();});
  next?.addEventListener('click',()=>{page++;load();});
  patient?.addEventListener('change',()=>{
    if(outdated)return;
    pendingReq?.abort();
    version++;
    page=1;
    examination.replaceChildren(examination.options[0].cloneNode(true));
    if(query)query.value='';
    if(feedback)feedback.textContent='';
    if(prev)prev.hidden=true;
    if(next)next.hidden=true;
  });
};
window.initStudioFinanceEntry();
})();
