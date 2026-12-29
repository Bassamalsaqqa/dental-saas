<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?php
use App\Services\ChartEvidence;
?>

<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-chart.css') ?>?v=<?= esc(asset_version('assets/css/studio-chart.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$canEditPatient = has_permission('patients', 'edit');
$canEditChart = $canEditPatient && empty($chart_signed);
$chartAction = lang($canEditChart ? 'Studio.editRecord' : 'Studio.reviewRecord');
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
    <header class="chart-heading">
        <div>
            <h1><?= esc($chartTitle) ?><?php if ($isExaminationChart): ?> <bdi><?= esc($examination['examination_id'] ?? ('EX-' . $examination_id)) ?></bdi><?php endif ?></h1>
            <p><?= esc(!empty($chart_signed) ? lang('Odontogram.signed') : ($canEditChart ? $chartHelp : lang('Examination.chart_view_only'))) ?></p>
        </div>
        <a class="button secondary" href="<?= esc(workflow_back('patient/' . $patient['id'], $return_to ?? null), 'attr') ?>"><?= esc(lang('Studio.back')) ?></a>
    </header>
    <section class="chart-context">
        <div>
            <strong><bdi><?= esc(trim($patient['first_name'] . ' ' . $patient['last_name'])) ?></bdi></strong>
            <bdi><?= esc($patient['patient_id']) ?></bdi>
        </div>
        <nav aria-label="<?= esc(lang('Studio.chartActions'), 'attr') ?>">
            <?php if (has_permission('treatments', 'create')): ?>
                <a class="button secondary" href="<?= esc($treatmentCreateUrl, 'attr') ?>"><?= esc(lang('Examination.add_treatment')) ?></a>
            <?php endif ?>
            <?php if ($canEditPatient): ?>
                <a class="button secondary" href="<?= esc($contractCreateUrl, 'attr') ?>"><?= esc(lang('Examination.create_treatment_plan')) ?></a>
            <?php endif ?>
            <?= view('odontogram/action', ['action' => 'print', 'patient' => $patient, 'examination_id' => $examination_id]) ?>
        </nav>
    </section>
    <div class="chart-layout">
        <section class="chart-canvas-panel">
            <header>
                <div>
                    <h2><?= esc(lang('Studio.chartInteractive')) ?></h2>
                    <p><?= esc(lang('Examination.chart_scope')) ?></p>
                </div>
                <div class="chart-toolbar">
                    <button type="button" id="legendToggleBtn" aria-controls="legendContent" aria-expanded="false"><span id="legendToggleText"><?= esc(lang('Studio.chartShowLegend')) ?></span></button>
                    <?php if ($canEditChart): ?>
                        <button type="button" id="batchModeToggleBtn" aria-controls="batchTopControls" onclick="toggleBatchMode()"><span id="batchModeToggleText"><?= esc(lang('Studio.chartBatchSelect')) ?></span></button>
                    <?php endif ?>
                </div>
            </header>
<div id="chartOutcome" class="chart-batch-tools hidden">
    <div id="chartResult" role="status" aria-atomic="true" tabindex="-1">
        <?php foreach (['saved' => 'saved', 'removed' => 'chartRemoved', 'rejected' => 'chartRejected', 'unknown' => 'chartUnconfirmed'] as $outcome => $label): ?>
            <div data-outcome="<?= $outcome ?>" hidden><strong><?= esc(lang('Studio.' . $label)) ?></strong> · <bdi dir="ltr"></bdi></div>
        <?php endforeach ?>
        <div id="chartReadResult"></div>
        <div id="chartReviewSelection" hidden><?= esc(lang('Studio.chartReviewSelection')) ?></div>
    </div>
    <button type="button" id="chartReload" aria-describedby="chartResult" hidden><?= esc(lang('Studio.chartReload')) ?></button>
</div>
<?php if ($canEditChart): ?>
<div id="batchTopControls" class="hidden chart-batch-tools"><span id="batchTopCount">0 <?= esc(lang('Studio.chartSelected')) ?></span><button type="button" id="batchApplyBtn" onclick="openBatchModal()" disabled><?= esc(lang('Studio.chartApply')) ?></button><button type="button" id="batchClearBtn" onclick="clearBatchSelection()"><?= esc(lang('Studio.stockClearSearch')) ?></button><button type="button" id="batchExitBtn" onclick="toggleBatchMode(false)"><?= esc(lang('Studio.chartExitBatch')) ?></button></div>
<?php endif ?>
<div id="legendContent" class="hidden chart-legend">
    <?php foreach ($condition_types as $condition => $label): ?>
        <div><span class="chart-condition-swatch chart-swatch-<?= esc($condition,'attr') ?>" aria-hidden="true"></span><span><?= esc($label) ?></span></div>
    <?php endforeach ?>
</div>
<div class="chart-svg-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('Studio.chartInteractive'),'attr') ?>"><div id="odontogramSvgWrapper" dir="ltr">
<?php $nativeSvg = ChartEvidence::template(); ?>
<?php if ($nativeSvg): ?><?= $nativeSvg ?><?php else: ?>
<p><?= esc(lang('UI.patientNoOdontogramPreview')) ?></p>
<?php for ($n = 1; $n <= 32; ++$n): ?>
<button type="button" onclick="openToothModal(<?= $n ?>)"><?= $n ?> (FDI <?= ChartEvidence::secondary($n) ?>)</button>
<?php endfor; endif ?>
</div></div>
        </section>
        <aside class="chart-summary">
            <section>
                <h2><?= esc(lang('Studio.chartRecordedState')) ?></h2>
                <dl>
                    <?php foreach ([
                        'total_conditions' => 'chartRecordedEntries', 'healthy_count' => 'chartHealthy',
                        'cavities' => 'chartCavities', 'fillings' => 'chartFillings', 'crowns' => 'chartCrowns',
                        'extracted' => 'chartExtracted', 'needs_attention' => 'chartNeedsAttention',
                    ] as $key => $label): ?>
                        <div>
                            <dt><?= esc(lang('Studio.' . $label)) ?></dt>
                            <dd data-chart-count="<?= esc($key, 'attr') ?>"><?= $key === 'total_conditions' ? count($odontogram) : (int) ($stats[$key] ?? 0) ?></dd>
                        </div>
                    <?php endforeach ?>
                </dl>
            </section>
            <section>
                <h2><?= esc(lang('Studio.chartRecordActions')) ?></h2>
                <div class="chart-record-actions">
                    <button type="button" onclick="exportData(this)"><?= esc(lang('Studio.chartExport')) ?> (JSON)</button>
                    <p id="chartExportError" role="alert" hidden></p>
                    <a class="button secondary" href="<?= esc(base_url('odontogram/' . (int) $patient['id'] . '/export' . $chartQuery), 'attr') ?>"><?= esc(lang('Studio.chartArchiveHtml')) ?></a>
                    <?php if ($canEditChart): ?>
                        <section>
                            <h3 class="section-heading"><?= esc(lang('Studio.chartBulkActions')) ?></h3>
                            <p id="chart-bulk-unavailable"><?= esc(lang('Studio.chartBulkUnavailable')) ?></p>
                            <button type="button" disabled aria-describedby="chart-bulk-unavailable"><?= esc(lang('Studio.chartResetAll')) ?></button>
                            <button type="button" disabled aria-describedby="chart-bulk-unavailable"><?= esc(lang('Studio.chartMarkHealthy')) ?></button>
                        </section>
                    <?php endif ?>
                </div>
            </section>
        </aside>
    </div>
    <section class="chart-condition-records">
        <header>
            <h2><?= esc(lang('Studio.chartConditionRecords')) ?></h2>
            <p><?= esc(lang('Studio.chartRecordedConditionsHelp')) ?></p>
        </header>
        <div class="chart-table-scroll grid-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('Studio.chartConditionRecords'), 'attr') ?>">
            <table class="studio-grid chart-condition-table" data-stack-records data-grid-widths="9,7,13,12,19,17,12,11">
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
                                            <?= esc($condition_types[$condition]) ?>
                                        </span>
                                    </td>
                                    <td style="white-space:pre-wrap" dir="auto"><?= esc($toothData['condition_description'] ?? '') ?></td>
                                    <td style="white-space:pre-wrap" dir="auto"><?= esc($toothData['treatment_notes'] ?? '') ?></td>
                                    <td><span><?= esc(ChartEvidence::attention($toothData['treatment_status'])) ?></span></td>
                                    <td >
                                        <button onclick="openToothModal(<?= $i ?>)"
                                            aria-label="<?= esc($chartAction . ' ' . lang('Studio.chartTooth'), 'attr') ?> <?= $i ?> (FDI <?= ChartEvidence::secondary($i) ?>)">
                                            <?= esc($chartAction) ?>
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table></div></section>
</div>
<dialog id="toothModal" class="chart-modal" aria-labelledby="chart-tooth-title"><div class="chart-modal-panel" id="modalContent"><header><h2 id="chart-tooth-title"><?= esc(lang('Studio.chartTooth')) ?> <bdi dir="ltr" id="modalToothNumber"></bdi></h2><button type="button" onclick="closeToothModal()"><?= esc(lang('Studio.close')) ?></button></header><div class="chart-modal-body"><form id="toothForm">
                    <div class="chart-tooth-context">
                        <strong><bdi><?= esc(trim($patient['first_name'] . ' ' . $patient['last_name'])) ?></bdi> · <bdi><?= esc($patient['patient_id']) ?></bdi></strong>
                        <span><span id="toothPosition"></span> · <bdi id="toothSource"></bdi></span>
                        <?php if ($canEditChart): ?><span><?= esc(lang('Examination.chart_check')) ?></span><?php endif ?>
                    </div>
                    <?= csrf_field() ?>
                    <input type="hidden" id="toothNumber" name="tooth_number">
                    <input type="hidden" name="patient_id" value="<?= $patient['id'] ?>">
                    <input type="hidden" name="examination_id" value="<?= esc($examination_id ?? '') ?>">

                    <div>
                        <label for="condition_type" ><?= esc(lang('Studio.chartCondition')) ?></label>
                        <select id="condition_type" name="condition_type" <?= $canEditChart ? 'required autofocus' : 'disabled' ?>>
                            <option value=""><?= esc(lang('Studio.chartSelectCondition')) ?></option>
                            <?php foreach ($condition_types as $key => $label): ?>
                                <option value="<?= esc($key, 'attr') ?>"><?= esc($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="condition_description" ><?= esc(lang('Studio.chartDescription')) ?></label>
                        <textarea id="condition_description" name="condition_description" dir="auto" <?= $canEditChart ? 'aria-describedby="surface-help"' : 'readonly' ?> rows="2"  placeholder="<?= esc($canEditChart ? lang('Studio.chartDescriptionHint') : '—', 'attr') ?>"></textarea>
                        <?php if ($canEditChart): ?><p id="surface-help"><?= esc(lang('Examination.chart_surface')) ?></p><?php endif ?>
                    </div>

                    <div>
                        <label for="treatment_notes" ><?= esc(lang('Examination.follow_up_note')) ?></label>
                        <textarea id="treatment_notes" name="treatment_notes" dir="auto" <?= $canEditChart ? '' : 'readonly' ?> rows="2"  placeholder="<?= esc($canEditChart ? lang('Examination.follow_up_note_placeholder') : '—', 'attr') ?>"></textarea>
                    </div>

                    <div>
                        <label for="treatment_status" ><?= esc(lang('Examination.tooth_attention_status')) ?></label>
                        <select id="treatment_status" name="treatment_status" <?= $canEditChart ? '' : 'disabled' ?>>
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
                    <section data-chart-review hidden></section>
                    <div >
                        <div >
                            <?php if ($canEditChart): ?>
                                <button type="button" onclick="closeToothModal()"><?= esc(lang('Studio.cancel')) ?></button>
                                <button type="button" onclick="resetTooth()"><?= esc(lang('Studio.chartRemoveStatus')) ?></button>
                            <?php endif ?>
                            <?php if (has_permission('treatments', 'create')): ?>
                                <a id="createTreatmentForToothLink" href="<?= esc($treatmentCreateUrl, 'attr') ?>" >
                                    <?= esc(lang('Examination.add_treatment')) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                        <?php if ($canEditChart): ?>
                            <button type="submit"><?= esc(lang('Studio.chartApply')) ?></button>
                        <?php endif ?>
                    </div>
                </form>
            </div>
        </div>
</dialog>
<?php if ($canEditChart): ?>
<dialog id="batchModal" class="chart-modal" aria-labelledby="chart-batch-title"><div class="chart-modal-panel" id="batchModalContent"><header><div><h2 id="chart-batch-title"><?= esc(lang('Studio.chartApplySelected')) ?></h2><p><?= esc(lang('Studio.chartSelected')) ?>: <bdi id="batchModalCount">0</bdi></p></div><button type="button" onclick="closeBatchModal()"><?= esc(lang('Studio.close')) ?></button></header><div class="chart-modal-body"><form id="batchForm">
                    <div class="chart-tooth-context">
                        <strong><bdi><?= esc(trim($patient['first_name'] . ' ' . $patient['last_name'])) ?></bdi> · <bdi><?= esc($patient['patient_id']) ?></bdi></strong>
                        <bdi dir="ltr" id="batchNumbers"></bdi>
                        <span><?= esc(lang('Examination.chart_check')) ?></span>
                    </div>
                    <div>
                        <label for="batch_condition_type" ><?= esc(lang('Studio.chartCondition')) ?></label>
                        <select id="batch_condition_type" name="condition_type" required autofocus>
                            <option value=""><?= esc(lang('Studio.chartSelectCondition')) ?></option>
                            <?php foreach ($condition_types as $key => $label): ?>
                                <option value="<?= esc($key, 'attr') ?>"><?= esc($label) ?></option>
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
                    <section data-chart-review hidden></section>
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
                </form>
            </div>
        </div>
</dialog>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php
$chartLabels = [];
foreach ([
    'chartBatchOn', 'chartBatchSelect', 'chartConflict', 'chartHideLegend', 'chartNoRecordedConditions',
    'chartOutputError', 'chartReadFailed', 'chartRejected', 'chartReloaded', 'chartSaving', 'chartSelected',
    'chartReload', 'chartDescription', 'chartTreatmentNotes', 'chartTreatmentStatus', 'chartRecordedDate',
    'chartShowLegend', 'chartInteractive', 'chartTooth', 'chartUnknown', 'editRecord', 'refreshingList', 'requestDenied', 'reviewRecord',
] as $label) {
    $chartLabels[$label] = lang('Studio.' . $label);
}
foreach (['signed', 'stale', 'reviewed', 'draft'] as $label) {
    $chartLabels[$label] = lang('Odontogram.' . $label);
}
$chartLabels['patient_chart'] = lang('Examination.patient_chart');
$chartLabels['visit_chart'] = lang('Examination.visit_chart');
$chartConfig = [
    'canEdit' => (bool) $canEditChart,
    'clinicId' => (int) ($clinic_id ?? session('active_clinic_id')),
    'patientId' => (int) $patient['id'],
    'examinationId' => $isExaminationChart ? (int) $examination_id : null,
    'odontogramData' => $odontogram,
    'toothRevisions' => $canEditChart ? ($tooth_revisions ?? []) : [],
    'conditionTypes' => $condition_types,
    'conditionColors' => ChartEvidence::COLORS,
    'nativeShapes' => ChartEvidence::SHAPES,
    'secondary' => array_map([ChartEvidence::class, 'secondary'], range(1, 32)),
    'positions' => array_map(fn($p) => lang('Studio.chartPosition' . $p), ['UpperRight', 'UpperLeft', 'LowerLeft', 'LowerRight']),
    'readUrl' => $chartDataUrl,
    'updateUrl' => $canEditChart ? base_url('odontogram/update-tooth') : null,
    'resetUrl' => $canEditChart ? base_url('odontogram/reset-tooth') : null,
    'labels' => $chartLabels,
];
?>
<script type="application/json" id="chart-data"><?= json_encode($chartConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<script src="<?= base_url('assets/js/studio-chart.js') ?>?v=<?= esc(asset_version('assets/js/studio-chart.js')) ?>" defer></script>
<?= $this->endSection() ?>
