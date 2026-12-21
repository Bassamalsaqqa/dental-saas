<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/** Only the index changes. As with role codes, global roles have a separate serialized writer. */
final class ScopeRoleNamesToClinic extends Migration
{
    public function up(): void
    {
        $this->scope(true);
    }

    public function down(): void
    {
        $this->scope(false);
    }

    private function scope(bool $scoped): void
    {
        if ($this->db->DBDriver !== 'MySQLi' || $this->db->transDepth !== 0) {
            throw new RuntimeException('Role name indexes require a separate MySQL or MariaDB operation.');
        }
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('roles'));
        $current = $this->scopedIndex($table);
        if ($current === $scoped) return;

        $group = $scoped ? 'clinic_id, name' : 'name';
        $duplicates = $this->db->query("SELECT 1 FROM {$table} GROUP BY {$group} HAVING COUNT(*) > 1 LIMIT 1");
        if (!$duplicates || $duplicates->getRowArray()) {
            throw new RuntimeException('Existing role names conflict with the requested index. Roles and grants were preserved.');
        }

        // One ALTER leaves no interval without uniqueness. It also checks for a concurrent duplicate.
        $change = $scoped
            ? 'ADD UNIQUE KEY roles_clinic_name (clinic_id, name), DROP INDEX name'
            : 'ADD UNIQUE KEY name (name), DROP INDEX roles_clinic_name';
        if (!$this->db->query("ALTER TABLE {$table} {$change}") || $this->scopedIndex($table) !== $scoped) {
            throw new RuntimeException('The role name index could not be verified.');
        }
    }

    private function scopedIndex(string $table): bool
    {
        $result = $this->db->query("SHOW INDEX FROM {$table}");
        if (!$result) throw new RuntimeException('Role index information unavailable.');
        $expected = ['name' => ['name'], 'roles_clinic_name' => ['clinic_id', 'name']];
        $indexes = [];
        foreach ($result->getResultArray() as $row) {
            $key = $row['Key_name'];
            if (!isset($expected[$key])) {
                if ((int) $row['Non_unique'] === 0 && $row['Column_name'] === 'name') {
                    throw new RuntimeException('An unrecognized role name constraint needs review.');
                }
                continue;
            }
            if ((int) $row['Non_unique'] !== 0 || $row['Sub_part'] !== null) {
                throw new RuntimeException('Unexpected role name index definition.');
            }
            $indexes[$key][(int) $row['Seq_in_index']] = $row['Column_name'];
        }
        if (count($indexes) !== 1) throw new RuntimeException('Expected exactly one role name constraint.');
        $key = array_key_first($indexes);
        ksort($indexes[$key]);
        if (array_values($indexes[$key]) !== $expected[$key]) {
            throw new RuntimeException('Unexpected columns in the role name index.');
        }
        return $key === 'roles_clinic_name';
    }
}
