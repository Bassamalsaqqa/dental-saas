<?= $this->extend('layouts/studio') ?>
<?php
include APPPATH . 'Views/layouts/partials/view_permissions.php';
$canViewFinance = $v4Can('finance', 'view');
if (!$canViewFinance) {
    $finances = $finance_settlements = $money_trail = [];
}
$isRtl = !empty($is_rtl);
$workspaceSummary = $workspace_history['summary'];
$historyCounts = $workspaceSummary['counts'] ?? [];
$patientContextReturnTo = 'patient/' . (int) ($patient['id'] ?? 0);
$fullName = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
$patientGenderMap = [
    'male' => lang('UI.patientMale'),
    'female' => lang('UI.patientFemale'),
    'other' => lang('UI.patientOther'),
];
$patientGenderLabel = $patientGenderMap[strtolower((string) ($patient['gender'] ?? ''))] ?? null;
$patientStatusKeyMap = [
    'active' => 'patientStatusActive',
    'inactive' => 'patientStatusInactive',
    'pending' => 'patientStatusPending',
];
$patientStatusValue = strtolower((string) ($patient['status'] ?? 'pending'));
$patientStatusLabel = lang('UI.' . ($patientStatusKeyMap[$patientStatusValue] ?? 'patientStatusPending'));

$creatorName = trim(($patient['creator_first_name'] ?? '') . ' ' . ($patient['creator_last_name'] ?? ''));
$memberSince = !empty($patient['created_at']) ? formatDate($patient['created_at']) : lang('UI.patientNotProvided');
$patientPhone = !empty($patient['phone']) ? $patient['phone'] : lang('UI.patientNoPhone');
$patientEmail = !empty($patient['email']) ? $patient['email'] : lang('UI.patientNoEmail');
$patientAgeLabel = null;
$birthDate = (string) ($patient['date_of_birth'] ?? '');
$clinicDate = (string) ($workspaceSummary['clinic_today'] ?? '');
$dob = DateTimeImmutable::createFromFormat('!Y-m-d', $birthDate);
$today = DateTimeImmutable::createFromFormat('!Y-m-d', $clinicDate);
if ($dob && $today && $dob->format('Y-m-d') === $birthDate && $today->format('Y-m-d') === $clinicDate
    && $birthDate > '0000-00-00' && $dob <= $today) {
    $patientAgeLabel = $dob->diff($today)->y . ' ' . lang('UI.patientYears');
}

require_once APPPATH . 'Services/PatientMedicalAlerts.php';
$activeMedicalAlerts = \App\Services\PatientMedicalAlerts::active($patient);
$hasStructuredMedicalAlerts = !empty($activeMedicalAlerts);
$medicalAlertCount = count($activeMedicalAlerts);

$completedDate = $workspaceSummary['last_completed_appointment'] ?? null;
$lastVisitLabel = $completedDate ? formatDate($completedDate) : lang('UI.patientNoVisitsYet');

// The workspace has already resolved the next active visit in clinic time.
$nextAppointment = $workspaceSummary['next_appointment'] ?? [];
$nextStage = (string) ($nextAppointment['status'] ?? '');
$nextVisitHeading = in_array($nextStage, ['arrived', 'ready', 'in_chair', 'checkout'], true)
    ? lang(\App\Libraries\AppointmentLabels::stageKey($nextStage))
    : lang('UI.patientNextAppointment');
$nextAppointmentLabel = empty($nextAppointment['appointment_date'])
    ? lang('UI.patientNoUpcomingAppointment')
    : trim(formatDate($nextAppointment['appointment_date']) . ' '
        . (!empty($nextAppointment['appointment_time']) ? formatTime($nextAppointment['appointment_time']) : ''));

$treatmentBillingMeta = static function (array $treatmentRow): array {
    $chargeId = (int) ($treatmentRow['clinical_charge_line_id'] ?? 0);
    $status = strtolower((string) ($treatmentRow['clinical_charge_status'] ?? ''));
    $amount = isset($treatmentRow['clinical_charge_amount']) ? (float) $treatmentRow['clinical_charge_amount'] : null;
    $currency = (string) ($treatmentRow['clinical_charge_currency'] ?? '');
    $financeId = (int) ($treatmentRow['clinical_charge_finance_id'] ?? 0);
    $invoiceNumber = trim((string) ($treatmentRow['clinical_charge_invoice_number'] ?? ''));
    $invoiceStatus = strtolower((string) ($treatmentRow['clinical_charge_invoice_status'] ?? ''));
    $invoiceUnit = $treatmentRow['clinical_charge_invoice_unit'] ?? null;
    $invoicePaid = isset($treatmentRow['clinical_charge_invoice_paid']) ? max(0, (float) $treatmentRow['clinical_charge_invoice_paid']) : 0.0;
    $invoiceBalance = isset($treatmentRow['clinical_charge_invoice_balance']) ? max(0, (float) $treatmentRow['clinical_charge_invoice_balance']) : 0.0;

    if ($chargeId <= 0 || $amount === null) {
        return [
            'amount_text' => lang('UI.patientNotBilledYet'),
            'amount_raw' => 0.0,
            'charge_line_id' => 0,
            'status_text' => lang('UI.patientNoChargeCaptured'),
            'status_class' => 'bg-slate-100 text-slate-600',
            'finance_id' => 0,
            'invoice_number' => '',
            'invoice_status' => '',
            'invoice_status_text' => '',
            'invoice_status_class' => 'bg-slate-100 text-slate-600',
            'paid_amount' => 0.0,
            'paid_text' => '',
            'balance_amount' => 0.0,
            'balance_text' => '',
            'is_open' => false,
            'is_billed' => false,
            'is_paid' => false,
            'has_balance' => false,
        ];
    }

    $isOpen = !empty($treatmentRow['clinical_charge_ready'])
        && \App\Services\ClinicalChargeLineService::invoiceQuote([['currency'=>$currency, 'net_production_amount'=>$amount]]);
    $isBilled = $status === 'invoiced' && $financeId > 0;
    $isPaid = $isBilled && $invoiceBalance <= 0.009 && in_array($invoiceStatus, ['paid', 'partial', 'pending', 'overdue'], true);
    $hasBalance = $isBilled && $invoiceBalance > 0.009;
    $invoiceStatusClass = match ($invoiceStatus) {
        'paid' => 'bg-emerald-100 text-emerald-700',
        'partial' => 'bg-blue-100 text-blue-700',
        'overdue' => 'bg-rose-100 text-rose-700',
        'pending' => 'bg-amber-100 text-amber-700',
        default => 'bg-slate-100 text-slate-600',
    };

    return [
        'amount_text' => \App\Services\ProviderCurrencySummary::native($amount, $currency),
        'amount_raw' => $amount,
        'charge_line_id' => $chargeId,
        'is_open' => $isOpen,
        'status_text' => $isOpen ? lang('UI.patientReadyToBill')
            : ($financeId > 0 || $status === 'invoiced' ? lang('UI.patientBilled') : lang('UI.patientNotBilledYet')),
        'status_class' => $isBilled ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700',
        'finance_id' => $financeId,
        'invoice_number' => $invoiceNumber,
        'invoice_status' => $invoiceStatus,
        'invoice_status_text' => $invoiceStatus !== '' ? \App\Services\PatientLedgerActions::label($invoiceStatus) : '',
        'invoice_status_class' => $invoiceStatusClass,
        'paid_amount' => $invoicePaid,
        'paid_text' => \App\Services\ProviderCurrencySummary::native($invoicePaid, $invoiceUnit),
        'balance_amount' => $invoiceBalance,
        'balance_text' => \App\Services\ProviderCurrencySummary::native($invoiceBalance, $invoiceUnit),
        'is_billed' => $isBilled,
        'is_paid' => $isPaid,
        'has_balance' => $hasBalance,
    ];
};

$openClinicalChargeCount = (int) $workspaceSummary['clinical_billing']['open_count'];
$openClinicalChargeTotal = $workspaceSummary['clinical_billing']['open_display'] ?? '—';
$paidBilledTreatmentCount = (int) $workspaceSummary['clinical_billing']['paid_count'];
$unpaidBilledTreatmentCount = (int) $workspaceSummary['clinical_billing']['unpaid_count'];

$openInvoicesCount = $patient_account['open'] ?? null;
$eligibleInvoices = $patient_account['eligible'] ?? [];
$moneyTrailForPatient = $money_trail ?? [];
$clinicalSourcesByFinanceId = [];
$providerPayoutsByFinanceId = [];
$sameDayClinicalByDate = [];
$inventoryUsageByTreatmentId = [];
$inventoryUsageByExaminationId = [];

$providerPayoutName = static function (array $row): string {
    $name = trim((string) (($row['provider_first_name'] ?? '') . ' ' . ($row['provider_last_name'] ?? '')));
    if ($name !== '') {
        return $name;
    }

    $snapshot = trim((string) ($row['provider_name_snapshot'] ?? ''));
    return $snapshot !== '' ? $snapshot : lang('UI.moneyTrailProvider');
};

$inventoryUsageSummary = static function (array $row): string {
    $items = json_decode((string) ($row['items_used'] ?? ''), true);
    if (!is_array($items) || $items === []) {
        return lang('UI.moneyTrailInventoryUsage');
    }

    $labels = [];
    foreach (array_slice($items, 0, 2) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $name = trim((string) ($item['item_name'] ?? ''));
        $qty = trim((string) ($item['quantity_used'] ?? ''));
        if ($name === '') {
            continue;
        }
        $labels[] = $qty !== '' ? $name . ' x' . $qty : $name;
    }

    if ($labels === []) {
        return lang('UI.moneyTrailInventoryUsage');
    }

    $remaining = count($items) - count($labels);
    return implode(', ', $labels) . ($remaining > 0 ? ' +' . $remaining : '');
};

if (isset($workspace_history)) {
    $sameDayClinicalByDate = $workspace_history['same_day'];
}

foreach (($moneyTrailForPatient['inventory_usage_rows'] ?? []) as $usageRow) {
    $usageTreatmentId = (int) ($usageRow['treatment_id'] ?? 0);
    $usageExaminationId = (int) ($usageRow['examination_id'] ?? 0);

    if ($usageTreatmentId > 0) {
        $inventoryUsageByTreatmentId[$usageTreatmentId][] = $usageRow;
    }
    if ($usageExaminationId > 0) {
        $inventoryUsageByExaminationId[$usageExaminationId][] = $usageRow;
    }
}

if (!empty($moneyTrailForPatient['charge_lines'])) {
    $clinicalSourcesByFinanceId = \App\Services\FinanceDocumentSummary::sources(
        $moneyTrailForPatient['charge_lines'], $v4Can('treatments', 'view'), $v4Can('examinations', 'view'), $patientContextReturnTo
    );
}

foreach (($moneyTrailForPatient['provider_payouts'] ?? []) as $payoutRow) {
    $sourceFinanceId = (int) ($payoutRow['finance_id'] ?? 0);
    if ($sourceFinanceId <= 0) {
        continue;
    }

    $providerShare = max(0, (float) ($payoutRow['provider_share_amount'] ?? 0));
    $providerPaid = max(0, (float) ($payoutRow['provider_paid_amount'] ?? 0));
    $providerBalance = max(0, (float) ($payoutRow['provider_balance_due'] ?? 0));

    $providerPayoutsByFinanceId[$sourceFinanceId][] = [
        'provider_name' => $providerPayoutName($payoutRow),
        'status' => (string) ($payoutRow['status'] ?? ''),
        'share_amount' => $providerShare,
        'paid_amount' => $providerPaid,
        'balance_amount' => $providerBalance,
        'share_text' => \App\Services\ProviderCurrencySummary::native($providerShare, $payoutRow['currency'] ?? null),
        'paid_text' => \App\Services\ProviderCurrencySummary::native($providerPaid, $payoutRow['currency'] ?? null),
        'balance_text' => \App\Services\ProviderCurrencySummary::native($providerBalance, $payoutRow['currency'] ?? null),
        'url' => workflow_context_url('finance/' . $sourceFinanceId, $patientContextReturnTo),
    ];
}

// Large ledgers can dominate a clinical page. Keep the full balance and payment
// shortcut here, but render the searchable table only when its tab is opened.
$ledgerCount = count($finances) + count($finance_settlements ?? []);
$deferLedger = $defer_ledger ?? ($ledgerCount > 100 && ($workspace_history['query']['tab'] ?? '') !== 'finances');
$canEditFinance = $canViewFinance && $v4Can('finance', 'edit');
include APPPATH . 'Views/layouts/partials/studio_platform_context.php';
$ledgerActions = new \App\Services\PatientLedgerActions(
    $canEditFinance,
    !empty($receipt_corrections_enabled),
    !\App\Libraries\ImpersonationVisit::allowsClinicWork(($is_super_admin ?? false) === true),
    session('global_mode') || (session('is_impersonating') && !$studioImpersonating),
    $correction_actor ?? 0, $clinicDate, $correction_extended ?? false, $invoice_corrections ?? false, $v4Can('finance', 'create')
);
$openInvoiceId = array_key_first($eligibleInvoices);
[$financialLedgerRows, $removedReceipts] = $deferLedger ? [[], []] : $ledgerActions->rows(
    $finances, $finance_settlements ?? [], $patient_account ?? [], $receipt_restrictions ?? [],
    $eligibleInvoices, $clinicalSourcesByFinanceId, $providerPayoutsByFinanceId
);
if (!$deferLedger) $ledgerCount = count($financialLedgerRows);

// Only a single outstanding invoice is an unambiguous payment destination.
$patientPaymentUrl = null;
if ($canEditFinance && $openInvoiceId > 0) {
    $patientPaymentUrl = $openInvoicesCount === 1
        ? workflow_context_url('finance/' . $openInvoiceId, $patientContextReturnTo) . '#record-payment'
        : site_url('finance/statements?kind=patient&account=' . (int) $patient['id'] . '&task=receive');
}

$coveredCredit = isset($patient_account['net_cents']) && $patient_account['net_cents'] <= 0
    && !empty($patient_account['credit_offer']['canApply']) && $ledgerActions->canAllocate();
$singleInvoice = $openInvoicesCount === 1 && !empty($patientPaymentUrl) && empty($financeRetry);

$patientFileFacts = [
    [lang('UI.patientDateOfBirth'), !empty($patient['date_of_birth']) ? formatDate($patient['date_of_birth']) : lang('UI.patientNotProvided')],
    [lang('UI.patientEmail'), $patientEmail],
    [lang('UI.patientCreatedBy'), $creatorName !== '' ? $creatorName : lang('UI.patientUnknownDoctor')],
    [lang('UI.patientMemberSince'), $memberSince],
    [lang('UI.patientLastVisit'), $lastVisitLabel],
];

$miniOdontogramInlineSvg = !empty($odontogram) ? \App\Services\ChartEvidence::template() : '';
$snapshotSourceLabelMap = [
    'examination' => lang('UI.patientSnapshotSourceExamination'),
    'contract' => lang('UI.patientSnapshotSourceContract'),
    'manual' => lang('UI.patientSnapshotSourceManual'),
];
$snapshotPreviewRows = [];
foreach (($odontogram_snapshots ?? []) as $snapshotRow) {
    $snapshotPreviewRows[] = [
        'id' => (int) ($snapshotRow['id'] ?? 0),
        'label' => $snapshotSourceLabelMap[$snapshotRow['source_type'] ?? ''] ?? lang('UI.patientSnapshotSourceUnknown'),
        'created_at' => $snapshotRow['created_at'] ?? null,
        'count' => (int) ($snapshotRow['affected_count'] ?? 0),
        'raw_label' => $snapshotRow['label'] ?? null,
        'source_url' => $snapshotRow['source_url'] ?? null,
    ];
}

$latestImagingAttachment = $latest_imaging_attachment ?? null;
$latestImagingPreviewSrc = $latest_imaging_preview_src ?? null;
include APPPATH.'Views/patient/partials/history_pages.php';
?>

<?php helper('asset'); ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-context-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-context-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-patient-workspace.css') ?>?v=<?= esc(asset_version('assets/css/studio-patient-workspace.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>

<div class="patient-workspace patient-view" data-patient-return-base="<?= esc('patient/'.(int)$patient['id'],'attr') ?>"
     <?php if (!empty($removal_revision)): ?>data-removal-revision="<?= esc($removal_revision, 'attr') ?>"<?php endif ?>>
    <div class="patient-record">
        <?php include APPPATH.'Views/patient/partials/workspace_identity.php'; ?>
<?php if ($v4Can('patients', 'edit')): ?>
            <?php
            $patientEditDrawerId = 'patientProfileEditDrawer';
            $patientEditFormId = 'patientProfileEditDrawerForm';
            ob_start();
            ?>
            <form id="<?= esc($patientEditFormId) ?>" action="<?= base_url('patient/' . (int) $patient['id'] . '/update') ?>" method="post" autocomplete="off" class="patient-form-stack">
                <?= csrf_field() ?>
                <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
                <input type="hidden" name="record_revision" value="<?= esc(\App\Libraries\PatientProfileReview::revision($patient), 'attr') ?>">
                <input type="hidden" name="return_to" data-patient-return value="<?= esc('patient/' . (int) $patient['id']) ?>">
                <section class="patient-edit-fields">
<div class="patient-fields">
                        <div>
                            <label for="profile_edit_first_name" ><?= esc(lang('UI.patientFirstName')) ?> *</label>
                            <input id="profile_edit_first_name" name="first_name" type="text" required value="<?= esc($patient['first_name'] ?? '') ?>" >
                        </div>
                        <div>
                            <label for="profile_edit_last_name" ><?= esc(lang('UI.patientLastName')) ?> *</label>
                            <input id="profile_edit_last_name" name="last_name" type="text" required value="<?= esc($patient['last_name'] ?? '') ?>" >
                        </div>
                        <div>
                            <label for="profile_edit_phone" ><?= esc(lang('UI.patientPhoneNumber')) ?><?= isset($patient['phone']) ? ' *' : '' ?></label>
                            <input id="profile_edit_phone" name="phone" type="tel" <?= isset($patient['phone']) ? 'required' : '' ?> minlength="9" maxlength="15" inputmode="numeric" pattern="[0-9٠-٩۰-۹]{9,15}" value="<?= esc($patient['phone'] ?? '') ?>" dir="ltr">
                        </div>
                        <div>
                            <label for="profile_edit_email" ><?= esc(lang('UI.patientEmail')) ?></label>
                            <input id="profile_edit_email" name="email" type="email" value="<?= esc($patient['email'] ?? '') ?>" >
                        </div>
                        <div>
                            <label for="profile_edit_date_of_birth" ><?= esc(lang('UI.patientDateOfBirth')) ?><?= isset($patient['date_of_birth']) ? ' *' : '' ?></label>
                            <input id="profile_edit_date_of_birth" name="date_of_birth" type="text" data-clinic-date="1" <?= isset($patient['date_of_birth']) ? 'required' : '' ?> value="<?= esc($patient['date_of_birth'] ?? '') ?>" >
                        </div>
                        <div data-select2-dropdown-parent>
                            <label for="profile_edit_gender" ><?= esc(lang('UI.patientGender')) ?><?= isset($patient['gender']) ? ' *' : '' ?></label>
                            <select id="profile_edit_gender" name="gender" data-force-select2 <?= isset($patient['gender']) ? 'required' : '' ?> >
                                <option value=""><?= esc(lang('UI.patientSelect')) ?></option>
                                <?php foreach (['male' => lang('UI.patientMale'), 'female' => lang('UI.patientFemale'), 'other' => lang('UI.patientOther')] as $genderValue => $genderLabel): ?>
                                    <option value="<?= esc($genderValue) ?>" <?= ($patient['gender'] ?? '') === $genderValue ? 'selected' : '' ?>><?= esc($genderLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </section>

                <section >
                    <div class="patient-fields">
                        <div>
                            <label for="profile_edit_city" ><?= esc(lang('UI.patientCity')) ?></label>
                            <input id="profile_edit_city" name="city" type="text" value="<?= esc($patient['city'] ?? '') ?>" >
                        </div>
                        <div >
                            <label for="profile_edit_notes" ><?= esc(lang('UI.patientNotes')) ?></label>
                            <?php // HTML consumes the first newline inside a textarea. ?>
                            <textarea id="profile_edit_notes" name="notes" rows="3"><?= "\n" . esc($patient['notes'] ?? '') ?></textarea>
                        </div>
                    </div>
                </section>
            </form>
            <?php
            $patientEditDrawerBody = (string) ob_get_clean();
            ob_start();
            ?>
            <div >
                <a href="<?= base_url('patient/' . (int) $patient['id'] . '/edit?' . http_build_query(['return_to' => 'patient/' . (int) $patient['id']])) ?>" >

                    <span><?= esc(lang('UI.openFullPage')) ?></span>
                </a>
                <div >
                    <button type="button"  data-app-drawer-close="<?= esc($patientEditDrawerId) ?>"><?= esc(lang('UI.cancel')) ?></button>
                    <button type="submit" form="<?= esc($patientEditFormId) ?>" ><?= esc(lang('UI.settingsSave')) ?></button>
                </div>
            </div>
            <?php
            $patientEditDrawerFooter = (string) ob_get_clean();
            ?>
            <?= view('components/app_drawer', [
                'id' => $patientEditDrawerId,
                'title' => lang('UI.patientEditPatient'),
                'recordPatient' => $patient,
                'size' => 'form',
                'body' => $patientEditDrawerBody,
                'footer' => $patientEditDrawerFooter,
            ]) ?>
        <?php endif; ?>

        <?= view('patient/partials/context_quick_drawers', [
            'patientPaymentUrl' => $patientPaymentUrl,
            'singleInvoice' => $singleInvoice,
            'coveredCredit' => $coveredCredit,
            'offerAllocation' => $ledgerActions->canAllocate(),
            'creditOffer' => $ledgerActions->canAllocate() ? ($patient_account['credit_offer'] ?? null) : null,
            'financeRetry' => $financeRetry ?? null,
            'patient' => $patient,
            'is_rtl' => $isRtl,
            'attachments_enabled' => $attachments_enabled ?? false,
            'attachment_category_options' => $attachment_category_options ?? [],
            'patient_command_treatment_types' => $patient_command_treatment_types ?? [],
            'patient_command_chair_options' => $patient_command_chair_options ?? [],
            'booking_context' => $booking_context ?? null,
            'patient_command_base_currency' => $patient_command_base_currency ?? null,
            'patient_command_currency_options' => $patient_command_currency_options ?? [],
            'patient_treatment_draft' => $patient_treatment_draft ?? [],
            'patient_command_inventory_items' => $patient_command_inventory_items ?? [],
            'treatingDoctors' => $treatingDoctors ?? [],
            'canAllocateProvider' => !empty($canAllocateProvider),
            'commission_review' => !empty($commission_review),
            'patient_command_clinic_providers' => $patient_command_clinic_providers ?? [],
            'patient_command_clinical_charge_lines' => $canViewFinance ? ($patient_command_clinical_charge_lines ?? []) : [],
            'patient_command_liquidity_account_options' => $patient_command_liquidity_account_options ?? [],
            'attachments_max_file_mb' => $attachments_max_file_mb ?? null,
        ]) ?>

        <?php if ($v4Can('patients', 'edit')): ?>
            <?= view('patient/partials/whatsapp_identity', [
                'patient' => $patient,
                'patient_whatsapp' => $patient_whatsapp ?? null,
                'patient_wa_revision' => \App\Services\PatientWhatsAppContact::revision($patient, $patient_whatsapp ?? null),
                'patient_whatsapp_optout' => $patient_whatsapp_optout ?? null,
            ]) ?>
        <?php endif ?>

        <?php
        $patientWorkspaceError = function_exists('session') ? session('error') : null;
        $patientWorkspaceError = is_string($patientWorkspaceError) && $patientWorkspaceError !== '' ? $patientWorkspaceError : null;
        $patientWorkspaceErrorShown = $patientWorkspaceError !== null;
        if ($patientWorkspaceError !== null): ?>
            <p class="form-notice form-notice--error" role="alert"><?= esc($patientWorkspaceError) ?></p>
        <?php endif ?>

        <?php if (!empty($balance_only)): ?>
            <?php if (!isset($balance_summary)): ?>
                <a class="button secondary" href="<?= esc(site_url($patientContextReturnTo.'?balance=1#patient-balance'), 'attr') ?>"><?= esc(lang('Finance.balanceDue')) ?></a>
            <?php elseif (isset($balance_summary['net_cents'])): $net = $balance_summary['net_cents']; ?>
                <p id="patient-balance"><?= esc(\App\Services\PatientLedgerActions::balanceLabel($net)) ?>
                    <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native(abs($net) / 100, $balance_summary['unit'])) ?></bdi></p>
            <?php else: ?>
                <p id="patient-balance"><?= esc(lang('Finance.reviewAccount')) ?></p>
            <?php endif ?>
        <?php endif ?>
        <div class="patient-shell">
            <noscript>
                <nav aria-label="<?= esc(lang('UI.patientHistory')) ?>">
                    <?php foreach ($historyTabs as $section => $label): ?>
                        <a href="<?= esc($historyNavigation[$section]['latest']) ?>#<?= esc($section) ?>-content"><?= esc(lang($label)) ?></a>
                    <?php endforeach; ?>
                </nav>
            </noscript>
            <!-- Tab Navigation -->
            <div class="patient-shell-nav">
                <div>
                    <nav aria-label="<?= esc(lang('UI.patientProfileWorkspace')) ?>" role="tablist">
                        <button type="button" data-patient-tab="details"
                                id="details-tab"
                                role="tab"
                                aria-selected="true"
                                aria-controls="details-content"
                                tabindex="0"
                                class="tab-button active">
                            <span ><?= esc(lang('UI.patientTabDetails')) ?></span>
                        </button>
                        <button type="button" data-patient-tab="timeline"
                                id="timeline-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="timeline-content"
                                tabindex="-1"
                                class="tab-button">
                            <span ><?= esc(lang('UI.patientTabTimeline')) ?></span>
                        </button>
                        <button type="button" data-patient-tab="examinations"
                                id="examinations-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="examinations-content"
                                tabindex="-1"
                                class="tab-button">
                            <span ><?= esc(lang('UI.patientTabExams')) ?></span> <span class="tab-count"><?= (int) ($historyCounts['examinations'] ?? count($examinations)) ?></span>
                        </button>
                        <button type="button" data-patient-tab="appointments"
                                id="appointments-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="appointments-content"
                                tabindex="-1"
                                class="tab-button">
                            <span ><?= esc(lang('UI.patientTabAppts')) ?></span> <span class="tab-count"><?= (int) ($historyCounts['appointments'] ?? count($appointments)) ?></span>
                        </button>
                        <button type="button" data-patient-tab="treatments"
                                id="treatments-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="treatments-content"
                                tabindex="-1"
                                class="tab-button">
                            <span ><?= esc(lang('UI.patientTreatments')) ?></span> <span class="tab-count"><?= (int) ($historyCounts['treatments'] ?? count($treatments)) ?></span>
                        </button>
                        <button type="button" data-patient-tab="prescriptions"
                                id="prescriptions-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="prescriptions-content"
                                tabindex="-1"
                                class="tab-button">
                            <span ><?= esc(lang('UI.patientTabRx')) ?></span> <span class="tab-count"><?= count($prescriptions) ?></span>
                        </button>
                        <?php if (!empty($attachments_enabled)): ?>
                            <button type="button" data-patient-tab="attachments"
                                    id="attachments-tab"
                                    role="tab"
                                    aria-selected="false"
                                    aria-controls="attachments-content"
                                    tabindex="-1"
                                    class="tab-button">
                                <span ><?= esc(lang('UI.patientTabAttachments')) ?></span> <span class="tab-count"><?= count($attachments ?? []) ?></span>
                            </button>
                        <?php endif; ?>
                        <?php if (!empty($contracts_enabled)): ?>
                            <button type="button" data-patient-tab="contracts"
                                    id="contracts-tab"
                                    role="tab"
                                    aria-selected="false"
                                    aria-controls="contracts-content"
                                    tabindex="-1"
                                    class="tab-button">
                                <span ><?= esc(lang('UI.patientTabContracts')) ?></span> <span class="tab-count"><?= count($contracts ?? []) ?></span>
                            </button>
                        <?php endif; ?>
                        <?php if ($canViewFinance): ?>
                        <button type="button" data-patient-tab="finances"
                                id="finances-tab"<?= $deferLedger ? ' data-deferred-ledger' : '' ?>
                                role="tab"
                                aria-selected="false"
                                aria-controls="finances-content"
                                tabindex="-1"
                                class="tab-button">
                            <span ><?= esc(lang('UI.patientTabFinancials')) ?></span> <?php if (!$deferLedger): ?><span class="tab-count"><?= $ledgerCount ?></span><?php endif ?>
                        </button>
                        <?php endif; ?>
                    </nav>

                    <?php $filters = $workspace_history['query'] ?? []; ?>
                    <details id="historyControls" class="hidden"<?= !empty($filters['q']) || !empty($filters['start']) || !empty($filters['end']) || isset($workspace_history['ledger_draft']) ? ' open' : '' ?>>
                        <summary><?= esc(lang('UI.patientSearchHistory')) ?></summary>
                        <div class="patient-filter-strip">
                            <div>
                                <label for="historySearch"><?= esc(lang('UI.patientSearchHistory')) ?></label>
                                <input type="search" dir="auto" id="historySearch" maxlength="200" value="<?= esc($workspace_history['query']['q'] ?? '', 'attr') ?>">
                            </div>
                            <div>
                                <label><?= esc(lang('Studio.dateFrom')) ?>
                                    <input type="text" data-clinic-date="1"
                                           id="startDate" value="<?= esc($workspace_history['query']['start'] ?? '', 'attr') ?>">
                                </label>
                                <label><?= esc(lang('Studio.dateTo')) ?>
                                    <input type="text" data-clinic-date="1"
                                           id="endDate" value="<?= esc($workspace_history['query']['end'] ?? '', 'attr') ?>">
                                </label>
                                <button id="historySearchAll" class="button secondary" type="button" data-patient-history-apply><?= esc(lang('PatientHistory.search')) ?></button>
                                <button type="button" class="button secondary" data-patient-history-clear><?= esc(lang('UI.patientClear')) ?></button>
                            </div>
                        </div>
                    </details>
                </div>
            </div>

            <!-- Tab Content -->
            <div class="patient-panels">
                <!-- Patient Details Tab -->
                <?php include APPPATH.'Views/patient/partials/workspace_details.php'; ?>

                <?php if (!empty($attachments_enabled)): ?>
                    <!-- Attachments Tab -->
                    <?php include APPPATH.'Views/patient/partials/workspace_attachments.php'; ?>
                <?php endif; ?>

                <?php if (!empty($contracts_enabled)): ?>
                    <!-- Contracts Tab -->
                    <?php include APPPATH.'Views/patient/partials/workspace_contracts.php'; ?>
                <?php endif; ?>

                <?php foreach (['timeline', 'examinations', 'appointments', 'treatments'] as $section): ?>
                    <?php if (isset($workspaceHistoryPages[$section]) || ($section === 'timeline' && !isset($workspace_history))): ?>
                        <?php include APPPATH.'Views/patient/partials/workspace_'.$section.'.php'; ?>
                    <?php else: ?>
                        <div id="<?= esc($section) ?>-content" class="tab-content hidden" data-deferred-history>
                            <a href="<?= esc($historyNavigation[$section]['latest']) ?>"><?= esc(lang($historyTabs[$section])) ?></a>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
                <!-- Prescriptions Tab -->
                <?php include APPPATH.'Views/patient/partials/workspace_prescriptions.php'; ?>
                <!-- Financials Tab -->
                <?php if ($canViewFinance && !$deferLedger) include APPPATH.'Views/patient/partials/workspace_finances.php'; ?>
            </div>
        </div>
    </div>
</div>

<style>
    .patient-odontogram-mini-svg {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        height: 100%;
        padding: 0.7rem 0.9rem;
        background: linear-gradient(180deg, #ffffff, #f8fafc);
    }

    .patient-mini-odontogram-svg {
        width: 100%;
        height: 100%;
        display: block;
    }

    .patient-odontogram-mini-svg svg {
        width: 100%;
        height: auto;
        display: block;
    }

    .patient-odontogram-mini-svg text {
        pointer-events: none;
        font-family: inherit;
    }

    .patient-odontogram-mini-svg .tooth-overlay {
        mix-blend-mode: multiply;
        pointer-events: none;
    }

</style>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php include APPPATH.'Views/components/studio_csrf_runtime.php'; ?>
<?php include APPPATH.'Views/components/clinic_dates.php'; ?>
<?= view('patient/partials/create_form_script', ['contextOnly'=>!$v4Can('patients', 'edit')]) ?>
<?php if ($v4Can('treatments', 'create')): ?>
<script data-manual-init src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>"></script>
<script src="<?= base_url('assets/js/studio-treatment-form.js') ?>?v=<?= esc(asset_version('assets/js/studio-treatment-form.js')) ?>"></script>
<?php endif ?>
<script src="<?= base_url('assets/js/contextual-workspace.js') ?>?v=<?= esc(asset_version('assets/js/contextual-workspace.js')) ?>"></script>
<script src="<?= base_url('assets/js/app-drawer.js') ?>?v=<?= esc(asset_version('assets/js/app-drawer.js')) ?>"></script>
<?php include APPPATH.'Views/patient/partials/history_runtime.php'; ?>

<?php if ($canViewFinance && $v4Can('finance', 'create')) include APPPATH.'Views/patient/partials/clinical_presentation_runtime.php'; ?>

<script src="<?= base_url('assets/js/studio-patient-workspace.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-workspace.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-patient-sections.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-sections.js')) ?>" defer></script>
<?= $this->endSection() ?>
