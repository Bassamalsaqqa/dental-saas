<?php

namespace App\Models;

class TreatmentContractModel extends TenantAwareModel
{
    protected $table = 'treatment_contracts';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'patient_id',
        'examination_id',
        'status',
        'currency',
        'total_cost',
        'notes',
        'terms_conditions',
        'payment_terms',
        'duration_plan',
        'cost_details',
        'created_by',
        'signed_attachment_id',
        'signed_at',
        'signature_hash',
        'signature_meta_json'
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    protected $beforeInsert = ['setClinicId'];

    public function hasContractPdf(int $clinicId, int $contractId): bool
    {
        return $this->db->table('file_attachments')->where([
            'clinic_id'=>$clinicId, 'entity_type'=>'contract',
            'entity_id'=>$contractId, 'purpose'=>'contract_pdf',
        ])->countAllResults() > 0;
    }

    /** Eligibility in the patient list only. The signing service checks all evidence again under lock. */
    public function patientHistory(int $clinicId, int $patientId): array
    {
        $contracts = $this->db->prefixTable($this->table);
        $snapshots = $this->db->prefixTable('treatment_contract_odontogram_snapshots');
        $signatures = $this->db->prefixTable('treatment_contract_signatures');
        $files = $this->db->prefixTable('file_attachments');
        // Read evidence presence, never signature data, PDFs, or historical charts.
        $editable = "CASE WHEN status='draft'
            AND signed_at IS NULL AND signed_attachment_id IS NULL
            AND COALESCE(signature_hash, '')='' AND COALESCE(signature_meta_json, '')=''
            AND (SELECT COUNT(*) FROM $snapshots s
                WHERE s.clinic_id=$contracts.clinic_id AND s.contract_id=$contracts.id)=1
            AND NOT EXISTS (SELECT 1 FROM $signatures a
                WHERE a.clinic_id=$contracts.clinic_id AND a.contract_id=$contracts.id)
            AND NOT EXISTS (SELECT 1 FROM $files f
                WHERE f.clinic_id=$contracts.clinic_id AND f.entity_type='contract'
                AND f.entity_id=$contracts.id AND f.purpose='contract_pdf')
            THEN 1 ELSE 0 END AS intact_draft";
        return $this->select('id, created_at, status, examination_id, currency, total_cost, notes')
            ->select($editable, false)
            ->where('clinic_id', $clinicId)
            ->where('patient_id', $patientId)
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->findAll();
    }

    /** Display attribution only. Recorded creator identity is never a treating-doctor assignment. */
    public function withCreator(int $clinicId, int $contractId): ?array
    {
        return $this->select('treatment_contracts.*, users.first_name AS creator_first_name, users.last_name AS creator_last_name')
            ->join('users', 'users.id = treatment_contracts.created_by', 'left')
            ->where('treatment_contracts.clinic_id', $clinicId)
            ->where('treatment_contracts.id', $contractId)
            ->first();
    }
}
