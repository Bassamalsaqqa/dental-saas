<?php

namespace App\Models;

use CodeIgniter\Model;

class PatientModel extends TenantAwareModel
{
    private const PHONE_DIGITS = "REGEXP_REPLACE(phone, '[^0-9]', '') =";
    public const KIOSK_MATCH_LIMIT = 20;

    public function lockLivePatient(int $clinicId, int $patientId): ?array
    {
        $query = $this->forClinic($clinicId)->builder()->where('id', $patientId)
            ->where('deleted_at', null)->getCompiledSelect();
        return $this->db->query($query . ' FOR UPDATE')->getRowArray();
    }

    /** Fetch one extra match so a large collision set is never silently truncated. */
    public function kioskPhoneMatches(int $clinicId, string $digits, int $after = 0): array
    {
        if ($clinicId <= 0 || !preg_match('/^[0-9]+$/D', $digits)) {
            throw new \DomainException('Clinic and normalized phone required.');
        }

        return $this->select('id, first_name, last_name, phone')
            ->where('clinic_id', $clinicId)
            ->where('deleted_at', null)
            ->where(self::PHONE_DIGITS, $digits)
            ->where('id >', $after)
            ->orderBy('id', 'ASC')
            ->findAll(self::KIOSK_MATCH_LIMIT + 1);
    }

    /** Only on shared numbers with multiple pages. Never grant a choice based on a partial list. */
    public function kioskOtherLabels(int $clinicId, string $digits, array $page): array
    {
        if ($clinicId <= 0 || !preg_match('/^[0-9]+$/D', $digits) || !$page || count($page) > self::KIOSK_MATCH_LIMIT) {
            throw new \DomainException('Clinic, normalized phone and current page required.');
        }
        // The masking comparison also removes marks and internal whitespace. A SQL
        // first-name filter or collation-based DISTINCT can omit an ambiguous choice.
        return $this->select('first_name, last_name')
            ->where('clinic_id', $clinicId)
            ->where('deleted_at', null)
            ->where(self::PHONE_DIGITS, $digits)
            ->whereNotIn('id', array_column($page, 'id'))
            ->findAll();
    }

    /** Explicit clinic lookup; equality follows the database email collation. */
    public function emailExistsInClinic(?string $email, int $clinicId, ?int $excludePatientId = null): bool
    {
        if ($clinicId <= 0) { throw new \DomainException('Clinic context required.'); }
        $email = trim((string) $email);
        if ($email === '') { return false; }
        $query = $this->db->table($this->table)->select('id')
            ->where('clinic_id', $clinicId)->where('email', $email);
        if ($excludePatientId !== null) { $query->where('id !=', $excludePatientId); }
        return $query->limit(1)->get()->getRowArray() !== null;
    }

    public function activePhoneInClinic(int $clinicId, string $phone): bool
    {
        if ($clinicId <= 0) { throw new \DomainException('Clinic context required.'); }
        return $this->db->table($this->table)->select('id')
            ->where('clinic_id', $clinicId)->where('status', 'active')->where('deleted_at', null)
            ->where(self::PHONE_DIGITS, $phone)->limit(1)->get()->getRowArray() !== null;
    }

    protected $table = 'patients';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'patient_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'date_of_birth',
        'gender',
        'city',
        'medical_history',
        'allergies',
        'alert_has_allergies',
        'alert_allergies_details',
        'alert_taking_medications',
        'alert_medications_details',
        'alert_blood_thinners',
        'alert_blood_thinners_details',
        'alert_diabetes',
        'alert_diabetes_details',
        'alert_high_blood_pressure',
        'alert_blood_pressure_details',
        'alert_heart_condition',
        'alert_heart_condition_details',
        'alert_pregnant',
        'alert_pregnancy_details',
        'alert_anesthesia_problem',
        'alert_anesthesia_problem_details',
        'insurance_provider',
        'insurance_number',
        'notes',
        'status',
        'created_by',
        'created_at',
        'updated_at'
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $validationRules = [
        'first_name' => 'required|min_length[2]|max_length[50]',
        'last_name' => 'required|min_length[2]|max_length[50]',
        'email' => 'permit_empty|valid_email',
        'phone' => 'required|regex_match[/^\d{9,15}$/]',
        'date_of_birth' => 'required|valid_date',
        'gender' => 'required|in_list[male,female,other]'
    ];

    protected $validationMessages = [
        'first_name' => [
            'required' => 'First name is required',
            'min_length' => 'First name must be at least 2 characters long',
            'max_length' => 'First name cannot exceed 50 characters'
        ],
        'last_name' => [
            'required' => 'Last name is required',
            'min_length' => 'Last name must be at least 2 characters long',
            'max_length' => 'Last name cannot exceed 50 characters'
        ],
        'email' => [
            'valid_email' => 'Please enter a valid email address',
            'is_unique' => 'This email is already registered'
        ],
        'phone' => [
            'required' => 'Phone number is required'
        ],
        'date_of_birth' => [
            'required' => 'Date of birth is required',
            'valid_date' => 'Please enter a valid date'
        ],
        'gender' => [
            'required' => 'Gender is required',
            'in_list' => 'Please select a valid gender'
        ]
    ];

    protected $skipValidation = false;
    protected $cleanValidationRules = true;

    protected $beforeInsert = ['generatePatientId', 'setClinicId'];
    protected $beforeUpdate = [];

    protected function generatePatientId(array $data)
    {
        if (!isset($data['data']['patient_id'])) {
            $data['data']['patient_id'] = 'PAT' . date('Y') . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        }
        return $data;
    }

    public function getPatientStatsByClinic($clinicId)
    {
        try {
            $currentMonth = $this->db->escape(date('Y-m'));
            $result = $this->db->table($this->table)
                ->where('clinic_id', $clinicId)
                ->select("COUNT(*) AS total_patients,
                    COUNT(CASE WHEN status = 'active' THEN 1 END) AS active_patients,
                    COUNT(CASE WHEN DATE_FORMAT(created_at, '%Y-%m') = {$currentMonth} THEN 1 END) AS new_patients", false)
                ->get();
            $row = $result ? $result->getRowArray() : null;
            $newPatients = (int) ($row['new_patients'] ?? 0);

            return [
                'total_patients' => (int) ($row['total_patients'] ?? 0),
                'active_patients' => (int) ($row['active_patients'] ?? 0),
                'new_patients' => $newPatients,
                'monthly_patients' => $newPatients
            ];
        } catch (\Exception $e) {
            log_message('error', 'CLINIC_PATIENT_STATS_FAILED');
            return [
                'total_patients' => 0,
                'active_patients' => 0,
                'new_patients' => 0,
                'monthly_patients' => 0
            ];
        }
    }

    public function getPatientByPatientId($patientId)
    {
        return $this->where('patient_id', $patientId)->first();
    }

    public function searchPatientsByClinic($clinicId, $searchTerm = null, $limit = 20, $offset = 0)
    {
        return $this->activePatientSearch($clinicId, $searchTerm)
            ->orderBy('first_name', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($limit, $offset)
            ->findAll();
    }

    public function countSearchPatientsByClinic($clinicId, $searchTerm = null)
    {
        return $this->activePatientSearch($clinicId, $searchTerm)->countAllResults();
    }

    /** Inside a tenant-scoped search group, retain partial matches and include formatted legacy numbers. */
    public function orMatchPhone(string $query): self
    {
        $phone = \App\Services\SettingsService::normalizeToLatinDigits($query);
        $this->orLike('phone', $phone);
        $digits = preg_replace('/[+().\s-]/u', '', $phone);
        if (is_string($digits) && preg_match('/^[0-9]{9,15}$/D', $digits)) {
            $this->orWhere(self::PHONE_DIGITS, $digits);
        }
        return $this;
    }

    private function activePatientSearch($clinicId, $searchTerm)
    {
        $builder = $this->where('clinic_id', $clinicId)
                        ->where('status', 'active')->where('deleted_at', null);

        if ($searchTerm !== null && $searchTerm !== '') {
            $builder->groupStart()
                ->like('first_name', $searchTerm)
                ->orLike('last_name', $searchTerm)
                ->orLike('CONCAT(first_name, " ", last_name)', $searchTerm)
                ->orLike('email', $searchTerm)
                ->orMatchPhone($searchTerm)
                ->orLike('patient_id', $searchTerm);
            $builder->groupEnd();
        }

        return $builder;
    }

    private function applyOdontogramSearch($builder, ?string $searchValue)
    {
        if (!empty($searchValue)) {
            $builder->groupStart()
                ->like('patients.first_name', $searchValue)
                ->orLike('patients.last_name', $searchValue)
                ->orLike('CONCAT(patients.first_name, " ", patients.last_name)', $searchValue)
                ->orLike('patients.email', $searchValue)
                ->orLike('patients.phone', $searchValue)
                ->orLike('patients.patient_id', $searchValue)
                ->groupEnd();
        }

        return $builder;
    }

    private function resolveOdontogramOrderColumn(int $columnIndex): string
    {
        switch ($columnIndex) {
            case 1:
                return 'patients.phone';
            case 2:
                return 'patients.patient_id';
            case 3:
                return 'patients.date_of_birth';
            case 4:
                return 'last_visit';
            case 5:
                return 'patients.id';
            case 0:
            default:
                return 'patients.first_name';
        }
    }

    public function getOdontogramPatients(int $clinicId, ?string $searchValue, int $orderColumn, string $orderDir, int $start, int $length)
    {
        $builder = $this->db->table('patients')
            ->select('patients.*, 
                             COUNT(examinations.id) as total_examinations,
                             TIMESTAMPDIFF(YEAR, patients.date_of_birth, CURDATE()) as age,
                             (SELECT MAX(a.appointment_date) FROM appointments a WHERE a.patient_id = patients.id AND a.deleted_at IS NULL) as last_visit')
            ->join('examinations', 'examinations.patient_id = patients.id', 'left')
            ->where('patients.clinic_id', $clinicId)
            ->where('patients.deleted_at', null);

        $this->applyOdontogramSearch($builder, $searchValue);
        $builder->groupBy('patients.id');

        $orderBy = $this->resolveOdontogramOrderColumn($orderColumn);
        $builder->orderBy($orderBy, $orderDir);
        $builder->limit($length, $start);

        return $builder->get()->getResultArray();
    }

    public function countOdontogramPatients(int $clinicId, ?string $searchValue = null): int
    {
        $builder = $this->db->table('patients')
            ->select('patients.id')
            ->where('patients.clinic_id', $clinicId)
            ->where('patients.deleted_at', null);

        $this->applyOdontogramSearch($builder, $searchValue);

        return $builder->groupBy('patients.id')->countAllResults();
    }

    /**
     * Count active patients for quota enforcement.
     * Active = Not Soft Deleted AND (if status exists) Status = 'active'
     * 
     * @param int $clinicId
     * @return int
     */
    public function countActivePatientsByClinic(int $clinicId)
    {
        $builder = $this->where('clinic_id', $clinicId)
                        ->where('deleted_at', null);

        // Apply status filter only if the column exists/is supported
        if (in_array('status', $this->allowedFields)) {
            $builder->where('status', 'active');
        }

        return $builder->countAllResults();
    }
}
