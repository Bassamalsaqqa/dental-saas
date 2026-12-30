<?php
$amending_schedule = $editing && !empty($amending_schedule);
$can_amend_schedule = $editing && !empty($can_amend_schedule);
$heading = $amending_schedule ? 'DoctorSchedulingOutcome.amendSchedule' : ($editing ? 'UI.appointmentEdit' : 'UI.appointmentNew');
if (!empty($rebook_source)) $heading = 'AppointmentRebooking.title';
$bookingIntake = !$editing && (empty($selected_patient) || !empty($pending_patient))
    && empty($examination_id) && empty($clinical_procedure_id);
$recovery = $editing ? ($edit_retry ?? null) : ($booking_retry ?? null);
$errors = [];
$labels = [
    'patient_id' => 'UI.appointmentPatientRequired', 'appointment_type' => 'UI.appointmentTypeRequired',
    'walk_in' => 'Studio.walkIn', 'appointment_date' => 'UI.appointmentDateRequired',
    'appointment_time' => ($recovery['draft']['walk_in'] ?? '') === '1' ? 'Studio.walkIn' : 'UI.appointmentTimeRequired',
    'duration' => 'UI.appointmentDurationRequired', 'provider_user_id' => 'DoctorScheduling.doctorRequired',
    'room_id' => 'ClinicRooms.required', 'notes' => 'UI.appointmentAdditionalNotes',
    'amendment_reason' => 'DoctorSchedulingOutcome.amendmentReason',
    'clinical_procedure_id' => 'Appointment.procedureInvalid',
];
foreach (array_keys($recovery['errors'] ?? []) as $field) {
    if (isset($labels[$field])) $errors[$field] = trim(lang($labels[$field]), ' *');
}
$unconfirmed = ($recovery['message'] ?? '') === 'Studio.bookingUnconfirmed';
$error = isset($recovery['message']) ? lang($recovery['message']) : null;
$canReconcile = $unconfirmed && has_permission('appointments', 'view');
if ($unconfirmed && !$canReconcile) {
    $error = lang('Studio.askToReconcile');
} elseif (!$editing && !$recovery && in_array(session('error'), [lang('DoctorScheduleSettings.bookingExpired'), lang('Studio.roomAlreadyReady')], true)) {
    $error = session('error');
}
$back = workflow_cancel($editing ? 'appointment/' . (int) $appointment['id'] : 'appointment', $return_to ?? null);
helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php if ($bookingIntake): ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><?php endif ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-items.css') ?>?v=<?= esc(asset_version('assets/css/studio-items.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row booking-heading"><h1><?= esc(lang($heading)) ?></h1><a class="button secondary" href="<?= esc($back,'attr') ?>"><?= esc(lang('Studio.back')) ?></a></header>
<?php if ($can_amend_schedule && !$amending_schedule): ?>
    <a class="button primary"  href="<?= esc(site_url('appointment/' . (int) $appointment['id'] . '/edit') . '?' . http_build_query(['correct_schedule' => 1, 'return_to' => $return_to ?? '']), 'attr') ?>"><?= esc(lang('DoctorSchedulingOutcome.amendSchedule')) ?></a>
<?php endif ?>
<?php if ($errors || $error):
    $slotConflict = !$editing && ($recovery['message'] ?? '') === 'DoctorSchedulingOutcome.clinicOnlyUnavailable'
        && !array_diff_key($errors, ['appointment_time'=>true]);
    $editTimeError = $editing && array_keys($errors) === ['appointment_time'];
    $fieldsVisible = $editing || (!empty($booking_context['providers']) && !empty($booking_context['rooms']));
    $fieldIds = ['walk_in'=>'bookingWalkIn', 'patient_id'=>'patientSelect', 'provider_user_id'=>'providerSelect', 'room_id'=>'roomSelect',
        'appointment_date'=>'appointmentDate', 'appointment_time'=>($recovery['draft']['walk_in'] ?? '') === '1' ? 'bookingWalkIn' : 'appointmentTime', 'duration'=>'duration',
        'appointment_type'=>'appointmentType', 'notes'=>'booking-notes', 'amendment_reason'=>'amendment-reason']; ?>
    <section <?= $slotConflict ? 'id="booking-conflict"' : ($editTimeError ? 'id="edit-time-error"' : '') ?> class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus<?= !empty($review_intake) && !array_diff_key($errors, ['patient_id'=>true]) ? ' data-intake-review-error' : '' ?>>
        <h2><?= esc(lang($editing ? 'AppointmentEdit.notSaved' : 'Studio.checkFields')) ?></h2>
        <?php if ($error): ?><p><?= esc($error) ?></p><?php endif ?>
        <?php if ($canReconcile): ?>
            <a class="button secondary" href="<?= esc(base_url('appointments?date=' . rawurlencode($requested_date ?? $clinic_today)), 'attr') ?>"><?= esc(lang('Studio.schedule')) ?></a>
        <?php endif ?>
        <?php if ($errors): ?><ul><?php foreach ($errors as $field=>$message): ?><li>
            <?php if ($fieldsVisible && isset($fieldIds[$field]) && !($editing && $field === 'patient_id')): ?>
                <a href="#<?= $fieldIds[$field] ?>"><?= esc($message) ?></a>
            <?php else: ?><?= esc($message) ?><?php endif ?>
        </li><?php endforeach ?></ul><?php endif ?>
    </section>
<?php endif ?>
<form class="studio-form booking-form" method="post" action="<?= base_url($editing?'appointment/'.(int)$appointment['id'].'/update':'appointment/store') ?>" data-unsaved-form<?= !empty($recovery['draft']) ? ' data-recovered' : '' ?>><?= csrf_field() ?>
<?= view('components/studio_context') ?>
<?php foreach(['return_to','examination_id','clinical_procedure_id','follow_up_visit','follow_up_treatment'] as $key): $value = $$key ?? null; if(!empty($value)): ?><input type="hidden" name="<?= $key ?>" value="<?= esc($value,'attr') ?>"><?php endif;endforeach; ?>
<?php if (!empty($rebook_source)): ?>
    <input type="hidden" name="rebook_from" value="<?= (int) $rebook_source['id'] ?>">
    <input type="hidden" name="rebook_revision" value="<?= esc(\App\Services\AppointmentStageReview::revision($rebook_source), 'attr') ?>">
    <section class="form-section">
        <h2><?= esc(lang('DoctorSchedulingOutcome.originalSchedule')) ?>
            <a href="<?= esc(base_url('appointment/' . (int) $rebook_source['id']), 'attr') ?>"><bdi><?= esc($rebook_source['appointment_id']) ?></bdi></a>
        </h2>
        <p><?= esc(lang(\App\Libraries\AppointmentLabels::stageKey($rebook_source['status']))) ?>
            · <bdi dir="ltr"><?= esc(formatDate($rebook_source['appointment_date']) . ' · ' . formatTime($rebook_source['appointment_time'])) ?></bdi>
            · <bdi><?= esc(\App\Libraries\ProviderDisplayLabel::forOption($rebook_source['provider_user_id'] ?? null, $rebook_source['chair_name'] ?? '') ?: lang('Studio.notAssigned')) ?></bdi>
            · <bdi><?= esc(\App\Libraries\AppointmentRoomLabel::forAppointment($rebook_source) ?: lang('Studio.notAssigned')) ?></bdi>
        </p>
        <p><?= esc(lang('AppointmentRebooking.explain')) ?></p>
        <?php if (!empty($next_booking) && !isset($next_booking['deleted_at'])): ?>
            <p class="booking-warning"><?= esc(lang('UI.patientNextAppointment')) ?>
                <a href="<?= esc(base_url('appointment/' . (int) $next_booking['id']), 'attr') ?>"><bdi dir="ltr"><?= esc(formatDate($next_booking['appointment_date']) . ' · ' . formatTime($next_booking['appointment_time'])) ?></bdi></a>
            </p>
        <?php endif ?>
    </section>
<?php elseif (!empty($amending_schedule)): ?>
    <input type="hidden" name="amendment_key" value="<?= esc($amendment_key, 'attr') ?>">
    <input type="hidden" name="amendment_revision" value="<?= esc($amendment_revision, 'attr') ?>">
    <input type="hidden" name="appointment_type" value="<?= esc($original_appointment['appointment_type'], 'attr') ?>">
    <section class="form-section">
        <p><?= esc(lang('DoctorSchedulingOutcome.originalSchedule')) ?> <bdi><?= esc($original_appointment['appointment_date'] . ' ' . substr($original_appointment['appointment_time'], 0, 5)) ?></bdi></p>
        <div class="form-field">
            <label for="amendment-reason"><?= esc(lang('DoctorSchedulingOutcome.amendmentReason')) ?></label>
            <textarea id="amendment-reason" name="amendment_reason" required maxlength="500" rows="3"<?= isset($errors['amendment_reason']) ? ' aria-invalid="true"' : '' ?>><?= esc($edit_retry['draft']['amendment_reason'] ?? '') ?></textarea>
        </div>
    </section>
<?php elseif ($editing): ?>
    <input type="hidden" name="record_revision" value="<?= esc($record_revision ?? '', 'attr') ?>">
<?php endif ?>
<?php $fullBookingPage = true; include APPPATH.'Views/appointment/partials/studio_booking_fields.php'; ?>
<footer class="form-actions"><a class="button secondary" href="<?= esc($back,'attr') ?>" data-form-cancel><?= esc(lang('Studio.cancel')) ?></a><?php if (!$needsSetup): ?><button class="button primary" type="submit"><?= esc(lang($amending_schedule ? 'DoctorSchedulingOutcome.amendSchedule' : ($editing ? 'UI.appointmentUpdate' : 'Studio.book'))) ?></button><?php endif ?></footer></form>
<?php if ($bookingIntake && !$needsSetup): ?>
    <?= view('patient/partials/studio_intake_dialog', ['studioIcon'=>$studioIcon, 'fromBooking'=>true]) ?>
<?php endif ?>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if ($errors): ?><script src="<?= base_url('assets/js/studio-appointment-edit.js') ?>?v=<?= esc(asset_version('assets/js/studio-appointment-edit.js')) ?>" defer></script><?php endif ?>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script>
<?php if (empty($amending_schedule)): ?><script src="<?= base_url('assets/js/studio-booking.js') ?>?v=<?= esc(asset_version('assets/js/studio-booking.js')) ?>" defer></script><?php endif ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
