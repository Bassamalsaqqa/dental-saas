<?php
// Standalone, synthetic only. No framework bootstrap or database.
namespace App\Controllers {
    class BaseController {}
}

namespace {
    use App\Services\ExaminationNoteGovernanceService;

    require __DIR__ . '/../../app/Controllers/Examination.php';
    require __DIR__ . '/../../app/Services/ExaminationNoteGovernanceService.php';

    function checkHistory(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function workflow_context_url($path, $returnTo) { return '#'; }
    function esc($value) { return htmlspecialchars($value); }
    function lang($key) { return $GLOBALS['labels'][substr($key, 3)] ?? $key; }

    $patient = ['id' => 1, 'medical_history' => '<older>', 'allergies' => 'Earlier entry', 'notes' => null];
    $patientContextReturnTo = '';
    $patientFileFacts = $snapshotPreviewRows = [];
    $odontogram = null;
    $attachments_enabled = false;
    foreach (['en', 'ar'] as $locale) {
        $labels = require __DIR__ . "/../../app/Language/$locale/UI.php";
        foreach ([true, false] as $hasStructuredMedicalAlerts) {
            $activeMedicalAlerts = $hasStructuredMedicalAlerts ? [['label' => 'Active flag', 'details' => '0']] : [];
            ob_start();
            require __DIR__ . '/../../app/Views/patient/partials/workspace_details.php';
            $html = ob_get_clean();
            foreach (['patientMedicalInformation', 'patientLegacyMedicalHistory', 'patientLegacyAllergies'] as $key) {
                checkHistory(str_contains($html, $labels[$key]), "$locale lost $key");
            }
            checkHistory(str_contains($html, '&lt;older&gt;'), 'History was lost or unescaped');
            checkHistory(str_contains($html, 'Active flag') === $hasStructuredMedicalAlerts, 'Wrong current alerts');
            checkHistory(str_contains($html, 'Earlier entry'), 'Earlier allergy lost');
            checkHistory(str_contains($html, 'class="patient-alert-grid"') === $hasStructuredMedicalAlerts, 'Wrong current alert group');
            checkHistory(str_contains($html, 'class="patient-alert-copy" dir="auto">0</p>') === $hasStructuredMedicalAlerts, 'Zero alert details lost');
        }
    }

    $method = new ReflectionMethod(App\Controllers\Examination::class, 'medicalHistoryPatch');
    $patch = static fn(array $old, array $new) => $method->invoke(null, $old, $new);
    $flags = array_fill_keys([
        'health_update_medical_changes', 'health_update_medication_changes',
        'health_update_allergies_reactions', 'health_update_pregnancy', 'health_update_current_symptoms',
    ], 0);
    $empty = $flags + ['health_update_details' => null];
    $original = ['medical_history' => "  Original\nنص  "];
    checkHistory(!ExaminationNoteGovernanceService::hasHealthHistory($empty), 'Empty note locked');
    checkHistory(ExaminationNoteGovernanceService::hasHealthHistory($original), 'Older text unprotected');
    foreach (array_keys($empty) as $key) {
        checkHistory(ExaminationNoteGovernanceService::hasHealthHistory([$key => '1'] + $empty), "Unprotected $key");
    }
    foreach (['history_of_present_illness', 'dental_history', 'clinical_findings', 'diagnosis',
        'prognosis', 'recommendations', 'examination_notes'] as $key) {
        checkHistory(ExaminationNoteGovernanceService::hasHealthHistory([$key => '0'] + $empty), "Unprotected narrative $key");
    }
    checkHistory($patch($original, $empty) === [], 'Unrelated edit cleared history');
    $active = ['health_update_medication_changes' => '1', 'health_update_details' => "first\nsecond"] + $empty;
    $posted = ['health_update_medication_changes' => 1, 'health_update_details' => "first\r\nsecond"] + $empty;
    checkHistory($patch($original + $active, $posted) === [], 'Browser line endings replaced history');
    $label = 'Started or stopped medications';
    $originalLabel = ['medical_history' => $label] + $empty;
    $enable = $patch($originalLabel, ['health_update_medication_changes' => '1']);
    checkHistory($enable === ['health_update_medication_changes' => 1], 'Matching narrative prevented activation or was rewritten');
    $step = $enable + $originalLabel;
    $disable = $patch($step, $empty);
    checkHistory($disable === ['health_update_medication_changes' => 0], 'Matching narrative prevented clearing or was rewritten');
    $cleared = $disable + $step;
    checkHistory($cleared['medical_history'] === $label, 'A later answer matching the narrative erased it');
    checkHistory($patch($empty, $active) === ['health_update_medication_changes' => 1, 'health_update_details' => "first\nsecond"], 'Flag update failed');
    checkHistory($patch($active, ['health_update_details' => ''] + $empty) === ['health_update_medication_changes' => 0, 'health_update_details' => null], 'Explicit clear failed');
    $edited = ['health_update_details' => 'changed'] + $active;
    checkHistory($patch($active, $edited) === ['health_update_details' => 'changed'], 'Details update failed');
    checkHistory($patch([], $active) === array_replace($empty, ['health_update_medication_changes'=>1, 'health_update_details'=>"first\nsecond"]), 'New notes should not duplicate their answers');
    $hidden = ['health_update_pregnancy' => 1, 'health_update_details' => 'original detail'] + $original;
    checkHistory($patch($hidden, ['health_update_current_symptoms' => '0']) === [], 'Omitted history was cleared');
    checkHistory($patch($hidden, ['health_update_pregnancy' => '0']) === [
        'health_update_pregnancy' => 0,
    ], 'Clearing the final answer must preserve independent history');
    foreach (['0', 'ملاحظة مستقلة', 'Only text'] as $detail) {
        $textOnly = ['health_update_details' => $detail];
        checkHistory($patch([], $textOnly) === array_replace($empty, $textOnly), 'Text-only creation failed');
        checkHistory($patch($empty, $textOnly) === $textOnly, 'Text-only edit failed');
    }
    foreach ([$original['medical_history'], "$label\nDetails: first\nsecond", "$label\nDetails: first\nsecond ", '0'] as $text) {
        $note = ['medical_history' => $text] + $active;
        foreach ([$edited, $empty, $hidden] as $change) {
            checkHistory(!array_key_exists('medical_history', $patch($note, $change)), 'Overwrote independent narrative');
        }
    }
    echo "Patient history checks passed\n";
}
