<?php
declare(strict_types=1);

// CLI only. Real admission, quota, clinical predicate and archive. No framework bootstrap.
namespace CodeIgniter\Database {
    final class BaseConnection {
        public int $transDepth = 0, $usage = 4, $pending = 0;
        public bool $correctAfterCharge = false;
        public bool $locked = false, $corrected = false;
        public array $events = [];
        public function transBegin() { check(!$this->transDepth); ++$this->transDepth; return true; }
        public function transStatus() { return true; }
        public function transCommit() { if ($this->correctAfterCharge && $this->pending === 1) $this->corrected = true;
            $this->usage += $this->pending; return $this->end('commit'); }
        public function transRollback() { return $this->end('rollback'); }
        private function end($event) {
            check($this->transDepth === 1);
            $this->events[] = $event;
            $this->locked = false;
            $this->transDepth = $this->pending = 0;
            return true;
        }
        public function table($name) { check($name === 'plan_usage'); return $this; }
        public function where($filter) {
            check($filter === ['id'=>9,'clinic_id'=>17,'metric_key'=>'exports','period_start'=>date('Y-m-01'),'metric_value >'=>0]);
            return $this;
        }
        public function decrement($field, $amount) {
            check($this->locked && $field === 'metric_value' && $amount === 1 && $this->usage === 6);
            $this->events[] = 'release';
            --$this->pending;
            return true;
        }
        public function affectedRows() { return 1; }
        public function tableExists($name) { return $name === 'examination_note_addenda'; }
        public function prefixTable($name) { return $name; }
        public function escapeIdentifiers($name) { return $name; }
        public function getPlatform() { return 'MySQLi'; }
        public function escape($value) { return "'$value'"; }
        public function query($sql, $args = []) {
            if ($sql === 'SELECT id FROM clinics WHERE id = ? FOR UPDATE') {
                check($args === [17] && $this->transDepth === 1);
                $this->locked = true;
                $this->events[] = 'lock';
            } else {
                check(str_contains($sql, 'err.clinic_id=17 AND err.examination_id IN (23)')
                    && str_contains($sql, 'DENTA:entered-in-error:v1'));
                $this->events[] = $this->locked && str_contains($sql, 'FOR UPDATE') ? 'guard' : 'read';
            }
            return $this;
        }
        public function getRow($field = null) {
            return $field === 'blocked' ? $this->corrected : (object)['id'=>17];
        }
    }
}
namespace Config { class Database { public static function connect() { return db_connect(); } } }
namespace App\Libraries { class ApiRuntimeContext { public static function getUserId() { return null; } } }
namespace App\Models {
    class PatientModel {}
    class ClinicUserModel {}
    class PlanAuditModel {}
    class ClinicSubscriptionModel {
        public function withoutTenantScope() { return $this; }
        public function getCurrentSubscription($clinic) { check($clinic === 17); return ['plan_id'=>1]; }
    }
    class PlanModel {
        public function find($id) {
            return ['features_json'=>'{"exports":{"enabled":true}}','limits_json'=>'{"exports":10,"storage_gb":1}'];
        }
    }
    class PlanUsageModel {
        public function __construct(private $db) {}
        public function where($key, $value) {
            check(['clinic_id'=>17,'metric_key'=>'exports','period_start'=>date('Y-m-01'),'id'=>9][$key] === $value);
            return $this;
        }
        public function first() { return ['id'=>9,'metric_value'=>$this->db->usage]; }
        public function increment($key, $delta) {
            check($this->db->locked && $key === 'metric_value' && $delta === 1);
            $this->db->events[] = 'charge';
            $this->db->pending += $delta;
            return true;
        }
    }
    class FileAttachmentModel {
        public static array $rows = [];
        private array $scope = [];
        public function getTotalSizeByClinic($id) { check($id === 17); return 0; }
        public function insert($row) {
            check(db_connect()->locked);
            $id = count(self::$rows)+1;
            self::$rows[$id] = ['id'=>$id]+$row;
            return $id;
        }
        public function where($key, $value = null) {
            $this->scope = is_array($key) ? $key : [$key=>$value];
            return $this;
        }
        public function find($id) {
            $row = self::$rows[$id];
            check(!array_diff_assoc($this->scope, $row));
            return $row;
        }
    }
}
namespace App\Services { class RetentionService { public function enforcePolicy(...$args) {} } }
namespace {
    use App\Services\{StorageService, ClinicalHtmlArchive, ExaminationError};
    use App\Models\FileAttachmentModel;
    if (PHP_SAPI !== 'cli') exit(1);
    function check(bool $ok) { if (!$ok) throw new LogicException('Fixture mismatch at '.debug_backtrace(0,1)[0]['line']); }
    function is_cli() { return false; }
    function db_connect() { global $db; return $db; }
    function session($key = null) {
        static $session;
        $session ??= new class {
            public array $data = ['active_clinic_id'=>17,'user_id'=>8];
            public function get($key) { return $this->data[$key] ?? null; }
            public function set($key,$value) { $this->data[$key] = $value; }
        };
        return $key === null ? $session : $session->get($key);
    }
    foreach (['PlanGuard','ExaminationError','ClinicalHtmlArchive','StorageService'] as $class) {
        require dirname(__DIR__,2)."/app/Services/$class.php";
    }
    define('WRITEPATH', sys_get_temp_dir().'/clinical-race-'.bin2hex(random_bytes(8)).'/');
    check(mkdir(WRITEPATH,0700));
    $db = new CodeIgniter\Database\BaseConnection();
    $storage = new StorageService($db);
    $archive = new ClinicalHtmlArchive($storage);
    $deliver = fn($archive, $render) => $archive->deliver('key',17,8,'patient',71,'odontogram_export',
        'odontogram_export_71_visit_23.html',['examination_id'=>23],$render);
    $saved = $deliver($archive, fn()=>'synthetic');
    check($saved === ['html'=>'synthetic','id'=>1] && $db->usage === 5 && !$db->transDepth);
    echo "success usage 4 -> 5 ",implode(' ', $db->events),"\n";
    $successEvents = $db->events;
    $prior = FileAttachmentModel::$rows;
    $claims = session()->data;
    $files = glob($storage->exportDirectory(17).'/*');
    check(count($files) === 1);
    $failed = 0;
    // The independent charge and the subsequent publication each need a current check.
    if (array_count_values($successEvents)['charge'] !== 1
        || !in_array('guard',array_slice($successEvents,array_search('charge',$successEvents,true)+1),true)) {
        echo "FAIL missing publication recheck or repeated charge\n";
        ++$failed;
    }
    foreach (['replay','admission','publication'] as $case) {
        $db = new CodeIgniter\Database\BaseConnection();
        $db->usage = 5;
        $storage = new StorageService($db);
        $archive = new ClinicalHtmlArchive($storage);
        $db->corrected = false;
        check(!ExaminationError::blocked($db,17,23,false));
        $db->events = [];
        $db->correctAfterCharge = $case === 'publication';
        $db->corrected = !$db->correctAfterCharge; // Correction wins after initial clinical read.
        $before = $db->usage;
        $result = 'returned bytes';
        try {
            if ($case === 'replay') {
                $deliver($archive, fn()=>throw new LogicException('Unexpected render'));
            } else {
                $storage->storeExport('synthetic','exam_23.html','text/html',17,'examination',23,'exam_print');
            }
        } catch (RuntimeException $error) {
            $result = $error->getMessage();
        }
        $ok = $result === 'Examination no longer printable.' && $db->usage === $before
            && !$db->transDepth && !$db->pending && $prior === FileAttachmentModel::$rows
            && $claims === session()->data && $files === glob($storage->exportDirectory(17).'/*')
            && file_get_contents($files[0]) === 'synthetic'
            && ($case !== 'publication' || $db->events === ['lock','guard','charge','commit','lock','guard','release','commit'])
            && ($case !== 'admission' || ($db->events[0] ?? null) === 'lock' && ($db->events[1] ?? null) === 'guard');
        echo $ok ? 'PASS ' : 'FAIL ', "$case $result usage $before -> $db->usage ",implode(' ', $db->events),"\n";
        $failed += (int)!$ok;
    }
    unlink($files[0]);
    rmdir(dirname($files[0]));
    rmdir(WRITEPATH.'uploads');
    rmdir(WRITEPATH);
    exit((int)($failed > 0));
}
