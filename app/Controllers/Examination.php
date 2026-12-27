<?php

namespace App\Controllers;

use App\Libraries\ClinicalFormRetry;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Services\ClinicSchedulingSettings;
use App\Models\ExaminationModel;
use App\Models\PatientModel;
use App\Models\OdontogramModel;
use App\Models\TreatmentModel;
use App\Models\TreatmentContractModel;
use App\Services\ActivityLogger;
use App\Services\ClinicalAppointmentContextService;
use App\Services\ClinicalRecordChanged;
use App\Services\ClinicalDocumentationQueueService;
use App\Services\ExaminationNoteGovernanceService;
use App\Services\ExaminationError;
use App\Services\MoneyTrailService;
use App\Services\ParentRemovalReview;
use App\Services\OdontogramSnapshotService;
use App\Services\WhatsAppWorkflowService;
use CodeIgniter\Exceptions\PageNotFoundException;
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
        $canCreate = has_permission('examinations', 'create');
        $retry = $canCreate ? ClinicalFormRetry::take(session(), 'examinations', $this->request->getGet('retry')) : null;
        $patient = $retry && $retry['patient_id']
            ? $this->patientModel->where('clinic_id', $clinicId)->find($retry['patient_id']) : null;
        if ($retry && $retry['patient_id'] && !$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }
        $documentationFilter = (string) $this->request->getGet('documentation');
        if (!in_array($documentationFilter, ['', 'ready_to_sign', 'overdue_draft', 'signed'], true)) {
            $documentationFilter = '';
        }
        $data = [
            'treatingDoctors' => $canCreate ? $this->availableDoctors($clinicId) : [],
            'patients' => $patient ? [$patient] : [],
            'languageRetry' => $retry['languageRetry'] ?? null,
            'title' => 'Examination Management',
            'loadSelect2' => true,
            'documentation_filter' => $documentationFilter,
            'documentation_queue' => $clinicId > 0
                ? (new ClinicalDocumentationQueueService($this->db))->summary($clinicId)
                : ['ready_to_sign_count' => 0, 'overdue_draft_count' => 0],
        ];

        return ClinicalFormRetry::render(session(), $retry, fn() => $this->view('examination/index', $data));
    }

    private function availableDoctors(int $clinic): ?array
    {
        try {
            return (new \App\Services\ProviderDirectoryService($this->db))->listForClinic($clinic);
        } catch (\Exception $e) {
            log_message('error', 'EXAMINATION_DOCTOR_LIST_FAILED');
            return null;
        }
    }

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to create an examination.');
        }

        $retry = ClinicalFormRetry::take(session(), 'examination/create', $this->request->getGet('retry'));
        $context = $retry ?? $this->request->getGet();
        $patientId = $context['patient_id'] ?? null;
        $selectedPatient = null;

        if ($patientId) {
            $selectedPatient = $this->patientModel->where('clinic_id', $clinicId)->find($patientId);
            if (!$selectedPatient) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
            }
        }

        try {
            $appointmentContext = $this->appointmentContextService->resolve(
                (int) $clinicId, (int) ($selectedPatient['id'] ?? 0), $context['appointment_id'] ?? null
            );
            if ($retry && $appointmentContext && (
                (string) ($retry['source_provider_user_id'] ?? '') !== (string) (int) ($appointmentContext['provider_user_id'] ?? 0)
                || (string) ($retry['source_schedule_revision'] ?? '') !== (string) ($appointmentContext['schedule_revision'] ?? '')
            )) {
                unset($retry['draft']['treating_user_id']);
                $retry['errors']['treating_user_id'] = lang('DoctorScheduleSettings.changedVisit');
            }
        } catch (DomainException $e) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException($e->getMessage());
        }

        $returnTo = $this->resolveReturnTo(
            (int) $patientId, $context['return_to'] ?? null, (int) ($appointmentContext['id'] ?? 0)
        );
        if (!$returnTo && !empty($selectedPatient['id'])) {
            $returnTo = 'patient/' . (int) $selectedPatient['id'];
        }
        
        // Link to the existing verified note. Never copy prior content into a new assessment.
        $priorExamId = null;
        if ($appointmentContext && has_permission('examinations', 'view')) {
            if (!$retry) {
                $id = (int) $appointmentContext['id'];
                $existing = $this->examinationModel->getAssociatedByAppointmentIdsForClinic((int) $clinicId, [$id]);
                $action = (new \App\Services\ClinicalEncounterActionResolver())->resolve(
                    (int) $clinicId, $appointmentContext, $existing[$id] ?? null, true, false, (string) $returnTo, has_permission('patients', 'view')
                );
                if (in_array($action['type'], ['view', 'workspace'], true)) {
                    return redirect()->to($action['url']);
                }
            }
            $priorExam = $this->examinationModel->select('id')->where('deleted_at', null)
                ->where('NOT ' . ExaminationError::predicate($this->db, 'examinations.clinic_id', 'examinations.id'), null, false)
                ->where('clinic_id', $clinicId)->where('patient_id', $selectedPatient['id'])
                ->where('status', 'completed')->where('examination_date <=', $appointmentContext['appointment_date'])
                ->groupStart()->where('appointment_id', null)->orWhere('appointment_id !=', $appointmentContext['id'])->groupEnd()
                ->orderBy('examination_date', 'DESC')->orderBy('id', 'DESC')->first();
            $priorExamId = $priorExam['id'] ?? null;
        }

        $data = [
            'title' => 'New Examination',
            'prior_exam_id' => $priorExamId,
            'patients' => $selectedPatient ? [$selectedPatient] : [], // S4-02f: No bulk preload
            'selected_patient_id' => $patientId,
            'selected_patient' => $selectedPatient,
            'treatingDoctors' => $this->availableDoctors((int) $clinicId),
            'languageRetry' => $retry['languageRetry'] ?? null,
            'visit' => $appointmentContext ?? null,
            'selected_appointment_id' => $appointmentContext['id'] ?? null,
            'validation' => \Config\Services::validation(),
            'loadSelect2' => true,
            'return_to' => $returnTo
        ];

        return ClinicalFormRetry::render(session(), $retry, fn() => $this->view('examination/create', $data));
    }

    public function store()
    {
        return $this->saveNewExamination();
    }

    private function retryNewExamination(?int $copyFrom, array $errors = [], ?string $error = null)
    {
        $post = $this->request->getPost();
        $draft = array_filter(array_intersect_key($post, array_flip([
            'examination_date', 'examination_type', 'chief_complaint', 'history_of_present_illness',
            'dental_history', 'clinical_findings', 'diagnosis', 'prognosis', 'recommendations', 'examination_notes',
            'treating_user_id', 'health_update_medical_changes', 'health_update_medication_changes',
            'health_update_allergies_reactions', 'health_update_pregnancy', 'health_update_current_symptoms',
            'health_update_details',
        ])), 'is_scalar');
        $patient = ClinicSchedulingSettings::positiveInt($post['patient_id'] ?? null);
        $appointment = $post['appointment_id'] ?? '';
        $path = $copyFrom ? "examination/$copyFrom/duplicate" : 'examination/create';
        if (!$copyFrom && $appointment === '' && ($post['source_modal'] ?? '') === 'examination_quick_create') {
            $draft['source_modal'] = 'examination_quick_create';
            $path = 'examinations';
        }
        $token = ClinicalFormRetry::issue(session(), $path, [
            'patient_id'=>$patient, 'appointment_id'=>$appointment,
            'source_provider_user_id'=>$post['source_provider_user_id'] ?? null,
            'source_schedule_revision'=>$post['source_schedule_revision'] ?? null,
            'return_to'=>is_string($post['return_to'] ?? null) ? $post['return_to'] : null,
            'draft'=>$draft, 'errors'=>$errors, 'error'=>$error,
        ]);
        return redirect()->to(base_url($path . '?retry=' . $token));
    }

    private const NOTE_RULES = [
        'patient_id' => 'required|integer',
        'examination_date' => 'required|valid_date',
        'examination_type' => 'required|in_list[initial,periodic,emergency,follow_up]',
        'chief_complaint' => 'required|min_length[10]|max_length[500]',
    ];

    private const NOTE_ERRORS = [
        'patient_id' => ['required'=>'Examination.choose_patient', 'integer'=>'Examination.choose_patient'],
        'examination_date' => ['required'=>'Examination.enter_date', 'valid_date'=>'Examination.enter_date'],
        'examination_type' => ['required'=>'Examination.choose_type', 'in_list'=>'Examination.choose_type'],
        'chief_complaint' => ['required'=>'Examination.describe_complaint', 'min_length'=>'Examination.describe_complaint',
            'max_length'=>'Examination.describe_complaint'],
        'appointment_id' => ['integer'=>'Examination.choose_visit'],
    ];

    private function saveNewExamination(?int $copyFrom = null)
    {
        $clinicId = (int) session()->get('active_clinic_id');
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $rules = self::NOTE_RULES + ['appointment_id' => 'permit_empty|integer'];

        if (!$this->validate($rules, self::NOTE_ERRORS)) {
            return $this->retryNewExamination($copyFrom, $this->validator->getErrors());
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
            return $this->retryNewExamination($copyFrom, [], $e->getMessage());
        }

        $health = self::medicalHistoryPatch([], $this->request->getPost());
        $examinationData = $health + [
            'patient_id' => $this->request->getPost('patient_id'),
            'appointment_id' => $appointmentContext['id'] ?? null,
            'examination_date' => $examinationDate,
            'examination_type' => $this->request->getPost('examination_type'),
            'chief_complaint' => $this->request->getPost('chief_complaint'),
            'history_of_present_illness' => $this->request->getPost('history_of_present_illness'),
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
            return $this->retryNewExamination($copyFrom, [], $e->getMessage());
        }
        if ($examinationId = $inserted) {
            if ($this->request->getPost('after_save') === 'treatment' && !empty($examinationData['appointment_id'])
                && has_permission('treatments', 'create')) {
                return $this->redirectAfterWorkflow('treatment/create?' . http_build_query([
                    'patient_id'=>$examinationData['patient_id'], 'appointment_id'=>$examinationData['appointment_id'],
                    'examination_id'=>$examinationId,
                ]), [], null, false)->with('success', lang('Studio.noticeExamCreated'));
            }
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
                ?? $this->resolveReturnTo((int) $examinationData['patient_id'], $this->request->getPost('return_to'), (int) $examinationData['appointment_id']);
            return $this->redirectAfterClinicalSave((int) $examinationData['patient_id'], 'examination/' . $examinationId, $returnTo)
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
            return $this->retryNewExamination($copyFrom, [], $flashError);
        }
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $examination = $this->examinationModel->visibleForClinic($clinicId)
            ->select('examinations.*, patients.first_name, patients.last_name, patients.gender, patients.patient_id as patient_number, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('users', 'users.id = examinations.created_by', 'left')
            ->where('examinations.id', $id)
            ->first();
        
        if (!$examination) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Examination not found');
        }

        // Details and Print must use the same verified note, including older signatures.
        try {
            [$note, $signature, $addenda] = $this->noteGovernanceService->printableNote((int) $clinicId, $examination);
        } catch (\DomainException|\JsonException $error) {
            return $this->response->noCache()->setStatusCode(409)->setContentType('text/plain')
                ->setBody(lang('Examination.evidence_unavailable'));
        }
        if ($signature) {
            $examination = $note + ['treating_name_snapshot' => null] + $examination;
        }
        $enteredInError = ExaminationError::marked($addenda);
        $path = 'examination/' . (int) $id;
        $retry = null;
        $token = $this->request->getGet('retry');
        if ($token !== null && has_permission('examinations', 'edit')) {
            try {
                $retry = ClinicalFormRetry::take(session(), $path, $token,
                    review: static function (array $data) use ($signature, $note): array {
                        // Recheck signed evidence before rotating the language link.
                        if (isset($data['draft']) && (!$signature || (int) $signature['id'] !== $data['signature']
                            || (int) $note['patient_id'] !== $data['patient'] || (int) session('user_id') !== $data['user'])) {
                            throw new PageNotFoundException();
                        }
                        return $data;
                    });
            } catch (PageNotFoundException) {
                // An expired or unrelated link must not hide the verified record.
                $retry = ['messageKey' => 'Examination.note_retry_unavailable'];
            }
        }
        // Use the current verified state even when another tab finished signing.
        if (isset($retry['signError'])) {
            $retry['messageKey'] = $signature ? 'Examination.sign_already_signed'
                : ($note['status'] === 'completed' ? $retry['signError'] : 'Examination.complete_before_signing');
        }
        $nextAppointment = (new \App\Models\AppointmentModel())->getNextAppointmentForPatient($clinicId, $examination['patient_id']);

        $latestContract = $this->contractModel
            ->where('clinic_id', $clinicId)
            ->where('patient_id', $examination['patient_id'])
            ->where('examination_id', $examination['id'])
            ->orderBy('created_at', 'DESC')
            ->first();
        $errorReview = $signature && !$enteredInError && has_permission('examinations', 'edit')
            ? ExaminationError::review($this->db, (int)$clinicId, (int)$id, ($addenda ? end($addenda) : $signature)['content_hash'])
            : null;
        $moneyTrail = has_permission('finance', 'view')
            ? (new MoneyTrailService(includePayouts: (new \App\Services\PermissionService())->maySeeTeamEarnings((int)session('user_id'))))->forExamination((int) $clinicId, (int) $examination['id'], $errorReview)
            : [];
        if (!$moneyTrail && has_permission('finance', 'create')) {
            $moneyTrail['charge_lines'] = (new \App\Services\ClinicalChargeLineService())->getInvoiceableForPatient((int) $clinicId, (int) $examination['patient_id']);
            $moneyTrail['charge_lines'] = array_filter($moneyTrail['charge_lines'], static fn(array $line): bool =>
                (int) ($line['examination_id'] ?? 0) === (int) $examination['id']);
        }
        $invoiceableChargeLines = array_values(array_filter(
            $moneyTrail['charge_lines'] ?? [],
            static fn(array $row): bool => \App\Models\ClinicalChargeLineModel::isInvoiceable($row)
        ));

        try {
            $chart = $this->odontogramModel->getEffectiveOdontogramForExamination((int) $examination['patient_id'], (int) $id);
        } catch (\DomainException $error) {
            $chart = [];
            $chartInvalid = true;
        }
        $data = [
            'versions' => (new \App\Services\ClinicalVersions($this->db))->page('examination', $examination, $this->request->getGet('versions')),
            'title' => 'Examination Details - ' . $examination['examination_id'],
            'examination' => $examination,
            'next_appointment' => $nextAppointment,
            'latest_contract' => $latestContract,
            'money_trail' => $moneyTrail,
            'examination_invoiceable_charge_lines' => $invoiceableChargeLines,
            'chart_invalid' => $chartInvalid ?? false,
            'odontogram' => $chart,
            'treatments' => $this->treatmentModel->where('clinic_id', $clinicId)
                ->where('patient_id', $examination['patient_id'])->where('deleted_at', null)->getTreatmentsByExamination($id),
            'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'examinations')
                ?? $this->resolveReturnTo((int) $examination['patient_id'], $this->request->getGet('return_to'), (int) ($examination['appointment_id'] ?? 0)),
            'enteredInError' => $enteredInError,
            'errorReview' => $errorReview ? array_intersect_key($errorReview, array_flip(['revision','charges','documents'])) : null,
            'clinical_note_state' => ['signed' => $signature !== null, 'signature' => $signature, 'addenda' => $addenda],
            'record_revision' => !$signature && has_permission('examinations', 'edit')
                ? ExaminationNoteGovernanceService::revision($examination) : null,
            'removal_revision' => $signature === null && has_permission('examinations', 'delete')
                ? (new ParentRemovalReview($this->examinationModel->db))->details('examinations', $examination) : null,
            'addendumDraft' => $retry['draft'] ?? [],
            'noteMessage' => isset($retry['messageKey']) ? lang($retry['messageKey']) : null,
            'languageRetryPath' => $path,
            'languageRetry' => $retry['languageRetry'] ?? null,
        ];

        return $this->view('examination/show', $data);
    }

    private function resolveReturnTo(int $patientId, $returnToRaw, int $appointmentId = 0): ?string
    {
        if ($patientId > 0 && $appointmentId > 0
            && in_array($returnToRaw, ["appointment/$appointmentId", "appointment/$appointmentId?return_to=dashboard"], true)
            && has_permission('appointments', 'view')) {
            return $returnToRaw;
        }
        if (!is_string($returnToRaw)) return null;
        $returnTo = $this->sanitizeInternalReturnTo((string) $returnToRaw, ['patient', 'patients', 'examination', 'examinations', 'dashboard']);
        if (!$returnTo) {
            return null;
        }

        if (preg_match('#^(dashboard|patients|examination|examinations)(\?|$)#', $returnTo)) {
            return $returnTo;
        }

        if (preg_match('#^examination/calendar\?date=(\d{4}-\d{2}-\d{2})&view=(month|week|list)(?:&record=[1-9]\d*)?$#D', $returnTo, $parts)
            && ClinicSchedulingSettings::validDate($parts[1]) && has_permission('examinations', 'view')) {
            return $returnTo;
        }

        if (\App\Libraries\PatientHistoryReturn::isDestination($patientId, $returnTo)) {
            return $returnTo;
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
        $examination = $this->examinationModel->visibleForClinic($clinicId)->select('examinations.*')->where('examinations.id', $id)->first();
        
        if (!$examination) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Examination not found');
        }

        if ($this->noteGovernanceService->isSigned((int) $clinicId, (int) $id)) {
            return redirect()->to(base_url('examination/' . (int) $id))
                ->with('error', lang('Examination.signed_note_edit_blocked'));
        }

        $path = 'examination/' . (int) $id . '/edit';
        $retry = ClinicalFormRetry::takeEdit(session(), $path, $this->request->getGet('retry'), doctorRecord: $examination);
        if ($retry && $retry['record_patient_id'] !== (int) $examination['patient_id']) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Examination not found');
        }

        $revision = ExaminationNoteGovernanceService::revision($examination);
        // Never attach an earlier draft to a newer review, including after a language switch.
        if ($retry && !RecordRevision::matches($retry['record_revision'] ?? null, $revision)) {
            if (ClinicSchedulingSettings::positiveInt($retry['draft']['patient_id'] ?? null) === (int) $examination['patient_id']) {
                $conflict = $retry['draft'];
            }
            $retry['draft'] = [];
            $retry['errors'] = [];
            $retry['error'] = lang('Studio.recordNeedsReview');
        }
        $fields = $retry['draft'] ?? [];
        $historyLocked = ExaminationNoteGovernanceService::hasHealthHistory($examination);
        $selectedId = ClinicSchedulingSettings::positiveInt($fields['patient_id'] ?? $examination['patient_id']);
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
        $returnTo = $retry ? $retry['return_to'] : $this->request->getGet('return_to');

        $data = [
            'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId),
            'doctorLocked' => $this->appointmentContextService->billed((int) $clinicId, 'examination', (int) $id),
            'title' => 'Edit Examination - ' . ($examination['examination_id'] ?? $examination['id']),
            'examination' => $examination,
            'record_revision' => $revision,
            'editDraft' => $fields,
            'conflictDraft' => $patient ? ($conflict ?? []) : [],
            'editErrors' => $retry['errors'] ?? [],
            'languageRetryPath' => $path,
            'languageRetry' => $retry['languageRetry'] ?? null,
            'historyPatientLocked' => $historyLocked,
            'patients' => $patient ? [$patient] : [], // Only emit current patient
            'selected_patient_id' => $patient['id'] ?? null,
            'selected_patient' => $patient,
            'validation' => \Config\Services::validation(),
            'loadSelect2' => true,
            'return_to' => \App\Services\DoctorWorkspace::returnTarget($returnTo, 'examinations')
                ?? $this->resolveReturnTo((int) $examination['patient_id'], $returnTo, (int) ($examination['appointment_id'] ?? 0))
        ];

        if ($retry) {
            $retry['draft'] = $fields;
        }
        return ClinicalFormRetry::render(session(), $retry, fn() => $this->view('examination/edit', $data));
    }

    // Historical text has no provenance marker. Even an exact match with an
    // answer label can be an independent note. Never write it from checkboxes.
    private static function medicalHistoryPatch(array $locked, array $submitted): array
    {
        $patch = [];
        $any = false;
        foreach (['medical_changes', 'medication_changes', 'allergies_reactions', 'pregnancy', 'current_symptoms'] as $field) {
            $key = 'health_update_' . $field;
            $old = !empty($locked[$key]);
            $on = isset($submitted[$key])
                ? in_array($submitted[$key], ['1', 1, true, 'true', 'on', 'yes'], true)
                : $old;
            if (!$locked || $on !== $old) $patch[$key] = (int) $on;
            $any = $any || $on;
        }

        $before = $locked['health_update_details'] ?? null;
        $details = $before;
        if ($any && isset($submitted['health_update_details'])) {
            $details = trim((string) $submitted['health_update_details']);
            if ($details === '') $details = null;
        } elseif (!$any && $patch) {
            $details = null;
        }
        $normalize = static fn($value) => str_replace(["\r\n", "\r"], "\n", trim((string) $value));
        if (!$locked || $normalize($details) !== $normalize($before)) {
            $patch['health_update_details'] = $details;
        }
        return $patch;
    }

    /** The caller holds the clinic and examination locks for a patient change or removal. */
    private function assertNoLinkedEvidence(int $clinic, int $id): void
    {
        foreach ([
            'odontograms' => 'examination_id=?',
            'patient_odontogram_snapshots' => "source_type='examination' AND source_id=?",
            'treatment_contracts' => 'examination_id=?',
            'treatments' => 'examination_id=?',
            'clinical_procedures' => 'examination_id=?',
            'clinical_charge_lines' => 'examination_id=?',
            'finances' => 'examination_id=?',
            'file_attachments' => "entity_type='examination' AND entity_id=?",
        ] as $name => $predicate) {
            $table = $this->db->escapeIdentifiers($this->db->prefixTable($name));
            if ($this->db->query("SELECT id FROM $table WHERE clinic_id=? AND $predicate LIMIT 1 FOR UPDATE NOWAIT",
                [$clinic, $id])->getRowArray()) {
                throw new ClinicalRecordChanged();
            }
        }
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
        ClinicalFormRetry::checkPatient($examination, $this->request->getPost());

        $returnTo = \App\Services\DoctorWorkspace::returnTarget($this->request->getPost('return_to'), 'examinations')
            ?? $this->resolveReturnTo((int) $examination['patient_id'], $this->request->getPost('return_to'), (int) ($examination['appointment_id'] ?? 0));
        $path = 'examination/' . (int) $id . '/edit';
        $query = $returnTo ? ['return_to' => $returnTo] : [];
        $patientChanged = (int) $this->request->getPost('patient_id') !== (int) $examination['patient_id'];
        if ($patientChanged && (ExaminationNoteGovernanceService::hasHealthHistory($examination) || !empty($examination['appointment_id']))) {
            return redirect()->to(base_url($path) . ($query ? '?' . http_build_query($query) : ''))
                ->with('error', lang(!empty($examination['appointment_id']) ? 'DoctorScheduleSettings.linkedPatient' : 'Examination.history_patient_locked'));
        }

        // The session's previous URL and old input can belong to another open note.
        $reviewed = $this->reviewedRecordRevision();
        $retry = function (array $errors = [], ?string $error = null, bool $conflict = false) use ($path, $examination, $returnTo, $query, $reviewed) {
            $input = $this->request->getPost();
            $fields = array_intersect_key($input, $examination);
            $draft = ClinicalFormRetry::doctorRetry($examination, $input, [
                'record_patient_id' => (int) $examination['patient_id'],
                'record_revision' => $conflict ? null : $reviewed,
                'return_to' => $returnTo,
                'draft' => array_filter($fields, 'is_scalar'),
                'errors' => $errors,
                'error' => $error,
            ]);
            $query['retry'] = ClinicalFormRetry::issue(session(), $path, $draft);
            $response = redirect()->to(base_url($path) . '?' . http_build_query($query));
            return $error === null ? $response : $response->with('error', $error);
        };
        $conflict = function () use ($retry, $path, $query) {
            if ($this->request->getPost('compare_conflict') === '1' && !$this->request->isAJAX()) {
                return $retry(conflict: true);
            }
            return $this->clinicalCommandFailure($path . ($query ? '?' . http_build_query($query) : ''));
        };
        if (!$this->validate(self::NOTE_RULES, self::NOTE_ERRORS)) {
            if (!RecordRevision::matches($reviewed, ExaminationNoteGovernanceService::revision($examination))) {
                return $conflict();
            }
            return $retry($this->validator->getErrors());
        }

        // A form can omit optional notes. Only an explicitly submitted blank clears one.
        $examinationData = array_filter([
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
        ], static fn($value) => $value !== null);

        // Required writes commit together; signing uses the identical parent/row lock order.
        $actorUserId = session()->get('user_id') ? (int) session()->get('user_id') : null;
        try {
            $newlyCompleted = $this->noteGovernanceService->updateUnsignedWithLock(
                (int) $clinicId, (int) $id, (int) $examinationData['patient_id'], $reviewed,
                function (array $locked) use ($clinicId, $id, $examinationData, $actorUserId): bool {
                    if ((int) $locked['patient_id'] !== (int) $examinationData['patient_id']) {
                        $this->assertNoLinkedEvidence((int) $clinicId, (int) $id);
                    }
                    $previousStatus = (string) $locked['status'];
                    $examinationData['status'] ??= $previousStatus;
                    $examinationData += self::medicalHistoryPatch($locked, $this->request->getPost());
                    $examinationData += $this->appointmentContextService->correction((int) $clinicId, 'examination', (int) $id, $locked, $this->request->getPost());
                    if (!$this->examinationModel->update($id, $examinationData)) {
                        throw new \RuntimeException('Examination narrative update failed.');
                    }
                    (new \App\Services\ClinicalVersions($this->db))->retain('examination', $locked, (int)$actorUserId);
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
        } catch (ClinicalRecordChanged) {
            return redirect()->to(base_url($path . ($query ? '?' . http_build_query($query) : '')))
                ->with('error', lang('ClinicalReview.linked'));
        } catch (RecordChanged) {
            return $conflict();
        } catch (\Throwable $e) {
            log_message('error', 'Examination update could not be confirmed: event=EXAM_UPDATE_UNCONFIRMED id={id} exception={exception}', [
                'id' => (int) $id, 'exception' => get_class($e),
            ]);
            return $retry(error: lang('Examination.update_not_confirmed'));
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

        ClinicalFormRetry::discard(session(), $path);
        if ($this->request->getPost('after_save') === 'odontogram') {
            return $this->redirectAfterWorkflow(
                'odontogram/' . (int) $examinationData['patient_id'] . '?examination_id=' . $id . '&return_to=examination/' . $id,
                ['patient', 'patients', 'examination', 'examinations', 'dashboard'],
                null,
                false
            )
                ->with('success', lang('Studio.noticeExamUpdated'));
        }
        return $this->redirectAfterClinicalSave((int) $examinationData['patient_id'], 'examination/' . $id, $returnTo)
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

        $conditionData['tooth_revision'] = $this->request->getPost('tooth_revision');
        try {
            $saved = $this->odontogramModel->updateToothCondition($patientId, $toothNumber, $conditionData);
        } catch (RecordChanged) {
            return $this->response->noCache()->setStatusCode(409)->setJSON([
                'success' => false, 'error' => lang('Odontogram.stale'), 'review_required' => true,
            ]);
        }
        return $this->response->noCache()->setJSON([
            'success' => $saved, 'message' => lang($saved ? 'Studio.saved' : 'Studio.chartRejected'),
        ]);
    }

    public function getExaminationData($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        // Scoped check
        $examination = $this->examinationModel->visibleForClinic($clinicId)->select('examinations.*')->where('examinations.id', $id)->first();
        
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

        $updateData = ['status' => 'completed'];
        $notes = $this->request->getPost('examination_notes');
        if ($notes !== null) {
            $updateData['examination_notes'] = $notes;
        }

        try {
            $actorUserId = session()->get('user_id') ? (int) session()->get('user_id') : null;
            $this->noteGovernanceService->updateUnsignedWithLock(
                (int) $clinicId, (int) $id, (int) $examination['patient_id'], $this->reviewedRecordRevision(),
                function (array $locked) use ($clinicId, $id, $updateData, $actorUserId): bool {
                    if (!$this->examinationModel->update($id, $updateData)
                        || !$this->activityLogger->logExaminationActivity('complete', $id, 'Examination completed.')) {
                        throw new \RuntimeException('Required examination completion write failed.');
                    }
                    (new \App\Services\ClinicalVersions($this->db))->retain('examination', $locked, (int)$actorUserId);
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

            $returnTo = \App\Services\DoctorWorkspace::returnTarget($this->request->getPost('return_to'), 'examinations')
                ?? $this->resolveReturnTo((int) $examination['patient_id'], $this->request->getPost('return_to'), (int) ($examination['appointment_id'] ?? 0));
            return $this->redirectAfterClinicalSave((int) $examination['patient_id'], 'examination/' . (int) $id, $returnTo)
                ->with('success', lang('Studio.noticeExamCompleted'));
        } catch (RecordChanged) {
            return $this->clinicalCommandFailure('examination/' . (int) $id);
        } catch (\Throwable $e) {
            log_message('error', 'Examination completion could not be confirmed: event=EXAM_COMPLETE_UNCONFIRMED id={id} exception={exception}', [
                'id' => (int) $id, 'exception' => get_class($e),
            ]);
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false, 'message' => lang('Examination.update_not_confirmed'),
                ]);
            }
            return redirect()->to(base_url('examination/' . (int) $id))->with('error', lang('Examination.update_not_confirmed'));
        }
    }

    private function noteFailure(int $id, array $feedback)
    {
        $path = 'examination/' . $id;
        $token = ClinicalFormRetry::issue(session(), $path, $feedback);
        $anchor = $feedback['draft']['focus'] ?? 'note-feedback';
        return redirect()->to(base_url($path) . '?retry=' . $token . '#' . $anchor);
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
            return $this->noteFailure((int) $id, ['signError' => 'Examination.sign_attestation_required']);
        }

        try {
            $actorName = trim((string) ($actor->first_name ?? '') . ' ' . (string) ($actor->last_name ?? ''));
            $this->noteGovernanceService->sign(
                $clinicId, (int) $id, $actorId, $actorName ?: ('User #' . $actorId), $this->reviewedRecordRevision()
            );
            $this->activityLogger->logExaminationActivity('sign_note', (int) $id, 'Clinical note signed and locked.');
            return redirect()->to(base_url('examination/' . (int) $id))->with('success', lang('Examination.sign_success'));
        } catch (RecordChanged) {
            return $this->request->isAJAX()
                ? $this->clinicalCommandFailure('examination/' . (int) $id)
                : $this->noteFailure((int) $id, ['messageKey' => 'Studio.recordNeedsReview']);
        } catch (DomainException) {
            return $this->noteFailure((int) $id, ['signError' => 'Examination.sign_not_confirmed']);
        }
    }

    public function markEnteredInError($id)
    {
        $clinic = (int) session('active_clinic_id');
        $actor = $this->getCurrentUser();
        if (!$clinic || empty($actor->id) || !has_permission('examinations', 'view')
            || !$this->examinationModel->where('clinic_id', $clinic)->find($id)) {
            throw PageNotFoundException::forPageNotFound();
        }
        $target = base_url('examination/' . (int)$id);
        $revision = $this->request->getPost('error_revision');
        try {
            if ($this->request->getPost('confirm_error') !== '1' || !is_string($revision)) {
                throw new DomainException();
            }
            $this->noteGovernanceService->markEnteredInError($clinic, (int)$id, (int)$actor->id,
                trim($actor->first_name . ' ' . $actor->last_name) ?: ('User #' . $actor->id), $revision);
        } catch (DomainException) {
            return redirect()->to($target)->with('error', lang('Studio.recordNeedsReview'));
        }
        $this->activityLogger->logExaminationActivity('add_note_addendum', (int)$id, 'Signed examination marked entered in error.');
        return redirect()->to($target);
    }

    public function addClinicalNoteAddendum($id)
    {
        $clinicId = (int) session()->get('active_clinic_id');
        $actor = $this->getCurrentUser();
        $actorId = $actor ? (int) $actor->id : 0;
        if ($clinicId <= 0 || $actorId <= 0) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Clinical note context not found.');
        }

        $target = base_url('examination/' . (int) $id);
        $reason = (string) $this->request->getPost('reason');
        $body = (string) $this->request->getPost('body');
        try {
            $actorName = trim((string) ($actor->first_name ?? '') . ' ' . (string) ($actor->last_name ?? ''));
            $this->noteGovernanceService->addAddendum(
                $clinicId,
                (int) $id,
                $actorId,
                $actorName ?: ('User #' . $actorId),
                $reason,
                $body
            );
            $this->activityLogger->logExaminationActivity('add_note_addendum', (int) $id, 'Addendum appended to signed clinical note.');
            return redirect()->to($target)->with('success', lang('Examination.addendum_success'));
        } catch (DomainException $e) {
            // A different patient may own the session's last URL and global old input.
            $exam = $this->examinationModel->select('id, patient_id')->where('clinic_id', $clinicId)->find($id);
            if (!$exam) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            try {
                [, $signature] = $this->noteGovernanceService->printableNote($clinicId, $exam);
            } catch (\DomainException|\JsonException $invalid) {
                return redirect()->to($target);
            }
            if (!$signature) {
                return $this->noteFailure((int) $id, ['messageKey' => 'Examination.addendum_requires_signature']);
            }
            return $this->noteFailure((int) $id, [
                'signature' => (int) $signature['id'], 'patient' => (int) $exam['patient_id'],
                'user' => $actorId,
                'draft' => [
                    'reason' => mb_substr($reason, 0, 255), 'body' => mb_substr($body, 0, 10000),
                    'focus' => match (true) {
                        trim($reason) === '', mb_strlen(trim($reason)) > 255 => 'note_addendum_reason',
                        mb_strlen(trim($body)) < 3, mb_strlen(trim($body)) > 10000 => 'note_addendum_body',
                        default => 'addendum-feedback',
                    },
                ],
            ]);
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
            
            $filteredRecords = $searchValue === '' && $documentationFilter === ''
                ? $totalRecords
                : $this->examinationModel->countExaminationsByClinic($clinicId, $searchValue, $documentationFilter);
            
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
                    'status' => !empty($examination['entered_in_error']) ? 'entered_in_error' : ($examination['status'] ?? ''),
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
        $unavailable = static fn() => $response->setStatusCode(409)->setBody(view('examination/confirm_print', [
            'printPath' => "examination/$id", 'archiveUnavailable' => true,
        ]));
        // Check before archive lookup, including requests issued before the correction.
        try {
            [, , $entries] = $this->noteGovernanceService->printableNote($clinic, $exam);
            if (ExaminationError::marked($entries)) {
                return $response->setStatusCode(409)->setBody(lang('ClinicalReview.enteredError'));
            }
        } catch (DomainException|\JsonException) {
            return $unavailable();
        }
        if (!$this->request->is('post')) {
            return $response->setBody(view('examination/confirm_print', [
                'printPath' => "examination/$id",
                'archiveUnavailable' => false,
                'patientName' => trim($exam['first_name'] . ' ' . $exam['last_name']),
                'patientNumber' => $exam['patient_number'],
                'examinationReference' => $exam['examination_id'],
            ]));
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
            return $unavailable();
        }
        if (ExaminationError::blocked($this->db, $clinic, (int)$id, false)) {
            return $response->setStatusCode(409)->setBody(lang('ClinicalReview.enteredError'));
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
        $source = $this->examinationModel->visibleForClinic($clinic)->select('examinations.*')->where('examinations.id', $id)->first();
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
            $retry = ClinicalFormRetry::take(session(), 'examination/' . (int) $id . '/duplicate', $this->request->getGet('retry'));
            if ($retry && $retry['patient_id'] !== (int) $patient['id']) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException();
            }
            $origin = $retry ? $retry['return_to'] : $this->request->getGet('return_to');
            $data = [
                'languageRetry' => $retry['languageRetry'] ?? null,
                'title' => lang('Studio.copyExam'),
                'copyToken' => $token,
                'freshCopy' => !$retry,
                'copySource' => (int) $id,
                'copyDefaults' => array_intersect_key($source, array_flip([
                    'examination_type', 'chief_complaint', 'dental_history', 'clinical_findings',
                    'diagnosis', 'examination_notes', 'history_of_present_illness', 'prognosis', 'recommendations',
                ])),
                'selected_patient' => $patient,
                'treatingDoctors' => $this->availableDoctors($clinic),
                'copyBack' => 'examination/' . (int) $id,
                'return_to' => \App\Services\DoctorWorkspace::returnTarget($origin, 'examinations')
                    ?? $this->resolveReturnTo((int) $patient['id'], $origin),
            ];
            return ClinicalFormRetry::render(session(), $retry, fn() => $this->view('examination/create', $data));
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
            $reviewed = $this->reviewedRecordRevision();
            $guard->deleteExamination((int) $clinicId, (int) $id, function (array $locked) use ($clinicId, $id, $reviewed) {
                $this->noteGovernanceService->assertUnsignedInTransaction((int) $clinicId, (int) $id);
                (new ParentRemovalReview($this->examinationModel->db))->check('examinations', $locked, $reviewed);
                $this->assertNoLinkedEvidence((int) $clinicId, (int) $id);
                $deleted = $this->examinationModel->where('clinic_id', $clinicId)->delete($id);
                if (!$deleted || $this->examinationModel->db->affectedRows() !== 1) {
                    $errors = $this->examinationModel->errors();
                    $msg = !empty($errors) ? ('Failed to delete examination: ' . implode(', ', $errors)) : 'Failed to delete examination';
                    throw new \RuntimeException($msg);
                }
                return true;
            });

            return $this->response->setJSON(['success' => true, 'message' => 'Examination deleted successfully']);
        } catch (RecordChanged|ClinicalRecordChanged $e) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false, 'requires_review' => true,
                'message' => $e instanceof ClinicalRecordChanged ? lang('ClinicalReview.linked') : lang('Studio.recordNeedsReview'),
            ]);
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

        $zone = (new ClinicSchedulingSettings($this->db))->timezone((int) $clinicId);
        return $this->view('examination/calendar', [
            'title' => lang('Examination.calendar_title'),
            'clinic_today' => \App\Services\ClinicTemporalPolicyService::now($zone)->format('Y-m-d'),
        ]);
    }

    public function getCalendarEvents()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $range = ClinicSchedulingSettings::calendarRange($this->request->getGet('start'), $this->request->getGet('end'));
            if ($range === null) {
                return $this->response->setJSON(['error' => lang('Studio.examCalendarFailed'), 'events' => []]);
            }

            $examinations = $this->examinationModel->getCalendarExaminationsByClinic((int) $clinicId, ...$range);
            $events = [];
            foreach ($examinations as $examination) {
                $patientName = trim(($examination['first_name'] ?? '') . ' ' . ($examination['last_name'] ?? ''));
                $events[] = [
                    'id' => $examination['id'],
                    'title' => $patientName !== '' ? $patientName : lang('UI.patientUnknown'),
                    'examination_id' => (string) $examination['examination_id'],
                    'patient_number' => (string) $examination['patient_number'],
                    'signed' => !empty($examination['note_signature_id']),
                    'start' => $examination['examination_date'],
                    'end' => $examination['examination_date'],
                    'date_label' => formatDate($examination['examination_date']),
                    'allDay' => true,
                    'status' => !empty($examination['entered_in_error']) ? 'entered_in_error' : ($examination['status'] ?? 'scheduled'),
                    'patient_id' => $examination['patient_id'],
                    'examination_type' => $examination['examination_type'] ?? 'General',
                    'duration' => 30,
                ];
            }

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
