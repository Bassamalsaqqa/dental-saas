<?php

declare(strict_types=1);

namespace App\Database\Proposals;

use CodeIgniter\Database\Migration;

/** Review only. Outside migration discovery until the installed column definitions are verified. */
final class OptionalPatientDetails extends Migration
{
    public function up(): void
    {
        $types = ['phone'=>'varchar(15)', 'date_of_birth'=>'date', 'gender'=>"enum('male','female','other')"];
        $table = $this->db->protectIdentifiers('patients', true);
        $columns = array_column($this->db->query("SHOW FULL COLUMNS FROM {$table}")->getResultArray(), null, 'Field');
        $changes = [];
        foreach ($types as $field => $type) {
            $row = $columns[$field] ?? [];
            if (($row['Type'] ?? '') !== $type || ($row['Default'] ?? null) !== null
                || ($row['Extra'] ?? '') !== '' || ($row['Comment'] ?? '') !== '') {
                throw new \RuntimeException("Review the installed patients.{$field} definition.");
            }
            if ($row['Null'] === 'YES') {
                continue;
            }
            $collation = $row['Collation'] ?? null;
            if ($collation !== null && !preg_match('/^[a-zA-Z0-9_]+$/D', $collation)) {
                throw new \RuntimeException('Unexpected patient collation.');
            }
            $suffix = $collation === null ? '' : " COLLATE {$collation}";
            $changes[] = "MODIFY COLUMN `{$field}` {$type}{$suffix} NULL DEFAULT NULL";
        }
        if ($changes) {
            $this->db->query("ALTER TABLE {$table} " . implode(', ', $changes));
        }
    }

    public function down(): void
    {
        throw new \RuntimeException('Preserve incomplete profiles. Review missing values before restoring required columns.');
    }
}
