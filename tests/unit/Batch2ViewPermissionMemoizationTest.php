<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Services\PermissionService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * DB-free regression tests for Batch 2 single-view $v4Can presentation memoization.
 */
final class Batch2ViewPermissionMemoizationTest extends CIUnitTestCase
{
    private function runCliScript(string $phpBody): array
    {
        $script = tempnam(sys_get_temp_dir(), 'batch2_cli_');
        if ($script === false) {
            $this->fail('Unable to allocate temporary CLI test script.');
        }

        $root = rtrim(ROOTPATH, '/\\');
        $app = rtrim(APPPATH, '/\\');
        $preamble = <<<'PHP'
<?php
if (PHP_SAPI !== 'cli') exit(2);
error_reporting(E_ALL);
ini_set('display_errors', '1');
PHP;
        $code = $preamble . "\n"
            . '$_BATCH2_ROOT = ' . var_export($root, true) . ";\n"
            . '$_BATCH2_APP = ' . var_export($app, true) . ";\n"
            . $phpBody;

        file_put_contents($script, $code);
        try {
            $descriptors = [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open([PHP_BINARY, $script], $descriptors, $pipes, $root);
            $this->assertIsResource($proc, 'Subprocess must start cleanly.');
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            $this->assertSame(0, $exit, "CLI harness failed (exit {$exit}). STDERR: {$stderr}\nSTDOUT: {$stdout}");
            $decoded = json_decode((string) $stdout, true);
            $this->assertIsArray($decoded, "CLI harness output must be JSON. Got: {$stdout}\nSTDERR: {$stderr}");
            $this->assertArrayNotHasKey('title', $decoded, "CLI harness threw CI4 exception: {$stdout}");
            return $decoded;
        } finally {
            @unlink($script);
        }
    }

    private function commonBootstrapPreamble(): string
    {
        return <<<'PHP'
define('HOMEPATH', $_BATCH2_ROOT . '/');
define('CONFIGPATH', $_BATCH2_APP . '/Config/');
define('PUBLICPATH', $_BATCH2_ROOT . '/public/');
define('APPPATH', $_BATCH2_APP . '/');
define('ROOTPATH', $_BATCH2_ROOT . '/');
define('SYSTEMPATH', $_BATCH2_ROOT . '/system/');
define('WRITEPATH', $_BATCH2_ROOT . '/writable/');

final class Batch2PermSpy {
    public static array $counts = [];
    public static array $map = [];
    public static bool $defaultAllow = true;
    public static function reset(bool $defaultAllow = true, array $map = []): void {
        self::$counts = [];
        self::$map = $map;
        self::$defaultAllow = $defaultAllow;
    }
}
function has_permission($module, $action) {
    $key = $module . '.' . $action;
    Batch2PermSpy::$counts[$key] = (Batch2PermSpy::$counts[$key] ?? 0) + 1;
    if (array_key_exists($key, Batch2PermSpy::$map)) {
        return (bool) Batch2PermSpy::$map[$key];
    }
    return Batch2PermSpy::$defaultAllow;
}
function csrf_token() { return 'csrf_test_name'; }
function csrf_hash() { return 'fixed_csrf_hash_for_batch2'; }
function csrf_header() { return 'X-CSRF-TOKEN'; }
function csrf_field() { return '<input type="hidden" name="csrf_test_name" value="fixed_csrf_hash_for_batch2">'; }

require $_BATCH2_ROOT . '/system/Test/bootstrap.php';
helper(['url', 'form', 'settings', 'navigation']);

$session = new class {
    public array $store = ['user_id' => 1, 'active_clinic_id' => 7, 'global_mode' => false, 'is_impersonating' => false];
    public function get($k = null) { return $k === null ? $this->store : ($this->store[$k] ?? null); }
    public function set($k, $v = null) {
        if (is_array($k)) { foreach ($k as $kk => $vv) $this->store[$kk] = $vv; }
        else { $this->store[$k] = $v; }
    }
    public function getFlashdata($k = null) { return null; }
};
\Config\Services::injectMock('session', $session);
\Config\Services::injectMock('settings', new class {
    public function get($k, $d = null) { return ['currency' => 'ILS', 'currency_position' => 'before', 'timezone' => 'Asia/Hebron', 'date_format' => 'Y-m-d', 'time_format' => '24'][$k] ?? $d; }
    public function getCurrencySymbol() { return '₪'; }
    public function formatCurrency($a, $s = true) { return ($s ? '₪' : '') . number_format((float)$a, 2); }
    public function formatDate($d, $f = null) { return (string)$d; }
    public function formatTime($t, $f = null) { return (string)$t; }
    public function formatDateTime($dt, $df = null, $tf = null) { return (string)$dt; }
    public function getClinicInfo() { return ['id' => 7, 'name' => 'Batch2 Clinic']; }
    public function getBookingChairNames() { return ['Doctor 1']; }
    public function getAppointmentDuration() { return 30; }
    public function getWorkingHours() { return ['start' => '09:00', 'end' => '17:00', 'days' => ['monday']]; }
});
PHP;
    }

    private function sqliteSchemaHelper(): string
    {
        return <<<'PHP'
$setupPermDb = static function (?array $grants = null): \CodeIgniter\Database\SQLite3\Connection {
    $db = \Config\Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
    $db->initialize();
    if ($db->connID instanceof \SQLite3) {
        $db->connID->createFunction('NOW', static fn (): string => '2026-12-06 12:00:00', 0);
    }
    foreach ([
        'users (id INTEGER PRIMARY KEY, active INTEGER)',
        'clinics (id INTEGER PRIMARY KEY, status TEXT)',
        'roles (id INTEGER PRIMARY KEY, clinic_id INTEGER NULL, is_active INTEGER, slug TEXT, name TEXT)',
        'permissions (id INTEGER PRIMARY KEY, module TEXT, action TEXT, sort_order INTEGER DEFAULT 0)',
        'role_permissions (id INTEGER PRIMARY KEY, role_id INTEGER, permission_id INTEGER, granted INTEGER)',
        'clinic_users (id INTEGER PRIMARY KEY, user_id INTEGER, clinic_id INTEGER, role_id INTEGER NULL, status TEXT)',
        'user_roles (id INTEGER PRIMARY KEY, user_id INTEGER, role_id INTEGER, is_active INTEGER, expires_at TEXT NULL)',
    ] as $def) {
        $db->query('CREATE TABLE ' . $def);
    }
    $db->query('INSERT INTO users VALUES (1, 1), (2, 1)');
    $db->query("INSERT INTO clinics VALUES (7, 'active'), (8, 'active')");
    $db->query("INSERT INTO roles VALUES (3, 7, 1, 'manager', 'Manager'), (4, 7, 1, 'denied', 'Denied'), (5, 8, 1, 'manager', 'Manager 8')");
    $mods = [
        ['dashboard', 'view'], ['patients', 'view'], ['patients', 'edit'], ['patients', 'create'],
        ['appointments', 'view'], ['appointments', 'edit'], ['appointments', 'create'],
        ['examinations', 'view'], ['examinations', 'create'],
        ['treatments', 'view'], ['treatments', 'create'],
        ['prescriptions', 'view'], ['prescriptions', 'create'],
        ['finance', 'view'], ['finance', 'edit'], ['finance', 'create'],
        ['reports', 'view'], ['inventory', 'view'], ['users', 'view'], ['users', 'roles'], ['activity_log', 'view'], ['settings', 'view'],
        ['users', 'create'], ['patients', 'delete'], ['finance', 'delete'], ['finance', 'reports'],
    ];
    foreach ($mods as $i => [$m, $a]) {
        $pid = $i + 1;
        $db->query("INSERT INTO permissions (id, module, action, sort_order) VALUES (?, ?, ?, ?)", [$pid, $m, $a, $pid]);
        if ($grants === null || !empty($grants[$m . '.' . $a])) {
            $db->query("INSERT INTO role_permissions (role_id, permission_id, granted) VALUES (3, ?, 1)", [$pid]);
        }
        $db->query("INSERT INTO role_permissions (role_id, permission_id, granted) VALUES (5, ?, 1)", [$pid]);
    }
    $db->query("INSERT INTO clinic_users (id, user_id, clinic_id, role_id, status) VALUES (1, 1, 7, 3, 'active'), (2, 2, 7, 4, 'active'), (3, 2, 8, 5, 'active')");
    return $db;
};
$injectDb = static function (?\CodeIgniter\Database\BaseConnection $db): void {
    $prop = new \ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances');
    $instances = $prop->getValue();
    if ($db === null) { unset($instances['tests']); } else { $instances['tests'] = $db; }
    $prop->setValue(null, $instances);
};
$makeCtrl = static function (): \App\Controllers\BaseController {
    return new class extends \App\Controllers\BaseController {
        protected function isLoggedIn() { return false; }
        public function renderView(string $name, array $data = []): string { return $this->view($name, $data); }
    };
};
PHP;
    }

    private function renderPatientShowCounts(int $rows): array
    {
        $cli = '$_ROWS = ' . $rows . ";\n" . $this->commonBootstrapPreamble() . $this->sqliteSchemaHelper() . <<<'PHP'
$appConfig = new \Config\App();
$req = new \CodeIgniter\HTTP\IncomingRequest($appConfig, new \CodeIgniter\HTTP\SiteURI($appConfig, 'patient/1'), null, new \CodeIgniter\HTTP\UserAgent());
$req->setLocale('en');
\Config\Services::injectMock('request', $req);

$finances = [];
$treatments = [];
for ($i = 1; $i <= $_ROWS; $i++) {
    $finances[] = [
        'id' => $i, 'transaction_id' => 'INV-' . $i, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
        'amount' => 100.0, 'total_amount' => 100.0, 'amount_paid' => 20.0, 'balance_due' => 80.0,
        'payment_status' => 'partial', 'payment_method' => 'cash', 'transaction_date' => '2026-12-06',
        'description' => 'Item ' . $i, 'service_type' => 'treatment',
    ];
    $treatments[] = [
        'id' => $i, 'treatment_id' => 'TR-' . $i, 'treatment_name' => 'Filling ' . $i,
        'treatment_type' => 'restorative', 'tooth_number' => '11', 'cost' => 100.0,
        'status' => 'active', 'start_date' => '2026-12-06', 'doctor_first_name' => 'Dr', 'doctor_last_name' => 'QA',
    ];
}
$data = [
    'locale' => 'en', 'is_rtl' => false,
    'clinic' => ['id' => 7, 'name' => 'Batch2 Clinic'],
    'user' => (object)['id' => 1, 'first_name' => 'Dr', 'last_name' => 'QA', 'email' => 'qa@example.test'],
    'user_memberships' => [['clinic_id' => 7, 'clinic_name' => 'Batch2 Clinic']],
    'is_super_admin' => false, 'global_mode' => false,
    'validation' => \Config\Services::validation(),
    'title' => 'Patient Details',
    'patient' => [
        'id' => 1, 'patient_id' => 'P-001', 'first_name' => 'Amal', 'last_name' => 'QA',
        'gender' => 'female', 'status' => 'active', 'phone' => '0599000001', 'email' => '',
        'city' => 'Ramallah', 'date_of_birth' => '1990-01-01', 'created_at' => '2026-01-01 10:00:00',
        'medical_history' => '', 'allergies' => '', 'notes' => '',
    ],
    'workspace_history' => [
        'limit' => 100,
        'query' => ['q' => '', 'start' => null, 'end' => null],
        'pages' => [
            'timeline' => ['items' => [], 'next' => null],
            'examinations' => ['items' => [], 'next' => null],
            'appointments' => ['items' => [], 'next' => null],
            'treatments' => ['items' => array_map(static fn($t) => ['event_type' => 'treatment', 'id' => $t['id'], 'event_at' => '2026-12-06 10:00:00', 'source_rank' => 1, 'source_order' => $t['id']], $treatments), 'next' => null],
        ],
        'rows' => [
            'timeline' => ['examinations' => [], 'appointments' => [], 'treatments' => $treatments, 'prescriptions' => [], 'finances' => $finances, 'finance_settlements' => [], 'attachments' => [], 'contracts' => [], 'odontogram_snapshots' => []],
            'examinations' => ['examinations' => []],
            'appointments' => ['appointments' => []],
            'treatments' => ['treatments' => $treatments],
        ],
        'summary' => [
            'counts' => ['timeline' => $_ROWS * 2, 'examinations' => 0, 'appointments' => 0, 'treatments' => $_ROWS, 'prescriptions' => 0, 'finances' => $_ROWS],
            'next_appointment' => null, 'latest' => [], 'active_treatments' => $_ROWS,
            'clinical_billing' => ['open_count' => 0, 'open_amount' => 0, 'paid_count' => 0, 'unpaid_count' => 0],
        ],
        'same_day' => [],
    ],
    'examinations' => [], 'appointments' => [], 'finances' => $finances, 'finance_settlements' => [],
    'patient_account' => ['open' => $_ROWS, 'eligible' => array_fill_keys(array_column($finances, 'id'), '80.00 ILS')],
    'money_trail' => ['has_records' => true, 'summary' => ['provider_currency_summary' => \App\Services\ProviderCurrencySummary::summarize([])]],
    'odontogram' => [], 'odontogram_stats' => ['healthy_count' => 32, 'treated_count' => 0, 'needs_treatment_count' => 0],
    'treatments' => $treatments, 'prescriptions' => [],
    'attachments_enabled' => true, 'attachments' => [], 'attachments_storage_usage_bytes' => 0,
    'attachments_storage_limit_gb' => 1, 'attachments_max_file_mb' => 10, 'attachment_category_options' => [],
    'patient_command_treatment_types' => [], 'patient_command_chair_options' => ['Doctor 1'],
    'patient_command_base_currency' => 'ILS', 'patient_command_currency_options' => ['ILS'],
    'patient_command_inventory_items' => [], 'patient_command_clinic_providers' => [],
    'patient_command_clinical_charge_lines' => [], 'patient_command_liquidity_account_options' => [],
    'latest_imaging_attachment' => null, 'latest_imaging_preview_src' => null,
    'contracts_enabled' => false, 'contracts' => [], 'odontogram_snapshots' => [],
    'patient_whatsapp' => ['wa_number' => '970599000001', 'resolution_status' => 'verified', 'verified_at' => '2026-12-01 10:00:00'],
    'patient_whatsapp_optout' => null, 'return_to' => null, 'loadSelect2' => false,
];

$db = $setupPermDb();
$injectDb($db);
$permQueries = [];
$ionUsersQueries = [];
$listener = static function ($q) use (&$permQueries, &$ionUsersQueries): void {
    $sql = (string) $q->getQuery();
    if (preg_match('/clinic_users|role_permissions|user_roles|roles/i', $sql)) {
        $permQueries[] = $sql;
    }
    if (preg_match('/FROM\s+[`"]?users[`"]?\s+WHERE\s+[`"]?id[`"]?\s*=/i', $sql)) {
        $ionUsersQueries[] = $sql;
    }
};
\CodeIgniter\Events\Events::on('DBQuery', $listener);
try {
    $r = \Config\Services::renderer($_BATCH2_APP . '/Views/', null, false);
    \Config\Services::injectMock('renderer', $r);
    $html = $makeCtrl()->renderView('patient/show', $data);
} finally {
    \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
    $injectDb(null);
    $db->close();
}
echo json_encode([
    'permQueryCount' => count($permQueries),
    'ionUsersCount' => count($ionUsersQueries),
    'hasRecordPayment' => str_contains($html, 'record-payment'),
    'payLinks' => substr_count($html, 'data-ledger-action="pay"'),
]);
PHP;
        return $this->runCliScript($cli);
    }

    public function testPatientShowPermissionScalingAndContextInvalidation(): void
    {
        $res2 = $this->renderPatientShowCounts(2);
        $res25 = $this->renderPatientShowCounts(25);
        $this->assertArrayHasKey('permQueryCount', $res2, 'Unexpected CLI payload: ' . json_encode($res2));
        $this->assertArrayHasKey('permQueryCount', $res25, 'Unexpected CLI payload: ' . json_encode($res25));
        $this->assertGreaterThan(0, $res2['permQueryCount']);
        $this->assertLessThanOrEqual(2, $res2['permQueryCount'], 'Tenant patient/show must execute <= 2 permission SQL queries (N=2).');
        $this->assertLessThanOrEqual(2, $res25['permQueryCount'], 'Tenant patient/show must execute <= 2 permission SQL queries (N=25).');
        $this->assertSame($res2['permQueryCount'], $res25['permQueryCount'], 'Permission SQL query count must not scale with row count N.');
        $this->assertSame(0, $res2['ionUsersCount']);
        $this->assertSame(0, $res25['ionUsersCount']);
        $this->assertTrue($res2['hasRecordPayment']);
        $this->assertTrue($res25['hasRecordPayment']);
        $this->assertSame(2, $res2['payLinks']);
        $this->assertSame(25, $res25['payLinks']);

        $cli = $this->commonBootstrapPreamble() . $this->sqliteSchemaHelper() . <<<'PHP'
// Context invalidation test on ONE shared renderer via explicit BaseController::view()
$db = $setupPermDb();
// The final context needs an actual platform operator and a visit bound to the target clinic.
$db->query('INSERT INTO users VALUES (3, 1)');
$db->query("INSERT INTO roles VALUES (6, NULL, 1, 'super_admin', 'Platform admin')");
$db->query('INSERT INTO user_roles VALUES (1, 3, 6, 1, NULL)');
$injectDb($db);
$sharedRenderer = \Config\Services::renderer($_BATCH2_APP . '/Views/', null, false);
\Config\Services::injectMock('renderer', $sharedRenderer);
$ctrl = $makeCtrl();
$partialData = [
    'clinic' => ['id' => 7, 'name' => 'Batch2 Clinic'],
    'isRtl' => false, 'outstandingBalance' => 100.0, 'totalCharges' => 100.0,
    'totalCollected' => 0.0, 'totalRefunded' => 0.0,
    'patientContextReturnTo' => 'patient/1',
    'money_trail' => ['has_records' => false, 'summary' => ['provider_currency_summary' => \App\Services\ProviderCurrencySummary::summarize([])]],
    'financialLedgerRows' => [[
        'row_kind' => 'finance', 'row_id' => 'f-1', 'finance_id' => 1,
        'document_date' => '2026-12-06', 'document_date_iso' => '2026-12-06',
        'record_label' => 'Invoice', 'record_note' => 'Note', 'reference' => 'INV-1',
        'amount' => 100.0, 'method_label' => 'Cash', 'status_label' => 'Partial',
        'status_key' => 'partial', 'can_pay' => true,
        'action_url' => '/finance/1', 'clinical_sources' => [], 'provider_payouts' => [],
    ]],
];

$contexts = [
    ['user_id' => 1, 'active_clinic_id' => 7, 'global_mode' => false, 'is_impersonating' => false],
    ['user_id' => 2, 'active_clinic_id' => 7, 'global_mode' => false, 'is_impersonating' => false],
    ['user_id' => 2, 'active_clinic_id' => 8, 'global_mode' => false, 'is_impersonating' => false],
    ['user_id' => 2, 'active_clinic_id' => 8, 'global_mode' => true, 'is_impersonating' => false],
    ['user_id' => 3, 'active_clinic_id' => 8, 'global_mode' => false, 'is_impersonating' => true,
        'impersonated_clinic_id' => 8, 'impersonation_visit' => \App\Libraries\ImpersonationVisit::create(3, 8)],
];
$ctxResults = [];
try {
    foreach ($contexts as $idx => $ctx) {
        $session->set($ctx);
        $qCount = 0;
        $listener = static function ($q) use (&$qCount): void {
            if (preg_match('/clinic_users|role_permissions|user_roles|roles/i', (string) $q->getQuery())) {
                $qCount++;
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery', $listener);
        try {
            $html = $ctrl->renderView('patient/partials/workspace_finances', $partialData);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
        }
        $ctxResults[] = [
            'idx' => $idx,
            'calls' => $qCount,
            'hasPay' => str_contains($html, 'record-payment'),
            'hasCreate' => str_contains($html, 'patientChargeDrawer'),
        ];
    }
} finally {
    $injectDb(null);
    $db->close();
}

echo json_encode(['ctxResults' => $ctxResults]);
PHP;

        $res = $this->runCliScript($cli);
        $this->assertArrayHasKey('ctxResults', $res);
        $expectedAllows = [true, false, true, false, true];
        foreach ($res['ctxResults'] as $idx => $ctxRow) {
            $this->assertGreaterThan(0, $ctxRow['calls'], "Context switch #{$idx} must query fresh DB authority.");
            $this->assertLessThanOrEqual(2, $ctxRow['calls'], "Context switch #{$idx} must execute <= 2 permission queries.");
            $this->assertSame($expectedAllows[$idx], $ctxRow['hasPay'], "Context switch #{$idx} finance.edit mismatch.");
            $this->assertSame($expectedAllows[$idx], $ctxRow['hasCreate'], "Context switch #{$idx} finance.create mismatch.");
        }
    }

    public function testFinanceShowAndDoctorDayboardScaling(): void
    {
        $cli = $this->commonBootstrapPreamble() . $this->sqliteSchemaHelper() . <<<'PHP'
$appConfig = new \Config\App();
$req = new \CodeIgniter\HTTP\IncomingRequest($appConfig, new \CodeIgniter\HTTP\SiteURI($appConfig, 'finance/1'), null, new \CodeIgniter\HTTP\UserAgent());
$req->setLocale('en');
\Config\Services::injectMock('request', $req);

$makeFinanceData = static function (int $rows): array {
    $payments = [];
    $payouts = [];
    for ($i = 1; $i <= $rows; $i++) {
        $payments[] = [
            'id' => $i, 'payment_date' => '2026-12-06', 'type' => 'payment',
            'payment_method' => 'cash', 'creator_first_name' => 'Dr', 'creator_last_name' => 'QA',
            'currency' => 'ILS', 'exchange_rate' => 1, 'amount_original' => 10.0, 'amount' => 10.0, 'notes' => 'P' . $i,
        ];
        $payouts[] = [
            'id' => $i, 'provider_type' => 'user', 'provider_user_id' => 5,
            'provider_name_snapshot' => 'Dr QA', 'split_mode' => 'percent', 'split_value' => 40,
            'provider_share_amount' => 40.0, 'provider_paid_amount' => 0.0, 'provider_balance_due' => 40.0,
            'status' => 'unpaid', 'currency' => 'ILS', 'notes' => '', 'payments' => [],
        ];
    }
    return [
        'locale' => 'en', 'is_rtl' => false,
        'clinic' => ['id' => 7, 'name' => 'Batch2 Clinic'],
        'user' => (object)['id' => 1, 'first_name' => 'Dr', 'last_name' => 'QA', 'email' => 'qa@example.test'],
        'user_memberships' => [['clinic_id' => 7, 'clinic_name' => 'Batch2 Clinic']],
        'is_super_admin' => false, 'global_mode' => false,
        'validation' => \Config\Services::validation(),
        'title' => 'Finance Details',
        'finance' => [
            'id' => 1, 'transaction_id' => 'INV-1', 'transaction_type' => 'invoice', 'service_type' => 'treatment',
            'amount' => 500.0, 'discount_amount' => 0.0, 'tax_percentage' => 0.0, 'tax_amount' => 0.0,
            'total_amount' => 500.0, 'amount_paid' => 100.0, 'balance_due' => 400.0, 'currency' => 'ILS',
            'payment_status' => 'partial', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'transaction_date' => '2026-12-06', 'created_at' => '2026-12-06 10:00:00',
            'patient_id' => 1, 'first_name' => 'Amal', 'last_name' => 'QA', 'patient_number' => 'P-1',
            'patient_phone' => '0599000001', 'creator_first_name' => 'Dr', 'creator_last_name' => 'QA',
        ],
        'payments' => $payments,
        'provider_payouts' => $payouts,
        'provider_payout_summary' => \App\Services\ProviderCurrencySummary::summarize($payouts),
        'provider_payout_payment_history' => [],
        'paid_total' => 100.0,
        'refundable_cash' => 400.0,
        'patient' => ['id' => 1, 'patient_id' => 'P-1', 'first_name' => 'Amal', 'last_name' => 'QA', 'phone' => '0599000001'],
        'supplier' => null,
        'examination' => null,
        'check_attachment' => null,
        'finance_attachment' => null,
        'billed_clinical_charge_lines' => [],
        'billed_inventory_usage_rows' => [],
        'supports_payment_exchange_fields' => false,
        'base_currency' => 'ILS',
        'currency_options' => ['ILS'],
        'liquidity_account_options' => ['safe_cash' => 'Safe Cash'],
        'check_outgoing_liquidity_options' => ['bank' => 'Bank'],
        'return_to' => null,
    ];
};

$makeDayboardData = static function (int $rows): array {
    $providers = [];
    $appts = [];
    for ($i = 1; $i <= $rows; $i++) {
        $providers[] = ['user_id' => 100 + $i, 'name' => 'Doctor ' . $i];
        $appts[] = [
            'id' => $i, 'appointment_date' => '2026-12-06', 'appointment_time' => '10:00:00',
            'duration' => 30, 'status' => 'scheduled', 'first_name' => 'Pat', 'last_name' => (string)$i,
            'phone' => '0599000' . $i, 'provider_user_id' => null, 'chair_name' => 'Legacy',
        ];
    }
    return [
        'clinic' => ['id' => 7, 'name' => 'Batch2 Clinic'],
        'selected_date' => '2026-12-06',
        'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => $providers, 'rooms' => []],
        'appointments' => $appts,
    ];
};

$db = $setupPermDb();
$injectDb($db);
$ctrl = $makeCtrl();
$countPermQueries = static function (string $viewName, array $vData) use ($ctrl, $_BATCH2_APP): int {
    \Config\Services::injectMock('renderer', \Config\Services::renderer($_BATCH2_APP . '/Views/', null, false));
    $count = 0;
    $listener = static function ($q) use (&$count): void {
        if (preg_match('/clinic_users|role_permissions|user_roles|roles/i', (string) $q->getQuery())) {
            $count++;
        }
    };
    \CodeIgniter\Events\Events::on('DBQuery', $listener);
    try {
        $ctrl->renderView($viewName, $vData);
    } finally {
        \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
    }
    return $count;
};

try {
    $finQ2 = $countPermQueries('finance/show', $makeFinanceData(2));
    $finQ20 = $countPermQueries('finance/show', $makeFinanceData(20));
    $dayQ2 = $countPermQueries('appointment/partials/doctor_dayboard', $makeDayboardData(2));
    $dayQ20 = $countPermQueries('appointment/partials/doctor_dayboard', $makeDayboardData(20));
} finally {
    $injectDb(null);
    $db->close();
}

echo json_encode([
    'finQ2' => $finQ2, 'finQ20' => $finQ20,
    'dayQ2' => $dayQ2, 'dayQ20' => $dayQ20,
]);
PHP;

        $res = $this->runCliScript($cli);
        $this->assertGreaterThan(0, $res['finQ2']);
        $this->assertLessThanOrEqual(2, $res['finQ2']);
        $this->assertSame($res['finQ2'], $res['finQ20'], 'finance/show permission SQL queries must stay constant as payouts/payments scale.');
        $this->assertGreaterThan(0, $res['dayQ2']);
        $this->assertLessThanOrEqual(2, $res['dayQ2']);
        $this->assertSame($res['dayQ2'], $res['dayQ20'], 'doctor_dayboard permission SQL queries must stay constant as doctors/visits scale.');
    }

    private function renderParityCase(string $loc, bool $defaultAllow, array $map, bool $unmemoized): array
    {
        $cli = '$_LOC = ' . var_export($loc, true) . ";\n"
            . '$_ALLOW = ' . ($defaultAllow ? 'true' : 'false') . ";\n"
            . '$_MAP = ' . var_export($map, true) . ";\n"
            . '$_UNMEMO = ' . ($unmemoized ? 'true' : 'false') . ";\n"
            . $this->commonBootstrapPreamble() . $this->sqliteSchemaHelper() . <<<'PHP'
$appConfig = new \Config\App();
$req = new \CodeIgniter\HTTP\IncomingRequest($appConfig, new \CodeIgniter\HTTP\SiteURI($appConfig, 'patient/1'), null, new \CodeIgniter\HTTP\UserAgent());
$req->setLocale($_LOC);
\Config\Services::injectMock('request', $req);

Batch2PermSpy::reset($_ALLOW, $_MAP);
$common = [
    'locale' => $_LOC, 'is_rtl' => ($_LOC === 'ar'),
    'clinic' => ['id' => 7, 'name' => 'Parity Clinic'],
    'user' => (object)['id' => 1, 'first_name' => 'Dr', 'last_name' => 'P', 'email' => 'p@example.test'],
    'user_memberships' => [['clinic_id' => 7, 'clinic_name' => 'Parity Clinic']],
    'is_super_admin' => false, 'global_mode' => false,
    'validation' => \Config\Services::validation(),
];

$patientData = $common + [
    'title' => 'Patient Details',
    'patient' => [
        'id' => 1, 'patient_id' => 'P-001', 'first_name' => 'Amal', 'last_name' => 'QA',
        'gender' => 'female', 'status' => 'active', 'phone' => '0599000001', 'email' => '',
        'city' => 'Ramallah', 'date_of_birth' => '1990-01-01', 'created_at' => '2026-01-01 10:00:00',
        'medical_history' => '', 'allergies' => '', 'notes' => '',
    ],
    'workspace_history' => [
        'limit' => 100,
        'query' => ['q' => '', 'start' => null, 'end' => null],
        'pages' => ['timeline' => ['items' => [], 'next' => null], 'examinations' => ['items' => [], 'next' => null], 'appointments' => ['items' => [], 'next' => null], 'treatments' => ['items' => [['event_type' => 'treatment', 'id' => 1, 'event_at' => '2026-12-06 10:00:00', 'source_rank' => 1, 'source_order' => 1]], 'next' => null]],
        'rows' => [
            'timeline' => ['examinations' => [], 'appointments' => [], 'treatments' => [['id' => 1, 'treatment_id' => 'TR-1', 'treatment_name' => 'F1', 'treatment_type' => 'restorative', 'tooth_number' => '11', 'cost' => 100.0, 'status' => 'active', 'start_date' => '2026-12-06']], 'prescriptions' => [], 'finances' => [['id' => 1, 'transaction_id' => 'INV-1', 'transaction_type' => 'invoice', 'amount' => 100.0, 'total_amount' => 100.0, 'amount_paid' => 20.0, 'balance_due' => 80.0, 'payment_status' => 'partial', 'payment_method' => 'cash', 'transaction_date' => '2026-12-06']], 'finance_settlements' => [], 'attachments' => [], 'contracts' => [], 'odontogram_snapshots' => []],
            'examinations' => ['examinations' => []], 'appointments' => ['appointments' => []],
            'treatments' => ['treatments' => [['id' => 1, 'treatment_id' => 'TR-1', 'treatment_name' => 'F1', 'treatment_type' => 'restorative', 'tooth_number' => '11', 'cost' => 100.0, 'status' => 'active', 'start_date' => '2026-12-06']]],
        ],
        'summary' => ['counts' => ['timeline' => 2, 'examinations' => 0, 'appointments' => 0, 'treatments' => 1, 'prescriptions' => 0, 'finances' => 1], 'next_appointment' => null, 'latest' => [], 'active_treatments' => 1, 'clinical_billing' => ['open_count' => 0, 'open_amount' => 0, 'paid_count' => 0, 'unpaid_count' => 0]],
        'same_day' => [],
    ],
    'examinations' => [], 'appointments' => [],
    'patient_account' => ['open' => 1, 'eligible' => [1 => '80.00 ILS']],
    'finances' => [['id' => 1, 'transaction_id' => 'INV-1', 'transaction_type' => 'invoice', 'booked_currency' => 'ILS', 'amount' => 100.0, 'total_amount' => 100.0, 'amount_paid' => 20.0, 'balance_due' => 80.0, 'payment_status' => 'partial', 'payment_method' => 'cash', 'transaction_date' => '2026-12-06']],
    'finance_settlements' => [],
    'money_trail' => ['has_records' => true, 'summary' => ['provider_currency_summary' => \App\Services\ProviderCurrencySummary::summarize([])]],
    'odontogram' => [], 'odontogram_stats' => ['healthy_count' => 32, 'treated_count' => 0, 'needs_treatment_count' => 0],
    'treatments' => [['id' => 1, 'treatment_id' => 'TR-1', 'treatment_name' => 'F1', 'treatment_type' => 'restorative', 'tooth_number' => '11', 'cost' => 100.0, 'status' => 'active', 'start_date' => '2026-12-06']],
    'prescriptions' => [], 'attachments_enabled' => true, 'attachments' => [], 'attachments_storage_usage_bytes' => 0,
    'attachments_storage_limit_gb' => 1, 'attachments_max_file_mb' => 10, 'attachment_category_options' => [],
    'patient_command_treatment_types' => [], 'patient_command_chair_options' => ['Doctor 1'],
    'patient_command_base_currency' => 'ILS', 'patient_command_currency_options' => ['ILS'],
    'patient_command_inventory_items' => [], 'patient_command_clinic_providers' => [],
    'patient_command_clinical_charge_lines' => [], 'patient_command_liquidity_account_options' => [],
    'latest_imaging_attachment' => null, 'latest_imaging_preview_src' => null,
    'contracts_enabled' => false, 'contracts' => [], 'odontogram_snapshots' => [],
    'patient_whatsapp' => null, 'patient_whatsapp_optout' => null, 'return_to' => null, 'loadSelect2' => false,
];

$finShowData = $common + [
    'title' => 'Finance Details',
    'finance' => [
        'id' => 1, 'transaction_id' => 'INV-1', 'transaction_type' => 'invoice', 'service_type' => 'treatment',
        'amount' => 500.0, 'discount_amount' => 0.0, 'tax_percentage' => 0.0, 'tax_amount' => 0.0,
        'total_amount' => 500.0, 'amount_paid' => 100.0, 'balance_due' => 400.0, 'currency' => 'ILS',
        'payment_status' => 'partial', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
        'transaction_date' => '2026-12-06', 'created_at' => '2026-12-06 10:00:00',
        'patient_id' => 1, 'first_name' => 'Amal', 'last_name' => 'QA', 'patient_number' => 'P-1',
        'patient_phone' => '0599000001', 'creator_first_name' => 'Dr', 'creator_last_name' => 'QA',
    ],
    'payments' => [['id' => 1, 'payment_date' => '2026-12-06', 'type' => 'payment', 'payment_method' => 'cash', 'creator_first_name' => 'Dr', 'creator_last_name' => 'QA', 'currency' => 'ILS', 'exchange_rate' => 1, 'amount_original' => 100.0, 'amount' => 100.0, 'notes' => 'N1']],
    'provider_payouts' => [['id' => 1, 'provider_type' => 'user', 'provider_user_id' => 5, 'provider_name_snapshot' => 'Dr QA', 'split_mode' => 'percent', 'split_value' => 40, 'provider_share_amount' => 40.0, 'provider_paid_amount' => 0.0, 'provider_balance_due' => 40.0, 'status' => 'unpaid', 'currency' => 'ILS', 'notes' => '', 'payments' => []]],
    'provider_payout_summary' => \App\Services\ProviderCurrencySummary::summarize([['id' => 1, 'provider_type' => 'user', 'provider_user_id' => 5, 'provider_name_snapshot' => 'Dr QA', 'split_mode' => 'percent', 'split_value' => 40, 'provider_share_amount' => 40.0, 'provider_paid_amount' => 0.0, 'provider_balance_due' => 40.0, 'status' => 'unpaid', 'currency' => 'ILS', 'notes' => '', 'payments' => []]]),
    'provider_payout_payment_history' => [], 'paid_total' => 100.0, 'refundable_cash' => 100.0,
    'booked_unit' => 'ILS', 'can_reverse' => true,
    'patient' => ['id' => 1, 'patient_id' => 'P-1', 'first_name' => 'Amal', 'last_name' => 'QA', 'phone' => '0599000001'],
    'supplier' => null, 'examination' => null, 'check_attachment' => null, 'finance_attachment' => null,
    'billed_clinical_charge_lines' => [], 'billed_inventory_usage_rows' => [],
    'supports_payment_exchange_fields' => false, 'base_currency' => 'ILS', 'currency_options' => ['ILS'],
    'liquidity_account_options' => ['safe_cash' => 'Safe Cash'], 'check_outgoing_liquidity_options' => ['bank' => 'Bank'], 'return_to' => null,
];

// Keep receipt eligibility identical across roles so the view must still check finance.edit.
$finShowData['payments'][0]['booked_unit'] = 'ILS';
$finShowData['reversible'] = \App\Models\FinancePaymentModel::reversibleReceipts($finShowData['payments'], $finShowData['paid_total']);
$finShowData['voidable'] = $finShowData['reversible'];

$dayboardData = [
    'selected_date' => '2026-12-06',
    'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => [['user_id' => 101, 'name' => 'Doctor 1']], 'rooms' => []],
    'appointments' => [['id' => 1, 'appointment_date' => '2026-12-06', 'appointment_time' => '10:00:00', 'duration' => 30, 'status' => 'scheduled', 'first_name' => 'Pat', 'last_name' => '1', 'phone' => '05990001', 'provider_user_id' => null, 'chair_name' => 'Legacy']],
];

$finIndexData = $common + [
    'title' => 'Finance Management', 'finances' => [], 'can_access_finance_reports' => $_ALLOW,
    'disableDataTables' => true, 'currency_position' => 'before', 'currency_symbol' => '₪',
    'patients' => [], 'clinic_providers' => [], 'loadSelect2' => true, 'base_currency' => 'ILS',
    'currency_options' => ['ILS'], 'liquidity_account_options' => ['safe_cash' => 'Safe Cash'],
    'check_outgoing_liquidity_options' => ['bank' => 'Bank'], 'expense_category_options' => ['supplies' => 'Supplies'],
    'supplier_directory' => [], 'selected_supplier_id' => 0,
];

$norm = static fn(string $html): string => preg_replace(
    ['/(name="(?:checkout_request_key|request_key)" value=")[a-f0-9]{48}"/',
        '/(name="print_request" value=")[a-f0-9]{32}"/', '/finance-calc\.js\?v=\d+/'],
    ['$1FIXED_KEY"', '$1FIXED_KEY"', 'finance-calc.js?v=FIXED_TS'],
    $html
);
// Only the controller opens a render-bound permission scope. A raw render uses has_permission().
$db = $setupPermDb($_ALLOW ? null : $_MAP);
$injectDb($db);
$ctrl = $makeCtrl();

$hashes = [];
$flags = [];
$usedFallback = [];
foreach ([
    'patient_show' => ['patient/show', $patientData],
    'finance_show' => ['finance/show', $finShowData],
    'doctor_dayboard' => ['appointment/partials/doctor_dayboard', $dayboardData],
    'finance_index' => ['finance/index', $finIndexData],
] as $k => [$viewName, $vData]) {
    $r = \Config\Services::renderer($_BATCH2_APP . '/Views/', null, false);
    \Config\Services::injectMock('renderer', $r);
    Batch2PermSpy::$counts = [];
    $html = $norm($_UNMEMO ? $r->setData($vData)->render($viewName) : $ctrl->renderView($viewName, $vData));
    $usedFallback[$k] = Batch2PermSpy::$counts !== [];
    $hashes[$k] = hash('sha256', $html);
    if ($k === 'patient_show') {
        $flags['hasRecordPayment'] = str_contains($html, 'record-payment');
        $flags['hasEditPatient'] = str_contains($html, 'patientProfileEditDrawer');
    } elseif ($k === 'finance_show') {
        $flags['hasVoidPayment'] = preg_match('/<button\b[^>]*\bdata-finance-void-payment="\d+"/', $html) === 1;
    } elseif ($k === 'doctor_dayboard') {
        $flags['hasDayboardReassign'] = str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'appointment/1/edit');
    }
}
$injectDb(null);
$db->close();
echo json_encode(compact('hashes', 'flags', 'usedFallback'));
PHP;
        return $this->runCliScript($cli);
    }

    public function testAllowedAndDeniedRoleHtmlParityEnAndAr(): void
    {
        $roles = [
            'allowed' => ['default' => true, 'map' => []],
            'denied_partial' => ['default' => false, 'map' => [
                'dashboard.view' => true, 'patients.view' => true, 'appointments.view' => true,
                'finance.view' => true, 'treatments.view' => true, 'examinations.view' => true,
            ]],
        ];

        foreach (['en', 'ar'] as $loc) {
            foreach ($roles as $rName => $rCfg) {
                $memo = $this->renderParityCase($loc, $rCfg['default'], $rCfg['map'], false);
                $unmemo = $this->renderParityCase($loc, $rCfg['default'], $rCfg['map'], true);
                $this->assertArrayHasKey('hashes', $memo);
                $this->assertArrayHasKey('hashes', $unmemo);
                $this->assertSame(array_fill_keys(array_keys($memo['hashes']), false), $memo['usedFallback']);
                $this->assertSame(array_fill_keys(array_keys($unmemo['hashes']), true), $unmemo['usedFallback']);
                $this->assertSame($unmemo['hashes'], $memo['hashes'], "Byte-identical HTML parity failed for {$loc}/{$rName}");

                $allowed = ($rName === 'allowed');
                $this->assertSame($allowed, $memo['flags']['hasRecordPayment']);
                $this->assertSame($allowed, $memo['flags']['hasEditPatient']);
                $this->assertSame($allowed, $memo['flags']['hasVoidPayment']);
                $this->assertSame($allowed, $memo['flags']['hasDayboardReassign']);
            }
        }
    }

    public function testServerApiAndTransactionRevocationRemainFresh(): void
    {
        $db = Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
        try {
            foreach ([
                'users (id INTEGER PRIMARY KEY, active INTEGER)',
                'clinics (id INTEGER PRIMARY KEY, status TEXT)',
                'roles (id INTEGER PRIMARY KEY, clinic_id INTEGER NULL, is_active INTEGER, slug TEXT)',
                'clinic_users (id INTEGER PRIMARY KEY, user_id INTEGER, clinic_id INTEGER, role_id INTEGER NULL, status TEXT)',
            ] as $def) {
                $db->query('CREATE TABLE ' . $def);
            }
            $db->query('INSERT INTO users VALUES (1, 1)');
            $db->query("INSERT INTO clinics VALUES (7, 'active')");
            $db->query("INSERT INTO roles VALUES (3, 7, 1, 'staff')");
            $db->query("INSERT INTO clinic_users VALUES (1, 1, 7, 3, 'active')");

            $perms = new PermissionService($db);
            $roles = $this->createMock(\App\Models\RoleModel::class);
            $roles->method('hasPermission')->willReturnCallback(static fn ($roleId, $m, $a) => $roleId === 3);
            (new \ReflectionProperty(PermissionService::class, 'roleModel'))->setValue($perms, $roles);

            session()->set(['user_id' => 1, 'active_clinic_id' => 7, 'global_mode' => false, 'is_impersonating' => false]);

            // Simulate view-render memoization inside a single render
            $viewResults = [];
            $v4Can = static function (string $m, string $a) use (&$viewResults, $perms): bool {
                return $viewResults[$m . '.' . $a] ??= $perms->hasPermission(1, $m, $a);
            };
            self::assertTrue($v4Can('finance', 'edit'));

            // Revoke inside an uncommitted transaction -> canonical server + API checks immediately see revocation
            $db->transBegin();
            $db->query("UPDATE clinic_users SET status='inactive' WHERE id=1");
            self::assertFalse($perms->hasPermission(1, 'finance', 'edit'));
            ApiRuntimeContext::setUserId(1);
            ApiRuntimeContext::setClinicId(7);
            self::assertFalse($perms->hasPermission(1, 'finance', 'edit'));
            ApiRuntimeContext::clear();
            $db->transRollback();

            self::assertTrue($perms->hasPermission(1, 'finance', 'edit'));

            // Committed revocation is immediately visible on next server/API/view check
            $db->transBegin();
            $db->query('UPDATE roles SET is_active=0 WHERE id=3');
            $db->transCommit();
            self::assertFalse($perms->hasPermission(1, 'finance', 'edit'));
        } finally {
            ApiRuntimeContext::clear();
            session()->remove(['user_id', 'active_clinic_id', 'global_mode', 'is_impersonating']);
            $db->close();
        }
    }
}
