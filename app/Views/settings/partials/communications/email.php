<div class="form-field setting-smtp_host">
    <label for="smtp_host"><?= esc(lang('TenantMisc.smtpHost')) ?></label>
    <input id="smtp_host" autocomplete="off" aria-describedby="saved-address" <?= $reenter ? 'required' : '' ?> name="config[smtp_host]" dir="ltr" value="<?= esc($config['smtp_host'] ?? '', 'attr') ?>">
    <p id="saved-address" <?= $editor['protectedAddress'] && !$reenter ? '' : 'hidden' ?>><?= esc(lang('Studio.channelProtectedAddress')) ?></p>
</div>
<div class="form-field setting-smtp_port">
    <label for="smtp_port"><?= esc(lang('TenantMisc.port')) ?></label>
    <input id="smtp_port" name="config[smtp_port]" type="number" inputmode="numeric" dir="ltr" min="1" max="65535"
           value="<?= esc($config['smtp_port'] ?? '587', 'attr') ?>">
</div>
<div class="form-field setting-smtp_crypto">
    <label for="smtp_crypto"><?= esc(lang('TenantMisc.encryption')) ?></label>
    <select id="smtp_crypto" name="config[smtp_crypto]" dir="ltr">
        <?php if (!in_array($config['smtp_crypto'] ?? 'tls', ['tls','ssl'], true)): ?>
            <option selected disabled><?= esc(lang('Studio.channelKeepLegacy')) ?></option>
        <?php endif ?>
        <?php foreach (['tls', 'ssl'] as $mode): ?>
            <option value="<?= $mode ?>" <?= ($config['smtp_crypto'] ?? 'tls') === $mode ? 'selected' : '' ?>><?= strtoupper($mode) ?></option>
        <?php endforeach ?>
    </select>
</div>
<div class="form-field">
    <label for="smtp_user"><?= esc(lang('TenantMisc.user')) ?></label>
    <input id="smtp_user" name="config[smtp_user]" dir="ltr" autocomplete="off" value="<?= esc($config['smtp_user'] ?? '', 'attr') ?>">
</div>
<?php if ($canWrite): ?>
    <div class="form-field">
        <label for="smtp_pass"><?= esc(lang('TenantMisc.pass')) ?></label>
        <input id="smtp_pass" name="config[smtp_pass]" type="password" dir="ltr" autocomplete="new-password" aria-describedby="smtp-help">
        <p id="smtp-help"><?= esc(lang('Studio.channelKeepPassword')) ?></p>
    </div>
<?php endif ?>
