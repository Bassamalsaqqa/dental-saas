<?php
$controlId = ($prefix ?? '').'treating_user_id';
$booked = $visit['provider_user_id'] ?? '';
$correcting = isset($existing);
$current = (int) ($existing['treating_user_id'] ?? 0);
$default = $booked ?: (count($doctors) === 1 ? reset($doctors)['user_id'] : '');
$selected = !empty($freshCopy) ? $default : ($recoveredTreatingUserId ?? old('treating_user_id', $correcting ? $current : $default));
if ($correcting && $current && !in_array($current, array_map('intval', array_column($doctors, 'user_id')), true)) {
    $doctors[] = ['user_id'=>$current, 'name'=>$existing['treating_name_snapshot'] ?: '#'.$current];
}
if (isset($visit['schedule_revision']) && ((int) old('source_provider_user_id', $booked) !== (int) $booked
    || (int) old('source_schedule_revision', $visit['schedule_revision']) !== (int) $visit['schedule_revision'])) {
    $selected = $booked;
}
$names = array_count_values(array_column($doctors, 'name'));
?>
<?php if ($correcting && !empty($locked)): ?>
<p><?= esc(lang('DoctorScheduleSettings.treating')) ?> · <?= esc($existing['treating_name_snapshot'] ?? '—') ?></p>
<?php return; endif ?>
<?php if ($correcting): ?>
<input type="hidden" name="original_treating_user_id" value="<?= $current ?>">
<?php endif ?>
<?php if (!$doctors && !$correcting): ?><p role="status"><?= esc(lang('DoctorScheduling.setupDoctor')) ?></p><?php endif ?>
<?php if (isset($visit['schedule_revision'])): ?>
<input type="hidden" name="source_provider_user_id" value="<?= (int) ($visit['provider_user_id'] ?? 0) ?>">
<input type="hidden" name="source_schedule_revision" value="<?= (int) $visit['schedule_revision'] ?>">
<?php endif ?>
<div class="form-field">
    <label for="<?= esc($controlId, 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.treating')) ?></label>
    <select name="treating_user_id" id="<?= esc($controlId, 'attr') ?>" <?= (!$correcting || $current) ? 'required' : '' ?>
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
