<?php helper('asset'); include APPPATH.'Views/layouts/partials/view_permissions.php'; include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$validation=$validation??null;
$canBook = $v4Can('appointments', 'create');
$bookingOrigin = in_array(explode('?', (string) ($return_to ?? ''), 2)[0], ['appointment/create', 'appointments/create'], true);
$bookFirst = $canBook && old('post_submit_action', $bookingOrigin ? 'save_and_book' : 'save_only') === 'save_and_book';
$studioFormErrors=is_array($errors??null)?$errors:(is_array(session('errors'))?session('errors'):[]);
if($validation instanceof \CodeIgniter\Validation\ValidationInterface)$studioFormErrors=array_merge($studioFormErrors,$validation->getErrors());
?>
<div class="patient-registration">
<header class="page-title-row registration-heading"><div><h1><?= esc(lang('UI.patientCreateTitle')) ?></h1></div><a class="button secondary" href="<?= esc(workflow_cancel('patient',$return_to??null)) ?>"><?= esc(lang('Studio.registry')) ?></a></header>
<?php if(session('error') || $studioFormErrors): ?><section class="form-notice form-notice--error" role="alert" aria-labelledby="form-error-title"><h2 id="form-error-title"><?= esc(lang('Studio.checkFields')) ?></h2><?php if(session('error')): ?><p><?= esc(session('error')) ?></p><?php endif; ?><?php if($studioFormErrors): ?><ul><?php foreach($studioFormErrors as $key=>$message): ?><li><a href="#<?= esc($key,'attr') ?>"><?= esc($message) ?></a></li><?php endforeach; ?></ul><?php endif; ?></section><?php endif; ?>
<form action="<?= base_url('patient/store') ?>" method="POST" class="studio-form" data-patient-create-form data-unsaved-form data-pending-text="<?= esc(lang('Studio.submittingForm'),'attr') ?>">
<?= csrf_field() ?>
<?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?>
<?= view('patient/partials/studio_create_fields',['validation'=>$validation,'studioFormErrors'=>$studioFormErrors,'is_rtl'=>$is_rtl??false]) ?>
<footer class="form-actions task-actions">
<button class="button <?= $bookFirst ? 'secondary' : 'primary' ?>" type="submit" name="post_submit_action" value="save_only"><?= $studioIcon('check') ?><?= esc(lang('UI.settingsSave')) ?></button>
<?php if ($canBook): ?>
<button class="button <?= $bookFirst ? 'primary' : 'secondary' ?>" type="submit" name="post_submit_action" value="save_and_book"><?= $studioIcon('calendar') ?><?= esc(lang('UI.patientSaveAndBookAppointment')) ?></button>
<?php endif ?>
<a class="button secondary" href="<?= esc(workflow_cancel('patient',$return_to??null)) ?>" data-form-cancel><?= esc(lang('UI.cancel')) ?></a>
</footer>
</form>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
</div>
<?= view('patient/partials/create_form_script') ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><?= $this->endSection() ?>
