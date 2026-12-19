<?php
$available = array_filter($wa['workflows'], static fn ($workflow) => $workflow['available']);
$unavailable = array_diff_key($wa['workflows'], $available);
$savedLater = in_array(true, array_column($unavailable, 'selected'), true);
$canSave = $settingsEdit && ($available || $savedLater);
$heading = $wa['state'] === 'paused' ? 'paused' : ($wa['inactive'] ? 'disabled' : 'needsReview');
?>
<section class="form-section settings-room-actions" aria-labelledby="wa-status">
    <header class="form-field">
        <?php if (!$available): ?>
            <div class="settings-warning">
                <h2 id="wa-status"><?= esc(lang('Studio.wa_' . $heading)) ?></h2>
                <?php if ($wa['inactive']): ?>
                    <div><?= esc(lang('Studio.wa_noSending')) ?></div>
                <?php endif ?>
                <?php if ($heading === 'needsReview' || $wa['state'] === 'validation'): ?>
                    <div><?= esc(lang('Studio.wa_' . $wa['state'])) ?></div>
                <?php endif ?>
            </div>
            <?php if (!$settingsEdit): ?>
                <p><?= esc(lang('Studio.wa_viewHelp')) ?></p>
            <?php elseif ($wa['support']): ?>
                <p><?= esc(lang('Studio.wa_contact')) ?></p>
                <div class="settings-actions">
                    <a class="button primary" href="<?= esc($wa['support']['url'], 'attr') ?>" rel="noreferrer noopener"
                       <?= in_array($wa['support']['action'], ['chat', 'website'], true) ? 'target="_blank"' : '' ?> data-wa-support>
                        <?= esc(lang('Studio.wa_' . $wa['support']['action'])) ?>
                    </a>
                </div>
            <?php else: ?>
                <div class="form-field">
                    <label for="wa-request"><?= esc(lang($wa['inactive'] ? 'Studio.wa_requestLabel' : 'Studio.wa_reviewLabel')) ?></label>
                    <textarea id="wa-request" rows="3" readonly><?= esc($wa['request']) ?></textarea>
                    <p><?= esc(lang('Studio.wa_copyHelp')) ?></p>
                </div>
                <div class="settings-actions">
                    <button type="button" class="button primary" data-wa-copy hidden
                            data-copied="<?= esc(lang('Studio.wa_copied'), 'attr') ?>"
                            data-failed="<?= esc(lang('Studio.wa_copyFailed'), 'attr') ?>"><?= esc(lang('Studio.wa_copy')) ?></button>
                </div>
                <p class="settings-feedback" data-wa-copy-feedback role="status"></p>
            <?php endif ?>
        <?php else: ?>
            <h2 id="wa-status"><?= esc(lang('Studio.wa_' . $wa['state'])) ?></h2>
            <p><?= esc(lang($settingsEdit ? 'Studio.workflowSwitchesHelp' : 'Studio.wa_viewHelp')) ?></p>
        <?php endif ?>
    </header>

    <?php if ($canSave): ?>
        <form method="post" action="<?= base_url('settings/updateWhatsAppAutomationSettings') ?>" data-settings-form>
            <?= csrf_field() ?>
            <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
            <input type="hidden" name="workflow_revision" value="<?= esc($wa['revision'], 'attr') ?>">
    <?php endif ?>
    <?php if ($available): ?>
        <?php if ($settingsEdit && $wa['state'] === 'checked'): ?>
            <header class="settings-actions">
                <button type="button" class="button secondary" data-wa-pause hidden><?= esc(lang('Studio.wa_pause')) ?></button>
                <p role="status" data-wa-pause-feedback data-message="<?= esc(lang('Studio.wa_pauseHelp'), 'attr') ?>"></p>
            </header>
        <?php endif ?>
        <?php foreach ($available as $key => $workflow):
            $name = 'trigger_toggles[' . $key . ']';
        ?>
            <label class="settings-switch">
                <span>
                    <strong><?= esc(lang('Studio.workflow_' . $key)) ?></strong>
                    <small><?= esc(lang('Studio.workflow_help_' . $key)) ?></small>
                </span>
                <?php if ($settingsEdit): ?>
                    <input type="hidden" name="<?= esc($name, 'attr') ?>" value="0">
                <?php endif ?>
                <input type="checkbox" role="switch" class="studio-switch-input"
                       name="<?= esc($name, 'attr') ?>" value="1"
                       <?= $workflow['selected'] ? 'checked' : '' ?> <?= $settingsEdit ? '' : 'disabled' ?>>
            </label>
        <?php endforeach ?>
    <?php endif ?>

    <?php if ($unavailable): ?>
        <?php if ($savedLater): ?>
            <p class="settings-help" data-wa-saved><?= esc(lang($wa['inactive'] || $available ? 'Studio.wa_savedHelp' : 'Studio.wa_checkSaved')) ?></p>
        <?php endif ?>
        <details data-wa-preferences>
            <summary class="button secondary"><?= esc(lang($available ? 'Studio.wa_unavailable' : 'Studio.wa_preferences')) ?></summary>
            <div class="settings-alert-preferences">
                <?php foreach ($unavailable as $key => $workflow): ?>
                    <?php if ($settingsEdit && $workflow['selected']): ?>
                        <label class="settings-switch">
                            <span>
                                <strong><?= esc(lang('Studio.workflow_' . $key)) ?></strong>
                                <small><?= esc(lang('Studio.wa_turnOff')) ?></small>
                            </span>
                            <input type="checkbox" name="trigger_toggles[<?= esc($key, 'attr') ?>]" value="0">
                        </label>
                    <?php else: ?>
                        <div class="settings-workflow">
                            <strong><?= esc(lang('Studio.workflow_' . $key)) ?></strong>
                            <p><?= esc(lang($workflow['selected'] ? 'Studio.wa_saved' : 'Studio.wa_notSelected')) ?></p>
                        </div>
                    <?php endif ?>
                <?php endforeach ?>
            </div>
            <?php if (!$available && $canSave): ?>
                <footer class="settings-save"><button type="submit" class="button primary" data-wa-disable-save><?= esc(lang('Studio.wa_save')) ?></button></footer>
            <?php endif ?>
        </details>
    <?php endif ?>
    <?php if ($canSave): ?>
        <?php if ($available): ?>
            <footer class="settings-save form-actions task-actions"><button type="submit" class="button primary"><?= esc(lang('Studio.wa_save')) ?></button></footer>
        <?php endif ?>
        </form>
    <?php endif ?>
</section>

<details class="form-section settings-room-actions" <?= $available ? 'open' : '' ?> data-wa-history>
    <summary class="button secondary"><?= esc(lang('Studio.wa_history')) ?></summary>
    <dl class="settings-summary">
        <div><dt><?= esc(lang('Studio.wa_attempt')) ?></dt><dd data-wa-attempt><?= esc(lang('Studio.wa_attempt_' . $wa['attempt'])) ?></dd></div>
        <div><dt><?= esc(lang('Studio.wa_testLabel')) ?></dt><dd data-wa-test><?= esc(lang($wa['test'] === 'none' ? 'Studio.wa_testNone' : 'Studio.wa_attempt_' . $wa['test'])) ?></dd></div>
        <div><dt><?= esc(lang('Studio.wa_sender')) ?></dt><dd><?= esc(lang('Studio.wa_' . $wa['sender'])) ?></dd></div>
        <div><dt><?= esc(lang('Studio.wa_config')) ?></dt><dd><?= esc(lang($wa['configured'] ? 'Studio.wa_complete' : 'Studio.wa_pending')) ?></dd></div>
        <div><dt><?= esc(lang('Studio.wa_validationLabel')) ?></dt><dd><?= esc(lang($wa['validated'] ? 'Studio.wa_recorded' : 'Studio.wa_pending')) ?></dd></div>
    </dl>
    <p class="settings-help"><?= esc(lang('Studio.wa_testHistory')) ?></p>
    <?php if ($settingsEdit): ?>
        <button type="button" class="button secondary" data-settings-test data-clinic-id="<?= (int) $renderedClinicId ?>"><?= esc(lang('Studio.wa_check')) ?></button>
        <p class="settings-feedback" data-test-feedback role="status"></p>
    <?php endif ?>
</details>
<section class="form-section" aria-labelledby="wa-staff">
    <h2 id="wa-staff"><?= esc(lang('Studio.wa_staff')) ?></h2>
    <p><?= esc(lang('Studio.wa_staffUnavailable')) ?></p>
</section>
