<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Controllers\Reports;
use App\Services\FinanceCashReadService;
use Scripts\TestDatabasePreflight;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2).'/scripts/TestDatabasePreflight.php';

/** Requires the owned synthetic schema and scripts/safe_test_runner.php. */
final class ReportPagingTest extends \Tests\Support\PhaseBFixture
{

    protected function setUp(): void
    {
        $config = config('Database');
        if ($config->defaultGroup !== 'tests' || TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default)) {
            throw new \RuntimeException('Isolated test configuration required.');
        }
        $db = \Config\Database::connect('tests');
        if (TestDatabasePreflight::validateLiveConnection($db) || !$db->tableExists('_test_db_marker')
            || !TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']) {
            throw new \RuntimeException('Isolated test ownership required.');
        }
        parent::setUp();
        $this->db->transBegin();
    }

    public function testReportFailureAndIdenticalExportsPreservePriorFiles(): void
    {
        $this->db->transRollback();
        $root = sys_get_temp_dir() . '/report-' . bin2hex(random_bytes(12));
        $directory = $root . '/clinic_' . $this->clinic;
        $storage = new \App\Services\StorageService();
        $guard = $this->createMock(\App\Services\PlanGuard::class);
        $guard->expects(self::exactly(4))->method('canExportReport')->willReturn(true);
        $guard->expects(self::exactly(6))->method('assertQuota');
        (new \ReflectionProperty($storage, 'planGuard'))->setValue($storage, $guard);
        (new \ReflectionProperty($storage, 'basePath'))->setValue($storage, $root);
        $chunks = static function (bool $fail = false): \Generator {
            yield 'first';
            if ($fail) {
                throw new \RuntimeException('Injected interruption');
            }
            yield 'second';
        };
        $save = fn(bool $fail = false, bool $finance = true) => $storage->storeReport($chunks($fail), 'same.csv', $this->clinic, 'csv', $finance);
        try {
            $first = $save();
            $second = $save(finance: false);
            self::assertSame('report_csv', $first['purpose']);
            self::assertSame('report_activity', $second['purpose']);
            self::assertNotSame($first['id'], $second['id']);
            self::assertSame(11, (new \App\Models\FileAttachmentModel())->getTotalSizeByClinic($this->clinic));
            self::assertSame($first['file_path'], $second['file_path']);
            self::assertSame($first['file_hash'], $second['file_hash']);
            $model = $this->getMockBuilder(\App\Models\FileAttachmentModel::class)->onlyMethods(['find'])->getMock();
            $model->method('find')->willReturn(null);
            (new \ReflectionProperty($storage, 'attachmentModel'))->setValue($storage, $model);
            foreach ([true, false] as $fail) {
                try {
                    $save($fail);
                    self::fail('Expected persistence failure');
                } catch (\RuntimeException $e) {
                    self::assertSame($fail ? 'Injected interruption' : 'Report metadata unavailable.', $e->getMessage());
                }
                self::assertSame(0, $this->db->transDepth);
                self::assertCount(1, glob($directory . '/*'));
                self::assertSame(2, $this->db->table('file_attachments')->where('clinic_id', $this->clinic)->countAllResults());
                self::assertSame('firstsecond', file_get_contents($root . '/' . $first['file_path']));
            }
        } finally {
            $this->db->table('file_attachments')->where('clinic_id', $this->clinic)->delete();
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            if (is_dir($directory)) rmdir($directory);
            if (is_dir($root)) rmdir($root);
        }
    }

    public function testSnapshotDoesNotMixConcurrentChanges(): void
    {
        $this->db->transRollback();
        $writer = \Config\Database::connect('tests', false);
        $stream = fopen('php://memory', 'w+');
        try {
            $chunks = (function () use ($writer) {
                $read = fn() => $this->db->table('patients')->where(['clinic_id'=>$this->clinic, 'id'=>$this->patient])
                    ->get()->getRow('first_name');
                yield $read();
                $writer->table('patients')->where(['clinic_id'=>$this->clinic, 'id'=>$this->patient])
                    ->update(['first_name'=>'Concurrent']);
                yield $read();
            })();
            $method = new \ReflectionMethod(\App\Services\StorageService::class, 'writeReportSnapshot');
            $method->invoke(new \App\Services\StorageService(), $this->db, $stream, $chunks);
            rewind($stream);
            self::assertSame('SyntheticSynthetic', stream_get_contents($stream));
            self::assertSame('Concurrent', $this->db->table('patients')->where('id', $this->patient)->get()->getRow('first_name'));
        } finally {
            fclose($stream);
            $writer->close();
        }
    }

    private function report(string $method, mixed ...$args): mixed
    {
        return $this->localizedReport('en', $method, ...$args);
    }

    private function localizedReport(string $locale, string $method, mixed ...$args): mixed
    {
        $controller = new class extends Reports {
            protected function hasPermission($module, $action) { return false; }
        };
        $request = $this->createStub(\CodeIgniter\HTTP\IncomingRequest::class);
        $request->method('getLocale')->willReturn($locale);
        (new \ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        return (new \ReflectionMethod($controller, $method))->invoke($controller, ...$args);
    }

    public function testCompletePagesFiltersAndParsedExports(): void
    {
        $date = '2026-12-15';
        $period = ['start_date'=>$date, 'end_date'=>$date];
        $rows = [];
        foreach (range(1, 557) as $index) {
            $rows[] = ['clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'appointment_id'=>bin2hex(random_bytes(9)),
                'appointment_date'=>$date, 'appointment_time'=>'10:00', 'appointment_type'=>'consultation',
                'status'=>$index === 1 ? 'confirmed' : 'scheduled', 'notes'=>'Visit '.$index];
        }
        $rows[] = array_replace($rows[0], ['clinic_id'=>$this->otherClinic, 'appointment_id'=>bin2hex(random_bytes(9))]);
        $this->db->table('appointments')->insertBatch($rows);
        $ids = array_column($this->db->table('appointments')->where('clinic_id', $this->clinic)
            ->orderBy('id', 'DESC')->get()->getResultArray(), 'id');
        self::assertCount(557, $ids);
        foreach (['appointments','overview'] as $type) {
            $filters = $period + ['report_type'=>$type];
            $tables = $this->report('buildDetailTables', $type);
            $table = end($tables);
            $all = [];
            foreach ([1=>100,2=>100,3=>100,4=>100,5=>100,99=>57] as $page=>$count) {
                $result = $this->report('detailPage', $table, $filters, $page);
                self::assertCount($count, $result['rows']);
                self::assertSame(557, $result['pagination']['total_rows']);
                array_push($all, ...array_column($result['rows'], 'id'));
            }
            self::assertSame($ids, $all);
            $filtered = $this->report('detailPage', $table, $filters, 1, 10, 'Synthetic Patient', 'confirmed', 'patient_id');
            self::assertSame([end($ids)], array_column($filtered['rows'], 'id'));
        }
        $filters = $period + ['report_type'=>'appointments', 'page'=>2, 'per_page'=>10];
        $stream = fopen('php://temp','w+');
        foreach ($this->report('reportChunks', $filters, $filters, false, 'csv') as $chunk) {
            fwrite($stream, $chunk);
        }
        rewind($stream);
        $parsed = [];
        while (($line = fgetcsv($stream, null, ',', '"', '')) !== false) {
            if (!ctype_digit((string) $line[0])) continue;
            self::assertSame('Synthetic Patient', $line[8]);
            self::assertSame($this->prefix, $line[9]);
            self::assertSame(lang('Studio.type_consultation'), $line[5]);
            $parsed[] = (int) $line[0];
        }
        fclose($stream);
        self::assertSame(array_map('intval', $ids), $parsed);
        $this->db->table('patients')->where('id',$this->patient)->update(['created_at'=>$date.' 10:00:00']);
        self::assertSame(['new'=>1,'returning'=>0], $this->report('getNewVsReturningData', $date, $date));
    }

    public function testReceiptKeysMatchRecognizedLedgerAcrossPages(): void
    {
        $date = '2026-12-15';
        $this->setting('currency', 'ILS');
        $this->db->table('settings')->where(['clinic_id'=>$this->clinic,'setting_key'=>'currency'])
            ->update(['updated_at'=>'2026-12-01 00:00:00']);
        $rows = [];
        foreach (range(1, 254) as $index) {
            $rows[] = ['clinic_id'=>$this->clinic,'transaction_id'=>bin2hex(random_bytes(9)),
                'transaction_type'=>$index === 254 ? 'refund' : 'payment','amount'=>2,'total_amount'=>2,
                'currency'=>'ILS','payment_method'=>'cash','payment_status'=>'paid','transaction_date'=>$date,
                'created_at'=>$index === 253 ? '2026-11-01 00:00:00' : $date.' 09:00:00'];
        }
        $this->db->table('finances')->insertBatch($rows);
        $references = [];
        foreach (["\tils\r\n", 'I LS', 'ÍLS', 'ILS'] as $unit) {
            $references[$unit] = bin2hex(random_bytes(9));
            $this->db->table('finances')->insert(array_replace($rows[0], ['transaction_id'=>$references[$unit]]));
            $this->db->table('activity_logs')->insert([
                'clinic_id'=>$this->clinic, 'entity_type'=>'finance', 'entity_id'=>$this->db->insertID(),
                'action'=>'create', 'user_id'=>$this->actor, 'metadata'=>json_encode(['booked_currency'=>$unit]),
            ]);
        }
        foreach (['invoice'=>'payment', 'expense'=>'refund'] as $kind=>$event) {
            $this->db->table('finances')->insert(array_replace($rows[0], [
                'transaction_type'=>$kind, 'transaction_id'=>bin2hex(random_bytes(9)),
            ]));
            $this->db->table('finance_payments')->insert([
                'finance_id'=>$this->db->insertID(), 'clinic_id'=>$this->clinic, 'amount'=>2, 'type'=>$event,
                'payment_method'=>'cash', 'payment_date'=>$date, 'created_at'=>$rows[0]['created_at'],
                'updated_at'=>$rows[0]['created_at'],
            ]);
        }
        $cash = new FinanceCashReadService($this->db);
        $expected = $cash::filterEvents($cash->ledger($this->clinic, $date, $date)['rows'], '', 'in');
        self::assertCount(259, $expected);
        $incoming = array_column($expected, null, 'reference');
        $canonical = $references['ILS'];
        unset($references['ILS']);
        self::assertSame(2.0, $incoming[$canonical]['signed_amount_base']);
        foreach ($references as $reference) {
            self::assertArrayHasKey($reference, $incoming);
            self::assertNull($incoming[$reference]['signed_amount_base']);
        }
        // The revenue table only includes verified amounts. Analysis preserves all known directions.
        $expected = array_values(array_filter($expected, static fn(array $row) => $row["signed_amount_base"] !== null));
        self::assertCount(255, $expected);
        self::assertNull($cash->comparisonInflow($this->clinic, $date, $date));
        $reader = new FinanceCashReadService($this->db, $this->clinic);
        $queries = 0;
        $count = static function () use (&$queries): void { $queries++; };
        \CodeIgniter\Events\Events::on('DBQuery', $count);
        try {
            $next = $reader->receiptOverview($this->clinic, '2026-12-16', '2027-01-15',
                ['start_date'=>'2026-11-15', 'end_date'=>$date]);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $count);
        }
        self::assertSame(1, $queries);
        self::assertSame(510.0, $next['amount']);
        self::assertSame([], $next['monthly']);
        self::assertNull($next['comparison']);
        self::assertSame(4, $next['excluded']);
        self::assertSame(0, $next['excluded_period']);
        $filters = ['report_type'=>'overview','start_date'=>$date,'end_date'=>$date];
        $table = $this->report('buildDetailTables','overview')[0];
        $actual = [];
        foreach ([1,2,3] as $page) {
            $result = $this->report('detailPage', $table, $filters, $page);
            array_push($actual, ...$result['rows']);
        }
        $recognized = array_column($actual,'transaction_id');
        self::assertContains($canonical, $recognized);
        foreach ($references as $reference) self::assertNotContains($reference, $recognized);
        self::assertSame(array_column($expected,'reference'), $recognized);
        self::assertSame(array_column($expected,'base_currency'), array_column($actual,'base_currency'));
        $overview = $this->report('getOverviewReports', $date, $date);
        self::assertSame(510.0, $overview['summary']['revenue_this_period']);
        foreach (['en', 'ar'] as $locale) {
            $series = $this->localizedReport($locale, 'getOverviewReports', $date, $date)['charts']['monthly_revenue'];
            self::assertSame('2026-12', $series[0]['month_key']);
            self::assertSame(\App\Services\FinanceDocumentSummary::monthLabel($date, $locale), $series[0]['month']);
            $drilled = $this->localizedReport($locale, 'detailPage', $table, $filters, 3, 100, '', $series[0]['month_key']);
            self::assertSame(255, $drilled['pagination']['total_rows']);
            self::assertCount(55, $drilled['rows']);
            self::assertSame($series[0]['month'], $drilled['rows'][0]['month_label']);
            self::assertSame('2026-12', $drilled['rows'][0]['month_key']);
            $prior = $this->localizedReport($locale, 'detailPage', $table, $filters, 1, 100, '', '2026-11');
            self::assertSame(0, $prior['pagination']['total_rows']);
        }
    }
}
