<?php
include APPPATH.'Views/layouts/partials/view_permissions.php';
helper('asset');
$global_mode = session('global_mode') === true;
$roleLayout = $global_mode ? 'layouts/studio_control_plane' : 'layouts/studio';
$rolesRoute = $rolesRoute ?? ($global_mode ? 'controlplane/roles' : 'roles');
$create = $v4Can('users', 'create') && $v4Can('users', 'roles');
$edit = $v4Can('users', 'edit');
$delete = $v4Can('users', 'delete');
$filters = array_filter($filters ?? [], static fn($value) => $value !== '');
$page = $page ?? 1;
$directoryPath = static function (int $number, ?int $id = null) use ($rolesRoute, $filters): string {
    $params = $filters;
    if ($number > 1) $params['page'] = $number;
    if ($id) $params['record'] = $id;
    return $rolesRoute . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
};
$createUrl = workflow_context_url($rolesRoute.'/create', $directoryPath($page));
$reopen = $create && old('source_modal') === 'studio_role_create';
?>
<?= $this->extend($roleLayout) ?>
<?= $this->section('content') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-management.css') ?>?v=<?= esc(asset_version('assets/css/studio-management.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>">
<div class="management-workspace">
<header class="page-title-row">
<div>
<h1>
<?= esc(lang('UI.menuRoleManagement')) ?>
</h1>
</div>
<div class="management-actions">
<?php if($global_mode&&$v4Can('settings','edit')): ?>
<a class="button secondary" href="<?= base_url('rbac/setup') ?>">
<?= esc(lang('Studio.platformRbacStatus')) ?>
</a>
<?php endif; ?>
<?php if($create): ?>
<a class="button primary" data-native-create="role-create-dialog" href="<?= esc($createUrl, 'attr') ?>">
<?= esc(lang('UserRole.createRole')) ?>
</a>
<?php endif; ?>
</div>
</header>
<?php if (!$reopen && session('error')): ?>
    <div class="form-notice form-notice--error" role="alert"><?= esc(strip_tags((string) session('error'))) ?></div>
<?php endif ?>
<section class="staff-directory">
    <form class="staff-filters role-filters" role="search" method="get" action="<?= base_url($rolesRoute) ?>">
        <div class="form-field">
            <label for="roles-search"><?= esc(lang('Studio.roleDirectorySearch')) ?></label>
            <input id="roles-search" dir="auto" type="search" name="search" autocomplete="off" value="<?= esc($filters['search'] ?? '', 'attr') ?>">
        </div>
        <div class="form-field">
            <label for="roles-status"><?= esc(lang('UserRole.status')) ?></label>
            <select id="roles-status" name="status">
                <option value=""><?= esc(lang('Studio.all')) ?></option>
                <?php foreach (['active', 'inactive'] as $state): ?>
                    <option value="<?= $state ?>" <?= ($filters['status'] ?? '') === $state ? 'selected' : '' ?>><?= esc(lang('UserRole.'.$state)) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="management-actions">
            <button type="submit" class="button primary"><?= esc(lang('Studio.filter')) ?></button>
            <?php if ($filters): ?>
                <a class="button secondary" href="<?= base_url($rolesRoute) ?>"><?= esc(lang('Studio.reset')) ?></a>
            <?php endif ?>
        </div>
    </form>
<div class="staff-grid-wrap">
<table class="studio-grid staff-table role-directory" data-stack-records data-grid-widths="29,14,10,17,14,16">
    <thead><tr>
        <?php foreach (['UserRole.role','Studio.roleScope','UserRole.users','UserRole.permissions','UserRole.status','Studio.actions'] as $label): ?>
            <th scope="col"><?= esc(lang($label)) ?></th>
        <?php endforeach ?>
    </tr></thead>
    <tbody class="staff-rows">
    <?php foreach ($roles as $role):
        $id = (int) $role['id'];
        $platformRole = $role['clinic_id'] === null;
        $systemRole = (int) ($role['is_system'] ?? 0) === 1;
        $active = (int) ($role['is_active'] ?? 0) === 1;
        $owned = $global_mode ? $platformRole : !$platformRole && (int) $role['clinic_id'] === (int) session('active_clinic_id');
        $mutable = $owned && $role['slug'] !== 'super_admin';
        $returnPath = $directoryPath($page, $id);
        $showUrl = workflow_context_url($rolesRoute.'/'.$id, $returnPath);
        $editUrl = $mutable && $edit ? workflow_context_url($rolesRoute.'/'.$id.'/edit', $returnPath) : null;
        $canToggle = $global_mode && $editUrl && isset($role['revision']);
        $canDelete = $mutable && $delete && isset($role['revision']) && !$systemRole && !empty($role['can_delete']);
        $scope = $systemRole ? 'roleSystemScope' : ($platformRole ? 'rolePlatformScope' : 'roleClinicScope');
        $label = isset($roleLabels) ? $roleLabels->name($role) : $role['name'];
        $identity = $label . ' · ' . $role['slug'];
        $toggle = lang('UserRole.' . ($active ? 'deactivate' : 'activate'));
        $menuId = 'role-menu-' . $id;
    ?>
        <tr class="staff-row">
            <td class="staff-person">
                <a class="staff-primary" href="<?= esc($showUrl, 'attr') ?>" aria-label="<?= esc($label, 'attr') ?>" <?= !$reopen && ($record ?? 0) === $id ? 'autofocus' : '' ?>>
                    <bdi><?= esc(isset($roleLabels) ? $roleLabels->name($role, scopeVisible: true) : $role['name']) ?></bdi>
                </a>
                <?php if ($global_mode && !$systemRole && $role['slug'] !== $role['name']): ?>
                    <small><bdi dir="ltr"><?= esc($role['slug']) ?></bdi></small>
                <?php endif ?>
                <?php if (!empty($role['description'])): ?><small><bdi><?= esc($role['description']) ?></bdi></small><?php endif ?>
            </td>
            <td><?= esc(lang('Studio.'.$scope)) ?></td>
            <td><?= esc($role['user_count'] ?? '—') ?></td>
            <td>
                <a class="role-grants-link" href="<?= esc($showUrl, 'attr') ?>">
                    <?= esc(lang('UserRole.roleViewGrants')) ?>
                    <?php if (isset($role['permission_count'])): ?><bdi>(<?= (int) $role['permission_count'] ?>)</bdi><?php endif ?>
                    <span class="sr-only"> · <?= esc($label) ?></span>
                </a>
            </td>
            <td class="staff-state">
                <span class="staff-badge <?= $active ? '' : 'inactive' ?>"><?= esc(lang('UserRole.'.($active ? 'active' : 'inactive'))) ?></span>
                <?php if (\App\Services\ProviderDirectoryService::isDoctorRole($role['slug'], (int)($role['is_doctor'] ?? 0))): ?><span class="staff-badge"><?= esc(lang('UserRole.doctorBooking')) ?></span><?php elseif (!empty($role['is_medical'])): ?><span class="staff-badge"><?= esc(lang('UserRole.medical')) ?></span><?php endif ?>
            </td>
            <td>
                <div class="role-directory-actions">
                    <?php if ($editUrl): ?>
                        <a class="button secondary" href="<?= esc($editUrl, 'attr') ?>"
                           aria-label="<?= esc(lang('UserRole.edit').' '.$label, 'attr') ?>"><?= esc(lang('UserRole.edit')) ?></a>
                    <?php endif ?>
                    <?php if ($canToggle || $canDelete): ?>
                    <div class="workspace-action-menu">
                        <?= view('components/studio_row_menu_trigger', [
                            'rowMenuLabel' => lang('Studio.actions').' · '.$label, 'rowMenuId' => $menuId,
                        ]) ?>
                        <nav id="<?= esc($menuId, 'attr') ?>" popover="auto" data-studio-menu-panel>
                            <?php if ($canToggle): ?>
                                <button type="button" class="button secondary" data-management-action
                                    data-record-revision="<?= esc($role['revision'], 'attr') ?>"
                                    data-url="<?= base_url($rolesRoute.'/'.$id.'/toggle-status') ?>" data-method="POST"
                                    data-status="<?= $active ? 0 : 1 ?>"
                                    data-confirm="<?= esc($identity.' · '.lang('UserRole.confirmToggleRoleStatus', ['action'=>$toggle]), 'attr') ?>">
                                    <?= esc($toggle) ?>
                                </button>
                            <?php endif ?>
                            <?php if ($canDelete): ?>
                                <button type="button" class="button destructive" data-management-action
                                    data-record-revision="<?= esc($role['revision'], 'attr') ?>" data-method="DELETE"
                                    data-url="<?= base_url($rolesRoute.'/'.$id) ?>"
                                    data-confirm="<?= esc($identity.' · '.lang('UserRole.confirmDeleteRole'), 'attr') ?>">
                                    <?= esc(lang('UserRole.delete')) ?>
                                </button>
                            <?php endif ?>
                        </nav>
                    </div>
                    <?php elseif (!$editUrl): ?>—<?php endif ?>
                </div>
            </td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>
</div>
<?php if (!$roles): ?><div class="staff-empty"><?= esc(lang('UserRole.noRolesFound')) ?></div><?php endif ?>
<footer class="staff-pagination">
    <span><?= esc(lang('Studio.pageNumber', ['page' => $page])) ?> · <?= esc(lang('UserRole.roles')) ?> <?= (int) ($total ?? count($roles)) ?></span>
    <div>
        <?php if ($page > 1): ?><a class="button secondary" href="<?= esc(base_url($directoryPath($page - 1)), 'attr') ?>"><?= esc(lang('Studio.previous')) ?></a><?php endif ?>
        <?php if ($page < ($pages ?? 1)): ?><a class="button secondary" href="<?= esc(base_url($directoryPath($page + 1)), 'attr') ?>"><?= esc(lang('Studio.next')) ?></a><?php endif ?>
    </div>
</footer>
</section>
<?= view('users/partials/studio_action_dialog') ?>
</div>
<script src="<?= base_url('assets/js/studio-management.js') ?>?v=<?= esc(asset_version('assets/js/studio-management.js')) ?>" defer>
</script>
<?php include APPPATH.'Views/layouts/partials/studio_icons.php'; if($create): ?>
<?= view('components/studio_native_create_dialog',['studioIcon'=>$studioIcon,'tenantCreate'=>$rolesRoute === 'roles','createId'=>'role-create-dialog','createFormId'=>'roleForm','createRoleForm'=>true,'createTitle'=>lang('UserRole.createRole'),'createAction'=>base_url($rolesRoute.'/store'),'createSource'=>'studio_role_create','createReturn'=>$directoryPath($page),'createFields'=>'roles/partials/studio_form_fields','createData'=>['roleEditing'=>false,'role'=>[],'permissions'=>$permissions??[],'role_permissions'=>[]],'createFullPage'=>$createUrl,'createSubmit'=>lang('UserRole.createRole')]) ?>
<?php endif ?>
<?= $this->endSection() ?>
