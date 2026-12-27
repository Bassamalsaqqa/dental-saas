<?php
helper('asset');
$contactFields = [
    'first_name' => ['firstName', 'text', 'given-name'],
    'last_name' => ['lastName', 'text', 'family-name'],
    'email' => ['emailAddress', 'email', 'email'],
    'phone' => ['phoneNumber', 'tel', 'tel'],
];
$passwordFields = [
    'current_password' => ['currentPassword', 'current-password'],
    'new_password' => ['newPassword', 'new-password'],
    'confirm_password' => ['confirmPassword', 'new-password'],
];
$errors = is_array(session('errors')) ? array_intersect_key(session('errors'), $contactFields + $passwordFields) : [];
$failure = session('error');
$invalid = static fn(string $field): string => isset($errors[$field])
    ? 'aria-invalid="true" aria-describedby="error-'.$field.'"' : '';
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['studio-forms','studio-management'] as $style): $asset = 'assets/css/'.$style.'.css'; ?>
    <link rel="stylesheet" href="<?= base_url($asset) ?>?v=<?= esc(asset_version($asset)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row profile-heading">
    <div>
        <h1><?= esc(lang('Studio.profile')) ?></h1>
        <?php if (empty($archiveEarningsOnly)): ?><p><?= esc(lang('CredentialForm.profileScope')) ?></p><?php endif ?>
    </div>
    <?php if (!empty($clinicRole)): ?>
        <div class="profile-role">
            <span><?= esc(lang('CredentialForm.clinicAccess')) ?></span>
            <strong><bdi><?= esc($clinicRole) ?></bdi></strong>
        </div>
    <?php endif ?>
</header>
<?php if (!empty($effectiveAccess)): ?>
<details class="form-section">
    <summary><?= esc(lang('UserRole.effectiveAccess')) ?></summary>
    <p><?= esc(implode(' • ', $effectiveAccess)) ?></p>
<p class="form-help"><?= esc(lang('UserRole.accessLimits')) ?></p>
</details>
<?php endif ?>
<?php if (isset($earnings)): ?>
<section class="form-section" aria-labelledby="my-earnings">
    <h2 id="my-earnings"><?= esc(lang('Finance.myEarnings')) ?></h2>
    <?php if (!$earnings): ?><p><?= esc(lang('Finance.noPersonalEarnings')) ?></p><?php endif ?>
    <?php foreach ($earnings as $entry): ?>
        <dl class="staff-provider-totals">
            <?php foreach (['earned'=>'earned','settled'=>'settled','due'=>'dueToMe'] as $field=>$label): ?>
                <div><dt><?= esc(lang('Finance.'.$label)) ?></dt>
                    <dd><bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($entry[$field], $entry['currency'])) ?></bdi></dd>
                </div>
            <?php endforeach ?>
        </dl>
    <?php endforeach ?>
</section>
<?php endif ?>
<?php if (empty($archiveEarningsOnly)): ?>
<?php if ($failure || $errors): ?>
    <section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus>
        <?php if ($failure): ?><p><?= esc(strip_tags((string) $failure)) ?></p><?php endif ?>
        <?php if ($errors): ?>
            <h2><?= esc(lang('Studio.checkFields')) ?></h2>
            <ul>
                <?php foreach ($errors as $field => $message): ?>
                    <li><a id="error-<?= esc($field, 'attr') ?>" href="#<?= esc($field, 'attr') ?>"><?= esc($message) ?></a></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
<?php endif ?>
<div class="account-layout">
    <form action="<?= base_url('profile/update') ?>" method="post" class="studio-form account-main">
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <input type="hidden" name="record_revision" value="<?= esc($contactRevision, 'attr') ?>">
        <section class="form-section">
            <header><h2><?= esc(lang('TenantMisc.personalInformation')) ?></h2></header>
            <div class="account-identity-grid">
                <?php foreach ($contactFields as $field => [$label, $type, $autocomplete]): ?>
                    <div class="form-field">
                        <label for="<?= $field ?>"><?= esc(lang('TenantMisc.'.$label)) ?></label>
                        <input type="<?= $type ?>" id="<?= $field ?>" name="<?= $field ?>" autocomplete="<?= $autocomplete ?>"
                               value="<?= esc(old($field, $user->$field ?? '', false), 'attr') ?>"
                               dir="<?= $type === 'text' ? 'auto' : 'ltr' ?>" <?= $invalid($field) ?>
                               <?php if ($type === 'text'): ?>required minlength="2" maxlength="50"
                               <?php elseif ($type === 'tel'): ?>minlength="10" maxlength="15"
                               <?php else: ?>required<?php endif ?>>
                    </div>
                <?php endforeach ?>
            </div>
            <footer class="account-save">
                <button type="submit" class="button primary"><?= esc(lang('TenantMisc.updateProfile')) ?></button>
            </footer>
        </section>
    </form>

    <form action="<?= base_url('profile/change-password') ?>" method="post" class="studio-form account-security" data-password-form>
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <section class="form-section">
            <header><h2><?= esc(lang('TenantMisc.changePassword')) ?></h2></header>
            <div class="security-fields">
                <?php foreach ($passwordFields as $field => [$label, $autocomplete]): ?>
                    <div class="form-field">
                        <label for="<?= $field ?>"><?= esc(lang('TenantMisc.'.$label)) ?></label>
                        <input type="password" id="<?= $field ?>" name="<?= $field ?>" dir="ltr"
                               autocomplete="<?= $autocomplete ?>" required <?= $invalid($field) ?>
                               <?= $field === 'new_password' ? 'minlength="8"' : '' ?>>
                        <?php if ($field === 'new_password'): ?>
                            <small><?= esc(lang('Studio.pcPasswordLength')) ?></small>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
            </div>
            <footer class="account-save">
                <button type="submit" class="button primary"><?= esc(lang('TenantMisc.changePassword')) ?></button>
            </footer>
        </section>
    </form>
</div>
<section class="form-section account-section">
    <header><h2><?= esc(lang('TenantMisc.accountInformation')) ?></h2></header>
    <dl class="account-facts">
        <div>
            <dt><?= esc(lang('TenantMisc.userIdLabel')) ?></dt>
            <dd><bdi dir="ltr">#<?= (int) $user->id ?></bdi></dd>
        </div>
        <div>
            <dt><?= esc(lang('TenantMisc.statusLabel')) ?></dt>
            <dd><?= esc(lang('TenantMisc.'.($user->active ? 'statusActive' : 'statusInactive'))) ?></dd>
        </div>
        <div>
            <dt><?= esc(lang('TenantMisc.lastLoginLabel')) ?></dt>
            <dd><bdi><?= esc($user->last_login ? formatDateTime($user->last_login) : lang('TenantMisc.never')) ?></bdi></dd>
        </div>
        <div>
            <dt><?= esc(lang('TenantMisc.createdLabel')) ?></dt>
            <dd><bdi><?= esc(formatDate($user->created_on)) ?></bdi></dd>
        </div>
    </dl>
    <?php if ($user_groups): ?>
        <h3><?= esc(lang('Studio.accountGroups')) ?></h3>
        <p><?= esc(lang('CredentialForm.accountOnly')) ?></p>
        <div class="account-groups">
            <?php foreach ($user_groups as $group): ?><span><bdi><?= esc(ucfirst($group->name)) ?></bdi></span><?php endforeach ?>
        </div>
    <?php endif ?>
</section>
<?php endif ?>
<?= $this->endSection() ?>
<?php if (empty($archiveEarningsOnly)): ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-management.js') ?>?v=<?= esc(asset_version('assets/js/studio-management.js')) ?>" defer></script>
<?= $this->endSection() ?>
<?php endif ?>
