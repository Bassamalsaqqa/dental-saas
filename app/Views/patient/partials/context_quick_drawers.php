<?php
if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
} elseif (!is_callable($v4Can ?? null)) {
    $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action);
}
$patientId = (int) ($patient['id'] ?? 0);
$returnTo = 'patient/' . $patientId;
$drawerIdentity = ['recordPatient' => $patient];
$isRtl = !empty($is_rtl);
$attachmentsEnabled = !empty($attachments_enabled);
$baseCurrency = (string) ($patient_command_base_currency ?? settings()->get('currency', 'ILS'));
$currencyOptions = $patient_command_currency_options ?? [$baseCurrency];
$chairOptions = $patient_command_chair_options ?? [];
$treatmentTypes = $patient_command_treatment_types ?? [];
$inventoryItems = $patient_command_inventory_items ?? null;
$clinicProviders = $patient_command_clinic_providers ?? [];
$clinicalChargeLines = $patient_command_clinical_charge_lines ?? [];
$liquidityOptions = $patient_command_liquidity_account_options ?? [];
$attachmentCategoryOptions = $attachment_category_options ?? [];
$maxFileMb = $attachments_max_file_mb ?? null;

$fullUrl = static function (string $path) use ($patientId, $returnTo): string {
    return workflow_context_url($path . (str_contains($path, '?') ? '&' : '?') . 'patient_id=' . $patientId, $returnTo);
};
$buttonClass = 'patient-command-action button secondary';
$primaryButtonClass = 'patient-command-action button primary';
$footer = static function (string $drawerId, string $submitLabel, string $fullPageUrl, string $formId): string {
    ob_start();
    ?>
    <div>
        <a href="<?= esc($fullPageUrl) ?>" class="button secondary" data-patient-context-link>
            <span><?= esc(lang('UI.openFullPage')) ?></span>
        </a>
        <div>
            <button type="button" class="button secondary" data-app-drawer-close="<?= esc($drawerId) ?>"><?= esc(lang('UI.cancel')) ?></button>
            <button type="submit" class="button primary" form="<?= esc($formId) ?>"><?= esc($submitLabel) ?></button>
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
};
$formWrap = static function (string $formId, string $action, string $body, ?string $returnTo = null, bool $multipart = false, string $attrs = '', bool $withContext = true): string {
    ob_start();
    ?>
    <form id="<?= esc($formId) ?>" action="<?= esc($action) ?>" method="post" <?= $multipart ? 'enctype="multipart/form-data"' : '' ?>  <?= $attrs ?>>
        <?= csrf_field() ?>
        <?php if ($withContext): ?><?= view('components/studio_context') ?><?php endif ?>
        <?php if ($returnTo): ?><input type="hidden" name="return_to" data-patient-return value="<?= esc($returnTo) ?>"><?php endif; ?>
        <?= $body ?>
    </form>
    <?php
    return (string) ob_get_clean();
};
$treatingDoctors = $treatingDoctors ?? [];
$clinicalSummary = null;
$clinicalBody = static function (string $formId, string $kind, array $fields, bool $hasDraft, array $doctorData = [])
    use ($patient, $treatingDoctors, $formWrap, $returnTo, &$clinicalSummary): string {
    $doctor = view('components/treating_doctor', $doctorData + [
        'doctors' => $treatingDoctors, 'visit' => null, 'existing' => null, 'prefix' => $kind . '_',
        'setupPatient' => $patient, 'reviewDoctorDraft' => !$treatingDoctors && $hasDraft,
    ]);
    if (!$treatingDoctors && !$hasDraft) return $doctor;
    $body = view($kind . '/partials/form_fields', $fields + ['inPatientDrawer' => true, 'reviewDoctorDraft' => !$treatingDoctors]);
    if (!$treatingDoctors) return $doctor . '<fieldset disabled>' . $body . '</fieldset>';
    $clinicalSummary ??= view('components/clinical_alerts', ['alertPatientId' => $patient['id'], 'alertPicker' => false]);
    return $formWrap($formId, base_url($kind . '/store'), $doctor . $clinicalSummary . $body, $returnTo);
};
?>

<?php if ($v4Can('examinations', 'create') || $v4Can('treatments', 'create') || $v4Can('appointments', 'create')
    || !empty($patientPaymentUrl) || $v4Can('finance', 'create') || ($attachmentsEnabled && $v4Can('patients', 'edit'))): ?>
<section class="patient-command-workspace" aria-label="<?= esc(lang('UI.patientCommandActions'), 'attr') ?>">
    <div>
        <h2><?= esc(lang('UI.patientCommandActions')) ?></h2>
        <div>
            <?php if ($v4Can('examinations', 'create')): ?>
                <button type="button" class="<?= esc($primaryButtonClass) ?>" data-app-drawer-open="patientExamDrawer">
                    <span><?= esc(lang('UI.addExamination')) ?></span>
                </button>
            <?php endif; ?>
            <?php if ($v4Can('treatments', 'create')): ?>
                <button type="button" class="<?= esc($buttonClass) ?>" data-app-drawer-open="patientTreatmentDrawer">
                    <span><?= esc(lang('UI.addTreatment')) ?></span>
                </button>
            <?php endif; ?>
            <?php if ($v4Can('appointments', 'create')): ?>
                <button type="button" class="<?= esc($buttonClass) ?>" data-app-drawer-open="patientAppointmentDrawer">
                    <span><?= esc(lang('UI.newAppointment')) ?></span>
                </button>
            <?php endif; ?>
            <?php if (!empty($creditOffer)): ?>
                <?= view('finance/partials/credit_offer', ['offer'=>$creditOffer + ['quick'=>true]]) ?>
            <?php endif ?>
            <?php if (empty($coveredCredit) && !empty($patientPaymentUrl) && (!empty($singleInvoice) || !$v4Can('finance', 'create'))
                && $v4Can('finance', 'view') && $v4Can('finance', 'edit')): ?>
                <a class="<?= esc($buttonClass) ?>" data-quick-payment href="<?= esc($patientPaymentUrl, 'attr') ?>"><?= esc(lang(!empty($creditOffer) ? 'ReceiptLink.receiveNewPayment' : 'Finance.receiveInvoicePayment')) ?></a>
            <?php endif ?>
            <?php if ($v4Can('finance', 'create')): ?>
                <button type="button" class="<?= esc($buttonClass) ?>" data-quick-payment data-app-drawer-open="patientPaymentDrawer"><?= esc(lang(!empty($coveredCredit) || !empty($singleInvoice) ? 'ReceiptLink.separatePayment' : (!empty($creditOffer) ? 'ReceiptLink.receiveNewPayment' : 'Finance.receiveInvoicePayment'))) ?></button>
            <?php endif ?>
            <?php if($v4Can('finance','create')||($attachmentsEnabled&&$v4Can('patients','edit'))): ?>
            <div class="workspace-action-menu patient-more-actions"><button type="button" class="button secondary" popovertarget="patient-more-actions-panel"><?= esc(lang('Studio.patientMoreActions')) ?></button><nav id="patient-more-actions-panel" popover="auto" data-studio-menu-panel aria-label="<?= esc(lang('Studio.patientMoreActions'),'attr') ?>">
            <?php if ($v4Can('finance', 'create')): ?>
                <button type="button" class="<?= esc($buttonClass) ?>" data-app-drawer-open="patientChargeDrawer">
                    <span><?= esc(lang('UI.addPatientCharge')) ?></span>
                </button>
            <?php endif; ?>
            <?php if ($attachmentsEnabled && $v4Can('patients', 'edit')): ?>
                <button type="button" class="<?= esc($buttonClass) ?>" data-app-drawer-open="patientDocumentDrawer">
                    <span><?= esc(lang('UI.addDocument')) ?></span>
                </button>
            <?php endif; ?>
            </nav></div>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php endif ?>

<?php if ($v4Can('examinations', 'create')): ?>
    <?php
    $examFormId = 'patientExamDrawerForm';
    $examDraft = old('chief_complaint', null, false) !== null
        && in_array(old('patient_id', null, false), [$patientId, (string) $patientId], true);
    $body = $clinicalBody($examFormId, 'examination', [
        'contextual' => true,
        'selected_patient' => $patient,
        'validation' => session()->getFlashdata('validation'),
        'is_rtl' => $isRtl,
    ], $examDraft);
    ?>
    <?= view('components/app_drawer', $drawerIdentity + [
        'id' => 'patientExamDrawer',
        'title' => lang('UI.addExamination'),
        'size' => 'form',
        'body' => $body,
        'footer' => $treatingDoctors ? $footer('patientExamDrawer', lang('Examination.create_examination'), $fullUrl('examination/create'), $examFormId) : '',
    ]) ?>
<?php endif; ?>

<?php if ($v4Can('appointments', 'create')): ?>
    <?php
    $appointmentFormId = 'patientAppointmentDrawerForm';
    $bookingContext = $booking_context ?? \App\Services\ProviderDirectoryService::bookingContextForView((int) session('active_clinic_id'));
    $canBookVisit = !empty($bookingContext['providers']) && !empty($bookingContext['rooms'])
        && empty($bookingContext['unavailable']) && ($bookingContext['schema_ready'] ?? true);
    $body = view('appointment/partials/form_fields', [
        'manualTime' => !$v4Can('appointments', 'view'),
        'inPatientDrawer' => true,
        'contextual' => true,
        'booking_context' => $bookingContext,
        'bookingReturn' => $returnTo,
        'selected_patient' => $patient,
        'chair_options' => $chairOptions,
        'clinic_today' => $clinic_today ?? null,
        'requested_date' => $requested_date ?? $clinic_today ?? null,
        'requested_time' => $requested_time ?? null,
        'is_rtl' => $isRtl,
    ]);
    if ($canBookVisit) {
        $body = $formWrap($appointmentFormId, base_url('appointment/store'), $body, $returnTo);
    }
    ?>
    <?= view('components/app_drawer', $drawerIdentity + [
        'id' => 'patientAppointmentDrawer',
        'title' => lang('UI.newAppointment'),
        'size' => 'form',
        'body' => $body,
        'footer' => $canBookVisit ? $footer('patientAppointmentDrawer', lang('UI.appointmentSchedule'), $fullUrl('appointment/create'), $appointmentFormId) : '',
    ]) ?>
<?php endif; ?>

<?php if ($v4Can('treatments', 'create')): ?>
    <?php
    $treatmentFormId = 'patientTreatmentDrawerForm';
    $body = $clinicalBody($treatmentFormId, 'treatment', [
        'contextual' => true,
        'selected_patient' => $patient,
        'patients' => [$patient],
        'treatment_types' => $treatmentTypes,
        'inventory_items' => $inventoryItems,
        'treatmentDraft' => $patient_treatment_draft ?? [],
        'clinic_providers' => $clinicProviders,
        'validation' => null,
        'is_rtl' => $isRtl,
        'id_prefix' => 'patient_treatment_charge',
    ], !empty($patient_treatment_draft), [
        'freshCopy' => !isset($patient_treatment_draft['treating_user_id']),
        'recoveredTreatingUserId' => $patient_treatment_draft['treating_user_id'] ?? null,
    ]);
    ?>
    <?= view('components/app_drawer', $drawerIdentity + [
        'id' => 'patientTreatmentDrawer',
        'title' => lang('UI.addTreatment'),
        'size' => 'form',
        'body' => $body,
        'footer' => $treatingDoctors ? $footer('patientTreatmentDrawer', lang('Treatment.create_treatment'), $fullUrl('treatment/create'), $treatmentFormId) : '',
    ]) ?>
<?php endif; ?>

<?php if ($v4Can('finance', 'create')): ?>
    <?php foreach ([
        'patientPaymentDrawer' => ['payment', lang('Finance.receiveInvoicePayment')],
        'patientChargeDrawer' => ['invoice', lang('UI.addPatientCharge')],
    ] as $drawerId => $config): ?>
        <?php
        [$type, $title] = $config;
        $financeFormId = $drawerId . 'Form';
        $lines = $type === 'invoice' ? $clinicalChargeLines : [];
        $drawerPicker = \App\Services\InvoicePickerState::resolve(
            $drawerId, $patientId, $type, $lines, [], $financeRetry['draft'] ?? []
        );
        if ($drawerPicker['blocked']): ?>
            <p class="booking-warning" role="alert">
                <?= esc(lang('Finance.chargeSelectionUnavailable')) ?>
                <button type="button" class="button secondary" data-app-drawer-open="patientChargeDrawer"><?= esc(lang('Finance.billClinicalWork')) ?></button>
                <a href="<?= esc($fullUrl('finance/create?transaction_type=invoice'), 'attr') ?>"><?= esc(lang('Finance.startManualInvoice')) ?></a>
            </p>
        <?php endif;

        $reminder = $type === 'payment' ? view('finance/partials/receipt_handoff', [
            'isPayment' => true,
            'receiptInDrawer' => true,
            'offerAllocation' => !empty($offerAllocation),
            'paymentDraft' => $drawerPicker['restore'] ? ($financeRetry['draft'] ?? []) : [],
            'receiptPatientId' => (string) $patientId,
            'canReceiveInvoicePayment' => $v4Can('finance', 'view') && $v4Can('finance', 'edit'),
            'receiptReturned' => false,
        ]) : '';
        $body = $formWrap($financeFormId, base_url('finance/store'), view('finance/partials/form_fields', [
            'inPatientDrawer' => true,
            'financeRetry' => $drawerPicker['restore'] ? $financeRetry : null,
            'contextual' => true,
            'id_prefix' => $drawerId,
            'selected_patient' => $patient,
            'patients' => [$patient],
            'transaction_type_preset' => $type,
            'lock_transaction_type' => true,
            'base_currency' => $baseCurrency,
            'currency_options' => $currencyOptions,
            'liquidity_account_options' => $liquidityOptions,
            'canAllocateProvider' => !empty($canAllocateProvider),
            'commission_review' => !empty($commission_review),
            'clinic_providers' => $clinicProviders,
            'clinical_charge_lines' => $lines,
            'drawer_picker' => $drawerPicker,
            'is_rtl' => $isRtl,
        ]) . $reminder, $returnTo, true, 'data-finance-calc data-provider-split data-base-currency="' . esc($baseCurrency) . '"');
        ?>
        <?= view('components/app_drawer', $drawerIdentity + [
            'id' => $drawerId,
            'title' => $title,
            'size' => 'wide',
            'body' => $body,
            'footer' => $footer($drawerId, lang($type === 'payment' ? 'Finance.recordPaymentLabel' : 'Finance.createInvoice'), $fullUrl('finance/create?transaction_type=' . $type), $financeFormId),
        ]) ?>
    <?php endforeach; ?>
    <script defer src="<?= base_url('assets/js/studio-provider-allocations.js') ?>?v=<?= esc(asset_version('assets/js/studio-provider-allocations.js')) ?>"></script>
    <script src="<?= base_url('assets/js/finance-calc.js') ?>?v=<?= esc(asset_version('assets/js/finance-calc.js')) ?>"></script>
<?php endif; ?>

<?php if ($attachmentsEnabled && $v4Can('patients', 'edit')): ?>
    <?php
    $documentFormId = 'patientDocumentDrawerForm';
    $body = $formWrap($documentFormId, base_url('patient/' . $patientId . '/attachments/upload'), view('patient/partials/attachment_form_fields', [
        'patient' => $patient,
        'attachment_category_options' => $attachmentCategoryOptions,
        'max_file_mb' => $maxFileMb,
        'inline_upload' => false,
    ]), $returnTo, true, withContext: false);
    ?>
    <?= view('components/app_drawer', $drawerIdentity + [
        'id' => 'patientDocumentDrawer',
        'title' => lang('UI.addDocument'),
        'size' => 'form',
        'body' => $body,
        'footer' => $footer('patientDocumentDrawer', lang('UI.patientUploadFiles'), base_url('patient/' . $patientId . '?tab=attachments'), $documentFormId),
    ]) ?>
<?php endif; ?>
