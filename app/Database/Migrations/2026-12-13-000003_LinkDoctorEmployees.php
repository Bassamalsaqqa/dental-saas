<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class LinkDoctorEmployees extends Migration
{
    public function up()
    {
        $this->db->resetDataCache();
        if (!$this->db->tableExists('clinic_doctor_employees')) {
            $this->db->query('CREATE TABLE clinic_doctor_employees (
                clinic_id INT UNSIGNED NOT NULL,
                user_id INT UNSIGNED NOT NULL,
                employee_id BIGINT UNSIGNED NOT NULL,
                linked_by INT UNSIGNED NOT NULL,
                linked_at DATETIME NOT NULL,
                PRIMARY KEY (user_id, clinic_id),
                UNIQUE KEY uq_doctor_employee (clinic_id, employee_id),
                CONSTRAINT fk_doctor_member FOREIGN KEY (user_id, clinic_id) REFERENCES clinic_users(user_id, clinic_id),
                CONSTRAINT fk_doctor_employee FOREIGN KEY (clinic_id, employee_id) REFERENCES clinic_employees(clinic_id, employee_id)
            ) ENGINE=InnoDB');
        }
        $fields = $this->db->query('SHOW COLUMNS FROM clinic_doctor_employees')->getResultArray();
        $expected = ['clinic_id'=>'int(10) unsigned','user_id'=>'int(10) unsigned','employee_id'=>'bigint(20) unsigned',
            'linked_by'=>'int(10) unsigned','linked_at'=>'datetime'];
        $indexes = $this->db->query('SHOW INDEX FROM clinic_doctor_employees')->getResultArray();
        $keys = [];
        foreach ($indexes as $index) {
            if (!(int) $index['Non_unique']) $keys[$index['Key_name']][] = $index['Column_name'];
        }
        $references = $this->db->query("SELECT CONCAT(COLUMN_NAME, ':', REFERENCED_TABLE_NAME, '.', REFERENCED_COLUMN_NAME) reference_key
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinic_doctor_employees'
            AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION")->getResultArray();
        if (array_column($fields, 'Type', 'Field') !== $expected || array_unique(array_column($fields, 'Null')) !== ['NO']
            || ($keys['PRIMARY'] ?? []) !== ['user_id','clinic_id'] || ($keys['uq_doctor_employee'] ?? []) !== ['clinic_id','employee_id']
            || array_column($references, 'reference_key') !== ['clinic_id:clinic_employees.clinic_id','employee_id:clinic_employees.employee_id',
                'user_id:clinic_users.user_id','clinic_id:clinic_users.clinic_id']) {
            throw new RuntimeException('Unexpected clinic doctor payroll links.');
        }
    }

    public function down()
    {
        throw new RuntimeException('Preserve verified payroll links. Use the verified recovery procedure.');
    }
}
