<?php
helper('asset');
$proposal = json_decode($proposed_dto_json, true, 512, JSON_THROW_ON_ERROR);
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-settings.css') ?>?v=<?= esc(asset_version('assets/css/studio-settings.css')) ?>">
<?= $this->endSection() ?>

<?= $this->section('content') ?>
<div class="impact-workspace">
    <header class="record-heading">
        <div>
            <h1><?= esc(lang('DoctorScheduleSettings.impactReport')) ?></h1>
            <p><?= esc(lang('DoctorScheduleSettings.impactReportHelp')) ?></p>
        </div>
        <a class="button secondary" href="<?= base_url('settings?tab=hours') ?>">
            <?= esc(lang('DoctorScheduleSettings.backToHours')) ?>
        </a>
    </header>

    <section class="settings-information" role="status">
        <h2><?= esc(lang('DoctorScheduleSettings.pendingPreview')) ?></h2>
        <p><?= esc(lang('DoctorScheduleSettings.previewHelp')) ?></p>
        <p><?= esc(lang('DoctorScheduleSettings.previewExpiryHelp')) ?></p>
    </section>

    <?= view('settings/partials/studio_proposed_schedule', [
        'proposal' => $proposal,
        'target_type' => $target_type,
        'target_label' => $target_label,
        'is_rtl' => $is_rtl,
    ], ['saveData' => false]) ?>
    <?= view('settings/partials/studio_impact_counts', ['report' => $report], ['saveData' => false]) ?>

    <form id="schedule-impact-apply" class="studio-form" method="post" action="<?= base_url('settings/apply-schedule-impact') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="rendered_clinic_id" value="<?= (int) session('active_clinic_id') ?>">
        <?php if ($target_type === 'clinic_hours'): ?>
            <input type="hidden" name="settings_revision" value="<?= esc($settingsRevision ?? '', 'attr') ?>">
        <?php endif ?>
        <input type="hidden" name="proof_token" value="<?= esc($proof_token, 'attr') ?>">
        <input type="hidden" name="target_type" value="<?= esc($target_type, 'attr') ?>">
        <?php if ($target_id !== null): ?>
            <input type="hidden" name="target_id" value="<?= (int) $target_id ?>">
        <?php endif ?>
        <input type="hidden" name="proposed_dto_json" value="<?= esc($proposed_dto_json, 'attr') ?>">

        <?= view('settings/partials/studio_impact_rows', [
            'report' => $report,
            'preview' => true,
        ], ['saveData' => false]) ?>

        <?php if (count($report['affected_appointment_ids']) > 1): ?>
            <button type="button" class="button secondary" data-copy-reason>
                <?= esc(lang('DoctorScheduleSettings.copyReason')) ?>
            </button>
            <span role="status" data-reason-status data-copied="<?= esc(lang('DoctorScheduleSettings.reasonCopied'), 'attr') ?>"></span>
        <?php endif ?>

        <?php foreach ($report['items'] as $item): ?>
            <?php
            $outcome = $item['after_outcome'];
            if (!empty($outcome['compliant'])) {
                continue;
            }
            $id = (int) $item['appointment_id'];
            $reason = ($outcome['code'] ?? '') === 'ROOM_NOT_AVAILABLE'
                ? lang('ClinicRooms.unavailableReason')
                : ($outcome['localized_reason'] ?? $outcome['reason'] ?? '');
            ?>
            <section class="form-section impact-resolution" id="impact-resolution-<?= $id ?>">
                <header>
                    <h2><?= esc(lang('DoctorScheduleSettings.visit')) ?> <bdi dir="ltr">#<?= $id ?></bdi></h2>
                    <p>
                        <bdi dir="ltr"><?= esc($item['appointment_date'] . ' · ' . $item['appointment_time']) ?></bdi>
                        · <bdi><?= esc($item['provider_name'] ?? $item['chair_name'] ?? '') ?></bdi>
                    </p>
                </header>
                <p class="settings-warning"><?= esc($reason) ?></p>
                <input type="hidden" name="dispositions[<?= $id ?>][action]" value="retain">
                <div class="form-field">
                    <label for="impact-reason-<?= $id ?>"><?= esc(lang('DoctorScheduleSettings.retainReason')) ?></label>
                    <textarea id="impact-reason-<?= $id ?>" name="dispositions[<?= $id ?>][reason]"
                              rows="3" minlength="3" maxlength="500" required
                              placeholder="<?= esc(lang('DoctorScheduleSettings.reasonRequired'), 'attr') ?>"></textarea>
                </div>
                <?php if (!empty($item['edit_url'])): ?>
                    <a class="button secondary" href="<?= esc($item['edit_url'], 'attr') ?>" target="_blank" rel="noopener noreferrer">
                        <?= esc(lang('DoctorScheduleSettings.rescheduleLink')) ?>
                    </a>
                <?php endif ?>
            </section>
        <?php endforeach ?>

        <section class="form-section">
            <label class="settings-switch">
                <span><?= esc(lang('DoctorScheduleSettings.acknowledgePrompt')) ?></span>
                <input type="checkbox" name="acknowledged" value="1" required>
            </label>
            <p><?= esc(lang('DoctorScheduleSettings.communicationGate')) ?></p>
            <footer class="settings-save">
                <button type="submit" class="button secondary" name="refresh_preview" value="1"
                        formnovalidate formaction="<?= base_url('settings/preview-schedule-impact') ?>">
                    <?= esc(lang('DoctorScheduleSettings.refreshReport')) ?>
                </button>
                <button type="submit" class="button primary"><?= esc(lang('DoctorScheduleSettings.applyChanges')) ?></button>
            </footer>
        </section>
    </form>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-schedule-impact.js') ?>?v=<?= esc(asset_version('assets/js/studio-schedule-impact.js')) ?>" defer></script>
<?= $this->endSection() ?>
