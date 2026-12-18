<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\Migrations\AllowNonStaffContractActivityActor;
use CodeIgniter\Database\{BaseConnection, BaseResult};
use CodeIgniter\Test\CIUnitTestCase;

require_once __DIR__ . '/../../app/Database/Migrations/2026-12-02-233000_AllowNonStaffContractActivityActor.php';

/** Catalog/DDL mocks only: this file never connects to SQL or executes a migration. */
final class ContractActivityActorMigrationTest extends CIUnitTestCase
{
    private function harness(string $type = 'int(11) unsigned', bool $hasKey = true, bool $nullable = false, bool $loseKey = false): array
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('__get')->willReturnCallback(static fn ($key) => $key === 'DBDriver' ? 'MySQLi' : ($key === 'transDepth' ? 0 : null));
        $db->method('transStatus')->willReturn(true);
        $db->method('getDatabase')->willReturn('synthetic');
        $db->method('prefixTable')->willReturnArgument(0);
        $db->method('escapeIdentifiers')->willReturnArgument(0);
        $db->method('escape')->willReturn("'User who performed the action'");
        $alter = new \ArrayObject();
        $changed = false;
        $db->method('query')->willReturnCallback(function (string $sql, ?array $args = null) use ($alter, &$changed, $type, $hasKey, $nullable, $loseKey) {
            if (str_starts_with($sql, 'ALTER TABLE')) {
                $alter[] = $sql;
                $changed = true;
                return true;
            }
            if (str_contains($sql, 'information_schema.TABLES')) {
                $rows = [['ENGINE' => 'InnoDB']];
            } elseif (str_contains($sql, 'information_schema.COLUMNS')) {
                $rows = [['COLUMN_NAME' => 'user_id', 'COLUMN_TYPE' => $type,
                    'IS_NULLABLE' => $nullable || $changed ? 'YES' : 'NO', 'COLUMN_DEFAULT' => $changed ? 'NULL' : null,
                    'EXTRA' => '', 'COLUMN_COMMENT' => 'User who performed the action',
                    'CHARACTER_SET_NAME' => null, 'COLLATION_NAME' => null]];
            } elseif (str_contains($sql, 'KEY_COLUMN_USAGE')) {
                $rows = $hasKey && !($changed && $loseKey) ? [['CONSTRAINT_NAME' => 'activity_logs_user_id_foreign',
                    'COLUMN_NAME' => 'user_id', 'ORDINAL_POSITION' => 1, 'REFERENCED_TABLE_SCHEMA' => 'synthetic', 'REFERENCED_TABLE_NAME' => 'users',
                    'REFERENCED_COLUMN_NAME' => 'id', 'UPDATE_RULE' => 'CASCADE', 'DELETE_RULE' => 'CASCADE']] : [];
            } else {
                self::assertSame('SHOW INDEX FROM activity_logs', $sql);
                $rows = [['Key_name' => 'user_id', 'Column_name' => 'user_id', 'Seq_in_index' => 1,
                    'Non_unique' => 1, 'Null' => $changed ? 'YES' : '', 'Cardinality' => $changed ? 3 : 2]];
            }
            $result = $this->createMock(BaseResult::class);
            $result->method('getResultArray')->willReturn($rows);
            return $result;
        });
        $migration = (new \ReflectionClass(AllowNonStaffContractActivityActor::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($migration, 'db'))->setValue($migration, $db);
        return [$migration, $alter];
    }

    public function testOnlyNullableColumnAlterIsEmittedWithActualUnsignedTypeAndComment(): void
    {
        [$migration, $alter] = $this->harness();
        $migration->up();
        self::assertSame(["ALTER TABLE activity_logs MODIFY COLUMN `user_id` int(11) unsigned NULL DEFAULT NULL COMMENT 'User who performed the action'"], $alter->getArrayCopy());
    }

    public function testUnexpectedCatalogRefusesAnyAlter(): void
    {
        foreach ([['int(11)', true], ['bigint unsigned', true]] as [$type, $key]) {
            [$migration, $alter] = $this->harness($type, $key);
            try { $migration->up(); self::fail('Unexpected catalog accepted.'); }
            catch (\RuntimeException $e) { self::assertStringContainsString('no DDL performed', $e->getMessage()); }
            self::assertCount(0, $alter);
        }
    }

    public function testAlreadyNullableCatalogIsAcceptedWithoutAlter(): void
    {
        [$migration, $alter] = $this->harness(nullable: true);
        $migration->up();
        self::assertCount(0, $alter);
    }

    public function testCapturedProductionWithoutActorForeignKeyIsPreserved(): void
    {
        [$migration, $alter] = $this->harness('int(10) unsigned', false);
        $migration->up();
        self::assertCount(1, $alter);
        self::assertStringContainsString('int(10) unsigned NULL', $alter[0]);
    }

    public function testMissingForeignKeyAfterAlterRequiresReconciliation(): void
    {
        [$migration] = $this->harness(loseKey: true);
        $this->expectExceptionMessage('preservation mismatch');
        $migration->up();
    }

    public function testDownRefusesAttributionDestruction(): void
    {
        [$migration, $alter] = $this->harness();
        try { $migration->down(); self::fail(); }
        catch (\RuntimeException $e) { self::assertStringStartsWith('Forward-only:', $e->getMessage()); }
        self::assertCount(0, $alter);
    }

    public function testCallerTransactionCannotBeImplicitlyCommittedByDdl(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('__get')->willReturnCallback(static fn ($key) => $key === 'DBDriver' ? 'MySQLi' : 1);
        $db->expects(self::never())->method('query');
        $migration = (new \ReflectionClass(AllowNonStaffContractActivityActor::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($migration, 'db'))->setValue($migration, $db);
        $this->expectExceptionMessage('healthy standalone');
        $migration->up();
    }
}
