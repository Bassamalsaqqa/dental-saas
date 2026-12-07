<?php
$errors = is_array($errors ?? null) ? $errors : (is_array(session('errors')) ? session('errors') : []);
$validation = session()->getFlashdata('validation');
if ($validation instanceof \CodeIgniter\Validation\ValidationInterface) {
    $errors = array_merge($errors, $validation->getErrors());
}
$fieldError = static fn(string $field): string => (isset($errors[$field]) && is_string($errors[$field])) ? $errors[$field] : '';
$contextual = !empty($contextual);
$selectedPatient = $selected_patient ?? null;
$fieldPrefix = !empty($field_id_prefix) ? $field_id_prefix : ($contextual ? 'contextual_' : 'field_');
$inputClass = 'context-field-control';
$selectedType = old('appointment_type', $appointment_type_prefill ?? '');
$rawOldTime = trim((string) old('appointment_time', ''));
$prefillTime = preg_match('/^((?:[01][0-9]|2[0-3]):[0-5][0-9])(?::00)?$/D', $rawOldTime, $timeMatch) === 1 ? $timeMatch[1] : '';

$durationOptions = [30, 45, 60, 90, 120, 180];
$selectedDuration = (int) old('duration', (int) getAppointmentDuration());
if (!in_array($selectedDuration, $durationOptions, true) && $selectedDuration > 0) {
    $durationOptions[] = $selectedDuration;
    sort($durationOptions, SORT_NUMERIC);
}

$bookingContext = $booking_context ?? null;
if ($bookingContext === null && class_exists(\App\Services\ProviderDirectoryService::class)) {
    $activeClinicId = function_exists('session') ? (int) (session('active_clinic_id') ?? 0) : 0;
    $bookingContext = \App\Services\ProviderDirectoryService::bookingContextForView($activeClinicId);
}

$modeUnavailable = !empty($bookingContext['unavailable']);
$dynamicMode = !empty($bookingContext['enabled']);
$schemaReady = !$modeUnavailable && (!isset($bookingContext['schema_ready']) || !empty($bookingContext['schema_ready']));

$providers = is_array($bookingContext['providers'] ?? null) ? $bookingContext['providers'] : ($clinic_providers ?? ($providers ?? []));
$chairOptions = is_array($bookingContext['chair_options'] ?? null) ? $bookingContext['chair_options'] : ($chair_options ?? []);
$clinicOnly = ($bookingContext['mode'] ?? '') === 'clinic_only';
$rooms = is_array($bookingContext['rooms'] ?? null) ? $bookingContext['rooms'] : [];
$selectedRoomId = old('room_id', count($rooms) === 1 ? (string) $rooms[0]['id'] : '');
$selectedRoomId = is_scalar($selectedRoomId) ? (string) $selectedRoomId : '';
$selectedChair = old('chair_name', '');
$rawSelectedProvider = old('provider_user_id', $provider_id_prefill ?? ($provider_user_id ?? ''));
$selectedProviderId = ($rawSelectedProvider !== '' && is_numeric($rawSelectedProvider)) ? (int) $rawSelectedProvider : '';
if ($clinicOnly && $selectedProviderId === '' && old('provider_user_id', null) === null && count($providers) === 1) $selectedProviderId = (int) $providers[0]['user_id'];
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
<div class="contextual-fields context-appointment-fields" data-contextual-appointment-form data-slots-url="<?= esc(base_url('appointment/available-time-slots')) ?>" data-clinic-today="<?= esc($clinicToday, 'attr') ?>" data-past-date-hint="<?= esc(lang('Studio.bookingPastDateHint'), 'attr') ?>"<?= $prefillTime !== '' ? ' data-prefill-appointment-time="' . esc($prefillTime, 'attr') . '"' : '' ?>>
    <?php if ($contextual && !empty($selectedPatient['id'])): ?>
        <?= view('patient/partials/context_patient_badge', ['context_patient' => $selectedPatient]) ?>
        <input type="hidden" name="patient_id" value="<?= (int) $selectedPatient['id'] ?>">
    <?php else: ?>
        <div>
            <label for="<?= esc($fieldPrefix) ?>patientSelect" ><?= esc(lang('UI.appointmentPatientRequired')) ?></label>
            <select name="patient_id" id="<?= esc($fieldPrefix) ?>patientSelect" class="<?= esc($inputClass) ?>" data-searchable-select data-minimum-input-length="0" data-limit="5" data-search-url="<?= base_url('api/v1/search/patients') ?>" data-placeholder="<?= esc(lang('UI.appointmentSearchPatientPlaceholder')) ?>" required<?= $fieldError('patient_id') !== '' ? ' aria-invalid="true"' : '' ?>>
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
        <?php if ($dynamicMode || $modeUnavailable): ?>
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
                    <select dir="ltr" style="text-align: start;" name="provider_user_id" id="<?= esc($fieldPrefix) ?>providerSelect" class="<?= esc($inputClass) ?>" data-appointment-provider data-force-select2 data-allow-clear="false" required<?= $fieldError('provider_user_id') !== '' ? ' aria-invalid="true"' : '' ?>>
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
                    <?php if ($fieldError('provider_user_id') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('provider_user_id')) ?></p><?php endif; ?>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div>
                <label for="<?= esc($fieldPrefix) ?>chairSelect" ><?= esc(lang('UI.appointmentChairLabel')) ?></label>
                <select name="chair_name" id="<?= esc($fieldPrefix) ?>chairSelect" class="<?= esc($inputClass) ?>" data-appointment-chair data-force-select2 data-allow-clear="false" required<?= $fieldError('chair_name') !== '' ? ' aria-invalid="true"' : '' ?>>
                    <option value=""><?= esc(lang('UI.appointmentSelectChair')) ?></option>
                    <?php foreach (($chairOptions ?? []) as $chairOption): ?>
                        <option value="<?= esc($chairOption) ?>" <?= $selectedChair === $chairOption ? 'selected' : '' ?>><?= esc($chairOption) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($fieldError('chair_name') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('chair_name')) ?></p><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($clinicOnly): ?><div>
            <label for="<?= esc($fieldPrefix) ?>roomSelect"><?= esc(lang('ClinicRooms.required')) ?> *</label>
            <select id="<?= esc($fieldPrefix) ?>roomSelect" class="<?= esc($inputClass) ?>" name="room_id" data-appointment-room required <?= !$schemaReady || !$rooms ? 'disabled' : '' ?><?= $fieldError('room_id') !== '' ? ' aria-invalid="true"' : '' ?>>
                <option value=""><?= esc(lang(!$schemaReady ? 'DoctorScheduling.schemaNotReadyTitle' : (!$rooms ? 'ClinicRooms.noneAvailable' : 'ClinicRooms.select'))) ?></option>
                <?php foreach ($rooms as $room): ?><option value="<?= (int) $room['id'] ?>" <?= $selectedRoomId === (string) $room['id'] ? 'selected' : '' ?>><?= esc($room['name']) ?></option><?php endforeach ?>
            </select><p class="field-help"><?= esc(lang('ClinicRooms.bookingHelp')) ?></p>
        </div><?php endif ?>
        <div>
            <label for="<?= esc($fieldPrefix) ?>appointmentDate" ><?= esc(lang('UI.appointmentDateRequired')) ?></label>
            <input type="text" name="appointment_date" id="<?= esc($fieldPrefix) ?>appointmentDate" data-appointment-date data-clinic-date="1" value="<?= esc(old('appointment_date', $requested_date ?? $clinicToday)) ?>" class="<?= esc($inputClass) ?> appointment-date-input" required<?= $fieldError('appointment_date') !== '' ? ' aria-invalid="true"' : '' ?>>
            <p class="field-help text-slate-600 text-xs mt-1" data-past-date-hint-output role="status" hidden></p>
            <?php if ($fieldError('appointment_date') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('appointment_date')) ?></p><?php endif; ?>
        </div>
        <div>
            <label for="<?= esc($fieldPrefix) ?>durationSelect" ><?= esc(lang('UI.appointmentDurationRequired')) ?></label>
            <select name="duration" id="<?= esc($fieldPrefix) ?>durationSelect" class="<?= esc($inputClass) ?>" data-appointment-duration data-force-select2 data-allow-clear="false" required<?= $fieldError('duration') !== '' ? ' aria-invalid="true"' : '' ?>>
                <?php foreach ($durationOptions as $duration): ?>
                    <option value="<?= (int) $duration ?>" <?= $selectedDuration === (int) $duration ? 'selected' : '' ?>><?= (int) $duration ?> <?= esc(lang('UI.patientMinutes')) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($fieldError('duration') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('duration')) ?></p><?php endif; ?>
        </div>
        <div class="context-field-wide">
            <label for="<?= esc($fieldPrefix) ?>appointmentTime" ><?= esc(lang('UI.appointmentTimeRequired')) ?></label>
            <select name="appointment_time" id="<?= esc($fieldPrefix) ?>appointmentTime" class="<?= esc($inputClass) ?>" data-appointment-time data-force-select2 data-allow-clear="false" required<?= $fieldError('appointment_time') !== '' ? ' aria-invalid="true"' : '' ?>>
                <option value=""><?= esc(lang($dynamicMode ? 'UI.appointmentSelectPrerequisites' : 'UI.appointmentChairPrerequisites')) ?></option>
            </select>
            <?php if ($fieldError('appointment_time') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('appointment_time')) ?></p><?php endif; ?>
        </div>
    </div>
    <div >
        <label for="<?= esc($fieldPrefix) ?>notes" ><?= esc(lang('UI.appointmentAdditionalNotes')) ?></label>
        <textarea name="notes" id="<?= esc($fieldPrefix) ?>notes" rows="4" class="<?= esc($inputClass) ?>" placeholder="<?= esc(lang('UI.appointmentNotesPlaceholder')) ?>"<?= $fieldError('notes') !== '' ? ' aria-invalid="true"' : '' ?>><?= esc(old('notes')) ?></textarea>
        <?php if ($fieldError('notes') !== ''): ?><p class="text-red-500 text-xs mt-1"><?= esc($fieldError('notes')) ?></p><?php endif; ?>
    </div>
</div>
