<?php if (($impersonation_exit_only ?? false) === true): ?>
<?php // A denied tenant request must never render the directory or either authenticated shell. ?>
<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<header>
    <h2><?= esc(lang('Studio.status404Title')) ?></h2>
    <p><?= esc(lang('Studio.pcEnterClinic')) ?> · <?= esc(lang('UI.settingsUnavailable')) ?></p>
</header>
<form action="<?= base_url('controlplane/impersonation/exit') ?>" method="post" class="access-form">
    <?= csrf_field() ?>
    <input type="hidden" name="impersonation_visit" value="<?= esc(\App\Libraries\ImpersonationVisit::forForm(), 'attr') ?>">
    <button type="submit" class="access-button"><?= esc(lang('Studio.returnControlPlane')) ?></button>
</form>
<?= $this->endSection() ?>
<?php return; endif; ?>
<?php helper('asset'); ?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-platform-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-platform-directory.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?><?= view('components/studio_platform_directory',array_merge($this->getData(),['directory_mode'=>'clinics'])) ?><?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-platform-directory.js') ?>?v=<?= esc(asset_version('assets/js/studio-platform-directory.js')) ?>"
        data-entry-unavailable="<?= esc(lang('UI.settingsUnavailable'), 'attr') ?>" defer></script>
<?= $this->endSection() ?>
