<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\RoleLabels;
use App\Models\RoleModel;
use App\Services\MembershipReview;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Exercise each read projection with one synthetic result and no connection. */
final class RoleLabelsTest extends TestCase
{
    private string $locale;

    protected function setUp(): void
    {
        $this->locale = service('language')->getLocale();
    }

    protected function tearDown(): void
    {
        service('language')->setLocale($this->locale);
    }

    private function model(array $rows): RoleModel
    {
        $query = $this->createMock(BaseBuilder::class);
        foreach (['groupStart', 'orGroupStart', 'where', 'orWhere', 'orWhereIn', 'groupEnd', 'select', 'whereIn', 'orderBy'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $result = $this->createStub(BaseResult::class);
        $result->method('getResultArray')->willReturn($rows);
        $query->expects(self::once())->method('get')->willReturn($result);
        return new class($query) extends RoleModel {
            public function __construct(private BaseBuilder $query) {}
            public function builder(?string $table = null) { return $this->query; }
        };
    }

    #[TestWith(['en', 'Clinic', 'Platform', 'Doctor'])]
    #[TestWith(['ar', 'العيادة', 'المنصة', 'طبيب'])]
    public function testNamesAndCodesCanMatchWithoutMergingReviewedRoles(
        string $locale, string $clinic, string $platform, string $doctor
    ): void {
        service('language')->setLocale($locale);
        $common = ['name'=>'Care & رعاية', 'slug'=>'care', 'is_active'=>1, 'is_system'=>0];
        $shared = ['id'=>11, 'clinic_id'=>null] + $common;
        $local = ['id'=>29, 'clinic_id'=>7] + $common;
        $standard = ['id'=>34, 'clinic_id'=>null, 'is_system'=>1, 'name'=>'Doctor', 'slug'=>'doctor', 'is_active'=>1];
        self::assertSame($doctor, (new RoleLabels([['name'=>'doctor'] + $standard]))->name($standard));
        $hidden = ['id'=>40, 'clinic_id'=>null, 'slug'=>'super_admin'] + $common;
        $inactive = ['id'=>45, 'clinic_id'=>7, 'is_active'=>0, 'name'=>'Former'] + $common;
        $rows = [$shared, $local, $standard, $hidden, $inactive];
        $staff = $this->model($rows)->staffRoleDirectory(7);
        self::assertSame([$shared, $local, $standard], $staff['roles']);
        self::assertSame([11=>"$platform · Care & رعاية", 29=>"$clinic · Care & رعاية", 34=>$doctor, 45=>'Former'], $staff['names']);

        $db = $this->createMock(BaseConnection::class);
        $grants = $this->createMock(BaseBuilder::class);
        $db->expects(self::once())->method('table')->with('role_permissions rp')->willReturn($grants);
        $grants->method('select')->willReturnSelf();
        $grants->expects(self::once())->method('whereIn')->with('rp.role_id', [11,29,34])->willReturnSelf();
        $grants->method('orderBy')->willReturnSelf();
        $result = $this->createStub(BaseResult::class);
        $result->method('getResultArray')->willReturn([
            ['role_id'=>11, 'permission_id'=>16, 'granted'=>0],
            ['role_id'=>29, 'permission_id'=>16, 'granted'=>1],
        ]);
        $grants->expects(self::once())->method('get')->willReturn($result);
        $reviews = MembershipReview::roles($staff['roles'], $db);
        $posted = json_encode($reviews, JSON_THROW_ON_ERROR);
        self::assertSame(RoleModel::revision($local, [16=>1]), MembershipReview::selected($posted, 29));
        self::assertSame(RoleModel::revision($shared, [16=>0]), MembershipReview::selected($posted, 11));
        self::assertNotSame(RoleModel::revision($local, [16=>0]), MembershipReview::selected($posted, 29));

        $other = ['id'=>53, 'clinic_id'=>8] + $common;
        $account = $this->model([$shared, $local, $standard, $inactive, $other])->platformMembershipRoles([7,8,9], [7,9]);
        $edit = array_column($account['choices'][7], 'name', 'id');
        self::assertSame([11=>$staff['names'][11], 29=>$staff['names'][29], 34=>$doctor], $edit);
        self::assertSame($edit[11], $account['labels']->name($account['roles'][11], 7));
        self::assertSame($edit[29], $account['labels']->name($account['roles'][29], 7));
        self::assertSame(['Care & رعاية', $doctor], array_column($account['choices'][9], 'name'));
        self::assertSame([11=>$edit[11], 34=>$doctor, 53=>$edit[29]], array_column($account['assignable'], 'name', 'id'));
        self::assertSame([null, null, 8], array_column($account['assignable'], 'clinic'));
        self::assertSame($shared, $account['roles'][11]);

        $page = $this->model([$shared, $local])->pageLabels([$local], 7);
        self::assertSame($edit[29], $page->name($local));
        self::assertSame($local['name'], $page->name($local, scopeVisible: true));
    }

    public function testSameScopeNeedsIdsButIndependentClinicsDoNot(): void
    {
        $one = ['id'=>1, 'clinic_id'=>5, 'name'=>'Team', 'slug'=>'team'];
        $two = ['id'=>2] + $one;
        $other = ['id'=>3, 'clinic_id'=>6] + $one;
        $labels = new RoleLabels([$one, $two, $other]);
        self::assertStringContainsString('#1', $labels->name($one));
        self::assertStringContainsString('#2', $labels->name($two, scopeVisible: true));
        self::assertSame('Team', $labels->name($other));
    }

    public function testOnlyCanonicalGlobalSystemRolesAreLocalizedIncludingInactiveAssignments(): void
    {
        foreach (['ar','en'] as $locale) {
            service('language')->setLocale($locale);
            foreach (\App\Config\Permissions::getDefaultRoles() as $slug=>$definition) {
                $role = ['id'=>42,'clinic_id'=>null,'is_active'=>0,'is_system'=>1,'slug'=>$slug,'name'=>$definition['name']];
                $translated = RoleLabels::displayName($role);
                self::assertSame($locale === 'ar', (bool)preg_match('/\p{Arabic}/u', $translated));
                $padded = '  '.str_replace(' ', '   ', strtoupper($role['name'])).' ';
                self::assertSame($translated, RoleLabels::displayName(['name'=>$padded] + $role));
                self::assertSame($role['name'], RoleLabels::matchingDefaults(' '.str_replace(' ', '   ', $translated).' ')[$slug]);
                self::assertSame([], RoleLabels::matchingDefaults(" \t "));
                foreach ([['clinic_id'=>7], ['is_system'=>0], ['slug'=>'local'], ['name'=>'Custom'], ['name'=>'خاص']] as $changes) {
                    $custom = $changes + $role;
                    self::assertSame($custom['name'], RoleLabels::displayName($custom));
                }
            }
        }
    }

    public function testLocalizedDoctorIsComparedAfterTranslation(): void
    {
        service('language')->setLocale('ar');
        $system = ['id'=>3, 'clinic_id'=>null, 'is_system'=>1, 'name'=>'Doctor', 'slug'=>'doctor'];
        $local = ['id'=>6, 'clinic_id'=>5, 'name'=>'طبيب', 'slug'=>'custom'];
        $labels = new RoleLabels([$system, $local]);
        self::assertSame('النظام · طبيب', $labels->name($system));
        self::assertSame('العيادة · طبيب', $this->model([$system])->pageLabels([$local], 5)->name($local));
        self::assertSame('العيادة · طبيب', $labels->name($local));
    }
}
