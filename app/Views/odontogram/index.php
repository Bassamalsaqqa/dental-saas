<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?php
use App\Services\ChartEvidence;
?>

<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-chart.css') ?>?v=<?= esc(asset_version('assets/css/studio-chart.css')) ?>"><?php // Original native SVG/outline styles remain unchanged. ?><style>
#odontogramSvgWrapper svg {
    width: 100%;
    height: auto;
}

#odontogramSvgWrapper text {
    pointer-events: none;
    font-family: inherit;
}

#odontogramSvgWrapper .tooth-hit {
    outline: none;
}

#odontogramSvgWrapper .tooth-outline {
    stroke: #3b82f6;
    opacity: 0;
}

#odontogramSvgWrapper .tooth-overlay {
    pointer-events: none;
    mix-blend-mode: multiply;
}

#odontogramSvgWrapper .tooth-group {
    cursor: pointer;
}

#odontogramSvgWrapper .tooth-group.is-hover .tooth-outline {
    opacity: 0.9;
}

#odontogramSvgWrapper .tooth-group.is-selected .tooth-outline {
    opacity: 1;
    stroke: #f97316;
    stroke-width: 2;
}

#odontogramSvgWrapper .tooth-group.is-batch-selected .tooth-outline {
    opacity: 1;
    stroke: #f59e0b;
    stroke-width: 2;
}

#chartOutcome[data-attention], #chartOutcome[data-stale], .chart-modal [data-chart-feedback] {
    background: var(--color-warning-soft);
    color: var(--color-warning);
}

#chartResult {
    flex: 1 1 18rem;
    overflow-wrap: anywhere;
}

.chart-modal [data-chart-feedback] {
    margin: 0;
    padding: 12px;
    border-radius: 8px;
}

</style><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$chartQuery = $examination_id ? '?examination_id=' . (int) $examination_id : '';
$chartDataUrl = base_url('odontogram/' . (int) $patient['id'] . '/data' . $chartQuery);
$isExaminationChart = !empty($examination_id);
$chartTitle = $isExaminationChart ? lang('Examination.visit_chart') : lang('Examination.patient_chart');
$chartHelp = $isExaminationChart ? lang('Examination.visit_chart_help') : lang('Examination.patient_chart_help');
$chartReturnTo = $return_to ?? ($isExaminationChart ? 'examination/' . (int) $examination_id : 'patient/' . (int) $patient['id']);
$treatmentCreateQuery = [
    'patient_id' => (int) $patient['id'],
    'return_to' => $chartReturnTo,
];
if ($isExaminationChart) {
    $treatmentCreateQuery['examination_id'] = (int) $examination_id;
}
$treatmentCreateUrl = base_url('treatment/create?' . http_build_query($treatmentCreateQuery, '', '&', PHP_QUERY_RFC3986));
$contractCreateUrl = $isExaminationChart
    ? workflow_context_url(
        'contracts/create/' . (int) $patient['id'] . '?examination_id=' . (int) $examination_id,
        $chartReturnTo
    )
    : workflow_context_url('contracts/create/' . (int) $patient['id'], $chartReturnTo);
?>
<div class="chart-workspace">
<header class="chart-heading"><div><h1><?= esc($chartTitle) ?></h1><p><?= esc($chartHelp) ?> <?php if($isExaminationChart): ?><bdi><?= esc($examination['examination_id']??('EX-'.$examination_id)) ?></bdi><?php endif; ?></p></div><a class="button secondary" href="<?= esc(workflow_back('patient/'.$patient['id'],$return_to??null),'attr') ?>"><?= esc(lang('Studio.back')) ?></a></header>
<section class="chart-context"><div><span><?= esc(lang('UI.currentPatient')) ?></span><strong><?= esc(trim($patient['first_name'].' '.$patient['last_name'])) ?></strong><bdi><?= esc($patient['patient_id']) ?></bdi></div><nav aria-label="<?= esc(lang('Studio.chartActions'),'attr') ?>"><?php if(has_permission('treatments','create')): ?><a class="button secondary" href="<?= esc($treatmentCreateUrl,'attr') ?>"><?= esc(lang('Examination.add_treatment')) ?></a><?php endif; ?><?php if(has_permission('patients','edit')): ?><a class="button secondary" href="<?= esc($contractCreateUrl,'attr') ?>"><?= esc(lang('Examination.create_treatment_plan')) ?></a><?php endif; ?><?= view('odontogram/action', ['action' => 'print', 'patient' => $patient, 'examination_id' => $examination_id]) ?></nav></section>
<p><?= esc(lang('Studio.chartCurrent')) ?></p>
<div class="chart-layout"><section class="chart-canvas-panel"><header><div><h2><?= esc(lang('Studio.chartInteractive')) ?></h2><p><?= esc(lang('Studio.chartInstruction')) ?></p></div><div class="chart-toolbar"><button type="button" id="legendToggleBtn" aria-controls="legendContent" aria-expanded="false"><span id="legendToggleIcon" hidden></span><span id="legendToggleText"><?= esc(lang('Studio.chartShowLegend')) ?></span></button><button type="button" id="batchModeToggleBtn" onclick="toggleBatchMode()"><span id="batchModeToggleText"><?= esc(lang('Studio.chartBatchSelect')) ?></span></button></div></header>
<div id="chartOutcome" class="chart-batch-tools hidden">
    <div id="chartResult" role="status" aria-atomic="true" tabindex="-1">
        <?php foreach (['saved' => 'saved', 'removed' => 'chartRemoved', 'rejected' => 'chartRejected', 'unknown' => 'chartUnconfirmed', 'unsent' => 'chartUnsent'] as $outcome => $label): ?>
            <div data-outcome="<?= $outcome ?>" hidden><strong><?= esc(lang('Studio.' . $label)) ?></strong> · <bdi dir="ltr"></bdi></div>
        <?php endforeach ?>
        <div id="chartReadResult"></div>
        <div id="chartReviewSelection" hidden><?= esc(lang('Studio.chartReviewSelection')) ?></div>
    </div>
    <button type="button" id="chartReload" aria-describedby="chartResult" hidden><?= esc(lang('Studio.chartReload')) ?></button>
</div>
<div id="batchTopControls" class="hidden chart-batch-tools"><span id="batchTopCount">0 <?= esc(lang('Studio.chartSelected')) ?></span><button type="button" id="batchApplyBtn" onclick="openBatchModal()" disabled><?= esc(lang('Studio.chartApply')) ?></button><button type="button" id="batchClearBtn" onclick="clearBatchSelection()"><?= esc(lang('Studio.stockClearSearch')) ?></button><button type="button" id="batchExitBtn" onclick="toggleBatchMode(false)"><?= esc(lang('Studio.chartExitBatch')) ?></button></div>
<div id="legendContent" class="hidden chart-legend"><?php foreach(['healthy','cavity','filling','crown','root_canal','extracted','implant','bridge','partial_denture','full_denture','other'] as $condition): ?><div><span class="chart-condition-swatch chart-swatch-<?= esc($condition,'attr') ?>" aria-hidden="true"></span><span><?= esc(lang('UI.patientCondition'.str_replace(' ','',ucwords(str_replace('_',' ',$condition))))) ?></span></div><?php endforeach; ?></div>
<div class="chart-svg-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('Studio.chartInteractive'),'attr') ?>"><div id="odontogramSvgWrapper" dir="ltr">
<?php $nativeSvg = ChartEvidence::template(); ?>
<?php if ($nativeSvg): ?><?= $nativeSvg ?><?php else: ?>
<p><?= esc(lang('UI.patientNoOdontogramPreview')) ?></p>
<?php for ($n = 1; $n <= 32; ++$n): ?>
<button type="button" onclick="openToothModal(<?= $n ?>)"><?= $n ?> (FDI <?= ChartEvidence::secondary($n) ?>)</button>
<?php endfor; endif ?>
</div></div>
</section><aside class="chart-summary"><section><h2><?= esc(lang('Studio.chartRecordedState')) ?></h2><dl><?php foreach(['totalConditions'=>['total_conditions','chartRecordedEntries'],'healthyCount'=>['healthy_count','chartHealthy'],'cavitiesCount'=>['cavities','chartCavities'],'fillingsCount'=>['fillings','chartFillings'],'crownsCount'=>['crowns','chartCrowns'],'extractedCount'=>['extracted','chartExtracted'],'needsTreatmentCount'=>['needs_attention','chartNeedsAttention']] as $id=>[$key,$label]): ?><div><dt><?= esc(lang('Studio.'.$label)) ?></dt><dd id="<?= $id ?>"><?= $id==='totalConditions'?count($odontogram):esc($stats[$key]??0) ?></dd></div><?php endforeach; ?></dl></section><section><h2><?= esc(lang('Studio.chartRecordActions')) ?></h2><div class="chart-record-actions"><button type="button" onclick="exportData(this)"><?= esc(lang('Studio.chartExport')) ?> (JSON)</button>
<a class="button secondary" href="<?= esc(base_url('odontogram/' . (int) $patient['id'] . '/export' . $chartQuery), 'attr') ?>"><?= esc(lang('Studio.chartArchiveHtml')) ?></a><section><h3 class="section-heading"><?= esc(lang('Studio.chartBulkActions')) ?></h3><p id="chart-bulk-unavailable"><?= esc(lang('Studio.chartBulkUnavailable')) ?></p><button type="button" disabled aria-describedby="chart-bulk-unavailable"><?= esc(lang('Studio.chartResetAll')) ?></button><button type="button" disabled aria-describedby="chart-bulk-unavailable"><?= esc(lang('Studio.chartMarkHealthy')) ?></button></section></div></section></aside></div>
<section class="chart-condition-records"><header><h2><?= esc(lang('Studio.chartConditionRecords')) ?></h2><p><?= esc(lang('Studio.chartRecordedConditionsHelp')) ?></p></header><div class="chart-table-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('Studio.chartConditionRecords'),'attr') ?>">                    <table class="studio-grid chart-condition-table" data-grid-widths="7,7,14,13,20,17,12,10">
                        <thead>
                            <tr >
                                <th ><?= esc(lang('Studio.chartTooth')) ?></th>
                                <th ><?= esc(lang('Studio.chartFdi')) ?></th>
                                <th ><?= esc(lang('Studio.chartPosition')) ?></th>
                                <th ><?= esc(lang('Studio.chartCondition')) ?></th>
                                <th ><?= esc(lang('Studio.chartDescription')) ?></th>
                                <th ><?= esc(lang('Studio.chartTreatmentNotes')) ?></th>
                                <th ><?= esc(lang('Studio.chartTreatmentStatus')) ?></th>
                                <th ><?= esc(lang('Studio.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody id="teethTableBody">
                            <?php
                            if (!$odontogram): ?>
                                <tr><td colspan="8"><?= esc(lang('Studio.chartNoRecordedConditions')) ?></td></tr>
                            <?php else: ?>
                                <?php foreach ($odontogram as $toothData):
                                    $i = (int) $toothData['tooth_number'];
                                    $position = ['UpperRight','UpperLeft','LowerLeft','LowerRight'][intdiv($i - 1, 8)];
                                    $condition = $toothData['condition_type'];
                                ?>
                                <tr  data-tooth="<?= $i ?>">
                                    <td><?= $i ?><?php if ($isExaminationChart): ?><br><?= esc(lang($toothData['inherited_from_baseline'] ? 'Examination.patient_chart' : 'Examination.visit_chart')) ?><?php endif ?></td>
                                    <td ><?= ChartEvidence::secondary($i) ?></td>
                                    <td ><?= esc(lang('Studio.chartPosition'.str_replace(' ','',$position))) ?></td>
                                    <td >
                                        <span >
                                            <?= esc(lang('UI.patientCondition'.str_replace(' ','',ucwords(str_replace('_',' ',$condition))))) ?>
                                        </span>
                                    </td>
                                    <td style="white-space:pre-wrap" dir="auto"><?= esc($toothData['condition_description'] ?? '') ?></td>
                                    <td style="white-space:pre-wrap" dir="auto"><?= esc($toothData['treatment_notes'] ?? '') ?></td>
                                    <td><span><?= esc(ChartEvidence::attention($toothData['treatment_status'])) ?></span></td>
                                    <td >
                                        <button onclick="openToothModal(<?= $i ?>)"
                                            aria-label="<?= esc(lang('Studio.editRecord') . ' ' . lang('Studio.chartTooth'), 'attr') ?> <?= $i ?> (FDI <?= ChartEvidence::secondary($i) ?>)">
                                            <?= esc(lang('Studio.editRecord')) ?>
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table></div></section>
</div>
<div id="toothModal" class="chart-modal hidden" role="dialog" aria-modal="true" aria-labelledby="chart-tooth-title"><div class="chart-modal-panel" id="modalContent"><header><h2 id="chart-tooth-title"><?= esc(lang('Studio.chartTooth')) ?> <bdi id="modalToothNumber"></bdi></h2><button type="button" onclick="closeToothModal()"><?= esc(lang('Studio.close')) ?></button></header><div class="chart-modal-body"><form id="toothForm" >
                    <?= csrf_field() ?>
                    <input type="hidden" id="toothNumber" name="tooth_number">
                    <input type="hidden" name="patient_id" value="<?= $patient['id'] ?>">
                    <input type="hidden" name="examination_id" value="<?= esc($examination_id ?? '') ?>">

                    <div>
                        <label for="condition_type" ><?= esc(lang('Studio.chartCondition')) ?></label>
                        <select id="condition_type" name="condition_type"  required>
                            <option value=""><?= esc(lang('Studio.chartSelectCondition')) ?></option>
                            <?php foreach ($condition_types as $key => $label): ?>
                                <option value="<?= $key ?>"><?php $conditionLabel=lang('UI.patientCondition'.str_replace(' ','',ucwords(str_replace('_',' ',$key)))); ?><?= esc(str_starts_with($conditionLabel,'UI.')?$label:$conditionLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="condition_description" ><?= esc(lang('Studio.chartDescription')) ?></label>
                        <textarea id="condition_description" name="condition_description" rows="2"  placeholder="<?= esc(lang('Studio.chartDescriptionHint'),'attr') ?>"></textarea>
                    </div>

                    <div>
                        <label for="treatment_notes" ><?= esc(lang('Examination.follow_up_note')) ?></label>
                        <textarea id="treatment_notes" name="treatment_notes" rows="2"  placeholder="<?= esc(lang('Examination.follow_up_note_placeholder')) ?>"></textarea>
                    </div>

                    <div>
                        <label for="treatment_status" ><?= esc(lang('Examination.tooth_attention_status')) ?></label>
                        <select id="treatment_status" name="treatment_status" >
                            <option value=""><?= esc(lang('Studio.chartUnknown')) ?></option>
                            <option value="pending"><?= esc(lang('Studio.chartPending')) ?></option>
                            <option value="in_progress"><?= esc(lang('Studio.chartInProgress')) ?></option>
                            <option value="completed"><?= esc(lang('Studio.chartCompleted')) ?></option>
                            <option value="needs_attention"><?= esc(lang('Studio.chartNeedsAttention')) ?></option>
                        </select>
                    </div>

                    <div >
                        <?= esc(lang('Examination.odontogram_record_boundary')) ?>
                    </div>

                    <p data-chart-feedback role="status" tabindex="-1" hidden></p>
                    <div >
                        <div >
                            <button type="button" onclick="closeToothModal()" >
                                <?= esc(lang('Studio.cancel')) ?>
                            </button>
                            <button type="button" onclick="resetTooth()" >
                                <?= esc(lang('Studio.chartRemoveStatus')) ?>
                            </button>
                            <?php if (has_permission('treatments', 'create')): ?>
                                <a id="createTreatmentForToothLink" href="<?= esc($treatmentCreateUrl, 'attr') ?>" >
                                    <?= esc(lang('Examination.add_treatment')) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                        <button type="submit" >
                            <?= esc(lang('Studio.chartApply')) ?>
                        </button>
                    </div>
                </form></div></div></div>
<div id="batchModal" class="chart-modal hidden" role="dialog" aria-modal="true" aria-labelledby="chart-batch-title"><div class="chart-modal-panel" id="batchModalContent"><header><div><h2 id="chart-batch-title"><?= esc(lang('Studio.chartApplySelected')) ?></h2><p><?= esc(lang('Studio.chartSelected')) ?>: <bdi id="batchModalCount">0</bdi></p></div><button type="button" onclick="closeBatchModal()"><?= esc(lang('Studio.close')) ?></button></header><div class="chart-modal-body"><form id="batchForm" >
                    <div>
                        <label for="batch_condition_type" ><?= esc(lang('Studio.chartCondition')) ?></label>
                        <select id="batch_condition_type" name="condition_type"  required>
                            <option value=""><?= esc(lang('Studio.chartSelectCondition')) ?></option>
                            <?php foreach ($condition_types as $key => $label): ?>
                                <option value="<?= $key ?>"><?php $conditionLabel=lang('UI.patientCondition'.str_replace(' ','',ucwords(str_replace('_',' ',$key)))); ?><?= esc(str_starts_with($conditionLabel,'UI.')?$label:$conditionLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="batch_condition_description" ><?= esc(lang('Studio.chartDescription')) ?></label>
                        <textarea id="batch_condition_description" name="condition_description" rows="2"  placeholder="<?= esc(lang('Studio.chartSharedDescriptionHint'),'attr') ?>"></textarea>
                    </div>
                    <div>
                        <label for="batch_treatment_notes" ><?= esc(lang('Studio.chartTreatmentNotes')) ?></label>
                        <textarea id="batch_treatment_notes" name="treatment_notes" rows="2"  placeholder="<?= esc(lang('Studio.chartSharedNotesHint'),'attr') ?>"></textarea>
                    </div>
                    <div>
                        <label for="batch_treatment_status" ><?= esc(lang('Studio.chartTreatmentStatus')) ?></label>
                        <select id="batch_treatment_status" name="treatment_status" >
                            <option value=""><?= esc(lang('Studio.chartUnknown')) ?></option>
                            <option value="pending"><?= esc(lang('Studio.chartPending')) ?></option>
                            <option value="in_progress"><?= esc(lang('Studio.chartInProgress')) ?></option>
                            <option value="completed"><?= esc(lang('Studio.chartCompleted')) ?></option>
                            <option value="needs_attention"><?= esc(lang('Studio.chartNeedsAttention')) ?></option>
                        </select>
                    </div>
                    <p data-chart-feedback role="status" tabindex="-1" hidden></p>
                    <div >
                        <div >
                            <button type="button" onclick="closeBatchModal()" >
                                <?= esc(lang('Studio.cancel')) ?>
                            </button>
                            <button type="button" onclick="batchResetSelected()" >
                                <?= esc(lang('Studio.chartRemoveStatus')) ?>
                            </button>
                        </div>
                        <button type="submit" id="batchSubmitBtn" >
                            <?= esc(lang('Studio.chartApply')) ?>
                        </button>
                    </div>
                </form></div></div></div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script>window.csrfConfig={name:document.querySelector('meta[name="csrf-name"]').content,header:document.querySelector('meta[name="csrf-header"]').content};window.csrfHash=document.querySelector('meta[name="csrf-token"]').content;window.getCsrfToken=()=>window.csrfHash;window.refreshCsrfToken=token=>{if(token){window.csrfHash=token;document.querySelector('meta[name="csrf-token"]').content=token;for(const field of document.querySelectorAll('input[type=hidden]'))if(field.name===window.csrfConfig.name)field.value=token;}return window.csrfHash;};</script>
<script>
const patientId = <?= $patient['id'] ?>;
const examinationId = <?= isset($examination_id) && $examination_id ? (int)$examination_id : 'null' ?>;
const odontogramData = <?= json_encode($odontogram, JSON_HEX_TAG) ?>;
const conditionTypes = <?= json_encode($condition_types, JSON_HEX_TAG) ?>;
const svgNS = 'http://www.w3.org/2000/svg';
const conditionColors = <?= json_encode(ChartEvidence::COLORS) ?>;
const nativeShapes = <?= json_encode(ChartEvidence::SHAPES) ?>;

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
let batchReviewTooth = null;

document.addEventListener('DOMContentLoaded', () => {
    setupSvgOdontogram();
    initializeOdontogram();
    attachModalBehavior();
    attachChartHandlers();
    updateBatchUi();
});

function getFdiNumber(universalNumber) {
    const num = parseInt(universalNumber, 10);
    if (isNaN(num)) {
        return universalNumber;
    }

    if (num >= 1 && num <= 8) {
        return (10 + num).toString();
    }
    if (num >= 9 && num <= 16) {
        return (12 + num).toString();
    }
    if (num >= 17 && num <= 24) {
        return (14 + num).toString();
    }
    if (num >= 25 && num <= 32) {
        return (16 + num).toString();
    }

    return num.toString();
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
    const toggleBtn = document.getElementById('batchModeToggleBtn');
    const toggleText = document.getElementById('batchModeToggleText');
    const topControls = document.getElementById('batchTopControls');
    const countEl = document.getElementById('batchTopCount');
    const applyBtn = document.getElementById('batchApplyBtn');
    const count = batchSelectedTeeth.size;
    const locked = chartBusy || chartNeedsRefresh;
    if (!batchSelectedTeeth.has(batchReviewTooth)) batchReviewTooth = null;
    document.getElementById('chartReviewSelection').hidden = !batchReviewTooth || locked;
    for (const id of ['batchModeToggleBtn', 'batchClearBtn', 'batchExitBtn']) {
        document.getElementById(id).disabled = locked;
    }

    if (toggleBtn) {
        toggleBtn.setAttribute('aria-pressed', String(batchModeEnabled));
        toggleBtn.classList.toggle('bg-amber-500', batchModeEnabled);
        toggleBtn.classList.toggle('hover:bg-amber-600', batchModeEnabled);
        toggleBtn.classList.toggle('border-amber-300', batchModeEnabled);
        toggleBtn.classList.toggle('shadow-lg', batchModeEnabled);
        toggleBtn.classList.toggle('bg-white/20', !batchModeEnabled);
        toggleBtn.classList.toggle('hover:bg-white/30', !batchModeEnabled);
        toggleBtn.classList.toggle('border-white/30', !batchModeEnabled);
        toggleBtn.classList.toggle('shadow-none', !batchModeEnabled);
    }
    if (toggleText) {
        toggleText.textContent = batchModeEnabled ? 'Batch Mode On' : 'Batch Select';
    }
    if (topControls) {
        topControls.classList.toggle('hidden', !batchModeEnabled);
        topControls.classList.toggle('flex', batchModeEnabled);
    }
    if (countEl) {
        countEl.textContent = `${count} selected`;
    }
    if (applyBtn) {
        const enabled = count > 0 && !locked && !batchReviewTooth;
        applyBtn.disabled = !enabled;
        applyBtn.classList.toggle('bg-gradient-to-r', enabled);
        applyBtn.classList.toggle('from-emerald-500', enabled);
        applyBtn.classList.toggle('to-green-600', enabled);
        applyBtn.classList.toggle('hover:from-emerald-600', enabled);
        applyBtn.classList.toggle('hover:to-green-700', enabled);
        applyBtn.classList.toggle('border-emerald-300/70', enabled);
        applyBtn.classList.toggle('shadow-lg', enabled);
        applyBtn.classList.toggle('text-white', enabled);

        applyBtn.classList.toggle('bg-white/20', !enabled);
        applyBtn.classList.toggle('hover:bg-white/20', !enabled);
        applyBtn.classList.toggle('border-white/30', !enabled);
        applyBtn.classList.toggle('shadow-none', !enabled);
        applyBtn.classList.toggle('text-white/70', !enabled);
    }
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
    el.className = 'fixed z-50 pointer-events-none px-3 py-2 rounded-md text-xs font-medium shadow-lg bg-slate-900 text-white opacity-0 transition-opacity duration-150';
    document.body.appendChild(el);
    return el;
}

function toothIdentity(toothNumber) {
    return <?= json_encode(lang('Studio.chartTooth'), JSON_HEX_TAG) ?> + ' ' + toothNumber + ' (FDI ' + getFdiNumber(toothNumber) + ')';
}

function showTooltip(event, toothNumber) {
    if (!tooltipEl) {
        tooltipEl = createTooltip();
    }

    const condition = getConditionForTooth(toothNumber);
    const conditionLabel = conditionTypes?.[condition] || <?= json_encode(lang('Studio.chartUnknown'), JSON_HEX_TAG) ?>;
    tooltipEl.textContent = `${toothIdentity(toothNumber)} - ${conditionLabel}`;
    tooltipEl.style.left = `${event.clientX + 12}px`;
    tooltipEl.style.top = `${event.clientY + 12}px`;
    tooltipEl.style.opacity = '1';
}

function moveTooltip(event) {
    if (!tooltipEl || tooltipEl.style.opacity !== '1') {
        return;
    }
    tooltipEl.style.left = `${event.clientX + 12}px`;
    tooltipEl.style.top = `${event.clientY + 12}px`;
}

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

function injectConditionFilters(svg) {
    let defs = svg.querySelector('defs');
    if (!defs) {
        defs = document.createElementNS(svgNS, 'defs');
        svg.prepend(defs);
    }

    Object.entries(conditionFilterColors).forEach(([condition, color]) => {
        const filterId = `cond-${condition}`;
        if (svg.getElementById(filterId)) {
            return;
        }

        const filter = document.createElementNS(svgNS, 'filter');
        filter.setAttribute('id', filterId);
        filter.setAttribute('filterUnits', 'objectBoundingBox');

        const flood = document.createElementNS(svgNS, 'feFlood');
        flood.setAttribute('flood-color', color);
        flood.setAttribute('flood-opacity', '0.72');
        flood.setAttribute('result', 'flood');

        const composite = document.createElementNS(svgNS, 'feComposite');
        composite.setAttribute('in', 'flood');
        composite.setAttribute('in2', 'SourceAlpha');
        composite.setAttribute('operator', 'in');
        composite.setAttribute('result', 'mask');

        const merge = document.createElementNS(svgNS, 'feMerge');
        const mergeNodeFlood = document.createElementNS(svgNS, 'feMergeNode');
        mergeNodeFlood.setAttribute('in', 'mask');
        const mergeNodeGraphic = document.createElementNS(svgNS, 'feMergeNode');
        mergeNodeGraphic.setAttribute('in', 'SourceGraphic');
        merge.appendChild(mergeNodeFlood);
        merge.appendChild(mergeNodeGraphic);

        filter.appendChild(flood);
        filter.appendChild(composite);
        filter.appendChild(merge);
        defs.appendChild(filter);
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
}

function initializeOdontogram() {
    toothGroups.forEach((_, toothNumber) => {
        applyToothVisual(toothNumber);
    });

    updateStats();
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
    const label = conditionTypes[condition] || <?= json_encode(lang('Studio.chartUnknown'), JSON_HEX_TAG) ?>;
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

function updateStats() {
    const stats = {
        total_conditions: odontogramData.length,
        healthy_count: odontogramData.filter(t => t.condition_type === 'healthy').length,
        needs_attention: odontogramData.filter(t => t.treatment_status === 'needs_attention').length,
        cavities: odontogramData.filter(t => t.condition_type === 'cavity').length,
        fillings: odontogramData.filter(t => t.condition_type === 'filling').length,
        crowns: odontogramData.filter(t => t.condition_type === 'crown').length,
        extracted: odontogramData.filter(t => t.condition_type === 'extracted').length
    };

    const totalEl = document.getElementById('totalConditions');
    if (totalEl) totalEl.textContent = stats.total_conditions;

    const healthyEl = document.getElementById('healthyCount');
    if (healthyEl) healthyEl.textContent = stats.healthy_count;

    const needsTreatmentEl = document.getElementById('needsTreatmentCount');
    if (needsTreatmentEl) needsTreatmentEl.textContent = stats.needs_attention;

    const cavitiesEl = document.getElementById('cavitiesCount');
    if (cavitiesEl) cavitiesEl.textContent = stats.cavities;

    const fillingsEl = document.getElementById('fillingsCount');
    if (fillingsEl) fillingsEl.textContent = stats.fillings;

    const crownsEl = document.getElementById('crownsCount');
    if (crownsEl) crownsEl.textContent = stats.crowns;

    const extractedEl = document.getElementById('extractedCount');
    if (extractedEl) extractedEl.textContent = stats.extracted;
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
    modalNumber.textContent = toothNumber;
    toothInput.value = toothNumber;
    if (treatmentLink) {
        const treatmentUrl = new URL(treatmentLink.getAttribute('href'), window.location.origin);
        treatmentUrl.searchParams.set('tooth_number', String(toothNumber));
        treatmentLink.setAttribute('href', treatmentUrl.toString());
    }

    const existingTooth = odontogramData.find(t => parseInt(t.tooth_number, 10) === parseInt(toothNumber, 10));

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

    modal.querySelector('[data-chart-feedback]').hidden = true;
    modal.classList.remove('hidden');
    setSelectedTooth(toothNumber);
}

function closeToothModal() {
    if (chartBusy) return;
    document.getElementById('toothModal').classList.add('hidden');
    clearSelectedTooth();
}

function openBatchModal() {
    if (chartBusy || chartNeedsRefresh || batchReviewTooth || !batchModeEnabled) return;
    const selected = batchSelectedTeeth.size;
    if (selected === 0) return;

    const modal = document.getElementById('batchModal');
    const content = document.getElementById('batchModalContent');
    const countEl = document.getElementById('batchModalCount');
    if (!modal || !content) {
        return;
    }
    if (countEl) {
        countEl.textContent = String(selected);
    }
    modal.querySelector('[data-chart-feedback]').hidden = true;
    modal.classList.remove('hidden');
}

function closeBatchModal() {
    if (chartBusy) return;
    document.getElementById('batchModal').classList.add('hidden');
}

async function fetchChart() {
    const response = await fetch(<?= json_encode($chartDataUrl, JSON_HEX_TAG) ?>, {
        cache:'no-store', redirect:'error', signal:AbortSignal.timeout(12000)
    });
    if (!response.ok) throw new Error(<?= json_encode(lang('Studio.chartOutputError'), JSON_HEX_TAG) ?>);
    const {clinic_id, patient, examination_id, scope, odontogram, stats} = await response.json();
    if (clinic_id !== <?= (int) ($clinic_id ?? session('active_clinic_id')) ?> || patient?.id !== patientId
        || examination_id !== examinationId || scope !== (examinationId ? 'current_visit' : 'current_baseline')
        || !Array.isArray(odontogram)) {
        throw new Error(<?= json_encode(lang('Studio.chartOutputError'), JSON_HEX_TAG) ?>);
    }
    return {clinic_id, patient, examination_id, scope, odontogram, stats};
}

async function exportData(button) {
    button.disabled = true;
    try {
        const data = await fetchChart();
        const blob = new Blob([JSON.stringify(data, null, 2)], {type:'application/json'});
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'odontogram_' + patientId + (examinationId ? '_visit_' + examinationId : '') + '.json';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    } catch (error) {
        showNotification(error.message, 'error');
    } finally {
        button.disabled = false;
    }
}

async function refreshChart() {
    const data = await fetchChart();
    odontogramData.splice(0, odontogramData.length, ...data.odontogram);
    initializeOdontogram();
    const body = document.getElementById('teethTableBody');
    body.replaceChildren();
    const positions = <?= json_encode(array_map(fn($p) => lang('Studio.chartPosition'.$p), ['UpperRight','UpperLeft','LowerLeft','LowerRight']), JSON_HEX_TAG) ?>;
    if (!odontogramData.length) {
        const cell = body.insertRow().insertCell();
        cell.colSpan = 8;
        cell.textContent = <?= json_encode(lang('Studio.chartNoRecordedConditions'), JSON_HEX_TAG) ?>;
    }
    for (const row of odontogramData) {
        const key = Number(row.tooth_number);
        const tr = body.insertRow();
        tr.dataset.tooth = key;
        const source = !examinationId ? '' : row.inherited_from_baseline
            ? <?= json_encode(lang('Examination.patient_chart'), JSON_HEX_TAG) ?> : <?= json_encode(lang('Examination.visit_chart'), JSON_HEX_TAG) ?>;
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
        button.textContent = <?= json_encode(lang('Studio.editRecord'), JSON_HEX_TAG) ?>;
        button.setAttribute('aria-label', button.textContent + ' ' + toothIdentity(key));
        button.addEventListener('click', () => openToothModal(key));
        tr.insertCell().appendChild(button);
    }
}

async function postToothChange(tooth, changes) {
    const payload = new FormData();
    payload.set(window.csrfConfig.name, window.getCsrfToken());
    payload.set('patient_id', String(patientId));
    payload.set('examination_id', examinationId ? String(examinationId) : '');
    payload.set('tooth_number', String(tooth));
    if (changes) {
        for (const field of ['condition_type', 'condition_description', 'treatment_notes', 'treatment_status']) {
            payload.set(field, changes.get(field) || '');
        }
    }

    const url = changes ? <?= json_encode(base_url('odontogram/update-tooth'), JSON_HEX_TAG) ?>
        : <?= json_encode(base_url('odontogram/reset-tooth'), JSON_HEX_TAG) ?>;
    try {
        const response = await fetch(url, {
            method: 'POST', body: payload, headers: {Accept: 'application/json'},
            redirect: 'error', signal: AbortSignal.timeout(30000)
        });
        if (response.status === 401 || response.status === 403) return 'denied';
        const data = await response.json();
        if (data?.csrf_token) window.refreshCsrfToken(data.csrf_token);
        if (response.ok && data?.success === true) return changes ? 'saved' : 'removed';
        if (data?.success === false && (response.ok || [400, 422].includes(response.status))) return 'rejected';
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
    readResult.textContent = <?= json_encode(lang('Studio.refreshingList'), JSON_HEX_TAG) ?>;
    try {
        await refreshChart();
        chartNeedsRefresh = false;
        readResult.textContent = <?= json_encode(lang('Studio.chartReloaded'), JSON_HEX_TAG) ?>;
    } catch {
        // Keep the confirmed write result and the read-only recovery action together.
        readResult.textContent = <?= json_encode(lang('Studio.chartReadFailed'), JSON_HEX_TAG) ?>;
    } finally {
        chartBusy = false;
        button.disabled = false;
        updateChartLock();
        focusChartOutcome();
    }
}

async function submitChartChanges(form, reset = false) {
    const modal = form.closest('.chart-modal');
    const batch = form.id === 'batchForm';
    if (chartBusy || chartNeedsRefresh || modal.classList.contains('hidden')
        || batch !== batchModeEnabled || (batch && batchReviewTooth)) return;
    const teeth = batch ? Array.from(batchSelectedTeeth) : [activeTooth];
    if (!teeth.length || !teeth[0] || (!reset && !form.reportValidity())) return;
    const changes = reset ? null : new FormData(form);
    const panel = document.getElementById('chartOutcome');
    const feedback = form.querySelector('[data-chart-feedback]');
    const controls = modal.querySelectorAll('button:enabled, select:enabled, textarea:enabled');
    const link = modal.querySelector('#createTreatmentForToothLink');
    const results = {saved: [], removed: [], rejected: [], unknown: [], unsent: []};
    let rejection = <?= json_encode(lang('Studio.chartRejected'), JSON_HEX_TAG) ?>;
    chartBusy = true;
    panel.classList.add('hidden');
    controls.forEach(control => control.disabled = true);
    if (link) link.inert = true;
    feedback.textContent = <?= json_encode(lang('Studio.chartSaving'), JSON_HEX_TAG) ?>;
    feedback.hidden = false;
    feedback.focus();
    try {
        for (const [index, tooth] of teeth.entries()) {
            const outcome = await postToothChange(tooth, changes);
            if (outcome === 'denied' || outcome === 'conflict') {
                rejection = outcome === 'denied' ? <?= json_encode(lang('Studio.requestDenied'), JSON_HEX_TAG) ?>
                    : <?= json_encode(lang('Studio.chartConflict'), JSON_HEX_TAG) ?>;
                results.rejected.push(tooth);
            } else {
                results[outcome].push(tooth);
            }
            if (outcome === 'saved' || outcome === 'removed') {
                if (batch) {
                    batchSelectedTeeth.delete(tooth);
                    syncBatchToothVisual(tooth);
                }
            } else if (outcome !== 'rejected') {
                // Stop at the first ambiguous or blocked request. Never replay the selection.
                results.unsent = teeth.slice(index + 1);
                break;
            }
        }
    } finally {
        chartBusy = false;
        controls.forEach(control => control.disabled = false);
        if (link) link.inert = false;
    }

    if (!batch && results.rejected.length) {
        feedback.textContent = rejection;
        feedback.focus();
        return;
    }

    if (batch) closeBatchModal();
    else closeToothModal();
    for (const row of panel.querySelectorAll('[data-outcome]')) {
        const numbers = results[row.dataset.outcome];
        row.hidden = !numbers.length;
        row.querySelector('bdi').textContent = numbers.map(number => '#' + number).join(', ');
    }
    panel.querySelector('[data-outcome="rejected"] strong').textContent = rejection;
    panel.classList.remove('hidden');
    panel.toggleAttribute('data-attention', Boolean(results.rejected.length || results.unknown.length));
    document.getElementById('chartReadResult').textContent = '';
    batchReviewTooth = batch ? results.unknown[0] ?? null : null;
    chartNeedsRefresh = Boolean(results.saved.length || results.removed.length || results.unknown.length);
    updateChartLock();
    if (chartNeedsRefresh && !results.unknown.length) {
        await reloadRecordedChart();
    } else {
        focusChartOutcome();
    }
}

function resetTooth() {
    return submitChartChanges(document.getElementById('toothForm'), true);
}

function batchResetSelected() {
    return submitChartChanges(document.getElementById('batchForm'), true);
}

function attachModalBehavior() {
    const modal = document.getElementById('toothModal');
    const modalContent = document.getElementById('modalContent');
    const batchModal = document.getElementById('batchModal');
    const batchModalContent = document.getElementById('batchModalContent');
    if (modal) {
        modal.addEventListener('click', () => {
            closeToothModal();
        });
    }
    if (modalContent) {
        modalContent.addEventListener('click', event => {
            event.stopPropagation();
        });
    }
    if (batchModal) {
        batchModal.addEventListener('click', () => {
            closeBatchModal();
        });
    }
    if (batchModalContent) {
        batchModalContent.addEventListener('click', event => {
            event.stopPropagation();
        });
    }

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            closeToothModal();
            closeBatchModal();
        }

        const modalOpen = modal && !modal.classList.contains('hidden');
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's' && modalOpen) {
            event.preventDefault();
            if (!chartBusy) document.getElementById('toothForm').requestSubmit();
        }
    });
}

function attachChartHandlers() {
    for (const id of ['toothForm', 'batchForm']) {
        const form = document.getElementById(id);
        form.addEventListener('submit', event => {
            event.preventDefault();
            submitChartChanges(form);
        });
    }
    document.getElementById('chartReload').addEventListener('click', reloadRecordedChart);

    const legendToggleBtn = document.getElementById('legendToggleBtn');
    const legendContent = document.getElementById('legendContent');
    const legendToggleIcon = document.getElementById('legendToggleIcon');
    const legendToggleText = document.getElementById('legendToggleText');

    legendToggleBtn?.addEventListener('click', () => {
        if (!legendContent) {
            return;
        }
        const willShow = legendContent.classList.contains('hidden');
        legendContent.classList.toggle('hidden', !willShow);
        legendToggleBtn.setAttribute('aria-expanded', String(willShow));
        if (legendToggleIcon) {
            legendToggleIcon.classList.toggle('fa-chevron-down', !willShow);
            legendToggleIcon.classList.toggle('fa-chevron-up', willShow);
        }
        if (legendToggleText) {
            legendToggleText.textContent = willShow ? 'Hide Legend' : 'Show Legend';
        }
    });
}

function showNotification(message, type = 'info') {
    const notification = document.createElement('div');
    notification.className = `fixed top-4 right-4 z-50 px-6 py-4 rounded-lg shadow-lg transform transition-all duration-300 translate-x-full`;

    const colors = {
        success: 'bg-green-500 text-white',
        error: 'bg-red-500 text-white',
        info: 'bg-blue-500 text-white',
        warning: 'bg-yellow-500 text-white'
    };

    notification.className += ` ${colors[type] || colors.info}`;

    const container = document.createElement('div');
    container.className = 'flex items-center space-x-3';

    const icon = document.createElement('i');
    const iconClass = type === 'success' ? 'check-circle' : type === 'error' ? 'exclamation-circle' : 'info-circle';
    icon.className = `fas fa-${iconClass}`;

    const msgSpan = document.createElement('span');
    msgSpan.textContent = message;

    const closeBtn = document.createElement('button');
    closeBtn.className = 'ml-4 text-white hover:text-gray-200';
    closeBtn.onclick = function () {
        if (this.parentElement && this.parentElement.parentElement) {
            this.parentElement.parentElement.remove();
        }
    };

    const closeIcon = document.createElement('i');
    closeIcon.className = 'fas fa-times';
    closeBtn.appendChild(closeIcon);

    container.appendChild(icon);
    container.appendChild(msgSpan);
    container.appendChild(closeBtn);
    notification.appendChild(container);
    document.body.appendChild(notification);

    setTimeout(() => notification.classList.remove('translate-x-full'), 10);

    setTimeout(() => {
        notification.classList.add('translate-x-full');
        setTimeout(() => {
            if (notification.parentElement) {
                notification.remove();
            }
        }, 300);
    }, 5000);
}

function resetAllTeeth() {
    if (confirm('Are you sure you want to reset all teeth to healthy status? This action cannot be undone.')) {
        alert('Feature coming soon!');
    }
}

function markAllHealthy() {
    if (confirm('Are you sure you want to mark all teeth as healthy?')) {
        alert('Feature coming soon!');
    }
}

</script>
<?php $chartConditionLabels=[];foreach(array_keys($condition_types) as $key){$chartConditionLabels[$key]=lang('UI.patientCondition'.str_replace(' ','',ucwords(str_replace('_',' ',$key))));} ?>
<script type="application/json" id="chart-condition-labels"><?= json_encode($chartConditionLabels,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="chart-presentation-labels"><?= json_encode(array_combine(['chartCondition', 'chartSelectCondition', 'chartDescription', 'chartDescriptionHint', 'chartSharedDescriptionHint', 'chartSharedNotesHint', 'chartTreatmentNotes', 'chartTreatmentStatus', 'chartPending', 'chartInProgress', 'chartCompleted', 'chartNeedsAttention', 'chartRemoveStatus', 'chartApply', 'chartTooth', 'chartFdi', 'chartPosition', 'chartNoRecordedConditions', 'chartNoConditionsHelp', 'chartPositionUpperRight', 'chartPositionUpperLeft', 'chartPositionLowerLeft', 'chartPositionLowerRight', 'chartActions', 'chartInteractive', 'chartInstruction', 'chartShowLegend', 'chartHideLegend', 'chartBatchSelect', 'chartBatchOn', 'chartSelected', 'chartExitBatch', 'chartRecordedState', 'chartTotalTeeth', 'chartHealthy', 'chartCavities', 'chartFillings', 'chartCrowns', 'chartExtracted', 'chartRecordActions', 'chartExport', 'chartBulkActions', 'chartResetAll', 'chartMarkHealthy', 'chartConditionRecords', 'chartRecordedConditionsHelp', 'chartApplySelected', 'chartSaving'], array_map(static fn($key)=>lang('Studio.'.$key), ['chartCondition', 'chartSelectCondition', 'chartDescription', 'chartDescriptionHint', 'chartSharedDescriptionHint', 'chartSharedNotesHint', 'chartTreatmentNotes', 'chartTreatmentStatus', 'chartPending', 'chartInProgress', 'chartCompleted', 'chartNeedsAttention', 'chartRemoveStatus', 'chartApply', 'chartTooth', 'chartFdi', 'chartPosition', 'chartNoRecordedConditions', 'chartNoConditionsHelp', 'chartPositionUpperRight', 'chartPositionUpperLeft', 'chartPositionLowerLeft', 'chartPositionLowerRight', 'chartActions', 'chartInteractive', 'chartInstruction', 'chartShowLegend', 'chartHideLegend', 'chartBatchSelect', 'chartBatchOn', 'chartSelected', 'chartExitBatch', 'chartRecordedState', 'chartTotalTeeth', 'chartHealthy', 'chartCavities', 'chartFillings', 'chartCrowns', 'chartExtracted', 'chartRecordActions', 'chartExport', 'chartBulkActions', 'chartResetAll', 'chartMarkHealthy', 'chartConditionRecords', 'chartRecordedConditionsHelp', 'chartApplySelected', 'chartSaving'])),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<script src="<?= base_url('assets/js/studio-chart.js') ?>?v=<?= esc(asset_version('assets/js/studio-chart.js')) ?>" defer></script>
<?= $this->endSection() ?>
