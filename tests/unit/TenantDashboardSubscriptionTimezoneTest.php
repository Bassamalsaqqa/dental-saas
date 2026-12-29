<?php

namespace Tests\Unit;

use App\Controllers\ControlPlane\Clinics;
use App\Libraries\ApiRuntimeContext;
use App\Models\ClinicModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\ClinicUserModel;
use App\Models\RoleModel;
use App\Models\UserModel;
use App\Models\UserRoleModel;
use App\Services\ControlPlaneSubscriptionService;
use App\Services\OnboardingService;
use App\Services\PermissionService;
use App\Services\PlanGuard;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;

final class TenantDashboardSubscriptionTimezoneTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected $db;
    private string $originalTimezone;
    private array $operator;
    private array $createdClinicIds = [];
    private array $createdUserIds = [];
    private array $createdPlanRequestIds = [];

    private ?int $dashboardFixtureGrantId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = Database::connect();
        $this->originalTimezone = date_default_timezone_get();
        // These subscription tests need explicit tenant-role dashboard authority.
        // Legacy global assignments and auth groups no longer supply tenant permissions.
        $manager = (new RoleModel())->getBySlug('practice_manager') ?: (new RoleModel())->getBySlug('clinic_admin');
        $permission = $this->db->table('permissions')->where('module', 'dashboard')->where('action', 'view')->get()->getRowArray();
        $this->assertNotEmpty($manager);
        $this->assertNotEmpty($permission);
        if (!$this->db->table('role_permissions')->where('role_id', $manager['id'])->where('permission_id', $permission['id'])->countAllResults()) {
            $this->db->table('role_permissions')->insert(['role_id' => $manager['id'], 'permission_id' => $permission['id'], 'granted' => 1]);
            $this->dashboardFixtureGrantId = (int) $this->db->insertID();
        }


        $this->operator = $this->db->table('users')->select('users.*')
            ->join('user_roles', 'user_roles.user_id = users.id')
            ->join('roles', 'roles.id = user_roles.role_id')
            ->where('roles.slug', 'super_admin')
            ->where('users.active', 1)
            ->get()->getRowArray();
        $this->assertNotEmpty($this->operator, 'Local bootstrap must have an active CP operator.');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);

        while ($this->db->transDepth > 0) {
            $this->db->transRollback();
        }
        $this->db->resetTransStatus();
        if ($this->dashboardFixtureGrantId !== null) {
            $this->db->table('role_permissions')->where('id', $this->dashboardFixtureGrantId)->delete();
        }

        foreach ($this->createdPlanRequestIds as $reqId) {
            $this->db->table('plan_requests')->where('id', $reqId)->delete();
        }

        foreach ($this->createdClinicIds as $clinicId) {
            foreach (['clinic_subscriptions', 'plan_requests', 'settings', 'plan_audits', 'clinic_users'] as $table) {
                $this->db->table($table)->where('clinic_id', $clinicId)->delete();
            }
            $audits = $this->db->table('control_plane_audits')->get()->getResultArray();
            foreach ($audits as $audit) {
                $meta = json_decode($audit['metadata_json'] ?? '{}', true) ?: [];
                if ((int) ($meta['clinic_id'] ?? 0) === $clinicId) {
                    $this->db->table('control_plane_audits')->where('id', $audit['id'])->delete();
                }
            }
            $this->db->table('clinics')->where('id', $clinicId)->delete();
        }

        foreach ($this->createdUserIds as $userId) {
            foreach (['user_roles', 'users_groups'] as $table) {
                $this->db->table($table)->where('user_id', $userId)->delete();
            }
            $this->db->table('users')->where('id', $userId)->delete();
        }

        // Clear session and runtime state
        if (session_status() === PHP_SESSION_ACTIVE) {
            session()->destroy();
        }
        $_SESSION = [];

        parent::tearDown();
    }

    private function generateRfcUuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // version 4
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80); // variant RFC 4122
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Helper to create a checked test clinic with subscription and admin user using valid RFC UUIDs.
     */
    private function createFixtureClinic(string $subStatus = 'active', ?string $startAt = null, ?string $endAt = null): array
    {
        $token = bin2hex(random_bytes(6));
        $uuid = $this->generateRfcUuidV4();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid);

        $clinicModel = new ClinicModel();
        $clinicId = (int) $clinicModel->insert([
            'name' => 'TZ Fixture ' . $token,
            'status' => 'active',
            'slug' => 'tz-fixture-' . $token,
            'uuid' => $uuid,
        ]);
        $this->assertGreaterThan(0, $clinicId, 'Clinic fixture insertion must return valid ID.');
        $this->createdClinicIds[] = $clinicId;

        $userModel = new UserModel();
        $userPassword = 'Test-password-123!';
        $userId = (int) $userModel->insert([
            'email' => 'tz-user-' . $token . '@example.test',
            'username' => 'tz_user_' . $token,
            'password' => $userPassword,
            'first_name' => 'Timezone',
            'last_name' => 'Tester',
            'active' => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->assertGreaterThan(0, $userId, 'User fixture insertion must return valid ID.');
        $this->createdUserIds[] = $userId;

        // IonAuth members group
        $memberGroup = $this->db->table('groups')->where('name', 'members')->get()->getRowArray();
        if ($memberGroup) {
            $this->db->table('users_groups')->insert([
                'user_id' => $userId,
                'group_id' => $memberGroup['id'],
            ]);
        }

        // Manager role
        $roleModel = new RoleModel();
        $role = $roleModel->getBySlug('practice_manager') ?: $roleModel->getBySlug('clinic_admin');
        $this->assertNotEmpty($role, 'System must have practice_manager or clinic_admin role.');

        // Clinic user membership
        $clinicUserModel = (new ClinicUserModel())->withoutTenantScope();
        $membershipId = (int) $clinicUserModel->insert([
            'clinic_id' => $clinicId,
            'user_id' => $userId,
            'role_id' => $role['id'],
            'status' => 'active',
        ]);
        $this->assertGreaterThan(0, $membershipId, 'Membership fixture insertion must return valid ID.');

        // User role assignment
        (new UserRoleModel())->assignRole($userId, $role['id'], (int) $this->operator['id']);

        // Subscription
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();
        $this->assertNotEmpty($plan, 'Active plan must exist.');

        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();
        $subId = (int) $subModel->insert([
            'clinic_id' => $clinicId,
            'plan_id' => $plan['id'],
            'status' => $subStatus,
            'start_at' => $startAt ?? ClinicSubscriptionModel::nowUtc(),
            'end_at' => $endAt,
        ]);
        $this->assertGreaterThan(0, $subId, 'Subscription fixture insertion must return valid ID.');

        return [
            'clinic_id' => $clinicId,
            'user_id' => $userId,
            'email' => 'tz-user-' . $token . '@example.test',
            'password' => $userPassword,
            'role_id' => $role['id'],
            'membership_id' => $membershipId,
            'subscription_id' => $subId,
        ];
    }

    private function postWithCsrf(string $path, array $data, array $session = [], array $headers = [])
    {
        $security = service('security');
        $securityConfig = config('Security');
        $tokenName = (string) $securityConfig->tokenName;
        $tokenHash = (string) $security->getHash();
        $cookieName = (string) $securityConfig->cookieName;

        $mergedData = array_merge($data, [$tokenName => $tokenHash]);
        $mergedHeaders = array_merge($headers, [
            'Cookie' => $cookieName . '=' . $tokenHash,
            'X-CSRF-TOKEN' => $tokenHash,
        ]);

        return $this
            ->withSession($session)
            ->withHeaders($mergedHeaders)
            ->post($path, $mergedData);
    }

    private function subscriptionResultPath(
        \CodeIgniter\Test\TestResponse|\CodeIgniter\HTTP\RedirectResponse $response,
        int $clinic
    ): string {
        if ($response instanceof \CodeIgniter\Test\TestResponse) {
            $response->assertStatus(302);
            $response = $response->response();
        }
        $location = $response->getHeaderLine('Location');
        $path = "controlplane/clinics/$clinic";
        $query = (string) parse_url($location, PHP_URL_QUERY);
        $this->assertMatchesRegularExpression('/^section=subscription&result=[a-f0-9]{32}$/D', $query);
        $this->assertSame(base_url("$path?$query") . '#clinic-subscription', $location);
        $this->assertSame((int) $this->operator['id'], (int) session('user_id'));
        $this->assertNull(session()->getFlashdata('error'));
        $this->assertNull(session()->getFlashdata('success'));
        return "/$path?$query";
    }

    private function assertClinicNotice(string $path, string $label, string $role = 'alert', string $locale = 'en',
        string $section = 'subscription'): \DOMXPath
    {
        // Follow the redirect with the same session, including both tabs' temporary results.
        service('superglobals')->setGlobalArray('post', []);
        $page = $this->withSession()->withHeaders([])->get($path);
        $page->assertStatus(200);
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadHTML($page->response()->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        $dom = new \DOMXPath($doc);
        $this->assertSame($locale, $dom->evaluate('string(/html/@lang)'));
        $this->assertSame($locale === 'ar' ? 'rtl' : 'ltr', $dom->evaluate('string(/html/@dir)'));
        $notice = "//*[@id='clinic-$section']//*[@role='$role' and @autofocus]";
        $this->assertSame(1, $dom->query($notice)->length);
        $message = lang($label, [], $locale);
        $this->assertNotSame($label, $message);
        $this->assertSame($message, trim($dom->evaluate("string($notice)")));
        $this->assertSame(1, substr_count($doc->textContent, $message));
        return $dom;
    }

    private function assertSubscriptionFeedback($response, int $clinic, string $label, string $role = 'alert',
        string $locale = 'en'): \DOMXPath
    {
        return $this->assertClinicNotice($this->subscriptionResultPath($response, $clinic), $label, $role, $locale);
    }

    // -------------------------------------------------------------------------
    // 1. Strict Parsing and Grammar Validation
    // -------------------------------------------------------------------------

    public function testStrictParsingRejectsMalformedRelativeAndOverflowDates(): void
    {
        // Null and empty strings are valid open-ended indicators
        $this->assertNull(ClinicSubscriptionModel::parseUtcTimestamp(null));
        $this->assertNull(ClinicSubscriptionModel::parseUtcTimestamp(''));
        $this->assertNull(ClinicSubscriptionModel::parseUtcTimestamp('   '));

        // Relative text must be strictly rejected (not normalized)
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('yesterday'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('tomorrow'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('+1 day'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('now'));

        // Impossible calendar dates must fail closed (not rollover to March 2)
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-02-30 00:00:00'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-04-31 12:00:00'));

        // Leap day verification: 2024 is leap year, 2026 is not
        $this->assertIsInt(ClinicSubscriptionModel::parseUtcTimestamp('2024-02-29 12:00:00'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-02-29 12:00:00'));

        // Lower and upper accepted year bounds (1000 - 9999)
        $this->assertIsInt(ClinicSubscriptionModel::parseUtcTimestamp('1000-01-01 00:00:00'));
        $this->assertIsInt(ClinicSubscriptionModel::parseUtcTimestamp('9999-12-31 23:59:59'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('0999-12-31 23:59:59'));

        // Overflow hours and minutes must fail closed
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15 25:00:00'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15 12:60:00'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15 12:00:60'));

        // Zero dates and partial dates must fail closed
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('0000-00-00 00:00:00'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15 16:37'));

        // Unsupported, extreme, or malformed offsets
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13+99:99'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13-25:00'));
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13+14:01'), 'Offset above +14:00 must fail closed');
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13-12:01'), 'Offset below -12:00 must fail closed');
        $this->assertFalse(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13-14:00'), 'Offset -14:00 is not a valid negative offset');

        // Valid offset extremes (+14:00 and -12:00)
        $this->assertIsInt(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13+14:00'));
        $this->assertIsInt(ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13-12:00'));

        // Valid canonical UTC formats
        $expectedInstant = 1789490233; // 2026-09-15 16:37:13 UTC
        $this->assertSame($expectedInstant, ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15 16:37:13'));
        $this->assertSame($expectedInstant, ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13Z'));
        $this->assertSame($expectedInstant, ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T16:37:13+00:00'));
        $this->assertSame($expectedInstant, ClinicSubscriptionModel::parseUtcTimestamp('2026-09-15T19:37:13+03:00'));

        // evaluateStanding fails closed on malformed dates
        $standing = ClinicSubscriptionModel::evaluateStanding([
            'status' => 'active',
            'start_at' => '2026-02-30 00:00:00',
            'end_at' => null,
        ]);
        $this->assertFalse($standing['is_valid']);
        $this->assertSame('MALFORMED_START_AT', $standing['reason']);

        $standingEnd = ClinicSubscriptionModel::evaluateStanding([
            'status' => 'active',
            'start_at' => '2026-09-15 16:37:13',
            'end_at' => 'yesterday',
        ]);
        $this->assertFalse($standingEnd['is_valid']);
        $this->assertSame('MALFORMED_END_AT', $standingEnd['reason']);

        // formatDisplay safe bounded behavior
        $this->assertSame('2026-09-15 19:37:13', ClinicSubscriptionModel::formatDisplay('2026-09-15 16:37:13', 'Y-m-d H:i:s', 'Asia/Jerusalem'));
        $this->assertSame('2026-09-15 16:37:13', ClinicSubscriptionModel::formatDisplay('2026-09-15 16:37:13', 'Y-m-d H:i:s', 'Invalid/Timezone'), 'Invalid timezone in formatDisplay must fall back to UTC without exception');
        $this->assertSame('--', ClinicSubscriptionModel::formatDisplay('corrupt-date', 'Y-m-d H:i:s'));
    }

    // -------------------------------------------------------------------------
    // 2. Control Plane Normalization & DST Gap/Fold Handling
    // -------------------------------------------------------------------------

    public function testControlPlaneNormalizationAndDstGapPolicy(): void
    {
        $controller = new Clinics();
        $ref = new \ReflectionClass($controller);
        $normalize = $ref->getMethod('normalizeDateTime');
        $normalize->setAccessible(true);

        // 1. Minute-only datetime-local input strictly resets seconds to :00
        date_default_timezone_set('Asia/Jerusalem');
        $minOnlyResult = $normalize->invoke($controller, '2026-09-15T19:37');
        $this->assertSame('2026-09-15 16:37:00', $minOnlyResult, 'Minute-only input must reset seconds to :00');

        // 2. Rejection of invalid display timezone (fails closed, no silent UTC fallback)
        $this->assertNull($normalize->invoke($controller, '2026-09-15T19:37:00', 'Invalid/Timezone'));

        // 3. Rejection of calendar overflow and relative terms
        $this->assertNull($normalize->invoke($controller, '2026-02-30T10:00'));
        $this->assertNull($normalize->invoke($controller, '2026-09-15 25:00:00'));
        $this->assertNull($normalize->invoke($controller, 'yesterday'));
        $this->assertNull($normalize->invoke($controller, 'tomorrow'));

        // 4. DST spring-forward gap in America/New_York (jump from 02:00 to 03:00 on 2026-03-08)
        // Local time 02:30 does not exist in America/New_York on that date; must return null (fail closed)
        date_default_timezone_set('America/New_York');
        $nonexistentDstTime = '2026-03-08T02:30';
        $this->assertNull($normalize->invoke($controller, $nonexistentDstTime), 'Nonexistent local time during DST gap must fail closed');

        // Valid local times before and after the gap normalize correctly
        $beforeGap = $normalize->invoke($controller, '2026-03-08T01:30'); // 01:30 EST (UTC-5) -> 06:30:00 UTC
        $this->assertSame('2026-03-08 06:30:00', $beforeGap);

        $afterGap = $normalize->invoke($controller, '2026-03-08T03:30'); // 03:30 EDT (UTC-4) -> 07:30:00 UTC
        $this->assertSame('2026-03-08 07:30:00', $afterGap);

        // 5. DST fall-back ambiguous fold in America/New_York (repetition of 01:00-02:00 on 2026-11-01)
        // Offset-free local time 01:30 is ambiguous (occurs in both EDT UTC-4 and EST UTC-5); must return null (fail closed)
        $ambiguousFoldTime = '2026-11-01T01:30';
        $this->assertNull($normalize->invoke($controller, $ambiguousFoldTime), 'Ambiguous local time during DST fold must fail closed');

        // When operator provides explicit offset, the fold ambiguity is resolved
        $explicitEdt = $normalize->invoke($controller, '2026-11-01T01:30:00-04:00');
        $this->assertSame('2026-11-01 05:30:00', $explicitEdt);

        $explicitEst = $normalize->invoke($controller, '2026-11-01T01:30:00-05:00');
        $this->assertSame('2026-11-01 06:30:00', $explicitEst);
    }

    // -------------------------------------------------------------------------
    // 3. Finite Duration Extension Cannot Become Unlimited Entitlement
    // -------------------------------------------------------------------------

    public function testInvalidExtensionDoesNotBecomeUnlimitedEntitlement(): void
    {
        // 1. resolveEndAt failure behavior
        $this->assertFalse(ClinicSubscriptionModel::resolveEndAt('invalid_duration', '2026-09-15 16:37:13'));
        $this->assertFalse(ClinicSubscriptionModel::resolveEndAt('monthly', 'corrupted-base-date'));
        $this->assertFalse(ClinicSubscriptionModel::resolveEndAt('yearly', null));
        $this->assertNull(ClinicSubscriptionModel::resolveEndAt('lifetime', null), 'Explicit lifetime returns null');

        // 2. Valid finite extensions
        $monthly = ClinicSubscriptionModel::resolveEndAt('monthly', '2026-09-15 16:37:13');
        $this->assertSame('2026-10-15 16:37:13', $monthly);
        $yearly = ClinicSubscriptionModel::resolveEndAt('yearly', '2026-09-15 16:37:13');
        $this->assertSame('2027-09-15 16:37:13', $yearly);

        // 3. Controller extendSubscription with corrupted base or invalid duration rejects write
        $fixture = $this->createFixtureClinic('active', '2026-09-15 16:37:13', '2026-10-15 16:37:13');
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        // Simulate operator session
        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];
        session()->set($operatorSession);

        // POST invalid duration to extend route
        $extendUrl = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/extend';
        $res = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'invalid_duration',
        ], $operatorSession);
        $res->assertStatus(302);

        // Prove row end_at is NOT corrupted to NULL
        $fresh = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-10-15 16:37:13', $fresh['end_at'], 'Database end_at must remain unchanged and never become null on extension failure');
    }

    // -------------------------------------------------------------------------
    // 4. Actual Registered Entry Routes: Login and Clinic Selection
    // -------------------------------------------------------------------------

    public function testActualRegisteredLoginAndClinicSelectRoutesToDashboard(): void
    {
        $fixture1 = $this->createFixtureClinic();
        $fixture2 = $this->createFixtureClinic();

        $userId = $fixture1['user_id'];
        $userEmail = $fixture1['email'];
        $userPassword = $fixture1['password'];

        // Assign user to second clinic as well
        $roleModel = new RoleModel();
        $role = $roleModel->getBySlug('practice_manager') ?: $roleModel->getBySlug('clinic_admin');
        (new ClinicUserModel())->withoutTenantScope()->insert([
            'clinic_id' => $fixture2['clinic_id'],
            'user_id' => $userId,
            'role_id' => $role['id'],
            'status' => 'active',
        ]);

        // 1. Submit actual POST /auth/login
        $loginResult = $this->postWithCsrf('/auth/login', [
            'identity' => $userEmail,
            'password' => $userPassword,
        ]);
        // Multi-clinic user should be redirected to /clinic/select
        $loginResult->assertStatus(302);
        $this->assertStringContainsString('/clinic/select', $loginResult->response()->getHeaderLine('Location'));

        // 2. Submit actual POST /clinic/select with fixture1 clinic_id
        $selectResult = $this->postWithCsrf('/clinic/select', [
            'clinic_id' => (string) $fixture1['clinic_id'],
        ], session()->get());
        $selectResult->assertStatus(302);
        $this->assertStringContainsString('/dashboard', $selectResult->response()->getHeaderLine('Location'));

        // Verify session state after selection
        $this->assertSame((int) $fixture1['clinic_id'], (int) session()->get('active_clinic_id'));
        $this->assertFalse((bool) session()->get('global_mode'));
        $this->assertSame((int) $role['id'], (int) session()->get('active_clinic_role_id'));

        // 3. Request actual GET /dashboard through full filter pipeline
        $dashResult = $this->withSession(session()->get())->get('/dashboard');
        $dashResult->assertStatus(200);
        $this->assertStringContainsString('<h1>' . lang('Studio.clinicWork'), $dashResult->response()->getBody());

        // 4. Test selecting non-member clinic fails closed
        $invalidSelectResult = $this->postWithCsrf('/clinic/select', [
            'clinic_id' => '999999', // non-existent/non-member
        ], session()->get());
        $invalidSelectResult->assertStatus(302);
        $this->assertSame(lang('Studio.chooseClinicAgain'), session()->getFlashdata('error'));
        $this->assertSame((int) $fixture1['clinic_id'], (int) session()->get('active_clinic_id'));
    }

    // -------------------------------------------------------------------------
    // 5. Actual Registered Entry Routes: Control Plane Impersonation
    // -------------------------------------------------------------------------

    public function testActualRegisteredControlPlaneImpersonationRouteToDashboard(): void
    {
        $fixture = $this->createFixtureClinic();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];
        session()->set($operatorSession);

        // Submit actual POST /controlplane/impersonate
        $impersonateResult = $this->postWithCsrf('/controlplane/impersonate', [
            'clinic_id' => $fixture['clinic_id'],
        ], $operatorSession);
        $impersonateResult->assertStatus(302);
        $this->assertStringContainsString('/dashboard', $impersonateResult->response()->getHeaderLine('Location'));

        // Assert session transitions: global_mode false, impersonated flags set
        $this->assertFalse((bool) session()->get('global_mode'));
        $this->assertTrue((bool) session()->get('is_impersonating'));
        $this->assertSame((int) $fixture['clinic_id'], (int) session()->get('active_clinic_id'));
        $this->assertSame((int) $fixture['clinic_id'], (int) session()->get('impersonated_clinic_id'));

        // Request actual GET /dashboard
        $dashResult = $this->withSession(session()->get())->get('/dashboard');
        $dashResult->assertStatus(200);
        $this->assertStringContainsString('<h1>' . lang('Studio.clinicWork'), $dashResult->response()->getBody());

        $visitField = '~name="impersonation_visit" value="([a-f0-9]{32})"~';
        $this->assertSame(1, preg_match($visitField, $dashResult->response()->getBody(), $first));
        $exitPath = '/controlplane/impersonation/exit';
        $this->postWithCsrf($exitPath, ['impersonation_visit' => $first[1]], session()->get())->assertStatus(302);
        $this->assertTrue(session()->get('global_mode'));
        $this->postWithCsrf('/controlplane/impersonate', [
            'clinic_id' => $fixture['clinic_id'],
        ], session()->get())->assertStatus(302);

        // A suspension during an active visit must still leave the audited way out.
        $this->db->table('clinics')->where('id', $fixture['clinic_id'])->update(['status' => 'suspended']);
        $blocked = $this->withSession(session()->get())->get('/dashboard');
        $blocked->assertStatus(404);
        $body = $blocked->response()->getBody();
        $this->assertStringContainsString('/controlplane/impersonation/exit', $body);
        $this->assertStringNotContainsString('dashboard-header', $body);
        $this->assertFalse(session()->get('global_mode'));
        $this->assertTrue(session()->get('is_impersonating'));
        $events = fn() => $this->db->table('control_plane_audits')->where('event_type','impersonation_end')->countAllResults();
        $before = $events();
        $this->assertSame(1, preg_match($visitField, $body, $current));
        $this->assertNotSame($first[1], $current[1]);
        foreach ([[], ['impersonation_visit' => $first[1]]] as $obsolete) {
            try {
                $this->postWithCsrf($exitPath, $obsolete, session()->get())->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $exception) {
                $this->assertSame(404, $exception->getCode());
            }
            $this->assertSame($before, $events());
            $this->assertFalse(session()->get('global_mode'));
            $this->assertTrue(session()->get('is_impersonating'));
            $this->assertSame((int) $fixture['clinic_id'], session()->get('impersonated_clinic_id'));
        }
        $exit = $this->postWithCsrf($exitPath, ['impersonation_visit' => $current[1]], session()->get());
        $exit->assertStatus(302);
        $this->assertSame($before + 1, $events());
        $this->assertTrue(session()->get('global_mode'));
        $this->assertNull(session()->get('is_impersonating'));

        try {
            $denial = $this->postWithCsrf('/controlplane/impersonate', ['clinic_id' => $fixture['clinic_id']], session()->get());
            $denial->assertStatus(404);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $exception) {
            $this->assertSame(404, $exception->getCode());
        }
        $this->assertTrue(session()->get('global_mode'));
        $this->assertNull(session()->get('active_clinic_id'));
    }

    // -------------------------------------------------------------------------
    // 6. Guard Path Boundary Agreement (Exact Start, End, Paused, Canceled)
    // -------------------------------------------------------------------------

    public function testRenewalGrace(): void
    {
        if (!$this->db->fieldExists('grace_days', 'clinic_subscriptions')) {
            $this->markTestSkipped('Requires subscription grace schema');
        }
        $now = time();
        $fixture = $this->createFixtureClinic('active', gmdate('Y-m-d H:i:s', $now-259200), gmdate('Y-m-d H:i:s', $now-86400));
        $id = $fixture['subscription_id'];
        $clinic = $fixture['clinic_id'];
        $model = (new ClinicSubscriptionModel())->withoutTenantScope();
        $admin = ['identity'=>$this->operator['email'], 'email'=>$this->operator['email'], 'user_id'=>(int)$this->operator['id'],
            'last_check'=>$now, 'logged_in'=>true, 'global_mode'=>true];
        $tenant = ['identity'=>$fixture['email'], 'email'=>$fixture['email'], 'user_id'=>$fixture['user_id'],
            'last_check'=>$now, 'logged_in'=>true, 'global_mode'=>false, 'active_clinic_id'=>$clinic];
        $route = "/controlplane/clinics/$clinic/subscription";
        $tokens = static function () use ($model, $id) {
            $row = $model->find($id);
            return ['expected_subscription_id'=>$id, 'expected_grace_days'=>(string)$row['grace_days'],
                'expected_end_at'=>$row['end_at'], 'expected_updated_at'=>$row['updated_at'] ?? '__NULL__'];
        };
        $initial = $tokens();
        $result = $this->postWithCsrf("$route/grace", $initial + ['grace_days'=>'2'], $admin);
        $dom = $this->assertSubscriptionFeedback($result, $clinic, 'UI.subscriptionCode_grace_saved', 'status');
        $this->assertSame('1', $dom->evaluate('string(//input[@name="renew_today"]/@value)'));
        $this->assertSame(lang('UI.renewToday'), $dom->evaluate('string(//*[@data-term-review]/@data-term-review)'));
        $this->assertSame(lang('Studio.pcNewTerm'), $dom->evaluate('string(//label[@for="clinic-duration"])'));
        $this->assertCount(2, $dom->query('//*[@data-term-label]/bdi[@dir="ltr" and contains(., " UTC")]'));
        $this->assertSame('2', $dom->evaluate('string(//input[@name="grace_days"]/@value)'));
        $this->assertStringContainsString('Grace period ends', $dom->document->textContent);
        $this->assertSame('GRACE', ClinicSubscriptionModel::evaluateStanding($model->find($id), $now+86399)['reason']);
        $this->assertSame('EXPIRED', ClinicSubscriptionModel::evaluateStanding($model->find($id), $now+86400)['reason']);
        $this->postWithCsrf("$route/grace", $initial + ['grace_days'=>'5'], $admin);
        $this->assertSame(2, (int)$model->find($id)['grace_days']);
        $this->withSession($tenant)->get('/dashboard')->assertSee('Grace period ends');
        $this->postWithCsrf("$route/grace", $tokens() + ['grace_days'=>'0'], $admin);
        $this->withSession($tenant)->get('/dashboard')->assertSee(lang('UI.subscriptionReadOnly'));
        $this->withSession($tenant)->get('/language/switch/ar?return_to=dashboard')->assertRedirectTo(base_url('dashboard'));
        $this->assertSame('ar', session('ui_locale'));
        $this->withSession($tenant + ['ui_locale'=>'ar'])->get('/dashboard')->assertSee(lang('UI.subscriptionReadOnly', [], 'ar'));
        try {
            $this->postWithCsrf('/language/switch', ['ui_language'=>'en'], $tenant);
            $this->fail('An expired clinic cannot update language settings.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertSame(404, $e->getCode());
        }
        $this->withSession($tenant)->get('/language/switch/en?return_to=dashboard')->assertRedirectTo(base_url('dashboard'));
        try {
            $this->withSession($tenant)->get('/patient/create');
            $this->fail('Expired clinic must not reach registration.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertSame(404, $e->getCode());
        }
        $result = $this->postWithCsrf("$route/extend", $tokens() + ['duration'=>'monthly','renew_today'=>'1'], $admin);
        $this->assertSubscriptionFeedback($result, $clinic, 'UI.subscriptionCode_extended', 'status');
        $this->assertSame('ACTIVE', ClinicSubscriptionModel::evaluateStanding($model->find($id))['reason']);
        $this->assertGreaterThanOrEqual($now, strtotime($model->find($id)['end_at'].' UTC -1 month'));
        $this->withSession($tenant)->get('/dashboard')->assertDontSee(lang('UI.subscriptionReadOnly'));
    }

    public function testGuardPathBoundaryAgreement(): void
    {
        $now = time();

        // Exact start equality: start_at == now -> Allowed
        $exactStartSub = $this->createFixtureClinic('active', gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now + 3600));
        $sessionStart = [
            'identity' => $exactStartSub['email'],
            'email' => $exactStartSub['email'],
            'user_id' => $exactStartSub['user_id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => false,
            'active_clinic_id' => $exactStartSub['clinic_id'],
        ];
        $resStart = $this->withSession($sessionStart)->get('/dashboard');
        $resStart->assertStatus(200);

        // At exact expiry, only a migrated clinic can open the read-only dashboard.
        $exactEndSub = $this->createFixtureClinic('active', gmdate('Y-m-d H:i:s', $now - 3600), gmdate('Y-m-d H:i:s', $now));
        $sessionEnd = [
            'identity' => $exactEndSub['email'],
            'email' => $exactEndSub['email'],
            'user_id' => $exactEndSub['user_id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => false,
            'active_clinic_id' => $exactEndSub['clinic_id'],
        ];
        if ($this->db->fieldExists('grace_days', 'clinic_subscriptions')) {
            $page = $this->withSession($sessionEnd)->get('/dashboard');
            $page->assertStatus(200);
            $page->assertSee(lang('UI.subscriptionReadOnly'));
        } else {
            try {
                $this->withSession($sessionEnd)->get('/dashboard');
                $this->fail('Exact end equality must fail closed with 404 on legacy schemas.');
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
                $this->assertSame(404, $e->getCode());
            }
        }

        // Genuine future start -> NOT_STARTED (404)
        $futureSub = $this->createFixtureClinic('active', gmdate('Y-m-d H:i:s', $now + 7200), null);
        $sessionFuture = [
            'identity' => $futureSub['email'],
            'email' => $futureSub['email'],
            'user_id' => $futureSub['user_id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => false,
            'active_clinic_id' => $futureSub['clinic_id'],
        ];
        try {
            $this->withSession($sessionFuture)->get('/dashboard');
            $this->fail('Future start must fail closed with 404.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertSame(404, $e->getCode());
        }

        // Paused subscription -> 404
        $pausedSub = $this->createFixtureClinic('paused', gmdate('Y-m-d H:i:s', $now - 3600), null);
        $sessionPaused = [
            'identity' => $pausedSub['email'],
            'email' => $pausedSub['email'],
            'user_id' => $pausedSub['user_id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => false,
            'active_clinic_id' => $pausedSub['clinic_id'],
        ];
        try {
            $this->withSession($sessionPaused)->get('/dashboard');
            $this->fail('Paused subscription must fail closed with 404.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertSame(404, $e->getCode());
        }

        // Canceled subscription -> 404
        $canceledSub = $this->createFixtureClinic('canceled', gmdate('Y-m-d H:i:s', $now - 3600), null);
        $sessionCanceled = [
            'identity' => $canceledSub['email'],
            'email' => $canceledSub['email'],
            'user_id' => $canceledSub['user_id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => false,
            'active_clinic_id' => $canceledSub['clinic_id'],
        ];
        try {
            $this->withSession($sessionCanceled)->get('/dashboard');
            $this->fail('Canceled subscription must fail closed with 404.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    // -------------------------------------------------------------------------
    // 7. Real Onboarding under Asia/Jerusalem and Request under UTC Bootstrap
    // -------------------------------------------------------------------------

    public function testOnboardingUnderAsiaJerusalemControllerAndAccessUnderUtcFilter(): void
    {
        // 1. Controller execution phase: PHP process timezone is Asia/Jerusalem (UTC+3)
        date_default_timezone_set('Asia/Jerusalem');

        $sessionData = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];
        session()->set($sessionData);
        session()->remove('active_clinic_id');

        $token = bin2hex(random_bytes(6));
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();
        $adminEmail = 'jerusalem-admin-' . $token . '@example.test';
        $adminPassword = 'Test-password-123!';

        $dto = [
            'clinic_name' => 'Jerusalem Clinic ' . $token,
            'admin_name' => 'Jerusalem Administrator',
            'admin_email' => $adminEmail,
            'admin_password' => $adminPassword,
            'plan_id' => $plan['id'],
        ];

        $service = new OnboardingService();
        $clinicId = $service->createClinicWithAdmin($dto, (int) $this->operator['id']);
        $this->createdClinicIds[] = $clinicId;

        $createdUser = $this->db->table('users')->where('email', $adminEmail)->get()->getRowArray();
        $this->assertNotEmpty($createdUser);
        $this->createdUserIds[] = (int) $createdUser['id'];

        // Confirm database record was stored in canonical UTC, NOT in local Asia/Jerusalem
        $sub = (new ClinicSubscriptionModel())->withoutTenantScope()->getCurrentSubscription($clinicId);
        $this->assertNotEmpty($sub);
        $parsedSubTime = strtotime($sub['start_at'] . ' UTC');
        $this->assertEqualsWithDelta(time(), $parsedSubTime, 2, 'start_at must be persisted as UTC instant');

        // 2. Filter execution phase: Reset PHP process timezone to UTC bootstrap
        date_default_timezone_set('UTC');

        $userSession = [
            'identity' => $adminEmail,
            'email' => $adminEmail,
            'user_id' => (int) $createdUser['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => false,
            'active_clinic_id' => $clinicId,
        ];
        $_SESSION = $userSession;
        session()->set($userSession);

        $res = $this->withSession($userSession)->get('/dashboard');
        $res->assertStatus(200);
        $this->assertStringContainsString('<h1>' . lang('Studio.clinicWork'), $res->response()->getBody());
    }

    // -------------------------------------------------------------------------
    // 8. Control Plane Dashboard UTC expiry window
    // -------------------------------------------------------------------------

    public function testDashboardExpiryWindowUsesUtc(): void
    {
        // Test 30-day window is exactly 30 days regardless of process timezone
        date_default_timezone_set('Asia/Jerusalem');
        $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $thirtyDaysUtc = $nowUtc->modify('+30 days');
        $this->assertSame(30 * 86400, $thirtyDaysUtc->getTimestamp() - $nowUtc->getTimestamp(), '30-day window must be exactly 720 hours in UTC');
    }

    // -------------------------------------------------------------------------
    // 9. Pre-Validation Zero Mutation: Start Subscription
    // -------------------------------------------------------------------------

    public function testStartSubscriptionRejectsInvalidDurationWithZeroMutation(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $baselineSub = $subModel->find($fixture['subscription_id']);
        $baselineSubCount = $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults();
        $baselineAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_start')->countAllResults();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $url = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/start';
        $review = (new ControlPlaneSubscriptionService())->replacementReview($fixture['clinic_id']);
        foreach ([[], ['duration' => ''], ['duration' => 'invalid_or_overflow_duration']] as $term) {
            $res = $this->postWithCsrf($url, [
                'plan_id' => $baselineSub['plan_id'], 'expected_subscription_review' => $review['revision'],
            ] + $term, $operatorSession);
            $this->assertSubscriptionFeedback($res, $fixture['clinic_id'], 'UI.subscriptionCode_invalid_duration');
        }

        // Assert zero mutation on existing subscription
        $currentSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $currentSub['status'], 'Existing subscription must remain active.');
        $this->assertSame($baselineSub['start_at'], $currentSub['start_at'], 'Existing start_at must be unchanged.');
        $this->assertSame($baselineSub['end_at'], $currentSub['end_at'], 'Existing end_at must be unchanged.');
        $this->assertNull($currentSub['canceled_at'], 'Existing canceled_at must remain null.');
        $this->assertNull($currentSub['canceled_reason'], 'Existing canceled_reason must remain null.');

        // Assert no new subscription and no audit record
        $currentSubCount = $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults();
        $this->assertSame($baselineSubCount, $currentSubCount, 'Subscription count must remain exactly equal to baseline.');

        $currentAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_start')->countAllResults();
        $this->assertSame($baselineAuditCount, $currentAuditCount, 'No audit record must be written on validation failure.');
    }

    // -------------------------------------------------------------------------
    // 10. Pre-Validation Zero Mutation: Plan Request Approval
    // -------------------------------------------------------------------------

    public function testPlanRequestApproveRejectsInvalidDurationWithZeroMutation(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();

        $reqModel = (new \App\Models\PlanRequestModel())->withoutTenantScope();
        $reqId = (int) $reqModel->insert([
            'clinic_id' => $fixture['clinic_id'],
            'current_plan_id' => $fixture['subscription_id'],
            'requested_plan_id' => $plan['id'],
            'requested_duration' => 'invalid_duration',
            'status' => 'pending',
            'requested_by' => $fixture['user_id'],
        ]);
        $this->assertGreaterThan(0, $reqId);
        $this->createdPlanRequestIds[] = $reqId;

        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();
        $baselineSub = $subModel->find($fixture['subscription_id']);
        $baselineSubCount = $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults();
        $baselineAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'plan_request_approve')->countAllResults();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $approveUrl = '/controlplane/plan-requests/' . $reqId . '/approve';
        $res = $this->postWithCsrf($approveUrl, [], $operatorSession);

        $res->assertStatus(302);
        $this->assertNotEmpty(session()->getFlashdata('error'), 'Invalid plan request duration must redirect with error.');

        // Assert plan request remains untouched in pending status
        $currentReq = $reqModel->find($reqId);
        $this->assertSame('pending', $currentReq['status'], 'Plan request status must remain pending.');
        $this->assertNull($currentReq['reviewed_by'], 'reviewed_by must remain null.');
        $this->assertNull($currentReq['reviewed_at'], 'reviewed_at must remain null.');

        // Assert existing subscription remains active and untouched
        $currentSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $currentSub['status'], 'Existing subscription must remain active.');
        $this->assertSame($baselineSub['start_at'], $currentSub['start_at']);
        $this->assertSame($baselineSub['end_at'], $currentSub['end_at']);
        $this->assertNull($currentSub['canceled_at']);

        // Assert no new subscription and no audit row
        $currentSubCount = $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults();
        $this->assertSame($baselineSubCount, $currentSubCount);

        $currentAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'plan_request_approve')->countAllResults();
        $this->assertSame($baselineAuditCount, $currentAuditCount);
    }

    // -------------------------------------------------------------------------
    // 11. Transaction Rollback on Late Required-Write Failure
    // -------------------------------------------------------------------------

    public function testLateRequiredWriteFailureRollsBackTransactionEntirely(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $baselineSub = $subModel->find($fixture['subscription_id']);
        $baselineSubCount = $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults();

        // 1. Test Clinics::startSubscription transaction rollback when audit fails
        $failingAudit = new class extends \App\Services\ControlPlaneAuditService {
            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                if ($failClosed) {
                    throw new \RuntimeException('Simulated audit logging failure during transaction');
                }
                return false;
            }
        };

        $controller = new Clinics();
        $controller->setAuditService($failingAudit);

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];
        session()->set($operatorSession);

        // Prepare request with valid plan and monthly duration
        $request = service('request');
        $request->setMethod('POST');
        $request->setGlobal('post', [
            'expected_subscription_review' => (new ControlPlaneSubscriptionService())->replacementReview($fixture['clinic_id'])['revision'],
            'plan_id' => (string) $plan['id'],
            'duration' => 'monthly',
        ]);
        $controller->initController($request, service('response'), service('logger'));

        $response = $controller->startSubscription($fixture['clinic_id']);
        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $response);
        $errorPage = $this->assertSubscriptionFeedback($response, $fixture['clinic_id'], 'UI.subscriptionCode_system_error');
        $this->assertStringNotContainsString('Simulated audit logging failure', $errorPage->document->textContent);

        // Verify transaction rolled back: original subscription is STILL active!
        $currentSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $currentSub['status'], 'Original subscription must be rolled back to active.');
        $this->assertNull($currentSub['canceled_at'], 'Canceled timestamp must be rolled back to null.');
        $this->assertNull($currentSub['canceled_reason'], 'Canceled reason must be rolled back to null.');

        // Verify no orphaned subscription was committed
        $currentSubCount = $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults();
        $this->assertSame($baselineSubCount, $currentSubCount, 'No new subscription row must remain after rollback.');

        // 2. Test PlanRequests::approve transaction rollback when audit fails
        $reqModel = (new \App\Models\PlanRequestModel())->withoutTenantScope();
        $reqId = (int) $reqModel->insert([
            'clinic_id' => $fixture['clinic_id'],
            'current_plan_id' => $fixture['subscription_id'],
            'requested_plan_id' => $plan['id'],
            'requested_duration' => 'monthly',
            'status' => 'pending',
            'requested_by' => $fixture['user_id'],
        ]);
        $this->createdPlanRequestIds[] = $reqId;

        $planReqController = new \App\Controllers\ControlPlane\PlanRequests();
        $planReqController->setAuditService($failingAudit);
        $request->setGlobal('post', [
            'expected_requested_plan_id' => (string) $plan['id'],
            'expected_requested_duration' => 'monthly',
        ]);
        $planReqController->initController($request, service('response'), service('logger'));

        $approveResponse = $planReqController->approve($reqId);
        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $approveResponse);
        $this->assertSame(lang('UI.subscriptionCode_system_error'), session()->getFlashdata('error'));
        $this->assertStringNotContainsString('Simulated audit logging failure', session()->getFlashdata('error') ?? '');

        // Verify plan request rolled back to pending
        $currentReq = $reqModel->find($reqId);
        $this->assertSame('pending', $currentReq['status'], 'Plan request status must be rolled back to pending.');
        $this->assertNull($currentReq['reviewed_at']);

        // Verify subscription still active and no extra subscription created
        $currentSubAfterReq = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $currentSubAfterReq['status']);
        $this->assertSame($baselineSubCount, $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults());
    }

    // -------------------------------------------------------------------------
    // 12. Successful Subscription Replacement and Plan Approval Routes
    // -------------------------------------------------------------------------

    public function testStartAndApproveSubscriptionsSucceedWithAtomicTransactions(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        // 1. Successful POST /controlplane/clinics/{id}/subscription/start
        $startUrl = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/start';
        $startRes = $this->postWithCsrf($startUrl, [
            'expected_subscription_review' => (new ControlPlaneSubscriptionService())->replacementReview($fixture['clinic_id'])['revision'],
            'plan_id' => $plan['id'],
            'duration' => 'monthly',
        ], $operatorSession);

        $this->assertSubscriptionFeedback($startRes, $fixture['clinic_id'], 'UI.subscriptionCode_started', 'status');

        // Old subscription canceled
        $oldSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('canceled', $oldSub['status']);
        $this->assertSame('superseded_by_new_subscription', $oldSub['canceled_reason']);
        $this->assertNotNull($oldSub['canceled_at']);

        // New active subscription exists
        $newSub = $subModel->where('clinic_id', $fixture['clinic_id'])->where('status', 'active')->first();
        $this->assertNotEmpty($newSub);
        $this->assertNotEquals($fixture['subscription_id'], $newSub['id']);
        $startTs = strtotime($newSub['start_at'] . ' UTC');
        $endTs = strtotime($newSub['end_at'] . ' UTC');
        $this->assertGreaterThan($startTs, $endTs);

        // Audit logged
        $startAudit = $this->db->table('control_plane_audits')
            ->where('event_type', 'subscription_start')
            ->like('metadata_json', '"clinic_id":' . $fixture['clinic_id'])
            ->get()->getRowArray();
        $this->assertNotEmpty($startAudit, 'subscription_start audit must be persisted.');

        // 2. Successful POST /controlplane/plan-requests/{id}/approve
        $reqModel = (new \App\Models\PlanRequestModel())->withoutTenantScope();
        $reqId = (int) $reqModel->insert([
            'clinic_id' => $fixture['clinic_id'],
            'current_plan_id' => $newSub['plan_id'],
            'requested_plan_id' => $plan['id'],
            'requested_duration' => 'yearly',
            'status' => 'pending',
            'requested_by' => $fixture['user_id'],
        ]);
        $this->createdPlanRequestIds[] = $reqId;

        $approveUrl = '/controlplane/plan-requests/' . $reqId . '/approve';
        $approveRes = $this->postWithCsrf($approveUrl, [
            'expected_requested_plan_id' => $plan['id'],
            'expected_requested_duration' => 'yearly',
        ], $operatorSession);

        $approveRes->assertStatus(302);
        $this->assertNotEmpty(session()->getFlashdata('success'), 'Valid plan request approval must return success flash.');

        // Plan request approved
        $approvedReq = $reqModel->find($reqId);
        $this->assertSame('approved', $approvedReq['status']);
        $this->assertSame((int) $this->operator['id'], (int) $approvedReq['reviewed_by']);
        $this->assertNotNull($approvedReq['reviewed_at']);

        // Prior subscription superseded
        $supersededSub = $subModel->find($newSub['id']);
        $this->assertSame('canceled', $supersededSub['status']);
        $this->assertSame('plan_change', $supersededSub['canceled_reason']);

        // Latest subscription active with yearly duration
        $yearlySub = $subModel->where('clinic_id', $fixture['clinic_id'])->where('status', 'active')->first();
        $this->assertNotEmpty($yearlySub);
        $this->assertNotEquals($newSub['id'], $yearlySub['id']);
        $yearlyStartTs = strtotime($yearlySub['start_at'] . ' UTC');
        $yearlyEndTs = strtotime($yearlySub['end_at'] . ' UTC');
        // Approximately 1 year (365 days) apart
        $this->assertEqualsWithDelta(365 * 86400, $yearlyEndTs - $yearlyStartTs, 86400 * 2);

        // Audit logged
        $approveAudit = $this->db->table('control_plane_audits')
            ->where('event_type', 'plan_request_approve')
            ->like('metadata_json', '"request_id":' . $reqId)
            ->get()->getRowArray();
        $this->assertNotEmpty($approveAudit, 'plan_request_approve audit must be persisted.');
    }

    // -------------------------------------------------------------------------
    // 13. Failed Raw SQL / Broken DB Status Rollback in All 5 Lifecycle Paths
    // -------------------------------------------------------------------------

    public function testFailedRawSqlOrBrokenStatusLateInLifecycleRollsBackAllFiveOperations(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $service = new ControlPlaneSubscriptionService();
        $service->beforeCommitHook = function (\CodeIgniter\Database\ConnectionInterface $db) {
            // Trigger raw SQL failure that invalidates transStatus() before commit
            $db->query('SELECT * FROM non_existent_table_for_status_failure');
        };

        $actorId = (int) $this->operator['id'];

        session()->set(["global_mode" => true, "user_id" => $actorId]);
        // 1. startSubscription
        $startBaselineCount = $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults();
        $startAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_start')->countAllResults();

        $resStart = $service->startSubscription($fixture['clinic_id'], $plan['id'], 'monthly', $actorId,
            expectedReview: $service->replacementReview($fixture['clinic_id'])['revision']);
        $this->assertFalse($resStart['success']);
        $this->assertSame('system_error', $resStart['code']);

        // Assert original subscription is still active and unchanged
        $subAfterStart = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $subAfterStart['status']);
        $this->assertNull($subAfterStart['canceled_at']);
        $this->assertSame($startBaselineCount, $this->db->table('clinic_subscriptions')->where('clinic_id', $fixture['clinic_id'])->countAllResults());
        $this->assertSame($startAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'subscription_start')->countAllResults());

        // 2. extendSubscription
        $extendAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_extend')->countAllResults();
        $freshSub2 = $subModel->find($fixture['subscription_id']);
        $resExtend = $service->extendSubscription(
            $fixture['clinic_id'],
            'monthly',
            $actorId,
            $freshSub2['end_at'],
            $freshSub2['updated_at'] ?? '__NULL__',
            expectedSubscriptionId: $fixture['subscription_id']
        );
        $this->assertFalse($resExtend['success']);
        $this->assertSame('system_error', $resExtend['code']);

        $subAfterExtend = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-10-15 10:00:00', $subAfterExtend['end_at']);
        $this->assertSame($extendAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'subscription_extend')->countAllResults());

        // 3. cancelSubscription
        $freshSub3 = $subModel->find($fixture['subscription_id']);
        $cancelAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_cancel')->countAllResults();
        $resCancel = $service->cancelSubscription(
            $fixture['clinic_id'],
            $actorId,
            'manual_cancel',
            $freshSub3['updated_at'] ?? '__NULL__',
            expectedSubscriptionId: $fixture['subscription_id']
        );
        $this->assertFalse($resCancel['success']);
        $this->assertSame('system_error', $resCancel['code']);

        $subAfterCancel = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $subAfterCancel['status']);
        $this->assertNull($subAfterCancel['canceled_at']);
        $this->assertSame($cancelAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'subscription_cancel')->countAllResults());

        // 4. updateSubscriptionDates
        $freshSub4 = $subModel->find($fixture['subscription_id']);
        $datesAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_dates_update')->countAllResults();
        $resDates = $service->updateSubscriptionDates(
            $fixture['clinic_id'],
            '2026-09-01 00:00:00',
            '2026-12-01 00:00:00',
            $actorId,
            $freshSub4['start_at'],
            $freshSub4['end_at'],
            $freshSub4['updated_at'] ?? '__NULL__',
            expectedSubscriptionId: $fixture['subscription_id']
        );
        $this->assertFalse($resDates['success']);
        $this->assertSame('system_error', $resDates['code']);

        $subAfterDates = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-09-15 10:00:00', $subAfterDates['start_at']);
        $this->assertSame('2026-10-15 10:00:00', $subAfterDates['end_at']);
        $this->assertSame($datesAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'subscription_dates_update')->countAllResults());

        // 5. approvePlanRequest
        session()->set(['global_mode' => true, 'user_id' => $actorId]);
        $this->db->resetTransStatus();
        $reqModel = (new \App\Models\PlanRequestModel())->withoutTenantScope();
        $reqId = (int) $reqModel->insert([
            'clinic_id' => $fixture['clinic_id'],
            'current_plan_id' => $fixture['subscription_id'],
            'requested_plan_id' => $plan['id'],
            'requested_duration' => 'yearly',
            'status' => 'pending',
            'requested_by' => $fixture['user_id'],
        ]);
        $this->createdPlanRequestIds[] = $reqId;

        $approveAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'plan_request_approve')->countAllResults();
        $resApprove = $service->approvePlanRequest($reqId, $actorId, (int) $plan['id'], 'yearly');
        $this->assertFalse($resApprove['success']);
        $this->assertSame('system_error', $resApprove['code']);

        // Request still pending, current subscription untouched
        $reqAfterApprove = $reqModel->find($reqId);
        $this->assertSame('pending', $reqAfterApprove['status']);
        $this->assertNull($reqAfterApprove['reviewed_at']);

        $subAfterApprove = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $subAfterApprove['status']);
        $this->assertSame($approveAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'plan_request_approve')->countAllResults());
    }

    // -------------------------------------------------------------------------
    // 14. Stale Concurrent Submission & Locked Recomputation in extendSubscription
    // -------------------------------------------------------------------------

    public function testExtendSubscriptionDetectsStaleConcurrentSubmissionAndRecomputesFromLockedState(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $extendUrl = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/extend';

        $sub = $subModel->find($fixture['subscription_id']);
        $validEndAt = $sub['end_at'];
        $validUpdatedAt = $sub['updated_at'] ?? '__NULL__';

        // Part A: Stale expected_end_at mismatch rejects with stale_state and zero mutation
        $resMismatchedEnd = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'monthly',
            'expected_end_at' => '2025-01-01 00:00:00', // stale
            'expected_updated_at' => $validUpdatedAt,
        ], $operatorSession);

        $this->assertSubscriptionFeedback($resMismatchedEnd, $fixture['clinic_id'], 'UI.subscriptionCode_stale_state');

        $sub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-10-15 10:00:00', $sub['end_at'], 'End date must be unchanged on stale end mismatch');

        // Stale expected_updated_at mismatch rejects with stale_state
        $resMismatchedUpdate = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'monthly',
            'expected_end_at' => $validEndAt,
            'expected_updated_at' => '2020-01-01 00:00:00', // stale
        ], $operatorSession);

        $this->assertSubscriptionFeedback($resMismatchedUpdate, $fixture['clinic_id'], 'UI.subscriptionCode_stale_state');

        // Part B: Recomputing from locked state
        // Simulate concurrent modification changing end_at to 2026-11-15 10:00:00
        $subModel->update($fixture['subscription_id'], [
            'end_at' => '2026-11-15 10:00:00',
        ]);
        $refreshedSub = $subModel->find($fixture['subscription_id']);

        // Operator extends subscription with matching expected_end_at (or fresh submit)
        $resValid = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'monthly',
            'expected_end_at' => '2026-11-15 10:00:00',
            'expected_updated_at' => $refreshedSub['updated_at'] ?? '__NULL__',
        ], $operatorSession);

        $this->assertSubscriptionFeedback($resValid, $fixture['clinic_id'], 'UI.subscriptionCode_extended', 'status');

        // End date was recomputed from locked end_at (2026-11-15 + 1 month = 2026-12-15), NOT the old 2026-10-15
        $finalSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-12-15 10:00:00', $finalSub['end_at']);
    }

    // -------------------------------------------------------------------------
    // 15. Stale Concurrent Modification Rejection in updateSubscriptionDates
    // -------------------------------------------------------------------------

    public function testUpdateSubscriptionDatesDetectsStaleConcurrentModification(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $updateDatesUrl = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/update-dates';

        $sub = $subModel->find($fixture['subscription_id']);
        $validStartAt = $sub['start_at'];
        $validEndAt = $sub['end_at'];
        $validUpdatedAt = $sub['updated_at'] ?? '__NULL__';

        // 1. Stale expected_updated_at
        $res1 = $this->postWithCsrf($updateDatesUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'start_at' => '2026-09-01 00:00:00',
            'end_at' => '2026-12-01 00:00:00',
            'expected_start_at' => $validStartAt,
            'expected_end_at' => $validEndAt,
            'expected_updated_at' => '2020-01-01 00:00:00',
        ], $operatorSession);

        $this->assertSubscriptionFeedback($res1, $fixture['clinic_id'], 'UI.subscriptionCode_stale_state');

        // 2. Stale expected_start_at
        $res2 = $this->postWithCsrf($updateDatesUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'start_at' => '2026-09-01 00:00:00',
            'end_at' => '2026-12-01 00:00:00',
            'expected_start_at' => '2025-01-01 00:00:00',
            'expected_end_at' => $validEndAt,
            'expected_updated_at' => $validUpdatedAt,
        ], $operatorSession);

        $this->assertSubscriptionFeedback($res2, $fixture['clinic_id'], 'UI.subscriptionCode_stale_state');

        // 3. Stale expected_end_at
        $res3 = $this->postWithCsrf($updateDatesUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'start_at' => '2026-09-01 00:00:00',
            'end_at' => '2026-12-01 00:00:00',
            'expected_start_at' => $validStartAt,
            'expected_end_at' => '2025-01-01 00:00:00',
            'expected_updated_at' => $validUpdatedAt,
        ], $operatorSession);

        $this->assertSubscriptionFeedback($res3, $fixture['clinic_id'], 'UI.subscriptionCode_stale_state');

        // Assert zero mutation
        $currentSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-09-15 10:00:00', $currentSub['start_at']);
        $this->assertSame('2026-10-15 10:00:00', $currentSub['end_at']);
    }

    // -------------------------------------------------------------------------
    // 16. Stale Request Mutation Rejection and Active Plan Revalidation
    // -------------------------------------------------------------------------

    public function testPlanRequestApproveDetectsStaleRequestMutationAndRevalidatesLockedPlan(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $reqModel = (new \App\Models\PlanRequestModel())->withoutTenantScope();
        $reqId = (int) $reqModel->insert([
            'clinic_id' => $fixture['clinic_id'],
            'current_plan_id' => $fixture['subscription_id'],
            'requested_plan_id' => $plan['id'],
            'requested_duration' => 'yearly',
            'status' => 'pending',
            'requested_by' => $fixture['user_id'],
        ]);
        $this->createdPlanRequestIds[] = $reqId;

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $approveUrl = '/controlplane/plan-requests/' . $reqId . '/approve';

        // Part A: Stale expected duration token
        $resStaleDuration = $this->postWithCsrf($approveUrl, [
            'expected_requested_duration' => 'monthly', // Stale
            'expected_requested_plan_id' => $plan['id'],
        ], $operatorSession);

        $resStaleDuration->assertStatus(302);
        $this->assertSame(lang('UI.subscriptionCode_stale_state'), session()->getFlashdata('error'));

        // Part B: Stale expected plan ID token
        $resStalePlan = $this->postWithCsrf($approveUrl, [
            'expected_requested_duration' => 'yearly',
            'expected_requested_plan_id' => 999999, // Stale
        ], $operatorSession);

        $resStalePlan->assertStatus(302);
        $this->assertSame(lang('UI.subscriptionCode_stale_state'), session()->getFlashdata('error'));

        // Verify request remains pending and subscription remains active
        $reqAfterStale = $reqModel->find($reqId);
        $this->assertSame('pending', $reqAfterStale['status']);
        $this->assertNull($reqAfterStale['reviewed_at']);

        $subAfterStale = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $subAfterStale['status']);

        // Part C: Revalidate plan active status under lock
        // Deactivate the requested plan before approval
        $this->db->table('plans')->where('id', $plan['id'])->update(['status' => 'inactive']);

        $resInactivePlan = $this->postWithCsrf($approveUrl, [
            'expected_requested_duration' => 'yearly',
            'expected_requested_plan_id' => $plan['id'],
        ], $operatorSession);

        $resInactivePlan->assertStatus(302);
        $this->assertSame(lang('UI.subscriptionCode_invalid_plan'), session()->getFlashdata('error'));

        // Request still pending, zero cancellation, zero new subscription
        $reqAfterInactive = $reqModel->find($reqId);
        $this->assertSame('pending', $reqAfterInactive['status']);

        $subAfterInactive = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $subAfterInactive['status']);

        // Restore plan status
        $this->db->table('plans')->where('id', $plan['id'])->update(['status' => 'active']);
    }

    // -------------------------------------------------------------------------
    // 17. startSubscription Rejects Inactive Plan
    // -------------------------------------------------------------------------

    public function testStartSubscriptionRejectsInactivePlanWithZeroMutation(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        // Create an inactive plan
        $this->db->table('plans')->insert([
            'name' => 'Inactive Plan Test',
            'status' => 'inactive',
            'features_json' => '[]',
            'limits_json' => '{}',
        ]);
        $inactivePlan = $this->db->table('plans')->where('name', 'Inactive Plan Test')->where('status', 'inactive')->get()->getRowArray();
        $this->assertNotEmpty($inactivePlan);

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $startUrl = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/start';
        $res = $this->postWithCsrf($startUrl, [
            'expected_subscription_review' => (new ControlPlaneSubscriptionService())->replacementReview($fixture['clinic_id'])['revision'],
            'plan_id' => $inactivePlan['id'],
            'duration' => 'monthly',
        ], $operatorSession);

        $this->assertSubscriptionFeedback($res, $fixture['clinic_id'], 'UI.subscriptionCode_invalid_plan');

        // Current subscription remains untouched
        $sub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $sub['status']);
        $this->assertNull($sub['canceled_at']);

        // Cleanup
        $this->db->table('plans')->where('id', $inactivePlan['id'])->delete();
    }

    // -------------------------------------------------------------------------
    // 18. Error Responses Never Leak Raw Database/Model Details in En and Ar
    // -------------------------------------------------------------------------

    public function testErrorResponsesNeverLeakRawExceptionTextInEnglishAndArabic(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();

        $sensitiveError = 'SQLSTATE[42000]: Syntax error: SELECT credentials_master_key, super_salt FROM internal_auth_store WHERE 1=1';

        $throwingAudit = new class($sensitiveError) extends \App\Services\ControlPlaneAuditService {
            public function __construct(private string $leakMsg)
            {
                parent::__construct();
            }
            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                throw new \RuntimeException($this->leakMsg);
            }
        };

        $controller = new Clinics();
        $controller->setAuditService($throwingAudit);

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];
        session()->set($operatorSession);

        $fields = [
            'expected_subscription_review' => (new ControlPlaneSubscriptionService())->replacementReview($fixture['clinic_id'])['revision'],
            'plan_id' => (string) $plan['id'],
            'duration' => 'monthly',
        ];
        foreach (['en', 'ar'] as $locale) {
            session()->set('cp_ui_locale', $locale);
            $request = service('request');
            $request->setMethod('POST');
            $request->setGlobal('post', $fields);
            $request->setLocale($locale);
            service('language')->setLocale($locale);
            $controller->initController($request, service('response'), service('logger'));
            $response = $controller->startSubscription($fixture['clinic_id']);
            $page = $this->assertSubscriptionFeedback($response, $fixture['clinic_id'], 'UI.subscriptionCode_system_error', 'alert', $locale);
            foreach (['credentials_master_key', 'super_salt', 'internal_auth_store'] as $detail) {
                $this->assertStringNotContainsString($detail, $page->document->saveHTML());
            }
            if ($locale === 'ar') {
                $this->assertSame('حدث خطأ غير متوقع أثناء معالجة طلب الاشتراك.',
                    $page->evaluate('string(//*[@id="clinic-subscription"]//*[@role="alert" and @autofocus])'));
            }
        }

        service('language')->setLocale('en');
        $request->setLocale('en');
    }

    // -------------------------------------------------------------------------
    // 19. Audit Record Shares Connection and Rolls Back with Aborted Transaction
    // -------------------------------------------------------------------------

    public function testAuditRecordSharesConnectionAndRollsBackWithBusinessTransaction(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();

        $service = new ControlPlaneSubscriptionService();

        // Prove shared database connection identity
        $this->assertSame($service->getDb(), $service->getAuditService()->getAuditModel()->db, 'Audit model must share the identical connection instance');

        $baselineAuditCount = $this->db->table('control_plane_audits')->countAllResults();

        session()->set(["global_mode" => true, "user_id" => (int) $this->operator["id"]]);
        // Fail transaction AFTER audit insert via beforeCommitHook
        $service->beforeCommitHook = function (\CodeIgniter\Database\ConnectionInterface $db) {
            $db->query('SELECT * FROM non_existent_table_for_status_failure');
        };

        $result = $service->startSubscription($fixture['clinic_id'], $plan['id'], 'monthly', (int) $this->operator['id'],
            expectedReview: $service->replacementReview($fixture['clinic_id'])['revision']);
        $this->assertFalse($result['success']);

        // Assert audit record was rolled back along with business writes
        $finalAuditCount = $this->db->table('control_plane_audits')->countAllResults();
        $this->assertSame($baselineAuditCount, $finalAuditCount, 'Audit insert within transaction must roll back on failure');
    }

    // -------------------------------------------------------------------------
    // 20. Independent Transaction Ownership Contract Enforced
    // -------------------------------------------------------------------------

    public function testIndependentTransactionOwnershipEnforced(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();

        $service = new ControlPlaneSubscriptionService();

        // Begin external caller-owned transaction
        $this->db->transBegin();
        $this->assertSame(1, $this->db->transDepth);

        // Service must reject invocation to prevent corrupting caller's transaction
        $result = $service->startSubscription($fixture['clinic_id'], $plan['id'], 'monthly', (int) $this->operator['id'],
            expectedReview: $service->replacementReview($fixture['clinic_id'])['revision']);
        $this->assertFalse($result['success']);
        $this->assertSame('system_error', $result['code']);

        // Caller transaction depth must remain untouched
        $this->assertSame(1, $this->db->transDepth);

        // Cleanly rollback caller transaction
        $this->db->transRollback();
        $this->assertSame(0, $this->db->transDepth);
    }

    // -------------------------------------------------------------------------
    // 21. Registered Route Mandatory Concurrency: extendSubscription
    // -------------------------------------------------------------------------

    public function testExtendSubscriptionMandatoryConcurrencyBoundary(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $extendUrl = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/extend';
        $sub = $subModel->find($fixture['subscription_id']);
        $baselineAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_extend')->countAllResults();

        // 1. Omitted expected_end_at
        $res1 = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'monthly',
            'expected_updated_at' => $sub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($res1, $fixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // 2. Omitted expected_updated_at
        $res2 = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'monthly',
            'expected_end_at' => $sub['end_at'],
        ], $operatorSession);
        $this->assertSubscriptionFeedback($res2, $fixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // 3. Empty string tokens
        $res3 = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'monthly',
            'expected_end_at' => '',
            'expected_updated_at' => '',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($res3, $fixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // Assert zero mutation and zero audit on missing tokens
        $checkSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-10-15 10:00:00', $checkSub['end_at']);
        $this->assertSame($baselineAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'subscription_extend')->countAllResults());

        // 4. Lifetime subscription with SQL NULL end_at distinguishes missing token from explicit NULL sentinel
        $lifetimeFixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', null);
        $lifetimeSub = $subModel->find($lifetimeFixture['subscription_id']);
        $this->assertNull($lifetimeSub['end_at']);
        $lifetimeExtendUrl = '/controlplane/clinics/' . $lifetimeFixture['clinic_id'] . '/subscription/extend';

        // Missing expected_end_at fails with missing_concurrency_token
        $resLtMissing = $this->postWithCsrf($lifetimeExtendUrl, [
            'expected_subscription_id' => $lifetimeFixture['subscription_id'],
            'duration' => 'monthly',
            'expected_updated_at' => $lifetimeSub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resLtMissing, $lifetimeFixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // Explicit __NULL__ token matches null end_at in DB
        $resLtExplicit = $this->postWithCsrf($lifetimeExtendUrl, [
            'expected_subscription_id' => $lifetimeFixture['subscription_id'],
            'duration' => 'monthly',
            'expected_end_at' => '__NULL__',
            'expected_updated_at' => $lifetimeSub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resLtExplicit, $lifetimeFixture['clinic_id'], 'UI.subscriptionCode_extended', 'status');
        $ltFresh = $subModel->find($lifetimeFixture['subscription_id']);
        $this->assertNotNull($ltFresh['end_at']);

        // Explicit __NULL__ on a non-null end_at subscription fails with stale_state
        $resStaleNull = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'monthly',
            'expected_end_at' => '__NULL__',
            'expected_updated_at' => $sub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resStaleNull, $fixture['clinic_id'], 'UI.subscriptionCode_stale_state');

        // 5. Valid fresh tokens succeed
        $resValid = $this->postWithCsrf($extendUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'duration' => 'monthly',
            'expected_end_at' => $sub['end_at'],
            'expected_updated_at' => $sub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resValid, $fixture['clinic_id'], 'UI.subscriptionCode_extended', 'status');

        $finalSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-11-15 10:00:00', $finalSub['end_at']);
        $this->assertSame($baselineAuditCount + 1, $this->db->table('control_plane_audits')->where('event_type', 'subscription_extend')->like('metadata_json', '"clinic_id":' . $fixture['clinic_id'])->countAllResults());
    }

    // -------------------------------------------------------------------------
    // 22. Registered Route Mandatory Concurrency: cancelSubscription
    // -------------------------------------------------------------------------

    public function testCancelSubscriptionMandatoryConcurrencyBoundary(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $cancelUrl = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/cancel';
        $sub = $subModel->find($fixture['subscription_id']);
        $baselineAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_cancel')->countAllResults();

        // 1. Omitted expected_updated_at fails with missing_concurrency_token
        $resOmitted = $this->postWithCsrf($cancelUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'canceled_reason' => 'test_cancel',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resOmitted, $fixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // 2. Empty string expected_updated_at fails
        $resEmpty = $this->postWithCsrf($cancelUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'expected_updated_at' => '',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resEmpty, $fixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // Zero mutation: subscription still active, zero audit
        $checkSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('active', $checkSub['status']);
        $this->assertNull($checkSub['canceled_at']);
        $this->assertSame($baselineAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'subscription_cancel')->countAllResults());

        // 3. Stale expected_updated_at fails with stale_state
        $resStale = $this->postWithCsrf($cancelUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'expected_updated_at' => '1999-01-01 00:00:00',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resStale, $fixture['clinic_id'], 'UI.subscriptionCode_stale_state');

        // 4. Valid fresh expected_updated_at succeeds
        $resValid = $this->postWithCsrf($cancelUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'expected_updated_at' => $sub['updated_at'] ?? '__NULL__',
            'canceled_reason' => 'test_cancel_success',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resValid, $fixture['clinic_id'], 'UI.subscriptionCode_canceled', 'status');

        $canceledSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('canceled', $canceledSub['status']);
        $this->assertNotNull($canceledSub['canceled_at']);
        $this->assertSame('test_cancel_success', $canceledSub['canceled_reason']);
        $this->assertSame($baselineAuditCount + 1, $this->db->table('control_plane_audits')->where('event_type', 'subscription_cancel')->countAllResults());
    }

    // -------------------------------------------------------------------------
    // 23. Registered Route Mandatory Concurrency: updateSubscriptionDates
    // -------------------------------------------------------------------------

    public function testUpdateSubscriptionDatesMandatoryConcurrencyBoundary(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $updateDatesUrl = '/controlplane/clinics/' . $fixture['clinic_id'] . '/subscription/update-dates';
        $sub = $subModel->find($fixture['subscription_id']);
        $baselineAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'subscription_dates_update')->countAllResults();

        // 1. Omitted expected_start_at
        $res1 = $this->postWithCsrf($updateDatesUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'start_at' => '2026-09-01 00:00:00',
            'end_at' => '2026-12-01 00:00:00',
            'expected_end_at' => $sub['end_at'],
            'expected_updated_at' => $sub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($res1, $fixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // 2. Omitted expected_end_at
        $res2 = $this->postWithCsrf($updateDatesUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'start_at' => '2026-09-01 00:00:00',
            'end_at' => '2026-12-01 00:00:00',
            'expected_start_at' => $sub['start_at'],
            'expected_updated_at' => $sub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($res2, $fixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // 3. Omitted expected_updated_at
        $res3 = $this->postWithCsrf($updateDatesUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'start_at' => '2026-09-01 00:00:00',
            'end_at' => '2026-12-01 00:00:00',
            'expected_start_at' => $sub['start_at'],
            'expected_end_at' => $sub['end_at'],
        ], $operatorSession);
        $this->assertSubscriptionFeedback($res3, $fixture['clinic_id'], 'UI.subscriptionCode_missing_concurrency_token');

        // Zero mutation
        $checkSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-09-15 10:00:00', $checkSub['start_at']);
        $this->assertSame('2026-10-15 10:00:00', $checkSub['end_at']);
        $this->assertSame($baselineAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'subscription_dates_update')->countAllResults());

        // 4. Nullable end_at handling on lifetime sub: explicit __NULL__ token matches
        $lifetimeFixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', null);
        $ltSub = $subModel->find($lifetimeFixture['subscription_id']);
        $ltUpdateDatesUrl = '/controlplane/clinics/' . $lifetimeFixture['clinic_id'] . '/subscription/update-dates';

        $resLt = $this->postWithCsrf($ltUpdateDatesUrl, [
            'expected_subscription_id' => $lifetimeFixture['subscription_id'],
            'start_at' => '2026-09-01T00:00:00Z',
            'end_at' => '2026-12-01T00:00:00Z',
            'expected_start_at' => $ltSub['start_at'],
            'expected_end_at' => '__NULL__',
            'expected_updated_at' => $ltSub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resLt, $lifetimeFixture['clinic_id'], 'UI.subscriptionCode_dates_updated', 'status');

        // 5. Valid fresh tokens succeed on standard subscription
        $resValid = $this->postWithCsrf($updateDatesUrl, [
            'expected_subscription_id' => $fixture['subscription_id'],
            'start_at' => '2026-09-01T00:00:00Z',
            'end_at' => '2026-12-01T00:00:00Z',
            'expected_start_at' => $sub['start_at'],
            'expected_end_at' => $sub['end_at'],
            'expected_updated_at' => $sub['updated_at'] ?? '__NULL__',
        ], $operatorSession);
        $this->assertSubscriptionFeedback($resValid, $fixture['clinic_id'], 'UI.subscriptionCode_dates_updated', 'status');

        $updatedSub = $subModel->find($fixture['subscription_id']);
        $this->assertSame('2026-09-01 00:00:00', $updatedSub['start_at']);
        $this->assertSame('2026-12-01 00:00:00', $updatedSub['end_at']);
    }

    // -------------------------------------------------------------------------
    // 24. Registered Route Mandatory Concurrency: approvePlanRequest
    // -------------------------------------------------------------------------

    public function testApprovePlanRequestMandatoryConcurrencyBoundary(): void
    {
        $fixture = $this->createFixtureClinic('active', '2026-09-15 10:00:00', '2026-10-15 10:00:00');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();
        $subModel = (new ClinicSubscriptionModel())->withoutTenantScope();

        $reqModel = (new \App\Models\PlanRequestModel())->withoutTenantScope();
        $reqId = (int) $reqModel->insert([
            'clinic_id' => $fixture['clinic_id'],
            'current_plan_id' => $fixture['subscription_id'],
            'requested_plan_id' => $plan['id'],
            'requested_duration' => 'monthly',
            'status' => 'pending',
            'requested_by' => $fixture['user_id'],
        ]);
        $this->createdPlanRequestIds[] = $reqId;

        $operatorSession = [
            'identity' => $this->operator['email'],
            'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'],
            'last_check' => time(),
            'logged_in' => true,
            'global_mode' => true,
        ];

        $approveUrl = '/controlplane/plan-requests/' . $reqId . '/approve';
        $baselineAuditCount = $this->db->table('control_plane_audits')->where('event_type', 'plan_request_approve')->countAllResults();

        // 1. Omitted tokens
        $resOmitted = $this->postWithCsrf($approveUrl, [], $operatorSession);
        $resOmitted->assertStatus(302);
        $this->assertSame(lang('UI.subscriptionCode_missing_concurrency_token'), session()->getFlashdata('error'));

        // 2. Omitted duration token
        $resOmittedDuration = $this->postWithCsrf($approveUrl, [
            'expected_requested_plan_id' => $plan['id'],
        ], $operatorSession);
        $resOmittedDuration->assertStatus(302);
        $this->assertSame(lang('UI.subscriptionCode_missing_concurrency_token'), session()->getFlashdata('error'));

        // 3. Omitted plan token
        $resOmittedPlan = $this->postWithCsrf($approveUrl, [
            'expected_requested_duration' => 'monthly',
        ], $operatorSession);
        $resOmittedPlan->assertStatus(302);
        $this->assertSame(lang('UI.subscriptionCode_missing_concurrency_token'), session()->getFlashdata('error'));

        // Zero mutation: plan request remains pending, subscription untouched, zero audit
        $checkReq = $reqModel->find($reqId);
        $this->assertSame('pending', $checkReq['status']);
        $this->assertNull($checkReq['reviewed_at']);
        $this->assertSame('active', $subModel->find($fixture['subscription_id'])['status']);
        $this->assertSame($baselineAuditCount, $this->db->table('control_plane_audits')->where('event_type', 'plan_request_approve')->countAllResults());

        // 4. Stale plan ID
        $resStalePlan = $this->postWithCsrf($approveUrl, [
            'expected_requested_plan_id' => 999999,
            'expected_requested_duration' => 'monthly',
        ], $operatorSession);
        $resStalePlan->assertStatus(302);
        $this->assertSame(lang('UI.subscriptionCode_stale_state'), session()->getFlashdata('error'));

        // 5. Stale duration
        $resStaleDuration = $this->postWithCsrf($approveUrl, [
            'expected_requested_plan_id' => $plan['id'],
            'expected_requested_duration' => 'yearly',
        ], $operatorSession);
        $resStaleDuration->assertStatus(302);
        $this->assertSame(lang('UI.subscriptionCode_stale_state'), session()->getFlashdata('error'));

        // 6. Fresh valid tokens succeed
        $resValid = $this->postWithCsrf($approveUrl, [
            'expected_requested_plan_id' => $plan['id'],
            'expected_requested_duration' => 'monthly',
        ], $operatorSession);
        $resValid->assertStatus(302);
        $this->assertNotEmpty(session()->getFlashdata('success'));

        $approvedReq = $reqModel->find($reqId);
        $this->assertSame('approved', $approvedReq['status']);
        $this->assertNotNull($approvedReq['reviewed_at']);
        $this->assertSame('canceled', $subModel->find($fixture['subscription_id'])['status']);
        $this->assertSame($baselineAuditCount + 1, $this->db->table('control_plane_audits')->where('event_type', 'plan_request_approve')->countAllResults());
    }

    public function testElapsedReadsCannotOverwriteRenewalOrCancellation(): void
    {
        $other = Database::connect('tests', false);
        $service = new ControlPlaneSubscriptionService($other);
        $model = (new ClinicSubscriptionModel())->withoutTenantScope();
        foreach (['extend', 'cancel'] as $action) {
            $fixture = $this->createFixtureClinic('active', gmdate('Y-m-d H:i:s', time() - 3600), gmdate('Y-m-d H:i:s', time() - 30));
            $clinic = $fixture['clinic_id'];
            $snapshot = $model->getCurrentSubscription($clinic);
            session()->set('active_clinic_id', $clinic);
            for ($i = 0; $i < 2; ++$i) {
                $this->assertSame('expired', $model->getNormalizedSubscription($clinic)['status']);
                $this->assertSame(403, (new \App\Filters\AppApiSubscription())->before(service('request'))->getStatusCode());
            }
            ApiRuntimeContext::setUserId($fixture['user_id']);
            ApiRuntimeContext::setClinicId($clinic);
            try {
                $this->assertSame('subscription_inactive', (new PlanGuard())->assertSubscriptionActive($clinic)['code']);
            } finally {
                ApiRuntimeContext::clear();
            }
            $this->assertSame($snapshot, $model->getCurrentSubscription($clinic));
            $actor = (int) $this->operator['id'];
            session()->remove('active_clinic_id');
            session()->set(['global_mode' => true, 'user_id' => $actor]);
            $result = $action === 'extend'
                ? $service->extendSubscription($clinic, 'monthly', $actor, $snapshot['end_at'], $snapshot['updated_at'], expectedSubscriptionId: $fixture['subscription_id'])
                : $service->cancelSubscription($clinic, $actor, 'manual_cancel', $snapshot['updated_at'], expectedSubscriptionId: $fixture['subscription_id']);
            $this->assertTrue($result['success']);
            $committed = $model->getCurrentSubscription($clinic);
            $this->assertSame('expired', $model->markExpiredIfNeeded($snapshot)['status']);
            $this->assertSame($committed, $model->getCurrentSubscription($clinic));
            $this->assertSame($action === 'extend', ClinicSubscriptionModel::evaluateStanding($committed)['is_valid']);
        }
        $other->close();
    }

    public function testPlanRequestRoutesInBothLocales(): void
    {
        $clinic = $this->createFixtureClinic()['clinic_id'];
        $plan = (int) $this->db->table('plans')->where('status', 'active')->get()->getRow()->id;
        $path = '/controlplane/plan-requests';
        foreach (['en', 'ar'] as $locale) {
            $session = ['identity' => $this->operator['email'], 'email' => $this->operator['email'],
                'user_id' => (int) $this->operator['id'], 'last_check' => time(), 'logged_in' => true,
                'global_mode' => true, 'cp_ui_locale' => $locale];
            $filters = '?request_status=pending&request_q=TZ&page=2';
            $created = $this->postWithCsrf($path . $filters, ['clinic_id' => $clinic, 'requested_plan_id' => $plan,
                'requested_duration' => 'lifetime'], $session);
            $created->assertStatus(302);
            $this->assertSame(lang('UI.subscriptionCode_plan_request_created', [], $locale), session()->getFlashdata('success'));
            $id = $this->db->table('plan_requests')->where('clinic_id', $clinic)->get()->getRow()->id;
            $created->assertRedirectTo($path . $filters . '&request_id=' . $id);
            $page = $this->withSession($session)->get($path . $filters . '&request_id=' . $id);
            $page->assertStatus(200);
            $page->assertSee(lang('Studio.lifetime', [], $locale));
            $this->assertStringContainsString('data-selected="' . $id . '"', $page->getBody());
            $this->assertStringContainsString('value="lifetime"', $page->getBody());
            $this->assertStringContainsString('name="decision_reason" maxlength="255" required', $page->getBody());
            $this->postWithCsrf("$path/$id/reject", ['decision_reason' => ' '], $session)->assertStatus(302);
            $this->assertSame(lang('UI.subscriptionCode_invalid_decision_reason', [], $locale), session()->getFlashdata('error'));
            $this->postWithCsrf("$path/$id/reject" . $filters, ['decision_reason' => 'مراجعة'], $session)
                ->assertRedirectTo($path . $filters . '&request_id=' . $id);
            $this->assertSame(lang('UI.subscriptionCode_plan_request_rejected', [], $locale), session()->getFlashdata('success'));
            $closed = $this->withSession($session)->get($path . $filters . '&request_id=' . $id);
            $closed->assertStatus(200);
            $this->assertSame(1, preg_match('~<script id="platform-requests-config"[^>]*>(.*?)</script>~s',
                $closed->response()->getBody(), $matches));
            $request = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR)[$id];
            $this->assertSame(['مراجعة','lifetime',(int) $id,['delete']],
                [$request['reason'],$request['duration'],$request['id'],array_keys($request['actions'])]);
            $this->assertStringNotContainsString('id="request-' . $id . '" data-request-row', $closed->getBody());
            $this->postWithCsrf("$path/$id/delete" . $filters, [], $session)->assertRedirectTo($path . $filters);
            $this->assertSame(lang('UI.subscriptionCode_plan_request_deleted', [], $locale), session()->getFlashdata('success'));
        }
    }

    public function testPlanRequestDecisionsContendOnSameRowInBothDirections(): void
    {
        $actor = (int) $this->operator['id'];
        session()->set(['global_mode' => true, 'user_id' => $actor]);
        $plan = (int) $this->db->table('plans')->where('status', 'active')->get()->getRow()->id;
        foreach ([true, false] as $approveFirst) {
            $clinic = $this->createFixtureClinic()['clinic_id'];
            $winner = new ControlPlaneSubscriptionService();
            $id = $winner->createPlanRequest($clinic, $plan, 'monthly')['request_id'];
            $this->assertFalse($winner->deletePlanRequest($id)['success']);
            $this->assertFalse($winner->rejectPlanRequest($id, '  ')['success']);
            $this->assertFalse($winner->rejectPlanRequest($id, str_repeat('ر', 256))['success']);
            $other = Database::connect('tests', false);
            $other->query('SET SESSION innodb_lock_wait_timeout = 1');
            $second = new ControlPlaneSubscriptionService($other);
            $decide = static fn ($service, $approve) => $approve
                ? $service->approvePlanRequest($id, $actor, $plan, 'monthly')
                : $service->rejectPlanRequest($id, 'مرفوض');
            $blocked = null;
            $winner->beforeCommitHook = static function () use ($decide, $second, $approveFirst, &$blocked) {
                $blocked = $decide($second, !$approveFirst);
            };
            $this->assertTrue($decide($winner, $approveFirst)['success']);
            $this->assertSame('system_error', $blocked['code']);
            $this->assertStringContainsString('FOR UPDATE', (string) $other->getLastQuery());
            $other->resetTransStatus();
            $this->assertSame('not_found', $decide($second, !$approveFirst)['code']);
            $this->assertSame('not_found', $decide($second, $approveFirst)['code']);
            $row = $other->table('plan_requests')->where('id', $id)->get()->getRowArray();
            $this->assertSame($approveFirst ? 'approved' : 'rejected', $row['status']);
            $this->assertSame($approveFirst ? null : 'مرفوض', $row['decision_reason']);
            $subscriptions = fn () => $other->table('clinic_subscriptions')->where('clinic_id', $clinic)->get()->getResultArray();
            $before = $subscriptions();
            $this->assertCount($approveFirst ? 2 : 1, $before);
            $this->assertTrue($second->deletePlanRequest($id)['success']);
            $this->assertFalse($second->deletePlanRequest($id)['success']);
            $this->assertSame($before, $subscriptions());
            $events = $other->table('control_plane_audits')->select('event_type')
                ->where("JSON_VALUE(metadata_json, '$.request_id') =", $id)
                ->like('event_type', 'plan_request_', 'after')->orderBy('id')->get()->getResultArray();
            $this->assertSame(['plan_request_create', $approveFirst ? 'plan_request_approve' : 'plan_request_reject', 'plan_request_delete'], array_column($events, 'event_type'));
            $other->close();
        }
    }

    public function testPlanRequestAuditFailureAndLostCommitAcknowledgement(): void
    {
        $fixture = $this->createFixtureClinic();
        $clinic = $fixture['clinic_id'];
        $plan = (int) $this->db->table('plans')->where('status', 'active')->get()->getRow()->id;
        $actor = (int) $this->operator['id'];
        $service = new ControlPlaneSubscriptionService();
        foreach ([[1, $actor], [true, true], [true, $fixture['user_id']], [true, $actor . 'bad']] as [$mode, $user]) {
            session()->set(['global_mode' => $mode, 'user_id' => $user]);
            $this->assertFalse($service->createPlanRequest($clinic, $plan, 'monthly')['success']);
        }
        session()->set(['global_mode' => true, 'user_id' => $actor]);
        $this->assertTrue($this->db->transBegin());
        $this->assertFalse($service->createPlanRequest($clinic, $plan, 'monthly')['success']);
        $this->assertSame(1, $this->db->transDepth);
        $this->assertTrue($this->db->transRollback());
        $failure = new ControlPlaneSubscriptionService(auditService: new class extends \App\Services\ControlPlaneAuditService {
            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                return false;
            }
        });
        $this->assertFalse($failure->createPlanRequest($clinic, $plan, 'monthly')['success']);
        $this->assertSame(0, $this->db->table('plan_requests')->where('clinic_id', $clinic)->countAllResults());
        $id = $service->createPlanRequest($clinic, $plan, 'monthly')['request_id'];
        $this->assertFalse($service->approvePlanRequest($id, $fixture['user_id'], $plan, 'monthly')['success']);
        $this->assertFalse($failure->rejectPlanRequest($id, 'reason')['success']);
        $connection = Database::connect('tests', false);
        $uncertain = new class($connection) extends ControlPlaneSubscriptionService {
            protected function commitPlanRequest(): bool
            {
                if (parent::commitPlanRequest()) {
                    throw new \RuntimeException('Lost acknowledgement');
                }
                return false;
            }
        };
        $this->assertSame('commit_uncertain', $uncertain->rejectPlanRequest($id, 'reason')['code']);
        $this->assertFalse($failure->deletePlanRequest($id)['success']);
        $this->assertSame('rejected', $this->db->table('plan_requests')->where('id', $id)->get()->getRow()->status);
        foreach (['en', 'ar'] as $locale) {
            $this->assertStringContainsString($locale === 'ar' ? 'الاشتراك' : 'subscription', lang('UI.subscriptionCode_commit_uncertain', [], $locale));
        }
        $connection->close();
    }

    public function testSettingsClinicSwitchRejectsStaleForms(): void
    {
        $a = $this->createFixtureClinic();
        $b = $this->createFixtureClinic();
        $actor = $a['user_id'];
        $first = $a['clinic_id'];
        $second = $b['clinic_id'];
        $this->assertNotFalse((new ClinicUserModel())->withoutTenantScope()->insert([
            'clinic_id' => $second, 'user_id' => $actor, 'role_id' => $a['role_id'], 'status' => 'active',
        ]));
        $session = ['user_id' => $actor, 'identity' => $a['email'], 'email' => $a['email'],
            'last_check' => time(), 'logged_in' => true, 'global_mode' => false, 'active_clinic_id' => $first];
        $reader = Database::connect('tests', false);
        $snapshot = static function (int $clinic) use ($reader) {
            $rows = [];
            foreach (['settings', 'file_attachments', 'plan_requests', 'plan_audits', 'clinic_subscriptions'] as $table) {
                $rows[$table] = $reader->table($table)->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();
            }
            return $rows;
        };
        $reviews = function (array $session): array {
            $fields = ['subscription' => []];
            foreach (['clinic', 'system'] as $tab) {
                $page = $this->withSession($session)->withHeaders([])->get('/settings?tab='.$tab);
                $page->assertStatus(200);
                self::assertSame(1, preg_match('/name="settings_revision" value="([a-f0-9]{64})"/', $page->getBody(), $match));
                $fields[$tab] = ['settings_revision' => $match[1]];
            }
            return $fields;
        };
        $profile = ['clinic_name' => 'Private draft', 'clinic_address' => 'Clinic street',
            'clinic_phone' => '1234567890', 'clinic_email' => 'clinic@example.test', 'clinic_tagline' => '', 'clinic_website' => ''];
        $forms = [
            'clinic' => ['updateClinic', $profile],
            'system' => ['updateSystem', ['timezone' => 'UTC', 'date_format' => 'Y-m-d', 'time_format' => '24', 'ui_language' => 'en']],
            'subscription' => ['plan-request', ['plan_id' => $reader->table('plans')->where('status', 'active')->get()->getRow()->id,
                'duration' => 'monthly', 'reason' => 'Private request']],
        ];
        $resultPath = static function ($response, string $tab): string {
            $response->assertRedirect();
            $url = $response->getRedirectUrl();
            self::assertSame('/settings', parse_url($url, PHP_URL_PATH));
            $query = parse_url($url, PHP_URL_QUERY);
            self::assertMatchesRegularExpression('/^tab=' . $tab . '&retry=[a-f0-9]{32}$/D', $query);
            return '/settings?' . $query;
        };
        $resultPage = function ($response, string $tab) use ($resultPath) {
            service('superglobals')->setGlobalArray('post', []);
            $page = $this->withSession()->withHeaders([])->get($resultPath($response, $tab));
            $page->assertOK();
            return $page;
        };
        foreach (['en' => '/clinic/switch', 'ar' => '/app-api/v1/clinic/switch'] as $locale => $route) {
            $session['ui_locale'] = $locale;
            $reviewed = $reviews($session);
            $profileResponse = $this->postWithCsrf('/settings/updateClinic', $reviewed['clinic'] + ['rendered_clinic_id' => (string) $first,
                'clinic_email' => '', 'reason' => 'Secret', 'clinic_logo_remove' => '1'] + $profile, $session);
            $paths = ['clinic'=>$resultPath($profileResponse, 'clinic')];
            $recovery = array_column(session()->getTempdata(), null, 'path');
            $this->assertEquals(['clinic_email' => ''] + $profile, $recovery['settings?tab=clinic']['draft']);
            $this->assertArrayHasKey('clinic_email', $recovery['settings?tab=clinic']['errors']);
            $system = ['timezone' => 'Asia/Tokyo', 'date_format' => 'invalid', 'time_format' => '12', 'ui_language' => 'ar'];
            $systemResponse = $this->postWithCsrf('/settings/updateSystem', $reviewed['system'] + $system + ['rendered_clinic_id' => (string) $first,
                'reason' => 'Secret', 'redirect_tab' => 'clinic'], $_SESSION);
            $paths['system'] = $resultPath($systemResponse, 'system');
            $recovery = array_column(session()->getTempdata(), null, 'path');
            $this->assertEquals($system, $recovery['settings?tab=system']['draft']);
            $this->assertArrayHasKey('date_format', $recovery['settings?tab=system']['errors']);
            $plan = array_replace($forms['subscription'][1], ['duration' => 'invalid']);
            $rejected = $this->postWithCsrf('/settings/plan-request', $plan + [
                'rendered_clinic_id' => (string) $first, 'password' => 'Secret',
            ], $_SESSION);
            $paths['subscription'] = $resultPath($rejected, 'subscription');
            $recovery = array_column(session()->getTempdata(), null, 'path');
            $this->assertSame($plan, $recovery['settings?tab=subscription']['planRequest']);
            $pending = $_SESSION;
            $session['_ci_old_input'] = ['post' => ['reason' => 'Secret', 'clinic_name' => 'Secret', 'timezone' => 'Secret']];
            foreach ($forms as $tab => $_) {
                $page = $this->withSession($session + $pending)->withHeaders([])->get($paths[$tab] ?? '/settings?tab=' . $tab);
                $page->assertOK();
                $body = html_entity_decode($page->getBody(), ENT_QUOTES | ENT_HTML5);
                $this->assertStringContainsString('name="rendered_clinic_id" value="' . $first . '"', $page->getBody());
                $this->assertStringNotContainsString('Secret', $body);
                if ($tab === 'subscription') {
                    $this->assertStringContainsString('value="' . $plan['plan_id'] . '" selected', $body);
                    $this->assertStringContainsString('value="Private request"', $body);
                    $this->assertStringNotContainsString('value="invalid"', $body);
                }
                if ($tab === 'system') {
                    $this->assertStringContainsString('value="Asia/Tokyo" selected', $body);
                }
                if ($tab === 'clinic') {
                    $this->assertStringContainsString('Private draft', $body);
                } else {
                    $this->assertStringNotContainsString('Private draft', $body);
                }
            }
            $this->postWithCsrf($route, ['clinic_id' => (string) $second], $session + $pending)
                ->assertStatus($locale === 'en' ? 302 : 200);
            $this->assertSame($second, (int) session('active_clinic_id'));
            // Even if A's single-use links are still pending, they cannot open in clinic B.
            $current = session()->get() + $session + $pending;
            try {
                $this->withSession($current)->withHeaders([])->get($paths['clinic']);
                self::fail('A different clinic accepted the profile retry.');
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
            $before = [$snapshot($first), $snapshot($second)];
            foreach ($forms as $tab => [$action, $input]) {
                $url = '/settings?tab=' . $tab;
                foreach ([null, '0', '0'.$second, [$second], (string) $first] as $assertion) {
                    $post = $assertion === null ? [] : ['rendered_clinic_id' => $assertion];
                    $response = $this->postWithCsrf('/settings/'.$action, $post + $reviewed[$tab] + $input + ['clinic_logo_remove' => '1'], $current);
                    if ($tab === 'subscription') {
                        $response->assertRedirectTo($url);
                        $this->assertSame(lang('UI.settingsClinicChanged', [], $locale), session()->getFlashdata('error'));
                    } else {
                        $page = $resultPage($response, $tab);
                        self::assertStringContainsString(lang('UI.settingsClinicChanged', [], $locale), $page->response()->getBody());
                        self::assertStringNotContainsString(' data-recovered', $page->getBody());
                    }
                }
                $page = $this->withSession($current)->withHeaders([])->get($url);
                $body = html_entity_decode($page->getBody(), ENT_QUOTES | ENT_HTML5);
                $this->assertStringNotContainsString('value="Asia/Tokyo" selected', $body);
                $this->assertStringContainsString('name="rendered_clinic_id" value="' . $second . '"', $page->getBody());
                $this->assertStringNotContainsString('Private draft', $body);
                $this->assertStringNotContainsString('Secret', $body);
            }
            $this->assertSame($before, [$snapshot($first), $snapshot($second)]);
        }
        $fresh = $reviews($current);
        foreach ($forms as $tab => [$action, $input]) {
            if ($tab !== 'subscription') {
                $unchanged = $snapshot($second);
                self::assertNotSame($reviewed[$tab], $fresh[$tab]);
                $response = $this->postWithCsrf('/settings/'.$action, ['rendered_clinic_id'=>(string) $second] + $reviewed[$tab] + $input, $current);
                self::assertStringContainsString(lang('Settings.changed'), $resultPage($response, $tab)->response()->getBody());
                self::assertSame($unchanged, $snapshot($second));
            }
            $response = $this->postWithCsrf('/settings/'.$action, ['rendered_clinic_id' => (string) $second] + $fresh[$tab] + $input, $current);
            if ($tab === 'subscription') {
                $response->assertRedirect();
                $this->assertNotEmpty(session()->getFlashdata('success'));
            } else {
                $page = $resultPage($response, $tab);
                self::assertStringContainsString(lang($tab === 'clinic' ? 'Studio.noticeClinicSaved' : 'Studio.noticeSystemSaved'), $page->response()->getBody());
            }
        }
        $this->assertSame($before[0], $snapshot($first));
        $saved = $snapshot($second);
        $values = array_column($saved['settings'], 'setting_value', 'setting_key');
        $this->assertSame('Private draft', $values['clinic_name']);
        $this->assertSame('UTC', $values['timezone']);
        $this->assertCount(1, $saved['plan_requests']);
        $this->assertCount(1, $saved['plan_audits']);
        $reader->close();
    }

    public function testTenantPlanRequestUsesSessionAndRollsBackBothWrites(): void
    {
        $fixture = $this->createFixtureClinic();
        $foreign = $this->createFixtureClinic();
        $clinic = $fixture['clinic_id'];
        $plan = (int) $this->db->table('plans')->where('status', 'active')->get()->getRow()->id;
        $session = ['user_id' => $fixture['user_id'], 'identity' => $fixture['email'], 'email' => $fixture['email'],
            'last_check' => time(), 'logged_in' => true, 'global_mode' => false, 'active_clinic_id' => $clinic];
        session()->set($session);
        $service = new ControlPlaneSubscriptionService();
        session()->set('active_clinic_id', $foreign['clinic_id']);
        $this->assertFalse($service->requestTenantPlan($plan, 'monthly', null)['success']);
        session()->set($session);
        $this->assertSame('invalid_duration', $service->requestTenantPlan($plan, 'days', null)['code']);
        $this->assertSame('invalid_plan', $service->requestTenantPlan([$plan], 'monthly', null)['code']);
        $service->beforeCommitHook = static function () {
            throw new \RuntimeException('After audit');
        };
        $this->assertFalse($service->requestTenantPlan($plan, 'monthly', null)['success']);
        foreach (['plan_requests', 'plan_audits'] as $table) {
            $this->assertSame(0, $this->db->table($table)->whereIn('clinic_id', [$clinic, $foreign['clinic_id']])->countAllResults());
        }
        $this->postWithCsrf('/settings/plan-request', ['rendered_clinic_id' => (string) $clinic, 'plan_id' => $plan, 'duration' => 'lifetime', 'reason' => 'ترقية',
            'clinic_id' => $foreign['clinic_id'], 'requested_by' => $foreign['user_id']], $session)->assertStatus(302);
        $this->assertSame(lang('Studio.noticePlanRequested'), session()->getFlashdata('success'));
        $request = $this->db->table('plan_requests')->where('clinic_id', $clinic)->get()->getRowArray();
        $audit = $this->db->table('plan_audits')->where('clinic_id', $clinic)->get()->getRowArray();
        $this->assertSame($fixture['user_id'], (int) $request['requested_by']);
        $this->assertSame($fixture['user_id'], (int) $audit['actor_user_id']);
        $metadata = json_decode($audit['meta_json'], true);
        $this->assertSame((int) $request['id'], $metadata['request_id']);
        $this->assertSame('ترقية', $metadata['reason']);
    }

    public function testPlanRequestLockedAuthorityAndCompetingStart(): void
    {
        $fixture = $this->createFixtureClinic();
        $clinic = $fixture['clinic_id'];
        $actor = (int) $this->operator['id'];
        $plan = (int) $this->db->table('plans')->where('status', 'active')->get()->getRow()->id;
        $otherPlan = (int) $this->db->table('plans')->where('status', 'active')->where('id !=', $plan)->get()->getRow()->id;
        $this->assertNotSame($plan, $otherPlan);
        session()->set(['global_mode' => true, 'user_id' => $actor]);
        $service = new ControlPlaneSubscriptionService();
        $id = $service->createPlanRequest($clinic, $plan, 'monthly')['request_id'];
        $closed = $service->createPlanRequest($clinic, $plan, 'monthly')['request_id'];
        $this->assertTrue($service->rejectPlanRequest($closed, 'review')['success']);
        $reader = Database::connect('tests', false);
        $snapshot = static function () use ($reader, $clinic) {
            $rows = [];
            foreach (['clinic_subscriptions', 'plan_requests', 'plan_audits'] as $table) {
                $rows[] = $reader->table($table)->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();
            }
            $rows[] = $reader->table('control_plane_audits')->countAllResults();
            return $rows;
        };
        session()->set(['global_mode' => false, 'active_clinic_id' => $clinic,
            'is_impersonating' => true, 'impersonated_clinic_id' => $clinic + 1]);
        $this->assertFalse($service->requestTenantPlan($plan, 'monthly', null)['success']);
        session()->set(['impersonated_clinic_id' => $clinic, 'user_id' => $fixture['user_id']]);
        $this->assertFalse($service->requestTenantPlan($plan, 'monthly', null)['success']);
        session()->remove(['is_impersonating', 'impersonated_clinic_id']);
        session()->set(['global_mode' => true, 'user_id' => $actor]);
        session()->set('active_clinic_id', $clinic);
        $this->assertFalse($service->createPlanRequest($clinic, $plan, 'monthly')['success']);
        session()->remove('active_clinic_id');
        $grants = $reader->table('role_permissions rp')->select('rp.id')
            ->join('permissions p', 'p.id = rp.permission_id')
            ->where(['rp.role_id' => $fixture['role_id'], 'rp.granted' => 1, 'p.module' => 'settings'])
            ->whereIn('p.action', ['edit', 'update'])->get()->getResultArray();
        $this->assertNotEmpty($grants);
        $cases = [
            ['tenant', 'grants'], ['tenant', 'clinic'], ['tenant', 'account'],
            ['create', 'account'], ['reject', 'account'], ['delete', 'account'],
            ['start', 'account'], ['approve', 'account'], ['extend', 'account'], ['dates', 'account'],
            ['suspend', 'account'], ['reactivate', 'account'], ['cancel', 'account'], ['terminate', 'account'],
            ['extend', 'timeout'], ['create', 'race'], ['approve', 'race'], ['suspend', 'race'],
        ];
        foreach ($cases as [$operation, $case]) {
            if ($operation === 'reactivate') {
                $this->assertTrue($service->suspendClinic($clinic, $actor, $this->statusReview($service, $clinic)['suspend'])['success']);
            }
            $original = $snapshot();
            $clinicBefore = $reader->table('clinics')->where('id', $clinic)->get()->getRowArray();
            $competing = $case === 'race';
            $user = $operation === 'tenant' ? $fixture['user_id'] : $actor;
            $setAuthority = function (bool $enabled) use ($case, $user, $clinic, $grants) {
                return match ($case) {
                    'grants' => $this->db->table('role_permissions')->whereIn('id', array_column($grants, 'id'))->update(['granted' => (int) $enabled]),
                    'clinic' => $this->db->table('clinics')->where('id', $clinic)->update(['status' => $enabled ? 'active' : 'inactive']),
                    'account' => $this->db->table('users')->where('id', $user)->update(['active' => (int) $enabled]),
                };
            };
            $workerSub = $original[0][0];
            if (in_array($operation, ['suspend', 'reactivate', 'terminate'], true)) {
                $workerSub['expected_clinic_review'] = $this->statusReview($service, $clinic)[$operation];
            }
            if ($operation === 'start') {
                $workerSub['expected_subscription_review'] = $service->replacementReview($clinic)['revision'];
            }
            $process = proc_open([PHP_BINARY, ROOTPATH . 'tests/_support/subscription_worker.php'],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, ROOTPATH);
            $this->assertIsResource($process);
            $barrier = function () use ($pipes, $operation, $user, $clinic, $plan, $closed, $id, $reader, $workerSub, $case) {
                fwrite($pipes[0], json_encode([$operation, $user, $clinic, $plan, $operation === 'delete' ? $closed : $id, $workerSub, $case === 'timeout']));
                fclose($pipes[0]);
                $connection = (int) fgets($pipes[1]);
                $deadline = microtime(true) + 4;
                do {
                    $sql = $reader->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = ?', [$connection])->getRow()->INFO ?? '';
                    if (preg_match('/FROM clinics WHERE id = .* FOR UPDATE/i', $sql)) {
                        return;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                throw new \RuntimeException('Worker did not reach clinic lock: ' . $operation);
            };
            try {
                if ($competing) {
                    $service->beforeCommitHook = $barrier;
                    $this->assertTrue($service->startSubscription($clinic, $otherPlan, 'yearly', $actor,
                        expectedReview: $service->replacementReview($clinic)['revision'])['success']);
                } else {
                    $this->db->transBegin();
                    $this->db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic]);
                    $barrier();
                    if ($case !== 'timeout') {
                        $this->assertTrue($setAuthority(false));
                        $this->assertTrue($this->db->transCommit());
                    }
                }
                $result = stream_get_contents($pipes[1]);
                $this->assertSame('', stream_get_contents($pipes[2]));
                $outcome = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame($competing && $operation !== 'suspend', $outcome['success'], $operation);
                if (!$competing) {
                    $this->assertSame($case === 'timeout' ? 'system_error' : 'authority_changed', $outcome['code'], $operation . '/' . $case);
                    $this->assertSame($original, $snapshot());
                    if ($case !== 'clinic') {
                        $this->assertSame($clinicBefore, $reader->table('clinics')->where('id', $clinic)->get()->getRowArray());
                    }
                } else {
                    $active = $reader->table('clinic_subscriptions')->where(['clinic_id' => $clinic, 'status' => 'active'])->get()->getResultArray();
                    $this->assertCount(1, $active);
                    $this->assertSame($operation === 'approve' ? $plan : $otherPlan, (int) $active[0]['plan_id']);
                    if ($operation === 'suspend') {
                        $this->assertSame('stale_state', $outcome['code']);
                        $this->assertSame($clinicBefore, $reader->table('clinics')->where('id', $clinic)->get()->getRowArray());
                        $this->assertSame($original[3] + 1, $snapshot()[3], 'Only the replacing transaction wrote an audit');
                    }
                    if ($operation === 'create') {
                        $created = $reader->table('plan_requests')->where('id', $outcome['request_id'])->get()->getRowArray();
                        $this->assertSame($otherPlan, (int) $created['current_plan_id']);
                        $this->assertSame($plan, (int) $created['requested_plan_id']);
                    }
                }
            } finally {
                if ($this->db->transDepth) {
                    $this->db->transRollback();
                }
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) fclose($pipe);
                }
                proc_close($process);
                if (!$competing && $case !== 'timeout') {
                    $this->assertTrue($setAuthority(true));
                }
                if ($operation === 'reactivate') {
                    $this->assertTrue($service->reactivateClinic($clinic, $actor, $this->statusReview($service, $clinic)['reactivate'])['success']);
                }
            }
        }
        $reader->close();
    }

    private function statusReview(ControlPlaneSubscriptionService $service, int $clinic): array
    {
        $target = $this->db->table('clinics')->where('id', $clinic)->get()->getRowArray();
        return $service->clinicStatusReview($target, $service->replacementReview($clinic));
    }

    public function testClinicStatusRejectsStaleReviewWithoutChangingClinicSubscriptionOrAudit(): void
    {
        $fixture = $this->createFixtureClinic();
        $clinic = $fixture['clinic_id'];
        $actor = (int) $this->operator['id'];
        $session = ['user_id'=>$actor, 'global_mode'=>true, 'identity'=>$this->operator['email'],
            'email'=>$this->operator['email'], 'last_check'=>time(), 'logged_in'=>true];
        session()->set($session);
        $service = new ControlPlaneSubscriptionService();
        $review = fn() => $this->statusReview($service, $clinic);
        $reader = Database::connect('tests', false);
        $snapshot = static fn() => [
            $reader->table('clinics')->where('id', $clinic)->get()->getRowArray(),
            $reader->table('clinic_subscriptions')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray(),
            $reader->table('control_plane_audits')->countAllResults(),
        ];
        $unchanged = function (callable $write) use ($snapshot) {
            $before = $snapshot();
            $this->assertSame('stale_state', $write()['code']);
            $this->assertSame($before, $snapshot());
        };
        $original = $review();
        $directory = $this->postWithCsrf('/controlplane/clinics', ['q'=>(string) $clinic], $session);
        $directory->assertOK();
        $rows = json_decode($directory->response()->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'];
        $row = array_column($rows, null, 'id')[$clinic];
        $this->assertSame($original, $row['status_reviews']);
        $this->assertArrayNotHasKey('uuid', $row);
        foreach ([null, [], $original['terminate']] as $bad) {
            $unchanged(fn() => $service->suspendClinic($clinic, $actor, $bad));
        }

        $term = $service->replacementReview($clinic);
        $started = $service->startSubscription($clinic, (int) $term['current']['plan_id'], 'lifetime', $actor,
            expectedReview: $term['revision']);
        $this->assertTrue($started['success']);
        $unchanged(fn() => $service->suspendClinic($clinic, $actor, $original['suspend']));
        $unchanged(fn() => $service->terminateClinic($clinic, $actor, $original['terminate']));
        $this->assertTrue($service->suspendClinic($clinic, $actor, $review()['suspend'])['success']);
        $paused = $review();
        $term = $service->replacementReview($clinic);
        $this->assertTrue($service->startSubscription($clinic, (int) $term['current']['plan_id'], 'lifetime', $actor,
            expectedReview: $term['revision'])['success']);
        $unchanged(fn() => $service->reactivateClinic($clinic, $actor, $paused['reactivate']));

        $paused = $review();
        $before = $snapshot();
        $this->assertTrue($service->terminateClinic($clinic, $actor, $paused['terminate'])['success']);
        [$target, $terms, $count] = $snapshot();
        $this->assertSame($before[2] + 1, $count);
        $this->assertSame('inactive', $target['status']);
        $this->assertSame('canceled', end($terms)['status']);
        $unchanged(fn() => $service->reactivateClinic($clinic, $actor, $paused['reactivate']));

        // Closed subscription stays byte-for-byte unchanged through this reversal.
        $this->assertTrue($service->reactivateClinic($clinic, $actor, $review()['reactivate'])['success']);
        $active = $review();
        $this->assertTrue($service->suspendClinic($clinic, $actor, $active['suspend'])['success']);
        $this->assertTrue($service->reactivateClinic($clinic, $actor, $review()['reactivate'])['success']);
        $this->assertSame($terms, $snapshot()[1]);
        $unchanged(fn() => $service->suspendClinic($clinic, $actor, $active['suspend']));
        $unchanged(fn() => $service->terminateClinic($clinic, $actor, $active['terminate']));
        $reader->close();
    }

    public function testLockedBoundaryClinicMutationsRollbackAndUncertainty(): void
    {
        $actor = (int) $this->operator['id'];
        $session = ['user_id' => $actor, 'global_mode' => true, 'identity' => $this->operator['email'],
            'email' => $this->operator['email'], 'last_check' => time(), 'logged_in' => true];
        session()->set($session);
        $fixture = $this->createFixtureClinic('active', '2026-01-01 00:00:00', '2034-01-01 00:00:00');
        $clinic = $fixture['clinic_id'];
        $id = $fixture['subscription_id'];
        $reader = Database::connect('tests', false);
        $snapshot = static fn() => [
            $reader->table('clinics')->where('id', $clinic)->get()->getRowArray(),
            $reader->table('clinic_subscriptions')->where('id', $id)->get()->getRowArray(),
            $reader->table('control_plane_audits')->countAllResults(),
        ];
        $audit = new class extends \App\Services\ControlPlaneAuditService {
            public array $calls = [];
            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                $this->calls[] = [$eventType, $failClosed];
                return false;
            }
        };
        $failure = new ControlPlaneSubscriptionService(auditService: $audit);
        $wrongAction = $this->statusReview($failure, $clinic)['terminate'];
        $this->assertSame('stale_state', $failure->suspendClinic($clinic, $actor, $wrongAction)['code']);
        $this->assertSame([], $audit->calls, 'Rejected review must not attempt an audit');
        $uncertain = new class extends ControlPlaneSubscriptionService {
            protected function commitPlanRequest(): bool
            {
                parent::commitPlanRequest();
                throw new \RuntimeException('Lost acknowledgement');
            }
        };
        date_default_timezone_set('Asia/Jerusalem');
        foreach (['subscription_extend', 'clinic_suspend', 'subscription_dates_update', 'clinic_reactivate'] as $event) {
            $before = $snapshot();
            $sub = $before[1];
            $version = $sub['updated_at'] ?? '__NULL__';
            $write = fn(ControlPlaneSubscriptionService $service) => match ($event) {
                'subscription_extend' => $service->extendSubscription($clinic, 'monthly', $actor, $sub['end_at'],
                    $version, expectedSubscriptionId: $id),
                'subscription_dates_update' => $service->updateSubscriptionDates($clinic, null, '2035-01-01 00:00:00',
                    $actor, $sub['start_at'], $sub['end_at'], $version, expectedSubscriptionId: $id),
                'clinic_suspend' => $service->suspendClinic($clinic, $actor, $this->statusReview($service, $clinic)['suspend']),
                'clinic_reactivate' => $service->reactivateClinic($clinic, $actor, $this->statusReview($service, $clinic)['reactivate']),
            };
            $this->assertSame('system_error', $write($failure)['code']);
            $this->assertSame([$event, true], array_pop($audit->calls));
            $this->assertSame($before, $snapshot());
            $start = ClinicSubscriptionModel::nowUtc();
            $this->assertSame('commit_uncertain', $write($uncertain)['code']);
            [$row, $updated, $count] = $snapshot();
            $this->assertSame($before[2] + 1, $count);
            $last = $reader->table('control_plane_audits')->orderBy('id', 'DESC')->get()->getRowArray();
            $this->assertSame($event, $last['event_type']);
            $this->assertSame($clinic, json_decode($last['metadata_json'], true)['clinic_id']);
            $paused = in_array($event, ['clinic_suspend', 'subscription_dates_update'], true);
            $this->assertSame($paused ? 'suspended' : 'active', $row['status']);
            $this->assertSame($paused ? 'paused' : 'active', $updated['status']);
            $this->assertSame($paused ? 'clinic_suspended' : null, $updated['paused_reason']);
            if ($event === 'clinic_suspend') {
                $this->assertGreaterThanOrEqual($start, $updated['paused_at']);
                $this->assertLessThanOrEqual(ClinicSubscriptionModel::nowUtc(), $updated['paused_at']);
            } elseif ($event === 'clinic_reactivate') {
                $this->assertNull($updated['paused_at']);
            }
            $this->assertSame(in_array($event, ['subscription_extend', 'clinic_suspend'], true)
                ? '2034-02-01 00:00:00' : '2035-01-01 00:00:00', $updated['end_at']);
        }

        // Elapsed stored-active subscriptions stay untouched by projected pause eligibility.
        $expired = $this->createFixtureClinic('active', '2020-01-01 00:00:00', '2020-02-01 00:00:00');
        $reviews = new ControlPlaneSubscriptionService();
        $url = '/controlplane/clinics/' . $expired['clinic_id'];
        $stored = static fn() => $reader->table('clinic_subscriptions')->where('id', $expired['subscription_id'])->get()->getRowArray();
        $original = $stored();
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $missing = (int) $reader->table('clinics')->selectMax('id')->get()->getRow()->id + 1;
        foreach (['en', 'ar'] as $locale) {
            $session['cp_ui_locale'] = $locale;
            foreach ([false, true] as $json) {
                foreach (['suspend'=>'suspended', 'reactivate'=>'reactivated'] as $action=>$key) {
                    $message = lang("ClinicStatus.$key", [$expired['clinic_id']], $locale);
                    $post = ['expected_clinic_review'=>$this->statusReview($reviews, $expired['clinic_id'])[$action]];
                    $response = $this->postWithCsrf("$url/$action", $post, $session, $json ? $ajax : []);
                    if ($json) {
                        $response->assertOK();
                        $response->assertJSONFragment(['success'=>true, 'message'=>$message]);
                        $token = json_decode($response->response()->getBody(), true)['result'];
                    } else {
                        $this->assertMatchesRegularExpression("~$url\\?retry=([a-f0-9]{32})$~", $response->getRedirectUrl());
                        $token = explode('?retry=', $response->getRedirectUrl())[1];
                    }
                    $result = \App\Libraries\PlatformFormResult::take(session(), "status$url", $token, false);
                    $this->assertTrue($result['success']);
                    $this->assertSame("ClinicStatus.$key", $result['label']);
                    $conflict = $this->postWithCsrf("$url/$action", $post, $session, $ajax);
                    $conflict->assertStatus(409);
                    $conflict->assertJSONFragment(['success'=>false,
                        'message'=>lang('ClinicStatus.changed', [$expired['clinic_id']], $locale)]);
                    $this->assertSame($original, $stored());
                    $absent = "/controlplane/clinics/$missing/$action";
                    if ($json) {
                        $failure = $this->postWithCsrf($absent, [], $session, $ajax);
                        $failure->assertOK();
                        $failure->assertJSONFragment(['success'=>false, 'message'=>lang('UI.clinicNotFound', [], $locale)]);
                    } else {
                        try {
                            $this->postWithCsrf($absent, [], $session);
                            $this->fail('Expected a missing clinic to return 404.');
                        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
                            $this->assertSame(404, $e->getCode());
                        }
                    }
                }
            }
        }
        $reader->close();
    }

    public function testLockedBoundaryHistoryAndIdentity(): void
    {
        $reader = Database::connect('tests', false);
        $service = new ControlPlaneSubscriptionService();
        $actor = (int) $this->operator['id'];
        session()->set(['global_mode' => true, 'user_id' => $actor]);
        $plan = (int) $reader->table('plans')->where('status', 'active')->get()->getRow()->id;
        $cap = new \ReflectionMethod($service, 'cancellationEnd');
        $now = ClinicSubscriptionModel::nowUtc();
        $this->assertSame($now, $cap->invoke(null, $now, $now));
        foreach (['', '0000-00-00 00:00:00', '2026-02-30 00:00:00'] as $bad) {
            try {
                $cap->invoke(null, $bad, $now);
                $this->fail('Invalid end accepted');
            } catch (\RuntimeException $e) {
                $this->assertSame('INVALID_DATES', $e->getMessage());
            }
        }
        foreach (['UTC', 'Asia/Jerusalem'] as $zone) {
            date_default_timezone_set($zone);
            foreach (['start', 'approve', 'cancel', 'terminate'] as $action) {
                $fixture = $this->createFixtureClinic();
                $clinic = $fixture['clinic_id'];
                $id = $fixture['subscription_id'];
                foreach (['2001-01-01 00:00:00', null, '2099-01-01 00:00:00'] as $end) {
                    $this->db->table('clinic_subscriptions')->where('id', $id)->update([
                        'status' => $end === null ? 'active' : 'paused', 'start_at' => '2000-01-01 00:00:00',
                        'end_at' => $end, 'canceled_at' => null, 'canceled_reason' => null,
                    ]);
                    $read = static fn () => $reader->table("clinic_subscriptions")->where("id", $id)->get()->getRowArray();
                    $before = $read();
                    $token = $before['updated_at'] ?? '__NULL__';
                    $this->assertSame('stale_state', $service->cancelSubscription($clinic, $actor, 'wrong', $token,
                        expectedSubscriptionId: $id + 1)['code']);
                    $this->assertSame($before, $read());
                    $from = ClinicSubscriptionModel::nowUtc();
                    $result = match ($action) {
                        'start' => $service->startSubscription($clinic, $plan, 'monthly', $actor,
                            expectedReview: $service->replacementReview($clinic)['revision']),
                        'approve' => $service->approvePlanRequest($service->createPlanRequest($clinic, $plan, 'monthly')['request_id'], $actor, $plan, 'monthly'),
                        'cancel' => $service->cancelSubscription($clinic, $actor, 'manual', $token, expectedSubscriptionId: $id),
                        'terminate' => $service->terminateClinic($clinic, $actor, $this->statusReview($service, $clinic)['terminate']),
                    };
                    $this->assertTrue($result['success'], $action);
                    $after = $read();
                    $this->assertSame('canceled', $after['status']);
                    $this->assertSame($before['start_at'], $after['start_at']);
                    $this->assertGreaterThanOrEqual($from, $after['canceled_at']);
                    $this->assertLessThanOrEqual(ClinicSubscriptionModel::nowUtc(), $after['canceled_at']);
                    $this->assertSame(min($end ?? $after['canceled_at'], $after['canceled_at']), $after['end_at']);
                    $this->assertSame(match ($action) {
                        'start' => 'superseded_by_new_subscription', 'approve' => 'plan_change',
                        'cancel' => 'manual', 'terminate' => 'clinic_terminated',
                    }, $after['canceled_reason']);
                    $id = $result['subscription_id'] ?? $id;
                }
            }
        }
        $reader->close();
    }

    public function testTenantPlanRequestUncertainRecovery(): void
    {
        $fixture = $this->createFixtureClinic();
        $other = $this->createFixtureClinic();
        $clinic = $fixture['clinic_id'];
        $plan = (int) $this->db->table('plans')->where('status', 'active')->get()->getRow()->id;
        $session = ['user_id' => $fixture['user_id'], 'identity' => $fixture['email'], 'email' => $fixture['email'],
            'last_check' => time(), 'logged_in' => true, 'global_mode' => false, 'active_clinic_id' => $clinic];
        session()->set($session);
        $connection = Database::connect('tests', false);
        $service = new class($connection) extends ControlPlaneSubscriptionService {
            protected function commitPlanRequest(): bool
            {
                parent::commitPlanRequest();
                throw new \RuntimeException('Lost acknowledgement');
            }
        };
        $controller = new \App\Controllers\Settings($service);
        $request = service('request');
        $request->setMethod('POST');
        $request->setGlobal('post', ['rendered_clinic_id' => (string) $clinic, 'plan_id' => $plan, 'duration' => 'monthly']);
        $controller->initController($request, service('response'), service('logger'));
        \App\Libraries\FormRetry::issue(session(), 'settings?tab=subscription', ['planRequest' => ['reason' => 'Earlier']]);
        $response = $controller->requestPlan();
        $this->assertNotContains('settings?tab=subscription', array_column(session()->getTempdata(), 'path'));
        $this->assertStringEndsWith('/settings?tab=subscription', $response->getHeaderLine('Location'));
        $this->assertSame(lang('UI.settingsPlanRequestUncertain'), session()->getFlashdata('error'));
        $connection->close();
        foreach (['plan_requests', 'plan_audits'] as $table) {
            $this->assertSame(1, $this->db->table($table)->where('clinic_id', $clinic)->countAllResults());
        }
        $row = $this->db->table('plan_requests')->where('clinic_id', $clinic)->get()->getRowArray();
        unset($row['id']);
        $this->db->transBegin();
        $this->db->table('plans')->insert(['name' => '<Archive & سجل>', 'status' => 'inactive', 'features_json' => '{}', 'limits_json' => '{}']);
        $row['requested_plan_id'] = $this->db->insertID();
        $row['requested_duration'] = 'yearly';
        $this->db->table('plan_requests')->insert($row);
        $latest = $this->db->insertID();
        $row['clinic_id'] = $other['clinic_id'];
        $this->db->table('plan_requests')->insert($row);
        $foreign = $this->db->insertID();
        foreach (['en', 'ar'] as $locale) {
            $session['ui_locale'] = $locale;
            $session['error'] = lang('UI.settingsPlanRequestUncertain', [], $locale);
            $page = $this->withSession($session)->get('/settings?tab=subscription');
            $page->assertStatus(200);
            $body = $page->response()->getBody();
            $this->assertStringContainsString("#$latest</bdi>", $body);
            $this->assertStringNotContainsString("#$foreign</bdi>", $body);
            $this->assertStringContainsString('&lt;Archive &amp; سجل&gt;', $body);
            $this->assertSame(1, substr_count($body, '&lt;Archive'));
            $this->assertStringContainsString($row['created_at'], $body);
            $this->assertStringContainsString("· " . lang('UI.settingsDurationYearly', [], $locale), $body);
            $this->assertStringContainsString($session['error'], $body);
        }
        $missing = (int) $row['requested_plan_id'] + 1;
        $this->db->table('plan_requests')->where('id', $latest)->update(['requested_plan_id' => $missing]);
        $this->withSession($session)->get('/settings?tab=subscription')->assertSee(lang('UI.settingsPlan', [], 'ar') . ' #' . $missing);
        $this->db->transRollback();
    }

    public function testDirectStartRequiresReviewedSubscriptionSet(): void
    {
        $fixture = $this->createFixtureClinic();
        $clinic = $fixture['clinic_id'];
        $actor = (int) $this->operator['id'];
        session()->set(['global_mode' => true, 'user_id' => $actor]);
        $service = new ControlPlaneSubscriptionService();
        $read = fn () => $this->db->table('clinic_subscriptions')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();
        $audits = fn () => $this->db->table('control_plane_audits')->where('event_type', 'subscription_start')->countAllResults();
        $copy = $read()[0];
        $plan = (int) $copy['plan_id'];
        $review = fn () => $service->replacementReview($clinic)['revision'];
        $start = fn ($token) => $service->startSubscription($clinic, $plan, 'monthly', $actor, expectedReview: $token);
        $deny = function ($token, string $code = 'stale_state') use ($start, $read, $audits) {
            $before = [$read(), $audits()];
            $this->assertSame(['success' => false, 'code' => $code], $start($token));
            $this->assertSame($before, [$read(), $audits()]);
        };
        $single = $review();
        foreach ([null, '', [$single], substr($single, 1)] as $bad) {
            $deny($bad, 'missing_concurrency_token');
        }

        // A shorter second term leaves the displayed open-ended winner unchanged.
        unset($copy['id']);
        $copy['end_at'] = '2099-01-01 00:00:00';
        $this->assertTrue($this->db->table('clinic_subscriptions')->insert($copy));
        $second = (int) $this->db->insertID();
        $deny($single);
        $multiple = $review();
        $this->assertTrue($this->db->table('clinic_subscriptions')->where('id', $second)->update(['status' => 'paused']));
        $deny($multiple);
        $paused = $review();
        $this->assertTrue($this->db->table('clinic_subscriptions')->where('id', $second)->update(['end_at' => '2098-01-01 00:00:00']));
        $deny($paused);

        $fresh = $review();
        $before = $audits();
        $this->assertTrue($start($fresh)['success']);
        $this->assertSame(['canceled', 'canceled', 'active'], array_column($read(), 'status'));
        $this->assertSame($before + 1, $audits());
        $deny($fresh);
    }

    public function testSubscriptionFeedbackIsolatedAcrossTabsAndLanguageSwitch(): void
    {
        $fixture = $this->createFixtureClinic();
        $clinic = $fixture['clinic_id'];
        $other = $this->createFixtureClinic();
        $path = "/controlplane/clinics/$clinic";
        $session = ['identity'=>$this->operator['email'], 'email'=>$this->operator['email'],
            'user_id'=>(int) $this->operator['id'], 'last_check'=>time(), 'logged_in'=>true,
            'global_mode'=>true, 'cp_ui_locale'=>'en'];
        $review = (new ControlPlaneSubscriptionService())->replacementReview($clinic);
        $history = function () use ($clinic, $path): array {
            return [
                $this->db->table('clinic_subscriptions')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray(),
                $this->db->table('control_plane_audits')->like('route', "$path/subscription/", 'after')->orderBy('id')->get()->getResultArray(),
            ];
        };

        // Both tabs reviewed the same unbounded term. The first replaces it before the second extends it.
        $started = $this->subscriptionResultPath($this->postWithCsrf("$path/subscription/start", [
            'expected_subscription_review'=>$review['revision'], 'plan_id'=>$review['current']['plan_id'], 'duration'=>'lifetime',
        ], $session), $clinic);
        [$terms, $audits] = $history();
        $this->assertSame(['canceled', 'active'], array_column($terms, 'status'));
        $this->assertSame('superseded_by_new_subscription', $terms[0]['canceled_reason']);
        $this->assertSame(['subscription_start'], array_column($audits, 'event_type'));
        $this->assertSame($session['user_id'], (int) $audits[0]['actor_user_id']);
        $stale = $this->subscriptionResultPath($this->postWithCsrf("$path/subscription/extend", [
            'expected_subscription_id'=>$fixture['subscription_id'], 'duration'=>'monthly',
            'expected_end_at'=>'__NULL__', 'expected_updated_at'=>$review['current']['updated_at'] ?? '__NULL__',
        ], $_SESSION), $clinic);
        $this->assertNotSame($started, $stale);

        // A different actor in the same session must neither read nor consume the result.
        parse_str(parse_url($stale, PHP_URL_QUERY), $query);
        session()->set('user_id', $other['user_id']);
        try {
            \App\Libraries\PlatformFormResult::take(session(), ltrim($path, '/') . '#clinic-subscription', $query['result']);
            $this->fail('Another operator read the subscription result.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            $this->assertSame([$terms, $audits], $history());
        } finally {
            session()->set('user_id', $session['user_id']);
        }
        $this->assertClinicNotice(str_replace($path, '/controlplane/clinics/' . $other['clinic_id'], $stale), 'Studio.commandUnknown');
        $this->assertClinicNotice(str_replace('section=subscription', 'section=whatsapp', $stale),
            'Studio.commandUnknown', 'alert', 'en', 'whatsapp');

        $denied = $this->assertClinicNotice($stale, 'UI.subscriptionCode_stale_state');
        $extend = '//*[@id="clinic-subscription" and @data-retry="extend"]//form[contains(@action,"/subscription/extend")]';
        $this->assertSame((string) $terms[1]['id'], $denied->evaluate("string($extend//input[@name='expected_subscription_id']/@value)"));
        $switch = $denied->evaluate('string(//a[@data-retry-language and @lang="ar"]/@href)');
        $this->assertSame($path, parse_url($switch, PHP_URL_PATH));
        $switchQuery = parse_url($switch, PHP_URL_QUERY);
        parse_str($switchQuery, $translated);
        $this->assertSame('subscription', $translated['section']);
        $this->assertSame('ar', $translated['lang']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $translated['result']);
        $this->assertNotSame($query['result'], $translated['result']);
        $this->assertClinicNotice($stale, 'Studio.commandUnknown');
        $arabic = $this->assertClinicNotice("$path?$switchQuery", 'UI.subscriptionCode_stale_state', 'alert', 'ar');
        $this->assertSame(1, $arabic->query($extend)->length);
        $this->assertClinicNotice("$path?$switchQuery", 'Studio.commandUnknown', 'alert', 'ar');
        $this->assertClinicNotice($started, 'UI.subscriptionCode_started', 'status', 'ar');
        $this->assertClinicNotice($started, 'Studio.commandUnknown', 'alert', 'ar');
        $this->assertSame([$terms, $audits], $history());
    }

    public function testDirectStartFromEmptyClinicRejectsStaleAndForeignReviews(): void
    {
        $session = ['identity' => $this->operator['email'], 'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'], 'last_check' => time(), 'logged_in' => true, 'global_mode' => true];
        $plan = (int) $this->db->table('plans')->where('status', 'active')->get()->getRow()->id;
        $service = new ControlPlaneSubscriptionService();
        $reviews = [];
        foreach (['en', 'ar'] as $locale) {
            $uuid = $this->generateRfcUuidV4();
            $clinic = (int) (new ClinicModel())->insert([
                'name' => 'TZ Fixture ' . $locale, 'status' => 'active', 'slug' => 'tz-' . substr($uuid, 0, 12), 'uuid' => $uuid,
            ]);
            $this->assertGreaterThan(0, $clinic);
            $this->createdClinicIds[] = $clinic;
            $page = $this->withSession($session + ['cp_ui_locale' => $locale])->get('/controlplane/clinics/' . $clinic);
            $page->assertStatus(200);
            $this->assertSame(1, preg_match('/name="expected_subscription_review" value="([a-f0-9]{64})"/', $page->getBody(), $matches));
            $reviews[$locale] = $matches[1];
        }
        $this->assertNotSame($reviews['en'], $reviews['ar']);
        $path = '/controlplane/clinics/' . $clinic;
        $submit = fn (array $fields) => $this->postWithCsrf($path . '/subscription/start',
            ['plan_id' => $plan, 'duration' => 'lifetime'] + $fields, $session + ['cp_ui_locale' => 'ar']);
        foreach ([[], ['expected_subscription_review' => $reviews['en']]] as $invalid) {
            $this->assertSubscriptionFeedback($submit($invalid), $clinic, 'SubscriptionReview.retry', 'alert', 'ar');
            $this->assertNull($service->replacementReview($clinic)['current']);
        }
        $fields = ['expected_subscription_review' => $reviews['ar']];
        $this->assertSubscriptionFeedback($submit($fields), $clinic, 'UI.subscriptionCode_started', 'status', 'ar');
        $current = $service->replacementReview($clinic)['current'];
        $this->assertSame('active', $current['status']);
        $this->assertNull($current['end_at']);
        $retry = $this->assertSubscriptionFeedback($submit($fields), $clinic, 'SubscriptionReview.retry', 'alert', 'ar');
        $this->assertSame(1, $retry->query('//*[@id="clinic-subscription" and @data-retry="start"]//form[contains(@action,"/subscription/start")]//input[@name="expected_subscription_review"]')->length);
        $this->assertSame($service->replacementReview($clinic)['revision'],
            $retry->evaluate('string(//*[@id="clinic-subscription"]//input[@name="expected_subscription_review"]/@value)'));
        $this->assertSame($current, $service->replacementReview($clinic)['current']);
    }

    public function testLockedBoundaryRejectsReplacementWithIdenticalTokens(): void
    {
        $fixture = $this->createFixtureClinic();
        $id = $fixture['subscription_id'];
        $clinic = $fixture['clinic_id'];
        $actor = (int) $this->operator['id'];
        session()->set(['global_mode' => true, 'user_id' => $actor]);
        $reader = Database::connect('tests', false);
        $read = static fn () => $reader->table('clinic_subscriptions')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();
        $copy = $read()[0];
        unset($copy['id']);
        $this->db->table('clinic_subscriptions')->insert($copy);
        $before = $read();
        $this->assertCount(2, $before);
        $token = $copy['updated_at'] ?? '__NULL__';
        $service = new ControlPlaneSubscriptionService();
        foreach ([
            $service->extendSubscription($clinic, 'monthly', $actor, '__NULL__', $token, expectedSubscriptionId: $id),
            $service->updateSubscriptionDates($clinic, null, '2099-01-01 00:00:00', $actor, $copy['start_at'], '__NULL__', $token, expectedSubscriptionId: $id),
            $service->cancelSubscription($clinic, $actor, 'manual', $token, expectedSubscriptionId: $id),
        ] as $denied) {
            $this->assertSame('stale_state', $denied['code']);
        }
        $this->assertSame($before, $read());
        $reader->close();
    }
}
