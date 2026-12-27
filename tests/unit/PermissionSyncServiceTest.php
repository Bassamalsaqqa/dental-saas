<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PermissionModel;
use App\Models\RoleModel;
use App\Services\PermissionSyncService;
use CodeIgniter\Database\Exceptions\DatabaseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Config/Permissions.php';
require_once __DIR__ . '/../../app/Models/PermissionModel.php';
require_once __DIR__ . '/../../app/Models/RoleModel.php';
require_once __DIR__ . '/../../app/Services/PermissionSyncService.php';

// No CI bootstrap, model constructor, query engine or connection.
final class PermissionSyncServiceTest extends TestCase
{
    private PermissionSyncService $service;
    private MemoryPermissions $permissions;
    private MemoryRoles $roles;
    private MemoryAssignments $links;

    protected function setUp(): void
    {
        $this->permissions = new MemoryPermissions();
        $this->links = new MemoryAssignments();
        $this->roles = new MemoryRoles($this->links);
        $this->service = new class($this->permissions, $this->roles) extends PermissionSyncService {
            public function __construct($permissions, $roles)
            {
                $this->permissionModel = $permissions;
                $this->roleModel = $roles;
            }
        };
    }

    public function testBothPathsPreserveDenialsAndRepeatWithoutWrites(): void
    {
        $this->service->syncPermissions();
        $view = $this->permissions->rows['dashboard.view']['id'];
        $this->links->rows = [1 => [$view => 0], 2 => [$view => '0']];
        $tenant = $this->roles->rows[3];
        $result = $this->service->fullSync();
        self::assertSame(0, $result['admin_assigned']);
        self::assertSame(0, $this->links->rows[1][$view]);
        self::assertSame('0', $this->links->rows[2][$view]);
        self::assertSame([$view=>0], $this->links->rows[1]);
        self::assertArrayNotHasKey(9999, $this->links->rows[2]);
        self::assertSame([$view=>'0'], $this->links->rows[2]);
        $named = \App\Config\Permissions::getDefaultRoles()['practice_manager']['permissions'];
        $expected = count($this->permissions->findAll()) + array_sum(array_map('count', $named)) - 2;
        self::assertSame($expected, $result['missing_defaults']);
        self::assertSame(0, $this->roles->rows[2]['is_active']);
        self::assertSame($tenant, $this->roles->rows[3]);
        self::assertArrayNotHasKey(3, $this->links->rows);
        self::assertSame(0, $this->roles->updates);
        $writes = $this->links->writes;
        self::assertSame(['permissions_synced'=>0, 'roles_synced'=>0, 'admin_assigned'=>0, 'missing_defaults'=>$expected], $this->service->fullSync());
        self::assertSame($writes, $this->links->writes);
        self::assertSame(0, $this->roles->updates);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['action','VIEW','dashboard.VIEW'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['module','DASHBOARD','DASHBOARD.view'])]
    public function testCollationMatchCannotSupplyNamedPermission(string $field, string $value, string $extra): void
    {
        $this->service->syncPermissions();
        $id = $this->permissions->rows['dashboard.view']['id'];
        $this->links->rows = [2 => [$id => '0']];
        $this->permissions->rows['dashboard.view'][$field] = $value;
        $before = $this->permissions->rows;
        $named = ['patients'=>['view'],'dashboard'=>['view']];
        foreach ([
            fn () => $this->service->syncModulePermissions('dashboard',['view'=>'View']),
            fn () => $this->service->syncPermissions(),
            fn () => $this->service->syncRoles(),
            fn () => $this->service->updateRolePermissions('practice_manager',$named),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Collation-equivalent identifier accepted');
            } catch (\RuntimeException $error) {
                self::assertSame('Permission identifier mismatch for dashboard.view.', $error->getMessage());
            }
            self::assertSame($before, $this->permissions->rows);
            self::assertSame([2 => [$id => '0']], $this->links->rows);
            self::assertSame(0, $this->links->writes);
            self::assertSame(0, $this->roles->replacements);
        }
        $status = $this->service->getSyncStatus();
        self::assertSame(['dashboard.view'], $status['missing_permissions']);
        self::assertSame([$extra], $status['extra_permissions']);
    }

    public function testExactExistingPermissionAndDeniedDefaultAreNoOps(): void
    {
        $this->permissions->rows['dashboard.view'] = ['module'=>'dashboard','action'=>'view','id'=>12];
        $this->links->rows = [2=>[12=>0]];
        self::assertSame(0, $this->service->syncModulePermissions('dashboard',['view'=>'View']));
        $this->roles->ensureDefaultPermission(2, 12);
        self::assertSame([2=>[12=>0]], $this->links->rows);
        self::assertSame(0, $this->links->writes);
    }

    public function testConcurrentPermissionIsExistingOnlyOnExactReread(): void
    {
        foreach (['existing','duplicate','falseDuplicate'] as $mode) {
            $this->permissions->race = $mode;
            self::assertSame(0,$this->service->syncModulePermissions($mode,['view'=>'View']));
            self::assertSame('view',$this->permissions->rows[$mode.'.view']['action']);
            self::assertSame(1, $this->permissions->rereads);
            $this->permissions->rereads = 0;
        }
        $this->permissions->race = '';
        self::assertSame(1,$this->service->syncModulePermissions('new',['view'=>'View']));
    }

    public function testDifferentIdentifierCannotConfirmConcurrentCreation(): void
    {
        $this->permissions->race = 'mismatch';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not create permission example.view.');
        $this->service->syncModulePermissions('example',['view'=>'View']);
    }

    public function testUnrelatedFailureIsNotHiddenByConcurrentCreation(): void
    {
        $this->permissions->race = 'timeout';
        $this->expectException(DatabaseException::class);
        $this->expectExceptionCode(1205);
        $this->service->syncModulePermissions('example',['view'=>'View']);
    }

    public function testFalseTimeoutCannotBeConfirmedByCompetingRow(): void
    {
        $this->permissions->race = 'falseTimeout';
        try {
            $this->service->syncModulePermissions('example', ['view'=>'View']);
            self::fail('Timeout was treated as a competing insert');
        } catch (\RuntimeException $error) {
            self::assertSame(1205, $error->getCode());
            self::assertSame('view', $this->permissions->rows['example.view']['action']);
            self::assertSame(0, $this->permissions->rereads);
        }
    }

    public function testLegacyCreationKeepsFalseOnExistingOrFailedInsert(): void
    {
        $this->permissions->race = 'falseTimeout';
        self::assertFalse($this->permissions->createIfNotExists('example', 'view', 'View'));
        $this->permissions->race = '';
        self::assertFalse($this->permissions->createIfNotExists('example', 'view', 'View'));
    }

    public function testTenantSlugCollisionStopsInitializationWithoutChangingTenant(): void
    {
        $this->roles->rows[3]['slug'] = 'doctor';
        $tenant = $this->roles->rows[3];
        $this->links->rows[3] = [12=>0];
        try {
            $this->service->fullSync();
            self::fail('Expected global slug conflict');
        } catch (\RuntimeException $e) {
            self::assertSame('Could not create role doctor.', $e->getMessage());
        }
        self::assertSame($tenant,$this->roles->rows[3]);
        self::assertSame([12=>0],$this->links->rows[3]);
        self::assertNull($this->roles->getBySlug('doctor',null));
    }

    public function testChangedMetadataIsRepairedOnlyOnce(): void
    {
        $this->roles->rows[2]['is_medical'] = '1';
        $this->service->fullSync();
        $this->service->fullSync();
        self::assertSame(1, $this->roles->updates);
        self::assertSame(0, $this->roles->rows[2]['is_medical']);
        self::assertSame(0, $this->roles->rows[2]['is_active']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['status'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['commit'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['wildcard'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['named'])]
    public function testFailedCreationRollsBackAndRetryInitializesOnlyNewRoles(string $failure): void
    {
        $this->roles->rows = [];
        $this->links->failure = $failure;
        try {
            $this->service->fullSync();
            self::fail('Expected role initialization failure');
        } catch (\RuntimeException $error) {
            self::assertSame(0, $this->links->transDepth);
            self::assertCount($failure === 'named' ? 1 : 0, $this->roles->rows);
            self::assertCount(count($this->roles->rows), $this->links->rows);
        }
        $this->links->failure = '';
        self::assertSame(0, $this->service->fullSync()['missing_defaults']);
        self::assertSame(1, $this->links->rows[1][9999]);
        $id = $this->permissions->rows['patients.view']['id'];
        self::assertSame(1, $this->links->rows[2][$id]);
        unset($this->links->rows[2][$id], $this->links->rows[1][9999]);
        $before = $this->links->rows;
        self::assertSame(0, $this->service->syncRoles($missing));
        self::assertSame(2, $missing);
        self::assertSame($before, $this->links->rows);
    }

    public function testCompetingCreatorOwnsItsAssignmentsEvenAfterRetry(): void
    {
        $winner = $this->roles->rows[1] + ['name'=>'Independent creator'];
        unset($this->roles->rows[1]);
        $this->links->beforeLock = function () use ($winner) {
            $this->roles->rows[1] = $winner;
            $this->links->rows[1] = [9999=>0];
        };
        self::assertGreaterThan(0, $this->service->fullSync()['missing_defaults']);
        self::assertSame($winner, $this->roles->rows[1]);
        self::assertSame([9999=>0], $this->links->rows[1]);
        self::assertSame(0, $this->links->transDepth);
        self::assertGreaterThan(0, $this->service->fullSync()['missing_defaults']);
        self::assertSame([9999=>0], $this->links->rows[1]);
        self::assertSame(1, $this->service->updateRolePermissions('super_admin', ['dashboard'=>['view']]));
        self::assertSame(1, $this->roles->replacements);
        self::assertSame([9999=>0, $this->permissions->rows['dashboard.view']['id']=>1], $this->links->rows[1]);
    }

    public function testExplicitEditCannotFollowSlugToAnotherRole(): void
    {
        $this->service->syncPermissions();
        $this->links->beforeLock = function () {
            $this->roles->rows[2]['slug'] = 'renamed';
            $this->roles->rows[4] = ['id'=>4, 'slug'=>'practice_manager', 'clinic_id'=>null];
        };
        self::assertFalse($this->service->updateRolePermissions('practice_manager', ['dashboard'=>['view']]));
        self::assertSame(0, $this->roles->replacements);
    }

    public function testDuplicateAfterInsertValidationStopsDefaults(): void
    {
        $this->roles->rows = [];
        $this->roles->failure = 'lateDuplicate';
        try {
            $this->service->fullSync();
            self::fail('Duplicate must stop initialization');
        } catch (\RuntimeException $error) {
            self::assertSame('Ambiguous global role identifier.', $error->getMessage());
            self::assertSame(0, $this->links->writes);
            self::assertSame([42], array_keys($this->roles->rows));
            self::assertSame([9999=>0], $this->links->rows[42]);
        }
    }

    public function testCompetingRenameAfterValidationBlocksStoreAndPreservesWinner(): void
    {
        $expected = $this->roles->rows[2];
        $data = ['slug'=>'new_slug', 'name'=>'New role', 'clinic_id'=>null];
        self::assertNull($this->roles->getBySlug('new_slug'));
        $this->links->beforeLock = function () {
            $this->roles->rows[2]['slug'] = 'new_slug';
        };
        self::assertFalse($this->roles->createWithPermissions($data, [12]));
        self::assertFalse($this->roles->updateWithPermissions(2, ['slug'=>'free'], [12], $expected, RoleModel::revision($expected, [])));
        self::assertSame('new_slug', $this->roles->rows[2]['slug']);
        self::assertSame(0, $this->roles->replacements);
        self::assertCount(3, $this->roles->rows);
    }

    public function testRoleWriteRechecksGrantsAfterThePlatformLock(): void
    {
        $expected = $this->roles->rows[2];
        $this->links->rows[2] = [12 => 1, 18 => 1];
        $review = RoleModel::revision($expected, [18 => 1, 12 => '1']);
        self::assertSame($review, RoleModel::revision($expected, [12 => 1, 18 => 1]));
        $this->links->beforeLock = function () {
            $this->links->rows[2][18] = 0;
        };
        try {
            $this->roles->updateWithPermissions(2, ['slug'=>'practice_manager'], [12,18], $expected, $review);
            self::fail('An old description edit restored a revoked permission.');
        } catch (\App\Libraries\RecordChanged) {
            self::assertSame([12=>1, 18=>0], $this->links->rows[2]);
            self::assertSame(0, $this->roles->replacements);
            self::assertFalse($this->links->locked);
        }
    }

    public function testAddedDenialBlocksAnOlderEditAndSurvivesTheFreshEdit(): void
    {
        $role = $this->roles->rows[2];
        $this->links->rows[2] = [12 => 1];
        $revision = RoleModel::revision($role, [12 => 1]);
        $this->links->beforeLock = function () {
            $this->links->rows[2][19] = 0;
        };
        try {
            $this->roles->updateWithPermissions(2, ['description'=>'old'], [12], $role, $revision);
            self::fail('A newly recorded denial was ignored.');
        } catch (\App\Libraries\RecordChanged) {
            self::assertSame([12 => 1, 19 => 0], $this->links->rows[2]);
            self::assertSame(0, $this->roles->replacements);
        }

        $fresh = RoleModel::revision($role, [12 => 1, 19 => 0]);
        self::assertTrue($this->roles->updateWithPermissions(2, ['description'=>'new'], [12], $role, $fresh));
        self::assertSame([12 => 1, 19 => 0], $this->links->rows[2]);
        self::assertSame(0, $this->links->writes);
    }

    public function testCompetingStoreBlocksRenameAndSuccessfulEditStillWorks(): void
    {
        $expected = $this->roles->rows[2];
        $this->links->beforeLock = function () {
            $this->roles->rows[4] = ['id'=>4, 'slug'=>'taken', 'clinic_id'=>null];
        };
        self::assertFalse($this->roles->updateWithPermissions(2, ['slug'=>'taken'], [12], $expected, RoleModel::revision($expected, []), $restricted));
        self::assertFalse($restricted);
        self::assertSame($expected, $this->roles->rows[2]);
        self::assertSame(0, $this->roles->replacements);
        self::assertTrue($this->roles->updateWithPermissions(2, ['slug'=>'free'], [12], $expected, RoleModel::revision($expected, [])));
        self::assertSame(1, $this->roles->replacements);
        self::assertFalse($this->links->locked);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['ambiguous'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['wrongId'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['timeout'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['release'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['rollback'])]
    public function testUncertainIdentityOrLockFailureStopsSync(string $mode): void
    {
        $this->links->failure = $mode;
        if ($mode === 'ambiguous') {
            $this->roles->rows[4] = ['id'=>4] + $this->roles->rows[1];
        } elseif ($mode === 'wrongId' || $mode === 'rollback') {
            $this->roles->rows = [];
            $this->roles->failure = 'wrongId';
        }
        $before = $this->roles->rows;
        try {
            $this->service->fullSync();
            self::fail('Expected failure');
        } catch (\RuntimeException $error) {
            self::assertSame(0, $this->links->writes);
            self::assertSame($before, $this->roles->rows);
            self::assertFalse($this->links->locked);
            self::assertSame(in_array($mode, ['timeout','release','rollback'], true), $this->links->closed);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['rollback',false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['throwRollback',true])]
    public function testLostTransactionPreservesPrimaryAndRequiresStatusReset(string $failure, bool $failInitialize): void
    {
        $this->links->failure = $failure;
        $this->links->failInitialize = $failInitialize;
        $primary = new \RuntimeException('Write failed');
        try {
            $this->roles->withGlobalRole('super_admin', function () use ($primary) {
                $this->links->rows[1] = [15=>1];
                throw $primary;
            });
            self::fail('Expected write failure');
        } catch (\RuntimeException $error) {
            self::assertSame($primary, $error);
        }
        self::assertSame([], $this->links->rows);
        self::assertSame(1, $this->links->rollbacks);
        self::assertSame(0, $this->links->transDepth);
        self::assertFalse($this->links->transStatus());
        self::assertFalse($this->links->locked);
        $this->links->failure = '';
        $this->links->failInitialize = false;
        $this->links->resetTransStatus();
        self::assertTrue($this->roles->withGlobalRole('super_admin', fn ($role) => $role['id'] === 1));
    }

    public function testFailedCancellationDoesNotRetryRollback(): void
    {
        $this->links->failure = 'rollback';
        try {
            $this->roles->withGlobalRole('super_admin', fn () => false);
            self::fail('Expected cancellation failure');
        } catch (\RuntimeException $error) {
            self::assertSame('Could not cancel role write.', $error->getMessage());
        }
        self::assertSame(1, $this->links->rollbacks);
        self::assertSame(0, $this->links->transDepth);
        self::assertFalse($this->links->transStatus());
    }

    public function testReleaseFailureAfterCreationDoesNotUndoOrRegrant(): void
    {
        $data = ['name'=>'New global', 'slug'=>'new_global','is_system'=>1,'is_medical'=>0];
        $this->links->failure = 'release';
        try {
            $this->roles->syncGlobalRole($data, [11,12,13]);
            self::fail('Expected release failure');
        } catch (\RuntimeException $error) {
            self::assertSame('Could not release global role lock.', $error->getMessage());
        }
        self::assertSame(0, $this->links->rollbacks);
        self::assertSame([11=>1,12=>1,13=>1], $this->links->rows[4]);
        $this->links->failure = '';
        unset($this->links->rows[4][11]);
        $this->links->rows[4][12] = 0;
        self::assertSame(1, $this->roles->syncGlobalRole($data, [11,12,13]));
        self::assertSame([12=>0,13=>1], $this->links->rows[4]);
    }

    public function testReleaseFailureCannotMaskWriteFailure(): void
    {
        $this->links->failure = 'release';
        $primary = new \RuntimeException('Write failed');
        try {
            $this->roles->withGlobalRole('super_admin', fn () => throw $primary);
            self::fail('Expected write failure');
        } catch (\RuntimeException $error) {
            self::assertSame($primary, $error);
        }
        self::assertTrue($this->links->closed);
    }

    public function testConcurrentDenialWins(): void
    {
        foreach (['duplicate', 'exception'] as $index => $mode) {
            $this->links->failure = $mode;
            $id = $index + 1;
            self::assertTrue($this->roles->ensureDefaultPermission(1, $id));
            self::assertSame('0', $this->links->rows[1][$id]);
        }
    }

    public function testEqualCountsWithDifferentKeys(): void
    {
        $this->service->fullSync();
        $initial = $this->service->getSyncStatus();
        self::assertTrue($initial['permissions_synced']);
        self::assertTrue($initial['roles_synced']);
        $this->permissions->rows['dashboard.view']['action'] = 'other';
        $this->roles->rows[2]['slug'] = 'other';
        $status = $this->service->getSyncStatus();
        self::assertSame($status['config_permissions'], $status['db_permissions']);
        self::assertFalse($status['permissions_synced']);
        self::assertSame(['dashboard.view'], $status['missing_permissions']);
        self::assertSame(['dashboard.other'], $status['extra_permissions']);
        self::assertFalse($status['roles_synced']);
        self::assertSame(['practice_manager'], $status['missing_roles']);
        self::assertSame(['other'], $status['extra_roles']);
    }

    public static function failures(): iterable
    {
        foreach (['permission', 'module', 'insert', 'update', 'named', 'wildcard'] as $mode) {
            yield $mode => [$mode];
        }
    }

    #[DataProvider('failures')]
    public function testWriteFailureStopsSuccess(string $mode): void
    {
        $this->permissions->fail = in_array($mode, ['permission', 'module'], true);
        $this->roles->failure = $this->links->failure = $mode;
        $this->roles->rows[2]['is_system'] = 0;
        if (in_array($mode, ['named','wildcard'], true)) $this->roles->rows = [];
        $this->expectException(\RuntimeException::class);
        if ($mode === 'module') {
            $this->service->syncModulePermissions('example', ['view'=>'View']);
            return;
        }
        $this->service->fullSync();
    }
}

final class MemoryPermissions extends PermissionModel
{
    public array $rows = [];
    public bool $fail = false;
    public string $race = '';

    public int $rereads = 0;
    private array $lookups = [];

    public function __construct() { $this->db = $this; }

    public function error(): array
    {
        return ['code' => $this->race === 'falseDuplicate' ? 1062 : 1205];
    }

    public function exists($module, $action)
    {
        if ($this->race === 'existing') {
            $this->rows["$module.$action"] = compact('module', 'action') + ['id'=>1];
        }
        return isset($this->rows["$module.$action"]);
    }

    public function getByModuleAction($module, $action)
    {
        if (isset($this->lookups["$module.$action"])) {
            $this->rereads++;
        }
        $this->lookups["$module.$action"] = true;
        return $this->rows["$module.$action"] ?? null;
    }

    public function getSystemPermissions() { return array_values($this->rows); }
    public function findAll(?int $limit = null, int $offset = 0) { return [...$this->getSystemPermissions(), ['id'=>9999]]; }

    public function insert($row = null, bool $returnID = true)
    {
        $module = $row['module'];
        $action = $row['action'];
        if ($this->fail) {
            return false;
        }
        $id = count($this->rows) + 1;
        $this->rows["$module.$action"] = compact('module', 'action', 'id');
        if ($this->race === 'mismatch') {
            $this->rows["$module.$action"]['action'] = strtoupper($action);
        }
        return match ($this->race) {
            'falseDuplicate', 'falseTimeout' => false,
            'mismatch' => throw new DatabaseException('Duplicate', 1062),
            'duplicate' => throw new DatabaseException('Duplicate',1062),
            'timeout' => throw new DatabaseException('Timeout',1205),
            default => $id,
        };
    }
}

final class MemoryRoles extends RoleModel
{
    public int $replacements = 0;

    public function identityErrors(array $data, ?int $clinicId, ?int $ignoreId): array
    {
        return [];
    }

    public function assignPermissions($roleId, $permissions)
    {
        $this->replacements++;
        return parent::assignPermissions($roleId, $permissions);
    }

    public int $updates = 0;
    public string $failure = '';
    public array $rows = [];

    public function __construct(MemoryAssignments $links)
    {
        $this->db = $links;
        $links->roles = $this;
        $base = ['is_system'=>'1', 'is_medical'=>'0', 'is_active'=>0, 'clinic_id'=>null];
        $this->rows = [
            1 => ['id'=>1, 'slug'=>'super_admin'] + $base,
            2 => ['id'=>2, 'slug'=>'practice_manager'] + $base,
            3 => ['id'=>3, 'slug'=>'tenant_doctor', 'clinic_id'=>42] + $base,
        ];
    }

    public function getBySlug($slug, $clinicId = null)
    {
        foreach ($this->rows as $row) {
            if ($row['slug'] === $slug && $row['clinic_id'] === $clinicId) {
                return $row;
            }
        }
        return null;
    }

    public function getSystemRoles()
    {
        return array_filter($this->rows, static fn ($row) => $row['clinic_id'] === null && $row['is_system']);
    }

    public function insert($row = null, bool $returnID = true)
    {
        // Model validation can reject tenant collisions. SQL alone permits duplicate NULL scopes.
        $tenant = array_filter($this->rows, static fn ($r) => $r['clinic_id'] !== null);
        if ($this->failure === 'insert' || in_array($row['slug'], array_column($tenant, 'slug'), true)) {
            return false;
        }
        if ($this->failure === 'lateDuplicate') {
            $this->db->commitCompetitor(['id'=>42, 'name'=>'Other creator'] + $row);
        }
        $id = count($this->rows) + 1;
        $this->rows[$id] = ['id'=>$id] + $row;
        return $this->failure === 'wrongId' ? 42 : $id;
    }

    public function update($id = null, $row = null): bool
    {
        $this->updates++;
        if ($this->failure === 'update') {
            return false;
        }
        $this->rows[$id] = $row + $this->rows[$id];
        return true;
    }
}

final class MemoryAssignments
{
    public array $rows = [];
    public int $writes = 0;
    public string $failure = '';
    private array $key;
    public MemoryRoles $roles;
    public int $transDepth = 0;
    private array $snapshot;

    public string $DBDriver = 'MySQLi';
    public bool $locked = false;
    public bool $closed = false;
    public ?\Closure $beforeLock = null;

    public function tableExists(string $name): bool
    {
        if ($name !== 'clinic_membership_roles') throw new \LogicException('Unexpected table');
        return false; // Legacy installation.
    }

    public function query($sql, $args)
    {
        if (str_contains($sql, '_LOCK(') && $args !== ['denta.global-role-writes']) {
            throw new \LogicException('Unexpected lock name');
        }
        if ($sql === 'SELECT GET_LOCK(?, 5) AS acquired' && !$this->locked && !$this->transDepth) {
            $before = $this->beforeLock;
            $this->beforeLock = null;
            if ($before) $before();
            $this->locked = $this->failure !== 'timeout';
            $rows = [['acquired'=>(int) $this->locked]];
        } elseif ($sql === 'SELECT RELEASE_LOCK(?) AS released' && $this->locked && !$this->transDepth) {
            $this->locked = false;
            $rows = [['released'=>(int) ($this->failure !== 'release')]];
        } elseif (str_starts_with($sql, 'SELECT permission_id, granted FROM role_permissions WHERE role_id = ?')
            && str_ends_with($sql, ' FOR UPDATE') && $this->locked && $this->transDepth === 1) {
            $rows = [];
            foreach ($this->rows[$args[0]] ?? [] as $id => $granted) {
                $rows[] = ['permission_id' => $id, 'granted'=>$granted];
            }
        } elseif ($sql === 'SELECT * FROM roles WHERE clinic_id IS NULL AND slug = ? LIMIT 2 FOR UPDATE'
            && $this->locked && $this->transDepth === 1) {
            $rows = array_values(array_filter($this->roles->rows,
                static fn ($r) => $r['clinic_id'] === null && strcasecmp($r['slug'], $args[0]) === 0));
        } else {
            throw new \LogicException('Unexpected query or transaction order');
        }
        return new class($rows) {
            public function __construct(private array $rows) {}
            public function getRowArray() { return $this->rows[0]; }
            public function getResultArray() { return $this->rows; }
        };
    }

    public function close()
    {
        if ($this->transDepth) [$this->rows, $this->roles->rows] = $this->snapshot;
        $this->closed = true;
        $this->locked = false;
    }

    public int $rollbacks = 0;
    public bool $lost = false;
    public bool $failInitialize = false;

    public function reconnect(): void
    {
        if (!$this->closed || !$this->transDepth) {
            throw new \LogicException('Expected a closed socket with outstanding depth');
        }
        $this->transDepth = 0;
        $this->lost = true;
        if ($this->failInitialize) {
            throw new \RuntimeException('Initialization failed');
        }
    }

    public function resetTransStatus(): void
    {
        $this->lost = false;
    }

    public function commitCompetitor(array $role): void
    {
        // This independent commit survives rollback of the caller.
        $this->snapshot[1][42] = $this->roles->rows[42] = $role;
        $this->snapshot[0][42] = $this->rows[42] = [9999=>0];
    }

    public function transBegin()
    {
        $this->snapshot = [$this->rows, $this->roles->rows];
        $this->transDepth = 1;
        return true;
    }
    public function transStatus() { return !$this->lost && $this->failure !== 'status'; }
    public function transCommit()
    {
        if ($this->failure === 'commit') return false;
        $this->transDepth = 0;
        return true;
    }
    public function transRollback()
    {
        $this->rollbacks++;
        if ($this->failure === 'throwRollback') throw new \RuntimeException('Rollback threw');
        if ($this->failure === 'rollback') return false;
        [$this->rows, $this->roles->rows] = $this->snapshot;
        $this->transDepth = 0;
        return true;
    }
    public function getResultArray()
    {
        return array_map(fn ($id) => ['permission_id'=>$id], array_keys($this->rows[$this->key['role_id']] ?? []));
    }

    public function table($table)
    {
        if ($table !== 'role_permissions') {
            throw new \LogicException('Unexpected table');
        }
        return $this;
    }

    public function where($key, $value = null)
    {
        if ($key === 'granted') $this->key['granted'] = $value;
        else $this->key = is_array($key) ? $key : [$key=>$value];
        return $this;
    }

    public function groupStart() { return $this; }
    public function groupEnd() { return $this; }
    public function orWhereIn($key, $values)
    {
        $this->key[$key] = $values;
        return $this;
    }

    public function delete()
    {
        $id = $this->key['role_id'];
        foreach ($this->rows[$id] ?? [] as $permission=>$decision) {
            if ($decision === $this->key['granted'] || in_array($permission, $this->key['permission_id'] ?? [], true)) {
                unset($this->rows[$id][$permission]);
            }
        }
        return true;
    }

    public function insertBatch(array $rows)
    {
        foreach ($rows as $row) {
            if (!$this->insert($row)) return false;
        }
        return count($rows);
    }
    public function get() { return $this; }
    public function error() { return ['code'=>$this->failure === 'duplicate' ? 1062 : 1205]; }

    public function getRowArray()
    {
        $value = $this->rows[$this->key['role_id']][$this->key['permission_id']] ?? null;
        return $value === null ? null : ['granted'=>$value];
    }

    public function insert($row)
    {
        $this->writes++;
        $role = $row['role_id'];
        $permission = $row['permission_id'];
        if ($this->failure === 'duplicate' || $this->failure === 'exception') {
            $this->rows[$role][$permission] = '0';
            if ($this->failure === 'exception') {
                throw new DatabaseException('Duplicate', 1062);
            }
            return false;
        }
        if (!empty($this->rows[$role]) && (($role === 1 && $this->failure === 'wildcard')
            || ($role === 2 && $this->failure === 'named'))) {
            return false;
        }
        $this->rows[$role][$permission] = $row['granted'];
        return true;
    }
}
