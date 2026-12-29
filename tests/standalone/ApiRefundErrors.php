<?php
// php -n tests/standalone/ApiRefundErrors.php
// Pure offline test of post-execute 404 (failNotFound) and post-execute 500 (failServerError)
// in Api\Finance::createReceiptRefund(), mirroring CodeIgniter\API\ResponseTrait envelopes.
// (400/401/403/409/pre-commit 500 are exercised via the real CI4 framework in ReceiptAllocationContractTest.)
namespace CodeIgniter\RESTful {
    class ResourceController
    {
        public $model;
        public $request;
        public $response;
        public array $calls = [];
        protected function failNotFound(string $description = 'Not Found', ?string $code = null, string $message = ''): array
        {
            $this->calls[] = ['failNotFound', $code, $message];
            return ['status' => 404, 'error' => $code ?? 404, 'messages' => ['error' => $description]];
        }
        protected function failServerError(string $description = 'Internal Server Error', ?string $code = null, string $message = ''): array
        {
            $this->calls[] = ['failServerError', $code, $message];
            return ['status' => 500, 'error' => $code ?? 500, 'messages' => ['error' => $description]];
        }
    }
}
namespace App\Libraries {
    final class ApiRuntimeContext
    {
        public static function getClinicId(): int { return 7; }
        public static function getUserId(): int { return 12; }
    }
}
namespace App\Services {
    final class ClinicSchedulingSettings
    {
        public static function positiveInt($v): ?int
        {
            return (is_int($v) && $v > 0) || (is_string($v) && ctype_digit($v) && (int) $v > 0) ? (int) $v : null;
        }
    }
    final class PermissionService
    {
        public function __construct($db = null) {}
        public function hasPermission(int $userId, string $module, string $action): bool { return true; }
        public function maySeeTeamEarnings(int $userId): bool { return false; }
    }
    final class ReceiptAllocation
    {
        public function __construct($db) {}
        public function execute(int $clinic, int $actor, int $source, array $input, ?string $revision, bool $directConfirm, string $channel): array
        {
            return ['id' => 91, 'payment_id' => 92, 'business_date' => '2026-12-23', 'replayed' => false];
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') {
        exit(2);
    }
    $root = dirname(__DIR__, 2);
    $GLOBALS['__rl'] = [
        'en' => require $root . '/app/Language/en/ReceiptLink.php',
        'ar' => require $root . '/app/Language/ar/ReceiptLink.php',
    ];
    $GLOBALS['__logs'] = [];
    function lang(string $key, array $args = [], ?string $locale = null): string
    {
        $loc = $locale ?: 'en';
        $short = substr($key, strlen('ReceiptLink.'));
        if (!isset($GLOBALS['__rl'][$loc][$short])) {
            throw new RuntimeException("Missing locale key $loc:$key");
        }
        return $GLOBALS['__rl'][$loc][$short];
    }
    function log_message(string $level, string $message): void { $GLOBALS['__logs'][] = [$level, $message]; }
    function check(bool $ok, string $why): void { if (!$ok) throw new RuntimeException($why); }

    require $root . '/app/Controllers/Api/Finance.php';

    $payload = [
        'transaction_type' => 'refund',
        'source_receipt_id' => 50,
        'patient_id' => 11,
        'amount' => '10.00',
        'reason' => 'Overpayment returned',
        'request_key' => '0123456789abcdef0123456789abcdef',
        'payment_method' => 'cash',
    ];
    $run = static function (\Closure $finder, string $locale) use ($payload): array {
        $api = new App\Controllers\Api\Finance();
        $api->request = new class($payload, $locale) {
            public function __construct(private array $payload, private string $locale) {}
            public function getJSON(bool $assoc = false): array { return $this->payload; }
            public function getPost(): array { return []; }
            public function negotiate(string $type, array $supported): string { return in_array($this->locale, $supported, true) ? $this->locale : $supported[0]; }
        };
        $api->model = new class($finder) {
            public $db = null;
            public function __construct(private \Closure $finder) {}
            public function visibleDocuments(bool $includeTeamEarnings): self
            {
                check(!$includeTeamEarnings, 'restricted document scope');
                return $this;
            }
            public function where(string $k, $v): self
            {
                check($k === 'clinic_id' && $v === 7, 'receipt clinic scope');
                return $this;
            }
            public function find($id) { return ($this->finder)($id); }
        };
        $body = $api->create();
        return [$body, $api->calls];
    };

    $count = 0;
    foreach (['en', 'ar', 'fr'] as $inputLocale) {
        $loc = $inputLocale === 'ar' ? 'ar' : 'en';

        // Post-execute 404 uses exact failNotFound() contract (numeric error: 404, messages.error).
        [$body, $calls] = $run(static fn() => null, $inputLocale);
        check($calls === [['failNotFound', null, '']], "404 helper args ($inputLocale)");
        check($body === [
            'status' => 404,
            'error' => 404,
            'messages' => ['error' => lang('ReceiptLink.refundNotFoundVerify', [], $loc)],
        ], "404 envelope ($inputLocale)");
        $count++;

        // Post-execute 500 uses exact failServerError() contract (numeric error: 500, messages.error).
        $GLOBALS['__logs'] = [];
        [$body, $calls] = $run(static function () { throw new RuntimeException('INTERNAL_SECRET_DETAIL'); }, $inputLocale);
        check($calls === [['failServerError', null, '']], "500 helper args ($inputLocale)");
        check($body === [
            'status' => 500,
            'error' => 500,
            'messages' => ['error' => lang('ReceiptLink.refundServerError', [], $loc)],
        ], "500 envelope ($inputLocale)");
        check(!str_contains(json_encode($body, JSON_UNESCAPED_UNICODE), 'INTERNAL_SECRET_DETAIL'), "500 no leak ($inputLocale)");
        check($GLOBALS['__logs'] === [['error', 'API_RECEIPT_REFUND_FAILED']], "500 logged ($inputLocale)");
        $count++;
    }

    echo "ApiRefundErrors passed $count checks\n";
}
