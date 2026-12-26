<?php

namespace Tests\unit;

use App\Services\FinanceSettlementConflict;
use App\Services\FinanceSettlementRequestService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Test\CIUnitTestCase;

final class FinanceSettlementRequestSchemaTest extends CIUnitTestCase
{
    private const REQUIRED_TABLES = [
        'finance_settlement_requests',
        'finances',
        'finance_payments',
        'provider_payouts',
        'provider_payout_payments',
        'activity_logs',
    ];

    private function mockResult(array $rows): ResultInterface
    {
        $result = $this->createMock(ResultInterface::class);
        $result->method('getResultArray')->willReturn($rows);
        return $result;
    }

    private function validColumns(): array
    {
        return [
            ['COLUMN_NAME' => 'id', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'bigint unsigned', 'CHARACTER_MAXIMUM_LENGTH' => null, 'EXTRA' => 'auto_increment', 'COLUMN_KEY' => 'PRI'],
            ['COLUMN_NAME' => 'clinic_id', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'int unsigned', 'CHARACTER_MAXIMUM_LENGTH' => null, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'actor_id', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'int(10) unsigned', 'CHARACTER_MAXIMUM_LENGTH' => null, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'operation', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'varchar(32)', 'CHARACTER_MAXIMUM_LENGTH' => 32, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'target_hash', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'char(64)', 'CHARACTER_MAXIMUM_LENGTH' => 64, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'request_key', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'varchar(191)', 'CHARACTER_MAXIMUM_LENGTH' => 191, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'input_hash', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'char(64)', 'CHARACTER_MAXIMUM_LENGTH' => 64, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'expected_revision', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'char(64)', 'CHARACTER_MAXIMUM_LENGTH' => 64, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'created_at', 'IS_NULLABLE' => 'NO', 'COLUMN_TYPE' => 'datetime', 'CHARACTER_MAXIMUM_LENGTH' => null, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'result_json', 'IS_NULLABLE' => 'YES', 'COLUMN_TYPE' => 'longtext', 'CHARACTER_MAXIMUM_LENGTH' => 4294967295, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'terms_hash', 'IS_NULLABLE' => 'YES', 'COLUMN_TYPE' => 'char(64)', 'CHARACTER_MAXIMUM_LENGTH' => 64, 'EXTRA' => '', 'COLUMN_KEY' => ''],
            ['COLUMN_NAME' => 'completed_at', 'IS_NULLABLE' => 'YES', 'COLUMN_TYPE' => 'datetime', 'CHARACTER_MAXIMUM_LENGTH' => null, 'EXTRA' => '', 'COLUMN_KEY' => ''],
        ];
    }

    private function validIndex(): array
    {
        return [
            ['COLUMN_NAME' => 'clinic_id', 'NON_UNIQUE' => 0, 'SUB_PART' => null],
            ['COLUMN_NAME' => 'request_key', 'NON_UNIQUE' => 0, 'SUB_PART' => null],
        ];
    }

    private function validEngines(string $prefix = ''): array
    {
        return array_map(
            static fn (string $table): array => ['TABLE_NAME' => $prefix . $table, 'ENGINE' => 'InnoDB'],
            self::REQUIRED_TABLES
        );
    }

    private function buildDb(array $engineRows, string $prefix, array &$queries): BaseConnection
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('prefixTable')->willReturnCallback(static fn (string $name): string => $prefix . $name);
        $db->method('query')->willReturnCallback(function (string $sql, $binds = null) use ($engineRows, &$queries): ResultInterface {
            $queries[] = ['sql' => $sql, 'binds' => $binds];
            if (str_contains($sql, 'information_schema.TABLES')) {
                return $this->mockResult($engineRows);
            }
            if (str_contains($sql, 'information_schema.COLUMNS')) {
                return $this->mockResult($this->validColumns());
            }
            if (str_contains($sql, 'information_schema.STATISTICS')) {
                return $this->mockResult($this->validIndex());
            }
            $this->fail('Unexpected query: ' . $sql);
        });
        return $db;
    }

    private function assertRejected(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected FinanceSettlementConflict(SETTLEMENT_SCHEMA_REQUIRED, 503).');
        } catch (FinanceSettlementConflict $e) {
            $this->assertSame('SETTLEMENT_SCHEMA_REQUIRED', $e->reason);
            $this->assertSame(503, $e->httpStatus);
        }
    }

    public function testBatchesAllSixPrefixedEngineChecksOnceAndCaches(): void
    {
        $queries = [];
        $prefix = 'saas_';
        $db = $this->buildDb($this->validEngines($prefix), $prefix, $queries);
        $service = new FinanceSettlementRequestService($db);

        $service->requireSchema();
        $service->requireSchema();

        $this->assertCount(3, $queries);
        $engineQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains($q['sql'], 'information_schema.TABLES')
        ));
        $this->assertCount(1, $engineQueries);
        $this->assertStringContainsString('TABLE_SCHEMA=DATABASE()', $engineQueries[0]['sql']);
        $this->assertSame(
            array_map(static fn (string $t): string => $prefix . $t, self::REQUIRED_TABLES),
            $engineQueries[0]['binds']
        );
        $this->assertSame([$prefix . 'finance_settlement_requests'], $queries[1]['binds']);
        $this->assertSame([$prefix . 'finance_settlement_requests', 'uq_settlement_clinic_request'], $queries[2]['binds']);
    }

    public function testKeyedCreationCannotFallBackToUnprotectedWritesWhenStorageIsMissing(): void
    {
        $queries = [];
        $db = $this->buildDb(array_slice($this->validEngines(), 1), '', $queries);
        $db->method('__get')->with('transDepth')->willReturn(1);
        $db->method('transStatus')->willReturn(true);
        $db->expects(self::never())->method('table');
        $service = new FinanceSettlementRequestService($db);
        $this->assertRejected(static fn () => $service->claimCreation(7, 9, [
            'transaction_type' => 'payment', 'request_key' => str_repeat('a', 48),
        ]));
        self::assertCount(1, $queries);
        self::assertNull($service->claimCreation(7, 9, ['transaction_type' => 'payment']));
    }

    public function testRejectsAnyMissingRequiredTable(): void
    {
        foreach (self::REQUIRED_TABLES as $missing) {
            $rows = array_values(array_filter(
                $this->validEngines('p_'),
                static fn (array $r): bool => $r['TABLE_NAME'] !== 'p_' . $missing
            ));
            $queries = [];
            $service = new FinanceSettlementRequestService($this->buildDb($rows, 'p_', $queries));
            $this->assertRejected(static fn () => $service->requireSchema());
            $this->assertCount(1, $queries);
        }
    }

    public function testRejectsWrongOrNullEngineOnAnyTable(): void
    {
        foreach (['MyISAM', 'MEMORY', '', null] as $badEngine) {
            foreach (self::REQUIRED_TABLES as $target) {
                $rows = $this->validEngines('');
                foreach ($rows as &$row) {
                    if ($row['TABLE_NAME'] === $target) {
                        $row['ENGINE'] = $badEngine;
                    }
                }
                unset($row);
                $queries = [];
                $service = new FinanceSettlementRequestService($this->buildDb($rows, '', $queries));
                $this->assertRejected(static fn () => $service->requireSchema());
                $this->assertCount(1, $queries);
            }
        }
    }

    public function testRejectsDuplicateAndMismatchedTableNames(): void
    {
        $dup = $this->validEngines('');
        $dup[] = ['TABLE_NAME' => 'finances', 'ENGINE' => 'InnoDB'];
        $queries = [];
        $service = new FinanceSettlementRequestService($this->buildDb($dup, '', $queries));
        $this->assertRejected(static fn () => $service->requireSchema());

        $wrongCase = $this->validEngines('');
        $wrongCase[1]['TABLE_NAME'] = 'FINANCES';
        $queries = [];
        $service = new FinanceSettlementRequestService($this->buildDb($wrongCase, '', $queries));
        $this->assertRejected(static fn () => $service->requireSchema());

        $foreign = $this->validEngines('saas_');
        $foreign[0]['TABLE_NAME'] = 'other_finance_settlement_requests';
        $queries = [];
        $service = new FinanceSettlementRequestService($this->buildDb($foreign, 'saas_', $queries));
        $this->assertRejected(static fn () => $service->requireSchema());
    }
}
