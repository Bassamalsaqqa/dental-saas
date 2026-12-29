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
            foreach (['file_attachments','treatments','patient_odontogram_snapshots','odontograms','examination_note_addenda','examination_note_signatures','examinations',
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

    private function attachment($result, array $file, string $bytes): void
    {
        $result->assertStatus(200);
        $response = $result->response();
        $response->buildHeaders();
        self::assertStringStartsWith('application/octet-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('attachment', $response->getHeaderLine('Content-Disposition'));
        self::assertStringContainsString($file['original_name'], $response->getHeaderLine('Content-Disposition'));
        ob_start();
        $response->sendBody();
        self::assertSame($bytes, ob_get_clean());
    }

    public function testReplacementRequiresVerifiedBytesBeforeRetention(): void
    {
        $url = "/odontogram/$this->patient/download-pdf";
        $usage = fn() => (int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value');
        $this->submit($url,bin2hex(random_bytes(16)))->assertStatus(200);
        $first = $this->files()[0];
        $path = WRITEPATH.'uploads/'.$first['file_path'];
        $bytes = file_get_contents($path);
        self::assertSame(hash('sha256',$bytes),$first['file_hash']);
        self::assertSame(1,$usage());
        $bad = bin2hex(random_bytes(16));
        $sentinel = tempnam(dirname($path), 'neighbor-');
        $neighbor = random_bytes(32);
        file_put_contents($sentinel, $neighbor);
        $replacement = null;
        $inserted = null;
        $fault = function ($query) use ($path, $first, &$replacement, &$changed, &$inserted) {
            if (preg_match('/INSERT INTO .?file_attachments/i', (string)$query)) {
                $inserted = (int)$this->db->insertID();
                return;
            }
            // Wait for the model to return the ID and issue its verification read.
            if (!$inserted || !preg_match('/SELECT .*FROM .?file_attachments.*\bid`?\s*=\s*\'?'.$inserted.'\b/is', (string)$query)) {
                return;
            }
            $id = $inserted;
            $inserted = null;
            $row = $this->db->table('file_attachments')->where([
                'id' => $id, 'clinic_id' => $this->clinic, 'entity_id' => $this->patient,
                'entity_type' => 'patient', 'purpose' => $first['purpose'], 'original_name' => $first['original_name'],
            ])->get()->getRowArray();
            if (!$row || $row['id'] <= $first['id'] || $row['file_name'] === $first['file_name']
                || !preg_match('~^[a-f0-9]{32}_' . preg_quote(basename($first['original_name']), '~') . '$~D', $row['file_name'])) {
                return;
            }
            $candidate = dirname($path) . '/' . $row['file_name'];
            if (is_link($candidate) || hash_file('sha256', $candidate) !== $row['file_hash']) return;
            $replacement = $candidate;
            $changed = file_put_contents($replacement, str_repeat('x', filesize($replacement)));
        };
        \CodeIgniter\Events\Events::on('DBQuery',$fault);
        try {
            $this->submit($url,$bad)->assertStatus(409);
            self::assertGreaterThan(0,$changed);
            self::assertFileDoesNotExist($replacement);
            self::assertSame($neighbor, file_get_contents($sentinel));
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery',$fault);
            if ($replacement !== null && is_file($replacement)) unlink($replacement);
            unlink($sentinel);
        }
        self::assertSame(2,$usage());
        self::assertSame([$first],$this->files());
        $this->submit($url,$bad)->assertStatus(409);
        self::assertSame(2,$usage());
        $this->attachment($this->get('/file/download/'.$first['id']),$first,$bytes);
        $this->submit($url,bin2hex(random_bytes(16)))->assertStatus(200);
        self::assertSame(3,$usage());
        [$old,$new] = $this->files();
        self::assertNotNull($old['deleted_at']);
        self::assertNull($new['deleted_at']);
        self::assertSame($bytes,file_get_contents($path));
        $this->missing(fn() => $this->get('/file/download/'.$first['id']));
    }

    public function testBufferedDownloadLegacyAndTamper(): void
    {
        $url = "/odontogram/$this->patient/download-pdf";
        $key = bin2hex(random_bytes(16));
        $live = $this->submit($url,$key);
        $file = $this->files()[0];
        $id = $file['id'];
        $path = WRITEPATH.'uploads/'.$file['file_path'];
        $bytes = file_get_contents($path);
        $get = $this->withSession(session()->get())->get("/file/download/$id");
        file_put_contents($path,str_repeat('x',strlen($bytes)));
        $this->attachment($live,$file,$bytes);
        $this->attachment($get,$file,$bytes);
        $this->missing(fn() => $this->withSession(session()->get())->get("/file/download/$id"));
        $this->submit($url,$key)->assertStatus(409);
        file_put_contents($path,$bytes);
        foreach (['odontogram_pdf','odontogram_pdf_download','odontogram_export'] as $purpose) {
            $file['original_name'] = 'odontogram_legacy.pdf';
            $this->db->table('file_attachments')->where('id',$id)->update([
                'purpose'=>$purpose,'original_name'=>$file['original_name'],'file_hash'=>md5($bytes),'mime_type'=>'application/pdf',
            ]);
            $this->attachment($this->get("/file/download/$id"),$file,$bytes);
            foreach (["inline/$id","preview/$id/thumbnail","preview/$id/preview"] as $route) {
                $this->missing(fn() => $this->get("/file/$route"));
            }
        }
        $this->db->table('file_attachments')->where('id',$id)->update([
            'entity_type'=>' Patient ', 'purpose'=>' Odontogram_Export ', 'mime_type'=>'image/png',
        ]);
        $this->attachment($this->get("/file/download/$id"),$file,$bytes);
        foreach (["inline/$id","preview/$id/thumbnail","preview/$id/preview"] as $route) {
            $this->missing(fn() => $this->get("/file/$route"));
        }
        foreach ([['file_hash'=>''],['file_hash'=>md5($bytes).'x'],['file_hash'=>md5($bytes),'file_size'=>1]] as $invalid) {
            $this->db->table('file_attachments')->where('id',$id)->update($invalid);
            $this->missing(fn() => $this->get("/file/download/$id"));
        }
    }

    private function signVisit(): array
    {
        $notes = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $exam = $this->db->table('examinations')->where(['clinic_id'=>$this->clinic,'id'=>$this->id])->get()->getRowArray();
        return $notes->sign($this->clinic,$this->id,$this->actor,'Signer',$notes::revision($exam));
    }

    private function correctSignedVisit(array $signed): void
    {
        $notes = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $review = \App\Services\ExaminationError::review($this->db,$this->clinic,$this->id,$signed['signature']['content_hash']);
        $after = $notes->markEnteredInError($this->clinic,$this->id,$this->actor,'Signer',$review['revision']);
        self::assertSame($signed['signature'],$after['signature']);
        self::assertTrue(\App\Services\ExaminationError::marked($after['addenda']));
    }

    private function assertPublicationDenied(array $file, string $bytes): void
    {
        try {
            (new \App\Services\StorageService())->storeExport($bytes, $file['original_name'], 'text/html',
                $this->clinic, $file['entity_type'], $file['entity_id'], $file['purpose']);
            self::fail('Published after correction');
        } catch (\RuntimeException $error) {
            self::assertSame('Examination no longer printable.', $error->getMessage());
        }
    }

    public function testCorrectionWinsBeforeChartAdmission(): void
    {
        $this->checkCorrectionWins(false);
    }

    public function testCorrectionWinsBeforeChartReplay(): void
    {
        $this->checkCorrectionWins(true);
    }

    private function checkCorrectionWins(bool $replay): void
    {
        $signed = $this->signVisit();
        $other = \Config\Database::connect('tests', false);
        try {
            self::assertSame([], \Scripts\TestDatabasePreflight::validateLiveConnection($other));
            self::assertTrue(\Scripts\TestDatabasePreflight::verifyOwnershipForReset($other)['allowed']);
            $identity = static fn($db) => $db->query(
                'SELECT DATABASE() db_name, @@datadir data_dir, CONNECTION_ID() cid, VERSION() version'
            )->getRowArray();
            $a = $identity($this->db);
            $b = $identity($other);
            self::assertStringContainsString('MariaDB', $b['version']);
            self::assertNotSame($a['cid'], $b['cid']);
            unset($a['cid'], $b['cid']);
            self::assertSame($a, $b);
            $other->query('SET SESSION innodb_lock_wait_timeout = 3');
            $usage = fn() => (int) $other->table('plan_usage')
                ->where(['clinic_id'=>$this->clinic, 'metric_key'=>'exports'])
                ->selectSum('metric_value')->get()->getRow('metric_value');
            $archive = new \App\Services\ClinicalHtmlArchive(new \App\Services\StorageService($this->db));
            $purpose = 'odontogram_pdf_download';
            $name = $purpose . "_{$this->patient}_visit_{$this->id}.html";
            $deliver = fn($key, $render) => $archive->deliver($key, $this->clinic, $this->actor,
                'patient', $this->patient, $purpose, $name, ['examination_id'=>$this->id], $render);
            $key = bin2hex(random_bytes(16));
            $html = '<p>Synthetic signed chart</p>';
            $before = $usage();
            $valid = $deliver($key, static fn() => $html);
            self::assertSame($html, $valid['html']);
            self::assertSame($before + 1, $usage());
            $never = static function () { self::fail('Replay rendered again'); };
            self::assertSame($valid, $deliver($key, $never));
            self::assertSame($before + 1, $usage());
            $rows = $this->files();
            self::assertCount(1, $rows);
            self::assertSame($valid['id'], (int) $rows[0]['id']);
            $path = WRITEPATH . 'uploads/' . $rows[0]['file_path'];
            self::assertSame($html, file_get_contents($path));
            $entries = scandir(dirname($path));
            self::assertIsArray($entries);

            $review = \App\Services\ExaminationError::review($other, $this->clinic, $this->id,
                $signed['signature']['content_hash']);
            $committed = false;
            $correct = function () use ($other, $review, &$committed, $html) {
                // Never wait on a clinic lock held by the paused exporter.
                self::assertSame(0, $this->db->transDepth);
                $after = (new \App\Services\ExaminationNoteGovernanceService($other))
                    ->markEnteredInError($this->clinic, $this->id, $this->actor, 'Signer', $review['revision']);
                self::assertSame(0, $other->transDepth);
                self::assertTrue(\App\Services\ExaminationError::marked($after['addenda']));
                $committed = true;
                return $html;
            };
            if ($replay) {
                $correct();
            }
            try {
                // Fresh delivery pauses inside render, after feature admission and before storage.
                $deliver($replay ? $key : bin2hex(random_bytes(16)), $replay ? $never : $correct);
                self::fail('Corrected chart returned bytes');
            } catch (\RuntimeException $denial) {
                self::assertSame('Examination no longer printable.', $denial->getMessage());
            }
            self::assertTrue($committed);
            self::assertSame(0, $this->db->transDepth);
            self::assertSame($before + 1, $usage());
            self::assertSame($rows, $this->files());
            self::assertSame($entries, scandir(dirname($path)));
            self::assertSame($html, file_get_contents($path));
        } finally {
            $other->close();
        }
    }

    public function testTerminalVisitRetainsEvidenceButCannotRepublishItsChart(): void
    {
        $this->tooth(5,'healthy',$this->id);
        $base = "/odontogram/$this->patient";
        $visit = ['examination_id'=>(string)$this->id];
        $signed = $this->signVisit();
        $key = bin2hex(random_bytes(16));
        $download = $this->submit("$base/download-pdf",$key,$visit);
        $files = $this->files();
        self::assertCount(1,$files);
        $this->assertArchivedDownload($files[0]);
        $path = WRITEPATH.'uploads/'.$files[0]['file_path'];
        $bytes = file_get_contents($path);
        self::assertNotEmpty($bytes);
        $this->attachment($download,$files[0],$bytes);
        $this->correctSignedVisit($signed);
        $this->assertPublicationDenied($files[0], $bytes);
        $detail = $this->withSession()->get("/examination/$this->id");
        $detail->assertOK();
        $detail->assertSee('Signer');
        $detail->assertSee(lang('ClinicalReview.enteredError'));
        $detail->assertDontSee("$base?examination_id=");
        $this->get("$base?examination_id=$this->id")->assertStatus(409);
        $this->get("$base/data?examination_id=$this->id")->assertStatus(409);
        foreach (['print','export','pdf','download-pdf'] as $action) {
            $url = "$base/$action";
            $this->get("$url?examination_id=$this->id")->assertStatus(409);
            $this->submit($url,bin2hex(random_bytes(16)),$visit)->assertStatus(409);
        }
        $this->submit("$base/download-pdf",$key,$visit)->assertStatus(409);
        $this->missing(fn() => $this->get('/file/download/'.$files[0]['id']));
        self::assertSame($files,$this->files());
        self::assertSame($bytes,file_get_contents($path));
        $this->get("$base/data")->assertOK();
    }

    public function testTerminalVisitInvalidatesTreatmentCommandsAndArchiveReplay(): void
    {
        foreach (['view','edit'] as $action) {
            $id = $this->db->table('permissions')->where(['module'=>'treatments','action'=>$action])->get()->getRow('id');
            self::assertTrue($this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$id,'granted'=>1]));
        }
        $this->login();
        self::assertTrue($this->db->table('treatments')->insert([
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'examination_id'=>$this->id,
            'treatment_id'=>$this->prefix,'treatment_type'=>'filling','treatment_name'=>'Historical care',
            'start_date'=>'2026-01-01','status'=>'active','created_by'=>$this->actor,
        ]));
        $id = (int)$this->db->insertID();
        $row = fn() => $this->db->table('treatments')->where(['clinic_id'=>$this->clinic,'id'=>$id])->get()->getRowArray();
        $original = $row();
        $page = $this->withSession()->get("/treatment/$id");
        $page->assertOK();
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML($page->getBody(),LIBXML_NONET | LIBXML_NOERROR));
        $revision = (new \DOMXPath($doc))->evaluate('string(//form[@id="treatment-complete-form"]/@data-revision)');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$revision);
        $signed = $this->signVisit();
        $key = bin2hex(random_bytes(16));
        $this->submit("/treatment/$id/print",$key)->assertOK();
        $files = $this->files();
        self::assertCount(1,$files);
        $this->assertArchivedDownload($files[0]);
        $path = WRITEPATH.'uploads/'.$files[0]['file_path'];
        $bytes = file_get_contents($path);
        self::assertNotEmpty($bytes);
        $this->correctSignedVisit($signed);
        $this->assertPublicationDenied($files[0], $bytes);
        $this->get("/treatment/$id")->assertSee(lang('ClinicalReview.wrongVisitTreatment'));
        $this->get("/treatment/$id/edit")->assertRedirect();
        foreach (['treatment','treatments'] as $alias) {
            $url = "/$alias/$id/print";
            $this->get($url)->assertStatus(409);
            foreach ([$key,bin2hex(random_bytes(16))] as $request) {
                $result = $this->submit($url,$request);
                $result->assertStatus(409);
                self::assertStringNotContainsString('Historical care',$result->getBody());
            }
        }
        $this->missing(fn() => $this->get('/file/download/'.$files[0]['id']));
        self::assertSame($files,$this->files());
        self::assertSame($bytes,file_get_contents($path));
        $hash = csrf_hash();
        $config = config('Security');
        $this->withSession()->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,
            'X-Requested-With'=>'XMLHttpRequest','X-Record-Revision'=>$revision])
            ->post("/treatment/$id/complete",[$config->tokenName=>$hash])->assertStatus(409);
        self::assertSame($original,$row());
    }

    public function testExpiredClinicCanStillReadAndExportVisitChart(): void
    {
        $this->tooth(5, 'healthy', $this->id);
        $this->expireClinic();
        $base = "/odontogram/$this->patient";
        $page = $this->withSession()->get("$base?examination_id=$this->id");
        $page->assertOK();
        $page->assertSee(lang('UI.subscriptionReadOnly'));
        $page->assertSee(lang('Examination.chart_view_only'));
        $visit = ['examination_id'=>(string)$this->id];
        $key = bin2hex(random_bytes(16));
        $download = $this->submit("$base/download-pdf", $key, $visit);
        $replay = $this->submit("$base/download-pdf", $key, $visit);
        self::assertCount(1, $this->files());
        $file = $this->files()[0];
        $bytes = file_get_contents(WRITEPATH.'uploads/'.$file['file_path']);
        $this->attachment($download, $file, $bytes);
        $this->attachment($replay, $file, $bytes);
        $this->assertArchivedDownload($file);
        $this->missing(fn() => $this->submit('/odontogram/update-tooth', bin2hex(random_bytes(16)), $visit));
    }

    public function testChartReplayRechecksVisitPermissionAndPlan(): void
    {
        $url = "/odontogram/$this->patient/download-pdf";
        $visit = ['examination_id'=>(string)$this->id];
        $key = bin2hex(random_bytes(16));
        $this->submit($url,$key,$visit)->assertStatus(200);
        $this->submit($url,$key)->assertStatus(409);
        $print = "/odontogram/$this->patient/print";
        $printKey = bin2hex(random_bytes(16));
        $this->submit($print,$printKey,$visit)->assertStatus(200);
        $this->submit($print,$printKey)->assertStatus(409);
        $this->db->table('plans')->where('id',$this->plan)->update(['features_json'=>'{"exports":{"enabled":false}}']);
        $this->submit($url,$key,$visit)->assertStatus(409);
        $this->submit($url,bin2hex(random_bytes(16)),$visit)->assertStatus(409);
        $this->db->table('plans')->where('id',$this->plan)->update(['features_json'=>'{"exports":{"enabled":true}}']);
        $this->db->table('role_permissions')->where('role_id',$this->role)->delete();
        $this->submit($url,$key,$visit)->assertRedirect();
        self::assertCount(2,$this->files());
        self::assertSame(2,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
    }

    public function testMembershipAndActorBoundReplay(): void
    {
        $url = "/odontogram/$this->patient/";
        $key = bin2hex(random_bytes(16));
        $this->submit($url.'download-pdf',$key)->assertStatus(200);
        $this->submit($url.'print',$key)->assertStatus(200);
        $other = $this->newUser('Second');
        $this->membership($other,$this->clinic,$this->role);
        $identity = $this->db->table('users')->where('id',$other)->get()->getRow('email');
        session()->set(['user_id'=>$other,'identity'=>$identity]);
        foreach (['print','download-pdf'] as $alias) {
            $this->submit($url.$alias,$key)->assertStatus(409);
        }
        $this->login();
        $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$this->actor])->delete();
        session()->set(['is_impersonating'=>true,'impersonated_clinic_id'=>$this->clinic]);
        // An unverified impersonation POST is rejected before the ordinary membership redirect.
        $denied = $this->submit($url.'download-pdf',$key);
        $denied->assertStatus(403);
        self::assertFalse($denied->response()->hasHeader('Content-Disposition'));
        session()->remove(['is_impersonating','impersonated_clinic_id']);
        $this->submit($url.'download-pdf',$key)->assertRedirectTo(base_url('clinic/select'));
        self::assertCount(2,$this->files());
        self::assertSame(2,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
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
                $this->attachment($live,$file,$bytes);
            } else {
                $live->assertStatus(200);
                self::assertSame($bytes,str_replace('<script>window.print()</script>','',$live->response()->getBody()));
            }
            $download = $this->withSession(session()->get())->get('/file/download/'.$file['id']);
            $download->assertStatus(200);
            ob_start();
            $download->response()->sendBody();
            self::assertSame($bytes, ob_get_clean());
            $retry = $this->submit($url,$key);
            $retry->assertStatus(200);
            if ($alias === 'download-pdf') {
                $this->attachment($retry,$file,$bytes);
            }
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

    private function chartRevisions(bool $visit): array
    {
        $url = "/odontogram/$this->patient/data" . ($visit ? "?examination_id=$this->id" : '');
        $data = json_decode($this->get($url)->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(32, $data['tooth_revisions']);
        return $data['tooth_revisions'];
    }

    public function testReviewedBatchAndExaminationWrites(): void
    {
        foreach (['patients','examinations'] as $module) {
            $permission = $this->db->table('permissions')->where(['module'=>$module,'action'=>'edit'])->get()->getRow('id');
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        }
        $empty = $this->chartRevisions(false);
        $visit = $this->chartRevisions(true);
        $fields = ['patient_id'=>(string)$this->patient, 'condition_type'=>'cavity'];
        $batch = ['tooth_number'=>['2','6'], 'tooth_count'=>'2', 'tooth_revision'=>[$empty[2],$empty[6]]] + $fields;
        $single = ['tooth_number'=>'6', 'examination_id'=>(string)$this->id] + $fields;
        $update = '/odontogram/update-tooth';
        $reset = '/odontogram/reset-tooth';
        $exam = '/examination/update-tooth-condition';
        $this->submit($update, '', ['tooth_number'=>'6'] + $fields)->assertStatus(409);
        $this->submit($update, '', $batch)->assertJSONFragment(['success'=>true]);
        $this->submit($exam, '', ['tooth_revision'=>$visit[6]] + $single)->assertStatus(409);
        $inherited = $this->chartRevisions(true);
        $recorded = $this->chartRevisions(false);
        $batch['tooth_revision'] = [$recorded[2],$recorded[6]];
        $this->submit($update, '', ['tooth_number'=>'6', 'tooth_revision'=>$recorded[6],
            'condition_type'=>'crown'] + $fields)->assertJSONFragment(['success'=>true]);
        $current = $this->chartRevisions(false);
        $this->submit($update, '', ['condition_type'=>'filling'] + $batch)->assertStatus(409);
        $this->submit($reset, '', $batch)->assertStatus(409);
        self::assertSame($current, $this->chartRevisions(false));
        $this->submit($exam, '', ['tooth_revision'=>$inherited[6]] + $single)->assertStatus(409);
        $single['tooth_revision'] = $this->chartRevisions(true)[6];
        $this->submit($exam, '', $single)->assertJSONFragment(['success'=>true]);
        $this->submit('/examinations/update-tooth-condition', '', $single)->assertStatus(409);
        $override = $this->chartRevisions(true);
        self::assertNotSame($override[6], $single['tooth_revision']);
        self::assertSame($current, $this->chartRevisions(false));

        $governance = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $row = $this->db->table('examinations')->where(['clinic_id'=>$this->clinic, 'id'=>$this->id])->get()->getRowArray();
        $governance->sign($this->clinic, $this->id, $this->actor, 'Operator', $governance::revision($row));
        $single['tooth_revision'] = $override[6];
        $this->submit($reset, '', $single)->assertStatus(409);
        $this->submit($exam, '', ['condition_type'=>'filling'] + $single)->assertJSONFragment(['success'=>false]);
        self::assertSame($override, $this->chartRevisions(true));
    }

    public function testVisitResetRestoresInheritanceAndRejectsForeignVisit(): void
    {
        $permission = $this->db->table('permissions')->where(['module'=>'patients','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->tooth(6,'cavity');
        $fields = ['patient_id'=>(string)$this->patient,'examination_id'=>(string)$this->id,
            'tooth_number'=>'6','condition_type'=>'healthy','treatment_status'=>'','treatment_notes'=>'0'];
        $fields['tooth_revision'] = $this->chartRevisions(true)[6];
        $this->submit('/odontogram/update-tooth','',$fields)->assertJSONFragment(['success'=>true]);
        $row = $this->db->table('odontograms')->where('examination_id',$this->id)->get()->getRowArray();
        self::assertSame('healthy',$row['condition_type']);
        self::assertNull($row['treatment_status']);
        self::assertNull($row['treatment_date']);
        $this->submit('/odontogram/reset-tooth','',$fields)->assertStatus(409);
        $fields['tooth_revision'] = $this->chartRevisions(true)[6];
        $this->submit('/odontogram/reset-tooth','',$fields)->assertJSONFragment(['success'=>true]);
        $this->submit('/odontogram/update-tooth','',$fields)->assertStatus(409);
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
