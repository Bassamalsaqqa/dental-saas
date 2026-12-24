<?php $requestingPlan = $settingsTab === 'subscription'; ?>
<dialog class="help-dialog" id="settings-change-review" aria-labelledby="settings-change-title"
        data-current="<?= esc(lang('SettingsReview.current'), 'attr') ?>"
        data-proposed="<?= esc(lang('SettingsReview.proposed'), 'attr') ?>"
        data-empty="<?= esc(lang('SettingsReview.empty'), 'attr') ?>">
    <header><h2 id="settings-change-title"><?= esc(lang('SettingsReview.review')) ?></h2></header>
    <div class="settings-confirm-body">
        <strong><bdi><?= esc($settings['clinic_name'] ?? $clinic['name'] ?? '') ?></bdi> <bdi dir="ltr">#<?= (int) $renderedClinicId ?></bdi></strong>
        <?php if ($requestingPlan): ?>
            <p><?= esc(lang('Studio.planRequestReview')) ?></p>
        <?php endif ?>
        <dl class="settings-summary"></dl>
        <p><?= esc(lang($requestingPlan ? 'SettingsReview.request' : 'SettingsReview.identity')) ?></p>
        <footer class="flex-wrap">
            <button type="button" class="button secondary" data-close autofocus><?= esc(lang('Studio.keepEditing')) ?></button>
            <button type="button" class="button primary" data-accept><?= esc(lang($requestingPlan ? 'UI.settingsSubmitRequest' : 'UI.settingsSaveChanges')) ?></button>
        </footer>
    </div>
</dialog>
<script src="<?= base_url('assets/js/studio-settings-review.js') ?>?v=<?= esc(asset_version('assets/js/studio-settings-review.js')) ?>" defer></script>
