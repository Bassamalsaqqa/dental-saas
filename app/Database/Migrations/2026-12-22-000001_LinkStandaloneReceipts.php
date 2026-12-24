<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Append-only noncash links. Existing receipts are never backfilled. */
final class LinkStandaloneReceipts extends Migration
{
    public function up()
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('finance_receipt_links'));
        $this->db->query("CREATE TABLE $table (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            clinic_id INT UNSIGNED NOT NULL,
            receipt_id INT UNSIGNED NOT NULL,
            invoice_id INT UNSIGNED NULL,
            void_payment_id INT UNSIGNED NULL,
            actor_id INT UNSIGNED NOT NULL,
            request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            input_hash CHAR(64) CHARACTER SET ascii NOT NULL,
            leg TINYINT UNSIGNED NOT NULL,
            operation ENUM('apply','move','release','refund','void') NOT NULL,
            amount_base DECIMAL(12,2) NOT NULL,
            currency CHAR(3) NOT NULL,
            reason VARCHAR(240) NOT NULL,
            business_date DATE NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_receipt_leg (clinic_id, request_key, leg),
            UNIQUE KEY receipt_void (clinic_id, void_payment_id),
            KEY receipt_history (clinic_id, receipt_id, id),
            KEY invoice_history (clinic_id, invoice_id, business_date),
            CHECK ((operation IN ('void','refund')) = (void_payment_id IS NOT NULL)),
            CHECK (invoice_id IS NULL OR invoice_id <> receipt_id),
            CHECK (leg >= 1 AND amount_base <> 0),
            CHECK ((operation IN ('void','refund') AND invoice_id IS NULL AND amount_base>0)
                OR (operation='apply' AND invoice_id IS NOT NULL AND amount_base>0)
                OR (operation='release' AND invoice_id IS NOT NULL AND amount_base<0)
                OR (operation='move' AND invoice_id IS NOT NULL AND leg IN (1,2) AND
                    ((leg=1 AND amount_base<0) OR (leg=2 AND amount_base>0))))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function down()
    {
        throw new \LogicException('Preserve receipt links. Reconcile posted funds before changing readers.');
    }
}
