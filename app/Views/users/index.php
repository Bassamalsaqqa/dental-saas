<?php include APPPATH.'Views/layouts/partials/view_permissions.php'; helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-management.css') ?>?v=<?= esc(asset_version('assets/css/studio-management.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script>
<?php include APPPATH.'Views/layouts/partials/studio_icons.php';$currentUserId=(int)($current_user->id??session('user_id')??0); ?>
<header class="page-title-row">
<div>
<h1>
<?= esc(lang('UserRole.teamHeading')) ?>
</h1>
</div>
<div class="management-actions">
<?php if($v4Can('users','roles')): ?>
<a class="button secondary" href="<?= base_url('roles') ?>">
<?= esc(lang('UI.menuRoleManagement')) ?>
</a>
<?php endif; ?>
<?php if($v4Can('users','create')): ?>
<?php if (!empty($inClinic)): ?>
<a class="button secondary" href="<?= base_url('users/create?from=doctors') ?>"><?= esc(lang('DoctorScheduleSettings.addDoctor')) ?></a>
<?php endif ?>
<a class="button primary" data-native-create="users-create-dialog" href="<?= esc(workflow_context_url('users/create', $staffDirectory ?? 'users')) ?>">
<?= $studioIcon('plus') ?>
<?= esc(lang('UserRole.createNewUser')) ?>
</a>
<?php endif; ?>
</div>
</header>
<?php $managementErrors=is_array(session('errors'))?session('errors'):[];$managementValidation=session('validation');if($managementValidation instanceof \CodeIgniter\Validation\Validation)$managementErrors=array_merge($managementErrors,$managementValidation->getErrors());
$reopenStaffForm = old('source_modal') === 'studio_users_create' && $v4Can('users','create');
if (!$reopenStaffForm && (session('error') || !empty($error) || $managementErrors)): ?>
<section class="form-notice form-notice--error" role="alert">
<h2>
<?= esc(lang('Studio.checkFields')) ?>
</h2>
<?php if(session('error')||!empty($error)): ?>
<p>
<?= esc(strip_tags((string)(session('error')?:($error??'')))) ?>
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

<section class="staff-directory">
<form class="staff-filters staff-filters--users" role="search" method="get" action="<?= base_url('users') ?>">
<div class="form-field">
<label for="staff-search">
<?= esc(lang('Studio.searchRecords')) ?>
</label>
<input type="search" id="staff-search" name="search" value="<?= esc($filters['search'] ?? '', 'attr') ?>" autocomplete="off">
</div>
<div class="form-field"><label for="groupFilter"><?= esc(lang('UserRole.role')) ?></label><select id="groupFilter" name="role"><option value=""><?= esc(lang('UserRole.allRoles')) ?></option><?php foreach(($roles??[]) as $availableRole): ?><option <?= ($filters['role'] ?? 0) === (int)$availableRole['id'] ? 'selected' : '' ?> value="<?= (int)$availableRole['id'] ?>"><?= esc($availableRole['name']) ?></option><?php endforeach; ?></select></div>
<div class="form-field">
<label for="staff-status">
<?= esc(lang('UserRole.membershipStatus')) ?>
</label>
<select id="staff-status" name="status">
<option value="">
<?= esc(lang('Studio.all')) ?>
</option>
<option value="active" <?= ($filters['status'] ?? '') === 'active' ? 'selected' : '' ?>>
<?= esc(lang('UserRole.active')) ?>
</option>
<option value="inactive" <?= ($filters['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>
<?= esc(lang('UserRole.inactive')) ?>
</option>
</select>
</div>
<button class="button primary" type="submit"><?= esc(lang('Inventory.filter')) ?></button>
</form>
<div class="staff-grid-wrap"><table data-stack-records class="studio-grid staff-table" data-grid-widths="20,21,15,19,25"><thead><tr><?php foreach(['Studio.staffIdentity','Studio.contactDetails','UserRole.role','UserRole.membershipStatus','Studio.actions'] as $label): ?><th scope="col"><?= esc(lang($label)) ?></th><?php endforeach; ?></tr></thead><tbody class="staff-rows">
<?php foreach($users as $staff): ?>
<?php $name=trim(($staff->first_name??'').' '.($staff->last_name??''))?:$staff->email;$active=($staff->membership_status??'active')==='active';$globallyDisabled=(int)($staff->active??0)!==1;$self=(int)$staff->id===$currentUserId; ?>
<tr class="staff-row">
<td class="staff-person">
<?php if($v4Can('users','view')): ?>
<a class="staff-primary" href="<?= esc(workflow_context_url('users/'.(int)$staff->id)) ?>">
<?= esc($name) ?>
</a>
<?php else: ?>
<strong>
<?= esc($name) ?>
</strong>
<?php endif; ?>
</td><td class="staff-contact"><span dir="ltr">
<?= esc($staff->email) ?>
</span>
<span dir="ltr">
<?= esc($staff->phone??'') ?>
</span>
</td>
<td class="staff-role">
<span><?= esc($staff->role_name ?: lang('UserRole.noRolesAssigned')) ?></span>
</td>
<td class="staff-state">
<span class="staff-badge <?= $active?'':'inactive' ?>">
<?= esc(lang('UserRole.'.($active?'activeMembership':'inactiveMembership'))) ?>
</span>
<?php if($globallyDisabled): ?>
<span class="staff-badge inactive" title="<?= esc(lang('UserRole.globallyDisabledWarning'),'attr') ?>">
<?= esc(lang($staff->email ? 'DoctorScheduleSettings.loginOff' : 'DoctorScheduleSettings.noLogin')) ?>
</span>
<?php else: ?>
<span class="staff-badge"><?= esc(lang('UserRole.loginEnabled')) ?></span>
<?php endif; ?>
<?php if (isset($bookable[$staff->id])): ?>
<span class="staff-badge"><?= esc(lang('UserRole.bookableDoctor')) ?></span>
<?php endif ?>
</td>
<td class="staff-row-actions"><div class="management-actions">
<?php if ($v4Can('users','view')): ?>
<a class="button secondary" href="<?= esc(workflow_context_url('users/'.(int)$staff->id), 'attr') ?>"><?= esc(lang('Examination.view')) ?></a>
<?php endif ?>
<?php if ($v4Can('users','edit')): ?>
<?php $doctorProfile = $v4Can('users','view') && \App\Services\ProviderDirectoryService::isDoctorRole($staff->slug ?? '', (int)$staff->is_doctor); ?>
<a class="button secondary" href="<?= esc($self ? site_url('profile') : workflow_context_url('users/'.(int)$staff->id.($doctorProfile ? '?tab=profile' : '/edit')), 'attr') ?>"><?= esc(lang('UserRole.edit')) ?></a>
<?php endif ?>
<?php if (isset($bookable[$staff->id]) && $v4Can('appointments','create')): ?>
<a class="button secondary" href="<?= esc(workflow_context_url('appointment/create?provider_user_id='.(int)$staff->id), 'attr') ?>"><?= esc(lang('Studio.book')) ?></a>
<?php endif ?>
<?php if (!$self && ($v4Can('users','edit') || $v4Can('users','delete'))): ?>
<div class="workspace-action-menu"><?= view('components/studio_row_menu_trigger',['rowMenuLabel'=>lang('Studio.actions').': '.$name,'rowMenuId'=>'staff-menu-'.(int)$staff->id]) ?><nav id="<?= esc('staff-menu-'.(int)$staff->id,'attr') ?>" popover="auto" data-studio-menu-panel>
<?php $memberReview = $active && $v4Can('appointments','view') && $v4Can('users','view')
    ? workflow_context_url('users/'.(int)$staff->id.'?tab=profile').'#assigned-visits' : null; ?>
<?php if ($v4Can('users','edit')): ?>

<?= view('users/partials/membership_action', [
    'member' => $staff, 'memberReview'=>$memberReview,
    'change' => $active ? 'deactivate' : 'activate',
    'blocked' => $globallyDisabled && $staff->email && !$active,
    'withPrerequisite' => false,
    'returnToRoster' => false,
]) ?>
<?php endif; ?>
<?php if($v4Can('users','delete')): ?>
<?= view('users/partials/membership_action', ['member' => $staff, 'change' => 'remove', 'memberReview'=>$memberReview]) ?>
<?php endif; ?>
</nav></div>
<?php endif ?>
</div></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if (!$users && empty($error)): ?><div class="staff-empty"><?= esc(lang('Studio.noMatchingRecords')) ?></div><?php endif ?>
<?php $pageUrl = static fn($number) => base_url('users?'.http_build_query($filters + ['page'=>$number], '', '&', PHP_QUERY_RFC3986)); ?>
<footer class="staff-pagination">
<span><?= (int)($filtered ?? 0) ?> / <?= (int)$total_users ?> · <?= esc(lang('Studio.pageNumber', ['page'=>$page ?? 1])) ?></span>
<div>
<?php if (($page ?? 1) > 1): ?><a class="button secondary" href="<?= esc($pageUrl($page-1), 'attr') ?>"><?= esc(lang('Studio.previous')) ?></a><?php endif ?>
<?php if (($page ?? 1) < ($pages ?? 1)): ?><a class="button secondary" href="<?= esc($pageUrl($page+1), 'attr') ?>"><?= esc(lang('Studio.next')) ?></a><?php endif ?>
</div>
</footer>
</section>
<?= view('users/partials/studio_action_dialog') ?>
<?php if($v4Can('users','create')): ?><?= view('components/studio_native_create_dialog',['studioIcon'=>$studioIcon,'tenantCreate'=>true,'createId'=>'users-create-dialog','createFormId'=>'users-create-form','createUserForm'=>true,'createTitle'=>lang('UserRole.createNewUser'),'createAction'=>base_url('users/store'),'createSource'=>'studio_users_create','createReturn'=>$staffDirectory ?? 'users','createFields'=>'users/partials/studio_form','createData'=>['doctorOnly'=>false,'userEditing'=>false,'editedUser'=>null,'roles'=>$roles??[],'roleReviews'=>$roleReviews??[],'doctorDuties'=>$doctorDuties??[],'roleChoices'=>$roleChoices??[],'multipleRoles'=>$multipleRoles??false,'departments'=>$departments??[]],'createFullPage'=>workflow_context_url('users/create', $staffDirectory ?? 'users'),'createSubmit'=>lang('UserRole.createUser')]) ?><?= view('components/email_check_script',['emailCheckUrl'=>base_url('users/check-email')]) ?><?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-management.js') ?>?v=<?= esc(asset_version('assets/js/studio-management.js')) ?>" defer>
</script>
<?= $this->endSection() ?>
