<?php

namespace App\Controllers;

use App\Libraries\FormRetry;
use App\Services\PatientIntake;
use App\Libraries\PatientAttachmentCatalog;
use App\Libraries\PatientProfileReview;
use App\Libraries\PatientRegistrationKey;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Libraries\StudioContext;
use App\Models\PatientModel;
use App\Models\PatientWhatsAppModel;
use App\Models\WhatsAppOptoutModel;
use App\Models\ExaminationModel;
use App\Models\AppointmentModel;
use App\Models\FinanceModel;
use App\Models\OdontogramModel;
use App\Models\PatientOdontogramSnapshotModel;
use App\Models\TreatmentModel;
use App\Models\PrescriptionModel;
use App\Models\FileAttachmentModel;
use App\Models\TreatmentContractModel;
use App\Models\ClinicUserModel;
use App\Libraries\PatientHistoryReturn;
use App\Libraries\TreatmentCatalog;
use App\Services\ActivityLogger;
use App\Services\MoneyTrailService;
use App\Services\ParentRemovalReview;
use App\Services\PatientWhatsAppContact;
use App\Services\PlanGuard;
use App\Services\SettingsService;

class Patient extends BaseController
{
    protected $patientModel;
    protected $examinationModel;
    protected $appointmentModel;
    protected $financeModel;
    protected $odontogramModel;
    protected $odontogramSnapshotModel;
    protected $treatmentModel;
    protected $prescriptionModel;
    protected $attachmentModel;
    protected $contractModel;
    protected $activityLogger;
    protected $storageService;
    protected $planGuard;
    protected $patientWhatsAppModel;
    protected $whatsAppOptoutModel;

    public function __construct()
    {
        $this->patientModel = new PatientModel();
        $this->examinationModel = new ExaminationModel();
        $this->appointmentModel = new AppointmentModel();
        $this->financeModel = new FinanceModel();
        $this->odontogramModel = new OdontogramModel();
        $this->odontogramSnapshotModel = new PatientOdontogramSnapshotModel();
        $this->treatmentModel = new TreatmentModel();
        $this->prescriptionModel = new PrescriptionModel();
        $this->attachmentModel = new FileAttachmentModel();
        $this->contractModel = new TreatmentContractModel();
        $this->activityLogger = new ActivityLogger();
        $this->storageService = service('storage');
        $this->planGuard = new PlanGuard();
        $this->patientWhatsAppModel = new PatientWhatsAppModel();
        $this->whatsAppOptoutModel = new WhatsAppOptoutModel();
    }

    private function getPatientCommandLiquidityAccountOptions(): array
    {
        $options = [
            'safe_cash' => 'Safe Cash',
            'bank' => 'Bank',
            'undeposited_checks' => 'Checks on Hand',
        ];

        foreach ($options as $key => $fallback) {
            $translated = lang('Finance.liquidityAccount.' . $key);
            $options[$key] = is_string($translated) && $translated !== 'Finance.liquidityAccount.' . $key
                ? $translated
                : $fallback;
        }

        return $options;
    }

    private function buildPatientOdontogramSnapshots(int $clinicId, int $patientId, ?int $limit = 6): array
    {
        $query = $this->odontogramSnapshotModel
            ->select('patient_odontogram_snapshots.*, users.first_name AS creator_first_name, users.last_name AS creator_last_name')
            ->join('users', 'users.id = patient_odontogram_snapshots.created_by', 'left')
            ->where('patient_odontogram_snapshots.clinic_id', $clinicId)
            ->where('patient_odontogram_snapshots.patient_id', $patientId)
            ->orderBy('patient_odontogram_snapshots.created_at', 'DESC');

        $rows = $limit !== null ? $query->findAll($limit) : $query->findAll();

        foreach ($rows as &$row) {
            $snapshotData = \App\Services\ChartEvidence::history((string) ($row['snapshot_json'] ?? ''));
            $row['chart_invalid'] = $snapshotData === null;
            $affectedCount = 0;
            $affectedRows = [];

            if (is_array($snapshotData)) {
                foreach ($snapshotData as $toothState) {
                    if ($toothState['condition_type'] === 'healthy') {
                        continue;
                    }

                    $affectedCount++;
                    $affectedRows[] = [
                        'tooth_number' => (int) ($toothState['tooth_number'] ?? 0),
                        'condition_type' => $toothState['condition_type'],
                        'condition_description' => (string) ($toothState['condition_description'] ?? ''),
                        'treatment_notes' => $toothState['treatment_notes'] ?? '',
                        'treatment_status' => (string) ($toothState['treatment_status'] ?? ''),
                    ];
                }
            } else {
                $snapshotData = [];
            }

            $creatorName = trim((string) (($row['creator_first_name'] ?? '') . ' ' . ($row['creator_last_name'] ?? '')));
            $row['snapshot_rows'] = $snapshotData;
            $row['affected_count'] = $affectedCount;
            $row['affected_rows'] = $affectedRows;
            $row['creator_name'] = $creatorName !== '' ? $creatorName : null;
            $row['source_url'] = $this->buildPatientOdontogramSnapshotSourceUrl($patientId, $row);
        }
        unset($row);

        return $rows;
    }

    private function imagePreviewUrl(?array $file): ?string
    {
        if (empty($file['id']) || !PatientAttachmentCatalog::canPreview($file)) {
            return null;
        }
        $id = (int) $file['id'];
        if (config('MediaDerivatives')->enabled && strtolower(trim($file['mime_type'])) !== 'image/gif') {
            return base_url('file/preview/'.$id.'/preview');
        }
        return base_url('file/inline/'.$id);
    }

    private function buildPatientOdontogramSnapshotSourceUrl(int $patientId, array $snapshot): ?string
    {
        $sourceId = (int) ($snapshot['source_id'] ?? 0);
        if ($sourceId <= 0) {
            return null;
        }

        $returnTo = 'patient/' . $patientId . '/odontogram-versions';
        return match ((string) ($snapshot['source_type'] ?? '')) {
            'examination' => base_url('examination/' . $sourceId . '?return_to=' . urlencode($returnTo)),
            'contract' => base_url('contracts/' . $sourceId . '?return_to=' . urlencode($returnTo)),
            default => null,
        };
    }

    private function generateAttachmentArchiveName(array $patient, int $clinicId, ?string $category, $file): string
    {
        $patientCode = strtoupper(trim((string) ($patient['patient_id'] ?? ('PATIENT_' . $patient['id']))));
        $patientCode = preg_replace('/[^A-Z0-9]+/', '', $patientCode) ?: ('PATIENT' . (int) $patient['id']);

        $datePart = date('Ymd');
        $categoryCode = PatientAttachmentCatalog::archiveCode($category ?? '');

        $todayStart = date('Y-m-d 00:00:00');
        $todayEnd = date('Y-m-d 23:59:59');

        $sequenceQuery = $this->attachmentModel
            ->where('clinic_id', $clinicId)
            ->where('entity_type', 'patient')
            ->where('entity_id', (int) $patient['id'])
            ->where('created_at >=', $todayStart)
            ->where('created_at <=', $todayEnd);

        if ($category !== null && $category !== '') {
            $sequenceQuery->where('category', $category);
        } else {
            $sequenceQuery->where('category', null);
        }

        $sequence = $sequenceQuery->countAllResults() + 1;

        $extension = strtolower((string) $file->getExtension());
        $extension = $extension !== '' ? '.' . preg_replace('/[^a-z0-9]+/', '', $extension) : '';

        return sprintf('%s_%s_%s_%03d%s', $patientCode, $datePart, $categoryCode, $sequence, $extension);
    }

    private function checkPatientContext()
    {
        if ($this->request->getGet('verify_context') !== '1' || !$this->request->isAJAX()) {
            return null;
        }
        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON(['context' => StudioContext::marker()]);
    }

    public function index()
    {
        if ($check = $this->checkPatientContext()) {
            return $check;
        }
        if ($this->request->isAJAX()) {
            return $this->getData();
        }

        $ref = $this->request->getGet('list_ref');
        $selection = PatientHistoryReturn::restoreDirectory(session(), $ref);
        return $this->view('patient/index', [
            'title' => lang('UI.patientPatientRegistry'),
            'directory_selection' => $selection,
            'directory_focus' => $selection ? filter_var($this->request->getGet('row'), FILTER_VALIDATE_INT) : null,
            'directory_expired' => $ref !== null && !$selection,
        ]);
    }

    /**
     * Simple test method to check if data is available
     */
    public function testSimple()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        try {
            log_message('debug', 'Patient testSimple method called');
            
            // Get all patients without any filters
            $patients = $this->patientModel->findAll();
            log_message('debug', 'Patient testSimple - Found ' . count($patients) . ' patients');
            
            if (empty($patients)) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'No patients found',
                    'count' => 0
                ]);
            }
            
            // Return first patient summary without logging PHI payload
            $firstPatient = $patients[0];

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patients found',
                'count' => count($patients),
                'first_patient' => $firstPatient
            ]);
            
        } catch (\Exception $e) {
            log_message('error', 'Patient testSimple failed: event=PATIENT_TEST_SIMPLE_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('UI.patientListLoadFailed'),
            ]);
        }
    }

    /**
     * Get patients data for server-side processing
     */
    public function getData()
    {
        try {
            log_message('debug', 'Patient getData method called');
            $request = $this->request;
            
            // S4-02a: Fail closed if clinic context is missing
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            // Both directory aliases accept GET, while Studio submits the same fields by POST.
            $params = strtoupper($request->getMethod()) === 'GET' ? $request->getGet() : $request->getPost();
            $draw = (int) ($params['draw'] ?? 1);
            $start = max(0, (int) ($params['start'] ?? 0));
            $length = max(1, min(200, (int) ($params['length'] ?? 100)));
            $searchValue = trim($params['search']['value'] ?? '');
            $orderDir = strtolower($params['order'][0]['dir'] ?? '') === 'asc' ? 'asc' : 'desc';

            $page = $this->patientModel->forClinic($clinicId)->where('deleted_at', null);
            $totalRecords = $page->countAllResults(false);
            log_message('debug', 'Patient getData - Total records (scoped): ' . $totalRecords);

            $filteredRecords = $totalRecords;
            if ($totalRecords > 0 && $searchValue !== '') {
                $page->groupStart()
                    ->like('first_name', $searchValue)
                    ->orLike('last_name', $searchValue)
                    ->orLike('CONCAT(first_name, " ", last_name)', $searchValue)
                    ->orLike('email', $searchValue)
                    ->orMatchPhone($searchValue)
                    ->orLike('patient_id', $searchValue)
                    ->orLike('city', $searchValue)
                    ->groupEnd();
                $filteredRecords = $page->countAllResults(false);
            }
            log_message('debug', 'Patient getData - Filtered records: ' . $filteredRecords);

            if ($start >= $filteredRecords) {
                // No get() will run to clear the model's retained predicates.
                $page->resetQuery();
                return $this->response->setJSON([
                    'draw' => $draw,
                    'recordsTotal' => $totalRecords,
                    'recordsFiltered' => $filteredRecords,
                    'data' => []
                ]);
            }

            // Use the same snapshot for visible identity and review, including same-second edits.
            $canDelete = $this->isLoggedIn() && has_permission('patients', 'delete');
            $fields = $canDelete ? 'patients.*'
                : 'id, patient_id, first_name, last_name, gender, email, phone, status, date_of_birth, created_at';
            $patients = $page->select($fields)
                ->orderBy('created_at', $orderDir)->orderBy('id', $orderDir)
                ->limit($length, $start)
                ->get()
                ->getResultArray();
            
            log_message('debug', 'Patient getData - Retrieved patients count: ' . count($patients));
            
            $examinationCounts = $this->examinationModel->countByPatientIdsForClinic(
                (int) $clinicId, array_column($patients, 'id')
            );
            $revisions = $canDelete
                ? (new ParentRemovalReview($this->patientModel->db))->patientDirectory($patients) : [];
            // Format data without per-patient queries or retained builder predicates.
            $data = [];
            foreach ($patients as $patient) {
                $examinationCount = $examinationCounts[(int) $patient['id']] ?? 0;
                
                // Format dates according to settings
                $createdAt = $patient['created_at'] ?? '';
                $dateOfBirth = $patient['date_of_birth'] ?? '';
                
                $row = [
                    'id' => intval($patient['id'] ?? 0),
                    'patient_id' => $patient['patient_id'] ?? '',
                    'name' => trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')),
                    'gender' => strtolower((string) ($patient['gender'] ?? '')),
                    'email' => $patient['email'] ?? '',
                    'phone' => $patient['phone'] ?? '',
                    'status' => $patient['status'] ?? 'active',
                    'examinations' => $examinationCount,
                    'date_of_birth' => $dateOfBirth && $dateOfBirth !== '0000-00-00' ? formatDate($dateOfBirth) : '',
                    'created_at' => $createdAt ? formatDateTime($createdAt) : ''
                ];
                if (isset($revisions[$row['id']])) {
                    $row['removal_revision'] = $revisions[$row['id']];
                }
                $data[] = $row;
            }
            
            $response = [
                'draw' => $draw,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'data' => $data
            ];

            log_message('debug', 'Patient getData - Returning {count} patient rows (filtered={filtered})', [
                'count' => count($data),
                'filtered' => $filteredRecords,
            ]);

            if (strtoupper($request->getMethod()) === 'POST' && $request->getHeaderLine('X-Directory-Return') === '1') {
                $ref = PatientHistoryReturn::rememberDirectory(session(), $searchValue, $start, $length, $orderDir);
                if ($ref) $this->response->setHeader('X-Directory-Return', $ref);
            }
            return $this->response->setJSON($response);

        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Patient list query failed: event=PATIENT_LIST_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => lang('UI.patientListLoadFailed'),
            ]);
        }
    }

    private const REGISTRATION_RETURNS = [
        'dashboard', 'patient', 'patients', 'appointment', 'appointments', 'examination', 'examinations',
    ];

    private function registrationReturnTo(mixed $target): ?string
    {
        return is_string($target) ? $this->sanitizeInternalReturnTo($target, self::REGISTRATION_RETURNS) : null;
    }

    public function create()
    {
        if ($check = $this->checkPatientContext()) {
            return $check;
        }
        $retry = FormRetry::take(session(), 'patient/create', $this->request->getGet('retry'));
        $returnTo = $retry === null
            ? $this->registrationReturnTo($this->request->getGet('return_to'))
            : ($retry['returnTo'] ?? null);
        $message = $retry['message'] ?? null;
        $errors = $retry['errors'] ?? [];
        if (isset($errors['confirm_shared_phone'])) {
            // A warning about an existing file requires current access, even on a language switch.
            $errors = $this->hasPermission('patients', 'view')
                ? ['confirm_shared_phone' => lang('Studio.phoneAlreadyUsed')] : [];
        } elseif ($message === 'UI.patientEmailInClinic') {
            $errors = ['email' => lang($message)];
        } elseif ($message === 'UI.validationReviewHighlightedFields' && $retry['locale'] !== $this->request->getLocale()) {
            $input = $retry['draft'];
            $input['email'] = trim($input['email'] ?? '');
            $this->validateData($input, $this->getPatientValidationRules($input), $this->getPatientValidationMessages());
            $errors = $this->validator->getErrors();
        }
        $errors = $this->orderPatientValidationErrors($errors, false); return $this->view('patient/create', [
            'title' => 'Add New Patient',
            'intakeDraft' => $retry['draft'] ?? [],
            'intakeErrors' => $errors,
            'intakeError' => $message ? lang($message) : null,
            'intakeUnconfirmed' => $message === 'Studio.createUnconfirmed',
            'languageRetry' => $retry['languageRetry'] ?? null,
            'languageRetryPath' => 'patient/create',
            'return_to' => $returnTo,
            'loadSelect2' => true,
        ]);
    }

    /** Native quick-create hosts do not own a Studio retry route. Recover on the full form. */
    private function retryRegistration(?string $message, array $errors = [])
    {
        $data = compact('message', 'errors');
        // Never offer a stale submission or an unconfirmed insert for resubmission.
        if (!in_array($message, ['Studio.patientIntakeDenied', 'Studio.createUnconfirmed'], true)) {
            $data['draft'] = FormRetry::fields($this->request, [
                ...PatientProfileReview::FIELDS, 'short_intake', 'no_phone', 'booking_only', ...array_keys(self::ALERT_FIELDS), ...array_values(self::ALERT_FIELDS),
                'insurance_provider', 'insurance_number', 'post_submit_action',
            ]);
            if (is_string($data['draft']['phone'] ?? null)) {
                $data['draft']['phone'] = SettingsService::normalizeToLatinDigits($data['draft']['phone']);
            }
            $data['returnTo'] = $this->registrationReturnTo($this->request->getPost('return_to'));
            $data['locale'] = $this->request->getLocale();
        }
        $token = FormRetry::issue(session(), 'patient/create', $data);
        return redirect()->to(base_url('patient/create?retry=' . $token));
    }

    private function registrationSaved(int $patientId)
    {
        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success' => true,
                'message' => lang('Studio.patientCreatedInPlace'),
                'registration_key' => PatientRegistrationKey::issue(),
                'patient_id' => $patientId,
                'csrf_token' => csrf_hash()
            ]);
        }

        $returnTo = $this->registrationReturnTo($this->request->getPost('return_to'));

        $postSubmitAction = (string) $this->request->getPost('post_submit_action');
        if ($postSubmitAction === 'save_and_book') {
            if ($this->hasPermission('appointments', 'create')) {
                $booking = 'appointment/create?patient_id=' . $patientId . '&return_to='
                    . ($this->hasPermission('patients', 'view') ? 'patient/' . $patientId : 'dashboard');
                // Only schedule preferences may follow a new patient into booking.
                [$path, $query] = array_pad(explode('?', (string) $returnTo, 2), 2, '');
                if (in_array($path, ['appointment/create', 'appointments/create'], true)) {
                    parse_str($query, $preferences);
                    foreach (['date', 'appointment_date', 'appointment_time', 'provider_user_id'] as $field) {
                        if (is_string($preferences[$field] ?? null)) {
                            $booking .= '&' . $field . '=' . rawurlencode($preferences[$field]);
                        }
                    }
                }
                return $this->redirectAfterWorkflow(
                    $booking,
                    self::REGISTRATION_RETURNS,
                    null,
                    false
                )
                    ->with('success', lang('Studio.noticePatientAddedBook'));
            }

            // The posted destination may be the booking page that is no longer available.
            $destination = $this->hasPermission('patients', 'view') ? 'patient/' . (int) $patientId : 'patient/create';
            return $this->redirectAfterWorkflow($destination, [], null, false)
                ->with('success', lang('Studio.noticePatientAddedNoBooking'));
        }

        if (!$this->hasPermission('patients', 'view')
            && ($returnTo === null || preg_match('~^patients?(?:[/?]|$)~', $returnTo))) {
            $returnTo = 'patient/create';
        }
        return $this->redirectAfterWorkflow($returnTo ?? 'patient', [], null, false)
            ->with('success', lang('Studio.noticePatientAdded'));
    }

    private function unresolvedRegistration()
    {
        if (!$this->request->isAJAX()) {
            return $this->retryRegistration('Studio.createUnconfirmed');
        }
        return $this->response->setStatusCode(409)->setJSON([
            'success' => false, 'uncertain' => true, 'message' => lang('Studio.createUnconfirmed'),
        ]);
    }

    public function store()
    {
        if (!StudioContext::matchesSubmission($this->request)) {
            $message = lang('Studio.patientIntakeDenied');
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false, 'code' => 'tenant_context_changed', 'message' => $message,
                ]);
            }
            return $this->retryRegistration('Studio.patientIntakeDenied');
        }

        $clinicId = session()->get('active_clinic_id');

        if ($this->request->isAJAX()) {
            $this->response->setContentType('application/json');
        }

        // One key per explicit registration, never per phone. Legacy clients without
        // a form key retain their original contract. CI serializes the session writes.
        $attempt = $this->request->getPost('registration_key');
        $contract = $this->request->getPost('registration_contract');
        $stage = $this->request->getPost('booking_only');
        if ($stage !== null && ($stage !== '1' || !$this->request->isAJAX() || $contract !== 'issued'
            || !$this->hasPermission('appointments', 'create') || !$this->hasPermission('patients', 'view'))) {
            return $this->unresolvedRegistration();
        }
        if ($contract !== null && ($contract !== 'issued' || $attempt === null)) {
            return $this->unresolvedRegistration();
        }
        if ($attempt !== null) {
            if (!is_string($attempt) || !preg_match('/^[a-f0-9]{32}$/D', $attempt)) {
                return $this->unresolvedRegistration();
            }
            $attempts = session()->get('patient_registrations') ?? [];
            $fields = FormRetry::fields($this->request, [
                ...PatientProfileReview::FIELDS, 'short_intake', 'no_phone', 'booking_only', ...array_keys(self::ALERT_FIELDS), ...array_values(self::ALERT_FIELDS),
                'insurance_provider', 'insurance_number',
            ]);
            $fingerprint = hash('sha256', serialize([StudioContext::marker(), $fields]));
            if (isset($attempts[$attempt])) {
                $saved = $attempts[$attempt];
                if ($saved['fingerprint'] !== $fingerprint || !$saved['patient']) {
                    return $this->unresolvedRegistration();
                }
                $current = $this->patientModel->findByClinic($clinicId, $saved['patient']);
                if (($current['status'] ?? null) !== 'active' || !empty($current['deleted_at'])) {
                    return $this->unresolvedRegistration();
                }
                return $this->registrationSaved($saved['patient']);
            }
            // Lost sessions and evicted results must never turn retries into new writes.
            if (!PatientRegistrationKey::pending($attempt)) {
                return $this->unresolvedRegistration();
            }
        }

        $db = null;
        $transStarted = false;
        $commitAttempted = false;
        $rollbackFailed = false;

        try {
            $db = \Config\Database::connect();
            // P5-10: Plan Quota Enforcement (Patients)
            $planGuard = new \App\Services\PlanGuard($db);

            if ((int) $db->transDepth !== 0 || $db->transStatus() === false || !$db->transStart()) {
                throw new \RuntimeException('Unable to start patient transaction.');
            }
            $transStarted = true;

            // P5-21: Plan Quota Enforcement (Patients)
            // Use 'patients_active_max' explicitly
            $planGuard->assertQuota((int) $clinicId, 'patients_active_max', 1);

            $rules = $this->getPatientValidationRules($this->request->getPost());

            $validationMessages = $this->getPatientValidationMessages();
            
            $validationData = $this->request->getPost();
            if (is_string($validationData['phone'] ?? null)) {
                $validationData['phone'] = SettingsService::normalizeToLatinDigits($validationData['phone']);
            }
            $validationData['email'] = trim((string) ($validationData['email'] ?? ''));
            if (!$this->validateData($validationData, $rules, $validationMessages)) {
                if (!$db->transRollback() || (int) $db->transDepth !== 0) {
                    $rollbackFailed = true;
                    throw new \RuntimeException('Unable to confirm patient transaction rollback.');
                }
                $transStarted = false; $orderedErrors = $this->orderPatientValidationErrors($this->validator->getErrors(), false);
                // Check if this is an AJAX request
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON([
                        'success' => false,
                        'message' => 'Validation failed',
                        'errors' => $orderedErrors
                    ]);
                }
                return $this->retryRegistration('UI.validationReviewHighlightedFields', $orderedErrors);
            }

            $email = trim((string) $this->request->getPost('email'));
            if ($email === '') {
                $email = null;
            }

            $phone = ($validationData['phone'] ?? '') === '' ? null : (string) $validationData['phone'];
            $confirmation = $validationData['confirm_shared_phone'] ?? null;
            $confirmed = is_string($confirmation) && SettingsService::normalizeToLatinDigits($confirmation) === $phone;
            $errors = [];
            if ($this->patientModel->emailExistsInClinic($email, (int) $clinicId)) {
                $errors['email'] = lang('UI.patientEmailInClinic');
            } elseif (($attempt !== null || ($validationData['review_phone'] ?? null) === '1')
                && $phone !== null && !$confirmed
                && $this->hasPermission('patients', 'view')
                && $this->patientModel->activePhoneInClinic((int) $clinicId, $phone)) {
                $errors['confirm_shared_phone'] = lang('Studio.phoneAlreadyUsed');
            }
            if ($errors) {
                if (!$db->transRollback() || (int) $db->transDepth !== 0) {
                    $rollbackFailed = true;
                    throw new \RuntimeException('Unable to confirm patient transaction rollback.');
                }
                $transStarted = false; $errors = $this->orderPatientValidationErrors($errors, false);
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON(['success' => false, 'message' => 'Validation failed', 'errors' => $errors]);
                }
                return $this->retryRegistration(isset($errors['email']) ? 'UI.patientEmailInClinic' : null, $errors);
            }

            $currentUser = $this->getCurrentUser();
            $currentUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : null);

            $boolField = static function ($value): int {
                return in_array($value, ['1', 1, true, 'true', 'on', 'yes'], true) ? 1 : 0;
            };
            $textField = static function ($value): ?string {
                $value = trim((string) $value);
                return $value === '' ? null : $value;
            };

            $alertHasAllergies = $boolField($this->request->getPost('alert_has_allergies'));
            $alertTakingMeds = $boolField($this->request->getPost('alert_taking_medications'));
            $alertBloodThinners = $boolField($this->request->getPost('alert_blood_thinners'));
            $alertDiabetes = $boolField($this->request->getPost('alert_diabetes'));
            $alertHighBloodPressure = $boolField($this->request->getPost('alert_high_blood_pressure'));
            $alertHeartCondition = $boolField($this->request->getPost('alert_heart_condition'));
            $alertPregnant = $boolField($this->request->getPost('alert_pregnant'));
            $alertAnesthesiaProblem = $boolField($this->request->getPost('alert_anesthesia_problem'));

            $alertAllergiesDetails = $alertHasAllergies ? $textField($this->request->getPost('alert_allergies_details')) : null;
            $alertMedicationsDetails = $alertTakingMeds ? $textField($this->request->getPost('alert_medications_details')) : null;
            $alertBloodThinnersDetails = $alertBloodThinners ? $textField($this->request->getPost('alert_blood_thinners_details')) : null;
            $alertDiabetesDetails = $alertDiabetes ? $textField($this->request->getPost('alert_diabetes_details')) : null;
            $alertBloodPressureDetails = $alertHighBloodPressure ? $textField($this->request->getPost('alert_blood_pressure_details')) : null;
            $alertHeartConditionDetails = $alertHeartCondition ? $textField($this->request->getPost('alert_heart_condition_details')) : null;
            $alertPregnancyDetails = $alertPregnant ? $textField($this->request->getPost('alert_pregnancy_details')) : null;
            $alertAnesthesiaProblemDetails = $alertAnesthesiaProblem ? $textField($this->request->getPost('alert_anesthesia_problem_details')) : null;

            // Backward-compatible summary text for legacy views that still render medical_history/allergies.
            $legacyMedicalHistoryLines = [];
            if ($alertTakingMeds) {
                $legacyMedicalHistoryLines[] = 'Taking medications' . ($alertMedicationsDetails ? ': ' . $alertMedicationsDetails : '');
            }
            if ($alertBloodThinners) {
                $legacyMedicalHistoryLines[] = 'Taking blood thinners' . ($alertBloodThinnersDetails ? ': ' . $alertBloodThinnersDetails : '');
            }
            if ($alertDiabetes) {
                $legacyMedicalHistoryLines[] = 'Diabetes' . ($alertDiabetesDetails ? ': ' . $alertDiabetesDetails : '');
            }
            if ($alertHighBloodPressure) {
                $legacyMedicalHistoryLines[] = 'High blood pressure' . ($alertBloodPressureDetails ? ': ' . $alertBloodPressureDetails : '');
            }
            if ($alertHeartCondition) {
                $legacyMedicalHistoryLines[] = 'Heart condition / surgery history' . ($alertHeartConditionDetails ? ': ' . $alertHeartConditionDetails : '');
            }
            if ($alertPregnant) {
                $legacyMedicalHistoryLines[] = 'Pregnant / possibly pregnant' . ($alertPregnancyDetails ? ': ' . $alertPregnancyDetails : '');
            }
            if ($alertAnesthesiaProblem) {
                $legacyMedicalHistoryLines[] = 'Local anesthesia / sedation issue' . ($alertAnesthesiaProblemDetails ? ': ' . $alertAnesthesiaProblemDetails : '');
            }

            $legacyMedicalHistory = !empty($legacyMedicalHistoryLines) ? implode("\n", $legacyMedicalHistoryLines) : null;
            $legacyAllergies = $alertHasAllergies ? ($alertAllergiesDetails ?? 'Yes') : null;

            $patientData = [
                'first_name' => $this->request->getPost('first_name'),
                'last_name' => $this->request->getPost('last_name'),
                'email' => $email,
                'phone' => $phone,
                'date_of_birth' => $this->normalizePostedDateOnly('date_of_birth'),
                'gender' => $this->request->getPost('gender') ?: null,
                'city' => $this->request->getPost('city'),
                'medical_history' => $legacyMedicalHistory,
                'allergies' => $legacyAllergies,
                'alert_has_allergies' => $alertHasAllergies,
                'alert_allergies_details' => $alertAllergiesDetails,
                'alert_taking_medications' => $alertTakingMeds,
                'alert_medications_details' => $alertMedicationsDetails,
                'alert_blood_thinners' => $alertBloodThinners,
                'alert_blood_thinners_details' => $alertBloodThinnersDetails,
                'alert_diabetes' => $alertDiabetes,
                'alert_diabetes_details' => $alertDiabetesDetails,
                'alert_high_blood_pressure' => $alertHighBloodPressure,
                'alert_blood_pressure_details' => $alertBloodPressureDetails,
                'alert_heart_condition' => $alertHeartCondition,
                'alert_heart_condition_details' => $alertHeartConditionDetails,
                'alert_pregnant' => $alertPregnant,
                'alert_pregnancy_details' => $alertPregnancyDetails,
                'alert_anesthesia_problem' => $alertAnesthesiaProblem,
                'alert_anesthesia_problem_details' => $alertAnesthesiaProblemDetails,
                'insurance_provider' => $this->request->getPost('insurance_provider'),
                'insurance_number' => $this->request->getPost('insurance_number'),
                'notes' => $this->request->getPost('notes'),
                'status' => 'active',
                'created_by' => $currentUserId
            ];

            if ($stage === '1') {
                // No persistent record until scheduling accepts the doctor's and room's availability.
                if (!$db->transRollback() || (int) $db->transDepth !== 0) {
                    $rollbackFailed = true;
                    throw new \RuntimeException('Unable to close intake validation.');
                }
                $transStarted = false;
                $reference = \App\Libraries\BookingPatient::stage($patientData, $confirmed);
                PatientRegistrationKey::consume($attempt);
                return $this->response->setJSON([
                    'success'=>true, 'pending_patient'=>$reference,
                    'registration_key'=>PatientRegistrationKey::issue(), 'csrf_token'=>csrf_hash(),
                ]);
            }

            if ($this->patientModel->insert($patientData)) {
                $patientId = (int) $this->patientModel->getInsertID();
                if ($patientId <= 0 || $db->transStatus() === false) {
                    throw new \RuntimeException('Patient insert could not be confirmed.');
                }

                // Required audit write inside the owned transaction before checked commit
                $auditRecorded = $this->activityLogger->logPatientActivity(
                    'create',
                    $patientId,
                    "New patient '{$patientData['first_name']} {$patientData['last_name']}' registered successfully"
                );
                if (!$auditRecorded || $db->transStatus() === false || (int) $db->transDepth !== 1) {
                    throw new \RuntimeException('Patient creation audit or transaction state invalid.');
                }

                if ($attempt !== null) {
                    // An uncertain commit must not become a fresh insert on retry.
                    PatientRegistrationKey::consume($attempt);
                    $attempts[$attempt] = ['fingerprint' => $fingerprint, 'patient' => null];
                    $attempts = array_slice($attempts, -64, null, true);
                    session()->set('patient_registrations', $attempts);
                }
                $commitAttempted = true;
                if (!$db->transCommit() || $db->transStatus() === false || (int) $db->transDepth !== 0) {
                    $transStarted = (int) $db->transDepth > 0;
                    throw new \RuntimeException('Unable to confirm patient creation commit.');
                }
                $transStarted = false;
                if ($attempt !== null) {
                    $attempts[$attempt]['patient'] = $patientId;
                    session()->set('patient_registrations', $attempts);
                }
                return $this->registrationSaved($patientId);
            } else {
                if (!$db->transRollback() || (int) $db->transDepth !== 0) {
                    $rollbackFailed = true;
                    throw new \RuntimeException('Unable to confirm patient transaction rollback.');
                }
                $transStarted = false;
                $rawErrors = $this->patientModel->errors();
                $errors = is_array($rawErrors) ? $rawErrors : [];
                $errorFields = array_keys($errors);
                log_message('error', 'Patient creation failed: event=PATIENT_CREATE_FAILED fields={fields}', [
                    'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
                ]);
                $safeErrors = $this->orderPatientValidationErrors($this->filterSafeModelValidationErrors($errors), false);
                // Check if this is an AJAX request
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON([
                        'success' => false,
                        'message' => lang('UI.patientSaveFailed'),
                        'db_errors' => $safeErrors
                    ]);
                }
                return $this->retryRegistration('UI.patientSaveFailed', $safeErrors);
            }
        } catch (\Throwable $e) {
            if ($db !== null && $transStarted) {
                try {
                    if (!$db->transRollback() || (int) $db->transDepth !== 0) {
                        $rollbackFailed = true;
                        log_message('error', 'Patient creation rollback failed: event=PATIENT_CREATE_ROLLBACK_FAILED');
                    }
                } catch (\Throwable $rollbackError) {
                    $rollbackFailed = true;
                    log_message('error', 'Patient creation rollback failed: event=PATIENT_CREATE_ROLLBACK_FAILED exception={exception}', [
                        'exception' => get_class($rollbackError),
                    ]);
                }
            }

            // P5-21b: Rethrow PageNotFoundException to preserve 404 concealment
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }

            // Log other errors without raw SQL/payload
            log_message('error', 'Patient creation failed: event=PATIENT_CREATE_EXCEPTION exception={exception}', [
                'exception' => get_class($e),
            ]);

            $outcomeUncertain = $commitAttempted || $rollbackFailed;
            $errorMessage = $outcomeUncertain ? lang('Studio.createUnconfirmed') : lang('UI.patientSaveFailed');

            // Check if this is an AJAX request
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'uncertain' => $outcomeUncertain,
                    'message' => $errorMessage,
                    'csrf_token' => csrf_hash(),
                ]);
            }
            return $this->retryRegistration($outcomeUncertain ? 'Studio.createUnconfirmed' : 'UI.patientSaveFailed');
        }
    }

    public function quotation($id)
    {
        $clinic = (int) session('active_clinic_id');
        if (!$clinic || !has_permission('finance', 'view') || !has_permission('treatments', 'view')) {
            return $this->response->setStatusCode(403)->setBody('');
        }
        $patient = $this->patientModel->select('patient_id, first_name, last_name')->where('clinic_id', $clinic)->find($id);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException();
        }
        $lines = (new \App\Services\ClinicalChargeLineService())->plannedCharges($clinic, (int) $id);
        foreach ($lines as $line) {
            if (!\App\Services\ClinicalChargeLineService::invoiceCurrency([$line])) {
                return $this->response->noCache()->setStatusCode(409)->setBody(esc(lang('Finance.providerCurrencyUnavailable')));
            }
        }
        $zone = (new \App\Services\ClinicSchedulingSettings(\Config\Database::connect()))->timezone($clinic);
        return $this->response->noCache()->setBody(view('treatment/quotation', [
            'today'=>\App\Services\ClinicTemporalPolicyService::now($zone)->format('Y-m-d'),
            'patient'=>$patient, 'lines'=>$lines, 'clinic'=>settings()->getClinicInfo(),
        ]));
    }

    /** Reuse the patient ledger for discovery. Only a locked review can authorize an application. */
    public function applyCredit($id)
    {
        $clinic = (int)session('active_clinic_id');
        $actor = (int)session('user_id');
        $id = \App\Services\ClinicSchedulingSettings::positiveInt($id);
        $db = $this->patientModel->db;
        $access = new \App\Services\PermissionService($db);
        $post = $this->request->is('post');
        if (!$id || !$access->allowsClinicWork($actor, $clinic)
            || !$access->hasPermission($actor, 'finance', 'view') || !$access->hasPermission($actor, 'finance', 'edit')
            || ($post && (!StudioContext::matchesSubmission($this->request)
                || $this->request->getPost('rendered_clinic_id') !== (string)$clinic))) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $patient = $this->patientModel->select('id, patient_id, first_name, last_name')->where('clinic_id', $clinic)->find($id);
        if (!$patient) throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        $this->response->noCache();
        $scope = "credit_{$clinic}_{$actor}_{$id}_" . StudioContext::marker() . '_';
        $service = new \App\Services\ReceiptAllocation($db);
        $return = $this->request->getGet('return_to');
        if (!is_string($return) || !PatientHistoryReturn::isDestination($id, $return)
            || !str_contains($return, '?tab=finances')) $return = "patient/$id?tab=finances";
        $draft = $review = null;
        $message = null;
        $page = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getGet('page'), 100000) ?? 1;
        if ($post) {
            $input = $this->request->getPost();
            $key = $input['key'] ?? null;
            $held = is_string($key) && preg_match('/^[a-f0-9]{32}$/D', $key) ? session()->getTempdata($scope.$key) : null;
            if (($held['expires'] ?? 0) <= time()) return redirect()->to(site_url($return).'#account-credit')->with($scope.'message', 'staleReview');
            $return = $held['return'];
            $page = $held['page'];
            $draft = array_intersect_key($input, $held['draft']);
            if (count($draft) !== count($held['draft']) || !is_array($draft['amounts'] ?? null)
                || array_keys($draft['amounts']) !== array_keys($held['draft']['amounts'])
                || array_filter([...array_values($draft['amounts']), $draft['reason'], $draft['note'], $draft['invoice']],
                    static fn($value) => !is_string($value) || strlen($value) > 1000)) {
                return redirect()->to(site_url($return).'#account-credit')->with($scope.'message', 'staleReview');
            }
            $exact = !isset($input['suggest']) && isset($held['revision']) && ($input['confirm'] ?? null) === '1'
                && $draft['amounts'] === $held['draft']['amounts'] && $draft['reason'] === $held['draft']['reason']
                && $draft['note'] === $held['draft']['note'] && $draft['invoice'] === $held['draft']['invoice'];
            if (!$exact && !empty($held['retry'])) {
                $draft = $held['draft'];
                return view('patient/credit', $held['display'] + compact('patient', 'clinic', 'key', 'draft', 'return')
                    + ['message'=>'creditUncertain', 'retry'=>true]);
            }
            if ($exact) {
                try {
                    $result = $service->applyCredit($clinic, $actor, $id, $held['terms'], $held['revision']);
                    return redirect()->to(site_url($return).'#account-credit')->with($scope.'message', $result['replayed'] ? 'creditReplayed' : 'creditSaved');
                } catch (\App\Services\FinanceSettlementConflict $error) {
                    $message = $service::conflictMessageKey($error->reason);
                    if (in_array($error->reason, ['CREDIT_PERIOD_CLOSED', 'CREDIT_REVIEW_REQUIRED', 'CREDIT_ROLLED_BACK'], true)) {
                        unset($held['revision'], $held['retry']);
                        $held['display']['review'] = null;
                        session()->set($scope.$key, $held);
                        return view('patient/credit', $held['display'] + compact('patient', 'clinic', 'key', 'draft', 'return', 'message'));
                    }
                } catch (\Throwable $error) {
                    // Preserve the original tempdata deadline and key for exact recovery only.
                    session()->set($scope.$key, ['retry'=>true] + $held);
                    return view('patient/credit', $held['display'] + compact('patient', 'clinic', 'key', 'draft', 'return')
                        + ['message'=>'creditUncertain', 'retry'=>true]);
                }
            }
        }
        $today = \App\Services\ClinicWorkflowFormatter::forClinic($db, $clinic)->currentDate();
        $unit = (new \App\Services\FinanceBookedCurrency($db))->reportingUnit($clinic);
        if (!$unit || !$service::correctionsAvailable($db)) {
            return redirect()->to(site_url($return).'#account-credit')->with($scope.'message', $unit ? 'writesDisabled' : 'locked');
        }
        $target = $draft['invoice'] ?? $this->request->getGet('invoice');
        $invoiceId = \App\Services\ClinicSchedulingSettings::positiveInt($target);
        if ($target !== null && !$invoiceId) {
            return redirect()->to(site_url($return).'#account-credit')->with($scope.'message', 'staleReview');
        }
        $sources = $service->availableSources($clinic, $id, $unit, $today);
        $available = array_sum(array_column($sources, 'free'));
        $limited = count($sources) > $service::MAX_LEG_COUNT;
        $sources = array_slice($sources, 0, $service::MAX_LEG_COUNT, true);
        $choices = $service->annotateChoices($clinic, $id, $unit, $today,
            (new \App\Services\FinanceStatementReadService($db))->openInvoices($clinic, $id, $unit, $page, true, $invoiceId));
        $invoices = array_column(array_filter($choices['rows'], static fn($row) => $row['eligible']), null, 'id');
        if ($invoiceId && !isset($invoices[$invoiceId])) {
            return redirect()->to(site_url($return).'#account-credit')->with($scope.'message', 'staleReview');
        }
        $page = $choices['page'];
        $pages = $choices['pages'];
        $key = bin2hex(random_bytes(16));
        $terms = null;
        if ($sources && $invoices) {
            $invoiceId ??= array_key_first($invoices);
            $due = \App\Services\InvoiceCorrectionMoney::nonNegative($invoices[$invoiceId]['due']);
            if ($draft && array_diff_key($draft['amounts'], $sources)) {
                return redirect()->to(site_url($return).'#account-credit')->with($scope.'message', 'staleReview');
            }
            if (!$draft || ($input['suggest'] ?? null) === '1') {
                $draft ??= ['invoice'=>(string)$invoiceId, 'reason'=>lang('ReceiptLink.creditReason'), 'note'=>''];
                $draft['amounts'] = $service::suggestedAmounts($sources, $due);
            }
            $draft['amounts'] = array_replace(array_fill_keys(array_keys($sources), ''), $draft['amounts']);
            $splits = [];
            foreach ($draft['amounts'] as $source=>$amount) {
                if (trim($amount) !== '') $splits[] = ['receipt'=>$source, 'amount'=>$amount];
            }
            $terms = compact('key', 'unit', 'splits') + array_diff_key($draft, ['amounts'=>true]);
            if (!$message) {
                try {
                    $review = $service->applyCredit($clinic, $actor, $id, $terms);
                    if ($review['date'] !== $today || $review['change']['number'] !== $invoices[$draft['invoice']]['number']
                        || $review['change']['before'] !== $invoices[$draft['invoice']]['due']
                        || array_slice($review['identity'], 0, 3) !== [$patient['patient_id'], $patient['first_name'], $patient['last_name']]) {
                        throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_STALE');
                    }
                    foreach ($review['sources'] as $source=>$proof) {
                        if ($proof['number'] !== $sources[$source]['number'] || $proof['original_receipt_date'] !== $sources[$source]['date']
                            || $proof['available_before'] !== \App\Services\InvoiceCorrectionMoney::decimal($sources[$source]['free'])) {
                            throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_STALE');
                        }
                    }
                } catch (\App\Services\FinanceSettlementConflict $error) {
                    $review = null;
                    $message = $service::conflictMessageKey($error->reason);
                } catch (\Throwable $error) {
                    $review = null;
                    $message = 'locked';
                }
            }
        } else {
            $message ??= 'noEligibleActions';
        }
        $title = lang('ReceiptLink.applyCredit');
        $display = compact('title', 'unit', 'sources', 'invoices', 'review', 'page', 'pages', 'available', 'limited');
        if ($terms) session()->setTempdata($scope.$key, compact('terms', 'draft', 'return', 'page', 'display')
            + ['revision'=>$review['current'] ?? null, 'expires'=>time() + 600], 600);
        return view('patient/credit', $display + compact('patient', 'clinic', 'key', 'draft', 'return', 'message', 'post'));
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $patient = $this->patientModel
            ->select('patients.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('users', 'users.id = patients.created_by', 'left')
            ->where('patients.clinic_id', $clinicId)
            ->where('patients.id', $id)
            ->first();

        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $documents = $this->planGuard->patientDocumentOptions((int) $clinicId);
        $attachmentsEnabled = $documents['attachments'];
        $contractsEnabled = $documents['contracts'];
        $storageLimitGb = $documents['storage_gb'];
        $maxAttachmentMb = $documents['attachments_max_file_mb'];
        $attachments = [];
        $storageUsageBytes = 0;
        $contracts = [];

        if ((int) $maxAttachmentMb === -1) {
            $maxAttachmentMb = null;
        } elseif (!is_numeric($maxAttachmentMb) || (int) $maxAttachmentMb <= 0) {
            $maxAttachmentMb = 5;
        }

        if ($attachmentsEnabled) {
            $attachments = $this->attachmentModel
                ->select(implode(', ', \App\Libraries\PatientAttachmentReview::FIELDS))
                ->where('clinic_id', $clinicId)
                ->where('entity_type', 'patient')
                ->where('entity_id', $id)
                ->where('purpose', 'attachment')
                ->orderBy('created_at', 'DESC')
                ->findAll();
            $attachments = array_map(\App\Libraries\PatientAttachmentReview::forWorkspace(...), $attachments);

            if ($storageLimitGb > 0) {
                $storageUsageBytes = $this->attachmentModel->getTotalSizeByClinic($clinicId);
            }
        }

        // Resolve exact links against this clinic and patient's existing list. A stale selection
        // must never fall through to another image, even if it has the same category.
        $latestImagingAttachment = PatientAttachmentCatalog::latestImage($attachments);
        $requestedAttachment = $attachmentsEnabled && $this->request->getGet('tab') === 'attachments'
            ? $this->request->getGet('attachment_id') : null;
        $selectedAttachment = null;
        if (is_string($requestedAttachment) && ctype_digit($requestedAttachment)) {
            foreach ($attachments as $file) {
                if ((string) $file['id'] === $requestedAttachment) {
                    $selectedAttachment = $file;
                    break;
                }
            }
        }

        $odontogramSnapshots = $this->buildPatientOdontogramSnapshots($clinicId, (int) $id, 6);

        if ($contractsEnabled) {
            $contracts = $this->contractModel->patientHistory((int) $clinicId, (int) $id);
        }

        // Bounded candidate batches preserve explicit continuation, including sparse searches.
        $historyRef = $this->request->getGet('history_ref');
        $tab = $this->request->getGet('tab');
        $search = $this->request->getGet('history_q');
        $start = $this->request->getGet('history_start');
        $end = $this->request->getGet('history_end');
        $encoded = $this->request->getGet('ledger_query');

        // A newly submitted search replaces the whole selection, including its cursor.
        if ($search !== null || $start !== null || $end !== null || $encoded !== null) {
            $historyRef = null;
        }
        $savedHistory = PatientHistoryReturn::restore(session(), (int) $id, $historyRef);
        $historyExpired = $historyRef !== null && $savedHistory === null;

        // Older finance return paths encoded non-ASCII search terms. Apply the same
        // validation as for direct input and the scoped filter reference.
        if ($search === null && $tab === 'finances' && is_string($encoded)
            && preg_match('/^(?:[a-f0-9]{2}){1,800}$/D', $encoded)) {
            $search = hex2bin($encoded);
        }
        try {
            $historyQuery = self::historyQuery([
                'q' => $search ?? $savedHistory['q'] ?? null,
                'start' => $start ?? $savedHistory['start'] ?? null,
                'end' => $end ?? $savedHistory['end'] ?? null,
                'tab' => $tab,
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->response->setStatusCode(400)->setBody($e->getMessage());
        }

        $historyCursor = $historyExpired ? null : $this->request->getGet('history_before');
        if ($historyCursor !== null) {
            if (!is_string($historyCursor) || strlen($historyCursor) > 512 || !preg_match('/^[a-zA-Z0-9_-]+$/D', $historyCursor)
                || !in_array($historyQuery['tab'], ['timeline', 'examinations', 'appointments', 'treatments'], true)) {
                return $this->response->setStatusCode(400)->setBody('Invalid history cursor.');
            }
            $decoded = base64_decode(strtr($historyCursor, '-_', '+/'), true);
            $historyQuery['before'] = $decoded === false ? null : json_decode($decoded, true);
            if (!is_array($historyQuery['before'])) {
                return $this->response->setStatusCode(400)->setBody('Invalid history cursor.');
            }
        } elseif (($savedHistory['tab'] ?? null) === $historyQuery['tab']) {
            // A resident timeline shares the filters, never another tab's continuation.
            $historyQuery['before'] = $savedHistory['before'];
        }
        $historyDb = \Config\Database::connect();
        $permissions = new \App\Services\PermissionService($historyDb);
        $ledgerActor = (int) ($this->getCurrentUser()->id ?? 0);
        $access = $permissions->readPermissions($ledgerActor, [
            'remove'=>['patients','delete'], 'edit'=>['finance','edit'],
            'finance'=>['finance','view'], 'balance'=>['finance','patient_balance'], 'bill'=>['finance','create'], 'treat'=>['treatments','create'],
            'examine'=>['examinations','create'], 'book'=>['appointments','create'],
        ], patientFinance: true);
        $canViewFinance = $access['finance'];
        $canCreateFinance = $access['bill'];
        $financeRetry = $canCreateFinance
            ? FormRetry::take(session(), 'patient/' . (int) $id . '/finance', $this->request->getGet('retry'))
            : null;
        $canCreateTreatment = $access['treat'];
        $canChooseDoctor = $canCreateTreatment || $access['examine'];
        $booking = $access['book']
            ? \App\Services\ProviderDirectoryService::bookingContextForView((int) $clinicId) : null;
        // Booking and clinical entry use the same active roster. A room lookup failure
        // should not disable clinical entry when the roster itself is available.
        $doctors = !empty($booking['schema_ready']) ? $booking['providers'] : null;
        if ($canChooseDoctor && $doctors === null) {
            $doctors = (new \App\Services\ProviderDirectoryService())->listForClinic((int) $clinicId);
        }
        $drawerDraft = $canCreateTreatment ? \App\Services\TreatmentStock::drawerDraft((int) $id) : [];
        $teamEarnings = $canViewFinance && ($access['teamView'] ?? $permissions->maySeeTeamEarnings($ledgerActor));
        $historyService = new \App\Services\PatientWorkspaceHistoryService($historyDb, $canViewFinance, $teamEarnings);
        $historyLimit = 100;
        $ledgerLoaded = $canViewFinance && $historyQuery['tab'] === 'finances';
        $historyPages = [];
        try {
            foreach (['timeline' => null, 'examinations' => 'examination', 'appointments' => 'appointment', 'treatments' => 'treatment'] as $section => $type) {
                // The ledger has its own chronology. Load clinical pages when their tab opens.
                if ($ledgerLoaded) break;
                // A complete timeline already contains each section in its canonical order.
                if ($type !== null && $historyQuery['before'] === null && $historyPages['timeline']['next'] === null) {
                    $historyPages[$section] = [
                        'items' => array_values(array_filter($historyPages['timeline']['items'],
                            static fn(array $event): bool => $event['event_type'] === $type)),
                        'next' => null,
                    ];
                    continue;
                }
                // A partial timeline cannot supply an independent table page.
                // Keep its chronology and hydrate only the requested table alongside it.
                if ($type !== null && $historyQuery['tab'] !== $section) {
                    continue;
                }
                $historyPages[$section] = $historyService->keys(
                    (int) $clinicId, (int) $id, $historyLimit,
                    $historyQuery['tab'] === $section ? $historyQuery['before'] : null,
                    $contractsEnabled, $attachmentsEnabled,
                    PatientAttachmentCatalog::options()['Dental Imaging'] ?? [], $type
                );
            }
            $historyRows = $historyService->workspaceRows((int) $clinicId, (int) $id, $historyPages);
        } catch (\InvalidArgumentException $e) {
            return $this->response->setStatusCode(400)->setBody('Invalid history selection.');
        }
        $examinations = $historyRows['examinations']['examinations'] ?? [];
        $appointments = $historyRows['appointments']['appointments'] ?? [];
        $treatments = $historyRows['treatments']['treatments'] ?? [];
        $clinicTimezone = (new \App\Services\ClinicSchedulingSettings($historyDb))->timezone((int) $clinicId);
        $clinicNow = \App\Services\ClinicTemporalPolicyService::now($clinicTimezone);
        $clinicToday = $clinicNow->format('Y-m-d');
        $clinicNowTime = $clinicNow->format('H:i:s');
        $completeTimeline = !$ledgerLoaded && $historyQuery['before'] === null && $historyPages['timeline']['next'] === null;
        $historySummary = $historyService->summary((int) $clinicId, (int) $id, $clinicToday, $clinicNowTime,
            false, $completeTimeline ? $historyRows['timeline'] : null);
        $historySummary['clinic_today'] = $clinicToday;
        $historySummary['clinic_now_time'] = $clinicNowTime;
        $historyDates = [];
        foreach (array_merge($appointments, $historyRows['timeline']['appointments'] ?? []) as $historyAppointment) {
            if (\App\Services\ClinicSchedulingSettings::validDate($historyAppointment['appointment_date'] ?? null)) {
                $historyDates[] = $historyAppointment['appointment_date'];
            }
        }
        $historySameDay = [];
        foreach (array_chunk(array_values(array_unique($historyDates)), 100) as $dates) {
            $historySameDay += $historyService->sameDay((int) $clinicId, (int) $id, $dates);
        }

        $ledgerPage = max(1, (int) $this->request->getGet('ledger_page'));
        $ledgerSort = (int) ($this->request->getGet('ledger_sort') ?? 0);
        $ledgerDirection = $this->request->getGet('ledger_dir') === 'asc' ? 'asc' : 'desc';
        $balanceOnly = !$canViewFinance && $access['balance'];
        $readBalance = $balanceOnly && $this->request->getGet('balance') === '1';
        $moneyTrail = [];
        if ($readBalance) {
            $moneyTrail = (new MoneyTrailService($historyDb))->forPatient((int)$clinicId, (int)$id, true);
        } elseif ($canViewFinance) {
            $trail = new MoneyTrailService($historyDb, $teamEarnings);
            $moneyTrail = $ledgerLoaded ? $trail->forPatient((int) $clinicId, (int) $id)
                : $trail->forPatientTimeline((int) $clinicId, (int) $id, $historyPages['timeline']['items'], $completeTimeline);
        }
        // Reuse the canonical projected rows instead of loading/projecting invoices twice.
        // The finance tab retains its existing COGS exclusion and date ordering.
        $finances = MoneyTrailService::patientFinanceRows($moneyTrail);
        $directIds = array_fill_keys(array_column(array_filter($finances,
            static fn(array $row): bool => !empty($row['standalone_receipt'])
        ), 'id'), true);
        $invoiceIds = array_fill_keys(array_column(array_filter($finances,
            static fn(array $row): bool => ($row['transaction_type'] ?? '') === 'invoice'
        ), 'id'), true);
        $financeSettlements = array_filter($moneyTrail['payment_rows'] ?? [],
            static fn(array $row): bool => isset($invoiceIds[$row['finance_id']])
                || (isset($directIds[$row['finance_id']]) && in_array($row['type'] ?? '', ['void', 'refund'], true))
        );

        $patientAccount = null;
        $receiptRestrictions = [];
        if ($canViewFinance && !$ledgerLoaded) {
            $positions = (new \App\Services\FinanceObligationReadService($historyDb))
                ->patientPositions((int) $clinicId, (int) $id);
            $patientAccount = \App\Services\FinanceDocumentSummary::invoiceShortcuts(
                $positions, (string) settings()->get('currency', 'ILS'), $clinicToday, $finances
            );
        } elseif ($ledgerLoaded || $readBalance) {
            $positions = (new \App\Services\FinanceObligationReadService($historyDb))
                ->patientPositions((int) $clinicId, (int) $id, array_keys($invoiceIds));
            $receipts = new \App\Services\ReceiptAllocation($historyDb);
            [$receiptCredits, $receiptRestrictions, $paymentsByFinance] = $receipts->patientCreditState(
                (int)$clinicId, $finances, $clinicToday, $moneyTrail['payment_rows'] ?? []);
            $patientAccount = \App\Services\FinanceDocumentSummary::patientAccount(
                $finances, $financeSettlements, $positions, (string) settings()->get('currency', 'ILS'), $clinicToday, $receiptCredits
            );
            if ($ledgerLoaded && $financeSettlements
                && !session('global_mode') && $access['edit']) {
                $invoices = array_filter($finances, static fn(array $row): bool =>
                    isset($invoiceIds[$row['id']], $paymentsByFinance[$row['id']]));
                $financeBooking = new \App\Services\FinanceBookedCurrency($historyDb);
                foreach (array_chunk($invoices, 500) as $batch) {
                    $compatible = $financeBooking->compatibleActions(
                        (int) $clinicId, $batch, (string) settings()->get('currency', 'ILS'), $paymentsByFinance
                    );
                    foreach ($compatible as $invoiceId => $verified) {
                        if (isset($patientAccount['invoices'][$invoiceId])) {
                            $patientAccount['invoices'][$invoiceId]['booking_compatible'] = $verified;
                            if ($verified && isset($positions[$invoiceId]) && $patientAccount['invoices'][$invoiceId]['due'] !== null) {
                                $patientAccount['invoices'][$invoiceId]['reversible'] = \App\Services\FinanceObligationReadService::reversiblePayments(
                                    $positions[$invoiceId], $paymentsByFinance[$invoiceId]
                                );
                            }
                        }
                    }
                }
            }
        }

        $odontogram = $this->odontogramModel->getOdontogramByPatient($id);
        $chartInvalid = !\App\Services\ChartEvidence::valid($odontogram);
        if ($chartInvalid) {
            $odontogram = [];
        }
        $whatsAppIdentity = $this->patientWhatsAppModel->findByPatient((int) $clinicId, (int) $id);
        if ($canViewFinance && $access['edit'] && !empty($patientAccount['eligible']) && (!$financeRetry || $ledgerLoaded)) {
            $receipts ??= new \App\Services\ReceiptAllocation($historyDb);
            $ledger = $ledgerLoaded ? [$finances, $receiptCredits] : null;
            if (isset($moneyTrail['receipt_children'])) {
                $ledger = ['documents'=>$finances, 'children'=>$moneyTrail['receipt_children']];
            }
            $targets = $ledgerLoaded ? [] : null;
            $offer = $receipts->creditOffer((int)$clinicId, (int)$id,
                array_keys($patientAccount['eligible']), $ledger, positions: $positions, allocationTargets: $targets);
            if (!$financeRetry) $patientAccount['credit_offer'] = $offer;
            if ($ledgerLoaded) $patientAccount['allocation_targets'] = $targets;
        }
        unset($moneyTrail['receipt_children']);
        $data = [
            'title' => 'Patient Details - ' . $patient['first_name'] . ' ' . $patient['last_name'],
            'clinic_today' => $clinicToday,
            'patient' => $patient,
            'removal_revision' => $access['remove']
                ? (new ParentRemovalReview($this->patientModel->db))->details('patients', $patient) : null,
            'workspace_history' => ['limit' => $historyLimit, 'query' => $historyQuery, 'pages' => $historyPages, 'rows' => $historyRows, 'summary' => $historySummary, 'same_day' => $historySameDay],
            'examinations' => $examinations,
            'appointments' => $appointments,
            'balance_only' => $balanceOnly,
            'balance_summary' => $readBalance ? array_intersect_key($patientAccount, ['net_cents'=>true,'unit'=>true]) : null,
            'finances' => $canViewFinance ? $finances : [],
            'finance_settlements' => $canViewFinance ? $financeSettlements : [],
            'canAllocateProvider' => $canCreateFinance && ($access['teamCreate'] ?? $permissions->maySeeTeamEarnings($ledgerActor, 'create')),
            'commission_review' => $canCreateFinance && (new \App\Services\ProviderEarnings($historyDb))->enabled(),
            'receipt_corrections_enabled' => $canViewFinance && \App\Services\ReceiptAllocation::correctionsAvailable($historyDb),
            'receipt_restrictions' => $canViewFinance ? $receiptRestrictions : [],
            'invoice_corrections' => $ledgerLoaded && $canCreateFinance && $finances
                && config('InvoiceCorrections')->enabled && config('InvoiceCorrections')->documentMode === 'operational'
                && (new \App\Services\InvoiceCorrectionService($historyDb))->supportsSchema(),
            'credit_message' => $ledgerLoaded ? session()->getFlashdata("credit_{$clinicId}_{$ledgerActor}_{$id}_" . StudioContext::marker() . '_message') : null,
            'correction_actor' => $ledgerActor,
            'correction_extended' => $ledgerLoaded && $access['edit'] && $finances
                && ($access['correctOthers'] ?? \App\Services\ReceiptReplacement::mayCorrectOthers($permissions, $ledgerActor)),
            'patient_account' => $canViewFinance ? $patientAccount : null,
            'defer_ledger' => !$ledgerLoaded,
            'ledger_page' => $ledgerPage,
            'ledger_sort' => $ledgerSort >= 0 && $ledgerSort <= 6 ? $ledgerSort : 0,
            'ledger_dir' => $ledgerDirection,
            'money_trail' => $canViewFinance ? $moneyTrail : [],
            'chart_invalid' => $chartInvalid,
            'odontogram' => $odontogram,
            'odontogram_stats' => $this->odontogramModel->buildStatsFromRows($odontogram),
            'treatments' => $treatments,
            'prescriptions' => $this->prescriptionModel->getPrescriptionsByPatient($id),
            'attachments_enabled' => $attachmentsEnabled,
            'attachments' => $attachments,
            'attachment_result' => $attachmentsEnabled && $historyQuery['tab'] === 'attachments'
                ? $this->takeAttachmentResult((int) $id) : null,
            'attachments_storage_usage_bytes' => $storageUsageBytes,
            'attachments_storage_limit_gb' => $storageLimitGb,
            'attachments_max_file_mb' => $maxAttachmentMb,
            'attachment_category_options' => PatientAttachmentCatalog::options(),
            'booking_context' => $booking,
            'treatingDoctors' => $canChooseDoctor ? $doctors : [],
            'patient_command_treatment_types' => $canCreateTreatment ? TreatmentCatalog::forSelection() : [],
            'patient_command_base_currency' => settings()->get('currency', 'ILS'),
            'patient_command_currency_options' => ['ILS', 'USD', 'JOD', 'EUR', 'GBP'],
            'patient_treatment_draft' => $drawerDraft,
            'financeRetry' => $financeRetry,
            'languageRetry' => $financeRetry['languageRetry'] ?? null,
            'patient_command_inventory_items' => \App\Services\TreatmentStock::selected((int) $clinicId, $drawerDraft['usage_items'] ?? []),
            'patient_command_clinic_providers' => ($canCreateTreatment || $canCreateFinance) ? (new ClinicUserModel())->getActiveUserDirectoryByClinic((int) $clinicId, $doctors) : [],
            'patient_command_clinical_charge_lines' => ($canViewFinance && $canCreateFinance) ? (new \App\Services\ClinicalChargeLineService())->getInvoiceableForPatient((int) $clinicId, (int) $id) : [],
            'patient_command_liquidity_account_options' => $canCreateFinance ? $this->getPatientCommandLiquidityAccountOptions() : [],
            'latest_imaging_attachment' => $latestImagingAttachment,
            'latest_imaging_preview_src' => $this->imagePreviewUrl($latestImagingAttachment),
            'attachment_requested' => $requestedAttachment !== null,
            'selected_attachment' => $selectedAttachment,
            'selected_attachment_preview_src' => $this->imagePreviewUrl($selectedAttachment),
            'contracts_enabled' => $contractsEnabled,
            'contracts' => $contracts,
            'odontogram_snapshots' => $odontogramSnapshots,
            'patient_whatsapp' => $whatsAppIdentity,
            'patient_whatsapp_optout' => $this->whatsAppOptoutModel->blocksRecipient(
                (int) $clinicId,
                (int) $id,
                $whatsAppIdentity ?? []
            ),
            'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'patients')
                ?? $this->sanitizeInternalReturnTo(
                $this->request->getGet('return_to'),
                ['patient', 'patients', 'dashboard', 'appointment', 'appointments', 'examination', 'examinations']
            ),
            'loadSelect2' => true,
        ];

        $data['workspace_history'] += PatientHistoryReturn::remember(session(), (int) $id, $historyQuery) + [
            'resumed' => $savedHistory !== null,
            'expired' => $historyExpired,
            // A draft only repopulates controls. It never selects records or changes pagination.
            'ledger_draft' => $canViewFinance && $historyQuery['tab'] === 'finances'
                ? PatientHistoryReturn::restoreLedgerDraft(session(), (int) $id, $this->request->getGet('ledger_draft'))
                : null,
        ];

        // Inactivity alone is not evidence that this workflow archived the file.
        if (($patient['status'] ?? null) === 'inactive' && has_permission('patients', 'edit')
            && $access['remove'] && $this->archivedHere((int) $clinicId, (int) $id)) {
            $reviews = (new ParentRemovalReview($this->patientModel->db))->patientDirectory([$patient]);
            $data['restore_revision'] = $reviews[(int) $id] ?? null;
        }
        return $this->view('patient/show', $data);
    }

    public function imaging($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $patient = $this->patientModel
            ->select('patients.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('users', 'users.id = patients.created_by', 'left')
            ->where('patients.clinic_id', $clinicId)
            ->find($id);

        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $returnTo = $this->sanitizeInternalReturnTo(
            $this->request->getGet('return_to'),
            ['patient', 'patients', 'dashboard', 'examination', 'examinations', 'appointment', 'appointments']
        );

        $target = base_url('patient/' . $id);
        $query = ['tab' => 'attachments'];
        if (!empty($returnTo)) {
            $query['return_to'] = $returnTo;
        }

        return redirect()->to($target . '?' . http_build_query($query));
    }

    public function odontogramVersions($id, $snapshotId = null)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $patient = $this->patientModel
            ->select('patients.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('users', 'users.id = patients.created_by', 'left')
            ->where('patients.clinic_id', $clinicId)
            ->find($id);

        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $snapshots = $this->buildPatientOdontogramSnapshots((int) $clinicId, (int) $id, null);
        $selectedSnapshot = null;
        $selectedSnapshotId = is_numeric($snapshotId) ? (int) $snapshotId : 0;

        if ($selectedSnapshotId > 0) {
            foreach ($snapshots as $snapshot) {
                if ((int) ($snapshot['id'] ?? 0) === $selectedSnapshotId) {
                    $selectedSnapshot = $snapshot;
                    break;
                }
            }

            if (!$selectedSnapshot) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException('Odontogram snapshot not found');
            }
        } elseif (!empty($snapshots)) {
            $selectedSnapshot = $snapshots[0];
        }

        $data = [
            'title' => 'Odontogram Versions - ' . $patient['first_name'] . ' ' . $patient['last_name'],
            'patient' => $patient,
            'odontogram_snapshots' => $snapshots,
            'selected_snapshot' => $selectedSnapshot,
            'return_to' => $this->sanitizeInternalReturnTo(
                $this->request->getGet('return_to'),
                ['patient', 'patients', 'odontogram', 'examination', 'examinations', 'contracts']
            ) ?: ('patient/' . $id),
        ];

        return $this->view('patient/odontogram_versions', $data);
    }

    public function saveWhatsAppIdentity($patientId)
    {
        if (!$this->request->isAJAX()) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Invalid request.',
            ]);
        }

        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'TENANT_CONTEXT_REQUIRED',
            ]);
        }

        $patientId = (int) $patientId;
        $patient = $this->patientModel->findByClinic($clinicId, $patientId);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $input = $this->request->getPost('wa_number');
        $waNumber = is_string($input) ? PatientWhatsAppContact::normalize($input) : null;

        if ($waNumber === null) {
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('UI.patientWaInvalid'),
            ]);
        }

        try {
            $saved = (new PatientWhatsAppContact(\Config\Database::connect()))->save(
                $clinicId, $patientId, $waNumber, $this->reviewedRecordRevision()
            );
        } catch (\App\Services\ClinicalRecordChanged) {
            return $this->clinicalCommandFailure('patient/'.$patientId);
        } catch (\App\Services\PatientWriteUnconfirmed) {
            return $this->clinicalCommandFailure('patient/'.$patientId, 503, 'commandUnknown');
        } catch (\Throwable) {
            log_message('error', 'Patient WhatsApp contact update failed.');
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('UI.patientWaSaveError'),
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => lang('UI.patientWaSaved'),
        ] + $saved);
    }

    /** Older clients without a marker retain the route and record checks. */
    private function stalePatientForm(): bool
    {
        $context = $this->request->getPost('rendered_context');
        return $context !== null && $context !== StudioContext::marker();
    }

    public function uploadAttachment($patientId)
    {
        if ($this->stalePatientForm()) {
            return redirect()->to(base_url('dashboard'))->with('error', lang('Studio.contextChanged'));
        }
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $patient = $this->patientModel->findByClinic($clinicId, $patientId);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $this->planGuard->assertFeature($clinicId, 'attachments.enabled', [
            'entity_type' => 'patient',
            'entity_id' => $patientId
        ]);

        $files = $this->request->getFileMultiple('attachment');
        if (empty($files)) {
            $single = $this->request->getFile('attachment');
            $files = $single ? [$single] : [];
        }

        if (empty($files)) {
            return $this->attachmentResult($patientId, lang('UI.patientUploadMissing'), 400);
        }

        $totalSize = 0;
        foreach ($files as $file) {
            if (!$file || !$file->isValid()) {
                $missing = !$file || $file->getError() === UPLOAD_ERR_NO_FILE;
                return $this->attachmentResult($patientId, lang($missing ? 'UI.patientUploadMissing' : 'UI.patientUploadInvalid'), 400);
            }
            $validation = $this->validateAttachmentFile($file, $clinicId);
            if (!$validation['ok']) {
                return $this->attachmentResult($patientId, $validation['message'], 400);
            }
            $totalSize += (int) $file->getSize();
        }

        $this->planGuard->assertQuota($clinicId, 'storage_gb', $totalSize, [
            'entity_type' => 'patient',
            'entity_id' => $patientId,
        ]);

        $category = trim((string) $this->request->getPost('category'));
        $notes = trim((string) $this->request->getPost('notes'));

        $owned = [];
        $attachmentIds = [];
        try {
            $count = \App\Services\PatientWriteLock::run($this->patientModel->db, (int) $clinicId, (int) $patientId,
                function () use ($files, $patient, $clinicId, $patientId, $category, $notes, &$owned, &$attachmentIds) {
                    foreach ($files as $file) {
                        $archiveName = $this->generateAttachmentArchiveName($patient, (int) $clinicId, $category ?: null, $file);
                        $attachment = $this->storageService->storeInTransaction($this->patientModel->db, $file, $clinicId, 'patient', $patientId, 'attachment', [
                            'display_name' => $archiveName,
                            'onMoved' => static function (string $path, \Closure $cleanup) use (&$owned) {
                                $owned[] = $cleanup;
                            },
                        ]);
                        $attachmentIds[] = (int) $attachment['id'];
                        if (($category !== '' || $notes !== '') && !$this->attachmentModel->where('clinic_id', $clinicId)
                            ->update($attachment['id'], ['category' => $category ?: null, 'notes' => $notes ?: null])) {
                            return false;
                        }
                        if (!$this->activityLogger->logPatientActivity(
                            'attachment_upload', $patientId, "Attachment '{$attachment['original_name']}' uploaded"
                        )) {
                            return false;
                        }
                    }
                    return count($files);
                },
                static function () use (&$owned) {
                    foreach ($owned as $cleanup) {
                        $cleanup();
                    }
                }
            );
        } catch (\App\Services\PatientWriteUnconfirmed $e) {
            $reference = bin2hex(random_bytes(12));
            log_message('error', 'PATIENT_UPLOAD_UNCONFIRMED reference={reference} attachments={attachments}', [
                'reference' => $reference, 'attachments' => implode(',', $attachmentIds),
            ]);
            return $this->attachmentResult($patientId, lang('UI.patientUploadUnconfirmed', [$reference]), 409);
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }

            log_message('error', 'Patient attachment upload failed: event=PATIENT_ATTACHMENT_UPLOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->attachmentResult($patientId, lang('UI.patientUploadFailed'), 400);
        }

        $message = $count === 1 ? lang('UI.patientUploadSucceeded') : lang('UI.patientUploadsSucceeded', [$count]);
        return $this->attachmentResult($patientId, $message);
    }

    public function deleteAttachment($patientId, $attachmentId)
    {
        if ($this->stalePatientForm()) {
            return redirect()->to(base_url('dashboard'))->with('error', lang('Studio.contextChanged'));
        }
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $patient = $this->patientModel->findByClinic($clinicId, $patientId);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $this->planGuard->assertFeature($clinicId, 'attachments.enabled', [
            'entity_type' => 'patient',
            'entity_id' => $patientId
        ]);

        $reviewed = $this->reviewedRecordRevision();
        $db = $this->patientModel->db;
        try {
            \App\Services\PatientWriteLock::run($db, $clinicId, $patientId,
                function () use ($db, $clinicId, $patientId, $attachmentId, $reviewed) {
                    $name = $this->storageService->retirePatientAttachment(
                        $db, $clinicId, $patientId, $attachmentId, $reviewed
                    );
                    return $this->activityLogger->logPatientActivity(
                        'attachment_delete', $patientId, "Attachment '{$name}' deleted"
                    );
                }
            );
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            throw $e;
        } catch (RecordChanged) {
            return $this->attachmentResult($patientId, lang('Studio.recordNeedsReview'), 409);
        } catch (\Throwable $e) {
            log_message('error', 'Patient attachment removal unconfirmed: {exception}', ['exception' => get_class($e)]);
            return $this->attachmentResult($patientId, lang('UI.attachmentCheckFiles'), 409);
        }

        return $this->attachmentResult($patientId, lang('UI.attachmentDeleted'));
    }

    private function validateAttachmentFile($file, int $clinicId): array
    {
        $allowedExts = ['pdf', 'jpg', 'jpeg', 'png', 'docx', 'xlsx', 'zip'];
        $allowedMimes = [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'application/x-zip-compressed'
        ];

        $extension = strtolower((string) $file->getExtension());
        if (!in_array($extension, $allowedExts, true)) {
            return ['ok' => false, 'message' => lang('UI.patientUploadType')];
        }

        $mime = (string) $file->getMimeType();
        if (!in_array($mime, $allowedMimes, true)) {
            // Allow docx/xlsx that present as zip
            if (!in_array($extension, ['docx', 'xlsx', 'zip'], true) || !in_array($mime, ['application/zip', 'application/x-zip-compressed'], true)) {
                return ['ok' => false, 'message' => lang('UI.patientUploadType')];
            }
        }

        $limitMb = $this->planGuard->getLimitValue($clinicId, 'attachments_max_file_mb', 5);
        if ((int) $limitMb === -1) {
            return ['ok' => true];
        }

        if (!is_numeric($limitMb) || (int) $limitMb <= 0) {
            $limitMb = 5;
        }

        $maxBytes = (int) $limitMb * 1024 * 1024;
        $size = (int) $file->getSize();
        if ($size > $maxBytes) {
            return ['ok' => false, 'message' => lang('UI.patientUploadTooLarge', [(int) $limitMb])];
        }

        return ['ok' => true];
    }

    private function attachmentResult(int $patientId, string $message, int $status = 200)
    {
        $result = ['success' => $status === 200, 'message' => $message];
        if ($this->request->isAJAX()) {
            return $this->response->setStatusCode($status)->setJSON($result);
        }
        // Only a confirmed rejection is safe to retry. Never keep the file or suggest a replay
        // when commit acknowledgement is missing. Bound metadata to the stored column sizes.
        if ($status === 400) {
            $category = $this->request->getPost('category');
            $notes = $this->request->getPost('notes');
            $result['draft'] = [
                'category' => is_string($category) && mb_strlen($category) <= 50 ? $category : '',
                'notes' => is_string($notes) && strlen($notes) <= 65535 ? $notes : '',
            ];
        }
        $path = 'patient/'.$patientId;
        $token = FormRetry::issue(session(), $path.'/attachments', $result);
        return redirect()->to(base_url($path.'?tab=attachments&file_result='.$token));
    }

    private function takeAttachmentResult(int $patientId): ?array
    {
        $token = $this->request->getGet('file_result');
        if ($token === null || !has_permission('patients', 'edit')) {
            return null;
        }
        try {
            return FormRetry::take(session(), 'patient/'.$patientId.'/attachments', $token, false);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            // Expired, consumed or intended for a different record. Never display that result here.
            return ['success'=>false, 'message'=>lang('UI.attachmentCheckFiles')];
        }
    }

    private function getPatientValidationRules(array $input, ?array $existing = null): array
    {
        $rules = [
            'first_name' => [
                'label' => 'UI.patientFirstName',
                'rules' => 'required|min_length[2]|max_length[50]',
            ],
            'last_name' => [
                'label' => 'UI.patientLastName',
                'rules' => 'required|min_length[2]|max_length[50]',
            ],
            'email' => [
                'label' => 'UI.patientEmail',
                'rules' => 'permit_empty|valid_email',
            ],
            'phone' => [
                'label' => 'UI.patientPhoneNumber',
                'rules' => 'required|regex_match[/^\d{9,15}$/]',
            ],
            'date_of_birth' => [
                'label' => 'UI.patientDateOfBirth',
                'rules' => $this->getClinicDateValidationRule(),
            ],
            'gender' => [
                'label' => 'UI.patientGender',
                'rules' => 'required|in_list[male,female,other]',
            ],
        ];
        if ($existing !== null || (($input['short_intake'] ?? null) === '1' && PatientIntake::available())) {
            foreach (PatientIntake::optionalFields($input, $existing) as $field) {
                $rules[$field]['rules'] = str_replace('required|', 'permit_empty|', $rules[$field]['rules']);
                $this->patientModel->setValidationRule($field, $rules[$field]['rules']);
            }
        }
        return $rules;
    }

    private function getPatientValidationMessages(): array
    {
        return [
            'first_name' => [
                'required' => 'UI.validationRequiredField',
                'min_length' => 'UI.validationMinLengthField',
                'max_length' => 'UI.validationMaxLengthField',
            ],
            'last_name' => [
                'required' => 'UI.validationRequiredField',
                'min_length' => 'UI.validationMinLengthField',
                'max_length' => 'UI.validationMaxLengthField',
            ],
            'email' => [
                'valid_email' => 'UI.validationEmail',
            ],
            'phone' => [
                'required' => 'UI.validationRequiredField',
                'regex_match' => 'UI.patientValidationPhoneFormat',
            ],
            'date_of_birth' => [
                'required' => 'UI.validationRequiredField',
                'valid_date' => 'UI.patientValidationDateOfBirth',
            ],
            'gender' => [
                'required' => 'UI.validationRequiredField',
                'in_list' => 'UI.patientValidationGenderOption',
            ],
        ];
    }

    public function edit($id)
    {
        if ($check = $this->checkPatientContext()) {
            return $check;
        }
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $patient = $this->patientModel->findByClinic($clinicId, $id);
        
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $revision = PatientProfileReview::revision($patient);
        $alertRevision = $this->alertRevision($patient);
        $retry = FormRetry::take(session(), 'patient/' . (int) $id . '/edit', $this->request->getGet('retry'),
            review: static fn(array $retry) => PatientProfileReview::recover($retry, $revision, $alertRevision));
        if (!empty($retry['errors']) && $retry['locale'] !== $this->request->getLocale()) {
            // Rebuild field messages in the new language without repeating a lookup or a save.
            if ($retry['duplicateEmail']) {
                $retry['errors'] = ['email' => lang('UI.patientEmailInClinic')];
            } else {
                $input = $retry['draft'];
                $input['email'] = trim($input['email'] ?? '');
                $this->validateData($input, $this->getPatientValidationRules($input, $patient), $this->getPatientValidationMessages());
                $retry['errors'] = $this->validator->getErrors();
            }
        }
        if (!empty($retry['errors'])) { $retry['errors'] = $this->orderPatientValidationErrors($retry['errors'], true); }
        $data = [
            'record_revision' => $revision,
            'alert_revision' => $alertRevision,
            'retry' => $retry,
            'languageRetry' => $retry['languageRetry'] ?? null,
            'title' => 'Edit Patient - ' . $patient['first_name'] . ' ' . $patient['last_name'],
            'patient' => $patient,
            'return_to' => $this->sanitizeInternalReturnTo(
                $this->request->getGet('return_to'),
                ['patient', 'patients', 'dashboard', 'appointment', 'appointments', 'examination', 'examinations']
            )
        ];

        return $this->view('patient/edit', $data);
    }

    private function archivedHere(int $clinicId, int $id): bool
    {
        try {
            $last = $this->patientModel->db->table('activity_logs')->select('description')
                ->where('clinic_id', $clinicId)->where('entity_type', 'patient')->where('entity_id', $id)
                ->where('action', 'status')->orderBy('id', 'DESC')->limit(1)->get()->getRowArray();
            return in_array($last['description'] ?? null, ['patient.archive.duplicate', 'patient.archive.mistake'], true);
        } catch (\Throwable $error) {
            log_message('error', 'Patient archive review unavailable: {type}', ['type' => get_class($error)]);
            return false;
        }
    }

    /** The existing edit route owns the POST. Keep the stronger removal review
     * and history restrictions for unused files. Never delete or move a record. */
    private function changeFileStatus(int $clinicId, int $id, mixed $action)
    {
        $reason = $this->request->getPost('archive_reason');
        if (!StudioContext::matchesSubmission($this->request) || !$this->hasPermission('patients', 'view')
            || !$this->hasPermission('patients', 'edit') || !$this->hasPermission('patients', 'delete')
            || !in_array($action, ['archive', 'restore'], true)
            || ($action === 'archive' && !in_array($reason, ['duplicate', 'mistake'], true))) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException();
        }

        $path = base_url('patient/' . $id);
        $db = $this->patientModel->db;
        $reviewed = $this->reviewedRecordRevision();
        $write = function (array $row) use ($db, $id, $clinicId, $reviewed, $action, $reason): bool {
            (new ParentRemovalReview($db))->check('patients', $row, $reviewed);
            $archive = $action === 'archive';
            if (($row['status'] ?? null) !== ($archive ? 'active' : 'inactive')) {
                throw new RecordChanged();
            }
            if (!$archive) {
                if (!$this->archivedHere($clinicId, $id)) throw new RecordChanged();
                $this->planGuard->assertQuota($clinicId, 'patients_active_max', 1);
            }
            return $this->patientModel->where('clinic_id', $clinicId)->where('deleted_at', null)
                ->where('status', $row['status'])->update($id, ['status' => $archive ? 'inactive' : 'active'])
                && $db->affectedRows() === 1
                && $this->activityLogger->logPatientActivity('status', $id, $archive ? 'patient.archive.' . $reason : 'patient.restore');
        };

        try {
            if ($action === 'archive') {
                (new \App\Services\FinancialParentDeletionGuard($db))->deletePatient($clinicId, $id, $write);
            } else {
                // PatientWriteLock intentionally excludes inactive rows. Keep the
                // same lock order for the one transition that needs such a row.
                if ($db->transDepth || !$db->transStatus() || !$db->transBegin()) {
                    throw new \RuntimeException();
                }
                try {
                    if (!$db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinicId])->getRowArray()
                        || !($row = $this->patientModel->lockLivePatient($clinicId, $id))) {
                        throw new RecordChanged();
                    }
                    if (!$write($row) || $db->transDepth !== 1 || !$db->transStatus()
                        || !$db->transCommit() || $db->transDepth !== 0 || !$db->transStatus()) {
                        throw new \RuntimeException();
                    }
                } catch (\Throwable $error) {
                    if ($db->transDepth === 1) $db->transRollback();
                    throw $error;
                }
            }
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $denied) {
            throw $denied;
        } catch (RecordChanged | \App\Services\FinancialParentDeletionException $blocked) {
            return redirect()->to($path)->with('error', lang('PatientRecovery.blocked'));
        } catch (\Throwable $error) {
            return redirect()->to($path)->with('error', lang('UI.patientWriteUnconfirmed'));
        }

        return redirect()->to($path)->with('success', lang($action === 'archive'
            ? 'PatientRecovery.archived' : 'PatientRecovery.restored'));
    }

    public function update($id)
    {
        if ($this->stalePatientForm()) {
            return redirect()->to(base_url('dashboard'))->with('error', lang('Studio.contextChanged'));
        }
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $action = $this->request->getPost('file_action');
        if ($action !== null) {
            return $this->changeFileStatus((int) $clinicId, (int) $id, $action);
        }

        $patient = $this->patientModel->findByClinic($clinicId, $id);
        
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $validationData = $this->request->getPost();
        if (is_string($validationData['phone'] ?? null)) {
            $validationData['phone'] = SettingsService::normalizeToLatinDigits($validationData['phone']);
        }
        $reviewed = $this->reviewedRecordRevision();
        $destination = $validationData['return_to'] ?? null;
        $returnTo = $this->sanitizeInternalReturnTo(
            is_string($destination) ? $destination : null,
            ['patient', 'patients', 'dashboard', 'appointment', 'appointments', 'examination', 'examinations']
        );
        $path = 'patient/' . (int) $id . '/edit';
        $edit = $path . ($returnTo ? '?return_to=' . rawurlencode($returnTo) : '');
        $retry = function (string $message, array $errors = [], bool $keepAlerts = true) use ($path, $edit, $returnTo, $reviewed, $validationData) {
            $fields = PatientProfileReview::FIELDS;
            $reviewedAlerts = null;
            if ($keepAlerts && ($validationData['edit_alerts'] ?? null) === '1') {
                $reviewedAlerts = is_string($validationData['alert_revision'] ?? null) ? $validationData['alert_revision'] : '';
                $fields = array_merge($fields, array_keys(self::ALERT_FIELDS), array_values(self::ALERT_FIELDS));
            }
            $draft = FormRetry::fields($this->request, $fields);
            if (isset($draft['phone'])) {
                $draft['phone'] = $validationData['phone'];
            }
            $token = FormRetry::issue(session(), $path, compact('draft', 'errors', 'message', 'reviewed', 'reviewedAlerts') + [
                'locale' => $this->request->getLocale(),
                'duplicateEmail' => $message === 'UI.patientEmailInClinic',
            ]);
            return redirect()->to($edit . ($returnTo ? '&' : '?') . 'retry=' . $token);
        };

        $patientData = array_intersect_key($validationData, array_flip(PatientProfileReview::FIELDS));
        if (array_filter($patientData, 'is_string') !== $patientData) {
            return $retry('UI.patientSaveFailed');
        }
        if (isset($patientData['email'])) {
            $patientData['email'] = trim($patientData['email']);
        }
        if (!$this->validateData($patientData, $this->getPatientValidationRules($patientData, $patient), $this->getPatientValidationMessages())) {
            return $retry('UI.validationReviewHighlightedFields', $this->orderPatientValidationErrors($this->validator->getErrors(), true));
        }
        if ($this->patientModel->emailExistsInClinic($patientData['email'] ?? '', (int) $clinicId, (int) $id)) {
            return $retry('UI.patientEmailInClinic', ['email' => lang('UI.patientEmailInClinic')]);
        }
        if (($patientData['email'] ?? null) === '') {
            $patientData['email'] = null;
        }
        $patientData['date_of_birth'] = $this->normalizePostedDateOnly('date_of_birth');
        foreach (PatientIntake::optionalFields($patientData, $patient) as $missing) {
            unset($patientData[$missing]);
        }

        try {
            \App\Services\PatientWriteLock::run($this->patientModel->db, (int) $clinicId, (int) $id,
                function () use ($clinicId, $id, $patientData, $validationData, $reviewed) {
                    $current = $this->patientModel->findByClinic($clinicId, $id);
                    RecordRevision::check($reviewed, PatientProfileReview::revision($current));
                    // Textareas submit CRLF even for LF storage. Keep unchanged bytes and NULL intact.
                    $lines = static fn(string $text): string => str_replace(["\r\n", "\r"], "\n", $text);
                    if (isset($patientData['notes']) && $lines($patientData['notes']) === $lines($current['notes'] ?? '')) {
                        unset($patientData['notes']);
                    }
                    if (($validationData['edit_alerts'] ?? null) === '1') {
                        $revision = $validationData['alert_revision'] ?? null;
                        if (!is_string($revision) || !hash_equals($this->alertRevision($current), $revision)) {
                            throw new \App\Services\PatientAlertsChanged();
                        }
                        $patientData += $this->alertChanges($current, $validationData);
                    }
                    return $this->patientModel->where('clinic_id', $clinicId)->update($id, $patientData)
                        && $this->activityLogger->logPatientActivity(
                            'update', $id, "Patient '{$patientData['first_name']} {$patientData['last_name']}' information updated"
                        );
                }
            );

            return $this->redirectAfterWorkflow($returnTo ?: 'patient/' . $id, [], null, false)
                ->with('success', lang('Studio.noticePatientUpdated'));
        } catch (RecordChanged $e) {
            return redirect()->to($edit)->with('error', lang('PatientProfile.changed'));
        } catch (\App\Services\PatientAlertsChanged $e) {
            return $retry('UI.patientAlertsChanged', keepAlerts: false);
        } catch (\App\Services\PatientWriteUnconfirmed $e) {
            return redirect()->to($edit)->with('error', lang('UI.patientWriteUnconfirmed'));
        } catch (\Throwable $e) {
            $rawErrors = $this->patientModel->errors();
            $errors = is_array($rawErrors) ? $rawErrors : [];
            $errorFields = array_keys($errors);
            log_message('error', 'Patient update failed: event=PATIENT_UPDATE_FAILED fields={fields}', [
                'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
            ]);
            return $retry('UI.patientSaveFailed');
        }
    }

    private function alertRevision(array $patient): string
    {
        $key = session()->get('patient_alert_key');
        if (!$key) {
            $key = bin2hex(random_bytes(32));
            session()->set('patient_alert_key', $key);
        }
        $state = array_filter($patient, static fn($field) => str_starts_with($field, 'alert_')
            || in_array($field, ['clinic_id', 'id', 'medical_history', 'allergies'], true), ARRAY_FILTER_USE_KEY);
        ksort($state);
        return hash_hmac('sha256', serialize($state), $key);
    }

    private const ALERT_FIELDS = [
        'alert_has_allergies' => 'alert_allergies_details',
        'alert_taking_medications' => 'alert_medications_details',
        'alert_blood_thinners' => 'alert_blood_thinners_details',
        'alert_diabetes' => 'alert_diabetes_details',
        'alert_high_blood_pressure' => 'alert_blood_pressure_details',
        'alert_heart_condition' => 'alert_heart_condition_details',
        'alert_pregnant' => 'alert_pregnancy_details',
        'alert_anesthesia_problem' => 'alert_anesthesia_problem_details',
    ];

    private function alertChanges(array $current, array $post): array
    {
        $changes = [];
        foreach (self::ALERT_FIELDS as $flag => $detail) {
            if (!isset($post[$flag])) {
                continue;
            }
            if (!in_array($post[$flag], ['0', '1'], true)) {
                throw new \InvalidArgumentException('Invalid alert state.');
            }
            $enabled = (int) $post[$flag];
            if ($enabled !== (int) $current[$flag]) {
                $changes[$flag] = $enabled;
                if (!$enabled) {
                    $changes[$detail] = null;
                }
            }
            if ($enabled && isset($post[$detail])) {
                // Text inputs strip line breaks. Textareas submit CRLF even for LF storage.
                $value = trim($post[$detail]);
                $stored = (string) $current[$detail];
                $rendered = in_array($flag, ['alert_blood_thinners', 'alert_diabetes', 'alert_high_blood_pressure', 'alert_pregnant'], true)
                    ? str_replace(["\r", "\n"], '', $stored)
                    : str_replace(["\r\n", "\r"], "\n", $stored);
                if (str_replace("\r\n", "\n", $value) !== trim($rendered)) {
                    $changes[$detail] = $value === '' ? null : $value;
                }
            }
        }
        return $changes;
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

        $patient = $this->patientModel->findByClinic($clinicId, $id);
        
        if (!$patient) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(404)->setJSON(['error' => 'Patient not found']);
            }
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $guard = new \App\Services\FinancialParentDeletionGuard($this->patientModel->db);

        try {
            $reviewed = $this->reviewedRecordRevision();
            $guard->deletePatient((int) $clinicId, (int) $id, function (array $patient) use ($clinicId, $id, $reviewed) {
                (new ParentRemovalReview($this->patientModel->db))->check('patients', $patient, $reviewed);
                $deleted = $this->patientModel->where('clinic_id', $clinicId)->delete($id);
                if (!$deleted || $this->patientModel->db->affectedRows() !== 1) {
                    return false;
                }

                // Log the patient deletion activity inside transaction before checked commit
                $auditSuccess = $this->activityLogger->logPatientActivity(
                    'delete',
                    $id,
                    "Patient '{$patient['first_name']} {$patient['last_name']}' deleted from the system"
                );
                if ($auditSuccess === false) {
                    return false;
                }

                return true;
            });

            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => true]);
            }
            return redirect()->to('/patient')->with('success', lang('Studio.noticePatientDeleted'));
        } catch (RecordChanged $e) {
            $message = lang('Studio.recordNeedsReview');
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(409)->setJSON(['error' => $message, 'requires_review' => true]);
            }
            return redirect()->to('/patient/' . (int) $id)->with('error', $message);
        } catch (\App\Services\FinancialParentDeletionException $e) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(409)->setJSON(['error' => lang('UI.patientLinkedRecords')]);
            }
            return redirect()->back()->with('error', lang('UI.patientLinkedRecords'));
        } catch (\Throwable $e) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(500)->setJSON(['error' => 'Failed to delete patient']);
            }
            return redirect()->back()->with('error', 'Failed to delete patient. Please try again.');
        }
    }

    public function search()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
             return redirect()->to('/clinic/select');
        }

        // Both legacy aliases point at this action. Reuse the paged directory
        // and keep the search text out of the destination URL.
        $term = $this->request->getGet('q');
        $term = is_string($term) ? trim($term) : '';
        $ref = $term !== '' ? PatientHistoryReturn::rememberDirectory(session(), $term, 0, 100, 'desc') : null;
        return redirect()->to(base_url('patient' . ($ref ? '?list_ref=' . $ref : '')));
    }

    public function getPatientData($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $patient = $this->patientModel->findByClinic($clinicId, $id);
        
        if (!$patient) {
            return $this->response->setJSON(['error' => 'Patient not found']);
        }

        return $this->response->setJSON($patient);
    }

    public function testAjax()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        $this->response->setContentType('application/json');
        return $this->response->setJSON([
            'success' => true,
            'message' => 'AJAX test successful',
            'timestamp' => date('Y-m-d H:i:s')
        ]);
    }

    /**
     * Test DataTables endpoint
     */
    public function testDataTables()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        try {
            $this->response->setContentType('application/json');
            
            // Simple test data
            $data = [
                'draw' => intval($this->request->getGet('draw') ?? 1),
                'recordsTotal' => 1,
                'recordsFiltered' => 1,
                'data' => [
                    [
                        'patient_id' => 'TEST001',
                        'name' => 'Test Patient',
                        'email' => 'test@example.com',
                        'phone' => '123-456-7890',
                        'age' => 30,
                        'status' => 'Active',
                        'examinations' => 0,
                        'last_visit' => 'Never',
                        'created_at' => date('M j, Y'),
                        'actions' => 1
                    ]
                ]
            ];
            
            return $this->response->setJSON($data);
            
        } catch (\Exception $e) {
            log_message('error', 'Patient testDataTables failed: event=PATIENT_TEST_DATATABLES_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => lang('UI.patientListLoadFailed'),
            ]);
        }
    }


    /**
     * Test endpoint to verify DataTables endpoint is working
     */
    public function testEndpoint()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        $this->response->setContentType('application/json');
        
        // Test if we can get patients from database
        try {
            $patients = $this->patientModel->limit(2)->find();
            $totalPatients = $this->patientModel->countAllResults(false);
            
            $data = [];
            foreach ($patients as $patient) {
                $age = 0;
                if (!empty($patient['date_of_birth']) && $patient['date_of_birth'] !== '0000-00-00') {
                    try {
                        $dob = new \DateTime($patient['date_of_birth']);
                        $now = new \DateTime();
                        $age = $now->diff($dob)->y;
                    } catch (\Exception $e) {
                        $age = 0;
                    }
                }
                
                $data[] = [
                    'patient_id' => $patient['patient_id'] ?? 'N/A',
                    'name' => trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')),
                    'email' => $patient['email'] ?: 'N/A',
                    'phone' => $patient['phone'] ?: 'N/A',
                    'status' => ucfirst($patient['status'] ?? 'unknown'),
                    'examinations' => 0,
                    'actions' => $patient['id'] ?? 0
                ];
            }
            
            $response = [
                'draw' => 1,
                'recordsTotal' => $totalPatients,
                'recordsFiltered' => count($data),
                'data' => $data,
                'debug' => [
                    'total_patients' => $totalPatients,
                    'returned_count' => count($data),
                ]
            ];
            
        } catch (\Exception $e) {
            log_message('error', 'Patient testEndpoint failed: event=PATIENT_TEST_ENDPOINT_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            $response = [
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => lang('UI.patientListLoadFailed'),
            ];
        }
        
        return $this->response->setJSON($response);
    }

    /**
     * Test database connection and data retrieval
     */
    public function testDatabase()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        try {
            $this->response->setContentType('application/json');
            
            // Test basic query
            $patients = $this->patientModel->select('id, patient_id, first_name, last_name, email, phone, status, created_at')
                ->where('deleted_at', null)
                ->limit(5)
                ->find();
            
            $response = [
                'success' => true,
                'message' => 'Database connection successful',
                'patient_count' => count($patients),
                'patients' => $patients,
                'timestamp' => date('Y-m-d H:i:s') 
            ];
            
            return $this->response->setJSON($response);
            
        } catch (\Exception $e) {
            log_message('error', 'Patient testDatabase failed: event=PATIENT_TEST_DATABASE_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'success' => false,
                'error' => lang('UI.patientListLoadFailed'),
                'timestamp' => date('Y-m-d H:i:s')
            ]);
        }
    }

    /**
     * Get patient statistics for dashboard
     */
    public function getStatistics()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $this->response->setContentType('application/json');
            
            $stats = $this->patientModel->getPatientStatsByClinic($clinicId);
            
            return $this->response->setJSON($stats);
            
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Patient statistics query failed: event=PATIENT_STATS_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'total_patients' => 0,
                'active_patients' => 0,
                'new_patients' => 0,
                'monthly_patients' => 0,
                'error' => lang('UI.patientStatsLoadFailed'),
            ]);
        }
    }

    public function clinicalAlerts($id)
    {
        $this->response->setCache(['no-store', 'private']);
        $patientId = \App\Services\ClinicSchedulingSettings::positiveInt($id, PHP_INT_MAX);
        $data = $patientId ? (new \App\Services\PatientMedicalAlerts())->read($patientId) : null;
        if ($data === null) {
            return $this->response->setStatusCode(404)->setJSON([]);
        }
        return $this->response->setJSON($data);
    }

    /** Align validation summary keys with visible form order (phone first on create). */
    private function orderPatientValidationErrors(array $errors, bool $editing = false): array
    {
        if (count($errors) <= 1) {
            return $errors;
        }
        $order = $editing
            ? ['first_name', 'last_name', 'phone', 'date_of_birth', 'gender', 'email', 'city', 'notes']
            : ['phone', 'confirm_shared_phone', 'first_name', 'last_name', 'date_of_birth', 'gender', 'email', 'city', 'insurance_provider', 'insurance_number', 'notes'];
        foreach (self::ALERT_FIELDS as $flag => $detail) {
            $order[] = $flag;
            $order[] = $detail;
        }
        $ordered = [];
        foreach ($order as $field) {
            if (array_key_exists($field, $errors)) {
                $ordered[$field] = $errors[$field];
            }
        }
        return $ordered + $errors;
    }

    private static function historyQuery(array $input): array
    {
        $query = ['q' => '', 'start' => null, 'end' => null, 'tab' => 'details', 'before' => null];
        foreach (['q', 'start', 'end', 'tab'] as $key) {
            $raw = $input[$key] ?? null;
            if ($raw === null || $raw === '') { continue; }
            if (!is_string($raw) || preg_match('//u', $raw) !== 1 || mb_strlen($raw) > 200 || preg_match('/[\x00-\x1f\x7f]/', $raw)) {
                throw new \InvalidArgumentException('Invalid history filter.');
            }
            $query[$key] = trim($raw);
        }
        foreach (['start', 'end'] as $key) {
            if ($query[$key] !== null && !\App\Services\ClinicSchedulingSettings::validDate($query[$key])) {
                throw new \InvalidArgumentException('Invalid history date.');
            }
        }
        if ($query['start'] !== null && $query['end'] !== null && $query['start'] > $query['end']) {
            throw new \InvalidArgumentException('Invalid history date range.');
        }
        return $query;
    }

    /** Save filters for a document return without sending search terms in its URL. */
    public function historyReference($id)
    {
        $clinic = (int) session('active_clinic_id');
        $response = $this->response->setHeader('Cache-Control', 'private, no-store');
        $error = static fn(int $status) => $response->setStatusCode($status)->setJSON([]);
        if (!$this->request->isAJAX() || $clinic <= 0 || session('global_mode')
            || !StudioContext::matchesSubmission($this->request) || !has_permission('finance', 'view')) {
            return $error(403);
        }
        if (!$this->patientModel->select('id')->where('clinic_id', $clinic)->where('id', $id)->first()) {
            return $error(404);
        }
        try {
            $filters = self::historyQuery([
                'q' => $this->request->getPost('q'),
                'start' => $this->request->getPost('start'),
                'end' => $this->request->getPost('end'),
                'tab' => 'finances',
            ]);
        } catch (\InvalidArgumentException) {
            return $error(400);
        }
        $ref = PatientHistoryReturn::remember(session(), (int) $id, $filters)['filter_ref'];
        if ($ref === null && ($filters['q'] !== '' || $filters['start'] !== null || $filters['end'] !== null)) {
            return $error(403);
        }
        return $response->setJSON(['history_ref' => $ref]);
    }
}
