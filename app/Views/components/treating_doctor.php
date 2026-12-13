<?php
$controlId = ($prefix ?? '').'treating_user_id';
$booked = $visit['provider_user_id'] ?? '';
$selected = old('treating_user_id', $booked);
if (isset($visit['schedule_revision']) && ((int) old('source_provider_user_id', $booked) !== (int) $booked
    || (int) old('source_schedule_revision', $visit['schedule_revision']) !== (int) $visit['schedule_revision'])) {
    $selected = $booked;
}
$names = array_count_values(array_column($doctors, 'name'));
?>
<?php if (isset($visit['schedule_revision'])): ?>
<input type="hidden" name="source_provider_user_id" value="<?= (int) ($visit['provider_user_id'] ?? 0) ?>">
<input type="hidden" name="source_schedule_revision" value="<?= (int) $visit['schedule_revision'] ?>">
<?php endif ?>
<div class="form-field">
    <label for="<?= esc($controlId, 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.treating')) ?></label>
    <select name="treating_user_id" id="<?= esc($controlId, 'attr') ?>" <?= !empty($visit['provider_user_id']) ? 'required' : '' ?>
        data-studio-local-picker data-placeholder="<?= esc(lang('DoctorScheduleSettings.findDoctor'), 'attr') ?>"
        data-clear-label="<?= esc(lang('DoctorScheduling.clearDoctor'), 'attr') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>">
        <option value=""><?= esc(lang('DoctorScheduleSettings.findDoctor')) ?></option>
        <?php foreach ($doctors as $doctor): ?>
            <option value="<?= (int) $doctor['user_id'] ?>" <?= (int) $selected === $doctor['user_id'] ? 'selected' : '' ?>>
                <?= esc($doctor['name']) ?><?= $names[$doctor['name']] > 1 ? ' #'.(int) $doctor['user_id'] : '' ?>
            </option>
        <?php endforeach ?>
    </select>
</div>
