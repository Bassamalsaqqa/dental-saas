<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddProviderEarningBasis extends Migration
{
    public function up()
    {
        // Install history support first. A null snapshot always retains the original agreement.
        foreach (['provider_payouts','clinic_users'] as $table) {
            if (!$this->db->fieldExists('earning_basis', $table)) {
                $column = ['type'=>'ENUM','constraint'=>['collected','completed']];
                $column += $table === 'clinic_users' ? ['default'=>'collected'] : ['null'=>true];
                if (!$this->forge->addColumn($table, ['earning_basis'=>$column])) {
                    throw new \RuntimeException('Could not add commission agreement.');
                }
                $this->db->resetDataCache();
            }
        }
    }

    public function down()
    {
        throw new \RuntimeException('Preserve historical commission agreements. Use a reviewed forward change.');
    }
}
