<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\StagedEvidenceSchema;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/** Database-free native catalog regressions; no SQL target or customer records. */
final class StagedEvidenceParentCompatibilityTest extends CIUnitTestCase
{
    private function catalog(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../_support/fixtures/StagedParentMetadataMariaDB1234.json'), true, 512, JSON_THROW_ON_ERROR)['tables'];
    }

    private function schema(array $catalog): StagedEvidenceSchema
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('prefixTable')->willReturnArgument(0);
        $db->method('escapeIdentifiers')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');
        $db->method('getDatabase')->willReturn('catalog_fixture');
        $db->expects(self::never())->method('initialize');
        $db->method('query')->willReturnCallback(function (string $sql, ?array $binds = null) use ($catalog) {
            $table = $binds[0] ?? '';
            $rows = [];
            if (str_contains($sql, 'information_schema.TABLES')) {
                $rows = isset($catalog[$table]) ? [['ENGINE' => $catalog[$table]['engine']]] : [];
            } elseif (str_contains($sql, 'information_schema.COLUMNS')) {
                $rows = $catalog[$table]['columns'] ?? [];
            } elseif (preg_match('/^SHOW INDEX FROM `([^`]+)`$/', $sql, $m)) {
                $rows = $catalog[$m[1]]['indexes'] ?? [];
            } else {
                self::fail('Unexpected query: ' . $sql);
            }
            $result = $this->createMock(BaseResult::class);
            $result->method('getResultArray')->willReturn($rows);
            $result->method('getRow')->willReturnCallback(static fn($field) => $rows[0][$field] ?? null);
            return $result;
        });
        return new StagedEvidenceSchema($db);
    }

    private function index(string $name, array $fields): array
    {
        return array_map(static fn(string $field, int $i): array => [
            'Key_name' => $name, 'Column_name' => $field, 'Seq_in_index' => $i + 1,
            'Non_unique' => 0, 'Sub_part' => null, 'Index_type' => 'BTREE',
            'Collation' => 'A', 'Ignored' => 'NO',
        ], $fields, array_keys($fields));
    }

    private function changeColumn(array &$catalog, string $table, string $column, array $changes): void
    {
        foreach ($catalog[$table]['columns'] as &$row) {
            if ($row['COLUMN_NAME'] === $column) {
                $row = array_replace($row, $changes);
                return;
            }
        }
        self::fail('Fixture column missing');
    }

    private function rejected(callable $operation, string $case): void
    {
        try {
            $operation();
            self::fail('Accepted incompatible metadata: ' . $case);
        } catch (RuntimeException $e) {
            self::assertNotSame('', $e->getMessage(), $case);
        }
    }

    public function testAllRequiredNativeParentsAndHistoricalNullableFinanceAreCompatible(): void
    {
        foreach (['NO', 'YES'] as $nullable) {
            $catalog = $this->catalog();
            $this->changeColumn($catalog, 'finances', 'clinic_id', ['IS_NULLABLE' => $nullable]);
            $schema = $this->schema($catalog);
            self::assertTrue($schema->parentIndex('clinics'));
            self::assertFalse($schema->parentIndex('finances', 'uq_finance_employee_parent'));
            self::assertFalse($schema->parentIndex('appointments', 'uq_amendment_appointment_parent'));
            foreach (['finances' => 'uq_finance_employee_parent', 'appointments' => 'uq_amendment_appointment_parent'] as $table => $name) {
                $catalog[$table]['indexes'] = array_merge($catalog[$table]['indexes'], $this->index($name, ['clinic_id', 'id']));
                self::assertTrue($this->schema($catalog)->parentIndex($table, $name));
            }
        }
    }

    public function testFinanceCompatibilityRejectsMissingMalformedAndWrongTypes(): void
    {
        foreach ([['COLUMN_TYPE' => 'int(11)'], ['COLUMN_TYPE' => 'bigint(20) unsigned'], ['COLUMN_TYPE' => 'varchar(10)'],
            ['COLUMN_TYPE' => ''], ['IS_NULLABLE' => null], ['IS_NULLABLE' => ''], ['IS_NULLABLE' => 'MAYBE'], ['IS_NULLABLE' => 'no']] as $change) {
            $catalog = $this->catalog();
            $this->changeColumn($catalog, 'finances', 'clinic_id', $change);
            $this->rejected(fn() => $this->schema($catalog)->parentIndex('finances', 'uq_finance_employee_parent'), json_encode($change));
        }
        $catalog = $this->catalog();
        $catalog['finances']['columns'] = array_values(array_filter($catalog['finances']['columns'], static fn(array $r): bool => $r['COLUMN_NAME'] !== 'clinic_id'));
        $this->rejected(fn() => $this->schema($catalog)->parentIndex('finances', 'uq_finance_employee_parent'), 'missing clinic_id');
    }

    public function testOtherParentRequirementsRemainStrict(): void
    {
        foreach ([['clinics', 'id', ['COLUMN_TYPE' => 'int(11)']], ['finances', 'id', ['COLUMN_TYPE' => 'int(10) unsigned']],
            ['appointments', 'clinic_id', ['IS_NULLABLE' => 'YES']], ['appointments', 'duration', ['COLUMN_TYPE' => 'bigint(20)']],
            ['appointments', 'provider_user_id', ['COLUMN_TYPE' => 'int(11)']], ['appointments', 'room_id', ['IS_NULLABLE' => 'NO']],
            ['appointments', 'appointment_date', ['IS_NULLABLE' => null]]] as [$table, $column, $change]) {
            $catalog = $this->catalog();
            $this->changeColumn($catalog, $table, $column, $change);
            $this->rejected(fn() => $this->schema($catalog)->parentIndex($table, $table === 'clinics' ? '' : 'required_parent'), $table . '.' . $column);
        }
        $catalog = $this->catalog();
        $catalog['finances']['engine'] = 'MyISAM';
        $this->rejected(fn() => $this->schema($catalog)->parentIndex('finances', 'required_parent'), 'nontransactional engine');
    }

    public function testTenantParentIndexCannotBeReorderedNonuniquePartialOrIgnored(): void
    {
        foreach (['order', 'nonunique', 'prefix', 'ignored', 'missing_primary'] as $case) {
            $catalog = $this->catalog();
            $parts = $this->index('uq_finance_employee_parent', $case === 'order' ? ['id', 'clinic_id'] : ['clinic_id', 'id']);
            if ($case === 'nonunique') $parts[0]['Non_unique'] = 1;
            if ($case === 'prefix') $parts[0]['Sub_part'] = 1;
            if ($case === 'ignored') $parts[0]['Ignored'] = 'YES';
            if ($case === 'missing_primary') $catalog['finances']['indexes'] = [];
            $catalog['finances']['indexes'] = array_merge($catalog['finances']['indexes'], $parts);
            $this->rejected(fn() => $this->schema($catalog)->parentIndex('finances', 'uq_finance_employee_parent'), $case);
        }
    }
}
