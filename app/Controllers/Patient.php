<?php

namespace App\Controllers;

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
use App\Services\PlanGuard;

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

    private function getAttachmentCategoryOptions(): array
    {
        return [
            'Dental Imaging' => [
                'CBCT (3D) Imaging',
                'Panoramic X-Ray (OPG)',
                'Cephalometric X-Ray',
                'Periapical X-Ray',
                'Bitewing X-Ray',
                'Occlusal X-Ray',
                'TMJ CT',
                'TMJ X-Ray',
                'Sinus CT',
            ],
            'Clinical Records' => [
                'Intraoral Photos',
                'Extraoral Photos',
                'Intraoral Scan',
                'STL Model File',
            ],
            'Lab and Reports' => [
                'Lab Prescription',
                'Lab Case Sheet',
                'Pathology / Biopsy Report',
                'Blood Test / Lab Work',
                'Referral Letter',
            ],
            'Other' => [
                'Insurance Document',
                'Consent or External Record',
                'Other Dental Record',
            ],
        ];
    }

    private function getAttachmentCategoryCodeMap(): array
    {
        return [
            'CBCT (3D) Imaging' => 'CBCT3D',
            'Panoramic X-Ray (OPG)' => 'PANORAMIC',
            'Cephalometric X-Ray' => 'CEPH',
            'Periapical X-Ray' => 'PERIAPICAL',
            'Bitewing X-Ray' => 'BITEWING',
            'Occlusal X-Ray' => 'OCCLUSAL',
            'TMJ CT' => 'TMJ_CT',
            'TMJ X-Ray' => 'TMJ_XRAY',
            'Sinus CT' => 'SINUS_CT',
            'Intraoral Photos' => 'INTRAORAL_PHOTO',
            'Extraoral Photos' => 'EXTRAORAL_PHOTO',
            'Intraoral Scan' => 'INTRAORAL_SCAN',
            'STL Model File' => 'STL',
            'Lab Prescription' => 'LAB_RX',
            'Lab Case Sheet' => 'LAB_CASE',
            'Pathology / Biopsy Report' => 'PATHOLOGY',
            'Blood Test / Lab Work' => 'LAB_WORK',
            'Referral Letter' => 'REFERRAL',
            'Insurance Document' => 'INSURANCE',
            'Consent or External Record' => 'CONSENT',
            'Other Dental Record' => 'DENTAL_RECORD',
        ];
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

    private function getImagingCategories(): array
    {
        return [
            'CBCT (3D) Imaging',
            'Panoramic X-Ray (OPG)',
            'Cephalometric X-Ray',
            'Periapical X-Ray',
            'Bitewing X-Ray',
            'Occlusal X-Ray',
            'TMJ CT',
            'TMJ X-Ray',
            'Sinus CT',
            'Intraoral Photos',
            'Extraoral Photos',
            'Intraoral Scan',
        ];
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

    private function getLatestPatientImagingAttachment(int $clinicId, int $patientId): ?array
    {
        return $this->attachmentModel
            ->select('id, created_at, mime_type, original_name, category')
            ->where('file_attachments.clinic_id', $clinicId)
            ->where('file_attachments.entity_type', 'patient')
            ->where('file_attachments.entity_id', $patientId)
            ->where('file_attachments.purpose', 'attachment')
            ->whereIn('file_attachments.category', $this->getImagingCategories())
            ->orderBy('file_attachments.created_at', 'DESC')
            ->first();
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
        $categoryCodeMap = $this->getAttachmentCategoryCodeMap();
        $categoryCode = $categoryCodeMap[$category ?? ''] ?? 'GENERAL';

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

    public function index()
    {
        if ($this->request->isAJAX()) {
            return $this->getData();
        }

        $data = [
            'title' => 'Patient Management',
            'pageTitle' => 'Patients',
            'patients' => [],
            'pager' => null,
            'loadSelect2' => true,
        ];

        return $this->view('patient/index', $data); 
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

            $totalRecords = $this->patientModel->forClinic($clinicId)->countAllResults();
            log_message('debug', 'Patient getData - Total records (scoped): ' . $totalRecords);

            $page = $this->patientModel->forClinic($clinicId);
            $filteredRecords = $totalRecords;
            if ($totalRecords > 0 && $searchValue !== '') {
                $page->groupStart()
                    ->like('first_name', $searchValue)
                    ->orLike('last_name', $searchValue)
                    ->orLike('email', $searchValue)
                    ->orLike('phone', $searchValue)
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

            $patients = $page->select('id, patient_id, first_name, last_name, gender, email, phone, status, date_of_birth, created_at')
                ->orderBy('created_at', $orderDir)->orderBy('id', $orderDir)
                ->limit($length, $start)
                ->get()
                ->getResultArray();
            
            log_message('debug', 'Patient getData - Retrieved patients count: ' . count($patients));
            
            $examinationCounts = $this->examinationModel->countByPatientIdsForClinic(
                (int) $clinicId, array_column($patients, 'id')
            );
            // Format data without per-patient queries or retained builder predicates.
            $data = [];
            foreach ($patients as $patient) {
                $examinationCount = $examinationCounts[(int) $patient['id']] ?? 0;
                
                // Format dates according to settings
                $createdAt = $patient['created_at'] ?? '';
                $dateOfBirth = $patient['date_of_birth'] ?? '';
                
                $data[] = [
                    'id' => intval($patient['id'] ?? 0),
                    'patient_id' => $patient['patient_id'] ?? '',
                    'name' => trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')),
                    'gender' => strtolower((string) ($patient['gender'] ?? 'other')),
                    'email' => $patient['email'] ?? '',
                    'phone' => $patient['phone'] ?? '',
                    'status' => $patient['status'] ?? 'active',
                    'examinations' => $examinationCount,
                    'date_of_birth' => $dateOfBirth && $dateOfBirth !== '0000-00-00' ? formatDate($dateOfBirth) : '',
                    'created_at' => $createdAt ? formatDateTime($createdAt) : ''
                ];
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

    public function create()
    {
        $returnTo = $this->sanitizeInternalReturnTo(
            $this->request->getGet('return_to'),
            ['dashboard', 'patient', 'patients', 'appointment', 'appointments', 'examination', 'examinations']
        );

        $validation = session('validation');
        if (!$validation instanceof \CodeIgniter\Validation\Validation) {
            $validation = \Config\Services::validation();
        }

        $data = [
            'title' => 'Add New Patient',
            'validation' => $validation,
            'return_to' => $returnTo,
            'loadSelect2' => true,
        ];

        return $this->view('patient/create', $data);
    }

    public function store()
    {
        $clinicId = session()->get('active_clinic_id');

        if ($this->request->isAJAX()) {
            $this->response->setContentType('application/json');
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

            $rules = $this->getPatientValidationRules();

            $validationMessages = $this->getPatientValidationMessages();
            
            $validationData = $this->request->getPost();
            $validationData['email'] = trim((string) ($validationData['email'] ?? ''));
            if (!$this->validateData($validationData, $rules, $validationMessages)) {
                if (!$db->transRollback() || (int) $db->transDepth !== 0) {
                    $rollbackFailed = true;
                    throw new \RuntimeException('Unable to confirm patient transaction rollback.');
                }
                $transStarted = false;
                // Check if this is an AJAX request
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON([
                        'success' => false,
                        'message' => 'Validation failed',
                        'errors' => $this->validator->getErrors()
                    ]);
                }
                return redirect()->back()
                    ->withInput()
                    ->with('errors', $this->validator->getErrors())
                    ->with('error', lang('UI.validationReviewHighlightedFields'));
            }

            $email = trim((string) $this->request->getPost('email'));
            if ($email === '') {
                $email = null;
            }

            $phone = (string) $validationData['phone'];
            $errors = [];
            if ($this->patientModel->emailExistsInClinic($email, (int) $clinicId)) {
                $errors['email'] = lang('UI.patientEmailInClinic');
            } elseif (($validationData['review_phone'] ?? null) === '1'
                && ($validationData['confirm_shared_phone'] ?? null) !== $phone
                && $this->hasPermission('patients', 'view')
                && $this->patientModel->activePhoneInClinic((int) $clinicId, $phone)) {
                $errors['confirm_shared_phone'] = lang('Studio.phoneAlreadyUsed');
            }
            if ($errors) {
                if (!$db->transRollback() || (int) $db->transDepth !== 0) {
                    $rollbackFailed = true;
                    throw new \RuntimeException('Unable to confirm patient transaction rollback.');
                }
                $transStarted = false;
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON(['success' => false, 'message' => 'Validation failed', 'errors' => $errors]);
                }
                $back = redirect()->back()->withInput()->with('errors', $errors);
                return isset($errors['email']) ? $back->with('error', $errors['email']) : $back;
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
                'phone' => $this->request->getPost('phone'),
                'date_of_birth' => $this->normalizePostedDateOnly('date_of_birth'),
                'gender' => $this->request->getPost('gender'),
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

                $commitAttempted = true;
                if (!$db->transCommit() || $db->transStatus() === false || (int) $db->transDepth !== 0) {
                    $transStarted = (int) $db->transDepth > 0;
                    throw new \RuntimeException('Unable to confirm patient creation commit.');
                }
                $transStarted = false;
                // Check if this is an AJAX request
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON([
                        'success' => true,
                        'message' => 'Patient added successfully',
                        'patient_id' => $patientId
                    ]);
                }

                $returnTo = $this->sanitizeInternalReturnTo(
                    $this->request->getPost('return_to'),
                    ['dashboard', 'patient', 'patients', 'appointment', 'appointments', 'examination', 'examinations']
                );

                $postSubmitAction = (string) $this->request->getPost('post_submit_action');
                if ($postSubmitAction === 'save_and_book') {
                    if ($this->hasPermission('appointments', 'create')) {
                        return $this->redirectAfterWorkflow(
                            'appointment/create?patient_id=' . (int) $patientId . '&return_to=patient/' . (int) $patientId,
                            ['dashboard', 'patient', 'patients', 'appointment', 'appointments', 'examination', 'examinations'],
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

                if ($returnTo) {
                    return $this->redirectAfterWorkflow($returnTo, ['dashboard', 'patient', 'patients', 'appointment', 'appointments', 'examination', 'examinations'])
                        ->with('success', lang('Studio.noticePatientAdded'));
                }
                return $this->redirectAfterWorkflow('patient', ['dashboard', 'patient', 'patients', 'appointment', 'appointments', 'examination', 'examinations'])
                    ->with('success', lang('Studio.noticePatientAdded'));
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
                $safeErrors = $this->filterSafeModelValidationErrors($errors);
                // Check if this is an AJAX request
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON([
                        'success' => false,
                        'message' => lang('UI.patientSaveFailed'),
                        'db_errors' => $safeErrors
                    ]);
                }
                $redirect = redirect()->back()->withInput();
                if ($safeErrors !== []) {
                    $redirect = $redirect->with('errors', $safeErrors);
                }
                return $redirect->with('error', lang('UI.patientSaveFailed'));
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
            if ($outcomeUncertain) {
                $canViewPatients = false;
                try {
                    $canViewPatients = $this->hasPermission('patients', 'view');
                } catch (\Throwable) {
                    $canViewPatients = false;
                }
                if ($canViewPatients) {
                    return redirect()->to(base_url('patient'))->with('error', $errorMessage);
                }
                return redirect()->back()->with('error', $errorMessage);
            }
            return redirect()->back()->withInput()->with('error', $errorMessage);
        }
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

        $attachmentsEnabled = $this->planGuard->isFeatureEnabled($clinicId, 'attachments.enabled', false);
        $contractsEnabled = $this->planGuard->isFeatureEnabled($clinicId, 'contracts.enabled', false);
        $attachments = [];
        $storageUsageBytes = 0;
        $storageLimitGb = $this->planGuard->getLimitValue($clinicId, 'storage_gb', 0);
        $maxAttachmentMb = $this->planGuard->getLimitValue($clinicId, 'attachments_max_file_mb', 5);
        $contracts = [];

        if ((int) $maxAttachmentMb === -1) {
            $maxAttachmentMb = null;
        } elseif (!is_numeric($maxAttachmentMb) || (int) $maxAttachmentMb <= 0) {
            $maxAttachmentMb = 5;
        }

        if ($attachmentsEnabled) {
            $attachments = $this->attachmentModel
                ->select('id, created_at, mime_type, original_name, file_size, category, notes')
                ->where('entity_type', 'patient')
                ->where('entity_id', $id)
                ->where('purpose', 'attachment')
                ->orderBy('created_at', 'DESC')
                ->findAll();

            $storageUsageBytes = $this->attachmentModel->getTotalSizeByClinic($clinicId);
        }

        $latestImagingAttachment = null;
        $latestImagingPreviewSrc = null;
        if ($attachmentsEnabled) {
            $latestImagingAttachment = $this->getLatestPatientImagingAttachment((int) $clinicId, (int) $id);
        }

        // Preview bytes are served only by the canonical tenant/permission-checked file endpoint.
        $previewMime = strtolower(trim((string) ($latestImagingAttachment['mime_type'] ?? '')));
        if ($latestImagingAttachment && !empty($latestImagingAttachment['id'])
            && in_array($previewMime, ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'], true)) {
            $latestImagingPreviewSrc = base_url('file/inline/' . (int) $latestImagingAttachment['id']);
            if (config('MediaDerivatives')->enabled && in_array($previewMime, ['image/jpeg','image/jpg','image/png','image/webp'], true)) {
                $latestImagingPreviewSrc = base_url('file/preview/' . (int)$latestImagingAttachment['id'] . '/preview');
            }
        }

        $odontogramSnapshots = $this->buildPatientOdontogramSnapshots($clinicId, (int) $id, 6);

        if ($contractsEnabled) {
            $contracts = $this->contractModel
                ->select('id, created_at, status, examination_id, currency, total_cost, notes')
                ->where('patient_id', $id)
                ->orderBy('created_at', 'DESC')
                ->findAll();
        }

        // Bounded candidate batches preserve explicit continuation, including sparse searches.
        $historyQuery = ['q' => '', 'start' => null, 'end' => null, 'tab' => 'details', 'before' => null];
        $historyRef = $this->request->getGet('history_ref');
        // A newly submitted search replaces the whole selection, including its cursor.
        if ($historyRef !== null && ($this->request->getGet('history_q') !== null || $this->request->getGet('history_start') !== null
            || $this->request->getGet('history_end') !== null || $this->request->getGet('ledger_query') !== null)) {
            $historyRef = null;
        }
        $savedHistory = PatientHistoryReturn::restore(session(), (int) $id, $historyRef);
        $historyExpired = $historyRef !== null && $savedHistory === null;
        foreach (['q' => 'history_q', 'start' => 'history_start', 'end' => 'history_end', 'tab' => 'tab'] as $key => $parameter) {
            $raw = $this->request->getGet($parameter);
            if ($key !== 'tab' && $raw === null) {
                $raw = $savedHistory[$key] ?? null;
            }
            // Internal return paths accept ASCII only. Validate decoded filters exactly like direct input.
            if ($key === 'q' && $raw === null && $this->request->getGet('tab') === 'finances') {
                $encoded = $this->request->getGet('ledger_query');
                if (is_string($encoded) && preg_match('/^(?:[a-f0-9]{2}){1,800}$/D', $encoded)) {
                    $raw = hex2bin($encoded);
                }
            }
            if ($raw === null || $raw === '') { continue; }
            if (!is_string($raw) || preg_match('//u', $raw) !== 1 || mb_strlen($raw) > 200 || preg_match('/[\x00-\x1f\x7f]/', $raw)) {
                return $this->response->setStatusCode(400)->setBody('Invalid history filter.');
            }
            $historyQuery[$key] = trim($raw);
        }
        foreach (['start', 'end'] as $key) {
            if ($historyQuery[$key] !== null && !\App\Services\ClinicSchedulingSettings::validDate($historyQuery[$key])) {
                return $this->response->setStatusCode(400)->setBody('Invalid history date.');
            }
        }
        if ($historyQuery['start'] !== null && $historyQuery['end'] !== null && $historyQuery['start'] > $historyQuery['end']) {
            return $this->response->setStatusCode(400)->setBody('Invalid history date range.');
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
        $canViewFinance = has_permission('finance', 'view');
        $canCreateFinance = has_permission('finance', 'create');
        $canCreateTreatment = has_permission('treatments', 'create');
        $canChooseDoctor = $canCreateTreatment || has_permission('examinations', 'create');
        $booking = has_permission('appointments', 'create')
            ? \App\Services\ProviderDirectoryService::bookingContextForView((int) $clinicId) : null;
        // Booking and clinical entry use the same active roster. A room lookup failure
        // should not disable clinical entry when the roster itself is available.
        $doctors = !empty($booking['schema_ready']) ? $booking['providers'] : null;
        $drawerDraft = $canCreateTreatment ? \App\Services\TreatmentStock::drawerDraft((int) $id) : [];
        $historyService = new \App\Services\PatientWorkspaceHistoryService($historyDb, $canViewFinance);
        $historyLimit = 100;
        $historyPages = [];
        try {
            foreach (['timeline' => null, 'examinations' => 'examination', 'appointments' => 'appointment', 'treatments' => 'treatment'] as $section => $type) {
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
                    $this->getAttachmentCategoryOptions()['Dental Imaging'] ?? [], $type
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
        $historySummary = $historyService->summary((int) $clinicId, (int) $id, $clinicToday, $clinicNowTime, false);
        $historySummary['clinic_today'] = $clinicToday;
        $historySummary['clinic_now_time'] = $clinicNowTime;
        $historyDates = [];
        foreach (array_merge($appointments, $historyRows['timeline']['appointments']) as $historyAppointment) {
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
        $moneyTrail = $canViewFinance ? (new MoneyTrailService($historyDb))->forPatient((int) $clinicId, (int) $id) : [];
        // Reuse the canonical projected rows instead of loading/projecting invoices twice.
        // The finance tab retains its existing COGS exclusion and date ordering.
        $finances = MoneyTrailService::patientFinanceRows($moneyTrail);
        $invoiceIds = array_fill_keys(array_column(array_filter($finances,
            static fn(array $row): bool => ($row['transaction_type'] ?? '') === 'invoice'
        ), 'id'), true);
        $financeSettlements = array_filter($moneyTrail['payment_rows'] ?? [],
            static fn(array $row): bool => isset($invoiceIds[$row['finance_id']])
        );

        $odontogram = $this->odontogramModel->getOdontogramByPatient($id);
        $chartInvalid = !\App\Services\ChartEvidence::valid($odontogram);
        if ($chartInvalid) {
            $odontogram = [];
        }
        $whatsAppIdentity = $this->patientWhatsAppModel->findByPatient((int) $clinicId, (int) $id);
        $data = [
            'title' => 'Patient Details - ' . $patient['first_name'] . ' ' . $patient['last_name'],
            'clinic_today' => $clinicToday,
            'patient' => $patient,
            'workspace_history' => ['limit' => $historyLimit, 'query' => $historyQuery, 'pages' => $historyPages, 'rows' => $historyRows, 'summary' => $historySummary, 'same_day' => $historySameDay],
            'examinations' => $examinations,
            'appointments' => $appointments,
            'finances' => $finances,
            'finance_settlements' => $financeSettlements,
            'ledger_page' => $ledgerPage,
            'ledger_sort' => $ledgerSort >= 0 && $ledgerSort <= 6 ? $ledgerSort : 0,
            'ledger_dir' => $ledgerDirection,
            'money_trail' => $moneyTrail,
            'chart_invalid' => $chartInvalid,
            'odontogram' => $odontogram,
            'odontogram_stats' => $this->odontogramModel->buildStatsFromRows($odontogram),
            'treatments' => $treatments,
            'prescriptions' => $this->prescriptionModel->getPrescriptionsByPatient($id),
            'attachments_enabled' => $attachmentsEnabled,
            'attachments' => $attachments,
            'attachments_storage_usage_bytes' => $storageUsageBytes,
            'attachments_storage_limit_gb' => $storageLimitGb,
            'attachments_max_file_mb' => $maxAttachmentMb,
            'attachment_category_options' => $this->getAttachmentCategoryOptions(),
            'booking_context' => $booking,
            'treatingDoctors' => $canChooseDoctor
                ? ($doctors ?? (new \App\Services\ProviderDirectoryService())->listForClinic((int) $clinicId)) : [],
            'patient_command_treatment_types' => $canCreateTreatment ? TreatmentCatalog::forSelection() : [],
            'patient_command_base_currency' => settings()->get('currency', 'ILS'),
            'patient_command_currency_options' => ['ILS', 'USD', 'JOD', 'EUR', 'GBP'],
            'patient_treatment_draft' => $drawerDraft,
            'patient_command_inventory_items' => \App\Services\TreatmentStock::selected((int) $clinicId, $drawerDraft['usage_items'] ?? []),
            'patient_command_clinic_providers' => ($canCreateTreatment || $canCreateFinance) ? (new ClinicUserModel())->getActiveUserDirectoryByClinic((int) $clinicId) : [],
            'patient_command_clinical_charge_lines' => ($canViewFinance && $canCreateFinance) ? (new \App\Services\ClinicalChargeLineService())->getInvoiceableForPatient((int) $clinicId, (int) $id) : [],
            'patient_command_liquidity_account_options' => $canCreateFinance ? $this->getPatientCommandLiquidityAccountOptions() : [],
            'latest_imaging_attachment' => $latestImagingAttachment,
            'latest_imaging_preview_src' => $latestImagingPreviewSrc,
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
        ];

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

        $waNumberRaw = trim((string) $this->request->getPost('wa_number'));
        $waNumber = $this->normalizeWhatsAppNumber($waNumberRaw);

        if ($waNumber === null) {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Enter a valid WhatsApp number in international format (example: +970599999999).',
            ]);
        }

        $ok = $this->patientWhatsAppModel->upsertForPatient($clinicId, $patientId, [
            'wa_number' => $waNumber,
            'resolution_status' => 'pending',
            'verified_at' => null,
            'last_error_code' => null,
        ]);

        if (!$ok) {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Failed to save WhatsApp number.',
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => 'WhatsApp number saved. Verification status reset to pending.',
            'wa_number' => $waNumber,
        ]);
    }

    private function normalizeWhatsAppNumber(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $hasPlus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw);
        if (!is_string($digits) || $digits === '') {
            return null;
        }

        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        // Keep a consistent E.164-like representation in UI/storage.
        return ($hasPlus ? '+' : '+') . $digits;
    }

    public function uploadAttachment($patientId)
    {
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
            return $this->failAttachmentUpload('No valid file uploaded.');
        }

        $totalSize = 0;
        foreach ($files as $file) {
            if (!$file || !$file->isValid()) {
                return $this->failAttachmentUpload('One or more files are invalid.');
            }
            $validation = $this->validateAttachmentFile($file, $clinicId);
            if (!$validation['ok']) {
                return $this->failAttachmentUpload($validation['message']);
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
            $message = $count === 1 ? lang('UI.patientUploadSucceeded') : lang('UI.patientUploadsSucceeded', [$count]);

            return $this->handleAttachmentSuccess($message);
        } catch (\App\Services\PatientWriteUnconfirmed $e) {
            $reference = bin2hex(random_bytes(12));
            log_message('error', 'PATIENT_UPLOAD_UNCONFIRMED reference={reference} attachments={attachments}', [
                'reference' => $reference, 'attachments' => implode(',', $attachmentIds),
            ]);
            return $this->failAttachmentUpload(lang('UI.patientUploadUnconfirmed', [$reference]), 409);
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }

            log_message('error', 'Patient attachment upload failed: event=PATIENT_ATTACHMENT_UPLOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->failAttachmentUpload(lang('UI.patientUploadFailed'));
        }
    }

    public function deleteAttachment($patientId, $attachmentId)
    {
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

        $attachment = $this->attachmentModel
            ->where('entity_type', 'patient')
            ->where('entity_id', $patientId)
            ->where('purpose', 'attachment')
            ->find($attachmentId);

        if (!$attachment) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Attachment not found');
        }

        $this->storageService->delete($attachmentId, $clinicId);

        $this->activityLogger->logPatientActivity(
            'attachment_delete',
            $patientId,
            "Attachment '{$attachment['original_name']}' deleted"
        );

        return $this->handleAttachmentSuccess('Attachment deleted.');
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
            return ['ok' => false, 'message' => 'Unsupported file type.'];
        }

        $mime = (string) $file->getMimeType();
        if (!in_array($mime, $allowedMimes, true)) {
            // Allow docx/xlsx that present as zip
            if (!in_array($extension, ['docx', 'xlsx', 'zip'], true) || !in_array($mime, ['application/zip', 'application/x-zip-compressed'], true)) {
                return ['ok' => false, 'message' => 'Unsupported file format.'];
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
            return ['ok' => false, 'message' => 'File exceeds the maximum allowed size.'];
        }

        return ['ok' => true];
    }

    private function handleAttachmentSuccess(string $message)
    {
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => true, 'message' => $message]);
        }

        return redirect()->back()
            ->with('success', $message)
            ->with('attachments_flash', '1');
    }

    private function failAttachmentUpload(string $message, int $status = 400)
    {
        if ($this->request->isAJAX()) {
            return $this->response->setStatusCode($status)->setJSON(['success' => false, 'message' => $message]);
        }

        return redirect()->back()
            ->with('error', $message)
            ->with('attachments_flash', '1');
    }

    private function getPatientValidationRules(): array
    {
        return [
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
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $patient = $this->patientModel->findByClinic($clinicId, $id);
        
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $recovery = session()->getFlashdata($this->editRecoveryKey((int) $clinicId, (int) $id));
        if (is_array($recovery)) {
            session()->remove($this->editRecoveryKey((int) $clinicId, (int) $id));
        }
        $data = [
            'alert_revision' => $this->alertRevision($patient),
            'recovery' => $recovery,
            'title' => 'Edit Patient - ' . $patient['first_name'] . ' ' . $patient['last_name'],
            'patient' => $patient,
            'validation' => \Config\Services::validation(),
            'return_to' => $this->sanitizeInternalReturnTo(
                $this->request->getGet('return_to'),
                ['patient', 'patients', 'dashboard', 'appointment', 'appointments', 'examination', 'examinations']
            )
        ];

        return $this->view('patient/edit', $data);
    }

    public function update($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $patient = $this->patientModel->findByClinic($clinicId, $id);
        
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $rules = $this->getPatientValidationRules();

        $validationMessages = $this->getPatientValidationMessages();

        $validationData = $this->request->getPost();
        $validationData['email'] = trim((string) ($validationData['email'] ?? ''));
        if (!$this->validateData($validationData, $rules, $validationMessages)) {
            return redirect()->back()
                ->withInput()
                ->with('errors', $this->validator->getErrors())
                ->with('error', lang('UI.validationReviewHighlightedFields'));
        }

        $email = trim((string) $this->request->getPost('email'));
        if ($this->patientModel->emailExistsInClinic($email, (int) $clinicId, (int) $id)) {
            return redirect()->back()
                ->withInput()
                ->with('errors', ['email' => lang('UI.patientEmailInClinic')])
                ->with('error', lang('UI.patientEmailInClinic'));
        }

        if ($email === '') {
            $email = null;
        }

        $patientData = [
            'first_name' => $this->request->getPost('first_name'),
            'last_name' => $this->request->getPost('last_name'),
            'email' => $email,
            'phone' => $this->request->getPost('phone'),
            'date_of_birth' => $this->normalizePostedDateOnly('date_of_birth'),
            'gender' => $this->request->getPost('gender'),
            'city' => $this->request->getPost('city'),
            'notes' => $this->request->getPost('notes')
        ];

        $destination = $validationData['return_to'] ?? null;
        $returnTo = $this->sanitizeInternalReturnTo(
            is_string($destination) ? $destination : null,
            ['patient', 'patients', 'dashboard', 'appointment', 'appointments', 'examination', 'examinations']
        );
        $edit = 'patient/' . (int) $id . '/edit' . ($returnTo ? '?return_to=' . rawurlencode($returnTo) : '');
        try {
            \App\Services\PatientWriteLock::run($this->patientModel->db, (int) $clinicId, (int) $id,
                function () use ($clinicId, $id, $patientData, $validationData) {
                    if (($validationData['edit_alerts'] ?? null) === '1') {
                        $current = $this->patientModel->findByClinic($clinicId, $id);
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
        } catch (\App\Services\PatientAlertsChanged $e) {
            // Recover only the demographic fields for this actor and record. Reload every clinical field.
            $fields = array_filter(array_intersect_key($validationData, $patientData), 'is_string');
            return redirect()->to($edit)
                ->with($this->editRecoveryKey((int) $clinicId, (int) $id), $fields)
                ->with('error', lang('UI.patientAlertsChanged'));
        } catch (\App\Services\PatientWriteUnconfirmed $e) {
            return redirect()->to($edit)->with('error', lang('UI.patientWriteUnconfirmed'));
        } catch (\Throwable $e) {
            $rawErrors = $this->patientModel->errors();
            $errors = is_array($rawErrors) ? $rawErrors : [];
            $errorFields = array_keys($errors);
            log_message('error', 'Patient update failed: event=PATIENT_UPDATE_FAILED fields={fields}', [
                'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
            ]);
            return redirect()->back()->withInput()->with('error', lang('UI.patientSaveFailed'));
        }
    }

    private function editRecoveryKey(int $clinic, int $id): string
    {
        return 'patient_edit_' . $clinic . '_' . (int) session('user_id') . '_' . $id;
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

    private function alertChanges(array $current, array $post): array
    {
        $changes = [];
        foreach ([
            'alert_has_allergies' => 'alert_allergies_details',
            'alert_taking_medications' => 'alert_medications_details',
            'alert_blood_thinners' => 'alert_blood_thinners_details',
            'alert_diabetes' => 'alert_diabetes_details',
            'alert_high_blood_pressure' => 'alert_blood_pressure_details',
            'alert_heart_condition' => 'alert_heart_condition_details',
            'alert_pregnant' => 'alert_pregnancy_details',
            'alert_anesthesia_problem' => 'alert_anesthesia_problem_details',
        ] as $flag => $detail) {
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
            $guard->deletePatient((int) $clinicId, (int) $id, function () use ($clinicId, $id, $patient) {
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

        $searchTerm = $this->request->getGet('q');
        
        if (empty($searchTerm)) {
            return redirect()->to('/patient');
        }

        $data = [
            'title' => 'Search Results for: ' . $searchTerm,
            'patients' => $this->patientModel->searchPatientsByClinic($clinicId, $searchTerm),
            'search_term' => $searchTerm
        ];

        return $this->view('patient/search', $data);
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

}
