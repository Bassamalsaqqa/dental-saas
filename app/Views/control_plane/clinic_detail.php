<?php helper(['asset', 'clinic_label']);$cl=static fn($key)=>esc(lang('Studio.pc'.$key));$clinicState=static function($value){$key='Studio.pcState_'.$value;$label=lang($key);return esc($label===$key?$value:$label);};
$admin_info=$admin_info??[];$subscription=$subscription??null;$clinicRoute='controlplane/clinics/'.(int)$clinic['id'];

$adminStateLabel=!empty($admin_info['is_fallback'])?lang('UI.legacyAdminCandidate'):lang('UI.'.(['healthy'=>'clinicAdminHealthy','disabled_user'=>'clinicAdminDisabledUser','inactive_membership'=>'clinicAdminInactiveMembership','missing_authority'=>'clinicAdminMissingAuthority'][$admin_info['status']??'']??'clinicAdminUnassigned'));
$missingAdminAccount = !empty($admin_info['account_missing']);
if ($missingAdminAccount) $adminStateLabel = lang('UI.clinicAdminStateUserMissing');
$restoreLabel = esc(clinic_review_label((int) $clinic['id'], $clinic['name']));
$clinicForm=static function($action,$title)use($cl){echo '<form class="studio-form clinic-operation-form" action="'.base_url($action).'" method="'.(str_contains($action, '/admin/') ? 'dialog' : 'post').'" data-clinic-review>
'.($title === null ? '' : '<h3>'.$title.'</h3>').csrf_field();};
$clinicEnd=static function($label,$disabled=false,$admin=false){
if ($admin && !$disabled) {
    echo '<p class="form-notice" role="status" data-review-unavailable>'.esc(lang('UI.adminReviewUnavailable')).'</p>';
}
echo '<footer>
<button class="button primary" type="submit" '.($disabled?'disabled':($admin?'disabled data-review-enable':'')).'>'.$label.'</button>
</footer>
</form>';};
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-platform-clinic.css') ?>?v=<?= esc(asset_version('assets/css/studio-platform-clinic.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header id="clinic-support" class="page-title-row clinic-heading">
    <div>
        <a class="clinic-back" href="<?= base_url('controlplane/clinics') ?>"><?= $cl('Clinics') ?></a>
        <h1><bdi><?= esc($clinic['name']) ?></bdi></h1>
        <p><?= $clinicState($clinic['status'] ?? 'inactive') ?></p>
        <p><bdi><?= esc($plan_name ?? '—') ?></bdi> · <?= esc($subscription_summary ?? '—') ?>
            <?php if (!empty($subscription['end_at'])): ?>
                · <?= $cl('End') ?> <bdi dir="ltr"><?= esc($subscription['end_at']) ?> UTC</bdi>
            <?php endif ?>
        </p>
        <p><?= $cl('ActiveTeam') ?> <bdi><?= isset($staffCount) ? (int)$staffCount : '—' ?></bdi>
            · <?= $cl('Doctors') ?> <bdi><?= isset($doctorCount) ? (int)$doctorCount : '—' ?></bdi>
        </p>
        <details>
            <summary><?= $cl('Identity') ?></summary>
            <bdi dir="ltr">#<?= (int) $clinic['id'] ?></bdi>
            <?php if (!empty($clinic['slug'])): ?> · <bdi dir="ltr"><?= esc($clinic['slug']) ?></bdi><?php endif ?>
        </details>
    </div>
    <?php if (($can_impersonate ?? false) === true): ?>
        <?php $clinicForm('controlplane/impersonate', $cl('EnterClinic')); ?>
        <input type="hidden" name="clinic_id" value="<?= (int) $clinic['id'] ?>">
        <input type="hidden" name="return_detail" value="1">
        <p data-review-note><?= $cl('SupportHelp') ?></p>
        <?php $clinicEnd($cl('EnterClinic')); ?>
    <?php else: ?>
        <a class="button secondary" href="#clinic-<?= ($clinic['status'] ?? '') === 'active' ? 'subscription' : 'lifecycle' ?>">
            <?= $cl('EnterClinic') ?> · <?= esc(lang('UI.settingsUnavailable')) ?>
        </a>
    <?php endif ?>
    <?php if (!empty($supportVisit)): ?>
        <form class="studio-form" action="<?= base_url($clinicRoute.'/support') ?>" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="visit" value="<?= esc($supportVisit['id'], 'attr') ?>">
            <p role="status"><?= $cl('ReviewSupport') ?> · <bdi><?= esc($clinic['name']) ?></bdi>
                · <?= $cl('ReviewOperator') ?> #<?= (int)$supportVisit['operator'] ?>
                · <?= $cl('ReviewUntil') ?> <bdi dir="ltr"><?= gmdate('Y-m-d H:i:s', $supportVisit['expires']) ?> UTC</bdi></p>
            <button class="button secondary" name="action" value="check"><?= $cl('ReviewFailed') ?></button>
            <button class="button secondary" name="action" value="end"><?= $cl('ReviewExit') ?></button>
        </form>
    <?php elseif (!empty($can_review)): ?>
        <form class="studio-form" action="<?= base_url($clinicRoute.'/support') ?>" method="post">
            <?= csrf_field() ?>
            <button class="button secondary" name="action" value="start"><?= $cl('ReviewSupport') ?></button>
            <p class="form-help"><?= $cl('ReviewScope') ?></p>
        </form>
    <?php endif ?>
</header>
<?php if (!empty($platformOutcome['error'])): ?>
    <div class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc($platformOutcome['error']) ?></div>
<?php elseif (!isset($platformOutcome) && session('error')): ?>
    <div class="form-notice form-notice--error" role="alert" tabindex="-1"><?= esc(session('error')) ?></div>
<?php endif ?>
<nav class="clinic-sections" aria-label="<?= $cl('Areas') ?>">
    <?php foreach (['access'=>'JumpAdmin', 'subscription'=>'Subscription', 'billing'=>'JumpBilling', 'whatsapp'=>'WhatsApp', 'lifecycle'=>'JumpSettings'] as $id=>$label): ?>
        <a class="button secondary" href="#clinic-<?= $id ?>"><?= $id === 'whatsapp' ? 'WhatsApp' : $cl($label) ?></a>
    <?php endforeach ?>
</nav>
<div class="clinic-main">
<section id="clinic-access" class="form-section" tabindex="-1">
<header>
<h2>
<?= esc(lang('UI.clinicAdminTitle')) ?>
</h2>
<span class="clinic-state <?= !empty($admin_info['is_healthy'])?'is-healthy':'needs-attention' ?>">
<?= esc($adminStateLabel) ?>
</span>
</header>
<?php if ($missingAdminAccount || (empty($admin_info['is_healthy']) && !empty($admin_info['admin_user']))): ?>
    <p class="clinic-note"><?= esc(lang($missingAdminAccount ? 'SettingsReview.missing' : 'SettingsReview.administrator')) ?></p>
<?php endif ?>
<?php if(!empty($admin_info['issues'])): ?>
<div class="form-notice">
<ul>
<?php if(!empty($admin_info['issue_codes'])):foreach($admin_info['issue_codes'] as $code): ?>
<li>
<?= esc(lang('UI.'.$code)) ?>
</li>
<?php endforeach;else:foreach($admin_info['issues'] as $issue): ?>
<li>
<?= esc($issue) ?>
</li>
<?php endforeach;endif; ?>
</ul>
</div>
<?php endif; ?>
<?php if(!empty($admin_info['admin_user'])):$u=$admin_info['admin_user']; ?>
<div class="clinic-admin-person">
<a href="<?= base_url('controlplane/users/'.(int)$u['id']) ?>">
<strong>
<?= esc(trim(($u['first_name']??'').' '.($u['last_name']??''))?:($u['username']??'User #'.$u['id'])) ?>
</strong>
<span>
<?= esc($u['email']??'—') ?>
</span>
</a>
<?php if(!empty($u['phone'])): ?>
<span>
<?= esc($u['phone']) ?>
</span>
<?php endif; ?>
</div>
<details class="clinic-advanced" <?= empty($admin_info['is_healthy']) ? 'open' : '' ?>>
<summary><?= $cl('Access') ?></summary>
<dl class="clinic-authority-facts">
<?php foreach(['account_active'=>'clinicAdminAccountActive','membership_active'=>'clinicAdminMembershipActive','has_admin_authority'=>'clinicAdminAuthorityActive'] as $flag=>$label): ?>
<div>
<dt>
<?= esc(lang('UI.'.$label)) ?>
</dt>
<dd>
<?= esc(lang('UI.'.($flag==='account_active'?(!empty($admin_info[$flag])?'statusActive':'statusDisabled'):($flag==='membership_active'?(!empty($admin_info[$flag])?'statusActive':'statusInactive'):(!empty($admin_info[$flag])?'statusManager':'statusMissing'))))) ?>
</dd>
</div>
<?php endforeach; ?>
<div>
<dt>
<?= esc(lang('UI.clinicAdminAssignedSince')) ?>
</dt>
<dd>
<bdi dir="ltr"><?= !empty($admin_info['assigned_since']) ? esc(substr($admin_info['assigned_since'], 0, 10)) : '—' ?></bdi>
</dd>
</div>
<div>
<dt>
<?= $cl('Designation') ?>
</dt>
<dd>
<?= esc(lang('UI.'.(($admin_info['designation_source']??'')==='designated'?'clinicAdminSourceDesignated':'legacyAdminCandidate'))) ?>
</dd>
</div>
</dl>
</details>
<div class="clinic-actions">
<?php if(!empty($admin_info['is_fallback'])): ?>
<button class="button primary" type="button" data-dialog="clinic-admin-assign">
<?= esc(lang('UI.confirmDesignation')) ?>
</button>
<?php elseif(!($admin_info['is_healthy']??false)): ?>
<button class="button primary" type="button" data-dialog="clinic-admin-restore">
<?= esc(lang('UI.clinicAdminRestoreBtn')) ?> · <?= $restoreLabel ?>
</button>
<?php endif; ?>
<button class="button secondary" type="button" data-dialog="clinic-admin-replace">
<?= esc(lang('UI.clinicAdminReplaceBtn')) ?>
</button>
<?php if (!empty($adminPasswordReview)): ?>
<button class="button secondary" type="button" data-dialog="clinic-admin-password">
<?= esc(lang('UI.clinicAdminResetPassword')) ?>
</button>
<?php endif ?>
</div>
<?php elseif (!$missingAdminAccount): ?>
<?php if (empty($admin_info['issues'])): ?>
    <p class="form-notice"><?= esc(lang('UI.clinicAdminWarningUnassigned')) ?></p>
<?php endif ?>
<button class="button primary" type="button" data-dialog="clinic-admin-assign">
<?= esc(lang('UI.clinicAdminAssignBtn')) ?>
</button>
<?php endif; ?>
</section>
<?php require __DIR__ . '/partials/clinic_subscription.php' ?>
<section id="clinic-billing" class="form-section" tabindex="-1">
<header>
<h2>
<?= $cl('Billing') ?>
</h2>
<div class="clinic-actions">
<?php if ($invoice_data_available ?? true): ?>
<a class="button primary" href="<?= base_url('controlplane/invoices/create?clinic_id='.(int)$clinic['id']) ?>">
<?= esc(lang('Studio.platformInvoiceCreate')) ?>
</a>
<?php endif ?>
<a class="button secondary" href="<?= base_url('controlplane/invoices?clinic_id='.(int)$clinic['id']) ?>">
<?= $cl('Invoices') ?>
</a>
</div>
</header>
<?php if(!($invoice_data_available??true)): ?>
<p class="form-notice">
<?= esc(lang('UI.billingDataUnavailable')) ?>
</p>
<?php else: ?>
<details class="clinic-advanced" <?= !empty($invoiceStats['unknown_currency']) || !empty($invoiceStats['review']) || !empty($invoiceStats['overdue']) ? 'open' : '' ?>>
<summary><?= $cl('BillingProjection') ?></summary>
<p>
<?= $cl('BillingProjectionNote') ?>
</p>
<?php require __DIR__ . '/invoices/partials/totals.php' ?>
</details>
<?php if (!empty($invoices)): ?>
<table class="studio-grid" data-stack-records data-grid-widths="20,14,16,16,16,18" aria-label="<?= $cl('LatestInvoices') ?>">
<thead>
<tr>
<?php foreach(['Invoice','IssueDate','Total','InvoiceRecorded','InvoiceRemaining','Status'] as $key): ?>
<th scope="col">
<?= $cl($key) ?>
</th>
<?php endforeach; ?>
</tr>
</thead>
<tbody>
<?php foreach($invoices as $inv): ?>
<tr data-clinic-invoice>
<td>
<a href="<?= base_url('controlplane/invoices/'.(int)$inv['id']) ?>">
<?= esc($inv['invoice_number']) ?>
</a>
</td>
<td>
<?= esc($inv['issue_date']) ?>
</td>
<td>
<?php if ($inv['display_currency'] === 'UNKNOWN'): ?>
<bdi dir="ltr"><?= esc(\App\Services\PlatformInvoiceOverview::amount($inv['total_cents'])) ?></bdi> <?= $cl('UnknownCurrency') ?>
<?php else: ?>
<bdi dir="ltr"><?= esc($inv['display_currency']) ?> <?= esc(\App\Services\PlatformInvoiceOverview::amount($inv['total_cents'])) ?></bdi>
<?php endif; ?>
</td>
<?php
    $balance = $inv['position'];
    require __DIR__ . '/invoices/partials/balances.php';
?>
<td>
    <?php if ($inv['position']['partial']): ?><strong><?= $cl('InvoicePartial') ?></strong><?php endif ?>
    <?php if ($inv['position']['review']): ?><strong><?= $cl('InvoiceReview') ?></strong><?php endif ?>
    <span><?= esc(lang('Studio.platformInvoiceStatus_' . $inv['status'])) ?></span>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php else: ?>
<p>
<?= $cl('NoInvoices') ?>
</p>
<?php endif; endif; ?>
</section>
<?php require __DIR__ . '/partials/clinic_whatsapp.php' ?>
<section id="clinic-lifecycle" class="form-section clinic-danger" tabindex="-1">
<header>
<h2>
<?= $cl('Lifecycle') ?>
</h2>
</header>
<p><?= $cl('Created') ?> · <bdi dir="ltr"><?= esc($clinic['created_at'] ?? '—') ?></bdi></p>
<p>
<?= esc(lang('IonAuth.clinic_delete_history_protected')) ?>
</p>
<div class="clinic-actions">
<?php
$statusAction = ($clinic['status'] ?? '') === 'active' ? 'suspend' : 'reactivate';
$clinic_status_reviews ??= [];
$subscription_summary ??= '';
$plan_name ??= '—';
$statusFields = static function (string $action) use ($clinic_status_reviews, $subscription_summary, $clinic, $clinicState, $plan_name) {
    $effect = $action === 'terminate' ? 'ClinicStatus.terminateEffect' : 'Studio.platform' . ucfirst($action) . 'Help';
?>
    <input type="hidden" name="expected_clinic_review" value="<?= esc($clinic_status_reviews[$action] ?? '', 'attr') ?>">
    <p data-review-note>
        <?= $clinicState($clinic['status']) ?> · <bdi><?= esc($plan_name) ?></bdi> · <?= esc($subscription_summary) ?>.
        <?= esc(lang($effect)) ?>
        <?php if ($action !== 'terminate'): ?>
            <?= esc(lang($action === 'suspend' ? 'SettingsReview.suspend' : 'SettingsReview.resume')) ?>
        <?php endif ?>
    </p>
<?php };
$clinicForm($clinicRoute . '/' . $statusAction, $cl(ucfirst($statusAction)));
$statusFields($statusAction);
$clinicEnd($cl(ucfirst($statusAction)), empty($clinic_status_reviews[$statusAction]));
?>
<button class="button secondary" type="button" data-dialog="clinic-terminate" <?= empty($clinic_status_reviews['terminate']) ? 'disabled' : '' ?>>
<?= $cl('Terminate') ?>
</button>
</div>
</section>
</div>
<?php if (!empty($adminPasswordReview) && !empty($admin_info['admin_user']['id'])):
    $target = $admin_info['admin_user'];
    $email = (string) ($target['email'] ?? $admin_info['admin_email'] ?? '');
?>
<dialog id="clinic-admin-password" class="clinic-dialog" aria-labelledby="clinic-admin-password-title">
<header>
<h2 id="clinic-admin-password-title">
<?= esc(lang('UI.clinicAdminResetPassword')) ?>
</h2>
<button type="button" class="button secondary" data-close>
<?= $cl('Close') ?>
</button>
</header>
<?php $clinicForm($clinicRoute.'/reset-admin-password',esc(lang('UI.clinicAdminResetPassword'))); ?>
<input type="hidden" name="expected_admin_id" value="<?= (int) $target['id'] ?>">
<input type="hidden" name="account_review" value="<?= esc($adminPasswordReview ?? '', 'attr') ?>">
<input type="hidden" name="expected_email" value="<?= esc($email, 'attr') ?>">
<p data-review-admin="<?= $cl('JumpAdmin') ?>"><bdi><?= esc($admin_info['admin_name'] ?? '') ?></bdi> · <bdi dir="ltr">#<?= (int) $target['id'] ?></bdi> · <bdi dir="ltr"><?= esc($email) ?></bdi></p>
<p class="form-notice" data-review-note><?= $cl('PasswordScope') ?></p>
<div class="form-field">
<label for="clinic-new-password">
<?= $cl('NewPassword') ?>
</label>
<input id="clinic-new-password" type="password" name="password" required minlength="8" autocomplete="new-password">
</div>
<?php $clinicEnd($cl('ResetPassword')); ?>
</dialog>
<?php endif ?>
<?php if (!$missingAdminAccount): ?>
<dialog id="clinic-admin-assign" class="clinic-dialog" aria-labelledby="clinic-admin-assign-title">
<header>
<h2 id="clinic-admin-assign-title">
<?= esc(lang('UI.'.(!empty($admin_info['is_fallback'])?'confirmDesignation':'clinicAdminModalAssignTitle'))) ?>
</h2>
<button type="button" class="button secondary" data-close>
<?= $cl('Close') ?>
</button>
</header>
<?php $clinicForm($clinicRoute.'/admin/assign',$restoreLabel); ?>
<?php $candidates=$eligible_admin_users??[];
$fallbackId=!empty($admin_info['is_fallback'])?(int)($admin_info['admin_user']['id']??0):0;
if ($fallbackId) {
    // The service requires replacement intent for anyone else.
    $candidates = array_filter($candidates, static fn($eu) => (int)$eu['id'] === $fallbackId);
}
?>
<?php if(!empty($candidates)): ?>
<div class="form-field">
<input type="hidden" name="candidate_reviews" value="<?= esc(json_encode(array_intersect_key($adminReviews ?? [], array_column($candidates, null, 'id')), JSON_THROW_ON_ERROR), 'attr') ?>">
<label for="clinic-admin-assign-user">
<?= esc(lang('UI.clinicAdminSelectUser')) ?>
</label>
<select id="clinic-admin-assign-user" name="user_id" required>
<option value="">
<?= esc(lang('UI.clinicAdminSelectUserPlaceholder')) ?>
</option>
<?php foreach($candidates as $eu):
    $candidateLabel = clinic_review_label((int)$eu['id'], ($eu['name']??'') ?: ($eu['email']??''));
?>
<option data-admin-label="<?= esc($candidateLabel, 'attr') ?>" value="<?= (int)$eu['id'] ?>" <?= $fallbackId ? 'selected' : '' ?>>
<?= esc($candidateLabel) ?> (<?= esc($eu['email']??'') ?>) [<?= esc($eu['clinic_role_title']??lang('UserRole.teamRole')) ?>]</option>
<?php endforeach; ?>
</select>
</div>
<?php else: ?>
<p class="form-notice">
<?= esc(lang('UI.clinicAdminNoEligibleUsers')) ?>
</p>
<?php endif; ?>
<?php $clinicEnd(esc(lang('UI.'.(!empty($admin_info['is_fallback'])?'confirmDesignation':'clinicAdminConfirmAssign'))),empty($candidates),true); ?>
</dialog>
<dialog id="clinic-admin-replace" class="clinic-dialog" aria-labelledby="clinic-admin-replace-title">
<header>
<h2 id="clinic-admin-replace-title">
<?= esc(lang('UI.clinicAdminReplaceBtn')) ?>
</h2>
<button type="button" class="button secondary" data-close>
<?= $cl('Close') ?>
</button>
</header>
<?php $clinicForm($clinicRoute.'/admin/replace',$restoreLabel); ?>
<p><?= esc(lang('UI.currentAdministratorLabel')) ?> <span data-outgoing><?= esc(clinic_review_label((int)($admin_info['admin_user']['id']??0), $admin_info['admin_name']??$admin_info['admin_email']??'')) ?></span></p>
<input type="hidden" name="expected_admin_id" value="<?= (int)($admin_info['admin_user']['id']??0) ?>">
<?php $currentAdminId=(int)($admin_info['admin_user']['id']??0);$candidates=array_filter($eligible_admin_users??[],static fn($eu)=>(int)$eu['id']!==$currentAdminId); ?>
<?php if(!empty($candidates)): ?>
<div class="form-field">
<input type="hidden" name="candidate_reviews" value="<?= esc(json_encode(array_intersect_key($adminReviews ?? [], array_column($candidates, null, 'id')), JSON_THROW_ON_ERROR), 'attr') ?>">
<label for="clinic-admin-replace-user">
<?= esc(lang('UI.clinicAdminSelectUser')) ?>
</label>
<select id="clinic-admin-replace-user" name="user_id" required>
<option value="">
<?= esc(lang('UI.clinicAdminSelectUserPlaceholder')) ?>
</option>
<?php foreach($candidates as $eu):
    $candidateLabel = clinic_review_label((int)$eu['id'], ($eu['name']??'') ?: ($eu['email']??''));
?>
<option data-admin-label="<?= esc($candidateLabel, 'attr') ?>" value="<?= (int)$eu['id'] ?>" >
<?= esc($candidateLabel) ?> (<?= esc($eu['email']??'') ?>) [<?= esc($eu['clinic_role_title']??lang('UserRole.teamRole')) ?>]</option>
<?php endforeach; ?>
</select>
</div>
<?php else: ?>
<p class="form-notice">
<?= esc(lang('UI.clinicAdminNoEligibleUsers')) ?>
</p>
<?php endif; ?>
<fieldset class="clinic-radio-list">
<legend>
<?= esc(lang('UI.clinicAdminPreviousActionLabel')) ?>
</legend>
<?php $previousActions = empty($admin_info['membership'])
    ? ['keep_role' => 'clinicAdminKeepAbsent']
    : ['demote_to_staff'=>'clinicAdminDemotePrevious','keep_role'=>'clinicAdminKeepRolePrevious','deactivate_membership'=>'clinicAdminDeactivateMembershipPrevious'];
if (!empty($admin_info['roster_only']) && !empty($admin_info['membership'])):
    unset($previousActions['demote_to_staff']); ?>
<p class="form-notice"><?= esc(lang('UI.clinicAdminCode_roster_only_demotion')) ?></p>
<?php endif; foreach ($previousActions as $value=>$key): ?>
<label>
<input type="radio" name="previous_admin_action" value="<?= esc($value) ?>" required <?= count($previousActions) === 1 ? 'checked' : '' ?>>
<span>
<?= esc(lang('UI.'.$key)) ?>
</span>
</label>
<?php endforeach; ?>
</fieldset>
<?php $clinicEnd(esc(lang('UI.clinicAdminConfirmReplace')),empty($candidates),true); ?>
</dialog>
<dialog id="clinic-admin-restore" class="clinic-dialog" aria-labelledby="clinic-admin-restore-title">
<header>
<h2 id="clinic-admin-restore-title">
<?= esc(lang('UI.clinicAdminRestoreBtn')) ?>
</h2>
<button type="button" class="button secondary" data-close>
<?= $cl('Close') ?>
</button>
</header>
<?php $clinicForm($clinicRoute.'/admin/restore',$restoreLabel); ?>
<input type="hidden" name="user_id" value="<?= (int)($admin_info['admin_user']['id']??0) ?>">
<input type="hidden" name="record_revision" value="<?= esc($adminReviews[$admin_info['admin_user']['id'] ?? 0] ?? '', 'attr') ?>">
<?php if (!empty($supportVisit)): ?>
<input type="hidden" name="support_visit" value="<?= esc($supportVisit['id'], 'attr') ?>">
<p><?= $cl('ReviewRecovery') ?></p>
<?php endif ?>
<input type="hidden" name="expected_designated_admin_id" value="<?= (int)($admin_info['admin_user']['id']??0) ?>">
<p>
<?= esc(lang('UI.clinicAdminRestoreHelp')) ?>
</p>
<?php if(!($admin_info['account_active']??true)): ?>
<p class="form-notice">
<?= esc(lang('UI.clinicAdminAccountDeactivatedHelp')) ?>
</p>
<a class="button secondary" href="<?= base_url('controlplane/users') ?>">
<?= esc(lang('UI.clinicAdminGoToUsers')) ?>
</a>
<?php endif; ?>
<p data-review-admin="<?= esc(lang('UI.clinicAdminRestoreBtn'), 'attr') ?>">
<?= esc(clinic_review_label((int) ($admin_info['admin_user']['id'] ?? 0), $admin_info['admin_name'] ?? $admin_info['admin_user']['email'] ?? '')) ?>
</p>
<?php $clinicEnd(esc(lang('UI.clinicAdminConfirmRestore')),!($admin_info['account_active']??true),true); ?>
</dialog>
<?php endif; ?>
<dialog id="clinic-terminate" class="clinic-dialog" aria-labelledby="clinic-terminate-title">
<header>
<h2 id="clinic-terminate-title">
<?= $cl('Terminate') ?>
</h2>
<button type="button" class="button secondary" data-close>
<?= $cl('Close') ?>
</button>
</header>
<p>
<?= esc(lang('Studio.platformTypeClinicName')) ?>
</p>
<div class="form-field">
<label for="clinic-terminate-name">
<?= esc($clinic['name']) ?>
</label>
<input id="clinic-terminate-name" autocomplete="off" data-clinic-name="<?= esc($clinic['name'],'attr') ?>">
</div>
<?php $clinicForm($clinicRoute . '/terminate', $cl('Terminate'));
$statusFields('terminate');
$clinicEnd($cl('Terminate'), true); ?>
</dialog>
<dialog id="clinic-final-review" class="clinic-dialog" aria-labelledby="clinic-final-title">
<h2 id="clinic-final-title">
<?= $cl('Review') ?>
</h2>
<p>
<bdi><?= esc($clinic['name']) ?></bdi> <bdi dir="ltr">#<?= (int) $clinic['id'] ?></bdi>
</p>
<dl data-clinic-review-values>
</dl>
<footer>
<button class="button secondary" type="button" data-clinic-cancel>
<?= $cl('KeepEditing') ?>
</button>
<button class="button primary" type="button" data-clinic-proceed>
<?= $cl('Confirm') ?>
</button>
</footer>
</dialog>
<?php $reviewFallback=$fallbackId ?? 0; include APPPATH.'Views/control_plane/admin_review.php'; ?>
<script id="clinic-ui" type="application/json">
<?= json_encode(['effect'=>lang('UI.adminReviewEffect'),'unchanged'=>lang('Studio.pcKeepDate'),'hidden'=>lang('Studio.pcHiddenPassword'),'yes'=>lang('Studio.pcYes'),'no'=>lang('Studio.pcNo')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?>
</script>
<script src="<?= base_url('assets/js/studio-platform-clinic.js') ?>?v=<?= esc(asset_version('assets/js/studio-platform-clinic.js')) ?>" defer>
</script>
<?= $this->endSection() ?>
