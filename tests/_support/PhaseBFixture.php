<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Libraries\ApiRuntimeContext;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;

/** Synthetic, committed fixtures: scheduling services must own their transactions. */
abstract class PhaseBFixture extends CIUnitTestCase
{
    use FeatureTestTrait {
        call as private featureCall;
    }
    protected $db;
    protected int $clinic;
    protected int $otherClinic;
    protected int $actor;
    protected int $patient;
    protected int $plan;
    protected int $role;
    protected array $providers = [];
    protected array $users = [];
    protected string $email;
    protected string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetRenderer();
        ApiRuntimeContext::clear();
        session()->destroy();
        $this->db = Database::connect();
        $this->assertSame(0, $this->db->transDepth);
        $this->prefix = 'phaseb_' . bin2hex(random_bytes(6));
        $this->clinic = $this->newClinic('a');
        $this->otherClinic = $this->newClinic('b');
        $this->db->table('plans')->insert(['name'=>$this->prefix,'status'=>'active','limits_json'=>'{}','features_json'=>'{}']);
        $this->plan = (int)$this->db->insertID();
        foreach ([$this->clinic, $this->otherClinic] as $cid) {
            $this->db->table('clinic_subscriptions')->insert(['clinic_id'=>$cid,'plan_id'=>$this->plan,'status'=>'active','start_at'=>'2020-01-01 00:00:00','end_at'=>null]);
        }
        $this->actor = $this->newUser('Operator');
        $this->email = $this->db->table('users')->where('id',$this->actor)->get()->getRow('email');
        $this->db->table('roles')->insert(['name'=>$this->prefix,'slug'=>$this->prefix,'clinic_id'=>$this->clinic,'is_active'=>1,'is_system'=>0,'created_by'=>$this->actor]);
        $this->role = (int)$this->db->insertID();
        foreach (['appointments'=>['view','create','edit','delete'], 'settings'=>['view','edit'], 'patients'=>['view']] as $module=>$actions) {
            foreach ($actions as $action) {
                $permission = $this->db->table('permissions')->where(['module'=>$module,'action'=>$action])->get()->getRowArray();
                if (!$permission) {
                    $this->db->table('permissions')->insert(['name'=>ucfirst($action).' '.$module,'module'=>$module,'action'=>$action]);
                    $permission = ['id'=>(int)$this->db->insertID()];
                }
                $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission['id'],'granted'=>1]);
            }
        }
        $this->membership($this->actor,$this->clinic,$this->role);
        $doctor = $this->db->table('roles')->where('slug','doctor')->get()->getRowArray();
        if (!$doctor) { throw new \RuntimeException('Canonical synthetic doctor role missing'); }
        for ($i=0;$i<4;$i++) {
            $id=$this->newUser('Duplicate');
            $this->providers[]=$id;
            $this->membership($id,$this->clinic,(int)$doctor['id']);
        }
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->prefix,'first_name'=>'Synthetic','last_name'=>'Patient','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $this->patient=(int)$this->db->insertID();
        foreach (['dynamic_doctor_scheduling_enabled'=>true,'working_days'=>['monday','tuesday','wednesday','thursday','friday','saturday','sunday'],'working_hours_start'=>'09:00','working_hours_end'=>'17:00','timezone'=>'Asia/Hebron','appointment_duration'=>30,'booking_chair_names'=>['Legacy room'],'booking_chair_count'=>1] as $key=>$value) {
            $this->setting($key,$value);
        }
        $this->login();
    }

    protected function tearDown(): void
    {
        ApiRuntimeContext::clear();
        while ($this->db && $this->db->transDepth>0) { $this->db->transRollback(); }
        if (isset($this->clinic)) {
            foreach (['appointment_status_history','clinical_procedure_status_history','clinical_procedures','treatments','activity_logs','clinic_provider_profiles','appointments','clinic_rooms','settings','patients','clinic_subscriptions','clinic_users'] as $table) {
                if ($this->db->tableExists($table) && $this->db->fieldExists('clinic_id',$table)) {
                    $this->db->table($table)->whereIn('clinic_id',[$this->clinic,$this->otherClinic])->delete();
                }
            }
            if (isset($this->role)) {
                $this->db->table('role_permissions')->where('role_id',$this->role)->delete();
                $this->db->table('roles')->where('id',$this->role)->delete();
            }
            foreach (['api_tokens','activity_logs','users_groups','user_roles','user_permissions'] as $table) {
                if ($this->users && $this->db->tableExists($table)) { $this->db->table($table)->whereIn('user_id',$this->users)->delete(); }
            }
            if ($this->users) { $this->db->table('users')->whereIn('id',$this->users)->delete(); }
            $this->db->table('clinics')->whereIn('id',[$this->clinic,$this->otherClinic])->delete();
            if (isset($this->plan)) { $this->db->table('plans')->where('id',$this->plan)->delete(); }
        }
        $this->db->resetTransStatus();
        session()->destroy();
        $this->resetRenderer();
        \CodeIgniter\I18n\Time::setTestNow();
        parent::tearDown();
    }

    public function call(string $method, string $path, ?array $params = null)
    {
        $this->resetRenderer();
        if ($method === 'POST' && is_array($params)) {
            $params = StudioFormInputs::fill($path, $params);
        }
        return $this->featureCall($method, $path, $params);
    }

    /** Send exactly these controls, including deliberately missing values, without synthetic defaults. */
    protected function postRenderedFields(string $path, array $fields)
    {
        $this->resetRenderer();
        return $this->featureCall('POST', $path, $fields);
    }

    /** Use the revision from the real confirmation the operator saw. */
    protected function reviewedRevision(string $path, string $command): string
    {
        $page = $this->withSession(session()->get())->withHeaders([])->get($path);
        $page->assertStatus(200);
        $pattern = '/id="'.preg_quote($command, '/').'-form"[^>]*data-revision="([a-f0-9]{64})"/';
        self::assertSame(1, preg_match($pattern, (string) $page->response()->getBody(), $match), $command);
        return $match[1];
    }

    /** Read one live editor or action form. Keep the returned value for stale and retry tests. */
    protected function reviewedForm(string $path, string $action = 'update'): array
    {
        $path = trim($path, '/');
        service('superglobals')->setGlobalArray('post', []);
        $page = $this->withSession()->withHeaders([])->get($path.($action === 'update' ? '/edit' : ''));
        $page->assertStatus(200);
        $doc = new \DOMDocument();
        $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($doc);
        $input = $xpath->query("//form[contains(@action,'/$path/$action')]//input[@name='record_revision']");
        self::assertSame(1, $input->length, "$path/$action");
        $value = $input->item(0)->getAttribute('value');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $value);
        return ['record_revision' => $value];
    }

    protected function deleteReviewed(string $path, string $revision)
    {
        $hash = csrf_hash();
        return $this->withSession(session()->get())->withHeaders([
            'Cookie' => config('Security')->cookieName.'='.$hash,
            'X-CSRF-TOKEN' => $hash, 'X-Requested-With' => 'XMLHttpRequest',
            'X-Record-Revision' => $revision,
        ])->delete($path);
    }

    protected function resetRenderer(): void
    {
        \Config\Services::resetSingle('renderer');
    }

    protected function newClinic(string $suffix): int
    {
        $this->db->table('clinics')->insert(['name'=>$this->prefix.$suffix,'slug'=>$this->prefix.$suffix,'uuid'=>bin2hex(random_bytes(16)),'status'=>'active']);
        return (int)$this->db->insertID();
    }
    protected function openPlatformVisit(int $admin): void
    {
        $email = $this->db->table('users')->where('id', $admin)->get()->getRow('email');
        session()->set(['user_id' => $admin, 'identity' => $email, 'global_mode' => true]);
        session()->remove(['active_clinic_id', 'active_clinic_membership_id', 'active_clinic_role_id']);
        $security = config('Security');
        $hash = service('security')->getHash();
        $this->withSession(session()->get())->withHeaders([
            'Cookie' => $security->cookieName . '=' . $hash, 'X-CSRF-TOKEN' => $hash,
        ])->post('controlplane/impersonate', [
            'clinic_id' => (string) $this->clinic, 'rendered_context' => \App\Libraries\StudioContext::marker(),
            $security->tokenName => $hash,
        ])->assertRedirectTo(site_url('dashboard'));
        self::assertSame($this->clinic, session('active_clinic_id'));
        self::assertTrue(\App\Libraries\ImpersonationVisit::allowsClinicWork(true));
        self::assertSame(1, $this->db->table('control_plane_audits')->where([
            'actor_user_id' => $admin, 'event_type' => 'clinic_impersonate',
        ])->countAllResults());
    }

    protected function platformOperator(): int
    {
        $admin = $this->newUser('Platform');
        $role = (new \App\Services\PermissionService($this->db))->getSuperAdminRoleId();
        self::assertNotNull($role);
        $this->db->table('user_roles')->insert([
            'user_id' => $admin, 'role_id' => $role, 'assigned_by' => $this->actor, 'is_active' => 1,
        ]);
        return $admin;
    }

    protected function newUser(string $name): int
    {
        $email=$this->prefix.'_'.count($this->users).'@example.test';
        $this->db->table('users')->insert(['ip_address'=>'127.0.0.1','username'=>$email,'email'=>$email,'password'=>password_hash('Synthetic-pass-42',PASSWORD_BCRYPT),'first_name'=>$name,'last_name'=>'Doctor','active'=>1,'created_on'=>time()]);
        $id=(int)$this->db->insertID(); $this->users[]=$id; return $id;
    }
    protected function membership(int $user,int $clinic,int $role): void
    {
        $this->db->table('clinic_users')->insert(['user_id'=>$user,'clinic_id'=>$clinic,'role_id'=>$role,'status'=>'active']);
    }
    protected function grantReceiptExtension(): array
    {
        $key = ['module'=>'finance', 'action'=>'correct_receipts'];
        $permission = $this->db->table('permissions')->where($key)->get()->getRow('id');
        if (!$permission) {
            $this->db->table('permissions')->insert($key + ['name'=>'Correct earlier and other staff receipts']);
            $permission = $this->db->insertID();
        }
        $grant = ['role_id'=>$this->role, 'permission_id'=>$permission, 'granted'=>1];
        self::assertTrue($this->db->table('role_permissions')->insert($grant));
        return $grant;
    }

    protected function setting(string $key,$value): void
    {
        $this->db->table('settings')->where(['clinic_id'=>$this->clinic,'setting_key'=>$key])->delete();
        $type=is_array($value)?'json':(is_bool($value)?'boolean':(is_int($value)?'number':'string'));
        $serialized=is_array($value)?json_encode($value):(is_bool($value)?($value?'1':'0'):(string)$value);
        $this->db->table('settings')->insert(['clinic_id'=>$this->clinic,'setting_key'=>$key,'setting_value'=>$serialized,'setting_type'=>$type]);
    }
    protected function assertArchivedDownload(array $file): void
    {
        $download = $this->withSession()->get('/file/download/'.$file['id']);
        $download->assertStatus(200);
        ob_start();
        $download->response()->sendBody();
        $bytes = ob_get_clean();
        self::assertNotEmpty($bytes);
        self::assertSame(file_get_contents(WRITEPATH.'uploads/'.$file['file_path']), $bytes);
    }

    protected function expireClinic(): void
    {
        if (!$this->db->fieldExists('grace_days', 'clinic_subscriptions')) {
            self::markTestSkipped('Requires subscription grace schema.');
        }
        $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinic)
            ->update(['end_at'=>gmdate('Y-m-d H:i:s', time() - 86400), 'grace_days'=>0]);
    }

    protected function login(string $locale='en'): void
    {
        ApiRuntimeContext::clear();
        session()->set(['user_id'=>$this->actor,'identity'=>$this->email,'active_clinic_id'=>$this->clinic,'global_mode'=>false,'ui_locale'=>$locale,'is_impersonating'=>false]);
        $this->withSession(session()->get())->withHeaders([]);
    }
    protected function futureWorkingDate(int $daysOffset = 0): string
    {
        $now = \App\Services\ClinicTemporalPolicyService::now(new \DateTimeZone('Asia/Hebron'));
        $monday = $now->modify('next monday');
        if ($daysOffset !== 0) {
            $monday = $monday->modify(($daysOffset > 0 ? '+' : '') . $daysOffset . ' days');
        }
        return $monday->format('Y-m-d');
    }
    protected function payload(array $extra=[]): array
    {
        return array_replace(['patient_id'=>$this->patient,'provider_user_id'=>$this->providers[0],'appointment_date'=>$this->futureWorkingDate(),'appointment_time'=>'10:00','duration'=>30,'appointment_type'=>'consultation','status'=>'scheduled','notes'=>'Synthetic scheduling acceptance'],$extra);
    }
}
