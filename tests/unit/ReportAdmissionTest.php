<?php
declare(strict_types=1);
namespace Tests\Unit;

use Scripts\TestDatabasePreflight;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2).'/scripts/TestDatabasePreflight.php';

/** Requires the owned synthetic schema and scripts/safe_test_runner.php. */
final class ReportAdmissionTest extends \Tests\Support\PhaseBFixture
{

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

    private function race(int $limit, int $capacity, string $left, string $right, bool $foreign = false, bool $rollback = false): array
    {
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}',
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
                $file = $storage->storeReport($chunks,'same.csv',$clinic,'csv');
                $result = file_get_contents($storage->getAbsolutePath($file)) === $content
                    && $file['file_hash'] === md5($content) && (int)$file['file_size'] === strlen($content)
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

    public function testOnlyVerifiedRetainedBytesAndExactNamesAreReused(): void
    {
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}', 'limits_json'=>'{"exports":-1,"storage_gb":-1}',
        ]);
        $storage = new \App\Services\StorageService();
        (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$this->root);
        $chunks = static function () { yield 'same'; };
        $save = fn(string $name) => $storage->storeReport($chunks(),$name,$this->clinic,'csv');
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
        $save = fn() => $storage->storeReport($chunks(),'same.csv',$this->clinic,'csv');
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
