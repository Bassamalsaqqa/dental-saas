<?php
// CLI-only directory presentation. No CI bootstrap, SQL or patient data.
namespace App\Controllers {
    class BaseController {
        protected $request, $response;
        protected function view($path, $data) { return view($path, $data); }
    }
}
namespace App\Services {
    class ParentRemovalReview {
        public function patientDirectory(array $records): array {
            if ($records) throw new Error('Unexpected directory records');
            return [];
        }
    }
}
namespace App\Models {
    class InventoryModel {
        public function where(...$args) { return $this; }
        public function orderBy(...$args) { return $this; }
        public function findAll() { $GLOBALS['reads'][] = 'stock'; return [['item_name'=>'Unused stock']]; }
    }
    class ClinicUserModel {
        public function getActiveUserDirectoryByClinic($id) { $GLOBALS['reads'][] = 'providers'; return [['name'=>'Unused staff']]; }
    }
}
namespace App\Libraries {
    class TreatmentCatalog {
        public static function forSelection() { $GLOBALS['reads'][] = 'catalog'; return ['Unused treatment']; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    $argv[2] = 'directory';
    ob_start();
    require __DIR__.'/../_support/fixtures/PatientWorkflowPresenter.php';
    ob_end_clean();
    require_once APPPATH.'Libraries/PatientHistoryReturn.php';
    require APPPATH.'Services/SettingsService.php';
    require APPPATH.'Controllers/Patient.php';
    function log_message(...$args) {}
    class DirectoryController extends App\Controllers\Patient {
        public bool $ajax = false;
        public string $method = 'GET';
        public array $params = [];
        public function __construct() {
            $this->request = $this->response = $this->patientModel = $this->examinationModel = $this;
        }
        public function __get($name) { if ($name === 'db') return $this; throw new Error($name); }
        public function isLoggedIn() { return true; }
        public function isAJAX() { return $this->ajax; }
        public function getMethod() { return $this->method; }
        public function getPost($key=null) { return $this->inputs('POST',$key); }
        public function getGet($key=null) { return $this->inputs('GET',$key); }
        private function inputs($method,$key) {
            $params = $method === $this->method ? $this->params : [];
            return $key === null ? $params : ($params[$key] ?? null);
        }
        public function forClinic($id) {
            if ($id !== 1) throw new Error('Unexpected clinic');
            return $this;
        }
        public function countAllResults() { return 25; }
        public function getResultArray() { return []; }
        public function countByPatientIdsForClinic() { return []; }
        public function setJSON($data) { return $data; }
        public function __call($method,$args) {
            if ($method === 'orderBy') {
                $GLOBALS['calls']['orders'][] = $args;
            } else {
                $GLOBALS['calls'][$method] = $args;
            }
            return $this;
        }
    }
    $controller = new DirectoryController();
    $reads = [];
    foreach (['none','all'] as $permissionMode) {
        $reviewScripts = '';
        $html = $controller->index().$reviewScripts;
        echo "$locale $permissionMode ".hash('sha256',$html)." ".json_encode($reads)."\n";
        if (!str_contains($html,'patient\/get-data') || !str_contains($html,'studio-directory.js')
            || str_contains($html,'data-patient-create-open') !== ($permissionMode === 'all')) {
            throw new Error('Unexpected directory presentation');
        }
    }
    $controller->ajax = true;
    $controller->params = ['draw'=>'7','length'=>'5','start'=>'10','search'=>['value'=>'Demo'],
        'order'=>[['column'=>0,'dir'=>'asc']]];
    foreach (['index','GET','POST'] as $path) {
        $calls = [];
        $controller->method = $path === 'POST' ? 'POST' : 'GET';
        $response = $path === 'index' ? $controller->index() : $controller->getData();
        if ($reads || ($response['draw'] ?? null) !== 7 || isset($response['error'])
            || ($calls['like'] ?? []) !== ['first_name','Demo']
            || ($calls['orders'] ?? []) !== [['created_at','asc'], ['id','asc']]
            || ($calls['limit'] ?? []) !== [5,10]) throw new Error("Directory parameters lost on $path");
    }
}
