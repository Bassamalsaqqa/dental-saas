<?php $selectedMode = (string) old('scheduling_mode', $settings['scheduling_mode'] ?? (in_array((string) ($settings['dynamic_doctor_scheduling_enabled'] ?? '0'), ['1','true'], true) ? 'advanced' : 'legacy'));
$dynamicScheduling=$selectedMode !== 'legacy';
                                    $appointmentDurationOptions = [30, 45, 60, 90, 120, 180];
                                    $selectedAppointmentDuration = (int) old('appointment_duration', $settings['appointment_duration'] ?? 30);
                                    if (!in_array($selectedAppointmentDuration, $appointmentDurationOptions, true) && $selectedAppointmentDuration > 0) {
                                        $appointmentDurationOptions[] = $selectedAppointmentDuration;
                                        sort($appointmentDurationOptions, SORT_NUMERIC);
                                    }
                                    $maxChairCount = max(1, (int) ($max_booking_chair_count ?? 3));
                                    $selectedChairCount = min($maxChairCount, max(1, (int) old('booking_chair_count', $settings['booking_chair_count'] ?? 1)));
                                    $chairNames = old('booking_chair_names');
                                    if (!is_array($chairNames)) {
                                        $chairNames = $settings['booking_chair_names'] ?? [];
                                    }
                                    if (!is_array($chairNames)) {
                                        $chairNames = [];
                                    }
                                    $workingDays = old('working_days') ?? ($settings['working_days'] ?? ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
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
    <?php if (has_permission('users','create')): ?><a class="button secondary" href="<?= base_url('users/create') ?>"><?= esc(lang('DoctorScheduleSettings.addDoctor')) ?></a><?php endif ?>
    <?php if ($settingsEdit && !empty($room_settings['ready'])): ?><a class="button secondary" href="#setting-room-name-new"><?= esc(lang('ClinicRooms.create')) ?></a><?php endif ?>
    <a class="button secondary" href="#providerScheduleHeading"><?= esc(lang('DoctorScheduleSettings.providers')) ?></a>
    <a class="button secondary" href="<?= base_url('settings/schedule-impact-recheck') ?>"><?= esc(lang('DoctorScheduleSettings.currentSchedule')) ?></a>
</nav></header><form method="post" action="<?= base_url('settings/save-schedule') ?>" data-settings-form><?= csrf_field() ?><input type="hidden" name="target_type" value="clinic_hours"><details class="settings-provider" <?= old('scheduling_mode') ? 'open' : '' ?>><summary><?= esc(lang('DoctorScheduleSettings.bookingMode')) ?>: <?= esc(lang('DoctorScheduleSettings.'.(['legacy'=>'manualMode','clinic_only'=>'clinicOnlyMode','advanced'=>'advancedMode'][$selectedMode] ?? 'manualMode'))) ?></summary><div class="form-field"><label for="schedulingMode"><?= esc(lang('DoctorScheduleSettings.bookingMode')) ?></label><select id="schedulingMode" name="scheduling_mode" <?= $settingsEdit?'':'disabled' ?>><?php foreach (['legacy'=>'manualMode','clinic_only'=>'clinicOnlyMode','advanced'=>'advancedMode'] as $mode=>$label): ?><option value="<?= $mode ?>" <?= $selectedMode===$mode?'selected':'' ?>><?= esc(lang('DoctorScheduleSettings.'.$label)) ?></option><?php endforeach; ?></select><p><?= esc(lang('DoctorScheduleSettings.clinicOnlyHelp')) ?></p></div></details>
<?php if(!$dynamicScheduling): ?><p class="settings-information"><?= esc(lang('DoctorScheduleSettings.modeOffHelp')) ?></p><?php endif; ?><?php if($dynamicScheduling && empty($provider_settings['schema_ready'])): ?><p class="settings-warning"><?= esc(lang('DoctorScheduleSettings.schemaMissing')) ?></p><?php endif; ?>
<?php if ($selectedMode === 'clinic_only'): ?>
<?php if (empty($room_settings['ready'])): ?><p class="settings-warning"><?= esc(lang('ClinicRooms.schemaMissing')) ?></p><?php elseif (!array_filter($room_settings['rooms'] ?? [], static fn(array $room): bool => (int) $room['is_active'] === 1)): ?><p class="settings-warning"><?= esc(lang('DoctorScheduleSettings.roomsMissing')) ?> <a href="#treatment-rooms"><?= esc(lang('ClinicRooms.title')) ?></a></p><?php endif ?>
<?php if (!empty($provider_settings['schema_ready']) && empty($provider_settings['has_bookable_doctors'])): ?><p class="settings-warning"><?= esc(lang('DoctorScheduleSettings.doctorsMissing')) ?><?php if (has_permission('users','view')): ?> <a href="<?= base_url('users') ?>"><?= esc(lang('DoctorScheduleSettings.staffLink')) ?></a><?php endif ?></p><?php endif ?>
<?php endif; ?>
<div class="settings-hours-fields"><?php foreach(['working_hours_start'=>['UI.settingsHoursStartTime','09:00'],'working_hours_end'=>['UI.settingsHoursEndTime','17:00']] as $name=>[$label,$default]): ?><div class="form-field"><label for="setting-<?= $name ?>"><?= esc(lang($label)) ?></label><input type="time" name="<?= $name ?>" id="setting-<?= $name ?>" dir="ltr" value="<?= esc(old($name,$settings[$name]??$default),'attr') ?>" required></div><?php endforeach; ?><div class="form-field"><label for="setting-appointment_duration"><?= esc(lang('UI.settingsHoursAppointmentDuration')) ?></label><select name="appointment_duration" id="setting-appointment_duration" required><?php foreach($appointmentDurationOptions as $duration): ?><option value="<?= $duration ?>" <?= $selectedAppointmentDuration===$duration?'selected':'' ?>><?= $duration ?> <?= esc(lang('Studio.minutes')) ?></option><?php endforeach; ?></select></div></div>
<fieldset class="settings-days"><legend><?= esc(lang('UI.settingsHoursWorkingDays')) ?></legend><?php foreach($dayKeys as $day): ?><label><input type="checkbox" name="working_days[]" value="<?= $day ?>" <?= in_array($day,$workingDays,true)?'checked':'' ?>><span><?= esc($dayLabels[$day]) ?></span></label><?php endforeach; ?></fieldset>
<fieldset data-legacy-scheduling class="settings-resources" <?= $dynamicScheduling?'disabled hidden':'' ?>><legend><?= esc(lang('UI.settingsHoursChairNames')) ?></legend><p class="settings-information"><?= esc(lang('DoctorScheduleSettings.legacyHelp')) ?></p><div class="form-field settings-resource-count"><label for="bookingChairCount"><?= esc(lang('UI.settingsHoursBookingChairCount')) ?></label><input type="number" id="bookingChairCount" name="booking_chair_count" min="1" max="<?= $maxChairCount ?>" value="<?= $selectedChairCount ?>" required></div><div class="settings-resource-names" data-chair-names-section="1"><?php for($i=0;$i<$maxChairCount;$i++):$chairIndex=$i+1;$chairValue=trim((string)($chairNames[$i]??('Doctor '.$chairIndex))); ?><div data-chair-name-row="<?= $chairIndex ?>" class="form-field" <?= $chairIndex>$selectedChairCount?'hidden':'' ?>><label for="setting-chair-<?= $chairIndex ?>"><?= esc(lang('UI.settingsHoursChairNameLabel',['number'=>$chairIndex])) ?></label><input name="booking_chair_names[]" id="setting-chair-<?= $chairIndex ?>" value="<?= esc($chairValue,'attr') ?>" maxlength="100"></div><?php endfor; ?></div></fieldset><footer class="settings-save"><button type="submit" class="button primary" <?= $settingsEdit?'':'disabled' ?>><?= esc(lang('DoctorScheduleSettings.saveHours')) ?></button></footer></form></section>
<?php if ($selectedMode === 'clinic_only'): ?>
    <p class="settings-information"><?= esc(lang('DoctorScheduleSettings.advancedIgnored')) ?></p>
<?php endif ?>
<?= view('settings/partials/provider_schedules', [
    'provider_settings' => $provider_settings ?? ['schema_ready' => false, 'members' => []],
    'settingsEdit' => $settingsEdit ?? false,
    'clinicOnly' => $selectedMode === 'clinic_only',
]) ?>

<?= view('settings/partials/rooms', ['room_settings' => $room_settings ?? ['ready' => false, 'rooms' => []], 'settingsEdit' => $settingsEdit]) ?>
