<?php

namespace App\Controllers;

use App\Models\TreatmentModel;
use App\Models\PatientModel;
use App\Models\InventoryModel;
use App\Models\InventoryUsageModel;
use App\Models\ClinicUserModel;
use App\Libraries\TreatmentCatalog;
use App\Services\ActivityLogger;
use App\Services\ClinicalWriteTransaction;
use App\Services\ClinicalChargeLineService;
use App\Services\ClinicalAppointmentContextService;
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
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return redirect()->to('/clinic/select');
            }

            // Get filter parameters from URL
            $search = $this->request->getGet('search') ?? '';
            $statusFilter = $this->request->getGet('status') ?? '';
            $typeFilter = $this->request->getGet('type') ?? '';
            
            // The DataTable owns filtered, paginated rows; do not hydrate an unused clinic history.
            $treatmentStats = $this->treatmentModel->getTreatmentStatsByClinic((int) $clinicId);

            $canCreate = has_permission('treatments', 'create');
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
                'loadSelect2' => true,
                'treatment_types' => $this->getTreatmentTypes(),
                'inventory_items' => $this->selectedStock((int) $clinicId, $canCreate ? old('usage_items', [], false) : []),
                'clinic_providers' => $canCreate ? $this->getClinicProviders((int) $clinicId) : [],
                'validation' => session()->getFlashdata('validation'),
                'accepted_treatment_queue' => (new AcceptedTreatmentQueueService($this->db))->summary((int) $clinicId, 8),
            ];

            return $this->view('treatment/index', $data);
        } catch (\Exception $e) {
            log_message('error', 'TREATMENT_INDEX_FAILED');
            
            $data = [
                'title' => 'Treatment Management',
                'treatments' => [],
                'total_treatments' => 0,
                'active_treatments' => 0,
                'completed_treatments' => 0,
                'error' => 'Unable to load treatment data. Please check the database connection.'
            ];

            return $this->view('treatment/index', $data);
        }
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
            
            // If no treatments exist, return empty result
            if ($totalRecords == 0) {
                return $this->response->setJSON([
                    'draw' => $draw,
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => []
                ]);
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
                    'treatment_name' => TreatmentCatalog::displayName($treatment['treatment_type'] ?? ''),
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
            ]);
            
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

    private function selectedStock(int $clinicId, $rows): array
    {
        return \App\Services\TreatmentStock::selected($clinicId, $rows, $this->inventoryModel);
    }

    private function stockOptions(int $clinicId)
    {
        $query = $this->request->getGet('q') ?? '';
        $page = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getGet('page') ?? 1);
        if (!is_string($query) || !$page || $page > intdiv(PHP_INT_MAX, 5)) {
            return $this->response->setStatusCode(400)->setJSON(['results' => []]);
        }

        $stock = \App\Services\TreatmentStock::available($clinicId, $this->inventoryModel);
        if (trim($query) !== '') {
            $stock->like('item_name', trim($query));
        }
        $items = $stock->orderBy('item_name', 'ASC')->orderBy('id', 'ASC')->findAll(6, ($page - 1) * 5);
        $results = [];
        foreach (array_slice($items, 0, 5) as $item) {
            $results[] = [
                'id' => $item['id'],
                'text' => $item['item_name'].' · '.$item['quantity'].' '.$item['unit'],
                'price' => $item['unit_price'],
            ];
        }
        return $this->response->setHeader('Cache-Control', 'private, no-store')->setJSON([
            'results' => $results,
            'pagination' => ['more' => count($items) > 5],
        ]);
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

        $examinationId = $this->request->getGet('examination_id');
        $examinationId = is_numeric($examinationId) ? (int)$examinationId : null;
        $exam = null;
        $selectedToothNumber = trim((string) $this->request->getGet('tooth_number'));
        if ($selectedToothNumber !== '' && !preg_match('/^[A-Za-z0-9-]{1,10}$/', $selectedToothNumber)) {
            $selectedToothNumber = '';
        }
        $selectedPatient = null;
        if ($examinationId) {
            $exam = (new \App\Models\ExaminationModel())->where('clinic_id', $clinicId)->find($examinationId);
            if ($exam) {
                $selectedPatient = $this->patientModel->where('clinic_id', $clinicId)->find($exam['patient_id']);
            } else {
                return redirect()->to('/treatment')->with('error', 'Examination not found.');
            }
        } else {
            $patientId = $this->request->getGet('patient_id');
            $patientId = is_numeric($patientId) ? (int)$patientId : null;
            if ($patientId) {
                $selectedPatient = $this->patientModel->where('clinic_id', $clinicId)->find($patientId);
                if (!$selectedPatient) {
                    throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
                }
            }
        }

        $appointmentIdRaw = $this->request->getGet('appointment_id');
        if (($appointmentIdRaw === null || $appointmentIdRaw === '') && !empty($exam['appointment_id'])) {
            $appointmentIdRaw = $exam['appointment_id'];
        }
        try {
            $appointmentContext = $selectedPatient
                ? $this->appointmentContextService->resolve((int) $clinicId, (int) $selectedPatient['id'], $appointmentIdRaw)
                : null;
        } catch (DomainException $e) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException($e->getMessage());
        }

        $returnTo = $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'examination', 'treatment', 'treatments']);
        if (!$returnTo) {
            if ($examinationId) {
                $returnTo = 'examination/' . $examinationId;
            } elseif (!empty($selectedPatient['id'])) {
                $returnTo = 'patient/' . (int) $selectedPatient['id'];
            }
        }

        $data = [
            'title' => 'Create New Treatment',
            'patients' => $selectedPatient ? [$selectedPatient] : [], // S4-02f: No bulk preload
            'treatment_types' => $this->getTreatmentTypes(),
            'validation' => null, // Initialize validation as null
            'loadSelect2' => true,
            'selected_examination_id' => $examinationId,
            'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId),
            'visit' => $appointmentContext ?? null,
            'selected_appointment_id' => $appointmentContext['id'] ?? null,
            'selected_tooth_number' => $selectedToothNumber,
            'inventory_items' => $this->selectedStock((int) $clinicId, old('usage_items', [], false)),
            'clinic_providers' => $this->getClinicProviders((int) $clinicId),
            'return_to' => $returnTo
        ];

        return $this->view('treatment/create', $data);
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

        if (!$this->validate($rules)) {
            if ($this->request->getPost('source_modal') === 'treatment_quick_create') {
                $modalReturnTo = $this->sanitizeInternalReturnTo(
                    $this->request->getPost('return_to'),
                    ['patient', 'patients', 'examination', 'treatment', 'treatments']
                ) ?: 'treatment';
                return redirect()->to(base_url($modalReturnTo))
                    ->withInput()
                    ->with('errors', $this->validator->getErrors())
                    ->with('error', lang('Studio.checkFields'));
            }

            $examId = $this->request->getPost('examination_id');
            $examId = is_numeric($examId) ? (int)$examId : null;
            $patientId = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getPost('patient_id'));
            if ($examId) {
                $exam = (new \App\Models\ExaminationModel())->where('clinic_id', $clinicId)->find($examId);
                if (!$exam || (int) $exam['patient_id'] !== $patientId) {
                    $patientId = null;
                }
            }
            $selectedPatient = $patientId
                ? $this->patientModel->where('clinic_id', $clinicId)->find($patientId)
                : null;
            $data = [
                'title' => 'Create New Treatment',
                'patients' => $selectedPatient ? [$selectedPatient] : [], 
                'treatment_types' => $this->getTreatmentTypes(),
                'validation' => $this->validator,
                'treatmentDraft' => $this->validationDraft(),
                'loadSelect2' => true,
                'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId),
                'visit' => ['provider_user_id' => $this->request->getPost('source_provider_user_id'), 'schedule_revision' => $this->request->getPost('source_schedule_revision')],
                'selected_examination_id' => $examId,
                'selected_appointment_id' => is_numeric($this->request->getPost('appointment_id')) ? (int) $this->request->getPost('appointment_id') : null,
                'inventory_items' => $this->selectedStock((int) $clinicId, $this->request->getPost('usage_items')),
                'clinic_providers' => $this->getClinicProviders((int) $clinicId),
                'return_to' => $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'examination', 'treatment', 'treatments'])
            ];
            return $this->view('treatment/create', $data);
        }

        $examinationId = $this->request->getPost('examination_id');
        $examinationId = is_numeric($examinationId) ? (int)$examinationId : null;
        if ($examinationId) {
            $exam = (new \App\Models\ExaminationModel())->where('clinic_id', $clinicId)->find($examinationId);
            if (!$exam || (int)$exam['patient_id'] !== (int)$this->request->getPost('patient_id')) {
                return redirect()->back()->withInput()->with('error', 'Invalid examination selection.');
            }
        }

        try {
            $appointmentContext = $this->appointmentContextService->resolve(
                (int) $clinicId,
                (int) $this->request->getPost('patient_id'),
                $this->request->getPost('appointment_id')
            );
        } catch (DomainException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        if ($examinationId && !empty($exam['appointment_id']) && (int) $exam['appointment_id'] !== (int) ($appointmentContext['id'] ?? 0)) {
            return redirect()->back()->withInput()->with('error', 'Appointment context does not match the selected examination.');
        }

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : null);
        if (!$currentUserId) {
            return redirect()->back()->withInput()->with('error', 'Authenticated user context is required.');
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
            $treatmentId = ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $treatmentData, $currentUserId, $appointmentContext) {
                ClinicalWriteTransaction::lockParents(
                    $this->db, (int) $clinicId, $treatmentData['patient_id'],
                    $treatmentData['examination_id']
                );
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
                    throw new RuntimeException((string) $usageResult['message']);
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

            $fallback = $this->request->getPost('source_modal') === 'treatment_quick_create'
                ? ($this->sanitizeInternalReturnTo(
                    $this->request->getPost('return_to'),
                    ['patient', 'patients', 'examination', 'treatment', 'treatments']
                ) ?: 'treatment')
                : 'treatment/create';

            return redirect()->to(base_url($fallback))
                ->withInput()
                ->with('error', $e->getMessage());
        }

        $patient = $this->patientModel->where('clinic_id', $clinicId)->find($treatmentData['patient_id']);
        $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';
        $this->activityLogger->logTreatmentActivity(
            'create',
            $treatmentId,
            "New {$treatmentData['treatment_type']} treatment created for {$patientName}"
        );

        $returnTo = $this->resolveCreateReturnTo(
            (int) $treatmentData['patient_id'],
            $examinationId,
            $this->request->getPost('return_to')
        );
        if ($returnTo) {
            return $this->redirectAfterWorkflow($returnTo, ['patient', 'patients', 'examination', 'treatment', 'treatments'])
                ->with('success', lang('Treatment.created'));
        }

        if ($examinationId) {
            return $this->redirectAfterWorkflow('examination/' . $examinationId, ['patient', 'patients', 'examination', 'treatment', 'treatments'])
                ->with('success', lang('Treatment.created'));
        }
        return $this->redirectAfterWorkflow('treatment', ['patient', 'patients', 'examination', 'treatment', 'treatments'])
            ->with('success', lang('Treatment.created'));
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

        $usageModel = new InventoryUsageModel();
        $usageRecords = $usageModel->where('clinic_id', $clinicId)
            ->where('treatment_id', $id)
            ->orderBy('usage_date', 'DESC')
            ->findAll();
        $totalUsageCost = 0.0;
        foreach ($usageRecords as $usage) {
            $totalUsageCost += (float) ($usage['total_cost'] ?? 0);
        }

        $canViewFinance = has_permission('finance', 'view');
        $data = [
            'title' => 'Treatment Details',
            'loadSelect2' => true,
            'treatment' => $treatment,
            'usage_records' => $usageRecords,
            'usage_total_cost' => $totalUsageCost,
            ...(($canViewFinance || has_permission('finance', 'create')) ? $this->chargeLineService->treatmentChargeState((int) $clinicId, (int) $id) : []),
            'procedure_lifecycle' => $this->treatmentProcedureService->getForTreatment((int) $clinicId, (int) $id),
            'money_trail' => $canViewFinance ? (new MoneyTrailService())->forTreatment((int) $clinicId, (int) $id) : [],
            'clinic_providers' => $this->getClinicProviders((int) $clinicId),
            'treatment_finance_base_currency' => settings()->get('currency', 'ILS'),
            'treatment_finance_currency_options' => ['ILS', 'USD', 'JOD', 'EUR', 'GBP'],
            'treatment_finance_liquidity_options' => [
                'safe_cash' => lang('Finance.liquidityAccount.safe_cash') !== 'Finance.liquidityAccount.safe_cash' ? lang('Finance.liquidityAccount.safe_cash') : 'Safe Cash',
                'bank' => lang('Finance.liquidityAccount.bank') !== 'Finance.liquidityAccount.bank' ? lang('Finance.liquidityAccount.bank') : 'Bank',
                'undeposited_checks' => lang('Finance.liquidityAccount.undeposited_checks') !== 'Finance.liquidityAccount.undeposited_checks' ? lang('Finance.liquidityAccount.undeposited_checks') : 'Checks on Hand',
            ],
            'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'treatments')
                ?? $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'examination', 'treatment', 'treatments']),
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

        try {
            $this->treatmentProcedureService->acceptForTreatment($clinicId, (int) $id, $actorId);
            $this->activityLogger->logTreatmentActivity('accept', (int) $id, 'Treatment work accepted for scheduling');
            return $this->redirectAfterWorkflow('treatment/' . (int) $id, ['patient', 'patients', 'examination', 'treatment', 'treatments'])
                ->with('success', lang('Treatment.accepted_for_scheduling'));
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    private function resolveCreateReturnTo(int $patientId, ?int $examinationId, $returnToRaw): ?string
    {
        $returnTo = $this->sanitizeInternalReturnTo((string) $returnToRaw, ['patient', 'patients', 'examination', 'treatment', 'treatments']);
        if (!$returnTo) {
            return null;
        }

        if (preg_match('#^(patients|treatment|treatments)(\\?|$)#', $returnTo)) {
            return $returnTo;
        }

        if (preg_match('#^patient/(\\d+)$#', $returnTo, $matches)) {
            return ((int) $matches[1] === $patientId) ? $returnTo : null;
        }

        if (preg_match('#^examination/(\\d+)$#', $returnTo, $matches)) {
            if (!$examinationId) {
                return null;
            }
            return ((int) $matches[1] === $examinationId) ? $returnTo : null;
        }

        return null;
    }

    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to edit treatments.');
        }

        $treatment = $this->treatmentModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$treatment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }

        if ($this->request->getGet('lookup') === 'stock') {
            return $this->stockOptions((int) $clinicId);
        }

        $patient = $this->patientModel->where('clinic_id', $clinicId)->find($treatment['patient_id']);

        $data = [
            'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId),
            'doctorLocked' => $this->appointmentContextService->billed((int) $clinicId, 'treatment', (int) $id),
            'title' => 'Edit Treatment',
            'treatment' => $treatment,
            'patients' => $patient ? [$patient] : [], // Only emit current patient
            'treatment_types' => $this->getTreatmentTypes($treatment['treatment_type'] ?? null),
            'validation' => null,
            'loadSelect2' => true,
            'inventory_items' => $this->selectedStock((int) $clinicId, old('usage_items', [], false)),
            'clinic_providers' => $this->getClinicProviders((int) $clinicId),
            ...$this->chargeLineService->treatmentChargeState((int) $clinicId, (int) $id),
            'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'treatments')
                ?? $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'examination', 'treatment', 'treatments'])
        ];

        return $this->view('treatment/edit', $data);
    }

    public function update($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $treatment = $this->treatmentModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$treatment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Treatment not found');
        }

        $keepUnknown = ($treatment['treatment_type'] ?? null) === ''
            && $this->request->getPost('treatment_type') === TreatmentCatalog::KEEP_UNKNOWN;

        $rules = [
            'patient_id' => 'required|integer',
            'treatment_type' => $keepUnknown ? 'required|in_list['.TreatmentCatalog::KEEP_UNKNOWN.']' : TreatmentCatalog::validationRule(),
            'tooth_number' => 'permit_empty|string|max_length[10]',
            'description' => 'required|min_length[10]',
            'start_date' => 'required|valid_date',
            'estimated_duration' => 'required|integer|greater_than[0]',
        ];
        $rules = array_merge($rules, $this->chargeLineValidationRules());

        if (!$this->validate($rules)) {
            // Never put a draft for a different patient back under the stored name.
            $patientId = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getPost('patient_id'));
            $patient = $patientId !== null && $patientId === (int) $treatment['patient_id']
                ? $this->patientModel->where('clinic_id', $clinicId)->find($patientId)
                : null;
            $data = [
                'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId),
                'doctorLocked' => $this->appointmentContextService->billed((int) $clinicId, 'treatment', (int) $id),
                'title' => 'Edit Treatment',
                'treatment' => $treatment,
                'patients' => $patient ? [$patient] : [],
                'treatment_types' => $this->getTreatmentTypes($treatment['treatment_type'] ?? null),
                'validation' => $this->validator,
                'treatmentDraft' => $this->validationDraft(),
                'inventory_items' => $this->selectedStock((int) $clinicId, $this->request->getPost('usage_items')),
                'clinic_providers' => $this->getClinicProviders((int) $clinicId),
                ...$this->chargeLineService->treatmentChargeState((int) $clinicId, (int) $id),
                'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getPost('return_to'), 'treatments')
                    ?? $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'examination', 'treatment', 'treatments'])
            ];
            return $this->view('treatment/edit', $data);
        }

        $treatmentData = [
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

        if ($keepUnknown) {
            // Existing historical bytes/name remain untouched; this is not a catalog write.
            unset($treatmentData['treatment_type'], $treatmentData['treatment_name']);
        }

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (int) session()->get('user_id');
        if ($currentUserId <= 0) {
            return redirect()->back()->withInput()->with('error', 'Authenticated user context is required.');
        }

        try {
            ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $treatmentData, $currentUserId, $id, $treatment) {
                $lockedTreatment = $this->lockTreatment((int) $clinicId, (int) $id, $treatment, $treatmentData['patient_id']);
                if ((int) $lockedTreatment['patient_id'] !== (int) $treatmentData['patient_id']) {
                    $this->appointmentContextService->assertTreatmentPatientChange((int) $clinicId, (int) $id);
                }
                $treatmentData += $this->appointmentContextService->correction((int) $clinicId, 'treatment', (int) $id, $lockedTreatment, $this->request->getPost());
                if (!$this->treatmentModel->update($id, $treatmentData)) {
                    throw new RuntimeException('Failed to update treatment. Please check your input and try again.');
                }

                $usageResult = $this->recordInventoryUsage($clinicId, $id);
                if ($usageResult && !$usageResult['success']) {
                    throw new RuntimeException((string) $usageResult['message']);
                }

                $treatmentForCharge = array_merge($treatment, $treatmentData, ['id' => (int) $id, 'clinic_id' => (int) $clinicId]);
                $chargeResult = $this->chargeLineService->syncTreatmentChargeLine(
                    (int) $clinicId,
                    $treatmentForCharge,
                    $this->request->getPost(),
                    $currentUserId, (int) $lockedTreatment['patient_id']
                );
                if (!$chargeResult['success']) {
                    throw new RuntimeException((string) $chargeResult['message']);
                }

                $this->treatmentProcedureService->syncTreatment(
                    (int) $clinicId,
                    $treatmentForCharge,
                    $currentUserId
                );
                $this->treatmentProcedureService->linkChargeLine(
                    (int) $clinicId,
                    (int) $id,
                    $chargeResult['line'] ?? null,
                    $currentUserId
                );
            }, true);
        } catch (Throwable $e) {
            log_message('error', 'TREATMENT_UPDATE_FAILED');
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        $patient = $this->patientModel->where('clinic_id', $clinicId)->find($treatmentData['patient_id']);
        $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';
        $this->activityLogger->logTreatmentActivity(
            'update',
            $id,
            "Treatment updated for {$patientName} - " . ($keepUnknown ? 'historical unknown category preserved' : $treatmentData['treatment_type'])
        );

        $returnTo = \App\Services\DoctorWorkspace::returnTarget($this->request->getPost('return_to'), 'treatments')
                ?? $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'examination', 'treatment', 'treatments']);
        if ($returnTo) {
            return $this->redirectAfterWorkflow($returnTo, ['patient', 'patients', 'examination', 'treatment', 'treatments'])
                ->with('success', lang('Treatment.updated'));
        }

        return $this->redirectAfterWorkflow('treatment', ['patient', 'patients', 'examination', 'treatment', 'treatments'])
            ->with('success', lang('Treatment.updated'));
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

        $treatment = $this->treatmentModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$treatment) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Treatment not found']);
            } else {
                return redirect()->back()->with('error', 'Treatment not found');
            }
        }

        if ($this->treatmentProcedureService->getForTreatment((int) $clinicId, (int) $id)) {
            $message = 'This treatment has a clinical procedure history and cannot be deleted. A reasoned cancellation workflow is required.';
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $message]);
            }
            return redirect()->back()->with('error', $message);
        }

        if ($this->treatmentModel->delete($id)) {
            // Get patient name for the activity log (scoped)
            $patient = $this->patientModel->where('clinic_id', $clinicId)->find($treatment['patient_id']);
            $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';
            
            // Log the treatment deletion activity
            $this->activityLogger->logTreatmentActivity(
                'delete',
                $id,
                "Treatment deleted for {$patientName} - {$treatment['treatment_type']}"
            );
            
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => true, 'message' => lang('Treatment.deleted')]);
            } else {
                $returnTo = $this->sanitizeInternalReturnTo(
                    (string) ($this->request->getPost('return_to') ?: $this->request->getGet('return_to')),
                    ['patient', 'patients', 'examination', 'treatment', 'treatments']
                );
                if ($returnTo) {
                    return redirect()->to(base_url($returnTo))->with('success', lang('Treatment.deleted'));
                }
                return redirect()->back()->with('success', lang('Treatment.deleted'));
            }
        } else {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Failed to delete treatment. Please try again.']);
            } else {
                return redirect()->back()->with('error', 'Failed to delete treatment. Please try again.');
            }
        }
    }

    private function lockTreatment(int $clinicId, int $id, array $treatment, mixed $patient): array
    {
        ClinicalWriteTransaction::lockParents(
            $this->db, (int) $clinicId, $patient,
            $treatment['examination_id'], (int) $treatment['patient_id']
        );
        $lockedQuery = $this->db->query(
            'SELECT id, patient_id, examination_id, treatment_type, treating_user_id, status, completion_date, end_date FROM ' . $this->db->escapeIdentifiers($this->db->prefixTable('treatments'))
            . ' WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE NOWAIT', [(int) $clinicId, (int) $id]
        );
        $lockedTreatment = $lockedQuery === false ? null : $lockedQuery->getRowArray();
        if (!$lockedTreatment || (int) $lockedTreatment['patient_id'] !== (int) $treatment['patient_id']
            || (int) ($lockedTreatment['examination_id'] ?? 0) !== (int) ($treatment['examination_id'] ?? 0)
            || (int) $lockedTreatment['treating_user_id'] !== (int) $treatment['treating_user_id']
            || $lockedTreatment['status'] !== $treatment['status']
            || $lockedTreatment['treatment_type'] !== $treatment['treatment_type']) {
            throw new RuntimeException('Treatment changed or is busy. Refresh and retry.');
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
            return $this->response->setJSON(['success' => false, 'message' => 'Treatment not found']);
        }

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (int) session()->get('user_id');
        if ($currentUserId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Authenticated user context is required.']);
        }

        try {
            ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $id, $currentUserId, $treatment) {
                $locked = $this->lockTreatment((int) $clinicId, (int) $id, $treatment, $treatment['patient_id']);
                $completed = $locked['status'] === 'completed';
                $procedure = $this->treatmentProcedureService->completeForTreatment((int) $clinicId, (int) $id, $currentUserId, $completed);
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
                    'completion_date' => $now,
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
                $patient = $this->patientModel->where('clinic_id', $clinicId)->find($locked['patient_id']);
                $patientName = $patient['first_name'] . ' ' . $patient['last_name'];
                if (!$this->activityLogger->logTreatmentActivity('complete', $id,
                    "Treatment completed for {$patientName} - {$locked['treatment_type']}")) {
                    throw new RuntimeException('Treatment activity failed.');
                }
            }, true);
        } catch (Throwable $e) {
            $uncertain = $e instanceof \App\Services\PatientWriteUnconfirmed;
            log_message('error', 'Treatment completion failed: {exception}', ['exception'=>get_class($e)]);
            return $this->response->setStatusCode($uncertain ? 503 : 422)->setJSON([
                'success'=>false, 'unconfirmed'=>$uncertain,
                'message'=>lang($uncertain ? 'Treatment.completionUnconfirmed' : 'Treatment.completionFailed'),
            ]);
        }

        return $this->response->setJSON(['success' => true, 'message' => 'Treatment marked as completed']);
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

        $html = view('treatment/print', ['treatment' => $treatment, 'clinic' => settings()->getClinicInfo()]);
        return $this->recordPrint($html, sprintf('treatment_%06d.html', $id), (int) $clinicId,
            'treatment', (int) $id, 'treatment_print', "treatment/$id/print", $treatment);
    }

    private function recordInventoryUsage(int $clinicId, int $treatmentId): ?array
    {
        $enabled = $this->request->getPost('usage_enabled');
        if (!$enabled) {
            return null;
        }

        $usageDate = $this->request->getPost('usage_date');
        $notes = $this->request->getPost('usage_notes');
        $items = $this->request->getPost('usage_items');
        $items = is_array($items) ? $items : [];

        if (!$usageDate) {
            return ['success' => false, 'message' => 'Usage date is required when recording inventory usage.'];
        }

        if (empty($items)) {
            return ['success' => false, 'message' => 'Please select at least one inventory item to record usage.'];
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
            ]
        );
    }

    // Immediate validation renders have no flashed input. Keep identity and locks server-owned.
    private function validationDraft(): array
    {
        $draft = array_filter($this->request->getPost([
            'treating_user_id', 'treatment_type', 'tooth_number', 'start_date', 'estimated_duration',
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
