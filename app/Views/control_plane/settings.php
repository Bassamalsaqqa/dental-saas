<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php';
$settings=array_replace(['default_working_hours_start'=>'09:00','default_working_hours_end'=>'17:00','default_appointment_duration'=>30,'retention_last_n'=>5,'retention_days'=>30,'control_plane_audit_retention_days'=>365],$settings??[]);
$st=static fn($key)=>esc(lang('Studio.ps'.$key));
$settingField=static function($name,$key,$type='text',$extra='')use($settings,$st){$value=$settings[$name]??'';if(!is_scalar($value))$value='';echo '<div class="form-field">
<label for="setting-'.esc($name,'attr').'">'.$st($key).'</label>
<input id="setting-'.esc($name,'attr').'" name="'.esc($name,'attr').'" type="'.esc($type,'attr').'" value="'.esc($value,'attr').'" '.$extra.'>
</div>';};
$revisions ??= [];
$feedback ??= [];
$settingOpen = static function ($route, $key, $extra = '') use ($st, $task, $revisions, $feedback) {
    $result = ($feedback['section'] ?? null) === $key ? $feedback : [];
    if (($revisions[$key] ?? null) === '') {
        echo '<p class="form-notice form-notice--error" role="alert" tabindex="-1" data-settings-error>'
            . $st($key) . ' · ' . esc(lang('PlatformSettings.unavailable')) . '</p>';
        $extra .= ' hidden';
    }
    if (isset($result['draft'])) $extra .= ' data-recovered';
    if (isset($revisions[$key])) $extra .= ' autocomplete="off"';
    echo '<form class="studio-form settings-form" action="' . base_url($route) . '" method="post" data-settings-form="true" '
        . $extra . '>' . csrf_field();
    if (isset($revisions[$key])) {
        echo '<input type="hidden" name="record_revision" value="' . esc($revisions[$key], 'attr') . '">';
    }
    echo '<section class="form-section">';
    if ($task !== $key) echo '<header><h2>' . $st($key) . '</h2></header>';
    if (isset($result['problem'])) {
        $labels = [
            'platform_name'=>'Name', 'platform_support_email'=>'SupportEmail', 'platform_support_phone'=>'Phone',
            'platform_support_whatsapp_primary'=>'PrimaryWA', 'platform_support_whatsapp_secondary'=>'SecondaryWA',
            'platform_support_website'=>'Website', 'default_timezone'=>'Timezone', 'default_date_format'=>'DateFormat',
            'default_time_format'=>'TimeFormat', 'default_currency'=>'Currency', 'default_currency_position'=>'CurrencyPosition',
            'default_appointment_duration'=>'Slot', 'default_working_hours_start'=>'Opens', 'default_working_hours_end'=>'Closes',
            'retention_mode'=>'Policy', 'retention_last_n'=>'Count', 'retention_days'=>'DayCount',
            'control_plane_audit_retention_days'=>'AuditDays', 'name'=>'Name', 'subject'=>'Subject', 'slug'=>'Slug',
        ];
        $message = $result['problem'] === 'failed' ? 'Studio.psFailed' : 'PlatformSettings.' . $result['problem'];
        echo '<div class="form-notice form-notice--error" role="alert" tabindex="-1" data-settings-error>';
        echo '<p>' . esc(lang($message)) . '</p>';
        $prefix = in_array($key, ['EditTemplate', 'NewTemplate'], true) ? 'email-' : 'setting-';
        foreach ($result['fields'] ?? [] as $field) {
            echo '<p><a href="#' . esc($prefix . $field, 'attr') . '">' . $st($labels[$field]) . '</a></p>';
        }
        echo '</div>';
    }
};
$settingClose=static function($key='Save')use($st){echo '<footer class="settings-save">
<button type="submit" class="button primary">'.$st($key).'</button>
</footer>
</section>
</form>';};
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-platform-settings.css') ?>?v=<?= esc(asset_version('assets/css/studio-platform-settings.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
<div class="platform-settings-title">
    <p><?= $st('Title') ?><?= $activePage === 'whatsapp-templates' ? ' · ' . esc(lang('UI.settingsWhatsApp')) : '' ?></p>
    <h1><?= $st($task) ?></h1>
</div>
<?php if ($activePage === 'whatsapp-templates'): ?>
    <a class="button secondary" href="<?= base_url('controlplane/whatsapp') ?>"><?= $st('WaOperations') ?></a>
<?php else: ?>
    <a class="button secondary" href="<?= base_url('controlplane/operations') ?>"><?= $st('Operations') ?></a>
<?php endif ?>
</header>
<?php if (isset($feedback['problem']) && !isset($feedback['section'])): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" data-settings-error><?= esc(lang('PlatformSettings.' . $feedback['problem'])) ?></p>
<?php endif ?>
<?php if ($activePage === 'whatsapp-templates' && (!empty($platformOutcome['error']) || !empty($wa_field_errors))): ?>
    <section id="wa-settings-error" class="form-notice form-notice--error" role="alert" tabindex="-1" data-settings-error>
        <?php if (!empty($platformOutcome['error'])): ?>
            <?php if (isset($wa_result['credential'])): ?>
                <a href="#secret-<?= esc($wa_result['credential'], 'attr') ?>"><?= $st('Credential_' . $wa_result['credential']) ?> · <?= esc($platformOutcome['error']) ?></a>
            <?php else: ?>
                <p><?= esc($platformOutcome['error']) ?></p>
            <?php endif ?>
        <?php endif ?>
        <?php if (!empty($wa_field_errors)): ?>
            <h2><?= esc(lang('Studio.checkFields')) ?></h2>
            <ul>
            <?php foreach ($wa_field_errors as $trigger=>$issues): ?>
                <?php foreach ($issues as $field=>$messages): ?>
                    <li>
                        <a href="#wa-<?= esc($trigger . '-' . $field, 'attr') ?>">
                            <?= $st('Trigger_' . $trigger) ?> · <?= esc(implode(' ', $messages)) ?>
                        </a>
                    </li>
                <?php endforeach ?>
            <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
<?php endif ?>
<div class="platform-settings-layout">
    <button id="settings-menu" type="button" class="button secondary" aria-controls="settings-sections" aria-expanded="true" hidden>
        <?= $studioIcon('menu') ?> <?= $st('Areas') ?>
    </button>
    <nav class="settings-navigation" id="settings-sections" aria-label="<?= $st('Areas') ?>">
        <?php foreach ($pages as $tab=>$key): ?>
            <a id="nav-<?= $tab ?>" href="<?= base_url('controlplane/settings?tab=' . $tab) ?>"
               <?= $activePage === $tab ? 'aria-current="page"' : '' ?>><?= $st($key) ?></a>
        <?php endforeach ?>
        <?php if (config('StudioThemes')->enabled): ?>
            <a href="<?= base_url('controlplane/settings/appearance') ?>"><?= esc(lang('Themes.title')) ?></a>
        <?php endif ?>
        <h2><?= esc(lang('UI.settingsWhatsApp')) ?></h2>
        <?php foreach ($waPages as $pane=>$key): ?>
            <a id="nav-wa-<?= $pane ?>" href="<?= base_url('controlplane/settings?tab=whatsapp-templates&wa_tab=' . $pane) ?>"
               <?= $activePage === 'whatsapp-templates' && $pane === $waPage ? 'aria-current="page"' : '' ?>><?= $st($key) ?></a>
        <?php endforeach ?>
    </nav>
    <div class="platform-settings-content">
        <?php
        $partial = match ($activePage) {
            'system-preferences', 'working-hours' => 'clinic_defaults',
            'email-templates' => 'communications/email_templates',
            'whatsapp-templates' => 'communications/whatsapp',
            'governance' => 'governance',
            default => 'platform',
        };
        require __DIR__ . '/settings_partials/' . $partial . '.php';
        ?>
    </div>
</div>
<dialog id="settings-confirm" class="settings-dialog" aria-labelledby="settings-confirm-title">
<h2 id="settings-confirm-title">
<?= $st('Review') ?>
</h2>
<p data-settings-message>
</p>
<dl data-settings-review>
</dl>
<div class="settings-save">
<button type="button" class="button secondary" data-settings-cancel autofocus>
<?= $st('Cancel') ?>
</button>
<button type="button" class="button primary" data-settings-proceed>
<?= $st('Confirm') ?>
</button>
</div>
</dialog>
<p id="settings-feedback" class="form-notice" tabindex="-1" role="status" hidden>
</p>
<script id="settings-ui" type="application/json">
<?= json_encode(['replace'=>lang('Studio.psCredentialReview'),'saveFirst'=>lang('Studio.psSavingFirst'),'other'=>lang('Studio.settingsOtherEdits'),'otherSave'=>lang('Studio.settingsSaveOne'),
    'discard'=>lang('Studio.discardTitle'),'leave'=>lang('Studio.discardChanges'),'review'=>lang('Studio.psReview'),'confirm'=>lang('Studio.psConfirm'),'secret'=>lang('Studio.psSecretHidden'),'pruneExports'=>lang('Studio.psPruneExportWarning'),'pruneAudits'=>lang('Studio.psPruneAuditWarning'),'failed'=>lang('Studio.psFailed'),'exportsUrl'=>base_url('controlplane/settings/retention/prune'),'auditsUrl'=>base_url('controlplane/settings/audit-retention/prune')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?>
</script>
<script src="<?= base_url('assets/js/studio-settings-nav.js') ?>?v=<?= esc(asset_version('assets/js/studio-settings-nav.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-platform-settings.js') ?>?v=<?= esc(asset_version('assets/js/studio-platform-settings.js')) ?>" defer>
</script>
<?= $this->endSection() ?>