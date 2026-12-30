/* Presentation helpers for existing server-rendered operational lists. */
(() => {
'use strict';
const $ = id => document.getElementById(id);
const node = $('records-config');
if (!node) return;
const pageAccess = document.querySelector('meta[name="studio-context"]')?.dataset;
const labels = JSON.parse(node.textContent), tables = [];
const search = $('records-search'), size = $('records-size');
const error = document.querySelector('[data-records-error]'), retry = document.querySelector('[data-records-retry]');
const exports = document.querySelectorAll('[data-records-csv],[data-records-print]');
const usage = $('usage-config'), dialog = $('usage-details');
const config = usage && JSON.parse(usage.textContent);
const status = document.querySelector('[data-search-status]')?.dataset;
const denied = labels.requestDenied || status?.denied || labels.failed;
let retired = false, timer, detailRequest;

function lockExports(disabled) {
    exports.forEach(button => button.disabled = disabled);
}

function retire(message) {
    if (retired) return;
    retired = true;
    clearTimeout(timer);
    lockExports(true);
    const main = $('main'), draft = $('prescription-create-dialog');
    const reader = document.querySelector('.grid-reader[open]');
    const restore = reader || main.contains(document.activeElement) || document.activeElement === document.body;
    reader?.close();
    detailRequest?.abort();
    if (dialog) {
        if (dialog.open) dialog.close();
        dialog.querySelector('[data-usage-facts]').replaceChildren();
        dialog.querySelector('[data-usage-links]').replaceChildren();
    }
    tables.forEach(table => table.clear());
    error.textContent = message;
    error.hidden = retry.hidden = false;
    if (pageAccess?.reload) retry.textContent = pageAccess.reload;
    // A native dialog resets its draft on close. Keep its nodes and unload guard.
    if (draft?.open) {
        for (const child of [...main.children, ...draft.children]) {
            if (child === draft) continue;
            child.inert = true;
            child.hidden = true;
        }
        for (const type of ['submit', 'cancel', 'studio:request-close']) {
            draft.addEventListener(type, event => {
                event.preventDefault();
                event.stopImmediatePropagation();
            }, true);
        }
        draft.append(error, retry);
        retry.focus();
    } else {
        main.replaceChildren(error, retry);
        if (restore) retry.focus();
    }
}

async function read(url, controller, options = {}) {
    if (retired) return;
    if (!window.StudioHeaders?.['X-Studio-Context']) return retire(pageAccess?.context || denied);
    const expiry = setTimeout(() => controller.abort(), 12000);
    try {
        const response = await fetch(url, {
            ...options, credentials:'same-origin', signal:controller.signal,
            headers:{...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', ...options.headers}
        });
        if (retired || controller.signal.aborted) throw Error();
        const data = await response.json().catch(() => null);
        if (retired || controller.signal.aborted) throw Error();
        const access = {dataset:{context:response.status === 403 && data?.error?.message || denied, ...pageAccess}};
        const reason = window.StudioAccessMessage(access, response.status, data);
        if (reason || response.redirected || [401,403].includes(response.status)) return retire(reason || denied);
        if (!response.ok || !data || data.error || data.success === false) throw Error();
        return data;
    } finally {
        clearTimeout(expiry);
    }
}

function baseMoney(value){const match=/^\$(-?[\d,]+\.\d{2})$/.exec(String(value??''));return match&&labels.money?(labels.money.position==='after'?match[1]+' '+labels.money.symbol:labels.money.symbol+match[1]):value;}
/* Framework-free bounded tables for the existing inventory/prescription endpoints. */
function printForm(template, action, reference){
    const form=template.content.querySelector('form').cloneNode(true);
    form.action=action;
    const name=document.querySelector('meta[name=csrf-name]')?.content;
    const token=document.querySelector('meta[name=csrf-token]')?.content;
    if(name&&token&&form.elements.namedItem(name))form.elements.namedItem(name).value=token;
    const button=form.querySelector('button');
    button.setAttribute('aria-label',button.textContent+' · '+reference);
    return form;
}
function usagePrint(id) {
    return printForm($('usage-print'), config.print + id, id);
}
function nativeTable(element) {
let page = 0, length = Number(size?.value || 100), query = '', version = 0, pending;
const body = element.tBodies[0];
const remote = element.dataset.lowStockSource || element.dataset.rxSource || element.dataset.usageHistorySource;
let all = [...body.rows], filtered = all, total = all.length;
if(element.dataset.rxSource||element.dataset.lowStockSource){
    const params=new URLSearchParams(location.search);
    if([...size.options].some(option=>option.value===params.get('size'))){
        size.value=params.get('size');
        length=Number(size.value);
    }
    query=params.get('search')||'';
    search.value=query;
    if(/^[1-9]\d{0,5}$/.test(params.get('page')))page=Number(params.get('page'))-1;
}
function prescriptionUrl(id,suffix=''){
    const target=new URL(url(id)+suffix,location.origin);
    const state=new URLSearchParams({page:String(page+1),size:String(length),search:query});
    target.searchParams.set('return_to','prescriptions?'+state);
    return target.href;
}
const source=document.createElement('footer');source.className='directory-table-footer';const count=document.createElement('p'),buttons=document.createElement('div'),previous=document.createElement('button'),next=document.createElement('button');for(const button of[previous,next]){button.type='button';button.className='button secondary';}previous.textContent=labels.previous;next.textContent=labels.next;buttons.append(previous,next);source.append(count,buttons);element.after(source);
function elementNode(tag,value,cls){const e=document.createElement(tag);if(value!==undefined)e.textContent=String(value??'');if(cls)e.className=cls;return e;}const parser=value=>new DOMParser().parseFromString(String(value??''),'text/html').body,plain=value=>parser(value).textContent||'',url=id=>element.dataset.recordBase.replace(/\/$/,'')+'/'+Number(id);
function cell(row,value){const td=elementNode('td',value);row.append(td);return td;}function anchor(td,value,href){const a=elementNode('a',value);a.href=href;a.dataset.recordLink='';td.append(a);return a;}
function render(data){const results=[];data.forEach(item=>{const row=elementNode('tr');if(element.dataset.lowStockSource){
    if(!Number.isSafeInteger(Number(item[0]))||Number(item[0])<=0)return;
    const detail = new URL(url(item[0]), location.origin);
    const state = new URLSearchParams({page:String(page+1),size:String(length),search:query});
    detail.searchParams.set('return_to','inventory/low-stock?'+state);
    anchor(cell(row),item[1],detail.href);
    cell(row,labels.categories?.[item[2]]||item[2]);cell(row,plain(item[3]));cell(row,item[4]);cell(row,baseMoney(item[5]));
    const supplier=cell(row),parsed=parser(item[6]);
    supplier.append(elementNode('span',parsed.textContent));
    parsed.querySelectorAll('a[href]').forEach(a=>{try{const u=new URL(a.getAttribute('href'));if(!['tel:','mailto:'].includes(u.protocol)&&!(u.protocol==='https:'&&u.hostname==='wa.me'))return;const link=elementNode('a',a.textContent,'button secondary');link.href=u.href;link.target='_blank';link.rel='noopener noreferrer';supplier.append(link);}catch{}});
    cell(row,item[7]);
    if(labels.reorder)detail.hash='reorder';
    const action=anchor(cell(row),labels.reorder||labels.actions,detail.href);
    action.className='button secondary';
    action.setAttribute('aria-label',action.textContent+' · '+item[1]);
}
else if(element.dataset.rxSource){if(!Number.isSafeInteger(Number(item.id))||Number(item.id)<=0)return;if(item.has_patient===true)anchor(cell(row),item.prescription_id,prescriptionUrl(item.id));
else cell(row,item.prescription_id);
const patient=cell(row);patient.append(elementNode('strong',item.patient_name),elementNode('small',item.patient_number));let meds=item.medication_name;try{const decoded=JSON.parse(meds);meds=Array.isArray(decoded)?decoded.map(m=>m.name).join(', '):decoded.name||meds;}catch{}cell(row,meds);cell(row,item.phone);cell(row,item.prescribed_date_formatted);cell(row,labels.statuses?.[item.status]||item.status);const actions=elementNode('div',undefined,'care-actions');
cell(row).append(actions);
const {view,edit}=element.dataset;
if(item.has_patient===true)anchor(actions,view,prescriptionUrl(item.id)).className='button secondary';
if(edit&&(item.has_patient===true||item.can_correct_patient===true)){
    const link=elementNode('a',edit,'button secondary');
    link.href=prescriptionUrl(item.id,'/edit');
    actions.append(link);
}
const template=document.getElementById('rx-print');
if(template&&item.has_patient===true){
    actions.append(printForm(template, url(item.id)+'/print', item.prescription_id));
}
}
else {
    cell(row,item[0]);cell(row,item[1]);cell(row,item[2]);cell(row,item[3]);cell(row,item[4]);cell(row,item[5]);
    const match = /\bviewUsageDetails\((\d+)\)/.exec(String(item[6] || ''));
    const id = Number(match?.[1]), td = cell(row);
    if (Number.isSafeInteger(id) && id > 0) {
        const button = elementNode('button', config.viewDetails, 'button secondary');
        button.type = 'button';
        button.dataset.usageId = id;
        button.setAttribute('aria-haspopup', 'dialog');
        const actions = elementNode('div', undefined, 'records-actions');
        actions.append(button, usagePrint(id));
        td.append(actions);
    }
}
    results.push(row);
});
body.replaceChildren();
body.append(...results);
all = filtered = results;
}
function annotate(){element.querySelectorAll('tbody tr').forEach(row=>[...row.cells].forEach((td,i)=>{const th=element.tHead.rows[0]?.cells[i];td.dataset.label=th?.textContent||'';if(th?.hasAttribute('data-no-export'))td.dataset.noExport='';}));}
function paging(busy) {
    const focused = document.activeElement;
    const first = page === 0, last = (page + 1) * length >= total;
    previous.setAttribute('aria-disabled', String(busy || first));
    next.setAttribute('aria-disabled', String(busy || last));
    previous.disabled = busy ? focused !== previous : first;
    next.disabled = busy ? focused !== next : last;
    if (!busy && ((focused === previous && first) || (focused === next && last))) {
        (first && last ? search : first ? next : previous).focus();
    }
}

// Announce a zero-match search next to the field, even when the paging
// footer is below export controls and the phone dock.
const emptySearch = document.createElement('p');
emptySearch.className = 'records-no-match';
emptySearch.setAttribute('role', 'status');
if (search && remote) search.after(emptySearch);

function pagination() {
    const begin = total ? page * length + 1 : 0, end = Math.min((page + 1) * length, total);
    const noMatch = !total && emptySearch.isConnected;
    emptySearch.textContent = noMatch ? labels.empty : '';
    count.textContent = total ? begin + '–' + end + ' / ' + total : noMatch ? '' : labels.empty;
    source.hidden = noMatch;
    if (noMatch && document.activeElement === search) {
        const viewport = window.visualViewport;
        const bottom = viewport ? viewport.offsetTop + viewport.height : innerHeight;
        if (emptySearch.getBoundingClientRect().bottom > bottom - 100) {
            search.parentElement.scrollIntoView({block:'center', behavior:'instant'});
        }
    }
    element.hidden = total === 0;
    paging(false);
    annotate();
}

function updating() {
    source.hidden = false;
    emptySearch.textContent = '';
    pending?.abort();
    pending = null;
    lockExports(true);
    paging(true);
    element.setAttribute('aria-busy', 'true');
    const previousLabel = labels.previousResults || status?.previous;
    count.textContent = (labels.loading || status?.loading || '…') +
        (all.length && previousLabel ? ' ' + previousLabel : '');
    if (error) error.hidden = true;
    if (retry) {
        if (document.activeElement === retry) search.focus();
        retry.hidden = true;
    }
}

async function draw() {
    if (retired) return;
    if (!remote) {
        filtered = all.filter(row => row.textContent.toLocaleLowerCase().includes(query.toLocaleLowerCase()));
        total = filtered.length;
        page = Math.max(0, Math.min(page, Math.ceil(total / length) - 1));
        all.forEach(row => row.hidden = true);
        filtered.slice(page * length, (page + 1) * length).forEach(row => row.hidden = false);
        pagination();
        return;
    }
    updating();
    const controller = pending = new AbortController();
    const meta = document.querySelector('meta[name=csrf-token]'), token = meta?.content;
    const name = document.querySelector('meta[name=csrf-name]')?.content;
    const header = document.querySelector('meta[name=csrf-header]')?.content;
    const params = new URLSearchParams({
        draw:String(++version), start:String(page * length), length:String(length),
        'search[value]':query, 'order[0][column]':element.dataset.rxSource ? '0' : '1',
        'order[0][dir]':element.dataset.lowStockSource ? 'asc' : 'desc'
    });
    if (name && token) params.set(name, token);
    try {
        const data = await read(remote, controller, {
            method:'POST', body:params, headers:header ? {[header]:token} : {}
        });
        if (retired || pending !== controller) return;
        if (!Array.isArray(data.data)) throw Error();
        if (data.csrf_token && meta && meta.content === token) {
            meta.content = data.csrf_token;
            document.querySelectorAll('input[type=hidden]').forEach(input => {
                if (input.name === name) input.value = data.csrf_token;
            });
        }
        total = Number(data.recordsFiltered);
        if (!Number.isSafeInteger(total) || total < 0) throw Error();
        if (page > 0 && page * length >= total) {
            page = Math.max(0, Math.ceil(total / length) - 1);
            return draw();
        }
        render(data.data);
        pagination();
        lockExports(!all.length);
        if (!all.length && !emptySearch.isConnected) count.textContent = labels.empty;
    } catch {
        if (retired || pending !== controller) return;
        const previousLabel = labels.previousResults || status?.previous;
        if (!previousLabel || !all.length) {
            body.replaceChildren();
            element.hidden = true;
            all = filtered = [];
        }
        error.textContent = labels.failed + (all.length ? ' ' + previousLabel : '');
        error.hidden = retry.hidden = false;
        count.textContent = '';
        if (document.activeElement === previous || document.activeElement === next) retry.focus();
        previous.disabled = next.disabled = true;
    } finally {
        if (pending === controller) {
            pending = null;
            element.removeAttribute('aria-busy');
        }
    }
}

for (const button of [previous, next]) button.addEventListener('click', () => {
    if (retired || pending || button.disabled || button.getAttribute('aria-disabled') === 'true') return;
    page += button === next ? 1 : -1;
    draw();
});
return {
    draw,
    rows: applied => applied ? filtered : all,
    search(value) {
        query = value;
        page = 0;
        if (remote) updating();
    },
    resize(value) {
        length = value;
        page = 0;
    },
    clear() {
        emptySearch.textContent = '';
        pending?.abort();
        pending = null;
        element.removeAttribute('aria-busy');
        body.replaceChildren();
        all = filtered = [];
        count.textContent = '';
        previous.disabled = next.disabled = true;
    }
};
}

document.querySelectorAll('.records-table').forEach(element => tables.push(nativeTable(element)));
function refresh() {
    clearTimeout(timer);
    if (!retired) tables.forEach(table => table.draw());
}
retry?.addEventListener('click', () => retired ? window.StudioCommand.review() : refresh());
search?.addEventListener('input', () => {
    if (retired) return;
    clearTimeout(timer);
    tables.forEach(table => table.search(search.value));
    timer = setTimeout(refresh, 200);
});
size?.addEventListener('change', () => {
    if (retired) return;
    tables.forEach(table => table.resize(Number(size.value)));
    refresh();
});

document.querySelectorAll('[data-records-csv]').forEach(button=>button.addEventListener('click',()=>{
 if (retired || button.disabled) return;
 const table=document.querySelector('.records-table');if(!table)return;
 const headers=Array.from(table.tHead.rows[0].cells),indexes=headers.map((th,i)=>th.hasAttribute('data-no-export')?-1:i).filter(i=>i>=0),rows=[indexes.map(i=>headers[i].textContent.trim())];
 table.querySelectorAll('tbody tr').forEach(row=>{if(row.hidden||row.querySelector('.dataTables_empty'))return;rows.push(indexes.map(i=>row.cells[i]?.textContent.trim()||''));});
 if(rows.length<=1)return;const csv=value=>{let text=String(value);if(/^[=+@\-\t\r]/.test(text))text="'"+text;return '"'+text.replace(/"/g,'""')+'"';};
 const url=URL.createObjectURL(new Blob(['\uFEFF'+rows.map(row=>row.map(csv).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'})),anchor=document.createElement('a');anchor.href=url;anchor.download='records-current-page.csv';anchor.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
}));
document.querySelectorAll('[data-records-print]').forEach(b=>b.addEventListener('click',()=>{if(!retired&&!b.disabled)window.print();}));
// Keep native links, print forms and text selection independent of row activation.
function activateRow(event) {
    if (retired || event.defaultPrevented || ![0, 1].includes(event.button)) return;
    if (event.target.closest('a,button,input,select,textarea,summary,label') || String(getSelection() || '').trim()) return;
    const row = event.target.closest('tbody tr');
    if (!row) return;
    const checkbox = row.querySelector('input[type=checkbox]');
    if (checkbox && event.currentTarget.hasAttribute('data-selectable')) {
        if (event.button === 0 && !checkbox.disabled) {
            checkbox.checked = !checkbox.checked;
            checkbox.dispatchEvent(new Event('change', {bubbles:true}));
        }
        return;
    }
    const anchor = row.querySelector('[data-record-link]');
    if (anchor) {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.button === 1) {
            event.preventDefault();
            window.open(anchor.href, '_blank', 'noopener');
        } else location.assign(anchor.href);
        return;
    }
    const details = row.querySelector('[data-usage-id]');
    if (details && event.button === 0) {
        details.focus();
        details.click();
    }
}
document.querySelectorAll('.records-table,.records-nav-table').forEach(table => {
    table.addEventListener('click', activateRow);
    table.addEventListener('auxclick', activateRow);
});
document.querySelectorAll('.records-nav-table tbody tr').forEach(row=>Array.from(row.cells).forEach((cell,i)=>cell.dataset.label=row.closest('table').tHead.rows[0].cells[i]?.textContent||''));
const catalogue=document.getElementById('catalogue-import');if(catalogue){let selected=new Map();function synchronize(){(tables[0]?tables[0].rows().flatMap(row=>Array.from(row.querySelectorAll('input[name="template_ids[]"]'))):Array.from(catalogue.querySelectorAll('input[name="template_ids[]"]'))).forEach(e=>{if(e.checked)selected.set(e.value,true);else selected.delete(e.value);});const label=catalogue.querySelector('[data-selection-count]');if(label)label.textContent=labels.selected.replace('{count}',String(selected.size));}
document.querySelectorAll('[data-records-select]').forEach(b=>b.addEventListener('click',()=>{const rows=tables[0]?tables[0].rows(true):[catalogue];rows.forEach(row=>row.querySelectorAll('input[type=checkbox]').forEach(e=>e.checked=b.dataset.recordsSelect==='all'));synchronize();}));catalogue.addEventListener('change',synchronize);catalogue.addEventListener('submit',()=>{if(!tables[0])return;tables[0].rows().forEach(row=>row.querySelectorAll('input[name="template_ids[]"]:checked').forEach(e=>{if(catalogue.contains(e))return;const copy=document.createElement('input');copy.type='hidden';copy.name=e.name;copy.value=e.value;catalogue.append(copy);}));});}
if (usage) {
    const message = dialog.querySelector('[data-usage-message]');
    const facts = dialog.querySelector('[data-usage-facts]'), links = dialog.querySelector('[data-usage-links]');
    let opener;
    document.addEventListener('click', async event => {
        if (retired) return;
        const button = event.target.closest('[data-usage-id]');
        if (!button) return;
        const id = Number(button.dataset.usageId);
        if (!Number.isSafeInteger(id) || id <= 0) return;
        detailRequest?.abort();
        const controller = detailRequest = new AbortController();
        opener = button;
        facts.replaceChildren();
        links.replaceChildren();
        message.textContent = config.loading;
        dialog.showModal();
        try {
            const data = await read(config.url + id, controller);
            if (retired || detailRequest !== controller || !dialog.open) return;
            if (!data.success || !data.usage) throw Error();
            message.textContent = '';
            showUsage(data, id);
        } catch {
            if (!retired && detailRequest === controller && dialog.open) message.textContent = config.failed;
        }
    });
    dialog.addEventListener('close', () => {
        if (dialog.open || retired) return;
        detailRequest?.abort();
        detailRequest = null;
        window.StudioReturnFocus?.(dialog, opener, search);
    });
    function showUsage(data, id) {
        const unit=data.usage.cost_currency||config.unknownUnit;
        function numeric(value){
            if(value==null)return null;
            if((typeof value==='number'||(typeof value==='string'&&/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?$/i.test(value.trim())))&&Number.isFinite(Number(value)))return value;
            message.textContent=config.warning;
            return null;
        }
        const cost=value=>numeric(value)===null?'—':Number(value).toFixed(2)+' '+unit;
        function fact(label,value){
            const pair=document.createElement('div'),dt=document.createElement('dt'),dd=document.createElement('dd');
            const text = document.createElement('bdi');
            text.textContent = value;
            dt.textContent = label;
            dd.append(text);
            pair.append(dt, dd);
            facts.append(pair);
        }
        const record = data.usage, fields = config.fields;
        const display = (...parts) => parts.filter(part => typeof part === 'string')
            .map(part => part.trim()).filter(Boolean).join(' ') || labels.unknown;
        fact(fields.patient, display(record.first_name, record.last_name));
        fact(fields.treatment_name, display(record.treatment_name));
        fact(fields.treatment_reference, display(record.treatment_reference));
        fact(fields.recorded_by_name, display(record.recorded_by_name, record.recorder_last_name));
        fact(fields.usage_date, record.usage_date ?? '');
        fact(fields.total_cost, cost(record.total_cost));
        fact(fields.notes, record.notes ?? '');
        let items;
        try{items=JSON.parse(data.usage.items_used);}catch{items=null;}
        if(!Array.isArray(items)||!items.length)message.textContent=config.warning;
        else items.forEach(item=>{
            if(!item||typeof item!=='object'||Array.isArray(item)){message.textContent=config.warning;return;}
            const name=typeof item.item_name==='string'&&item.item_name.trim();
            if(!name)message.textContent=config.warning;
            fact(name||config.itemsLabel,config.quantityLabel+': '+String(numeric(item.quantity_used??item.quantity)??'—')+' · '+config.unitCostLabel+': '+cost(item.unit_cost)+' · '+config.totalLabel+': '+cost(item.total_cost));
        });
        links.append(usagePrint(id));
        const financeId = Number(data.usage.finance_entry_id);
        if (config.canFinance && Number.isSafeInteger(financeId) && financeId > 0) {
            const finance = document.createElement('a');
            finance.className = 'button secondary';
            finance.href = config.finance + financeId;
            finance.textContent = config.financeLabel;
            links.append(finance);
        }
    }
}
refresh();
})();
