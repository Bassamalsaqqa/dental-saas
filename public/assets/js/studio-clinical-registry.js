/* Bounded first-party lists over existing tenant endpoints; text-only record rendering. */
(()=>{'use strict';const node=document.getElementById('clinical-config');if(!node)return;const c=JSON.parse(node.textContent),exam=c.kind==='examination',L=c.labels,$=id=>document.getElementById(id),table=$('clinical-table'),body=table.tBodies[0],search=$('clinical-search'),size=$('clinical-size'),filter=$('clinical-filter'),sort=$('clinical-sort'),error=$('clinical-error'),loading=$('clinical-loading'),empty=$('clinical-empty'),drawer=$('clinical-context');let page=0,total=0,version=0,pending=null,rows=[],timer,opener=null,stopLoading=()=>{},loaded=false;
let listRef = '', restoreRow = c.selection?.row;
if (c.selection) {
    search.value = c.selection.search;
    size.value = String(c.selection.length);
    sort.value = c.selection.sort;
    filter.value = c.selection.filter;
    page = c.selection.start / c.selection.length;
}
function destination(row) {
    if (!listRef) return c.returnTo;
    const separator = c.returnTo.includes('?') ? '&' : '?';
    return c.returnTo + separator + 'list_ref=' + listRef + (row ? '&row=' + row : '');
}
function rememberList(row) {
    const url = new URL(location.href);
    url.searchParams.delete('row');
    if (listRef) url.searchParams.set('list_ref',listRef);
    else url.searchParams.delete('list_ref');
    if (listRef && row) url.searchParams.set('row',row);
    if (row && url.hash === '#clinical-records') url.hash = '';
    history.replaceState(history.state,'',url);
    const language = document.querySelector('a.language-switch:not([data-retry-language])');
    if (language) {
        const target = new URL(language.href);
        url.hash = '';
        target.searchParams.set('return_to',url.href);
        language.href = target.href;
    }
    const create = $(c.kind + '-create-dialog');
    const field = create?.querySelector('input[name=return_to]');
    if (field) field.value = destination();
    for (const link of [create?.querySelector('footer a[href]'), document.querySelector('[data-registry-create]')]) {
        if (!link) continue;
        const target = new URL(link.href);
        target.searchParams.set('return_to',destination());
        link.href = target.href;
    }
}
const el=(tag,text,cls)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=String(text??'');if(cls)e.className=cls;return e;},id=row=>Number(row.id),valid=row=>Number.isSafeInteger(id(row))&&id(row)>0,href=(row,suffix='')=>{const url=new URL(c.base.replace(/\/$/,'')+'/'+id(row)+suffix);url.searchParams.set('return_to',destination(id(row)));return url.href;};
function reference(row){return exam?row.examination_id:'#'+id(row);}function state(raw){return c.statuses[raw]||raw||'—';}function values(row){return exam?[reference(row),row.patient_name,row.examination_date_formatted,c.types[row.examination_type]||row.examination_type,state(row.status),c.documentation[row.documentation_state]||row.documentation_state]:[row.patient_name,row.treatment_name,row.tooth_number||'—',row.start_date_formatted,state(row.status)];}
function label(text,cls){return el('span',text,'registry-state '+(cls||''));}
function canEdit(row){
 return row.status !== 'entered_in_error' && c.can.edit === true && (!exam || ['draft', 'overdue_draft', 'ready_to_sign'].includes(row.documentation_state));
}
function recordPrint(row){
 const form=$(exam?'exam-print':'clinical-print').content.querySelector('form').cloneNode(true);
 form.action=href(row,'/print');
 const token=document.querySelector('meta[name=csrf-token]')?.content;
 const name=document.querySelector('meta[name=csrf-name]')?.content;
 if(token&&name&&form.elements.namedItem(name))form.elements.namedItem(name).value=token;
 const button=form.querySelector('button');
 button.dataset.studioIcon='print';
 button.setAttribute('aria-label',button.textContent+' · '+reference(row));
 return form;
}
function render(){body.replaceChildren();rows.forEach(row=>{if(!valid(row))return;const tr=el('tr');tr.dataset.recordHref=href(row);tr.dataset.registryRow=id(row);values(row).forEach((value,index)=>{const td=el('td');if(exam&&index===0||!exam&&index===1){const a=el('a',value);a.dataset.registryRecord='';a.href=href(row);td.append(a);if(exam&&row.chief_complaint)td.append(el('small',row.chief_complaint));}else if(index===(exam?1:0)){const a=el(c.can.patient?'a':'span',value);a.dir='auto';if(c.can.patient)a.href=new URL(c.patientBase.replace(/\/$/,'')+'/'+Number(row.patient_id)).href;td.append(a,el('small',row.patient_number||''));}else if(index===4){td.append(label(value,['cancelled','completed'].includes(row.status)?'is-closed':''));}else if(exam&&index===5){td.append(label(value,row.documentation_state==='overdue_draft'?'is-warning':''));}else td.textContent=value||'—';tr.append(td);});const td=el('td'),button=el('button',L.reviewRecord,'button secondary');button.type='button';button.setAttribute('aria-label',L.reviewRecord+': '+reference(row));button.addEventListener('click',()=>open(row,button));td.className='row-actions';button.dataset.studioIcon='more';
if(exam){
    const record=el('a',L.openRecord,'button secondary exam-row-open');
    record.href=href(row);
    record.dataset.studioIcon='eye';
    record.dataset.studioLabel='';
    record.setAttribute('aria-label',L.openRecord+' · '+reference(row));
    td.append(record);
}
if(canEdit(row)){const edit=el('a',L.editRecord,'button secondary');edit.dataset.studioIcon='edit';edit.setAttribute('aria-label',L.editRecord+' · '+reference(row));edit.href=href(row,'/edit');td.append(edit);}
if(c.can.print && row.status !== 'entered_in_error')td.append(recordPrint(row));
td.append(button);tr.append(td);tr.addEventListener('click',event=>{if(event.defaultPrevented||event.button!==0||event.target.closest('a,button,input,select,textarea')||String(getSelection()).trim())return;if(event.ctrlKey||event.metaKey||event.shiftKey)window.open(href(row),'_blank','noopener');else location.assign(href(row));});body.append(tr);});}
function open(row,button){if(retired)return;opener=button;drawer.querySelector('h2').textContent=reference(row);const dl=drawer.querySelector('dl'),nav=drawer.querySelector('nav');dl.replaceChildren();nav.replaceChildren();const headings=[...table.tHead.rows[0].cells].map(e=>e.textContent.trim());values(row).forEach((value,i)=>{const pair=el('div');pair.append(el('dt',headings[i]),el('dd',value));dl.append(pair);});if(!exam&&row.description){const pair=el('div');pair.append(el('dt',L.clinical),el('dd',row.description));dl.append(pair);}function link(text,url){const a=el('a',text,'button secondary');a.href=url;nav.append(a);}link(L.openRecord,href(row));if(canEdit(row))link(L.editRecord,href(row,'/edit'));if(c.can.chart&&Number(row.patient_id)>0)link(L.chart,new URL(c.chartBase.replace(/\/$/,'')+'/'+Number(row.patient_id)).href);if(c.can.print && row.status !== 'entered_in_error')nav.append(recordPrint(row));drawer.showModal();}drawer.addEventListener('close',()=>{
    if (retired) return;
    if (window.StudioReturnFocus) window.StudioReturnFocus(drawer, opener, search);
    else opener?.focus();
});drawer.querySelector('[data-close]').addEventListener('click',()=>drawer.close());
function counts(){const from=total?page*Number(size.value)+1:0,to=Math.min((page+1)*Number(size.value),total);$('clinical-count').textContent=from+'–'+to+' / '+total;paging(false);}
let retired = false, statsAbort = null;
const controls = document.querySelectorAll('[data-registry-csv],[data-registry-print]');
const retry = $('clinical-retry');
Object.assign(error.dataset, c.access);
const prev = $('clinical-prev'), next = $('clinical-next');
function paging(busy) {
    const focused = document.activeElement;
    const first = page === 0, last = (page+1)*Number(size.value) >= total;
    // Keep the active button focusable during the request and ignore repeat activation.
    prev.setAttribute('aria-disabled',String(busy || first));
    next.setAttribute('aria-disabled',String(busy || last));
    if (!busy && ((focused === prev && first) || (focused === next && last))) {
        const destination = first && last ? search : first ? next : prev;
        destination.disabled = false;
        destination.focus();
    }
    prev.disabled = busy ? focused !== prev : first;
    next.disabled = busy ? focused !== next : last;
}
function lockResults() {
    table.inert = true;
    controls.forEach(button => button.disabled = true);
    paging(true);
}
function retire(message) {
    if (retired) return;
    retired = true;
    clearTimeout(timer);
    version++;
    pending?.abort();
    statsAbort?.abort();
    stopLoading();
    const workspace = $('clinical-registry');
    const reader = document.querySelector('.grid-reader[open]');
    const restore = workspace.contains(document.activeElement) || reader || document.activeElement === document.body;
    opener = null;
    if (drawer.open) drawer.close();
    reader?.close();
    rows = [];
    total = 0;
    body.replaceChildren();
    lockResults();
    const notice = error;
    notice.textContent = message;
    notice.hidden = false;
    const recovery = retry;
    recovery.textContent = L.reload;
    recovery.hidden = false;
    workspace.replaceChildren(notice, recovery);
    const draft = $(c.kind + '-create-dialog');
    // Native create clears its draft on close. Keep the original nodes and its
    // unsaved-change guard until the operator explicitly leaves this page.
    if (draft?.open) {
        for (const child of draft.children) {
            child.inert = true;
            child.hidden = true;
        }
        for (const type of ['submit','cancel','studio:request-close']) {
            draft.addEventListener(type, event => {
                event.preventDefault();
                event.stopImmediatePropagation();
            }, true);
        }
        draft.append(notice, recovery);
        recovery.focus();
    } else if (restore) recovery.focus();
}
function denied(response, data) {
    const reason = window.StudioAccessMessage?.(error, response.status, data);
    return reason || ((response.redirected || [401,403].includes(response.status)) && L.requestDenied);
}
async function load() {
    if (retired) return;
    clearTimeout(timer);
    pending?.abort();
    stopLoading();
    const controller = pending = new AbortController();
    const expiry = setTimeout(() => controller.abort(), 12000);
    const current = ++version;
    const csrf = document.querySelector('meta[name=csrf-token]')?.content;
    const name = document.querySelector('meta[name=csrf-name]')?.content;
    const header = document.querySelector('meta[name=csrf-header]')?.content;
    const [column, direction] = sort.value.split(':');
    const params = new URLSearchParams({
        registry_return:'1', draw:String(current), start:String(page*Number(size.value)), length:size.value,
        'search[value]':search.value, 'order[0][column]':column, 'order[0][dir]':direction
    });
    params.set(exam ? 'documentation_filter' : 'status', filter.value);
    if (name && csrf) params.set(name, csrf);
    stopLoading = window.StudioLoading.begin(body, {initial:!loaded, columns:table.tHead.rows[0].cells.length});
    loading.textContent = L.loadingList + (loaded ? ' '+L.previousResults : '');
    loading.hidden = false;
    table.hidden = !loaded;
    empty.hidden = error.hidden = true;
    retry.hidden = !c.statsUrl || $('clinical-stats-error').hidden;
    lockResults();
    try {
        const response = await fetch(c.url, {
            method:'POST', credentials:'same-origin', body:params, signal:controller.signal,
            headers:{...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', ...(header ? {[header]:csrf} : {})}
        });
        if (current !== version) return;
        const data = await response.json().catch(() => null);
        if (current !== version) return;
        const reason = denied(response, data);
        if (reason) return retire(reason);
        if (controller.signal.aborted || !response.ok || !data || data.success === false || data.error || !Array.isArray(data.data)) throw Error();
        if (data.csrf_token && document.querySelector('meta[name=csrf-token]')?.content === csrf) {
            document.querySelector('meta[name=csrf-token]').content = data.csrf_token;
            document.querySelectorAll('input[type=hidden]').forEach(e => {if(e.name===name)e.value=data.csrf_token;});
        }
        total = Number(data.recordsFiltered) || 0;
        if (page > 0 && page*Number(size.value) >= total) {
            page = Math.max(0, Math.ceil(total/Number(size.value))-1);
            return load();
        }
        stopLoading();
        const previous = listRef;
        listRef = /^[a-f0-9]{32}$/.test(data.list_ref || '') ? data.list_ref : '';
        if (listRef || previous) rememberList(restoreRow);
        rows = data.data;
        loaded = true;
        render();
        table.hidden = rows.length === 0;
        empty.hidden = rows.length !== 0;
        table.inert = false;
        counts();
        if (restoreRow && !location.hash && document.activeElement === document.body) {
            const row = body.querySelector('[data-registry-row="' + restoreRow + '"]');
            const target = row?.querySelector('a[data-registry-record]') || search;
            target.focus({preventScroll:true});
            target.scrollIntoView({block:'nearest',inline:'nearest'});
        }
        restoreRow = null;
        controls.forEach(button => button.disabled = rows.length === 0);
    } catch {
        if (current !== version) return;
        error.textContent = L.listFailed + (loaded ? ' '+L.previousResults : '');
        error.hidden = retry.hidden = false;
        if (document.activeElement === prev || document.activeElement === next) retry.focus();
    } finally {
        clearTimeout(expiry);
        if (current === version) {
            stopLoading();
            loading.hidden = true;
        }
    }
}
async function stats() {
    if (!c.statsUrl || retired) return;
    statsAbort?.abort();
    const controller = statsAbort = new AbortController();
    const expiry = setTimeout(() => controller.abort(), 12000);
    const message = $('clinical-stats-error');
    message.hidden = true;
    try {
        const response = await fetch(c.statsUrl, {
            credentials:'same-origin', cache:'no-store', signal:controller.signal,
            headers:{...window.StudioHeaders,'X-Requested-With':'XMLHttpRequest'}
        });
        const data = await response.json().catch(() => null);
        if (controller !== statsAbort || retired) return;
        const reason = denied(response, data);
        if (reason) return retire(reason);
        if (!response.ok || controller.signal.aborted || !data || data.success === false || data.error) throw Error();
        const nodes = [...document.querySelectorAll('[data-clinical-stat]')];
        const values = nodes.map(node => Number(data[node.dataset.clinicalStat]));
        if (values.some(value => !Number.isFinite(value) || value < 0)) throw Error();
        nodes.forEach((node,i) => node.textContent = String(values[i]));
    } catch {
        if (controller !== statsAbort || retired) return;
        message.textContent = L.listFailed;
        message.hidden = false;
        retry.hidden = false;
    } finally {
        clearTimeout(expiry);
    }
}
// Save focus only on a deliberate same-tab drill-in. A late response must not
// move focus away from a newer query or an open form.
function rememberRecord(event) {
    if (!listRef || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const record = (event.currentTarget === drawer ? opener : event.target)?.closest('[data-registry-row]');
    if (record && (event.target.closest('a') || (event.currentTarget === table && !event.target.closest('button,input,select,textarea') && !String(getSelection()).trim()))) {
        rememberList(record.dataset.registryRow);
    }
}
table.addEventListener('click',rememberRecord,true);
drawer.addEventListener('click',rememberRecord,true);
search.addEventListener('input', () => {
    restoreRow = null;
    if (retired) return;
    clearTimeout(timer);
    pending?.abort();
    version++;
    stopLoading();
    lockResults();
    loading.textContent = L.loadingList + (loaded ? ' '+L.previousResults : '');
    loading.hidden = false;
    timer = setTimeout(() => {page=0;load();}, 250);
});
for (const input of [size,filter,sort]) input.addEventListener('change',()=>{restoreRow=null;page=0;load();});
document.querySelector('.registry-controls').addEventListener('submit',e=>{e.preventDefault();page=0;load();});
prev.addEventListener('click',()=>{if(prev.getAttribute('aria-disabled')==='false'){page--;load();}});
next.addEventListener('click',()=>{if(next.getAttribute('aria-disabled')==='false'){page++;load();}});
retry.addEventListener('click', () => {
    if (retired) return window.StudioCommand.review();
    search.focus();
    if (c.statsUrl && !$('clinical-stats-error').hidden) stats();
    load();
});
document.querySelector('[data-registry-print]').addEventListener('click',()=>{if(!retired && rows.length)window.print();});
document.querySelector('[data-registry-csv]').addEventListener('click',()=>{
    if (retired || !rows.length) return;
    const quote=value=>{let text=String(value??'');if(/^[=+@\-\t\r]/.test(text))text="'"+text;return '"'+text.replace(/"/g,'""')+'"';},head=[...table.tHead.rows[0].cells].slice(0,-1).map(td=>td.textContent.trim()),csv='\uFEFF'+[head,...rows.map(values)].map(row=>row.map(quote).join(',')).join('\r\n'),url=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'})),a=el('a');a.href=url;a.download=c.kind+'-current-page.csv';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
});
if (!window.StudioHeaders?.['X-Studio-Context']) return retire(L.requestDenied);
stats();
load();
})();
