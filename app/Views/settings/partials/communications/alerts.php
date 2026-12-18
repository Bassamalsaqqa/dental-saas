<section class="form-section">
    <header>
        <h2><?= esc(lang('UI.settingsPersonalAlerts')) ?></h2>
        <p><?= esc(lang('UI.settingsPersonalAlertsDesc')) ?></p>
    </header>
    <?php if (empty($alerts)): ?>
        <p class="form-notice form-notice--error" role="alert"><?= esc(lang('Studio.alertUnavailable')) ?></p>
    <?php else: ?>
        <?php
        $values = $alerts['values'];
        $feedback = $settingsEdit && ($alertFeedback['membership'] ?? null) === $alerts['id'];
        $retry = $feedback && !$alertFeedback['saved'];
        if ($retry) {
            $values = $alertFeedback['values'];
        }
        ?>
        <?php if ($retry): ?>
            <p class="form-notice form-notice--error" role="alert"><?= esc(lang('Studio.alertRetry')) ?></p>
        <?php elseif ($feedback && $values === $alertFeedback['values']): ?>
            <p role="status"><?= esc(lang('Studio.noticePreferencesSaved')) ?></p>
        <?php endif; ?>
        <form method="post" action="<?= base_url('settings/notifications/update') ?>" data-settings-form>
            <?= csrf_field() ?>
            <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
            <input type="hidden" name="rendered_membership_id" value="<?= (int) $alerts['id'] ?>">
            <div class="settings-alert-preferences">
                <?php foreach (['email_notifications'=>'Studio.alertEmail', 'sms_notifications'=>'Studio.alertSms',
                    'appointment_created'=>'Studio.alertAppointments', 'low_stock_alerts'=>'Studio.alertStock'] as $key => $label): ?>
                    <label class="settings-switch">
                        <span><?= esc(lang($label)) ?></span>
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
