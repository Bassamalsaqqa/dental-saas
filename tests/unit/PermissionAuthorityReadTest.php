<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Services\PermissionService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/** Explicit in-memory synthetic SQL only; never opens the configured database. */
final class PermissionAuthorityReadTest extends CIUnitTestCase
{
    private $memoryDb;
    private PermissionService $permissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memoryDb = Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
        foreach ([
            'users (id INTEGER PRIMARY KEY, active INTEGER)',
            'clinics (id INTEGER PRIMARY KEY, status TEXT)',
            'roles (id INTEGER PRIMARY KEY, clinic_id INTEGER NULL, is_active INTEGER, slug TEXT)',
            'clinic_users (id INTEGER PRIMARY KEY, user_id INTEGER, clinic_id INTEGER, role_id INTEGER NULL, status TEXT)',
        ] as $definition) {
            $this->memoryDb->query('CREATE TABLE ' . $definition);
        }
        $this->memoryDb->query('INSERT INTO users VALUES (1,1),(2,1)');
        $this->memoryDb->query("INSERT INTO clinics VALUES (10,'active'),(20,'active')");
        $this->memoryDb->query("INSERT INTO roles VALUES (3,10,1,'staff'),(4,20,1,'staff'),(5,NULL,1,'template'),(6,NULL,1,'super_admin')");
        $this->memoryDb->query("INSERT INTO clinic_users VALUES (1,1,10,3,'active'),(2,1,20,4,'active'),(3,2,10,5,'active')");
        $this->permissions = new PermissionService($this->memoryDb);
    }

    protected function tearDown(): void
    {
        ApiRuntimeContext::clear();
        session()->remove(['user_id', 'impersonation_visit', 'active_clinic_id', 'global_mode', 'is_impersonating', 'impersonated_clinic_id']);
        $this->memoryDb->close();
        parent::tearDown();
    }

    public function testActorClinicAndConnectionNeverReuseAuthority(): void
    {
        self::assertSame(3, $this->permissions->getTenantRoleId(1, 10));
        self::assertSame(4, $this->permissions->getTenantRoleId(1, 20));
        self::assertSame(5, $this->permissions->getTenantRoleId(2, 10));
        self::assertNull($this->permissions->getTenantRoleId(2, 20));
        self::assertNull($this->permissions->getTenantRoleId(0, 10));
        self::assertNull($this->permissions->getTenantRoleId(1, 0));
        $second = Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
        foreach (['users', 'clinics', 'roles', 'clinic_users'] as $table) {
            $schema = $this->memoryDb->query("SELECT sql FROM sqlite_master WHERE name=?", [$table])->getRowArray()['sql'];
            $second->query($schema);
        }
        self::assertNull((new PermissionService($second))->getTenantRoleId(1, 10));
        $second->close();
        $other = new PermissionService($this->memoryDb);
        $this->memoryDb->query('UPDATE clinic_users SET role_id=5 WHERE id=1');
        self::assertSame(5, $other->getTenantRoleId(1, 10));
    }

    public function testEveryAuthorityRevocationIsVisibleImmediately(): void
    {
        foreach ([
            ['users', 'active', 0, 1], ['clinics', 'status', 'inactive', 10],
            ['clinic_users', 'status', 'inactive', 1], ['clinic_users', 'role_id', null, 1],
            ['clinic_users', 'role_id', 999, 1], ['roles', 'is_active', 0, 3],
            ['roles', 'slug', 'super_admin', 3], ['roles', 'clinic_id', 20, 3],
        ] as [$table, $column, $value, $id]) {
            self::assertSame(3, $this->permissions->getTenantRoleId(1, 10));
            $this->memoryDb->transBegin();
            $this->memoryDb->table($table)->where('id', $id)->update([$column => $value]);
            self::assertNull($this->permissions->getTenantRoleId(1, 10), "$table.$column revocation");
            $this->memoryDb->transRollback();
            self::assertSame(3, $this->permissions->getTenantRoleId(1, 10));
        }
        $this->memoryDb->transBegin();
        $this->memoryDb->query('UPDATE clinic_users SET role_id=5 WHERE id=1');
        self::assertSame(5, $this->permissions->getTenantRoleId(1, 10));
        $this->memoryDb->transCommit();
        self::assertSame(5, $this->permissions->getTenantRoleId(1, 10));
        $this->memoryDb->query('DELETE FROM users WHERE id=1');
        self::assertNull($this->permissions->getTenantRoleId(1, 10));
    }

    public function testReadBatchMatchesAliasGrantsAndDoesNotCacheAuthority(): void
    {
        session()->set(['active_clinic_id'=>10,'global_mode'=>false]);
        $db = $this->memoryDb;
        $db->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY, module TEXT, action TEXT, sort_order INTEGER)');
        $db->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        $db->query("INSERT INTO permissions VALUES (1,'finance','read',0),(2,'finance','create',1)");
        $db->query('INSERT INTO role_permissions VALUES (3,1,1),(3,2,0)');
        $checks = [['finance','view'],['finance','create'],['patients','view']];
        $read = fn() => $this->permissions->readPermissions(1, $checks);
        self::assertSame([true,false,false], $read());
        self::assertSame(array_map(fn($check) => $this->permissions->hasPermission(1,...$check), $checks), $read());
        session()->set('active_clinic_id',20);
        self::assertSame([false,false,false], $read());
        session()->set('active_clinic_id',10);
        $db->query('UPDATE role_permissions SET granted=0');
        self::assertSame([false,false,false], $read());
    }

    public function testPermissionGrantIsNotReusedAfterRevocation(): void
    {
        session()->set(['active_clinic_id' => 10, 'global_mode' => false]);
        $roles = $this->createMock(\App\Models\RoleModel::class);
        $roles->method('hasPermission')->willReturnCallback(static fn ($role, $module, $action) => $role === 3);
        (new \ReflectionProperty(PermissionService::class, 'roleModel'))->setValue($this->permissions, $roles);
        self::assertTrue($this->permissions->hasPermission(1, 'users', 'edit'));
        $this->memoryDb->query('UPDATE clinic_users SET role_id=5 WHERE id=1');
        self::assertFalse($this->permissions->hasPermission(1, 'users', 'edit'));
        $this->memoryDb->query('UPDATE clinic_users SET role_id=6 WHERE id=1');
        self::assertFalse($this->permissions->hasPermission(1, 'users', 'edit'));
    }

    public function testAdministratorChecksFreshAccountAndAssignmentTogether(): void
    {
        $db = $this->memoryDb;
        $db->query('CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER, is_active INTEGER, expires_at TEXT)');
        $db->query('INSERT INTO user_roles VALUES (1,6,1,NULL),(2,6,1,NULL)');
        $queries = [];
        $listener = static function ($query) use (&$queries): void { $queries[] = (string) $query; };
        \CodeIgniter\Events\Events::on('DBQuery', $listener);
        try {
            self::assertTrue($this->permissions->isSuperAdmin(1));
            self::assertCount(1, $queries);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
        }
        foreach ([
            "UPDATE users SET active=0 WHERE id=1",
            "UPDATE user_roles SET is_active=0 WHERE user_id=1",
            "UPDATE user_roles SET expires_at='2001-01-01 00:00:00' WHERE user_id=1",
            'DELETE FROM users WHERE id=1',
            'UPDATE roles SET clinic_id=10 WHERE id=6',
            'UPDATE roles SET is_active=0 WHERE id=6',
            "UPDATE roles SET slug='admin' WHERE id=6",
        ] as $change) {
            $db->transBegin();
            $db->query($change);
            self::assertFalse($this->permissions->isSuperAdmin(1));
            self::assertNotContains(1, $this->permissions->platformAdministratorIds([1,2]));
            $db->transRollback();
            self::assertTrue($this->permissions->isSuperAdmin(1));
        }
    }

    public function testValidationUsesOneFreshReadPerInvocation(): void
    {
        $queries = [];
        $listener = static function ($query) use (&$queries): void { $queries[] = (string) $query; };
        \CodeIgniter\Events\Events::on('DBQuery', $listener);
        try {
            self::assertSame(3, $this->permissions->getTenantRoleId(1, 10));
            self::assertCount(1, $queries);
            self::assertSame(3, $this->permissions->getTenantRoleId(1, 10));
            self::assertCount(2, $queries);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
        }
    }

    public function testWebGlobalImpersonationAndApiContextRemainLive(): void
    {
        session()->set(['active_clinic_id' => 10, 'global_mode' => false]);
        self::assertSame([3], $this->permissions->getEffectiveRoleIds(1));
        session()->set('active_clinic_id', 20);
        self::assertSame([4], $this->permissions->getEffectiveRoleIds(1));
        // Mock platform authority only: tenant resolution continues to execute real SQL.
        $service = $this->getMockBuilder(PermissionService::class)->setConstructorArgs([$this->memoryDb])
            ->onlyMethods(['isSuperAdmin', 'getSuperAdminRoleId'])->getMock();
        $service->method('isSuperAdmin')->willReturn(true);
        $service->method('getSuperAdminRoleId')->willReturn(6);
        session()->set('global_mode', true);
        self::assertSame([6], $service->getEffectiveRoleIds(1));
        session()->set(['user_id' => 1, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => 20]);
        self::assertSame([4], $service->getEffectiveRoleIds(1));
        session()->set('impersonation_visit', \App\Libraries\ImpersonationVisit::create(1, 20));
        self::assertSame([6], $service->getEffectiveRoleIds(1));
        session()->set('impersonated_clinic_id', 10);
        self::assertSame([4], $service->getEffectiveRoleIds(1));
        ApiRuntimeContext::setUserId(1);
        ApiRuntimeContext::setClinicId(10);
        self::assertSame([3], $service->getEffectiveRoleIds(1));
        $this->memoryDb->query("UPDATE clinic_users SET status='inactive' WHERE id=1");
        self::assertSame([], $service->getEffectiveRoleIds(1));
    }
}
