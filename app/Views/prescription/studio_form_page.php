<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';$tr=static fn(string $key,array $params=[])=>lang('Prescription.'.$key,$params); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-items.css') ?>?v=<?= esc(asset_version('assets/css/studio-items.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $back=workflow_cancel($editing?'prescription/'.(int)$prescription['id']:'prescriptions',$return_to??null);$errors=is_array(session('errors'))?session('errors'):[]; ?>
<header class="page-title-row registration-heading"><h1><?= esc($tr($editing?'edit_prescription':'new_prescription')) ?></h1><a class="button secondary" href="<?= esc($back,'attr') ?>"><?= esc(lang('Studio.back')) ?></a></header>
<?php if ($editing && (!empty($reviewRequired) || session('error') === lang('Studio.recordNeedsReview'))): ?>
<section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(lang('Studio.recordNeedsReview')) ?></section>
<?php elseif($errors||session('error')): ?><section class="form-notice form-notice--error" role="alert"><h2><?= esc(lang('Studio.checkFields')) ?></h2><?php if(session('error')): ?><p><?= esc(session('error')) ?></p><?php endif; ?><ul><?php foreach($errors as $message): ?><li><?= esc($message) ?></li><?php endforeach; ?></ul></section><?php endif; ?>
<?php if ($editing && !empty($conflictDraft) && !empty($patients[0])): ?>
    <?= view('examination/partials/clinical_conflict', [
        'kind' => 'prescription', 'submitted' => $conflictDraft, 'owner' => $patients[0],
    ]) ?>
<?php endif ?>
<?php $canSubmit = $editing || !empty($treatingDoctors); ?>
<?php if ($canSubmit): ?>
<form class="studio-form" id="prescription-form" method="post" action="<?= base_url($editing?'prescription/'.(int)$prescription['id'].'/update':'prescription/store') ?>" data-unsaved-form<?= !empty($languageRetry) && !empty(session('_ci_old_input')['post']) ? ' data-recovered' : '' ?>><?= csrf_field() ?>
<?= view('components/studio_context') ?>
<?php else: ?><div class="studio-form"><?php endif ?>
<?php if ($editing && isset($record_revision)): ?>
<input type="hidden" name="compare_conflict" value="1">
<input type="hidden" name="record_revision" value="<?= esc($record_revision, 'attr') ?>">
<?php endif ?>
<?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?>
<?= view('prescription/partials/studio_form_fields',array_merge($this->getData(),['editing'=>$editing,'errors'=>$errors])) ?>
<?php if ($canSubmit): ?>
<footer class="form-actions task-actions">
<button class="button primary" type="submit"><?= esc($tr($editing?'update_prescription':'create_prescription')) ?></button>
<a class="button secondary" href="<?= esc($back,'attr') ?>" data-form-cancel><?= esc(lang('Studio.cancel')) ?></a>
</footer></form>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?php else: ?></div><?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-prescriptions.js') ?>?v=<?= esc(asset_version('assets/js/studio-prescriptions.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
