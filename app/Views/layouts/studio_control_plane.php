<?php
helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$cpLocale = strtolower((string) ($locale ?? service('request')->getLocale()));
$cpActor = (object) ($user ?? []);
$studioName = trim(($cpActor->first_name ?? '') . ' ' . ($cpActor->last_name ?? '')) ?: ($cpActor->email ?? lang('UI.cpGlobalAdmin'));
$cpPath = uri_string();
$otherLocale = $cpLocale === 'ar' ? 'en' : 'ar';
$switchLanguage = (clone current_url(true))->addQuery('lang', $otherLocale);
if (!empty($platformOutcome['token'])) $switchLanguage->addQuery('result', $platformOutcome['token']);
if (isset($languageRetry)) $switchLanguage->addQuery('retry', $languageRetry);
$languageHref = (string) $switchLanguage;
$platformSuccess = isset($platformOutcome) ? $platformOutcome['success'] : session('success');
$platformShell = $hasSearch = true;
$exitClinic = ($is_super_admin ?? false) === true && session('global_mode') === true
    ? \App\Services\PlatformClinicPreview::forSession()
    : null;
[$primaryLinks, $moreLinks] = \App\Libraries\PlatformNavigation::menu($cpPath);
$useDock = preg_match('~^controlplane/clinics/[0-9]+$~D', $cpPath) || in_array($cpPath, ['controlplane/dashboard', 'controlplane/clinics', 'controlplane/users', 'controlplane/plans', 'controlplane/plan-requests', 'controlplane/invoices', 'controlplane/roles', 'controlplane/operations', 'controlplane/whatsapp', 'controlplane/activity-log'], true);
?>
<!doctype html>
<html lang="<?= esc($cpLocale) ?>" dir="<?= $cpLocale==='ar'?'rtl':'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>
<?= esc($title??lang('UI.cpControlPlane')) ?> &middot; Denta+</title>
<meta name="theme-color" content="#153f36">
<link rel="icon" href="<?= base_url('assets/images/favicon.png') ?>">
<?php include APPPATH . 'Views/layouts/partials/studio_fonts.php'; ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio.css') ?>?v=<?= esc(asset_version('assets/css/studio.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-platform.css') ?>?v=<?= esc(asset_version('assets/css/studio-platform.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-theme.css') ?>?v=<?= esc(asset_version('assets/css/studio-theme.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-workspace.css') ?>?v=<?= esc(asset_version('assets/css/studio-workspace.css')) ?>">
<meta name="csrf-name" content="<?= csrf_token() ?>">
<meta name="csrf-token" content="<?= csrf_hash() ?>">
<meta name="csrf-header" content="<?= csrf_header() ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-scale.css') ?>?v=<?= esc(asset_version('assets/css/studio-scale.css')) ?>">
<?= $this->renderSection('styles') ?>
<?php $studioThemePlane='platform'; include APPPATH.'Views/layouts/partials/studio_effective_theme.php'; ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-controls.css') ?>?v=<?= esc(asset_version('assets/css/studio-controls.css')) ?>">
</head>
<body class="studio">
<a href="#main" class="skip">
<?= esc(lang('Studio.skip')) ?>
</a>
<div class="application platform-shell<?= $useDock ? ' with-dock' : '' ?>" id="application">
<div class="workspace" id="studio-workspace">
<?php include APPPATH . 'Views/layouts/partials/studio_toolbar.php'; ?>
<main id="main" class="canvas">
<?php if ($platformSuccess): ?>
<div class="studio-flash" role="status">
<p>
<?= esc(strip_tags((string) $platformSuccess)) ?>
</p>
</div>
<?php endif; ?>
<?= $this->renderSection('content') ?>
</main>
</div>
</div>
<div id="platform-account-menu" popover class="popover account-popover" data-studio-menu-panel>
    <div class="account-intro">
        <div class="popover-heading">
            <strong><?= esc($studioName) ?></strong>
            <?php $renderMenuClose('platform-account-menu'); ?>
        </div>
        <small><?= esc(lang('UI.cpGlobalAdmin')) ?></small>
    </div>
    <a href="<?= base_url('controlplane/users/'.(int)session('user_id')) ?>"><?= $studioIcon('user') ?><span><?= esc(lang('Studio.profile')) ?></span></a>
</div>
<dialog id="platform-search-dialog" class="command-dialog" aria-labelledby="platform-search-title">
<header>
<h2 id="platform-search-title">
<?= esc(lang('UI.cpSearchPlaceholder')) ?>
</h2>
<button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close')) ?>">
<?= $studioIcon('close') ?>
</button>
</header>
<div class="command-field">
<?= $studioIcon('search') ?>
<input id="platform-search" type="search" autocomplete="off" aria-label="<?= esc(lang('UI.cpSearchPlaceholder')) ?>" data-recent-label="<?= esc(lang('UI.cpRecentSection'),'attr') ?>"
       data-clinics="<?= esc(lang('UI.cpClinicsSection'), 'attr') ?>"
       data-users="<?= esc(lang('UI.cpUsersSection'), 'attr') ?>"
       data-pages="<?= esc(lang('UI.cpNavigationSection'), 'attr') ?>" data-url="<?= base_url('controlplane/search/global') ?>" data-base="<?= base_url() ?>" data-empty="<?= esc(lang('UI.cpNoResults'),'attr') ?>" data-error="<?= esc(lang('UI.cpSearchFailed'),'attr') ?>" data-start="<?= esc(lang('UI.cpTypeToSearch'),'attr') ?>">
</div>
<p class="studio-request-status" role="status" data-search-status data-denied="<?= esc(lang('Studio.requestDenied'),'attr') ?>" data-loading="<?= esc(lang('Studio.refreshingList'),'attr') ?>" data-previous="<?= esc(lang('Studio.previousResults'),'attr') ?>" data-ready="<?= esc(lang('Studio.listReady'),'attr') ?>"></p><div class="command-results" id="platform-search-results" aria-live="polite">
<p>
<?= esc(lang('UI.cpTypeToSearch')) ?>
</p>
</div>
</dialog>
<script src="<?= base_url('assets/js/studio.js') ?>?v=<?= esc(asset_version('assets/js/studio.js')) ?>" defer>
</script>
<script src="<?= base_url('assets/js/studio-loading.js') ?>?v=<?= esc(asset_version('assets/js/studio-loading.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-platform.js') ?>?v=<?= esc(asset_version('assets/js/studio-platform.js')) ?>" defer>
</script>
<?= view('components/studio_action_dialog',['studioIcon'=>$studioIcon]) ?>
<script src="<?= base_url('assets/js/studio-dialogs.js') ?>?v=<?= esc(asset_version('assets/js/studio-dialogs.js')) ?>" defer></script>
<?= $this->renderSection('scripts') ?>
<div id="studio-control-labels" hidden data-retry="<?= esc(lang('Studio.retry'),'attr') ?>"
     data-previous="<?= esc(lang('Studio.previous'),'attr') ?>" data-next="<?= esc(lang('Studio.next'),'attr') ?>"
     data-clear-patient="<?= esc(lang('Studio.clearPatientSelection'),'attr') ?>" data-time="<?= esc(lang('Studio.chooseTime'),'attr') ?>" data-date="<?= esc(lang('Studio.chooseDate'),'attr') ?>"></div>
<script src="<?= base_url('assets/js/studio-controls.js') ?>?v=<?= esc(asset_version('assets/js/studio-controls.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-grid.js') ?>?v=<?= esc(asset_version('assets/js/studio-grid.js')) ?>" defer></script>
<?= view('components/studio_password_controls') ?>
</body>
</html>
