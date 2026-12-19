<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';$tr=static fn(string $key,array $params=[])=>lang('Inventory.'.$key,$params); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$isRtl = !empty($is_rtl);
$returnToContext = (string) ($return_to_context ?? ('appointment/' . (int) ($appointment['id'] ?? 0)));
$contextPatient = $appointment_context_patient ?? null;
$linkedExaminations = is_array($appointment_linked_examinations ?? null) ? $appointment_linked_examinations : [];
$linkedTreatments = is_array($appointment_linked_treatments ?? null) ? $appointment_linked_treatments : [];
$checkout = is_array($appointment_checkout ?? null) ? $appointment_checkout : [];
$checkoutCompletion = is_array($appointment_checkout_completion ?? null) ? $appointment_checkout_completion : [];
$moneySummary = is_array($appointment_money_summary ?? null) ? $appointment_money_summary : [];
$canViewFinance = $v4Can('finance', 'view');
$invoiceableChargeLineIds = $checkout['invoiceable_charge_line_ids'] ?? [];
$quote = $checkout['quote'] ?? null;
$invoiceableChargeTotal = $quote ? \App\Services\ProviderCurrencySummary::native($quote['total'], $quote['currency']) : '';
$hasMixedInvoiceableCurrencies = !empty($checkout['has_mixed_invoiceable_currencies']);
$checkoutClinicalState = (string) ($checkout['clinical_state'] ?? 'not_recorded');
$checkoutBillingState = (string) ($checkout['billing_state'] ?? 'not_captured');
$checkoutSettlementState = (string) ($checkout['settlement_state'] ?? 'no_invoice');
$checkoutStatePresentation = [
    'clinical' => [
        'not_recorded' => ['label' => lang('UI.checkoutClinicalNotRecorded'), 'class' => 'bg-slate-100 text-slate-700 ring-slate-200', 'icon' => 'fas fa-circle-minus'],
        'needs_review' => ['label' => lang('UI.checkoutClinicalNeedsReview'), 'class' => 'bg-amber-100 text-amber-800 ring-amber-200', 'icon' => 'fas fa-triangle-exclamation'],
        'reviewed' => ['label' => lang('UI.checkoutClinicalReviewed'), 'class' => 'bg-emerald-100 text-emerald-800 ring-emerald-200', 'icon' => 'fas fa-circle-check'],
    ],
    'billing' => [
        'not_captured' => ['label' => lang('UI.checkoutBillingNotCaptured'), 'class' => 'bg-slate-100 text-slate-700 ring-slate-200', 'icon' => 'fas fa-circle-minus'],
        'ready_to_invoice' => ['label' => lang('UI.checkoutBillingReady'), 'class' => 'bg-amber-100 text-amber-800 ring-amber-200', 'icon' => 'fas fa-file-invoice-dollar'],
        'invoiced' => ['label' => lang('UI.checkoutBillingInvoiced'), 'class' => 'bg-emerald-100 text-emerald-800 ring-emerald-200', 'icon' => 'fas fa-circle-check'],
    ],
    'settlement' => [
        'no_invoice' => ['label' => lang('UI.checkoutSettlementNoInvoice'), 'class' => 'bg-slate-100 text-slate-700 ring-slate-200', 'icon' => 'fas fa-circle-minus'],
        'balance_due' => ['label' => lang('UI.checkoutSettlementBalanceDue'), 'class' => 'bg-rose-100 text-rose-800 ring-rose-200', 'icon' => 'fas fa-wallet'],
        'settled' => ['label' => lang('UI.checkoutSettlementSettled'), 'class' => 'bg-emerald-100 text-emerald-800 ring-emerald-200', 'icon' => 'fas fa-circle-check'],
    ],
];
$clinicalPresentation = $checkoutStatePresentation['clinical'][$checkoutClinicalState]
    ?? $checkoutStatePresentation['clinical']['not_recorded'];
$billingPresentation = $checkoutStatePresentation['billing'][$checkoutBillingState]
    ?? $checkoutStatePresentation['billing']['not_captured'];
$settlementPresentation = $checkoutStatePresentation['settlement'][$checkoutSettlementState]
    ?? $checkoutStatePresentation['settlement']['no_invoice'];
$checkoutCompletionIssueLabels = [
    'clinical_work_unresolved' => lang('UI.checkoutIssueClinicalWork'),
    'charges_uninvoiced' => lang('UI.checkoutIssueUninvoicedCharges'),
    'mixed_currency_charges' => lang('UI.checkoutIssueMixedCurrencies'),
    'balance_due' => lang('UI.checkoutIssueBalanceDue'),
    'contextual_link_review' => lang('UI.checkoutIssueContextualLink'),
];
$checkoutCompletionIssueCodes = is_array($checkoutCompletion['issue_codes'] ?? null)
    ? $checkoutCompletion['issue_codes']
    : [];
$primaryLinkedExamination = $linkedExaminations[0] ?? null;
$currentVisitStage = (string) ($appointment['status'] ?? 'scheduled');
$visitStageOrder = ['scheduled', 'confirmed', 'arrived', 'ready', 'in_chair', 'checkout', 'completed'];
$allowedVisitStages = is_array($appointment_allowed_visit_stages ?? null) ? $appointment_allowed_visit_stages : [];
$visitIsClosed = !empty($appointment_visit_is_closed);
$visitStageLabels = [
    'scheduled' => lang('UI.appointmentStageScheduled'),
    'confirmed' => lang('UI.appointmentStageConfirmed'),
    'arrived' => lang('UI.appointmentStageArrived'),
    'ready' => lang('UI.appointmentStageReady'),
    'in_chair' => lang('UI.appointmentStageInChair'),
    'checkout' => lang('UI.appointmentStageCheckout'),
    'completed' => lang('UI.appointmentStageCompleted'),
    'cancelled' => lang('UI.appointmentStageCancelled'),
    'no_show' => lang('UI.appointmentStageNoShow'),
];
?>

<div class="record-workspace visit-workspace"><header class="record-heading"><div><h1><?= esc(trim(($appointment['first_name']??'').' '.($appointment['last_name']??''))) ?></h1><p><?= esc($appointment['appointment_id']) ?> · <?= esc($visitStageLabels[$currentVisitStage]??$currentVisitStage) ?></p></div><nav class="care-actions"><a class="button secondary" href="<?= esc(workflow_back('appointments',$return_to??null),'attr') ?>"><?= esc(lang('Studio.back')) ?></a><?= view('components/clinical_print', ['printPath' => 'appointment/'.(int)$appointment['id']]) ?>
<?php if (in_array($currentVisitStage, ['cancelled', 'no_show'], true) && (int) ($appointment['patient_id'] ?? 0) > 0 && $v4Can('appointments', 'create')): ?>
    <?php $bookingReturn = preg_match('#^appointments?(?:[?]|$)#', $return_to ?? '') ? $return_to : ''; ?>
    <a class="button primary" href="<?= esc(workflow_context_url('appointment/create?patient_id=' . (int) $appointment['patient_id'], $bookingReturn), 'attr') ?>"><?= esc(lang('Studio.rebook')) ?></a>
<?php endif ?>
<?php if($v4Can('appointments','edit')): ?><a class="button primary" href="<?= base_url('appointment/'.(int)$appointment['id'].'/edit?return_to='.rawurlencode($returnToContext)) ?>"><?= esc(lang('Studio.editRecord')) ?></a><?php endif; ?><?php if(empty($deletion_protected) && $v4Can('appointments','delete')): ?><button class="button destructive" type="button" data-dialog="visit-delete-dialog"><?= esc(lang('Studio.delete')) ?></button><?php endif; ?></nav></header>
<?php if(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<?php if (!empty($schedule_amendment)): ?>
    <section class="record-panel">
        <h2><?= esc(lang('DoctorSchedulingOutcome.effectiveSchedule')) ?></h2>
        <p><bdi><?= esc(formatDate($schedule_amendment['appointment_date']) . ' · ' . formatTime($schedule_amendment['appointment_time'])) ?></bdi>
            <?= esc($schedule_amendment['chair_name'] ?? '') ?>
            <?php if (!empty($schedule_amendment['room_name_snapshot'])): ?>
                · <?= esc($schedule_amendment['room_name_snapshot']) ?>
            <?php endif ?></p>
        <dl class="record-visit-context">
            <div><dt><?= esc(lang('Studio.duration')) ?></dt><dd><?= (int) $schedule_amendment['duration'] ?> <?= esc(lang('Studio.minutes')) ?></dd></div>
            <div><dt><?= esc(lang('DoctorSchedulingOutcome.amendmentReason')) ?></dt><dd class="care-preserve-lines"><?= esc($schedule_amendment['reason']) ?></dd></div>
            <div><dt><?= esc(lang('DoctorSchedulingOutcome.originalSchedule')) ?></dt><dd><bdi><?= esc(formatDate($appointment['appointment_date']) . ' · ' . formatTime($appointment['appointment_time'])) ?></bdi></dd></div>
        </dl>
    </section>
<?php endif ?>
<section class="record-panel"><dl class="record-visit-context"><?php foreach(['appointment_date'=>['Studio.visit_time',formatDate($appointment['appointment_date']).' · '.formatTime($appointment['appointment_time'])],'duration'=>['Studio.duration',(int)$appointment['duration'].' '.lang('Studio.minutes')],'chair_name'=>[!empty($appointment['provider_user_id'])?'DoctorScheduling.doctorRequired':'Studio.resource',!empty($appointment['provider_user_id'])?\App\Libraries\ProviderDisplayLabel::forOption($appointment['provider_user_id'],$appointment['chair_name']??''):($appointment['chair_name']??'—')],'room_name_snapshot'=>['ClinicRooms.required',\App\Libraries\AppointmentRoomLabel::forAppointment($appointment) ?: lang('Studio.notAssigned')],'appointment_type'=>['Studio.visit_type',lang('Studio.type_'.$appointment['appointment_type'])],'phone'=>['Studio.phone',$appointment['phone']??'—'],'created_at'=>['Inventory.created',!empty($appointment['created_at'])?formatDateTime($appointment['created_at']):'—']] as [$label,$value]): ?><div><dt><?= esc(lang($label)) ?></dt><dd><?= esc($value) ?></dd></div><?php endforeach; ?></dl><?php if(!empty($appointment['notes'])): ?><h2 class="care-notes-title"><?= esc(lang('Inventory.notes')) ?></h2><p class="care-preserve-lines"><?= esc($appointment['notes']) ?></p><?php endif; ?></section>
<?php if (!empty($appointment['patient_id']) && $v4Can('patients','view')): ?>
<?= view('components/clinical_alerts', ['alertPatientId' => $appointment['patient_id'], 'alertPicker' => false]) ?>
<?php endif ?>
<div class="record-layout record-layout--visit"><section class="record-panel record-next"><h2><?= esc(lang('Studio.visitProgress')) ?></h2><div class="record-next-actions"><?php if($v4Can('appointments','edit')):foreach($allowedVisitStages as $targetStage):$needsCheckoutAcknowledgement=$targetStage==='completed'&&!empty($checkoutCompletion['requires_override']); ?>
<form method="post" action="<?= base_url('appointment/'.(int)$appointment['id'].'/transition') ?>"><?= csrf_field() ?><input name="status" type="hidden" value="<?= esc($targetStage,'attr') ?>"><input name="expected_status" type="hidden" value="<?= esc($currentVisitStage,'attr') ?>"><input name="return_to" type="hidden" value="<?= esc($returnToContext,'attr') ?>">
<?php if($needsCheckoutAcknowledgement): ?><p><?= esc(lang($canViewFinance ? 'UI.checkoutCompletionNeedsReview' : 'UI.checkoutReviewRequired')) ?></p><ul><?php foreach($checkoutCompletionIssueCodes as $code): ?><li><?= esc($checkoutCompletionIssueLabels[$code]??$code) ?></li><?php endforeach; ?></ul><label><input type="checkbox" name="checkout_override" value="1" required <?= old('checkout_override')?'checked':'' ?>><?= esc(lang('UI.checkoutCompletionAcknowledge')) ?></label><div class="form-field"><label for="completion-reason"><?= esc(lang('UI.checkoutCompletionReason')) ?></label><textarea id="completion-reason" name="checkout_override_reason" minlength="10" maxlength="500" required rows="2"><?= esc(old('checkout_override_reason')) ?></textarea></div><?php endif; ?>
<button class="button <?= in_array($targetStage,['cancelled','no_show'],true)?'destructive':'primary' ?>" type="submit"><?= esc(lang('UI.appointmentMoveToStage',['stage'=>$visitStageLabels[$targetStage]??$targetStage])) ?></button></form><?php endforeach;endif; ?><?php if($visitIsClosed): ?><p class="booking-warning"><?= esc(lang('UI.appointmentVisitClosed')) ?></p><?php endif; ?></div></section><div class="record-trace">
<section class="record-panel"><header class="care-actions"><h2><?= esc(lang('Studio.clinical')) ?></h2><?php if($v4Can('patients','view')): ?><a class="button secondary" href="<?= esc(workflow_context_url('patient/'.(int)$appointment['patient_id'],$returnToContext),'attr') ?>"><?= esc(lang('Studio.patient')) ?></a><?php endif ?></header><div class="care-actions">
<?php if(!empty($primaryLinkedExamination['id'])?$v4Can('examinations','view'):$v4Can('examinations','create')): ?><a class="button primary" href="<?= !empty($primaryLinkedExamination['id'])?esc(workflow_context_url('examination/'.(int)$primaryLinkedExamination['id'],$returnToContext),'attr'):esc(base_url('examination/create?'.http_build_query(['patient_id'=>(int)$appointment['patient_id'],'appointment_id'=>(int)$appointment['id'],'return_to'=>$returnToContext])),'attr') ?>"><?= esc(lang(!empty($primaryLinkedExamination['id'])?'UI.appointmentOpenExamination':'UI.appointmentStartExamination')) ?></a><?php endif; ?>
<?php if ($v4Can('prescriptions','create')): ?>
<a class="button secondary" href="<?= esc(workflow_context_url('prescription/create?'.http_build_query([
    'patient_id'=>(int) $appointment['patient_id'], 'appointment_id'=>(int) $appointment['id'],
]), $returnToContext), 'attr') ?>"><?= esc(lang('Prescription.new_prescription')) ?></a>
<?php endif ?>
<?php if($v4Can('treatments','create')&&!empty($primaryLinkedExamination['id'])): ?><a class="button secondary" href="<?= esc(base_url('treatment/create?'.http_build_query(['examination_id'=>(int)$primaryLinkedExamination['id'],'appointment_id'=>(int)$appointment['id'],'return_to'=>$returnToContext])),'attr') ?>"><?= esc(lang('UI.appointmentAddTreatment')) ?></a><?php endif; ?></div><div class="care-item-list">
<?php if($v4Can('examinations','view')): foreach($linkedExaminations as $row): ?><a href="<?= esc(workflow_context_url('examination/'.(int)$row['id'],$returnToContext),'attr') ?>"><?= esc($row['examination_id']??('#'.$row['id'])) ?><small><?= esc($row['examination_type']??'') ?> · <?= esc($row['examination_date']??'') ?></small></a><?php endforeach;endif; ?><?php if($v4Can('treatments','view')):foreach($linkedTreatments as $row): ?><a href="<?= esc(workflow_context_url('treatment/'.(int)$row['id'],$returnToContext),'attr') ?>"><?= esc(\App\Libraries\TreatmentCatalog::recordName($row)) ?><small><?= esc(lang('Treatment.status_values')[$row['status'] ?? ''] ?? ($row['status'] ?? '')) ?></small></a><?php endforeach;endif; ?></div></section>
<section class="record-panel">
<?php if ($canViewFinance): ?>
<h2><?= esc(lang('UI.appointmentFinancialTrace')) ?></h2><div class="record-checks"><?php foreach([['UI.checkoutClinicalReview',$clinicalPresentation['label'],$checkoutClinicalState==='needs_review'],['UI.checkoutBillingReview',$billingPresentation['label'],$checkoutBillingState==='ready_to_invoice'],['UI.checkoutPaymentReview',$settlementPresentation['label'],$checkoutSettlementState==='balance_due']] as [$label,$value,$attention]): ?><div class="<?= $attention?'needs-attention':'' ?>"><span><?= esc(lang($label)) ?></span><strong><?= esc($value) ?></strong></div><?php endforeach; ?></div><dl class="record-money-summary"><?php foreach(['captured_charges'=>'UI.moneyTrailCapturedWork','charged'=>'UI.moneyTrailCharged','paid'=>'UI.moneyTrailPaid','balance_due'=>'UI.moneyTrailBalanceDue'] as $key=>$label): ?><div><dt><?= esc(lang($label)) ?></dt><dd><?= esc($key==='captured_charges' ? ($moneySummary['captured_charges_display'] ?? '—') : formatCurrency($moneySummary[$key]??0)) ?></dd></div><?php endforeach; ?></dl>
<?php else: ?>
<h2><?= esc(lang('UI.checkoutClinicalReview')) ?></h2>
<p><?= esc($clinicalPresentation['label']) ?></p>
<?php endif; ?>
<div class="care-actions">
<?php if($v4Can('finance','create')&&$invoiceableChargeLineIds&&$quote): ?><a class="button primary" href="<?= esc(base_url('finance/create?'.http_build_query(['patient_id'=>(int)$appointment['patient_id'],'transaction_type'=>'invoice','clinical_charge_line_ids'=>$invoiceableChargeLineIds,'return_to'=>$returnToContext])),'attr') ?>"><?= esc(lang('UI.appointmentCreateInvoiceFromWork')) ?> <?= esc($invoiceableChargeTotal) ?></a><?php endif; ?><?php if($v4Can('finance','view')&&(float)($moneySummary['balance_due']??0)>0.009): ?><a class="button secondary" href="<?= esc(workflow_context_url('patient/'.(int)$appointment['patient_id'].'?tab=finances',$returnToContext),'attr') ?>"><?= esc(lang('UI.checkoutRecordPayment')) ?></a><?php endif; ?></div>
<?php if($canViewFinance && $hasMixedInvoiceableCurrencies): ?><p class="booking-warning"><?= esc(lang('UI.checkoutIssueMixedCurrencies')) ?></p><?php endif; ?></section>
</div></div>
<?= view('appointment/partials/contact_history',['appointment'=>$appointment,'contact_history'=>$contact_history??[],'contact_history_enabled'=>$contact_history_enabled??false,'contact_request_key'=>$contact_request_key??'']) ?>
<?php if(empty($deletion_protected) && $v4Can('appointments','delete')): ?><dialog class="help-dialog records-dialog" id="visit-delete-dialog" aria-labelledby="visit-delete-title"><header><h2 id="visit-delete-title"><?= esc(lang('Studio.confirmDelete')) ?></h2><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><form class="records-dialog-body care-actions" data-record-delete action="<?= base_url('appointment/'.(int)$appointment['id']) ?>" data-return="<?= esc(workflow_back('appointments',$return_to??null),'attr') ?>" data-failed="<?= esc(lang('Studio.deleteFailed'),'attr') ?>"><?= csrf_field() ?><p class="form-notice form-notice--error" data-record-delete-error role="alert" hidden></p><button class="button secondary" data-record-delete-cancel type="button"><?= esc(lang('Studio.cancel')) ?></button><button class="button destructive" type="submit"><?= esc(lang('Studio.delete')) ?></button></form></dialog><?php endif; ?>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-record-delete.js') ?>?v=<?= esc(asset_version('assets/js/studio-record-delete.js')) ?>" defer></script><?= $this->endSection() ?>
