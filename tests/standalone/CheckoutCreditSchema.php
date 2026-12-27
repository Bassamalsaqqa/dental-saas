<?php
// php -n tests/standalone/CheckoutCreditSchema.php. No framework bootstrap, database or HTTP.
declare(strict_types=1);

namespace CodeIgniter\Database {
    class BaseConnection
    {
        public function tableExists(string $name): bool { return true; }
        public function getFieldNames(string $name): array { return ['currency','amount_original']; }
    }
}

namespace App\Controllers {
    trait ClinicalPrint {}
    class BaseController
    {
        protected $response;
        protected $permissionService;
        protected function initPermissionService(): void {}
    }
}

namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    foreach (['Libraries/ApiRuntimeContext','Services/ClinicSchedulingSettings','Services/FinanceSettlementConflict',
        'Services/ReceiptAllocation','Controllers/Finance'] as $file) {
        require dirname(__DIR__, 2).'/app/'.$file.'.php';
    }
    function config($key) { return (object)['enabled'=>true, 'receiptLinksEnabled'=>true]; }
    function session($key=null) { return $key ? 12 : new class { public function get($key) { return 7; } }; }
    function lang($key) { return $key; }
    function csrf_hash() { return 'synthetic'; }

    $controller = new class extends App\Controllers\Finance {
        public function __construct()
        {
            $this->db = new CodeIgniter\Database\BaseConnection();
            $this->permissionService = new class {
                public function allowsClinicWork($user, $clinic) { return $user === 7 && $clinic === 12; }
                public function hasPermission($user, $module, $action) { return $user === 7; }
            };
            $this->patientModel = new class {
                public function where($column, $clinic) { return $column === 'clinic_id' && $clinic === 12 ? $this : null; }
                public function find($patient) { return $patient === 85; }
            };
            $this->response = new class {
                public int $status;
                public string $cache;
                public function noCache() {}
                public function setHeader($name, $value) { $this->cache = $value; return $this; }
                public function setStatusCode($status) { $this->status = $status; return $this; }
                public function setJSON($data) { return [$this->status, $this->cache, $data]; }
            };
        }
    };
    [$status, $cache, $body] = $controller->checkoutCredit('85');
    if ($status !== 503 || !str_contains($cache, 'no-store') || $body['success'] !== false
        || $body['error'] !== 'RECEIPT_LINKS_SCHEMA_REQUIRED' || isset($body['rows'])) {
        throw new RuntimeException('Partial schema must return a non-cacheable JSON failure');
    }
    echo "Checkout credit partial schema passed.\n";
}
