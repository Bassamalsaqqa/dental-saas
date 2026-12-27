<?php
declare(strict_types=1);

// Offline web requests with the real controllers and PlanGuard. No framework bootstrap.
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound(string $message = ''): self { return new self($message); }
    }
}
namespace CodeIgniter\HTTP { interface ResponseInterface {} }
namespace CodeIgniter\Database {
    class BaseConnection {
        public function table($name) { check($name === 'users'); return $this; }
        public function where($key, $value) { check(['id'=>8, 'active'=>1][$key] === $value); return $this; }
        public function get() { return $this; }
        public function getRowArray() { return ['id'=>8]; }
    }
}
namespace Config {
    class Database {
        public static function connect() { return new \CodeIgniter\Database\BaseConnection(); }
    }
}
namespace App\Filters {
    class SubscriptionFilter {
        public static function readOnly(int $clinic): bool { check($clinic === 17); return false; }
    }
}
namespace App\Libraries {
    class IonAuth { public function getUserId() { return 8; } }
    class ApiRuntimeContext { public static function getUserId() { return null; } }
}
namespace App\Models {
    class ClinicSubscriptionModel {
        public static function evaluateStanding($sub) {
            check($sub === null);
            return ['is_valid'=>false, 'reason'=>'missing'];
        }
        public function withoutTenantScope() { return $this; }
        public function getCurrentSubscription($clinic) {
            check($clinic === 17);
            return \Fixture::$subscribed ? ['plan_id'=>4] : null;
        }
    }
    class PlanModel {
        public function find($id) {
            check($id === 4);
            $features = \Fixture::$features;
            ++\Fixture::$planReads;
            if (\Fixture::$nextFeatures !== null) {
                \Fixture::$features = \Fixture::$nextFeatures;
            }
            return ['features_json'=>json_encode($features)];
        }
    }
    class PlanAuditModel {
        public function insert($row) { \Fixture::$audit[] = $row; }
    }
    class PlanUsageModel {}
    class PatientModel {}
    class ClinicUserModel {}
    class FileAttachmentModel {
        private int $clinic;
        public function where($key, $clinic) {
            check($key === 'clinic_id');
            $this->clinic = $clinic;
            return $this;
        }
        public function find($id) {
            $row = \Fixture::$row;
            return $row['clinic_id'] === $this->clinic && $row['id'] === $id ? $row : null;
        }
    }
}
namespace App\Services {
    class AttachmentPath {
        public static function originalForDelivery($root, $clinic, $row) {
            check($clinic === 17 && $row === \Fixture::$row);
            ++\Fixture::$reads;
            return __FILE__; // Read-only stand-in for the original.
        }
    }
}
namespace App\Controllers {
    class BaseController {
        protected $response, $request, $permissionService;
        protected function initPermissionService() {}
    }
}
namespace {
    use App\Controllers\{FileController, Finance};
    use CodeIgniter\Exceptions\PageNotFoundException;

    if (PHP_SAPI !== 'cli') { exit; }
    const WRITEPATH = '/unused/';
    function is_cli() { return Fixture::$cli; }
    function log_message(...$args) {}
    function service($name) { check($name === 'session'); return session(); }
    function session() { return new Fixture(); }
    function csrf_token() { return 'csrf'; }
    function base_url($path) { return $path; }
    function redirect() { return new Fixture(); }
    function check(bool $ok): void {
        if (!$ok) { throw new RuntimeException('Check failed at line ' . debug_backtrace(0, 1)[0]['line']); }
    }

    class Fixture implements CodeIgniter\HTTP\ResponseInterface {
        public static array $row, $features, $post, $claims;
        public static array $audit = [['prior']];
        public static bool $cli = false, $subscribed = true, $permission = true, $member = true;
        public static int $reads = 0, $planReads = 0, $claimReads = 0;
        public static array $writes = [], $stores = [];
        public static ?array $nextFeatures = null;
        public int $status = 200;
        public ?string $path = null;
        public function get($key) {
            if ($key === 'finance_exports') ++self::$claimReads;
            return ['user_id'=>8, 'active_clinic_id'=>17, 'finance_exports'=>self::$claims][$key] ?? null;
        }
        public function set($key, $claims): void {
            check($key === 'finance_exports');
            self::$writes[] = self::$claims = $claims;
        }
        // Leave the generators unopened. The real readers require a database snapshot.
        public function storeFinanceCsv(Generator $chunks, string $name, int $clinic, string $purpose): array {
            self::$stores[] = [$clinic, $purpose, pathinfo($name, PATHINFO_EXTENSION)];
            return ['id'=>91];
        }
        public function getTenantRoleId($actor, $clinic) {
            check($actor === 8 && $clinic === 17);
            return self::$member ? 2 : null;
        }
        public function maySeeTeamEarnings($actor, $action) { return $actor === 8 && $action === "export"; }
        public function hasPermission($actor, $module, $action) {
            check([$actor,$module,$action] === [8,'finance','export']);
            return self::$permission;
        }
        public function getPost() { return self::$post; }
        public function getGet() { return []; }
        public function getBody() { return http_build_query(self::$post); }
        public function getHeaderLine($name) { return 'application/x-www-form-urlencoded'; }
        public function isAJAX() { return false; }
        public function hasHeader($name) { return false; }
        public function to($path) { return $path; }
        public function noCache() { return $this; }
        public function setBody($body) { return $this; }
        public function setStatusCode($status) { $this->status = $status; return $this; }
        public function download($path, $data) { $this->path = $path; return $this; }
        public function setFileName($name) { return $this; }
        public function setContentType($type) { return $this; }
        public function setHeader($name, $value) { return $this; }
    }

    foreach (['Services/PlanGuard','Services/StorageService','Services/RecordPrintScope','Services/ClinicalHtmlArchive',
              'Services/ExaminationError','Controllers/ClinicalPrint','Controllers/Finance','Controllers/FileController'] as $source) {
        require __DIR__ . '/../../app/' . $source . '.php';
    }
    class DownloadRequest extends FileController {
        public function __construct() {
            $this->response = $this->request = $this->permissionService = new Fixture();
            $this->attachmentModel = new App\Models\FileAttachmentModel();
        }
    }
    class DeniedStorage extends App\Services\StorageService {
        public function exportDirectory(int $clinicId, bool $create = false): string {
            throw new RuntimeException('Unexpected filesystem access');
        }
    }
    class ExportRequest extends Finance {
        public function __construct(?DeniedStorage $storage = null) {
            $this->response = $this->request = $this->permissionService = new Fixture();
            $this->storageService = $storage ?? new Fixture();
            $this->planGuard = new App\Services\PlanGuard();
        }
    }
    function downloadStatus(): int {
        try {
            $response = (new DownloadRequest())->download(91);
            check($response->path === ($response->status === 200 ? __FILE__ : null));
            return $response->status;
        } catch (PageNotFoundException $e) {
            return 404;
        }
    }

    function checkPostDenied(array $features, bool $auditExport = true): void {
        Fixture::$features = $features;
        Fixture::$nextFeatures = ['exports'=>['enabled'=>true]];
        Fixture::$planReads = 0;
        $before = [Fixture::$claims, Fixture::$claimReads, Fixture::$writes, Fixture::$stores, Fixture::$reads];
        $audits = count(Fixture::$audit);
        try {
            (new ExportRequest())->export();
            throw new RuntimeException('POST admitted an invalid grant');
        } catch (PageNotFoundException $e) {
            check(Fixture::$planReads === 1);
            check($before === [Fixture::$claims, Fixture::$claimReads, Fixture::$writes, Fixture::$stores, Fixture::$reads]);
            if (!$auditExport) {
                check(count(Fixture::$audit) === $audits);
                return;
            }
            check(count(Fixture::$audit) === $audits + 1);
            $denial = end(Fixture::$audit);
            check($denial['reason_code'] === 'PLAN_FEATURE_DISABLED');
            check(json_decode($denial['meta_json'], true) === ['feature'=>'exports.enabled']);
        } finally {
            Fixture::$nextFeatures = null;
        }
    }

    foreach (['finance_export','finance_ledger_export'] as $cash => $purpose) {
        $key = str_repeat('a', 32);
        $start = '2026-01-01';
        $end = '2026-01-31';
        Fixture::$post = ['include_all_events'=>(string)$cash,'export_request'=>$key,'start_date'=>$start,'end_date'=>$end];
        $identity = hash('sha256', serialize([17,8,$purpose,$start,$end,'','','','',$key]));
        Fixture::$claims = $prior = ['other'=>73];
        $claims = $prior + [$identity=>91];
        Fixture::$writes = Fixture::$stores = [];
        Fixture::$row = $row = ['clinic_id'=>17,'id'=>91,'entity_type'=>'finance','entity_id'=>0,
            'purpose'=>$purpose,'file_name'=>'fixture.csv','original_name'=>'fixture.csv','mime_type'=>'text/csv'];
        Fixture::$features = $enabled = ['finance_reports'=>['enabled'=>true],'exports'=>['enabled'=>true]];
        $invalidPlans = [];
        foreach (['false', 'true', [true], false, 1] as $value) {
            $invalidPlans[] = [['finance_reports'=>['enabled'=>$value], 'exports'=>['enabled'=>true]], false];
            $invalidPlans[] = [['reports'=>$value, 'exports'=>['enabled'=>true]], false];
            $invalidPlans[] = [['reports'=>true, 'exports'=>['enabled'=>$value]], true];
        }
        $partialPlans = [['finance_reports'=>['enabled'=>true]], ['reports'=>true]];
        foreach ($partialPlans as $reportsOnly) checkPostDenied($reportsOnly);
        foreach ($invalidPlans as [$features, $auditExport]) checkPostDenied($features, $auditExport);
        Fixture::$permission = false;
        Fixture::$planReads = 0;
        check((new ExportRequest())->export()->status === 403);
        check(Fixture::$planReads === 0 && Fixture::$claims === $prior && !Fixture::$stores);
        Fixture::$permission = true;
        Fixture::$features = $enabled;
        check((new ExportRequest())->export() === 'file/download/91');
        check(Fixture::$planReads === 1 && Fixture::$claims === $claims);
        $expectedWrites = [$prior + [$identity=>0], $claims];
        $expectedStores = [[17, $purpose, 'csv']];
        check(Fixture::$writes === $expectedWrites && Fixture::$stores === $expectedStores);
        foreach ($partialPlans as $reportsOnly) checkPostDenied($reportsOnly);
        foreach ($invalidPlans as [$features, $auditExport]) checkPostDenied($features, $auditExport);
        Fixture::$features = ['reports'=>true,'exports'=>['enabled'=>true]];
        Fixture::$planReads = 0;
        check((new ExportRequest())->export() === 'file/download/91');
        check(Fixture::$planReads === 1 && Fixture::$claims === $claims);
        check(Fixture::$writes === $expectedWrites && Fixture::$stores === $expectedStores);
        check(downloadStatus() === 200);
        $reads = Fixture::$reads;
        foreach ($invalidPlans as [$features, $auditExport]) {
            Fixture::$features = $features;
            Fixture::$planReads = 0;
            $audits = count(Fixture::$audit);
            check(downloadStatus() === 404 && Fixture::$planReads === 1 && Fixture::$reads === $reads);
            check(count(Fixture::$audit) === $audits + (int) $auditExport);
        }
        foreach ($partialPlans as $reportsOnly) {
            Fixture::$features = $reportsOnly;
            Fixture::$nextFeatures = ['exports'=>['enabled'=>true]];
            Fixture::$planReads = 0;
            $auditCount = count(Fixture::$audit);
            check(downloadStatus() === 404);
            check(Fixture::$planReads === 1 && Fixture::$reads === $reads);
            check(count(Fixture::$audit) === $auditCount + 1);
            $denial = end(Fixture::$audit);
            check($denial['reason_code'] === 'PLAN_FEATURE_DISABLED');
            check(json_decode($denial['meta_json'], true) === ['feature'=>'exports.enabled']);
            Fixture::$nextFeatures = null;
        }
        Fixture::$features = $enabled;
        Fixture::$features['exports']['enabled'] = false;
        check(downloadStatus() === 404);
        check(end(Fixture::$audit)['reason_code'] === 'PLAN_FEATURE_DISABLED');
        try {
            (new ExportRequest())->export();
            throw new RuntimeException('Replay allowed after feature loss');
        } catch (PageNotFoundException $e) {
            check(Fixture::$claims === $claims);
        }
        Fixture::$features = ['exports'=>['enabled'=>true]];
        check(downloadStatus() === 404);
        Fixture::$features = ['reports'=>true];
        check(downloadStatus() === 404);
        Fixture::$features = $enabled;
        Fixture::$subscribed = false;
        check(downloadStatus() === 404);
        Fixture::$subscribed = true;
        Fixture::$permission = false;
        check(downloadStatus() === 403);
        Fixture::$permission = true;
        Fixture::$member = false;
        check(downloadStatus() === 403);
        Fixture::$member = true;
        Fixture::$row['clinic_id'] = 18;
        check(downloadStatus() === 404);
        Fixture::$row = $row;
        Fixture::$row['id'] = 92;
        check(downloadStatus() === 404);
        Fixture::$row = $row;
        check(Fixture::$reads === $reads);
        check(Fixture::$claims === $claims && Fixture::$audit[0] === ['prior']);
        check((new ExportRequest())->export() === 'file/download/91');
        check(Fixture::$writes === $expectedWrites && Fixture::$stores === $expectedStores);
        check(downloadStatus() === 200 && Fixture::$reads === $reads + 1);
        Fixture::$features = ['reports'=>true,'exports'=>['enabled'=>true]];
        check(downloadStatus() === 200);
        // The controller admits the request, then storage sees report access revoked.
        $storage = new DeniedStorage(Config\Database::connect());
        Fixture::$claims = $prior;
        Fixture::$features = $enabled;
        Fixture::$nextFeatures = ['exports'=>['enabled'=>true]];
        Fixture::$planReads = 0;
        try {
            (new ExportRequest($storage))->export();
            throw new RuntimeException('Storage admitted a revoked report');
        } catch (PageNotFoundException $e) {
            check(Fixture::$planReads === 2 && Fixture::$claims === $prior + [$identity=>'denied']);
        } finally {
            Fixture::$nextFeatures = null;
        }
        $chunks = (static function () { throw new RuntimeException('Unexpected generator read'); yield; })();
        foreach ($invalidPlans as [$features, $auditExport]) {
            Fixture::$features = $features;
            Fixture::$planReads = 0;
            $audits = count(Fixture::$audit);
            try {
                $storage->storeFinanceCsv($chunks, 'fixture.csv', 17, $purpose);
                throw new RuntimeException('Invalid storage entitlement');
            } catch (PageNotFoundException $e) {
                check(Fixture::$planReads === 1 && count(Fixture::$audit) === $audits + (int) $auditExport);
            }
        }
        Fixture::$cli = true;
        Fixture::$subscribed = false;
        Fixture::$planReads = 0;
        try {
            $storage->storeFinanceCsv($chunks, 'fixture.csv', 17, $purpose);
            throw new RuntimeException('Missing CLI standing check');
        } catch (PageNotFoundException $e) {
            check(Fixture::$planReads === 0 && end(Fixture::$audit)['reason_code'] === 'PLAN_SUBSCRIPTION_INACTIVE');
        } finally {
            Fixture::$cli = false;
            Fixture::$subscribed = true;
        }
        Fixture::$features = [];
        Fixture::$row['purpose'] = 'invoice_print';
        check(downloadStatus() === 200);
    }
    echo "Finance CSV creation, replay and download checks passed\n";
}
