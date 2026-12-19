<?php
$doctorOnly = $doctorOnly ?? false;
$fieldErrors = $doctorOnly ? ($doctorRetry['errors'] ?? []) : (is_array(session('errors')) ? session('errors') : []);
$userValue = static fn(string $field, $default = '') => $doctorOnly
    ? ($doctorRetry['input'][$field] ?? $default) : old($field, $default);
$currentRoleId=$defaultRole??'';if($userEditing){if(!empty($editedUser->roles)&&is_array($editedUser->roles))$currentRoleId=$editedUser->roles[0]['role_id']??'';elseif(!empty($editedUser->current_role_id))$currentRoleId=$editedUser->current_role_id;}
$selectedRole = $userValue('role', $currentRoleId);
?>
<section class="form-section">
<header>
<h2>
<?= esc(lang('UserRole.personalInformation')) ?>
</h2>
<?php if($userEditing): ?>
<p>
<?= esc(lang('Studio.sharedAccountReadOnly')) ?>
</p>
<?php endif; ?>
</header>
<div class="staff-identity-grid">
<?php foreach([['first_name','firstNameRequired','text'],['last_name','lastNameRequired','text'],['email','emailRequired','email'],['phone','phone','tel'],['hire_date','hireDateRequired','date']] as [$field,$label,$type]):
    if ($doctorOnly && in_array($field, ['email','hire_date'], true)) continue; ?>
<div class="form-field">
<?php if(!$userEditing): ?><label for="<?= $field ?>">
<?= esc(lang('UserRole.'.$label)) ?>
</label><?php endif; ?>
<?php if($userEditing): ?>
<dl class="account-facts"><div><dt><?= esc(lang('UserRole.'.(['first_name'=>'firstName','last_name'=>'lastName','email'=>'email'][$field]??$label))) ?></dt><dd><?= esc($field==='hire_date'?(!empty($editedUser->hire_date)?formatDate((string)$editedUser->hire_date):lang('UserRole.na')):(($editedUser->$field??'')?:lang('UserRole.na'))) ?></dd></div></dl>
<?php else: ?>
<input type="<?= $type ?>" id="<?= $field ?>" name="<?= $field ?>" <?= isset($fieldErrors[$field])?'aria-invalid="true" aria-describedby="'.esc($field,'attr').'-error"':'' ?> value="<?= esc($userValue($field,$field==='hire_date'?date('Y-m-d'):''),'attr') ?>" <?= $field==='phone'?'':'required' ?> <?= in_array($type,['email','tel','date'],true)?'dir="ltr"':'' ?> <?= $field==='email'?'data-user-email-check data-password-targets="#password,#password_confirm" data-existing-note-target="#users-email-exists-note"':'' ?>>
<?php endif; ?>
<?= view('users/partials/field_error',['field'=>$field,'fieldErrors'=>$fieldErrors]) ?>
</div>
<?php endforeach; ?>
<?php if($userEditing): ?><div class="form-field"><dl class="account-facts"><div><dt><?= esc(lang('UserRole.department')) ?></dt><dd><?= esc($departments[$editedUser->department??'']??(($editedUser->department??'')?:lang('UserRole.na'))) ?></dd></div></dl></div><?php endif; ?>
</div>
</section>
<?php if (!$userEditing && $doctorOnly): ?>
<section class="form-section">
    <label><input type="checkbox" name="with_login" value="1" data-doctor-login <?= $userValue('with_login') === '1' ? 'checked' : '' ?>> <?= esc(lang('DoctorScheduleSettings.withLogin')) ?></label>
    <?= view('users/partials/doctor_credentials', ['optional'=>true, 'doctorRetry'=>$doctorRetry??[]]) ?>
</section>
<?php endif ?>
<?php if(!$userEditing && !$doctorOnly): ?>
<section class="form-section">
<header>
<h2>
<?= esc(lang('UserRole.accountSecurity')) ?>
</h2>
</header>
<div class="role-identity">
<?php foreach([['password','passwordRequired'],['password_confirm','confirmPasswordRequired']] as [$field,$label]): ?>
<div class="form-field">
<label for="<?= $field ?>">
<?= esc(lang('UserRole.'.$label)) ?>
</label>
<input id="<?= $field ?>" name="<?= $field ?>" type="password" <?= isset($fieldErrors[$field])?'aria-invalid="true" aria-describedby="'.esc($field,'attr').'-error"':'' ?> autocomplete="new-password" dir="ltr" required>
<?php if($field==='password'): ?>
<p id="users-email-exists-note" class="field-error hidden" role="status">
<span data-note-text>
</span>
</p>
<?php endif; ?>
<?= view('users/partials/field_error',['field'=>$field,'fieldErrors'=>$fieldErrors]) ?>
</div>
<?php endforeach; ?>
</div>
</section>
<?php endif; ?>
<?php if ($doctorOnly && count($roles) === 1): ?>
<input type="hidden" name="role" value="<?= (int) array_key_first($roles) ?>">
<?php else: ?>
<section class="form-section">
<header>
<h2>
<?= esc(lang('UserRole.roleAndPermissions')) ?>
</h2>
</header>
<div class="staff-access-grid">
<div class="form-field">
<label for="role">
<?= esc(lang('UserRole.roleRequired')) ?>
</label>
<select id="role" name="role" required data-studio-local-picker data-placeholder="<?= esc(lang('UserRole.selectRole'), 'attr') ?>" <?= isset($fieldErrors['role'])?'aria-invalid="true" aria-describedby="role-error"':'' ?>>
<option value="">
<?= esc(lang('UserRole.selectRole')) ?>
</option>
<?php foreach($roles as $key=>$role): ?>
<?php $roleId=is_array($role)?($role['id']??$key):$key;$roleName=is_array($role)?($role['name']??$roleId):$role; ?>
<option value="<?= esc($roleId,'attr') ?>" <?= (string)$selectedRole===(string)$roleId?'selected':'' ?>>
<?= esc($roleName) ?>
</option>
<?php endforeach; ?>
</select>
<small class="form-help"><?= esc(lang('DoctorScheduleSettings.roleHelp')) ?></small>
<?= view('users/partials/field_error',['field'=>'role','fieldErrors'=>$fieldErrors]) ?>
</div>
<?php if(!$userEditing && !$doctorOnly): ?>
<div class="form-field">
<label for="<?= $userEditing?'display_department':'department' ?>">
<?= esc(lang('UserRole.department')) ?>
</label>
<select id="department" name="department">
<option value="">
<?= esc(lang('UserRole.selectDepartment')) ?>
</option>
<?php foreach($departments as $key=>$department): ?>
<option value="<?= esc($key,'attr') ?>" <?= (string)old('department')===(string)$key?'selected':'' ?>>
<?= esc($department) ?>
</option>
<?php endforeach; ?>
</select>
<?= view('users/partials/field_error',['field'=>'department','fieldErrors'=>$fieldErrors]) ?>
</div>
<?php endif; ?>

</div>
</section>
<?php endif; ?>
