<?php
// This is a current, read-only patient summary. Nothing here is submitted with the encounter.
if (!class_exists(\App\Services\PatientMedicalAlerts::class)) return;
$alertReader = new \App\Services\PatientMedicalAlerts();
$alertId = \App\Services\ClinicSchedulingSettings::positiveInt($alertPatientId, PHP_INT_MAX);
$summary = $alertReader->forView($alertId);
if (!$summary) return;
$profile = $summary['patient'];
$alertPicker = !empty($alertPicker);
$alertYes = lang('UI.patientYes');
$uncertain = lang('Studio.medicalAssessmentUnconfirmed');
$unavailable = lang('Studio.clinicalAlertsUnavailable');
?>
<aside class="clinical-summary" data-clinical-alerts="<?= $alertId ?: '' ?>" aria-live="polite"
    <?php if (!$alertId): ?>hidden<?php endif ?>
    <?php if ($alertPicker): ?>
    data-patient-url="<?= esc(base_url('patient'), 'attr') ?>" data-yes="<?= esc($alertYes, 'attr') ?>"
    data-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>" data-unavailable="<?= esc($unavailable, 'attr') ?>"
    data-unconfirmed="<?= esc($uncertain, 'attr') ?>"
    <?php endif ?>>
    <strong><?= esc(lang('UI.patientCurrentMedicalAlerts')) ?></strong>
    <span data-assessment><?= esc(!$profile ? $unavailable : ($profile['alerts'] ? '' : $uncertain)) ?></span>
    <ul><?php foreach ($profile['alerts'] ?? [] as $currentAlert): ?>
        <li><strong><?= esc($currentAlert['label'] . ' · ' . $alertYes) ?></strong><?php if ($currentAlert['details'] !== ''): ?> <bdi><?= esc($currentAlert['details']) ?></bdi><?php endif ?></li>
    <?php endforeach ?></ul>
    <?php foreach (['allergies' => 'UI.patientLegacyAllergies', 'medical_history' => 'UI.patientLegacyMedicalHistory'] as $key => $label): ?>
        <div data-earlier="<?= $key ?>" <?= ($profile[$key] ?? '') === '' ? 'hidden' : '' ?>>
            <strong><?= esc(lang($label)) ?></strong> <bdi><?= esc($profile[$key] ?? '') ?></bdi>
        </div>
    <?php endforeach ?>
    <?php if (!$alertPicker && $profile && trim((string) ($earlierExam ?? '')) !== ''): ?>
        <div><strong><?= esc(lang('Examination.earlier_medical_history')) ?></strong> <bdi><?= esc($earlierExam) ?></bdi></div>
    <?php endif ?>
    <?php if ($alertPicker): ?><button type="button" class="button secondary" data-alert-retry <?= $profile ? 'hidden' : '' ?>><?= esc(lang('Studio.retry')) ?></button><?php endif ?>
</aside>
<?php if ($alertPicker): ?>
<script src="<?= base_url('assets/js/studio-clinical-alerts.js') ?>?v=<?= esc(asset_version('assets/js/studio-clinical-alerts.js')) ?>" defer></script>
<?php endif ?>
