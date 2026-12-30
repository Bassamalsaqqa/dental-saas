<?php
// Offline controller + registry and dialog partials. Run once per locale (en, ar).
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}
namespace CodeIgniter\Database {
    class BaseConnection {
        public function tableExists($name) {
            return in_array($name, ['inventory_usage','inventory','inventory_stock_movements','inventory_batches'], true);
        }
        public function table($name) {
            if ($name !== 'settings') throw new \Error('Settings scope');
            return $this;
        }
        public function where($criteria) {
            if ($criteria !== ['clinic_id'=>1, 'setting_key'=>'timezone']) throw new \Error('Clinic timezone scope');
            return $this;
        }
        public function get() { return $this; }
        public function getRowArray() { return []; }
    }
}
namespace App\Services {
    class ClinicTemporalPolicyService {
        public static function now($zone) { return new \DateTimeImmutable('2026-12-29', $zone); }
    }
    class ProviderDirectoryService {
        public function listForClinic($id) {
            \recordRead('doctors', $id);
            return [['user_id'=>7,'name'=>'Doctor A'],['user_id'=>8,'name'=>'Doctor B']];
        }
    }
    class AcceptedTreatmentQueueService {
        public function summary($id, $limit) {
            \recordRead('queue', $id);
            if ($limit !== 8) throw new \Error('Queue limit');
            return ['count'=>1,'items'=>[['treatment_id'=>10,'procedure_name'=>'Queued demo','patient_id'=>11,'procedure_id'=>12]]];
        }
    }
}
namespace App\Models {
    class InventoryModel {
        public function __construct(private $owner) {}
        public function select($fields) { return $this->owner->select($fields); }
    }
    class InventoryBatchModel {
        public function expiryByItem($clinic, $ids) {
            if ($clinic !== 1 || array_diff($ids, [2, 3])) throw new \Error('Batch scope');
            return [];
        }
        public static function expiryAlerts($item, $date) {
            if ($date !== '2026-12-29') throw new \Error('Clinic day');
            return [];
        }
    }
    class ClinicUserModel {
        public function getActiveUserDirectoryByClinic($id) {
            \recordRead('providers', $id);
            return providerRows();
        }
    }
    function providerRows() {
        return [['id'=>5,'first_name'=>'Provider A'],['id'=>6,'first_name'=>'Provider B']];
    }
}
namespace App\Controllers {
    trait ClinicalPrint {}
    class BaseController {
        protected $request, $response;
        protected function view($path, $data) { $this->data = $data; return view($path, $data); }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    $argv[2] = 'registry';
    ob_start();
    require __DIR__.'/../_support/fixtures/PatientWorkflowPresenter.php';
    ob_end_clean();
    require APPPATH.'Libraries/TreatmentCatalog.php';
    require APPPATH.'Libraries/PatientHistoryReturn.php';
    require APPPATH.'Services/ClinicalChargeLineService.php';
    require APPPATH.'Services/ClinicSchedulingSettings.php';
    require APPPATH.'Services/DoctorWorkspace.php';
    require APPPATH.'Services/TreatmentStock.php';
    require APPPATH.'Services/InventoryUsageOptions.php';
    require APPPATH.'Services/ExaminationError.php';
    require_once APPPATH.'Libraries/StudioContext.php';
    require_once APPPATH.'Libraries/FormRetry.php';
    require APPPATH.'Libraries/ClinicalFormRetry.php';
    require APPPATH.'Controllers/Treatment.php';

    function recordRead($key, $id) {
        if ($id !== 1) throw new Error('Clinic scope');
        $GLOBALS['reads'][$key]++;
    }
    class IndexFixture extends App\Controllers\Treatment {
        public array $data, $filters = [], $fields = [];
        public function __construct() { $this->request = $this->treatmentModel = $this;
            $this->db = new CodeIgniter\Database\BaseConnection();
            $this->inventoryModel = new App\Models\InventoryModel($this); }
        public function getGet($key) { return ['search'=>'Demo','status'=>'active','type'=>'filling'][$key] ?? null; }
        public function getTreatmentStatsByClinic($id) {
            recordRead('stats', $id);
            return ['total'=>31,'active'=>20,'completed'=>11];
        }
        public function select($fields) { $this->fields = array_map('trim', explode(',', $fields)); return $this; }
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public function findAll() { throw new Error('Unexpected preload'); }
    }
    class StockFixture extends IndexFixture {
        private array $order = [];
        public function __construct(private array $params) {
            parent::__construct();
            $this->response = $this;
        }
        public function getGet($key) { return ($this->params + ['lookup'=>'stock'])[$key] ?? null; }
        public function find($id) {
            if ($this->filters !== ['clinic_id'=>1, 'deleted_at'=>null]) throw new Error('Treatment scope');
            $this->filters = [];
            return $id === 301 ? ['id'=>301] : null;
        }
        public function orderBy($key, $direction) { $this->order[] = [$key,$direction]; return $this; }
        public function like($key, $value) { return $this->where('like', [$key,$value]); }
        public function findAll($limit = null, $offset = null) {
            $expected = ['clinic_id'=>1,'status'=>'active'];
            if ($this->params) $expected['like'] = ['item_name','Stock'];
            if ($this->filters !== $expected || $this->fields !== ['id','item_name','quantity','unit','unit_price','status','expiry_date']
                || $this->order !== [['item_name','ASC'],['id','ASC']] || $limit !== 6
                || $offset !== ($this->params ? 5 : 0)) throw new Error('Stock query');
            return $offset ? stockRows() : array_merge(stockRows(),stockRows(),stockRows());
        }
        public function setCache($flags) {
            if ($flags !== ['no-store', 'private']) throw new Error('Unprotected stock response');
            return $this;
        }
        public function setJSON($json) { return $json; }
    }
    try {
        (new StockFixture([]))->edit(999);
        throw new Error('Stock available for missing treatment');
    } catch (CodeIgniter\Exceptions\PageNotFoundException $expected) {}
    $browse = (new StockFixture([]))->create();
    $search = (new StockFixture(['q'=>' Stock ','page'=>'2']))->edit(301);
    if (count($browse['results']) !== 5 || !$browse['pagination']['more'] || $search['pagination']['more']
        || $search['results'][0] !== ['id'=>2,'text'=>"Stock A · \u{2066}#2\u{2069} · 4 box",'quantity'=>4,'price'=>'3.50','warning'=>'']) throw new Error('Stock page');
    function stockRows() {
        return [
            ['id'=>2,'item_name'=>'Stock A','quantity'=>4,'unit'=>'box','unit_price'=>'3.50','notes'=>'unused'],
            ['id'=>3,'item_name'=>'Stock B','quantity'=>9,'unit'=>'pack','unit_price'=>'1.25','notes'=>'unused'],
        ];
    }
    function stableHtml($html) {
        return preg_replace('/name="print_request" value="[a-f0-9]{32}"/', 'name="print_request" value="nonce"', $html);
    }
    foreach (['all','no-treatment-create'] as $permissionMode) {
        $create = $permissionMode === 'all';
        $reads = array_fill_keys(['stats','queue','stock','providers','doctors'], 0);
        $controller = new IndexFixture();
        $reviewScripts = '';
        $html = stableHtml($controller->index().$reviewScripts);
        $data = $controller->data;
        echo "$locale $permissionMode ".json_encode($reads).' '.hash('sha256', $html)."\n";
        $expected = (int) $create;
        if (array_values($reads) !== [1,1,0,$expected,$expected]
            || $controller->fields !== []) {
            throw new Error('Unexpected reads or projection');
        }
        if ([$data['search_term'],$data['selected_status'],$data['selected_type'],$data['total_treatments'],
            $data['active_treatments'],$data['completed_treatments']] !== ['Demo','active','filling',31,20,11]
            || !str_contains($html,'Queued demo') || !str_contains($html,'appointment/create?')) throw new Error('Registry');
        foreach (['treatment-create-dialog','data-treatment-stock','treatment/create?lookup=stock','Provider A','Provider B','Doctor A','Doctor B'] as $marker) {
            if (str_contains($html,$marker) !== $create) throw new Error($marker);
        }
        $reviewScripts = '';
        $baseline = stableHtml(view('treatment/index', array_replace($data, [
            'inventory_items'=>stockRows(), 'clinic_providers'=>App\Models\providerRows(),
        ])).$reviewScripts);
        if ($html !== $baseline) throw new Error('Registry output changed');
    }
}
