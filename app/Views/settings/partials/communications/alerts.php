<section class="form-section">
    <header>
        <p><?= esc(lang('UI.settingsPersonalAlertsDesc')) ?></p>
    </header>
    <?php
    $message = empty($alerts) || (!$settingsEdit && !empty($alertFeedback))
        ? 'Studio.alertUnavailable' : ($alertFeedback['message'] ?? null);
    $saved = $message === 'Studio.noticePreferencesSaved';
    $retry = $message === 'Studio.alertRetry';
    if ($message): ?>
        <p class="form-notice<?= $saved ? '' : ' form-notice--error' ?>" role="<?= $saved ? 'status' : 'alert' ?>"
           tabindex="-1" autofocus><?= esc(lang($message)) ?></p>
    <?php endif ?>
    <?php if (!empty($alerts)): ?>
        <?php $values = $retry ? $alertFeedback['values'] : $alerts['values']; ?>
        <form method="post" action="<?= base_url('settings/notifications/update') ?>" data-settings-form<?= $retry ? ' data-recovered' : '' ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="settings_revision" value="<?= esc($alerts['revision'], 'attr') ?>">
            <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
            <input type="hidden" name="rendered_membership_id" value="<?= (int) $alerts['id'] ?>">
            <div class="settings-alert-preferences">
                <?php foreach (['email_notifications'=>'Studio.alertEmail', 'sms_notifications'=>'Studio.alertSms',
                    'appointment_created'=>'Studio.alertAppointments', 'low_stock_alerts'=>'Studio.alertStock'] as $key => $label): ?>
                    <label class="settings-switch">
                        <span><?= esc(lang($label)) ?>
                            <?php if ($key === 'sms_notifications'): ?><small><?= esc(lang('Studio.smsPreferenceOnly')) ?></small><?php endif ?>
                        </span>
                        <input type="hidden" name="preferences[<?= $key ?>]" value="0">
                        <input type="checkbox" role="switch" class="studio-switch-input" name="preferences[<?= $key ?>]"
                               value="1" <?= $values[$key] ? 'checked' : '' ?> <?= $settingsEdit ? '' : 'disabled' ?>>
                    </label>
                <?php endforeach; ?>
            </div>
            <?php if ($settingsEdit): ?>
                <footer class="settings-save"><button type="submit" class="button primary"><?= esc(lang('UI.settingsSavePreferences')) ?></button></footer>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</section>
