<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Services\ClinicMembershipService;
use App\Services\PermissionService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/** Reviewer-owned exploit and real transaction regressions. Fixtures commit only in the disposable DB. */
final class P0ReviewBoundaryAcceptanceTest extends CIUnitTestCase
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

    protected function setUp(): void
    {
        parent::setUp();
        ApiRuntimeContext::clear();
        $this->db = Database::connect();
        $this->assertSame(0, $this->db->transDepth);
        $this->prefix = 'boundary-review-' . bin2hex(random_bytes(6));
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
                'status' => 'active', 'start_at' => date('Y-m-d H:i:s', time() - 3600), 'end_at' => null]);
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
            foreach (['settings', 'plan_audits', 'clinic_subscriptions', 'clinic_users'] as $table) {
                $this->db->table($table)->whereIn('clinic_id', [$this->clinicA, $this->clinicB])->delete();
            }
        }
        if (isset($this->actor)) {
            $this->db->table('control_plane_audits')->where('actor_user_id', $this->actor)->delete();
        }
        if (isset($this->prefix)) {
            $ownedUsers = $this->db->table('users')->select('id')->like('email', $this->prefix . '-', 'after')->get()->getResultArray();
            $userIds = array_map(static fn(array $row): int => (int) $row['id'], $ownedUsers);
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
            'active_clinic_membership_id', 'ui_locale', 'cp_ui_locale', 'global_mode', 'is_impersonating', 'impersonated_clinic_id']);
        parent::tearDown();
    }

    #[DataProvider('locales')]
    public function testRealPlatformPostLinksPreservesAndReactivates(string $locale): void
    {
        $before=$this->db->table('users')->where('id',$this->target)->get()->getRowArray();
        $this->db->table('clinic_users')->where('clinic_id',$this->clinicA)->where('user_id',$this->target)->delete();
        $this->platformSession();session()->set('cp_ui_locale',$locale);
        $absent = $this->reviewForClinic();
        $response=$this->platformPost(['clinic_id'=>(string)$this->clinicA,'role_id'=>(string)$this->staffRole,'record_revision'=>$absent,'role_reviews'=>$this->offeredRoles]);
        $response->assertStatus(302);
        $this->assertStringContainsString('/controlplane/users/'.$this->target,$response->response()->getHeaderLine('Location'));
        $membership=$this->membership($this->clinicA,$this->target);
        $this->assertSame($this->staffRole,(int)$membership['role_id']);
        $this->assertSame('active',$membership['status']);
        $this->assertMembershipResult($response, 'membershipSaved', true);
        $response = $this->platformPost(['clinic_id'=>(string)$this->clinicA,'role_id'=>(string)$this->actorRole]);
        $this->assertSame($this->staffRole,(int)$this->membership($this->clinicA,$this->target)['role_id']);
        $this->assertMembershipResult($response, 'membershipOperationDenied');
        $this->db->table('clinic_users')->where('id',$membership['id'])->update(['status'=>'inactive']);
        $inactive = $this->reviewForClinic();
        $this->assertNotSame($absent, $inactive);
        $payload = ['clinic_id'=>(string)$this->clinicA, 'role_id'=>(string)$this->actorRole, 'role_reviews'=>$this->offeredRoles];
        foreach (['', $absent, 'invalid'] as $stale) {
            $response = $this->platformPost($payload + ['record_revision'=>$stale]);
            $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
            $this->assertMembershipResult($response, 'membershipChanged');
        }
        $this->db->table('clinic_users')->where('id',$membership['id'])->update(['role_id'=>$this->actorRole]);
        $response = $this->platformPost($payload + ['record_revision'=>$inactive]);
        $this->assertSame('inactive', $this->membership($this->clinicA, $this->target)['status']);
        $this->assertMembershipResult($response, 'membershipChanged');
        $this->platformPost($payload + ['record_revision'=>$this->reviewForClinic()])->assertStatus(302);
        $reactivated=$this->membership($this->clinicA,$this->target);
        $this->assertSame($membership['id'],$reactivated['id']);
        $this->assertSame('active',$reactivated['status']);
        $this->assertSame($this->actorRole,(int)$reactivated['role_id']);
        $this->assertSame(1,$this->db->table('clinic_users')->where('clinic_id',$this->clinicA)->where('user_id',$this->target)->countAllResults());
        $this->assertSame($before,$this->db->table('users')->where('id',$this->target)->get()->getRowArray());
        $this->assertSame($this->staffRole,(int)$this->membership($this->clinicB,$this->target)['role_id']);
    }
    #[DataProvider('locales')]
    public function testPlatformMembershipReviewsProtectAddChangeAndRemove(string $locale): void
    {
        $this->platformSession();
        session()->set('cp_ui_locale', $locale);
        $clinic = $this->clinicA;
        $user = $this->target;
        $row = $this->membership($clinic, $user);
        $id = $row['id'];
        $this->db->table('clinics')->where('id', $this->clinicB)->update(['status'=>'suspended']);
        $other = $this->membership($this->clinicB, $user);
        $profile = function () use ($user): \DOMXPath {
            $page = $this->withSession()->withHeaders([])->get('/controlplane/users/'.$user);
            $page->assertOK();
            $document = new \DOMDocument();
            $document->loadHTML('<?xml encoding="UTF-8">'.$page->response()->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            return new \DOMXPath($document);
        };
        $page = $profile();
        $suspended = '//li[a[@href="'.base_url('controlplane/clinics/'.$this->clinicB).'"]]';
        self::assertStringContainsString(lang('Studio.platformStatus_suspended', [], $locale), $page->evaluate("string($suspended)"));
        self::assertSame(0, $page->query('//dialog[@id="membership-'.$other['id'].'"]')->length);
        self::assertSame(0, $page->query('//select[@id="addMembershipClinic"]/option[@value="'.$this->clinicB.'"]')->length);
        $fields = function (\DOMXPath $page) use ($id): array {
            $form = '//dialog[@id="membership-'.$id.'"]//form[.//select[@name="role_id"]]';
            $read = fn($name) => $page->evaluate('string('.$form.'//input[@name="'.$name.'"]/@value)');
            return ['role_id'=>(string) $this->actorRole, 'record_revision'=>$read('record_revision'), 'role_reviews'=>$read('role_reviews')];
        };
        $old = $fields($page);
        $change = fn(int $grant) => $this->db->table('role_permissions')->where('role_id', $this->actorRole)->update(['granted'=>$grant]);
        $change(0);
        $this->assertMembershipResult($this->platformPost($old, "$id/update-role"), 'membershipChanged');
        self::assertSame($row, $this->membership($clinic, $user));
        $new = $fields($profile());
        $this->assertMembershipResult($this->platformPost($new, "$id/update-role"), 'membershipSaved', true);
        self::assertSame($this->actorRole, (int) $this->membership($clinic, $user)['role_id']);
        $this->assertMembershipResult($this->platformPost($old, "$id/remove"), 'membershipChanged');
        $fresh = $fields($profile());
        $this->assertMembershipResult($this->platformPost(['record_revision'=>$fresh['record_revision']], "$id/remove"), 'membershipSaved', true);
        $add = ['clinic_id'=>$clinic, 'role_id'=>$this->actorRole, 'record_revision'=>$this->reviewForClinic(), 'role_reviews'=>$this->offeredRoles];
        $change(1);
        $this->assertMembershipResult($this->platformPost($add), 'membershipChanged');
        self::assertSame('inactive', $this->membership($clinic, $user)['status']);
        self::assertSame($other, $this->membership($this->clinicB, $user));
    }

    public static function locales():array {return [['en'],['ar']];}

    #[DataProvider('badIds')]
    public function testRealPlatformPostRejectsNonIdsWithoutMutation(string $field,mixed $value): void
    {
        $this->platformSession();
        $before=$this->membership($this->clinicA,$this->target);$audit=$this->auditCount();
        $data=['clinic_id'=>(string)$this->clinicA,'role_id'=>(string)$this->staffRole];$data[$field]=$value;
        $this->assertMembershipResult($this->platformPost($data), 'membershipClinicRoleRequired');
        $this->assertSame($before,$this->membership($this->clinicA,$this->target));
        $this->assertSame($audit,$this->auditCount());
    }
    public static function badIds():array
    {
        $out=[];foreach(['clinic_id','role_id'] as $field) foreach([null,[],['1'],'0','-1','+1','1.0','1e2','1garbage',' 1','9223372036854775808'] as $i=>$value) $out[$field.'-'.$i]=[$field,$value];return $out;
    }

    public function testAppApiNeverEnablesWebImpersonationEvenForARealMember(): void
    {
        $this->platformGrant();
        foreach([true,false] as $withMembership){
            $this->login();
            if(!$withMembership)$this->db->table('clinic_users')->where('clinic_id',$this->clinicA)->where('user_id',$this->actor)->delete();
            session()->set(['is_impersonating'=>true,'impersonated_clinic_id'=>$this->clinicA]);
            $response=$this->withSession(session()->get())->withHeaders([])->get('/app-api/v1/patients');
            $response->assertStatus(403);
            $this->assertSame('tenant_context_forbidden',json_decode($response->getJSON(),true)['error']['code']??null);
            $this->assertStringNotContainsString('<html',$response->response()->getBody());
            $this->login();session()->set(['is_impersonating'=>true,'impersonated_clinic_id'=>$this->clinicA]);
            $hash=service('security')->getHash();$config=config('Security');
            $mutation=$this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash])->post('/app-api/v1/patients',[$config->tokenName=>$hash,'first_name'=>'Synthetic','last_name'=>'Denied']);
            $mutation->assertStatus(403);
            $this->assertSame('tenant_context_forbidden',json_decode($mutation->getJSON(),true)['error']['code']??null);
        }
    }

    public function testWebImpersonationUsesSessionRegardlessOfUnrelatedBearerHeader():void
    {
        $this->platformGrant();$this->login();
        $this->db->table('clinic_users')->where('clinic_id',$this->clinicA)->where('user_id',$this->actor)->delete();
        session()->set(['is_impersonating'=>true,'impersonated_clinic_id'=>$this->clinicA]);
        $this->withSession(session()->get())->withHeaders(['Authorization'=>'Bearer unrelated-invalid-token'])->get('/profile')->assertStatus(200);
        $api=$this->withSession(session()->get())->withHeaders(['Authorization'=>'Bearer unrelated-invalid-token','X-Clinic-Id'=>(string)$this->clinicA])->get('/api/v1/search/users');
        $api->assertStatus(401);
        $this->assertSame('unauthenticated',json_decode($api->getJSON(),true)['error']['code']??null);
    }

    #[DataProvider('invalidRoleKinds')]
    public function testCanonicalRoleDenialAcrossActualSessionEntryRoutes(string $kind):void
    {
        if($kind==='inactive') {
            $this->db->table('roles')->where('id',$this->actorRole)->update(['is_active'=>0]);
            $roleId=$this->actorRole;
        } elseif($kind==='foreign') {
            $roleId=$this->customRole('foreign',$this->clinicB);
        } elseif($kind==='platform') {
            $roleId=$this->systemRole('super_admin');
        } else {
            // Canonical FK cascades a deleted role's memberships; do not disable constraints.
            $this->db->table('roles')->where('id',$this->actorRole)->delete();
            $roleId=null;
        }
        if($roleId!==null)$this->db->table('clinic_users')->where('clinic_id',$this->clinicA)->where('user_id',$this->actor)->update(['role_id'=>$roleId]);
        foreach(['/profile','/file/download/999999999','/file/inline/999999999','/api/notifications','/app-api/v1/patients'] as $path){
            $this->login();session()->set(['active_clinic_role_id'=>$this->staffRole,'active_clinic_membership_id'=>999999]);
            $response=$this->withSession(session()->get())->withHeaders(['Accept'=>'application/json','X-Requested-With'=>'XMLHttpRequest'])->get($path);
            $response->assertStatus(403);
            $this->assertSame('tenant_context_forbidden',json_decode($response->getJSON(),true)['error']['code']??null,$path);
            $this->assertNull(session()->get('active_clinic_role_id'));
            $this->assertNull(session()->get('active_clinic_membership_id'));
            $this->assertStringNotContainsString('<html',$response->response()->getBody());
        }
    }
    public static function invalidRoleKinds():array {return [['inactive'],['foreign'],['platform'],['missing']];}

    private function platformGrant():void
    {
        $this->db->table('user_roles')->insert(['user_id'=>$this->actor,'role_id'=>$this->systemRole('super_admin'),'assigned_by'=>$this->actor,'assigned_at'=>date('Y-m-d H:i:s'),'is_active'=>1]);
    }
    private function platformSession():void
    {
        $this->platformGrant();$this->login();
        session()->remove(['active_clinic_id','active_clinic_role_id','active_clinic_membership_id']);
        session()->set('global_mode',true);
    }
    private function assertMembershipResult($response, string $label, bool $success = false): void
    {
        $path = 'controlplane/users/'.$this->target;
        $response->assertStatus(302);
        self::assertSame('/'.$path, parse_url($response->getRedirectUrl(), PHP_URL_PATH));
        $query = parse_url($response->getRedirectUrl(), PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^result=[a-f0-9]{32}$/D', $query);
        $token = substr($query, 7);
        $other = \App\Services\PlatformAccountResult::take('controlplane/users/'.$this->actor, $token);
        self::assertSame(lang('PlatformAccount.resultUnavailable'), $other['error']);
        $outcome = \App\Services\PlatformAccountResult::take($path, $token);
        self::assertStringEndsWith(lang('UserRole.'.$label), $outcome[$success ? 'success' : 'error']);
        if ($label === 'membershipChanged') self::assertSame($this->clinicA, $outcome['reviewClinic']);
        self::assertSame(lang('PlatformAccount.resultUnavailable'), \App\Services\PlatformAccountResult::take($path, $token)['error']);
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('success'));
    }

    private string $offeredRoles;

    private function reviewForClinic(): string
    {
        $page = $this->withSession()->withHeaders([])->get('/controlplane/users/'.$this->target);
        $page->assertOK();
        $document = new \DOMDocument();
        $document->loadHTML($page->response()->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);
        $this->offeredRoles = $xpath->evaluate('string(//dialog[@id="platform-membership-add"]//input[@name="role_reviews"]/@value)');
        $revision = $xpath->evaluate('string(//select[@id="addMembershipClinic"]/option[@value="'.$this->clinicA.'"]/@data-revision)');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
        $this->assertSame(0, $xpath->query('//select[@id="addMembershipClinic"]/option[@value="'.$this->clinicB.'"]')->length);
        return $revision;
    }

    private function platformPost(array $data, string $action = 'add')
    {
        $hash=service('security')->getHash();$config=config('Security');
        return $this->withSession(session()->get())->withHeaders(['Referer'=>base_url('controlplane/users/'.$this->target),'Cookie'=>$config->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash])->post('/controlplane/users/'.$this->target.'/memberships/'.$action,array_merge($data,[$config->tokenName=>$hash]));
    }

    private function login(): void
    {
        session()->remove(['is_impersonating', 'impersonated_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
        session()->set(['identity' => $this->prefix . '-actor@example.test', 'user_id' => $this->actor,
            'last_check' => time(), 'global_mode' => false, 'active_clinic_id' => $this->clinicA]);
    }
    private function auditCount(): int { return $this->db->table('control_plane_audits')->where('actor_user_id', $this->actor)->countAllResults(); }
    private function membership(int $clinic, int $user): array { return $this->db->table('clinic_users')->where('clinic_id', $clinic)->where('user_id', $user)->get()->getRowArray(); }
    private function user(string $name, int $active = 1): int
    {
        $this->db->table('users')->insert(['ip_address' => '127.0.0.1', 'username' => $this->prefix . '-' . $name,
            'email' => $this->prefix . '-' . $name . '@example.test', 'password' => password_hash('Synthetic-password-42', PASSWORD_BCRYPT),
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
