<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<header><h2><?= esc($title) ?></h2></header>
<?php require __DIR__ . '/access_feedback.php' ?>
<div class="access-actions">
    <a class="access-button" href="<?= base_url($workspace) ?>"><?= esc(lang('Studio.statusWorkspace')) ?></a>
    <?php if ($canSignOut): ?>
        <p><?= esc(lang('CredentialForm.sameSession')) ?></p>
        <form method="post" action="<?= base_url('auth/logout') ?>">
            <?= csrf_field() ?>
            <button type="submit" class="access-button secondary"><?= esc(lang('Studio.signOut')) ?></button>
        </form>
    <?php endif ?>
</div>
<?= $this->endSection() ?>
