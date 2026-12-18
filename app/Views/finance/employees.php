<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="money-workspace">
    <header class="money-heading">
        <h1><?= esc($title) ?></h1>
        <a class="button secondary" href="<?= site_url('finance/statements?kind=employee') ?>"><?= esc(lang('Finance.accountStatements')) ?></a>
    </header>
    <?php if (session('error')): ?><p class="money-warning" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
    <?php if (session('success')): ?><p role="status"><?= esc(session('success')) ?></p><?php endif; ?>
    <form method="post" action="<?= site_url('finance/employees') ?>" class="record-panel analysis-period">
        <?= csrf_field() ?>
        <div class="form-field">
            <label for="employee-name"><?= esc(lang('Finance.employeeName')) ?></label>
            <input id="employee-name" name="display_name" required maxlength="150" value="<?= esc(old('display_name', ''), 'attr') ?>">
        </div>
        <button type="submit" class="button primary"><?= esc(lang('Finance.addEmployee')) ?></button>
    </form>
    <section class="record-panel">
        <?php if (!$employees): ?><p><?= esc(lang('Finance.noEmployees')) ?></p><?php endif; ?>
        <?php foreach ($employees as $employee): ?>
            <div class="analysis-section-heading">
                <p><strong><?= esc($employee['display_name']) ?></strong> <bdi><?= esc($employee['reference_code']) ?></bdi></p>
                <form method="post" action="<?= site_url('finance/employees/' . (int) $employee['employee_id'] . '/status') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="is_active" value="<?= $employee['is_active'] ? '0' : '1' ?>">
                    <button type="submit" class="button secondary"><?= esc(lang('Finance.' . ($employee['is_active'] ? 'deactivateEmployee' : 'reactivateEmployee'))) ?></button>
                </form>
            </div>
        <?php endforeach; ?>
    </section>
</div>
<?= $this->endSection() ?>
