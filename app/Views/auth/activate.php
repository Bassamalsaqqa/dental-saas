<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<header>
    <h2 id="activate-title"><?= esc($title) ?></h2>
    <?php if (empty($activationError)): ?>
        <p><?= esc(lang('Studio.activateConfirm')) ?></p>
    <?php endif ?>
</header>
<?php if (!empty($activationError)): ?>
    <div class="access-message" role="alert" tabindex="-1" autofocus><?= esc($activationError) ?></div>
<?php else: ?>
    <form method="post" class="access-form" aria-labelledby="activate-title">
        <?= csrf_field() ?>
        <button class="access-button" name="confirm" value="<?= esc($confirmation, 'attr') ?>" type="submit"><?= esc($title) ?></button>
    </form>
<?php endif ?>
<a class="access-back" href="<?= base_url('auth/login') ?>"><?= esc(lang('Studio.backToLogin')) ?></a>
<?= $this->endSection() ?>
