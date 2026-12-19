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
    $latestSnapshot = null;
    $patientOverviewFacts = $patientContactFacts = $patientChartFacts = [];
    $medicalAlerts = [['enabled' => true, 'label' => 'Active flag']];
    foreach (['en', 'ar'] as $locale) {
        $labels = require __DIR__ . "/../../app/Language/$locale/UI.php";
        foreach ([true, false] as $hasStructuredMedicalAlerts) {
            $medicalAlertCount = (int) $hasStructuredMedicalAlerts;
            ob_start();
            require __DIR__ . '/../../app/Views/patient/partials/workspace_details.php';
            $html = ob_get_clean();
            foreach (['patientLegacyMedicalHistory', 'patientLegacyAllergies'] as $key) {
                checkHistory(str_contains($html, $labels[$key]), "$locale lost $key");
            }
            checkHistory(str_contains($html, '&lt;older&gt;'), 'History was lost or unescaped');
            checkHistory(str_contains($html, 'Active flag') === $hasStructuredMedicalAlerts, 'Wrong current alerts');
            checkHistory(str_contains($html, $labels['patientCurrentMedicalAlerts']) === $hasStructuredMedicalAlerts, 'Wrong alert heading');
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
    checkHistory($patch($original, $empty) === [], 'Unrelated edit cleared history');
    $active = ['health_update_medication_changes' => '1', 'health_update_details' => "first\nsecond"] + $empty;
    $posted = ['health_update_medication_changes' => 1, 'health_update_details' => "first\r\nsecond"] + $empty;
    checkHistory($patch($original + $active, $posted) === [], 'Browser line endings replaced history');
    checkHistory($patch($empty, $active) === ['health_update_medication_changes' => 1, 'health_update_details' => "first\nsecond", 'medical_history' => "Started or stopped medications\nDetails: first\nsecond"], 'Flag update failed');
    checkHistory($patch($active, $empty) === ['health_update_medication_changes' => 0, 'health_update_details' => null, 'medical_history' => null], 'Explicit clear failed');
    $edited = ['health_update_details' => 'changed'] + $active;
    checkHistory($patch($active, $edited) === ['health_update_details' => 'changed', 'medical_history' => "Started or stopped medications\nDetails: changed"], 'Details update failed');
    $hidden = ['health_update_pregnancy' => 1, 'health_update_details' => 'original detail'] + $original;
    checkHistory($patch($hidden, ['health_update_current_symptoms' => '0']) === [], 'Omitted history was cleared');
    checkHistory($patch($hidden, ['health_update_pregnancy' => '0']) === [
        'health_update_pregnancy' => 0, 'health_update_details' => null, 'medical_history' => null,
    ], 'Explicit zero did not clear the final answer');
    echo "Patient history checks passed\n";
}
