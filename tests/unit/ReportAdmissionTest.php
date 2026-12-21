<?php
declare(strict_types=1);
namespace Tests\Unit;

use Scripts\TestDatabasePreflight;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2).'/scripts/TestDatabasePreflight.php';

/** Requires the owned synthetic schema and scripts/safe_test_runner.php. */
final class ReportAdmissionTest extends \Tests\Support\PhaseBFixture
{

    public function testGenericRetentionAndFailedPublication(): void
    {
        require_once dirname(__DIR__).'/_support/ExportRetentionFixture.php';
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}','limits_json'=>'{"exports":10,"storage_gb":1}',
        ]);
        $storage = new \App\Services\StorageService();
        (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$this->root);
        $settings = fn() => $this->db->table('settings')->where('clinic_id',null)->orderBy('id')->get()->getResultArray();
        $before = $settings();
        $dir = $storage->exportDirectory($this->clinic,true);
        \Tests\Support\ExportRetentionFixture::keepTwo($this->db,function () use ($storage,$dir) {
            $save = fn($name) => $storage->storeExport($name,$name.'.txt','text/plain',$this->clinic,'inventory_usage',1,'usage_print');
            foreach (['one','two','three'] as $name) {
                $files[$name] = $save($name);
            }
            $rows = fn() => $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
            $prior = $rows();
            self::assertSame([true,false,false],array_map(fn($r)=>!empty($r['deleted_at']),$prior));
            $model = new class($this->db) extends \App\Models\FileAttachmentModel {
                public ?string $dir = null;
                public function insert($row=null,bool $returnID=true) {
                    if ($this->dir) {
                        $path = $this->dir.'/'.$row['file_name'];
                        unlink($path);
                        file_put_contents($path,'replacement');
                    }
                    return false;
                }
            };
            (new \ReflectionProperty($storage,'attachmentModel'))->setValue($storage,$model);
            foreach ([null,$dir] as $swap) {
                $model->dir = $swap;
                try {
                    $save('failed');
                    self::fail('Metadata refusal accepted');
                } catch (\RuntimeException $error) {
                    self::assertSame('Export metadata could not be persisted.',$error->getMessage());
                }
                self::assertSame($prior,$rows());
                self::assertCount($swap ? 4 : 3,glob($dir.'/*'));
            }
            self::assertSame('replacement',file_get_contents(glob($dir.'/*_failed.txt')[0]));
            foreach ($files as $name=>$row) {
                self::assertSame($name,file_get_contents($storage->getAbsolutePath($row)));
            }
        });
        self::assertSame($before,$settings());
        self::assertSame(5,(int)$this->db->table('plan_usage')->where('clinic_id',$this->clinic)->get()->getRow('metric_value'));
    }

    public function testUnconfirmedPublicationPreservesBytes(): void
    {
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}','limits_json'=>'{"exports":10,"storage_gb":1}',
        ]);
        $db = $this->db;
        foreach (['commit','rollback'] as $stage) {
            $storage = new \App\Services\StorageService();
            (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$this->root);
            $proxy = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
            $proxy->method('__get')->willReturnCallback(fn($name) => $db->$name);
            foreach (['transBegin','transStatus','query'] as $method) {
                $proxy->method($method)->willReturnCallback(fn(...$args) => $db->$method(...$args));
            }
            $commits = 0;
            $proxy->method('transCommit')->willReturnCallback(function () use ($db,&$commits) {
                self::assertTrue($db->transCommit());
                if (++$commits === 2) throw new \RuntimeException('Commit acknowledgement lost');
                return true;
            });
            $proxy->method('transRollback')->willReturnCallback(function () use ($db) {
                self::assertTrue($db->transRollback());
                return false;
            });
            (new \ReflectionProperty($storage,'exportDb'))->setValue($storage,$proxy);
            if ($stage === 'rollback') {
                $model = new class($db) extends \App\Models\FileAttachmentModel {
                    public function find($id=null) { return null; }
                };
                (new \ReflectionProperty($storage,'attachmentModel'))->setValue($storage,$model);
            }
            try {
                $storage->storeExport($stage,$stage.'.txt','text/plain',$this->clinic);
                self::fail('Unconfirmed write reported success');
            } catch (\RuntimeException $error) {
                self::assertSame($stage === 'commit' ? 'Commit acknowledgement lost' : 'Export rollback unconfirmed.',$error->getMessage());
            }
            self::assertSame($stage,file_get_contents(glob($storage->exportDirectory($this->clinic).'/*_'.$stage.'.txt')[0]));
            self::assertSame(1,$db->table('file_attachments')->where('clinic_id',$this->clinic)->countAllResults());
        }
    }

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
        $this->root = sys_get_temp_dir().'/report-race-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
    }

    private string $root;

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            foreach (['file_attachments','plan_audits','plan_usage'] as $table) {
                $this->db->table($table)->whereIn('clinic_id',[$this->clinic,$this->otherClinic])->delete();
            }
            foreach (glob($this->root.'/*') as $entry) {
                if (!is_dir($entry)) {
                    unlink($entry);
                    continue;
                }
                foreach (glob($entry.'/*') as $path) unlink($path);
                rmdir($entry);
            }
            rmdir($this->root);
        }
        parent::tearDown();
    }

    private function race(int $limit, int $capacity, string $left, string $right, bool $foreign = false, bool $rollback = false, bool $clinical = false, bool $mixed = false, int $uploads = 0): array
    {
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true},"attachments":{"enabled":true}}',
            'limits_json'=>json_encode(['exports'=>$limit,'storage_gb'=>$capacity < 0 ? -1 : $capacity / 1073741824]),
        ]);
        $gate = $this->root.'/'.bin2hex(random_bytes(6));
        // Never let workers share an inherited database socket.
        $this->db->close();
        $children = [];
        foreach ([$left,$right] as $index=>$content) {
            $pid = pcntl_fork();
            if ($pid < 0) break;
            if ($pid > 0) {
                $children[] = $pid;
                continue;
            }
            try {
                $clinic = $foreign && $index ? $this->otherClinic : $this->clinic;
                session()->set('active_clinic_id',$clinic);
                $storage = new \App\Services\StorageService();
                (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$this->root);
                if ($rollback && $index) {
                    $model = new class extends \App\Models\FileAttachmentModel {
                        public function find($id = null) { return null; }
                    };
                    (new \ReflectionProperty($storage,'attachmentModel'))->setValue($storage,$model);
                }
                $chunks = (function () use ($gate,$index,$content) {
                    yield $content;
                    touch($gate.$index);
                    $deadline = microtime(true)+10;
                    while (!is_file($gate.(1-$index))) {
                        if (microtime(true)>$deadline) throw new \RuntimeException('Barrier timed out');
                        usleep(1000);
                    }
                })();
                $upload = $uploads && ($index || $uploads === 2);
                if ($upload) {
                    iterator_to_array($chunks);
                    $source = $this->upload($content);
                    if ($index) {
                        $file = $storage->store($source,$clinic,'logo');
                    } else {
                        $db = db_connect();
                        $db->transBegin();
                        try {
                            $storage->lockUploadClinic($db,$clinic);
                            $file = $storage->storeInTransaction($db,$source,$clinic,'finance',1,'attachment',[]);
                            if (!$db->transCommit()) throw new \RuntimeException('Commit failed');
                        } finally {
                            if ($db->transDepth) $db->transRollback();
                        }
                    }
                } elseif ($clinical) {
                    iterator_to_array($chunks);
                    $file = $mixed && $index
                        ? $storage->storeExport($content,'usage.html','text/html',$clinic,'inventory_usage',1,'usage_print')
                        : $storage->storeExport($content,'chart.html','text/html',$clinic,'patient',$this->patient,'odontogram_export');
                } else {
                    $file = $storage->storeReport($chunks,'same.csv',$clinic,'csv',false);
                }
                // Both the chart and the record-bound usage print are stored with SHA-256.
                $result = file_get_contents($storage->getAbsolutePath($file)) === $content
                    && ($upload || $file['file_hash'] === hash($clinical ? 'sha256' : 'md5', $content))
                    && (int)$file['file_size'] === strlen($content)
                    ? 'saved' : 'corrupt';
            } catch (\Throwable $e) {
                $result = $e->getMessage();
            }
            file_put_contents($gate.$index.'.result',$result);
            exit(0);
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid,$status);
            self::assertSame(0,$status);
        }
        self::assertCount(2,$children);
        $results = [file_get_contents($gate.'0.result'),file_get_contents($gate.'1.result')];
        sort($results);
        return $results;
    }

    private function upload(string $content): object
    {
        return new class($content) {
            private string $name;
            public function __construct(private string $content) {}
            public function isValid() { return true; }
            public function getSize() { return strlen($this->content); }
            public function getMimeType() { return 'image/png'; }
            public function getClientName() { return 'synthetic.png'; }
            public function getRandomName() { return bin2hex(random_bytes(16)).'.png'; }
            public function getName() { return $this->name; }
            public function move($dir,$name) {
                $this->name = $name;
                return file_put_contents($dir.'/'.$name,$this->content) === $this->getSize();
            }
        };
    }

    public function testMultipartLogoCannotSkipValidationOrFallThroughToRemoval(): void
    {
        $this->setting('clinic_logo_path','file/download/123');
        $prior = service('superglobals')->getFilesArray();
        $path = $this->root.'/oversized.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        file_put_contents($path,str_pad($png,524289,"\0"));
        $submit = function (int $clinic, array $review = []) use ($path, $prior): \DOMXPath {
            service('superglobals')->setFilesArray(['clinic_logo'=>['name'=>'logo.png','type'=>'image/png','size'=>filesize($path),
                'tmp_name'=>$path,'error'=>UPLOAD_ERR_OK]]);
            $security = config('Security');
            $hash = service('security')->getHash();
            $response = $this->withSession()->withHeaders(['Cookie'=>$security->cookieName.'='.$hash])->post('/settings/updateClinic', $review + [
                'rendered_clinic_id' => (string) $clinic,
                $security->tokenName=>$hash,'clinic_name'=>'Synthetic','clinic_address'=>'Clinic street',
                'clinic_email'=>'clinic@example.test','clinic_phone'=>'1234567890','clinic_website'=>'',
                'clinic_tagline'=>'','clinic_logo_remove'=>'1',
            ]);
            $response->assertRedirect();
            self::assertNull(session()->getFlashdata('settings_'.session('user_id').'_'.$this->clinic.'_clinic'));
            $query = parse_url($response->getRedirectUrl(), PHP_URL_QUERY);
            self::assertMatchesRegularExpression('/^tab=clinic&retry=[a-f0-9]{32}$/D', $query);
            $response->assertRedirectTo(base_url('settings?' . $query));
            service('superglobals')->setFilesArray($prior);
            service('superglobals')->setGlobalArray('post', []);
            $page = $this->withSession()->withHeaders([])->get('/settings?' . $query);
            $page->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($page->response()->getBody(), LIBXML_NOERROR | LIBXML_NONET);
            $dom = new \DOMXPath($doc);
            self::assertSame((string) $this->clinic, $dom->evaluate('string(//form[@data-settings-form]//input[@name="rendered_clinic_id"]/@value)'));
            self::assertSame('file/download/123',(new \App\Models\SettingsModel($this->db))->getSetting('clinic_logo_path'));
            return $dom;
        };
        try {
            $alert = '//*[@data-settings-errors and @role="alert" and @tabindex="-1"]';
            $stale = $submit($this->otherClinic);
            self::assertSame(lang('UI.settingsClinicChanged'), $stale->evaluate("string($alert/p)"));
            self::assertSame(0, $stale->query('//form[@data-recovered]')->length);
            $revision = $stale->evaluate('string(//form[@data-settings-form]//input[@name="settings_revision"]/@value)');
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
            $invalid = $submit($this->clinic, ['settings_revision' => $revision]);
            self::assertSame(lang('UI.settingsClinicLogoHelp'), $invalid->evaluate('string(' . $alert . '//a[@href="#setting-clinic_logo"])'));
            $form = '//form[@data-recovered and @data-settings-form]';
            self::assertSame('Synthetic', $invalid->evaluate('string(' . $form . '//input[@name="clinic_name"]/@value)'));
            self::assertSame(1, $invalid->query($form . '//input[@id="setting-clinic_logo" and @type="file" and not(@disabled) and not(@value)]')->length);
            self::assertSame(1, $invalid->query($form . '//input[@name="clinic_logo_remove" and not(@checked)]')->length);
        } finally {
            service('superglobals')->setFilesArray($prior);
        }
    }

    public function testProfileRejectsIndependentSettingsConnection(): void
    {
        $probe = \Config\Database::connect('tests', false);
        try {
            $settings = new \App\Models\SettingsModel($probe);
            $before = $settings->getAllSettings();
            self::assertNotSame($this->db->connID, $probe->connID);
            $profile = new \App\Services\ClinicProfileSave($this->db, $settings, new \App\Services\StorageService($this->db));
            self::assertFalse($profile->save($this->clinic, ['clinic_name' => 'Outside transaction'], null, false));
            self::assertSame($before, $settings->getAllSettings());
            self::assertSame(0, $this->db->transDepth);
        } finally {
            $probe->close();
        }
    }

    public function testProfileRetiresOnlyScopedLogosAcrossReferenceFormats(): void
    {
        $db = $this->db;
        $db->table('plans')->where('id',$this->plan)->update(['limits_json'=>'{"storage_gb":1}']);
        $probe = \Config\Database::connect('tests', false);
        $storage = new \App\Services\StorageService($db);
        (new \ReflectionProperty($storage, 'basePath'))->setValue($storage, $this->root);
        $settings = new \App\Models\SettingsModel($db);
        $profile = new \App\Services\ClinicProfileSave($db, $settings, $storage);
        $files = new \App\Models\FileAttachmentModel($probe);
        $read = fn($id) => $probe->table('file_attachments')->where('id', $id)->get()->getRowArray();
        $bytes = 0;
        foreach (['', 'file/download/', 'file/inline/'] as $prefix) {
            self::assertTrue($profile->save($this->clinic, [], $this->upload('old'), false));
            $old = \App\Services\ClinicLogoReference::id($settings->getSetting('clinic_logo_path'));
            self::assertTrue($settings->setSetting('clinic_logo_path', $prefix.$old, 'string'));
            self::assertTrue($profile->save($this->clinic, [], $this->upload('new'), false));
            $new = \App\Services\ClinicLogoReference::id($settings->getSetting('clinic_logo_path'));
            self::assertNotSame($old, $new);
            self::assertNotNull($read($old)['deleted_at']);
            self::assertNull($read($new)['deleted_at']);
            self::assertTrue($settings->setSetting('clinic_logo_path', $prefix.$new, 'string'));
            self::assertTrue($profile->save($this->clinic, [], null, true));
            self::assertNotNull($read($new)['deleted_at']);
            self::assertSame('old', file_get_contents($storage->getAbsolutePath($read($old))));
            self::assertSame('new', file_get_contents($storage->getAbsolutePath($read($new))));
            $bytes += 6;
            self::assertSame($bytes, $files->getTotalSizeByClinic($this->clinic));
        }
        self::assertTrue($profile->save($this->clinic, [], $this->upload('keep'), false));
        $id = \App\Services\ClinicLogoReference::id($settings->getSetting('clinic_logo_path'));
        foreach (['0'.$id, 'file/inline/'.$id.'?x', 'file/download/'.$id.' ', str_repeat('9', 25)] as $bad) {
            self::assertNull(\App\Services\ClinicLogoReference::id($bad));
            self::assertTrue($settings->setSetting('clinic_logo_path', $bad, 'string'));
            self::assertTrue($profile->save($this->clinic, [], null, true));
            self::assertNull($read($id)['deleted_at']);
        }
        foreach (['purpose'=>'attachment','entity_type'=>'patient','clinic_id'=>$this->otherClinic] as $key=>$value) {
            $before = $read($id);
            $db->table('file_attachments')->where('id', $id)->update([$key=>$value]);
            self::assertTrue($settings->setSetting('clinic_logo_path', 'file/inline/'.$id, 'string'));
            self::assertTrue($profile->save($this->clinic, [], null, true));
            self::assertNull($read($id)['deleted_at']);
            $db->table('file_attachments')->where('id', $id)->update([$key=>$before[$key]]);
        }
    }

    public function testProfilePublicationAndLateFailure(): void
    {
        $db = $this->db;
        $db->table('plans')->where('id',$this->plan)->update(['limits_json'=>'{"storage_gb":1}']);
        $probe = \Config\Database::connect('tests',false);
        $storage = new \App\Services\StorageService($db);
        (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$this->root);
        $model = new class($db) extends \App\Models\SettingsModel {
            public string $failure = '';
            public function setSetting($key,$value,$type='string',$description=null) {
                $result = parent::setSetting($key,$value,$type,$description);
                if ($key !== 'clinic_logo_path') return $result;
                return match ($this->failure) {
                    'false' => false,
                    'throw' => throw new \CodeIgniter\Exceptions\PageNotFoundException(),
                    default => $result,
                };
            }
        };
        $profile = new \App\Services\ClinicProfileSave($db,$model,$storage);
        $fields = ['clinic_name'=>'Before','clinic_address'=>'Clinic street','clinic_email'=>'test@example.test',
            'clinic_phone'=>'1234567890','clinic_tagline'=>'','clinic_website'=>'','clinic_logo_path'=>'file/download/999'];
        self::assertTrue($profile->save($this->clinic,$fields,$this->upload('old'),true));
        $dir = $storage->exportDirectory($this->clinic);
        $files = fn() => $probe->table('file_attachments')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        $settings = fn() => $probe->table('settings')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        $before = [$files(),$settings()];
        $old = $before[0][0];
        self::assertSame('file/download/'.$old['id'],$model->getSetting('clinic_logo_path'));
        $fields['clinic_name'] = 'After';
        foreach (['throw','false'] as $model->failure) {
            self::assertFalse($profile->save($this->clinic,$fields,$this->upload('new'),false));
            self::assertFalse($profile->save($this->clinic,$fields,null,true));
            self::assertSame($before,[$files(),$settings()]);
            self::assertCount(1,glob($dir.'/*'));
            self::assertSame(hash('sha256','old'),hash_file('sha256',$storage->getAbsolutePath($old)));
        }
        $model->failure = '';
        self::assertFalse($profile->save($this->otherClinic,$fields,null,true));
        $db->table('plans')->where('id',$this->plan)->update(['limits_json'=>json_encode(['storage_gb'=>4/1073741824])]);
        try {
            $profile->save($this->clinic,$fields,$this->upload('new'),false);
            self::fail('Quota denial expected');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            self::assertSame(1,$probe->table('plan_audits')->where('clinic_id',$this->clinic)->countAllResults());
            self::assertSame($before,[$files(),$settings()]);
        }
        $db->table('plans')->where('id',$this->plan)->update(['limits_json'=>'{"storage_gb":1}']);
        self::assertTrue($profile->save($this->clinic,$fields,$this->upload('new'),true));
        self::assertNotNull($files()[0]['deleted_at']);
        self::assertTrue($profile->save($this->clinic,$fields,null,true));
        self::assertSame('',$model->getSetting('clinic_logo_path'));
        self::assertNotNull($files()[1]['deleted_at']);
        self::assertSame(6,(new \App\Models\FileAttachmentModel($probe))->getTotalSizeByClinic($this->clinic));
        self::assertCount(2,glob($dir.'/*'));

        $proxy = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $proxy->connID = $db->connID;
        $proxy->method('__get')->willReturnCallback(fn($name) => $db->$name);
        foreach (['transBegin','transStatus','query'] as $method) {
            $proxy->method($method)->willReturnCallback(fn(...$args) => $db->$method(...$args));
        }
        $proxy->method('transRollback')->willReturnCallback(function () use ($db) {
            self::assertTrue($db->transRollback());
            return false;
        });
        $proxy->method('transCommit')->willReturnCallback(function () use ($db) {
            self::assertTrue($db->transCommit());
            throw new \RuntimeException('Acknowledgement lost');
        });
        $uncertain = new \App\Services\ClinicProfileSave($proxy,$model,$storage);
        $model->failure = 'false';
        self::assertFalse($uncertain->save($this->clinic,$fields,$this->upload('rollback'),false));
        self::assertCount(2,$files());
        self::assertCount(3,glob($dir.'/*'));
        $model->failure = '';
        self::assertFalse($uncertain->save($this->clinic,$fields,$this->upload('commit'),false));
        self::assertSame('commit',file_get_contents($storage->getAbsolutePath($files()[2])));
        self::assertSame('file/download/'.$files()[2]['id'],$model->getSetting('clinic_logo_path'));
        $foreign = $files()[2];
        $db->table('file_attachments')->where('id',$foreign['id'])->update(['clinic_id'=>$this->otherClinic]);
        self::assertTrue($profile->save($this->clinic,$fields,null,true));
        self::assertSame(1,$probe->table('file_attachments')->where([
            'id'=>$foreign['id'],'clinic_id'=>$this->otherClinic,'deleted_at'=>null,
        ])->countAllResults());
        $probe->close();
    }

    public function testUploadCapacityAndOwnership(): void
    {
        if (!function_exists('pcntl_fork')) self::markTestSkipped('Requires pcntl');
        $one = ['Access Denied: Plan storage limit reached.','saved'];
        self::assertSame($one,$this->race(20,4,'aaaa','bbbb',uploads:1));
        self::assertSame($one,$this->race(20,8,'cccc','dddd',uploads:2));
        self::assertSame(['Upload metadata unavailable.','saved'],$this->race(20,16,'eeee','ffff',rollback:true,uploads:1));
        self::assertCount(3,glob($this->root.'/clinic_'.$this->clinic.'/*'));
        self::assertSame(['saved','saved'],$this->race(20,16,'gggg','hhhh',foreign:true,uploads:2));
        self::assertSame(16,(new \App\Models\FileAttachmentModel())->getTotalSizeByClinic($this->clinic));

        $storage = new \App\Services\StorageService();
        $this->db->transBegin();
        try {
            $storage->store($this->upload('test'),$this->clinic,'logo');
            self::fail('Standalone upload joined caller transaction');
        } catch (\RuntimeException $error) {
            self::assertSame('Standalone upload transaction unavailable.',$error->getMessage());
            self::assertSame(1,$this->db->transDepth);
        } finally {
            $this->db->transRollback();
        }
    }

    public function testUploadHoldsOnlyItsClinicThroughMetadataAndCallerRollback(): void
    {
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"attachments":{"enabled":true}}','limits_json'=>'{"storage_gb":1}',
        ]);
        $storage = new \App\Services\StorageService();
        (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$this->root);
        $probe = \Config\Database::connect('tests',false);
        $probe->query('SET SESSION innodb_lock_wait_timeout = 0');
        $blocked = [];
        $listener = function ($query) use ($probe, &$blocked) {
            if (!preg_match('/INSERT INTO .?file_attachments/i', (string)$query)) return;
            self::assertNotNull($probe->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE',[$this->otherClinic])->getRow());
            try {
                $probe->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE',[$this->clinic]);
            } catch (\Throwable $e) {
                $blocked[] = (int)$e->getCode();
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery',$listener);
        try {
            $logo = $storage->store($this->upload('logo'),$this->clinic,'logo');
            self::assertTrue($this->db->transBegin());
            $storage->lockUploadClinic($this->db,$this->clinic);
            $file = $storage->storeInTransaction($this->db,$this->upload('scan'),$this->clinic,'finance',1,'check_scan',[],$undo);
            self::assertSame(1,$this->db->transDepth);
            self::assertTrue($this->db->transRollback());
            $undo();
            self::assertFileDoesNotExist($storage->getAbsolutePath($file));
            self::assertSame('logo',file_get_contents($storage->getAbsolutePath($logo)));
            self::assertSame([1205,1205],$blocked);
        } finally {
            if ($this->db->transDepth) $this->db->transRollback();
            \CodeIgniter\Events\Events::removeListener('DBQuery',$listener);
            $probe->close();
        }
    }

    public function testOnlyVerifiedRetainedBytesAndExactNamesAreReused(): void
    {
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}', 'limits_json'=>'{"exports":-1,"storage_gb":-1}',
        ]);
        $storage = new \App\Services\StorageService();
        (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$this->root);
        $chunks = static function () { yield 'same'; };
        $save = fn(string $name) => $storage->storeReport($chunks(),$name,$this->clinic,'csv',false);
        $first = $save('same.csv');
        $original = $storage->getAbsolutePath($first);
        $legacy = md5('same').'_same.csv';
        rename($original, dirname($original).'/'.$legacy);
        $this->db->table('file_attachments')->where('id',$first['id'])->update([
            'file_name'=>$legacy, 'file_path'=>'clinic_'.$this->clinic.'/'.$legacy,
        ]);
        self::assertTrue($storage->delete($first['id'],$this->clinic));
        $second = $save('same.csv');
        self::assertSame($legacy,$second['file_name']);
        self::assertNotSame($first['id'],$second['id']);
        self::assertNotSame($legacy,$save('Same.csv')['file_name']);
        $path = $storage->getAbsolutePath($second);
        file_put_contents($path,'oops');
        $third = $save('same.csv');
        self::assertNotSame($legacy,$third['file_name']);
        self::assertSame('oops',file_get_contents($path));
        self::assertSame('same',file_get_contents($storage->getAbsolutePath($third)));
        self::assertSame(12,(new \App\Models\FileAttachmentModel())->getTotalSizeByClinic($this->clinic));
    }

    public function testUnreadablePriorReportDoesNotConsumeAnExtraExport(): void
    {
        $this->login();
        $permission = $this->db->table('permissions')->where(['module'=>'reports','action'=>'export'])->get()->getRow('id');
        self::assertNotEmpty($permission);
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}', 'limits_json'=>'{"exports":2,"storage_gb":-1}',
        ]);
        $storage = new \App\Services\StorageService();
        $chunks = static function () { yield 'same'; };
        $save = fn() => $storage->storeReport($chunks(),'same.csv',$this->clinic,'csv',false);
        $first = $save();
        $path = $storage->getAbsolutePath($first);
        try {
            self::assertTrue(chmod($path, 0000));
            clearstatcache(true, $path);
            if (is_readable($path)) self::markTestSkipped('Requires a worker subject to file permissions.');
            $fresh = $save();
            self::assertNotSame($first['file_path'], $fresh['file_path']);
            self::assertSame(2, (int) $this->db->table('plan_usage')->where([
                'clinic_id'=>$this->clinic,'metric_key'=>'exports',
            ])->get()->getRow('metric_value'));
            self::assertSame($first['file_path'], $this->db->table('file_attachments')->where('id',$first['id'])->get()->getRow('file_path'));
            self::assertTrue(chmod($path, 0600));
            self::assertSame('same', file_get_contents($path));
            $download = $this->get('/file/download/'.$fresh['id'])->response();
            self::assertInstanceOf(\CodeIgniter\HTTP\DownloadResponse::class, $download);
            ob_start();
            $download->sendBody();
            self::assertSame('same', ob_get_clean());
        } finally {
            unlink($path);
            if (isset($fresh) && $fresh['file_path'] !== $first['file_path']) {
                unlink($storage->getAbsolutePath($fresh));
            }
        }
    }

    public function testClinicalAdmissionAndPublicationLocks(): void
    {
        if (!function_exists('pcntl_fork')) self::markTestSkipped('Requires pcntl');
        $this->login();
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}', 'limits_json'=>'{"exports":10,"storage_gb":1}',
        ]);
        $storage = new \App\Services\StorageService();
        (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$this->root);
        $probe = \Config\Database::connect('tests',false);
        $probe->query('SET SESSION innodb_lock_wait_timeout = 0');
        $blocked = [];
        $listener = function ($query) use ($probe, &$blocked) {
            if (!preg_match('/INSERT INTO .?(plan_usage|file_attachments)/i', (string)$query, $match)) return;
            try {
                $probe->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE',[$this->clinic]);
            } catch (\Throwable $e) {
                $blocked[$match[1]] = (int)$e->getCode();
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery',$listener);
        try {
            $original = $storage->storeExport('orig','chart.html','text/html',$this->clinic,'patient',$this->patient,'odontogram_export');
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery',$listener);
            $probe->close();
        }
        self::assertSame(['plan_usage'=>1205,'file_attachments'=>1205], $blocked);
        $scope = ['clinic_id'=>$this->clinic,'metric_key'=>'exports'];
        $usage = fn() => (int)$this->db->table('plan_usage')->where($scope)->get()->getRow('metric_value');
        $this->db->table('plan_usage')->where($scope)->update(['metric_value'=>9]);
        self::assertSame(['Access Denied: Plan usage limit reached.','saved'], $this->race(10,-1,'aaaa','bbbb',clinical:true));
        self::assertSame(10,$usage());
        self::assertSame(8,(new \App\Models\FileAttachmentModel())->getTotalSizeByClinic($this->clinic));
        self::assertSame(['Access Denied: Plan storage limit reached.','saved'], $this->race(12,12,'cccc','dddd',clinical:true));
        self::assertSame(12,$usage());
        self::assertSame(12,(new \App\Models\FileAttachmentModel())->getTotalSizeByClinic($this->clinic));
        self::assertSame('orig',file_get_contents($storage->getAbsolutePath($original)));
        self::assertSame(1,$this->db->table('file_attachments')->where(['clinic_id'=>$this->clinic,'deleted_at'=>null])->countAllResults());
        self::assertSame(['Access Denied: Plan usage limit reached.','saved'], $this->race(13,16,'eeee','ffff',clinical:true,mixed:true));
        self::assertSame(13,$usage());
        self::assertSame(['Access Denied: Plan storage limit reached.','saved'], $this->race(15,20,'gggg','hhhh',clinical:true,mixed:true));
        self::assertSame(15,$usage());
        self::assertSame(20,(new \App\Models\FileAttachmentModel())->getTotalSizeByClinic($this->clinic));
        self::assertSame('orig',file_get_contents($storage->getAbsolutePath($original)));
    }

    public function testConcurrentAdmission(): void
    {
        if (!function_exists('pcntl_fork')) self::markTestSkipped('Requires pcntl');
        $usage = fn(int $clinic) => array_map('intval', array_column($this->db->table('plan_usage')
            ->where(['clinic_id'=>$clinic,'metric_key'=>'exports'])->get()->getResultArray(),'metric_value'));
        $files = fn() => $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->get()->getResultArray();
        $bytes = fn() => (new \App\Models\FileAttachmentModel())->getTotalSizeByClinic($this->clinic);
        $audit = fn() => $this->db->table('plan_audits')->where(['clinic_id'=>$this->clinic,'action_key'=>'quota_check'])->countAllResults();
        self::assertSame([], $usage($this->clinic));
        self::assertSame(['saved','saved'], $this->race(3,-1,'aaaa','aaaa'));
        self::assertSame([2], $usage($this->clinic));
        self::assertCount(2,array_unique(array_column($files(),'id')));
        self::assertCount(1,array_unique(array_column($files(),'file_path')));
        self::assertSame(4,$bytes());
        self::assertSame(['Access Denied: Plan usage limit reached.','saved'], $this->race(3,-1,'bbbb','cccc'));
        self::assertSame([3],$usage($this->clinic));
        self::assertSame(1,$audit());
        self::assertSame(['Access Denied: Plan storage limit reached.','saved'], $this->race(10,12,'dddd','eeee'));
        self::assertSame([5],$usage($this->clinic));
        self::assertSame(12,$bytes());
        self::assertSame(2,$audit());
        self::assertSame(['Access Denied: Plan storage limit reached.','saved'], $this->race(10,12,'aaaa','aaaa',true));
        self::assertSame([6],$usage($this->clinic));
        self::assertSame([1],$usage($this->otherClinic));
        self::assertSame(3,$audit());
        self::assertSame(['Report metadata unavailable.','saved'], $this->race(10,-1,'aaaa','ffff',false,true));
        self::assertSame([8],$usage($this->clinic));
        self::assertSame(['saved','saved'], $this->race(-1,-1,'aaaa','aaaa'));
        self::assertSame([8],$usage($this->clinic));
        self::assertSame(12,$bytes());
        self::assertCount(7,$files());
        self::assertCount(3,glob($this->root.'/clinic_'.$this->clinic.'/*'));
        self::assertCount(1,glob($this->root.'/clinic_'.$this->otherClinic.'/*'));
        foreach ($files() as $file) {
            self::assertSame($file['file_hash'], md5_file($this->root.'/'.$file['file_path']));
        }
    }
}
