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
        $this->sqlite->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, clinic_id INTEGER NULL, slug TEXT, is_system INTEGER, is_active INTEGER)');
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

    private function deletionModel(): RoleModel
    {
        // Only the lock seam is replaced: the production transaction/reference/delete logic runs.
        return new class($this->sqlite) extends RoleModel {
            protected function lockDeletionRole($id, $clinicId)
            {
                return $this->find($id);
            }
        };
    }

    public function testInactiveMembershipAnywherePreventsCascadeDeletion(): void
    {
        $this->sqlite->table('clinic_users')->insert(['id' => 1, 'clinic_id' => 20, 'user_id' => 7, 'role_id' => 2, 'status' => 'inactive']);
        self::assertFalse($this->deletionModel()->deleteRole(2));
        self::assertNotNull($this->roles->find(2));
        self::assertSame(1, $this->sqlite->table('clinic_users')->countAllResults());
        self::assertSame(0, $this->sqlite->transDepth);
    }

    public function testInactiveLegacyAssignmentAlsoPreserved(): void
    {
        $this->sqlite->table('user_roles')->insert(['id' => 1, 'user_id' => 7, 'role_id' => 5, 'is_active' => 0]);
        self::assertFalse($this->deletionModel()->deleteRole(5));
        self::assertNotNull($this->roles->find(5));
        self::assertSame(1, $this->sqlite->table('user_roles')->countAllResults());
    }

    public function testUnreferencedCustomOnlyAndNestedTransactionRefused(): void
    {
        $model = $this->deletionModel();
        self::assertFalse($model->deleteRole(1));
        self::assertFalse($model->deleteRole(4));
        self::assertFalse($model->deleteRole(999));
        $this->sqlite->transBegin();
        self::assertFalse($model->deleteRole(2));
        self::assertSame(1, $this->sqlite->transDepth);
        $this->sqlite->transRollback();
        self::assertTrue($model->deleteRole(2));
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
        self::assertFalse($this->roles->deleteRole(2));
        self::assertNotNull($this->roles->find(2));
        self::assertSame(0, $this->sqlite->transDepth);
    }
}
