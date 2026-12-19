<?php helper('asset'); include APPPATH . 'Views/layouts/partials/view_permissions.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-finance-entry.css') ?>?v=<?= esc(asset_version('assets/css/studio-finance-entry.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?= view('finance/partials/studio_transaction_form', array_merge($this->getData(), [
    'studioEditing' => false,
    'studioExpense' => false,
    'canReceiveInvoicePayment' => $v4Can('finance', 'view') && $v4Can('finance', 'edit'),
])) ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><script src="<?= base_url('assets/js/finance-calc.js') ?>?v=<?= esc(asset_version('assets/js/finance-calc.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-finance-entry.js') ?>?v=<?= esc(asset_version('assets/js/studio-finance-entry.js')) ?>" defer></script><?= $this->endSection() ?>
