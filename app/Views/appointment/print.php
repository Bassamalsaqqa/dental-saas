<?php
$scheduleFields = static fn(array $visit): array => [
    'Studio.visit_time' => formatDate($visit['appointment_date']) . ' · ' . formatTime($visit['appointment_time']),
    'Studio.duration' => $visit['duration'] . ' ' . lang('Studio.minutes'),
    (!empty($visit['provider_user_id']) ? 'DoctorScheduling.doctorRequired' : 'Studio.resource') =>
        !empty($visit['provider_user_id'])
            ? \App\Libraries\ProviderDisplayLabel::forOption($visit['provider_user_id'], $visit['chair_name'] ?? '')
            : ($visit['chair_name'] ?? ''),
    'ClinicRooms.required' => \App\Libraries\AppointmentRoomLabel::forAppointment($visit),
];
$status = str_replace(' ', '', ucwords(str_replace('_', ' ', $appointment['status'])));
$sections = [
    [trim($appointment['first_name'] . ' ' . $appointment['last_name']), [
        'Prescription.patient_id' => $appointment['patient_number'],
        'Prescription.phone' => $appointment['phone'],
        'Prescription.email' => $appointment['email'],
    ]],
    [lang('Studio.type_' . $appointment['appointment_type']), $scheduleFields($appointment) + [
        'Studio.visit_status' => lang('UI.appointmentStage' . $status),
        'Prescription.created_by' => trim($appointment['creator_first_name'] . ' ' . $appointment['creator_last_name']),
        'Prescription.created_at' => !empty($appointment['created_at']) ? formatDateTime($appointment['created_at']) : '',
        'UI.appointmentAdditionalNotes' => $appointment['notes'],
    ]],
];
if ($original_appointment) {
    $sections[] = [lang('DoctorSchedulingOutcome.originalSchedule'), $scheduleFields($original_appointment)];
}
echo view('layouts/clinical_print', [
    'heading' => lang('UI.appointmentDetails'),
    'reference' => $appointment['appointment_id'],
    'clinic' => $clinic,
    'sections' => $sections,
]);
