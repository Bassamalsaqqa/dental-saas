<?php if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) { include APPPATH . 'Views/layouts/partials/view_permissions.php'; } elseif (!is_callable($v4Can ?? null)) { $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action); } if($studioCanCreatePatient??$v4Can('patients','create')): $canReadPatient = $v4Can('patients','view'); ?>
<dialog id="patient-intake-dialog"<?= !empty($fromBooking) ? ' data-booking-only' : '' ?> class="studio-create-dialog" aria-labelledby="patient-intake-title" data-patient-intake-dialog data-studio-create-dialog data-create-kind="patient" data-return-context="<?= esc($intakeReturn??'patients','attr') ?>" data-pending="<?= esc(lang('Studio.submittingForm'),'attr') ?>" data-uncertain="<?= esc(lang($canReadPatient ? 'Studio.createUnconfirmed' : 'Studio.askToReconcile'),'attr') ?>" data-failed="<?= esc(lang('Studio.checkFields'),'attr') ?>" data-denied="<?= esc(lang('Studio.patientIntakeDenied'),'attr') ?>" data-record-base="<?= base_url('patient/') ?>" data-book-base="<?= base_url('appointment/create') ?>">
<header>
    <div data-intake-instructions>
        <h2 id="patient-intake-title"><?= esc(lang('UI.patientNewPatient')) ?></h2>
        <p data-intake-context><?= $canReadPatient ? esc(lang('Studio.patientIntakeContext')) : '' ?></p>
        <p data-booking-context hidden><?= $canReadPatient ? esc(lang('Studio.bookingPatientIntake')) : '' ?></p>
    </div>
    <h2 id="intake-success-title" hidden><?= esc(lang('Studio.patientCreatedInPlace')) ?></h2>
    <button type="button" class="icon-button" data-intake-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button>
</header>
<form id="patient-intake-form" method="post" action="<?= base_url('patient/store') ?>" class="studio-form" data-patient-create-form autocomplete="off">
<?= csrf_field() ?><input type="hidden" name="return_to" value="<?= esc($intakeReturn??'patients','attr') ?>">
<div class="studio-create-dialog-body"><div id="intake-feedback" data-create-feedback class="form-notice form-notice--error" role="alert" tabindex="-1" hidden><p></p><ul></ul><a class="button secondary" data-create-reconcile href="<?= esc(base_url($canReadPatient ? 'patients' : 'dashboard'),'attr') ?>" hidden><?= esc(lang($canReadPatient ? 'Studio.registry' : 'Studio.backToToday')) ?></a></div>
<?= view('patient/partials/studio_create_fields',['studioFormErrors'=>[],'studioEditing'=>false,'studioPatient'=>[], 'ignoreOldInput'=>true]) ?>
</div><footer><a class="button secondary" href="<?= workflow_context_url('patient/create',$intakeReturn??'patients') ?>"><?= esc(lang('UI.openFullPage')) ?></a><div><button type="button" class="button secondary" data-intake-close><?= esc(lang('Studio.cancel')) ?></button>
<?php $offerBooking = empty($fromBooking) && $v4Can('appointments', 'create'); ?>
<?php if ($offerBooking): ?>
    <button type="submit" class="button primary" name="post_submit_action" value="save_and_book"><?= esc(lang('UI.patientSaveAndBookAppointment')) ?></button>
<?php endif ?>
    <button type="submit" class="button <?= $offerBooking ? 'secondary' : 'primary' ?>" name="post_submit_action" value="save_only" data-patient-label="<?= esc(lang('Studio.savePatient'), 'attr') ?>"><?= esc(lang($offerBooking ? 'Studio.saveOnly' : 'Studio.savePatient')) ?></button>
</div></footer>
</form>
<section id="intake-discard" data-create-discard class="studio-create-discard" hidden aria-labelledby="intake-discard-title"><h3 id="intake-discard-title"><?= esc(lang('Studio.discardTitle')) ?></h3><p><?= esc(lang('Studio.discardHelp')) ?></p><div><button type="button" class="button secondary" data-intake-keep><?= esc(lang('Studio.keepEditing')) ?></button><button type="button" class="button destructive" data-intake-discard><?= esc(lang('Studio.discardChanges')) ?></button></div></section>
<section id="intake-success" data-create-success class="studio-create-success" hidden tabindex="-1" aria-labelledby="intake-success-title">
    <p data-intake-saved-name><bdi></bdi> · <bdi dir="ltr"></bdi></p>
    <p data-intake-no-booking hidden><?= esc(lang('Studio.bookingHandoffUnavailable')) ?></p>
    <nav>
        <?php if ($canReadPatient): ?>
            <a class="button primary" data-intake-record><?= esc(lang('UI.patientProfile')) ?></a>
        <?php endif ?>
        <?php if ($v4Can('appointments', 'create')): ?>
            <a class="button secondary" data-intake-book><?= esc(lang('Studio.book')) ?></a>
        <?php endif ?>
        <button class="button secondary" type="button" data-intake-another><?= esc(lang('Studio.registerAnother')) ?></button>
        <button class="button secondary" type="button" data-intake-close><?= esc(lang('Studio.close')) ?></button>
    </nav>
</section>
</dialog>
<?= view('patient/partials/create_form_script') ?>
<script src="<?= base_url('assets/js/studio-create-dialog.js') ?>?v=<?= esc(asset_version('assets/js/studio-create-dialog.js')) ?>" defer></script>
<?php endif ?>
