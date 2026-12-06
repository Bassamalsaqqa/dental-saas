<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/** Shared expansion preflight and readiness. No customer rows, DDL or repair here. */
final class ClinicRoomSchema
{
    public const INDEX = 'idx_appointments_room_sched';
    public const ROOM_INDEX = 'idx_clinic_rooms_active';
    public const APPOINTMENT_COLUMNS = [
        'room_id' => ['int unsigned', true, null],
        'room_name_snapshot' => ['varchar(100)', true, null],
    ];
    public const ROOM_COLUMNS = [
        'id' => ['int unsigned', false, null],
        'clinic_id' => ['int unsigned', false, null],
        'name' => ['varchar(100)', false, null],
        'is_active' => ['tinyint', false, '1'],
        'created_at' => ['datetime', true, null],
        'updated_at' => ['datetime', true, null],
    ];

    public function __construct(private BaseConnection $db) {}

    public function isReady(): bool
    {
        try { return !in_array(false, $this->preflight(), true); }
        catch (\Throwable $e) { return false; }
    }

    /** All preexisting objects are validated before the migration may issue any DDL. */
    public function preflight(): array
    {
        $this->db->resetDataCache();
        $tables = ['clinics', 'appointments', 'clinic_rooms'];
        $prefixed = [];
        foreach ($tables as $table) {
            $prefixed[$table] = $this->db->prefixTable($table);
        }
        $names = array_values($prefixed);
        $engines = [];
        foreach ($this->rows('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?,?)', $names) as $row) {
            $engines[$row['TABLE_NAME']] = $row['ENGINE'] ?? null;
        }
        foreach (['clinics', 'appointments'] as $parent) {
            if (!array_key_exists($prefixed[$parent], $engines)) throw new RuntimeException('Room schema parent missing.');
        }
        $columnsByTable = [];
        foreach ($this->rows('SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?,?)', $names) as $row) {
            $tableName = $row['TABLE_NAME'];
            unset($row['TABLE_NAME']);
            $columnsByTable[$tableName][$row['COLUMN_NAME']] = $row;
        }
        $constraintsByTable = [];
        foreach ($this->rows('SELECT TABLE_NAME,CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?,?)', $names) as $row) {
            $constraintsByTable[$row['TABLE_NAME']][] = ['CONSTRAINT_TYPE' => $row['CONSTRAINT_TYPE'] ?? null];
        }
        $catalog = [];
        foreach ($tables as $table) {
            $name = $prefixed[$table];
            if (!array_key_exists($name, $engines)) continue;
            $catalog[$table] = [
                'engine' => $engines[$name],
                'columns' => $columnsByTable[$name] ?? [],
                'indexes' => $this->rows('SHOW INDEX FROM ' . $this->db->escapeIdentifiers($name)),
                'constraints' => $constraintsByTable[$name] ?? [],
            ];
        }
        return self::validateCatalog($catalog);
    }

    private function rows(string $sql, array $binds = []): array
    {
        $result = $this->db->query($sql, $binds);
        if ($result === false) throw new RuntimeException('Room schema inspection failed.');
        return $result->getResultArray();
    }

    /** Pure metadata validation; also exercised without an SQL server. */
    public static function validateCatalog(array $catalog): array
    {
        foreach (['clinics', 'appointments'] as $parent) {
            $table = $catalog[$parent] ?? [];
            self::engine($table);
            $id = $table['columns']['id'] ?? [];
            $types = $parent === 'appointments' ? ['int', 'int unsigned'] : ['int unsigned'];
            if (!in_array(self::type($id), $types, true) || ($id['IS_NULLABLE'] ?? '') !== 'NO'
                || !self::index($table, 'PRIMARY', ['id'], true)) throw new RuntimeException('Room parent identity differs.');
        }
        $appointments = $catalog['appointments'];
        self::column($appointments['columns']['clinic_id'] ?? [], ['int unsigned', false, null]);
        self::column($appointments['columns']['appointment_date'] ?? [], ['date', false, null]);
        if (!isset($appointments['columns']['status'])) throw new RuntimeException('Room appointment status missing.');
        $state = [];
        foreach (self::APPOINTMENT_COLUMNS as $name => $definition) {
            $state[$name] = isset($appointments['columns'][$name]);
            if ($state[$name]) self::column($appointments['columns'][$name], $definition);
        }
        $state['indexed'] = self::hasIndex($appointments, self::INDEX);
        if ($state['indexed'] && !self::index($appointments, self::INDEX, ['clinic_id','room_id','appointment_date','status'], false)) throw new RuntimeException('Room index collision.');
        $state['rooms'] = isset($catalog['clinic_rooms']);
        if ($state['rooms']) {
            $rooms = $catalog['clinic_rooms'];
            self::engine($rooms);
            if (array_diff(array_keys($rooms['columns']), array_keys(self::ROOM_COLUMNS))) throw new RuntimeException('Unexpected room columns.');
            foreach (self::ROOM_COLUMNS as $name => $definition) self::column($rooms['columns'][$name] ?? [], $definition, $name === 'id');
            if (!self::index($rooms, 'PRIMARY', ['id'], true)
                || !self::index($rooms, self::ROOM_INDEX, ['clinic_id','is_active','id'], false)) throw new RuntimeException('Room indexes differ.');
            foreach ($rooms['indexes'] as $part) {
                if ((int)$part['Non_unique'] === 0 && $part['Key_name'] !== 'PRIMARY') throw new RuntimeException('Unexpected room uniqueness.');
            }
            foreach ($rooms['constraints'] as $constraint) {
                if (($constraint['CONSTRAINT_TYPE'] ?? '') !== 'PRIMARY KEY') throw new RuntimeException('Unexpected room constraints.');
            }
        }
        return $state;
    }

    private static function type(array $column): string
    {
        return preg_replace('/\b(bigint|int|tinyint)\([0-9]+\)/i', '$1', strtolower((string)($column['COLUMN_TYPE'] ?? '')));
    }

    private static function column(array $column, array $wanted, bool $identity = false): void
    {
        $default = $column['COLUMN_DEFAULT'] ?? null;
        $default = $default === null || strtoupper((string)$default) === 'NULL' ? null : trim((string)$default, "'");
        if (self::type($column) !== $wanted[0] || ($column['IS_NULLABLE'] ?? '') !== ($wanted[1] ? 'YES' : 'NO')
            || $default !== $wanted[2] || strtolower((string)($column['EXTRA'] ?? '')) !== ($identity ? 'auto_increment' : '')) {
            throw new RuntimeException('Room schema field differs.');
        }
    }

    private static function engine(array $table): void
    {
        if (strtoupper((string)($table['engine'] ?? '')) !== 'INNODB') throw new RuntimeException('Room scheduling requires InnoDB.');
    }

    private static function hasIndex(array $table, string $name): bool
    {
        return in_array($name, array_column($table['indexes'], 'Key_name'), true);
    }

    private static function index(array $table, string $name, array $columns, bool $unique): bool
    {
        $parts = array_values(array_filter($table['indexes'] ?? [], static fn($row) => $row['Key_name'] === $name));
        usort($parts, static fn($a, $b) => (int)$a['Seq_in_index'] <=> (int)$b['Seq_in_index']);
        if (array_column($parts, 'Column_name') !== $columns) return false;
        foreach ($parts as $part) {
            if ((int)$part['Non_unique'] !== ($unique ? 0 : 1) || $part['Sub_part'] !== null
                || strtoupper($part['Index_type']) !== 'BTREE' || ($part['Collation'] ?? 'A') !== 'A'
                || strtoupper((string)($part['Ignored'] ?? 'NO')) !== 'NO'
                || strtoupper((string)($part['Visible'] ?? 'YES')) !== 'YES') return false;
        }
        return true;
    }
}
