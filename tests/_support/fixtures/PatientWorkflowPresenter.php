<?php
// CLI-only synthetic presenter for patient workspace, examination, and treatment workflow views.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 3) . '/app/');
require_once APPPATH.'Helpers/settings_helper.php';
require_once APPPATH.'Libraries/PatientAttachmentCatalog.php';
require_once APPPATH.'Libraries/ProviderDisplayLabel.php';
require_once APPPATH.'Libraries/ApiRuntimeContext.php';
require_once APPPATH.'Libraries/BookingDraft.php';
require_once APPPATH.'Libraries/AppointmentLabels.php';
require_once APPPATH.'Libraries/StudioContext.php';
require_once APPPATH.'Libraries/ImpersonationVisit.php';
require_once APPPATH.'Services/PatientLedgerActions.php';
require_once APPPATH.'Services/ReceiptAllocation.php';
require_once APPPATH.'Libraries/FormRetry.php';
require_once APPPATH.'Services/ReceiptDraft.php';
require_once APPPATH.'Libraries/PatientRegistrationKey.php';
require_once APPPATH.'Libraries/AppointmentRoomLabel.php';
$locale = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
$pageType = $argv[2] ?? 'workspace';
if (str_starts_with($pageType, 'visit') || in_array($pageType, ['examination', 'workspace', 'treatment_create', 'treatment-reopen'], true)) {
    require_once APPPATH.'Libraries/TreatmentCatalog.php';
    require_once APPPATH.'Services/MoneyTrailService.php';
}
$permissionMode = $argv[3] ?? 'all';
$moneyVariant = $argv[4] ?? 'missing';

$translations = [];
foreach (['Finance', 'ReceiptLink', 'Studio', 'AppointmentRebooking', 'UI', 'Examination', 'Treatment', 'PatientHistory', 'Odontogram'] as $group) {
    $translations[$group] = require APPPATH . 'Language/' . $locale . '/' . $group . '.php';
}

function helper($name) {}
function esc($value, $context = null) {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function lang($key, $args = []) {
    [$group, $name] = explode('.', $key, 2);
    $value = $GLOBALS['translations'][$group][$name] ?? $key;
    foreach ($args as $k => $v) $value = str_replace('{' . $k . '}', (string) $v, $value);
    return $value;
}
function site_url($path = '') { return base_url($path); }
function base_url($path = '') {
    return 'http://127.0.0.1:57526/' . ltrim($path, '/');
}
function workflow_context_url($path, $returnTo = null) {
    if (defined('PATIENT_HISTORY_FIXTURE') || str_starts_with($GLOBALS['pageType'], 'visit') || str_contains($path, '?versions=')) {
        if ($returnTo === null && $GLOBALS['pageType'] === 'visit-detail') $returnTo = 'appointment/301';
        return (new \App\Services\NavigationService())->withReturnTo($path, $returnTo);
    }
    return base_url($path);
}
function workflow_cancel($fallback, $returnTo = null) {
    return base_url($fallback);
}
function workflow_back($fallback, $returnTo = null) {
    if (defined('PATIENT_HISTORY_FIXTURE') || ($GLOBALS['moneyVariant'] ?? '') === 'visit-return') {
        return (new \App\Services\NavigationService())->previousSafe($fallback, $returnTo);
    }
    return base_url($fallback);
}
function asset_version($path) {
    return 'synthetic-review';
}
function has_permission($module, $action) {
    return match ($GLOBALS['permissionMode']) {
        'none' => false,
        'history-view' => $action === 'view' && in_array($module, ['patients', 'examinations', 'appointments', 'treatments'], true),
        'history-ledger' => $action === 'view' && in_array($module, ['patients', 'examinations', 'appointments', 'treatments', 'finance'], true),
        'finance-editor' => $module === 'finance' && in_array($action, ['view', 'edit', 'create'], true),
        'finance-view' => $module === 'finance' && $action === 'view',
        'create-only' => $module === 'appointments' && $action === 'create',
        'book-existing' => ($module === 'appointments' && $action === 'create') || ($module === 'patients' && $action === 'view'),
        'book-only' => $module === 'appointments',
        'intake-only' => $module === 'appointments' || ($module === 'patients' && $action === 'create'),
        'no-treatment-create' => !($module === 'treatments' && $action === 'create'),
        'treatment-with-stock' => ($module === 'treatments' && $action === 'create') || ($module === 'inventory' && $action === 'view'),
        'treatment-only' => $module === 'treatments' && $action === 'create',
        'clinical', 'clinical-manager' => in_array($module, ['examinations', 'treatments', 'prescriptions'], true)
            || ($GLOBALS['permissionMode'] === 'clinical-manager' && $module === 'users' && $action === 'create'),
        default => true,
    };
}
function csrf_field() {
    return '<input type="hidden" name="csrf_test_name" value="synthetic">';
}
function csrf_hash() {
    return 'synthetic';
}
function csrf_token() {
    return 'csrf_test_name';
}
function csrf_header() {
    return 'X-CSRF-TOKEN';
}
require_once APPPATH . 'Services/ProviderCurrencySummary.php';
require_once APPPATH . 'Services/FinanceDocumentSummary.php';
function formatDate($date) {
    return (string) $date;
}
function formatDateTime($date) {
    return (string) $date;
}
function formatTime($time) {
    return (string) $time;
}
function formatCurrency($amount) {
    return 'ILS ' . number_format((float) $amount, 2);
}
function getAppointmentDuration($default = 30) {
    return 30;
}
function getCurrencySymbol($curr = 'ILS') {
    return '₪';
}
function old($key, $fallback = '', $escape = 'html') {
    if (isset($GLOBALS['redirectDraft'])) {
        $value = $GLOBALS['redirectDraft'][$key] ?? $fallback;
        return $escape && is_string($value) ? esc($value) : $value;
    }
    if ($GLOBALS['pageType'] === 'treatment-reopen' && $key === 'source_modal') return 'treatment_quick_create';
    return $fallback;
}
function session($key = null) {
    if (isset($GLOBALS['historySession'])) {
        return $key === null ? $GLOBALS['historySession'] : $GLOBALS['historySession']->get($key);
    }
    if (isset($GLOBALS['syntheticSession'][$key])) return $GLOBALS['syntheticSession'][$key];
    if ($GLOBALS['pageType'] === 'treatment-reopen' && $key === 'errors') return ['patient_id'=>'Check patient'];
    $sess = new class {
        private static array $temp = [];
        public function getTempKeys(): array { return array_keys(self::$temp); }
        public function setTempdata($key, $value, $ttl): void { self::$temp[$key] = $value; }
        public function removeTempdata($key): void { unset(self::$temp[$key]); }
        public function getFlashdata($k = null) { return null; }
        public function get($k = null) { return $k === 'active_clinic_id' ? 1 : null; }
    };
    if ($key !== null) {
        return $sess->get($key);
    }
    return $sess;
}

class PatientWorkflowReviewView {
    public function extend($layout) { return ''; }
    private string $sectionName = '';
    private array $data = [];
    public function setVar($name, $value = null) {
        $this->data[$name] = $value;
        return $this;
    }
    public function section($name) {
        $this->sectionName = $name;
        ob_start();
        return '';
    }
    public function endSection() {
        $content = ob_get_clean();
        if ($this->sectionName === 'scripts') {
            $GLOBALS['reviewScripts'] = ($GLOBALS['reviewScripts'] ?? '') . $content;
            return '';
        }
        return $content;
    }
    public function getData() {
        return $this->data;
    }
    public function render($path, $data) {
        $this->data = array_merge($this->data, $data);
        extract($this->data);
        ob_start();
        include APPPATH . 'Views/' . $path . '.php';
        return ob_get_clean();
    }
}
function view($path, $data = []) {
    if ($path === 'components/workflows/appointment_record' && isset($GLOBALS['visitCardRenders'])) {
        ++$GLOBALS['visitCardRenders'];
    }
    return (new PatientWorkflowReviewView())->render($path, $data);
}
function service($name) {
    return new class {
        public function getLocale() { return $GLOBALS['locale']; }
        public function getUri() {
            return new class {
                public function getPath() { return $GLOBALS['pageType'] === 'visit-calendar' ? 'appointment/calendar' : 'patient/101'; }
                public function getQuery() { return ''; }
            };
        }
    };
}
function config($name) {
    if ($name === 'Session') return (object) ['expiration' => 7200];
    return (object) ['enabled' => false, 'cookieName' => 'csrf_cookie_name', 'headerName' => 'X-CSRF-TOKEN', 'tokenName' => 'csrf_test_name'];
}
function settings() {
    return new class {
        public function get($key, $default = null) {
            return ['currency' => 'ILS', 'timezone' => 'Asia/Hebron', 'currency_position' => 'before'][$key] ?? $default;
        }
        public function getCurrencySymbol() {
            return '₪';
        }
    };
}

$patient = [
    'id' => 101,
    'first_name' => 'Sara',
    'last_name' => 'Ahmad',
    'gender' => 'female',
    'phone' => '0599123456',
    'patient_id' => 'PAT-101',
    'date_of_birth' => '1990-05-15',
    'status' => 'active'
];

$examination = [
    'id' => 201,
    'examination_id' => 'EXAM-201',
    'patient_id' => 101,
    'first_name' => 'Sara',
    'last_name' => 'Ahmad',
    'examination_type' => 'initial',
    'status' => 'completed',
    'examination_date' => '2026-11-06 10:00:00',
    'chief_complaint' => 'Routine dental checkup and mild sensitivity in upper molar',
    'dental_history' => 'Previous composite restorations',
    'clinical_findings' => 'Tooth #16 minor occlusal caries',
    'diagnosis' => 'Dental caries',
    'recommendations' => 'Composite restoration on #16',
    'examination_notes' => 'Patient advised on oral hygiene',
    'money_trail' => ['summary' => ['provider_currency_summary' => \App\Services\ProviderCurrencySummary::summarize([])]]
];

$treatment = [
    'id' => 301,
    'treatment_id' => 'TRT-301',
    'patient_id' => 101,
    'examination_id' => 201,
    'treatment_name' => 'Composite Restoration',
    'treatment_type' => 'filling',
    'tooth_number' => '16',
    'status' => 'active',
    'start_date' => '2026-11-06',
    'estimated_duration' => 1,
    'treatment_description' => 'Composite resin restoration for tooth #16 occlusal surface'
];

if (in_array($pageType, ['workspace', 'treatment_create', 'treatment-reopen'], true)) {
    require_once APPPATH.'Services/ClinicalChargeLineService.php';
    foreach (['DoctorScheduling', 'DoctorScheduleSettings', 'ClinicRooms'] as $group) {
        $translations[$group] = require APPPATH.'Language/'.$locale.'/'.$group.'.php';
    }
}
if ($pageType === 'workspace') {
    require_once APPPATH.'Libraries/FormRetry.php';
    require_once APPPATH.'Services/ReceiptDraft.php';
    $translations['ReceiptHandoff'] = require APPPATH.'Language/'.$locale.'/ReceiptHandoff.php';
    require_once APPPATH.'Services/InvoicePickerState.php';
    require_once APPPATH.'Services/ProviderAllocationInput.php';
}
if (str_starts_with($pageType, 'visit')) {
    require APPPATH.'Libraries/DirectoryReturn.php';
    require APPPATH.'Services/ClinicalChargeLineService.php';
    require APPPATH.'Services/NavigationService.php';
    foreach (['Inventory', 'UserRole', 'ClinicRooms', 'DoctorScheduling', 'DoctorSchedulingOutcome'] as $group) {
        $translations[$group] = require APPPATH.'Language/'.$locale.'/'.$group.'.php';
    }
    function uri_string() { return $GLOBALS['pageType'] === 'visit-calendar' ? 'appointment/calendar' : 'appointments'; }
    function current_url($object) { return new class { public function __toString() { return base_url('appointments'); } }; }
    require_once APPPATH.'Services/AppointmentEffectiveSchedule.php';
    require_once APPPATH.'Services/ClinicalEncounterActionResolver.php';
    $visit = [
        'clinic_id'=>1,
        'id'=>301, 'appointment_id'=>'APT-301', 'patient_id'=>101, 'first_name'=>'Demo', 'last_name'=>'One',
        'status'=>in_array($moneyVariant, ['no_show', 'cancelled', 'completed'], true) ? $moneyVariant : 'confirmed', 'appointment_date'=>'2026-12-18', 'appointment_time'=>'09:00',
        'appointment_type'=>'consultation', 'duration'=>30, 'chair_name'=>'Room 1',
    ];
    if ($moneyVariant === 'visit-return') $visit['id'] = 305;
    $visitExam = ['clinic_id'=>1, 'appointment_id'=>301] + $examination;
    $contextual = ['id'=>203,'examination_id'=>'EXAM-203','appointment_id'=>302] + $visitExam;
    $candidates = match ($moneyVariant) {
        'contextual' => [$contextual],
        'multiple' => [$contextual, $visitExam, ['id'=>202, 'examination_id'=>'EXAM-202'] + $visitExam],
        'mixed-exams' => [$contextual, $visitExam],
        default => [$visitExam],
    };
    $options = $moneyVariant === 'stock' ? [
        'inventory_items'=>[['id'=>71,'item_name'=>'Stock Sentinel','quantity'=>3,'unit_price'=>2,'unit'=>'box']],
        'clinic_providers'=>[['id'=>72,'first_name'=>'Provider','last_name'=>'Sentinel']],
        'treatment_types'=>['demo'=>'Treatment Sentinel'],
    ] : [];
    $data = match ($pageType) {
        'visit-create'=>['appointment/create', [
            'notes_prefill'=>$moneyVariant === 'slot' ? '' : 'Recovered booking',
            'requested_date'=>$moneyVariant === 'slot' ? '2030-06-17' : null,
            'requested_time'=>$moneyVariant === 'slot' ? '10:00' : null,
            'return_to'=>$moneyVariant === 'slot' ? 'appointment/calendar?date=2030-06-17' : null,
            'booking_context'=>['providers'=>[['user_id'=>7,'name'=>'Demo Doctor']], 'rooms'=>[['id'=>3,'name'=>'Room 3']]],
            'selected_patient'=>$moneyVariant === 'fixed' ? $patient : null,
            'examination_id'=>$moneyVariant === 'exam' ? 42 : null,
            'clinical_procedure_id'=>$moneyVariant === 'procedure' ? 43 : null,
        ]],
        'visit-detail'=>['appointment/show', ['appointment'=>$visit,
            'return_to'=>$moneyVariant === 'visit-return' ? $argv[5]
                : ($moneyVariant === 'no_show' ? 'appointments?view=all&status=recent_missed&page=2' : null),
            'encounter_action'=>(new \App\Services\ClinicalEncounterActionResolver())->resolve(
                1, $visit, $candidates, has_permission('examinations','view'), has_permission('examinations','create'),
                'appointment/301', has_permission('patients','view')
            ),
            'appointment_linked_examinations'=>array_map(static fn(array $row) => [
                'for_visit'=>\App\Services\ClinicalEncounterActionResolver::belongsToVisit(1, $visit, $row),
            ] + $row, $candidates),
        ]],
        'visit-exam'=>['examination/show', ['examination'=>$examination, 'treatments'=>[$treatment]]],
        default=>[$pageType === 'visit-calendar' ? 'appointment/calendar' : 'appointment/index', [
            'booking_context'=>['queue_ready'=>$moneyVariant === 'queue', 'providers'=>[['user_id'=>7,'name'=>'Demo Doctor']], 'rooms'=>[['id'=>3,'name'=>'Room 3']]],
            'view_mode'=>$pageType === 'visit-all' ? 'all' : '',
            'selected_date'=>$visit['appointment_date'], 'selected_status'=>'confirmed',
            'search_term'=>$locale === 'ar' ? 'بحث تجريبي' : 'Demo One', 'search_ref'=>str_repeat('e', 32),
            'pagination'=>['current_page'=>2,'has_more'=>true,'total_count'=>30],
            'appointments'=>$pageType === 'visit-empty' ? [] : [$visit],
        ]],
    };
    echo view($data[0], $data[1] + $options + ['is_rtl'=>$locale === 'ar']), $GLOBALS['reviewScripts'] ?? '';
    exit;
}

if ($pageType === 'chart-parity') {
    require __DIR__ . '/ChartParity.php';
    exit;
}
?>
<!doctype html>
<html lang="<?= $locale ?>" dir="<?= $locale === 'ar' ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-name" content="csrf_test_name">
    <meta name="csrf-token" content="synthetic">
    <meta name="csrf-header" content="X-CSRF-TOKEN">
    <title>Patient Workflow Presenter</title>
    <link rel="stylesheet" href="/assets/css/studio.css">
    <link rel="stylesheet" href="/assets/css/studio-theme.css">
    <link rel="stylesheet" href="/assets/css/studio-workspace.css">
    <link rel="stylesheet" href="/assets/css/studio-forms.css">
    <link rel="stylesheet" href="/assets/css/studio-clinical-form.css">
    <link rel="stylesheet" href="/assets/css/studio-clinical-record.css">
    <link rel="stylesheet" href="/assets/css/app-drawer.css">
    <link rel="stylesheet" href="/assets/css/studio-patient-workspace.css">
</head>
<body class="studio">
<main class="patient-workspace" data-patient-return-base="patient/101" style="padding: 24px">
<?php if ($pageType === 'money_trail'):
    $summary = ['provider_remaining' => 123.45];
    if ($moneyVariant === 'empty') {
        $summary['provider_currency_summary'] = \App\Services\ProviderCurrencySummary::summarize([]);
    } elseif ($moneyVariant === 'mixed') {
        $summary['provider_currency_summary'] = \App\Services\ProviderCurrencySummary::summarize([
            ['finance_id' => 1, 'currency' => 'ILS', 'provider_balance_due' => 125, 'provider_share_amount' => 125, 'gross_amount' => 500],
            ['finance_id' => 2, 'currency' => 'USD', 'provider_balance_due' => 50, 'provider_share_amount' => 50, 'gross_amount' => 200],
        ]);
    } elseif ($moneyVariant === 'truncated') {
        $summary['provider_currency_summary'] = ['currency_buckets' => []];
    } elseif ($moneyVariant === 'malformed') {
        $summary['provider_currency_summary'] = [];
    }
    echo view('components/studio_money_trail', ['money_trail' => ['summary' => $summary]]);
elseif (str_starts_with($pageType, 'agreement-')):
    require APPPATH . 'Services/ChartEvidence.php';
    require APPPATH . 'Services/TreatmentContractDraft.php';
    $edit = $pageType !== 'agreement-new';
    $record = ['tooth_number'=>9,'condition_type'=>'filling','condition_description'=>'Synthetic استشارة',
        'treatment_status'=>'pending','treatment_notes'=>'Test note'];
    echo view('contracts/create', [
        'patient'=>$patient, 'mode'=>$edit ? 'edit' : 'create',
        'currency_options'=>['ILS','USD'], 'base_currency'=>'ILS', 'draft_revision'=>str_repeat('1',64),
        'contract'=>$edit ? ['id'=>77,'currency'=>'ILS','total_cost'=>'55.00',
            'cost_details'=>"\nTerms & شروط\r\n0", 'duration_plan'=>"Week 1\nWeek 2", 'notes'=>'A note'] : null,
        'reviewRequired'=>$pageType === 'agreement-orphan',
        'items'=>$edit ? [
            ['id'=>31,'procedure_code'=>'ONE','tooth_no'=>'9','qty'=>$pageType === 'agreement-zero' ? 0 : 1,'price'=>'20.00','description'=>'First'],
            ['id'=>32,'procedure_code'=>'TWO','tooth_no'=>'9','qty'=>2,'price'=>'20.00','description'=>'Second'],
        ] : [],
        'odontogram'=>[['tooth_number'=>25,'condition_type'=>'other','treatment_status'=>'pending']],
        'snapshot'=>match ($pageType) {
            'agreement-image'=>['data_snapshot_json'=>'[]','svg_snapshot'=>'image-only'],
            'agreement-invalid'=>['data_snapshot_json'=>'bad'],
            'agreement-missing'=>['data_snapshot_json'=>null],
            'agreement-orphan'=>null,
            default=>['data_snapshot_json'=>json_encode([$record,['tooth_number'=>12,'treatment_status'=>'legacy']+$record])],
        },
    ]);
elseif (in_array($pageType, ['chart', 'chart-exam'], true)):
    require_once APPPATH . 'Services/ChartEvidence.php';
    echo view('odontogram/index', [
        'patient' => $patient,
        'examination_id' => $pageType === 'chart-exam' ? 42 : null,
        'condition_types' => \App\Services\ChartEvidence::labels(),
        'odontogram' => [[
            'tooth_number' => 9, 'condition_type' => 'healthy', 'treatment_status' => null,
            'inherited_from_baseline' => true,
        ]],
        'stats' => [],
    ]);
elseif ($pageType === 'exam-calendar'):
    echo view('examination/calendar', ['clinic_today'=>'2026-12-10']);
elseif ($pageType === 'drawer'):
    require __DIR__.'/TreatmentDrawer.php';
elseif ($pageType === 'workspace'): ?>
    <link rel="stylesheet" href="/assets/css/studio-controls.css">
    <link rel="stylesheet" href="/assets/css/studio-context-forms.css">
    <?= view('patient/partials/context_quick_drawers', [
        'patient' => $patient,
        // Keep the untouched booking drawer waiting for a room choice.
        'booking_context' => ['providers'=>[['user_id'=>7,'name'=>'Demo Doctor']], 'rooms'=>[['id'=>3,'name'=>'Room 3'],['id'=>4,'name'=>'Room 4']]],
        'treatingDoctors' => [['user_id'=>7, 'name'=>'Demo Doctor']],
        'is_rtl' => $locale === 'ar',
        'attachments_enabled' => true,
        'patient_command_treatment_types' => ['filling' => 'Composite Filling', 'extraction' => 'Extraction'],
        'patient_command_clinic_providers' => [['id' => 1, 'first_name' => 'Dr. Sara', 'last_name' => 'Doctor']],
        'patient_command_inventory_items' => []
    ]) ?>
    <script src="/assets/js/search-recovery.js"></script>
    <script data-manual-init src="/assets/js/studio-patient-picker.js"></script>
    <script src="/assets/js/studio-treatment-form.js"></script>
    <script src="/assets/js/contextual-workspace.js"></script>
<?php elseif ($pageType === 'examination'):
    require_once APPPATH.'Services/ClinicalChargeLineService.php';
    $translations['DoctorScheduleSettings'] = require APPPATH.'Language/'.$locale.'/DoctorScheduleSettings.php'; ?>
    <?= view('examination/show', [
        'examination' => $examination,
        'treatments' => [$treatment],
        'is_rtl' => $locale === 'ar',
        'money_trail' => ['summary' => ['provider_currency_summary' => \App\Services\ProviderCurrencySummary::summarize([])]],
        'v4Can' => static fn($m, $a) => has_permission($m, $a)
    ]) ?>
<?php elseif ($pageType === 'treatment-reopen'): ?>
    <?php
    include APPPATH.'Views/layouts/partials/studio_icons.php';
    echo view('components/studio_native_create_dialog', [
        'studioIcon'=>$studioIcon, 'tenantCreate'=>true, 'createId'=>'treatment-create-dialog', 'createFormId'=>'treatment-form',
        'createTitle'=>lang('Treatment.create_new_treatment'), 'createAction'=>base_url('treatment/store'),
        'createSource'=>'treatment_quick_create', 'createReturn'=>'treatments',
        'createFields'=>'treatment/partials/studio_form_fields',
        'createData'=>['editing'=>false,'patients'=>[$patient],'treatment_types'=>[], 'inventory_items'=>[],
            'treatingDoctors'=>[['user_id'=>7, 'name'=>'Demo Doctor']]],
        'createFullPage'=>base_url('treatment/create'), 'createSubmit'=>lang('Treatment.create_treatment'),
    ]);
    ?>
    <script defer src="/assets/js/studio-patient-picker.js"></script>
    <script defer src="/assets/js/studio-treatment-form.js"></script>
    <script defer src="/assets/js/studio-controls.js"></script>
<?php elseif ($pageType === 'treatment_create'): ?>
    <div class="clinical-form-workspace">
        <form class="studio-form" id="treatment-form" method="post" action="/treatment/store">
            <?= view('treatment/partials/studio_form_fields', [
                'editing' => false,
                'treatingDoctors' => [['user_id'=>7, 'name'=>'Demo Doctor']],
                'patients' => [$patient],
                'treatment_types' => ['filling' => 'Composite Filling', 'root_canal' => 'Root Canal'],
                'clinic_providers' => [['id' => 1, 'first_name' => 'Dr. Sara', 'last_name' => 'Doctor']],
                'inventory_items' => []
            ]) ?>
        </form>
    </div>
<?php endif; ?>
</main>
<?php if ($pageType === 'exam-calendar' || str_starts_with($pageType, 'agreement-')): ?>
<script src="/assets/js/studio.js"></script>
<?php else: ?>
<script src="/assets/js/app-drawer.js"></script>
<script src="/assets/js/studio-patient-workspace.js"></script>
<?php endif ?>
<?= $GLOBALS['reviewScripts'] ?? '' ?>
</body>
</html>
