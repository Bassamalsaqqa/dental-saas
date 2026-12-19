/* Reporting presentation uses existing protected GET projection and CSRF POST export only. */
(()=>{'use strict';
const form = document.getElementById('report-filters');
if (!form) return;
const dateRange = form.querySelector('[name=date_range]');
const dateMode = form.querySelector('[name=date_mode]');
const dates = [...form.querySelectorAll('[type=date]')];
const options = form.querySelector('.report-options');
const periodError = document.getElementById('report-period-error');
function validatePeriod(focus = false) {
    const invalid = dates.filter(input => dateMode.value === 'custom' && (!input.value || !input.validity.valid));
    periodError.hidden = invalid.length === 0;
    for (const input of dates) {
        if (invalid.includes(input)) {
            input.setAttribute('aria-invalid', 'true');
            input.setAttribute('aria-describedby', periodError.id);
        } else {
            input.removeAttribute('aria-invalid');
            input.removeAttribute('aria-describedby');
        }
    }
    if (invalid.length && focus) {
        options.open = true;
        invalid[0].focus();
    }
    return !invalid.length;
}
function useCustomDates() {
    dateMode.value = 'custom';
    dateRange.value = '';
    dates.forEach(input => input.required = true);
    if (!periodError.hidden) validatePeriod();
}
dateRange.addEventListener('change', () => {
    if (!dateRange.value) {
        options.open = true;
        useCustomDates();
        return;
    }
    dateMode.value = 'relative';
    for (const input of dates) {
        input.required = false;
        input.value = '';
    }
    validatePeriod();
});
for (const input of dates) {
    input.addEventListener('input', useCustomDates);
    input.addEventListener('change', useCustomDates);
    input.addEventListener('invalid', event => {
        event.preventDefault();
        useCustomDates();
        validatePeriod(true);
    });
    input.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.isComposing || event.defaultPrevented) return;
        event.preventDefault();
        form.requestSubmit();
    });
}
form.addEventListener('submit', event => {
    if (!validatePeriod(true)) event.preventDefault();
});

// An invalid period renders the correction form without any applied report data.
const node=document.getElementById('reports-ui-config');if(!node)return;const c=JSON.parse(node.textContent),L=c.labels,panels=[...document.querySelectorAll('.report-detail-panel')],states=new Map(panels.map(p=>[p.dataset.panel,{page:1,sortBy:'',sortDir:'asc',version:0,controller:null}]));let drill=null;
const money=value=>{const n=Number(value);if(!Number.isFinite(n))return String(value??'');const amount=n.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});return c.currency.position==='after'?amount+' '+c.currency.symbol:c.currency.symbol+amount;};
function active(id) {
    document.querySelectorAll('[data-report-table]').forEach(button => {
        const selected = button.dataset.reportTable === id;
        button.setAttribute('aria-pressed', String(selected));
        button.classList.toggle('primary', selected);
        button.classList.toggle('secondary', !selected);
    });
    panels.forEach(panel => panel.hidden = panel.dataset.panel !== id);
    document.querySelector('.report-drill-notice').hidden = drill?.table !== id;
}
function feedback(panel,text,error=false){const p=panel.querySelector('.report-feedback');p.textContent=text;p.hidden=!text;p.dataset.error=String(error);}
function displayValue(key, raw) {
    const labels = c.valueLabels[key];
    if (labels && Object.hasOwn(labels, raw)) return labels[raw];
    return /amount|balance|total|share|paid/i.test(key) && raw !== '' && Number.isFinite(Number(raw))
        ? money(raw) : String(raw);
}
function render(panel, data, selection) {
    const columns = data.table.columns || [], rows = data.rows;
    const fragment = document.createDocumentFragment();
    if (!rows.length) {
        const row = document.createElement('tr'), cell = document.createElement('td');
        cell.colSpan = columns.length;
        cell.textContent = L.empty;
        row.append(cell);
        fragment.append(row);
    }
    for (const record of rows) {
        const row = document.createElement('tr');
        if (record.row_href) row.dataset.href = record.row_href;
        columns.forEach((column, index) => {
            const cell = document.createElement('td');
            const content = document.createElement(index === 0 && record.row_href ? 'a' : 'span');
            if (content.tagName === 'A') content.href = record.row_href;
            content.textContent = displayValue(column.key, record[column.key] ?? '');
            cell.append(content);
            row.append(cell);
        });
        fragment.append(row);
    }
    panel.querySelector('tbody').replaceChildren(fragment);
    const pager = data.pagination || {}, state = states.get(panel.dataset.panel);
    state.page = pager.page || 1;
    panel.querySelector('[data-report-page-info]').textContent =
        `${L.showing} ${pager.from ?? 0}–${pager.to ?? 0} ${L.of} ${pager.total_rows ?? rows.length} ${L.rows}`;
    panel.querySelector('[data-report-page]').textContent = `${L.page} ${state.page} ${L.of} ${pager.last_page || 1}`;
    panel.querySelector('[data-report-prev]').disabled = state.page <= 1;
    panel.querySelector('[data-report-next]').disabled = state.page >= (pager.last_page || 1);
    panel.querySelectorAll('th[data-key]').forEach(th => {
        const chosen = th.dataset.key === state.sortBy;
        th.setAttribute('aria-sort', chosen ? (state.sortDir === 'asc' ? 'ascending' : 'descending') : 'none');
        th.querySelector('button').title = chosen ? (state.sortDir === 'asc' ? L.ascending : L.descending) : '';
    });

    // Keep each printed page tied to its last successful response, even during edits or retries.
    const context = [];
    if (selection && data.drill?.query === selection.query) context.push(`${L.drill} · ${selection.label}`);
    const search = data.search?.trim();
    if (search) context.push(`${L.search} · \u2068${search}\u2069`);
    const sort = columns.find(column => column.key === data.sorting?.sort_by);
    if (sort) context.push(`${sort.label} · ${data.sorting.sort_dir === 'desc' ? L.descending : L.ascending}`);
    panel.querySelector('[data-report-print-context]').textContent = context.join(' | ');
}
async function load(panel, page = 1) {
    const state = states.get(panel.dataset.panel);
    state.controller?.abort();
    state.controller = new AbortController();
    const version = ++state.version;
    const url = new URL(c.detailUrl, location.origin);
    for (const [key, value] of Object.entries(c.filters)) url.searchParams.set(key, value);
    url.searchParams.set('table_id', panel.dataset.panel);
    url.searchParams.set('page', String(page));
    url.searchParams.set('per_page', panel.querySelector('[data-report-size]').value);
    url.searchParams.set('q', panel.querySelector('[data-report-search]').value);
    if (state.sortBy) {
        url.searchParams.set('sort_by', state.sortBy);
        url.searchParams.set('sort_dir', state.sortDir);
    }
    const selection = drill?.table === panel.dataset.panel ? drill : null;
    if (selection) {
        url.searchParams.set('drill_table', selection.table);
        url.searchParams.set('drill_query', selection.query);
    }
    feedback(panel, L.loading);
    panel.setAttribute('aria-busy', 'true');
    try {
        const response = await fetch(url, {credentials: 'same-origin', signal: state.controller.signal});
        if (version !== state.version) return;
        // The initial HTML also contains the printable summary and other detail pages.
        // Clear it on lost access and let the server render the permitted workspace.
        if (response.redirected || [401, 403, 404].includes(response.status)) {
            document.querySelector('.reports-workspace').replaceChildren();
            location.reload();
            return;
        }
        const data = await response.json();
        if (!response.ok || !data.table || !Array.isArray(data.rows)) throw Error();
        if (version !== state.version) return;
        render(panel, data, selection);
        feedback(panel, '');
    } catch (error) {
        if (error.name === 'AbortError' || version !== state.version) return;
        feedback(panel, L.failed, true);
    } finally {
        if (version === state.version) panel.removeAttribute('aria-busy');
    }
}
for(const panel of panels){let timer;panel.querySelector('[data-report-search]').addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>load(panel,1),300);});panel.querySelector('[data-report-size]').addEventListener('change',()=>load(panel,1));panel.querySelector('[data-report-prev]').addEventListener('click',()=>load(panel,Math.max(1,states.get(panel.dataset.panel).page-1)));panel.querySelector('[data-report-next]').addEventListener('click',()=>load(panel,states.get(panel.dataset.panel).page+1));panel.querySelectorAll('[data-sort]').forEach(button=>button.addEventListener('click',()=>{const state=states.get(panel.dataset.panel),key=button.dataset.sort;state.sortDir=state.sortBy===key&&state.sortDir==='asc'?'desc':'asc';state.sortBy=key;load(panel,1);}));}
document.querySelectorAll('[data-report-table]').forEach(button => button.addEventListener('click', () => {
    const id = button.dataset.reportTable;
    active(id);
    load(panels.find(panel => panel.dataset.panel === id), states.get(id).page);
}));
document.querySelectorAll('[data-report-drill]').forEach(button => button.addEventListener('click', () => {
    const panel = panels.find(p => p.dataset.panel === button.dataset.reportDrill);
    if (!panel) return;
    drill = {table:panel.dataset.panel, query:button.dataset.query, label:button.querySelector('span').textContent};
    active(drill.table);
    document.querySelector('[data-report-drill-label]').textContent = L.drill + ' · ' + drill.label;
    load(panel, 1);
    panel.scrollIntoView({block:'start', behavior:matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
}));
document.querySelector('[data-report-clear]')?.addEventListener('click', () => {
    drill = null;
    document.querySelector('.report-drill-notice').hidden = true;
    const panel = panels.find(p => !p.hidden);
    if (panel) load(panel, 1);
});
document.querySelector('.reports-workspace').addEventListener('click',event=>{const row=event.target.closest('tr[data-href]');if(!row||!row.dataset.href||event.defaultPrevented||event.button!==0||event.target.closest('a,button,input,select,textarea')||String(getSelection()).trim())return;const href=window.workflowContextUrl?window.workflowContextUrl(row.dataset.href):row.dataset.href;if(event.ctrlKey||event.metaKey||event.shiftKey)window.open(href,'_blank','noopener');else location.assign(href);});
document.querySelector('[data-report-print]').addEventListener('click', () => print());
document.querySelectorAll('[data-report-export]').forEach(button => button.addEventListener('click', () => {
    // The picker can temporarily clear patient_id while the user drafts another search.
    const values = {
        ...c.filters,
        format: button.dataset.reportExport,
        [document.querySelector('meta[name=csrf-name]').content]: document.querySelector('meta[name=csrf-token]').content,
    };
    const target = document.createElement('form');
    target.method = 'POST';
    target.action = c.exportUrl;
    target.target = '_blank';
    target.hidden = true;
    for (const [name, value] of Object.entries(values)) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = String(value);
        target.append(input);
    }
    document.body.append(target);
    target.submit();
    target.remove();
}));
// PHP provides the first page already. Fetch only on an explicit table interaction.
})();
