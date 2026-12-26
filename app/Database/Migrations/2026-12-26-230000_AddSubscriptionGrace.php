<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Existing subscriptions receive no additional service days. */
final class AddSubscriptionGrace extends Migration
{
    public function up()
    {
        $this->db->resetDataCache();
        if (!$this->db->fieldExists('grace_days', 'clinic_subscriptions')) {
            $this->forge->addColumn('clinic_subscriptions', [
                'grace_days'=>['type'=>'SMALLINT', 'unsigned'=>true, 'default'=>0, 'null'=>false],
            ]);
            $this->db->resetDataCache();
        }
    }

    public function down()
    {
        if ($this->db->table('clinic_subscriptions')->where('grace_days !=', 0)->countAllResults()) {
            throw new \RuntimeException('Preserve configured subscription grace periods.');
        }
        $this->forge->dropColumn('clinic_subscriptions', 'grace_days');
    }
}
