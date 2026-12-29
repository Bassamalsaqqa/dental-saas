<?php

namespace App\Controllers;

use App\Models\TreatmentModel;
use App\Models\PatientModel;
use App\Models\InventoryModel;
use App\Services\TreatmentStock;
use App\Models\ClinicUserModel;
use App\Libraries\TreatmentCatalog;
use App\Libraries\ClinicalFormRetry;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Services\ActivityLogger;
use App\Models\ExaminationModel;
use App\Services\ClinicalWriteTransaction;
use App\Services\ClinicalActionRevision;
use App\Services\ClinicalRecordChanged;
use App\Services\ClinicalProcedureLifecycleService;
use App\Services\ClinicalChargeLineService;
use App\Services\ClinicalAppointmentContextService;
use App\Services\ClinicSchedulingSettings;
use App\Services\InventoryUsageService;
use App\Services\MoneyTrailService;
use App\Services\StorageService;
use App\Services\TreatmentProcedureIntegrationService;
use App\Services\AcceptedTreatmentQueueService;
use RuntimeException;
use Throwable;
use DomainException;

class Treatment extends BaseController
{
    protected $treatmentModel;
    protected $patientModel;
    protected $inventoryModel;
    protected $activityLogger;
    protected $db;
    protected $storageService;
    protected $chargeLineService;
    protected $treatmentProcedureService;
    protected ClinicalAppointmentContextService $appointmentContextService;

    public function __construct()
    {
        $this->db = \Config\Database::connect();
        $this->treatmentModel = new TreatmentModel($this->db);
        $this->patientModel = new PatientModel();
        $this->inventoryModel = new InventoryModel();
        $this->activityLogger = new ActivityLogger(new \App\Models\ActivityLogModel($this->db));
        $this->storageService = new StorageService();
        $this->chargeLineService = new ClinicalChargeLineService(new \App\Models\ClinicalChargeLineModel($this->db));
        $this->treatmentProcedureService = new TreatmentProcedureIntegrationService($this->db);
        $this->appointmentContextService = new ClinicalAppointmentContextService($this->db);
    }

    public function index()
    {
        $clinicId = (int) session()->get('active_clinic_id');
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select');
        }

        $canCreate = has_permission('treatments', 'create');
        $retry = $canCreate ? ClinicalFormRetry::take(session(), 'treatments', $this->request->getGet('retry')) : null;
        $patient = null;
        if ($retry && $retry['patient']) {
            $patient = $this->patientModel->where('clinic_id', $clinicId)->find($retry['patient']);
            if ($patient) {
                $retry['draft']['patient_id'] = $patient['id'];
            } else {
                $retry['errors']['patient_id'] = lang('Treatment.reselect_patient');
            }
        }
        try {
            // Get filter parameters from URL
            $search = $this->request->getGet('search') ?? '';
            $statusFilter = $this->request->getGet('status') ?? '';
            $typeFilter = $this->request->getGet('type') ?? '';
            
            // The DataTable owns filtered, paginated rows; do not hydrate an unused clinic history.
            $treatmentStats = $this->treatmentModel->getTreatmentStatsByClinic((int) $clinicId);

            $data = [
                'treatingDoctors' => $canCreate
                    ? (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId) : [],
                'title' => 'Treatment Management',
                'treatments' => [],
                'total_treatments' => $treatmentStats['total'],
                'active_treatments' => $treatmentStats['active'],
                'completed_treatments' => $treatmentStats['completed'],
                'search_term' => $search,
                'selected_status' => $statusFilter,
                'selected_type' => $typeFilter,
                'treatment_types' => $this->getTreatmentTypes(),
                'inventory_items' => $this->selectedStock((int) $clinicId, $retry['draft']['usage_items'] ?? []),
                'clinic_providers' => $canCreate ? $this->getClinicProviders((int) $clinicId) : [],
            ];
        } catch (Throwable) {
            log_message('error', 'TREATMENT_INDEX_FAILED');
            
            $data = [
                'title' => 'Treatment Management',
                'treatments' => [],
                'error' => lang('Studio.listFailed'),
            ];
        }
        // Keep the registry preview short. The dashboard and full queue use the standard page size.
        if (has_permission('treatments', 'view')) {
            $data += \App\Libraries\PatientHistoryReturn::clinicalSelection($this->request, 'treatment');
            $requested = $this->request->getGet('accepted_page');
            $page = $requested === null ? null : (ClinicSchedulingSettings::positiveInt($requested) ?? 1);
            try {
                $limit = $page === null ? 8 : AcceptedTreatmentQueueService::PAGE_SIZE;
                $queue = (new AcceptedTreatmentQueueService($this->db))->summary($clinicId, $limit, $page ?? 1);
                $data['accepted_treatment_queue'] = $queue;
                $data['accepted_page'] = $page === null ? null : $queue['page'];
            } catch (Throwable) {
                log_message('error', 'ACCEPTED_TREATMENT_QUEUE_FAILED');
                $data['accepted_queue_unavailable'] = true;
                $data['accepted_page'] = $page;
            }
        }
        $data['patients'] = $patient ? [$patient] : [];
        $data['languageRetry'] = $retry['languageRetry'] ?? null;
        return ClinicalFormRetry::render(session(), $this->retryGuidance($retry), fn() => $this->view('treatment/index', $data));
    }

    public function getTreatmentsData()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $request = $this->request;
            
            // DataTables parameters with defaults
            $draw = intval($request->getVar('draw') ?? 1);
            $start = intval($request->getVar('start') ?? 0);
            $length = max(1, min(200, (int) ($request->getVar('length') ?? 100)));
            
            // Handle search parameter
            $searchParam = $request->getVar('search');
            $searchValue = '';
            if (is_array($searchParam) && isset($searchParam['value'])) {
                $searchValue = trim($searchParam['value']);
            }
            
            // Handle custom filters
            $statusFilter = $request->getVar('status_filter') ?? $request->getVar('status') ?? '';
            $typeFilter = $request->getVar('type_filter') ?? $request->getVar('type') ?? '';
            
            // Handle order parameter
            $orderParam = $request->getVar('order');
            $orderColumn = 0;
            $orderDir = 'desc';
            if (is_array($orderParam) && isset($orderParam[0])) {
                $orderColumn = intval($orderParam[0]['column'] ?? 0);
                $orderDir = $orderParam[0]['dir'] ?? 'desc';
            }
            
            // Column mapping for ordering
            $columns = [
                'patients.first_name',
                'treatments.treatment_type',
                'treatments.status',
                'treatments.start_date'
            ];
            
            $orderColumnName = $columns[$orderColumn] ?? 'treatments.start_date';
            
            // Get total records count (scoped)
            $totalRecords = $this->treatmentModel->countTreatmentsByClinic($clinicId, null, $statusFilter, $typeFilter);
            
            $selection = \App\Libraries\PatientHistoryReturn::clinicalPage(
                $request, 'treatment', $searchValue, $start, $length, $orderColumn . ':' . $orderDir, $statusFilter
            );
            // If no treatments exist, return empty result
            if ($totalRecords == 0) {
                return $this->response->setJSON([
                    'draw' => $draw,
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => []
                ] + $selection);
            }
            
            // Get filtered count
            $filteredRecords = $this->treatmentModel->countTreatmentsByClinic($clinicId, $searchValue, $statusFilter, $typeFilter);
            
            // Get data with ordering and pagination
            $treatments = $this->treatmentModel->getTreatmentsByClinic($clinicId, $length, $start, $searchValue, $statusFilter, $typeFilter, $orderColumnName, $orderDir);
            
            // Format data for DataTables
            $data = [];
            foreach ($treatments as $treatment) {
                $data[] = [
                    'id' => intval($treatment['id'] ?? 0),
                    'patient_name' => trim(($treatment['first_name'] ?? '') . ' ' . ($treatment['last_name'] ?? '')),
                    'gender' => $treatment['gender'] ?? 'other',
                    'phone' => $treatment['phone'] ?? '',
                    'treatment_name' => TreatmentCatalog::recordName($treatment)
                        ?: TreatmentCatalog::displayName($treatment['treatment_type'] ?? ''),
                    'treatment_type' => $treatment['treatment_type'] ?? '',
                    'tooth_number' => $treatment['tooth_number'] ?? '',
                    'description' => $treatment['treatment_description'] ?? '',
                    'status' => $treatment['status'] ?? '',
                    'start_date' => $treatment['start_date'] ?? '',
                    'start_date_formatted' => formatDate($treatment['start_date'] ?? ''),
                    'end_date' => $treatment['end_date'] ?? '',
                    'end_date_formatted' => formatDate($treatment['end_date'] ?? ''),
                    'created_at' => $treatment['created_at'] ?? '',
                    'created_at_formatted' => formatDateTime($treatment['created_at'] ?? ''),
                    'patient_id' => intval($treatment['patient_id'] ?? 0),
                    'patient_number' => $treatment['patient_number'] ?? '',
                ];
            }
            
            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'data' => $data
            ] + $selection);
            
        } catch (\Exception $e) {
            log_message('error', 'TREATMENT_TABLE_FAILED');
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'An error occurred while loading data: ' . $e->getMessage()
            ]);
        }
    }

    private function selectedStock(int $clinicId, $rows): ?array
    {
        if (!TreatmentStock::canRecord($this->db)) return null;
        return TreatmentStock::selected($clinicId, $rows, $this->inventoryModel);
    }

    private function stockOptions(int $clinicId)
    {
        $query = $this->request->getGet('q') ?? '';
        $page = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getGet('page') ?? 1);
        if (!is_string($query) || !$page || $page > intdiv(PHP_INT_MAX, 5)) {
            return $this->response->setStatusCode(400)->setJSON(['results' => []]);
        }

        if (!TreatmentStock::canRecord($this->db)) {
            return $this->response->setStatusCode(422)->setJSON(['results' => []]);
        }
        $options = new \App\Services\InventoryUsageOptions($clinicId, (new \App\Services\ClinicSchedulingSettings($this->db))->today($clinicId), $this->inventoryModel,
            new \App\Models\InventoryBatchModel($this->db), has_permission('inventory', 'view'));
        return $this->response->setCache(['no-store', 'private'])->setJSON($options->page('stock', $query, $page));
    }

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to create a treatment.');
        }

        if ($this->request->getGet('lookup') === 'stock') {
            return $this->stockOptions((int) $clinicId);
        }

        $retry = ClinicalFormRetry::take(session(), 'treatment/create', $this->request->getGet('retry'));
        return $this->createForm((int) $clinicId, $retry['context'] ?? $this->request->getGet(), $this->retryGuidance($retry));
    }

    private function formErrors(?array $retry)
    {
        if ($retry === null) {
            return null;
        }
        $validation = single_service('validation');
        foreach ($retry['errors'] ?? [] as $key => $message) {
            $validation->setError($key, $message);
        }
        if (isset($retry['error'])) {
            $validation->setError('treatment-form', $retry['error']);
        }
        return $validation;
    }

    private function createForm(int $clinicId, array $context, ?array $retry = null)
    {
        $draft = $retry['draft'] ?? null;
        $failure = $retry['error'] ?? null;
        $validating = $draft !== null && $failure === null;
        $examRaw = $context['examination_id'] ?? '';
        $examinationId = ClinicSchedulingSettings::positiveInt($examRaw);
        $patientRaw = $context['patient_id'] ?? '';
        $patientId = ClinicSchedulingSettings::positiveInt($patientRaw);
        $appointmentId = $context['appointment_id'] ?? '';
        $exam = null;
        if ($examRaw !== '') {
            $exam = $examinationId ? (new ExaminationModel())->where('clinic_id', $clinicId)->find($examinationId) : null;
            if (!$exam || \App\Services\ExaminationError::blocked($this->db, (int)$clinicId, (int)$examinationId, false)) {
                return redirect()->to('/treatment')->with('error', 'Examination not found.');
            }
            if ($draft === null && $patientRaw === '') {
                $patientId = (int) $exam['patient_id'];
            }
            if ((int) $exam['patient_id'] !== $patientId) {
                if (!$validating) {
                    throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
                }
                // Keep the existing explicit re-selection prompt. Never select a different patient for the draft.
                $patientId = null;
            }
            if (isset($context['exam_appointment_id']) && $retry !== null
                && (int) ($exam['appointment_id'] ?? 0) !== $context['exam_appointment_id']) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException(lang('DoctorScheduleSettings.changedVisit'));
            }
            if ($appointmentId === '' && $failure === null && !empty($exam['appointment_id'])) {
                $appointmentId = $exam['appointment_id'];
            }
        }

        $selectedPatient = $patientId ? $this->patientModel->where('clinic_id', $clinicId)->find($patientId) : null;
        if (!$selectedPatient && !$validating && ($patientRaw !== '' || $exam || $failure !== null)) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        try {
            $visit = $this->appointmentContextService->resolve($clinicId, (int) ($exam['patient_id'] ?? $patientId), $appointmentId);
            if ((!empty($exam['appointment_id']) && (int) $exam['appointment_id'] !== (int) ($visit['id'] ?? 0))
                || (!$visit && $draft !== null && (isset($context['source_schedule_revision']) || isset($context['source_provider_user_id'])))) {
                throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
            }
        } catch (DomainException $e) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException($e->getMessage());
        }

        if ($visit && !$exam && $draft === null) {
            $id = (int) $visit['id'];
            $linked = (new ExaminationModel())->getAssociatedByAppointmentIdsForClinic($clinicId, [$id]);
            $matches = array_values(array_filter($linked[$id] ?? [], static fn($row) => (int) $row['patient_id'] === $patientId));
            if (count($matches) !== 1) {
                if ($linked !== null && !$matches && has_permission('examinations', 'create')) {
                    return redirect()->to("/examination/create?patient_id=$patientId&appointment_id=$id");
                }
                return redirect()->to("/appointment/$id")->with('error', lang('DoctorScheduleSettings.reviewExam'));
            }
            $exam = $matches[0];
            $examinationId = (int) $exam['id'];
        }

        $validation = $this->formErrors($retry);
        if ($draft !== null && $visit && (
            !is_scalar($context['source_schedule_revision'] ?? null)
            || !is_scalar($context['source_provider_user_id'] ?? null)
            || (string) $context['source_schedule_revision'] !== (string) ($visit['schedule_revision'] ?? '')
            || (string) $context['source_provider_user_id'] !== (string) (int) ($visit['provider_user_id'] ?? 0)
        )) {
            // Let the operator review the current booking before the locked attribution check runs again.
            unset($draft['treating_user_id']);
            if ($failure !== lang('DoctorScheduleSettings.changedVisit')) {
                $validation->setError('treating_user_id', lang('DoctorScheduleSettings.changedVisit'));
            }
        }

        $returnTo = $this->resolveReturnTo(
            (int) ($exam['patient_id'] ?? $selectedPatient['id'] ?? 0), $examinationId,
            $context['return_to'] ?? null, $visit['id'] ?? null
        );
        if (!$returnTo && $draft === null) {
            if ($examinationId) {
                $returnTo = 'examination/' . $examinationId;
            } elseif ($selectedPatient) {
                $returnTo = 'patient/' . (int) $selectedPatient['id'];
            }
        }

        $tooth = is_string($context['tooth_number'] ?? null) ? trim($context['tooth_number']) : '';
        try {
            $treatingDoctors = (new \App\Services\ProviderDirectoryService($this->db))->listForClinic($clinicId);
        } catch (Throwable $e) {
            log_message('error', 'TREATMENT_DOCTOR_LIST_FAILED');
            $treatingDoctors = null;
        }
        $data = [
            'title' => 'Create New Treatment',
            'patients' => $selectedPatient ? [$selectedPatient] : [],
            'treatment_types' => $this->getTreatmentTypes(),
            'validation' => $validation,
            'treatmentDraft' => $draft,
            'selected_examination_id' => $examinationId,
            'treatingDoctors' => $treatingDoctors,
            'visit' => $visit,
            'selected_appointment_id' => $visit['id'] ?? null,
            'selected_tooth_number' => preg_match('/^[A-Za-z0-9-]{1,10}$/D', $tooth) ? $tooth : '',
            'inventory_items' => $this->selectedStock($clinicId, $draft['usage_items'] ?? []),
            'clinic_providers' => $this->getClinicProviders($clinicId),
            'return_to' => $returnTo,
        ];

        if ($retry !== null) {
            // An inline validation response is served on the POST path. Language links need the GET form.
            $context['exam_appointment_id'] = (int) ($exam['appointment_id'] ?? 0);
            $retry['context'] = array_filter($context, 'is_scalar');
            $data['languageRetryPath'] = 'treatment/create';
            $data['languageRetry'] = $retry['languageRetry'] ?? ClinicalFormRetry::issue(session(), 'treatment/create', $retry);
        }
        return ClinicalFormRetry::render(session(), null, fn() => $this->view('treatment/create', $data));
    }

    private function retryQuickTreatment(string $returnTo, string $errorKey, array $errors = [])
    {
        $token = ClinicalFormRetry::issue(session(), 'treatments', [
            'patient' => ClinicSchedulingSettings::positiveInt($this->request->getPost('patient_id')),
            'draft' => ['source_modal'=>'treatment_quick_create'] + $this->validationDraft(),
            'errorKey' => $errorKey,
            'errors' => $errors,
        ]);
        return redirect()->to(base_url($returnTo . (str_contains($returnTo, '?') ? '&' : '?') . 'retry=' . $token));
    }

    public function store()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $rules = [
            'patient_id' => 'required|integer',
            'treatment_type' => TreatmentCatalog::validationRule(),
            'tooth_number' => 'permit_empty|string|max_length[10]',
            'description' => 'required|min_length[10]',
            'start_date' => 'required|valid_date',
            'estimated_duration' => 'required|integer|greater_than[0]',
            'examination_id' => 'permit_empty|integer',
            'procedure_intent' => 'permit_empty|in_list[planned,start_now]',
            'appointment_id' => 'permit_empty|integer',
        ];
        $rules = array_merge($rules, $this->chargeLineValidationRules());

        $context = $this->request->getPost([
            'patient_id', 'examination_id', 'appointment_id', 'source_schedule_revision', 'source_provider_user_id', 'return_to',
        ]);
        $hasSource = isset($context['source_schedule_revision']) || isset($context['source_provider_user_id']);
        $quickCreate = $this->request->getPost('source_modal') === 'treatment_quick_create'
            && ($context['appointment_id'] ?? '') === '' && ($context['examination_id'] ?? '') === '' && !$hasSource;
        if ($quickCreate) {
            $modalReturnTo = $this->resolveReturnTo(0, null, $context['return_to'] ?? null, null);
            if (!$modalReturnTo || !preg_match('#^treatments?(\?|$)#', $modalReturnTo)) {
                $modalReturnTo = 'treatment';
            }
        }
        if (!$this->validate($rules)) {
            if ($quickCreate) {
                return $this->retryQuickTreatment($modalReturnTo, 'Studio.checkFields', $this->validator->getErrors());
            }

            return $this->createForm((int) $clinicId, $context, [
                'draft' => $this->validationDraft(), 'errors' => $this->validator->getErrors(),
            ]);
        }

        $patientId = ClinicSchedulingSettings::positiveInt($context['patient_id'] ?? null);
        if (!$patientId) {
            return redirect()->to('/treatment')->with('error', lang('Treatment.reselect_patient'));
        }
        $examinationId = ClinicSchedulingSettings::positiveInt($context['examination_id'] ?? null);
        if (($context['examination_id'] ?? '') !== '') {
            $exam = $examinationId ? (new ExaminationModel())->where('clinic_id', $clinicId)->find($examinationId) : null;
            if (!$exam || (int) $exam['patient_id'] !== $patientId) {
                return redirect()->to('/treatment')->with('error', 'Invalid examination selection.');
            }
        }

        try {
            $appointmentContext = $this->appointmentContextService->resolve((int) $clinicId, $patientId, $context['appointment_id'] ?? null);
        } catch (DomainException $e) {
            return redirect()->to('/treatment')->with('error', lang('DoctorScheduleSettings.changedVisit'));
        }

        if ($appointmentContext && !$examinationId) {
            return redirect()->to('/appointment/' . $appointmentContext['id'])->with('error', lang('DoctorScheduleSettings.reviewExam'));
        }
        if ((!$appointmentContext && $hasSource)
            || (!empty($exam['appointment_id']) && (int) $exam['appointment_id'] !== (int) ($appointmentContext['id'] ?? 0))) {
            return redirect()->to('/treatment')->with('error', lang('DoctorScheduleSettings.changedVisit'));
        }

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : null);
        if (!$currentUserId) {
            return redirect()->to('/treatment')->with('error', 'Authenticated user context is required.');
        }

        $treatmentData = [
            'clinic_id' => $clinicId,
            'patient_id' => $this->request->getPost('patient_id'),
            'examination_id' => $examinationId,
            'treatment_name' => $this->getTreatmentName($this->request->getPost('treatment_type')),
            'treatment_type' => $this->request->getPost('treatment_type'),
            'tooth_number' => $this->request->getPost('tooth_number') ?: null,
            'treatment_description' => $this->request->getPost('description'),
            'treatment_notes' => $this->request->getPost('treatment_notes') ?: null,
            'cost' => 0,
            'start_date' => $this->request->getPost('start_date'),
            'estimated_duration' => $this->request->getPost('estimated_duration'),
            'status' => 'active',
            'created_by' => $currentUserId,
        ];

        try {
            $treatmentId = ClinicalWriteTransaction::run($this->db, function () use (&$usageResult, $clinicId, $treatmentData, $currentUserId, $appointmentContext) {
                $lockedExam = ClinicalWriteTransaction::lockParents(
                    $this->db, (int) $clinicId, $treatmentData['patient_id'],
                    $treatmentData['examination_id']
                );
                if ((int) ($lockedExam['appointment_id'] ?? 0) !== (int) ($appointmentContext['id'] ?? 0)
                    || \App\Services\ExaminationError::blocked($this->db, (int)$clinicId, (int)$treatmentData['examination_id'])
                    || ($lockedExam && !in_array($lockedExam['status'], ExaminationModel::VISIT_STATUSES, true))) {
                    throw new DomainException(lang('DoctorScheduleSettings.reviewExam'));
                }
                $treatmentData += $this->appointmentContextService->attribution(
                    (int) $clinicId, (int) $treatmentData['patient_id'], $appointmentContext, $this->request->getPost()
                );
                if (!$this->treatmentModel->insert($treatmentData)) {
                    throw new RuntimeException('Failed to create treatment. Please check your input and try again.');
                }

                $treatmentId = (int) $this->treatmentModel->getInsertID();
                if ($treatmentId < 1) {
                    throw new RuntimeException('Missing treatment identity.');
                }
                $usageResult = $this->recordInventoryUsage($clinicId, $treatmentId);
                if ($usageResult && !$usageResult['success']) {
                    throw new RuntimeException('Materials were not recorded.');
                }

                $treatmentForCharge = array_merge($treatmentData, [
                    'id' => $treatmentId,
                    'clinic_id' => (int) $clinicId,
                ]);
                $chargeResult = $this->chargeLineService->syncTreatmentChargeLine(
                    (int) $clinicId,
                    $treatmentForCharge,
                    $this->request->getPost(),
                    $currentUserId
                );
                if (!$chargeResult['success']) {
                    throw new RuntimeException((string) $chargeResult['message']);
                }

                $this->treatmentProcedureService->createForTreatment(
                    (int) $clinicId,
                    $treatmentForCharge,
                    (string) ($this->request->getPost('procedure_intent') ?: 'planned'),
                    $currentUserId,
                    $chargeResult['line'] ?? null,
                    isset($appointmentContext['id']) ? (int) $appointmentContext['id'] : null
                );

                return $treatmentId;
            }, true);
        } catch (Throwable $e) {
            log_message('error', 'TREATMENT_CREATE_FAILED');
            $error = $this->writeFailureKey($e, $usageResult ?? null);

            if ($quickCreate) {
                return $this->retryQuickTreatment($modalReturnTo, $error);
            }

            // Preserve both the explicit encounter and the examination's link, including an absent link.
            $context['patient_id'] = $patientId;
            $context['examination_id'] = $examinationId;
            $context['appointment_id'] = $appointmentContext['id'] ?? null;
            $context['exam_appointment_id'] = (int) ($exam['appointment_id'] ?? 0);
            $retry = ClinicalFormRetry::issue(session(), 'treatment/create', [
                'context' => array_filter($context, 'is_scalar'),
                'draft' => $this->validationDraft(),
                'errorKey' => $error,
            ]);
            return redirect()->to(base_url('treatment/create?retry=' . $retry));
        }

        $patient = $this->patientModel->where('clinic_id', $clinicId)->find($treatmentData['patient_id']);
        $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';
        $this->activityLogger->logTreatmentActivity(
            'create',
            $treatmentId,
            "New {$treatmentData['treatment_type']} treatment created for {$patientName}"
        );

        $returnTo = $this->resolveReturnTo(
            (int) $treatmentData['patient_id'], $examinationId, $context['return_to'] ?? null, $appointmentContext['id'] ?? null
        ) ?? ($examinationId ? 'examination/' . $examinationId : 'treatment');
        return $this->redirectAfterWorkflow($returnTo, [], null, false)
            ->with('success', lang('Treatment.created') . ($usageResult['warning'] ?? ''));
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $treatment = $this->treatmentModel->getTreatmentWithPatientInfoByClinic($clinicId, $id);
        
        if (!$treatment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }

        $path = 'treatment/' . (int) $id;
        $comparison = ClinicalFormRetry::take(session(), $path, $this->request->getGet('retry'));
        if ($comparison && $comparison['record_patient_id'] !== (int) $treatment['patient_id']) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }

        $usageRecords = $this->treatmentModel->reviewedUsage((int)$clinicId, (int)$id, false);
        if ($usageRecords) {
            usort($usageRecords, static fn($a, $b) => $b['usage_date'] <=> $a['usage_date']);
        }

        $canViewFinance = has_permission('finance', 'view');
        $patientId = (int) $treatment['patient_id'];
        $examId = (int) ($treatment['examination_id'] ?? 0);
        // Both the context action and Back must use the same current patient binding.
        $examTarget = $examId && has_permission('examinations', 'view')
            ? $this->resolveReturnTo($patientId, $examId, "examination/$examId", null) : null;
        $requested = $this->request->getGet('return_to');
        $procedure = $this->treatmentProcedureService->getForTreatment((int) $clinicId, (int) $id);
        $appointmentTarget = null;
        $linkedAppointmentId = (int) ($procedure['scheduled_appointment_id'] ?? 0) ?: (int) ($treatment['appointment_id'] ?? 0);
        if ($linkedAppointmentId > 0 && has_permission('appointments', 'view')) {
            try {
                $visit = $this->appointmentContextService->resolve((int) $clinicId, $patientId, $linkedAppointmentId);
                if ($visit && !empty($visit['id'])) {
                    $appointmentTarget = 'appointment/' . (int) $visit['id'];
                }
            } catch (\Throwable) {
                $appointmentTarget = null;
            }
        }
        $careMode = $this->careMode($treatment, $procedure);
        $canRecordMaterials = TreatmentStock::canRecord($this->db);
        $data = [
            'canRecordMaterials' => $canRecordMaterials,
            'versions' => (new \App\Services\ClinicalVersions($this->db))->page('treatment', $treatment, $this->request->getGet('versions')),
            'title' => lang('Treatment.treatment_details'),
            'conflictDraft' => $comparison['comparison'] ?? [],
            'languageRetryPath' => $path,
            'languageRetry' => $comparison['languageRetry'] ?? null,
            'command_revision' => ClinicalActionRevision::forRecord('treatment', $treatment, $procedure, $usageRecords),
            'careMode' => $careMode,
            'removable' => has_permission('treatments', 'delete')
                && $this->removable($treatment, $procedure, $usageRecords, false),
            'examination_target' => $examTarget,
            'appointment_target' => $appointmentTarget,
            'treatment' => $treatment,
            'usage_records' => $usageRecords,
            'completionStock' => $canRecordMaterials && $careMode === 'edit' && $treatment['status'] === 'active' && has_permission('treatments', 'edit')
                ? \App\Services\TreatmentStock::completion((int)$clinicId, (int)session('user_id'), $treatment, !empty($usageRecords)) : null,
            'enteredInError' => \App\Services\ExaminationError::blocked($this->db, (int)$clinicId, $examId, false),
            'ownPrice' => (new \App\Services\TreatingDoctorPrice($this->db))
                ->forTreatment((int)$clinicId, $treatment),
            ...(($canViewFinance || has_permission('finance', 'create')) ? $this->chargeLineService->treatmentChargeState((int) $clinicId, (int) $id) : []),
            'procedure_lifecycle' => $procedure,
            'money_trail' => $canViewFinance ? (new MoneyTrailService(includePayouts: (new \App\Services\PermissionService())->maySeeTeamEarnings((int)session('user_id'))))->forTreatment((int) $clinicId, (int) $id) : [],
            'return_to' => $requested === $examTarget ? $examTarget
                : (\App\Services\DoctorWorkspace::returnTarget($requested, 'treatments')
                    ?? $this->resolveReturnTo($patientId, null, $requested, null)),
        ];

        return $this->view('treatment/show', $data);
    }

    public function accept($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        $currentUser = $this->getCurrentUser();
        $actorId = $currentUser ? (int) $currentUser->id : (int) (session()->get('user_id') ?? 0);
        $treatment = $this->treatmentModel->where('clinic_id', $clinicId)->find((int) $id);
        if (!$treatment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }

        $detail = 'treatment/' . (int) $id;
        $returnTo = $this->resolveReturnTo((int) $treatment['patient_id'], (int) ($treatment['examination_id'] ?? 0),
            $this->request->getPost('return_to'), null) ?? $detail;
        try {
            ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $id, $actorId, $treatment) {
                $this->lockTreatment($clinicId, (int)$id, $treatment, $treatment['patient_id']);
                $this->treatmentProcedureService->acceptForTreatment($clinicId, (int)$id, $actorId);
            });
            $this->activityLogger->logTreatmentActivity('accept', (int) $id, 'Treatment work accepted for scheduling');
            return $this->redirectAfterWorkflow($returnTo, readPostedReturnTo: false)
                ->with('success', lang('Treatment.accepted_for_scheduling'));
        } catch (\Throwable $e) {
            return redirect()->to(base_url($detail))->with('error', $e->getMessage());
        }
    }

    private function resolveReturnTo(int $patientId, ?int $examinationId, $returnToRaw, ?int $appointmentId): ?string
    {
        $returnTo = $this->sanitizeInternalReturnTo(is_string($returnToRaw) ? $returnToRaw : null,
            ['patient', 'patients', 'examination', 'appointment', 'treatment', 'treatments']);
        if (!$returnTo) {
            return null;
        }

        if (preg_match('#^(treatment|treatments)(\?|$)#', $returnTo)) {
            return $returnTo;
        }
        if (preg_match('#^patients(?:\?|$)#', $returnTo)
            || \App\Libraries\PatientHistoryReturn::isDestination($patientId, $returnTo)) {
            return has_permission('patients', 'view') ? $returnTo : null;
        }
        if ($examinationId && $returnTo === 'examination/' . $examinationId) {
            // An unsigned examination can move after the treatment was recorded.
            $exam = (new ExaminationModel())->where('clinic_id', (int) session()->get('active_clinic_id'))
                ->find($examinationId);
            return $exam && empty($exam['deleted_at']) && (int) $exam['patient_id'] === $patientId ? $returnTo : null;
        }
        if ($appointmentId && $returnTo === 'appointment/' . $appointmentId && has_permission('appointments', 'view')) {
            return $returnTo;
        }

        return null;
    }

    private function editDestination(int $id, int $patientId, array $treatment, mixed $target): ?string
    {
        return $target === 'treatment/' . $id ? $target
            : (\App\Services\DoctorWorkspace::returnTarget($target, 'treatments')
                ?? $this->resolveReturnTo($patientId, (int) ($treatment['examination_id'] ?? 0), $target, null));
    }

    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to edit treatments.');
        }

        $treatment = $this->treatmentModel->where('clinic_id', $clinicId)->where('deleted_at', null)->find($id);
        
        if (!$treatment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }

        if (\App\Services\ExaminationError::blocked($this->db, (int)$clinicId, (int)($treatment['examination_id'] ?? 0), false)) {
            return $this->clinicalCommandFailure('treatment/'.(int)$id);
        }
        if ($this->request->getGet('lookup') === 'stock') {
            return $this->stockOptions((int) $clinicId);
        }

        $retry = ClinicalFormRetry::takeEdit(session(), 'treatment/' . (int) $id . '/edit', $this->request->getGet('retry'), doctorRecord: $treatment);
        return $this->editForm((int) $clinicId, $treatment, $this->retryGuidance($retry));
    }

    private function editDraft(array $treatment, array $problem): array
    {
        $returnTo = $this->request->getPost('return_to');
        return ClinicalFormRetry::doctorRetry($treatment, $this->request->getPost(), [
            'record_patient_id' => (int) $treatment['patient_id'],
            'record_revision' => $this->reviewedRecordRevision(),
            'patient_id' => ClinicSchedulingSettings::positiveInt($this->request->getPost('patient_id')),
            'return_to' => is_string($returnTo) ? $returnTo : null,
            'draft' => $this->validationDraft(),
        ] + $problem);
    }

    /** Only consistently completed care may still use the existing materials and charge controls. */
    private function careMode(array $treatment, ?array $procedure): string
    {
        $status = $treatment['status'] ?? null;
        if ($procedure && ((int) ($procedure['patient_id'] ?? 0) !== (int) $treatment['patient_id']
            || (int) ($procedure['treatment_id'] ?? 0) !== (int) $treatment['id'])) {
            return 'review';
        }
        if ($status === 'completed' && (!$procedure || ($procedure['status'] ?? null) === 'completed')) {
            return 'supplement';
        }
        if (!in_array($status, ['active', 'on_hold'], true) || !empty($treatment['completion_date'])
            || ($procedure && !(new ClinicalProcedureLifecycleService($this->db))->allowedNext($procedure['status'] ?? ''))) {
            return 'review';
        }
        return 'edit';
    }

    /** A legacy row may have manual or voided charges outside the editable charge selection. */
    private function removable(array $treatment, ?array $procedure, ?array $usage, bool $lock): bool
    {
        if ($procedure || $usage !== [] || $this->careMode($treatment, $procedure) !== 'edit'
            || !empty($treatment['materials_used']) || (float) ($treatment['cost'] ?? 0) != 0
            || !empty($treatment['examination_id']) || !empty($treatment['appointment_id'])) {
            return false;
        }
        if ($this->hasTreatmentFiles((int) $treatment['clinic_id'], (int) $treatment['id'], $lock)) {
            return false;
        }
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('clinical_charge_lines'));
        return $this->db->query(
            "SELECT id FROM $table WHERE clinic_id=? AND treatment_id=? LIMIT 1" . ($lock ? ' FOR UPDATE NOWAIT' : ''),
            [(int) $treatment['clinic_id'], (int) $treatment['id']]
        )->getRowArray() === null;
    }

    private function hasTreatmentFiles(int $clinic, int $id, bool $lock): bool
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('file_attachments'));
        return $this->db->query("SELECT id FROM $table WHERE clinic_id=? AND entity_type='treatment' AND entity_id=? LIMIT 1"
            . ($lock ? ' FOR UPDATE NOWAIT' : ''), [$clinic, $id])->getRowArray() !== null;
    }

    /** Use the same charge and billing reads for both the controls and their revision. */
    private function editState(int $clinicId, array $treatment, bool $lock): array
    {
        $id = (int) $treatment['id'];
        $procedure = $lock ? $this->treatmentProcedureService->lockedForTreatment($clinicId, $id)
            : $this->treatmentProcedureService->getForTreatment($clinicId, $id);
        $usage = $this->treatmentModel->reviewedUsage($clinicId, $id, $lock);
        $charge = $lock ? $this->chargeLineService->lockedTreatmentChargeState($clinicId, $id)
            : $this->chargeLineService->treatmentChargeState($clinicId, $id);
        $billed = $this->appointmentContextService->billed($clinicId, 'treatment', $id, $lock);
        // An unchecked charge toggle explicitly voids an open line. Absence is a reviewed value too.
        $revision = RecordRevision::of('treatment-edit', $treatment, $procedure ?? [], $charge['charge_line'] ?? [],
            ['protected'=>$charge['charge_protected'], 'billed'=>$billed], ...($usage ?? [['historyUnavailable'=>true]]));
        $careMode = $this->careMode($treatment, $procedure);
        $teeth = trim((string)($procedure['tooth_numbers'] ?? ''));
        return ['procedureBefore'=>$procedure, 'canEditTooth'=>$teeth === '' || $teeth === (string)($treatment['tooth_number'] ?? ''),
            'record_revision'=>$revision, 'doctorLocked'=>$billed || $careMode !== 'edit', 'careMode'=>$careMode] + $charge;
    }

    private function editForm(int $clinicId, array $treatment, ?array $retry)
    {
        $id = (int) $treatment['id'];
        $patientId = (int) $treatment['patient_id'];
        $returnTo = $retry ? $retry['return_to'] : $this->request->getGet('return_to');
        $path = "treatment/$id/edit";
        if ($retry && $retry['record_patient_id'] !== $patientId) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }
        $state = $this->editState($clinicId, $treatment, false);
        $amending = $state['careMode'] === 'supplement' && ($this->request->getGet('amend') === '1'
            || !empty($retry['amending'])) && $this->db->tableExists('clinical_versions');
        $doctors = (new \App\Services\ProviderDirectoryService($this->db))->listForClinic($clinicId);
        $reviewRequired = $retry && !RecordRevision::matches($retry['record_revision'] ?? null, $state['record_revision']);
        $languageRetry = $retry['languageRetry'] ?? null;
        if ($reviewRequired) {
            // Keep only the comparison text. Do not replay materials, charges or a doctor selection.
            $conflict = ($retry['patient_id'] ?? null) === $patientId
                ? array_intersect_key($retry['draft'], array_flip(['description', 'treatment_notes', 'tooth_number'])) : [];
            if ($amending && $retry['patient_id'] === $patientId) {
                $type = $retry['draft']['treatment_type'] ?? '';
                if (isset(TreatmentCatalog::all()[$type])) $conflict['procedure'] = TreatmentCatalog::displayName($type);
                $doctor = $retry['draft']['treating_user_id'] ?? '';
                $conflict['doctor'] = array_column($doctors, 'name', 'user_id')[$doctor] ?? '';
            }
            $languageRetry ??= ClinicalFormRetry::issue(session(), $path, [
                'record_patient_id' => $patientId, 'patient_id' => $patientId, 'return_to' => $returnTo, 'draft' => $conflict, 'amending'=>$amending,
            ]);
            $retry = null;
        } elseif ($retry !== null) {
            $languageRetry ??= ClinicalFormRetry::issue(session(), $path, $retry);
            // Never render one patient's draft under a different patient's name.
            if ($retry['patient_id'] !== $patientId) {
                $patientId = null;
            }
        }
        $patient = $patientId ? $this->patientModel->where('clinic_id', $clinicId)->find($patientId) : null;
        if ($state['careMode'] === 'review' || ($state['careMode'] === 'supplement' && !$patient)) {
            $target = has_permission('treatments', 'view') ? "treatment/$id" : 'dashboard';
            if ($target !== 'dashboard' && $patient && !empty($conflict)) {
                $target .= '?retry=' . ClinicalFormRetry::issue(session(), $target, [
                    'record_patient_id' => $patientId, 'comparison' => $conflict,
                ]);
            }
            return redirect()->to(base_url($target))->with('error', lang('ClinicalReview.locked'));
        }
        $data = [
            'treatingDoctors' => $doctors,
            'amending' => $amending,
            'chargeEffect' => $amending && has_permission('finance','view')
                ? $this->chargeEffect($treatment, $state['charge_line'], $state['charge_protected']) : null,
            'reviewRequired' => $reviewRequired,
            'conflictDraft' => $patient ? ($conflict ?? []) : [],
            'title' => 'Edit Treatment',
            'treatment' => $treatment,
            'patients' => $patient ? [$patient] : [],
            'treatment_types' => $this->getTreatmentTypes($amending && !isset(TreatmentCatalog::all()[$treatment['treatment_type'] ?? ''])
                ? '' : ($treatment['treatment_type'] ?? null)),
            'validation' => $this->formErrors($retry),
            'treatmentDraft' => $retry['draft'] ?? null,
            'languageRetryPath' => $path,
            'languageRetry' => $languageRetry,
            'inventory_items' => $this->selectedStock($clinicId, $retry['draft']['usage_items'] ?? []),
            'clinic_providers' => $this->getClinicProviders($clinicId),
            ...$state,
            'return_to' => $this->editDestination($id, (int) $treatment['patient_id'], $treatment, $returnTo),
        ];
        return ClinicalFormRetry::render(session(), null, fn() => $this->view('treatment/edit', $data));
    }

    private function chargeEffect(array $treatment, ?array $line, bool $protected): array
    {
        if (!$line || (int)$line['patient_id'] !== (int)$treatment['patient_id']
            || ($protected && empty($line['finance_id']))) {
            return [lang('Treatment.'.($protected || $line ? 'charge_history_locked' : 'no_charge_captured'))];
        }
        $effect = [lang('Treatment.'.($line['finance_id'] ? 'already_billed' : 'not_billed_yet')),
            $line['procedure_name'], $line['tooth_numbers'] ?? '', $line['provider_name_snapshot'] ?? ''];
        if (!$line['finance_id']) {
            $effect[] = \App\Services\ProviderCurrencySummary::native($line['net_production_amount'], $line['currency']);
        } else {
            $team = (new \App\Services\PermissionService($this->db))->maySeeTeamEarnings((int)session('user_id'));
            $trail = (new MoneyTrailService($this->db, $team))->forChargeLines((int)$treatment['clinic_id'], [(int)$line['id']], patientId: (int)$treatment['patient_id']);
            $invoice = $trail['finance_rows'][0] ?? [];
            if ((int)($invoice['id'] ?? 0) === (int)$line['finance_id'] && ($invoice['transaction_type'] ?? '') === 'invoice'
                && (int)$invoice['patient_id'] === (int)$treatment['patient_id']) {
                $effect[] = lang('Finance.invoice').' · '.lang('Finance.balanceDue').' '.($trail['summary']['balance_due_display'] ?? '—');
                if ($team && ($trail['summary']['provider_paid'] ?? 0) > 0) $effect[] = lang('ClinicalReview.paidSharesPreserved');
            }
        }
        return array_filter($effect);
    }

    /** Called after checking the version of the locked treatment, procedure, charges and stock. */
    private function amendCompleted(array $locked, array $state, int $actor): void
    {
        $post = $this->request->getPost();
        $clinic = (int)$locked['clinic_id'];
        $id = (int)$locked['id'];
        if (!$this->db->tableExists('clinical_versions') || !is_string($post['treatment_notes'] ?? null)
            || (int)$locked['patient_id'] !== (int)$post['patient_id']
            || array_intersect_key($post, array_flip(['start_date','estimated_duration','procedure_intent','appointment_id','examination_id']))
            || preg_grep('/^(charge_|usage_)/', array_keys($post))) {
            throw new RecordChanged();
        }
        $changes = $this->appointmentContextService->correction($clinic, 'treatment', $id, $locked, $post, completedAmendment:true);
        $type = $post['treatment_type'] ?? null;
        if ($type !== null && $type !== TreatmentCatalog::KEEP_UNKNOWN && $type !== $locked['treatment_type']) {
            $changes['treatment_type'] = $type;
            $changes['treatment_name'] = TreatmentCatalog::nameFor($type);
        }
        if (isset($post['tooth_number']) && $post['tooth_number'] !== (string)$locked['tooth_number']) {
            if (!$state['canEditTooth']) throw new RecordChanged();
            $changes['tooth_number'] = $post['tooth_number'] === '' ? null : $post['tooth_number'];
        }
        if ($post['description'] !== $locked['treatment_description']) $changes['treatment_description'] = $post['description'];
        if ($post['treatment_notes'] !== (string)$locked['treatment_notes']) {
            $changes['treatment_notes'] = $post['treatment_notes'] === '' ? null : $post['treatment_notes'];
        }
        if (!$changes) return;
        if (!$this->treatmentModel->update($id, $changes)
            || !$this->activityLogger->logTreatmentActivity('update', $id, 'Completed treatment corrected')) {
            throw new RuntimeException(lang('ClinicalReview.updateFailed'));
        }
        if (isset($changes['treatment_name']) || array_key_exists('tooth_number', $changes)) {
            $this->treatmentProcedureService->syncTreatment($clinic, $changes + $locked, $actor, $changes);
        }
        (new \App\Services\ClinicalVersions($this->db))->retain('treatment', $locked, $actor, procedure:$state['procedureBefore']);
    }

    public function update($id, string $action = 'update')
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $treatment = $this->treatmentModel->where('clinic_id', $clinicId)->where('deleted_at', null)->find($id);
        
        if (!$treatment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }
        if (\App\Services\ExaminationError::blocked($this->db, (int)$clinicId, (int)($treatment['examination_id'] ?? 0), false)) {
            return $this->clinicalCommandFailure('treatment/'.(int)$id);
        }
        ClinicalFormRetry::checkPatient($treatment, $this->request->getPost());
        $revision = $this->reviewedRecordRevision();

        $amend = $action === 'amend';
        $supplementOnly = $amend || $this->request->getPost('supplement_only') === '1';
        $keepUnknown = (($treatment['treatment_type'] ?? null) === ''
                || ($amend && !isset(TreatmentCatalog::all()[$treatment['treatment_type'] ?? ''])))
            && $this->request->getPost('treatment_type') === TreatmentCatalog::KEEP_UNKNOWN;

        $rules = [
            'patient_id' => 'required|integer',
            'treatment_type' => $keepUnknown ? 'required|in_list['.TreatmentCatalog::KEEP_UNKNOWN.']' : TreatmentCatalog::validationRule(),
            'tooth_number' => 'permit_empty|string|max_length[10]',
            'description' => 'required|min_length[10]',
            'start_date' => 'required|valid_date',
            'estimated_duration' => 'required|integer|greater_than[0]',
        ];
        if ($supplementOnly) {
            $clinicalRules = $rules;
            $rules = ['patient_id' => 'required|integer'];
            if ($amend) {
                foreach (['treatment_type','tooth_number'] as $key) {
                    if ($this->request->getPost($key) !== null) $rules[$key] = $clinicalRules[$key];
                }
                $rules['description'] = 'required|string|min_length[10]|max_length[16000]';
                $rules['treatment_notes'] = 'permit_empty|string|max_length[16000]';
            }
        }
        if (!$amend) $rules = array_merge($rules, $this->chargeLineValidationRules());

        if (!$this->validate($rules)) {
            return $this->editForm((int) $clinicId, $treatment,
                $this->editDraft($treatment, ['amending'=>$amend, 'errors' => $this->validator->getErrors()]));
        }

        $treatmentData = $supplementOnly ? ['patient_id' => $this->request->getPost('patient_id')] : [
            'patient_id' => $this->request->getPost('patient_id'),
            'treatment_name' => $this->getTreatmentName($this->request->getPost('treatment_type')),
            'treatment_type' => $this->request->getPost('treatment_type'),
            'tooth_number' => $this->request->getPost('tooth_number') ?: null,
            'treatment_description' => $this->request->getPost('description'),
            'treatment_notes' => $this->request->getPost('treatment_notes') ?: null,
            'start_date' => $this->request->getPost('start_date'),
            'estimated_duration' => $this->request->getPost('estimated_duration'),
            // Don't set updated_at - it's auto-generated by the database
        ];

        foreach (['tooth_number', 'treatment_notes'] as $optional) {
            if ($this->request->getPost($optional) === null) unset($treatmentData[$optional]);
        }
        if ($keepUnknown) {
            // Existing historical bytes/name remain untouched; this is not a catalog write.
            unset($treatmentData['treatment_type'], $treatmentData['treatment_name']);
        }

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (int) session()->get('user_id');
        if ($currentUserId <= 0) {
            return redirect()->to('/clinic/select')->with('error', 'Authenticated user context is required.');
        }

        try {
            ClinicalWriteTransaction::run($this->db, function () use (&$usageResult, $clinicId, $treatmentData, $currentUserId, $id, $treatment, $revision, $supplementOnly, $amend) {
                $lockedTreatment = $this->lockTreatment((int) $clinicId, (int) $id, $treatment, $treatmentData['patient_id']);
                $state = $this->editState((int) $clinicId, $lockedTreatment, true);
                RecordRevision::check($revision, $state['record_revision']);
                if ($state['careMode'] !== ($supplementOnly ? 'supplement' : 'edit')) {
                    throw new RecordChanged();
                }
                if ($amend) {
                    $this->amendCompleted($lockedTreatment, $state, $currentUserId);
                    return;
                }
                if ($supplementOnly) {
                    if (ClinicSchedulingSettings::positiveInt($treatmentData['patient_id']) !== (int) $lockedTreatment['patient_id']
                        || array_intersect_key($this->request->getPost(), array_flip([
                            'treatment_type', 'description', 'treatment_notes', 'tooth_number',
                            'treating_user_id', 'start_date', 'estimated_duration',
                        ]))) {
                        throw new RecordChanged();
                    }
                } else {
                    if ((int) $lockedTreatment['patient_id'] !== (int) $treatmentData['patient_id']) {
                        if (!empty($lockedTreatment['examination_id']) || $this->hasTreatmentFiles((int) $clinicId, (int) $id, true)) {
                            throw new DomainException(lang('ClinicalReview.linked'));
                        }
                        $this->appointmentContextService->assertTreatmentPatientChange((int) $clinicId, (int) $id);
                    }
                    $treatmentData += $this->appointmentContextService->correction((int) $clinicId, 'treatment', (int) $id, $lockedTreatment, $this->request->getPost());
                    if (!$this->treatmentModel->update($id, $treatmentData)) {
                        throw new RuntimeException(lang('ClinicalReview.updateFailed'));
                    }
                    (new \App\Services\ClinicalVersions($this->db))->retain('treatment', $lockedTreatment, (int)$currentUserId);
                }

                $usageResult = $this->recordInventoryUsage($clinicId, $id);
                if ($usageResult && !$usageResult['success']) {
                    throw new RuntimeException('Materials were not recorded.');
                }

                $treatmentForCharge = $supplementOnly ? $lockedTreatment : array_merge($lockedTreatment, $treatmentData,
                    ['id' => (int) $id, 'clinic_id' => (int) $clinicId]);
                $chargeResult = $this->chargeLineService->syncTreatmentChargeLine(
                    (int) $clinicId,
                    $treatmentForCharge,
                    $this->request->getPost(),
                    $currentUserId, (int) $lockedTreatment['patient_id']
                );
                if (!$chargeResult['success']) {
                    throw new RuntimeException((string) $chargeResult['message']);
                }

                if (!$supplementOnly) {
                    $this->treatmentProcedureService->syncTreatment((int) $clinicId, $treatmentForCharge, $currentUserId);
                }
                $this->treatmentProcedureService->linkChargeLine(
                    (int) $clinicId,
                    (int) $id,
                    $chargeResult['line'] ?? null,
                    $currentUserId
                );
            }, true);
        } catch (RecordChanged|ClinicalRecordChanged) {
            if ($this->request->getPost('compare_conflict') === '1' && !$this->request->isAJAX()) {
                $path = 'treatment/' . (int) $id . '/edit';
                $draft = $this->editDraft($treatment, ['amending'=>$amend]);
                $draft['record_revision'] = null;
                $token = ClinicalFormRetry::issue(session(), $path, $draft);
                return redirect()->to(base_url($path . '?retry=' . $token));
            }
            $target = $this->editDestination((int) $id, (int) $treatment['patient_id'], $treatment, $this->request->getPost('return_to'));
            return $this->clinicalCommandFailure('treatment/' . (int) $id . '/edit' . ($target ? '?' . http_build_query(['return_to'=>$target]) : ''));
        } catch (Throwable $e) {
            log_message('error', 'TREATMENT_UPDATE_FAILED');
            $path = 'treatment/' . (int) $id . '/edit';
            $token = ClinicalFormRetry::issue(session(), $path, $this->editDraft($treatment, ['amending'=>$amend, 'errorKey' => $this->writeFailureKey($e, $usageResult ?? null)]));
            return redirect()->to(base_url($path . '?retry=' . $token));
        }

        if ($amend) {
            return redirect()->to(site_url('treatment/'.(int)$id))->with('success', lang('Treatment.updated'));
        }
        $this->activityLogger->logTreatmentActivity(
            'update',
            $id,
            $supplementOnly ? 'Treatment materials or charge reviewed'
                : 'Treatment updated - ' . ($keepUnknown ? 'historical unknown category preserved' : $treatmentData['treatment_type'])
        );

        $target = $this->request->getPost('return_to');
        $returnTo = $this->editDestination((int) $id, (int) $treatmentData['patient_id'], $treatment, $target);
        return $this->redirectAfterClinicalSave((int) $treatmentData['patient_id'], 'treatment', $returnTo)
            ->with('success', lang('Treatment.updated') . ($usageResult['warning'] ?? ''));
    }

    public function delete($id)
    {
        $clinicId = (int) session()->get('active_clinic_id');
        if (!$clinicId) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }
            return redirect()->to('/clinic/select');
        }

        $id = (int) $id;
        $treatment = $this->treatmentModel->where('clinic_id', $clinicId)->where('deleted_at', null)->find($id);
        if (!$treatment) {
            return $this->clinicalCommandFailure('treatments', 200, 'recordUnavailable');
        }
        $revision = $this->reviewedRecordRevision();
        try {
            $deleted = ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $id, $revision, $treatment) {
                $locked = $this->lockTreatment($clinicId, $id, $treatment, $treatment['patient_id']);
                $procedure = $this->treatmentProcedureService->lockedForTreatment($clinicId, $id);
                $usage = $this->verifyTreatmentReview($revision, $locked, $procedure);
                if ($usage === null) return null;
                if (!$this->removable($locked, $procedure, $usage, true)) return false;

                $patient = $this->patientModel->where('clinic_id', $clinicId)->find($locked['patient_id']);
                $name = trim(($patient['first_name'] ?? '').' '.($patient['last_name'] ?? ''));
                if (!$this->treatmentModel->where('clinic_id', $clinicId)->delete($id)
                    || !$this->activityLogger->logTreatmentActivity('delete', $id,
                        "Treatment deleted for {$name} - {$locked['treatment_type']}")) {
                    throw new RuntimeException('Treatment removal not recorded.');
                }
                return true;
            }, true);
        } catch (ClinicalRecordChanged) {
            return $this->clinicalCommandFailure('treatment/'.$id);
        } catch (\App\Services\PatientWriteUnconfirmed) {
            return $this->clinicalCommandFailure('treatments', 503, 'commandUnknown');
        } catch (Throwable $e) {
            log_message('error', 'Treatment deletion failed: {exception}', ['exception'=>get_class($e)]);
            return $this->clinicalCommandFailure('treatment/'.$id, 422, 'deleteFailed');
        }
        if (!$deleted) {
            return $this->clinicalCommandFailure('treatment/'.$id, 422, $deleted === null ? 'treatmentUsageUnknown' : 'recordNeedsReview');
        }

        $message = lang('Treatment.deleted');
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => true, 'message' => $message]);
        }
        $returnTo = $this->sanitizeInternalReturnTo(
            (string) ($this->request->getPost('return_to') ?: $this->request->getGet('return_to')),
            ['patient', 'patients', 'examination', 'treatment', 'treatments']
        );
        return redirect()->to(base_url($returnTo ?: 'treatments'))->with('success', $message);
    }

    /** Called while the same clinic, treatment and procedure locks as the usage writer are held. */
    private function verifyTreatmentReview(string $revision, array $locked, ?array $procedure): ?array
    {
        $usage = $this->treatmentModel->reviewedUsage((int) $locked['clinic_id'], (int) $locked['id'], true);
        ClinicalActionRevision::check($revision, 'treatment', $locked, $procedure, $usage);
        return $usage;
    }

    private function lockTreatment(int $clinicId, int $id, array $treatment, mixed $patient): array
    {
        ClinicalWriteTransaction::lockParents(
            $this->db, (int) $clinicId, $patient,
            $treatment['examination_id'], (int) $treatment['patient_id']
        );
        $lockedTreatment = ClinicalWriteTransaction::lockTreatmentForReview($this->db, $clinicId, $id);
        if (!$lockedTreatment || \App\Services\ExaminationError::blocked($this->db, $clinicId, (int)($lockedTreatment['examination_id'] ?? 0))
            || (int) $lockedTreatment['patient_id'] !== (int) $treatment['patient_id']
            || (int) ($lockedTreatment['examination_id'] ?? 0) !== (int) ($treatment['examination_id'] ?? 0)
            || (int) $lockedTreatment['treating_user_id'] !== (int) $treatment['treating_user_id']
            || $lockedTreatment['status'] !== $treatment['status']
            || $lockedTreatment['treatment_type'] !== $treatment['treatment_type']) {
            throw new ClinicalRecordChanged(lang('Studio.recordNeedsReview'));
        }
        return $lockedTreatment;
    }

    public function complete($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $treatment = $this->treatmentModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$treatment) {
            return $this->clinicalCommandFailure('treatments', 200, 'recordUnavailable');
        }

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (int) session()->get('user_id');
        if ($currentUserId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Authenticated user context is required.']);
        }

        $materialError = null;
        try {
            $revision = $this->reviewedRecordRevision();
            $warning = ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $id, $currentUserId, $treatment, $revision, &$materialError) {
                $locked = $this->lockTreatment((int) $clinicId, (int) $id, $treatment, $treatment['patient_id']);
                $completed = $locked['status'] === 'completed';
                if (!$completed && $locked['status'] !== 'active') {
                    throw new ClinicalRecordChanged();
                }
                $procedure = $this->treatmentProcedureService->completeForTreatment(
                    (int) $clinicId, (int) $id, $currentUserId, $completed,
                    function (?array $procedure) use ($revision, $locked): void {
                        $priorUsage = $this->verifyTreatmentReview($revision, $locked, $procedure);
                        if ($priorUsage && $this->request->getPost('remember_materials') === '1') {
                            throw new ClinicalRecordChanged();
                        }
                        if ($locked['status'] !== 'completed' && $this->careMode($locked, $procedure) !== 'edit') {
                            throw new ClinicalRecordChanged();
                        }
                    }
                );
                if ($procedure && ((int) $procedure['patient_id'] !== (int) $locked['patient_id']
                    || (int) $procedure['treatment_id'] !== (int) $id || $procedure['status'] !== 'completed')) {
                    throw new RuntimeException('Treatment procedure mismatch.');
                }
                if ($completed) {
                    if (empty($locked['completion_date']) || empty($locked['end_date'])
                        || substr($locked['completion_date'], 0, 10) !== $locked['end_date']) {
                        throw new RuntimeException('Inconsistent treatment completion dates.');
                    }
                    return;
                }
                $now = date('Y-m-d H:i:s');
                $updateData = [
                    'status' => 'completed',
                    'completion_date' => $this->treatmentModel->completionValue($now),
                    'end_date' => substr($now, 0, 10),
                    'updated_at' => $now,
                ];
                if (!$this->treatmentModel->update($id, $updateData)) {
                    throw new RuntimeException('Treatment update failed.');
                }
                $saved = $this->treatmentModel->where('clinic_id', $clinicId)->find($id);
                if (!$saved || $saved['status'] !== 'completed' || $saved['end_date'] !== $updateData['end_date']
                    || $saved['completion_date'] !== $updateData['completion_date']) {
                    throw new RuntimeException('Treatment completion readback failed.');
                }
                (new \App\Services\ClinicalVersions($this->db))->retain('treatment', $locked, $currentUserId, $saved);
                $usage = $this->recordInventoryUsage((int)$clinicId, (int)$id, $updateData['end_date']);
                if ($usage && !$usage['success']) {
                    $materialError = $this->materialFailure($usage);
                    throw new RuntimeException('Materials were not recorded.');
                }
                if ($usage && $this->request->getPost('remember_materials') === '1') {
                    \App\Services\TreatmentStock::remember($this->db, (int)$clinicId, $currentUserId,
                        $locked['treatment_type'], $usage['usage_data'], $this->request->getPost('materials_revision'));
                }
                $this->chargeLineService->completeTreatmentCharge($saved, $procedure);
                $patient = $this->patientModel->where('clinic_id', $clinicId)->find($locked['patient_id']);
                $patientName = $patient['first_name'] . ' ' . $patient['last_name'];
                if (!$this->activityLogger->logTreatmentActivity('complete', $id,
                    "Treatment completed for {$patientName} - {$locked['treatment_type']}")) {
                    throw new RuntimeException('Treatment activity failed.');
                }
                return $usage['warning'] ?? '';
            }, true);
        } catch (ClinicalRecordChanged) {
            return $this->clinicalCommandFailure('treatment/'.(int) $id);
        } catch (Throwable $e) {
            $uncertain = $e instanceof \App\Services\PatientWriteUnconfirmed;
            log_message('error', 'Treatment completion failed: {exception}', ['exception'=>get_class($e)]);
            return $this->response->setStatusCode($uncertain ? 503 : 422)->setJSON([
                'success'=>false, 'unconfirmed'=>$uncertain,
                'message'=>$uncertain ? lang('Treatment.completionUnconfirmed') : ($materialError ?? lang('Treatment.completionFailed')),
            ]);
        }

        if ($warning) session()->setFlashdata('treatment_stock_warning', [(int)$id=>$warning]);
        return $this->response->setJSON(['success' => true, 'message' => lang('Treatment.successfully_completed').$warning]);
    }

    public function getTreatmentStats()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $stats = $this->treatmentModel->getTreatmentStatsByClinic($clinicId);

        return $this->response->setJSON($stats);
    }

    use ClinicalPrint;

    public function print($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $treatment = $this->treatmentModel->getTreatmentWithPatientInfoByClinic($clinicId, $id);

        if (!$treatment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }

        if (\App\Services\ExaminationError::blocked($this->db, (int)$clinicId, (int)($treatment['examination_id'] ?? 0), false)) {
            return $this->response->noCache()->setStatusCode(409)->setBody(esc(lang('ClinicalReview.wrongVisitTreatment')));
        }
        $html = view('treatment/print', ['treatment' => $treatment, 'clinic' => settings()->getClinicInfo()]);
        return $this->recordPrint($html, sprintf('treatment_%06d.html', $id), (int) $clinicId,
            'treatment', (int) $id, 'treatment_print', "treatment/$id/print", $treatment);
    }

    private const WRITE_ERRORS = [
        'DoctorScheduleSettings.reviewExam', 'DoctorScheduleSettings.changedVisit',
        'DoctorScheduleSettings.invalidDoctor', 'DoctorScheduleSettings.changedDoctor',
        'DoctorScheduleSettings.billedDoctor', 'Treatment.historyUnknown', 'Treatment.patientLinked',
        'ClinicalReview.linked', 'ClinicalReview.enteredError', 'ClinicalReview.updateFailed',
        'Treatment.chargeInvoiced', 'Treatment.chargeLinked', 'Finance.guestProviderPlaceholder', 'Finance.checkoutInvalid',
    ];

    private function canViewMaterialCost(): bool
    {
        return has_permission('inventory', 'view') || has_permission('finance', 'view');
    }

    private function materialFailure(array $usage): string
    {
        return TreatmentStock::usageError($usage['message'] ?? '', $this->canViewMaterialCost());
    }

    // Resolve after token rotation. Never trust translated text from a pre-upgrade draft.
    private function retryGuidance(?array $retry): ?array
    {
        if (!isset($retry['errorKey']) && !isset($retry['error'])) return $retry;

        $key = $retry['errorKey'] ?? null;
        if ($key === 'DoctorScheduleSettings.changedDoctor' && isset($retry['errors']['treating_user_id'])) {
            unset($retry['error']);
            return $retry;
        }
        $allowed = [...self::WRITE_ERRORS, 'Studio.checkFields', 'DoctorScheduleSettings.clinicalFailure',
            ...TreatmentStock::usageErrorKeys($this->canViewMaterialCost())];
        $retry['error'] = lang(in_array($key, $allowed, true) ? $key : 'Treatment.checkMaterials');
        return $retry;
    }

    private function writeFailureKey(Throwable $error, ?array $usage): string
    {
        if ($error instanceof \App\Services\PatientWriteUnconfirmed) {
            return 'ClinicalReview.updateFailed';
        }
        if ($usage && !$usage['success']) {
            return TreatmentStock::usageErrorKey($usage['message'] ?? '', $this->canViewMaterialCost());
        }
        foreach (self::WRITE_ERRORS as $key) {
            if ($error->getMessage() === lang($key)) return $key;
        }
        return 'DoctorScheduleSettings.clinicalFailure';
    }

    private function recordInventoryUsage(int $clinicId, int $treatmentId, ?string $date = null): ?array
    {
        $enabled = $this->request->getPost('usage_enabled');
        if (!$enabled) {
            return null;
        }

        if (!TreatmentStock::canRecord($this->db)) {
            return ['success'=>false, 'message'=>lang('Treatment.checkMaterials')];
        }
        $usageDate = $date ?? $this->request->getPost('usage_date');
        $notes = $this->request->getPost('usage_notes');
        $items = $this->request->getPost('usage_items');
        $items = is_array($items) ? $items : [];

        if (!$usageDate) {
            return ['success' => false, 'message' => lang('Treatment.materialDateRequired')];
        }

        if (empty($items)) {
            return ['success' => false, 'message' => lang('Treatment.materialItemRequired')];
        }

        return (new InventoryUsageService($this->db))->record(
            $clinicId,
            [
                'treatment_id' => $treatmentId,
                'usage_date' => $usageDate,
                'notes' => $notes,
                'items' => $items,
            ],
            (int) (session()->get('user_id') ?? 0),
            [
                'movement_note' => 'Treatment-linked inventory usage',
                'show_balances' => has_permission('inventory', 'view'),
            ]
        );
    }

    // Immediate validation renders have no flashed input. Keep identity and locks server-owned.
    private function validationDraft(): array
    {
        $draft = array_filter($this->request->getPost([
            'treating_user_id', 'treatment_type', 'procedure_intent', 'tooth_number', 'start_date', 'estimated_duration',
            'description', 'treatment_notes', 'usage_enabled', 'usage_date', 'usage_notes',
            'charge_enabled', 'charge_procedure_name', 'charge_status', 'charge_quantity',
            'charge_currency', 'charge_unit_price', 'charge_discount_amount', 'charge_tax_amount',
            'charge_provider_type', 'charge_provider_user_id', 'charge_provider_name_snapshot', 'charge_notes',
        ]), 'is_scalar');
        foreach ((array) $this->request->getPost('usage_items') as $row) {
            if (is_array($row)) {
                $draft['usage_items'][] = array_filter(array_intersect_key($row, ['item_id'=>true, 'quantity'=>true]), 'is_scalar');
            }
        }
        return $draft;
    }

    private function chargeLineValidationRules(): array
    {
        if (!in_array($this->request->getPost('charge_enabled'), [1, '1', true, 'true', 'on', 'yes'], true)) {
            return [];
        }

        $rules = [
            'charge_procedure_name' => 'permit_empty|max_length[255]',
            'charge_quantity' => 'required|decimal|greater_than[0]',
            'charge_unit_price' => 'required|decimal|greater_than_equal_to[0]',
            'charge_discount_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'charge_tax_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'charge_currency' => 'required|in_list[ILS,USD,JOD,EUR,GBP]',
            'charge_status' => 'permit_empty|in_list[planned,accepted,completed]',
            'charge_provider_type' => 'permit_empty|in_list[none,user,guest]',
            'charge_provider_user_id' => 'permit_empty|integer',
            'charge_provider_name_snapshot' => 'permit_empty|max_length[150]',
            'charge_notes' => 'permit_empty|max_length[1000]',
        ];

        if ($this->request->getPost('charge_provider_type') === 'guest') {
            $rules['charge_provider_name_snapshot'] = 'required|max_length[150]';
        }

        return $rules;
    }

    private function getClinicProviders(int $clinicId): array
    {
        return (new ClinicUserModel())->getActiveUserDirectoryByClinic($clinicId);
    }

    private function getTreatmentTypes(?string $currentType = null)
    {
        $types = TreatmentCatalog::forSelection();
        if ($currentType === '') {
            $types = [TreatmentCatalog::KEEP_UNKNOWN => TreatmentCatalog::nameFor('')] + $types;
        }

        if ($currentType !== null && $currentType !== '' && !isset($types[$currentType])) {
            $allTypes = TreatmentCatalog::all();
            if (isset($allTypes[$currentType])) {
                $types[$currentType] = $allTypes[$currentType];
            }
        }

        return $types;
    }

    private function getTreatmentName($treatmentType)
    {
        return TreatmentCatalog::nameFor((string) $treatmentType);
    }
}
