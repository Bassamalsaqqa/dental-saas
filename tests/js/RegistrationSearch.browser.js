async(page)=>{
 const results=[],errors=[];
 const p=await page.context().newPage();p.on('pageerror',e=>errors.push(e.message));
 p.on('dialog',dialog=>dialog.type()==='beforeunload'?dialog.accept():dialog.dismiss());
 const assert=(ok,message)=>{if(!ok)throw Error(message);};
 const origin='http://127.0.0.1:57526';
 const searchUrl=origin+'/api/search/patients?*',storeUrl=origin+'/patient/store';
 p.on('request',request=>{
  const expected=request.url()===storeUrl?'POST':'GET';
  if(request.method()!==expected)errors.push('Unexpected request method for '+new URL(request.url()).pathname);
 });
 async function load(locale,mode,denied=false){
  const response=await p.goto(`${origin}/registration-search/${locale}/${mode}.html${denied?'?permission=denied':''}`);
  assert(response?.status()===200,`Fixture render failed: ${locale}/${mode}`);
  // Like ReceptionOffline, supply the layout's field-error bindings to the partial.
  if(mode==='dialog')await p.addScriptTag({url:origin+'/assets/js/studio-controls.js'});
 }
 try{
  for(const locale of ['en','ar'])for(const width of [1366,768,390,320])for(const mode of ['page','dialog','fullshell']){
   await p.setViewportSize({width,height:844});
   let writes=0;
   await p.route(storeUrl,route=>{writes++;return route.abort();});
   await p.route(searchUrl,route=>{
    const query=new URL(route.request().url()).searchParams.get('q');
    const match={id:901,text:'Synthetic Existing Patient (0599000000)'};
    return route.fulfill({json:{results:['0599000000','Synthetic'].includes(query)?[match]:[]}});
   });
   await load(locale,mode);
   if(mode==='dialog')await p.locator('[data-patient-create-open]').click();
   const form=p.locator('[data-patient-create-form]');
   const phone=form.locator('#phone'),shared=form.locator('#confirm_shared_phone');
   if(mode==='dialog')assert(await phone.evaluate(n=>n===document.activeElement),'Intake did not focus phone first');
   await phone.fill('0599000000');
   await form.locator('[name=first_name]').fill('Draft name');
   await form.locator('#date_of_birth').fill('1990-01-01');
   await shared.waitFor({state:'visible'});
   assert(!await shared.isChecked(),'Shared number was confirmed automatically');
   await shared.check();
   const trigger=form.locator('[data-dialog="search-dialog"]');
   assert(await trigger.isVisible(),'Existing-patient action is not visible');
   assert(await trigger.getAttribute('type')==='button','Search can submit registration');
   await trigger.click();
   const search=p.locator('#search-dialog');await search.waitFor({state:'visible'});
   await p.waitForFunction(()=>document.activeElement===document.querySelector('#patient-search'),{},{timeout:2000});
   await p.locator('#patient-search').fill('Synthetic');
   await p.locator('#search-results a').waitFor();
   assert((await p.locator('#search-results a').getAttribute('href')).endsWith('/patient/901'),'Canonical patient link lost');
   await p.keyboard.press('Escape');await search.waitFor({state:'hidden'});
   assert(await form.locator('[name=first_name]').inputValue()==='Draft name','Search erased entered data');
   assert(await form.locator('#date_of_birth').inputValue()==='1990-01-01','Search erased birth date');
   assert(await phone.inputValue()==='0599000000'&&await shared.isChecked()&&await shared.inputValue()==='0599000000',
    'Search lost confirmation for the entered phone');
   assert(await trigger.evaluate(n=>n===document.activeElement),'Focus did not return to registration');
   if(mode==='dialog')assert(await p.locator('#patient-intake-dialog').evaluate(n=>n.open),'Search closed intake dialog');
   assert(writes===0,'Search attempted patient creation');
   const bounds=await trigger.boundingBox();
   assert(bounds&&bounds.x>=0&&bounds.x+bounds.width<=width+1,`Search action does not fit ${locale}/${width}/${mode}`);
   const fit=await form.evaluate(form=>{
    const r=form.getBoundingClientRect();
    const fields=[...form.querySelectorAll('.registration-basics,.registration-fields>.form-field')].every(n=>{
     const b=n.getBoundingClientRect();
     return b.left>=r.left-1&&b.right<=r.right+1&&n.scrollWidth<=n.clientWidth+1;
    });
    const rect=id=>form.querySelector(id).getBoundingClientRect();
    const grid=rect('.registration-fields'),first=rect('#first_name'),last=rect('#last_name');
    return {fields,paired:Math.abs(first.top-last.top)<1,
     stacked:last.top>=first.bottom&&[first,last].every(b=>Math.abs(b.width-grid.width)<1)};
   });
   assert(fit.fields,`Registration fields clipped ${locale}/${width}/${mode}`);
   if(width===390)assert(fit.paired,`Expected paired names at 390px: ${locale}/${mode}`);
   if(width===320)assert(fit.stacked,`Expected full-width stacked names at 320px: ${locale}/${mode}`);
   assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Document overflow');
   results.push({locale,width,mode,fieldFit:true,existingSearch:true,draftPreserved:true,focusRestored:true,noRegistrationWrite:true});
   await p.unroute(storeUrl);await p.unroute(searchUrl);
  }

  // 1. Search states: empty, loading, error, denied, late response
  for(const locale of ['en','ar']){
   await p.setViewportSize({width:1366,height:844});
   await load(locale,'page');
   const trigger=p.locator('[data-dialog="search-dialog"]');
   const search=p.locator('#search-dialog');
   const searchInput=p.locator('#patient-search');
   const searchStatus=p.locator('[data-search-status]');
   const searchResults=p.locator('#search-results');

   // A. Empty results
   const expectedEmpty=await searchInput.getAttribute('data-empty');
   await p.route(searchUrl,async route=>{
    return route.fulfill({contentType:'application/json',body:JSON.stringify({results:[]})});
   });
   await trigger.click();await search.waitFor({state:'visible'});
   await searchInput.fill('NoMatchPatient');
   await p.waitForFunction((exp)=>document.querySelector('#search-results p')?.textContent?.includes(exp),expectedEmpty);
   const emptyText=await searchResults.locator('p').textContent();
   assert(emptyText===expectedEmpty,'Empty results text mismatch: '+emptyText);
   await p.unroute(searchUrl);

   // B. Error response (500)
   const expectedError=await searchInput.getAttribute('data-error');
   await p.route(searchUrl,route=>route.fulfill({status:500,body:'Server Error'}));
   await searchInput.fill('CauseErrorQuery');
   await p.waitForFunction((exp)=>document.querySelector('[data-search-status]')?.textContent?.includes(exp),expectedError);
   const errorStatus=await searchStatus.textContent();
   assert(errorStatus.includes(expectedError),'Error status mismatch: '+errorStatus);
   await p.unroute(searchUrl);

   // C. Denied response (403)
   const expectedDenied=await searchStatus.getAttribute('data-denied');
   await p.route(searchUrl,route=>route.fulfill({status:403,contentType:'application/json',body:JSON.stringify({error:'Forbidden'})}));
   await searchInput.fill('DeniedPatient');
   await p.waitForFunction((exp)=>document.querySelector('[data-search-status]')?.textContent?.includes(exp),expectedDenied);
   const deniedStatus=await searchStatus.textContent();
   assert(deniedStatus===expectedDenied,'Denied status mismatch: '+deniedStatus);
   await p.unroute(searchUrl);

   // D. Late response after search dialog closed
   let releaseLate;
   const held=new Promise(resolve=>releaseLate=resolve);
   await p.route(searchUrl,async route=>{
    await held;
    await route.fulfill({contentType:'application/json',body:JSON.stringify({results:[{id:999,text:'Late Patient'}]})}).catch(()=>{});
   });
   let beforeLate;
   try{
    await Promise.all([p.waitForRequest(searchUrl),searchInput.fill('LateQuery')]);
    assert(await searchResults.getAttribute('aria-busy')==='true','Search loading state missing');
    beforeLate=await searchResults.textContent();
    await p.keyboard.press('Escape');await search.waitFor({state:'hidden'});
    await p.waitForFunction(()=>!document.querySelector('#search-results').hasAttribute('aria-busy'));
   }finally{releaseLate();await p.unrouteAll({behavior:'wait'});}
   assert(await searchResults.getAttribute('aria-busy')!=='true','Search dialog remained aria-busy after late response');
   assert(await searchResults.textContent()===beforeLate,'Closed search was overwritten by late results');
  }

  // 2. Unsaved forms and discard handling: Full-Page and Dialog
  for(const locale of ['en','ar']){
   // Full-page cancel / keep / discard
   await load(locale,'page');
   const form=p.locator('[data-patient-create-form]');
   await form.locator('[name=first_name]').fill('Unsaved First');
   const cancelBtn=p.locator('[data-form-cancel]');
   await cancelBtn.click();
   const discardDialog=p.locator('#form-discard-dialog');
   assert(await discardDialog.evaluate(d=>d.open),'Full-page discard dialog did not open');
   await discardDialog.locator('[data-discard-stay]').click();
   assert(!(await discardDialog.evaluate(d=>d.open)),'Full-page discard dialog remained open after stay');
   assert(await cancelBtn.evaluate(b=>b===document.activeElement),'Focus did not return to cancel button');
   assert(await form.locator('[name=first_name]').inputValue()==='Unsaved First','Draft lost after stay');
   await p.route(origin+'/patients',route=>route.fulfill({contentType:'text/html',body:'<html><title>Synthetic registry</title><body>Registry</body></html>'}));
   await cancelBtn.click();await discardDialog.locator('[data-discard-confirm]').click();
   await p.waitForURL(origin+'/patients');assert(await p.title()==='Synthetic registry','Discard did not return to registry');
   await p.unroute(origin+'/patients');

   // Dialog intake cancel / keep / discard
   await load(locale,'dialog');
   await p.locator('[data-patient-create-open]').click();
   const intakeDialog=p.locator('#patient-intake-dialog');
   assert(await intakeDialog.evaluate(d=>d.open),'Intake dialog did not open');
   const intakeForm=p.locator('#patient-intake-form');
   await intakeForm.locator('[name=first_name]').fill('Draft In Dialog');
   await intakeDialog.locator('header [data-intake-close]').click();
   const discardSection=intakeDialog.locator('[data-create-discard]');
   assert(!(await discardSection.evaluate(s=>s.hidden)),'Intake discard prompt hidden on dirty close');
   assert(await intakeDialog.locator('[data-intake-keep]').evaluate(b=>b===document.activeElement),'Keep button not focused');
   await intakeDialog.locator('[data-intake-keep]').click();
   assert(await discardSection.evaluate(s=>s.hidden),'Intake discard prompt remained visible after keep');
   assert(await intakeDialog.evaluate(d=>d.open),'Intake dialog closed after keep');
   assert(await intakeForm.locator('[name=first_name]').inputValue()==='Draft In Dialog','Draft lost after keep');
   await intakeDialog.locator('header [data-intake-close]').click();
   await intakeDialog.locator('[data-intake-discard]').click();
   assert(!(await intakeDialog.evaluate(d=>d.open)),'Intake dialog did not close on discard');
  }

  // A rejected save can resume the interrupted phone lookup.
  await p.route(searchUrl,route=>route.fulfill({json:{results:[]}}));
  // 3. Validation errors: preserves fields and focuses error summary with field links
  for(const locale of ['en','ar']){
   await load(locale,'dialog');
   await p.locator('[data-patient-create-open]').click();
   const intakeDialog=p.locator('#patient-intake-dialog');
   const intakeForm=p.locator('#patient-intake-form');
   await intakeForm.locator('[name=first_name]').fill('Al');
   await intakeForm.locator('[name=last_name]').fill('Tester');
   await intakeForm.locator('[name=phone]').fill('0599111222');
   await intakeForm.locator('[name=date_of_birth]').fill('1990-01-01');
   await intakeForm.locator('[name=gender]').selectOption('male');

   await p.route(storeUrl,route=>route.fulfill({
    status:422,
    contentType:'application/json',
    body:JSON.stringify({
     success:false,
     errors:{first_name:'First name must be at least 3 characters',phone:'Phone number format is invalid',email:'Please enter a valid email address'}
    })
   }));

   await intakeDialog.evaluate(()=>{
    window.__intakeSummaryFocused=false;
    document.getElementById('intake-feedback')?.addEventListener('focus',()=>{window.__intakeSummaryFocused=true;},{once:true});
   });
   await intakeForm.locator('[value=save_only]').click();
   const feedback=intakeDialog.locator('[data-create-feedback]');
   await p.waitForFunction(()=>!document.querySelector('[data-create-feedback]').hidden);
   assert(await p.evaluate(()=>window.__intakeSummaryFocused),'Error feedback was not announced via focus');
   assert(JSON.stringify(await feedback.locator('ul li a').evaluateAll(links=>links.map(a=>a.getAttribute('href'))))===JSON.stringify(['#phone','#first_name','#email']),
    'Validation summary links were not ordered by visible registration order');
   assert(await intakeForm.locator('#phone').evaluate(f=>f===document.activeElement),'First invalid visible input (#phone) did not receive focus');
   assert(await intakeForm.locator('[name=first_name]').inputValue()==='Al','Field value lost on validation error');
   assert(await intakeForm.locator('[name=phone]').inputValue()==='0599111222','Phone value lost on validation error');
   assert(await intakeForm.locator('#phone').getAttribute('aria-invalid')==='true','aria-invalid not set on invalid phone');
   assert(await intakeForm.locator('#first_name').getAttribute('aria-invalid')==='true','aria-invalid not set on invalid field');

   const firstNameLink=feedback.locator('a[href="#first_name"]');
   assert(await firstNameLink.isVisible(),'Field error link missing');
   await firstNameLink.click();
   assert(await intakeForm.locator('#first_name').evaluate(f=>f===document.activeElement),'Clicking error link did not focus input');
   await feedback.locator('a[href="#email"]').click();
   assert(await intakeForm.locator('#optionalEnabled').getAttribute('aria-expanded')==='true','Optional disclosure did not expand for email error link');
   assert(await intakeForm.locator('#email').evaluate(f=>f===document.activeElement),'Clicking email error link did not focus #email');
   await p.unroute(storeUrl);

   // Disclosure-only validation error must expand #optionalSection and focus #email.
   await load(locale,'dialog');
   await p.locator('[data-patient-create-open]').click();
   await intakeForm.locator('[name=first_name]').fill('Al');
   await intakeForm.locator('[name=last_name]').fill('Tester');
   await intakeForm.locator('[name=phone]').fill('0599111222');
   await intakeForm.locator('[name=date_of_birth]').fill('1990-01-01');
   await intakeForm.locator('[name=gender]').selectOption('male');
   await p.route(storeUrl,route=>route.fulfill({
    status:422,
    contentType:'application/json',
    body:JSON.stringify({success:false,errors:{email:'Please enter a valid email address'}})
   }));
   await intakeForm.locator('[value=save_only]').click();
   await p.waitForFunction(()=>!document.querySelector('[data-create-feedback]').hidden);
   assert(await intakeForm.locator('#optionalEnabled').getAttribute('aria-expanded')==='true','Disclosure did not open for disclosure-only validation error');
   assert(await intakeForm.locator('#email').evaluate(f=>f===document.activeElement),'Disclosure error did not focus #email');
   await p.unroute(storeUrl);
  }

  // 4. Uncertain submission protection: no automatic retries, fields locked, reconciliation path exposed
  for(const locale of ['en','ar']){
   await load(locale,'dialog');
   await p.locator('[data-patient-create-open]').click();
   const intakeDialog=p.locator('#patient-intake-dialog');
   const intakeForm=p.locator('#patient-intake-form');
   await intakeForm.locator('[name=first_name]').fill('Uncertain');
   await intakeForm.locator('[name=last_name]').fill('Patient');
   await intakeForm.locator('[name=phone]').fill('0599888777');
   await intakeForm.locator('[name=date_of_birth]').fill('1985-05-15');
   await intakeForm.locator('[name=gender]').selectOption('female');

   let releaseWrite,writes=0;
   const heldWrite=new Promise(resolve=>releaseWrite=resolve);
   await p.route(storeUrl,async route=>{writes++;await heldWrite;await route.fulfill({status:500,contentType:'text/html',body:'Synthetic unavailable response'});});

   const submits=intakeForm.locator('button[type=submit]');
   const locked=()=>submits.evaluateAll(buttons=>buttons.length===2&&buttons.every(b=>b.disabled));
   try{
    await Promise.all([p.waitForRequest(storeUrl),intakeForm.locator('[value=save_only]').click()]);
    assert(await locked(),'Pending write allows another submit');
    await p.keyboard.press('Escape');assert(await intakeDialog.evaluate(d=>d.open),'Pending write can be dismissed');
   }finally{releaseWrite();}
   const feedback=intakeDialog.locator('[data-create-feedback]');
   await p.waitForFunction(()=>!document.querySelector('[data-create-feedback]').hidden);

   const reconcileLink=feedback.locator('[data-create-reconcile]');
   assert(!(await reconcileLink.evaluate(l=>l.hidden)),'Reconcile link hidden after uncertain submission');
   assert(await reconcileLink.evaluate(l=>l===document.activeElement),'Reconcile link did not receive focus');
   const reconcileHref=await reconcileLink.getAttribute('href');
   assert(reconcileHref&&reconcileHref.includes('/patients'),'Reconcile link does not navigate to patient registry');

   assert(await locked(),'Submit actions not disabled during uncertain state');
   assert(await intakeForm.locator('[name=first_name]').isDisabled(),'Form fields not locked during uncertain state');

   await intakeDialog.locator('header [data-intake-close]').click();
   assert(await intakeDialog.evaluate(d=>d.open),'Dialog closed during uncertain state');
   assert(await reconcileLink.evaluate(l=>l===document.activeElement),'Close attempt did not refocus reconciliation link');

   await intakeForm.evaluate(form=>{
    form.requestSubmit();
    return new Promise(resolve=>requestAnimationFrame(()=>resolve()));
   });
   assert(writes===1,'Uncertain submission triggered a duplicate POST');
   await p.unroute(storeUrl);
  }

  // 5. Permission denied & edit mode
  for(const locale of ['en','ar'])for(const mode of ['page','dialog','edit']){
   await load(locale,mode,true);
   assert(await p.locator('[data-patient-create-form] #phone').count()===1,'Denied fixture missing form');
   assert(await p.locator('[data-dialog="search-dialog"],[data-phone-search],#confirm_shared_phone').count()===0,'Search action exposed without patient-view permission');
   if(mode==='edit'){
    await load(locale,'edit');
    assert(await p.locator('[data-dialog="search-dialog"]').count()===0,'Registration hint leaked into patient editing');
   }
  }

  assert(errors.length===0,'JavaScript errors: '+errors.join('; '));
  return {groups:results.length,results,permissionAndEditingCases:6,searchStatesTested:5,unsavedCases:4,validationCases:2,pendingAndUncertainCases:2,pageErrors:errors,scope:'Synthetic registration forms and existing search; no DB or live submission.'};
 }finally{await p.close({runBeforeUnload:false});}
}
