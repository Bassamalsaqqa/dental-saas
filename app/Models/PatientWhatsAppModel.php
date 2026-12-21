<?php

namespace App\Models;

class PatientWhatsAppModel extends TenantAwareModel
{
    protected $table = 'patient_whatsapp';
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
        'username',
        'resolution_status',
        'verified_at',
        'last_error_code',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $beforeInsert = ['setClinicId'];

    public function findByPatient(int $clinicId, int $patientId): ?array
    {
        return $this->where('clinic_id', $clinicId)
            ->where('patient_id', $patientId)
            ->first();
    }

    /** Registration and callback resolution share this lock, including the first use of a number. */
    public function withIdentityLock(int $clinic, callable $write, bool $requireOwner = false): mixed
    {
        return \App\Services\ClinicalWriteTransaction::run($this->db, function () use ($clinic, $write) {
            $table = $this->db->escapeIdentifiers($this->db->prefixTable('clinics'));
            if ($clinic < 1 || !$this->db->query("SELECT id FROM $table WHERE id = ? FOR UPDATE", [$clinic])->getRowArray()) {
                throw new \RuntimeException('Missing patient contact clinic.');
            }
            return $write();
        }, $requireOwner);
    }

    /** Use a current read even when the offline journal owns an older transaction snapshot. */
    public function lockedIdentityMatches(int $clinic, array $keys): array
    {
        if (!$keys || array_diff(array_keys($keys), ['wa_number', 'bsuid', 'parent_bsuid'])) {
            throw new \InvalidArgumentException('Expected recipient identity.');
        }
        $builder = $this->db->table($this->table)->where('clinic_id', $clinic)->groupStart();
        foreach ($keys as $column => $values) {
            $builder->orWhereIn($column, $values);
        }
        $query = $builder->groupEnd()->limit(2)->getCompiledSelect();
        return $this->db->query($query.' FOR UPDATE')->getResultArray();
    }

    /** A webhook can finish after an editor has replaced the original destination. */
    public function updateMatchedIdentity(array $matched, array $changes): bool
    {
        $keys = ['clinic_id', 'patient_id', 'wa_number', 'bsuid', 'parent_bsuid'];
        $where = array_intersect_key($matched, array_flip($keys));
        if (count($where) !== count($keys) || (int) ($matched['id'] ?? 0) < 1
            || (int) $where['clinic_id'] < 1 || (int) $where['patient_id'] < 1) {
            return false;
        }

        if (!$this->where($where)->update((int) $matched['id'], $changes)) {
            return false;
        }
        if ($this->db->affectedRows() === 1) {
            return true;
        }
        // Repeated confirmations within one second can legitimately change zero columns.
        // The sender lookup can have established an earlier repeatable-read snapshot.
        $query = $this->db->table($this->table)->select('id')
            ->where(['id' => $matched['id']] + $where)->getCompiledSelect();
        return $this->db->query($query.' FOR UPDATE')->getRowArray() !== null;
    }

    public function upsertForPatient(int $clinicId, int $patientId, array $data)
    {
        $existing = $this->findByPatient($clinicId, $patientId);

        $payload = array_intersect_key($data, array_flip($this->allowedFields));
        $payload['clinic_id'] = $clinicId;
        $payload['patient_id'] = $patientId;

        if ($existing) {
            return $this->update($existing['id'], $payload);
        }

        return $this->insert($payload);
    }
}
