/* Bounded server-side lists. Existing routes retain authorization and business authority. */
(() => {
'use strict';
const configNode=document.getElementById('directory-config');if(!configNode)return;
const c=JSON.parse(configNode.textContent),L=c.labels;
const $ = selector => document.querySelector(selector);
const search = $('#directory-search');
const size = $('#directory-size');
const sort = $('#directory-sort');
const panel = $('#directory-panel');
const options = $('#directory-options');
const display = $('#directory-display');
const mobile = window.matchMedia('(max-width:750px)');
const cards = $('#directory-mobile-records');
const table = $('#directory-table');
let reference = '';
let restoreFocus = c.focus;
function toggleOptions(open) {
    options.hidden = !mobile.matches;
    display.hidden = mobile.matches && !open;
    options.setAttribute('aria-expanded', String(!display.hidden));
}
options.addEventListener('click', () => toggleOptions(display.hidden));
display.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || !mobile.matches || event.defaultPrevented) return;
    if (display.querySelector(':popover-open')) return;
    event.preventDefault();
    toggleOptions(false);
    options.focus();
});
toggleOptions(false);

const idOf=row=>Number(row.id),nameOf=row=>String(row.name||row.patient_id||'');
const safeId=row=>Number.isSafeInteger(idOf(row))&&idOf(row)>0;
const recordUrl = row => c.recordBase.replace(/\/$/, '') + '/' + idOf(row);
function context(url, row) {
    const link = new URL(url, location.origin);
    const target = reference ? 'patients?list_ref=' + reference + '&row=' + idOf(row) : 'patients';
    link.searchParams.set('return_to', target);
    return link.href;
}
const csrf=()=>({name:$('meta[name=csrf-name]')?.content,header:$('meta[name=csrf-header]')?.content,token:$('meta[name=csrf-token]')?.content});
function updateToken(data){if(typeof data?.csrf_token!=='string')return;const m=$('meta[name=csrf-token]');if(m)m.content=data.csrf_token;const name=csrf().name;if(name)document.querySelectorAll('input').forEach(e=>{if(e.name===name)e.value=data.csrf_token;});}
function error(message){$('#directory-error').textContent=message;$('#directory-error').hidden=false;$('#directory-retry').hidden=false;}
let rows=[],selected=null,opener=null,requestVersion=0,abort=null,page=0,lastPage=null,stopLoading=()=>{};
const actions=$('#directory-actions'),remove=$('#directory-delete');
function link(row, label, url) {
    const a = document.createElement('a');
    a.className = 'button secondary';
    a.textContent = label;
    a.href = context(url, row);
    return a;
}
function addFact(label, value) {
    const pair = document.createElement('div');
    const term = document.createElement('dt');
    const detail = document.createElement('dd');
    term.textContent = label;
    detail.dir = 'auto';
    detail.textContent = String(value ?? '') || '—';
    pair.append(term, detail);
    $('#directory-record-facts').append(pair);
}

function openActions(row, trigger) {
    if (!safeId(row) || remove.open || actions.open) return;
    selected = row;
    opener = trigger;
    $('#directory-record-title').textContent = nameOf(row);
    $('#directory-record-facts').replaceChildren();
    addFact(L.recordId, row.patient_id);
    addFact(L.phone, row.phone);
    addFact(L.email, row.email);
    addFact(L.birth, row.date_of_birth);
    addFact(L.gender, c.genders[row.gender] || row.gender);
    addFact(L.exams, row.examinations);

    const nav = $('#directory-record-actions');
    nav.replaceChildren();
    const id = idOf(row);
    if (c.can.view) nav.append(link(row, L.openRecord, recordUrl(row)));
    if (c.can.edit) nav.append(link(row, L.editRecord, recordUrl(row) + '/edit'));
    if (c.can.book) nav.append(link(row, L.book, c.appBase + 'appointment/create?patient_id=' + id));
    if (c.can.exam) nav.append(link(row, L.examination, c.appBase + 'examination/create?patient_id=' + id));
    if (c.can.treatment) nav.append(link(row, L.treatment, c.appBase + 'treatment/create?patient_id=' + id));
    if (c.can.view) nav.append(link(row, L.chart, c.appBase + 'odontogram/' + id));
    if (c.can.delete) {
        const button = document.createElement('button');
        button.className = 'button destructive';
        button.type = 'button';
        button.textContent = L.delete;
        button.addEventListener('click', () => reviewRemoval(row));
        nav.append(button);
    }
    actions.showModal();
}

const blocked = new Map();
const confirmDelete = $('[data-delete-confirm]');
const deleteError = $('#directory-delete-error');
const refreshList = remove.querySelector('[data-command-review]');
const busy = window.StudioCommand.pending(remove, $('[data-delete-pending]'));
const hasRevision = row => typeof row.removal_revision === 'string' && /^[a-f0-9]{64}$/.test(row.removal_revision);

function showRemovalState(message = '') {
    deleteError.textContent = message;
    deleteError.hidden = !message;
    confirmDelete.disabled = confirmDelete.hidden = !!message;
    refreshList.hidden = !message;
}

function reviewRemoval(row) {
    if (!actions.open || row !== selected) return;
    $('#directory-deleted').hidden = true;
    remove.querySelector('[data-patient-name]').textContent = nameOf(row);
    remove.querySelector('[data-patient-identity]').textContent =
        [row.patient_id || '#' + idOf(row), row.phone].filter(Boolean).join(' · ');
    showRemovalState(blocked.get(idOf(row)) || (hasRevision(row) ? '' : L.deleteFailed));
    actions.close();
    remove.showModal();
}

actions.addEventListener('close', () => {
    if (!remove.open) window.StudioReturnFocus(actions, opener, search);
});
remove.addEventListener('close', () => window.StudioReturnFocus(remove, opener, search));

confirmDelete.addEventListener('click', async () => {
    const row = selected;
    if (!remove.open || confirmDelete.disabled || !row || !safeId(row) || !hasRevision(row)) return;
    confirmDelete.disabled = true;
    busy(true);
    let message = remove.dataset.unknown;
    try {
        const {response, result} = await window.StudioCommand.send(recordUrl(row), 'DELETE', undefined, {
            'X-Record-Revision': row.removal_revision
        });
        if (response.ok && result?.success === true) {
            busy(false);
            remove.close();
            $('#directory-deleted').hidden = false;
            // Prevent stale rows from reopening, even if the list cannot be reloaded.
            lastPage = null;
            load(true);
            loadStats();
            return;
        }
        const denial = window.StudioAccessMessage(remove, response.status, result);
        if (denial) message = denial;
        else if (response.status === 409) {
            if (result?.requires_review === true) message = remove.dataset.stale;
            else if (typeof result?.error === 'string' && result.error) message = remove.dataset.linked;
        }
        else if (response.status === 404) message = remove.dataset.unavailable;
        else if (response.status >= 400 && response.status < 500) message = L.deleteFailed;
    } catch {
        // A lost acknowledgement must never offer a second delete for the same file.
    }
    blocked.set(idOf(row), message);
    busy(false);
    showRemovalState(message);
    deleteError.focus();
});

function quickActions(row) {
 const links=[];
 if(c.can.edit) links.push(link(row,mobile.matches ? L.shortEdit : L.editRecord,recordUrl(row)+'/edit'));
 if(c.can.book) links.push(link(row,L.book,c.appBase+'appointment/create?patient_id='+idOf(row)));
 for (const a of links) {
    a.dataset.studioIcon = a.textContent === L.book ? 'calendar' : 'edit';
    a.setAttribute('aria-label', a.textContent + ' · ' + nameOf(row));
    if (mobile.matches) a.dataset.studioLabel = '';
 }
 return links;
}

function mobileRecord(row) {
 const card=document.createElement('article'),title=document.createElement('h2'),code=document.createElement('p');
 const contact=document.createElement('div'),status=document.createElement('p'),nav=document.createElement('nav');
 card.className='directory-mobile-record';
 card.dataset.patient = idOf(row);
 title.dir='auto';
 title.textContent=nameOf(row);
 code.textContent=String(row.patient_id||'');
 code.dir='ltr';
 contact.className='directory-mobile-contact';
 for(const value of [row.phone,row.email].filter(Boolean)) {
  const p=document.createElement('p');p.dir='ltr';p.textContent=value||'—';contact.append(p);
 }
 status.textContent=(c.statuses[row.status]||row.status||'')+' · '+L.exams+': '+String(row.examinations??0);
 if (c.can.view && safeId(row)) {
    const open = link(row,L.openPatientFile,recordUrl(row));
    open.className = 'button primary';
    open.setAttribute('aria-label', L.openPatientFile + ' · ' + nameOf(row));
    nav.append(open, ...quickActions(row));
 }
 const button=document.createElement('button');
 button.type='button';button.className='button secondary';button.textContent=L.actions;
 button.addEventListener('click',()=>openActions(row,button));
 if(row===selected)opener=button;
 button.setAttribute('aria-label', L.actions + ' · ' + nameOf(row));
 nav.append(button);
 card.append(title,code);
 if (contact.childElementCount) card.append(contact);
 card.append(status,nav);
 return card;
}
async function loadStats(){const summary=$('.directory-summary');summary.setAttribute('aria-busy','true');try{const r=await fetch(c.statsUrl,{signal:AbortSignal.timeout(12000),credentials:'same-origin',headers:{...window.StudioHeaders,'X-Requested-With':'XMLHttpRequest'}});if(!r.ok)throw Error();const d=await r.json();if(d.error)throw Error();document.querySelectorAll('[data-stat]').forEach(e=>{const value=Number(d[e.dataset.stat]);e.textContent=Number.isFinite(value)?String(value):'—';});}catch{document.querySelectorAll('[data-stat]').forEach(e=>{e.textContent='—';e.title=L.listFailed;});}finally{summary.setAttribute('aria-busy','false');}}
if (c.selection) {
    search.value = c.selection.search;
    if ([...size.options].some(option => Number(option.value) === c.selection.length)) size.value = String(c.selection.length);
    sort.value = c.selection.sort === 'asc' ? 'asc' : 'desc';
    page = Math.floor(c.selection.start / Number(size.value));
}
const prev=$('#directory-prev'), next=$('#directory-next');
function renderRows() {
 // Keep all table facts for print. Only build cards and decorate actions for the active layout.
 const narrow=mobile.matches;
 const fragment=document.createDocumentFragment(),records=document.createDocumentFragment();
 function part(tag,value,cls='') {
  const node=document.createElement(tag);
  node.textContent=value==null||value===''?'—':String(value);
  node.className=cls;
  return node;
 }
 if (!rows.length) {
  const tr=document.createElement('tr');
  const td=part('td',L.emptyList);td.colSpan=c.headings.length;tr.append(td);fragment.append(tr);
  if(narrow&&lastPage)records.append(part('p',L.emptyList));
 }
 for(const row of rows) {
  const tr=document.createElement('tr');
  function cell(...children){
   const td=document.createElement('td');td.dataset.label=c.headings[tr.cells.length]||'';
   // Supply StudioGrid's wrapper off DOM so its overflow checks don't reflow the table per cell.
   const box=document.createElement('div');box.className='grid-cell';
   box.append(...children);td.append(box);tr.append(td);return td;
  }
  const name=part('strong',row.name), code=part('small',row.patient_id);
  tr.dataset.patient = idOf(row);
  name.dir = 'auto';
  code.dir = 'ltr';
  if(safeId(row)&&c.can.view) {
   const a=document.createElement('a');a.href=context(recordUrl(row), row);a.className='directory-record-link';
   a.append(name,code);cell(a);
  } else cell(name,code);
  const phone=part('span',row.phone,'directory-phone');phone.dir='ltr';
  cell(phone,part('small',row.email));
  const state=part('span',c.statuses[row.status]||row.status,'directory-status');
  if(['active','inactive','archived','pending'].includes(row.status))state.classList.add('is-'+row.status);
  cell(state);
  cell(part('span',row.created_at),part('small',L.exams+': '+(row.examinations??0)));
  if(safeId(row)) {
   const more=part('button',L.actions,'button secondary directory-action');more.type='button';
   more.dataset.record=idOf(row);
   more.setAttribute('aria-label', L.actions + ' · ' + nameOf(row));
   if(!narrow) {
    more.dataset.studioIcon='more';
    if(row===selected)opener=more;
   }
   cell(...(narrow?[]:quickActions(row)),more).className='row-actions';
  } else cell();
  fragment.append(tr);
  if(narrow)records.append(mobileRecord(row));
 }
 $('#directory-table tbody').replaceChildren(fragment);
 cards.replaceChildren(records);
}
// A breakpoint can hide the focused row before its media-query event runs.
let narrowLayout = mobile.matches, lostAction;
panel.addEventListener('focusout', event => {
    if (mobile.matches !== narrowLayout && !event.relatedTarget) lostAction = event.target;
});
mobile.addEventListener('change', () => {
    narrowLayout = mobile.matches;
    const active = document.activeElement === document.body && lostAction ? lostAction : document.activeElement;
    lostAction = null;
    const patient = active.closest('[data-patient]')?.dataset.patient;
    toggleOptions(display.contains(active));
    if (active === options && options.hidden) size.focus();
    if (!lastPage) return;
    renderRows();
    // Only recover an action on the same result. A dialog owns its own opener.
    if (!patient || !/^[1-9]\d*$/.test(patient) || table.inert || actions.open || remove.open) return;
    const group = mobile.matches ? cards : table;
    const row = group.querySelector('[data-patient="' + patient + '"]');
    const target = active.matches('a') ? [...(row?.querySelectorAll('a') || [])].find(a => a.href === active.href)
        : row?.querySelector(mobile.matches ? 'nav button' : '.directory-action');
    (target || resultLink(patient) || search).focus();
});
function render(data) {
 const total=Number(data.recordsFiltered??data.recordsTotal), length=Number(size.value);
 const start=page*length;
 rows=data.data;
 renderRows();
 $('#directory-count').textContent=(total?start+1:0)+'–'+Math.min(start+length,total)+' / '+total;
 prev.disabled=page===0;next.disabled=start+length>=total;
}
function resultLink(id) {
    const group = mobile.matches ? cards : table;
    const selector = id ? '[data-patient="' + id + '"] ' : '';
    return group.querySelector(selector + (mobile.matches ? 'nav a' : '.directory-record-link'));
}

function savePosition(row) {
    const url = new URL(location.href);
    if (reference) url.searchParams.set('list_ref', reference);
    else url.searchParams.delete('list_ref');
    if (reference && row) url.searchParams.set('row', row);
    else url.searchParams.delete('row');
    history.replaceState(history.state, '', url);
}

function setPending(pending) {
    panel.setAttribute('aria-busy', String(pending));
    // Old results stay visible while updating, but cannot start an action
    // for a different patient before the replacement results are confirmed.
    table.inert = cards.inert = pending;
    for (const control of document.querySelectorAll('[data-export]')) control.disabled = pending;
}

async function load(move = false) {
    const trigger = document.activeElement;
    const follow = () => move && (document.activeElement === trigger || document.activeElement === document.body);
    const length = Number(size.value);
    const version = ++requestVersion;
    abort?.abort();
    stopLoading();
    abort = new AbortController();
    const controller = abort;
    const expiry = setTimeout(() => controller.abort(), 12000);
    const stopTable = window.StudioLoading.begin(table.tBodies[0], {initial:!lastPage, columns:c.headings.length});
    const stopCards = window.StudioLoading.begin(cards, {initial:!lastPage, columns:2, rows:3});
    stopLoading = () => { stopTable(); stopCards(); };
    const status = $('#directory-loading');
    status.textContent = L.loadingList + (lastPage ? ' ' + c.previousResults : '');
    status.classList.remove('is-idle');
    setPending(true);
    $('#directory-error').hidden = true;
    $('#directory-retry').hidden = true;
    const token = csrf();
    const body = new URLSearchParams({
        draw: version, start: page * length, length,
        'search[value]': window.StudioDigits(search.value),
        'order[0][column]': '0', 'order[0][dir]': sort.value,
    });
    if (token.name) body.set(token.name, token.token);
    try {
        const response = await fetch(c.url, {
            method:'POST', credentials:'same-origin', body, signal:controller.signal,
            headers:{...window.StudioHeaders,'X-Requested-With':'XMLHttpRequest', 'X-Directory-Return':'1', [token.header]:token.token}
        });
        if (version !== requestVersion) return;
        if ([401,403].includes(response.status) || response.redirected) {
            lastPage = null;
            rows = [];
            throw Error('access');
        }
        if (!response.ok) throw Error();
        const data = await response.json();
        if (version !== requestVersion) return;
        if (data.error || !Array.isArray(data.data)) throw Error();
        updateToken(data);
        stopLoading();
        if (page > 0 && data.data.length === 0) {
            const last = Math.ceil(data.recordsFiltered / length) - 1;
            page = Number.isFinite(last) && last < page ? Math.max(0,last) : 0;
            return load(follow());
        }
        const ref = response.headers.get('X-Directory-Return');
        reference = /^[0-9a-f]{32}$/.test(ref) ? ref : '';
        lastPage = data;
        savePosition(restoreFocus);
        render(data);
        setPending(false);
        if (follow() || (restoreFocus && document.activeElement === document.body)) {
            (resultLink(restoreFocus) || search).focus();
        }
        restoreFocus = null;
    } catch (err) {
        if (version !== requestVersion) return;
        error(err.message === 'access' ? c.requestDenied : L.listFailed + (lastPage ? ' ' + c.previousResults : ''));
        stopLoading();
        if (!lastPage) {
            table.tBodies[0].replaceChildren();
            cards.replaceChildren();
            $('#directory-count').textContent = '';
            prev.disabled = next.disabled = true;
        }
        if (follow()) $('#directory-retry').focus();
    } finally {
        clearTimeout(expiry);
        if (version === requestVersion) {
            stopLoading();
            panel.removeAttribute('data-initial-loading');
            status.classList.add('is-idle');
            panel.setAttribute('aria-busy','false');
        }
    }
}
panel.addEventListener('click', event => {
    if (!event.target.closest('a,button') && event.target.closest('tr') && String(window.getSelection()).trim()) return;
    const row = event.target.closest('[data-patient]');
    if (row && reference) savePosition(row.dataset.patient);
}, true);
$('#directory-table').addEventListener('click',e=>{const b=e.target.closest('[data-record]');if(!b)return;const row=rows.find(r=>idOf(r)===Number(b.dataset.record));if(row)openActions(row,b);});
// Keep text selectable; row navigation must not intercept inline controls or a drag selection.
function navigateRow(event){
 if(event.defaultPrevented||event.target.closest('a,button,input,select,textarea,summary')||String(window.getSelection()||'').trim())return;
 if(event.type==='click'&&event.button!==0||event.type==='auxclick'&&event.button!==1)return;
 const anchor=event.target.closest('tbody tr')?.querySelector('.directory-record-link');if(!anchor)return;
 if(event.type==='auxclick'||event.ctrlKey||event.metaKey||event.shiftKey){event.preventDefault();window.open(anchor.href,'_blank','noopener');}else location.assign(anchor.href);
}
$('#directory-table').addEventListener('click',navigateRow);
$('#directory-table').addEventListener('auxclick',navigateRow);
let timer;
function reset(){clearTimeout(timer);page=0;load();}
search.addEventListener('input',()=>{
 clearTimeout(timer);abort?.abort();requestVersion++;stopLoading();restoreFocus=null;setPending(true);
 timer=setTimeout(reset,search.value.trim().length>=3?160:250);
});
search.addEventListener('keydown', event => {
    if (event.key !== 'ArrowDown' || table.inert) return;
    const first = resultLink();
    if (first) { event.preventDefault(); first.focus(); }
});
prev.addEventListener('click',()=>{if(page>0){page--;load(true);}});
next.addEventListener('click',()=>{page++;load(true);});
size.addEventListener('change',reset);
$('#directory-sort').addEventListener('change',reset);
$('#directory-retry').addEventListener('click',()=>{load();loadStats();});
load();loadStats();
function exportRows(){return rows.map(r=>[r.patient_id,r.name,r.phone,r.email,c.statuses[r.status]||r.status,r.created_at]);}
function exportHeaders(){return [L.recordId,L.openRecord,L.phone,L.email,L.status,L.registered];}
document.querySelectorAll('[data-export]').forEach(button=>button.addEventListener('click',()=>{
 if(button.dataset.export==='print'){window.print();return;}
 const data=exportRows();if(!data.length)return;
 try{const csv=v=>{let value=String(v??'');if(/^[=+@\-\t\r]/.test(value))value="'"+value;return '"'+value.replace(/"/g,'""')+'"';};
 const content='\uFEFF'+[exportHeaders(),...data].map(row=>row.map(csv).join(',')).join('\r\n');
 const url=URL.createObjectURL(new Blob([content],{type:'text/csv;charset=utf-8'})),a=document.createElement('a');a.href=url;a.download=c.type+'-current-page.csv';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
 }catch{error(L.exportFailed);}
}));
document.querySelectorAll('.directory-tools').forEach(d=>d.addEventListener('keydown',e=>{if(d.tagName==='DETAILS'&&e.key==='Escape'){d.open=false;d.querySelector('summary').focus();}}));
document.addEventListener('studio:patient-created',()=>{load();loadStats();});
})();
