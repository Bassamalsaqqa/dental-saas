<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';
$isRtl = !empty($is_rtl);
$tr = static fn(string $key, array $params = []) => lang('Examination.' . $key, $params);

$typeKey = strtolower((string) ($examination['examination_type'] ?? ''));
$statusKey = strtolower((string) ($examination['status'] ?? ''));
$typeLabel = in_array($typeKey, ['initial', 'periodic', 'emergency', 'follow_up'], true)
    ? $tr('type_' . $typeKey) : ($typeKey ?: $tr('unknown'));
$statusLabel = in_array($statusKey, ['scheduled', 'pending', 'in_progress', 'completed', 'cancelled'], true)
    ? $tr('status_' . $statusKey) : ($statusKey ?: $tr('unknown'));
$examDate = (string) ($examination['examination_date'] ?? '');
$examDateLabel = $examDate === '' ? $tr('unknown') : (strlen($examDate) === 10 ? formatDate($examDate) : formatDateTime($examDate));
$doctorName = $examination['treating_name_snapshot'] ?? '';
$creator = trim(($examination['creator_first_name'] ?? '') . ' ' . ($examination['creator_last_name'] ?? ''));
$patientName = trim(($examination['first_name'] ?? '') . ' ' . ($examination['last_name'] ?? ''));
$patientId = (int) $examination['patient_id'];
$examId = (int) $examination['id'];
$canViewFile = $v4Can('patients', 'view');
$invoiceableChargeLines = $examination_invoiceable_charge_lines ?? [];
$invoiceableChargeLineIds = array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $invoiceableChargeLines);
$invoiceableChargeLineIds = array_values(array_filter($invoiceableChargeLineIds, static fn(int $id): bool => $id > 0));
$quote = \App\Services\ClinicalChargeLineService::invoiceQuote($invoiceableChargeLines);
$invoiceableChargeTotal = $quote ? \App\Services\ProviderCurrencySummary::native($quote['total'], $quote['currency']) : '';
$returnToContext = 'examination/' . $examId;
$clinicalNoteState = is_array($clinical_note_state ?? null) ? $clinical_note_state : ['signed' => false, 'signature' => null, 'addenda' => []];
$clinicalNoteSigned = !empty($clinicalNoteState['signed']);
if ($clinicalNoteSigned) {
    $creator = (string) ($examination['created_by'] ?? '');
}
$clinicalNoteSignature = $clinicalNoteState['signature'] ?? null;
$clinicalNoteAddenda = $clinicalNoteState['addenda'] ?? [];
$enteredInError = !empty($enteredInError);
$canAddendum = !$enteredInError && $clinicalNoteSigned && $clinicalNoteSignature && $v4Can('examinations', 'edit');
$canEdit = !$clinicalNoteSigned && $v4Can('examinations', 'edit');
$canReviewNote = $canEdit && $statusKey === 'completed';
$draft = !$clinicalNoteSigned && in_array($statusKey, ['pending', 'in_progress'], true);
$noteLabel = $clinicalNoteSigned ? $tr('note_signed_locked') : ($draft ? lang('Studio.draft') : $tr('note_unsigned'));
$recordLink = static fn(string $path): string => esc(workflow_context_url($path, $returnToContext), 'attr');
$fields = ['history_of_present_illness','clinical_findings','diagnosis','prognosis','recommendations','examination_notes'];
$missing = [];
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-settings.css') ?>?v=<?= esc(asset_version('assets/css/studio-settings.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-clinical-record.css') ?>?v=<?= esc(asset_version('assets/css/studio-clinical-record.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="clinical-record-workspace"
     <?php if (!empty($removal_revision)): ?>data-removal-revision="<?= esc($removal_revision, 'attr') ?>"<?php endif ?>>
    <header class="record-heading">
        <div>
            <p><?= esc($tr('examination_details')) ?> · <bdi dir="ltr"><?= esc($examination['examination_id'] ?? '') ?></bdi></p>
            <h1><bdi><?= esc($patientName) ?></bdi> <bdi class="clinical-file-id" dir="ltr"><?= esc($examination['patient_number'] ?? '') ?></bdi></h1>
            <?php if ($canReviewNote): ?>
                <span class="clinical-record-status clinical-record-status--warning"><?= esc($noteLabel) ?></span>
            <?php else: ?>
                <a class="clinical-record-status <?= $clinicalNoteSigned ? '' : 'clinical-record-status--warning' ?>" href="#clinical-review"><?= esc($noteLabel) ?></a>
            <?php endif ?>
        </div>
        <nav class="clinical-actions">
            <a class="button secondary" href="<?= esc(workflow_back('examinations', $return_to ?? null), 'attr') ?>"><?= esc($tr('back')) ?></a>
            <?php if (!$enteredInError && $canViewFile): ?>
                <a class="button primary" href="<?= $recordLink('odontogram/' . $patientId . '?examination_id=' . $examId) ?>"><?= $studioIcon('tooth') ?><?= esc($tr('open_visit_chart')) ?></a>
            <?php endif ?>
            <?php if ($clinicalNoteSigned && $clinicalNoteAddenda): ?>
                <a class="button secondary" href="#latest-addendum"><?= esc(lang('ClinicalReview.latest')) ?></a>
            <?php endif ?>
            <?php if ($canAddendum): ?>
                <a class="button secondary" href="#clinical-review"><?= esc($tr('add_note_addendum')) ?></a>
            <?php endif ?>
            <?php if ($canReviewNote): ?>
                <a class="button secondary" href="#clinical-review"><?= esc($tr('review_note')) ?></a>
            <?php endif ?>
            <?php if ($canEdit): ?>
                <a class="button secondary" href="<?= esc(workflow_context_url($returnToContext . '/edit', $return_to ?? null), 'attr') ?>"><?= esc($tr('edit_examination')) ?></a>
            <?php endif ?>
            <?php if (!$clinicalNoteSigned && $v4Can('examinations', 'view') && $v4Can('examinations', 'create')): ?>
                <a class="button secondary" href="<?= esc(workflow_context_url($returnToContext . '/duplicate', $return_to ?? null), 'attr') ?>"><?= esc(lang('Studio.copyExam')) ?></a>
            <?php endif ?>
            <?php if (!$enteredInError && $v4Can('examinations', 'view')): ?>
                <?= view('components/clinical_print', ['printPath' => $returnToContext]) ?>
            <?php endif ?>
        </nav>
    </header>
    <?php if ($enteredInError): ?>
        <p class="form-notice form-notice--error" role="status"><?= esc(lang('ClinicalReview.enteredError')) ?></p>
        <nav class="clinical-actions">
            <?php if ($v4Can('examinations', 'create')): ?>
                <a class="button primary" href="<?= base_url('examination/create') ?>"><?= esc(lang('ClinicalReview.freshExam')) ?></a>
            <?php endif ?>
            <?php if ($v4Can('finance', 'view')): ?>
                <a class="button secondary" href="#billing-review"><?= esc(lang('ClinicalReview.reviewBilling')) ?></a>
            <?php endif ?>
        </nav>
    <?php endif ?>
    <?php if (session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif ?>
    <?php if (!empty($chart_invalid)): ?><p class="form-notice form-notice--error" role="alert"><?= esc(lang('Studio.chartConflict')) ?></p><?php endif ?>
    <dl class="clinical-context-strip">
        <?php foreach ([
            [$tr('examination_date'), $examDateLabel],
            [$tr('column_type'), $typeLabel],
            [$tr('status'), $statusLabel],
            [lang('DoctorScheduleSettings.treating'), $doctorName ?: $tr('unknown')],
            [$tr($clinicalNoteSigned ? 'creator_id' : 'created_by'), $creator ?: $tr('unknown')],
        ] as [$label, $value]): ?>
            <div><dt><?= esc($label) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>
    <div class="clinical-record-layout">
        <div class="clinical-record-narrative">
            <section class="record-panel">
                <?php if ($clinicalNoteSigned): ?><p class="clinical-record-status"><?= esc(lang('ClinicalReview.original')) ?></p><?php endif ?>
                <header><h2><?= esc($tr('chief_complaint')) ?></h2></header>
                <p class="clinical-narrative clinical-primary-narrative" dir="auto"><?= esc(($examination['chief_complaint'] ?? '') !== '' ? $examination['chief_complaint'] : $tr('na')) ?></p>
            </section>
            <section class="record-panel">
                <header><h2><?= esc($tr('clinical_summary')) ?></h2></header>
                <div class="clinical-narrative-sections">
                    <?php foreach ($fields as $key): ?>
                        <?php if (($examination[$key] ?? '') === '') { $missing[] = $tr($key); continue; } ?>
                        <section>
                            <h3><?= esc($tr($key)) ?></h3>
                            <p class="clinical-narrative" dir="auto"><?= esc($examination[$key]) ?></p>
                        </section>
                    <?php endforeach ?>
                    <?php if ($missing): ?>
                        <p class="clinical-omitted"><strong><?= esc($tr('not_recorded')) ?></strong> <?= esc(implode($isRtl ? '، ' : ', ', $missing)) ?></p>
                    <?php endif ?>
                </div>
            </section>
            <?php if (!empty($noteMessage)): ?>
                <p id="note-feedback" class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc($noteMessage) ?></p>
            <?php endif ?>
            <?= view('examination/partials/clinical_note_governance', [
                'examination' => $examination, 'status_key' => $statusKey,
                'record_revision' => $record_revision ?? null,
                'enteredInError' => $enteredInError, 'errorReview' => $errorReview ?? null,
                'clinical_note_signed' => $clinicalNoteSigned, 'clinical_note_signature' => $clinicalNoteSignature,
                'clinical_note_addenda' => $clinicalNoteAddenda, 'draft' => $addendumDraft ?? [],
            ]) ?>
            <?php if ($canEdit && $statusKey !== 'completed'): ?>
                <form method="post" class="record-panel clinical-review-action" action="<?= base_url($returnToContext . '/complete') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="record_revision" value="<?= esc($record_revision ?? '', 'attr') ?>">
                    <?php if (!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to, 'attr') ?>"><?php endif ?>
                    <p><?= esc($tr('finalize_help')) ?></p>
                    <button type="submit" class="button primary"><?= esc($tr('finalize_assessment')) ?></button>
                </form>
            <?php endif ?>
            <?php if ($canViewFile && !empty($odontogram) && empty($chart_invalid)): ?>
                <section class="record-panel">
                    <header><h2><?= esc($tr('chart_scope')) ?></h2></header>
                    <?php foreach ($odontogram as $row): ?>
                        <section class="clinical-chart-finding">
                            <h3><?= esc($tr(!empty($row['inherited_from_baseline']) ? 'patient_chart' : 'visit_chart')) ?></h3>
                            <dl>
                                <?php foreach (\App\Services\ChartEvidence::finding($row) as $label => $value): ?>
                                    <?php if ($value === null || $value === '') continue; ?>
                                    <div><dt><?= esc(lang($label)) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
                                <?php endforeach ?>
                            </dl>
                        </section>
                    <?php endforeach ?>
                </section>
            <?php endif ?>
            <section class="record-panel">
                <header class="clinical-panel-heading"><h2><?= esc($tr('related_treatments')) ?></h2></header>
                <div class="clinical-related-list">
                    <?php foreach ($treatments ?? [] as $row): ?>
                        <?php $status = $row['status'] ?? ''; $label = lang('Treatment.status_values')[$status] ?? $status; ?>
                        <?php if ($v4Can('treatments', 'view')): ?>
                            <a href="<?= $recordLink('treatment/' . (int) $row['id']) ?>">
                                <strong><bdi><?= esc(\App\Libraries\TreatmentCatalog::recordName($row)) ?></bdi>
                                    <?php if (trim((string) ($row['tooth_number'] ?? '')) !== ''): ?>
                                        · <?= esc($tr('tooth')) ?> <bdi dir="ltr"><?= esc($row['tooth_number']) ?></bdi>
                                    <?php endif ?>
                                </strong><span><?= esc($label) ?></span>
                            </a>
                        <?php else: ?>
                            <p><bdi><?= esc(\App\Libraries\TreatmentCatalog::recordName($row)) ?></bdi> · <?= esc($label) ?></p>
                        <?php endif ?>
                    <?php endforeach ?>
                    <?php if (empty($treatments)): ?><p class="clinical-empty"><?= esc($tr('no_treatments_recorded')) ?></p><?php endif ?>
                </div>
            </section>
        </div>
        <aside class="clinical-record-context">
            <?php if ($canViewFile || $v4Can('treatments', 'create') || $v4Can('patients', 'edit') || $v4Can('appointments', 'create') || ($v4Can('finance', 'create') && $invoiceableChargeLineIds && $quote)): ?>
                <section class="record-panel clinical-next-work">
                    <header><h2><?= esc($tr('workflow_heading')) ?></h2></header>
                    <nav class="clinical-workflow-actions">
                        <?php if ($canViewFile): ?>
                            <a class="button secondary" href="<?= $recordLink('patient/' . $patientId) ?>"><?= esc(lang('UI.patientProfile')) ?></a>
                        <?php endif ?>
                        <?php if (!$enteredInError && $v4Can('treatments', 'create')): ?>
                            <a class="button secondary" href="<?= $recordLink('treatment/create?examination_id=' . $examId) ?>"><?= esc($tr('add_treatment')) ?></a>
                        <?php endif ?>
                        <?php if (!$enteredInError && $v4Can('patients', 'edit')): ?>
                            <a class="button secondary" href="<?= $recordLink('contracts/create/' . $patientId . '?examination_id=' . $examId) ?>"><?= esc($tr(!empty($latest_contract) ? 'add_new_plan' : 'add_treatment_plan')) ?></a>
                        <?php endif ?>
                        <?php if ($v4Can('finance', 'create') && $invoiceableChargeLineIds && $quote): ?>
                            <a class="button secondary" href="<?= $recordLink('finance/create?' . http_build_query(['patient_id' => $patientId, 'transaction_type' => 'invoice', 'clinical_charge_line_ids' => $invoiceableChargeLineIds])) ?>"><?= esc($tr('create_invoice_from_work')) ?> · <bdi><?= esc($invoiceableChargeTotal) ?></bdi></a>
                        <?php endif ?>
                        <?php if (!$enteredInError && $v4Can('appointments', 'create')): ?>
                            <a class="button secondary" href="<?= $recordLink('appointment/create?' . http_build_query(['patient_id' => $patientId, 'appointment_type' => 'follow_up', 'examination_id' => $examId])) ?>"><?= esc(lang('ClinicalReview.followUp')) ?></a>
                        <?php endif ?>
                    </nav>
                </section>
            <?php endif ?>
<section class="record-panel">
    <header><h2><?= esc($tr('medical_dental_history')) ?></h2></header>
    <?php
    $healthFlags = [];
    foreach (['medical_changes', 'medication_changes', 'allergies_reactions', 'pregnancy', 'current_symptoms'] as $field) {
        if (!empty($examination['health_update_' . $field])) $healthFlags[] = $tr('health_' . $field);
    }
    $hasHistory = false;
    foreach ($healthFlags as $label): ?>
        <p class="clinical-persisted-alert"><?= esc($label) ?></p>
    <?php endforeach; ?>
    <?php foreach (['health_update_details', 'medical_history', 'dental_history'] as $key):
        if (($examination[$key] ?? '') === '') continue;
        $hasHistory = true;
        $label = $key === 'medical_history' ? 'earlier_medical_history' : $key;
    ?>
        <section class="clinical-history-entry">
            <h3><?= esc($tr($label)) ?></h3>
            <p class="clinical-narrative"><?= esc($examination[$key]) ?></p>
        </section>
    <?php endforeach; ?>
    <?php if (!$healthFlags && !$hasHistory): ?>
        <p class="clinical-empty"><?= esc($tr('no_medical_dental_history_recorded')) ?></p>
    <?php endif; ?>
</section>
            <?php if ($canViewFile): ?>
                <section class="record-panel">
                    <header><h2><?= esc($tr('treatment_plan')) ?></h2></header>
                    <?php if (!empty($latest_contract)): ?>
                        <?php $contractStatus = \App\Services\PatientWorkspaceTimelinePresenter::displayStatus(['type'=>'contract', 'status'=>$latest_contract['status'] ?? '']); ?>
                        <p><?= esc($tr('contract_summary', ['id'=>$latest_contract['id'], 'status'=>$contractStatus])) ?></p>
                        <p><?= esc($tr('total')) ?> <bdi><?= esc(\App\Services\ProviderCurrencySummary::native($latest_contract['total_cost'] ?? null, $latest_contract['currency'] ?? null)) ?></bdi></p>
                        <a class="button secondary" href="<?= $recordLink('contracts/' . (int) $latest_contract['id']) ?>"><?= esc($tr('view')) ?></a>
                    <?php else: ?>
                        <p class="clinical-empty"><?= esc($tr('treatment_plan_hint')) ?></p>
                    <?php endif ?>
                </section>
            <?php endif ?>
            <?php if ($v4Can('appointments', 'view')): ?>
                <section class="record-panel">
                    <header><h2><?= esc($tr('next_appointment')) ?></h2></header>
                    <?php if (!empty($next_appointment)): ?>
                        <a class="clinical-related-record" href="<?= $recordLink('appointment/' . (int) $next_appointment['id']) ?>">
                            <strong><bdi dir="ltr"><?= esc(formatDate($next_appointment['appointment_date']) . ' · ' . formatTime($next_appointment['appointment_time'])) ?></bdi></strong>
                            <small><?= esc(\App\Services\PatientWorkspaceTimelinePresenter::displayStatus(['type'=>'appointment', 'status'=>$next_appointment['status'] ?? ''])) ?></small>
                        </a>
                    <?php else: ?><p class="clinical-empty"><?= esc($tr('no_next_appointment_scheduled')) ?></p><?php endif ?>
                </section>
            <?php endif ?>
        </aside>
    </div>
<?php if ($v4Can('finance', 'view')): ?>
<div id="billing-review" tabindex="-1">
<?= view('components/studio_money_trail',['money_trail'=>$money_trail??[],'is_rtl'=>$isRtl,'return_to'=>$returnToContext,'patient_id'=>(int)$examination['patient_id']]) ?>
</div>
<?php endif; ?>
<?php if (!empty($versions)): ?><?= view('components/clinical_versions', ['versions'=>$versions, 'return_to'=>$return_to ?? null]) ?><?php endif ?>
</div>
<?php if ($canAddendum): ?>
    <?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?php endif ?>
<?= $this->endSection() ?>
<?php if ($canAddendum): ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script>
<?= $this->endSection() ?>
<?php endif ?>
