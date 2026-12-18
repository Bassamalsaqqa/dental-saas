<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use WeakMap;

/** Schema contract for the two opt-in, append-only evidence stores. */
final class StagedEvidenceSchema
{
    public const AMENDMENTS = 'appointment_schedule_amendments';
    public const EMPLOYEES = 'clinic_employees';
    public const PAYEES = 'finance_employee_payees';

    private const TABLES = [
        self::AMENDMENTS => [
            'columns' => [
                'clinic_id' => 'int unsigned', 'appointment_id' => 'int', 'revision' => 'int unsigned',
                'previous_revision' => 'int unsigned', 'actor_user_id' => 'int unsigned',
                'request_key' => 'char(32) ascii_bin', 'request_fingerprint' => 'char(64) ascii_bin',
                'recorded_at' => 'datetime(6)', 'reason' => 'varchar(500)', 'prior_schedule' => 'longtext',
                'appointment_date' => 'date', 'appointment_time' => 'time', 'duration' => 'int unsigned',
                'provider_user_id' => '?int unsigned', 'chair_name' => '?varchar(100)',
                'legacy_chair_name' => '?varchar(100)', 'room_id' => '?int unsigned',
                'room_name_snapshot' => '?varchar(100)', 'timezone' => 'varchar(64)',
                'start_utc' => 'datetime', 'end_utc' => 'datetime',
            ],
            'indexes' => [
                'PRIMARY' => [true, 'clinic_id,appointment_id,revision'],
                'uq_amendment_request' => [true, 'clinic_id,appointment_id,request_key'],
                'idx_amendment_schedule_date' => [false, 'clinic_id,appointment_date,appointment_id,revision'],
            ],
            'foreign' => [
                'fk_amendment_appointment' => ['appointments', 'clinic_id,id', 'clinic_id,appointment_id'],
            ],
            'checks' => [
                'ck_amendment_revision' => 'revision=previous_revision+1',
                'ck_amendment_interval' => 'duration>0andstart_utc<end_utc',
            ],
        ],
        self::EMPLOYEES => [
            'columns' => [
                'employee_id' => 'bigint unsigned auto_increment', 'clinic_id' => 'int unsigned',
                'reference_code' => 'varchar(32)', 'display_name' => 'varchar(150)',
                'is_active' => 'tinyint default 1', 'created_by' => 'int unsigned', 'created_at' => 'datetime',
            ],
            'indexes' => [
                'PRIMARY' => [true, 'employee_id'],
                'uq_clinic_employee' => [true, 'clinic_id,employee_id'],
                'uq_clinic_employee_reference' => [true, 'clinic_id,reference_code'],
            ],
            'foreign' => [
                'fk_clinic_employee_clinic' => ['clinics', 'id', 'clinic_id'],
            ],
            'checks' => [],
        ],
        self::PAYEES => [
            'columns' => [
                'clinic_id' => 'int unsigned', 'finance_id' => 'int', 'employee_id' => 'bigint unsigned',
                'display_name_snapshot' => 'varchar(150)', 'recorded_by' => 'int unsigned',
                'recorded_at' => 'datetime', 'request_key' => 'char(32) ascii_bin',
                'request_fingerprint' => 'char(64) ascii_bin',
            ],
            'indexes' => [
                'PRIMARY' => [true, 'clinic_id,finance_id'],
                'uq_employee_payee_request' => [true, 'clinic_id,recorded_by,request_key'],
                'idx_employee_payee_statement' => [false, 'clinic_id,employee_id,finance_id'],
            ],
            'foreign' => [
                'fk_employee_payee_finance' => ['finances', 'clinic_id,id', 'clinic_id,finance_id'],
                'fk_employee_payee_employee' => [self::EMPLOYEES, 'clinic_id,employee_id', 'clinic_id,employee_id'],
            ],
            'checks' => [],
        ],
    ];

    /** @var WeakMap<BaseConnection, array<string, bool>>|null */
    private static ?WeakMap $verified = null;

    public function __construct(private BaseConnection $db)
    {
    }

    public function invalidate(): void
    {
        $this->db->resetDataCache();
        if (isset(self::$verified[$this->db])) {
            unset(self::$verified[$this->db]);
        }
    }

    public function exists(string $table): bool
    {
        return $this->db->tableExists($table);
    }

    /** A missing store selects the legacy path. A malformed store is an error. */
    public function ready(string $table): bool
    {
        if (!$this->exists($table)) {
            return false;
        }
        self::$verified ??= new WeakMap();
        if (!(self::$verified[$this->db][$table] ?? false)) {
            if ($table === self::AMENDMENTS && !$this->parentIndex('appointments', 'uq_amendment_appointment_parent')) {
                throw new RuntimeException('Appointment parent key is missing.');
            }
            $this->verify($table);
            self::$verified[$this->db] = (self::$verified[$this->db] ?? []) + [$table => true];
        }
        return true;
    }

    public function parentIndex(string $table, string $index = ''): bool
    {
        $columns = $this->columns($table);
        $this->requireColumn($table, $columns, 'id', $table === 'clinics' ? 'int unsigned' : 'int', true);
        $indexes = $this->indexes($table);
        $this->requireIndex($table, $indexes, 'PRIMARY', true, 'id');
        if ($index === '') {
            return true;
        }
        // Historical finance parents may be nullable; a stricter NOT NULL parent
        // is equally compatible with the tenant-scoped foreign key.
        $clinicType = $table === 'finances' && ($columns['clinic_id']['IS_NULLABLE'] ?? null) === 'YES'
            ? '?int unsigned' : 'int unsigned';
        $this->requireColumn($table, $columns, 'clinic_id', $clinicType, true);
        if ($table === 'appointments') {
            foreach ([
                'appointment_date' => 'date', 'appointment_time' => 'time', 'duration' => 'int',
                'provider_user_id' => '?int unsigned', 'chair_name' => '?varchar(100)',
                'room_id' => '?int unsigned', 'room_name_snapshot' => '?varchar(100)',
            ] as $field => $type) {
                $this->requireColumn($table, $columns, $field, $type, true);
            }
        }
        if (!isset($indexes[$index])) {
            return false;
        }
        $this->requireIndex($table, $indexes, $index, true, 'clinic_id,id');
        return true;
    }

    public function verify(string $table, bool $allowMissingRangeIndex = false): void
    {
        $definition = self::TABLES[$table];
        $columns = $this->columns($table);
        if (count($columns) !== count($definition['columns'])) {
            throw new RuntimeException("Unexpected columns on {$table}.");
        }
        foreach ($definition['columns'] as $field => $type) {
            $this->requireColumn($table, $columns, $field, $type);
        }
        $indexes = $this->indexes($table);
        foreach ($definition['indexes'] as $index => [$unique, $fields]) {
            if ($allowMissingRangeIndex && $index === 'idx_amendment_schedule_date' && !isset($indexes[$index])) {
                continue;
            }
            $this->requireIndex($table, $indexes, $index, $unique, $fields);
        }
        foreach ($indexes as $index => $parts) {
            if ((int) $parts[0]['Non_unique'] === 0 && !isset($definition['indexes'][$index])) {
                throw new RuntimeException("Unexpected unique key on {$table}.");
            }
        }

        // Separate scoped catalog reads avoid the expensive metadata join on MariaDB.
        $name = $this->db->prefixTable($table);
        $parts = $this->db->query(
            'SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME,
                REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY ORDINAL_POSITION', [$name]
        )->getResultArray();
        $rules = [];
        foreach ($this->db->query(
            'SELECT CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=?', [$name]
        )->getResultArray() as $rule) {
            if (isset($rules[$rule['CONSTRAINT_NAME']])) {
                throw new RuntimeException("Duplicate foreign key rule on {$table}.");
            }
            $rules[$rule['CONSTRAINT_NAME']] = $rule;
        }
        $foreign = [];
        foreach ($parts as $part) {
            $rule = $rules[$part['CONSTRAINT_NAME']] ?? null;
            if ($rule === null) {
                throw new RuntimeException("Missing foreign key rule on {$table}.");
            }
            $foreign[$part['CONSTRAINT_NAME']][] = $part + $rule;
        }
        if (count($foreign) !== count($definition['foreign']) || count($foreign) !== count($rules)) {
            throw new RuntimeException("Unexpected foreign keys on {$table}.");
        }
        foreach ($definition['foreign'] as $key => [$parent, $owner, $child]) {
            $parts = $foreign[$this->db->prefixTable($key)] ?? [];
            if (array_column($parts, 'COLUMN_NAME') !== explode(',', $child)
                || array_column($parts, 'REFERENCED_COLUMN_NAME') !== explode(',', $owner)) {
                throw new RuntimeException("Foreign key {$key} differs on {$table}.");
            }
            foreach ($parts as $part) {
                if ($part['REFERENCED_TABLE_SCHEMA'] !== $this->db->getDatabase()
                    || $part['REFERENCED_TABLE_NAME'] !== $this->db->prefixTable($parent)
                    || $part['DELETE_RULE'] !== 'RESTRICT' || $part['UPDATE_RULE'] !== 'RESTRICT') {
                    throw new RuntimeException("Foreign key {$key} differs on {$table}.");
                }
            }
        }
        if ($definition['checks']) {
            $checks = $this->db->query('SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=?', [$this->db->prefixTable($table)])->getResultArray();
            $checks = array_column($checks, 'CHECK_CLAUSE', 'CONSTRAINT_NAME');
            foreach ($definition['checks'] as $key => $expression) {
                $this->requireCheck($table, $checks, $key, $expression);
            }
            $this->requireCheck($table, $checks, 'prior_schedule', 'json_validprior_schedule', false);
        }
    }

    private function requireCheck(string $table, array $checks, string $key, string $expression, bool $prefixed = true): void
    {
        $actual = $checks[$prefixed ? $this->db->prefixTable($key) : $key] ?? '';
        if (preg_replace('/[`()\s]/', '', strtolower($actual)) !== $expression) {
            throw new RuntimeException("Check {$key} differs on {$table}.");
        }
    }

    private function columns(string $table): array
    {
        $name = $this->db->prefixTable($table);
        $engine = $this->db->query('SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$name])->getRow('ENGINE');
        if (strtoupper((string) $engine) !== 'INNODB') {
            throw new RuntimeException("{$table} must use InnoDB.");
        }
        $rows = $this->db->query('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLLATION_NAME,COLUMN_DEFAULT,EXTRA
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$name])->getResultArray();
        return array_column($rows, null, 'COLUMN_NAME');
    }

    private function requireColumn(string $table, array $columns, string $field, string $wanted, bool $parent = false): void
    {
        $row = $columns[$field] ?? [];
        if (!in_array($row['IS_NULLABLE'] ?? null, ['YES', 'NO'], true)) {
            throw new RuntimeException("Column {$field} has invalid nullability on {$table}.");
        }
        $actual = preg_replace('/\b(bigint|int|tinyint)\([0-9]+\)/', '$1', strtolower($row['COLUMN_TYPE'] ?? ''));
        if (($row['IS_NULLABLE'] ?? '') === 'YES') {
            $actual = '?' . $actual;
        }
        if (!$parent) {
            if (str_starts_with((string) ($row['COLLATION_NAME'] ?? ''), 'ascii_')) {
                $actual .= ' ' . $row['COLLATION_NAME'];
            } elseif (($row['COLLATION_NAME'] ?? null) !== null && !str_starts_with($row['COLLATION_NAME'], 'utf8mb4_')) {
                throw new RuntimeException("Column {$field} has unexpected encoding on {$table}.");
            }
            $default = $row['COLUMN_DEFAULT'] ?? null;
            if ($default !== null && $default !== 'NULL') {
                $actual .= ' default ' . trim($default, "'");
            }
            if (($row['EXTRA'] ?? '') !== '') {
                $actual .= ' ' . $row['EXTRA'];
            }
        }
        if ($actual !== $wanted) {
            throw new RuntimeException("Column {$field} differs on {$table}.");
        }
    }

    private function indexes(string $table): array
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable($table));
        $indexes = [];
        foreach ($this->db->query('SHOW INDEX FROM ' . $table)->getResultArray() as $part) {
            $indexes[$part['Key_name']][(int) $part['Seq_in_index']] = $part;
        }
        foreach ($indexes as &$parts) {
            ksort($parts);
            $parts = array_values($parts);
        }
        return $indexes;
    }

    private function requireIndex(string $table, array $indexes, string $key, bool $unique, string $columns): void
    {
        $parts = $indexes[$key] ?? [];
        if (array_column($parts, 'Column_name') !== explode(',', $columns)) {
            throw new RuntimeException("Index {$key} differs on {$table}.");
        }
        foreach ($parts as $part) {
            if ((int) $part['Non_unique'] !== ($unique ? 0 : 1) || $part['Sub_part'] !== null
                || $part['Index_type'] !== 'BTREE' || $part['Collation'] !== 'A'
                || ($part['Ignored'] ?? 'NO') !== 'NO') {
                throw new RuntimeException("Index {$key} differs on {$table}.");
            }
        }
    }
}
