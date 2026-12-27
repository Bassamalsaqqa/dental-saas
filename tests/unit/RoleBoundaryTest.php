<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\RoleModel;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/** Explicit synthetic :memory: fixtures only. Does not certify MySQL locks or routed middleware. */
final class RoleBoundaryTest extends CIUnitTestCase
{
    private $sqlite;
    private RoleModel $roles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sqlite = Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
        $this->sqlite->initialize();
        $this->sqlite->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, description TEXT, clinic_id INTEGER NULL, slug TEXT, is_system INTEGER, is_active INTEGER)');
        $this->sqlite->query('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT)');
        $this->sqlite->query('CREATE TABLE clinic_users (id INTEGER PRIMARY KEY, clinic_id INTEGER, user_id INTEGER, role_id INTEGER, status TEXT, created_at TEXT)');
        $this->sqlite->query('CREATE TABLE user_roles (id INTEGER PRIMARY KEY, user_id INTEGER, role_id INTEGER, is_active INTEGER, assigned_at TEXT, expires_at TEXT)');
        foreach ([[1, null, 'template', 1], [2, 10, 'custom_a', 0], [3, 20, 'custom_b', 0], [4, null, 'super_admin', 1], [5, null, 'custom_global', 0]] as [$id, $clinic, $slug, $system]) {
            $this->sqlite->table('roles')->insert(['id' => $id, 'clinic_id' => $clinic, 'slug' => $slug, 'is_system' => $system, 'is_active' => 1]);
        }
        $this->roles = new RoleModel($this->sqlite);
    }

    protected function tearDown(): void
    {
        $this->sqlite->close();
        parent::tearDown();
    }

    public function testPlatformMembershipOptionsKeepRolesInsideTheirOwnClinic(): void
    {
        $this->sqlite->query('UPDATE roles SET is_active=0 WHERE id=5');
        $directory = $this->roles->platformMembershipRoles([10,20], [10,20]);
        self::assertSame([1,2], array_column($directory['choices'][10], 'id'));
        self::assertSame([1,3], array_column($directory['choices'][20], 'id'));
        self::assertSame('custom_global', $directory['roles'][5]['slug']);
        self::assertArrayNotHasKey(3, $this->roles->platformMembershipRoles([10], [10])['roles']);
        $one = $this->roles->platformMembershipRoles([10,20], [20]);
        self::assertSame([1,2], array_column($one['assignable'], 'id'));
        self::assertSame([null,10], array_column($one['assignable'], 'clinic'));
        self::assertArrayNotHasKey(10, $one['choices']);
    }

    public function testPermissionMaintenanceUsesControlPlanePostOnly(): void
    {
        $routes = service('routes', false);
        $routes->loadRoutes();
        $writes = ['controlplane/roles/sync' => 'sync', 'rbac/sync' => 'sync', 'rbac/init' => 'init'];
        foreach (['GET', 'HEAD'] as $verb) {
            foreach (['roles/sync', ...array_keys($writes)] as $path) {
                self::assertArrayNotHasKey($path, $routes->getRoutes($verb));
            }
        }
        self::assertArrayNotHasKey('roles/sync', $routes->getRoutes('POST'));
        foreach ($writes as $path => $action) {
            self::assertStringEndsWith('SyncController::' . $action, $routes->getRoutes('POST')[$path]);
            self::assertContains('controlplane', $routes->getFiltersForRoute($path, 'POST'));
        }
        foreach (['rbac/status', 'rbac/setup'] as $path) {
            self::assertContains('controlplane', $routes->getFiltersForRoute($path, 'GET'));
        }
    }

    public function testReadableRoleScope(): void
    {
        self::assertSame(2, $this->roles->findReadableRole(2, 10)['id']);
        self::assertSame(1, $this->roles->findReadableRole(1, 10)['id']);
        self::assertNull($this->roles->findReadableRole(3, 10));
        self::assertNull($this->roles->findReadableRole(4, 10));
        self::assertNull($this->roles->findReadableRole(1, null));
        self::assertNull($this->roles->findReadableRole(1, 0));
        self::assertNull($this->roles->findReadableRole(2, null, true));
        self::assertSame(4, $this->roles->findReadableRole(4, null, true)['id']);
    }

    public function testTenantUsersAndCountsIgnoreLegacyRoleAndOtherClinics(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->sqlite->table('users')->insert(['id' => $id, 'first_name' => 'Synthetic']);
        }
        foreach ([[1, 10, 1, 2, 'active'], [2, 10, 2, 1, 'active'], [3, 20, 3, 2, 'active'], [4, 10, 3, 2, 'inactive']] as [$id, $clinic, $user, $role, $status]) {
            $this->sqlite->table('clinic_users')->insert(['id' => $id, 'clinic_id' => $clinic, 'user_id' => $user, 'role_id' => $role, 'status' => $status]);
        }
        $this->sqlite->table('user_roles')->insert(['id' => 1, 'user_id' => 2, 'role_id' => 2, 'is_active' => 1]);
        self::assertSame(1, $this->roles->getUserCount(2, 10));
        self::assertSame([1], array_column($this->roles->getUsers(2, 10), 'id'));
        self::assertSame(0, $this->roles->getUserCount(2, 0));
        self::assertSame([], $this->roles->getUsers(2, 0));
    }

    public function testDeleteAvailabilityAlsoRespectsInactiveAndHistoricalReferences(): void
    {
        $this->sqlite->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY)');
        $this->sqlite->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        $rows = fn(?int $clinic) => array_column($this->roles->directory($clinic, $clinic === null)['rows'], null, 'id');
        self::assertTrue($rows(10)[2]['can_delete']);
        self::assertFalse($rows(10)[1]['can_delete']);
        self::assertFalse($rows(10)[5]['can_delete']);
        self::assertTrue($rows(null)[5]['can_delete']);
        $this->sqlite->query("INSERT INTO clinic_users (clinic_id,user_id,role_id,status) VALUES (10,6,2,'inactive'),(20,8,5,'active')");
        foreach ([$rows(10)[2],$rows(null)[5]] as $record) {
            self::assertSame(0, $record['user_count']);
            self::assertFalse($record['can_delete']);
        }
        $this->sqlite->query("DELETE FROM clinic_users WHERE role_id=2");
        $this->sqlite->query("INSERT INTO user_roles (user_id,role_id,is_active) VALUES (3,2,0)");
        self::assertFalse($rows(10)[2]['can_delete']);
    }

    public function testRoleDirectoryCountsStayScoped(): void
    {
        $this->sqlite->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY)');
        $this->sqlite->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        $this->sqlite->query('INSERT INTO permissions VALUES (41), (42)');
        $this->sqlite->query('INSERT INTO role_permissions VALUES (1,41,1), (1,42,0), (1,49,1), (2,42,1), (3,41,1)');
        $this->sqlite->query("INSERT INTO clinic_users (clinic_id,user_id,role_id,status) VALUES
            (10,7,1,'active'), (20,9,1,'active'), (10,6,2,'inactive'), (10,3,2,'active'), (20,8,3,'active')");
        $this->sqlite->query('INSERT INTO user_roles (user_id,role_id,is_active) VALUES (7,1,1), (8,1,1), (9,1,0)');
        $clinic = array_column($this->roles->directory(10, false)['rows'], null, 'id');
        self::assertEqualsCanonicalizing([1,2,5], array_keys($clinic));
        self::assertSame(1, $clinic[1]['user_count']);
        self::assertSame(1, $clinic[1]['permission_count']);
        self::assertSame(RoleModel::revision($clinic[1], [41=>1,42=>0,49=>1]), $clinic[1]['revision']);
        self::assertSame([41=>1,42=>0,49=>1], $this->roles->decisions(1));
        self::assertSame(1, $clinic[2]['user_count']);
        self::assertSame(0, $clinic[5]['permission_count']);
        $platform = array_column($this->roles->directory(null, true)['rows'], null, 'id');
        self::assertEqualsCanonicalizing([1,4,5], array_keys($platform));
        self::assertSame(2, $platform[1]['user_count']);
        self::assertSame([], $this->roles->directory(null, false)['rows']);
        self::assertSame([], $this->roles->directory(10, true)['rows']);
    }

    public function testLocalizedDirectoryMatchesOnlyCanonicalNamesWithPadding(): void
    {
        $this->sqlite->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY)');
        $this->sqlite->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        foreach ([6=>" READ  \t Only ", 7=>'Custom'] as $id=>$name) {
            $this->sqlite->table('roles')->insert(['id'=>$id, 'name'=>$name, 'slug'=>'read_only',
                'clinic_id'=>null, 'is_system'=>1, 'is_active'=>1]);
        }
        $language = service('language');
        $locale = $language->getLocale();
        try {
            $language->setLocale('ar');
            foreach (['  للقراءة   فقط ', ' read   only '] as $search) {
                $rows = $this->roles->directory(10, false, compact('search'))['rows'];
                self::assertSame([6], array_column($rows, 'id'));
            }
        } finally {
            $language->setLocale($locale);
        }
    }

    public function testDirectoryBoundsRowsBeforeCountingAndRestoresAnArabicSearch(): void
    {
        $this->sqlite->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY)');
        $this->sqlite->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        for ($id = 20; $id <= 122; ++$id) {
            $this->sqlite->table('roles')->insert([
                'id' => $id, 'name' => 'طبيب أسنان', 'description' => 'مشترك', 'slug' => 'staff_' . $id,
                'is_active' => $id !== 121, 'clinic_id' => $id === 122 ? 20 : 10,
            ]);
        }

        $filters = ['status' => 'active', 'search' => 'أسنان'];
        $first = $this->roles->directory(10, false, $filters);
        self::assertSame(101, $first['total']);
        self::assertSame(2, $first['pages']);
        self::assertSame(range(20, 119), array_column($first['rows'], 'id'));
        $last = $this->roles->directory(10, false, $filters, 999);
        self::assertSame(2, $last['page']);
        self::assertSame([120], array_column($last['rows'], 'id'));
        $inactive = $this->roles->directory(10, false, ['search' => 'مشترك', 'status' => 'inactive']);
        self::assertSame([121], array_column($inactive['rows'], 'id'));
        self::assertSame(0, $this->roles->directory(null, true, $filters)['total']);
        self::assertSame(0, $this->roles->directory(10, false, ['search' => '%'])['total']);
    }

    private function deletionModel(): RoleModel
    {
        $this->sqlite->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY)');
        $this->sqlite->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        // Only the lock seam is replaced: the production transaction/reference/delete logic runs.
        return new class($this->sqlite) extends RoleModel {
            protected function lockDeletionRole($id, $clinicId)
            {
                return $this->find($id);
            }
        };
    }

    public function testAdditionalAssignmentCountsOnceAndBlocksDeletionEvenWhenInactive(): void
    {
        $this->sqlite->query('CREATE TABLE clinic_membership_roles (id INTEGER PRIMARY KEY, membership_id INTEGER, role_id INTEGER)');
        $this->sqlite->query("INSERT INTO users VALUES (7,'Member')");
        $this->sqlite->query("INSERT INTO clinic_users VALUES (10,10,7,1,'active',NULL)");
        $this->sqlite->query('INSERT INTO clinic_membership_roles VALUES (1,10,2)');
        $roles = $this->deletionModel();
        $this->sqlite->query('ALTER TABLE users ADD active INTEGER DEFAULT 1');
        $this->sqlite->query('ALTER TABLE permissions ADD module TEXT');
        $this->sqlite->query('ALTER TABLE permissions ADD action TEXT');
        $directory = fn()=>array_column($roles->directory(10,false)['rows'],null,'id')[2];
        self::assertSame(1,$directory()['user_count']);
        self::assertTrue($roles->hasSupplementalAssignments(2));
        self::assertSame(1,$roles->getUserCount(2,10));
        self::assertCount(1,$roles->getUsers(2,10));
        self::assertSame(0,$roles->getUserCount(2,20));
        foreach (["is_active=0","slug='practice_manager'"] as $change) {
            $this->sqlite->transBegin();
            $this->sqlite->query("UPDATE roles SET $change WHERE id=2");
            self::assertSame(0,$roles->getUserCount(2,10));
            self::assertCount(0,$roles->getUsers(2,10));
            self::assertSame(0,$directory()['user_count']);
            self::assertFalse($directory()['can_delete']);
            $this->sqlite->transRollback();
        }
        $this->sqlite->query("UPDATE clinic_users SET status='inactive'");
        self::assertSame(0,$roles->getUserCount(2,10));
        self::assertFalse($directory()['can_delete']);
        self::assertFalse($roles->deleteRole(2,RoleModel::revision($roles->find(2), [])));
        self::assertNotNull($roles->find(2));
    }

    public function testInactiveMembershipAnywherePreventsCascadeDeletion(): void
    {
        $this->sqlite->table('clinic_users')->insert(['id' => 1, 'clinic_id' => 20, 'user_id' => 7, 'role_id' => 2, 'status' => 'inactive']);
        self::assertFalse($this->deletionModel()->deleteRole(2, RoleModel::revision($this->roles->find(2) ?? [], [])));
        self::assertNotNull($this->roles->find(2));
        self::assertSame(1, $this->sqlite->table('clinic_users')->countAllResults());
        self::assertSame(0, $this->sqlite->transDepth);
    }

    public function testInactiveLegacyAssignmentAlsoPreserved(): void
    {
        $this->sqlite->table('user_roles')->insert(['id' => 1, 'user_id' => 7, 'role_id' => 5, 'is_active' => 0]);
        self::assertFalse($this->deletionModel()->deleteRole(5, RoleModel::revision($this->roles->find(5) ?? [], [])));
        self::assertNotNull($this->roles->find(5));
        self::assertSame(1, $this->sqlite->table('user_roles')->countAllResults());
    }

    public function testReplacingAccessPreservesDenialsForOtherPermissionsAndRoles(): void
    {
        $model = $this->deletionModel();
        $this->sqlite->query('INSERT INTO role_permissions VALUES (1,2,1), (2,2,1), (2,4,0), (2,5,0)');
        self::assertSame(1, $model->assignPermissions(2, [4]));
        self::assertSame([4=>1, 5=>0], $model->decisions(2));
        self::assertSame([2=>1], $model->decisions(1));
    }

    public function testRoleDeletionCannotRemoveAnUpdatedSetOfPermissions(): void
    {
        $model = $this->deletionModel();
        $revision = RoleModel::revision($model->find(2), []);
        $this->sqlite->query('INSERT INTO permissions VALUES (4)');
        $this->sqlite->query('INSERT INTO role_permissions VALUES (2,4,1)');
        try {
            $model->deleteRole(2, $revision);
            self::fail('Unexpected removal of a changed role.');
        } catch (\App\Libraries\RecordChanged) {
            self::assertNotNull($model->find(2));
            self::assertSame(0, $this->sqlite->transDepth);
        }
    }

    public function testUnreferencedCustomOnlyAndNestedTransactionRefused(): void
    {
        $model = $this->deletionModel();
        self::assertFalse($model->deleteRole(1, RoleModel::revision($this->roles->find(1) ?? [], [])));
        self::assertFalse($model->deleteRole(4, RoleModel::revision($this->roles->find(4) ?? [], [])));
        self::assertFalse($model->deleteRole(999, RoleModel::revision($this->roles->find(999) ?? [], [])));
        $this->sqlite->transBegin();
        self::assertFalse($model->deleteRole(2, RoleModel::revision($this->roles->find(2) ?? [], [])));
        self::assertSame(1, $this->sqlite->transDepth);
        $this->sqlite->transRollback();
        self::assertTrue($model->deleteRole(2, RoleModel::revision($this->roles->find(2) ?? [], [])));
        self::assertNull($this->roles->find(2));
        self::assertSame(0, $this->sqlite->transDepth);
    }

    public function testPermissionsControllerConcealsForeignRoleBeforePermissionRead(): void
    {
        session()->set(['active_clinic_id' => 10, 'global_mode' => false]);
        $roles = $this->createMock(RoleModel::class);
        $roles->expects(self::once())->method('findReadableRole')->with(3, 10, false)->willReturn(null);
        $roles->expects(self::never())->method('getWithPermissions');
        $permissions = $this->createMock(\App\Services\PermissionService::class);
        $permissions->method('canManageRoles')->willReturn(true);
        $response = $this->controller($roles, $permissions)->getPermissions(3);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'Role not found'], json_decode($response->getBody(), true));
        session()->destroy();
    }

    public function testControlPlaneNeedsGenuinePlatformAuthority(): void
    {
        session()->set(['active_clinic_id' => null, 'global_mode' => true]);
        $roles = $this->createMock(RoleModel::class);
        $roles->expects(self::never())->method('findReadableRole');
        $permissions = $this->createMock(\App\Services\PermissionService::class);
        $permissions->expects(self::once())->method('isSuperAdmin')->with(42)->willReturn(false);
        $permissions->expects(self::never())->method('canManageRoles');
        $response = $this->controller($roles, $permissions)->getPermissions(1);
        self::assertSame(['error' => 'Permission denied'], json_decode($response->getBody(), true));
        session()->destroy();
    }

    public function testPermissionsControllerReturnsOnlyAuthorizedPermissionIds(): void
    {
        session()->set(['active_clinic_id' => 10, 'global_mode' => false]);
        $roles = $this->createMock(RoleModel::class);
        $roles->expects(self::once())->method('findReadableRole')->with(2, 10, false)->willReturn(['id' => 2]);
        $roles->expects(self::once())->method('getWithPermissions')->with(2)->willReturn(['permissions' => [['id' => 8]]]);
        $permissions = $this->createMock(\App\Services\PermissionService::class);
        $permissions->method('canManageRoles')->willReturn(true);
        $response = $this->controller($roles, $permissions)->getPermissions(2);
        self::assertSame(['success' => true, 'permissions' => [8]], json_decode($response->getBody(), true));
        session()->destroy();
    }

    private function controller($roles, $permissions): \App\Controllers\RoleController
    {
        return new class($roles, $permissions) extends \App\Controllers\RoleController {
            public function __construct($roles, $permissions)
            {
                $this->roleModel = $roles;
                $this->permissionService = $permissions;
                $this->response = new \CodeIgniter\HTTP\Response(new \Config\App());
            }
            protected function isLoggedIn() { return true; }
            protected function getCurrentUser() { return (object) ['id' => 42]; }
        };
    }

    public function testUnsupportedLockEngineFailsClosed(): void
    {
        self::assertFalse($this->roles->deleteRole(2, RoleModel::revision($this->roles->find(2) ?? [], [])));
        self::assertNotNull($this->roles->find(2));
        self::assertSame(0, $this->sqlite->transDepth);
    }
}
