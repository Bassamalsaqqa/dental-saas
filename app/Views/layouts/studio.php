<?php
include APPPATH.'Views/layouts/partials/page_context.php';
include APPPATH.'Views/layouts/partials/view_permissions.php';
include APPPATH.'Views/layouts/partials/studio_icons.php';
include APPPATH.'Views/layouts/partials/studio_platform_context.php';
$studioLocale=strtolower((string)($locale ?? service('request')->getLocale()));
$studioRtl=$studioLocale==='ar';$studioActor=(object)($user??[]);
$studioName=trim(($studioActor->first_name??'').' '.($studioActor->last_name??'')) ?: ($studioActor->email??session('email')??lang('Studio.account'));
$studioReturn=current_url(true)->__toString();
if (isset($languageRetry)) {
    $studioReturn = isset($languageRetryPath)
        ? base_url($languageRetryPath . '?retry=' . $languageRetry)
        : current_url() . '?' . http_build_query(['retry'=>$languageRetry] + service('request')->getGet());
}
$studioPageTitle=$segment1==='dashboard'?lang('Studio.today'):$resolvedPageTitle;
if($segment1==='finance')$studioPageTitle=lang('Studio.'.($segment2==='reports'?'financialAnalysis':($segment2==='payouts'?'providerBalances':'moneyWorkspace')));
$providerDirectoryLabel = provider_directory_label($v4Can);
if ($segment1 === 'providers') $studioPageTitle = lang($providerDirectoryLabel);
$activeClinicId = (int) session('active_clinic_id');
$studioAnalysisUrl = $v4Can('reports', 'view') ? 'reports' : null;
if ($studioAnalysisUrl === null && $activeClinicId > 0 && $v4Can('finance', 'reports')
    && ($can_access_finance_reports ?? (new \App\Services\PlanGuard())->canAccessFinanceReports($activeClinicId)) === true) {
    $studioAnalysisUrl = 'finance/reports';
}
$studioIsActive=static function(string $url)use($segment1,$segment2):bool{
 if($url==='providers'&&$segment1==='finance'&&$segment2==='payouts')return true;
 if($url==='finance'&&in_array($segment2,['payouts','reports'],true))return false;
 if($url==='finance/reports')return $segment1==='finance'&&$segment2==='reports';
 if($url==='reports'&&$segment1==='finance'&&$segment2==='reports')return true;
 $aliases=['patients'=>['patient','patients'],'appointments'=>['appointment','appointments'],'examinations'=>['examination','examinations'],'treatments'=>['treatment','treatments'],'prescriptions'=>['prescription','prescriptions']];
 return in_array($segment1,$aliases[$url]??[$url],true);
};
// Build the permitted destinations once. Full roles see the four daily tasks first.
$studioNav = [
    'Studio.deskWork' => [
        ['dashboard', 'Studio.today', 'home', 'dashboard'],
        ['appointments', 'Studio.deskVisits', 'calendar', 'appointments'],
        ['patients', 'UI.menuPatients', 'people', 'patients'],
        ['finance', 'Studio.deskMoney', 'wallet', 'finance'],
        ['inventory', 'UI.menuInventory', 'box', 'inventory'],
        ['providers', $providerDirectoryLabel, 'people', '@providers'],
        [$studioAnalysisUrl, 'Studio.insightsWorkspace', 'report', '@analysis'],
    ],
    'Studio.deskCare' => [
        ['examinations', 'UI.menuExaminations', 'chart', 'examinations'],
        ['treatments', 'UI.menuTreatments', 'tooth', 'treatments'],
        ['prescriptions', 'UI.menuPrescriptions', 'pill', 'prescriptions'],
    ],
    'Studio.deskAdmin' => [
        ['users', 'UI.menuUserManagement', 'people', 'users'],
        ['roles', 'UI.menuRoleManagement', 'shield', '@roles'],
        ['activity-log', 'UI.menuActivityLog', 'clock', 'activity_log'],
        ['settings', 'UI.menuSettings', 'settings', 'settings'],
    ],
];
$primaryLinks = $moreLinks = [];
foreach ($studioNav as $group => $items) {
    foreach ($items as $item) {
        [$url, $label, $icon, $permission] = $item;
        $allowed = match ($permission) {
            '@roles' => $v4Can('users', 'view') && $v4Can('users', 'roles'),
            '@providers' => $v4Can('inventory', 'view') || $v4Can('finance', 'view'),
            '@analysis' => $url !== null,
            default => $v4Can($permission, $item[4] ?? 'view'),
        };
        if (!$allowed) continue;
        $link = [$url, $label, $icon, $studioIsActive($url)];
        if (in_array($url, ['dashboard', 'appointments', 'patients', 'finance'], true)) {
            $primaryLinks[] = $link;
        } else {
            $moreLinks[$group][] = $link;
        }
    }
}
// Keep permitted destinations in reach even for staff with only administrative access.
foreach (['Studio.deskCare', 'Studio.deskWork', 'Studio.deskAdmin'] as $group) {
    while (count($primaryLinks) < 4 && !empty($moreLinks[$group])) {
        $primaryLinks[] = array_shift($moreLinks[$group]);
    }
}
$clinicName = trim((string) ($clinic['name'] ?? ''));
$allowSwitch = !$studioImpersonating && count($user_memberships ?? []) > 1;
$showClinicReference = $studioImpersonating;
if ($allowSwitch) {
    $clinicNameCounts = array_count_values(array_map('trim', array_column($user_memberships, 'clinic_name')));
    foreach ($user_memberships as $membership) {
        if ((int) $membership['clinic_id'] === $activeClinicId && $clinicNameCounts[trim($membership['clinic_name'])] > 1) {
            $showClinicReference = true;
            break;
        }
    }
}
if ($showClinicReference) {
    // The toolbar accepts plain text for both its visible and accessible labels.
    $clinicName = "\u{2066}#{$activeClinicId}\u{2069} " . $clinicName;
}
$platformEntry = $studioPlatformAdmin && !$studioImpersonating;
// Preserve an operator's explicit platform choice. On first entry use the clinic language.
$platformHref = base_url('controlplane' . (session('cp_ui_locale') ? '' : '?lang=' . $studioLocale));
$otherLocale = $studioRtl ? 'en' : 'ar';
$languageHref = base_url('language/switch/' . $otherLocale . '?return_to=' . urlencode($studioReturn));
$hasSearch = $v4Can('patients', 'view');
$platformShell = false;
$useDock = $segment2 === '' && in_array($segment1, ['dashboard', 'appointments', 'patients', 'examinations', 'treatments', 'prescriptions', 'inventory', 'providers', 'finance', 'reports', 'users', 'roles', 'activity-log'], true);
?>
<!doctype html>
<html lang="<?= esc($studioLocale) ?>" dir="<?= $studioRtl?'rtl':'ltr' ?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= esc($studioPageTitle) ?> &middot; Denta+</title>
<meta name="theme-color" content="#153f36">
<meta name="studio-context" content="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>"
      data-session="<?= esc(lang('Studio.commandSession'), 'attr') ?>"
      data-disabled="<?= esc(lang('Studio.commandAccountDisabled'), 'attr') ?>"
      data-forbidden="<?= esc(lang('Studio.commandForbidden'), 'attr') ?>"
      data-context="<?= esc(lang('Studio.contextChanged'), 'attr') ?>"
      data-reload="<?= esc(lang('Studio.reloadPage'), 'attr') ?>">
<link rel="icon" href="<?= base_url('assets/images/favicon.png') ?>">
<?php $studioFontWeights = '400;500;600;650;700;750;800'; include APPPATH . 'Views/layouts/partials/studio_fonts.php'; ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio.css') ?>?v=<?= esc(asset_version('assets/css/studio.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-theme.css') ?>?v=<?= esc(asset_version('assets/css/studio-theme.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-workspace.css') ?>?v=<?= esc(asset_version('assets/css/studio-workspace.css')) ?>">
<meta name="csrf-name" content="<?= csrf_token() ?>"><meta name="csrf-token" content="<?= csrf_hash() ?>"><meta name="csrf-header" content="<?= csrf_header() ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-scale.css') ?>?v=<?= esc(asset_version('assets/css/studio-scale.css')) ?>">
<?= $this->renderSection('styles') ?>
<?php $studioThemePlane='tenant'; include APPPATH.'Views/layouts/partials/studio_effective_theme.php'; ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-security.css') ?>?v=<?= esc(asset_version('assets/css/studio-security.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-controls.css') ?>?v=<?= esc(asset_version('assets/css/studio-controls.css')) ?>">
</head>
<body class="studio">
<a class="skip" href="#main"><?= esc(lang('Studio.skip')) ?></a>
<div class="application clinic-shell<?= $useDock ? ' with-dock' : '' ?>" id="application">
<div class="workspace" id="studio-workspace">
<?= view('components/studio_impersonation_banner', ['studioImpersonating'=>$studioImpersonating, 'clinic'=>$clinic ?? []]) ?>
<?php include APPPATH . 'Views/layouts/partials/studio_toolbar.php'; ?>
<main id="main" class="canvas"><?php if(session('success')): ?><div class="studio-flash" role="status"><?= $studioIcon('check') ?><p><?= esc(session('success')) ?></p></div><?php endif; ?><?= $this->renderSection('content') ?></main>
</div></div>
<?php if ($allowSwitch): ?>
<form method="post" action="<?= base_url('clinic/switch') ?>" id="clinic-menu" popover class="popover clinic-popover" data-studio-menu-panel>
    <?= csrf_field() ?>
    <div class="popover-heading">
        <h2><?= esc(lang('Studio.clinic')) ?></h2>
        <?php $renderMenuClose('clinic-menu'); ?>
    </div>
    <?php foreach ($user_memberships as $membership): ?>
        <?php $current = (int)$membership['clinic_id'] === $activeClinicId; ?>
        <button type="submit" name="clinic_id" value="<?= (int)$membership['clinic_id'] ?>" <?= $current ? 'disabled aria-current="true"' : '' ?>>
            <?= $studioIcon('clinic') ?>
            <span>
                <?php if ($clinicNameCounts[trim($membership['clinic_name'])] > 1): ?>
                    <bdi dir="ltr">#<?= (int) $membership['clinic_id'] ?></bdi>
                <?php endif ?>
                <bdi><?= esc($membership['clinic_name']) ?></bdi>
            </span>
            <?php if ($current): ?><?= $studioIcon('check') ?><?php endif ?>
        </button>
    <?php endforeach ?>
</form>
<?php endif ?>
<form method="post" action="<?= base_url('auth/logout') ?>" id="account-menu" popover class="popover account-popover" data-studio-menu-panel>
    <?= csrf_field() ?>
    <div class="account-intro">
        <div class="popover-heading">
            <strong><bdi><?= esc($studioName) ?></bdi></strong>
            <?php $renderMenuClose('account-menu'); ?>
        </div>
        <small><bdi><?= esc($studioActor->email ?? '') ?></bdi></small>
        <?php if ($clinicName !== ''): ?><bdi><?= esc($clinicName) ?></bdi><?php endif ?>
    </div>
    <a href="<?= base_url('profile') ?>"><?= $studioIcon('user') ?><span><?= esc(lang('Studio.profile')) ?></span></a>
    <?php if ($platformEntry): ?>
        <a href="<?= esc($platformHref, 'attr') ?>" data-studio-platform-entry><?= $studioIcon('shield') ?><span><?= esc(lang('Studio.openControlPlane')) ?></span></a>
    <?php endif ?>
    <button type="button" data-dialog="help-dialog"><?= $studioIcon('help') ?><span><?= esc(lang('Studio.deskHelp')) ?></span></button>
    <button type="submit"><?= $studioIcon('power') ?><span><?= esc(lang('Studio.signOut')) ?></span></button>
</form>
<div id="notification-menu" popover class="popover notification-popover" data-studio-menu-panel data-url="<?= base_url('api/notifications') ?>">
    <header class="popover-heading">
        <h2><?= esc(lang('Studio.notifications')) ?></h2>
        <?php $renderMenuClose('notification-menu'); ?>
    </header>
    <div class="notification-content" aria-live="polite" data-empty="<?= esc(lang('Studio.notificationEmpty'),'attr') ?>" data-help="<?= esc(lang('Studio.notificationHelp'),'attr') ?>" data-error="<?= esc(lang('Studio.notificationFail'),'attr') ?>"></div>
    <button class="text-button notification-retry" hidden><?= esc(lang('Studio.retry')) ?></button>
    <?php if ($v4Can('settings','view')): ?>
        <a class="popover-footer" href="<?= esc(base_url('settings?tab=communications&subtab=alerts'), 'attr') ?>"><?= esc(lang('UI.settingsPersonalAlerts')) ?></a>
    <?php endif ?>
</div>
<?php if ($hasSearch): ?>
<dialog id="search-dialog" aria-labelledby="search-title" class="command-dialog">
    <header>
        <h2 id="search-title"><?= esc(lang('Studio.search')) ?></h2>
        <button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close')) ?>"><?= $studioIcon('close') ?></button>
    </header>
    <div class="command-field">
        <?= $studioIcon('search') ?>
        <input type="search" id="patient-search" dir="auto" autocomplete="off"
               data-no-phone="<?= esc(lang('UI.patientNoPhone'), 'attr') ?>"
               placeholder="<?= esc(lang('Studio.patientSearchHint'), 'attr') ?>"
               aria-label="<?= esc(lang('Studio.searchStart'), 'attr') ?>"
               data-url="<?= base_url('api/search/patients') ?>" data-record-base="<?= base_url('patient/') ?>"
               data-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>" data-error="<?= esc(lang('Studio.searchFail'), 'attr') ?>">
    </div>
    <p class="studio-request-status" role="status" data-search-status
       data-denied="<?= esc(lang('Studio.requestDenied'), 'attr') ?>"
       data-loading="<?= esc(lang('Studio.refreshingList'), 'attr') ?>"
       data-previous="<?= esc(lang('Studio.previousResults'), 'attr') ?>"
       data-ready="<?= esc(lang('Studio.listReady'), 'attr') ?>"></p>
    <div id="search-results" class="command-results" aria-live="polite"><p><?= esc(lang('Studio.searchStart')) ?></p></div>
    <footer>
        <a data-directory-link href="<?= base_url('patients') ?>"><?= esc(lang('Studio.registry')) ?></a>
        <button class="button secondary" type="button" data-page-prev hidden><?= esc(lang('Studio.previous')) ?></button>
        <span data-page-label="<?= esc(lang('Studio.pageNumber'), 'attr') ?>" hidden></span>
        <button class="button secondary" type="button" data-page-next hidden><?= esc(lang('Studio.next')) ?></button>
        <kbd>Esc</kbd>
    </footer>
</dialog>
<?php endif; ?><dialog id="help-dialog" aria-labelledby="help-title" class="help-dialog"><header><div><h2 id="help-title"><?= esc(lang('Studio.help')) ?></h2><p><?= esc(lang('Studio.helpText')) ?></p></div><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close')) ?>"><?= $studioIcon('close') ?></button></header><dl><?php if ($hasSearch): ?><div><dt><?= esc(lang('Studio.command')) ?></dt><dd><kbd>Ctrl</kbd> <kbd>K</kbd> · <kbd>/</kbd></dd></div><?php endif ?><div><dt><?= esc(lang('Studio.escape')) ?></dt><dd><kbd>Esc</kbd></dd></div><div><dt><?= esc(lang('Studio.tab')) ?></dt><dd><kbd>Tab</kbd></dd></div></dl></dialog>
<script src="<?= base_url('assets/js/studio-loading.js') ?>?v=<?= esc(asset_version('assets/js/studio-loading.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio.js') ?>?v=<?= esc(asset_version('assets/js/studio.js')) ?>" defer></script>
<?= view('components/studio_action_dialog',['studioIcon'=>$studioIcon]) ?>
<script src="<?= base_url('assets/js/studio-dialogs.js') ?>?v=<?= esc(asset_version('assets/js/studio-dialogs.js')) ?>" defer></script>
<?php if($v4Can('finance','edit')): ?><?= view('components/studio_settlement_assets') ?><?php endif; ?>
<script src="<?= base_url('assets/js/search-recovery.js') ?>?v=<?= esc(asset_version('assets/js/search-recovery.js')) ?>"></script>
<?= $this->renderSection('scripts') ?>
<template id="studio-action-icons">
    <?php foreach (['edit','calendar','more','eye','print','export','plus','filter','check'] as $iconName): ?>
        <?= $studioIcon($iconName, 'si-' . $iconName) ?>
    <?php endforeach ?>
</template>
<div id="studio-control-labels" hidden data-retry="<?= esc(lang('Studio.retry'),'attr') ?>" data-previous="<?= esc(lang('Studio.previous'),'attr') ?>" data-next="<?= esc(lang('Studio.next'),'attr') ?>" data-clear-patient="<?= esc(lang('Studio.clearPatientSelection'),'attr') ?>" data-date="<?= esc(lang('Studio.chooseDate'),'attr') ?>"></div>
<script src="<?= base_url('assets/js/studio-controls.js') ?>?v=<?= esc(asset_version('assets/js/studio-controls.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-grid.js') ?>?v=<?= esc(asset_version('assets/js/studio-grid.js')) ?>" defer></script>
<?= view('components/studio_password_controls') ?>
</body></html>
