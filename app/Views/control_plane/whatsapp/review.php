<?php
helper('asset');
$wm = static fn(string $name) => esc(lang('Studio.wo' . $name));
$payload = $prepared['payload'];
$clinic = $prepared['clinic'];
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-whatsapp-ops.css') ?>?v=<?= esc(asset_version('assets/css/studio-whatsapp-ops.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row"><h1 tabindex="-1" autofocus><?= $wm('Reviewed') ?></h1></header>
<form id="messaging-review" method="post" action="<?= base_url('controlplane/whatsapp/review-test') ?>" class="form-section messaging-review" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="review" value="<?= esc($key, 'attr') ?>">
    <?php foreach ($input as $field=>$value): ?>
        <input type="hidden" name="<?= esc($field, 'attr') ?>" value="<?= esc((string) $value, 'attr') ?>">
    <?php endforeach ?>
    <p class="form-notice"><?= $wm('ReviewOnly') ?></p>
    <dl>
        <dt><?= $wm('Clinic') ?></dt>
        <dd><bdi><?= esc($clinic['name']) ?></bdi> <bdi dir="ltr">#<?= (int) $clinic['id'] ?></bdi></dd>
        <dt><?= esc(lang('Studio.wa_sender')) ?></dt>
        <dd><bdi dir="ltr">•••• <?= esc(substr($prepared['sender'], -4)) ?></bdi></dd>
        <dt><?= $wm('Target') ?></dt>
        <dd><bdi dir="ltr"><?= esc($prepared['recipient']['display']) ?></bdi></dd>
        <?php if ($prepared['mode'] === 'text'): ?>
            <dt><?= $wm('Message') ?></dt><dd dir="auto"><?= esc($payload['message']) ?></dd>
        <?php else: ?>
            <dt><?= $wm('TemplateSource') ?></dt>
            <dd>
                <?= $wm(match ($payload['template_source']) { 'fallback'=>'Fallback', 'trigger_template'=>'Trigger', default=>'Explicit' }) ?>
                <?php if (!empty($payload['workflow_trigger'])): ?>
                    · <?= esc(lang('Studio.psTrigger_' . $payload['workflow_trigger'])) ?>
                <?php endif ?>
            </dd>
            <dt><?= $wm('TemplateName') ?></dt><dd dir="ltr"><?= esc($payload['template_name']) ?></dd>
            <dt><?= $wm('TemplateLanguage') ?></dt><dd dir="ltr"><?= esc($payload['template_language']) ?></dd>
            <?php if (!$payload['template_components']): ?>
                <dt><?= $wm('Content') ?></dt><dd><?= $wm('NoParams') ?></dd>
            <?php elseif ($input['template_components_json'] !== '' && $payload['template_source'] !== 'trigger_template'): ?>
                <dt><?= $wm('Components') ?></dt>
                <dd dir="ltr"><?= esc(json_encode($payload['template_components'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></dd>
            <?php else: ?>
                <?php foreach ($payload['template_components'] as $part): ?>
                    <dt>
                        <?= $wm(match ($part['type']) { 'button'=>'ButtonValue', 'header'=>'Header', default=>'Content' }) ?>
                        <?php if ($part['type'] === 'button'): ?>
                            · <bdi dir="ltr"><?= esc($part['sub_type']) ?> #<?= esc($part['index']) ?></bdi>
                        <?php endif ?>
                    </dt>
                    <dd><ol><?php foreach ($part['parameters'] as $parameter): ?><li><bdi><?= esc($parameter['text'] ?? $parameter['payload'] ?? '—') ?></bdi></li><?php endforeach ?></ol></dd>
                <?php endforeach ?>
            <?php endif ?>
        <?php endif ?>
    </dl>
    <p><?= $wm('SendWarning') ?></p>
    <div class="messaging-actions">
        <button class="button secondary" type="submit" name="edit" value="1"><?= $wm('KeepEditing') ?></button>
        <button class="button primary" type="submit" formaction="<?= base_url('controlplane/whatsapp/send-test') ?>"><?= $wm('ConfirmSend') ?></button>
    </div>
</form>
<?= $this->endSection() ?>
