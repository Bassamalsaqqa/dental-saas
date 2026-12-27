<?php
$statusPageCode = $statusPageCode ?? 500;
$statusPageCode = (is_int($statusPageCode) || is_string($statusPageCode)) && preg_match('/^[45][0-9]{2}$/D', (string) $statusPageCode)
    ? (int) $statusPageCode : 500;
$statusContextReason = isset($statusContextReason) && is_string($statusContextReason) ? $statusContextReason : null;
$statusRequestMethod = isset($statusRequestMethod) && is_string($statusRequestMethod) ? strtoupper($statusRequestMethod) : 'GET';
$statusMessage = in_array($statusPageCode, [400, 404, 500], true) ? $statusPageCode : 'Other';
$request = service('request');
$validLocale = static function (mixed $value): ?string {
    $locale = is_string($value) ? strtolower(trim($value)) : '';
    return in_array($locale, ['en', 'ar'], true) ? $locale : null;
};
$requestedStatusLocale = $validLocale($request->getGet('lang'));
$statusLocale = $requestedStatusLocale ?? $validLocale($request->getLocale()) ?? 'en';
$workspace = 'dashboard';
$workspaceLabel = 'statusWorkspace';
$clinicChoice = false;
$canExitGlobal = false;
$csrf = null;
$visitId = null;
try {
    // Status pages do not need a membership lookup. Each destination revalidates access.
    // Rendering must still work when the underlying failure was a session outage.
    $statusSession = service('session');
    $signedIn = (int) $statusSession->get('user_id') > 0 && $statusSession->get('identity');
    $global = $signedIn && $statusSession->get('global_mode') === true;
    $visiting = $signedIn && ($statusSession->get('is_impersonating') || $statusSession->get('impersonated_clinic_id')
        || $statusSession->get('impersonation_visit') !== null);
    $statusLocale = $requestedStatusLocale
        ?? $validLocale($statusSession->get($global || $visiting ? 'cp_ui_locale' : 'ui_locale'))
        ?? $statusLocale;
    if (!$signedIn) {
        $workspace = 'auth/login';
        $workspaceLabel = 'statusSignIn';
    } elseif ($visiting) {
        // Never create a visit while handling a failed request. The exit controller
        // rechecks the operator, clinic, authority and binding before changing mode.
        if ($statusSession->get('impersonation_visit') !== null) {
            $visit = $statusSession->get('impersonation_visit');
            $visitId = \App\Libraries\ImpersonationVisit::forForm();
            $csrf = csrf_field();
        }
    } else {
        if ($global) {
            $workspace = 'controlplane/dashboard';
            $workspaceLabel = 'openControlPlane';
            if ($statusPageCode === 404 && $statusContextReason === 'global_mode_active') {
                $statusPerm = service('permission') ?? new \App\Services\PermissionService();
                $canExitGlobal = $statusPerm->isSuperAdmin((int) $statusSession->get('user_id'));
            }
        }
        $clinicChoice = !$global;
        $csrf = csrf_field();
    }
} catch (\Throwable) {
    // A failed session, visit check or CSRF service must never produce a partial form.
    $csrf = null;
    $canExitGlobal = false;
}
if ($statusPageCode === 403 && $statusContextReason === 'stale_context') {
    $statusMessage = '403Context';
} elseif ($statusPageCode === 404 && $statusContextReason === 'global_mode_active' && $canExitGlobal) {
    $statusMessage = '404Global';
    $clinicChoice = false;
}
$showRecordGuidance = $statusPageCode >= 500
    || $statusMessage === '403Context'
    || ($statusMessage === '404Global' && !in_array($statusRequestMethod, ['GET', 'HEAD'], true));
$otherLocale = $statusLocale === 'ar' ? 'en' : 'ar';
$chosenLanguage = $requestedStatusLocale !== null || $workspace === 'auth/login' ? '?lang='.$statusLocale : '';
$statusCopy = static fn(string $key): string => esc(lang('Studio.status'.$key, [], $statusLocale));
$errorAssetVersion = require __DIR__ . '/asset_version.php';
?>
<!doctype html>
<html lang="<?= esc($statusLocale, 'attr') ?>" dir="<?= $statusLocale === 'ar' ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= $statusCopy($statusMessage.'Title') ?> · Denta+</title>
    <link rel="stylesheet" href="<?= base_url('assets/css/studio-theme.css') ?>?v=<?= esc($errorAssetVersion('assets/css/studio-theme.css'), 'attr') ?>">
    <link rel="stylesheet" href="<?= base_url('assets/css/studio-status.css') ?>?v=<?= esc($errorAssetVersion('assets/css/studio-status.css'), 'attr') ?>">
</head>
<body>
<header class="status-toolbar">
    <a class="status-brand" href="<?= base_url($workspace.$chosenLanguage) ?>" aria-label="Denta+" dir="ltr">denta<span>+</span></a>
    <a class="status-language" href="?lang=<?= $otherLocale ?>" lang="<?= $otherLocale ?>" hreflang="<?= $otherLocale ?>"><?= $otherLocale === 'en' ? 'English' : 'العربية' ?></a>
</header>
<main class="status-workspace">
    <section class="status-panel" aria-labelledby="status-title">
        <div class="status-context"><?= $statusCopy('Response') ?> <?= esc($statusPageCode) ?></div>
        <?php if ($visitId !== null): ?>
            <div class="status-context">
                <?= esc(lang('Studio.deskPlatform', [], $statusLocale)) ?> <bdi dir="ltr">#<?= (int) $visit['operator'] ?></bdi>
                · <?= esc(lang('Studio.platformViewingClinic', [], $statusLocale)) ?> <bdi dir="ltr">#<?= (int) $visit['clinic'] ?></bdi>
            </div>
        <?php endif ?>
        <h1 id="status-title"><?= $statusCopy($statusMessage.'Title') ?></h1>
        <p class="status-description"><?= $statusCopy($statusMessage.'Help') ?></p>
        <?php if ($showRecordGuidance): ?>
            <p class="status-guidance"><?= $statusCopy('CheckRecord') ?></p>
        <?php endif ?>
        <nav class="status-actions" aria-label="<?= $statusCopy('Actions') ?>">
            <a class="status-button" href="<?= base_url($workspace.$chosenLanguage) ?>"><?= esc(lang('Studio.'.$workspaceLabel, [], $statusLocale)) ?></a>
            <?php if ($clinicChoice): ?>
                <a class="status-button status-button--secondary" href="<?= base_url('clinic/select'.$chosenLanguage) ?>"><?= esc(lang('Studio.chooseClinic', [], $statusLocale)) ?></a>
            <?php endif ?>
            <?php if ($visitId !== null && $csrf !== null): ?>
                <form action="<?= base_url('controlplane/impersonation/exit'.$chosenLanguage) ?>" method="post">
                    <?= $csrf ?>
                    <input type="hidden" name="impersonation_visit" value="<?= esc($visitId, 'attr') ?>">
                    <button type="submit" class="status-button status-button--secondary"><?= esc(lang('Studio.returnControlPlane', [], $statusLocale)) ?></button>
                </form>
            <?php elseif ($canExitGlobal && $csrf !== null): ?>
                <form action="<?= base_url('controlplane/exit'.$chosenLanguage) ?>" method="post">
                    <?= $csrf ?>
                    <?php include APPPATH . 'Views/components/studio_context.php'; ?>
                    <button type="submit" class="status-button status-button--secondary"><?= esc(lang('UI.cpExitControlPlane', [], $statusLocale)) ?></button>
                </form>
            <?php elseif ($csrf !== null): ?>
                <form action="<?= base_url('auth/logout'.$chosenLanguage) ?>" method="post">
                    <?= $csrf ?>
                    <button type="submit" class="status-button status-button--secondary"><?= esc(lang('Studio.signOut', [], $statusLocale)) ?></button>
                </form>
            <?php endif ?>
        </nav>
    </section>
</main>
</body>
</html>
