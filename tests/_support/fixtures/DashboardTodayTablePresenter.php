<?php
// CLI-only, DB-free dashboard Today table integration fixture.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 3).'/app/');
require_once APPPATH.'Libraries/ProviderDisplayLabel.php';
require_once APPPATH.'Libraries/AppointmentRoomLabel.php';
require_once APPPATH.'Libraries/BookingDraft.php';
$locale = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
$canEdit = ($argv[2] ?? 'allowed') === 'allowed';
$scenario = $argv[3] ?? 'all_stages';
$examPerm = $argv[4] ?? 'full_exam';

$translations = [];
foreach (['ClinicRooms', 'Studio', 'UI', 'Inventory', 'Finance', 'Treatment', 'Examination'] as $group) {
    $file = APPPATH . 'Language/' . $locale . '/' . $group . '.php';
    if (is_file($file)) {
        $translations[$group] = require $file;
    }
}

function lang($key, $args = []) {
    if (isset($GLOBALS['labelReads']) && (str_starts_with($key, 'UI.appointmentStage') || str_starts_with($key, 'UI.appointmentAction'))) {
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
if ($scenario === 'all_stages' || $scenario === 'label_reads') {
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
            'first_name' => 'Completed',
            'last_name' => 'Patient',
            'status' => 'completed',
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
        $ready = ['clinic_id'=>1, 'id'=>104, 'patient_id'=>504, 'first_name'=>'<Test>', 'last_name'=>'Patient',
            'status'=>'ready', 'appointment_date'=>date('Y-m-d'), 'appointment_time'=>'09:00:00', 'duration'=>30];
        $ready['encounter_action'] = (new App\Services\ClinicalEncounterActionResolver())->resolve(1, $ready,
            [['clinic_id'=>1, 'patient_id'=>504, 'appointment_id'=>104, 'id'=>801]],
            has_permission('examinations','view'), false, 'dashboard', has_permission('patients','view'));
        $visits = [$ready, array_replace($ready, ['id'=>105, 'patient_id'=>505, 'first_name'=>'Waiting',
            'status'=>'arrived', 'appointment_time'=>'10:00:00', 'encounter_action'=>null])];
    }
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

$viewData = [
    'locale' => $locale,
    'today_routing' => [
        'groups' => [
            $visits,
        ],
        'completed_count' => $scenario === 'completed_only' ? 3 : 0,
    ],
    'upcoming_appointments' => $upcoming,
    'can_route_appointments' => true,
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
if ($scenario === 'label_reads') {
    $rows = [];
    for ($i = 0; $i < 100; $i++) {
        $rows[] = ['id' => 1000 + $i] + $visits[$i % count($visits)];
    }
    $viewData['today_routing']['groups'] = [$rows];
    $labelReads = [];
}
echo (new DashboardFixtureView())->render('dashboard/index', $viewData);

if (isset($labelReads)) {
    echo '<!-- unique labels ', count($labelReads), ', reads ', array_sum($labelReads), ' -->';
}
