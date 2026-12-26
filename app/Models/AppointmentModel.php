<?php

namespace App\Models;

use App\Libraries\PersonNameSearch;
use App\Services\AppointmentRecoveryQueueService;
use App\Services\AppointmentEffectiveSchedule;
use App\Services\AppointmentStageReview;
use App\Services\ClinicSchedulingSettings;
use App\Services\ClinicTemporalPolicyService;
use CodeIgniter\Database\BaseBuilder;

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

    /** Null indicates protected evidence. Review, removal and audit own one transaction. */
    public function deleteUnlinked(int $clinic, int $id, string $revision, callable $audit): ?bool
    {
        $db = $this->db;
        if ($clinic <= 0 || $id <= 0 || $db->transDepth) return false;
        return \App\Services\ClinicalWriteTransaction::run($db, function () use ($db, $clinic, $id, $revision, $audit) {
            $db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic]);
            $row = $db->query('SELECT * FROM appointments WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE',
                [$clinic, $id])->getRowArray();
            if (!$row) return false;
            \App\Services\ClinicalActionRevision::check($revision, 'appointment', $row);
            if ((new \App\Services\AppointmentEffectiveSchedule($db))->deletionProtected($clinic, $id)) {
                return null;
            }
            if (!$this->where('clinic_id', $clinic)->delete($id) || $db->affectedRows() !== 1 || !$audit($row)) {
                throw new \RuntimeException('Appointment removal not recorded.');
            }
            return true;
        }, true);
    }

    public function scheduleBuilder(?int $clinicId = null, ?string $start = null, ?string $end = null): \CodeIgniter\Database\BaseBuilder
    {
        return (new \App\Services\AppointmentEffectiveSchedule($this->db))->builder(clinicId: $clinicId, start: $start, end: $end);
    }

    public function getAppointmentsByClinic($clinicId, $limit = 10, $offset = 0, $search = '', $status = '')
    {
        $query = $this->scheduleBuilder()->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email');
        $this->filterDirectory($query, $clinicId, $search, $status);

        $rows = $query->orderBy('appointment_date', 'DESC')
            ->orderBy('appointment_time', 'ASC')
            ->orderBy('appointments.id', 'ASC')
            ->limit($limit, $offset)
            ->get()->getResultArray();

        if ($status === 'recent_missed' && $rows) {
            $next = $this->nextBookingsForPage((int) $clinicId, array_unique(array_column($rows, 'patient_id')));
            foreach ($rows as $index => $row) {
                $rows[$index]['next_appointment'] = $next[$row['patient_id']] ?? null;
            }
        }
        return $rows;
    }

    /** Only the first effective booking for each patient on this page, independent of the missed-visit search. */
    private function nextBookingsForPage(int $clinicId, array $patientIds): array
    {
        $ranked = $this->upcomingBookings($clinicId, $this->clinicNow($clinicId))
            ->join('patients', 'patients.id = appointments.patient_id AND patients.clinic_id = appointments.clinic_id')
            ->where('patients.deleted_at', null)
            ->where('appointments.deleted_at', null)
            ->whereIn('appointments.patient_id', $patientIds)
            ->select('appointments.patient_id, appointments.appointment_date, appointments.appointment_time')
            ->select('ROW_NUMBER() OVER (PARTITION BY appointments.patient_id
                ORDER BY appointments.appointment_date, appointments.appointment_time, appointments.id) AS booking_order', false);

        $bookings = $this->db->newQuery()->fromSubquery($ranked, 'bookings')
            ->select('patient_id, appointment_date, appointment_time')
            ->where('booking_order', 1)->get()->getResultArray();
        return array_column($bookings, null, 'patient_id');
    }

    public function countAppointmentsByClinic($clinicId, $search = '', $status = '')
    {
        // The recovery window depends on the effective date, including amendments.
        $query = ($status === 'recent_missed' ? $this->scheduleBuilder() : $this)->select('COUNT(*) as total');
        $this->filterDirectory($query, $clinicId, $search, $status);
        $result = $query->get()->getRow();
        return $result ? $result->total : 0;
    }

    private function filterDirectory($query, $clinicId, $search, $status): void
    {
        $query
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointments.clinic_id', $clinicId)
            ->where('appointments.deleted_at', null)
            ->where('patients.deleted_at', null)
            ->where('patients.clinic_id', $clinicId); // Extra join guard

        // Apply search filter
        $search = PersonNameSearch::normalize((string) $search);
        if ($search !== '') {
            $literal = PersonNameSearch::literal($query, $search);
            $query->groupStart();
            PersonNameSearch::whereFullName($query, 'patients.first_name', 'patients.last_name', $search);
            $query->orLike('patients.patient_id', $literal)
                ->orLike('patients.phone', $literal)
                ->orLike('patients.email', $literal)
                ->orLike('appointments.appointment_type', $literal)
                ->orLike('appointments.notes', $literal)
                ->groupEnd();
        }

        if ($status === 'recent_missed') {
            [$from, $through] = (new AppointmentRecoveryQueueService($this->db))->window((int) $clinicId);
            $query->whereIn('appointments.status', AppointmentRecoveryQueueService::STATUSES)
                ->where('appointments.appointment_date >=', $from)
                ->where('appointments.appointment_date <=', $through);
        } elseif ($status === 'booked') {
            $query->whereIn('appointments.status', \App\Libraries\AppointmentLabels::BOOKED);
        } elseif (!empty($status)) {
            $query->where('appointments.status', $status);
        }
    }

    public function getAppointmentStatsByClinic($clinicId, ?string $clinicToday = null)
    {
        try {
            $today = $this->db->escape($clinicToday ?? date('Y-m-d'));
            $row = $this->scheduleBuilder()->where('clinic_id', $clinicId)
                ->select("COUNT(*) AS total_appointments,
                    COUNT(CASE WHEN appointment_date = {$today} THEN 1 END) AS today_appointments,
                    COUNT(CASE WHEN appointment_date >= {$today} AND status = 'scheduled' THEN 1 END) AS upcoming_appointments,
                    COUNT(CASE WHEN status = 'completed' THEN 1 END) AS completed_appointments,
                    COUNT(CASE WHEN status = 'cancelled' THEN 1 END) AS cancelled_appointments", false)
                ->get()->getRowArray();

            return array_map('intval', $row);
        } catch (\Exception $e) {
            log_message('error', 'CLINIC_APPOINTMENT_STATS_FAILED');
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
            log_message('error', 'CLINIC_UPCOMING_APPOINTMENTS_FAILED');
            return [];
        }
    }

    private function clinicDay(int $clinicId, string $date): \CodeIgniter\Database\BaseBuilder
    {
        $day = $this->scheduleBuilder($clinicId, $date, $date);
        $this->filterDirectory($day, $clinicId, '', '');
        return $day->where('appointments.appointment_date', $date);
    }

    public function countAppointmentsOnDate(int $clinicId, string $date): int
    {
        return $this->clinicDay($clinicId, $date)->countAllResults();
    }

    public function getAppointmentsByDateByClinic($clinicId, $date)
    {
        return $this->clinicDay((int) $clinicId, $date)
            ->select('appointments.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, patients.phone, patients.email')
            ->orderBy('appointment_time', 'ASC')
            ->orderBy('appointments.id', 'ASC')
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
            ->join('patients', 'patients.id = appointments.patient_id AND patients.clinic_id = appointments.clinic_id')
            ->join('users', 'users.id = appointments.created_by', 'left')
            ->where('appointments.deleted_at', null)
            ->where('patients.deleted_at', null)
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
        $search = PersonNameSearch::normalize((string) $search);
        if ($search !== '') {
            $literal = PersonNameSearch::literal($query, $search);
            $query->groupStart();
            PersonNameSearch::whereFullName($query, 'patients.first_name', 'patients.last_name', $search);
            $query->orLike('patients.phone', $literal)
                ->orLike('patients.email', $literal)
                ->orLike('appointments.appointment_type', $literal)
                ->orLike('appointments.notes', $literal)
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
        $search = PersonNameSearch::normalize((string) $search);
        if ($search !== '') {
            $literal = PersonNameSearch::literal($query, $search);
            $query->groupStart();
            PersonNameSearch::whereFullName($query, 'patients.first_name', 'patients.last_name', $search);
            $query->orLike('patients.phone', $literal)
                ->orLike('patients.email', $literal)
                ->orLike('appointments.appointment_type', $literal)
                ->orLike('appointments.notes', $literal)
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
            $now = $this->clinicNow((int) $clinicId);
        } catch (\Throwable) {
            $now = new \DateTimeImmutable();
        }

        return $this->upcomingBookings((int) $clinicId, $now)->select('appointments.*')
            ->where('appointments.patient_id', $patientId)
            ->orderBy('appointments.appointment_date', 'ASC')
            ->orderBy('appointments.appointment_time', 'ASC')
            ->limit(1)->get()->getRowArray();
    }

    private function clinicNow(int $clinicId): \DateTimeImmutable
    {
        return ClinicTemporalPolicyService::now((new ClinicSchedulingSettings($this->db))->timezone($clinicId));
    }

    private function upcomingBookings(int $clinicId, \DateTimeImmutable $now): BaseBuilder
    {
        $today = $now->format('Y-m-d');
        return $this->scheduleBuilder($clinicId, $today)
            ->where('appointments.clinic_id', $clinicId)
            ->groupStart()
                ->where('appointments.appointment_date >', $today)
                ->orGroupStart()
                    ->where('appointments.appointment_date', $today)
                    ->where('appointments.appointment_time >=', $now->format('H:i:s'))
                ->groupEnd()
            ->groupEnd()
            ->whereIn('appointments.status', ['scheduled', 'confirmed']);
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
            log_message('error', 'UPCOMING_APPOINTMENTS_FAILED');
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
            log_message('error', 'APPOINTMENT_STATS_FAILED');
            return [
                'total_appointments' => 0,
                'today_appointments' => 0,
                'upcoming_appointments' => 0,
                'completed_appointments' => 0,
                'cancelled_appointments' => 0
            ];
        }
    }

    /**
     * Lock the appointment before reading its effective schedule. Amendments
     * take this same parent lock before appending a new revision.
     */
    public function findForUpdateByClinic(int $clinicId, int $id): ?array
    {
        if ($clinicId <= 0 || $id <= 0) {
            return null;
        }

        $query = $this->db->query(
            "SELECT * FROM {$this->table} WHERE id = ? AND clinic_id = ? FOR UPDATE",
            [$id, $clinicId]
        );

        if ($query === false) {
            throw new \RuntimeException('Database query failed during row lock selection');
        }

        $row = $query->getRowArray();
        if (!is_array($row)) {
            return null;
        }
        $schedule = new AppointmentEffectiveSchedule($this->db);
        return AppointmentStageReview::effective($row, $schedule->ready() ? $schedule->head($clinicId, $id) : null);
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
