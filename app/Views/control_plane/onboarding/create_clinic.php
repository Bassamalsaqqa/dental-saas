<?php
use App\Services\PlatformPlanEditor;

helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$label = static fn(string $key) => esc(lang('Studio.' . $key));
$targets = [
    'default_currency'=>'onboarding-currency', 'default_timezone'=>'onboarding-timezone',
    'clinic_name'=>'onboarding-clinic','admin_email'=>'onboarding-email','admin_name'=>'onboarding-admin',
    'admin_password'=>'admin_password','plan_id'=>'onboarding-plan',
];
$old = static fn(string $field) => esc($draft[$field] ?? '', 'attr');
$invalid = static fn(string $field) => isset($errors[$field]) ? 'aria-invalid="true" aria-describedby="error-' . $targets[$field] . '"' : '';
$choices = $summaries = $versions = [];
foreach ($plans as $plan) {
    $versions[(int) $plan['id']] = PlatformPlanEditor::revision($plan);
    $facts = PlatformPlanEditor::summary($plan);
    $choices[] = [
        'id'=>$plan['id'],
        'name'=>implode(' · ', array_filter([$plan['name'], $facts['price'], $facts['term']], static fn($value) => $value !== '')),
    ];
    $summaries[(int) $plan['id']] = array_values($facts['limits']);
}
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<?php foreach (['forms','platform-onboarding'] as $file):
    $src = 'assets/css/studio-' . $file . '.css'; ?>
    <link rel="stylesheet" href="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <h1><?= $label('platformCreateClinic') ?></h1>
    <a class="button secondary" href="<?= base_url('controlplane/clinics') ?>"><?= esc(lang('UI.cpClinics')) ?></a>
</header>
<?php if ($errors || $problem): ?>
    <section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus>
        <h2><?= $label('checkFields') ?></h2>
        <?php if ($problem): ?><p><?= esc($problem) ?></p><?php endif ?>
        <?php if ($errors): ?>
        <ul>
            <?php foreach ($errors as $key=>$error): ?>
                <li id="error-<?= esc($targets[$key], 'attr') ?>">
                    <?php if ($plans): ?><a href="#<?= esc($targets[$key], 'attr') ?>"><?= esc($error) ?></a>
                    <?php else: ?><?= esc($error) ?><?php endif ?>
                </li>
            <?php endforeach ?>
        </ul>
        <?php endif ?>
    </section>
<?php endif ?>
<?php if (!$plans): ?>
    <section class="form-section">
        <h2><?= $label('platformStartingPlan') ?></h2>
        <p><?= $label('platformNoActivePlans') ?></p>
        <a class="button primary" href="<?= base_url('controlplane/plans') ?>"><?= esc(lang('UI.cpPlans')) ?></a>
        <a class="button secondary" href="<?= base_url('controlplane/plans/create') ?>"><?= $label('planCreate') ?></a>
    </section>
<?php else: ?>
    <form class="studio-form platform-onboarding" id="platform-onboarding" action="<?= base_url('controlplane/onboarding/clinic/create') ?>"
          method="post" data-unsaved-form <?= isset($languageRetry) ? 'data-recovered' : '' ?> data-prevent-repeat data-pending-text="<?= $label('submittingForm') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="plan_versions" value="<?= esc(json_encode($versions, JSON_THROW_ON_ERROR), 'attr') ?>">
        <div class="platform-onboarding-main">
            <section class="form-section">
                <header><h2><?= $label('platformClinicIdentity') ?></h2></header>
                <div class="form-field">
                    <label for="onboarding-clinic"><?= $label('platformClinicName') ?> *</label>
                    <input id="onboarding-clinic" name="clinic_name" dir="auto" minlength="3" maxlength="100"
                           value="<?= $old('clinic_name') ?>" <?= $invalid('clinic_name') ?> required>
                </div>
                <?php foreach (['default_currency'=>'pcCurrency', 'default_timezone'=>'pcZone'] as $field=>$caption):
                    $options = $field === 'default_currency' ? \App\Libraries\PlatformSettingsReview::CURRENCIES : DateTimeZone::listIdentifiers();
                    $value = $draft[$field] ?? $clinicDefaults[$field] ?? '';
                ?>
                    <div class="form-field">
                        <label for="<?= $targets[$field] ?>"><?= $label($caption) ?> *</label>
                        <select id="<?= $targets[$field] ?>" name="<?= $field ?>" dir="ltr" required <?= $invalid($field) ?>>
                            <?php if (!in_array($value, $options, true)): ?><option selected value="">—</option><?php endif ?>
                            <?php foreach ($options as $option): ?>
                                <option value="<?= esc($option, 'attr') ?>" <?= $option === $value ? 'selected' : '' ?>><?= esc($option) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>
                <?php endforeach ?>
            </section>
            <section class="form-section">
                <header><h2><?= $label('platformInitialAdmin') ?></h2></header>
                <div class="platform-onboarding-admin">
                    <div class="form-field">
                        <label for="onboarding-email"><?= $label('platformEmail') ?> *</label>
                        <input id="onboarding-email" name="admin_email" type="email" dir="ltr" required autocomplete="off"
                               value="<?= $old('admin_email') ?>" <?= $invalid('admin_email') ?> data-user-email-check
                               data-password-targets="#admin_password" data-existing-note-target="#onboarding-email-exists-note">
                        <input type="hidden" name="reviewed_admin" disabled>
                    </div>
                    <div class="form-field">
                        <label for="onboarding-admin"><?= $label('platformAdminName') ?> *</label>
                        <input id="onboarding-admin" name="admin_name" dir="auto" required minlength="3" maxlength="100"
                               value="<?= $old('admin_name') ?>" <?= $invalid('admin_name') ?>>
                    </div>
                    <div id="onboarding-email-exists-note" class="account-lookup" role="status" hidden>
                        <span data-note-text></span>
                        <button class="button secondary" type="button" data-email-retry hidden><?= $label('retry') ?></button>
                    </div>
                    <div class="form-field platform-onboarding-password">
                        <label for="admin_password"><?= esc(lang('UserRole.password')) ?> *</label>
                        <input id="admin_password" name="admin_password" type="password" minlength="8" dir="ltr" autocomplete="new-password" <?= $invalid('admin_password') ?>>
                        <small><?= $label('platformInitialPasswordHelp') ?></small>
                    </div>
                </div>
            </section>
            <section class="form-section">
                <div class="form-field">
                    <label for="onboarding-plan"><?= $label('platformStartingPlan') ?> *</label>
                    <?= view('control_plane/partials/directory_select', [
                        'fieldId'=>'onboarding-plan','fieldName'=>'plan_id','choices'=>$choices,
                        'selectedId'=>(int) ($draft['plan_id'] ?? 0),'required'=>true,
                        'pickerLabel'=>'Studio.platformPlanPicker','emptyLabel'=>lang('Studio.chooseOption'),
                    ]) ?>
                </div>
                <dl class="platform-onboarding-limits" data-plan-summary="<?= esc(json_encode($summaries, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'attr') ?>" hidden>
                    <?php foreach (['patient_limit','user_seats','storage_gb'] as $field): ?>
                        <div><dt><?= $label(PlatformPlanEditor::LIMITS[$field][1]) ?></dt><dd></dd></div>
                    <?php endforeach ?>
                </dl>
            </section>
        </div>
        <aside class="form-section platform-onboarding-finish">
            <h2><?= $label('platformCreateWorkspace') ?></h2>
            <p><?= $label('platformProvisionHelp') ?></p>
            <p><?= $label('pcSetupHelp') ?></p>
            <dl>
                <?php foreach (['clinic_name'=>'platformClinic','admin_name'=>'platformInitialAdmin','plan_id'=>'planName','default_currency'=>'pcCurrency','default_timezone'=>'pcZone'] as $key=>$title): ?>
                    <div>
                        <dt><?= $label($title) ?></dt>
                        <dd><bdi data-onboarding-review="<?= $key ?>">—</bdi></dd>
                        <?php if ($key === 'admin_name'): ?>
                            <dd><bdi dir="ltr" data-onboarding-review="admin_email">—</bdi></dd>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
            </dl>
            <p class="platform-onboarding-manual"
               data-existing-welcome="<?= esc(lang('Studio.platformExistingWelcome'), 'attr') ?>"><?= $label('platformWelcomeManual') ?></p>
            <button class="button primary" type="submit"><?= $label('platformCreateClinic') ?></button>
            <a class="button secondary" href="<?= base_url('controlplane/clinics') ?>" data-form-cancel><?= $label('cancel') ?></a>
        </aside>
    </form>
    <dialog id="form-discard-dialog" class="help-dialog" aria-labelledby="discard-title">
        <header>
            <h2 id="discard-title"><?= $label('discardTitle') ?></h2>
            <button class="icon-button" type="button" data-close aria-label="<?= $label('close') ?>"><?= $studioIcon('close') ?></button>
        </header>
        <footer class="platform-onboarding-dialog-actions">
            <button class="button secondary" type="button" data-discard-stay><?= $label('keepEditing') ?></button>
            <button class="button primary" type="button" data-discard-confirm><?= $label('discardChanges') ?></button>
        </footer>
    </dialog>
    <?= view('components/email_check_script', ['emailCheckUrl'=>base_url('controlplane/onboarding/check-email')]) ?>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php foreach (['studio-patient-picker','studio-platform-onboarding','studio-forms'] as $file):
    $src = 'assets/js/' . $file . '.js'; ?>
    <script src="<?= base_url($src) ?>?v=<?= esc(asset_version($src)) ?>" defer></script>
<?php endforeach ?>
<?= $this->endSection() ?>
