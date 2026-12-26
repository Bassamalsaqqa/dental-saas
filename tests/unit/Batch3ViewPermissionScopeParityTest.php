<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\BaseController;
use App\Libraries\ApiRuntimeContext;
use App\Libraries\ViewPermissionScope;
use App\Services\PermissionService;
use CodeIgniter\Database\SQLite3\Connection as SQLite3Connection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * Adversarial parity, lifecycle, isolation, and failover tests for Batch 3
 * ViewPermissionScope + PermissionService::createPresentationChecker().
 *
 * Uses isolated :memory: SQLite3 + subprocess harnesses; never connects to
 * business DB or modifies repository source.
 */
final class Batch3ViewPermissionScopeParityTest extends CIUnitTestCase
{
    private function runCliScript(string $phpBody): array
    {
        $script = tempnam(sys_get_temp_dir(), 'batch3_cli_');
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
            . '$_BATCH3_ROOT = ' . var_export($root, true) . ";\n"
            . '$_BATCH3_APP = ' . var_export($app, true) . ";\n"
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
define('HOMEPATH', $_BATCH3_ROOT . '/');
define('CONFIGPATH', $_BATCH3_APP . '/Config/');
define('PUBLICPATH', $_BATCH3_ROOT . '/public/');
define('APPPATH', $_BATCH3_APP . '/');
define('ROOTPATH', $_BATCH3_ROOT . '/');
define('SYSTEMPATH', $_BATCH3_ROOT . '/system/');
define('WRITEPATH', $_BATCH3_ROOT . '/writable/');

final class Batch3PermSpy {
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
    if (isset($GLOBALS['_CANONICAL_PERMS'])) {
        $uid = (int) (service('session')->get('user_id') ?? 0);
        return $GLOBALS['_CANONICAL_PERMS']->hasPermission($uid, $module, $action);
    }
    $key = $module . '.' . $action;
    Batch3PermSpy::$counts[$key] = (Batch3PermSpy::$counts[$key] ?? 0) + 1;
    if (array_key_exists($key, Batch3PermSpy::$map)) {
        return (bool) Batch3PermSpy::$map[$key];
    }
    return Batch3PermSpy::$defaultAllow;
}
function csrf_token() { return 'csrf_test_name'; }
function csrf_hash() { return 'fixed_csrf_hash_for_batch3'; }
function csrf_header() { return 'X-CSRF-TOKEN'; }
function csrf_field() { return '<input type="hidden" name="csrf_test_name" value="fixed_csrf_hash_for_batch3">'; }

require $_BATCH3_ROOT . '/system/Test/bootstrap.php';
helper(['url', 'form', 'settings', 'navigation']);

$session = new class {
    public array $store = ['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0];
    public function get($k = null) { return $k === null ? $this->store : ($this->store[$k] ?? null); }
    public function set($k, $v = null) {
        if (is_array($k)) { foreach ($k as $kk => $vv) $this->store[$kk] = $vv; }
        else { $this->store[$k] = $v; }
    }
    public function remove($k) {
        foreach ((array) $k as $key) unset($this->store[$key]);
    }
    public function getFlashdata($k = null) { return null; }
    public function getTempKeys() { return []; }
    public function setTempdata($key, $value, $ttl) { $this->store[$key] = $value; }
    public function getTempdata($key) { return $this->get($key); }
};
\Config\Services::injectMock('session', $session);
\Config\Services::injectMock('settings', new class {
    public function get($k, $d = null) { return ['currency' => 'ILS', 'currency_position' => 'before', 'timezone' => 'Asia/Hebron', 'date_format' => 'Y-m-d', 'time_format' => '24'][$k] ?? $d; }
    public function getCurrencySymbol() { return '₪'; }
    public function formatCurrency($a, $s = true) { return ($s ? '₪' : '') . number_format((float)$a, 2); }
    public function formatDate($d, $f = null) { return (string)$d; }
    public function formatTime($t, $f = null) { return (string)$t; }
    public function formatDateTime($dt, $df = null, $tf = null) { return (string)$dt; }
    public function getClinicInfo() { return ['id' => 10, 'name' => 'Batch3 Clinic']; }
    public function getBookingChairNames() { return ['Doctor 1']; }
    public function getAppointmentDuration() { return 30; }
    public function getWorkingHours() { return ['start' => '09:00', 'end' => '17:00', 'days' => ['monday']]; }
});

$createSchema = static function (\CodeIgniter\Database\SQLite3\Connection $db): void {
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
};

$injectTestsDb = static function (?\CodeIgniter\Database\BaseConnection $db): void {
    $prop = new \ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances');
    $instances = $prop->getValue();
    if ($db === null) {
        unset($instances['tests']);
    } else {
        $instances['tests'] = $db;
    }
    $prop->setValue(null, $instances);
};

$makeController = static function (): \App\Controllers\BaseController {
    return new class extends \App\Controllers\BaseController {
        protected function isLoggedIn() { return false; }
        public function renderView(string $name, array $data = [], array $options = []): string {
            return $this->view($name, $data, $options);
        }
    };
};
PHP;
    }

    public function testCanonicalSqlMatrixParityAgainstPermissionService(): void
    {
        $cli = $this->commonBootstrapPreamble() . <<<'PHP'
$db = \Config\Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
$createSchema($db);
$injectTestsDb($db);

// Users
$db->query('INSERT INTO users VALUES (1,1),(2,1),(3,0),(4,1),(5,1),(6,1),(7,1),(8,1),(9,1),(10,1)');
// Clinics
$db->query("INSERT INTO clinics VALUES (10,'active'),(20,'inactive'),(30,'active')");
// Roles
$db->query("INSERT INTO roles VALUES
    (101,10,1,'manager','Manager'),
    (102,10,1,'alias_only','Alias Only'),
    (103,10,0,'inactive_role','Inactive'),
    (104,30,1,'foreign_role','Foreign'),
    (105,NULL,1,'super_admin','Super Admin'),
    (106,10,1,'super_admin','Spoofed Super Admin'),
    (107,NULL,1,'template_role','Global Template')
");
// Permissions (note finance.read & finance.update exercise reverse aliases view/edit)
$db->query("INSERT INTO permissions (id, module, action, sort_order) VALUES
    (1,'patients','view',1),
    (2,'patients','edit',2),
    (3,'finance','read',3),
    (4,'finance','update',4),
    (5,'treatments','view',5),
    (6,'appointments','create',6),
    (7,'users','roles',7),
    (8,'reports','view',8)
");
// Role permissions
$db->query("INSERT INTO role_permissions (id, role_id, permission_id, granted) VALUES
    (1,101,1,1),(2,101,2,1),(3,101,3,1),(4,101,4,1),(5,101,5,0),(6,101,6,1),(7,101,7,1),(8,101,8,1),
    (9,102,1,0),(10,102,3,1),(11,102,4,1),
    (12,103,1,1),(13,104,1,1),(14,106,1,1),(15,107,1,1)
");
// Memberships
$db->query("INSERT INTO clinic_users (id, user_id, clinic_id, role_id, status) VALUES
    (1,1,10,101,'active'),
    (2,2,10,102,'active'),
    (3,3,10,101,'active'),
    (4,7,10,103,'active'),
    (5,7,30,104,'active'),
    (6,8,10,104,'active'),
    (7,9,10,106,'active'),
    (8,10,10,NULL,'active'),
    (9,1,20,101,'active'),
    (10,2,10,101,'inactive'),
    (11,1,30,107,'active'),
    (12,4,10,102,'active')
");
//Wait: user 2 has duplicate clinic 10 row? Let's keep unique (user, clinic) per test semantics: fix id 10 -> user 8 inactive in clinic 30
$db->query("DELETE FROM clinic_users WHERE id=10");
$db->query("INSERT INTO clinic_users (id, user_id, clinic_id, role_id, status) VALUES (10,8,30,104,'inactive')");
// Super admin user_roles
$db->query("INSERT INTO user_roles (id, user_id, role_id, is_active, expires_at) VALUES
    (1,4,105,1,NULL),
    (2,5,105,1,'2099-01-01 00:00:00'),
    (3,6,105,1,'2020-01-01 00:00:00')
");

$tmpDir = sys_get_temp_dir() . '/batch3_views_' . uniqid('', true);
mkdir($tmpDir, 0700, true);
file_put_contents($tmpDir . '/probe.php', '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $GLOBALS["_B3_RESULTS"] = []; foreach ($probes as [$m, $a]) { $GLOBALS["_B3_RESULTS"][$m . "." . $a] = $v4Can($m, $a); } ?>ok');

$renderer = \Config\Services::renderer($tmpDir . '/', null, false);
\Config\Services::injectMock('renderer', $renderer);
$ctrl = $makeController();
$perms = new \App\Services\PermissionService($db);

$probes = [
    ['patients', 'view'],
    ['patients', 'read'],
    ['patients', 'edit'],
    ['patients', 'update'],
    ['finance', 'view'],
    ['finance', 'read'],
    ['finance', 'edit'],
    ['finance', 'update'],
    ['treatments', 'view'],
    ['appointments', 'create'],
    ['users', 'roles'],
    ['nonexistent', 'view'],
    ['patients', 'bogus'],
];

$scenarios = [
    ['name' => 'tenant_manager', 'sess' => ['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 1],
    ['name' => 'alias_only_role', 'sess' => ['user_id' => 2, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 2],
    ['name' => 'inactive_user', 'sess' => ['user_id' => 3, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 3],
    ['name' => 'missing_user', 'sess' => ['user_id' => 999, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 999],
    ['name' => 'inactive_clinic', 'sess' => ['user_id' => 1, 'active_clinic_id' => 20, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 1],
    ['name' => 'deleted_clinic', 'sess' => ['user_id' => 1, 'active_clinic_id' => 999, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 1],
    ['name' => 'inactive_role', 'sess' => ['user_id' => 7, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 7],
    ['name' => 'foreign_role_in_clinic_10', 'sess' => ['user_id' => 8, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 8],
    ['name' => 'inactive_membership_clinic_30', 'sess' => ['user_id' => 8, 'active_clinic_id' => 30, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 8],
    ['name' => 'spoofed_super_admin_slug', 'sess' => ['user_id' => 9, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 9],
    ['name' => 'null_role_id', 'sess' => ['user_id' => 10, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 10],
    ['name' => 'global_template_role', 'sess' => ['user_id' => 1, 'active_clinic_id' => 30, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 1],
    ['name' => 'global_super_admin_null_exp', 'sess' => ['user_id' => 4, 'active_clinic_id' => 0, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 4],
    ['name' => 'global_super_admin_future_exp', 'sess' => ['user_id' => 5, 'active_clinic_id' => 0, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 5],
    ['name' => 'global_super_admin_expired', 'sess' => ['user_id' => 6, 'active_clinic_id' => 0, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 6],
    ['name' => 'global_non_super_admin', 'sess' => ['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 1],
    ['name' => 'valid_impersonation', 'sess' => ['user_id' => 4, 'active_clinic_id' => 30, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => 30], 'api' => null, 'uid' => 4],
    ['name' => 'impersonation_mismatch_clinic', 'sess' => ['user_id' => 4, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => 30], 'api' => null, 'uid' => 4],
    ['name' => 'impersonation_inactive_clinic', 'sess' => ['user_id' => 4, 'active_clinic_id' => 20, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => 20], 'api' => null, 'uid' => 4],
    ['name' => 'impersonation_non_super_with_membership', 'sess' => ['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => 10], 'api' => null, 'uid' => 1],
    ['name' => 'impersonation_non_super_no_membership', 'sess' => ['user_id' => 2, 'active_clinic_id' => 30, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => 30], 'api' => null, 'uid' => 2],
    ['name' => 'api_overrides_global_impersonation', 'sess' => ['user_id' => 4, 'active_clinic_id' => 30, 'global_mode' => true, 'is_impersonating' => true, 'impersonated_clinic_id' => 30], 'api' => [4, 10], 'uid' => 4],
    ['name' => 'api_missing_clinic', 'sess' => ['user_id' => 4, 'active_clinic_id' => 10, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => [4, null], 'uid' => 4],
    ['name' => 'api_tenant_manager', 'sess' => ['user_id' => 1, 'active_clinic_id' => 30, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => [1, 10], 'uid' => 1],
];

$mismatches = [];
try {
    foreach ($scenarios as $sc) {
        \App\Libraries\ApiRuntimeContext::clear();
        $session->set($sc['sess']);
        if ($sc['api'] !== null) {
            \App\Libraries\ApiRuntimeContext::setUserId($sc['api'][0]);
            if ($sc['api'][1] !== null) {
                \App\Libraries\ApiRuntimeContext::setClinicId($sc['api'][1]);
            }
        }
        $ctrl->renderView('probe', ['probes' => $probes]);
        $viewRes = $GLOBALS['_B3_RESULTS'];
        foreach ($probes as [$m, $a]) {
            $k = $m . '.' . $a;
            $expected = (bool) $perms->hasPermission($sc['uid'], $m, $a);
            $actual = $viewRes[$k] ?? null;
            if ($actual !== $expected) {
                $mismatches[] = "{$sc['name']}:{$k} expected=" . json_encode($expected) . " actual=" . json_encode($actual);
            }
        }
    }

    // Strict malformed user_id checks (must all fail closed to false)
    \App\Libraries\ApiRuntimeContext::clear();
    foreach ([null, 0, -1, '0', '-1', '1abc', ['1'], true] as $badUid) {
        $session->set(['user_id' => $badUid, 'active_clinic_id' => 10, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0]);
        $ctrl->renderView('probe', ['probes' => [['patients', 'view']]]);
        if (($GLOBALS['_B3_RESULTS']['patients.view'] ?? true) !== false) {
            $mismatches[] = 'bad_uid_' . json_encode($badUid) . ' must fail closed';
        }
    }

    // Truthy non-boolean global_mode / is_impersonating ('1' / 1) must NOT activate super_admin bypass
    $session->set(['user_id' => 4, 'active_clinic_id' => 10, 'global_mode' => 1, 'is_impersonating' => '1', 'impersonated_clinic_id' => 10]);
    $ctrl->renderView('probe', ['probes' => $probes]);
    foreach ($probes as [$m, $a]) {
        $k = $m . '.' . $a;
        $expected = (bool) $perms->hasPermission(4, $m, $a);
        if (($GLOBALS['_B3_RESULTS'][$k] ?? null) !== $expected) {
            $mismatches[] = "non_strict_bool:{$k} mismatch";
        }
    }
} finally {
    \App\Libraries\ApiRuntimeContext::clear();
    $injectTestsDb(null);
    $db->close();
    @unlink($tmpDir . '/probe.php');
    @rmdir($tmpDir);
}

echo json_encode(['mismatches' => $mismatches, 'scenarioCount' => count($scenarios)]);
PHP;
        $res = $this->runCliScript($cli);
        $this->assertSame([], $res['mismatches'], 'Parity mismatches: ' . json_encode($res['mismatches']));
        $this->assertSame(24, $res['scenarioCount']);
    }

    public function testLifecycleNestedExceptionRestoreCapturedClosureAndRenderString(): void
    {
        $cli = $this->commonBootstrapPreamble() . <<<'PHP'
$db = \Config\Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
$createSchema($db);
$injectTestsDb($db);

$db->query('INSERT INTO users VALUES (1,1),(2,1)');
$db->query("INSERT INTO clinics VALUES (10,'active'),(20,'active')");
$db->query("INSERT INTO roles VALUES (101,10,1,'manager','Manager'),(102,20,1,'viewer','Viewer')");
$db->query("INSERT INTO permissions (id, module, action, sort_order) VALUES (1,'patients','view',1),(2,'finance','edit',2)");
$db->query("INSERT INTO role_permissions (id, role_id, permission_id, granted) VALUES (1,101,1,1),(2,101,2,1),(3,102,1,1),(4,102,2,0)");
$db->query("INSERT INTO clinic_users (id, user_id, clinic_id, role_id, status) VALUES (1,1,10,101,'active'),(2,2,20,102,'active')");

$tmpDir = sys_get_temp_dir() . '/batch3_life_' . uniqid('', true);
mkdir($tmpDir, 0700, true);

file_put_contents($tmpDir . '/capture.php', '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $GLOBALS["_CAPTURED_SCOPE"] = $this->getData()["v4PermissionScope"] ?? null; $GLOBALS["_CAPTURED_CAN"] = $v4Can; $GLOBALS["_DURING"] = $v4Can("patients", "view"); if (!empty($throwAfter)) { throw new \RuntimeException("boom_mid_render"); } ?>ok');
file_put_contents($tmpDir . '/outer_nested.php', '<?php
include APPPATH . "Views/layouts/partials/view_permissions.php";
$GLOBALS["_OUTER_BEFORE"] = [$v4Can("patients", "view"), $v4Can("finance", "edit")];
$session = service("session");
$session->set(["user_id" => 2, "active_clinic_id" => 20]);
if (!empty($innerThrows)) {
    try { $ctrl->renderView("inner_nested", ["throwNow" => true]); } catch (\RuntimeException $e) {}
} else {
    $ctrl->renderView("inner_nested", ["throwNow" => false]);
}
$session->set(["user_id" => 1, "active_clinic_id" => 10]);
// Remaining outer render uses restored outer $v4Can without re-including view_permissions
$GLOBALS["_OUTER_AFTER"] = [$v4Can("patients", "view"), $v4Can("finance", "edit")];
?>outer');
file_put_contents($tmpDir . '/inner_nested.php', '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $GLOBALS["_INNER_SCOPE"] = $this->getData()["v4PermissionScope"] ?? null; $GLOBALS["_INNER_CAN"] = $v4Can; $GLOBALS["_INNER_VAL"] = [$v4Can("patients", "view"), $v4Can("finance", "edit")]; if (!empty($throwNow)) { throw new \RuntimeException("inner_boom"); } ?>inner');
file_put_contents($tmpDir . '/lazy_depth2.php', '<?php echo view("lazy_partial"); ?>' . "\n" . '<?= $this->extend("lazy_layout") ?><?= $this->section("content") ?>body<?= $this->endSection() ?>');
file_put_contents($tmpDir . '/lazy_partial.php', '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $GLOBALS["_LAZY_PARTIAL"] = $v4Can("patients", "view"); $GLOBALS["_UNWRAPPED_CAN"] = $v4Can; ?>');
file_put_contents($tmpDir . '/lazy_layout.php', '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $GLOBALS["_LAZY_LAYOUT"] = $v4Can("finance", "edit"); ?><?= $this->renderSection("content") ?>');
file_put_contents($tmpDir . '/spoof_check.php', '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $GLOBALS["_SPOOF_RES"] = $v4Can("finance", "edit"); ?>');

$renderer = \Config\Services::renderer($tmpDir . '/', null, false);
\Config\Services::injectMock('renderer', $renderer);
$ctrl = $makeController();

$out = [];
try {
    $session->set(['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0]);

    // 1. Normal BaseController::view() cleanup & captured closure neutralization
    $ctrl->renderView('capture', ['throwAfter' => false]);
    $scope1 = $GLOBALS['_CAPTURED_SCOPE'];
    $can1 = $GLOBALS['_CAPTURED_CAN'];
    $out['normal'] = [
        'during' => $GLOBALS['_DURING'],
        'isScope' => $scope1 instanceof \App\Libraries\ViewPermissionScope,
        'activeAfter' => $scope1->active,
        'checkerNullAfter' => $scope1->checker === null,
        'contextNullAfter' => $scope1->contextKey === null,
        'capturedAfter' => $can1('patients', 'view'),
        'rendererCanAfter' => array_key_exists('v4Can', $renderer->getData()) ? $renderer->getData()['v4Can'] : 'MISSING_KEY',
        'rendererScopeAfter' => array_key_exists('v4PermissionScope', $renderer->getData()) ? $renderer->getData()['v4PermissionScope'] : 'MISSING_KEY',
    ];

    // 2. Exception inside BaseController::view() triggers finally cleanup
    $threw = false;
    try {
        $ctrl->renderView('capture', ['throwAfter' => true]);
    } catch (\RuntimeException $e) {
        $threw = ($e->getMessage() === 'boom_mid_render');
    }
    $scope2 = $GLOBALS['_CAPTURED_SCOPE'];
    $can2 = $GLOBALS['_CAPTURED_CAN'];
    $out['exception'] = [
        'threw' => $threw,
        'activeAfter' => $scope2->active,
        'checkerNullAfter' => $scope2->checker === null,
        'capturedAfter' => $can2('patients', 'view'),
        'rendererCanAfter' => array_key_exists('v4Can', $renderer->getData()) ? $renderer->getData()['v4Can'] : 'MISSING_KEY',
        'rendererScopeAfter' => array_key_exists('v4PermissionScope', $renderer->getData()) ? $renderer->getData()['v4PermissionScope'] : 'MISSING_KEY',
    ];

    // 3. renderString() without view_permissions after BaseController::view() sees null
    $rsOut = $renderer->renderString('<?= var_export($v4Can ?? null, true) ?>|<?= var_export($v4PermissionScope ?? null, true) ?>');
    $out['renderStringNoInclude'] = $rsOut;

    // 4. renderString() WITH view_permissions uses unwrapped fallback with ZERO memoization
    Batch3PermSpy::reset(true);
    $rsFallback = $renderer->renderString('<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; echo ($v4Can("patients","view")?"1":"0").($v4Can("patients","view")?"1":"0"); ?>');
    $out['renderStringFallback'] = [
        'out' => $rsFallback,
        'spyCalls' => Batch3PermSpy::$counts['patients.view'] ?? 0,
    ];

    // 5. Unwrapped global view() fallback uses canonical has_permission() with ZERO memoization
    Batch3PermSpy::reset(true);
    ob_start();
    $unwrappedHtml = view('lazy_partial');
    ob_end_clean();
    $canUnwrapped = $GLOBALS['_UNWRAPPED_CAN'];
    $u1 = $canUnwrapped('patients', 'view');
    $u2 = $canUnwrapped('patients', 'view');
    $out['unwrappedNoMemo'] = [
        'u1' => $u1,
        'u2' => $u2,
        'spyCalls' => Batch3PermSpy::$counts['patients.view'] ?? 0,
    ];

    // 6. Nested BaseController::view() success and exception restore outer scope
    $session->set(['user_id' => 1, 'active_clinic_id' => 10]);
    $ctrl->renderView('outer_nested', ['ctrl' => $ctrl, 'innerThrows' => false]);
    $out['nestedSuccess'] = [
        'outerBefore' => $GLOBALS['_OUTER_BEFORE'],
        'innerVal' => $GLOBALS['_INNER_VAL'],
        'outerAfter' => $GLOBALS['_OUTER_AFTER'],
        'innerActiveAfter' => $GLOBALS['_INNER_SCOPE']->active,
        'innerCapturedAfter' => ($GLOBALS['_INNER_CAN'])('patients', 'view'),
        'rendererCanAfter' => $renderer->getData()['v4Can'] ?? null,
    ];

    $session->set(['user_id' => 1, 'active_clinic_id' => 10]);
    $ctrl->renderView('outer_nested', ['ctrl' => $ctrl, 'innerThrows' => true]);
    $out['nestedException'] = [
        'outerBefore' => $GLOBALS['_OUTER_BEFORE'],
        'innerVal' => $GLOBALS['_INNER_VAL'],
        'outerAfter' => $GLOBALS['_OUTER_AFTER'],
        'innerActiveAfter' => $GLOBALS['_INNER_SCOPE']->active,
        'innerCapturedAfter' => ($GLOBALS['_INNER_CAN'])('patients', 'view'),
        'rendererCanAfter' => $renderer->getData()['v4Can'] ?? null,
    ];

    // 7. Lazy depth 2 (outer view -> partial -> layout) initializes once & <= 2 permission queries
    $permQueries = [];
    $listener = static function ($q) use (&$permQueries): void {
        $sql = (string) $q->getQuery();
        if (preg_match('/clinic_users|role_permissions|user_roles|users|roles/i', $sql)) {
            $permQueries[] = $sql;
        }
    };
    \CodeIgniter\Events\Events::on('DBQuery', $listener);
    try {
        $ctrl->renderView('lazy_depth2');
    } finally {
        \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
    }
    $out['lazyDepth2'] = [
        'partial' => $GLOBALS['_LAZY_PARTIAL'],
        'layout' => $GLOBALS['_LAZY_LAYOUT'],
        'queryCount' => count($permQueries),
    ];

    // 8. Spoofed v4PermissionScope / v4Can in caller $data is overwritten by BaseController::view()
    $session->set(['user_id' => 2, 'active_clinic_id' => 20]); // user 2 does NOT have finance.edit
    $fakeScope = new \App\Libraries\ViewPermissionScope();
    $fakeScope->checker = static fn () => true;
    $ctrl->renderView('spoof_check', [
        'v4PermissionScope' => $fakeScope,
        'v4Can' => static fn () => true,
    ]);
    $out['spoofBlocked'] = $GLOBALS['_SPOOF_RES'];
} finally {
    $injectTestsDb(null);
    $db->close();
    foreach (glob($tmpDir . '/*.php') ?: [] as $f) @unlink($f);
    @rmdir($tmpDir);
}

echo json_encode($out);
PHP;
        $res = $this->runCliScript($cli);

        $this->assertTrue($res['normal']['during']);
        $this->assertTrue($res['normal']['isScope']);
        $this->assertFalse($res['normal']['activeAfter']);
        $this->assertTrue($res['normal']['checkerNullAfter']);
        $this->assertTrue($res['normal']['contextNullAfter']);
        $this->assertFalse($res['normal']['capturedAfter']);
        $this->assertNull($res['normal']['rendererCanAfter']);
        $this->assertNull($res['normal']['rendererScopeAfter']);

        $this->assertTrue($res['exception']['threw']);
        $this->assertFalse($res['exception']['activeAfter']);
        $this->assertTrue($res['exception']['checkerNullAfter']);
        $this->assertFalse($res['exception']['capturedAfter']);
        $this->assertNull($res['exception']['rendererCanAfter']);
        $this->assertNull($res['exception']['rendererScopeAfter']);

        $this->assertSame('NULL|NULL', $res['renderStringNoInclude']);
        $this->assertSame('11', $res['renderStringFallback']['out']);
        $this->assertSame(2, $res['renderStringFallback']['spyCalls']);

        $this->assertTrue($res['unwrappedNoMemo']['u1']);
        $this->assertTrue($res['unwrappedNoMemo']['u2']);
        $this->assertSame(3, $res['unwrappedNoMemo']['spyCalls']);

        foreach (['nestedSuccess', 'nestedException'] as $k) {
            $this->assertSame([true, true], $res[$k]['outerBefore']);
            $this->assertSame([true, false], $res[$k]['innerVal']);
            $this->assertSame([true, true], $res[$k]['outerAfter']);
            $this->assertFalse($res[$k]['innerActiveAfter']);
            $this->assertFalse($res[$k]['innerCapturedAfter']);
            $this->assertNull($res[$k]['rendererCanAfter']);
        }

        $this->assertTrue($res['lazyDepth2']['partial']);
        $this->assertTrue($res['lazyDepth2']['layout']);
        $this->assertLessThanOrEqual(2, $res['lazyDepth2']['queryCount']);

        $this->assertFalse($res['spoofBlocked']);
    }

    public function testReusedRendererRevocationMidRenderSwitchAndDbErrorRecovery(): void
    {
        $cli = $this->commonBootstrapPreamble() . <<<'PHP'
$db = \Config\Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
$createSchema($db);
$db2 = \Config\Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
$createSchema($db2);

$db->query('INSERT INTO users VALUES (1,1),(2,1)');
$db->query("INSERT INTO clinics VALUES (10,'active'),(20,'active')");
$db->query("INSERT INTO roles VALUES (101,10,1,'manager','Manager'),(102,20,1,'viewer','Viewer'),(105,NULL,1,'super_admin','Super Admin')");
$db->query("INSERT INTO permissions (id, module, action, sort_order) VALUES (1,'patients','view',1),(2,'finance','edit',2)");
$db->query("INSERT INTO role_permissions (id, role_id, permission_id, granted) VALUES (1,101,1,1),(2,101,2,1),(3,102,1,1),(4,102,2,0)");
$db->query("INSERT INTO clinic_users (id, user_id, clinic_id, role_id, status) VALUES (1,1,10,101,'active'),(2,1,20,102,'active'),(3,2,10,101,'active')");
$db->query("INSERT INTO user_roles (id, user_id, role_id, is_active, expires_at) VALUES (1,2,105,1,NULL)");

// db2 has user 1 with NO finance.edit
$db2->query('INSERT INTO users VALUES (1,1)');
$db2->query("INSERT INTO clinics VALUES (10,'active')");
$db2->query("INSERT INTO roles VALUES (101,10,1,'viewer','Viewer')");
$db2->query("INSERT INTO permissions (id, module, action, sort_order) VALUES (1,'patients','view',1)");
$db2->query("INSERT INTO role_permissions (id, role_id, permission_id, granted) VALUES (1,101,1,1)");
$db2->query("INSERT INTO clinic_users (id, user_id, clinic_id, role_id, status) VALUES (1,1,10,101,'active')");

$dbNoDebug = \Config\Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => false], false);
$createSchema($dbNoDebug);
$dbNoDebug->query('INSERT INTO users VALUES (1,1)');
$dbNoDebug->query("INSERT INTO clinics VALUES (10,'active')");
$dbNoDebug->query("INSERT INTO roles VALUES (101,10,1,'manager','Manager')");
$dbNoDebug->query("INSERT INTO permissions (id, module, action, sort_order) VALUES (1,'patients','view',1),(2,'finance','edit',2)");
$dbNoDebug->query("INSERT INTO role_permissions (id, role_id, permission_id, granted) VALUES (1,101,1,1),(2,101,2,1)");
$dbNoDebug->query("INSERT INTO clinic_users (id, user_id, clinic_id, role_id, status) VALUES (1,1,10,101,'active')");

$injectTestsDb($db);

$tmpDir = sys_get_temp_dir() . '/batch3_switch_' . uniqid('', true);
mkdir($tmpDir, 0700, true);
file_put_contents($tmpDir . '/check.php', '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $GLOBALS["_RES"] = [$v4Can("patients","view"), $v4Can("finance","edit")]; ?>');
file_put_contents($tmpDir . '/mid_switch.php', '<?php
include APPPATH . "Views/layouts/partials/view_permissions.php";
$steps = [];
$steps["initial"] = [$v4Can("patients","view"), $v4Can("finance","edit")];
$session->set("active_clinic_id", 20);
$steps["clinic20"] = [$v4Can("patients","view"), $v4Can("finance","edit")];
$session->set(["user_id" => 2, "global_mode" => true]);
$steps["user2_global"] = [$v4Can("patients","view"), $v4Can("finance","edit"), $v4Can("unknown","bogus")];
$session->set(["global_mode" => false, "is_impersonating" => true, "impersonated_clinic_id" => 20]);
$steps["user2_no_visit"] = [$v4Can("patients","view"), $v4Can("unknown","bogus")];
$session->set(["impersonation_visit" => \App\Libraries\ImpersonationVisit::create(2, 20)]);
$steps["user2_impersonate_20"] = [$v4Can("patients","view"), $v4Can("unknown","bogus")];
$priorScope = \App\Libraries\ImpersonationVisit::permissionScope();
$session->set(["impersonation_visit" => \App\Libraries\ImpersonationVisit::create(2, 20)]);
$steps["next_visit"] = [$priorScope !== \App\Libraries\ImpersonationVisit::permissionScope(), $v4Can("patients","view")];
$session->set("impersonated_clinic_id", 10); // mismatch -> falls back to tenant (none in clinic 20)
$steps["user2_impersonate_mismatch"] = [$v4Can("patients","view"), $v4Can("finance","edit")];
\App\Libraries\ApiRuntimeContext::setUserId(1);
\App\Libraries\ApiRuntimeContext::setClinicId(10);
$session->set(["user_id" => 1, "active_clinic_id" => 20]);
$steps["api_clinic10"] = [$v4Can("patients","view"), $v4Can("finance","edit")];
\App\Libraries\ApiRuntimeContext::clear();
$session->set(["user_id" => 1, "active_clinic_id" => 10, "is_impersonating" => false, "impersonated_clinic_id" => 0]);
$injectTestsDb($db2);
$steps["db2_switch"] = [$v4Can("patients","view"), $v4Can("finance","edit")];
$GLOBALS["_MID_STEPS"] = $steps;
?>');

$renderer = \Config\Services::renderer($tmpDir . '/', null, false);
\Config\Services::injectMock('renderer', $renderer);
$ctrl = $makeController();

$out = [];
try {
    $session->set(['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0]);

    // 1. Same-context reused renderer: grant -> revoke -> re-grant across renders
    $ctrl->renderView('check');
    $out['seq1_granted'] = $GLOBALS['_RES'];
    $db->query("UPDATE role_permissions SET granted=0 WHERE id=2");
    $ctrl->renderView('check');
    $out['seq2_revoked'] = $GLOBALS['_RES'];
    $db->query("UPDATE role_permissions SET granted=1 WHERE id=2");
    $ctrl->renderView('check');
    $out['seq3_regranted'] = $GLOBALS['_RES'];

    // 2. Mid-render context switch across every key dimension
    $ctrl->renderView('mid_switch', ['session' => $session, 'injectTestsDb' => $injectTestsDb, 'db2' => $db2]);
    $out['midSwitch'] = $GLOBALS['_MID_STEPS'];

    // 3. DB query error fail-closed (DBDebug = true and DBDebug = false) + next render recovery
    $injectTestsDb($db);
    $db->query('DROP TABLE role_permissions');
    $ctrl->renderView('check');
    $out['dropDebugTrue'] = $GLOBALS['_RES'];

    $db->query('CREATE TABLE role_permissions (id INTEGER PRIMARY KEY, role_id INTEGER, permission_id INTEGER, granted INTEGER)');
    $db->query('INSERT INTO role_permissions (id, role_id, permission_id, granted) VALUES (1,101,1,1),(2,101,2,1)');
    $ctrl->renderView('check');
    $out['recovered'] = $GLOBALS['_RES'];

    $injectTestsDb($dbNoDebug);
    $dbNoDebug->query('DROP TABLE role_permissions');
    $ctrl->renderView('check');
    $out['dropDebugFalse'] = $GLOBALS['_RES'];

    $dbNoDebug->query('CREATE TABLE role_permissions (id INTEGER PRIMARY KEY, role_id INTEGER, permission_id INTEGER, granted INTEGER)');
    $dbNoDebug->query('INSERT INTO role_permissions (id, role_id, permission_id, granted) VALUES (1,101,1,1),(2,101,2,1)');
    $ctrl->renderView('check');
    $out['recoveredNoDebug'] = $GLOBALS['_RES'];
} finally {
    \App\Libraries\ApiRuntimeContext::clear();
    $injectTestsDb(null);
    $db->close();
    $db2->close();
    $dbNoDebug->close();
    foreach (glob($tmpDir . '/*.php') ?: [] as $f) @unlink($f);
    @rmdir($tmpDir);
}

echo json_encode($out);
PHP;
        $res = $this->runCliScript($cli);

        $this->assertSame([true, true], $res['seq1_granted']);
        $this->assertSame([true, false], $res['seq2_revoked']);
        $this->assertSame([true, true], $res['seq3_regranted']);

        $m = $res['midSwitch'];
        $this->assertSame([true, true], $m['initial']);
        $this->assertSame([true, false], $m['clinic20']);
        $this->assertSame([true, true, true], $m['user2_global']);
        $this->assertSame([false, false], $m['user2_no_visit']);
        $this->assertSame([true, true], $m['user2_impersonate_20']);
        $this->assertSame([true, true], $m['next_visit']);
        $this->assertSame([false, false], $m['user2_impersonate_mismatch']);
        $this->assertSame([true, true], $m['api_clinic10']);
        $this->assertSame([true, false], $m['db2_switch']);

        $this->assertSame([false, false], $res['dropDebugTrue']);
        $this->assertSame([false, false], $res['dropDebugFalse']);
        $this->assertSame([true, true], $res['recovered']);
        $this->assertSame([true, true], $res['recoveredNoDebug']);
    }

    public function testEnAndArRoleHtmlParityViaBaseControllerView(): void
    {
        $roles = ['global_admin', 'tenant_admin', 'alias_only', 'denied_limited'];
        foreach (['en', 'ar'] as $loc) {
            foreach ($roles as $roleName) {
                $scoped = $this->renderRealViews($loc, $roleName, true);
                $canonical = $this->renderRealViews($loc, $roleName, false);
                $this->assertSame($canonical['hashes'], $scoped['hashes'], "Byte-identical HTML parity failed for {$loc}/{$roleName}");
                if ($roleName !== 'global_admin') {
                    $this->assertLessThanOrEqual(2, $scoped['patientShowPermQueries'], "Tenant role query cap exceeded for {$loc}/{$roleName}");
                }
                $this->assertSame(0, $scoped['ionAuthUsersQueries'], "view_permissions must run 0 IonAuth users queries for {$loc}/{$roleName}");
            }
        }
    }

    private function renderRealViews(string $loc, string $roleName, bool $useScopedBaseController): array
    {
        $cli = '$_LOC = ' . var_export($loc, true) . ";\n"
            . '$_ROLE = ' . var_export($roleName, true) . ";\n"
            . '$_SCOPED = ' . ($useScopedBaseController ? 'true' : 'false') . ";\n"
            . $this->commonBootstrapPreamble() . <<<'PHP'
$appConfig = new \Config\App();
$req = new \CodeIgniter\HTTP\IncomingRequest($appConfig, new \CodeIgniter\HTTP\SiteURI($appConfig, 'patient/1'), null, new \CodeIgniter\HTTP\UserAgent());
$req->setLocale($_LOC);
\Config\Services::injectMock('request', $req);

$db = \Config\Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
$createSchema($db);
$injectTestsDb($db);

$db->query('INSERT INTO users VALUES (1,1)');
$db->query("INSERT INTO clinics VALUES (10,'active')");
$db->query("INSERT INTO roles VALUES (101,10,1,'admin','Admin'),(102,10,1,'alias','Alias'),(103,10,1,'limited','Limited'),(105,NULL,1,'super_admin','Super Admin')");

$mods = [
    ['dashboard', 'view'], ['patients', 'view'], ['patients', 'edit'], ['patients', 'create'], ['patients', 'delete'],
    ['appointments', 'view'], ['appointments', 'edit'], ['appointments', 'create'],
    ['examinations', 'view'], ['examinations', 'create'],
    ['treatments', 'view'], ['treatments', 'create'],
    ['prescriptions', 'view'], ['prescriptions', 'create'],
    ['finance', 'view'], ['finance', 'edit'], ['finance', 'create'], ['finance', 'delete'], ['finance', 'reports'],
    ['reports', 'view'], ['inventory', 'view'], ['users', 'view'], ['users', 'roles'], ['activity_log', 'view'], ['settings', 'view'],
];
$pid = 1;
foreach ($mods as [$m, $a]) {
    $db->query("INSERT INTO permissions (id, module, action, sort_order) VALUES (?, ?, ?, ?)", [$pid, $m, $a, $pid]);
    $db->query("INSERT INTO role_permissions (role_id, permission_id, granted) VALUES (101, ?, 1)", [$pid]);
    $pid++;
}
// Alias-only role (102): grants read/update instead of view/edit on patients, finance, appointments
foreach ([['patients','read'], ['finance','read'], ['finance','update'], ['appointments','read'], ['dashboard','read']] as [$m, $a]) {
    $db->query("INSERT INTO permissions (id, module, action, sort_order) VALUES (?, ?, ?, ?)", [$pid, $m, $a, $pid]);
    $db->query("INSERT INTO role_permissions (role_id, permission_id, granted) VALUES (102, ?, 1)", [$pid]);
    $pid++;
}
// Limited role (103): view-only on dashboard, patients, appointments, finance
foreach ([1, 2, 6, 15] as $viewPid) {
    $db->query("INSERT INTO role_permissions (role_id, permission_id, granted) VALUES (103, ?, 1)", [$viewPid]);
}

if ($_ROLE === 'global_admin') {
    $db->query("INSERT INTO user_roles (user_id, role_id, is_active, expires_at) VALUES (1, 105, 1, NULL)");
    $session->set(['user_id' => 1, 'active_clinic_id' => 0, 'global_mode' => true, 'is_impersonating' => false]);
} elseif ($_ROLE === 'tenant_admin') {
    $db->query("INSERT INTO clinic_users (user_id, clinic_id, role_id, status) VALUES (1, 10, 101, 'active')");
    $session->set(['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false]);
} elseif ($_ROLE === 'alias_only') {
    $db->query("INSERT INTO clinic_users (user_id, clinic_id, role_id, status) VALUES (1, 10, 102, 'active')");
    $session->set(['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false]);
} else {
    $db->query("INSERT INTO clinic_users (user_id, clinic_id, role_id, status) VALUES (1, 10, 103, 'active')");
    $session->set(['user_id' => 1, 'active_clinic_id' => 10, 'global_mode' => false, 'is_impersonating' => false]);
}

$perms = new \App\Services\PermissionService($db);
$common = [
    'locale' => $_LOC, 'is_rtl' => ($_LOC === 'ar'),
    'clinic' => ['id' => 10, 'name' => 'Batch3 Clinic'],
    'user' => (object)['id' => 1, 'first_name' => 'Dr', 'last_name' => 'P', 'email' => 'p@example.test'],
    'user_memberships' => [['clinic_id' => 10, 'clinic_name' => 'Batch3 Clinic']],
    'is_super_admin' => ($_ROLE === 'global_admin'), 'global_mode' => ($_ROLE === 'global_admin'),
    'validation' => \Config\Services::validation(),
];

$patientData = $common + [
    'title' => 'Patient Details',
    'patient' => ['id' => 1, 'patient_id' => 'P-001', 'first_name' => 'Amal', 'last_name' => 'QA', 'gender' => 'female', 'status' => 'active', 'phone' => '0599000001', 'email' => '', 'city' => 'Ramallah', 'date_of_birth' => '1990-01-01', 'created_at' => '2026-01-01 10:00:00', 'medical_history' => '', 'allergies' => '', 'notes' => ''],
    'workspace_history' => [
        'limit' => 100,
        'query' => ['q' => '', 'start' => null, 'end' => null],
        'pages' => ['timeline' => ['items' => [], 'next' => null], 'examinations' => ['items' => [], 'next' => null], 'appointments' => ['items' => [], 'next' => null], 'treatments' => ['items' => [['event_type' => 'treatment', 'id' => 1, 'event_at' => '2026-12-06 10:00:00', 'source_rank' => 1, 'source_order' => 1]], 'next' => null]],
        'rows' => ['timeline' => ['examinations' => [], 'appointments' => [], 'treatments' => [['id' => 1, 'treatment_id' => 'TR-1', 'treatment_name' => 'F1', 'treatment_type' => 'restorative', 'tooth_number' => '11', 'cost' => 100.0, 'status' => 'active', 'start_date' => '2026-12-06']], 'prescriptions' => [], 'finances' => [['id' => 1, 'transaction_id' => 'INV-1', 'transaction_type' => 'invoice', 'amount' => 100.0, 'total_amount' => 100.0, 'amount_paid' => 20.0, 'balance_due' => 80.0, 'payment_status' => 'partial', 'payment_method' => 'cash', 'transaction_date' => '2026-12-06']], 'finance_settlements' => [], 'attachments' => [], 'contracts' => [], 'odontogram_snapshots' => []], 'examinations' => ['examinations' => []], 'appointments' => ['appointments' => []], 'treatments' => ['treatments' => [['id' => 1, 'treatment_id' => 'TR-1', 'treatment_name' => 'F1', 'treatment_type' => 'restorative', 'tooth_number' => '11', 'cost' => 100.0, 'status' => 'active', 'start_date' => '2026-12-06']]]],
        'summary' => ['counts' => ['timeline' => 2, 'examinations' => 0, 'appointments' => 0, 'treatments' => 1, 'prescriptions' => 0, 'finances' => 1], 'next_appointment' => null, 'latest' => [], 'active_treatments' => 1, 'clinical_billing' => ['open_count' => 0, 'open_amount' => 0, 'paid_count' => 0, 'unpaid_count' => 0]],
        'same_day' => [],
    ],
    'examinations' => [], 'appointments' => [],
    'finances' => [['id' => 1, 'transaction_id' => 'INV-1', 'transaction_type' => 'invoice', 'amount' => 100.0, 'total_amount' => 100.0, 'amount_paid' => 20.0, 'balance_due' => 80.0, 'payment_status' => 'partial', 'payment_method' => 'cash', 'transaction_date' => '2026-12-06']],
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
    'finance' => ['id' => 1, 'transaction_id' => 'INV-1', 'transaction_type' => 'invoice', 'service_type' => 'treatment', 'amount' => 500.0, 'discount_amount' => 0.0, 'tax_percentage' => 0.0, 'tax_amount' => 0.0, 'total_amount' => 500.0, 'amount_paid' => 100.0, 'balance_due' => 400.0, 'currency' => 'ILS', 'payment_status' => 'partial', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'transaction_date' => '2026-12-06', 'created_at' => '2026-12-06 10:00:00', 'patient_id' => 1, 'first_name' => 'Amal', 'last_name' => 'QA', 'patient_number' => 'P-1', 'patient_phone' => '0599000001', 'creator_first_name' => 'Dr', 'creator_last_name' => 'QA'],
    'payments' => [['id' => 1, 'payment_date' => '2026-12-06', 'type' => 'payment', 'payment_method' => 'cash', 'creator_first_name' => 'Dr', 'creator_last_name' => 'QA', 'currency' => 'ILS', 'exchange_rate' => 1, 'amount_original' => 100.0, 'amount' => 100.0, 'notes' => 'N1']],
    'provider_payouts' => [['id' => 1, 'provider_type' => 'user', 'provider_user_id' => 5, 'provider_name_snapshot' => 'Dr QA', 'split_mode' => 'percent', 'split_value' => 40, 'provider_share_amount' => 40.0, 'provider_paid_amount' => 0.0, 'provider_balance_due' => 40.0, 'status' => 'unpaid', 'currency' => 'ILS', 'notes' => '', 'payments' => []]],
    'provider_payout_summary' => \App\Services\ProviderCurrencySummary::summarize([['id' => 1, 'provider_type' => 'user', 'provider_user_id' => 5, 'provider_name_snapshot' => 'Dr QA', 'split_mode' => 'percent', 'split_value' => 40, 'provider_share_amount' => 40.0, 'provider_paid_amount' => 0.0, 'provider_balance_due' => 40.0, 'status' => 'unpaid', 'currency' => 'ILS', 'notes' => '', 'payments' => []]]),
    'provider_payout_payment_history' => [], 'paid_total' => 100.0, 'refundable_cash' => 400.0,
    'patient' => ['id' => 1, 'patient_id' => 'P-1', 'first_name' => 'Amal', 'last_name' => 'QA', 'phone' => '0599000001'],
    'supplier' => null, 'examination' => null, 'check_attachment' => null, 'finance_attachment' => null,
    'billed_clinical_charge_lines' => [], 'billed_inventory_usage_rows' => [],
    'supports_payment_exchange_fields' => false, 'base_currency' => 'ILS', 'currency_options' => ['ILS'],
    'liquidity_account_options' => ['safe_cash' => 'Safe Cash'], 'check_outgoing_liquidity_options' => ['bank' => 'Bank'], 'return_to' => null,
];

$finIndexData = $common + [
    'title' => 'Finance Management', 'finances' => [], 'can_access_finance_reports' => $perms->hasPermission(1, 'finance', 'reports'),
    'disableDataTables' => true, 'currency_position' => 'before', 'currency_symbol' => '₪',
    'patients' => [], 'clinic_providers' => [], 'loadSelect2' => true, 'base_currency' => 'ILS',
    'currency_options' => ['ILS'], 'liquidity_account_options' => ['safe_cash' => 'Safe Cash'],
    'check_outgoing_liquidity_options' => ['bank' => 'Bank'], 'expense_category_options' => ['supplies' => 'Supplies'],
    'supplier_directory' => [], 'selected_supplier_id' => 0,
];

$dashData = $common + [
    'title' => 'Dashboard',
    'today_routing' => ['groups' => [[['id' => 1, 'patient_id' => 1, 'first_name' => 'Amal', 'last_name' => 'QA', 'phone' => '0599000001', 'appointment_date' => '2026-12-06', 'appointment_time' => '10:00:00', 'duration' => 30, 'status' => 'scheduled', 'visit_stage' => 'scheduled', 'provider_user_id' => 1, 'chair_name' => 'Doctor 1', 'examination_id' => null, 'examination_ids' => [], 'treatment_id' => null, 'finance_id' => null]]], 'completed_count' => 0],
    'upcoming_appointments' => [], 'can_route_appointments' => true,
    'stats' => ['today_appointments' => 1, 'total_patients' => 1, 'monthly_revenue' => 100.0, 'pending_invoices' => 0],
    'clinical_documentation_queue' => [], 'appointment_recovery_queue' => [], 'accepted_treatment_queue' => [],
];

$dayboardData = [
    'selected_date' => '2026-12-06',
    'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => [['user_id' => 101, 'name' => 'Doctor 1']], 'rooms' => []],
    'appointments' => [['id' => 1, 'appointment_date' => '2026-12-06', 'appointment_time' => '10:00:00', 'duration' => 30, 'status' => 'scheduled', 'first_name' => 'Pat', 'last_name' => '1', 'phone' => '05990001', 'provider_user_id' => null, 'chair_name' => 'Legacy']],
];

// Canonical unwrapped path delegates directly to PermissionService::hasPermission(1, ...)
if (!$_SCOPED) {
    $GLOBALS['_CANONICAL_PERMS'] = $perms;
}

$norm = static fn(string $html): string => preg_replace(
    ['/name="((?:checkout_)?request_key)" value="[a-f0-9]{48}"/', '/name="(registration_key|print_request)" value="[a-f0-9]{32}"/', '/finance-calc\.js\?v=\d+/'],
    ['name="$1" value="FIXED_KEY"', 'name="$1" value="FIXED_KEY"', 'finance-calc.js?v=FIXED_TS'],
    $html
);

$ctrl = $makeController();
$hashes = [];
$patientPermQueries = 0;
$ionAuthUsersQueries = 0;

foreach ([
    'patient_show' => ['patient/show', $patientData],
    'finance_show' => ['finance/show', $finShowData],
    'finance_index' => ['finance/index', $finIndexData],
    'dashboard_index' => ['dashboard/index', $dashData],
    'doctor_dayboard' => ['appointment/partials/doctor_dayboard', $dayboardData],
] as $k => [$viewName, $vData]) {
    \Config\Services::resetSingle('renderer');
    $permQ = [];
    $ionQ = [];
    $listener = static function ($q) use (&$permQ, &$ionQ): void {
        $sql = (string) $q->getQuery();
        if (preg_match('/clinic_users|role_permissions|user_roles|roles/i', $sql)) {
            $permQ[] = $sql;
        }
        if (preg_match('/FROM\s+[`"]?users[`"]?\s+WHERE\s+[`"]?id[`"]?\s*=/i', $sql)) {
            $ionQ[] = $sql;
        }
    };
    \CodeIgniter\Events\Events::on('DBQuery', $listener);
    try {
        $html = $_SCOPED ? $ctrl->renderView($viewName, $vData) : view($viewName, $vData);
    } finally {
        \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
    }
    if ($k === 'patient_show') {
        $patientPermQueries = count($permQ);
        $ionAuthUsersQueries = count($ionQ);
    }
    $hashes[$k] = hash('sha256', $norm($html));
}

$injectTestsDb(null);
$db->close();
echo json_encode(['hashes' => $hashes, 'patientShowPermQueries' => $patientPermQueries, 'ionAuthUsersQueries' => $ionAuthUsersQueries]);
PHP;
        return $this->runCliScript($cli);
    }
}
