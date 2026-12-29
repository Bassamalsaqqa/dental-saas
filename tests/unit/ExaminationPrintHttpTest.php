<?php
declare(strict_types=1);
namespace Tests\unit;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__,2).'/scripts/TestDatabasePreflight.php';

/** Real registered web routes; run only via the isolated safe_test_runner. */
final class ExaminationPrintHttpTest extends \Tests\Support\PhaseBFixture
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
            'features_json'=>'{"exports":{"enabled":true}}','limits_json'=>'{"exports":2,"storage_gb":1}',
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
            foreach (['file_attachments','odontograms','examination_note_addenda','examination_note_signatures','examinations',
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

    private function examRevision(): string
    {
        $exam = $this->db->table('examinations')->where(['clinic_id'=>$this->clinic, 'id'=>$this->id])->get()->getRowArray();
        return \App\Services\ExaminationNoteGovernanceService::revision($exam);
    }

    private function submit(string $key, string $alias = 'examination')
    {
        $hash = service('security')->getHash();
        $config = config('Security');
        return $this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash])
            ->post("/$alias/$this->id/print", ['print_request'=>$key,$config->tokenName=>$hash]);
    }

    public function testEditRetryCompletionAndSigningRequireTheRenderedExamination(): void
    {
        $permission = $this->db->table('permissions')->where(['module'=>'examinations','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->login();
        $scope = ['clinic_id'=>$this->clinic,'id'=>$this->id];
        $change = fn(array $patch) => $this->db->table('examinations')->where($scope)->update($patch);
        $path = '/examination/'.$this->id;
        $read = function (string $url): \DOMXPath {
            service('superglobals')->setGlobalArray('post', []);
            $page = $this->withSession()->withHeaders([])->get($url);
            $page->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            return new \DOMXPath($doc);
        };
        $revision = function (\DOMXPath $dom, string $action): string {
            $field = "//form[contains(@action, '/$action')]//input[@name='record_revision']";
            self::assertSame(1, $dom->query($field)->length);
            $value = $dom->evaluate("string($field/@value)");
            self::assertSame($this->examRevision(), $value);
            return $value;
        };
        $post = function (string $action, array $fields) use ($path) {
            service('validation')->reset();
            $hash = csrf_hash();
            $config = config('Security');
            return $this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash])
                ->post("$path/$action", $fields + [$config->tokenName=>$hash]);
        };
        $evidence = function () use ($scope): array {
            return [
                $this->db->table('examinations')->where($scope)->get()->getRowArray(),
                $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'examination',
                    'entity_id'=>$this->id])->whereIn('action', ['update','complete','sign_note'])->countAllResults(),
                $this->db->table('patient_odontogram_snapshots')->where('clinic_id', $this->clinic)->countAllResults(),
                $this->db->table('examination_note_signatures')->where('clinic_id', $this->clinic)->countAllResults(),
            ];
        };

        $details = 'تحديث مستقل · No checkbox needed';
        $change(['status'=>'pending', 'treating_user_id'=>$this->providers[0],
            'health_update_medical_changes'=>1, 'health_update_details'=>'Existing history']);
        $draft = $revision($read("$path/edit"), 'update');
        self::assertSame($draft, $revision($read($path), 'complete'));
        $edit = ['record_revision'=>$draft, 'patient_id'=>(string)$this->patient, 'examination_type'=>'initial',
            'examination_date'=>'2026-01-01', 'original_treating_user_id'=>(string)$this->providers[0],
            'treating_user_id'=>(string)$this->providers[1]];
        $edit += ['health_update_medical_changes'=>'0', 'health_update_details'=>$details];
        $invalid = $post('update', ['chief_complaint'=>'Short'] + $edit);
        $invalid->assertRedirect();
        $query = parse_url($invalid->getRedirectUrl(), PHP_URL_QUERY);
        self::assertStringContainsString('retry=', $query);
        $retained = $read("$path/edit?$query");
        self::assertSame($details, $retained->evaluate('string(//textarea[@name="health_update_details"])'));
        self::assertSame('Existing history', $this->db->table('examinations')->where('id',$this->id)->get()->getRow('health_update_details'));
        // The retry link is consumed on read. Obtain a separate draft for the stale-edit case.
        $stale = $post('update', ['chief_complaint'=>'Short'] + $edit);
        $query = parse_url($stale->getRedirectUrl(), PHP_URL_QUERY);
        self::assertStringContainsString('retry=', $query);
        $change(['chief_complaint'=>'Updated by another clinician']);
        $before = $evidence();
        $this->login('ar');
        $retry = $read("$path/edit?$query");
        self::assertNotSame($draft, $revision($retry, 'update'));
        self::assertSame('Updated by another clinician', $retry->evaluate('string(//textarea[@name="chief_complaint"])'));
        self::assertStringContainsString(lang('Studio.recordNeedsReview', [], 'ar'), $retry->evaluate('string(//*[@role="alert"])'));
        $post('update', ['chief_complaint'=>'Stale edit submission', 'status'=>'completed'] + $edit)
            ->assertRedirectTo(base_url("$path/edit"));
        foreach ([[], ['record_revision'=>$draft]] as $review) {
            $post('complete', $review)->assertSessionHas('error', lang('Studio.recordNeedsReview'));
        }
        self::assertSame($before, $evidence());

        if ($this->db->tableExists('clinical_versions')) {
            $versions = fn() => $this->db->table('clinical_versions')->where([
                'clinic_id'=>$this->clinic,'record_kind'=>'examination','record_id'=>$this->id,
            ])->countAllResults();
            self::assertSame(0, $versions());
        }
        $post('update', ['record_revision'=>$this->examRevision(), 'chief_complaint'=>'Revised complaint after review',
            'treating_user_id'=>(string)$this->providers[0]] + $edit)->assertRedirect();
        self::assertSame($details, $read("$path/edit")->evaluate('string(//textarea[@name="health_update_details"])'));
        if (isset($versions)) {
            self::assertSame(1, $versions(), (string)session()->getFlashdata('error'));
            $earlier = $read($path.'?versions=1');
            self::assertStringContainsString('Existing history', $earlier->evaluate('string(//*[@id="versions"])'));
            self::assertStringContainsString('Updated by another clinician', $earlier->evaluate('string(//*[@id="versions"])'));
            self::assertSame(0,$read($path)->query('//*[@id="versions"]')->length);
            $post('complete', ['record_revision'=>$this->examRevision(), 'examination_notes'=>'Reviewed at completion'])->assertRedirect();
            self::assertSame(2, $versions(), (string)session()->getFlashdata('error'));
        }
        $change(['status'=>'completed']);
        $old = $revision($read($path), 'clinical-note/sign');
        $change(['diagnosis'=>'New diagnosis after review']);
        $before = $evidence();
        foreach ([[], ['record_revision'=>$old]] as $review) {
            $failed = $post('clinical-note/sign', ['attest'=>'1'] + $review);
            $failed->assertRedirect();
            self::assertSame($path, parse_url($failed->getRedirectUrl(), PHP_URL_PATH));
            $latest = $read($path . '?' . parse_url($failed->getRedirectUrl(), PHP_URL_QUERY));
            self::assertSame(lang('Studio.recordNeedsReview', [], 'ar'), $latest->evaluate('string(//*[@id="note-feedback"])'));
            self::assertSame(0, $latest->query('//input[@name="attest" and @checked]')->length);
            self::assertSame($before, $evidence());
        }
        $reviewed = $revision($read($path), 'clinical-note/sign');
        $post('clinical-note/sign', ['attest'=>'1','record_revision'=>$reviewed])->assertSessionHas('success', lang('Examination.sign_success'));
        $signature = $this->db->table('examination_note_signatures')->where('clinic_id', $this->clinic)->get()->getRowArray();
        $snapshot = json_decode($signature['snapshot_json'], true);
        self::assertSame('New diagnosis after review', $snapshot['diagnosis']);
        self::assertSame($details, $snapshot['health_update_details']);
        self::assertSame(0, (int)$snapshot['health_update_medical_changes']);
    }

    public function testMovedFinalCorrectionAndUnsignedNames(): void
    {
        $service = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $service->sign($this->clinic,$this->id,$this->actor,'Signer', $this->examRevision());
        $service->addAddendum($this->clinic,$this->id,$this->providers[1],'Reviewer','Correction','Private correction');
        $scope = ['clinic_id'=>$this->clinic,'examination_id'=>$this->id];
        $this->db->table('examination_note_signatures')->where($scope)->update(['signed_by_name'=>'Edited signer']);
        $this->db->table('examination_note_addenda')->where($scope)->update(['added_by_name'=>'Edited author']);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $body = $this->submit(bin2hex(random_bytes(16)))->response()->getBody();
            foreach (['Edited signer','Edited author','#'.$this->actor,'#'.$this->providers[1],
                lang('Examination.signed_name'),lang('Examination.added_name')] as $text) {
                self::assertStringContainsString($text,$body);
            }
        }
        $this->db->table('examinations')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->patient,
            'examination_id'=>$this->prefix.'B','examination_date'=>'2026-01-02','examination_type'=>'initial']);
        $other = $this->db->insertID();
        $this->db->table('examination_note_addenda')->where($scope)->update(['examination_id'=>$other]);
        $before = $this->files();
        $failure = $this->submit(bin2hex(random_bytes(16)));
        $failure->assertStatus(409);
        $html = html_entity_decode($failure->response()->getBody(), ENT_QUOTES|ENT_HTML5, 'UTF-8');
        self::assertStringNotContainsString('Private correction',$html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString(lang('Examination.print_unavailable'), $html);
        self::assertStringContainsString('href="'.base_url('examination/'.$this->id).'"', $html);
        self::assertStringContainsString('dir="rtl"', $html);
        foreach (['print_request','window.print','<form','Edited signer',$this->prefix] as $private) {
            self::assertStringNotContainsString($private, $html);
        }
        self::assertStringContainsString('href="'.base_url('examination').'"', $html);
        $this->login('ar');
        $this->get('/examination/'.$this->id)->assertStatus(409);
        $this->get('/examination')->assertOK();
        self::assertSame($before,$this->files());
        $this->expectExceptionMessage('Inconsistent examination evidence');
        $service->addAddendum($this->clinic,$this->id,$this->actor,'Signer','Review','New correction');
    }

    public function testCorrectionDuringRenderingPreventsArchivePublication(): void
    {
        $service = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $signed = $service->sign($this->clinic,$this->id,$this->actor,'Signer',$this->examRevision());
        $review = \App\Services\ExaminationError::review($this->db,$this->clinic,$this->id,$signed['signature']['content_hash']);
        $archive = new \App\Services\ExaminationPrintArchive(new \App\Services\StorageService($this->db));
        try {
            $archive->deliver(bin2hex(random_bytes(16)), $this->clinic, $this->actor,
                ['id'=>$this->id,'patient_id'=>$this->patient], function () use ($service,$review) {
                    $service->markEnteredInError($this->clinic,$this->id,$this->actor,'Signer',$review['revision']);
                    return '<html>Rendered before correction</html>';
                });
            self::fail('Published an obsolete print.');
        } catch (\RuntimeException $e) {
            self::assertSame('Examination no longer printable.', $e->getMessage());
        }
        self::assertSame([], $this->files());
        self::assertSame(0, $this->db->transDepth);
    }

    public function testCorrectionBlocksPreviouslyUsablePrintKeyAndDownload(): void
    {
        $service = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $signed = $service->sign($this->clinic,$this->id,$this->actor,'Signer',$this->examRevision());
        $key = bin2hex(random_bytes(16));
        $this->submit($key)->assertStatus(200);
        $this->submit($key,'examinations')->assertStatus(200);
        $files = $this->files();
        $review = \App\Services\ExaminationError::review($this->db,$this->clinic,$this->id,$signed['signature']['content_hash']);
        $service->markEnteredInError($this->clinic,$this->id,$this->actor,'Signer',$review['revision']);
        foreach (['examination','examinations'] as $alias) {
            $result = $this->submit($key,$alias);
            $result->assertStatus(409);
            self::assertStringNotContainsString($this->prefix,$result->getBody());
            $this->submit(bin2hex(random_bytes(16)),$alias)->assertStatus(409);
        }
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            foreach (['getExaminationsData','calendar-events?start=2026-01-01&end=2026-01-02'] as $feed) {
                $response = $this->withSession(session()->get())->get('/examination/'.$feed);
                $response->assertOK();
                $payload = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
                unset($payload['csrf_token']); // CsrfJson adds this sibling to both web feeds.
                $rows = $feed === 'getExaminationsData' ? $payload['data'] : $payload;
                if ($feed !== 'getExaminationsData') {
                    foreach ($rows as $event) {
                        self::assertArrayNotHasKey('chief_complaint', $event);
                        self::assertArrayNotHasKey('note_signature_id', $event);
                    }
                }
                self::assertIsList($rows);
                self::assertSame('entered_in_error', array_column($rows, 'status', 'id')[$this->id] ?? null, $feed);
            }
        }
        $this->missing(fn() => $this->withSession(session()->get())->get('/file/download/'.$files[0]['id']));
        self::assertSame($files,$this->files());
    }

    public function testSignedArchiveAndReplay(): void
    {
        $service = new \App\Services\ExaminationNoteGovernanceService($this->db);
        try {
            $this->withHeaders(['X-Requested-With'=>'XMLHttpRequest'])->post("/examination/$this->id/print",
                ['print_request'=>bin2hex(random_bytes(16))]);
            self::fail('Missing CSRF accepted');
        } catch (\CodeIgniter\Security\Exceptions\SecurityException $expected) {
            self::assertSame([], $this->files());
        }
        $patientView = $this->db->table('permissions')->where(['module'=>'patients','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$patientView])->delete();
        $this->login();
        $service->sign($this->clinic,$this->id,$this->actor,'Signer', $this->examRevision());
        $this->db->table('odontograms')->insert([
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'tooth_number'=>5,'tooth_position'=>'upper_right',
            'condition_type'=>'cavity','condition_description'=>'Baseline finding • O / سطح تجريبي',
            'treatment_notes'=>'Follow up #5', 'treatment_status'=>'pending',
        ]);
        $service->addAddendum($this->clinic,$this->id,$this->providers[1],'Reviewer','Correction','Correction body');
        $this->db->table('examinations')->where('id',$this->id)->update([
            'chief_complaint'=>'LIVE DRIFT','diagnosis'=>'LIVE DRIFT','treating_name_snapshot'=>'LIVE DRIFT',
        ]);
        foreach (['examination','examinations'] as $alias) {
            $url = "/$alias/$this->id/print";
            $confirmation = $this->get($url);
            $confirmation->assertStatus(200);
            self::assertStringContainsString('print_request',$confirmation->response()->getBody());
            self::assertStringNotContainsString('Correction body',$confirmation->response()->getBody());
            $this->call('HEAD',$url)->assertStatus(200);
        }
        self::assertSame([], $this->files());
        $this->submit('bad')->assertStatus(400);
        $key = bin2hex(random_bytes(16));
        $live = $this->submit($key);
        $live->assertStatus(200);
        $first = $this->files()[0];
        $path = WRITEPATH.'uploads/'.$first['file_path'];
        $bytes = file_get_contents($path);
        foreach (['Signer','Treating','Reviewer','Correction body','Baseline finding • O / سطح تجريبي',
            '5 (FDI 15)', lang('Examination.chart_scope'), lang('Examination.supplementary'),'Signed &lt;script&gt;', 'lang="en"'] as $text) {
            self::assertStringContainsString($text, $bytes);
        }
        self::assertDoesNotMatchRegularExpression('/LIVE DRIFT|<script|<form|csrf|print_request|Examination\./i',$bytes);
        foreach (['Follow up #5', lang('Studio.chartTreatmentNotes'), lang('Studio.chartTreatmentStatus'),
            lang('Studio.chartRecordedDate')] as $privateChart) {
            self::assertStringNotContainsString($privateChart, $bytes);
        }
        self::assertSame('exam_print',$first['purpose']);
        self::assertSame(hash('sha256',$bytes),$first['file_hash']);
        $download = $this->withSession(session()->get())->get('/file/download/'.$first['id']);
        $download->assertStatus(200);
        ob_start();
        $download->response()->sendBody();
        self::assertSame($bytes, ob_get_clean());
        $service->addAddendum($this->clinic,$this->id,$this->actor,'Next','Review','New information');
        $this->login('ar');
        $expected = str_replace('</body>', '<script>window.print()</script></body>', $bytes);
        self::assertSame($expected, $this->submit($key,'examinations')->response()->getBody());
        file_put_contents($path,str_repeat('x',strlen($bytes)));
        $this->missing(fn() => $this->withSession(session()->get())->get('/file/download/'.$first['id']));
        $this->submit($key)->assertStatus(409);
        file_put_contents($path,$bytes);
        $next = $this->submit(bin2hex(random_bytes(16)),'examinations');
        $next->assertStatus(200);
        self::assertStringNotContainsString('Examination.', $next->response()->getBody());
        self::assertStringContainsString('dir="rtl"',$next->response()->getBody());
        self::assertStringContainsString('New information',$next->response()->getBody());
        self::assertNotSame($first['file_path'],$this->files()[1]['file_path']);
        self::assertSame($bytes,file_get_contents($path));
        $this->submit($key)->assertStatus(409);
        $this->missing(fn() => $this->withSession(session()->get())->get('/file/download/'.$first['id']));
        $blocked = bin2hex(random_bytes(16));
        $this->submit($blocked)->assertStatus(409);
        $this->submit($blocked)->assertStatus(409);
        self::assertCount(2,$this->files());
        self::assertSame(2,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
    }

    public function testHistoricSnapshotAndInvalidEvidence(): void
    {
        $service = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $signed = $service->sign($this->clinic,$this->id,$this->actor,'Historic signer', $this->examRevision())['signature'];
        $snapshot = json_decode($signed['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
        unset($snapshot['treating_user_id'],$snapshot['treating_name_snapshot'],$snapshot['source_schedule_revision']);
        self::assertCount(24,$snapshot);
        $replace = function (string $raw) use ($signed) {
            $hash = hash('sha256',implode('|',[$this->clinic,$this->id,$this->actor,$signed['signed_at'],$raw]));
            $this->db->table('examination_note_signatures')->where('id',$signed['id'])
                ->update(['snapshot_json'=>$raw,'content_hash'=>$hash]);
        };
        $this->db->table('examination_note_signatures')->where('id',$signed['id'])->update(['content_hash'=>str_repeat('0',64)]);
        $this->submit(bin2hex(random_bytes(16)))->assertStatus(409);
        foreach (['{','{}','null',json_encode(array_replace($snapshot,['patient_id'=>99999999])),
            json_encode(array_replace($snapshot,['diagnosis'=>['invalid']]))] as $raw) {
            $replace($raw);
            $this->submit(bin2hex(random_bytes(16)))->assertStatus(409);
        }
        self::assertSame([], $this->files());
        $replace(json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        $live = $this->submit(bin2hex(random_bytes(16)));
        $live->assertStatus(200);
        self::assertStringNotContainsString('Treating</bdi>', $live->response()->getBody());
        $service->addAddendum($this->clinic,$this->id,$this->actor,'Signer','Correction','Original entry');
        $this->db->table('examination_note_addenda')->where('examination_id',$this->id)->update(['body'=>'Changed entry']);
        $this->submit(bin2hex(random_bytes(16)))->assertStatus(409);
        self::assertCount(1, $this->files());
    }

    public function testAmbiguousAcknowledgementCannotRetryStorage(): void
    {
        $storage = new class extends \App\Services\StorageService {
            public function storeExport($content,$fileName,$mimeType,$clinicId,$entityType=null,$entityId=null,$purpose=null)
            {
                parent::storeExport($content,$fileName,$mimeType,$clinicId,$entityType,$entityId,$purpose);
                throw new \RuntimeException('Lost acknowledgement');
            }
        };
        $archive = new \App\Services\ExaminationPrintArchive($storage);
        $key = bin2hex(random_bytes(16));
        try {
            $archive->deliver($key,$this->clinic,$this->actor,['id'=>$this->id,'patient_id'=>$this->patient],
                static fn() => '<p>Private marker</p>');
            self::fail('Unconfirmed delivery');
        } catch (\RuntimeException $e) {
            self::assertSame('Lost acknowledgement',$e->getMessage());
        }
        self::assertStringNotContainsString('Private marker',serialize(session()->get()));
        $this->submit($key)->assertStatus(409);
        self::assertCount(1,$this->files());
        self::assertSame(1,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
    }

    public function testClinicDirectoryAliasBlocksReplayAndNewWrites(): void
    {
        $key = bin2hex(random_bytes(16));
        $this->submit($key)->assertStatus(200);
        $directory = WRITEPATH.'uploads/clinic_'.$this->clinic;
        $private = $directory.'-'.bin2hex(random_bytes(8));
        $before = scandir($directory);
        rename($directory,$private);
        try {
            self::assertTrue(symlink($private,$directory));
            $this->submit($key)->assertStatus(409);
            $failed = bin2hex(random_bytes(16));
            $this->submit($failed)->assertStatus(409);
            self::assertSame($before,scandir($private));
        } finally {
            if (is_link($directory)) unlink($directory);
            rename($private,$directory);
        }
        $this->submit($failed)->assertStatus(409);
        $this->submit($key)->assertStatus(200);
        self::assertCount(1,$this->files());
    }

    public function testIdenticalNewPrintAndBoundReplay(): void
    {
        $key = bin2hex(random_bytes(16));
        $this->submit($key)->assertStatus(200);
        $archive = new \App\Services\ExaminationPrintArchive(new \App\Services\StorageService());
        foreach ([[$this->clinic,$this->actor,$this->id+1], [$this->clinic,$this->providers[0],$this->id],
            [$this->otherClinic,$this->actor,$this->id]] as [$clinic,$actor,$id]) {
            try {
                $archive->deliver($key,$clinic,$actor,['id'=>$id,'patient_id'=>$this->patient],
                    static fn() => self::fail('Replay attempted rendering'));
                self::fail('Wrong request scope');
            } catch (\RuntimeException $e) {
                self::assertSame('Unconfirmed print request.', $e->getMessage());
            }
        }
        $this->submit(bin2hex(random_bytes(16)))->assertStatus(200);
        [$a,$b] = $this->files();
        self::assertNotSame($a['file_path'],$b['file_path']);
        self::assertSame(file_get_contents(WRITEPATH.'uploads/'.$a['file_path']),
            file_get_contents(WRITEPATH.'uploads/'.$b['file_path']));
    }

    public function testExaminationCalendarIdentifiesOnlyReviewedRangeAndSignedRecords(): void
    {
        $service = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $service->sign($this->clinic, $this->id, $this->actor, 'Signer', $this->examRevision());
        foreach (['B'=>'2026-01-01','C'=>'2026-01-02','D'=>'2026-01-01'] as $suffix => $date) {
            $this->db->table('examinations')->insert([
                'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'examination_id'=>$this->prefix.$suffix,
                'examination_date'=>$date, 'examination_type'=>'periodic', 'status'=>'completed',
                'chief_complaint'=>'Private test text',
                'deleted_at'=>$suffix === 'D' ? '2026-01-02 00:00:00' : null,
            ]);
        }
        $headers = ['Accept'=>'application/json','X-Requested-With'=>'XMLHttpRequest'];
        foreach (['en'=>'examination', 'ar'=>'examinations'] as $locale => $alias) {
            $this->login($locale);
            $feed = $this->withSession(session()->get())->withHeaders($headers)->get(
                '/'.$alias.'/calendar-events?start=2026-01-01T00:00:00%2B02:00&end=2026-01-02T00:00:00%2B02:00'
            );
            $feed->assertStatus(200);
            $data = json_decode($feed->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            unset($data['csrf_token']);
            self::assertSame([$this->prefix, $this->prefix.'B'], array_column($data,'examination_id'));
            self::assertSame([true,false],array_column($data,'signed'));
            self::assertNotEmpty($data[0]['patient_number']);
            foreach ($data as $event) {
                self::assertStringNotContainsString(' - Examination',$event['title']);
                self::assertArrayNotHasKey('chief_complaint',$event);
                self::assertArrayNotHasKey('note_signature_id',$event);
                self::assertSame('2026-01-01',$event['start']);
            }
            $return = 'examination/calendar?date=2026-01-01&view=list&record='.$this->id;
            $record = $this->withSession(session()->get())->withHeaders([])->get(
                '/'.$alias.'/'.$this->id.'?return_to='.rawurlencode($return)
            );
            $record->assertStatus(200);
            self::assertStringContainsString(base_url($return), html_entity_decode($record->response()->getBody()));
        }
        self::assertSame([], $this->files());
    }

    public function testViewOnlyPrintControls(): void
    {
        foreach (['en','ar'] as $locale) {
            foreach (['/examination', "/examinations/$this->id"] as $path) {
                $this->login($locale);
                $page = $this->get($path);
                $page->assertStatus(200);
                $body = $page->response()->getBody();
                self::assertStringContainsString('target="_blank" rel="noopener" data-clinical-print', $body);
                self::assertStringContainsString('name="print_request"', $body);
                self::assertStringContainsString('name="'.config('Security')->tokenName.'"', $body);
            }
        }
        self::assertSame([], $this->files());
    }

    public function testExpiredClinicRetainsExamAndPrintWithoutEdit(): void
    {
        if (!$this->db->fieldExists('grace_days', 'clinic_subscriptions')) {
            self::markTestSkipped('Requires subscription grace schema.');
        }
        $permission = $this->db->table('permissions')->where(['module'=>'examinations','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->login('ar');
        $path = "/examination/$this->id";
        $review = $this->examRevision();
        $term = fn($end) => $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinic)->update(['end_at'=>$end]);
        $this->withSession()->get("$path/edit")->assertOK();
        $term(gmdate('Y-m-d H:i:s', time() - 86400));
        $page = $this->withSession()->get($path);
        $page->assertOK();
        $page->assertSee(lang('UI.subscriptionReadOnly'));
        $page->assertDontSee("$path/edit");
        $page->assertSee('data-clinical-print');
        $this->missing(fn() => $this->withSession()->get("$path/edit"));
        $key = bin2hex(random_bytes(16));
        $print = $this->submit($key);
        $print->assertOK();
        $print->assertSee('ألم');
        $this->submit($key, 'examinations')->assertOK();
        self::assertCount(1, $this->files());
        $download = $this->withSession()->get('/file/download/'.$this->files()[0]['id']);
        $download->assertStatus(200);
        ob_start();
        $download->response()->sendBody();
        self::assertSame(str_replace('<script>window.print()</script>', '', $print->response()->getBody()), ob_get_clean());
        self::assertSame($review, $this->examRevision());
        $term(null);
        $this->withSession()->get("$path/edit")->assertOK();
    }

    public function testUnsignedAndReplayAuthority(): void
    {
        $key = bin2hex(random_bytes(16));
        $live = $this->submit($key);
        $live->assertStatus(200);
        self::assertStringContainsString(lang('Examination.note_unsigned'),$live->response()->getBody());
        $download = '/file/download/'.$this->files()[0]['id'];
        foreach (['patients'=>$this->patient,'examinations'=>$this->id] as $table=>$id) {
            $this->db->table($table)->where('id',$id)->update(['deleted_at'=>'2026-01-02 00:00:00']);
            $this->missing(fn() => $this->submit($key));
            $this->missing(fn() => $this->withSession(session()->get())->get($download));
            $this->db->table($table)->where('id',$id)->update(['deleted_at'=>null]);
        }
        $doctor = $this->db->table('roles')->where('slug','doctor')->get()->getRow('id');
        $this->membership($this->actor,$this->otherClinic,(int)$doctor);
        session()->set('active_clinic_id',$this->otherClinic);
        $this->missing(fn() => $this->withSession(session()->get())->get($download));
        $this->missing(fn() => $this->submit($key));
        $this->login();
        $this->db->table('role_permissions')->where('role_id',$this->role)->delete();
        $this->withSession(session()->get())->withHeaders(['Accept'=>'application/json'])->get($download)->assertStatus(403);
        $this->submit($key)->assertRedirect();
        self::assertCount(1,$this->files());
    }

    private function missing(callable $request): void
    {
        try {
            $request()->assertStatus(404);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404,$e->getCode());
        }
    }
}
