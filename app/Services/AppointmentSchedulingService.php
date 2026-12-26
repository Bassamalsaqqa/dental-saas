<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use App\Libraries\BookingPatient;
use App\Libraries\AppointmentEditReview;
use App\Libraries\RecordRevision;
use App\Libraries\IonAuth;
use App\Models\ActivityLogModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;

class AppointmentSchedulingService
{
    protected const ALLOWED_TYPES = [
        'consultation',
        'treatment',
        'follow_up',
        'emergency',
        'cleaning',
        'checkup',
    ];

    protected BaseConnection $db;
    protected PermissionService $permissionService;
    protected PlanGuard $planGuard;
    protected TreatmentProcedureIntegrationService $procedureIntegration;
    protected ActivityLogger $activityLogger;
    protected WhatsAppWorkflowService $whatsAppWorkflowService;
    protected ProviderDirectoryService $directoryService;
    protected ClinicSchedulingSettings $clinicSettings;

    public function __construct(
        ?BaseConnection $db = null,
        ?PermissionService $permissionService = null,
        ?PlanGuard $planGuard = null,
        ?TreatmentProcedureIntegrationService $procedureIntegration = null,
        ?ActivityLogger $activityLogger = null,
        ?WhatsAppWorkflowService $whatsAppWorkflowService = null,
        ?ProviderDirectoryService $directoryService = null,
    ) {
        $this->db = $db ?? Database::connect();
        $this->permissionService = $permissionService ?? new PermissionService($this->db);
        $this->planGuard = $planGuard ?? new PlanGuard($this->db);
        $this->procedureIntegration = $procedureIntegration ?? new TreatmentProcedureIntegrationService($this->db);
        $this->activityLogger = $activityLogger ?? new ActivityLogger(new ActivityLogModel($this->db));
        $this->whatsAppWorkflowService = $whatsAppWorkflowService ?? new WhatsAppWorkflowService();
        $this->directoryService = $directoryService ?? new ProviderDirectoryService($this->db);
        $this->clinicSettings = new ClinicSchedulingSettings($this->db);
    }

    /**
     * Create an appointment for a clinic with serialized locking.
     */
    public function createForClinic(int $clinicId, array $input, int $actorId, string $context = 'session'): array
    {
        return $this->localizeResult($this->processBooking($clinicId, null, $input, $actorId, $context));
    }

    public function arriveNow(int $clinicId, array $input, int $actorId): array
    {
        return $this->localizeResult($this->processBooking($clinicId, null, $input, $actorId, 'session', walkIn: true));
    }

    public function startWalkIn(int $clinic, int $id, int $actor, string $stage, mixed $review, array $resources): array
    {
        $precondition = static fn(array $visit): bool => AppointmentEffectiveSchedule::needsChair($visit)
            && empty($visit['deleted_at']) && $visit['status'] === $stage
            && (new AppointmentVisitStageService())->canTransition($stage, 'in_chair')
            && RecordRevision::matches($review, AppointmentStageReview::revision($visit));
        $result = $this->processBooking($clinic, $id,
            array_intersect_key($resources, ['provider_user_id'=>true, 'room_id'=>true]),
            $actor, 'session', precondition: $precondition, startWalkIn: true);
        if (($result['code'] ?? '') === 'SLOT_UNAVAILABLE') $result['code'] = 'WALK_IN_BUSY';
        return $this->localizeResult($result, true);
    }

    /**
     * Update an appointment for a clinic with serialized locking.
     */
    public function updateForClinic(int $clinicId, int $id, array $input, int $actorId, string $context = 'session', ?string $reviewed = null, ?callable $precondition = null): array
    {
        $validId = ClinicSchedulingSettings::positiveInt($id);
        if ($validId === null) {
            return ['success' => false, 'code' => 'INVALID_ID', 'message' => 'Valid appointment ID required.'];
        }
        $result = $this->processBooking($clinicId, $validId, $input, $actorId, $context, $reviewed, $precondition);
        return $this->localizeResult($result, $reviewed !== null);
    }

    /** Manual factual history only: no messaging, consent inference or appointment mutation. */
    public function appendContactNote(int $clinicId, int $appointmentId, int $actorId, array $input, string $context = 'session'): array
    {
        $fail = static fn (string $code): array => ['success' => false,'code' => $code];
        if (!config('ClinicOperations')->manualAppointmentContacts) {
            return $fail('DISABLED');
        }
        $note = $input['note'] ?? null;
        $key = $input['request_key'] ?? null;
        if ($clinicId <= 0 || $appointmentId <= 0 || $actorId <= 0 || !is_string($note) || !is_string($key)
            || preg_match('//u', $note) !== 1 || trim($note) === '' || mb_strlen($note) > 2000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $note)
            || preg_match('/^[a-f0-9]{32,64}$/D', $key) !== 1) {
            return $fail('INVALID_INPUT');
        }
        if (!in_array($context, ['session','bearer'], true)) {
            return $fail('FORBIDDEN');
        }
        if (($error = $this->validateContextAuth($clinicId, $actorId, $context)) !== null) {
            return $fail('FORBIDDEN');
        }
        if (!$this->permissionService->hasPermission($actorId, 'appointments', 'edit')) {
            return $fail('FORBIDDEN');
        }
        if ($this->checkSubscriptionStanding($clinicId) !== null) {
            return $fail('FORBIDDEN');
        }
        if (!$this->db->tableExists('appointment_contact_notes')) {
            return $fail('SCHEMA_NOT_READY');
        }
        if ((int)$this->db->transDepth !== 0 || !$this->db->transStatus()) {
            return $fail('TRANSACTION_OWNERSHIP');
        }
        $owns = false;
        try {
            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Contact transaction start failed.');
            }
            $owns = true;
            $clinic = $this->db->query('SELECT id,status FROM '.$this->db->escapeIdentifiers($this->db->prefixTable('clinics')).' WHERE id=? FOR UPDATE', [$clinicId])->getRowArray();
            if (!$clinic || $clinic['status'] !== 'active' || $this->revalidateActorUnderLock($clinicId, $actorId, 'edit') !== null
                || $this->checkSubscriptionStanding($clinicId) !== null) {
                throw new DomainException('FORBIDDEN');
            }
            $probe = $this->db->table('appointments')->select('patient_id')->where('id', $appointmentId)->where('clinic_id', $clinicId)->get()->getRowArray();
            if (!$probe) {
                throw new DomainException('NOT_FOUND');
            }
            $patientId = (int)$probe['patient_id'];
            $patientSql = 'SELECT id FROM '.$this->db->escapeIdentifiers($this->db->prefixTable('patients')).' WHERE id=? AND clinic_id=?';
            if ($this->db->fieldExists('deleted_at', 'patients')) {
                $patientSql .= ' AND deleted_at IS NULL';
            }
            $patient = $this->db->query($patientSql.' FOR UPDATE NOWAIT', [$patientId,$clinicId])->getRowArray();
            $appointmentSql = 'SELECT id,patient_id FROM '.$this->db->escapeIdentifiers($this->db->prefixTable('appointments')).' WHERE id=? AND clinic_id=?';
            if ($this->db->fieldExists('deleted_at', 'appointments')) {
                $appointmentSql .= ' AND deleted_at IS NULL';
            }
            $appointment = $this->db->query($appointmentSql.' FOR UPDATE NOWAIT', [$appointmentId,$clinicId])->getRowArray();
            if (!$patient || !$appointment || (int)$appointment['patient_id'] !== $patientId) {
                throw new DomainException('NOT_FOUND');
            }
            $hash = hash('sha256', json_encode([$clinicId,$patientId,$appointmentId,$actorId,$note], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $existing = $this->db->table('appointment_contact_notes')->where('clinic_id', $clinicId)->where('request_key', $key)->get()->getRowArray();
            if ($existing) {
                if (!hash_equals((string)$existing['request_hash'], $hash)) {
                    throw new DomainException('REPLAY_CONFLICT');
                }
                if ((int)$this->db->transDepth !== 1 || !$this->db->transStatus() || !$this->db->transCommit()) {
                    throw new \RuntimeException('Contact replay commit failed.');
                }
                $owns = false;
                return ['success' => true,'id' => (int)$existing['id'],'replayed' => true];
            }
            $now = gmdate('Y-m-d H:i:s');
            if (!$this->db->table('appointment_contact_notes')->insert(['clinic_id' => $clinicId,'patient_id' => $patientId,'appointment_id' => $appointmentId,'actor_id' => $actorId,'request_key' => $key,'request_hash' => $hash,'note' => $note,'created_at' => $now])) {
                throw new \RuntimeException('Contact insert failed.');
            }
            $id = (int)$this->db->insertID();
            if ($id <= 0) {
                throw new \RuntimeException('Contact identity unavailable.');
            }
            // Never copy factual text into notification-readable activity data.
            $this->writeActivityLog($clinicId, $actorId, 'contact_note', $appointmentId, 'appointment.contact_note', date('Y-m-d H:i:s'), ['contact_id' => $id]);
            if ((int)$this->db->transDepth !== 1 || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Contact commit failed.');
            }
            $owns = false;
            return ['success' => true,'id' => $id,'replayed' => false];
        } catch (Throwable $e) {
            if ($owns) {
                $this->db->transRollback();
            }
            return $fail($e instanceof DomainException ? $e->getMessage() : 'RETRY_REQUIRED');
        }
    }

    /** All retained records are traversable; no factual text enters general activity feeds. */
    public function contactHistory(int $clinicId, int $appointmentId, int $actorId, ?int $beforeId = null, string $context = 'session'): array
    {
        if (!config('ClinicOperations')->manualAppointmentContacts) {
            return ['items' => [],'next' => null];
        }
        if ($clinicId <= 0 || $appointmentId <= 0 || ($beforeId !== null && $beforeId <= 0)) {
            throw new \InvalidArgumentException('Invalid contact cursor.');
        }
        if ($actorId <= 0 || !in_array($context, ['session','bearer'], true) || $this->validateContextAuth($clinicId, $actorId, $context) !== null || !$this->permissionService->hasPermission($actorId, 'appointments', 'view') || $this->checkSubscriptionStanding($clinicId) !== null) {
            throw new DomainException('FORBIDDEN');
        }
        if (!$this->db->tableExists('appointment_contact_notes')) {
            throw new DomainException('SCHEMA_NOT_READY');
        }
        $query = $this->db->table('appointment_contact_notes n')->select('n.id,n.actor_id,n.note,n.created_at')
            ->join('appointments a', 'a.id=n.appointment_id AND a.clinic_id=n.clinic_id AND a.patient_id=n.patient_id')
            ->join('patients p', 'p.id=n.patient_id AND p.clinic_id=n.clinic_id')
            ->where('n.clinic_id', $clinicId)->where('n.appointment_id', $appointmentId);
        if ($this->db->fieldExists('deleted_at', 'appointments')) {
            $query->where('a.deleted_at', null);
        }
        if ($this->db->fieldExists('deleted_at', 'patients')) {
            $query->where('p.deleted_at', null);
        }
        if ($beforeId !== null) {
            $query->where('n.id <', $beforeId);
        }
        $rows = $query->orderBy('n.id', 'DESC')->limit(26)->get()->getResultArray();
        $more = count($rows) > 25;
        $rows = array_slice($rows,0,25);
        return ['items' => $rows,'next' => $more ? (int)$rows[count($rows) - 1]['id'] : null];
    }


    private function localizeResult(array $result, bool $webEdit = false): array
    {
        $code=$result['code']??'';
        $rebookingMessages = [
            'ALREADY_WAITING' => 'Studio.alreadyWaiting',
            'WALK_IN_BUSY' => 'Studio.walkInBusy',
            'PATIENT_REVIEW' => 'Studio.bookingReviewPatient',
            'REBOOK_CHANGED' => 'Studio.recordNeedsReview',
            'REBOOK_PAST' => 'AppointmentRebooking.upcoming',
            'REBOOK_ALREADY_BOOKED' => 'AppointmentRebooking.alreadyBooked',
        ];
        if (isset($rebookingMessages[$code])) {
            $result['message_key'] = $rebookingMessages[$code];
            $result['message'] = lang($result['message_key']);
            return $result;
        }
        if ($result['success']??false) $key=$code==='CREATED'?'created':'updated';
        elseif (in_array($code,['FORBIDDEN','SUBSCRIPTION_INACTIVE','CLINIC_INACTIVE'],true)) $key='forbidden';
        elseif ($code==='SCHEMA_NOT_READY') $key='schema';
        elseif ($code==='AMENDMENT_REASON_REQUIRED') $key='amendmentReasonRequired';
        elseif ($code==='AMENDMENT_CONFLICT') $key='amendmentConflict';
        elseif (in_array($code,['PAST_APPOINTMENT_LOCKED','PATIENT_IMMUTABLE','STATUS_TRANSITION_FORBIDDEN'],true)) $key='locked';
        elseif ($code==='ROOM_NOT_AVAILABLE') $key='roomUnavailable';
        elseif ($code==='SLOT_UNAVAILABLE') $key=!empty($result['room_conflict_possible'])?'clinicOnlyUnavailable':'unavailable';
        elseif ($code==='PROCEDURE_REQUIRES_UPCOMING') $key='procedureRequiresUpcoming';
        elseif (in_array($code,['PROVIDER_NOT_AVAILABLE','PROVIDER_NOT_WORKING','OUTSIDE_WORKING_HOURS','NON_WORKING_DAY'],true)) $key='unavailable';
        elseif (str_starts_with($code,'INVALID_') || str_ends_with($code,'_REQUIRED') || $code==='CROSS_MIDNIGHT' || $code==='AMBIGUOUS_DST_INTERVAL') $key='invalid';
        else $key='failed';
        if ($webEdit) {
            $result['message_key'] = $code === 'RECORD_CHANGED' ? 'AppointmentEdit.reload' : 'DoctorSchedulingOutcome.' . $key;
        }
        unset($result['room_conflict_possible']);
        $result['message']=lang($result['message_key'] ?? 'DoctorSchedulingOutcome.'.$key);
        return $result;
    }

    /**
     * Shared booking engine for create and update.
     */
    protected function processBooking(int $clinicId, ?int $id, array $input, int $actorId, string $context, ?string $reviewed = null, ?callable $precondition = null, bool $walkIn = false, bool $startWalkIn = false): array
    {
        // 1. Strict context check
        if ($context !== 'session' && $context !== 'bearer') {
            return ['success' => false, 'code' => 'INVALID_CONTEXT', 'message' => 'Unknown context.'];
        }

        // 2. Validate IDs
        $validClinicId = ClinicSchedulingSettings::positiveInt($clinicId);
        $validActorId = ClinicSchedulingSettings::positiveInt($actorId);
        if ($validClinicId === null || $validActorId === null) {
            return ['success' => false, 'code' => 'INVALID_CONTEXT', 'message' => 'Clinic ID and Actor ID required.'];
        }

        // 3. Validate context matching and impersonation invariants
        $contextError = $this->validateContextAuth($validClinicId, $validActorId, $context);
        if ($contextError !== null) {
            return $contextError;
        }

        // 4. Initial permission check (before lock)
        $action = ($id !== null) ? 'edit' : 'create';
        $rebooking = array_key_exists('rebook_from', $input) || array_key_exists('rebook_revision', $input);
        if ($walkIn && ($id !== null || $context !== 'session' || $rebooking || !empty($input['clinical_procedure_id'])
            || !$this->permissionService->hasPermission($validActorId, 'appointments', 'edit'))) {
            return ['success'=>false, 'code'=>'FORBIDDEN'];
        }
        if ($rebooking && ($id !== null || $context !== 'session'
            || !$this->permissionService->hasPermission($validActorId, 'appointments', 'view'))) {
            return ['success' => false, 'code' => 'FORBIDDEN'];
        }
        if (!$this->permissionService->hasPermission($validActorId, 'appointments', $action)) {
            return ['success' => false, 'code' => 'FORBIDDEN', 'message' => "Actor does not have permission to {$action} appointments."];
        }

        $pending = ($input['patient_id'] ?? null) instanceof BookingPatient ? $input['patient_id'] : null;
        if ($pending && ($id !== null || $context !== 'session' || $rebooking || !empty($input['clinical_procedure_id'])
            || !$this->permissionService->hasPermission($validActorId, 'patients', 'create')
            || !$this->permissionService->hasPermission($validActorId, 'patients', 'view')
            || !BookingPatient::fromSession($pending->reference))) {
            return ['success'=>false, 'code'=>'FORBIDDEN'];
        }

        // 5. Subscription standing check (PlanGuard void/throws wrapped)
        $subError = $this->checkSubscriptionStanding($validClinicId);
        if ($subError !== null) {
            return $subError;
        }

        // 6. Pre-validate scalar inputs before casts
        $preValidationError = $this->preValidateBookingInput($validClinicId, $id, $input, $walkIn);
        if ($preValidationError !== null) {
            return $preValidationError;
        }
        $effective = new AppointmentEffectiveSchedule($this->db);
        $enqueue = $walkIn && $effective->supportsQueue();
        if ($enqueue) unset($input['provider_user_id'], $input['room_id']);
        $amending = array_key_exists('amendment_key', $input);
        $reason = $input['amendment_reason'] ?? null;
        $key = $input['amendment_key'] ?? null;
        $priorRevision = $input['amendment_revision'] ?? null;
        if ($amending && ($id === null || !$effective->writable())) {
            return ['success' => false, 'code' => 'SCHEMA_NOT_READY', 'message' => lang('DoctorSchedulingOutcome.schema')];
        }
        if ($amending && (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)
            || !is_scalar($priorRevision) || !preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', (string) $priorRevision)
            || !is_string($reason) || preg_match('//u', $reason) !== 1 || trim($reason) === ''
            || mb_strlen(trim($reason)) > 500 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $reason))) {
            return ['success' => false, 'code' => 'AMENDMENT_REASON_REQUIRED', 'message' => lang('DoctorSchedulingOutcome.amendmentReasonRequired')];
        }

        // 7. Ensure transDepth property is 0 before starting owned transaction
        if ($this->db->transDepth !== 0) {
            return [
                'success' => false,
                'code'    => 'TRANSACTION_IN_PROGRESS',
                'message' => 'Cannot start booking: another transaction is already in progress.',
            ];
        }

        $committed = false;
        $committedId = null;
        $verifiedAppointment = null;
        $shouldQueueConfirmation = false;
        $successCode = 'UPDATED';
        $successMessage = 'Appointment updated successfully.';

        try {
            if (!$this->db->transBegin()) { throw new \RuntimeException('Booking transaction could not start.'); }
            // 8. Safe coarse clinic serialization: Lock active clinic row FOR UPDATE FIRST
            $clinic = $this->db->query(
                'SELECT id, status FROM clinics WHERE id = ? FOR UPDATE',
                [$validClinicId]
            )->getRowArray();

            if (!$clinic || ($clinic['status'] ?? '') !== 'active') {
                $this->db->transRollback();
                return ['success' => false, 'code' => 'CLINIC_INACTIVE', 'message' => 'Clinic is not active.'];
            }

            // Resolve only this appointment's provider using a current clinic-owned read.
            $providerId = ClinicSchedulingSettings::positiveInt($input['provider_user_id'] ?? null);
            if ($providerId === null && $id !== null && $this->db->fieldExists('provider_user_id', 'appointments')) {
                $providerRow = $this->db->query('SELECT provider_user_id FROM appointments WHERE id = ? AND clinic_id = ? FOR UPDATE', [$id, $validClinicId])->getRowArray();
                $candidate = $amending ? $effective->head($validClinicId, $id) : null;
                $providerId = ClinicSchedulingSettings::positiveInt(
                    ($candidate ?? $providerRow)['provider_user_id'] ?? null
                );
            }
            SchedulingAuthorityLocks::acquire($this->db, $validClinicId, array_filter([$validActorId, $providerId]), [], true);

            // First snapshot reads occur after current global authority locks.
            $subErrorUnderLock = $this->checkSubscriptionStanding($validClinicId);
            if ($subErrorUnderLock !== null) {
                $this->db->transRollback();
                return $subErrorUnderLock;
            }
            $actorError = $this->revalidateActorUnderLock($validClinicId, $validActorId, $action);
            if ($actorError !== null) {
                $this->db->transRollback();
                return $actorError;
            }

            if (($walkIn && $this->revalidateActorUnderLock($validClinicId, $validActorId, 'edit') !== null)
                || ($pending && $this->revalidateActorUnderLock($validClinicId, $validActorId, 'register_patient') !== null)) {
                $this->db->transRollback();
                return ['success'=>false, 'code'=>'FORBIDDEN'];
            }

            // The original stays terminal. Recheck its effective schedule and patient
            // under the same clinic lock used by every new reservation.
            $source = null;
            if ($rebooking) {
                $viewError = $this->revalidateActorUnderLock($validClinicId, $validActorId, 'view');
                if ($viewError !== null) {
                    $this->db->transRollback();
                    return $viewError;
                }
                $sourceId = ClinicSchedulingSettings::positiveInt($input['rebook_from'] ?? null);
                $source = $sourceId ? (new \App\Models\AppointmentModel($this->db))
                    ->findForUpdateByClinic($validClinicId, $sourceId) : null;
                if (!AppointmentRebooking::matches($source, $validClinicId, $input)) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'REBOOK_CHANGED'];
                }
            }

            // 12. If updating, retrieve and lock existing appointment
            $existing = null;
            $revision = 0;
            $reservesSlot = true;
            if ($id !== null) {
                $existing = $this->db->query(
                    'SELECT * FROM appointments WHERE id = ? AND clinic_id = ? FOR UPDATE',
                    [$id, $validClinicId]
                )->getRowArray();

                if (!$existing) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'APPOINTMENT_NOT_FOUND', 'message' => 'Appointment not found.'];
                }

                // Conditional API edits cover both ordinary updates and schedule amendments.
                if ($precondition !== null && !$precondition($existing)) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'RECORD_CHANGED'];
                }

                // Web edits always supply a comparison, including an empty string for missing proof.
                // Schedule amendments have a separate replay key and prior revision below.
                if (!$amending && $reviewed !== null
                    && !RecordRevision::matches($reviewed, AppointmentEditReview::revision($existing))) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'RECORD_CHANGED'];
                }

                // Patient immutability rule: updates preserve patient always
                if (isset($input['patient_id'])) {
                    $inputPatientId = ClinicSchedulingSettings::positiveInt($input['patient_id']);
                    if ($inputPatientId === null || $inputPatientId !== (int) $existing['patient_id']) {
                        $this->db->transRollback();
                        return ['success' => false, 'code' => 'PATIENT_IMMUTABLE', 'message' => 'Appointment patient cannot be changed.'];
                    }
                }

                // Status owned by visit stage: reject attempted changed status
                if (isset($input['status']) && (string) $input['status'] !== (string) $existing['status']) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'STATUS_TRANSITION_FORBIDDEN',
                        'message' => 'Appointment status can only be modified through visit stage transitions.',
                    ];
                }

                if ($amending) {
                    if ((isset($input['appointment_type']) && $input['appointment_type'] !== $existing['appointment_type'])
                        || (isset($input['notes']) && (string) $input['notes'] !== (string) $existing['notes'])) {
                        $this->db->transRollback();
                        return ['success' => false, 'code' => 'AMENDMENT_SCHEDULE_ONLY',
                            'message' => lang('DoctorSchedulingOutcome.amendmentScheduleOnly')];
                    }
                    $terms = array_intersect_key($input, array_flip(AppointmentEffectiveSchedule::FIELDS));
                    ksort($terms);
                    $fingerprint = hash('sha256', json_encode([$validActorId, (int) $priorRevision, trim($reason), $terms], JSON_THROW_ON_ERROR));
                    $replay = $effective->priorRequest($validClinicId, $id, $key);
                    if ($replay) {
                        $this->db->transRollback();
                        return hash_equals($replay['request_fingerprint'], $fingerprint)
                            ? ['success' => true, 'code' => 'UPDATED', 'appointment' => array_replace($existing, array_intersect_key($replay, array_flip(AppointmentEffectiveSchedule::FIELDS)), ['schedule_revision' => (int) $replay['revision']])]
                            : ['success' => false, 'code' => 'AMENDMENT_CONFLICT', 'message' => lang('DoctorSchedulingOutcome.amendmentConflict')];
                    }
                    if (!$effective->eligible($validClinicId, $existing)) {
                        $this->db->transRollback();
                        return ['success' => false, 'code' => 'PAST_APPOINTMENT_LOCKED', 'message' => lang('DoctorSchedulingOutcome.locked')];
                    }
                    $head = $effective->head($validClinicId, $id);
                    $revision = (int) ($head['revision'] ?? 0);
                    if ((int) $priorRevision !== $revision) {
                        $this->db->transRollback();
                        return ['success' => false, 'code' => 'AMENDMENT_CONFLICT', 'message' => lang('DoctorSchedulingOutcome.amendmentConflict')];
                    }
                    $original = $existing;
                    $existing = array_replace($existing, array_intersect_key($head ?? [], array_flip(AppointmentEffectiveSchedule::FIELDS)));
                    $reservesSlot = $original['status'] !== 'completed';
                }
            }

            if (!$pending) {
                // Validate the selected patient under its existing canonical lock.
                $patientId = ($id !== null)
                    ? (int) $existing['patient_id']
                    : (ClinicSchedulingSettings::positiveInt($input['patient_id'] ?? null) ?? 0);

                if ($patientId <= 0) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'INVALID_PATIENT', 'message' => 'Patient is required.'];
                }

                $patient = $this->db->query(
                    'SELECT id, status FROM patients WHERE id = ? AND clinic_id = ? AND deleted_at IS NULL FOR UPDATE',
                    [$patientId, $validClinicId]
                )->getRowArray();

                if (!$patient || ($patient['status'] ?? '') !== 'active') {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'PATIENT_NOT_FOUND', 'message' => 'Active patient not found in this clinic.'];
                }
            }

            if ($source !== null) {
                // The clinic lock precedes the first snapshot. A competing booking must
                // commit its create audit before this transaction can read the source.
                $replacement = AppointmentRebooking::replacement($this->db, $validClinicId, $source);
                if ($replacement !== null) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'REBOOK_ALREADY_BOOKED', 'replacement_id' => (int) $replacement['id']];
                }
            }

            // 14. Reschedulability and locked-visit assessment
            $tz = $this->clinicSettings->timezone($validClinicId);
            $now = ClinicTemporalPolicyService::now($tz);
            $today = $now->format('Y-m-d');
            if ($walkIn || $startWalkIn) {
                $input['appointment_date'] = $today;
                $input['appointment_time'] = $now->format('H:i');
                if (!$startWalkIn && !$pending && $effective->builder('appointments', $validClinicId, $today, $today)
                    ->where(['clinic_id'=>$validClinicId, 'patient_id'=>$patientId, 'appointment_date'=>$today, 'deleted_at'=>null])
                    ->whereIn('status', ['arrived','ready','in_chair','checkout'])->countAllResults()) {
                    $this->db->transRollback();
                    return ['success'=>false,'code'=>'ALREADY_WAITING'];
                }
            }
            $schemaReady = $this->directoryService->bookingSchemaReady();

            if ($id !== null && !$amending && !$startWalkIn) {
                $isReschedulable = AppointmentReschedulabilityService::isReschedulable($this->db, $validClinicId, $existing, null, $now);

                // Evaluate requested changes
                $reqDate = isset($input['appointment_date']) ? (string) $input['appointment_date'] : $existing['appointment_date'];
                $reqTime = isset($input['appointment_time']) ? substr(trim((string) $input['appointment_time']), 0, 5) : substr((string) $existing['appointment_time'], 0, 5);
                $reqDuration = isset($input['duration']) ? (int) $input['duration'] : (int) $existing['duration'];
                $reqType = isset($input['appointment_type']) ? (string) $input['appointment_type'] : (string) $existing['appointment_type'];
                $reqNotes = isset($input['notes']) ? (string) $input['notes'] : (string) ($existing['notes'] ?? '');

                $existingProviderId = isset($existing['provider_user_id']) && $existing['provider_user_id'] !== null
                    ? (int) $existing['provider_user_id']
                    : null;
                $reqProviderId = array_key_exists('provider_user_id', $input)
                    ? ClinicSchedulingSettings::positiveInt($input['provider_user_id'])
                    : $existingProviderId;

                $scheduleChanged = ($reqDate !== $existing['appointment_date']
                    || $reqTime !== substr((string) $existing['appointment_time'], 0, 5)
                    || $reqDuration !== (int) $existing['duration']
                    || $reqProviderId !== $existingProviderId
                    || (array_key_exists('room_id', $input)
                        && ClinicSchedulingSettings::positiveInt($input['room_id']) !== ClinicSchedulingSettings::positiveInt($existing['room_id'] ?? null)));

                $metaChanged = $reqType !== (string) $existing['appointment_type'];

                if (!$isReschedulable || (!$scheduleChanged && !$metaChanged)) {
                    // Locked visit: reject changed schedule, type, provider, or chair
                    if ($scheduleChanged || $metaChanged) {
                        $this->db->transRollback();
                        return [
                            'success' => false,
                            'code'    => 'PAST_APPOINTMENT_LOCKED',
                            'message' => 'This visit’s scheduling details are locked. Notes can still be updated.',
                        ];
                    }

                    // Notes-only update: preserves provider even if inactive, bypasses availability checks
                    $now = date('Y-m-d H:i:s');
                    $notesSaved = $this->db->table('appointments')
                        ->where('id', $id)
                        ->where('clinic_id', $validClinicId)
                        ->update([
                            'notes'      => $reqNotes,
                            'updated_at' => $now,
                        ]);

                    if (!$notesSaved || $this->db->transStatus() === false) {
                        $this->db->transRollback();
                        return ['success' => false, 'code' => 'PERSISTENCE_FAILED', 'message' => 'Failed to update appointment.'];
                    }

                    $this->writeActivityLog($validClinicId, $validActorId, 'update', $id, 'appointment.update', $now,
                        ['notes_changed' => $reqNotes !== (string) ($existing['notes'] ?? '')]);

                    $verifiedAppointment = $this->readTenantAppointment($validClinicId, $id);
                    if ($verifiedAppointment === null || $this->db->transStatus() === false || $this->db->transDepth !== 1) {
                        $this->db->transRollback();
                        return ['success' => false, 'code' => 'COMMIT_FAILED', 'message' => 'Transaction commit failed.'];
                    }

                    if (!$this->db->transCommit()) { throw new \RuntimeException('Booking commit failed.'); }
                    $committed = true;
                    $committedId = $id;
                    $successCode = 'UPDATED';
                    $successMessage = 'Appointment updated successfully.';
                }
            } elseif ($amending || $startWalkIn) {
                $scheduleChanged = true;
            }

            if (!$committed) {
            // 14. Booking target fields (Create or Reschedulable Update)
            $date = ($id !== null && !isset($input['appointment_date']))
                ? (string) $existing['appointment_date']
                : (string) $input['appointment_date'];

            $rawTime = ($id !== null && !isset($input['appointment_time']))
                ? (string) $existing['appointment_time']
                : (string) $input['appointment_time'];
            $time = substr(trim($rawTime), 0, 5);

            $duration = ($id !== null && !isset($input['duration']))
                ? (int) $existing['duration']
                : (int) $input['duration'];

            $appointmentType = ($id !== null && !isset($input['appointment_type']))
                ? (string) $existing['appointment_type']
                : (string) $input['appointment_type'];

            $notes = ($id !== null && !isset($input['notes']))
                ? (string) ($existing['notes'] ?? '')
                : (string) ($input['notes'] ?? '');

            if ($enqueue) {
                // An arrival is a point in clinic time, not a reserved interval.
                $providerUserId = $roomId = $chairNameSnapshot = $roomNameSnapshot = null;
                $targetState = null;
            } else {
                // 15. Strict date, time, duration, DST validation
                $dateTimeError = $this->validateDateTimeDurationDst($validClinicId, $date, $time, $duration);
                if ($dateTimeError !== null) {
                    $this->db->transRollback();
                    return $dateTimeError;
                }

                $targetState = ClinicTemporalPolicyService::classifyAppointment($date, $time, $duration, $tz, $now);
                if ($targetState === ClinicTemporalPolicyService::STATE_INVALID) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'INVALID_DATE',
                        'message' => 'Valid appointment date and time required.',
                    ];
                }
                if ($rebooking && $targetState !== ClinicTemporalPolicyService::STATE_UPCOMING) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'REBOOK_PAST'];
                }
                if ($reservesSlot && $targetState !== ClinicTemporalPolicyService::STATE_UPCOMING
                    && ($id === null
                        ? ClinicSchedulingSettings::positiveInt($input['clinical_procedure_id'] ?? null) !== null
                        : $scheduleChanged && AppointmentReschedulabilityService::hasScheduledTreatment($this->db, $validClinicId, $id))
                ) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'PROCEDURE_REQUIRES_UPCOMING',
                        'message' => 'Accepted treatment work can only be scheduled for an upcoming appointment.',
                    ];
                }

                // 16. Clinic working hours validation
                $clinicHours = $this->clinicSettings->hours($validClinicId);
                $dayOfWeek = strtolower(date('l', strtotime($date)));
                if (!in_array($dayOfWeek, $clinicHours['days'], true)) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'NON_WORKING_DAY', 'message' => 'Appointments cannot be scheduled on non-working days.'];
                }

                $startMinutes = ((int) substr($time, 0, 2) * 60) + (int) substr($time, 3, 2);
                $endMinutes = $startMinutes + $duration;
                $endTimeStr = sprintf('%02d:%02d', intdiv($endMinutes, 60), $endMinutes % 60);

                if ($time < $clinicHours['start'] || $endTimeStr > $clinicHours['end']) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'OUTSIDE_WORKING_HOURS',
                        'message' => "Appointments can only be scheduled during clinic working hours ({$clinicHours['start']} - {$clinicHours['end']}).",
                    ];
                }

                // 17. Validate the doctor and room against clinic hours
                if (!$schemaReady) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'SCHEMA_NOT_READY',
                        'message' => 'Dynamic scheduling is enabled but database schema is not installed.',
                    ];
                }

                $rawProvId = array_key_exists('provider_user_id', $input)
                    ? $input['provider_user_id'] : ($input['provider_user_id'] ?? ($existing['provider_user_id'] ?? null));
                $providerUserId = ClinicSchedulingSettings::positiveInt($rawProvId);
                if ($providerUserId === null) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'PROVIDER_REQUIRED',
                        'message' => 'A doctor/provider selection is required.',
                    ];
                }

                // Preserve existing snapshot when same provider ID; otherwise query bookable provider
                $existingProvId = ($existing !== null && isset($existing['provider_user_id']) && $existing['provider_user_id'] !== null)
                    ? (int) $existing['provider_user_id']
                    : null;

                $provider = $this->directoryService->findBookable($validClinicId, $providerUserId, true);
                if (!$provider) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'PROVIDER_NOT_AVAILABLE',
                        'message' => 'The selected doctor is not available or not bookable.',
                    ];
                }

                // Denormalized name snapshot: never overwritten on identity rename when same provider
                if ($existingProvId === $providerUserId && !empty($existing['chair_name'])) {
                    $chairNameSnapshot = (string) $existing['chair_name'];
                } else {
                    $chairNameSnapshot = mb_substr((string) $provider['name'], 0, 100);
                }

                $roomId = ClinicSchedulingSettings::positiveInt(array_key_exists('room_id', $input) ? $input['room_id'] : ($existing['room_id'] ?? null));
                if ($roomId === null) {
                    $this->db->transRollback();
                    return ['success'=>false, 'code'=>'ROOM_REQUIRED', 'message'=>'A room selection is required.'];
                }
                $room = (new ClinicRoomDirectoryService($this->db))->findActive($validClinicId, $roomId, true);
                if (!$room) {
                    $this->db->transRollback();
                    return ['success'=>false, 'code'=>'ROOM_NOT_AVAILABLE', 'message'=>'The selected room is not active in this clinic.'];
                }
                $roomNameSnapshot = ClinicSchedulingSettings::positiveInt($existing['room_id'] ?? null) === $roomId
                    ? ($existing['room_name_snapshot'] ?? null) : mb_substr((string)$room['name'], 0, 100);

                $effectiveWindows = ClinicScheduleAvailabilityService::resolveClinicOnlyWindows($date, $clinicHours, null, true)[0];
                if (empty($effectiveWindows)) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'PROVIDER_NOT_WORKING',
                        'message' => 'The clinic is closed on this date.',
                    ];
                }

                $fitsWindow = false;
                foreach ($effectiveWindows as $w) {
                    if ($time >= $w['start'] && $endTimeStr <= $w['end']) {
                        $fitsWindow = true;
                        break;
                    }
                }

                if (!$fitsWindow) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'OUTSIDE_WORKING_HOURS',
                        'message' => 'The requested appointment time falls outside clinic hours.',
                    ];
                }

                $hasConflict = $reservesSlot && $this->checkDynamicOverlapsForUpdate($validClinicId, $date, $time, $duration, $providerUserId, $id, $roomId);
                if ($hasConflict) {
                    $this->db->transRollback();
                    return [
                        'success' => false,
                        'code'    => 'SLOT_UNAVAILABLE',
                        'room_conflict_possible' => true,
                    ];
                }
            }

            if ($pending) {
                $patientId = $this->registerPatient($pending, $validClinicId, $validActorId);
                if (!$patientId) {
                    $this->db->transRollback();
                    return ['success'=>false, 'code'=>'PATIENT_REVIEW'];
                }
            }

            // 18. Persist Appointment
            $now = date('Y-m-d H:i:s');
            $appointmentData = [
                'clinic_id'        => $validClinicId,
                'patient_id'       => $patientId,
                'appointment_date' => $date,
                'appointment_time' => $time,
                'duration'         => $duration,
                'appointment_type' => $appointmentType,
                'chair_name'       => $chairNameSnapshot,
                'notes'            => $notes,
                'updated_at'       => $now,
            ];

            $appointmentData['provider_user_id'] = $providerUserId;
            $appointmentData['room_id'] = $roomId;
            $appointmentData['room_name_snapshot'] = $roomNameSnapshot;

            $appointmentId = null;

            if ($id === null) {
                // Insert new appointment
                $appointmentData['appointment_id'] = 'APT' . date('Ymd') . bin2hex(random_bytes(4));
                $appointmentData['status'] = $walkIn ? 'arrived' : 'scheduled';
                if ($enqueue) $appointmentData['walk_in_arrived_at'] = "$date $time:00";
                $appointmentData['created_by'] = $validActorId;
                $appointmentData['created_at'] = $now;

                $inserted = $this->db->table('appointments')->insert($appointmentData);
                if (!$inserted || $this->db->transStatus() === false) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'PERSISTENCE_FAILED', 'message' => 'Failed to save appointment.'];
                }

                $appointmentId = (int) $this->db->insertID();

                // 19. Accepted procedure handoff atomically in same checked transaction
                $rawProcId = $input['clinical_procedure_id'] ?? null;
                if (!empty($rawProcId)) {
                    $clinicalProcedureId = ClinicSchedulingSettings::positiveInt($rawProcId);
                    if ($clinicalProcedureId !== null) {
                        $this->procedureIntegration->scheduleAcceptedProcedure(
                            $validClinicId,
                            $clinicalProcedureId,
                            $appointmentId,
                            $patientId,
                            $validActorId
                        );
                    }
                }
            } elseif ($amending) {
                $start = new \DateTimeImmutable($date . ' ' . $time, $tz);
                $end = $start->modify('+' . $duration . ' minutes');
                $prior = array_intersect_key($existing, array_flip(AppointmentEffectiveSchedule::FIELDS));
                $prior['legacy_chair_name'] = $head !== null
                    ? $head['legacy_chair_name']
                    : (empty($original['provider_user_id']) && empty($original['room_id']) ? ($original['chair_name'] ?? null) : null);
                $prior['status'] = $original['status'];
                $record = [
                    'clinic_id' => $validClinicId, 'appointment_id' => $id,
                    'revision' => $revision + 1, 'previous_revision' => $revision,
                    'actor_user_id' => $validActorId, 'reason' => trim($reason),
                    'request_key' => $key, 'request_fingerprint' => $fingerprint,
                    'recorded_at' => gmdate('Y-m-d H:i:s'),
                    'prior_schedule' => json_encode($prior, JSON_THROW_ON_ERROR),
                    'appointment_date' => $date, 'appointment_time' => $time, 'duration' => $duration,
                    'provider_user_id' => $providerUserId, 'chair_name' => $chairNameSnapshot,
                    'legacy_chair_name' => null,
                    'room_id' => $roomId, 'room_name_snapshot' => $roomNameSnapshot,
                    'timezone' => $tz->getName(),
                    'start_utc' => gmdate('Y-m-d H:i:s', $start->getTimestamp()),
                    'end_utc' => gmdate('Y-m-d H:i:s', $end->getTimestamp()),
                ];
                if (!$this->db->table(AppointmentEffectiveSchedule::TABLE)->insert($record)) {
                    throw new \RuntimeException('Unable to append schedule amendment.');
                }
                $appointmentId = $id;
            } else {
                if ($startWalkIn) $appointmentData['status'] = 'in_chair';
                $updated = $this->db->table('appointments')
                    ->where('id', $id)
                    ->where('clinic_id', $validClinicId)
                    ->update($appointmentData);

                if (!$updated || $this->db->transStatus() === false) {
                    $this->db->transRollback();
                    return ['success' => false, 'code' => 'PERSISTENCE_FAILED', 'message' => 'Failed to update appointment.'];
                }

                $appointmentId = $id;
            }

            // 20. Mandatory activity audit injected DB in transaction
            $actionLog = $amending ? 'schedule_amendment' : (($id === null) ? 'create' : 'update');
            $verifiedAppointment = $this->readTenantAppointment($validClinicId, $appointmentId);
            if ($verifiedAppointment === null || $this->db->transStatus() === false || $this->db->transDepth !== 1) {
                $this->db->transRollback();
                return ['success' => false, 'code' => 'COMMIT_FAILED', 'message' => 'Transaction commit failed.'];
            }

            $metadata = self::scheduleAuditMetadata($verifiedAppointment, $existing, $source, $amending ? $record : null);
            if ($walkIn) {
                $metadata['origin'] = 'walk_in';
            } elseif ($startWalkIn) {
                $metadata['origin'] = 'walk_in_start';
                $metadata['previous_status'] = $existing['status'];
                $metadata['status'] = 'in_chair';
            }
            if ($pending) {
                $metadata['intake_reference'] = hash('sha256', $pending->reference);
            }
            $this->writeActivityLog($validClinicId, $validActorId, $actionLog, $appointmentId, 'appointment.' . $actionLog, $now, $metadata);

            if ($this->db->transStatus() === false || !$this->db->transCommit()) { throw new \RuntimeException('Booking commit failed.'); }
            $committed = true;
            $committedId = $appointmentId;
            $shouldQueueConfirmation = !$walkIn && !$startWalkIn && $reservesSlot && ($targetState === ClinicTemporalPolicyService::STATE_UPCOMING);
            $successCode = ($id === null) ? 'CREATED' : 'UPDATED';
            $successMessage = ($id === null) ? 'Appointment created successfully.' : 'Appointment updated successfully.';
            }

        } catch (\Throwable $e) {
            log_message('error', 'Appointment scheduling transaction failed: {type}', ['type' => get_class($e)]);
            while ($this->db->transDepth > 0) {
                if (!$this->db->transRollback()) break;
            }
            return [
                'success' => false,
                'code'    => 'EXECUTION_ERROR',
                'message' => 'The appointment could not be saved. Please reload and try again.',
            ];
        }

        // 22. Post-commit operations (only after actual commit success; never roll back or fail a committed write)
        $freshAppointment = $verifiedAppointment;
        try {
            // A failed commit must leave the intake available. The committed audit guards replay.
            $pending?->consume();
            $postCommitRow = $amending ? $verifiedAppointment : $this->readTenantAppointment($validClinicId, (int) $committedId);
            if ($postCommitRow !== null) {
                $freshAppointment = $postCommitRow;
            }
        } catch (\Throwable $e) {
            log_message('warning', 'Post-commit appointment read failed: event=APPOINTMENT_POST_COMMIT_READ_FAILED appointment_id={appointment_id} exception={exception}', [
                'appointment_id' => $committedId,
                'exception' => get_class($e),
            ]);
        }

        if ($shouldQueueConfirmation) {
            try {
                $this->whatsAppWorkflowService->queueAppointmentConfirmation($validClinicId, (int) $committedId, $validActorId);
            } catch (\Throwable $e) {
                log_message('warning', 'WhatsApp confirmation enqueue failed: event=APPOINTMENT_WHATSAPP_CONFIRMATION_FAILED appointment_id={appointment_id} exception={exception}', [
                    'appointment_id' => $committedId,
                    'exception' => get_class($e),
                ]);
            }
        }

        return [
            'success'     => true,
            'code'        => $successCode,
            'message'     => $successMessage,
            'id'          => $committedId,
            'appointment' => $freshAppointment,
        ];
    }

    /** Called only after the schedule passes under the clinic lock, within the booking transaction. */
    protected function registerPatient(BookingPatient $pending, int $clinic, int $actor): ?int
    {
        $data = $pending->fields;
        if ((int) ($data['created_by'] ?? 0) !== $actor || $this->db->transDepth !== 1) {
            throw new \RuntimeException('Booking intake scope changed.');
        }
        // A process can lose its session update after a successful database commit.
        $logs = $this->db->escapeIdentifiers($this->db->prefixTable('activity_logs'));
        if ($this->db->query("SELECT id FROM {$logs} WHERE clinic_id=? AND user_id=? AND entity_type='appointment'
            AND action='create' AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(metadata), metadata, NULL), '$.intake_reference'))=?
            LIMIT 1", [$clinic, $actor, hash('sha256', $pending->reference)])->getRowArray()) {
            return null;
        }
        $this->planGuard->assertQuota($clinic, 'patients_active_max', 1);
        $model = new \App\Models\PatientModel($this->db);
        if ($model->emailExistsInClinic($data['email'], $clinic)
            || ($data['phone'] !== null && !$pending->sharedPhoneConfirmed && $model->activePhoneInClinic($clinic, $data['phone']))) {
            return null;
        }
        foreach (['phone','date_of_birth','gender'] as $field) {
            if ($data[$field] === null) {
                $model->setValidationRule($field, 'permit_empty');
            }
        }
        $id = $model->insert(['clinic_id'=>$clinic] + $data);
        if (!$id || !$this->activityLogger->logPatientActivity('create', (int)$id, 'Patient registered with appointment')
            || !$this->db->transStatus() || $this->db->transDepth !== 1) {
            throw new \RuntimeException('Patient registration or audit failed.');
        }
        return (int)$id;
    }

    /**
     * Both the verified fallback and the post-commit response must reflect
     * existing schedule amendments, even when new amendments are disabled.
     */
    protected function readTenantAppointment(int $clinicId, int $appointmentId): ?array
    {
        $row = (new AppointmentEffectiveSchedule($this->db))->builder()
            ->where('id', $appointmentId)
            ->where('clinic_id', $clinicId)
            ->get()
            ->getRowArray();

        if (!is_array($row) || (int) ($row['id'] ?? 0) !== $appointmentId || (int) ($row['clinic_id'] ?? 0) !== $clinicId) {
            return null;
        }

        return $row;
    }

    /**
     * Compute available time slots for a clinic, date, and doctor/chair.
     * Shares validation without reservation.
     * Interactive callers can require resource validation errors to be reported separately from empty availability.
     */
    public function availableSlots(
        int $clinicId,
        string $date,
        int $duration,
        ?int $providerUserId = null,
        ?int $excludeId = null,
        ?string $chairName = null,
        ?string $editContextToken = null,
        ?int $roomId = null,
        bool $requireBookableResources = false,
        string $intent = 'create'
    ): array {
        $validClinicId = ClinicSchedulingSettings::positiveInt($clinicId);
        $validDuration = ClinicSchedulingSettings::positiveInt($duration, 480);

        if ($validClinicId === null || $validDuration === null || !ClinicSchedulingSettings::validDate($date)) {
            return [];
        }

        $tz = $this->clinicSettings->timezone($validClinicId);
        $now = ClinicTemporalPolicyService::now($tz);
        $today = $now->format('Y-m-d');
        $isEditAdvice = ($intent === 'edit')
            || $excludeId !== null
            || ($editContextToken !== null && trim($editContextToken) !== '');
        $validExcludeId = $isEditAdvice && $intent !== 'upcoming'
            ? (new AppointmentSlotEditContext($this->db))->resolve($validClinicId, $excludeId, $editContextToken, $now)
            : null;
        $upcomingOnly = $intent === 'upcoming' || ($isEditAdvice && (
            $validExcludeId === null
            || AppointmentReschedulabilityService::hasScheduledTreatment($this->db, $validClinicId, $validExcludeId)
        ));

        if ($upcomingOnly && !$requireBookableResources && $date < $today) {
            return [];
        }

        if ($chairName !== null && $chairName !== '' && !$providerUserId) {
            if ($requireBookableResources) throw new DomainException('INVALID_CHAIR');
            return [];
        }
        $context = $this->directoryService->getBookingContext($validClinicId);
        if (empty($context['schema_ready'])) {
            if ($requireBookableResources) throw new DomainException('SCHEMA_NOT_READY');
            return [];
        }
        $validProvId = ClinicSchedulingSettings::positiveInt($providerUserId);
        $providers = array_column($context['providers'], null, 'user_id');
        $rooms = array_column($context['rooms'], null, 'id');
        $provider = $providers[$validProvId] ?? null;
        if (!$provider || !isset($rooms[$roomId])) {
            if ($requireBookableResources) throw new DomainException('RESOURCE_UNAVAILABLE');
            return [];
        }
        $capacity = min(count($providers), count($rooms));

        if ($upcomingOnly && $date < $today) {
            return [];
        }

        $effectiveWindows = ClinicScheduleAvailabilityService::resolveClinicOnlyWindows(
            $date, $this->clinicSettings->hours($validClinicId), null, true
        )[0];
        if (empty($effectiveWindows)) {
            return [];
        }

        $appointments = $this->reservations($validClinicId, $date, $validExcludeId, false);
        $slotIncrement = 15;
        $timeSlots = [];

        foreach ($effectiveWindows as $window) {
            $wStartMin = ((int) substr($window['start'], 0, 2) * 60) + (int) substr($window['start'], 3, 2);
            $wEndMin = ((int) substr($window['end'], 0, 2) * 60) + (int) substr($window['end'], 3, 2);

            for ($currMin = $wStartMin; ($currMin + $validDuration) <= $wEndMin; $currMin += $slotIncrement) {
                $slotTime = sprintf('%02d:%02d', intdiv($currMin, 60), $currMin % 60);

                // Future treatment commitments require upcoming slots.
                if ($upcomingOnly && $date === $today && !ClinicTemporalPolicyService::isUpcoming($date, $slotTime, $validDuration, $tz, $now)) {
                    continue;
                }

                // Skip DST gap invalid intervals
                if ($this->validateDateTimeDurationDst($validClinicId, $date, $slotTime, $validDuration) !== null) {
                    continue;
                }

                $hasOverlap = ClinicScheduleAvailabilityService::conflicts(
                    $appointments, $date, $slotTime, $validDuration, $tz, $validProvId, $roomId, $capacity
                );

                if (!$hasOverlap) {
                    $timeSlots[] = [
                        'value'              => $slotTime,
                        'display'            => function_exists('formatTime') ? formatTime($slotTime) : $slotTime,
                        'remaining_capacity' => 1,
                        'chair_capacity'     => 1,
                        'chair_name'         => $provider['name'],
                        'provider_user_id'   => $validProvId,
                        'doctor_name'        => $provider['name'],
                        'room_id'            => $roomId,
                    ];
                }
            }
        }

        return $timeSlots;
    }

    private function capacity(int $clinicId): int
    {
        $context = $this->directoryService->getBookingContext($clinicId);
        return min(count($context['providers']), count($context['rooms']));
    }

    /** Advisory only. Starting a visit repeats the check under the clinic lock. */
    public function walkInResources(int $clinic, array $visit): array
    {
        $context = $this->directoryService->getBookingContextForPresentation($clinic);
        if (empty($context['queue_ready'])) return $context;
        try {
            return $this->withAvailability($context, $clinic, $visit);
        } catch (\Throwable $error) {
            log_message('warning', 'Walk-in availability unavailable: {type}', ['type'=>get_class($error)]);
            return $context;
        }
    }

    private function withAvailability(array $context, int $clinic, array $visit): array
    {
        $zone = $this->clinicSettings->timezone($clinic);
        $now = ClinicTemporalPolicyService::now($zone);
        $day = $now->format('Y-m-d');
        $hours = $this->clinicSettings->hours($clinic);
        $open = in_array(strtolower($now->format('l')), $hours['days'], true)
            && $now->format('H:i') >= $hours['start']
            && $now->modify('+'.(int)$visit['duration'].' minutes')->format('H:i') <= $hours['end'];
        $rows = $this->reservations($clinic, $day, (int)$visit['id'], false);
        $capacity = min(count($context['providers']), count($context['rooms']));
        foreach (['providers'=>'user_id', 'rooms'=>'id'] as $group=>$field) {
            foreach ($context[$group] as $index=>$item) {
                $id = (int)$item[$field];
                $context[$group][$index]['busy'] = !$open || ClinicScheduleAvailabilityService::conflicts(
                    $rows, $day, $now->format('H:i'), (int)$visit['duration'], $zone,
                    $group === 'providers' ? $id : -1, $group === 'rooms' ? $id : -1, $capacity
                );
            }
        }
        return $context;
    }

    private function reservations(int $clinicId, string $date, ?int $excludeId, bool $lock): array
    {
        $schedule = new AppointmentEffectiveSchedule($this->db);
        $query = $schedule->builder(clinicId: $clinicId, start: $date, end: $date)
            ->select('appointment_time, duration, provider_user_id, room_id')
            ->where('clinic_id', $clinicId)->where('appointment_date', $date)->where('deleted_at', null);
        $schedule->restrictParticipation($query);
        if ($excludeId !== null) $query->where('id !=', $excludeId);
        return ($lock ? $this->db->query($query->getCompiledSelect() . ' FOR UPDATE') : $query->get())->getResultArray();
    }

    protected function checkDynamicOverlapsForUpdate(int $clinicId, string $date, string $time, int $duration,
        int $providerUserId, ?int $excludeId, ?int $roomId = null): bool
    {
        return ClinicScheduleAvailabilityService::conflicts(
            $this->reservations($clinicId, $date, $excludeId, true), $date, $time, $duration,
            $this->clinicSettings->timezone($clinicId), $providerUserId, (int) $roomId, $this->capacity($clinicId)
        );
    }

    /**
     * Validate date, time, duration and DST transitions.
     * Rejects nonexistent local times (gaps) and ambiguous local times (folds).
     */
    protected function validateDateTimeDurationDst(int $clinicId, string $date, string $time, int $duration): ?array
    {
        try {
            $tz = $this->clinicSettings->timezone($clinicId);
        } catch (\Throwable $e) {
            return ['success' => false, 'code' => 'INVALID_TIMEZONE', 'message' => 'Invalid clinic timezone configuration.'];
        }

        $res = ClinicScheduleAvailabilityService::validateAppointmentInterval($date, $time, $duration, $tz);
        if ($res !== null) {
            return [
                'success' => false,
                'code' => $res['code'],
                'message' => $res['reason'],
            ];
        }

        return null;
    }

    /**
     * Validate context authentication and session/bearer invariants.
     */
    protected function validateContextAuth(int $clinicId, int $actorId, string $context): ?array
    {
        if ($context === 'bearer') {
            $apiClinicId = ApiRuntimeContext::getClinicId();
            $apiUserId = ApiRuntimeContext::getUserId();

            if ($apiClinicId !== $clinicId || $apiUserId !== $actorId) {
                return ['success' => false, 'code' => 'FORBIDDEN', 'message' => 'API context mismatch.'];
            }
            return null;
        }

        $auth = new IonAuth();
        if (ApiRuntimeContext::getUserId() !== null || ApiRuntimeContext::getClinicId() !== null
            || !$auth->loggedIn() || (int)$auth->getUserId() !== $actorId
            || (int)session('active_clinic_id') !== $clinicId || session('global_mode') === true) {
            return ['success'=>false,'code'=>'FORBIDDEN','message'=>'Session context mismatch.'];
        }
        if (session('is_impersonating') === true || (int)session('impersonated_clinic_id') > 0) {
            if (session('is_impersonating') !== true || (int)session('impersonated_clinic_id') !== $clinicId
                || !$this->permissionService->isSuperAdmin($actorId)) {
                return ['success'=>false,'code'=>'FORBIDDEN','message'=>'Invalid impersonation context.'];
            }
        }

        return null;
    }

    /**
     * Revalidate actor and active membership under locked transaction.
     */
    protected function revalidateActorUnderLock(int $clinicId, int $actorId, string $action): ?array
    {
        $actorUser = $this->db->query(
            'SELECT id, active FROM users WHERE id = ? FOR UPDATE',
            [$actorId]
        )->getRowArray();

        if (!$actorUser || (int) $actorUser['active'] !== 1) {
            return ['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Actor is inactive or not found.'];
        }

        if (ApiRuntimeContext::getUserId() === null && ApiRuntimeContext::getClinicId() === null
            && session('is_impersonating') === true && (int)session('impersonated_clinic_id') === $clinicId) {
            $platform = $this->db->query("SELECT ur.id FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND ur.is_active=1 AND r.slug='super_admin' AND r.clinic_id IS NULL AND r.is_active=1 AND (ur.expires_at IS NULL OR ur.expires_at>NOW()) FOR UPDATE",[$actorId])->getRowArray();
            return $platform ? null : ['success'=>false,'code'=>'FORBIDDEN','message'=>'Platform authority no longer active.'];
        }
        $membership = $this->db->query(
            'SELECT cu.id, cu.status, cu.role_id, r.slug AS role_slug, r.is_active AS role_active, r.clinic_id AS role_clinic_id
             FROM clinic_users cu
             JOIN roles r ON r.id = cu.role_id
             WHERE cu.clinic_id = ? AND cu.user_id = ?
             FOR UPDATE',
            [$clinicId, $actorId]
        )->getRowArray();

        if (!$membership || $membership['status'] !== 'active' || (int) $membership['role_active'] !== 1 || $membership['role_slug'] === 'super_admin') {
            return ['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Actor has no active membership in this clinic.'];
        }

        if ($membership['role_clinic_id'] !== null && (int) $membership['role_clinic_id'] !== $clinicId) {
            return ['success' => false, 'code' => 'FORBIDDEN', 'message' => 'Actor role does not belong to this clinic.'];
        }

        if ($action === 'register_patient') {
            $grants = $this->db->query("SELECT p.action FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id
                WHERE rp.role_id=? AND rp.granted=1 AND p.module='patients' AND p.action IN ('view','create') FOR UPDATE",
                [(int)$membership['role_id']])->getResultArray();
            return array_diff(['view','create'], array_column($grants, 'action')) ? ['success'=>false,'code'=>'FORBIDDEN'] : null;
        }
        $actions=$action==='edit'?['edit','update']:[$action];
        $placeholders=implode(',',array_fill(0,count($actions),'?'));
        $grant=$this->db->query("SELECT rp.permission_id FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? AND rp.granted=1 AND p.module='appointments' AND p.action IN ($placeholders) FOR UPDATE",array_merge([(int)$membership['role_id']],$actions))->getRowArray();
        if (!$grant) return ['success'=>false,'code'=>'FORBIDDEN','message'=>'Appointment permission is no longer active.'];

        return null;
    }

    /**
     * Pre-validate booking input before casts.
     */
    protected function preValidateBookingInput(int $clinicId, ?int $id, array $input, bool $walkIn = false): ?array
    {
        if ($id === null) {
            if (!isset($input['patient_id'])) {
                return ['success' => false, 'code' => 'INVALID_PATIENT', 'message' => 'Patient is required.'];
            }
            if (!($input['patient_id'] instanceof BookingPatient) && ClinicSchedulingSettings::positiveInt($input['patient_id']) === null) {
                return ['success' => false, 'code' => 'INVALID_PATIENT', 'message' => 'Valid patient ID required.'];
            }
        } elseif (isset($input['patient_id']) && ClinicSchedulingSettings::positiveInt($input['patient_id']) === null) {
            return ['success' => false, 'code' => 'INVALID_PATIENT', 'message' => 'Valid patient ID required.'];
        }

        if (!$walkIn && ($id === null || isset($input['appointment_date']))) {
            $rawDate = $input['appointment_date'] ?? null;
            if (!ClinicSchedulingSettings::validDate($rawDate)) {
                return ['success' => false, 'code' => 'INVALID_DATE', 'message' => 'Valid ISO date (YYYY-MM-DD) required.'];
            }
        }

        if (!$walkIn && ($id === null || isset($input['appointment_time']))) {
            $rawTime = $input['appointment_time'] ?? null;
            if (!is_string($rawTime) || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::00)?$/D', $rawTime) !== 1) {
                return ['success' => false, 'code' => 'INVALID_TIME', 'message' => 'Valid appointment time (HH:MM) required.'];
            }
        }

        if ($id === null || isset($input['duration'])) {
            $rawDuration = $input['duration'] ?? null;
            if (ClinicSchedulingSettings::positiveInt($rawDuration, 480) === null) {
                return ['success' => false, 'code' => 'INVALID_DURATION', 'message' => 'Duration must be between 1 and 480 minutes.'];
            }
        }

        if ($id === null || isset($input['appointment_type'])) {
            $rawType = $input['appointment_type'] ?? '';
            if (!in_array($rawType, self::ALLOWED_TYPES, true)) {
                return ['success' => false, 'code' => 'INVALID_APPOINTMENT_TYPE', 'message' => 'Invalid appointment type.'];
            }
        }

        if (isset($input['chair_name']) && !is_string($input['chair_name'])) return ['success'=>false,'code'=>'INVALID_CHAIR','message'=>'Invalid booking resource.'];
        if (isset($input['notes']) && (!is_string($input['notes']) || strlen($input['notes'])>65535)) {
            return ['success' => false, 'code' => 'INVALID_NOTES', 'message' => 'Notes must be a string.'];
        }

        if (array_key_exists('provider_user_id', $input) && $input['provider_user_id'] !== null && $input['provider_user_id'] !== '') {
            if (ClinicSchedulingSettings::positiveInt($input['provider_user_id']) === null) {
                return ['success' => false, 'code' => 'INVALID_PROVIDER', 'message' => 'Valid doctor ID required.'];
            }
        }

        if (array_key_exists('room_id', $input) && $input['room_id'] !== null && $input['room_id'] !== ''
            && ClinicSchedulingSettings::positiveInt($input['room_id']) === null) {
            return ['success'=>false, 'code'=>'INVALID_ROOM', 'message'=>'Valid room ID required.'];
        }

        if (array_key_exists('clinical_procedure_id', $input) && $input['clinical_procedure_id'] !== null && $input['clinical_procedure_id'] !== '') {
            if (ClinicSchedulingSettings::positiveInt($input['clinical_procedure_id']) === null) {
                return ['success' => false, 'code' => 'INVALID_PROCEDURE', 'message' => 'Valid procedure ID required.'];
            }
        }

        return null;
    }

    /**
     * PlanGuard subscription standing wrapper.
     */
    protected function checkSubscriptionStanding(int $clinicId): ?array
    {
        try {
            $standing = $this->planGuard->assertSubscriptionActive($clinicId);
            if (is_array($standing) && isset($standing['allowed']) && !$standing['allowed']) {
                return [
                    'success' => false,
                    'code'    => 'SUBSCRIPTION_INACTIVE',
                    'message' => $standing['message'] ?? 'Subscription required or expired.',
                ];
            }
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'code'    => 'SUBSCRIPTION_INACTIVE',
                'message' => 'Subscription required or expired.',
            ];
        }

        return null;
    }

    /** Keep staff labels, patient identity, free-text notes and replay keys out of activity history. */
    protected static function scheduleAuditMetadata(array $saved, ?array $before, ?array $source, ?array $amendment): array
    {
        $fields = array_flip(['appointment_date', 'appointment_time', 'duration', 'provider_user_id', 'room_id']);
        $metadata = ['after' => array_intersect_key($saved, $fields)];
        if ($source !== null) {
            $metadata['rebooked_from'] = (int) $source['id'];
            $metadata['original_status'] = $source['status'];
            $metadata['original_schedule_revision'] = (int) ($source['schedule_revision'] ?? 0);
        }
        if ($before !== null) {
            $metadata['before'] = array_intersect_key($before, $fields);
        }
        if ($amendment !== null) {
            $metadata['reason'] = $amendment['reason'];
            $metadata['schedule_revision'] = $amendment['revision'];
        }
        return $metadata;
    }

    /**
     * Mandatory audit activity log written directly in transaction with explicit clinic and actor.
     */
    protected function writeActivityLog(
        int $clinicId,
        int $actorId,
        string $action,
        int $appointmentId,
        string $description,
        string $now,
        ?array $metadata = null
    ): void {
        $saved = (new ActivityLogModel($this->db))->insert([
            'clinic_id'   => $clinicId,
            'user_id'     => $actorId,
            'action'      => $action,
            'entity_type' => 'appointment',
            'entity_id'   => $appointmentId,
            'description' => mb_substr($description, 0, 255),
            'metadata'    => $metadata === null ? null : json_encode($metadata, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at'  => $now,
        ]);
        if (!$saved) { throw new \RuntimeException('Required appointment audit failed.'); }
    }
}
