<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';$tr=static fn(string $key,array $params=[])=>lang('Inventory.'.$key,$params); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$returnToContext = (string) ($return_to_context ?? ('appointment/' . (int) ($appointment['id'] ?? 0)));
// Clinical actions accept the exact visit path. Only the visit's own
// edit and stage submissions carry the additional return to Today.
$visitDestination = $returnToContext . (($return_to ?? '') === 'dashboard' ? '?return_to=dashboard' : '');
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
        'not_recorded' => ['label' => lang('UI.checkoutClinicalNotRecorded')],
        'needs_review' => ['label' => lang('UI.checkoutClinicalNeedsReview')],
        'reviewed' => ['label' => lang('UI.checkoutClinicalReviewed')],
    ],
    'billing' => [
        'needs_review' => ['label' => lang('UI.checkoutClinicalNeedsReview')],
        'captured' => ['label' => lang('UI.checkoutBillingCaptured')],
        'not_captured' => ['label' => lang('UI.checkoutBillingNotCaptured')],
        'ready_to_invoice' => ['label' => lang('UI.checkoutBillingReady')],
        'invoiced' => ['label' => lang('UI.checkoutBillingInvoiced')],
    ],
    'settlement' => [
        'no_invoice' => ['label' => lang('UI.checkoutSettlementNoInvoice')],
        'balance_due' => ['label' => lang('UI.checkoutSettlementBalanceDue')],
        'settled' => ['label' => lang('UI.checkoutSettlementSettled')],
        'needs_review' => ['label' => lang('UI.checkoutClinicalNeedsReview')],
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
$encounter = $encounter_action ?? [];
$visitExams = array_values(array_filter($linkedExaminations, static fn(array $row) => !empty($row['for_visit'])));
$singleExamId = count($visitExams) === 1 ? (int) ($visitExams[0]['id'] ?? 0) : 0;
$canDeleteVisit = empty($deletion_protected) && $v4Can('appointments','delete');
$currentVisitStage = (string) ($appointment['status'] ?? 'scheduled');
$visitActionLabels = [
    'arrived' => lang('UI.appointmentActionArrival'),
    'ready' => lang('UI.appointmentActionReady'),
    'in_chair' => lang('UI.appointmentActionStartVisit'),
    'checkout' => lang('UI.appointmentActionReadyForReception'),
    'completed' => lang('Studio.completeVisit'),
    'cancelled' => lang('Studio.cancelVisit'),
    'no_show' => lang('Studio.visitNoShow'),
];
$allowedVisitStages = is_array($appointment_allowed_visit_stages ?? null) ? $appointment_allowed_visit_stages : [];
$visitIsClosed = !empty($appointment_visit_is_closed);
$canReviewReplacement = !empty($replacement_visit) && $v4Can('appointments', 'view');
$visitPatientName = trim(($appointment['first_name'] ?? '') . ' ' . ($appointment['last_name'] ?? ''));
$waiting = \App\Services\AppointmentEffectiveSchedule::needsChair($appointment);
$visitTime = formatDate($appointment['appointment_date']) . ' · ' . formatTime($appointment['appointment_time']);
$visitStageLabels = \App\Libraries\AppointmentLabels::deskStages();
?>

<div class="record-workspace visit-workspace">
<header class="record-heading">
    <div>
        <h1><bdi><?= esc($visitPatientName) ?></bdi></h1>
        <?php if (!empty($appointment['patient_number'])): ?>
            <bdi dir="ltr"><?= esc($appointment['patient_number']) ?></bdi>
        <?php endif ?>
        <p><?php if (!$waiting): ?><?= esc($appointment['appointment_id']) ?> · <?php endif ?><?= esc($visitStageLabels[$currentVisitStage]??$currentVisitStage) ?></p>
        <?php if ($canReviewReplacement): ?>
            <p id="replacement-visit">
                <?= esc(lang('AppointmentRebooking.replacement')) ?>
                <bdi dir="ltr"><?= esc(formatDate($replacement_visit['appointment_date']) . ' · ' . formatTime($replacement_visit['appointment_time'])) ?></bdi>
                · <?= esc($visitStageLabels[$replacement_visit['status']] ?? '') ?>
            </p>
        <?php endif ?>
    </div>
    <nav class="care-actions">
        <a class="button secondary" href="<?= esc(workflow_back('appointments',$return_to??null),'attr') ?>"><?= esc(lang('Studio.back')) ?></a>
        <?= view('components/clinical_print', ['printPath' => 'appointment/'.(int)$appointment['id']]) ?>
<?php if ($canReviewReplacement): ?>
    <a class="button primary" aria-describedby="replacement-visit" href="<?= esc(workflow_context_url('appointment/' . (int) $replacement_visit['id'], $returnToContext), 'attr') ?>">
        <?= esc(lang('AppointmentRebooking.review')) ?>
    </a>
<?php elseif (in_array($currentVisitStage, ['cancelled', 'no_show'], true) && (int) ($appointment['patient_id'] ?? 0) > 0 && $v4Can('appointments', 'create')): ?>
    <a class="button primary" href="<?= esc(workflow_context_url('appointment/create?rebook_from=' . (int) $appointment['id'], ($return_to ?? null) ?: $returnToContext), 'attr') ?>"><?= esc(lang('AppointmentRebooking.title')) ?></a>
<?php endif ?>
<?php if ($v4Can('appointments','edit')): ?>
    <a class="button secondary" href="<?= esc(workflow_context_url('appointment/' . (int) $appointment['id'] . '/edit', $visitDestination), 'attr') ?>"><?= esc(lang('UI.appointmentEdit')) ?></a>
<?php endif ?>
    </nav>
</header>
<?php if (isset($transition_retry['message']) && !($waiting && $transition_retry['message'] === 'Studio.walkInBusy' && !empty($walk_in_resources) && in_array('in_chair', $allowedVisitStages, true))): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(lang($transition_retry['message'])) ?></p>
<?php elseif(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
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
<?php
$providerId = (int) ($appointment['provider_user_id'] ?? 0);
$chair = $appointment['chair_name'] ?? '';
$visitFacts = [
    [$waiting ? 'Studio.arrivedAt' : 'Studio.visit_time', $visitTime],
    ...($waiting ? [] : [
    [$providerId ? 'DoctorScheduling.doctorRequired' : 'Studio.resource',
        $providerId ? \App\Libraries\ProviderDisplayLabel::forOption($providerId, $chair) : ($chair ?: lang('Studio.notAssigned'))],
    ['ClinicRooms.required', \App\Libraries\AppointmentRoomLabel::forAppointment($appointment) ?: lang('Studio.notAssigned')],
    ]),
    ['Studio.visit_type', \App\Libraries\AppointmentLabels::type((string) $appointment['appointment_type'])],
    ['Studio.duration', (int) $appointment['duration'] . ' ' . lang('Studio.minutes')],
    ...(!empty($appointment['phone']) ? [['Studio.phone', $appointment['phone']]] : []),
];
?>
<section class="record-panel visit-facts">
    <dl class="record-visit-context">
        <?php foreach ($visitFacts as [$label, $value]): ?>
            <div><dt><?= esc(lang($label)) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>
    <?php if (!empty($appointment['notes'])): ?>
        <h2 class="care-notes-title"><?= esc(lang('Inventory.notes')) ?></h2>
        <p class="care-preserve-lines"><?= esc($appointment['notes']) ?></p>
    <?php endif ?>
</section>
<?php if (!empty($appointment['patient_id']) && $v4Can('patients','view')): ?>
<?= view('components/clinical_alerts', ['alertPatientId' => $appointment['patient_id'], 'alertPicker' => false]) ?>
<?php endif ?>
<?php
$primary = $primary_visit_stage ?? null;
$stageChoices = $v4Can('appointments','edit') ? array_diff($allowedVisitStages, ['confirmed']) : [];
// Keep every permitted care step and any required completion review visible.
$otherStages = array_intersect($stageChoices, ['cancelled', 'no_show']);
$directStages = array_diff($stageChoices, $otherStages);
$showVisitActions = $stageChoices || $canDeleteVisit || $visitIsClosed;
$canAddTreatment = $v4Can('treatments', 'create');
$treatmentLink = static fn(int $examId): string => base_url('treatment/create?' . http_build_query([
    'examination_id' => $examId,
    'appointment_id' => (int) $appointment['id'],
    'return_to' => $returnToContext,
]));
$canReviewExams = $v4Can('examinations','view');
$canReviewTreatments = $v4Can('treatments','view');
$canOpenPatient = $v4Can('patients','view');
$canPrescribe = $v4Can('prescriptions','create');
$verifiedEncounter = ($encounter['state'] ?? null) === 'verified';
?>
<div class="<?= $showVisitActions ? 'record-layout record-layout--visit' : 'record-trace' ?>">
<?php if ($showVisitActions): ?>
    <section class="record-panel record-next">
        <h2><?= esc(lang('Studio.visitProgress')) ?></h2>
        <div class="record-next-actions">
            <?php if ($visitIsClosed): ?>
                <p class="booking-warning"><?= esc(lang('UI.appointmentVisitClosed')) ?></p>
            <?php endif ?>
            <?php foreach ([$directStages, $otherStages] as $secondary => $stages): ?>
                <?php if (!$stages && !($secondary && $canDeleteVisit)) continue ?>
                <?php if ($secondary): ?>
                    <details<?= in_array($transition_retry['stage'] ?? null, $stages, true) ? ' open' : '' ?>>
                        <summary class="button secondary"><?= esc(lang('Studio.otherVisitActions')) ?></summary>
                <?php endif ?>
                <?php foreach ($stages as $targetStage): ?>
                    <?php if ($targetStage === 'completed' && !empty($checkoutCompletion['requires_examination'])): ?>
                        <p class="booking-warning"><?= esc(lang('DoctorScheduleSettings.examRequired')) ?></p>
                        <?php continue ?>
                    <?php endif ?>
                    <form method="post" action="<?= base_url('appointment/'.(int)$appointment['id'].'/transition') ?>">
                        <?= csrf_field() ?>
                        <input name="status" type="hidden" value="<?= esc($targetStage,'attr') ?>">
                        <input name="expected_status" type="hidden" value="<?= esc($currentVisitStage,'attr') ?>">
                        <input name="record_revision" type="hidden" value="<?= esc($stage_revision ?? '', 'attr') ?>">
                        <input name="return_to" type="hidden" value="<?= esc($visitDestination,'attr') ?>">
                        <?php if ($targetStage === 'in_chair' && !empty($walk_in_resources)): ?>
                            <input type="hidden" name="assign_walk_in" value="1">
                            <fieldset id="assign-chair" class="form-section">
                                <legend><?= esc(lang('Studio.chooseChair')) ?></legend>
                                <?php if (($transition_retry['message'] ?? '') === 'Studio.walkInBusy'): ?>
                                    <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(lang('Studio.walkInBusy')) ?></p>
                                <?php endif ?>
                                <?php $refresh = false; foreach ([
                                    ['provider_user_id', 'providers', 'user_id', 'DoctorScheduling.doctorRequired', 'DoctorScheduling.selectDoctor'],
                                    ['room_id', 'rooms', 'id', 'ClinicRooms.required', 'ClinicRooms.select'],
                                ] as [$field, $group, $key, $label, $prompt]):
                                    $items = $walk_in_resources[$group] ?? [];
                                    $busy = array_column($items, 'busy');
                                    $free = count($busy) - count(array_filter($busy));
                                    $refresh = $refresh || ($busy && $free < count($items));
                                ?>
                                    <div class="form-field">
                                        <label for="<?= esc($field) ?>"><?= esc(lang($label)) ?></label>
                                        <select id="<?= esc($field) ?>" name="<?= esc($field) ?>" required>
                                            <option value=""><?= esc(lang($prompt)) ?><?= $busy ? ' · '.esc(lang('Studio.availableNow')).' ('.$free.')' : '' ?></option>
                                            <?php foreach ($items as $item): ?>
                                                <option value="<?= (int)$item[$key] ?>" <?= !empty($item['busy']) ? 'disabled' : '' ?>>
                                                    <?= esc($item['name']) ?><?= isset($item['busy']) ? ' · '.esc(lang($item['busy'] ? 'Studio.busyNow' : 'Studio.availableNow')) : '' ?>
                                                </option>
                                            <?php endforeach ?>
                                        </select>
                                    </div>
                                <?php endforeach ?>
                                <?php if ($refresh): ?>
                                    <a class="button secondary" href="<?= esc(base_url($visitDestination).'#assign-chair', 'attr') ?>"><?= esc(lang('Studio.refreshAvailability')) ?></a>
                                <?php endif ?>
                            </fieldset>
                        <?php endif ?>
                        <?php if ($targetStage === 'completed' && !empty($checkoutCompletion['requires_override'])): ?>
                            <p><?= esc(lang($canViewFinance ? 'UI.checkoutCompletionNeedsReview' : 'UI.checkoutReviewRequired')) ?></p>
                            <?php if ($checkoutCompletionIssueCodes): ?>
                                <ul>
                                    <?php foreach ($checkoutCompletionIssueCodes as $code): ?>
                                        <li><?= esc($checkoutCompletionIssueLabels[$code] ?? $code) ?></li>
                                    <?php endforeach ?>
                                </ul>
                            <?php endif ?>
                            <label>
                                <input type="checkbox" name="checkout_override" value="1" required>
                                <?= esc(lang('UI.checkoutCompletionAcknowledge')) ?>
                            </label>
                            <div class="form-field">
                                <label for="completion-reason"><?= esc(lang('UI.checkoutCompletionReason')) ?></label>
                                <textarea id="completion-reason" name="checkout_override_reason" minlength="10" maxlength="500" required rows="2"><?= esc($transition_retry['draft']['checkout_override_reason'] ?? '') ?></textarea>
                            </div>
                        <?php endif ?>
                        <?php $kind = $targetStage === $primary ? 'primary' : (in_array($targetStage, ['cancelled', 'no_show'], true) ? 'destructive' : 'secondary'); ?>
                        <button class="button <?= $kind ?>" type="submit"><?= esc($visitActionLabels[$targetStage] ?? lang('UI.appointmentMoveToStage', ['stage'=>$visitStageLabels[$targetStage] ?? $targetStage])) ?></button>
                    </form>
                <?php endforeach ?>
                <?php if ($secondary): ?>
                        <?php if ($canDeleteVisit): ?>
                            <button class="button destructive" type="button" data-dialog="visit-delete-dialog"><?= esc(lang('Studio.delete')) ?></button>
                        <?php endif ?>
                    </details>
                <?php endif ?>
            <?php endforeach ?>
        </div>
    </section>
<?php endif ?>
<div class="record-trace">
<?php if ($canOpenPatient || $verifiedEncounter || $canPrescribe || ($canAddTreatment && $singleExamId) || ($canReviewExams && $linkedExaminations) || ($canReviewTreatments && $linkedTreatments)): ?>
    <section class="record-panel">
        <header class="care-actions">
            <h2><?= esc(lang('Studio.clinical')) ?></h2>
            <?php if ($canOpenPatient): ?>
                <a class="button secondary" href="<?= esc(workflow_context_url('patient/'.(int)$appointment['patient_id'], $returnToContext),'attr') ?>"><?= esc(lang('Studio.patient')) ?></a>
            <?php endif ?>
        </header>
        <div class="care-actions">
            <?php if ($verifiedEncounter): ?>
                <a class="button primary" href="<?= esc($encounter['url'],'attr') ?>"><?= esc(lang('UI.'.$encounter['label_key'])) ?></a>
            <?php endif ?>
            <?php if ($canAddTreatment && $singleExamId > 0): ?>
                <a class="button secondary" href="<?= esc($treatmentLink($singleExamId),'attr') ?>"><?= esc(lang('UI.appointmentAddTreatment')) ?></a>
            <?php endif ?>
            <?php if ($canPrescribe): ?>
                <a class="button secondary" href="<?= esc(workflow_context_url('prescription/create?'.http_build_query([
                    'patient_id'=>(int) $appointment['patient_id'], 'appointment_id'=>(int) $appointment['id'],
                ]), $returnToContext), 'attr') ?>"><?= esc(lang('Prescription.new_prescription')) ?></a>
            <?php endif ?>
        </div>
        <?php if ($canReviewExams && count($visitExams) > 1): ?>
            <p><?= esc(lang('Studio.chooseVisitExam')) ?></p>
        <?php endif ?>
        <div class="care-item-list">
            <?php if ($canReviewExams): foreach ($linkedExaminations as $row): ?>
                <a href="<?= esc(workflow_context_url('examination/'.(int)$row['id'], $returnToContext),'attr') ?>">
                    <bdi><?= esc($row['examination_id'] ?? ('#'.$row['id'])) ?></bdi>
                    <?php $kind = $row['examination_type'] ?? ''; ?>
                    <small><?= esc(in_array($kind, ['initial','periodic','emergency','follow_up'], true) ? lang('Examination.type_' . $kind) : $kind) ?> · <bdi><?= esc(formatDate($row['examination_date'] ?? '')) ?></bdi></small>
                    <?php if (empty($row['for_visit'])): ?>
                        <small><?= esc(lang('Studio.visitExamContext')) ?></small>
                    <?php endif ?>
                </a>
                <?php if ($canAddTreatment && count($visitExams) > 1 && !empty($row['for_visit']) && (int)$row['id'] > 0): ?>
                    <a class="button secondary" href="<?= esc($treatmentLink((int)$row['id']),'attr') ?>"><?= esc(lang('UI.appointmentAddTreatment')) ?> · <bdi><?= esc($row['examination_id'] ?? ('#'.$row['id'])) ?></bdi></a>
                <?php endif ?>
            <?php endforeach; endif ?>
            <?php if ($canReviewTreatments): foreach ($linkedTreatments as $row): ?>
                <a href="<?= esc(workflow_context_url('treatment/'.(int)$row['id'], $returnToContext),'attr') ?>">
                    <?= esc(\App\Libraries\TreatmentCatalog::recordName($row)) ?>
                    <small><?= esc(lang('Treatment.status_values')[$row['status'] ?? ''] ?? ($row['status'] ?? '')) ?></small>
                </a>
            <?php endforeach; endif ?>
        </div>
    </section>
<?php endif ?>
<section class="record-panel">
<?php if ($canViewFinance): ?>
<?php
$displayVisitMoney = static function (string $key) use ($moneySummary): string {
    if (isset($moneySummary[$key . '_display']) && is_string($moneySummary[$key . '_display']) && $moneySummary[$key . '_display'] !== '') {
        return $moneySummary[$key . '_display'];
    }
    if (!array_key_exists($key, $moneySummary)) {
        return '—';
    }
    if ($moneySummary[$key] === null) {
        return lang('Finance.providerCurrencyUnavailable');
    }
    return \App\Services\ProviderCurrencySummary::native($moneySummary[$key], null);
};
$visitBalanceKnownDue = !empty($moneySummary['has_positive_invoice_balance'])
    || (is_numeric($moneySummary['balance_due'] ?? null) && (float) $moneySummary['balance_due'] > 0.009);
$visitBalanceUnverified = !empty($moneySummary['has_unverified_invoice_balance'])
    || (!array_key_exists('has_unverified_invoice_balance', $moneySummary)
        && array_key_exists('balance_due', $moneySummary)
        && $moneySummary['balance_due'] === null
        && !empty($moneySummary['balance_due_display'])
        && $moneySummary['balance_due_display'] !== '—');
?>
<?php
$visitSettledKey = (array_key_exists('net_settled', $moneySummary) || isset($moneySummary['net_settled_display'])) ? 'net_settled' : 'paid';
$visitSettlement = [$visitSettledKey=>'Finance.totalSettled'];
if ($displayVisitMoney('credit_applied_in') !== '—') {
    // A receipt recorded elsewhere can cover the visit without a new payment here.
    $visitSettlement = $displayVisitMoney($visitSettledKey) === '—' ? [] : [$visitSettledKey=>'UI.moneyTrailDirectSettlement'];
    $visitSettlement['credit_applied_in'] = 'Finance.creditAppliedHere';
}
?>
<h2><?= esc(lang('UI.appointmentFinancialTrace')) ?></h2><div class="record-checks"><?php foreach([['UI.checkoutClinicalReview',$clinicalPresentation['label'],$checkoutClinicalState==='needs_review'],['UI.checkoutBillingReview',$billingPresentation['label'],in_array($checkoutBillingState,['ready_to_invoice','needs_review'],true)],['UI.checkoutPaymentReview',$settlementPresentation['label'],in_array($checkoutSettlementState,['balance_due','needs_review'],true)]] as [$label,$value,$attention]): ?><div class="<?= $attention?'needs-attention':'' ?>"><span><?= esc(lang($label)) ?></span><strong><?= esc($value) ?></strong></div><?php endforeach; ?></div><dl class="record-money-summary"><?php foreach(['captured_charges'=>'UI.moneyTrailCapturedWork','charged'=>'UI.moneyTrailCharged',...$visitSettlement,'balance_due'=>'UI.moneyTrailBalanceDue'] as $key=>$label): ?><div><dt><?= esc(lang($label)) ?></dt><dd><bdi dir="ltr"><?= esc($displayVisitMoney($key)) ?></bdi></dd></div><?php endforeach; ?></dl>
<?php if (!empty($moneySummary['currency_mismatch'])): ?><p class="booking-warning"><?= esc(lang('Finance.providerCurrencyWarning')) ?></p><?php endif; ?>
<?php else: ?>
<h2><?= esc(lang('UI.checkoutClinicalReview')) ?></h2>
<p><?= esc($clinicalPresentation['label']) ?></p>
<?php endif; ?>
<div class="care-actions">
<?php if($v4Can('finance','create')&&$invoiceableChargeLineIds&&$quote): ?><a class="button primary" href="<?= esc(base_url('finance/create?'.http_build_query(['patient_id'=>(int)$appointment['patient_id'],'transaction_type'=>'invoice','clinical_charge_line_ids'=>$invoiceableChargeLineIds,'return_to'=>$returnToContext])),'attr') ?>"><?= esc(lang('UI.appointmentCreateInvoiceFromWork')) ?> <?= esc($invoiceableChargeTotal) ?></a><?php endif; ?>
<?php $accountId = filter_var($appointment['patient_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); ?>
<?php if ($canViewFinance && $accountId && ($visitBalanceKnownDue || $visitBalanceUnverified)): ?>
    <?php
    $canReceive = $v4Can('finance', 'edit') && is_numeric($moneySummary['balance_due'] ?? null) && (float) $moneySummary['balance_due'] > 0.009;
    $statementPath = 'finance/statements?kind=patient&account=' . $accountId . ($canReceive ? '&task=receive' : '');
    ?>
    <a class="button secondary" href="<?= esc(workflow_context_url($statementPath, $returnToContext), 'attr') ?>">
        <?= esc(lang($canReceive ? 'UI.checkoutRecordPayment' : 'Finance.receiveFullHistory')) ?>
    </a>
<?php endif ?>
</div>
<?php if($canViewFinance && $hasMixedInvoiceableCurrencies): ?><p class="booking-warning"><?= esc(lang('UI.checkoutIssueMixedCurrencies')) ?></p><?php endif; ?></section>
</div></div>
<?php if (!empty($appointment['created_at'])): ?>
    <small><?= esc(lang('Inventory.created')) ?> · <bdi><?= esc(formatDateTime($appointment['created_at'])) ?></bdi></small>
<?php endif ?>
<?= view('appointment/partials/contact_history',['appointment'=>$appointment,'contact_history'=>$contact_history??[],'contact_history_enabled'=>$contact_history_enabled??false,'contact_request_key'=>$contact_request_key??'']) ?>
<?php if ($canDeleteVisit): ?>
    <?= view('components/record_action_dialog', ['studioIcon' => $studioIcon, 'command' => [
        'id' => 'visit-delete', 'revision' => $command_revision ?? null, 'method' => 'DELETE',
        'url' => base_url('appointment/'.(int) $appointment['id']),
        'return' => workflow_back('appointments', $return_to ?? null),
        'identity' => [$visitPatientName, $appointment['patient_number'] ?? '', $appointment['appointment_id'], $visitTime],
        'prompt' => lang('Studio.deleteVisitPrompt'), 'label' => lang('Studio.delete'),
        'failed' => lang('Studio.deleteFailed'),
    ]]) ?>
<?php endif ?>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if ($canDeleteVisit): ?>
    <script src="<?= base_url('assets/js/studio-record-actions.js') ?>?v=<?= esc(asset_version('assets/js/studio-record-actions.js')) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
