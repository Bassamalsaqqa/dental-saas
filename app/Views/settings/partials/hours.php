<?php
$settingsEdit = $settingsEdit && ($scheduleEditAllowed ?? (!session('global_mode') && !session('is_impersonating') && !session('impersonated_clinic_id')));
$roomView = [
    'room_settings' => $room_settings ?? ['ready' => false, 'rooms' => []],
    'settingsEdit' => $settingsEdit,
    'renderedClinicId' => $renderedClinicId ?? session('active_clinic_id'),
    'roomResume' => $roomResume ?? null,
    'roomRecovery' => $settingsRecovery ?? [],
];
if ($roomView['roomResume'] !== null && $settingsEdit) {
    echo view('settings/partials/rooms', $roomView);
    return;
}
$hasRoom = !empty($room_settings['ready']) && array_filter($room_settings['rooms'] ?? [],
    static fn(array $room): bool => (int) $room['is_active'] === 1);
$hasDoctor = !empty($provider_settings['has_bookable_doctors']);
$appointmentDurationOptions = [30, 45, 60, 90, 120, 180];
$hoursDraft = $settingsRecovery['draft'] ?? [];
$hoursValue = static fn(string $key, string $default): string => (string) ($hoursDraft[$key] ?? $settings[$key] ?? $default);
$selectedAppointmentDuration = (int) $hoursValue('appointment_duration', '30');
if (!in_array($selectedAppointmentDuration, $appointmentDurationOptions, true) && $selectedAppointmentDuration > 0) {
    $appointmentDurationOptions[] = $selectedAppointmentDuration;
    sort($appointmentDurationOptions, SORT_NUMERIC);
}
$workingDays = $hoursDraft['working_days'] ?? ($settings['working_days'] ?? ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
$workingDays = is_array($workingDays) ? $workingDays : [];
$dayKeys = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
$dayLabels = [
    'monday' => lang('UI.settingsDayMonday'),
    'tuesday' => lang('UI.settingsDayTuesday'),
    'wednesday' => lang('UI.settingsDayWednesday'),
    'thursday' => lang('UI.settingsDayThursday'),
    'friday' => lang('UI.settingsDayFriday'),
    'saturday' => lang('UI.settingsDaySaturday'),
    'sunday' => lang('UI.settingsDaySunday'),
];
?>
<section class="form-section"><header class="settings-panel-heading"><div><h2><?= esc(lang('DoctorScheduleSettings.pageTitle')) ?></h2><p><?= esc(lang('DoctorScheduleSettings.workflowHelp')) ?></p></div><nav class="schedule-shortcuts">
    <?php if ($settingsEdit && !empty($canAddDoctor)): ?><a class="button secondary" href="<?= base_url('users/create?from=hours') ?>"><?= esc(lang('DoctorScheduleSettings.addDoctor')) ?></a><?php endif ?>
    <?php if ($settingsEdit && !empty($room_settings['ready'])): ?><a class="button secondary" href="#setting-room-name-new"><?= esc(lang('ClinicRooms.create')) ?></a><?php endif ?>
    <?php if ($hasRoom && $hasDoctor && !empty($canBook)): ?>
        <a class="button primary" href="<?= base_url('appointment/create') ?>"><?= esc(lang('Studio.book')) ?></a>
    <?php endif ?>
    <a class="button secondary" href="<?= base_url('settings/schedule-impact-recheck') ?>"><?= esc(lang('DoctorScheduleSettings.currentSchedule')) ?></a>
</nav></header><form method="post" action="<?= base_url('settings/save-schedule') ?>" data-settings-form<?= $hoursDraft ? ' data-recovered' : '' ?>><?= csrf_field() ?><input type="hidden" name="rendered_clinic_id" value="<?= (int) ($renderedClinicId ?? session('active_clinic_id')) ?>"><input type="hidden" name="target_type" value="clinic_hours">
<input type="hidden" name="settings_revision" value="<?= esc($settingsRevision ?? '', 'attr') ?>">
<?php if (empty($provider_settings['schema_ready'])): ?>
    <p class="settings-warning"><?= esc(lang('DoctorScheduleSettings.schemaMissing')) ?></p>
<?php elseif (!$hasDoctor): ?>
    <p class="settings-warning"><?= esc(lang('DoctorScheduleSettings.doctorsMissing')) ?>
    </p>
<?php endif ?>
<?php if (!$hasRoom): ?>
    <p class="settings-warning"><?= esc(lang(empty($room_settings['ready']) ? 'ClinicRooms.schemaMissing' : 'DoctorScheduleSettings.roomsMissing')) ?>
        <a href="#treatment-rooms"><?= esc(lang('ClinicRooms.title')) ?></a>
    </p>
<?php endif ?>
<div class="settings-hours-fields"><?php foreach(['working_hours_start'=>['UI.settingsHoursStartTime','09:00'],'working_hours_end'=>['UI.settingsHoursEndTime','17:00']] as $name=>[$label,$default]): ?><div class="form-field"><label for="setting-<?= $name ?>"><?= esc(lang($label)) ?></label><input type="time" <?= $settingsEdit ? '' : 'disabled' ?> name="<?= $name ?>" id="setting-<?= $name ?>" dir="ltr" value="<?= esc($hoursValue($name, $default),'attr') ?>" required></div><?php endforeach; ?><div class="form-field"><label for="setting-appointment_duration"><?= esc(lang('UI.settingsHoursAppointmentDuration')) ?></label><select name="appointment_duration" <?= $settingsEdit ? '' : 'disabled' ?> id="setting-appointment_duration" required><?php foreach($appointmentDurationOptions as $duration): ?><option value="<?= $duration ?>" <?= $selectedAppointmentDuration===$duration?'selected':'' ?>><?= $duration ?> <?= esc(lang('Studio.minutes')) ?></option><?php endforeach; ?></select></div></div>
<fieldset class="settings-days"><legend><?= esc(lang('UI.settingsHoursWorkingDays')) ?></legend><?php foreach($dayKeys as $day): ?><label><input type="checkbox" name="working_days[]" <?= $settingsEdit ? '' : 'disabled' ?> value="<?= $day ?>" <?= in_array($day,$workingDays,true)?'checked':'' ?>><span><?= esc($dayLabels[$day]) ?></span></label><?php endforeach; ?></fieldset>
<footer class="settings-save"><button type="submit" class="button primary" <?= $settingsEdit?'':'disabled' ?>><?= esc(lang('DoctorScheduleSettings.saveHours')) ?></button></footer></form></section>

<section class="form-section" id="clinic-doctors">
    <h2><?= esc(lang('DoctorScheduleSettings.roster')) ?> (<?= count($provider_settings['members'] ?? []) ?>)</h2>
    <div class="schedule-shortcuts">
        <?php foreach ($provider_settings['members'] ?? [] as $doctor): ?>
            <?php if (!empty($canViewDoctor)): ?>
                <a class="button secondary" href="<?= site_url('users/' . (int) $doctor['user_id']) ?>"><?= esc($doctor['name']) ?></a>
            <?php else: ?><span><?= esc($doctor['name']) ?></span><?php endif ?>
        <?php endforeach ?>
    </div>
    <?php if ($settingsEdit && $hasDoctor && $hasRoom):
        $activeRooms = array_filter($room_settings['rooms'], static fn($room) => (int)$room['is_active'] === 1);
        $preferences = $settings['doctor_room_preferences'] ?? [];
        $clinicId = (int)$roomView['renderedClinicId'];
    ?>
    <details>
        <summary class="button secondary"><?= esc(lang('ClinicRooms.preference')) ?></summary>
        <p class="form-help"><?= esc(lang('ClinicRooms.preferenceHelp')) ?></p>
        <?php foreach ($provider_settings['members'] as $doctor):
            $id = (int)$doctor['user_id'];
            $revision = \App\Libraries\ClinicSettingsReview::roomPreference($clinicId, $id, (array)$preferences, $activeRooms);
        ?>
            <form method="post" action="<?= base_url('settings/rooms') ?>" data-settings-form>
                <?= csrf_field() ?>
                <input type="hidden" name="rendered_clinic_id" value="<?= $clinicId ?>">
                <input type="hidden" name="settings_revision" value="<?= esc($revision, 'attr') ?>">
                <input type="hidden" name="room_action" value="preference">
                <input type="hidden" name="doctor_id" value="<?= $id ?>">
                <div class="form-field">
                    <label for="doctor-room-<?= $id ?>"><bdi><?= esc($doctor['name']) ?> · #<?= $id ?></bdi></label>
                    <select name="room_id" id="doctor-room-<?= $id ?>">
                        <option value=""><?= esc(lang('ClinicRooms.noPreference')) ?></option>
                        <?php foreach ($activeRooms as $room): ?>
                            <option value="<?= (int)$room['id'] ?>" <?= ($preferences[$id] ?? null) === (int)$room['id'] ? 'selected' : '' ?>><?= esc($room['name']) ?> · #<?= (int)$room['id'] ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
                <button type="submit" class="button secondary"><?= esc(lang('ClinicRooms.savePreference')) ?></button>
            </form>
        <?php endforeach ?>
    </details>
    <?php endif ?>
</section>
<?= view('settings/partials/rooms', $roomView) ?>
