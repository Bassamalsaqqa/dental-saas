<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Source-only until a separately authorized, pinned schema rehearsal/cutover. */
final class AllowNonStaffContractActivityActor extends Migration
{
    public function up()
    {
        // ALTER commits implicitly; never commit a caller's work.
        if ($this->db->DBDriver !== 'MySQLi' || (int) $this->db->transDepth !== 0 || !$this->db->transStatus()) {
            throw new \RuntimeException('Activity actor migration requires a healthy standalone MySQL/MariaDB DDL session.');
        }
        $name = $this->db->prefixTable('activity_logs');
        $table = $this->db->escapeIdentifiers($name);
        $engine = $this->rows('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$name]);
        $before = $this->columns($name);
        $actor = array_values(array_filter($before, static fn ($c) => $c['COLUMN_NAME'] === 'user_id'));
        $keys = $this->keys($name);
        $userKeys = array_values(array_filter($keys, static fn ($k) => $k['COLUMN_NAME'] === 'user_id'));
        if (count($engine) !== 1 || strtoupper($engine[0]['ENGINE']) !== 'INNODB' || count($actor) !== 1
            || !preg_match('/^int(?:\(\d+\))? unsigned$/D', $actor[0]['COLUMN_TYPE'])
            || !in_array($actor[0]['IS_NULLABLE'], ['NO', 'YES'], true)
            || $actor[0]['COLUMN_DEFAULT'] !== null || $actor[0]['EXTRA'] !== ''
            || count($userKeys) > 1
            || ($userKeys !== [] && ($userKeys[0]['REFERENCED_TABLE_NAME'] !== $this->db->prefixTable('users')
                || $userKeys[0]['REFERENCED_TABLE_SCHEMA'] !== $this->db->getDatabase()
                || $userKeys[0]['REFERENCED_COLUMN_NAME'] !== 'id' || (int) $userKeys[0]['ORDINAL_POSITION'] !== 1))) {
            throw new \RuntimeException('Unexpected activity actor catalog; no DDL performed.');
        }
        if ($userKeys !== [] && count(array_filter($keys, static fn ($k) => $k['CONSTRAINT_NAME'] === $userKeys[0]['CONSTRAINT_NAME'])) !== 1) {
            throw new \RuntimeException('Unexpected composite activity actor foreign key; no DDL performed.');
        }
        $indexes = $this->indexes($table);
        if ($actor[0]['IS_NULLABLE'] === 'NO') {
            // Preserve actual type, comment, indexes and all existing FK actions.
            // Captured production has no actor FK; do not invent one or drop existing keys.
            $sql = 'ALTER TABLE ' . $table . ' MODIFY COLUMN `user_id` ' . $actor[0]['COLUMN_TYPE']
                . ' NULL DEFAULT NULL COMMENT ' . $this->db->escape($actor[0]['COLUMN_COMMENT']);
            if (!$this->db->query($sql)) {
                throw new \RuntimeException('Activity actor ALTER failed; inspect catalog before retry.');
            }
        }
        foreach ($before as &$column) {
            if ($column['COLUMN_NAME'] === 'user_id') {
                $column['IS_NULLABLE'] = 'YES';
            }
        }
        unset($column);
        if ($before !== $this->columns($name) || $keys !== $this->keys($name) || $indexes !== $this->indexes($table)) {
            throw new \RuntimeException('Activity actor preservation mismatch; retain evidence and reconcile. No automatic rollback.');
        }
    }

    public function down()
    {
        throw new \RuntimeException('Forward-only: retain nullable actors and historical audits. Narrowing or assigning staff would destroy attribution.');
    }

    private function columns(string $name): array
    {
        $rows = $this->rows('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLUMN_COMMENT,CHARACTER_SET_NAME,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION', [$name]);
        // MariaDB renders SQL NULL as the string NULL in this catalog; MySQL uses PHP null.
        foreach ($rows as &$row) {
            if ($row['COLUMN_DEFAULT'] === 'NULL') {
                $row['COLUMN_DEFAULT'] = null;
            }
        }
        return $rows;
    }

    private function keys(string $name): array
    {
        return $this->rows('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.ORDINAL_POSITION,k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.UPDATE_RULE,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? ORDER BY k.CONSTRAINT_NAME,k.ORDINAL_POSITION', [$name]);
    }

    private function indexes(string $table): array
    {
        $rows = $this->rows('SHOW INDEX FROM ' . $table);
        foreach ($rows as &$row) {
            // Optimizer estimates and nullable flags legitimately change after this ALTER.
            unset($row['Cardinality']);
            if ($row['Column_name'] === 'user_id') {
                $row['Null'] = 'YES';
            }
        }
        return $rows;
    }

    private function rows(string $sql, array $binds = []): array
    {
        $query = $this->db->query($sql, $binds);
        if (!$query) {
            throw new \RuntimeException('Activity actor catalog read failed.');
        }
        return $query->getResultArray();
    }
}
