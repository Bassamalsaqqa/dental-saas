<?php $action = site_url('users/'.(int) $person->id.'/doctor'); ?>
<form class="studio-form form-section" method="post" action="<?= esc($action, 'attr') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="doctor_action" value="details">
    <div class="staff-identity-grid">
        <?php foreach (['first_name'=>'firstName','last_name'=>'lastName','phone'=>'phone'] as $field=>$label): ?>
            <div class="form-field">
                <label for="doctor-<?= $field ?>"><?= esc(lang('UserRole.'.$label)) ?></label>
                <input id="doctor-<?= $field ?>" name="<?= $field ?>" value="<?= esc(old($field, $person->$field ?? ''), 'attr') ?>"
                    <?= $field === 'phone' ? 'type="tel" dir="ltr" maxlength="20"' : 'required minlength="2" maxlength="50"' ?>>
            </div>
        <?php endforeach ?>
    </div>
    <button class="button primary" type="submit"><?= esc(lang('DoctorScheduleSettings.saveDetails')) ?></button>
</form>
<?php if ($manageLogin): ?>
    <?php $intent = !$person->email ? 'grant' : ($person->active ? 'disable' : 'resume'); ?>
    <form class="studio-form form-section" method="post" action="<?= esc($action, 'attr') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="doctor_action" value="<?= $intent ?>">
        <?php if ($intent === 'grant'): ?>
            <h2><?= esc(lang('DoctorScheduleSettings.withLogin')) ?></h2>
            <?= view('users/partials/doctor_credentials', ['optional'=>false]) ?>
        <?php endif ?>
        <button class="button secondary" type="submit"><?= esc(lang('DoctorScheduleSettings.'.$intent)) ?></button>
    </form>
<?php endif ?>
