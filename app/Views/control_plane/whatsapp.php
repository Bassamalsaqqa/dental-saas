<?php
helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$wm = static fn(string $key) => esc(lang('Studio.wo' . $key));
$console = static fn(string $tab, ?int $id = null) => base_url('controlplane/whatsapp?tab=' . $tab . ($id ? '&clinic_id=' . $id : ''));
$areas = [
    'overview'=>'Overview', 'activity'=>'Activity', 'webhooks'=>'Webhooks',
    'optouts'=>'Optouts', 'send'=>'Send', 'reference'=>'Reference',
];
$selected = isset($selected_clinic['id']) ? (int) $selected_clinic['id'] : null;
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-whatsapp-ops.css') ?>?v=<?= esc(asset_version('assets/css/studio-whatsapp-ops.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <h1><?= $wm('Title') ?></h1>
    <a class="button secondary" href="<?= esc(base_url('controlplane/settings?tab=whatsapp-templates&wa_tab=overview'), 'attr') ?>">
        <?= $studioIcon('settings') ?> <?= $wm('Settings') ?>
    </a>
</header>
<?php if (!empty($platformOutcome['error'])): ?>
    <p id="messaging-error" class="form-notice form-notice--error" role="alert" tabindex="-1" data-console-error>
        <?php if (!empty($invalid_field)): ?>
            <a href="#message-<?= esc($invalid_field, 'attr') ?>"><?= esc($platformOutcome['error']) ?></a>
        <?php else: ?>
            <?= esc($platformOutcome['error']) ?>
        <?php endif ?>
    </p>
<?php endif ?>
<nav class="messaging-tabs" aria-label="<?= $wm('Areas') ?>">
    <?php foreach ($areas as $tab=>$label): ?>
        <?php if ($active_tab === $tab): ?>
            <a class="button" aria-current="page" href="#pane-<?= esc($tab, 'attr') ?>"><?= $wm($label) ?></a>
        <?php else: ?>
            <a class="button secondary" href="<?= esc($console($tab, in_array($tab, ['activity','optouts','send'], true) ? $selected : null), 'attr') ?>"><?= $wm($label) ?></a>
        <?php endif ?>
    <?php endforeach ?>
</nav>
<?php if ($selected): ?>
    <div class="messaging-scope">
        <div>
            <?= $wm('Clinic') ?>
            <a href="<?= esc(base_url(\App\Libraries\WhatsAppNavigation::clinic($selected, ['from'=>$active_tab])), 'attr') ?>">
                <bdi><?= esc($selected_clinic['name']) ?></bdi> <bdi dir="ltr">#<?= $selected ?></bdi>
            </a>
        </div>
        <a class="button secondary" href="<?= esc($console($active_tab), 'attr') ?>"><?= $wm('AllClinics') ?></a>
    </div>
<?php endif ?>
<?php if (!empty($retryPath)): ?>
    <section id="pane-<?= esc($active_tab, 'attr') ?>" class="form-notice form-notice--error" role="alert">
        <p><?= $wm('ReadUnavailable') ?></p>
        <a class="button secondary" href="<?= esc(base_url($retryPath), 'attr') ?>"><?= esc(lang('Studio.retry')) ?></a>
    </section>
<?php else: ?>
<?php
$partial = match ($active_tab) {
    'overview'=>'overview', 'activity'=>'activity', 'webhooks'=>'events', 'optouts'=>'optouts',
    'send'=>'send', 'reference'=>'reference',
};
require __DIR__ . '/whatsapp/' . $partial . '.php';
?>
<?php if (in_array($active_tab, ['send','webhooks','activity'], true)): ?>
    <p id="messaging-feedback" role="status" class="form-notice" hidden></p>
    <script id="messaging-ui" type="application/json"><?= json_encode([
        'copied'=>lang('Studio.woCopied'), 'copyFailed'=>lang('Studio.woCopyFailed'),
    ], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
    <script src="<?= base_url('assets/js/studio-whatsapp-ops.js') ?>?v=<?= esc(asset_version('assets/js/studio-whatsapp-ops.js')) ?>" defer></script>
<?php endif ?>
<?php endif ?>
<?= $this->endSection() ?>
