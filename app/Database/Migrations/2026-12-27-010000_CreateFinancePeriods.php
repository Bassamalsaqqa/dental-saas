<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateFinancePeriods extends Migration
{
    public function up()
    {
        // No clinic is closed and no role receives reopening authority on upgrade.
        $permission = ['module'=>'finance', 'action'=>'reopen_period'];
        if (!$this->db->table('permissions')->where($permission)->countAllResults()
            && !$this->db->table('permissions')->insert($permission + [
                'name'=>'Reopen financial periods', 'description'=>'Reopen the last closed financial period with a reason.',
            ])) throw new \RuntimeException('Period permission unavailable.');

        $this->forge->addField([
            'id'=>['type'=>'INT','unsigned'=>true,'auto_increment'=>true],
            'clinic_id'=>['type'=>'INT','unsigned'=>true],
            'through_day'=>['type'=>'DATE'],
            'reopened_at'=>['type'=>'DATETIME','null'=>true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['clinic_id','reopened_at','id']);
        $this->forge->createTable('finance_periods', true);
        $this->db->resetDataCache();
    }

    public function down()
    {
        throw new \RuntimeException('Retain period history and grants. Use a reviewed forward change.');
    }
}
