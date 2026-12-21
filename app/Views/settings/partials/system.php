<?php
$zones = DateTimeZone::listIdentifiers();
$currentZone = $settingsRecovery['draft']['timezone'] ?? $settings['timezone'] ?? '';
if ($currentZone !== '' && !in_array($currentZone, $zones, true)) array_unshift($zones, $currentZone);
$fields = [
    'timezone' => ['TenantMisc.timezone', array_combine($zones, $zones)],
    'date_format' => ['TenantMisc.dateFormat', ['Y-m-d'=>'YYYY-MM-DD', 'm/d/Y'=>'MM/DD/YYYY', 'd/m/Y'=>'DD/MM/YYYY']],
    'time_format' => ['TenantMisc.timeFormat', ['24'=>lang('TenantMisc.hour24'), '12'=>lang('TenantMisc.hour12')]],
    'ui_language' => ['Studio.interfaceLanguage', ['en'=>'English', 'ar'=>'العربية']],
];
?>
<section class="form-section">
    <form id="system-settings-form" method="post" action="<?= base_url('settings/updateSystem') ?>" data-settings-form<?= !empty($settingsRecovery['draft']) ? ' data-recovered' : '' ?>>
        <?= csrf_field() ?>
        <input type="hidden" name="settings_revision" value="<?= esc($settingsRevision ?? '', 'attr') ?>">
        <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
        <input type="hidden" name="redirect_tab" value="system">
        <div class="settings-system-fields">
            <?php foreach ($fields as $name => [$label,$options]):
                $selected = (string) ($settingsRecovery['draft'][$name] ?? $settings[$name] ?? '');
            ?>
                <div class="form-field setting-<?= $name ?>">
                    <label for="setting-<?= $name ?>"><?= esc(lang($label)) ?></label>
                    <select id="setting-<?= $name ?>" name="<?= $name ?>" required <?= $settingsEdit ? '' : 'disabled' ?>
                            <?= in_array($name, ['timezone', 'date_format'], true) ? 'dir="ltr"' : '' ?>
                            <?= $name === 'timezone' ? 'aria-describedby="timezone-help"' : '' ?>>
                        <?php if (!isset($options[$selected])): ?><option value="" selected>—</option><?php endif ?>
                        <?php foreach ($options as $key => $value): ?>
                            <option value="<?= esc($key, 'attr') ?>" <?= $selected === (string) $key ? 'selected' : '' ?>><?= esc($value) ?></option>
                        <?php endforeach ?>
                    </select>
                    <?php if ($name === 'timezone'): ?><p id="timezone-help"><?= esc(lang('TenantMisc.timezoneHelp')) ?></p><?php endif ?>
                </div>
            <?php endforeach ?>
        </div>
        <?php if ($settingsEdit): ?>
            <footer class="settings-save">
                <button type="submit" class="button primary"><?= esc(lang('UI.settingsSaveChanges')) ?></button>
            </footer>
        <?php endif ?>
    </form>
</section>
