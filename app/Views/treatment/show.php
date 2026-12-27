<?php
use App\Libraries\TreatmentTimeline;

helper('asset');
include APPPATH.'Views/layouts/partials/view_permissions.php';
include APPPATH.'Views/layouts/partials/studio_icons.php';

$isRtl = !empty($is_rtl);
$tr = static fn(string $key, array $params = []) => lang('Treatment.' . $key, $params);
$doctorName = $treatment['treating_name_snapshot'] ?? '';
$creator = trim(($treatment['creator_first_name'] ?? '') . ' ' . ($treatment['creator_last_name'] ?? ''));
$patientName = trim(($treatment['first_name'] ?? '') . ' ' . ($treatment['last_name'] ?? ''));
$statusRaw = $treatment['status'] ?? null;
$statusLabel = TreatmentTimeline::status($statusRaw);
$typeKey = (string) ($treatment['treatment_type'] ?? '');
$typeLabel = \App\Libraries\TreatmentCatalog::displayName($typeKey);
$chargeLine = $charge_line ?? null;
$chargeLineId = (int) ($chargeLine['id'] ?? 0);
$chargeLineAmount = $chargeLine['net_production_amount'] ?? null;
$chargeLineCurrency = (string) ($chargeLine['currency'] ?? '');
$chargeLineIsOpen = empty($charge_protected) && $chargeLineId > 0 && \App\Models\ClinicalChargeLineModel::isOpen($chargeLine);
$treatmentReturnTarget = 'treatment/' . (int) ($treatment['id'] ?? 0);
$readyToBill = empty($enteredInError) && $chargeLineIsOpen && ($treatment['status'] ?? '') === 'completed'
    && \App\Models\ClinicalChargeLineModel::isInvoiceable(['treatment_status'=>'completed'] + $chargeLine);
$billThisTreatmentUrl = $readyToBill && \App\Services\ClinicalChargeLineService::invoiceQuote([$chargeLine]) && !empty($treatment['patient_id'])
    ? workflow_context_url('finance/create?patient_id=' . (int) $treatment['patient_id'] . '&transaction_type=invoice&clinical_charge_line_ids[]=' . $chargeLineId, $treatmentReturnTarget)
    : '';
$linkedInvoiceUrl = !empty($chargeLine['finance_id'])
    ? workflow_context_url('finance/' . (int) $chargeLine['finance_id'], $treatmentReturnTarget)
    : '';
$billingStateLabel = $chargeLineId <= 0
    ? $tr('no_charge_captured')
    : ($chargeLineIsOpen ? $tr('not_billed_yet') : $tr('already_billed'));
if (!empty($charge_protected) && (!$chargeLine || \App\Models\ClinicalChargeLineModel::isOpen($chargeLine))) {
    $billingStateLabel = $tr('charge_history_locked');
}
$procedureLifecycle = $procedure_lifecycle ?? null;
$procedureName = trim((string) ($procedureLifecycle['procedure_name'] ?? ''));
$procedureTeeth = trim((string) ($procedureLifecycle['tooth_numbers'] ?? ''));
$procedureStatus = strtolower((string) ($procedureLifecycle['status'] ?? ''));
$procedureStatusLabel = $procedureStatus !== '' ? $tr('procedure_status_' . $procedureStatus) : '';
if ($procedureStatus !== '' && $procedureStatusLabel === 'Treatment.procedure_status_' . $procedureStatus) {
    $procedureStatusLabel = ucfirst(str_replace('_', ' ', $procedureStatus));
}

$careMode = empty($enteredInError) ? ($careMode ?? 'review') : 'review';
$canEdit = $v4Can('treatments', 'edit') && $careMode !== 'review';
$canDelete = empty($enteredInError) && !empty($removable) && $v4Can('treatments', 'delete');
$canComplete = $statusRaw === 'active' && $canEdit && $careMode === 'edit';
$editLabel = $careMode === 'supplement' ? lang('ClinicalReview.supplement') : $tr('edit_treatment');
$tooth = trim((string) ($treatment['tooth_number'] ?? ''));
$recordName = \App\Libraries\TreatmentCatalog::recordName($treatment) ?: $tr('treatment_details');
$careIdentity = [
    $recordName,
    $tooth !== '' ? $tr('tooth_number').' '.$tooth : '',
    $doctorName !== '' ? lang('DoctorScheduleSettings.treating').' '.$doctorName : '',
];
$canViewFinance = $v4Can('finance', 'view');
$mayInvoice = $careMode !== 'review' && $readyToBill && $v4Can('finance', 'create');
$linkedInvoice = null;
$invoiceStatus = null;
if ($canViewFinance && $linkedInvoiceUrl !== '') {
    foreach ($money_trail['finance_rows'] ?? [] as $invoice) {
        if ((int) ($invoice['id'] ?? 0) === (int) $chargeLine['finance_id']
            && (int) ($invoice['patient_id'] ?? 0) === (int) $treatment['patient_id']
            && ($invoice['transaction_type'] ?? '') === 'invoice') {
            $linkedInvoice = $invoice;
            $invoiceStatus = $invoice['payment_status'] ?? null;
            break;
        }
    }
}
$invoiceStatusLabel = in_array($invoiceStatus, ['paid', 'partial', 'pending', 'overdue', 'cancelled'], true)
    ? ($invoiceStatus === 'cancelled' ? $tr('procedure_status_cancelled') : lang('Finance.' . $invoiceStatus))
    : '';
$linkedPayouts = [];
$hasPaidShares = false;
$hasPaymentHistory = false;
$hasAdjustmentHistory = false;
$hasReversalHistory = false;
$hasOtherPaymentHistory = false;
$hasUnverifiedSettledAmount = false;
$hasSettledAmount = false;
$settledAmountLabel = '';
if ($canViewFinance && $linkedInvoice) {
    $linkedFinanceId = (int) $linkedInvoice['id'];
    $patientOwnerId = (int) $treatment['patient_id'];
    foreach ($money_trail['payment_rows'] ?? [] as $paymentRow) {
        if ((int) ($paymentRow['finance_id'] ?? 0) !== $linkedFinanceId) {
            continue;
        }
        $rawAmount = $paymentRow['amount'] ?? null;
        if (!is_numeric($rawAmount) || !is_finite((float) $rawAmount) || (float) $rawAmount <= 0.009) {
            continue;
        }
        $rowType = strtolower(trim((string) ($paymentRow['type'] ?? '')));
        if ($rowType === 'payment') {
            $hasPaymentHistory = true;
        } elseif ($rowType === 'adjustment') {
            $hasAdjustmentHistory = true;
        } elseif (in_array($rowType, ['refund', 'void'], true)) {
            $hasReversalHistory = true;
        } else {
            $hasOtherPaymentHistory = true;
        }
    }
    $rawPaid = $linkedInvoice['amount_paid'] ?? null;
    $hasSettledAmount = is_numeric($rawPaid) && is_finite((float) $rawPaid) && (float) $rawPaid > 0.009;
    $onlyVerifiedPayments = $hasPaymentHistory && !$hasAdjustmentHistory && !$hasReversalHistory && !$hasOtherPaymentHistory;
    $hasUnverifiedSettledAmount = $hasSettledAmount && !$hasPaymentHistory && !$hasAdjustmentHistory && !$hasReversalHistory && !$hasOtherPaymentHistory;
    if ($hasSettledAmount) {
        $settledAmountLabel = $onlyVerifiedPayments
            ? lang('UI.moneyTrailPaid')
            : lang('ClinicalReview.recordedSettled');
    }
    foreach ($money_trail['provider_payouts'] ?? [] as $payout) {
        if ((int) ($payout['finance_id'] ?? 0) === $linkedFinanceId
            && (!isset($payout['patient_id']) || (int) $payout['patient_id'] === $patientOwnerId)) {
            $linkedPayouts[] = $payout;
            if (is_numeric($payout['provider_paid_amount'] ?? null) && (float) $payout['provider_paid_amount'] > 0.009) {
                $hasPaidShares = true;
            }
        }
    }
}
$usageCount = count($usage_records ?? []);
$linkedAppointmentTarget = !empty($appointment_target) && $v4Can('appointments', 'view') ? $appointment_target : null;
$identity = [$patientName, $treatment['patient_number'] ?? '', $treatment['treatment_id'] ?? ''];
$editUrl = $canEdit ? workflow_context_url($treatmentReturnTarget.'/edit', $return_to ?? null) : '';
$context = [
    [$tr('status'), $statusLabel],
    [$tr('tooth_number'), $treatment['tooth_number'] ?? '—'],
    [$tr('start_date'), TreatmentTimeline::date($treatment['start_date'] ?? null)],
];
$timeline = [
    [$tr('treatment_id'), $treatment['treatment_id'] ?? ''],
    [$tr('treatment_type'), $typeLabel ?: '—'],
    [lang('DoctorScheduleSettings.treating'), $doctorName ?: '—'],
    [$tr('created_by'), $creator ?: '—'],
    [$tr('completion_date'), TreatmentTimeline::completion($treatment['completion_date'] ?? null)],
    [$tr('end_date'), TreatmentTimeline::date($treatment['end_date'] ?? null)],
    [$tr('last_updated'), !empty($treatment['updated_at']) ? formatDateTime($treatment['updated_at']) : '—'],
    [$tr('estimated_duration'), TreatmentTimeline::duration($treatment['estimated_duration'] ?? null)],
];
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['forms', 'settings', 'clinical-record'] as $style): $asset = 'assets/css/studio-'.$style.'.css'; ?>
    <link rel="stylesheet" href="<?= base_url($asset) ?>?v=<?= esc(asset_version($asset)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="clinical-record-workspace">
    <header class="record-heading">
        <div>
            <h1><?= esc($recordName) ?></h1>
            <p>
                <?php foreach (array_values(array_filter(array_slice($identity, 0, 2), 'strlen')) as $index => $value): ?>
                    <?= $index ? ' · ' : '' ?><bdi><?= esc($value) ?></bdi>
                <?php endforeach ?>
            </p>
        </div>
        <nav class="clinical-actions">
            <?php if ($canComplete): ?>
                <button class="button primary" type="button" data-dialog="treatment-complete-dialog"><?= esc($tr('mark_as_completed')) ?></button>
            <?php endif ?>
            <a class="button secondary" href="<?= esc(workflow_back('treatments', $return_to ?? null), 'attr') ?>"><?= esc($tr('back')) ?></a>
            <?php if ($canEdit): ?>
                <?php if ($careMode === 'supplement' && !empty($versions)): ?>
                    <a class="button secondary" href="<?= esc(workflow_context_url($treatmentReturnTarget.'/edit?amend=1', $treatmentReturnTarget), 'attr') ?>"><?= esc(lang('ClinicalReview.amendText')) ?></a>
                <?php endif ?>
                <a class="button secondary" href="<?= esc($editUrl, 'attr') ?>"><?= esc($editLabel) ?></a>
            <?php endif ?>
            <?php if (empty($enteredInError) && $v4Can('treatments', 'view')): ?>
                <?= view('components/clinical_print', ['printPath' => $treatmentReturnTarget]) ?>
            <?php endif ?>
            <?php if ($canDelete): ?>
                <button class="button destructive" type="button" data-dialog="treatment-delete-dialog"><?= esc($tr('delete_treatment')) ?></button>
            <?php endif ?>
        </nav>
    </header>
    <?php if (!empty($enteredInError)): ?>
        <p class="form-notice form-notice--error" role="status"><?= esc(lang('ClinicalReview.wrongVisitTreatment')) ?></p>
    <?php endif ?>
    <?php if (session('error')): ?>
        <p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p>
    <?php endif ?>
    <?php if (session('treatment_stock_warning') === (int)$treatment['id']): ?>
        <p class="form-notice" role="alert"><?= esc($tr('successfully_completed').' '.lang('Inventory.usageShortage')) ?></p>
    <?php endif ?>
    <dl class="clinical-context-strip treatment-summary">
        <?php foreach ($context as [$label, $value]): if ($value === '—' || $value === '') continue; ?>
            <div><dt><?= esc($label) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>

    <?php if (!empty($conflictDraft)): ?>
        <?= view('examination/partials/clinical_conflict', [
            'kind' => 'treatment', 'submitted' => $conflictDraft,
            'owner' => ['patient_id' => $treatment['patient_number'] ?? ''] + $treatment,
        ]) ?>
    <?php endif ?>
    <div class="clinical-record-layout">
        <div class="clinical-record-narrative">
            <?php foreach (['treatment_description','treatment_notes'] as $field): ?>
                <?php if (trim((string)($treatment[$field] ?? '')) !== ''): ?>
                    <section class="record-panel">
                        <header><h2><?= esc($tr($field)) ?></h2></header>
                        <p class="clinical-narrative" dir="auto"><?= esc($treatment[$field]) ?></p>
                    </section>
                <?php endif ?>
            <?php endforeach ?>
            <?php if (!empty($usage_records)): ?>
                <section class="record-panel">
                    <header><h2><?= esc($tr('inventory_usage')) ?></h2></header>
                    <table data-stack-records class="studio-grid" data-grid-widths="18,40,17,25">
                        <thead><tr>
                            <?php foreach (['date', 'items_used', 'cost', 'notes'] as $key): ?>
                                <th scope="col"><?= esc($tr($key)) ?></th>
                            <?php endforeach ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($usage_records as $usage):
                            $items = json_decode($usage['items_used'] ?? '[]', true);
                            $parts = [];
                            if (is_array($items)) {
                                foreach ($items as $item) {
                                    $parts[] = ($item['item_name'] ?? lang('Inventory.item')).' × '.($item['quantity_used'] ?? '—');
                                }
                            }
                        ?>
                            <tr>
                                <td><bdi><?= !empty($usage['usage_date']) ? esc(formatDate($usage['usage_date'])) : '—' ?></bdi></td>
                                <td><bdi><?= esc(implode(', ', $parts) ?: '—') ?></bdi></td>
                                <td><bdi><?= is_numeric($usage['total_cost'] ?? null) ? esc(formatCurrency((float) $usage['total_cost'])) : '—' ?></bdi></td>
                                <td dir="auto"><?= esc($usage['notes'] ?? '') ?></td>
                            </tr>
                        <?php endforeach ?>
                        </tbody>
                    </table>
                </section>
            <?php endif ?>
            <section class="record-panel">
                <header><h2><?= esc($tr('treatment_timeline')) ?></h2></header>
                <dl class="settings-summary">
                    <?php foreach ($timeline as [$label, $value]): if ($value === '—' || $value === '') continue; ?>
                        <div><dt><?= esc($label) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
                    <?php endforeach ?>
                </dl>
            </section>
        </div>
        <aside class="clinical-record-context">
            <section class="record-panel clinical-next-work">
                <header><h2><?= esc($tr('treatment_overview')) ?></h2></header>
                <nav class="clinical-workflow-actions">
                    <?php if ($v4Can('patients', 'view')): ?>
                        <a class="button secondary" href="<?= esc(workflow_context_url('patient/'.(int) $treatment['patient_id'], $treatmentReturnTarget), 'attr') ?>"><?= esc($tr('back_to_patient')) ?></a>
                    <?php endif ?>
                    <?php if (!empty($examination_target)): ?>
                        <a class="button secondary" href="<?= esc(workflow_context_url($examination_target, $treatmentReturnTarget), 'attr') ?>"><?= esc(lang('Examination.examination_details')) ?></a>
                    <?php endif ?>
                    <?php if ($careMode === 'supplement' && $v4Can('appointments', 'create')): ?>
                        <a class="button secondary" href="<?= esc(workflow_context_url('appointment/create?' . http_build_query([
                            'patient_id' => (int) $treatment['patient_id'], 'appointment_type' => 'follow_up',
                        ]), $treatmentReturnTarget), 'attr') ?>"><?= esc(lang('ClinicalReview.followUp')) ?></a>
                    <?php endif ?>
                </nav>
                <?php if ($careMode !== 'edit'): ?>
                    <p class="clinical-note-message"><?= esc(lang('ClinicalReview.locked')) ?></p>
                <?php endif ?>
                <?php if ($procedureLifecycle): ?>
                    <section class="clinical-history-entry">
                        <h3><?= esc($tr('procedure_lifecycle')) ?></h3>
                        <p class="clinical-record-status"><?= esc($procedureStatusLabel) ?></p>
                        <?php if ($procedureName !== ''): ?><p><bdi><?= esc($procedureName) ?></bdi></p><?php endif ?>
                        <?php if ($procedureTeeth !== ''): ?>
                            <p><?= esc($tr('tooth_number')) ?> <bdi dir="ltr"><?= esc($procedureTeeth) ?></bdi></p>
                        <?php endif ?>
                        <?php if (trim((string) ($procedureLifecycle['status_reason'] ?? '')) !== ''): ?>
                            <p dir="auto"><?= esc($procedureLifecycle['status_reason']) ?></p>
                        <?php endif ?>
                        <p class="clinical-money-help"><?= esc($tr('procedure_lifecycle_help')) ?></p>
                        <?php if (in_array($procedureStatus, ['proposed', 'presented'], true) && $canEdit): ?>
                            <form method="post" action="<?= base_url($treatmentReturnTarget.'/accept') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="return_to" value="<?= esc($treatmentReturnTarget, 'attr') ?>">
                                <button class="button primary" type="submit"><?= esc($tr('accept_for_scheduling')) ?></button>
                            </form>
                        <?php elseif ($careMode === 'edit' && $procedureStatus === 'accepted' && $v4Can('appointments', 'create')):
                            $scheduleUrl = base_url('appointment/create?'.http_build_query([
                                'patient_id' => (int) $treatment['patient_id'],
                                'clinical_procedure_id' => (int) $procedureLifecycle['id'],
                                'appointment_type' => 'treatment',
                                'return_to' => $treatmentReturnTarget,
                            ])); ?>
                            <a class="button primary" href="<?= esc($scheduleUrl, 'attr') ?>"><?= esc($tr('schedule_accepted_treatment')) ?></a>
                        <?php endif ?>
                    </section>
                <?php endif ?>
            </section>
            <?php if (!$canDelete): ?>
                <details class="record-panel"<?= ($statusRaw === 'cancelled' || $procedureStatus === 'cancelled') ? ' open' : '' ?>>
                    <summary><?= esc(lang('ClinicalReview.review')) ?></summary>
                    <dl class="settings-summary">
                        <div><dt><?= esc($tr('status')) ?></dt><dd><bdi><?= esc($statusLabel) ?></bdi></dd></div>
                        <?php if ($procedureLifecycle): ?>
                            <div><dt><?= esc($tr('procedure_lifecycle')) ?></dt><dd><bdi><?= esc($procedureStatusLabel) ?></bdi></dd></div>
                        <?php endif ?>
                        <div><dt><?= esc(lang('DoctorScheduleSettings.treating')) ?></dt><dd><bdi><?= esc($doctorName ?: '—') ?></bdi></dd></div>
                        <div><dt><?= esc(lang('ClinicalReview.stock')) ?></dt><dd><bdi><?= $usageCount ?></bdi></dd></div>
                        <?php if ($canViewFinance): ?>
                            <div><dt><?= esc($tr('billing_state')) ?></dt><dd><?= esc($billingStateLabel) ?></dd></div>
                            <?php if ($chargeLineId > 0): ?>
                                <div><dt><?= esc($tr('captured_charge')) ?></dt><dd><bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($chargeLineAmount, $chargeLineCurrency)) ?></bdi></dd></div>
                            <?php endif ?>
                            <?php if (!empty($chargeLine['provider_name_snapshot'])): ?>
                                <div><dt><?= esc(lang('Finance.provider')) ?></dt><dd><bdi><?= esc($chargeLine['provider_name_snapshot']) ?></bdi></dd></div>
                            <?php endif ?>
                            <?php if ($linkedInvoice): ?>
                                <?php if ($invoiceStatusLabel !== ''): ?>
                                    <div><dt><?= esc(lang('ClinicalReview.invoiceStatus')) ?></dt><dd><bdi><?= esc($invoiceStatusLabel) ?></bdi><?php if (!empty($linkedInvoice['transaction_id'])): ?> · <bdi dir="ltr"><?= esc($linkedInvoice['transaction_id']) ?></bdi><?php endif ?></dd></div>
                                <?php endif ?>
                                <?php if ($hasSettledAmount): ?>
                                    <div><dt><?= esc($settledAmountLabel) ?></dt><dd><bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native((float) $linkedInvoice['amount_paid'], $linkedInvoice['booked_currency'] ?? null)) ?></bdi></dd></div>
                                <?php endif ?>
                                <?php if (isset($linkedInvoice['balance_due']) && $invoiceStatus !== 'cancelled'): ?>
                                    <div><dt><?= esc(lang('UI.moneyTrailBalanceDue')) ?></dt><dd><bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native(max(0, (float) $linkedInvoice['balance_due']), $linkedInvoice['booked_currency'] ?? null)) ?></bdi></dd></div>
                                <?php endif ?>
                            <?php endif ?>
                            <?php foreach ($linkedPayouts as $payout):
                                $payoutUnit = $payout['currency'] ?? null;
                                $payoutShare = max(0, (float) ($payout['provider_share_amount'] ?? 0));
                                $payoutPaid = max(0, (float) ($payout['provider_paid_amount'] ?? 0));
                                $payoutBalance = max(0, \App\Services\ProviderCurrencySummary::outstanding($payout));
                            ?>
                                <div>
                                    <dt><?= esc(lang('ClinicalReview.providerShareSummary')) ?></dt>
                                    <dd>
                                        <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($payoutShare, $payoutUnit)) ?></bdi>
                                        · <?= esc(lang('UI.moneyTrailPaid')) ?> <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($payoutPaid, $payoutUnit)) ?></bdi>
                                        · <?= esc(lang('UI.moneyTrailProviderRemaining')) ?> <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($payoutBalance, $payoutUnit)) ?></bdi>
                                    </dd>
                                </div>
                            <?php endforeach ?>
                        <?php endif ?>
                    </dl>
                    <?php if ($careMode === 'supplement' || $statusRaw === 'completed'): ?>
                        <p><?= esc(lang('ClinicalReview.completedLocked')) ?></p>
                    <?php elseif ($statusRaw === 'cancelled' || in_array($procedureStatus, ['cancelled', 'rejected', 'referred'], true)): ?>
                        <p><?= esc(lang('ClinicalReview.closedLocked')) ?></p>
                    <?php elseif (!$v4Can('treatments', 'delete')): ?>
                        <p><?= esc(lang('ClinicalReview.needDeletePermission')) ?></p>
                    <?php else: ?>
                        <p><?= esc(lang('ClinicalReview.linkedLocked')) ?></p>
                    <?php endif ?>
                    <?php if ($usageCount > 0): ?>
                        <p><?= esc(lang('ClinicalReview.stockPreserved')) ?></p>
                    <?php endif ?>
                    <?php if ($canViewFinance): ?>
                        <?php if ($chargeLineIsOpen): ?>
                            <p><?= esc(lang('ClinicalReview.openChargeHint')) ?></p>
                        <?php endif ?>
                        <?php if ($hasAdjustmentHistory): ?>
                            <p><?= esc(lang('ClinicalReview.adjustmentRecorded')) ?></p>
                        <?php endif ?>
                        <?php if ($hasReversalHistory || $hasOtherPaymentHistory || ($hasPaymentHistory && $hasAdjustmentHistory)): ?>
                            <p><?= esc(lang('ClinicalReview.paymentHistoryReview')) ?></p>
                        <?php elseif ($hasPaymentHistory && !$hasAdjustmentHistory): ?>
                            <p><?= esc(lang('ClinicalReview.paymentsPreserved')) ?></p>
                        <?php elseif ($hasUnverifiedSettledAmount): ?>
                            <p><?= esc(lang('ClinicalReview.legacyAmountReview')) ?></p>
                        <?php endif ?>
                        <?php if ($hasPaidShares): ?>
                            <p><?= esc(lang('ClinicalReview.paidSharesPreserved')) ?></p>
                        <?php endif ?>
                    <?php endif ?>
                    <p><?= esc(lang('ClinicalReview.effects')) ?></p>
                    <?php
                    $reviewActions = [];
                    if ($canEdit && $editUrl !== '') {
                        $reviewActions[] = [$editUrl, $editLabel];
                    }
                    if ($canViewFinance && $linkedInvoiceUrl !== '') {
                        $reviewActions[] = [$linkedInvoiceUrl, $tr('open_linked_invoice')];
                    }
                    if (!empty($examination_target)) {
                        $reviewActions[] = [workflow_context_url($examination_target, $treatmentReturnTarget), lang('Examination.examination_details')];
                    }
                    if ($linkedAppointmentTarget !== null) {
                        $reviewActions[] = [workflow_context_url($linkedAppointmentTarget, $treatmentReturnTarget), lang('ClinicalReview.openLinkedVisit')];
                    }
                    if ($usageCount > 0 && $v4Can('inventory', 'view')) {
                        $reviewActions[] = [workflow_context_url('inventory/movements', $treatmentReturnTarget), lang('Inventory.movements')];
                    }
                    ?>
                    <?php if ($reviewActions !== []): ?>
                        <nav class="clinical-workflow-actions" aria-label="<?= esc(lang('ClinicalReview.nextSteps'), 'attr') ?>">
                            <?php foreach ($reviewActions as [$actionHref, $actionLabel]): ?>
                                <a class="button secondary" href="<?= esc($actionHref, 'attr') ?>"><?= esc($actionLabel) ?></a>
                            <?php endforeach ?>
                        </nav>
                    <?php endif ?>
                </details>
            <?php endif ?>
            <?php if ($canViewFinance || $mayInvoice): ?>
                <section class="record-panel">
                    <header><h2><?= esc($tr('patient_billing')) ?></h2></header>
                    <p class="clinical-note-message <?= $chargeLineIsOpen ? 'clinical-note-message--warning' : '' ?>"><?= esc($billingStateLabel) ?></p>
                    <?php if ($billThisTreatmentUrl !== '' && $careMode === 'supplement'): ?>
                        <p><?= esc(lang('ClinicalReview.ready')) ?></p>
                    <?php elseif ($linkedInvoiceUrl !== ''): ?>
                        <?php if ($invoiceStatusLabel !== ''): ?>
                            <p><?= esc(lang('ClinicalReview.invoiceStatus')) ?> · <strong><?= esc($invoiceStatusLabel) ?></strong></p>
                        <?php endif ?>
                        <p><?= esc(lang('ClinicalReview.payment')) ?></p>
                    <?php endif ?>
                    <?php if ($chargeLineId > 0): ?>
                        <dl class="settings-summary">
                            <div><dt><?= esc($tr('captured_charge')) ?></dt><dd><bdi><?= esc($chargeLine['procedure_name'] ?? $treatment['treatment_name'] ?? '') ?></bdi></dd></div>
                            <div><dt><?= esc($tr('tooth_number')) ?></dt><dd><bdi><?= esc($chargeLine['tooth_numbers'] ?? '—') ?></bdi></dd></div>
                            <div><dt><?= esc(lang('Finance.amount')) ?></dt><dd dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($chargeLineAmount, $chargeLineCurrency)) ?></dd></div>
                        </dl>
                        <?php if ($billThisTreatmentUrl !== '' && $mayInvoice): ?>
                            <a class="button primary" href="<?= esc($billThisTreatmentUrl, 'attr') ?>"><?= esc($tr('create_invoice_from_treatment')) ?></a>
                        <?php elseif ($linkedInvoiceUrl !== '' && $canViewFinance): ?>
                            <a class="button secondary" href="<?= esc($linkedInvoiceUrl, 'attr') ?>"><?= esc($tr('open_linked_invoice')) ?></a>
                        <?php endif ?>
                    <?php elseif (empty($charge_protected) && $canEdit): ?>
                        <a class="button secondary" href="<?= esc($editUrl, 'attr') ?>"><?= esc($careMode === 'supplement' ? $editLabel : $tr('edit_to_capture_charge')) ?></a>
                    <?php endif ?>
                </section>
            <?php endif ?>
        </aside>
    </div>
    <?php if ($canViewFinance && !empty($money_trail['has_records'])): ?>
        <?= view('components/studio_money_trail', [
            'money_trail' => $money_trail ?? [], 'is_rtl' => $isRtl, 'return_to' => $treatmentReturnTarget,
            'patient_id' => (int) $treatment['patient_id'],
        ]) ?>
    <?php endif ?>
    <?php if ($canDelete): ?>
        <?= view('components/record_action_dialog', ['studioIcon' => $studioIcon, 'command' => [
            'id' => 'treatment-delete', 'revision' => $command_revision ?? null, 'method' => 'DELETE',
            'url' => base_url($treatmentReturnTarget), 'return' => workflow_back('treatments', $return_to ?? null),
            'identity' => [...$identity, ...$careIdentity], 'headerOnly' => true,
            'prompt' => $tr('confirm_delete_treatment'), 'label' => $tr('delete_treatment'),
            'failed' => lang('Studio.deleteFailed'),
        ]]) ?>
    <?php endif ?>
    <?php if ($canComplete): ?>
        <?= view('components/record_action_dialog', ['studioIcon' => $studioIcon, 'command' => [
            'id' => 'treatment-complete', 'revision' => $command_revision ?? null, 'method' => 'POST',
            'url' => base_url($treatmentReturnTarget.'/complete'), 'return' => workflow_back('treatments', $return_to ?? null),
            'identity' => [$patientName, ...$careIdentity, $procedureName === $recordName ? '' : $procedureName,
                $procedureTeeth !== '' && $procedureTeeth !== $tooth ? $tr('tooth_number').' '.$procedureTeeth : '',
                lang('ClinicalReview.complete')], 'headerOnly' => empty($completionStock),
            'materials' => $completionStock ?? null,
            'prompt' => $tr('finishCare'), 'label' => $tr('mark_as_completed'),
            'failed' => $tr('completionFailed'),
        ]]) ?>
    <?php endif ?>
<?php if (!empty($versions)): ?><?= view('components/clinical_versions', ['versions'=>$versions]) ?><?php endif ?>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if ($canComplete && !empty($completionStock)): ?>
    <?php foreach (['studio-patient-picker','studio-treatment-form'] as $script): ?>
        <script src="<?= base_url("assets/js/$script.js") ?>?v=<?= esc(asset_version("assets/js/$script.js")) ?>" defer></script>
    <?php endforeach ?>
<?php endif ?>
<?php if ($canDelete || $canComplete): ?>
    <script src="<?= base_url('assets/js/studio-record-actions.js') ?>?v=<?= esc(asset_version('assets/js/studio-record-actions.js')) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
