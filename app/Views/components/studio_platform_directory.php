<?php
include APPPATH . 'Views/layouts/partials/studio_icons.php';

$clinicList = ($directory_mode ?? 'clinics') === 'clinics';
$resource = $clinicList ? 'clinics' : 'users';
$heading = lang($clinicList ? 'UI.cpClinics' : 'UI.cpUsers');
$columns = $clinicList
    ? ['name'=>'platformClinic', 'status'=>'status', 'plan_name'=>'planName', 'admin_email'=>'platformAdministrator', 'mrr'=>'platformMrr']
    : ['name'=>'psName', 'role'=>'platformProfileRole', 'clinic_names'=>'platformMemberships', 'status'=>'status', 'created_on'=>'platformCreatedAt'];
$statusLabels = $clinicList
    ? ['active'=>'platformStatus_active', 'inactive'=>'platformStatus_inactive', 'suspended'=>'platformStatus_suspended']
    : ['active'=>'platformLoginActive', 'inactive'=>'platformLoginInactive'];
$counts = ['total'=>'platformCount', 'active'=>'platformActive'];
if (!$clinicList) $counts['new'] = 'platformNewThisMonth';
$labels = [
    'loading'=>'Studio.platformLoadResults', 'failed'=>'Studio.platformLoadFailed', 'empty'=>'Studio.emptyList',
    'review'=>'Studio.actions', 'open'=>$clinicList ? 'UI.openFullPage' : 'Studio.platformOpenProfile',
    'unconfirmed'=>'Studio.platformActionUnconfirmed', 'showing'=>'Studio.platformShowing', 'of'=>'Studio.platformOf',
    'status'=>'Studio.status', 'name'=>'Studio.' . $columns['name'], 'email'=>'Studio.platformEmail',
] + ($clinicList ? [
    'suspend'=>'Studio.platformSuspendClinic', 'reactivate'=>'Studio.platformReactivateClinic',
    'terminate'=>'Studio.platformTerminateClinic', 'impersonate'=>'Studio.platformImpersonate', 'enter'=>'Studio.platformEnterSupport',
    'suspendHelp'=>'Studio.platformSuspendHelp', 'reactivateHelp'=>'Studio.platformReactivateHelp',
    'terminateHelp'=>'Studio.platformTerminateHelp', 'impersonateHelp'=>'Studio.platformImpersonateHelp',
    'plan'=>'Studio.planName', 'noPlan'=>'Studio.platformNoPlan', 'mrr'=>'Studio.platformMrr', 'slug'=>'Studio.pcSlug',
    'admin'=>'Studio.platformAdministrator', 'adminState'=>'Studio.platformAdminState', 'adminSource'=>'Studio.platformAdminSource',
    'designated'=>'Studio.platformAdminExplicit', 'fallback'=>'UI.legacyAdminCandidate', 'missing'=>'UI.clinicAdminStateUserMissing',
    'healthy'=>'UI.clinicAdminStateHealthy', 'disabled_user'=>'UI.clinicAdminStateDisabled',
    'inactive_membership'=>'UI.clinicAdminStateInactiveMembership', 'missing_authority'=>'UI.clinicAdminStateMissingAuthority',
    'unassigned'=>'Studio.platformAdminNone',
] : [
    'enable'=>'Studio.platformEnableAccount', 'disable'=>'Studio.platformDisableAccount',
    'enableHelp'=>'Studio.platformEnableHelp', 'disableHelp'=>'Studio.platformDisableHelp',
    'restoreAccess'=>'PlatformAccount.restoreAccess', 'disableAccess'=>'PlatformAccount.disableAccess',
    'noLogin'=>'DoctorScheduleSettings.noLogin',
    'role'=>'Studio.platformProfileRole', 'clinics'=>'Studio.platformMemberships', 'created'=>'Studio.platformCreatedAt',
    'Super Admin'=>'Studio.platformSuperAdmin', 'Clinic Staff'=>'Studio.platformClinicStaff', 'User'=>'Studio.platformUserOnly',
]);
$config = [
    'mode'=>$resource, 'url'=>base_url('controlplane/' . $resource), 'base'=>base_url('controlplane'),
    'actorId'=>(int) session('user_id'), 'columns'=>array_keys($columns),
    'labels'=>array_map(static fn ($key) => lang($key), $labels),
    'statuses'=>array_map(static fn ($key) => lang('Studio.' . $key), $statusLabels),
];
?>
<header class="page-title-row">
    <div>
        <h1><?= esc($heading) ?></h1>
        <dl class="platform-directory-summary">
            <?php foreach ($counts as $key=>$label): ?>
                <div>
                    <dt><?= esc(lang('Studio.' . $label)) ?></dt>
                    <dd><?= isset($stats[$key]) ? number_format((int) $stats[$key]) : '—' ?></dd>
                </div>
            <?php endforeach ?>
        </dl>
    </div>
    <?php if ($clinicList): ?>
        <a class="button primary" href="<?= base_url('controlplane/onboarding/clinic/create') ?>">
            <?= $studioIcon('plus') ?> <?= esc(lang('Studio.platformAddClinic')) ?>
        </a>
    <?php endif ?>
</header>
<?php if (!$clinicList && !empty($platformOutcome['error'])): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc($platformOutcome['error']) ?></p>
<?php elseif (session('error')): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(session('error')) ?></p>
<?php endif ?>

<section class="form-section" id="platform-directory" data-mode="<?= $resource ?>">
    <form id="platform-directory-filters" class="platform-directory-filters" method="get">
        <div class="form-field">
            <label for="platform-directory-search"><?= esc(lang($clinicList ? 'Studio.platformFindClinics' : 'Studio.platformFindUsers')) ?></label>
            <input type="search" id="platform-directory-search" name="q" value="<?= esc($filters['q'] ?? '', 'attr') ?>" autocomplete="off" dir="auto">
        </div>
        <div class="form-field">
            <label for="platform-directory-status"><?= esc(lang('Studio.status')) ?></label>
            <select id="platform-directory-status" name="status">
                <option value=""><?= esc(lang('Studio.all')) ?></option>
                <?php foreach ($config['statuses'] as $value=>$label): ?>
                    <option value="<?= $value ?>" <?= ($filters['status'] ?? '') === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <?php if ($clinicList): ?>
            <div class="form-field">
                <label for="platform-directory-plan"><?= esc(lang('Studio.planName')) ?></label>
                <select id="platform-directory-plan" name="plan_id">
                    <option value=""><?= esc(lang('Studio.platformAllPlans')) ?></option>
                    <?php foreach (($plans ?? []) as $plan): ?>
                        <option value="<?= (int) $plan['id'] ?>" <?= (int) ($filters['plan_id'] ?? 0) === (int) $plan['id'] ? 'selected' : '' ?>>
                            <?= esc($plan['name']) ?>
                        </option>
                    <?php endforeach ?>
                </select>
            </div>
        <?php endif ?>
        <button class="button primary" type="submit"><?= esc(lang('Inventory.filter')) ?></button>
        <button class="button secondary" type="button" data-directory-reset><?= esc(lang('Studio.reset')) ?></button>
    </form>
    <div class="platform-directory-heading">
        <details class="platform-directory-tools">
            <summary><?= esc(lang('Studio.platformDirectoryTools')) ?></summary>
            <div>
                <div class="form-field">
                    <label for="platform-directory-order"><?= esc(lang('Studio.platformSortBy')) ?></label>
                    <select id="platform-directory-order">
                        <?php foreach (array_values($columns) as $index=>$header): ?>
                            <?php foreach (['asc'=>'platformAscending','desc'=>'platformDescending'] as $direction=>$label): ?>
                                <option value="<?= $index . ':' . $direction ?>"><?= esc(lang('Studio.' . $header) . ' · ' . lang('Studio.' . $label)) ?></option>
                            <?php endforeach ?>
                        <?php endforeach ?>
                    </select>
                </div>
                <div class="form-field">
                    <label for="platform-directory-length"><?= esc(lang('ActivityLog.show')) ?></label>
                    <select id="platform-directory-length"><?php include APPPATH . 'Views/components/page_sizes.php' ?></select>
                </div>
                <button type="button" class="button secondary" data-directory-csv disabled><?= esc(lang('Studio.platformExportPage')) ?></button>
                <button type="button" class="button secondary" data-directory-print disabled><?= esc(lang('Studio.platformPrintPage')) ?></button>
                <button type="button" class="button secondary" data-directory-refresh><?= esc(lang('ActivityLog.refresh')) ?></button>
            </div>
        </details>
        <noscript><?= esc(lang('Studio.platformDirectoryNoScript')) ?></noscript>
        <p class="platform-directory-feedback" role="status" data-directory-feedback tabindex="-1"></p>
    </div>
    <button type="button" class="button secondary" data-directory-retry hidden><?= esc(lang('Studio.retry')) ?></button>
    <table class="studio-grid" id="platform-directory-table" data-stack-records
           data-grid-widths="<?= $clinicList ? '21,11,15,23,13,17' : '25,13,23,12,15,12' ?>" aria-label="<?= esc($heading, 'attr') ?>">
        <thead>
            <tr>
                <?php foreach ([...array_values($columns), 'actions'] as $label): ?>
                    <th scope="col"><?= esc(lang('Studio.' . $label)) ?></th>
                <?php endforeach ?>
            </tr>
        </thead>
        <tbody></tbody>
    </table>
    <nav class="platform-directory-pagination" aria-label="<?= esc($heading, 'attr') ?>">
        <button class="button secondary" type="button" data-directory-prev disabled><?= esc(lang('Studio.previous')) ?></button>
        <span data-directory-page></span>
        <button class="button secondary" type="button" data-directory-next disabled><?= esc(lang('Studio.next')) ?></button>
    </nav>
</section>

<dialog id="platform-directory-review" class="platform-directory-review" aria-labelledby="platform-directory-title">
    <header>
        <div>
            <h2 id="platform-directory-title" dir="auto"></h2>
            <p data-directory-reference dir="ltr"></p>
        </div>
        <button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
    </header>
    <div class="platform-directory-review-body">
        <dl></dl>
        <nav class="platform-directory-review-actions"></nav>
        <p class="platform-directory-lock"><?= esc(lang('IonAuth.delete_disabled_label')) ?></p>
    </div>
</dialog>
<dialog id="platform-directory-confirm" class="help-dialog" aria-labelledby="platform-directory-confirm-title" aria-describedby="platform-confirm-person platform-confirm-help">
    <header>
        <h2 id="platform-directory-confirm-title"></h2>
        <button class="icon-button" type="button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
    </header>
    <div class="platform-directory-confirm-body">
        <p id="platform-confirm-person" data-directory-confirm-name dir="auto"></p>
        <p id="platform-confirm-help" data-directory-confirm-help></p>
        <div class="form-field" data-terminate-field hidden>
            <label for="platform-terminate-name"><?= esc(lang('Studio.platformTypeClinicName')) ?></label>
            <input id="platform-terminate-name" autocomplete="off" dir="auto">
        </div>
        <p role="alert" data-directory-confirm-error hidden tabindex="-1"></p>
    </div>
    <footer>
        <button class="button secondary" type="button" data-close><?= esc(lang('Studio.cancel')) ?></button>
        <button class="button primary" type="button" data-directory-proceed><?= esc(lang('Studio.confirm')) ?></button>
    </footer>
</dialog>
<script id="platform-directory-config" type="application/json">
<?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>
</script>
