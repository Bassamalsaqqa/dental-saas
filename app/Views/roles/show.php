<?php
helper('asset');
$platform = session('global_mode') === true;
$system = !empty($role['is_system']);
$scope = $system ? 'roleSystemScope' : ($role['clinic_id'] === null ? 'rolePlatformScope' : 'roleClinicScope');
?>
<?= $this->extend($platform ? 'layouts/studio_control_plane' : 'layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-management.css') ?>?v=<?= esc(asset_version('assets/css/studio-management.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="management-workspace role-reader">
    <header class="page-title-row">
        <div>
            <h1><bdi><?= esc($roleLabel ?? $role['name']) ?></bdi></h1>
            <p><?php if ($platform && !$system): ?><bdi dir="ltr"><?= esc($role['slug']) ?></bdi> · <?php endif ?><?= esc(lang('Studio.'.$scope)) ?> ·
                <?= esc(lang(empty($role['is_active']) ? 'UserRole.inactive' : 'UserRole.active')) ?>
                <?php if (\App\Services\ProviderDirectoryService::isDoctorRole($role['slug'], (int)($role['is_doctor'] ?? 0))): ?> · <?= esc(lang('UserRole.doctorBooking')) ?><?php elseif (!empty($role['is_medical'])): ?> · <?= esc(lang('UserRole.medical')) ?><?php endif ?>
            </p>
            <?php if (!empty($role['description'])): ?><p><bdi><?= esc($role['description']) ?></bdi></p><?php endif ?>
        </div>
        <div class="management-actions">
            <a class="button secondary" href="<?= esc(base_url($return_to), 'attr') ?>"><?= esc(lang('UserRole.backToRoles')) ?></a>
            <?php if ($canEdit && $grants !== null): ?>
                <a class="button primary" href="<?= esc(workflow_context_url($rolesRoute.'/'.(int) $role['id'].'/edit', $return_to), 'attr') ?>">
                    <?= esc(lang('Studio.editRole')) ?>
                </a>
            <?php endif ?>
        </div>
    </header>
    <section class="role-reader-grants" aria-labelledby="saved-grants">
        <h2 id="saved-grants"><?= esc(lang('UserRole.roleSavedGrants')) ?></h2>
        <?php if ($platform && $role['slug'] === 'super_admin'): ?>
            <p><?= esc(lang('UserRole.rolePlatformAccess')) ?></p>
        <?php endif ?>
        <?php if ($grants === null): ?>
            <p role="alert"><?= esc(lang('UserRole.roleUnreadableGrants')) ?></p>
        <?php elseif (!$grants): ?>
            <p><?= esc(lang('UserRole.roleNoGrants')) ?></p>
        <?php else: ?>
            <dl>
                <?php foreach ($grants as $module => $items): ?>
                    <div>
                        <dt><bdi><?= esc($categories[$module] ?? ucwords(str_replace('_', ' ', $module))) ?></bdi></dt>
                        <dd>
                            <?php foreach ($items as $i => $permission): ?>
                                <?= $i > 0 ? ' · ' : '' ?><bdi><?= esc($actionLabels[$permission['action']] ?? $permission['name']) ?></bdi>
                            <?php endforeach ?>
                        </dd>
                    </div>
                <?php endforeach ?>
            </dl>
        <?php endif ?>
    </section>
</div>
<?= $this->endSection() ?>
