<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-management.css') ?>?v=<?= esc(asset_version('assets/css/studio-management.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-management.js') ?>?v=<?= esc(asset_version('assets/js/studio-management.js')) ?>" defer></script>
<?php $userEditing=false; $doctorOnly=$doctorOnly??$fromHours;
$back = $fromHours ? base_url('settings?tab=hours') : workflow_back('users',$return_to??null); ?>
<header class="page-title-row">
<div>
<h1>
<?= esc($title) ?>
</h1>
</div>
<a href="<?= esc($back,'attr') ?>" class="button secondary">
<?= esc(lang($fromHours ? 'DoctorScheduleSettings.pageTitle' : 'UserRole.backToUsers')) ?>
</a>
</header>
<?php $managementErrors=is_array(session('errors'))?session('errors'):[];$managementValidation=session('validation');if($managementValidation instanceof \CodeIgniter\Validation\Validation)$managementErrors=array_merge($managementErrors,$managementValidation->getErrors());if(session('error')||$managementErrors): ?>
<section class="form-notice form-notice--error" role="alert">
<h2>
<?= esc(lang('Studio.checkFields')) ?>
</h2>
<?php if(session('error')): ?>
<p>
<?= esc(strip_tags((string)session('error'))) ?>
</p>
<?php endif; ?>
<ul>
<?php foreach($managementErrors as $field=>$error): ?>
<li>
<a href="#<?= esc($field,'attr') ?>">
<?= esc($error) ?>
</a>
</li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>

<?php if ($doctorOnly && !$roles): ?>
<p class="form-notice" role="status"><?= esc(lang('DoctorScheduleSettings.noDoctorRole')) ?></p>
<?php else: ?>
<form action="<?= base_url($userEditing?'users/'.(int)$user->id.'/update':'users/store') ?>" method="POST" class="studio-form" <?= $doctorOnly?'':'data-user-create-form' ?>>
<?= csrf_field() ?>
<?php if ($fromHours): ?>
<input type="hidden" name="from" value="hours">
<?php elseif ($doctorOnly): ?>
<input type="hidden" name="from" value="doctors">
<?php elseif(!empty($return_to)): ?>
<input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>">
<?php endif; ?>
<?= view('users/partials/studio_form',['doctorOnly'=>$doctorOnly,'userEditing'=>$userEditing,'editedUser'=>$userEditing?$user:null,'defaultRole'=>$defaultRole,'roles'=>$roles??[],'departments'=>$departments??[]]) ?>
<footer class="form-actions">
<a href="<?= esc($back,'attr') ?>" class="button secondary">
<?= esc(lang('UserRole.cancel')) ?>
</a>
<button type="submit" class="button primary">
<?= esc(lang($doctorOnly ? 'DoctorScheduleSettings.addDoctor' : 'UserRole.createUser')) ?>
</button>
</footer>
</form>
<?php if(!$doctorOnly): ?>
<?= view('components/email_check_script',['emailCheckUrl'=>base_url('users/check-email')]) ?>
<?php endif; ?>
<?php endif ?>
<?= $this->endSection() ?>
