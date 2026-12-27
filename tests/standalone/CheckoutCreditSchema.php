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
        public array $temp = [];
        public function getTempdata($key) { return $this->temp[$key] ?? null; }
        public function getTempKeys() { return array_keys($this->temp); }
        public function setTempdata($key,$value,$ttl) { $this->temp[$key] = $value; }
        public function removeTempdata($key) { unset($this->temp[$key]); }
        public function getFile($key) { return $this; }
        public function getError() { return UPLOAD_ERR_PARTIAL; }
        public function isValid() { return false; }
        public function getUri() { return $this; }
        public function getRoutePath() { return 'finance/create'; }
        public function getGet($key) { return $key === 'retry' ? $this->token : null; }
        public function getPost($key) { return $key === 'credit_retry' ? $this->token : null; }
        public function to($path,$status=null) {
            if ($status === null && preg_match('~^finance/create\?retry=([a-f0-9]{32})$~D', $path, $match)) return $match[1];
            if ($path !== 'finance' || $status !== 303) throw new RuntimeException('Unexpected destination');
            return $this;
        }
        public function with($key,$message) { return [$key,$message]; }
    };
    function session($key=null) { return $key ? $GLOBALS['fixture']->get($key) : $GLOBALS['fixture']; }
    function redirect() { return session(); }
    function site_url($path) { return $path; }
    function lang($key, $params = []) {
        if ($key !== 'ReceiptLink.replacementMaximum') return $key;
        $labels = require dirname(__DIR__,2).'/app/Language/'.$GLOBALS['locale'].'/ReceiptLink.php';
        return str_replace('{0}', $params[0], $labels['replacementMaximum']);
    }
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
    $conflict = new ReflectionMethod($controller, 'settlementConflict');
    foreach ([400, 409] as $code) {
        [$status, $cache, $body] = $conflict->invoke($controller, new App\Services\FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT', $code));
        if ($status !== $code || $body['success'] !== false || $body['message'] !== 'ReceiptLink.invalidAmount') {
            throw new RuntimeException('Amount rejection must retain status and explain how to edit');
        }
    }
    [$status, , $body] = $conflict->invoke($controller, new App\Services\FinanceSettlementConflict('RECEIPT_DUE_EXCEEDED'));
    if ($status !== 409 || $body['success'] !== false || $body['message'] !== 'ReceiptLink.amountExceedsDue') {
        throw new RuntimeException('Valid excess must explain the invoice limit');
    }
    foreach (['en','ar'] as $locale) {
        [$status, , $body] = $conflict->invoke($controller, new App\Services\FinanceSettlementConflict(
            'RECEIPT_DUE_EXCEEDED', replacementMaximum:'400.00 ILS'));
        if ($status !== 409 || !str_contains($body['message'], '400.00 ILS')) throw new RuntimeException('Missing maximum');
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
    $claim = ['checkout_request_key'=>str_repeat('b',32), 'patient_id'=>'85', '_check_scan_sha256'=>null];
    $return = 'patient/85?tab=finances';
    $until = time() + 90;
    $fixture->token = App\Libraries\FormRetry::issue($fixture, 'finance/create',
        ['creditRequest'=>$claim, 'return_to'=>$return], $until);
    App\Libraries\FinanceCreateRetry::trackCredit($fixture, $fixture->token, $until);
    $next = $controller->store();
    $retry = App\Libraries\FormRetry::take($fixture, 'finance/create', $next, false);
    if (empty($retry['scanMismatch']) || $retry['until'] !== $until || $retry['creditRequest'] !== $claim
        || $retry['return_to'] !== $return || $fixture->token === $next) {
        throw new RuntimeException('Partial scan must retain the claim, separate return and original expiry');
    }
    echo "Checkout credit partial schema passed.\n";
}
