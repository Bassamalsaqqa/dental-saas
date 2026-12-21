<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<header>
<h2 id="login-title">
<?= esc(lang('Auth.login_heading')) ?>
</h2>
<p>
<?= esc(lang('Auth.login_subheading')) ?>
</p>
</header>
<?php require __DIR__ . '/access_feedback.php' ?>
<?= form_open('auth/login',['class'=>'access-form','novalidate'=>true,'aria-labelledby'=>'login-title']) ?>
<div class="access-field">
<label for="identity">
<?= esc($identity_label ?? lang('Auth.login_identity_label')) ?>
</label>
<?= form_input($identity + $accessField('identity')) ?>
</div>
<div class="access-field">
<label for="password">
<?= esc(lang('Auth.login_password_label')) ?>
</label>
<?= form_input($password + $accessField('password') + ['autocomplete'=>'current-password','dir'=>'ltr']) ?>
</div>
<div class="access-options">
<label for="remember">
<input id="remember" name="remember" value="1" type="checkbox">
<?= esc(lang('Auth.login_remember_label')) ?>
</label>
<a href="<?= base_url('auth/forgot-password') ?>">
<?= esc(lang('Auth.login_forgot_short')) ?>
</a>
</div>
<button type="submit" class="access-button">
<?= esc(lang('Auth.login_submit_cta')) ?>
</button>
<?= form_close() ?>
<?= $this->endSection() ?>
