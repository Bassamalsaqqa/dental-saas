<?php
declare(strict_types=1);
namespace Tests\unit;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__,2).'/scripts/TestDatabasePreflight.php';

/** Real registered web routes; run only via the isolated safe_test_runner. */
final class RecordPrintHttpTest extends \Tests\Support\PhaseBFixture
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
        foreach (['treatments','inventory'] as $module) {
            $permission = $db->table('permissions')->where(['module'=>$module,'action'=>'view'])->get()->getRow('id');
            self::assertNotEmpty($permission);
            $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        }
        $db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}','limits_json'=>'{"exports":4,"storage_gb":1}',
        ]);
        $this->setting('currency','USD');
        $this->setting('time_format','24');
        $this->setting('date_format','Y-m-d');
        $db->table('treatments')->insert([
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'treatment_id'=>$this->prefix,
            'treatment_type'=>'filling','treatment_name'=>'Historical <b>','treatment_description'=>'Evidence <script>',
            'start_date'=>'2026-10-01','completion_date'=>'2026-11-02 16:42:17','end_date'=>'2026-10-31',
            'estimated_duration'=>12,'status'=>'completed','created_by'=>$this->actor,'treating_name_snapshot'=>'Treating Only',
        ]);
        $this->id = (int)$db->insertID();
        $db->table('inventory_usage')->insert([
            'clinic_id'=>$this->clinic,'treatment_id'=>$this->id,'usage_date'=>'2026-10-02','recorded_by'=>$this->actor,
            'items_used'=>'[{"item_name":"Needle <script>","quantity_used":17,"unit_cost":0},{"item_name":"Legacy","quantity":29,"total_cost":12}]',
            'total_cost'=>12,'notes'=>'Usage <b>',
        ]);
        $this->usage = (int)$db->insertID();
        $db->table('finances')->insert([
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'transaction_id'=>$this->prefix,
            'source_entity_type'=>'inventory_usage','source_entity_id'=>$this->usage,'transaction_type'=>'expense',
            'expense_category'=>'inventory_cogs','amount'=>12,'amount_original'=>12,'exchange_rate'=>1,
            'transaction_date'=>'2026-10-02','currency'=>'ILS','payment_method'=>'other','service_type'=>'other',
        ]);
        $this->login();
    }

    private int $usage;
    private int $id;

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            foreach ($this->files() as $file) {
                $path = WRITEPATH . 'uploads/clinic_' . $this->clinic . '/' . basename($file['file_name']);
                if (is_file($path)) unlink($path);
            }
            foreach (['file_attachments','finances','inventory_usage',
                'plan_audits','plan_usage'] as $table) {
                $this->db->table($table)->whereIn('clinic_id',[$this->clinic,$this->otherClinic])->delete();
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

    public function testExpiredClinicRetainsTreatmentAndUsagePrint(): void
    {
        $this->expireClinic();
        $this->login('ar');
        $page = $this->withSession()->get("/treatment/$this->id");
        $page->assertOK();
        $page->assertSee(lang('UI.subscriptionReadOnly'));
        $page->assertDontSee("/treatment/$this->id/edit");
        $usage = $this->withSession()->get("/inventory/usage-details/$this->usage");
        $usage->assertJSONFragment(['success'=>true]);
        foreach (["/treatment/$this->id/print", "/inventory/usage-print/$this->usage"] as $url) {
            $key = bin2hex(random_bytes(16));
            $this->submit($url, $key)->assertOK();
            $this->submit($url, $key)->assertOK();
        }
        self::assertCount(2, $this->files());
        foreach ($this->files() as $file) $this->assertArchivedDownload($file);
        $this->missing(fn() => $this->withSession()->get("/treatment/$this->id/edit"));
    }

    public function testPassiveAndDeliberatePrint(): void
    {
        $treatment = "/treatment/$this->id/print";
        $alias = "/treatments/$this->id/print";
        $usage = "/inventory/usage-print/$this->usage";
        foreach ([$treatment,$alias,$usage] as $url) {
            $get = $this->get($url);
            $get->assertStatus(200);
            self::assertStringContainsString('name="print_request"', $get->response()->getBody());
            self::assertStringNotContainsString('window.print()', $get->response()->getBody());
            $this->call('HEAD',$url)->assertStatus(200);
            $this->submit($url,'bad')->assertStatus(400);
            $this->submit($url,'',['print_request'=>['bad']])->assertStatus(400);
            try {
                $this->withHeaders(['X-Requested-With'=>'XMLHttpRequest'])->post($url,['print_request'=>bin2hex(random_bytes(16))]);
                self::fail('Missing CSRF accepted');
            } catch (\CodeIgniter\Security\Exceptions\SecurityException $expected) {
                $this->login();
            }
        }
        self::assertSame([], $this->files());
        self::assertSame(0,$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->countAllResults());
        foreach ([$treatment,$usage] as $index=>$url) {
            $this->login();
            $key = bin2hex(random_bytes(16));
            $live = $this->submit($url,$key);
            $live->assertStatus(200);
            self::assertStringContainsString('window.print()', $live->response()->getBody());
            $first = $this->files()[2*$index];
            self::assertSame($index ? 'usage_print' : 'treatment_print',$first['purpose']);
            self::assertSame($index ? 'inventory_usage' : 'treatment',$first['entity_type']);
            $path = WRITEPATH.'uploads/'.$first['file_path'];
            $bytes = file_get_contents($path);
            self::assertDoesNotMatchRegularExpression('~<script|<form|<a |https?://|print_request|csrf|Treatment\.|Inventory\.|Finance\.|USD|\$~i',$bytes);
            foreach ($index ? ['Needle &lt;script&gt;','>17<','>29<','0.00 ILS','12.00 ILS','>—<','Synthetic Patient',$this->prefix]
                : ['Operator Doctor','Treating Only','16:42','2026-10-31','2026-11-02','12 days','Evidence &lt;script&gt;'] as $value) {
                self::assertStringContainsString($value,$bytes);
            }
            $download = $this->withSession(session()->get())->get('/file/download/'.$first['id']);
            $download->assertStatus(200);
            ob_start();
            $download->response()->sendBody();
            self::assertSame($bytes,ob_get_clean());
            $this->withSession(session()->get())->get('/file/inline/'.$first['id'])->assertStatus(403);
            $this->submit($index ? $url : $alias,$key)->assertStatus(200);
            $this->submit($index ? $alias : $usage,$key)->assertStatus(409);
            self::assertCount(2*$index+1,$this->files());
            $this->login('ar');
            $next = $this->submit($url,bin2hex(random_bytes(16)));
            self::assertStringContainsString('dir="rtl"',$next->response()->getBody());
            self::assertDoesNotMatchRegularExpression('/Treatment\.|Inventory\.|DoctorScheduleSettings\./',$next->response()->getBody());
            self::assertNotSame($first['file_path'],$this->files()[2*$index+1]['file_path']);
            self::assertSame($bytes,file_get_contents($path));
        }
        foreach ([$usage,$treatment] as $url) {
            $key = bin2hex(random_bytes(16));
            foreach ([1,2] as $attempt) {
                self::assertStringContainsString('window.print()', $this->submit($url,$key)->response()->getBody());
            }
        }
        self::assertCount(4,$this->files());
        self::assertSame(4,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
        self::assertSame(2,$this->db->table('plan_audits')->where(['clinic_id'=>$this->clinic,'action_key'=>'quota_check'])->countAllResults());
    }

    public function testSourceEvidenceAndUnavailableContexts(): void
    {
        $url = "/inventory/usage-print/$this->usage";
        $details = "/inventory/usage-details/$this->usage";
        $detail = $this->get($details)->response()->getBody();
        self::assertStringNotContainsString('finance_entry_id',$detail);
        self::assertStringContainsString('ILS',$detail);
        $list = $this->get('/inventory/getUsageHistoryData')->response()->getBody();
        self::assertStringContainsString('12.00 ILS',$list);
        self::assertStringNotContainsString('finance/',$list);
        $this->db->table('finances')->where('clinic_id',$this->clinic)->update(['amount_original'=>13]);
        $this->db->table('inventory_usage')->where('id',$this->usage)->update(['items_used'=>'{bad']);
        $this->db->table('treatments')->where('id',$this->id)->update(['completion_date'=>null,'status'=>null]);
        $body = $this->get("/treatment/$this->id/print")->response()->getBody();
        self::assertStringNotContainsString('16:42',$body);
        self::assertStringContainsString('Unknown',$body);
        self::assertSame('2026-11-02',\App\Libraries\TreatmentTimeline::completion('2026-11-02'));
        self::assertSame('—',\App\Libraries\TreatmentTimeline::completion('0000-00-00 00:00:00'));
        self::assertSame('—',\App\Libraries\TreatmentTimeline::completion('2026-11-02 25:61:17'));
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $body = $this->get($url)->response()->getBody();
            self::assertStringContainsString(lang('Inventory.unreadableItems'),$body);
            self::assertStringContainsString('12.00 '.lang('Finance.providerCurrencyUnknown'),$body);
        }
        foreach (['patients','treatments'] as $table) {
            $id = $table === 'patients' ? $this->patient : $this->id;
            foreach (['deleted_at'=>'2026-10-03 00:00:00','clinic_id'=>$this->otherClinic] as $field=>$value) {
                $this->db->table($table)->where('id',$id)->update([$field=>$value]);
                $this->missing(fn() => $this->submit("/treatment/$this->id/print",bin2hex(random_bytes(16))));
                $body = $this->get($url)->response()->getBody();
                self::assertStringContainsString(lang('Inventory.unavailableTreatment'),$body);
                self::assertDoesNotMatchRegularExpression('/Synthetic Patient|Historical/',$body);
                $this->db->table($table)->where('id',$id)->update([$field=>$field === 'clinic_id' ? $this->clinic : null]);
            }
        }
        $this->db->table('inventory_usage')->where('id',$this->usage)->update(['treatment_id'=>null]);
        self::assertStringContainsString(lang('Inventory.unlinkedTreatment'),$this->get($url)->response()->getBody());
        $this->db->table('inventory_usage')->where('id',$this->usage)->update(['clinic_id'=>$this->otherClinic]);
        $this->submit($url,bin2hex(random_bytes(16)))->assertRedirect();
        self::assertSame([], $this->files());
    }

    public function testHiddenTreatmentNamesCannotReorderUsagePages(): void
    {
        $this->db->table('patients')->where('id',$this->patient)->update(['deleted_at'=>'2026-11-02 00:00:00']);
        $this->db->table('treatments')->insert([
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'treatment_id'=>$this->prefix.'B',
            'treatment_type'=>'filling','treatment_name'=>'Middle','start_date'=>'2026-10-01','created_by'=>$this->actor,
        ]);
        $this->db->table('inventory_usage')->insert([
            'clinic_id'=>$this->clinic,'treatment_id'=>$this->db->insertID(),'usage_date'=>'2026-10-02',
            'recorded_by'=>$this->actor,'items_used'=>'[{"item_name":"Second"}]','total_cost'=>0,
        ]);
        $second = (int) $this->db->insertID();
        foreach ([0 => $second, 1 => $this->usage] as $offset => $expected) {
            $result = $this->submit('/inventory/getUsageHistoryData', '', [
                'order' => [['column' => 1, 'dir' => 'desc']], 'start' => $offset, 'length' => 1,
            ]);
            $page = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertCount(1, $page['data']);
            self::assertStringContainsString("viewUsageDetails($expected)", $page['data'][0][6]);
        }
        foreach (['asc','desc'] as $direction) {
            $pages = [];
            foreach (['Alpha','Zulu'] as $name) {
                $this->db->table('treatments')->where('id',$this->id)->update(['treatment_name'=>$name]);
                foreach ([0,1] as $offset) {
                    $result = $this->submit('/inventory/getUsageHistoryData','',[
                        'order'=>[['column'=>3,'dir'=>$direction]],'start'=>$offset,'length'=>1,
                    ]);
                    $data = json_decode($result->getJSON(),true,512,JSON_THROW_ON_ERROR);
                    self::assertCount(1,$data['data']);
                    $pages[$name][] = $data['data'][0][3];
                }
            }
            self::assertCount(2,array_unique($pages['Alpha']));
            self::assertSame($pages['Alpha'],$pages['Zulu']);
        }
    }

    public function testConcealedSearchAndMalformedItems(): void
    {
        $this->db->table('inventory_usage')->where('id',$this->usage)->update([
            'items_used'=>'[{"item_name":"Mixed","quantity_used":[],"unit_cost":false,"total_cost":" "},{"item_name":"Zero","quantity":0,"unit_cost":"0"}]',
        ]);
        foreach ([null,'2026-11-02 00:00:00'] as $retired) {
            $this->db->table('patients')->where('id',$this->patient)->update(['deleted_at'=>$retired]);
            foreach (['Historical',$this->prefix] as $term) {
                $response = $this->submit('/inventory/getUsageHistoryData','',['search'=>['value'=>$term]]);
                $data = json_decode($response->getJSON(),true,512,JSON_THROW_ON_ERROR);
                self::assertSame($retired ? 0 : 1,(int)$data['recordsFiltered']);
                self::assertCount($retired ? 0 : 1,$data['data']);
            }
        }
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $html = $this->get("/inventory/usage-print/$this->usage")->response()->getBody();
            self::assertStringContainsString(lang('Inventory.unreadableItems'),$html);
            self::assertSame(1,substr_count($html,'>0.00 '));
            self::assertStringContainsString('>0<',$html);
        }
    }

    public function testStandaloneCurrencyAndFailedStorageReplay(): void
    {
        $this->db->table('inventory_usage')->where('id',$this->usage)->update(['treatment_id'=>null]);
        $this->db->table('finances')->where('clinic_id',$this->clinic)->update(['patient_id'=>null]);
        $this->db->table('plans')->where('id',$this->plan)->update([
            'limits_json'=>json_encode(['exports'=>4,'storage_gb'=>1/1073741824]),
        ]);
        $url = "/inventory/usage-print/$this->usage";
        $key = bin2hex(random_bytes(16));
        foreach ([1,2] as $attempt) {
            $print = $this->submit($url,$key);
            $print->assertStatus(200);
            $html = $print->response()->getBody();
            self::assertStringContainsString('window.print()', $html);
            self::assertStringContainsString('12.00 ILS', $html);
            self::assertStringContainsString(lang('Inventory.unlinkedTreatment'),$html);
            self::assertStringNotContainsString('Synthetic Patient',$html);
        }
        self::assertSame([], $this->files());
        self::assertSame(1,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
        self::assertSame(1,$this->db->table('plan_audits')->where(['clinic_id'=>$this->clinic,'action_key'=>'quota_check'])->countAllResults());
        $this->db->table('finances')->where('clinic_id',$this->clinic)->update(['deleted_at'=>'2026-10-02 00:00:00']);
        self::assertStringContainsString('12.00 '.lang('Finance.providerCurrencyUnknown'),$this->get($url)->response()->getBody());
    }

    public function testViewOnlyFormsAndRetiredPatientDownload(): void
    {
        foreach (['/treatments', "/treatment/$this->id", '/inventory/usage-history'] as $url) {
            $response = $this->get($url);
            $response->assertStatus(200);
            $body = $response->response()->getBody();
            self::assertStringContainsString('data-clinical-print',$body);
            self::assertStringContainsString('name="print_request"',$body);
        }
        $this->submit("/inventory/usage-print/$this->usage",$linkedKey = bin2hex(random_bytes(16)))->assertStatus(200);
        $this->submit("/treatment/$this->id/print",bin2hex(random_bytes(16)))->assertStatus(200);
        $this->withSession(session()->get());
        $files = $this->files();
        self::assertCount(2,$files);
        $this->db->table('patients')->where('id',$this->patient)->update(['deleted_at'=>'2026-12-01 00:00:00']);
        foreach ($files as $file) $this->missing(fn() => $this->get('/file/download/'.$file['id']));
        $this->db->table('inventory_usage')->where('id',$this->usage)->update(['treatment_id'=>null]);
        $this->submit("/inventory/usage-print/$this->usage",$linkedKey)->assertStatus(409);
        $this->submit("/inventory/usage-print/$this->usage",$standaloneKey = bin2hex(random_bytes(16)))->assertStatus(200);
        $standalone = '/file/download/'.$this->files()[2]['id'];
        $this->withSession(session()->get())->get($standalone)->assertStatus(200);
        $this->missing(fn() => $this->get('/file/download/'.$files[0]['id']));
        $this->db->table('patients')->where('id',$this->patient)->update(['deleted_at'=>null]);
        $this->db->table('inventory_usage')->where('id',$this->usage)->update(['treatment_id'=>$this->id]);
        $this->missing(fn() => $this->get($standalone));
        $this->submit("/inventory/usage-print/$this->usage",$standaloneKey)->assertStatus(409);
        $oldKey = bin2hex(random_bytes(16));
        session()->set('clinical_print_requests',["record:$oldKey"=>[$this->clinic,$this->actor,'treatment',$this->id,'treatment_print']]);
        $this->submit("/treatment/$this->id/print",$oldKey)->assertStatus(409);
        self::assertCount(3,$this->files());
    }

    public function testHistoricalAccessAndDisguisedArchives(): void
    {
        $urls = ["/inventory/usage-print/$this->usage", "/treatment/$this->id/print"];
        foreach ($urls as $i=>$url) {
            $this->submit($url,$keys[$i] = bin2hex(random_bytes(16)))->assertStatus(200);
        }
        $this->db->table('patients')->where('id',$this->patient)->update(['status'=>'inactive']);
        foreach ($urls as $i=>$url) {
            $this->withSession(session()->get())->get($url)->assertStatus(200);
            $this->get("/file/download/".$this->files()[$i]["id"])->assertStatus(200);
            $this->submit($url,$keys[$i])->assertStatus(200);
            $this->submit($url,bin2hex(random_bytes(16)))->assertStatus(200);
        }
        $files = $this->files();
        self::assertCount(4,$files);
        $files = array_slice($files,2);
        foreach ($files as $row) {
            $this->withSession(session()->get())->get('/file/download/'.$row['id'])->assertStatus(200);
        }
        $this->db->table('inventory_usage')->where('id',$this->usage)->update(['treatment_id'=>null]);
        foreach (['inventory_usage','inventory','treatment'] as $entity) {
            $row = $files[(int)($entity === 'treatment')];
            $id = $row['id'];
            $path = WRITEPATH.'uploads/'.$row['file_path'];
            $bytes = file_get_contents($path);
            $name = 'ordinary-'.$id.'.pdf';
            $renamed = dirname($path).'/'.$name;
            self::assertTrue(rename($path,$renamed));
            $update = fn($data) => $this->db->table('file_attachments')->where('id',$id)->update($data);
            $update(['entity_type'=>$entity,'original_name'=>$name,'file_name'=>$name,
                'file_path'=>dirname($row['file_path']).'/'.$name,'mime_type'=>'application/pdf']);
            foreach ([null,'other',$entity === 'treatment' ? 'usage_print' : 'treatment_print','attachment'] as $purpose) {
                $update(['purpose'=>$purpose]);
                $this->missing(fn() => $this->get("/file/download/$id"));
            }
            foreach ([$bytes, "<!doctype html><html>Legacy</html>"] as $html) {
                file_put_contents($renamed,$html);
                $update(['file_hash'=>md5($html),'file_size'=>strlen($html)]);
                foreach (["download/$id","inline/$id","preview/$id/thumbnail","preview/$id/preview"] as $route) {
                    $this->missing(fn() => $this->get('/file/'.$route));
                }
            }
            file_put_contents($renamed,"%PDF-1.4\n%%EOF\n");
            $update(['purpose'=>' ATTACHMENT ']);
            $this->get("/file/download/$id")->assertStatus(200);
            $this->get("/file/inline/$id")->assertStatus(200);
            rename($renamed,$path);
            file_put_contents($path,$bytes);
            unset($row['id']);
            $update($row);
        }
    }

    public function testOriginalLinkAndVerifiedArchive(): void
    {
        $usage = "/inventory/usage-print/$this->usage";
        $treatment = "/treatment/$this->id/print";
        $this->submit($usage,$u = bin2hex(random_bytes(16)))->assertStatus(200);
        $this->submit($treatment,$t = bin2hex(random_bytes(16)))->assertStatus(200);
        $this->withSession(session()->get());
        [$a,$b] = $this->files();
        $download = '/file/download/'.$a['id'];
        $path = WRITEPATH.'uploads/'.$a['file_path'];
        $bytes = file_get_contents($path);
        self::assertSame(hash('sha256',$bytes),$a['file_hash']);
        $this->get('/file/preview/'.$a['id'].'/thumbnail')->assertStatus(403);
        $this->db->table('file_attachments')->where('id',$a['id'])->update(['entity_type'=>'inventory','purpose'=>' USAGE_PRINT ']);
        $this->get($download)->assertStatus(200);
        foreach ([substr($bytes,0,-1).'!',str_replace('record-v1','record-v0',$bytes),substr($bytes,strpos($bytes,"\n")+1)] as $index=>$bad) {
            file_put_contents($path,$bad);
            if ($index) $this->db->table('file_attachments')->where('id',$a['id'])->update([
                'file_size'=>strlen($bad),'file_hash'=>hash('sha256',$bad),
            ]);
            $this->missing(fn() => $this->get($download));
        }
        file_put_contents($path,$bytes);
        $this->db->table('file_attachments')->where('id',$a['id'])->update([
            'file_size'=>strlen($bytes),'file_hash'=>$a['file_hash'],'entity_type'=>'inventory_usage','purpose'=>'usage_print',
        ]);
        $this->db->table('patients')->where('id',$this->patient)->update(['clinic_id'=>$this->otherClinic]);
        $this->missing(fn() => $this->get($download));
        $this->submit($usage,$u)->assertStatus(409);
        $fresh = $this->submit($usage,$redacted = bin2hex(random_bytes(16)));
        self::assertStringNotContainsString('Synthetic Patient',$fresh->response()->getBody());
        $this->submit($usage,$redacted)->assertStatus(409);
        $this->db->table('patients')->where('id',$this->patient)->update(['clinic_id'=>$this->clinic]);
        $this->db->table('treatments')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->patient,
            'treatment_id'=>$this->prefix.'B','treatment_type'=>'filling','treatment_name'=>'Second',
            'start_date'=>'2026-10-01','created_by'=>$this->actor]);
        $second = $this->db->insertID();
        $this->db->table('inventory_usage')->where('id',$this->usage)->update(['treatment_id'=>$second]);
        $this->missing(fn() => $this->get($download));
        $this->submit($usage,$u)->assertStatus(409);
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->prefix.'B',
            'first_name'=>'New','last_name'=>'Patient','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $this->db->table('treatments')->whereIn('id',[$this->id,$second])->update(['patient_id'=>$this->db->insertID()]);
        $this->missing(fn() => $this->get($download));
        $this->missing(fn() => $this->get('/file/download/'.$b['id']));
        $this->submit($usage,$u)->assertStatus(409);
        $this->submit("/treatments/$this->id/print",$t)->assertStatus(409);
        foreach ([$usage,$treatment] as $index=>$url) {
            $this->submit($url,bin2hex(random_bytes(16)))->assertStatus(200);
            $this->get('/file/download/'.$this->files()[$index+2]['id'])->assertStatus(200);
        }
        self::assertSame($bytes,file_get_contents($path));
        self::assertSame(4,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
    }

    public function testReauthorizeReplayAndDownload(): void
    {
        $keys = [];
        foreach (["/inventory/usage-print/$this->usage","/treatment/$this->id/print"] as $url) {
            $keys[$url] = bin2hex(random_bytes(16));
            $this->submit($url,$keys[$url])->assertStatus(200);
        }
        $files = $this->files();
        self::assertCount(2,$files);
        $this->db->table('role_permissions')->where('role_id',$this->role)->delete();
        foreach ($keys as $url=>$key) {
            $this->get($url)->assertRedirect();
            $this->submit($url,$key)->assertRedirect();
            $this->submit($url,bin2hex(random_bytes(16)))->assertRedirect();
        }
        foreach ($files as $file) $this->withSession(session()->get())->get('/file/download/'.$file['id'])->assertStatus(403);
        self::assertSame($files,$this->files());
    }
}
