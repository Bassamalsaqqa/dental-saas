<?php

namespace App\Controllers\Api;

use CodeIgniter\RESTful\ResourceController;
use App\Libraries\ApiEntityTag;
use App\Libraries\RecordChanged;
use App\Models\ClinicalChargeLineModel;
use App\Models\FileAttachmentModel;
use App\Models\FinanceLiquidityTransferModel;
use App\Models\FinanceModel;
use App\Models\FinancePaymentModel;
use App\Models\PatientModel;
use App\Models\ExaminationModel;
use App\Models\ProviderPayoutModel;
use App\Services\FinanceMutationService;
use App\Services\FinanceSettlementRequestService;
use App\Services\FinanceSettlementConflict;
use App\Services\ReceiptAllocation;
use App\Services\StandaloneReceiptProjection;

class Finance extends ResourceController
{
    protected $modelName = FinanceModel::class;
    protected $format    = 'json';

    private function clinicIdOrForbidden()
    {
        $clinicId = \App\Libraries\ApiRuntimeContext::getClinicId();
        if (!$clinicId) {
            return null;
        }
        return (int) $clinicId;
    }

    private function validateOwnedReferences(int $clinicId, array $payload)
    {
        $errors = [];

        $patientId = isset($payload['patient_id']) && $payload['patient_id'] !== '' ? (int) $payload['patient_id'] : null;
        $examinationId = isset($payload['examination_id']) && $payload['examination_id'] !== '' ? (int) $payload['examination_id'] : null;
        $transactionType = (string) ($payload['transaction_type'] ?? '');

        if ($transactionType !== 'expense') {
            if (!$patientId || $patientId <= 0) {
                $errors['patient_id'] = 'Patient is required.';
            } else {
                $patient = (new PatientModel())->where('clinic_id', $clinicId)->find($patientId);
                if (!$patient) {
                    $errors['patient_id'] = 'Patient does not belong to the active clinic.';
                }
            }
        }

        if ($examinationId && $examinationId > 0) {
            $exam = (new ExaminationModel())->where('clinic_id', $clinicId)->find($examinationId);
            if (!$exam) {
                $errors['examination_id'] = 'Examination does not belong to the active clinic.';
            } elseif ($patientId && $patientId > 0 && (int) ($exam['patient_id'] ?? 0) !== $patientId) {
                $errors['examination_id'] = 'Selected examination does not belong to the selected patient.';
            }
        }

        return $errors;
    }

    private function correctionBalances(array $rows, int $clinicId): array
    {
        $rows = $this->model->withInvoiceCorrectionBalances($rows, $clinicId);
        $rows = (new \App\Services\ExpenseCorrection($this->model->db))->withSettlementSources($clinicId, $rows);
        foreach ($rows as &$row) {
            // These inputs distinguish a corroborated legacy zero. Keep the public field set stable.
            unset($row['settlement_account'], $row['amount_original'], $row['discount_amount'], $row['tax_amount']);
            if (isset($row['correction_position'])) {
                $position=$row['correction_position'];
                $row['invoice_correction'] = array_intersect_key($position,array_flip(['credited_base','increases','corrected_charge','remaining_base','patient_credit_base','incoming_base','outgoing_base','net_cash_base']));
                // Never expose full internal invoice, payments, approval snapshots or ledger rows.
                unset($row['correction_position'],$row['original_balance_due']);
            }
        }
        unset($row);
        return (new StandaloneReceiptProjection($this->model->db))->withBalances($rows, $clinicId);
    }

    private function teamEarningsAllowed(): bool
    {
        return (new \App\Services\PermissionService($this->model->db))
            ->maySeeTeamEarnings((int) \App\Libraries\ApiRuntimeContext::getUserId());
    }

    public function index()
    {
        $clinicId = \App\Libraries\ApiRuntimeContext::getClinicId();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        // Minimal financial data list (scoped)
        $data = $this->model->visibleDocuments($this->teamEarningsAllowed())->select('id, patient_id, examination_id, transaction_id, transaction_type, amount, amount_original, discount_amount, tax_amount, total_amount, currency, payment_method, payment_status, amount_paid, balance_due, due_date, paid_date, expense_category, counterparty_name, created_at')
                            ->where('clinic_id', $clinicId)
                            ->orderBy('created_at', 'DESC')
                            ->findAll(100);
        return $this->respond($this->correctionBalances($data, (int) $clinicId));
    }

    public function show($id = null)
    {
        $clinicId = $this->clinicIdOrForbidden();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        $row = $this->model->visibleDocuments($this->teamEarningsAllowed())->where('clinic_id', $clinicId)->find($id);
        if (!$row) {
            return $this->failNotFound('Invoice not found');
        }

        $detail = $this->detail($row);
        $this->response->setHeader('ETag', $this->financeTag($row, $detail));
        return $this->respond($this->displayFinance((int)$clinicId, $detail));
    }

    private function detail(array $row): array
    {
        $fields = ['id', 'patient_id', 'examination_id', 'transaction_id', 'transaction_type', 'amount',
            'total_amount', 'currency', 'payment_method', 'payment_status', 'amount_paid', 'balance_due',
            'due_date', 'paid_date', 'expense_category', 'counterparty_name', 'description', 'notes', 'created_at'];
        $public = [];
        foreach ($fields as $field) {
            $public[$field] = $row[$field];
        }
        $public += array_intersect_key($row, array_flip(['amount_original', 'discount_amount', 'tax_amount']));
        return $this->correctionBalances([$public], (int) $row['clinic_id'])[0];
    }

    private function financeTag(array $row, array $detail, bool $lock = false): string
    {
        $db = $this->model->db;
        $clinic = (int) $row['clinic_id'];
        $id = (int) $row['id'];
        // Link identity matters even if the cached balance and updated_at are unchanged.
        $links = [
            FinancePaymentModel::class,
            ProviderPayoutModel::class,
            ClinicalChargeLineModel::class,
            FinanceLiquidityTransferModel::class,
            FileAttachmentModel::class,
        ];
        $history = [];
        foreach ($links as $modelClass) {
            $model = new $modelClass($db);
            $table = $model->builder()->getTable();
            if (!$db->tableExists($table)) {
                continue;
            }
            if ($model instanceof ProviderPayoutModel) {
                $history[$table] = $lock
                    ? (new FinanceMutationService($db))->lockPayouts($clinic, $id)
                    : $model->getRowsByFinanceId($clinic, $id);
                continue;
            }

            $history[$table] = $this->model->linkedHistoryIds(
                $clinic,
                $id,
                $model,
                $lock
            );
        }
        if (in_array($row['transaction_type'], ['payment', 'invoice'], true)) {
            $receiptLinks = ReceiptAllocation::history($db, $clinic, $id, $lock);
            if ($receiptLinks) {
                $history[ReceiptAllocation::TABLE] = array_column($receiptLinks, 'id');
            }
        }
        if (($row['transaction_type'] ?? '') === 'payment') {
            $classId = ReceiptAllocation::latestClassificationId($db, $clinic, $id, $lock);
            if ($classId !== null) {
                $history['receipt_classify'] = [$classId];
            }
        }
        if ($row['transaction_type'] === 'expense') {
            $history['payee'] = (new \App\Services\FinanceEmployeePayees($db))->bill($clinic, $id)['employee_id'] ?? null;
        }
        if ((new \App\Services\MoneyTrailService($db))->documentNeedsReview($row, $lock)) {
            $history['source_review'] = true;
        }
        return ApiEntityTag::of('finance', $row, $detail, $history);
    }

    private function precondition(): ?\Closure
    {
        return ApiEntityTag::condition($this->request,
            fn (array $row): string => $this->financeTag($row, $this->detail($row), true));
    }

    public function create()
    {
        $clinicId = $this->clinicIdOrForbidden();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        $payload = (array) $this->request->getJSON(true);
        if (empty($payload)) {
            $payload = (array) $this->request->getPost();
        }

        $payload['clinic_id'] = $clinicId;
        $payload['transaction_type'] = $payload['transaction_type'] ?? 'payment';
        if ($payload['transaction_type'] === 'refund') {
            return $this->createReceiptRefund($clinicId, $payload);
        }
        $payload['service_type'] = $payload['service_type'] ?? 'other';
        $payload['payment_method'] = $payload['payment_method'] ?? 'cash';
        $payload['payment_status'] = $payload['payment_status'] ?? (($payload['transaction_type'] === 'invoice') ? 'pending' : 'paid');
        $defaultPaid = !isset($payload['amount_paid']);
        if ($defaultPaid) {
            $payload['amount_paid'] = 0;
        }
        if (!isset($payload['balance_due'])) {
            $payload['balance_due'] = 0;
        }

        // An invoice cannot acquire fabricated settlement history through document creation.
        if (!(new \App\Services\PermissionService($this->model->db))->permitsExpense(
            (int) \App\Libraries\ApiRuntimeContext::getUserId(), $payload['expense_category'] ?? null, 'create'
        )) {
            return $this->failForbidden('FORBIDDEN');
        }

        // Paid expenses and direct-payment creation retain their existing workflow.
        if ($payload['transaction_type'] === 'invoice'
            && (!in_array($payload['payment_status'], ['pending', 'overdue'], true)
                || !is_numeric($payload['amount_paid']) || (float) $payload['amount_paid'] !== 0.0
                || !empty($payload['paid_date']))) {
            return $this->failValidationErrors(['payment_status' => 'Create an unpaid invoice, then use the settlement workflow.']);
        }

        $ownershipErrors = $this->validateOwnedReferences($clinicId, $payload);
        if ($ownershipErrors !== []) {
            return $this->failValidationErrors($ownershipErrors);
        }

        $db = $this->model->db;
        $ownedTransaction = false;
        try {
            $invoice = $payload['transaction_type'] === 'invoice';
            $actorId = (int) (\App\Libraries\ApiRuntimeContext::getUserId() ?? 0);
            if ($actorId <= 0) { return $this->failUnauthorized('Authentication required'); }
            if ((int) $db->transDepth !== 0 || !$db->transStatus() || !$db->transBegin()) {
                throw new \RuntimeException($invoice ? 'Unable to start invoice creation transaction.' : 'Unable to start finance creation transaction.');
            }
            $ownedTransaction = true;
            $requests = new FinanceSettlementRequestService($db);
            $creation = $requests->claimCreation($clinicId, $actorId, $payload);
            if (!empty($creation['replayed'])) {
                if (!$db->transCommit()) {
                    throw new \RuntimeException('Unable to confirm prior transaction.');
                }
                $ownedTransaction = false;
                return $this->respondCreated($this->displayFinance((int)$clinicId, $creation['finance']));
            }
            $base = (new \App\Services\FinanceBookedCurrency($db))->current($clinicId);
            $payload = \App\Services\FinanceApiMutationService::moneyFields($base, $payload) + $payload;
            $payload['created_by'] = $actorId;
            // Derive business-day defaults only after the original request identity has been checked.
            foreach (['paid_date','transaction_date'] as $field) {
                if (($payload[$field] ?? null) === '') $payload[$field] = null;
            }
            $today = (new \App\Services\InvoiceCorrectionReadService($db))->currentDate($clinicId);
            $payload['transaction_date'] ??= $payload['paid_date'] ?? $today;
            if ($payload['transaction_type'] === 'payment') {
                if ($payload['payment_status'] === 'paid') {
                    $payload['paid_date'] ??= $payload['transaction_date'];
                    $payload['liquidity_account'] ??= (new \App\Services\FinanceTreasuryService())
                        ->defaultLiquidityAccount((string) $payload['payment_method'], 'in', 'payment');
                    if ($defaultPaid) {
                        $payload['amount_paid'] = $this->model->computeGuardedTotals(
                            $payload['amount'], $payload['discount_amount'] ?? 0, $payload['tax_percentage'] ?? 0
                        )[4];
                    }
                }
            }

            if (!$this->model->insert($payload)) {
                if ($ownedTransaction && (int) $db->transDepth > 0) { $db->transRollback(); $ownedTransaction = false; }
                return $this->failValidationErrors($this->model->errors());
            }
            $id = (int) $this->model->getInsertID();
            $row = $this->model->visibleDocuments($this->teamEarningsAllowed())->where('clinic_id', $clinicId)->find($id);
            if ($invoice) {
                // No historical reclassification: this is the just-inserted, unpaid invoice.
                if (!$db->table('finances')->where('clinic_id', $clinicId)->where('id', $id)
                    ->update(['balance_due' => $row['total_amount']])) {
                    throw new \RuntimeException('Unable to persist new invoice balance.');
                }
                $row = $this->model->visibleDocuments($this->teamEarningsAllowed())->where('clinic_id', $clinicId)->find($id);
            }
            if ($payload['transaction_type'] === 'payment') {
                (new \App\Services\ReceiptAllocation($db))->recordAdvance(
                    $row, $actorId, $base, $today
                );
            }
            $recordedAt = new \DateTimeImmutable();
            if (!$db->table('activity_logs')->insert([
                'clinic_id'=>$clinicId,'user_id'=>$actorId,'action'=>'create','entity_type'=>'finance','entity_id'=>$id,
                'ip_address'=>\App\Services\TreasuryWriteGuard::requestIp(),
                'description'=>$invoice ? 'Invoice created through API; issuance is not proven unissued.' : 'Finance entry created through API.',
                'metadata'=>json_encode([
                    'booked_currency'=>$base, 'finance_after'=>$row,
                    'audit_context'=>['channel'=>'api', 'at'=>$recordedAt->format(DATE_ATOM)],
                ], JSON_THROW_ON_ERROR),
                'created_at'=>$recordedAt->format('Y-m-d H:i:s'),
            ])) {
                throw new \RuntimeException('Unable to audit finance creation.');
            }
            if ($creation) {
                $requests->completeCreation($creation, $id, (int) $db->insertID(), $row);
            }
            if (!$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException($invoice ? 'Unable to commit audited invoice creation.' : 'Unable to commit finance creation.');
            }
            $ownedTransaction = false;
            return $this->respondCreated($row);
        } catch (FinanceSettlementConflict $e) {
            if ($ownedTransaction && (int) $db->transDepth > 0) { $db->transRollback(); }
            return $this->fail('Verify the original transaction before retrying.', $e->httpStatus, $e->reason);
        } catch (\InvalidArgumentException|\DomainException $e) {
            if ($ownedTransaction && (int) $db->transDepth > 0) { $db->transRollback(); }
            $key = $invoice ? 'invoice' : 'finance';
            return $this->failValidationErrors([$key => $e->getMessage()]);
        } catch (\Throwable $e) {
            if ($ownedTransaction && (int) $db->transDepth > 0) { $db->transRollback(); }
            log_message('error', 'API_FINANCE_CREATE_FAILED');
            return $this->failServerError('Failed to create finance entry');
        }
    }

    public function update($id = null)
    {
        $clinicId = $this->clinicIdOrForbidden();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        $actorId = (int) (\App\Libraries\ApiRuntimeContext::getUserId() ?? 0);
        if ($actorId <= 0) {
            return $this->failUnauthorized('Authentication required');
        }

        if ($id === null || (!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id) || strlen((string) $id) > 10 || (float) $id > 2147483647) {
            return $this->failValidationErrors(['id' => 'Invalid transaction ID.']);
        }
        $id = (int) $id;

        $payload = (array) $this->request->getJSON(true);
        if (empty($payload)) {
            $payload = (array) $this->request->getRawInput();
        }

        if (empty($payload)) {
            return $this->failValidationErrors(['payload' => 'No data provided']);
        }

        try {
            $service = new \App\Services\FinanceApiMutationService($this->model->db, $this->model);
            $row = $service->updateFinance($clinicId, $id, $payload, $actorId, precondition: $this->precondition());
            return $this->respond($this->displayFinance((int)$clinicId, $row));
        } catch (RecordChanged) {
            return $this->fail('Reload the finance entry before continuing.', 412, 'PRECONDITION_FAILED');
        } catch (\App\Services\FinanceNotFoundException $e) {
            return $this->failNotFound($e->getMessage());
        } catch (\App\Services\FinanceConflictException $e) {
            return $this->fail($e->getMessage(), 409, 'CONFLICT');
        } catch (\App\Services\FinanceValidationException $e) {
            $errors = $e->getErrors();
            return !empty($errors) ? $this->failValidationErrors($errors) : $this->fail($e->getMessage(), 400);
        } catch (\App\Services\FinanceUnauthorizedException $e) {
            return $this->failUnauthorized($e->getMessage());
        } catch (\App\Services\FinanceForbiddenException $e) {
            return $this->failForbidden($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return $this->failValidationErrors(['amount' => $e->getMessage()]);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage(), 409);
        } catch (\Throwable $e) {
            log_message('error', 'API_FINANCE_UPDATE_FAILED');
            return $this->failServerError('Failed to update finance entry');
        }
    }

    public function delete($id = null)
    {
        $clinicId = $this->clinicIdOrForbidden();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        $actorId = (int) (\App\Libraries\ApiRuntimeContext::getUserId() ?? 0);
        if ($actorId <= 0) {
            return $this->failUnauthorized('Authentication required');
        }

        if ($id === null || (!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id) || strlen((string) $id) > 10 || (float) $id > 2147483647) {
            return $this->failNotFound('Invoice not found');
        }

        try {
            $service = new FinanceMutationService(\Config\Database::connect());
            $service->deleteUnused((int) $clinicId, [(int) $id], $actorId, $this->precondition());
            return $this->respondDeleted(['id' => (int) $id]);
        } catch (RecordChanged) {
            return $this->fail('Reload the finance entry before continuing.', 412, 'PRECONDITION_FAILED');
        } catch (\DomainException $e) {
            $message = $e->getMessage();
            if (str_contains($message, 'not found')) {
                return $this->failNotFound('Invoice not found');
            }
            return $this->fail($message, 400);
        } catch (\Throwable $e) {
            log_message('error', 'API_FINANCE_DELETE_FAILED');
            return $this->failServerError('Failed to delete finance entry');
        }
    }

    private function refundGuidance(string $locale): string
    {
        return lang(ReceiptAllocation::correctionsAvailable($this->model->db)
            ? 'ReceiptLink.linkRefund' : 'ReceiptLink.refundPaused', [], $locale);
    }

    private function createReceiptRefund(int $clinicId, array $payload)
    {
        $locale = $this->request->negotiate('language', ['en', 'ar']);
        $expectedRevision = $payload['expected_revision'] ?? null;
        $hasValidRevision = is_string($expectedRevision) && preg_match('/^[a-f0-9]{64}$/D', $expectedRevision) === 1;
        $requiredFields = ['source_receipt_id', 'amount', 'reason', 'request_key', 'payment_method'];
        if (!$hasValidRevision) {
            $requiredFields[] = 'patient_id';
        }
        $sourceRaw = $payload['source_receipt_id'] ?? null;
        if ($sourceRaw === null || $sourceRaw === '') {
            $message = $this->refundGuidance($locale);
            return $this->response->setStatusCode(400)->setJSON([
                'status' => 400,
                'error' => [
                    'code' => 'refund_receipt_required',
                    'message' => $message,
                    'details' => [
                        'transaction_type' => $message,
                        'required_fields' => $requiredFields,
                        'next_step' => 'open_original_receipt_or_invoice',
                        'web_path' => '/finance#refund-source',
                    ],
                ],
                'messages' => ['transaction_type' => $message],
            ]);
        }

        $actorId = (int) (\App\Libraries\ApiRuntimeContext::getUserId() ?? 0);
        if ($actorId <= 0) {
            $message = lang('ReceiptLink.refundAuthRequired', [], $locale);
            return $this->response->setStatusCode(401)->setJSON([
                'status' => 401,
                'error' => ['code' => 'unauthenticated', 'message' => $message, 'details' => []],
                'messages' => ['receipt' => $message],
            ]);
        }

        $permissions = new \App\Services\PermissionService($this->model->db);
        if (!$permissions->hasPermission($actorId, 'finance', 'create')
            || !$permissions->hasPermission($actorId, 'finance', 'view')
            || !$permissions->hasPermission($actorId, 'finance', 'edit')) {
            $message = lang('ReceiptLink.refundForbidden', [], $locale);
            return $this->response->setStatusCode(403)->setJSON([
                'status' => 403,
                'error' => ['code' => 'forbidden', 'message' => $message, 'details' => []],
                'messages' => ['receipt' => $message],
            ]);
        }

        $sourceId = \App\Services\ClinicSchedulingSettings::positiveInt($sourceRaw);
        $key = $payload['request_key'] ?? ($payload['key'] ?? null);
        $reason = $payload['reason'] ?? ($payload['notes'] ?? null);
        $rawAmount = array_key_exists('amount', $payload) ? $payload['amount'] : ($payload['amount_original'] ?? null);
        $method = $payload['payment_method'] ?? null;
        if ($sourceId === null || !is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)
            || !is_string($reason) || trim($reason) === '' || !is_string($method) || $method === ''
            || $rawAmount === null || $rawAmount === ''
            || ($expectedRevision !== null && !$hasValidRevision)) {
            $message = $this->refundGuidance($locale);
            return $this->response->setStatusCode(400)->setJSON([
                'status' => 400,
                'error' => [
                    'code' => 'refund_proof_incomplete',
                    'message' => $message,
                    'details' => [
                        'required_fields' => $requiredFields,
                        'next_step' => 'open_original_receipt_or_invoice',
                        'web_path' => '/finance#refund-source',
                    ],
                ],
                'messages' => ['receipt' => $message],
            ]);
        }

        try {
            if (array_key_exists('classification', $payload)) {
                throw new \App\Services\FinanceSettlementConflict('RECEIPT_CLASSIFICATION_REQUIRED', 409);
            }
            $input = [
                'operation' => 'refund',
                'key' => $key,
                'amount' => $rawAmount,
                'reason' => $reason,
                'note' => array_key_exists('note', $payload) && $payload['note'] !== null ? $payload['note'] : '',
                'payment_method' => $method,
                'liquidity_account' => $payload['liquidity_account'] ?? null,
                'from' => isset($payload['from']) && $payload['from'] !== '' ? $payload['from'] : null,
                'payment_date' => $payload['payment_date'] ?? null,
                'business_date' => $payload['business_date'] ?? null,
                'paid_date' => $payload['paid_date'] ?? null,
                'transaction_date' => $payload['transaction_date'] ?? null,
            ] + array_intersect_key($payload, array_flip(['patient_id', 'currency', 'rate', 'exchange_rate', 'amount_original']));
            $service = new ReceiptAllocation($this->model->db);
            $result = $service->execute($clinicId, $actorId, $sourceId, $input, $expectedRevision, $expectedRevision === null, 'api');
            $row = $this->model->visibleDocuments($this->teamEarningsAllowed())->where('clinic_id', $clinicId)->find($sourceId);
            if (!$row) {
                return $this->failNotFound(lang('ReceiptLink.refundNotFoundVerify', [], $locale));
            }
            $detail = $this->detail($row);
            return $this->response->setStatusCode($result['replayed'] ? 200 : 201)->setJSON($detail + array_intersect_key($row, array_flip([
                'amount_original', 'exchange_rate', 'liquidity_account', 'transaction_date', 'service_type',
            ])) + [
                'source_receipt_id' => $sourceId,
                'refund_payment_id' => $result['payment_id'],
                'link_id' => $result['id'],
                'operation' => 'refund',
                'business_date' => $result['business_date'],
                'request_replayed' => $result['replayed'],
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            $langKey = ReceiptAllocation::conflictMessageKey($e->reason);
            $message = lang('ReceiptLink.' . $langKey, [], $locale);
            return $this->response->setStatusCode($e->httpStatus)->setJSON([
                'status' => $e->httpStatus,
                'error' => [
                    'code' => strtolower($e->reason),
                    'message' => $message,
                    'details' => ['reason' => $e->reason, 'next_step' => 'open_original_receipt_or_invoice']
                        + ($e->reason === 'REFUND_PROOF_INCOMPLETE' ? ['required_fields' => $requiredFields] : []),
                ],
                'messages' => ['receipt' => $message],
            ]);
        } catch (\DomainException $e) {
            $message = lang('ReceiptLink.locked', [], $locale);
            return $this->response->setStatusCode(409)->setJSON([
                'status' => 409,
                'error' => ['code' => 'receipt_refund_rejected', 'message' => $message, 'details' => []],
                'messages' => ['receipt' => $message],
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'API_RECEIPT_REFUND_FAILED');
            return $this->failServerError(lang('ReceiptLink.refundServerError', [], $locale));
        }
    }
    /** Preserve the exact response fields and compute write preconditions from the original. */
    private function displayFinance(int $clinic, array $row): array
    {
        $visible = (new \App\Services\MoneyTrailService($this->model->db))->displayDocuments($clinic, [$row])[0];
        return array_intersect_key($visible, $row);
    }
}
