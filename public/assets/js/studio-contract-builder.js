/* Only explicitly confirmed draft changes cross the existing, revision-checked form boundary. */
(() => {
'use strict';
const byId = id => document.getElementById(id);
const config = JSON.parse(byId('contract-builder-config').textContent);
const {ui, conditions, colors, chart, editing, fdi, statuses, positions} = config;
const form = byId('contractForm');
const findings = new Map(chart.rows.map(row => [Number(row.tooth_number), row]));
const original = new Map(findings);
const batch = new Set();
const hits = new Map();
const suppressedSuggestions = new Set();
const total = byId('contractTotalInput');
const submit = byId('save-contract');
const problem = byId('draft-problem');
let items = [];
let manualTotal = false;
let multiple = false;
let saving = false;

function element(tag, text, className) {
    const node = document.createElement(tag);
    if (text != null) node.textContent = text;
    if (className) node.className = className;
    return node;
}

function numberLabel(key) {
    return key + ' · FDI ' + fdi[key];
}

function toothLabel(key) {
    const type = findings.get(key)?.condition_type;
    return ui.tooth + ' ' + numberLabel(key) + ' · ' + (conditions[type] ?? ui.unknown);
}

function updateShape(key) {
    const shape = hits.get(key);
    if (!shape) return;
    const {group, hit, overlay, title} = shape;
    const type = findings.get(key)?.condition_type;
    overlay.setAttribute('fill', type && type !== 'healthy' ? colors[type] : 'transparent');
    title.textContent = toothLabel(key);
    hit.setAttribute('aria-label', title.textContent);
    group.classList.toggle('is-batch-selected', batch.has(key));
    if (multiple) hit.setAttribute('aria-pressed', String(batch.has(key)));
    else hit.removeAttribute('aria-pressed');
}

// The same byte-pinned SVG and native path indices are used by ChartEvidence::preview.
function setupChart() {
    const svg = byId('odontogramSvgWrapper')?.querySelector('svg');
    if (!svg) return;
    for (const group of svg.querySelectorAll('g[id^="tooth-"]')) {
        const key = Number(group.id.slice(6));
        if (!fdi[key]) continue;
        const base = group.querySelectorAll('path,polygon,rect,circle,ellipse')[config.shapes[(key - 1) % 8]];
        if (!base?.hasAttribute('d')) continue;
        const path = name => {
            const node = document.createElementNS(svg.namespaceURI, 'path');
            node.setAttribute('d', base.getAttribute('d'));
            if (base.hasAttribute('transform')) node.setAttribute('transform', base.getAttribute('transform'));
            node.setAttribute('class', name);
            group.append(node);
            return node;
        };
        group.classList.add('tooth-group');
        const overlay = path('tooth-overlay');
        const hit = path('tooth-hit');
        hit.setAttribute('role', 'button');
        hit.setAttribute('tabindex', '-1');
        const title = document.createElementNS(svg.namespaceURI, 'title');
        hit.append(title);
        hit.addEventListener('click', () => activateTooth(key, hit));
        hit.addEventListener('keydown', event => {
            if (event.key === ' ' || event.key === 'Enter') {
                event.preventDefault();
                activateTooth(key, hit);
            }
        });
        hits.set(key, {group, hit, overlay, title});
        updateShape(key);
    }
}

function activateTooth(key, trigger) {
    byId('contract-tooth-choice').value = String(key);
    if (!multiple) return openEditor([key], trigger, false);
    if (batch.has(key)) batch.delete(key);
    else batch.add(key);
    updateShape(key);
    showBatch();
}

function showBatch() {
    byId('batchModeToggleBtn').setAttribute('aria-pressed', String(multiple));
    byId('batchModeToggleBtn').textContent = multiple ? ui.batchOn : ui.batchSelect;
    byId('batchTopControls').hidden = !multiple;
    byId('contract-tooth-open').textContent = multiple ? ui.pickTooth : ui.openTooth;
    byId('batchTopCount').textContent = ui.selected.replace('{count}', String(batch.size)) +
        (batch.size ? ' · ' + Array.from(batch).join(', ') : '');
    byId('batchApplyBtn').disabled = byId('batchClearBtn').disabled = !batch.size;
}

function setMultiple(enabled) {
    multiple = enabled;
    batch.clear();
    for (const key of hits.keys()) updateShape(key);
    showBatch();
}

function openEditor(keys, trigger, many) {
    const scope = many ? 'batch' : 'tooth';
    const dialog = byId(scope + 'Modal');
    const editor = byId(scope + 'Form');
    if (!keys.length || dialog.open) return;
    const first = keys[0];
    const current = many ? null : findings.get(first);
    editor.reset();
    const status = editor.elements.treatment_status;
    status.querySelector('[data-retain]')?.remove();
    for (const input of editor.elements) {
        if (!input.name) continue;
        input.value = current?.[input.name] ?? (!current && input.name === 'treatment_status' ? 'pending' : '');
    }
    const legacyStatus = current && !Object.hasOwn(statuses, current.treatment_status);
    if (legacyStatus) {
        const keep = new Option(ui.keepStatus + ' · ' + (current.treatment_status || ui.unknown), 'keep');
        keep.dataset.retain = '';
        status.append(keep);
        status.value = keep.value;
    }
    byId(scope + '-selection').textContent = keys.map(numberLabel).join(', ');
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        const target = trigger.isConnected && !trigger.disabled ? trigger
            : many ? byId('batchModeToggleBtn') : document.querySelector('[data-edit-tooth="' + first + '"]');
        target.focus({preventScroll:true});
        target.scrollIntoView({block:'nearest'});
    }, {once:true});
    editor.onsubmit = event => {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(editor));
        if (legacyStatus && status.value === 'keep') values.treatment_status = current.treatment_status;
        for (const key of keys) {
            findings.set(key, {tooth_number:key, ...values});
            updateShape(key);
        }
        if (many) setMultiple(false);
        renderChart();
        syncItemsFromConditions(keys);
        dialog.close();
    };
    editor.querySelector('[data-healthy]').onclick = async event => {
        if ((editor.elements.condition_description.value || editor.elements.treatment_notes.value)
            && !await window.StudioDialogs?.confirm(ui.markConfirm, {
                title:event.currentTarget.textContent, subject:keys.map(numberLabel).join(', '), destructive:true
            })) return;
        if (!dialog.open) return;
        editor.elements.condition_type.value = 'healthy';
        editor.elements.treatment_status.value = 'completed';
        editor.elements.condition_description.value = '';
        editor.elements.treatment_notes.value = '';
        editor.querySelector('[type="submit"]').focus();
    };
    dialog.showModal();
}

function chartValue(text) {
    return (text ?? '').replace(/\r\n?/g, '\n');
}

function renderChart() {
    const changed = [];
    const list = byId('teethTableBody');
    if (!list) return;
    list.replaceChildren();
    for (const [key, row] of [...findings].sort(([a],[b]) => a - b)) {
        const before = original.get(key);
        if (!before || ['condition_type','condition_description','treatment_notes','treatment_status']
            .some(name => chartValue(row[name]) !== chartValue(before[name]))) changed.push(row);
        const item = element('li');
        const head = element('div', null, 'contract-finding-head');
        const title = element('strong', ui.tooth + ' ');
        title.append(element('bdi', numberLabel(key)));
        const edit = element('button', ui.edit, 'button secondary');
        edit.type = 'button';
        edit.dataset.editTooth = String(key);
        edit.setAttribute('aria-label', ui.edit + ' · ' + toothLabel(key));
        edit.addEventListener('click', () => openEditor([key], edit, false));
        head.append(title, edit);
        const label = element('div', positions[Math.floor((key - 1) / 8)] + ' · ');
        label.append(element('strong', conditions[row.condition_type] ?? ui.unknown));
        const status = Object.hasOwn(statuses, row.treatment_status) ? statuses[row.treatment_status] : ui.unknown;
        label.append(' · ', element('bdi', status));
        item.append(head, label);
        for (const [name, field] of [['condition_description',ui.description],['treatment_notes',ui.treatmentNotes]]) {
            if (!row[name]) continue;
            const p = element('p', field + ' · ');
            p.append(element('bdi', row[name]));
            item.append(p);
        }
        list.append(item);
    }
    if (!findings.size && chart.state !== 'image') list.append(element('li', ui.noConditions));
    byId('conditionsSummary').textContent = findings.size ? '(' + findings.size + ')' : '';
    byId('odontogramJson').value = JSON.stringify(editing ? changed : Array.from(findings.values()));
    const drawing = byId('contract-drawing');
    if (drawing) {
        drawing.hidden = !changed.length;
        const input = drawing.querySelector('input');
        input.required = Boolean(changed.length);
        // Acknowledgement always applies to the current selection of changes.
        input.checked = false;
    }
}

function normalizeItems() {
    items = config.items.map(item => ({
        id:item.id, source:'persisted', oldZero:String(item.qty) === '0',
        code:item.procedure_code ?? '', tooth:String(item.tooth_no ?? ''),
        description:item.description ?? '', qty:String(item.qty), price:String(item.price)
    }));
}

// A missing line in a saved agreement is deliberate. Suggest once for a newly recorded tooth.
// Never edit a stored item or replace a suggestion the user changed or removed.
function syncItemsFromConditions(keys) {
    for (const key of keys) {
        const tooth = String(key);
        const condition = findings.get(key)?.condition_type;
        const existing = items.find(item => item.tooth === tooth);
        if (!condition || condition === 'healthy') {
            items = items.filter(item => item.source !== 'auto' || item.tooth !== tooth);
            continue;
        }
        const description = conditions[condition] + ' · ' + ui.tooth + ' ' + tooth;
        if (existing?.source === 'auto') existing.description = description;
        else if (!existing && !suppressedSuggestions.has(tooth) && (!editing || !original.has(key))) {
            items.push({source:'auto', id:'', code:'', tooth, description, qty:'1', price:'0.00'});
        }
    }
    renderItems();
}

function renderItems() {
    if (!correction.hidden) clearCorrection();
    const list = byId('itemsBody');
    list.replaceChildren();
    if (!items.length) list.append(element('p', ui.noItems));
    items.forEach((item, index) => {
        const group = element('fieldset', null, 'contract-line');
        const itemLabel = ui.item + ' ' + (index + 1);
        group.append(element('legend', itemLabel, 'sr-only'));
        const id = element('input');
        id.type = 'hidden';
        id.name = 'items[' + index + '][id]';
        id.value = item.id;
        group.append(id);
        const fields = [
            ['code', ui.code, 50], ['tooth', ui.tooth, 10], ['description', ui.description, 255],
            ['qty', ui.quantity], ['price', ui.price]
        ];
        for (const [key, label, limit] of fields) {
            const entry = element('div', null, 'form-field contract-line-' + key);
            const multiline = key === 'description' || /[\r\n]/.test(item[key]);
            const input = element(multiline ? 'textarea' : 'input');
            input.name = 'items[' + index + '][' + key + ']';
            input.id = 'contract-' + index + '-' + key;
            const caption = element('label', label);
            caption.htmlFor = input.id;
            if (limit) {
                if (multiline) input.rows = 1;
                input.maxLength = limit;
                input.dir = 'auto';
            } else {
                const integer = key === 'qty';
                input.type = 'number';
                input.dir = 'ltr';
                input.step = integer ? '1' : '0.01';
                input.min = integer && !item.oldZero ? '1' : '0';
                input.max = integer ? '2147483647' : '99999999.99';
                input.inputMode = integer ? 'numeric' : 'decimal';
                input.required = true;
            }
            input.value = item[key];
            input.addEventListener('input', () => {
                if (item.source === 'auto') item.source = 'manual';
                if (key === 'tooth' && item.tooth) suppressedSuggestions.add(item.tooth);
                item[key] = input.value;
                if (!limit) updateTotal();
            });
            entry.append(caption, input);
            group.append(entry);
        }
        const remove = element('button', ui.remove, 'button secondary');
        remove.type = 'button';
        remove.setAttribute('aria-label', ui.remove + ' ' + (index + 1));
        remove.addEventListener('click', () => {
            if (item.id) {
                id.name = 'removed_item_ids[]';
                byId('contractRemovedItems').append(id);
            }
            if (item.tooth) suppressedSuggestions.add(item.tooth);
            items.splice(index, 1);
            renderItems();
            (byId('contract-' + Math.min(index, items.length - 1) + '-code') ?? byId('addItemBtn')).focus();
        });
        group.append(remove);
        list.append(group);
    });
    updateTotal();
}

function itemSum() {
    let cents = 0;
    for (const {qty, price, oldZero} of items) {
        if (!/^\d+(?:\.0+)?$/.test(qty) || (!oldZero && Number(qty) < 1)
            || Number(qty) > 2147483647 || !/^\d+(?:\.\d{1,2})?$/.test(price)) return null;
        cents += Number(qty) * Math.round(Number(price) * 100);
        if (!Number.isSafeInteger(cents)) return null;
    }
    return (cents / 100).toFixed(2);
}

function updateTotal() {
    const sum = itemSum();
    byId('itemTotal').textContent = sum === null ? '—' : sum + ' ' + byId('contract-currency').value;
    if (!manualTotal && sum !== null) total.value = sum;
    const differs = sum !== null && Number(total.value) !== Number(sum);
    byId('useItemTotal').hidden = !manualTotal || sum === null;
    byId('contract-override').hidden = !differs || !total.value;
}

const correction = problem.querySelector('[data-correct-line]');
const reconciliation = problem.querySelector('[data-reconcile-draft]');
correction.addEventListener('click', event => {
    const input = byId(correction.hash.slice(1));
    if (!input || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    input.focus({preventScroll:true});
    input.scrollIntoView({block:'center'});
});
function clearCorrection() {
    const input = byId(correction.hash.slice(1));
    if (input) {
        input.removeAttribute('aria-invalid');
        input.removeAttribute('aria-describedby');
    }
    correction.hidden = true;
    correction.removeAttribute('href');
}
function showFailure(message, blocked, field) {
    form.inert = false;
    form.removeAttribute('aria-busy');
    submit.disabled = blocked;
    submit.textContent = submit.dataset.label;
    problem.querySelector('p').textContent = message;
    clearCorrection();
    const input = field && byId(field);
    if (input && input.form === form && input.type === 'number') {
        correction.href = '#' + input.id;
        correction.hidden = false;
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', 'draft-problem');
    }
    if (reconciliation) reconciliation.hidden = !blocked || !problem.querySelector('[data-check-clinic]').hidden;
    problem.hidden = false;
    problem.focus();
}

// Keep the same form and its revision after a rejection or a lost acknowledgement.
// An ambiguous result must be reviewed. Never resend in the background.
async function submitDraft(event) {
    event.preventDefault();
    if (saving || submit.disabled) return;
    clearCorrection();
    const data = new FormData(form);
    saving = true;
    problem.hidden = true;
    submit.textContent = ui.saving;
    submit.disabled = true;
    form.inert = true;
    form.setAttribute('aria-busy','true');
    try {
        const response = await fetch(form.action, {
            method:'POST', credentials:'same-origin', redirect:'error', body:data,
            headers:{...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', 'X-Studio-Draft':'1', Accept:'application/json'},
            signal:AbortSignal.timeout(20000)
        });
        const result = await response.json();
        if (response.ok && result.saved === true && typeof result.next === 'string' && result.next) {
            const next = new URL(result.next, location.href);
            if (next.origin === location.origin && next.pathname !== location.pathname) {
                form.dispatchEvent(new Event('studio:form-saved'));
                location.assign(next.href);
                return;
            }
        }
        if (response.status === 403 && result?.error?.code === 'tenant_context_changed') {
            problem.querySelector('[data-check-clinic]').hidden = false;
            showFailure(problem.dataset.contextChanged, true);
            return;
        }
        if ([409,422].includes(response.status) && result.saved === false && result.message) {
            showFailure(result.message, response.status === 409, result.field);
            return;
        }
    } catch { /* No proof was received. The original content remains in this editor. */ }
    finally { saving = false; }
    showFailure(editing ? ui.pendingSave : ui.createUnconfirmed, true);
}

if (byId('contract-tooth-open')) {
    setupChart();
    byId('contract-tooth-open').addEventListener('click', event => {
        activateTooth(Number(byId('contract-tooth-choice').value), event.currentTarget);
    });
    byId('batchModeToggleBtn').addEventListener('click', () => setMultiple(!multiple));
    byId('batchApplyBtn').addEventListener('click', event => openEditor([...batch], event.currentTarget, true));
    byId('batchClearBtn').addEventListener('click', () => {
        setMultiple(true);
        byId('contract-tooth-choice').focus();
    });
    byId('batchExitBtn').addEventListener('click', () => {
        setMultiple(false);
        byId('batchModeToggleBtn').focus();
    });
    renderChart();
}
normalizeItems();
manualTotal = editing && Number(total.value) !== Number(itemSum());
syncItemsFromConditions(editing ? [] : [...findings.keys()]);
byId('addItemBtn').addEventListener('click', () => {
    items.push({source:'manual', id:'', code:'', tooth:'', description:'', qty:'1', price:'0.00'});
    renderItems();
    byId('contract-' + (items.length - 1) + '-code').focus();
});
total.addEventListener('input', () => { manualTotal = true; updateTotal(); });
byId('contract-currency').addEventListener('change', updateTotal);
byId('useItemTotal').addEventListener('click', () => {
    manualTotal = false;
    updateTotal();
    total.focus();
});
form.addEventListener('input', event => {
    if (!correction.hidden && correction.hash === '#' + event.target.id) {
        clearCorrection();
        problem.hidden = true;
    }
});
submit.dataset.label = submit.textContent;
submit.disabled = chart.state === 'unavailable';
form.addEventListener('submit', submitDraft);
window.addEventListener('pageshow', event => {
    if (event.persisted && problem.hidden && (submit.disabled || saving) && chart.state !== 'unavailable') {
        showFailure(editing ? ui.pendingSave : ui.createUnconfirmed, true);
    }
});
})();
