<?php
$sections = [
    [trim($prescription['first_name'] . ' ' . $prescription['last_name']), [
        'Prescription.patient_id' => $prescription['patient_id'],
        'Prescription.phone' => $prescription['phone'],
        'Prescription.email' => $prescription['email'],
        'Prescription.prescribed_date' => formatDate($prescription['prescribed_date']),
        'Prescription.expiry_date' => !empty($prescription['expiry_date']) ? formatDate($prescription['expiry_date']) : '',
        'Prescription.instructions' => $prescription['instructions'],
        'Prescription.status' => lang('Prescription.status_' . $prescription['status']),
        'Studio.visit_resource' => $prescription['treating_name_snapshot'] ?? '',
        'Prescription.created_by' => trim($prescription['creator_first_name'] . ' ' . $prescription['creator_last_name']),
    ]],
];
$raw = (string) $prescription['medication_name'];
$medicines = json_decode($raw, true);
if (!is_array($medicines)) {
    $medicines = $raw === '' ? [] : [[
        'name' => $raw,
        'dosage' => $prescription['dosage'] ?? '',
        'frequency' => $prescription['frequency'] ?? '',
        'duration' => $prescription['duration'] ?? '',
    ]];
} elseif (!array_is_list($medicines)) {
    $medicines = [$medicines];
}
if (!$medicines) {
    $sections[] = [lang('Prescription.no_medication_information_available'), []];
}
foreach ($medicines as $index => $medicine) {
    $sections[] = [lang('Prescription.medicine_number', ['number' => $index + 1]), [
        'Prescription.medicine_name' => is_array($medicine) ? ($medicine['name'] ?? '') : $medicine,
        'Prescription.dosage' => $medicine['dosage'] ?? '',
        'Prescription.frequency' => $medicine['frequency'] ?? '',
        'Prescription.duration' => $medicine['duration'] ?? '',
    ]];
}
echo view('layouts/clinical_print', [
    'heading' => lang('Prescription.details_title'),
    'reference' => $prescription['prescription_id'] ?? $prescription['id'],
    'clinic' => $clinic,
    'sections' => $sections,
]);
