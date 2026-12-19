<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php';
$settingsTab = $active_tab ?? 'clinic';
$communicationLabels = ['channels'=>'UI.settingsChannels','email'=>'UI.settingsEmailSettings','sms'=>'UI.settingsSmsGateway','whatsapp'=>'UI.settingsWhatsApp','alerts'=>'UI.settingsPersonalAlerts'];
$settingsSub = isset($communicationLabels[$active_subtab ?? '']) ? $active_subtab : 'channels';
$settingsNav=['clinic'=>['UI.settingsClinicProfile','clinic'],'hours'=>['UI.settingsOperations','clock'],'kiosk'=>['UI.settingsKiosk','calendar'],'communications'=>['UI.settingsCommunications','message'],'system'=>['UI.settingsSystemTab','settings'],'subscription'=>['UI.settingsSubscription','wallet'],'backup'=>['TenantMisc.backupRestore','shield']];if(!isset($settingsNav[$settingsTab]))$settingsTab='clinic';$settingsEdit=has_permission('settings','edit');$settingsViewData=array_merge($this->getData(),['settingsEdit'=>$settingsEdit,'settingsSub'=>$settingsSub]);
if ($settingsTab === 'hours') {
    $settingsViewData['canAddDoctor'] = has_permission('users', 'create');
    $settingsViewData['canViewDoctor'] = has_permission('users', 'view');
    $settingsViewData['canBook'] = has_permission('appointments', 'create');
}
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-settings.css') ?>?v=<?= esc(asset_version('assets/css/studio-settings.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="settings-workspace"><header class="record-heading"><div><h1><?= esc(lang('UI.menuSettings')) ?></h1><p><?= esc($settings['clinic_name']??$clinic['name']??'Denta+') ?></p></div><dl class="workspace-counts"><div><dt><?= esc(lang('TenantMisc.timezone')) ?></dt><dd class="settings-context-value" dir="ltr"><?= esc($settings['timezone']??'Asia/Jerusalem') ?></dd></div></dl></header>
<?php
$settingsErrors = in_array($settingsTab, ['clinic', 'system', 'subscription'], true)
    ? ($settingsRecovery['errors'] ?? [])
    : (is_array(session('errors')) ? session('errors') : []);
$settingsError = $settingsRecovery['message'] ?? session('error');
if ($settingsError || $settingsErrors): ?><section class="form-notice form-notice--error" role="alert"><h2><?= esc(lang('Studio.checkFields')) ?></h2><?php if($settingsError): ?><p><?= esc($settingsError) ?></p><?php endif; ?><ul><?php foreach($settingsErrors as $key=>$message): ?><li><a href="#setting-<?= esc($key,'attr') ?>"><?= esc($message) ?></a></li><?php endforeach; ?></ul></section><?php endif; ?>
<div class="settings-layout">
<button id="settings-menu" class="button secondary" type="button" aria-controls="settings-sections" aria-expanded="true" hidden>
    <?= $studioIcon('menu') ?> <?= esc(lang('UI.settingsMenu')) ?>
</button>
<nav class="settings-navigation" id="settings-sections" aria-label="<?= esc(lang('UI.settingsMenu'),'attr') ?>">
    <?php foreach ($settingsNav as $tab => [$label, $icon]): ?>
        <?php if ($tab === 'communications'): ?>
            <?php foreach ($communicationLabels as $channel => $key): ?>
                <a href="<?= base_url('settings?tab=communications&subtab=' . $channel) ?>"
                   <?= $settingsTab === $tab && $channel === $settingsSub ? 'aria-current="page"' : '' ?>>
                    <?= $studioIcon($icon) ?><span><?= esc(lang($key)) ?></span>
                </a>
            <?php endforeach ?>
        <?php else: ?>
            <a href="<?= base_url('settings?tab=' . $tab) ?>" <?= $tab === $settingsTab ? 'aria-current="page"' : '' ?>>
                <?= $studioIcon($icon) ?><span><?= esc(lang($label)) ?></span>
            </a>
        <?php endif ?>
    <?php endforeach ?>
    <?php if(config('StudioThemes')->enabled && has_permission('settings','view') && (new \App\Services\PermissionService())->hasAnyRole((int)session('user_id'),['clinic_admin','practice_manager'])): ?><a href="<?= base_url('settings/appearance') ?>"><?= $studioIcon('settings') ?><span><?= esc(lang('Themes.title')) ?></span></a><?php endif ?></nav><div class="settings-content"><?php if($settingsTab==='communications'): ?><?= view('settings/partials/communications/'.$settingsSub,$settingsViewData) ?><?php else: ?><?= view('settings/partials/'.$settingsTab,$settingsViewData) ?><?php endif; ?></div></div>
<dialog class="help-dialog" id="settings-confirm" aria-labelledby="settings-confirm-title"><header><h2 id="settings-confirm-title"><?= esc(lang('Studio.confirmAction')) ?></h2><button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="settings-confirm-body"><p id="settings-confirm-message"></p><p id="settings-confirm-error" class="form-notice form-notice--error" role="alert" hidden></p><footer><button type="button" class="button secondary" data-close><?= esc(lang('Studio.cancel')) ?></button><button type="button" class="button primary" id="settings-confirm-proceed"><?= esc(lang('Studio.confirmAction')) ?></button></footer></div></dialog>
<dialog class="help-dialog" id="settings-discard" aria-labelledby="settings-discard-title"><header><h2 id="settings-discard-title"><?= esc(lang('Studio.discardTitle')) ?></h2><button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="settings-confirm-body"><footer><button type="button" class="button secondary" data-close><?= esc(lang('Studio.keepEditing')) ?></button><button type="button" class="button primary" id="settings-discard-go"><?= esc(lang('Studio.discardChanges')) ?></button></footer></div></dialog></div>
<script type="application/json" id="settings-ui-config"><?= json_encode(['configUrl'=>base_url('settings/updateChannelConfig'),'toggleUrl'=>base_url('settings/toggleChannel'),'testUrl'=>base_url('settings/testWhatsAppChannel'),'labels'=>['saved'=>lang('UI.toastSaved'),'failed'=>lang('Studio.listFailed'),'copy'=>lang('UI.toastKioskLinkCopied'),'copyFailed'=>lang('UI.toastCopyKioskLinkFailed'),'sendingConfirm'=>lang('Studio.settingsTestConfirm'),'loading'=>lang('Studio.loadingList')]],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><?php if($settingsTab==='kiosk'): ?><script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" defer></script><?php endif; ?><script src="<?= base_url('assets/js/studio-settings.js') ?>?v=<?= esc(asset_version('assets/js/studio-settings.js')) ?>" defer></script><?= $this->endSection() ?>
