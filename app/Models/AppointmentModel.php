<?php

namespace App\Models;

use CodeIgniter\Model;

class AppointmentModel extends TenantAwareModel
{
    protected $table = 'appointments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'patient_id',
        'provider_user_id',
        'room_id',
        'room_name_snapshot',
        'appointment_id',
        'appointment_date',
        'appointment_time',
        'duration',
        'appointment_type',
        'chair_name',
        'status',
        'notes',
        'created_by',
        'created_at',
        'updated_at'
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $validationRules = [
        'patient_id' => 'required|integer',
        'appointment_date' => 'required|valid_date',
        'appointment_time' => 'required',
        'duration' => 'required|integer|greater_than[0]',
        'appointment_type' => 'required|in_list[consultation,treatment,follow_up,emergency,cleaning,checkup]',
        'chair_name' => 'permit_empty|max_length[100]',
        'provider_user_id' => 'permit_empty|integer',
        'room_id' => 'permit_empty|integer',
        'room_name_snapshot' => 'permit_empty|max_length[100]',
        'status' => 'required|in_list[scheduled,confirmed,arrived,ready,in_chair,checkout,completed,cancelled,no_show]'
    ];

    protected $validationMessages = [
        'patient_id' => [
            'required' => 'Patient is required',
            'integer' => 'Invalid patient selection'
        ],
        'appointment_date' => [
            'required' => 'Appointment date is required',
            'valid_date' => 'Please enter a valid date'
        ],
        'appointment_time' => [
            'required' => 'Appointment time is required'
        ],
        'duration' => [
            'required' => 'Duration is required',
            'integer' => 'Duration must be a valid number',
            'greater_than' => 'Duration must be greater than 0'
        ],
        'appointment_type' => [
            'required' => 'Appointment type is required',
            'in_list' => 'Please select a valid appointment type'
        ],
        'chair_name' => [
            'required' => 'Chair/room is required',
            'max_length' => 'Chair/room name is too long'
        ],
        'status' => [
            'required' => 'Status is required',
            'in_list' => 'Please select a valid status'
        ]
    ];

    protected $skipValidation = false;
    protected $cleanValidationRules = true;

    protected $beforeInsert = ['generateAppointmentId', 'setClinicId'];
    protected $beforeUpdate = [];

    protected function generateAppointmentId(array $data)
    {
        if (!isset($data['data']['appointment_id'])) {
            $data['data']['appointment_id'] = 'APT' . date('Ymd') . str_pad(rand(1, 999), 3, '0', STR_PAD_LEFT);
        }
        return $data;
    }

    public function scheduleBuilder(?int $clinicId = null, ?string $start = null, ?string $end = null): \CodeIgniter\Database\BaseBuilder
    {
        return (new \App\Services\AppointmentEffectiveSchedule($this->db))->builder(clinicId: $clinicId, start: $start, end: $end);
    }

    public function getAppointmentsByClinic($clinicId, $limit = 10, $offset = 0, $search = '', $status = '')
    {
        $query = $this->scheduleBuilder()->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointments.clinic_id', $clinicId)
            ->where('patients.clinic_id', $clinicId); // Extra join guard
        
        // Apply search filter
        if (!empty($search)) {
            $query->groupStart()
                ->like('patients.first_name', $search)
                ->orLike('patients.last_name', $search)
                ->orLike('patients.phone', $search)
                ->orLike('patients.email', $search)
                ->orLike('appointments.appointment_type', $search)
                ->orLike('appointments.notes', $search)
                ->groupEnd();
        }
        
        // Apply status filter
        if (!empty($status)) {
            $query->where('appointments.status', $status);
        }
        
        return $query->orderBy('appointment_date', 'DESC')
            ->orderBy('appointment_time', 'ASC')
            ->limit($limit, $offset)
            ->get()->getResultArray();
    }

    public function countAppointmentsByClinic($clinicId, $search = '', $status = '')
    {
        $query = $this->select('COUNT(*) as total')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointments.clinic_id', $clinicId)
            ->where('patients.clinic_id', $clinicId); // Extra join guard
        
        // Apply search filter
        if (!empty($search)) {
            $query->groupStart()
                ->like('patients.first_name', $search)
                ->orLike('patients.last_name', $search)
                ->orLike('patients.phone', $search)
                ->orLike('patients.email', $search)
                ->orLike('appointments.appointment_type', $search)
                ->orLike('appointments.notes', $search)
                ->groupEnd();
        }
        
        // Apply status filter
        if (!empty($status)) {
            $query->where('appointments.status', $status);
        }
        
        $result = $query->get()->getRow();
        return $result ? $result->total : 0;
    }

    public function getAppointmentStatsByClinic($clinicId)
    {
        try {
            $base = $this->scheduleBuilder()
                ->where('clinic_id', $clinicId);

            return [
                'total_appointments' => (clone $base)->countAllResults(),
                'today_appointments' => (clone $base)->where('appointments.appointment_date', date('Y-m-d'))->countAllResults(),
                'upcoming_appointments' => (clone $base)->where('appointment_date >=', date('Y-m-d'))->where('status', 'scheduled')->countAllResults(),
                'completed_appointments' => (clone $base)->where('status', 'completed')->countAllResults(),
                'cancelled_appointments' => (clone $base)->where('status', 'cancelled')->countAllResults()
            ];
        } catch (\Exception $e) {
            log_message('error', 'Appointment stats error: ' . $e->getMessage());
            return [
                'total_appointments' => 0,
                'today_appointments' => 0,
                'upcoming_appointments' => 0,
                'completed_appointments' => 0,
                'cancelled_appointments' => 0
            ];
        }
    }

    public function getUpcomingAppointmentsByClinic($clinicId, $limit = 10)
    {
        try {
            return $this->scheduleBuilder()->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
                ->join('patients', 'patients.id = appointments.patient_id')
                ->where('appointments.clinic_id', $clinicId)
                ->where('patients.clinic_id', $clinicId)
                ->where('appointments.appointment_date >=', date('Y-m-d'))
                ->where('appointments.status', 'scheduled')
                ->orderBy('appointments.appointment_date', 'ASC')
                ->orderBy('appointments.appointment_time', 'ASC')
                ->limit($limit)
                ->get()->getResultArray();
        } catch (\Exception $e) {
            log_message('error', 'Upcoming appointments error: ' . $e->getMessage());
            return [];
        }
    }

    public function getAppointmentsByDateByClinic($clinicId, $date)
    {
        return $this->scheduleBuilder((int) $clinicId, $date, $date)->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointments.clinic_id', $clinicId)
            ->where('patients.clinic_id', $clinicId) // Join guard
            ->where('appointments.appointment_date', $date)
            ->orderBy('appointment_time', 'ASC')
            ->get()->getResultArray();
    }

    public function getFutureAppointmentsByClinic($clinicId, $limit = 5)
    {
        return $this->scheduleBuilder()->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointments.clinic_id', $clinicId)
            ->where('patients.clinic_id', $clinicId)
            ->where('appointments.appointment_date >', date('Y-m-d'))
            ->whereIn('appointments.status', ['scheduled', 'confirmed'])
            ->orderBy('appointments.appointment_date', 'ASC')
            ->orderBy('appointments.appointment_time', 'ASC')
            ->limit($limit)
            ->get()->getResultArray();
    }

    public function countFutureAppointmentsByClinic($clinicId): int
    {
        return $this->scheduleBuilder()->where('clinic_id', $clinicId)
            ->where('appointment_date >', date('Y-m-d'))
            ->whereIn('status', ['scheduled', 'confirmed'])
            ->countAllResults();
    }

    public function getCalendarAppointmentsByClinic($clinicId, $startDate, $endDate)
    {
        return $this->scheduleBuilder((int) $clinicId, $startDate, $endDate)->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->join('users', 'users.id = appointments.created_by', 'left')
            ->where('appointments.clinic_id', $clinicId)
            ->where('patients.clinic_id', $clinicId) // Join guard
            ->where('appointment_date >=', $startDate)
            ->where('appointment_date <=', $endDate)
            ->orderBy('appointment_date', 'ASC')
            ->orderBy('appointment_time', 'ASC')
            ->get()->getResultArray();
    }

    public function getAppointmentWithPatient($appointmentId, $clinicId = null)
    {
        $builder = $this->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->join('users', 'users.id = appointments.created_by', 'left')
            ->where('appointments.id', $appointmentId);

        if ($clinicId) {
            $builder->where('appointments.clinic_id', $clinicId);
        }

        return $builder->first();
    }

    public function getAppointmentsByDate($date)
    {
        return $this->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointments.appointment_date', $date)
            ->orderBy('appointment_time', 'ASC')
            ->findAll();
    }

    public function getAllAppointments($limit = 10, $offset = 0, $search = '', $status = '')
    {
        $query = $this->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
            ->join('patients', 'patients.id = appointments.patient_id');
        
        // Apply search filter
        if (!empty($search)) {
            $query->groupStart()
                ->like('patients.first_name', $search)
                ->orLike('patients.last_name', $search)
                ->orLike('patients.phone', $search)
                ->orLike('patients.email', $search)
                ->orLike('appointments.appointment_type', $search)
                ->orLike('appointments.notes', $search)
                ->groupEnd();
        }
        
        // Apply status filter
        if (!empty($status)) {
            $query->where('appointments.status', $status);
        }
        
        return $query->orderBy('appointment_date', 'DESC')
            ->orderBy('appointment_time', 'ASC')
            ->limit($limit, $offset)
            ->findAll();
    }

    public function getAllAppointmentsCount($search = '', $status = '')
    {
        $query = $this->select('COUNT(*) as total')
            ->join('patients', 'patients.id = appointments.patient_id');
        
        // Apply search filter
        if (!empty($search)) {
            $query->groupStart()
                ->like('patients.first_name', $search)
                ->orLike('patients.last_name', $search)
                ->orLike('patients.phone', $search)
                ->orLike('patients.email', $search)
                ->orLike('appointments.appointment_type', $search)
                ->orLike('appointments.notes', $search)
                ->groupEnd();
        }
        
        // Apply status filter
        if (!empty($status)) {
            $query->where('appointments.status', $status);
        }
        
        $result = $query->get()->getRow();
        return $result ? $result->total : 0;
    }

    public function getAppointmentsByPatient($patientId)
    {
        return $this->where('patient_id', $patientId)
            ->orderBy('appointment_date', 'DESC')
            ->orderBy('appointment_time', 'DESC')
            ->findAll();
    }

    public function getNextAppointmentForPatient($clinicId, $patientId)
    {
        try {
            $tz = (new \App\Services\ClinicSchedulingSettings($this->db))->timezone((int) $clinicId);
            $now = \App\Services\ClinicTemporalPolicyService::now($tz);
            $today = $now->format('Y-m-d');
            $nowTime = $now->format('H:i:s');
        } catch (\Throwable) {
            $today = date('Y-m-d');
            $nowTime = date('H:i:s');
        }

        return $this->scheduleBuilder((int) $clinicId, $today)->select('appointments.*')
            ->where('appointments.clinic_id', $clinicId)
            ->where('appointments.patient_id', $patientId)
            ->groupStart()
                ->where('appointments.appointment_date >', $today)
                ->orGroupStart()
                    ->where('appointments.appointment_date', $today)
                    ->where('appointments.appointment_time >=', $nowTime)
                ->groupEnd()
            ->groupEnd()
            ->whereIn('appointments.status', ['scheduled', 'confirmed'])
            ->orderBy('appointments.appointment_date', 'ASC')
            ->orderBy('appointments.appointment_time', 'ASC')
            ->limit(1)->get()->getRowArray();
    }

    public function getUpcomingAppointments($limit = 10)
    {
        try {
            return $this->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
                ->join('patients', 'patients.id = appointments.patient_id')
                ->where('appointments.appointment_date >=', date('Y-m-d'))
                ->where('appointments.status', 'scheduled')
                ->orderBy('appointments.appointment_date', 'ASC')
                ->orderBy('appointments.appointment_time', 'ASC')
                ->limit($limit)
                ->findAll();
        } catch (\Exception $e) {
            log_message('error', 'Upcoming appointments error: ' . $e->getMessage());
            return [];
        }
    }

    public function getExaminationsByDateRange($startDate, $endDate)
    {
        return $this->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointment_date >=', $startDate)
            ->where('appointment_date <=', $endDate)
            ->orderBy('appointment_date', 'ASC')
            ->orderBy('appointment_time', 'ASC')
            ->findAll();
    }

    public function getAppointmentStats()
    {
        try {
            $base = $this->db->table('appointments');

            return [
                'total_appointments' => (clone $base)->countAllResults(),
                'today_appointments' => (clone $base)->where('appointments.appointment_date', date('Y-m-d'))->countAllResults(),
                'upcoming_appointments' => (clone $base)->where('appointment_date >=', date('Y-m-d'))->where('status', 'scheduled')->countAllResults(),
                'completed_appointments' => (clone $base)->where('status', 'completed')->countAllResults(),
                'cancelled_appointments' => (clone $base)->where('status', 'cancelled')->countAllResults()
            ];
        } catch (\Exception $e) {
            log_message('error', 'Appointment stats error: ' . $e->getMessage());
            return [
                'total_appointments' => 0,
                'today_appointments' => 0,
                'upcoming_appointments' => 0,
                'completed_appointments' => 0,
                'cancelled_appointments' => 0
            ];
        }
    }

    public function checkTimeSlotAvailability($date, $time, $duration, $excludeId = null, $chairName = null, ?int $clinicId = null)
    {
        $clinicId = $clinicId ?? (int) (session()->get('active_clinic_id') ?? 0);
        $cleanChairName = trim((string) $chairName);
        try {
            $chairs = (new \App\Services\ClinicSchedulingSettings($this->db))->chairs($clinicId);
            $chairCount = ($cleanChairName !== '') ? 1 : max(1, count($chairs));
        } catch (\Throwable $e) {
            $chairCount = 1;
        }
        $overlapCount = $this->countOverlappingAppointments($clinicId, $date, $time, $duration, $excludeId, $cleanChairName);
        return $overlapCount < $chairCount;
    }

    public function getSlotRemainingCapacity($date, $time, $duration, $excludeId = null, $chairName = null, ?int $clinicId = null)
    {
        $clinicId = $clinicId ?? (int) (session()->get('active_clinic_id') ?? 0);
        $cleanChairName = trim((string) $chairName);
        try {
            $chairs = (new \App\Services\ClinicSchedulingSettings($this->db))->chairs($clinicId);
            $chairCount = ($cleanChairName !== '') ? 1 : max(1, count($chairs));
        } catch (\Throwable $e) {
            $chairCount = 1;
        }
        $overlapCount = $this->countOverlappingAppointments($clinicId, $date, $time, $duration, $excludeId, $cleanChairName);

        return max(0, $chairCount - $overlapCount);
    }

    private function countOverlappingAppointments($clinicId, $date, $time, $duration, $excludeId = null, $chairName = '')
    {
        if (!$clinicId) {
            return PHP_INT_MAX;
        }

        $schedule = new \App\Services\AppointmentEffectiveSchedule($this->db);
        $builder = $schedule->builder(clinicId: (int) $clinicId, start: $date, end: $date);
        $builder->where('clinic_id', $clinicId);
        $builder->where('appointments.appointment_date', $date);
        $builder->where($schedule->participates(), null, false);
        if ($chairName !== '') {
            $builder->where('chair_name', $chairName);
        }

        if ($excludeId) {
            $builder->where('id !=', $excludeId);
        }

        $appointments = $builder->get()->getResultArray();

        $requestedStart = strtotime($time);
        $requestedEnd = $requestedStart + ($duration * 60);
        $overlapCount = 0;

        foreach ($appointments as $appointment) {
            $appointmentStart = strtotime($appointment['appointment_time']);
            $appointmentEnd = $appointmentStart + ((int) $appointment['duration'] * 60);

            if (($requestedStart < $appointmentEnd) && ($requestedEnd > $appointmentStart)) {
                $overlapCount++;
            }
        }

        return $overlapCount;
    }

    /**
     * Find an appointment by ID and clinic with a row lock (FOR UPDATE).
     */
    public function findForUpdateByClinic(int $clinicId, int $id): ?array
    {
        if ($clinicId <= 0 || $id <= 0) {
            return null;
        }

        $query = $this->db->query(
            "SELECT id, clinic_id, patient_id, status FROM {$this->table} WHERE id = ? AND clinic_id = ? FOR UPDATE",
            [$id, $clinicId]
        );

        if ($query === false) {
            throw new \RuntimeException('Database query failed during row lock selection');
        }

        $row = $query->getRowArray();
        return is_array($row) ? $row : null;
    }

    /**
     * Atomically update appointment status with current-stage conditional predicate.
     */
    public function conditionalStatusUpdate(int $clinicId, int $id, string $expectedStatus, string $newStatus): bool
    {
        if ($clinicId <= 0 || $id <= 0 || $expectedStatus === '' || $newStatus === '') {
            return false;
        }

        $result = $this->db->query(
            "UPDATE {$this->table} SET status = ?, updated_at = ? WHERE id = ? AND clinic_id = ? AND status = ?",
            [$newStatus, date('Y-m-d H:i:s'), $id, $clinicId, $expectedStatus]
        );

        if ($result === false) {
            return false;
        }

        return (int) $this->db->affectedRows() === 1;
    }
}
