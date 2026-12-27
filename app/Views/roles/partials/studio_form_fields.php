<?php
$clinicCreate = !$roleEditing && ($rolesRoute ?? '') === 'roles';
$categories = \App\Config\Permissions::getCategories();
$actionDescriptions = \App\Config\Permissions::getActionDescriptions();
$actionLabels = \App\Config\Permissions::getActionLabels();
$savedPermissions = $roleEditing ? $role_permissions : [];
$submittedPermissions = old('permissions');
$selectedPermissions = is_array($submittedPermissions) && $submittedPermissions ? $submittedPermissions : $savedPermissions;
$moduleLabels = [];
foreach ($permissions as $module => $items) {
    $moduleLabels[$module] = $categories[$module] ?? ucwords(str_replace('_', ' ', $module));
}
?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-role-permissions.css') ?>?v=<?= esc(asset_version('assets/css/studio-role-permissions.css')) ?>">
<section class="form-section">
<?php if (!$clinicCreate): ?><header><h2><?= esc(lang('UserRole.roleInformation')) ?></h2></header><?php endif ?>
<?php if ($clinicCreate && $permissions && !$selectedPermissions): ?>
<fieldset data-duties hidden data-team="<?= esc(lang('UserRole.teamRole'), 'attr') ?>">
    <legend><?= esc(lang('UserRole.combineDuties')) ?></legend>
    <div class="permission-grid">
    <?php foreach (\App\Config\Permissions::clinicDuties() as $key=>$modules):
        $ids = [];
        foreach ($modules as $module=>$actions) {
            foreach ($permissions[$module] ?? [] as $item) {
                if (in_array($item['action'], $actions, true)) $ids[] = (int)$item['id'];
            }
        }
        if (!$ids) continue;
    ?>
        <label class="permission-choice">
            <input type="checkbox" value="<?= esc($key) ?>" data-grants="<?= implode(',', $ids) ?>">
            <span><?= esc(lang('UserRole.'.$key)) ?></span>
        </label>
    <?php endforeach ?>
    </div>
    <p data-manager-note hidden><?= esc(lang('UserRole.managerScope')) ?></p>
</fieldset>
<?php endif ?>
<div class="role-identity">
<div class="form-field">
<label for="name">
<?= esc(lang('UserRole.roleName')) ?>
</label>
<input type="text" id="name" name="name" maxlength="100" dir="auto" value="<?= esc(old('name',$role['name']??'',false),'attr') ?>" required>
</div>
<?php if (($rolesRoute ?? '') === 'roles' && empty($role['is_system'])): ?>
<label class="permission-choice">
    <input type="checkbox" name="is_doctor" <?= !empty($role['is_doctor']) ? 'checked disabled' : '' ?> value="1" <?= old('is_doctor') === '1' ? 'checked' : '' ?>>
    <span><?= esc(lang('UserRole.doctorBooking')) ?></span>
</label>

<?php endif ?>
<?php if (!$clinicCreate || old('slug')): ?>
<div class="form-field">
<label for="slug">
<?= esc(lang('UserRole.roleSlug')) ?>
</label>
<input type="text" id="slug" name="slug" dir="ltr" maxlength="100" autocapitalize="none" spellcheck="false"
       aria-describedby="role-id-help" value="<?= esc(old('slug',$role['slug']??'',false),'attr') ?>" required>
<small id="role-id-help">
<?= esc(lang($roleEditing ? 'Studio.roleIdRetained' : 'Studio.roleSlugHelp')) ?>
</small>
</div>
<?php endif ?>
</div>
<?php if ($clinicCreate): ?>
<details <?= old('description') || old('is_active') === '0' ? 'open' : '' ?>>
<summary><?= esc(lang('UserRole.roleInformation')) ?></summary>
<?php endif ?>
<div class="form-field role-description">
<label for="description">
<?= esc(lang('UserRole.description')) ?>
</label>
<textarea id="description" name="description" rows="2" dir="auto"><?= esc(old('description',$role['description']??'',false)) ?></textarea>
</div>
<div class="role-options">
<fieldset id="is_active" tabindex="-1">
<legend>
<?= esc(lang('UserRole.status')) ?>
</legend>
<?php foreach([1=>'active',0=>'inactive'] as $value=>$label): ?>
<label>
<input type="radio" name="is_active" value="<?= $value ?>" <?= (string)old('is_active',$role['is_active']??1)===(string)$value?'checked':'' ?>>
<?= esc(lang('UserRole.'.$label)) ?>
</label>
<?php endforeach; ?>
</fieldset>
<fieldset id="is_medical" tabindex="-1">
<legend>
<?= esc(lang('UserRole.roleType')) ?>
</legend>
<?php foreach([1=>'medicalRoleDoctor',0=>'nonMedicalRole'] as $value=>$label): ?>
<label>
<input type="radio" name="is_medical" value="<?= $value ?>" <?= (string)old('is_medical',$role['is_medical']??0)===(string)$value?'checked':'' ?>>
<?= esc(lang('UserRole.'.$label)) ?>
</label>
<?php endforeach; ?>
</fieldset>
</div>
<?php if ($clinicCreate): ?></details><?php endif ?>
<?php if($roleEditing&&!empty($role['is_system'])): ?>
<p class="role-system-note">
<?= esc(lang('UserRole.systemRoles')) ?>
</p>
<?php endif; ?>
</section>
<section class="form-section role-permissions">
<header>
<h2>
<?= esc(lang('UserRole.permissions')) ?>
</h2>
<?php if ($permissions): ?>
<div class="role-permission-tools" data-permission-tools hidden
     data-added="<?= esc(lang('UserRole.permissionAdded'), 'attr') ?>"
     data-removed="<?= esc(lang('UserRole.permissionRemoved'), 'attr') ?>">
    <div class="form-field">
        <label for="role-category"><?= esc(lang('UserRole.permissionCategory')) ?></label>
        <select id="role-category" aria-controls="role-categories">
            <option value=""><?= esc(lang('UserRole.allPermissionCategories')) ?></option>
            <?php foreach ($moduleLabels as $module => $label): ?>
                <option value="<?= esc($module, 'attr') ?>"><?= esc($label) ?></option>
            <?php endforeach ?>
        </select>
    </div>
    <button type="button" class="button secondary" data-permission-review aria-controls="role-categories"
            data-back="<?= esc(lang('UserRole.backToPermissions'), 'attr') ?>"><?= esc(lang('UserRole.reviewPermissions')) ?></button>
    <p role="status">
        <?= esc(lang('UserRole.selectedAcrossCategories')) ?> <bdi dir="ltr" data-permission-count></bdi>
        <?php if ($savedPermissions): ?>
            <strong data-permission-retained hidden><?= esc(lang('UserRole.emptyPermissionEdit')) ?></strong>
        <?php endif ?>
    </p>
</div>
<script src="<?= base_url('assets/js/studio-role-permissions.js') ?>?v=<?= esc(asset_version('assets/js/studio-role-permissions.js')) ?>" defer></script>
<?php endif ?>
</header>
<p class="field-error" id="permissions" data-role-error role="alert" hidden>
</p>
<div class="permission-modules" id="role-categories" tabindex="-1">
<?php $categoryIndex = 0; foreach($permissions as $module=>$modulePermissions): $categoryIndex++; ?>
<section class="permission-module" data-permission-module="<?= esc($module, 'attr') ?>" aria-labelledby="role-category-<?= $categoryIndex ?>">
<header>
<h3 id="role-category-<?= $categoryIndex ?>">
<?= esc($moduleLabels[$module]) ?>
<bdi dir="ltr" data-category-count></bdi>
</h3>
<div data-category-actions>
<button class="button secondary" type="button" data-permission-select="1"
        aria-label="<?= esc(lang('UserRole.selectAll').' · '.$moduleLabels[$module], 'attr') ?>">
<?= esc(lang('UserRole.selectAll')) ?>
</button>
<button class="button secondary" type="button" data-permission-select="0"
        aria-label="<?= esc(lang('UserRole.deselectAll').' · '.$moduleLabels[$module], 'attr') ?>">
<?= esc(lang('UserRole.deselectAll')) ?>
</button>
</div>
<button type="button" class="button secondary" data-category-edit hidden
        aria-label="<?= esc(lang('UserRole.edit').' '.$moduleLabels[$module], 'attr') ?>"><?= esc(lang('UserRole.edit')) ?></button>
</header>
<?php if ($module === 'finance'): ?>
<p class="form-help"><?= esc(lang('UserRole.doctorFinanceHelp')) ?></p>
<?php endif ?>
<p data-category-review hidden></p>
<div class="permission-grid">
<?php foreach($modulePermissions as $permission): ?>
<?php
$selected = in_array($permission['id'], $selectedPermissions);
$action = $permission['action'] ?? null;
$system = $roleEditing && !empty($role['is_system']) && !empty($permission['is_system']);
?>
<label class="permission-choice">
<input type="checkbox" name="permissions[]" value="<?= (int)$permission['id'] ?>" class="permission-checkbox" data-module="<?= esc($module,'attr') ?>" <?= $selected?'checked':'' ?> <?= in_array($permission['id'], $savedPermissions) ? 'data-saved' : '' ?>>
<span>
<strong>
<?= esc($actionLabels[$action]??$permission['name']) ?>
</strong>
<?php if($action&&isset($actionDescriptions[$action])): ?>
<small>
<?= esc($actionDescriptions[$action]) ?>
</small>
<?php endif; ?>
<?php if($system): ?>
<small class="permission-system">
<?= esc(lang('UserRole.system')) ?>
</small>
<?php endif; ?>
</span>
</label>
<?php endforeach; ?>
</div>
</section>
<?php endforeach; ?>
<?php if(empty($permissions)): ?>
<div class="role-empty">
<h3>
<?= esc(lang('UserRole.noPermissionsAvailable')) ?>
</h3>
<p>
<?= esc(lang('UserRole.syncPermissionsFirstCreate')) ?>
</p>
</div>
<?php endif; ?>
</div>
</section>
