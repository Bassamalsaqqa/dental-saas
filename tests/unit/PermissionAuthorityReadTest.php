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
        self::assertSame($read(), $this->permissions->readPermissions(1, $checks, patientFinance: true));
        self::assertSame(array_map(fn($check) => $this->permissions->hasPermission(1,...$check), $checks), $read());
        session()->set('active_clinic_id',20);
        self::assertSame([false,false,false], $read());
        session()->set('active_clinic_id',10);
        $db->query('UPDATE role_permissions SET granted=0');
        self::assertSame([false,false,false], $read());
    }

    public function testReviewedRoleChoicesMatchDoctorAccessInBothLanguages(): void
    {
        $db = $this->memoryDb;
        $db->query('CREATE TABLE clinic_membership_roles (membership_id INTEGER, role_id INTEGER)');
        $db->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY, module TEXT, action TEXT)');
        $db->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        $db->query("INSERT INTO permissions VALUES (1,'finance','view'),(2,'finance','create'),(3,'inventory','view')");
        $db->query('INSERT INTO role_permissions VALUES (3,1,1),(5,2,1),(5,3,1)');
        $db->query('INSERT INTO clinic_membership_roles VALUES (1,5)');
        $db->query("UPDATE roles SET slug='doctor' WHERE id=3");
        $roles = $db->table('roles')->whereIn('id',[3,5])->get()->getResultArray();
        $language = service('language');
        $old = $language->getLocale();
        try {
            foreach (['en','ar'] as $locale) {
                $language->setLocale($locale);
                $choices = [];
                $reviews = \App\Services\MembershipReview::roles($roles,$db,choices: $choices);
                self::assertFalse($choices[3]['extra']);
                self::assertTrue($choices[5]['extra']);
                self::assertSame([5=>$reviews[5]],\App\Services\MembershipReview::links([1],$db)[1]);
                $html = view('users/partials/role_access', [
                    'choices'=>$choices,'names'=>[3=>'Doctor',5=>'<Stock>'],'selected'=>3,
                    'checked'=>[5],'multipleRoles'=>true,
                ]);
                self::assertStringContainsString('&lt;Stock&gt;', $html);
                self::assertStringContainsString('value="5" checked', $html);
                preg_match('~data-access-summary[^>]*>([^<]+)~', $html, $summary);
                self::assertSame(implode(' • ', $choices[3]['access'] + $choices[5]['forDoctor']),
                    html_entity_decode($summary[1], ENT_QUOTES));
                self::assertSame(['finance.patient_balance'],array_keys($choices[3]['access']));
                self::assertSame(['inventory.view'],array_keys($choices[5]['forDoctor']));
            }
        } finally {
            $language->setLocale($old);
        }
        $db->query('UPDATE role_permissions SET granted=0 WHERE role_id=5');
        self::assertNotSame($reviews[5],\App\Services\MembershipReview::links([1],$db)[1][5]);
    }

    public function testAdditionalRolesAreFreshScopedAndCannotExpandDoctorFinance(): void
    {
        $db = $this->memoryDb;
        $db->query('ALTER TABLE roles ADD is_doctor INTEGER DEFAULT 0');
        $db->query('CREATE TABLE clinic_membership_roles (membership_id INTEGER, role_id INTEGER)');
        $db->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY, module TEXT, action TEXT, sort_order INTEGER)');
        $db->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        $db->query("INSERT INTO permissions VALUES (1,'finance','view',0),(2,'finance','create',1),
            (3,'appointments','read',2),(4,'users','edit',3),(5,'finance','reports',4),(6,'inventory','edit',5)");
        $db->query('INSERT INTO role_permissions VALUES (3,1,1),(5,2,1),(5,3,1),(5,4,0),(4,6,1),(6,4,1)');
        $db->query('INSERT INTO clinic_membership_roles VALUES (1,5),(1,4),(1,6)');
        session()->set(['user_id'=>1,'active_clinic_id'=>10,'global_mode'=>false]);
        $access = $this->permissions;
        self::assertSame(3,$access->getTenantRoleId(1,10));
        self::assertSame([3,5],$access->getEffectiveRoleIds(1));
        self::assertTrue($access->hasPermission(1,'appointments','view'));
        self::assertTrue($access->hasPermission(1,'finance','create'));
        self::assertFalse($access->hasPermission(1,'inventory','edit'));
        self::assertFalse($access->hasPermission(1,'users','edit'));
        $db->query('UPDATE roles SET is_doctor=1 WHERE id=3');
        self::assertTrue($access->hasPermission(1,'finance','patient_balance'));
        self::assertFalse($access->hasPermission(1,'finance','view'));
        self::assertFalse($access->hasPermission(1,'finance','create'));
        self::assertFalse($access->maySeeTeamEarnings(1));
        self::assertTrue($access->createPresentationChecker(1)('appointments','view'));
        ApiRuntimeContext::setUserId(1);
        ApiRuntimeContext::setClinicId(20);
        self::assertSame([4],$access->getEffectiveRoleIds(1));
        ApiRuntimeContext::setClinicId(10);
        self::assertTrue($access->hasPermission(1,'appointments','view'));
        $db->query('UPDATE role_permissions SET granted=1 WHERE permission_id=4 AND role_id=5');
        self::assertSame([3],$access->getEffectiveRoleIds(1));
        self::assertFalse($access->hasPermission(1,'users','edit'));
        $db->query('DELETE FROM role_permissions WHERE permission_id=4 AND role_id=5');
        foreach (["slug='practice_manager'", "slug='clinic_admin'", "slug='doctor'",'is_active=0','is_doctor=1'] as $change) {
            $db->transBegin();
            $db->query("UPDATE roles SET $change WHERE id=5");
            self::assertSame([3],$access->getEffectiveRoleIds(1));
            $db->transRollback();
        }
        $db->query('UPDATE roles SET is_active=0 WHERE id=3');
        self::assertSame([],$access->getUserPermissions(1));
        $db->query('UPDATE roles SET is_active=1 WHERE id=3');
        self::assertTrue($access->hasPermission(1,'appointments','view'));
        $db->query('DELETE FROM clinic_membership_roles WHERE role_id=5');
        self::assertFalse($access->hasPermission(1,'appointments','view'));
        ApiRuntimeContext::clear();
        self::assertFalse($access->hasPermission(1,'appointments','view'));
    }

    public function testCashierNeverLendsTeamAuthorityToAnotherPrimaryRole(): void
    {
        $db = $this->memoryDb;
        $db->query('ALTER TABLE roles ADD is_doctor INTEGER DEFAULT 0');
        $db->query('CREATE TABLE clinic_membership_roles (membership_id INTEGER, role_id INTEGER)');
        $db->query('CREATE TABLE permissions (id INTEGER PRIMARY KEY, module TEXT, action TEXT)');
        $db->query('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, granted INTEGER)');
        $db->query("INSERT INTO permissions VALUES (1,'finance','read'),(2,'finance','create'),(3,'finance','update')");
        $db->query('INSERT INTO role_permissions VALUES (5,1,1),(5,2,1),(5,3,1)');
        $db->query('INSERT INTO clinic_membership_roles VALUES (1,5)');
        session()->set(['user_id'=>1,'active_clinic_id'=>10,'global_mode'=>false]);
        $access = $this->permissions;
        $read = fn() => $access->readPermissions(1, ['view'=>['finance','view']], patientFinance: true);
        $queries = [];
        $capture = static function ($query) use (&$queries) {
            if (str_contains((string)$query, 'primary_id')) $queries[] = (string)$query;
        };
        \CodeIgniter\Events\Events::on('DBQuery', $capture);
        try {
            self::assertSame(['view'=>true,'teamView'=>false,'teamCreate'=>false,'correctOthers'=>false], $read());
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $capture);
        }
        self::assertCount(1, $queries);
        $db->query("INSERT INTO permissions VALUES (6,'finance','correct_receipts')");
        $db->query('INSERT INTO role_permissions VALUES (3,6,1)');
        self::assertTrue($read()['correctOthers']);
        $db->query('DELETE FROM role_permissions WHERE role_id=3 AND permission_id=6');
        self::assertFalse($read()['correctOthers']);
        foreach (['view','create','edit'] as $action) {
            self::assertTrue($access->hasPermission(1,'finance',$action));
            self::assertFalse($access->permitsExpense(1,'Salaries',$action));
            self::assertTrue($access->permitsExpense(2,'Salaries',$action));
        }
        $db->query('INSERT INTO role_permissions VALUES (3,1,1)');
        self::assertTrue($access->maySeeTeamEarnings(1));
        self::assertTrue($read()['teamView']);
        self::assertFalse($read()['teamCreate']);
        self::assertFalse($access->maySeeTeamEarnings(1,'edit'));
        foreach (['export','reports','delete','correct_receipts'] as $sensitive) {
            self::assertFalse(\App\Services\PermissionService::supplementary(['slug'=>'cashier','is_active'=>1],
                ['finance'=>['view'=>[], 'edit'=>[], $sensitive=>[]]]));
        }
        $db->query("UPDATE roles SET slug='practice_manager' WHERE id=3");
        $db->query("INSERT INTO permissions VALUES (4,'users','view'),(5,'users','edit')");
        $db->query('INSERT INTO role_permissions VALUES (3,4,1),(3,5,1)');
        self::assertTrue(\App\Services\ReceiptReplacement::manager($access, 1));
        self::assertTrue($read()['correctOthers']);
        self::assertFalse(\App\Services\ProviderEarnings::authorized($access, 1));
        $db->query('INSERT INTO role_permissions VALUES (3,3,1)');
        self::assertTrue(\App\Services\ProviderEarnings::authorized($access, 1));
        $db->query('DELETE FROM role_permissions WHERE role_id=3 AND permission_id=3');
        $db->query("UPDATE roles SET slug='staff' WHERE id=3");
        $db->query('UPDATE roles SET is_doctor=1 WHERE id=3');
        ApiRuntimeContext::setUserId(1);
        ApiRuntimeContext::setClinicId(10);
        foreach (['patient_balance','view','create','edit'] as $action) {
            self::assertTrue($access->hasPermission(1,'finance',$action));
        }
        foreach (['reports','export'] as $action) self::assertFalse($access->hasPermission(1,'finance',$action));
        self::assertFalse($access->maySeeTeamEarnings(1));
        $db->query('DELETE FROM clinic_membership_roles');
        self::assertTrue($access->hasPermission(1,'finance','patient_balance'));
        foreach (['view','create','edit'] as $action) self::assertFalse($access->hasPermission(1,'finance',$action));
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
