<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class KeepClinicalVersions extends Migration
{
    public function up()
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('clinical_versions'));
        if (!$this->db->query("CREATE TABLE IF NOT EXISTS $table (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            clinic_id INT UNSIGNED NOT NULL,
            patient_id INT UNSIGNED NOT NULL,
            record_kind VARCHAR(20) NOT NULL,
            record_id INT UNSIGNED NOT NULL,
            changed_by INT UNSIGNED NOT NULL,
            changed_at DATETIME NOT NULL,
            previous_json LONGTEXT NOT NULL,
            KEY versions_by_record (clinic_id, patient_id, record_kind, record_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
            throw new \RuntimeException('Clinical version storage unavailable.');
        }
        $this->db->resetDataCache();
    }

    public function down()
    {
        throw new \RuntimeException('Retain the clinical history when reverting application code.');
    }
}
