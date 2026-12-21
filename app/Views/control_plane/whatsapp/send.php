<?php
$mode = $input['send_mode'] ?? 'text';
$source = $input['template_source'] ?? 'explicit';
$canCompose = $selected === null
    ? !empty($test_send_clinics)
    : in_array($selected, array_map('intval', array_column($test_send_clinics, 'clinic_id')), true);
$value = static fn(string $key, string $default='') => esc($input[$key] ?? $default, 'attr');
?>
<section id="pane-send" class="messaging-pane">
    <div class="messaging-send-layout">
        <?php if (!$canCompose): ?>
            <div class="form-section">
                <h2><?= $wm('Send') ?></h2>
                <?php if ($selected !== null): ?>
                    <p class="form-notice" id="message-clinic_id" role="status" tabindex="-1"><?= $wm('ClinicTestUnavailable') ?></p>
                    <a class="button secondary" href="<?= esc(base_url(\App\Libraries\WhatsAppNavigation::clinic($selected, ['from'=>'send'])), 'attr') ?>"><?= $wm('ViewClinicPolicy') ?></a>
                <?php else: ?>
                    <p class="form-notice" role="status"><?= $wm('NoEligibleClinic') ?></p>
                    <a class="button secondary" href="<?= esc(base_url(\App\Libraries\WhatsAppNavigation::POLICIES), 'attr') ?>"><?= esc(lang('Studio.psAllPolicies')) ?></a>
                <?php endif ?>
            </div>
        <?php else: ?>
            <form class="studio-form form-section" id="messaging-test-form" method="post"
                  action="<?= base_url('controlplane/whatsapp/review-test') ?>" autocomplete="off"
                  data-unsaved-form <?= !empty($input) ? 'data-recovered' : '' ?>>
                <?= csrf_field() ?>
                <h2><?= $wm('Send') ?></h2>
                <p class="form-notice"><?= $wm('SendWarning') ?></p>
                <div class="messaging-fields">
                    <?php if ($selected !== null): ?>
                        <input type="hidden" name="clinic_id" value="<?= $selected ?>">
                        <div class="form-field" id="message-clinic_id" tabindex="-1">
                            <strong><?= $wm('Clinic') ?></strong>
                            <span><bdi><?= esc($selected_clinic['name']) ?></bdi> <bdi dir="ltr">#<?= $selected ?></bdi></span>
                        </div>
                    <?php else: ?>
                        <div class="form-field">
                            <label for="message-clinic_id"><?= $wm('Clinic') ?></label>
                            <select id="message-clinic_id" name="clinic_id" required>
                                <option value=""><?= $wm('SelectClinic') ?></option>
                                <?php foreach ($test_send_clinics as $clinic): ?>
                                    <option value="<?= (int) $clinic['clinic_id'] ?>"><?= esc($clinic['clinic_name']) ?> · #<?= (int) $clinic['clinic_id'] ?></option>
                                <?php endforeach ?>
                            </select>
                        </div>
                    <?php endif ?>
                    <div class="form-field">
                        <label for="message-target_number"><?= $wm('Target') ?></label>
                        <input id="message-target_number" name="target_number" value="<?= $value('target_number') ?>" dir="ltr" maxlength="32" required>
                    </div>
                    <div class="form-field">
                        <label for="message-send_mode"><?= $wm('SendMode') ?></label>
                        <select id="message-send_mode" name="send_mode">
                            <option value="text" <?= $mode === 'text' ? 'selected' : '' ?>><?= $wm('FreeText') ?></option>
                            <option value="template" <?= $mode === 'template' ? 'selected' : '' ?>><?= $wm('Template') ?></option>
                        </select>
                    </div>
                    <div class="form-field" data-show="template">
                        <label for="message-template_source"><?= $wm('TemplateSource') ?></label>
                        <select id="message-template_source" name="template_source">
                            <?php foreach (['explicit'=>'Explicit', 'fallback'=>'Fallback', 'trigger_template'=>'Trigger'] as $key=>$label): ?>
                                <option value="<?= $key ?>" <?= $source === $key ? 'selected' : '' ?>><?= $wm($label) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <div class="form-field messaging-wide" data-show="text">
                        <label for="message-message"><?= $wm('Message') ?></label>
                        <textarea id="message-message" name="message" rows="5" maxlength="2000" dir="auto"><?= esc($input['message'] ?? '') ?></textarea>
                    </div>
                    <div class="form-field" data-show="explicit">
                        <label for="message-template_name"><?= $wm('TemplateName') ?></label>
                        <input id="message-template_name" name="template_name" value="<?= $value('template_name') ?>" dir="ltr" maxlength="120">
                    </div>
                    <div class="form-field" data-show="explicit">
                        <label for="message-template_language"><?= $wm('TemplateLanguage') ?></label>
                        <input id="message-template_language" name="template_language" value="<?= $value('template_language', 'en_US') ?>" dir="ltr" maxlength="20">
                    </div>
                    <div class="form-field" data-show="trigger_template">
                        <label for="message-trigger_key"><?= $wm('Trigger') ?></label>
                        <select id="message-trigger_key" name="trigger_key">
                            <option value=""><?= $wm('SelectTrigger') ?></option>
                            <?php foreach (array_keys($trigger_catalog) as $key): ?>
                                <option value="<?= esc($key, 'attr') ?>" <?= ($input['trigger_key'] ?? '') === $key ? 'selected' : '' ?>><?= esc(lang('Studio.psTrigger_' . $key)) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <?php foreach (['fallback'=>$templates['fallback_template']] + array_intersect_key($templates['trigger_templates'], $trigger_catalog) as $key=>$template): ?>
                        <div class="messaging-wide form-notice" data-mapping="<?= esc($key, 'attr') ?>"
                             data-header="<?= !empty($template['header_param_key']) ? '1' : '0' ?>"
                             data-button="<?= !empty($template['button_type']) && !empty($template['button_param_key']) ? '1' : '0' ?>">
                            <?php if (trim($template['name']) === ''): ?>
                                <?= $wm('MissingTemplate') ?>
                            <?php else: ?>
                                <?= $wm('Approved') ?> · <bdi dir="ltr"><?= esc($template['name']) ?> · <?= esc($template['language']) ?></bdi>
                                <?php if (!empty($template['body_param_keys'])): ?>
                                    <p><?= $wm('BodyOrder') ?> · <bdi dir="ltr"><?= esc(implode(', ', $template['body_param_keys'])) ?></bdi></p>
                                <?php endif ?>
                            <?php endif ?>
                        </div>
                    <?php endforeach ?>
                    <div class="form-field messaging-wide" data-show="header">
                        <label for="message-template_header_text"><?= $wm('Header') ?></label>
                        <input id="message-template_header_text" name="template_header_text" value="<?= $value('template_header_text') ?>" maxlength="120" dir="auto">
                    </div>
                    <div class="form-field messaging-wide" data-show="guided">
                        <label for="message-template_body_params"><?= $wm('BodyParams') ?></label>
                        <textarea id="message-template_body_params" name="template_body_params" rows="4" maxlength="2000" dir="auto"><?= esc($input['template_body_params'] ?? '') ?></textarea>
                    </div>
                    <div class="form-field" data-show="button">
                        <label for="message-template_button_value"><?= $wm('ButtonValue') ?></label>
                        <input id="message-template_button_value" name="template_button_value" value="<?= $value('template_button_value') ?>" maxlength="512">
                    </div>
                    <div class="form-field" data-show="button-options">
                        <label for="message-template_button_type"><?= $wm('ButtonType') ?></label>
                        <select id="message-template_button_type" name="template_button_type">
                            <?php foreach (['quick_reply'=>'QuickReply', 'url'=>'URL'] as $key=>$label): ?>
                                <option value="<?= $key ?>" <?= ($input['template_button_type'] ?? '') === $key ? 'selected' : '' ?>><?= esc(lang('Studio.ps' . $label)) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                    <div class="form-field" data-show="button-options">
                        <label for="message-template_button_index"><?= $wm('ButtonIndex') ?></label>
                        <input id="message-template_button_index" name="template_button_index" value="<?= $value('template_button_index', '0') ?>" inputmode="numeric" pattern="[0-9]+">
                    </div>
                    <details class="form-field messaging-wide" data-show="custom" <?= !empty($input['template_components_json']) ? 'open' : '' ?>>
                        <summary><?= $wm('ManualComponents') ?></summary>
                        <p><?= $wm('ComponentHelp') ?></p>
                        <label for="message-template_components_json"><?= $wm('Components') ?></label>
                        <textarea id="message-template_components_json" name="template_components_json" rows="5" dir="ltr" maxlength="4000"><?= esc($input['template_components_json'] ?? '') ?></textarea>
                    </details>
                </div>
                <div class="messaging-actions">
                    <a class="button secondary" href="<?= esc($console('send', $selected), 'attr') ?>"><?= $wm('Reset') ?></a>
                    <button class="button primary" type="submit"><?= $wm('ReviewSend') ?></button>
                </div>
            </form>
        <?php endif ?>
        <aside class="form-section">
            <h2><?= $wm('OperatorRules') ?></h2>
            <p><?= $wm('DeliveryRules') ?></p>
            <a class="button secondary" href="<?= base_url('controlplane/settings?tab=whatsapp-templates&wa_tab=templates') ?>"><?= $wm('Settings') ?></a>
        </aside>
    </div>
</section>
<?php if ($canCompose): ?>
    <?php require APPPATH . 'Views/layouts/partials/studio_icons.php'; ?>
    <?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
    <script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script>
<?php endif ?>
