<?php if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) { include APPPATH . 'Views/layouts/partials/view_permissions.php'; } elseif (!is_callable($v4Can ?? null)) { $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action); } if($studioCanCreateAppointment??$v4Can('appointments','create')): $canReadBooking = $v4Can('appointments', 'view'); $validIsoDate=static fn($v):bool=>is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)===1&&($dt=\DateTimeImmutable::createFromFormat('!Y-m-d',$v))!==false&&$dt->format('Y-m-d')===$v;$fallbackToday=$validIsoDate($clinic_today??null)?$clinic_today:date('Y-m-d');$dialogDefaultDate=$validIsoDate($selected_date??null)?$selected_date:$fallbackToday;$bookingReturn=$bookingReturnTo??((uri_string()==='appointment/calendar'?'appointment/calendar':'appointments').'?date='.$dialogDefaultDate); ?>
<dialog id="booking-create-dialog" class="studio-create-dialog" aria-labelledby="booking-create-title" data-studio-create-dialog data-create-kind="appointment" data-return-context="<?= esc($bookingReturn,'attr') ?>" data-uncertain="<?= esc(lang($canReadBooking ? 'Studio.bookingUnconfirmed' : 'Studio.askToReconcile'),'attr') ?>" data-failed="<?= esc(lang('Studio.checkFields'),'attr') ?>" data-denied="<?= esc(lang('Studio.requestDenied'),'attr') ?>" data-record-base="<?= base_url('appointment/') ?>">
<header><div><h2 id="booking-create-title"><?= esc(lang('UI.appointmentNew')) ?></h2></div><button type="button" class="icon-button" data-intake-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header>
<form method="post" class="studio-form" action="<?= base_url('appointment/store') ?>"><?= csrf_field() ?>
<?= view('components/studio_context') ?><input type="hidden" name="return_to" value="<?= esc($bookingReturn,'attr') ?>"><div class="studio-create-dialog-body"><div class="form-notice form-notice--error" role="alert" tabindex="-1" data-create-feedback hidden><p></p><ul></ul>
<button type="button" class="button secondary" data-refresh-booking hidden><?= esc(lang('Studio.checkOtherTimes')) ?></button>
<?php if ($canReadBooking): ?>
<a class="button secondary" data-create-reconcile data-reconcile-base="<?= esc(base_url('appointments'),'attr') ?>" href="<?= esc(base_url('appointments').'?date='.rawurlencode($dialogDefaultDate),'attr') ?>" hidden><?= esc(lang('Studio.schedule')) ?></a>
<?php else: ?>
<a class="button secondary" data-create-reconcile data-no-directory href="<?= esc(base_url('dashboard'),'attr') ?>" hidden><?= esc(lang('Studio.backToToday')) ?></a>
<?php endif ?></div>
<?php $bookingIntake = empty($selected_patient) && empty($examination_id) && empty($clinical_procedure_id);
$errors = [];
$editing=false; $appointment=[]; $requested_date=$dialogDefaultDate; include APPPATH.'Views/appointment/partials/studio_booking_fields.php'; ?>
</div><footer><a class="button secondary" href="<?= esc(workflow_context_url('appointment/create?date='.rawurlencode($dialogDefaultDate), $bookingReturn),'attr') ?>"><?= esc(lang('UI.openFullPage')) ?></a>
<button type="button" class="button secondary" hidden data-expand-booking="<?= esc(lang('Studio.expandBooking'), 'attr') ?>" data-compact="<?= esc(lang('Studio.compactBooking'), 'attr') ?>"><?= esc(lang('Studio.expandBooking')) ?></button>
<div><button type="button" class="button secondary" data-intake-close><?= esc(lang('Studio.cancel')) ?></button><?php if (!$needsSetup): ?><button class="button primary" type="submit"><?= esc(lang('Studio.book')) ?></button><?php endif ?></div></footer></form>
<section class="studio-create-success" data-booking-recheck hidden>
    <p id="booking-access-changed"><?= esc(lang('Studio.commandForbidden')) ?></p>
    <button type="button" class="button primary" aria-describedby="booking-access-changed"><?= esc(lang('Studio.reloadPage')) ?></button>
</section>
<section class="studio-create-discard" data-create-discard hidden aria-labelledby="booking-discard-title"><h3 id="booking-discard-title"><?= esc(lang('Studio.discardTitle')) ?></h3><p><?= esc(lang('Studio.discardHelp')) ?></p><div><button class="button secondary" type="button" data-intake-keep><?= esc(lang('Studio.keepEditing')) ?></button><button class="button destructive" type="button" data-intake-discard><?= esc(lang('Studio.discardChanges')) ?></button></div></section>
<section class="studio-create-success" data-create-success hidden tabindex="-1" aria-labelledby="booking-created-title">
    <h3 id="booking-created-title"><?= esc(lang('Studio.bookingCreatedInPlace')) ?></h3>
    <p data-intake-saved-name></p>
    <nav>
        <?php if ($canReadBooking): ?>
            <a class="button primary" data-intake-record data-arrival="<?= esc(lang($queueReady ? 'Studio.viewArrival' : 'Studio.viewVisit'), 'attr') ?>"><?= esc(lang('UI.appointmentDetails')) ?></a>
            <a class="button secondary" data-intake-schedule><?= esc(lang('Studio.schedule')) ?></a>
        <?php endif ?>
        <button class="button secondary" type="button" data-intake-another data-arrival="<?= esc(lang('Studio.nextArrival'), 'attr') ?>"><?= esc(lang('Studio.bookAnother')) ?></button>
        <button class="button secondary" type="button" data-intake-close><?= esc(lang('Studio.close')) ?></button>
    </nav>
</section>
</dialog>
<div class="form-notice care-create-refresh" id="booking-created-refresh" role="status" hidden><p><?= esc(lang('Studio.refreshDayboardHelp')) ?></p><a class="button secondary" href="<?= esc(current_url(true)->__toString(),'attr') ?>"><?= esc(lang('Studio.refreshSchedule')) ?></a></div>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-booking.js') ?>?v=<?= esc(asset_version('assets/js/studio-booking.js')) ?>" defer></script>
<?php if (empty($hasPatientIntake)): ?>
<?php if ($bookingIntake && !$needsSetup): ?>
    <?= view('patient/partials/studio_intake_dialog', ['studioIcon'=>$studioIcon, 'fromBooking'=>true]) ?>
<?php else: ?>
<script src="<?= base_url('assets/js/studio-create-dialog.js') ?>?v=<?= esc(asset_version('assets/js/studio-create-dialog.js')) ?>" defer></script>
<?php endif ?>
<?php endif ?>
<?php endif ?>
