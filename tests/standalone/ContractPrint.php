<?php
declare(strict_types=1);

// Fresh CLI process only. Exercise real model scope callbacks against in-memory rows.
namespace CodeIgniter {
    class Controller {}
    class Model {
        public object $db;
        private array $criteria = [];
        public function where($field, $value): self {
            $this->criteria[$field] = $value;
            return $this;
        }
        public function select($fields): self { return $this; }
        public function join($table, $condition, $kind): self {
            check($table === 'users' && $condition === 'users.id = treatment_contracts.created_by' && $kind === 'left', 'author');
            return $this;
        }
        public function orderBy($field): self { check($field === 'id', 'fixed item order'); return $this; }
        public function find($id) { return $this->where('id', $id)->first(); }
        public function first() { return $this->findAll()[0] ?? null; }
        public function findAll(): array {
            foreach ($this->beforeFind as $callback) $this->$callback([]);
            $criteria = $this->criteria;
            $this->criteria = [];
            session()->reads[] = $this->table;
            return array_values(array_filter(session()->rows[$this->table], function ($row) use ($criteria) {
                foreach ($criteria as $field => $value) {
                    if ($row[str_replace($this->table . '.', '', $field)] != $value) return false;
                }
                return true;
            }));
        }
    }
}
namespace CodeIgniter\Database { class BaseConnection {} }
namespace CodeIgniter\Filters { interface FilterInterface {} }
namespace CodeIgniter\HTTP { interface RequestInterface {} }
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound($message): self { return new self($message); }
    }
}
namespace App\Libraries {
    class ApiRuntimeContext {
        public static function getUserId() { return null; }
        public static function getClinicId() { return null; }
    }
    class IonAuth {
        public function loggedIn(): bool { return true; }
        public function getUserId(): int { return 7; }
    }
}
namespace App\Models {
    class ClinicSubscriptionModel {
        public function withoutTenantScope() { return $this; }
        public function getCurrentSubscription($id) {
            check($id === 31, 'plan clinic');
            return ['plan_id'=>4];
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(1);
    define('APPPATH', __DIR__ . '/../../app/');
    define('FCPATH', __DIR__ . '/../../public/');
    function helper($name) { require_once APPPATH . 'Helpers/' . $name . '_helper.php'; }
    foreach (['Controllers/BaseController','Controllers/TreatmentContracts','Filters/PermissionFilter',
        'Services/PlanGuard','Services/ContractPresentation','Services/ChartEvidence','Services/OdontogramSvgSnapshotService','Models/TenantAwareModel',
        'Models/PatientModel','Models/TreatmentContractModel','Models/TreatmentContractItemModel',
        'Models/TreatmentContractOdontogramSnapshotModel','Models/TreatmentContractSignatureModel'] as $file) {
        require APPPATH . $file . '.php';
    }
    function check(bool $ok, string $case): void {
        if (!$ok) throw new RuntimeException($case);
    }
    function is_cli() { return false; } // PlanGuard web branch
    function log_message($level, $message) {
        if ($level === 'error') check(str_starts_with($message, 'PLAN_FEATURE_BLOCK:'), 'unexpected error');
    }
    function base_url($path) { return '/' . $path; }
    function session() { return $GLOBALS['fixture']; }
    function service($name) { return session(); }
    function redirect() { return session(); }
    function lang($key) { return session()->labels[$key] ?? $key; }
    function esc($value) { return htmlspecialchars((string)$value); }
    function formatDateTime($value) { return $value; }
    function render(array $data): string {
        extract($data);
        ob_start();
        require APPPATH . 'Views/contracts/print.php';
        return ob_get_clean();
    }

    final class Fixture implements CodeIgniter\HTTP\RequestInterface {
        public bool $allowed = true, $enabled = true, $json = false;
        public ?int $clinic = 31;
        public array $reads = [], $rows = [], $labels = [], $audit = [], $data = [];
        public function getLocale() { return $GLOBALS['locale']; }
        public function getUri() { return $this; }
        public function getPath() { return '/contracts/317/print'; }
        public function hasHeader($key) { return $this->json && $key === 'Accept'; }
        public function getHeaderLine() { return 'application/json'; }
        public function get($key) { return $key === 'active_clinic_id' ? $this->clinic : 7; }
        public function hasPermission(...$args) {
            check($args === [7,'patients','view'], 'permission');
            return $this->allowed;
        }
        public function setStatusCode($status) { check($status === 403, 'status'); return $this; }
        public function setJSON($data) { return $data['error']['code']; }
        public function to($path) { return $path === '/' ? $this : $path; }
        public function with($key, $message) { return ['/', $key]; }
        public function find($id) {
            check($id === 31, 'clinic header');
            return ['name'=>'Fixture clinic'];
        }
        public function insert($row) { $this->audit[] = $row; }
        public function table($table): object {
            check($table === 'file_attachments', 'only check archived copies');
            return new class {
                private array $filters;
                public function where(array $filters): self {
                    check($filters === ['clinic_id'=>31, 'entity_type'=>'contract', 'entity_id'=>317,
                        'purpose'=>'contract_pdf'], 'archived copy scope');
                    $this->filters = $filters;
                    return $this;
                }
                public function countAllResults(): int {
                    return count(array_filter(session()->rows['file_attachments'] ?? [],
                        fn(array $row): bool => !array_diff_assoc($this->filters, $row)));
                }
            };
        }
    }
    final class Guard extends App\Services\PlanGuard {
        public function __construct() {
            $this->db = new CodeIgniter\Database\BaseConnection();
            $this->auditModel = session();
            $this->planModel = $this;
        }
        public function find($id) {
            check($id === 4, 'plan');
            return ['features_json'=>json_encode(['contracts'=>['enabled'=>session()->enabled]])];
        }
    }
    final class PrintController extends App\Controllers\TreatmentContracts {
        public function __construct() {
            $this->contractModel = new App\Models\TreatmentContractModel();
            $this->contractModel->db = session();
            $this->patientModel = new App\Models\PatientModel();
            $this->itemModel = new App\Models\TreatmentContractItemModel();
            $this->signatureModel = new App\Models\TreatmentContractSignatureModel();
            $this->snapshotModel = new App\Models\TreatmentContractOdontogramSnapshotModel();
            $this->odontogramSvgSnapshotService = new App\Services\OdontogramSvgSnapshotService();
            $this->planGuard = new Guard();
            $this->clinicModel = session();
        }
        protected function view(string $name, array $data = [], array $options = []): string {
            check($name === 'contracts/print', 'view');
            session()->data = $data;
            return render($data);
        }
    }
    function dispatch() {
        return (new App\Filters\PermissionFilter())->before(session(), ['patients','view'])
            ?? (new PrintController())->print('317');
    }
    function concealed(array $reads): void {
        session()->reads = [];
        try { dispatch(); throw new RuntimeException('expected concealment'); }
        catch (CodeIgniter\Exceptions\PageNotFoundException $error) {
            check(session()->reads === $reads && !session()->data, 'denial read boundary');
        }
    }

    $fixture = new Fixture();
    $fixture->allowed = false;
    check(dispatch() === ['/','error'], 'browser denial');
    $fixture->json = true;
    check(dispatch() === 'forbidden', 'JSON denial');
    $fixture->json = false;
    $fixture->allowed = true;
    $fixture->clinic = null;
    check(dispatch() === '/clinic/select' && !$fixture->reads, 'missing clinic');
    $fixture->clinic = 31;
    $fixture->rows['treatment_contracts'] = [['id'=>317,'clinic_id'=>32]];
    concealed(['treatment_contracts']);
    $fixture->rows['treatment_contracts'][] = ['id'=>317,'clinic_id'=>31,'patient_id'=>8,
        'status'=>'signed','signed_attachment_id'=>55,'terms_conditions'=>'Terms & شروط','total_cost'=>'21.45','currency'=>'ILS'];
    $fixture->enabled = false;
    concealed(['treatment_contracts']);
    check(count($fixture->audit) === 1 && $fixture->audit[0]['reason_code'] === Guard::PLAN_FEATURE_DISABLED
        && json_decode($fixture->audit[0]['meta_json'], true) ===
            ['entity_type'=>'contract','entity_id'=>'317','feature'=>'contracts.enabled'], 'disabled audit');
    $fixture->enabled = true;
    $fixture->rows['patients'] = [['id'=>8,'clinic_id'=>32]];
    concealed(['treatment_contracts','patients']);
    $fixture->rows['patients'][] = ['id'=>8,'clinic_id'=>31,'first_name'=>'Example','last_name'=>'مثال'];
    foreach (['items'=>['description'=>'Step <1>'], 'signatures'=>['signer_name'=>'Synthetic','signed_at'=>'2026-01-02'],
        'odontogram_snapshots'=>['svg_snapshot'=>'gz64:' . base64_encode(gzencode('<svg><title>Chart</title></svg>'))]] as $table=>$row) {
        $fixture->rows['treatment_contract_' . $table] = [
            ['clinic_id'=>32,'contract_id'=>317], ['clinic_id'=>31,'contract_id'=>318],
            ['clinic_id'=>31,'contract_id'=>317] + $row];
    }
    $before = $fixture->rows;
    foreach (['en','ar'] as $locale) {
        $copy = (require APPPATH . "Language/$locale/Kiosk.php")['copy'];
        $fixture->labels = ['Kiosk.copy'=>$copy];
        foreach (['Studio','UI'] as $group) {
            foreach ((require APPPATH . "Language/$locale/$group.php") as $key=>$label) $fixture->labels[$group.'.'.$key] = $label;
        }
        $direction = $locale === 'ar' ? 'rtl' : 'ltr';
        $html = dispatch();
        foreach ([$copy,'Example مثال','Terms &amp; شروط','Step &lt;1&gt;','ILS 21.45','Synthetic','2026-01-02',
            'data:image/svg+xml;base64,'.base64_encode('<svg><title>Chart</title></svg>'),
            'lang="'.$locale.'" dir="'.$direction.'"', lang('Studio.crItems'), '/assets/css/tailwind.css'] as $needle) check(str_contains($html, $needle), $needle);
        check(count($fixture->data['items']) === 1 && !str_contains($html, 'https://')
            && !str_contains($html, '<script') && $before === $fixture->rows, 'scoped offline copy');
        $original = $fixture->data;
        unset($original['regenerated'], $original['interactivePrint']);
        $archive = render($original);
        check(!str_contains($archive, $copy) && !str_contains($archive, 'https://') && !str_contains($archive, '<script'), 'archive has no copy label or remote dependencies');
        $original['contract']['cost_details'] = '0';
        $original['snapshot'] = ['data_snapshot_json'=>'[{"tooth_number":9,"condition_type":"cavity","condition_description":"0","treatment_notes":"Internal"}]'];
        $clinical = render($original);
        check(str_contains($clinical, lang('Studio.crCostDetails')) && str_contains($clinical, lang('UI.patientConditionCavity'))
            && str_contains($clinical, '>0</bdi>') && !str_contains($clinical, 'Internal'), 'localized findings and zero preserved');
        foreach (['[]'=>'cbEmptyChart','bad'=>'crChartUnavailable',''=>'crNoSnapshot'] as $raw=>$key) {
            $original['snapshot'] = ['data_snapshot_json'=>$raw];
            check(str_contains(render($original), lang('Studio.'.$key)), 'chart state '.$key);
        }
        if (($argv[1] ?? '') === $locale) echo $html;
    }
    $fixture->rows['treatment_contracts'][1]['status'] = 'draft';
    unset($fixture->rows['treatment_contracts'][1]['signed_attachment_id']);
    $fixture->rows['treatment_contract_signatures'] = [];
    $archive = ['clinic_id'=>31, 'entity_type'=>'contract', 'entity_id'=>317, 'purpose'=>'contract_pdf'];
    $fixture->rows['file_attachments'] = [['clinic_id'=>32] + $archive, ['entity_id'=>318] + $archive];
    $draft = dispatch();
    check(!str_contains($draft, lang('Studio.cbIncompleteRecord')), 'other archives ignored');
    $fixture->rows['file_attachments'][] = $archive;
    check(str_contains(dispatch(), lang('Studio.cbIncompleteRecord')), 'draft with signed evidence requires review');
    check(!str_contains($draft, $copy) && str_contains($draft, lang('Studio.crUnsigned')), 'draft');
    if ($argc === 1) echo "Contract print passed\n";
}
