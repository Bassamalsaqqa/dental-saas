<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Only authenticated, linked commands belong here. Delivery stays with notifications.
 * Keep one work item per signed text event. Never copy the raw envelope or app URL.
 * Use a stable digest of the provider message ID for replay after journal retirement.
 * Resolve relative days at intake in the clinic timezone. Recheck the binding,
 * revision and current authority before processing or retrying.
 */
final class WhatsAppStaffCommands extends Migration
{
    public function up()
    {
        if (!$this->db->query("CREATE TABLE whatsapp_staff_commands (
            event_id INT UNSIGNED NOT NULL,
            message_digest BINARY(32) NOT NULL,
            clinic_id INT UNSIGNED NOT NULL,
            sender_digest BINARY(32) NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            link_revision BIGINT UNSIGNED NOT NULL,
            intent ENUM('help','schedule','slots','cash','clarify','unsupported') NOT NULL,
            locale ENUM('en','ar') NOT NULL,
            target_date DATE NULL,
            status ENUM('queued','processing','completed','cancelled','failed') NOT NULL DEFAULT 'queued',
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            available_at DATETIME(6) NOT NULL,
            claim_token BINARY(16) NULL,
            claim_until DATETIME(6) NULL,
            notification_id INT UNSIGNED NULL,
            created_at DATETIME(6) NOT NULL,
            expires_at DATETIME(6) NOT NULL,
            finished_at DATETIME(6) NULL,
            prior_event INT UNSIGNED NULL,
            journal_digest BINARY(32) NULL,
            turn_date DATE NULL,
            delivered TINYINT UNSIGNED NOT NULL DEFAULT 0,
            continuation_digest BINARY(32) NULL,
            UNIQUE KEY staff_continuation (continuation_digest),
            PRIMARY KEY (event_id),
            UNIQUE KEY staff_message (message_digest),
            UNIQUE KEY staff_reply (notification_id),
            KEY staff_due (status, available_at, event_id),
            KEY staff_expired_claim (status, claim_until),
            KEY staff_binding (clinic_id, sender_digest, link_revision),
            CONSTRAINT ck_staff_command CHECK (
                event_id > 0 AND clinic_id > 0 AND user_id > 0 AND link_revision > 0
                AND locale IN ('en','ar') AND expires_at > created_at
                AND ((intent IN ('schedule','slots','cash') AND target_date IS NOT NULL)
                    OR (intent IN ('help','clarify','unsupported') AND target_date IS NULL))
            ),
            CONSTRAINT ck_staff_claim CHECK (
                (status = 'processing' AND attempts > 0 AND claim_token IS NOT NULL AND claim_until IS NOT NULL
                    AND claim_until > available_at AND claim_until <= expires_at AND finished_at IS NULL)
                OR (status <> 'processing' AND claim_token IS NULL AND claim_until IS NULL AND (
                    (status = 'queued' AND available_at < expires_at AND finished_at IS NULL)
                    OR (status IN ('completed','cancelled','failed') AND finished_at IS NOT NULL)))
            ),
            CONSTRAINT ck_staff_reply CHECK (
                (status = 'completed' AND notification_id IS NOT NULL AND notification_id > 0)
                OR (status <> 'completed' AND notification_id IS NULL)
            )
        ) ENGINE=InnoDB")) {
            throw new RuntimeException('WhatsApp staff command storage unavailable.');
        }
    }

    public function down()
    {
        throw new RuntimeException('Preserve staff command history. Use the verified recovery procedure.');
    }
}
