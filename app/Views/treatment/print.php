<?php
use App\Libraries\TreatmentCatalog;
use App\Libraries\TreatmentTimeline;

$sections = [
    [trim($treatment['first_name'] . ' ' . $treatment['last_name']), [
        'Prescription.patient_id' => $treatment['patient_number'],
        'Prescription.phone' => $treatment['phone'],
        'Prescription.email' => $treatment['email'],
        'Treatment.date_of_birth' => TreatmentTimeline::date($treatment['date_of_birth']),
    ]],
    [TreatmentCatalog::recordName($treatment), [
        'Treatment.treatment_type' => TreatmentCatalog::displayName((string) $treatment['treatment_type']),
        'Treatment.tooth_number' => $treatment['tooth_number'],
        'DoctorScheduleSettings.treating' => $treatment['treating_name_snapshot'] ?? '',
        'Treatment.created_by' => trim($treatment['creator_first_name'] . ' ' . $treatment['creator_last_name']),
        'Treatment.status' => TreatmentTimeline::status($treatment['status']),
        'Treatment.start_date' => TreatmentTimeline::date($treatment['start_date']),
        'Treatment.estimated_duration' => TreatmentTimeline::duration($treatment['estimated_duration']),
        'Treatment.end_date' => TreatmentTimeline::date($treatment['end_date']),
        'Treatment.completion_date' => TreatmentTimeline::completion($treatment['completion_date']),
        'Treatment.treatment_description' => $treatment['treatment_description'],
        'Treatment.treatment_notes' => $treatment['treatment_notes'],
    ]],
];
echo view('layouts/clinical_print', [
    'heading' => lang('Treatment.treatment_details'),
    'reference' => $treatment['treatment_id'] ?? $treatment['id'],
    'clinic' => $clinic,
    'sections' => $sections,
]);
