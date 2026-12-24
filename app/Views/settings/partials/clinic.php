<?php
$fields = [
    'clinic_name' => ['UI.settingsClinicName', 'text', 2, 100],
    'clinic_phone' => ['UI.settingsClinicPhone', 'tel', 10, 20],
    'clinic_email' => ['UI.settingsClinicEmail', 'email', 1, 100],
    'clinic_address' => ['UI.settingsClinicAddress', 'textarea', 10, 500],
    'clinic_website' => ['UI.settingsClinicWebsite', 'url', 0, 200],
    'clinic_tagline' => ['UI.settingsClinicTagline', 'text', 0, 100],
];
?>
<section class="form-section">
    <form method="post" action="<?= base_url('settings/updateClinic') ?>" enctype="multipart/form-data" data-review-profile data-settings-form<?= !empty($settingsRecovery['draft']) ? ' data-recovered' : '' ?>>
        <?= csrf_field() ?>
        <input type="hidden" name="settings_revision" value="<?= esc($settingsRevision ?? '', 'attr') ?>">
        <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
        <div class="settings-profile-fields">
            <?php foreach ($fields as $name => [$label, $type, $min, $max]):
                $saved = $settings[$name] ?? ($name === 'clinic_name' ? ($clinic['name'] ?? '') : '');
                $value = $settingsRecovery['draft'][$name] ?? $saved;
            ?>
                <div class="form-field setting-<?= $name ?>">
                    <label for="setting-<?= $name ?>">
                        <?= esc(lang($label)) ?>
                        <?php if (!$min): ?><span><?= esc(lang('Studio.optionalField')) ?></span><?php endif ?>
                    </label>
                    <?php if ($type === 'textarea'): ?>
                        <textarea data-saved="<?= esc($saved, 'attr') ?>" id="setting-<?= $name ?>" name="<?= $name ?>" rows="2" dir="auto" required
                                  minlength="<?= $min ?>" maxlength="<?= $max ?>" <?= $settingsEdit ? '' : 'readonly' ?>><?= esc($value) ?></textarea>
                    <?php else: ?>
                        <input data-saved="<?= esc($saved, 'attr') ?>" id="setting-<?= $name ?>" type="<?= $type ?>" name="<?= $name ?>" value="<?= esc($value, 'attr') ?>"
                               dir="<?= $type === 'text' ? 'auto' : 'ltr' ?>" minlength="<?= $min ?>" maxlength="<?= $max ?>"
                               <?= $min ? 'required' : '' ?> <?= $settingsEdit ? '' : 'readonly' ?>>
                    <?php endif ?>
                </div>
            <?php endforeach ?>
            <div class="form-field setting-clinic_logo">
                <label for="setting-clinic_logo"><?= esc(lang('UI.settingsClinicLogo')) ?></label>
                <?php if (!empty($currentLogo)): ?>
                    <img data-current-logo hidden src="<?= esc($currentLogo, 'attr') ?>" alt="<?= esc(lang('Studio.currentLogo'), 'attr') ?>" width="120">
                <?php endif ?>
                <p data-logo-state><?= esc(lang(($settings['clinic_logo_path'] ?? '') === '' ? 'Studio.noLogo' : 'Studio.logoUnavailable')) ?></p>
                <input data-saved="<?= esc(lang(empty($settings['clinic_logo_path']) ? 'Studio.noLogo' : 'Studio.currentLogo'), 'attr') ?>" data-removed="<?= esc(lang('Studio.noLogo'), 'attr') ?>" id="setting-clinic_logo" type="file" name="clinic_logo" aria-describedby="logo-help"
                       accept="image/png,image/jpg,image/jpeg,image/webp" <?= $settingsEdit ? '' : 'disabled' ?>>
                <p id="logo-help"><?= esc(lang('UI.settingsClinicLogoHelp')) ?></p>
                <?php if ($settingsEdit && !empty($settings['clinic_logo_path'])): ?>
                    <label><input type="checkbox" name="clinic_logo_remove" value="1"> <?= esc(lang('Studio.removeLogo')) ?></label>
                <?php endif ?>
            </div>
        </div>
        <?php if ($settingsEdit): ?>
            <footer class="settings-save">
                <button type="submit" class="button primary"><?= esc(lang('UI.settingsSaveChanges')) ?></button>
            </footer>
        <?php endif ?>
    </form>
</section>
