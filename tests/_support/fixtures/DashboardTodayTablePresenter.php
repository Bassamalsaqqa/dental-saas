<?php
// CLI-only, DB-free dashboard Today table integration fixture.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 3).'/app/');
require_once APPPATH.'Libraries/ProviderDisplayLabel.php';
require_once APPPATH.'Libraries/AppointmentLabels.php';
require_once APPPATH.'Libraries/AppointmentRoomLabel.php';
require_once APPPATH.'Libraries/ApiRuntimeContext.php';
require_once APPPATH.'Libraries/BookingDraft.php';
require_once APPPATH.'Libraries/StudioContext.php';
require_once APPPATH.'Libraries/PatientRegistrationKey.php';
require_once APPPATH.'Services/ClinicAssistantSession.php';
require_once APPPATH.'Services/TodayRoutingService.php';
require_once APPPATH.'Libraries/RecordRevision.php';
require_once APPPATH.'Services/AppointmentEffectiveSchedule.php';
require_once APPPATH.'Services/AppointmentStageReview.php';
$locale = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
$canEdit = ($argv[2] ?? 'allowed') === 'allowed';
$scenario = $argv[3] ?? 'all_stages';
$examPerm = $argv[4] ?? 'full_exam';

$translations = [];
foreach (['ClinicRooms', 'DoctorScheduling', 'DoctorScheduleSettings', 'Studio', 'UI', 'Inventory', 'Finance', 'Treatment', 'Examination'] as $group) {
    $file = APPPATH . 'Language/' . $locale . '/' . $group . '.php';
    if (is_file($file)) {
        $translations[$group] = require $file;
    }
}

function lang($key, $args = []) {
    if (isset($GLOBALS['labelReads']) && (str_starts_with($key, 'UI.appointmentStage') || $key === 'Studio.finishCare' || str_starts_with($key, 'UI.appointmentAction'))) {
        $GLOBALS['labelReads'][$key] = ($GLOBALS['labelReads'][$key] ?? 0) + 1;
    }
    [$group, $name] = explode('.', $key, 2);
    $text = $GLOBALS['translations'][$group][$name] ?? $key;
    foreach ($args as $k => $v) {
        $text = str_replace('{' . $k . '}', (string)$v, $text);
    }
    return $text;
}

function esc($value, $context = null) {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function has_permission($module, $action) {
    if ($GLOBALS['examPerm'] === 'no_appointments' && $module === 'appointments') {
        return false;
    }
    if ($GLOBALS['examPerm'] === 'no_calendar' && $module === 'appointments' && $action === 'calendar') {
        return false;
    }
    if ($GLOBALS['examPerm'] === 'appointments_only' && ($module !== 'appointments' || $action === 'create')) {
        return false;
    }
    if ($module === 'appointments' && $action === 'edit') {
        return $GLOBALS['canEdit'];
    }
    if ($module === 'examinations') {
        if ($GLOBALS['examPerm'] === 'none') {
            return false;
        }
        if ($GLOBALS['examPerm'] === 'view_only') {
            return $action === 'view';
        }
        if ($GLOBALS['examPerm'] === 'create_only') {
            return $action === 'create';
        }
        return true;
    }
    return true;
}

function settings() {
    return new class {
        public function get($key, $default = null) {
            return ['currency' => 'ILS', 'timezone' => 'Asia/Hebron'][$key] ?? $default;
        }
        public function getCurrencySymbol() { return '₪'; }
        public function getClinicInfo() {
            return ['name' => 'Synthetic Clinic A', 'id' => 1];
        }
    };
}

function base_url($path = '') {
    return 'http://127.0.0.1:57526/' . ltrim($path, '/');
}

function workflow_context_url($path, $return = null) {
    return base_url($path . ($return ? '?return_to=' . $return : ''));
}

function uri_string() {
    return 'dashboard';
}

function current_url($returnObject = false) {
    return new class {
        public function __toString() { return 'http://127.0.0.1:57526/dashboard'; }
    };
}

function formatDate($date, $format = 'd M Y') {
    return $date ? date($format, strtotime($date)) : '-';
}

function formatTime($time, $format = 'H:i') {
    return $time ? date($format, strtotime($time)) : '-';
}

function csrf_token() {
    return 'csrf_test_name';
}

function csrf_hash() {
    return 'synthetic_csrf_hash_12345';
}

function csrf_field() {
    return '<input type="hidden" name="csrf_test_name" value="synthetic_csrf_hash_12345">';
}

function helper($name) {
    return true;
}

function config($name) {
    return (object) ['expiration' => 7200];
}

function session($key = null) {
    $data = [
        'user_id' => 1,
        'active_clinic_id' => 1,
        'global_mode' => 0,
        'is_impersonating' => 0,
    ];
    if ($key === null) {
        return new class($data) {
            private static array $drafts = [];
            public function __construct(private array $data) {}
            public function getTempKeys(): array { return array_keys(self::$drafts); }
            public function setTempdata($key, $data, $ttl): void { self::$drafts[$key] = [$data, $ttl]; }
            public function removeTempdata($key): void { unset(self::$drafts[$key]); }
            public function get($k = null) {
                return $k === null ? $this->data : ($this->data[$k] ?? null);
            }
        };
    }
    return $data[$key] ?? null;
}

function old($key = null, $default = null) {
    return $default;
}

function getAppointmentDuration($type = '') {
    return 30;
}

function asset_version($path) {
    return '1.0.0';
}

$studioIcon = static fn($name) => '<svg data-icon="' . esc($name) . '"></svg>';

$visits = [];
if (in_array($scenario, ['all_stages', 'label_reads', 'mixed'], true)) {
    $visits = [
        [
            'id' => 101,
            'patient_id' => 501,
            'first_name' => 'Scheduled',
            'last_name' => 'Patient',
            'status' => 'scheduled',
            'appointment_time' => '09:00:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 30,
            'chair_name' => 'Chair 1',
            'provider_user_id' => 11, 'room_id' => 4, 'room_name_snapshot' => 'Recorded <room>',
            'appointment_type' => 'consultation',
        ],
        [
            'id' => 102,
            'patient_id' => 502,
            'first_name' => 'Confirmed',
            'last_name' => 'Patient',
            'status' => 'confirmed',
            'appointment_time' => '10:00:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 45,
            'chair_name' => 'Chair 2',
            'appointment_type' => 'treatment',
        ],
        [
            'id' => 103,
            'patient_id' => 503,
            'first_name' => 'Arrived',
            'last_name' => 'Patient',
            'status' => 'arrived',
            'appointment_time' => '11:00:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 30,
            'chair_name' => 'Chair 1',
            'appointment_type' => 'cleaning',
        ],
        [
            'id' => 104,
            'patient_id' => 504,
            'first_name' => 'Ready',
            'last_name' => 'Patient',
            'status' => 'ready',
            'appointment_time' => '11:30:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 30,
            'chair_name' => 'Chair 1',
            'appointment_type' => 'consultation',
        ],
        [
            'id' => 105,
            'patient_id' => 505,
            'first_name' => 'InChair',
            'last_name' => 'Patient',
            'status' => 'in_chair',
            'appointment_time' => '12:00:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 60,
            'chair_name' => 'Chair 1',
            'appointment_type' => 'treatment',
            'encounter_action' => [
                'type' => 'view',
                'url' => base_url('examination/801?return_to=dashboard'),
                'label_key' => 'appointmentOpenExamination',
                'default_label' => 'Open examination',
                'count' => 1,
                'examination_id' => 801,
            ],
        ],
        [
            'id' => 106,
            'patient_id' => 506,
            'first_name' => 'Checkout',
            'last_name' => 'Patient',
            'status' => 'checkout',
            'appointment_time' => '13:00:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 30,
            'chair_name' => 'Chair 2',
            'appointment_type' => 'checkup',
        ],
    ];
} elseif ($scenario === 'encounter_multiple') {
    $visits = [
        [
            'id' => 105,
            'patient_id' => 505,
            'first_name' => 'InChair',
            'last_name' => 'Patient',
            'status' => 'in_chair',
            'appointment_time' => '12:00:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 60,
            'chair_name' => 'Chair 1',
            'appointment_type' => 'treatment',
            'encounter_action' => [
                'type' => 'workspace',
                'url' => base_url('patient/505?tab=examinations&return_to=dashboard'),
                'label_key' => 'appointmentPatientExaminations',
                'default_label' => 'Patient examinations',
                'count' => 2,
                'examination_id' => null,
            ],
        ],
    ];
} elseif ($scenario === 'encounter_none') {
    $visits = [
        [
            'id' => 105,
            'clinic_id' => 1,
            'patient_id' => 505,
            'first_name' => 'InChair',
            'last_name' => 'Patient',
            'status' => 'in_chair',
            'appointment_time' => '12:00:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 60,
            'chair_name' => 'Chair 1',
            'appointment_type' => 'treatment',
            'encounter_action' => [
                'type' => 'create',
                'url' => base_url('examination/create?patient_id=505&appointment_id=105&return_to=dashboard'),
                'label_key' => 'appointmentStartExamination',
                'default_label' => 'Start examination',
                'count' => 0,
                'examination_id' => null,
            ],
        ],
    ];
} elseif ($scenario === 'encounter_fallback_no_permission') {
    $visits = [
        [
            'id' => 105,
            'clinic_id' => 1,
            'patient_id' => 505,
            'first_name' => 'InChair',
            'last_name' => 'Patient',
            'status' => 'in_chair',
            'appointment_time' => '12:00:00',
            'appointment_date' => date('Y-m-d'),
            'duration' => 60,
            'chair_name' => 'Chair 1',
            'appointment_type' => 'treatment',
            'encounter_action' => [
                'type' => 'fallback',
                'url' => base_url('appointment/105?return_to=dashboard'),
                'label_key' => 'appointmentActionView',
                'default_label' => 'View',
                'count' => null,
                'examination_id' => null,
                'state' => 'unavailable',
            ],
        ],
    ];
} elseif ($scenario === 'empty') {
    $visits = [];
}

$upcoming = [];
if (in_array($scenario, ['handoff', 'completed_only', 'future_only'], true)) {
    $upcoming[] = ['id'=>200, 'patient_id'=>500, 'first_name'=>'Future', 'last_name'=>'Patient',
        'status'=>'scheduled', 'appointment_date'=>date('Y-m-d', strtotime('+1 day')), 'appointment_time'=>'09:00:00', 'duration'=>30];
    $visits = [];
    if ($scenario === 'handoff') {
        require_once APPPATH.'Services/ClinicalEncounterActionResolver.php';
        $ready = ['clinic_id'=>1, 'id'=>104, 'patient_id'=>504, 'patient_number'=>'P-0504',
            'first_name'=>$locale === 'ar' ? 'سارة' : '<Test>', 'last_name'=>$locale === 'ar' ? 'خليل' : 'Patient',
            'status'=>'ready', 'appointment_date'=>date('Y-m-d'), 'appointment_time'=>'09:00:00', 'duration'=>30];
        $ready['encounter_action'] = (new App\Services\ClinicalEncounterActionResolver())->resolve(1, $ready,
            [['clinic_id'=>1, 'patient_id'=>504, 'appointment_id'=>104, 'id'=>801]],
            has_permission('examinations','view'), false, 'dashboard', has_permission('patients','view'));
        $visits = [$ready, array_replace($ready, ['id'=>105, 'patient_id'=>505, 'patient_number'=>'P-0505',
            'status'=>'arrived', 'appointment_time'=>'10:00:00', 'encounter_action'=>null])];
    }
}
if ($scenario === 'name_variants') {
    $slot = ['status'=>'scheduled', 'appointment_time'=>'09:00:00', 'appointment_date'=>date('Y-m-d')];
    $visits = [
        ['id'=>101, 'patient_id'=>501, 'first_name'=>'Éva', 'last_name'=>'Smith'] + $slot,
        ['id'=>102, 'patient_id'=>502, 'first_name'=>"e\u{0301}VA\u{00A0}", 'last_name'=>'smith'] + $slot,
        ['id'=>103, 'patient_id'=>503, 'first_name'=>'سارة', 'last_name'=>'خليل'] + $slot,
        ['id'=>104, 'patient_id'=>504, 'first_name'=>'سارة  خليل'] + $slot,
        ['id'=>105, 'patient_id'=>505] + $slot,
        ['id'=>106, 'patient_id'=>506, 'first_name'=>"\u{00A0}"] + $slot,
        ['id'=>107, 'patient_id'=>507, 'first_name'=>'Alex'] + $slot,
    ];
    $slot['appointment_date'] = date('Y-m-d', strtotime('+1 day'));
    $upcoming = [
        ['id'=>201, 'patient_id'=>601, 'first_name'=>'Alex'] + $slot,
        ['id'=>202, 'patient_id'=>602, 'first_name'=>'Sam'] + $slot,
        ['id'=>203, 'patient_id'=>603, 'first_name'=>'Sam'] + $slot,
    ];
}

class DashboardFixtureView {
    private array $data = [];
    private array $sections = [];
    private string $currentSection = '';
    private ?string $layout = null;

    public function getData(): array { return $this->data; }
    public function setVar($name, $value = null) { $this->data[$name] = $value; return $this; }
    public function extend($layout) { $this->layout = $layout; return ''; }
    public function section($name) { $this->currentSection = $name; ob_start(); return ''; }
    public function endSection() { $this->sections[$this->currentSection] = ob_get_clean(); return ''; }
    public function renderSection($name) { return $this->sections[$name] ?? ''; }

    public function render($path, $data = []) {
        $this->data = array_merge($this->data, $data);
        extract($this->data);
        ob_start();
        include APPPATH . 'Views/' . $path . '.php';
        $content = ob_get_clean();
        $mainContent = $this->renderSection('content');
        return ($mainContent !== '' ? $mainContent : $content) . "\n" . ($this->renderSection('scripts'));
    }
}

function view($path, $data = []) {
    return (new DashboardFixtureView())->render($path, $data);
}

$clinicToday = date('Y-m-d');
if (in_array($scenario, ['mixed', 'completed_only'], true)) {
    $clinicToday = '2026-03-17';
    foreach ($visits as $key => $visit) {
        $visits[$key]['appointment_date'] = $clinicToday;
    }
    if ($upcoming) $upcoming[0]['appointment_date'] = '2026-03-18';
    $stages = $scenario === 'mixed' ? ['cancelled', 'no_show', 'completed'] : array_fill(0, 3, 'completed');
    foreach ($stages as $i => $status) {
        $visits[] = ['id' => 107 + $i, 'patient_id' => 507 + $i, 'first_name' => ucfirst($status),
            'status' => $status, 'appointment_date' => $clinicToday, 'appointment_time' => (14 + $i) . ':00:00'];
    }
}

$viewData = [
    'clinic_today' => $clinicToday,
    'locale' => $locale,
    'clinic' => ['name' => 'Olive Clinic'],
    'today_routing' => (new App\Services\TodayRoutingService())->build($visits),
    'upcoming_appointments' => $upcoming,
    'can_route_appointments' => has_permission('appointments', 'view'),
    'stats' => [
        'today_appointments' => count($visits),
    ],
    'clinical_documentation_queue' => [],
    'appointment_recovery_queue' => [],
    'accepted_treatment_queue' => [],
    'is_rtl' => $locale === 'ar',
    'studioIcon' => $studioIcon,
    'v4Can' => static function (string $module, string $action) use ($canEdit): bool {
        if ($module === 'appointments' && $action === 'edit') {
            return $canEdit;
        }
        return true;
    },
    'v4PermissionContext' => '1:1:0:0',
];

if ($scenario === 'booking') {
    $viewData['booking_context'] = ['providers'=>[['user_id'=>7,'name'=>'Demo Doctor']], 'rooms'=>[['id'=>3,'name'=>'Room 3']]];
}
if (in_array($scenario, ['desk_no_doctor', 'desk_no_room', 'desk_offline'], true)) {
    $viewData['booking_context'] = [
        'providers' => $scenario === 'desk_no_doctor' ? [] : [['user_id' => 7, 'name' => 'Example']],
        'rooms' => $scenario === 'desk_no_room' ? [] : [['id' => 3, 'name' => 'Example']],
        'schema_ready' => true,
        'unavailable' => $scenario === 'desk_offline',
    ];
}
if ($scenario === 'label_reads') {
    $rows = [];
    for ($i = 0; $i < 100; $i++) {
        $rows[] = ['id' => 1000 + $i] + $visits[$i % count($visits)];
    }
    $viewData['today_routing'] = (new App\Services\TodayRoutingService())->build($rows);
    $labelReads = [];
}
echo (new DashboardFixtureView())->render('dashboard/index', $viewData);

if (isset($labelReads)) {
    echo '<!-- unique labels ', count($labelReads), ', reads ', array_sum($labelReads), ' -->';
}
