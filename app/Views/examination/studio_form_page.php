<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-clinical-form.css') ?>?v=<?= esc(asset_version('assets/css/studio-clinical-form.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $examination=$examination??[];$tr=static fn(string $key)=>lang('Examination.'.$key);$back=isset($copyBack)?(!empty($return_to)?workflow_context_url($copyBack,$return_to):base_url($copyBack)):workflow_cancel($editing?'examination/'.(int)$examination['id']:'examinations',$return_to??null);$errors=is_array(session('errors'))?session('errors'):[];$validation=session('validation');if($validation instanceof \CodeIgniter\Validation\Validation)$errors=array_merge($errors,$validation->getErrors()); ?>
<div class="clinical-form-workspace"><header class="record-heading"><h1><?= esc(isset($copyToken)?lang('Studio.copyExam'):$tr($editing?'edit_examination_title':'new_examination_title')) ?></h1><a class="button secondary" href="<?= esc($back,'attr') ?>"><?= esc(lang('Studio.back')) ?></a></header>
<?php if ($editing) $errors = $editErrors ?? []; if ($editing && session('error') === lang('Studio.recordNeedsReview')): ?>
<section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(lang('Studio.recordNeedsReview')) ?></section>
<?php elseif($errors||session('error')): ?><section class="form-notice form-notice--error" role="alert"><h2><?= esc(lang('Studio.checkFields')) ?></h2><?php if(session('error')): ?><p><?= esc(session('error')) ?></p><?php endif; ?><ul><?php foreach($errors as $name=>$message): ?><li><a href="#<?= esc($name,'attr') ?>"><?= esc($message) ?></a></li><?php endforeach; ?></ul></section><?php endif; ?>
<?php if ($editing && !empty($conflictDraft) && !empty($patients[0])): ?>
    <?= view('examination/partials/clinical_conflict', [
        'kind' => 'examination', 'submitted' => $conflictDraft, 'owner' => $patients[0],
    ]) ?>
<?php endif ?>
<?php $canSubmit = $editing || !empty($treatingDoctors); ?>
<?php if (!empty($visit['id']) && !empty($selected_patient)): ?>
    <div class="clinical-visit-context">
        <strong><bdi><?= esc(trim(($selected_patient['first_name'] ?? '') . ' ' . ($selected_patient['last_name'] ?? ''))) ?></bdi>
            <bdi dir="ltr"><?= esc($selected_patient['patient_id'] ?? '') ?></bdi></strong>
        <?php if ($v4Can('appointments', 'view')): ?>
            <span><?= esc(lang('UI.appointmentDetails')) ?> <bdi dir="ltr">#<?= (int) $visit['id'] ?></bdi></span>
            <bdi dir="ltr"><?= esc(formatDate($visit['appointment_date']) . ' · ' . formatTime($visit['appointment_time'])) ?></bdi>
            <?php if ($room = \App\Libraries\AppointmentRoomLabel::forAppointment($visit)): ?>
                <span><?= esc(lang('ClinicRooms.required')) ?> <bdi><?= esc($room) ?></bdi></span>
            <?php endif ?>
        <?php endif ?>
        <?php if (!empty($prior_exam_id) && $v4Can('examinations', 'view')): ?>
            <a class="button secondary" target="_blank" rel="noopener noreferrer"
               href="<?= esc(base_url('examination/' . (int) $prior_exam_id), 'attr') ?>"><?= esc($tr('review_prior_exam')) ?></a>
        <?php endif ?>
    </div>
<?php endif ?>
<?php if ($canSubmit): ?>
<form class="studio-form" id="examination-form" method="post" data-unsaved-form<?= !empty($languageRetry) && !empty(session('_ci_old_input')['post']) ? ' data-recovered' : '' ?> action="<?= isset($copyToken)?esc(current_url(),'attr'):base_url($editing?'examination/'.(int)$examination['id'].'/update':'examination/store') ?>"><?= csrf_field() ?>
<?= view('components/studio_context') ?>
<?php else: ?><div class="studio-form"><?php endif ?>
<?php if ($editing): ?>
<input type="hidden" name="compare_conflict" value="1">
<input type="hidden" name="record_revision" value="<?= esc($record_revision ?? '', 'attr') ?>">
<?php endif ?>
<?php if($canSubmit && isset($copyToken)): ?>
<input type="hidden" name="copy_source" value="<?= (int) $copySource ?>">
<input type="hidden" name="copy_token" value="<?= esc($copyToken,'attr') ?>">
<p><?= esc(lang('Studio.copyReview')) ?></p>
<?php endif; ?>
<?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?><?php if(!$editing): ?><input type="hidden" name="appointment_id" value="<?= esc($selected_appointment_id??'','attr') ?>"><?php endif; ?>
<?= view('examination/partials/studio_form_fields',array_merge($this->getData(),['editing'=>$editing])) ?>
<?php if ($canSubmit): ?>
<footer class="form-actions task-actions">
<button type="submit" class="button primary"><?= esc($tr($editing?'update_examination':'create_examination')) ?></button>
<?php if (!$editing && !empty($selected_appointment_id) && $v4Can('treatments', 'create')): ?>
<button type="submit" name="after_save" value="treatment" class="button secondary"><?= esc($tr('saveAndTreat')) ?></button>
<?php endif ?>
<?php if ($v4Can('patients', 'view')): ?>
<button type="submit" name="after_save" value="odontogram" class="button secondary"><?= esc($tr($editing?'save_and_open_chart':'create_and_open_chart')) ?></button>
<?php endif ?>
<a class="button secondary" data-form-cancel href="<?= esc($back,'attr') ?>"><?= esc($tr('cancel')) ?></a>
</footer></form>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?php else: ?></div><?php endif ?></div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-clinical-form.js') ?>?v=<?= esc(asset_version('assets/js/studio-clinical-form.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
