// Browser test for expense payment method wording and dynamic settlement status guidance.
// No database, authentication or financial writes.
async(page, createNoJsContext)=>{
 const results=[],errors=[];
 const p=await page.context().newPage();
 p.on('pageerror',e=>errors.push(e.message));
 const assert=(ok,message)=>{if(!ok)throw Error(message);};
 try{
  for(const locale of ['en','ar'])for(const width of [1366,768,390,320]){
   await p.setViewportSize({width,height:844});
   const r=await p.goto(`http://127.0.0.1:57526/expense-${locale}.html`);
   assert(r.status()===200,`Expense presenter failed for ${locale}/${width}`);
   await p.locator('[data-studio-finance-entry]').waitFor();

   const overflow=await p.evaluate(()=>document.documentElement.scrollWidth-window.innerWidth);
   assert(overflow<=1,`Horizontal overflow ${overflow}px at ${locale}/${width}`);

   const labels=await p.locator('#finance-entry-labels').textContent().then(JSON.parse);
   assert(labels.pendingMethodHelp&&labels.paidMethodHelp&&labels.partialMethodHelp,'Missing method help labels');

   const methodHelp=p.locator('#expensePaymentMethodHelp');
   const methodSelect=p.locator('#paymentMethod');
   assert(await methodSelect.getAttribute('aria-describedby')==='expensePaymentMethodHelp','Payment method missing aria-describedby');
   const status=p.locator('#entry-payment-status');
   const account=p.locator('#expenseLiquidityAccountField');
   const verify=async state=>{
    const paying=state!=='pending';
    assert(await status.inputValue()===state,`Unexpected status at ${locale}/${width}: ${state}`);
    assert(await methodHelp.textContent()===labels[state+'MethodHelp'],`Incorrect ${state} wording at ${locale}/${width}`);
    assert(await methodSelect.isVisible()===paying && await methodHelp.isVisible()===paying,'Unexpected method field visibility');
    assert(await methodSelect.isEnabled()===paying,'Unexpected method availability');
    assert(await methodSelect.evaluate(field=>new FormData(field.form).has(field.name))===paying,'Unexpected submitted method');
    assert(await methodSelect.evaluate(field=>field.required)===paying,'Payment method requirement disagrees with status');
    assert(await account.isVisible()===paying,'Liquidity account visibility disagrees with status');
   };
   await verify('pending');
   await status.selectOption('partial');
   await verify('partial');
   await methodSelect.selectOption('bank_transfer');
   for(const state of ['paid','pending','partial']){
    await status.selectOption(state);
    await verify(state);
    assert(await methodSelect.inputValue()==='bank_transfer','Status help overwrote the chosen payment method');
   }

   // A failed entry restores its method from the scoped retry draft.
   const rPending=await p.goto(`http://127.0.0.1:57526/expense-pending-${locale}.html`);
   assert(rPending.status()===200,`Expense pending presenter failed for ${locale}/${width}`);
   await p.locator('[data-studio-finance-entry]').waitFor();
   await verify('pending');
   assert(await p.locator('[data-native-errors]').isVisible(),'Missing retry errors');
   assert(await methodSelect.inputValue()==='bank_transfer','Retry lost the selected method');

   await status.selectOption('paid');
   await verify('paid');
   assert(await methodSelect.inputValue()==='bank_transfer','Retry method lost when paying');

   results.push({
    locale,
    width,
    initialPendingHelp:true,
    dynamicPendingHelp:true,
    dynamicPartialHelp:true,
    dynamicPaidHelp:true,
    retryRestoresMethod:true,
    zeroOverflow:true
   });
  }
  const noJsContext=await createNoJsContext();
  try{
   const noJs=await noJsContext.newPage();
   for(const locale of ['en','ar']){
    await noJs.goto(`http://127.0.0.1:57526/expense-pending-${locale}.html`);
    const method=noJs.locator('#paymentMethod');
    assert(await method.isVisible() && await method.isEnabled() && await method.getAttribute('required')===null,'No-JS method must remain visible and optional');
    assert(await method.inputValue()==='bank_transfer','No-JS retry method was lost');
    const labels=JSON.parse(await noJs.locator('#finance-entry-labels').textContent());
    assert(await noJs.locator('#expensePaymentMethodHelp').textContent()===labels.pendingMethodHelp,'No-JS initial unpaid wording is incorrect');
    assert(await noJs.locator('#entry-payment-status').inputValue()==='pending','No-JS pending re-entry was lost');
   }
  }finally{await noJsContext.close();}
  assert(errors.length===0,'Expense method wording page errors: '+errors.join('; '));
  return {groups:results.length,results,noJsLocaleCases:2,pageErrors:errors,scope:'Synthetic expense payment method wording and status switching; zero DB or financial mutations.'};
 }finally{await p.close({runBeforeUnload:false});}
}
