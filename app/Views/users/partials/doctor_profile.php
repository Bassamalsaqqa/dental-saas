<?php
$action = site_url('users/'.(int) $person->id.'/doctor');
$errors = is_array(session('errors')) ? session('errors') : [];
$failure = session('error');
if ($failure): ?>
    <section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus>
        <p><?= esc(strip_tags((string) $failure)) ?></p>
    </section>
<?php elseif ($errors): ?>
    <section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus>
        <h2><?= esc(lang('Studio.checkFields')) ?></h2>
        <ul><?php foreach ($errors as $field=>$message): ?>
            <li><a href="#doctor-<?= esc($field, 'attr') ?>" id="doctor-error-<?= esc($field, 'attr') ?>"><?= esc($message) ?></a></li>
        <?php endforeach ?></ul>
    </section>
<?php endif ?>
<form class="studio-form form-section" method="post" action="<?= esc($action, 'attr') ?>">
    <?= csrf_field() ?>
    <?= view('components/studio_context') ?>
    <input type="hidden" name="doctor_action" value="details">
    <input type="hidden" name="record_revision" value="<?= esc($person->contact_revision ?? '', 'attr') ?>">
    <div class="staff-identity-grid">
        <?php foreach (['first_name'=>'firstName','last_name'=>'lastName','phone'=>'phone'] as $field=>$label): ?>
            <div class="form-field">
                <label for="doctor-<?= $field ?>"><?= esc(lang('UserRole.'.$label)) ?></label>
                <input id="doctor-<?= $field ?>" name="<?= $field ?>"
                    <?= isset($errors[$field]) ? 'aria-invalid="true" aria-describedby="doctor-error-'.$field.'"' : '' ?>
                    value="<?= esc(old($field, $person->$field ?? '', false), 'attr') ?>"
                    <?= $field === 'phone' ? 'type="tel" dir="ltr" maxlength="20"' : 'required minlength="2" maxlength="50"' ?>>
            </div>
        <?php endforeach ?>
    </div>
    <button class="button primary" type="submit"><?= esc(lang('DoctorScheduleSettings.saveDetails')) ?></button>
</form>
<?php if ($manageLogin): ?>
    <?php $intent = !$person->email ? 'grant' : ($person->active ? 'disable' : 'resume'); ?>
    <?php if ($intent === 'grant'): ?>
        <details class="form-section staff-account-info" <?= !empty($grantRetry) ? 'open' : '' ?>>
            <summary><?= esc(lang('DoctorScheduleSettings.withLogin')) ?></summary>
    <?php endif ?>
    <form class="studio-form <?= $intent === 'grant' ? '' : 'form-section' ?>" method="post" action="<?= esc($action, 'attr') ?>">
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <input type="hidden" name="doctor_action" value="<?= $intent ?>">
        <?php if ($intent !== 'disable' || !empty($person->additional_roles)): ?>
            <input type="hidden" name="record_revision" value="<?= esc($person->activation_revision ?? '', 'attr') ?>">
            <p><?= esc(lang('UserRole.currentRole')) ?> · <bdi><?= esc($loginRole) ?></bdi><?= $duties ? ' · '.esc($duties) : '' ?></p>
        <?php endif ?>
        <?php if ($intent === 'resume' && !empty($person->additional_roles)): ?>
            <fieldset>
                <legend><?= esc(lang('UserRole.reviewPausedDuties')) ?></legend>
                <ul>
                    <?php foreach ($person->additional_roles as $id): ?>
                        <li><bdi><?= esc($roleNames[$id] ?? lang('Finance.unknown')) ?></bdi> <bdi dir="ltr">#<?= (int)$id ?></bdi></li>
                    <?php endforeach ?>
                </ul>
                <label><input type="checkbox" name="clear_paused_duties" value="1" required> <?= esc(lang('UserRole.resumePrimaryOnly')) ?></label>
            </fieldset>
        <?php endif ?>
        <?php if ($intent === 'disable' && !empty($person->additional_roles)): ?>
            <p><?= esc(lang('UserRole.disableExtras')) ?></p>
        <?php endif ?>
        <?php if ($intent === 'grant'): ?>
            <?= view('users/partials/doctor_credentials', ['optional'=>false, 'doctorRetry'=>['errors'=>$errors]]) ?>
        <?php endif ?>
        <button class="button secondary" type="submit"><?= esc(lang('DoctorScheduleSettings.'.$intent)) ?></button>
    </form>
    <?php if ($intent === 'grant'): ?></details><?php endif ?>
<?php endif ?>
