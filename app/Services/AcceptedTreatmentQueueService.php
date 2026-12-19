<?php

namespace App\Services;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

final class AcceptedTreatmentQueueService
{
    public const PAGE_SIZE = 100;

    public function __construct(private ?BaseConnection $db = null)
    {
        $this->db ??= Database::connect();
    }

    public function count(int $clinicId): int
    {
        if ($clinicId <= 0) {
            return 0;
        }

        // countAllResults() also returns zero on a failed query with DBDebug off.
        $result = $this->baseQuery($clinicId)->select('COUNT(*) AS total', false)->get();
        $row = $result ? $result->getRowArray() : null;
        if (!isset($row['total'])) {
            throw new \RuntimeException('Accepted treatment count unavailable.');
        }
        return (int) $row['total'];
    }

    public function summary(int $clinicId, int $limit = 5, int $page = 1): array
    {
        $limit = max(1, min(self::PAGE_SIZE, $limit));
        $count = $this->count($clinicId);
        $page = max(1, min($page, (int) ceil($count / $limit)));
        $offset = ($page - 1) * $limit;
        $items = $count === 0 ? [] : $this->baseQuery($clinicId)
            ->select('cp.id AS procedure_id, cp.treatment_id, cp.patient_id, cp.procedure_name, cp.tooth_numbers, cp.accepted_at, p.first_name, p.last_name, p.patient_id AS patient_number')
            ->orderBy('cp.accepted_at', 'ASC')
            ->orderBy('cp.id', 'ASC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        if (count($items) !== min($limit, $count - $offset)) {
            throw new \RuntimeException('Accepted treatment page changed during load.');
        }

        return ['count' => $count, 'items' => $items, 'page' => $page, 'per_page' => $limit];
    }

    private function baseQuery(int $clinicId): BaseBuilder
    {
        $query = $this->db->table('clinical_procedures cp')
            ->join('patients p', 'p.id = cp.patient_id AND p.clinic_id = cp.clinic_id', 'inner')
            ->where('cp.clinic_id', $clinicId)
            ->where('cp.status', 'accepted')
            ->where('cp.scheduled_appointment_id', null)
            ->where('cp.treatment_id IS NOT NULL', null, false);
        if ($this->db->fieldExists('deleted_at', 'patients')) {
            $query->where('p.deleted_at', null);
        }
        return $query;
    }
}
