<?php

namespace App\Controllers;

use App\Libraries\BookingDraft;

use App\Services\TreatmentProcedureIntegrationService;

use App\Models\AppointmentModel;
use App\Models\PatientModel;
use App\Services\ActivityLogger;
use App\Services\AppointmentCheckoutService;
use App\Services\AppointmentCheckoutCompletionService;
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
        $status = $this->request->getGet('status') ?? '';
        $search = $this->request->getGet('search');
        $search = is_string($search) ? trim($search) : '';
        $validation = session('validation');
        if (!$validation instanceof \CodeIgniter\Validation\Validation) {
            $validation = \Config\Services::validation();
        }

        $quickCreatePatient = null;
        if (old('source_modal') === 'appointment_quick_create') {
            $oldPatientId = old('patient_id');
            if (is_numeric($oldPatientId)) {
                $quickCreatePatient = $this->patientModel->where('clinic_id', $clinicId)->find((int) $oldPatientId);
            }
        }
        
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
                    return $appointment['status'] === $status;
                });
            }
            
            // Apply search filter for daily view
            if ($search !== '') {
                $appointments = array_filter($appointments, static function (array $row) use ($search): bool {
                    $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
                    foreach ([$name, $row['patient_name'] ?? '', $row['patient_number'] ?? '', $row['phone'] ?? '',
                              $row['email'] ?? '', $row['appointment_type'] ?? '', $row['notes'] ?? ''] as $value) {
                        if (mb_stripos((string) $value, $search) !== false) {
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
            'search_term' => $search,
            'validation' => $validation,
            'loadSelect2' => true,
            'quick_create_patient' => $quickCreatePatient,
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

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to schedule an appointment.');
        }

        // A setup link resumes one specific booking. Never mix in query fields from
        // another tab or use the token to authorize a patient or a reservation.
        $resume = $this->request->getGet('resume_booking');
        $fields = $this->request->getGet();
        if ($resume !== null) {
            $key = BookingDraft::key($resume, (int) $this->ionAuth->getUserId());
            $fields = $key ? session()->getTempdata($key) : null;
            if (!in_array($fields['step'] ?? null, ['doctor', 'return'], true)) {
                return redirect()->to(base_url('appointment/create'))->with('error', lang('DoctorScheduleSettings.bookingExpired'));
            }
        }

        $patientId = $fields['patient_id'] ?? null;
        $selectedPatient = null;
        if ($patientId) {
            $selectedPatient = $this->patientModel->where('clinic_id', $clinicId)->find($patientId);
            if (!$selectedPatient) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
            }
        }

        $examinationId = $fields['examination_id'] ?? null;
        $examinationId = is_numeric($examinationId) ? (int)$examinationId : null;
        $clinicalProcedureId = \App\Services\ClinicSchedulingSettings::positiveInt($fields['clinical_procedure_id'] ?? null);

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
        try {
            $clinicToday = \App\Services\ClinicTemporalPolicyService::now(
                (new \App\Services\ClinicSchedulingSettings($this->db))->timezone((int) $clinicId)
            )->format('Y-m-d');
        } catch (\Throwable) {
            $clinicToday = date('Y-m-d');
        }
        $providerPrefill = \App\Services\ClinicSchedulingSettings::positiveInt($fields['provider_user_id'] ?? null);
        if ($providerPrefill && !$this->providerDirectoryService->findBookable((int)$clinicId,$providerPrefill)) $providerPrefill=null;

        $target = is_string($fields['return_to'] ?? null) ? $fields['return_to'] : '';
        $returnTo = \App\Libraries\DirectoryReturn::normalize($target, ['users'])
            ?? $this->sanitizeInternalReturnTo($target, ['patient', 'patients', 'examination', 'appointment', 'appointments', 'treatment', 'treatments']);
        if ($resume !== null && $target === 'dashboard') {
            $returnTo = 'dashboard';
        }
        if (!$returnTo) {
            if ($examinationId) {
                $returnTo = 'examination/' . $examinationId;
            } elseif (!empty($selectedPatient['id'])) {
                $returnTo = 'patient/' . (int) $selectedPatient['id'];
            }
        }

        $bookingContext = $this->providerDirectoryService->getBookingContext((int) $clinicId);
        $setupFields = $resume !== null || empty($bookingContext['providers']) || empty($bookingContext['rooms']) ? $fields : [];
        if ($resume !== null) {
            // A language change revisits this URL. Keep the original expiry and
            // retire the setup form as soon as the booking has a doctor.
            $fields['step'] = empty($bookingContext['providers']) ? 'doctor' : 'return';
            unset($fields['doctorRetry']);
            session()->set($key, $fields);
        }
        $data = [
            'title' => 'New Appointment',
            'patients' => [], // S4-02e-FIX: Do not preload patient list server-side. Autocomplete will handle it.
            'validation' => \Config\Services::validation(),
            'loadSelect2' => true,
            'selected_patient' => $selectedPatient,
            'examination_id' => $examinationId,
            'clinical_procedure_id' => $clinicalProcedureId,
            'appointment_type_prefill' => $appointmentType,
            'chair_options' => $bookingContext['chair_options'],
            'booking_context' => $bookingContext,
            'clinic_today' => $clinicToday,
            'requested_date' => $requestedDate,
            'requested_time' => $requestedTime,
            'provider_id_prefill' => $providerPrefill ?? '',
            'resumed_booking' => $resume,
            'booking_errors' => $resume !== null ? ($fields['errors'] ?? []) : null,
            'booking_error' => $resume !== null ? ($fields['error'] ?? null) : null,
            'duration_prefill' => \App\Services\ClinicSchedulingSettings::positiveInt($setupFields['duration'] ?? null, 480),
            'room_id_prefill' => \App\Services\ClinicSchedulingSettings::positiveInt($setupFields['room_id'] ?? null),
            'notes_prefill' => $resume !== null ? ($fields['notes'] ?? '') : '',
            'return_to' => $returnTo
        ];

        return $this->view('appointment/create', $data);
    }

    public function store()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to schedule an appointment.');
        }

        $resume = $this->request->getPost('resume_booking');
        $key = $resume !== null ? BookingDraft::key($resume, (int) $this->ionAuth->getUserId()) : null;
        if ($resume !== null && (!$key || (session()->getTempdata($key)['step'] ?? null) !== 'return')) {
            return redirect()->to(base_url('appointment/create'))->with('error', lang('DoctorScheduleSettings.bookingExpired'));
        }

        $rules = [
            'patient_id' => 'required|integer',
            'appointment_date' => 'required|valid_date',
            'appointment_time' => 'required',
            'duration' => 'required|integer|greater_than[0]',
            'appointment_type' => 'required|in_list[consultation,treatment,follow_up,emergency,cleaning,checkup]',
            'room_id' => 'required|integer',
            'provider_user_id' => 'required|integer',
            'clinical_procedure_id' => 'permit_empty|integer',
        ];

        if (!$this->validate($rules)) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => lang('UI.validationReviewHighlightedFields'),
                    'errors'  => $this->validator->getErrors(),
                ]);
            }
            if ($this->request->getPost('source_modal') === 'appointment_quick_create') {
                $modalReturnTo = $this->sanitizeInternalReturnTo(
                    $this->request->getPost('return_to'),
                    ['patient', 'patients', 'examination', 'appointment', 'appointments', 'treatment', 'treatments']
                ) ?: 'appointment';
                return redirect()->to(base_url($modalReturnTo))
                    ->withInput()
                    ->with('errors', $this->validator->getErrors())
                    ->with('error', lang('UI.validationReviewHighlightedFields'));
            }
            return $this->retryBooking($key, 'errors', $this->validator->getErrors());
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

        $result = $this->schedulingService->createForClinic((int) $clinicId, $appointmentData, (int) $currentUserId, 'session');

        if (!$result['success']) {
            if ($this->request->isAJAX()) {
                $statusCode = (($result['code'] ?? '') === 'EXECUTION_ERROR') ? 500 : 422;
                return $this->response->setStatusCode($statusCode)->setJSON([
                    'success' => false,
                    'message' => $result['message'],
                    'code'    => $result['code'] ?? 'ERROR',
                ]);
            }
            if ($this->request->getPost('source_modal') === 'appointment_quick_create') {
                $modalReturnTo = $this->sanitizeInternalReturnTo(
                    $this->request->getPost('return_to'),
                    ['patient', 'patients', 'examination', 'appointment', 'appointments', 'treatment', 'treatments']
                ) ?: 'appointment';
                return redirect()->to(base_url($modalReturnTo))
                    ->withInput()
                    ->with('error', $result['message']);
            }
            return $this->retryBooking($key, 'error', $result['message']);
        }

        if ($key !== null) {
            session()->removeTempdata($key);
        }
        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success'     => true,
                'message'     => lang('Studio.noticeAppointmentBooked'),
                'id'          => $result['id'] ?? null,
                'appointment' => $result['appointment'] ?? null,
            ]);
        }

        $returnTo = $this->resolveCreateReturnTo((int) $appointmentData['patient_id'], $this->request->getPost('examination_id'), $this->request->getPost('return_to'));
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

    private function retryBooking(?string $key, string $type, array|string $error)
    {
        // A second tab can own the previous URL and session-wide old input.
        // Restore this submission alone, including absent or cleared procedure IDs.
        $fields = $this->request->getPost([
            'patient_id', 'appointment_type', 'appointment_date', 'appointment_time', 'duration',
            'provider_user_id', 'room_id', 'examination_id', 'clinical_procedure_id', 'notes', 'return_to',
        ]);
        $draft = ['step'=>'return', $type=>$error] + array_filter($fields, 'is_string');
        if ($key === null) {
            $token = BookingDraft::issue($draft, (int) $this->ionAuth->getUserId());
            if (!$token) {
                return redirect()->to(base_url('appointment/create'))->with($type, $error);
            }
        } else {
            $token = $this->request->getPost('resume_booking');
            session()->set($key, $draft); // Preserve the original expiry.
        }
        return redirect()->to(base_url('appointment/create?resume_booking=' . $token));
    }

    private function resolveCreateReturnTo(int $patientId, $examinationIdRaw, $returnToRaw): ?string
    {
        if ($returnToRaw === 'dashboard' && $this->request->getPost('resume_booking') !== null) {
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

        if (preg_match('#^patient/(\d+)(?:\?tab=appointments)?$#D', $returnTo, $matches)) {
            return ((int) $matches[1] === $patientId) ? $returnTo : null;
        }

        if (preg_match('#^examination/(\\d+)$#', $returnTo, $matches)) {
            if (!is_numeric($examinationIdRaw)) {
                return null;
            }
            return ((int) $matches[1] === (int) $examinationIdRaw) ? $returnTo : null;
        }

        return null;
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
                ?? $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'examination', 'appointment', 'appointments']);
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
        $linkedExaminations = array_map(
            static fn(array $row): array => array_intersect_key($row, array_flip(['id', 'examination_id', 'examination_type', 'examination_date'])),
            $checkout['examinations']
        );
        $linkedTreatments = array_map(
            static fn(array $row): array => array_intersect_key($row, array_flip(['id', 'treatment_type', 'treatment_name', 'status'])),
            $checkout['treatments']
        );
        $linkedExaminationIds = array_values(array_filter(array_map(
            static fn(array $row): int => (int) ($row['id'] ?? 0),
            $linkedExaminations
        )));

        $canViewFinance = $this->canViewCheckoutFinance();
        $presentation = ['clinical_state' => $checkout['clinical_state']];
        if ($canViewFinance) {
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
        $data = [
            'title' => 'Appointment Details - ' . $appointment['appointment_id'],
            'appointment' => $appointment,
            'schedule_amendment' => ($schedule = new \App\Services\AppointmentEffectiveSchedule($this->db))->ready()
                ? $schedule->head((int) $clinicId, (int) $id) : null,
            'contact_history' => $contactHistory,
            'contact_history_enabled' => config('ClinicOperations')->manualAppointmentContacts,
            'contact_request_key' => bin2hex(random_bytes(24)),
            'appointment_context_patient' => $selectedPatient,
            'appointment_linked_examinations' => $linkedExaminations,
            'appointment_linked_treatments' => $linkedTreatments,
            'deletion_protected' => $linkedExaminations || $linkedTreatments
                || (new \App\Services\AppointmentEffectiveSchedule($this->db))->deletionProtected((int) $clinicId, (int) $id),
            'appointment_checkout' => $presentation,
            'appointment_checkout_completion' => [
                'requires_override' => $checkoutCompletion['requires_override'],
                'issue_codes' => $canViewFinance ? $checkoutCompletion['issue_codes'] : [],
            ],
            'appointment_money_summary' => $canViewFinance ? $checkout['summary'] : [],
            'selected_examination_id' => $linkedExaminationIds[0] ?? null,
            'appointment_allowed_visit_stages' => $this->visitStageService->allowedNext((string) ($appointment['status'] ?? 'scheduled')),
            'appointment_visit_is_closed' => $this->visitStageService->isTerminal((string) ($appointment['status'] ?? 'scheduled')),
            'return_to_context' => $returnToContext,
            'return_to' => $returnTo
        ];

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

        $bookingContext = $this->providerDirectoryService->getBookingContext((int) $clinicId);
        $data = [
            'title' => 'Edit Appointment - ' . $appointment['appointment_id'],
            'appointment' => $appointment,
            'slot_edit_context' => $slotEditContext,
            'is_reschedulable' => $amending || $isReschedulable,
            'can_amend_schedule' => $canAmend,
            'amending_schedule' => $amending,
            'amendment_key' => $amending ? bin2hex(random_bytes(16)) : null,
            'amendment_revision' => (int) ($head['revision'] ?? 0),
            'original_appointment' => $originalAppointment,
            'selected_patient' => $patient,
            'validation' => \Config\Services::validation(),
            'chair_options' => $bookingContext['chair_options'],
            'booking_context' => $bookingContext,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'examination', 'appointment', 'appointments'])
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

        $rules = [
            'patient_id' => 'required|integer',
            'appointment_date' => 'required|valid_date',
            'appointment_time' => 'required',
            'duration' => 'required|integer|greater_than[0]',
            'appointment_type' => 'required|in_list[consultation,treatment,follow_up,emergency,cleaning,checkup]',
            'chair_name' => 'permit_empty|max_length[100]',
            'provider_user_id' => 'permit_empty|integer',
        ];

        if (!$this->validate($rules)) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => lang('UI.validationReviewHighlightedFields'),
                    'errors'  => $this->validator->getErrors(),
                ]);
            }
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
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
            'status' => (string) ($existingAppointment['status'] ?? 'scheduled'),
            'notes' => $this->request->getPost('notes'),
        ];

        if (!array_key_exists('provider_user_id',(array)$this->request->getPost())) unset($appointmentData['provider_user_id']);
        if (!array_key_exists('room_id',(array)$this->request->getPost())) unset($appointmentData['room_id']);
        if ($this->request->getPost('amendment_key') !== null) {
            foreach (['amendment_key', 'amendment_revision', 'amendment_reason'] as $field) {
                $appointmentData[$field] = $this->request->getPost($field);
            }
        }

        $currentUser = $this->getCurrentUser();
        $actorUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : 0);

        $result = $this->schedulingService->updateForClinic((int) $clinicId, (int) $id, $appointmentData, $actorUserId, 'session');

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
                    'AMENDMENT_CONFLICT' => 409,
                    'SCHEMA_NOT_READY' => 503,
                    'EXECUTION_ERROR' => 500,
                    default => 422,
                };
                return $this->response->setStatusCode($statusCode)->setJSON([
                    'success' => false,
                    'message' => $message,
                    'code'    => $result['code'] ?? 'ERROR',
                ]);
            }
            if (($result['code'] ?? '') === 'AMENDMENT_CONFLICT') {
                // Reopen the newest revision explicitly before accepting new terms.
                $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'examination', 'appointment', 'appointments']);
                return redirect()->to(workflow_context_url('appointment/' . (int) $id . '/edit?correct_schedule=1', $returnTo))
                    ->with('error', $message);
            }
            return redirect()->back()->withInput()->with('error', $message);
        }

        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success'     => true,
                'message'     => lang('DoctorSchedulingOutcome.updated'),
                'id'          => $id,
                'appointment' => $result['appointment'] ?? null,
            ]);
        }

        $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'examination', 'appointment', 'appointments']);
        if ($returnTo) {
            $returnTo = $this->appointmentDateReturnTo($returnTo, (string) ($result['appointment']['appointment_date'] ?? ''));
            return $this->redirectAfterWorkflow($returnTo, returnToOverride: $returnTo, readPostedReturnTo: false)
                ->with('success', lang('DoctorSchedulingOutcome.updated'));
        }

        return $this->redirectAfterWorkflow('appointment/' . $id, ['patient', 'patients', 'examination', 'appointment', 'appointments'])
            ->with('success', lang('DoctorSchedulingOutcome.updated'));
    }

    private function appointmentDateReturnTo(string $returnTo, string $date): string
    {
        if ($date === '' || !preg_match('#^(appointments?(?:/calendar)?)(?:\?(.*))?$#', $returnTo, $matches)) {
            return $returnTo;
        }

        parse_str($matches[2] ?? '', $params);
        if (($params['view'] ?? '') === 'all') {
            return $returnTo;
        }

        $params['date'] = $date;
        return $matches[1] . '?' . http_build_query($params);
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

        $appointment = $this->appointmentModel->findByClinic($clinicId, $id);
        
        if (!$appointment) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Appointment not found']);
            }
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Appointment not found');
        }

        $deleted = $this->appointmentModel->deleteUnlinked((int) $clinicId, (int) $id);
        if ($deleted === null) {
            $message = lang('DoctorSchedulingOutcome.linkedVisit');
            return $this->request->isAJAX() ? $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => $message])
                : redirect()->back()->with('error', $message);
        }
        if ($deleted) {
            // Get patient name for the activity log
            $patient = $this->patientModel->where('clinic_id', $clinicId)->find($appointment['patient_id']);
            $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';
            
            // Log the appointment deletion activity
            $this->activityLogger->logAppointmentActivity(
                'delete',
                $id,
                "Appointment deleted for {$patientName} - {$appointment['appointment_type']} scheduled for " . formatDate($appointment['appointment_date']) . " at " . formatTime($appointment['appointment_time'])
            );
            
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => true, 'message' => 'Appointment deleted successfully']);
            }

            $returnTo = $this->sanitizeInternalReturnTo(
                (string) ($this->request->getPost('return_to') ?: $this->request->getGet('return_to')),
                ['patient', 'patients', 'examination', 'appointment', 'appointments']
            );
            if ($returnTo) {
                return redirect()->to(base_url($returnTo))->with('success', lang('Studio.noticeAppointmentDeleted'));
            }
            return redirect()->to(base_url('appointment'))->with('success', lang('Studio.noticeAppointmentDeleted'));
        } else {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Failed to delete appointment']);
            }
            return redirect()->back()->with('error', 'Failed to delete appointment');
        }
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
                return redirect()->back()->with('error', 'This visit stage change is not allowed.');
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
                    return redirect()->back()->with('error', 'Invalid expected stage.');
                }
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Invalid expected stage.',
                    'csrf_token' => csrf_hash(),
                ]);
            }
            $expectedStatus = trim($rawExpectedStatus);
        }

        $db = $this->db ?? $this->appointmentModel->db ?? \Config\Database::connect();
        if (!$db->transBegin()) {
            if (!$this->request->isAJAX()) {
                return redirect()->back()->with('error', 'Database transaction start failed.');
            }
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Database transaction start failed.',
                'csrf_token' => csrf_hash(),
            ]);
        }

        try {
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

            $actualCurrentStage = (string) ($appointment['status'] ?? 'scheduled');

            if ($hasExpectedStatus && $expectedStatus !== $actualCurrentStage) {
                $db->transRollback();
                $allowedStatuses = $this->visitStageService->allowedNext($actualCurrentStage);
                if (!$this->request->isAJAX()) {
                    return redirect()->back()->withInput()->with('error', 'The appointment status has changed. Please review the updated status.')->with('conflict', true);
                }
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'error' => 'CONFLICT',
                    'message' => 'The appointment status has changed since the page was loaded.',
                    'current_status' => $actualCurrentStage,
                    'allowed_statuses' => $allowedStatuses,
                    'csrf_token' => csrf_hash(),
                ]);
            }

            if (!$this->visitStageService->canTransition($actualCurrentStage, $targetStage)) {
                $db->transRollback();
                $allowedStatuses = $this->visitStageService->allowedNext($actualCurrentStage);
                if (!$this->request->isAJAX()) {
                    return redirect()->back()->with('error', 'This visit stage change is not allowed.');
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
            if ($targetStage === 'completed') {
                $assessment = $this->assessCheckoutCompletion((int) $clinicId, (int) $id);
                try {
                    $completionDecision = $this->authorizeCheckoutCompletion(
                        $assessment,
                        in_array($this->request->getPost('checkout_override'), ['1', 1, true, 'on'], true),
                        $this->request->getPost('checkout_override_reason')
                    );
                } catch (\DomainException $e) {
                    $db->transRollback();
                    $canViewFinance = $this->canViewCheckoutFinance();
                    $issues = $canViewFinance ? $assessment['issue_codes'] : [];
                    $message = $canViewFinance ? $e->getMessage() : lang('UI.checkoutReviewRequired');
                    if (!$this->request->isAJAX()) {
                        return redirect()->back()
                            ->withInput()
                            ->with('checkout_completion_issues', $issues)
                            ->with('error', $message);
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
                    return redirect()->back()->with('error', 'Failed to update visit stage');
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
                    return redirect()->back()->with('error', 'Failed to record audit log for visit stage update.');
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
                    return redirect()->back()->with('error', 'Transaction status invalid.');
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
                    return redirect()->back()->with('error', 'Failed to commit visit stage update.');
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
                return redirect()->back()->with('error', 'An error occurred during visit stage transition.');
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

        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success' => true,
                'message' => 'Visit stage updated',
                'status' => $targetStage,
                'current_status' => $targetStage,
                'allowed_statuses' => $this->visitStageService->allowedNext($targetStage),
                'csrf_token' => csrf_hash(),
            ]);
        }

        $returnTo = $this->sanitizeInternalReturnTo(
            (string) $this->request->getPost('return_to'),
            ['patient', 'patients', 'examination', 'appointment', 'appointments', 'dashboard']
        );

        return redirect()
            ->to(base_url($returnTo ?: 'appointment/' . (int) $id))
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
        $providerUserId = $this->request->getGet('provider_user_id');

        $duration = \App\Services\ClinicSchedulingSettings::positiveInt($duration, 480);
        $providerUserId = $providerUserId === null || $providerUserId === '' ? null : \App\Services\ClinicSchedulingSettings::positiveInt($providerUserId);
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
            if ($rawRoom !== null && $roomId === null) {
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
                intent: $adviceIntent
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
            $clinicToday = \App\Services\ClinicTemporalPolicyService::now(
                (new \App\Services\ClinicSchedulingSettings($this->db))->timezone((int) $clinicId)
            )->format('Y-m-d');
        } catch (\Throwable) {
            $clinicToday = date('Y-m-d');
        }
        $selectedDate = $this->request->getGet('date') ?? $clinicToday;
        if (!\App\Services\ClinicSchedulingSettings::validDate($selectedDate)) $selectedDate = $clinicToday;
        $bookingContext = $this->providerDirectoryService->getBookingContext((int) $clinicId);
        $data = [
            'title' => 'Appointment Calendar',
            'clinic_today' => $clinicToday,
            'selected_date' => $selectedDate,
            'dayboard_appointments' => $this->appointmentModel->getAppointmentsByDateByClinic($clinicId,$selectedDate),
            'booking_context' => $bookingContext,
            'stats' => $this->appointmentModel->getAppointmentStatsByClinic($clinicId),
            'workingHours' => $workingHours,
            'loadSelect2' => true,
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

            $rangeDate = static function ($value): ?string {
                if (!is_string($value) || !preg_match('/^(\d{4}-\d{2}-\d{2})(?:T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})?)?$/D', $value, $match)) {
                    return null;
                }
                return \App\Services\ClinicSchedulingSettings::validDate($match[1]) ? $match[1] : null;
            };
            $startRaw = $this->request->getGet('start');
            $endRaw = $this->request->getGet('end');
            $start = $rangeDate($startRaw);
            $end = $rangeDate($endRaw);
            // FullCalendar sends an exclusive timestamp end. The date-only endpoint
            // also serves existing consumers that send an inclusive end date.
            if ($end !== null && strlen($endRaw) > 10) {
                $end = (new \DateTimeImmutable($end))->modify('-1 day')->format('Y-m-d');
            }
            if ($start === null || $end === null || $start > $end) {
                return $this->response->setStatusCode(422)->setJSON([
                    'error' => lang('DoctorSchedulingOutcome.invalid'),
                    'events' => [],
                ]);
            }

            log_message('debug', 'Calendar events request - Start: ' . $start . ', End: ' . $end);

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
