<?php
$editing = !empty($editing);
$record = $editing ? ($examination ?? []) : ($copyDefaults ?? []);
$selected = $selected_patient ?? ($patients[0] ?? []);
$tr = static fn(string $key) => lang('Examination.' . $key);
$editDraft = $editDraft ?? [];
$freshCopy = !empty($freshCopy);
$value = static function (string $key, $fallback = '') use ($editing, $record, $editDraft, $freshCopy) {
    $initial = $record[$key] ?? $fallback;
    if ($editing) return $editDraft[$key] ?? $initial;
    return $freshCopy ? $initial : old($key, $initial, false);
};
$patientId = (string) $value('patient_id', $selected['id'] ?? '');
$health=['health_update_medical_changes'=>'health_q_medical_changes','health_update_medication_changes'=>'health_q_medication_changes','health_update_allergies_reactions'=>'health_q_allergies_reactions','health_update_pregnancy'=>'health_q_pregnancy','health_update_current_symptoms'=>'health_q_current_symptoms'];$checked=static fn(string $key)=>in_array($value($key),['1',1,true,'true','on','yes'],true);
$clinicalFields=($editing||isset($copyToken))?['history_of_present_illness','dental_history','clinical_findings','diagnosis','prognosis','recommendations','examination_notes']:['dental_history','clinical_findings','diagnosis','examination_notes'];
$needsDoctor = !$editing && empty($treatingDoctors);
$reviewDoctorDraft = $needsDoctor && ($reviewModalDraft ?? (!$freshCopy && old('chief_complaint', null, false) !== null));
?>
<?= view('components/treating_doctor', [
    'setupPatient' => $selected, 'reviewDoctorDraft' => $reviewDoctorDraft, 'reviewModalDraft' => !empty($reviewModalDraft),
    'rosterUnavailable' => !isset($treatingDoctors),
    'freshCopy' => $freshCopy ?? false, 'doctors' => $treatingDoctors ?? [], 'visit' => $visit ?? null,
    'recoveredTreatingUserId' => $editing ? $value('treating_user_id', 0) : null,
    'existing' => $editing ? $record : null, 'locked' => !empty($doctorLocked),
]) ?>
<?php if ($needsDoctor && !$reviewDoctorDraft) return; ?>
<?php if ($reviewDoctorDraft): ?><fieldset disabled class="studio-form"><?php endif ?>

<section class="form-section"><header><h2><?= esc($tr('required_information')) ?></h2></header><div class="clinical-core-fields"><div class="form-field clinical-patient"><?php $fixedPatient = isset($copyToken) || !empty($visit['id']) || !empty($record['appointment_id']) || !empty($historyPatientLocked); if ($fixedPatient): ?>
<input type="hidden" name="patient_id" value="<?= (int) ($record['patient_id'] ?? $selected['id']) ?>"<?php if (!empty($selected['gender'])): ?> data-history-gender="<?= esc($selected['gender'] ?? '', 'attr') ?>"<?php endif; ?>>
<strong><bdi><?= esc(trim(($selected['first_name'] ?? '').' '.($selected['last_name'] ?? '')) ?: '#'.(int) ($record['patient_id'] ?? $selected['id'])) ?></bdi></strong><?php if (!empty($selected['patient_id'])): ?> <bdi dir="ltr"><?= esc($selected['patient_id']) ?></bdi><?php endif ?>
<?php if (!empty($historyPatientLocked)): ?><small><?= esc($tr('history_patient_locked')) ?></small><?php endif; ?>
<?php else: ?><label for="patientSelect"><?= esc($tr('patient_required')) ?></label><select name="patient_id" id="patientSelect" required data-studio-patient-picker data-show-patient-code
    <?php if ($editing): ?>data-clear-label="<?= esc($tr('change_patient'), 'attr') ?>"<?php endif ?>
    data-review-patient="<?= $editing ? 'edit' : 'new' ?>"
    data-review-title="<?= esc($tr('review_patient'), 'attr') ?>"
    data-review-message="<?= esc($tr($editing ? 'review_reassignment' : 'discard_answers'), 'attr') ?>"
    data-review-confirm="<?= esc($tr($editing ? 'change_patient' : 'change_and_clear'), 'attr') ?>"
    data-review-cancel="<?= esc($tr('keep_patient'), 'attr') ?>" data-no-phone="<?= esc(lang('UI.patientNoPhone'),'attr') ?>" data-url="<?= base_url('api/search/patients') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'),'attr') ?>" data-search-loading="<?= esc(lang('Studio.loadingList'),'attr') ?>" data-search-failed="<?= esc(lang('Studio.searchFail'),'attr') ?>" data-placeholder="<?= esc($tr('search_patients_placeholder'),'attr') ?>"><option value=""><?= esc($tr('select_patient')) ?></option><?php if($patientId!==''): ?><option value="<?= esc($patientId,'attr') ?>" data-gender="<?= esc($selected['gender']??'','attr') ?>" selected><?= esc((string)($selected['id']??'')===$patientId?trim(($selected['first_name']??'').' '.($selected['last_name']??'')).' · '.($selected['phone']??'').(!empty($selected['patient_id']) ? ' · '.$selected['patient_id'] : ''):lang('Studio.patientNumber',['id'=>$patientId])) ?></option><?php endif; ?></select><?php endif ?></div>
<div class="form-field"><label for="examination_type"><?= esc($tr('examination_type_required')) ?></label><select name="examination_type" id="examination_type" required><option value=""><?= esc($tr('select_type')) ?></option><?php foreach(['initial','periodic','emergency','follow_up'] as $type): ?><option value="<?= $type ?>" <?= $value('examination_type')===$type?'selected':'' ?>><?= esc($tr('type_'.$type)) ?></option><?php endforeach; ?></select></div><div class="form-field"><label for="examination_date"><?= esc($tr('examination_date_required')) ?></label><input type="date" name="examination_date" id="examination_date" value="<?= esc($value('examination_date',date('Y-m-d')),'attr') ?>" required></div>
<?php if($editing): ?><div class="form-field"><label for="status"><?= esc($tr('status')) ?></label><select name="status" id="status"><?php foreach(['pending','in_progress','completed','cancelled'] as $status): ?><option value="<?= $status ?>" <?= $value('status')===$status?'selected':'' ?>><?= esc($tr('status_'.$status)) ?></option><?php endforeach; ?></select></div><?php endif; ?>
</div>
<?php if (!$needsDoctor): ?>
<?= view('components/clinical_alerts', [
    'alertPatientId' => $fixedPatient ? ($record['patient_id'] ?? $selected['id']) : $patientId,
    'alertPicker' => !$fixedPatient,
    'earlierExam' => $editing && $fixedPatient ? ($examination['medical_history'] ?? '') : '',
]) ?>
<?php endif ?>
<div class="form-field clinical-complaint"><label for="chief_complaint"><?= esc($tr('chief_complaint_required')) ?></label><textarea name="chief_complaint" id="chief_complaint" rows="3" required minlength="10" aria-describedby="complaint-length"><?= esc($value('chief_complaint')) ?></textarea><small id="complaint-length"><?= esc($tr('complaint_length')) ?></small></div></section>
<section class="form-section clinical-health">
<header><h2><?= esc($tr('health_update_since_last_visit')) ?></h2></header>
<div class="clinical-health-grid"><?php foreach($health as $key=>$label): ?><div class="clinical-health-question" <?= $key==='health_update_pregnancy'?'data-pregnancy-only="1"':'' ?>><label class="clinical-switch"><span><?= esc($tr($label)) ?></span><input type="hidden" name="<?= $key ?>" value="0"><input type="checkbox" class="health-update-toggle" name="<?= $key ?>" id="<?= $key ?>" value="1" <?= $checked($key)?'checked':'' ?>></label></div><?php endforeach; ?></div><div class="form-field" id="healthUpdateDetailsWrap"><label for="health_update_details"><?= esc($tr('health_update_details')) ?></label><textarea name="health_update_details" id="health_update_details" rows="3"><?= esc($value('health_update_details')) ?></textarea></div></section>
<section class="form-section"><header class="clinical-details-heading"><h2><?= esc($tr('additional_clinical_details')) ?></h2></header>
<div class="clinical-narrative-grid"><?php foreach($clinicalFields as $key): ?><div class="form-field"><label for="<?= $key ?>"><?= esc($tr($key)) ?></label><textarea name="<?= $key ?>" id="<?= $key ?>" rows="4"><?= esc($value($key)) ?></textarea></div><?php endforeach; ?></div></section>
<?php if ($reviewDoctorDraft): ?></fieldset><?php endif ?>
