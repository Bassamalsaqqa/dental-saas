<?php
helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-management.css') ?>?v=<?= esc(asset_version('assets/css/studio-management.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <h1><?= esc($title) ?><?php if ($plan): ?> · <bdi><?= esc($plan['name']) ?></bdi><?php endif ?></h1>
    <a class="button secondary" data-form-cancel href="<?= esc(base_url($listPath), 'attr') ?>"><?= esc(lang('UI.cpPlans')) ?></a>
</header>
<?php if (!$planEditor): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(lang('Studio.planUnreadable')) ?></p>
<?php else: ?>
    <?php if ($error || $errors): ?>
        <section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus>
            <?php if ($error): ?><p><?= esc($error) ?></p><?php endif ?>
            <?php if ($errors): ?>
                <h2><?= esc(lang('Studio.checkFields')) ?></h2>
                <ul>
                    <?php foreach ($errors as $id=>$message): ?>
                        <li><a href="#<?= esc($id, 'attr') ?>"><?= esc($message) ?></a></li>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>
        </section>
    <?php endif ?>
    <form action="<?= esc(base_url($actionPath), 'attr') ?>" method="post" class="studio-form" id="platform-plan-form"
          data-unsaved-form <?= $recovered ? 'data-recovered' : '' ?> data-prevent-repeat
          data-pending-text="<?= esc(lang('Studio.submittingForm'), 'attr') ?>">
        <?= csrf_field() ?>
        <?= view('control_plane/partials/studio_plan_fields', compact('plan','planEditor') + ['planErrors'=>$errors]) ?>
        <footer class="form-actions">
            <a class="button secondary" data-form-cancel href="<?= esc(base_url($listPath), 'attr') ?>"><?= esc(lang('UI.cancel')) ?></a>
            <button type="submit" class="button primary"><?= esc($title) ?></button>
        </footer>
    </form>
    <?= view('components/form_discard_dialog', compact('studioIcon')) ?>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script>
<?php if (isset($languageRetry)): ?>
    <script src="<?= base_url('assets/js/studio-plan-recovery.js') ?>?v=<?= esc(asset_version('assets/js/studio-plan-recovery.js')) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
