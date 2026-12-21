/* One tenant-scoped read per query. Desktop table and mobile records share the same response. */
(() => {
'use strict';
const $ = id => document.getElementById(id);
const c = JSON.parse($('chart-directory-config').textContent), L = c.labels;
const pageAccess = document.querySelector('meta[name="studio-context"]')?.dataset;
const rows = $('chart-patient-rows'), cards = $('chart-patient-cards');
const search = $('chart-patient-search'), sort = $('chart-patient-order'), size = $('chart-patient-size');
const feedback = $('chart-patient-feedback'), refresh = $('chart-patient-refresh');
const summary = $('chart-patient-summary'), pageLabel = $('chart-patient-page');
const prev = $('chart-patient-prev'), next = $('chart-patient-next');
let page = 1, version = 0, pending, debounce, stop = () => {}, loaded = false, retired = false;
const text=v=>v===null||v===undefined||v===''||v==='N/A'||v==='Unknown'?L.unknown:String(v);
function node(tag,value){const e=document.createElement(tag);if(value!==undefined)e.textContent=text(value);return e;}
function cell(value,sub){const td=node('td');if(sub!==undefined){const wrap=node('div');wrap.append(node('strong',value),node('small',sub));td.append(wrap);}else td.textContent=text(value);return td;}
function date(value){if(!value||['N/A','Unknown','Never'].includes(value))return value==='Never'?L.chartNever:L.unknown;const parsed=Date.parse(value+' 00:00:00 GMT');return Number.isFinite(parsed)?new Intl.DateTimeFormat(c.rtl?'ar-PS':'en-GB',{day:'2-digit',month:'short',year:'numeric',numberingSystem:'latn',timeZone:'UTC'}).format(parsed):text(value);}
const years = new Intl.NumberFormat(c.rtl ? 'ar-PS' : 'en-GB', {
    style: 'unit', unit: 'year', unitDisplay: 'long', numberingSystem: 'latn'
});
function age(value) {
    // The directory returns a preformatted English age. Keep unknown and legacy values intact.
    const match = /^(-?\d+) years$/.exec(value);
    return match ? years.format(Number(match[1])) : text(value);
}
function render(data){const table=document.createDocumentFragment(),records=document.createDocumentFragment();for(const patient of data){const id=Number(patient.id);if(!Number.isSafeInteger(id)||id<=0)throw Error();const ageLabel=age(patient.age),appointmentDate=date(patient.last_visit);const url=c.recordBase.replace(/[/]$/,'')+'/'+id,row=node('tr');row.dataset.href=url;row.append(cell(patient.name,L.chartAdded+': '+date(patient.created_at)),cell(patient.contact?.phone,patient.contact?.email),cell(patient.patient_id),cell(ageLabel),cell(appointmentDate));const td=node('td'),a=node('a',L.chartOpen);a.href=url;td.append(a);row.append(td);row.addEventListener('click',event=>{if(retired||event.defaultPrevented||event.target.closest('a,button,input,select,textarea')||getSelection()?.toString())return;if(event.ctrlKey||event.metaKey||event.shiftKey)window.open(url,'_blank','noopener');else location.assign(url);});table.append(row);
 const card=node('article');card.className='chart-record-card';const heading=node('h2',patient.name),code=node('p',L.recordId+': '+text(patient.patient_id)),contact=node('div');contact.className='chart-record-contact';for(const value of [patient.contact?.phone,patient.contact?.email]){const line=node('p',value);line.dir='auto';contact.append(line);}const facts=node('dl');for(const [label,value] of [[L.age,ageLabel],[L.chartLastVisit,appointmentDate]]){const pair=node('div');pair.append(node('dt',label),node('dd',value));facts.append(pair);}const link=node('a',L.chartOpen);link.href=url;link.className='button secondary';card.append(heading,code,contact,facts,link);records.append(card);
 }rows.replaceChildren(table);cards.replaceChildren(records);}
function retire(message) {
    if (retired) return;
    retired = true;
    clearTimeout(debounce);
    pending?.abort();
    stop();
    const reader = document.querySelector('.grid-reader[open]');
    const directory = rows.closest('.chart-directory');
    const restore = reader || directory.contains(document.activeElement) || document.activeElement === document.body;
    reader?.close();
    rows.replaceChildren();
    cards.replaceChildren();
    summary.textContent = pageLabel.textContent = '';
    prev.disabled = next.disabled = true;
    feedback.dataset.failed = 'true';
    feedback.textContent = message;
    if (pageAccess?.reload) refresh.textContent = pageAccess.reload;
    directory.replaceChildren(feedback, refresh);
    if (restore) refresh.focus();
}

function paging(busy, last = false) {
    const focused = document.activeElement;
    const first = page === 1;
    prev.setAttribute('aria-disabled', String(busy || first));
    next.setAttribute('aria-disabled', String(busy || last));
    prev.disabled = busy ? focused !== prev : first;
    next.disabled = busy ? focused !== next : last;
    if (!busy && ((focused === prev && first) || (focused === next && last))) {
        (first && last ? refresh : first ? next : prev).focus();
    }
}

function beginUpdate() {
    clearTimeout(debounce);
    pending?.abort();
    stop();
    feedback.dataset.failed = 'false';
    feedback.textContent = loaded ? L.refreshingList + ' ' + L.previousResults : L.loadingList;
    paging(true);
}

async function load() {
    if (retired) return;
    if (!window.StudioHeaders?.['X-Studio-Context']) return retire(pageAccess?.context || L.requestDenied);
    beginUpdate();
    const controller = pending = new AbortController();
    const doneTable = window.StudioLoading.begin(rows, {initial:!loaded, columns:6});
    const doneCards = window.StudioLoading.begin(cards, {initial:!loaded, columns:2, rows:3});
    stop = () => { doneTable(); doneCards(); };
    const timer = setTimeout(() => controller.abort(), 12000);
    try {
        const values = new FormData(), [column, direction] = sort.value.split(':');
        const token = document.querySelector('meta[name=csrf-token]'), csrf = token.content;
        const name = document.querySelector('meta[name=csrf-name]').content;
        const header = document.querySelector('meta[name=csrf-header]').content;
        const length = Number(size.value);
        values.set(name, csrf);
        values.set('draw', String(++version));
        values.set('start', String((page - 1) * length));
        values.set('length', size.value);
        values.set('search[value]', search.value.trim());
        values.set('order[0][column]', column);
        values.set('order[0][dir]', direction);
        const response = await fetch(c.url, {
            method:'POST', credentials:'same-origin', signal:controller.signal, body:values,
            headers:{...window.StudioHeaders, [header]:csrf, 'X-Requested-With':'XMLHttpRequest'}
        });
        if (retired || pending !== controller) return;
        const data = await response.json().catch(() => null);
        if (retired || pending !== controller) return;
        // The clinic filter localizes changed-context responses, but not missing-context responses.
        const access = {dataset:{context:response.status === 403 && data?.error?.message || L.requestDenied, ...pageAccess}};
        const reason = window.StudioAccessMessage(access, response.status, data);
        if (reason || response.redirected || [401,403].includes(response.status)) return retire(reason || L.requestDenied);
        if (controller.signal.aborted || !response.ok || data?.error || !Array.isArray(data?.data)) throw Error();
        if (data.csrf_token && token.content === csrf) token.content = data.csrf_token;
        const total = Number(data.recordsFiltered);
        if (!Number.isSafeInteger(total) || total < 0) throw Error();
        if (page > 1 && (page - 1) * length >= total) {
            page = Math.max(1, Math.ceil(total / length));
            return load();
        }
        render(data.data);
        loaded = true;
        const start = total ? (page - 1) * length + 1 : 0, end = Math.min(total, page * length);
        summary.textContent = total ? L.listSummary.replace('_START_', start).replace('_END_', end).replace('_TOTAL_', total) : L.listSummaryEmpty;
        pageLabel.textContent = String(page);
        paging(false, end >= total);
        feedback.textContent = data.data.length ? L.listReady : L.emptyList;
        window.StudioGrid?.refresh?.(rows.closest('table'));
    } catch {
        if (retired || pending !== controller) return;
        feedback.dataset.failed = 'true';
        feedback.textContent = L.listFailed + (loaded ? ' ' + L.previousResults : '');
        if (document.activeElement === prev || document.activeElement === next) refresh.focus();
        prev.disabled = next.disabled = true;
    } finally {
        clearTimeout(timer);
        if (!retired && pending === controller) {
            pending = null;
            stop();
        }
    }
}
search.addEventListener('input', () => {
    if (retired) return;
    beginUpdate();
    pending = null;
    page = 1;
    debounce = setTimeout(load, 350);
});
for (const field of [sort, size]) field.addEventListener('change', () => { page = 1; load(); });
refresh.addEventListener('click', () => retired ? window.StudioCommand.review() : load());
for (const button of [prev, next]) button.addEventListener('click', () => {
    if (retired || button.disabled || button.getAttribute('aria-disabled') === 'true') return;
    page += button === next ? 1 : -1;
    load();
});
load();
})();
