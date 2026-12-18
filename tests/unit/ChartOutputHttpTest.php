<?php
declare(strict_types=1);
namespace Tests\unit;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__,2).'/scripts/TestDatabasePreflight.php';

/** Real registered web routes; run only via the isolated safe_test_runner. */
final class ChartOutputHttpTest extends \Tests\Support\PhaseBFixture
{
    protected function setUp(): void
    {
        // These routed tests require the real settings service, even when a
        // preceding pure unit suite injected a settings mock in this process.
        \Config\Services::resetSingle('settings');
        $config = new \Config\Database();
        $errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests,$config->default);
        if ($errors || $config->defaultGroup!=='tests') throw new \RuntimeException('Isolated tests configuration required.');
        $db = \Config\Database::connect('tests');
        $liveErrors=\Scripts\TestDatabasePreflight::validateLiveConnection($db);
        if ($liveErrors) throw new \RuntimeException(implode('; ',$liveErrors).' [configured tests port '.(string)$config->tests['port'].']');
        $ownership=\Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
        if (!$db->tableExists('_test_db_marker') || !$ownership['allowed']) throw new \RuntimeException($ownership['reason']);
        parent::setUp();
        $permission = $db->table('permissions')->where(['module'=>'examinations','action'=>'view'])->get()->getRow('id');
        $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}','limits_json'=>'{"exports":10,"storage_gb":1}',
        ]);
        $db->table('examinations')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'examination_id'=>$this->prefix,
            'examination_date'=>'2026-01-01', 'examination_type'=>'initial','created_by'=>$this->providers[0],
            'chief_complaint'=>'Signed <script> / ألم', 'status'=>'completed', 'treating_name_snapshot'=>'Treating',
        ]);
        $this->id = (int) $db->insertID();
        $this->login();
    }

    private int $id;

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            foreach ($this->files() as $file) {
                $path = WRITEPATH . 'uploads/clinic_' . $this->clinic . '/' . basename($file['file_name']);
                if (is_file($path)) unlink($path);
            }
            foreach (['file_attachments','patient_odontogram_snapshots','odontograms','examination_note_addenda','examination_note_signatures','examinations',
                'plan_audits','plan_usage'] as $table) {
                $this->db->table($table)->where('clinic_id',$this->clinic)->delete();
            }
        }
        parent::tearDown();
    }

    private function files(): array
    {
        return $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
    }

    private function missing(callable $request): void
    {
        try {
            $request()->assertStatus(404);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404,$e->getCode());
        }
    }
    private function submit(string $url, string $key, array $fields = [])
    {
        $hash = service('security')->getHash();
        $config = config('Security');
        return $this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash])
            ->post($url, $fields + ['print_request'=>$key,$config->tokenName=>$hash]);
    }

    private function tooth(int $number, string $condition, ?int $visit = null): void
    {
        $this->db->table('odontograms')->insert([
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'tooth_number'=>$number,'tooth_position'=>'upper_right',
            'examination_id'=>$visit,'condition_type'=>$condition,'condition_description'=>"Line one\n<unsafe>",
            'treatment_notes'=>'0','treatment_status'=>null,
        ]);
    }

    public function testChartOutput(): void
    {
        $base = "/odontogram/$this->patient";
        $query = "?examination_id=$this->id";
        $empty = json_decode($this->get("$base/data")->response()->getBody(),true);
        self::assertSame(0,$empty['stats']['healthy_count']);
        self::assertSame(32,$empty['stats']['unrecorded_count']);
        $this->tooth(5,'cavity');
        $this->tooth(5,'healthy',$this->id);
        $this->tooth(8,'implant');
        $visit = json_decode($this->get("$base/data$query")->response()->getBody(),true);
        self::assertSame([false,true],array_column($visit['odontogram'],'inherited_from_baseline'));
        self::assertSame(1,$visit['stats']['healthy_count']);
        self::assertSame(0,$visit['stats']['cavities']);
        self::assertSame(0,$visit['stats']['needs_attention']);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $page = $this->get($base.$query);
            $page->assertStatus(200);
            self::assertStringContainsString('/print?examination_id='.$this->id,html_entity_decode($page->response()->getBody()));
        }
        foreach (['export','print','pdf','download-pdf'] as $alias) {
            $url = "$base/$alias$query";
            $before = $this->files();
            $this->get($url)->assertStatus(200);
            $this->call('HEAD',$url)->assertStatus(200);
            self::assertSame($before,$this->files());
            $key = bin2hex(random_bytes(16));
            $live = $this->submit($url,$key);
            $files = $this->files();
            self::assertCount(count($before)+1,$files);
            $file = end($files);
            self::assertSame('text/html',$file['mime_type']);
            self::assertSame($alias==='download-pdf'?'odontogram_pdf_download':'odontogram_'.$alias,$file['purpose']);
            self::assertStringEndsWith('.html',$file['original_name']);
            $bytes = file_get_contents(WRITEPATH.'uploads/'.$file['file_path']);
            self::assertStringContainsString('dir="rtl"',$bytes);
            self::assertStringContainsString('5 (FDI 15)',$bytes);
            self::assertStringContainsString("Line one\n&lt;unsafe&gt;",$bytes);
            self::assertStringContainsString('>0</span>',$bytes);
            self::assertSame(11,substr_count($bytes,'data-condition='));
            self::assertDoesNotMatchRegularExpression('/<script|<form|print_request|<unsafe>|Studio\.|UI\.patient/',$bytes);
            if ($alias==='download-pdf') {
                $live->assertRedirectTo('/file/download/'.$file['id']);
            } else {
                $live->assertStatus(200);
                self::assertSame($bytes,str_replace('<script>window.print()</script>','',$live->response()->getBody()));
            }
            $download = $this->withSession(session()->get())->get('/file/download/'.$file['id']);
            $download->assertStatus(200);
            ob_start();
            $download->response()->sendBody();
            self::assertSame($bytes, ob_get_clean());
            $this->submit($url,$key)->assertStatus($alias==='download-pdf'?302:200);
            self::assertSame($files,$this->files());
        }
        self::assertSame(4,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
        $this->db->table('role_permissions')->where('role_id',$this->role)->delete();
        foreach (['export','print','pdf','download-pdf'] as $alias) {
            $this->withSession(session()->get())->get("$base/$alias$query")->assertRedirect();
            $this->withSession(session()->get())->call('HEAD',"$base/$alias$query")->assertRedirect();
            $this->submit("$base/$alias$query",$key)->assertRedirect();
        }
        self::assertCount(4,$this->files());
    }

    public function testAllNativeShapesMatchMeasuredInteractiveGeometry(): void
    {
        $rows = [];
        foreach (range(1,32) as $number) {
            $rows[] = ['tooth_number'=>$number,'condition_type'=>'cavity'];
        }
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML(\App\Services\ChartEvidence::preview($rows),LIBXML_NONET));
        $xpath = new \DOMXPath($document);
        $shapes = [];
        foreach (range(1,32) as $number) {
            $nodes = $xpath->query("//*[@id='tooth-$number']/*[@class='tooth-overlay']");
            self::assertSame(1,$nodes->length);
            $node = $nodes->item(0);
            $shapes[] = $number.':'.$node->getAttribute('d').':'.$node->getAttribute('transform');
            self::assertSame((int)(intdiv($number-1,8)+1)*10+($number-1)%8+1,\App\Services\ChartEvidence::secondary($number));
        }
        // Same digest measured on the original EN and AR native getBBox-selected overlay paths.
        self::assertSame('dac2da133c055a087803ef801a7df5239a7da38efd62d1336abebde29d055490',
            hash('sha256',implode('|',$shapes)));
    }

    public function testVisitResetRestoresInheritanceAndRejectsForeignVisit(): void
    {
        $permission = $this->db->table('permissions')->where(['module'=>'patients','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->tooth(6,'cavity');
        $fields = ['patient_id'=>(string)$this->patient,'examination_id'=>(string)$this->id,
            'tooth_number'=>'6','condition_type'=>'healthy','treatment_status'=>'','treatment_notes'=>'0'];
        $this->submit('/odontogram/update-tooth','',$fields)->assertJSONFragment(['success'=>true]);
        $row = $this->db->table('odontograms')->where('examination_id',$this->id)->get()->getRowArray();
        self::assertSame('healthy',$row['condition_type']);
        self::assertNull($row['treatment_status']);
        self::assertNull($row['treatment_date']);
        $this->submit('/odontogram/reset-tooth','',$fields)->assertJSONFragment(['success'=>true]);
        $restored = $this->get("/odontogram/$this->patient/data?examination_id=$this->id");
        $rows = json_decode($restored->response()->getBody(),true)['odontogram'];
        self::assertSame('cavity',$rows[0]['condition_type']);
        self::assertTrue($rows[0]['inherited_from_baseline']);
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->prefix.'B',
            'first_name'=>'Foreign','last_name'=>'Patient','gender'=>'other','status'=>'active']);
        $other = $this->db->insertID();
        $this->db->table('odontograms')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$other,
            'examination_id'=>$this->id,'tooth_number'=>6,'tooth_position'=>'upper_right',
            'condition_type'=>'implant','condition_description'=>'Foreign marker']);
        foreach (['data','print','export','pdf','download-pdf'] as $action) {
            $this->missing(fn() => $this->get("/odontogram/$other/$action?examination_id=$this->id"));
            $this->missing(fn() => $this->get("/odontogram/$this->patient/$action?examination_id=1.1"));
        }
        $result = $this->submit("/odontogram/$this->patient/export?examination_id=$this->id",bin2hex(random_bytes(16)));
        $result->assertStatus(200);
        self::assertStringNotContainsString('Foreign marker',$result->response()->getBody());
    }

    public function testMandatoryStorageFailureAndBestEffortPrint(): void
    {
        $dir = WRITEPATH.'uploads/clinic_'.$this->clinic;
        $private = $dir.'-'.bin2hex(random_bytes(8));
        mkdir($private,0700);
        try {
            self::assertTrue(symlink($private,$dir));
            foreach (['export','pdf','download-pdf'] as $alias) {
                $key = bin2hex(random_bytes(16));
                foreach ([1,2] as $attempt) {
                    $this->submit("/odontogram/$this->patient/$alias",$key)->assertStatus(409);
                }
            }
            $this->submit("/odontogram/$this->patient/print",bin2hex(random_bytes(16)))->assertStatus(200);
            self::assertSame([], $this->files());
            self::assertSame(['.','..'],scandir($private));
        } finally {
            if (is_link($dir)) unlink($dir);
            rmdir($private);
        }
        self::assertSame(4,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
    }

    public function testMalformedHistoryNeverPresentsPartialFindings(): void
    {
        foreach (['[{"tooth_number":true,"condition_type":"healthy"}]',
            '[{"tooth_number":1,"condition_type":"healthy"},{"tooth_number":"1","condition_type":"implant","condition_description":"Conflict"}]'] as $raw) {
            $this->db->table('patient_odontogram_snapshots')->insert([
                'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'snapshot_json'=>$raw,'source_type'=>'manual',
            ]);
            $id = $this->db->insertID();
            $page = $this->get("/patient/$this->patient/odontogram-versions/$id");
            $page->assertStatus(200);
            $body = $page->response()->getBody();
            self::assertStringNotContainsString('id="patientHistoryHealthyFindings"',$body);
            self::assertStringNotContainsString('id="patientHistoryOdontogramPreview"',$body);
            self::assertStringNotContainsString('>Conflict<',$body);
            self::assertSame($raw,$this->db->table('patient_odontogram_snapshots')->where('id',$id)->get()->getRow('snapshot_json'));
        }
    }

    public function testNewArchiveRetainsPriorBytesAndReplayChecksAuthority(): void
    {
        $url = "/odontogram/$this->patient/export";
        try {
            $this->withHeaders(['X-Requested-With'=>'XMLHttpRequest'])->post($url,['print_request'=>bin2hex(random_bytes(16))]);
            self::fail('Missing CSRF accepted');
        } catch (\CodeIgniter\Security\Exceptions\SecurityException $expected) {
            self::assertSame([], $this->files());
        }
        $this->login();
        $first = bin2hex(random_bytes(16));
        $this->submit($url,$first)->assertStatus(200);
        $file = $this->files()[0];
        $path = WRITEPATH.'uploads/'.$file['file_path'];
        $original = file_get_contents($path);
        $this->tooth(1,'healthy');
        self::assertSame($original,$this->submit($url,$first)->response()->getBody());
        $this->submit($url.'?examination_id='.$this->id,$first)->assertStatus(409);
        $this->submit($url,bin2hex(random_bytes(16)))->assertStatus(200);
        self::assertSame($original,file_get_contents($path));
        self::assertNotSame($file['file_path'],$this->files()[1]['file_path']);
        $this->submit($url,$first)->assertStatus(409);
        self::assertCount(2,$this->files());
    }

    public function testAmbiguousChartAndHistory(): void
    {
        foreach (['{}','null','[{"tooth_number":true,"condition_type":"healthy"}]',
            '[{"tooth_number":1,"condition_type":"healthy"},{"tooth_number":"1","condition_type":"cavity"}]',
            '[{"tooth_number":"01","condition_type":"healthy"}]','[{"tooth_number":32,"condition_type":"unknown"}]'] as $json) {
            self::assertNull(\App\Services\ChartEvidence::history($json));
        }
        self::assertSame([],\App\Services\ChartEvidence::history('[]'));
        $this->tooth(1,'healthy');
        $this->tooth(1,'cavity');
        foreach (['data','print','export','pdf','download-pdf'] as $alias) {
            $this->get("/odontogram/$this->patient/$alias?examination_id=$this->id")->assertStatus(409);
        }
        self::assertSame([], $this->files());
    }
}
