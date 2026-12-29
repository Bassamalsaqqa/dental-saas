<?php

namespace App\Models;

class WhatsAppOptoutModel extends TenantAwareModel
{
    protected $table = 'whatsapp_optouts';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'patient_id',
        'wa_number',
        'bsuid',
        'parent_bsuid',
        'source',
        'created_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = '';

    protected $beforeInsert = ['setClinicId'];

    /** Identity verification is not renewed consent. Keep patient and address STOPs independent. */
    public function blocksRecipient(int $clinicId, ?int $patientId, array $identity): bool
    {
        $number = trim((string) ($identity['wa_number'] ?? ''));
        $bsuid = trim((string) ($identity['bsuid'] ?? ''));
        $parent = trim((string) ($identity['parent_bsuid'] ?? ''));
        if ($clinicId <= 0 || ($patientId <= 0 && $number === '' && $bsuid === '' && $parent === '')) {
            return true;
        }

        $query = $this->select('id')->where('clinic_id', $clinicId)->groupStart();
        if ($patientId > 0) {
            $query->orWhere('patient_id', $patientId);
        }
        if ($number !== '') {
            // Patient edits store +digits, while inbound messages and transport use digits.
            $numbers = [$number];
            if (preg_match('/^\+?([0-9]+)$/D', $number, $match)) {
                $numbers = [$match[1], '+' . $match[1]];
            }
            $query->orWhereIn('wa_number', $numbers);
        }
        if ($bsuid !== '') {
            $query->orWhere('bsuid', $bsuid);
        }
        if ($parent !== '') {
            $query->orWhere('parent_bsuid', $parent);
        }

        return $query->groupEnd()->first() !== null;
    }

    public function getControlPlaneRecentOptouts(int $limit = 50, ?int $clinic = null): array
    {
        $limit = max(1, min($limit, 200));

        $query = $this->withoutTenantScope();
        if ($clinic !== null) $query->where('whatsapp_optouts.clinic_id', $clinic);
        return $query->select('whatsapp_optouts.clinic_id, whatsapp_optouts.created_at, whatsapp_optouts.wa_number,
                whatsapp_optouts.bsuid, whatsapp_optouts.parent_bsuid, clinics.name AS clinic_name')
            ->join('clinics', 'clinics.id = whatsapp_optouts.clinic_id', 'left')
            ->orderBy('whatsapp_optouts.id', 'DESC')
            ->limit($limit)
            ->findAll();
    }

    public function countSince(string $since): int
    {
        $result = $this->withoutTenantScope()->selectCount('id', 'total')
            ->where('created_at >=', $since)
            ->get();
        $row = $result ? $result->getRowArray() : null;
        if (!isset($row['total'])) {
            throw new \CodeIgniter\Database\Exceptions\DatabaseException('WhatsApp count unavailable');
        }

        return (int) $row['total'];
    }
}
