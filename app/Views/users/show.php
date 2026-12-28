<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';$viewedUser=$viewed_user;$name=trim(($viewedUser->first_name??'').' '.($viewedUser->last_name??''))?:lang('UserRole.user');$membershipActive=($membership_status??$viewedUser->membership_status??'active')==='active';$globallyDisabled=(int)($viewedUser->active??0)!==1;$isSelf=!empty($is_self)||(int)$viewedUser->id===(int)($current_user->id??0);$canEditUsers=$v4Can('users','edit');$canDeleteUsers=$v4Can('users','delete');$canViewFinance=!empty($teamFinance) && $v4Can('finance','view');$canEditFinance=$canViewFinance && !empty($canEditTeamFinance) && $v4Can('finance','edit');$providerSummary=$provider_finance_summary??[];$providerRows=$provider_payout_rows??[];$paymentRows=$provider_payment_rows??[];$providerFormat=static fn($key)=>\App\Services\ProviderCurrencySummary::format($providerSummary,$key);$nativeMoney=static fn($amount,$currency)=>\App\Services\ProviderCurrencySummary::native($amount,$currency); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-management.css') ?>?v=<?= esc(asset_version('assets/css/studio-management.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
<div>
<h1>
<?= esc($name) ?>
</h1>
</div>
<div class="management-actions">
<?php if (!empty($schedule_provider) && $v4Can('appointments', 'create')): ?>
<a class="button primary" href="<?= site_url('appointment/create?provider_user_id='.(int) $viewedUser->id) ?>"><?= esc(lang('Studio.book')) ?></a>
<?php endif ?>
<a class="button secondary" href="<?= esc(workflow_back('users',$return_to??null)) ?>">
<?= esc(lang('UserRole.backToUsers')) ?>
</a>
<?php if($canEditUsers && empty($workspace)): ?>
<a class="button primary" href="<?= esc($isSelf ? site_url('profile') : workflow_context_url('users/'.(int)$viewedUser->id.'/edit')) ?>">
<?= esc(lang('UserRole.editUser')) ?>
</a>
<?php endif; ?>
</div>
</header>
<section class="staff-overview form-section">
<div class="staff-profile-identity">
<span class="staff-profile-avatar">
<?= esc($studioInitials($name)) ?>
</span>
<div>
<strong>
<?= esc($viewedUser->email ?? lang('DoctorScheduleSettings.noLogin')) ?>
</strong>
<?php if (!empty($viewedUser->phone)): ?><p dir="ltr"><?= esc($viewedUser->phone) ?></p><?php endif ?>
<div class="account-groups">
<?php if (empty($viewed_user_roles)): ?><span><?= esc(lang('UserRole.unknownRole')) ?></span><?php endif ?>
<?php foreach(($viewed_user_roles??[]) as $role): ?>
<span>
<?= esc(is_array($role)?($role['name']??''):($role->name??'')) ?>
</span>
<?php endforeach; ?>
</div>
</div>
</div>
<div class="staff-profile-status">
<span class="staff-badge <?= $membershipActive?'':'inactive' ?>">
<?= esc(lang('UserRole.'.($membershipActive?'activeMembership':'inactiveMembership'))) ?>
</span>
<?php if($globallyDisabled && $viewedUser->email): ?>
<span class="staff-badge inactive">
<?= esc(lang('DoctorScheduleSettings.loginOff')) ?>
</span>
<?php endif; ?>

</div>
</section>
<?php if (!empty($workspace)) require __DIR__.'/partials/doctor_workspace.php'; ?>
<?php if (empty($workspace) || $workspace['tab'] === 'profile'): ?>
<?php if (!empty($localDoctor)): ?>
    <?= view('users/partials/doctor_profile', ['person'=>$viewedUser, 'roleNames'=>$roleNames ?? [], 'manageLogin'=>$manageLogin, 'loginRole'=>$loginRole ?? '', 'duties'=>$doctorDuties[$current_role_id ?? 0] ?? '', 'grantRetry'=>$grantRetry ?? false]) ?>
<?php elseif (!empty($workspace)): ?>
    <?php if ($isSelf): ?><a class="button secondary" href="<?= site_url('profile') ?>"><?= esc(lang('UserRole.personalInformation')) ?></a>
    <?php else: ?><p><?= esc(lang('UserRole.identityManagedByOwner')) ?></p><?php endif ?>
<?php endif ?>
<?php require __DIR__.'/partials/assigned_visits.php'; ?>
<div class="staff-profile-layout">
<?php
$created = $viewedUser->created_on ?? $viewedUser->created_at ?? null;
$facts = [
    'department' => $departments[$viewedUser->department ?? ''] ?? $viewedUser->department ?? '',
    'hireDate' => !empty($viewedUser->hire_date) ? formatDate((string)$viewedUser->hire_date) : '',
    'createdColon' => $created ? formatDateTime($created) : '',
    'lastLoginColon' => !empty($viewedUser->last_login) ? formatDateTime($viewedUser->last_login) : '',
    'lastIpColon' => !empty($viewedUser->last_login) ? ($viewedUser->ip_address ?? '') : '',
];
if ($facts = array_filter($facts)): ?>
<details class="form-section staff-account-info">
<summary><?= esc(lang('UserRole.userInformation')) ?> <bdi dir="ltr">#<?= (int)$viewedUser->id ?></bdi></summary>
<dl class="account-facts">
<?php foreach ($facts as $label=>$value): ?>
    <div><dt><?= esc(lang('UserRole.'.$label)) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
<?php endforeach ?>
</dl>
</details>
<?php endif ?>
<section class="form-section">
<header>
<h2>
<?= esc(lang('UserRole.roleAndPermissions')) ?>
</h2>
</header>
<p><strong><?= esc(lang('UserRole.effectiveAccess')) ?></strong> · <?= esc($effectiveAccess ? implode(' • ', $effectiveAccess) : lang('UserRole.noAccess')) ?></p>
<p class="form-help"><?= esc(lang('UserRole.accessLimits')) ?></p>
<div class="staff-profile-tools">
<?php if($canEditUsers): ?>
<?php if(!$isSelf): ?>
<button class="button secondary" type="button" data-dialog="staff-role-dialog">
<?= esc(lang('Studio.editRole')) ?>
</button>
<?php $blockedReturn = $globallyDisabled && $viewedUser->email && !$membershipActive; ?>
<?php if ($blockedReturn): ?>
<p id="login-prerequisite"><?= esc(lang(!empty($rosterReturn) ? 'UserRole.rosterReturn' : 'UserRole.globallyDisabledWarning')) ?></p>
<?php endif; ?>
<?= view('users/partials/membership_action', [
    'member' => $viewedUser,
    'change' => $membershipActive ? 'deactivate' : 'activate',
    'blocked' => $blockedReturn,
    'withPrerequisite' => $blockedReturn,
    'returnToRoster' => !empty($rosterReturn),
]) ?>
<?php else: ?>
<a class="button secondary" href="<?= esc(workflow_context_url('users/'.(int)$viewedUser->id.'/change-password')) ?>">
<?= esc(lang('UserRole.changePassword')) ?>
</a>
<?php endif; ?>
<?php if (!$isSelf && $viewedUser->email && empty($workspace)): ?>
<p>
<?= esc(lang('UserRole.cannotResetOtherUserPassword')) ?>
</p>
<?php endif; ?>
<?php endif; ?>
<?php if($canDeleteUsers && !$isSelf): ?>
<?= view('users/partials/membership_action', ['member' => $viewedUser, 'change' => 'remove']) ?>
<?php endif; ?>
</div>
</section>
</div>
<?php endif ?>
<?php if($canViewFinance && (empty($workspace) || $workspace['tab'] === 'finance')): ?>
<section class="staff-provider-section">
<?php $payroll = $workspace['payroll'] ?? []; ?>
<?php if (!empty($payroll['employee'])): ?>
    <?php $employee = $payroll['employee']; ?>
    <section class="form-section">
        <h2><?= esc(lang('DoctorScheduleSettings.salaryRecord')) ?></h2>
        <p><?= esc($employee['display_name'].' · '.$employee['reference_code']) ?></p>
        <?php foreach ($payroll['summary'] as $total): ?>
            <dl class="account-facts">
                <?php foreach (['paid','outstanding'] as $key): ?>
                    <div><dt><?= esc(lang('DoctorScheduleSettings.'.$key)) ?></dt>
                    <dd dir="ltr"><?= esc($nativeMoney($total[$key], $total['currency'])) ?></dd></div>
                <?php endforeach ?>
            </dl>
        <?php endforeach ?>
        <?php if (!empty($canCreateSalary) && $employee['is_active'] && config('ClinicOperations')->employeeSalaryPayees && $v4Can('finance','create')): ?>
            <a class="button primary" href="<?= esc(workflow_context_url('finance/expenses/create?category=salaries&employee_id='.(int) $employee['employee_id'], 'users/'.(int) $viewedUser->id.'?tab=finance&page=1'), 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.recordSalary')) ?></a>
        <?php endif ?>
        <?php if ($payroll['statement']): ?>
            <a class="button secondary" href="<?= site_url('finance/statements?kind=employee&account='.(int) $employee['employee_id']) ?>"><?= esc(lang('DoctorScheduleSettings.salaryStatement')) ?></a>
        <?php else: ?><p><?= esc(lang('DoctorScheduleSettings.noRecords')) ?></p><?php endif ?>
    </section>
<?php else: ?>
<?php
    $canLinkPayroll = !empty($schedule_provider) && ($payrollContextBlocked ?? true) === false && $canEditUsers && $canEditFinance && isset($payroll['available']);
?>
<?php if ($canLinkPayroll): ?>
    <form method="post" class="form-section" action="<?= site_url('users/'.(int) $viewedUser->id.'/employee') ?>">
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <button type="submit" name="create_employee" value="1" class="button primary"><?= esc(lang('DoctorScheduleSettings.createSalary')) ?></button>
    </form>
    <?php if ($payroll['available']): ?>
    <form method="post" class="form-section" action="<?= site_url('users/'.(int) $viewedUser->id.'/employee') ?>">
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <div class="form-field">
            <label for="employee_id"><?= esc(lang('DoctorScheduleSettings.salaryRecord')) ?></label>
            <select id="employee_id" name="employee_id" class="select2" required>
                <option value=""><?= esc(lang('DoctorScheduleSettings.selectEmployee')) ?></option>
                <?php foreach ($payroll['available'] as $option): ?>
                    <option value="<?= (int) $option['employee_id'] ?>"><?= esc($option['display_name'].' · '.$option['reference_code']) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <button type="submit" class="button secondary"><?= esc(lang('DoctorScheduleSettings.linkSalary')) ?></button>
    </form>
    <?php endif ?>
<?php elseif (!empty($schedule_provider)): ?>
    <?php
        $payrollRestrictionKey = ($payrollContextBlocked ?? true)
            ? 'DoctorScheduleSettings.payrollLinkContextBlocked'
            : (!$canEditUsers || !$canEditFinance
                ? 'DoctorScheduleSettings.payrollLinkPermissionDenied'
                : 'DoctorScheduleSettings.payrollLinkUnavailable');
    ?>
    <section class="form-section" aria-label="<?= esc(lang('DoctorScheduleSettings.salaryRecord'), 'attr') ?>">
        <h2><?= esc(lang('DoctorScheduleSettings.salaryRecord')) ?></h2>
        <p class="form-notice"><?= esc(lang($payrollRestrictionKey)) ?></p>
    </section>
<?php endif ?>
<?php endif ?>
<a class="button secondary" href="<?= site_url('finance/statements?kind=provider&account='.(int) $viewedUser->id) ?>"><?= esc(lang('DoctorScheduleSettings.shareStatement')) ?></a>
<?php if (!empty($commissionMember)): ?>
<form method="post" action="<?= esc(site_url('users/'.(int)$viewedUser->id.'/commission'),'attr') ?>" class="form-section">
    <?= csrf_field() ?><?= view('components/studio_context') ?>
    <input type="hidden" name="membership" value="<?= (int)$commissionMember['id'] ?>">
    <input type="hidden" name="previous" value="<?= esc($commissionMember['earning_basis'],'attr') ?>">
    <label class="form-field"><?= esc(lang('Finance.basisLabel')) ?>
        <select name="basis">
            <?php foreach (['collected','completed'] as $basis): ?>
                <option value="<?= $basis ?>" <?= $basis === $commissionMember['earning_basis'] ? 'selected' : '' ?>><?= esc(lang('Finance.'.$basis)) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <button class="button secondary" type="submit"><?= esc(lang('Finance.saveBasis')) ?></button>
</form>
<?php endif ?>
<header class="form-section staff-provider-heading">
<div>
<h2>
<?= esc(lang('Finance.clinicalProviderCompensation')) ?>
</h2>
<p>
<?= esc(lang('Finance.clinicalProviderCompensationHelp')) ?>
</p>
<p class="staff-provider-guidance">
<?= esc(lang('Finance.providerPayoutsGuidance')) ?>
</p>
</div>
<a class="button secondary" href="<?= base_url('finance/payouts') ?>">
<?= esc(lang('Finance.openPayoutLedger')) ?>
</a>
</header>
<div class="staff-provider-totals">
<?php foreach([['provider_share_total','providerShare'],['provider_paid_total','paidToProvider'],['provider_balance_total','providerPayable']] as [$key,$label]): ?>
<div>
<span>
<?= esc(lang('Finance.'.$label)) ?>
</span>
<strong dir="ltr">
<?= esc($providerFormat($key)) ?>
</strong>
</div>
<?php endforeach; ?>
<div>
<span>
<?= esc(lang('Finance.providerPayoutCount')) ?>
</span>
<strong>
<?= (int)($providerSummary['payout_count']??0) ?>
</strong>
</div>
</div>
<p class="form-notice">
<?= esc(lang('Finance.providerCurrencyWarning')) ?>
</p>
<section class="staff-directory">
<h3 class="staff-allocation-title">
<?= esc(lang('Studio.recentProviderAllocations')) ?>
</h3>
<div class="platform-table-scroll">
<table data-stack-records class="studio-grid platform-table staff-allocation-grid" data-grid-widths="20,22,13,18,12,15">
<thead>
<tr>
<?php foreach(['transactionId','patient','date','paidBalance','lastPaymentDate','status'] as $key): ?>
<th scope="col">
<?= esc(lang('Finance.'.$key)) ?>
</th>
<?php endforeach; ?>
</tr>
</thead>
<tbody>
<?php foreach ($providerRows as $row):
    $rowStatus = strtolower((string) ($row['status'] ?? 'unknown'));
    $balance = \App\Services\ProviderCurrencySummary::outstanding($row);
    $canSettle = $canEditFinance && !in_array($rowStatus, ['paid','void'], true) && $balance > 0;
    $allocationId = (int) $row['id'];
    $allocationLabel = lang('Studio.reviewAllocation').' '.$allocationId;
    $currency = $row['currency'] ?? null;
    $financeUrl = workflow_context_url('finance/'.(int) ($row['finance_id'] ?? 0), 'users/'.(int) $viewedUser->id)
        .'#provider-allocation-'.$allocationId;
?>
<tr data-platform-row>
<td data-label="<?= esc(lang('Finance.transactionId'),'attr') ?>">
<a class="platform-primary" href="<?= esc($financeUrl,'attr') ?>">
<bdi><?= esc($row['transaction_id'] ?? '—') ?></bdi> · <?= esc($allocationLabel) ?>
</a>
<?php if((int)($row['clinical_line_count']??0)>0): ?>
<small>
<?= esc(lang('Finance.clinicalTraceLines')) ?>: <?= (int)$row['clinical_line_count'] ?>
</small>
<small>
<?= esc(lang('Finance.clinicalTraceTreatments')) ?>: <?= (int)($row['treatment_count']??0) ?> / <?= esc(lang('Finance.clinicalTraceExaminations')) ?>: <?= (int)($row['examination_count']??0) ?>
</small>
<small>
<?= esc($row['clinical_procedures']??'') ?>
</small>
<?php endif; ?>
</td>
<td data-label="<?= esc(lang('Finance.patient'),'attr') ?>">
<?= esc($row['patient_name']??lang('Finance.notAvailable')) ?>
</td>
<td data-label="<?= esc(lang('Finance.date'),'attr') ?>">
<?= !empty($row['business_date'])?esc(formatDate((string)$row['business_date'])):'—' ?>
</td>
<td data-label="<?= esc(lang('Finance.paidBalance'),'attr') ?>">
<strong dir="ltr">
<?= esc($nativeMoney($row['provider_share_amount']??0,$row['currency']??null)) ?>
</strong>
<small>
<?= esc(lang('Finance.paid')) ?> <b dir="ltr">
<?= esc($nativeMoney($row['provider_paid_amount']??0,$row['currency']??null)) ?>
</b>
</small>
<small>
<?= esc(lang('Finance.balance')) ?> <b dir="ltr">
<?= esc($nativeMoney($balance, $currency)) ?>
</b>
</small>
</td>
<td data-label="<?= esc(lang('Finance.lastPaymentDate'),'attr') ?>">
<?= !empty($row['last_paid_date'])?esc(formatDate((string)$row['last_paid_date'])):esc(lang('UserRole.never')) ?>
</td>
<td data-label="<?= esc(lang('Finance.status'),'attr') ?>">
<span class="staff-badge <?= $rowStatus==='void'?'inactive':'' ?>">
<?= esc(lang('Finance.'.$rowStatus)) ?>
</span>
<div class="workspace-action-menu"><?= view('components/studio_row_menu_trigger',['rowMenuLabel'=>lang('Studio.actions').': '.($row['transaction_id']??('#'.$row['id'])),'rowMenuId'=>'allocation-actions-'.(int)$row['id']]) ?><nav id="<?= esc('allocation-actions-'.(int)$row['id'],'attr') ?>" popover="auto" data-studio-menu-panel>
<?php if ($canSettle):
    $reference = \App\Services\FinanceSettlementRequestService::allocationReference($row);
    $payoutContext = [
        'transaction'=>($row['transaction_id'] ?? '').' · '.$allocationLabel,
        'patient'=>$row['patient_name'] ?? lang('Finance.notAvailable'),
        'share'=>$nativeMoney($row['provider_share_amount'] ?? 0, $currency),
        'paid'=>$nativeMoney($row['provider_paid_amount'] ?? 0, $currency),
        'due'=>$nativeMoney($balance, $currency),
    ];
?>
<button class="button secondary" type="button" data-staff-payout data-id="<?= $allocationId ?>"
        data-max="<?= esc(number_format($balance, 2, '.', ''), 'attr') ?>"
        data-currency="<?= esc(\App\Services\ProviderCurrencySummary::currency($currency), 'attr') ?>"
        data-finance-url="<?= esc($financeUrl, 'attr') ?>" data-allocation-reference="<?= $reference ?>"
        data-payout-context="<?= esc(json_encode($payoutContext, JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE), 'attr') ?>">
    <?= esc(lang('Finance.recordPaymentFromLedger')) ?>
</button>
<button class="button secondary" type="button" data-management-action data-method="POST" data-encoding="form"
        data-payment-method="cash" data-url="<?= base_url('finance/payouts/'.$allocationId.'/mark-paid') ?>"
        data-finance-url="<?= esc($financeUrl, 'attr') ?>" data-allocation-reference="<?= $reference ?>"
        data-member-name="<?= esc($name, 'attr') ?>" data-member-identifier="<?= esc($allocationLabel, 'attr') ?>"
        data-confirm="<?= esc(lang('Finance.confirmMarkProviderPayoutFullyPaid'), 'attr') ?>">
    <?= esc(lang('Finance.recordRemainingCash')) ?>
</button>
<?php endif; ?>
</nav></div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php if(!$providerRows): ?>
<p class="staff-empty">
<?= esc(lang('Finance.noProviderPayoutsFound')) ?>
</p>
<?php endif; ?>
</section>
<section class="form-section">
<header>
<h2>
<?= esc(lang('Studio.recentProviderPayments')) ?>
</h2>
</header>
<div class="staff-payment-history">
<?php foreach ($paymentRows as $payment):
    $paymentAllocation = (int) ($payment['provider_payout_id'] ?? 0);
    $paymentUrl = workflow_context_url('finance/'.(int) $payment['finance_id'], 'users/'.(int) $viewedUser->id);
    if ($paymentAllocation > 0) $paymentUrl .= '#provider-allocation-'.$paymentAllocation;
?>
<a href="<?= esc($paymentUrl, 'attr') ?>">
<span>
<strong>
<bdi><?= esc($payment['transaction_id'] ?? '—') ?></bdi>
<?php if ($paymentAllocation > 0): ?> · <?= esc(lang('Studio.reviewAllocation')) ?> <?= $paymentAllocation ?><?php endif; ?>
</strong>
<small>
<?= esc($payment['patient_name']??'') ?>
</small>
<small>
<?php if (!empty($payment['commission_action'])): ?><?= esc(lang('Finance.difference_'.$payment['commission_action'])) ?> · <?php endif ?>
<?= !empty($payment['paid_date'])?esc(formatDate((string)$payment['paid_date'])):esc(lang('Finance.notAvailable')) ?>
</small>
</span>
<strong dir="ltr">
<?= esc($nativeMoney($payment['amount']??0,$payment['currency']??null)) ?>
</strong>
</a>
<?php endforeach; ?>
<?php if(!$paymentRows): ?>
<p>
<?= esc(lang('Finance.noPaymentsYet')) ?>
</p>
<?php endif; ?>
</div>
</section>
</section>
<?php endif; ?>
<?php if (!empty($workspace)): ?></div><?php endif ?>
<?php if($canEditUsers && !$isSelf): ?>
<dialog id="staff-role-dialog" class="help-dialog" aria-labelledby="staff-role-title">
<header>
<h2 id="staff-role-title">
<?= esc(lang('Studio.editRole')) ?>
</h2>
<button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close')) ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<form class="staff-dialog-form" data-staff-role action="<?= base_url('users/'.(int)$viewedUser->id.'/inline-update-role') ?>" method="post">
<input type="hidden" name="record_revision" value="<?= esc($viewedUser->membership_revision ?? '', 'attr') ?>">
<?= csrf_field() ?>
<div class="form-field">
<label for="inlineRoleSelect">
<?= esc(lang('UserRole.primaryRole')) ?>
</label>
<input type="hidden" name="role_reviews" value="<?= esc(json_encode($roleReviews ?? [], JSON_THROW_ON_ERROR), 'attr') ?>">
<select id="inlineRoleSelect" name="role_id" required>
<option value="">
<?= esc(lang('UserRole.selectRole')) ?>
</option>
<?php foreach(($assignable_roles??[]) as $role): ?>
<option value="<?= (int)$role['id'] ?>" <?= (int)($current_role_id??0)===(int)$role['id']?'selected':'' ?>>
<?= esc($role['name']) ?>
</option>
<?php endforeach; ?>
</select>
<?= view('users/partials/role_duties', ['duties'=>$doctorDuties ?? [], 'selected'=>$current_role_id ?? 0]) ?>
</div>
<?= view('users/partials/role_access', [
    'canCreateRole'=>has_permission('users','roles') && has_permission('users','create'),
    'choices'=>$roleChoices ?? [], 'names'=>array_column($assignable_roles ?? [],'name','id'),
    'currentGrants'=>$effectiveAccess, 'originalRole'=>$current_role_id ?? null, 'saved'=>$viewedUser->additional_roles ?? [],
    'selected'=>$current_role_id ?? 0, 'checked'=>$viewedUser->additional_roles ?? [],
    'loginPaused'=>$globallyDisabled,
    'multipleRoles'=>!empty($multipleRoles) && !empty($viewedUser->email),
]) ?>
<p class="field-error" role="alert" data-staff-error tabindex="-1" hidden></p>
<button class="button secondary" type="button" data-staff-review hidden><?= esc(lang('Studio.recordReviewNow')) ?></button>
<button class="button primary" type="submit">
<?= esc(lang('UI.settingsSave')) ?>
</button>
</form>
</dialog>
<?php endif; ?>
<?php if($canEditFinance): ?>
<dialog id="staff-payout-dialog" class="staff-finance-dialog" data-finance-modal-root="staff-payout-dialog" data-today="<?= esc((new DateTimeImmutable('now',new DateTimeZone(settings()->get('timezone','Asia/Hebron'))))->format('Y-m-d'),'attr') ?>" aria-labelledby="staff-payout-title" data-base="<?= base_url('finance/payouts/') ?>" data-max-label="<?= esc(lang('Finance.maximumPayable'),'attr') ?>">
<header class="finance-inline-modal-header">
<h2 id="staff-payout-title">
<?= esc(lang('Finance.recordPaymentFromLedger')) ?>
</h2>
<button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close')) ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<form class="staff-dialog-form finance-inline-modal-form" data-staff-payout-form><div class="finance-task-body">
<section class="finance-task-context"><div class="finance-task-identity"><strong><?= esc($name) ?></strong><span data-staff-transaction></span><span data-staff-patient></span></div><dl><?php foreach(['share'=>'Finance.providerShareTotal','paid'=>'Finance.paidToDate','due'=>'Finance.balanceDue'] as $fact=>$label): ?><div><dt><?= esc(lang($label)) ?></dt><dd><bdi dir="ltr" data-staff-fact="<?= $fact ?>"></bdi></dd></div><?php endforeach; ?></dl></section>
<div class="finance-task-feedback" role="status" aria-live="polite" hidden><p></p><a class="button secondary" data-finance-reconcile href="<?= esc(base_url('users/'.(int)$viewedUser->id),'attr') ?>" hidden><?= esc(lang('Studio.financeCheckHistory')) ?></a></div>
<div class="form-field">
<label for="payoutAmountInput">
<?= esc(lang('Finance.amount')) ?>
</label>
<input id="payoutAmountInput" name="amount" type="number" step="0.01" min="0.01" required dir="ltr">
<small id="payoutAmountHelp">
</small>
</div>
<div class="form-field">
<label for="payoutMethodInput">
<?= esc(lang('Finance.paymentMethod')) ?>
</label>
<select id="payoutMethodInput" name="payment_method">
<?php foreach(['cash'=>'cash','card'=>'card','bank_transfer'=>'bankTransfer','check'=>'check','other'=>'other'] as $value=>$label): ?>
<option value="<?= $value ?>">
<?= esc(lang('Finance.'.$label)) ?>
</option>
<?php endforeach; ?>
</select>
</div>
<div class="form-field" id="payoutLiquidityAccountField" hidden>
<label for="payoutLiquidityAccountInput">
<?= esc(lang('Finance.paidFromAccount')) ?>
</label>
<select id="payoutLiquidityAccountInput" name="liquidity_account">
<?php foreach(['bank','undeposited_checks'] as $account): ?>
<option value="<?= $account ?>">
<?= esc(lang('Finance.liquidityAccount.'.$account)) ?>
</option>
<?php endforeach; ?>
</select>
<small>
<?= esc(lang('Finance.checkOutgoingAccountHelp')) ?>
</small>
</div>
<div class="form-field">
<label for="payoutDateInput">
<?= esc(lang('Finance.paidDate')) ?>
</label>
<input id="payoutDateInput" name="paid_date" type="date" required>
</div>
<div class="form-field staff-payout-notes">
<label for="payoutNotesInput">
<?= esc(lang('Finance.notes')) ?>
</label>
<textarea id="payoutNotesInput" name="notes" rows="2">
</textarea>
</div>
</div><footer class="finance-inline-modal-actions"><button type="button" class="button secondary" data-close><?= esc(lang('Studio.cancel')) ?></button><button type="submit" class="button primary">
<?= esc(lang('Finance.recordPaymentFromLedger')) ?>
</button>
</footer></form>
</dialog>
<?php endif; ?>
<?= view('users/partials/studio_action_dialog') ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if (!empty($workspace)): ?>
<script src="<?= base_url('assets/js/doctor-workspace.js') ?>?v=<?= esc(asset_version('assets/js/doctor-workspace.js')) ?>" defer></script>
<?php endif ?>
<script src="<?= base_url('assets/js/studio-management.js') ?>?v=<?= esc(asset_version('assets/js/studio-management.js')) ?>" defer>
</script>
<?php if($canEditFinance): ?><?= view('components/studio_finance_task_assets') ?><?php endif; ?>
<script src="<?= base_url('assets/js/studio-staff.js') ?>?v=<?= esc(asset_version('assets/js/studio-staff.js')) ?>" defer>
</script>
<?= $this->endSection() ?>
