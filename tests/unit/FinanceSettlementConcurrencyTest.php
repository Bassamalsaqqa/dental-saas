<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinanceCashReadService;
use App\Services\FinanceSettlementRequestService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use PHPUnit\Framework\Attributes\RequiresFunction;
use Tests\Support\PhaseBFixture;

// Keep the legacy F5 worker and its separate, fixed target completely independent.
$paymentWorker = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__;
if ($paymentWorker) {
    if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--payment-worker'
        || getenv('PERF_WORKLOAD') !== 'administrator' || getcwd() !== dirname(__DIR__, 2)) {
        exit(2);
    }
    pcntl_alarm(25);
    require __DIR__ . '/../regression/administrator/bootstrap.php';
}
require_once __DIR__ . '/../_support/PhaseBFixture.php';

#[RequiresFunction('verifyProviderCopy')]
#[RequiresFunction('pcntl_alarm')]
final class FinanceSettlementConcurrencyTest extends PhaseBFixture
{
    protected function setUp(): void
    {
        if (PHP_SAPI !== 'cli' || getenv('PERF_WORKLOAD') !== 'administrator') {
            self::markTestSkipped('Requires the private administrator fixture and lock observer.');
        }
        // PhaseBFixture commits its synthetic rows. Verify the private copy first.
        \verifyProviderCopy();
        \Config\Services::resetSingle('settings');
        parent::setUp();
        $permission = $this->db->table('permissions')->where(['module' => 'finance', 'action' => 'edit'])->get()->getRow('id');
        self::assertNotEmpty($permission);
        self::assertTrue($this->db->table('role_permissions')->insert([
            'role_id' => $this->role, 'permission_id' => $permission, 'granted' => 1,
        ]));
        $this->setting('currency', 'ILS');
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return; // The administrator guard stopped setup before the fixture existed.
        }
        if (isset($this->clinic)) {
            foreach (['finance_settlement_requests', 'finance_payments', 'finances'] as $table) {
                $this->db->table($table)->where('clinic_id', $this->clinic)->delete();
            }
        }
        parent::tearDown();
    }

    public function testConcurrentSameRequestPaymentReplaysOriginalReceipt(): void
    {
        // Two partial receipts would fit. Only one was authorized.
        $this->assertPaymentRace(false, '37.89', '62.11', 'partial');
    }

    public function testCompetingPaymentsRejectStaleSettlement(): void
    {
        $this->assertPaymentRace(true, '100.00', '0.00', 'paid');
    }

    private function assertPaymentRace(bool $competing, string $amount, string $due, string $status): void
    {
        self::assertTrue($this->db->table('finances')->insert([
            'clinic_id' => $this->clinic, 'patient_id' => $this->patient, 'created_by' => $this->actor,
            'transaction_id' => 'J22-' . substr($this->prefix, -12), 'transaction_type' => 'invoice',
            'amount' => '100.00', 'total_amount' => '100.00', 'amount_original' => '100.00',
            'amount_paid' => '0.00', 'balance_due' => '100.00', 'payment_status' => 'pending',
            'currency' => 'ILS', 'exchange_rate' => '1', 'payment_method' => 'cash',
            'transaction_date' => '2026-11-01', 'created_at' => '2026-11-01 10:00:00',
        ]));
        $id = (int) $this->db->insertID();
        self::assertGreaterThan(0, $id);
        $requests = new FinanceSettlementRequestService($this->db);
        $issue = fn () => $requests->issue($this->clinic, $this->actor, 'payment', [$id]);
        $first = $issue();
        $second = $competing ? $issue() : $first;
        self::assertSame($first['settlement_revision'], $second['settlement_revision']);
        self::assertSame($competing, $first['request_key'] !== $second['request_key']);
        $inputs = array_map(static fn ($wire) => [
            'request_key' => $wire['request_key'], 'settlement_revision' => $wire['settlement_revision'],
            'amount_original' => $amount, 'currency' => 'ILS', 'exchange_rate' => '1.00',
            'payment_date' => '2026-11-03', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
        ], [$first, $second]);
        $results = $this->race($id, $inputs);
        $writers = array_keys(array_filter($results, static fn ($r) => $r['success'] === true && $r['request_replayed'] === false));
        self::assertCount(1, $writers);
        $winner = $writers[0];
        $input = $inputs[$winner];
        $result = $results[$winner]['settlement_result'];
        self::assertSame(200, $results[$winner]['status']);
        self::assertSame('payment', $result['operation']);
        self::assertSame([$id], $result['targets']);
        $replay = ['status' => 200, 'success' => true, 'request_replayed' => true, 'settlement_result' => $result];
        self::assertSame($competing ? ['status' => 409, 'success' => false, 'error' => 'SETTLEMENT_STALE'] : $replay,
            $results[1 - $winner]);

        $snapshot = function () use ($id): array {
            $clinic = ['clinic_id' => $this->clinic];
            return [
                $this->db->table('finances')->where($clinic + ['id' => $id])->get()->getRowArray(),
                $this->db->table('finance_payments')->where($clinic)->get()->getResultArray(),
                $this->db->table('finance_settlement_requests')->where($clinic)->get()->getResultArray(),
                $this->db->table('activity_logs')->where($clinic + ['entity_type' => 'finance', 'action' => 'payment'])->get()->getResultArray(),
            ];
        };
        $beforeRetry = $snapshot();
        [$invoice, $payments, $claims, $audits] = $beforeRetry;
        self::assertSame(['100.00', $amount, $due, $status],
            [$invoice['total_amount'], $invoice['amount_paid'], $invoice['balance_due'], $invoice['payment_status']]);
        self::assertCount(1, $claims);
        self::assertSame([$input['request_key'], $first['settlement_revision'], $this->actor, 'payment'],
            [$claims[0]['request_key'], $claims[0]['expected_revision'], (int) $claims[0]['actor_id'], $claims[0]['operation']]);
        self::assertNotEmpty($claims[0]['completed_at']);
        self::assertSame($result, json_decode($claims[0]['result_json'], true, flags: JSON_THROW_ON_ERROR));
        self::assertCount(1, $payments);
        self::assertSame(['finance' => $payments, 'provider' => []], $result['receipts']);
        $receipt = $payments[0];
        $receiptId = (int) $receipt['id'];
        self::assertGreaterThan(0, $receiptId);
        self::assertSame([$id, $this->actor, 'payment', $amount, $amount, 'ILS', '1.000000', 'cash', 'safe_cash', '2026-11-03'],
            [(int) $receipt['finance_id'], (int) $receipt['created_by'], $receipt['type'], $receipt['amount'],
                $receipt['amount_original'], $receipt['currency'], $receipt['exchange_rate'], $receipt['payment_method'],
                $receipt['liquidity_account'], $receipt['payment_date']]);
        self::assertCount(1, $audits);
        $proof = json_decode($audits[0]['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$id, $this->actor, $receiptId, 'ILS'],
            [(int) $audits[0]['entity_id'], (int) $audits[0]['user_id'], $proof['receipt_id'], $proof['booked_currency']]);

        self::assertSame($replay, $this->pay($id, $input));
        self::assertSame($beforeRetry, $snapshot());
        self::assertSame(['status' => 409, 'success' => false, 'error' => 'SETTLEMENT_IDENTITY_CONFLICT'],
            $this->pay($id, ['amount_original' => '37.88'] + $input));
        self::assertSame($beforeRetry, $snapshot());
        $cash = new FinanceCashReadService($this->db);
        self::assertSame([], $cash->ledger($this->clinic, null, '2026-11-02')['rows']);
        $ledger = $cash->ledger($this->clinic, null, '2026-11-03');
        self::assertCount(1, $ledger['rows']);
        $event = $ledger['rows'][0];
        self::assertSame([$receiptId, $id, $this->patient, 'invoice_settlement', '2026-11-03', 'ILS', 'safe_cash', (float) $amount],
            [$event['id'], $event['finance_id'], $event['patient_id'], $event['event_source'], $event['report_date'],
                $event['base_currency'], $event['liquidity_account'], $event['signed_amount_base']]);
        self::assertSame([(float) $amount, 0.0, (float) $amount],
            [$ledger['summary']['inflow_total'], $ledger['summary']['outflow_total'], $ledger['summary']['net_total']]);
    }

    private function pay(int $id, array $input): array
    {
        $this->login();
        $csrf = service('security')->getHash();
        $config = config('Security');
        $response = $this->withHeaders([
            'Cookie' => $config->cookieName . '=' . $csrf, 'X-CSRF-TOKEN' => $csrf, 'X-Requested-With' => 'XMLHttpRequest',
        ])->post("/finance/$id/payments", $input + [$config->tokenName => $csrf]);
        $body = json_decode($response->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        return ['status' => $response->response()->getStatusCode()] + array_intersect_key($body,
            array_flip(['success', 'error', 'request_replayed', 'settlement_result']));
    }

    public function runPaymentWorker(): void
    {
        // Initialize CI's request mocks only. The parent already committed the shared fixture.
        self::setUpBeforeClass();
        CIUnitTestCase::setUp();
        \verifyProviderCopy();
        $db = Database::connect('tests');
        [$this->clinic, $this->actor, $this->email, $id, $input] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if (!is_int($id) || $id <= 0 || !is_array($input)
            || !preg_match('/^phaseb_([a-f0-9]{12})_0@example\.test$/D', $this->email, $match)
            || $db->table('finances')->where(['clinic_id' => $this->clinic, 'id' => $id,
                'created_by' => $this->actor, 'transaction_id' => 'J22-' . $match[1]])->countAllResults() !== 1) {
            exit(2);
        }
        $db->query('SET SESSION innodb_lock_wait_timeout = 10');
        echo $db->query('SELECT CONNECTION_ID() id')->getRow('id'), PHP_EOL;
        fflush(STDOUT);
        try {
            $result = $this->pay($id, $input);
            if ($db->transDepth !== 0 || !$db->transStatus()) {
                throw new \RuntimeException('Payment worker left an open or failed transaction.');
            }
            echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
        } finally {
            while ($db->transDepth > 0) {
                $db->transRollback();
            }
            $db->close();
        }
    }

    private function race(int $id, array $inputs): array
    {
        $observer = Database::connect('tests', false);
        $workers = $pipes = $ids = $results = [];
        try {
            self::assertSame([], \Scripts\TestDatabasePreflight::validateLiveConnection($observer));
            self::assertTrue($this->db->transBegin());
            $blocker = (int) $this->db->query('SELECT CONNECTION_ID() id')->getRow('id');
            self::assertNotSame($blocker, (int) $observer->query('SELECT CONNECTION_ID() id')->getRow('id'));
            $locked = $this->db->query('SELECT id FROM finances WHERE clinic_id = ? AND id = ? FOR UPDATE', [$this->clinic, $id]);
            self::assertSame($id, (int) $locked->getRow('id'));
            foreach ($inputs as $i => $input) {
                $workers[$i] = proc_open([PHP_BINARY, __FILE__, '--payment-worker'],
                    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes[$i], ROOTPATH);
                self::assertIsResource($workers[$i]);
                fwrite($pipes[$i][0], json_encode([$this->clinic, $this->actor, $this->email, $id, $input], JSON_THROW_ON_ERROR) . "\n");
                fclose($pipes[$i][0]);
                stream_set_timeout($pipes[$i][1], 8);
            }
            foreach ($pipes as $pipe) {
                $ids[] = (int) fgets($pipe[1]);
            }
            self::assertGreaterThan(0, min($ids));
            self::assertNotSame($ids[0], $ids[1]);
            $invoiceLock = "SELECT * FROM `finances` WHERE clinic_id = {$this->clinic} AND id = $id FOR UPDATE";
            $clinicLock = "SELECT id FROM `clinics` WHERE id = {$this->clinic} FOR UPDATE";
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                // Either worker can hold the clinic lock while waiting for the parent's invoice lock.
                $chain = $observer->query('SELECT first_worker.trx_mysql_thread_id
                    FROM information_schema.INNODB_LOCK_WAITS invoice_wait
                    JOIN information_schema.INNODB_TRX parent_tx ON parent_tx.trx_id = invoice_wait.blocking_trx_id
                    JOIN information_schema.INNODB_TRX first_worker ON first_worker.trx_id = invoice_wait.requesting_trx_id
                    JOIN information_schema.INNODB_LOCK_WAITS clinic_wait ON clinic_wait.blocking_trx_id = first_worker.trx_id
                    JOIN information_schema.INNODB_TRX second_worker ON second_worker.trx_id = clinic_wait.requesting_trx_id
                    WHERE parent_tx.trx_mysql_thread_id = ?
                      AND first_worker.trx_mysql_thread_id IN (?, ?) AND first_worker.trx_query = ?
                      AND second_worker.trx_mysql_thread_id IN (?, ?) AND second_worker.trx_query = ?
                      AND first_worker.trx_mysql_thread_id <> second_worker.trx_mysql_thread_id',
                    [$blocker, ...$ids, $invoiceLock, ...$ids, $clinicLock])->getRowArray();
                if ($chain) break;
                usleep(150000);
            } while (hrtime(true) < $deadline);
            self::assertNotEmpty($chain, 'Both workers must form the clinic-to-invoice wait chain before release.');
            self::assertTrue($this->db->transCommit());
            foreach ($workers as $i => $worker) {
                $line = fgets($pipes[$i][1]);
                fclose($pipes[$i][1]);
                $exit = proc_close($worker);
                unset($workers[$i]);
                self::assertSame(0, $exit);
                $results[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
            return $results;
        } finally {
            foreach ($workers as $worker) {
                if (is_resource($worker)) {
                    proc_terminate($worker);
                    proc_close($worker);
                }
            }
            if ($this->db->transDepth > 0) {
                $this->db->transRollback();
            }
            $observer->close();
        }
    }
}

if ($paymentWorker) {
    (new FinanceSettlementConcurrencyTest('runPaymentWorker'))->runPaymentWorker();
}
