<?php
// Rendered by the patient workspace only for editors. Delivery and opt-out decisions stay with the channel.
include APPPATH.'Views/layouts/partials/studio_icons.php';
$number = trim((string) ($patient_whatsapp['wa_number'] ?? ''));
$linked = trim((string) ($patient_whatsapp['bsuid'] ?? '')) !== ''
    || trim((string) ($patient_whatsapp['parent_bsuid'] ?? '')) !== '';
$verified = ($patient_whatsapp['resolution_status'] ?? '') === 'verified';
$statusLabel = match ($patient_whatsapp['resolution_status'] ?? '') {
    'verified' => 'patientWaVerified',
    'pending' => 'patientWaPending',
    'ambiguous' => 'patientWaAmbiguous',
    'failed' => 'patientWaFailed',
    default => 'patientWaNotVerified',
};
?>
<dialog id="patient-whatsapp" class="help-dialog" aria-labelledby="patient-wa-title"
        data-session="<?= esc(lang('Studio.commandSession'), 'attr') ?>"
        data-disabled="<?= esc(lang('Studio.commandAccountDisabled'), 'attr') ?>"
        data-context="<?= esc(lang('Studio.contextChanged'), 'attr') ?>"
        data-forbidden="<?= esc(lang('Studio.commandForbidden'), 'attr') ?>">
    <header>
        <h2 id="patient-wa-title"><?= esc(lang($number === '' ? 'UI.patientWaAdd' : 'UI.patientWaNumber')) ?></h2>
        <button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
    </header>
    <form class="record-command" method="post" action="<?= base_url('patient/'.(int) $patient['id'].'/whatsapp-identity') ?>"
          data-stale="<?= esc(lang('Studio.recordNeedsReview'), 'attr') ?>"
          data-invalid="<?= esc(lang('UI.patientWaInvalid'), 'attr') ?>"
          data-pending-label="<?= esc(lang('UI.patientWaPending'), 'attr') ?>"
          data-failed="<?= esc(lang('UI.patientWaSaveError'), 'attr') ?>"
          data-unknown="<?= esc(lang('Studio.commandUnknown'), 'attr') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="record_revision" value="<?= esc($patient_wa_revision, 'attr') ?>">
        <p>
            <strong><bdi><?= esc(trim($patient['first_name'].' '.$patient['last_name'])) ?></bdi></strong>
            · <bdi dir="ltr"><?= esc($patient['patient_id'] ?? $patient['id']) ?></bdi>
        </p>
        <p data-wa-current<?= !$linked && $number === '' ? ' hidden' : '' ?>>
            <bdi dir="<?= $number === '' ? 'auto' : 'ltr' ?>"><?= esc($number !== '' ? $number : lang('UI.patientWaLinked')) ?></bdi> · <span><?= esc(lang('UI.'.$statusLabel)) ?>
                <?php if ($verified && !empty($patient_whatsapp['verified_at'])): ?>
                    · <bdi><?= esc(formatDateTime($patient_whatsapp['verified_at'])) ?></bdi>
                <?php endif ?>
            </span>
        </p>
        <p class="form-notice" data-wa-stopped<?= empty($patient_whatsapp_optout) ? ' hidden' : '' ?>><?= esc(lang('UI.patientWaStopped')) ?></p>
        <div class="form-field">
            <label for="patient-wa-number"><?= esc(lang('UI.patientWaNumber')) ?></label>
            <input type="tel" name="wa_number" inputmode="tel" autocomplete="off" id="patient-wa-number" dir="ltr"
                   value="<?= esc($number, 'attr') ?>" aria-describedby="patient-wa-help patient-wa-error" required autofocus>
            <p id="patient-wa-help"><?= esc(lang('UI.patientWaHelp')) ?></p>
        </div>
        <?php if ($linked): ?><p data-wa-detach><?= esc(lang('UI.patientWaDetach')) ?></p><?php endif ?>
        <p><?= esc(lang('UI.patientWaEffect')) ?></p>
        <p data-wa-saved role="status" hidden tabindex="-1"><?= esc(lang('UI.patientWaSaved')) ?></p>
        <p data-wa-pending role="status" hidden tabindex="-1"><?= esc(lang('Studio.commandPending')) ?></p>
        <p id="patient-wa-error" class="form-notice form-notice--error" role="alert" hidden tabindex="-1"></p>
        <footer>
            <button class="button secondary" type="button" data-close data-done="<?= esc(lang('Studio.close'), 'attr') ?>"><?= esc(lang('Studio.cancel')) ?></button>
            <button class="button primary" type="button" hidden data-command-review><?= esc(lang('Studio.recordReviewNow')) ?></button>
            <button class="button primary" type="submit" disabled><?= esc(lang('UI.patientWaSave')) ?></button>
        </footer>
    </form>
    <?php if (!empty($patient_wa_permission) && !$patient_wa_permission['blocked']): ?>
    <form method="post" action="<?= base_url('patient/'.(int)$patient['id'].'/whatsapp-permission') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
        <input type="hidden" name="record_revision" value="<?= esc($patient_wa_revision, 'attr') ?>">
        <input type="hidden" name="permission_revision" value="<?= esc($patient_wa_permission['revision'], 'attr') ?>">
        <fieldset>
            <legend><?= esc(lang('UI.waDemo')) ?></legend>
            <?php if ($patient_wa_permission['verified']): ?>
                <?php if ($patient_wa_permission['granted']): ?>
                    <p><?= esc(lang('UI.waMethod')) ?> · <?= esc(lang($patient_wa_permission['method'] === 'written' ? 'UI.waWritten' : 'UI.waVerbal')) ?>
                        · <?= $patient_wa_permission['language'] === 'ar' ? 'العربية' : 'English' ?>
                        · <bdi><?= esc(formatDateTime($patient_wa_permission['recorded'])) ?></bdi>
                        · <?= esc(lang('UI.waRecorder')) ?> #<?= (int)$patient_wa_permission['actor'] ?>
                        · <bdi><?= esc($patient_wa_permission['notice']) ?></bdi></p>
                <?php endif ?>
                <?php foreach (\App\Services\PatientWhatsAppSimulation::PURPOSES as $purpose): ?>
                    <label><input type="checkbox" name="purposes[]" value="<?= esc($purpose, 'attr') ?>"
                        <?= in_array($purpose, $patient_wa_permission['granted'], true) ? 'checked' : '' ?>>
                        <?= esc(lang('UI.wa_'.$purpose)) ?></label>
                <?php endforeach ?>
                <label><?= esc(lang('UI.waLanguage')) ?>
                    <select name="language" required><option value=""></option><option value="ar">العربية</option><option value="en">English</option></select>
                </label>
                <label><?= esc(lang('UI.waMethod')) ?>
                    <select name="method" required><option value=""></option><option value="verbal"><?= esc(lang('UI.waVerbal')) ?></option>
                        <option value="written"><?= esc(lang('UI.waWritten')) ?></option></select>
                </label>
                <label><input type="checkbox" name="self" value="1" required> <?= esc(lang('UI.waSelf')) ?></label>
                <button class="button primary" type="submit" name="action" value="grant"><?= esc(lang('UI.waGrant')) ?></button>
            <?php endif ?>
            <button class="button" type="submit" name="action" value="withdraw" formnovalidate><?= esc(lang('UI.waWithdraw')) ?></button>
        </fieldset>
    </form>
    <?php endif ?>
</dialog>
