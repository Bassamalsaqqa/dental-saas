<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * One current binding per clinic and keyed sender digest. No raw address or proof.
 * Rotate the binding revision on issuance, disconnect, reassignment and withdrawal.
 * Suppression must survive a missing user and cannot be cleared by re-enrollment.
 */
final class WhatsAppStaffLinks extends Migration
{
    public function up()
    {
        if (!$this->db->query("CREATE TABLE whatsapp_staff_links (
            clinic_id INT UNSIGNED NOT NULL,
            sender_digest BINARY(32) NOT NULL,
            user_id INT UNSIGNED NULL,
            revision BIGINT UNSIGNED NOT NULL,
            state ENUM('pending','linked','revoked','suppressed') NOT NULL,
            challenge_digest BINARY(32) NULL,
            challenge_expires_at DATETIME(6) NULL,
            current_event INT UNSIGNED NULL,
            changed_at DATETIME(6) NOT NULL,
            PRIMARY KEY (clinic_id, sender_digest),
            KEY staff_user (clinic_id, user_id),
            CONSTRAINT ck_staff_binding CHECK (
                clinic_id > 0 AND revision > 0 AND
                (user_id IS NULL OR user_id > 0) AND
                (state = 'suppressed' OR user_id IS NOT NULL)
            ),
            CONSTRAINT ck_staff_proof CHECK (
                (state = 'pending' AND challenge_digest IS NOT NULL AND challenge_expires_at IS NOT NULL
                    AND challenge_expires_at > changed_at)
                OR (state IN ('linked','revoked','suppressed') AND challenge_digest IS NULL AND challenge_expires_at IS NULL)
            )
        ) ENGINE=InnoDB")) {
            throw new RuntimeException('WhatsApp staff link storage unavailable.');
        }
    }

    public function down()
    {
        throw new RuntimeException('Preserve staff withdrawals and revocations. Use the verified recovery procedure.');
    }
}
