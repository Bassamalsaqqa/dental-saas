<?php
// Synthetic view model only. No application bootstrap, session or database.
namespace App\Services {
    final class PatientMedicalAlerts
    {
        public static ?array $summary = null;
        public function forView(?int $id): ?array { return self::$summary; }
    }
}

namespace {
    use App\Services\PatientMedicalAlerts;

    const APP = __DIR__ . '/../../app/';
    require APP . 'Services/ClinicSchedulingSettings.php';

    function esc($value, $context = null) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
    function base_url($path) { return '/' . $path; }
    function asset_version($path) { return 'test'; }
    function lang($key) {
        [$file, $name] = explode('.', $key);
        return $GLOBALS['labels'][$file][$name] ?? throw new RuntimeException($key);
    }
    function checkAlert(bool $pass, string $reason): void {
        if (!$pass) throw new RuntimeException($reason);
    }
    function panel(bool $alertPicker, ?int $alertPatientId = 17): string {
        $earlierExam = '<earlier exam>';
        ob_start();
        require APP . 'Views/components/clinical_alerts.php';
        return ob_get_clean();
    }

    foreach (['en', 'ar'] as $locale) {
        foreach (['Studio', 'UI', 'Examination'] as $file) {
            $labels[$file] = require APP . "Language/$locale/$file.php";
        }
        PatientMedicalAlerts::$summary = null;
        checkAlert(panel(false) === '' && panel(true) === '', 'Unauthorized panel or script');
        PatientMedicalAlerts::$summary = ['patient' => null];
        checkAlert(str_contains(panel(false), esc(lang('Studio.clinicalAlertsUnavailable'))), 'Missing read failure');
        checkAlert((bool) preg_match('/<aside[^>]*\bhidden\b/', panel(true, null)), 'No selection should hide the panel');
        $patient = ['alerts'=>[], 'medical_history'=>'<patient history>', 'allergies'=>'0'];
        PatientMedicalAlerts::$summary = ['patient'=>$patient];
        foreach ([false, true] as $picker) {
            $html = panel($picker);
            checkAlert(str_contains($html, 'data-alert-picker') === $picker, 'Incorrect patient source');
            checkAlert(str_contains($html, 'data-clinical-alerts="17"') && str_contains($html, 'data-patient-url="/patient"'), 'Missing read target');
            checkAlert(str_contains($html, 'aria-live="polite"') && str_contains($html, 'studio-clinical-alerts.js'), 'Missing accessible refresh');
            checkAlert(substr_count($html, '<button') === 1 && str_contains($html, 'type="button"')
                && !str_contains($html, ' name='), 'Summary must not submit any fields');
            foreach (['clinicalAlertsRefresh','clinicalAlertsLoading','clinicalAlertsTimeout','requestDenied',
                'contextChanged','medicalAssessmentUnconfirmed'] as $key) {
                checkAlert(str_contains($html, esc(lang('Studio.' . $key))), "Missing $locale $key");
            }
            checkAlert(str_contains($html, '&lt;earlier exam&gt;') === !$picker, 'Earlier exam mixed with current patient');
            checkAlert(str_contains($html, '&lt;patient history&gt;') && str_contains($html, '<bdi>0</bdi>'), 'Lost patient history');
        }
        PatientMedicalAlerts::$summary['patient']['alerts'][] = ['label'=>'Allergy', 'details'=>'<current>'];
        checkAlert(str_contains(panel(false), '&lt;current&gt;'), 'Missing escaped alert');
        echo "$locale clinical alert refresh panel passed\n";
    }
}
