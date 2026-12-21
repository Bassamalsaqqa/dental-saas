<form action="<?= base_url($rolesRoute.($roleEditing?'/'.(int)$role['id'].'/update':'/store')) ?>" method="post" id="roleForm" class="studio-form" data-role-form data-role-mode="<?= $roleEditing?'edit':'create' ?>" data-permission-error="<?= esc(lang('UserRole.selectAtLeastOnePermissionAlert'),'attr') ?>">
<?= csrf_field() ?>
<?php if ($rolesRoute === 'roles'): ?><?= view('components/studio_context') ?><?php endif ?>
<?php if ($roleEditing): ?>
    <input type="hidden" name="record_revision" value="<?= esc($record_revision ?? '', 'attr') ?>">
<?php endif ?>
<?php if(!empty($return_to)): ?>
<input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>">
<?php endif; ?>
<?= view('roles/partials/studio_form_fields', $this->getData()) ?>
<footer class="form-actions task-actions">
<button type="submit" class="button primary">
<?= esc(($roleEditing?lang('Studio.saveRole'):lang('UserRole.createRole'))) ?>
</button>
<a class="button secondary" href="<?= esc(base_url($return_to ?? $rolesRoute)) ?>">
<?= esc(lang('UserRole.cancel')) ?>
</a>
</footer>
</form>
