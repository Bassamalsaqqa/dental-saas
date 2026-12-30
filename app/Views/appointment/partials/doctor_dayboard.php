<?php
if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
} elseif (!is_callable($v4Can ?? null)) {
    $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action);
}
$bookingContext = $booking_context ?? null;
if ($bookingContext === null && class_exists(\App\Services\ProviderDirectoryService::class)) {
    $activeClinicId = function_exists('session') ? (int) (session('active_clinic_id') ?? 0) : 0;
    $bookingContext = \App\Services\ProviderDirectoryService::bookingContextForView($activeClinicId);
}

$modeUnavailable = !empty($bookingContext['unavailable']);
$schemaReady = !$modeUnavailable && (!isset($bookingContext['schema_ready']) || !empty($bookingContext['schema_ready']));
if (!$schemaReady) {
    ?>
    <section class="form-notice form-notice--error doctor-schema-notice"><h2><?= esc(lang('DoctorScheduling.schemaNotReadyTitle')) ?></h2><p><?= esc(lang('DoctorScheduling.schemaNotReady')) ?></p></section>
    <?php
    return;
}

$providers = is_array($bookingContext['providers'] ?? null) ? $bookingContext['providers'] : ($clinic_providers ?? ($providers ?? []));
$chosenDay = (string) ($selected_date ?? date('Y-m-d'));

$activeDoctors = [];
foreach ($providers as $provider) {
    $uid = (int) ($provider['user_id'] ?? $provider['id'] ?? 0);
    if ($uid <= 0) {
        continue;
    }
    $pName = (string) ($provider['name'] ?? trim(($provider['first_name'] ?? '') . ' ' . ($provider['last_name'] ?? '')));
    $activeDoctors[$uid] = [
        'user_id' => $uid,
        'name' => $pName,
        'appointments' => [],
    ];
}

$legacyAppointments = [];
foreach (($appointments ?? []) as $appointment) {
    $appDate = (string) ($appointment['appointment_date'] ?? '');
    if ($appDate !== '' && $appDate !== $chosenDay) {
        continue;
    }

    $providerUserId = !empty($appointment['provider_user_id']) ? (int) $appointment['provider_user_id'] : null;
    if ($providerUserId !== null && isset($activeDoctors[$providerUserId])) {
        $activeDoctors[$providerUserId]['appointments'][] = $appointment;
    } else {
        $legacyAppointments[] = $appointment;
    }
}

foreach ($activeDoctors as &$docCol) {
    usort($docCol['appointments'], static function ($a, $b) {
        return strcmp((string) ($a['appointment_time'] ?? ''), (string) ($b['appointment_time'] ?? ''));
    });
}
unset($docCol);

usort($legacyAppointments, static function ($a, $b) {
    return strcmp((string) ($a['appointment_time'] ?? ''), (string) ($b['appointment_time'] ?? ''));
});

$statusLabelMap = \App\Libraries\AppointmentLabels::deskStages();

$columns = array_values($activeDoctors);
if ($legacyAppointments) {
    $columns[] = ['user_id'=>null, 'name'=>lang('DoctorScheduling.unassignedLegacyColumn'), 'appointments'=>$legacyAppointments];
}
$canRead = $v4Can('appointments','view');
$canBook = $v4Can('appointments','create');
$canEdit = $v4Can('appointments','edit');
$boardRooms = !empty($allow_room_view) ? ($bookingContext['rooms'] ?? []) : [];
$returnTarget = $calendar_return ?? 'appointment/calendar?date='.$chosenDay;
?>
<section class="doctor-dayboard-container" data-doctor-dayboard="1" data-chosen-day="<?= esc($chosenDay,'attr') ?>">
    <header>
        <h2><span id="dayboard-heading" data-board-heading><?= esc(lang('DoctorScheduling.visitsByDoctor')) ?></span> · <bdi><?= esc(formatDate($chosenDay)) ?></bdi></h2>
        <?php if ($boardRooms): ?>
            <div class="dayboard-switch" role="group" aria-labelledby="dayboard-heading" hidden>
                <button type="button" aria-pressed="true" data-group="doctor" data-heading="<?= esc(lang('DoctorScheduling.visitsByDoctor'), 'attr') ?>"><?= esc(lang('Studio.calendarByDoctor')) ?></button>
                <button type="button" aria-pressed="false" data-group="room" data-heading="<?= esc(lang('DoctorScheduling.visitsByRoom'), 'attr') ?>"><?= esc(lang('DoctorScheduling.byRoom')) ?></button>
            </div>
        <?php endif ?>
    </header>
    <?php if (empty($appointments) && !empty($calendar_filtered)): ?>
        <p class="form-notice"><?= esc(lang('Studio.emptyList')) ?></p>
    <?php endif ?>
    <div class="doctor-dayboard-track">
        <?php foreach ($columns as $doctor): $legacy = $doctor['user_id'] === null; ?>
            <section class="doctor-dayboard-column <?= $legacy ? 'doctor-dayboard-column--legacy' : '' ?>"
                <?= $legacy ? 'data-dayboard-legacy-column="1"' : 'data-provider-user-id="'.(int)$doctor['user_id'].'"' ?>>
                <header>
                    <h3><bdi><?= esc($legacy ? $doctor['name'] : \App\Libraries\ProviderDisplayLabel::forOption($doctor['user_id'],$doctor['name'])) ?></bdi></h3>
                    <p><?= count($doctor['appointments']) ?> <?= esc(lang('UI.menuAppointments')) ?></p>
                    <?php if ($legacy): ?>
                        <p><?= esc(lang('DoctorScheduling.unassignedLegacyDesc')) ?></p>
                    <?php elseif ($canBook): ?>
                        <a class="button secondary" href="<?= esc(base_url('appointment/create?'.http_build_query([
                            'provider_user_id'=>(int)$doctor['user_id'], 'appointment_date'=>$chosenDay, 'return_to'=>$returnTarget,
                        ])), 'attr') ?>"><?= esc(lang('DoctorScheduling.newBooking')) ?></a>
                    <?php endif ?>
                </header>
                <div class="doctor-visits">
                    <?php if (!$doctor['appointments']): ?>
                        <p class="doctor-empty"><?= esc(lang(empty($calendar_filtered) ? 'DoctorScheduling.noAppointmentsForDoctor' : 'Studio.emptyList')) ?></p>
                    <?php endif ?>
                    <?php foreach ($doctor['appointments'] as $visit): ?>
                        <?php
                        $status = (string) ($visit['status'] ?? 'scheduled');
                        $statusClass = isset($statusLabelMap[$status]) ? $status : 'unknown';
                        $path = 'appointment/'.(int)$visit['id'];
                        $roomLabel = \App\Libraries\AppointmentRoomLabel::forAppointment($visit);
                        ?>
                        <article class="doctor-visit" data-room-id="<?= (int) ($visit['room_id'] ?? 0) ?>" data-start="<?= esc($visit['appointment_time'] ?? '', 'attr') ?>">
                            <?php if ($canRead): ?>
                                <a href="<?= esc(workflow_context_url($path,$returnTarget),'attr') ?>">
                            <?php else: ?>
                                <div class="doctor-visit-summary">
                            <?php endif ?>
                            <div>
                                <strong dir="ltr"><?= esc(formatTime($visit['appointment_time'] ?? '')) ?></strong>
                                <span class="calendar-status calendar-status--<?= $statusClass ?>"><?= esc($statusLabelMap[$status] ?? $status) ?></span>
                            </div>
                            <h4><bdi><?= esc(trim(($visit['first_name'] ?? '').' '.($visit['last_name'] ?? ''))) ?></bdi></h4>
                            <p>
                                <bdi dir="ltr"><?= esc($visit['patient_number'] ?? $visit['phone'] ?? '') ?></bdi>
                                <span><?= (int)($visit['duration'] ?? 30) ?> <?= esc(lang('UI.patientMinutes')) ?></span>
                                <?php if ($boardRooms): ?><bdi data-visit-doctor hidden><?= esc($legacy ? $doctor['name'] : \App\Libraries\ProviderDisplayLabel::forOption($doctor['user_id'], $doctor['name'])) ?></bdi><?php endif ?>
                                <?php if ($roomLabel): ?><bdi><?= esc($roomLabel) ?></bdi><?php endif ?>
                            </p>
                            <?php if ($legacy): ?>
                                <p>
                                    <?php if (!empty($visit['provider_user_id'])): ?><bdi dir="ltr">#<?= (int)$visit['provider_user_id'] ?></bdi><?php endif ?>
                                    <?= esc(lang('DoctorScheduling.storedChairSnapshot',[trim((string)($visit['chair_name'] ?? '')) ?: '—'])) ?>
                                </p>
                            <?php endif ?>
                            <?php if ($canRead): ?></a><?php else: ?></div><?php endif ?>
                            <?php if ($legacy && $canEdit): ?>
                                <a class="button secondary" href="<?= esc(workflow_context_url($path.'/edit',$returnTarget),'attr') ?>"><?= esc(lang('DoctorScheduling.reassign')) ?></a>
                            <?php endif ?>
                        </article>
                    <?php endforeach ?>
                </div>
            </section>
        <?php endforeach ?>
    </div>
    <?php if ($boardRooms): $roomNames = array_count_values(array_column($boardRooms, 'name')); ?>
        <div class="doctor-dayboard-track" data-room-track hidden>
            <?php foreach (array_merge($boardRooms, [
                ['id'=>0, 'name'=>lang('DoctorScheduling.noCurrentRoom')],
                ['id'=>'historical', 'name'=>lang('DoctorScheduling.otherRoom')],
            ]) as $room):
                $roomId = (int) $room['id'];
                $roomName = $roomId && ($roomNames[$room['name']] ?? 0) > 1 ? '#'.$roomId.' - '.$room['name'] : $room['name']; ?>
                <section class="doctor-dayboard-column" data-board-room="<?= $room['id'] === 'historical' ? 'historical' : $roomId ?>">
                    <header>
                        <h3><bdi><?= esc($roomName) ?></bdi> · <bdi data-room-count></bdi></h3>
                        <?php if ($canBook && $roomId > 0): ?>
                            <button type="button" class="button secondary" data-booking-create-open hidden>
                                <?= esc(lang('DoctorScheduling.newBooking')) ?>
                            </button>
                        <?php endif ?>
                    </header>
                    <div class="doctor-visits">
                        <p class="doctor-empty"><?= esc(lang('Studio.emptyList')) ?></p>
                    </div>
                </section>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</section>
