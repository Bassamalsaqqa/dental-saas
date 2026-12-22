<?php if ($activePage === 'system-preferences'): ?>
<?php $defaultTimezone = $settings['default_timezone'] ?? 'Asia/Jerusalem';$defaultDateFormat = $settings['default_date_format'] ?? 'd/m/Y';$defaultTimeFormat = (string) ($settings['default_time_format'] ?? '12');$defaultCurrency = $settings['default_currency'] ?? 'ILS';$defaultCurrencyPosition = $settings['default_currency_position'] ?? 'after'; ?>
<section id="tab-system-preferences" class="settings-content" aria-labelledby="nav-system-preferences">
<?php
$settingOpen('controlplane/settings/tenant-defaults', 'Defaults',
    'data-defaults="' . esc(lang('SettingsReview.defaults'), 'attr') . '"'
    . ' data-current="' . esc(lang('SettingsReview.current'), 'attr') . '"'
    . ' data-proposed="' . esc(lang('SettingsReview.proposed'), 'attr') . '"'
    . ' data-draft-note="' . esc(lang('SettingsReview.recovered'), 'attr') . '"');
?>
<p class="settings-context">
<?= $st('NewClinics') ?>
</p>
<input type="hidden" name="redirect_tab" value="system-preferences">
<div class="settings-fields">
<div class="form-field">
<label for="setting-default_timezone">
<?= $st('Timezone') ?>
</label>
<select name="default_timezone" id="setting-default_timezone" dir="ltr" required>
    <?php $zones = DateTimeZone::listIdentifiers();
    if (!in_array($defaultTimezone, $zones, true)) array_unshift($zones, $defaultTimezone);
    foreach ($zones as $zone): ?>
        <option value="<?= esc($zone, 'attr') ?>" <?= $defaultTimezone === $zone ? 'selected' : '' ?>><?= esc($zone) ?></option>
    <?php endforeach ?>
</select>
</div>
<div class="form-field">
<label for="setting-default_date_format">
<?= $st('DateFormat') ?>
</label>
<select name="default_date_format" id="setting-default_date_format" required>
                            <option value="Y-m-d" <?= $defaultDateFormat === 'Y-m-d' ? 'selected' : '' ?>>YYYY-MM-DD</option>
                            <option value="m/d/Y" <?= $defaultDateFormat === 'm/d/Y' ? 'selected' : '' ?>>MM/DD/YYYY</option>
                            <option value="d/m/Y" <?= $defaultDateFormat === 'd/m/Y' ? 'selected' : '' ?>>DD/MM/YYYY</option>
                        </select>
</div>
<div class="form-field">
<label for="setting-default_time_format">
<?= $st('TimeFormat') ?>
</label>
<select name="default_time_format" id="setting-default_time_format" required>
                            <option value="24" <?= $defaultTimeFormat === '24' ? 'selected' : '' ?>><?= $st('Hour24') ?></option>
                            <option value="12" <?= $defaultTimeFormat === '12' ? 'selected' : '' ?>><?= $st('Hour12') ?></option>
                        </select>
</div>
<div class="form-field">
<label for="setting-default_currency">
<?= $st('Currency') ?>
</label>
<select name="default_currency" id="setting-default_currency" required>
                            <option value="ILS" <?= $defaultCurrency == 'ILS' ? 'selected' : '' ?>><?= $st('ILS') ?></option>
                            <option value="USD" <?= $defaultCurrency == 'USD' ? 'selected' : '' ?>><?= $st('USD') ?></option>
                            <option value="JOD" <?= $defaultCurrency == 'JOD' ? 'selected' : '' ?>><?= $st('JOD') ?></option>
                            <option value="EUR" <?= $defaultCurrency == 'EUR' ? 'selected' : '' ?>><?= $st('EUR') ?></option>
                            <option value="GBP" <?= $defaultCurrency == 'GBP' ? 'selected' : '' ?>><?= $st('GBP') ?></option>
                        </select>
</div>
<div class="form-field">
<label for="setting-default_currency_position">
<?= $st('CurrencyPosition') ?>
</label>
<select name="default_currency_position" id="setting-default_currency_position" required>
                            <option value="before" <?= $defaultCurrencyPosition === 'before' ? 'selected' : '' ?>><?= $st('Before') ?></option>
                            <option value="after" <?= $defaultCurrencyPosition === 'after' ? 'selected' : '' ?>><?= $st('After') ?></option>
                        </select>
</div>
</div>
<?php $settingClose(); ?>
</section>
<?php else: ?>
<section id="tab-working-hours" class="settings-content" aria-labelledby="nav-working-hours">
<?php $settingOpen('controlplane/settings/tenant-defaults','Hours'); ?>
<p class="settings-context">
<?= $st('NewClinics') ?>
</p>
<input type="hidden" name="redirect_tab" value="working-hours">
<div class="settings-fields">
<?php $settingField('default_working_hours_start','Opens','time','required data-clinic-time="1"');$settingField('default_working_hours_end','Closes','time','required data-clinic-time="1"');$settingField('default_appointment_duration','Slot','number','required min="15" max="479"'); ?>
</div>
<fieldset class="settings-days">
<legend>
<?= $st('Days') ?>
</legend>
<?php $workingDefaults=$settings['default_working_days']??['monday','tuesday','wednesday','thursday','friday'];foreach(['monday','tuesday','wednesday','thursday','friday','saturday','sunday'] as $day): ?>
<label>
<input type="checkbox" name="default_working_days[]" value="<?= esc($day) ?>" <?= in_array($day,$workingDefaults,true)?'checked':'' ?>>
<span>
<?= $st(ucfirst($day)) ?>
</span>
</label>
<?php endforeach; ?>
</fieldset>
<?php $settingClose(); ?>
</section>
<?php endif ?>
