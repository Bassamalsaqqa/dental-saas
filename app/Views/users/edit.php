<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-management.css') ?>?v=<?= esc(asset_version('assets/css/studio-management.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$userEditing = true;
$canViewUsers = has_permission('users', 'view');
$backUrl = $canViewUsers ? workflow_back('users', $return_to ?? null) : base_url('profile');
$loginDisabled = !empty($is_globally_disabled) && empty($credentiallessDoctor);
?>
<header class="page-title-row">
<div>
<h1>
<?= esc(lang('UserRole.'.($userEditing?'editUser':'createNewUser'))) ?>
</h1>
</div>
<a href="<?= esc($backUrl) ?>" class="button secondary">
<?= esc(lang($canViewUsers ? 'UserRole.backToUsers' : 'Studio.back')) ?>
</a>
</header>
<?php $managementErrors=is_array(session('errors'))?session('errors'):[];$managementValidation=session('validation');if($managementValidation instanceof \CodeIgniter\Validation\Validation)$managementErrors=array_merge($managementErrors,$managementValidation->getErrors());if(session('error')||$managementErrors): ?>
<section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus>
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

<?php require __DIR__.'/partials/assigned_visits.php'; ?>
<form action="<?= base_url($userEditing?'users/'.(int)$edited_user->id.'/update':'users/store') ?>" method="POST" class="studio-form" <?= $userEditing?'':'data-user-create-form' ?>>
<?= csrf_field() ?>
<?= view('components/studio_context') ?>
<?php if ($userEditing): ?>
<input type="hidden" name="record_revision" value="<?= esc($edited_user->membership_revision ?? '', 'attr') ?>">
<?php endif ?>
<?php if(!empty($return_to)): ?>
<input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>">
<?php endif; ?>
<?= view('users/partials/studio_form',['doctorOnly'=>false,'userEditing'=>$userEditing,'editedUser'=>$userEditing?$edited_user:null,'roles'=>$roles??[],'roleReviews'=>$roleReviews??[],'doctorDuties'=>$doctorDuties??[],'roleChoices'=>$roleChoices??[],'multipleRoles'=>$multipleRoles??false,'departments'=>$departments??[]]) ?>
<footer class="form-actions">
<a href="<?= esc($backUrl) ?>" class="button secondary">
<?= esc(lang('UserRole.cancel')) ?>
</a>
<button type="submit" class="button primary">
<?= esc(lang('UserRole.'.($userEditing?'updateUser':'createUser'))) ?>
</button>
</footer>
</form>
<?php if(!$userEditing): ?>
<?= view('components/email_check_script',['emailCheckUrl'=>base_url('users/check-email')]) ?>
<?php endif; ?>
<?php if(has_permission('users','edit')): $membershipActive=($membership_status??'inactive')==='active'; ?>
<section class="form-section">
<header><h2><?= esc(lang('UserRole.statusRequired')) ?></h2></header>
<p class="staff-badge <?= $membershipActive?'':'inactive' ?>"><?= esc(lang('UserRole.'.($membershipActive?'activeMembership':'inactiveMembership'))) ?></p>
<?php if ($loginDisabled): ?>
<p id="login-prerequisite"><?= esc(lang($membershipActive ? 'UserRole.globallyDisabled' : (!empty($rosterReturn) ? 'UserRole.rosterReturn' : 'UserRole.globallyDisabledWarning'))) ?></p>
<?php endif; ?>
<?= view('users/partials/membership_action', [
    'member' => $edited_user,
    'change' => $membershipActive ? 'deactivate' : 'activate',
    'blocked' => $loginDisabled && !$membershipActive,
    'withPrerequisite' => $loginDisabled && !$membershipActive,
    'returnToRoster' => !empty($rosterReturn),
]) ?>
</section>
<?= view('users/partials/studio_action_dialog') ?>
<script src="<?= base_url('assets/js/studio-management.js') ?>?v=<?= esc(asset_version('assets/js/studio-management.js')) ?>" defer></script>
<?php endif; ?>
<?= $this->endSection() ?>
