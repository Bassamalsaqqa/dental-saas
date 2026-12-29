/* Existing tooth keys, shapes and display numbers come from ChartEvidence. */
'use strict';
const chart = JSON.parse(document.getElementById('chart-data').textContent);
const {patientId, examinationId, odontogramData, conditionTypes, conditionColors, nativeShapes, labels, canEdit} = chart;
const svgNS = 'http://www.w3.org/2000/svg';
const toothGroups = new Map();
const toothOverlays = new Map();
const toothOutlines = new Map();
const toothHits = new Map();
let activeTooth = null;
let tooltipEl = null;
let batchModeEnabled = false;
const batchSelectedTeeth = new Set();
let chartBusy = false;
let chartNeedsRefresh = false;
const unconfirmedTeeth = new Set();

document.addEventListener('DOMContentLoaded', () => {
    setupSvgOdontogram();
    initializeOdontogram();
    attachModalBehavior();
    attachChartHandlers();
    updateBatchUi();
});

function getFdiNumber(key) {
    return chart.secondary[Number(key) - 1];
}

function setOutlineVisible(toothNumber, visible) {
    const outline = toothOutlines.get(toothNumber);
    if (!outline) {
        return;
    }
    outline.style.opacity = visible ? '0.9' : '0';
}

function isToothBatchSelected(toothNumber) {
    return batchSelectedTeeth.has(parseInt(toothNumber, 10));
}

function syncBatchToothVisual(toothNumber) {
    const tooth = parseInt(toothNumber, 10);
    const group = toothGroups.get(tooth);
    if (!group) {
        return;
    }
    const selected = isToothBatchSelected(tooth);
    toothHits.get(tooth)?.setAttribute('aria-pressed', String(selected));
    group.classList.toggle('is-batch-selected', selected);
    if (selected) {
        setOutlineVisible(tooth, true);
    } else if (!group.classList.contains('is-hover') && !group.classList.contains('is-selected')) {
        setOutlineVisible(tooth, false);
    }
}

function updateBatchUi() {
    if (!canEdit) return;
    const toggleBtn = document.getElementById('batchModeToggleBtn');
    const toggleText = document.getElementById('batchModeToggleText');
    const topControls = document.getElementById('batchTopControls');
    const countEl = document.getElementById('batchTopCount');
    const applyBtn = document.getElementById('batchApplyBtn');
    const count = batchSelectedTeeth.size;
    const locked = chartBusy || chartNeedsRefresh;
    for (const tooth of unconfirmedTeeth) {
        if (!batchSelectedTeeth.has(tooth)) unconfirmedTeeth.delete(tooth);
    }
    document.getElementById('chartReviewSelection').hidden = !unconfirmedTeeth.size || locked;
    for (const id of ['batchModeToggleBtn', 'batchClearBtn', 'batchExitBtn']) {
        document.getElementById(id).disabled = locked;
    }

    toggleBtn.setAttribute('aria-pressed', String(batchModeEnabled));
    toggleText.textContent = batchModeEnabled ? labels.chartBatchOn : labels.chartBatchSelect;
    topControls.classList.toggle('hidden', !batchModeEnabled);
    countEl.textContent = count + ' ' + labels.chartSelected;
    applyBtn.disabled = !count || locked || Boolean(unconfirmedTeeth.size);
}

function clearBatchSelection() {
    if (chartBusy || chartNeedsRefresh) return;
    Array.from(batchSelectedTeeth).forEach(tooth => {
        batchSelectedTeeth.delete(tooth);
        syncBatchToothVisual(tooth);
    });
    updateBatchUi();
}

function toggleBatchMode(forceState = null) {
    if (!canEdit) return;
    if (chartBusy || chartNeedsRefresh) return;
    const shouldEnable = forceState === null ? !batchModeEnabled : !!forceState;
    if (shouldEnable === batchModeEnabled) {
        return;
    }

    batchModeEnabled = shouldEnable;
    if (batchModeEnabled) {
        closeToothModal();
        toothHits.forEach(hit => hit.setAttribute('aria-pressed', 'false'));
    } else {
        clearBatchSelection();
        closeBatchModal();
        toothHits.forEach(hit => hit.removeAttribute('aria-pressed'));
    }
    updateBatchUi();
}

function toggleBatchTooth(toothNumber) {
    const tooth = parseInt(toothNumber, 10);
    if (chartBusy || chartNeedsRefresh || !batchModeEnabled || !tooth) {
        return;
    }
    if (batchSelectedTeeth.has(tooth)) {
        batchSelectedTeeth.delete(tooth);
    } else {
        batchSelectedTeeth.add(tooth);
    }
    syncBatchToothVisual(tooth);
    updateBatchUi();
}

function createTooltip() {
    const el = document.createElement('div');
    el.id = 'odontogramTooltip';
    el.setAttribute('aria-hidden', 'true');
    document.body.appendChild(el);
    return el;
}

function toothIdentity(toothNumber) {
    return labels.chartTooth + ' ' + toothNumber + ' (FDI ' + getFdiNumber(toothNumber) + ')';
}

function showTooltip(event, toothNumber) {
    if (!tooltipEl) {
        tooltipEl = createTooltip();
    }

    const condition = getConditionForTooth(toothNumber);
    const conditionLabel = conditionTypes?.[condition] || labels.chartUnknown;
    tooltipEl.textContent = `${toothIdentity(toothNumber)} - ${conditionLabel}`;
    tooltipEl.style.opacity = '1';
    moveTooltip(event);
}

function moveTooltip(event) {
    if (!tooltipEl || tooltipEl.style.opacity !== '1') return;
    const target = event.currentTarget.getBoundingClientRect();
    const x = event.clientX ?? target.x + target.width / 2;
    const y = event.clientY ?? target.bottom;
    const top = y + 12 + tooltipEl.offsetHeight <= innerHeight ? y + 12 : target.top - tooltipEl.offsetHeight - 10;
    tooltipEl.style.left = Math.max(6, Math.min(x + 12, innerWidth - tooltipEl.offsetWidth - 6)) + 'px';
    tooltipEl.style.top = Math.max(6, top) + 'px';
}

// The locator and accessible tooth name remain available after the drawing moves.
window.addEventListener('scroll', hideTooltip, {capture:true, passive:true});
window.addEventListener('resize', hideTooltip);
function hideTooltip() {
    if (!tooltipEl) {
        return;
    }
    tooltipEl.style.opacity = '0';
}

function parseToothNumber(element) {
    if (!element) {
        return null;
    }
    const dataTooth = element.dataset?.tooth;
    if (dataTooth) {
        return parseInt(dataTooth, 10);
    }
    const id = element.getAttribute('id') || '';
    const match = id.match(/^tooth-(\d+)$/);
    if (match) {
        return parseInt(match[1], 10);
    }
    return null;
}

function ensureToothControls(group, toothNumber) {
    group.querySelectorAll('.tooth-overlay, .tooth-outline, .tooth-hit').forEach(el => el.remove());
    let overlay = null;
    let outline = null;
    let hit = null;
    const shapes = group.querySelectorAll('path, polygon, rect, circle, ellipse');
    const base = shapes[nativeShapes[(toothNumber - 1) % 8]];
    if (base) {
        shapes.forEach(shape => {
            if (!shape.classList.contains('tooth-hit') && !shape.classList.contains('tooth-overlay') && !shape.classList.contains('tooth-outline')) {
                shape.style.pointerEvents = 'none';
            }
        });

        if (!overlay) {
            overlay = base.cloneNode(true);
            overlay.removeAttribute('id');
            overlay.setAttribute('class', 'tooth-overlay');
            overlay.setAttribute('fill', 'transparent');
            overlay.setAttribute('opacity', '0');
            overlay.style.pointerEvents = 'none';
            group.appendChild(overlay);
        }
        if (!outline) {
            outline = base.cloneNode(true);
            outline.removeAttribute('id');
            outline.setAttribute('class', 'tooth-outline');
            outline.setAttribute('fill', 'none');
            outline.setAttribute('stroke', '#3b82f6');
            outline.setAttribute('stroke-width', '1.5');
            outline.setAttribute('opacity', '0');
            outline.style.pointerEvents = 'none';
            group.appendChild(outline);
        }
        if (!hit) {
            hit = base.cloneNode(true);
            hit.removeAttribute('id');
            hit.setAttribute('class', 'tooth-hit');
            hit.setAttribute('fill', 'transparent');
            hit.setAttribute('opacity', '0');
            hit.style.pointerEvents = 'fill';
            group.appendChild(hit);
        }
    }

    if (hit) {
        hit.style.cursor = 'pointer';
        hit.setAttribute('tabindex', '0');
        hit.setAttribute('role', 'button');
        hit.setAttribute('aria-label', toothIdentity(toothNumber));
    }

    if (overlay) {
        overlay.style.pointerEvents = 'none';
    }
    if (outline) {
        outline.style.pointerEvents = 'none';
    }

    return { overlay, outline, hit };
}

function cacheToothGroups(svg) {
    toothGroups.clear();
    toothOverlays.clear();
    toothOutlines.clear();
    toothHits.clear();

    const groups = Array.from(svg.querySelectorAll('[id^=\"tooth-\"]'))
        .filter(element => (element.tagName || '').toLowerCase().endsWith('g'));
    groups.forEach(group => {
        const toothNumber = parseToothNumber(group);
        if (!toothNumber) {
            return;
        }

        group.classList.add('tooth-group');
        group.dataset.tooth = toothNumber;

        const { overlay, outline, hit } = ensureToothControls(group, toothNumber);

        if (overlay) {
            toothOverlays.set(toothNumber, overlay);
        }
        if (outline) {
            toothOutlines.set(toothNumber, outline);
        }
        if (hit) {
            toothHits.set(toothNumber, hit);
            hit.addEventListener('mouseenter', event => {
                group.classList.add('is-hover');
                setOutlineVisible(toothNumber, true);
                showTooltip(event, toothNumber);
            });
            hit.addEventListener('mousemove', moveTooltip);
            hit.addEventListener('mouseleave', () => {
                group.classList.remove('is-hover');
                if (!group.classList.contains('is-selected') && !group.classList.contains('is-batch-selected')) {
                    setOutlineVisible(toothNumber, false);
                }
                hideTooltip();
            });
            hit.addEventListener('focus', event => {
                group.classList.add('is-hover');
                setOutlineVisible(toothNumber, true);
                showTooltip(event, toothNumber);
            });
            hit.addEventListener('blur', () => {
                group.classList.remove('is-hover');
                if (!group.classList.contains('is-selected') && !group.classList.contains('is-batch-selected')) {
                    setOutlineVisible(toothNumber, false);
                }
                hideTooltip();
            });
            hit.addEventListener('click', () => {
                if (batchModeEnabled) {
                    toggleBatchTooth(toothNumber);
                } else {
                    openToothModal(toothNumber);
                }
            });
            hit.addEventListener('keydown', event => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    if (batchModeEnabled) {
                        toggleBatchTooth(toothNumber);
                    } else {
                        openToothModal(toothNumber);
                    }
                }
            });
        }

        toothGroups.set(toothNumber, group);
    });
}

function setupSvgOdontogram() {
    const wrapper = document.getElementById('odontogramSvgWrapper');
    if (!wrapper) {
        console.warn('Odontogram SVG wrapper not found');
        return;
    }

    const svg = wrapper.querySelector('svg');
    if (!svg) {
        console.warn('Inline odontogram SVG is missing');
        return;
    }

    svg.id = svg.id || 'odontogramSvg';
    svg.removeAttribute('width');
    svg.removeAttribute('height');
    svg.style.width = '100%';
    svg.style.height = 'auto';

    cacheToothGroups(svg);
    // Navigate the original evidence without opening an editor or changing a selection.
    const viewport = wrapper.closest('.chart-svg-scroll');
    if (!viewport || !toothHits.size) return;
    const label = document.createElement('label');
    label.className = 'chart-locator form-field';
    label.textContent = labels.chartTooth;
    const picker = document.createElement('select');
    picker.dir = 'auto';
    picker.add(new Option(labels.chartInteractive, ''));
    for (const [index, position] of chart.positions.entries()) {
        const group = document.createElement('optgroup');
        group.label = position;
        for (let key = index * 8 + 1; key <= (index + 1) * 8; key++) {
            const hit = toothHits.get(key);
            if (!hit) continue;
            group.append(new Option(position + ' · ' + toothIdentity(key), String(key)));
            hit.addEventListener('focus', () => { picker.value = String(key); });
        }
        if (group.childElementCount) picker.append(group);
    }
    picker.addEventListener('change', () => {
        const hit = toothHits.get(Number(picker.value));
        if (!hit) return;
        hit.scrollIntoView({block:'center', inline:'center', behavior:'instant'});
        hit.focus({preventScroll:true});
    });
    label.append(picker);
    viewport.before(label);
}

function initializeOdontogram() {
    toothGroups.forEach((_, toothNumber) => {
        applyToothVisual(toothNumber);
    });

}

function getConditionForTooth(toothNumber) {
    const record = odontogramData.find(t => parseInt(t.tooth_number, 10) === parseInt(toothNumber, 10));
    return record ? record.condition_type : null;
}

function applyToothVisual(toothNumber) {
    const overlay = toothOverlays.get(parseInt(toothNumber, 10));
    if (!overlay) {
        return;
    }

    const condition = getConditionForTooth(toothNumber);
    const label = conditionTypes[condition] || labels.chartUnknown;
    toothHits.get(Number(toothNumber))?.setAttribute('aria-label',
        toothIdentity(toothNumber) + ' · ' + label);
    if (!condition || condition === 'healthy') {
        overlay.setAttribute('opacity', '0');
        overlay.setAttribute('fill', 'transparent');
    } else {
        overlay.setAttribute('fill', conditionColors[condition] || '#6b7280');
        overlay.setAttribute('opacity', '0.28');
    }
}

function updateStats(stats) {
    // Initial counts are server rendered. Refresh them from the same scoped read as the rows.
    if (!stats) return;
    for (const element of document.querySelectorAll('[data-chart-count]')) {
        const value = stats[element.dataset.chartCount];
        if (Number.isInteger(value) && value >= 0) element.textContent = String(value);
    }
}

function setSelectedTooth(toothNumber) {
    if (activeTooth) {
        const previous = toothGroups.get(parseInt(activeTooth, 10));
        previous?.classList.remove('is-selected');
    }

    activeTooth = toothNumber;
    const current = toothGroups.get(parseInt(toothNumber, 10));
    current?.classList.add('is-selected');
}

function clearSelectedTooth() {
    if (!activeTooth) {
        return;
    }
    const tooth = parseInt(activeTooth, 10);
    const current = toothGroups.get(tooth);
    if (current) {
        current.classList.remove('is-selected');
        current.classList.remove('is-hover');
    }
    if (!isToothBatchSelected(tooth)) {
        setOutlineVisible(tooth, false);
    }
    hideTooltip();
    activeTooth = null;
}

function openToothModal(toothNumber) {
    if (chartBusy || chartNeedsRefresh) return;
    if (batchModeEnabled) {
        document.getElementById('batchExitBtn').focus();
        return;
    }

    const modal = document.getElementById('toothModal');
    const modalContent = document.getElementById('modalContent');
    const conditionTypeEl = document.getElementById('condition_type');
    const descriptionEl = document.getElementById('condition_description');
    const notesEl = document.getElementById('treatment_notes');
    const statusEl = document.getElementById('treatment_status');
    const treatmentLink = document.getElementById('createTreatmentForToothLink');

    if (!modal || !modalContent) {
        return;
    }

    const modalNumber = document.getElementById('modalToothNumber');
    const toothInput = document.getElementById('toothNumber');
    modalNumber.textContent = toothNumber + ' (FDI ' + getFdiNumber(toothNumber) + ')';
    document.getElementById('toothPosition').textContent = chart.positions[Math.floor((toothNumber - 1) / 8)];
    toothInput.value = toothNumber;
    if (treatmentLink) {
        const treatmentUrl = new URL(treatmentLink.getAttribute('href'), window.location.origin);
        treatmentUrl.searchParams.set('tooth_number', String(toothNumber));
        treatmentLink.setAttribute('href', treatmentUrl.toString());
    }

    const existingTooth = odontogramData.find(t => parseInt(t.tooth_number, 10) === parseInt(toothNumber, 10));

    document.getElementById('toothSource').textContent = toothSource(existingTooth);
    if (existingTooth) {
        conditionTypeEl.value = existingTooth.condition_type;
        descriptionEl.value = existingTooth.condition_description || '';
        notesEl.value = existingTooth.treatment_notes || '';
        statusEl.value = existingTooth.treatment_status || '';
    } else {
        descriptionEl.value = '';
        notesEl.value = '';
        conditionTypeEl.value = '';
        statusEl.value = '';
    }

    clearChartReview(modal.querySelector('form'));
    modal.querySelector('[data-chart-feedback]').hidden = true;
    hideTooltip();
    modal.showModal();
    modal.querySelector('.chart-modal-panel').scrollTop = 0;
    setSelectedTooth(toothNumber);
}

function closeToothModal() {
    if (chartBusy) return;
    document.getElementById('toothModal').close();
    clearSelectedTooth();
}

function openBatchModal() {
    if (!canEdit) return;
    if (chartBusy || chartNeedsRefresh || unconfirmedTeeth.size || !batchModeEnabled) return;
    const selected = batchSelectedTeeth.size;
    if (selected === 0) return;

    const modal = document.getElementById('batchModal');
    const content = document.getElementById('batchModalContent');
    const countEl = document.getElementById('batchModalCount');
    document.getElementById('batchNumbers').textContent = [...batchSelectedTeeth]
        .map(key => key + ' (FDI ' + getFdiNumber(key) + ')').join(' · ');
    if (!modal || !content) {
        return;
    }
    if (countEl) {
        countEl.textContent = String(selected);
    }
    clearChartReview(modal.querySelector('form'));
    modal.querySelector('[data-chart-feedback]').hidden = true;
    hideTooltip();
    modal.showModal();
    modal.querySelector('.chart-modal-panel').scrollTop = 0;
}

function closeBatchModal() {
    if (chartBusy) return;
    document.getElementById('batchModal')?.close();
}

async function fetchChart() {
    const response = await fetch(chart.readUrl, {
        headers: window.StudioHeaders, cache:'no-store', redirect:'error', signal:AbortSignal.timeout(12000)
    });
    if (!response.ok) throw new Error(labels.chartOutputError);
    const {clinic_id, patient, examination_id, scope, odontogram, stats, tooth_revisions} = await response.json();
    if (clinic_id !== chart.clinicId || patient?.id !== patientId
        || examination_id !== examinationId || scope !== (examinationId ? 'current_visit' : 'current_baseline')
        || !Array.isArray(odontogram)) {
        throw new Error(labels.chartOutputError);
    }
    return {clinic_id, patient, examination_id, scope, odontogram, stats, tooth_revisions};
}

async function exportData(button) {
    document.getElementById('chartExportError').hidden = true;
    button.disabled = true;
    try {
        const {tooth_revisions, ...data} = await fetchChart();
        const blob = new Blob([JSON.stringify(data, null, 2)], {type:'application/json'});
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'odontogram_' + patientId + (examinationId ? '_visit_' + examinationId : '') + '.json';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    } catch (error) {
        const message = document.getElementById('chartExportError');
        message.textContent = labels.chartOutputError;
        message.hidden = false;
    } finally {
        button.disabled = false;
    }
}

async function refreshChart() {
    displayChart(await readChartForEdit());
}

async function readChartForEdit() {
    const data = await fetchChart();
    if (canEdit && !chart.secondary.every((_, i) => {
        const revision = data.tooth_revisions?.[i + 1];
        return typeof revision === 'string' && /^[a-f0-9]{64}$/.test(revision);
    })) {
        throw new Error(labels.chartReadFailed);
    }
    return data;
}

function displayChart(data) {
    chart.toothRevisions = data.tooth_revisions;
    odontogramData.splice(0, odontogramData.length, ...data.odontogram);
    initializeOdontogram();
    updateStats(data.stats);
    const body = document.getElementById('teethTableBody');
    body.replaceChildren();
    const positions = chart.positions;
    if (!odontogramData.length) {
        const cell = body.insertRow().insertCell();
        cell.colSpan = 8;
        cell.textContent = labels.chartNoRecordedConditions;
    }
    for (const row of odontogramData) {
        const key = Number(row.tooth_number);
        const tr = body.insertRow();
        tr.dataset.tooth = key;
        const source = !examinationId ? '' : row.inherited_from_baseline
            ? labels.patient_chart : labels.visit_chart;
        const status = Array.from(document.getElementById('treatment_status').options)
            .find(option => option.value && option.value === row.treatment_status)?.textContent || '—';
        for (const value of [key + ' ' + source, getFdiNumber(key), positions[Math.floor((key-1)/8)],
            conditionTypes[row.condition_type], row.condition_description, row.treatment_notes, status]) {
            const cell = tr.insertCell();
            cell.dir = 'auto';
            cell.style.whiteSpace = 'pre-wrap';
            cell.textContent = value ?? '';
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = canEdit ? labels.editRecord : labels.reviewRecord;
        button.setAttribute('aria-label', button.textContent + ' ' + toothIdentity(key));
        button.addEventListener('click', () => openToothModal(key));
        tr.insertCell().appendChild(button);
    }
}

async function postToothChange(teeth, changes) {
    const payload = new FormData();
    const token = document.querySelector('meta[name="csrf-token"]');
    const name = document.querySelector('meta[name="csrf-name"]').content;
    payload.set(name, token.content);
    payload.set('patient_id', String(patientId));
    payload.set('examination_id', examinationId ? String(examinationId) : '');
    if (teeth.length > 1) payload.set('tooth_count', String(teeth.length));
    teeth.forEach((tooth, index) => {
        const suffix = teeth.length > 1 ? '[' + index + ']' : '';
        payload.set('tooth_number' + suffix, String(tooth));
        payload.set('tooth_revision' + suffix, chart.toothRevisions[tooth] || '');
    });
    if (changes) {
        for (const field of ['condition_type', 'condition_description', 'treatment_notes', 'treatment_status']) {
            payload.set(field, changes.get(field) || '');
        }
    }

    const url = changes ? chart.updateUrl
        : chart.resetUrl;
    try {
        const response = await fetch(url, {
            method: 'POST', body: payload, headers: {...window.StudioHeaders, Accept: 'application/json'},
            redirect: 'error', signal: AbortSignal.timeout(30000)
        });
        if (response.status === 401 || response.status === 403) return 'denied';
        const data = await response.json();
        if (data?.csrf_token) {
            token.content = data.csrf_token;
            for (const field of document.getElementsByName(name)) {
                if (field.type === 'hidden') field.value = token.content;
            }
        }
        if (response.ok && data?.success === true) return changes ? 'saved' : 'removed';
        if (data?.success === false && (response.ok || [400, 422].includes(response.status))) return 'rejected';
        if (response.status === 409 && data?.review_required === true) return 'stale';
        if (response.status === 409 && data?.signed === true) return 'signed';
        if (response.status === 409 && data?.error) return 'conflict';
    } catch {
        // A missing or unreadable response does not establish whether this tooth was written.
    }
    return 'unknown';
}

function updateChartLock() {
    const locked = chartNeedsRefresh || chartBusy;
    for (const button of document.querySelectorAll('#teethTableBody td:last-child button, #odontogramSvgWrapper > button')) {
        button.disabled = locked;
    }
    toothHits.forEach(hit => hit.setAttribute('aria-disabled', String(locked)));
    document.getElementById('chartReload').hidden = !chartNeedsRefresh;
    document.getElementById('chartOutcome').toggleAttribute('data-stale', chartNeedsRefresh);
    updateBatchUi();
}

function focusChartOutcome() {
    // Let the Studio modal adapter restore the original trigger first.
    queueMicrotask(() => requestAnimationFrame(() => {
        document.getElementById(chartNeedsRefresh ? 'chartReload' : 'chartResult').focus();
    }));
}

async function reloadRecordedChart() {
    if (chartBusy || !chartNeedsRefresh) return;
    const button = document.getElementById('chartReload');
    const readResult = document.getElementById('chartReadResult');
    chartBusy = true;
    button.disabled = true;
    readResult.textContent = labels.refreshingList;
    try {
        await refreshChart();
        chartNeedsRefresh = false;
        readResult.textContent = labels.chartReloaded;
    } catch {
        // Keep the confirmed write result and the read-only recovery action together.
        readResult.textContent = labels.chartReadFailed;
    } finally {
        chartBusy = false;
        button.disabled = false;
        updateChartLock();
        focusChartOutcome();
    }
}

function setReviewRequired(form, required) {
    form.querySelector('[data-chart-review]').hidden = !required;
    if (!canEdit) return;
    for (const button of form.querySelectorAll('button[type=submit], button[onclick*="reset" i]')) {
        button.disabled = required;
    }
}

function clearChartReview(form) {
    setReviewRequired(form, false);
    form.querySelector('[data-chart-review]').replaceChildren();
}

function toothSource(row) {
    return !row ? labels.chartUnknown :
        (examinationId && !row.inherited_from_baseline ? labels.visit_chart : labels.patient_chart);
}

async function reviewChartChanges(form, teeth) {
    const review = form.querySelector('[data-chart-review]');
    const feedback = form.querySelector('[data-chart-feedback]');
    setReviewRequired(form, true);
    chartBusy = true;
    review.replaceChildren();
    feedback.textContent = labels.stale + ' ' + labels.refreshingList;
    feedback.focus();
    const action = document.createElement('button');
    action.type = 'button';
    try {
        const latest = await readChartForEdit();
        feedback.textContent = labels.stale;
        const rows = new Map(latest.odontogram.map(row => [Number(row.tooth_number), row]));
        for (const key of teeth) {
            const row = rows.get(key);
            const entry = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = toothIdentity(key) + ' · ' + toothSource(row);
            entry.append(title);
            review.append(entry);
            if (!row) continue;
            const status = Array.from(document.getElementById('treatment_status').options)
                .find(option => option.value === row.treatment_status)?.textContent || '—';
            const details = document.createElement('p');
            details.style.whiteSpace = 'pre-wrap';
            const lines = [conditionTypes[row.condition_type],
                labels.chartDescription + ' · ' + (row.condition_description || '—'),
                labels.chartTreatmentNotes + ' · ' + (row.treatment_notes || '—'),
                labels.chartTreatmentStatus + ' · ' + status];
            if (row.treatment_date) lines.push(labels.chartRecordedDate + ' · ' + row.treatment_date);
            details.textContent = lines.join('\n');
            entry.append(details);
        }
        action.textContent = labels.reviewed;
        action.addEventListener('click', () => {
            // Never pair an old draft with a fresh revision until the user reviews the finding.
            displayChart(latest);
            if (form.id === 'toothForm') {
                document.getElementById('toothSource').textContent = toothSource(rows.get(Number(activeTooth)));
            }
            clearChartReview(form);
            feedback.textContent = labels.draft;
            form.querySelector('select').focus();
        });
    } catch {
        feedback.textContent = labels.stale + ' ' + labels.chartReadFailed;
        action.textContent = labels.chartReload;
        action.addEventListener('click', () => reviewChartChanges(form, teeth));
    } finally {
        chartBusy = false;
        review.append(action);
        feedback.focus();
    }
}

async function submitChartChanges(form, reset = false) {
    if (!canEdit) return;
    const modal = form.closest('.chart-modal');
    const batch = form.id === 'batchForm';
    if (chartBusy || chartNeedsRefresh || !modal.open || !form.querySelector('[data-chart-review]').hidden
        || batch !== batchModeEnabled || (batch && unconfirmedTeeth.size)) return;
    const teeth = batch ? Array.from(batchSelectedTeeth) : [activeTooth];
    if (!teeth.length || !teeth[0] || (!reset && !form.reportValidity())) return;
    const changes = reset ? null : new FormData(form);
    const panel = document.getElementById('chartOutcome');
    const feedback = form.querySelector('[data-chart-feedback]');
    const controls = modal.querySelectorAll('button:enabled, select:enabled, textarea:enabled');
    const link = modal.querySelector('#createTreatmentForToothLink');
    chartBusy = true;
    panel.classList.add('hidden');
    controls.forEach(control => control.disabled = true);
    if (link) link.inert = true;
    feedback.textContent = labels.chartSaving;
    feedback.hidden = false;
    feedback.focus();
    let outcome;
    try {
        outcome = await postToothChange(teeth, changes);
    } finally {
        chartBusy = false;
        controls.forEach(control => control.disabled = false);
        if (link) link.inert = false;
    }

    if (outcome === 'stale') return reviewChartChanges(form, teeth);
    if (!['saved', 'removed', 'unknown'].includes(outcome)) {
        feedback.textContent = {denied: labels.requestDenied, conflict: labels.chartConflict,
            signed: labels.signed, rejected: labels.chartRejected}[outcome];
        if (outcome === 'signed') setReviewRequired(form, true);
        feedback.focus();
        return;
    }

    if (batch) {
        if (outcome === 'unknown') teeth.forEach(tooth => unconfirmedTeeth.add(tooth));
        else clearBatchSelection();
        closeBatchModal();
    } else closeToothModal();
    for (const row of panel.querySelectorAll('[data-outcome]')) {
        row.hidden = row.dataset.outcome !== outcome;
        row.querySelector('bdi').textContent = row.hidden ? '' : teeth.map(number => '#' + number).join(', ');
    }
    panel.classList.remove('hidden');
    panel.toggleAttribute('data-attention', outcome === 'unknown');
    document.getElementById('chartReadResult').textContent = '';
    chartNeedsRefresh = true;
    updateChartLock();
    if (outcome === 'unknown') focusChartOutcome();
    else await reloadRecordedChart();
}

function resetTooth() {
    return submitChartChanges(document.getElementById('toothForm'), true);
}

function batchResetSelected() {
    return submitChartChanges(document.getElementById('batchForm'), true);
}

function attachModalBehavior() {
    for (const dialog of document.querySelectorAll('dialog.chart-modal')) {
        const dismiss = dialog.id === 'toothModal' ? closeToothModal : closeBatchModal;
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            dismiss();
        });
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dismiss();
        });
        dialog.addEventListener('keydown', event => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
                event.preventDefault();
                if (!chartBusy && canEdit && dialog.id === 'toothModal') dialog.querySelector('form').requestSubmit();
            }
        });
    }
}

function attachChartHandlers() {
    for (const form of document.querySelectorAll('.chart-modal form')) {
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (canEdit) submitChartChanges(form);
        });
    }
    document.getElementById('teethTableBody').addEventListener('click', event => {
        if (event.target.closest('a, button, input, select, textarea') || getSelection()?.toString()) return;
        event.target.closest('tr[data-tooth]')?.querySelector('td:last-child button')?.click();
    });
    document.getElementById('chartReload').addEventListener('click', reloadRecordedChart);

    const legendToggleBtn = document.getElementById('legendToggleBtn');
    const legendContent = document.getElementById('legendContent');
    const legendToggleText = document.getElementById('legendToggleText');

    legendToggleBtn?.addEventListener('click', () => {
        if (!legendContent) {
            return;
        }
        const willShow = legendContent.classList.contains('hidden');
        legendContent.classList.toggle('hidden', !willShow);
        legendToggleBtn.setAttribute('aria-expanded', String(willShow));
        legendToggleText.textContent = willShow ? labels.chartHideLegend : labels.chartShowLegend;
    });
}
