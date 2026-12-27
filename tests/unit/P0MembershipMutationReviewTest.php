<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Models\ClinicUserModel;
use App\Models\ControlPlaneAuditModel;
use App\Models\IonAuthModel;
use App\Services\ClinicAdminLifecycleService;
use App\Services\ClinicMembershipService;
use App\Services\MembershipReview;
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
            'active_clinic_membership_id', 'cp_ui_locale', 'ui_locale', 'global_mode', 'is_impersonating', 'impersonated_clinic_id', 'impersonation_visit']);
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
        $this->assertTrue($service->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->actorRole))['success']);
        $this->assertTrue((new PermissionService())->hasPermission($this->target, 'users', 'edit'));
        $this->assertTrue($service->replaceRole($this->clinicA, $this->target, $this->staffRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->staffRole))['success']);
        $this->assertFalse((new PermissionService())->hasPermission($this->target, 'users', 'edit'));
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicB, $this->target)['role_id']);
        $this->assertSame(1, $this->db->table('user_roles')->where('id', $grantId)->where('is_active', 1)->countAllResults());
    }

    public function testClinicRemovalPreservesGlobalAccountAndOtherMembershipAndCannotReactivateDisabledIdentity(): void
    {
        $service = $this->service();
        $this->assertTrue($service->removeMembership($this->clinicA, $this->target, $this->actor, $this->membershipRevision($this->clinicA, $this->target))['success']);
        $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
        $this->assertSame('active', $this->membership($this->clinicB, $this->target)['status']);
        $this->assertSame(1, (int) $this->db->table('users')->where('id', $this->target)->get()->getRowArray()['active']);
        $this->db->table('users')->where('id', $this->target)->update(['active' => 0]);
        $edit = $this->page('/users/'.$this->target.'/edit');
        self::assertSame(1, $edit->query('//button[@data-management-action and @data-method="POST" and @disabled]')->length);
        $result = $service->updateStatus($this->clinicA, $this->target, 'active', $this->actor, $this->membershipRevision($this->clinicA, $this->target));
        $this->assertFalse($result['success']);
        $this->assertSame('global_user_inactive', $result['code']);
        $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
    }

    public function testMissingMismatchedAndWrongClinicActorsCannotMutate(): void
    {
        $before = $this->membership($this->clinicA, $this->target);
        session()->remove(['identity', 'user_id']);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->actorRole))['success']);
        $this->login();
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->target, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->actorRole))['success']);
        session()->set('active_clinic_id', $this->clinicB);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->actorRole))['success']);
        $this->assertSame($before, $this->membership($this->clinicA, $this->target));
        $this->assertSame(0, $this->auditCount());
    }

    public function testStaleApiContextCannotAuthorizeWebMembershipWrites(): void
    {
        ApiRuntimeContext::setUserId($this->actor);
        ApiRuntimeContext::setClinicId($this->clinicA);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->actorRole))['success']);
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicA, $this->target)['role_id']);
    }

    public function testNestedTransactionIsRejectedWithoutCommittingOrRollingBackCaller(): void
    {
        $this->db->transBegin();
        $result = $this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->actorRole));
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
        $result = $this->service()->replaceRole($this->clinicA, $this->target, $this->staffRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->staffRole));
        $this->assertFalse($result['success']);
        $this->assertSame('cannot_demote_last_admin', $result['code']);
        $before = $this->membership($this->clinicA, $this->target);
        self::assertFalse($this->service()->removeMembership($this->clinicA, $this->target, $this->actor, $this->membershipRevision($this->clinicA, $this->target))['success']);
        self::assertSame($before, $this->membership($this->clinicA, $this->target));
        $this->db->table('users')->where('id', $disabled)->update(['active' => 1]);
        $this->db->table('settings')->insert(['clinic_id' => $this->clinicA, 'setting_key' => ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $this->target, 'setting_type' => 'number']);
        $result = $this->service()->replaceRole($this->clinicA, $this->target, $this->staffRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->staffRole));
        $this->assertFalse($result['success']);
        $this->assertSame('cannot_demote_designated_admin', $result['code']);
        self::assertSame('cannot_deactivate_designated_admin', $this->service()->removeMembership($this->clinicA, $this->target, $this->actor, $this->membershipRevision($this->clinicA, $this->target))['code']);
        self::assertSame($before, $this->membership($this->clinicA, $this->target));
        self::assertSame(0, $this->auditCount());
        $this->assertSame($manager, (int) $this->membership($this->clinicA, $this->target)['role_id']);
    }

    public function testGenuinePlatformTargetIsProtected(): void
    {
        $this->db->table('user_roles')->insert(['user_id' => $this->target, 'role_id' => $this->systemRole('super_admin'), 'assigned_by' => $this->actor, 'is_active' => 1]);
        $result = $this->service()->updateStatus($this->clinicA, $this->target, 'inactive', $this->actor, $this->membershipRevision($this->clinicA, $this->target));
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
        $this->assertTrue($this->service()->updateStatus($this->clinicA, $this->target, 'active', $this->actor, $this->membershipRevision($this->clinicA, $this->target))['success']);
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
                yield 'replacement waits for suspension' => [$operation, true, 'suspension'];
                yield 'replacement after suspension rollback' => [$operation, false, 'suspension'];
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
        $waitingReview = $service->reviewAdministrator($clinic, $waiting);
        $firstReview = $service->reviewAdministrator($clinic, $candidate);
        $first = new \Fiber(fn() => $replace
            ? $service->replaceAdministrator($clinic, $candidate, $operator, 'keep_role', 'first', $this->target, revision: $firstReview)
            : $service->assignAdministrator($clinic, $candidate, $operator, 'first', revision: $firstReview));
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
                    'suspension' => $this->db->table('clinics')->where('id', $clinic)->update(['status' => 'suspended']),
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
            fwrite($pipes[0], json_encode([$operation, $clinic, $waiting, $second, $this->target, $waitingReview])."\n");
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
                self::assertStringStartsWith('SELECT id, active, email, username, first_name, last_name FROM users', (string) $sql);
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
                'suspension' => 'stale_state',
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
            for ($lock = 1; $lock <= ['assign' => 9, 'replace' => 11, 'restore' => 12][$operation]; $lock++) {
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
            $setup = new ClinicAdminLifecycleService();
            self::assertTrue($setup->assignAdministrator($this->clinicA, $candidate, $operator,
                revision: $setup->reviewAdministrator($this->clinicA, $candidate))['success']);
            $candidate = $this->user('replacement');
            $this->member($this->clinicA, $candidate, $this->staffRole);
        } elseif ($denied) {
            $this->designateMember($candidate);
        }
        $before = $this->adminSnapshot($this->db, $operator);
        $revision = (new ClinicAdminLifecycleService())->reviewAdministrator($this->clinicA, $candidate);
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
                'assign' => $service->assignAdministrator($this->clinicA, $candidate, $operator, revision: $revision),
                'replace' => $service->replaceAdministrator($this->clinicA, $candidate, $operator,
                    'demote_to_staff', expectedCurrentAdminUserId: $expectedId, revision: $revision),
                'restore' => $service->restoreAdministrator($this->clinicA, $candidate, $operator,
                    expectedDesignatedAdminUserId: $expectedId, revision: $revision),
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
                    'roles', 'role_permissions', 'user_roles', 'user_roles'];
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
        $denied = $this->service()->addExistingUserMembership($this->clinicA, $invitee, $this->staffRole, $this->actor, MembershipReview::absent($this->clinicA, $invitee), $this->roleReview($this->staffRole));
        $this->assertFalse($denied['success']);
        $this->db->table('user_roles')->insert(['user_id' => $this->actor, 'role_id' => $this->systemRole('super_admin'), 'assigned_by' => $this->actor, 'is_active' => 1]);
        session()->set('global_mode', true);
        session()->remove('active_clinic_id');
        $result = $this->service()->addExistingUserMembership($this->clinicA, $invitee, $this->staffRole, $this->actor, MembershipReview::absent($this->clinicA, $invitee), $this->roleReview($this->staffRole));
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame($before, $this->db->table('users')->where('id', $invitee)->get()->getRowArray());
        $this->assertSame($this->staffRole, (int) $this->membership($this->clinicA, $invitee)['role_id']);
    }

    public function testValidatedWebImpersonationWorksButForgedFlagsDoNotAuthorizeMutation(): void
    {
        session()->set(['is_impersonating' => true, 'impersonated_clinic_id' => $this->clinicA]);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->actorRole))['success']);
        $this->db->table('user_roles')->insert(['user_id' => $this->actor, 'role_id' => $this->systemRole('super_admin'), 'assigned_by' => $this->actor, 'is_active' => 1]);
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->actor)->delete();
        $this->assertFalse($this->service()->authorizeActor($this->clinicA, $this->actor, 'edit')['authorized']);
        session()->set('impersonation_visit', \App\Libraries\ImpersonationVisit::create($this->actor, $this->clinicA));
        $result = $this->service()->replaceRole($this->clinicA, $this->target, $this->actorRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->actorRole));
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame($this->actorRole, (int) $this->membership($this->clinicA, $this->target)['role_id']);
        session()->set('impersonated_clinic_id', $this->clinicB);
        $this->assertFalse($this->service()->replaceRole($this->clinicA, $this->target, $this->staffRole, $this->actor, $this->membershipRevision($this->clinicA, $this->target), $this->roleReview($this->staffRole))['success']);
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
        self::assertSame('cannot_deactivate_self', $service->updateStatus($this->clinicA, $this->actor, 'inactive', $this->actor, $this->membershipRevision($this->clinicA, $this->actor))['code']);
        self::assertSame('cannot_deactivate_self', $service->removeMembership($this->clinicA, $this->actor, $this->actor, $this->membershipRevision($this->clinicA, $this->actor))['code']);
        self::assertTrue($service->updateStatus($this->clinicA, $this->actor, 'active', $this->actor, $this->membershipRevision($this->clinicA, $this->actor))['success']);
        $show = $this->withSession(session()->get())->get($path);
        $show->assertStatus(200);
        self::assertStringNotContainsString('id="staff-role-dialog"', $show->response()->getBody());
        $this->withSession(session()->get())->get($path . '/edit')->assertRedirectTo(site_url('profile'));
        $revision = $this->page('/profile')->evaluate('string(//input[@name="record_revision"]/@value)');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
        $this->postWithCsrf('/profile/update', [
            'record_revision'=>$revision,
            'first_name'=>'Updated', 'last_name'=>'Fixture', 'email'=>$this->prefix.'-actor@example.test', 'phone'=>'',
        ])->assertRedirectTo(site_url('profile'));
        self::assertSame('Updated', $this->db->table('users')->where('id',$this->actor)->get()->getRow('first_name'));
        $this->postWithCsrf($path . '/inline-update-role', ['role_id'=>$this->actorRole])->assertStatus(409);
        foreach ([$this->actorRole=>200, $this->staffRole=>422] as $role=>$status) {
            $this->postWithCsrf($path . '/inline-update-role', ['role_id'=>$role,
                'record_revision'=>$this->membershipRevision($this->clinicA,$this->actor),
                'role_reviews'=>json_encode([$role=>$this->roleReview($role)])])->assertStatus($status);
        }
        $this->postWithCsrf($path . '/update', ['role'=>$this->staffRole]);
        self::assertSame($before, $this->membership($this->clinicA, $this->actor));
        $this->postWithCsrf('/users/' . $this->target . '/update', ['role'=>$this->actorRole,
            'role_reviews'=>json_encode([$this->actorRole=>$this->roleReview($this->actorRole)]),
            'record_revision'=>$this->membershipRevision($this->clinicA, $this->target)]);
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
        $this->postWithCsrf('/users/' . $this->target . '/update', ['role'=>$this->actorRole,
            'role_reviews'=>json_encode([$this->actorRole=>$this->roleReview($this->actorRole)]),
            'record_revision'=>$this->membershipRevision($this->clinicA, $this->target)])->assertStatus(302);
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
        $invalid = $this->withSession(session()->get())->withHeaders(['Accept'=>'application/json'])
            ->get('/users/check-email?email=sam%40clinic');
        $invalid->assertStatus(422);
        self::assertSame('invalid_email', json_decode((string) $invalid->getJSON(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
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
        $this->assertFalse($this->service()->updateStatus($this->clinicA, $this->target, 'inactive', $this->actor, $this->membershipRevision($this->clinicA, $this->target))['success']);
        $this->assertTrue($this->service()->removeMembership($this->clinicA, $this->target, $this->actor, $this->membershipRevision($this->clinicA, $this->target))['success']);
        $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
        $this->assertSame('active', $this->membership($this->clinicB, $this->target)['status']);
    }
    public function testMembershipReactivationCannotEnableAnInvalidRole(): void
    {
        $this->db->table('clinic_users')->where('clinic_id', $this->clinicA)->where('user_id', $this->target)->update(['status' => 'inactive']);
        $this->db->table('roles')->where('id', $this->staffRole)->update(['is_active' => 0]);
        $result = $this->service()->updateStatus($this->clinicA, $this->target, 'active', $this->actor, $this->membershipRevision($this->clinicA, $this->target));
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

    private function assertAdministratorResult($reply, string $path, string $locale, int $clinic, int $user,
        string $key, bool $success = false): void
    {
        $reply->assertRedirect();
        self::assertSame($path, parse_url($reply->getRedirectUrl(), PHP_URL_PATH));
        $query = parse_url($reply->getRedirectUrl(), PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^result=[a-f0-9]{32}$/D', $query);
        self::assertNull(session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        $outcome = \App\Services\PlatformAccountResult::take(ltrim($path, '/'), substr($query, 7), $user);
        $expected = lang('Studio.platformClinic', [], $locale)." \u{2066}#$clinic\u{2069} · "
            .lang('Studio.platformAccountId', [], $locale)." \u{2066}#$user\u{2069} · ".lang('UI.'.$key, [], $locale);
        self::assertSame($expected, $outcome[$success ? 'success' : 'error']);
        self::assertNull($outcome[$success ? 'error' : 'success']);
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
                $this->assertAdministratorResult($post($session, $change), $path, $locale, $clinic,
                    $change['user_id'] ?? $candidate, $code === 'stale_state' ? 'adminReviewChanged' : 'clinicAdminCode_'.$code);
                self::assertSame(0, $this->db->transDepth);
                self::assertSame($baseline, $snapshot());
            }
            $code = $replace ? 'admin_replaced' : 'admin_assigned';
            $this->assertAdministratorResult($post($session), $path, $locale, $clinic, $candidate, 'clinicAdminCode_'.$code, true);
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

    public static function staleAdministratorForms(): iterable
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['profile', 'clinic'] as $surface) {
                foreach (['assign', 'replace', 'previous', 'grants', 'identity', 'reversal', 'designation',
                    'clinic-status', 'clinic-reversal', 'restore', 'removed', 'missing', 'repaired', 'omitted'] as $change) {
                    yield "$locale $surface $change" => [$locale, $surface, $change];
                }
            }
        }
    }

    #[DataProvider('staleAdministratorForms')]
    public function testControlPlaneAdministratorHandoffRejectsStaleReview(string $locale, string $surface, string $change): void
    {
        $clinic = $this->clinicA;
        $user = $this->target;
        $operator = $this->platformOperator();
        $session = ['identity'=>$this->prefix.'-operator@example.test', 'user_id'=>$operator,
            'last_check'=>time(), 'global_mode'=>true, 'cp_ui_locale'=>$locale];
        $profile = $surface === 'profile';
        $replace = in_array($change, ['replace', 'previous', 'grants', 'designation', 'clinic-status', 'clinic-reversal'], true);
        $restore = in_array($change, ['restore', 'removed', 'missing', 'repaired'], true);
        if ($replace) $this->designateMember($this->actor);
        if ($restore) $this->designateMember($user);
        if ($change === 'missing') $this->prepareRestoreMembership($user, 'missing');
        if ($change === 'designation') {
            $manager = $this->systemRole('practice_manager');
            $this->db->table('clinic_users')->where(['clinic_id'=>$clinic, 'user_id'=>$this->actor])->update(['role_id'=>$manager]);
            $alternate = $this->user('alternate');
            $this->member($clinic, $alternate, $manager);
        }
        $path = $profile ? "/controlplane/users/$user" : "/controlplane/clinics/$clinic";
        $operation = $restore ? 'restore' : ($profile ? 'designate' : ($replace ? 'replace' : 'assign'));
        $route = "$path/admin/$operation";
        $page = $this->adminSurface($session, $path);
        $form = "//form[@action='".base_url($route)."']";
        $values = $hidden = [];
        if ($profile) {
            $form .= "[.//input[@name='clinic_id' and @value='$clinic']]";
            $hidden['clinic_id'] = (string) $clinic;
            $values['reason'] = 'Reviewed action';
        } elseif ($restore) {
            $hidden['user_id'] = (string) $user;
        } else {
            $values['user_id'] = (string) $user;
        }
        if ($restore) {
            $hidden['expected_designated_admin_id'] = (string) $user;
        } elseif ($replace) {
            $hidden['expected_admin_id'] = (string) $this->actor;
            $values['previous_admin_action'] = 'demote_to_staff';
            self::assertSame(0, $page->query("$form//input[@type='radio' and @checked]")->length);
        } elseif ($profile) {
            $hidden['expected_admin_id'] = '';
        }
        [, $fields] = $this->submission($page, $form, $route, $values, $hidden);
        $row = fn(int $id) => $this->db->table('clinic_users')->where(['clinic_id'=>$clinic, 'user_id'=>$id]);
        if ($change === 'omitted') {
            unset($fields['candidate_reviews'], $fields['record_revision']);
        } elseif ($change === 'clinic-status') {
            // Status alone must invalidate the review, even without a new audit.
            $this->db->table('clinics')->where('id', $clinic)->update(['status'=>'suspended']);
        } elseif ($change === 'clinic-reversal') {
            session()->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
            session()->set($session);
            $service = new \App\Services\ControlPlaneSubscriptionService($this->db);
            $review = fn() => $service->clinicStatusReview(
                $this->db->table('clinics')->where('id', $clinic)->get()->getRowArray(),
                $service->replacementReview($clinic)
            );
            self::assertTrue($service->suspendClinic($clinic, $operator, $review()['suspend'])['success']);
            self::assertTrue($service->reactivateClinic($clinic, $operator, $review()['reactivate'])['success']);
        } elseif ($change === 'designation') {
            $original = $this->membership($clinic, $this->actor);
            $setting = $this->db->table('settings')->where(['clinic_id'=>$clinic,
                'setting_key'=>ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN])->get()->getRowArray();
            $service = new ClinicAdminLifecycleService();
            foreach ([[$this->actor, $alternate], [$alternate, $this->actor]] as [$previous, $next]) {
                $transfer = $service->replaceAdministrator($clinic, $next, $operator, 'keep_role',
                    expectedCurrentAdminUserId: $previous, revision: $service->reviewAdministrator($clinic, $next));
                self::assertTrue($transfer['success'], json_encode($transfer));
            }
            $row($this->actor)->update(['updated_at'=>$original['updated_at']]);
            $this->db->table('settings')->where('id', $setting['id'])->update(['updated_at'=>$setting['updated_at']]);
            self::assertSame($original, $this->membership($clinic, $this->actor));
            self::assertSame($this->actor, $service->getDesignatedAdminUserId($clinic));
        } elseif ($change === 'removed') {
            $this->prepareRestoreMembership($user, 'inactive');
        } elseif ($change === 'missing') {
            $this->member($clinic, $user, $this->staffRole);
        } elseif ($change === 'repaired') {
            $service = new ClinicAdminLifecycleService();
            self::assertTrue($service->restoreAdministrator($clinic, $user, $operator,
                expectedDesignatedAdminUserId: $user, revision: $fields['record_revision'])['success']);
        } elseif ($change === 'previous') {
            $row($this->actor)->update(['role_id'=>$this->staffRole]);
        } elseif ($change === 'grants') {
            $this->db->table('role_permissions')->where('role_id', $this->actorRole)->update(['granted'=>0]);
        } elseif ($change === 'identity') {
            $this->db->table('users')->where('id', $user)->update(['first_name'=>'Corrected']);
        } elseif ($change === 'reversal') {
            $original = $this->membership($clinic, $user);
            foreach (['inactive', 'active'] as $status) {
                $result = $this->service()->updateStatus($clinic, $user, $status, $operator, $this->membershipRevision($clinic, $user));
                self::assertTrue($result['success'], json_encode($result));
            }
            // Make the row byte-for-byte identical, as in a same-second reversal.
            $row($user)->update(['updated_at'=>$original['updated_at']]);
            self::assertSame($original, $this->membership($clinic, $user));
        } else {
            $row($user)->update(['role_id'=>$this->actorRole]);
        }
        $before = $this->adminSnapshot($this->db, $operator);
        $reply = $this->withSession($session)->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$fields[csrf_token()]])
            ->post($route, $fields);
        $this->assertAdministratorResult($reply, $path, $locale, $clinic, $user, 'adminReviewChanged');
        self::assertSame(0, $this->db->transDepth);
        self::assertSame($before, $this->adminSnapshot($this->db, $operator));
    }

    public static function outgoingCases(): iterable
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['clinic', 'profile'] as $caller) {
                foreach (['active', 'inactive', 'missing', 'fallback', 'removed', 'roster'] as $state) {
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
        $roster = $state === 'roster';
        $previousRole = $roster ? $this->systemRole('doctor') : $manager;
        if ($roster) {
            $this->users[] = $this->actor;
            $this->db->table('users')->where('id', $this->actor)->update([
                'active'=>0, 'email'=>null, 'username'=>null, 'password'=>null,
            ]);
        }
        $this->db->table('clinic_users')->where(['clinic_id' => $clinic, 'user_id' => $this->actor])
            ->update(['role_id' => $previousRole, 'updated_at' => '2001-01-01 00:00:00']);
        if ($state !== 'fallback') {
            $this->designateMember($this->actor);
        }
        $this->prepareRestoreMembership($this->actor, $state);
        $path = $profile ? "/controlplane/users/$this->target" : "/controlplane/clinics/$clinic";
        $route = $path.($profile ? '/admin/designate' : '/admin/replace');
        $page = $this->adminSurface($session, $path);
        $form = "//form[@action='".base_url($route)."'][.//input[@name='expected_admin_id' and @value='$this->actor']]";
        $radios = "$form//input[@type='radio' and @name='previous_admin_action']";
        self::assertSame($state === 'missing' ? 1 : ($roster ? 2 : 3), $page->query($radios)->length);
        if ($roster) {
            self::assertSame(0, $page->query($radios."[@checked or @value='demote_to_staff']")->length);
            self::assertStringContainsString(lang('UI.clinicAdminCode_roster_only_demotion', [], $locale),
                $page->evaluate("string($form)"));
        }
        if ($state === 'missing') {
            self::assertSame(lang('UI.clinicAdminKeepAbsent', [], $locale),
                trim($page->evaluate("string($radios"."[@checked and @value='keep_role']/parent::label)")));
        }
        $hidden = ['expected_admin_id' => (string) $this->actor];
        $forbiddenDemotion = $roster && $choice === 'demote_to_staff';
        $values = ['previous_admin_action' => $state === 'missing' || $forbiddenDemotion ? 'keep_role' : $choice];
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
            $reply = $this->withSession($session)->withHeaders(['Cookie' => config('Security')->cookieName.'='.$fields[csrf_token()]])
                ->post($route, $fields);
            $after = $this->adminSnapshot($reader, $operator);
            self::assertSame($after, $this->adminSnapshot($this->db, $operator));
            $absent = in_array($state, ['missing', 'removed'], true);
            if ($forbiddenDemotion) {
                $this->assertAdministratorResult($reply, $path, $locale, $clinic, $this->target, 'clinicAdminCode_roster_only_demotion');
                self::assertSame($before, $after);
                return;
            }
            if ($state === 'removed' || ($absent && $choice !== 'keep_role')) {
                $this->assertAdministratorResult($reply, $path, $locale, $clinic, $this->target,
                    $choice === 'keep_role' ? 'adminReviewChanged' : 'clinicAdminCode_previous_membership_missing');
                self::assertSame($before, $after);
                return;
            }
            $this->assertAdministratorResult($reply, $path, $locale, $clinic, $this->target, 'clinicAdminCode_admin_replaced', true);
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
                        $roles[$this->actor] = $previousRole;
                    }
                }
            }
            $this->assertAdministratorRows($before, $after, $this->target, $roles);
            $active = !$absent && $state !== 'inactive' && $choice !== 'deactivate_membership';
            self::assertSame(1 + (int) $active, (new ClinicUserModel($reader))->countActiveByClinic($clinic));
            self::assertSame($active && !$roster ? ($choice === 'keep_role' ? $manager : $staff) : null,
                (new PermissionService())->getTenantRoleId($this->actor, $clinic));
            session()->set($this->signedIn($this->target, $clinic));
            self::assertTrue((new PermissionService())->hasPermission($this->target, 'users', 'edit'));
        } finally {
            $reader->close();
        }
    }

    #[DataProvider('roleEditLocales')]
    public function testControlPlaneAdministratorHandoffMissingAccountRecovery(string $locale): void
    {
        $clinic = $this->clinicA;
        $operator = $this->platformOperator();
        $session = ['identity'=>$this->prefix.'-operator@example.test', 'user_id'=>$operator,
            'last_check'=>time(), 'global_mode'=>true, 'cp_ui_locale'=>$locale];
        $missing = 2147483647;
        self::assertSame(0, $this->db->table('users')->where('id', $missing)->countAllResults());
        $this->designateMember($missing);
        $help = lang('UI.clinicAdminIssueUserMissing', [], $locale);
        self::assertNotSame('UI.clinicAdminIssueUserMissing', $help);
        $detail = $this->adminSurface($session, "/controlplane/clinics/$clinic");
        self::assertStringContainsString($help, $detail->evaluate('string(//main)'));
        self::assertSame(0, $detail->query("//button[starts-with(@data-dialog,'clinic-admin-')] | //form[contains(@action,'/admin/')]")->length);
        $profile = $this->adminSurface($session, "/controlplane/users/$this->target");
        $dialog = "//dialog[@id='membership-".$this->membership($clinic, $this->target)['id']."']";
        self::assertStringContainsString($help, $profile->evaluate("string($dialog)"));
        self::assertSame(0, $profile->query("$dialog//form[contains(@action,'/admin/')]")->length);
        self::assertSame(1, $profile->query("//form[contains(@action,'/admin/designate')][.//input[@name='clinic_id' and @value='$this->clinicB']]")->length);

        $service = new ClinicAdminLifecycleService();
        $revision = $service->reviewAdministrator($clinic, $this->target);
        $before = $this->adminSnapshot($this->db, $operator);
        self::assertSame('already_assigned', $service->assignAdministrator($clinic, $this->target, $operator, revision: $revision)['code']);
        self::assertSame('stale_state', $service->replaceAdministrator($clinic, $this->target, $operator, 'keep_role',
            expectedCurrentAdminUserId: $missing, revision: $revision)['code']);
        self::assertSame($before, $this->adminSnapshot($this->db, $operator));
    }

    public function testControlPlaneAdministratorHandoffManagerRoleEligibility(): void
    {
        $clinic = $this->clinicA;
        $manager = $this->systemRole('practice_manager');
        $service = new ClinicAdminLifecycleService();
        $permission = new PermissionService();
        // Keep changes to the shared role private to this connection.
        self::assertTrue($this->db->transBegin());
        try {
            $this->db->table('clinic_users')->where('user_id', $this->target)->update(['role_id'=>$manager]);
            foreach ([['is_active'=>0], ['is_active'=>1, 'clinic_id'=>$this->clinicB]] as $role) {
                $this->db->table('roles')->where('id', $manager)->update($role);
                self::assertNull($permission->getTenantRoleId($this->target, $clinic));
                $directory = $service->getClinicAdministrators([$clinic, $this->clinicB]);
                self::assertSame('none', $directory[$clinic]['designation_source']);
                self::assertSame('none', $service->getClinicAdministrator($clinic)['designation_source']);
                self::assertSame((bool) $role['is_active'], $directory[$this->clinicB]['is_healthy']);
            }
            $this->designateMember($this->target);
            foreach ([['is_active'=>1, 'clinic_id'=>$this->clinicB], ['is_active'=>0, 'clinic_id'=>null]] as $role) {
                $this->db->table('roles')->where('id', $manager)->update($role);
                foreach ([$service->getClinicAdministrators([$clinic])[$clinic], $service->getClinicAdministrator($clinic)] as $info) {
                    self::assertSame('designated', $info['designation_source']);
                    self::assertSame(ClinicAdminLifecycleService::STATE_MISSING_AUTHORITY, $info['state']);
                    self::assertFalse($info['is_healthy']);
                    self::assertFalse($info['has_admin_authority']);
                }
            }
        } finally {
            $this->db->transRollback();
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
            $reply = $this->withSession($session)->withHeaders(['Cookie' => config('Security')->cookieName.'='.$fields[csrf_token()]])
                ->post($route, $fields);
            $after = $this->adminSnapshot($reader, $operator);
            if (in_array($scenario, ['disappeared', 'became-own', 'changed', 'assigned'], true)) {
                $key = $scenario === 'assigned' ? 'clinicAdminErrorExpectedAdminRequired' : 'adminReviewChanged';
                $this->assertAdministratorResult($reply, $path, $locale, $clinic, $this->target, $key);
                self::assertSame($before, $after);
                return;
            }
            $code = $replace ? 'admin_replaced' : 'admin_assigned';
            $this->assertAdministratorResult($reply, $path, $locale, $clinic, $this->target, 'clinicAdminCode_'.$code, true);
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
                    $grouped = $model->normalizedForClinics([$this->clinicB, $this->clinicA, $this->clinicB, 0]);
                    self::assertCount(2, $grouped);
                    self::assertSame([], $model->normalizedForClinics([]));
                    foreach ([$this->clinicA, $this->clinicB] as $clinicId) {
                        $one = $model->getNormalizedSubscription($clinicId);
                        foreach (['id','plan_id','clinic_id','start_at','end_at','status'] as $key) {
                            self::assertSame($one[$key], $grouped[$clinicId][$key], $key);
                        }
                    }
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
            expectedDesignatedAdminUserId: $this->target, revision: $service->reviewAdministrator($clinic, $this->target))['code']);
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
            'adminReviewChanged' => ['expected_designated_admin_id' => $this->actor],
            'clinicAdminCode_target_mismatch' => ['user_id' => $this->actor],
        ];
        foreach ($errors as $key => $change) {
            $this->assertAdministratorResult($post($session, $change), $path, $locale, $change['clinic_id'] ?? $clinic,
                $change['user_id'] ?? $this->target, $key);
            self::assertSame($baseline, $snapshot());
        }
        if ($blocked) {
            $deny = function (string $code) use ($service, $clinic, $operator, $post, $session, $snapshot, $baseline): void {
                self::assertSame($code, $service->restoreAdministrator($clinic, $this->target, $operator,
                    expectedDesignatedAdminUserId: $this->target, revision: $service->reviewAdministrator($clinic, $this->target))['code']);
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
        $this->assertAdministratorResult($post($session), $path, $locale, $clinic, $this->target,
            'clinicAdminCode_admin_restored', true);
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
            expectedDesignatedAdminUserId: $this->target, revision: $service->reviewAdministrator($this->clinicA, $this->target))['success']);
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
        $reply = $this->withSession($session)->withHeaders(['Cookie' => config('Security')->cookieName.'='.$fields[csrf_token()]])
            ->post("$path/admin/restore", $fields);
        $this->assertAdministratorResult($reply, $path, $locale, $clinic, $disabled, 'clinicAdminCode_account_disabled');
        self::assertSame(0, $this->db->transDepth);
        self::assertSame($baseline, $snapshot());

        $profile = "/controlplane/users/$disabled";
        $page = $this->adminSurface($session, $profile);
        self::assertSame(0, $page->query("//form[@action='".base_url("$profile/admin/restore")."']")->length);
        $after = $snapshot();
        $this->assertAdminEvent($baseline, $after, $operator, 'surface_get', $profile, 'GET');
        $token = $page->evaluate("string(//input[@name='".csrf_token()."']/@value)");
        self::assertNotEmpty($token);
        $reply = $this->withSession($session)->withHeaders(['Cookie' => config('Security')->cookieName.'='.$token])
            ->post("$profile/admin/restore", [csrf_token() => $token, 'clinic_id' => $clinic,
                'expected_designated_admin_id' => $disabled]);
        $this->assertAdministratorResult($reply, $profile, $locale, $clinic, $disabled, 'clinicAdminAccountDeactivatedHelp');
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
            self::assertTrue($service->assignAdministrator($clinic, $this->target, $operator,
                revision: $service->reviewAdministrator($clinic, $this->target))['success']);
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
        $revision = $service->reviewAdministrator($clinic, $candidate);
        $service->useAudit($audit);
        $result = match ($operation) {
            'restore' => $service->restoreAdministrator($clinic, $candidate, $operator, expectedDesignatedAdminUserId: $candidate, revision: $revision),
            'replace' => $service->replaceAdministrator($clinic, $candidate, $operator, 'demote_to_staff', expectedCurrentAdminUserId: $this->target, revision: $revision),
            'assign' => $service->assignAdministrator($clinic, $candidate, $operator, revision: $revision),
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
                $dom = new \DOMDocument();
                $dom->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
                $identity = new \DOMXPath($dom);
                self::assertSame($before['first_name'].' '.$before['last_name'],
                    $identity->evaluate('string(//header[@class="patient-identity"]//h1[@dir="auto"])'));
                self::assertSame($before['patient_id'],
                    $identity->evaluate('string(//header[@class="patient-identity"]//bdi[@dir="ltr"])'));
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
        self::assertTrue($service->replaceRole($a, $this->target, $restricted, $this->actor, $this->membershipRevision($a, $this->target), $this->roleReview($restricted))['success']);
        $checkBoth('forbidden');
        self::assertTrue($service->replaceRole($a, $this->target, $this->staffRole, $this->actor, $this->membershipRevision($a, $this->target), $this->roleReview($this->staffRole))['success']);
        $checkBoth();
        $this->db->table('roles')->where('id', $this->staffRole)->update(['is_doctor'=>1]);
        self::assertFalse($service->manageDoctor($a, $this->target, $this->actor, 'disable', [])['success']);
        self::assertTrue($service->updateStatus($a, $this->target, 'inactive', $this->actor, $this->membershipRevision($a, $this->target))['success']);
        $checkBoth('tenant_context_forbidden');
        $this->login();
        self::assertTrue($service->updateStatus($a, $this->target, 'active', $this->actor, $this->membershipRevision($a, $this->target))['success']);
        $checkBoth();
        $this->login();
        self::assertTrue($service->removeMembership($a, $this->target, $this->actor, $this->membershipRevision($a, $this->target))['success']);
        $checkBoth('tenant_context_forbidden');
        self::assertSame($foreign, $this->membership($b, $this->target));
    }

    public function testPausedLoginRejectsDutyEditsAndRequiresReviewOfLegacyAssignments(): void
    {
        $this->installMembershipRoles();
        $clinic = $this->clinicA;
        $doctor = $this->user('paused-duties');
        $this->db->table('roles')->where('id', $this->staffRole)->update(['is_doctor'=>1]);
        $this->member($clinic, $doctor, $this->staffRole);
        $mid = (int)$this->membership($clinic, $doctor)['id'];
        $extra = $this->customRole('stock', $clinic);
        $permission = $this->db->table('permissions')->where(['module'=>'inventory','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$extra,'permission_id'=>$permission,'granted'=>1]);
        $service = $this->service();
        $assign = fn(string $revision) => $service->replaceRole($clinic, $doctor, $this->staffRole, $this->actor,
            $revision, $this->roleReview($this->staffRole), [$extra=>$this->roleReview($extra)]);
        $review = fn() => $this->membershipRevision($clinic, $doctor);
        $old = $review();
        self::assertTrue($service->manageDoctor($clinic, $doctor, $this->actor, 'disable', [])['success']);
        self::assertFalse($assign($old)['success']);
        self::assertSame('login_paused', $assign($review())['code']);
        self::assertSame([], MembershipReview::links([$mid], $this->db));

        $stale = $this->loginReview($clinic, $doctor);
        $this->db->table('clinic_membership_roles')->insert(['membership_id'=>$mid, 'role_id'=>$extra]);
        $blocked = $service->replaceRole($clinic, $doctor, $this->staffRole, $this->actor,
            $review(), $this->roleReview($this->staffRole));
        self::assertFalse($blocked['success']);
        self::assertSame('paused_primary', $blocked['code']);
        self::assertSame(lang('UserRole.pausedPrimary'), $blocked['message']);
        $resume = fn(array $input) => $service->manageDoctor($clinic, $doctor, $this->actor, 'resume', $input)['success'];
        $confirm = ['clear_paused_duties'=>'1'];
        self::assertFalse($resume($stale + $confirm));
        self::assertFalse($resume($this->loginReview($clinic, $doctor)));
        self::assertSame([$extra], array_keys(MembershipReview::links([$mid], $this->db)[$mid]));
        self::assertSame(0, (int)$this->db->table('users')->where('id', $doctor)->get()->getRow('active'));
        self::assertTrue($resume($this->loginReview($clinic, $doctor) + $confirm));
        self::assertSame([], MembershipReview::links([$mid], $this->db));
        self::assertFalse($assign($old)['success']);
        self::assertTrue($assign($review())['success']);
        self::assertTrue($service->manageDoctor($clinic, $doctor, $this->actor, 'disable', $this->loginReview($clinic, $doctor))['success']);
        self::assertSame([], MembershipReview::links([$mid], $this->db));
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
        self::assertTrue($service->manageDoctor($clinic, $doctor, $this->actor, 'resume', $this->loginReview($clinic, $doctor))['success']);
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
            'X-Record-Revision'=>$button->getAttribute('data-record-revision'),
        ])->call($button->getAttribute('data-method'), parse_url($button->getAttribute('data-url'), PHP_URL_PATH));
        $this->withBody('');
        $reply->assertStatus($allowed ? 200 : 422);
        $body = json_decode($reply->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($allowed, $body['success']);
        return $body;
    }

    private function platformAccountForm(string $path, string $operation, string $password = 'New-synthetic-password-86'): array
    {
        $page = $this->adminSurface(session()->get(), $path);
        $route = "$path/$operation";
        $selector = "//form[@action='".base_url($route)."']";
        $review = $page->evaluate("string($selector/input[@name='account_review']/@value)");
        self::assertMatchesRegularExpression('/^[a-f0-9]{48}$/D', $review);
        $hidden = ['account_review'=>$review];
        $values = [];
        if ($operation === 'toggle-status') {
            $hidden['expected_active'] = (string) $this->db->table('users')->where('id', $this->target)->get()->getRow('active');
        } else {
            $values['password'] = $password;
            self::assertSame(0, $page->query("$selector//input[@type='password' and @value]")->length);
            if ($operation === 'reset-admin-password') {
                $hidden += ['expected_admin_id'=>(string) $this->target, 'expected_email'=>$this->prefix.'-target@example.test'];
            }
        }
        return $this->submission($page, $selector, $route, $values, $hidden);
    }

    private function platformAccountRedirect(array $form): string
    {
        $reply = $this->submit(...$form);
        $reply->assertStatus(302);
        self::assertNull(session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertSame(dirname($form[0]), parse_url($reply->getRedirectUrl(), PHP_URL_PATH));
        $query = parse_url($reply->getRedirectUrl(), PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^result=[a-f0-9]{32}$/D', $query);
        return '?'.$query;
    }

    #[DataProvider('roleEditLocales')]
    public function testPlatformAccountReviewAcrossTabs(string $locale): void
    {
        $operator = $this->platformOperator();
        $this->designateMember($this->target);
        session()->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
        session()->set(['identity'=>$this->prefix.'-operator@example.test', 'user_id'=>$operator,
            'last_check'=>time(), 'global_mode'=>true, 'cp_ui_locale'=>$locale]);
        $user = "/controlplane/users/$this->target";
        $clinic = "/controlplane/clinics/$this->clinicA";
        $account = fn(int $id) => $this->db->table('users')->where('id', $id)->get()->getRowArray();
        $stale = function (array $form, string $key = 'PlatformAccount.review') use ($operator, $locale): void {
            $before = $this->adminSnapshot($this->db, $operator);
            $query = $this->platformAccountRedirect($form);
            self::assertSame($before, $this->adminSnapshot($this->db, $operator));
            $page = $this->adminSurface($_SESSION, dirname($form[0]).$query);
            self::assertSame(lang($key, [], $locale), trim($page->evaluate('string(//main//*[@role="alert" and @autofocus])')));
        };
        $reset = $this->platformAccountForm($user, 'reset-password');
        $toggle = $this->platformAccountForm($user, 'toggle-status');
        $admin = $this->platformAccountForm($clinic, 'reset-admin-password');
        $this->db->table('users')->where('id', $this->target)->update(['last_name'=>'Changed']);
        $stale($reset);
        $stale($toggle);
        $stale($admin, 'PlatformAccount.administrator');

        $admin = $this->platformAccountForm($clinic, 'reset-admin-password');
        $toggle = $this->platformAccountForm($user, 'toggle-status');
        $fresh = $this->platformAccountForm($user, 'reset-password');
        $query = $this->platformAccountRedirect($fresh);
        self::assertTrue(password_verify($fresh[1]['password'], $account($this->target)['password']));
        $notice = lang('Studio.pcPasswordDone', [$account($this->target)['email']], $locale);
        $status = 'string(//main//*[@role="status"]/p)';
        $other = $this->adminSurface($_SESSION, "/controlplane/users/$this->actor".$query);
        self::assertStringNotContainsString($notice, $other->evaluate('string(//main)'));
        self::assertSame($notice, trim($this->adminSurface($_SESSION, $user.$query)->evaluate($status)));
        self::assertStringNotContainsString($notice, $this->adminSurface($_SESSION, $user.$query)->evaluate('string(//main)'));
        $stale($fresh);
        $stale($admin, 'PlatformAccount.administrator');
        $stale($toggle);

        $old = $this->platformAccountForm($user, 'toggle-status');
        foreach ([0, 1] as $active) {
            $this->submit(...$this->platformAccountForm($user, 'toggle-status'))->assertStatus(302);
            self::assertSame($active, (int) $account($this->target)['active']);
        }
        $stale($old);
        $admin = $this->platformAccountForm($clinic, 'reset-admin-password', 'Next-synthetic-password-88');
        $query = $this->platformAccountRedirect($admin);
        self::assertTrue(password_verify($admin[1]['password'], $account($this->target)['password']));
        $other = $this->adminSurface($_SESSION, "/controlplane/clinics/$this->clinicB".$query);
        self::assertStringNotContainsString($notice, $other->evaluate('string(//main)'));
        self::assertSame($notice, trim($this->adminSurface($_SESSION, $clinic.$query)->evaluate($status)));
        $old = $this->platformAccountForm($clinic, 'reset-admin-password');
        $this->db->table('settings')->where(['clinic_id'=>$this->clinicA,
            'setting_key'=>ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN])->update(['setting_value'=>(string) $this->actor]);
        $stale($old, 'PlatformAccount.administrator');
        $events = $this->db->table('control_plane_audits')->where('actor_user_id', $operator)
            ->whereIn('event_type', ['user_password_reset','admin_password_reset','user_status_toggle'])
            ->orderBy('id')->get()->getResultArray();
        self::assertSame(['user_password_reset','user_status_toggle','user_status_toggle','admin_password_reset'],
            array_column($events, 'event_type'));
        foreach ([$fresh, $admin] as [, $fields]) {
            self::assertStringNotContainsString($fields['password'], serialize([$events, $_SESSION]));
            self::assertStringNotContainsString($fields['account_review'], serialize($events));
        }
    }

    private function platformAccountRow(string $search): array
    {
        $token = csrf_hash();
        $reply = $this->withSession()->withHeaders([
            'Cookie'=>config('Security')->cookieName.'='.$token, 'X-CSRF-TOKEN'=>$token,
            'X-Requested-With'=>'XMLHttpRequest',
        ])->post('/controlplane/users', [csrf_token()=>$token, 'q'=>$search]);
        $reply->assertStatus(200);
        $rows = json_decode($reply->response()->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertCount(1, $rows);
        self::assertArrayNotHasKey('password', $rows[0]);
        return $rows[0];
    }

    #[DataProvider('roleEditLocales')]
    public function testPlatformAccountWithoutLogin(string $locale): void
    {
        $operator = $this->platformOperator();
        $doctor = $this->user('roster', 0);
        $this->users[] = $doctor; // The account will have no email for the usual fixture lookup.
        $this->member($this->clinicA, $doctor, $this->systemRole('doctor'));
        $this->designateMember($doctor);
        session()->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
        session()->set(['identity'=>$this->prefix.'-operator@example.test', 'user_id'=>$operator,
            'last_check'=>time(), 'global_mode'=>true, 'cp_ui_locale'=>$locale]);
        $account = fn() => $this->db->table('users')->where('id', $doctor)->get()->getRowArray();
        $actions = new \App\Services\PlatformAccountActions(new \App\Libraries\IonAuth(), new ControlPlaneAuditService());
        $old = $actions->profile($account());
        $admin = $actions->administrator($this->clinicA, (new ClinicAdminLifecycleService())->getClinicAdministrator($this->clinicA));
        self::assertNotEmpty($admin);
        $this->db->table('users')->where('id', $doctor)->update([
            'first_name'=>$this->prefix.'-roster', 'username'=>null, 'email'=>null, 'password'=>null,
        ]);
        $before = $account();
        $row = $this->platformAccountRow($this->prefix.'-roster');
        self::assertFalse($row['has_login']);
        self::assertSame('', $row['account_review']);
        $page = $this->adminSurface($_SESSION, "/controlplane/users/$doctor");
        self::assertSame(0, $page->query('//*[@name="account_review" or @data-dialog="passwordResetModal" or @id="passwordResetModal"]')->length);
        self::assertStringContainsString(lang('DoctorScheduleSettings.noLogin', [], $locale), $page->evaluate('string(//main)'));
        $page = $this->adminSurface($_SESSION, "/controlplane/clinics/$this->clinicA");
        self::assertSame(0, $page->query('//*[@name="account_review" or @data-dialog="clinic-admin-password" or @id="clinic-admin-password"]')->length);
        foreach ([[$old['toggle'], null, 0], [$old['password'], 'No-change-42', 0], [$admin, 'No-change-42', $this->clinicA]] as [$review, $password, $clinic]) {
            try {
                $actions->apply($doctor, $review, $password, '0', $clinic, $before['email']);
                self::fail('A roster-only identity accepted an account action.');
            } catch (\App\Libraries\RecordChanged) {
                self::assertSame($before, $account());
            }
        }
        self::assertSame(0, $this->db->table('users_groups')->where('user_id', $doctor)->countAllResults());
        self::assertNotNull((new \App\Services\ProviderDirectoryService())->findBookable($this->clinicA, $doctor));
        $this->login();
        $password = bin2hex(random_bytes(12));
        self::assertTrue($this->service()->manageDoctor($this->clinicA, $doctor, $this->actor, 'grant', $this->loginReview($this->clinicA, $doctor) + [
            'email'=>$this->prefix.'-roster@example.test', 'password'=>$password, 'password_confirm'=>$password,
        ])['success']);
        self::assertTrue(password_verify($password, $account()['password']));
    }

    #[DataProvider('roleEditLocales')]
    public function testPlatformAccountProspectiveAuthority(string $locale): void
    {
        $operator = $this->platformOperator();
        session()->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
        session()->set(['identity'=>$this->prefix.'-operator@example.test', 'user_id'=>$operator,
            'last_check'=>time(), 'global_mode'=>true, 'cp_ui_locale'=>$locale]);
        $user = "/controlplane/users/$this->target";
        $this->db->table('users')->where('id', $this->target)->update(['active'=>0, 'username'=>null]);
        $this->db->table('user_roles')->insert(['user_id'=>$this->target, 'role_id'=>$this->systemRole('super_admin'),
            'assigned_by'=>$operator, 'is_active'=>1]);
        $grant = (int) $this->db->insertID();
        $scoped = $this->customRole('scoped', $this->clinicA);
        $this->db->table('roles')->where('id', $scoped)->update(['slug'=>'super_admin']);
        $permissions = new PermissionService();
        $effect = 'string(//form[.//input[@name="expected_active"]]/@data-account-effect)';
        $notice = lang('PlatformAccount.restoreAccess', [], $locale);
        $global = $this->systemRole('super_admin');
        foreach ([[$scoped, 1, null, false], [$global, 0, null, false], [$global, 1, '2001-01-01 00:00:00', false],
            [$global, 1, null, true]] as [$role, $active, $expiry, $restores]) {
            $this->db->table('user_roles')->where('id', $grant)->update(['role_id'=>$role, 'is_active'=>$active, 'expires_at'=>$expiry]);
            $row = $this->platformAccountRow($this->prefix.'-target@');
            self::assertNotEmpty($row['account_review']);
            self::assertFalse($row['platform_access']);
            self::assertNotSame('Super Admin', $row['role']);
            self::assertSame($restores, $row['restores_platform_access']);
            self::assertFalse($permissions->isSuperAdmin($this->target));
            $page = $this->adminSurface($_SESSION, $user);
            self::assertSame($restores, str_contains($page->evaluate($effect), $notice));
            self::assertSame(1, $page->query('//button[@data-dialog="passwordResetModal"]')->length);
        }
        $this->platformAccountRedirect($this->platformAccountForm($user, 'toggle-status'));
        self::assertTrue($permissions->isSuperAdmin($this->target));
        $row = $this->platformAccountRow($this->prefix.'-target@');
        self::assertTrue($row['platform_access']);
        self::assertFalse($row['restores_platform_access']);
        self::assertSame('Super Admin', $row['role']);
        self::assertStringContainsString(lang('PlatformAccount.disableAccess', [], $locale),
            $this->adminSurface($_SESSION, $user)->evaluate($effect));
    }

    public function testPlatformDirectoryAccountReview(): void
    {
        $operator = $this->platformOperator();
        session()->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
        session()->set(['identity'=>$this->prefix.'-operator@example.test', 'user_id'=>$operator,
            'last_check'=>time(), 'global_mode'=>true, 'cp_ui_locale'=>'en']);
        $post = function (string $path, array $fields) {
            $token = csrf_hash();
            return $this->withSession(session()->get())->withHeaders([
                'Cookie'=>config('Security')->cookieName.'='.$token, 'X-CSRF-TOKEN'=>$token,
                'X-Requested-With'=>'XMLHttpRequest',
            ])->post($path, [csrf_token()=>$token] + $fields);
        };
        $directory = function () {
            $row = $this->platformAccountRow($this->prefix.'-target@');
            self::assertMatchesRegularExpression('/^[a-f0-9]{48}$/D', $row['account_review']);
            return ['expected_active'=>'1', 'account_review'=>$row['account_review']];
        };
        $route = "/controlplane/users/$this->target/toggle-status";
        $old = $directory();
        $this->db->table('users')->where('id', $this->target)->update(['first_name'=>'Changed']);
        $post($route, $old)->assertStatus(409);
        $post($route, ['expected_active'=>'1'])->assertStatus(409);
        $post($route, ['expected_active'=>'0'] + $directory())->assertStatus(409);
        $response = $post($route, $directory());
        $response->assertStatus(200);
        $result = json_decode($response->response()->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($result['success']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $result['result']);
        $page = $this->adminSurface($_SESSION, dirname($route).'?result='.$result['result']);
        self::assertSame(lang('Studio.platformAccountDisabled'), trim($page->evaluate('string(//main//*[@role="status"]/p)')));
        self::assertSame(0, (int) $this->db->table('users')->where('id', $this->target)->get()->getRow('active'));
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
        $actions = new \App\Services\PlatformAccountActions(new \App\Libraries\IonAuth(), $audit);
        $reader = Database::connect('tests', false);
        try {
            $snapshot = fn() => [
                $reader->table('users')->where('id', $this->target)->get()->getRowArray(),
                $reader->table('control_plane_audits')->whereIn('route', ["/controlplane/users/$this->target/toggle-status",
                    "/controlplane/users/$this->target/reset-password"])->get()->getResultArray(),
            ];
            $before = $snapshot();
            self::assertSame(1, (int) $before[0]['active']);
            $reviews = $actions->profile($before[0]);
            self::assertNull($actions->apply($this->target, $reviews['toggle'], expectedActive: '1'));
            self::assertSame(['user_status_toggle', true, 1, 0, true], $audit->observed);
            self::assertSame($before, $snapshot());
            self::assertNull($actions->apply($this->target, $reviews['password'], 'Rollback-synthetic-password-89'));
            self::assertSame(['user_password_reset', true, 1, 1, true], $audit->observed);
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
                $path.'/doctor', $intent === 'grant' ? $credentials : [], ['doctor_action'=>$intent] + ($intent === 'disable' ? [] : $this->loginReview($clinic, $id)));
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
        self::assertFalse($service->removeMembership($clinic, $id, $this->actor, $this->membershipRevision($clinic, $id))['success']);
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
            self::assertFalse($service->updateStatus($clinic, $id, 'active', $this->actor, $this->membershipRevision($clinic, $id))['success']);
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
            self::assertTrue($this->service()->manageDoctor($clinic, $id, $this->actor, 'resume', $this->loginReview($clinic, $id))['success']);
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
                $actions = new \App\Services\PlatformAccountActions(new \App\Libraries\IonAuth(), new ControlPlaneAuditService());
                $review = $actions->profile($this->db->table('users')->where('id', $id)->get()->getRowArray());
                $token = csrf_hash();
                $this->withSession(session()->get())->withHeaders([
                    'Cookie'=>config('Security')->cookieName.'='.$token, 'X-CSRF-TOKEN'=>$token,
                ])->post('/controlplane/users/'.$id.'/toggle-status', [csrf_token()=>$token, 'expected_active'=>(string) (1-$active),
                    'account_review'=>$review['toggle']])->assertStatus(302);
                self::assertSame($active, (int) $account()['active']);
            }
            session()->remove('global_mode');
            session()->set($tenant);
            self::assertFalse($this->service()->disabledHere($clinic, $id));
            self::assertSame('global_user_inactive', $this->service()->updateStatus($clinic, $id, 'active', $this->actor, $this->membershipRevision($clinic, $id))['code']);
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
            if ($name === 'additional_roles[]') {
                self::assertSame('checkbox', $control->getAttribute('type'));
                $value = $control->getAttribute('value');
                if (in_array($value, $values['additional_roles'] ?? [], true)) {
                    self::assertFalse($control->hasAttribute('disabled'));
                    $data['additional_roles'][] = $value;
                }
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
        if ($admin) {
            if (isset($values['user_id'])) {
                $reviews = json_decode($data['candidate_reviews'], true, flags: JSON_THROW_ON_ERROR);
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $reviews[$values['user_id']]);
                $hidden['candidate_reviews'] = $data['candidate_reviews'];
            } else {
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $data['record_revision']);
                $hidden['record_revision'] = $data['record_revision'];
            }
        }
        $token = csrf_token();
        if (preg_match('~^/users/[0-9]+/(?:update|inline-update-role)$~D', $path)) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $data['record_revision']);
            $hidden['record_revision'] = $data['record_revision'];
        }
        if ($path === '/users/store' || preg_match('~^/users/[0-9]+/(?:update|inline-update-role)$~D', $path)) {
            $selected = (int) ($values['role'] ?? $values['role_id'] ?? $hidden['role']);
            self::assertSame($this->roleReview($selected), MembershipReview::selected($data['role_reviews'], $selected));
            $hidden['role_reviews'] = $data['role_reviews'];
            if (isset($data['roles_complete'])) $hidden['roles_complete'] = '1';
        }
        $hidden = \Tests\Support\StudioFormInputs::fill($path, $hidden);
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
            $rejected = $this->submit($update, $data);
            $rejected->assertRedirect();
            self::assertSame($path.'/edit', parse_url($rejected->getRedirectUrl(), PHP_URL_PATH));
            $query = parse_url($rejected->getRedirectUrl(), PHP_URL_QUERY);
            self::assertMatchesRegularExpression('/^retry=[0-9a-f]{32}$/D', $query);
            $form = $this->roleEditForm($path, $locale, $excluded, $role, '?'.$query);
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

    private function roleEditForm(string $path, string $locale, array $excluded, int $role, string $query = ''): \DOMXPath
    {
        // Keep the opaque recovery token and the corresponding session tempdata together.
        $response = $this->withSession()->withHeaders([])->get($path . '/edit'.$query);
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

    public function testRoleEditPreservesDecisionIdsAndDatesAcrossDescriptionAndGrantChanges(): void
    {
        $model = new \App\Models\RoleModel($this->db);
        $role = $this->customRole('permissions', $this->clinicA);
        $permissions = $this->db->table('permissions')->where('module', 'users')
            ->whereIn('action', ['view', 'create', 'edit', 'delete'])->get()->getResultArray();
        $ids = array_map('intval', array_column($permissions, 'id', 'action'));
        self::assertCount(4, $ids);
        foreach (['view'=>1, 'create'=>1, 'edit'=>0, 'delete'=>0] as $action => $grant) {
            $this->db->table('role_permissions')->insert([
                'role_id'=>$role, 'permission_id'=>$ids[$action], 'granted'=>$grant, 'created_at'=>'2020-01-02 03:04:05',
            ]);
        }
        $rows = fn() => array_column($this->db->table('role_permissions')->where('role_id', $role)
            ->orderBy('permission_id')->get()->getResultArray(), null, 'permission_id');
        $save = fn(string $note, array $grants) => $model->updateWithPermissions(
            $role, ['description'=>$note], $grants, $model->find($role), $this->roleReview($role)
        );
        $before = $rows();
        self::assertTrue($save('Description only', [$ids['create'], $ids['view']]));
        self::assertSame($before, $rows());
        self::assertTrue($save('Remove one', [$ids['view']]));
        unset($before[$ids['create']]);
        self::assertSame($before, $rows());
        self::assertTrue($save('Retain current grants', []));
        self::assertSame($before, $rows());

        self::assertTrue($save('Grant two', [$ids['view'], $ids['edit'], $ids['create']]));
        $after = $rows();
        self::assertCount(4, $after);
        foreach (['view', 'delete'] as $unchanged) {
            self::assertSame($before[$ids[$unchanged]], $after[$ids[$unchanged]]);
        }
        self::assertSame($before[$ids['edit']]['id'], $after[$ids['edit']]['id']);
        self::assertSame(1, (int) $after[$ids['edit']]['granted']);
        self::assertSame(1, (int) $after[$ids['create']]['granted']);
        self::assertSame('Grant two', $model->find($role)['description']);
    }

    public function testProtectedGlobalRoleRenameCannotClaimClinicIdentitiesOrBlockLegacyEdits(): void
    {
        $model = new \App\Models\RoleModel($this->db);
        $system = $this->customRole('system', null);
        $this->db->table('roles')->where('id', $system)->update(['is_system'=>1]);
        $local = $this->customRole('local', $this->clinicB);
        $identity = fn(int $id) => array_intersect_key($model->find($id), ['name'=>true, 'slug'=>true]);
        $taken = ['name'=>'roleNameTaken', 'slug'=>'roleIdentifierTaken'];
        $clinicIdentity = $identity($local);
        $systemIdentity = $identity($system);
        self::assertSame($taken, $model->identityErrors($clinicIdentity, null, $system));
        self::assertSame($taken, $model->identityErrors($systemIdentity, $this->clinicB, $local));
        self::assertSame([], $model->identityErrors($clinicIdentity, $this->clinicA, null));
        self::assertSame([], $model->identityErrors($clinicIdentity, null, $this->staffRole));
        foreach ($clinicIdentity as $field => $value) {
            self::assertFalse($model->updateWithPermissions($system, [$field=>$value], [],
                $model->find($system), $this->roleReview($system)));
            self::assertSame($systemIdentity, $identity($system));
        }

        // The pre-migration schema already permits matching slugs across scopes.
        self::assertTrue($model->updateWithPermissions($this->staffRole, ['slug'=>$clinicIdentity['slug']], [],
            $model->find($this->staffRole), $this->roleReview($this->staffRole)));
        $this->db->table('roles')->where('id', $local)->update(['slug'=>$systemIdentity['slug']]);
        foreach ([$local, $system] as $id) {
            self::assertTrue($model->updateWithPermissions($id, $identity($id) + ['description'=>'Legacy edit'], [],
                $model->find($id), $this->roleReview($id)));
            self::assertSame('Legacy edit', $model->find($id)['description']);
        }
        self::assertSame($taken, $model->identityErrors($systemIdentity, $this->clinicA, null));
    }

    private function installMembershipRoles(): \App\Database\Migrations\AddClinicMembershipRoles
    {
        require_once APPPATH.'Database/Migrations/2026-12-27-070000_AddClinicMembershipRoles.php';
        $migration = new \App\Database\Migrations\AddClinicMembershipRoles(Database::forge($this->db));
        if (!$this->db->tableExists('clinic_membership_roles')) {
            // Exercise a reviewed scalar submission on a legacy synthetic baseline before expansion.
            $before = $this->membershipRevision($this->clinicA, $this->target);
            self::assertTrue($this->service()->replaceRole($this->clinicA, $this->target, $this->staffRole,
                $this->actor, $before, $this->roleReview($this->staffRole))['success']);
            self::assertSame([], MembershipReview::links([$this->membership($this->clinicA,$this->target)['id']], $this->db));
        }
        $member = $this->membership($this->clinicA, $this->target);
        $migration->up();
        $this->db->resetDataCache();
        self::assertSame($member, $this->membership($this->clinicA, $this->target));
        return $migration;
    }

    public function testMembershipRoleMigrationAndSelfReview(): void
    {
        $migration = $this->installMembershipRoles();
        $migration->up();
        $indexes = $this->db->query("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columns_list
            FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='clinic_membership_roles'
            AND non_unique=0 GROUP BY index_name")->getResultArray();
        self::assertContains('membership_id,role_id', array_column($indexes, 'columns_list'));
        $keys = $this->db->query("SELECT referenced_table_name AS parent_table, delete_rule AS rule_name
            FROM information_schema.referential_constraints WHERE constraint_schema=DATABASE()
            AND table_name='clinic_membership_roles'")->getResultArray();
        self::assertEquals(['clinic_users'=>'CASCADE','roles'=>'RESTRICT'], array_column($keys,'rule_name','parent_table'));
        $clinic = $this->clinicA;
        $actor = $this->actor;
        $mid = $this->membership($clinic,$actor)['id'];
        $old = $this->membershipRevision($clinic,$actor);
        $this->db->table('clinic_membership_roles')->insert(['membership_id'=>$mid,'role_id'=>$this->staffRole]);
        $fresh = $this->membershipRevision($clinic,$actor);
        $existing = [$this->staffRole=>$this->roleReview($this->staffRole)];
        $self = fn($revision,$extras)=>$this->service()->replaceRole($clinic,$actor,$this->actorRole,$actor,
            $revision,$this->roleReview($this->actorRole),$extras)['code'];
        self::assertSame('membership_changed',$self($old,[]));
        self::assertSame('cannot_change_own_role',$self($fresh,[]));
        self::assertSame('role_unchanged',$self($fresh,$existing));
        try {
            $migration->down();
            self::fail('Rollback must refuse live assignments');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('additional roles', $error->getMessage());
        }
        self::assertSame($existing, MembershipReview::links([$mid],$this->db)[$mid]);
    }

    public function testCreateRetryReviewsExtraDutiesIndependentlyOfMissingPrimary(): void
    {
        $this->installMembershipRoles();
        $this->grantUserView();
        $stock = $this->customRole('stock', $this->clinicA);
        $other = $this->customRole('other', $this->clinicA);
        foreach (['/users/create','/users'] as $path) {
            $page = $this->page($path);
            $data = ['role'=>'', 'roles_complete'=>'1',
                'role_reviews'=>$page->evaluate('string(//input[@name="role_reviews"]/@value)')];
            if ($path === '/users') $data['source_modal'] = 'studio_users_create';
            foreach ([[],[$stock],[$stock,$other]] as $checked) {
                $post = $data;
                if ($checked) $post['additional_roles'] = array_map('strval',$checked);
                $failure = $this->postWithCsrf('/users/store',$post);
                $failure->assertRedirect();
                if (count($checked) === 2) {
                    $this->db->table('roles')->where('id',$other)->update(['description'=>'changed '.$path]);
                    $checked = [$stock];
                }
                $retry = $this->page($path.'?'.parse_url($failure->getRedirectUrl(),PHP_URL_QUERY));
                $actual = [];
                foreach ($retry->query('//input[@name="additional_roles[]" and @checked]') as $box) {
                    $actual[] = (int)$box->getAttribute('value');
                }
                self::assertSame($checked,$actual,$path);
                self::assertSame(1,$retry->query('//select[@name="role" and @aria-invalid="true"]')->length);
            }
        }
    }

    public function testEditRetryPreservesReviewedChecksAndEmptySetUntilStale(): void
    {
        $this->installMembershipRoles();
        $this->grantUserView();
        $path = '/users/'.$this->target;
        $mid = $this->membership($this->clinicA,$this->target)['id'];
        $extra = $this->customRole('stock',$this->clinicA);
        $saved = $this->customRole('saved',$this->clinicA);
        $this->db->table('clinic_membership_roles')->insert(['membership_id'=>$mid,'role_id'=>$saved]);
        $page = $this->page($path.'/edit');
        $data = [
            'role'=>'', 'roles_complete'=>'1',
            'record_revision'=>$page->evaluate('string(//input[@name="record_revision"]/@value)'),
            'role_reviews'=>$page->evaluate('string(//input[@name="role_reviews"]/@value)'),
        ];
        foreach ([[$extra],[],[$extra]] as $index=>$checked) {
            $post = $data;
            if ($checked) $post['additional_roles'] = array_map('strval',$checked);
            $failure = $this->postWithCsrf($path.'/update',$post);
            $failure->assertRedirect();
            if ($index === 2) {
                $this->db->table('roles')->where('id',$extra)->update(['description'=>'Changed after submission']);
                $checked = [$saved];
            }
            $retry = $this->page($path.'/edit?'.parse_url($failure->getRedirectUrl(),PHP_URL_QUERY));
            $actual = [];
            foreach ($retry->query('//input[@name="additional_roles[]" and @checked]') as $box) {
                $actual[] = (int)$box->getAttribute('value');
            }
            self::assertSame($checked,$actual);
            self::assertSame([$saved], array_keys(MembershipReview::links([$mid],$this->db)[$mid]));
        }
    }

    public function testSchedulingSharesGlobalRoleReferenceChecksButBlocksRevocation(): void
    {
        $this->installMembershipRoles();
        $role = $this->customRole('shared', null);
        $member = $this->membership($this->clinicA, $this->target)['id'];
        $this->db->table('clinic_membership_roles')->insert(['membership_id'=>$member,'role_id'=>$role]);
        $peer = Database::connect('tests', false);
        try {
            $peer->transBegin();
            $model = new \App\Models\RoleModel($peer);
            self::assertTrue($model->hasSupplementalAssignments($role, true));
            $this->db->query('SET SESSION innodb_lock_wait_timeout=2');
            $this->db->transBegin();
            $this->db->query('SELECT id FROM clinics WHERE id=? FOR UPDATE', [$this->clinicA]);
            \App\Services\SchedulingAuthorityLocks::acquire($this->db, $this->clinicA, [$this->target]);
            $peer->transRollback();
            $peer->transBegin();
            self::assertTrue($model->hasSupplementalAssignments($role, true));
            $peer->transRollback();
            // Use the same index as scheduling. A role_id-only probe can use a
            // different covering index and miss an incompatible record lock.
            self::assertNotEmpty($peer->query('SELECT role_id FROM clinic_membership_roles
                WHERE membership_id=? AND role_id=? LOCK IN SHARE MODE NOWAIT', [$member,$role])->getRowArray());
            try {
                $peer->query('SELECT id FROM clinic_membership_roles WHERE membership_id=? AND role_id=? FOR UPDATE NOWAIT', [$member,$role]);
                self::fail('Revocation must wait for scheduling');
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException $error) {
                self::assertSame(1205, $error->getCode());
            }
            $this->db->transRollback();
            self::assertTrue($peer->table('clinic_membership_roles')->where('role_id',$role)->delete());
        } finally {
            if ($peer->transDepth) $peer->transRollback();
            if ($this->db->transDepth) $this->db->transRollback();
            $this->db->query('SET SESSION innodb_lock_wait_timeout=DEFAULT');
            $peer->close();
        }
    }

    public function testConcurrentMembershipReadersSharePermissionDefinitions(): void
    {
        $this->installMembershipRoles();
        $other = $this->user('peer');
        $role = $this->customRole('peer', $this->clinicB);
        $this->member($this->clinicB, $other, $role);
        $permission = $this->db->table('permissions')->where(['module'=>'users','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$role,'permission_id'=>$permission,'granted'=>1]);
        $peer = Database::connect('tests', false);
        try {
            $this->db->transBegin();
            $peer->transBegin();
            foreach ([[$this->db,$this->clinicA,$this->actor],[$peer,$this->clinicB,$other]] as [$db,$clinic,$actor]) {
                $db->query('SELECT id FROM clinics WHERE id=? FOR UPDATE NOWAIT', [$clinic]);
                $db->query('SELECT id FROM users WHERE id=? FOR UPDATE NOWAIT', [$actor]);
                $grants = (new PermissionService($db))->tenantGrants($actor,$clinic,true,true);
                self::assertArrayHasKey('edit',$grants['users']);
            }
        } finally {
            if ($peer->transDepth) $peer->transRollback();
            if ($this->db->transDepth) $this->db->transRollback();
            $peer->close();
        }
    }

    #[DataProvider('roleEditLocales')]
    public function testPlatformReviewedAdditionalRoles(string $locale): void
    {
        $this->installMembershipRoles();
        $clinic = $this->clinicA;
        $user = $this->target;
        $mid = $this->membership($clinic,$user)['id'];
        $extra = $this->customRole('inventory',$clinic);
        $new = $this->customRole('desk',$clinic);
        $this->db->table('clinic_membership_roles')->insert(['membership_id'=>$mid,'role_id'=>$extra]);
        $operator = $this->platformOperator();
        session()->remove(['active_clinic_id','active_clinic_role_id','active_clinic_membership_id']);
        $session = ['identity'=>$this->prefix.'-operator@example.test','user_id'=>$operator,
            'last_check'=>time(),'global_mode'=>true,'cp_ui_locale'=>$locale];
        $path = "/controlplane/users/$user";
        $action = "$path/memberships/$mid/update-role";
        $form = function () use ($session,$path,$action,$new) {
            $page = $this->adminSurface($session,$path);
            $selector = '//form[@action="'.base_url($action).'"]';
            self::assertSame(2, $page->query($selector.'//input[@name="extra_intent" and @required]')->length);
            self::assertStringContainsString($this->prefix.'-inventory', $page->query($selector)->item(0)->textContent);
            $fields = ['role_id'=>(string)$new];
            foreach ($page->query($selector.'//input[@type="hidden"]') as $input) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }
            return $fields;
        };
        $foreign = $this->membership($this->clinicB,$user);
        $old = $form();
        $this->submit($action,$old)->assertRedirect();
        self::assertSame($this->staffRole,(int)$this->membership($clinic,$user)['role_id']);
        $this->submit($action,$form()+['extra_intent'=>'keep'])->assertRedirect();
        self::assertSame($new,(int)$this->membership($clinic,$user)['role_id']);
        self::assertSame([$extra], array_keys(MembershipReview::links([$mid],$this->db)[$mid]));
        $fresh = $form();
        $fresh['record_revision'] = $old['record_revision'];
        $this->submit($action,$fresh+['extra_intent'=>'clear'])->assertRedirect();
        self::assertSame([$extra], array_keys(MembershipReview::links([$mid],$this->db)[$mid]));
        $this->submit($action,$form()+['extra_intent'=>'clear'])->assertRedirect();
        self::assertSame([], MembershipReview::links([$mid],$this->db));
        self::assertSame($foreign,$this->membership($this->clinicB,$user));
    }

    public function testIndependentRoleReviewAndMembershipLifecycle(): void
    {
        $this->installMembershipRoles();
        $this->grantUserView();
        $clinic = $this->clinicA;
        $user = $this->target;
        $stock = $this->customRole('stock', $clinic);
        $foreign = $this->customRole('foreign', $this->clinicB);
        $permission = $this->db->table('permissions')->where(['module'=>'inventory','action'=>'view'])->get()->getRow('id');
        self::assertNotEmpty($permission);
        $this->db->table('role_permissions')->insert(['role_id'=>$stock,'permission_id'=>$permission,'granted'=>1]);
        $service = $this->service();
        $access = new PermissionService($this->db);
        $roles = new \App\Models\RoleModel($this->db);
        $current = fn()=> $this->membershipRevision($clinic,$user);
        $assign = fn(array $extras, string $revision)=> $service->replaceRole($clinic,$user,$this->staffRole,
            $this->actor,$revision,$this->roleReview($this->staffRole),$extras);
        $before = $current();
        foreach ([$foreign,$this->actorRole,$this->staffRole,$this->systemRole('doctor'),$this->systemRole('practice_manager')] as $bad) {
            self::assertFalse($assign([$bad=>$this->roleReview($bad)],$before)['success']);
        }
        $page = $this->page('/users/'.$user.'/edit');
        [$path,$fields] = $this->submission($page,'//form[.//select[@name="role"]]','/users/'.$user.'/update',
            ['role'=>(string)$this->staffRole,'additional_roles'=>[(string)$stock]]);
        $this->submit($path,$fields)->assertRedirect();
        self::assertSame([$this->staffRole,$stock],$access->getEffectiveRoleIds($user));
        self::assertTrue($access->hasPermission($user,'inventory','view'));
        self::assertFalse($assign([], $before)['success']);
        self::assertFalse($service->replaceRole($clinic,$user,$this->staffRole,$this->actor,$current(),
            $this->roleReview($this->staffRole))['success']);
        $audit = $this->db->table('control_plane_audits')->where(['actor_user_id'=>$this->actor,
            'event_type'=>'clinic_member_role_update'])->orderBy('id','DESC')->get()->getRowArray();
        self::assertNotEmpty($audit['ip']);
        self::assertSame([$stock],json_decode($audit['metadata_json'],true)['additional_role_ids']);
        $danger = $this->db->table('permissions')->where(['module'=>'users','action'=>'edit'])->get()->getRow('id');
        self::assertFalse($roles->updateWithPermissions($stock,['description'=>'changed'],[$danger],
            $roles->find($stock),$this->roleReview($stock),$restricted));
        self::assertTrue($restricted);
        self::assertFalse($roles->deleteRole($stock,$this->roleReview($stock)));
        $stale = $current();
        $this->db->table('role_permissions')->where('role_id',$stock)->update(['granted'=>0]);
        self::assertFalse($access->hasPermission($user,'inventory','view'));
        self::assertFalse($assign([], $stale)['success']);
        self::assertTrue($service->removeMembership($clinic,$user,$this->actor,$current())['success']);
        self::assertTrue($service->updateStatus($clinic,$user,'active',$this->actor,$current())['success']);
        self::assertSame([$this->staffRole],$access->getEffectiveRoleIds($user));
        self::assertTrue($roles->deleteRole($stock,$this->roleReview($stock)));
    }

    public function testRoleOffersRejectChangedGrantsAcrossTenantFormsAndAliases(): void
    {
        $this->grantUserView();
        $path = '/users/'.$this->target;
        $role = $this->customRole('offer', $this->clinicA);
        $permission = $this->db->table('permissions')->where(['module'=>'users','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$role, 'permission_id'=>$permission, 'granted'=>0]);
        $form = $this->page($path.'/edit');
        [$update, $fields] = $this->submission($form, '//form[.//select[@name="role"]]', $path.'/update', ['role'=>(string) $role]);
        $original = $this->membership($this->clinicA, $this->target);
        $identity = ['role_revision'=>$this->roleReview($role)] + $this->newIdentity();
        $this->db->table('role_permissions')->where('role_id', $role)->update(['granted'=>1]);
        $audit = $this->auditCount();
        $rejected = $this->submit($update, $fields);
        $rejected->assertRedirect();
        $retry = $this->page($path.'/edit?'.parse_url($rejected->getRedirectUrl(), PHP_URL_QUERY));
        self::assertStringContainsString(lang('UserRole.membershipChanged'), $retry->document->textContent);
        self::assertSame((string) $this->staffRole, $retry->evaluate('string(//select[@name="role"]/option[@selected]/@value)'));
        foreach ([$fields['role_reviews'], '', 'bad', [], json_encode([$role=>$this->roleReview($this->staffRole)])] as $reviews) {
            foreach ([$path.'/inline-update-role', '/users/assign-role'] as $alias) {
                $this->postWithCsrf($alias, [
                    'user_id'=>$this->target, 'role_id'=>$role, 'role_reviews'=>$reviews,
                    'record_revision'=>$fields['record_revision'],
                ])->assertStatus(409);
            }
        }
        $created = $this->service()->createMemberWithIdentity($this->clinicA, $identity, $role, $this->actor);
        self::assertSame('membership_changed', $created['code']);
        self::assertNull($this->createdIdentity());
        self::assertSame($audit, $this->auditCount());
        self::assertSame($original, $this->membership($this->clinicA, $this->target));

        // An unrelated option changing must not invalidate the selected role.
        $this->db->table('roles')->where('id', $role)->update(['description'=>'Changed']);
        $this->postWithCsrf('/users/assign-role', [
            'user_id'=>$this->target, 'role_id'=>$this->actorRole, 'role_reviews'=>$fields['role_reviews'],
            'record_revision'=>$fields['record_revision'],
        ])->assertStatus(200);
        self::assertSame($this->actorRole, (int) $this->membership($this->clinicA, $this->target)['role_id']);
    }

    public function testReactivationChecksTheStoredRoleEvenWhenOnlyItsGrantsChanged(): void
    {
        $service = $this->service();
        $clinic = $this->clinicA;
        $user = $this->target;
        self::assertTrue($service->removeMembership($clinic, $user, $this->actor, $this->membershipRevision($clinic, $user))['success']);
        $review = $this->membershipRevision($clinic, $user);
        $audit = $this->auditCount();
        $permission = $this->db->table('permissions')->where(['module'=>'users','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->staffRole, 'permission_id'=>$permission, 'granted'=>1]);
        self::assertSame('membership_changed', $service->updateStatus($clinic, $user, 'active', $this->actor, $review)['code']);
        self::assertSame('inactive', $this->membership($clinic, $user)['status']);
        self::assertSame($audit, $this->auditCount());
        $fresh = $this->membershipRevision($clinic, $user);
        self::assertTrue($service->updateStatus($clinic, $user, 'active', $this->actor, $fresh)['success']);
        self::assertSame('membership_unchanged', $service->updateStatus($clinic, $user, 'active', $this->actor, $fresh)['code']);
    }

    public function testOldMembershipFormsCannotRestorePriorAccessOrActOnAnotherClinic(): void
    {
        $this->grantUserView();
        $this->login();
        $path = '/users/'.$this->target;
        $role = $this->customRole('revised', $this->clinicA);
        $review = $this->page($path.'/edit');
        [$update, $old] = $this->submission($review, '//form[.//select[@name="role"]]',
            $path.'/update', ['role'=>(string) $this->actorRole]);
        $button = $review->query('//button[@data-management-action and @data-method="POST"]')->item(0);
        self::assertSame($old['record_revision'], $button->getAttribute('data-record-revision'));
        $detail = $this->page($path.'?tab=profile');
        self::assertSame($old['record_revision'], $detail->evaluate('string(//form[@data-staff-role]//input[@name="record_revision"]/@value)'));

        $this->postWithCsrf($update, ['role'=>(string) $role, 'record_revision'=>$old['record_revision'], 'role_reviews'=>$old['role_reviews']])->assertStatus(302);
        $locked = $this->membership($this->clinicA, $this->target);
        self::assertSame($role, (int) $locked['role_id']);
        $count = $this->auditCount();
        $failure = $this->postWithCsrf($update, ['role'=>$old['role'], 'record_revision'=>$old['record_revision'], 'role_reviews'=>$old['role_reviews']]);
        $failure->assertRedirect();
        $again = $this->page($path.'/edit?'.parse_url($failure->getRedirectUrl(), PHP_URL_QUERY));
        self::assertSame((string) $role, $again->evaluate('string(//select[@name="role"]/option[@selected]/@value)'));
        self::assertStringContainsString(lang('UserRole.membershipChanged'), $again->document->textContent);
        self::assertNotSame($old['record_revision'], $again->evaluate('string(//input[@name="record_revision"]/@value)'));

        $foreign = $this->membershipRevision($this->clinicB, $this->target);
        foreach ([$foreign, $old['record_revision'], '', 'broken'] as $token) {
            foreach ([$path.'/inline-update-role', '/users/assign-role', '/users/remove-role'] as $route) {
                $result = $this->postWithCsrf($route, [
                    'user_id'=>$this->target, 'role_id'=>$this->actorRole, 'record_revision'=>$token, 'role_reviews'=>$old['role_reviews'],
                ]);
                $result->assertStatus(409);
                $result->assertJSONFragment(['success'=>false, 'requires_review'=>true], true);
            }
        }
        $hash = csrf_hash();
        $this->withSession()->withHeaders([
            'Cookie'=>config('Security')->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash,
            'X-Requested-With'=>'XMLHttpRequest', 'X-Record-Revision'=>$button->getAttribute('data-record-revision'),
        ])->withBody('{"status":0}')->post($path.'/toggle-status')->assertStatus(409);
        $this->withBody('');
        self::assertSame($locked, $this->membership($this->clinicA, $this->target));
        self::assertSame($foreign, $this->membershipRevision($this->clinicB, $this->target));
        self::assertSame($count, $this->auditCount());

        $fresh = $this->membershipRevision($this->clinicA, $this->target);
        $service = $this->service();
        $remove = fn($proof) => $service->removeMembership($this->clinicA, $this->target, $this->actor, $proof);
        self::assertTrue($remove($fresh)['success']);
        self::assertSame('membership_unchanged', $remove($fresh)['code']);
        $inactive = $this->membershipRevision($this->clinicA, $this->target);
        self::assertTrue($service->updateStatus($this->clinicA, $this->target, 'active', $this->actor, $inactive)['success']);
        // A same-second reversal must not revive a spent removal form.
        $this->db->table('clinic_users')->where('id', $locked['id'])->update(['updated_at'=>$locked['updated_at']]);
        self::assertNotSame($fresh, $this->membershipRevision($this->clinicA, $this->target));
        self::assertSame('membership_changed', $remove($fresh)['code']);
        self::assertSame('active', $this->membership($this->clinicA, $this->target)['status']);
        self::assertSame($foreign, $this->membershipRevision($this->clinicB, $this->target));
    }

    public function testUserManagementRendersMembershipOnlyFormsInEnglishAndArabic(): void
    {
        $this->grantSearchPermissions();
        // Share the CI renderer with onboarding to exercise the platform-to-clinic boundary.
        $onboarding = view('components/email_check_script', [
            'emailCheckUrl'=>base_url('controlplane/onboarding/check-email'),
        ]);
        self::assertStringContainsString('"link":', html_entity_decode($onboarding, ENT_QUOTES));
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
            self::assertSame(1, $rows->query($targetRow . '//a[@class="staff-primary" and contains(@href,"/users/' . $this->target . '")]')->length,
                'The directory must render the staff profile link, even when the error fallback also returns HTTP 200.');
            self::assertSame(lang('UserRole.inactiveMembership', [], $locale),
                trim($rows->evaluate('string(' . $targetRow . '//span[@class="staff-badge inactive"])')));
            $config = $rows->query('//script[contains(@src,"/studio-email-check.js")]')->item(0);
            $this->assertNotNull($config);
            $this->assertSame(base_url('users/check-email'), $config->getAttribute('data-endpoint'));
            $labels = json_decode($config->getAttribute('data-labels'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('link', $labels);
            $this->assertSame(lang('UserRole.existingAccountRestricted', [], $locale), $labels['restricted']);
            $retry = ['first_name'=>"O'Neil", 'email'=>"o'neil@example.test"];
            $this->login();
            session()->set('ui_locale', $locale);
            session()->setFlashdata('_ci_old_input', ['get'=>[], 'post'=>$retry]);
            $attempt = $this->withSession()->get('/users/create');
            $attempt->assertStatus(200);
            foreach ($retry as $value) {
                self::assertStringNotContainsString('value="'.esc($value, 'attr').'"', $attempt->response()->getBody());
            }
            $token = \App\Libraries\FormRetry::issue(session(), 'users/create', ['draft'=>$retry]);
            $attempt = $this->withSession()->get('/users/create?retry='.$token);
            $attempt->assertStatus(200);
            $retryDoc = new \DOMDocument();
            @$retryDoc->loadHTML('<?xml encoding="UTF-8">' . $attempt->response()->getBody());
            $inputs = new \DOMXPath($retryDoc);
            foreach ($retry as $name=>$value) {
                $this->assertSame($value, $inputs->evaluate('string(//input[@name="' . $name . '"]/@value)'));
            }
            $doctor = \App\Libraries\FormRetry::render(session(), ['draft'=>$retry],
                fn() => view('users/partials/doctor_profile', [
                    'person'=>(object) ['id'=>$this->actor, 'email'=>null], 'manageLogin'=>true,
                    'loginRole'=>'Doctor', 'duties'=>'', 'grantRetry'=>true,
                ]));
            @$retryDoc->loadHTML('<?xml encoding="UTF-8">' . $doctor);
            $inputs = new \DOMXPath($retryDoc);
            foreach ($retry as $name=>$value) {
                $this->assertSame($value, $inputs->evaluate('string(//input[@name="' . $name . '"]/@value)'));
            }

            $secret = bin2hex(random_bytes(10));
            $rejected = $this->postWithCsrf('/users/store', $retry + [
                'last_name'=>'Test', 'source_modal'=>'studio_users_create', 'role'=>(string) $this->actorRole,
                'password'=>$secret, 'password_confirm'=>'mismatch',
            ]);
            $rejected->assertStatus(302);
            $retryUrl = $rejected->response()->getHeaderLine('Location');
            self::assertMatchesRegularExpression('~/users\?retry=[a-f0-9]{32}$~D', $retryUrl);
            self::assertStringNotContainsString($secret, serialize(session()->get()));
            $other = $this->withSession()->withHeaders([])->get('/profile');
            self::assertStringNotContainsString('value="'.esc($retry['first_name'], 'attr').'"', $other->response()->getBody());
            $retryList = $this->withSession()->withHeaders([])->get('/users?'.parse_url($retryUrl, PHP_URL_QUERY));
            $retryList->assertStatus(200);
            $directory = $retryList->response()->getBody();
            $this->assertStringNotContainsString($secret, $directory);
            @$retryDoc->loadHTML('<?xml encoding="UTF-8">' . $directory);
            $inputs = new \DOMXPath($retryDoc);
            $dialog = '//dialog[@id="users-create-dialog" and @data-open-on-load="true"]';
            $this->assertSame(1, $inputs->query($dialog . '//*[@data-native-errors]')->length);
            foreach ($retry as $name=>$value) {
                $this->assertSame($value, $inputs->evaluate('string(' . $dialog . '//input[@name="' . $name . '"]/@value)'));
            }
            $this->assertSame(2, $inputs->query($dialog . '//input[@type="password" and not(string(@value))]')->length);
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
        ])->post($path, \Tests\Support\StudioFormInputs::fill($path, $data) + [$config->tokenName => $hash]);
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
        return ['role_revision'=>$this->roleReview($this->staffRole), 'email' => $this->prefix . '-new@example.test', 'password' => 'Synthetic-password-42', 'first_name' => 'Synthetic', 'last_name' => 'New'];
    }
    private function createdIdentity(): ?array { return $this->db->table('users')->where('email', $this->prefix . '-new@example.test')->get()->getRowArray(); }
    private function auditCount(): int { return $this->db->table('control_plane_audits')->where('actor_user_id', $this->actor)->countAllResults(); }
    private function loginReview(int $clinic, int $user): array
    {
        $row = $this->membership($clinic, $user);
        return ['record_revision'=>MembershipReview::activation(MembershipReview::of($row), $this->roleReview((int)$row['role_id']))];
    }

    private function membershipRevision(int $clinic, int $user): string
    {
        $row = $this->membership($clinic, $user);
        $current = MembershipReview::of($row);
        return $row['status'] === 'inactive'
            ? MembershipReview::activation($current, $this->roleReview((int) $row['role_id']))
            : $current;
    }

    private function roleReview(int $role): string
    {
        $model = new \App\Models\RoleModel($this->db);
        return $model::revision($this->db->table('roles')->where('id', $role)->get()->getRowArray(), $model->decisions($role));
    }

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
