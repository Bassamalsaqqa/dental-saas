<?php
$available = !empty($kiosk_feature_enabled);
$enabled = !empty($settings['kiosk_enabled']);
$recovered = isset($settingsRecovery['enabled']) && is_bool($settingsRecovery['enabled'])
    && ($settingsRecovery['revision'] ?? null) === ($kiosk_revision ?? '');
$requested = $recovered ? $settingsRecovery['enabled'] : $enabled;
$defaultEnglish = strtolower(trim((string) ($settings['kiosk_default_language'] ?? 'ar'))) === 'en';
$hasPin = !empty($kiosk_pin_set);
$ready = $available && $enabled && $hasPin && !empty($clinic_uuid);
?>
<section class="form-section">
    <?php if (!$available): ?>
        <p class="settings-warning"><?= esc(lang('UI.settingsKioskDisabledByPlan')) ?></p>
    <?php else: ?>
        <header>
            <h2><?= esc(lang($ready ? 'UI.settingsKioskReadyTitle' : 'UI.settingsKioskNeedsAttentionTitle')) ?></h2>
            <p><?= esc(lang('Studio.kioskReceptionOnly')) ?></p>
        </header>
        <dl class="settings-summary">
            <div>
                <dt><?= esc(lang('UI.settingsKiosk')) ?></dt>
                <dd><?= esc(lang($enabled ? 'UI.settingsKioskEnabledState' : 'UI.settingsKioskDisabledState')) ?></dd>
            </div>
            <div>
                <dt><?= esc(lang('UI.settingsKioskPinLabel')) ?></dt>
                <dd><?= esc(lang($hasPin ? 'UI.settingsPinSet' : 'UI.settingsPinNotSet')) ?></dd>
            </div>
            <div>
                <dt><?= esc(lang('TenantMisc.defaultLanguage')) ?></dt>
                <dd><?= esc(lang($defaultEnglish ? 'TenantMisc.english' : 'TenantMisc.arabicDefault')) ?></dd>
            </div>
        </dl>
        <?php if ($settingsEdit): ?>
            <form method="post" action="<?= base_url('settings/updateKiosk') ?>" data-settings-form<?= $recovered ? ' data-recovered' : '' ?>
                  data-kiosk-pin="<?= $hasPin ? 'set' : 'needed' ?>"
                  data-mismatch="<?= esc(lang('Studio.kioskPinMismatch'), 'attr') ?>"
                  data-required="<?= esc(lang('Studio.kioskPinNeeded'), 'attr') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
                <input type="hidden" name="kiosk_revision" value="<?= esc($kiosk_revision, 'attr') ?>">
                <label class="settings-switch">
                    <span><?= esc(lang('UI.settingsEnableKioskCheckin')) ?></span>
                    <input type="checkbox" role="switch" class="studio-switch-input" name="kiosk_enabled" value="1" <?= $requested ? 'checked' : '' ?>>
                </label>
                <div class="settings-pin-fields">
                    <?php foreach (['kiosk_pin'=>'TenantMisc.newPin', 'kiosk_pin_confirm'=>'TenantMisc.confirmPin'] as $name => $key): ?>
                        <div class="form-field">
                            <label for="setting-<?= $name ?>"><?= esc(lang($key)) ?></label>
                            <input type="password" inputmode="numeric" name="<?= $name ?>" id="setting-<?= $name ?>"
                                   autocomplete="new-password" dir="ltr" pattern="[0-9٠-٩۰-۹]{4,8}" aria-describedby="kiosk-pin-help kiosk-pin-error">
                        </div>
                    <?php endforeach ?>
                </div>
                <p class="settings-help" id="kiosk-pin-help"><?= esc(lang('Studio.kioskPinLength')) ?>
                    <?= esc(lang($hasPin ? 'TenantMisc.kioskPinHelp' : 'Studio.kioskPinNeeded')) ?>
                </p>
                <p id="kiosk-pin-error" class="form-notice form-notice--error" role="alert" hidden></p>
                <footer class="settings-save">
                    <button class="button primary" type="submit"><?= esc(lang('UI.settingsSaveKioskSettings')) ?></button>
                </footer>
            </form>
        <?php endif ?>
        <?php if ($enabled && $hasPin && !$ready): ?>
            <p class="settings-warning"><?= esc(lang('UI.toastKioskLinkNotAvailable')) ?></p>
        <?php endif ?>
    <?php endif ?>
</section>
<?php if ($ready): ?>
    <section class="form-section">
        <header><h2><?= esc(lang('UI.settingsKioskLaunchShare')) ?></h2></header>
        <div class="settings-kiosk-share">
            <div>
                <div class="form-field">
                    <label for="kioskLinkInput"><?= esc(lang('UI.settingsKioskLink')) ?></label>
                    <input id="kioskLinkInput" readonly value="<?= esc(base_url('kiosk/' . $clinic_uuid . '/check-in'), 'attr') ?>" dir="ltr">
                </div>
                <div class="settings-actions">
                    <button class="button secondary" type="button" data-copy-kiosk><?= esc(lang('UI.settingsCopyLink')) ?></button>
                    <a class="button secondary" href="<?= esc(base_url('kiosk/' . $clinic_uuid . '/check-in'), 'attr') ?>"
                       target="_blank" rel="noopener noreferrer"><?= esc(lang('UI.settingsOpenLink')) ?></a>
                    <button class="button secondary" type="button" data-download-kiosk disabled><?= esc(lang('UI.settingsDownloadQr')) ?></button>
                </div>
                <p class="settings-feedback" data-kiosk-feedback role="status"></p>
            </div>
            <div class="settings-kiosk-qr">
                <div id="kioskQrCode" data-ready="1"></div>
                <p id="kioskQrStatus" role="status" data-ready="<?= esc(lang('UI.settingsKioskQrReady'), 'attr') ?>"
                   data-failed="<?= esc(lang('UI.settingsKioskQrFailed'), 'attr') ?>"><?= esc(lang('UI.settingsKioskShareHelp')) ?></p>
            </div>
        </div>
    </section>
<?php endif ?>
