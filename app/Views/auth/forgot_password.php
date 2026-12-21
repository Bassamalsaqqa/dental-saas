<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<header>
<h2 id="recover-title">
<?= esc(lang('Studio.recoverAccess')) ?>
</h2>
<p>
<?= esc(lang(($identity['type'] ?? 'email') === 'email' ? 'CredentialForm.recoveryEmailHelp' : 'Studio.recoverHelp')) ?>
</p>
</header>
<?php require __DIR__ . '/access_feedback.php' ?>
<?= form_open('auth/forgot-password',['class'=>'access-form','novalidate'=>true,'aria-labelledby'=>'recover-title']) ?>
<div class="access-field">
<label for="identity">
<?= esc($identity_label??lang('Auth.forgot_password_identity_label')) ?>
</label>
<?= form_input($identity + $accessField('identity')) ?>
</div>
<button type="submit" class="access-button">
<?= esc(lang('CredentialForm.recoverySend')) ?>
</button>
<?= form_close() ?>
<a class="access-back" href="<?= base_url('auth/login') ?>">
<?= esc(lang('Studio.backToLogin')) ?>
</a>
<?= $this->endSection() ?>
