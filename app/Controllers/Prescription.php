<?php

namespace App\Controllers;

use App\Models\PrescriptionModel;
use App\Models\PatientModel;
use App\Services\ActivityLogger;
use App\Services\ClinicSchedulingSettings;
use App\Libraries\ClinicalFormRetry;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use CodeIgniter\Exceptions\PageNotFoundException;

class Prescription extends BaseController
{
    use ClinicalPrint;

    protected $prescriptionModel;
    protected $patientModel;
    protected $activityLogger;
    protected $storageService;

    protected $db;

    public function __construct()
    {
        $this->prescriptionModel = new PrescriptionModel();
        $this->patientModel = new PatientModel();
        $this->activityLogger = new ActivityLogger();
        $this->storageService = new \App\Services\StorageService();
        $this->db = \Config\Database::connect();
    }

    public function index()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $canCreate = has_permission('prescriptions', 'create');
        $retry = $canCreate ? $this->takeRetry('prescriptions') : null;
        $retryPatient = $retry ? $this->resolveActiveClinicPatient((int) $clinicId, $retry['patient_id']) : null;
        try {
            $data = [
                'treatingDoctors' => $canCreate
                    ? (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId) : [],
                'title' => 'Prescription Management',
                'prescriptions' => [], // Will be loaded via AJAX
                'total_prescriptions' => $this->prescriptionModel->where('clinic_id', $clinicId)->countAllResults(),
                'active_prescriptions' => $this->prescriptionModel->where('clinic_id', $clinicId)->where('status', 'active')->countAllResults(),
                'expired_prescriptions' => $this->prescriptionModel->where('clinic_id', $clinicId)->where('status', 'expired')->countAllResults(),
                'loadSelect2' => true  // Load Select2 for patient selection dropdowns
            ];
        } catch (\Exception $e) {
            log_message('error', 'Prescription index load failed: event=PRESCRIPTION_INDEX_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            
            // Return a simplified version
            $data = [
                'title' => 'Prescription Management',
                'prescriptions' => [],
                'total_prescriptions' => 0,
                'active_prescriptions' => 0,
                'expired_prescriptions' => 0,
                'error' => 'Unable to load prescription data. Please check the database connection.',
                'loadSelect2' => true  // Load Select2 for patient selection dropdowns
            ];
        }
        $data['retryPatient'] = $retryPatient;
        return $this->prescriptionForm('prescription/index', $data, $retry);
    }

    public function getPrescriptionsData()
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
                'prescriptions.id',
                'patients.first_name',
                'prescriptions.prescribed_date',
                'prescriptions.medication_name',
                'prescriptions.status'
            ];
            
            $orderColumnName = $columns[$orderColumn] ?? 'prescriptions.id';
            
            // Validate sort order
            $orderDir = in_array(strtolower($orderDir), ['asc', 'desc']) ? strtolower($orderDir) : 'desc';
            
            // Get total records count (scoped)
            $totalRecords = $this->prescriptionModel->countPrescriptionsByClinic($clinicId);
            
            // If no prescriptions exist, return empty result
            if ($totalRecords == 0) {
                return $this->response->setJSON([
                    'draw' => $draw,
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => []
                ]);
            }
            
            $filteredRecords = $searchValue === ''
                ? $totalRecords
                : $this->prescriptionModel->countPrescriptionsByClinic($clinicId, $searchValue);
            
            // Get data with ordering and pagination
            $prescriptions = $this->prescriptionModel->getPrescriptionsByClinic($clinicId, $length, $start, $searchValue, $orderColumnName, $orderDir);
            
            // Format data
            $data = [];
            foreach ($prescriptions as $prescription) {
                $matchedPatient = !empty($prescription['matched_patient_id']);
                $data[] = [
                    'has_patient' => $matchedPatient,
                    'can_correct_patient' => $prescription['source_appointment_id'] === null,
                    'id' => intval($prescription['id'] ?? 0),
                    'prescription_id' => 'RX-' . str_pad($prescription['id'], 6, '0', STR_PAD_LEFT),
                    'patient_name' => $matchedPatient ? trim(($prescription['first_name'] ?? '') . ' ' . ($prescription['last_name'] ?? '')) : '',
                    'patient_number' => $matchedPatient ? ($prescription['patient_number'] ?? '') : '',
                    'gender' => $matchedPatient ? ($prescription['gender'] ?? 'other') : 'other',
                    'phone' => $matchedPatient ? ($prescription['phone'] ?? '') : '',
                    'medication_name' => $prescription['medication_name'] ?? '',
                    'notes' => $prescription['notes'] ?? '',
                    'status' => $prescription['status'] ?? '',
                    'prescribed_date' => $prescription['prescribed_date'] ?? $prescription['created_at'] ?? '',
                    'prescribed_date_formatted' => formatDate($prescription['prescribed_date'] ?? $prescription['created_at'] ?? ''),
                    'patient_id' => $matchedPatient ? intval($prescription['patient_id'] ?? 0) : 0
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
            log_message('error', 'Prescription list load failed: event=PRESCRIPTION_LIST_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => lang('Prescription.error_loading_data'),
            ]);
        }
    }

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to create a prescription.');
        }

        $retry = $this->takeRetry('prescription/create');
        // A missing appointment in a retry is intentional. Never fill gaps from a different tab's URL.
        $context = $retry ?? $this->request->getGet();
        $patientId = $context['patient_id'] ?? '';
        $selectedPatient = $this->resolveActiveClinicPatient((int) $clinicId, $patientId);
        if (!$retry && $patientId !== '' && !$selectedPatient) {
            throw new PageNotFoundException('Patient not found');
        }

        try {
            $appointmentContext = (new \App\Services\ClinicalAppointmentContextService($this->db))->resolve(
                (int) $clinicId, (int) ($selectedPatient['id'] ?? 0), $context['appointment_id'] ?? null
            );
        } catch (\DomainException $e) {
            throw PageNotFoundException::forPageNotFound();
        }
        $returnTo = $this->resolveReturnTo((int) ($selectedPatient['id'] ?? 0), $context['return_to'] ?? null);
        if ($appointmentContext) {
            $returnTo = 'appointment/' . (int) $appointmentContext['id'];
        } elseif (!$returnTo && !empty($selectedPatient['id'])) {
            $returnTo = 'patient/' . (int) $selectedPatient['id'];
        }

        try {
            $doctors = (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId);
        } catch (\Exception $e) {
            log_message('error', 'PRESCRIPTION_DOCTOR_LIST_FAILED');
            $doctors = null;
        }
        $data = [
            'treatingDoctors' => $doctors,
            'visit' => $appointmentContext ?? null,
            'title' => 'Create New Prescription',
            'patients' => [], // S4-02f: No bulk preload
            'medications' => $this->getMedications(),
            'loadSelect2' => true,  // Load Select2 for patient selection dropdowns
            'selected_patient' => $selectedPatient,
            'return_to' => $returnTo
        ];

        return $this->prescriptionForm('prescription/create', $data, $retry);
    }

    private function expiryDateIso(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        if (preg_match('~^(\d{4})-(\d{2})-(\d{2})$~D', $value, $parts)) {
            return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
        }
        $format = $this->getClinicDateFormat();
        if (!in_array($format, ['d/m/Y', 'm/d/Y'], true)
            || !preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~D', $value, $parts)) {
            return null;
        }
        [$month, $day] = $format === 'm/d/Y' ? [$parts[1], $parts[2]] : [$parts[2], $parts[1]];
        return checkdate((int) $month, (int) $day, (int) $parts[3])
            ? sprintf('%04d-%02d-%02d', $parts[3], $month, $day) : null;
    }

    private function expiryCalendarRule(): \Closure
    {
        return function ($value, $data, &$error): bool {
            $error = lang('Prescription.expiry_invalid');
            return $this->expiryDateIso($value) !== null;
        };
    }

    private function retryPrescription(string|array $problem, ?array $prescription = null, bool $conflict = false)
    {
        $post = $this->request->getPost();
        $path = 'prescription/create';
        $draft = array_filter(array_intersect_key($post, array_flip([
            'instructions', 'prescribed_date', 'expiry_date', 'treating_user_id', 'status',
        ])), 'is_scalar');
        $draft['medicines'] = [];
        foreach ((array) ($post['medicines'] ?? []) as $row) {
            if (is_array($row)) {
                $draft['medicines'][] = array_filter(array_intersect_key($row, array_flip([
                    'name', 'dosage', 'frequency', 'duration',
                ])), 'is_scalar');
            }
        }

        $appointment = $post['appointment_id'] ?? '';
        $hasEvidence = isset($post['source_provider_user_id']) || isset($post['source_schedule_revision']);
        if ($prescription) {
            $path = 'prescription/' . (int) $prescription['id'] . '/edit';
        } elseif ($appointment !== '' || $hasEvidence) {
            if (!ClinicSchedulingSettings::positiveInt($appointment)) {
                throw PageNotFoundException::forPageNotFound();
            }
        } elseif (($post['source_modal'] ?? '') === 'studio_prescription_create') {
            $path = 'prescriptions';
            $draft['source_modal'] = 'studio_prescription_create';
        }

        $postedString = static fn(string $key) => is_scalar($post[$key] ?? null) ? (string) $post[$key] : null;
        $token = ClinicalFormRetry::issue(session(), $path, [
            'patient_id' => ClinicSchedulingSettings::positiveInt($post['patient_id'] ?? null),
            'record_patient_id' => (int) ($prescription['patient_id'] ?? 0),
            // Never issue a fresh review for a rejected edit.
            'record_revision' => $prescription && !$conflict ? PrescriptionModel::editRevision($prescription) : null,
            'appointment_id' => $prescription ? $prescription['source_appointment_id'] : $appointment,
            'source_provider_user_id' => $postedString('source_provider_user_id'),
            'source_schedule_revision' => $postedString('source_schedule_revision'),
            'original_treating_user_id' => $postedString('original_treating_user_id'),
            'return_to' => $postedString('return_to'),
            'draft' => $draft,
            'errors' => is_array($problem) ? $problem : [],
            'error' => is_string($problem) ? $problem : null,
        ]);
        return redirect()->to(base_url($path . '?retry=' . $token));
    }

    private function takeRetry(string $path): ?array
    {
        return ClinicalFormRetry::take(session(), $path, $this->request->getGet('retry'));
    }

    private function prescriptionForm(string $view, array $data, ?array $retry): string
    {
        $draft = $retry['draft'] ?? [];
        $errors = $retry['errors'] ?? [];
        if ($retry) {
            $visit = $data['visit'] ?? null;
            $current = (int) ($data['prescription']['treating_user_id'] ?? 0);
            $changed = ($visit && ($retry['source_schedule_revision'] !== (string) ($visit['schedule_revision'] ?? '')
                || $retry['source_provider_user_id'] !== (string) (int) ($visit['provider_user_id'] ?? 0)))
                || (isset($data['prescription']) && $retry['original_treating_user_id'] !== (string) $current);
            $eligible = array_map('intval', array_column($data['treatingDoctors'] ?? [], 'user_id'));
            if ($current) {
                $eligible[] = $current; // An existing prescription may retain its historical clinician.
            }
            $selection = $draft['treating_user_id'] ?? '';
            if ($changed || ($selection !== '' && !in_array(ClinicSchedulingSettings::positiveInt($selection), $eligible, true))) {
                unset($draft['treating_user_id']);
                $message = lang($changed
                    ? ($visit ? 'DoctorScheduleSettings.changedVisit' : 'DoctorScheduleSettings.changedDoctor')
                    : 'DoctorScheduleSettings.invalidDoctor');
                if ($retry['error'] !== $message) {
                    $errors['treating_user_id'] = $message;
                }
            }
        }

        $data['languageRetry'] ??= $retry['languageRetry'] ?? null;
        if ($retry) {
            $retry['draft'] = $draft;
            $retry['errors'] = $errors;
        }
        return ClinicalFormRetry::render(session(), $retry, fn() => $this->view($view, $data));
    }

    public function store()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $rules = [
            'patient_id' => 'required|integer',
            'instructions' => 'permit_empty|min_length[10]',
            'prescribed_date' => 'required|valid_date',
            'expiry_date' => ['required', $this->expiryCalendarRule()],
        ];

        if (!$this->validate($rules, [
            'expiry_date' => ['required'=>'Prescription.expiry_required'],
            'instructions' => ['min_length' => 'Prescription.instructions_min_length'],
        ])) {
            return $this->retryPrescription($this->validator->getErrors());
        }

        $patient = $this->resolveActiveClinicPatient((int) $clinicId, $this->request->getPost('patient_id'));
        if (!$patient) {
            return $this->retryPrescription('Selected patient does not belong to the active clinic.');
        }

        // Get medicines data
        $medicines = $this->request->getPost('medicines');
        
        if (empty($medicines) || !is_array($medicines)) {
            return $this->retryPrescription('Please add at least one medicine to the prescription.');
        }

        // Validate medicines
        foreach ($medicines as $index => $medicine) {
            if (empty($medicine['name']) || empty($medicine['dosage']) || empty($medicine['frequency']) || empty($medicine['duration'])) {
                return $this->retryPrescription('Please fill in all medicine details completely.');
            }
        }

        // Create prescription with medicines as JSON
        $medicinesJson = json_encode(array_values($medicines));
        
        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser ? (int) $currentUser->id : (session()->get('user_id') ? (int) session()->get('user_id') : null);

        $prescriptionData = [
            'clinic_id' => $clinicId,
            'patient_id' => (int) $patient['id'],
            'medication_name' => $medicinesJson, // Store as JSON
            'dosage' => '', // Not used in new structure
            'frequency' => '', // Not used in new structure
            'duration' => '', // Not used in new structure
            'instructions' => $this->request->getPost('instructions') ?: '',
            'prescribed_date' => $this->normalizePostedDateOnly('prescribed_date'),
            'expiry_date' => $this->expiryDateIso($this->request->getPost('expiry_date')),
            'status' => 'active',
            'created_by' => $currentUserId,
        ];

        try {
            $context = new \App\Services\ClinicalAppointmentContextService($this->db);
            $visit = $context->resolve((int) $clinicId, (int) $patient['id'], $this->request->getPost('appointment_id'));
            $prescriptionData['source_appointment_id'] = $visit['id'] ?? null;
            $inserted = $context->insert(
                $this->prescriptionModel, (int) $clinicId, $prescriptionData, $visit, (array) $this->request->getPost(), null,
                function ($prescriptionId) use ($patient, $medicines) {
                    $patientName = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')) ?: 'Unknown Patient';

                    // Count medicines for description
                    $medicineCount = count($medicines);

                    // Log the prescription creation activity
                    return $this->activityLogger->logPrescriptionActivity(
                        'create',
                        $prescriptionId,
                        "New prescription created for {$patientName} with {$medicineCount} medication(s)"
                    );
                }
            );
        } catch (\DomainException $e) {
            return $this->retryPrescription($e->getMessage());
        }
        if ($inserted) {
            $prescriptionId = $this->prescriptionModel->getInsertID();
            $returnTo = $visit ? 'appointment/' . (int) $visit['id'] : $this->resolveReturnTo((int) $prescriptionData['patient_id'], $this->request->getPost('return_to'));
            return $this->redirectAfterClinicalSave((int) $prescriptionData['patient_id'], 'prescription', $returnTo)
                ->with('success', lang('Studio.noticePrescriptionCreated'));
        } else {
            return $this->retryPrescription('Failed to create prescription. Please check your input and try again.');
        }
    }

    /** Screen and print must identify the same current, clinic-scoped patient. */
    private function prescriptionForDisplay(int $clinicId, int $id): array
    {
        $record = $this->prescriptionModel
            ->select('prescriptions.*, patients.patient_id as patient_number, patients.first_name, patients.last_name,
                patients.phone, patients.email, patients.date_of_birth, patients.gender,
                users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('patients', 'patients.id = prescriptions.patient_id AND patients.clinic_id = prescriptions.clinic_id')
            ->join('users', 'users.id = prescriptions.created_by', 'left')
            ->where('prescriptions.clinic_id', $clinicId)
            ->where('patients.clinic_id', $clinicId)
            ->where('patients.deleted_at', null)
            ->where('prescriptions.deleted_at', null)
            ->where('prescriptions.id', $id)
            ->first();
        return $record ?: throw new \CodeIgniter\Exceptions\PageNotFoundException('Prescription not found');
    }

    private function hasPrescriptionFiles(int $clinic, int $id, bool $lock): bool
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('file_attachments'));
        return $this->db->query("SELECT id FROM $table WHERE clinic_id=? AND entity_type='prescription' AND entity_id=? LIMIT 1"
            . ($lock ? ' FOR UPDATE NOWAIT' : ''), [$clinic, $id])->getRowArray() !== null;
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $prescription = $this->prescriptionForDisplay((int) $clinicId, (int) $id);

        $data = [
            'versions' => (new \App\Services\ClinicalVersions($this->db))->page('prescription', $prescription, $this->request->getGet('versions')),
            'title' => lang('Prescription.details_title'),
            'prescription' => $prescription,
            'hasFiles' => has_permission('prescriptions', 'delete') && $this->hasPrescriptionFiles((int) $clinicId, (int) $id, false),
            'command_revision' => \App\Services\ClinicalActionRevision::forRecord('prescription', $prescription),
            'return_to' => \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'prescriptions')
                ?? $this->resolveReturnTo((int) $prescription['patient_id'], $this->request->getGet('return_to')),
        ];

        return $this->view('prescription/show', $data);
    }

    private function resolveReturnTo(int $patientId, $returnToRaw): ?string
    {
        $returnTo = $this->sanitizeInternalReturnTo(is_string($returnToRaw) ? $returnToRaw : null, ['patient', 'patients', 'prescription', 'prescriptions']);
        if (!$returnTo) {
            return null;
        }

        if (preg_match('#^(prescription|prescriptions)(\\?|$)#', $returnTo)) {
            return $returnTo;
        }
        if (preg_match('#^patients(?:\?|$)#', $returnTo)
            || \App\Libraries\PatientHistoryReturn::isDestination($patientId, $returnTo)) {
            return has_permission('patients', 'view') ? $returnTo : null;
        }

        return null;
    }

    private function editDestination(int $id, int $patientId, mixed $target): ?string
    {
        return $target === 'prescription/' . $id ? $target
            : (\App\Services\DoctorWorkspace::returnTarget($target, 'prescriptions')
                ?? $this->resolveReturnTo($patientId, $target));
    }

    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to edit prescriptions.');
        }

        $prescription = $this->prescriptionModel->where('clinic_id', $clinicId)->where('deleted_at', null)->find($id);
        
        if (!$prescription) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Prescription not found');
        }

        $retry = $this->takeRetry('prescription/' . (int) $id . '/edit');
        if ($retry && ($retry['record_patient_id'] !== (int) $prescription['patient_id']
            || $retry['appointment_id'] !== $prescription['source_appointment_id'])) {
            throw new PageNotFoundException('Prescription not found');
        }
        $revision = PrescriptionModel::editRevision($prescription);
        $returnTo = $retry ? $retry['return_to'] : $this->request->getGet('return_to');
        // The URL's token is spent. Keep the rotated link even when discarding the stale draft.
        $languageRetry = $retry['languageRetry'] ?? null;
        $reviewRequired = $retry && !RecordRevision::matches($retry['record_revision'] ?? null, $revision);
        if ($reviewRequired) {
            if ($retry['patient_id'] === (int) $prescription['patient_id']) {
                $conflict = $retry['draft'];
            }
            $retry = null;
        }
        $owner = $this->resolveActiveClinicPatient((int) $clinicId, $prescription['patient_id']);
        $patient = $retry && $retry['patient_id'] !== (int) $prescription['patient_id']
            ? $this->resolveActiveClinicPatient((int) $clinicId, $retry['patient_id']) : $owner;
        if ($prescription['source_appointment_id'] !== null && (!$owner || !$patient || $patient['id'] !== $owner['id'])) {
            throw new PageNotFoundException('Prescription not found');
        }

        // Unlinked records keep the correction picker. Never send an unmatched patient ID to the browser.
        if (!$owner) {
            $unmatchedPatient = ClinicalFormRetry::issue(session(), 'prescription/' . (int) $id . '/update', [
                'record_patient_id' => (string) $prescription['patient_id'],
                'record_revision' => $revision,
            ]);
            unset($prescription['patient_id']);
        }
        $data = [
            'reviewRequired' => $reviewRequired,
            'conflictDraft' => $owner ? ($conflict ?? []) : [],
            'languageRetry' => $languageRetry,
            'record_revision' => $owner ? $revision : null,
            'treatingDoctors' => (new \App\Services\ProviderDirectoryService($this->db))->listForClinic((int) $clinicId),
            'title' => 'Edit Prescription',
            'prescription' => $prescription,
            'unmatchedPatient' => $unmatchedPatient ?? null,
            'patients' => $patient ? [$patient] : [],
            'medications' => $this->getMedications(),
            'loadSelect2' => true,
            'return_to' => $this->editDestination((int) $id, (int) ($prescription['patient_id'] ?? 0), $returnTo)
        ];

        return $this->prescriptionForm('prescription/edit', $data, $retry);
    }

    public function update($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $prescription = $this->prescriptionModel->where('clinic_id', $clinicId)->where('deleted_at', null)->find($id);
        
        if (!$prescription) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Prescription not found');
        }
        $input = $this->request->getPost();
        $input['record_revision'] = $this->reviewedRecordRevision();
        $owner = $this->resolveActiveClinicPatient((int) $clinicId, $prescription['patient_id']);
        if (!$owner) {
            // A guessed raw ID must not distinguish an unmatched owner from any other patient.
            if ($prescription['source_appointment_id'] !== null || !isset($input['unmatched_patient'])) {
                throw new PageNotFoundException();
            }
            $evidence = ClinicalFormRetry::take(session(), 'prescription/' . (int) $id . '/update',
                $input['unmatched_patient'], languageSwitch: false);
            $input['original_patient_id'] = $evidence['record_patient_id'];
            $input['record_revision'] = $evidence['record_revision'] ?? null;
        } elseif (isset($input['unmatched_patient'])) {
            throw new PageNotFoundException();
        }
        ClinicalFormRetry::checkPatient($prescription, $input);
        $returnTo = $this->editDestination((int) $id, (int) ($owner['id'] ?? 0), $input['return_to'] ?? null);
        $reviewPath = 'prescription/' . (int) $id . '/edit' . ($returnTo ? '?' . http_build_query(['return_to'=>$returnTo]) : '');
        $conflict = fn() => $owner && ($input['compare_conflict'] ?? '') === '1' && !$this->request->isAJAX()
            ? $this->retryPrescription([], $prescription, conflict: true)
            : $this->clinicalCommandFailure($reviewPath);
        if (!RecordRevision::matches($input['record_revision'], PrescriptionModel::editRevision($prescription))) {
            return $conflict();
        }

        $rules = [
            'patient_id' => 'required|integer',
            'instructions' => 'permit_empty|min_length[10]',
            'prescribed_date' => 'required|valid_date',
            'expiry_date' => ['if_exist', 'required', $this->expiryCalendarRule()],
            'status' => 'required|in_list[active,expired,cancelled,pending]',
        ];

        if (!$this->validate($rules, [
            'expiry_date' => ['required'=>'Prescription.expiry_required'],
            'instructions' => ['min_length' => 'Prescription.instructions_min_length'],
        ])) {
            return $this->retryPrescription($this->validator->getErrors(), $prescription);
        }

        $patientId = ClinicSchedulingSettings::positiveInt($input['patient_id'] ?? null);
        $patient = $patientId === (int) $prescription['patient_id']
            ? $owner : $this->resolveActiveClinicPatient((int) $clinicId, $patientId);
        if (!$patient) {
            return $this->retryPrescription('Selected patient does not belong to the active clinic.', $prescription);
        }

        // Get medicines data
        $medicines = $this->request->getPost('medicines');
        
        if (empty($medicines) || !is_array($medicines)) {
            return $this->retryPrescription('Please add at least one medicine to the prescription.', $prescription);
        }

        // Validate medicines
        foreach ($medicines as $index => $medicine) {
            if (empty($medicine['name']) || empty($medicine['dosage']) || empty($medicine['frequency']) || empty($medicine['duration'])) {
                return $this->retryPrescription('Please fill in all medicine details completely.', $prescription);
            }
        }

        // Create prescription with medicines as JSON
        $medicinesJson = json_encode(array_values($medicines));
        
        $prescriptionData = [
            'patient_id' => (int) $patient['id'],
            'medication_name' => $medicinesJson, // Store as JSON
            'dosage' => '', // Not used in new structure
            'frequency' => '', // Not used in new structure
            'duration' => '', // Not used in new structure
            'instructions' => $this->request->getPost('instructions') ?? $prescription['instructions'] ?? null,
            'prescribed_date' => $this->normalizePostedDateOnly('prescribed_date'),
            'status' => $this->request->getPost('status'),
        ];
        if (array_key_exists('expiry_date', $this->request->getPost())) {
            $prescriptionData['expiry_date'] = $this->expiryDateIso($this->request->getPost('expiry_date'));
        }

        try {
            $updated = $this->prescriptionModel->updateForPatient(
                (int) $clinicId, (int) $id, $prescriptionData, $input,
                function ($id) use ($patient, $medicines, $prescriptionData, $prescription, $clinicId) {
                    if ((int) $prescription['patient_id'] !== (int) $patient['id']
                        && $this->hasPrescriptionFiles((int) $clinicId, (int) $id, true)) {
                        throw new \App\Services\ClinicalRecordChanged();
                    }
                    $patientName = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')) ?: 'Unknown Patient';

                    // Count medicines for description
                    $medicineCount = count($medicines);

                    // Log the prescription update activity
                    return $this->activityLogger->logPrescriptionActivity(
                        'update',
                        $id,
                        "Prescription updated for {$patientName} with {$medicineCount} medication(s) - Status: {$prescriptionData['status']}"
                    );
                },
                (int)$this->ionAuth->getUserId()
            );
        } catch (\App\Services\ClinicalRecordChanged) {
            return redirect()->to(base_url($reviewPath))->with('error', lang('ClinicalReview.linked'));
        } catch (RecordChanged) {
            return $conflict();
        } catch (\DomainException $e) {
            return $this->retryPrescription($e->getMessage(), $prescription);
        }

        if ($updated) {
            $target = $this->request->getPost('return_to');
            $returnTo = $this->editDestination((int) $id, (int) $prescriptionData['patient_id'], $target);
            return $this->redirectAfterClinicalSave((int) $prescriptionData['patient_id'], 'prescription', $returnTo)
                ->with('success', lang('Studio.noticePrescriptionUpdated'));
        } else {
            return $this->retryPrescription('Failed to update prescription. Please check your input and try again.', $prescription);
        }
    }

    public function delete($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $prescription = $this->prescriptionModel->where('clinic_id', $clinicId)->where('deleted_at', null)->find($id);
        
        if (!$prescription) {
            return $this->clinicalCommandFailure('prescription', 200, 'recordUnavailable');
        }

        $clinicId = (int) $clinicId;
        $id = (int) $id;
        $revision = $this->reviewedRecordRevision();
        if ($revision === '') {
            return $this->clinicalCommandFailure('prescription/'.$id);
        }
        try {
            \App\Services\ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $id, $revision, $prescription) {
                \App\Services\ClinicalWriteTransaction::lockParents($this->db, $clinicId, $prescription['patient_id'], null);
                $locked = \App\Services\ClinicalWriteTransaction::lockPrescriptionForDelete($this->db, $clinicId, $id);
                if (!$locked || (int) $locked['patient_id'] !== (int) $prescription['patient_id']) {
                    throw new \App\Services\ClinicalRecordChanged();
                }
                \App\Services\ClinicalActionRevision::check($revision, 'prescription', $locked);
                if ($this->hasPrescriptionFiles($clinicId, $id, true)) {
                    throw new \App\Services\ClinicalRecordChanged();
                }
                $patient = $this->patientModel->where('clinic_id', $clinicId)->find($locked['patient_id']);
                $name = trim(($patient['first_name'] ?? '').' '.($patient['last_name'] ?? ''));
                if (!$this->prescriptionModel->where('clinic_id', $clinicId)->delete($id)
                    || !$this->activityLogger->logPrescriptionActivity('delete', $id,
                        "Prescription deleted for {$name} - Status was: {$locked['status']}")) {
                    throw new \RuntimeException('Prescription removal not recorded.');
                }
            }, true);
        } catch (\App\Services\ClinicalRecordChanged) {
            return $this->clinicalCommandFailure('prescription/'.$id);
        } catch (\App\Services\PatientWriteUnconfirmed) {
            return $this->clinicalCommandFailure('prescriptions', 503, 'commandUnknown');
        } catch (\Throwable $e) {
            log_message('error', 'Prescription deletion failed: {exception}', ['exception'=>get_class($e)]);
            return $this->clinicalCommandFailure('prescription/'.$id, 422, 'deleteFailed');
        }

        $message = lang('Studio.noticePrescriptionDeleted');
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => true, 'message' => $message]);
        }
        $returnTo = $this->sanitizeInternalReturnTo(
            (string) ($this->request->getPost('return_to') ?: $this->request->getGet('return_to')),
            ['patient', 'patients', 'prescription', 'prescriptions']
        );
        return redirect()->to(base_url($returnTo ?: 'prescription'))->with('success', $message);
    }

    public function remove($id)
    {
        return $this->delete($id);
    }

    public function print($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic.');
        }

        $prescription = $this->prescriptionForDisplay((int) $clinicId, (int) $id);

        $data = [
            'title' => 'Print Prescription',
            'prescription' => $prescription,
            'clinic' => settings()->getClinicInfo()
        ];

        $html = view('prescription/print', $data);
        
        $fileName = 'prescription_' . str_pad($prescription['id'], 6, '0', STR_PAD_LEFT) . '.html';
        return $this->printDocument($html, $fileName, (int) $clinicId, 'prescription', (int) $id, 'prescription_print');
    }

    public function getPrescriptionStats()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $monthStart = date('Y-m-01');
        $monthEnd = date('Y-m-t');

        $stats = [
            'total' => $this->prescriptionModel->where('clinic_id', $clinicId)->countAllResults(),
            'active' => $this->prescriptionModel->where('clinic_id', $clinicId)->where('status', 'active')->countAllResults(),
            'expired' => $this->prescriptionModel->where('clinic_id', $clinicId)->where('status', 'expired')->countAllResults(),
            'cancelled' => $this->prescriptionModel->where('clinic_id', $clinicId)->where('status', 'cancelled')->countAllResults(),
            'monthly' => $this->prescriptionModel->where('clinic_id', $clinicId)->where('prescribed_date >=', $monthStart)->where('prescribed_date <=', $monthEnd)->countAllResults(),
        ];

        return $this->response->setJSON($stats);
    }

    private function resolveActiveClinicPatient(int $clinicId, mixed $rawPatientId): ?array
    {
        if ((!is_int($rawPatientId) && !is_string($rawPatientId))
            || !preg_match('/^[1-9][0-9]*$/D', (string) $rawPatientId)
            || strlen((string) $rawPatientId) > 10
            || (float) $rawPatientId > 2147483647) {
            return null;
        }

        $patientId = (int) $rawPatientId;
        if ($clinicId <= 0 || $patientId <= 0) {
            return null;
        }

        return $this->patientModel->where('clinic_id', $clinicId)->where('deleted_at', null)->find($patientId);
    }

    private function getMedications()
    {
        return [
            'amoxicillin' => 'Amoxicillin',
            'ibuprofen' => 'Ibuprofen',
            'acetaminophen' => 'Acetaminophen',
            'clindamycin' => 'Clindamycin',
            'metronidazole' => 'Metronidazole',
            'diclofenac' => 'Diclofenac',
            'naproxen' => 'Naproxen',
            'other' => 'Other Medication',
        ];
    }
}
