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

    private function submit(string $key, string $alias = 'examination')
    {
        $hash = service('security')->getHash();
        $config = config('Security');
        return $this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash])
            ->post("/$alias/$this->id/print", ['print_request'=>$key,$config->tokenName=>$hash]);
    }

    public function testMovedFinalCorrectionAndUnsignedNames(): void
    {
        $service = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $service->sign($this->clinic,$this->id,$this->actor,'Signer');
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
        self::assertStringNotContainsString('Private correction',$failure->response()->getBody());
        self::assertSame($before,$this->files());
        $this->expectExceptionMessage('Inconsistent examination evidence');
        $service->addAddendum($this->clinic,$this->id,$this->actor,'Signer','Review','New correction');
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
        $this->login();
        $service->sign($this->clinic,$this->id,$this->actor,'Signer');
        $this->db->table('odontograms')->insert([
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'tooth_number'=>5,'tooth_position'=>'upper_right',
            'condition_type'=>'cavity','condition_description'=>'Baseline finding','treatment_status'=>'pending',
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
        foreach (['Signer','Treating','Reviewer','Correction body','Baseline finding',lang('Examination.supplementary'),'Signed &lt;script&gt;', 'lang="en"'] as $text) {
            self::assertStringContainsString($text, $bytes);
        }
        self::assertDoesNotMatchRegularExpression('/LIVE DRIFT|<script|<form|csrf|print_request|Examination\./i',$bytes);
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
        $signed = $service->sign($this->clinic,$this->id,$this->actor,'Historic signer')['signature'];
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
