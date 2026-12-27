<?php
// CLI-only. Synthetic model reads and CI view helpers, real settings and templates.
namespace App\Models {
    class SettingsModel {
        public static array $rows = [];
        public function getAllSettings() { return self::$rows[session('active_clinic_id')] ?? []; }
    }
    class ClinicModel {
        public static array $rows = [];
        public function find($id) { return self::$rows[$id] ?? null; }
    }
}
namespace {
    use App\Models\{ClinicModel, SettingsModel};
    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2).'/app/');
    require_once APPPATH.'Libraries/StudioContext.php';
    require_once APPPATH.'Helpers/navigation_helper.php';
    foreach (['Services/ContractPresentation','Services/ChartEvidence','Services/SettingsService','Services/PrescriptionMedicines','Services/FinanceDocumentSummary',
        'Libraries/ApiRuntimeContext','Libraries/BookingDraft',
        'Services/FinanceWebMoney','Services/ClinicSchedulingSettings','Libraries/TreatmentCatalog','Libraries/TreatmentTimeline',
        'Services/ProviderCurrencySummary','Libraries/AppointmentRoomLabel','Libraries/ProviderDisplayLabel'] as $source) {
        require APPPATH.$source.'.php';
    }
    set_error_handler(static fn($level, $message) => throw new ErrorException($message));
    function session($key = null) { return $key === null ? service('session') : ($key === 'active_clinic_id' ? $GLOBALS['id'] : null); }
    function service($name) { return new class {
        function get($key) { return session($key); }
        function getSegments() { return ['appointment','create']; }
        function getLocale() { return $GLOBALS['locale']; }
        function getFlashdata() {}
    }; }
    function helper() {}
    function asset_version() { return 'test'; }
    function config() { return (object)['enabled'=>false]; }
    function has_permission() { return true; }
    function csrf_field() {}
    function csrf_hash() { return 'test'; }
    function csrf_header() { return 'test'; }
    function csrf_token() { return 'test'; }
    function base_url($path = '') { return '/'.$path; }
    function current_url() { return new class { function __toString() { return '/appointment/create'; } }; }
    function old($key, $default = '') { return $default; }
    function workflow_cancel($path) { return base_url($path); }
    function formatDate($value) { return $value; }
    function formatTime($value) { return $value; }
    function formatDateTime($value) { return $value; }
    function getAppointmentDuration() { return 30; }
    function esc($value) { return htmlspecialchars((string)$value, ENT_QUOTES); }
    function lang($key) {
        static $labels = [];
        $locale = $GLOBALS['locale'];
        [$group,$field] = explode('.', $key, 2);
        $labels[$locale][$group] ??= require APPPATH."Language/$locale/$group.php";
        return $labels[$locale][$group][$field] ?? $key;
    }
    class DocumentView {
        private array $sections = [];
        function extend() {}
        function section($name) { $this->currentSection = $name; ob_start(); }
        private string $currentSection;
        function endSection() { $this->sections[$this->currentSection] = ob_get_clean(); }
        function renderSection($name) { return $this->sections[$name] ?? ''; }
        function render($path, $data) {
            $locale = $GLOBALS['locale'];
            $is_rtl = $locale === 'ar';
            extract($data);
            ob_start();
            include APPPATH."Views/$path.php";
            if ($path === 'appointment/create') include APPPATH.'Views/layouts/studio.php';
            return ob_get_clean();
        }
    }
    function view($path, $data = []) { return (new DocumentView)->render($path, $data); }
    function check($ok, $case) { if (!$ok) throw new RuntimeException($case); }

    $patient = ['id'=>1,'patient_id'=>'P1','first_name'=>'Test','last_name'=>'Patient','phone'=>'','email'=>'',
        'creator_first_name'=>'Test','creator_last_name'=>'Doctor','status'=>'pending','notes'=>''];
    $note = array_fill_keys(explode(' ', 'chief_complaint history_of_present_illness medical_history dental_history health_update_medical_changes health_update_medication_changes health_update_allergies_reactions health_update_pregnancy health_update_current_symptoms health_update_details clinical_findings diagnosis prognosis recommendations examination_notes'), '');
    $documents = [
        'appointment/print'=>['appointment'=>$patient + ['appointment_id'=>1,'patient_number'=>'P1',
            'appointment_date'=>'2026-12-18','appointment_time'=>'11:00','duration'=>30,'appointment_type'=>'consultation'],
            'original_appointment'=>null],
        'treatment/print'=>['treatment'=>$patient + ['patient_number'=>'P1','date_of_birth'=>null,'treatment_type'=>'cleaning',
            'tooth_number'=>null,'start_date'=>'2026-12-18','estimated_duration'=>null,'end_date'=>null,
            'completion_date'=>null,'treatment_description'=>'','treatment_notes'=>'']],
        'inventory/usage_print'=>['usage'=>$patient + ['usage_date'=>'2026-12-18','created_at'=>'2026-12-18 11:00:00',
            'recorded_by_name'=>'Test','recorder_last_name'=>'Doctor','treatment_name'=>'Test','treatment_reference'=>'T1',
            'total_cost'=>null,'items_used'=>'[]']],
        'prescription/print'=>['prescription'=>$patient + ['prescribed_date'=>'2026-12-18','instructions'=>'']],
        'examination/print'=>['note'=>$note + $patient + ['examination_id'=>1,'examination_type'=>'initial',
            'examination_date'=>'2026-12-18','created_by'=>1], 'signature'=>null,'entries'=>[],'patientName'=>'Test',
            'patientNumber'=>'P1','chart'=>[],'treatments'=>[],'contract'=>null],
        'finance/invoice'=>['finance'=>['transaction_id'=>1,'transaction_type'=>'invoice','amount'=>1,'discount_amount'=>0,
            'tax_amount'=>0,'payment_method'=>'cash','payment_status'=>'pending','description'=>'','service_details'=>'','notes'=>''],
            'patient'=>$patient,'examination'=>null,'booked_unit'=>'ILS'],
        'odontogram/print'=>['patient'=>$patient,'examination_id'=>null,'svg'=>'','odontogram'=>[],'condition_types'=>[],
            'stats'=>['total_conditions'=>0,'healthy_count'=>0,'unrecorded_count'=>32]],
        'contracts/print'=>['patient'=>$patient,'contract'=>['status'=>'draft'],'interactivePrint'=>true,
            'signature'=>null,'snapshot'=>null,'items'=>[]],
    ];
    foreach (['en','ar'] as $locale) {
        $name = $locale === 'ar' ? 'عيادة' : 'Clinic';
        ClinicModel::$rows = [1=>['name'=>"$name <First>"],2=>['name'=>"$name <Second>"]];
        SettingsModel::$rows = [2=>['clinic_name'=>"$name <Custom>",'clinic_address'=>'  ','clinic_phone'=>'  ','clinic_email'=>'a@example.invalid']];
        ClinicModel::$rows[3] = ['name'=>"$name <Third>"];
        SettingsModel::$rows[3] = ['clinic_name'=>'','clinic_address'=>'<Road>','clinic_phone'=>'+000',
            'clinic_email'=>'b@example.invalid','clinic_website'=>'test.invalid'];
        // ClinicSelector redirects after setting context. Each destination gets fresh request services.
        foreach ([1,2,3,1] as $id) {
            $clinic = (new App\Services\SettingsService)->getClinicInfo();
            $expected = $id === 2 ? "$name <Custom>" : ClinicModel::$rows[$id]['name'];
            $contacts = match ($id) {
                1 => ['', '', '', ''],
                2 => ['', '', 'a@example.invalid', ''],
                3 => ['<Road>', '+000', 'b@example.invalid', 'test.invalid'],
            };
            check(array_map('trim', [$clinic['address'], $clinic['phone'], $clinic['email'], $clinic['website']]) === $contacts,
                'only active clinic contacts');
            check($clinic['name'] === $expected, 'clinic fallback');
            $direction = 'dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"';
            $html = view('appointment/create', ['clinic'=>$clinic,'booking_context'=>$id === 1 ? [] :
                ['providers'=>[['user_id'=>7,'name'=>'Test Doctor']], 'rooms'=>[['id'=>3,'name'=>'Test Room']]],
                'selected_patient'=>$patient,'clinic_today'=>'2026-12-18']);
            check(str_contains($html, $direction) && str_contains($html, '<bdi>'.esc($expected).'</bdi>') &&
                str_contains($html, $id === 1 ? esc(lang('DoctorScheduling.setupFirst')) : 'name="appointment_time"'), 'booking');
            foreach ($documents as $path=>$data) {
                $contract = $path === 'contracts/print';
                $identity = $contract ? ClinicModel::$rows[$id] : $clinic;
                $html = view($path, ['clinic'=>$identity]+$data);
                check(str_contains($html, esc($contract ? $identity['name'] : $expected)), "$path name");
                foreach (['<Road>', '+000', 'a@example.invalid', 'b@example.invalid', 'test.invalid'] as $value) {
                    check(str_contains($html, esc($value)) === (!$contract && in_array($value, $contacts, true)), "$path contact $value");
                }
                if (!$contract && $path !== 'odontogram/print') {
                    $header = '<strong>'.esc($expected).'</strong>';
                    if ($contacts[0] !== '') $header .= '<p>'.esc($contacts[0]).'</p>';
                    foreach ([1=>'phone', 2=>'email', 3=>'website'] as $index=>$field) {
                        if ($contacts[$index] === '') continue;
                        $header .= '<p>'.esc(lang('Finance.'.$field)).': <bdi dir="ltr">'.esc($contacts[$index]).'</bdi></p>';
                    }
                    check(str_contains(preg_replace('/>\s+</', '><', $html), $header.'<h1>'), "$path header");
                }
                check(!preg_match('/<p>\s*<\/p>|[·|]\s*a@example\.invalid/u', $html), "$path empty contact");
                check(str_contains($html, $direction), "$path direction");
            }
        }
        echo "$locale booking and eight document views passed (1 → 2 → 3 → 1)\n";
    }
}
