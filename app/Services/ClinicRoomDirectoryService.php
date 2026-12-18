<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use DomainException;

/** Independent stable room identities. Names are display data, never resource keys. */
final class ClinicRoomDirectoryService
{
    public function __construct(private BaseConnection $db) {}

    /** Read-only advice source. Canonical writes must revalidate under clinic-first locks. */
    public function listActive(int $clinicId): array
    {
        if ($clinicId <= 0) throw new DomainException('Clinic context required.');
        if (!(new ClinicRoomSchema($this->db))->isReady()) throw new DomainException('ROOM_SCHEMA_NOT_READY');
        return $this->db->table('clinic_rooms')->select('id,clinic_id,name,is_active')
            ->where('clinic_id', $clinicId)->where('is_active', 1)->orderBy('id')->get()->getResultArray();
    }

    public function findActive(int $clinicId, int $roomId, bool $forUpdate = false): ?array
    {
        if ($roomId <= 0) return null;
        if ($forUpdate) {
            if ($clinicId <= 0 || $this->db->transDepth !== 1) throw new DomainException('Owned clinic-first transaction required.');
            $room = $this->db->query('SELECT id,clinic_id,name,is_active FROM clinic_rooms WHERE clinic_id = ? AND id = ? FOR UPDATE', [$clinicId, $roomId])->getRowArray();
            return $room && (int)$room['clinic_id'] === $clinicId && (int)$room['is_active'] === 1 ? $room : null;
        }
        if ($clinicId <= 0) throw new DomainException('Clinic context required.');
        return $this->db->table('clinic_rooms')->select('id,clinic_id,name,is_active')
            ->where('clinic_id', $clinicId)->where('id', $roomId)->where('is_active', 1)->get()->getRowArray();
    }
}
