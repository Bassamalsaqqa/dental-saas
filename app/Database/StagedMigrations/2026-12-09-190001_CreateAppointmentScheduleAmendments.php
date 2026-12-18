<?php

namespace App\Database\Migrations;

use App\Services\StagedEvidenceSchema;
use CodeIgniter\Database\Migration;

final class CreateAppointmentScheduleAmendments extends Migration
{
    public function up()
    {
        $schema = new StagedEvidenceSchema($this->db);
        $schema->invalidate();
        $parentIndexed = $schema->parentIndex('appointments', 'uq_amendment_appointment_parent');
        if ($schema->exists(StagedEvidenceSchema::AMENDMENTS)) {
            $schema->verify(StagedEvidenceSchema::AMENDMENTS, allowMissingRangeIndex: true);
        }

        $appointments = $this->db->escapeIdentifiers($this->db->prefixTable('appointments'));
        $amendments = $this->db->escapeIdentifiers($this->db->prefixTable('appointment_schedule_amendments'));
        if (!$parentIndexed) {
            $this->db->query("ALTER TABLE {$appointments} ADD UNIQUE INDEX uq_amendment_appointment_parent (clinic_id, id)");
        }
        $parentKey = $this->db->escapeIdentifiers($this->db->prefixTable('fk_amendment_appointment'));
        $revisionCheck = $this->db->escapeIdentifiers($this->db->prefixTable('ck_amendment_revision'));
        $intervalCheck = $this->db->escapeIdentifiers($this->db->prefixTable('ck_amendment_interval'));
        $this->db->query("CREATE TABLE IF NOT EXISTS {$amendments} (
            clinic_id INT UNSIGNED NOT NULL,
            appointment_id INT NOT NULL,
            revision INT UNSIGNED NOT NULL,
            previous_revision INT UNSIGNED NOT NULL,
            actor_user_id INT UNSIGNED NOT NULL,
            request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            request_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            recorded_at DATETIME(6) NOT NULL,
            reason VARCHAR(500) NOT NULL,
            prior_schedule JSON NOT NULL,
            appointment_date DATE NOT NULL,
            appointment_time TIME NOT NULL,
            duration INT UNSIGNED NOT NULL,
            provider_user_id INT UNSIGNED NULL,
            chair_name VARCHAR(100) NULL,
            legacy_chair_name VARCHAR(100) NULL,
            room_id INT UNSIGNED NULL,
            room_name_snapshot VARCHAR(100) NULL,
            timezone VARCHAR(64) NOT NULL,
            start_utc DATETIME NOT NULL,
            end_utc DATETIME NOT NULL,
            PRIMARY KEY (clinic_id, appointment_id, revision),
            UNIQUE KEY uq_amendment_request (clinic_id, appointment_id, request_key),
            CONSTRAINT {$parentKey} FOREIGN KEY (clinic_id, appointment_id)
                REFERENCES {$appointments} (clinic_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT {$revisionCheck} CHECK (revision=previous_revision+1),
            CONSTRAINT {$intervalCheck} CHECK (duration>0 AND start_utc<end_utc)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $this->db->query("ALTER TABLE {$amendments} ADD INDEX IF NOT EXISTS idx_amendment_schedule_date (clinic_id, appointment_date, appointment_id, revision)");
        $schema->invalidate();
        $schema->parentIndex('appointments', 'uq_amendment_appointment_parent')
            || throw new \RuntimeException('Appointment parent key is missing after DDL.');
        $schema->verify(StagedEvidenceSchema::AMENDMENTS);
    }

    public function down()
    {
        throw new \RuntimeException('Schedule amendments are retained evidence. Recover with compatible schedule projection source.');
    }
}
