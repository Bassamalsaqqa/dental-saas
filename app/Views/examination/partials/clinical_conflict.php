<?php
// Display only text the operator entered for this patient. Never place it in the current form.
$groups = [];
$labels = match ($kind) {
    'examination' => [
        'chief_complaint'=>'Examination.chief_complaint',
        'history_of_present_illness'=>'Examination.history_of_present_illness',
        'dental_history'=>'Examination.dental_history',
        'health_update_details'=>'Examination.health_update_details',
        'clinical_findings'=>'Examination.clinical_findings',
        'diagnosis'=>'Examination.diagnosis',
        'prognosis'=>'Examination.prognosis',
        'recommendations'=>'Examination.recommendations',
        'examination_notes'=>'Examination.examination_notes',
    ],
    'treatment' => [
        'doctor'=>'ClinicalReview.doctor',
        'procedure'=>'Treatment.treatment_type',
        'tooth_number'=>'Treatment.tooth_number',
        'description'=>'Treatment.treatment_description',
        'treatment_notes'=>'Treatment.treatment_notes',
    ],
    'prescription' => ['instructions'=>'Prescription.instructions'],
};
$addText = static function (array $fields, array $values) use (&$groups): void {
    $group = [];
    foreach ($fields as $field => $label) {
        $value = $values[$field] ?? '';
        if (is_scalar($value) && trim((string) $value) !== '') {
            $group[$label] = $value;
        }
    }
    if ($group) $groups[] = $group;
};
$addText($labels, $submitted);
if ($kind === 'prescription') {
    foreach ($submitted['medicines'] ?? [] as $row) {
        $addText(['name'=>'Prescription.medicine_name', 'dosage'=>'Prescription.dosage',
            'frequency'=>'Prescription.frequency', 'duration'=>'Prescription.duration'], $row);
    }
}
if (!$groups) return;
?>
<section class="form-section">
    <header><h2><?= esc(lang('ClinicalReview.unsaved')) ?></h2></header>
    <p><strong><bdi><?= esc(trim(($owner['first_name'] ?? '').' '.($owner['last_name'] ?? ''))) ?></bdi>
        <bdi dir="ltr"><?= esc($owner['patient_id'] ?? '') ?></bdi></strong></p>
    <p><?= esc(lang('ClinicalReview.compare')) ?></p>
    <?php foreach ($groups as $group): ?>
        <dl class="clinical-summary">
            <?php foreach ($group as $label => $text): ?>
                <div><dt><strong><?= esc(lang($label)) ?></strong></dt>
                    <dd dir="auto"><bdi><?= esc($text) ?></bdi></dd></div>
            <?php endforeach ?>
        </dl>
    <?php endforeach ?>
</section>
