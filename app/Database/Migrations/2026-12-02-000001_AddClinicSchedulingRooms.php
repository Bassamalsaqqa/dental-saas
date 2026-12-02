<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Services\ClinicRoomSchema;
use CodeIgniter\Database\Migration;
use RuntimeException;

/** Additive source only: no label mapping, row creation, backfill or feature activation. */
final class AddClinicSchedulingRooms extends Migration
{
    public function up()
    {
        $schema = new ClinicRoomSchema($this->db);
        $state = $schema->preflight();
        foreach (['room_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'room_name_snapshot' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true]] as $name => $definition) {
            if (!$state[$name] && !$this->forge->addColumn('appointments', [$name => $definition])) throw new RuntimeException('Room reference expansion failed.');
        }
        if (!$state['indexed'] && !$this->db->query('CREATE INDEX ' . ClinicRoomSchema::INDEX . ' ON '
            . $this->db->escapeIdentifiers($this->db->prefixTable('appointments')) . ' (clinic_id,room_id,appointment_date,status)')) throw new RuntimeException('Room scheduling index expansion failed.');
        if (!$state['rooms']) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
                'clinic_id' => ['type' => 'INT', 'unsigned' => true],
                'name' => ['type' => 'VARCHAR', 'constraint' => 100],
                'is_active' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['clinic_id','is_active','id'], false, false, ClinicRoomSchema::ROOM_INDEX);
            if (!$this->forge->createTable('clinic_rooms', false, ['ENGINE' => 'InnoDB'])) throw new RuntimeException('Room table expansion failed.');
        }
        if (!$schema->isReady()) throw new RuntimeException('Room expansion verification failed.');
    }

    public function down()
    {
        throw new RuntimeException('Room expansion retained; object ownership is unproven. Automatic rollback refused.');
    }
}
