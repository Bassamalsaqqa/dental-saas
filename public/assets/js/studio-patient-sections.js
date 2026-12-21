/* Patient navigation only. Existing panels, canonical history filters and showTab remain authoritative. */
(()=>{'use strict';const root=document.querySelector('.patient-workspace');if(!root)return;const tabs=[...root.querySelectorAll('.tab-button')];if(!tabs.length)return;
const returnBase=root.dataset.patientReturnBase;
const contextInputs=[...document.querySelectorAll('[data-patient-return]')];
const contextLinks=[...root.querySelectorAll('a[href]'),...document.querySelectorAll('[data-patient-context-link]')];
const contextRows=[...root.querySelectorAll('[data-href]')];
function rememberContext(tab){
 if(!/^patient\/[1-9][0-9]*$/.test(returnBase||''))return;
 const ledger = tab === 'finances' && document.getElementById('ledger-pages');
 const ref = document.getElementById(tab + '-content')?.querySelector('[data-history-ref]')?.dataset.historyRef;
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
