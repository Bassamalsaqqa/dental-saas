<?php

namespace Tests\Unit;

use App\Models\PlanAuditModel;
use App\Models\SettingsModel;
use App\Models\UserRoleModel;
use App\Services\OnboardingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;

final class ControlPlaneOnboardingBehaviorTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const CREATE = '/controlplane/onboarding/clinic/create';
    private const ALIAS = '/controlplane/clinic/create';

    protected $db;
    private array $operator;
    private array $dto;
    private array $sessionData;
    private array $tables = ['clinics', 'users', 'users_groups', 'clinic_users', 'user_roles', 'clinic_subscriptions', 'settings', 'plan_audits', 'control_plane_audits', 'roles', 'permissions', 'role_permissions'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = Database::connect();
        $this->assertSame(0, $this->db->transDepth);
        $this->operator = $this->db->table('users')->select('users.*')
            ->join('user_roles', 'user_roles.user_id = users.id')->join('roles', 'roles.id = user_roles.role_id')
            ->where('roles.slug', 'super_admin')->where('users.active', 1)->get()->getRowArray();
        $this->assertNotEmpty($this->operator, 'Local bootstrap must have an active CP operator.');
        $plan = $this->db->table('plans')->where('status', 'active')->get()->getRowArray();
        $this->assertNotEmpty($plan);
        $token = bin2hex(random_bytes(8));
        $this->dto = ['clinic_name' => 'Onboarding ' . $token, 'admin_name' => 'Onboarding Administrator',
            'admin_email' => 'onboarding-' . $token . '@example.test', 'admin_password' => 'Test-only-password-123', 'plan_id' => $plan['id']];
        $this->sessionData = ['identity' => $this->operator['email'], 'email' => $this->operator['email'],
            'user_id' => (int) $this->operator['id'], 'last_check' => time(), 'logged_in' => true, 'global_mode' => true];
        $_SESSION = $this->sessionData;
        session()->set($this->sessionData);
        session()->remove('active_clinic_id');
    }

    protected function tearDown(): void
    {
        while ($this->db->transDepth > 0) {
            $this->db->transRollback();
        }
        $this->db->resetTransStatus();
        // Success tests intentionally commit without an enclosing transaction, then remove only their own fixtures.
        $clinics = $this->db->table('clinics')->where('name', $this->dto['clinic_name'])->get()->getResultArray();
        foreach ($clinics as $clinic) {
            foreach (['clinic_subscriptions', 'settings', 'plan_audits', 'clinic_users'] as $table) {
                $this->db->table($table)->where('clinic_id', $clinic['id'])->delete();
            }
            $audits = $this->db->table('control_plane_audits')->whereIn('event_type', ['onboarding_success', 'clinic_room_create'])->get()->getResultArray();
            foreach ($audits as $audit) {
                if ((int) (json_decode($audit['metadata_json'], true)['clinic_id'] ?? 0) === (int) $clinic['id']) {
                    $this->db->table('control_plane_audits')->where('id', $audit['id'])->delete();
                }
            }
            $this->db->table('clinics')->where('id', $clinic['id'])->delete();
        }
        $user = $this->db->table('users')->where('email', $this->dto['admin_email'])->get()->getRowArray();
        if ($user) {
            foreach (['user_roles', 'users_groups'] as $table) {
                $this->db->table($table)->where('user_id', $user['id'])->delete();
            }
            $this->db->table('users')->where('id', $user['id'])->delete();
        }
        parent::tearDown();
    }

    private function counts(): array
    {
        $counts = [];
        foreach ($this->tables as $table) {
            $counts[$table] = $this->db->table($table)->countAllResults();
        }
        return $counts;
    }

    public function testCreationCommitsCompleteOnboardingWithoutTenantContext(): void
    {
        $id = (new OnboardingService())->createClinicWithAdmin($this->dto, (int) $this->operator['id']);
        $this->assertSame(0, $this->db->transDepth);
        $user = $this->db->table('users')->where('email', $this->dto['admin_email'])->get()->getRowArray();
        $this->assertTrue(password_verify($this->dto['admin_password'], $user['password']));
        $this->assertGreaterThan(0, $this->db->table('users_groups')->where('user_id', $user['id'])->countAllResults());
        $admin = (new \App\Services\ClinicAdminLifecycleService())->getClinicAdministrator($id);
        $this->assertTrue($admin['is_healthy']);
        $this->assertSame((int) $user['id'], (int) $admin['user']['id']);
        $this->assertSame(1, $this->db->table('clinic_subscriptions')->where('clinic_id', $id)->countAllResults());
        $this->assertSame(11, $this->db->table('settings')->where('clinic_id', $id)->countAllResults());
        $this->assertSame(1, $this->db->table('plan_audits')->where('clinic_id', $id)->countAllResults());
        $this->assertTrue((bool) session()->get('global_mode'));
        $this->assertNull(session()->get('active_clinic_id'));
    }

    public function testNewClinicAdministratorCreatesRoomAndFirstBooking(): void
    {
        $db = $this->db;
        $id = (new OnboardingService())->createClinicWithAdmin($this->dto, (int)$this->operator['id']);
        $actor = (int)$db->table('users')->where('email', $this->dto['admin_email'])->get()->getRow('id');
        $member = $db->table('clinic_users')->where(['clinic_id'=>$id, 'user_id'=>$actor])->get()->getRowArray();
        $this->assertSame('active', $member['status']);
        $this->assertNull(session('active_clinic_id'));
        // Start a separate clinic visit as the actual new administrator. No extra grants.
        session()->destroy();
        session()->set(['user_id'=>$actor, 'identity'=>$this->dto['admin_email'], 'global_mode'=>false,
            'active_clinic_id'=>$id, 'active_clinic_membership_id'=>(int)$member['id'],
            'active_clinic_role_id'=>(int)$member['role_id'], 'is_impersonating'=>false]);
        \Config\Services::resetSingle('settings');
        $doctor = null;
        try {
            $rooms = new \App\Services\ClinicRoomLifecycleService($db);
            $rooms->save($id, $actor, 'create', null, 'Room 1', true);
            $room = (int)$rooms->context($id)['rooms'][0]['id'];
            $email = 'doctor-'.$this->dto['admin_email'];
            $this->assertTrue($db->table('users')->insert(['username'=>$email, 'email'=>$email, 'active'=>1,
                'password'=>password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'created_on'=>time(),
                'ip_address'=>'127.0.0.1', 'first_name'=>'Layla', 'last_name'=>'Sample']));
            $doctor = (int)$db->insertID();
            $role = $db->table('roles')->where(['clinic_id'=>null,'slug'=>'doctor'])->get()->getRow('id');
            $this->assertTrue($db->table('clinic_users')->insert(['clinic_id'=>$id,'user_id'=>$doctor,'role_id'=>$role,'status'=>'active']));
            $this->assertTrue($db->table('patients')->insert(['clinic_id'=>$id,'patient_id'=>'DEMO-'.$id,
                'first_name'=>'Noor','last_name'=>'Sample','gender'=>'other','status'=>'active','created_by'=>$actor]));
            $patient = (int)$db->insertID();
            $settings = new \App\Services\ClinicSchedulingSettings($db);
            $hours = $settings->hours($id);
            $day = (new \DateTimeImmutable($settings->today($id)))->modify('next '.$hours['days'][0])->format('Y-m-d');
            $input = ['patient_id'=>$patient,'provider_user_id'=>$doctor,'room_id'=>$room,
                'appointment_date'=>$day,'appointment_time'=>$hours['start'],'duration'=>(int)$settings->get($id,'appointment_duration'),
                'appointment_type'=>'consultation','status'=>'scheduled'];
            $booking = new \App\Services\AppointmentSchedulingService();
            $saved = $booking->createForClinic($id, $input, $actor);
            $this->assertTrue($saved['success'], $saved['code'] ?? 'Booking denied');
            $this->assertFalse($booking->createForClinic($id, $input, $actor)['success']);
            $rows = $db->table('appointments')->where('clinic_id', $id)->get()->getResultArray();
            $this->assertCount(1, $rows);
            $this->assertSame([$actor,$patient,$room,$doctor], array_map('intval', [
                $rows[0]['created_by'],$rows[0]['patient_id'],$rows[0]['room_id'],$rows[0]['provider_user_id'],
            ]));
            $this->assertSame($day, $rows[0]['appointment_date']);
        } finally {
            foreach (['appointment_status_history','activity_logs','appointments','patients','clinic_rooms'] as $table) {
                if ($db->tableExists($table)) $db->table($table)->where('clinic_id',$id)->delete();
            }
            if ($doctor) {
                $db->table('clinic_users')->where(['clinic_id'=>$id,'user_id'=>$doctor])->delete();
                $db->table('users')->where('id',$doctor)->delete();
            }
            session()->destroy();
            \Config\Services::resetSingle('settings');
        }
    }

    public function testClinicDefaultsKeepPlatformTypesAndRejectAmbiguousCurrency(): void
    {
        $service = new OnboardingService();
        $model = $this->createMock(SettingsModel::class);
        $invalid = [['default_currency'=>null], ['default_currency'=>['USD']], ['default_appointment_duration'=>false],
            ['default_timezone'=>'Unknown/Place'], ['default_working_hours_end'=>'08:00'],
            ['default_appointment_duration'=>'1.5'], ['default_working_days'=>'monday'], ['default_working_days'=>[['monday']]]];
        $model->expects(self::exactly(count($invalid) + 1))->method('globalValues')->willReturnOnConsecutiveCalls(...array_merge($invalid, [
            ['default_currency' => 'USD', 'default_appointment_duration' => 45.0, 'default_working_days' => ['sunday','sunday'], 'default_working_hours_start'=>'9:00']
        ]));
        (new \ReflectionProperty($service, 'settingsModel'))->setValue($service, $model);
        $before = $this->counts();
        foreach ($invalid as $_) {
            try {
                $service->createClinicWithAdmin($this->dto, (int) $this->operator['id']);
                self::fail('Conflicting currency settings must prevent creation.');
            } catch (\RuntimeException $e) {
                self::assertStringStartsWith('DEFAULTS_INVALID:', $e->getMessage());
            }
            self::assertSame($before, $this->counts());
        }
        $id = $service->createClinicWithAdmin($this->dto, (int) $this->operator['id']);
        $settings = array_column($this->db->table('settings')->where('clinic_id', $id)->get()->getResultArray(), null, 'setting_key');
        foreach (['currency' => ['string', 'USD'], 'appointment_duration' => ['number', '45'],
            'working_days' => ['json', '["sunday"]'], 'working_hours_start' => ['string', '09:00'],
            'clinic_name' => ['string', $this->dto['clinic_name']]] as $key => $expected) {
            self::assertSame($expected, [$settings[$key]['setting_type'], $settings[$key]['setting_value']]);
        }
    }

    public function testRequiredModelFailuresRollBackAllWrites(): void
    {
        foreach (['userRoleModel' => UserRoleModel::class, 'auditModel' => PlanAuditModel::class,
            'controlPlaneAuditService' => \App\Services\ControlPlaneAuditService::class] as $property => $class) {
            $before = $this->counts();
            $service = new OnboardingService();
            $mock = $this->createMock($class);
            $method = match ($property) {
                'userRoleModel' => 'assignRole', 'controlPlaneAuditService' => 'logEvent', default => 'insert',
            };
            $mock->method($method)->willReturn(false);
            (new \ReflectionProperty($service, $property))->setValue($service, $mock);
            try {
                $service->createClinicWithAdmin($this->dto, (int) $this->operator['id']);
                $this->fail('A required write failure must reject onboarding.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('FAILED:', $e->getMessage());
            }
            $this->assertSame(0, $this->db->transDepth);
            $this->assertSame($before, $this->counts());
        }
    }

    public function testFailedDatabaseStatementCannotCommitEarlierWrites(): void
    {
        $before = $this->counts();
        $service = new OnboardingService();
        $mock = $this->createMock(SettingsModel::class);
        $mock->method('globalValues')->willReturnCallback(function (array $keys) {
            $property = new \ReflectionProperty($this->db, 'DBDebug');
            $debug = $property->getValue($this->db);
            $property->setValue($this->db, false);
            try {
                $this->db->query('SELECT * FROM onboarding_nonexistent_test_table');
            } finally {
                $property->setValue($this->db, $debug);
            }
            return [];
        });
        (new \ReflectionProperty($service, 'settingsModel'))->setValue($service, $mock);
        try {
            $service->createClinicWithAdmin($this->dto, (int) $this->operator['id']);
            $this->fail('A failed statement must prevent commit.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('TRANSACTION_FAILED:', $e->getMessage());
        }
        $this->db->resetTransStatus();
        $this->assertSame($before, $this->counts());
    }

    public function testNestedCallRejectsWithoutCommittingCallerWork(): void
    {
        $this->db->transBegin();
        try {
            (new OnboardingService())->createClinicWithAdmin($this->dto, (int) $this->operator['id']);
            $this->fail('Nested onboarding is forbidden.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('TRANSACTION_FAILED:', $e->getMessage());
        }
        $this->assertSame(1, $this->db->transDepth);
        $this->db->transRollback();
    }

    public function testRetiredPlanCannotBeAssignedAfterAdministratorReview(): void
    {
        if (!function_exists('verifyProviderCopy') || getenv('PERF_WORKLOAD') !== 'administrator') {
            $this->markTestSkipped('Two connections require the guarded administrator fixture.');
        }
        verifyProviderCopy();
        $other = Database::connect('tests', false);
        $this->assertSame([], \Scripts\TestDatabasePreflight::validateLiveConnection($other));
        try {
            $this->assertTrue($other->table('plans')->insert([
                'name' => 'Retirement ' . bin2hex(random_bytes(6)), 'status' => 'active',
                'limits_json' => '{}', 'features_json' => '{}',
            ]));
            $plan = (int) $other->insertID();
            $before = $this->counts();
            $service = new OnboardingService();
            $roles = $this->getMockBuilder(\App\Models\RoleModel::class)->onlyMethods(['getBySlug'])->getMock();
            $roles->method('getBySlug')->willReturnCallback(function ($slug) use ($other, $plan) {
                // The operator retired the plan after account validation, before the assignment lock.
                $this->assertTrue($other->table('plans')->where('id', $plan)->update(['status'=>'inactive']));
                return (new \App\Models\RoleModel())->getBySlug($slug);
            });
            (new \ReflectionProperty($service, 'roleModel'))->setValue($service, $roles);
            try {
                $service->createClinicWithAdmin(['plan_id'=>$plan] + $this->dto, (int) $this->operator['id']);
                $this->fail('A retired plan must not be assigned.');
            } catch (\RuntimeException $error) {
                $this->assertStringStartsWith('INVALID_PLAN:', $error->getMessage());
            }
            $this->assertSame(0, $this->db->transDepth);
            $this->assertSame($before, $this->counts());

            $plans = $other->table('plans');
            $this->assertTrue($plans->where('id', $plan)->update(['status'=>'active', 'limits_json'=>'{"users_max":12}']));
            $reviewed = \App\Services\PlatformPlanEditor::revision($plans->where('id', $plan)->get()->getRowArray());
            $this->assertTrue($plans->where('id', $plan)->update(['limits_json'=>'{"users_max":3}']));
            try {
                (new OnboardingService())->createClinicWithAdmin(
                    ['plan_id'=>$plan, 'reviewed_plan'=>$reviewed] + $this->dto, (int) $this->operator['id']
                );
                $this->fail('An active plan changed after review must be reviewed again.');
            } catch (\RuntimeException $error) {
                $this->assertStringStartsWith('PLAN_CHANGED:', $error->getMessage());
            }
            $this->assertSame(0, $this->db->transDepth);
            $this->assertSame($before, $this->counts());
        } finally {
            $other->close();
        }
    }

    public function testEmailCheckUsesAuthorizedControlPlaneRoute(): void
    {
        $result = $this->withSession($this->sessionData)->withHeaders(['Accept' => 'application/json'])
            ->get('/controlplane/onboarding/check-email?email=' . urlencode($this->operator['email']));
        $result->assertStatus(200);
        $result->assertJSONFragment(['exists' => true, 'user_id' => (int) $this->operator['id'], 'issue'=>'SUPERADMIN_FORBIDDEN']);
        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();
        $this->withSession($this->sessionData)->withHeaders([
            'Cookie'=>$config->cookieName . '=' . $hash, $config->headerName=>$hash, 'Accept'=>'application/json',
        ])->post('/controlplane/onboarding/check-email', ['email'=>$this->dto['admin_email']])
            ->assertJSONFragment(['exists'=>false]);
        $invalid = $this->withSession($this->sessionData)->withHeaders(['Accept' => 'application/json'])
            ->get('/controlplane/onboarding/check-email?email=sam%40clinic');
        $invalid->assertStatus(422);
        self::assertSame('invalid_email', json_decode((string) $invalid->getJSON(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
    }

    public function testUnauthenticatedEmailCheckDoesNotDiscloseUsers(): void
    {
        session()->remove(['identity', 'user_id', 'logged_in', 'global_mode']);
        $_SESSION = [];
        $this->withSession([])->withHeaders(['Accept' => 'application/json'])
            ->get('/controlplane/onboarding/check-email?email=' . urlencode($this->operator['email']))->assertStatus(401);
    }

    public function testExistingUserIsReusedWithoutPasswordOrProfileChanges(): void
    {
        $userModel = new \App\Models\UserModel();
        $id = $userModel->insert(['email' => $this->dto['admin_email'], 'username' => 'reuse_' . bin2hex(random_bytes(6)),
            'first_name' => 'Original', 'last_name' => 'Profile', 'password' => 'Original-password-123', 'active' => 1]);
        $this->assertNotFalse($id);
        $before = $userModel->find($id);
        $originalCounts = $this->counts();
        foreach (['new', (string) ((int) $id + 1), []] as $stale) {
            try {
                (new OnboardingService())->createClinicWithAdmin(['reviewed_admin'=>$stale] + $this->dto, (int) $this->operator['id']);
                $this->fail('A different account cannot be linked without a new review');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('ACCOUNT_CHANGED:', $error->getMessage());
            }
            $this->assertSame($originalCounts, $this->counts());
        }
        $reviewed = ['admin_password'=>null,'reviewed_admin'=>(string) $id] + $this->dto;
        (new OnboardingService())->createClinicWithAdmin($reviewed, (int) $this->operator['id']);
        $this->assertSame($before, $userModel->find($id));
        $this->assertSame(1, $this->db->table('users')->where('email', $this->dto['admin_email'])->countAllResults());
    }

    public function testDisabledUserAndSuperadminTargetsAreRejectedWithoutWrites(): void
    {
        $model = new \App\Models\UserModel();
        $this->assertNotFalse($model->insert(['email' => $this->dto['admin_email'], 'username' => 'disabled_' . bin2hex(random_bytes(5)),
            'first_name' => 'Disabled', 'last_name' => 'User', 'password' => 'Test-password-123', 'active' => 0]));
        foreach ([$this->dto['admin_email'] => 'USER_INACTIVE:', $this->operator['email'] => 'SUPERADMIN_FORBIDDEN:'] as $email => $code) {
            $before = $this->counts();
            $dto = array_replace($this->dto, ['admin_email' => $email]);
            try {
                (new OnboardingService())->createClinicWithAdmin($dto, (int) $this->operator['id']);
                $this->fail('Ineligible administrator must be rejected.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($code, $e->getMessage());
            }
            $this->assertSame($before, $this->counts());
        }
    }

    public function testInvalidEmailIsRejectedServerSideWithoutWrites(): void
    {
        $before = $this->counts();
        try {
            (new OnboardingService())->createClinicWithAdmin(array_replace($this->dto, ['admin_email' => 'invalid']), (int) $this->operator['id']);
            $this->fail('Invalid email must be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('VALIDATION_FAILED:', $e->getMessage());
        }
        $this->assertSame($before, $this->counts());
    }

    public function testAuthenticatedNonSuperadminCannotUseGlobalEmailCheck(): void
    {
        $model = new \App\Models\UserModel();
        $id = $model->insert(['email' => $this->dto['admin_email'], 'username' => 'tenant_' . bin2hex(random_bytes(6)),
            'first_name' => 'Tenant', 'last_name' => 'User', 'password' => 'Test-password-123', 'active' => 1]);
        $data = array_replace($this->sessionData, ['identity' => $this->dto['admin_email'], 'email' => $this->dto['admin_email'], 'user_id' => $id]);
        $_SESSION = $data;
        session()->set($data);
        try {
            $this->withSession($data)->withHeaders(['Accept' => 'application/json'])
                ->get('/controlplane/onboarding/check-email?email=' . urlencode($this->operator['email']));
            $this->fail('Non-superadmin must be denied by the registered route filter.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertSame(404, $e->getCode());
        }
        $before = $this->counts();
        try {
            (new OnboardingService())->createClinicWithAdmin($this->dto, (int) $id);
            $this->fail('Global mode alone must not authorize onboarding.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ACCESS_DENIED:', $e->getMessage());
        }
        $this->assertSame($before, $this->counts());
    }

    private function rejectedCreate(string $path, array $fields): string
    {
        $config = config('Security');
        $hash = csrf_hash();
        $post = $fields + $this->dto + [
            'reviewed_admin'=>'previous-account',
            'plan_versions'=>json_encode([$this->dto['plan_id']=>'previous-version'], JSON_THROW_ON_ERROR),
            $config->tokenName=>$hash,
        ];
        $reply = $this->withSession()->withHeaders([
            'Cookie'=>$config->cookieName . '=' . $hash, $config->headerName=>$hash,
            'Referer'=>base_url('controlplane/clinics'),
        ])->post($path, $post);
        $reply->assertStatus(302);
        $query = (string) parse_url($reply->getRedirectUrl(), PHP_URL_QUERY);
        $this->assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', $query);
        $reply->assertRedirectTo(base_url(ltrim(self::CREATE, '/') . '?' . $query));
        foreach (['_ci_old_input', 'errors', 'error', 'success'] as $key) {
            $reply->assertSessionMissing($key);
        }
        $stored = serialize(session()->getTempdata());
        foreach ([$post['admin_password'], 'reviewed_admin', 'previous-account', 'plan_versions', 'previous-version',
            $config->tokenName, $hash] as $private) {
            $this->assertStringNotContainsString($private, $stored);
        }
        return self::CREATE . '?' . $query;
    }

    private function onboardingPage(string $path): \DOMXPath
    {
        $page = $this->withSession()->withHeaders([])->get($path);
        $page->assertStatus(200);
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $page->response()->getBody());
        $dom = new \DOMXPath($doc);
        $this->assertSame(base_url(ltrim(self::CREATE, '/')), $dom->evaluate('string(//form[@id="platform-onboarding"]/@action)'));
        $this->assertSame(1, $dom->query('//input[@name="admin_password" and @type="password" and not(@value)]')->length);
        $this->assertSame(1, $dom->query('//input[@name="reviewed_admin" and @disabled and not(@value)]')->length);
        return $dom;
    }

    public function testAmbiguousPlatformCurrencyRestoresFormWithoutCreatingClinic(): void
    {
        $versions = $this->onboardingPage(self::CREATE)->evaluate('string(//input[@name="plan_versions"]/@value)');
        $ids = [];
        try {
            foreach (['USD', 'ILS'] as $currency) {
                $this->db->table('settings')->insert(['clinic_id'=>null, 'setting_key'=>'default_currency',
                    'setting_value'=>$currency, 'setting_type'=>'string']);
                $ids[] = $this->db->insertID();
            }
            $retry = $this->rejectedCreate(self::CREATE, ['reviewed_admin'=>'new', 'plan_versions'=>$versions]);
            $form = $this->onboardingPage($retry);
            self::assertSame(lang('UI.onboardingInvalidDefaults'), $form->evaluate('string(//*[@role="alert" and @autofocus]/p)'));
            self::assertSame($this->dto['clinic_name'], $form->evaluate('string(//input[@name="clinic_name"]/@value)'));
            self::assertSame(0, $this->db->table('clinics')->where('name', $this->dto['clinic_name'])->countAllResults());
            self::assertSame(0, $this->db->table('users')->where('email', $this->dto['admin_email'])->countAllResults());
        } finally {
            if ($ids) $this->db->table('settings')->where('clinic_id', null)->whereIn('id', $ids)->delete();
        }
    }

    public function testAuthorizedCreatePostCommitsAndRedirects(): void
    {
        $retry = $this->rejectedCreate(self::ALIAS, ['reviewed_admin'=>'new']);
        $form = $this->onboardingPage($retry);
        $this->assertSame(lang('Studio.planChanged'), $form->evaluate('string(//*[@role="alert" and @autofocus]/p)'));
        $this->assertSame(0, $form->query('//select[@name="plan_id"]/option[@selected]')->length);
        $versions = $form->evaluate('string(//input[@name="plan_versions"]/@value)');
        $plan = $this->db->table('plans')->where('id', $this->dto['plan_id'])->get()->getRowArray();
        $this->assertSame(\App\Services\PlatformPlanEditor::revision($plan),
            json_decode($versions, true, flags: JSON_THROW_ON_ERROR)[$this->dto['plan_id']]);
        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();
        $result = $this->withSession()->withHeaders([
            'Cookie' => $config->cookieName . '=' . $hash, 'X-CSRF-TOKEN' => $hash,
        ])->post(self::CREATE, $this->dto + ['reviewed_admin'=>'new', 'plan_versions' => $versions, $config->tokenName => $hash]);
        $clinic = $this->db->table('clinics')->where('name', $this->dto['clinic_name'])->get()->getRowArray();
        $this->assertNotEmpty($clinic);
        $query = (string) parse_url($result->getRedirectUrl(), PHP_URL_QUERY);
        $this->assertMatchesRegularExpression('/^result=[a-f0-9]{32}$/D', $query);
        $target = 'controlplane/clinics/' . $clinic['id'] . '?' . $query;
        $result->assertRedirectTo(base_url($target));
        $result->assertSessionMissing('success');
        $detail = $this->withSession()->withHeaders([])->get('/' . $target);
        $detail->assertStatus(200);
        $detail->assertSee(lang('UI.onboardingCreated'));
        $this->assertTrue((new \App\Services\ClinicAdminLifecycleService())->getClinicAdministrator((int) $clinic['id'])['is_healthy']);
    }

    public function testNewClinicChoicesAreLocalAndPersisted(): void
    {
        $choices = ['default_currency'=>'JOD', 'default_timezone'=>'Asia/Amman'];
        $settings = (new SettingsModel())->withoutTenantScope();
        $before = $settings->globalValues(array_keys($choices));
        $id = (new OnboardingService())->createClinicWithAdmin($this->dto + ['clinic_defaults'=>$choices], (int)$this->operator['id']);
        $rows = $this->db->table('settings')->where('clinic_id', $id)->whereIn('setting_key', ['currency','timezone'])
            ->get()->getResultArray();
        self::assertCount(2, $rows);
        self::assertEquals(['currency'=>'JOD', 'timezone'=>'Asia/Amman'], array_column($rows, 'setting_value', 'setting_key'));
        self::assertSame($before, $settings->globalValues(array_keys($choices)));
    }

    public function testEmailCheckDatabaseFailureReturnsSanitizedJson(): void
    {
        $controller = new \App\Controllers\ControlPlane\Onboarding();
        $request = \Config\Services::incomingrequest(null, false);
        $request->setGlobal('get', ['email' => $this->dto['admin_email']]);
        $controller->initController($request, \Config\Services::response(null, false), service('logger'));
        $mock = $this->getMockBuilder(\App\Models\UserModel::class)->onlyMethods(['first'])->getMock();
        $mock->method('first')->willThrowException(new \RuntimeException('secret database diagnostic'));
        (new \ReflectionProperty($controller, 'userModel'))->setValue($controller, $mock);
        $response = $controller->checkEmail();
        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringNotContainsString('secret', $response->getBody());
        $this->assertSame('email_check_unavailable', json_decode($response->getBody(), true)['error']['code']);
    }

    public function testLocalizedFailureAndRenderedOnboardingJavaScript(): void
    {
        session()->set('cp_ui_locale', 'en');
        $first = ['clinic_name'=>'A & B عيادة', 'admin_name'=>'First Operator',
            'admin_email'=>'first-tab@example.test', 'admin_password'=>'X7-rej'];
        $validation = $this->rejectedCreate(self::ALIAS, $first);
        $operation = $this->rejectedCreate(self::CREATE, ['plan_id'=>0]);
        $this->assertNotSame($validation, $operation);

        session()->setFlashdata('_ci_old_input', ['post'=>['clinic_name'=>'Unrelated draft']]);
        session()->setFlashdata('error', 'Unrelated failure');
        $blank = $this->onboardingPage(self::ALIAS);
        $this->assertSame('', $blank->evaluate('string(//input[@name="clinic_name"]/@value)'));
        $this->assertSame(0, $blank->query('//form[@data-recovered] | //main//*[@role="alert"]')->length);

        // Resolve both submissions in reverse order, then follow each form's own language link.
        $attempts = ['operation'=>$operation, 'validation'=>$validation];
        foreach (['en', 'ar'] as $locale) {
            foreach ($attempts as $type=>$path) {
                $dom = $this->onboardingPage($path);
                parse_str(parse_url($path, PHP_URL_QUERY), $consumed);
                $this->assertStringNotContainsString($consumed['retry'], implode(' ', session()->getTempKeys()));
                $this->assertSame($locale, $dom->evaluate('string(/html/@lang)'));
                $this->assertSame($locale === 'ar' ? 'rtl' : 'ltr', $dom->evaluate('string(/html/@dir)'));
                $this->assertSame(1, $dom->query('//form[@data-unsaved-form and @data-recovered]')->length);
                $this->assertSame(1, $dom->query('//main//*[@role="alert" and @autofocus and @tabindex="-1"]')->length);
                $expected = $type === 'validation' ? $first : $this->dto;
                foreach (['clinic_name', 'admin_name', 'admin_email'] as $field) {
                    $this->assertSame($expected[$field], $dom->evaluate("string(//input[@name='$field']/@value)"));
                }
                $html = $dom->document->saveHTML();
                $this->assertStringNotContainsString($first['admin_password'], $html);
                $this->assertStringNotContainsString($this->dto['admin_password'], $html);
                $this->assertSame(base_url('controlplane/onboarding/check-email'), $dom->evaluate('string(//script[@data-endpoint]/@data-endpoint)'));
                $selected = $dom->evaluate('string(//select[@name="plan_id"]/option[@selected]/@value)');
                if ($type === 'operation') {
                    $this->assertSame('', $selected);
                    $this->assertSame(lang('UI.onboardingInvalidPlan', [], $locale), $dom->evaluate('string(//*[@role="alert"]/p)'));
                } else {
                    $this->assertSame((string) $this->dto['plan_id'], $selected);
                    $this->assertSame(lang('CredentialForm.minLength', ['field'=>lang('UserRole.password', [], $locale), 'param'=>'8'], $locale),
                        $dom->evaluate('string(//*[@role="alert"]//a[@href="#admin_password"])'));
                }
                $link = $dom->evaluate('string(//a[@data-retry-language]/@href)');
                $this->assertSame(self::CREATE, parse_url($link, PHP_URL_PATH));
                parse_str(parse_url($link, PHP_URL_QUERY), $query);
                $this->assertSame($locale === 'en' ? 'ar' : 'en', $query['lang']);
                $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $query['retry']);
                $this->assertStringNotContainsString($query['retry'], $path);
                $attempts[$type] = self::CREATE . '?' . parse_url($link, PHP_URL_QUERY);
            }
        }
        foreach (['studio-email-check','studio-platform-onboarding'] as $asset) {
            $this->assertStringContainsString('/assets/js/' . $asset . '.js', $html);
            $output = [];
            exec('node --check ' . escapeshellarg(ROOTPATH . 'public/assets/js/' . $asset . '.js') . ' 2>&1', $output, $status);
            $this->assertSame(0, $status, implode("\n", $output));
        }
        service('language')->setLocale('en');
    }
}
