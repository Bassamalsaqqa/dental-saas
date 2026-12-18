<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class ClinicalDoctorAttribution extends Migration
{
    public function up()
    {
        $pending = [];
        foreach (['examinations', 'treatments', 'prescriptions'] as $table) {
            $columns = array_column($this->db->query("SHOW COLUMNS FROM `$table`")->getResultArray(), null, 'Field');
            $index = $this->db->query("SHOW INDEX FROM `$table` WHERE Key_name = 'idx_clinic_doctor'")->getResultArray();
            $expected = [
                'treating_user_id' => 'int(10) unsigned',
                'treating_name_snapshot' => 'varchar(150)',
                'source_schedule_revision' => 'int(10) unsigned',
            ];
            if (!$index && !array_intersect_key($columns, $expected) && isset($columns['clinic_id'], $columns['created_by'])) {
                $pending[] = $table;
                continue;
            }
            foreach ($expected as $name => $type) {
                if (($columns[$name]['Type'] ?? null) !== $type || $columns[$name]['Null'] !== 'YES') {
                    throw new RuntimeException("Unexpected doctor attribution in $table.");
                }
            }
            if (array_column($index, 'Column_name') !== ['clinic_id', 'treating_user_id'] || (int) $index[0]['Non_unique'] !== 1) {
                throw new RuntimeException("Unexpected doctor index in $table.");
            }
        }
        $source = $this->db->query("SHOW COLUMNS FROM prescriptions WHERE Field = 'source_appointment_id'")->getRowArray();
        if ($source && ($source['Type'] !== 'int(11)' || $source['Null'] !== 'YES')) {
            throw new RuntimeException('Unexpected prescription visit source.');
        }
        $fk = $this->db->query("SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, DELETE_RULE, UPDATE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
            USING (CONSTRAINT_SCHEMA, CONSTRAINT_NAME, TABLE_NAME, REFERENCED_TABLE_NAME)
            WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'prescriptions'
            AND k.CONSTRAINT_NAME = 'fk_prescription_visit' ORDER BY ORDINAL_POSITION")->getResultArray();
        if ($fk && (array_column($fk, 'COLUMN_NAME') !== ['clinic_id', 'source_appointment_id']
            || array_column($fk, 'REFERENCED_COLUMN_NAME') !== ['clinic_id', 'id']
            || $fk[0]['REFERENCED_TABLE_NAME'] !== 'appointments'
            || $fk[0]['DELETE_RULE'] !== 'RESTRICT' || $fk[0]['UPDATE_RULE'] !== 'RESTRICT')) {
            throw new RuntimeException('Incompatible prescription appointment constraint.');
        }
        foreach ($pending as $table) {
            $this->db->query("ALTER TABLE `$table`
                ADD treating_user_id INT UNSIGNED NULL,
                ADD treating_name_snapshot VARCHAR(150) NULL,
                ADD source_schedule_revision INT UNSIGNED NULL,
                ADD INDEX idx_clinic_doctor (clinic_id, treating_user_id)");
        }
        if (!$fk) {
            $addSource = $source ? '' : 'ADD source_appointment_id INT NULL, ';
            $this->db->query("ALTER TABLE prescriptions {$addSource}
                ADD CONSTRAINT fk_prescription_visit FOREIGN KEY (clinic_id, source_appointment_id)
                REFERENCES appointments (clinic_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT");
        }
    }

    public function down()
    {
        throw new RuntimeException('Preserve clinical attribution. Use the verified recovery procedure.');
    }
}
