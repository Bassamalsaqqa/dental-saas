<?php
$selected = is_scalar($selected) ? (int)$selected : 0;
$checked = is_array($checked) ? array_map('intval', $checked) : [];
$paused = $multipleRoles && !empty($loginPaused);
$available = $multipleRoles && !$paused ? array_filter($choices, static fn($choice)=>$choice['extra']) : [];
$hasExtras = (bool)array_diff_key($available, [$selected=>true]);
$access = $choices[$selected]['access'] ?? [];
$doctor = $choices[$selected]['doctor'] ?? false;
?>
<div class="form-section" data-role-access="<?= esc(json_encode($choices, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'attr') ?>">
    <?php if ($paused): ?>
        <p class="form-help"><?= esc(lang(($saved ?? $checked) ? 'UserRole.pausedPrimary' : 'UserRole.pausedDuties')) ?></p>
    <?php elseif ($multipleRoles): ?>
    <fieldset>
        <legend><?= esc(lang('UserRole.additionalRoles')) ?></legend>
        <p class="form-help" data-extra-help <?= $hasExtras ? '' : 'hidden' ?>><?= esc(lang('UserRole.additionalHelp')) ?></p>
        <p class="form-help" data-extra-empty <?= $hasExtras ? 'hidden' : '' ?>><?= esc(lang(!empty($canCreateRole) ? 'UserRole.noAdditionalRoles' : 'UserRole.askForDuties')) ?></p>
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
        <?php if (!empty($canCreateRole)): ?>
            <a class="button secondary" href="<?= esc(site_url('roles/create'), 'attr') ?>"><?= esc(lang('UserRole.fromPreset')) ?></a>
        <?php endif ?>
        <input type="hidden" name="roles_complete" value="1">
    </fieldset>
    <?php else: ?>
        <p class="form-help"><?= esc(lang('UserRole.primaryOnly')) ?></p>
        <?php if (!empty($canCreateRole)): ?>
            <a class="button secondary" href="<?= esc(site_url('roles/create'), 'attr') ?>"><?= esc(lang('UserRole.fromPreset')) ?></a>
        <?php endif ?>
    <?php endif ?>
    <p class="form-help" data-doctor-limit <?= $doctor ? '' : 'hidden' ?>><?= esc(lang('UserRole.doctorLimit')) ?></p>
    <p class="form-help"><?= esc(lang('UserRole.accessLimits')) ?></p>
    <?php if (!$paused && isset($originalRole, $choices[$originalRole]) && empty($loginPaused)): ?>
        <div role="status" data-role-comparison="<?= (int)$originalRole ?>" data-current-grants="<?= esc(json_encode($currentGrants ?? null, JSON_THROW_ON_ERROR), 'attr') ?>">
            <p hidden><strong><?= esc(lang('UserRole.addedDuty')) ?></strong> <span data-role-added></span></p>
            <p hidden><strong><?= esc(lang('UserRole.removedDuty')) ?></strong> <span data-role-removed></span></p>
        </div>
    <?php endif ?>
    <strong><?= esc(lang('UserRole.effectiveAccess')) ?></strong>
    <p role="status" data-access-summary data-empty="<?= esc(lang('UserRole.noAccess'), 'attr') ?>"><?= esc($access ? implode(' • ', $access) : lang('UserRole.noAccess')) ?></p>
</div>
