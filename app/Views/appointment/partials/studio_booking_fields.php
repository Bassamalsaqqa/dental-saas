<?php
if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
} elseif (!is_callable($v4Can ?? null)) {
    $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action);
}
$editing=!empty($editing);$appointment=$appointment??[];
$bookingContext = $booking_context ?? null;
if ($bookingContext === null && class_exists(\App\Services\ProviderDirectoryService::class)) {
    $activeClinicId = function_exists('session') ? (int) (session('active_clinic_id') ?? 0) : 0;
    $bookingContext = \App\Services\ProviderDirectoryService::bookingContextForView($activeClinicId);
}
$modeUnavailable = !empty($bookingContext['unavailable']);
$schemaReady = !$modeUnavailable && (!isset($bookingContext['schema_ready']) || !empty($bookingContext['schema_ready']));
$providers = is_array($bookingContext['providers'] ?? null) ? $bookingContext['providers'] : ($clinic_providers ?? ($providers ?? []));
$rooms = is_array($bookingContext['rooms'] ?? null) ? $bookingContext['rooms'] : [];
$normalizeValidTime = static function ($value): string {
    $raw = trim((string) $value);
    if (preg_match('/^((?:[01][0-9]|2[0-3]):[0-5][0-9])(?::00)?$/D', $raw, $matches) === 1) {
        return $matches[1];
    }
    return '';
};
$bookingErrors = is_array($errors ?? null) ? $errors : [];
$hasError = static fn(string $field): bool => isset($bookingErrors[$field]) && is_string($bookingErrors[$field]) && $bookingErrors[$field] !== '';
$currentProviderUserId=!empty($appointment['provider_user_id'])?(int)$appointment['provider_user_id']:null;
$storedChairName=trim((string)($appointment['chair_name']??''));$isCurrentProviderActive=false;
foreach($providers as $provider){if((int)($provider['user_id']??$provider['id']??0)===$currentProviderUserId){$isCurrentProviderActive=true;break;}}
$isLegacyOrInactive=$editing&&($currentProviderUserId===null||!$isCurrentProviderActive);
$resumed = !$editing && !empty($resumed_booking);
$bookingValue = static fn(string $key, $default = null) => $editing ? ($edit_retry['draft'][$key] ?? $default) : $default;
$rawSelectedProvider=$bookingValue('provider_user_id',$editing?($currentProviderUserId??''):($provider_id_prefill??''));
$selectedProviderId=($rawSelectedProvider!==''&&is_numeric($rawSelectedProvider))?(int)$rawSelectedProvider:'';

$queueReady = !empty($bookingContext['queue_ready']);
$currentRoomId = (string) ($appointment['room_id'] ?? '');
$selectedRoomId = $bookingValue('room_id', $editing ? $currentRoomId : ($room_id_prefill ?? ''));
$selectedRoomId = is_scalar($selectedRoomId) ? (string) $selectedRoomId : '';
$roomIds = array_map(static fn($room) => (string) $room['id'], $rooms);
$isCurrentRoomActive = in_array($currentRoomId, $roomIds, true);
if (!$editing && $selectedRoomId !== '' && !in_array($selectedRoomId, $roomIds, true)) {
    $selectedRoomId = '';
}
$defaultDuration = $appointment['duration'] ?? $duration_prefill ?? (int) getAppointmentDuration();
$selectedDuration = (int) $bookingValue('duration', $defaultDuration);
$selectedPatient=$selected_patient??null;if($editing&&!$selectedPatient&&isset($appointment['patient_id']))$selectedPatient=['id'=>$appointment['patient_id'],'first_name'=>$appointment['first_name']??'','last_name'=>$appointment['last_name']??'','phone'=>$appointment['phone']??''];
$patientId=(string)$bookingValue('patient_id',$selectedPatient['id']??'');$type=(string)$bookingValue('appointment_type',$appointment['appointment_type']??$appointment_type_prefill??'');
$slotEditContext=($editing&&is_string($slot_edit_context??null)&&preg_match('/^[a-f0-9]{64}$/D',$slot_edit_context)===1)?$slot_edit_context:null;
$hasReschedulabilityFlag=isset($is_reschedulable);
$isReschedulable=$editing&&($hasReschedulabilityFlag?(bool)$is_reschedulable:($slotEditContext!==null));
$notesOnlyLocked=$editing&&$hasReschedulabilityFlag&&!$isReschedulable;
$searchDoctors = $schemaReady && !$notesOnlyLocked && count($providers) > 1;
$originalTime=$normalizeValidTime($appointment['appointment_time']??'');
$selectedTime=$normalizeValidTime($bookingValue('appointment_time',$appointment['appointment_time']??($requested_time??'')));
$rawClinicalProcedureId = $bookingValue('clinical_procedure_id', $clinical_procedure_id ?? null);
$clinicalProcedureId = (is_scalar($rawClinicalProcedureId) && preg_match('/^[1-9]\d*$/', trim((string) $rawClinicalProcedureId)) === 1)
    ? (int) trim((string) $rawClinicalProcedureId)
    : null;
$requiresUpcoming = !$editing && ($clinicalProcedureId !== null || !empty($rebook_source));
$clinicToday=is_string($clinic_today??null)&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$clinic_today)===1?$clinic_today:null;
if($clinicToday===null){
    $clinicToday=date('Y-m-d');
    if(function_exists('session')&&class_exists(\App\Services\ClinicSchedulingSettings::class)&&class_exists(\App\Services\ClinicTemporalPolicyService::class)){
        $todayClinicId=(int)(session('active_clinic_id')??0);
        if($todayClinicId>0){
            try{
                $clinicToday=\App\Services\ClinicTemporalPolicyService::now((new \App\Services\ClinicSchedulingSettings())->timezone($todayClinicId))->format('Y-m-d');
            }catch(\Throwable){
                $clinicToday=date('Y-m-d');
            }
        }
    }
}
?>
<?php $needsSetup = !$editing && $schemaReady && (!$providers || !$rooms);
if ($needsSetup):
    $message = !$providers && !$rooms ? 'setupFirst' : (!$providers ? 'setupDoctor' : 'setupRoom');
    // Fresh drafts authorize inside issue(). Resumed drafts still need a current permission check.
    $actor = (int) session('user_id');
    $canSetUp = (!$resumed || \App\Libraries\BookingDraft::canResume($actor)) && $v4Can('settings', 'view');
    $canDoctor = !$providers && $canSetUp && $v4Can('users', 'create');
    $canRoom = !$rooms && $canSetUp && $v4Can('settings', 'edit');
    $doctorPath = 'users/create?from=hours';
    $token = $resumed ? $resumed_booking : null;
    if (!$resumed) {
        $draft = [
            'patient_id' => $selectedPatient['id'] ?? null,
            'appointment_date' => $requested_date ?? $clinicToday,
            'appointment_time' => $requested_time ?? null,
            'duration' => $defaultDuration,
            'appointment_type' => $appointment_type_prefill ?? null,
            'provider_user_id' => $provider_id_prefill ?? null,
            'room_id' => $room_id_prefill ?? null,
            'examination_id' => $examination_id ?? null,
            'follow_up_visit' => $follow_up_visit ?? null,
            'follow_up_treatment' => $follow_up_treatment ?? null,
            'clinical_procedure_id' => $clinical_procedure_id ?? null,
            'return_to' => $bookingReturn ?? $return_to ?? null,
            'notes' => $notes_prefill ?? '',
        ];
        if (!empty($rebook_source)) {
            $draft['rebook_from'] = (int) $rebook_source['id'];
            $draft['rebook_revision'] = \App\Services\AppointmentStageReview::revision($rebook_source);
        }
        $draft['step'] = $canDoctor ? 'doctor' : 'return';
        $token = \App\Libraries\BookingDraft::issue($draft, $actor);
        if ($token === null) {
            $canDoctor = $canRoom = false;
        }
    }
    if ($canDoctor && $token) $doctorPath .= '&resume_booking=' . $token;
    $roomPath = 'settings?tab=hours' . ($token ? '&resume_booking=' . $token : '') . '#setting-room-name-new';
    $checkAgain = $token ? base_url('appointment/create?resume_booking=' . $token) : null;
?>
<section class="form-section booking-setup" role="status">
    <div class="booking-setup-intro">
        <h2><?= esc(lang('DoctorScheduling.' . $message)) ?></h2>
        <?php if ($canDoctor): ?><p><?= esc(lang('Studio.deskNewDoctor')) ?></p><?php endif ?>
        <?php if ((!$providers && !$canDoctor) || (!$rooms && !$canRoom)): ?><p><?= esc(lang('DoctorScheduling.askManager')) ?></p><?php endif ?>
        <?php if ($canRoom && $checkAgain): ?><p><?= esc(lang('DoctorScheduleSettings.setupRoomReturn')) ?></p><?php endif ?>
    </div>
    <div class="booking-setup-actions">
    <?php if ($canDoctor): ?><a class="button primary" href="<?= esc(base_url($doctorPath), 'attr') ?>" referrerpolicy="no-referrer"><?= esc(lang('DoctorScheduleSettings.addDoctor')) ?></a><?php endif ?>
    <?php if ($canRoom): ?>
        <a class="button <?= $canDoctor ? 'secondary' : 'primary' ?>" href="<?= esc(base_url($roomPath), 'attr') ?>" referrerpolicy="no-referrer"><?= esc(lang('ClinicRooms.create')) ?></a>
    <?php endif ?>
    <?php if ($checkAgain): ?><a class="button secondary" href="<?= esc($checkAgain, 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.checkAgain')) ?></a><?php endif ?>
    </div>
</section>
<?php return; endif ?>
<?php if ($resumed): ?><input type="hidden" name="resume_booking" value="<?= esc($resumed_booking, 'attr') ?>"><?php endif ?>
<?php
$canFindPatient = $v4Can('patients', 'view');
$bookingIntake = !empty($bookingIntake) && !$editing && $schemaReady && $v4Can('patients', 'create');
?>
<?php if($notesOnlyLocked): ?>
<p class="booking-warning" role="status"><?= esc(lang('DoctorSchedulingOutcome.locked')) ?></p>
<input type="hidden" name="appointment_type" value="<?= esc($appointment['appointment_type']??'','attr') ?>">
<input type="hidden" name="appointment_date" value="<?= esc($appointment['appointment_date']??'','attr') ?>">
<input type="hidden" name="duration" value="<?= (int)($appointment['duration']??0) ?>">
<input type="hidden" name="appointment_time" value="<?= esc($originalTime!==''?$originalTime:($appointment['appointment_time']??''),'attr') ?>">
<?php endif; ?>
<section class="form-section booking-person"><header><h2><?= esc(lang('Studio.bookingPatient')) ?></h2>
<?php if ($bookingIntake): ?>
<button type="button" class="button secondary" data-patient-create-open data-booking-patient <?php if ($canFindPatient): ?>data-intake-url="<?= esc(base_url('appointment/create?lookup=booking-intake'), 'attr') ?>" data-review-intake="<?= esc($review_intake ?? '', 'attr') ?>" data-intake-failed="<?= esc(lang('Studio.bookingReviewPatient'), 'attr') ?>" data-pending-arrival="<?= esc(lang('Studio.useForVisit'),'attr') ?>" data-pending-intake="<?= esc(lang('Studio.useForBooking'),'attr') ?>"<?php endif ?> hidden aria-haspopup="dialog" aria-controls="patient-intake-dialog"><?= $studioIcon('plus') ?><?= esc(lang('UI.patientNewPatient')) ?></button>
<?php
$intakeSchedule = http_build_query(array_filter([
    'date' => $requested_date ?? $clinicToday, 'provider_user_id' => $selectedProviderId, 'room_id' => $selectedRoomId,
]));
$intakeOrigin = 'appointment/create' . ($intakeSchedule !== '' ? '?' . $intakeSchedule : '');
?>
<noscript><a class="button secondary" href="<?= esc(base_url('patient/create?return_to=' . rawurlencode($intakeOrigin)), 'attr') ?>"><?= $studioIcon('plus') ?><?= esc(lang('UI.patientNewPatient')) ?></a></noscript>
<?php endif ?>
</header>
<?php if ($bookingIntake): ?>
<?php
$noticeSuffix = $canFindPatient ? 'PatientPending' : 'PatientSelected';
$bookingNotice = lang('Studio.booking'.$noticeSuffix);
$arrivalNotice = lang('Studio.'.($queueReady ? 'queue' : 'arrival').$noticeSuffix);
?>
<p class="booking-warning" tabindex="-1" role="status" data-booking-unavailable hidden><?= esc(lang('Studio.noticePatientAddedNoBooking')) ?></p>
<p id="booking-confirmation" role="status" data-booking-confirmation data-existing="<?= esc(lang('Studio.phoneSelected'), 'attr') ?>"
   data-booked="<?= esc($bookingNotice, 'attr') ?>" data-arrival="<?= esc($arrivalNotice, 'attr') ?>"<?= empty($pending_patient) ? ' hidden' : '' ?>>
    <?= esc(($booking_retry['draft']['walk_in'] ?? '') === '1' ? $arrivalNotice : $bookingNotice) ?>
</p>
<?php endif ?><div class="booking-person-grid">
<?php if ($editing): ?>
<div class="form-field">
    <strong><?= esc(trim(($selectedPatient['first_name'] ?? '') . ' ' . ($selectedPatient['last_name'] ?? ''))) ?></strong>
    <?php if ($stage = \App\Libraries\AppointmentLabels::stageKey((string) ($appointment['status'] ?? ''))): ?>
        <span><?= esc(lang($stage)) ?></span>
    <?php endif ?>
    <input type="hidden" name="patient_id" value="<?= esc($appointment['patient_id'] ?? '', 'attr') ?>">
</div>
<?php else:
$patientLabel = '';
if ($patientId !== '') {
    if ($selectedPatient && (string) $selectedPatient['id'] === $patientId) {
        $patientLabel = trim(($selectedPatient['first_name'] ?? '') . ' ' . ($selectedPatient['last_name'] ?? ''));
        if ($canFindPatient) {
            $patientLabel .= ' · ' . ($selectedPatient['phone'] ?? lang('UI.patientNoPhone'));
            $code = trim((string) ($selectedPatient['patient_id'] ?? ''));
            if ($code !== '') $patientLabel .= " · \u{2066}" . $code . "\u{2069}";
        }
    } else {
        $patientLabel = lang('Studio.patientNumber', ['id'=>$patientId]);
    }
}
?>
<?php if (!empty($rebook_source)): ?>
<div class="form-field">
    <strong id="patientSelect"><bdi><?= esc($patientLabel) ?></bdi></strong>
    <input type="hidden" name="patient_id" value="<?= esc($patientId, 'attr') ?>" data-booking-patient-label="<?= esc($patientLabel, 'attr') ?>">
</div>
<?php else: ?>
<div class="form-field">
    <?php if ($canFindPatient): ?>
        <label for="patientSelect"><?= esc(lang('UI.appointmentPatientRequired')) ?></label>
    <?php else: ?>
        <output data-booking-identity dir="auto"><?= esc($patientLabel) ?></output>
        <?php if (!$bookingIntake && $patientId === ''): ?>
            <p role="status"><?= esc(lang('Studio.bookingNeedsPatient')) ?></p>
        <?php endif ?>
    <?php endif ?>
    <select id="patientSelect" name="patient_id"<?= $hasError('patient_id') ? ' aria-invalid="true"' : '' ?>
        <?php if ($canFindPatient): ?>
            required data-studio-patient-picker data-show-patient-code
            data-no-phone="<?= esc(lang('UI.patientNoPhone'), 'attr') ?>"
            data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>"
            data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
            data-search-failed="<?= esc(lang('Studio.searchFail'), 'attr') ?>"
            data-url="<?= base_url('api/search/patients') ?>"
            data-placeholder="<?= esc(lang('UI.appointmentSearchPatientPlaceholder'), 'attr') ?>"
        <?php else: ?>hidden<?php endif ?>>
        <option value=""><?= esc(lang('UI.appointmentSelectPatient')) ?></option>
        <?php if ($patientId !== ''): ?><option value="<?= esc($patientId, 'attr') ?>" selected><?= esc($patientLabel) ?></option><?php endif ?>
    </select>
</div>
<?php endif; ?>
<?php endif; ?>
<div class="form-field"><label for="appointmentType"><?= esc(lang('UI.appointmentTypeRequired')) ?></label><select id="appointmentType" name="appointment_type" <?= ($notesOnlyLocked || !empty($amending_schedule))?'disabled':'' ?> required<?= $hasError('appointment_type')?' aria-invalid="true"':'' ?>><option value=""><?= esc(lang('UI.appointmentSelectType')) ?></option><?php foreach(['consultation','treatment','follow_up','emergency','cleaning','checkup'] as $value): ?><option value="<?= $value ?>" <?= $type===$value?'selected':'' ?>><?= esc(lang('UI.appointmentType'.str_replace(' ','',ucwords(str_replace('_',' ',$value))))) ?></option><?php endforeach; ?></select></div></div></section>
<section class="form-section booking-plan">
<header data-booking-schedule>
    <h2><?= esc(lang('Studio.bookingWhen')) ?></h2>
    <?php if ($v4Can('settings','view')): ?>
        <a class="field-help" href="<?= esc(base_url('settings?tab=hours'),'attr') ?>"><?= esc(lang('UI.appointmentBookingSettings')) ?></a>
    <?php endif ?>
</header>
<?php if (!$editing && !$requiresUpcoming && $v4Can('appointments', 'edit')): ?>
<label class="button secondary" hidden data-walk-in>
    <input type="checkbox" id="bookingWalkIn" data-today="<?= esc($clinicToday, 'attr') ?>" data-type-label="<?= esc(lang('Studio.arrivalType'), 'attr') ?>" data-queue-ready="<?= $queueReady ? '1' : '0' ?>" name="walk_in" value="1" disabled
        data-save="<?= esc(lang($queueReady ? 'Studio.queueNow' : 'Studio.recordArrival'), 'attr') ?>" <?= ($booking_retry['draft']['walk_in'] ?? '') === '1' ? 'checked' : '' ?>>
    <?= esc(lang('Studio.walkIn')) ?>
</label>
<?php endif ?>
<div class="booking-resource-grid">
<div class="form-field"><label for="providerSelect"><?= esc(lang('DoctorScheduling.doctorRequired')) ?><?= !$editing || $currentProviderUserId !== null ? ' *' : '' ?></label>
<?php if($isLegacyOrInactive): ?><p class="booking-warning"><?= esc(lang('DoctorScheduling.legacyProviderNotice')) ?> <?= esc($storedChairName) ?></p><?php endif; ?>
<select id="providerSelect" aria-describedby="providerSelect-available" name="provider_user_id" data-appointment-provider<?php if ($searchDoctors): ?> data-studio-local-picker
    data-placeholder="<?= esc(lang('DoctorScheduling.searchDoctor'), 'attr') ?>"
    data-clear-label="<?= esc(lang('DoctorScheduling.clearDoctor'), 'attr') ?>"
    data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>"<?php endif; ?> <?= $notesOnlyLocked||!$schemaReady||!$providers?'disabled required':($editing&&$currentProviderUserId===null?'':'required') ?><?= $hasError('provider_user_id')?' aria-invalid="true"':'' ?>>
<?php if(!$schemaReady): ?><option value="<?= (int)($currentProviderUserId??0)?:'' ?>"><?= esc(lang('DoctorScheduling.schemaNotReadyTitle')) ?></option>
<?php elseif(!$providers): ?><option value="<?= (int)($currentProviderUserId??0)?:'' ?>"><?= esc(lang('DoctorScheduling.noEligibleProviders')) ?></option>
<?php else: ?><?php if($editing&&$currentProviderUserId!==null&&!$isCurrentProviderActive): ?><option value="<?= $currentProviderUserId ?>" data-picker-retired <?= $selectedProviderId===$currentProviderUserId?'selected':'' ?>><?= esc(\App\Libraries\ProviderDisplayLabel::forInactiveOption($currentProviderUserId,$storedChairName)) ?></option><?php elseif($editing&&$currentProviderUserId===null&&$storedChairName!==''): ?><option value="" <?= $selectedProviderId===''?'selected':'' ?>><?= esc(\App\Libraries\ProviderDisplayLabel::forUnassignedOption($storedChairName)) ?></option><?php else: ?><option value=""><?= esc(lang('DoctorScheduling.selectDoctor')) ?></option><?php endif; ?>
<?php foreach($providers as $provider):$pId=(int)($provider['user_id']??$provider['id']??0);$pName=(string)($provider['name']??trim(($provider['first_name']??'').' '.($provider['last_name']??''))); ?><option value="<?= $pId ?>"<?php if (!empty($provider['preferred_room_id'])): ?> data-preferred-room="<?= (int)$provider['preferred_room_id'] ?>"<?php endif ?> <?= $selectedProviderId===$pId?'selected':'' ?>><?= esc(\App\Libraries\ProviderDisplayLabel::forOption($pId,$pName)) ?></option><?php endforeach;endif; ?></select>
<p id="providerSelect-available" class="records-note" role="status" aria-atomic="true" hidden
   data-label="<?= esc(lang('DoctorSchedulingOutcome.availableDoctors'), 'attr') ?>"></p>
</div>
<div class="form-field"><label for="roomSelect"><?= esc(lang('ClinicRooms.required')) ?><?= !$editing || $currentRoomId !== '' ? ' *' : '' ?></label>
<?php if ($editing && !empty($appointment['room_name_snapshot'])): ?>
    <p class="records-note"><?= esc(lang('Studio.roomAsBooked')) ?> <bdi><?= esc($appointment['room_name_snapshot']) ?></bdi></p>
<?php endif ?>
<select id="roomSelect" aria-describedby="roomSelect-available" name="room_id" data-appointment-room<?= !$editing || $currentRoomId !== '' ? ' required' : '' ?>
    <?php if ($schemaReady && !$notesOnlyLocked && count($rooms) > 1): ?>
        data-studio-local-picker data-placeholder="<?= esc(lang('ClinicRooms.select'), 'attr') ?>"
        data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>"
    <?php endif ?>
    <?= $notesOnlyLocked || !$schemaReady || !$rooms ? 'disabled' : '' ?><?= $hasError('room_id') ? ' aria-invalid="true"' : '' ?>>
<option value=""><?= esc(lang(!$schemaReady ? 'DoctorScheduling.schemaNotReadyTitle' : (!$rooms ? 'ClinicRooms.noneAvailable' : 'ClinicRooms.select'))) ?></option>
<?php if ($editing && $currentRoomId !== '' && !$isCurrentRoomActive): ?><option value="<?= esc($currentRoomId,'attr') ?>" data-picker-retired <?= $selectedRoomId === $currentRoomId ? 'selected' : '' ?>><?= esc(\App\Libraries\AppointmentRoomLabel::forAppointment($appointment)) ?> · <?= esc(lang('ClinicRooms.retired')) ?></option><?php endif ?>
<?php $roomNameCount = array_count_values(array_column($rooms, 'name')); ?>
<?php foreach ($rooms as $room):
    $roomLabel = (string) $room['name'];
    if (($roomNameCount[$roomLabel] ?? 0) > 1) $roomLabel = '#' . (int) $room['id'] . ' - ' . $roomLabel;
    ?>
    <option value="<?= (int) $room['id'] ?>" <?= $selectedRoomId === (string) $room['id'] ? 'selected' : '' ?>><?= esc($roomLabel) ?></option>
<?php endforeach ?>
</select>
<p id="roomSelect-available" class="records-note" role="status" aria-atomic="true" hidden
   data-label="<?= esc(lang('DoctorSchedulingOutcome.availableRooms'), 'attr') ?>"></p>
<?php if (!$notesOnlyLocked && array_column($providers, 'preferred_room_id')): ?>
<button type="button" class="button secondary" id="booking-preferred-room" hidden>
    <?= esc(lang('ClinicRooms.suggested')) ?> <bdi></bdi>
</button>
<?php endif ?>
</div>
<div class="form-field"><label for="appointmentDate"><?= esc(lang('UI.appointmentDateRequired')) ?></label><input id="appointmentDate" type="date" name="appointment_date" value="<?= esc($bookingValue('appointment_date',$appointment['appointment_date']??$requested_date??$clinicToday),'attr') ?>" <?= $notesOnlyLocked?'disabled ':'' ?>required<?= $hasError('appointment_date')?' aria-invalid="true"':'' ?>><?php if(!$editing): ?><p id="booking-past-date-hint" class="field-help" role="status" hidden></p><?php endif; ?></div>
<div class="form-field">
    <?php
    $durationId = 'duration';
    $durationLocked = $notesOnlyLocked;
    $durationInvalid = $hasError('duration');
    require APPPATH . 'Views/appointment/partials/duration.php';
    ?>
</div>
<?php
$manualTime = !$editing && !$v4Can('appointments', 'view');
$chooseSlot = !$manualTime && !$editing && empty($amending_schedule);
$enhanceTime = $chooseSlot && !empty($fullBookingPage);
?>
<div class="form-field booking-time">
<label for="appointmentTime"><?= esc(lang('UI.appointmentTimeRequired')) ?><?php if ($chooseSlot): ?><span<?= $enhanceTime ? ' hidden' : '' ?>> · <?= esc(lang('Studio.bookingAllTimes')) ?></span><?php endif ?></label>
<?php if ($manualTime || $enhanceTime || !empty($amending_schedule)): ?>
    <input type="time" id="appointmentTime" name="appointment_time" required dir="ltr" value="<?= esc($selectedTime, 'attr') ?>"<?= $hasError('appointment_time') ? ' aria-invalid="true"' : '' ?><?= $manualTime ? ' aria-describedby="manual-time-help"' : '' ?><?= $enhanceTime ? ' data-slot-input' : '' ?>>
    <?php if ($manualTime): ?><p id="manual-time-help"><?= esc(lang('Studio.checkTimeOnSave')) ?></p><?php endif ?>
    <?php if ($enhanceTime): ?><noscript><p><?= esc(lang('Studio.checkTimeOnSave')) ?></p></noscript><?php endif ?>
<?php else: ?>
    <select id="appointmentTime" name="appointment_time" dir="auto" <?= $notesOnlyLocked?'disabled ':'' ?>required<?= $hasError('appointment_time')?' aria-invalid="true"':'' ?>>
        <?php if ($notesOnlyLocked): ?><option value="<?= esc($originalTime,'attr') ?>" selected><?= esc($originalTime!==''?$originalTime:($appointment['appointment_time']??'')) ?></option>
        <?php else: ?><option value=""><?= esc(lang('UI.appointmentSelectTime')) ?></option><?php endif ?>
    </select>
<?php endif ?>
<?php if ($chooseSlot): ?>
    <div class="heading-actions" id="booking-time-choices" role="group" aria-label="<?= esc(lang('UI.appointmentTimeRequired'), 'attr') ?>" hidden></div>
<?php endif ?><p id="booking-slot-feedback" class="field-error" role="status" hidden></p><button class="button secondary" id="booking-slot-suggestion" type="button" hidden></button><button class="button secondary" id="booking-slot-retry" type="button" hidden><?= esc(lang('Studio.retry')) ?></button></div></div></section>
<?php if (empty($amending_schedule)): ?><section class="form-section"><div class="form-field booking-notes"><label for="booking-notes"><?= esc(lang('UI.appointmentAdditionalNotes')) ?></label><textarea id="booking-notes" name="notes" rows="3"<?= $hasError('notes')?' aria-invalid="true"':'' ?>><?= esc($bookingValue('notes',$appointment['notes']??$notes_prefill??'')) ?></textarea></div></section><?php endif ?>
<?php if (!$editing): ?>
<p class="booking-review" role="status" data-booking-review tabindex="-1" hidden></p>
<?php endif ?>
<script id="booking-config" type="application/json"><?= json_encode(['manualTime'=>$manualTime,'url'=>base_url('appointment/available-time-slots'),'editing'=>$editing,'id'=>(int)($appointment['id']??0),'slotEditContext'=>$slotEditContext,'reschedulable'=>$isReschedulable,'requiresUpcoming'=>$requiresUpcoming,'clinicalProcedureId'=>$clinicalProcedureId,'today'=>$clinicToday,'originalDate'=>$appointment['appointment_date']??'','originalDuration'=>(int)($appointment['duration']??0),'originalResource'=>(string)($currentProviderUserId??''),'originalRoom'=>$currentRoomId,'originalTime'=>$originalTime,'selectedTime'=>$selectedTime,'labels'=>['chooseDoctor'=>lang('DoctorScheduling.selectDoctor'),'chooseRoom'=>lang('ClinicRooms.select'),'doctorBusy'=>lang('DoctorSchedulingOutcome.doctorBusy'),'roomBusy'=>lang('DoctorSchedulingOutcome.roomBusy'),'timeUnavailable'=>lang('DoctorScheduleSettings.timeUnavailable'),'select'=>lang('UI.appointmentSelectTime'),'loading'=>lang('UI.appointmentLoadingTimeSlots'),'empty'=>lang('AppointmentRebooking.empty'),'suggest'=>lang('AppointmentRebooking.suggest'),'prerequisites'=>lang($editing ? 'UI.appointmentSelectPrerequisites' : 'UI.appointmentSelectDateDuration'),'failed'=>lang('UI.appointmentFailedLoadingSlots'),'current'=>lang('Studio.currentTime'),'pastHint'=>lang('Studio.bookingPastDateHint'),'procedureRequiresUpcoming'=>lang(!empty($rebook_source) ? 'AppointmentRebooking.upcoming' : 'DoctorSchedulingOutcome.procedureRequiresUpcoming')]],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
