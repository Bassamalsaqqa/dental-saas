<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class RecordProviderDifferences extends Migration
{
    public function up()
    {
        foreach ([
            'provider_payout_payments'=>['commission_action'=>['type'=>'ENUM','constraint'=>['repayment','deduct','offset'],'null'=>true]],
            'provider_payouts'=>[
                'offset_pending'=>['type'=>'TINYINT','constraint'=>1,'default'=>0],
                'absorbed_amount'=>['type'=>'DECIMAL','constraint'=>'15,2','default'=>0],
            ],
        ] as $table=>$fields) {
            $fields = array_diff_key($fields, array_flip($this->db->getFieldNames($table)));
            if (!$fields) continue;
            if (!$this->forge->addColumn($table,$fields)) throw new \RuntimeException();
            $this->db->resetDataCache();
        }
    }

    public function down()
    {
        throw new \RuntimeException('Retain compensation decisions and their payment evidence.');
    }
}
