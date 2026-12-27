<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** A null price preserves the original charge on existing invoices. */
final class KeepInvoiceLinePrice extends Migration
{
    public function up()
    {
        $this->db->resetDataCache();
        if (!$this->db->fieldExists('invoice_price', 'clinical_charge_lines')) {
            $this->forge->addColumn('clinical_charge_lines', [
                'invoice_price'=>['type'=>'DECIMAL', 'constraint'=>'12,2', 'null'=>true],
            ]);
            $this->db->resetDataCache();
        }
    }

    public function down()
    {
        throw new \RuntimeException('Keep issued invoice prices when rolling back application code.');
    }
}
