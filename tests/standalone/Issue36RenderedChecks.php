<?php

declare(strict_types=1);

/**
 * Standalone synthetic rendered HTML verification for Issue #36:
 * 1) app/Views/users/show.php payroll link gating & localized restrictions (EN & AR)
 * 2) app/Views/errors/html/studio_status.php 403 stale context & 404 global_mode recovery vs concealment (EN & AR)
 * 3) app/Views/inventory/usage_history.php & show.php return_to continuity for Record usage
 *
 * Uses zero database connections, zero network, zero writes to real state.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$repo = dirname(__DIR__, 2);
chdir($repo);
define('ENVIRONMENT', 'testing');
define('CI_DEBUG', true);
define('FCPATH', $repo . '/public/');

require $repo . '/app/Config/Paths.php';
require $repo . '/system/Boot.php';
$boot = new class extends \CodeIgniter\Boot {
    public static function initForScript(\Config\Paths $paths): void
    {
        static::definePathConstants($paths);
        static::loadConstants();
        static::loadDotEnv($paths);
        static::loadAutoloader();
        static::loadCommonFunctions();
    }
};
$boot::initForScript(new \Config\Paths());

$GLOBALS['testGrants'] = [];
function has_permission(string $module, string $action): bool
{
    return in_array("$module:$action", $GLOBALS['testGrants'], true);
}
helper(['url', 'form', 'navigation', 'asset', 'settings']);

$assertions = 0;
function check(bool $ok, string $message): void
{
    global $assertions;
    if (!$ok) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
    $assertions++;
}

function setLocaleRequest(string $locale, string $path = 'users/42'): void
{
    $app = config('App');
    $request = new \CodeIgniter\HTTP\IncomingRequest(
        $app,
        new \CodeIgniter\HTTP\SiteURI($app, $path),
        null,
        new \CodeIgniter\HTTP\UserAgent()
    );
    $request->setLocale($locale);
    \Config\Services::language()->setLocale($locale);
    \Config\Services::injectMock('request', $request);
}

function renderUsersShow(
    string $locale,
    array $grants,
    array $sessionData,
    array $payroll,
    ?bool $blocked = false
): string {
    setLocaleRequest($locale, 'users/42');
    $GLOBALS['testGrants'] = $grants;
    $session = \Config\Services::session();
    $session->set($sessionData);

    $permStub = new class($grants) {
        public function __construct(private array $grants) {}
        public function hasPermission(int $userId, string $module, string $action): bool
        {
            return in_array("$module:$action", $this->grants, true);
        }
        public function isSuperAdmin(int $userId): bool
        {
            return false;
        }
        public function hasAnyRole(int $userId, array $roles): bool
        {
            return false;
        }
        public function getTenantRoleId(int $userId, int $clinicId): ?int
        {
            return 1;
        }
    };
    \Config\Services::injectMock('permission', $permStub);

    // Override view's layout extend via lightweight rendering wrapper capturing section('content')
    $renderer = \Config\Services::renderer();
    $viewUser = (object) [
        'id' => 42,
        'first_name' => $locale === 'ar' ? 'خالد' : 'Khalid',
        'last_name' => $locale === 'ar' ? 'ناصر' : 'Nasser',
        'email' => 'khalid@example.test',
        'phone' => '0599000042',
        'active' => 1,
        'membership_status' => 'active',
        'membership_revision' => str_repeat('a', 64),
        'department' => '',
        'hire_date' => null,
        'created_on' => null,
        'last_login' => null,
        'ip_address' => null,
    ];
    $currentUser = (object) ['id' => 7, 'first_name' => 'Op', 'last_name' => 'User'];
    $viewData = [
        'viewed_user' => $viewUser,
        'current_user' => $currentUser,
        'viewed_user_roles' => [['id' => 2, 'name' => 'Doctor']],
        'assignable_roles' => [],
        'roleReviews' => [],
        'departments' => [],
        'current_role_id' => 2,
        'is_self' => false,
        'membership_status' => 'active',
        'rosterReturn' => false,
        'is_globally_disabled' => false,
        'teamFinance' => true,
        'localDoctor' => false,
        'manageLogin' => false,
        'schedule_provider' => ['user_id' => 42, 'name' => 'Dr. Khalid Nasser'],
        'workspace' => [
            'tabs' => ['finance', 'profile'],
            'tab' => 'finance',
            'page' => 1,
            'rows' => [],
            'more' => false,
            'payroll' => $payroll,
        ],
        'provider_finance_summary' => [],
        'provider_payout_rows' => [],
        'provider_payment_rows' => [],
        'return_to' => null,
        'locale' => $locale,
        'is_rtl' => $locale === 'ar',
        'viewPermissionScope' => new \App\Libraries\ViewPermissionScope(
            static fn(string $m, string $a): bool => in_array("$m:$a", $grants, true)
        ),
    ];

    if ($blocked !== null) $viewData['payrollContextBlocked'] = $blocked;

    // Render using a temporary layout override isn't needed: evaluate view('users/show') directly?
    // Wait: layouts/studio loads session/settings DB. Capture ONLY the content slice directly.
    $src = file_get_contents(APPPATH . 'Views/users/show.php');
    $start = strpos($src, "<?= \$this->section('content') ?>");
    $end = strpos($src, "<?= \$this->endSection() ?>", (int) $start);
    if ($start === false || $end === false) {
        throw new RuntimeException('Could not extract users/show content section.');
    }
    $header = substr($src, 0, (int) strpos($src, "<?= \$this->extend('layouts/studio') ?>"));
    $body = substr($src, $start + strlen("<?= \$this->section('content') ?>"), $end - ($start + strlen("<?= \$this->section('content') ?>")));
    $body = str_replace("__DIR__", var_export(APPPATH . 'Views/users', true), $body);
    $tmp = sys_get_temp_dir() . '/denta-i36-users-show-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($tmp, $header . $body);
    try {
        extract($viewData, EXTR_SKIP);
        ob_start();
        require $tmp;
        return (string) ob_get_clean();
    } finally {
        @unlink($tmp);
    }
}

$baseSession = [
    'user_id' => 7,
    'identity' => 'op@example.test',
    'active_clinic_id' => 1,
    'active_clinic_membership_id' => 10,
    'global_mode' => false,
    'is_impersonating' => false,
    'impersonated_clinic_id' => null,
];
$availableOptions = [['employee_id' => 55, 'display_name' => 'Dr. Khalid Nasser', 'reference_code' => 'EMP-55']];

foreach (['en', 'ar'] as $locale) {
    $session = $baseSession + ['ui_locale' => $locale, 'cp_ui_locale' => $locale];

    // 1. Missing users:edit (even WITH finance:edit AND $payroll['available'] supplied!)
    $htmlNoUsersEdit = renderUsersShow($locale, ['users:view', 'finance:view', 'finance:edit'], $session, ['available' => $availableOptions]);
    check(!str_contains($htmlNoUsersEdit, '/employee"'), "[$locale] No /employee form without users:edit");
    check(!str_contains($htmlNoUsersEdit, 'name="create_employee"'), "[$locale] No create_employee button without users:edit");
    check(str_contains($htmlNoUsersEdit, esc(lang('DoctorScheduleSettings.payrollLinkPermissionDenied', [], $locale))),
        "[$locale] Shows localized permission denial without users:edit");

    // 2. Missing finance:edit (WITH users:edit)
    $htmlNoFinanceEdit = renderUsersShow($locale, ['users:view', 'users:edit', 'finance:view'], $session, ['available' => $availableOptions]);
    check(!str_contains($htmlNoFinanceEdit, '/employee"'), "[$locale] No /employee form without finance:edit");
    check(str_contains($htmlNoFinanceEdit, esc(lang('DoctorScheduleSettings.payrollLinkPermissionDenied', [], $locale))),
        "[$locale] Shows localized permission denial without finance:edit");

    // 3. Without a verified visit decision, even both grants must not show linking.
    $htmlImpersonating = renderUsersShow(
        $locale,
        ['users:view', 'users:edit', 'finance:view', 'finance:edit'],
        array_replace($session, ['is_impersonating' => true, 'impersonated_clinic_id' => 1]),
        ['available' => $availableOptions], null
    );
    check(!str_contains($htmlImpersonating, '/employee"'), "[$locale] No /employee form while impersonating");
    check(str_contains($htmlImpersonating, esc(lang('DoctorScheduleSettings.payrollLinkContextBlocked', [], $locale))),
        "[$locale] Shows localized context block while impersonating");

    // 4. Both edit permissions, not blocked, payroll unavailable (unset 'available')
    $htmlUnavailable = renderUsersShow($locale, ['users:view', 'users:edit', 'finance:view', 'finance:edit'], $session, []);
    check(!str_contains($htmlUnavailable, '/employee"'), "[$locale] No /employee form when payroll unavailable");
    check(str_contains($htmlUnavailable, esc(lang('DoctorScheduleSettings.payrollLinkUnavailable', [], $locale))),
        "[$locale] Shows localized unavailable notice");

    // 5. Authorized with available employees → renders BOTH create and link forms with CSRF + rendered_context!
    $htmlAllowed = renderUsersShow($locale, ['users:view', 'users:edit', 'finance:view', 'finance:edit'], $session, ['available' => $availableOptions]);
    check(substr_count($htmlAllowed, '/employee"') === 2, "[$locale] Renders both create and link forms when authorized");
    check(str_contains($htmlAllowed, 'name="create_employee"'), "[$locale] Renders create_employee button");
    check(str_contains($htmlAllowed, 'name="employee_id"'), "[$locale] Renders employee_id select");
    check(str_contains($htmlAllowed, 'name="rendered_context"'), "[$locale] Renders rendered_context marker");
    check(str_contains($htmlAllowed, 'EMP-55'), "[$locale] Renders employee option");

    $support = array_replace($session, ['is_impersonating'=>true, 'impersonated_clinic_id'=>1]);
    foreach ([true, false] as $blocked) {
        $staff = renderUsersShow($locale, ['users:view','users:edit','finance:view','finance:edit'],
            $support, ['available'=>$availableOptions], $blocked);
        check(str_contains($staff, '/employee"') === !$blocked, "[$locale] Link only in verified support context");
    }

    // 6. Rendered studio_status.php 403 stale_context
    setLocaleRequest($locale, 'finance');
    \Config\Services::session()->set($session);
    $s403 = view('errors/html/studio_status', ['statusPageCode' => 403, 'statusContextReason' => 'stale_context'], ['saveData' => false]);
    check(str_contains($s403, esc(lang('Studio.status403ContextTitle', [], $locale))), "[$locale] 403 title");
    check(str_contains($s403, esc(lang('Studio.status403ContextHelp', [], $locale))), "[$locale] 403 help");
    check(str_contains($s403, esc(lang('Studio.statusCheckRecord', [], $locale))), "[$locale] 403 no-resubmit guidance");
    check(str_contains($s403, 'dir="' . ($locale === 'ar' ? 'rtl' : 'ltr') . '"'), "[$locale] 403 direction");
    check(!str_contains(strtolower($s403), 'http-equiv="refresh"'), "[$locale] 403 no auto-refresh");

    // 7. Rendered studio_status.php 404 global_mode_active (Super Admin GET & POST)
    \Config\Services::session()->set(['user_id' => 99, 'identity' => 'admin@example.test', 'global_mode' => true, 'is_impersonating' => false, 'cp_ui_locale' => $locale]);
    \Config\Services::injectMock('permission', new class {
        public function isSuperAdmin(int $id): bool { return $id === 99; }
    });
    $s404Post = view('errors/html/studio_status', ['statusPageCode' => 404, 'statusContextReason' => 'global_mode_active', 'statusRequestMethod' => 'POST'], ['saveData' => false]);
    check(str_contains($s404Post, esc(lang('Studio.status404GlobalTitle', [], $locale))), "[$locale] 404 global title");
    check(str_contains($s404Post, esc(lang('Studio.statusCheckRecord', [], $locale))), "[$locale] 404 global POST warning");
    check(str_contains($s404Post, 'controlplane/exit'), "[$locale] 404 global exit POST");
    check(str_contains($s404Post, 'name="rendered_context"'), "[$locale] 404 global rendered_context");
    check(!str_contains($s404Post, 'clinic/select'), "[$locale] 404 global omits clinic/select");

    // 8. Rendered studio_status.php 404 global_mode_active (non-Super-Admin concealed!)
    \Config\Services::injectMock('permission', new class {
        public function isSuperAdmin(int $id): bool { return false; }
    });
    $s404Concealed = view('errors/html/studio_status', ['statusPageCode' => 404, 'statusContextReason' => 'global_mode_active', 'statusRequestMethod' => 'GET'], ['saveData' => false]);
    check(str_contains($s404Concealed, esc(lang('Studio.status404Title', [], $locale))), "[$locale] non-admin keeps concealed 404 title");
    check(!str_contains($s404Concealed, 'controlplane/exit'), "[$locale] non-admin gets no exit form");
    check(!str_contains($s404Concealed, esc(lang('Studio.status404GlobalTitle', [], $locale))), "[$locale] non-admin gets no global title");
}

// 9. Actual rendered Inventory HTML checks (usage_history & show) + Inventory::usage return_to sanitization
function renderViewContent(string $viewRelPath, array $viewData, array $grants, string $path = 'inventory'): string
{
    setLocaleRequest('en', $path);
    $GLOBALS['testGrants'] = $grants;
    $src = (string) file_get_contents(APPPATH . 'Views/' . $viewRelPath);
    $start = strpos($src, "<?= \$this->section('content') ?>");
    $end = strpos($src, "<?= \$this->endSection() ?>", (int) $start);
    if ($start === false || $end === false) {
        throw new RuntimeException("Could not extract content section from $viewRelPath");
    }
    $extPos = strpos($src, "<?= \$this->extend('layouts/studio') ?>");
    $header = $extPos !== false ? substr($src, 0, $extPos) : '';
    $body = substr($src, $start + strlen("<?= \$this->section('content') ?>"), $end - ($start + strlen("<?= \$this->section('content') ?>")));
    $body = str_replace('__DIR__', var_export(dirname(APPPATH . 'Views/' . $viewRelPath), true), $body);
    $tmp = sys_get_temp_dir() . '/denta-i36-view-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($tmp, $header . $body);
    try {
        extract($viewData, EXTR_SKIP);
        ob_start();
        require $tmp;
        return (string) ob_get_clean();
    } finally {
        @unlink($tmp);
    }
}

$usageHistoryEditor = renderViewContent('inventory/usage_history.php', [], ['inventory:view', 'inventory:edit'], 'inventory/usage-history');
$usageHistoryEditorDecoded = html_entity_decode($usageHistoryEditor, ENT_QUOTES | ENT_HTML5, 'UTF-8');
check(str_contains($usageHistoryEditorDecoded, 'inventory/usage?return_to=inventory%2Fusage-history'), 'Rendered usage_history links Record usage with return_to');
$usageHistoryViewer = renderViewContent('inventory/usage_history.php', [], ['inventory:view'], 'inventory/usage-history');
$usageHistoryViewerDecoded = html_entity_decode($usageHistoryViewer, ENT_QUOTES | ENT_HTML5, 'UTF-8');
check(!str_contains($usageHistoryViewerDecoded, 'inventory/usage?'), 'Rendered usage_history hides Record usage without inventory:edit');

$invShowData = [
    'item' => ['id' => 5, 'item_name' => 'Gauze', 'quantity' => 10, 'min_quantity' => 2, 'status' => 'active', 'unit' => 'pieces', 'category' => 'supplies', 'unit_price' => 5.00, 'expiry_date' => null],
    'batches' => [],
    'expiryAlerts' => [],
    'supplier_links' => [],
    'stock_movements' => [],
    'batchPage' => 1,
    'batchPages' => 1,
    'return_to' => 'inventory/low-stock',
    'record_revision' => str_repeat('a', 64),
    'canEdit' => true,
    'canDelete' => false,
];
$invShowHtml = renderViewContent('inventory/show.php', $invShowData, ['inventory:view', 'inventory:edit'], 'inventory/5');
$invShowDecoded = html_entity_decode($invShowHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8');
check(str_contains($invShowDecoded, 'inventory/usage?item_id=5&return_to=inventory%2F5'), 'Rendered inventory/show links Record usage with item_id and return_to=inventory/5');
$invShowViewer = renderViewContent('inventory/show.php', $invShowData, ['inventory:view'], 'inventory/5');
$invShowViewerDecoded = html_entity_decode($invShowViewer, ENT_QUOTES | ENT_HTML5, 'UTF-8');
check(!str_contains($invShowViewerDecoded, 'inventory/usage?item_id='), 'Rendered inventory/show hides Record usage without inventory:edit');

// Confirm Inventory::usage() sanitizes GET return_to (safe relative accepted, external rejected)
$baseCtrlRef = new ReflectionClass(\App\Controllers\BaseController::class);
$invRef = new ReflectionClass(\App\Controllers\Inventory::class);
$invCtrl = $invRef->newInstanceWithoutConstructor();
$sanitize = $baseCtrlRef->getMethod('sanitizeInternalReturnTo');
check($sanitize->invoke($invCtrl, 'inventory/usage-history', ['inventory']) === 'inventory/usage-history', 'sanitizeInternalReturnTo accepts inventory/usage-history');
check($sanitize->invoke($invCtrl, 'inventory/5', ['inventory']) === 'inventory/5', 'sanitizeInternalReturnTo accepts inventory/5');
check($sanitize->invoke($invCtrl, 'https://evil.example/inventory', ['inventory']) === null, 'sanitizeInternalReturnTo rejects external URL');
check($sanitize->invoke($invCtrl, 'finance/12', ['inventory']) === null, 'sanitizeInternalReturnTo rejects disallowed prefix');

echo "PASS: Issue #36 rendered checks verified ($assertions assertions across EN/AR users/show, studio_status, and rendered inventory return_to)\n";
