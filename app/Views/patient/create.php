<?php helper('asset'); include APPPATH.'Views/layouts/partials/view_permissions.php'; include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$intakeDraft = $intakeDraft ?? [];
$intakeErrors = $intakeErrors ?? [];
$intakeError = $intakeError ?? null;
$canView = $v4Can('patients', 'view');
if (!empty($intakeUnconfirmed) && !$canView) {
    $intakeError = lang('Studio.askToReconcile');
}
$canBook = $v4Can('appointments', 'create');
$bookingOrigin = in_array(explode('?', (string) ($return_to ?? ''), 2)[0], ['appointment/create', 'appointments/create'], true);
// A retry must not pick up another tab's navigation trail.
$defaultReturn = $canView ? 'patient' : 'dashboard';
$cancelUrl = !empty($languageRetry)
    ? base_url(($bookingOrigin && !$canBook) ? $defaultReturn : ($return_to ?? $defaultReturn))
    : workflow_cancel($defaultReturn, $return_to ?? null);
$backLabel = $cancelUrl === base_url($defaultReturn)
    ? ($canView ? 'Studio.registry' : 'Studio.backToToday')
    : 'Studio.back';
$bookFirst = $canBook && ($intakeDraft['post_submit_action'] ?? ($bookingOrigin ? 'save_and_book' : 'save_only')) === 'save_and_book';
// Enter submits the first button, including on a retry without JavaScript.
$actions = ['save_only' => ['check', $bookFirst ? 'Studio.saveOnly' : 'UI.settingsSave']];
if ($canBook) {
    $actions['save_and_book'] = ['calendar', 'UI.patientSaveAndBookAppointment'];
}
if ($bookFirst) {
    $actions = array_reverse($actions);
}
?>
<div class="patient-registration">
<header class="page-title-row registration-heading"><div><h1><?= esc(lang('UI.patientCreateTitle')) ?></h1></div>
<a class="button secondary" data-form-cancel href="<?= esc($cancelUrl) ?>"><?= esc(lang($backLabel)) ?></a>
</header>
<?php if ($intakeError || $intakeErrors):
    if ($intakeErrors) {
        $orderedIntakeErrors = [];
        foreach (['phone', 'confirm_shared_phone', 'first_name', 'last_name', 'date_of_birth', 'gender', 'email', 'city', 'insurance_provider', 'insurance_number', 'notes', 'alert_has_allergies', 'alert_allergies_details', 'alert_taking_medications', 'alert_medications_details', 'alert_blood_thinners', 'alert_blood_thinners_details', 'alert_diabetes', 'alert_diabetes_details', 'alert_high_blood_pressure', 'alert_blood_pressure_details', 'alert_heart_condition', 'alert_heart_condition_details', 'alert_pregnant', 'alert_pregnancy_details', 'alert_anesthesia_problem', 'alert_anesthesia_problem_details'] as $errorKey) {
            if (array_key_exists($errorKey, $intakeErrors)) {
                $orderedIntakeErrors[$errorKey] = $intakeErrors[$errorKey];
            }
        }
        $intakeErrors = $orderedIntakeErrors + $intakeErrors;
    }
?>
<section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus aria-labelledby="form-error-title">
    <h2 id="form-error-title"><?= esc($intakeErrors ? lang('Studio.checkFields') : $intakeError) ?></h2>
    <?php if ($intakeErrors): ?>
        <?php if ($intakeError): ?><p><?= esc($intakeError) ?></p><?php endif ?>
        <ul>
            <?php foreach ($intakeErrors as $key => $message): ?>
                <li><a href="#<?= esc($key, 'attr') ?>"><?= esc($message) ?></a></li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>
<?php endif ?>
<?php if (empty($intakeUnconfirmed)): ?>
<form action="<?= base_url('patient/store') ?>" method="POST" class="studio-form" data-patient-create-form autocomplete="off" data-unsaved-form<?= !empty($intakeDraft) ? ' data-recovered' : '' ?> data-pending-text="<?= esc(lang('Studio.submittingForm'),'attr') ?>">
<?= csrf_field() ?>
<?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?>
<?= view('patient/partials/studio_create_fields',[
    'studioFormErrors' => $intakeErrors, 'is_rtl' => $is_rtl ?? false,
    'studioEditing' => false, 'ignoreOldInput' => true, 'studioPatient' => $intakeDraft,
]) ?>
<footer class="form-actions task-actions">
<?php foreach ($actions as $action => [$icon, $label]): ?>
<button class="button <?= $action === array_key_first($actions) ? 'primary' : 'secondary' ?>" type="submit" name="post_submit_action" value="<?= esc($action, 'attr') ?>"><?= $studioIcon($icon) ?><?= esc(lang($label)) ?></button>
<?php endforeach ?>
<a class="button secondary" href="<?= esc($cancelUrl) ?>" data-form-cancel><?= esc(lang('UI.cancel')) ?></a>
</footer>
</form>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?= view('patient/partials/create_form_script') ?>
<?php endif ?>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
