<section class="form-section"><header><h2><?= esc(lang('UI.settingsClinicProfile')) ?></h2></header><form method="post" action="<?= base_url('settings/updateClinic') ?>" enctype="multipart/form-data" data-settings-form><?= csrf_field() ?><div class="settings-profile-fields">
<?php foreach(['clinic_name'=>['UI.settingsClinicName','text',true],'clinic_phone'=>['UI.settingsClinicPhone','tel',true],'clinic_email'=>['UI.settingsClinicEmail','email',true],'clinic_website'=>['UI.settingsClinicWebsite','url',false],'clinic_tagline'=>['UI.settingsClinicTagline','text',false]] as $name=>[$label,$type,$required]): ?><div class="form-field setting-<?= $name ?>"><label for="setting-<?= $name ?>"><?= esc(lang($label)) ?></label><input id="setting-<?= $name ?>" type="<?= $type ?>" name="<?= $name ?>" value="<?= esc(old($name,$settings[$name]??($name==='clinic_name'?($clinic['name']??''):'')),'attr') ?>" <?= $required?'required':'' ?>></div><?php endforeach; ?>
<div class="form-field setting-clinic_logo"><label for="setting-clinic_logo"><?= esc(lang('UI.settingsClinicLogo')) ?></label>
<?php if (!empty($currentLogo)): ?>
    <img data-current-logo hidden src="<?= esc($currentLogo, 'attr') ?>" alt="<?= esc(lang('Studio.currentLogo'), 'attr') ?>" width="120">
<?php endif; ?>
<p data-logo-state><?= esc(lang(($settings['clinic_logo_path'] ?? '') === '' ? 'Studio.noLogo' : 'Studio.logoUnavailable')) ?></p>
<input id="setting-clinic_logo" type="file" name="clinic_logo" <?= $settingsEdit ? '' : 'disabled' ?>>
<?php if ($settingsEdit && !empty($settings['clinic_logo_path'])): ?>
    <label><input type="checkbox" name="clinic_logo_remove" value="1"> <?= esc(lang('Studio.removeLogo')) ?></label>
<?php endif; ?>
<p><?= esc(lang('UI.settingsClinicLogoHelp')) ?></p></div><div class="form-field setting-clinic_address"><label for="setting-clinic_address"><?= esc(lang('UI.settingsClinicAddress')) ?></label><textarea id="setting-clinic_address" name="clinic_address" rows="3" required><?= esc(old('clinic_address',$settings['clinic_address']??'')) ?></textarea></div></div><footer class="settings-save"><button type="submit" class="button primary" <?= $settingsEdit?'':'disabled' ?>><?= esc(lang('UI.settingsSaveChanges')) ?></button></footer></form></section>
