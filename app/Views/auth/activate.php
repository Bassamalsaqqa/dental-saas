<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<header>
    <h2 id="activate-title"><?= esc($title) ?><?= $accountId ? ' #' . (int) $accountId : '' ?></h2>
    <p><?= esc(lang('Studio.activateConfirm')) ?></p>
</header>
<form method="post" class="access-form" aria-labelledby="activate-title">
    <?= csrf_field() ?>
    <button class="access-button" name="confirm" value="<?= esc($confirmation, 'attr') ?>" type="submit"><?= esc($title) ?></button>
</form>
<a class="access-back" href="<?= base_url('auth/login') ?>"><?= esc(lang('Studio.backToLogin')) ?></a>
<?= $this->endSection() ?>
