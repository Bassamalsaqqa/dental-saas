<?php

declare(strict_types=1);

use App\Database\Migrations\ScopeRoleNamesToClinic;
use App\Models\RoleModel;
use CodeIgniter\Test\CIUnitTestCase;

/** Explicit opt-in only. This test performs DDL on the runner's private physical copy. */
final class OfflineRoleNamesSql extends CIUnitTestCase
{
    private \CodeIgniter\Database\BaseConnection $connection;

    private function snapshot(): array
    {
        $fingerprints = [];
        foreach (['roles'=>'id', 'role_permissions'=>'role_id,permission_id', 'clinic_users'=>'id', 'user_roles'=>'id'] as $table=>$by) {
            $query = $this->connection->table($table)->orderBy($by)->get();
            $hash = hash_init('sha256');
            while ($row = $query->getUnbufferedRow('array')) hash_update($hash, serialize($row));
            $fingerprints[$table] = hash_final($hash);
            $query->freeResult();
        }
        return $fingerprints;
    }

    private function verifyIndex(bool $scoped): void
    {
        $indexes = [];
        foreach ($this->connection->query('SHOW INDEX FROM roles')->getResultArray() as $row) {
            if ((int) $row['Non_unique'] === 0) $indexes[$row['Key_name']][(int)$row['Seq_in_index']] = $row['Column_name'];
        }
        self::assertSame([1=>'clinic_id', 2=>'slug'], $indexes['roles_clinic_slug']);
        if ($scoped) {
            self::assertArrayNotHasKey('name', $indexes);
            self::assertSame([1=>'clinic_id', 2=>'name'], $indexes['roles_clinic_name']);
        } else {
            self::assertArrayNotHasKey('roles_clinic_name', $indexes);
            self::assertSame([1=>'name'], $indexes['name']);
        }
    }

    public function testScopePreservesAccessAndProtectsRollback(): void
    {
        self::assertSame('administrator', getenv('PERF_WORKLOAD'));
        self::assertSame('1', getenv('DENTA_ROLE_NAMES_TRIAL'));
        verifyProviderCopy();
        require_once APPPATH.'Database/Migrations/2026-12-20-000001_ScopeRoleNamesToClinic.php';
        $db = $this->connection = \Config\Database::connect('tests');
        self::assertSame(0, $db->transDepth);
        $forge = \Config\Database::forge('tests');
        self::assertSame($db, $forge->getConnection());
        $migration = new ScopeRoleNamesToClinic($forge);
        $this->verifyIndex(false);
        $before = $this->snapshot();
        foreach (['up','up','down','down','up'] as $step) {
            $migration->$step();
            $this->verifyIndex($step === 'up');
            self::assertSame($before, $this->snapshot());
        }

        $roles = new RoleModel($db);
        $creator = (int) $db->table('users')->orderBy('id')->get(1)->getRow('id');
        $clinics = array_column($db->table('clinics')->orderBy('id')->get(2)->getResultArray(), 'id');
        $permission = (int) $db->table('permissions')->where(['module'=>'patients','action'=>'view'])->get()->getRow('id');
        self::assertCount(2, $clinics);
        self::assertGreaterThan(0, min($creator, $permission));
        $slug = 'desk-'.bin2hex(random_bytes(6));
        $data = [
            'name'=>'استقبال '.$slug, 'slug'=>$slug, 'is_active'=>1,
            'is_system'=>0, 'is_medical'=>0, 'created_by'=>$creator,
        ];
        foreach ($clinics as $clinic) {
            $target = ['clinic_id'=>(int) $clinic] + $data;
            $roleId = $roles->createWithPermissions($target, [$permission]);
            self::assertGreaterThan(0, (int) $roleId);
            $saved = $roles->find($roleId);
            self::assertSame($data['name'], $saved['name']);
            self::assertSame([$permission=>1], $roles->decisions((int) $roleId));
            self::assertTrue($roles->updateWithPermissions($roleId, ['description'=>'Front desk'] + $data, [$permission], $saved,
                RoleModel::revision($saved, [$permission=>1])));
            $duplicate = ['slug'=>$slug.'-2'] + $target;
            self::assertSame(['name'=>'roleNameTaken'], $roles->identityErrors($duplicate, (int) $clinic, null));
            self::assertFalse($roles->createWithPermissions($duplicate, [$permission]));
            try {
                $written = $db->table('roles')->insert($duplicate);
                self::assertFalse($written);
                self::assertSame(1062, (int) $db->error()['code']);
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException $error) {
                self::assertSame(1062, (int) $error->getCode());
            }
            $db->resetTransStatus();
        }
        $withDuplicates = $this->snapshot();
        try {
            $migration->down();
            self::fail('Rollback cannot remove independent clinic names.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Existing role names conflict', $error->getMessage());
        }
        $this->verifyIndex(true);
        self::assertSame($withDuplicates, $this->snapshot());
    }
}
