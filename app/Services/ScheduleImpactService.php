<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use App\Libraries\IonAuth;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DomainException;
use RuntimeException;

/**
 * Pre-pilot schedule-impact calculation, preview/apply proof handshake,
 * and durable clinic-scoped audit evidence.
 */
class ScheduleImpactService
{
    private const SESSION_KEY = 'schedule_impact_proofs';
    private const TTL = 900; // 15 minutes

    protected ScheduleImpactAuditStore $auditStore;
    protected BaseConnection $db;
    protected ClinicSchedulingSettings $clinicSettings;
    protected ProviderDirectoryService $directoryService;

    public function __construct(
        ?BaseConnection $db = null,
        ?ClinicSchedulingSettings $clinicSettings = null,
        ?ProviderDirectoryService $directoryService = null,
        ?ScheduleImpactAuditStore $auditStore = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->auditStore = $auditStore ?? new ScheduleImpactAuditStore($this->db);
        $this->clinicSettings = $clinicSettings ?? new ClinicSchedulingSettings($this->db);
        $this->directoryService = $directoryService ?? new ProviderDirectoryService($this->db);
    }

    public function validateProposedHoursDto(array $input, ?int $clinicId = null): array
    {
        $allowedKeys = [
            'working_hours_start',
            'working_hours_end',
            'appointment_duration',
            'working_days',
            'impact_proof_token',
            'acknowledged',
            'dispositions',
        ];

        if (array_diff(array_keys($input), $allowedKeys)) {
            throw new DomainException('invalidInput');
        }

        $start = $input['working_hours_start'] ?? null;
        $end = $input['working_hours_end'] ?? null;

        if (!ClinicSchedulingSettings::validTime($start) || !ClinicSchedulingSettings::validTime($end) || $start >= $end) {
            throw new DomainException('invalidInput');
        }

        $duration = filter_var($input['appointment_duration'] ?? null, FILTER_VALIDATE_INT);
        if ($duration === false || $duration < 1 || $duration >= 480) {
            throw new DomainException('invalidInput');
        }

        $days = $input['working_days'] ?? [];
        $allowedDays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        if (!is_array($days) || array_diff($days, $allowedDays)) {
            throw new DomainException('invalidInput');
        }

        $normalized = [
            'working_hours_start' => $start,
            'working_hours_end' => $end,
            'appointment_duration' => (string) $duration,
            'working_days' => array_values(array_unique($days)),
        ];
        return $normalized;
    }

    /** Stable, clinic-scoped retirement proposal; never accepts a client activity flag or name. */
    public function validateRoomRetirementDto(array $input, int $clinicId): array
    {
        $id = ClinicSchedulingSettings::positiveInt($input['room_id'] ?? null);
        if (array_diff(array_keys($input), ['room_id']) || $id === null) throw new DomainException('invalidInput');
        if (!(new ClinicRoomSchema($this->db))->isReady()) throw new DomainException('schemaMissing');
        $room = $this->db->table('clinic_rooms')->where(['clinic_id' => $clinicId, 'id' => $id])->get()->getRowArray();
        if (!$room || (int) $room['is_active'] !== 1) throw new DomainException('invalidInput');
        return ['room_id' => $id];
    }

    /**
     * Lock necessary policy dependencies before consistent snapshot read; caller owns transaction.
     * Bounded locking: clinic FIRST serialization, settings, profiles, clinic users, users, roles,
     * and upcoming active appointments only.
     * Unrelated patient/clinical/financial history is NOT locked.
     */
    public function lockState(int $clinicId, ?DateTimeImmutable $referenceNow = null, ?int $extraUserId = null): void
    {
        if ($clinicId <= 0 || $this->db->transDepth !== 1) {
            throw new RuntimeException('Owned schedule review transaction required.');
        }

        // 1. Clinic FIRST serialization
        $clinic = $this->db->query('SELECT id, status FROM clinics WHERE id = ? FOR UPDATE', [$clinicId])->getRowArray();
        if (!$clinic || $clinic['status'] !== 'active') {
            throw new DomainException('forbidden');
        }

        SchedulingAuthorityLocks::acquire($this->db, $clinicId, null, [$extraUserId ?? 0]);
        $settingRows=$this->db->query('SELECT id, setting_key, setting_value FROM settings WHERE clinic_id = ? ORDER BY id FOR UPDATE', [$clinicId])->getResultArray();
        if ($this->db->tableExists('clinic_provider_profiles')) {
            $this->db->query('SELECT id FROM clinic_provider_profiles WHERE clinic_id = ? ORDER BY id FOR UPDATE', [$clinicId])->getResultArray();
        }

        if ($this->db->tableExists('clinic_rooms')) {
            $this->db->query('SELECT id FROM clinic_rooms WHERE clinic_id = ? ORDER BY id FOR UPDATE', [$clinicId])->getResultArray();
        }

        // 8. Bounded active appointments (upcoming + ongoing only; omit elapsed, historical, cancelled, no-show)
        // Interval policy rejects crossing midnight (CROSS_MIDNIGHT), so appointment_date >= today is comprehensive.
        $tzString = 'Asia/Jerusalem';
        foreach ($settingRows as $sr) {
            if (($sr['setting_key'] ?? '') === 'timezone' && !empty($sr['setting_value'])) {
                $tzString = (string) $sr['setting_value'];
                break;
            }
        }
        $tz = new \DateTimeZone($tzString);
        $now = ($referenceNow !== null ? $referenceNow->setTimezone($tz) : ClinicTemporalPolicyService::now($tz));
        $today = $now->format('Y-m-d');

        $schedule = new AppointmentEffectiveSchedule($this->db);
        $source = $schedule->source($clinicId, $today);
        $participates = $schedule->participates();
        $candidates = $this->db->query(
            "SELECT id, appointment_date, appointment_time, duration
             FROM {$source}
             WHERE clinic_id = ? AND {$participates} AND appointment_date >= ?
             ORDER BY id ASC",
            [$clinicId, $today]
        )->getResultArray();

        $activeApptIds = [];
        foreach ($candidates as $cand) {
            $cDate = (string) $cand['appointment_date'];
            $cTime = (string) $cand['appointment_time'];
            $cDur = (int) $cand['duration'];
            if (ClinicTemporalPolicyService::classifyAppointment($cDate, $cTime, $cDur, $tz, $now) !== ClinicTemporalPolicyService::STATE_ELAPSED) {
                $activeApptIds[] = (int) $cand['id'];
            }
        }

        if (!empty($activeApptIds)) {
            sort($activeApptIds, SORT_NUMERIC);
            foreach ($activeApptIds as $aid) {
                $this->db->query('SELECT id FROM appointments WHERE id = ? AND clinic_id = ? FOR UPDATE', [$aid, $clinicId])->getRowArray();
            }
        }
    }

    /**
     * Compute deterministic state digest from the complete content of relevant future visits,
     * linked clinical deps, settings, provider profiles, and clinic user/role eligibility.
     * Bounded to relevant future horizon without scanning historical clinic records.
     * Never hashes volatile exact now seconds.
     */
    public function computeStateDigest(BaseConnection $db, int $clinicId, ?DateTimeImmutable $now = null): string
    {
        $tz = $this->clinicSettings->timezone($clinicId);
        $referenceNow = ($now ?? ClinicTemporalPolicyService::now($tz))->setTimezone($tz);
        $today = $referenceNow->format('Y-m-d');
        $tzString = $this->clinicSettings->get($clinicId, 'timezone', 'Asia/Jerusalem');

        $clinicRow = $db->query('SELECT id, status FROM clinics WHERE id = ?', [$clinicId])->getRowArray();

        $hasProvCol = $db->fieldExists('provider_user_id', 'appointments');
        $provColSql = $hasProvCol ? 'provider_user_id' : 'NULL AS provider_user_id';
        $roomColSql = $db->fieldExists('room_id', 'appointments') ? 'room_id' : 'NULL AS room_id';
        $roomColSql .= $db->fieldExists('room_name_snapshot', 'appointments') ? ', room_name_snapshot' : ', NULL AS room_name_snapshot';

        $schedule = new AppointmentEffectiveSchedule($db);
        $source = $schedule->source($clinicId, $today);
        $participates = $schedule->participates();
        $rawAppointments = $db->query(
            "SELECT id, clinic_id, patient_id, appointment_date, appointment_time, duration, status, chair_name, {$provColSql}, {$roomColSql}, notes, created_at, updated_at
             FROM {$source}
             WHERE clinic_id = ? AND appointment_date >= ? AND {$participates}
             ORDER BY id ASC",
            [$clinicId, $today]
        )->getResultArray();

        $activeAppointments = [];
        $aptIds = [];
        $patientIds = [];

        foreach ($rawAppointments as $apt) {
            $state = ClinicTemporalPolicyService::classifyAppointment($apt['appointment_date'], $apt['appointment_time'], (int) $apt['duration'], $tz, $referenceNow);
            if ($state === ClinicTemporalPolicyService::STATE_ELAPSED) {
                continue;
            }
            $apt['temporal_state'] = $state;
            $activeAppointments[] = $apt;
            $aptIds[] = (int) $apt['id'];
            if (!empty($apt['patient_id'])) {
                $patientIds[] = (int) $apt['patient_id'];
            }
        }

        $aptIds = array_values(array_unique($aptIds));
        $patientIds = array_values(array_unique($patientIds));
        sort($patientIds);

        // Bounded clinical dependencies strictly for active future appointments
        $exams = [];
        $procedures = [];
        $charges = [];

        if (!empty($aptIds)) {
            $aPlaceholders = implode(',', array_fill(0, count($aptIds), '?'));
            $params = array_merge([$clinicId], $aptIds);

            $exams = $db->query(
                "SELECT appointment_id FROM examinations WHERE clinic_id = ? AND appointment_id IN ({$aPlaceholders})
                 UNION ALL SELECT source_appointment_id FROM prescriptions WHERE clinic_id = ? AND source_appointment_id IN ({$aPlaceholders})
                 ORDER BY appointment_id ASC",
                array_merge($params, $params)
            )->getResultArray();

            $procedures = $db->query(
                "SELECT appointment_id, scheduled_appointment_id FROM clinical_procedures WHERE clinic_id = ? AND (appointment_id IN ({$aPlaceholders}) OR scheduled_appointment_id IN ({$aPlaceholders})) ORDER BY id ASC",
                array_merge([$clinicId], $aptIds, $aptIds)
            )->getResultArray();

            $charges = $db->query(
                "SELECT appointment_id FROM clinical_charge_lines WHERE clinic_id = ? AND appointment_id IN ({$aPlaceholders}) ORDER BY appointment_id ASC",
                $params
            )->getResultArray();
        }

        $settings = $db->query("SELECT setting_key, setting_value, setting_type FROM settings WHERE clinic_id=? AND setting_key IN ('timezone','working_hours_start','working_hours_end','working_days','appointment_duration') ORDER BY setting_key", [$clinicId])->getResultArray();

        // Bounded patients strictly for active future appointments
        $patients = [];
        if (!empty($patientIds)) {
            $pPlaceholders = implode(',', array_fill(0, count($patientIds), '?'));
            $patients = $db->query(
                "SELECT id, clinic_id, status FROM patients WHERE clinic_id = ? AND id IN ({$pPlaceholders}) ORDER BY id ASC",
                array_merge([$clinicId], $patientIds)
            )->getResultArray();
        }

        $profiles = [];
        if ($db->tableExists('clinic_provider_profiles')) {
            $profiles = $db->query(
                'SELECT user_id, is_clinician
                 FROM clinic_provider_profiles
                 WHERE clinic_id = ? ORDER BY user_id ASC',
                [$clinicId]
            )->getResultArray();
        }

        $users = $db->query(
            'SELECT cu.user_id, cu.role_id, cu.status as membership_status, u.active as user_active, r.slug as role_slug, r.is_doctor, r.is_active as role_active, r.clinic_id as role_clinic_id
             FROM clinic_users cu
             JOIN users u ON u.id = cu.user_id
             JOIN roles r ON r.id = cu.role_id
             WHERE cu.clinic_id = ? ORDER BY cu.user_id ASC',
            [$clinicId]
        )->getResultArray();

        $payload = [
            'clinic_id' => $clinicId,
            'clinic_status' => $clinicRow['status'] ?? 'unknown',
            'timezone' => $tzString,
            'today' => $today,
            'appointments' => $activeAppointments,
            'patients' => $patients,
            'exams' => $exams,
            'procedures' => $procedures,
            'charges' => $charges,
            'settings' => $settings,
            'profiles' => $profiles,
            'rooms' => $this->roomState($db, $clinicId),
            'users' => $users,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Generate full future booking horizon read-only impact report.
     * Evaluates every future visit under both BEFORE and AFTER states.
     */
    public function generateReport(
        BaseConnection $db,
        int $clinicId,
        string $targetType,
        array $proposedDto,
        ?int $targetId = null,
        bool $forUpdate = false,
        ?DateTimeImmutable $now = null
    ): array {
        if (!in_array($targetType, ['clinic_hours', 'room_retirement'], true)) throw new DomainException('invalidInput');
        if ($forUpdate) $this->lockState($clinicId, $now);
        if (!$this->canReadReview($clinicId)) {
            throw new DomainException('forbidden');
        }

        $tz = $this->clinicSettings->timezone($clinicId);
        $referenceNow=($now ?? ClinicTemporalPolicyService::now($tz))->setTimezone($tz);
        $today=$referenceNow->format('Y-m-d');

        $hasProvCol = $db->fieldExists('provider_user_id', 'appointments');
        $provColSql = $hasProvCol ? 'provider_user_id' : 'NULL AS provider_user_id';
        $roomColSql = $db->fieldExists('room_id', 'appointments') ? 'room_id' : 'NULL AS room_id';
        $roomColSql .= $db->fieldExists('room_name_snapshot', 'appointments') ? ', room_name_snapshot' : ', NULL AS room_name_snapshot';

        $schedule = new AppointmentEffectiveSchedule($db);
        $source = $schedule->source($clinicId, $today);
        $participates = $schedule->participates();
        $sql = "SELECT id, clinic_id, patient_id, appointment_date, appointment_time, duration, status, chair_name, {$provColSql}, {$roomColSql}, notes
                FROM {$source}
                WHERE clinic_id = ? AND appointment_date >= ? AND {$participates}
                ORDER BY appointment_date ASC, appointment_time ASC, id ASC";


        $candidates = $db->query($sql, [$clinicId, $today])->getResultArray();
        $appointments=[];
        foreach($candidates as $apt){
            $state=ClinicTemporalPolicyService::classifyAppointment($apt['appointment_date'],$apt['appointment_time'],(int)$apt['duration'],$tz,$referenceNow);
            if($state===ClinicTemporalPolicyService::STATE_ELAPSED) continue;
            $apt['temporal_state']=$state;$appointments[]=$apt;
        }

        // Baseline configuration
        $baselineHours = $this->clinicSettings->hours($clinicId);
        $doctors = array_column($this->directoryService->listForClinic($clinicId), 'name', 'user_id');
        $rooms = array_column($this->roomState($db, $clinicId), null, 'id');
        $afterRooms = $rooms;
        if ($targetType === 'room_retirement') {
            $proposedDto = $this->validateRoomRetirementDto($proposedDto, $clinicId);
            if ($targetId !== $proposedDto['room_id']) throw new DomainException('invalidInput');
            $afterRooms[$targetId]['is_active'] = 0;
        }
        $afterHours = $targetType === 'clinic_hours' ? [
            'start' => $proposedDto['working_hours_start'],
            'end' => $proposedDto['working_hours_end'],
            'days' => $proposedDto['working_days'],
        ] : $baselineHours;
        $reschedulableMap=AppointmentReschedulabilityService::batchEvaluate($db,$clinicId,$appointments,$referenceNow);

        // Permission check for edit links
        $actorId = (int) (new IonAuth())->getUserId();
        $canEditAppointments = $actorId > 0 && (new PermissionService($db))->hasPermission($actorId, 'appointments', 'edit');

        $items = [];
        $affectedIds = [];
        $beforeConflictsCount = 0;
        $afterConflictsCount = 0;
        $newlyConflictedCount = 0;
        $resolvedConflictsCount = 0;

        foreach ($appointments as $apt) {
            $aptId = (int) $apt['id'];
            $date = (string) $apt['appointment_date'];
            $rawTime = substr(trim((string) $apt['appointment_time']), 0, 5);
            $duration = (int) $apt['duration'];
            $startMin = ((int) substr($rawTime, 0, 2) * 60) + (int) substr($rawTime, 3, 2);
            $endMin = $startMin + $duration;
            $endTimeStr = sprintf('%02d:%02d', intdiv($endMin, 60), $endMin % 60);

            $provId = isset($apt['provider_user_id']) && $apt['provider_user_id'] !== null
                ? (int) $apt['provider_user_id']
                : null;

            $provName = $provId !== null ? ($doctors[$provId] ?? ('Doctor #' . $provId)) : null;

            $beforeOutcome = $this->evaluateAppointmentCompliance($apt, $baselineHours, $tz, $doctors, $rooms);
            $afterOutcome = $this->evaluateAppointmentCompliance($apt, $afterHours, $tz, $doctors, $afterRooms);

            $isBeforeConflict = !$beforeOutcome['compliant'];
            $isAfterConflict = !$afterOutcome['compliant'];

            if ($isBeforeConflict) {
                $beforeConflictsCount++;
            }
            if ($isAfterConflict) {
                $afterConflictsCount++;
                $affectedIds[] = $aptId;
            }

            $isNewConflict = (!$isBeforeConflict && $isAfterConflict);
            if ($isNewConflict) {
                $newlyConflictedCount++;
            }

            $isResolved = ($isBeforeConflict && !$isAfterConflict);
            if ($isResolved) {
                $resolvedConflictsCount++;
            }

            $reschedulable = $apt['temporal_state'] === ClinicTemporalPolicyService::STATE_UPCOMING
                && ($reschedulableMap[$aptId] ?? false);

            // PHI Protection: omit patient_id on settings-only outward report items
            $items[] = [
                'appointment_id' => $aptId,
                'appointment_date' => $date,
                'appointment_time' => $rawTime,
                'stored_appointment_time' => (string)$apt['appointment_time'],
                'duration' => $duration,
                'end_time' => $endTimeStr,
                'status' => (string) $apt['status'],
                'temporal_state' => $apt['temporal_state'],
                'provider_user_id' => $provId,
                'room_id' => ClinicSchedulingSettings::positiveInt($apt['room_id'] ?? null),
                'room_name_snapshot' => $apt['room_name_snapshot'] ?? null,
                'scheduling_mode' => ClinicSchedulingSettings::MODE_CLINIC_ONLY,
                'provider_name' => $provName,
                'chair_name' => (string) ($apt['chair_name'] ?? ''),
                'before_outcome' => $beforeOutcome,
                'after_outcome' => $afterOutcome,
                'is_affected' => $isAfterConflict,
                'is_new_conflict' => $isNewConflict,
                'is_resolved' => $isResolved,
                'reschedulable' => $reschedulable,
                'edit_url' => ($reschedulable && $canEditAppointments) ? base_url('appointment/' . $aptId . '/edit') : null,
            ];
        }

        $stateDigest = $this->computeStateDigest($db, $clinicId, $referenceNow);

        return [
            'clinic_id' => $clinicId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'total_future_visits' => count($items),
            'before_conflicts_count' => $beforeConflictsCount,
            'after_conflicts_count' => $afterConflictsCount,
            'newly_conflicted_count' => $newlyConflictedCount,
            'resolved_conflicts_count' => $resolvedConflictsCount,
            'affected_appointment_ids' => $affectedIds,
            'state_digest' => $stateDigest,
            'items' => $items,
        ];
    }

    /**
     * Canonical appointment compliance evaluation for before and after states.
     */
    private function evaluateAppointmentCompliance(
        array $apt, array $clinicHours, \DateTimeZone $tz, array $doctors, array $rooms
    ): array {
        $date = (string) $apt['appointment_date'];
        $time = substr(trim((string) $apt['appointment_time']), 0, 5);
        $duration = (int) $apt['duration'];

        if(($apt['temporal_state']??'')===ClinicTemporalPolicyService::STATE_INVALID){
            return ['compliant'=>false,'code'=>'INVALID_INTERVAL','reason'=>lang('DoctorScheduleSettings.invalidIntervalReason')];
        }

        // Pure interval & DST validation
        $intervalError = ClinicScheduleAvailabilityService::validateAppointmentInterval($date, $time, $duration, $tz);
        if ($intervalError !== null) {
            $intervalError['reason']=lang('DoctorScheduleSettings.invalidIntervalReason');
            return $intervalError;
        }

        $startMinutes = ((int) substr($time, 0, 2) * 60) + (int) substr($time, 3, 2);
        $endMinutes = $startMinutes + $duration;
        $endTimeStr = sprintf('%02d:%02d', intdiv($endMinutes, 60), $endMinutes % 60);

        $dayOfWeek = strtolower((new DateTimeImmutable($date))->format('l'));

        // 1. Clinic working day check
        if (!in_array($dayOfWeek, $clinicHours['days'], true)) {
            return [
                'compliant' => false,
                'code' => 'CLINIC_NON_WORKING_DAY',
                'reason' => lang('DoctorScheduleSettings.nonWorkingDayReason', ['day' => lang('DoctorScheduleSettings.'.$dayOfWeek)]) ?: "Clinic closed on {$dayOfWeek}",
            ];
        }

        // 2. Clinic working hours check
        if ($time < $clinicHours['start'] || $endTimeStr > $clinicHours['end']) {
            return [
                'compliant' => false,
                'code' => 'OUTSIDE_CLINIC_HOURS',
                'reason' => lang('DoctorScheduleSettings.outsideClinicHoursReason', [
                    'start' => $clinicHours['start'],
                    'end' => $clinicHours['end'],
                ]) ?: "Falls outside clinic working hours ({$clinicHours['start']} - {$clinicHours['end']})",
            ];
        }

        $doctor = ClinicSchedulingSettings::positiveInt($apt['provider_user_id'] ?? null);
        if (!$doctor || !isset($doctors[$doctor])) {
            return ['compliant' => false, 'code' => $doctor ? 'PROVIDER_INACTIVE_OR_INVALID' : 'UNRESOLVED_PROVIDER',
                'reason' => lang('DoctorScheduleSettings.unresolvedProviderReason')];
        }
        $room = $rooms[(int) ($apt['room_id'] ?? 0)] ?? null;
        if (!$room || (int) $room['is_active'] !== 1) {
            return ['compliant' => false, 'code' => 'ROOM_NOT_AVAILABLE', 'reason' => lang('DoctorScheduleSettings.unresolvedRoom')];
        }
        return ['compliant' => true, 'code' => 'COMPLIANT', 'reason' => lang('DoctorScheduleSettings.compliant')];
    }

    /**
     * Issue cryptographically secure session-bound preview proof.
     */
    public function issueProof(
        int $clinicId,
        int $actorId,
        string $targetType,
        array $proposedDto,
        array $report,
        ?int $targetId = null
    ): string {
        $actor = $this->authorizedActor($clinicId);
        if ($actor === null || $actor !== $actorId) {
            throw new DomainException('forbidden');
        }

        $token = bin2hex(random_bytes(32));
        $proofs = session()->get(self::SESSION_KEY);
        $proofs = is_array($proofs) ? $proofs : [];

        // Purge expired proofs
        $proofs = array_filter($proofs, static fn($p): bool => is_array($p) && (int) ($p['expires_at'] ?? 0) > time());

        $key = $clinicId . ':' . $targetType . ':' . ($targetId ?? 0);
        $proofs[$key] = [
            'token_hash' => hash('sha256', $token),
            'clinic_id' => $clinicId,
            'actor_id' => $actorId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'proposed_dto' => $proposedDto,
            'fingerprint' => $report['state_digest'],
            'affected_appointment_ids' => $report['affected_appointment_ids'],
            'expires_at' => time() + self::TTL,
        ];

        // Cap stored proofs to 20
        $proofs = array_slice($proofs, -20, null, true);
        session()->set(self::SESSION_KEY, $proofs);

        return $token;
    }

    /**
     * Validate preview proof, attributed acknowledgment, and explicit per-visit retain dispositions.
     * Recomputes report under clinic lock to prevent replay, tampering, or stale state.
     *
     * @return string|null Null on valid, error string key on failure.
     */
    public function validateProofAndDispositions(
        BaseConnection $db,
        int $clinicId,
        int $actorId,
        string $targetType,
        array $proposedDto,
        ?int $targetId,
        ?string $token,
        $acknowledged,
        array $dispositions,
        array $recomputedReport
    ): ?string {
        $actor = $this->authorizedActor($clinicId);
        if ($actor === null || $actor !== $actorId) {
            return 'forbidden';
        }

        $affectedIds = $recomputedReport['affected_appointment_ids'];

        // Direct service compatibility: permitted only when no token, no ack, no dispositions, and zero after conflicts
        $noProofInput = ($token === null) && ($acknowledged === false || $acknowledged === null) && empty($dispositions);
        if ($noProofInput) {
            if (empty($affectedIds)) {
                return null;
            }
            return 'missingProof';
        }

        // An explicit apply or proof submission requires strict validation even if after_conflicts is 0
        if ($token === null || !is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return 'missingProof';
        }

        // Strict acknowledgment: must be strictly true, '1', or 1 (never loose bool cast)
        if ($acknowledged !== true && $acknowledged !== '1' && $acknowledged !== 1) {
            return 'unacknowledgedImpact';
        }

        $proofs = session()->get(self::SESSION_KEY);
        $proofs = is_array($proofs) ? $proofs : [];
        $key = $clinicId . ':' . $targetType . ':' . ($targetId ?? 0);
        $stored = $proofs[$key] ?? null;

        if (!is_array($stored)) {
            return 'missingProof';
        }

        if ((int) ($stored['expires_at'] ?? 0) <= time()) {
            return 'staleProof';
        }

        if (!hash_equals((string) ($stored['token_hash'] ?? ''), hash('sha256', $token))) {
            return 'missingProof';
        }

        if ((int) ($stored['clinic_id'] ?? 0) !== $clinicId || (int) ($stored['actor_id'] ?? 0) !== $actorId) {
            return 'forbidden';
        }

        if (($stored['target_type'] ?? '') !== $targetType || ($stored['target_id'] ?? null) !== $targetId) {
            return 'missingProof';
        }

        if ($stored['proposed_dto'] !== $proposedDto) {
            return 'staleProof';
        }

        if (!hash_equals((string) ($stored['fingerprint'] ?? ''), (string) ($recomputedReport['state_digest'] ?? ''))) {
            return 'staleProof';
        }

        // Dispositions validation
        if (empty($affectedIds)) {
            // Reject any extraneous dispositions when conflict count is 0
            if (!empty($dispositions)) {
                return 'foreignDisposition';
            }
            return null;
        }

        // Verify disposition IDs match server affected IDs exactly (strict positive decimal integers, no extras, no junk)
        $submittedKeys = array_keys($dispositions);
        $parsedSubmitted = [];
        foreach ($submittedKeys as $k) {
            $strK = (string) $k;
            if (ClinicSchedulingSettings::positiveInt($strK) === null) {
                return 'foreignDisposition';
            }
            $parsedSubmitted[] = (int) $strK;
        }

        sort($parsedSubmitted);
        $sortedAffected = $affectedIds;
        sort($sortedAffected);

        if ($parsedSubmitted !== $sortedAffected) {
            foreach ($parsedSubmitted as $pId) {
                if (!in_array($pId, $affectedIds, true)) {
                    return 'foreignDisposition';
                }
            }
            return 'missingDisposition';
        }

        // Validate each disposition item
        foreach ($affectedIds as $affId) {
            $disp = $dispositions[$affId] ?? null;
            if (!is_array($disp)) {
                return 'missingDisposition';
            }
            if (!is_string($disp['action'] ?? null) || !is_string($disp['reason'] ?? null)) return 'invalidDisposition';
            $action = trim($disp['action']);
            if ($action !== 'retain') {
                return 'invalidDisposition';
            }

            $reason = (string) ($disp['reason'] ?? '');
            if (!mb_check_encoding($reason, 'UTF-8')) {
                return 'reasonRequired';
            }
            $trimmedReason = trim($reason);
            $byteLength = strlen($trimmedReason);
            $charLength = mb_strlen($trimmedReason);

            if ($charLength < 3 || $charLength > 500 || $byteLength > 2000) {
                return 'reasonRequired';
            }
        }

        return null;
    }

    /**
     * Record durable immutable clinic-scoped audit evidence and update retained exceptions.
     * Uses lossless numbered chunked audit bundle (each metadata <= 60000 bytes) in existing tables.
     */
    public function recordAuditEvidence(
        BaseConnection $db,
        int $clinicId,
        int $actorId,
        string $targetType,
        ?int $targetId,
        array $beforeConfig,
        array $proposedDto,
        array $report,
        array $dispositions
    ): void {
        $now = date('Y-m-d H:i:s');
        $reviewId = 'REV-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6));
        $affectedCount = count($report['affected_appointment_ids']);

        // Build normalized dispositions strictly from server affected IDs
        $normalizedDispositions = [];
        foreach ($report['affected_appointment_ids'] as $affId) {
            $reason = trim((string) ($dispositions[$affId]['reason'] ?? ''));
            $normalizedDispositions[(int) $affId] = [
                'action' => 'retain',
                'reason' => $reason,
            ];
        }

        // Capture snapshot of affected before/after items
        $affectedItems = [];
        foreach ($report['items'] as $item) {
            if (in_array($item['appointment_id'], $report['affected_appointment_ids'], true)) {
                $affectedItems[] = [
                    'appointment_id' => $item['appointment_id'],
                    'appointment_date' => $item['appointment_date'],
                    'appointment_time' => $item['appointment_time'],
                    'stored_appointment_time' => $item['stored_appointment_time'] ?? null,
                    'duration' => $item['duration'],
                    'provider_user_id' => $item['provider_user_id'],
                    'room_id' => $item['room_id'] ?? null,
                    'room_name_snapshot' => $item['room_name_snapshot'] ?? null,
                    'scheduling_mode' => $item['scheduling_mode'] ?? null,
                    'chair_name' => $item['chair_name'],
                    'status' => $item['status'],
                    'before_outcome' => $item['before_outcome'],
                    'after_outcome' => $item['after_outcome'],
                ];
            }
        }

        $fullBundle = [
            'review_id' => $reviewId,
            'clinic_id' => $clinicId,
            'actor_user_id' => $actorId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'applied_at' => $now,
            'state_digest' => $report['state_digest'],
            'affected_count' => $affectedCount,
            'affected_appointment_ids' => $report['affected_appointment_ids'],
            'dispositions' => $normalizedDispositions,
            'before_configuration' => $beforeConfig,
            'after_configuration' => $proposedDto,
            'affected_items' => $affectedItems,
            'summary' => [
                'total_future_visits' => $report['total_future_visits'],
                'before_conflicts_count' => $report['before_conflicts_count'],
                'after_conflicts_count' => $report['after_conflicts_count'],
                'newly_conflicted_count' => $report['newly_conflicted_count'],
                'resolved_conflicts_count' => $report['resolved_conflicts_count'],
            ],
        ];

        $fullBundle['configuration_digest'] = $this->configurationDigest($clinicId);
        $pointer = $this->auditStore->write($clinicId, $actorId, $fullBundle);
        $key = ['clinic_id'=>$clinicId, 'setting_key'=>'schedule_impact_latest_audit'];
        $existing = $db->table('settings')->where($key)->get()->getRowArray();
        $payload = $key + ['setting_value'=>json_encode($pointer, JSON_THROW_ON_ERROR), 'setting_type'=>'json', 'updated_at'=>$now];
        if ($existing) $saved = $db->table('settings')->where($key)->where('id',$existing['id'])->update($payload);
        else $saved = $db->table('settings')->insert($payload + ['created_at'=>$now]);
        if (!$saved) throw new RuntimeException('Required schedule review pointer write failed.');
    }

    /**
     * Consume session-bound proof ONLY AFTER checked transCommit succeeds.
     */
    public function consumeProof(int $clinicId, string $targetType, ?int $targetId = null): void
    {
        $proofs = session()->get(self::SESSION_KEY);
        if (is_array($proofs)) {
            unset($proofs[$clinicId . ':' . $targetType . ':' . ($targetId ?? 0)]);
            session()->set(self::SESSION_KEY, $proofs);
        }
    }

    /**
     * Read clinic-scoped latest audit record strictly with clinic predicate.
     * Reconstructs full bundle from lossless numbered chunks and verifies digest.
     */
    public function getLatestAuditRecord(int $clinicId): ?array
    {
        if (!$this->canReadReview($clinicId)) return null;
        $row=$this->db->table('settings')->where(['clinic_id'=>$clinicId,'setting_key'=>'schedule_impact_latest_audit'])->get()->getRowArray();
        if (!$row) return null;
        try {
            $pointer=json_decode($row['setting_value'],true,512,JSON_THROW_ON_ERROR);
            if (!is_array($pointer)) return null;
            $bundle=$this->auditStore->read($clinicId,$pointer);
            return $bundle === null ? null : $bundle + ['audit_id'=>$pointer['first_id']];
        } catch (\Throwable $e) { return null; }
    }

    /** Current exceptions come only from the verified latest full-horizon review. */
    public function getRetainedExceptions(int $clinicId): array
    {
        $review=$this->getLatestAuditRecord($clinicId);
        if ($review === null || !hash_equals((string)($review['configuration_digest']??''),$this->configurationDigest($clinicId))) return [];
        $tz=$this->clinicSettings->timezone($clinicId);$now=ClinicTemporalPolicyService::now($tz);$today=$now->format('Y-m-d');
        $ids=[];foreach($review['affected_items']??[] as $item){$id=ClinicSchedulingSettings::positiveInt($item['appointment_id']??null);if($id!==null)$ids[]=$id;}
        $schedule = new AppointmentEffectiveSchedule($this->db);
        $rows = $ids ? array_column($schedule->builder()->where('clinic_id', $clinicId)->whereIn('id', $ids)
            ->where($schedule->participates(), null, false)->get()->getResultArray(), null, 'id') : [];
        $result=[];
        foreach ($review['affected_items']??[] as $item) {
            $id=ClinicSchedulingSettings::positiveInt($item['appointment_id']??null);
            if ($id===null) continue;
            $row=$rows[$id]??null;
            if (!$row || $row['appointment_date']<$today || in_array($row['status'],['cancelled','no_show'],true)
                || ClinicTemporalPolicyService::classifyAppointment($row['appointment_date'],$row['appointment_time'],(int)$row['duration'],$tz,$now)===ClinicTemporalPolicyService::STATE_ELAPSED) continue;
            foreach (['appointment_date','duration','provider_user_id','room_id','room_name_snapshot','chair_name','status'] as $field) {
                if ((string)($row[$field]??'')!==(string)($item[$field]??'')) continue 2;
            }
            if (($item['scheduling_mode'] ?? null) !== null && $item['scheduling_mode'] !== $this->clinicSettings->mode($clinicId)) continue;
            $storedTime=$item['stored_appointment_time']??null;
            if($storedTime!==null){
                if(!is_string($storedTime) || $storedTime!==(string)$row['appointment_time']) continue;
            }elseif(preg_match('/^[0-2][0-9]:[0-5][0-9](?::00)?$/D',(string)$row['appointment_time'])!==1
                || substr($row['appointment_time'],0,5)!==$item['appointment_time']) continue;
            $disposition=$review['dispositions'][$id]??null;
            if (!is_array($disposition) || ($disposition['action']??'')!=='retain') continue;
            $result[$id]=$disposition+['appointment_id'=>$id,'review_id'=>$review['review_id'],
                'actor_id'=>$review['actor_user_id'],'applied_at'=>$review['applied_at']];
        }
        return $result;
    }

    private function canReadReview(int $clinicId): bool
    {
        if ($clinicId<=0 || (int)session('active_clinic_id')!==$clinicId || session('global_mode')===true
            || session('is_impersonating')===true || (int)session('impersonated_clinic_id')>0
            || ApiRuntimeContext::getUserId()!==null || ApiRuntimeContext::getClinicId()!==null) return false;
        $auth=new IonAuth();$actor=(int)$auth->getUserId();$permissions=new PermissionService($this->db);
        return $auth->loggedIn() && $permissions->getTenantRoleId($actor,$clinicId)!==null
            && ($permissions->hasPermission($actor,'settings','view') || $permissions->hasPermission($actor,'settings','edit'));
    }

    private function roomState(BaseConnection $db, int $clinicId): array
    {
        return $db->tableExists('clinic_rooms')
            ? $db->query('SELECT id,clinic_id,name,is_active FROM clinic_rooms WHERE clinic_id = ? ORDER BY id', [$clinicId])->getResultArray() : [];
    }

    private function configurationDigest(int $clinicId): string
    {
        $keys=['timezone','working_hours_start','working_hours_end','working_days','appointment_duration'];
        $settings=$this->db->table('settings')->select('setting_key,setting_value,setting_type')->where('clinic_id',$clinicId)->whereIn('setting_key',$keys)->orderBy('setting_key')->get()->getResultArray();
        $profiles=$this->db->tableExists('clinic_provider_profiles') ? $this->db->table('clinic_provider_profiles')->select('user_id,is_clinician')->where('clinic_id',$clinicId)->orderBy('user_id')->get()->getResultArray() : [];
        $roles=$this->db->query('SELECT cu.user_id,cu.role_id,cu.status,u.active,r.slug,r.is_doctor,r.is_active,r.clinic_id FROM clinic_users cu JOIN users u ON u.id=cu.user_id JOIN roles r ON r.id=cu.role_id WHERE cu.clinic_id=? ORDER BY cu.user_id',[$clinicId])->getResultArray();
        return hash('sha256',json_encode([$settings,$profiles,$roles,$this->roomState($this->db, $clinicId)],JSON_THROW_ON_ERROR));
    }

    /**
     * Current read-only clinic health report accessible without proposing changes.
     */
    public function generateCurrentHealthReport(BaseConnection $db, int $clinicId): array
    {
        $currentHours = $this->clinicSettings->hours($clinicId);
        $dto = [
            'working_hours_start' => $currentHours['start'],
            'working_hours_end' => $currentHours['end'],
            'appointment_duration' => (string) $this->clinicSettings->get($clinicId, 'appointment_duration', '30'),
            'working_days' => $currentHours['days'],
        ];

        return $this->generateReport($db, $clinicId, 'clinic_hours', $dto, null, false);
    }

    /**
     * Authorize active session actor in clinic.
     * Denies Bearer context, global mode, impersonation violations.
     */
    protected function authorizedActor(int $clinicId): ?int
    {
        if (ApiRuntimeContext::getUserId() !== null || ApiRuntimeContext::getClinicId() !== null
            || $clinicId <= 0 || (int) session('active_clinic_id') !== $clinicId
            || session('global_mode') === true) {
            return null;
        }

        $auth = new IonAuth();
        $actor = (int) $auth->getUserId();
        if (!$auth->loggedIn() || $actor <= 0) {
            return null;
        }

        $permissions = new PermissionService($this->db);
        $impersonating = session('is_impersonating') === true || (int) session('impersonated_clinic_id') > 0;

        if ($impersonating) {
            $clinic = $this->db->table('clinics')->where(['id' => $clinicId, 'status' => 'active'])->get()->getRowArray();
            if (!$clinic || session('is_impersonating') !== true || (int) session('impersonated_clinic_id') !== $clinicId
                || !$permissions->isSuperAdmin($actor)) {
                return null;
            }
        } elseif ($permissions->getTenantRoleId($actor, $clinicId) === null) {
            return null;
        }

        return $permissions->hasPermission($actor, 'settings', 'edit') ? $actor : null;
    }
}
