<?php
// Required: $visit, $stageLabels, $returnContext. No state inference or mutation.
$doctorId = (int) ($visit['provider_user_id'] ?? 0);
$storedName = trim((string) ($visit['chair_name'] ?? ''));
$doctorLabel = $doctorId > 0
    ? \App\Libraries\ProviderDisplayLabel::forOption($doctorId, $storedName)
    : \App\Libraries\ProviderDisplayLabel::forUnassignedOption($storedName);
$roomLabel = \App\Libraries\AppointmentRoomLabel::forAppointment($visit);
?>
<a class="visit-card" href="<?= esc(workflow_context_url('appointment/' . (int) $visit['id'], $returnContext), 'attr') ?>">
    <div class="visit-card-top">
        <strong dir="ltr"><?= esc(formatTime($visit['appointment_time'])) ?></strong>
        <?php if (isset($visit['duration'])): ?>
            <span><?= (int) $visit['duration'] ?> <?= esc(lang('Studio.minutes')) ?></span>
        <?php endif ?>
    </div>
    <h3><bdi><?= esc(trim(($visit['first_name'] ?? '') . ' ' . ($visit['last_name'] ?? ''))) ?></bdi></h3>
    <p><?= esc(lang('Studio.type_' . $visit['appointment_type'])) ?></p>
    <div class="visit-card-foot">
        <span><?= esc($stageLabels[$visit['status']] ?? $visit['status']) ?></span>
        <small><bdi><?= esc($doctorLabel) ?></bdi></small>
        <?php if ($roomLabel !== ''): ?>
            <small><?= esc(lang('ClinicRooms.required')) ?>: <bdi><?= esc($roomLabel) ?></bdi></small>
        <?php endif ?>
    </div>
</a>
