<?php
$tr = static fn(string $key) => lang('Examination.' . $key);
$type = $note['examination_type'];
$status = $note['status'];
$sections = [
    [$tr('print_context'), [
        'Examination.patient_name' => $patientName,
        'Examination.patient_id' => $patientNumber,
    ]],
    [$tr($signature ? 'note_signed_locked' : 'note_unsigned'), [
        'Examination.examination_date' => $note['examination_date'],
        'Examination.detail_examination_type' => in_array($type, ['initial','periodic','emergency','follow_up'], true)
            ? $tr('type_' . $type) : $type,
        'Examination.status' => in_array($status, ['pending','in_progress','completed','cancelled'], true)
            ? $tr('status_' . $status) : $status,
        'Examination.creator_id' => $note['created_by'],
        ...($signature ? [] : ['Examination.created_by' => trim($note['creator_first_name'] . ' ' . $note['creator_last_name'])]),
        'DoctorScheduleSettings.treating' => $note['treating_name_snapshot'] ?? null,
        'Examination.chief_complaint' => $note['chief_complaint'],
        'Examination.history_of_present_illness' => $note['history_of_present_illness'],
        'Examination.earlier_medical_history' => $note['medical_history'],
        'Examination.dental_history' => $note['dental_history'],
    ]],
];
$health = [];
foreach (['medical_changes','medication_changes','allergies_reactions','pregnancy','current_symptoms'] as $key) {
    $value = $note['health_update_' . $key];
    $health['Examination.health_q_' . $key] = match ($value) {
        1, '1' => $tr('yes'), 0, '0' => $tr('no'), default => $value,
    };
}
$health['Examination.health_update_details'] = $note['health_update_details'];
$sections[] = [$tr('health_update_since_last_visit'), $health];
$findings = [];
foreach (['clinical_findings','diagnosis','prognosis','recommendations','examination_notes'] as $key) {
    $findings['Examination.' . $key] = $note[$key];
}
$sections[] = [$tr('clinical_findings'), $findings];
if ($signature) {
    $sections[] = [$tr('clinical_note_governance'), [
        'Examination.digest_actor' => '#' . $signature['signed_by_user_id'],
        'Examination.signed_name' => $signature['signed_by_name'],
        'Examination.signed_at' => $signature['signed_at'],
        'Examination.digest' => $signature['content_hash'],
    ]];
}
foreach ($entries as $entry) {
    $sections[] = [$tr('note_addenda'), [
        'Examination.digest_actor' => '#' . $entry['added_by_user_id'],
        'Examination.added_name' => $entry['added_by_name'],
        'Examination.created' => $entry['created_at'],
        'Examination.addendum_reason' => $entry['reason'],
        'Examination.addendum_text' => $entry['body'],
        'Examination.digest' => $entry['content_hash'],
    ]];
}
if ($contract || $chart || $treatments) {
    $sections[] = [$tr('supplementary'), []];
}
foreach ($chart as $tooth) {
    $condition = $tooth['condition_type'];
    $label = 'UI.patientCondition' . str_replace(' ', '', ucwords(str_replace('_', ' ', $condition)));
    $translated = lang($label);
    $sections[] = [$tr($tooth['inherited_from_baseline'] ? 'patient_chart' : 'visit_chart'), [
        'Examination.tooth' => $tooth['tooth_number'],
        'UI.patientConditionType' => $translated === $label ? $condition : $translated,
        'UI.patientConditionDescription' => $tooth['condition_description'],
    ]];
}
foreach ($treatments as $treatment) {
    $sections[] = [$tr('associated_treatments'), [
        'Treatment.treatment_name' => $treatment['treatment_name'],
        'Treatment.treatment_description' => $treatment['treatment_description'],
        'Examination.status' => lang('Treatment.status_values')[$treatment['status']] ?? $treatment['status'],
    ]];
}
if ($contract) {
    $sections[] = [$tr('treatment_plan'), [
        'Examination.treatment_plan' => '#' . $contract['id'],
        'Examination.status' => match ($contract['status']) {
            'draft' => lang('Studio.crDraft'),
            'signed' => lang('Studio.crSigned'),
            default => $contract['status'],
        },
        'Examination.created' => $contract['created_at'],
        'Examination.total' => isset($contract['total_cost']) ? trim($contract['total_cost'] . ' ' . $contract['currency']) : null,
    ]];
}
echo view('layouts/clinical_print', [
    'heading' => $tr('examination_report'), 'reference' => $note['examination_id'],
    'clinic' => $clinic, 'sections' => $sections,
]);
