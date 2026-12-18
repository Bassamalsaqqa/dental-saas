<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class WhatsAppProviderCalls extends Migration
{
    public function up()
    {
        // No inferred historical calls or automatic cutover. Keep evidence independent
        // of notification retention, patient deletion and mutable delivery statuses.
        if (!$this->db->query('CREATE TABLE whatsapp_provider_calls (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            clinic_id INT UNSIGNED NOT NULL,
            patient_id INT UNSIGNED NULL,
            admitted_at DATETIME(6) NOT NULL,
            PRIMARY KEY (id),
            KEY clinic_window (clinic_id, admitted_at, patient_id)
        ) ENGINE=InnoDB')) {
            throw new RuntimeException('WhatsApp provider call storage unavailable.');
        }
        if (!$this->db->query('ALTER TABLE whatsapp_tenant_policies ADD COLUMN quota_history_verified_at DATETIME(6) NULL')) {
            throw new RuntimeException('WhatsApp quota cutover marker unavailable.');
        }
    }

    public function down()
    {
        throw new RuntimeException('Preserve provider call evidence. Use the verified recovery procedure.');
    }
}
