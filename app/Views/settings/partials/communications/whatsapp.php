<?php
$canSave = $settingsEdit && (in_array(true, array_column($wa['workflows'], 'available'), true)
    || in_array(true, array_column($wa['workflows'], 'selected'), true));
?>
<section class="form-section">
    <header class="settings-panel-heading">
        <h2><?= esc(lang('UI.settingsWhatsApp')) ?></h2>
        <?php if ($settingsEdit): ?>
            <button type="button" class="button secondary" data-settings-test data-clinic-id="<?= (int) $renderedClinicId ?>"><?= esc(lang('Studio.wa_check')) ?></button>
        <?php endif ?>
    </header>
    <div class="settings-information">
        <h3><?= esc(lang(!$settingsEdit && $wa['state'] === 'off' ? 'Studio.wa_viewOnly' : 'Studio.wa_' . $wa['state'])) ?></h3>
        <p><?= esc(lang('Studio.wa_local')) ?></p>
    </div>
    <dl class="settings-summary">
        <div><dt><?= esc(lang('Studio.wa_sender')) ?></dt><dd><?= esc(lang('Studio.wa_' . $wa['sender'])) ?></dd></div>
        <div><dt><?= esc(lang('Studio.wa_config')) ?></dt><dd><?= esc(lang($wa['configured'] ? 'Studio.wa_complete' : 'Studio.wa_pending')) ?></dd></div>
        <div><dt><?= esc(lang('Studio.wa_validationLabel')) ?></dt><dd><?= esc(lang($wa['validated'] ? 'Studio.wa_recorded' : 'Studio.wa_pending')) ?></dd></div>
        <div><dt><?= esc(lang('Studio.wa_attempt')) ?></dt><dd data-wa-attempt><?= esc(lang('Studio.wa_attempt_' . $wa['attempt'])) ?></dd></div>
        <div><dt><?= esc(lang('Studio.wa_testLabel')) ?></dt><dd data-wa-test><?= esc(lang($wa['test'] === 'none' ? 'Studio.wa_testNone' : 'Studio.wa_attempt_' . $wa['test'])) ?></dd></div>
    </dl>
    <p><?= esc(lang('Studio.wa_testHistory')) ?></p>
    <p class="settings-feedback" data-test-feedback role="status"></p>
</section>
<section class="form-section">
    <header>
        <h2><?= esc(lang('Studio.workflowSwitches')) ?></h2>
        <p><?= esc(lang($settingsEdit ? 'Studio.workflowSwitchesHelp' : 'Studio.wa_viewHelp')) ?></p>
    </header>
    <form method="post" action="<?= base_url('settings/updateWhatsAppAutomationSettings') ?>" data-settings-form>
        <?= csrf_field() ?>
        <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
        <input type="hidden" name="workflow_revision" value="<?= esc($wa['revision'], 'attr') ?>">
        <div class="settings-workflows">
            <?php foreach ($wa['workflows'] as $key => $workflow):
                $editable = $settingsEdit && ($workflow['available'] || $workflow['selected']);
                $name = 'trigger_toggles[' . $key . ']';
            ?>
                <article class="settings-workflow">
                    <?php if ($editable): ?>
                        <input type="hidden" name="<?= esc($name, 'attr') ?>" value="0">
                    <?php endif ?>
                    <label class="settings-switch">
                        <span>
                            <strong><?= esc(lang('Studio.workflow_' . $key)) ?></strong>
                            <small><?= esc(lang('Studio.workflow_help_' . $key)) ?></small>
                            <?php if (!$workflow['available']): ?>
                                <small class="settings-danger"><?= esc(lang('Studio.wa_unavailable')) ?></small>
                            <?php endif ?>
                        </span>
                        <input type="checkbox" role="switch" class="studio-switch-input"
                               name="<?= esc($name, 'attr') ?>" value="1"
                               <?= $workflow['selected'] ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>>
                    </label>
                </article>
            <?php endforeach ?>
        </div>
        <?php if ($canSave): ?>
            <footer class="settings-save"><button type="submit" class="button primary"><?= esc(lang('UI.settingsSaveChanges')) ?></button></footer>
        <?php endif ?>
    </form>
</section>
