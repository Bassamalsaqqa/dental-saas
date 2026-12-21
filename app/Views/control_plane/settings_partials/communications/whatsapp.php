<?php
/** Each address reads only the data used by its own form. */
$waUrl = static fn(string $pane) => base_url('controlplane/settings?tab=whatsapp-templates&wa_tab=' . $pane);
?>
<section id="wa-settings-pane-<?= esc($waPage, 'attr') ?>" class="settings-content" aria-labelledby="nav-wa-<?= esc($waPage, 'attr') ?>">
    <?php if (in_array($waPage, ['templates', 'rollout'], true) && empty($wa_revisions[$waPage])): ?>
        <p class="form-notice form-notice--error" role="alert"><?= $st('WaUnavailable') ?></p>
    <?php elseif ($waPage === 'overview'): ?>
        <section class="form-section">
            <div class="settings-template-facts">
                <?php foreach (['configured'=>'Configured', 'enabled'=>'Enabled', 'ready'=>'Ready'] as $column=>$label): ?>
                    <span>
                        <?= $st($label) ?>
                        <strong dir="ltr"><?= count(array_filter(array_column($wa_trigger_readiness, $column))) ?><?= $column === 'configured' ? ' / ' . count($wa_trigger_catalog) : '' ?></strong>
                    </span>
                <?php endforeach ?>
            </div>
            <p><?= $st('WAScope') ?></p>
            <?php foreach ($wa_trigger_readiness as $key=>$readiness): ?>
                <a class="settings-template-link" href="<?= esc($waUrl('templates') . '#wa-template-editor-' . $key, 'attr') ?>">
                    <?= $st('Trigger_' . $key) ?>
                    <span><?= $st($readiness['ready'] ? 'Ready' : 'NeedsConfig') ?> · <?= esc(lang('Studio.pc' . ($readiness['enabled'] ? 'PlatformEnabled' : 'PlatformDisabled'))) ?></span>
                </a>
            <?php endforeach ?>
            <h2 class="section-heading"><?= $st('OperatingModel') ?></h2>
            <p><?= $st('OperatingModelNote') ?></p>
            <a class="button secondary" href="<?= esc($waUrl('policies'), 'attr') ?>"><?= $st('AllPolicies') ?></a>
        </section>
    <?php elseif ($waPage === 'templates'): ?>
        <?php require __DIR__ . '/templates.php' ?>
    <?php elseif ($waPage === 'rollout'): ?>
        <?php $settingOpen('controlplane/settings/whatsapp-templates', 'Rollout', 'data-sensitive-settings="true" autocomplete="off"'); ?>
        <input type="hidden" name="wa_section" value="rollout">
        <input type="hidden" name="wa_revision" value="<?= esc($wa_revisions['rollout'], 'attr') ?>">
        <p class="settings-context"><?= $st('RolloutNote') ?></p>
        <div class="settings-rollout">
            <?php foreach ($wa_trigger_readiness as $key=>$check): ?>
                <label>
                    <input type="hidden" name="global_trigger_toggles[<?= esc($key) ?>]" value="0">
                    <input type="checkbox" role="switch" class="studio-switch-input"
                           data-review-on="<?= $st('RolloutOn') ?>" data-review-off="<?= $st('RolloutOff') ?>"
                           name="global_trigger_toggles[<?= esc($key) ?>]" value="1" <?= $check['enabled'] ? 'checked' : '' ?>>
                    <span>
                        <strong><?= $st('Trigger_' . $key) ?></strong>
                        <span><?= $st($check['ready'] ? 'Ready' : 'NeedsConfig') ?></span>
                    </span>
                </label>
            <?php endforeach ?>
        </div>
        <?php $settingClose() ?>
        <a class="button secondary" href="<?= esc($waUrl('policies'), 'attr') ?>"><?= $st('AllPolicies') ?></a>
    <?php elseif ($waPage === 'policies'): ?>
        <?php require __DIR__ . '/policies.php' ?>
    <?php elseif ($waPage === 'credentials'): ?>
        <section class="form-section">
            <p class="settings-context"><?= $st('SecretNote') ?></p>
            <?php foreach ($wa_secrets as $secret): $key = $secret['secret_key']; ?>
                <?php $recoverCredential = ($wa_result['credential'] ?? null) === $key; ?>
                <details class="platform-disclosure"<?= $recoverCredential ? ' open' : '' ?>>
                    <summary>
                        <?= $st('Credential_' . $key) ?>
                        <span><?= $st(!empty($secret['missing']) ? 'Missing' : 'Stored') ?></span>
                    </summary>
                    <form class="studio-form settings-credential" action="<?= base_url('controlplane/whatsapp/rotate-secret') ?>" method="post"
                          data-settings-form data-sensitive-settings data-credential="<?= $st('Credential_' . $key) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="secret_key" value="<?= esc($key,'attr') ?>">
                        <div class="settings-fields">
                            <div class="form-field">
                                <label for="secret-<?= esc($key) ?>"><?= $st('NewSecret') ?></label>
                                <input id="secret-<?= esc($key) ?>" type="password" name="new_value" autocomplete="new-password"
                                       spellcheck="false" dir="ltr" required <?= $recoverCredential ? 'aria-describedby="wa-settings-error"' : '' ?>>

                            </div>
                            <div class="form-field">
                                <label for="note-<?= esc($key) ?>"><?= $st('RotationNote') ?></label>
                                <input id="note-<?= esc($key) ?>" name="rotation_note" autocomplete="off">
                            </div>
                        </div>
                        <button class="button secondary" type="submit"><?= $st('Rotate') ?></button>
                    </form>
                </details>
            <?php endforeach ?>
        </section>
    <?php endif ?>
</section>
