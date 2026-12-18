<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\StagedEvidenceSchema;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/** Captured native catalog only; no SQL connections or business records. */
final class StagedEvidenceForeignMetadataTest extends CIUnitTestCase
{
    private function catalog(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../_support/fixtures/StagedForeignMetadataMariaDB1234.json'), true, 512, JSON_THROW_ON_ERROR)['tables'];
    }

    private function schema(array $catalog, string $prefix = ''): StagedEvidenceSchema
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('prefixTable')->willReturnCallback(static fn(string $table): string => $prefix . $table);
        $db->method('escapeIdentifiers')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');
        $db->method('getDatabase')->willReturn('catalog_fixture');
        $db->expects(self::never())->method('initialize');
        $db->method('query')->willReturnCallback(function (string $sql, ?array $binds = null) use ($catalog) {
            $table = $binds[0] ?? '';
            $rows = [];
            if (str_contains($sql, 'information_schema.TABLES')) {
                $rows = [['ENGINE' => $catalog[$table]['engine']]];
            } elseif (str_contains($sql, 'information_schema.COLUMNS')) {
                $rows = $catalog[$table]['columns'];
            } elseif (preg_match('/^SHOW INDEX FROM `([^`]+)`$/', $sql, $match)) {
                $rows = $catalog[$match[1]]['indexes'];
            } elseif (str_contains($sql, 'information_schema.KEY_COLUMN_USAGE')) {
                self::assertStringNotContainsString('JOIN', $sql);
                self::assertStringContainsString('TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', $sql);
                self::assertStringContainsString('REFERENCED_TABLE_NAME IS NOT NULL', $sql);
                self::assertStringContainsString('ORDER BY ORDINAL_POSITION', $sql);
                self::assertDoesNotMatchRegularExpression('/REFERENCED_TABLE_SCHEMA\s*=/', $sql);
                self::assertSame([$table], $binds);
                self::assertArrayHasKey($table, $catalog);
                $rows = $catalog[$table]['parts'];
            } elseif (str_contains($sql, 'information_schema.REFERENTIAL_CONSTRAINTS')) {
                self::assertStringNotContainsString('JOIN', $sql);
                self::assertStringContainsString('CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=?', $sql);
                self::assertSame([$table], $binds);
                self::assertArrayHasKey($table, $catalog);
                $rows = $catalog[$table]['rules'];
            } elseif (str_contains($sql, 'information_schema.CHECK_CONSTRAINTS')) {
                $rows = $catalog[$table]['checks'];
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

    private function foreignGroups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['CONSTRAINT_NAME']][] = $row;
        }
        ksort($groups);
        return $groups;
    }

    private function rejected(array $catalog, string $table, string $case): void
    {
        try {
            $this->schema($catalog)->verify($table);
            self::fail('Accepted incompatible native metadata: ' . $case);
        } catch (RuntimeException $e) {
            self::assertNotSame('', $e->getMessage(), $case);
        }
    }

    public function testAllThreeNativeStoresHaveExactJoinedRowAndRuleParity(): void
    {
        $catalog = $this->catalog();
        foreach ($catalog as $table => $metadata) {
            $rules = array_column($metadata['rules'], null, 'CONSTRAINT_NAME');
            $split = array_map(static fn(array $part): array => $part + $rules[$part['CONSTRAINT_NAME']], $metadata['parts']);
            self::assertSame($this->foreignGroups($metadata['joined']), $this->foreignGroups($split), $table);
            $this->schema($catalog)->verify($table);
        }
    }

    public function testRuleRowOrderDoesNotChangeCompoundColumnOrder(): void
    {
        $catalog = $this->catalog();
        $table = StagedEvidenceSchema::PAYEES;
        $catalog[$table]['rules'] = array_reverse($catalog[$table]['rules']);
        $this->schema($catalog)->verify($table);
        // The column ordinal sequence inside each foreign key remains mandatory.
        $catalog[$table]['parts'] = array_reverse($catalog[$table]['parts']);
        $this->rejected($catalog, $table, 'reversed compound child/parent column order');
    }

    public function testMissingDuplicateOrphanAndUnexpectedMetadataFailsClosed(): void
    {
        foreach (array_keys($this->catalog()) as $table) {
            foreach (['missing_rule', 'duplicate_rule', 'orphan_rule', 'orphan_part', 'missing_part', 'duplicate_part', 'extra_foreign'] as $case) {
                $catalog = $this->catalog();
                $metadata = &$catalog[$table];
                if ($case === 'missing_rule') array_shift($metadata['rules']);
                if ($case === 'duplicate_rule') $metadata['rules'][] = $metadata['rules'][0];
                if ($case === 'orphan_rule') $metadata['rules'][] = ['CONSTRAINT_NAME' => 'unexpected_rule', 'DELETE_RULE' => 'RESTRICT', 'UPDATE_RULE' => 'RESTRICT'];
                if ($case === 'orphan_part' || $case === 'extra_foreign') {
                    $part = $metadata['parts'][0];
                    $part['CONSTRAINT_NAME'] = 'unexpected_rule';
                    $metadata['parts'][] = $part;
                    if ($case === 'extra_foreign') $metadata['rules'][] = ['CONSTRAINT_NAME' => 'unexpected_rule', 'DELETE_RULE' => 'RESTRICT', 'UPDATE_RULE' => 'RESTRICT'];
                }
                if ($case === 'missing_part') array_shift($metadata['parts']);
                if ($case === 'duplicate_part') $metadata['parts'][] = $metadata['parts'][0];
                unset($metadata);
                $this->rejected($catalog, $table, $table . ':' . $case);
            }
        }
    }

    public function testForeignSchemaParentColumnsAndMutationRulesRemainStrict(): void
    {
        foreach (array_keys($this->catalog()) as $table) {
            foreach (['foreign_schema', 'wrong_parent', 'wrong_child_column', 'wrong_parent_column', 'wrong_delete', 'wrong_update', 'renamed_key'] as $case) {
                $catalog = $this->catalog();
                if ($case === 'foreign_schema') $catalog[$table]['parts'][0]['REFERENCED_TABLE_SCHEMA'] = 'another_schema';
                if ($case === 'wrong_parent') $catalog[$table]['parts'][0]['REFERENCED_TABLE_NAME'] = 'another_parent';
                if ($case === 'wrong_child_column') $catalog[$table]['parts'][0]['COLUMN_NAME'] = 'another_column';
                if ($case === 'wrong_parent_column') $catalog[$table]['parts'][0]['REFERENCED_COLUMN_NAME'] = 'another_column';
                if ($case === 'wrong_delete') $catalog[$table]['rules'][0]['DELETE_RULE'] = 'CASCADE';
                if ($case === 'wrong_update') $catalog[$table]['rules'][0]['UPDATE_RULE'] = 'CASCADE';
                if ($case === 'renamed_key') {
                    $name = $catalog[$table]['rules'][0]['CONSTRAINT_NAME'];
                    $catalog[$table]['rules'][0]['CONSTRAINT_NAME'] = 'renamed_foreign_key';
                    foreach ($catalog[$table]['parts'] as &$part) if ($part['CONSTRAINT_NAME'] === $name) $part['CONSTRAINT_NAME'] = 'renamed_foreign_key';
                    unset($part);
                }
                $this->rejected($catalog, $table, $table . ':' . $case);
            }
        }
    }

    public function testPrefixedOwnersAndParentsUseTheSameScopedReads(): void
    {
        $catalog = [];
        foreach ($this->catalog() as $table => $metadata) {
            foreach (['parts', 'joined'] as $key) {
                foreach ($metadata[$key] as &$row) {
                    $row['CONSTRAINT_NAME'] = 'test_' . $row['CONSTRAINT_NAME'];
                    $row['REFERENCED_TABLE_NAME'] = 'test_' . $row['REFERENCED_TABLE_NAME'];
                }
                unset($row);
            }
            foreach ($metadata['rules'] as &$row) $row['CONSTRAINT_NAME'] = 'test_' . $row['CONSTRAINT_NAME'];
            unset($row);
            foreach ($metadata['checks'] as &$row) if ($row['CONSTRAINT_NAME'] !== 'prior_schedule') $row['CONSTRAINT_NAME'] = 'test_' . $row['CONSTRAINT_NAME'];
            unset($row);
            $catalog['test_' . $table] = $metadata;
        }
        foreach (array_keys($this->catalog()) as $table) $this->schema($catalog, 'test_')->verify($table);
    }
}
