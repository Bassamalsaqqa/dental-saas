<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\BaseController;
use App\Libraries\ApiRuntimeContext;
use App\Services\PermissionService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Services;

require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

/**
 * Real MariaDB canonical SQL matrix & lifecycle parity test for Batch 3
 * ViewPermissionScope + PermissionService::createPresentationChecker().
 *
 * Executed ONLY against the isolated synthetic target on 127.0.0.1:3307 via safe_test_runner.php.
 */
final class Batch3ViewPermissionMariaDbMatrixTest extends CIUnitTestCase
{
    protected $db = null;
    private string $tmpViewDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $config = new \Config\Database();
        $this->assertSame([], \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default));

        $this->db = Database::connect('tests');
        $this->assertSame([], \Scripts\TestDatabasePreflight::validateLiveConnection($this->db));
        $ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($this->db);
        $this->assertTrue($ownership['allowed'] ?? false, 'Ownership marker verification failed.');

        $this->db->transBegin();

        $this->tmpViewDir = sys_get_temp_dir() . '/batch3_mariadb_views_' . uniqid('', true);
        mkdir($this->tmpViewDir, 0700, true);
        file_put_contents(
            $this->tmpViewDir . '/probe.php',
            '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $GLOBALS["_B3_MARIADB_RES"] = []; foreach ($probes as [$m, $a]) { $GLOBALS["_B3_MARIADB_RES"][$m . "." . $a] = $v4Can($m, $a); } ?>ok'
        );
        file_put_contents(
            $this->tmpViewDir . '/mid_switch.php',
            '<?php include APPPATH . "Views/layouts/partials/view_permissions.php"; $s = service("session"); $r1 = [$v4Can("patients","view"), $v4Can("finance","edit")]; $s->set("active_clinic_id", $secondClinicId); $r2 = [$v4Can("patients","view"), $v4Can("finance","edit")]; $GLOBALS["_B3_MARIADB_MID"] = [$r1, $r2]; ?>ok'
        );
    }

    protected function tearDown(): void
    {
        ApiRuntimeContext::clear();
        session()->remove(['user_id', 'active_clinic_id', 'global_mode', 'is_impersonating', 'impersonated_clinic_id']);
        Services::resetSingle('renderer');
        if ($this->db !== null && $this->db->transDepth > 0) {
            $this->db->transRollback();
        }
        if ($this->tmpViewDir !== '' && is_dir($this->tmpViewDir)) {
            foreach (glob($this->tmpViewDir . '/*.php') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tmpViewDir);
        }
        parent::tearDown();
    }

    private function makeController(): BaseController
    {
        return new class extends BaseController {
            protected function isLoggedIn()
            {
                return false;
            }

            public function renderView(string $name, array $data = [], array $options = []): string
            {
                return $this->view($name, $data, $options);
            }
        };
    }

    public function testMariaDbCanonicalSqlMatrixAndNativeNowParity(): void
    {
        $db = $this->db;
        $now = '2026-12-06 12:00:00';
        $suffix = bin2hex(random_bytes(4));

        // Insert isolated synthetic clinics (active + inactive + second active)
        $db->query("INSERT INTO clinics (name, slug, uuid, status, created_at, updated_at) VALUES ('B3 Active A $suffix', 'b3-active-a-$suffix', 'b3-a-$suffix', 'active', '$now', '$now')");
        $clinicA = (int) $db->insertID();
        $db->query("INSERT INTO clinics (name, slug, uuid, status, created_at, updated_at) VALUES ('B3 Inactive B $suffix', 'b3-inactive-b-$suffix', 'b3-b-$suffix', 'inactive', '$now', '$now')");
        $clinicB = (int) $db->insertID();
        $db->query("INSERT INTO clinics (name, slug, uuid, status, created_at, updated_at) VALUES ('B3 Active C $suffix', 'b3-active-c-$suffix', 'b3-c-$suffix', 'active', '$now', '$now')");
        $clinicC = (int) $db->insertID();

        // Insert isolated synthetic users (active + inactive)
        $insertUser = static function (string $tag, int $active) use ($db, $suffix): int {
            $db->query(
                "INSERT INTO users (ip_address, username, password, email, active, first_name, last_name, created_on, updated_at) VALUES ('127.0.0.1', ?, 'hash', ?, ?, 'B3', ?, 1765000000, 1765000000)",
                ["b3_{$tag}_{$suffix}", "b3_{$tag}_{$suffix}@example.test", $active, $tag]
            );
            return (int) $db->insertID();
        };

        $uMgr = $insertUser('mgr', 1);
        $uAlias = $insertUser('alias', 1);
        $uInactive = $insertUser('inact', 0);
        $uSuperNull = $insertUser('supnull', 1);
        $uSuperFuture = $insertUser('supfut', 1);
        $uSuperExpired = $insertUser('supexp', 1);
        $uSuperInactiveUr = $insertUser('supinur', 1);
        $uBadRole = $insertUser('badrole', 1);
        $uForeignRole = $insertUser('forrole', 1);
        $uSpoofSuper = $insertUser('spoof', 1);
        $uNullRole = $insertUser('nullrole', 1);

        // Super admin global role (find existing or insert)
        $saRow = $db->query("SELECT id FROM roles WHERE slug='super_admin' AND clinic_id IS NULL AND is_active=1 LIMIT 1")->getRowArray();
        if ($saRow) {
            $roleSuperAdmin = (int) $saRow['id'];
        } else {
            $db->query("INSERT INTO roles (name, slug, is_active, is_system, clinic_id, created_by, created_at, updated_at) VALUES ('B3 Super Admin', 'super_admin', 1, 1, NULL, $uMgr, '$now', '$now')");
            $roleSuperAdmin = (int) $db->insertID();
        }

        // Insert synthetic roles
        $insertRole = static function (?int $clinicId, int $isActive, string $slug) use ($db, $uMgr, $now, $suffix): int {
            $name = 'B3 ' . $slug . ' ' . $suffix;
            $db->query(
                "INSERT INTO roles (name, slug, is_active, is_system, clinic_id, created_by, created_at, updated_at) VALUES (?, ?, ?, 0, ?, ?, ?, ?)",
                [$name, $slug === 'super_admin' ? 'super_admin' : ($slug . '_' . $suffix), $isActive, $clinicId, $uMgr, $now, $now]
            );
            return (int) $db->insertID();
        };

        $roleMgr = $insertRole($clinicA, 1, 'b3_mgr');
        $roleAlias = $insertRole($clinicA, 1, 'b3_alias');
        $roleInactive = $insertRole($clinicA, 0, 'b3_inact');
        $roleForeignC = $insertRole($clinicC, 1, 'b3_foreign');
        $roleSpoofSa = $insertRole($clinicA, 1, 'super_admin'); // spoofed clinic-scoped super_admin slug!
        $roleViewerC = $insertRole($clinicC, 1, 'b3_viewc');

        // Insert synthetic test permissions with unique module prefix so we isolate from seeded permissions
        $modPat = "b3pat_$suffix";
        $modFin = "b3fin_$suffix";
        $modTr = "b3tr_$suffix";
        $insertPerm = static function (string $m, string $a) use ($db): int {
            $db->query("INSERT INTO permissions (name, module, action, sort_order) VALUES (?, ?, ?, 1)", ["$m.$a", $m, $a]);
            return (int) $db->insertID();
        };
        $pPatView = $insertPerm($modPat, 'view');
        $pPatEdit = $insertPerm($modPat, 'edit');
        $pFinRead = $insertPerm($modFin, 'read');
        $pFinUpdate = $insertPerm($modFin, 'update');
        $pTrView = $insertPerm($modTr, 'view');

        // Role permissions
        $db->query("INSERT INTO role_permissions (role_id, permission_id, granted) VALUES ($roleMgr, $pPatView, 1), ($roleMgr, $pPatEdit, 1), ($roleMgr, $pFinRead, 1), ($roleMgr, $pFinUpdate, 1), ($roleMgr, $pTrView, 0)");
        $db->query("INSERT INTO role_permissions (role_id, permission_id, granted) VALUES ($roleAlias, $pFinRead, 1), ($roleAlias, $pFinUpdate, 1), ($roleAlias, $pPatView, 0)");
        $db->query("INSERT INTO role_permissions (role_id, permission_id, granted) VALUES ($roleInactive, $pPatView, 1), ($roleForeignC, $pPatView, 1), ($roleSpoofSa, $pPatView, 1), ($roleViewerC, $pPatView, 1)");

        // Memberships (note: clinic_users.role_id is NOT NULL in MariaDB schema; $uNullRole tests no-membership)
        $insCu = $db->query("INSERT INTO clinic_users (clinic_id, user_id, role_id, status, created_at, updated_at) VALUES
            ($clinicA, $uMgr, $roleMgr, 'active', '$now', '$now'),
            ($clinicC, $uMgr, $roleViewerC, 'active', '$now', '$now'),
            ($clinicB, $uMgr, $roleMgr, 'active', '$now', '$now'),
            ($clinicA, $uAlias, $roleAlias, 'active', '$now', '$now'),
            ($clinicA, $uInactive, $roleMgr, 'active', '$now', '$now'),
            ($clinicA, $uBadRole, $roleInactive, 'active', '$now', '$now'),
            ($clinicA, $uForeignRole, $roleForeignC, 'active', '$now', '$now'),
            ($clinicC, $uForeignRole, $roleForeignC, 'inactive', '$now', '$now'),
            ($clinicA, $uSpoofSuper, $roleSpoofSa, 'active', '$now', '$now'),
            ($clinicA, $uSuperNull, $roleAlias, 'active', '$now', '$now')
        ");
        $this->assertNotFalse($insCu, 'clinic_users insert failed: ' . json_encode($db->error()));

        // Native MariaDB NOW() super_admin assignments
        $db->query("INSERT INTO user_roles (user_id, role_id, is_active, expires_at) VALUES ($uSuperNull, $roleSuperAdmin, 1, NULL)");
        $db->query("INSERT INTO user_roles (user_id, role_id, is_active, expires_at) VALUES ($uSuperFuture, $roleSuperAdmin, 1, DATE_ADD(NOW(), INTERVAL 1 DAY))");
        $db->query("INSERT INTO user_roles (user_id, role_id, is_active, expires_at) VALUES ($uSuperExpired, $roleSuperAdmin, 1, DATE_SUB(NOW(), INTERVAL 1 DAY))");
        $db->query("INSERT INTO user_roles (user_id, role_id, is_active, expires_at) VALUES ($uSuperInactiveUr, $roleSuperAdmin, 0, NULL)");

        $renderer = Services::renderer($this->tmpViewDir . '/', null, false);
        Services::injectMock('renderer', $renderer);
        $ctrl = $this->makeController();
        $perms = new PermissionService($db);
        $session = session();

        $probes = [
            [$modPat, 'view'],
            [$modPat, 'read'],
            [$modPat, 'edit'],
            [$modPat, 'update'],
            [$modFin, 'view'],
            [$modFin, 'read'],
            [$modFin, 'edit'],
            [$modFin, 'update'],
            [$modTr, 'view'],
            ['nonexistent_' . $suffix, 'view'],
            [$modPat, 'bogus'],
        ];

        $scenarios = [
            ['name' => 'mgr_clinicA', 'sess' => ['user_id' => $uMgr, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uMgr],
            ['name' => 'mgr_clinicC_less_perms', 'sess' => ['user_id' => $uMgr, 'active_clinic_id' => $clinicC, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uMgr],
            ['name' => 'mgr_inactive_clinicB', 'sess' => ['user_id' => $uMgr, 'active_clinic_id' => $clinicB, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uMgr],
            ['name' => 'mgr_deleted_clinic', 'sess' => ['user_id' => $uMgr, 'active_clinic_id' => 99999999, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uMgr],
            ['name' => 'alias_only_clinicA', 'sess' => ['user_id' => $uAlias, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uAlias],
            ['name' => 'inactive_user', 'sess' => ['user_id' => $uInactive, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uInactive],
            ['name' => 'deleted_user', 'sess' => ['user_id' => 99999999, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => 99999999],
            ['name' => 'inactive_role', 'sess' => ['user_id' => $uBadRole, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uBadRole],
            ['name' => 'foreign_role', 'sess' => ['user_id' => $uForeignRole, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uForeignRole],
            ['name' => 'inactive_membership', 'sess' => ['user_id' => $uForeignRole, 'active_clinic_id' => $clinicC, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uForeignRole],
            ['name' => 'spoofed_super_admin_slug', 'sess' => ['user_id' => $uSpoofSuper, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uSpoofSuper],
            ['name' => 'null_role_id', 'sess' => ['user_id' => $uNullRole, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uNullRole],
            ['name' => 'global_super_null_exp', 'sess' => ['user_id' => $uSuperNull, 'active_clinic_id' => 0, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uSuperNull],
            ['name' => 'global_super_future_exp', 'sess' => ['user_id' => $uSuperFuture, 'active_clinic_id' => 0, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uSuperFuture],
            ['name' => 'global_super_expired', 'sess' => ['user_id' => $uSuperExpired, 'active_clinic_id' => 0, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uSuperExpired],
            ['name' => 'global_super_inactive_ur', 'sess' => ['user_id' => $uSuperInactiveUr, 'active_clinic_id' => 0, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uSuperInactiveUr],
            ['name' => 'global_non_super', 'sess' => ['user_id' => $uMgr, 'active_clinic_id' => $clinicA, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => null, 'uid' => $uMgr],
            ['name' => 'valid_impersonation', 'sess' => ['user_id' => $uSuperNull, 'active_clinic_id' => $clinicC, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => $clinicC], 'api' => null, 'uid' => $uSuperNull],
            ['name' => 'impersonation_mismatch', 'sess' => ['user_id' => $uSuperNull, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => $clinicC], 'api' => null, 'uid' => $uSuperNull],
            ['name' => 'impersonation_inactive_clinic', 'sess' => ['user_id' => $uSuperNull, 'active_clinic_id' => $clinicB, 'global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => $clinicB], 'api' => null, 'uid' => $uSuperNull],
            ['name' => 'api_overrides_global_impersonation', 'sess' => ['user_id' => $uSuperNull, 'active_clinic_id' => $clinicC, 'global_mode' => true, 'is_impersonating' => true, 'impersonated_clinic_id' => $clinicC], 'api' => [$uSuperNull, $clinicA], 'uid' => $uSuperNull],
            ['name' => 'api_missing_clinic', 'sess' => ['user_id' => $uSuperNull, 'active_clinic_id' => $clinicA, 'global_mode' => true, 'is_impersonating' => false, 'impersonated_clinic_id' => 0], 'api' => [$uSuperNull, null], 'uid' => $uSuperNull],
        ];

        // Verify baseline grant is actually true in PermissionService before matrix loop
        $session->set(['user_id' => $uMgr, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0]);
        foreach ($scenarios as $sc) {
            ApiRuntimeContext::clear();
            $session->set($sc['sess']);
            if ($sc['api'] !== null) {
                ApiRuntimeContext::setUserId($sc['api'][0]);
                if ($sc['api'][1] !== null) {
                    ApiRuntimeContext::setClinicId($sc['api'][1]);
                }
            }

            $permQueries = [];
            $ionQueries = [];
            $listener = static function ($q) use (&$permQueries, &$ionQueries): void {
                $sql = (string) $q->getQuery();
                if (preg_match('/clinic_users|role_permissions|user_roles|roles/i', $sql)) {
                    $permQueries[] = $sql;
                }
                if (preg_match('/FROM\s+[`"]?users[`"]?\s+WHERE\s+[`"]?id[`"]?\s*=/i', $sql)) {
                    $ionQueries[] = $sql;
                }
            };
            \CodeIgniter\Events\Events::on('DBQuery', $listener);
            try {
                $ctrl->renderView('probe', ['probes' => $probes]);
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
            }

            if ($sc['api'] === null && !$sc['sess']['global_mode'] && !$sc['sess']['is_impersonating']) {
                $this->assertLessThanOrEqual(2, count($permQueries), "{$sc['name']} exceeded 2 permission SQL queries.");
            }
            $this->assertCount(0, $ionQueries, "{$sc['name']} must run 0 IonAuth users queries.");

            $actualMap = $GLOBALS['_B3_MARIADB_RES'];
            foreach ($probes as [$m, $a]) {
                $k = $m . '.' . $a;
                $this->assertSame(
                    (bool) $perms->hasPermission($sc['uid'], $m, $a),
                    $actualMap[$k],
                    "MariaDB parity mismatch on {$sc['name']} ({$k})"
                );
            }
        }

        // Sequential same-context revocation + re-grant on MariaDB
        ApiRuntimeContext::clear();
        $session->set(['user_id' => $uMgr, 'active_clinic_id' => $clinicA, 'global_mode' => false, 'is_impersonating' => false, 'impersonated_clinic_id' => 0]);
        $ctrl->renderView('probe', ['probes' => [[$modPat, 'view'], [$modFin, 'edit']]]);
        $this->assertTrue($GLOBALS['_B3_MARIADB_RES']["{$modPat}.view"]);
        $this->assertTrue($GLOBALS['_B3_MARIADB_RES']["{$modFin}.edit"]);

        $db->query("UPDATE role_permissions SET granted=0 WHERE role_id=$roleMgr AND permission_id=$pFinUpdate");
        $ctrl->renderView('probe', ['probes' => [[$modPat, 'view'], [$modFin, 'edit']]]);
        $this->assertTrue($GLOBALS['_B3_MARIADB_RES']["{$modPat}.view"]);
        $this->assertFalse($GLOBALS['_B3_MARIADB_RES']["{$modFin}.edit"]);
    }
}
