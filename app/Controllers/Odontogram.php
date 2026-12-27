<?php

namespace App\Controllers;

use App\Libraries\RecordChanged;
use App\Models\OdontogramModel;
use App\Services\ExaminationNoteGovernanceService;
use App\Services\OdontogramReview;
use App\Services\ChartEvidence;
use App\Services\ClinicalHtmlArchive;
use App\Models\PatientModel;
use App\Models\ExaminationModel;
use CodeIgniter\Exceptions\PageNotFoundException;

class Odontogram extends BaseController
{
    use ClinicalPrint;

    protected $odontogramModel;
    protected $patientModel;
    protected $examinationModel;
    protected $storageService;

    public function __construct()
    {
        $this->odontogramModel = new OdontogramModel();
        $this->patientModel = new PatientModel();
        $this->examinationModel = new ExaminationModel();
        $this->storageService = new \App\Services\StorageService();
    }

    public function list()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $data = [
            'title' => 'Odontogram Management',
        ];

        return $this->view('odontogram/list', $data);
    }

    public function getPatientsData()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $request = $this->request;
            
            // DataTables parameters
            $draw = intval($request->getPost('draw'));
            $start = intval($request->getPost('start'));
            $length = max(1, min(200, (int) ($request->getPost('length') ?? 100)));
            $searchValue = $request->getPost('search')['value'] ?? '';
            $orderColumn = intval($request->getPost('order')[0]['column'] ?? 0);
            $orderDir = strtolower($request->getPost('order')[0]['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

            $patients = $this->patientModel->getOdontogramPatients(
                $clinicId,
                $searchValue,
                $orderColumn,
                $orderDir,
                $start,
                $length
            );

            $totalRecords = $this->patientModel->countOdontogramPatients($clinicId);
            $filteredRecords = $this->patientModel->countOdontogramPatients($clinicId, $searchValue);

            // Format data for DataTables
            $data = [];
            foreach ($patients as $patient) {
                $age = 'N/A';
                if (isset($patient['age']) && $patient['age']) {
                    $age = $patient['age'] . ' years';
                } elseif (!empty($patient['date_of_birth'])) {
                    try {
                        $dob = new \DateTime($patient['date_of_birth']);
                        $now = new \DateTime();
                        $age = $now->diff($dob)->y . ' years';
                    } catch (\Exception $e) {
                        $age = 'N/A';
                    }
                }

                $data[] = [
                    'name' => trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')),
                    'contact' => [
                        'phone' => $patient['phone'] ?? 'N/A',
                        'email' => $patient['email'] ?? 'N/A'
                    ],
                    'patient_id' => $patient['patient_id'] ?? 'N/A',
                    'age' => $age,
                    'last_visit' => isset($patient['last_visit']) && $patient['last_visit'] ? date('M d, Y', strtotime($patient['last_visit'])) : 'Never',
                    'created_at' => isset($patient['created_at']) && $patient['created_at'] ? date('M d, Y', strtotime($patient['created_at'])) : 'Unknown',
                    'id' => $patient['id'] ?? 0
                ];
            }

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'data' => $data
            ]);
            
        } catch (\Exception $e) {
            // Log the error for debugging
            log_message('error', 'ODONTOGRAM_PATIENT_LIST_FAILED');
            
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Error: ' . $e->getMessage()
            ]);
        }
    }

    private function chart($patientId, $visit)
    {
        $clinic = (int) session('active_clinic_id');
        if (!$clinic || (!is_int($patientId) && !is_string($patientId)) || !preg_match('/^[1-9][0-9]*$/D', (string) $patientId)
            || (string) (int) $patientId !== (string) $patientId) {
            throw PageNotFoundException::forPageNotFound();
        }
        $patient = $this->patientModel->where('clinic_id', $clinic)->find((int) $patientId);
        if (!$patient) {
            throw PageNotFoundException::forPageNotFound();
        }
        $exam = null;
        if ($visit !== null) {
            if (!is_string($visit) || (string) (int) $visit !== $visit || (int) $visit < 1) {
                throw PageNotFoundException::forPageNotFound();
            }
            $exam = $this->examinationModel->where(['clinic_id' => $clinic, 'patient_id' => $patientId])->find((int) $visit);
            if (!$exam) {
                throw PageNotFoundException::forPageNotFound();
            }
        }
        try {
            if ($exam && \App\Services\ExaminationError::blocked($this->examinationModel->db, $clinic, (int)$visit, false)) {
                throw new \DomainException();
            }
            $rows = $exam
                ? $this->odontogramModel->getEffectiveOdontogramForExamination((int) $patientId, (int) $visit)
                : $this->odontogramModel->getOdontogramByPatient($patientId);
            if (!ChartEvidence::valid($rows)) {
                throw new \DomainException();
            }
        } catch (\DomainException $error) {
            return $this->response->noCache()->setStatusCode(409)->setJSON(['error' => lang('Studio.chartConflict')]);
        }
        return [
            'clinic_id' => $clinic, 'patient' => $patient, 'examination' => $exam,
            'examination_id' => $exam ? (int) $visit : null, 'odontogram' => $rows,
            'stats' => $this->odontogramModel->buildStatsFromRows($rows),
            'condition_types' => ChartEvidence::labels(),
        ];
    }

    public function index($patientId)
    {
        $data = $this->chart($patientId, $this->request->getGet('examination_id'));
        if (!is_array($data)) {
            return $data;
        }
        $patient = $data['patient'];
        $data['chart_signed'] = $this->signedVisit($data);
        $data['tooth_revisions'] = $this->toothRevisions($data);
        $data['title'] = lang('Studio.chart') . ' · ' . $patient['first_name'] . ' ' . $patient['last_name'];
        $data['return_to'] = $this->sanitizeInternalReturnTo($this->request->getGet('return_to'),
            ['patient', 'patients', 'examination', 'odontogram']);
        return $this->view('odontogram/index', $data);
    }

    private function signedVisit(array $data): bool
    {
        return $data['examination_id'] !== null && (new ExaminationNoteGovernanceService())
            ->isSigned($data['clinic_id'], $data['examination_id']);
    }

    private function toothRevisions(array $data): array
    {
        return OdontogramReview::revisions($data['clinic_id'], (int) $data['patient']['id'],
            $data['examination_id'], $data['odontogram']);
    }

    public function updateTooth()
    {
        return $this->changeTeeth(false);
    }

    public function resetTooth()
    {
        return $this->changeTeeth(true);
    }

    private function changeTeeth(bool $reset)
    {
        $visit = $this->request->getPost('examination_id');
        $numbers = $this->request->getPost('tooth_number');
        if (!session('user_id') || (!is_array($numbers) && (!is_string($numbers)
            || !preg_match('/^[1-9][0-9]?$/D', $numbers) || $numbers > 32))) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false]);
        }
        $data = $this->chart($this->request->getPost('patient_id'), $visit === '' ? null : $visit);
        if (!is_array($data)) {
            return $data;
        }
        if ($this->signedVisit($data)) {
            return $this->response->noCache()->setStatusCode(409)->setJSON([
                'success' => false, 'error' => lang('Odontogram.signed'), 'signed' => true,
            ]);
        }
        try {
            $selection = OdontogramReview::selection($numbers, $this->request->getPost('tooth_revision'),
                $this->request->getPost('tooth_count'));
            $values = null;
            if (!$reset) {
                $values = $this->request->getPost(['condition_type', 'condition_description', 'treatment_notes', 'treatment_status']);
                $values['created_by'] = (int) session('user_id');
                if (($values['treatment_status'] ?? '') === '') {
                    $values['treatment_status'] = null;
                }
                if (!ChartEvidence::valid([['tooth_number' => array_key_first($selection)] + $values])) {
                    return $this->response->setStatusCode(400)->setJSON(['success' => false]);
                }
            }
            $saved = $this->odontogramModel->changeTeeth((int) $data['patient']['id'], $data['examination_id'],
                $selection, $values);
        } catch (RecordChanged) {
            return $this->response->noCache()->setStatusCode(409)->setJSON([
                'success' => false, 'error' => lang('Odontogram.stale'), 'review_required' => true,
            ]);
        }
        return $this->response->noCache()->setJSON(['success' => $saved]);
    }

    public function getToothCondition()
    {
        $data = $this->chart($this->request->getGet('patient_id'), $this->request->getGet('examination_id'));
        if (!is_array($data)) {
            return $data;
        }
        $key = $this->request->getGet('tooth_number');
        if (!is_string($key) || !preg_match('/^[1-9][0-9]?$/D', $key) || $key > 32) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false]);
        }
        return $this->response->noCache()->setJSON(array_column($data['odontogram'], null, 'tooth_number')[$key] ?? null);
    }

    public function getOdontogramData($patientId)
    {
        $data = $this->chart($patientId, $this->request->getGet('examination_id'));
        if (!is_array($data)) {
            return $data;
        }
        $patient = $data['patient'];
        $data['tooth_revisions'] = $this->toothRevisions($data);
        unset($data['examination'], $data['condition_types']);
        $data['patient'] = ['id' => (int) $patientId, 'name' => trim($patient['first_name'].' '.$patient['last_name']),
            'patient_id' => $patient['patient_id']];
        $data['scope'] = $data['examination_id'] ? 'current_visit' : 'current_baseline';
        return $this->response->noCache()->setJSON($data);
    }

    public function previewSvg($patientId)
    {
        $data = $this->chart($patientId, $this->request->getGet('examination_id'));
        if (!is_array($data)) {
            return $data;
        }
        $svg = ChartEvidence::preview($data['odontogram']);
        if (!$svg) {
            throw PageNotFoundException::forPageNotFound();
        }
        return $this->response->noCache()->setContentType('image/svg+xml')->setBody($svg);
    }

    public function print($patientId)
    {
        return $this->outputChart($patientId, 'print');
    }

    public function export($patientId)
    {
        return $this->outputChart($patientId, 'export');
    }

    public function pdf($patientId)
    {
        return $this->outputChart($patientId, 'pdf');
    }

    public function downloadPdf($patientId)
    {
        return $this->outputChart($patientId, 'download-pdf');
    }

    private function outputChart($patientId, string $action)
    {
        $actor = (int) session('user_id');
        if (!$actor || !$this->hasPermission('patients', 'view')) {
            return $this->response->setStatusCode(403);
        }
        $active = (int) session('active_clinic_id');
        $impersonating = session('is_impersonating') === true
            && (int) session('impersonated_clinic_id') === $active
            && $this->permissionService->isSuperAdmin($actor);
        if (session('global_mode') === true || !$active
            || (!$impersonating && !$this->permissionService->getTenantRoleId($actor, $active))) {
            return $this->response->setStatusCode(403);
        }
        $visitQuery = $this->request->getGet('examination_id');
        $visitBody = $this->request->is('post') ? $this->request->getPost('examination_id') : null;
        if ($visitBody !== null && $visitQuery !== null && $visitBody !== $visitQuery) {
            throw PageNotFoundException::forPageNotFound();
        }
        $data = $this->chart($patientId, $visitQuery ?? $visitBody);
        if (!is_array($data)) {
            return $data;
        }
        $clinic = $data['clinic_id'];
        $id = (int) $patientId;
        $visit = $data['examination_id'];
        $response = $this->response->noCache()->setContentType('text/html');
        if (!$this->request->is('post')) {
            $data['action'] = $action;
            return $response->setBody(view('odontogram/confirm', $data));
        }
        $key = $this->request->getPost('print_request');
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            return $response->setStatusCode(400);
        }
        $purpose = $action === 'download-pdf' ? 'odontogram_pdf_download' : 'odontogram_' . $action;
        $name = $purpose . '_' . $id . ($visit ? '_visit_' . $visit : '') . '.html';
        $view = match ($action) {
            'print' => 'print', 'export' => 'export', default => 'pdf',
        };
        $render = fn() => view('odontogram/' . $view, $data + [
            'svg' => ChartEvidence::preview($data['odontogram']), 'clinic' => settings()->getClinicInfo(),
        ]);
        if ($action === 'print') {
            return $this->printDocument($render(), $name, $clinic, 'patient', $id, $purpose);
        }
        try {
            $archive = (new ClinicalHtmlArchive($this->storageService))->deliver($key, $clinic, $actor,
                'patient', $id, $purpose, $name, ['examination_id' => $visit], $render);
        } catch (\Throwable $error) {
            log_message('warning', 'Chart export unavailable for patient {id}', ['id' => $id]);
            return $response->setStatusCode(409)->setBody(esc(lang('Studio.chartOutputError')));
        }
        if ($action === 'download-pdf') {
            return $response->download($name, $archive['html'])
                ->setContentType('application/octet-stream')
                ->setHeader('X-Content-Type-Options', 'nosniff')->noCache();
        }
        return $response->setBody($archive['html']);
    }
}
