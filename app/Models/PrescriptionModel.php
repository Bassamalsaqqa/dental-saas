<?php

namespace App\Models;

use App\Libraries\ApiRuntimeContext;
use App\Libraries\RecordRevision;
use CodeIgniter\Exceptions\PageNotFoundException;
use App\Libraries\PersonNameSearch;
use DomainException;

class PrescriptionModel extends TenantAwareModel
{
    protected $table = 'prescriptions';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'prescription_id',
        'patient_id',
        'medication_name',
        'dosage',
        'frequency',
        'duration',
        'instructions',
        'prescribed_date',
        'expiry_date',
        'status',
        'notes',
        'created_by',
        'source_appointment_id', 'treating_user_id', 'treating_name_snapshot', 'source_schedule_revision',
        'created_at',
        'updated_at'
    ];

    // Dates
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    // Validation
    protected $validationRules = [
        'patient_id' => 'required|integer',
        'medication_name' => 'required|min_length[2]',
        'dosage' => 'permit_empty',
        'frequency' => 'permit_empty',
        'duration' => 'permit_empty',
        'instructions' => 'permit_empty|min_length[10]',
        'prescribed_date' => 'required|valid_date',
        'expiry_date' => 'required|valid_date',
        'status' => 'required|in_list[active,expired,cancelled,pending]',
    ];

    protected $validationMessages = [
        'patient_id' => [
            'required' => 'Patient is required',
            'integer' => 'Invalid patient selection'
        ],
        'medication_name' => [
            'required' => 'Medication data is required',
            'min_length' => 'Medication data must be valid'
        ],
        'instructions' => [
            'min_length' => 'Prescription.instructions_min_length'
        ],
        'prescribed_date' => [
            'required' => 'Prescribed date is required',
            'valid_date' => 'Invalid date format'
        ],
        'expiry_date' => [
            'required' => 'Prescription.expiry_required',
            'valid_date' => 'Prescription.expiry_invalid'
        ],
        'status' => [
            'required' => 'Status is required',
            'in_list' => 'Invalid status'
        ]
    ];

    protected $skipValidation = false;
    protected $cleanValidationRules = true;

    // Callbacks
    protected $allowCallbacks = true;
    protected $beforeInsert = ['generatePrescriptionId', 'setClinicId', 'validateActiveClinicPatientForInsert'];
    protected $afterInsert = [];
    protected $beforeUpdate = ['enforceTenantScope', 'validateActiveClinicPatientForUpdate'];
    protected $afterUpdate = [];
    protected $afterFind = [];
    protected $beforeDelete = ['enforceTenantScope'];
    protected $afterDelete = [];

    protected function resolveActiveClinicId(): int
    {
        $clinicId = ApiRuntimeContext::getClinicId();
        if (!$clinicId) {
            $clinicId = session()->get('active_clinic_id');
        }
        $clinicId = is_numeric($clinicId) ? (int) $clinicId : 0;
        if ($clinicId <= 0) {
            log_message('error', "TENANT_CONTEXT_MISSING: Active clinic is required for {$this->table}.");
            throw PageNotFoundException::forPageNotFound('Access Denied: Tenant context required.');
        }

        return $clinicId;
    }

    protected function assertPatientBelongsToClinic(mixed $rawPatientId, int $clinicId): void
    {
        if ((!is_int($rawPatientId) && !is_string($rawPatientId))
            || !preg_match('/^[1-9][0-9]*$/D', (string) $rawPatientId)
            || strlen((string) $rawPatientId) > 10
            || (float) $rawPatientId > 2147483647) {
            throw new DomainException('Selected patient does not belong to the active clinic.');
        }

        $patientId = (int) $rawPatientId;
        $patient = $this->db->table('patients')
            ->select('id')
            ->where('id', $patientId)
            ->where('clinic_id', $clinicId)
            ->limit(1)
            ->get()
            ->getRowArray();

        if (!$patient) {
            throw new DomainException('Selected patient does not belong to the active clinic.');
        }
    }

    protected function validateActiveClinicPatientForInsert(array $data): array
    {
        if (!$this->checkTenantScope) {
            return $data;
        }

        $clinicId = $this->resolveActiveClinicId();
        $row = $data['data'] ?? [];
        if (array_key_exists('clinic_id', $row) && (int) $row['clinic_id'] !== $clinicId) {
            throw new DomainException('Prescription clinic does not match the active clinic.');
        }

        $this->assertPatientBelongsToClinic($row['patient_id'] ?? null, $clinicId);
        return $data;
    }

    public static function editRevision(array $prescription): string
    {
        return RecordRevision::of('prescription-edit', $prescription);
    }

    public function updateForPatient(int $clinicId, int $id, array $data, array $input = [], ?callable $audit = null, ?int $actor = null): bool
    {
        if ($this->db->transDepth || !$this->db->transBegin()) {
            throw new DomainException(lang('DoctorScheduleSettings.saveFailed'));
        }
        try {
            $owner = $this->db->query('SELECT patient_id FROM prescriptions WHERE clinic_id = ? AND id = ?',
                [$clinicId, $id])->getRowArray();
            $old = (int) ($owner['patient_id'] ?? 0);
            \App\Services\PatientWriteLock::acquire($this->db, $clinicId, $old, (int) $data['patient_id']);
            $current = $this->db->query('SELECT * FROM prescriptions
                WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE', [$clinicId, $id])->getRowArray();
            if (!$current || (int) $current['patient_id'] !== $old) {
                throw new \App\Libraries\RecordChanged();
            }
            if ($current['source_appointment_id'] !== null && (int) $current['patient_id'] !== (int) $data['patient_id']) {
                throw new DomainException(lang('DoctorScheduleSettings.linkedPatient'));
            }
            RecordRevision::check($input['record_revision'] ?? null, self::editRevision($current));
            $data += (new \App\Services\ClinicalAppointmentContextService($this->db))->correction(
                $clinicId, 'prescription', $id, $current, $input
            );
            if (!$this->update($id, $data)) {
                throw new DomainException(lang('DoctorScheduleSettings.saveFailed'));
            }
            (new \App\Services\ClinicalVersions($this->db))->retain('prescription', $current, $actor ?? (int)session('user_id'));
            if (($audit && !$audit($id)) || (int) $this->db->transDepth !== 1
                || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new DomainException(lang('DoctorScheduleSettings.saveFailed'));
            }
            return true;
        } catch (\Throwable $e) {
            if ($this->db->transDepth) $this->db->transRollback();
            throw $e;
        }
    }

    protected function validateActiveClinicPatientForUpdate(array $data): array
    {
        if (!$this->checkTenantScope) {
            return $data;
        }

        $clinicId = $this->resolveActiveClinicId();
        $row = $data['data'] ?? [];
        if (array_key_exists('clinic_id', $row) && (int) $row['clinic_id'] !== $clinicId) {
            throw new DomainException('Prescription clinic does not match the active clinic.');
        }

        if (array_key_exists('patient_id', $row)) {
            $this->assertPatientBelongsToClinic($row['patient_id'], $clinicId);
        }

        return $data;
    }

    protected function generatePrescriptionId(array $data)
    {
        if (!isset($data['data']['prescription_id'])) {
            // Generate a unique prescription ID: RX-{YYYYMMDD}-{UniqueHash}
            $data['data']['prescription_id'] = 'RX-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));
        }
        return $data;
    }

    public function countPrescriptionsByClinic($clinicId, $searchValue = null)
    {
        $builder = $this->join('patients', 'patients.id = prescriptions.patient_id AND patients.clinic_id = prescriptions.clinic_id AND patients.deleted_at IS NULL', 'left')
                        ->where('prescriptions.deleted_at', null)
                        ->where('prescriptions.clinic_id', $clinicId);

        $searchValue = PersonNameSearch::normalize((string) ($searchValue ?? ''));
        if ($searchValue !== '') {
            $literal = PersonNameSearch::literal($builder, $searchValue);
            $builder->groupStart()
                ->like('prescriptions.id', $literal);
            PersonNameSearch::orWhereFullName($builder, 'patients.first_name', 'patients.last_name', $searchValue);
            $builder->orLike('patients.phone', $literal)
                ->orLike('prescriptions.medication_name', $literal)
                ->orLike('prescriptions.instructions', $literal)
                ->groupEnd();
        }

        return $builder->countAllResults();
    }

    public function getPrescriptionsByClinic($clinicId, $limit = 10, $offset = 0, $searchValue = null, $orderColumn = 'prescriptions.id', $orderDir = 'desc')
    {
        $builder = $this->select('prescriptions.*, patients.id as matched_patient_id, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone')
                        ->join('patients', 'patients.id = prescriptions.patient_id AND patients.clinic_id = prescriptions.clinic_id AND patients.deleted_at IS NULL', 'left')
                        ->where('prescriptions.deleted_at', null)
                        ->where('prescriptions.clinic_id', $clinicId);

        $searchValue = PersonNameSearch::normalize((string) ($searchValue ?? ''));
        if ($searchValue !== '') {
            $literal = PersonNameSearch::literal($builder, $searchValue);
            $builder->groupStart()
                ->like('prescriptions.id', $literal);
            PersonNameSearch::orWhereFullName($builder, 'patients.first_name', 'patients.last_name', $searchValue);
            $builder->orLike('patients.phone', $literal)
                ->orLike('prescriptions.medication_name', $literal)
                ->orLike('prescriptions.instructions', $literal)
                ->groupEnd();
        }

        return $builder->orderBy($orderColumn, $orderDir)
            ->limit($limit, $offset)
            ->findAll();
    }

    public function getPrescriptionWithPatientInfo($id)
    {
        return $this->select('prescriptions.*, patients.first_name, patients.last_name, patients.phone, patients.email, patients.date_of_birth, patients.gender')
                    ->join('patients', 'patients.id = prescriptions.patient_id AND patients.clinic_id = prescriptions.clinic_id')
                    ->where('prescriptions.id', $id)
                    ->first();
    }

    public function getPrescriptionsByPatient($patientId)
    {
        return $this->select('prescriptions.*')
                    ->join('patients', 'patients.id = prescriptions.patient_id AND patients.clinic_id = prescriptions.clinic_id')
                    ->where('prescriptions.patient_id', $patientId)
                    ->orderBy('prescriptions.prescribed_date', 'DESC')
                    ->findAll();
    }

    public function getActivePrescriptions()
    {
        return $this->where('status', 'active')
                    ->where('expiry_date >', date('Y-m-d'))
                    ->orderBy('prescribed_date', 'DESC')
                    ->findAll();
    }

    public function getExpiredPrescriptions()
    {
        return $this->where('expiry_date <', date('Y-m-d'))
                    ->where('status', 'active')
                    ->orderBy('expiry_date', 'DESC')
                    ->findAll();
    }

    public function getExpiringPrescriptions($days = 7)
    {
        $expiryDate = date('Y-m-d', strtotime("+{$days} days"));
        return $this->where('expiry_date <=', $expiryDate)
                    ->where('expiry_date >=', date('Y-m-d'))
                    ->where('status', 'active')
                    ->orderBy('expiry_date', 'ASC')
                    ->findAll();
    }

    public function getPrescriptionStats()
    {
        return [
            'total' => $this->countAllResults(),
            'active' => $this->where('status', 'active')->countAllResults(),
            'expired' => $this->where('status', 'expired')->countAllResults(),
            'cancelled' => $this->where('status', 'cancelled')->countAllResults(),
        ];
    }

    public function getMedicationStats()
    {
        return $this->select('medication_name, COUNT(*) as count')
                    ->groupBy('medication_name')
                    ->orderBy('count', 'DESC')
                    ->findAll();
    }

    public function getMonthlyPrescriptions($year = null)
    {
        if (!$year) {
            $year = date('Y');
        }

        return $this->select('MONTH(prescribed_date) as month, COUNT(*) as count')
                    ->where('YEAR(prescribed_date)', $year)
                    ->groupBy('MONTH(prescribed_date)')
                    ->orderBy('month', 'ASC')
                    ->findAll();
    }

    public function searchPrescriptions($searchTerm)
    {
        $query = $this->select('prescriptions.*, patients.first_name, patients.last_name')
                    ->join('patients', 'patients.id = prescriptions.patient_id AND patients.clinic_id = prescriptions.clinic_id');
        $searchTerm = PersonNameSearch::normalize((string) $searchTerm);
        if ($searchTerm !== '') {
            $literal = PersonNameSearch::literal($query, $searchTerm);
            $query->groupStart()
                ->like('prescriptions.medication_name', $literal)
                ->orLike('prescriptions.instructions', $literal);
            PersonNameSearch::orWhereFullName($query, 'patients.first_name', 'patients.last_name', $searchTerm);
            $query->groupEnd();
        }
        return $query->orderBy('prescriptions.created_at', 'DESC')
                    ->findAll();
    }

    public function getPrescriptionsByDateRange($startDate, $endDate)
    {
        return $this->where('prescribed_date >=', $startDate)
                    ->where('prescribed_date <=', $endDate)
                    ->orderBy('prescribed_date', 'DESC')
                    ->findAll();
    }

    public function updateExpiredStatus()
    {
        $today = date('Y-m-d');
        return $this->where('expiry_date <', $today)
                    ->where('status', 'active')
                    ->set('status', 'expired')
                    ->update();
    }

    public function getPrescriptionHistory($patientId, $limit = 10)
    {
        return $this->select('prescriptions.*')
                    ->join('patients', 'patients.id = prescriptions.patient_id AND patients.clinic_id = prescriptions.clinic_id')
                    ->where('prescriptions.patient_id', $patientId)
                    ->orderBy('prescriptions.prescribed_date', 'DESC')
                    ->limit($limit)
                    ->findAll();
    }
}
