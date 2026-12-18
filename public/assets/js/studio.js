/* One-page design proof. Existing session endpoints remain authoritative. */
(() => {
'use strict';
const app=document.getElementById('application'),workspace=document.getElementById('studio-workspace'),nav=document.getElementById('studio-nav');
let navOpener=null;
const $=(s,root=document)=>root.querySelector(s);
const $$=(s,root=document)=>Array.from(root.querySelectorAll(s));
const focusable=root=>Array.from(root.querySelectorAll('a[href],button,input,select,textarea,summary,[tabindex]')).filter(e=>e.tabIndex>=0&&!e.matches(':disabled')&&!e.closest('[inert]')&&e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden');
function closeNav(){app.classList.remove('nav-open');workspace.inert=false;document.body.style.overflow='';$('[data-nav-open]').setAttribute('aria-expanded','false');if(navOpener)navOpener.focus();}
$('[data-nav-open]')?.addEventListener('click',e=>{navOpener=e.currentTarget;app.classList.add('nav-open');workspace.inert=true;document.body.style.overflow='hidden';e.currentTarget.setAttribute('aria-expanded','true');$('[data-nav-close]',nav).focus();});
$$('[data-nav-close]').forEach(b=>b.addEventListener('click',closeNav));
nav.addEventListener('keydown',e=>{if(!app.classList.contains('nav-open'))return;if(e.key==='Escape'){e.preventDefault();closeNav();}if(e.key==='Tab'){const all=focusable(nav),first=all[0],last=all.at(-1);if(e.shiftKey&&document.activeElement===first){e.preventDefault();last.focus();}else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus();}}});
window.addEventListener('resize',()=>{if(innerWidth>800&&app.classList.contains('nav-open'))closeNav();positionPopovers();});
// Preserve only menu scroll position, never patient/session identity or protected records.
const navList=nav.querySelector('.nav-groups'),navScrollKey=nav.classList.contains('platform-navigation')?'studio-nav-scroll-platform':'studio-nav-scroll-clinic';
if(navList){try{const saved=Number(sessionStorage.getItem(navScrollKey));if(Number.isFinite(saved))navList.scrollTop=navList.scrollHeight<=navList.clientHeight?0:saved;}catch{}navList.addEventListener('scroll',()=>{try{sessionStorage.setItem(navScrollKey,String(Math.round(navList.scrollTop)));}catch{}},{passive:true});const active=navList.querySelector('[aria-current=page]');if(active){const r=active.getBoundingClientRect(),v=navList.getBoundingClientRect();if(r.top<v.top)navList.scrollTop-=v.top-r.top;else if(r.bottom>v.bottom)navList.scrollTop+=r.bottom-v.bottom;}}
const dialogOpeners=new WeakMap();
function requestDialogClose(dialog){if(dialog.dispatchEvent(new Event('studio:request-close',{cancelable:true})))dialog.close();}
function openDialog(id,trigger){const d=document.getElementById(id);if(!d||d.open)return;if(app.classList.contains('nav-open'))closeNav();dialogOpeners.set(d,trigger||document.activeElement);d.showModal();if(id==='search-dialog'){const field=$('#patient-search');field?.focus();field?.dispatchEvent(new Event('input'));}}
{
const bindDoctorControls = root => root.querySelectorAll('[data-dialog]').forEach(b=>b.addEventListener('click',()=>openDialog(b.dataset.dialog,b)));
bindDoctorControls(document);
document.addEventListener('studio:doctor-panel', event => bindDoctorControls(event.target));
}

const boundDialogs = new WeakSet();
function bindDialog(d) {
    if (boundDialogs.has(d)) return;
    boundDialogs.add(d);
    $$('[data-close]',d).forEach(button=>button.addEventListener('click',()=>requestDialogClose(d)));d.addEventListener('click',e=>{if(e.target===d){const r=d.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)requestDialogClose(d);}});d.addEventListener('close',()=>{const opener=dialogOpeners.get(d);if(opener?.isConnected)opener.focus();});d.addEventListener('keydown',e=>{if(e.key!=='Tab')return;const all=focusable(d);if(!all.length)return;const first=all[0],last=all.at(-1);if(e.shiftKey&&(document.activeElement===first||document.activeElement===d)){e.preventDefault();last.focus();}else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus();}});
}
$$('dialog').forEach(bindDialog);
document.addEventListener('studio:dialog-mounted', event => bindDialog(event.target));
document.addEventListener('keydown',e=>{if(e.defaultPrevented)return;if(e.key==='Escape'){const d=document.activeElement?.closest('dialog[open]')||$$('dialog[open]').at(-1);if(d){e.preventDefault();requestDialogClose(d);return;}}if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'&&$('[data-dialog="search-dialog"]')){e.preventDefault();openDialog('search-dialog',$('[data-dialog="search-dialog"]'));}});
const popoverAnchors=new Map();
$$('[popovertarget]').forEach(trigger => {
  const panel = document.getElementById(trigger.getAttribute('popovertarget'));
  // Studio controls position both initial and dynamically inserted row menus.
  if (!panel || panel.matches('.workspace-action-menu > nav')) return;
  popoverAnchors.set(panel, trigger);
  panel.addEventListener('beforetoggle', event => {
    if (event.newState !== 'open') return;
    positionPopover(panel, trigger);
    if (panel.id === 'notification-menu') loadNotifications();
  });
});
function positionPopover(p,trigger){const r=trigger.getBoundingClientRect();const rtl=document.documentElement.dir==='rtl';const w=p.id==='notification-menu'?350:(p.classList.contains('account-popover')?240:Math.max(210,p.id==='clinic-menu'?230:210));p.style.width=Math.min(w,innerWidth-24)+'px';p.style.top=Math.min(r.bottom+10,innerHeight-200)+'px';p.style.left=Math.max(12,Math.min(rtl?r.left:r.right-w,innerWidth-w-12))+'px';}
function positionPopovers() {popoverAnchors.forEach((trigger,p)=>{if(p.matches(':popover-open'))positionPopover(p,trigger);});}
window.addEventListener('scroll',positionPopovers,{passive:true});
const tabs=$$('[data-tab]');
function selectTab(tab,focus=false){tabs.forEach(b=>{const active=b===tab;b.setAttribute('aria-selected',String(active));b.tabIndex=active?0:-1;const p=document.getElementById('panel-'+b.dataset.tab);if(p)p.hidden=!active;});if(focus)tab.focus();if(typeof window.StudioFilterVisits==='function'){window.StudioFilterVisits();}else{filterVisits();}}
tabs.forEach((tab,i)=>{tab.tabIndex=tab.getAttribute('aria-selected')==='true'?0:-1;tab.addEventListener('click',()=>selectTab(tab));tab.addEventListener('keydown',e=>{if(['ArrowLeft','ArrowRight','Home','End'].includes(e.key)){e.preventDefault();const delta=(document.documentElement.dir==='rtl'?-1:1)*(e.key==='ArrowRight'?1:-1);selectTab(tabs[e.key==='Home'?0:e.key==='End'?tabs.length-1:(i+delta+tabs.length)%tabs.length],true);}});});
function filterVisits(overrideVal){const filter=$('#visit-filter');const value=overrideVal||document.querySelector('.visit-filters-bar .filter-btn.active')?.dataset.filter||filter?.value||'all';if(filter&&filter.value!==value)filter.value=value;const waitingStages=['arrived','ready'];$$('[role=tabpanel]').forEach(panel=>{const rows=$$('.visit-entry',panel);let visibleCount=0;rows.forEach(row=>{const st=row.dataset.stage||'';let show=true;if(value==='all')show=true;else if(value==='waiting')show=waitingStages.includes(st);else if(value==='in_chair')show=(st==='in_chair');else if(value==='other')show=(!waitingStages.includes(st)&&st!=='in_chair');else show=(st===value);row.hidden=!show;if(show)visibleCount++;});const empty=$('.filter-empty',panel);if(empty)empty.hidden=(visibleCount>0);});}
$('#visit-filter')?.addEventListener('change',()=>filterVisits());
// Session search returns a single "name (phone)" label. Isolate the final phone only.
function appendPatientLabel(container, label, noPhone) {
  const parts = label.match(/^(.*) \((No Phone|[+0-9٠-٩۰-۹() .-]*)\)$/u);
  container.dir = 'auto';
  if (!parts) { container.textContent = label; return; }
  const phone = document.createElement('bdi');
  const missing = !parts[2].trim() || parts[2] === 'No Phone';
  phone.dir = missing ? 'auto' : 'ltr';
  phone.textContent = missing && noPhone ? noPhone : parts[2];
  container.append(parts[1] + ' (', phone, ')');
}
let searchTimer,searchAbort,searchVersion=0,searchStop=()=>{};const searchStatus=document.querySelector('[data-search-status]');
const input=$('#patient-search'),results=$('#search-results');
function message(container,text){container.replaceChildren();const p=document.createElement('p');p.textContent=text;container.append(p);}
input?.addEventListener('input',()=>{clearTimeout(searchTimer);searchAbort?.abort();searchStop();const version=++searchVersion;const q=input.value.trim();searchStatus.textContent=searchStatus.dataset.loading+(results.querySelector('a')?' '+searchStatus.dataset.previous:'');results.setAttribute('aria-busy','true');searchTimer=setTimeout(async()=>{searchAbort=new AbortController();const controller=searchAbort,expiry=setTimeout(()=>controller.abort(),12000);searchStop=window.StudioLoading.begin(results,{initial:!results.querySelector('a'),columns:2,rows:3});try{const url=new URL(input.dataset.url,location.origin);url.searchParams.set('q',q);url.searchParams.set('limit','8');const response=await fetch(url,{signal:searchAbort.signal,headers:{'X-Requested-With':'XMLHttpRequest'},credentials:'same-origin'});if([401,403].includes(response.status)||response.redirected)throw new Error('denied');if(!response.ok)throw new Error('Search failed');const data=JSON.parse((await response.text()).replace(/^\uFEFF/,''));if(version!==searchVersion)return;const rows=Array.isArray(data.results)?data.results:[];searchStop();searchStatus.textContent=searchStatus.dataset.ready;results.replaceChildren();if(!rows.length)message(results,input.dataset.empty);rows.forEach(row=>{if(!/^\d+$/.test(String(row.id)))return;const a=document.createElement('a');a.className='command-result';a.href=input.dataset.recordBase.replace(/\/$/,'')+'/'+row.id;const symbol=document.createElement('span');symbol.className='patient-avatar avatar-tone-1';symbol.textContent=String(row.text||'').slice(0,1);const text=document.createElement('span');appendPatientLabel(text, String(row.text || ''), input.dataset.noPhone);if (row.patient_code) {
  const code = document.createElement('bdi');
  code.dir = 'ltr';
  code.textContent = row.patient_code;
  text.append(' · ', code);
}
a.append(symbol,text);results.append(a);});}catch(e){if(version===searchVersion){if(e.message==='denied')message(results,searchStatus.dataset.denied);searchStatus.textContent=e.message==='denied'?searchStatus.dataset.denied:input.dataset.error+(results.querySelector('a')?' '+searchStatus.dataset.previous:'');}}finally{clearTimeout(expiry);if(version===searchVersion){searchStop();results.setAttribute('aria-busy','false');}}},300);});
input?.addEventListener('keydown',e=>{if(e.key==='ArrowDown'){const first=$('a',results);if(first){e.preventDefault();first.focus();}}});
$('#search-dialog')?.addEventListener('close',()=>{clearTimeout(searchTimer);searchAbort?.abort();searchVersion++;searchStop();searchStatus.textContent='';results.removeAttribute('aria-busy');});
let notificationPending=false,notificationLoaded=false;
async function loadNotifications(){if(notificationPending||notificationLoaded)return;const panel=$('#notification-menu'),content=$('.notification-content',panel),retry=$('.notification-retry',panel);notificationPending=true;const stop=window.StudioLoading.begin(content,{initial:!notificationLoaded,columns:2,rows:3});content.setAttribute('aria-busy','true');retry.hidden=true;try{const response=await fetch(panel.dataset.url,{signal:AbortSignal.timeout(12000),headers:{'X-Requested-With':'XMLHttpRequest'},credentials:'same-origin'});if(!response.ok)throw new Error('Unavailable');const data=JSON.parse((await response.text()).replace(/^\uFEFF/,''));if(!data.success)throw new Error('Unavailable');content.replaceChildren();const rows=Array.isArray(data.notifications)?data.notifications:[];if(!rows.length){const title=document.createElement('strong');title.textContent=content.dataset.empty;const help=document.createElement('p');help.textContent=content.dataset.help;content.append(title,help);}else rows.forEach(row=>{const item=document.createElement('article');item.className='notification-item';const title=document.createElement('strong'),body=document.createElement('p');title.textContent=row.title||'';body.textContent=row.message||'';item.append(title,body);content.append(item);});notificationLoaded=true;}catch(e){message(content,content.dataset.error);retry.hidden=false;}finally{stop();notificationPending=false;content.removeAttribute('aria-busy');}}
$('.notification-retry')?.addEventListener('click',loadNotifications);
})();