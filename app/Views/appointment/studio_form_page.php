<?php
$amending_schedule = $editing && !empty($amending_schedule);
$can_amend_schedule = $editing && !empty($can_amend_schedule);
$heading = $amending_schedule ? 'DoctorSchedulingOutcome.amendSchedule' : ($editing ? 'UI.appointmentEdit' : 'UI.appointmentNew');
$resumed = !$editing && !empty($resumed_booking);
$bookingIntake = !$editing && empty($selected_patient)
    && empty($examination_id) && empty($clinical_procedure_id);
$errors = $resumed ? ($booking_errors ?? []) : (is_array(session('errors')) ? session('errors') : []);
$error = $resumed ? ($booking_error ?? null) : session('error');
if (!$resumed && session('validation') instanceof \CodeIgniter\Validation\Validation) {
    $errors = array_merge($errors, session('validation')->getErrors());
}
$back = workflow_cancel($editing ? 'appointment/' . (int) $appointment['id'] : 'appointment', $return_to ?? null);
helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php if ($bookingIntake): ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><?php endif ?>
<?php if (!$editing): ?><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css"><?php endif ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-items.css') ?>?v=<?= esc(asset_version('assets/css/studio-items.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row registration-heading"><h1><?= esc(lang($heading)) ?></h1><a class="button secondary" href="<?= esc($back,'attr') ?>"><?= esc(lang('Studio.back')) ?></a></header>
<?php if ($can_amend_schedule && !$amending_schedule): ?>
    <a class="button primary"  href="<?= esc(site_url('appointment/' . (int) $appointment['id'] . '/edit') . '?' . http_build_query(['correct_schedule' => 1, 'return_to' => $return_to ?? '']), 'attr') ?>"><?= esc(lang('DoctorSchedulingOutcome.amendSchedule')) ?></a>
<?php endif ?>
<?php if($errors||$error): ?><section class="form-notice form-notice--error" role="alert"><h2><?= esc(lang('Studio.checkFields')) ?></h2><?php if($error): ?><p><?= esc($error) ?></p><?php endif; ?><ul><?php foreach($errors as $message): ?><li><?= esc($message) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<form class="studio-form" method="post" action="<?= base_url($editing?'appointment/'.(int)$appointment['id'].'/update':'appointment/store') ?>" data-unsaved-form><?= csrf_field() ?>
<?php foreach(['return_to','examination_id','clinical_procedure_id'] as $key): $value = $$key ?? null; if(!empty($value)): ?><input type="hidden" name="<?= $key ?>" value="<?= esc($value,'attr') ?>"><?php endif;endforeach; ?>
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
<?php include APPPATH.'Views/appointment/partials/studio_booking_fields.php'; ?>
<footer class="form-actions"><a class="button secondary" href="<?= esc($back,'attr') ?>" data-form-cancel><?= esc(lang('Studio.cancel')) ?></a><?php if (!$needsSetup): ?><button class="button primary" type="submit"><?= esc(lang($amending_schedule ? 'DoctorSchedulingOutcome.amendSchedule' : ($editing ? 'UI.appointmentUpdate' : 'Studio.book'))) ?></button><?php endif ?></footer></form>
<?php if ($bookingIntake && !$needsSetup): ?>
    <?= view('patient/partials/studio_intake_dialog', ['studioIcon'=>$studioIcon, 'fromBooking'=>true]) ?>
<?php endif ?>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if (!$editing): ?><script src="https://code.jquery.com/jquery-3.7.1.min.js"></script><script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script><?php endif ?>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script>
<?php if (empty($amending_schedule)): ?><script src="<?= base_url('assets/js/studio-booking.js') ?>?v=<?= esc(asset_version('assets/js/studio-booking.js')) ?>" defer></script><?php endif ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
