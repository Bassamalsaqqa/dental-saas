<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<header>
<h2>
<?= esc(lang('Studio.noClinicTitle')) ?>
</h2>
<p>
<?= esc(lang('Studio.noClinicHelp')) ?>
</p>
</header>
<div class="access-actions">
<form method="post" action="<?= base_url('auth/logout') ?>"><?= csrf_field() ?><button type="submit" class="access-button secondary">
<?= esc(lang('Studio.signOut')) ?>
</button></form>
<?php include APPPATH . 'Views/clinic/platform_entry.php'; ?>
</div>
<?= $this->endSection() ?>
