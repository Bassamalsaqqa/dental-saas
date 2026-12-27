<?php
$selected = is_scalar($selected) ? (int)$selected : 0;
$checked = is_array($checked) ? array_map('intval', $checked) : [];
$available = $multipleRoles ? array_filter($choices, static fn($choice)=>$choice['extra']) : [];
$access = $choices[$selected]['access'] ?? [];
$doctor = $choices[$selected]['doctor'] ?? false;
?>
<div class="form-section" data-role-access="<?= esc(json_encode($choices, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'attr') ?>">
    <?php if ($multipleRoles): ?>
    <fieldset>
        <legend><?= esc(lang('UserRole.additionalRoles')) ?></legend>
        <p class="form-help"><?= esc(lang('UserRole.additionalHelp')) ?></p>
        <?php if (array_diff($saved ?? $checked, array_keys($available))): ?>
            <p class="form-help"><?= esc(lang('UserRole.hiddenExtras')) ?></p>
        <?php endif ?>
        <?php foreach ($available as $id=>$choice):
            $chosen = $id !== $selected && in_array($id, $checked, true);
            if ($chosen && isset($choices[$selected])) $access += $choice[$doctor ? 'forDoctor' : 'forStaff'];
        ?>
            <label class="button secondary" <?= $id === $selected ? 'hidden' : '' ?>>
                <input type="checkbox" name="additional_roles[]" value="<?= (int)$id ?>" <?= $chosen?'checked':'' ?> <?= $id === $selected?'disabled':'' ?>>
                <bdi><?= esc($names[$id]) ?></bdi>
            </label>
        <?php endforeach ?>
        <?php if (!$available): ?><p><?= esc(lang('UserRole.noAdditionalRoles')) ?></p><?php endif ?>
        <?php if (!empty($canCreateRole)): ?>
            <a class="button secondary" href="<?= esc(site_url('roles/create'), 'attr') ?>"><?= esc(lang('UserRole.fromPreset')) ?></a>
        <?php endif ?>
        <input type="hidden" name="roles_complete" value="1">
    </fieldset>
    <?php endif ?>
    <p class="form-help" data-doctor-limit <?= $doctor ? '' : 'hidden' ?>><?= esc(lang('UserRole.doctorLimit')) ?></p>
    <p class="form-help"><?= esc(lang('UserRole.accessLimits')) ?></p>
    <strong><?= esc(lang('UserRole.effectiveAccess')) ?></strong>
    <p role="status" data-access-summary data-empty="<?= esc(lang('UserRole.noAccess'), 'attr') ?>"><?= esc($access ? implode(' • ', $access) : lang('UserRole.noAccess')) ?></p>
</div>
