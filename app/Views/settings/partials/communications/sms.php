<div class="form-field">
    <label for="sms_provider"><?= esc(lang('TenantMisc.smsProvider')) ?></label>
    <select id="sms_provider" name="config[provider]">
        <?php $providers = ['' => lang('TenantMisc.selectProvider'), 'unifonic'=>'Unifonic', 'twilio'=>'Twilio',
            'msegat'=>'Msegat', 'custom'=>lang('TenantMisc.customApi')]; ?>
        <?php if (!array_key_exists($config['provider'] ?? '', $providers)): ?>
            <option selected disabled><?= esc(lang('Studio.channelKeepLegacy')) ?></option>
        <?php endif ?>
        <?php foreach ($providers as $code => $label): ?>
            <option value="<?= $code ?>" <?= ($config['provider'] ?? '') === $code ? 'selected' : '' ?>><?= esc($label) ?></option>
        <?php endforeach ?>
    </select>
</div>
<div class="form-field">
    <label for="sms_sender_id"><?= esc(lang('TenantMisc.senderIdFrom')) ?></label>
    <input id="sms_sender_id" name="config[sender_id]" dir="auto" value="<?= esc($config['sender_id'] ?? '', 'attr') ?>">
</div>
<div class="form-field">
    <label for="sms_base_url"><?= esc(lang('TenantMisc.baseApiUrl')) ?></label>
    <input id="sms_base_url" autocomplete="off" aria-describedby="saved-address" <?= $reenter ? 'required' : '' ?> name="config[base_url]" dir="ltr" type="url" value="<?= esc($config['base_url'] ?? '', 'attr') ?>">
    <p id="saved-address" <?= $editor['protectedAddress'] && !$reenter ? '' : 'hidden' ?>><?= esc(lang('Studio.channelProtectedAddress')) ?></p>
</div>
<?php if ($canWrite): ?>
    <div class="form-field">
        <label for="sms_api_key"><?= esc(lang('TenantMisc.apiKeyToken')) ?></label>
        <input id="sms_api_key" name="config[api_key]" type="password" autocomplete="new-password" dir="ltr" aria-describedby="sms-key-help">
        <p id="sms-key-help"><?= esc(lang('Studio.channelKeepKey')) ?></p>
    </div>
<?php endif ?>
