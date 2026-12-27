<?php helper(['asset', 'clinic_label']);include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-platform-account.css') ?>?v=<?= esc(asset_version('assets/css/studio-platform-account.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-platform-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-platform-directory.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $accountId=(int)$userProfile['id'];$accountName=trim(($userProfile['first_name']??'').' '.($userProfile['last_name']??''))?:($userProfile['email']??('#'.$accountId));$accountActive=(int)($userProfile['active']??0)===1;$memberships=is_array($memberships??null)?$memberships:[];$roleOptions=is_array($rolesByClinic??null)?$rolesByClinic:[];$adminStateLabel=static function(array $info){if(($info['state_label']??'')==='User Missing')return lang('UI.clinicAdminStateUserMissing');$keys=['healthy'=>'clinicAdminStateHealthy','disabled_user'=>'clinicAdminStateDisabled','inactive_membership'=>'clinicAdminStateInactiveMembership','missing_authority'=>'clinicAdminStateMissingAuthority','unassigned'=>'clinicAdminStateUnassigned'];return isset($keys[$info['state']??''])?lang('UI.'.$keys[$info['state']]):($info['state_label']??lang('ActivityLog.notAvailable'));}; ?>
<?php $adminReviews = $adminReviews ?? [];
$restoreForm=static function(int $clinicId) use ($accountId, $adminReviews):void { ?>
<p>
<?= esc(lang('UI.clinicAdminRestoreHelp')) ?>
</p>
<form class="studio-form" action="<?= base_url('controlplane/users/'.$accountId.'/admin/restore') ?>" method="dialog" data-account-confirm="<?= esc(lang('UI.clinicAdminConfirmRestore'),'attr') ?>">
<?= csrf_field() ?>
<input type="hidden" name="clinic_id" value="<?= $clinicId ?>">
<input type="hidden" name="record_revision" value="<?= esc($adminReviews[$clinicId][$accountId] ?? '', 'attr') ?>">
<input type="hidden" name="expected_designated_admin_id" value="<?= $accountId ?>">
<div class="form-field">
<label for="restore-reason-<?= $clinicId ?>">
<?= esc(lang('UI.clinicAdminReason')) ?>
</label>
<input type="text" id="restore-reason-<?= $clinicId ?>" name="reason">
</div>
<p class="form-notice" role="status" data-review-unavailable><?= esc(lang('UI.adminReviewUnavailable')) ?></p>
<button class="button primary" type="submit" disabled data-review-enable>
<?= esc(lang('UI.restoreAuthority')) ?>
</button>
</form>
<?php }; ?>
<header class="page-title-row">
<h1>
<?= esc($accountName) ?>
</h1>
<a class="button secondary" href="<?= base_url('controlplane/users') ?>">
<?= esc(lang('Studio.back')) ?>
</a>
</header>
<?php if (!empty($platformOutcome['error'])): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc($platformOutcome['error']) ?></p>
    <?php if (!empty($platformOutcome['reviewClinic'])):
        $reviewClinic = (int) $platformOutcome['reviewClinic'];
        $currentLink = array_column($memberships, 'id', 'clinic_id')[$reviewClinic] ?? null;
        $canAdd = in_array($reviewClinic, array_map('intval', array_column($assignableClinics ?? [], 'id')), true);
        if ($currentLink || $canAdd): ?>
        <button class="button secondary" type="button" data-dialog="<?= $currentLink ? 'membership-'.(int) $currentLink : 'platform-membership-add' ?>">
            <?= esc(lang('Studio.recordReviewNow')) ?>
        </button>
    <?php endif; endif ?>
<?php elseif (!isset($platformOutcome) && (session('error') || session('info'))): ?>
    <p class="form-notice <?= session('error') ? 'form-notice--error' : '' ?>" role="<?= session('error') ? 'alert' : 'status' ?>">
        <?= esc(session('error') ?: session('info')) ?>
    </p>
<?php endif ?>
<div class="platform-account-layout">
<section class="form-section platform-account-identity">
<header>
<h2>
<?= esc(lang('Studio.platformAccountIdentity')) ?>
</h2>
<span class="platform-directory-status platform-directory-status--<?= $accountActive?'active':'inactive' ?>">
<?= esc(lang(($accountReviews['has_login'] ?? true) ? ($accountActive ? 'Studio.platformLoginActive' : 'Studio.platformLoginInactive') : 'DoctorScheduleSettings.noLogin')) ?>
</span>
</header>
<dl>
<?php foreach(['platformAccountId'=>'#'.$accountId,'platformEmail'=>$userProfile['email']??'','platformPhone'=>$userProfile['phone']??'','platformCreatedAt'=>!empty($userProfile['created_on'])?date('Y-m-d',(int)$userProfile['created_on']):''] as $label=>$value): ?>
<div>
<dt>
<?= esc(lang('Studio.'.$label)) ?>
</dt>
<dd>
<?= esc($value?:lang('ActivityLog.notAvailable')) ?>
</dd>
</div>
<?php endforeach; ?>
</dl>
<h3>
<?= esc(lang('Studio.platformGlobalRoles')) ?>
</h3>
<div class="platform-account-global-roles">
<?php foreach(($accountReviews['global_roles'] ?? []) as $roleName): ?>
<span>
<?= esc($roleName) ?>
</span>
<?php endforeach; ?>
<?php if(empty($accountReviews['global_roles'])): ?>
<p>
<?= esc(lang('Studio.platformNoGlobalRoles')) ?>
</p>
<?php endif; ?>
</div>
<p class="platform-account-scope">
<?= esc(lang('Studio.platformRoleScope')) ?>
</p>
</section>
<section class="form-section platform-account-memberships">
<header class="platform-account-heading">
<div>
<h2>
<?= esc(lang('Studio.platformMemberships')) ?>
</h2>
<p>
<?= count($memberships) + count($unavailableClinics ?? []) ?> <?= esc(lang('Studio.platformLinkedClinics')) ?>
</p>
</div>
<button class="button primary" type="button" data-dialog="platform-membership-add">
<?= $studioIcon('plus') ?>
<?= esc(lang('Studio.platformAddMembership')) ?>
</button>
</header>
<?php foreach($restoreClinics??[] as $clinicId=>$clinic): ?>
<button class="button secondary" type="button" data-dialog="restore-clinic-<?= $clinicId ?>">
<?= esc(lang('UI.restoreAuthority')) ?> · <?= esc(clinic_review_label($clinicId, $clinic['name'])) ?>
</button>
<dialog class="platform-directory-review platform-membership-review" id="restore-clinic-<?= $clinicId ?>" aria-labelledby="restore-title-<?= $clinicId ?>">
<header>
<h2 id="restore-title-<?= $clinicId ?>"><?= esc(clinic_review_label($clinicId, $clinic['name'])) ?></h2>
<button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<div class="platform-directory-review-body">
<section class="platform-membership-operation">
<h3><?= esc(lang('UI.clinicAdminTitle')) ?></h3>
<?php foreach($clinic['issue_codes'] as $issue): ?>
<p><?= esc(lang('UI.'.$issue)) ?></p>
<?php endforeach; ?>
<?php $restoreForm($clinicId); ?>
</section>
</div>
</dialog>
<?php endforeach; ?>
<?php if ($memberships): ?>
<table class="studio-grid" data-stack-records data-grid-widths="28,19,20,21,12" aria-label="<?= esc(lang('Studio.platformMemberships'),'attr') ?>">
<thead>
<tr>
<?php foreach(['platformClinic','platformJoinedAt','platformClinicRole','platformAdministrator','actions'] as $label): ?>
<th scope="col">
<?= esc(lang('Studio.'.$label)) ?>
</th>
<?php endforeach; ?>
</tr>
</thead>
<tbody>
<?php foreach($memberships as $membership):
$repair = $accountActive && !empty($membership['is_designated_admin']) && empty($membership['admin_is_healthy']); ?>
<tr data-membership-dialog="membership-<?= (int)$membership['id'] ?>">
<td>
<a href="<?= base_url('controlplane/clinics/'.(int)$membership['clinic_id']) ?>">
<?= esc($membership['clinic_name']) ?>
</a>
<small>#<?= (int)$membership['clinic_id'] ?>
</small>
</td>
<td>
<?= esc($membership['created_at']??'') ?>
</td>
<td>
<?= esc($membership['role_name']??'') ?>
<?php foreach ($accountActive ? ($membership['effectiveExtras'] ?? []) : [] as $name): ?> · <bdi><?= esc($name) ?></bdi><?php endforeach ?>
</td>
<td>
<?= esc(!empty($membership['is_designated_admin'])&& !empty($membership['admin_is_healthy'])?lang('UI.primaryAdmin'):(!empty($membership['is_fallback_candidate'])?lang('UI.legacyAdminCandidate'):$adminStateLabel($membership['admin_info']??[]))) ?>
</td>
<td>
<button class="button secondary" type="button" data-dialog="membership-<?= (int)$membership['id'] ?>">
<?= esc(lang('Studio.actions')) ?>
<?php if ($repair): ?> · <?= esc(clinic_review_label((int) $membership['clinic_id'], $membership['clinic_name'])) ?><?php endif; ?>
</button>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif ?>
<?php if (!empty($unavailableClinics)): ?>
<h3><?= esc(lang('UserRole.unavailableClinics')) ?></h3>
<ul>
<?php foreach ($unavailableClinics as $clinic): ?>
<li>
<a href="<?= base_url('controlplane/clinics/'.(int) $clinic['id']) ?>"><?= esc(clinic_review_label((int) $clinic['id'], $clinic['name'])) ?></a>
 · <?= esc(lang($clinic['status'] === 'suspended' ? 'Studio.platformStatus_suspended' : 'Studio.platformStatus_inactive')) ?>
</li>
<?php endforeach ?>
</ul>
<?php elseif (!$memberships): ?>
<p class="platform-account-empty">
<?= esc(lang('Studio.platformNoMemberships')) ?>
</p>
<?php endif; ?>
</section>
</div>
<section id="account-access" class="form-section platform-account-access" tabindex="-1" aria-labelledby="account-access-title">
<header>
<h2 id="account-access-title">
<?= esc(lang('Studio.platformAccountAccess')) ?>
</h2>
</header>
<div class="platform-account-access-actions">
<?php if (!empty($accountReviews['toggle']) && $accountId !== (int) session('user_id')):
    $accessLabel = lang(!empty($userProfile['active']) ? 'Studio.platformDisableAccount' : 'Studio.platformEnableAccount');
    $effect = lang($accountActive ? 'Studio.platformDisableHelp' : 'Studio.platformEnableHelp');
    if (!empty($accountReviews['restores_platform_access'])) $effect .= ' ' . lang('PlatformAccount.restoreAccess');
    if (!empty($accountReviews['platform_access'])) $effect .= ' ' . lang('PlatformAccount.disableAccess');
?>
<form data-account-effect="<?= esc($effect, 'attr') ?>"
      action="<?= base_url('controlplane/users/'.$accountId.'/toggle-status') ?>" method="post" data-account-confirm="<?= esc($accessLabel, 'attr') ?>">
<?= csrf_field() ?>
<input type="hidden" name="account_review" value="<?= esc($accountReviews['toggle'] ?? '', 'attr') ?>">
<input name="expected_active" type="hidden" value="<?= (int) $userProfile['active'] ?>">
<button class="button secondary" type="submit">
<?= esc($accessLabel) ?>
</button>
</form>
<?php endif ?>
<?php if (!empty($accountReviews['password'])): ?>
<button class="button secondary" type="button" data-dialog="passwordResetModal">
<?= esc(lang('Studio.platformResetPassword')) ?>
</button>
<?php endif ?>
<span>
<?= esc(lang('IonAuth.delete_disabled_label')) ?>
</span>
</div>
<p>
<?= esc(lang(($accountReviews['has_login'] ?? true) ? 'IonAuth.delete_history_protected' : 'PlatformAccount.noLoginHelp')) ?>
</p>
</section>
<?php foreach($memberships as $membership):$membershipId=(int)$membership['id'];$clinicId=(int)$membership['clinic_id'];$adminInfo=$membership['admin_info']??[];$designated=!empty($membership['is_designated_admin']);$healthy=!empty($membership['admin_is_healthy']);$fallback=!empty($membership['is_fallback_candidate']);$currentAdmin=(int)($adminInfo['admin_user']['id']??0);$replacement=!$fallback&&!empty($adminInfo['has_admin'])&&$currentAdmin>0;$available=$roleOptions[$clinicId]??[];$currentRoleAvailable=in_array((int)$membership['role_id'],array_map(static fn($role)=>(int)$role['id'],$available),true); ?>
<dialog class="platform-directory-review platform-membership-review" id="membership-<?= $membershipId ?>" aria-labelledby="membership-title-<?= $membershipId ?>">
<header>
<div>
<h2 id="membership-title-<?= $membershipId ?>">
<?= esc(clinic_review_label($clinicId, $membership['clinic_name'])) ?>
</h2>
<p> <?= esc($membership['role_name']??'') ?>
</p>
</div>
<button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<div class="platform-directory-review-body">
<a class="button secondary" href="<?= base_url('controlplane/clinics/'.$clinicId) ?>">
<?= esc(lang('Studio.platformOpenClinic')) ?>
</a>
<section class="platform-membership-operation">
<h3>
<?= esc(lang('Studio.platformClinicRole')) ?>
</h3>
<form class="studio-form" method="post" action="<?= base_url('controlplane/users/'.$accountId.'/memberships/'.$membershipId.'/update-role') ?>" data-account-confirm="<?= esc(lang('Studio.platformUpdateMembershipRole'),'attr') ?>">
<input type="hidden" name="record_revision" value="<?= esc($membership['revision'] ?? '', 'attr') ?>">
<?= csrf_field() ?>
<div class="form-field">
<input type="hidden" name="role_reviews" value="<?= esc(json_encode(array_intersect_key(
    $roleReviews ?? [], array_column($available, null, 'id')
), JSON_THROW_ON_ERROR), 'attr') ?>">
<label for="membership-role-<?= $membershipId ?>">
<?= esc(lang('Studio.platformClinicRole')) ?>
</label>
<select id="membership-role-<?= $membershipId ?>" name="role_id" required
        <?= count($available) > 8 ? 'data-studio-local-picker data-page-size="12"' : '' ?>
        data-placeholder="<?= esc(lang('UserRole.selectRole'),'attr') ?>"
        data-clear-label="<?= esc(lang('Studio.clear'),'attr') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'),'attr') ?>">
<?php if(!$currentRoleAvailable): ?>
<option value="" selected disabled>
<?= esc($membership['role_name']??lang('ActivityLog.notAvailable')) ?> · <?= esc(lang('Studio.platformRoleUnavailable')) ?>
</option>
<?php endif; ?>
<?php foreach($available as $role): ?>
<option value="<?= (int)$role['id'] ?>" <?= (int)$membership['role_id']===(int)$role['id']?'selected':'' ?>>
<?= esc($role['name']) ?>
</option>
<?php endforeach; ?>
</select>
</div>
<?php if (!empty($membership['extraNames']) || !empty($membership['hiddenExtras'])): ?>
<fieldset>
    <legend><?= esc(lang('UserRole.additionalRolesReview')) ?></legend>
    <?php foreach ($membership['extraNames'] as $name): ?><p><bdi><?= esc($name) ?></bdi></p><?php endforeach ?>
    <?php if ($membership['hiddenExtras']): ?>
        <p><?= esc(lang('UserRole.hiddenExtras')) ?></p>
    <?php elseif (!empty($userProfile['email'])): ?>
        <label class="button secondary"><input required type="radio" data-review-label="<?= esc(lang('UserRole.additionalRolesReview'),'attr') ?>" name="extra_intent" value="keep"> <?= esc(lang('UserRole.keepExtras')) ?></label>
    <?php endif ?>
    <label class="button secondary"><input required type="radio" data-review-label="<?= esc(lang('UserRole.additionalRolesReview'),'attr') ?>" name="extra_intent" value="clear"> <?= esc(lang('UserRole.clearExtras')) ?></label>
    <p class="form-help"><?= esc(lang('UserRole.doctorLimit')) ?></p>
    <p class="form-help"><?= esc(lang('UserRole.accessLimits')) ?></p>
</fieldset>
<?php endif ?>
<p><?= esc(lang('Studio.platformAccountConfirmHelp')) ?></p>
<button class="button primary" type="submit" <?= !$available?'disabled':'' ?>>
<?= esc(lang('Studio.platformUpdateMembershipRole')) ?>
</button>
</form>
</section>
<section class="platform-membership-operation">
<h3>
<?= esc(lang('UI.clinicAdminTitle')) ?>
</h3>
<p>
<?= esc($adminStateLabel($adminInfo)) ?>
</p>
<?php if(!empty($adminInfo['account_missing'])): ?>
<p class="platform-account-notice"><?= esc(lang('UI.clinicAdminIssueUserMissing')) ?></p>
<?php elseif($designated&&$healthy): ?>
<p class="platform-account-notice">
<?= esc(lang('UI.primaryAdmin')) ?>
</p>
<?php elseif(!$accountActive): ?>
<p class="platform-account-notice">
<?= esc(lang('UI.accountInactive')) ?>
</p>
<?php elseif($designated): ?>
<?php $restoreForm($clinicId); ?>
<?php else: ?>
<form class="studio-form" action="<?= base_url('controlplane/users/'.$accountId.'/admin/designate') ?>" method="dialog" data-fallback="<?= (int)$fallback ?>" data-account-confirm="<?= esc(lang($fallback?'UI.confirmDesignation':($replacement?'UI.clinicAdminConfirmReplace':'UI.clinicAdminConfirmAssign')),'attr') ?>">
<?= csrf_field() ?>
<input type="hidden" name="clinic_id" value="<?= $clinicId ?>">
<input type="hidden" name="record_revision" value="<?= esc($adminReviews[$clinicId][$accountId] ?? '', 'attr') ?>">
<input type="hidden" name="expected_admin_id" value="<?= $replacement?$currentAdmin:'' ?>">
<?php if($replacement): ?>
<div class="platform-account-notice">
<strong>
<?= esc(lang('UI.currentAdministratorLabel')) ?>
</strong>
<p>
<span data-outgoing><?= esc(clinic_review_label($currentAdmin, $adminInfo['admin_name']??$adminInfo['admin_email']??'')) ?></span> · <?= esc($adminInfo['admin_email']??'') ?>
</p>
</div>
<fieldset class="platform-previous-admin">
<legend>
<?= esc(lang('Studio.platformPreviousAdminAction')) ?>
</legend>
<?php $previousActions = empty($adminInfo['membership'])
    ? ['keep_role' => 'clinicAdminKeepAbsent']
    : ['demote_to_staff'=>'clinicAdminDemotePrevious','keep_role'=>'clinicAdminKeepRolePrevious','deactivate_membership'=>'clinicAdminDeactivateMembershipPrevious'];
if (!empty($adminInfo['roster_only']) && !empty($adminInfo['membership'])):
    unset($previousActions['demote_to_staff']); ?>
<p class="platform-account-notice"><?= esc(lang('UI.clinicAdminCode_roster_only_demotion')) ?></p>
<?php endif; foreach ($previousActions as $value=>$key): ?>
<label>
<input type="radio" name="previous_admin_action" value="<?= $value ?>" required <?= count($previousActions) === 1 ? 'checked' : '' ?>>
<span>
<?= esc(lang('UI.'.$key)) ?>
</span>
</label>
<?php endforeach; ?>
</fieldset>
<?php endif; ?>
<div class="form-field">
<label for="designate-reason-<?= $membershipId ?>">
<?= esc(lang('UI.clinicAdminReason')) ?>
</label>
<input type="text" id="designate-reason-<?= $membershipId ?>" name="reason">
</div>
<p class="form-notice" role="status" data-review-unavailable><?= esc(lang('UI.adminReviewUnavailable')) ?></p>
<button class="button primary" type="submit" disabled data-review-enable>
<?= esc(lang($fallback?'UI.confirmDesignation':'UI.makeAdministrator')) ?>
</button>
</form>
<?php endif; ?>
</section>
<section class="platform-membership-operation">
<h3>
<?= esc(lang('Studio.platformRemoveMembership')) ?>
</h3>
<p>
<?= esc(lang('Studio.platformRemoveMembershipHelp')) ?>
</p>
<form method="post" action="<?= base_url('controlplane/users/'.$accountId.'/memberships/'.$membershipId.'/remove') ?>" data-account-confirm="<?= esc(lang('Studio.platformRemoveMembership'),'attr') ?>"
      data-account-effect="<?= esc(lang('Studio.platformRemoveMembershipHelp'), 'attr') ?>">
<input type="hidden" name="record_revision" value="<?= esc($membership['revision'] ?? '', 'attr') ?>">
<?= csrf_field() ?>
<button class="button destructive" type="submit">
<?= esc(lang('Studio.platformRemoveMembership')) ?>
</button>
</form>
</section>
</div>
</dialog>
<?php endforeach; ?>
<dialog class="help-dialog" id="platform-membership-add" aria-labelledby="membership-add-title">
<header>
<h2 id="membership-add-title">
<?= esc(lang('Studio.platformAddMembership')) ?>
</h2>
<button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<form class="studio-form platform-account-dialog-form" method="post" action="<?= base_url('controlplane/users/'.$accountId.'/memberships/add') ?>" data-account-confirm="<?= esc(lang('Studio.platformAddMembership'),'attr') ?>">
<?= csrf_field() ?>
<div class="form-field">
<input type="hidden" name="record_revision" value="">
<input type="hidden" name="role_reviews" value="<?= esc(json_encode(array_intersect_key(
    $roleReviews ?? [], array_column($assignableRoles ?? [], null, 'id')
), JSON_THROW_ON_ERROR), 'attr') ?>">
<label for="addMembershipClinic">
<?= esc(lang('Studio.platformClinic')) ?>
</label>
<select id="addMembershipClinic" name="clinic_id" required
        <?= count($assignableClinics ?? []) > 8 ? 'data-studio-local-picker data-page-size="20"' : '' ?>
        data-placeholder="<?= esc(lang('Studio.platformClinicPicker'),'attr') ?>"
        data-clear-label="<?= esc(lang('Studio.clear'),'attr') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'),'attr') ?>">
<option value="">
<?= esc(lang('Studio.chooseOption')) ?>
</option>
<?php foreach(($assignableClinics??[]) as $clinic): ?>
<option value="<?= (int)$clinic['id'] ?>" data-revision="<?= esc($clinic['revision'] ?? '', 'attr') ?>"
    <?= ($platformOutcome['reviewClinic'] ?? null) === (int) $clinic['id'] ? 'selected' : '' ?>>
<?= esc($clinic['name']) ?> · &#x2066;#<?= (int)$clinic['id'] ?>&#x2069;<?= !empty($clinic['returning']) ? ' · '.esc(lang('UserRole.inactiveMembership')) : '' ?>
</option>
<?php endforeach; ?>
</select>
</div>
<div class="form-field">
<label for="addMembershipRole">
<?= esc(lang('Studio.platformClinicRole')) ?>
</label>
<select id="addMembershipRole" name="role_id" disabled required data-studio-local-picker data-page-size="12"
        data-placeholder="<?= esc(lang('UserRole.selectRole'),'attr') ?>"
        data-clear-label="<?= esc(lang('Studio.clear'),'attr') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'),'attr') ?>">
<option value="">
<?= esc(lang('Studio.chooseOption')) ?>
</option>
</select>
</div>
<p><?= esc(lang('Studio.platformAccountConfirmHelp')) ?></p>
<button class="button primary" type="submit">
<?= esc(lang('Studio.platformAddMembership')) ?>
</button>
</form>
</dialog>
<?php if (!empty($accountReviews['password'])): ?>
<dialog class="help-dialog" id="passwordResetModal" aria-labelledby="password-reset-title">
<header>
<h2 id="password-reset-title">
<?= esc(lang('Studio.platformResetPassword')) ?>
</h2>
<button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<form data-account-effect="<?= esc(lang('Studio.pcPasswordScope'), 'attr') ?>" class="studio-form platform-account-dialog-form" action="<?= base_url('controlplane/users/'.$accountId.'/reset-password') ?>" method="post" data-account-confirm="<?= esc(lang('Studio.platformResetPassword'),'attr') ?>">
<?= csrf_field() ?>
<input type="hidden" name="account_review" value="<?= esc($accountReviews['password'] ?? '', 'attr') ?>">
<p><bdi><?= esc($accountName) ?></bdi> · <bdi dir="ltr">#<?= $accountId ?></bdi> · <bdi dir="ltr"><?= esc($userProfile['email'] ?? '') ?></bdi></p>
<p class="form-notice"><?= esc(lang('Studio.pcPasswordScope')) ?></p>
<div class="form-field">
<label for="account-new-password">
<?= esc(lang('Studio.platformNewPassword')) ?>
</label>
<input id="account-new-password" type="password" name="password" required minlength="8" autocomplete="new-password">
</div>
<button class="button primary" type="submit">
<?= esc(lang('Studio.platformResetPassword')) ?>
</button>
</form>
</dialog>
<?php endif ?>
<dialog class="help-dialog" id="platform-account-confirm" aria-labelledby="account-confirm-title">
<header>
<h2 id="account-confirm-title">
</h2>
<button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<div class="platform-account-confirm-body">
<dl>
</dl>
</div>
<footer class="platform-account-dialog-actions">
<button class="button secondary" type="button" data-close>
<?= esc(lang('Studio.cancel')) ?>
</button>
<button class="button primary" type="button" data-account-proceed>
<?= esc(lang('Studio.confirm')) ?>
</button>
</footer>
</dialog>
<?php $reviewAccount=clinic_review_label($accountId,$accountName); include APPPATH.'Views/control_plane/admin_review.php'; ?>
<script id="platform-account-config" type="application/json">
<?= json_encode(['roles'=>$assignableRoles ?? [],'hidden'=>lang('Studio.pcHiddenPassword'),'effect'=>lang('UI.adminReviewEffect'),'choose'=>lang('Studio.chooseOption'),'account'=>$accountName . ' · #' . $accountId . ' · ' . ($userProfile['email'] ?? ''),'labels'=>['account'=>lang('Studio.platformAccountIdentity'),'clinic_id'=>lang('Studio.platformClinic'),'role_id'=>lang('Studio.platformClinicRole'),'previous_admin_action'=>lang('Studio.platformPreviousAdminAction'),'reason'=>lang('UI.clinicAdminReason')]],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?>
</script>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-platform-account.js') ?>?v=<?= esc(asset_version('assets/js/studio-platform-account.js')) ?>" defer>
</script>
<?= $this->endSection() ?>
