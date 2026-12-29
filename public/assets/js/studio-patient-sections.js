/* Patient navigation only. Existing panels, canonical history filters and showTab remain authoritative. */
(()=>{'use strict';const root=document.querySelector('.patient-workspace');if(!root)return;const tabs=[...root.querySelectorAll('.tab-button')];if(!tabs.length)return;
// Derive the compact menu from exactly the tabs this record permits.
const section = root.querySelector('#patient-section');
if (section) {
 for (const tab of tabs) {
  section.add(new Option(tab.textContent.trim().replace(/\s+/g, ' '), tab.dataset.patientTab));
 }
 section.addEventListener('change', event => window.showTab(section.value, event));
 const shortcuts = document.createElement('div');
 shortcuts.className = 'patient-shortcuts';
 for (const tab of tabs) {
  const name = tab.dataset.patientTab;
  if (!['examinations', 'appointments', 'finances'].includes(name)) continue;
  const button = document.createElement('button');
  button.type = 'button';
  button.dataset.patientTab = name;
  button.className = 'button secondary';
  button.textContent = tab.textContent.trim().replace(/\s+/g, ' ');
  shortcuts.append(button);
 }
 section.parentElement.before(shortcuts);
 section.parentElement.hidden = false;
}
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
 const directory = root.dataset.directoryRef;
 const editTarget = /^[a-f0-9]{32}$/.test(directory || '')
  ? target + (target.includes('?') ? '&' : '?') + 'list_ref=' + directory : target;
 for(const input of contextInputs)input.value=input.hasAttribute('data-profile-edit') ? editTarget : target;
 function contextual(value, editing = false){
  try {
   const url = new URL(value, location.href);
   if (url.origin !== location.origin) return value;
   const previous = url.searchParams.get('return_to');
   if (previous !== returnBase && !previous?.startsWith(returnBase+'?tab=')
    && !(editing && previous === returnBase+'?list_ref='+directory)) return value;
   url.searchParams.set('return_to', editing ? editTarget : target);
   return url.href;
  } catch { return value; }
 }
 for (const link of contextLinks) {
  // Keep in-page targets relative when switching tabs through history.replaceState().
  const href = link.getAttribute('href');
  if (href && !href.startsWith('#') && href.includes('return_to=')) link.href = contextual(href, link.hasAttribute('data-profile-edit'));
 }
 for(const row of contextRows)row.dataset.href=contextual(row.dataset.href);
}
const marker = document.querySelector('meta[name="studio-context"]');
const ledgerKey = 'patient-ledger:' + marker?.content;
const financePanel = document.getElementById('finances-content');
const pager = document.getElementById('ledger-pages');
const draft = financePanel?.dataset.ledgerDraft ? JSON.parse(financePanel.dataset.ledgerDraft) : null;
const pendingNotice = document.getElementById('ledger-pending');
const applied = financePanel ? historyFilters(true) : null;
const sameFilters = (a,b) => a.q === b.q && a.start === b.start && a.end === b.end;
function showPending() {
 if (pendingNotice) pendingNotice.hidden = !(pager || draft) || sameFilters(historyFilters(), applied);
}
if (draft) {
 // Leave defaultValue as the applied selection. Restored dates use the clinic's display format.
 document.getElementById('historySearch').value = draft.q;
 for (const [id,date] of [['startDate',draft.start],['endDate',draft.end]]) {
  document.getElementById(id).value = date && window.formatClinicDateFromIso ? window.formatClinicDateFromIso(date) : date;
 }
 showPending();
}
function savePosition(position) {
 if (!marker?.content) return;
 try { sessionStorage.setItem(ledgerKey, JSON.stringify({...position, top:window.scrollY})); } catch {}
}
function ledgerDocument(row) {
 const url = new URL(row.dataset.href || row.href, location.href);
 return url.origin + url.pathname + url.hash;
}
function rememberLedger(row, action, target) {
 const source = financePanel.dataset.historyRef;
 const ref = target ? new URL(target, location.href).searchParams.get('history_ref') || '' : source;
 if (['credit','collect'].includes(action)) {
  savePosition({patient:returnBase,action,ref,source});
  return;
 }
 if (row?.dataset.removedRow) {
  savePosition({patient:returnBase,row:row.dataset.removedRow,href:ledgerDocument(row),ref,source,action:'removed'});
  return;
 }
 if (!row?.dataset.ledgerRow || !action) return;
 const sort = row.closest('table')?.querySelector('.patient-record-sort select')?.value;
 savePosition({patient:returnBase,row:row.dataset.ledgerRow,href:ledgerDocument(row),ref,source,action,sort});
}

// Only the current departure may navigate. Typing never writes a filter or starts a request.
let departure;
function cancelDeparture() {
 departure?.link.removeAttribute('aria-busy');
 departure = null;
}
window.addEventListener('pagehide', cancelDeparture);
window.navigation?.addEventListener('navigate', cancelDeparture);
for (const type of ['visibilitychange','studio:history-navigation','reset']) {
 document.addEventListener(type, cancelDeparture, true);
}
document.addEventListener('submit', event => {
 if (event.target.method !== 'dialog') cancelDeparture();
}, true);
for (const type of ['input','change']) root.addEventListener(type, () => {
 cancelDeparture();
 showPending();
}, true);
pager?.addEventListener('studio:ledger-sort', event => followLedger(event,pager,event.detail,true));
root.addEventListener('click', event => {
 if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
 const link = event.target.closest('a[href]');
 if (link && link === departure?.link) { event.preventDefault(); return; }
 cancelDeparture();
 if (!link || link.target || link.hasAttribute('download')) return;
 const timeline = link.closest('#timeline-content a.patient-timeline-link');
 if (timeline && /^#(?:receipt-links|(?:receipt|provider-allocation)-\d+)$/.test(timeline.hash)) {
  savePosition({timeline:timeline.href});
  return;
 }
 if (!financePanel || !link.closest('#finances-content')) return;
 return followLedger(event,link,new URL(link.href),!!link.closest('#ledger-pages'));
}, true);
const ledgerBase = returnBase + '?tab=finances';
const ledgerOrigin = path => path === ledgerBase || path?.startsWith(ledgerBase + '&');
function ledgerTarget(previous, reference) {
 // Paged controls are drafts. Keep the applied filter, sort and page on return.
 const pending = pager || draft;
 const target = pending ? previous : ledgerBase;
 return reference ? target + (pending ? '&ledger_draft=' : '&history_ref=') + reference : target;
}
async function filterReference(filters, current) {
 const restored = draft && sameFilters(filters,draft) && new URL(location.href).searchParams.get('ledger_draft');
 if (restored && /^(?:[a-f0-9]{32}|clear)$/.test(restored)) return restored;
 if (!filters.q && !filters.start && !filters.end) return pager || draft ? 'clear' : '';
 if (!marker?.content || marker.content !== window.StudioHeaders?.['X-Studio-Context']) {
  window.StudioDialogs?.notice(marker?.dataset.context || financePanel.dataset.filterFailed);
  return null;
 }
 try {
  const body = new URLSearchParams({q:filters.q, start:filters.start || '', end:filters.end || '', rendered_context:marker.content});
  const {response, result} = await window.StudioCommand.send(financePanel.dataset.historyReference, 'POST', body);
  if (!current()) return null;
  const denied = window.StudioAccessMessage?.(marker, response.status, result);
  if (denied || [401,403].includes(response.status)) {
   window.StudioDialogs?.notice(denied || marker.dataset.forbidden);
   return null;
  }
  if (!response.ok || typeof result?.history_ref !== 'string' || !/^[a-f0-9]{32}$/.test(result.history_ref)) throw Error();
  return result.history_ref;
 } catch {
  if (!current()) return null;
  const proceed = await window.StudioDialogs?.confirm(financePanel.dataset.filterFailed, {
   confirmLabel:financePanel.dataset.filterContinue
  });
  return proceed ? '' : null;
 }
}
function beginDeparture(link, filters, active) {
 cancelDeparture();
 const context = marker?.content;
 const attempt = {link};
 departure = attempt;
 link.setAttribute('aria-busy','true');
 const current = () => departure === attempt && link.isConnected && active() && !financePanel.hidden
  && marker?.content === context && context === window.StudioHeaders?.['X-Studio-Context'] && sameFilters(filters,historyFilters());
 const finish = () => { if (departure === attempt) cancelDeparture(); };
 return {current, finish};
}

// The drawer moves outside the workspace on open. Resolve its return only when
// an invoice is selected, without changing the standalone form's hidden input.
const payment = document.getElementById('patientPaymentDrawerForm');
if (payment && financePanel && /^patient\/[1-9]\d*$/.test(returnBase)) {
 payment.prepareLedgerReturn = (previous, signal) => {
  if (financePanel.hidden || !ledgerOrigin(previous)) return;
  const filters = historyFilters();
  const attempt = beginDeparture(payment, filters, () => !signal.aborted && payment.elements.return_to.value === previous);
  signal.addEventListener('abort', attempt.finish, {once:true});
  const target = sameFilters(filters,applied) ? previous : filterReference(filters,attempt.current)
   .then(reference => reference === null ? null : ledgerTarget(previous,reference));
  return {...attempt, target};
 };
}

async function followLedger(event, link, url, paging) {
 const row = paging ? null : link.closest('tr[data-ledger-row],a[data-removed-row]');
 const previous = url.searchParams.get('return_to');
 if (url.origin !== location.origin || !/^patient\/[1-9]\d*$/.test(returnBase)) return;
 if (paging) {
  if (url.pathname !== new URL(financePanel.dataset.historyUrl,location.href).pathname) return;
 } else if (!ledgerOrigin(previous)) return;
 if (!validHistoryDates()) { event.preventDefault(); return; }
 const action = link.dataset.ledgerAction;
 const filters = historyFilters();
 if (sameFilters(filters,applied)) {
  rememberLedger(row, action);
  return;
 }
 event.preventDefault();
 const attempt = beginDeparture(link, filters, () => link === pager || link.href === url.href);
 try {
  const reference = await filterReference(filters,attempt.current);
  if (reference === null || !attempt.current()) return;
  if (paging) {
   if (reference) url.searchParams.set('ledger_draft',reference);
  } else {
   const target = ledgerTarget(previous,reference);
   url.searchParams.set('return_to',target);
   rememberLedger(row, action, target);
  }
  location.assign(url.href);
 } finally {
  attempt.finish();
 }
}
window.addEventListener('pageshow', event => {
 const tab = new URL(location.href).searchParams.get('tab');
 if (!marker?.content || !['finances','timeline'].includes(tab)) return;
 let saved;
 try {
  saved = JSON.parse(sessionStorage.getItem(ledgerKey));
  sessionStorage.removeItem(ledgerKey);
 } catch { return; }
 if (!saved) return;
 function restore() {
  if (tab === 'finances') {
   if (!pager) window.filterHistory?.();
   showPending();
  }
  const traversal = event.persisted || window.performance?.getEntriesByType('navigation')[0]?.type === 'back_forward';
  const ref = financePanel?.dataset.historyRef;
  const sameLedger = saved.patient === returnBase && (saved.ref === ref || (traversal && saved.source === ref));
  const active = document.activeElement;
  const onNavigation = active === document.body || active === section || active === document.getElementById(tab + '-tab');
  if (tab === 'finances' && sameLedger && ['credit','collect'].includes(saved.action)) {
   const credit = document.getElementById('account-credit');
   const target = document.getElementById('credit-status') || credit?.querySelector('[data-ledger-action="' + saved.action + '"]') || credit;
   if (!target?.getClientRects().length || (!onNavigation && active !== credit && active !== target)) return;
   target.focus({preventScroll:true});
   window.scrollTo({top:saved.top,behavior:'instant'});
   target.scrollIntoView({block:'nearest',behavior:'instant'});
   return;
  }
  const row = tab === 'finances' && sameLedger && saved.row
   ? contextRows.find(node => node.dataset.ledgerRow === saved.row && ledgerDocument(node) === saved.href) : null;
  const chooser = row?.closest('table')?.querySelector('.patient-record-sort select');
  if (chooser && saved.sort && !pager && [...chooser.options].some(o=>o.value===saved.sort)) {
   chooser.value = saved.sort;
   chooser.dispatchEvent(new Event('change'));
  }
  const actions = row ? [...row.querySelectorAll('.patient-table-action')] : [];
  // A cancelled standalone payment moves from its document to the receipt history anchor.
  const removed = tab === 'finances' && sameLedger && saved.row && !row
   ? contextLinks.find(node => node.dataset.removedRow === saved.row
      && ledgerDocument(node) === (saved.row.startsWith('finance-') && saved.action !== 'removed'
       ? saved.href + '#receipt-links' : saved.href)) : null;
  const link = tab === 'timeline'
   ? contextLinks.find(node=>node.matches('#timeline-content a.patient-timeline-link') && node.href===saved.timeline)
   : actions.find(node => node.dataset.ledgerAction === saved.action)
     || actions.find(node => node.dataset.ledgerAction === 'view') || removed;
  if (!link) return;
  if (!onNavigation && active !== link) return;
  if (row && !row.getClientRects().length) return;
  const disclosure = link.closest('details.ledger-payment-actions,details.ledger-removed');
  if (disclosure && !disclosure.hidden && link.style.display !== 'none') disclosure.open = true;
  if (!link.getClientRects().length) return;
  link.focus({preventScroll:true});
  window.scrollTo({top:saved.top,behavior:'instant'});
  link.scrollIntoView({block:'nearest',behavior:'instant'});
 }
 const schedule = () => requestAnimationFrame(restore);
 if (event.persisted && document.body.style.visibility === 'hidden') {
  document.addEventListener('studio:patient-context-verified', schedule, {once:true});
 } else schedule();
});
function sync(){
 const active = tabs.find(tab => tab.getAttribute('aria-selected') === 'true') || tabs[0];
 if (section) section.value = active.dataset.patientTab;
 for (const button of root.querySelectorAll('.patient-shortcuts button')) {
  button.setAttribute('aria-pressed', String(button.dataset.patientTab === active.dataset.patientTab));
 }
 for (const quickPayment of root.querySelectorAll('[data-quick-payment]')) {
  quickPayment.hidden = active.dataset.patientTab === 'finances' && !!financePanel?.querySelector('#account-credit');
 }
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
