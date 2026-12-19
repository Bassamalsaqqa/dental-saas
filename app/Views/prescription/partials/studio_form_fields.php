<?php
include APPPATH.'Views/layouts/partials/studio_icons.php';
$editing=!empty($editing);$prescription=$prescription??[];$patient=$selected_patient??($patients[0]??[]);$patientId=(string)($patient['id']??'');
$medicines=old('medicines', null, false);if(!is_array($medicines))$medicines=\App\Services\PrescriptionMedicines::rows($prescription);if(!$medicines)$medicines=[['name'=>'','dosage'=>'','frequency'=>'','duration'=>'']];
$needsDoctor = !$editing && empty($treatingDoctors);
$reviewDoctorDraft = $needsDoctor && ($reviewModalDraft ?? (old('medicines', null, false) !== null || old('instructions', null, false) !== null));
if ($reviewDoctorDraft && !empty($reviewModalDraft) && !$patient) {
    $previousPatient = old('patient_id', null, false);
    if (is_scalar($previousPatient) && ctype_digit((string) $previousPatient)) $patientId = (string) $previousPatient;
}
?>
<?php if (!$editing && isset($visit['id'])): ?><input type="hidden" name="appointment_id" value="<?= (int) $visit['id'] ?>"><?php endif ?>
<?php if ($editing && isset($unmatchedPatient)): ?>
<input type="hidden" name="unmatched_patient" value="<?= esc($unmatchedPatient, 'attr') ?>">
<?php endif ?>
<?= view('components/treating_doctor', [
    'setupPatient' => $patient, 'reviewDoctorDraft' => $reviewDoctorDraft, 'reviewModalDraft' => !empty($reviewModalDraft),
    'rosterUnavailable' => !isset($treatingDoctors),
    'doctors' => $treatingDoctors ?? [], 'visit' => $visit ?? null,
    'existing' => $editing ? $prescription : null, 'locked' => !empty($doctorLocked),
]) ?>
<?php if ($needsDoctor && !$reviewDoctorDraft) return; ?>
<?php if ($reviewDoctorDraft): ?><fieldset disabled class="studio-form"><?php endif ?>

<section class="form-section"><header><h2><?= esc(lang('Studio.patientIdentity')) ?></h2></header><div class="form-field"><?php if (!empty($visit['id']) || !empty($prescription['source_appointment_id'])): ?>
<input type="hidden" name="patient_id" value="<?= (int) $patientId ?>">
<strong><?= esc(trim(($patient['first_name'] ?? '').' '.($patient['last_name'] ?? '')) ?: '#'.(int) $patientId) ?></strong><?php if (!empty($patient['patient_id'])): ?> <bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi><?php endif ?>
<?php else: ?><label for="patientSelect"><?= esc(lang('Prescription.patient_required')) ?></label><select name="patient_id" id="patientSelect" required data-studio-patient-picker data-show-patient-code data-no-phone="<?= esc(lang('UI.patientNoPhone'),'attr') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'),'attr') ?>" data-search-loading="<?= esc(lang('Studio.loadingList'),'attr') ?>" data-search-failed="<?= esc(lang('Studio.searchFail'),'attr') ?>" data-url="<?= base_url('api/search/patients') ?>" data-placeholder="<?= esc(lang('Prescription.search_patients_placeholder'),'attr') ?>"><option value=""><?= esc(lang('Prescription.select_patient')) ?></option><?php if($patientId!==''): ?><option value="<?= esc($patientId,'attr') ?>" selected><?= esc($patient&&(string)($patient['id']??'')===$patientId?trim(($patient['first_name']??'').' '.($patient['last_name']??'')).' · '.(($patient['phone'] ?? '') ?: $patientId).(!empty($patient['patient_id']) ? ' · '.$patient['patient_id'] : ''):lang('Studio.patientNumber',['id'=>$patientId])) ?></option><?php endif; ?></select><?php endif ?></div></section>
<?php if (!$needsDoctor): ?>
<?= view('components/clinical_alerts', ['alertPatientId' => $patientId, 'alertPicker' => empty($visit['id']) && empty($prescription['source_appointment_id'])]) ?>
<?php endif ?>
<section class="form-section"><header class="care-actions"><h2><?= esc(lang('Prescription.medicines')) ?></h2><button class="button secondary" id="add-medicine" type="button"><?= esc(lang('Prescription.add_medicine')) ?></button></header><div id="medicines-container">
<?php foreach(array_values($medicines) as $index=>$medicine): ?><div class="medicine-item" data-medicine-row>
<?php foreach(['name'=>'medicine_name_required','dosage'=>'dosage_required','frequency'=>'frequency_required','duration'=>'duration_required'] as $name=>$label): ?><div class="form-field"><label for="medicine-<?= $index ?>-<?= $name ?>"><?= esc(lang('Prescription.'.$label)) ?></label><input id="medicine-<?= $index ?>-<?= $name ?>" name="medicines[<?= $index ?>][<?= $name ?>]" value="<?= esc($medicine[$name]??'','attr') ?>" required></div><?php endforeach; ?><button class="button destructive" type="button" data-remove-medicine aria-label="<?= esc(lang('Studio.removeMedicine'),'attr') ?>"><?= $studioIcon('close') ?></button></div><?php endforeach; ?></div></section>
<section class="form-section"><header><h2><?= esc(lang('Studio.prescriptionInstructions')) ?></h2></header><div class="prescription-date-grid">
<?php foreach (['prescribed_date', 'expiry_date'] as $name): ?>
<div class="form-field">
    <label for="rx-<?= $name ?>"><?= esc(lang('Prescription.'.$name)) ?> *</label>
    <input id="rx-<?= $name ?>" type="date" name="<?= $name ?>" required
        value="<?= esc(old($name, $prescription[$name] ?? ($name === 'prescribed_date' ? date('Y-m-d') : ''), false), 'attr') ?>"
        <?php if (isset($errors[$name])): ?>aria-invalid="true" aria-describedby="rx-<?= $name ?>-error"
            <?php if ($name === 'prescribed_date' || !isset($errors['prescribed_date'])): ?>autofocus<?php endif ?>
        <?php endif ?>>
    <?php if (isset($errors[$name])): ?><span id="rx-<?= $name ?>-error"><?= esc($errors[$name]) ?></span><?php endif ?>
</div>
<?php endforeach ?>
<?php if($editing): ?><div class="form-field"><label for="rx-status"><?= esc(lang('Prescription.status_required')) ?></label><select id="rx-status" name="status" required><?php foreach(['active','expired','cancelled','pending'] as $value): ?><option value="<?= $value ?>" <?= old('status',$prescription['status']??'active')===$value?'selected':'' ?>><?= esc(lang('Prescription.status_'.$value)) ?></option><?php endforeach; ?></select></div><?php endif; ?></div>
<div class="form-field rx-instructions"><label for="rx-instructions"><?= esc(lang('Prescription.instructions')) ?></label><textarea id="rx-instructions" name="instructions" rows="4" <?php if (isset($errors['instructions'])): ?><?php if (!isset($errors['expiry_date']) && !isset($errors['prescribed_date'])): ?>autofocus <?php endif ?>aria-invalid="true" aria-describedby="rx-instructions-error"<?php endif ?>><?= esc(old('instructions',$prescription['instructions']??'', false)) ?></textarea>
<?php if (isset($errors['instructions'])): ?><span id="rx-instructions-error"><?= esc($errors['instructions']) ?></span><?php endif ?>
</div></section>
<?php if ($reviewDoctorDraft): ?></fieldset><?php endif ?>
