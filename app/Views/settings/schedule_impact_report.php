<?php
helper('asset');
$retained_exceptions = $retained_exceptions ?? [];
$unresolvedIds = array_diff($report['affected_appointment_ids'], array_keys($retained_exceptions));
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
            <h1><?= esc(lang('DoctorScheduleSettings.recheckReport')) ?></h1>
            <p><?= esc(lang('DoctorScheduleSettings.currentReportHelp')) ?></p>
        </div>
        <a class="button secondary" href="<?= base_url('settings?tab=hours') ?>">
            <?= esc(lang('DoctorScheduleSettings.backToHours')) ?>
        </a>
    </header>

    <?php if ($unresolvedIds): ?>
        <p class="settings-warning" data-unresolved-impact>
            <?= esc(lang('DoctorScheduleSettings.unresolvedVisit')) ?> · <?= count($unresolvedIds) ?>
        </p>
    <?php endif ?>

    <section class="form-section">
        <header><h2><?= esc(lang('DoctorScheduleSettings.lastAuditTitle')) ?></h2></header>
        <?php if (!empty($latest_audit)): ?>
            <?php
            $auditLabel = match ($latest_audit['target_type'] ?? '') {
                'room_retirement' => 'ClinicRooms.retirement',
                'provider_profile' => 'DoctorScheduleSettings.doctorAvailability',
                default => 'DoctorScheduleSettings.clinicHours',
            };
            $auditTargetId = !empty($latest_audit['target_id']) ? '#' . (int) $latest_audit['target_id'] : '';
            $auditFields = [
                'applied_at' => 'DoctorScheduleSettings.date',
                'actor_user_id' => 'DoctorScheduleSettings.actor',
                'affected_count' => 'DoctorScheduleSettings.affectedVisits',
                'state_digest' => 'DoctorScheduleSettings.auditReference',
            ];
            ?>
            <dl class="settings-summary">
                <?php foreach ($auditFields as $key => $label): ?>
                    <div>
                        <dt><?= esc(lang($label)) ?></dt>
                        <dd dir="ltr"><?= esc($latest_audit[$key] ?? '—') ?></dd>
                    </div>
                <?php endforeach ?>
                <div>
                    <dt><?= esc(lang('DoctorScheduleSettings.changedSetting')) ?></dt>
                    <dd><?= esc(lang($auditLabel)) ?> <bdi dir="ltr"><?= esc($auditTargetId) ?></bdi></dd>
                </div>
            </dl>
        <?php else: ?>
            <p><?= esc(lang('DoctorScheduleSettings.auditUnavailable')) ?></p>
        <?php endif ?>
    </section>

    <?= view('settings/partials/studio_impact_counts', ['report' => $report], ['saveData' => false]) ?>
    <?= view('settings/partials/studio_impact_rows', [
        'report' => $report,
        'preview' => false,
        'retained_exceptions' => $retained_exceptions,
    ], ['saveData' => false]) ?>

    <?php foreach ($report['items'] as $item): ?>
        <?php
        $id = (int) $item['appointment_id'];
        if (!empty($item['after_outcome']['compliant']) || !isset($retained_exceptions[$id])) {
            continue;
        }
        ?>
        <section class="form-section" id="impact-retained-<?= $id ?>">
            <header>
                <h2><?= esc(lang('DoctorScheduleSettings.retainException')) ?> · <bdi dir="ltr">#<?= $id ?></bdi></h2>
            </header>
            <p class="care-preserve-lines"><?= esc($retained_exceptions[$id]['reason']) ?></p>
            <?php if (!empty($item['edit_url'])): ?>
                <a class="button secondary" href="<?= esc($item['edit_url'], 'attr') ?>" target="_blank" rel="noopener noreferrer">
                    <?= esc(lang('DoctorScheduleSettings.rescheduleLink')) ?>
                </a>
            <?php endif ?>
        </section>
    <?php endforeach ?>

    <?php if (has_permission('settings', 'edit')): ?>
        <form method="post" action="<?= base_url('settings/preview-schedule-impact') ?>" class="form-section">
            <?= csrf_field() ?>
            <input type="hidden" name="rendered_clinic_id" value="<?= (int) session('active_clinic_id') ?>">
            <input type="hidden" name="target_type" value="clinic_hours">
            <input type="hidden" name="settings_revision" value="<?= esc($settingsRevision ?? '', 'attr') ?>">
            <input type="hidden" name="refresh_preview" value="1">
            <input type="hidden" name="proposed_dto_json" value="<?= esc(json_encode($current_dto, JSON_THROW_ON_ERROR), 'attr') ?>">
            <button class="button primary" type="submit"><?= esc(lang('DoctorScheduleSettings.reviewCurrent')) ?></button>
        </form>
    <?php endif ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-schedule-impact.js') ?>?v=<?= esc(asset_version('assets/js/studio-schedule-impact.js')) ?>" defer></script>
<?= $this->endSection() ?>
