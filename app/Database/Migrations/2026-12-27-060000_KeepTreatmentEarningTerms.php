<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class KeepTreatmentEarningTerms extends Migration
{
    public function up()
    {
        // Separate financial evidence from clinical records. Never infer earlier agreements.
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('treatment_earning_terms'));
        if (!$this->db->query("CREATE TABLE IF NOT EXISTS $table (
            clinic_id INT UNSIGNED NOT NULL,
            treatment_id INT UNSIGNED NOT NULL,
            patient_id INT UNSIGNED NOT NULL,
            provider_user_id INT UNSIGNED NOT NULL,
            earning_basis ENUM('collected','completed') NOT NULL,
            completed_at DATETIME NOT NULL,
            PRIMARY KEY (clinic_id, treatment_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
            throw new \RuntimeException('Treatment commission storage unavailable.');
        }
        $this->db->resetDataCache();
    }

    public function down()
    {
        throw new \RuntimeException('Preserve treatment agreements when reverting application code.');
    }
}
