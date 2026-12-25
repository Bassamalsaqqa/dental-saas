/* Patient navigation only. Existing panels, canonical history filters and showTab remain authoritative. */
(()=>{'use strict';const root=document.querySelector('.patient-workspace');if(!root)return;const tabs=[...root.querySelectorAll('.tab-button')];if(!tabs.length)return;
const returnBase=root.dataset.patientReturnBase;
const contextInputs=[...document.querySelectorAll('[data-patient-return]')];
const contextLinks=[...root.querySelectorAll('a[href]'),...document.querySelectorAll('[data-patient-context-link]')];
const contextRows=[...root.querySelectorAll('[data-href]')];
function rememberContext(tab){
 if(!/^patient\/[1-9][0-9]*$/.test(returnBase||''))return;
 const ledger = tab === 'finances' && document.getElementById('ledger-pages');
 const content=document.getElementById(tab + '-content');
 const ref = content?.dataset.historyRef || content?.querySelector('[data-history-ref]')?.dataset.historyRef;
 const history = /^[a-f0-9]{32}$/.test(ref || '') ? '&history_ref=' + ref : '';
 const target = ledger?.dataset?.ledgerReturn || returnBase + (tab === 'details' ? '' : '?tab=' + encodeURIComponent(tab) + history);
 for(const input of contextInputs)input.value=target;
 function contextual(value){
  try{const url=new URL(value,location.href);if(url.origin!==location.origin)return value;const previous=url.searchParams.get('return_to');if(previous!==returnBase&&!previous?.startsWith(returnBase+'?tab='))return value;url.searchParams.set('return_to',target);return url.href;}catch(_){return value;}
 }
 for (const link of contextLinks) {
  // Keep in-page targets relative when switching tabs through history.replaceState().
  const href = link.getAttribute('href');
  if (href && !href.startsWith('#') && href.includes('return_to=')) link.href = contextual(href);
 }
 for(const row of contextRows)row.dataset.href=contextual(row.dataset.href);
}
const ledgerKey='patient-ledger:'+document.querySelector('meta[name="studio-context"]')?.content;
root.addEventListener('click',event=>{
 const row=event.target.closest('#finances-content tr[data-href]');
 if(!row || event.ctrlKey || event.metaKey || event.shiftKey)return;
 const links=[...row.querySelectorAll('.patient-table-action')];
 const sort=document.getElementById('ledger-pages')?'':row.closest('table')?.querySelector('.patient-record-sort select')?.value;
 try{sessionStorage.setItem(ledgerKey,JSON.stringify({href:row.dataset.href,sort,index:links.indexOf(event.target.closest('a')),top:window.scrollY}));}catch{}
},true);
window.addEventListener('pageshow',()=>{
 if(new URL(location.href).searchParams.get('tab')!=='finances')return;
 try{
  const saved=JSON.parse(sessionStorage.getItem(ledgerKey));
  if(!saved)return;
  sessionStorage.removeItem(ledgerKey);
  const row=contextRows.find(node=>node.dataset.href===saved.href);
  const chooser=row?.closest('table')?.querySelector('.patient-record-sort select');
  if(chooser && saved.sort && !document.getElementById('ledger-pages') && [...chooser.options].some(o=>o.value===saved.sort)){
   chooser.value=saved.sort;
   chooser.dispatchEvent(new Event('change'));
  }
  const link=row?.querySelectorAll('.patient-table-action')[saved.index]||row?.querySelector('.patient-table-action');
  if(link)requestAnimationFrame(()=>{
   link.focus({preventScroll:true});
   window.scrollTo(0,saved.top);
   link.scrollIntoView({block:'nearest'});
  });
 }catch{}
});
function sync(){
 const active = tabs.find(tab => tab.getAttribute('aria-selected') === 'true') || tabs[0];
 rememberContext(active.dataset.patientTab);
}
root.addEventListener('click', event => {
 const tab = event.target.closest('[data-patient-tab]');
 if (tab) window.showTab?.(tab.dataset.patientTab, event);
 if (event.target.closest('[data-patient-history-apply]')) window.applyHistoryFilters?.();
 if (event.target.closest('[data-patient-history-clear]')) window.clearFilters?.();
});
new MutationObserver(sync).observe(root.querySelector('[role=tablist]'),{subtree:true,attributes:true,attributeFilter:['aria-selected']});sync();
})();
