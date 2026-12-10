<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-items.css') ?>?v=<?= esc(asset_version('assets/css/studio-items.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $editing=true;$back=workflow_cancel($editing?'appointment/'.(int)$appointment['id']:'appointment',$return_to??null);$errors=is_array(session('errors'))?session('errors'):[];$validation=session('validation');if($validation instanceof \CodeIgniter\Validation\Validation)$errors=array_merge($errors,$validation->getErrors()); ?>
<header class="page-title-row registration-heading"><h1><?= esc(lang(!empty($amending_schedule) ? 'DoctorSchedulingOutcome.amendSchedule' : 'UI.appointmentEdit')) ?></h1><a class="button secondary" href="<?= esc($back,'attr') ?>"><?= esc(lang('Studio.back')) ?></a></header>
<?php if (!empty($can_amend_schedule) && empty($amending_schedule)): ?>
    <a class="button secondary" href="<?= esc(site_url('appointment/' . (int) $appointment['id'] . '/edit') . '?' . http_build_query(['correct_schedule' => 1, 'return_to' => $return_to ?? '']), 'attr') ?>"><?= esc(lang('DoctorSchedulingOutcome.amendSchedule')) ?></a>
<?php endif ?>
<?php if($errors||session('error')): ?><section class="form-notice form-notice--error" role="alert"><h2><?= esc(lang('Studio.checkFields')) ?></h2><?php if(session('error')): ?><p><?= esc(session('error')) ?></p><?php endif; ?><ul><?php foreach($errors as $message): ?><li><?= esc($message) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<form class="studio-form" method="post" action="<?= base_url($editing?'appointment/'.(int)$appointment['id'].'/update':'appointment/store') ?>" data-unsaved-form><?= csrf_field() ?>
<?php foreach(['return_to','examination_id','clinical_procedure_id'] as $key):if(!empty($$key)): ?><input type="hidden" name="<?= $key ?>" value="<?= esc($$key,'attr') ?>"><?php endif;endforeach; ?>
<?php if (!empty($amending_schedule)): ?>
    <input type="hidden" name="amendment_key" value="<?= esc(old('amendment_key', $amendment_key), 'attr') ?>">
    <input type="hidden" name="amendment_revision" value="<?= esc(old('amendment_revision', $amendment_revision), 'attr') ?>">
    <input type="hidden" name="appointment_type" value="<?= esc($original_appointment['appointment_type'], 'attr') ?>">
    <section class="form-section">
        <p><?= esc(lang('DoctorSchedulingOutcome.originalSchedule')) ?> <bdi><?= esc($original_appointment['appointment_date'] . ' ' . substr($original_appointment['appointment_time'], 0, 5)) ?></bdi></p>
        <div class="form-field">
            <label for="amendment-reason"><?= esc(lang('DoctorSchedulingOutcome.amendmentReason')) ?></label>
            <textarea id="amendment-reason" name="amendment_reason" required maxlength="500" rows="3"><?= esc(old('amendment_reason', '')) ?></textarea>
        </div>
    </section>
<?php endif ?>
<?= view('appointment/partials/studio_booking_fields',array_merge($this->getData(),['editing'=>$editing,'errors'=>$errors])) ?>
<footer class="form-actions"><a class="button secondary" href="<?= esc($back,'attr') ?>" data-form-cancel><?= esc(lang('Studio.cancel')) ?></a><button class="button primary" type="submit"><?= esc(lang($editing?'UI.appointmentUpdate':'Studio.book')) ?></button></footer></form>
<dialog id="form-discard-dialog" class="help-dialog" aria-labelledby="discard-title"><header><h2 id="discard-title"><?= esc(lang('Studio.discardTitle')) ?></h2><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="discard-actions"><button class="button secondary" data-discard-stay><?= esc(lang('Studio.keepEditing')) ?></button><button class="button primary" data-discard-confirm><?= esc(lang('Studio.discardChanges')) ?></button></div></dialog>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><?php if (empty($amending_schedule)): ?><script src="<?= base_url('assets/js/studio-booking.js') ?>?v=<?= esc(asset_version('assets/js/studio-booking.js')) ?>" defer></script><?php endif ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
