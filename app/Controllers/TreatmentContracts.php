<?php

namespace App\Controllers;

use App\Models\PatientModel;
use App\Models\TreatmentContractModel;
use App\Models\TreatmentContractItemModel;
use App\Models\TreatmentContractOdontogramSnapshotModel;
use App\Models\TreatmentContractSignatureModel;
use App\Models\OdontogramModel;
use App\Models\ExaminationModel;
use App\Models\ClinicModel;
use App\Services\PlanGuard;
use App\Services\StorageService;
use App\Services\ActivityLogger;
use App\Services\OdontogramSnapshotService;
use App\Services\OdontogramSvgSnapshotService;
use App\Services\ContractSigningService;
use App\Services\ChartEvidence;
use App\Services\TreatmentContractDraft;

class TreatmentContracts extends BaseController
{
    protected $patientModel;
    protected $contractModel;
    protected $itemModel;
    protected $snapshotModel;
    protected $signatureModel;
    protected $odontogramModel;
    protected $examinationModel;
    protected $clinicModel;
    protected $planGuard;
    protected $storageService;
    protected $activityLogger;
    protected $odontogramSnapshotService;
    protected $odontogramSvgSnapshotService;
    protected $contractSigningService;

    public function __construct()
    {
        $db = \Config\Database::connect();
        $this->patientModel = new PatientModel($db);
        $this->contractModel = new TreatmentContractModel($db);
        $this->itemModel = new TreatmentContractItemModel($db);
        $this->snapshotModel = new TreatmentContractOdontogramSnapshotModel($db);
        $this->signatureModel = new TreatmentContractSignatureModel($db);
        $this->odontogramModel = new OdontogramModel($db);
        $this->examinationModel = new ExaminationModel($db);
        $this->clinicModel = new ClinicModel($db);
        $this->planGuard = new PlanGuard($db);
        $this->storageService = service('storage');
        $this->activityLogger = new ActivityLogger();
        $this->odontogramSnapshotService = new OdontogramSnapshotService();
        $this->odontogramSvgSnapshotService = new OdontogramSvgSnapshotService();
        $this->contractSigningService = new ContractSigningService($db);
    }

    public function create($patientId)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $this->planGuard->assertFeature($clinicId, 'contracts.enabled', [
            'entity_type' => 'patient',
            'entity_id' => $patientId
        ]);

        $patient = $this->patientModel->findByClinic($clinicId, $patientId);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $examinationId = $this->request->getGet('examination_id');
        $examinationId = is_numeric($examinationId) ? (int) $examinationId : null;
        $exam = $this->resolveExamContext($clinicId, (int) $patientId, $examinationId, true);
        $returnTo = $this->resolveContractReturnTo(
            $this->request->getGet('return_to'),
            (int) $patientId,
            $exam['id'] ?? null
        );

        $retry = \App\Libraries\FormRetry::take(session(), 'contracts/create/' . (int) $patientId, $this->request->getGet('retry'));
        $data = [
            'title' => lang('Studio.cbCreateTitle'),
            'mode' => 'create',
            'createError' => $retry ? lang($retry['errorKey']) : null,
            'languageRetry' => $retry['languageRetry'] ?? null,
            'contract' => null,
            'patient' => $patient,
            'examination_id' => $exam['id'] ?? null,
            'odontogram' => $this->getContractSeedOdontogram(
                (int) $patientId,
                isset($exam['id']) ? (int) $exam['id'] : null
            ),
            'items' => [],
            'snapshot' => null,
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => TreatmentContractDraft::CURRENCIES,
            'return_to' => $returnTo,
        ];

        return $this->view('contracts/create', $data);
    }

    public function store($patientId)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $this->planGuard->assertFeature($clinicId, 'contracts.enabled', [
            'entity_type' => 'patient',
            'entity_id' => $patientId
        ]);

        $patient = $this->patientModel->findByClinic($clinicId, $patientId);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $post = $this->request->getPost();
        $examinationId = $this->request->getPost('examination_id');
        $examinationId = is_numeric($examinationId) ? (int) $examinationId : null;
        $exam = $this->resolveExamContext($clinicId, (int) $patientId, $examinationId, true);
        $returnTo = $this->resolveContractReturnTo(
            $this->request->getPost('return_to'),
            (int) $patientId,
            $exam['id'] ?? null
        );

        try {
            TreatmentContractDraft::requireComplete($post, false);
            $lines = TreatmentContractDraft::lines($post);
            $fields = TreatmentContractDraft::fields($post, (string) settings()->get('currency', 'ILS'));
            $odontogramJson = $post['odontogram_json'] ?? '';
            $odontogramSvg = $post['odontogram_svg'] ?? '';
            if (!is_string($odontogramSvg) || !is_string($odontogramJson)
                || ($odontogramJson !== '' && ChartEvidence::history($odontogramJson) === null)) {
                throw new \DomainException('CONTRACT_CHART_INVALID');
            }
            $contractId = $this->contractSigningService->createDraftWithLock(
                (int) $clinicId, (int) $patientId, $exam['id'] ?? null,
                function () use ($clinicId, $patientId, $exam, $fields, $lines, $odontogramSvg, $odontogramJson) {
                    $contractId = $this->contractModel->insert($fields + [
                        'patient_id' => $patientId,
                        'examination_id' => $exam['id'] ?? null,
                        'status' => 'draft',
                        'created_by' => session()->get('user_id') ?? null,
                    ]);
                    if (!$contractId) return false;
                    foreach ($lines['writes'] as [, $item]) {
                        if (!$this->itemModel->insert($item + ['contract_id'=>$contractId])) return false;
                    }

                    $encoded = $this->odontogramSvgSnapshotService->encode($odontogramSvg);
                    if ((trim($odontogramSvg) !== '' && $encoded === null) || !$this->snapshotModel->insert([
                        'contract_id' => $contractId,
                        'svg_snapshot' => $encoded,
                        'data_snapshot_json' => $odontogramJson ?: null
                    ])) {
                        return false;
                    }

                    $actorUserId = session()->get('user_id') ? (int) session()->get('user_id') : null;
                    $this->odontogramSnapshotService->capturePatientBaselineSnapshot(
                        $clinicId,
                        (int) $patientId,
                        'contract',
                        (int) $contractId,
                        $actorUserId,
                        'Contract #' . $contractId,
                        true
                    );

                    return $this->activityLogger->logPatientActivity(
                        'contract_create',
                        $patientId,
                        "Treatment contract #{$contractId} created"
                    ) ? $contractId : false;
                }
            );
        } catch (\Throwable $error) {
            log_message('error', 'Contract creation failed: event=CONTRACT_CREATE_FAILED');
            if ($this->draftRequest()) {
                return $error instanceof \DomainException ? $this->draftInputError($error)
                    : $this->draftError('cbCreateUnconfirmed', 500);
            }
            // The previous URL may belong to another patient in a different tab.
            $query = array_filter([
                'examination_id' => $exam['id'] ?? null,
                'return_to' => $returnTo === 'patient/' . (int) $patientId ? null : $returnTo,
            ]);
            $path = 'contracts/create/' . (int) $patientId;
            $query['retry'] = \App\Libraries\FormRetry::issue(session(), $path, [
                'errorKey' => $error instanceof \App\Services\PatientWriteUnconfirmed
                    ? 'Studio.cbCreateUnconfirmed' : 'DoctorScheduleSettings.clinicalFailure',
            ]);
            return redirect()->to(base_url($path . '?' . http_build_query($query)));
        }

        return $this->draftSaved($returnTo, false);
    }

    public function edit($contractId)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $contract = $this->contractModel->findByClinic($clinicId, $contractId);
        if (!$contract) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Contract not found');
        }

        $this->planGuard->assertFeature($clinicId, 'contracts.enabled', [
            'entity_type' => 'contract',
            'entity_id' => $contractId
        ]);

        if (($contract['status'] ?? 'draft') !== 'draft') {
            return $this->draftLocked((int) $contractId);
        }

        $patient = $this->patientModel->findByClinic($clinicId, $contract['patient_id']);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $returnTo = $this->resolveContractReturnTo(
            $this->request->getGet('return_to') ?? $this->request->getGet('return'),
            (int) $contract['patient_id'],
            !empty($contract['examination_id']) ? (int) $contract['examination_id'] : null
        );

        $items = $this->itemModel->where('contract_id', $contractId)->orderBy('id')->findAll();
        $snapshots = $this->snapshotModel->where('contract_id', $contractId)->findAll(2);
        $snapshot = $snapshots[0] ?? null;
        $signature = $this->signatureModel->where('contract_id', $contractId)->first();
        $draftRevision = $this->contractSigningService->immutableConsentFingerprint($contract, $items, $snapshot);
        $exam = !empty($contract['examination_id'])
            ? $this->resolveExamContext($clinicId, (int) $contract['patient_id'], (int) $contract['examination_id'])
            : null;

        $data = [
            'draft_revision' => $draftRevision,
            'reviewRequired' => $this->needsConsentReview($contract, $snapshots, $signature),
            'title' => lang('Studio.cbEditTitle'),
            'mode' => 'edit',
            'contract' => $contract,
            'patient' => $patient,
            'items' => $items,
            'snapshot' => $snapshot,
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => array_values(array_unique(array_filter([
                $contract['currency'] ?? null, ...TreatmentContractDraft::CURRENCIES,
            ]))),
            'return_to' => $returnTo,
            'examination_id' => $exam['id'] ?? null,
        ];

        return $this->view('contracts/create', $data);
    }

    /** Mirror the existing locked writer's preconditions before offering edit and sign controls. */
    private function needsConsentReview(array $contract, array $snapshots, ?array $signature): bool
    {
        if (($contract['status'] ?? '') !== 'draft') return false;
        if (count($snapshots) !== 1 || $signature || !empty($contract['signed_at']) || !empty($contract['signature_hash'])
            || !empty($contract['signature_meta_json']) || !empty($contract['signed_attachment_id'])) return true;
        return $this->contractModel->hasContractPdf($contract['clinic_id'], $contract['id']);
    }

    private function resolveExamContext(int $clinicId, int $patientId, ?int $examinationId, bool $creating = false): ?array
    {
        if (!$examinationId) {
            return null;
        }

        $exam = $this->examinationModel->where('clinic_id', $clinicId)->find($examinationId);
        if (!$exam || (int) ($exam['patient_id'] ?? 0) !== $patientId
            || ($creating && \App\Services\ExaminationError::blocked($this->examinationModel->db, $clinicId, $examinationId, false))) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Examination not found');
        }

        return $exam;
    }

    private function getContractSeedOdontogram(int $patientId, ?int $examinationId = null): array
    {
        if ($examinationId) {
            return $this->odontogramModel->getEffectiveOdontogramForExamination($patientId, $examinationId);
        }

        return $this->odontogramModel->getOdontogramByPatient($patientId);
    }

    private function resolveContractReturnTo($returnToRaw, int $patientId, ?int $examinationId, ?int $savedContractId = null): string
    {
        $returnTo = $this->sanitizeInternalReturnTo(is_string($returnToRaw) ? $returnToRaw : null,
            ['patient', 'patients', 'examination', 'examinations']);
        $canSeeExams = ($examinationId || ($returnTo && str_starts_with($returnTo, 'examination')))
            && has_permission('examinations', 'view');
        if ($returnTo && (((\App\Libraries\PatientHistoryReturn::isDestination($patientId, $returnTo)
                || preg_match('#^patients(\?|$)#', $returnTo)) && has_permission('patients', 'view'))
            || ($canSeeExams && (($examinationId && $returnTo === 'examination/' . $examinationId)
                || preg_match('#^examinations?(\?|$)#', $returnTo))))) {
            return $returnTo;
        }

        if ($savedContractId && has_permission('patients', 'view')) return 'contracts/' . $savedContractId;
        if ($examinationId && $canSeeExams) return 'examination/' . $examinationId;
        return has_permission('patients', 'view') ? 'patient/' . $patientId : $this->availableWorkspace();
    }

    private function availableWorkspace(): string
    {
        if (has_permission('dashboard', 'view')) return 'dashboard';
        if (has_permission('appointments', 'view')) return 'appointments';
        return 'profile';
    }

    private function draftLocked(int $contractId)
    {
        if ($this->draftRequest()) return $this->draftError('crEditDraftOnly', 409);
        $target = has_permission('patients', 'view') ? 'contracts/' . $contractId : $this->availableWorkspace();
        return redirect()->to(base_url($target))->with('error', lang('Studio.crEditDraftOnly'));
    }

    public function update($contractId)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $contract = $this->contractModel->findByClinic($clinicId, $contractId);
        if (!$contract) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Contract not found');
        }

        $this->planGuard->assertFeature($clinicId, 'contracts.enabled', [
            'entity_type' => 'contract',
            'entity_id'   => $contractId
        ]);

        // Pre-check (TOCTOU-safe: signing service re-validates under lock)
        if (($contract['status'] ?? 'draft') !== 'draft') {
            return $this->draftLocked((int) $contractId);
        }

        $contractIdInt = (int) $contractId;
        $post = $this->request->getPost();
        $draftRevision = is_string($post['draft_revision'] ?? null) ? $post['draft_revision'] : '';

        try {
            TreatmentContractDraft::requireComplete($post, true);
            $this->contractSigningService->updateDraftWithLock(
                (int) $clinicId,
                $contractIdInt,
                function ($db, array $locked) use ($contractIdInt, $post, $draftRevision): bool {
                    $clinicId = (int) $locked['clinic_id'];
                    // The signing service already owns clinic/patient/exam/contract/item locks.
                    $existing = $this->itemModel->where('clinic_id', $clinicId)
                        ->where('contract_id', $contractIdInt)->orderBy('id')->findAll();
                    $frozen = $this->snapshotModel->where('clinic_id', $clinicId)->where('contract_id', $contractIdInt)->first();
                    $revision = $this->contractSigningService->immutableConsentFingerprint($locked, $existing, $frozen);
                    if (!hash_equals($revision, $draftRevision)) {
                        throw new \DomainException('CONTRACT_DRAFT_STALE');
                    }
                    $lines = TreatmentContractDraft::lines($post, $existing, true);
                    $fields = TreatmentContractDraft::fields($post, (string) $locked['currency'], $locked);
                    $chart = TreatmentContractDraft::chartChanges($frozen, $post);
                    if ($fields && !$this->contractModel->update($contractIdInt, $fields)) return false;
                    foreach ($lines['writes'] as [$id, $values]) {
                        if ($id > 0) {
                            if (!$this->itemModel->update($id, $values)) return false;
                        } elseif (!$this->itemModel->insert($values + ['clinic_id'=>$clinicId, 'contract_id'=>$contractIdInt])) {
                            return false;
                        }
                    }
                    foreach ($lines['remove'] as $id) {
                        if (!$this->itemModel->delete($id)) return false;
                    }
                    return $chart === null || ($frozen && $this->snapshotModel->update($frozen['id'], $chart) === true);
                }
            );
        } catch (\DomainException $e) {
            if ($this->draftRequest()) {
                return $this->draftInputError($e);
            }
            $key = $e->getMessage() === 'CONTRACT_EDITOR_CHANGED' ? 'cbEditorChanged' : 'cbDraftConflict';
            return redirect()->to(base_url('contracts/' . $contractId . '/edit'))->with('error', lang('Studio.' . $key));
        } catch (\RuntimeException $e) {
            $code = explode(':', $e->getMessage())[0];
            if ($code === 'SIGN_ERR_NOT_DRAFT') return $this->draftLocked((int) $contractId);
            if ($code === 'SIGN_ERR_PARTIAL_STATE') {
                if ($this->draftRequest()) return $this->draftError('cbIncompleteRecord', 409);
                return redirect()->to(base_url('contracts/' . $contractId . '/edit'))->with('error', lang('Studio.cbIncompleteRecord'));
            }
            throw $e;
        }

        $target = $this->resolveContractReturnTo($post['return_to'] ?? null, (int) $contract['patient_id'],
            (int) ($contract['examination_id'] ?? 0), (int) $contractId);
        return $this->draftSaved($target, true);
    }

    private function draftRequest(): bool
    {
        return $this->request->isAJAX() && $this->request->getHeaderLine('X-Studio-Draft') === '1';
    }

    private function draftInputError(\DomainException $error)
    {
        $line = (int) $error->getCode();
        return match ($error->getMessage()) {
            'CONTRACT_EDITOR_CHANGED' => $this->draftError('cbEditorChanged', 409),
            'CONTRACT_DRAFT_STALE', 'CONTRACT_ITEMS_INCOMPLETE' => $this->draftError('cbDraftConflict', 409),
            'CONTRACT_FORM_INCOMPLETE' => $this->draftError('cbFormIncomplete', 422),
            'CONTRACT_DRAWING_CONFIRMATION_REQUIRED' => $this->draftError('cbDrawing', 422),
            'CONTRACT_TOTAL_INVALID' => $this->draftError('cbTotalPrecision', 422, 'contractTotalInput'),
            'CONTRACT_QUANTITY_INVALID' => $this->draftError('cbQuantityInvalid', 422, 'contract-' . ($line-1) . '-qty', $line),
            'CONTRACT_PRICE_INVALID' => $this->draftError('cbPriceInvalid', 422, 'contract-' . ($line-1) . '-price', $line),
            default => $this->draftError('cbNoSave', 422),
        };
    }

    private function draftError(string $messageKey, int $status, ?string $field = null, int $line = 0)
    {
        return $this->response->setStatusCode($status)
            ->setJSON(['saved'=>false, 'message'=>lang('Studio.' . $messageKey, ['line'=>$line]), 'field'=>$field]);
    }

    private function draftSaved(string $target, bool $editing)
    {
        $redirect = $this->redirectAfterWorkflow($target, readPostedReturnTo: false)
            ->with('success', lang($editing ? 'Studio.crSavedUpdate' : 'Studio.crSavedNew'));
        if ($editing) $redirect->with('contracts_flash', '1');
        return $this->draftRequest()
            ? $this->response->setJSON(['saved'=>true, 'next'=>$redirect->getHeaderLine('Location')])
            : $redirect;
    }

    public function delete($contractId)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $contract = $this->contractModel->findByClinic($clinicId, $contractId);
        if (!$contract) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Contract not found');
        }

        $this->planGuard->assertFeature($clinicId, 'contracts.enabled', [
            'entity_type' => 'contract',
            'entity_id'   => $contractId
        ]);

        if ($this->request->getPost('rendered_context') !== \App\Libraries\StudioContext::marker()) {
            return $this->clinicalCommandFailure('contracts/'.(int) $contractId, 403, 'contextChanged');
        }

        // Pre-check (re-validated under lock)
        if (($contract['status'] ?? 'draft') !== 'draft') {
            return redirect()->to(base_url('contracts/' . $contractId))->with('error', lang('Studio.crKeepSigned'));
        }

        $contractIdInt = (int) $contractId;
        $patientId     = $contract['patient_id'];

        try {
            $this->contractSigningService->deleteDraftWithLock(
                (int) $clinicId,
                $contractIdInt,
                function ($db, array $locked) use ($contractIdInt): bool {
                    $clinicId = (int) $locked['clinic_id'];
                    return $this->itemModel->where('clinic_id', $clinicId)->where('contract_id', $contractIdInt)->delete() === true
                        && $this->snapshotModel->where('clinic_id', $clinicId)->where('contract_id', $contractIdInt)->delete() === true
                        && $this->contractModel->delete($contractIdInt) === true;
                },
                $this->reviewedRecordRevision()
            );
        } catch (\App\Services\ClinicalRecordChanged) {
            return $this->clinicalCommandFailure('contracts/'.$contractIdInt);
        } catch (\RuntimeException $e) {
            $code = explode(':', $e->getMessage())[0];
            if ($code === 'SIGN_ERR_NOT_DRAFT') {
                return redirect()->to(base_url('contracts/' . $contractId))->with('error', lang('Studio.crKeepSigned'));
            }
            if ($code === 'SIGN_ERR_PARTIAL_STATE') {
                return $this->clinicalCommandFailure('contracts/'.$contractIdInt, 409, 'cbIncompleteRecord');
            }
            if ($code === 'SIGN_ERR_TRANSACTION') {
                return $this->clinicalCommandFailure('patient/'.$patientId.'?tab=contracts', 503, 'commandUnknown');
            }
            throw $e;
        }


        return redirect()
            ->to(base_url('patient/' . $patientId . '?tab=contracts'))
            ->with('success', lang('Studio.crDeletedNotice'))
            ->with('contracts_flash', '1');
    }
    public function show($contractId)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $contract = $this->contractModel->withCreator((int) $clinicId, (int) $contractId);
        if (!$contract) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Contract not found');
        }

        $this->planGuard->assertFeature($clinicId, 'contracts.enabled', [
            'entity_type' => 'contract',
            'entity_id' => $contractId
        ]);

        $patient = $this->patientModel->findByClinic($clinicId, $contract['patient_id']);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $examId = (int) ($contract['examination_id'] ?? 0);
        $exam = $examId > 0 && has_permission('examinations', 'view')
            ? $this->examinationModel->where(['clinic_id'=>$clinicId, 'patient_id'=>$patient['id']])->find($examId)
            : null;
        $returnTo = $this->resolveContractReturnTo(
            $this->request->getGet('return_to') ?? $this->request->getGet('return'),
            (int) $patient['id'], $exam ? $examId : null
        );

        $items = $this->itemModel->where('contract_id', $contractId)->orderBy('id')->findAll();
        $snapshots = $this->snapshotModel->where('contract_id', $contractId)->findAll(2);
        $snapshot = count($snapshots) === 1 ? $snapshots[0] : null;
        $revision = $this->contractSigningService->immutableConsentFingerprint($contract, $items, $snapshot);
        if ($snapshot) {
            $snapshot['svg_snapshot'] = $this->odontogramSvgSnapshotService->decode($snapshot['svg_snapshot'] ?? null);
        }
        $signature = $this->signatureModel->where('contract_id', $contractId)->first();

        $data = [
            'title' => lang('Studio.crTitle'),
            'contract' => $contract,
            'patient' => $patient,
            'items' => $items,
            'snapshot' => $snapshot,
            'signature' => $signature,
            'revision' => $revision,
            'reviewRemoval' => $this->request->getGet('review') === 'delete',
            'reviewRequired' => $this->needsConsentReview($contract, $snapshots, $signature),
            'signature_enabled' => $this->planGuard->isFeatureEnabled($clinicId, 'contracts.signature.enabled', false),
            'return_to' => $returnTo,
        ];

        return $this->view('contracts/show', $data);
    }

    public function sign($contractId)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $contract = $this->contractModel->findByClinic($clinicId, $contractId);
        if (!$contract) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Contract not found');
        }

        $this->planGuard->assertFeature($clinicId, 'contracts.enabled', [
            'entity_type' => 'contract',
            'entity_id'   => $contractId
        ]);
        $this->planGuard->assertFeature($clinicId, 'contracts.signature.enabled', [
            'entity_type' => 'contract',
            'entity_id'   => $contractId
        ]);

        $signatureData = trim((string) $this->request->getPost('signature_data'));
        $signerName    = trim((string) $this->request->getPost('signer_name'));

        if ($signatureData === '' || $signerName === '') {
            return redirect()->to(base_url('contracts/' . $contractId))->with('error', lang('Kiosk.msgSignatureRequired'));
        }

        $staffUserId = session()->get('user_id') ? (int) session()->get('user_id') : null;
        $patientId   = (int) $contract['patient_id'];

        try {
            $result = $this->contractSigningService->sign(
                (int) $clinicId,
                (int) $contractId,
                $patientId,
                $signerName,
                $signatureData,
                ContractSigningService::ACTOR_STAFF,
                $staffUserId,
                (string) $this->request->getIPAddress(),
                substr((string) $this->request->getUserAgent(), 0, 255),
                function (array $viewData): string {
                    return view('contracts/print', $viewData);
                },
                !empty($contract['examination_id']) ? (int) $contract['examination_id'] : null,
                (string) $this->request->getPost('revision')
            );
        } catch (\RuntimeException $e) {
            $code = explode(':', $e->getMessage())[0];
            if (in_array($code, ['SIGN_ERR_STALE', 'SIGN_ERR_CHANGED'], true)) {
                return redirect()->to(base_url('contracts/' . $contractId))->with('error', lang('Kiosk.draftChanged'));
            }
            if ($code === 'SIGN_ERR_MISSING_INPUT') {
                return redirect()->to(base_url('contracts/' . $contractId))->with('error', lang('Kiosk.msgSignatureRequired'));
            }
            if ($code === 'SIGN_ERR_PARTIAL_STATE') {
                return redirect()->to(base_url('contracts/' . $contractId))->with('error', lang('Studio.crCheckSignature'));
            }
            // Fail closed for all other signing errors
            log_message('error', 'TREATMENT_CONTRACT_SIGN_FAILED');
            return redirect()->to(base_url('contracts/' . $contractId))->with('error', lang('Studio.crSigningFailed'));
        }

        $returnTo = $this->request->getGet('return') ?: $this->request->getPost('return');
        if (!empty($contract['examination_id']) && $returnTo === 'examination/' . (int) $contract['examination_id']) {
            return redirect()
                ->to(base_url($returnTo))
                ->with('success', lang('Kiosk.msgContractSigned'))
                ->with('contracts_flash', '1');
        }

        return redirect()
            ->to(base_url('contracts/' . $contractId))
            ->with('success', lang('Kiosk.msgContractSigned'))
            ->with('contracts_flash', '1');
    }
    public function print($contractId)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $contract = $this->contractModel->withCreator((int) $clinicId, (int) $contractId);
        if (!$contract) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Contract not found');
        }

        $this->planGuard->assertFeature($clinicId, 'contracts.enabled', [
            'entity_type' => 'contract',
            'entity_id' => $contractId
        ]);

        $patient = $this->patientModel->findByClinic($clinicId, $contract['patient_id']);
        if (!$patient) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
        }

        $items = $this->itemModel->where('contract_id', $contractId)->orderBy('id')->findAll();
        $snapshots = $this->snapshotModel->where('contract_id', $contractId)->findAll(2);
        $snapshot = count($snapshots) === 1 ? $snapshots[0] : null;
        if ($snapshot) {
            $snapshot['svg_snapshot'] = $this->odontogramSvgSnapshotService->decode($snapshot['svg_snapshot'] ?? null);
        }
        $signature = $this->signatureModel->where('contract_id', $contractId)->first();

        return $this->view('contracts/print', [
            'contract' => $contract,
            'patient' => $patient,
            'clinic' => $this->clinicModel->find($clinicId),
            'items' => $items,
            'snapshot' => $snapshot,
            'reviewRequired' => $this->needsConsentReview($contract, $snapshots, $signature),
            'interactivePrint' => true,
            'regenerated' => $contract['status'] === 'signed',
            'signature' => $signature
        ]);
    }
}
