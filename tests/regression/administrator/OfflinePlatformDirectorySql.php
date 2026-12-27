<?php

declare(strict_types=1);

use App\Services\ClinicAdminLifecycleService;
use App\Services\ControlPlaneSubscriptionService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/** Only through the administrator preflight on a private synthetic copy. All fixture DML rolls back. */
final class OfflinePlatformDirectorySql extends CIUnitTestCase
{
    use FeatureTestTrait;

    private array $operator;
    private string $prefix;
    private array $totals;

    private function page(string $table, string $sort, string $dir, int $offset, int $length, array $filters = []): array
    {
        $token = csrf_hash();
        $response = $this->withSession($this->operator)->withHeaders([
            'Cookie'=>config('Security')->cookieName.'='.$token, 'X-CSRF-TOKEN'=>$token,
            'X-Requested-With'=>'XMLHttpRequest',
        ])->post('/controlplane/'.$table, $filters + [
            csrf_token()=>$token, 'draw'=>9, 'q'=>$this->prefix, 'start'=>$offset, 'length'=>$length,
            'order'=>[['column'=>0, 'dir'=>$dir]], 'columns'=>[['data'=>$sort]],
        ]);
        $response->assertStatus(200);
        $body = json_decode($response->response()->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(9, $body['draw']);
        self::assertSame($this->totals[$table], $body['recordsTotal']);
        self::assertNotEmpty($body['csrf_token']);
        return $body;
    }

    private function comparePages(string $table, array $reference, array $columns): void
    {
        foreach ($columns as $column) {
            foreach (['asc','desc'] as $dir) {
                $rows = $reference;
                usort($rows, static fn($a, $b) => $b['created'] <=> $a['created'] ?: $b['id'] <=> $a['id']);
                usort($rows, static fn($a, $b) => $dir === 'asc'
                    ? $a[$column] <=> $b[$column] : $b[$column] <=> $a[$column]);
                foreach ([0, 100, 200] as $offset) {
                    $page = $this->page($table, $column, $dir, $offset, 100);
                    $slice = array_slice($rows, $offset, 100);
                    self::assertSame(count($rows), $page['recordsFiltered']);
                    self::assertSame(array_column($slice, 'id'), array_map('intval', array_column($page['data'], 'id')),
                        "$table $column $dir $offset");
                    foreach ($page['data'] as $i=>$item) {
                        self::assertEquals($slice[$i][$column], $item[$column]);
                        self::assertArrayNotHasKey('password', $item);
                    }
                }
            }
        }
    }

    public function testDirectoryPagesMatchStableFullSortAndReviewTargets(): void
    {
        self::assertSame('administrator', getenv('PERF_WORKLOAD'));
        verifyProviderCopy();
        $db = Config\Database::connect();
        $actor = $db->table('users u')->select('u.id, u.email, r.role_id')
            ->join('user_roles r', 'r.user_id=u.id')->join('roles s', 's.id=r.role_id')
            ->where(['s.slug'=>'super_admin','s.clinic_id'=>null,'s.is_active'=>1,'r.is_active'=>1,'u.active'=>1])
            ->where('(r.expires_at IS NULL OR r.expires_at > CURRENT_TIMESTAMP)', null, false)->get(1)->getRowArray();
        self::assertNotEmpty($actor);
        $this->operator = ['user_id'=>(int) $actor['id'], 'email'=>$actor['email'], 'identity'=>$actor['email'],
            'last_check'=>time(), 'logged_in'=>true, 'global_mode'=>true, 'cp_ui_locale'=>'ar'];
        $manager = (int) $db->table('roles')->where(['slug'=>'practice_manager','clinic_id'=>null])->get(1)->getRow('id');
        self::assertGreaterThan(0, $manager);
        $this->prefix = 'paged-'.bin2hex(random_bytes(5));
        self::assertTrue($db->transBegin());
        try {
            $people = $practices = [];
            for ($i = 0; $i < 213; ++$i) {
                $slug = sprintf('%s-%03d', $this->prefix, $i);
                $people[] = ['ip_address'=>'127.0.0.1','username'=>$slug,'email'=>$slug.'@example.test',
                    'password'=>'unused-synthetic-hash','first_name'=>['Sam','sam','سمير'][$i % 3],
                    'last_name'=>'Same', 'active'=>(int) ($i !== 0), 'created_on'=>1700000000 + ($i % 4) * 43200];
                $practices[] = ['name'=>['Zulu','alpha','عيادة'][$i % 3], 'slug'=>$slug, 'uuid'=>bin2hex(random_bytes(16)),
                    'status'=>$i % 4 === 3 ? 'suspended' : 'active', 'created_at'=>'2026-01-01 00:00:0'.($i % 2)];
            }
            $literal = 'بحث%_'.$this->prefix;
            $punctuation = "س!لام'".$this->prefix;
            $people[210]['first_name'] = $practices[210]['name'] = $punctuation;
            $people[211]['first_name'] = $practices[211]['name'] = $literal;
            $people[212]['first_name'] = $practices[212]['name'] = 'بحثAX'.$this->prefix;
            self::assertSame(213, $db->table('users')->insertBatch($people));
            self::assertSame(213, $db->table('clinics')->insertBatch($practices));
            foreach (['users'=>'username','clinics'=>'slug'] as $table=>$field) {
                $ids[$table] = array_map('intval', array_column($db->table($table)->select('id')
                    ->like($field, $this->prefix, 'after')->orderBy($field)->get()->getResultArray(), 'id'));
                $this->totals[$table] = $db->table($table)->countAllResults();
            }
            [$u, $c] = [$ids['users'], $ids['clinics']];
            foreach ([0,1,2] as $i) {
                self::assertTrue($db->table('user_roles')->insert(['user_id'=>$u[$i], 'role_id'=>$actor['role_id'],
                    'assigned_by'=>$actor['id'],'is_active'=>1,'expires_at'=>$i === 2 ? '2001-01-01 00:00:00' : null]));
            }
            foreach ([[0,0],[1,0],[1,1],[2,2],[2,0],[3,3]] as [$user,$clinic]) {
                self::assertTrue($db->table('clinic_users')->insert(['clinic_id'=>$c[$clinic], 'user_id'=>$u[$user],
                    'role_id'=>$manager,'status'=>$user === 3 ? 'inactive' : 'active','created_at'=>'2026-01-01 00:00:00']));
            }
            self::assertTrue($db->table('settings')->insert(['clinic_id'=>$c[0],
                'setting_key'=>ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN,
                'setting_value'=>(string) $u[0], 'setting_type'=>'number']));
            foreach (['Year','Month'] as $i=>$name) {
                self::assertTrue($db->table('plans')->insert(['name'=>$name.$this->prefix,'status'=>'active','features_json'=>'{}',
                    'limits_json'=>$i ? '{"price":11}' : '{"price":120,"duration":"yearly"}']));
                $plans[] = (int) $db->insertID();
            }
            foreach ([[0,1,null],[0,0,null],[1,1,'2001-01-01 00:00:00'],[2,1,null],[2,0,'2030-01-01 00:00:00']] as [$clinic,$plan,$end]) {
                self::assertTrue($db->table('clinic_subscriptions')->insert(['clinic_id'=>$c[$clinic], 'plan_id'=>$plans[$plan],
                    'status'=>'active','start_at'=>'2000-01-01 00:00:00','end_at'=>$end]));
            }
            // Build the reference before the first request initializes the platform timezone.
            $zone = new DateTimeZone((new App\Services\SettingsService())->getTimezone());
            $users = $clinics = [];
            foreach ($people as $i=>$person) {
                $names = [['Zulu'],['Zulu','alpha'],['عيادة','Zulu']][$i] ?? [];
                $users[] = ['id'=>$u[$i], 'name'=>$person['first_name'].' Same', 'created'=>$person['created_on'],
                    'created_on'=>(new DateTimeImmutable('@'.$person['created_on']))->setTimezone($zone)->format('Y-m-d'), 'clinic_names'=>$names, 'clinic_count'=>count($names),
                    'role'=>['Clinic Staff','Super Admin','Clinic Staff'][$i] ?? 'User', 'status'=>$i ? 'active' : 'inactive'];
                $clinics[] = ['id'=>$c[$i], 'name'=>$practices[$i]['name'],'created'=>$practices[$i]['created_at'],
                    'status'=>$practices[$i]['status'],'admin_email'=>$i < 4 ? $person['email'] : 'None',
                    'plan_name'=>$i < 3 ? ($i ? 'Month' : 'Year').$this->prefix : 'Unassigned', 'mrr'=>[10,11,11][$i] ?? 0];
            }
            $this->comparePages('users', $users, ['name','role','clinic_names','clinic_count','status','created_on']);
            $this->comparePages('clinics', $clinics, ['name','status','plan_name','mrr','admin_email']);

            foreach (['users','clinics'] as $table) {
                foreach ([210=>$punctuation, 211=>$literal] as $i=>$term) {
                    $result = $this->page($table,'name','asc',0,100,['q'=>$term]);
                    self::assertSame(1, $result['recordsFiltered'], "$table literal search $i");
                    self::assertSame($ids[$table][$i], (int) $result['data'][0]['id']);
                }
            }
            $numeric = $this->page('clinics','id','asc',0,100,['q'=>(string) $c[0], 'plan_id'=>$plans[0]]);
            self::assertSame($c[0], (int) $numeric['data'][0]['id']);
            $inactive = $this->page('users','name','asc',0,100,['status'=>'inactive']);
            self::assertSame(1, $inactive['recordsFiltered']);
            $disabled = $inactive['data'][0];
            self::assertFalse($disabled['platform_access']);
            self::assertTrue($disabled['restores_platform_access']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{48}$/D', $disabled['account_review']);
            self::assertSame([], $this->page('users','name','asc',213,100)['data']);
            self::assertCount(200, $this->page('users','name','asc',0,999)['data']);
            $selected = $this->page('clinics','plan_name','asc',0,100,['plan_id'=>$plans[0],'status'=>'active']);
            self::assertSame(1, $selected['recordsFiltered']);
            $clinic = $selected['data'][0];
            self::assertSame($c[0], (int) $clinic['id']);
            self::assertTrue($clinic['admin_is_designated']);
            self::assertSame('disabled_user', $clinic['admin_state']);
            self::assertTrue($clinic['can_impersonate']);
            $terms = new ControlPlaneSubscriptionService();
            self::assertSame($terms->clinicStatusReview(['id'=>$c[0]] + $practices[0], $terms->replacementReview($c[0])),
                $clinic['status_reviews']);
            $month = $this->page('clinics','id','asc',0,100,['plan_id'=>$plans[1]]);
            self::assertSame(2, $month['recordsFiltered']);
            self::assertFalse($month['data'][0]['can_impersonate']);
            self::assertTrue($month['data'][1]['can_impersonate']);
            self::assertTrue($month['data'][0]['admin_is_fallback']);
            self::assertSame('active', $db->table('clinic_subscriptions')->where('clinic_id',$c[1])->get()->getRow('status'));
        } finally {
            self::assertTrue($db->transRollback());
            session()->destroy();
        }
    }
}
