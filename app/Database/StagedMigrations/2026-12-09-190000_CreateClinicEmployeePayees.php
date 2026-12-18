<?php

namespace App\Database\Migrations;

use App\Services\StagedEvidenceSchema;
use CodeIgniter\Database\Migration;

final class CreateClinicEmployeePayees extends Migration
{
    public function up()
    {
        $schema = new StagedEvidenceSchema($this->db);
        $schema->invalidate();
        $schema->parentIndex('clinics');
        $parentIndexed = $schema->parentIndex('finances', 'uq_finance_employee_parent');
        foreach ([StagedEvidenceSchema::EMPLOYEES, StagedEvidenceSchema::PAYEES] as $table) {
            if ($schema->exists($table)) {
                $schema->verify($table);
            }
        }

        $clinics = $this->db->escapeIdentifiers($this->db->prefixTable('clinics'));
        $finances = $this->db->escapeIdentifiers($this->db->prefixTable('finances'));
        $employees = $this->db->escapeIdentifiers($this->db->prefixTable('clinic_employees'));
        $payees = $this->db->escapeIdentifiers($this->db->prefixTable('finance_employee_payees'));
        // Retrying after interruption can reuse the parent index or the first table.
        if (!$parentIndexed) {
            $this->db->query("ALTER TABLE {$finances} ADD UNIQUE INDEX uq_finance_employee_parent (clinic_id, id)");
        }
        $clinicKey = $this->db->escapeIdentifiers($this->db->prefixTable('fk_clinic_employee_clinic'));
        $financeKey = $this->db->escapeIdentifiers($this->db->prefixTable('fk_employee_payee_finance'));
        $employeeKey = $this->db->escapeIdentifiers($this->db->prefixTable('fk_employee_payee_employee'));
        $this->db->query("CREATE TABLE IF NOT EXISTS {$employees} (
            employee_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            clinic_id INT UNSIGNED NOT NULL,
            reference_code VARCHAR(32) NOT NULL,
            display_name VARCHAR(150) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_by INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (employee_id),
            UNIQUE KEY uq_clinic_employee (clinic_id, employee_id),
            UNIQUE KEY uq_clinic_employee_reference (clinic_id, reference_code),
            CONSTRAINT {$clinicKey} FOREIGN KEY (clinic_id)
                REFERENCES {$clinics} (id) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS {$payees} (
            clinic_id INT UNSIGNED NOT NULL,
            finance_id INT NOT NULL,
            employee_id BIGINT UNSIGNED NOT NULL,
            display_name_snapshot VARCHAR(150) NOT NULL,
            recorded_by INT UNSIGNED NOT NULL,
            recorded_at DATETIME NOT NULL,
            request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            request_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            PRIMARY KEY (clinic_id, finance_id),
            UNIQUE KEY uq_employee_payee_request (clinic_id, recorded_by, request_key),
            KEY idx_employee_payee_statement (clinic_id, employee_id, finance_id),
            CONSTRAINT {$financeKey} FOREIGN KEY (clinic_id, finance_id)
                REFERENCES {$finances} (clinic_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT {$employeeKey} FOREIGN KEY (clinic_id, employee_id)
                REFERENCES {$employees} (clinic_id, employee_id) ON DELETE RESTRICT ON UPDATE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $schema->invalidate();
        $schema->parentIndex('finances', 'uq_finance_employee_parent')
            || throw new \RuntimeException('Finance parent key is missing after DDL.');
        $schema->verify(StagedEvidenceSchema::EMPLOYEES);
        $schema->verify(StagedEvidenceSchema::PAYEES);
    }

    public function down()
    {
        throw new \RuntimeException('Employee payee evidence is retained. Disable new associations and recover with compatible source.');
    }
}
