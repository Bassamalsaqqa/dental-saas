<section class="form-section" data-proposed-settings><header><h2><?= esc(lang('DoctorScheduleSettings.proposedSettings')) ?></h2></header><dl class="settings-summary">
        <?php if ($target_type === 'clinic_hours'): ?>
            <div><dt><?= esc(lang('DoctorScheduleSettings.clinicHours')) ?></dt><dd dir="ltr"><?= esc($proposal['working_hours_start']) ?> – <?= esc($proposal['working_hours_end']) ?></dd></div>
            <div><dt><?= esc(lang('UI.settingsHoursWorkingDays')) ?></dt><dd><?= $proposal['working_days'] ? esc(implode(!empty($is_rtl) ? '، ' : ', ', array_map(static fn ($day) => lang('DoctorScheduleSettings.' . $day), $proposal['working_days']))) : esc(lang('DoctorScheduleSettings.noWorkingDays')) ?></dd></div>
            <div><dt><?= esc(lang('UI.settingsHoursAppointmentDuration')) ?></dt><dd><?= esc($proposal['appointment_duration']) ?> <?= esc(lang('DoctorScheduleSettings.minutes')) ?></dd></div>
        <?php elseif ($target_type === 'room_retirement'): ?>
            <div><dt><?= esc(lang('ClinicRooms.retire')) ?></dt><dd><?= esc($target_label) ?> · #<?= (int) $proposal['room_id'] ?></dd></div>
        <?php endif ?>
    </dl>
</section>
