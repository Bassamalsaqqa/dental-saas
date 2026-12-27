<?php
$errors = is_array($errors ?? null) ? $errors : [];
$fieldError = static fn(string $field): string => (isset($errors[$field]) && is_string($errors[$field])) ? $errors[$field] : '';
$contextual = !empty($contextual);
$selectedPatient = $selected_patient ?? null;
$bookingContext = $booking_context ?? null;
if ($bookingContext === null && class_exists(\App\Services\ProviderDirectoryService::class)) {
    $activeClinicId = function_exists('session') ? (int) (session('active_clinic_id') ?? 0) : 0;
    $bookingContext = \App\Services\ProviderDirectoryService::bookingContextForView($activeClinicId);
}
$modeUnavailable = !empty($bookingContext['unavailable']);
$schemaReady = !$modeUnavailable && (!isset($bookingContext['schema_ready']) || !empty($bookingContext['schema_ready']));
$providers = is_array($bookingContext['providers'] ?? null) ? $bookingContext['providers'] : ($clinic_providers ?? ($providers ?? []));
$rooms = is_array($bookingContext['rooms'] ?? null) ? $bookingContext['rooms'] : [];
if ($contextual && !empty($selectedPatient['id']) && (!$schemaReady || !$providers || !$rooms)) {
    if (!$schemaReady) {
        echo '<p class="context-field-warning" role="status">' . esc(lang('DoctorScheduling.schemaNotReady')) . '</p>';
        return;
    }
    $editing = false;
    $booking_context = $bookingContext;
    $bookingReturn ??= $return_to ?? ('patient/' . (int) $selectedPatient['id']);
    include __DIR__ . '/studio_booking_fields.php';
    return;
}
$fieldPrefix = !empty($field_id_prefix) ? $field_id_prefix : ($contextual ? 'contextual_' : 'field_');
$inputClass = 'context-field-control';
// Native rejections return to the scoped full booking form.
$selectedType = $appointment_type_prefill ?? '';
$rawTime = trim((string) ($requested_time ?? ''));
$prefillTime = preg_match('/^((?:[01][0-9]|2[0-3]):[0-5][0-9])(?::00)?$/D', $rawTime, $timeMatch) === 1 ? $timeMatch[1] : '';
$selectedDuration = (int) ($duration_prefill ?? getAppointmentDuration());
$selectedRoomId = $room_id_prefill ?? '';
$selectedRoomId = is_scalar($selectedRoomId) ? (string) $selectedRoomId : '';
$rawSelectedProvider = $provider_id_prefill ?? $provider_user_id ?? '';
$selectedProviderId = ($rawSelectedProvider !== '' && is_numeric($rawSelectedProvider)) ? (int) $rawSelectedProvider : '';

$clinicToday = is_string($clinic_today ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $clinic_today) === 1 ? $clinic_today : null;
if ($clinicToday === null) {
    $clinicToday = date('Y-m-d');
    if (function_exists('session') && class_exists(\App\Services\ClinicSchedulingSettings::class) && class_exists(\App\Services\ClinicTemporalPolicyService::class)) {
        $todayClinicId = (int) (session('active_clinic_id') ?? 0);
        if ($todayClinicId > 0) {
            try {
                $clinicToday = \App\Services\ClinicTemporalPolicyService::now(
                    (new \App\Services\ClinicSchedulingSettings())->timezone($todayClinicId)
                )->format('Y-m-d');
            } catch (\Throwable) {
                $clinicToday = date('Y-m-d');
            }
        }
    }
}
?>
<div class="contextual-fields context-appointment-fields" data-contextual-appointment-form
    data-doctor-busy="<?= esc(lang('DoctorSchedulingOutcome.doctorBusy'), 'attr') ?>"
    data-room-busy="<?= esc(lang('DoctorSchedulingOutcome.roomBusy'), 'attr') ?>"
    data-slots-url="<?= esc(base_url('appointment/available-time-slots')) ?>" data-clinic-today="<?= esc($clinicToday, 'attr') ?>" data-past-date-hint="<?= esc(lang('Studio.bookingPastDateHint'), 'attr') ?>"<?= $prefillTime !== '' ? ' data-prefill-appointment-time="' . esc($prefillTime, 'attr') . '"' : '' ?>>
    <?php if ($contextual && !empty($selectedPatient['id'])): ?>
        <?php if (empty($inPatientDrawer)): ?>
            <?= view('patient/partials/context_patient_badge', ['context_patient' => $selectedPatient]) ?>
        <?php endif ?>
        <input type="hidden" name="patient_id" value="<?= (int) $selectedPatient['id'] ?>">
    <?php else: ?>
        <div>
            <label for="<?= esc($fieldPrefix) ?>patientSelect" ><?= esc(lang('UI.appointmentPatientRequired')) ?></label>
            <select name="patient_id" id="<?= esc($fieldPrefix) ?>patientSelect" class="<?= esc($inputClass) ?>" data-searchable-select data-minimum-input-length="0" data-limit="5" data-search-url="<?= base_url('api/search/patients') ?>" data-placeholder="<?= esc(lang('UI.appointmentSearchPatientPlaceholder')) ?>" required<?= $fieldError('patient_id') !== '' ? ' aria-invalid="true"' : '' ?>>
                <option value=""><?= esc(lang('UI.appointmentSelectPatient')) ?></option>
                <?php if (!empty($selectedPatient)): ?><option value="<?= (int) $selectedPatient['id'] ?>" selected><?= esc($selectedPatient['first_name'] . ' ' . $selectedPatient['last_name']) ?> (<?= esc($selectedPatient['phone'] ?? $selectedPatient['patient_id'] ?? 'N/A') ?>)</option><?php endif; ?>
            </select>
            <?php if ($fieldError('patient_id') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('patient_id')) ?></p><?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="context-field-grid">
        <div>
            <label for="<?= esc($fieldPrefix) ?>appointmentType" ><?= esc(lang('UI.appointmentTypeRequired')) ?></label>
            <select name="appointment_type" id="<?= esc($fieldPrefix) ?>appointmentType" class="<?= esc($inputClass) ?>" data-force-select2 data-allow-clear="false" required<?= $fieldError('appointment_type') !== '' ? ' aria-invalid="true"' : '' ?>>
                <option value=""><?= esc(lang('UI.appointmentSelectType')) ?></option>
                <?php foreach (['consultation', 'treatment', 'follow_up', 'emergency', 'cleaning', 'checkup'] as $type): ?>
                    <option value="<?= esc($type) ?>" <?= $selectedType === $type ? 'selected' : '' ?>><?= esc(lang('UI.appointmentType' . str_replace(' ', '', ucwords(str_replace('_', ' ', $type))))) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($fieldError('appointment_type') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('appointment_type')) ?></p><?php endif; ?>
        </div>
            <div>
                <label for="<?= esc($fieldPrefix) ?>providerSelect" ><?= esc(lang('DoctorScheduling.doctorRequired')) ?> *</label>
                <?php if (!$schemaReady): ?>
                    <div class="context-field-warning">
                        <?= esc(lang('DoctorScheduling.schemaNotReady')) ?>
                    </div>
                    <select dir="ltr" style="text-align: start;" name="provider_user_id" id="<?= esc($fieldPrefix) ?>providerSelect" class="<?= esc($inputClass) ?>" data-appointment-provider disabled required>
                        <option value=""><?= esc(lang('DoctorScheduling.schemaNotReadyTitle')) ?></option>
                    </select>
                <?php elseif (empty($providers)): ?>
                    <div class="context-field-warning">
                        <?= esc(lang('DoctorScheduling.noProvidersBookingDisabled')) ?>
                    </div>
                    <select dir="ltr" style="text-align: start;" name="provider_user_id" id="<?= esc($fieldPrefix) ?>providerSelect" class="<?= esc($inputClass) ?>" data-appointment-provider disabled required>
                        <option value=""><?= esc(lang('DoctorScheduling.noEligibleProviders')) ?></option>
                    </select>
                <?php else: ?>
                    <select dir="ltr" style="text-align: start;" name="provider_user_id" id="<?= esc($fieldPrefix) ?>providerSelect" class="<?= esc($inputClass) ?>" data-appointment-provider aria-describedby="<?= esc($fieldPrefix) ?>providerSelect-available" data-no-select2 required<?= $fieldError('provider_user_id') !== '' ? ' aria-invalid="true"' : '' ?>>
                        <option value=""><?= esc(lang('DoctorScheduling.selectDoctorPlaceholder')) ?></option>
                        <?php foreach ($providers as $provider): ?>
                            <?php
                            $pId = (int) ($provider['user_id'] ?? $provider['id'] ?? 0);
                            $pName = (string) ($provider['name'] ?? trim(($provider['first_name'] ?? '') . ' ' . ($provider['last_name'] ?? '')));
                            $pLabel = \App\Libraries\ProviderDisplayLabel::forOption($pId, $pName);
                            ?>
                            <option value="<?= $pId ?>" <?= ($selectedProviderId === $pId) ? 'selected' : '' ?>><?= esc($pLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
<p id="<?= esc($fieldPrefix) ?>providerSelect-available" class="records-note" role="status" aria-atomic="true" hidden
   data-label="<?= esc(lang('DoctorSchedulingOutcome.availableDoctors'), 'attr') ?>"></p>
                    <?php if ($fieldError('provider_user_id') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('provider_user_id')) ?></p><?php endif; ?>
                <?php endif; ?>
            </div>
        <div>
            <label for="<?= esc($fieldPrefix) ?>roomSelect"><?= esc(lang('ClinicRooms.required')) ?> *</label>
            <select id="<?= esc($fieldPrefix) ?>roomSelect" aria-describedby="<?= esc($fieldPrefix) ?>roomSelect-available" class="<?= esc($inputClass) ?>" name="room_id" data-appointment-room data-no-select2 required <?= !$schemaReady || !$rooms ? 'disabled' : '' ?><?= $fieldError('room_id') !== '' ? ' aria-invalid="true"' : '' ?>>
                <option value=""><?= esc(lang(!$schemaReady ? 'DoctorScheduling.schemaNotReadyTitle' : (!$rooms ? 'ClinicRooms.noneAvailable' : 'ClinicRooms.select'))) ?></option>
                <?php foreach ($rooms as $room): ?><option value="<?= (int) $room['id'] ?>" <?= $selectedRoomId === (string) $room['id'] ? 'selected' : '' ?>><?= esc($room['name']) ?></option><?php endforeach ?>
            </select>
<p id="<?= esc($fieldPrefix) ?>roomSelect-available" class="records-note" role="status" aria-atomic="true" hidden
   data-label="<?= esc(lang('DoctorSchedulingOutcome.availableRooms'), 'attr') ?>"></p><p class="field-help"><?= esc(lang('ClinicRooms.bookingHelp')) ?></p>
        </div>
        <div>
            <label for="<?= esc($fieldPrefix) ?>appointmentDate" ><?= esc(lang('UI.appointmentDateRequired')) ?></label>
            <input type="text" name="appointment_date" id="<?= esc($fieldPrefix) ?>appointmentDate" data-appointment-date data-clinic-date="1" value="<?= esc($requested_date ?? $clinicToday) ?>" class="<?= esc($inputClass) ?> appointment-date-input" required<?= $fieldError('appointment_date') !== '' ? ' aria-invalid="true"' : '' ?>>
            <p class="field-help text-slate-600 text-xs mt-1" data-past-date-hint-output role="status" hidden></p>
            <?php if ($fieldError('appointment_date') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('appointment_date')) ?></p><?php endif; ?>
        </div>
        <div>
            <?php
            $durationId = $fieldPrefix . 'durationSelect';
            $durationLocked = false;
            $durationInvalid = $fieldError('duration') !== '';
            require APPPATH . 'Views/appointment/partials/duration.php';
            ?>
            <?php if ($fieldError('duration') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('duration')) ?></p><?php endif; ?>
        </div>
        <div class="context-field-wide">
            <label for="<?= esc($fieldPrefix) ?>appointmentTime" ><?= esc(lang('UI.appointmentTimeRequired')) ?></label>
            <?php if (!empty($manualTime)): ?>
            <input type="time" name="appointment_time" id="<?= esc($fieldPrefix) ?>appointmentTime" required dir="ltr" value="<?= esc($prefillTime, 'attr') ?>">
            <p><?= esc(lang('Studio.checkTimeOnSave')) ?></p>
            <?php else: ?>
            <select name="appointment_time" id="<?= esc($fieldPrefix) ?>appointmentTime" class="<?= esc($inputClass) ?>" data-appointment-time data-no-select2 required<?= $fieldError('appointment_time') !== '' ? ' aria-invalid="true"' : '' ?>>
                <option value=""><?= esc(lang('UI.appointmentSelectDateDuration')) ?></option>
            </select>
            <p class="field-error" role="status" data-slot-feedback hidden></p>
            <?php endif ?>
            <?php if ($fieldError('appointment_time') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('appointment_time')) ?></p><?php endif; ?>
        </div>
    </div>
    <div >
        <label for="<?= esc($fieldPrefix) ?>notes" ><?= esc(lang('UI.appointmentAdditionalNotes')) ?></label>
        <textarea name="notes" id="<?= esc($fieldPrefix) ?>notes" rows="4" class="<?= esc($inputClass) ?>" placeholder="<?= esc(lang('UI.appointmentNotesPlaceholder')) ?>"<?= $fieldError('notes') !== '' ? ' aria-invalid="true"' : '' ?>><?= esc($notes_prefill ?? '') ?></textarea>
        <?php if ($fieldError('notes') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('notes')) ?></p><?php endif; ?>
    </div>
</div>
