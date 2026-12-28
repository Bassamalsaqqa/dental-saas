<?php
helper('asset');
$label = static fn(string $key) => esc(lang('Studio.pcReview'.$key));
$url = base_url('controlplane/clinics/'.(int)$clinic['id'].'/support');
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <div>
        <h1><?= $label('Support') ?> · <bdi><?= esc($clinic['name']) ?></bdi></h1>
        <p><?= $label('Operator') ?> <bdi>#<?= (int)$visit['operator'] ?></bdi> · <?= $label('Until') ?> <bdi dir="ltr"><?= gmdate('Y-m-d H:i:s', $visit['expires']) ?> UTC</bdi></p>
    </div>
    <form action="<?= $url ?>" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="visit" value="<?= esc($visit['id'], 'attr') ?>">
        <button class="button secondary" name="action" value="end"><?= $label('Exit') ?></button>
    </form>
</header>
<section class="form-section">
    <a class="button secondary" href="<?= base_url('controlplane/clinics/'.(int)$clinic['id'].'#clinic-access') ?>"><?= $label('Recovery') ?></a>
    <h2><?= $label('Failed') ?></h2>
    <p><?= $label('Scope') ?></p>
    <form class="studio-form" action="<?= $url ?>" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="visit" value="<?= esc($visit['id'], 'attr') ?>">
        <label class="form-field"><?= $label('Case') ?>
            <input name="case" dir="ltr" inputmode="numeric" pattern="[0-9٠-٩۰-۹]+" value="<?= esc($case ?? '', 'attr') ?>">
        </label>
        <button class="button primary" name="action" value="check"><?= $label('Check') ?></button>
    </form>
    <?php if (!$failures): ?><p role="status"><?= $label('Empty') ?></p><?php endif ?>
    <?php foreach ($failures as $failure): ?>
        <p><bdi dir="ltr">#<?= (int)$failure['id'] ?> · <?= esc($failure['created_at']) ?></bdi> · <?= $label($failure['cause']) ?></p>
    <?php endforeach ?>
</section>
<?= $this->endSection() ?>
