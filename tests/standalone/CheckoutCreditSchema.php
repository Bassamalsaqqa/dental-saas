<?php
// php -n tests/standalone/CheckoutCreditSchema.php. No framework bootstrap, database or HTTP.
declare(strict_types=1);

namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound(): self { return new self(); }
    }
}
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
        protected $request;
        protected $response;
        protected $permissionService;
        protected function initPermissionService(): void {}
    }
}

namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    foreach (['Libraries/StudioContext','Libraries/FormRetry','Libraries/FinanceCreateRetry','Libraries/ApiRuntimeContext','Services/ClinicSchedulingSettings','Services/FinanceSettlementConflict',
        'Services/ReceiptAllocation','Controllers/Finance'] as $file) {
        require dirname(__DIR__, 2).'/app/'.$file.'.php';
    }
    function config($key) { return (object)['enabled'=>true, 'receiptLinksEnabled'=>true]; }
    $fixture = new class {
        public array $data = ['active_clinic_id'=>12,'user_id'=>7];
        public string $token;
        public function get($key) { return $this->data[$key] ?? null; }
        public function set($key,$value) { $this->data[$key] = $value; }
        public function getTempdata($key) { return null; }
        public function getUri() { return $this; }
        public function getRoutePath() { return 'finance/create'; }
        public function getGet($key) { return $key === 'retry' ? $this->token : null; }
        public function getPost($key) { return $key === 'credit_retry' ? $this->token : null; }
        public function to($path,$status) {
            if ($path !== 'finance' || $status !== 303) throw new RuntimeException('Unexpected destination');
            return $this;
        }
        public function with($key,$message) { return [$key,$message]; }
    };
    function session($key=null) { return $key ? $GLOBALS['fixture']->get($key) : $GLOBALS['fixture']; }
    function redirect() { return session(); }
    function site_url($path) { return $path; }
    function lang($key) { return $key; }
    function log_message($level, $message) {}
    function csrf_hash() { return 'synthetic'; }

    $controller = new class extends App\Controllers\Finance {
        public function __construct()
        {
            $this->request = session();
            $this->db = new CodeIgniter\Database\BaseConnection();
            $this->permissionService = new class {
                public function allowsClinicWork($user, $clinic) { return $user === 7 && $clinic === 12; }
                public function hasPermission($user, $module, $action) { return $user === 7; }
            };
            $this->patientModel = new class {
                public function where($column, $clinic) { return $column === 'clinic_id' && $clinic === 12 ? $this : null; }
                public function find($patient) {
                    if ($patient === 86) throw new RuntimeException('sensitive lookup failure');
                    return $patient === 85;
                }
            };
            $this->response = new class {
                public int $status;
                public string $cache;
                public function noCache() { $this->cache = 'no-store'; }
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
    [$status, $cache, $body] = $controller->checkoutCredit('86');
    if ($status !== 503 || !str_contains($cache, 'no-store') || $body !== ['success'=>false,
        'error'=>'SETTLEMENT_CONTEXT_UNAVAILABLE','message'=>'Finance.settlementConflictHelp']) {
        throw new RuntimeException('Unexpected lookup must fail closed without exposing the error');
    }
    $fixture->token = str_repeat('a',32);
    App\Libraries\FinanceCreateRetry::trackCredit($fixture, $fixture->token, time()-1);
    foreach (['create','store'] as $method) {
        if ($controller->$method() !== ['error','ReceiptLink.creditExpired']) throw new RuntimeException('Missing expiry guidance');
    }
    $fixture->token = str_repeat('b',32);
    foreach (['create','store'] as $method) {
        try {
            $controller->$method();
            throw new RuntimeException('Invalid retry accepted');
        } catch (CodeIgniter\Exceptions\PageNotFoundException) {}
    }
    echo "Checkout credit partial schema passed.\n";
}
