<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Models\UserModel;
use Scripts\TestDatabasePreflight;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2).'/scripts/TestDatabasePreflight.php';

/** Requires the owned synthetic schema and scripts/safe_test_runner.php. */
final class StaffDirectoryTest extends \Tests\Support\PhaseBFixture
{

    protected function setUp(): void
    {
        $config = config('Database');
        if ($config->defaultGroup !== 'tests' || TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default)) {
            throw new \RuntimeException('Isolated test configuration required.');
        }
        $db = \Config\Database::connect('tests');
        if (TestDatabasePreflight::validateLiveConnection($db) || !$db->tableExists('_test_db_marker')
            || !TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']) {
            throw new \RuntimeException('Isolated test ownership required.');
        }
        parent::setUp();
        $this->db->transBegin();
    }

    public function testAdministratorChoicesAndStaffSearchShareCanonicalLabels(): void
    {
        $service = new \App\Services\ClinicAdminLifecycleService();
        $staff = new UserModel($this->db);
        // The shared fixture gives every user the surname Doctor. Isolate role-only search matches.
        $this->db->table('users')->whereIn('id', [$this->actor, ...$this->providers])->update(['last_name'=>'Roster']);
        $this->membership($this->actor, $this->otherClinic, $this->role);
        $language = service('language');
        $locale = $language->getLocale();
        try {
            foreach (['en','ar'] as $languageCode) {
                $language->setLocale($languageCode);
                $label = lang('UserRole.builtIn_doctor');
                $titles = fn($clinic) => array_column($service->getEligibleUsersForClinic($clinic), 'clinic_role_title', 'id');
                $choices = $titles($this->clinic);
                self::assertSame($label, $choices[$this->providers[0]]);
                self::assertSame($this->prefix, $choices[$this->actor]);
                self::assertSame(lang('UserRole.teamRole'), $titles($this->otherClinic)[$this->actor]);
                $page = $staff->staffPage($this->clinic, ['search'=>"  $label  ", 'role'=>0, 'status'=>''], 1);
                self::assertEqualsCanonicalizing($this->providers, array_map('intval', array_column($page['users'], 'id')));
            }
        } finally {
            $language->setLocale($locale);
        }
    }

    public function testClinicPagesLiteralSearchAndEligibility(): void
    {
        $doctor = (int) $this->db->table('roles')->where('slug', 'doctor')->get()->getRow('id');
        $ids = [];
        for ($i = 0; $i < 232; $i++) {
            $this->db->table('users')->insert([
                'first_name' => ['سارة', 'Test%', 'Test_'][$i] ?? 'Same',
                'last_name' => 'Roster', 'created_on' => time(), 'updated_at' => time(), 'active' => 0,
            ]);
            $ids[] = $id = (int) $this->db->insertID();
            $this->membership($id, $this->clinic, $doctor);
        }
        // A role owned by a different clinic must not supply a label or eligibility.
        $this->membership($ids[0], $this->otherClinic, $this->role);
        $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic, 'user_id'=>$ids[1]])
            ->update(['status'=>'inactive']);
        $model = new UserModel($this->db);
        $filters = ['search'=>'', 'role'=>0, 'status'=>''];
        $seen = [];
        foreach ([1=>100, 2=>100, 3=>37] as $page => $expected) {
            $result = $model->staffPage($this->clinic, $filters, $page);
            $this->assertCount($expected, $result['users']);
            $this->assertSame(237, $result['total_users']);
            $this->assertSame(236, $result['active_users']);
            $this->assertSame(232, $result['globally_disabled_users']);
            $this->assertFalse(property_exists($result['users'][0], 'password'));
            array_push($seen, ...array_column($result['users'], 'id'));
        }
        $this->assertCount(237, array_unique($seen));
        $this->assertSame(array_slice($ids, 3), array_values(array_intersect(array_map('intval', $seen), array_slice($ids, 3))));
        foreach (['سارة', 'Test%', 'Test_'] as $i => $search) {
            $found = $model->staffPage($this->clinic, ['search'=>$search] + $filters, 3);
            $this->assertSame(1, $found['filtered']);
            $this->assertSame($ids[$i], (int) $found['users'][0]->id);
        }
        $inactive = $model->staffPage($this->clinic, ['role'=>$doctor, 'status'=>'inactive'] + $filters, 1);
        $this->assertSame(1, $inactive['filtered']);
        $other = $model->staffPage($this->otherClinic, $filters, 1);
        $this->assertNull($other['users'][0]->role_name);
        $platform = (int) $this->db->table('roles')->where(['slug'=>'super_admin','clinic_id'=>null])->get()->getRow('id');
        self::assertGreaterThan(0, $platform);
        $this->db->table('clinic_users')->where(['clinic_id'=>$this->otherClinic,'user_id'=>$ids[0]])->update(['role_id'=>$platform]);
        $member = $model->staffPage($this->otherClinic, $filters, 1)['users'][0];
        self::assertSame($ids[0], (int) $member->id);
        foreach (['role_id','role_name','slug','is_doctor'] as $field) {
            self::assertNull($member->$field);
        }
        self::assertSame(0, $model->staffPage($this->otherClinic, ['role'=>$platform] + $filters, 1)['filtered']);
        $providers = new \App\Services\ProviderDirectoryService($this->db);
        $this->assertSame([$ids[0]], $providers->bookableStaffIds($this->clinic, array_slice($ids, 0, 2)));
        $this->assertSame([], $providers->bookableStaffIds($this->otherClinic, [$ids[0]]));
    }
}
