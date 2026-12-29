/* Reporting presentation uses existing protected GET projection and CSRF POST export only. */
(()=>{'use strict';
const form = document.getElementById('report-filters');
if (!form) return;
const dateRange = form.querySelector('[name=date_range]');
const dateMode = form.querySelector('[name=date_mode]');
const dates = [...form.querySelectorAll('[type=date]')];
const options = form.querySelector('.report-options');
const periodError = document.getElementById('report-period-error');
let retired = false;
let suspended = false;
let generation = 0;
let fallback;
let printing = false;
let printHint;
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
    if (retired || suspended || !validatePeriod(true)) event.preventDefault();
});

// An invalid period renders the correction form without any applied report data.
const node = document.getElementById('reports-ui-config');
if (!node) return;
const c = JSON.parse(node.textContent), L = c.labels;
const access = document.getElementById('report-access');
const workspace = document.querySelector('.reports-workspace');
const panels = [...document.querySelectorAll('.report-detail-panel')];
const states = new Map(panels.map(panel => [panel.dataset.panel, {
    page: 1, version: 0, controller: null, timer: null,
    applied: {size: '100', search: '', sortBy: '', sortDir: 'asc', drill: null},
}]));
// A denial applies to the whole rendered report, including hidden printable pages.
// Reopen at the report root so a former clinic's patient filter is never replayed.
function retire(message, rejectedRequest = null) {
    retired = true;
    ++generation;
    fallback?.remove();
    for (const state of states.values()) {
        state.version++;
        if (state.timer !== null) clearTimeout(state.timer);
        if (state.controller !== rejectedRequest) state.controller?.abort();
        state.retry = null;
    }
    const reader = document.querySelector('.grid-reader');
    if (reader) {
        if (reader.open) reader.close();
        reader.querySelector('p').textContent = '';
    }
    workspace.replaceChildren(access);
    const notice = access.querySelector('p');
    if (message) notice.textContent = message;
    access.hidden = false;
    document.body.style.visibility = '';
    notice.focus();
}
const detailHeaders = {...window.StudioHeaders, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'};
if (!detailHeaders['X-Studio-Context']) return retire(access.dataset.context);
// A record opens separately. Cover even the grid reader and printable panels
// until the original operator, clinic and report permissions are confirmed.
function conceal() {
    if (retired) return;
    ++generation;
    suspended = true;
    fallback?.remove();
    printHint?.remove();
    printHint = null;
    document.body.style.visibility = 'hidden';
}
async function verify(printReport = false) {
    if (retired || document.hidden || printHint) return;
    const current = ++generation;
    fallback?.remove();
    try {
        const response = await fetch(c.verifyUrl, {
            headers: detailHeaders, credentials: 'same-origin', cache: 'no-store',
            redirect: 'manual', signal: AbortSignal.timeout(10000),
        });
        if (current !== generation) return;
        if (response.type === 'opaqueredirect' || response.redirected || [401,403,404,422].includes(response.status)) {
            return retire(response.status === 401 ? access.dataset.session : access.dataset.context);
        }
        if (!response.ok) throw Error();
        const result = await response.json();
        if (current !== generation || document.hidden) return;
        if (result?.context !== detailHeaders['X-Studio-Context'] ||
            (c.finance && !result.finance) || (c.patients && !result.patients)) {
            return retire(access.dataset.context);
        }
    } catch {
        if (current !== generation) return;
        conceal();
        fallback = document.createElement('dialog');
        fallback.className = 'help-dialog';
        fallback.style.visibility = 'visible';
        const retry = document.createElement('button');
        retry.className = 'button primary';
        retry.textContent = L.retry;
        retry.addEventListener('click', () => verify(printReport));
        fallback.addEventListener('cancel', event => event.preventDefault());
        fallback.append(L.verifyFailed, retry);
        document.body.append(fallback);
        fallback.showModal();
        return;
    }
    suspended = false;
    document.body.style.visibility = '';
    if (printReport) {
        printing = true;
        try { print(); } finally { printing = false; }
    }
}
window.addEventListener('pagehide', conceal);
window.addEventListener('pageshow', event => { if (event.persisted) verify(); });
document.addEventListener('visibilitychange', () => document.hidden ? conceal() : verify());
if (document.hidden) conceal();

function updateNotice(panel) {
    if (panel.hidden) return;
    const drill = states.get(panel.dataset.panel).applied.drill;
    for (const row of document.querySelectorAll('[data-report-drill]')) {
        row.setAttribute('aria-pressed', String(row === drill?.source));
    }
    document.querySelector('.report-drill-notice').hidden = !drill;
    document.querySelector('[data-report-drill-label]').textContent = drill ? L.drill + ' · ' + drill.label : '';
}
const money=value=>{const n=Number(value);if(!Number.isFinite(n))return String(value??'');const amount=n.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});return c.currency.position==='after'?amount+' '+c.currency.symbol:c.currency.symbol+amount;};
function active(id) {
    document.querySelectorAll('[data-report-table]').forEach(button => {
        const selected = button.dataset.reportTable === id;
        button.setAttribute('aria-pressed', String(selected));
        button.classList.toggle('primary', selected);
        button.classList.toggle('secondary', !selected);
    });
    panels.forEach(panel => panel.hidden = panel.dataset.panel !== id);
    updateNotice(panels.find(panel => panel.dataset.panel === id));
}
function feedback(panel,text,error=false){const p=panel.querySelector('.report-feedback');p.textContent=text;p.hidden=!text;p.dataset.error=String(error);}
function displayValue(key, raw) {
    const labels = c.valueLabels[key];
    if (labels && Object.hasOwn(labels, raw)) return labels[raw];
    return /amount|balance|total|share|paid/i.test(key) && raw !== '' && Number.isFinite(Number(raw))
        ? money(raw) : String(raw);
}
function render(panel, data, requested) {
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
            const value = displayValue(column.key, record[column.key] ?? '');
            content.textContent = String(value).trim() ? value : (content.tagName === 'A' ? L.open : L.unavailable);
            content.dir = /^[^\p{L}]*[0-9]/u.test(content.textContent) ? 'ltr' : 'auto';
            if (content.tagName === 'A') {
                content.href = record.row_href;
                content.target = '_blank';
                content.rel = 'noopener';
                content.title = L.open;
                if (!content.textContent) content.textContent = L.open;
                else content.setAttribute('aria-label', content.textContent + ' · ' + L.open);
            }
            cell.append(content);
            row.append(cell);
        });
        fragment.append(row);
    }
    panel.querySelector('tbody').replaceChildren(fragment);
    const pager = data.pagination || {}, state = states.get(panel.dataset.panel);
    state.page = pager.page || 1;
    const selection = requested.drill;
    state.applied = {
        size: String(pager.per_page ?? requested.size), search: data.search ?? '',
        sortBy: data.sorting?.sort_by ?? '', sortDir: data.sorting?.sort_dir ?? 'asc', drill: selection,
    };
    panel.querySelector('[data-report-search]').value = state.applied.search;
    panel.querySelector('[data-report-size]').value = state.applied.size;
    updateNotice(panel);
    panel.querySelector('[data-report-page-info]').textContent =
        `${L.showing} ${pager.from ?? 0}–${pager.to ?? 0} ${L.of} ${pager.total_rows ?? rows.length} ${L.rows}`;
    panel.querySelector('[data-report-page]').textContent = `${L.page} ${state.page} ${L.of} ${pager.last_page || 1}`;
    panel.querySelector('[data-report-prev]').disabled = state.page <= 1;
    panel.querySelector('[data-report-next]').disabled = state.page >= (pager.last_page || 1);
    panel.querySelectorAll('th[data-key]').forEach(th => {
        const chosen = th.dataset.key === state.applied.sortBy;
        th.setAttribute('aria-sort', chosen ? (state.applied.sortDir === 'asc' ? 'ascending' : 'descending') : 'none');
        th.querySelector('button').title = chosen ? (state.applied.sortDir === 'asc' ? L.ascending : L.descending) : '';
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
async function load(panel, page = 1, changes = {}) {
    if (retired) return;
    const state = states.get(panel.dataset.panel);
    if (state.timer !== null) {
        clearTimeout(state.timer);
        state.timer = null;
    }
    // A sort or drill during the search debounce must include what the user just typed.
    if (state.draftSearch !== undefined) {
        changes = {search: state.draftSearch, ...changes};
        page = 1;
    }
    // Keep a pending chart selection if typing interrupts its request.
    const requested = {...state.applied, ...state.pending, ...changes};
    state.pending = requested;
    state.controller?.abort();
    const controller = state.controller = new AbortController();
    const version = ++state.version;
    const url = new URL(c.detailUrl, location.origin);
    for (const [key, value] of Object.entries(c.filters)) url.searchParams.set(key, value);
    url.searchParams.set('table_id', panel.dataset.panel);
    url.searchParams.set('page', String(page));
    url.searchParams.set('per_page', requested.size);
    url.searchParams.set('q', requested.search);
    if (requested.sortBy) {
        url.searchParams.set('sort_by', requested.sortBy);
        url.searchParams.set('sort_dir', requested.sortDir);
    }
    const selection = requested.drill;
    if (selection) {
        url.searchParams.set('drill_table', selection.table);
        url.searchParams.set('drill_query', selection.query);
    }
    panel.querySelector('[data-report-retry]').hidden = true;
    feedback(panel, L.loading);
    panel.setAttribute('aria-busy', 'true');
    try {
        const response = await fetch(url, {
            credentials: 'same-origin', signal: controller.signal, cache: 'no-store',
            headers: detailHeaders,
        });
        if (version !== state.version) return;
        if (response.redirected || [401, 403, 404].includes(response.status)) {
            // Clear immediately, even if the error body is delayed or unreadable.
            retire(response.status === 401 ? access.dataset.session : '', controller);
            const result = await response.json().catch(() => null);
            const reason = window.StudioAccessMessage?.(access, response.status, result);
            if (reason) access.querySelector('p').textContent = reason;
            return;
        }
        const data = await response.json();
        if (version !== state.version) return;
        if (response.status === 422 && data?.error?.code === 'tenant_context_missing') {
            return retire(access.dataset.context);
        }
        if (!response.ok || !data.table || !Array.isArray(data.rows)) throw Error();
        if (data.table.id !== panel.dataset.panel || !data.pagination ||
            (data.drill?.query ?? '') !== (selection?.query ?? '')) throw Error();
        const previous = state.applied.drill;
        render(panel, data, requested);
        delete state.draftSearch;
        if (previous && !selection && !panel.hidden) previous.source.focus();
        feedback(panel, '');
    } catch (error) {
        if (error.name === 'AbortError' || version !== state.version) return;
        state.retry = () => load(panel, page, requested);
        panel.querySelector('[data-report-retry]').hidden = false;
        feedback(panel, L.failed, true);
    } finally {
        if (version === state.version) {
            state.pending = null;
            panel.removeAttribute('aria-busy');
        }
    }
}
for (const panel of panels) {
    const state = states.get(panel.dataset.panel);
    const search = panel.querySelector('[data-report-search]');
    const size = panel.querySelector('[data-report-size]');
    panel.querySelector('[data-report-retry]').addEventListener('click', () => state.retry?.());
    search.addEventListener('input', () => {
        state.draftSearch = search.value;
        state.controller?.abort();
        state.version++;
        panel.querySelector('[data-report-retry]').hidden = true;
        clearTimeout(state.timer);
        state.timer = setTimeout(() => load(panel, 1, {search: search.value}), 300);
    });
    search.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.isComposing || event.defaultPrevented) return;
        event.preventDefault();
        load(panel, 1, {search: search.value});
    });
    size.addEventListener('change', () => load(panel, 1, {size: size.value}));
    panel.querySelector('[data-report-prev]').addEventListener('click', () => load(panel, Math.max(1, state.page - 1)));
    panel.querySelector('[data-report-next]').addEventListener('click', () => load(panel, state.page + 1));
    panel.querySelectorAll('[data-sort]').forEach(button => button.addEventListener('click', () => {
        const sortBy = button.dataset.sort;
        const sortDir = state.applied.sortBy === sortBy && state.applied.sortDir === 'asc' ? 'desc' : 'asc';
        return load(panel, 1, {sortBy, sortDir});
    }));
}
document.querySelectorAll('[data-report-table]').forEach(button => button.addEventListener('click', () => {
    const id = button.dataset.reportTable;
    active(id);
    load(panels.find(panel => panel.dataset.panel === id), states.get(id).page);
}));
document.querySelectorAll('[data-report-drill]').forEach(button => button.addEventListener('click', () => {
    const panel = panels.find(p => p.dataset.panel === button.dataset.reportDrill);
    if (!panel) return;
    const state = states.get(panel.dataset.panel);
    const drill = {
        table: panel.dataset.panel, query: button.dataset.query, label: button.querySelector('span').textContent,
        source: button, returnPage: state.applied.drill?.returnPage ?? state.page,
    };
    active(drill.table);
    load(panel, 1, {drill});
    panel.querySelector('h3').focus({preventScroll:true});
    panel.scrollIntoView({block:'start', behavior:matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
}));
document.querySelector('[data-report-clear]')?.addEventListener('click', () => {
    const panel = panels.find(p => !p.hidden);
    if (!panel) return;
    const {drill} = states.get(panel.dataset.panel).applied;
    if (drill) return load(panel, drill.returnPage, {drill: null});
});
// Keep the report, applied filters, scroll and focus in the original tab.
workspace.addEventListener('click', event => {
    const row = event.target.closest('tr[data-href]');
    if (!row?.dataset.href || event.defaultPrevented || event.button !== 0 ||
        event.target.closest('a,button,input,select,textarea') || String(getSelection()).trim()) return;
    row.querySelector('a[href]')?.click();
});
function requestPrint() {
    if (!suspended) return verify(true);
}
document.querySelector('[data-report-print]').addEventListener('click', requestPrint);
document.addEventListener('keydown', event => {
    if (!event.defaultPrevented && (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'p') {
        event.preventDefault();
        requestPrint();
    }
});
// Browser menu printing cannot wait for an asynchronous permission check.
window.addEventListener('beforeprint', () => {
    if (printing || retired || printHint) return;
    conceal();
    printHint = document.createElement('p');
    printHint.style.visibility = 'visible';
    printHint.textContent = L.printCheck;
    document.body.append(printHint);
});
window.addEventListener('afterprint', () => {
    if (!printHint) return;
    printHint.remove();
    printHint = null;
    verify();
});
document.querySelectorAll('[data-report-export]').forEach(button => button.addEventListener('click', () => {
    if (retired || suspended) return;
    // The picker can temporarily clear patient_id while the user drafts another search.
    const values = {
        ...c.filters,
        format: button.dataset.reportExport,
        rendered_context: window.StudioHeaders['X-Studio-Context'],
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
