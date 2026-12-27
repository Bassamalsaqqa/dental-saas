<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-clinical-form.css') ?>?v=<?= esc(asset_version('assets/css/studio-clinical-form.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$treatment = $treatment ?? [];
$supplementOnly = $editing && ($careMode ?? '') === 'supplement';
$tr = static fn(string $key) => lang('Treatment.'.$key);
$back = workflow_cancel($editing ? 'treatment/'.(int) $treatment['id'] : 'treatments', $return_to ?? null);
$errors = is_array(session('errors')) ? session('errors') : [];
$validation = $validation ?? session('validation');
if ($validation instanceof \CodeIgniter\Validation\Validation) {
    $errors = array_merge($errors, $validation->getErrors());
}
$previousPatient = old('patient_id', null, false);
$reselectPatient = isset($treatmentDraft) ? empty($patients)
    : (($editing || !empty($selected_examination_id)) && $previousPatient !== null
        && (!is_scalar($previousPatient) || (string) $previousPatient !== (string) ($patients[0]['id'] ?? '')));
if ($reselectPatient) {
    unset($errors['patient_id']);
    $errors['treatment-patient'] = $tr('reselect_patient');
}
?>
<div class="clinical-form-workspace"><header class="record-heading"><h1><?= esc(!empty($amending) ? lang('ClinicalReview.amendText') : ($supplementOnly ? lang(isset($inventory_items) ? 'ClinicalReview.supplement' : 'ClinicalReview.reviewCharge') : $tr($editing?'edit_treatment':'create_new_treatment'))) ?></h1><a class="button secondary" href="<?= esc($back,'attr') ?>"><?= esc(lang('Studio.back')) ?></a></header>
<?php if ($editing && (!empty($reviewRequired) || session('error') === lang('Studio.recordNeedsReview'))): ?>
<section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(lang('Studio.recordNeedsReview')) ?></section>
<?php elseif($errors||session('error')): ?><section class="form-notice form-notice--error" role="alert"><h2><?= esc(lang('Studio.checkFields')) ?></h2><?php if(session('error')): ?><p><?= esc(session('error')) ?></p><?php endif; ?><ul><?php foreach($errors as $name=>$message): ?><li><a href="#<?= esc($name,'attr') ?>"><?= esc($message) ?></a></li><?php endforeach; ?></ul></section><?php endif; ?>
<?php if ($editing && !empty($conflictDraft) && !empty($patients[0])): ?>
    <?= view('examination/partials/clinical_conflict', [
        'kind' => 'treatment', 'submitted' => $conflictDraft, 'owner' => $patients[0],
    ]) ?>
<?php endif ?>
<?php $canSubmit = $editing || !empty($treatingDoctors); ?>
<?php if ($canSubmit): ?>
<form class="studio-form" id="treatment-form" method="post" data-unsaved-form<?= !empty($languageRetry) && !empty($treatmentDraft) ? ' data-recovered' : '' ?> action="<?= base_url($editing?'treatment/'.(int)$treatment['id'].(!empty($amending) ? '/amend' : '/update'):'treatment/store') ?>"><?= csrf_field() ?>
<?= view('components/studio_context') ?>
<?php else: ?><div class="studio-form"><?php endif ?>
<?php if ($editing && isset($record_revision)): ?>
<input type="hidden" name="compare_conflict" value="1">
<input type="hidden" name="record_revision" value="<?= esc($record_revision, 'attr') ?>">
<?php endif ?>
<?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?><?php if(!$editing):foreach(['appointment_id'=>'selected_appointment_id','examination_id'=>'selected_examination_id'] as $name=>$source): ?><input type="hidden" name="<?= $name ?>" value="<?= esc($$source??'','attr') ?>"><?php endforeach;endif; ?>
<?php if (!empty($amending)): ?>
    <input type="hidden" name="patient_id" value="<?= (int)$treatment['patient_id'] ?>">
    <section class="form-section">
        <h2><bdi><?= esc(trim(($patients[0]['first_name'] ?? '').' '.($patients[0]['last_name'] ?? ''))) ?></bdi> · <?= esc(\App\Libraries\TreatmentCatalog::recordName($treatment)) ?></h2>
        <?= view('components/treating_doctor', [
            'doctors'=>$treatingDoctors, 'existing'=>$treatment,
            'recoveredTreatingUserId'=>$treatmentDraft['treating_user_id'] ?? (int)($treatment['treating_user_id'] ?? 0),
        ]) ?>
        <div class="form-field">
            <?php
            $selectedType = $treatmentDraft['treatment_type'] ?? $treatment['treatment_type'];
            if (!isset($treatment_types[$selectedType])) $selectedType = \App\Libraries\TreatmentCatalog::KEEP_UNKNOWN;
            include __DIR__.'/partials/treatment_catalog.php';
            ?>
            <?php if (isset($treatment_types[\App\Libraries\TreatmentCatalog::KEEP_UNKNOWN])): ?>
                <p><?= esc($tr('historical_unknown_help')) ?></p>
            <?php endif ?>
        </div>
        <?php if ($canEditTooth): ?>
        <div class="form-field">
            <label for="tooth_number"><?= esc($tr('tooth_number')) ?></label>
            <input id="tooth_number" name="tooth_number" maxlength="10" value="<?= esc($treatmentDraft['tooth_number'] ?? $treatment['tooth_number'] ?? '', 'attr') ?>">
        </div>
        <?php endif ?>
        <div class="form-field">
            <label for="description"><?= esc($tr('treatment_description_required')) ?></label>
            <textarea id="description" dir="auto" name="description" rows="4" required minlength="10" maxlength="16000"><?= esc($treatmentDraft['description'] ?? $treatment['treatment_description'] ?? '') ?></textarea>
        </div>
        <div class="form-field">
            <label for="treatment_notes"><?= esc($tr('treatment_notes')) ?></label>
            <textarea id="treatment_notes" dir="auto" name="treatment_notes" rows="3" maxlength="16000"><?= esc($treatmentDraft['treatment_notes'] ?? $treatment['treatment_notes'] ?? '') ?></textarea>
        </div>
        <?php if (!empty($chargeEffect)): ?>
            <p><strong><?= esc($tr('captured_charge')) ?></strong> · <bdi><?= esc(implode(' · ', $chargeEffect)) ?></bdi></p>
        <?php endif ?>
        <p><?= esc(lang('ClinicalReview.textEffect')) ?></p>
    </section>
<?php else: ?>
<?= view('treatment/partials/studio_form_fields',array_merge($this->getData(),['editing'=>$editing, 'reselectPatient'=>$reselectPatient])) ?>
<?php endif ?>
<?php if ($canSubmit): ?>
<footer class="form-actions task-actions">
<button type="submit" class="button primary"><?= esc(!empty($amending) ? lang('ClinicalReview.amendText') : ($supplementOnly ? lang(isset($inventory_items) ? 'ClinicalReview.saveSupplement' : 'ClinicalReview.saveCharge') : $tr($editing?'update_treatment':'create_treatment'))) ?></button>
<a class="button secondary" data-form-cancel href="<?= esc($back,'attr') ?>"><?= esc($tr('cancel')) ?></a>
</footer></form>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?php else: ?></div><?php endif ?></div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-treatment-form.js') ?>?v=<?= esc(asset_version('assets/js/studio-treatment-form.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
