<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-finance-entry.css') ?>?v=<?= esc(asset_version('assets/css/studio-finance-entry.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php if (($directRetry['message'] ?? '') === 'Finance.saveUnconfirmed'): ?>
    <?php
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
    $note = $finance['transaction_type'] === 'invoice';
    $canReview = $v4Can($note ? 'activity_log' : 'finance', 'view');
    $reviewPath = $note ? 'activity-log?entity_type=finance&action=update' : 'finance/' . (int) $finance['id'];
    ?>
    <section class="money-workspace">
        <h1><?= esc(lang($note ? 'Finance.internalNote' : 'Finance.editTransaction')) ?> · <bdi><?= esc($finance['transaction_id']) ?></bdi></h1>
        <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc($canReview ? $directRetry['error'] : lang('Finance.editAskManager')) ?></p>
        <div class="task-actions">
            <?php if ($canReview): ?>
                <a class="button primary" href="<?= esc(base_url($reviewPath), 'attr') ?>"><?= esc(lang($note ? 'ActivityLog.title' : 'Finance.viewTransaction')) ?></a>
            <?php endif ?>
            <a class="button secondary" href="<?= esc(workflow_cancel($v4Can('finance', 'view') ? 'finance' : 'dashboard', $return_to ?? null), 'attr') ?>"><?= esc(lang('Finance.cancel')) ?></a>
        </div>
    </section>
<?php else: ?>
    <?= view('finance/partials/studio_transaction_form',array_merge($this->getData(),['studioEditing'=>true,'studioExpense'=>false])) ?>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><script src="<?= base_url('assets/js/finance-calc.js') ?>?v=<?= esc(asset_version('assets/js/finance-calc.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-finance-entry.js') ?>?v=<?= esc(asset_version('assets/js/studio-finance-entry.js')) ?>" defer></script><?= $this->endSection() ?>
