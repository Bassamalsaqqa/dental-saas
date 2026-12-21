<?php
// php -n tests/standalone/SettlementReview.php. Simulate one cashier session, no database.
declare(strict_types=1);

use App\Libraries\SettlementReview;
use App\Services\FinanceSettlementRequestService;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__, 2) . '/app/Services/FinanceSettlementRequestService.php';
require dirname(__DIR__, 2) . '/app/Libraries/StudioContext.php';
require dirname(__DIR__, 2) . '/app/Libraries/SettlementReview.php';

function session(?string $key = null): mixed
{
    static $session;
    $session ??= new class {
        public array $values = ['user_id' => 5, 'active_clinic_id' => 2];
        public function set(string $key, mixed $value): void { $this->values[$key] = $value; }
    };
    return $key === null ? $session : ($session->values[$key] ?? null);
}

$service = new class extends FinanceSettlementRequestService {
    public int $keys = 0;
    public array $entries = [];
    public function __construct() {}
    public function issue(int $clinic, int $actor, string $operation, array $targets, ?array $previous = null): array
    {
        if ($previous && isset($this->entries[$previous['request_key']])) throw new DomainException('Review first');
        return $previous ?? ['request_key' => 'request-' . ++$this->keys, 'settlement_revision' => 'unchanged', 'facts'=>['private']];
    }
    public function recordedEntry(int $clinic, int $actor, string $operation, int $id, array $attempt): ?int
    {
        return $this->entries[$attempt['request_key']] ?? null;
    }
};
function check(bool $valid): void
{
    if (!$valid) throw new RuntimeException('Settlement identity or receipt review changed');
}
$open = static fn(int $id, string $op = 'payment') => SettlementReview::issue($service, session('active_clinic_id'), 5, $op, $id);
$payment = $open(47);
SettlementReview::submitted(47, 'payment', $payment);
$refund = $open(47, 'refund');
SettlementReview::submitted(47, 'refund', $refund);
$service->entries[$payment['request_key']] = 91;
foreach (range(50,100) as $id) $open($id);
check(count(session('studio_settlement_reviews')) === 34);
check(!str_contains(json_encode(session('studio_settlement_reviews')), 'private'));
try {
    $open(47);
    throw new RuntimeException('Fresh payment issued after an unacknowledged receipt');
} catch (DomainException $error) {
    check($error->getMessage() === 'Review first');
}
session()->set('active_clinic_id', 3);
check($open(47)['request_key'] !== $payment['request_key']);
session()->set('active_clinic_id', 2);
$history = [['id'=>91, 'type'=>'payment']];
check(!SettlementReview::history($service, 2, 5, 47, $history, 92));
$unexpected = SettlementReview::history($service, 2, 5, 47, [['id'=>91, 'type'=>'refund']]);
check($unexpected['payment']['message'] === 'receiptUnverified');
$received = SettlementReview::history($service, 2, 5, 47, $history, 91);
check(array_keys($received) === ['payment'] && $received['payment']['receipt'] === 91);
// A reload the cashier never saw, repeated history visits and an old tab cannot release a recorded receipt.
check($received === SettlementReview::history($service, 2, 5, 47, $history, 91));
$token = $received['payment']['token'];
check(strlen($token) === 64);
foreach (['', 'wrong', SettlementReview::history($service, 2, 5, 47, $history)['refund']['token']] as $stale) {
    try {
        SettlementReview::issue($service, 2, 5, 'payment', 47, $stale);
        throw new RuntimeException('Incorrect review unlocked a second payment.');
    } catch (DomainException $error) {
        check($error->getMessage() === 'Review first');
    }
}
$second = SettlementReview::issue($service, 2, 5, 'payment', 47, $token);
check($second['request_key'] !== $payment['request_key']);
check($open(47)['request_key'] === $second['request_key']);
SettlementReview::submitted(47, 'payment', $second);
$service->entries[$second['request_key']] = 92;
try {
    SettlementReview::issue($service, 2, 5, 'payment', 47, $token);
    throw new RuntimeException('Earlier acknowledgement released a later receipt.');
} catch (DomainException $error) {
    check($error->getMessage() === 'Review first');
}
check($open(47, 'refund')['request_key'] === $refund['request_key']);
foreach (range(200,250) as $id) $open($id);
check($open(47, 'refund')['request_key'] === $refund['request_key']);
echo "Settlement review passed. Pending identities survive 102 unrelated opens and a clinic switch.\n";
