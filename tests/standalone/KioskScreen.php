<?php
// Actual kiosk view and layout with fictional PHP inputs, no session, database or network.
declare(strict_types=1);

namespace App\Controllers {
    class BaseController {}
}

namespace {
    if (PHP_SAPI !== 'cli') exit;
    define('APPPATH', __DIR__ . '/../../app/');
    require APPPATH . 'Controllers/Kiosk.php';
    require APPPATH . 'Services/ChartEvidence.php';
    require APPPATH . 'Services/ContractPresentation.php';
    $locale = ($argv[1] ?? '') === 'ar' ? 'ar' : 'en';
    $stage = $argv[2] ?? 'unlock';
    function helper($name): void {}
    function session($key) { return null; }
    function esc($text, $context = null) { return htmlspecialchars((string) $text, ENT_QUOTES); }
    function base_url($path) { return 'https://fixture.invalid/' . $path; }
    function csrf_token() { return 'synthetic'; }
    function csrf_field() { return '<input type="hidden" name="synthetic" value="fixture">'; }
    function csrf_hash() { return 'fixture'; }
    function csrf_header() { return 'X-Test'; }
    function asset_version($key) { return 'offline'; }
    function lang($key) {
        static $catalog;
        [$file,$label] = explode('.', $key, 2);
        $catalog[$file] ??= require APPPATH . 'Language/' . $GLOBALS['locale'] . '/' . $file . '.php';
        return $catalog[$file][$label] ?? $key;
    }

    class RenderKiosk {
        private string $body;
        function extend($layout) {}
        function section($name) { ob_start(); }
        function endSection() { $this->body = ob_get_clean(); }
        function renderSection($name) { return $this->body; }
        function render(string $locale, string $stage): void {
            $is_rtl = $locale === 'ar';
            $clinic = ['uuid'=>'synthetic', 'name'=>$is_rtl ? 'عيادة الزيتون' : 'Olive Clinic'];
            $settings = [];
            $pin_verified = $stage !== 'unlock';
            $lookup_phone = '********08';
            $activity_key = 'test-key';
            $display_name = $is_rtl ? 'نور س' : 'Nour S';
            $patients = in_array($stage, ['selected', 'review', 'nodraft'], true) ? [7] : [];
            $choices = $stage === 'choose' ? [['id'=>7,'name'=>$display_name], ['id'=>8,'name'=>$is_rtl?'رامي س':'Rami S']] : [];
            $previous = $next = false;
            $deadline = in_array($stage, ['phone', 'unlock'], true) ? null : microtime(true) + 90;
            $completion = $stage === 'confirmed' ? ['message'=>lang('Kiosk.msgAppointmentConfirmed')] : null;
            $appointments = $patients && $stage !== 'nodraft' ? [[
                'id'=>7, 'patient_display'=>$display_name, 'appointment_date'=>'2026-06-01', 'appointment_time'=>'10:30',
                'appointment_type'=>lang('Kiosk.typeCheckup'), 'status'=>'scheduled', 'status_label'=>lang('Kiosk.statusScheduled'), 'can_confirm'=>true,
            ]] : [];
            $has_draft = in_array($stage, ['selected','review'], true);
            $contracts = $stage === 'review' ? [[
                'id'=>317,'revision'=>'test-revision','patient_id'=>7,'currency'=>'ILS','total_cost'=>'115.25',
                'terms_conditions'=>'<safe> & visible', 'conditions'=>[['tooth'=>'8','condition'=>'other', 'notes'=>'LAB-8']],
                'items'=>[['tooth_no'=>'8','description'=>'LAB-8','qty'=>1, 'price'=>'115.25']],
            ]] : [];
            require APPPATH . 'Views/kiosk/check_in.php';
            require APPPATH . 'Views/layouts/kiosk.php';
        }
    }
    (new RenderKiosk())->render($locale, $stage);
}
