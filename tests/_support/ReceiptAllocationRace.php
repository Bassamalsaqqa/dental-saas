<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\FinanceCashReadService;
use App\Services\InvoiceCorrectionService;
use App\Services\ReceiptAllocation;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Scripts\TestDatabasePreflight;

$receiptWorker = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__;
if ($receiptWorker) {
    if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--receipt-worker'
        || getenv('PERF_WORKLOAD') !== 'administrator' || getenv('DENTA_RECEIPT_TEST') !== '1'
        || getcwd() !== dirname(__DIR__, 2)) {
        exit(2);
    }
    pcntl_alarm(25);
    require __DIR__ . '/../regression/administrator/bootstrap.php';
}
require_once __DIR__ . '/PhaseBFixture.php';

final class ReceiptAllocationRace extends PhaseBFixture
{
    public static function exercise($db, int $clinic, int $actor, int $receipt, int $invoice): void
    {
        self::assertSame('cli', PHP_SAPI);
        self::assertSame('administrator', getenv('PERF_WORKLOAD'));
        self::assertSame('1', getenv('DENTA_RECEIPT_TEST'));
        self::assertTrue(function_exists('pcntl_alarm'));
        \verifyProviderCopy();
        self::assertSame(Database::connect('tests'), $db);
        self::assertSame(0, $db->transDepth);
        $source = ['clinic_id' => $clinic, 'id' => $receipt, 'created_by' => $actor, 'transaction_type' => 'payment'];
        $original = $db->table('finances')->where($source)->get()->getRowArray();
        self::assertSame('200.00', $original['total_amount']);
        $cash = static fn () => (new FinanceCashReadService($db))
            ->dailyOwnerReceipts($clinic, $original['transaction_date'])['day']['totals'];
        $before = $cash();
        self::assertGreaterThanOrEqual(20000, $before['net']);
        $debt = static fn () => (new InvoiceCorrectionService($db))->position($clinic, $invoice)['outstanding_cents'];
        self::assertSame(50000, $debt());
        self::assertSame([], ReceiptAllocation::history($db, $clinic, $receipt));

        $service = new ReceiptAllocation($db);
        // Two copies of the first amount would fit. Only one may be posted.
        foreach (['75', '125'] as $round => $amount) {
            $prepare = static function () use ($service, $clinic, $actor, $receipt, $invoice, $amount): array {
                $input = ['operation' => 'apply', 'key' => bin2hex(random_bytes(16)), 'target' => (string) $invoice,
                    'amount' => $amount, 'reason' => 'Synthetic allocation race'];
                return [$input, $service->execute($clinic, $actor, $receipt, $input)['current']];
            };
            $first = $prepare();
            $requests = [$first, $round === 0 ? $first : $prepare()];
            self::assertSame($round === 0, $requests[0][0]['key'] === $requests[1][0]['key']);
            $results = self::race($db, $clinic, $actor, $receipt, $requests);
            $writers = array_keys(array_filter($results, static fn ($r) => ($r['replayed'] ?? null) === false));
            self::assertCount(1, $writers);
            $winner = $writers[0];
            $history = ReceiptAllocation::history($db, $clinic, $receipt);
            self::assertCount($round + 1, $history);
            $link = $history[$round];
            self::assertSame([$requests[$winner][0]['key'], $invoice, $actor, $amount . '.00'],
                [$link['request_key'], (int) $link['invoice_id'], (int) $link['actor_id'], $link['amount_base']]);
            self::assertSame((int) $link['id'], (int) $results[$winner]['id']);
            self::assertSame($round === 0 ? ['replayed' => true, 'id' => (int) $link['id']] : ['rejected' => true],
                $results[1 - $winner]);
            $free = $round === 0 ? 12500 : 0;
            self::assertSame($free, ReceiptAllocation::funds(20000, $history)['free']);
            self::assertSame(30000 + $free, $debt());
            self::assertSame($original, $db->table('finances')->where($source)->get()->getRowArray());
            self::assertSame($before, $cash());
            self::assertSame($round + 1, $db->table('activity_logs')->where(['clinic_id' => $clinic,
                'entity_type' => 'finance', 'entity_id' => $receipt, 'action' => 'receipt_apply'])->countAllResults());
        }
    }

    private static function race($db, int $clinic, int $actor, int $receipt, array $requests): array
    {
        $observer = Database::connect('tests', false);
        $workers = $pipes = $ids = $results = [];
        try {
            self::assertSame([], TestDatabasePreflight::validateLiveConnection($observer));
            self::assertSame(0, $db->transDepth);
            self::assertTrue($db->transBegin());
            $blocker = (int) $db->query('SELECT CONNECTION_ID() id')->getRow('id');
            $lock = 'SELECT id FROM clinics WHERE id=? FOR UPDATE';
            self::assertSame($clinic, (int) $db->query($lock, [$clinic])->getRow('id'));
            foreach ($requests as $i => $request) {
                $workers[$i] = proc_open([PHP_BINARY, __FILE__, '--receipt-worker'],
                    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes[$i], ROOTPATH);
                self::assertIsResource($workers[$i]);
                fwrite($pipes[$i][0], json_encode([$clinic, $actor, $receipt, ...$request], JSON_THROW_ON_ERROR) . "\n");
                fclose($pipes[$i][0]);
                stream_set_timeout($pipes[$i][1], 8);
            }
            foreach ($pipes as $pipe) {
                $ids[] = (int) fgets($pipe[1]);
            }
            self::assertGreaterThan(0, min($ids));
            self::assertNotSame($ids[0], $ids[1]);
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                $waiting = $observer->query('SELECT COUNT(DISTINCT r.trx_mysql_thread_id) AS n
                    FROM information_schema.INNODB_LOCK_WAITS w
                    JOIN information_schema.INNODB_TRX r ON r.trx_id = w.requesting_trx_id
                    JOIN information_schema.INNODB_TRX b ON b.trx_id = w.blocking_trx_id
                    WHERE r.trx_mysql_thread_id IN (?, ?) AND b.trx_mysql_thread_id = ? AND r.trx_query = ?',
                    [...$ids, $blocker, str_replace('?', (string) $clinic, $lock)])->getRow('n');
                if ((int) $waiting === 2) {
                    break;
                }
                usleep(150000);
            } while (hrtime(true) < $deadline);
            self::assertSame(2, (int) $waiting, 'Both confirmations must wait on the clinic lock.');
            self::assertTrue($db->transCommit());
            foreach ($workers as $i => $worker) {
                $line = fgets($pipes[$i][1]);
                self::assertIsString($line);
                fclose($pipes[$i][1]);
                $exit = proc_close($worker);
                unset($workers[$i]);
                self::assertSame(0, $exit);
                $results[$i] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
            return $results;
        } finally {
            foreach ($workers as $worker) {
                if (is_resource($worker)) {
                    proc_terminate($worker);
                    proc_close($worker);
                }
            }
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
            $observer->close();
        }
    }

    public function runReceiptWorker(): void
    {
        // Only initialize request mocks. The parent owns all fixture rows.
        self::setUpBeforeClass();
        CIUnitTestCase::setUp();
        \verifyProviderCopy();
        $db = Database::connect('tests');
        [$this->clinic, $this->actor, $receipt, $input, $revision] =
            json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $this->email = $db->table('users')->where('id', $this->actor)->get()->getRow('email');
        if (!preg_match('/^(phaseb_[a-f0-9]{12})_0@example\.test$/D', $this->email, $match)
            || $db->table('clinics')->where(['id' => $this->clinic, 'slug' => $match[1] . 'a'])->countAllResults() !== 1
            || $input['operation'] !== 'apply' || !in_array($input['amount'], ['75', '125'], true)
            || $db->table('finances')->where(['clinic_id' => $this->clinic, 'created_by' => $this->actor])
                ->whereIn('id', [$receipt, $input['target']])->countAllResults() !== 2) {
            exit(2);
        }
        $this->login();
        $db->query('SET SESSION innodb_lock_wait_timeout = 10');
        echo $db->query('SELECT CONNECTION_ID() id')->getRow('id'), PHP_EOL;
        fflush(STDOUT);
        try {
            try {
                $result = (new ReceiptAllocation($db))->execute($this->clinic, $this->actor, $receipt, $input, $revision);
            } catch (\DomainException) {
                $result = ['rejected' => true];
            }
            if ($db->transDepth !== 0 || !$db->transStatus()) {
                throw new \RuntimeException('Allocation left an open or failed transaction.');
            }
            echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
        } finally {
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
            $db->close();
        }
    }
}

if ($receiptWorker) {
    (new ReceiptAllocationRace('runReceiptWorker'))->runReceiptWorker();
}
