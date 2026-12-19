<?php

namespace App\Controllers;

use App\Models\ExaminationModel;
use App\Models\PatientModel;
use App\Models\OdontogramModel;
use App\Models\TreatmentModel;
use App\Models\TreatmentContractModel;
use App\Services\ActivityLogger;
use App\Services\ClinicalAppointmentContextService;
use App\Services\ClinicalDocumentationQueueService;
use App\Services\ExaminationNoteGovernanceService;
use App\Services\MoneyTrailService;
use App\Services\OdontogramSnapshotService;
use App\Services\PlanGuard;
use App\Services\WhatsAppWorkflowService;
use DomainException;

class Examination extends BaseController
{
    protected $examinationModel;
    protected $patientModel;
    protected $odontogramModel;
    protected $treatmentModel;
    protected $contractModel;
    protected $activityLogger;
    protected $storageService;
    protected $db;
    protected WhatsAppWorkflowService $whatsAppWorkflowService;
    protected OdontogramSnapshotService $odontogramSnapshotService;
    protected ClinicalAppointmentContextService $appointmentContextService;
    protected ExaminationNoteGovernanceService $noteGovernanceService;

    public function __construct()
    {
        $this->examinationModel = new ExaminationModel();
        $this->patientModel = new PatientModel();
        $this->odontogramModel = new OdontogramModel();
        $this->treatmentModel = new TreatmentModel();
        $this->contractModel = new TreatmentContractModel();
        $this->activityLogger = new ActivityLogger();
        $this->storageService = new \App\Services\StorageService();
        $this->db = \Config\Database::connect();
        $this->whatsAppWorkflowService = new WhatsAppWorkflowService();
        $this->odontogramSnapshotService = new OdontogramSnapshotService();
        $this->appointmentContextService = new ClinicalAppointmentContextService($this->db);
        $this->noteGovernanceService = new ExaminationNoteGovernanceService($this->db);
    }

    public function index()
    {
        $clinicId = (int) session()->get('active_clinic_id');
        $documentationFilter = (string) $this->request->getGet('documentation');
        if (!in_array($documentationFilter, ['', 'ready_to_sign', 'overdue_draft', 'signed'], true)) {
            $documentationFilter = '';
        }
        $data = [
            'treatingDoctors' => has_permission('examinations', 'create')
                    ? (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId) : [],
                'title' => 'Examination Management',
            'loadSelect2' => true,
            'documentation_filter' => $documentationFilter,
            'documentation_queue' => $clinicId > 0
                ? (new ClinicalDocumentationQueueService($this->db))->summary($clinicId)
                : ['ready_to_sign_count' => 0, 'overdue_draft_count' => 0],
        ];

        return $this->view('examination/index', $data);
    }

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to create an examination.');
        }

        $patientId = $this->request->getGet('patient_id');
        $selectedPatient = null;
        
        if ($patientId) {
            $selectedPatient = $this->patientModel->where('clinic_id', $clinicId)->find($patientId);
            if (!$selectedPatient) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
            }
        }

        try {
            $appointmentContext = $selectedPatient
                ? $this->appointmentContextService->resolve((int) $clinicId, (int) $selectedPatient['id'], $this->request->getGet('appointment_id'))
                : null;
        } catch (DomainException $e) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException($e->getMessage());
        }

        $returnTo = $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'examination', 'examinations', 'dashboard']);
        if (!$returnTo && !empty($selectedPatient['id'])) {
            $returnTo = 'patient/' . (int) $selectedPatient['id'];
        }
        
        $data = [
            'title' => 'New Examination',
            'patients' => $selectedPatient ? [$selectedPatient] : [], // S4-02f: No bulk preload
            'selected_patient_id' => $patientId,
            'selected_patient' => $selectedPatient,
            'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId),
            'visit' => $appointmentContext ?? null,
            'selected_appointment_id' => $appointmentContext['id'] ?? null,
            'validation' => \Config\Services::validation(),
            'loadSelect2' => true,
            'return_to' => $returnTo
        ];

        return $this->view('examination/create', $data);
    }

    public function store()
    {
        return $this->saveNewExamination();
    }

    private function saveNewExamination(?int $copyFrom = null)
    {
        $clinicId = (int) session()->get('active_clinic_id');
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $rules = [
            'patient_id' => 'required|integer',
            'examination_date' => 'required|valid_date',
            'examination_type' => 'required|in_list[initial,periodic,emergency,follow_up]',
            'chief_complaint' => 'required|min_length[10]|max_length[500]',
            'appointment_id' => 'permit_empty|integer',
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        // Get examination date (database field is date, not datetime)
        $examinationDate = $this->request->getPost('examination_date');

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : null);

        try {
            $appointmentContext = $this->appointmentContextService->resolve(
                $clinicId,
                (int) $this->request->getPost('patient_id'),
                $this->request->getPost('appointment_id')
            );
        } catch (DomainException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        $boolField = static function ($value): int {
            return in_array($value, ['1', 1, true, 'true', 'on', 'yes'], true) ? 1 : 0;
        };
        $textField = static function ($value): ?string {
            $value = trim((string) $value);
            return $value === '' ? null : $value;
        };

        $healthMedicalChanges = $boolField($this->request->getPost('health_update_medical_changes'));
        $healthMedicationChanges = $boolField($this->request->getPost('health_update_medication_changes'));
        $healthAllergiesReactions = $boolField($this->request->getPost('health_update_allergies_reactions'));
        $healthPregnancy = $boolField($this->request->getPost('health_update_pregnancy'));
        $healthCurrentSymptoms = $boolField($this->request->getPost('health_update_current_symptoms'));
        $healthUpdateDetails = ($healthMedicalChanges || $healthMedicationChanges || $healthAllergiesReactions || $healthPregnancy || $healthCurrentSymptoms)
            ? $textField($this->request->getPost('health_update_details'))
            : null;

        $legacyMedicalHistoryLines = [];
        if ($healthMedicalChanges) {
            $legacyMedicalHistoryLines[] = 'Medical changes since last visit';
        }
        if ($healthMedicationChanges) {
            $legacyMedicalHistoryLines[] = 'Started or stopped medications';
        }
        if ($healthAllergiesReactions) {
            $legacyMedicalHistoryLines[] = 'New allergies or reactions';
        }
        if ($healthPregnancy) {
            $legacyMedicalHistoryLines[] = 'Pregnant / possibly pregnant';
        }
        if ($healthCurrentSymptoms) {
            $legacyMedicalHistoryLines[] = 'Current pain / swelling / bleeding';
        }
        if ($healthUpdateDetails) {
            $legacyMedicalHistoryLines[] = 'Details: ' . $healthUpdateDetails;
        }
        $legacyMedicalHistory = !empty($legacyMedicalHistoryLines) ? implode("\n", $legacyMedicalHistoryLines) : null;

        $examinationData = [
            'patient_id' => $this->request->getPost('patient_id'),
            'appointment_id' => $appointmentContext['id'] ?? null,
            'examination_date' => $examinationDate,
            'examination_type' => $this->request->getPost('examination_type'),
            'chief_complaint' => $this->request->getPost('chief_complaint'),
            'history_of_present_illness' => $this->request->getPost('history_of_present_illness'),
            'medical_history' => $legacyMedicalHistory,
            'health_update_medical_changes' => $healthMedicalChanges,
            'health_update_medication_changes' => $healthMedicationChanges,
            'health_update_allergies_reactions' => $healthAllergiesReactions,
            'health_update_pregnancy' => $healthPregnancy,
            'health_update_current_symptoms' => $healthCurrentSymptoms,
            'health_update_details' => $healthUpdateDetails,
            'dental_history' => $this->request->getPost('dental_history'),
            'clinical_findings' => $this->request->getPost('clinical_findings'),
            'diagnosis' => $this->request->getPost('diagnosis'),
            'prognosis' => $this->request->getPost('prognosis'),
            'recommendations' => $this->request->getPost('recommendations'),
            'examination_notes' => $this->request->getPost('examination_notes'),
            'status' => 'pending',
            'created_by' => $currentUserId
        ];

        log_message('info', 'Examination creation requested: event=EXAM_CREATE_SUBMITTED type={type}', [
            'type' => (string) ($examinationData['examination_type'] ?? ''),
        ]);

        try {
            $inserted = $this->appointmentContextService->insert(
                $this->examinationModel, (int) $clinicId, $examinationData, $appointmentContext, (array) $this->request->getPost(), $copyFrom,
                function ($examinationId) use ($examinationData) {
                    // Get patient name for the activity log
                    $patient = $this->patientModel->find($examinationData['patient_id']);
                    $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';

                    // Log the examination creation activity
                    return $this->activityLogger->logExaminationActivity(
                        'create',
                        $examinationId,
                        "New {$examinationData['examination_type']} examination created for {$patientName} - Chief Complaint: " . mb_substr($examinationData['chief_complaint'], 0, 50, 'UTF-8') . "..."
                    );
                }
            );
        } catch (\DomainException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
        if ($examinationId = $inserted) {
            if ($this->request->getPost('after_save') === 'odontogram') {
                return $this->redirectAfterWorkflow(
                    'odontogram/' . (int) $examinationData['patient_id'] . '?examination_id=' . $examinationId . '&return_to=examination/' . $examinationId,
                    ['patient', 'patients', 'examination', 'examinations'],
                    null,
                    false
                )
                    ->with('success', lang('Studio.noticeExamCreated'));
            }

            $returnTo = ($copyFrom ? \App\Services\DoctorWorkspace::returnTarget($this->request->getPost('return_to'), 'examinations') : null)
                ?? $this->resolveCreateReturnTo((int) $examinationData['patient_id'], $this->request->getPost('return_to'));
            if ($returnTo) {
                return $this->redirectAfterWorkflow($returnTo, ['patient', 'patients', 'examination', 'examinations', 'dashboard'])
                    ->with('success', lang('Studio.noticeExamCreated'));
            }

            log_message('info', 'Examination created successfully with ID: ' . $examinationId);
            return $this->redirectAfterWorkflow('examination/' . $examinationId, ['patient', 'patients', 'examination', 'examinations'])
                ->with('success', lang('Studio.noticeExamCreated'));
        } else {
            $rawErrors = $this->examinationModel->errors();
            $errors = is_array($rawErrors) ? $rawErrors : [];
            $errorFields = array_keys($errors);
            log_message('error', 'Examination creation failed: event=EXAM_CREATE_FAILED fields={fields}', [
                'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
            ]);
            $safeErrors = $this->filterSafeModelValidationErrors($errors);
            $flashError = $safeErrors !== []
                ? 'Failed to create examination: ' . implode(', ', $safeErrors)
                : lang('Examination.create_failed');
            return redirect()->back()->withInput()->with('error', $flashError);
        }
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $examination = $this->examinationModel->select('examinations.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('patients', 'patients.id = examinations.patient_id')
            ->join('users', 'users.id = examinations.created_by', 'left')
            ->where('examinations.clinic_id', $clinicId)
            ->where('patients.clinic_id', $clinicId)
            ->where('examinations.id', $id)
            ->first();
        
        if (!$examination) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Examination not found');
        }

        $nextAppointment = (new \App\Models\AppointmentModel())->getNextAppointmentForPatient($clinicId, $examination['patient_id']);

        $latestContract = $this->contractModel
            ->where('clinic_id', $clinicId)
            ->where('patient_id', $examination['patient_id'])
            ->where('examination_id', $examination['id'])
            ->orderBy('created_at', 'DESC')
            ->first();
        $planGuard = new PlanGuard();
        $signatureEnabled = $planGuard->isFeatureEnabled($clinicId, 'contracts.signature.enabled', false);
        $selectedTreatmentPatient = [
            'id' => (int) $examination['patient_id'],
            'patient_id' => $examination['patient_number'] ?? '',
            'first_name' => $examination['first_name'] ?? '',
            'last_name' => $examination['last_name'] ?? '',
            'gender' => $examination['gender'] ?? '',
        ];

        $moneyTrail = has_permission('finance', 'view')
            ? (new MoneyTrailService())->forExamination((int) $clinicId, (int) $examination['id'])
            : [];
        if (!$moneyTrail && has_permission('finance', 'create')) {
            $moneyTrail['charge_lines'] = (new \App\Services\ClinicalChargeLineService())->getInvoiceableForPatient((int) $clinicId, (int) $examination['patient_id']);
            $moneyTrail['charge_lines'] = array_filter($moneyTrail['charge_lines'], static fn(array $line): bool =>
                (int) ($line['examination_id'] ?? 0) === (int) $examination['id']);
        }
        $invoiceableChargeLines = array_values(array_filter(
            $moneyTrail['charge_lines'] ?? [],
            static fn(array $row): bool => \App\Models\ClinicalChargeLineModel::isOpen($row)
        ));

        $liquidityOptions = [
            'safe_cash' => 'Safe Cash',
            'bank' => 'Bank',
            'undeposited_checks' => 'Checks on Hand',
        ];
        foreach ($liquidityOptions as $key => $fallback) {
            $translated = lang('Finance.liquidityAccount.' . $key);
            $liquidityOptions[$key] = is_string($translated) && $translated !== 'Finance.liquidityAccount.' . $key
                ? $translated
                : $fallback;
        }

        try {
            $chart = $this->odontogramModel->getEffectiveOdontogramForExamination((int) $examination['patient_id'], (int) $id);
        } catch (\DomainException $error) {
            $chart = [];
            $chartInvalid = true;
        }
        $data = [
            'title' => 'Examination Details - ' . $examination['examination_id'],
            'examination' => $examination,
            'next_appointment' => $nextAppointment,
            'latest_contract' => $latestContract,
            'money_trail' => $moneyTrail,
            'examination_invoiceable_charge_lines' => $invoiceableChargeLines,
            'examination_finance_base_currency' => settings()->get('currency', 'ILS'),
            'examination_finance_currency_options' => ['ILS', 'USD', 'JOD', 'EUR', 'GBP'],
            'examination_finance_liquidity_options' => $liquidityOptions,
            'signature_enabled' => $signatureEnabled,
            'chart_invalid' => $chartInvalid ?? false,
            'odontogram' => $chart,
            'odontogram_stats' => $this->odontogramModel->buildStatsFromRows($chart),
            'treatments' => $this->treatmentModel->where('clinic_id', $clinicId)->getTreatmentsByExamination($id),
            'condition_types' => $this->odontogramModel->getConditionTypes(),
            'tooth_positions' => $this->odontogramModel->getToothPositions(),
            'loadSelect2' => true,
            'selected_treatment_patient' => $selectedTreatmentPatient,
            'selected_examination_id' => (int) $examination['id'],
            'selected_appointment_patient' => $selectedTreatmentPatient,
            'appointment_type_prefill' => 'follow_up',
            'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'examinations')
                ?? $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'examination', 'examinations', 'dashboard']),
            'clinical_note_state' => $this->noteGovernanceService->state((int) $clinicId, (int) $id),
        ];

        return $this->view('examination/show', $data);
    }

    private function resolveCreateReturnTo(int $patientId, $returnToRaw): ?string
    {
        $returnTo = $this->sanitizeInternalReturnTo((string) $returnToRaw, ['patient', 'patients', 'examination', 'examinations', 'dashboard']);
        if (!$returnTo) {
            return null;
        }

        if (preg_match('#^(dashboard|patients|examination|examinations)(\?|$)#', $returnTo)) {
            return $returnTo;
        }

        if (preg_match('#^patient/(\d+)$#', $returnTo, $matches)) {
            return ((int) $matches[1] === $patientId) ? $returnTo : null;
        }

        if (preg_match('#^patient/(\d+)\?tab=([a-zA-Z0-9_\-]+)$#', $returnTo, $matches)) {
            return ((int) $matches[1] === $patientId) ? $returnTo : null;
        }

        return null;
    }

    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to edit examinations.');
        }

        // S4-02f-FIX2: Use scoped query
        $examination = $this->examinationModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$examination) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Examination not found');
        }

        if ($this->noteGovernanceService->isSigned((int) $clinicId, (int) $id)) {
            return redirect()->to(base_url('examination/' . (int) $id))
                ->with('error', lang('Examination.signed_note_edit_blocked'));
        }

        $key = 'exam_retry_' . (int) $clinicId . '_' . (int) $id;
        $draft = session()->getTempdata($key);
        $retry = is_array($draft) && $this->request->getGet('retry') === $draft['ref']
            && $draft['user'] === (int) session('user_id')
            && $draft['patient'] === (int) $examination['patient_id'];
        if ($retry) {
            session()->removeTempdata($key);
        }

        $fields = $retry ? $draft['fields'] : [];
        $historyLocked = ExaminationNoteGovernanceService::hasHealthHistory($examination);
        $selectedId = (int) ($fields['patient_id'] ?? $examination['patient_id']);
        $patient = null;
        if ($selectedId !== (int) $examination['patient_id']) {
            // Revalidate the alternate picker selection before showing any draft with it.
            if ($selectedId > 0 && !$historyLocked && empty($examination['appointment_id']) && has_permission('patients', 'view')) {
                $patient = $this->patientModel->where('clinic_id', $clinicId)->where('status', 'active')->find($selectedId);
            }
            if (!$patient) {
                $fields = [];
            }
        }
        $patient ??= $this->patientModel->where('clinic_id', $clinicId)->find($examination['patient_id']);

        $data = [
            'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId),
            'doctorLocked' => $this->appointmentContextService->billed((int) $clinicId, 'examination', (int) $id),
            'title' => 'Edit Examination - ' . ($examination['examination_id'] ?? $examination['id']),
            'examination' => $examination,
            'editDraft' => $fields,
            'editErrors' => $retry ? $draft['errors'] : [],
            'historyPatientLocked' => $historyLocked,
            'patients' => $patient ? [$patient] : [], // Only emit current patient
            'selected_patient_id' => $patient['id'] ?? null,
            'selected_patient' => $patient,
            'validation' => \Config\Services::validation(),
            'loadSelect2' => true,
            'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'examinations')
                ?? $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'examination', 'examinations', 'dashboard'])
        ];

        return $this->view('examination/edit', $data);
    }

    // Older notes can contain independent text. Only regenerate the compatibility
    // summary when the structured health answers actually change.
    private static function medicalHistoryPatch(array $locked, array $submitted): array
    {
        $labels = [
            'health_update_medical_changes' => 'Medical changes since last visit',
            'health_update_medication_changes' => 'Started or stopped medications',
            'health_update_allergies_reactions' => 'New allergies or reactions',
            'health_update_pregnancy' => 'Pregnant / possibly pregnant',
            'health_update_current_symptoms' => 'Current pain / swelling / bleeding',
        ];
        $lines = $patch = [];
        foreach ($labels as $key => $label) {
            // A hidden question is absent. Only an explicit answer can change it.
            $was = !empty($locked[$key]);
            $on = isset($submitted[$key])
                ? in_array($submitted[$key], ['1', 1, true, 'true', 'on', 'yes'], true)
                : $was;
            if ($on) $lines[] = $label;
            if ($on !== $was) $patch[$key] = (int) $on;
        }

        $before = $locked['health_update_details'] ?? null;
        $details = $before;
        if ($lines && isset($submitted['health_update_details'])) {
            $details = trim((string) $submitted['health_update_details']);
            if ($details === '') $details = null;
        } elseif (!$lines && $patch) {
            $details = null;
        }
        $normalize = static fn($value) => str_replace(["\r\n", "\r"], "\n", trim((string) $value));
        if ($normalize($details) !== $normalize($before)) $patch['health_update_details'] = $details;
        if (!$patch) return [];
        if ($lines && $details !== null && $details !== '') $lines[] = 'Details: ' . $details;
        $patch['medical_history'] = $lines ? implode("\n", $lines) : null;
        return $patch;
    }

    public function update($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $examination = $this->examinationModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$examination) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Examination not found');
        }

        if ($this->noteGovernanceService->isSigned((int) $clinicId, (int) $id)) {
            return redirect()->to(base_url('examination/' . (int) $id))
                ->with('error', lang('Examination.signed_note_edit_blocked'));
        }

        $returnTo = \App\Services\DoctorWorkspace::returnTarget($this->request->getPost('return_to'), 'examinations')
            ?? $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'examination', 'examinations', 'dashboard']);
        $editUrl = base_url('examination/' . (int) $id . '/edit');
        $query = $returnTo ? ['return_to' => $returnTo] : [];
        $patientChanged = (int) $this->request->getPost('patient_id') !== (int) $examination['patient_id'];
        if ($patientChanged && (ExaminationNoteGovernanceService::hasHealthHistory($examination) || !empty($examination['appointment_id']))) {
            return redirect()->to($editUrl . ($query ? '?' . http_build_query($query) : ''))
                ->with('error', lang(!empty($examination['appointment_id']) ? 'DoctorScheduleSettings.linkedPatient' : 'Examination.history_patient_locked'));
        }

        $rules = [
            'patient_id' => 'required|integer',
            'examination_date' => 'required|valid_date',
            'examination_type' => 'required|in_list[initial,periodic,emergency,follow_up]',
            'chief_complaint' => 'required|min_length[10]|max_length[500]'
        ];

        // The session's previous URL and old input can belong to another open note.
        $retry = function (array $errors = []) use ($clinicId, $id, $examination, $editUrl, $query) {
            // Keep one short-lived retry per note. An unrelated tab must neither consume nor display it.
            $query['retry'] = bin2hex(random_bytes(12));
            $fields = array_intersect_key($this->request->getPost(), $examination);
            session()->setTempdata('exam_retry_' . (int) $clinicId . '_' . (int) $id, [
                'ref' => $query['retry'],
                'user' => (int) session('user_id'),
                'patient' => (int) $examination['patient_id'],
                'fields' => array_filter($fields, 'is_scalar'),
                'errors' => $errors,
            ], 180);
            return redirect()->to($editUrl . ($query ? '?' . http_build_query($query) : ''));
        };
        if (!$this->validate($rules)) {
            return $retry($this->validator->getErrors());
        }

        $examinationData = [
            'patient_id' => $this->request->getPost('patient_id'),
            'examination_date' => $this->request->getPost('examination_date'),
            'examination_type' => $this->request->getPost('examination_type'),
            'chief_complaint' => $this->request->getPost('chief_complaint'),
            'history_of_present_illness' => $this->request->getPost('history_of_present_illness'),
            'dental_history' => $this->request->getPost('dental_history'),
            'clinical_findings' => $this->request->getPost('clinical_findings'),
            'diagnosis' => $this->request->getPost('diagnosis'),
            'prognosis' => $this->request->getPost('prognosis'),
            'recommendations' => $this->request->getPost('recommendations'),
            'examination_notes' => $this->request->getPost('examination_notes'),
            'status' => $this->request->getPost('status')
        ];

        // Required writes commit together; signing uses the identical parent/row lock order.
        $actorUserId = session()->get('user_id') ? (int) session()->get('user_id') : null;
        try {
            $newlyCompleted = $this->noteGovernanceService->updateUnsignedWithLock(
                (int) $clinicId, (int) $id, (int) $examinationData['patient_id'],
                function (array $locked) use ($clinicId, $id, $examinationData, $actorUserId): bool {
                    $previousStatus = (string) $locked['status'];
                    $examinationData += self::medicalHistoryPatch($locked, $this->request->getPost());
                    $examinationData += $this->appointmentContextService->correction((int) $clinicId, 'examination', (int) $id, $locked, $this->request->getPost());
                    if (!$this->examinationModel->update($id, $examinationData)) {
                        throw new \RuntimeException('Examination narrative update failed.');
                    }
                    $patient = $this->patientModel->where('clinic_id', $clinicId)->find($examinationData['patient_id']);
                    if (!$patient) { throw new \RuntimeException('Examination patient unavailable.'); }
                    $patientName = $patient['first_name'] . ' ' . $patient['last_name'];
                    if (!$this->activityLogger->logExaminationActivity(
                        'update', $id,
                        "Examination updated for {$patientName} - {$examinationData['examination_type']} - Status: {$examinationData['status']}"
                    )) { throw new \RuntimeException('Examination activity write failed.'); }
                    $completed = $previousStatus !== 'completed' && (string) $examinationData['status'] === 'completed';
                    if ($completed) {
                        $this->odontogramSnapshotService->capturePatientBaselineSnapshot(
                            (int) $clinicId, (int) $examinationData['patient_id'], 'examination', (int) $id,
                            $actorUserId, 'Examination ' . ($locked['examination_id'] ?? $id), true
                        );
                    }
                    return $completed;
                }
            );
        } catch (\Throwable $e) {
            log_message('error', 'Examination update could not be confirmed: event=EXAM_UPDATE_UNCONFIRMED id={id} exception={exception}', [
                'id' => (int) $id, 'exception' => get_class($e),
            ]);
            return $retry()->with('error', lang('Examination.update_not_confirmed'));
        }
        // Best-effort follow-up is explicitly post-commit; failure cannot undo a saved note.
        if ($newlyCompleted) {
            try {
                $this->whatsAppWorkflowService->queueFollowUpForCompletedExamination((int) $clinicId, (int) $id, $actorUserId);
            } catch (\Throwable $e) {
                log_message('warning', 'WhatsApp follow-up enqueue failed: event=EXAM_WHATSAPP_FOLLOWUP_FAILED examination_id={examination_id} exception={exception}', [
                    'examination_id' => (int) $id, 'exception' => get_class($e),
                ]);
            }
        }

        session()->removeTempdata('exam_retry_' . (int) $clinicId . '_' . (int) $id);
        if ($this->request->getPost('after_save') === 'odontogram') {
            return $this->redirectAfterWorkflow(
                'odontogram/' . (int) $examinationData['patient_id'] . '?examination_id=' . $id . '&return_to=examination/' . $id,
                ['patient', 'patients', 'examination', 'examinations', 'dashboard'],
                null,
                false
            )
                ->with('success', lang('Studio.noticeExamUpdated'));
        }
        if ($returnTo) {
            return $this->redirectAfterWorkflow($returnTo, ['patient', 'patients', 'examination', 'examinations', 'dashboard'])
                ->with('success', lang('Studio.noticeExamUpdated'));
        }

        return $this->redirectAfterWorkflow('examination/' . $id, ['patient', 'patients', 'examination', 'examinations', 'dashboard'])
                ->with('success', lang('Studio.noticeExamUpdated'));
    }

    public function updateToothCondition()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $patientId = $this->request->getPost('patient_id');
        $examinationId = $this->request->getPost('examination_id');
        $toothNumber = $this->request->getPost('tooth_number');
        $conditionType = $this->request->getPost('condition_type');
        $conditionDescription = $this->request->getPost('condition_description');
        $treatmentNotes = $this->request->getPost('treatment_notes');

        if (!is_string($patientId) || (string) (int) $patientId !== $patientId || (int) $patientId <= 0
            || !is_string($examinationId) || (string) (int) $examinationId !== $examinationId || (int) $examinationId <= 0
            || !session('user_id') || !$this->patientModel->where('clinic_id', $clinicId)->find($patientId)
            || !$this->examinationModel->where(['clinic_id' => $clinicId, 'patient_id' => $patientId])->find($examinationId)) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'Invalid visit context']);
        }

        $conditionData = [
            'clinic_id' => $clinicId,
            'examination_id' => $examinationId,
            'condition_type' => $conditionType,
            'condition_description' => $conditionDescription,
            'treatment_notes' => $treatmentNotes,
            'created_by' => (int) session('user_id')
        ];
        if (!\App\Services\ChartEvidence::valid([['tooth_number' => $toothNumber] + $conditionData])) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false]);
        }

        if ($this->odontogramModel->updateToothCondition($patientId, $toothNumber, $conditionData)) {
            return $this->response->setJSON(['success' => true, 'message' => 'Tooth condition updated successfully']);
        } else {
            return $this->response->setJSON(['success' => false, 'message' => 'Failed to update tooth condition']);
        }
    }

    public function getExaminationData($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        // Scoped check
        $examination = $this->examinationModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$examination) {
            return $this->response->setJSON(['error' => 'Examination not found']);
        }

        return $this->response->setJSON($examination);
    }

    public function getExaminationsByDate()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $date = $this->request->getGet('date');
        
        if (empty($date)) {
            $date = date('Y-m-d');
        }

        // Scoped query
        $examinations = $this->examinationModel->getExaminationsByDateRange($clinicId, $date, $date);
        
        return $this->response->setJSON($examinations);
    }

    public function complete($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }
            return redirect()->to('/clinic/select');
        }

        $examination = $this->examinationModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$examination) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Examination not found']);
            }
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Examination not found');
        }

        if ($this->noteGovernanceService->isSigned((int) $clinicId, (int) $id)) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'message' => lang('Examination.signed_note_edit_blocked'),
                ]);
            }

            return redirect()->to(base_url('examination/' . (int) $id))
                ->with('error', lang('Examination.signed_note_edit_blocked'));
        }

        $updateData = [ 
            'status' => 'completed',
            'examination_notes' => $this->request->getPost('examination_notes')
        ];

        try {
            $actorUserId = session()->get('user_id') ? (int) session()->get('user_id') : null;
            $this->noteGovernanceService->updateUnsignedWithLock(
                (int) $clinicId, (int) $id, (int) $examination['patient_id'],
                function (array $locked) use ($clinicId, $id, $updateData, $actorUserId): bool {
                    if (!$this->examinationModel->update($id, $updateData)
                        || !$this->activityLogger->logExaminationActivity('complete', $id, 'Examination completed.')) {
                        throw new \RuntimeException('Required examination completion write failed.');
                    }
                    $completed = (string) $locked['status'] !== 'completed';
                    if ($completed) {
                        $this->odontogramSnapshotService->capturePatientBaselineSnapshot(
                            (int) $clinicId, (int) $locked['patient_id'], 'examination', (int) $id,
                            $actorUserId, 'Examination ' . ($locked['examination_id'] ?? $id), true
                        );
                    }
                    return $completed;
                }
            );
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => true, 'message' => 'Examination completed successfully']);
            }

            $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'examination', 'examinations', 'dashboard']);
            if ($returnTo) {
                return redirect()->to(base_url($returnTo))->with('success', lang('Studio.noticeExamCompleted'));
            }

            return redirect()->to(base_url('examination/' . $id))->with('success', lang('Studio.noticeExamCompleted'));
        } catch (\Throwable $e) {
            log_message('error', 'Examination completion could not be confirmed: event=EXAM_COMPLETE_UNCONFIRMED id={id} exception={exception}', [
                'id' => (int) $id, 'exception' => get_class($e),
            ]);
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false, 'message' => lang('Examination.update_not_confirmed'),
                ]);
            }
            return redirect()->back()->withInput()->with('error', lang('Examination.update_not_confirmed'));
        }
    }

    public function signClinicalNote($id)
    {
        $clinicId = (int) session()->get('active_clinic_id');
        $actor = $this->getCurrentUser();
        $actorId = $actor ? (int) $actor->id : 0;
        if ($clinicId <= 0 || $actorId <= 0) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Clinical note context not found.');
        }
        if ($this->request->getPost('attest') !== '1') {
            return redirect()->back()->with('error', lang('Examination.sign_attestation_required'));
        }

        try {
            $actorName = trim((string) ($actor->first_name ?? '') . ' ' . (string) ($actor->last_name ?? ''));
            $this->noteGovernanceService->sign($clinicId, (int) $id, $actorId, $actorName ?: ('User #' . $actorId));
            $this->activityLogger->logExaminationActivity('sign_note', (int) $id, 'Clinical note signed and locked.');
            return redirect()->to(base_url('examination/' . (int) $id))->with('success', lang('Examination.sign_success'));
        } catch (DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function addClinicalNoteAddendum($id)
    {
        $clinicId = (int) session()->get('active_clinic_id');
        $actor = $this->getCurrentUser();
        $actorId = $actor ? (int) $actor->id : 0;
        if ($clinicId <= 0 || $actorId <= 0) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Clinical note context not found.');
        }

        try {
            $actorName = trim((string) ($actor->first_name ?? '') . ' ' . (string) ($actor->last_name ?? ''));
            $this->noteGovernanceService->addAddendum(
                $clinicId,
                (int) $id,
                $actorId,
                $actorName ?: ('User #' . $actorId),
                (string) $this->request->getPost('reason'),
                (string) $this->request->getPost('body')
            );
            $this->activityLogger->logExaminationActivity('add_note_addendum', (int) $id, 'Addendum appended to signed clinical note.');
            return redirect()->to(base_url('examination/' . (int) $id))->with('success', lang('Examination.addendum_success'));
        } catch (DomainException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function getExaminationsData()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $request = $this->request;
            
            // DataTables parameters with defaults
            $draw = intval($request->getPost('draw') ?? 1);
            $start = intval($request->getPost('start') ?? 0);
            $length = max(1, min(200, (int) ($request->getPost('length') ?? 100)));
            $documentationFilter = (string) ($request->getPost('documentation_filter') ?? '');
            if (!in_array($documentationFilter, ['', 'ready_to_sign', 'overdue_draft', 'signed'], true)) {
                $documentationFilter = '';
            }
            
            // Handle search parameter
            $searchParam = $request->getPost('search');
            $searchValue = '';
            if (is_array($searchParam) && isset($searchParam['value'])) {
                $searchValue = trim($searchParam['value']);
            }
            
            // Handle order parameter
            $orderParam = $request->getPost('order');
            $orderColumn = 0;
            $orderDir = 'desc';
            if (is_array($orderParam) && isset($orderParam[0])) {
                $orderColumn = intval($orderParam[0]['column'] ?? 0);
                $orderDir = $orderParam[0]['dir'] ?? 'desc';
            }
            
            // Column mapping for ordering
            $columns = [
                'examinations.id',
                'patients.first_name',
                'examinations.examination_date',
                'examinations.examination_type',
                'examinations.status'
            ];
            
            $orderColumnName = $columns[$orderColumn] ?? 'examinations.id';
            
            // Get total records count (scoped)
            $totalRecords = $this->examinationModel->countExaminationsByClinic($clinicId);
            
            // If no examinations exist, return empty result
            if ($totalRecords == 0) {
                return $this->response->setJSON([
                    'draw' => $draw,
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => []
                ]);
            }
            
            // Get filtered count
            $filteredRecords = $this->examinationModel->countExaminationsByClinic($clinicId, $searchValue, $documentationFilter);
            
            // Get data (scoped)
            $examinations = $this->examinationModel->getExaminationsByClinic($clinicId, $length, $start, $searchValue, $orderColumnName, $orderDir, $documentationFilter);
            
            // Format data
            $data = [];
            foreach ($examinations as $examination) {
                $data[] = [
                    'examination_id' => $examination['examination_id'] ?? '',
                    'patient_name' => trim(($examination['first_name'] ?? '') . ' ' . ($examination['last_name'] ?? '')),
                    'patient_number' => $examination['patient_number'] ?? '',
                    'gender' => $examination['gender'] ?? 'other',
                    'examination_date' => $examination['examination_date'] ?? '',
                    'examination_date_formatted' => formatDate($examination['examination_date'] ?? ''),
                    'examination_time_formatted' => '',
                    'examination_type' => $examination['examination_type'] ?? '',
                    'status' => $examination['status'] ?? '',
                    'chief_complaint' => $examination['chief_complaint'] ?? '',
                    'id' => intval($examination['id'] ?? 0),
                    'patient_id' => intval($examination['patient_id'] ?? 0),
                    'documentation_state' => !empty($examination['note_signature_id'])
                        ? 'signed'
                        : (($examination['status'] ?? '') === 'completed'
                            ? 'ready_to_sign'
                            : ((in_array(($examination['status'] ?? ''), ['pending', 'in_progress'], true) && ($examination['examination_date'] ?? '') < date('Y-m-d')) ? 'overdue_draft' : 'draft')),
                ];
            }
            
            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'data' => $data
            ]);
            
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Examination list query failed: event=EXAM_LIST_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => lang('Examination.error_loading_data'),
            ]);
        }
    }

    public function getExaminationStats()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $stats = $this->examinationModel->getExaminationStatsByClinic($clinicId);
        return $this->response->setJSON($stats);
    }

    public function testDataTables()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        // Simple test to verify the endpoint works
        return $this->response->setJSON([
            'draw' => 1,
            'recordsTotal' => 0,
            'recordsFiltered' => 0,
            'data' => [],
            'message' => 'DataTables endpoint is working'
        ]);
    }

    public function debugDataTables()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $debugData = $this->examinationModel->getDebugDataByClinic($clinicId);
            
            return $this->response->setJSON([
                'success' => true,
                'debug' => $debugData
            ]);
            
        } catch (\Exception $e) {
            log_message('error', 'Examination debug list failed: event=EXAM_DEBUG_LIST_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'error' => lang('Examination.error_loading_data'),
            ]);
        }
    }

    public function createSampleData()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            // Check if we have patients first
            $patientCount = $this->patientModel->where('clinic_id', $clinicId)->countAllResults();
            if ($patientCount == 0) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'No patients found. Please create patients first.'
                ]);
            }
            
            // Get first few patients
            $patients = $this->patientModel->where('clinic_id', $clinicId)->limit(3)->findAll();
            
            // Create sample examinations
            $sampleExaminations = [];
            $currentUser = $this->getCurrentUser();
            $currentUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : null);

            foreach ($patients as $index => $patient) {
                $sampleExaminations[] = [
                    'patient_id' => $patient['id'],
                    'examination_id' => 'EXM' . date('Ymd') . str_pad($index + 1, 3, '0', STR_PAD_LEFT),
                    'examination_date' => date('Y-m-d H:i:s', strtotime('-' . $index . ' days')),
                    'examination_type' => ['initial', 'periodic', 'emergency'][$index % 3],
                    'chief_complaint' => 'Sample complaint ' . ($index + 1),
                    'status' => ['pending', 'completed', 'in_progress'][$index % 3],
                    'created_by' => $currentUserId,
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s')
                ];
            }
            
            $this->examinationModel->insertBatchByClinic($clinicId, $sampleExaminations);
            
            return $this->response->setJSON([
                'success' => true,
                'message' => 'Sample examination data created successfully',
                'count' => count($sampleExaminations)
            ]);
            
        } catch (\Exception $e) {
            log_message('error', 'Examination sample creation failed: event=EXAM_SAMPLE_DATA_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('Examination.error_loading_data'),
            ]);
        }
    }

    public function print($id)
    {
        $clinic = (int) session('active_clinic_id');
        $actor = (int) session('user_id');
        $id = (int) $id;
        $response = $this->response->noCache()->setContentType('text/html');
        if (!$clinic || !$actor || !$this->hasPermission('examinations', 'view')) {
            return $response->setStatusCode(403);
        }
        $exam = $this->examinationModel->select('examinations.*, patients.first_name, patients.last_name,
                patients.patient_id as patient_number, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('patients', 'patients.id = examinations.patient_id')
            ->join('users', 'users.id = examinations.created_by', 'left')
            ->where('examinations.clinic_id', $clinic)->where('examinations.id', $id)
            ->where('patients.clinic_id', $clinic)->where('patients.deleted_at', null)->where('examinations.deleted_at', null)->first();
        if (!$exam) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if (!$this->request->is('post')) {
            return $response->setBody(view('examination/confirm_print', ['printPath' => "examination/$id"]));
        }
        $key = $this->request->getPost('print_request');
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            return $response->setStatusCode(400);
        }
        try {
            $archive = new \App\Services\ExaminationPrintArchive($this->storageService);
            $html = $archive->deliver($key, $clinic, $actor, $exam, fn() => $this->renderReport($clinic, $exam));
        } catch (\Throwable $error) {
            log_message('warning', 'Examination print unavailable for record {id}', ['id' => $id]);
            return $response->setStatusCode(409)->setBody(esc(lang('Examination.print_unavailable')));
        }
        return $response->setBody(str_replace('</body>', '<script>window.print()</script></body>', $html));
    }

    private function renderReport(int $clinic, array $exam): string
    {
        [$note, $signature, $entries] = $this->noteGovernanceService->printableNote($clinic, $exam);
        $patient = (int) $exam['patient_id'];
        $id = (int) $exam['id'];
        $scope = ['clinic_id' => $clinic, 'patient_id' => $patient, 'examination_id' => $id];
        return view('examination/print', [
            'note' => $note, 'signature' => $signature, 'entries' => $entries,
            'patientName' => trim($exam['first_name'] . ' ' . $exam['last_name']),
            'patientNumber' => $exam['patient_number'],
            'contract' => $this->contractModel->where($scope)->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->first(),
            'chart' => $this->odontogramModel->where('clinic_id', $clinic)
                ->getEffectiveOdontogramForExamination($patient, $id),
            'treatments' => $this->treatmentModel->where($scope)->where('deleted_at', null)->orderBy('start_date')->findAll(),
            'clinic' => settings()->getClinicInfo(),
        ]);
    }

    public function duplicate($id)
    {
        $clinic = (int) session('active_clinic_id');
        if (!$clinic || !$this->hasPermission('examinations', 'view')) {
            return $this->response->setStatusCode(403);
        }
        $source = $this->examinationModel->where('clinic_id', $clinic)->find($id);
        if (!$source || !($patient = $this->patientModel->where('clinic_id', $clinic)->find($source['patient_id']))) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException();
        }
        if ($this->noteGovernanceService->isSigned($clinic, (int) $id)) {
            return $this->response->setStatusCode(409)->setBody(esc(lang('Studio.copySigned')));
        }

        $key = 'exam_copy_' . $clinic . '_' . (int) session('user_id') . '_' . (int) $id;
        if ($this->request->is('get')) {
            $token = session($key) ?? bin2hex(random_bytes(24));
            session()->set($key, $token);
            return $this->view('examination/create', [
                'title' => lang('Studio.copyExam'),
                'copyToken' => $token,
                'freshCopy' => old('copy_source') !== (string) $id,
                'copySource' => (int) $id,
                'copyDefaults' => array_intersect_key($source, array_flip([
                    'examination_type', 'chief_complaint', 'dental_history', 'clinical_findings',
                    'diagnosis', 'examination_notes', 'history_of_present_illness', 'prognosis', 'recommendations',
                ])),
                'selected_patient' => $patient,
                'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic($clinic),
                'copyBack' => 'examination/' . (int) $id,
                'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'examinations')
                    ?? $this->resolveCreateReturnTo((int) $patient['id'], $this->request->getGet('return_to')),
            ]);
        }
        if (!$this->isSameOriginPost() || !is_string(session($key))
            || session($key) !== $this->request->getPost('copy_token')
            || (string) $patient['id'] !== $this->request->getPost('patient_id')
            || ($this->request->getPost('appointment_id') ?? '') !== '') {
            return $this->response->setStatusCode(403);
        }
        session()->remove($key);
        return $this->saveNewExamination((int) $id);
    }

    public function delete($id)
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $examination = $this->examinationModel->where('clinic_id', $clinicId)->find($id);
            if (!$examination) {
                return $this->response->setJSON(['success' => false, 'message' => 'Examination not found']);
            }

            if ($this->noteGovernanceService->isSigned((int) $clinicId, (int) $id)) {
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'message' => lang('Examination.signed_note_delete_blocked'),
                ]);
            }

            $guard = new \App\Services\FinancialParentDeletionGuard($this->examinationModel->db);
            $guard->deleteExamination((int) $clinicId, (int) $id, function () use ($clinicId, $id) {
                $this->noteGovernanceService->assertUnsignedInTransaction((int) $clinicId, (int) $id);
                $deleted = $this->examinationModel->delete($id);
                if (!$deleted || $this->examinationModel->db->affectedRows() !== 1) {
                    $errors = $this->examinationModel->errors();
                    $msg = !empty($errors) ? ('Failed to delete examination: ' . implode(', ', $errors)) : 'Failed to delete examination';
                    throw new \RuntimeException($msg);
                }
                return true;
            });

            return $this->response->setJSON(['success' => true, 'message' => 'Examination deleted successfully']);
        } catch (\App\Services\FinancialParentDeletionException $e) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'Cannot delete examination with linked financial records',
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Examination delete failed: event=EXAM_DELETE_FAILED id={id} exception={exception}', [
                'id' => (int) $id,
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON(['success' => false, 'message' => lang('Studio.deleteFailed')]);
        }
    }

    public function calendar()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to view calendar.');
        }

        $data = [
            'title' => 'Examination Calendar'
        ];

        return $this->view('examination/calendar', $data);
    }

    public function getCalendarEvents()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $this->response->setContentType('application/json');
            
            $start = $this->request->getGet('start');
            $end = $this->request->getGet('end');

            if (empty($start) || empty($end)) {
                return $this->response->setJSON([
                    'error' => 'Start and end dates are required',
                    'events' => []
                ]);
            }

            log_message('debug', 'Examination calendar events request - Start: ' . $start . ', End: ' . $end);

            // Get examinations within the date range (scoped)
            $examinations = $this->examinationModel->getExaminationsByDateRange($clinicId, $start, $end);
            
            log_message('debug', 'Found ' . count($examinations) . ' examinations for calendar');
            
            $events = [];
            foreach ($examinations as $examination) {
                $patientName = $examination['patient_name'] ?? trim(($examination['first_name'] ?? '') . ' ' . ($examination['last_name'] ?? ''));
                if ($patientName === '') {
                    $patientName = 'Unknown Patient';
                }

                $events[] = [
                    'id' => $examination['id'],
                    'title' => $patientName . ' - Examination',
                    'start' => $examination['examination_date'],
                    'end' => $examination['examination_date'],
                    'allDay' => true,
                    'status' => $examination['status'] ?? 'scheduled',
                    'patient_id' => $examination['patient_id'],
                    'examination_type' => $examination['examination_type'] ?? 'General',
                    'duration' => 30
                ];
            }

            log_message('debug', 'Returning ' . count($events) . ' examination calendar events');
            
            return $this->response->setJSON($events);
            
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Examination calendar load failed: event=EXAM_CALENDAR_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'error' => lang('Studio.examCalendarFailed'),
                'events' => []
            ]);
        }
    }
}
