<?php
$controlId = ($prefix ?? '').'treating_user_id';
$booked = $visit['provider_user_id'] ?? '';
$correcting = isset($existing);
$current = (int) ($existing['treating_user_id'] ?? 0);
$eligible = array_map('intval', array_column($doctors, 'user_id'));
$default = in_array((int) $booked, $eligible, true) ? $booked : (count($eligible) === 1 ? $eligible[0] : '');
$selected = !empty($freshCopy) ? $default : ($recoveredTreatingUserId ?? old('treating_user_id', $correcting ? $current : $default));
if ($correcting && $current && !in_array($current, $eligible, true)) {
    $doctors[] = ['user_id'=>$current, 'name'=>$existing['treating_name_snapshot'] ?: '#'.$current];
}
if (isset($visit['schedule_revision']) && ((int) old('source_provider_user_id', $booked) !== (int) $booked
    || (int) old('source_schedule_revision', $visit['schedule_revision']) !== (int) $visit['schedule_revision'])) {
    $selected = $default;
}
$names = array_count_values(array_column($doctors, 'name'));
?>
<?php if ($correcting && isset($existing['patient_id'])): ?>
<input type="hidden" name="original_patient_id" value="<?= (int) $existing['patient_id'] ?>">
<?php endif ?>
<?php if ($correcting && !empty($locked)): ?>
<p><?= esc(lang('DoctorScheduleSettings.treating')) ?> · <?= esc($existing['treating_name_snapshot'] ?? '—') ?></p>
<?php return; endif ?>
<?php if ($correcting): ?>
<input type="hidden" name="original_treating_user_id" value="<?= $current ?>">
<?php endif ?>
<?php if (isset($visit['schedule_revision'])): ?>
<input type="hidden" name="source_provider_user_id" value="<?= (int) ($visit['provider_user_id'] ?? 0) ?>">
<input type="hidden" name="source_schedule_revision" value="<?= (int) $visit['schedule_revision'] ?>">
<?php endif ?>
<?php if (!$doctors && !$correcting):
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
    $canAddDoctor = empty($rosterUnavailable) && (int) session('active_clinic_id') > 0 && !session('global_mode')
        && !session('is_impersonating') && !session('impersonated_clinic_id') && $v4Can('users', 'create');
    $modalErrors = !empty($reviewModalDraft) ? session('errors') : null;
?>
<section class="form-section" role="status">
    <header>
        <?php if (!empty($rosterUnavailable)): ?>
            <h2><?= esc(lang('DoctorScheduling.doctorListUnavailable')) ?></h2>
        <?php else: ?>
        <h2><?= esc(lang('DoctorScheduling.treatingDoctorNeeded')) ?></h2>
        <?php if (!empty($setupPatient['id']) && empty($reviewDoctorDraft)): ?>
            <p><?= esc(lang('UI.currentPatient')) ?> · <bdi><?= esc(trim(($setupPatient['first_name'] ?? '').' '.($setupPatient['last_name'] ?? '')) ?: '#'.(int) $setupPatient['id']) ?></bdi></p>
        <?php endif ?>
        <?php if (!$canAddDoctor): ?><p><?= esc(lang('DoctorScheduling.askForDoctor')) ?></p><?php endif ?>
        <?php endif ?>
        <p><?= esc(lang(!empty($reviewDoctorDraft) ? 'DoctorScheduling.keepClinicalDraft' : 'DoctorScheduling.refreshAfterDoctor')) ?></p>
    </header>
    <?php if ($canAddDoctor): ?>
        <a class="button primary" href="<?= esc(base_url('users/create?from=doctors'), 'attr') ?>" target="_blank" rel="noopener noreferrer">
            <?= esc(lang('DoctorScheduleSettings.addDoctor')) ?>
            <span class="sr-only"><?= esc(lang('Studio.opensNewTab')) ?></span>
        </a>
    <?php endif ?>
</section>
<?php if (is_array($modalErrors) && $modalErrors): ?>
    <section class="form-notice form-notice--error" role="alert">
        <h2><?= esc(lang('Studio.checkFields')) ?></h2>
        <ul><?php foreach ($modalErrors as $message): ?><li><?= esc($message) ?></li><?php endforeach ?></ul>
    </section>
<?php endif ?>
<?php return; endif ?>
<?php $doctorRequired = !$correcting || $current; ?>
<div class="form-field">
    <label for="<?= esc($controlId, 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.treating')) ?><?php if ($doctorRequired): ?> <span aria-hidden="true">*</span><?php endif ?></label>
    <select name="treating_user_id" id="<?= esc($controlId, 'attr') ?>" <?= $doctorRequired ? 'required' : '' ?>
        data-studio-local-picker data-placeholder="<?= esc(lang('DoctorScheduleSettings.findDoctor'), 'attr') ?>"
        data-clear-label="<?= esc(lang('DoctorScheduling.clearDoctor'), 'attr') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>">
        <option value=""><?= esc(lang('DoctorScheduleSettings.findDoctor')) ?></option>
        <?php foreach ($doctors as $doctor): ?>
            <option value="<?= (int) $doctor['user_id'] ?>" <?= (int) $selected === (int) $doctor['user_id'] ? 'selected' : '' ?>>
                <?= esc($doctor['name']) ?><?= $names[$doctor['name']] > 1 ? ' #'.(int) $doctor['user_id'] : '' ?>
            </option>
        <?php endforeach ?>
    </select>
</div>
