<?php helper('asset'); include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$studioFormErrors = $retry['errors'] ?? [];
$editError = isset($retry['message']) ? lang($retry['message']) : session('error');
?>
<header class="page-title-row registration-heading"><div><h1><?= esc(lang('UI.patientEditTitle')) ?></h1><span class="patient-edit-identity"><?= esc(trim(($patient['first_name']??'').' '.($patient['last_name']??''))) ?> <span dir="ltr"><?= esc($patient['patient_id']??'') ?></span></span></div><a class="button secondary" href="<?= esc(workflow_cancel('patient/'.(int)$patient['id'],$return_to??('patient/'.(int)$patient['id']))) ?>"><?= esc(lang('Studio.patient')) ?></a></header>
<?php if ($editError || $studioFormErrors):
    if ($studioFormErrors) {
        $orderedEditErrors = [];
        foreach (['first_name', 'last_name', 'phone', 'date_of_birth', 'gender', 'email', 'city', 'notes', 'alert_has_allergies', 'alert_allergies_details', 'alert_taking_medications', 'alert_medications_details', 'alert_blood_thinners', 'alert_blood_thinners_details', 'alert_diabetes', 'alert_diabetes_details', 'alert_high_blood_pressure', 'alert_blood_pressure_details', 'alert_heart_condition', 'alert_heart_condition_details', 'alert_pregnant', 'alert_pregnancy_details', 'alert_anesthesia_problem', 'alert_anesthesia_problem_details'] as $errorKey) {
            if (array_key_exists($errorKey, $studioFormErrors)) {
                $orderedEditErrors[$errorKey] = $studioFormErrors[$errorKey];
            }
        }
        $studioFormErrors = $orderedEditErrors + $studioFormErrors;
    }
?>
<section class="form-notice form-notice--error" role="alert" aria-labelledby="form-error-title">
    <h2 id="form-error-title"><?= esc($studioFormErrors ? lang('Studio.checkFields') : $editError) ?></h2>
    <?php if ($studioFormErrors): ?>
        <?php if ($editError): ?><p><?= esc($editError) ?></p><?php endif ?>
        <ul>
            <?php foreach ($studioFormErrors as $key => $message): ?>
                <li><a href="#<?= esc($key, 'attr') ?>"><?= esc($message) ?></a></li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>
</section>
<?php endif ?>
<form action="<?= base_url('patient/'.(int)$patient['id'].'/update') ?>" method="POST" class="studio-form" data-patient-create-form autocomplete="off" data-unsaved-form<?= !empty($retry['draft']) ? ' data-recovered' : '' ?>>
<?= csrf_field() ?>
<input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
<input type="hidden" name="record_revision" value="<?= esc($record_revision, 'attr') ?>">
<input type="hidden" name="edit_alerts" value="1">
<input type="hidden" name="alert_revision" value="<?= esc($alert_revision, 'attr') ?>">
<?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?>
<?= view('patient/partials/studio_create_fields', [
    'studioFormErrors' => $studioFormErrors, 'is_rtl' => $is_rtl ?? false,
    'missingDetails' => array_keys(array_filter($patient, static fn($value) => $value === null)),
    'studioEditing' => true, 'ignoreOldInput' => true,
    'studioPatient' => ($retry['draft'] ?? []) + $patient,
]) ?>
<footer class="form-actions"><a class="button secondary" href="<?= esc(workflow_cancel('patient/'.(int)$patient['id'],$return_to??('patient/'.(int)$patient['id']))) ?>" data-form-cancel><?= esc(lang('UI.cancel')) ?></a><button class="button primary" type="submit"><?= esc(lang('UI.patientUpdatePatient')) ?></button></footer>
</form>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?= view('patient/partials/create_form_script') ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
