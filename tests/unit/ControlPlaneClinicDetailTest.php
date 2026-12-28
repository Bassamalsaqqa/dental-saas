<?php

namespace Tests\Unit;

use App\Models\ClinicModel;
use App\Models\ClinicUserModel;
use App\Models\RoleModel;
use App\Models\SettingsModel;
use App\Models\UserModel;
use App\Services\ClinicAdminLifecycleService;
use App\Services\PermissionService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Database;

final class ControlPlaneClinicDetailTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected $db;
    private ClinicModel $clinicModel;
    private ClinicUserModel $clinicUserModel;
    private UserModel $userModel;
    private RoleModel $roleModel;
    private SettingsModel $settingsModel;

    private array $fixtureClinics = [];
    private array $fixtureUsers = [];
    private ?int $fixturePlan = null;

    // The administrator service rejects nested transactions. End the empty
    // wrapper before creating fixtures only for tests that need its writer.
    private function startAdministratorFixture(): void
    {
        $this->assertSame(1, $this->db->transDepth);
        $this->assertTrue($this->db->transRollback());
    }

    private function provideRestoreSeat(array $clinic): void
    {
        $this->assertTrue($this->db->table('plans')->insert([
            'name' => $clinic['slug'], 'status' => 'active', 'limits_json' => '{"users_max":1}', 'features_json' => '{}',
        ]));
        $planId = (int) $this->db->insertID();
        if ($this->db->transDepth === 0) {
            $this->fixturePlan = $planId;
        }
        $this->assertTrue($this->db->table('clinic_subscriptions')->insert([
            'clinic_id' => $clinic['id'], 'plan_id' => $planId,
            'status' => 'active', 'start_at' => gmdate('Y-m-d H:i:s', time() - 60),
        ]));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = Database::connect();
        $this->db->transBegin();

        $this->clinicModel = new ClinicModel();
        $this->clinicUserModel = (new ClinicUserModel())->withoutTenantScope();
        $this->userModel = new UserModel();
        $this->roleModel = new RoleModel();
        $this->settingsModel = (new SettingsModel())->withoutTenantScope();
    }

    protected function tearDown(): void
    {
        if ($this->db && $this->db->transDepth > 0) {
            $this->db->transRollback();
        }
        $this->db?->resetTransStatus();
        if ($this->fixtureClinics) {
            foreach (['notifications', 'clinic_subscriptions', 'settings', 'clinic_users'] as $table) {
                $this->db->table($table)->whereIn('clinic_id', $this->fixtureClinics)->delete();
            }
            $this->db->table('clinics')->whereIn('id', $this->fixtureClinics)->delete();
        }
        if ($this->fixtureUsers) {
            $this->db->table('control_plane_audits')->whereIn('actor_user_id', $this->fixtureUsers)->delete();
            $this->db->table('user_roles')->whereIn('user_id', $this->fixtureUsers)->delete();
            $this->db->table('users')->whereIn('id', $this->fixtureUsers)->delete();
        }
        if ($this->fixturePlan) {
            $this->db->table('plans')->where('id', $this->fixturePlan)->delete();
        }
        parent::tearDown();
    }

    private function createClinic(string $name = 'Detail Test Clinic'): array
    {
        $slug = 'detail-clinic-' . bin2hex(random_bytes(6));
        $uuid = sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
        $this->assertTrue($this->db->table('clinics')->insert([
            'name' => $name,
            'slug' => $slug,
            'uuid' => $uuid,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]));
        $clinicId = (int) $this->db->insertID();
        if ($this->db->transDepth === 0) {
            $this->fixtureClinics[] = $clinicId;
        }

        return $this->clinicModel->find($clinicId);
    }

    private function createUser(string $prefix = 'detailuser', int $active = 1): array
    {
        $shortPrefix = substr(preg_replace('/[^a-z0-9]/', '', strtolower($prefix)), 0, 10);
        $token = bin2hex(random_bytes(4));
        $username = $shortPrefix . '_' . $token;
        $this->assertTrue($this->db->table('users')->insert([
            'ip_address' => '127.0.0.1',
            'username' => $username,
            'password' => 'secret_12345678',
            'email' => $username . '@example.test',
            'first_name' => 'Detail',
            'last_name' => ucfirst($shortPrefix),
            'active' => $active,
            'created_on' => time(),
        ]));
        $userId = (int) $this->db->insertID();
        if ($this->db->transDepth === 0) {
            $this->fixtureUsers[] = $userId;
        }

        return $this->userModel->find($userId);
    }

    private function getAdminRoleId(): int
    {
        $role = $this->roleModel->getBySlug('practice_manager') ?: $this->roleModel->getBySlug('clinic_admin');
        return (int) $role['id'];
    }

    private function getStaffRoleId(): int
    {
        $role = $this->roleModel->getBySlug('read_only') ?: $this->roleModel->getBySlug('receptionist');
        return (int) $role['id'];
    }

    private function getControlPlaneSession(string $locale = 'en'): array
    {
        $role = $this->roleModel->getBySlug('super_admin');
        $this->assertSame(1, (int) ($role['is_active'] ?? 0), 'The synthetic target requires an active platform role.');
        $superAdmin = $this->createUser('operator');
        $this->assertTrue($this->db->table('user_roles')->insert([
            'user_id' => $superAdmin['id'], 'role_id' => $role['id'],
            'is_active' => 1, 'assigned_by' => $superAdmin['id'],
        ]));
        return [
            'cp_ui_locale' => $locale,
            'identity' => $superAdmin['email'],
            'email' => $superAdmin['email'],
            'user_id' => (int) $superAdmin['id'],
            'last_check' => time(),
            'global_mode' => true,
            'logged_in' => true,
        ];
    }

    /**
     * Test clinic detail renders 200 with healthy administrator
     */
    public function testGetControlPlaneClinicWithHealthyAdmin(): void
    {
        $clinic = $this->createClinic('Clinic Healthy Detail');
        $user = $this->createUser('healthy_admin', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        $result = $this->withSession($sessionData)->get('/controlplane/clinics/' . $clinic['id']);
        $result->assertStatus(200);
        $result->assertSee(lang('UI.clinicAdminTitle'));
        $result->assertSee($user['email']);
        $result->assertSee(lang('UI.clinicAdminHealthy'));
    }

    /**
     * Test clinic detail renders 200 with unassigned administrator (no admin)
     */
    public function testGetControlPlaneClinicWithUnassignedAdmin(): void
    {
        $clinic = $this->createClinic('Clinic Unassigned Detail');

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        $result = $this->withSession($sessionData)->get('/controlplane/clinics/' . $clinic['id']);
        $result->assertStatus(200);
        $result->assertSee(lang('UI.clinicAdminTitle'));
        $result->assertSee(lang('UI.clinicAdminUnassigned'));
        $result->assertSee(lang('UI.clinicAdminAssignBtn'));

        $this->assertVerifiedReturnClinic($sessionData, '/controlplane/clinics/' . $clinic['id']);
    }

    private function assertVerifiedReturnClinic(array $operator, string $detailPath): void
    {
        // The operator belongs to a different clinic from the one being inspected.
        $returnClinic = $this->createClinic('Return <b>Clinic</b> & "Team"');
        $clinicId = (int) $returnClinic['id'];
        $roleId = $this->getStaffRoleId();
        $membership = ['clinic_id' => $clinicId, 'user_id' => $operator['user_id']];
        $this->assertTrue($this->db->table('clinic_users')->insert($membership + [
            'role_id' => $roleId, 'status' => 'active', 'created_at' => date('Y-m-d H:i:s'),
        ]));
        $operator['controlplane_return_membership_id'] = (int) $this->db->insertID();
        $operator['controlplane_return_clinic_id'] = $clinicId;
        $operator['controlplane_return_clinic_role_id'] = $roleId;
        $operator['controlplane_return_clinic_name'] = 'Stale session name';

        $permissions = new PermissionService($this->db);
        $this->assertTrue($permissions->isSuperAdmin($operator['user_id']));
        $this->assertSame($roleId, $permissions->getTenantRoleId($operator['user_id'], $clinicId));

        $exit = "//form[@method='post' and @action='" . base_url('controlplane/exit') . "']";
        $target = "$exit//button[@type='submit' and @aria-describedby='platform-exit-target']/*[@id='platform-exit-target']";
        $page = $this->pageDom($this->withSession($operator)->get($detailPath));
        $this->assertSame(lang('Studio.platformClinicUnavailable'), $page->evaluate("normalize-space($target)"));

        // Only the subscription changes. The same session should now show the verified destination.
        $this->provideRestoreSeat($returnClinic);
        $page = $this->pageDom($this->withSession($operator)->get($detailPath));
        $this->assertSame(1, $page->query($target)->length);
        $this->assertSame(0, $page->query("$exit//*[@name='clinic_id']")->length);
        $this->assertSame("#$clinicId", $page->evaluate("string($target/bdi[1])"));
        $this->assertSame($returnClinic['name'], $page->evaluate("string($target/bdi[2])"));
        $this->assertSame($returnClinic['name'], $page->evaluate("string($target/bdi[2]/@title)"));
        $this->assertStringNotContainsString('Stale session name', $page->evaluate("string($target)"));

        $marker = $page->evaluate("string($exit/input[@type='hidden' and @name='rendered_context']/@value)");
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $marker);
        $changed = $operator;
        unset($changed['controlplane_return_clinic_id']);
        $reply = $this->postWithCsrf('/controlplane/exit', ['rendered_context' => $marker], $changed);
        $reply->assertRedirectTo('/controlplane/dashboard');
        $reply->assertSessionHas('platformSwitchChanged', true);
        $this->assertTrue(session('global_mode'));
        $this->assertNull(session('active_clinic_id'));

        $this->assertTrue($this->db->table('clinic_users')->where($membership)->update(['status' => 'inactive']));
        $this->assertSame(1, $this->db->affectedRows());
        $this->assertNull($permissions->getTenantRoleId($operator['user_id'], $clinicId));
        $page = $this->pageDom($this->withSession($operator)->get($detailPath));
        $this->assertSame(lang('Studio.platformClinicSelection'), $page->evaluate("normalize-space($target)"));
    }

    /**
     * Test clinic detail renders 200 with disabled designated administrator
     */
    public function testGetControlPlaneClinicWithDisabledAdmin(): void
    {
        $clinic = $this->createClinic('Clinic Disabled Detail');
        $user = $this->createUser('disabled_admin', 0); // Deactivated account
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        $result = $this->withSession($sessionData)->get('/controlplane/clinics/' . $clinic['id']);
        $result->assertStatus(200);
        $result->assertSee(lang('UI.clinicAdminTitle'));
        $result->assertSee($user['email']);
        $result->assertSee(lang('UI.clinicAdminDisabledUser'));
    }

    /**
     * Test fail-closed control plane filter without global_mode
     */
    public function testControlPlaneFilterFailsClosedWithoutGlobalMode(): void
    {
        $clinic = $this->createClinic('Filter Test Clinic');

        $operator = $this->getControlPlaneSession();
        $operator['global_mode'] = false;
        $path = '/controlplane/clinics/' . $clinic['id'];
        $result = $this->withSession($operator)->get($path);
        $result->assertStatus(302);
        $result->assertRedirectTo('/controlplane');

        $staff = $this->createUser('nonoperator');
        $operator['global_mode'] = true;
        $operator['user_id'] = (int) $staff['id'];
        $operator['identity'] = $operator['email'] = $staff['email'];
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->expectExceptionCode(404);
        $this->withSession($operator)->get($path);
    }

    private function pageDom(TestResponse $page): \DOMXPath
    {
        $page->assertStatus(200);
        $dom = new \DOMDocument();
        $this->assertTrue(@$dom->loadHTML('<?xml encoding="UTF-8">' . $page->response()->getBody()));
        return new \DOMXPath($dom);
    }

    /** Read only the chosen dialog. Profile pages can repeat an action for several clinics. */
    private function administratorForm(array $session, array $clinic, array $user, string $action, bool $profile = false): array
    {
        $clinicId = (int) $clinic['id'];
        $userId = (int) $user['id'];
        $path = $profile ? "/controlplane/users/$userId" : "/controlplane/clinics/$clinicId";
        $route = "$path/admin/$action";
        $page = $this->pageDom($this->withSession($session)->withHeaders([])->get($path));
        $form = "//form[@action='" . base_url($route) . "']";
        if ($profile) {
            $form .= "[.//input[@name='clinic_id' and @value='$clinicId']]";
        }
        $this->assertSame(1, $page->query($form)->length, $route);
        if (!$profile) {
            $this->assertSame(1, $page->query("//button[@data-dialog='clinic-admin-$action' and not(@disabled)]")->length);
        }
        $this->assertSame(1, $page->query("$form//button[@type='submit' and @data-review-enable]")->length);
        $fields = [];
        foreach ($page->query("$form//input[@type='hidden' and @name]") as $input) {
            $name = $input->getAttribute('name');
            $this->assertArrayNotHasKey($name, $fields);
            $fields[$name] = $input->getAttribute('value');
        }
        $this->assertNotEmpty($fields[csrf_token()]);
        if ($profile || $action === 'restore') {
            $this->assertNotEmpty($fields['record_revision']);
        } else {
            $this->assertSame(1, $page->query("$form//select[@name='user_id']/option[@value='$userId']")->length);
            $reviews = json_decode($fields['candidate_reviews'], true, 3, JSON_THROW_ON_ERROR);
            $this->assertNotEmpty($reviews[$userId]);
            $fields['user_id'] = (string) $userId;
        }
        if ($action === 'restore') {
            $this->assertSame((string) $userId, $fields['expected_designated_admin_id']);
            if (!$profile) {
                $this->assertSame((string) $userId, $fields['user_id']);
            }
        }
        return [$route, $fields];
    }

    private function postWithCsrf(string $path, array $data, array $session): TestResponse
    {
        $data[csrf_token()] ??= csrf_hash();
        return $this->withSession($session)->withHeaders([
            'Cookie' => config('Security')->cookieName . '=' . $data[csrf_token()],
            'X-CSRF-TOKEN' => $data[csrf_token()],
        ])->post($path, $data);
    }

    private function assertAdminResult(TestResponse $reply, string $route, array $clinic, array $user,
        string $key, bool $success = false): void
    {
        $reply->assertStatus(302);
        $path = dirname($route, 2);
        $query = (string) parse_url($reply->getRedirectUrl(), PHP_URL_QUERY);
        $this->assertMatchesRegularExpression('/^result=[a-f0-9]{32}$/D', $query);
        $reply->assertRedirectTo(base_url($path . '?' . $query));
        $reply->assertSessionMissing('success');
        $reply->assertSessionMissing('error');

        $locale = session('cp_ui_locale');
        $page = $this->pageDom($this->withSession()->withHeaders([])->get($path . '?' . $query));
        $this->assertSame($locale, $page->evaluate('string(/html/@lang)'));
        $label = lang("UI.$key", [], $locale);
        $this->assertNotSame("UI.$key", $label);
        $expected = lang('Studio.platformClinic', [], $locale) . " \u{2066}#{$clinic['id']}\u{2069} · "
            . lang('Studio.platformAccountId', [], $locale) . " \u{2066}#{$user['id']}\u{2069} · " . $label;
        $notice = $success ? "//main/div[@role='status' and @class='studio-flash']" : "//main//*[@role='alert' and @autofocus]";
        $this->assertSame(1, $page->query($notice)->length);
        $opposite = $success ? "//main//*[@role='alert' and @autofocus]" : "//main/div[@class='studio-flash']";
        $this->assertSame(0, $page->query($opposite)->length);
        $this->assertSame($expected, trim($page->evaluate("string($notice)")));
    }

    /**
     * Test POST /controlplane/clinics/{id}/admin/assign assigns admin and redirects
     */
    public function testPostAssignAdminSucceeds(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('Assign Controller Clinic');
        $user = $this->createUser('assign_ctrl_user', 1);
        $staffRoleId = $this->getStaffRoleId();
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'assign');
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminCode_admin_assigned', success: true);

        // Verify setting and role updated
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNotNull($setting);
        $this->assertSame((string) $user['id'], $setting['setting_value']);

        $m = $this->clinicUserModel
            ->where('clinic_id', $clinic['id'])
            ->where('user_id', $user['id'])
            ->first();
        $this->assertSame($adminRoleId, (int) $m['role_id']);
    }

    /**
     * Test POST /controlplane/clinics/{id}/admin/replace with previous_admin_action = demote_to_staff
     */
    public function testPostReplaceAdminWithDemote(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('Replace Ctrl Demote Clinic');
        $user1 = $this->createUser('ctrl_prev_admin', 1);
        $user2 = $this->createUser('ctrl_new_admin', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user1['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user1['id'],
            'setting_type' => 'number',
        ]);

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user2['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user2, 'replace');
        $this->assertSame((string) $user1['id'], $fields['expected_admin_id']);
        $fields['previous_admin_action'] = 'demote_to_staff';
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user2, 'clinicAdminCode_admin_replaced', success: true);

        // Verify user 2 is now admin
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertSame((string) $user2['id'], $setting['setting_value']);

        // Verify user 1 demoted to staff
        $m1 = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $user1['id'])->first();
        $this->assertSame($staffRoleId, (int) $m1['role_id']);
    }

    /**
     * Test POST /controlplane/clinics/{id}/admin/replace with previous_admin_action = keep_role
     */
    public function testPostReplaceAdminWithKeepRole(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('Replace Ctrl Keep Clinic');
        $user1 = $this->createUser('ctrl_keep_prev', 1);
        $user2 = $this->createUser('ctrl_keep_new', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user1['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user1['id'],
            'setting_type' => 'number',
        ]);

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user2['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user2, 'replace');
        $this->assertSame((string) $user1['id'], $fields['expected_admin_id']);
        $fields['previous_admin_action'] = 'keep_role';
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user2, 'clinicAdminCode_admin_replaced', success: true);

        // Verify user 1 role kept as admin
        $m1 = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $user1['id'])->first();
        $this->assertSame($adminRoleId, (int) $m1['role_id']);
        $m2 = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $user2['id'])->first();
        $this->assertSame($adminRoleId, (int) $m2['role_id']);
        $setting = $this->settingsModel->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)->first();
        $this->assertSame((string) $user2['id'], $setting['setting_value']);
    }

    /**
     * Test POST /controlplane/clinics/{id}/admin/restore succeeds with expected_designated_admin_id
     */
    public function testPostRestoreAdminSucceeds(): void
    {
        $this->restoreScenario(false);
    }

    public function testExpiredSupportRestoresOnlyAdministratorBeforeSeparateRenewal(): void
    {
        $this->restoreScenario(true);
    }

    private function restoreScenario(bool $expired): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('Restore Ctrl Clinic');
        $user = $this->createUser('ctrl_restore_user', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        // Degraded membership: inactive status
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $staffRoleId,
            'status' => 'inactive',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        $this->provideRestoreSeat($clinic);
        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        if ($expired) {
            $id = (int)$clinic['id'];
            $term = fn() => $this->db->table('clinic_subscriptions')->where('clinic_id', $id)->get()->getRowArray();
            $this->db->table('clinic_subscriptions')->where('clinic_id', $id)->update([
                'start_at'=>'2025-01-01 00:00:00', 'end_at'=>'2025-02-01 00:00:00', 'grace_days'=>0,
            ]);
            $before = $term();
            $this->assertSame('EXPIRED', \App\Models\ClinicSubscriptionModel::evaluateStanding($before)['reason']);
            $support = "/controlplane/clinics/$id/support";
            $this->db->table('notifications')->insert(['clinic_id'=>$id, 'channel_type'=>'whatsapp',
                'recipient_type'=>'external','recipient_address'=>'private@example.test','payload_json'=>'{}',
                'status'=>'failed', 'failure_reason'=>'CHANNEL_NOT_READY_AT_DISPATCH','created_at'=>gmdate('Y-m-d H:i:s')]);
            $case = (int)$this->db->insertID();
            $queue = fn() => $this->db->table('notifications')->where('clinic_id', $id)->get()->getResultArray();
            $failed = $queue();
            // Stored 'expired' must not bypass term validation for a support visit.
            $model = \App\Models\ClinicSubscriptionModel::class;
            $stored = ['status'=>'expired'] + $before;
            $this->assertSame('EXPIRED', $model::evaluateStanding($stored)['reason']);
            foreach (['start_at'=>'2025-03-01 00:00:00', 'end_at'=>null, 'grace_days'=>-1] as $key=>$value) {
                $this->assertNotSame('EXPIRED', $model::evaluateStanding([$key=>$value]+$stored)['reason']);
            }
            $this->db->table('clinic_subscriptions')->where('clinic_id', $id)
                ->update(['status'=>'expired','start_at'=>'2025-03-01 00:00:00']);
            try {
                $this->postWithCsrf($support, ['action'=>'start'], $sessionData);
                self::fail('Malformed expiration must not permit support.');
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $denied) {
                self::assertSame(404, $denied->getCode());
            }
            $this->assertNull(session('platform_review'));
            $this->db->table('clinic_subscriptions')->where('clinic_id', $id)
                ->update(['status'=>$before['status'],'start_at'=>$before['start_at'],'updated_at'=>$before['updated_at']]);
            $diagnosis = $this->postWithCsrf($support, ['action'=>'start','case'=>(string)$case], $sessionData);
            $diagnosis->assertStatus(200);
            $diagnosis->assertSee(lang('Studio.pcReviewChannel'));
            $diagnosis->assertDontSee('private@example.test');
            $sessionData['platform_review'] = session('platform_review');
            $this->assertSame($id, $sessionData['platform_review']['clinic']);
            $empty = $this->postWithCsrf($support, ['action'=>'start','case'=>'0'], $sessionData);
            $empty->assertStatus(200);
            $empty->assertSee(lang('Studio.pcReviewEmpty'));
            $this->assertSame($sessionData['platform_review'], session('platform_review'));
            $detail = $this->withSession($sessionData)->get("/controlplane/clinics/$id");
            $detail->assertSee(lang('Studio.pcReviewExit'));
            $detail->assertSee(lang('Studio.pcReviewUntil'));
        }

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'restore');
        if ($expired) {
            $this->assertSame($sessionData['platform_review']['id'], $fields['support_visit']);
            // The term can change after support starts. Recheck it while holding the clinic lock.
            $this->db->transBegin();
            try {
                $this->db->query('SELECT id FROM clinics WHERE id=? FOR UPDATE', [$id]);
                $this->db->table('clinic_subscriptions')->where('clinic_id',$id)
                    ->update(['status'=>'expired','start_at'=>'2025-03-01 00:00:00']);
                $this->assertSame('subscription_inactive', (new \App\Services\PlanGuard($this->db))
                    ->administratorSeatDenial($id, $before, $fields['support_visit']));
            } finally {
                $this->db->transRollback();
            }
            $this->assertFalse(ClinicAdminLifecycleService::supportMatches($id + 1, $sessionData['user_id'], $fields['support_visit']));
        }
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminCode_admin_restored', success: true);

        // Membership should now be active with admin role
        $m = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $user['id'])->first();
        $this->assertSame('active', $m['status']);
        $this->assertSame($adminRoleId, (int) $m['role_id']);
        if ($expired) {
            $this->assertSame($failed, $queue());
            $this->assertSame($before, $term());
            $this->assertFalse(\App\Models\ClinicSubscriptionModel::evaluateStanding($term())['is_valid']);
            $this->postWithCsrf($support, ['action'=>'end','visit'=>$fields['support_visit']], $sessionData)->assertStatus(302);
            $this->assertNull(session('platform_review'));
            $renew = (new \App\Services\ControlPlaneSubscriptionService())->extendSubscription(
                $id, 'monthly', $sessionData['user_id'], $before['end_at'],
                $before['updated_at'] ?? \App\Services\ControlPlaneSubscriptionService::TOKEN_NULL,
                expectedSubscriptionId:(int)$before['id'], renewToday:true);
            $this->assertTrue($renew['success'], $renew['code'] ?? '');
            $this->assertTrue(\App\Models\ClinicSubscriptionModel::evaluateStanding($term())['is_valid']);
        }
    }

    /**
     * Blocking Finding 1: EnsureControlPlaneInvoicesTables down() is non-destructive
     * Invoking down() must not drop either table or delete existing rows.
     */
    public function testEnsureControlPlaneInvoicesTablesDownIsNonDestructive(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-09-14-200000_EnsureControlPlaneInvoicesTables.php';
        $migration = new \App\Database\Migrations\EnsureControlPlaneInvoicesTables();

        $this->assertTrue($this->db->tableExists('control_plane_invoices'));
        $this->assertTrue($this->db->tableExists('control_plane_invoice_payments'));

        $clinic = $this->createClinic('Migration Down Clinic');
        $invoiceNumber = 'TEST-DOWN-' . bin2hex(random_bytes(4));
        $this->db->table('control_plane_invoices')->insert([
            'clinic_id' => $clinic['id'],
            'invoice_number' => $invoiceNumber,
            'status' => 'draft',
            'subtotal' => 100.00,
            'tax_amount' => 0.00,
            'total_amount' => 100.00,
            'currency' => 'USD',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $insertedId = $this->db->insertID();

        // Invoke down()
        $migration->down();

        // Tables must still physically exist
        $this->assertTrue($this->db->tableExists('control_plane_invoices'));
        $this->assertTrue($this->db->tableExists('control_plane_invoice_payments'));

        // Row must still exist
        $row = $this->db->table('control_plane_invoices')->where('id', $insertedId)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertSame($invoiceNumber, $row['invoice_number']);
    }

    /**
     * Blocking Finding 2: When invoice query fails, page renders successfully,
     * surfaces the warning and suppresses both totals and the empty state.
     */
    public function testShowRecoversGracefullyFromInvoiceQueryFailure(): void
    {
        $clinic = $this->createClinic('Clinic Graceful Invoice Fail');

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        $controller = new \App\Controllers\ControlPlane\Clinics();
        $request = \Config\Services::request();
        $response = \Config\Services::response();
        $logger = \Config\Services::logger();
        $controller->initController($request, $response, $logger);

        // Inject an invoice model that simulates query failure
        $failingInvoiceModel = new class extends \App\Models\ControlPlaneInvoiceModel {
            public function getInvoicesWithClinic(array $filters = []): array
            {
                throw new \Error('Call to a member function getResult() on bool');
            }
        };
        $controller->setInvoiceModel($failingInvoiceModel);

        $output = $controller->show((int) $clinic['id']);
        $this->assertIsString($output);
        $this->assertStringContainsString($clinic['name'], $output);
        $this->assertStringContainsString(lang('UI.billingDataUnavailable'), $output);
        $this->assertStringNotContainsString(lang('Studio.pcNoInvoices'), $output);
        $this->assertStringNotContainsString('platform-invoice-metrics', $output);
        $this->assertStringNotContainsString('data-clinic-invoice', $output);
    }

    /**
     * Blocking Finding 2: When query succeeds and is genuinely empty,
     * page renders the localized empty state and empty totals without a warning.
     */
    public function testShowWithEmptyInvoicesRendersNormalEmptyState(): void
    {
        $clinic = $this->createClinic('Clinic Empty Invoices Normal');

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        $controller = new \App\Controllers\ControlPlane\Clinics();
        $request = \Config\Services::request();
        $response = \Config\Services::response();
        $logger = \Config\Services::logger();
        $controller->initController($request, $response, $logger);

        $output = $controller->show((int) $clinic['id']);
        $this->assertIsString($output);
        $this->assertStringContainsString(lang('Studio.pcNoInvoices'), $output);
        $this->assertStringContainsString('platform-invoice-metrics', $output);
        $this->assertStringContainsString('<dd>—</dd>', $output);
        $this->assertStringNotContainsString(lang('UI.billingDataUnavailable'), $output);
    }

    /**
     * Parity Scenario 1: One explicit active designation: registry and detail show the same user.
     */
    public function testRegistryAndDetailParityExplicitActiveDesignation(): void
    {
        $clinic = $this->createClinic('Parity Explicit Active');
        $user = $this->createUser('parity_admin', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        $service = new ClinicAdminLifecycleService();
        $adminInfo = $service->getClinicAdministrator((int) $clinic['id']);
        $this->assertTrue($adminInfo['has_admin']);
        $this->assertSame($user['email'], $adminInfo['admin_email']);
        $this->assertSame(ClinicAdminLifecycleService::STATE_HEALTHY, $adminInfo['state']);

        $bulkMap = $service->getClinicAdministrators([(int) $clinic['id']]);
        $this->assertArrayHasKey((int) $clinic['id'], $bulkMap);
        $this->assertSame($user['email'], $bulkMap[(int) $clinic['id']]['admin_email']);
        $this->assertSame(ClinicAdminLifecycleService::STATE_HEALTHY, $bulkMap[(int) $clinic['id']]['state']);
    }

    /**
     * Parity Scenario 2: Explicit designated user globally disabled:
     * both surfaces retain that identity and show disabled/degraded; no other manager is promoted.
     */
    public function testRegistryAndDetailParityDisabledAdminRetainsIdentity(): void
    {
        $clinic = $this->createClinic('Parity Disabled Admin');
        $disabledAdmin = $this->createUser('disabled_desig', 0);
        $activeManager = $this->createUser('active_other_mgr', 1);
        $adminRoleId = $this->getAdminRoleId();

        // Both belong to clinic with manager role
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $disabledAdmin['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
        ]);
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $activeManager['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        // Explicit designation is disabledAdmin
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $disabledAdmin['id'],
            'setting_type' => 'number',
        ]);

        $service = new ClinicAdminLifecycleService();
        $adminInfo = $service->getClinicAdministrator((int) $clinic['id']);
        $this->assertTrue($adminInfo['has_admin']);
        $this->assertSame($disabledAdmin['email'], $adminInfo['admin_email']);
        $this->assertSame(ClinicAdminLifecycleService::STATE_DISABLED_USER, $adminInfo['state']);

        $bulkMap = $service->getClinicAdministrators([(int) $clinic['id']]);
        $this->assertSame($disabledAdmin['email'], $bulkMap[(int) $clinic['id']]['admin_email']);
        $this->assertSame(ClinicAdminLifecycleService::STATE_DISABLED_USER, $bulkMap[(int) $clinic['id']]['state']);
    }

    /**
     * Parity Scenario 3: Designated user globally reactivated but membership inactive:
     * both surfaces show the same designated user and restoration is available.
     */
    public function testRegistryAndDetailParityReactivatedUserWithInactiveMembership(): void
    {
        $clinic = $this->createClinic('Parity Inactive Membership');
        $user = $this->createUser('reactivated_admin', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'inactive',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        $service = new ClinicAdminLifecycleService();
        $adminInfo = $service->getClinicAdministrator((int) $clinic['id']);
        $this->assertSame($user['email'], $adminInfo['admin_email']);
        $this->assertSame(ClinicAdminLifecycleService::STATE_INACTIVE_MEMBERSHIP, $adminInfo['state']);

        $bulkMap = $service->getClinicAdministrators([(int) $clinic['id']]);
        $this->assertSame($user['email'], $bulkMap[(int) $clinic['id']]['admin_email']);
        $this->assertSame(ClinicAdminLifecycleService::STATE_INACTIVE_MEMBERSHIP, $bulkMap[(int) $clinic['id']]['state']);
    }

    /**
     * Parity Scenario 5: Clinic with no designation and multiple managers:
     * legacy fallback is deterministic and consistent on both surfaces, zero mutation on viewing.
     */
    public function testRegistryAndDetailParityNoDesignationFallbackDeterministic(): void
    {
        $clinic = $this->createClinic('Parity Fallback Multi Mgr');
        $adminRoleId = $this->getAdminRoleId();

        $managerA = $this->createUser('fallback_a', 1);
        $managerB = $this->createUser('fallback_b', 1);

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $managerA['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s', strtotime('-3 days')),
        ]);
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $managerB['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        $service = new ClinicAdminLifecycleService();
        $single = $service->getClinicAdministrator((int) $clinic['id']);
        $bulk = $service->getClinicAdministrators([(int) $clinic['id']])[(int) $clinic['id']];

        $this->assertSame($managerA['email'], $single['admin_email']);
        $this->assertSame($managerA['email'], $bulk['admin_email']);
        $this->assertSame('fallback', $single['designation_source']);
        $this->assertSame('fallback', $bulk['designation_source']);
        $this->assertTrue($single['is_fallback']);
        $this->assertFalse($single['is_designated']);

        // Zero mutation: settings table must not have received a written designation
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNull($setting, 'Viewing clinic with fallback must not persist designation to settings');
    }

    /**
     * User Detail Contextual Action: Designate admin for an unassigned clinic where user is member.
     */
    public function testUserDetailContextualDesignateAdminSucceeds(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('User Detail Assign Clinic');
        $user = $this->createUser('user_ctx_assign', 1);
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'designate', profile: true);
        $this->assertSame('', $fields['expected_admin_id']);
        $fields['reason'] = 'Designating from user profile';
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminCode_admin_assigned', success: true);

        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNotNull($setting);
        $this->assertSame((string) $user['id'], $setting['setting_value']);
    }

    /**
     * User Detail Contextual Action: Replace existing admin with demote_to_staff.
     */
    public function testUserDetailContextualDesignateAdminReplacesExistingAdminWithDemote(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('User Detail Replace Clinic');
        $adminA = $this->createUser('user_ctx_admin_a', 1);
        $userB = $this->createUser('user_ctx_admin_b', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $adminA['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $adminA['id'],
            'setting_type' => 'number',
        ]);
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $userB['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $userB, 'designate', profile: true);
        $this->assertSame((string) $adminA['id'], $fields['expected_admin_id']);
        $fields['previous_admin_action'] = 'demote_to_staff';
        $fields['reason'] = 'Replacing administrator from user profile';
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $userB, 'clinicAdminCode_admin_replaced', success: true);

        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertSame((string) $userB['id'], $setting['setting_value']);

        // User A demoted to staff
        $mA = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $adminA['id'])->first();
        $this->assertSame($staffRoleId, (int) $mA['role_id']);
    }

    /**
     * User Detail Contextual Action: Rejects cross-clinic target with zero mutation.
     */
    public function testUserDetailContextualDesignateAdminRejectsCrossClinic(): void
    {
        $clinic = $this->createClinic('User Detail Cross Clinic');
        $user = $this->createUser('user_ctx_nonmember', 1);
        $other = $this->createClinic('Actual Membership Clinic');
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $other['id'], 'user_id' => $user['id'], 'role_id' => $this->getStaffRoleId(),
            'status' => 'active', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $other, $user, 'designate', profile: true);
        $fields['clinic_id'] = (string) $clinic['id'];
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminCrossClinicForbidden');
        // Setting must remain absent
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNull($setting);
        $this->assertSame(0, $this->db->table('clinic_users')->where('clinic_id', $clinic['id'])->countAllResults());
        $this->assertSame(0, $this->db->table('settings')->where('clinic_id', $other['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)->countAllResults());
    }

    /**
     * User Detail Contextual Action: Rejects globally disabled user with zero mutation.
     */
    public function testUserDetailContextualDesignateAdminRejectsDisabledUser(): void
    {
        $clinic = $this->createClinic('User Detail Disabled Clinic');
        $user = $this->createUser('user_ctx_disabled', 1);
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'designate', profile: true);
        $this->db->table('users')->where('id', $user['id'])->update(['active' => 0]);
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminAccountDeactivatedHelp');
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNull($setting);
        $this->assertSame(0, (int) $this->userModel->find($user['id'])['active']);
        $this->assertSame($staffRoleId, (int) $this->clinicUserModel->where('clinic_id', $clinic['id'])->first()['role_id']);
    }

    /**
     * User Detail Contextual Action: Restore admin authority from user profile.
     */
    public function testUserDetailContextualRestoreAdminSucceeds(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('User Detail Restore Clinic');
        $user = $this->createUser('user_ctx_restore', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $staffRoleId,
            'status' => 'inactive',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        $this->provideRestoreSeat($clinic);
        $sessionData = $this->getControlPlaneSession('ar');
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'restore', profile: true);
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminCode_admin_restored', success: true);

        $m = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $user['id'])->first();
        $this->assertSame('active', $m['status']);
        $this->assertSame($adminRoleId, (int) $m['role_id']);
    }

    /**
     * Invariant: Suspension and reactivation alone never alter designated_admin_user_id.
     */
    public function testSuspensionAndReactivationNeverAltersDesignatedAdminSetting(): void
    {
        $clinic = $this->createClinic('Invariant Suspend Reactivate');
        $user = $this->createUser('invariant_user', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        // 1. Suspend user
        $this->db->table('users')->where('id', $user['id'])->update(['active' => 0]);

        $settingAfterSuspend = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNotNull($settingAfterSuspend);
        $this->assertSame((string) $user['id'], $settingAfterSuspend['setting_value']);

        // 2. Reactivate user
        $this->db->table('users')->where('id', $user['id'])->update(['active' => 1]);

        $settingAfterReactivate = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNotNull($settingAfterReactivate);
        $this->assertSame((string) $user['id'], $settingAfterReactivate['setting_value']);
    }

    /**
     * Finding 1: Fallback candidate user profile shows confirm-designation action, not Primary Admin.
     */
    public function testFallbackCandidateUserProfileShowsConfirmDesignationNotPrimaryAdmin(): void
    {
        $clinic = $this->createClinic('Fallback Candidate Clinic');
        $user = $this->createUser('fallback_candidate', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // Ensure NO setting exists in settings table
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNull($setting);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        $result = $this->withSession($sessionData)->get('/controlplane/users/' . $user['id']);
        $result->assertStatus(200);

        // Must display Legacy Administrator Candidate badge
        $result->assertSee(lang('UI.legacyAdminCandidate'));

        // Must provide Confirm Designation / Make Administrator action button
        $result->assertSee(lang('UI.confirmDesignation'));

        // Must NOT display Primary Administrator badge for this user/clinic
        $result->assertDontSee(lang('UI.primaryAdmin'));
    }

    /**
     * Finding 1: Posting confirm designation persists setting, logs audit, and does not duplicate membership.
     */
    public function testPostingConfirmDesignationPersistsSettingAndAuditWithoutDuplicatingMembership(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('Confirm Fallback Clinic');
        $user = $this->createUser('confirm_candidate', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'designate', profile: true);
        $this->assertSame('', $fields['expected_admin_id']);
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $issued = $_SESSION;
        $query = parse_url($result->getRedirectUrl(), PHP_URL_QUERY);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminCode_admin_assigned', success: true);

        // A replay, another operator and a different record cannot display this confirmation.
        $profile = dirname($route, 2);
        $other = $this->getControlPlaneSession();
        foreach ([
            [$_SESSION, $profile],
            [$other + $issued, $profile],
            [$issued, '/controlplane/users/' . $other['user_id']],
        ] as [$session, $path]) {
            $page = $this->pageDom($this->withSession($session)->get("$path?$query"));
            $this->assertSame(lang('PlatformAccount.resultUnavailable'), trim($page->evaluate("string(//main//*[@role='alert' and @autofocus])")));
            $this->assertSame(0, $page->query("//main/div[@class='studio-flash']")->length);
        }

        // 1. Persisted in settings table
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNotNull($setting);
        $this->assertSame((string) $user['id'], $setting['setting_value']);

        // 2. Audit log entry recorded
        $audit = $this->db->table('control_plane_audits')
            ->where('event_type', 'clinic_admin_assigned')
            ->where('actor_user_id', $sessionData['user_id'])
            ->where('route', $route)
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
        $this->assertNotNull($audit);
        $this->assertSame((int) $sessionData['user_id'], (int) $audit['actor_user_id']);

        $metadata = json_decode($audit['metadata_json'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $clinic['id'], $metadata['clinic_id']);
        $this->assertSame((int) $user['id'], $metadata['target_user_id']);

        // 3. Exactly 1 membership row exists (no duplication)
        $memberships = $this->clinicUserModel
            ->where('clinic_id', $clinic['id'])
            ->where('user_id', $user['id'])
            ->findAll();
        $this->assertCount(1, $memberships);

        // 4. Registry and detail report explicit designation
        $lifecycleService = new ClinicAdminLifecycleService();
        $adminInfo = $lifecycleService->getClinicAdministrator($clinic['id']);
        $this->assertTrue($adminInfo['is_designated']);
        $this->assertTrue($adminInfo['has_explicit_admin']);
        $this->assertFalse($adminInfo['is_fallback']);
        $this->assertSame('designated', $adminInfo['designation_source']);

        $bulk = $lifecycleService->getClinicAdministrators([$clinic['id']])[$clinic['id']];
        $this->assertTrue($bulk['is_designated']);
        $this->assertTrue($bulk['has_explicit_admin']);
        $this->assertFalse($bulk['is_fallback']);
        $this->assertSame('designated', $bulk['designation_source']);

        // 5. User profile view now displays Primary Administrator
        $userView = $this->withSession($sessionData)->get('/controlplane/users/' . $user['id']);
        $userView->assertStatus(200);
        $userView->assertSee(lang('UI.primaryAdmin'));
    }

    /**
     * Finding 1: Viewing fallback candidate performs zero mutation on settings table.
     */
    public function testViewingFallbackCandidatePerformsZeroMutationOnSettings(): void
    {
        $clinic = $this->createClinic('Zero Mutation Fallback Clinic');
        $user = $this->createUser('zero_mutate_candidate', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        // View clinic detail page
        $detailRes = $this->withSession($sessionData)->get('/controlplane/clinics/' . $clinic['id']);
        $detailRes->assertStatus(200);

        $settingAfterDetail = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNull($settingAfterDetail, 'Clinic detail view must perform zero settings mutation');

        // View user profile page
        $userRes = $this->withSession($sessionData)->get('/controlplane/users/' . $user['id']);
        $userRes->assertStatus(200);

        $settingAfterUser = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNull($settingAfterUser, 'User profile view must perform zero settings mutation');
    }

    /**
     * Finding 1: Inactive membership fallback candidate cannot be designated.
     */
    public function testInactiveMembershipFallbackCandidateCannotBeDesignated(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('Inactive Candidate Clinic');
        $user = $this->createUser('inactive_candidate', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'designate', profile: true);
        $this->db->table('clinic_users')->where(['clinic_id' => $clinic['id'], 'user_id' => $user['id']])
            ->update(['status' => 'inactive']);
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminCode_inactive_membership_forbidden');
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertNull($setting);
        $this->assertSame('inactive', $this->clinicUserModel->where('clinic_id', $clinic['id'])->first()['status']);
    }

    /**
     * Finding 2: Replace administrator fails closed with zero mutation on omitted, empty, zero, or stale expected_admin_id.
     */
    public function testReplaceAdminFailsClosedOnOmittedEmptyZeroOrStaleExpectedAdminId(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('Stale Concurrency Replace Clinic');
        $adminA = $this->createUser('admin_cur', 1);
        $adminB = $this->createUser('admin_rep', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $adminA['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $adminA['id'],
            'setting_type' => 'number',
        ]);
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $adminB['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        $initialAuditCount = $this->db->table('activity_logs')->countAllResults();

        foreach ([null, '', '0', (string) $adminB['id']] as $expected) {
            [$route, $fields] = $this->administratorForm($sessionData, $clinic, $adminB, 'replace');
            $this->assertSame((string) $adminA['id'], $fields['expected_admin_id']);
            $fields['previous_admin_action'] = 'demote_to_staff';
            if ($expected === null) {
                unset($fields['expected_admin_id']);
            } else {
                $fields['expected_admin_id'] = $expected;
            }
            $result = $this->postWithCsrf($route, $fields, $sessionData);
            $this->assertAdminResult($result, $route, $clinic, $adminB,
                $expected === (string) $adminB['id'] ? 'adminReviewChanged' : 'clinicAdminErrorExpectedAdminRequired');
        }

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $adminB, 'replace');
        $fields['previous_admin_action'] = 'demote_to_staff';
        unset($fields['candidate_reviews']);
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $adminB, 'adminReviewChanged');

        // Even an unchanged incumbent ID cannot authorize a changed candidate.
        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $adminB, 'replace');
        $fields['previous_admin_action'] = 'demote_to_staff';
        $this->db->table('users')->where('id', $adminB['id'])->update(['first_name' => 'Updated']);
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $adminB, 'adminReviewChanged');

        // Zero mutation assertions
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertSame((string) $adminA['id'], $setting['setting_value'], 'Designated admin must not change');

        $mA = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $adminA['id'])->first();
        $this->assertSame($adminRoleId, (int) $mA['role_id'], 'Admin A must still have admin role');

        $mB = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $adminB['id'])->first();
        $this->assertSame($staffRoleId, (int) $mB['role_id']);
        $this->assertSame(0, $this->db->table('control_plane_audits')->where('actor_user_id', $sessionData['user_id'])
            ->where('event_type', 'clinic_admin_replaced')->countAllResults());
        $this->assertSame($initialAuditCount, $this->db->table('activity_logs')->countAllResults(), 'No audit logs written');
    }

    /**
     * Finding 2: Replace administrator fails closed with zero mutation on missing or invalid previous_admin_action.
     */
    public function testReplaceAdminFailsClosedOnMissingOrInvalidPreviousAdminAction(): void
    {
        $clinic = $this->createClinic('Invalid Prev Action Clinic');
        $adminA = $this->createUser('admin_act_a', 1);
        $adminB = $this->createUser('admin_act_b', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $adminA['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $adminA['id'],
            'setting_type' => 'number',
        ]);
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $adminB['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession('ar');

        foreach ([null, 'delete_account_hack'] as $choice) {
            [$route, $fields] = $this->administratorForm($sessionData, $clinic, $adminB, 'replace');
            $this->assertSame((string) $adminA['id'], $fields['expected_admin_id']);
            $this->assertArrayNotHasKey('previous_admin_action', $fields);
            if ($choice !== null) {
                $fields['previous_admin_action'] = $choice;
            }
            $result = $this->postWithCsrf($route, $fields, $sessionData);
            $this->assertAdminResult($result, $route, $clinic, $adminB, 'clinicAdminErrorInvalidPreviousAdminAction');
        }

        // Zero mutation
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertSame((string) $adminA['id'], $setting['setting_value']);
    }

    /**
     * Finding 2: Restore administrator fails closed with zero mutation on omitted, empty, or mismatched expected_designated_admin_id.
     */
    public function testRestoreAdminFailsClosedOnOmittedOrMismatchedExpectedDesignatedAdminId(): void
    {
        $clinic = $this->createClinic('Restore Concurrency Clinic');
        $user = $this->createUser('restore_user', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $staffRoleId,
            'status' => 'inactive',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        foreach ([null, ''] as $expected) {
            [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'restore');
            if ($expected === null) {
                unset($fields['expected_designated_admin_id']);
            } else {
                $fields['expected_designated_admin_id'] = $expected;
            }
            $result = $this->postWithCsrf($route, $fields, $sessionData);
            $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminErrorExpectedAdminRequired');
        }

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $user, 'restore', profile: true);
        $fields['expected_designated_admin_id'] = (string) $sessionData['user_id'];
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminErrorTargetMismatch');

        // Zero mutation: membership remains inactive staff
        $m = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $user['id'])->first();
        $this->assertSame('inactive', $m['status']);
        $this->assertSame($staffRoleId, (int) $m['role_id']);
    }

    /**
     * Finding 3: Localized UI and accessible dialog contract in English and Arabic.
     */
    public function testLocalizedUIAndAccessibleDialogContractInEnglishAndArabic(): void
    {
        $clinic = $this->createClinic('Localization Clinic');
        $user = $this->createUser('loc_candidate', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $membership = (int) $this->db->insertID();
        $sessionData = $this->getControlPlaneSession();
        $path = '/controlplane/users/' . $user['id'];
        foreach (['en' => 'ltr', 'ar' => 'rtl'] as $locale => $direction) {
            $page = $this->pageDom($this->withSession($sessionData)->get("$path?lang=$locale"));
            $this->assertSame($locale, $page->evaluate('string(/html/@lang)'));
            $this->assertSame($direction, $page->evaluate('string(/html/@dir)'));
            $candidate = $locale === 'ar' ? 'مرشح مسؤول غير مؤكد' : lang('UI.legacyAdminCandidate', [], 'en');
            $confirm = $locale === 'ar' ? 'تأكيد التعيين كمسؤول' : lang('UI.confirmDesignation', [], 'en');
            $row = "//tr[@data-membership-dialog='membership-$membership']";
            $this->assertStringContainsString($candidate, $page->evaluate("string($row)"));
            $this->assertSame(1, $page->query("$row//button[@data-dialog='membership-$membership']")->length);

            // Native dialogs opened with showModal() supply the dialog role and modal semantics.
            $dialog = "//dialog[@id='membership-$membership' and @aria-labelledby='membership-title-$membership']";
            $title = "$dialog//h2[@id='membership-title-$membership']";
            $this->assertStringContainsString($clinic['name'], $page->evaluate("string($title)"));
            $form = "$dialog//form[@action='" . base_url("$path/admin/designate") . "' and @data-fallback='1']";
            $this->assertSame($confirm, trim($page->evaluate("string($form//button[@type='submit'])")));
            $this->assertSame($confirm, $page->evaluate("string($form/@data-account-confirm)"));
            $review = "//dialog[@id='platform-account-confirm' and @aria-labelledby='account-confirm-title']";
            $this->assertSame(1, $page->query("$review//h2[@id='account-confirm-title']")->length);
            $this->assertSame(1, $page->query("$review//button[@data-account-proceed]")->length);
        }
    }

    /**
     * Delta Finding 1: Posting /admin/designate for an explicitly designated inactive-member user
     * without expected state rejects with already-designated error and does not restore authority.
     */
    public function testDesignateEndpointRejectsAlreadyDesignatedDegradedUserWithoutRestoring(): void
    {
        $clinic = $this->createClinic('Designated Degraded Clinic');
        $user = $this->createUser('deg_admin', 1);
        $adminRoleId = $this->getAdminRoleId();

        // Membership is inactive
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'inactive',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // Explicitly designated
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user['id'],
            'setting_type' => 'number',
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        $initialAuditCount = $this->db->table('activity_logs')->countAllResults();

        // Only restore is offered. A direct designation without expected state must still fail.
        $route = '/controlplane/users/' . $user['id'] . '/admin/designate';
        $page = $this->pageDom($this->withSession($sessionData)->get(dirname($route, 2)));
        $this->assertSame(0, $page->query("//form[@action='" . base_url($route) . "']")->length);
        $result = $this->postWithCsrf($route, ['clinic_id' => $clinic['id']], $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $user, 'clinicAdminAlreadyDesignatedDegraded');

        // Assert membership remains inactive
        $m = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $user['id'])->first();
        $this->assertSame('inactive', $m['status'], 'Membership status must remain inactive');
        $this->assertSame($adminRoleId, (int) $m['role_id'], 'Role must remain unchanged');

        // Assert setting unchanged
        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertSame((string) $user['id'], $setting['setting_value'], 'Designation setting must remain unchanged');

        // GETs are audited separately from administrator mutation attempts.
        $this->assertSame(0, $this->db->table('control_plane_audits')->where('actor_user_id', $sessionData['user_id'])
            ->whereIn('event_type', ['clinic_admin_assigned', 'clinic_admin_replaced', 'clinic_admin_restored'])->countAllResults());
        $this->assertSame($initialAuditCount, $this->db->table('activity_logs')->countAllResults(), 'Zero audit events logged');
    }

    /**
     * Delta Finding 2: Replace administrator with demote_to_staff preserves inactive membership status of previous admin.
     */
    public function testReplaceAdminDemoteToStaffPreservesInactiveMembershipStatusViaController(): void
    {
        $this->startAdministratorFixture();
        $clinic = $this->createClinic('Demote Inactive Admin Clinic');
        $prevAdmin = $this->createUser('prev_inactive_admin', 1);
        $newAdmin = $this->createUser('new_active_admin', 1);
        $adminRoleId = $this->getAdminRoleId();
        $staffRoleId = $this->getStaffRoleId();

        // Previous admin has inactive membership but was designated
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $prevAdmin['id'],
            'role_id' => $adminRoleId,
            'status' => 'inactive',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('settings')->insert([
            'clinic_id' => $clinic['id'],
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $prevAdmin['id'],
            'setting_type' => 'number',
        ]);

        // New admin is active staff member
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $newAdmin['id'],
            'role_id' => $staffRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        [$route, $fields] = $this->administratorForm($sessionData, $clinic, $newAdmin, 'replace');
        $this->assertSame((string) $prevAdmin['id'], $fields['expected_admin_id']);
        $fields['previous_admin_action'] = 'demote_to_staff';
        $result = $this->postWithCsrf($route, $fields, $sessionData);
        $this->assertAdminResult($result, $route, $clinic, $newAdmin, 'clinicAdminCode_admin_replaced', success: true);

        // Previous admin role changed to staff, BUT status remains inactive!
        $prevM = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $prevAdmin['id'])->first();
        $this->assertSame($staffRoleId, (int) $prevM['role_id'], 'Previous admin must be demoted to staff role');
        $this->assertSame('inactive', $prevM['status'], 'Previous admin membership status MUST remain inactive (no implicit access reactivation)');

        // New admin promoted and designated
        $newM = $this->clinicUserModel->where('clinic_id', $clinic['id'])->where('user_id', $newAdmin['id'])->first();
        $this->assertSame($adminRoleId, (int) $newM['role_id'], 'New admin must have admin role');
        $this->assertSame('active', $newM['status'], 'New admin must have active status');

        $setting = $this->settingsModel
            ->where('clinic_id', $clinic['id'])
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();
        $this->assertSame((string) $newAdmin['id'], $setting['setting_value'], 'New admin is designated');
    }

    /**
     * Delta Finding 3: Localized service outcome flash messages in English and Arabic.
     */
    public function testLocalizedServiceOutcomeFlashMessagesInEnglishAndArabic(): void
    {
        $lifecycleService = new ClinicAdminLifecycleService();

        // English check
        service('request')->setLocale('en');
        service('language')->setLocale('en');

        $enAssignRes = $lifecycleService->formatLocalizedMessage([
            'success' => true,
            'code' => 'admin_assigned',
            'message' => 'The selected user has been assigned as the clinic administrator.',
        ]);
        $this->assertSame('The selected user has been assigned as the clinic administrator.', $enAssignRes);

        $enReplaceRes = $lifecycleService->formatLocalizedMessage([
            'success' => true,
            'code' => 'admin_replaced',
            'message' => 'The clinic administrator has been successfully replaced.',
        ]);
        $this->assertSame('The clinic administrator has been successfully replaced.', $enReplaceRes);

        $enRestoreRes = $lifecycleService->formatLocalizedMessage([
            'success' => true,
            'code' => 'admin_restored',
            'message' => 'Administrator authority has been successfully restored.',
        ]);
        $this->assertSame('Administrator authority has been successfully restored.', $enRestoreRes);

        // Arabic check
        service('request')->setLocale('ar');
        service('language')->setLocale('ar');

        $arAssignRes = $lifecycleService->formatLocalizedMessage([
            'success' => true,
            'code' => 'admin_assigned',
            'message' => 'The selected user has been assigned as the clinic administrator.',
        ]);
        $this->assertSame('تم تعيين المستخدم المختار مسؤولاً عن العيادة بنجاح.', $arAssignRes);

        $arReplaceRes = $lifecycleService->formatLocalizedMessage([
            'success' => true,
            'code' => 'admin_replaced',
            'message' => 'The clinic administrator has been successfully replaced.',
        ]);
        $this->assertSame('تم استبدال مسؤول العيادة بنجاح.', $arReplaceRes);

        $arRestoreRes = $lifecycleService->formatLocalizedMessage([
            'success' => true,
            'code' => 'admin_restored',
            'message' => 'Administrator authority has been successfully restored.',
        ]);
        $this->assertSame('تم استعادة صلاحيات مسؤول العيادة بنجاح.', $arRestoreRes);

        // Reset locale back to en
        service('request')->setLocale('en');
        service('language')->setLocale('en');
    }

    /**
     * Requirement 4: Rendered user detail and clinic detail pages have valid JavaScript syntax
     * and zero duplicate lexical declarations (verified via node --check).
     */
    public function testRenderedPagesHaveValidJavaScriptSyntax(): void
    {
        $clinic = $this->createClinic('JS Check Clinic');
        $user = $this->createUser('js_check_user', 1);
        $adminRoleId = $this->getAdminRoleId();

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinic['id'],
            'user_id' => $user['id'],
            'role_id' => $adminRoleId,
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sessionData = $this->getControlPlaneSession();
        $_SESSION = $sessionData;
        session()->set($sessionData);

        // 1. Check User Detail page JavaScript
        $userRes = $this->withSession($sessionData)->get('/controlplane/users/' . $user['id']);
        $userRes->assertStatus(200);
        $this->assertJavaScriptParsesWithoutErrors($userRes->response()->getBody(), 'controlplane/users/show');

        // 2. Check Clinic Detail page JavaScript
        $clinicRes = $this->withSession($sessionData)->get('/controlplane/clinics/' . $clinic['id']);
        $clinicRes->assertStatus(200);
        $this->assertJavaScriptParsesWithoutErrors($clinicRes->response()->getBody(), 'controlplane/clinics/show');

        // 3. Negative check: verify that assertJavaScriptParsesWithoutErrors fails on duplicate lexical declarations
        $invalidHtml = '<script>let duplicateBinding = 1; let duplicateBinding = 2;</script>';
        $caught = false;
        try {
            $this->assertJavaScriptParsesWithoutErrors($invalidHtml, 'invalidHtml');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $caught = true;
            $this->assertStringContainsString('has already been declared', $e->getMessage());
        }
        $this->assertTrue($caught, 'Parser check must detect duplicate lexical declarations');
    }

    private function assertJavaScriptParsesWithoutErrors(string $html, string $contextName): void
    {
        $dom = new \DOMDocument();
        $this->assertTrue(@$dom->loadHTML('<?xml encoding="UTF-8">' . $html));
        $checked = [];
        $inline = 0;
        foreach ($dom->getElementsByTagName('script') as $script) {
            if ($script->getAttribute('type') === 'application/json') {
                $this->assertIsArray(json_decode($script->textContent, true, 512, JSON_THROW_ON_ERROR));
                continue;
            }
            if ($script->hasAttribute('src')) {
                $src = explode('?', $script->getAttribute('src'), 2)[0];
                $name = basename($src);
                $this->assertMatchesRegularExpression('/^[a-z0-9.-]+\.js$/D', $name);
                $this->assertSame(base_url("assets/js/$name"), $src);
                $path = FCPATH . "assets/js/$name";
                $this->assertFileExists($path);
                $checked[] = $name;
            } else {
                if (trim($script->textContent) === '') {
                    continue;
                }
                $name = 'inline script ' . ++$inline;
                $path = WRITEPATH . 'temp_js_check_' . bin2hex(random_bytes(4)) . '.js';
                $this->assertNotFalse(file_put_contents($path, $script->textContent));
            }
            try {
                $output = [];
                exec('node --check ' . escapeshellarg($path) . ' 2>&1', $output, $exitCode);
                $this->assertSame(0, $exitCode, "JavaScript syntax error in $contextName ($name):\n" . implode("\n", $output));
            } finally {
                if (!$script->hasAttribute('src')) {
                    unlink($path);
                }
            }
        }
        $this->assertTrue($inline > 0 || $checked !== [], "No JavaScript found in $contextName");
        if ($checked) {
            $this->assertContains('studio-admin-review.js', $checked);
            $this->assertContains('studio-platform-confirm.js', $checked);
        }
    }
}

