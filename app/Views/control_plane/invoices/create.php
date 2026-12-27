<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-platform-billing.css') ?>?v=<?= esc(asset_version('assets/css/studio-platform-billing.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$billingErrors = (array) session('errors');
$back = base_url('controlplane/invoices' . (!empty($selectedClinic) ? '?clinic_id=' . (int)$selectedClinic : ''));
?>
<header class="page-title-row">
<h1>
<?= esc(lang('Studio.platformInvoiceCreate')) ?>
</h1>
<a class="button secondary" href="<?= esc($back, 'attr') ?>">
<?= esc(lang('Studio.back')) ?>
</a>
</header>
<?php if($billingErrors||session('error')): ?>
<section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus>
<h2>
<?= esc(lang('Studio.checkFields')) ?>
</h2>
<?php if(session('error')): ?>
<p>
<?= esc(session('error')) ?>
</p>
<?php endif; ?>
<ul>
<?php foreach ($billingErrors as $field=>$message): ?>
    <li><a href="#<?= esc($field, 'attr') ?>"><?= esc($message) ?></a></li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>
<form id="invoiceForm" class="studio-form" action="<?= base_url('controlplane/invoices') ?>" method="post" data-unsaved-form<?= !empty($platformOutcome['token']) && !empty(session('_ci_old_input')['post']) ? ' data-recovered' : '' ?> data-prevent-repeat data-pending-text="<?= esc(lang('Studio.submittingForm'), 'attr') ?>">
<?= csrf_field() ?>
<?= view('control_plane/invoices/partials/studio_compose_fields', [
    'clinics'=>$clinics, 'studioIcon'=>$studioIcon, 'invoiceKey'=>$invoiceKey, 'composeDialog'=>false, 'back'=>$back, 'selectedClinic'=>$selectedClinic ?? 0,
]) ?>
</form>
<dialog id="form-discard-dialog" class="help-dialog" aria-labelledby="discard-title">
<header>
<h2 id="discard-title">
<?= esc(lang('Studio.discardTitle')) ?>
</h2>
<button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<footer class="platform-billing-dialog-actions">
<button class="button secondary" type="button" data-discard-stay>
<?= esc(lang('Studio.keepEditing')) ?>
</button>
<button class="button primary" type="button" data-discard-confirm>
<?= esc(lang('Studio.discardChanges')) ?>
</button>
</footer>
</dialog>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>

<?php foreach (['studio-patient-picker', 'studio-platform-invoice', 'studio-forms'] as $script):
    $src = 'assets/js/' . $script . '.js'; ?>
    <script src="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>" defer></script>
<?php endforeach ?>
<?= $this->endSection() ?>
