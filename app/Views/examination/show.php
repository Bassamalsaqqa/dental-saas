<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';
$isRtl = !empty($is_rtl);
$tr = static fn(string $key, array $params = []) => lang('Examination.' . $key, $params);

$typeLabels = ['initial' => $tr('type_initial'), 'periodic' => $tr('type_periodic'), 'emergency' => $tr('type_emergency'), 'follow_up' => $tr('type_follow_up')];
$statusLabels = ['pending' => $tr('status_pending'), 'in_progress' => $tr('status_in_progress'), 'completed' => $tr('status_completed'), 'cancelled' => $tr('status_cancelled')];
$typeKey = strtolower((string)($examination['examination_type'] ?? 'follow_up'));
$statusKey = strtolower((string)($examination['status'] ?? 'pending'));
$typeLabel = $typeLabels[$typeKey] ?? $tr('type_follow_up');
$statusLabel = $statusLabels[$statusKey] ?? $tr('status_pending');
$doctorName = $examination['treating_name_snapshot'] ?? '';
$creator = trim(($examination['creator_first_name'] ?? '') . ' ' . ($examination['creator_last_name'] ?? ''));
$patientName = trim(($examination['first_name'] ?? '') . ' ' . ($examination['last_name'] ?? ''));
$patientGender = strtolower((string)($examination['gender'] ?? 'other'));
$treatmentCount = is_array($treatments ?? null) ? count($treatments) : 0;
$invoiceableChargeLines = $examination_invoiceable_charge_lines ?? [];
$invoiceableChargeLineIds = array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $invoiceableChargeLines);
$invoiceableChargeLineIds = array_values(array_filter($invoiceableChargeLineIds, static fn(int $id): bool => $id > 0));
$quote = \App\Services\ClinicalChargeLineService::invoiceQuote($invoiceableChargeLines);
$invoiceableChargeTotal = $quote ? \App\Services\ProviderCurrencySummary::native($quote['total'], $quote['currency']) : '';
$odontogramConditionCount = (int)($odontogram_stats['total_conditions'] ?? (is_array($odontogram ?? null) ? count($odontogram) : 0));
$returnToContext = 'examination/' . (int) ($examination['id'] ?? 0);
$clinicalNoteState = is_array($clinical_note_state ?? null) ? $clinical_note_state : ['signed' => false, 'signature' => null, 'addenda' => []];
$clinicalNoteSigned = !empty($clinicalNoteState['signed']);
if ($clinicalNoteSigned) {
    $creator = (string) ($examination['created_by'] ?? '');
}
$clinicalNoteSignature = $clinicalNoteState['signature'] ?? null;
$clinicalNoteAddenda = $clinicalNoteState['addenda'] ?? [];

?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-settings.css') ?>?v=<?= esc(asset_version('assets/css/studio-settings.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-clinical-record.css') ?>?v=<?= esc(asset_version('assets/css/studio-clinical-record.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="clinical-record-workspace"><header class="record-heading"><div><h1><?= esc($tr('examination_details')) ?></h1><p><?= esc($patientName).' · '.esc($examination['patient_number']??'').' · '.esc($examination['examination_id']??'') ?></p></div><nav class="clinical-actions"><a class="button secondary" href="<?= esc(workflow_back('examinations',$return_to??null),'attr') ?>"><?= esc($tr('back')) ?></a><?php if(!$clinicalNoteSigned&&$v4Can('examinations','edit')): ?><a class="button secondary" href="<?= esc(workflow_context_url('examination/'.(int)$examination['id'].'/edit',$return_to??null),'attr') ?>"><?= esc($tr('edit_examination')) ?></a><?php endif; ?><?php if(!$clinicalNoteSigned&&$v4Can('examinations','view')&&$v4Can('examinations','create')): ?>
<a class="button secondary" href="<?= esc(workflow_context_url('examination/'.(int)$examination['id'].'/duplicate',$return_to??null),'attr') ?>"><?= esc(lang('Studio.copyExam')) ?></a>
<?php endif; ?><?php if($v4Can('examinations','view')): ?><?= view('components/clinical_print', ['printPath'=>'examination/'.(int)$examination['id']]) ?><?php endif; ?></nav></header>
<?php if(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<dl class="clinical-context-strip"><div><dt><?= esc($tr('examination_date')) ?></dt><dd><?= esc(formatDateTime($examination['examination_date'])) ?></dd></div><div><dt><?= esc($tr('column_type')) ?></dt><dd><?= esc($typeLabel) ?></dd></div><div><dt><?= esc($tr('status')) ?></dt><dd><?= esc($statusLabel) ?></dd></div><div><dt><?= esc(lang('DoctorScheduleSettings.treating')) ?></dt><dd><?= esc($doctorName?:$tr('unknown')) ?></dd></div><div><dt><?= esc($tr($clinicalNoteSigned ? 'creator_id' : 'created_by')) ?></dt><dd><?= esc($creator?:$tr('unknown')) ?></dd></div></dl>
<div class="clinical-record-layout"><div class="clinical-record-narrative"><section class="record-panel"><header><h2><?= esc($tr('chief_complaint')) ?></h2></header><p class="clinical-narrative clinical-primary-narrative"><?= esc($examination['chief_complaint']?:$tr('na')) ?></p></section>
<section class="record-panel"><header><h2><?= esc($tr('clinical_summary')) ?></h2></header><div class="clinical-narrative-sections"><?php foreach(['history_of_present_illness','clinical_findings','diagnosis','prognosis','recommendations','examination_notes'] as $key): ?><section><h3><?= esc($tr($key)) ?></h3><p class="clinical-narrative"><?= esc($examination[$key]??'')!==''?esc($examination[$key]):esc($tr('na')) ?></p></section><?php endforeach; ?></div></section>
<?= view('examination/partials/clinical_note_governance',['examination'=>$examination,'status_key'=>$statusKey,'clinical_note_signed'=>$clinicalNoteSigned,'clinical_note_signature'=>$clinicalNoteSignature,'clinical_note_addenda'=>$clinicalNoteAddenda,'draft'=>$addendumDraft??[]]) ?>
<section class="record-panel"><header class="clinical-panel-heading"><h2><?= esc($tr('related_treatments')) ?></h2><?php if($v4Can('treatments','create')): ?><a class="button secondary" href="<?= esc(workflow_context_url('treatment/create?examination_id='.(int)$examination['id'],$returnToContext),'attr') ?>"><?= esc($tr('add_treatment')) ?></a><?php endif; ?></header><div class="clinical-related-list"><?php foreach($treatments??[] as $row): ?><a href="<?= esc(workflow_context_url('treatment/'.(int)$row['id'],$returnToContext),'attr') ?>"><strong><?= esc($row['treatment_name']??'') ?></strong><span><?= esc($row['status']??'') ?></span></a><?php endforeach; ?><?php if(empty($treatments)): ?><p class="clinical-empty"><?= esc($tr('no_treatments_recorded')) ?></p><?php endif; ?></div></section>
</div><aside class="clinical-record-context"><section class="record-panel clinical-next-work"><header><h2><?= esc($tr('workflow_heading')) ?></h2></header><?php if (!empty($chart_invalid)): ?><p role="alert"><?= esc(lang('Studio.chartConflict')) ?></p><?php endif; ?><nav class="clinical-workflow-actions"><?php if($v4Can('odontogram','view')): ?><a class="button primary" href="<?= esc(workflow_context_url('odontogram/'.(int)$examination['patient_id'].'?examination_id='.(int)$examination['id'],$returnToContext),'attr') ?>"><?= $studioIcon('tooth') ?><?= esc($tr('open_visit_chart')) ?></a><?php endif; ?><a class="button secondary" href="<?= esc(workflow_context_url('patient/'.(int)$examination['patient_id'],$returnToContext),'attr') ?>"><?= esc(lang('UI.patientProfile')) ?></a>
<?php if($v4Can('treatments','create')): ?><a class="button secondary" href="<?= esc(workflow_context_url('treatment/create?examination_id='.(int)$examination['id'],$returnToContext),'attr') ?>"><?= esc($tr('add_treatment')) ?></a><a class="button secondary" href="<?= esc(workflow_context_url('contracts/create/'.(int)$examination['patient_id'].'?examination_id='.(int)$examination['id'],$returnToContext),'attr') ?>"><?= esc($tr(!empty($latest_contract)?'add_new_plan':'add_treatment_plan')) ?></a><?php endif; ?><?php if($v4Can('finance','create')&&$invoiceableChargeLineIds&&$quote): ?><a class="button secondary" href="<?= esc(workflow_context_url('finance/create?'.http_build_query(['patient_id'=>(int)$examination['patient_id'],'transaction_type'=>'invoice','clinical_charge_line_ids'=>$invoiceableChargeLineIds]),$returnToContext),'attr') ?>"><?= esc($tr('create_invoice_from_work')) ?> · <?= esc($invoiceableChargeTotal) ?></a><?php endif; ?><?php if($v4Can('appointments','create')): ?><a class="button secondary" href="<?= esc(workflow_context_url('appointment/create?'.http_build_query(['patient_id'=>(int)$examination['patient_id'],'appointment_type'=>'follow_up','examination_id'=>(int)$examination['id']]),$returnToContext),'attr') ?>"><?= esc($tr('schedule_follow_up')) ?></a><?php endif; ?></nav><?php if($statusKey!=='completed'&&$v4Can('examinations','edit')): ?><form method="post" action="<?= base_url('examination/'.(int)$examination['id'].'/complete') ?>"><?= csrf_field() ?><?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?><button type="submit" class="button primary"><?= esc($tr('finalize_assessment')) ?></button></form><?php endif; ?></section>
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
<section class="record-panel"><header><h2><?= esc($tr('treatment_plan')) ?></h2></header><?php if(!empty($latest_contract)): ?><p><?= esc($tr('contract_summary',['id'=>$latest_contract['id'],'status'=>ucfirst($latest_contract['status']??'draft')])) ?></p><p><?= esc($tr('total')).' '.esc(formatCurrency($latest_contract['total_cost']??0)) ?></p><a class="button secondary" href="<?= esc(workflow_context_url('contracts/'.(int)$latest_contract['id'],$returnToContext),'attr') ?>"><?= esc($tr('view')) ?></a><?php else: ?><p class="clinical-empty"><?= esc($tr('treatment_plan_hint')) ?></p><?php endif; ?></section>
<section class="record-panel"><header><h2><?= esc($tr('next_appointment')) ?></h2></header><?php if(!empty($next_appointment)): ?><a class="clinical-related-record" href="<?= esc(workflow_context_url('appointment/'.(int)$next_appointment['id'],$returnToContext),'attr') ?>"><strong><?= esc(formatDate($next_appointment['appointment_date']).' · '.formatTime($next_appointment['appointment_time'])) ?></strong><small><?= esc($next_appointment['status']??'') ?></small></a><?php else: ?><p class="clinical-empty"><?= esc($tr('no_next_appointment_scheduled')) ?></p><?php endif; ?></section></aside></div>
<?php if ($v4Can('finance', 'view')): ?>
<?= view('components/studio_money_trail',['money_trail'=>$money_trail??[],'is_rtl'=>$isRtl,'return_to'=>$returnToContext,'patient_id'=>(int)$examination['patient_id']]) ?>
<?php endif; ?>
</div>
<?= $this->endSection() ?>
