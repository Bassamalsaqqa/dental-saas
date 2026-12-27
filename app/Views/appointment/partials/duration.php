<?php
$presets = [30, 45, 60, 90, 120, 180];
if ($selectedDuration > 0 && $selectedDuration <= 480 && !in_array($selectedDuration, $presets, true)) {
    $presets[] = $selectedDuration;
    sort($presets, SORT_NUMERIC);
}
?>
<label for="<?= esc($durationId, 'attr') ?>"><?= esc(lang('UI.appointmentDurationRequired')) ?></label>
<input id="<?= esc($durationId, 'attr') ?>" type="number" inputmode="numeric" min="1" max="480" step="1"
       class="context-field-control" name="duration" data-appointment-duration data-unit="<?= esc(lang('UI.patientMinutes'), 'attr') ?>"
       value="<?= $selectedDuration ?>" list="<?= esc($durationId, 'attr') ?>-presets" required
       <?= $durationLocked ? 'disabled' : '' ?><?= $durationInvalid ? ' aria-invalid="true"' : '' ?>>
<datalist id="<?= esc($durationId, 'attr') ?>-presets">
    <?php foreach ($presets as $minutes): ?>
        <option value="<?= $minutes ?>"><?= $minutes ?> <?= esc(lang('UI.patientMinutes')) ?></option>
    <?php endforeach ?>
</datalist>
