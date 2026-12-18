<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Models\ClinicUserModel;
use App\Models\ControlPlaneAuditModel;
use App\Models\IonAuthModel;
use App\Services\ClinicAdminLifecycleService;
use App\Services\ClinicMembershipService;
use App\Services\ControlPlaneAuditService;
use App\Services\PermissionService;
use CodeIgniter\Database\MySQLi\Connection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/** Reviewer-owned exploit and real transaction regressions. Fixtures commit only in the disposable DB. */
final class P0MembershipMutationReviewTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected $db;
    private string $prefix;
    private int $actor;
    private int $target;
    private int $clinicA;
    private int $clinicB;
    private int $actorRole;
    private int $staffRole;
    private int $plan;
    private array $users = [];
    private ?int $operator = null;
    private ?int $waitingOperator = null;

    protected function setUp(): void
    {
        parent::setUp();
        ApiRuntimeContext::clear();
        $this->db = Database::connect();
        $this->assertSame(0, $this->db->transDepth);
        $this->prefix = 'membership-review-' . bin2hex(random_bytes(6));
        $this->actor = $this->user('actor');
        $this->target = $this->user('target');
        $this->clinicA = $this->clinic('a');
        $this->clinicB = $this->clinic('b');
        $this->actorRole = $this->customRole('manager', $this->clinicA);
        $this->staffRole = $this->customRole('staff', null);
        foreach (['create', 'edit', 'delete'] as $action) {
            $permission = $this->db->table('permissions')->where('module', 'users')->where('action', $action)->get()->getRowArray();
            $this->assertNotEmpty($permission, 'Canonical disposable permission missing: users:' . $action);
            $this->db->table('role_permissions')->insert(['role_id' => $this->actorRole, 'permission_id' => $permission['id']]);
        }
        $this->member($this->clinicA, $this->actor, $this->actorRole);
        $this->member($this->clinicA, $this->target, $this->staffRole);
        $this->member($this->clinicB, $this->target, $this->staffRole);
        $this->db->table('plans')->insert(['name' => $this->prefix, 'status' => 'active', 'limits_json' => '{"users_max":100}', 'features_json' => '{}']);
        $this->plan = (int) $this->db->insertID();
        foreach ([$this->clinicA, $this->clinicB] as $clinic) {
            $this->db->table('clinic_subscriptions')->insert(['clinic_id' => $clinic, 'plan_id' => $this->plan,
                'status' => 'active', 'start_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'end_at' => null]);
        }
        $this->login();
    }

    protected function tearDown(): void
    {
        ApiRuntimeContext::clear();
        while ($this->db && $this->db->transDepth > 0) {
            $this->db->transRollback();
        }
        $this->db->resetTransStatus();
        if (isset($this->clinicA, $this->clinicB)) {
            foreach (['clinical_procedures', 'appointments', 'patients', 'clinic_provider_profiles', 'settings', 'plan_audits', 'clinic_subscriptions', 'clinic_users'] as $table) {
                $this->db->table($table)->whereIn('clinic_id', [$this->clinicA, $this->clinicB])->delete();
            }
        }
        if (isset($this->actor)) {
            $this->db->table('control_plane_audits')->whereIn('actor_user_id', array_filter([$this->actor, $this->operator, $this->waitingOperator]))->delete();
        }
        if (isset($this->prefix)) {
            $ownedUsers = $this->db->table('users')->select('id')->like('email', $this->prefix . '-', 'after')->get()->getResultArray();
            $userIds = array_map(static fn(array $row): int => (int) $row['id'], $ownedUsers);
            $userIds = array_unique(array_merge($userIds, $this->users));
            if ($userIds) {
                foreach (['api_tokens', 'user_roles', 'users_groups', 'user_permissions'] as $table) {
                    $this->db->table($table)->whereIn('user_id', $userIds)->delete();
                }
                $roles = $this->db->table('roles')->select('id')->whereIn('created_by', $userIds)->get()->getResultArray();
                $roleIds = array_column($roles, 'id');
                if ($roleIds) {
                    $this->db->table('role_permissions')->whereIn('role_id', $roleIds)->delete();
                    $this->db->table('roles')->whereIn('id', $roleIds)->delete();
                }
                $this->db->table('users')->whereIn('id', $userIds)->delete();
            }
        }
        if (isset($this->clinicA, $this->clinicB)) {
            $this->db->table('clinics')->whereIn('id', [$this->clinicA, $this->clinicB])->delete();
        }
        if (isset($this->plan)) {
            $this->db->table('plans')->where('id', $this->plan)->delete();
        }
        session()->remove(['identity', 'email', 'user_id', 'last_check', 'active_clinic_id', 'active_clinic_role_id',
            'active_clinic_membership_id', 'cp_ui_locale', 'ui_locale', 'global_mode', 'is_impersonating', 'impersonated_clinic_id']);
        parent::tearDown();
    }

    public function testNewIdentityMembershipGroupAndAuditCommitTogetherWithCompatiblePassword(): void
    {
        $result = $this->service()->createMemberWithIdentity($this->clinicA, $this->newIdentity(), $this->staffRole, $this->actor);
        $this->assertTrue($result['success'], json_encode($result));
        $created = $this->createdIdentity();
        $this->assertNotEmpty($created);
        $this->assertTrue((new IonAuthModel())->verifyPassword('Synthetic-password-42', $created['password'], $created['email']));
        $this->assertSame(1, $this->db->table('users_groups ug')->join('groups g', 'g.id = ug.group_id')->where('ug.user_id', $created['id'])->where('g.name', 'members')->countAllResults());
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicA, (int) $created['id'])['role_id']);
        $this->assertSame(1, $this->auditCount());
        $this->assertSame(0, $this->db->transDepth);
    }

    public function testExistingCrossClinicIdentityAndEveryGrantRemainUnchanged(): void
    {
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->target)->delete();
        $this->db->table('user_roles')->insert(['user_id' => $this->target, 'role_id' => $this->staffRole, 'assigned_by' => $this->actor, 'is_active' => 1]);
        $group = $this->db->table('groups')->where('name', 'members')->get()->getRowArray();
        $this->db->table('users_groups')->insert(['user_id' => $this->target, 'group_id' => $group['id']]);
        $beforeGroups = $this->db->table('users_groups')->where('user_id', $this->target)->get()->getResultArray();
        $beforeUser = $this->db->table('users')->where('id', $this->target)->get()->getRowArray();
        $beforeMemberships = $this->db->table('clinic_users')->where('user_id', $this->target)->orderBy('id')->get()->getResultArray();
        $beforeGrants = $this->db->table('user_roles')->where('user_id', $this->target)->get()->getResultArray();
        $input = $this->newIdentity();
        $input['email'] = $beforeUser['email'];
        $input['first_name'] = 'Unilateral overwrite';
        $result = $this->service()->createMemberWithIdentity($this->clinicA, $input, $this->actorRole, $this->actor);
        $this->assertFalse($result['success']);
        $this->assertSame('existing_account_restricted', $result['code']);
        $this->assertSame($beforeUser, $this->db->table('users')->where('id', $this->target)->get()->getRowArray());
        $this->assertSame($beforeMemberships, $this->db->table('clinic_users')->where('user_id', $this->target)->orderBy('id')->get()->getResultArray());
        $this->assertSame($beforeGrants, $this->db->table('user_roles')->where('user_id', $this->target)->get()->getResultArray());
        $this->assertSame($beforeGroups, $this->db->table('users_groups')->where('user_id', $this->target)->get()->getResultArray());
        $this->assertSame(0, $this->auditCount());
    }

    public function testRoleDemotionImmediatelyRevokesOnlyThisClinicAndPreservesHistoricalGrant(): void
    {
        $manager = $this->systemRole('practice_manager');
        $this->db->table('user_roles')->insert(['user_id' => $this->target, 'role_id' => $manager, 'assigned_by' => $this->actor, 'is_active' => 1]);
        $grantId = (int) $this->db->insertID();
        $service = $this->service();
        $this->assertTrue($service->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor)['success']);
        $this->assertTrue((new PermissionService())->hasPermission($this->target, 'users', 'edit'));
        $this->assertTrue($service->replaceRole($this->clinicA, $this->target, $this->staffRole, $this->actor)['success']);
        $this->assertFalse((new PermissionService())->hasPermission($this->target, 'users', 'edit'));
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicB, $this->target)['role_id']);
        $this->assertSame(1, $this->db->table('user_roles')->where('id', $grantId)->where('is_active', 1)->countAllResults());
    }

    public function testClinicRemovalPreservesGlobalAccountAndOtherMembershipAndCannotReactivateDisabledIdentity(): void
    {
        $service = $this->service();
        $this->assertTrue($service->removeMembership($this->clinicA, $this->target, $this->actor)['success']);
        $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
        $this->assertSame('active', $this->membership($this->clinicB, $this->target)['status']);
        $this->assertSame(1, (int) $this->db->table('users')->where('id', $this->target)->get()->getRowArray()['active']);
        $this->db->table('users')->where('id', $this->target)->update(['active' => 0]);
        $edit = $this->page('/users/'.$this->target.'/edit');
        self::assertSame(1, $edit->query('//button[@data-management-action and @data-method="POST" and @disabled]')->length);
        $result = $service->updateStatus($this->clinicA, $this->target, 'active', $this->actor);
        $this->assertFalse($result['success']);
        $this->assertSame('global_user_inactive', $result['code']);
        $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
    }

    public function testMissingMismatchedAndWrongClinicActorsCannotMutate(): void
    {
        $before = $this->membership($this->clinicA, $this->target);
        session()->remove(['identity', 'user_id']);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor)['success']);
        $this->login();
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->target)['success']);
        session()->set('active_clinic_id', $this->clinicB);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor)['success']);
        $this->assertSame($before, $this->membership($this->clinicA, $this->target));
        $this->assertSame(0, $this->auditCount());
    }

    public function testStaleApiContextCannotAuthorizeWebMembershipWrites(): void
    {
        ApiRuntimeContext::setUserId($this->actor);
        ApiRuntimeContext::setClinicId($this->clinicA);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor)['success']);
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicA, $this->target)['role_id']);
    }

    public function testNestedTransactionIsRejectedWithoutCommittingOrRollingBackCaller(): void
    {
        $this->db->transBegin();
        $result = $this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor);
        $this->assertFalse($result['success']);
        $this->assertSame('nested_transaction_rejected', $result['code']);
        $this->assertSame(1, $this->db->transDepth);
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicA, $this->target)['role_id']);
    }

    public function testLastEligibleManagerAndDesignatedAdministratorCannotBeDemoted(): void
    {
        $manager = $this->systemRole('practice_manager');
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->target)->update(['role_id' => $manager]);
        $disabled = $this->user('disabled-manager', 0);
        $this->member($this->clinicA, $disabled, $manager);
        $result = $this->service()->replaceRole($this->clinicA, $this->target, $this->staffRole, $this->actor);
        $this->assertFalse($result['success']);
        $this->assertSame('cannot_demote_last_admin', $result['code']);
        $before = $this->membership($this->clinicA, $this->target);
        self::assertFalse($this->service()->removeMembership($this->clinicA, $this->target, $this->actor)['success']);
        self::assertSame($before, $this->membership($this->clinicA, $this->target));
        $this->db->table('users')->where('id', $disabled)->update(['active' => 1]);
        $this->db->table('settings')->insert(['clinic_id' => $this->clinicA, 'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $this->target, 'setting_type' => 'number']);
        $result = $this->service()->replaceRole($this->clinicA, $this->target, $this->staffRole, $this->actor);
        $this->assertFalse($result['success']);
        $this->assertSame('cannot_demote_designated_admin', $result['code']);
        self::assertSame('cannot_deactivate_designated_admin', $this->service()->removeMembership($this->clinicA, $this->target, $this->actor)['code']);
        self::assertSame($before, $this->membership($this->clinicA, $this->target));
        self::assertSame(0, $this->auditCount());
        $this->assertSame($manager, (int) $this->membership($this->clinicA, $this->target)['role_id']);
    }

    public function testGenuinePlatformTargetIsProtected(): void
    {
        $this->db->table('user_roles')->insert(['user_id' => $this->target, 'role_id' => $this->systemRole('super_admin'), 'assigned_by' => $this->actor, 'is_active' => 1]);
        $result = $this->service()->updateStatus($this->clinicA, $this->target, 'inactive', $this->actor);
        $this->assertFalse($result['success']);
        $this->assertSame('cannot_mutate_platform_account', $result['code']);
        $this->assertSame('active', $this->membership($this->clinicA, $this->target)['status']);
    }

    public function testUserQuotaDeniesCreationButAlreadyActiveNoopDoesNotConsumeSeat(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update(['limits_json' => '{"users_max":2}']);
        $result = $this->service()->createMemberWithIdentity($this->clinicA, $this->newIdentity(), $this->staffRole, $this->actor);
        $this->assertFalse($result['success']);
        $this->assertSame('plan_quota_exceeded', $result['code']);
        $this->assertNull($this->createdIdentity());
        $this->assertTrue($this->service()->updateStatus($this->clinicA, $this->target, 'active', $this->actor)['success']);
    }

    public function testAuditFailureRollsBackIdentityGroupMembershipAndAuditInsert(): void
    {
        $audit = new class(new ControlPlaneAuditModel($this->db)) extends ControlPlaneAuditService {
            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                parent::logEvent($eventType, $context, $failClosed);
                throw new \RuntimeException('Synthetic injected failure after audit write.');
            }
        };
        $result = (new ClinicMembershipService(db: $this->db, auditService: $audit))->createMemberWithIdentity($this->clinicA, $this->newIdentity(), $this->staffRole, $this->actor);
        $this->assertFalse($result['success']);
        $this->assertNull($this->createdIdentity());
        $this->assertSame(0, $this->auditCount());
        $this->assertSame(2, $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->countAllResults());
        $this->assertSame(0, $this->db->transDepth);
    }

    #[DataProvider('transactionFailures')]
    public function testTransactionFailuresNeverClaimSuccessOrLeavePartialIdentity(string $method, bool $throws, string $code): void
    {
        $connection = $this->getMockBuilder(Connection::class)->setConstructorArgs([config('Database')->tests])->onlyMethods([$method])->getMock();
        $this->aliasDriverTypes($connection);
        if ($throws) {
            $connection->method($method)->willThrowException(new \RuntimeException('Synthetic begin failure.'));
        } else {
            $connection->method($method)->willReturn(false);
        }
        try {
            $result = (new ClinicMembershipService(db: $connection))->createMemberWithIdentity($this->clinicA, $this->newIdentity(), $this->staffRole, $this->actor);
            $this->assertFalse($result['success']);
            $this->assertSame($code, $result['code']);
            $this->assertSame(0, $connection->transDepth);
            $this->assertNull($this->createdIdentity());
            $this->assertSame(0, $this->auditCount());
        } finally {
            while ($connection->transDepth > 0) {
                $connection->transRollback();
            }
            $connection->close();
        }
    }

    private function aliasDriverTypes(Connection $connection): void
    {
        // CI4.6 resolves its builder/result from the concrete connection class name.
        // Keep real driver behavior for this partial mock; only the transaction result is injected.
        foreach (['Builder', 'Result'] as $driverType) {
            $alias = str_replace('Connection', $driverType, get_class($connection));
            if (!class_exists($alias, false)) {
                $driverClass = $driverType === 'Builder' ? \CodeIgniter\Database\MySQLi\Builder::class : \CodeIgniter\Database\MySQLi\Result::class;
                class_alias($driverClass, $alias);
            }
        }
    }

    public static function designationRaces(): iterable
    {
        foreach (['assign', 'replace', 'restore'] as $operation) {
            if ($operation === 'restore') {
                yield 'restore expiry during seat wait' => [$operation, true, 'seat_wait'];
            }
            yield "$operation admin role disabled" => [$operation, true, 'admin_role'];
            if ($operation === 'replace') {
                yield 'replacement demotion role disabled' => [$operation, true, 'staff_role'];
            }
            yield "$operation commit" => [$operation, true];
            yield "$operation rollback" => [$operation, false];
            foreach (['disabled', 'grant', 'revoke', 'operator_disabled', 'expired', 'inactive', 'expiry_wait'] as $race) {
                yield "$operation $race" => [$operation, true, $race];
                if (in_array($race, ['disabled', 'grant', 'revoke'], true)) {
                    yield "$operation $race rollback" => [$operation, false, $race];
                }
            }
        }
    }

    #[DataProvider('designationRaces')]
    public function testAdministratorContention(string $operation, bool $commit, string $race = 'designation'): void
    {
        if (getenv('PERF_WORKLOAD') !== 'administrator') {
            self::markTestSkipped('Requires administrator/run.py and an owned lock observer');
        }
        verifyProviderCopy();
        $clinic = $this->clinicA;
        $operator = $this->platformOperator();
        session()->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
        session()->set(['global_mode' => true, 'user_id' => $operator, 'identity' => $this->prefix.'-operator@example.test']);
        $second = $this->waitingOperator = $this->user('waiting-operator');
        $this->db->table('user_roles')->insert(['user_id' => $second, 'role_id' => $this->systemRole('super_admin'),
            'assigned_by' => $operator, 'is_active' => 1]);
        $permissions = new PermissionService();
        self::assertTrue($permissions->isSuperAdmin($operator));
        self::assertTrue($permissions->isSuperAdmin($second));
        $candidate = $this->user('first');
        $this->member($clinic, $candidate, $this->staffRole);
        $waiting = $this->target;
        $replace = $operation !== 'assign';
        if ($replace) {
            $this->designateMember($this->target);
            if ($operation === 'restore') {
                $this->prepareRestoreMembership($this->target, 'inactive');
            } else {
                $this->db->table('clinic_users')->where(['clinic_id' => $clinic, 'user_id' => $this->target])
                    ->update(['role_id' => $this->systemRole('practice_manager')]);
                $waiting = $this->user('waiting');
                $this->member($clinic, $waiting, $this->staffRole);
            }
        }
        $assignmentWait = in_array($race, ['grant', 'revoke', 'expiry_wait'], true);
        if (in_array($race, ['grant', 'expired', 'inactive'], true)) {
            $this->db->table('user_roles')->insert(['user_id' => $waiting, 'role_id' => $this->systemRole('super_admin'),
                'assigned_by' => $operator, 'is_active' => (int) ($race === 'expired'),
                'expires_at' => $race === 'expired' ? '2001-01-01 00:00:00' : null]);
        }
        if (in_array($race, ['expiry_wait', 'seat_wait'], true)) {
            $this->db->query('UPDATE user_roles SET expires_at = NOW() + INTERVAL 8 SECOND WHERE user_id = ?', [$second]);
        }
        $reader = Database::connect('tests', false);
        $id = static fn(Connection $db) => (int) $db->query('SELECT CONNECTION_ID() id')->getRow('id');
        $blocker = $id($this->db);
        $observer = $id($reader);
        self::assertNotSame($observer, $blocker);
        $before = $this->adminSnapshot($reader, $operator);
        $quota = new ClinicUserModel($reader);
        $seats = $quota->countActiveByClinic($clinic);
        self::assertSame(['assign' => 3, 'replace' => 4, 'restore' => 2][$operation], $seats);
        $service = new class extends ClinicAdminLifecycleService {
            public function __construct()
            {
                parent::__construct();
                $this->auditService = new class extends ControlPlaneAuditService {
                    public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
                    {
                        return $failClosed && parent::logEvent($eventType, $context, true) && \Fiber::suspend('audited');
                    }
                };
            }
        };
        $first = new \Fiber(fn() => $replace
            ? $service->replaceAdministrator($clinic, $candidate, $operator, 'keep_role', 'first', $this->target)
            : $service->assignAdministrator($clinic, $candidate, $operator, 'first'));
        $roleId = match ($race) {
            'admin_role' => (int) $service->resolveAdminRole()['id'],
            'staff_role' => (int) $service->resolveStaffRole()['id'],
            default => null,
        };
        if ($roleId) {
            self::assertSame(1, (int) $reader->table('roles')->where('id', $roleId)->get()->getRow('is_active'));
        }
        if ($race !== 'designation') {
            $first = new \Fiber(function () use ($race, $waiting, $second, $clinic, $roleId) {
                self::assertTrue($this->db->transBegin());
                match ($race) {
                    'disabled', 'operator_disabled' => $this->db->table('users')
                        ->where('id', $race === 'disabled' ? $waiting : $second)->update(['active' => 0]),
                    'grant', 'revoke' => $this->db->table('user_roles')
                        ->where('user_id', $race === 'grant' ? $waiting : $second)->update(['is_active' => (int) ($race === 'grant')]),
                    'admin_role', 'staff_role' => $this->db->table('roles')->where('id', $roleId)->update(['is_active' => 0]),
                    'seat_wait' => $this->db->query('SELECT id FROM plans WHERE id = ? FOR UPDATE', [$this->plan]),
                    'expiry_wait' => $this->db->query('SELECT id FROM user_roles WHERE user_id = ? FOR UPDATE', [$second]),
                    default => $this->db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic]),
                };
                self::assertTrue(\Fiber::suspend('locked') ? $this->db->transCommit() : $this->db->transRollback());
            });
        }
        $worker = null;
        try {
            self::assertSame($race === 'designation' ? 'audited' : 'locked', $first->start());
            self::assertSame(1, $this->db->transDepth);
            $pending = $this->adminSnapshot($this->db, $operator);
            $worker = proc_open([PHP_BINARY, ROOTPATH.'tests/regression/administrator/waiter.php'],
                [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes, ROOTPATH);
            self::assertIsResource($worker);
            fwrite($pipes[0], json_encode([$operation, $clinic, $waiting, $second, $this->target])."\n");
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 8);
            $waiter = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $waiter);
            self::assertNotContains($waiter, [$observer, $blocker]);
            $traceStart = hrtime(true);
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                $sql = $reader->query('SELECT r.trx_query AS statement_text
                    FROM information_schema.INNODB_LOCK_WAITS w
                    JOIN information_schema.INNODB_TRX r ON r.trx_id = w.requesting_trx_id
                    JOIN information_schema.INNODB_TRX b ON b.trx_id = w.blocking_trx_id
                    WHERE r.trx_mysql_thread_id = ? AND b.trx_mysql_thread_id = ?', [$waiter, $blocker])
                    ->getRow('statement_text');
                if ($sql !== null) {
                    break;
                }
                usleep(150000);
            } while (hrtime(true) < $deadline);
            if ($roleId) {
                self::assertStringStartsWith('SELECT id, slug, is_active FROM roles', (string) $sql);
                self::assertStringContainsString('FOR UPDATE', $sql);
                self::assertSame($before, $pending);
            } elseif ($race === 'seat_wait') {
                self::assertStringStartsWith('SELECT id, limits_json FROM plans', (string) $sql);
            } elseif ($assignmentWait) {
                self::assertStringStartsWith('SELECT ur.id FROM user_roles ur', (string) $sql);
            } elseif (in_array($race, ['disabled', 'operator_disabled'], true)) {
                self::assertStringStartsWith('SELECT id, active, email FROM users', (string) $sql);
            } else {
                self::assertSame("SELECT id FROM clinics WHERE id = $clinic FOR UPDATE", $sql);
            }
            self::assertSame($before, $this->adminSnapshot($reader, $operator));
            if (in_array($race, ['expiry_wait', 'seat_wait'], true)) {
                $valid = $reader->query('SELECT expires_at > NOW() valid FROM user_roles WHERE user_id = ?', [$second])->getRow('valid');
                self::assertSame(1, (int) $valid, 'Operator must still be eligible at the observed lock wait');
                $deadline = hrtime(true) + 9_000_000_000;
                do {
                    usleep(100000);
                    $expired = $reader->query('SELECT expires_at <= NOW() expired FROM user_roles WHERE user_id = ?', [$second])->getRow('expired');
                } while (!$expired && hrtime(true) < $deadline);
                self::assertTrue((bool) $expired);
            }
            $observed = hrtime(true);
            $first->resume($commit);
            $released = hrtime(true);
            $success = $replace ? 'admin_replaced' : 'admin_assigned';
            if ($race === 'designation') {
                $result = $first->getReturn();
                self::assertSame([$commit, $commit ? $success : 'system_error'], [$result['success'], $result['code']]);
            }
            $denial = match ($race) {
                'designation' => ['assign' => 'already_assigned', 'replace' => 'stale_state', 'restore' => 'target_mismatch'][$operation],
                'disabled' => $operation === 'restore' ? 'account_disabled' : 'user_inactive',
                'admin_role', 'staff_role' => 'system_error',
                'grant' => 'superadmin_forbidden',
                'expired', 'inactive' => null,
                default => 'operator_forbidden',
            };
            $blocked = $commit && $denial !== null;
            $code = $blocked ? $denial : ($operation === 'restore' ? 'admin_restored' : $success);
            $actual = json_decode((string) fgets($pipes[1]), true);
            if (getenv('ADMIN_WAIT_TRACE') === '1') {
                $post = $this->adminSnapshot($reader, $operator);
                fwrite(STDERR, json_encode([
                    'server' => $reader->query('SELECT VERSION() AS version')->getRow('version'),
                    'wait' => $race, 'observed_ms' => ($observed - $traceStart) / 1e6,
                    'released_ms' => ($released - $traceStart) / 1e6,
                    'same_worker' => ($actual[0] ?? null) === $waiter,
                    'worker' => is_array($actual) ? array_slice($actual, 1) : null,
                    'expected_code' => $code, 'matches_committed_blocker' => $pending === $post,
                    'members_unchanged' => $before['members'] === $post['members'],
                    'settings_unchanged' => $before['settings'] === $post['settings'],
                    'audit_unchanged' => $before['events'] === $post['events'] && $before['plan_events'] === $post['plan_events'],
                    'grant_active' => $race === 'grant' ? (int) $reader->table('user_roles')
                        ->where(['user_id' => $waiting, 'is_active' => 1])->countAllResults() === 1 : null,
                    'role_disabled' => $roleId ? (int) $reader->table('roles')->where('id', $roleId)->get()->getRow('is_active') === 0 : null,
                ]) . PHP_EOL);
            }
            self::assertSame([$waiter, 1, 0, true, !$blocked, $code], $actual);
            self::assertSame('', stream_get_contents($pipes[1]));
            self::assertSame(0, proc_close($worker));
            self::assertSame(0, $this->db->transDepth);
            $after = $this->adminSnapshot($reader, $operator);
            self::assertSame($after, $this->adminSnapshot($this->db, $operator));
            if ($roleId) {
                self::assertSame(0, (int) $reader->table('roles')->where('id', $roleId)->get()->getRow('is_active'));
            }
            if ($race !== 'designation' && $blocked) {
                self::assertSame($pending, $after);
                return;
            }
            $commit = $blocked;
            self::assertSame($seats + (int) (!$commit && $operation === 'restore'), $quota->countActiveByClinic($clinic));
            if ($commit) {
                self::assertSame($pending, $after);
            }
            $winner = $commit ? $candidate : $waiting;
            $actor = $commit ? $operator : $second;
            $action = $commit && $replace ? 'replace' : $operation;
            $type = ['assign' => 'assigned', 'replace' => 'replaced', 'restore' => 'restored'][$action];
            $event = $this->assertAdminEvent($before, $after, $actor, "clinic_admin_$type",
                "/controlplane/clinics/$clinic/admin/$action", 'POST');
            $manager = $this->systemRole('practice_manager');
            self::assertSame([$clinic, $actor, $winner, $manager], [$event['clinic_id'], $event['actor_user_id'],
                $event[$action === 'replace' ? 'new_user_id' : 'target_user_id'], (int) $event['role_id']]);
            $this->assertAdminMetadata($event, $winner, $commit ? 'first' : 'waiting');
            $roles = [$winner => $manager];
            if ($action === 'replace') {
                self::assertSame([$this->target, $commit ? 'keep_role' : 'demote_to_staff'],
                    [$event['previous_user_id'], $event['previous_admin_action']]);
                if (!$commit) {
                    $roles[$this->target] = (int) $service->resolveStaffRole()['id'];
                }
            }
            if ($action === 'restore') {
                self::assertSame($before['settings'], $after['settings']);
            }
            $this->assertAdministratorRows($before, $after, $winner, $roles, $action === 'restore' ? 'inactive' : 'active');
        } finally {
            if (is_resource($worker)) {
                proc_terminate($worker, 9);
                proc_close($worker);
            }
            if ($first->isSuspended()) {
                $first->resume(false);
            }
            if ($roleId) {
                self::assertTrue($reader->table('roles')->where('id', $roleId)->update(['is_active' => 1]));
            }
            $reader->close();
        }
    }

    public static function administratorFailures(): iterable
    {
        foreach (['assign', 'replace', 'restore'] as $operation) {
            foreach (['begin', 'status', 'commit', 'lost', 'caller', 'foreign', 'audit', 'depth',
                'rollback_false', 'rollback_throw', 'denial_false', 'denial_throw', 'commit_rollback_throw', 'commit_throw', 'unhealthy', 'clinic_missing'] as $fault) {
                yield "$operation $fault" => [$operation, $fault];
            }
            for ($lock = 1; $lock <= ['assign' => 7, 'replace' => 9, 'restore' => 10][$operation]; $lock++) {
                foreach (['false', 'throw'] as $failure) {
                    yield "$operation lock $lock $failure" => [$operation, "lock-$lock-$failure"];
                }
            }
        }
    }

    #[DataProvider('administratorFailures')]
    public function testAdministratorTransactionBoundary(string $operation, string $fault): void
    {
        $operator = $this->platformOperator();
        $denied = str_starts_with($fault, 'denial_');
        $candidate = $this->target;
        if ($operation === 'restore') {
            $this->prepareRestoreMembership($candidate, 'inactive');
            $this->designateMember($candidate);
        } elseif ($operation === 'replace') {
            self::assertTrue((new ClinicAdminLifecycleService())->assignAdministrator($this->clinicA, $candidate, $operator)['success']);
            $candidate = $this->user('replacement');
            $this->member($this->clinicA, $candidate, $this->staffRole);
        } elseif ($denied) {
            $this->designateMember($candidate);
        }
        $before = $this->adminSnapshot($this->db, $operator);
        $methods = ['transBegin', 'transCommit', 'transRollback'];
        $writer = $this->getMockBuilder(Connection::class)->setConstructorArgs([config('Database')->tests])
            ->onlyMethods([...$methods, 'query'])->getMock();
        $queries = $locks = [];
        $failedAt = null;
        $writer->method('query')->willReturnCallback(static function (...$args) use (
            &$queries, &$locks, &$failedAt, $writer, $fault
        ) {
            $queries[] = $args[0];
            if (preg_match('/\bFROM\s+`?(\w+)\b.*\bFOR\s+UPDATE\s*$/is', $args[0], $match)) {
                $locks[] = $match[1];
                $index = count($locks);
                if ($fault === "lock-$index-false" || $fault === "lock-$index-throw") {
                    $failedAt = count($queries);
                    if (str_ends_with($fault, '-throw')) {
                        throw new \RuntimeException('Lock unavailable');
                    }
                    return false;
                }
                if ($fault === 'clinic_missing' && $index === 1) {
                    $failedAt = count($queries);
                    $args[1] = [-1];
                }
            }
            return (new \ReflectionMethod(Connection::class, 'query'))->invokeArgs($writer, $args);
        });
        $this->aliasDriverTypes($writer);
        $calls = [];
        foreach ($methods as $method) {
            $writer->method($method)->willReturnCallback(static function () use ($method, &$calls, $writer, &$fault): bool {
                $calls[] = $method;
                if ($method === 'transCommit' && $fault === 'commit_throw') {
                    throw new \RuntimeException('Commit unavailable');
                }
                if ($method === 'transRollback' && in_array($fault, ['rollback_throw', 'denial_throw', 'commit_rollback_throw'], true)) {
                    throw new \RuntimeException('Rollback unavailable');
                }
                if ($method === 'transRollback' && str_ends_with($fault, '_false')) {
                    return false;
                }
                if (($method === 'transBegin' && $fault === 'begin') || ($method === 'transCommit' && in_array($fault, ['commit', 'commit_rollback_throw'], true))) {
                    return false;
                }
                $result = (new \ReflectionMethod(Connection::class, $method))->invoke($writer);
                if ($method === 'transCommit' && $fault === 'lost' && $result) {
                    throw new \RuntimeException('Lost commit acknowledgement');
                }
                return $result;
            });
        }
        $audit = new class(new ControlPlaneAuditModel($fault === 'foreign' ? $this->db : $writer)) extends ControlPlaneAuditService {
            public \Closure $observe;

            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                $result = parent::logEvent($eventType, $context, $failClosed);
                return ($this->observe)($failClosed) && $result;
            }
        };
        $observations = [];
        $audit->observe = function (bool $strict) use (&$observations, $operator, $writer, $fault): bool {
            $observations[] = [$strict, $writer->transDepth, $this->adminSnapshot($writer, $operator),
                $this->adminSnapshot($this->db, $operator)];
            if ($fault === 'status') {
                $writer->handleTransStatus();
            } elseif ($fault === 'depth') {
                $writer->transBegin();
            }
            return $fault !== 'audit' && !str_starts_with($fault, 'rollback_');
        };
        // Bind every real model created by the service to the instrumented driver for this call only.
        $pool = new \ReflectionProperty(Database::class, 'instances');
        $original = Database::getConnections();
        try {
            $pool->setValue(null, ['tests' => $writer] + $original);
            if (in_array($fault, ['caller', 'unhealthy'], true)) {
                self::assertTrue($writer->transBegin());
                if ($fault === 'unhealthy') {
                    $writer->handleTransStatus();
                    self::assertTrue($writer->transRollback());
                    self::assertFalse($writer->transStatus());
                } else {
                    $this->assertTrue($writer->table('clinic_users')->where('clinic_id', $this->clinicB)->update(['status' => 'inactive']));
                    $callerPending = $this->adminSnapshot($writer, $operator);
                    self::assertNotSame($before, $callerPending);
                }
                $calls = [];
            }
            $service = new class($audit) extends ClinicAdminLifecycleService {
                public function __construct(ControlPlaneAuditService $audit)
                {
                    parent::__construct();
                    $this->auditService = $audit;
                }
            };
            $queries = [];
            $expectedId = $denied ? $operator : $this->target;
            $result = match ($operation) {
                'assign' => $service->assignAdministrator($this->clinicA, $candidate, $operator),
                'replace' => $service->replaceAdministrator($this->clinicA, $candidate, $operator,
                    'demote_to_staff', expectedCurrentAdminUserId: $expectedId),
                'restore' => $service->restoreAdministrator($this->clinicA, $candidate, $operator,
                    expectedDesignatedAdminUserId: $expectedId),
            };
            $uncertain = in_array($fault, ['commit', 'lost', 'commit_throw', 'commit_rollback_throw'], true);
            self::assertFalse($result['success']);
            $code = $denied ? ($operation === 'assign' ? 'already_assigned' : 'stale_state') : 'system_error';
            self::assertSame($uncertain ? 'commit_uncertain' : $code, $result['code']);
            if ($uncertain) {
                $language = service('language');
                $originalLocale = $language->getLocale();
                try {
                    foreach (['en' => 'audit history', 'ar' => 'سجل التدقيق'] as $locale => $recovery) {
                        $language->setLocale($locale);
                        $message = $service->formatLocalizedMessage($result);
                        self::assertStringContainsString($recovery, $message);
                        self::assertStringContainsString("\u{2066}#$this->clinicA\u{2069}", $message);
                    }
                } finally {
                    $language->setLocale($originalLocale);
                }
            }
            self::assertSame(match ($fault) {
                'caller', 'foreign', 'unhealthy' => [],
                'begin' => ['transBegin'],
                'depth' => ['transBegin', 'transBegin', 'transRollback'],
                default => ['transBegin', 'transRollback'],
                'commit', 'commit_throw', 'commit_rollback_throw' => ['transBegin', 'transCommit', 'transRollback'],
                'lost' => ['transBegin', 'transCommit'],
            }, $calls);
            self::assertSame((int) ($fault === 'caller'), $writer->transDepth);
            $refused = in_array($fault, ['caller', 'foreign', 'unhealthy'], true);
            if ($refused) {
                self::assertSame([], $queries);
                self::assertSame($fault !== 'unhealthy', $writer->transStatus());
            }
            $lockFailure = str_starts_with($fault, 'lock-') || $fault === 'clinic_missing';
            if ($lockFailure) {
                $sequence = ['clinics', 'settings', 'users', 'clinic_users',
                    ...($operation === 'replace' ? ['clinic_users'] : []),
                    ...($operation === 'restore' ? ['plans', 'clinic_subscriptions', 'clinic_users'] : []),
                    'roles', ...($operation === 'replace' ? ['roles'] : []),
                    'user_roles', 'user_roles'];
                self::assertSame(array_slice($sequence, 0, $fault === 'clinic_missing' ? 1 : (int) explode('-', $fault)[1]), $locks);
                self::assertSame($failedAt, count($queries));
            }
            self::assertCount((int) (!$denied && !$lockFailure && !$refused && $fault !== 'begin'), $observations);
            if ($observations) {
                [$strict, $depth, $pending, $visible] = $observations[0];
                self::assertTrue($strict);
                self::assertSame(1, $depth);
                self::assertSame($before, $visible);
                $verb = ['assign' => 'Assigned', 'replace' => 'Replaced', 'restore' => 'Restored'][$operation];
                $event = $this->assertAdminEvent($before, $pending, $operator, 'clinic_admin_' . strtolower($verb),
                    "/controlplane/clinics/$this->clinicA/admin/$operation", 'POST');
                $this->assertAdminMetadata($event, $candidate, "$verb by control-plane operator");
                $roles = [$candidate => $this->systemRole('practice_manager')];
                if ($operation === 'replace') {
                    $roles[$this->target] = (int) $service->resolveStaffRole()['id'];
                }
                $this->assertAdministratorRows($before, $pending, $candidate, $roles,
                    $operation === 'restore' ? 'inactive' : 'active');
            }
            $expected = $fault === 'lost' ? $pending : $before;
            self::assertSame($expected, $this->adminSnapshot($this->db, $operator));
            self::assertSame($callerPending ?? $expected, $this->adminSnapshot($writer, $operator));
            if ($denied || str_contains($fault, 'rollback') || in_array($fault, ['commit_rollback_throw', 'depth'], true)) {
                self::assertFalse($writer->transStatus());
                $fault = 'recovered';
                $writer->resetTransStatus();
                self::assertTrue($writer->transBegin());
                self::assertTrue($writer->transCommit());
                self::assertSame(0, $writer->transDepth);
            }
        } finally {
            $pool->setValue(null, $original);
            if ($writer->transDepth > 0) {
                $writer->transRollback();
            }
            $writer->close();
        }
    }

    public static function transactionFailures(): array
    {
        return ['begin false' => ['transBegin', false, 'trans_begin_failed'],
            'begin exception' => ['transBegin', true, 'transaction_error'],
            'failed status' => ['transStatus', false, 'trans_status_failed'],
            'failed commit' => ['transCommit', false, 'trans_commit_failed']];
    }

    public function testExistingIdentityLinkingRequiresGenuineGlobalControlPlaneAndPreservesIdentity(): void
    {
        $invitee = $this->user('existing-account');
        $before = $this->db->table('users')->where('id', $invitee)->get()->getRowArray();
        $denied = $this->service()->addExistingUserMembership($this->clinicA, $invitee, $this->staffRole, $this->actor);
        $this->assertFalse($denied['success']);
        $this->db->table('user_roles')->insert(['user_id' => $this->actor, 'role_id' => $this->systemRole('super_admin'), 'assigned_by' => $this->actor, 'is_active' => 1]);
        session()->set('global_mode', true);
        session()->remove('active_clinic_id');
        $result = $this->service()->addExistingUserMembership($this->clinicA, $invitee, $this->staffRole, $this->actor);
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame($before, $this->db->table('users')->where('id', $invitee)->get()->getRowArray());
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicA, $invitee)['role_id']);
    }

    public function testValidatedWebImpersonationWorksButForgedFlagsDoNotAuthorizeMutation(): void
    {
        session()->set(['is_impersonating' => true, 'impersonated_clinic_id' => $this->clinicA]);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor)['success']);
        $this->db->table('user_roles')->insert(['user_id' => $this->actor, 'role_id' => $this->systemRole('super_admin'), 'assigned_by' => $this->actor, 'is_active' => 1]);
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->actor)->delete();
        $result = $this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor);
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame($this->actorRole, (int) $this->membership($this->clinicA, $this->target)['role_id']);
        session()->set('impersonated_clinic_id', $this->clinicB);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->staffRole, $this->actor)['success']);
    }

    public function testMismatchedAuditConnectionIsRejectedBeforeAnyWrites(): void
    {
        $other = Database::connect('tests', false);
        try {
            $this->expectException(\InvalidArgumentException::class);
            new ClinicMembershipService(db: $this->db, auditService: new ControlPlaneAuditService(new ControlPlaneAuditModel($other)));
        } finally {
            $other->close();
        }
    }

    public function testRuntimeUsesReviewedWorktreeControllerAndFilters(): void
    {
        $repoRoot = dirname(__DIR__, 2);
        $this->assertSame(realpath($repoRoot . '/app'), realpath(APPPATH));
        foreach ([\App\Controllers\Users::class => 'Controllers/Users.php',
            \App\Filters\PermissionFilter::class => 'Filters/PermissionFilter.php',
            PermissionService::class => 'Services/PermissionService.php'] as $class => $path) {
            $this->assertSame(realpath($repoRoot . '/app/' . $path), realpath((new \ReflectionClass($class))->getFileName()));
        }
    }
    public function testSelfRoleIsImmutableAndOtherStaffCanStillBeEdited(): void
    {
        $this->grantSearchPermissions();
        $path = '/users/' . $this->actor;
        $before = $this->membership($this->clinicA, $this->actor);
        $service = $this->service();
        self::assertSame('cannot_deactivate_self', $service->updateStatus($this->clinicA, $this->actor, 'inactive', $this->actor)['code']);
        self::assertSame('cannot_deactivate_self', $service->removeMembership($this->clinicA, $this->actor, $this->actor)['code']);
        self::assertTrue($service->updateStatus($this->clinicA, $this->actor, 'active', $this->actor)['success']);
        $show = $this->withSession(session()->get())->get($path);
        $show->assertStatus(200);
        self::assertStringNotContainsString('id="staff-role-dialog"', $show->response()->getBody());
        $this->withSession(session()->get())->get($path . '/edit')->assertRedirectTo(site_url('profile'));
        $this->postWithCsrf('/profile/update', [
            'first_name'=>'Updated', 'last_name'=>'Fixture', 'email'=>$this->prefix.'-actor@example.test', 'phone'=>'',
        ])->assertRedirectTo(site_url('profile'));
        self::assertSame('Updated', $this->db->table('users')->where('id',$this->actor)->get()->getRow('first_name'));
        $this->postWithCsrf($path . '/inline-update-role', ['role_id'=>$this->actorRole])->assertStatus(200);
        $this->postWithCsrf($path . '/inline-update-role', ['role_id'=>$this->staffRole])->assertStatus(422);
        $this->postWithCsrf($path . '/update', ['role'=>$this->staffRole]);
        self::assertSame($before, $this->membership($this->clinicA, $this->actor));
        $this->postWithCsrf('/users/' . $this->target . '/update', ['role'=>$this->actorRole]);
        self::assertSame($this->actorRole, (int) $this->membership($this->clinicA, $this->target)['role_id']);
        self::assertSame($this->staffRole, (int) $this->membership($this->clinicB, $this->target)['role_id']);
    }

    public function testStaffRoleRequiresReadableClinicScope(): void
    {
        $this->grantSearchPermissions();
        $foreign = $this->customRole('foreign', $this->clinicB);
        $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinicA, 'user_id'=>$this->target])
            ->update(['role_id'=>$foreign]);
        $controller = new \App\Controllers\Users();
        $lookup = new \ReflectionMethod($controller, 'membershipRole');
        foreach ([null, ['role_id'=>null], ['role_id'=>$foreign]] as $membership) {
            self::assertNull($lookup->invoke($controller, $membership, $this->clinicA));
        }
        self::assertSame([], $controller->getUserRoles($this->target));
        foreach (['', '/edit'] as $suffix) {
            $page = $this->withSession(session()->get())->get('/users/' . $this->target . $suffix);
            $page->assertStatus(200);
            $html = $page->response()->getBody();
            self::assertStringNotContainsString($this->prefix . '-foreign', $html);
            self::assertDoesNotMatchRegularExpression('/<option[^>]+value="\d+"[^>]*selected/', $html);
        }
        self::assertSame($foreign, (int) $this->membership($this->clinicA, $this->target)['role_id']);
    }

    public function testIdentityMutationAliasesDenyForSelfAndColleagueWhileRoleRouteStillWorks(): void
    {
        foreach ([$this->actor, $this->target] as $id) {
            $before = $this->db->table('users')->where('id', $id)->get()->getRowArray();
            $this->postWithCsrf('/users/' . $id . '/update', ['first_name' => 'Overwrite', 'password' => 'Unverified-change-42', 'role' => $this->staffRole])->assertStatus(302);
            $this->assertSame($before, $this->db->table('users')->where('id', $id)->get()->getRowArray());
            $inline = $this->postWithCsrf('/users/' . $id . '/inline-update', ['first_name' => 'Overwrite', 'last_name' => 'Other']);
            $this->assertSame(403, $inline->response()->getStatusCode(), 'Location: ' . $inline->response()->getHeaderLine('Location') . ' Error: ' . (string) session()->getFlashdata('error'));
            $reset = $this->postWithCsrf('/users/' . $id . '/inline-reset-password', ['new_password' => 'Unverified-change-42', 'confirm_password' => 'Unverified-change-42']);
            $reset->assertStatus(403);
            $this->assertSame($before, $this->db->table('users')->where('id', $id)->get()->getRowArray());
        }
        $this->postWithCsrf('/users/' . $this->target . '/update', ['role' => $this->actorRole])->assertStatus(302);
        $this->assertSame($this->actorRole, (int) $this->membership($this->clinicA, $this->target)['role_id']);
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicB, $this->target)['role_id']);
    }

    public function testVerifiedSelfPasswordChangeRequiresCorrectOldPassword(): void
    {
        $before = $this->db->table('users')->where('id', $this->actor)->get()->getRowArray()['password'];
        $payload = ['current_password' => 'Incorrect-old-password', 'new_password' => 'Verified-new-password-42', 'confirm_password' => 'Verified-new-password-42'];
        $this->postWithCsrf('/users/' . $this->actor . '/update-password', $payload)->assertStatus(302);
        $this->assertSame($before, $this->db->table('users')->where('id', $this->actor)->get()->getRowArray()['password']);
        $payload['current_password'] = 'Synthetic-password-42';
        $this->postWithCsrf('/users/' . $this->actor . '/update-password', $payload)->assertStatus(302);
        $after = $this->db->table('users')->where('id', $this->actor)->get()->getRowArray()['password'];
        $this->assertNotSame($before, $after);
        $this->assertTrue(password_verify('Verified-new-password-42', $after));
    }

    public function testEmailLookupRequiresCreateAuthorityAndReturnsNoForeignProfile(): void
    {
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->target)->delete();
        $path = '/users/check-email?email=' . rawurlencode($this->prefix . '-target@example.test');
        $response = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])->get($path);
        $response->assertStatus(200);
        $body = (string) $response->getJSON();
        foreach (['first_name', 'last_name', 'memberships', 'clinics', 'user_id', 'password'] as $privateField) {
            $this->assertStringNotContainsString($privateField, $body);
        }
        $permission = $this->db->table('permissions')->where('module', 'users')->where('action', 'create')->get()->getRowArray();
        $this->db->table('role_permissions')->where('role_id', $this->actorRole)->where('permission_id', $permission['id'])->delete();
        $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])->get($path)->assertStatus(403);
    }

    public function testAllNineSessionSearchRoutesRetainJsonPayloadAndIgnoreBearerHeaders(): void
    {
        $this->grantSearchPermissions();
        foreach (['patients', 'users', 'examinations', 'treatments', 'inventory', 'medications', 'treatment-types', 'departments', 'roles'] as $type) {
            ApiRuntimeContext::setUserId($this->target);
            ApiRuntimeContext::setClinicId($this->clinicB);
            $response = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json',
                'X-Clinic-Id' => (string) $this->clinicB, 'Authorization' => 'Bearer unrelated-invalid-token'])->get('/api/search/' . $type);
            $response->assertStatus(200);
            $body = json_decode((string) $response->getJSON(), true);
            $this->assertIsArray($body['results'] ?? null, $type);
            $this->assertArrayHasKey('total', $body, $type);
            $this->assertNull(ApiRuntimeContext::getUserId());
            $this->assertNull(ApiRuntimeContext::getClinicId());
        }
    }

    public function testSessionUserSearchNeverReturnsForeignOrInactiveMembers(): void
    {
        $this->grantSearchPermissions();
        $foreign = $this->user('foreign');
        $inactive = $this->user('inactive');
        $this->member($this->clinicB, $foreign, $this->staffRole);
        $this->member($this->clinicA, $inactive, $this->staffRole);
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $inactive)->update(['status' => 'inactive']);
        $response = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])->get('/api/search/users');
        $response->assertStatus(200);
        $ids = array_map('intval', array_column(json_decode((string) $response->getJSON(), true)['results'], 'id'));
        $this->assertContains($this->actor, $ids);
        $this->assertNotContains($foreign, $ids);
        $this->assertNotContains($inactive, $ids);
    }

    public function testSessionSearchSupportsOnlyGenuineMatchingWebImpersonationAndPublicBearerStillRequiresMembership(): void
    {
        $this->db->table('user_roles')->insert(['user_id' => $this->actor, 'role_id' => $this->systemRole('super_admin'), 'assigned_by' => $this->actor, 'is_active' => 1]);
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->actor)->delete();
        session()->set(['global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => $this->clinicA]);
        $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])->get('/api/search/departments')->assertStatus(200);
        $token = (new \App\Models\ApiTokenModel())->generateToken($this->actor, 'synthetic-review');
        $response = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $token, 'X-Clinic-Id' => (string) $this->clinicA])->get('/api/v1/search/departments');
        $response->assertStatus(403);
        $this->assertStringContainsString('application/json', $response->response()->getHeaderLine('Content-Type'));
        $this->assertFalse($response->isRedirect());
        $this->assertNull(ApiRuntimeContext::getUserId());
        session()->set('impersonated_clinic_id', $this->clinicB);
        $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])->get('/api/search/departments')->assertStatus(403);
    }

    public function testSessionSearchDeniedForGuestGlobalModeInactiveClinicAndExpiredSubscriptionWithJson(): void
    {
        $this->grantSearchPermissions();
        foreach (['guest', 'global', 'clinic', 'subscription'] as $state) {
            $this->login();
            $this->db->table('clinics')->where('id', $this->clinicA)->update(['status' => 'active']);
            $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinicA)->update(['status' => 'active', 'end_at' => null]);
            if ($state === 'guest') { session()->remove(['user_id', 'identity']); }
            if ($state === 'global') { session()->set('global_mode', true); }
            if ($state === 'clinic') { $this->db->table('clinics')->where('id', $this->clinicA)->update(['status' => 'suspended']); }
            if ($state === 'subscription') { $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinicA)->update(['end_at' => '2000-01-01 00:00:00']); }
            $response = $this->withSession(session()->get())->withHeaders([])->get('/api/search/departments');
            $response->assertStatus($state === 'guest' ? 401 : 403);
            $this->assertStringContainsString('application/json', $response->response()->getHeaderLine('Content-Type'));
            $this->assertFalse($response->isRedirect());
        }
    }

    public function testPublicBearerUsesItsOwnClinicWhenSessionPointsElsewhereAndRejectsMalformedClinicHeaders(): void
    {
        $this->grantSearchPermissions();
        $token = (new \App\Models\ApiTokenModel())->generateToken($this->actor, 'synthetic-review');
        session()->set('active_clinic_id', $this->clinicB);
        $this->withSession(session()->get())->withHeaders(['Authorization' => 'Bearer ' . $token,
            'X-Clinic-Id' => (string) $this->clinicA])->get('/api/v1/search/departments')->assertStatus(200);
        foreach (['0', '-1', '+1', '1.0', '1e2', '9999999999999999999999', ' 1'] as $header) {
            $response = $this->withSession(session()->get())->withHeaders(['Authorization' => 'Bearer ' . $token,
                'X-Clinic-Id' => $header])->get('/api/v1/search/departments');
            $response->assertStatus(422);
            $this->assertNull(ApiRuntimeContext::getUserId());
        }
        $this->db->table('users')->where('id', $this->actor)->update(['active' => 0]);
        $this->withSession(session()->get())->withHeaders(['Authorization' => 'Bearer ' . $token,
            'X-Clinic-Id' => (string) $this->clinicA])->get('/api/v1/search/departments')->assertStatus(401);
    }

    public function testGlobalModeAjaxCannotCrossTenantAirlock(): void
    {
        session()->set('global_mode', true);
        $response = $this->withSession(session()->get())->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get('/users/stats');
        $response->assertStatus(403);
        $this->assertStringContainsString('application/json', $response->response()->getHeaderLine('Content-Type'));
        $this->assertFalse($response->isRedirect());
    }

    public function testLegacyAuthIdentityAndGroupAliasesCannotMutateForTenantManager(): void
    {
        $before = $this->db->table('users')->where('id', $this->target)->get()->getRowArray();
        $groups = $this->db->table('groups')->orderBy('id')->get()->getResultArray();
        foreach (['edit-user/' . $this->target, 'deactivate/' . $this->target,
            'create-user', 'create-group', 'edit-group/1'] as $alias) {
            $this->postWithCsrf('/auth/' . $alias, ['id' => $this->target, 'confirm' => 'yes',
                'email' => 'overwrite@example.test', 'password' => 'Unverified-change-42', 'group_name' => 'Injected'])->assertStatus(302);
        }
        $this->assertSame($before, $this->db->table('users')->where('id', $this->target)->get()->getRowArray());
        $this->assertSame($groups, $this->db->table('groups')->orderBy('id')->get()->getResultArray());
    }

    public function testAuthenticationAdminGroupCannotEnterPlatformWithoutGlobalRbacAssignment(): void
    {
        $group = $this->db->table('groups')->where('name', 'admin')->get()->getRowArray();
        if (!$group) { $group = $this->db->table('groups')->where('id', 1)->get()->getRowArray(); }
        $this->db->table('users_groups')->insert(['user_id' => $this->actor, 'group_id' => $group['id']]);
        $this->assertFalse((new PermissionService())->isSuperAdmin($this->actor));
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->withSession(session()->get())->withHeaders([])->get('/controlplane');
    }

    public function testRemovingClinicAccessRequiresDeleteWhileStatusEditingRequiresEdit(): void
    {
        $permission = $this->db->table('permissions')->where('module', 'users')->where('action', 'edit')->get()->getRowArray();
        $this->db->table('role_permissions')->where('role_id', $this->actorRole)->where('permission_id', $permission['id'])->delete();
        $this->assertFalse($this->service()->updateStatus($this->clinicA, $this->target, 'inactive', $this->actor)['success']);
        $this->assertTrue($this->service()->removeMembership($this->clinicA, $this->target, $this->actor)['success']);
        $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
        $this->assertSame('active', $this->membership($this->clinicB, $this->target)['status']);
    }
    public function testMembershipReactivationCannotEnableAnInvalidRole(): void
    {
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->target)->update(['status' => 'inactive']);
        $this->db->table('roles')->where('id', $this->staffRole)->update(['is_active' => 0]);
        $result = $this->service()->updateStatus($this->clinicA, $this->target, 'active', $this->actor);
        $this->assertFalse($result['success']);
        $this->assertSame('invalid_role', $result['code']);
        $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
    }

    public function testMembershipStatisticsStayWithinCurrentClinic(): void
    {
        $this->grantSearchPermissions();
        $response = $this->withSession(session()->get())->withHeaders(['Accept' => 'application/json'])->get('/users/stats');
        $response->assertStatus(200);
        $body = json_decode((string) $response->getJSON(), true);
        $this->assertSame(2, $body['total']);
        $this->assertSame(2, $body['active']);
        $this->assertSame(0, $body['inactive']);
        $this->assertSame(2, array_sum(array_column($body['by_group'], 'count')));
    }

    private function platformOperator(): int
    {
        $operator = $this->user('operator');
        $this->db->table('user_roles')->insert(['user_id' => $operator, 'role_id' => $this->systemRole('super_admin'),
            'assigned_by' => $operator, 'is_active' => 1]);
        self::assertSame(0, $this->db->table('clinic_users')->where('user_id', $operator)->countAllResults());
        return $this->operator = $operator;
    }

    private function adminSnapshot(Connection $db, int $operator): array
    {
        $clinics = [$this->clinicA, $this->clinicB];
        return [
            'accounts' => array_map(static fn(array $row): string => hash('sha256', serialize($row)),
                $db->table('users')->like('email', $this->prefix.'-', 'after')->orderBy('id')->get()->getResultArray()),
            'plan_events' => $db->table('plan_audits')->whereIn('clinic_id', $clinics)->orderBy('id')->get()->getResultArray(),
            'assignments' => $db->table('user_roles ur')->select('ur.*')->join('users u', 'u.id = ur.user_id')
                ->like('u.email', $this->prefix.'-', 'after')->orderBy('ur.id')->get()->getResultArray(),
            'members' => $db->table('clinic_users')->whereIn('clinic_id', $clinics)->orderBy('id')->get()->getResultArray(),
            'settings' => $db->table('settings')->whereIn('clinic_id', $clinics)->orderBy('id')->get()->getResultArray(),
            'events' => $db->table('control_plane_audits')->whereIn('actor_user_id', array_filter([$operator, $this->actor, $this->waitingOperator]))
                ->orderBy('id')->get()->getResultArray(),
        ];
    }

    public static function handoffCases(): iterable
    {
        foreach (self::roleEditLocales() as [$locale]) {
            foreach (['demote_to_staff', 'keep_role'] as $action) {
                yield "$locale $action" => [$locale, $action];
            }
        }
    }

    private function adminSurface(array $session, string $path): \DOMXPath
    {
        $response = $this->withSession($session)->withHeaders([])->get($path);
        $response->assertStatus(200);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->response()->getBody());
        $page = new \DOMXPath($dom);
        $locale = $session['cp_ui_locale'];
        self::assertSame($locale, $page->evaluate('string(/html/@lang)'));
        self::assertSame($locale === 'ar' ? 'rtl' : 'ltr', $page->evaluate('string(/html/@dir)'));
        return $page;
    }

    private function administratorPage(array $session, string $operation): \DOMXPath
    {
        $path = '/controlplane/clinics/'.$this->clinicA;
        $page = $this->adminSurface($session, $path);
        $locale = $session['cp_ui_locale'];
        $launchers = ['assign' => 'clinicAdminAssignBtn', 'replace' => 'clinicAdminReplaceBtn', 'restore' => 'clinicAdminRestoreBtn'];
        foreach ($launchers as $name => $key) {
            $button = "//button[@data-dialog='clinic-admin-$name']";
            $visible = $name === $operation || ($operation === 'restore' && $name === 'replace');
            self::assertSame((int) $visible, $page->query($button)->length);
            if ($visible) {
                self::assertSame(1, $page->query($button."[@type='button' and not(@disabled or ancestor-or-self::*[@hidden or @inert or @aria-disabled='true'])]")->length);
                $label = lang('UI.'.$key, [], $locale);
                if ($name === 'restore') {
                    $label .= ' · '.clinic_review_label($this->clinicA, $this->prefix.'-a');
                }
                self::assertSame($label, trim($page->evaluate("string($button)")));
                self::assertSame(1, $page->query("//*[@id='clinic-admin-$name']")->length);
                self::assertSame(base_url("$path/admin/$name"), $page->evaluate("string(//dialog[@id='clinic-admin-$name']/form/@action)"));
            }
        }
        return $page;
    }

    private function administratorForm(array $session, string $operation, array $eligible, array $values): array
    {
        $path = '/controlplane/clinics/'.$this->clinicA;
        $page = $this->administratorPage($session, $operation);
        $locale = $session['cp_ui_locale'];
        $selector = "//dialog[@id='clinic-admin-$operation']/form";
        $label = static fn(string $key) => lang('UI.clinicAdmin'.$key, [], $locale);
        self::assertSame($label('SelectUser'), trim($page->evaluate("string($selector//label[@for='clinic-admin-$operation-user'])")));
        self::assertSame($label('Confirm'.ucfirst($operation)), trim($page->evaluate("string($selector//button[@type='submit'])")));
        $options = [];
        foreach ($page->query("$selector//select[@name='user_id' and @id='clinic-admin-$operation-user']//option[@value!='']") as $option) {
            self::assertFalse($option->hasAttribute('disabled'));
            $options[] = (int) $option->getAttribute('value');
        }
        self::assertEqualsCanonicalizing($eligible, $options);
        $hidden = [];
        if ($operation === 'replace') {
            $hidden['expected_admin_id'] = (string) $this->target;
            self::assertSame($label('PreviousActionLabel'), trim($page->evaluate("string($selector//legend)")));
            foreach (['keep_role' => 'KeepRolePrevious', 'demote_to_staff' => 'DemotePrevious',
                'deactivate_membership' => 'DeactivateMembershipPrevious'] as $action => $key) {
                $radio = "$selector//input[@name='previous_admin_action' and @value='$action']";
                self::assertSame($label($key), trim($page->evaluate("string($radio/parent::label/span)")));
            }
        }
        return $this->submission($page, $selector, "$path/admin/$operation", $values, $hidden);
    }

    #[DataProvider('handoffCases')]
    public function testControlPlaneAdministratorHandoff(string $locale, string $action): void
    {
        $clinic = $this->clinicA;
        $path = '/controlplane/clinics/'.$clinic;
        $service = new ClinicAdminLifecycleService();
        $operator = $this->platformOperator();
        $replacement = $this->user('replacement');
        $inactive = $this->user('inactive');
        $disabled = $this->user('disabled', 0);
        $other = $this->user('other');
        foreach ([$replacement, $inactive, $disabled] as $candidate) {
            $this->member($clinic, $candidate, $this->staffRole);
        }
        $this->db->table('clinic_users')->where(['clinic_id' => $clinic, 'user_id' => $inactive])->update(['status' => 'inactive']);
        $this->member($this->clinicB, $other, $this->staffRole);
        $this->member($this->clinicB, $inactive, $this->staffRole);
        $this->db->table('plans')->where('id', $this->plan)->update(['limits_json' => '{"users_max":4}']);
        $reader = Database::connect('tests', false);
        $snapshot = fn() => $this->adminSnapshot($reader, $operator);
        // PlanGuard counts active memberships, including the disabled global account.
        $quota = new ClinicUserModel($reader);
        $session = ['identity' => $this->prefix.'-operator@example.test', 'user_id' => $operator,
            'last_check' => time(), 'global_mode' => true, 'cp_ui_locale' => $locale];
        $tenant = ['global_mode' => true, 'cp_ui_locale' => $locale] + $this->signedIn($this->actor, $clinic);
        $message = function (string $type, string $code) use ($locale) {
            $key = 'UI.clinicAdminCode_'.$code;
            $expected = lang($key, [], $locale);
            self::assertNotSame($key, $expected);
            self::assertSame($expected, session()->getFlashdata($type));
        };
        $manager = (int) $service->resolveAdminRole()['id'];
        $before = $snapshot();
        self::assertSame([4, 3], [$quota->countActiveByClinic($clinic), $this->service()->countActiveUsers($clinic, $reader)]);
        foreach (['assign' => $this->target, 'replace' => $replacement] as $operation => $candidate) {
            $replace = $operation === 'replace';
            $eligible = [$this->actor, $replacement];
            $values = ['user_id' => (string) $candidate];
            if ($replace) {
                $values['previous_admin_action'] = $action;
            } else {
                $eligible[] = $this->target;
            }
            [$route, $fields] = $this->administratorForm($session, $operation, $eligible, $values);
            $baseline = $snapshot();
            $this->assertAdminEvent($before, $baseline, $operator, 'surface_get', $path, 'GET');
            self::assertSame($before['members'], $baseline['members']);
            self::assertSame($before['settings'], $baseline['settings']);
            $post = fn(array $actor, array $changes = []) => $this->withSession($actor)->withHeaders([
                'Cookie' => config('Security')->cookieName.'='.$fields[csrf_token()],
            ])->post($route, $changes + $fields);
            $post(['global_mode' => false] + $session)->assertRedirectTo(site_url('controlplane'));
            self::assertSame($baseline, $snapshot());
            try {
                $post($tenant);
                self::fail("Tenant manager reached the platform operation");
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $denial) {
                self::assertSame(404, $denial->getCode());
            }
            self::assertSame($baseline, $snapshot());
            $invalid = ['inactive_membership_forbidden' => ['user_id' => $inactive], 'user_inactive' => ['user_id' => $disabled],
                'cross_clinic_forbidden' => ['user_id' => $other]];
            if ($replace) {
                $invalid['stale_state'] = ['expected_admin_id' => $replacement];
            }
            foreach ($invalid as $code => $change) {
                $post($session, $change)->assertRedirect();
                $message('error', $code);
                self::assertSame(0, $this->db->transDepth);
                self::assertSame($baseline, $snapshot());
            }
            $post($session)->assertRedirectTo(base_url($path));
            $code = $replace ? 'admin_replaced' : 'admin_assigned';
            $message('success', $code);
            self::assertSame(0, $this->db->transDepth);
            $after = $snapshot();
            self::assertSame([4, 3], [$quota->countActiveByClinic($clinic), $this->service()->countActiveUsers($clinic, $reader)]);
            $event = $this->assertAdminEvent($baseline, $after, $operator, 'clinic_'.$code, $route, 'POST');
            self::assertSame([$clinic, $operator, $candidate, $manager], [$event['clinic_id'], $event['actor_user_id'],
                $event[$replace ? 'new_user_id' : 'target_user_id'], (int) $event['role_id']]);
            $this->assertAdminMetadata($event, $candidate, $replace ? 'Replaced via control plane UI' : 'Assigned via control plane UI');
            if ($replace) {
                self::assertSame([$this->target, $action], [$event['previous_user_id'], $event['previous_admin_action']]);
            }
            $roles = [$candidate => $manager];
            if ($replace && $action === 'demote_to_staff') {
                $roles[$this->target] = (int) $service->resolveStaffRole()['id'];
            }
            $this->assertAdministratorRows($baseline, $after, $candidate, $roles);
            $resolved = $service->getClinicAdministrator($clinic);
            self::assertTrue($resolved['is_healthy']);
            self::assertSame($candidate, (int) $resolved['admin_user']['id']);
            $before = $after;
        }
        $reader->close();
    }

    public static function outgoingCases(): iterable
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['clinic', 'profile'] as $caller) {
                foreach (['active', 'inactive', 'missing', 'fallback', 'removed'] as $state) {
                    foreach (['keep_role', 'demote_to_staff', 'deactivate_membership'] as $choice) {
                        yield "$locale $caller $state $choice" => [$locale, $caller, $state, $choice];
                    }
                }
            }
        }
    }

    #[DataProvider('outgoingCases')]
    public function testControlPlaneAdministratorHandoffOutcome(string $locale, string $caller, string $state, string $choice): void
    {
        $profile = $caller === 'profile';
        $clinic = $this->clinicA;
        $operator = $this->platformOperator();
        $session = ['identity' => $this->prefix.'-operator@example.test', 'user_id' => $operator,
            'last_check' => time(), 'global_mode' => true, 'cp_ui_locale' => $locale];
        $manager = $this->systemRole('practice_manager');
        $this->db->table('clinic_users')->where(['clinic_id' => $clinic, 'user_id' => $this->actor])
            ->update(['role_id' => $manager, 'updated_at' => '2001-01-01 00:00:00']);
        if ($state !== 'fallback') {
            $this->designateMember($this->actor);
        }
        $this->prepareRestoreMembership($this->actor, $state);
        $path = $profile ? "/controlplane/users/$this->target" : "/controlplane/clinics/$clinic";
        $route = $path.($profile ? '/admin/designate' : '/admin/replace');
        $page = $this->adminSurface($session, $path);
        $form = "//form[@action='".base_url($route)."'][.//input[@name='expected_admin_id' and @value='$this->actor']]";
        $radios = "$form//input[@type='radio' and @name='previous_admin_action']";
        self::assertSame($state === 'missing' ? 1 : 3, $page->query($radios)->length);
        if ($state === 'missing') {
            self::assertSame(lang('UI.clinicAdminKeepAbsent', [], $locale),
                trim($page->evaluate("string($radios"."[@checked and @value='keep_role']/parent::label)")));
        }
        $hidden = ['expected_admin_id' => (string) $this->actor];
        $values = ['previous_admin_action' => $state === 'missing' ? 'keep_role' : $choice];
        if ($profile) {
            $hidden['clinic_id'] = (string) $clinic;
            $values['reason'] = 'Profile handoff';
        } else {
            $values['user_id'] = (string) $this->target;
        }
        [, $fields] = $this->submission($page, $form, $route, $values, $hidden);
        if ($state === 'removed') {
            $this->prepareRestoreMembership($this->actor, 'missing');
        }
        $fields['previous_admin_action'] = $choice;
        $reader = Database::connect('tests', false);
        try {
            $before = $this->adminSnapshot($reader, $operator);
            $this->withSession($session)->withHeaders(['Cookie' => config('Security')->cookieName.'='.$fields[csrf_token()]])
                ->post($route, $fields)->assertRedirect();
            $after = $this->adminSnapshot($reader, $operator);
            self::assertSame($after, $this->adminSnapshot($this->db, $operator));
            $absent = in_array($state, ['missing', 'removed'], true);
            if ($absent && $choice !== 'keep_role') {
                self::assertSame(lang('UI.clinicAdminCode_previous_membership_missing', [], $locale), session()->getFlashdata('error'));
                self::assertSame($before, $after);
                return;
            }
            $outcome = match ($choice) {
                'keep_role' => $absent ? 'absent' : 'unchanged',
                'demote_to_staff' => 'demoted_to_staff',
                'deactivate_membership' => $state === 'inactive' ? 'already_inactive' : 'deactivated',
            };
            $event = $this->assertAdminEvent($before, $after, $operator, 'clinic_admin_replaced', $route, 'POST');
            self::assertEquals(['clinic_id' => $clinic, 'actor_user_id' => $operator, 'new_user_id' => $this->target,
                'new_email' => $this->prefix.'-target@example.test', 'previous_user_id' => $this->actor,
                'previous_admin_action' => $choice, 'previous_admin_outcome' => $outcome, 'role_id' => $manager,
                'reason' => $profile ? 'Profile handoff' : 'Replaced via control plane UI'], $event);
            $roles = [$this->target => $manager];
            $staff = (int) (new ClinicAdminLifecycleService())->resolveStaffRole()['id'];
            if ($choice === 'demote_to_staff') {
                $roles[$this->actor] = $staff;
            } elseif ($outcome === 'deactivated') {
                foreach ($before['members'] as $index => $row) {
                    if ((int) $row['user_id'] === $this->actor && (int) $row['clinic_id'] === $clinic) {
                        $before['members'][$index]['status'] = 'inactive';
                        $roles[$this->actor] = $manager;
                    }
                }
            }
            $this->assertAdministratorRows($before, $after, $this->target, $roles);
            $active = !$absent && $state !== 'inactive' && $choice !== 'deactivate_membership';
            self::assertSame(1 + (int) $active, (new ClinicUserModel($reader))->countActiveByClinic($clinic));
            self::assertSame($active ? ($choice === 'keep_role' ? $manager : $staff) : null,
                (new PermissionService())->getTenantRoleId($this->actor, $clinic));
            session()->set($this->signedIn($this->target, $clinic));
            self::assertTrue((new PermissionService())->hasPermission($this->target, 'users', 'edit'));
        } finally {
            $reader->close();
        }
    }

    public static function profileDesignations(): iterable
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['empty', 'own', 'other', 'disappeared', 'became-own', 'changed', 'assigned'] as $scenario) {
                yield "$locale $scenario" => [$locale, $scenario];
            }
        }
    }

    #[DataProvider('profileDesignations')]
    public function testProfileDesignation(string $locale, string $scenario): void
    {
        $clinic = $this->clinicA;
        $operator = $this->platformOperator();
        $session = ['identity' => $this->prefix.'-operator@example.test', 'user_id' => $operator,
            'last_check' => time(), 'global_mode' => true, 'cp_ui_locale' => $locale];
        $path = "/controlplane/users/$this->target";
        $manager = $this->systemRole('practice_manager');
        $role = fn(int $user, int $role) => $this->db->table('clinic_users')
            ->where(['clinic_id' => $clinic, 'user_id' => $user])->update(['role_id' => $role]);
        $this->db->table('clinics')->where('id', $this->clinicB)->update(['name' => $this->prefix.'-a']);
        $replace = !in_array($scenario, ['empty', 'own', 'assigned'], true);
        if ($scenario === 'disappeared') {
            $this->designateMember($this->actor);
        } elseif ($replace || $scenario === 'own') {
            $role($replace ? $this->actor : $this->target, $manager);
        }
        $page = $this->adminSurface($session, $path);
        $form = "//form[@action='".base_url("$path/admin/designate")."'][.//input[@name='clinic_id' and @value='$clinic']]";
        $hidden = ['clinic_id' => (string) $clinic, 'expected_admin_id' => $replace ? (string) $this->actor : ''];
        $values = ['reason' => 'Profile designation'];
        if ($replace) {
            $values['previous_admin_action'] = 'keep_role';
            self::assertSame(3, $page->query("$form//input[@type='radio' and @name='previous_admin_action']")->length);
            self::assertStringContainsString($this->prefix.'-actor@example.test', $page->evaluate("string($form)"));
        } else {
            $hidden['previous_admin_action'] = 'demote_to_staff';
        }
        [$route, $fields] = $this->submission($page, $form, "$path/admin/designate", $values, $hidden);
        if ($scenario === 'disappeared') {
            $this->db->table('settings')->where(['clinic_id' => $clinic,
                'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN])->delete();
        } elseif ($scenario === 'assigned') {
            $this->designateMember($this->actor);
        } elseif ($scenario === 'became-own' || $scenario === 'changed') {
            $role($this->actor, $this->actorRole);
            if ($scenario === 'changed') {
                $this->member($clinic, $this->user('another'), $manager);
            } else {
                $role($this->target, $manager);
            }
        }
        $reader = Database::connect('tests', false);
        try {
            $before = $this->adminSnapshot($reader, $operator);
            $this->withSession($session)->withHeaders(['Cookie' => config('Security')->cookieName.'='.$fields[csrf_token()]])
                ->post($route, $fields)->assertRedirect();
            $after = $this->adminSnapshot($reader, $operator);
            if (in_array($scenario, ['disappeared', 'became-own', 'changed', 'assigned'], true)) {
                $key = $scenario === 'assigned' ? 'clinicAdminErrorExpectedAdminRequired' : 'clinicAdminCode_stale_state';
                self::assertSame(lang('UI.'.$key, [], $locale), session()->getFlashdata('error'));
                self::assertSame($before, $after);
                return;
            }
            $code = $replace ? 'admin_replaced' : 'admin_assigned';
            self::assertSame(lang('UI.clinicAdminCode_'.$code, [], $locale), session()->getFlashdata('success'));
            $event = $this->assertAdminEvent($before, $after, $operator, 'clinic_'.$code,
                "$path/admin/designate", 'POST');
            $this->assertAdminMetadata($event, $this->target, $values['reason']);
            if ($replace) {
                self::assertSame([$this->actor, 'keep_role'], [$event['previous_user_id'], $event['previous_admin_action']]);
            }
            $this->assertAdministratorRows($before, $after, $this->target, [$this->target => $manager]);
        } finally {
            $reader->close();
        }
    }

    private function assertAdminEvent(array $before, array $after, int $operator, string $type, string $route, string $method): array
    {
        self::assertSame($before['accounts'], $after['accounts']);
        self::assertSame($before['assignments'], $after['assignments']);
        self::assertSame($before['plan_events'], $after['plan_events']);
        self::assertCount(count($before['events']) + 1, $after['events']);
        $event = array_pop($after['events']);
        self::assertSame($before['events'], $after['events']);
        self::assertSame([$operator, $type, $route, $method],
            [(int) $event['actor_user_id'], $event['event_type'], $event['route'], $event['method']]);
        return json_decode($event['metadata_json'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertAdminMetadata(array $event, int $candidate, string $reason): void
    {
        $email = $this->db->table('users')->where('id', $candidate)->get()->getRow('email');
        self::assertTrue(hash_equals($email, $event[isset($event['new_user_id']) ? 'new_email' : 'target_email']));
        self::assertSame($reason, $event['reason']);
    }

    private function designateMember(int $user): void
    {
        $this->db->table('settings')->insert(['clinic_id' => $this->clinicA,
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $user, 'setting_type' => 'number']);
    }

    private function assertAdministratorRows(array $before, array $after, int $candidate, array $roles, string $membership = 'active'): void
    {
        self::assertCount(1, $after['settings']);
        $setting = $after['settings'][0];
        self::assertSame([$this->clinicA, ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN, (string) $candidate],
            [(int) $setting['clinic_id'], $setting['setting_key'], $setting['setting_value']]);
        if ($membership === 'missing') {
            $insert = array_pop($after['members']);
            self::assertSame([$this->clinicA, $candidate, $roles[$candidate], 'active'],
                [(int) $insert['clinic_id'], (int) $insert['user_id'], (int) $insert['role_id'], $insert['status']]);
            self::assertGreaterThan(0, (int) $insert['id']);
            unset($roles[$candidate]);
        }
        self::assertCount(count($before['members']), $after['members']);
        foreach ($before['members'] as $index => $row) {
            $actual = $after['members'][$index];
            $user = (int) $row['user_id'];
            if ((int) $row['clinic_id'] === $this->clinicA && isset($roles[$user])) {
                if ($membership === 'inactive' && $candidate === $user) {
                    self::assertSame('inactive', $row['status']);
                    $row['status'] = 'active';
                }
                $row['role_id'] = $roles[$user];
                $actual['role_id'] = (int) $actual['role_id'];
                unset($row['updated_at'], $actual['updated_at'], $roles[$user]);
            }
            self::assertSame($row, $actual);
        }
        self::assertSame([], $roles);
    }

    public function testRestoreStandingLockErrorClassification(): void
    {
        foreach ([1020, 1205] as $code) {
            $db = $this->createMock(Connection::class);
            $db->expects(self::once())->method('error')->willReturn(['code' => $code]);
            $failure = new \RuntimeException('Synthetic locking read failure');
            $subscriptions = $this->createMock(\App\Models\ClinicSubscriptionModel::class);
            $subscriptions->expects(self::once())->method('withoutTenantScope')->willReturnSelf();
            $subscriptions->expects(self::once())->method('getCurrentSubscription')->with($this->clinicA)->willReturn(null);
            $subscriptions->expects(self::once())->method('lockCurrentSubscription')->with($this->clinicA)->willThrowException($failure);
            $guard = new \App\Services\PlanGuard($db);
            (new \ReflectionProperty($guard, 'subscriptionModel'))->setValue($guard, $subscriptions);
            try {
                $result = $guard->administratorSeatDenial($this->clinicA);
                self::assertSame(1020, $code);
                self::assertSame('subscription_inactive', $result);
            } catch (\RuntimeException $caught) {
                self::assertSame(1205, $code);
                self::assertSame($failure, $caught);
            }
        }
    }

    public function testRestoreStandingAfterConcurrentSubscriptionChange(): void
    {
        $other = Database::connect('tests', false);
        $guard = new \App\Services\PlanGuard($this->db);
        $this->assertTrue($this->db->transBegin());
        try {
            $this->db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$this->clinicA]);
            $row = $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinicA)->get()->getRowArray();
            self::assertSame('active', $row['status']);
            self::assertTrue(\App\Models\ClinicSubscriptionModel::evaluateStanding($row)['is_valid']);
            self::assertTrue($other->table('clinic_subscriptions')->where('id', $row['id'])->update(['status' => 'paused']));
            self::assertSame('subscription_inactive', $guard->administratorSeatDenial($this->clinicA));
        } finally {
            $this->db->transRollback();
            $this->db->resetTransStatus();
            $other->close();
        }
    }

    public function testRestoreUtcWindowWithCompetingRows(): void
    {
        $original = date_default_timezone_get();
        $model = (new \App\Models\ClinicSubscriptionModel($this->db))->withoutTenantScope();
        $start = gmmktime(0, 0, 0, 3, 29, 2026);
        $row = ['clinic_id' => $this->clinicA, 'plan_id' => $this->plan, 'status' => 'active',
            'start_at' => gmdate('Y-m-d H:i:s', $start), 'end_at' => gmdate('Y-m-d H:i:s', $start + 60)];
        $subs = $this->db->table('clinic_subscriptions');
        $subs->where('clinic_id', $this->clinicA)->delete();
        $subs->insert(['status' => 'paused'] + $row);
        $subs->insert($row);
        $winner = (int) $this->db->insertID();
        $subs->insert(['end_at' => gmdate('Y-m-d H:i:s', $start + 59)] + $row);
        self::assertTrue($this->db->transBegin());
        try {
            $settings = new \App\Models\SettingsModel();
            foreach (['UTC' => 'Asia/Jerusalem', 'America/Los_Angeles' => 'Pacific/Kiritimati'] as $server => $clinic) {
                self::assertTrue(date_default_timezone_set($server));
                $settings->setSetting('timezone', $clinic);
                $configured = (new \App\Services\SettingsService())->getTimezone();
                self::assertSame($clinic, $configured);
                foreach ([$server, $configured] as $zone) {
                    self::assertTrue(date_default_timezone_set($zone));
                    $current = $model->lockCurrentSubscription($this->clinicA);
                    self::assertSame($winner, (int) $current['id']);
                    self::assertSame($winner, (int) $model->getCurrentSubscription($this->clinicA)['id']);
                    foreach ([-1 => 'NOT_STARTED', 0 => 'ACTIVE', 59 => 'ACTIVE', 60 => 'EXPIRED'] as $offset => $reason) {
                        self::assertSame(['is_valid' => $reason === 'ACTIVE', 'reason' => $reason],
                            $model::evaluateStanding($current, $start + $offset));
                    }
                }
            }
        } finally {
            date_default_timezone_set($original);
            $this->db->transRollback();
        }
    }

    public static function restoreCases(): iterable
    {
        foreach (self::restoreMembershipStates() as [$locale, $state]) {
            yield [$locale, $state, false, false];
            yield [$locale, $state, false, true];
            if ($state !== 'active') {
                yield [$locale, $state, true, false];
                yield [$locale, $state, true, true];
            }
        }
    }

    private function prepareRestoreMembership(int $user, string $state): void
    {
        $member = $this->db->table('clinic_users')->where(['clinic_id' => $this->clinicA, 'user_id' => $user]);
        if ($state === 'missing') {
            $member->delete();
        } elseif ($state === 'inactive') {
            $member->update(['status' => 'inactive']);
        }
    }

    #[DataProvider('restoreCases')]
    public function testControlPlaneAdministratorRestore(string $locale, string $state, bool $blocked, bool $profile): void
    {
        $clinic = $this->clinicA;
        $path = $profile ? "/controlplane/users/$this->target" : "/controlplane/clinics/$clinic";
        $operator = $this->platformOperator();
        $service = new ClinicAdminLifecycleService();
        $manager = $this->systemRole('practice_manager');
        self::assertSame($manager, (int) $service->resolveAdminRole()['id']);
        $this->db->table('clinic_users')->where(['clinic_id' => $clinic, 'user_id' => $this->actor])->update(['role_id' => $manager]);
        self::assertSame(0, $this->db->table('user_roles')->where('user_id', $this->actor)->countAllResults());
        $this->db->table('plans')->where('id', $this->plan)->update(['limits_json' => '{"users_max":2}']);
        $this->prepareRestoreMembership($this->target, $state);
        $reserved = $blocked || ($state === 'missing' && $locale === 'ar');
        if ($reserved) {
            // Disabled accounts still consume a seat while their membership is active.
            $this->member($clinic, $this->user('reserved', 0), $this->staffRole);
        }
        $reader = Database::connect('tests', false);
        self::assertNotSame($reader, $this->db);
        $snapshot = fn() => $this->adminSnapshot($reader, $operator);
        $session = ['identity' => $this->prefix.'-operator@example.test', 'user_id' => $operator,
            'last_check' => time(), 'global_mode' => true, 'cp_ui_locale' => $locale];
        $tenant = ['global_mode' => true] + $this->signedIn($this->actor, $clinic);
        self::assertSame($manager, $tenant['active_clinic_role_id']);
        $check = function (bool $healthy) use ($reader, $manager, $clinic, $state, $reserved): void {
            $eligible = $healthy || $state === 'active' ? 2 : 1;
            self::assertSame($eligible + (int) $reserved, (new ClinicUserModel($reader))->countActiveByClinic($clinic));
            self::assertSame($eligible, $this->service()->countActiveUsers($clinic, $reader));
            foreach ([$clinic, $this->clinicB] as $id) {
                if (!$healthy && $state !== 'active' && $id === $clinic) {
                    self::assertNull((new PermissionService())->getTenantRoleId($this->target, $id));
                    continue;
                }
                session()->set($this->signedIn($this->target, $id));
                $permissions = new PermissionService();
                $allowed = $healthy && $id === $clinic;
                self::assertSame($allowed ? $manager : $this->staffRole, $permissions->getTenantRoleId($this->target, $id));
                self::assertSame($allowed, $permissions->hasPermission($this->target, 'users', 'edit'));
            }
        };
        $check(false);
        $before = $snapshot();
        self::assertSame([], $before['settings']);
        self::assertSame('no_designated_admin', $service->restoreAdministrator($clinic, $this->target, $operator,
            expectedDesignatedAdminUserId: $this->target)['code']);
        self::assertSame($before, $snapshot());
        $this->designateMember($this->target);
        $resolved = $service->getClinicAdministrator($clinic);
        self::assertSame($state === 'active' ? ClinicAdminLifecycleService::STATE_MISSING_AUTHORITY
            : ClinicAdminLifecycleService::STATE_INACTIVE_MEMBERSHIP, $resolved['state']);
        self::assertSame($this->target, (int) $resolved['admin_user']['id']);
        $before = $snapshot();
        if ($profile) {
            $page = $this->adminSurface($session, $path);
            $form = "//dialog//form[@action='".base_url("$path/admin/restore")."']";
            $dialog = $page->evaluate("string($form/ancestor::dialog/@id)");
            self::assertNotEmpty($dialog);
            $launcher = "//button[@data-dialog='$dialog' and @type='button' and not(@disabled or ancestor-or-self::*[@hidden or @inert or @aria-disabled='true'])]";
            self::assertSame(1, $page->query($launcher)->length);
            self::assertSame(lang('UI.clinicAdminConfirmRestore', [], $locale), $page->evaluate("string($form/@data-account-confirm)"));
            self::assertSame(lang('UI.restoreAuthority', [], $locale), trim($page->evaluate("string($form//button[@type='submit'])")));
            [$route, $fields] = $this->submission($page, $form, "$path/admin/restore", ['reason' => 'Profile repair'],
                ['clinic_id' => (string) $clinic, 'expected_designated_admin_id' => (string) $this->target]);
        } else {
            $page = $this->administratorPage($session, 'restore');
            $form = "//dialog[@id='clinic-admin-restore']/form";
            self::assertSame(lang('UI.clinicAdminConfirmRestore', [], $locale), trim($page->evaluate("string($form//button[@type='submit'])")));
            [$route, $fields] = $this->submission($page, $form, "$path/admin/restore", [],
                ['user_id' => (string) $this->target, 'expected_designated_admin_id' => (string) $this->target]);
        }
        if ($state !== 'active') {
            $issue = $state === 'missing' ? 'clinicAdminIssueMembershipMissing' : 'clinicAdminIssueMembershipInactive';
            self::assertContains($issue, $resolved['issue_codes']);
            self::assertStringContainsString(lang('UI.'.$issue, [], $locale), $page->evaluate('string(//body)'));
        }
        $baseline = $snapshot();
        $this->assertAdminEvent($before, $baseline, $operator, 'surface_get', $path, 'GET');
        self::assertSame($before['settings'], $baseline['settings']);
        self::assertSame($before['members'], $baseline['members']);
        $post = fn(array $actor, array $changes = []) => $this->withSession($actor)->withHeaders([
            'Cookie' => config('Security')->cookieName.'='.$fields[csrf_token()],
        ])->post($route, $changes + $fields);
        $post(['global_mode' => false] + $session)->assertRedirectTo(site_url('controlplane'));
        self::assertSame($baseline, $snapshot());
        try {
            $post($tenant);
            self::fail('Tenant manager reached restore');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $denial) {
            self::assertSame(404, $denial->getCode());
        }
        self::assertSame($baseline, $snapshot());
        $errors = $profile ? [
            'clinicAdminErrorTargetMismatch' => ['expected_designated_admin_id' => $this->actor],
            'clinicAdminCode_no_designated_admin' => ['clinic_id' => $this->clinicB],
        ] : [
            'clinicAdminCode_stale_state' => ['expected_designated_admin_id' => $this->actor],
            'clinicAdminCode_target_mismatch' => ['user_id' => $this->actor],
        ];
        foreach ($errors as $key => $change) {
            $post($session, $change)->assertRedirect();
            self::assertSame(lang('UI.'.$key, [], $locale), session()->getFlashdata('error'));
            self::assertSame($baseline, $snapshot());
        }
        if ($blocked) {
            $deny = function (string $code) use ($service, $clinic, $operator, $post, $session, $snapshot, $baseline): void {
                self::assertSame($code, $service->restoreAdministrator($clinic, $this->target, $operator,
                    expectedDesignatedAdminUserId: $this->target)['code']);
                session()->remove('error');
                try {
                    $post($session);
                    self::fail('Expected concealed entitlement denial');
                } catch (\CodeIgniter\Exceptions\PageNotFoundException $denial) {
                    self::assertSame(404, $denial->getCode());
                }
                self::assertNull(session()->getFlashdata('error'));
                self::assertFalse(service('response')->hasHeader('Location'));
                self::assertSame(0, $this->db->transDepth);
                self::assertSame($baseline, $snapshot());
            };
            $deny('plan_quota_exceeded');
            $check(false);
            if ($state === 'inactive') {
                $this->assertRestoreStanding($deny);
            }
            $reader->close();
            return;
        }
        if ($state === 'active' && $locale === 'ar') {
            // Existing seats require no subscription change or seat entitlement.
            $this->db->table('clinic_subscriptions')->where('clinic_id', $clinic)->delete();
        }
        if ($state === 'missing' && $locale === 'ar') {
            $this->db->table('plans')->where('id', $this->plan)->update(['limits_json' => '{"users_max":-1}']);
        }
        $post($session)->assertRedirectTo(base_url($path));
        self::assertSame(lang('UI.clinicAdminCode_admin_restored', [], $locale), session()->getFlashdata('success'));
        self::assertSame(0, $this->db->transDepth);
        $after = $snapshot();
        $event = $this->assertAdminEvent($baseline, $after, $operator, 'clinic_admin_restored', $route, 'POST');
        self::assertSame([$clinic, $operator, $this->target, $manager],
            [$event['clinic_id'], $event['actor_user_id'], $event['target_user_id'], (int) $event['role_id']]);
        $this->assertAdminMetadata($event, $this->target, $profile ? 'Profile repair' : 'Restored via control plane UI');
        self::assertSame($baseline['settings'], $after['settings']);
        $this->assertAdministratorRows($baseline, $after, $this->target, [$this->target => $manager], $state);
        self::assertTrue($service->getClinicAdministrator($clinic)['is_healthy']);
        $check(true);
        if ($profile) {
            self::assertSame(0, $this->adminSurface($session, $path)->query($form)->length);
        } else {
            $this->administratorPage($session, 'replace');
        }
        $reader->close();
    }

    private function assertRestoreStanding(callable $deny): void
    {
        $plans = $this->db->table('plans');
        $plans->where('id', $this->plan)->update(['limits_json' => '{}']);
        $deny('plan_quota_exceeded');
        $plans->where('id', $this->plan)->update(['limits_json' => '{"users_max":-1}']);
        $subs = $this->db->table('clinic_subscriptions');
        $clinic = $this->clinicA;
        $active = ['clinic_id' => $clinic, 'plan_id' => $this->plan, 'status' => 'active',
            'start_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'end_at' => null];
        $subs->where('clinic_id', $clinic)->delete();
        $deny('subscription_inactive');
        foreach ([
            ['end_at' => gmdate('Y-m-d H:i:s', time() - 60)],
            ['start_at' => gmdate('Y-m-d H:i:s', time() + 3600)],
            ['status' => 'paused'], ['status' => 'canceled'], ['plan_id' => 0],
        ] as $override) {
            $subs->insert($override + $active);
            $deny('subscription_inactive');
            $subs->where('clinic_id', $clinic)->delete();
        }
        // A newer finite active row must not displace the newest open-ended paused row.
        $subs->insert($active);
        $subs->insert(['status' => 'paused'] + $active);
        $subs->insert(['end_at' => gmdate('Y-m-d H:i:s', time() + 3600)] + $active);
        $deny('subscription_inactive');
    }

    public static function restoreMembershipStates(): iterable
    {
        foreach (self::roleEditLocales() as [$locale]) {
            foreach (['active', 'inactive', 'missing'] as $state) {
                yield [$locale, $state];
            }
        }
    }

    #[DataProvider('restoreMembershipStates')]
    public function testRestoreSameNameClinics(string $locale, string $state): void
    {
        $operator = $this->platformOperator();
        $session = ['identity' => $this->prefix.'-operator@example.test', 'user_id' => $operator,
            'last_check' => time(), 'global_mode' => true, 'cp_ui_locale' => $locale];
        $name = str_repeat($locale === 'ar' ? 'ع' : 'A', 97).'<&>';
        $this->db->table('clinics')->whereIn('id', [$this->clinicA, $this->clinicB])->update(['name' => $name]);
        $this->prepareRestoreMembership($this->target, $state);
        $this->designateMember($this->target);
        $this->db->table('settings')->insert(['clinic_id' => $this->clinicB,
            'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $this->target, 'setting_type' => 'number']);
        $path = "/controlplane/users/$this->target";
        $profile = $this->adminSurface($session, $path);
        $action = base_url("$path/admin/restore");
        self::assertSame(2, $profile->query("//form[@action='$action']")->length);
        foreach ([$this->clinicA, $this->clinicB] as $id) {
            $label = "\u{2066}#$id\u{2069} · \u{2068}$name\u{2069}";
            $form = "//form[@action='$action' and input[@name='clinic_id' and @value='$id']]";
            self::assertSame(1, $profile->query($form)->length);
            $dialog = $profile->evaluate("string($form/ancestor::dialog/@id)");
            self::assertSame($label, trim($profile->evaluate("string(//*[@id='$dialog']//h2)")));
            self::assertStringContainsString($label, $profile->evaluate("string(//button[@data-dialog='$dialog'])"));
            $clinic = $this->adminSurface($session, "/controlplane/clinics/$id");
            self::assertStringContainsString($label, $clinic->evaluate("string(//button[@data-dialog='clinic-admin-restore'])"));
            $route = base_url("/controlplane/clinics/$id/admin/restore");
            self::assertSame($label, $clinic->evaluate("string(//form[@action='$route']/h3)"));
            self::assertSame((string) $this->target, $clinic->evaluate("string(//form[@action='$route']/input[@name='user_id']/@value)"));
            $admin = "//form[@action='$route']/*[@data-review-admin]";
            self::assertSame(lang('UI.clinicAdminRestoreBtn', [], $locale),
                $clinic->evaluate("string($admin/@data-review-admin)"));
            self::assertSame("\u{2066}#$this->target\u{2069} · \u{2068}Synthetic Fixture\u{2069}",
                trim($clinic->evaluate("string($admin)")));
        }

        // Render recovery after a durable repair removed the affected clinic's launcher.
        $service = new ClinicAdminLifecycleService();
        self::assertTrue($service->restoreAdministrator($this->clinicA, $this->target, $operator,
            expectedDesignatedAdminUserId: $this->target)['success']);
        $language = service('language');
        $previous = $language->getLocale();
        try {
            $language->setLocale($locale);
            $message = $service->formatLocalizedMessage(['code' => 'commit_uncertain', 'clinic_id' => $this->clinicA]);
        } finally {
            $language->setLocale($previous);
        }
        foreach ([$path, "/controlplane/clinics/$this->clinicA"] as $surface) {
            $page = $this->adminSurface(['error' => $message] + $session, $surface);
            $alert = trim($page->evaluate("string(//*[@role='alert' and contains(@class,'form-notice--error')])"));
            self::assertSame(lang('Studio.platformClinic', [], $locale) . " \u{2066}#$this->clinicA\u{2069} · "
                . lang('UI.clinicAdminCode_commit_uncertain', [], $locale), $alert);
            self::assertSame(0, $page->query("//button[@data-dialog='clinic-admin-restore']")->length);
            self::assertSame(0, $page->query("//form[@action='$action' and input[@name='clinic_id' and @value='$this->clinicA']]")->length);
        }
    }

    #[DataProvider('restoreMembershipStates')]
    public function testControlPlaneAdministratorDisabledRestore(string $locale, string $state): void
    {
        $clinic = $this->clinicA;
        $operator = $this->platformOperator();
        $disabled = $this->user('disabled', 0);
        $this->member($clinic, $disabled, $this->staffRole);
        $this->member($this->clinicB, $disabled, $this->staffRole);
        $this->prepareRestoreMembership($disabled, $state);
        $this->designateMember($disabled);
        $session = ['identity' => $this->prefix.'-operator@example.test', 'user_id' => $operator,
            'last_check' => time(), 'global_mode' => true, 'cp_ui_locale' => $locale];
        $reader = Database::connect('tests', false);
        $snapshot = fn() => $this->adminSnapshot($reader, $operator);
        $before = $snapshot();
        $page = $this->administratorPage($session, 'restore');
        $form = "//dialog[@id='clinic-admin-restore']/form";
        self::assertSame(1, $page->query("$form//button[@type='submit' and @disabled and not(@data-review-enable)]")->length);
        self::assertStringContainsString(lang('UI.clinicAdminAccountDeactivatedHelp', [], $locale), $page->evaluate("string($form)"));
        $baseline = $snapshot();
        $path = "/controlplane/clinics/$clinic";
        $this->assertAdminEvent($before, $baseline, $operator, 'surface_get', $path, 'GET');
        self::assertSame($before['members'], $baseline['members']);
        self::assertSame($before['settings'], $baseline['settings']);
        // Forge the disabled submission using the actual rendered hidden controls.
        $fields = [];
        foreach ($page->query("$form//input[@type='hidden']") as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertSame([(string) $disabled, (string) $disabled], [$fields['user_id'], $fields['expected_designated_admin_id']]);
        self::assertNotEmpty($fields[csrf_token()]);
        $this->withSession($session)->withHeaders(['Cookie' => config('Security')->cookieName.'='.$fields[csrf_token()]])
            ->post("$path/admin/restore", $fields)->assertRedirect();
        self::assertSame(lang('UI.clinicAdminCode_account_disabled', [], $locale), session()->getFlashdata('error'));
        self::assertSame(0, $this->db->transDepth);
        self::assertSame($baseline, $snapshot());

        $profile = "/controlplane/users/$disabled";
        $page = $this->adminSurface($session, $profile);
        self::assertSame(0, $page->query("//form[@action='".base_url("$profile/admin/restore")."']")->length);
        $after = $snapshot();
        $this->assertAdminEvent($baseline, $after, $operator, 'surface_get', $profile, 'GET');
        $token = $page->evaluate("string(//input[@name='".csrf_token()."']/@value)");
        self::assertNotEmpty($token);
        $this->withSession($session)->withHeaders(['Cookie' => config('Security')->cookieName.'='.$token])
            ->post("$profile/admin/restore", [csrf_token() => $token, 'clinic_id' => $clinic,
                'expected_designated_admin_id' => $disabled])->assertRedirect();
        self::assertSame(lang('UI.clinicAdminAccountDeactivatedHelp', [], $locale), session()->getFlashdata('error'));
        self::assertSame($after, $snapshot());
        $reader->close();
    }

    public static function administratorWrites(): array
    {
        return [['assign'], ['replace'], ['restore'], ['restore', 'inactive'], ['restore', 'missing']];
    }

    #[DataProvider('administratorWrites')]
    public function testAdministratorAuditRollback(string $operation, string $state = 'active'): void
    {
        $clinic = $this->clinicA;
        $operator = $this->platformOperator();
        $candidate = $this->user('candidate');
        $this->member($clinic, $candidate, $this->staffRole);
        $reader = Database::connect('tests', false);
        self::assertNotSame($this->db, $reader);
        $service = new class extends ClinicAdminLifecycleService {
            public function useAudit(ControlPlaneAuditService $audit): void
            {
                $this->auditService = $audit;
            }
        };
        $restore = $operation === 'restore';
        if ($restore) {
            $this->prepareRestoreMembership($candidate, $state);
            $this->designateMember($candidate);
        }
        $replace = $operation === 'replace';
        if ($replace) {
            self::assertTrue($service->assignAdministrator($clinic, $this->target, $operator)['success']);
        }
        $before = $this->adminSnapshot($reader, $operator);
        $audit = new class extends ControlPlaneAuditService {
            public \Closure $observe;

            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                parent::logEvent($eventType, $context, $failClosed);
                ($this->observe)($failClosed);
                throw new \RuntimeException('Synthetic failure after administrator audit insert');
            }
        };
        // Inspect outside the service catch block so it cannot swallow an assertion failure.
        $observed = null;
        $audit->observe = function (bool $strict) use (&$observed, $reader, $operator): void {
            $observed = [$strict, $this->db->transDepth, $this->adminSnapshot($this->db, $operator),
                $this->adminSnapshot($reader, $operator)];
        };
        $service->useAudit($audit);
        $result = match ($operation) {
            'restore' => $service->restoreAdministrator($clinic, $candidate, $operator, expectedDesignatedAdminUserId: $candidate),
            'replace' => $service->replaceAdministrator($clinic, $candidate, $operator, 'demote_to_staff', expectedCurrentAdminUserId: $this->target),
            'assign' => $service->assignAdministrator($clinic, $candidate, $operator),
        };
        self::assertFalse($result['success']);
        self::assertSame('system_error', $result['code']);
        self::assertNotNull($observed);
        [$strict, $depth, $pending, $visible] = $observed;
        self::assertTrue($strict);
        self::assertSame(1, $depth);
        self::assertSame($before, $visible);
        $type = $restore ? 'clinic_admin_restored' : ($replace ? 'clinic_admin_replaced' : 'clinic_admin_assigned');
        $event = $this->assertAdminEvent($before, $pending, $operator, $type, "/controlplane/clinics/$clinic/admin/$operation", 'POST');
        $manager = (int) $service->resolveAdminRole()['id'];
        self::assertSame([$clinic, $operator, $candidate, $manager], [$event['clinic_id'], $event['actor_user_id'],
            $event[$replace ? 'new_user_id' : 'target_user_id'], (int) $event['role_id']]);
        $this->assertAdminMetadata($event, $candidate, match ($operation) {
            'assign' => 'Assigned by control-plane operator',
            'replace' => 'Replaced by control-plane operator',
            'restore' => 'Restored by control-plane operator',
        });
        $roles = [$candidate => $manager];
        if ($replace) {
            self::assertSame([$this->target, 'demote_to_staff'], [$event['previous_user_id'], $event['previous_admin_action']]);
            $roles[$this->target] = (int) $service->resolveStaffRole()['id'];
        }
        if ($restore) {
            self::assertSame($before['settings'], $pending['settings']);
        }
        $this->assertAdministratorRows($before, $pending, $candidate, $roles, $state);
        self::assertSame(0, $this->db->transDepth);
        self::assertSame($before, $this->adminSnapshot($reader, $operator));
        self::assertSame($before, $this->adminSnapshot($this->db, $operator));
        $reader->close();
    }

    private function signedIn(int $user, int $clinic): array
    {
        $membership = $this->membership($clinic, $user);
        return [
            'identity' => $this->db->table('users')->where('id', $user)->get()->getRow('email'),
            'user_id' => $user, 'last_check' => time(), 'global_mode' => false,
            'active_clinic_id' => $clinic, 'active_clinic_role_id' => (int) $membership['role_id'],
            'active_clinic_membership_id' => (int) $membership['id'],
        ];
    }

    private function patientFixture(int $clinic): int
    {
        $this->db->table('patients')->insert(['clinic_id' => $clinic, 'patient_id' => bin2hex(random_bytes(9)),
            'first_name' => 'Synthetic' . bin2hex(random_bytes(5)), 'last_name' => 'Patient' . bin2hex(random_bytes(5)), 'gender' => 'other',
            'status' => 'active', 'created_by' => $this->target]);
        return (int) $this->db->insertID();
    }

    private function assertPatientAccess(array $snapshot, int $patient, ?string $denial = null, ?array $foreign = null): void
    {
        $row = fn() => $this->db->table('patients')->where('id', $patient)->get()->getRowArray();
        $before = $row();
        self::assertSame($snapshot['active_clinic_id'], (int) $before['clinic_id']);
        foreach (['/app-api/v1/patients/'.$patient, '/api/search/patients?q=Synthetic'] as $path) {
            $reply = $this->withSession($snapshot)->withHeaders([])->get($path);
            $reply->assertStatus(match ($denial) {
                null => 200, 'unauthenticated' => 401, default => 403,
            });
            self::assertFalse($reply->response()->hasHeader('Location'));
            $body = $reply->response()->getBody();
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if ($denial !== null) {
                self::assertSame($denial, $json['error']['code']);
                $this->assertPatientAbsent($before, $body);
            } elseif (str_starts_with($path, '/app-api/')) {
                $detail = $json['data']['patient'];
                self::assertSame($patient, $detail['id']);
                self::assertSame($before['patient_id'], $detail['patient_number']);
                self::assertSame($before['first_name'], $detail['first_name']);
                self::assertSame($before['last_name'], $detail['last_name']);
            } else {
                self::assertSame([$patient], array_map('intval', array_column($json['results'], 'id')));
                self::assertStringContainsString($before['last_name'], $json['results'][0]['text']);
            }
            $this->assertPatientAbsent($foreign, $body);
        }
        foreach (['/patients', '/patient/'.$patient] as $path) {
            $web = $this->withSession($snapshot)->withHeaders([])->get($path);
            $body = (string) $web->response()->getBody();
            $this->assertPatientAbsent($foreign, $body);
            if ($denial !== null) {
                $web->assertRedirectTo(site_url(match ($denial) {
                    'unauthenticated' => 'auth/login', 'tenant_context_forbidden' => 'clinic/select', default => '/',
                }));
                $this->assertPatientAbsent($before, $body);
                continue;
            }
            $web->assertStatus(200);
            if ($path === '/patients') {
                $dom = new \DOMDocument();
                $dom->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
                $config = json_decode($dom->getElementById('directory-config')->textContent, true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(base_url('patient/get-data'), $config['url']);
                $data = $this->withSession($snapshot)->withHeaders([])->get('/patient/get-data');
                $data->assertStatus(200);
                $payload = $data->response()->getBody();
                $this->assertPatientAbsent($foreign, $payload);
                $rows = json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['data'];
                self::assertSame([$patient], array_column($rows, 'id'));
                self::assertSame($before['patient_id'], $rows[0]['patient_id']);
                self::assertSame($before['first_name'].' '.$before['last_name'], $rows[0]['name']);
            } else {
                $locale = $snapshot['ui_locale'] ?? 'en';
                $dir = $locale === 'ar' ? 'rtl' : 'ltr';
                self::assertStringContainsString('<html lang="'.$locale.'" dir="'.$dir.'">', $body);
                self::assertStringContainsString('<h1>'.esc($before['first_name'].' '.$before['last_name']).'</h1>', $body);
                self::assertStringContainsString($before['patient_id'], $body);
            }
        }
        self::assertSame($before, $row());
        $this->login();
    }

    private function assertPatientAbsent(?array $patient, string $body): void
    {
        if ($patient !== null) {
            self::assertStringNotContainsString($patient['patient_id'], $body);
            self::assertStringNotContainsString($patient['first_name'], $body);
            self::assertStringNotContainsString($patient['last_name'], $body);
        }
    }

    public function testSignedInSharedMemberRoleAndDeparture(): void
    {
        $this->grantSearchPermissions();
        $a = $this->clinicA;
        $b = $this->clinicB;
        $permission = $this->db->table('permissions')->where(['module'=>'patients','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->staffRole, 'permission_id'=>$permission]);
        $restricted = $this->customRole('restricted', $a);
        $local = $this->signedIn($this->target, $a);
        $other = $this->signedIn($this->target, $b);
        $foreign = $this->membership($b, $this->target);
        $patient = $this->patientFixture($a);
        $control = $this->patientFixture($b);
        $local['ui_locale'] = 'en';
        $other['ui_locale'] = 'ar';
        $patients = fn() => $this->db->table('patients')->whereIn('id', [$patient, $control])
            ->orderBy('id')->get()->getResultArray();
        $original = $patients();
        $checkBoth = function (?string $denial = null) use ($patients, $original, $foreign, $b, $local, $other, $patient, $control) {
            self::assertSame($foreign, $this->membership($b, $this->target));
            self::assertSame($original, $patients());
            $this->assertPatientAccess($local, $patient, $denial, $original[1]);
            $this->assertPatientAccess($other, $control, null, $original[0]);
            self::assertSame($original, $patients());
        };
        $checkBoth();
        $this->withSession($local)->withHeaders([])->get('/api/v1/patients')->assertStatus(401);
        $this->login();
        $service = $this->service();
        self::assertTrue($service->replaceRole($a, $this->target, $restricted, $this->actor)['success']);
        $checkBoth('forbidden');
        self::assertTrue($service->replaceRole($a, $this->target, $this->staffRole, $this->actor)['success']);
        $checkBoth();
        $this->db->table('roles')->where('id', $this->staffRole)->update(['is_doctor'=>1]);
        self::assertFalse($service->manageDoctor($a, $this->target, $this->actor, 'disable', [])['success']);
        self::assertTrue($service->updateStatus($a, $this->target, 'inactive', $this->actor)['success']);
        $checkBoth('tenant_context_forbidden');
        $this->login();
        self::assertTrue($service->updateStatus($a, $this->target, 'active', $this->actor)['success']);
        $checkBoth();
        $this->login();
        self::assertTrue($service->removeMembership($a, $this->target, $this->actor)['success']);
        $checkBoth('tenant_context_forbidden');
        self::assertSame($foreign, $this->membership($b, $this->target));
    }

    public function testSignedInLocalDoctorSuspensionAndRecovery(): void
    {
        $this->grantSearchPermissions();
        $clinic = $this->clinicA;
        $doctor = $this->user('local');
        $this->db->table('roles')->where('id', $this->staffRole)->update(['is_doctor'=>1]);
        $permission = $this->db->table('permissions')->where(['module'=>'patients','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->staffRole, 'permission_id'=>$permission]);
        $this->member($clinic, $doctor, $this->staffRole);
        $patient = $this->patientFixture($clinic);
        $row = fn() => $this->db->table('patients')->where('id', $patient)->get()->getRowArray();
        $original = $row();
        $local = $this->signedIn($doctor, $clinic);
        $this->assertPatientAccess($local, $patient);
        $service = $this->service();
        self::assertTrue($service->manageDoctor($clinic, $doctor, $this->actor, 'disable', [])['success']);
        $this->assertPatientAccess($local, $patient, 'unauthenticated');
        self::assertSame($original, $row());
        self::assertNotNull((new \App\Services\ProviderDirectoryService())->findBookable($clinic, $doctor));
        $this->assertPatientAccess($this->signedIn($this->actor, $clinic), $patient);
        self::assertTrue($service->manageDoctor($clinic, $doctor, $this->actor, 'resume', [])['success']);
        $this->assertPatientAccess($this->signedIn($doctor, $clinic), $patient);
        self::assertSame($original, $row());
    }

    private function membershipAction(int $id, string $method, bool $allowed = true, bool $edit = false): array
    {
        $path = '/users/'.$id;
        $page = $this->page($path.($edit ? '/edit' : '?tab=profile'));
        $buttons = $page->query('//button[@data-management-action and @data-method="'.$method.'" and not(@disabled)]');
        self::assertSame(1, $buttons->length);
        $button = $buttons->item(0);
        self::assertSame(base_url($path.($method === 'POST' ? '/toggle-status' : '')), $button->getAttribute('data-url'));
        $token = $page->evaluate('string(//input[@name="'.csrf_token().'"]/@value)');
        self::assertNotEmpty($token);
        $body = '';
        if ($method === 'POST') {
            self::assertContains($button->getAttribute('data-status'), ['0', '1']);
            $body = json_encode(['status' => (int) $button->getAttribute('data-status')]);
        }
        return $this->sendMembershipAction($button, $token, $body, $allowed);
    }

    private function sendMembershipAction(\DOMElement $button, string $token, string $body, bool $allowed): array
    {
        $this->withBody($body);
        $reply = $this->withSession(session()->get())->withHeaders([
            'Cookie'=>config('Security')->cookieName.'='.$token, 'X-CSRF-TOKEN'=>$token, 'X-Requested-With'=>'XMLHttpRequest',
        ])->call($button->getAttribute('data-method'), parse_url($button->getAttribute('data-url'), PHP_URL_PATH));
        $this->withBody('');
        $reply->assertStatus($allowed ? 200 : 422);
        $body = json_decode($reply->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($allowed, $body['success']);
        return $body;
    }

    public function testPlatformStatusAuditFailure(): void
    {
        $operator = $this->platformOperator();
        session()->set(['global_mode' => true, 'user_id' => $operator]);
        session()->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
        $audit = new class extends ControlPlaneAuditService {
            public array $observed = [];

            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                $db = $this->getAuditModel()->db;
                $this->observed = [$eventType, $failClosed, $db->transDepth,
                    (int) $db->table('users')->where('id', $context['metadata']['target_user_id'])->get()->getRow('active'),
                    parent::logEvent($eventType, $context, $failClosed)];
                return false;
            }
        };
        $controller = new \App\Controllers\ControlPlane\Users();
        (new \ReflectionProperty($controller, 'auditService'))->setValue($controller, $audit);
        $reader = Database::connect('tests', false);
        try {
            $snapshot = fn() => [
                $reader->table('users')->where('id', $this->target)->get()->getRowArray(),
                $reader->table('control_plane_audits')->where('route', "/controlplane/users/$this->target/toggle-status")->get()->getResultArray(),
            ];
            $before = $snapshot();
            self::assertSame(1, (int) $before[0]['active']);
            $method = new \ReflectionMethod($controller, 'changeLoginStatus');
            self::assertFalse($method->invoke($controller, $this->target, 0, 'deactivated'));
            self::assertSame(['user_status_toggle', true, 1, 0, true], $audit->observed);
            self::assertSame(0, $audit->getAuditModel()->db->transDepth);
            self::assertSame($before, $snapshot());
        } finally {
            $reader->close();
        }
    }

    public static function doctorDepartures(): iterable
    {
        foreach (self::roleEditLocales() as [$locale]) {
            foreach ([null, 'POST', 'DELETE'] as $suspendedDeparture) {
                yield [$locale, $suspendedDeparture];
                if ($suspendedDeparture !== null) {
                    yield [$locale, $suspendedDeparture, true];
                }
            }
        }
    }

    #[DataProvider('doctorDepartures')]
    public function testDoctorLoginRosterQuotaAndDeparture(string $locale, ?string $suspendedDeparture, bool $profileOnly = false): void
    {
        session()->set('ui_locale', $locale);
        $this->grantUserView();
        $clinic = $this->clinicA;
        $db = $this->db;
        $db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{"users_max":3}']);
        $role = $this->systemRole('doctor');
        $create = $this->page('/users/create?from=doctors');
        $selector = '//form[.//input[@name="from" and @value="doctors"]]';
        self::assertSame(1, $create->query($selector.'//input[@name="with_login" and not(@checked)]')->length);
        self::assertSame(3, $create->query($selector.'//*[@data-login-fields]//input[@disabled]')->length);
        $values = ['first_name'=>'Local','last_name'=>'Doctor','phone'=>''];
        $hidden = ['from'=>'doctors'];
        if ($create->query($selector.'//select[@name="role"]')->length) {
            $values['role'] = (string)$role;
        } else {
            $hidden['role'] = (string)$role;
        }
        $created = $this->submit(...$this->submission($create, $selector, '/users/store', $values, $hidden));
        $created->assertStatus(302);
        $id = (int)$db->table('clinic_users')->where(['clinic_id'=>$clinic, 'role_id'=>$role])->get()->getRow('user_id');
        self::assertGreaterThan(0, $id);
        $this->users[] = $id;
        $created->assertRedirectTo(site_url('users/'.$id.'?tab=profile'));
        $path = '/users/'.$id;
        $profile = $path.'?tab=profile';
        $account = fn() => $db->table('users')->where('id', $id)->get()->getRowArray();
        $groups = fn() => $db->table('users_groups')->where('user_id', $id)->get()->getResultArray();
        $state = fn() => [$account(), $groups(), $this->membership($clinic, $id), $this->membership($clinic, $this->target), $this->auditCount()];
        $check = function (bool $bookable, bool $access) use ($id, $clinic, &$role): void {
            self::assertSame($bookable, (new \App\Services\ProviderDirectoryService())->findBookable($clinic, $id) !== null);
            self::assertSame($access ? $role : null, (new PermissionService())->getTenantRoleId($id, $clinic));
            self::assertSame($bookable ? 'active' : 'inactive', $this->membership($clinic, $id)['status']);
        };
        $foreign = $this->membership($this->clinicB, $this->target);
        $db->table('patients')->insert(['clinic_id'=>$clinic, 'patient_id'=>$this->prefix, 'first_name'=>'Synthetic',
            'last_name'=>'Patient', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $patient = (int)$db->insertID();
        $base = ['clinic_id'=>$clinic, 'patient_id'=>$patient, 'provider_user_id'=>$id, 'created_by'=>$this->actor];
        $db->table('appointments')->insert($base + ['appointment_id'=>$this->prefix, 'appointment_date'=>'2025-01-02',
            'appointment_time'=>'10:00', 'duration'=>30, 'appointment_type'=>'consultation', 'status'=>'completed', 'room_name_snapshot'=>'Original room']);
        $visit = (int)$db->insertID();
        $db->table('clinical_procedures')->insert($base + ['appointment_id'=>$visit, 'provider_type'=>'user',
            'provider_name_snapshot'=>'Original Doctor', 'procedure_name'=>'Synthetic history', 'status'=>'completed',
            'updated_by'=>$this->actor, 'status_changed_by'=>$this->actor]);
        $history = fn() => array_map(fn($table) => $db->table($table)->where('clinic_id', $clinic)->get()->getResultArray(),
            ['appointments', 'clinical_procedures']);
        $original = $history();
        self::assertSame('Original Doctor', $original[1][0]['provider_name_snapshot']);
        $check(true, false);
        self::assertSame([], $groups());
        foreach (['username','email','password'] as $field) {
            self::assertNull($account()[$field]);
        }
        $before = $state();
        self::assertSame('plan_quota_exceeded', $this->service()->createMemberWithIdentity($clinic, $this->newIdentity(), $this->staffRole, $this->actor)['code']);
        self::assertSame($before, $state());
        $noLogin = $account();
        self::assertSame('inactive', $this->membershipAction($id, 'POST', edit: true)['new_status']);
        $check(false, false);
        $db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{"users_max":2}']);
        $before = $state();
        self::assertSame(lang('UserRole.membershipQuotaExceeded', [], $locale),
            $this->membershipAction($id, 'POST', false, true)['message']);
        self::assertSame($before, $state());
        $db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{"users_max":3}']);
        self::assertSame('active', $this->membershipAction($id, 'POST', edit: true)['new_status']);
        $check(true, false);
        self::assertSame($noLogin, $account());
        self::assertSame([], $groups());
        self::assertSame($original, $history());
        $password = bin2hex(random_bytes(12));
        $credentials = ['email'=>$this->prefix.'-doctor@example.test', 'password'=>$password, 'password_confirm'=>$password];
        foreach (['grant','disable','resume'] as $intent) {
            $page = $this->page($profile);
            $fields = $this->submission($page, '//form[.//input[@name="doctor_action" and @value="'.$intent.'"]]',
                $path.'/doctor', $intent === 'grant' ? $credentials : [], ['doctor_action'=>$intent]);
            $reply = $this->submit(...$fields);
            $reply->assertRedirectTo(site_url($profile));
            $saved = $this->page($profile);
            self::assertSame(lang('DoctorScheduleSettings.doctorSaved', [], $locale), trim($saved->evaluate('string(//main//*[@role="status"]/p)')));
            $check(true, $intent !== 'disable');
            self::assertCount(1, $groups());
            self::assertSame($original, $history());
            $audit = $db->table('control_plane_audits')->where(['actor_user_id'=>$this->actor,'event_type'=>'doctor_'.$intent])->get()->getRowArray();
            self::assertSame($path.'/doctor', $audit['route']);
            $before = $state();
            $this->postWithCsrf($path.'/doctor', ['doctor_action'=>$intent] + ($intent === 'grant' ? $credentials : []))->assertStatus(302);
            self::assertNotEmpty(session('error'));
            self::assertSame($before, $state());
        }
        $identity = [$account(), $groups()];
        $before = $state();
        // An inert, non-digest fixture observes expiry inside the failed transaction.
        $db->table('api_tokens')->insert(['user_id'=>$id, 'token_hash'=>'fixture-'.$this->prefix, 'expires_at'=>null]);
        $expiry = fn() => $db->table('api_tokens')->where('user_id', $id)->get()->getResultArray();
        $initialExpiry = $expiry();
        self::assertCount(1, $initialExpiry);
        self::assertNull($initialExpiry[0]['expires_at']);
        $failedAudit = new class(new ControlPlaneAuditModel($db)) extends ControlPlaneAuditService {
            public array $events = [];
            public \Closure $expiry;
            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool
            {
                $this->events[] = [$eventType, $failClosed, ($this->expiry)()[0]['expires_at'] !== null];
                parent::logEvent($eventType, $context, $failClosed);
                return false;
            }
        };
        $failedAudit->expiry = $expiry;
        $service = new ClinicMembershipService(db: $db, auditService: $failedAudit);
        self::assertFalse($service->manageDoctor($clinic, $id, $this->actor, 'disable', [])['success']);
        self::assertSame([['doctor_disable', true, true]], $failedAudit->events);
        self::assertSame($initialExpiry, $expiry());
        self::assertSame($before, $state());
        self::assertFalse($service->removeMembership($clinic, $id, $this->actor)['success']);
        self::assertSame([['doctor_disable', true, true], ['clinic_member_status_update', true, false]], $failedAudit->events);
        self::assertSame($initialExpiry, $expiry());
        self::assertSame($before, $state());
        $check(true, true);
        if ($suspendedDeparture !== null) {
            if ($profileOnly) {
                $role = $this->staffRole;
                $db->table('clinic_users')->where(['clinic_id'=>$clinic, 'user_id'=>$id])->update(['role_id'=>$role]);
                self::assertNull((new \App\Services\ProviderDirectoryService($db))->findBookable($clinic, $id));
                $db->table('clinic_provider_profiles')->insert(['clinic_id'=>$clinic, 'user_id'=>$id, 'is_clinician'=>1]);
                $check(true, true);
            }
            $fields = $this->submission($this->page($profile), '//form[.//input[@name="doctor_action" and @value="disable"]]',
                $path.'/doctor', [], ['doctor_action'=>'disable']);
            $this->submit(...$fields)->assertRedirectTo(site_url($profile));
            $check(true, false);
            self::assertSame(0, (int) $account()['active']);
            self::assertNotNull($expiry()[0]['expires_at']);
            $auth = [$account(), $groups(), $expiry()];
            $this->membershipAction($id, $suspendedDeparture);
            $check(false, false);
            self::assertSame($auth, [$account(), $groups(), $expiry()]);
            $departed = $state();
            foreach ([$profile, $path.'/edit'] as $url) {
                $page = $this->page($url);
                $button = '//button[@data-management-action and @data-method="POST" and not(@disabled) and @aria-describedby="login-prerequisite"]';
                self::assertSame(lang('UserRole.returnDoctor', [], $locale), trim($page->evaluate("string($button)")));
                self::assertSame(lang('UserRole.rosterReturn', [], $locale),
                    trim($page->evaluate('string(//*[@id="login-prerequisite"])')));
                self::assertSame(0, $page->query('//input[@name="doctor_action" and @value="resume"]')->length);
            }
            $stale = $page->query($button)->item(0);
            self::assertSame('1', $stale->getAttribute('data-status'));
            $this->postWithCsrf($path.'/doctor', ['doctor_action'=>'resume'])->assertRedirectTo(site_url($profile));
            self::assertSame(lang('UserRole.membershipOperationDenied', [], $locale), session('error'));
            $db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{"users_max":2}']);
            self::assertSame(lang('UserRole.membershipQuotaExceeded', [], $locale), $this->membershipAction($id, 'POST', false)['message']);
            $db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{"users_max":3}']);
            self::assertFalse($service->updateStatus($clinic, $id, 'active', $this->actor)['success']);
            self::assertSame(['clinic_member_status_update', true, true], end($failedAudit->events));
            self::assertSame($departed, $state());
            self::assertSame('active', $this->membershipAction($id, 'POST', true, $suspendedDeparture === 'DELETE')['new_status']);
            $returned = $state();
            $this->sendMembershipAction($stale, csrf_hash(), '{"status":1}', true);
            $this->sendMembershipAction($stale, csrf_hash(), '', false);
            $this->sendMembershipAction($stale, csrf_hash(), '{"status":2}', false);
            self::assertSame($returned, $state());
            $check(true, false);
            self::assertSame($auth, [$account(), $groups(), $expiry()]);
            self::assertSame($original, $history());
            self::assertTrue($this->service()->manageDoctor($clinic, $id, $this->actor, 'resume', [])['success']);
            $check(true, true);
            self::assertTrue($this->service()->manageDoctor($clinic, $id, $this->actor, 'disable', [])['success']);
            $this->membershipAction($id, $suspendedDeparture);
            $tenant = session()->get();
            $operator = $this->platformOperator();
            $global = ['identity'=>$this->prefix.'-operator@example.test', 'user_id'=>$operator,
                'last_check'=>time(), 'global_mode'=>true, 'cp_ui_locale'=>$locale];
            foreach ([1, 0] as $active) {
                session()->set($global);
                session()->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
                $token = csrf_hash();
                $this->withSession(session()->get())->withHeaders([
                    'Cookie'=>config('Security')->cookieName.'='.$token, 'X-CSRF-TOKEN'=>$token,
                ])->post('/controlplane/users/'.$id.'/toggle-status', [csrf_token()=>$token])->assertStatus(302);
                self::assertSame($active, (int) $account()['active']);
            }
            session()->remove('global_mode');
            session()->set($tenant);
            self::assertFalse($this->service()->disabledHere($clinic, $id));
            self::assertSame('global_user_inactive', $this->service()->updateStatus($clinic, $id, 'active', $this->actor)['code']);
            foreach ([$profile, $path.'/edit'] as $url) {
                $page = $this->page($url);
                self::assertSame(1, $page->query('//button[@disabled and @aria-describedby="login-prerequisite"]')->length);
                self::assertSame(lang('UserRole.globallyDisabledWarning', [], $locale),
                    trim($page->evaluate('string(//*[@id="login-prerequisite"])')));
            }
            $check(false, false);
            self::assertSame($original, $history());
            return;
        }
        self::assertSame('inactive', $this->membershipAction($id, 'POST')['new_status']);
        $check(false, false);
        $peer = $this->user('peer');
        $this->member($clinic, $peer, $this->staffRole);
        $before = $state();
        self::assertSame(lang('UserRole.membershipQuotaExceeded', [], $locale), $this->membershipAction($id, 'POST', false)['message']);
        self::assertSame($before, $state());
        $check(false, false);
        $this->membershipAction($this->target, 'DELETE');
        self::assertNull((new PermissionService())->getTenantRoleId($this->target, $clinic));
        self::assertSame($this->staffRole, (new PermissionService())->getTenantRoleId($this->target, $this->clinicB));
        self::assertSame($foreign, $this->membership($this->clinicB, $this->target));
        self::assertSame('active', $this->membershipAction($id, 'POST')['new_status']);
        $check(true, true);
        $this->membershipAction($id, 'DELETE');
        $check(false, false);
        self::assertSame($identity, [$account(), $groups()]);
        self::assertSame($original, $history());
        self::assertSame(5, $db->table('control_plane_audits')->where(['actor_user_id'=>$this->actor,
            'event_type'=>'clinic_member_status_update', 'route'=>$path.'/status'])->countAllResults());
    }

    private function grantUserView(): void
    {
        $id = $this->db->table('permissions')->where(['module'=>'users', 'action'=>'view'])->get()->getRow('id');
        self::assertNotEmpty($id);
        $this->db->table('role_permissions')->insert(['role_id'=>$this->actorRole, 'permission_id'=>$id, 'granted'=>1]);
    }

    private function page(string $path): \DOMXPath
    {
        $response = $this->withSession()->withHeaders([])->get($path);
        $response->assertStatus(200);
        self::assertSame($this->actor, (int) session('user_id'));
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $response->response()->getBody());
        return new \DOMXPath($dom);
    }

    // These forms have one unnamed submitter, hidden inputs and single-value fields.
    private function submission(\DOMXPath $page, string $selector, string $path, array $values, array $hidden = []): array
    {
        $forms = $page->query($selector);
        self::assertSame(1, $forms->length);
        $form = $forms->item(0);
        $admin = str_contains($path, '/admin/');
        self::assertSame($admin ? 'dialog' : 'post', strtolower($form->getAttribute('method')));
        self::assertSame(base_url($path), $form->getAttribute('action'));
        if ($admin) {
            self::assertSame(1, $page->query('.//button[@type="submit" and @disabled and @data-review-enable]', $form)->length);
            self::assertSame(lang('UI.adminReviewUnavailable', [], $page->evaluate('string(/html/@lang)')),
                trim($page->evaluate('string(.//*[@data-review-unavailable and @role="status"])', $form)));
        } else {
            self::assertSame(1, $page->query('.//button[@type="submit" and not(@disabled or @name or ancestor::fieldset[@disabled])]', $form)->length);
        }
        $data = [];
        foreach ($page->query('.//*[@name]', $form) as $control) {
            $name = $control->getAttribute('name');
            if (($hidden['from'] ?? null) === 'doctors' && ($name === 'with_login'
                || ($control->hasAttribute('disabled') && in_array($name, ['email','password','password_confirm'], true)))) {
                continue;
            }
            if ($control->getAttribute('type') === 'radio') {
                self::assertArrayHasKey($name, $values);
                if ($control->getAttribute('value') !== $values[$name]) {
                    continue;
                }
                self::assertArrayNotHasKey($name, $data);
                self::assertFalse($page->evaluate('boolean(@disabled or ancestor::fieldset[@disabled] or @form)', $control));
                $data[$name] = $control->getAttribute('value');
                continue;
            }
            self::assertArrayNotHasKey($name, $data);
            self::assertFalse($page->evaluate('boolean(@disabled or ancestor::fieldset[@disabled] or @form)', $control));
            if ($control->getAttribute('type') === 'hidden') {
                $data[$name] = $control->getAttribute('value');
                continue;
            }
            self::assertArrayHasKey($name, $values);
            self::assertSame(!in_array($name, ['phone', 'reason'], true), $control->hasAttribute('required'));
            if ($control->tagName === 'select') {
                self::assertFalse($control->hasAttribute('multiple'));
                $options = $page->query('.//option[not(@disabled or ancestor::optgroup[@disabled])]', $control);
                $matches = [];
                foreach ($options as $option) {
                    if ($option->getAttribute('value') === $values[$name]) {
                        $matches[] = $option->getAttribute('value');
                    }
                }
                self::assertCount(1, $matches);
                $data[$name] = $matches[0];
            } else {
                self::assertSame('input', $control->tagName);
                self::assertContains($control->getAttribute('type'), ['email', 'password', 'text', 'tel']);
                $data[$name] = $values[$name];
            }
        }
        $token = csrf_token();
        self::assertEqualsCanonicalizing([$token, ...array_keys($values), ...array_keys($hidden)], array_keys($data));
        self::assertNotEmpty($data[$token]);
        foreach ($values + $hidden as $name => $value) {
            self::assertSame($value, $data[$name]);
        }
        return [parse_url($form->getAttribute('action'), PHP_URL_PATH), $data];
    }

    private function submit(string $path, array $data)
    {
        return $this->withSession(session()->get())->withHeaders([
            'Cookie' => config('Security')->cookieName . '=' . $data[csrf_token()],
        ])->post($path, $data);
    }

    #[DataProvider('roleEditLocales')]
    public function testClinicRoleEditOnlyRedirect(string $locale): void
    {
        session()->set('ui_locale', $locale);
        $path = '/users/' . $this->target;
        $role = $this->customRole('editor', $this->clinicA);
        $edit = $this->db->table('permissions')->where(['module'=>'users','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->where('role_id', $this->actorRole)->where('permission_id !=', $edit)->delete();
        foreach (['create','delete','view'] as $action) {
            self::assertFalse((new PermissionService())->hasPermission($this->actor, 'users', $action));
        }
        foreach ([null, '/users', $path] as $previous) {
            session()->remove('nav_trail');
            if ($previous !== null) {
                (new \App\Services\NavigationService())->push('Users', base_url($previous));
                $this->withSession()->withHeaders([])->get($previous)->assertRedirectTo(site_url('/'));
            }
            $form = $this->roleEditForm($path, $locale, [], $role);
            foreach (['page-title-row', 'form-actions'] as $section) {
                $href = $form->evaluate('string(//main//*[@class="'.$section.'"]/a/@href)');
                self::assertSame(base_url('profile'), $href);
            }
            $this->page('/profile');
        }
        $response = $this->submit(...$this->submission($form, '//form[.//select[@name="role"]]', $path.'/update', ['role'=>(string)$role]));
        self::assertSame($role, (int)$this->membership($this->clinicA, $this->target)['role_id']);
        $saved = $this->confirmation($response, $locale);
        self::assertSame((string)$role, $saved->evaluate('string(//select[@name="role"]/option[@selected]/@value)'));
        $response->assertRedirectTo(site_url($path.'/edit'));
    }

    private function confirmation($response, string $locale): \DOMXPath
    {
        $response->assertStatus(302);
        $page = $this->page(parse_url($response->getRedirectUrl(), PHP_URL_PATH));
        self::assertSame(lang('UserRole.membershipSaved', [], $locale), trim($page->evaluate('string(//main//*[@role="status"]/p)')));
        return $page;
    }

    public static function roleEditLocales(): array
    {
        return [['en'], ['ar']];
    }

    #[DataProvider('roleEditLocales')]
    public function testClinicRoleEditRecoveryAndReopen(string $locale): void
    {
        session()->set('ui_locale', $locale);
        $this->grantUserView();
        $role = $this->customRole('editor', $this->clinicA);
        $inactive = $this->customRole('inactive', $this->clinicA);
        $this->db->table('roles')->where('id', $inactive)->update(['is_active' => 0]);
        $excluded = [$this->customRole('foreign', $this->clinicB), $inactive, $this->systemRole('super_admin')];
        foreach (['edit' => 1, 'delete' => 0] as $action => $grant) {
            $id = $this->db->table('permissions')->where(['module' => 'users', 'action' => $action])->get()->getRow('id');
            $this->db->table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id, 'granted' => $grant]);
        }
        $peer = $this->user('peer');
        $this->member($this->clinicA, $peer, $this->staffRole);
        $snapshot = fn() => [
            $this->membership($this->clinicA, $peer),
            $this->membership($this->clinicA, $this->actor),
            $this->membership($this->clinicB, $this->target),
            hash('sha256', serialize($this->db->table('users')->where('id', $this->target)->get()->getRowArray())),
            $this->db->table('user_roles')->where('user_id', $this->target)->get()->getResultArray(),
            $this->db->table('role_permissions')->where('role_id', $role)->orderBy('permission_id')->get()->getResultArray(),
        ];
        $before = $snapshot();
        $original = $this->membership($this->clinicA, $this->target);
        $path = '/users/' . $this->target;
        $permissions = new PermissionService();
        self::assertFalse($permissions->hasPermission($this->target, 'users', 'edit'));
        $form = $this->roleEditForm($path, $locale, $excluded, $role);
        self::assertSame((string) $this->staffRole, $form->evaluate('string(//select[@name="role"]/option[@selected]/@value)'));
        $fields = fn($page) => $this->submission($page, '//form[.//select[@name="role"]]', $path.'/update', ['role'=>(string)$role]);
        [$update, $data] = $fields($form);
        self::assertSame($path . '/update', $update);

        $this->submit($update, $data + ['first_name' => 'Changed'])->assertStatus(302);
        self::assertSame($original, $this->membership($this->clinicA, $this->target));
        self::assertSame($before, $snapshot());
        self::assertSame(0, $this->auditCount());

        $form = $this->roleEditForm($path, $locale, $excluded, $role);
        foreach (['', ...$excluded] as $invalid) {
            [$update, $data] = $fields($form);
            $data['role'] = (string) $invalid; // Deliberate server-side validation probe.
            session()->set('_ci_previous_url', site_url($path . '/edit'));
            $this->submit($update, $data)->assertRedirectTo(site_url($path . '/edit'));
            $form = $this->roleEditForm($path, $locale, $excluded, $role);
            self::assertSame(1, $form->query('//select[@name="role" and @aria-invalid="true" and @aria-describedby="role-error"]')->length);
            $error = trim($form->evaluate('string(//*[@id="role-error"])'));
            self::assertNotSame('', $error);
            if ($invalid !== '') {
                self::assertSame(lang('UserRole.membershipInvalidRole', [], $locale), $error);
            }
            self::assertSame($original, $this->membership($this->clinicA, $this->target));
            self::assertSame(0, $this->auditCount());
            self::assertSame($before, $snapshot());
        }

        $response = $this->submit(...$fields($form));
        $response->assertRedirectTo(site_url($path));
        $detail = $this->confirmation($response, $locale);
        $form = $this->roleEditForm($path, $locale, $excluded, $role);
        self::assertSame((string) $role, $form->evaluate('string(//select[@name="role"]/option[@selected]/@value)'));
        self::assertSame(0, $form->query('//*[@id="role-error"]')->length);
        $saved = $this->membership($this->clinicA, $this->target);
        self::assertSame($original['id'], $saved['id']);
        self::assertSame('active', $saved['status']);
        self::assertSame($role, (int) $saved['role_id']);
        self::assertSame($before, $snapshot());
        self::assertSame(1, $this->auditCount());
        $audit = $this->db->table('control_plane_audits')->where('actor_user_id', $this->actor)->get()->getRowArray();
        self::assertSame('clinic_member_role_update', $audit['event_type']);
        $metadata = json_decode($audit['metadata_json'], true, 512, JSON_THROW_ON_ERROR);
        foreach (['target_user_id' => $this->target, 'clinic_id' => $this->clinicA,
            'previous_role_id' => $this->staffRole, 'new_role_id' => $role] as $key => $value) {
            self::assertSame($value, $metadata[$key]);
        }
        foreach (['edit' => true, 'update' => true, 'delete' => false, 'create' => false] as $action => $expected) {
            self::assertSame($expected, $permissions->hasPermission($this->target, 'users', $action));
        }
        self::assertFalse($permissions->hasPermission($peer, 'users', 'edit'));
        session()->set('active_clinic_id', $this->clinicB);
        self::assertFalse($permissions->hasPermission($this->target, 'users', 'edit'));
        session()->set('active_clinic_id', $this->clinicA);
        $inline = '//form[@data-staff-role]';
        self::assertSame((string)$role, $detail->evaluate('string('.$inline.'//option[@selected]/@value)'));
        session()->remove('success');
        $reply = $this->submit(...$this->submission($detail, $inline, $path.'/inline-update-role', ['role_id'=>(string)$this->staffRole]));
        $reply->assertStatus(200);
        $json = json_decode($reply->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($json['success']);
        self::assertSame(lang('UserRole.membershipSaved', [], $locale), $json['message']);
        $reloaded = $this->page($path);
        self::assertSame($json['message'], trim($reloaded->evaluate('string(//main//*[@role="status"]/p)')));
        self::assertSame((string)$this->staffRole, $reloaded->evaluate('string('.$inline.'//option[@selected]/@value)'));
        self::assertSame(2, $this->auditCount());
        self::assertSame($before, $snapshot());
        self::assertFalse((new PermissionService())->hasPermission($this->target, 'users', 'edit'));
    }

    private function roleEditForm(string $path, string $locale, array $excluded, int $role): \DOMXPath
    {
        // Carry redirect flash data as well as ordinary session values.
        $response = $this->withSession()->withHeaders([])->get($path . '/edit');
        $response->assertStatus(200);
        $html = $response->response()->getBody();
        self::assertStringContainsString(lang('Studio.sharedAccountReadOnly', [], $locale), html_entity_decode($html));
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@method="POST" and .//select[@name="role" and @required]]')->item(0);
        self::assertNotNull($form);
        self::assertSame($locale === 'ar' ? 'rtl' : 'ltr', $xpath->evaluate('string(/html/@dir)'));
        $this->submission($xpath, '//form[.//select[@name="role"]]', $path.'/update', ['role'=>(string)$role]);
        self::assertSame(1, $xpath->query('.//button[@type="submit" and not(@disabled)]', $form)->length);
        self::assertSame(1, $xpath->query('.//select[@name="role"]/option[@value="' . $role . '"]', $form)->length);
        foreach ($excluded as $id) {
            self::assertSame(0, $xpath->query('.//select[@name="role"]/option[@value="' . $id . '"]', $form)->length);
        }
        return $xpath;
    }

    public function testUserManagementRendersMembershipOnlyFormsInEnglishAndArabic(): void
    {
        $this->grantSearchPermissions();
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->target)->update(['status' => 'inactive']);
        foreach (['en', 'ar'] as $locale) {
            $this->login();
            session()->set('ui_locale', $locale);
            $edit = $this->withSession(session()->get())->withHeaders([])->get('/users/' . $this->target . '/edit');
            $edit->assertStatus(200);
            $html = $edit->response()->getBody();
            $dom = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
            $xpath = new \DOMXPath($dom);
            $form = $xpath->query('//form[contains(@action,"/users/' . $this->target . '/update")]')->item(0);
            $this->assertNotNull($form);
            $this->assertSame(1, $xpath->query('.//select[@name="role"]', $form)->length);
            $this->assertSame(0, $xpath->query('.//*[@name="password" or @name="email" or @name="first_name" or @name="status"]', $form)->length);
            $this->assertStringContainsString(lang('Studio.sharedAccountReadOnly', [], $locale), html_entity_decode($html));
            $show = $this->withSession(session()->get())->get('/users/' . $this->target);
            $show->assertStatus(200);
            $showHtml = $show->response()->getBody();
            $this->assertStringNotContainsString('id="inlinePasswordForm"', $showHtml);
            $this->assertStringNotContainsString('/inline-reset-password', $showHtml);
            $this->assertStringContainsString(lang('UserRole.removeClinicAccess', [], $locale), html_entity_decode($showHtml));
            $list = $this->withSession(session()->get())->get('/users');
            $list->assertStatus(200);
            @$dom->loadHTML('<?xml encoding="UTF-8">' . $list->response()->getBody());
            $rows = new \DOMXPath($dom);
            $targetRow = '//tr[.//span[normalize-space(.)="' . $this->prefix . '-target@example.test"]]';
            self::assertSame(lang('UserRole.inactiveMembership', [], $locale),
                trim($rows->evaluate('string(' . $targetRow . '//span[@class="staff-badge inactive"])')));
            $this->assertStringContainsString('const allowExistingLink = false;', $list->response()->getBody());
            $this->assertStringContainsString(json_encode(lang('UserRole.existingAccountRestricted', [], $locale), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), $list->response()->getBody());
            foreach ([$html, $showHtml, $list->response()->getBody()] as $rendered) {
                preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>(.*?)<\/script>/is', $rendered, $scripts);
                foreach ($scripts[1] as $js) {
                    $file = WRITEPATH . 'rendered-user-script.js';
                    file_put_contents($file, $js);
                    $output = [];
                    exec('node --check ' . escapeshellarg($file) . ' 2>&1', $output, $status);
                    $this->assertSame(0, $status, implode("\n", $output));
                }
            }
        }
    }

    private function grantSearchPermissions(): void
    {
        foreach (['users', 'patients', 'examinations', 'treatments', 'inventory', 'prescriptions'] as $module) {
            $permission = $this->db->table('permissions')->where('module', $module)->where('action', 'view')->get()->getRowArray();
            if (!$permission) {
                $this->db->table('permissions')->insert(['module' => $module, 'action' => 'view', 'name' => 'View ' . $module]);
                $id = (int) $this->db->insertID();
            } else { $id = (int) $permission['id']; }
            if (!$this->db->table('role_permissions')->where('role_id', $this->actorRole)->where('permission_id', $id)->countAllResults()) {
                $this->db->table('role_permissions')->insert(['role_id' => $this->actorRole, 'permission_id' => $id]);
            }
        }
    }

    private function postWithCsrf(string $path, array $data)
    {
        $this->assertTrue((new PermissionService())->hasPermission($this->actor, 'users', 'edit'), 'Actor edit authority before route call.');
        $security = service('security');
        $config = config('Security');
        $hash = (string) $security->getHash();
        return $this->withSession(session()->get())->withHeaders([
            'Cookie' => $config->cookieName . '=' . $hash, 'X-CSRF-TOKEN' => $hash,
        ])->post($path, array_merge($data, [$config->tokenName => $hash]));
    }

    private function service(): ClinicMembershipService { return new ClinicMembershipService(db: $this->db); }
    private function login(): void
    {
        session()->remove(['is_impersonating', 'impersonated_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
        session()->set(['identity' => $this->prefix . '-actor@example.test', 'user_id' => $this->actor,
            'last_check' => time(), 'global_mode' => false, 'active_clinic_id' => $this->clinicA]);
    }
    private function newIdentity(): array
    {
        return ['email' => $this->prefix . '-new@example.test', 'password' => 'Synthetic-password-42', 'first_name' => 'Synthetic', 'last_name' => 'New'];
    }
    private function createdIdentity(): ?array { return $this->db->table('users')->where('email', $this->prefix . '-new@example.test')->get()->getRowArray(); }
    private function auditCount(): int { return $this->db->table('control_plane_audits')->where('actor_user_id', $this->actor)->countAllResults(); }
    private function membership(int $clinic, int $user): array { return $this->db->table('clinic_users')->where('clinic_id', $clinic)->where('user_id', $user)->get()->getRowArray(); }
    private function user(string $name, int $active = 1): int
    {
        static $fixturePassword;
        $this->db->table('users')->insert(['ip_address' => '127.0.0.1', 'username' => $this->prefix . '-' . $name,
            'email' => $this->prefix . '-' . $name . '@example.test', 'password' => $fixturePassword ??= password_hash('Synthetic-password-42', PASSWORD_BCRYPT),
            'first_name' => 'Synthetic', 'last_name' => 'Fixture', 'active' => $active, 'created_on' => time()]);
        return (int) $this->db->insertID();
    }
    private function clinic(string $suffix): int
    {
        $this->db->table('clinics')->insert(['name' => $this->prefix . '-' . $suffix, 'slug' => $this->prefix . '-' . $suffix,
            'uuid' => bin2hex(random_bytes(16)), 'status' => 'active']);
        return (int) $this->db->insertID();
    }
    private function customRole(string $name, ?int $clinic): int
    {
        $this->db->table('roles')->insert(['name' => $this->prefix . '-' . $name, 'slug' => $this->prefix . '-' . $name,
            'clinic_id' => $clinic, 'created_by' => $this->actor, 'is_active' => 1, 'is_system' => 0]);
        return (int) $this->db->insertID();
    }
    private function member(int $clinic, int $user, int $role): void
    {
        $this->db->table('clinic_users')->insert(['clinic_id' => $clinic, 'user_id' => $user, 'role_id' => $role, 'status' => 'active']);
    }
    private function systemRole(string $slug): int
    {
        $row = $this->db->table('roles')->where('slug', $slug)->where('clinic_id', null)->get()->getRowArray();
        $this->assertNotEmpty($row);
        return (int) $row['id'];
    }
}
