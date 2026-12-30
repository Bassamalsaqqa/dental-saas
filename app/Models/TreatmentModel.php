<?php

namespace App\Models;

use App\Libraries\PersonNameSearch;
use App\Libraries\TreatmentCatalog;
use CodeIgniter\Model;

class TreatmentModel extends TenantAwareModel
{
    protected $table = 'treatments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'patient_id',
        'examination_id',
        'treatment_id',
        'treatment_name',
        'treatment_type',
        'tooth_number',
        'tooth_numbers',
        'treatment_description',
        'treatment_notes',
        'materials_used',
        'cost',
        'status',
        'start_date',
        'estimated_duration',
        'completion_date',
        'end_date',
        'created_by',
        'treating_user_id', 'treating_name_snapshot', 'source_schedule_revision',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    // Dates
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    // Validation
    protected $validationRules = [
        'patient_id' => 'required|integer',
        'treatment_type' => 'required',
        'tooth_number' => 'permit_empty|string|max_length[10]',
        'treatment_description' => 'required|min_length[10]',
        'cost' => 'permit_empty|decimal|greater_than_equal_to[0]',
        'start_date' => 'required|valid_date',
        'estimated_duration' => 'required|integer|greater_than[0]',
        'status' => 'required|in_list[active,completed,cancelled,on_hold]',
    ];

    protected $validationMessages = [
        'patient_id' => [
            'required' => 'Patient is required',
            'integer' => 'Invalid patient selection'
        ],
        'treatment_type' => [
            'required' => 'Treatment type is required',
            'in_list' => 'Invalid treatment type'
        ],
        'treatment_description' => [
            'required' => 'Description is required',
            'min_length' => 'Description must be at least 10 characters long'
        ],
        'cost' => [
            'decimal' => 'Cost must be a valid decimal number',
            'greater_than_equal_to' => 'Cost cannot be negative'
        ],
        'start_date' => [
            'required' => 'Start date is required',
            'valid_date' => 'Invalid date format'
        ],
        'estimated_duration' => [
            'required' => 'Estimated duration is required',
            'integer' => 'Duration must be a valid number',
            'greater_than' => 'Duration must be greater than 0'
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
    protected $beforeInsert = ['generateTreatmentId', 'setClinicId'];
    protected $afterInsert = [];
    protected $beforeUpdate = [];
    protected $afterUpdate = [];
    protected $afterFind = [];
    protected $beforeDelete = [];
    protected $afterDelete = [];

    protected function initialize(): void
    {
        parent::initialize();
        $this->validationRules['treatment_type'] = TreatmentCatalog::validationRule();
    }

    /** Preserve the precision of the installed column and verify the exact value written. */
    public function completionValue(string $localDateTime): string
    {
        $types = array_column($this->db->getFieldData($this->table), 'type', 'name');
        return match (strtolower((string) ($types['completion_date'] ?? ''))) {
            'date' => substr($localDateTime, 0, 10),
            'datetime', 'timestamp' => $localDateTime,
            default => throw new \RuntimeException('Unsupported treatment completion column.'),
        };
    }

    /** Match usage recorded independently, in the same order on display and under the treatment lock. */
    public function reviewedUsage(int $clinicId, int $id, bool $lock): ?array
    {
        if ($clinicId <= 0 || $id <= 0 || ($lock && !$this->db->transDepth)) {
            throw new \DomainException('Invalid treatment context.');
        }
        // Unknown history must remain distinct from a reviewed empty list.
        if (!\App\Services\TreatmentStock::historyAvailable($this->db)) return null;
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('inventory_usage'));
        return $this->db->query(
            "SELECT * FROM $table WHERE clinic_id=? AND treatment_id=? ORDER BY id" . ($lock ? ' FOR UPDATE NOWAIT' : ''),
            [$clinicId, $id]
        )->getResultArray();
    }

    public function countTreatmentsByClinic($clinicId, $searchValue = null, $status = null, $type = null)
    {
        return $this->filteredTreatments($clinicId, $searchValue, $status, $type)->countAllResults();
    }

    private function withCurrentPatient(int $clinicId)
    {
        return $this->join('patients', 'patients.id = treatments.patient_id AND patients.clinic_id = treatments.clinic_id')
            ->where('patients.deleted_at', null)
            ->where('treatments.deleted_at', null)
            ->where('treatments.clinic_id', $clinicId);
    }

    /** Inventory links show only the code, patient name and procedure already visible at entry. */
    public function usageOptions(int $clinicId, string $term, int $page, ?int $id = null): array
    {
        $query = $this->withCurrentPatient($clinicId)
            ->select('treatments.id, treatments.treatment_id, treatments.treatment_name, treatments.treatment_type, patients.first_name, patients.last_name');
        if ($id !== null) {
            return $query->where('treatments.id', $id)->findAll(1);
        }
        $term = PersonNameSearch::normalize($term);
        if ($term !== '') {
            $literal = PersonNameSearch::literal($query, $term);
            $query->groupStart()
                ->like('treatments.treatment_id', $literal);
            PersonNameSearch::orWhereFullName($query, 'patients.first_name', 'patients.last_name', $term);
            $query->orLike('treatments.treatment_name', $literal);
            foreach (TreatmentCatalog::all() as $key => $name) {
                if (mb_stripos(TreatmentCatalog::displayName($key), $term) !== false) {
                    $query->orGroupStart()->where('treatments.treatment_type', $key)
                        ->where('treatments.treatment_name', $name)->groupEnd();
                }
            }
            $query->groupEnd();
        }
        return $query->orderBy('treatments.start_date', 'DESC')->orderBy('treatments.id', 'DESC')
            ->findAll(6, ($page - 1) * 5);
    }

    private function filteredTreatments($clinicId, $searchValue, $status, $type)
    {
        $builder = $this->withCurrentPatient($clinicId);
        $searchValue = PersonNameSearch::normalize((string) $searchValue);
        if ($searchValue !== '') {
            $literal = PersonNameSearch::literal($builder, $searchValue);
            $types = array_filter(array_keys(TreatmentCatalog::all()), static fn($key) =>
                mb_stripos(TreatmentCatalog::displayName($key), $searchValue) !== false);
            $builder->groupStart();
            PersonNameSearch::whereFullName($builder, 'patients.first_name', 'patients.last_name', $searchValue);
            $builder->orLike('patients.patient_id', $literal)
                ->orLike('patients.phone', $literal)
                ->orLike('treatments.treatment_type', $literal)
                ->orLike('treatments.treatment_name', $literal)
                ->orLike('treatments.status', $literal)
                ->orLike('treatments.treatment_description', $literal);
            if ($types) {
                $builder->orWhereIn('treatments.treatment_type', array_values($types));
            }
            $builder->groupEnd();
        }

        if ($status) {
            $builder->where('treatments.status', $status);
        }

        if ($type) {
            $builder->where('treatments.treatment_type', $type);
        }

        return $builder;
    }

    public function getTreatmentsByClinic($clinicId, $limit = 100, $offset = 0, $searchValue = null, $status = null, $type = null, $orderColumn = 'treatments.start_date', $orderDir = 'desc')
    {
        $builder = $this->filteredTreatments($clinicId, $searchValue, $status, $type)
            ->select('treatments.*, patients.patient_id as patient_number, patients.first_name, patients.last_name, patients.phone, patients.gender');
        return $builder->orderBy($orderColumn, $orderDir)
            ->limit($limit, $offset)
            ->findAll();
    }

    public function getTreatmentStatsByClinic($clinicId)
    {
        try {
            if ((int)$clinicId <= 0) { throw new \DomainException('Active clinic required.'); }
            $row = $this->db->table($this->table)->select("COUNT(*) AS total,
                COALESCE(SUM(status='active'),0) AS active,
                COALESCE(SUM(status='completed'),0) AS completed,
                COALESCE(SUM(status='cancelled'),0) AS cancelled,
                COALESCE(SUM(status='on_hold'),0) AS on_hold,
                COALESCE(SUM(start_date >= " . $this->db->escape(date('Y-m-01')) . " AND start_date <= " . $this->db->escape(date('Y-m-t')) . "),0) AS monthly_treatments", false)
                ->where('clinic_id', (int)$clinicId)->get()->getRowArray();
            $stats = array_map('intval', $row);
            $stats['active_treatments'] = $stats['active'];
            $stats['completed_treatments'] = $stats['completed'];
            return $stats;
        } catch (\Exception $e) {
            log_message('error', 'CLINIC_TREATMENT_STATS_FAILED');
            return [
                'total' => 0,
                'active' => 0,
                'completed' => 0,
                'cancelled' => 0,
                'on_hold' => 0,
                'monthly_treatments' => 0,
                'active_treatments' => 0,
                'completed_treatments' => 0,
            ];
        }
    }

    public function getTreatmentTypesStatsByClinic($clinicId)
    {
        return $this->select('treatment_type, COUNT(*) as count')
                    ->where('clinic_id', $clinicId)
                    ->groupBy('treatment_type')
                    ->findAll();
    }

    public function getTreatmentsWithPatientInfo()
    {
        return $this->select('treatments.*, patients.patient_id as patient_number, patients.first_name, patients.last_name, patients.phone, patients.email')
                    ->join('patients', 'patients.id = treatments.patient_id')
                    ->where('patients.clinic_id = treatments.clinic_id') // Join guard
                    ->orderBy('treatments.created_at', 'DESC')
                    ->findAll();
    }

    public function getTreatmentWithPatientInfo($id)
    {
        return $this->select('treatments.*, patients.patient_id as patient_number, patients.first_name, patients.last_name, patients.phone, patients.email, patients.date_of_birth, patients.gender, users.first_name as creator_first_name, users.last_name as creator_last_name')
                    ->join('patients', 'patients.id = treatments.patient_id AND patients.clinic_id = treatments.clinic_id')
                    ->join('users', 'users.id = treatments.created_by', 'left')
                    ->where('treatments.id', $id)
                    ->first();
    }

    public function getTreatmentWithPatientInfoByClinic($clinicId, $id)
    {
        return $this->select('treatments.*, patients.patient_id as patient_number, patients.first_name, patients.last_name, patients.phone, patients.email, patients.date_of_birth, patients.gender, users.first_name as creator_first_name, users.last_name as creator_last_name')
                    ->join('patients', 'patients.id = treatments.patient_id')
                    ->join('users', 'users.id = treatments.created_by', 'left')
                    ->where('treatments.clinic_id', $clinicId)
                    ->where('patients.clinic_id', $clinicId)
                    ->where('treatments.deleted_at', null)
                    ->where('patients.deleted_at', null)
                    ->where('treatments.id', $id)
                    ->first();
    }

    public function getTreatmentsByPatient($patientId)
    {
        return $this->where('patient_id', $patientId)
                    ->orderBy('start_date', 'DESC')
                    ->findAll();
    }

    public function getActiveTreatments()
    {
        return $this->where('status', 'active')
                    ->orderBy('start_date', 'ASC')
                    ->findAll();
    }

    public function getCompletedTreatments($startDate = null, $endDate = null)
    {
        $query = $this->where('status', 'completed');
        
        if ($startDate) {
            $query->where('completion_date >=', $startDate);
        }
        
        if ($endDate) {
            $query->where('completion_date <=', $endDate);
        }
        
        return $query->orderBy('completion_date', 'DESC')->findAll();
    }

    public function getTreatmentStats()
    {
        try {
            return [
                'total' => $this->countAllResults(),
                'active' => $this->where('status', 'active')->countAllResults(),
                'completed' => $this->where('status', 'completed')->countAllResults(),
                'cancelled' => $this->where('status', 'cancelled')->countAllResults(),
                'on_hold' => $this->where('status', 'on_hold')->countAllResults(),
                'active_treatments' => $this->where('status', 'active')->countAllResults(),
                'completed_treatments' => $this->where('status', 'completed')->countAllResults(),
            ];
        } catch (\Exception $e) {
            log_message('error', 'TREATMENT_STATS_FAILED');
            return [
                'total' => 0,
                'active' => 0,
                'completed' => 0,
                'cancelled' => 0,
                'on_hold' => 0,
                'active_treatments' => 0,
                'completed_treatments' => 0,
            ];
        }
    }

    public function getTreatmentTypesStats()
    {
        return $this->select('treatment_type, COUNT(*) as count')
                    ->groupBy('treatment_type')
                    ->findAll();
    }

    public function getTreatmentsByType()
    {
        return $this->select('treatment_type, COUNT(*) as count')
                    ->groupBy('treatment_type')
                    ->findAll();
    }

    public function getMonthlyTreatments($year = null)
    {
        if (!$year) {
            $year = date('Y');
        }

        return $this->select('MONTH(start_date) as month, COUNT(*) as count')
                    ->where('YEAR(start_date)', $year)
                    ->groupBy('MONTH(start_date)')
                    ->orderBy('month', 'ASC')
                    ->findAll();
    }

    public function getRevenueByTreatmentType($startDate = null, $endDate = null)
    {
        $query = $this->select('treatment_type, SUM(cost) as total_revenue, COUNT(*) as count')
                     ->where('status', 'completed');
        
        if ($startDate) {
            $query->where('completion_date >=', $startDate);
        }
        
        if ($endDate) {
            $query->where('completion_date <=', $endDate);
        }
        
        return $query->groupBy('treatment_type')->findAll();
    }

    public function getOverdueTreatments()
    {
        $today = date('Y-m-d');
        return $this->where('status', 'active')
                    ->where('start_date <', $today)
                    ->where('estimated_duration >', 0)
                    ->findAll();
    }

    public function searchTreatments($searchTerm)
    {
        $query = $this->select('treatments.*, patients.first_name, patients.last_name')
                    ->join('patients', 'patients.id = treatments.patient_id AND patients.clinic_id = treatments.clinic_id');
        $searchTerm = PersonNameSearch::normalize((string) $searchTerm);
        if ($searchTerm !== '') {
            $literal = PersonNameSearch::literal($query, $searchTerm);
            $query->groupStart()
                ->like('treatments.treatment_description', $literal)
                ->orLike('treatments.treatment_type', $literal);
            PersonNameSearch::orWhereFullName($query, 'patients.first_name', 'patients.last_name', $searchTerm);
            $query->groupEnd();
        }
        return $query->orderBy('treatments.created_at', 'DESC')
                    ->findAll();
    }

    public function getTreatmentsByExamination($examinationId)
    {
        return $this->where('examination_id', $examinationId)
                    ->orderBy('start_date', 'ASC')
                    ->findAll();
    }
    
    protected function generateTreatmentId(array $data)
    {
        if (!isset($data['data']['treatment_id'])) {
            $data['data']['treatment_id'] = 'TRT' . date('Ymd') . str_pad(rand(1, 999), 3, '0', STR_PAD_LEFT);
        }
        return $data;
    }
}
