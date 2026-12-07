<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ClinicRoomSchema;
use App\Services\ProviderDirectoryService;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use CodeIgniter\Test\CIUnitTestCase;
use DomainException;
use RuntimeException;

/**
 * DB-free captured-catalog, preflight, booking-context, and view-fallback tests for v2 metadata optimization.
 * Never opens SQL, HTTP, or real database targets.
 */
final class MetadataV2PreflightAndBookingContextTest extends CIUnitTestCase
{
    private function columnRow(string $name, array $definition, bool $identity = false): array
    {
        return [
            'COLUMN_NAME' => $name,
            'COLUMN_TYPE' => $definition[0],
            'IS_NULLABLE' => $definition[1] ? 'YES' : 'NO',
            'COLUMN_DEFAULT' => $definition[2],
            'EXTRA' => $identity ? 'auto_increment' : '',
        ];
    }

    private function indexRows(string $name, array $columns, bool $unique): array
    {
        $rows = [];
        foreach ($columns as $i => $column) {
            $rows[] = [
                'Key_name' => $name,
                'Seq_in_index' => $i + 1,
                'Column_name' => $column,
                'Non_unique' => $unique ? 0 : 1,
                'Sub_part' => null,
                'Index_type' => 'BTREE',
                'Collation' => 'A',
                'Ignored' => 'NO',
                'Visible' => 'YES',
            ];
        }
        return $rows;
    }

    private function baseTablesCatalog(string $prefix = ''): array
    {
        $cClinics = $prefix . 'clinics';
        $cAppts = $prefix . 'appointments';
        $cRooms = $prefix . 'clinic_rooms';

        $tables = [
            $cClinics => 'InnoDB',
            $cAppts => 'InnoDB',
            $cRooms => 'InnoDB',
        ];

        $columns = [
            $cClinics => [
                'id' => $this->columnRow('id', ['int unsigned', false, null], true),
            ],
            $cAppts => [
                'id' => $this->columnRow('id', ['int unsigned', false, null], true),
                'clinic_id' => $this->columnRow('clinic_id', ['int unsigned', false, null]),
                'appointment_date' => $this->columnRow('appointment_date', ['date', false, null]),
                'status' => $this->columnRow('status', ['varchar(20)', false, null]),
            ],
            $cRooms => [],
        ];
        foreach (ClinicRoomSchema::APPOINTMENT_COLUMNS as $name => $def) {
            $columns[$cAppts][$name] = $this->columnRow($name, $def);
        }
        foreach (ClinicRoomSchema::ROOM_COLUMNS as $name => $def) {
            $columns[$cRooms][$name] = $this->columnRow($name, $def, $name === 'id');
        }

        $indexes = [
            $cClinics => $this->indexRows('PRIMARY', ['id'], true),
            $cAppts => array_merge(
                $this->indexRows('PRIMARY', ['id'], true),
                $this->indexRows(ClinicRoomSchema::INDEX, ['clinic_id', 'room_id', 'appointment_date', 'status'], false)
            ),
            $cRooms => array_merge(
                $this->indexRows('PRIMARY', ['id'], true),
                $this->indexRows(ClinicRoomSchema::ROOM_INDEX, ['clinic_id', 'is_active', 'id'], false)
            ),
        ];

        $constraints = [
            $cClinics => ['PRIMARY KEY'],
            $cAppts => ['PRIMARY KEY'],
            $cRooms => ['PRIMARY KEY'],
        ];

        return compact('tables', 'columns', 'indexes', 'constraints');
    }

    /**
     * Build a mock BaseConnection serving captured information_schema + SHOW INDEX replies.
     *
     * @return array{0: BaseConnection, 1: \ArrayObject}
     */
    private function capturedCatalogDb(array $fixture, string $prefix = '', ?callable $onQuery = null): array
    {
        $log = new \ArrayObject();
        $db = $this->createMock(BaseConnection::class);
        $db->method('prefixTable')->willReturnCallback(static fn(string $table): string => $prefix . $table);
        $db->method('escapeIdentifiers')->willReturnCallback(static fn(string $id): string => '`' . $id . '`');
        $db->method('resetDataCache')->willReturnCallback(function () use ($log, $db): BaseConnection {
            $log[] = ['method' => 'resetDataCache'];
            return $db;
        });
        $db->expects(self::never())->method('tableExists');
        $db->expects(self::never())->method('fieldExists');

        $db->method('query')->willReturnCallback(function (string $sql, array $binds = []) use (&$fixture, $log, $onQuery) {
            $log[] = ['method' => 'query', 'sql' => $sql, 'binds' => $binds];
            if ($onQuery !== null) {
                $override = $onQuery($sql, $binds, $fixture);
                if ($override === false) {
                    return false;
                }
                if ($override instanceof BaseResult) {
                    return $override;
                }
            }

            $rows = [];
            if (str_contains($sql, 'information_schema.TABLES')) {
                foreach ($binds as $name) {
                    if (array_key_exists($name, $fixture['tables'])) {
                        $rows[] = ['TABLE_NAME' => $name, 'ENGINE' => $fixture['tables'][$name]];
                    }
                }
            } elseif (str_contains($sql, 'information_schema.COLUMNS')) {
                foreach ($binds as $name) {
                    foreach ($fixture['columns'][$name] ?? [] as $colRow) {
                        $rows[] = ['TABLE_NAME' => $name] + $colRow;
                    }
                }
            } elseif (str_contains($sql, 'information_schema.TABLE_CONSTRAINTS')) {
                foreach ($binds as $name) {
                    foreach ($fixture['constraints'][$name] ?? [] as $type) {
                        $rows[] = ['TABLE_NAME' => $name, 'CONSTRAINT_TYPE' => $type];
                    }
                }
            } elseif (preg_match('/^SHOW INDEX FROM `([^`]+)`$/', $sql, $m) === 1) {
                $rows = $fixture['indexes'][$m[1]] ?? [];
            }

            $res = $this->createMock(BaseResult::class);
            $res->method('getResultArray')->willReturn($rows);
            return $res;
        });

        return [$db, $log];
    }

    public function testPreflightExecutesSixBatchedQueriesWithEmptyAndNonEmptyPrefix(): void
    {
        foreach (['', 'ds_'] as $prefix) {
            $fixture = $this->baseTablesCatalog($prefix);
            [$db, $log] = $this->capturedCatalogDb($fixture, $prefix);

            $schema = new ClinicRoomSchema($db);
            $state = $schema->preflight();
            self::assertSame([
                'room_id' => true,
                'room_name_snapshot' => true,
                'indexed' => true,
                'rooms' => true,
            ], $state);

            $events = $log->getArrayCopy();
            self::assertSame('resetDataCache', $events[0]['method']);
            $queries = array_values(array_filter($events, static fn(array $e): bool => $e['method'] === 'query'));
            self::assertCount(6, $queries, 'Expected exactly 3 information_schema + 3 SHOW INDEX queries.');

            $expectedBinds = [$prefix . 'clinics', $prefix . 'appointments', $prefix . 'clinic_rooms'];
            self::assertStringContainsString('information_schema.TABLES', $queries[0]['sql']);
            self::assertSame($expectedBinds, $queries[0]['binds']);
            self::assertStringContainsString('information_schema.COLUMNS', $queries[1]['sql']);
            self::assertSame($expectedBinds, $queries[1]['binds']);
            self::assertStringContainsString('information_schema.TABLE_CONSTRAINTS', $queries[2]['sql']);
            self::assertSame($expectedBinds, $queries[2]['binds']);

            self::assertSame('SHOW INDEX FROM `' . $prefix . 'clinics`', $queries[3]['sql']);
            self::assertSame('SHOW INDEX FROM `' . $prefix . 'appointments`', $queries[4]['sql']);
            self::assertSame('SHOW INDEX FROM `' . $prefix . 'clinic_rooms`', $queries[5]['sql']);
            self::assertTrue((new ClinicRoomSchema($db))->isReady());
        }
    }

    public function testPreflightFailsFastOnMissingParentWithoutQueryingColumnsConstraintsOrIndexes(): void
    {
        foreach (['clinics', 'appointments'] as $missingParent) {
            foreach (['', 'ds_'] as $prefix) {
                $fixture = $this->baseTablesCatalog($prefix);
                unset($fixture['tables'][$prefix . $missingParent]);
                [$db, $log] = $this->capturedCatalogDb($fixture, $prefix);

                $schema = new ClinicRoomSchema($db);
                try {
                    $schema->preflight();
                    self::fail("Missing parent {$missingParent} must throw.");
                } catch (RuntimeException $e) {
                    self::assertSame('Room schema parent missing.', $e->getMessage());
                }

                $queries = array_values(array_filter($log->getArrayCopy(), static fn(array $e): bool => $e['method'] === 'query'));
                self::assertCount(1, $queries, 'Parent check must fail fast after TABLES query.');
                self::assertStringContainsString('information_schema.TABLES', $queries[0]['sql']);
                self::assertFalse($schema->isReady());
            }
        }
    }

    public function testPreflightSkipsShowIndexWhenClinicRoomsMissingAndReportsPartialState(): void
    {
        $fixture = $this->baseTablesCatalog('ds_');
        unset($fixture['tables']['ds_clinic_rooms'], $fixture['columns']['ds_clinic_rooms'], $fixture['indexes']['ds_clinic_rooms'], $fixture['constraints']['ds_clinic_rooms']);
        unset($fixture['columns']['ds_appointments']['room_name_snapshot']);
        $fixture['indexes']['ds_appointments'] = $this->indexRows('PRIMARY', ['id'], true);

        [$db, $log] = $this->capturedCatalogDb($fixture, 'ds_');
        $schema = new ClinicRoomSchema($db);
        $state = $schema->preflight();

        self::assertSame([
            'room_id' => true,
            'room_name_snapshot' => false,
            'indexed' => false,
            'rooms' => false,
        ], $state);

        $queries = array_values(array_filter($log->getArrayCopy(), static fn(array $e): bool => $e['method'] === 'query'));
        self::assertCount(5, $queries, 'Missing clinic_rooms must issue 3 information_schema + 2 SHOW INDEX queries.');
        self::assertSame('SHOW INDEX FROM `ds_clinics`', $queries[3]['sql']);
        self::assertSame('SHOW INDEX FROM `ds_appointments`', $queries[4]['sql']);
        self::assertFalse($schema->isReady());
    }

    public function testPreflightRejectsAllNegativeFieldIndexEngineConstraintAndQueryErrors(): void
    {
        $mutations = [
            'rooms_myisam_engine' => static function (array &$f): void {
                $f['tables']['ds_clinic_rooms'] = 'MyISAM';
            },
            'rooms_view_null_engine' => static function (array &$f): void {
                $f['tables']['ds_clinic_rooms'] = null;
            },
            'appointments_myisam_engine' => static function (array &$f): void {
                $f['tables']['ds_appointments'] = 'MyISAM';
            },
            'clinics_myisam_engine' => static function (array &$f): void {
                $f['tables']['ds_clinics'] = 'MyISAM';
            },
            'clinics_id_bigint' => static function (array &$f): void {
                $f['columns']['ds_clinics']['id']['COLUMN_TYPE'] = 'bigint unsigned';
            },
            'appointments_clinic_id_nullable' => static function (array &$f): void {
                $f['columns']['ds_appointments']['clinic_id']['IS_NULLABLE'] = 'YES';
            },
            'appointments_date_varchar' => static function (array &$f): void {
                $f['columns']['ds_appointments']['appointment_date']['COLUMN_TYPE'] = 'varchar(20)';
            },
            'appointments_status_missing' => static function (array &$f): void {
                unset($f['columns']['ds_appointments']['status']);
            },
            'appointments_room_id_not_nullable' => static function (array &$f): void {
                $f['columns']['ds_appointments']['room_id']['IS_NULLABLE'] = 'NO';
            },
            'appointments_room_snapshot_wrong_len' => static function (array &$f): void {
                $f['columns']['ds_appointments']['room_name_snapshot']['COLUMN_TYPE'] = 'varchar(50)';
            },
            'rooms_extra_column' => static function (array &$f): void {
                $f['columns']['ds_clinic_rooms']['extra_col'] = ['COLUMN_NAME' => 'extra_col', 'COLUMN_TYPE' => 'int', 'IS_NULLABLE' => 'YES', 'COLUMN_DEFAULT' => null, 'EXTRA' => ''];
            },
            'rooms_missing_name_column' => static function (array &$f): void {
                unset($f['columns']['ds_clinic_rooms']['name']);
            },
            'rooms_wrong_default_is_active' => static function (array &$f): void {
                $f['columns']['ds_clinic_rooms']['is_active']['COLUMN_DEFAULT'] = '0';
            },
            'rooms_missing_auto_increment' => static function (array &$f): void {
                $f['columns']['ds_clinic_rooms']['id']['EXTRA'] = '';
            },
            'appointments_index_wrong_columns' => static function (array &$f): void {
                $f['indexes']['ds_appointments'][1]['Column_name'] = 'room_id';
            },
            'appointments_index_ignored_mariadb' => static function (array &$f): void {
                $f['indexes']['ds_appointments'][1]['Ignored'] = 'YES';
            },
            'appointments_index_invisible_mysql8' => static function (array &$f): void {
                $f['indexes']['ds_appointments'][1]['Visible'] = 'NO';
            },
            'rooms_index_missing' => static function (array &$f): void {
                $f['indexes']['ds_clinic_rooms'] = array_values(array_filter(
                    $f['indexes']['ds_clinic_rooms'],
                    static fn(array $r): bool => $r['Key_name'] !== ClinicRoomSchema::ROOM_INDEX
                ));
            },
            'rooms_index_ignored_mariadb' => static function (array &$f): void {
                $f['indexes']['ds_clinic_rooms'][1]['Ignored'] = 'YES';
            },
            'rooms_index_invisible_mysql8' => static function (array &$f): void {
                $f['indexes']['ds_clinic_rooms'][1]['Visible'] = 'NO';
            },
            'rooms_index_subpart' => static function (array &$f): void {
                $f['indexes']['ds_clinic_rooms'][1]['Sub_part'] = '10';
            },
            'rooms_index_hash_type' => static function (array &$f): void {
                $f['indexes']['ds_clinic_rooms'][1]['Index_type'] = 'HASH';
            },
            'rooms_unexpected_unique_index' => static function (array &$f): void {
                $f['indexes']['ds_clinic_rooms'][] = [
                    'Key_name' => 'uk_clinic_room_name',
                    'Seq_in_index' => 1,
                    'Column_name' => 'name',
                    'Non_unique' => 0,
                    'Sub_part' => null,
                    'Index_type' => 'BTREE',
                    'Collation' => 'A',
                    'Ignored' => 'NO',
                    'Visible' => 'YES',
                ];
            },
            'rooms_foreign_key_constraint' => static function (array &$f): void {
                $f['constraints']['ds_clinic_rooms'][] = 'FOREIGN KEY';
            },
            'rooms_check_constraint' => static function (array &$f): void {
                $f['constraints']['ds_clinic_rooms'][] = 'CHECK';
            },
        ];

        foreach ($mutations as $name => $mutate) {
            $fixture = $this->baseTablesCatalog('ds_');
            $mutate($fixture);
            [$db] = $this->capturedCatalogDb($fixture, 'ds_');
            $schema = new ClinicRoomSchema($db);
            try {
                $schema->preflight();
                self::fail("Case '{$name}' must fail preflight.");
            } catch (RuntimeException $e) {
                self::assertNotSame('', $e->getMessage(), $name);
            }
            self::assertFalse($schema->isReady(), "Case '{$name}' must report isReady() === false.");
        }

        // Query returning false or throwing must throw on preflight() and return false on isReady()
        foreach (['TABLES', 'COLUMNS', 'TABLE_CONSTRAINTS', 'SHOW INDEX FROM `ds_clinic_rooms`'] as $failNeedle) {
            $fixture = $this->baseTablesCatalog('ds_');
            [$db] = $this->capturedCatalogDb($fixture, 'ds_', static fn(string $sql) => str_contains($sql, $failNeedle) ? false : null);
            $schema = new ClinicRoomSchema($db);
            try {
                $schema->preflight();
                self::fail("Failed query '{$failNeedle}' must throw.");
            } catch (RuntimeException $e) {
                self::assertSame('Room schema inspection failed.', $e->getMessage());
            }
            self::assertFalse($schema->isReady(), "Failed query '{$failNeedle}' must yield isReady() === false.");
        }
    }

    public function testIsReadyNeverPersistsPositiveOrNegativeCacheAcrossCalls(): void
    {
        $fixture = $this->baseTablesCatalog('');
        unset($fixture['tables']['clinic_rooms']);
        $phase = 0;

        $db = $this->createMock(BaseConnection::class);
        $db->method('prefixTable')->willReturnCallback(static fn(string $t): string => $t);
        $db->method('escapeIdentifiers')->willReturnCallback(static fn(string $id): string => '`' . $id . '`');
        $db->method('resetDataCache')->willReturn($db);
        $db->method('query')->willReturnCallback(function (string $sql, array $binds = []) use (&$phase) {
            $f = $this->baseTablesCatalog('');
            if ($phase === 0) {
                unset($f['tables']['clinic_rooms'], $f['columns']['clinic_rooms'], $f['indexes']['clinic_rooms'], $f['constraints']['clinic_rooms']);
            } elseif ($phase === 2) {
                $f['indexes']['clinic_rooms'][1]['Ignored'] = 'YES';
            }

            $rows = [];
            if (str_contains($sql, 'information_schema.TABLES')) {
                foreach ($binds as $n) {
                    if (array_key_exists($n, $f['tables'])) {
                        $rows[] = ['TABLE_NAME' => $n, 'ENGINE' => $f['tables'][$n]];
                    }
                }
            } elseif (str_contains($sql, 'information_schema.COLUMNS')) {
                foreach ($binds as $n) {
                    foreach ($f['columns'][$n] ?? [] as $colRow) {
                        $rows[] = ['TABLE_NAME' => $n] + $colRow;
                    }
                }
            } elseif (str_contains($sql, 'information_schema.TABLE_CONSTRAINTS')) {
                foreach ($binds as $n) {
                    foreach ($f['constraints'][$n] ?? [] as $type) {
                        $rows[] = ['TABLE_NAME' => $n, 'CONSTRAINT_TYPE' => $type];
                    }
                }
            } elseif (preg_match('/^SHOW INDEX FROM `([^`]+)`$/', $sql, $m) === 1) {
                $rows = $f['indexes'][$m[1]] ?? [];
            }
            $res = $this->createMock(BaseResult::class);
            $res->method('getResultArray')->willReturn($rows);
            return $res;
        });

        $schema = new ClinicRoomSchema($db);
        self::assertFalse($schema->isReady(), 'Unready initially');
        $phase = 1;
        self::assertTrue($schema->isReady(), 'Ready once schema appears (no negative cache)');
        $phase = 2;
        self::assertFalse($schema->isReady(), 'Unready again after index ignored (no positive cache)');
    }

    /**
     * Build a mock BaseConnection for ProviderDirectoryService tests.
     *
     * @return array{0: BaseConnection, 1: \ArrayObject}
     */
    private function providerDb(array $opts): array
    {
        $log = new \ArrayObject();
        $db = $this->createMock(BaseConnection::class);
        $db->method('prefixTable')->willReturnCallback(static fn(string $t): string => $t);
        $db->method('escapeIdentifiers')->willReturnCallback(static fn(string $id): string => '`' . $id . '`');
        $db->method('resetDataCache')->willReturnCallback(function () use ($log, $db): BaseConnection {
            $log[] = 'resetDataCache';
            return $db;
        });
        $db->method('tableExists')->willReturnCallback(function (string $table) use ($opts, $log): bool {
            $log[] = "tableExists:$table";
            return $opts['tableExists'][$table] ?? true;
        });
        $db->method('fieldExists')->willReturnCallback(function (string $field, string $table) use ($opts, $log): bool {
            $log[] = "fieldExists:$table.$field";
            return $opts['fieldExists']["$table.$field"] ?? true;
        });

        $db->method('table')->willReturnCallback(function (string $table) use ($opts, $log) {
            $where = [];
            $builder = $this->getMockBuilder(BaseBuilder::class)->disableOriginalConstructor()
                ->onlyMethods(['select', 'join', 'where', 'groupStart', 'orWhere', 'groupEnd', 'orderBy', 'get', 'getCompiledSelect'])
                ->getMock();

            foreach (['select', 'join', 'groupStart', 'orWhere', 'groupEnd', 'orderBy'] as $chain) {
                $builder->method($chain)->willReturnSelf();
            }
            $builder->method('where')->willReturnCallback(function ($k, $v = null) use (&$where, $builder) {
                if (is_array($k)) {
                    $where = array_merge($where, $k);
                } else {
                    $where[$k] = $v;
                }
                return $builder;
            });
            $builder->method('getCompiledSelect')->willReturn('SELECT compiled_providers FROM clinic_users');
            $builder->method('get')->willReturnCallback(function () use ($table, &$where, $opts, $log) {
                $log[] = ['table' => $table, 'where' => $where];
                if ($table === 'clinic_rooms' && isset($opts['roomsException'])) {
                    throw $opts['roomsException'];
                }
                if ($table === 'clinic_users' && isset($opts['providersException'])) {
                    throw $opts['providersException'];
                }
                if ($table === 'settings' && isset($opts['settingsException'])) {
                    $key = $where['setting_key'] ?? '';
                    if (!is_callable($opts['settingsException'])) {
                        throw $opts['settingsException'];
                    }
                    ($opts['settingsException'])($key);
                }

                $rows = [];
                if ($table === 'settings') {
                    $key = $where['setting_key'] ?? '';
                    if (array_key_exists($key, $opts['settings'] ?? [])) {
                        $rows[] = $opts['settings'][$key];
                    }
                } elseif ($table === 'clinics') {
                    $rows = $opts['clinicRow'] ?? [['id' => 7, 'status' => 'active']];
                } elseif ($table === 'clinic_users') {
                    $rows = $opts['providerRows'] ?? [];
                } elseif ($table === 'clinic_rooms') {
                    $rows = $opts['roomRows'] ?? [];
                }

                $res = $this->createMock(BaseResult::class);
                $res->method('getRowArray')->willReturn($rows[0] ?? null);
                $res->method('getResultArray')->willReturn($rows);
                return $res;
            });

            return $builder;
        });

        $fixture = $this->baseTablesCatalog('');
        if (!empty($opts['roomSchemaMissing'])) {
            unset($fixture['tables']['clinic_rooms'], $fixture['columns']['clinic_rooms'], $fixture['indexes']['clinic_rooms'], $fixture['constraints']['clinic_rooms']);
        }
        $db->method('query')->willReturnCallback(function (string $sql, ?array $binds = null) use ($fixture, $opts, $log) {
            $binds = $binds ?? [];
            $log[] = ['query' => $sql, 'binds' => $binds];
            if (str_contains($sql, 'FOR UPDATE')) {
                $res = $this->createMock(BaseResult::class);
                $res->method('getResultArray')->willReturn($opts['providerRows'] ?? []);
                return $res;
            }
            $rows = [];
            if (str_contains($sql, 'information_schema.TABLES')) {
                foreach ($binds as $n) {
                    if (array_key_exists($n, $fixture['tables'])) {
                        $rows[] = ['TABLE_NAME' => $n, 'ENGINE' => $fixture['tables'][$n]];
                    }
                }
            } elseif (str_contains($sql, 'information_schema.COLUMNS')) {
                foreach ($binds as $n) {
                    foreach ($fixture['columns'][$n] ?? [] as $colRow) {
                        $rows[] = ['TABLE_NAME' => $n] + $colRow;
                    }
                }
            } elseif (str_contains($sql, 'information_schema.TABLE_CONSTRAINTS')) {
                foreach ($binds as $n) {
                    foreach ($fixture['constraints'][$n] ?? [] as $type) {
                        $rows[] = ['TABLE_NAME' => $n, 'CONSTRAINT_TYPE' => $type];
                    }
                }
            } elseif (preg_match('/^SHOW INDEX FROM `([^`]+)`$/', $sql, $m) === 1) {
                $rows = $fixture['indexes'][$m[1]] ?? [];
            }
            $res = $this->createMock(BaseResult::class);
            $res->method('getResultArray')->willReturn($rows);
            return $res;
        });

        return [$db, $log];
    }

    public function testGetBookingContextSingleModeReadSingleRoomPreflightAndExactParity(): void
    {
        [$db, $log] = $this->providerDb([
            'settings' => [
                'scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'clinic_only'],
            ],
            'roomRows' => [
                ['id' => 14, 'clinic_id' => 7, 'name' => 'Room A', 'is_active' => 1],
            ],
            'providerRows' => [
                ['user_id' => 11, 'first_name' => 'A', 'last_name' => 'One', 'email' => 'a@example.test', 'role_id' => 2, 'role_name' => 'Doctor', 'role_slug' => 'doctor', 'is_doctor' => 1, 'is_medical' => 1, 'role_is_active' => 1, 'role_clinic_id' => null, 'profile_id' => 1, 'is_bookable' => 1, 'is_clinician' => 1, 'weekly_hours_json' => null, 'exceptions_json' => null],
                ['user_id' => 12, 'first_name' => 'B', 'last_name' => 'Two', 'email' => 'b@example.test', 'role_id' => 2, 'role_name' => 'Doctor', 'role_slug' => 'doctor', 'is_doctor' => 1, 'is_medical' => 1, 'role_is_active' => 1, 'role_clinic_id' => null, 'profile_id' => 2, 'is_bookable' => 0, 'is_clinician' => 1, 'weekly_hours_json' => null, 'exceptions_json' => null],
            ],
        ]);

        $ctx = (new ProviderDirectoryService($db))->getBookingContext(7);
        self::assertTrue($ctx['enabled']);
        self::assertSame('clinic_only', $ctx['mode']);
        self::assertTrue($ctx['schema_ready']);
        self::assertCount(1, $ctx['rooms']);
        self::assertCount(1, $ctx['providers']);
        self::assertSame(11, $ctx['providers'][0]['user_id']);
        self::assertSame([], $ctx['chair_options']);

        $events = $log->getArrayCopy();
        $resetCount = count(array_filter($events, static fn($e): bool => $e === 'resetDataCache'));
        self::assertSame(1, $resetCount, 'Room preflight must run at most once per getBookingContext.');
        $settingsReads = array_values(array_filter($events, static fn($e): bool => is_array($e) && ($e['table'] ?? '') === 'settings'));
        self::assertCount(2, $settingsReads, 'Mode must be computed once (scheduling_mode + legacy flag), not duplicated.');
        $metaQueries = array_values(array_filter($events, static fn($e): bool => is_array($e) && isset($e['query'])));
        self::assertCount(6, $metaQueries, 'Exactly 6 room preflight metadata queries.');
    }

    public function testGetBookingContextLegacyAdvancedErrorAndPropagationBoundaries(): void
    {
        // Legacy mode delegates chair_options and skips provider/room schema checks
        [$legacyDb, $legacyLog] = $this->providerDb([
            'settings' => [
                'scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'legacy'],
                'booking_chair_count' => ['setting_type' => 'number', 'setting_value' => '2'],
                'booking_chair_names' => ['setting_type' => 'json', 'setting_value' => '["Chair X"]'],
            ],
        ]);
        $legacyCtx = (new ProviderDirectoryService($legacyDb))->getBookingContext(7);
        self::assertFalse($legacyCtx['enabled']);
        self::assertSame('legacy', $legacyCtx['mode']);
        self::assertSame([], $legacyCtx['rooms']);
        self::assertSame([], $legacyCtx['providers']);
        self::assertSame(['Chair X', 'Doctor 2'], $legacyCtx['chair_options']);
        self::assertSame([], array_filter($legacyLog->getArrayCopy(), static fn($e): bool => is_array($e) && ($e['table'] ?? '') === 'clinic_rooms'));

        // Clinic <= 0 fails with Clinic context required.
        [$zeroDb] = $this->providerDb([]);
        try {
            (new ProviderDirectoryService($zeroDb))->getBookingContext(0);
            self::fail('clinicId <= 0 must throw DomainException');
        } catch (DomainException $e) {
            self::assertSame('Clinic context required.', $e->getMessage());
        }

        // clinic_only + provider schema missing skips room preflight entirely
        [$noProvDb, $noProvLog] = $this->providerDb([
            'settings' => ['scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'clinic_only']],
            'tableExists' => ['clinic_provider_profiles' => false],
        ]);
        $noProvCtx = (new ProviderDirectoryService($noProvDb))->getBookingContext(7);
        self::assertTrue($noProvCtx['enabled']);
        self::assertFalse($noProvCtx['schema_ready']);
        self::assertSame([], $noProvCtx['rooms']);
        self::assertSame([], $noProvCtx['providers']);
        self::assertSame([], array_filter($noProvLog->getArrayCopy(), static fn($e): bool => $e === 'resetDataCache'));

        // clinic_only + ROOM_SCHEMA_NOT_READY sets schema_ready=false cleanly
        [$noRoomDb] = $this->providerDb([
            'settings' => ['scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'clinic_only']],
            'roomSchemaMissing' => true,
        ]);
        $noRoomCtx = (new ProviderDirectoryService($noRoomDb))->getBookingContext(7);
        self::assertTrue($noRoomCtx['enabled']);
        self::assertSame('clinic_only', $noRoomCtx['mode']);
        self::assertFalse($noRoomCtx['schema_ready']);
        self::assertSame([], $noRoomCtx['rooms']);
        self::assertSame([], $noRoomCtx['providers']);

        // Unrelated DomainException or RuntimeException from clinic_rooms MUST propagate uncaught from getBookingContext()
        foreach ([new DomainException('UNRELATED_ROOM_ERROR'), new RuntimeException('SQL_CONNECTION_LOST')] as $err) {
            [$errDb] = $this->providerDb([
                'settings' => ['scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'clinic_only']],
                'roomsException' => $err,
            ]);
            try {
                (new ProviderDirectoryService($errDb))->getBookingContext(7);
                self::fail('Non-ROOM_SCHEMA_NOT_READY error must propagate.');
            } catch (\Throwable $thrown) {
                self::assertSame($err, $thrown);
            }
        }
    }

    public function testPresentationBookingContextPreservesResolvedModeWithoutSecondReadAndFailsClosedOnUnknownInitialMode(): void
    {
        // 1. Downstream fault in clinic_only (even if a second settings read would fail) preserves mode=clinic_only with 1 settings resolution
        $settingsReadCalls = 0;
        [$clinicOnlyErrDb, $clinicOnlyErrLog] = $this->providerDb([
            'settings' => ['scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'clinic_only']],
            'roomsException' => new RuntimeException('DOWNSTREAM_ROOM_FAULT'),
            'settingsException' => static function (string $key) use (&$settingsReadCalls): void {
                $settingsReadCalls++;
                if ($settingsReadCalls > 2) {
                    throw new RuntimeException('SECOND_SETTINGS_READ_UNAVAILABLE');
                }
            },
        ]);
        $clinicOnlyFallback = (new ProviderDirectoryService($clinicOnlyErrDb))->getBookingContextForPresentation(7);
        self::assertTrue($clinicOnlyFallback['enabled']);
        self::assertSame('clinic_only', $clinicOnlyFallback['mode']);
        self::assertTrue($clinicOnlyFallback['unavailable']);
        self::assertFalse($clinicOnlyFallback['schema_ready']);
        self::assertSame([], $clinicOnlyFallback['rooms']);
        self::assertSame([], $clinicOnlyFallback['providers']);
        self::assertSame([], $clinicOnlyFallback['chair_options']);
        self::assertSame(2, $settingsReadCalls, 'Must resolve mode exactly once (no second settings read on downstream failure).');

        // 2. Downstream fault in advanced preserves mode=advanced with 1 settings resolution
        $advSettingsCalls = 0;
        [$advErrDb] = $this->providerDb([
            'settings' => ['scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'advanced']],
            'providersException' => new RuntimeException('DOWNSTREAM_PROVIDER_FAULT'),
            'settingsException' => static function () use (&$advSettingsCalls): void {
                $advSettingsCalls++;
                if ($advSettingsCalls > 2) {
                    throw new RuntimeException('SECOND_SETTINGS_READ_UNAVAILABLE');
                }
            },
        ]);
        $advFallback = (new ProviderDirectoryService($advErrDb))->getBookingContextForPresentation(7);
        self::assertTrue($advFallback['enabled']);
        self::assertSame('advanced', $advFallback['mode']);
        self::assertTrue($advFallback['unavailable']);
        self::assertFalse($advFallback['schema_ready']);
        self::assertSame(2, $advSettingsCalls);

        // 3. Downstream fault in legacy (chairs() fails) preserves mode=legacy and marks unavailable (no invented chairs)
        $legacySettingsCalls = 0;
        [$legacyErrDb] = $this->providerDb([
            'settings' => ['scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'legacy']],
            'settingsException' => static function (string $key) use (&$legacySettingsCalls): void {
                $legacySettingsCalls++;
                if ($key === 'default_booking_chair_max') {
                    throw new RuntimeException('CHAIRS_DOWNSTREAM_FAULT');
                }
            },
        ]);
        $legacyFallback = (new ProviderDirectoryService($legacyErrDb))->getBookingContextForPresentation(7);
        self::assertFalse($legacyFallback['enabled']);
        self::assertSame('legacy', $legacyFallback['mode']);
        self::assertTrue($legacyFallback['unavailable']);
        self::assertFalse($legacyFallback['schema_ready']);
        self::assertSame([], $legacyFallback['chair_options']);

        // 4. Initial unknown mode (settings DB fault or conflicting mode) fails closed unavailable, never legacy
        [$unknownErrDb] = $this->providerDb([
            'settingsException' => new RuntimeException('INITIAL_SETTINGS_UNAVAILABLE'),
        ]);
        $unknownFallback = (new ProviderDirectoryService($unknownErrDb))->getBookingContextForPresentation(7);
        self::assertFalse($unknownFallback['enabled']);
        self::assertNull($unknownFallback['mode']);
        self::assertTrue($unknownFallback['unavailable']);
        self::assertFalse($unknownFallback['schema_ready']);
        self::assertSame([], $unknownFallback['chair_options']);

        [$conflictDb] = $this->providerDb([
            'settings' => [
                'scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'legacy'],
                'dynamic_doctor_scheduling_enabled' => ['setting_type' => 'boolean', 'setting_value' => '1'],
            ],
        ]);
        $conflictFallback = (new ProviderDirectoryService($conflictDb))->getBookingContextForPresentation(7);
        self::assertNull($conflictFallback['mode']);
        self::assertTrue($conflictFallback['unavailable']);
        self::assertFalse($conflictFallback['schema_ready']);
    }

    public function testListForClinicRetainsGuardsForUpdateAndOnlyUserId(): void
    {
        [$badSchemaDb] = $this->providerDb([
            'settings' => ['scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'advanced']],
            'tableExists' => ['clinic_provider_profiles' => false],
        ]);
        try {
            (new ProviderDirectoryService($badSchemaDb))->listForClinic(7);
            self::fail('Enabled + missing schema must fail.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('DYNAMIC_SCHEDULING_SCHEMA_NOT_READY', $e->getMessage());
        }

        [$forUpdateDb, $log] = $this->providerDb([
            'settings' => ['scheduling_mode' => ['setting_type' => 'string', 'setting_value' => 'advanced']],
            'providerRows' => [
                ['user_id' => 19, 'first_name' => 'Doc', 'last_name' => 'Lock', 'email' => 'doc@example.test', 'role_id' => 2, 'role_name' => 'Doctor', 'role_slug' => 'doctor', 'is_doctor' => 1, 'is_medical' => 1, 'role_is_active' => 1, 'role_clinic_id' => null, 'profile_id' => null],
            ],
        ]);
        $locked = (new ProviderDirectoryService($forUpdateDb))->listForClinic(7, true, 19);
        self::assertCount(1, $locked);
        self::assertSame(19, $locked[0]['user_id']);
        $queries = array_values(array_filter($log->getArrayCopy(), static fn($e): bool => is_array($e) && isset($e['query'])));
        self::assertCount(1, $queries);
        self::assertStringEndsWith(' FOR UPDATE', $queries[0]['query']);
        self::assertSame([], (new ProviderDirectoryService($forUpdateDb))->listForClinic(0));
    }

    public function testFourAppointmentViewsPreserveFallbackAndSinglePassContextInSubprocess(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'mv2_views_');
        if ($script === false) {
            self::fail('Unable to create temp subprocess script.');
        }

        $root = rtrim(ROOTPATH, '/\\');
        $app = rtrim(APPPATH, '/\\');
        $code = <<<'PHP'
<?php
if (PHP_SAPI !== 'cli') exit(2);
error_reporting(E_ALL);
ini_set('display_errors', '1');
$_MV2_ROOT = __ROOT__;
$_MV2_APP = __APP__;
define('HOMEPATH', $_MV2_ROOT . '/');
define('CONFIGPATH', $_MV2_APP . '/Config/');
define('PUBLICPATH', $_MV2_ROOT . '/public/');
define('APPPATH', $_MV2_APP . '/');
define('ROOTPATH', $_MV2_ROOT . '/');
define('SYSTEMPATH', $_MV2_ROOT . '/system/');
define('WRITEPATH', $_MV2_ROOT . '/writable/');

function has_permission($m, $a) { return true; }
function csrf_token() { return 'csrf_test_name'; }
function csrf_hash() { return 'fixed_csrf'; }
function csrf_header() { return 'X-CSRF-TOKEN'; }
function csrf_field() { return '<input type="hidden" name="csrf_test_name" value="fixed_csrf">'; }

require $_MV2_ROOT . '/system/Test/bootstrap.php';
helper(['url', 'form', 'settings', 'navigation']);

$session = new class {
    public array $store = ['user_id' => 1, 'active_clinic_id' => 7, 'global_mode' => false, 'is_impersonating' => false, 'ui_locale' => 'en'];
    public function get($k = null) { return $k === null ? $this->store : ($this->store[$k] ?? null); }
    public function set($k, $v = null) { if (is_array($k)) { $this->store = array_merge($this->store, $k); } else { $this->store[$k] = $v; } }
    public function getFlashdata($k = null) { return null; }
};
\Config\Services::injectMock('session', $session);
\Config\Services::injectMock('settings', new class {
    public function get($k, $d = null) { return ['currency' => 'ILS', 'currency_position' => 'before', 'timezone' => 'UTC', 'date_format' => 'Y-m-d', 'time_format' => '24'][$k] ?? $d; }
    public function getCurrencySymbol() { return '₪'; }
    public function formatCurrency($a, $s = true) { return ($s ? '₪' : '') . number_format((float)$a, 2); }
    public function formatDate($d, $f = null) { return (string)$d; }
    public function formatTime($t, $f = null) { return (string)$t; }
    public function formatDateTime($dt, $df = null, $tf = null) { return (string)$dt; }
    public function getClinicInfo() { return ['id' => 7, 'name' => 'MV2 Clinic', 'logo_path' => '']; }
    public function getBookingChairNames() { return ['Chair 1']; }
    public function getAppointmentDuration() { return 30; }
    public function getWorkingHours() { return ['start' => '09:00', 'end' => '17:00', 'days' => ['monday']]; }
});

$sqlite = \Config\Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true], false);
$sqlite->initialize();
$sqlite->query('CREATE TABLE clinics (id INTEGER PRIMARY KEY, status TEXT)');
$sqlite->query('CREATE TABLE settings (id INTEGER PRIMARY KEY, clinic_id INTEGER NULL, setting_key TEXT, setting_value TEXT, setting_type TEXT)');
$sqlite->query('CREATE TABLE clinic_provider_profiles (id INTEGER PRIMARY KEY, clinic_id INTEGER, user_id INTEGER, is_bookable INTEGER, is_clinician INTEGER, weekly_hours_json TEXT, exceptions_json TEXT)');
$sqlite->query('CREATE TABLE appointments (id INTEGER PRIMARY KEY, provider_user_id INTEGER NULL)');
$sqlite->query('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT, active INTEGER)');
$sqlite->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, is_doctor INTEGER, is_medical INTEGER, is_active INTEGER, clinic_id INTEGER NULL)');
$sqlite->query('CREATE TABLE clinic_users (id INTEGER PRIMARY KEY, clinic_id INTEGER, user_id INTEGER, role_id INTEGER, status TEXT)');
$sqlite->query("INSERT INTO clinics VALUES (7, 'active')");
$sqlite->query("INSERT INTO users VALUES (11, 'Dr', 'Ready', 'dr@example.test', 1)");
$sqlite->query("INSERT INTO roles VALUES (2, 'Doctor', 'doctor', 1, 1, 1, NULL)");
$sqlite->query("INSERT INTO clinic_users VALUES (1, 7, 11, 2, 'active')");

$prop = new \ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances');
$instances = $prop->getValue();
$instances['default'] = $sqlite;
$instances['tests'] = $sqlite;
$prop->setValue(null, $instances);

$renderAll = static function () use ($sqlite): array {
    $common = ['user' => (object) ['id' => 1, 'first_name' => 'Admin', 'last_name' => 'User', 'email' => 'a@example.test'], 'appointments' => [], 'dayboard_appointments' => [], 'selected_date' => '2026-12-07', 'stats' => [], 'workingHours' => ['start' => '09:00', 'end' => '17:00', 'days' => ['monday']]];
    $render = static function (string $view) use ($common): string {
        \Config\Services::resetSingle('renderer');
        return \Config\Services::renderer()->setData($common, 'raw')->render($view);
    };
    return [
        'form_fields' => $render('appointment/partials/form_fields'),
        'studio_booking_fields' => $render('appointment/partials/studio_booking_fields'),
        'doctor_dayboard' => $render('appointment/partials/doctor_dayboard'),
        'calendar' => $render('appointment/calendar'),
    ];
};

// 1. Legacy mode
$sqlite->query("INSERT INTO settings (clinic_id, setting_key, setting_value, setting_type) VALUES (7, 'scheduling_mode', 'legacy', 'string'), (7, 'booking_chair_names', '[\"Legacy Chair A\"]', 'json')");
$legacy = $renderAll();

// 2. Mode conflict error (initial unknown mode) -> fails closed unavailable, NEVER legacy fallback
$sqlite->query("INSERT INTO settings (clinic_id, setting_key, setting_value, setting_type) VALUES (7, 'dynamic_doctor_scheduling_enabled', '1', 'string')");
$conflict = $renderAll();

// 3. Dynamic enabled + corrupt provider availability JSON -> preserves resolved mode without second settings read -> unavailable notice
$sqlite->query('DELETE FROM settings');
$sqlite->query("INSERT INTO settings (clinic_id, setting_key, setting_value, setting_type) VALUES (7, 'scheduling_mode', 'advanced', 'string')");
$sqlite->query("INSERT INTO clinic_provider_profiles VALUES (1, 7, 11, 1, 1, '{bad-json', NULL)");
$dynFail = $renderAll();

// 4. Dynamic enabled + valid provider
$sqlite->query("UPDATE clinic_provider_profiles SET weekly_hours_json = NULL WHERE id = 1");
$dynOk = $renderAll();

// 5. clinic_only with unready room schema (information_schema absent in SQLite -> ROOM_SCHEMA_NOT_READY -> schema_ready=false)
$sqlite->query("UPDATE settings SET setting_value = 'clinic_only' WHERE clinic_id = 7 AND setting_key = 'scheduling_mode'");
$clinicOnlyUnready = $renderAll();

// 6. clinic_only downstream fault (corrupt profile JSON) preserves clinic_only mode -> both provider and room disabled, not legacy
$sqlite->query("UPDATE clinic_provider_profiles SET weekly_hours_json = '{bad-json' WHERE id = 1");
$clinicOnlyDownstreamFail = $renderAll();

echo json_encode([
    'legacy_has_chair' => str_contains($legacy['form_fields'], 'Legacy Chair A') && str_contains($legacy['studio_booking_fields'], 'Legacy Chair A') && !str_contains($legacy['doctor_dayboard'], 'data-doctor-dayboard') && !str_contains($legacy['calendar'], 'data-doctor-dayboard'),
    'conflict_fails_closed_unavailable' => !str_contains($conflict['form_fields'], 'name="chair_name"') && str_contains($conflict['form_fields'], 'disabled') && !str_contains($conflict['studio_booking_fields'], 'name="chair_name"') && str_contains($conflict['studio_booking_fields'], 'disabled') && str_contains($conflict['doctor_dayboard'], 'doctor-schema-notice') && str_contains($conflict['calendar'], 'doctor-schema-notice'),
    'dyn_fail_renders_schema_notice' => str_contains($dynFail['form_fields'], 'disabled') && !str_contains($dynFail['form_fields'], 'name="chair_name"') && str_contains($dynFail['studio_booking_fields'], 'disabled') && !str_contains($dynFail['studio_booking_fields'], 'name="chair_name"') && str_contains($dynFail['doctor_dayboard'], 'doctor-schema-notice') && str_contains($dynFail['calendar'], 'doctor-schema-notice'),
    'dyn_ok_renders_provider' => str_contains($dynOk['form_fields'], 'Dr Ready') && str_contains($dynOk['studio_booking_fields'], 'Dr Ready') && str_contains($dynOk['doctor_dayboard'], 'data-provider-user-id="11"') && str_contains($dynOk['calendar'], 'data-provider-user-id="11"'),
    'clinic_only_room_unready' => str_contains($clinicOnlyUnready['form_fields'], 'name="room_id"') && str_contains($clinicOnlyUnready['form_fields'], 'disabled') && str_contains($clinicOnlyUnready['studio_booking_fields'], 'name="room_id"') && str_contains($clinicOnlyUnready['doctor_dayboard'], 'doctor-schema-notice') && str_contains($clinicOnlyUnready['calendar'], 'doctor-schema-notice'),
    'clinic_only_downstream_preserves_mode' => str_contains($clinicOnlyDownstreamFail['form_fields'], 'name="room_id"') && str_contains($clinicOnlyDownstreamFail['form_fields'], 'disabled') && !str_contains($clinicOnlyDownstreamFail['form_fields'], 'name="chair_name"') && str_contains($clinicOnlyDownstreamFail['studio_booking_fields'], 'name="room_id"') && str_contains($clinicOnlyDownstreamFail['doctor_dayboard'], 'doctor-schema-notice') && str_contains($clinicOnlyDownstreamFail['calendar'], 'doctor-schema-notice'),
]);
PHP;
        $code = str_replace(['__ROOT__', '__APP__'], [var_export($root, true), var_export($app, true)], $code);
        file_put_contents($script, $code);

        try {
            $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            self::assertIsResource($proc);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            self::assertSame(0, $exit, "Subprocess failed: {$stderr}\n{$stdout}");
            $decoded = json_decode((string) $stdout, true);
            self::assertSame([
                'legacy_has_chair' => true,
                'conflict_fails_closed_unavailable' => true,
                'dyn_fail_renders_schema_notice' => true,
                'dyn_ok_renders_provider' => true,
                'clinic_only_room_unready' => true,
                'clinic_only_downstream_preserves_mode' => true,
            ], $decoded, $stdout);
        } finally {
            @unlink($script);
        }
    }
}
