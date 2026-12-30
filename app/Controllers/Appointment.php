<?php

namespace App\Controllers;

use App\Libraries\AppointmentEditReview;
use App\Libraries\BookingDraft;
use App\Libraries\FormRetry;
use App\Libraries\PatientHistoryReturn;
use App\Libraries\RecordRevision;
use App\Libraries\StudioContext;
use App\Services\ClinicalEncounterActionResolver;
use App\Services\ClinicSchedulingSettings;

use App\Services\TreatmentProcedureIntegrationService;

use App\Models\AppointmentModel;
use App\Models\PatientModel;
use App\Services\ActivityLogger;
use App\Services\AppointmentCheckoutService;
use App\Services\AppointmentCheckoutCompletionService;
use App\Services\AppointmentStageReview;
use App\Services\AppointmentRebooking;
use App\Services\AppointmentVisitStageService;
use App\Services\WhatsAppWorkflowService;
use App\Services\ProviderDirectoryService;
use App\Services\AppointmentSchedulingService;

class Appointment extends BaseController
{
    use ClinicalPrint;

    protected $appointmentModel;
    protected $patientModel;
    protected $activityLogger;
    protected $storageService;
    protected WhatsAppWorkflowService $whatsAppWorkflowService;
    protected AppointmentVisitStageService $visitStageService;
    protected AppointmentCheckoutService $checkoutService;
    protected AppointmentCheckoutCompletionService $checkoutCompletionService;
    protected ProviderDirectoryService $providerDirectoryService;
    protected AppointmentSchedulingService $schedulingService;
    protected $db;

    public function __construct() 
    {
        $this->db = \Config\Database::connect();
        $this->appointmentModel = new AppointmentModel($this->db);
        $this->patientModel = new PatientModel($this->db);
        $this->activityLogger = new ActivityLogger(new \App\Models\ActivityLogModel($this->db));
        $this->storageService = new \App\Services\StorageService();
        $this->whatsAppWorkflowService = new WhatsAppWorkflowService();
        $this->visitStageService = new AppointmentVisitStageService();
        $this->checkoutService = new AppointmentCheckoutService();
        $this->checkoutCompletionService = new AppointmentCheckoutCompletionService($this->checkoutService);
        $this->providerDirectoryService = new ProviderDirectoryService($this->db);
        $this->schedulingService = new AppointmentSchedulingService($this->db);
    }

    /** Store only the typed search. Auth, clinic and route permissions are checked on every read. */
    public function filterVisits(string $surface)
    {
        $calendar = $surface === 'calendar';
        $target = $calendar ? 'appointment/calendar' : 'appointments';
        $json = $this->request->isAJAX();
        if ($this->request->getPost('rendered_context') !== StudioContext::marker()) {
            return $json ? $this->response->setStatusCode(403)->setJSON(['error' => 'tenant_context_changed'])
                : redirect()->to($target)->with('error', lang('Studio.contextChanged'));
        }

        $input = $this->request->getPost('search');
        $search = is_string($input) ? trim($input) : '';
        $reference = PatientHistoryReturn::rememberVisitSearch(session(), $search);
        if ($search !== '' && !$reference) {
            return $json ? $this->response->setStatusCode(422)->setJSON(['error' => 'invalid_search'])
                : redirect()->to($target)->with('error', lang('Studio.visitSearchExpired'));
        }
        if ($json) {
            return $this->response->setJSON(['search_ref' => $reference]);
        }

        $date = $this->request->getPost('date');
        $status = $this->request->getPost('status');
        $all = !$calendar && $this->request->getPost('view') === 'all';
        $filters = [
            'date' => is_string($date) && \App\Services\ClinicSchedulingSettings::validDate($date) ? $date : null,
            'status' => is_string($status) && ($status === 'booked' || $this->visitStageService->isKnown($status)
                || ($all && $status === 'recent_missed')) ? $status : null,
            'search_ref' => $reference,
        ];
        if ($calendar) {
            $type = $this->request->getPost('type');
            $filters['type'] = in_array($type, ['consultation','treatment','follow_up','emergency','cleaning','checkup'], true) ? $type : null;
            $filters['mode'] = $this->request->getPost('mode') === 'grid' ? 'grid' : null;
        } elseif ($all) {
            $filters['view'] = 'all';
        }
        $query = http_build_query($filters, '', '&', PHP_QUERY_RFC3986);
        return redirect()->to($target . ($query === '' ? '' : '?' . $query), 303);
    }

    private function visitSearch(): array
    {
        $reference = $this->request->getGet('search_ref');
        if ($reference !== null && $reference !== '') {
            $term = PatientHistoryReturn::visitSearch(session(), $reference);
            return [$term ?? '', $term !== null ? $reference : null, $term === null];
        }
        // Older links can still include the raw name. Do not propagate it to record URLs.
        $input = $this->request->getGet('search');
        $term = is_string($input) ? trim($input) : '';
        return [$term, PatientHistoryReturn::rememberVisitSearch(session(), $term), false];
    }

    public function index()
    {
        // S4-02d: Fail closed if clinic context is missing
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to view appointments.');
        }

        $view = $this->request->getGet('view') ?? '';
        try {
            $clinicToday = \App\Services\ClinicTemporalPolicyService::now(
                (new \App\Services\ClinicSchedulingSettings($this->db))->timezone((int) $clinicId)
            )->format('Y-m-d');
        } catch (\Throwable) {
            $clinicToday = date('Y-m-d');
        }
        $date = $this->request->getGet('date') ?? $clinicToday;
        $status = $this->request->getGet('status');
        $status = is_string($status) ? $status : '';
        [$search, $searchRef, $searchExpired] = $this->visitSearch();
        // Get appointments with filters
        if ($view === 'all') {
            // Get all appointments with pagination (scoped)
            $page = $this->request->getGet('page') ?? 1;
            $limit = 100;
            $offset = ($page - 1) * $limit;
            
            $appointments = $this->appointmentModel->getAppointmentsByClinic($clinicId, $limit, $offset, $search, $status);
            $totalCount = $this->appointmentModel->countAppointmentsByClinic($clinicId, $search, $status);
            $hasMore = ($offset + $limit) < $totalCount;
        } else {
            // Get appointments for specific date (scoped)
            $appointments = $this->appointmentModel->getAppointmentsByDateByClinic($clinicId, $date);
            
            $totalCount = count($appointments);
            $hasMore = false;
        }
        
        $dayboardAppointments = $view === 'all' ? [] : $appointments;

        // Apply client-side filters only for daily view (server-side filtering for all view)
        if ($view !== 'all') {
            // Apply status filter for daily view
            if (!empty($status)) {
                $appointments = array_filter($appointments, function($appointment) use ($status) {
                    return \App\Libraries\AppointmentLabels::matches($appointment['status'], $status);
                });
            }
            
            // Apply search filter for daily view
            $dailySearch = \App\Libraries\PersonNameSearch::normalize($search);
            if ($dailySearch !== '') {
                $appointments = array_filter($appointments, static function (array $row) use ($dailySearch): bool {
                    if (\App\Libraries\PersonNameSearch::matches([$row['first_name'] ?? null, $row['last_name'] ?? null], $dailySearch)) {
                        return true;
                    }
                    foreach ([$row['patient_name'] ?? '', $row['patient_number'] ?? '', $row['phone'] ?? '',
                              $row['email'] ?? '', $row['appointment_type'] ?? '', $row['notes'] ?? ''] as $value) {
                        if (\App\Libraries\PersonNameSearch::matches([(string) $value], $dailySearch)) {
                            return true;
                        }
                    }
                    return false;
                });
            }
        }
        
        $bookingContext = $this->providerDirectoryService->getBookingContext((int) $clinicId);
        $data = [
            'title' => 'Appointment Management',
            'appointments' => $appointments,
            'dayboard_appointments' => $dayboardAppointments,
            'view_mode' => $view,
            'clinic_today' => $clinicToday,
            'selected_date' => $date,
            'selected_date_formatted' => formatDate($date),
            'selected_status' => $status,
            'search_term' => $search, 'search_ref' => $searchRef, 'search_expired' => $searchExpired,
            'chair_options' => $bookingContext['chair_options'],
            'booking_context' => $bookingContext,
            'pagination' => [
                'total_count' => $totalCount,
                'has_more' => $hasMore,
                'current_page' => $view === 'all' ? ($this->request->getGet('page') ?? 1) : 1,
                'limit' => $view === 'all' ? 100 : null
            ]
        ];

        return $this->view('appointment/index', $data);
    }

    public function loadMoreAppointments()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $page = $this->request->getGet('page') ?? 1;
            $search = $this->request->getGet('search') ?? '';
            $status = $this->request->getGet('status') ?? '';
            
            $limit = 100;
            $offset = ($page - 1) * $limit;
            
            $appointments = $this->appointmentModel->getAppointmentsByClinic($clinicId, $limit, $offset, $search, $status);
            $totalCount = $this->appointmentModel->countAppointmentsByClinic($clinicId, $search, $status);
            $hasMore = ($offset + $limit) < $totalCount;
            
            // Format dates and times for display
            foreach ($appointments as &$appointment) {
                if (isset($appointment['appointment_date'])) {
                    $appointment['appointment_date_formatted'] = formatDate($appointment['appointment_date']);
                }
                if (isset($appointment['appointment_time'])) {
                    $appointment['appointment_time_formatted'] = formatTime($appointment['appointment_time']);
                }
                if (isset($appointment['created_at'])) {
                    $appointment['created_at_formatted'] = formatDateTime($appointment['created_at']);
                }
            }
            
            return $this->response->setJSON([
                'success' => true,
                'appointments' => $appointments,
                'pagination' => [
                    'total_count' => $totalCount,
                    'has_more' => $hasMore,
                    'current_page' => $page,
                    'limit' => $limit
                ]
            ]);
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Load more appointments failed: event=APPOINTMENT_LIST_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'success' => false,
                'error' => 'Failed to load appointments'
            ]);
        }
    }

    /** A booking grant alone never authorizes a patient directory lookup. */
    private function canSelectPatient(int $clinicId, int $patientId, array $fields): bool
    {
        if ($this->hasPermission('patients', 'view')
            || (\App\Libraries\BookingPatient::registeredHere($patientId) && $this->hasPermission('patients', 'create'))) {
            return true;
        }

        // Follow-up links carry the originating record. Verify the relationship
        // again on submit, including after a retry, setup or permission change.
        foreach ([
            'rebook_from' => ['appointments', AppointmentModel::class],
            'follow_up_visit' => ['appointments', AppointmentModel::class],
            'examination_id' => ['examinations', \App\Models\ExaminationModel::class],
            'follow_up_treatment' => ['treatments', \App\Models\TreatmentModel::class],
            'clinical_procedure_id' => ['treatments', \App\Models\ClinicalProcedureModel::class],
        ] as $field => [$module, $model]) {
            $id = ClinicSchedulingSettings::positiveInt($fields[$field] ?? null);
            if (!$id || !$this->hasPermission($module, 'view')) {
                continue;
            }
            $origin = (new $model($this->db))->select('patient_id')->findByClinic($clinicId, $id);
            if ((int) ($origin['patient_id'] ?? 0) === $patientId) {
                return true;
            }
        }
        return false;
    }

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to schedule an appointment.');
        }

        if ($this->request->getGet('lookup') === 'booking-intake') {
            $this->response->setHeader('Cache-Control', 'private, no-store');
            $draft = \App\Libraries\BookingPatient::fromSession($this->request->getHeaderLine('X-Booking-Intake'));
            if (!$this->request->isAJAX() || !$draft || !$this->hasPermission('patients', 'create')
                || !$this->hasPermission('patients', 'view') || (int)($draft->fields['created_by'] ?? 0) !== (int)$this->ionAuth->getUserId()) {
                return $this->response->setStatusCode(404)->setJSON(['error'=>lang('Studio.bookingReviewPatient')]);
            }
            return $this->response->setJSON(['fields'=>$draft->intakeFields()]);
        }

        // Retry and setup links identify one submission. Never merge either with URL prefills.
        $retry = FormRetry::take(session(), 'appointment/create', $this->request->getGet('retry'));
        $resume = $retry === null ? $this->request->getGet('resume_booking') : $retry['resume'];
        if ($resume !== null) {
            $key = BookingDraft::pendingKey($resume, (int) $this->ionAuth->getUserId());
            if (!$key) {
                return redirect()->to(base_url('appointment/create'))->with('error', lang('DoctorScheduleSettings.bookingExpired'));
            }
        }
        $fields = $retry !== null ? $retry['draft'] + $retry['context']
            : ($resume !== null ? session()->getTempdata($key) : $this->request->getGet());

        $recovering = $retry !== null || $resume !== null;
        try {
            $clinicNow = \App\Services\ClinicTemporalPolicyService::now(
                (new ClinicSchedulingSettings($this->db))->timezone((int) $clinicId)
            );
        } catch (\Throwable) {
            $clinicNow = null;
        }
        $clinicToday = $clinicNow?->format('Y-m-d') ?? date('Y-m-d');
        $source = null;
        if (isset($fields['rebook_from'])) {
            $sourceId = ClinicSchedulingSettings::positiveInt($fields['rebook_from']);
            $source = $sourceId && $this->hasPermission('appointments', 'view')
                ? $this->appointmentModel->getAppointmentWithPatient($sourceId, $clinicId) : null;
            if (!AppointmentRebooking::eligible($source, (int) $clinicId)) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException();
            }
            $schedule = new \App\Services\AppointmentEffectiveSchedule($this->db);
            $source = AppointmentStageReview::effective($source, $schedule->ready()
                ? $schedule->head((int) $clinicId, $sourceId) : null);
            if ($recovering && !AppointmentRebooking::matches($source, (int) $clinicId, $fields)) {
                return redirect()->to(base_url('appointment/' . $sourceId))->with('error', lang('Studio.recordNeedsReview'));
            }
            $replacement = AppointmentRebooking::replacement($this->db, (int) $clinicId, $source);
            if ($replacement !== null) {
                return $this->reviewReplacement((int) $replacement['id'], $sourceId, $fields['return_to'] ?? null);
            }
            if (!$clinicNow) {
                return redirect()->to(base_url('appointment/' . $sourceId))->with('error', lang('DoctorSchedulingOutcome.failed'));
            }
            if (!$recovering) {
                // Ignore unrelated URL prefills, including patient and treatment IDs.
                $fields = AppointmentRebooking::draft($source, $clinicNow)
                    + ['return_to' => $fields['return_to'] ?? 'appointment/' . $sourceId];
            }
        }

        $patientId = ClinicSchedulingSettings::positiveInt($fields['patient_id'] ?? null);
        $selectedPatient = null;
        if ($patientId && $this->canSelectPatient((int) $clinicId, $patientId, $fields)) {
            if (!$this->hasPermission('patients', 'view')) {
                $this->patientModel->select('id, first_name, last_name, status, deleted_at');
            }
            $selectedPatient = $this->patientModel->where('clinic_id', $clinicId)->find($patientId);
        }
        if ($source && (($selectedPatient['status'] ?? null) !== 'active' || isset($selectedPatient['deleted_at']))) {
            return redirect()->to(base_url('appointment/' . $sourceId))->with('error', lang('AppointmentRebooking.inactive'));
        }
        $pending = $retry ? \App\Libraries\BookingPatient::fromSession($fields['patient_id'] ?? null) : null;
        if ($pending && (!$this->hasPermission('patients', 'create') || !$this->hasPermission('patients', 'view'))) {
            $pending = null;
        }
        $reviewIntake = $pending && ($retry['message'] ?? '') === 'Studio.bookingReviewPatient';
        if ($reviewIntake) {
            $retry['message'] = 'Studio.bookingReopenPatient';
        } elseif ($pending) {
            $selectedPatient = ['id'=>$pending->reference] + $pending->fields;
        }
        if (!empty($fields['patient_id']) && (!$selectedPatient || ($retry && ($selectedPatient['status'] ?? 'active') !== 'active'))) {
            if (!$retry) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
            }
            $selectedPatient = null;
            $retry['draft']['patient_id'] = '';
            $retry['errors']['patient_id'] = true;
        }

        $examinationId = ClinicSchedulingSettings::positiveInt($fields['examination_id'] ?? null);
        $clinicalProcedureId = ClinicSchedulingSettings::positiveInt($fields['clinical_procedure_id'] ?? null);

        $appointmentType = $fields['appointment_type'] ?? null;
        $allowedTypes = ['consultation', 'treatment', 'follow_up', 'emergency', 'cleaning', 'checkup'];
        if (!in_array($appointmentType, $allowedTypes, true)) {
            $appointmentType = null;
        }

        $rawDate = $fields['appointment_date'] ?? $fields['date'] ?? null;
        $requestedDate = is_string($rawDate) ? $this->normalizeDateOnly($rawDate) : null;
        $rawTime = $fields['appointment_time'] ?? null;
        $requestedTime = is_string($rawTime) && preg_match('/^((?:[01][0-9]|2[0-3]):[0-5][0-9])(?::00)?$/D', trim($rawTime), $timeMatch) === 1
            ? $timeMatch[1]
            : null;
        $providerPrefill = \App\Services\ClinicSchedulingSettings::positiveInt($fields['provider_user_id'] ?? null);
        if ($providerPrefill && !$this->providerDirectoryService->findBookable((int)$clinicId,$providerPrefill)) $providerPrefill=null;

        $target = is_string($fields['return_to'] ?? null) ? $fields['return_to'] : '';
        $returnTo = \App\Libraries\DirectoryReturn::normalize($target, ['users'])
            ?? $this->sanitizeInternalReturnTo($target, ['patient', 'patients', 'examination', 'appointment', 'appointments', 'treatment', 'treatments']);
        if ($target === 'dashboard') {
            $returnTo = 'dashboard';
        }
        if (!$returnTo) {
            if ($examinationId) {
                $returnTo = 'examination/' . $examinationId;
            } elseif (!$pending && !empty($selectedPatient['id'])) {
                $returnTo = $this->hasPermission('patients', 'view') ? 'patient/' . (int) $selectedPatient['id'] : 'dashboard';
            }
        }

        $bookingContext = $this->providerDirectoryService->getBookingContext((int) $clinicId);
        $missingResources = empty($bookingContext['providers']) || empty($bookingContext['rooms']);
        $setupFields = $recovering || $missingResources || $source !== null ? $fields : [];
        // A board selection may prefill a normal booking, never a retry or a referral.
        if (!$recovering && !$missingResources && $source === null) {
            $boardRoom = \App\Services\ClinicSchedulingSettings::positiveInt($fields['room_id'] ?? null);
            if (in_array($boardRoom, array_map('intval', array_column($bookingContext['rooms'], 'id')), true)) {
                $setupFields['room_id'] = $boardRoom;
            }
        }
        if ($resume !== null && ($retry === null || $missingResources)) {
            // A language change revisits this URL. Keep the original expiry and
            // retire the setup form as soon as the booking has a doctor.
            $fields['patient_id'] = $selectedPatient['id'] ?? null;
            $fields['step'] = empty($bookingContext['providers']) ? 'doctor' : 'return';
            unset($fields['doctorRetry']);
            session()->set($key, $fields);
        }
        $data = [
            'title' => 'New Appointment',
            'patients' => [], // S4-02e-FIX: Do not preload patient list server-side. Autocomplete will handle it.
            'validation' => \Config\Services::validation(),
            'selected_patient' => $selectedPatient,
            'follow_up_visit' => ClinicSchedulingSettings::positiveInt($fields['follow_up_visit'] ?? null),
            'follow_up_treatment' => ClinicSchedulingSettings::positiveInt($fields['follow_up_treatment'] ?? null),
            'pending_patient' => $pending !== null && !$reviewIntake,
            'review_intake' => $reviewIntake ? $pending->reference : null,
            'rebook_source' => $source,
            'next_booking' => $source ? $this->appointmentModel->getNextAppointmentForPatient($clinicId, $patientId) : null,
            'examination_id' => $examinationId,
            'clinical_procedure_id' => $clinicalProcedureId,
            'appointment_type_prefill' => $appointmentType,
            'chair_options' => $bookingContext['chair_options'],
            'booking_context' => $bookingContext,
            'clinic_today' => $clinicToday,
            'requested_date' => $recovering && $rawDate === '' ? '' : $requestedDate,
            'requested_time' => $requestedTime,
            'provider_id_prefill' => $providerPrefill ?? '',
            'resumed_booking' => $resume,
            'booking_retry' => $retry,
            'languageRetry' => $retry['languageRetry'] ?? null,
            'languageRetryPath' => 'appointment/create',
            'duration_prefill' => \App\Services\ClinicSchedulingSettings::positiveInt($setupFields['duration'] ?? null, 480),
            'room_id_prefill' => \App\Services\ClinicSchedulingSettings::positiveInt($setupFields['room_id'] ?? null),
            'notes_prefill' => $recovering ? ($fields['notes'] ?? '') : '',
            'return_to' => $returnTo
        ];

        return $this->view('appointment/create', $data);
    }

    private function reviewReplacement(int $replacementId, int $sourceId, mixed $returnTo)
    {
        $target = $this->visitReturnTo($returnTo) ?? 'appointment/' . $sourceId;
        return redirect()->to(workflow_context_url('appointment/' . $replacementId, $target))
            ->with('error', lang('AppointmentRebooking.alreadyBooked'));
    }

    public function store()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to schedule an appointment.');
        }

        $resume = $this->request->getPost('resume_booking');
        $key = $resume !== null ? BookingDraft::pendingKey($resume, (int) $this->ionAuth->getUserId(), 'return') : null;
        if ($resume !== null && !$key) {
            return redirect()->to(base_url('appointment/create'))->with('error', lang('DoctorScheduleSettings.bookingExpired'));
        }

        $walkIn = $this->request->getPost('walk_in');
        if ($walkIn !== null && ($walkIn !== '1' || !$this->hasPermission('appointments', 'edit'))) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException();
        }
        $walkIn = $walkIn === '1';
        $reference = $this->request->getPost('patient_id');
        $pending = \App\Libraries\BookingPatient::fromSession($reference);
        if (!$pending && is_string($reference) && str_starts_with($reference, 'new-')) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success'=>false, 'code'=>'PATIENT_REVIEW', 'errors'=>['patient_id'=>lang('Studio.bookingReviewPatient')],
                ]);
            }
            return $this->retryBooking($resume, 'Studio.bookingReviewPatient', ['patient_id'=>true]);
        }
        if ($pending && (!$this->hasPermission('patients', 'create') || !$this->hasPermission('patients', 'view')
            || $this->request->getPost('examination_id') || $this->request->getPost('clinical_procedure_id')
            || $this->request->getPost('rebook_from') !== null)) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException();
        }

        $enqueue = $walkIn && (new \App\Services\AppointmentEffectiveSchedule($this->db))->supportsQueue();
        $rules = [
            'patient_id' => $pending ? 'required' : 'required|integer',
            ...($walkIn ? [] : ['appointment_date'=>'required|valid_date', 'appointment_time'=>'required']),
            'duration' => 'required|integer|greater_than[0]',
            'appointment_type' => 'required|in_list[consultation,treatment,follow_up,emergency,cleaning,checkup]',
            ...($enqueue ? [] : ['room_id'=>'required|integer', 'provider_user_id'=>'required|integer']),
            'clinical_procedure_id' => 'permit_empty|integer',
        ];

        if (!$this->validateData($this->request->getPost(), $rules)) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => lang('UI.validationReviewHighlightedFields'),
                    'errors'  => $this->validator->getErrors(),
                ]);
            }
            return $this->retryBooking($resume, 'UI.validationReviewHighlightedFields', $this->validator->getErrors());
        }

        $patientId = ClinicSchedulingSettings::positiveInt($reference);
        if (!$pending && (!$patientId || !$this->canSelectPatient((int) $clinicId, $patientId, $this->request->getPost()))) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : 0);

        $appointmentData = [
            'patient_id' => $this->request->getPost('patient_id'),
            'appointment_date' => $this->normalizePostedDateOnly('appointment_date'),
            'appointment_time' => $this->request->getPost('appointment_time'),
            'duration' => $this->request->getPost('duration'),
            'appointment_type' => $this->request->getPost('appointment_type'),
            'chair_name' => trim((string) $this->request->getPost('chair_name')),
            'provider_user_id' => $this->request->getPost('provider_user_id'),
            'room_id' => $this->request->getPost('room_id'),
            'notes' => $this->request->getPost('notes'),
            'clinical_procedure_id' => $this->request->getPost('clinical_procedure_id'),
        ];

        $rebookFrom = $this->request->getPost('rebook_from');
        if ($rebookFrom !== null || $this->request->getPost('rebook_revision') !== null) {
            $appointmentData['rebook_from'] = $rebookFrom;
            $appointmentData['rebook_revision'] = $this->request->getPost('rebook_revision');
        }
        if ($pending) {
            $appointmentData['patient_id'] = $pending;
        }
        $result = $walkIn
            ? $this->schedulingService->arriveNow((int) $clinicId, $appointmentData, (int) $currentUserId)
            : $this->schedulingService->createForClinic((int) $clinicId, $appointmentData, (int) $currentUserId, 'session');

        if (!$result['success']) {
            if (($result['code'] ?? '') === 'REBOOK_ALREADY_BOOKED') {
                if ($this->request->isAJAX()) {
                    return $this->response->setStatusCode(409)->setJSON($result);
                }
                return $this->reviewReplacement($result['replacement_id'], (int) $rebookFrom, $this->request->getPost('return_to'));
            }
            $directWalkIn = $walkIn && !$enqueue;
            if ($this->request->isAJAX()) {
                $walkInHelp = $directWalkIn ? $this->walkInFailure($result['code'] ?? '') : null;
                $reviewIntake = ($result['code'] ?? '') === 'PATIENT_REVIEW' && $pending
                    && \App\Libraries\BookingPatient::fromSession($pending->reference);
                if ($reviewIntake) $result['message'] = lang('Studio.bookingReopenPatient');
                $statusCode = (($result['code'] ?? '') === 'EXECUTION_ERROR') ? 500 : 422;
                return $this->response->setStatusCode($statusCode)->setJSON([
                    'success' => false,
                    'message' => $walkInHelp ? lang($walkInHelp['message']) : $result['message'],
                    'code'    => $result['code'] ?? 'ERROR',
                    'review_intake' => $reviewIntake,
                ]);
            }
            if (($result['code'] ?? '') === 'REBOOK_CHANGED') {
                $sourceId = ClinicSchedulingSettings::positiveInt($rebookFrom);
                return redirect()->to(base_url($sourceId ? 'appointment/' . $sourceId : 'appointments'))
                    ->with('error', lang('Studio.recordNeedsReview'));
            }
            $field = $this->bookingErrorField($result['code'] ?? '', $directWalkIn);
            return $this->retryBooking($resume, $this->bookingFailureKey($result, $directWalkIn), $field ? [$field=>true] : []);
        }

        if ($pending) {
            $appointmentData['patient_id'] = $result['appointment']['patient_id'];
        }
        if ($key !== null) {
            session()->removeTempdata($key);
        }
        $success = $enqueue ? 'Studio.walkInSaved' : ($walkIn ? 'Studio.walkInArrived' : 'Studio.noticeAppointmentBooked');
        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success'     => true,
                'message'     => lang($success),
                'id'          => $result['id'] ?? null,
                'appointment' => $result['appointment'] ?? null,
            ]);
        }

        if ($walkIn) {
            return redirect()->to(base_url('dashboard'))->with('success', lang($success));
        }
        $returnTo = $this->resolveCreateReturnTo((int) $appointmentData['patient_id'], $this->request->getPost('examination_id'), $this->request->getPost('return_to'));
        if ($rebookFrom !== null && !str_starts_with((string) $returnTo, 'appointments?')) {
            $savedVisit = 'appointment/' . (int) $result['id'] . '?' . http_build_query([
                'return_to' => $returnTo ?? 'appointment/' . (int) $rebookFrom,
            ]);
            return $this->redirectAfterWorkflow($savedVisit, readPostedReturnTo: false)
                ->with('success', lang('Studio.noticeAppointmentBooked'));
        }
        if ($returnTo) {
            $returnTo = $this->appointmentDateReturnTo($returnTo, (string) ($appointmentData['appointment_date'] ?? ''));
            return $this->redirectAfterWorkflow($returnTo, ['patient', 'patients', 'examination', 'appointment', 'appointments', 'treatment', 'treatments'], $returnTo, false)
                ->with('success', lang('Studio.noticeAppointmentBooked'));
        }

        $examinationId = $this->request->getPost('examination_id');
        if (is_numeric($examinationId)) {
            return $this->redirectAfterWorkflow('examination/' . (int) $examinationId, ['patient', 'patients', 'examination', 'appointment', 'appointments'], null, false)
                ->with('success', lang('Studio.noticeFollowupBooked'));
        }

        $createdDate = (string) ($appointmentData['appointment_date'] ?? '');
        $defaultDestination = $createdDate !== '' ? ('appointment?date=' . rawurlencode($createdDate)) : 'appointment';
        return $this->redirectAfterWorkflow($defaultDestination, ['patient', 'patients', 'examination', 'appointment', 'appointments'], null, false)
            ->with('success', lang('Studio.noticeAppointmentBooked'));
    }

    private function retryBooking(?string $resume, string $message, array $errors = [])
    {
        $draft = FormRetry::fields($this->request, [
            'patient_id', 'appointment_type', 'appointment_date', 'appointment_time', 'duration', 'walk_in',
            'provider_user_id', 'room_id', 'notes',
        ]);
        // Keep navigation and clinical links separate from editable values. They do not
        // authorize a booking. The scheduling service rechecks the patient and procedure.
        $exam = ClinicSchedulingSettings::positiveInt($this->request->getPost('examination_id'));
        $patient = ClinicSchedulingSettings::positiveInt($draft['patient_id'] ?? null);
        $target = $this->request->getPost('return_to');
        $context = [
            'examination_id' => $exam,
            'follow_up_visit' => ClinicSchedulingSettings::positiveInt($this->request->getPost('follow_up_visit')),
            'follow_up_treatment' => ClinicSchedulingSettings::positiveInt($this->request->getPost('follow_up_treatment')),
            'clinical_procedure_id' => ClinicSchedulingSettings::positiveInt($this->request->getPost('clinical_procedure_id')),
            'return_to' => $this->resolveCreateReturnTo($patient ?? 0, $exam, is_string($target) ? $target : ''),
        ];
        $errors = array_fill_keys(array_keys($errors), true);
        if (($sourceId = ClinicSchedulingSettings::positiveInt($this->request->getPost('rebook_from'))) !== null) {
            $context['rebook_from'] = $sourceId;
            $context['rebook_revision'] = $this->request->getPost('rebook_revision');
            $context['return_to'] ??= 'appointment/' . $sourceId;
        }
        $token = FormRetry::issue(session(), 'appointment/create', compact('draft', 'context', 'resume', 'message', 'errors'));
        return redirect()->to(base_url('appointment/create?retry=' . $token));
    }

    private function walkInFailure(string $code): ?array
    {
        return match ($code) {
            'SLOT_UNAVAILABLE' => ['message'=>'Studio.walkInSlotBusy', 'field'=>'walk_in'],
            'PROVIDER_NOT_AVAILABLE' => ['message'=>'Studio.walkInDoctorUnavailable', 'field'=>'provider_user_id'],
            'OUTSIDE_WORKING_HOURS', 'NON_WORKING_DAY', 'CROSS_MIDNIGHT' => ['message'=>'Studio.walkInHours', 'field'=>'walk_in'],
            default => null,
        };
    }

    private function bookingErrorField(string $code, bool $directWalkIn = false): ?string
    {
        if ($directWalkIn && ($help = $this->walkInFailure($code))) return $help['field'];
        return match ($code) {
            'AMENDMENT_REASON_REQUIRED' => 'amendment_reason',
            'PATIENT_REVIEW', 'INVALID_PATIENT', 'PATIENT_NOT_FOUND' => 'patient_id',
            'INVALID_PROCEDURE' => 'clinical_procedure_id',
            'INVALID_APPOINTMENT_TYPE' => 'appointment_type',
            'INVALID_NOTES' => 'notes',
            'INVALID_DATE' => 'appointment_date',
            'INVALID_TIME', 'SLOT_UNAVAILABLE', 'OUTSIDE_WORKING_HOURS', 'CROSS_MIDNIGHT', 'REBOOK_PAST' => 'appointment_time',
            'INVALID_DURATION' => 'duration',
            'PROVIDER_REQUIRED', 'INVALID_PROVIDER', 'PROVIDER_NOT_AVAILABLE' => 'provider_user_id',
            'ROOM_REQUIRED', 'INVALID_ROOM', 'ROOM_NOT_AVAILABLE' => 'room_id',
            default => null,
        };
    }

    private function bookingFailureKey(array $result, bool $directWalkIn = false): string
    {
        if ($directWalkIn && ($help = $this->walkInFailure($result['code'] ?? ''))) return $help['message'];
        if (($result['code'] ?? '') === 'ALREADY_WAITING') {
            return 'Studio.alreadyWaiting';
        }
        if (($result['code'] ?? '') === 'PATIENT_REVIEW') {
            return 'Studio.bookingReviewPatient';
        }
        if (($result['code'] ?? '') === 'REBOOK_PAST') {
            return 'AppointmentRebooking.upcoming';
        }
        if (($result['code'] ?? '') === 'EXECUTION_ERROR') {
            return 'Studio.bookingUnconfirmed';
        }
        // Create returns localized text, unlike edit. Retain the service's exact slot
        // outcome across language changes without copying its rules or storing raw errors.
        foreach (['unavailable', 'clinicOnlyUnavailable', 'roomUnavailable', 'procedureRequiresUpcoming',
            'invalid', 'forbidden', 'schema', 'locked'] as $outcome) {
            $key = 'DoctorSchedulingOutcome.' . $outcome;
            if (($result['message'] ?? null) === lang($key)) {
                return $key;
            }
        }
        return 'DoctorSchedulingOutcome.failed';
    }

    private function resolveCreateReturnTo(int $patientId, $examinationIdRaw, $returnToRaw): ?string
    {
        if (!is_string($returnToRaw)) {
            return null;
        }
        if ($returnToRaw === 'dashboard') {
            return 'dashboard';
        }
        $staff = \App\Libraries\DirectoryReturn::normalize((string) $returnToRaw, ['users']);
        if ($staff !== null) {
            return $staff;
        }
        $returnTo = $this->sanitizeInternalReturnTo((string) $returnToRaw, ['patient', 'patients', 'examination', 'appointment', 'appointments', 'treatment', 'treatments']);
        if (!$returnTo) {
            return null;
        }

        if (preg_match('#^(patients|appointment(?:/calendar)?|appointments(?:/calendar)?|treatment|treatments)(\\?|$)#', $returnTo)) {
            return $returnTo;
        }

        if (preg_match('#^treatments?/(\\d+)$#', $returnTo)) {
            return $returnTo;
        }

        if (\App\Libraries\PatientHistoryReturn::isDestination($patientId, $returnTo)) {
            return $returnTo;
        }

        if (preg_match('#^examination/(\\d+)$#', $returnTo, $matches)) {
            if (!is_numeric($examinationIdRaw)) {
                return null;
            }
            return ((int) $matches[1] === (int) $examinationIdRaw) ? $returnTo : null;
        }

        return null;
    }

    private function visitReturnTo(mixed $target): ?string
    {
        if (!is_string($target)) return null;
        return $target === 'dashboard' ? $target :
            $this->sanitizeInternalReturnTo($target, ['patient', 'patients', 'examination', 'appointment', 'appointments']);
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $appointment = $this->appointmentModel->getAppointmentWithPatient($id, $clinicId);
        
        if (!$appointment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Appointment not found');
        }

        $commandRevision = \App\Services\ClinicalActionRevision::forRecord('appointment', $appointment);
        // Format dates and times for display
        if (isset($appointment['appointment_date'])) {
            $appointment['appointment_date_formatted'] = formatDate($appointment['appointment_date']);
        }
        if (isset($appointment['appointment_time'])) {
            $appointment['appointment_time_formatted'] = formatTime($appointment['appointment_time']);
        }
        if (isset($appointment['created_at'])) {
            $appointment['created_at_formatted'] = formatDateTime($appointment['created_at']);
        }

        $returnTo = \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'appointments')
            ?? $this->visitReturnTo($this->request->getGet('return_to'));
        $returnToContext = 'appointment/' . (int) $appointment['id'];
        $patientId = (int) ($appointment['patient_id'] ?? 0);

        $selectedPatient = [
            'id' => $patientId,
            'patient_id' => $appointment['patient_number'] ?? '',
            'first_name' => $appointment['first_name'] ?? '',
            'last_name' => $appointment['last_name'] ?? '',
            'gender' => $appointment['gender'] ?? '',
            'phone' => $appointment['phone'] ?? '',
        ];

        $checkout = $this->checkoutService->review((int) $clinicId, (int) $appointment['id']);
        $checkoutCompletion = $this->checkoutCompletionService->assessReview($checkout);
        $encounter = (new ClinicalEncounterActionResolver())->resolve(
            (int) $clinicId, $appointment, $checkout['examinations'] ?? null,
            has_permission('examinations', 'view'), has_permission('examinations', 'create'),
            $returnToContext . ($returnTo === 'dashboard' ? '?return_to=dashboard' : ''), has_permission('patients', 'view')
        );
        $linkedExaminations = array_map(
            static fn(array $row): array => [
                'for_visit' => ClinicalEncounterActionResolver::belongsToVisit((int) $clinicId, $appointment, $row),
            ] + array_intersect_key($row, array_flip(['id', 'examination_id', 'examination_type', 'examination_date'])),
            $checkout['examinations']
        );
        $linkedTreatments = array_map(
            static fn(array $row): array => array_intersect_key($row, array_flip(['id', 'treatment_type', 'treatment_name', 'status'])),
            $checkout['treatments']
        );

        $canViewFinance = $this->canViewCheckoutFinance();
        $presentation = ['clinical_state' => $checkout['clinical_state']];
        if ($canViewFinance) {
            $presentation['has_records'] = !empty($checkout['money_trail']['has_records']);
            $presentation += array_intersect_key($checkout, array_flip([
                'billing_state', 'settlement_state', 'has_mixed_invoiceable_currencies',
            ]));
        }
        if (has_permission('finance', 'create')) {
            $quote = \App\Services\ClinicalChargeLineService::invoiceQuote($checkout['invoiceable_charge_lines']);
            if ($quote) {
                $presentation['quote'] = $quote;
                $presentation['invoiceable_charge_line_ids'] = $checkout['invoiceable_charge_line_ids'];
            }
        }

        if (config('ClinicOperations')->manualAppointmentContacts) {
            $this->response->setHeader('Cache-Control', 'no-store, private')->setHeader('Pragma', 'no-cache');
        }
        $contactBeforeRaw = $this->request->getGet('contact_before_id');
        $contactBefore = $contactBeforeRaw === null
            ? null
            : \App\Services\ClinicSchedulingSettings::positiveInt($contactBeforeRaw);
        if ($contactBeforeRaw !== null && $contactBefore === null) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Invalid contact history cursor');
        }
        try {
            $contactHistory = $this->schedulingService->contactHistory(
                (int) $clinicId,
                (int) $appointment['id'],
                (int) $this->ionAuth->getUserId(),
                $contactBefore
            );
        } catch (\DomainException $e) {
            return $this->response->setStatusCode($e->getMessage() === 'SCHEMA_NOT_READY' ? 503 : 403)
                ->setHeader('Cache-Control', 'no-store, private')
                ->setBody(esc(lang('AppointmentContact.failed')));
        }
        $schedule = new \App\Services\AppointmentEffectiveSchedule($this->db);
        $head = $schedule->ready() ? $schedule->head((int) $clinicId, (int) $id) : null;
        $stageRevision = AppointmentStageReview::revision(AppointmentStageReview::effective($appointment, $head));
        $walkIn = \App\Services\AppointmentEffectiveSchedule::needsChair($appointment)
            && has_permission('appointments', 'edit')
            && $this->visitStageService->canTransition($appointment['status'], 'in_chair')
            ? $this->schedulingService->walkInResources((int) $clinicId, $appointment) : null;
        $transitionRetry = FormRetry::take(session(), $returnToContext, $this->request->getGet('retry'),
            review: static function (array $retry) use ($appointment, $checkoutCompletion, $stageRevision, $walkIn): array {
                if (isset($retry['stage']) && ($retry['stage'] !== $appointment['status']
                    || (isset($retry['chair']) ? !$walkIn : !$checkoutCompletion['requires_override']) || !has_permission('appointments', 'edit'))) {
                    unset($retry['stage'], $retry['draft'], $retry['chair']);
                    $retry['message'] = 'UI.appointmentStatusStale';
                } elseif (isset($retry['stage']) && !RecordRevision::matches($retry['reviewed'] ?? null, $stageRevision)) {
                    unset($retry['stage'], $retry['draft'], $retry['chair']);
                    $retry['message'] = 'Studio.recordNeedsReview';
                }
                return $retry;
            });
        $data = [
            'walk_in_resources' => $walkIn,
            'walk_in_setup' => ($walkIn['state'] ?? '') === 'setup' && \App\Libraries\BookingDraft::canResume((int)session('user_id')),
            'transition_retry' => $transitionRetry,
            'languageRetry' => $transitionRetry['languageRetry'] ?? null,
            'title' => 'Appointment Details - ' . $appointment['appointment_id'],
            'appointment' => $appointment,
            'replacement_visit' => AppointmentRebooking::replacement($this->db, (int) $clinicId, $appointment),
            'schedule_amendment' => $head,
            'stage_revision' => $stageRevision,
            'contact_history' => $contactHistory,
            'contact_history_enabled' => config('ClinicOperations')->manualAppointmentContacts,
            'contact_request_key' => bin2hex(random_bytes(24)),
            'appointment_context_patient' => $selectedPatient,
            'appointment_linked_examinations' => $linkedExaminations,
            'appointment_linked_treatments' => $linkedTreatments,
            'command_revision' => $commandRevision,
            'deletion_protected' => $linkedExaminations || $linkedTreatments
                || (new \App\Services\AppointmentEffectiveSchedule($this->db))->deletionProtected((int) $clinicId, (int) $id),
            'appointment_checkout' => $presentation,
            'appointment_checkout_completion' => [
                'requires_examination' => $checkoutCompletion['requires_examination'],
                'can_skip_reception' => $checkoutCompletion['can_skip_reception'],
                'requires_override' => $checkoutCompletion['requires_override'],
                'issue_codes' => $canViewFinance ? $checkoutCompletion['issue_codes'] : [],
            ],
            'appointment_money_summary' => $canViewFinance ? $checkout['summary'] : [],
            'encounter_action' => $encounter,
            'primary_visit_stage' => \App\Services\TodayRoutingService::primaryNextStage((string) ($appointment['status'] ?? '')),
            'appointment_allowed_visit_stages' => $this->visitStageService->allowedNext((string) ($appointment['status'] ?? 'scheduled')),
            'appointment_visit_is_closed' => $this->visitStageService->isTerminal((string) ($appointment['status'] ?? 'scheduled')),
            'return_to_context' => $returnToContext,
            'return_to' => $returnTo
        ];

        if ($canViewFinance && has_permission('finance', 'edit') && ($checkout['summary']['balance_due'] ?? 0) > 0) {
            $invoices = array_filter($checkout['money_trail']['finance_rows'] ?? [],
                static fn($row) => $row['transaction_type'] === 'invoice');
            $data['creditOffer'] = (new \App\Services\ReceiptAllocation($this->db))->creditOffer(
                (int)$clinicId, $patientId, array_column($invoices, 'id'));
        }
        return $this->view('appointment/show', $data);
    }

    public function contactAttempt($id)
    {
        $this->response->setHeader('Cache-Control', 'no-store, private');
        $clinicId = (int)(session()->get('active_clinic_id') ?? 0);
        $actorId = (int)($this->ionAuth->getUserId() ?? 0);
        $appointmentId = \App\Services\ClinicSchedulingSettings::positiveInt($id);
        if ($clinicId <= 0 || $actorId <= 0 || $appointmentId === null) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false,'message' => lang('AppointmentContact.failed')]);
        }
        $result = $this->schedulingService->appendContactNote($clinicId, $appointmentId, $actorId, ['note' => $this->request->getPost('note'),'request_key' => $this->request->getPost('request_key')]);
        $key = ($result['success'] ?? false) ? 'saved' : (($result['code'] ?? '') === 'REPLAY_CONFLICT' ? 'conflict' : 'failed');
        if ($this->request->isAJAX()) {
            $code = $result['code'] ?? '';
            $status = ($result['success'] ?? false) ? 200 : match($code) {
                'FORBIDDEN' => 403,'NOT_FOUND' => 404,'INVALID_INPUT' => 422,'SCHEMA_NOT_READY' => 503,default => 409
            };
            return $this->response->setStatusCode($status)->setJSON(['success' => (bool)($result['success'] ?? false),'message' => lang('AppointmentContact.'.$key)]);
        }
        $redirect = redirect()->to(base_url('appointment/'.$appointmentId).'#contact-history');
        if (!($result['success'] ?? false)) {
            $note = $this->request->getPost('note');
            $requestKey = $this->request->getPost('request_key');
            if (is_string($note) && preg_match('//u', $note) === 1 && mb_strlen($note) <= 2000 && is_string($requestKey) && preg_match('/^[a-f0-9]{32,64}$/D', $requestKey) === 1) {
                session()->setFlashdata('appointment_contact_retry', ['clinic_id' => $clinicId,'actor_id' => $actorId,'appointment_id' => $appointmentId,'note' => $note,'request_key' => $requestKey]);
            }
        }
        return $redirect->with(($result['success'] ?? false) ? 'success' : 'error', lang('AppointmentContact.'.$key));
    }


    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to edit appointments.');
        }

        $appointment = $this->appointmentModel->getAppointmentWithPatient($id, $clinicId);
        
        if (!$appointment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Appointment not found');
        }

        // S4-02e-FIX: Only load the specific patient for this appointment
        $patient = $this->patientModel->where('clinic_id', $clinicId)->find($appointment['patient_id']);
        if (!$patient) {
             throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found in current clinic');
        }

        $slotEditContext = (new \App\Services\AppointmentSlotEditContext($this->db))->issue((int) $clinicId, (int) $appointment['id']);
        $isReschedulable = \App\Services\AppointmentReschedulabilityService::isReschedulable($this->db, (int) $clinicId, $appointment);
        $schedule = new \App\Services\AppointmentEffectiveSchedule($this->db);
        $canAmend = $schedule->eligible((int) $clinicId, $appointment);
        $amending = $this->request->getGet('correct_schedule') === '1';
        $originalAppointment = $appointment;
        if ($amending) {
            if (!$canAmend) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            $head = $schedule->head((int) $clinicId, (int) $id);
            $appointment = array_replace($appointment, array_intersect_key($head ?? [], array_flip(\App\Services\AppointmentEffectiveSchedule::FIELDS)));
        }

        $revision = AppointmentEditReview::revision($originalAppointment);
        $amendmentRevision = $amending ? (int) ($head['revision'] ?? 0) : null;
        $retry = FormRetry::take(session(), AppointmentEditReview::path((int) $id, $amending), $this->request->getGet('retry'),
            review: static fn(array $retry) => AppointmentEditReview::recover($retry, $revision, $isReschedulable, $amendmentRevision));
        $bookingContext = $this->providerDirectoryService->getBookingContext((int) $clinicId);
        $data = [
            'title' => 'Edit Appointment - ' . $appointment['appointment_id'],
            'appointment' => $appointment,
            'slot_edit_context' => $slotEditContext,
            'is_reschedulable' => $amending || $isReschedulable,
            'can_amend_schedule' => $canAmend,
            'amending_schedule' => $amending,
            'record_revision' => $revision,
            'edit_retry' => $retry,
            'languageRetry' => $retry['languageRetry'] ?? null,
            'amendment_key' => $amending ? ($retry['draft']['amendment_key'] ?? bin2hex(random_bytes(16))) : null,
            'amendment_revision' => $amendmentRevision,
            'original_appointment' => $originalAppointment,
            'selected_patient' => $patient,
            'validation' => \Config\Services::validation(),
            'chair_options' => $bookingContext['chair_options'],
            'booking_context' => $bookingContext,
            'return_to' => $this->visitReturnTo($this->request->getGet('return_to'))
        ];

        return $this->view('appointment/edit', $data);
    }

    public function update($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $existingAppointment = $this->appointmentModel->findByClinic($clinicId, $id);
        if (!$existingAppointment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Appointment not found');
        }

        $amending = $this->request->getPost('amendment_key') !== null;
        $reviewed = $this->reviewedRecordRevision();
        $returnTo = $this->visitReturnTo($this->request->getPost('return_to'));
        $retry = function (string $message, array $errors = []) use ($id, $reviewed, $amending, $returnTo) {
            $path = AppointmentEditReview::path((int) $id, $amending);
            $draft = in_array($message, ['AppointmentEdit.reload', 'DoctorSchedulingOutcome.amendmentConflict'], true)
                ? [] : AppointmentEditReview::draft($this->request, $amending);
            $token = FormRetry::issue(session(), $path, compact('draft', 'errors', 'message', 'reviewed'));
            $query = http_build_query(['retry' => $token, 'return_to' => $returnTo]);
            return redirect()->to($path . ($amending ? '&' : '?') . $query);
        };

        $rules = [
            'patient_id' => 'required|integer',
            'appointment_date' => 'required|valid_date',
            'appointment_time' => 'required',
            'duration' => 'required|integer|greater_than[0]',
            'appointment_type' => 'required|in_list[consultation,treatment,follow_up,emergency,cleaning,checkup]',
            'chair_name' => 'permit_empty|max_length[100]',
            'provider_user_id' => 'permit_empty|integer',
        ];

        if (!$this->validateData($this->request->getPost(), $rules)) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => lang('UI.validationReviewHighlightedFields'),
                    'errors'  => $this->validator->getErrors(),
                ]);
            }
            return $retry('UI.validationReviewHighlightedFields', $this->validator->getErrors());
        }

        $appointmentData = [
            'patient_id' => $this->request->getPost('patient_id'),
            'appointment_date' => $this->normalizePostedDateOnly('appointment_date'),
            'appointment_time' => $this->request->getPost('appointment_time'),
            'duration' => $this->request->getPost('duration'),
            'appointment_type' => $this->request->getPost('appointment_type'),
            'chair_name' => trim((string) $this->request->getPost('chair_name')),
            'provider_user_id' => $this->request->getPost('provider_user_id'),
            'room_id' => $this->request->getPost('room_id'),
            'notes' => $this->request->getPost('notes'),
        ];

        if (!array_key_exists('provider_user_id',(array)$this->request->getPost())) unset($appointmentData['provider_user_id']);
        if (!array_key_exists('room_id',(array)$this->request->getPost())) unset($appointmentData['room_id']);
        if ($amending) {
            foreach (['amendment_key', 'amendment_revision', 'amendment_reason'] as $field) {
                $appointmentData[$field] = $this->request->getPost($field);
            }
        }

        $currentUser = $this->getCurrentUser();
        $actorUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : 0);

        $result = $this->schedulingService->updateForClinic((int) $clinicId, (int) $id, $appointmentData, $actorUserId, 'session', $reviewed);

        if (!$result['success']) {
            $message = match ($result['code'] ?? '') {
                'PAST_APPOINTMENT_LOCKED' => lang('DoctorSchedulingOutcome.locked'),
                'PROCEDURE_REQUIRES_UPCOMING' => lang('DoctorSchedulingOutcome.procedureRequiresUpcoming'),
                'AMENDMENT_REASON_REQUIRED' => lang('DoctorSchedulingOutcome.amendmentReasonRequired'),
                'AMENDMENT_CONFLICT' => lang('DoctorSchedulingOutcome.amendmentConflict'),
                'SCHEMA_NOT_READY' => lang('DoctorSchedulingOutcome.schema'),
                default => $result['message'] ?? lang('DoctorSchedulingOutcome.failed'),
            };
            if ($this->request->isAJAX()) {
                $statusCode = match ($result['code'] ?? '') {
                    'AMENDMENT_CONFLICT', 'RECORD_CHANGED' => 409,
                    'SCHEMA_NOT_READY' => 503,
                    'EXECUTION_ERROR' => 500,
                    default => 422,
                };
                return $this->response->setStatusCode($statusCode)->setJSON([
                    'success' => false,
                    'message' => $message,
                    'code'    => $result['code'] ?? 'ERROR',
                    'requires_review' => $statusCode === 409,
                ]);
            }
            $field = $this->bookingErrorField($result['code'] ?? '');
            return $retry($result['message_key'] ?? 'DoctorSchedulingOutcome.failed', $field ? [$field => $message] : []);
        }

        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success'     => true,
                'message'     => lang('DoctorSchedulingOutcome.updated'),
                'id'          => $id,
                'appointment' => $result['appointment'] ?? null,
            ]);
        }

        if ($returnTo) {
            $returnTo = $this->appointmentDateReturnTo($returnTo, (string) ($result['appointment']['appointment_date'] ?? ''), (int) $id);
            return $this->redirectAfterWorkflow($returnTo, returnToOverride: $returnTo, readPostedReturnTo: false)
                ->with('success', lang('DoctorSchedulingOutcome.updated'));
        }

        return $this->redirectAfterWorkflow('appointment/' . $id, ['patient', 'patients', 'examination', 'appointment', 'appointments'])
            ->with('success', lang('DoctorSchedulingOutcome.updated'));
    }

    private function appointmentDateReturnTo(string $returnTo, string $date, int $editedId = 0): string
    {
        if ($date === '' || !preg_match('#^(appointments?(?:/calendar)?)(?:\?(.*))?$#', $returnTo, $matches)) {
            return $returnTo;
        }

        parse_str($matches[2] ?? '', $params);
        if (($params['view'] ?? '') !== 'all') {
            $params['date'] = $date;
            $returnTo = $matches[1] . '?' . http_build_query($params);
        }
        if ($editedId > 0 && in_array($matches[1], ['appointment', 'appointments'], true)) {
            $returnTo .= '#visit-' . $editedId;
        }
        return $returnTo;
    }

    public function delete($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }
            return redirect()->to('/clinic/select');
        }

        $id = (int) $id;
        $clinicId = (int) $clinicId;
        try {
            $deleted = $this->appointmentModel->deleteUnlinked(
                $clinicId, $id, $this->reviewedRecordRevision(),
                fn(array $row): bool => (bool) $this->activityLogger->logAppointmentActivity(
                    'delete', $id, 'appointment.delete'
                )
            );
        } catch (\App\Services\ClinicalRecordChanged) {
            return $this->clinicalCommandFailure('appointment/'.$id);
        } catch (\App\Services\PatientWriteUnconfirmed) {
            return $this->clinicalCommandFailure('appointments', 503, 'commandUnknown');
        } catch (\Throwable $e) {
            log_message('error', 'Appointment deletion failed: {exception}', ['exception'=>get_class($e)]);
            return $this->clinicalCommandFailure('appointment/'.$id, 422, 'deleteFailed');
        }
        if ($deleted === false) {
            if (!$this->request->isAJAX()) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException('Appointment not found');
            }
            return $this->clinicalCommandFailure('appointments', 404, 'recordUnavailable');
        }
        if ($deleted === null) {
            $message = lang('DoctorSchedulingOutcome.linkedVisit');
            return $this->request->isAJAX()
                ? $this->response->setStatusCode(409)->setJSON(['success'=>false, 'requires_review'=>true, 'message'=>$message])
                : redirect()->to(base_url('appointment/'.$id))->with('error', $message);
        }
        $message = lang('Studio.noticeAppointmentDeleted');
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => true, 'message' => $message]);
        }
        $returnTo = $this->sanitizeInternalReturnTo(
            (string) ($this->request->getPost('return_to') ?: $this->request->getGet('return_to')),
            ['patient', 'patients', 'examination', 'appointment', 'appointments']
        );
        return redirect()->to(base_url($returnTo ?: 'appointment'))->with('success', $message);
    }

    public function confirm($id)
    {
        return $this->transitionAppointment($id, 'confirmed');
    }

    public function complete($id)
    {
        return $this->transitionAppointment($id, 'completed');
    }

    public function cancel($id)
    {
        return $this->transitionAppointment($id, 'cancelled');
    }

    public function transition($id)
    {
        $rawStatus = $this->request->getPost('status');
        return $this->transitionAppointment($id, $rawStatus);
    }

    private function transitionFailure(int $id, string $message, ?string $stage = null, bool $walkIn = false)
    {
        if (!has_permission('appointments', 'view')) {
            return redirect()->to(base_url('dashboard'))->with('error', lang($message));
        }
        $path = 'appointment/' . $id;
        // Show current issues and require a fresh acknowledgement. Never replay a
        // decision or expose a reason on another visit or after a stage change.
        $chair = $walkIn && $stage !== null ? array_filter(array_map(
            [\App\Services\ClinicSchedulingSettings::class, 'positiveInt'],
            FormRetry::fields($this->request, ['provider_user_id','room_id'])
        )) : null;
        $draft = $stage === null || $walkIn ? [] : FormRetry::fields($this->request, ['checkout_override_reason']);
        $reviewed = $stage === null ? null : $this->request->getPost('record_revision');
        $token = FormRetry::issue(session(), $path, compact('message', 'draft', 'stage', 'reviewed', 'chair'));
        $target = $this->request->getPost('return_to');
        $today = $target === 'dashboard' || $target === $path . '?return_to=dashboard';
        return redirect()->to(base_url($path . '?retry=' . $token . ($today ? '&return_to=dashboard' : '')));
    }

    private function transitionAppointment($id, $targetStage)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        if (!is_string($targetStage) && !is_numeric($targetStage)) {
            $targetStage = '';
        } else {
            $targetStage = trim((string) $targetStage);
        }

        if (!$this->visitStageService->isKnown($targetStage)) {
            if (!$this->request->isAJAX()) {
                return $this->transitionFailure((int) $id, 'Appointment.stageFailed');
            }
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'This visit stage change is not allowed.',
                'csrf_token' => csrf_hash(),
            ]);
        }

        $rawExpectedStatus = $this->request->getPost('expected_status');
        $hasExpectedStatus = ($rawExpectedStatus !== null && $rawExpectedStatus !== '');
        $expectedStatus = null;
        if ($hasExpectedStatus) {
            if (!is_string($rawExpectedStatus) || !$this->visitStageService->isKnown(trim($rawExpectedStatus))) {
                if (!$this->request->isAJAX()) {
                    return $this->transitionFailure((int) $id, 'Appointment.stageFailed');
                }
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Invalid expected stage.',
                    'csrf_token' => csrf_hash(),
                ]);
            }
            $expectedStatus = trim($rawExpectedStatus);
        }

        if ($targetStage === 'in_chair' && $this->request->getPost('assign_walk_in') === '1') {
            $result = $this->schedulingService->startWalkIn((int) $clinicId, (int) $id,
                (int) session('user_id'), $expectedStatus ?? '', $this->request->getPost('record_revision'),
                $this->request->getPost());
            if (empty($result['success'])) {
                if (!$this->request->isAJAX()) {
                    return $this->transitionFailure((int) $id, $result['message_key'] ?? 'Appointment.stageFailed', $expectedStatus, true);
                }
                return $this->response->setStatusCode($result['code'] === 'RECORD_CHANGED' ? 409 : 422)->setJSON([
                    'success'=>false, 'code'=>$result['code'], 'message'=>$result['message'], 'csrf_token'=>csrf_hash(),
                ]);
            }
            return $this->transitionSuccess((int) $clinicId, (int) $id, $targetStage, $result['appointment']);
        }

        $db = $this->db ?? $this->appointmentModel->db ?? \Config\Database::connect();
        $finish = $targetStage === 'checkout' && $this->request->getPost('finish_if_clear') === '1';
        try {
            if (($finish || $targetStage === 'completed') && ($db->DBDriver ?? '') === 'MySQLi') {
                AppointmentCheckoutCompletionService::beginReview($db);
            } elseif (!$db->transBegin()) {
                throw new \RuntimeException('Database transaction start failed.');
            }
            $appointment = $this->appointmentModel->findForUpdateByClinic((int) $clinicId, (int) $id);

            if (!$appointment) {
                $db->transRollback();
                if (!$this->request->isAJAX()) {
                    throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Appointment not found');
                }
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Appointment not found',
                    'csrf_token' => csrf_hash(),
                ]);
            }

            if ($targetStage === 'in_chair' && \App\Services\AppointmentEffectiveSchedule::needsChair($appointment)) {
                $db->transRollback();
                if (!$this->request->isAJAX()) return $this->transitionFailure((int) $id, 'Studio.chooseChair');
                return $this->response->setStatusCode(422)->setJSON([
                    'success'=>false, 'message'=>lang('Studio.chooseChair'), 'csrf_token'=>csrf_hash(),
                ]);
            }

            $actualCurrentStage = (string) ($appointment['status'] ?? 'scheduled');

            // Reconstruct the reviewed stage on the locked visit. Only a pure
            // status conflict may offer inline actions against a new revision.
            $reviewed = $this->request->getPost('record_revision');
            $sameBooking = RecordRevision::matches($reviewed, AppointmentStageReview::revision($appointment, $expectedStatus));
            if (!$sameBooking || ($hasExpectedStatus && $expectedStatus !== $actualCurrentStage)) {
                $db->transRollback();
                if (!$this->request->isAJAX()) {
                    return $this->transitionFailure((int) $id, $sameBooking ? 'UI.appointmentStatusStale' : 'Studio.recordNeedsReview');
                }
                $canView = $this->hasPermission('appointments', 'view');
                if (!$sameBooking || !$canView) {
                    $conflict = [
                        'success' => false,
                        'error' => 'APPOINTMENT_REVIEW_CHANGED',
                        'message' => lang('Studio.recordNeedsReview'),
                        'allowed_statuses' => [],
                        'requires_review' => true,
                        'csrf_token' => csrf_hash(),
                    ];
                    if ($canView) {
                        $conflict['current_status'] = $actualCurrentStage;
                    }
                    return $this->response->setStatusCode(409)->setJSON($conflict);
                }
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'error' => 'CONFLICT',
                    'record_revision' => AppointmentStageReview::revision($appointment),
                    'message' => 'The appointment status has changed since the page was loaded.',
                    'current_status' => $actualCurrentStage,
                    'allowed_statuses' => $this->visitStageService->allowedNext($actualCurrentStage),
                    'csrf_token' => csrf_hash(),
                ]);
            }

            if (!$this->visitStageService->canTransition($actualCurrentStage, $targetStage)) {
                $db->transRollback();
                $allowedStatuses = $this->visitStageService->allowedNext($actualCurrentStage);
                if (!$this->request->isAJAX()) {
                    return $this->transitionFailure((int) $id, 'Appointment.stageFailed');
                }
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'This visit stage change is not allowed.',
                    'current_status' => $actualCurrentStage,
                    'allowed_statuses' => $allowedStatuses,
                    'csrf_token' => csrf_hash(),
                ]);
            }

            $completionDecision = null;
            // A desk finish can skip an empty handoff. Legacy checkout stays explicit.
            if ($targetStage === 'completed' || $finish) {
                $assessment = $this->assessCheckoutCompletion((int) $clinicId, (int) $id);
                if ($finish && $assessment['can_skip_reception']
                    && $this->visitStageService->canTransition($actualCurrentStage, 'completed')) {
                    $targetStage = 'completed';
                }
            }
            if ($targetStage === 'completed' || ($finish && $assessment['requires_examination'])) {
                try {
                    $completionDecision = $this->authorizeCheckoutCompletion(
                        $assessment,
                        in_array($this->request->getPost('checkout_override'), ['1', 1, true, 'on'], true),
                        $this->request->getPost('checkout_override_reason')
                    );
                } catch (\DomainException $e) {
                    $db->transRollback();
                    if (!empty($assessment['requires_examination'])) {
                        if (!$this->request->isAJAX()) {
                            return $this->transitionFailure((int) $id, 'DoctorScheduleSettings.examRequired');
                        }
                        return $this->response->setStatusCode(422)->setJSON([
                            'success' => false, 'message' => lang('DoctorScheduleSettings.examRequired'),
                            'requires_override' => false, 'csrf_token' => csrf_hash(),
                        ]);
                    }
                    $canViewFinance = $this->canViewCheckoutFinance();
                    $issues = $canViewFinance ? $assessment['issue_codes'] : [];
                    $message = $canViewFinance ? $e->getMessage() : lang('UI.checkoutReviewRequired');
                    if (!$this->request->isAJAX()) {
                        return $this->transitionFailure((int) $id, 'UI.checkoutReviewRequired', $actualCurrentStage);
                    }
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => $message,
                        'checkout_issues' => $issues,
                        'requires_override' => true,
                        'csrf_token' => csrf_hash(),
                    ]);
                }
            }

            $updateSuccess = $this->appointmentModel->conditionalStatusUpdate(
                (int) $clinicId,
                (int) $id,
                $actualCurrentStage,
                $targetStage
            );

            if (!$updateSuccess) {
                $db->transRollback();
                if (!$this->request->isAJAX()) {
                    return $this->transitionFailure((int) $id, 'Appointment.stageFailed');
                }
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => 'Failed to update visit stage',
                    'csrf_token' => csrf_hash(),
                ]);
            }

            $activityDescription = "Appointment visit stage changed from {$actualCurrentStage} to {$targetStage}";
            $auditMetadata = null;
            if (!empty($completionDecision['override'])) {
                $fullDescription = $activityDescription . '; checkout acknowledged ['
                    . implode(', ', $completionDecision['issue_codes'])
                    . ']; reason: ' . $completionDecision['reason'];

                $auditMetadata = [
                    'checkout_override' => true,
                    'issue_codes' => $completionDecision['issue_codes'],
                    'reason' => $completionDecision['reason'],
                    'full_description' => $fullDescription,
                ];

                if (mb_strlen($fullDescription) > 255) {
                    $prefix = "Appointment visit stage changed from {$actualCurrentStage} to {$targetStage}; checkout acknowledged ["
                        . implode(', ', $completionDecision['issue_codes'])
                        . ']; reason: ';
                    $availableForReason = 255 - mb_strlen($prefix) - 3;
                    if ($availableForReason > 0) {
                        $activityDescription = $prefix . mb_substr($completionDecision['reason'], 0, $availableForReason) . '...';
                    } else {
                        $activityDescription = mb_substr($fullDescription, 0, 252) . '...';
                    }
                } else {
                    $activityDescription = $fullDescription;
                }
            }

            $auditResult = $this->activityLogger->logAppointmentActivity(
                'status',
                (int) $id,
                $activityDescription,
                $auditMetadata
            );

            if (!$auditResult || $db->transStatus() === false) {
                $db->transRollback();
                if (!$this->request->isAJAX()) {
                    return $this->transitionFailure((int) $id, 'Appointment.stageFailed');
                }
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => 'Failed to record audit log for visit stage update.',
                    'csrf_token' => csrf_hash(),
                ]);
            }

            if ($db->transStatus() === false || (int) $db->transDepth !== 1) {
                $db->transRollback();
                if (!$this->request->isAJAX()) {
                    return $this->transitionFailure((int) $id, 'Appointment.stageFailed');
                }
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => 'Transaction status invalid.',
                    'csrf_token' => csrf_hash(),
                ]);
            }

            if (!$db->transCommit()) {
                $db->transRollback();
                if (!$this->request->isAJAX()) {
                    return $this->transitionFailure((int) $id, 'Appointment.stageFailed');
                }
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => 'Failed to commit visit stage update.',
                    'csrf_token' => csrf_hash(),
                ]);
            }
        } catch (\Throwable $e) {
            if ((int) ($db->transDepth ?? 0) > 0) {
                $db->transRollback();
            }
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Appointment transition failed: event=APPOINTMENT_TRANSITION_FAILED id={id} exception={exception}', [
                'id' => (int) $id,
                'exception' => get_class($e),
            ]);
            if (!$this->request->isAJAX()) {
                return $this->transitionFailure((int) $id, 'Appointment.stageFailed');
            }
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'An error occurred during visit stage transition.',
                'csrf_token' => csrf_hash(),
            ]);
        }

        if ($targetStage === 'no_show') {
            try {
                $actorUserId = session()->get('user_id') ? (int) session()->get('user_id') : null;
                $this->whatsAppWorkflowService->queueNoShowFollowUp((int) $clinicId, (int) $id, $actorUserId);
            } catch (\Throwable $e) {
                log_message('warning', 'WhatsApp no-show follow-up enqueue failed: event=APPOINTMENT_WHATSAPP_FOLLOWUP_FAILED appointment_id={appointment_id} exception={exception}', [
                    'appointment_id' => (int) $id,
                    'exception' => get_class($e),
                ]);
            }
        }

        return $this->transitionSuccess((int) $clinicId, (int) $id, $targetStage, $appointment);
    }

    private function transitionSuccess(int $clinicId, int $id, string $targetStage, array $appointment)
    {
        $returnTo = $this->sanitizeInternalReturnTo(
            (string) $this->request->getPost('return_to'),
            ['patient', 'patients', 'examination', 'appointment', 'appointments', 'dashboard']
        );

        $encounterUrl = null;
        if ($targetStage === 'in_chair') {
            // The transition has committed. A failed lookup must leave the visit accessible.
            try {
                $view = has_permission('examinations', 'view');
                $create = has_permission('examinations', 'create');
                if ($view || $create) {
                    $exams = (new \App\Models\ExaminationModel())->getAssociatedByAppointmentIdsForClinic((int) $clinicId, [$id]);
                    $action = (new ClinicalEncounterActionResolver())->resolve(
                        (int) $clinicId, $appointment, $exams[$id] ?? null, $view, $create, $returnTo ?: 'appointment/' . (int) $id
                    );
                    if (in_array($action['type'], ['view', 'create'], true)) {
                        $encounterUrl = $action['url'];
                    }
                }
            } catch (\Throwable $e) {
                log_message('warning', 'Visit started without examination link for appointment {id}', ['id' => (int) $id]);
            }
        }

        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success' => true,
                'message' => 'Visit stage updated',
                'status' => $targetStage,
                'encounter_url' => $encounterUrl,
                'current_status' => $targetStage,
                'record_revision' => AppointmentStageReview::revision($appointment, $targetStage),
                'allowed_statuses' => $this->visitStageService->allowedNext($targetStage),
                'csrf_token' => csrf_hash(),
            ]);
        }

        return redirect()
            ->to($encounterUrl ?? base_url($returnTo ?: 'appointment/' . (int) $id))
            ->with('success', lang('Studio.noticeVisitUpdated'));
    }

    public function getAvailableTimeSlots()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $date = $this->request->getGet('date');
        if (!\App\Services\ClinicSchedulingSettings::validDate($date)) {
            return $this->response->setStatusCode(422)->setJSON(['error' => lang('DoctorSchedulingOutcome.invalid')]);
        }

        $duration = $this->request->getGet('duration') ?? getAppointmentDuration();
        $rawChair = $this->request->getGet('chair_name');
        if ($rawChair !== null && !is_string($rawChair)) {
            return $this->response->setStatusCode(422)->setJSON([
                'error' => lang('DoctorSchedulingOutcome.invalid'),
                'code'  => 'INVALID_CHAIR',
            ]);
        }
        $chairName = is_string($rawChair) ? trim($rawChair) : '';
        $rawEditContext = $this->request->getGet('edit_context');
        $rawExcludeId = $this->request->getGet('exclude_id');
        $rawIntent = $this->request->getGet('intent');
        $rawProcedureId = $this->request->getGet('clinical_procedure_id');
        $clinicalProcedureId = ($rawProcedureId === null || $rawProcedureId === '')
            ? null
            : \App\Services\ClinicSchedulingSettings::positiveInt($rawProcedureId);
        $hasEditSignal = $rawIntent === 'edit'
            || ($rawExcludeId !== null && $rawExcludeId !== '')
            || ($rawEditContext !== null && $rawEditContext !== '');
        $adviceIntent = match (true) {
            $clinicalProcedureId !== null, $rawIntent === 'upcoming' => 'upcoming',
            $hasEditSignal => 'edit',
            default => 'create',
        };

        $editContextToken = $adviceIntent === 'edit' && is_string($rawEditContext) ? $rawEditContext : null;
        $rawProvider = $this->request->getGet('provider_user_id');

        $duration = \App\Services\ClinicSchedulingSettings::positiveInt($duration, 480);
        $providerUserId = \App\Services\ClinicSchedulingSettings::positiveInt($rawProvider);
        $excludeId = $adviceIntent === 'edit' ? \App\Services\ClinicSchedulingSettings::positiveInt($rawExcludeId) : null;
        if (!$duration) {
            return $this->response->setStatusCode(422)->setJSON(['error' => lang('DoctorSchedulingOutcome.invalid')]);
        }

        $rawRoom = $this->request->getGet('room_id');
        $roomId = \App\Services\ClinicSchedulingSettings::positiveInt($rawRoom);

        try {
            if ($rawProcedureId !== null && $rawProcedureId !== '' && $clinicalProcedureId === null) {
                throw new \DomainException('INVALID_PROCEDURE');
            }
            if (($rawRoom !== null && $roomId === null) || ($rawProvider !== null && $providerUserId === null)) {
                throw new \DomainException('RESOURCE_UNAVAILABLE');
            }
            $timeSlots = $this->schedulingService->availableSlots(
                (int) $clinicId,
                $date,
                $duration,
                $providerUserId,
                $excludeId,
                $chairName !== '' ? $chairName : null,
                $editContextToken,
                $roomId,
                requireBookableResources: true,
                intent: $adviceIntent,
                partialAdvice: $this->request->getGet('partial') === '1'
            );
        } catch (\DomainException $e) {
            [$code, $key] = match ($e->getMessage()) {
                'CHAIR_REQUIRED', 'INVALID_CHAIR', 'INVALID_PROCEDURE' => [$e->getMessage(), 'invalid'],
                'SCHEMA_NOT_READY' => ['SCHEMA_NOT_READY', 'schema'],
                'RESOURCE_UNAVAILABLE' => ['RESOURCE_UNAVAILABLE', 'resourceUnavailable'],
                default => ['INVALID_SCHEDULING_CONFIG', 'invalid'],
            };
            return $this->response->setStatusCode(422)->setJSON([
                'error' => lang('DoctorSchedulingOutcome.' . $key),
                'code' => $code,
            ]);
        }

        return $this->response->setJSON($timeSlots);
    }

    public function print($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $appointment = $this->appointmentModel->getAppointmentWithPatient($id, $clinicId);
        
        if (!$appointment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Appointment not found');
        }

        $schedule = new \App\Services\AppointmentEffectiveSchedule($this->db);
        $head = $schedule->ready() ? $schedule->head((int) $clinicId, (int) $id) : null;
        $data = [
            'appointment' => $head
                ? array_replace($appointment, array_intersect_key($head, array_flip(\App\Services\AppointmentEffectiveSchedule::FIELDS)))
                : $appointment,
            'original_appointment' => $head ? $appointment : null,
            'clinic' => settings()->getClinicInfo()
        ];

        $html = view('appointment/print', $data);
        
        $fileName = 'appointment_' . ($appointment['appointment_id'] ?? $id) . '.html';
        return $this->printDocument($html, $fileName, (int) $clinicId, 'appointment', (int) $id, 'appointment_print');
    }

    public function calendar()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to view calendar.');
        }

        try {
            $workingHours = (new \App\Services\ClinicSchedulingSettings($this->db))->hours((int) $clinicId);
        } catch (\Throwable $e) {
            $workingHours = ['start' => '09:00', 'end' => '17:00', 'days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday']];
        }

        try {
            $clinicNow = \App\Services\ClinicTemporalPolicyService::now(
                (new \App\Services\ClinicSchedulingSettings($this->db))->timezone((int) $clinicId)
            );
        } catch (\Throwable) {
            $clinicNow = new \DateTimeImmutable();
        }
        $clinicToday = $clinicNow->format('Y-m-d');
        $selectedDate = $this->request->getGet('date') ?? $clinicToday;
        if (!is_string($selectedDate) || !\App\Services\ClinicSchedulingSettings::validDate($selectedDate)) $selectedDate = $clinicToday;
        $bookingContext = $this->providerDirectoryService->getBookingContext((int) $clinicId);
        $status = $this->request->getGet('status');
        $status = is_string($status) && ($status === 'booked' || $this->visitStageService->isKnown($status)) ? $status : '';
        $type = $this->request->getGet('type');
        $type = in_array($type, ['consultation','treatment','follow_up','emergency','cleaning','checkup'], true) ? $type : '';
        [$search, $searchRef, $searchExpired] = $this->visitSearch();
        $agenda = $this->appointmentModel->getAppointmentsByDateByClinic($clinicId, $selectedDate);
        if ($status !== '' || $type !== '' || $search !== '') {
            $agenda = array_filter($agenda, static function (array $row) use ($status, $type, $search): bool {
                if ($status !== '' && !\App\Libraries\AppointmentLabels::matches($row['status'], $status)) return false;
                if ($type !== '' && $row['appointment_type'] !== $type) return false;
                return $search === '' || mb_stripos(implode(' ', [
                    $row['first_name'], $row['last_name'], $row['patient_number'], $row['chair_name'] ?? '',
                    \App\Libraries\AppointmentRoomLabel::forAppointment($row) ?? '',
                ]), $search) !== false;
            });
        }
        $data = [
            'title' => lang('UI.appointmentCalendarTitle'),
            'calendar_now' => $clinicNow->format('Y-m-d\TH:i:s'),
            'calendar_mode' => $this->request->getGet('mode') === 'grid' ? 'grid' : '',
            'selected_status' => $status,
            'selected_type' => $type,
            'search_term' => $search, 'search_ref' => $searchRef, 'search_expired' => $searchExpired,
            'clinic_today' => $clinicToday,
            'selected_date' => $selectedDate,
            'dayboard_appointments' => $agenda,
            'booking_context' => $bookingContext,
            'stats' => $this->appointmentModel->getAppointmentStatsByClinic($clinicId, $clinicToday),
            'workingHours' => $workingHours,
            'chair_options' => $bookingContext['chair_options'],
        ];

        return $this->view('appointment/calendar', $data);
    }

    public function getCalendarEvents()
    {
        try {
            $this->response->setContentType('application/json');
            
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $range = \App\Services\ClinicSchedulingSettings::calendarRange(
                $this->request->getGet('start'), $this->request->getGet('end')
            );
            if ($range === null) {
                return $this->response->setStatusCode(422)->setJSON([
                    'error' => lang('DoctorSchedulingOutcome.invalid'),
                    'events' => [],
                ]);
            }

            [$start, $end] = $range;

            $appointments = $this->appointmentModel->getCalendarAppointmentsByClinic($clinicId, $start, $end);
            
            log_message('debug', 'Found ' . count($appointments) . ' appointments for calendar');
            
            $events = [];
            foreach ($appointments as $appointment) {
                // Format appointment type for display
                $appointmentType = ucwords(str_replace('_', ' ', $appointment['appointment_type'] ?? 'consultation'));
                $doctorLabel = trim((string) ($appointment['chair_name'] ?? ''));
                $titleParts = [
                    trim((string) (($appointment['first_name'] ?? '') . ' ' . ($appointment['last_name'] ?? ''))),
                    $appointmentType,
                ];
                if ($doctorLabel !== '') {
                    $titleParts[] = $doctorLabel;
                }
                
                $events[] = [
                    'id' => $appointment['id'],
                    'title' => implode(' - ', array_filter($titleParts, static fn($value) => $value !== '')),
                    'start' => $appointment['appointment_date'] . 'T' . $appointment['appointment_time'],
                    'end' => $appointment['appointment_date'] . 'T' . date('H:i', strtotime($appointment['appointment_time'] . ' +' . ($appointment['duration'] ?? 30) . ' minutes')),
                    'status' => $appointment['status'] ?? 'scheduled',
                    'patient_id' => $appointment['patient_id'],
                    'provider_user_id' => $appointment['provider_user_id'] ?? null,
                    'room_id' => $appointment['room_id'] ?? null,
                    'room_name_snapshot' => $appointment['room_name_snapshot'] ?? null,
                    'room_label' => \App\Libraries\AppointmentRoomLabel::forAppointment($appointment),
                    'appointment_type' => $appointmentType,
                    'duration' => $appointment['duration'] ?? 30,
                    'doctor_name' => $doctorLabel,
                    'booked_by' => trim((string) (($appointment['creator_first_name'] ?? '') . ' ' . ($appointment['creator_last_name'] ?? ''))),
                ];
            }

            log_message('debug', 'Returning ' . count($events) . ' calendar events');
            
            return $this->response->setJSON($events);
            
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Appointment calendar load failed: event=APPOINTMENT_CALENDAR_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);

            return $this->response->setJSON([
                'error' => lang('UI.appointmentCalendarLoadFailed'),
                'events' => []
            ]);
        }
    }

    protected function canViewCheckoutFinance(): bool
    {
        return has_permission('finance', 'view');
    }

    protected function assessCheckoutCompletion(int $clinicId, int $id): array
    {
        return $this->checkoutCompletionService->assess($clinicId, $id);
    }

    protected function authorizeCheckoutCompletion(array $assessment, bool $override, ?string $reason): array
    {
        return $this->checkoutCompletionService->authorize($assessment, $override, $reason);
    }
}
