<?php
helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$settingsTab = $active_tab;
$settingsSub = $active_subtab;
$settingsPage = $settingsTab === 'communications' ? $communicationLabels[$settingsSub] : $settingsNav[$settingsTab];
$settingsEdit = has_permission('settings', 'edit');
$settingsViewData = array_merge($this->getData(), compact('settingsEdit', 'settingsSub'));
$appearance = config('StudioThemes')->enabled && has_permission('settings', 'view')
    && (new \App\Services\PermissionService())->hasAnyRole((int) session('user_id'), ['clinic_admin', 'practice_manager']);
$partial = $settingsTab === 'communications'
    ? 'communications/' . (in_array($settingsSub, ['email', 'sms'], true) ? 'connection' : $settingsSub)
    : $settingsTab;
if ($settingsTab === 'hours') {
    $settingsViewData['canAddDoctor'] = has_permission('users', 'create');
    $settingsViewData['canViewDoctor'] = has_permission('users', 'view');
    $settingsViewData['canBook'] = has_permission('appointments', 'create');
}
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-settings.css') ?>?v=<?= esc(asset_version('assets/css/studio-settings.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="settings-workspace">
    <header class="settings-heading">
        <div>
            <p><?= esc(lang('UI.menuSettings')) ?> · <bdi><?= esc($settings['clinic_name'] ?? $clinic['name'] ?? 'Denta+') ?></bdi></p>
            <h1><?= esc(lang($settingsPage)) ?></h1>
        </div>
        <?php if (in_array($settingsTab, ['system','hours'], true)): ?>
            <p><?= esc(lang('TenantMisc.timezone')) ?> <bdi dir="ltr"><?= esc($settings['timezone'] ?? '') ?></bdi></p>
        <?php endif ?>
    </header>
<?php
$scopedFeedback = !empty($settingsRecovery) || in_array($partial, [
    'clinic', 'system', 'hours', 'kiosk', 'communications/connection',
], true);
$settingsErrors = $scopedFeedback || $settingsTab === 'subscription'
    ? ($settingsRecovery['errors'] ?? [])
    : (is_array(session('errors')) ? session('errors') : []);
$settingsError = !empty($settingsRecovery) ? ($settingsRecovery['message'] ?? null) : session('error');
if (isset($settingsRecovery['success'])): ?>
    <p class="form-notice" role="status" tabindex="-1" autofocus><?= esc(lang($settingsRecovery['success'])) ?></p>
<?php endif ?>
<?php if (($partial !== 'communications/alerts' || empty($alertFeedback)) && ($settingsError || $settingsErrors)): ?>
    <section class="form-notice form-notice--error" role="alert" tabindex="-1" data-settings-errors
             <?php if ($partial === 'communications/connection' && isset($settingsRecovery['connection'])): ?>
                 data-connection-error="<?= esc($settingsSub, 'attr') ?>"
             <?php endif ?>>
        <h2><?= esc(lang('Studio.checkFields')) ?></h2>
        <?php if ($settingsError): ?><p><?= esc($settingsError) ?></p><?php endif ?>
        <?php if ($settingsErrors): ?>
            <ul>
            <?php foreach ($settingsErrors as $key => $message): ?>
                <li><a href="#setting-<?= esc($key === 'clinic_logo_path' ? 'clinic_logo' : $key,'attr') ?>"><?= esc($message) ?></a></li>
            <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
<?php endif ?>
<div class="settings-layout">
    <button id="settings-menu" class="button secondary" type="button" aria-controls="settings-sections" aria-expanded="true" hidden>
        <?= $studioIcon('menu') ?> <?= esc(lang('UI.settingsMenu')) ?>
    </button>
    <nav class="settings-navigation" id="settings-sections" aria-label="<?= esc(lang('UI.settingsMenu'),'attr') ?>">
        <?php foreach ($settingsNav as $tab => $label): ?>
            <?php if ($tab === 'communications'): ?>
                <h2><?= esc(lang($label)) ?></h2>
                <?php foreach ($communicationLabels as $channel => $key): ?>
                    <a href="<?= base_url('settings?tab=communications&subtab=' . $channel) ?>"
                       <?= $settingsTab === $tab && $channel === $settingsSub ? 'aria-current="page"' : '' ?>>
                        <span><?= esc(lang($key)) ?></span>
                    </a>
                <?php endforeach ?>
            <?php else: ?>
                <?php if ($tab === 'system'): ?><h2><?= esc(lang('Studio.settingsManage')) ?></h2><?php endif ?>
                <a href="<?= base_url('settings?tab=' . $tab) ?>" <?= $tab === $settingsTab ? 'aria-current="page"' : '' ?>>
                    <span><?= esc(lang($label)) ?></span>
                </a>
            <?php endif ?>
        <?php endforeach ?>
        <?php if ($appearance): ?>
            <a href="<?= base_url('settings/appearance') ?>"><span><?= esc(lang('Themes.title')) ?></span></a>
        <?php endif ?>
    </nav>
    <div class="settings-content">
        <?php if (!$settingsEdit && in_array($settingsTab, ['clinic','system','subscription','kiosk'], true)): ?>
            <p class="settings-help"><?= esc(lang('Studio.channelNoAccess')) ?></p>
        <?php endif ?>
        <?= view('settings/partials/' . $partial, $settingsViewData) ?>
    </div>
</div>
<?php if ($settingsEdit && in_array($settingsTab, ['clinic', 'subscription'], true)): ?>
    <?php require __DIR__ . '/partials/change_review.php' ?>
<?php endif ?>
<dialog class="help-dialog" id="settings-confirm" aria-labelledby="settings-confirm-title"><header><h2 id="settings-confirm-title"><?= esc(lang('Studio.confirmAction')) ?></h2><button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="settings-confirm-body"><p id="settings-confirm-message"></p><p id="settings-check-progress" role="status" tabindex="-1" hidden><?= esc(lang('UI.toastProcessingTitle')) ?></p><p id="settings-confirm-error" class="form-notice form-notice--error" role="alert" hidden></p><footer><button type="button" class="button secondary" data-close><?= esc(lang('Studio.cancel')) ?></button><button type="button" class="button primary" id="settings-confirm-proceed"><?= esc(lang('Studio.confirmAction')) ?></button></footer></div></dialog>
<dialog class="help-dialog" id="settings-discard" aria-labelledby="settings-discard-title"><header><h2 id="settings-discard-title"><?= esc(lang('Studio.discardTitle')) ?></h2><button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="settings-confirm-body">
    <p data-other-edits hidden><?= esc(lang('Studio.settingsOtherEdits')) ?></p>
    <footer><button type="button" class="button secondary" data-close><?= esc(lang('Studio.keepEditing')) ?></button><button type="button" class="button primary" id="settings-discard-go" data-save-only="<?= esc(lang('Studio.settingsSaveOne'), 'attr') ?>"><?= esc(lang('Studio.discardChanges')) ?></button></footer></div></dialog></div>
<script type="application/json" id="settings-ui-config"><?= json_encode(['testUrl'=>base_url('settings/testWhatsAppChannel'),'labels'=>['saved'=>lang('UI.toastSaved'),'failed'=>lang('Studio.listFailed'),'saveFailed'=>lang('Studio.channelSaveFailed'),'saving'=>lang('UI.saving'),'copy'=>lang('UI.toastKioskLinkCopied'),'copyFailed'=>lang('TenantMisc.toastCopyKioskLinkFailed'),'sendingConfirm'=>lang('Studio.settingsTestConfirm'),'loading'=>lang('Studio.loadingList')]],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><?php if ($settingsTab === 'kiosk' && !empty($kiosk_feature_enabled) && !empty($kiosk_pin_set) && !empty($settings['kiosk_enabled']) && !empty($clinic_uuid)): ?><script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" defer></script><?php endif; ?><script src="<?= base_url('assets/js/studio-settings-nav.js') ?>?v=<?= esc(asset_version('assets/js/studio-settings-nav.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-settings.js') ?>?v=<?= esc(asset_version('assets/js/studio-settings.js')) ?>" defer></script><?= $this->endSection() ?>
