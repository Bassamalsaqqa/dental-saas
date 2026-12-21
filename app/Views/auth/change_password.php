<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<header>
<h2>
<?= esc(lang('UserRole.changePassword')) ?>
</h2>
</header>
<?php require __DIR__ . '/access_feedback.php' ?>
<?= form_open('auth/change-password',['class'=>'access-form','data-access-password'=>'']) ?>
<div class="access-field">
<label for="old">
<?= esc(lang('TenantMisc.currentPassword')) ?>
</label>
<?= form_input($old_password + $accessField('old') + ['autocomplete'=>'current-password','dir'=>'ltr']) ?>
</div>
<div class="access-field">
<label for="new">
<?= esc(sprintf(lang('Auth.reset_password_new_password_label'),$minPasswordLength)) ?>
</label>
<?= form_input($new_password + $accessField('new') + ['autocomplete'=>'new-password','dir'=>'ltr']) ?>
</div>
<div class="access-field">
<label for="new_confirm">
<?= esc(lang('TenantMisc.confirmPassword')) ?>
</label>
<?= form_input($new_password_confirm + $accessField('new_confirm') + ['autocomplete'=>'new-password','dir'=>'ltr']) ?>
</div>
<?= form_input($user_id) ?>
<button type="submit" class="access-button">
<?= esc(lang('UserRole.changePassword')) ?>
</button>
<?= form_close() ?>
<a class="access-back" href="<?= base_url('dashboard') ?>">
<?= esc(lang('Studio.overview')) ?>
</a>
<?= $this->endSection() ?>
