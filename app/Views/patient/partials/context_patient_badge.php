<?php
$contextPatient = $context_patient ?? $selected_patient ?? null;
if (empty($contextPatient['id'])) return;
$contextName = trim(($contextPatient['first_name'] ?? '') . ' ' . ($contextPatient['last_name'] ?? ''));
$contextNumber = (string) ($contextPatient['patient_id'] ?? ('#' . (int) $contextPatient['id']));
$contextPhone = trim((string) ($contextPatient['phone'] ?? ''));
?>
<dl class="context-patient-badge">
    <div>
        <dt><?= esc(lang('UI.currentPatient')) ?></dt>
        <dd class="context-patient-badge__identity">
            <bdi><?= esc($contextName !== '' ? $contextName : lang('UI.patientUnknown')) ?></bdi>
            <bdi class="context-patient-badge__number" dir="ltr"><?= esc($contextNumber) ?></bdi>
        </dd>
    </div>
    <?php if ($contextPhone !== ''): ?>
        <div>
            <dt><?= esc(lang('Studio.phone')) ?></dt>
            <dd><bdi dir="ltr"><?= esc($contextPhone) ?></bdi></dd>
        </div>
    <?php endif ?>
</dl>
