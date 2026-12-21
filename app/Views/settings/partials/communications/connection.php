<?php
$email = $settingsSub === 'email';
$canWrite = $settingsEdit && $editor['readable'];
$draft = $canWrite ? ($editor['retry'] ?? null) : null;
$config = ($draft['fields'] ?? []) + $editor['config'];
$reenter = !empty($draft['reenter']);
?>
<section class="form-section">
    <header>
        <p><?= esc(lang($email ? 'Studio.channelEmailHelp' : 'Studio.smsUnavailable')) ?></p>
    </header>
    <?php if (!$editor['readable']): ?>
        <p class="settings-warning" role="alert"><?= esc(lang('Studio.channelUnreadable')) ?></p>
    <?php else: ?>
        <?php if (!$settingsEdit): ?>
            <p class="settings-help"><?= esc(lang('Studio.channelNoAccess')) ?></p>
        <?php endif ?>
        <form method="post" action="<?= base_url('settings/updateChannelConfig') ?>" data-settings-config="<?= $email ? 'email' : 'sms' ?>" data-settings-form<?= $draft ? ' data-recovered' : '' ?>>
            <?php if ($draft): ?>
                <p class="form-notice" data-channel-retry><?= esc(lang($reenter ? 'Studio.channelRetryProtected' : 'Studio.channelRetry')) ?></p>
            <?php endif ?>
            <?= csrf_field() ?>
            <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
            <input type="hidden" name="channel_type" value="<?= $email ? 'email' : 'sms' ?>">
            <input type="hidden" name="channel_revision" value="<?= esc($editor['revision'], 'attr') ?>">
            <input type="hidden" name="action" value="save_config">
            <fieldset class="settings-channel-fields" <?= $canWrite ? '' : 'disabled' ?>>
                <?php include __DIR__ . ($email ? '/email.php' : '/sms.php'); ?>
            </fieldset>
            <?php if ($canWrite): ?>
                <?php if ($editor['validated']): ?>
                    <label class="settings-switch" data-confirm-change>
                        <span><?= esc(lang('Studio.channelConfirmChange')) ?></span>
                        <input type="checkbox" name="confirm_change" value="1">
                    </label>
                <?php endif ?>
                <footer class="settings-save">
                    <p class="settings-feedback" tabindex="-1" role="status" data-settings-feedback></p>
                    <button type="submit" class="button primary"><?= esc(lang($email ? 'UI.settingsSaveSmtp' : 'UI.settingsSaveGateway')) ?></button>
                </footer>
            <?php endif ?>
        </form>
    <?php endif ?>
</section>
