<?php

declare(strict_types=1);

namespace App\Database\Proposals;

use CodeIgniter\Database\Migration;

/** Clinic-local arrival survives assignment of a later chair time. Existing bookings stay unmarked. */
final class WalkInArrival extends Migration
{
    public function up(): void
    {
        if (!$this->db->fieldExists('walk_in_arrived_at', 'appointments')) {
            $this->forge->addColumn('appointments', ['walk_in_arrived_at'=>['type'=>'DATETIME', 'null'=>true]]);
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        throw new \RuntimeException('Preserve recorded arrivals and resolve waiting visits before rollback.');
    }
}
