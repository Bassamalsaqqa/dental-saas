<?php
// CLI-only in-memory substitute. Exercise the real controller and removal checks.
namespace CodeIgniter\Database { interface ConnectionInterface {} }
namespace CodeIgniter\Exceptions { class PageNotFoundException extends \RuntimeException {} }
namespace App\Controllers {
    class BaseController {
        public object $request;
        public bool $allowed = true;
        protected function hasPermission($module, $action) { return $action !== 'delete' || $this->allowed; }
        protected function reviewedRecordRevision() { return $this->request->getPost('record_revision'); }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    use App\Libraries\StudioContext;
    use App\Services\ParentRemovalReview;
    use CodeIgniter\Exceptions\PageNotFoundException;

    define('APPPATH', dirname(__DIR__, 2).'/app/');
    foreach (['Libraries/StudioContext', 'Libraries/RecordChanged', 'Libraries/RecordRevision',
        'Services/ParentRemovalReview', 'Services/FinancialParentDeletionGuard', 'Controllers/Patient'] as $file) {
        require APPPATH . $file . '.php';
    }
    function check(bool $ok): void { if (!$ok) throw new RuntimeException('File recovery assertion failed at ' . debug_backtrace()[0]['line']); }
    function session($key = null) { return $key === null ? $GLOBALS['store'] : $GLOBALS['store']->get($key); }
    function base_url($path) { return $path; }
    function lang($key) { return $key; }
    function redirect() { return $GLOBALS['store']; }
    $store = new class implements CodeIgniter\Database\ConnectionInterface {
        public array $row = ['id'=>7, 'clinic_id'=>2, 'status'=>'active', 'first_name'=>'Test'];
        public array $post = [], $events = [], $snapshot = [], $filters = [];
        public int $transDepth = 0;
        public bool $linked = false, $audit = true, $quota = true;
        public function __get($key) { if ($key === 'db') return $this; throw new Error($key); }
        public function get($key = null) { if ($key === null) return $this; return ['user_id'=>3, 'active_clinic_id'=>2, 'active_clinic_membership_id'=>4][$key] ?? null; }
        public function hasHeader() { return false; }
        public function getPost($key) { return $this->post[$key] ?? null; }
        public function to($path) { return $this; }
        public function with($type, $message) { return $message; }
        public function transStatus() { return true; }
        public function transBegin() { $this->snapshot = [$this->row, $this->events]; $this->transDepth = 1; return true; }
        public function transRollback() { [$this->row, $this->events] = $this->snapshot; $this->transDepth = 0; return true; }
        public function transCommit() { $this->transDepth = 0; return true; }
        public function escapeIdentifiers($table) { return $table; }
        public function prefixTable($table) { return $table; }
        public function tableExists() { return false; }
        public function query($sql, $params) {
            $row = match (true) {
                str_contains($sql, 'FROM clinics ') && $params === [2] => ['id'=>2],
                str_contains($sql, 'FROM patients ') && $params === [7,2] => $this->row,
                str_contains($sql, 'FROM clinic_users ') && $params === [2,3] => ['id'=>4, 'role_id'=>5],
                str_contains($sql, 'FROM appointments ') && $this->linked => ['id'=>1],
                default => null,
            };
            return new class($row) {
                public function __construct(private ?array $row) {}
                public function getRowArray() { return $this->row; }
            };
        }
        public function lockLivePatient($clinic, $patient) { check([$clinic,$patient] === [2,7]); return $this->row; }
        public function table($name) { check($name === 'activity_logs'); return $this; }
        public function select($field) { return $this; }
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public function orderBy() { return $this; }
        public function limit() { return $this; }
        public function getRowArray() {
            check($this->filters === ['clinic_id'=>2,'entity_type'=>'patient','entity_id'=>7,'action'=>'status']);
            $this->filters = [];
            return ['description'=>end($this->events)];
        }
        public function assertQuota(...$args) {
            check($args === [2,'patients_active_max',1] && $this->transDepth === 1);
            if (!$this->quota) throw new PageNotFoundException();
        }
        public function update($id, $fields) {
            check($id === 7 && $this->transDepth === 1 && array_keys($fields) === ['status']);
            check($this->filters === ['clinic_id'=>2,'deleted_at'=>null,'status'=>$this->row['status']]);
            $this->filters = [];
            $this->row = $fields + $this->row;
            return true;
        }
        public function affectedRows() { return 1; }
        public function logPatientActivity($action, $id, $description) {
            check($action === 'status' && $id === 7 && $this->transDepth === 1);
            $this->events[] = $description;
            return $this->audit;
        }
    };
    $controller = new class($store) extends App\Controllers\Patient {
        public function __construct($store) {
            $this->request = $this->patientModel = $this->planGuard = $this->activityLogger = $store;
        }
    };
    $review = new ParentRemovalReview($store);
    $send = static function () use ($controller, $store) {
        try { return $controller->update(7); }
        catch (PageNotFoundException $denied) { return 'denied'; }
        finally { check($store->transDepth === 0); }
    };
    $store->post = ['rendered_context'=>StudioContext::marker(), 'file_action'=>'archive',
        'archive_reason'=>'duplicate', 'record_revision'=>$review->patientDirectory([$store->row])[7]];
    $controller->allowed = false;
    check($send() === 'denied');
    $controller->allowed = true;
    $store->linked = true;
    check($send() === 'PatientRecovery.blocked');
    $store->linked = false;
    $store->audit = false;
    check($send() === 'UI.patientWriteUnconfirmed' && !$store->events && $store->row['status'] === 'active');
    $store->audit = true;
    check($send() === 'PatientRecovery.archived' && $store->row['status'] === 'inactive');
    check($send() === 'PatientRecovery.blocked');
    $store->post['file_action'] = 'restore';
    $store->post['record_revision'] = $review->patientDirectory([$store->row])[7];
    $store->quota = false;
    check($send() === 'denied' && $store->row['status'] === 'inactive');
    $store->quota = true;
    check($send() === 'PatientRecovery.restored' && $store->row['status'] === 'active');
    check($store->events === ['patient.archive.duplicate', 'patient.restore']);
    $store->row['status'] = 'inactive';
    check($send() === 'PatientRecovery.blocked');
    $store->post['rendered_context'] = 'different';
    check($send() === 'Studio.contextChanged');
    check($controller->uploadAttachment(7) === 'Studio.contextChanged');
    check($controller->deleteAttachment(7, 2) === 'Studio.contextChanged');
    $en = require APPPATH.'Language/en/PatientRecovery.php';
    $ar = require APPPATH.'Language/ar/PatientRecovery.php';
    check(array_keys($en) === array_keys($ar));
    foreach ($ar as $label) check((bool) preg_match('/\p{Arabic}/u', $label));
    echo "Patient file archive, review, audit, quota and recovery checks passed.\n";
}
