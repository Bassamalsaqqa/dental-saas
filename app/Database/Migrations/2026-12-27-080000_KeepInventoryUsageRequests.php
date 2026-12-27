<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Existing and treatment-owned entries have no standalone form identity. */
final class KeepInventoryUsageRequests extends Migration
{
    public function up()
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('inventory_usage'));
        if (!$this->db->query("ALTER TABLE $table
            ADD request_key CHAR(48) NULL,
            ADD request_hash CHAR(64) NULL,
            ADD UNIQUE KEY uq_usage_request (clinic_id, request_key)")) {
            throw new \RuntimeException('Could not install inventory usage replay protection.');
        }
        $this->db->resetDataCache();
    }

    public function down()
    {
        throw new \RuntimeException('Preserve recorded stock usage identities on application rollback.');
    }
}
