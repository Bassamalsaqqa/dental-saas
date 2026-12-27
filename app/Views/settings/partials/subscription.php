<?php
$currentPlan = $subscription_plan['name'] ?? lang('TenantMisc.unassigned');
if (!empty($subscription['plan_id'])) $currentPlan .= ' · #' . (int) $subscription['plan_id'];
$durations = ['monthly' => 'UI.settingsDurationMonthly', 'yearly' => 'UI.settingsDurationYearly', 'lifetime' => 'UI.settingsDurationLifetime'];
$requestDraft = $settingsRecovery['planRequest'] ?? [];
$latest = $latest_plan_request ?? null;
$standing = (string) ($subscription['status'] ?? '');
$statusLabel = lang('Studio.platformStatus_' . $standing);
if ($statusLabel === 'Studio.platformStatus_' . $standing) $statusLabel = $standing ?: lang('TenantMisc.none');
?>
<section class="form-section">
    <dl class="settings-summary">
        <div><dt><?= esc(lang('UI.settingsCurrentPlan')) ?></dt><dd><?= esc($subscription_plan['name'] ?? lang('TenantMisc.unassigned')) ?></dd></div>
        <div><dt><?= esc(lang('UserRole.status')) ?></dt><dd><bdi><?= esc($statusLabel) ?></bdi></dd></div>
        <div>
            <dt><?= esc(lang('UI.settingsLatestRequest')) ?></dt>
            <dd>
                <?php if ($latest): ?>
                    <bdi dir="ltr">#<?= (int) $latest['id'] ?></bdi> · <?= esc(lang('Studio.platformStatus_' . $latest['status'])) ?>
                    <br><bdi><?= esc($latest['target_name'] ?: lang('UI.settingsPlan') . ' #' . (int) $latest['requested_plan_id']) ?></bdi>
                    · <?= esc(isset($durations[$latest['requested_duration']]) ? lang($durations[$latest['requested_duration']]) : $latest['requested_duration']) ?>
                    <br><bdi dir="ltr"><?= esc($latest['created_at'] ?? '') ?></bdi>
                <?php else: ?>
                    <?= esc(lang('UI.settingsNoPlanRequestsYet')) ?>
                <?php endif; ?>
            </dd>
        </div>
    </dl>
    <?php if ($latest): ?><p class="settings-help"><?= esc(lang('SettingsReview.request')) ?></p><?php endif ?>
</section>
<?php if ($settingsEdit): ?>
    <section class="form-section">
        <header>
            <h2><?= esc(lang('UI.settingsRequestNewPlan')) ?></h2>
            <p><?= esc(lang('Studio.planRequestReview')) ?></p>
        </header>
        <?php if (!$plans): ?>
            <p class="settings-help"><?= esc(lang('Studio.noPlansAvailable')) ?></p>
        <?php else: ?>
            <form method="post" action="<?= base_url('settings/plan-request') ?>" data-settings-form data-plan-request>
                <?= csrf_field() ?>
                <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
                <div class="settings-request-fields">
                    <div class="form-field">
                        <label for="setting-plan_id"><?= esc(lang('UI.settingsPlan')) ?></label>
                        <select data-saved="<?= esc($currentPlan, 'attr') ?>" name="plan_id" id="setting-plan_id" required>
                            <option value=""><?= esc(lang('UI.settingsSelectPlan')) ?></option>
                            <?php foreach ($plans as $plan): ?>
                                <option value="<?= (int) $plan['id'] ?>"<?= (string) ($requestDraft['plan_id'] ?? '') === (string) $plan['id'] ? ' selected' : '' ?>><?= esc($plan['name']) ?> · #<?= (int) $plan['id'] ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="setting-duration"><?= esc(lang('UI.settingsDuration')) ?></label>
                        <select name="duration" id="setting-duration" required>
                            <option value=""><?= esc(lang('SettingsReview.term')) ?></option>
                            <?php foreach ($durations as $value => $label): ?>
                                <option value="<?= $value ?>"<?= ($requestDraft['duration'] ?? '') === $value ? ' selected' : '' ?>><?= esc(lang($label)) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="setting-reason"><?= esc(lang('UI.settingsOptionalReason')) ?></label>
                        <input name="reason" id="setting-reason" dir="auto" value="<?= esc($requestDraft['reason'] ?? '', 'attr') ?>">
                    </div>
                </div>
                <footer class="settings-save">
                    <button class="button primary" type="submit"><?= esc(lang('UI.settingsSubmitRequest')) ?></button>
                </footer>
            </form>
        <?php endif ?>
    </section>
<?php endif ?>
