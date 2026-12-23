<?php
// Synthetic CLI controller seams only: no framework boot, SQL, HTTP or persisted session.
namespace App\Controllers {
    class BaseController {
        public $validator, $request, $ionAuth;
        protected function validate($rules) { return false; }
        protected function validateCredentialForm($rules) { return str_ends_with($GLOBALS['scenario'], '-fail'); }
        protected function reviewedRecordRevision(): ?string { return str_repeat('a', 64); }
        protected function flashFormInput($fields) {
            $GLOBALS['redirect']->input = true;
            $GLOBALS['redirect']->retained = $fields;
        }
        protected function isLoggedIn() { return true; }
        protected function getCurrentUser() { return (object)['id'=>25,'password'=>'synthetic-hash']; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit(2);
$root = dirname(__DIR__, 3);
define('APPPATH', $root . '/app/');
$scenario = $argv[1] ?? '';
$locale = ($argv[2] ?? 'en') === 'ar' ? 'ar' : 'en';

require_once APPPATH . 'Libraries/StudioContext.php';
require_once APPPATH . 'Libraries/FormRetry.php';
require_once APPPATH . 'Libraries/RecordRevision.php';
require_once APPPATH . 'Libraries/RecordChanged.php';
require_once APPPATH . 'Services/ClinicSchedulingSettings.php';
require_once APPPATH . 'Services/InvoiceCorrectionMoney.php';
require_once APPPATH . 'Services/FinanceTransferService.php';
require $root . '/app/Controllers/Profile.php';
require $root . '/app/Controllers/ClinicalPrint.php';
require $root . '/app/Controllers/Finance.php';

$GLOBALS['session'] = new class {
    private array $data = [
        'active_clinic_id' => 10,
        'user_id' => 25,
        'active_clinic_membership_id' => 7,
        'global_mode' => false,
        'is_impersonating' => false,
    ];
    private array $temp = [];
    public function get(string $key) { return $this->data[$key] ?? null; }
    public function set(string $key, $value): void { $this->data[$key] = $value; }
    public function remove(string $key): void { unset($this->data[$key]); }
    public function getTempKeys(): array { return array_keys($this->temp); }
    public function getTempdata(string $key) { return $this->temp[$key] ?? null; }
    public function setTempdata(string $key, $value, int $ttl = 300): void { $this->temp[$key] = $value; }
    public function removeTempdata(string $key): void { unset($this->temp[$key]); }
};

function session($key = null) { return $key === null ? $GLOBALS['session'] : $GLOBALS['session']->get($key); }
function base_url($path = '') { return '/' . ltrim((string) $path, '/'); }
function site_url($path = '') { return base_url($path); }
function lang($key, $args = []) {
    [$group, $name] = explode('.', $key, 2);
    $data = require APPPATH . 'Language/' . $GLOBALS['locale'] . '/' . $group . '.php';
    $text = $data[$name] ?? $key;
    if ($text === $key && str_contains($name, '.')) {
        [$section, $field] = explode('.', $name, 2);
        $text = $data[$section][$field] ?? $key;
    }
    foreach ($args as $field => $value) {
        $text = str_replace('{' . $field . '}', (string) $value, $text);
    }
    return $text;
}
function redirect() { return $GLOBALS['redirect']; }
$GLOBALS['redirect'] = new class {
    public array $flash = [];
    public string $location = '';
    public bool $input = false;
    public array $retained = [];
    function to($path) { $this->location = (string) $path; return $this; }
    function back() { $this->location = 'back'; return $this; }
    function withInput() { $this->input = true; return $this; }
    function with($key, $value) { $this->flash[$key] = $value; return $this; }
};

if ($scenario === 'render-transfer') {
    function helper($name) {}
    function esc($value, $context = null) { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function asset_version($path) { return 'test'; }
    function old($key, $default = null) { return $default; }
    function csrf_field() { return ''; }
    function has_permission($module, $action) { return true; }
    function formatCurrency($amount) { return (string) $amount; }
    function view($name, $data = []) {
        if ($name === 'components/studio_context') {
            return '<input type="hidden" name="rendered_context" value="' . esc(\App\Libraries\StudioContext::marker(), 'attr') . '">';
        }
        if ($name === 'finance/partials/creation_errors') {
            extract($data, EXTR_SKIP);
            ob_start();
            require APPPATH . 'Views/finance/partials/creation_errors.php';
            return (string) ob_get_clean();
        }
        return '';
    }
    $errorText = ($locale === 'ar' ? 'قيمة غير صالحة' : 'Invalid amount') . ' <unsafe>';
    $token = \App\Libraries\FormRetry::issue(session(), 'finance/transfers', [
        'draft' => ['expected_currency' => 'ILS', 'amount' => '13.456', 'notes' => 'Draft <note>'],
        'errors' => ['amount' => $errorText],
    ]);
    $reporting_currency = 'ILS';
    $financeRetry = \App\Libraries\FormRetry::take(session(), 'finance/transfers', $token, false);
    $render = static function (array $vars): void {
        extract($vars, EXTR_SKIP);
        $runner = function () use ($vars) {
            extract($vars, EXTR_SKIP);
            require APPPATH . 'Views/finance/transfers.php';
        };
        $runner->call(new class { function extend($x) {} function section($x) {} function endSection() {} });
    };
    $render(compact('reporting_currency', 'financeRetry'));
    exit;
}

$controller = $scenario === 'transfer'
    ? new class extends \App\Controllers\Finance { function __construct() {} }
    : new \App\Controllers\Profile();
// A nonserializable dependency represents the renderer graph held by a real validator.
$controller->validator = new class {
    public $dependency;
    function __construct() { $this->dependency = static fn() => null; }
    function getErrors() { return ['amount' => 'Synthetic <invalid>']; }
};
if ($scenario === 'transfer') {
    $controller->request = new class {
        private array $post = [
            'from_account' => 'safe_cash',
            'to_account' => 'bank',
            'amount' => '13.45',
            'transfer_date' => '2026-12-22',
            'transfer_type' => 'internal_transfer',
            'notes' => 'Synthetic <note>',
            'request_key' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'expected_currency' => 'ILS',
        ];
        public function getPost($key = null) { return $key === null ? $this->post : ($this->post[$key] ?? null); }
        public function getFile($key) { return null; }
    };
} else {
    $controller->request = new class {
        public function getPost($key) { return 'synthetic-' . $key; }
    };
    $controller->ionAuth = new class {
        public function errors(): string { return '<p>private-diagnostic</p>'; }
        public function verifyPassword($current, $hash): bool { return $GLOBALS['scenario'] !== 'password-wrong-fail'; }
        public function updateReviewedProfile($id, $values, $check): bool {
            if ($GLOBALS['scenario'] === 'password-wrong-fail') {
                throw new RuntimeException('Unexpected save');
            }
            if ($GLOBALS['scenario'] === 'password-save-fail') {
                $check((object) ['id' => $id, 'password' => 'synthetic-hash']);
            }
            return false;
        }
        public function update($id, $values): bool {
            throw new RuntimeException('Legacy unreviewed update should not be called');
        }
    };
}

$method = match ($scenario) {
    'password', 'password-wrong-fail', 'password-save-fail' => 'changePassword',
    'transfer' => 'storeTransfer',
    default => 'update',
};
$result = $controller->$method();
$query = [];
parse_str((string) parse_url($result->location, PHP_URL_QUERY), $query);
$path = $scenario === 'transfer' ? 'finance/transfers' : 'profile';
$retry = isset($query['retry']) ? \App\Libraries\FormRetry::take(session(), $path, $query['retry'], false) : null;
$roundtrip = unserialize(serialize($retry));
echo json_encode([
    'location' => $result->location,
    'flash' => unserialize(serialize($result->flash)),
    'retry' => $roundtrip,
    'input' => !empty($roundtrip['draft']),
    'retained' => array_keys($roundtrip['draft'] ?? []),
], JSON_THROW_ON_ERROR);
}
