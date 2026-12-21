<?php
$fallback = $wa_editor['fallback_template'] ?? [];
$draft = !empty($wa_field_errors);
$settingOpen('controlplane/settings/whatsapp-templates', 'Templates', 'autocomplete="off"' . ($draft ? ' data-recovered' : ''));
?>
<input type="hidden" name="wa_section" value="templates">
<input type="hidden" name="wa_revision" value="<?= esc($wa_revisions['templates'], 'attr') ?>">
<?php if ($draft): ?>
    <p class="form-notice" role="status"><?= $st('TemplatesDraft') ?></p>
<?php endif ?>
<p class="settings-context"><?= $st('MetaNote') ?></p>
<details id="wa-template-editor-fallback" class="platform-disclosure">
    <summary><?= $st('Fallback') ?></summary>
    <div class="settings-fields">
        <div class="form-field settings-wide">
            <label for="wa-fallback-name"><?= $st('MetaName') ?></label>
            <input id="wa-fallback-name" name="fallback_template[name]" dir="ltr"
                   value="<?= esc($fallback['name'] ?? '', 'attr') ?>" placeholder="<?= esc($fallback['suggested_name'] ?? '', 'attr') ?>">
        </div>
        <div class="form-field settings-wide">
            <label for="wa-fallback-body"><?= $st('ReferenceBody') ?></label>
            <textarea id="wa-fallback-body" name="fallback_template[reference_body_text]" rows="5" dir="rtl"><?= esc($fallback['reference_body_text'] ?? '') ?></textarea>
        </div>
    </div>
</details>
<?php foreach ($wa_trigger_catalog as $triggerKey=>$meta):
    $key = esc($triggerKey);
    $config = $wa_editor['trigger_templates'][$triggerKey] ?? [];
    $readiness = $wa_editor_readiness[$triggerKey];
    $problems = $readiness['errors'];
    $fields = [
        'name'=>'MetaName', 'header_param_key'=>'HeaderKey', 'reference_header_text'=>'ReferenceHeader',
        'body_param_keys'=>'BodyKeys', 'reference_body_text'=>'ReferenceBody', 'button_type'=>'ButtonType',
        'button_index'=>'ButtonIndex', 'button_param_key'=>'ButtonKey', 'reference_button_text'=>'ReferenceButton',
    ];
?>
    <details class="platform-disclosure" id="wa-template-editor-<?= $key ?>" <?= $draft && $problems ? 'open' : '' ?>>
        <summary>
            <?= $st('Trigger_' . $triggerKey) ?>
            <span><?= $st($readiness['ready'] ? ($draft ? 'Draft' : 'Ready') : 'NeedsConfig') ?></span>
        </summary>
        <p><?= esc(lang('Studio.workflow_help_' . $triggerKey)) ?> <?= $st('WaHelp_' . $triggerKey) ?></p>
        <?php if ($problems && !$draft): ?>
            <ul class="form-notice">
                <?php foreach ($problems as $problem): ?><li><?= esc($problem) ?></li><?php endforeach ?>
            </ul>
        <?php endif ?>
        <details class="settings-context">
            <summary><?= $st('MetaVars') ?></summary>
            <dl>
                <?php foreach (array_keys($meta['available_vars']) as $var): ?>
                    <dt><code dir="ltr"><?= esc($var) ?></code></dt>
                    <dd><?= $st('Var_' . $var) ?></dd>
                <?php endforeach ?>
            </dl>
        </details>
        <div class="settings-fields">
            <?php foreach ($fields as $field=>$label):
                $id = 'wa-' . $key . '-' . $field;
                $name = 'trigger_templates[' . $key . '][' . $field . ']';
                $messages = $wa_field_errors[$triggerKey][$field] ?? [];
                $feedback = $messages ? 'aria-invalid="true" aria-describedby="' . $id . '-error"' : '';
                $value = $config[$field] ?? '';
                if ($field === 'body_param_keys') $value = implode(', ', $value);
                $sample = match ($field) {
                    'body_param_keys' => implode(', ', $meta[$field]),
                    'name' => $meta['suggested_template_name'],
                    default => $meta[$field] ?? '',
                };
            ?>
                <div class="form-field<?= $field === 'reference_body_text' ? ' settings-wide' : '' ?>">
                    <label for="<?= $id ?>"><?= $st($label) ?></label>
                    <?php if ($field === 'reference_body_text'): ?>
                        <textarea id="<?= $id ?>" name="<?= $name ?>" rows="5" dir="rtl"><?= esc($value) ?></textarea>
                        <?php if ($sample && $sample !== $value): ?>
                            <details><summary><?= $st('MetaSample') ?></summary><p dir="rtl"><?= esc($sample) ?></p></details>
                        <?php endif ?>
                    <?php elseif ($field === 'button_type'): ?>
                        <select id="<?= $id ?>" name="<?= $name ?>" <?= $feedback ?>>
                            <?php if ($messages): ?>
                                <option selected value="<?= esc($value, 'attr') ?>"><?= esc($value) ?></option>
                            <?php endif ?>
                            <?php foreach ([''=>'NoButton', 'quick_reply'=>'QuickReply', 'url'=>'URL'] as $option=>$title): ?>
                                <option value="<?= $option ?>" <?= $value === $option ? 'selected' : '' ?>><?= $st($title) ?></option>
                            <?php endforeach ?>
                        </select>
                    <?php else: ?>
                        <input type="text" id="<?= $id ?>" name="<?= $name ?>" dir="<?= str_starts_with($field, 'reference_') ? 'rtl' : 'ltr' ?>"
                               <?= $field === 'button_index' ? 'inputmode="numeric"' : '' ?> <?= $feedback ?>
                               value="<?= esc($value, 'attr') ?>" placeholder="<?= esc($messages ? '' : $sample, 'attr') ?>">
                    <?php endif ?>
                    <?php if ($messages): ?>
                        <p class="field-error" id="<?= $id ?>-error"><?= esc(implode(' ', $messages)) ?></p>
                    <?php endif ?>
                </div>
            <?php endforeach ?>
        </div>
    </details>
<?php endforeach ?>
<?php $settingClose('MetaSave') ?>
