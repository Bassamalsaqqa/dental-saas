<?php

namespace App\Controllers;

use App\Models\{AppointmentModel, FinanceModel};
use App\Models\FinancePaymentModel;
use App\Models\FileAttachmentModel;
use App\Models\PatientModel;
use App\Models\ExaminationModel;
use App\Models\ClinicUserModel;
use App\Models\ProviderPayoutModel;
use App\Models\ProviderPayoutPaymentModel;
use App\Models\FinanceLiquidityTransferModel;
use App\Models\SupplierModel;
use App\Models\UserModel;
use App\Services\ActivityLogger;
use App\Services\ClinicalChargeLineService;
use App\Services\FinanceTreasuryService;
use App\Services\FinanceMutationService;
use App\Services\FinanceSettlementService;
use App\Services\PlanGuard;
use App\Services\WhatsAppWorkflowService;
use App\Libraries\ApiRuntimeContext;

class Finance extends BaseController
{
    protected $financeModel;
    protected $financePaymentModel;
    protected $attachmentModel;
    protected $patientModel;
    protected $examinationModel;
    protected $clinicUserModel;
    protected $providerPayoutModel;
    protected $providerPayoutPaymentModel;
    protected $financeLiquidityTransferModel;
    protected $supplierModel;
    protected $userModel;
    protected $activityLogger;
    protected $storageService;
    protected $financeTreasuryService;
    protected FinanceMutationService $financeMutationService;
    protected FinanceSettlementService $financeSettlementService;
    protected $planGuard;
    protected $db;
    protected ClinicalChargeLineService $chargeLineService;
    protected WhatsAppWorkflowService $whatsAppWorkflowService;
    protected ?AppointmentModel $appointmentModel = null;
    protected ?\App\Models\TreatmentModel $treatmentModel = null;

    public function __construct()
    {
        $this->financeModel = new FinanceModel();
        $this->financePaymentModel = new FinancePaymentModel();
        $this->attachmentModel = new FileAttachmentModel();
        $this->patientModel = new PatientModel();
        $this->examinationModel = new ExaminationModel();
        $this->clinicUserModel = new ClinicUserModel();
        $this->providerPayoutModel = new ProviderPayoutModel();
        $this->providerPayoutPaymentModel = new ProviderPayoutPaymentModel();
        $this->financeLiquidityTransferModel = new FinanceLiquidityTransferModel();
        $this->supplierModel = new SupplierModel();
        $this->userModel = new UserModel();
        $this->activityLogger = new ActivityLogger();
        $this->storageService = new \App\Services\StorageService();
        $this->financeTreasuryService = new FinanceTreasuryService();
        $this->planGuard = new PlanGuard();
        $this->db = \Config\Database::connect();
        $this->financeMutationService = new FinanceMutationService($this->db, $this->financeTreasuryService);
        $this->financeSettlementService = new FinanceSettlementService($this->db, $this->financeTreasuryService);
        $this->chargeLineService = new ClinicalChargeLineService();
        $this->whatsAppWorkflowService = new WhatsAppWorkflowService();
    }

    private ?\App\Services\FinanceSettlementRequestService $settlementRequestService = null;

    private function settlementRequests(): \App\Services\FinanceSettlementRequestService
    { return $this->settlementRequestService ??= new \App\Services\FinanceSettlementRequestService($this->db); }

    private function settlementInput(): array
    {
        $input=$this->request->getPost();
        if(str_contains((string)$this->request->getHeaderLine('Content-Type'),'application/json'))$input=$this->request->getJSON(true)??[];
        if(!is_array($input))throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
        return $input;
    }

    private function claimSettlement(string $operation,array $targets,array $extra=[]):array
    {
        $input=$this->settlementInput();
        $files=[];
        foreach(['attachment','check_scan'] as $name){
            $file=$this->request->getFile($name);
            if($file&&$file->getError()!==UPLOAD_ERR_NO_FILE){
                if(!$file->isValid())throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
                $files[$name]=['name'=>$file->getClientName(),'bytes'=>$file->getSize(),'sha256'=>hash_file('sha256',$file->getTempName())];
            }
        }
        if($files)$extra['uploaded_files']=$files;
        return $this->settlementRequests()->claim((int)session('active_clinic_id'),$this->resolveActorUserId(),$operation,$targets,$input,array_merge($input,$extra));
    }

    private function replaySettlement(array $claim)
    {
        $this->db->transRollback();
        return $this->response->setHeader('Cache-Control','no-store, private')->setJSON(['success'=>true,'request_replayed'=>true,'settlement_result'=>$claim['result'],'csrf_token'=>csrf_hash()]);
    }

    private function settlementConflict(\App\Services\FinanceSettlementConflict $error)
    {
        return $this->response->setHeader('Cache-Control','no-store, private')->setStatusCode($error->httpStatus)->setJSON(['success'=>false,'error'=>$error->reason,'message'=>lang('Finance.settlementConflictHelp'),'csrf_token'=>csrf_hash()]);
    }

    public function settlementContext()
    {
        try {
            $clinic=(int)session('active_clinic_id');$actor=$this->resolveActorUserId();
            if($clinic<=0||$actor<=0)return $this->response->setStatusCode(403)->setJSON(['success'=>false,'error'=>'TENANT_CONTEXT_REQUIRED']);
            $targets=explode(',',(string)$this->request->getGet('targets'));
            $context=$this->settlementRequests()->issue($clinic,$actor,(string)$this->request->getGet('operation'),$targets);
            return $this->response->setHeader('Cache-Control','no-store, private')->setJSON(['success'=>true,'context'=>$context]);
        } catch(\App\Services\FinanceSettlementConflict $e){return $this->settlementConflict($e);}
          catch(\Throwable $e){log_message('error','Settlement context unavailable.');return $this->response->setStatusCode(503)->setJSON(['success'=>false,'error'=>'SETTLEMENT_CONTEXT_UNAVAILABLE','message'=>lang('Finance.settlementConflictHelp')]);}
    }

    private function canAccessFinanceReports(int $clinicId): bool
    {
        return $this->planGuard->isFeatureEnabled($clinicId, 'finance_reports.enabled', false)
            || $this->planGuard->isFeatureEnabled($clinicId, 'reports', false);
    }

    private function requireFinanceReportsFeature(int $clinicId): void
    {
        if (!$this->canAccessFinanceReports($clinicId)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Access Denied: Finance reports are not available in the current plan.');
        }
    }

    private function resolveActorUserId(): int
    {
        $apiUserId = ApiRuntimeContext::getUserId();
        if ($apiUserId) {
            return (int) $apiUserId;
        }
        return (int) (session()->get('user_id') ?? 0);
    }

    private function getClinicProviders(int $clinicId): array
    {
        return $this->clinicUserModel->getActiveUserDirectoryByClinic($clinicId);
    }

    private function getExpenseCategoryOptions(): array
    {
        $defaults = [
            'rent' => 'Rent',
            'utilities' => 'Utilities',
            'salaries' => 'Salaries',
            'laboratory' => 'Laboratory',
            'supplies' => 'Supplies',
            'equipment' => 'Equipment',
            'maintenance' => 'Maintenance',
            'software' => 'Software',
            'marketing' => 'Marketing',
            'taxes' => 'Taxes',
            'fees' => 'Fees',
            'inventory_purchase' => 'Inventory Purchase',
            'inventory_cogs' => 'Inventory COGS',
            'miscellaneous' => 'Miscellaneous',
        ];

        foreach ($defaults as $key => $fallback) {
            $translated = lang('Finance.expenseCategory.' . $key);
            $defaults[$key] = is_string($translated) && $translated !== 'Finance.expenseCategory.' . $key
                ? $translated
                : $fallback;
        }

        return $defaults;
    }

    private function getFinanceAttachmentPurposeCodeMap(): array
    {
        return [
            'attachment' => 'ATTACHMENT',
            'check_scan' => 'CHECKSCAN',
        ];
    }

    private function financeDocumentDateExpr(string $alias = 'f'): string
    {
        return "COALESCE({$alias}.transaction_date, {$alias}.paid_date, DATE({$alias}.created_at))";
    }

    private function resolveFinanceTransactionDate(?string $preferredDate, ?string $paidDate = null): string
    {
        return $preferredDate ?: ($paidDate ?: date('Y-m-d'));
    }

    private function generateFinanceArchiveName(array $finance, int $clinicId, string $purpose, $file): string
    {
        $purposeMap = $this->getFinanceAttachmentPurposeCodeMap();
        $purposeCode = $purposeMap[$purpose] ?? strtoupper(preg_replace('/[^A-Z0-9]+/', '', str_replace('_', '', strtoupper($purpose))));
        $reportDate = !empty($finance['transaction_date'])
            ? (string) $finance['transaction_date']
            : (!empty($finance['paid_date']) ? (string) $finance['paid_date'] : date('Y-m-d'));
        $dateSegment = preg_replace('/[^0-9]/', '', $reportDate) ?: date('Ymd');
        $transactionId = strtoupper(trim((string) ($finance['transaction_id'] ?? '')));
        if ($transactionId === '') {
            $transactionId = 'FIN' . (int) ($finance['id'] ?? 0);
        }

        $prefix = preg_replace('/[^A-Z0-9_-]+/', '', $transactionId . '_' . $dateSegment . '_' . $purposeCode);
        $sequenceQuery = $this->attachmentModel
            ->where('clinic_id', $clinicId)
            ->where('entity_type', 'finance')
            ->where('entity_id', (int) ($finance['id'] ?? 0))
            ->where('purpose', $purpose)
            ->like('original_name', $prefix, 'after')
            ->countAllResults();
        $sequence = str_pad((string) ($sequenceQuery + 1), 3, '0', STR_PAD_LEFT);

        $extension = strtolower((string) $file->getClientExtension());
        if ($extension === '') {
            $extension = strtolower((string) pathinfo($file->getClientName(), PATHINFO_EXTENSION));
        }

        return $prefix . '_' . $sequence . ($extension !== '' ? '.' . $extension : '');
    }

    private function getFinanceCurrencyOptions(): array
    {
        return ['ILS', 'USD', 'JOD', 'EUR', 'GBP'];
    }

    private function getLiquidityAccountOptions(): array
    {
        $fallbacks = [
            'safe_cash' => 'Safe Cash',
            'bank' => 'Bank',
            'undeposited_checks' => 'Checks on Hand',
        ];

        foreach ($fallbacks as $key => $fallback) {
            $translated = lang('Finance.liquidityAccount.' . $key);
            $fallbacks[$key] = is_string($translated) && $translated !== 'Finance.liquidityAccount.' . $key
                ? $translated
                : $fallback;
        }

        return $fallbacks;
    }

    private function normalizeLiquidityAccountInput(string $paymentMethod, string $direction, ?string $transactionType = null, ?string $fieldName = 'liquidity_account'): ?string
    {
        $requested = $fieldName ? (string) ($this->request->getPost($fieldName) ?? '') : '';
        if ($requested !== '' && !$this->financeTreasuryService->isCompatibleLiquidityAccount($paymentMethod, $direction, $requested, $transactionType)) {
            throw new \RuntimeException('Selected liquidity account does not match the payment method.');
        }

        $account = $this->financeTreasuryService->normalizeLiquidityAccount($paymentMethod, $direction, $requested, $transactionType);
        if ($account !== null && !$this->financeTreasuryService->isValidLiquidityAccount($account)) {
            throw new \RuntimeException('Invalid liquidity account.');
        }

        return $account;
    }

    private function getCheckOutgoingLiquidityOptions(): array
    {
        return [
            'bank' => $this->getLiquidityAccountOptions()['bank'],
            'undeposited_checks' => $this->getLiquidityAccountOptions()['undeposited_checks'],
        ];
    }

    private function resolveDirectFinanceLiquidityAccount(string $transactionType, string $paymentMethod): ?string
    {
        $transactionType = strtolower(trim($transactionType));
        if ($transactionType === 'invoice' || $transactionType === 'adjustment') {
            return null;
        }

        $direction = $transactionType === 'refund' ? 'out' : 'in';

        return $this->normalizeLiquidityAccountInput($paymentMethod, $direction, $transactionType);
    }

    private function resolveSettlementLiquidityAccount(array $finance, string $settlementType, ?array $relatedPayment = null): ?string
    {
        $paymentMethod = (string) ($this->request->getPost('payment_method') ?: ($relatedPayment['payment_method'] ?? ($finance['payment_method'] ?? 'cash')));
        $settlementType = strtolower(trim($settlementType));
        $financeType = strtolower((string) ($finance['transaction_type'] ?? 'invoice'));

        if ($settlementType === 'adjustment') {
            return null;
        }

        if ($settlementType === 'payment') {
            $direction = $financeType === 'expense' ? 'out' : 'in';
        } else {
            $direction = 'out';
        }

        if ($relatedPayment && !empty($relatedPayment['liquidity_account'])) {
            return (string) $relatedPayment['liquidity_account'];
        }

        return $this->normalizeLiquidityAccountInput($paymentMethod, $direction, $financeType);
    }

    private function resolveExpenseOutgoingLiquidityAccount(string $paymentMethod): ?string
    {
        return $this->normalizeLiquidityAccountInput($paymentMethod, 'out', 'expense', 'liquidity_account');
    }

    private function supportsFinancePaymentExchangeFields(): bool
    {
        return $this->db->fieldExists('currency', 'finance_payments')
            && $this->db->fieldExists('amount_original', 'finance_payments')
            && $this->db->fieldExists('exchange_rate', 'finance_payments');
    }

    private function normalizeSettlementAmount(float $amountOriginal, float $exchangeRate): float
    {
        return round($amountOriginal * $exchangeRate, 2);
    }

    private function normalizeFinanceSettlementInput(array $finance, ?float $maxBaseAmount = null, ?array $input = null): array
    {
        $rawAmountOriginal = ($input !== null ? ($input['amount_original'] ?? null) : $this->request->getPost('amount_original'));
        if ($rawAmountOriginal === null || $rawAmountOriginal === '') {
            $rawAmountOriginal = ($input !== null ? ($input['amount'] ?? null) : $this->request->getPost('amount'));
        }
        if (!is_numeric($rawAmountOriginal) || !is_finite((float) $rawAmountOriginal)) {
            throw new \DomainException('Settlement amount must be a finite number.');
        }
        $amountOriginal = round((float) $rawAmountOriginal, 2);
        if ($amountOriginal <= 0) {
            throw new \DomainException('Settlement amount must be greater than 0.');
        }

        $rawPaymentMethod = ($input !== null ? ($input['payment_method'] ?? null) : $this->request->getPost('payment_method'));
        $paymentMethod = ($rawPaymentMethod !== null && $rawPaymentMethod !== '') ? $rawPaymentMethod : ($finance['payment_method'] ?? 'cash');
        if (!is_string($paymentMethod) || !in_array($paymentMethod, ['cash', 'card', 'bank_transfer', 'check', 'insurance', 'other'], true)) {
            throw new \DomainException('Invalid payment method.');
        }

        $rawExchangeRate = ($input !== null ? ($input['exchange_rate'] ?? null) : $this->request->getPost('exchange_rate'));
        if ($rawExchangeRate !== null && $rawExchangeRate !== ''
            && (!is_numeric($rawExchangeRate) || !is_finite((float) $rawExchangeRate) || (float) $rawExchangeRate <= 0)) {
            throw new \DomainException('Exchange rate must be a finite positive number.');
        }

        $baseCurrency = (string) settings()->get('currency', 'ILS');
        $rawCurrency = ($input !== null ? ($input['currency'] ?? null) : $this->request->getPost('currency'));
        if ($rawCurrency === null || $rawCurrency === '') {
            $rawCurrency = $baseCurrency;
        }
        if (!is_string($rawCurrency) || !in_array(strtoupper($rawCurrency), $this->getFinanceCurrencyOptions(), true)) {
            throw new \DomainException('Invalid settlement currency.');
        }
        $currency = strtoupper($rawCurrency);
        $exchangeRate = (float) ($rawExchangeRate ?? 0);
        if ($currency === $baseCurrency) {
            $exchangeRate = 1.0;
        } elseif ($exchangeRate <= 0) {
            throw new \RuntimeException('Exchange rate is required for non-default currency.');
        }

        $amountBase = $this->normalizeSettlementAmount($amountOriginal, $exchangeRate);
        if (!is_finite($amountBase) || $amountBase <= 0) {
            throw new \DomainException('Settlement amount must be a finite number greater than 0.');
        }

        if ($maxBaseAmount !== null && $amountBase - $maxBaseAmount > 0.0001) {
            throw new \RuntimeException('Settlement exceeds remaining balance.');
        }

        return [
            'currency' => $currency,
            'amount_original' => $amountOriginal,
            'exchange_rate' => $exchangeRate,
            'amount_base' => $amountBase,
            'payment_method' => $paymentMethod,
            'payment_date' => $input !== null ? $input['payment_date'] : ($this->normalizePostedDateOnly('payment_date') ?: date('Y-m-d')),
            'notes' => ($input !== null ? ($input['notes'] ?? null) : $this->request->getPost('notes')),
        ];
    }

    private function normalizeInvoiceSettlementInput(array $finance, ?float $maxBaseAmount = null): array
    {
        return $this->normalizeFinanceSettlementInput($finance, $maxBaseAmount);
    }

    private function buildExpensePaymentState(float $totalAmount, ?float $lockedSettledAmount = null, ?string $existingPaidDate = null): array
    {
        $today = date('Y-m-d');
        $requestedStatus = strtolower((string) ($this->request->getPost('payment_status') ?? 'paid'));
        if (!in_array($requestedStatus, ['pending', 'partial', 'paid'], true)) {
            $requestedStatus = 'paid';
        }

        $rawAmountPaid = $this->request->getPost('amount_paid');
        $amountPaid = ($rawAmountPaid === null || $rawAmountPaid === '')
            ? null
            : round(floatval($rawAmountPaid), 2);

        if ($lockedSettledAmount !== null) {
            $amountPaid = round(max(0, $lockedSettledAmount), 2);
        } else {
            if ($requestedStatus === 'paid') {
                $amountPaid = $totalAmount;
            } elseif ($requestedStatus === 'pending') {
                $amountPaid = round(max(0, $amountPaid ?? 0), 2);
            } else {
                if ($amountPaid === null || $amountPaid <= 0) {
                    throw new \RuntimeException('Partial expenses must include an amount already paid.');
                }
            }
        }

        if ($amountPaid === null) {
            $amountPaid = 0.0;
        }

        if ($amountPaid < 0) {
            throw new \RuntimeException('Amount paid cannot be negative.');
        }
        if ($amountPaid - $totalAmount > 0.0001) {
            throw new \RuntimeException('Amount paid cannot exceed the total expense amount.');
        }

        $dueDate = $this->normalizePostedDateOnly('due_date');
        $paidDate = $this->normalizePostedDateOnly('paid_date') ?: $existingPaidDate;
        if ($amountPaid > 0 && empty($paidDate)) {
            $paidDate = $today;
        }
        if ($amountPaid <= 0) {
            $paidDate = null;
        }

        $balanceDue = round(max(0, $totalAmount - $amountPaid), 2);
        if ($balanceDue <= 0.0001) {
            return [
                'payment_status' => 'paid',
                'amount_paid' => round($totalAmount, 2),
                'balance_due' => 0.0,
                'due_date' => null,
                'paid_date' => $paidDate ?: $today,
            ];
        }

        if (empty($dueDate)) {
            $status = $amountPaid > 0 ? 'partial' : 'pending';
        } else {
            $status = strtotime($dueDate) < strtotime($today)
                ? 'overdue'
                : ($amountPaid > 0 ? 'partial' : 'pending');
        }

        return [
            'payment_status' => $status,
            'amount_paid' => round($amountPaid, 2),
            'balance_due' => $balanceDue,
            'due_date' => $dueDate,
            'paid_date' => $paidDate,
        ];
    }

    private function validateOwnedFinanceReferences(int $clinicId, ?int $patientId, ?int $examinationId): ?string
    {
        if ($patientId !== null && $patientId > 0) {
            $patient = $this->patientModel->where('clinic_id', $clinicId)->find($patientId);
            if (!$patient) {
                return 'Selected patient does not belong to the active clinic.';
            }
        }

        if ($examinationId !== null && $examinationId > 0) {
            $exam = $this->examinationModel->where('clinic_id', $clinicId)->find($examinationId);
            if (!$exam) {
                return 'Selected examination does not belong to the active clinic.';
            }
            if ($patientId !== null && $patientId > 0 && (int) ($exam['patient_id'] ?? 0) !== $patientId) {
                return 'Selected examination does not belong to the selected patient.';
            }
        }

        return null;
    }

    private function buildExpenseViewData(?array $finance = null): array
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        $hasSettlementEntries = ($clinicId > 0 && !empty($finance['id']))
            ? $this->financePaymentModel->hasSettlementEntries($clinicId, (int) $finance['id'])
            : false;
        $settledTotal = ($clinicId > 0 && !empty($finance['id']))
            ? $this->financePaymentModel->getNetSettledAmount($clinicId, (int) $finance['id'])
            : 0.0;

        return [
            'title' => $finance ? ('Edit Expense - ' . ($finance['transaction_id'] ?? '')) : 'New Expense',
            'finance' => $finance,
            'validation' => \Config\Services::validation(),
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'expense_category_options' => $this->getExpenseCategoryOptions(),
            'supplier_directory' => $clinicId > 0 ? $this->supplierModel->getActiveOptionsByClinic($clinicId) : [],
            'selected_supplier_id' => (int) ($this->request->getGet('supplier_id') ?? $this->request->getPost('supplier_id') ?? ($finance['supplier_id'] ?? 0)),
            'expense_attachment' => ($clinicId > 0 && !empty($finance['id']))
                ? $this->attachmentModel
                    ->where('clinic_id', $clinicId)
                    ->where('entity_type', 'finance')
                    ->where('entity_id', $finance['id'])
                    ->where('purpose', 'attachment')
                    ->first()
                : null,
            'expense_has_settlement_entries' => $hasSettlementEntries,
            'expense_settled_total' => $settledTotal,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to') ?? $this->request->getPost('return_to'), ['finance', 'finance/payables', 'inventory/suppliers']),
        ];
    }

    private function resolveExpenseSupplierSelection(int $clinicId): array
    {
        $supplierIdRaw = $this->request->getPost('supplier_id');
        $supplierId = is_numeric($supplierIdRaw) && (int) $supplierIdRaw > 0 ? (int) $supplierIdRaw : null;
        $counterpartyName = trim((string) $this->request->getPost('counterparty_name'));

        if (!$supplierId) {
            return [null, $counterpartyName];
        }

        $supplier = $this->supplierModel->where('clinic_id', $clinicId)->find($supplierId);
        if (!$supplier) {
            throw new \RuntimeException('Selected supplier was not found in this clinic.');
        }

        return [$supplierId, (string) ($supplier['name'] ?? $counterpartyName)];
    }

    private function requestArrayValue(string $key, int $index, $default = null)
    {
        $values = $this->request->getPost($key);
        if (!is_array($values)) {
            return $default;
        }
        return array_key_exists($index, $values) ? $values[$index] : $default;
    }

    private function normalizeProviderSplitPayloads(int $clinicId, float $grossAmount): array
    {
        $enabled = filter_var($this->request->getPost('provider_split_enabled'), FILTER_VALIDATE_BOOLEAN);
        if (!$enabled) {
            return [];
        }

        $types = $this->request->getPost('provider_type');
        if (!is_array($types) || empty($types)) {
            throw new \RuntimeException('Add at least one clinical provider allocation.');
        }

        $payloads = [];
        $seenProviders = [];
        $totalProviderShare = 0.0;

        foreach (array_values($types) as $index => $providerTypeRaw) {
            $providerType = strtolower(trim((string) $providerTypeRaw));
            if (!in_array($providerType, ['user', 'guest'], true)) {
                throw new \RuntimeException('Please select a valid provider type.');
            }

            $providerUserId = null;
            $providerNameSnapshot = null;
            if ($providerType === 'user') {
                $providerUserId = intval($this->requestArrayValue('provider_user_id', $index, 0));
                if ($providerUserId <= 0) {
                    throw new \RuntimeException('Please select a provider user.');
                }
                $membership = $this->clinicUserModel->findActiveMembershipByClinicAndUser($clinicId, $providerUserId);
                if (!$membership) {
                    throw new \RuntimeException('Selected provider user is not active in this clinic.');
                }
                $providerKey = 'user:' . $providerUserId;
            } else {
                $providerNameSnapshot = trim((string) $this->requestArrayValue('provider_name_snapshot', $index, ''));
                if ($providerNameSnapshot === '') {
                    throw new \RuntimeException('Please enter guest provider name.');
                }
                $providerKey = 'guest:' . mb_strtolower($providerNameSnapshot);
            }

            if (isset($seenProviders[$providerKey])) {
                throw new \RuntimeException('Each clinical provider can only appear once per transaction.');
            }
            $seenProviders[$providerKey] = true;

            $splitMode = strtolower((string) $this->requestArrayValue('provider_split_mode', $index, 'percent'));
            if (!in_array($splitMode, ['percent', 'fixed'], true)) {
                throw new \RuntimeException('Please select a valid split mode.');
            }

            $splitValue = floatval($this->requestArrayValue('provider_split_value', $index, 0));
            if ($splitValue < 0) {
                throw new \RuntimeException('Provider split value must be 0 or greater.');
            }
            if ($splitMode === 'percent' && $splitValue > 100) {
                throw new \RuntimeException('Provider split percentage cannot exceed 100.');
            }

            $providerShareAmount = $splitMode === 'percent'
                ? round($grossAmount * ($splitValue / 100), 2)
                : min(round($splitValue, 2), round($grossAmount, 2));
            $providerShareAmount = max(0, min($providerShareAmount, round($grossAmount, 2)));
            $totalProviderShare += $providerShareAmount;

            $markPaidNow = ((string) $this->requestArrayValue('provider_mark_paid_now', $index, '0')) === '1';
            $providerPaidAmount = 0.0;
            $providerPaymentMethod = null;
            $providerPaidDate = null;
            if ($markPaidNow && $providerShareAmount > 0) {
                $providerPaidAmount = floatval($this->requestArrayValue('provider_paid_amount', $index, $providerShareAmount));
                $providerPaidAmount = max(0, min(round($providerPaidAmount, 2), $providerShareAmount));
                if ($providerPaidAmount > 0) {
                    $providerPaymentMethod = (string) ($this->requestArrayValue('provider_paid_method', $index, 'cash') ?: 'cash');
                    if (!in_array($providerPaymentMethod, ['cash', 'card', 'bank_transfer', 'check', 'other'], true)) {
                        $providerPaymentMethod = 'cash';
                    }
                    $postedDate = $this->requestArrayValue('provider_paid_date', $index, null);
                    $providerPaidDate = (string) ($this->normalizeDateOnly($postedDate) ?: date('Y-m-d'));
                }
            }

            $payloads[] = [
                'id' => intval($this->requestArrayValue('provider_payout_id', $index, 0)) ?: null,
                'provider_type' => $providerType,
                'provider_user_id' => $providerUserId ?: null,
                'provider_name_snapshot' => $providerNameSnapshot,
                'split_mode' => $splitMode,
                'split_value' => $splitValue,
                'split_value_input' => $this->requestArrayValue('provider_split_value', $index, null),
                'gross_amount' => round($grossAmount, 2),
                'provider_share_amount' => round($providerShareAmount, 2),
                'clinic_share_amount' => 0.0,
                'provider_paid_amount' => round($providerPaidAmount, 2),
                'provider_balance_due' => round(max(0, $providerShareAmount - $providerPaidAmount), 2),
                'status' => $providerShareAmount <= 0 ? 'paid' : (($providerPaidAmount >= $providerShareAmount) ? 'paid' : ($providerPaidAmount > 0 ? 'partial' : 'unpaid')),
                'currency' => settings()->get('currency', 'ILS'),
                'notes' => trim((string) $this->requestArrayValue('provider_split_notes', $index, '')),
                'provider_payment_method' => $providerPaymentMethod,
                'provider_paid_date' => $providerPaidDate,
            ];
        }

        if ($totalProviderShare - round($grossAmount, 2) > 0.0001) {
            throw new \RuntimeException('Total clinical provider compensation cannot exceed the collected amount.');
        }

        $clinicShareAmount = round(max(0, $grossAmount - $totalProviderShare), 2);
        foreach ($payloads as &$payload) {
            $payload['clinic_share_amount'] = $clinicShareAmount;
        }
        unset($payload);

        return $payloads;
    }

    private function upsertProviderPayouts(int $clinicId, int $financeId, int $patientId, float $grossAmount): void
    {
        $payloads = $this->normalizeProviderSplitPayloads($clinicId, $grossAmount);
        // Cooperate with same parent -> payout ordering, locking current payment rows
        $existingRows = $this->financeMutationService->lockPayouts($clinicId, $financeId);
        $existingById = [];
        foreach ($existingRows as $row) {
            $existingById[(int) $row['id']] = $row;
        }

        if (empty($payloads)) {
            foreach ($existingRows as $existing) {
                $existingId = (int) $existing['id'];
                if (($existing['status'] ?? '') === 'void') {
                    throw new \DomainException(lang('Finance.voidProviderAllocationProtected'));
                }
                $payments = $this->financeMutationService->payoutPayments($clinicId, $existingId);
                $ledgerPaid = round(array_sum(array_column($payments, 'amount')), 2);
                $cachedPaid = round((float) ($existing['provider_paid_amount'] ?? 0), 2);
                $actualPaid = round(max($ledgerPaid, $cachedPaid), 2);
                if ($payments !== [] || $actualPaid > 0) {
                    throw new \RuntimeException('Cannot disable clinical provider compensation after payout payments are recorded.');
                }
            }
            foreach ($existingRows as $existing) {
                if (!$this->providerPayoutModel->delete((int) $existing['id'])) {
                    throw new \RuntimeException('Failed to delete provider allocation.');
                }
            }
            return;
        }

        $keptIds = [];
        foreach ($payloads as $payload) {
            $payoutData = [
                'finance_id' => $financeId,
                'patient_id' => $patientId,
                'provider_type' => $payload['provider_type'],
                'provider_user_id' => $payload['provider_user_id'],
                'provider_name_snapshot' => $payload['provider_name_snapshot'],
                'split_mode' => $payload['split_mode'],
                'split_value' => $payload['split_value'],
                'gross_amount' => $payload['gross_amount'],
                'provider_share_amount' => $payload['provider_share_amount'],
                'clinic_share_amount' => $payload['clinic_share_amount'],
                'provider_paid_amount' => $payload['provider_paid_amount'],
                'provider_balance_due' => $payload['provider_balance_due'],
                'status' => $payload['status'],
                'currency' => $payload['currency'],
                'notes' => $payload['notes'],
                'created_by' => $this->resolveActorUserId(),
            ];

            $payoutId = null;
            if (!empty($payload['id'])) {
                $payoutId = (int) $payload['id'];
                $existing = $existingById[$payoutId] ?? null;
                if (!$existing) {
                    throw new \RuntimeException('A provider allocation could not be matched for update.');
                }

                if (($existing['status'] ?? '') === 'void') {
                    $this->assertVoidProviderAllocationRoundtrip($existing, $payoutData, $payload['split_value_input'] ?? null);
                    // Exact form roundtrips may update unrelated metadata, never void history.
                    $keptIds[] = $payoutId;
                    continue;
                }

                $payments = $this->financeMutationService->payoutPayments($clinicId, $payoutId);
                $ledgerPaid = round(array_sum(array_column($payments, 'amount')), 2);
                $cachedPaid = round((float) ($existing['provider_paid_amount'] ?? 0), 2);
                $actualPaid = round(max($ledgerPaid, $cachedPaid), 2);

                if ($payments !== [] || $actualPaid > 0) {
                    if ((int) ($existing['patient_id'] ?? 0) !== $patientId
                        || $existing['provider_type'] !== $payload['provider_type']
                        || (int) ($existing['provider_user_id'] ?? 0) !== (int) ($payload['provider_user_id'] ?? 0)) {
                        throw new \RuntimeException('Cannot reassign provider allocation after payout payments are recorded.');
                    }
                    if ($existing['provider_type'] === 'guest'
                        && trim((string) ($existing['provider_name_snapshot'] ?? '')) !== trim((string) ($payload['provider_name_snapshot'] ?? ''))) {
                        throw new \RuntimeException('Cannot reassign provider allocation after payout payments are recorded.');
                    }
                    if ((string) ($existing['currency'] ?? '') !== (string) ($payload['currency'] ?? '')) {
                        throw new \RuntimeException('Cannot change currency of a provider allocation after payout payments are recorded.');
                    }
                    if ($payload['provider_share_amount'] < $actualPaid) {
                        throw new \RuntimeException('Provider share cannot be lower than payout already recorded.');
                    }
                }

                $additionalPaymentAmount = round((float) ($payload['provider_paid_amount'] ?? 0), 2);
                $remainingBeforeInlinePayment = round(max(0, $payload['provider_share_amount'] - $actualPaid), 2);
                if ($additionalPaymentAmount > $remainingBeforeInlinePayment) {
                    throw new \RuntimeException('Provider payment cannot exceed the remaining provider balance.');
                }

                if ($additionalPaymentAmount > 0) {
                    $inlineMethod = $payload['provider_payment_method'] ?? 'cash';
                    if (!in_array($inlineMethod, ['cash', 'card', 'bank_transfer', 'check', 'other'], true)) {
                        $inlineMethod = 'cash';
                    }
                    $inlineAccount = $this->normalizeLiquidityAccountInput($inlineMethod, 'out', 'provider_payout');
                    $paidDate = $payload['provider_paid_date'] ?? date('Y-m-d');

                    if (!$this->providerPayoutPaymentModel->insert([
                        'clinic_id' => $clinicId,
                        'provider_payout_id' => $payoutId,
                        'amount' => $additionalPaymentAmount,
                        'payment_method' => $inlineMethod,
                        'liquidity_account' => $inlineAccount,
                        'paid_date' => $paidDate,
                        'notes' => 'Paid while updating transaction',
                        'created_by' => $this->resolveActorUserId(),
                    ])) {
                        throw new \RuntimeException('Failed to record provider payout payment.');
                    }

                    $actualPaid = round($actualPaid + $additionalPaymentAmount, 2);
                }

                $payoutData['provider_paid_amount'] = $actualPaid;
                $payoutData['provider_balance_due'] = round(max(0, $payload['provider_share_amount'] - $actualPaid), 2);
                $payoutData['status'] = $payoutData['provider_balance_due'] <= 0 ? 'paid' : ($actualPaid > 0 ? 'partial' : 'unpaid');
                if (!$this->providerPayoutModel->update($payoutId, $payoutData)) {
                    throw new \RuntimeException('Failed to update provider allocation.');
                }
            } else {
                if (!$this->providerPayoutModel->insert($payoutData)) {
                    throw new \RuntimeException('Failed to insert provider allocation.');
                }
                $payoutId = (int) $this->providerPayoutModel->getInsertID();
                if ($payoutId <= 0) {
                    throw new \RuntimeException('Failed to retrieve provider allocation ID.');
                }
                if ($payload['provider_paid_amount'] > 0) {
                    $inlineMethod = $payload['provider_payment_method'] ?? 'cash';
                    if (!in_array($inlineMethod, ['cash', 'card', 'bank_transfer', 'check', 'other'], true)) {
                        $inlineMethod = 'cash';
                    }
                    $inlineAccount = $this->normalizeLiquidityAccountInput($inlineMethod, 'out', 'provider_payout');
                    if (!$this->providerPayoutPaymentModel->insert([
                        'clinic_id' => $clinicId,
                        'provider_payout_id' => $payoutId,
                        'amount' => $payload['provider_paid_amount'],
                        'payment_method' => $inlineMethod,
                        'liquidity_account' => $inlineAccount,
                        'paid_date' => $payload['provider_paid_date'] ?? date('Y-m-d'),
                        'notes' => 'Paid at transaction creation',
                        'created_by' => $this->resolveActorUserId(),
                    ])) {
                        throw new \RuntimeException('Failed to record provider payout payment.');
                    }
                }
            }

            $keptIds[] = $payoutId;
            $this->syncProviderPayoutStatus($clinicId, $payoutId);
        }

        foreach ($existingRows as $existing) {
            $existingId = (int) $existing['id'];
            if (in_array($existingId, $keptIds, true)) {
                continue;
            }
            if (($existing['status'] ?? '') === 'void') {
                throw new \DomainException(lang('Finance.voidProviderAllocationProtected'));
            }
            $payments = $this->financeMutationService->payoutPayments($clinicId, $existingId);
            $ledgerPaid = round(array_sum(array_column($payments, 'amount')), 2);
            $cachedPaid = round((float) ($existing['provider_paid_amount'] ?? 0), 2);
            $actualPaid = round(max($ledgerPaid, $cachedPaid), 2);
            if ($payments !== [] || $actualPaid > 0) {
                throw new \RuntimeException('Cannot remove a provider allocation after payout payments are recorded.');
            }
            if (!$this->providerPayoutModel->delete($existingId)) {
                throw new \RuntimeException('Failed to delete provider allocation.');
            }
        }
    }

    /** Void rows are retained verbatim; form normalization is not a cancellation workflow. */
    private function assertVoidProviderAllocationRoundtrip(array $existing, array $proposed, mixed $rawSplitValue = null): void
    {
        \App\Services\ProviderAllocationRoundtripPolicy::assertEquivalent($existing, $proposed, $rawSplitValue);
    }

    private function syncProviderPayoutStatus(int $clinicId, int $payoutId): void
    {
        $payout = $this->providerPayoutModel->findByClinic($clinicId, $payoutId);
        if (!$payout || ($payout['status'] ?? '') === 'void') {
            return;
        }

        $payments = $this->financeMutationService->payoutPayments($clinicId, $payoutId);
        $totalPaid = round(array_sum(array_column($payments, 'amount')), 2);
        $cachedPaid = round((float) ($payout['provider_paid_amount'] ?? 0), 2);
        $effectivePaid = round(max($totalPaid, $cachedPaid), 2);
        $share = floatval($payout['provider_share_amount'] ?? 0);
        $balance = max(0, round($share - $effectivePaid, 2));

        $status = 'unpaid';
        if ($share <= 0 || $balance <= 0) {
            $status = 'paid';
        } elseif ($effectivePaid > 0) {
            $status = 'partial';
        }

        $this->providerPayoutModel->setValidationRules([]);
        if (!$this->providerPayoutModel->update($payoutId, [
            'provider_paid_amount' => $effectivePaid,
            'provider_balance_due' => $balance,
            'status' => $status,
        ])) {
            throw new \RuntimeException('Failed to sync provider payout status.');
        }
    }

    public function index()
    {
        $clinicId = session()->get('active_clinic_id');
        $expenseViewData = $this->buildExpenseViewData();

        $data = [
            'title' => 'Finance Management',
            'finances' => [], // Data will be loaded via AJAX
            // Summary stats are loaded asynchronously via GET finance/stats.
            'can_access_finance_reports' => $clinicId ? $this->canAccessFinanceReports((int) $clinicId) : false,
            'disableDataTables' => true, // Disable DataTables scripts for custom implementation
            'currency_position' => settings()->get('currency_position', 'before'),
            'currency_symbol' => settings()->getCurrencySymbol(),
            'patients' => [],
            'clinic_providers' => $clinicId ? $this->getClinicProviders((int) $clinicId) : [],
            'validation' => session()->getFlashdata('validation') ?: \Config\Services::validation(),
            'loadSelect2' => true,
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'expense_category_options' => $expenseViewData['expense_category_options'] ?? [],
            'supplier_directory' => $expenseViewData['supplier_directory'] ?? [],
            'selected_supplier_id' => $expenseViewData['selected_supplier_id'] ?? 0,
        ];

        return $this->view('finance/index', $data);
    }

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to create a transaction.');
        }

        $patientId = $this->request->getGet('patient_id');
        $patientId = is_numeric($patientId) ? (int)$patientId : null;
        $selectedPatient = null;
        if ($patientId) {
            $selectedPatient = $this->patientModel->where('clinic_id', $clinicId)->find($patientId);
            if (!$selectedPatient) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException('Patient not found');
            }
        }

        $returnTo = $this->resolveTransactionReturnTo(
            $this->request->getGet('return_to'),
            (int) $clinicId,
            $patientId
        );
        if (!$returnTo && $patientId && $this->hasActorPermission('patients', 'view')) {
            $returnTo = 'patient/' . $patientId;
        }
        $selectedChargeLineIds = $this->normalizeClinicalChargeLineIdList(
            $this->request->getGet('clinical_charge_line_ids') ?? []
        );
        $clinicalChargeLines = $patientId
            ? $this->chargeLineService->getInvoiceableForPatient((int) $clinicId, (int) $patientId)
            : [];
        $transactionTypePreset = $this->resolveCreateTransactionTypePreset(
            $this->request->getGet('transaction_type'),
            $patientId,
            $selectedChargeLineIds,
            $clinicalChargeLines
        );

        $data = [
            'title' => 'New Financial Transaction',
            'can_initial_receipt' => config('FinanceCheckout')->enabled && $this->hasActorPermission('finance', 'edit'),
            'checkout_request_key' => bin2hex(random_bytes(24)),
            'patients' => $selectedPatient ? [$selectedPatient] : [], // S4-02f: No bulk preload
            'examinations' => [], // S4-02f: No bulk preload
            'clinic_providers' => $this->getClinicProviders((int) $clinicId),
            'validation' => \Config\Services::validation(),
            'loadSelect2' => true,
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'clinical_charge_lines' => $clinicalChargeLines,
            'selected_clinical_charge_line_ids' => $selectedChargeLineIds,
            'transaction_type_preset' => $transactionTypePreset,
            'selected_patient_id' => $patientId,
            'return_to' => $returnTo
        ];

        return $this->view('finance/create', $data);
    }

    public function createExpense()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to create an expense.');
        }

        return $this->view('finance/expense_create', $this->buildExpenseViewData());
    }

    public function storeExpense()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $rules = [
            'counterparty_name' => 'required|max_length[150]',
            'supplier_id' => 'permit_empty|integer',
            'expense_category' => 'required|in_list[' . implode(',', array_keys($this->getExpenseCategoryOptions())) . ']',
            'amount_original' => 'required|decimal|greater_than[0]',
            'currency' => 'required|in_list[ILS,USD,JOD,EUR,GBP]',
            'payment_method' => 'required|in_list[cash,card,bank_transfer,check,insurance,other]',
            'payment_status' => 'permit_empty|in_list[pending,partial,paid]',
            'amount_paid' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'discount_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'tax_percentage' => 'permit_empty|decimal|greater_than_equal_to[0]|less_than_equal_to[100]',
            'transaction_date' => 'permit_empty|valid_date',
            'paid_date' => 'permit_empty|valid_date',
            'due_date' => 'permit_empty|valid_date',
        ];
        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $amountOriginal = floatval($this->request->getPost('amount_original'));
        try {
            [$supplierId, $counterpartyName] = $this->resolveExpenseSupplierSelection((int) $clinicId);
        } catch (\RuntimeException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
        $currency = $this->request->getPost('currency') ?: settings()->get('currency', 'ILS');
        $baseCurrency = settings()->get('currency', 'ILS');
        $exchangeRate = floatval($this->request->getPost('exchange_rate') ?? 0);
        if ($currency === $baseCurrency) {
            $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;
        } elseif ($exchangeRate <= 0) {
            return redirect()->back()->withInput()->with('error', 'Exchange rate is required for non-default currency.');
        }

        $amount = $amountOriginal * $exchangeRate;
        $rawDiscount = $this->request->getPost('discount_amount');
        if ($rawDiscount !== null && $rawDiscount !== '') {
            if (!is_numeric($rawDiscount) || !is_finite((float) $rawDiscount) || (float) $rawDiscount < 0) {
                return redirect()->back()->withInput()->with('error', 'Discount amount must be a non-negative number.');
            }
        }
        $discountAmount = floatval($rawDiscount ?? 0);
        if ($discountAmount > $amount) {
            return redirect()->back()->withInput()->with('error', 'Discount amount cannot exceed the total amount.');
        }
        $taxPercentage = floatval($this->request->getPost('tax_percentage') ?? 0);
        $taxableBase = max(0, $amount - $discountAmount);
        $taxAmount = $taxableBase * ($taxPercentage / 100);
        $totalAmount = $amount - $discountAmount + $taxAmount;
        $expensePaymentState = $this->buildExpensePaymentState($totalAmount);
        $transactionDate = $this->resolveFinanceTransactionDate(
            $this->normalizePostedDateOnly('transaction_date'),
            $expensePaymentState['paid_date'] ?: date('Y-m-d')
        );

        $financeData = [
            'patient_id' => null,
            'examination_id' => null,
            'transaction_type' => 'expense',
            'amount' => $amount,
            'currency' => $currency,
            'amount_original' => $amountOriginal,
            'exchange_rate' => $exchangeRate,
            'payment_method' => $this->request->getPost('payment_method'),
            'liquidity_account' => null,
            'payment_status' => $expensePaymentState['payment_status'],
            'description' => $this->request->getPost('description'),
            'service_type' => 'other',
            'expense_category' => $this->request->getPost('expense_category'),
            'counterparty_name' => $counterpartyName,
            'supplier_id' => $supplierId,
            'service_details' => $this->request->getPost('service_details'),
            'discount_amount' => $discountAmount,
            'tax_percentage' => $taxPercentage,
            'tax_amount' => $taxAmount,
            'amount_paid' => $expensePaymentState['amount_paid'],
            'balance_due' => $expensePaymentState['balance_due'],
            'due_date' => $expensePaymentState['due_date'],
            'paid_date' => $expensePaymentState['paid_date'],
            'transaction_date' => $transactionDate,
            'notes' => $this->request->getPost('notes'),
            'created_by' => $this->resolveActorUserId(),
        ];

        $transactionStarted = false;
        try {
            if (!$this->isTransactionContextSafe() || $this->resolveActorUserId() <= 0) {
                throw new \RuntimeException('Expense creation requires its own authenticated transaction.');
            }
            $transactionStarted = $this->db->transBegin();
            if (!$transactionStarted) {
                throw new \RuntimeException('Unable to start expense creation transaction.');
            }

            if (!$this->financeModel->insert($financeData)) {
                $this->db->transRollback();
                $transactionStarted = false;
                log_message('error', 'Expense insert failed: ' . json_encode($this->financeModel->errors()));
                return redirect()->back()->withInput()->with('error', lang('Finance.expenseSaveFailed'));
            }

            $financeId = (int) $this->financeModel->getInsertID();
            if (($expensePaymentState['amount_paid'] ?? 0) > 0) {
                $paymentData = [
                    'finance_id' => $financeId,
                    'amount' => (float) $expensePaymentState['amount_paid'],
                    'type' => 'payment',
                    'payment_method' => $financeData['payment_method'],
                    'liquidity_account' => $this->resolveExpenseOutgoingLiquidityAccount((string) $financeData['payment_method']),
                    'payment_date' => $expensePaymentState['paid_date'] ?: date('Y-m-d'),
                    'notes' => 'Initial expense settlement',
                    'created_by' => $this->resolveActorUserId(),
                ];
                if ($this->supportsFinancePaymentExchangeFields()) {
                    $paymentData['currency'] = $financeData['currency'];
                    $paymentData['amount_original'] = round(((float) $expensePaymentState['amount_paid']) / max(0.0001, (float) $financeData['exchange_rate']), 2);
                    $paymentData['exchange_rate'] = $financeData['exchange_rate'];
                }
                if (!$this->financePaymentModel->insert($paymentData)) {
                    $this->db->transRollback();
                    $transactionStarted = false;
                    return redirect()->back()->withInput()->with('error', 'Failed to record the initial expense payment.');
                }
            }

            $attachmentFile = $this->request->getFile('attachment');
            if ($attachmentFile && $attachmentFile->isValid() && $attachmentFile->getName() !== '') {
                $validation = $this->validateFinanceAttachment($attachmentFile);
                if ($validation !== null) {
                    $this->db->transRollback();
                    $transactionStarted = false;
                    return redirect()->back()->withInput()->with('error', $validation);
                }
                $financeRecord = $this->financeModel->find($financeId) ?: ['id' => $financeId, 'paid_date' => ($expensePaymentState['paid_date'] ?: date('Y-m-d'))];
                $archiveName = $this->generateFinanceArchiveName($financeRecord, (int) $clinicId, 'attachment', $attachmentFile);
                $this->attachmentModel->supersedePrevious($clinicId, 'finance', $financeId, 'attachment');
                $this->storageService->store($attachmentFile, $clinicId, 'finance', $financeId, 'attachment', [
                    'display_name' => $archiveName,
                ]);
            }
            $this->syncFinanceSettlementStatus($financeId, (int) $clinicId);
            $this->activityLogger->logFinanceActivity(
                'create',
                $financeId,
                "New expense of " . settings()->getCurrencySymbol() . number_format($totalAmount, 2) . " recorded for " . ($financeData['counterparty_name'] ?: 'counterparty')
            );

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                $transactionStarted = false;
                return redirect()->back()->withInput()->with('error', 'Failed to create expense.');
            }
            if (!$this->db->transCommit()) {
                throw new \RuntimeException('Unable to commit expense creation.');
            }
            $transactionStarted = false;

            $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['finance', 'finance/payables', 'inventory/suppliers']);
            return $this->redirectAfterWorkflow($returnTo ?: 'finance/' . $financeId, ['finance', 'finance/payables', 'inventory/suppliers'])
                ->with('success', 'Expense has been recorded successfully.');
        } catch (\Throwable $e) {
            if ($transactionStarted && (int) $this->db->transDepth > 0) {
                $this->db->transRollback();
            }
            log_message('error', 'Expense create failed: ' . $e->getMessage());
            return redirect()->back()->withInput()->with('error', lang('Finance.expenseSaveFailed'));
        }
    }

    public function store()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $checkoutRequested = $this->request->getPost('initial_receipt') === '1';
        $rawCheckout = $this->request->getPost('initial_receipt');
        if ($rawCheckout !== null && $rawCheckout !== '' && $rawCheckout !== '0' && $rawCheckout !== '1') {
            return $this->response->setStatusCode(422)->setBody(esc(lang('Finance.checkoutInvalid')));
        }
        if ($checkoutRequested && (!config('FinanceCheckout')->enabled
            || !$this->permissionService->hasPermission($this->resolveActorUserId(), 'finance', 'edit')
            || $this->request->getPost('transaction_type') !== 'invoice')) {
            return $this->response->setStatusCode(403)->setBody(esc(lang('Finance.checkoutUnavailable')));
        }

        $selectedChargeLineIds = $this->selectedClinicalChargeLineIds();
        $usingClinicalChargeLines = $this->request->getPost('transaction_type') === 'invoice' && $selectedChargeLineIds !== [];
        $rules = [
            'patient_id' => 'required|integer',
            'transaction_type' => 'required|in_list[payment,invoice,refund,adjustment]',
            'amount_original' => ($usingClinicalChargeLines ? 'permit_empty' : 'required|decimal|greater_than[0]'),
            'currency' => ($usingClinicalChargeLines ? 'permit_empty|in_list[ILS,USD,JOD,EUR,GBP]' : 'required|in_list[ILS,USD,JOD,EUR,GBP]'),
            'payment_method' => 'required|in_list[cash,card,bank_transfer,check,insurance,other]',
            'service_type' => 'required|in_list[consultation,treatment,medication,procedure,other]',
            'discount_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'tax_percentage' => 'permit_empty|decimal|greater_than_equal_to[0]|less_than_equal_to[100]',
            'transaction_date' => 'permit_empty|valid_date',
        ];

        if (!$this->validate($rules)) {
            if ($this->request->getPost('source_modal') === 'finance_income_quick_create') {
                return redirect()->to(base_url('finance'))
                    ->withInput()
                    ->with('errors', $this->validator->getErrors())
                    ->with('error', 'Please review the highlighted fields.');
            }
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $patientId = intval($this->request->getPost('patient_id') ?? 0);
        $examId = intval($this->request->getPost('examination_id') ?? 0);
        $ownershipError = $this->validateOwnedFinanceReferences((int) $clinicId, $patientId ?: null, $examId ?: null);
        if ($ownershipError !== null) {
            return redirect()->back()->withInput()->with('error', $ownershipError);
        }

        $transactionStarted = false;
        $checkoutClaim = null;
        $checkoutService = null;
        $committedFinanceId = 0;
        $committedPatientId = null;
        $committedBalanceDue = 0.0;
        $committedTransactionType = '';
        try {
            if ($checkoutRequested) {
                if (!$this->isTransactionContextSafe() || !$this->db->transBegin()) {
                    throw new \RuntimeException('Unable to start invoice checkout.');
                }
                $transactionStarted = true;
                $payload = $this->request->getPost();
                unset($payload[config('Security')->tokenName], $payload['checkout_request_key'], $payload['return_to'], $payload['source_modal']);
                $scan = $this->request->getFile('check_scan');
                $payload['_check_scan_sha256'] = $scan && $scan->isValid() ? hash_file('sha256', $scan->getTempName()) : null;
                $checkoutService = new \App\Services\FinanceCheckoutRequestService($this->db);
                $checkoutClaim = $checkoutService->claim((int) $clinicId, $this->resolveActorUserId(),
                    (string) ($this->request->getPost('checkout_request_key') ?? ''), $payload, $patientId, $examId ?: null);
                // Parent locks are held; permissions are checked again before any invoice/receipt writes.
                if (!$this->permissionService->hasPermission($this->resolveActorUserId(), 'finance', 'create')
                    || !$this->permissionService->hasPermission($this->resolveActorUserId(), 'finance', 'edit')) {
                    throw new \DomainException(lang('Finance.checkoutUnavailable'));
                }
                if ($checkoutClaim['idempotent']) {
                    if (!$this->db->transCommit()) { throw new \RuntimeException('Unable to confirm prior checkout.'); }
                    $transactionStarted = false;
                    return $this->redirectAfterFinanceStoreCommit(
                        (int) $clinicId,
                        (int) $checkoutClaim['finance_id'],
                        $patientId > 0 ? $patientId : null,
                        lang('Finance.checkoutAlreadyRecorded')
                    );
                }
                $lockedOwnershipError = $this->validateOwnedFinanceReferences((int) $clinicId, $patientId ?: null, $examId ?: null);
                if ($lockedOwnershipError !== null) { throw new \DomainException($lockedOwnershipError); }

            }

        $clinicalChargeSelection = ['success' => true, 'rows' => [], 'total' => 0.0, 'currency' => null, 'service_details' => '', 'examination_id' => null];
        if ($usingClinicalChargeLines) {
            $clinicalChargeSelection = $this->chargeLineService->prepareInvoiceSelection((int) $clinicId, $patientId, $selectedChargeLineIds);
            if (!$clinicalChargeSelection['success']) {
                return redirect()->back()->withInput()->with('error', $clinicalChargeSelection['message']);
            }
        }

        // Calculate total amount
        $amountOriginal = $usingClinicalChargeLines
            ? (float) $clinicalChargeSelection['total']
            : floatval($this->request->getPost('amount_original'));
        $currency = $usingClinicalChargeLines
            ? (string) $clinicalChargeSelection['currency']
            : ($this->request->getPost('currency') ?: settings()->get('currency', 'ILS'));
        $baseCurrency = settings()->get('currency', 'ILS');
        $rawExchangeRate = $this->request->getPost('exchange_rate');
        $exchangeRate = floatval($rawExchangeRate ?? 0);
        if ($currency === $baseCurrency) {
            if ($checkoutRequested && $rawExchangeRate !== null && $rawExchangeRate !== ''
                && (!is_numeric($rawExchangeRate) || !is_finite($exchangeRate) || $exchangeRate !== 1.0)) {
                throw new \DomainException(lang('Finance.checkoutBaseRate'));
            }
            $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;
        } elseif ($exchangeRate <= 0) {
            return redirect()->back()->withInput()->with('error', 'Exchange rate is required for non-default currency.');
        }

        $amount = $amountOriginal * $exchangeRate;
        $rawDiscount = $this->request->getPost('discount_amount');
        if ($rawDiscount !== null && $rawDiscount !== '') {
            if (!is_numeric($rawDiscount) || !is_finite((float) $rawDiscount) || (float) $rawDiscount < 0) {
                return redirect()->back()->withInput()->with('error', 'Discount amount must be a non-negative number.');
            }
        }
        $discountAmount = floatval($rawDiscount ?? 0);
        if ($discountAmount > $amount) {
            return redirect()->back()->withInput()->with('error', 'Discount amount cannot exceed the total amount.');
        }
        $taxPercentage = floatval($this->request->getPost('tax_percentage') ?? 0);
        $taxableBase = max(0, $amount - $discountAmount);
        $taxAmount = $taxableBase * ($taxPercentage / 100);
        $totalAmount = $amount - $discountAmount + $taxAmount;
        $transactionType = $this->request->getPost('transaction_type');
        $dueDate = $this->normalizePostedDateOnly('due_date');
        $paidDate = $this->normalizePostedDateOnly('paid_date');
        $today = $checkoutRequested
            ? (new \DateTimeImmutable('now', (new \App\Services\ClinicSchedulingSettings($this->db))->timezone((int) $clinicId)))->format('Y-m-d')
            : date('Y-m-d');
        $transactionDate = $this->resolveFinanceTransactionDate($this->normalizePostedDateOnly('transaction_date'), $paidDate ?: $today);

        $amountPaid = 0;
        $balanceDue = 0;
        $paymentStatus = 'pending';
        if ($transactionType === 'invoice') {
            $amountPaid = 0;
            $balanceDue = $totalAmount;
            $paymentStatus = (!empty($dueDate) && strtotime($dueDate) < strtotime($today)) ? 'overdue' : 'pending';
            $paidDate = null;
        } else {
            $amountPaid = $totalAmount;
            $balanceDue = 0;
            $paymentStatus = 'paid';
            $paidDate = $paidDate ?: $today;
            $dueDate = null;
        }

        $financeData = [
            'patient_id' => $this->request->getPost('patient_id'),
            'examination_id' => $usingClinicalChargeLines && !empty($clinicalChargeSelection['examination_id'])
                ? (int) $clinicalChargeSelection['examination_id']
                : $this->request->getPost('examination_id'),
            'transaction_type' => $transactionType,
            'amount' => $amount,
            'currency' => $currency,
            'amount_original' => $amountOriginal,
            'exchange_rate' => $exchangeRate,
            'payment_method' => $this->request->getPost('payment_method'),
            'liquidity_account' => $this->resolveDirectFinanceLiquidityAccount((string) $transactionType, (string) $this->request->getPost('payment_method')),
            'payment_status' => $paymentStatus,
            'description' => $this->request->getPost('description'),
            'service_type' => $usingClinicalChargeLines ? 'treatment' : $this->request->getPost('service_type'),
            'service_details' => $usingClinicalChargeLines
                ? trim((string) $this->request->getPost('service_details') . "\n" . (string) $clinicalChargeSelection['service_details'])
                : $this->request->getPost('service_details'),
            'discount_amount' => $discountAmount,
            'tax_percentage' => $taxPercentage,
            'tax_amount' => $taxAmount,
            'amount_paid' => $amountPaid,
            'balance_due' => $balanceDue,
            'due_date' => $dueDate,
            'paid_date' => $paidDate,
            'transaction_date' => $transactionDate,
            'notes' => $this->request->getPost('notes'),
            'created_by' => $this->resolveActorUserId()
        ];

            if ((!$transactionStarted && !$this->isTransactionContextSafe()) || $this->resolveActorUserId() <= 0) {
                throw new \RuntimeException($transactionType === 'invoice'
                    ? 'Invoice creation requires its own authenticated transaction.'
                    : 'Finance creation requires its own authenticated transaction.');
            }
            if (!$transactionStarted) { $transactionStarted = $this->db->transBegin(); }
            if (!$transactionStarted) {
                throw new \RuntimeException($transactionType === 'invoice'
                    ? 'Unable to start invoice creation.'
                    : 'Unable to start finance creation.');
            }

            if ($this->financeModel->insert($financeData)) {
            $financeId = $this->financeModel->getInsertID();

            $checkFile = $this->request->getFile('check_scan');
            if ($checkFile && $checkFile->isValid() && ($this->request->getPost('payment_method') === 'check')) {
                $validation = $this->validateCheckScan($checkFile);
                if ($validation !== null) {
                    $this->db->transRollback();
                    $transactionStarted = false;
                    return redirect()->back()->withInput()->with('error', $validation);
                }
                $financeRecord = $this->financeModel->find($financeId) ?: ['id' => $financeId, 'paid_date' => $paidDate];
                $archiveName = $this->generateFinanceArchiveName($financeRecord, (int) $clinicId, 'check_scan', $checkFile);
                $this->attachmentModel->supersedePrevious($clinicId, 'finance', $financeId, 'check_scan');
                $this->storageService->store($checkFile, $clinicId, 'finance', $financeId, 'check_scan', [
                    'display_name' => $archiveName,
                ]);
            }

            if ($transactionType === 'invoice') {
                if (!$this->syncInvoicePaymentStatus($financeId, session()->get('active_clinic_id'))) {
                    throw new \RuntimeException('Unable to initialize invoice settlement status.');
                }
            }

            if ($checkoutRequested) {
                $finance = $this->lockOwnedFinanceRow((int) $clinicId, (int) $financeId);
                $state = $this->financeSettlementService->getLockedSettlementState((int) $clinicId, $finance);
                $settlement = $this->normalizeFinanceSettlementInput($finance, (float) $state['remaining_base'], [
                    'amount_original' => $this->request->getPost('initial_payment_amount'),
                    'currency' => $currency,
                    'exchange_rate' => $exchangeRate,
                    'payment_method' => $financeData['payment_method'],
                    'payment_date' => $this->normalizePostedDateOnly('paid_date') ?: $today,
                    'notes' => $this->request->getPost('notes'),
                ]);
                $paymentId = $this->recordLockedFinancePayment((int) $clinicId, $finance, $settlement, $this->resolveActorUserId());
                $checkoutService->finalize((int) $clinicId, (int) $checkoutClaim['request_id'], (int) $financeId, $paymentId);
                $balanceDue = $this->financeSettlementService->getLockedSettlementState((int) $clinicId, $finance)['remaining_base'];
            }

            if ($usingClinicalChargeLines && !$this->chargeLineService->markInvoiced((int) $clinicId, $selectedChargeLineIds, (int) $financeId, $clinicalChargeSelection['rows'])) {
                $this->db->transRollback();
                $transactionStarted = false;
                return redirect()->back()->withInput()->with('error', 'Failed to link selected clinical charge lines to this invoice.');
            }

            $this->upsertProviderPayouts(
                (int) $clinicId,
                (int) $financeId,
                (int) $financeData['patient_id'],
                (float) $totalAmount
            );

            // Get patient name for the activity log
            $patient = $this->patientModel->find($financeData['patient_id']);
            $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';

            // Log the finance creation activity
            $createdAudit = $this->activityLogger->logFinanceActivity(
                'create',
                $financeId,
                "New {$financeData['transaction_type']} of " . settings()->getCurrencySymbol() . number_format($totalAmount, 2) . " created for {$patientName}"
            );

            if ($transactionType === 'invoice' && !$createdAudit) { throw new \RuntimeException('Unable to audit invoice creation.'); }

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                $transactionStarted = false;
                return redirect()->back()->withInput()->with('error', 'Failed to create financial transaction.');
            }
            $committed = $this->db->transCommit();
            if (!$committed) {
                throw new \RuntimeException($transactionType === 'invoice'
                    ? 'Unable to commit invoice creation.'
                    : 'Unable to commit financial transaction.');
            }
            $transactionStarted = false;
            $committedFinanceId = (int) $financeId;
            $committedPatientId = !empty($financeData['patient_id']) ? (int) $financeData['patient_id'] : null;
            $committedBalanceDue = (float) $balanceDue;
            $committedTransactionType = (string) $transactionType;
            } else {
                if ($transactionStarted && (int) $this->db->transDepth > 0) {
                    $this->db->transRollback();
                    $transactionStarted = false;
                }
                $errors = $this->financeModel->errors();
                log_message('error', 'Finance creation failed: ' . json_encode($errors));
                log_message('error', 'Finance create rejected: clinic={clinic}, type={type}', ['clinic' => (int) $clinicId, 'type' => (string) $transactionType]);
                return redirect()->back()->withInput()->with('error', 'Failed to create financial transaction. Please check your input and try again.');
            }
        } catch (\Throwable $e) {
            if ($transactionStarted && (int) $this->db->transDepth > 0) {
                $this->db->transRollback();
            }
            log_message('error', 'Finance create failed with provider split: ' . $e->getMessage());
            return redirect()->back()->withInput()->with('error', $checkoutRequested && !($e instanceof \DomainException) ? lang('Finance.checkoutFailed') : $e->getMessage());
        } finally {
            if ($transactionStarted && (int) $this->db->transDepth > 0) {
                $this->db->transRollback();
            }
        }

        if ($committedTransactionType === 'invoice' && $committedBalanceDue > 0) {
            try {
                $this->whatsAppWorkflowService->queueInvoicePaymentReminder((int) $clinicId, $committedFinanceId, $this->resolveActorUserId(), 'created');
            } catch (\Throwable $e) {
                log_message('warning', 'WhatsApp invoice reminder enqueue failed: event=FINANCE_WHATSAPP_REMINDER_FAILED finance_id={finance_id} exception={exception}', [
                    'finance_id' => $committedFinanceId,
                    'exception' => get_class($e),
                ]);
            }
        }

        return $this->redirectAfterFinanceStoreCommit(
            (int) $clinicId,
            $committedFinanceId,
            $committedPatientId,
            'Financial transaction has been created successfully!'
        );
    }

    private function selectedClinicalChargeLineIds(): array
    {
        return $this->normalizeClinicalChargeLineIdList($this->request->getPost('clinical_charge_line_ids') ?? []);
    }

    private function normalizeClinicalChargeLineIdList($ids): array
    {
        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $finance = $this->financeModel
            ->select('finances.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('users', 'users.id = finances.created_by', 'left')
            ->where('finances.clinic_id', $clinicId)
            ->where('finances.id', $id)
            ->first();

        if (!$finance) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Financial transaction not found');
        }

        $projectedRows = $this->financeModel->withInvoiceCorrectionBalances([$finance], (int) $clinicId);
        $finance = $projectedRows[0];

        $patient = !empty($finance['patient_id'])
            ? $this->patientModel->where('clinic_id', $clinicId)->find($finance['patient_id'])
            : null;
        $supplier = !empty($finance['supplier_id'])
            ? $this->supplierModel->where('clinic_id', $clinicId)->find((int) $finance['supplier_id'])
            : null;
        $examination = !empty($finance['examination_id'])
            ? $this->examinationModel->where('clinic_id', $clinicId)->find($finance['examination_id'])
            : null;
        $payments = [];
        $paidTotal = 0;
        $financeGrossAmount = floatval($finance['total_amount'] ?? ($finance['amount'] - $finance['discount_amount'] + $finance['tax_amount']));
        $providerPayouts = $this->providerPayoutModel->getRowsByFinanceId((int) $clinicId, (int) $id);
        $providerPayoutSummary = \App\Services\ProviderCurrencySummary::summarize($providerPayouts);
        foreach ($providerPayouts as &$providerPayout) {
            if (!empty($providerPayout['provider_user_id'])) {
                $providerUser = $this->userModel
                    ->select('first_name, last_name')
                    ->find((int) $providerPayout['provider_user_id']);
                if ($providerUser) {
                    $providerPayout['provider_first_name'] = $providerUser['first_name'] ?? '';
                    $providerPayout['provider_last_name'] = $providerUser['last_name'] ?? '';
                }
            }
            $providerPayout['payments'] = $this->providerPayoutPaymentModel
                ->where('clinic_id', $clinicId)
                ->where('provider_payout_id', $providerPayout['id'])
                ->orderBy('paid_date', 'DESC')
                ->orderBy('id', 'DESC')
                ->findAll();

        }
        unset($providerPayout);

        if (in_array(($finance['transaction_type'] ?? ''), ['invoice', 'expense'], true)) {
            $payments = $this->financePaymentModel
                ->select('finance_payments.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
                ->join('users', 'users.id = finance_payments.created_by', 'left')
                ->where('finance_payments.clinic_id', $clinicId)
                ->where('finance_payments.finance_id', $finance['id'])
                ->orderBy('payment_date', 'DESC')
                ->orderBy('finance_payments.id', 'DESC')
                ->findAll();
            $paidTotal = $this->financePaymentModel->getNetSettledAmount($clinicId, $finance['id']);
        }

        $billedClinicalChargeLines = $this->chargeLineService->getRowsForFinance((int) $clinicId, (int) $finance['id']);
        $billedTreatmentIds = [];
        foreach ($billedClinicalChargeLines as $line) {
            $treatmentId = (int) ($line['treatment_id'] ?? 0);
            if ($treatmentId > 0) {
                $billedTreatmentIds[] = $treatmentId;
            }
        }
        $billedTreatmentIds = array_values(array_unique($billedTreatmentIds));
        $billedInventoryUsageRows = [];
        if ($billedTreatmentIds !== []) {
            $billedInventoryUsageRows = $this->db->table('inventory_usage iu')
                ->select('iu.*, t.treatment_id AS treatment_number, t.treatment_name, cogs.id AS finance_entry_id, cogs.transaction_id AS finance_transaction_id')
                ->join('treatments t', 't.id = iu.treatment_id AND t.clinic_id = iu.clinic_id', 'left')
                ->join(
                    'finances cogs',
                    "cogs.clinic_id = iu.clinic_id
                    AND cogs.source_entity_type = 'inventory_usage'
                    AND cogs.source_entity_id = iu.id
                    AND cogs.transaction_type = 'expense'",
                    'left'
                )
                ->where('iu.clinic_id', (int) $clinicId)
                ->whereIn('iu.treatment_id', $billedTreatmentIds)
                ->orderBy('iu.usage_date', 'DESC')
                ->orderBy('iu.id', 'DESC')
                ->get()
                ->getResultArray();
        }

        $refundableCash = null;
        if (($finance['transaction_type'] ?? '') === 'invoice') {
            try {
                $refundableCash = $this->refundableInvoiceCash((int) $clinicId, $finance, false);
            } catch (\DomainException $e) {
                // An unverified legacy capacity is unavailable, never inferred as cash or zero.
                log_message('warning', 'Finance display: refundable capacity requires reconciliation.');
            }
        }

        $data = [
            'title' => 'Financial Transaction Details - ' . $finance['transaction_id'],
            'finance' => $finance,
            'patient' => $patient,
            'supplier' => $supplier,
            'examination' => $examination,
            'payments' => $payments,
            'paid_total' => $paidTotal,
            'refundable_cash' => $refundableCash,
            'billed_clinical_charge_lines' => $billedClinicalChargeLines,
            'billed_inventory_usage_rows' => $billedInventoryUsageRows,
            'provider_payouts' => $providerPayouts,
            'provider_payout_summary' => $providerPayoutSummary,
            'provider_payout_payment_history' => $this->getProviderPayoutPaymentHistoryByFinanceId((int) $clinicId, (int) $finance['id']),
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'supports_payment_exchange_fields' => $this->supportsFinancePaymentExchangeFields(),
            'check_attachment' => $this->attachmentModel
                ->where('clinic_id', $clinicId)
                ->where('entity_type', 'finance')
                ->where('entity_id', $finance['id'])
                ->where('purpose', 'check_scan')
                ->first(),
            'finance_attachment' => $this->attachmentModel
                ->where('clinic_id', $clinicId)
                ->where('entity_type', 'finance')
                ->where('entity_id', $finance['id'])
                ->where('purpose', 'attachment')
                ->first(),
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'finance', 'inventory/suppliers'])
        ];

        return $this->view('finance/show', $data);
    }

    private function getProviderPayoutPaymentHistoryByFinanceId(int $clinicId, int $financeId): array
    {
        $rows = $this->db->table('provider_payout_payments ppp')
            ->select("
                ppp.id,
                ppp.provider_payout_id,
                ppp.amount,
                ppp.payment_method,
                ppp.liquidity_account,
                ppp.paid_date,
                ppp.notes,
                ppp.created_at,
                ppp.created_by,
                u.first_name AS creator_first_name,
                u.last_name AS creator_last_name
            ")
            ->join('provider_payouts pp', 'pp.id = ppp.provider_payout_id AND pp.clinic_id = ppp.clinic_id', 'inner')
            ->join('users u', 'u.id = ppp.created_by', 'left')
            ->where('ppp.clinic_id', $clinicId)
            ->where('pp.finance_id', $financeId)
            ->orderBy('ppp.paid_date', 'DESC')
            ->orderBy('ppp.id', 'DESC')
            ->get()
            ->getResultArray();

        $history = [];
        foreach ($rows as $row) {
            $creatorName = trim((string) (($row['creator_first_name'] ?? '') . ' ' . ($row['creator_last_name'] ?? '')));
            $row['created_by_label'] = $creatorName !== '' ? $creatorName : null;
            $history[(int) ($row['provider_payout_id'] ?? 0)][] = $row;
        }

        return $history;
    }

    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to edit transactions.');
        }

        $finance = $this->financeModel
            ->select('finances.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('users', 'users.id = finances.created_by', 'left')
            ->where('finances.clinic_id', $clinicId)
            ->where('finances.id', $id)
            ->first();

        if (!$finance) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Financial transaction not found');
        }

        // S4-02f: Enforce clinic ownership
        if ($finance['clinic_id'] != $clinicId) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Financial transaction not found in current clinic');
        }

        if (($finance['transaction_type'] ?? '') === 'expense') {
            $data = $this->buildExpenseViewData($finance);
            $data['return_to'] = $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['finance', 'finance/payables', 'inventory/suppliers']);
            return $this->view('finance/expense_edit', $data);
        }

        $patient = $this->patientModel->where('clinic_id', $clinicId)->find($finance['patient_id']);
        $examination = $finance['examination_id'] ? $this->examinationModel->where('clinic_id', $clinicId)->find($finance['examination_id']) : null;

        $data = [
            'title' => 'Edit Financial Transaction - ' . $finance['transaction_id'],
            'finance' => $finance,
            'patients' => $patient ? [$patient] : [],
            'examinations' => $examination ? [$examination] : [],
            'clinic_providers' => $this->getClinicProviders((int) $clinicId),
            'provider_payouts' => $this->providerPayoutModel->getRowsByFinanceId((int) $clinicId, (int) $id),
            'validation' => \Config\Services::validation(),
            'loadSelect2' => true,
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'check_attachment' => $this->attachmentModel
                ->where('clinic_id', $clinicId)
                ->where('entity_type', 'finance')
                ->where('entity_id', $finance['id'])
                ->where('purpose', 'check_scan')
                ->first(),
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['patient', 'patients', 'finance'])
        ];

        return $this->view('finance/edit', $data);
    }

    public function update($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $finance = $this->financeModel->findByClinic($clinicId, $id);

        if (!$finance) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Financial transaction not found');
        }

        if (($finance['transaction_type'] ?? '') === 'invoice') {
            try {
                $payload = [];
                $transport = [config('Security')->tokenName, 'return_to', 'request_key', 'settlement_revision'];
                foreach ($this->request->getPost() as $field => $value) {
                    if (in_array($field, $transport, true)) { continue; }
                    if (!in_array($field, \App\Services\FinanceApiMutationService::ALLOWED_PAYLOAD_FIELDS, true)) {
                        throw new \DomainException('Invoice financial and provider changes require an approved correction workflow.');
                    }
                    if ($field === 'internal_note' && is_string($value) && trim($value) === '') { continue; }
                    $payload[$field] = $value;
                }
                $check = $this->request->getFile('check_scan');
                if ($check && $check->getError() !== UPLOAD_ERR_NO_FILE) {
                    throw new \DomainException('Existing invoice check documents cannot be replaced through document editing.');
                }
                (new \App\Services\FinanceApiMutationService($this->db, $this->financeModel))
                    ->updateFinance((int) $clinicId, (int) $id, $payload, $this->resolveActorUserId(), true);
                return $this->redirectAfterWorkflow('finance/' . $id, ['patient', 'patients', 'finance'])
                    ->with('success', lang('Finance.internalNoteSaved'));
            } catch (\DomainException|\InvalidArgumentException $e) {
                return redirect()->back()->withInput()->with('error', lang('Finance.invoiceChangeRejected'));
            } catch (\Throwable $e) {
                log_message('error', 'Invoice addendum failed: ' . $e->getMessage());
                return redirect()->back()->withInput()->with('error', lang('Finance.internalNoteFailed'));
            }
        }

        $rules = [
            'patient_id' => 'required|integer',
            'transaction_type' => 'required|in_list[payment,invoice,refund,adjustment]',
            'amount_original' => 'required|decimal|greater_than[0]',
            'currency' => 'required|in_list[ILS,USD,JOD,EUR,GBP]',
            'payment_method' => 'required|in_list[cash,card,bank_transfer,check,insurance,other]',
            'service_type' => 'required|in_list[consultation,treatment,medication,procedure,other]',
            'discount_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'tax_percentage' => 'permit_empty|decimal|greater_than_equal_to[0]|less_than_equal_to[100]',
            'transaction_date' => 'permit_empty|valid_date',
        ];

        if (($finance['transaction_type'] ?? '') === 'expense') {
            return $this->updateExpense($id, $finance, (int) $clinicId);
        }

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $patientId = intval($this->request->getPost('patient_id') ?? 0);
        $examId = intval($this->request->getPost('examination_id') ?? 0);
        $ownershipError = $this->validateOwnedFinanceReferences((int) $clinicId, $patientId ?: null, $examId ?: null);
        if ($ownershipError !== null) {
            return redirect()->back()->withInput()->with('error', $ownershipError);
        }

        $amountOriginal = floatval($this->request->getPost('amount_original'));
        $currency = $this->request->getPost('currency') ?: settings()->get('currency', 'ILS');
        $baseCurrency = settings()->get('currency', 'ILS');
        $exchangeRate = floatval($this->request->getPost('exchange_rate') ?? 0);
        if ($currency === $baseCurrency) {
            $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;
        } elseif ($exchangeRate <= 0) {
            return redirect()->back()->withInput()->with('error', 'Exchange rate is required for non-default currency.');
        }

        $amount = $amountOriginal * $exchangeRate;
        $rawDiscount = $this->request->getPost('discount_amount');
        if ($rawDiscount !== null && $rawDiscount !== '') {
            if (!is_numeric($rawDiscount) || !is_finite((float) $rawDiscount) || (float) $rawDiscount < 0) {
                return redirect()->back()->withInput()->with('error', 'Discount amount must be a non-negative number.');
            }
        }
        $discountAmount = floatval($rawDiscount ?? 0);
        if ($discountAmount > $amount) {
            return redirect()->back()->withInput()->with('error', 'Discount amount cannot exceed the total amount.');
        }
        $taxPercentage = floatval($this->request->getPost('tax_percentage') ?? 0);
        $taxableBase = max(0, $amount - $discountAmount);
        $taxAmount = $taxableBase * ($taxPercentage / 100);
        $totalAmount = $amount - $discountAmount + $taxAmount;
        $requestedType = (string) $this->request->getPost('transaction_type');
        $currentType = (string) ($finance['transaction_type'] ?? '');
        if ($requestedType !== $currentType) {
            return redirect()->back()->withInput()->with('error', 'Transaction type cannot be changed after creation.');
        }

        $amountPaid = floatval($finance['amount_paid'] ?? 0);
        $paymentStatus = (string) ($finance['payment_status'] ?? 'pending');
        $dueDate = $this->normalizePostedDateOnly('due_date');
        $paidDate = $this->normalizePostedDateOnly('paid_date');
        $transactionDate = $this->resolveFinanceTransactionDate(
            $this->normalizePostedDateOnly('transaction_date'),
            $paidDate ?: ($finance['paid_date'] ?? null)
        );
        if ($currentType !== 'invoice') {
            $amountPaid = $totalAmount;
            $paymentStatus = 'paid';
            $paidDate = $paidDate ?: date('Y-m-d');
            $dueDate = null;
            $transactionDate = $this->resolveFinanceTransactionDate($transactionDate, $paidDate);
        }

        if ($currentType === 'invoice' && $amountPaid > $totalAmount) {
            return redirect()->back()->withInput()->with('error', 'Invoice total cannot be less than the amount already paid.');
        }

        $financeData = [
            'patient_id' => $this->request->getPost('patient_id'),
            'examination_id' => $this->request->getPost('examination_id'),
            'transaction_type' => $currentType,
            'amount' => $amount,
            'currency' => $currency,
            'amount_original' => $amountOriginal,
            'exchange_rate' => $exchangeRate,
            'payment_method' => $this->request->getPost('payment_method'),
            'liquidity_account' => $this->resolveDirectFinanceLiquidityAccount((string) $currentType, (string) $this->request->getPost('payment_method')),
            'payment_status' => $paymentStatus,
            'description' => $this->request->getPost('description'),
            'service_type' => $this->request->getPost('service_type'),
            'service_details' => $this->request->getPost('service_details'),
            'discount_amount' => $discountAmount,
            'tax_percentage' => $taxPercentage,
            'tax_amount' => $taxAmount,
            'amount_paid' => $amountPaid,
            'balance_due' => max(0, $totalAmount - $amountPaid),
            'due_date' => $dueDate,
            'paid_date' => $paidDate,
            'transaction_date' => $transactionDate,
            'notes' => $this->request->getPost('notes')
        ];

        try {
            $this->db->transBegin();

            if ($this->financeModel->update($id, $financeData)) {
                $checkFile = $this->request->getFile('check_scan');
                if ($checkFile && $checkFile->isValid() && ($this->request->getPost('payment_method') === 'check')) {
                    $validation = $this->validateCheckScan($checkFile);
                    if ($validation !== null) {
                        $this->db->transRollback();
                        return redirect()->back()->withInput()->with('error', $validation);
                    }
                    $financeRecord = $this->financeModel->find($id) ?: ['id' => $id, 'paid_date' => $paidDate];
                    $archiveName = $this->generateFinanceArchiveName($financeRecord, (int) $clinicId, 'check_scan', $checkFile);
                    $this->attachmentModel->supersedePrevious($clinicId, 'finance', $id, 'check_scan');
                    $this->storageService->store($checkFile, $clinicId, 'finance', $id, 'check_scan', [
                        'display_name' => $archiveName,
                    ]);
                }

                if ($financeData['transaction_type'] === 'invoice') {
                    $this->syncInvoicePaymentStatus($id, $clinicId);
                }

                $this->upsertProviderPayouts(
                    (int) $clinicId,
                    (int) $id,
                    (int) $financeData['patient_id'],
                    (float) $totalAmount
                );

                // Get patient name for the activity log (scoped)
                $patient = $this->patientModel->where('clinic_id', $clinicId)->find($financeData['patient_id']);
                $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';

                // Log the finance update activity
                $this->activityLogger->logFinanceActivity(
                    'update',
                    $id,
                    "Financial transaction updated for {$patientName} - {$financeData['transaction_type']} of " . settings()->getCurrencySymbol() . number_format($financeData['amount'], 2)
                );

                if ($this->db->transStatus() === false) {
                    $this->db->transRollback();
                    return redirect()->back()->withInput()->with('error', 'Failed to update financial transaction.');
                }
                $this->db->transCommit();

                $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'finance']);
                if ($returnTo) {
                    return $this->redirectAfterWorkflow($returnTo, ['patient', 'patients', 'finance'])
                        ->with('success', 'Financial transaction has been updated successfully!');
                }

                return $this->redirectAfterWorkflow('finance/' . $id, ['patient', 'patients', 'finance'])
                    ->with('success', 'Financial transaction has been updated successfully!');
            }

            $this->db->transRollback();
            return redirect()->back()->withInput()->with('error', 'Failed to update financial transaction. Please check your input and try again.');
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'Finance update failed with provider split: ' . $e->getMessage());
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    private function updateExpense(int $id, array $finance, int $clinicId)
    {
        $rules = [
            'counterparty_name' => 'required|max_length[150]',
            'supplier_id' => 'permit_empty|integer',
            'expense_category' => 'required|in_list[' . implode(',', array_keys($this->getExpenseCategoryOptions())) . ']',
            'amount_original' => 'required|decimal|greater_than[0]',
            'currency' => 'required|in_list[ILS,USD,JOD,EUR,GBP]',
            'payment_method' => 'required|in_list[cash,card,bank_transfer,check,insurance,other]',
            'payment_status' => 'permit_empty|in_list[pending,partial,paid]',
            'amount_paid' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'discount_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'tax_percentage' => 'permit_empty|decimal|greater_than_equal_to[0]|less_than_equal_to[100]',
            'transaction_date' => 'permit_empty|valid_date',
            'paid_date' => 'permit_empty|valid_date',
            'due_date' => 'permit_empty|valid_date',
        ];
        if (!$this->validate($rules)) {
            if ($this->request->getPost('source_modal') === 'finance_expense_quick_create') {
                return redirect()->to(base_url('finance'))
                    ->withInput()
                    ->with('errors', $this->validator->getErrors())
                    ->with('error', 'Please review the highlighted fields.');
            }
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $amountOriginal = floatval($this->request->getPost('amount_original'));
        try {
            [$supplierId, $counterpartyName] = $this->resolveExpenseSupplierSelection((int) $clinicId);
        } catch (\RuntimeException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
        $currency = $this->request->getPost('currency') ?: settings()->get('currency', 'ILS');
        $baseCurrency = settings()->get('currency', 'ILS');
        $exchangeRate = floatval($this->request->getPost('exchange_rate') ?? 0);
        if ($currency === $baseCurrency) {
            $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;
        } elseif ($exchangeRate <= 0) {
            return redirect()->back()->withInput()->with('error', 'Exchange rate is required for non-default currency.');
        }

        $amount = round($amountOriginal * $exchangeRate, 2);
        $rawDiscount = $this->request->getPost('discount_amount');
        if ($rawDiscount !== null && $rawDiscount !== '') {
            if (!is_numeric($rawDiscount) || !is_finite((float) $rawDiscount) || (float) $rawDiscount < 0) {
                return redirect()->back()->withInput()->with('error', 'Discount amount must be a non-negative number.');
            }
        }
        $discountAmount = floatval($rawDiscount ?? 0);
        if ($discountAmount > $amount) {
            return redirect()->back()->withInput()->with('error', 'Discount amount cannot exceed the total amount.');
        }
        $taxPercentage = floatval($this->request->getPost('tax_percentage') ?? 0);
        $taxableBase = max(0, $amount - $discountAmount);
        $taxAmount = $taxableBase * ($taxPercentage / 100);
        $totalAmount = $amount - $discountAmount + $taxAmount;
        $existingSettledAmount = $this->financePaymentModel->getNetSettledAmount($clinicId, $id);
        $hasSettlementEntries = $this->financePaymentModel->hasSettlementEntries($clinicId, $id);
        if ($hasSettlementEntries && $existingSettledAmount - $totalAmount > 0.0001) {
            return redirect()->back()->withInput()->with('error', 'Expense total cannot be less than the amount already settled.');
        }

        $expensePaymentState = $this->buildExpensePaymentState(
            $totalAmount,
            $hasSettlementEntries ? $existingSettledAmount : null,
            $finance['paid_date'] ?? null
        );
        $transactionDate = $this->resolveFinanceTransactionDate(
            $this->normalizePostedDateOnly('transaction_date'),
            $expensePaymentState['paid_date'] ?: ($finance['paid_date'] ?? null)
        );

        $update = [
            'patient_id' => $finance['patient_id'] ?? null,
            'examination_id' => $finance['examination_id'] ?? null,
            'transaction_type' => 'expense',
            'amount' => $amount,
            'currency' => $currency,
            'amount_original' => $amountOriginal,
            'exchange_rate' => $exchangeRate,
            'payment_method' => $this->request->getPost('payment_method'),
            'liquidity_account' => $finance['liquidity_account'] ?? null,
            'payment_status' => $expensePaymentState['payment_status'],
            'description' => $this->request->getPost('description'),
            'service_type' => $finance['service_type'] ?? 'other',
            'expense_category' => $this->request->getPost('expense_category'),
            'counterparty_name' => $counterpartyName,
            'supplier_id' => $supplierId,
            'service_details' => $this->request->getPost('service_details'),
            'discount_amount' => $discountAmount,
            'tax_percentage' => $taxPercentage,
            'tax_amount' => $taxAmount,
            'amount_paid' => $expensePaymentState['amount_paid'],
            'balance_due' => $expensePaymentState['balance_due'],
            'due_date' => $expensePaymentState['due_date'],
            'paid_date' => $expensePaymentState['paid_date'],
            'transaction_date' => $transactionDate,
            'notes' => $this->request->getPost('notes'),
        ];

        try {
            $this->db->transBegin();
            $requestClaim=$this->claimSettlement('update',[$id]);
            if($requestClaim['replayed']){ $this->db->transRollback();return redirect()->to(base_url('finance/'.$id))->with('success',lang('Finance.settlementReplay')); }

            if (!$this->financeModel->update($id, $update)) {
                $this->db->transRollback();
                return redirect()->back()->withInput()->with('error', implode(', ', $this->financeModel->errors()));
            }

            if (!$hasSettlementEntries) {
                $this->financePaymentModel->where('clinic_id', $clinicId)
                    ->where('finance_id', $id)
                    ->delete();

                if (($expensePaymentState['amount_paid'] ?? 0) > 0) {
                    $paymentData = [
                        'finance_id' => $id,
                        'amount' => (float) $expensePaymentState['amount_paid'],
                        'type' => 'payment',
                        'payment_method' => $update['payment_method'],
                        'liquidity_account' => $this->resolveExpenseOutgoingLiquidityAccount((string) $update['payment_method']),
                        'payment_date' => $expensePaymentState['paid_date'] ?: date('Y-m-d'),
                        'notes' => 'Initial expense settlement',
                        'created_by' => $this->resolveActorUserId(),
                    ];
                    if ($this->supportsFinancePaymentExchangeFields()) {
                        $paymentData['currency'] = $update['currency'];
                        $paymentData['amount_original'] = round(((float) $expensePaymentState['amount_paid']) / max(0.0001, (float) $update['exchange_rate']), 2);
                        $paymentData['exchange_rate'] = $update['exchange_rate'];
                    }
                    if (!$this->financePaymentModel->insert($paymentData)) {
                        $this->db->transRollback();
                        return redirect()->back()->withInput()->with('error', 'Failed to record the initial expense payment.');
                    }
                }
            }

            $attachmentFile = $this->request->getFile('attachment');
            if ($attachmentFile && $attachmentFile->isValid() && $attachmentFile->getName() !== '') {
                $validation = $this->validateFinanceAttachment($attachmentFile);
                if ($validation !== null) {
                    $this->db->transRollback();
                    $transactionStarted = false;
                    return redirect()->back()->withInput()->with('error', $validation);
                }
                $financeRecord = $this->financeModel->find($id) ?: ['id' => $id, 'paid_date' => ($expensePaymentState['paid_date'] ?: date('Y-m-d'))];
                $archiveName = $this->generateFinanceArchiveName($financeRecord, (int) $clinicId, 'attachment', $attachmentFile);
                $this->attachmentModel->supersedePrevious($clinicId, 'finance', $id, 'attachment');
                $this->storageService->store($attachmentFile, $clinicId, 'finance', $id, 'attachment', [
                    'display_name' => $archiveName,
                ]);
            }

            $this->syncFinanceSettlementStatus($id, $clinicId);

            if (!$this->activityLogger->logFinanceActivity(
                'update',
                $id,
                "Expense transaction updated for " . ($update['counterparty_name'] ?: 'counterparty')
            )) { throw new \RuntimeException('Failed to record expense update audit.'); }

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return redirect()->back()->withInput()->with('error', 'Failed to update expense.');
            }
            $this->settlementRequests()->complete($requestClaim);
            if(!$this->db->transCommit())throw new \RuntimeException('Failed to commit expense update.');

            $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['finance', 'finance/payables', 'inventory/suppliers']);
            return $this->redirectAfterWorkflow($returnTo ?: 'finance/' . $id, ['finance', 'finance/payables', 'inventory/suppliers'])
                ->with('success', 'Expense updated successfully.');
        } catch (\App\Services\FinanceSettlementConflict $e) {
            $this->db->transRollback();
            if($this->request->isAJAX())return $this->settlementConflict($e);
            return redirect()->back()->withInput()->with('error',lang('Finance.settlementConflictHelp'));
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'Expense update failed: ' . $e->getMessage());
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function delete($id)
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                if ($this->request->isAJAX()) {
                    return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
                }
                return redirect()->to('/clinic/select');
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                if ($this->request->isAJAX()) {
                    return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Authentication required.']);
                }
                return redirect()->to('/login');
            }

            $this->financeMutationService->deleteUnused((int) $clinicId, [$id], $actorId);

            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => true, 'message' => 'Financial transaction has been deleted successfully!']);
            } else {
                $returnTo = $this->sanitizeInternalReturnTo(
                    (string) ($this->request->getPost('return_to') ?: $this->request->getGet('return_to')),
                    ['patient', 'patients', 'finance']
                );
                if ($returnTo) {
                    return redirect()->to(base_url($returnTo))->with('success', 'Financial transaction has been deleted successfully!');
                }
                return redirect()->to(base_url('finance'))->with('success', 'Financial transaction has been deleted successfully!');
            }
        } catch (\DomainException $e) {
            $message = $e->getMessage();
            if (str_contains($message, 'not found')) {
                $message = 'Financial transaction not found';
            }
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => $message]);
            }
            return redirect()->back()->with('error', $message);
        } catch (\Throwable $e) {
            log_message('error', 'Exception in delete - ID: ' . $id . ', Error: ' . $e->getMessage());
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Failed to delete transaction. Please try again.']);
            } else {
                return redirect()->back()->with('error', 'Failed to delete transaction. Please try again.');
            }
        }
    }

    public function reports()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }
        $this->requireFinanceReportsFeature((int) $clinicId);

        $startDate = $this->normalizeDateOnly($this->request->getGet('start_date')) ?? date('Y-m-01');
        $endDate = $this->normalizeDateOnly($this->request->getGet('end_date')) ?? date('Y-m-d');
        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $ledger = $this->buildFinancialLedger((int) $clinicId, $startDate, $endDate);
        $stats = $this->summarizeCashReport($ledger['rows']);
        $monthlyRevenue = $this->buildMonthlyCollectionsSeries($ledger['rows'], $startDate, $endDate);
        $arAgingDetail = $this->getHistoricalAccountsReceivableAgingDetail((int) $clinicId, $endDate, 100);
        $arAgingSummary = $this->financeModel->hasInvoiceCorrections((int) $clinicId)
            ? $this->financeModel->getAccountsReceivableAgingSummaryByClinic((int) $clinicId, $endDate)
            : $this->summarizeAccountsReceivableBuckets($arAgingDetail, $endDate);
        $apAgingDetail = $this->financeModel->getAccountsPayableAgingDetailByClinic((int) $clinicId, $endDate, 100);
        $apAgingSummary = $this->financeModel->getAccountsPayableAgingSummaryByClinic((int) $clinicId, $endDate);
        $providerPayoutStats = $this->providerPayoutModel->getStatsByClinic((int) $clinicId, null, $endDate);
        $treasuryMovement = $this->financeTreasuryService->summarizeMovement($ledger['treasury_rows']);
        $treasuryClosing = $this->financeTreasuryService->summarizeClosingBalances(
            $this->buildFinancialLedger((int) $clinicId, null, $endDate)['treasury_rows']
        );

        $treasuryMovement = \App\Services\ProviderCurrencySummary::guardBaseSummary($treasuryMovement, $ledger['treasury_rows']);
        $closingLedger = $this->buildFinancialLedger((int) $clinicId, null, $endDate);
        $treasuryClosing = \App\Services\ProviderCurrencySummary::guardBaseSummary($treasuryClosing, $closingLedger['treasury_rows']);

        $moneyIn = (float) ($ledger['summary']['inflow_total'] ?? 0);
        $moneyOut = (float) ($ledger['summary']['outflow_total'] ?? 0);
        $customersOweUs = (float) ($arAgingSummary['total_balance_due'] ?? 0);
        $expensePayables = (float) ($apAgingSummary['total_balance_due'] ?? 0);
        $providerCompatible = \App\Services\ProviderCurrencySummary::baseCompatible($providerPayoutStats, (string) settings()->get('currency', 'ILS'));
        $providerPayables = $providerCompatible ? (float) ($providerPayoutStats['total_provider_balance'] ?? 0) : null;
        $weOweOthers = $providerPayables !== null ? $expensePayables + $providerPayables : null;
        $netPosition = $weOweOthers !== null && !($ledger['summary']['provider_currency_unavailable'] ?? false) ? $moneyIn - $moneyOut + $customersOweUs - $weOweOthers : null;

        $data = [
            'title' => 'Financial Reports',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'stats' => $stats,
            'treasury_movement' => $treasuryMovement,
            'treasury_closing' => $treasuryClosing,
            'liquidity_account_labels' => $this->getLiquidityAccountOptions(),
            'monthly_revenue_labels' => $monthlyRevenue['labels'],
            'monthly_revenue_values' => $monthlyRevenue['values'],
            'ledger_rows' => $ledger['rows'],
            'ledger_summary' => $ledger['summary'],
            'ar_aging_summary' => $arAgingSummary,
            'ar_aging_detail' => $arAgingDetail,
            'ap_aging_summary' => $apAgingSummary,
            'ap_aging_detail' => $apAgingDetail,
            'owner_summary' => [
                'money_in' => round($moneyIn, 2),
                'money_out' => ($ledger['summary']['provider_currency_unavailable'] ?? false) ? null : round($moneyOut, 2),
                'customers_owe_us' => round($customersOweUs, 2),
                'we_owe_others' => $weOweOthers !== null ? round($weOweOthers, 2) : null,
                'expense_payables' => round($expensePayables, 2),
                'provider_currency_summary' => $providerPayoutStats,
                'provider_payables' => $providerPayables !== null ? round($providerPayables, 2) : null,
                'net_position' => $netPosition !== null ? round($netPosition, 2) : null,
                'as_of_date' => $endDate,
            ],
            'currency_position' => settings()->get('currency_position', 'before'),
            'currency_symbol' => settings()->getCurrencySymbol()
        ];

        return $this->view('finance/reports', $data);
    }

    public function transfers()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $transfers = $this->financeLiquidityTransferModel
            ->where('clinic_id', (int) $clinicId)
            ->orderBy('transfer_date', 'DESC')
            ->orderBy('id', 'DESC')
            ->findAll(100);

        return $this->view('finance/transfers', [
            'title' => 'Treasury Transfers',
            'transfers' => $transfers,
            'can_access_finance_reports' => $this->canAccessFinanceReports((int) $clinicId),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'validation' => \Config\Services::validation(),
        ]);
    }

    public function payables()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $asOfDate = $this->normalizeDateOnly($this->request->getGet('as_of')) ?? date('Y-m-d');
        $rows = $this->financeModel->getAccountsPayableAgingDetailByClinic((int) $clinicId, $asOfDate, 500);
        $agingSummary = $this->financeModel->getAccountsPayableAgingSummaryByClinic((int) $clinicId, $asOfDate);

        $summary = [
            'open_count' => count($rows),
            'open_balance' => 0.0,
            'document_total' => 0.0,
            'overdue_count' => 0,
            'overdue_balance' => 0.0,
        ];

        foreach ($rows as $row) {
            $balance = (float) ($row['balance_due'] ?? 0);
            $summary['open_balance'] += $balance;
            $summary['document_total'] += (float) ($row['total_amount'] ?? 0);
            if ((int) ($row['days_past_due'] ?? 0) > 0) {
                $summary['overdue_count']++;
                $summary['overdue_balance'] += $balance;
            }
        }

        return $this->view('finance/payables', [
            'title' => 'Supplier Payables',
            'as_of_date' => $asOfDate,
            'rows' => $rows,
            'summary' => $summary,
            'aging_summary' => $agingSummary,
            'can_access_finance_reports' => $this->canAccessFinanceReports((int) $clinicId),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'currency_symbol' => settings()->getCurrencySymbol(),
            'currency_position' => settings()->get('currency_position', 'before'),
        ]);
    }

    public function storeTransfer()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $rules = [
            'from_account' => 'required|in_list[safe_cash,bank,undeposited_checks]',
            'to_account' => 'required|in_list[safe_cash,bank,undeposited_checks]',
            'amount' => 'required|decimal|greater_than[0]',
            'transfer_date' => 'required|valid_date',
            'transfer_type' => 'required|in_list[cash_deposit_to_bank,bank_withdrawal_to_safe,check_deposit_to_bank,internal_transfer]',
        ];
        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $from = (string) $this->request->getPost('from_account');
        $to = (string) $this->request->getPost('to_account');
        if ($from === $to) {
            return redirect()->back()->withInput()->with('error', 'Transfer source and destination must be different.');
        }

        $payload = [
            'clinic_id' => (int) $clinicId,
            'from_account' => $from,
            'to_account' => $to,
            'amount' => round((float) ($this->request->getPost('amount') ?? 0), 2),
            'transfer_date' => (string) ($this->normalizePostedDateOnly('transfer_date') ?: date('Y-m-d')),
            'transfer_type' => (string) $this->request->getPost('transfer_type'),
            'notes' => trim((string) ($this->request->getPost('notes') ?? '')),
            'created_by' => $this->resolveActorUserId(),
        ];

        if (!$this->financeLiquidityTransferModel->insert($payload)) {
            return redirect()->back()->withInput()->with('error', implode(', ', $this->financeLiquidityTransferModel->errors()));
        }

        return redirect()->to(base_url('finance/transfers'))->with('success', 'Treasury transfer recorded successfully.');
    }

    private function buildFinancialLedger(int $clinicId, ?string $startDate, string $endDate): array
    {
        $baseCurrency = settings()->get('currency', 'ILS');
        $directReportDateExpr = "CASE WHEN f.transaction_type = 'expense' THEN COALESCE(f.paid_date, f.transaction_date, DATE(f.created_at)) ELSE " . $this->financeDocumentDateExpr('f') . " END";
        $financeAmountExpr = $this->db->fieldExists('total_amount', 'finances')
            ? 'f.total_amount'
            : '(f.amount - COALESCE(f.discount_amount, 0) + COALESCE(f.tax_amount, 0))';
        $rows = [];

        $financeRowsBuilder = $this->db->table('finances f')
            ->select("
                f.id,
                f.transaction_id,
                f.transaction_type,
                f.payment_method,
                f.liquidity_account,
                f.payment_status,
                f.description,
                f.created_at,
                f.paid_date,
                f.transaction_date,
                f.currency,
                f.exchange_rate,
                f.amount_original,
                f.amount_paid,
                f.counterparty_name,
                f.expense_category,
                f.amount,
                f.discount_amount,
                f.tax_amount,
                (
                    SELECT COUNT(*)
                    FROM finance_payments fp_exists
                    WHERE fp_exists.clinic_id = f.clinic_id
                      AND fp_exists.finance_id = f.id
                ) AS settlement_count,
                {$financeAmountExpr} AS amount_base,
                p.first_name AS patient_first_name,
                p.last_name AS patient_last_name,
                p.patient_id AS patient_number
            ")
            ->join('patients p', 'p.id = f.patient_id AND p.clinic_id = f.clinic_id', 'left')
            ->where('f.clinic_id', $clinicId)
            ->whereIn('f.transaction_type', ['payment', 'refund', 'expense']);
        if ($startDate !== null && $startDate !== '') {
            $financeRowsBuilder = $financeRowsBuilder->where($directReportDateExpr . ' >= ' . $this->db->escape($startDate), null, false);
        }
        $financeRows = $financeRowsBuilder
            ->where($directReportDateExpr . ' <= ' . $this->db->escape($endDate), null, false)
            ->orderBy($directReportDateExpr, 'DESC', false)
            ->orderBy('f.id', 'DESC')
            ->get()
            ->getResultArray();

        foreach ($financeRows as $row) {
            $amountBase = isset($row['amount_base']) ? floatval($row['amount_base']) : 0.0;
            $type = (string) ($row['transaction_type'] ?? '');
            if ($type === 'expense') {
                $category = (string) ($row['expense_category'] ?? '');
                if ($category === 'inventory_cogs') {
                    continue;
                }
                $settlementCount = (int) ($row['settlement_count'] ?? 0);
                $legacyPaidAmount = round(floatval($row['amount_paid'] ?? 0), 2);
                if ($settlementCount > 0 || $legacyPaidAmount <= 0) {
                    continue;
                }
                $amountBase = min($amountBase, $legacyPaidAmount);
            }
            $signedAmount = in_array($type, ['refund', 'expense'], true) ? -$amountBase : $amountBase;
            $patientName = trim((string) (($row['patient_first_name'] ?? '') . ' ' . ($row['patient_last_name'] ?? '')));
            $reportDate = $type === 'expense'
                ? (!empty($row['paid_date']) ? (string) $row['paid_date'] : (!empty($row['transaction_date']) ? (string) $row['transaction_date'] : substr((string) ($row['created_at'] ?? ''), 0, 10)))
                : (!empty($row['transaction_date']) ? (string) $row['transaction_date'] : (!empty($row['paid_date']) ? (string) $row['paid_date'] : substr((string) ($row['created_at'] ?? ''), 0, 10)));

            $rows[] = [
                'finance_id' => (int) ($row['id'] ?? 0),
                'provider_payout_id' => null,
                'event_source' => 'direct_transaction',
                'source_label' => 'Direct transaction',
                'event_type' => $type,
                'event_at' => $reportDate . ' 00:00:00',
                'report_date' => $reportDate,
                'created_at' => (string) ($row['created_at'] ?? ''),
                'reference' => (string) ($row['transaction_id'] ?? ('F-' . $row['id'])),
                'patient_label' => $patientName !== '' ? $patientName : null,
                'patient_number' => $row['patient_number'] ?? null,
                'counterparty' => $row['counterparty_name'] ?? null,
                'payment_method' => $row['payment_method'] ?? null,
                'liquidity_account' => $row['liquidity_account'] ?? null,
                'payment_status' => $row['payment_status'] ?? null,
                'notes' => $row['description'] ?? null,
                'category' => $row['expense_category'] ?? null,
                'currency' => $row['currency'] ?: $baseCurrency,
                'exchange_rate' => floatval($row['exchange_rate'] ?? 1),
                'amount_original' => isset($row['amount_original']) ? floatval($row['amount_original']) : null,
                'amount_base' => $amountBase,
                'signed_amount_base' => $signedAmount,
            ];
        }

        $paymentFxSelect = $this->supportsFinancePaymentExchangeFields()
            ? "
                fp.currency AS settlement_currency,
                fp.amount_original AS settlement_amount_original,
                fp.exchange_rate AS settlement_exchange_rate,
            "
            : "
                NULL AS settlement_currency,
                NULL AS settlement_amount_original,
                NULL AS settlement_exchange_rate,
            ";

        $invoicePaymentRowsBuilder = $this->db->table('finance_payments fp')
            ->select("
                fp.id,
                fp.finance_id,
                fp.type,
                fp.payment_method,
                fp.liquidity_account,
                fp.payment_date,
                fp.notes,
                fp.amount,
                f.transaction_type AS finance_transaction_type,
                f.counterparty_name,
                {$paymentFxSelect}
                f.transaction_id AS invoice_transaction_id,
                f.currency,
                p.first_name AS patient_first_name,
                p.last_name AS patient_last_name,
                p.patient_id AS patient_number
            ")
            ->join('finances f', 'f.id = fp.finance_id AND f.clinic_id = fp.clinic_id', 'inner')
            ->join('patients p', 'p.id = f.patient_id AND p.clinic_id = f.clinic_id', 'left')
            ->where('fp.clinic_id', $clinicId);
        if ($startDate !== null && $startDate !== '') {
            $invoicePaymentRowsBuilder = $invoicePaymentRowsBuilder->where('fp.payment_date >=', $startDate);
        }
        $invoicePaymentRows = $invoicePaymentRowsBuilder
            ->where('fp.payment_date <=', $endDate)
            ->whereIn('f.transaction_type', ['invoice', 'expense'])
            ->whereIn('fp.type', ['payment', 'refund', 'void', 'adjustment'])
            ->orderBy('fp.payment_date', 'DESC')
            ->orderBy('fp.id', 'DESC')
            ->get()
            ->getResultArray();

        foreach ($invoicePaymentRows as $row) {
            $amountBase = floatval($row['amount'] ?? 0);
            $type = (string) ($row['type'] ?? '');
            $financeTransactionType = (string) ($row['finance_transaction_type'] ?? 'invoice');
            $patientName = trim((string) (($row['patient_first_name'] ?? '') . ' ' . ($row['patient_last_name'] ?? '')));

            if ($financeTransactionType === 'expense') {
                if ($type === 'adjustment') {
                    $signedAmount = 0.0;
                    $normalizedType = 'adjustment';
                } elseif (in_array($type, ['refund', 'void'], true)) {
                    $signedAmount = $amountBase;
                    $normalizedType = 'vendor_refund';
                } else {
                    $signedAmount = -$amountBase;
                    $normalizedType = 'expense';
                }
                $eventSource = 'expense_settlement';
                $reference = (string) (($row['invoice_transaction_id'] ?? 'Expense') . ' / EXP-' . ($row['id'] ?? ''));
                $counterparty = $row['counterparty_name'] ?? null;
                $patientLabel = null;
                $patientNumber = null;
                $sourceLabel = in_array($type, ['refund', 'void'], true) ? 'Vendor refund' : 'Expense settlement';
            } else {
                if ($type === 'adjustment') {
                    $signedAmount = 0.0;
                    $normalizedType = 'adjustment';
                } elseif (in_array($type, ['refund', 'void'], true)) {
                    $signedAmount = -$amountBase;
                    $normalizedType = $type === 'void' ? 'void' : 'refund';
                } else {
                    $signedAmount = $amountBase;
                    $normalizedType = 'payment';
                }
                $eventSource = 'invoice_settlement';
                $reference = (string) (($row['invoice_transaction_id'] ?? 'Invoice') . ' / PMT-' . ($row['id'] ?? ''));
                $counterparty = null;
                $patientLabel = $patientName !== '' ? $patientName : null;
                $patientNumber = $row['patient_number'] ?? null;
                $sourceLabel = 'Invoice settlement';
            }

            $rows[] = [
                'finance_id' => (int) ($row['finance_id'] ?? 0),
                'provider_payout_id' => null,
                'event_source' => $eventSource,
                'source_label' => $sourceLabel,
                'event_type' => $normalizedType,
                'event_at' => ((string) ($row['payment_date'] ?? '')) . ' 00:00:00',
                'report_date' => (string) ($row['payment_date'] ?? ''),
                'created_at' => ((string) ($row['payment_date'] ?? '')) . ' 00:00:00',
                'reference' => $reference,
                'patient_label' => $patientLabel,
                'patient_number' => $patientNumber,
                'counterparty' => $counterparty,
                'payment_method' => $row['payment_method'] ?? null,
                'liquidity_account' => $row['liquidity_account'] ?? null,
                'payment_status' => null,
                'notes' => $row['notes'] ?? null,
                'category' => null,
                'currency' => $row['settlement_currency'] ?: ($row['currency'] ?: $baseCurrency),
                'exchange_rate' => floatval($row['settlement_exchange_rate'] ?? 1),
                'amount_original' => isset($row['settlement_amount_original']) ? floatval($row['settlement_amount_original']) : null,
                'amount_base' => $amountBase,
                'signed_amount_base' => $signedAmount,
            ];
        }

        $payoutPaymentRowsBuilder = $this->db->table('provider_payout_payments ppp')
            ->select("
                ppp.id,
                ppp.provider_payout_id,
                pp.finance_id,
                ppp.amount,
                ppp.payment_method,
                ppp.liquidity_account,
                ppp.paid_date,
                ppp.notes,
                pp.currency AS provider_currency,
                pp.provider_user_id,
                pp.provider_name_snapshot,
                f.transaction_id,
                p.first_name AS patient_first_name,
                p.last_name AS patient_last_name,
                p.patient_id AS patient_number,
                u.first_name AS provider_first_name,
                u.last_name AS provider_last_name
            ")
            ->join('provider_payouts pp', 'pp.id = ppp.provider_payout_id AND pp.clinic_id = ppp.clinic_id', 'inner')
            ->join('finances f', 'f.id = pp.finance_id AND f.clinic_id = pp.clinic_id', 'left')
            ->join('patients p', 'p.id = pp.patient_id AND p.clinic_id = pp.clinic_id', 'left')
            ->join('users u', 'u.id = pp.provider_user_id', 'left')
            ->where('ppp.clinic_id', $clinicId);
        if ($startDate !== null && $startDate !== '') {
            $payoutPaymentRowsBuilder = $payoutPaymentRowsBuilder->where('ppp.paid_date >=', $startDate);
        }
        $payoutPaymentRows = $payoutPaymentRowsBuilder
            ->where('ppp.paid_date <=', $endDate)
            ->orderBy('ppp.paid_date', 'DESC')
            ->orderBy('ppp.id', 'DESC')
            ->get()
            ->getResultArray();

        foreach ($payoutPaymentRows as $row) {
            $providerLabel = trim((string) (($row['provider_first_name'] ?? '') . ' ' . ($row['provider_last_name'] ?? '')));
            if ($providerLabel === '') {
                $providerLabel = (string) ($row['provider_name_snapshot'] ?? ('Provider #' . (string) ($row['provider_user_id'] ?? '0')));
            }
            $patientName = trim((string) (($row['patient_first_name'] ?? '') . ' ' . ($row['patient_last_name'] ?? '')));
            $nativeAmount = floatval($row['amount'] ?? 0);
            $nativeCurrency = \App\Services\ProviderCurrencySummary::currency($row['provider_currency'] ?? null);
            $amountBase = $nativeCurrency === \App\Services\ProviderCurrencySummary::currency($baseCurrency) ? $nativeAmount : null;

            $rows[] = [
                'finance_id' => (int) ($row['finance_id'] ?? 0),
                'provider_payout_id' => (int) ($row['provider_payout_id'] ?? 0),
                'event_source' => 'provider_payout_payment',
                'source_label' => 'Provider payout',
                'event_type' => 'provider_payout_payment',
                'event_at' => ((string) ($row['paid_date'] ?? '')) . ' 00:00:00',
                'report_date' => (string) ($row['paid_date'] ?? ''),
                'created_at' => ((string) ($row['paid_date'] ?? '')) . ' 00:00:00',
                'reference' => (string) (($row['transaction_id'] ?? 'Finance') . ' / PYP-' . ($row['id'] ?? '')),
                'patient_label' => $patientName !== '' ? $patientName : null,
                'patient_number' => $row['patient_number'] ?? null,
                'counterparty' => $providerLabel,
                'payment_method' => $row['payment_method'] ?? null,
                'liquidity_account' => $row['liquidity_account'] ?? null,
                'payment_status' => null,
                'notes' => $row['notes'] ?? 'Provider payout cash payment',
                'category' => 'provider_payout_cash',
                'currency' => $nativeCurrency,
                'exchange_rate' => $amountBase !== null ? 1.0 : null,
                'amount_original' => $nativeAmount,
                'amount_base' => $amountBase,
                'signed_amount_base' => $amountBase !== null ? -$amountBase : null,
            ];
        }

        $transferRowsBuilder = $this->db->table('finance_liquidity_transfers ft')
            ->select('ft.*')
            ->where('ft.clinic_id', $clinicId);
        if ($startDate !== null && $startDate !== '') {
            $transferRowsBuilder = $transferRowsBuilder->where('ft.transfer_date >=', $startDate);
        }
        $transferRows = $transferRowsBuilder
            ->where('ft.transfer_date <=', $endDate)
            ->orderBy('ft.transfer_date', 'DESC')
            ->orderBy('ft.id', 'DESC')
            ->get()
            ->getResultArray();

        foreach ($transferRows as $row) {
            $amountBase = floatval($row['amount'] ?? 0);
            $transferDate = (string) ($row['transfer_date'] ?? '');
            $reference = 'TRF-' . (string) ($row['id'] ?? '0');
            $routeReference = strtoupper((string) ($row['from_account'] ?? '')) . ' -> ' . strtoupper((string) ($row['to_account'] ?? ''));
            $label = ucfirst(str_replace('_', ' ', (string) ($row['transfer_type'] ?? 'internal_transfer')));

            $rows[] = [
                'finance_id' => !empty($row['related_finance_id']) ? (int) $row['related_finance_id'] : 0,
                'provider_payout_id' => null,
                'event_source' => 'liquidity_transfer',
                'source_label' => 'Liquidity transfer',
                'event_type' => 'transfer_out',
                'event_at' => $transferDate . ' 00:00:00',
                'report_date' => $transferDate,
                'created_at' => (string) ($row['created_at'] ?? ($transferDate . ' 00:00:00')),
                'reference' => $reference,
                'patient_label' => null,
                'patient_number' => null,
                'counterparty' => $routeReference,
                'payment_method' => null,
                'liquidity_account' => $row['from_account'] ?? null,
                'payment_status' => null,
                'notes' => trim($label . ' / ' . (string) ($row['notes'] ?? '')),
                'category' => 'transfer',
                'currency' => $baseCurrency,
                'exchange_rate' => 1.0,
                'amount_original' => $amountBase,
                'amount_base' => $amountBase,
                'signed_amount_base' => -$amountBase,
            ];

            $rows[] = [
                'finance_id' => !empty($row['related_finance_id']) ? (int) $row['related_finance_id'] : 0,
                'provider_payout_id' => null,
                'event_source' => 'liquidity_transfer',
                'source_label' => 'Liquidity transfer',
                'event_type' => 'transfer_in',
                'event_at' => $transferDate . ' 00:00:00',
                'report_date' => $transferDate,
                'created_at' => (string) ($row['created_at'] ?? ($transferDate . ' 00:00:00')),
                'reference' => $reference,
                'patient_label' => null,
                'patient_number' => null,
                'counterparty' => $routeReference,
                'payment_method' => null,
                'liquidity_account' => $row['to_account'] ?? null,
                'payment_status' => null,
                'notes' => trim($label . ' / ' . (string) ($row['notes'] ?? '')),
                'category' => 'transfer',
                'currency' => $baseCurrency,
                'exchange_rate' => 1.0,
                'amount_original' => $amountBase,
                'amount_base' => $amountBase,
                'signed_amount_base' => $amountBase,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return strcmp((string) ($b['event_at'] ?? ''), (string) ($a['event_at'] ?? ''));
        });

        $inflow = 0.0;
        $outflow = 0.0;
        $net = 0.0;
        $operatingCount = 0;
        $unconverted = array_filter($rows, static fn(array $r): bool => ($r['event_source'] ?? '') === 'provider_payout_payment' && $r['amount_base'] === null);
        $nativeCash = \App\Services\ProviderCurrencySummary::summarize([], array_map(static fn(array $r): array => ['currency' => $r['currency'], 'amount' => $r['amount_original']], array_values(array_filter($rows, static fn(array $r): bool => ($r['event_source'] ?? '') === 'provider_payout_payment'))));
        foreach ($rows as $row) {
            $eventType = (string) ($row['event_type'] ?? '');
            $eventSource = (string) ($row['event_source'] ?? '');
            if ($eventSource === 'liquidity_transfer' || in_array($eventType, ['transfer_in', 'transfer_out', 'adjustment'], true)) {
                continue;
            }
            $operatingCount++;
            $signed = floatval($row['signed_amount_base'] ?? 0);
            $net += $signed;
            if ($signed >= 0) {
                $inflow += $signed;
            } else {
                $outflow += abs($signed);
            }
        }

        $treasuryRows = array_values(array_filter($rows, static fn(array $row): bool => !empty($row['liquidity_account'])));

        return [
            'rows' => $rows,
            'treasury_rows' => $treasuryRows,
            'summary' => [
                'count' => $operatingCount,
                'inflow_total' => $inflow,
                'outflow_total' => $unconverted ? null : $outflow,
                'provider_currency_unavailable' => (bool) $unconverted,
                'provider_cash_currency_buckets' => $nativeCash['currency_buckets'],
                'net_total' => $unconverted ? null : $net,
            ],
        ];
    }

    private function summarizeCashReport(array $rows): array
    {
        $stats = [
            'gross_collections' => 0.0,
            'refunds_total' => 0.0,
            'expenses_paid' => 0.0,
            'supplier_refunds' => 0.0,
            'provider_paid_cash_total' => 0.0,
            'net_clinic_cash' => 0.0,
            'safe_cash_in' => 0.0,
            'safe_cash_out' => 0.0,
            'safe_cash_net' => 0.0,
            'total_transactions' => 0,
            'average_transaction' => 0.0,
            'transaction_summary' => [],
        ];

        $summary = [];
        $externalTransactionsCount = 0;
        $absoluteExternalCash = 0.0;

        foreach ($rows as $row) {
            $type = (string) ($row['event_type'] ?? '');
            $source = (string) ($row['event_source'] ?? '');
            $amountBase = floatval($row['amount_base'] ?? 0);
            $signedAmount = floatval($row['signed_amount_base'] ?? 0);
            $liquidityAccount = (string) ($row['liquidity_account'] ?? '');
            $paymentMethod = strtolower((string) ($row['payment_method'] ?? ''));

            // Exclude nonexternal rows: transfers and noncash adjustments
            if ($source === 'liquidity_transfer' || in_array($type, ['transfer_in', 'transfer_out', 'adjustment'], true)) {
                continue;
            }

            $externalTransactionsCount++;
            $absoluteExternalCash += abs($signedAmount);

            if ($type === 'payment') {
                $stats['gross_collections'] += $amountBase;
            } elseif (in_array($type, ['refund', 'void'], true)) {
                $stats['refunds_total'] += $amountBase;
            } elseif ($type === 'expense') {
                $stats['expenses_paid'] += $amountBase;
            } elseif (in_array($type, ['vendor_refund', 'supplier_refund'], true)) {
                $stats['expenses_paid'] -= $amountBase;
                $stats['supplier_refunds'] += $amountBase;
            } elseif ($source === 'provider_payout_payment') {
                $stats['provider_paid_cash_total'] += $amountBase;
            }

            // Preserve the legacy cash fallback only when no account was recorded.
            $isSafeCash = false;
            if ($liquidityAccount === 'safe_cash') {
                $isSafeCash = true;
            } elseif ($liquidityAccount === '' && $paymentMethod === 'cash') {
                $isSafeCash = true;
            }

            if ($isSafeCash) {
                if ($signedAmount > 0) {
                    $stats['safe_cash_in'] += $signedAmount;
                } elseif ($signedAmount < 0) {
                    $stats['safe_cash_out'] += abs($signedAmount);
                }
            }

            $summaryKey = $source === 'provider_payout_payment' ? 'provider_payout_payment' : $type;
            if (!isset($summary[$summaryKey])) {
                $summary[$summaryKey] = [
                    'transaction_type' => $summaryKey,
                    'count' => 0,
                    'total_amount' => 0.0,
                    'average_amount' => 0.0,
                ];
            }

            $summary[$summaryKey]['count']++;
            $summary[$summaryKey]['total_amount'] += abs($signedAmount);
        }

        foreach ($summary as &$row) {
            $row['total_amount'] = round($row['total_amount'], 2);
            $row['average_amount'] = $row['count'] > 0 ? round($row['total_amount'] / $row['count'], 2) : 0.0;
        }
        unset($row);

        usort($summary, static fn(array $a, array $b): int => strcmp((string) $a['transaction_type'], (string) $b['transaction_type']));

        $stats['total_transactions'] = $externalTransactionsCount;
        $stats['gross_collections'] = round($stats['gross_collections'], 2);
        $stats['refunds_total'] = round($stats['refunds_total'], 2);
        $stats['expenses_paid'] = round($stats['expenses_paid'], 2);
        $stats['supplier_refunds'] = round($stats['supplier_refunds'], 2);
        $stats['provider_paid_cash_total'] = round($stats['provider_paid_cash_total'], 2);
        $stats['safe_cash_in'] = round($stats['safe_cash_in'], 2);
        $stats['safe_cash_out'] = round($stats['safe_cash_out'], 2);
        $stats['safe_cash_net'] = round($stats['safe_cash_in'] - $stats['safe_cash_out'], 2);
        $stats['net_clinic_cash'] = round(
            $stats['gross_collections'] - $stats['refunds_total'] - $stats['expenses_paid'] - $stats['provider_paid_cash_total'],
            2
        );
        $stats['average_transaction'] = $stats['total_transactions'] > 0
            ? round($absoluteExternalCash / $stats['total_transactions'], 2)
            : 0.0;
        $stats['transaction_summary'] = $summary;

        $unconverted = array_filter($rows, static fn(array $r): bool => ($r['event_source'] ?? '') === 'provider_payout_payment' && $r['amount_base'] === null);
        $nativeCash = \App\Services\ProviderCurrencySummary::summarize([], array_map(static fn(array $r): array => ['currency' => $r['currency'], 'amount' => $r['amount_original']], array_values(array_filter($rows, static fn(array $r): bool => ($r['event_source'] ?? '') === 'provider_payout_payment'))));
        $stats['provider_cash_summary'] = $nativeCash;
        $stats['provider_currency_unavailable'] = (bool) $unconverted;
        if ($unconverted) { foreach (['provider_paid_cash_total', 'net_clinic_cash', 'safe_cash_out', 'safe_cash_net', 'average_transaction'] as $key) { $stats[$key] = null; } $stats['transaction_summary'] = []; }
        return $stats;
    }

    private function buildMonthlyCollectionsSeries(array $rows, string $startDate, string $endDate): array
    {
        $start = new \DateTime(date('Y-m-01', strtotime($startDate)));
        $end = new \DateTime(date('Y-m-01', strtotime($endDate)));
        $end->modify('first day of next month');
        $period = new \DatePeriod($start, new \DateInterval('P1M'), $end);

        $totals = [];
        foreach ($rows as $row) {
            if ((string) ($row['event_type'] ?? '') !== 'payment') {
                continue;
            }
            $reportDate = (string) ($row['report_date'] ?? '');
            if ($reportDate === '') {
                continue;
            }

            $monthKey = date('Y-m', strtotime($reportDate));
            $totals[$monthKey] = ($totals[$monthKey] ?? 0) + floatval($row['amount_base'] ?? 0);
        }

        $labels = [];
        $values = [];
        foreach ($period as $month) {
            $key = $month->format('Y-m');
            $labels[] = $month->format('M Y');
            $values[] = round(floatval($totals[$key] ?? 0), 2);
        }

        return [
            'labels' => $labels,
            'values' => $values,
        ];
    }

    private function getHistoricalAccountsReceivableAgingDetail(int $clinicId, string $asOfDate, int $limit = 100): array
    {
        if ($this->financeModel->hasInvoiceCorrections($clinicId)) {
            return $this->financeModel->getAccountsReceivableAgingDetailByClinic($clinicId, $asOfDate, $limit);
        }
        $limit = max(1, min($limit, 10000));
        $asOfDateTime = $asOfDate . ' 23:59:59';
        $sumField = $this->db->fieldExists('total_amount', 'finances')
            ? 'f.total_amount'
            : '(f.amount - COALESCE(f.discount_amount, 0) + COALESCE(f.tax_amount, 0))';

        $rows = $this->db->table('finances f')
            ->select("
                f.id,
                f.transaction_id,
                {$sumField} AS total_amount,
                f.due_date,
                f.transaction_date,
                f.created_at,
                p.first_name,
                p.last_name,
                p.patient_id AS patient_number,
                COALESCE((
                    SELECT SUM(
                        CASE
                            WHEN fp.type IN ('payment','adjustment') THEN fp.amount
                            WHEN fp.type IN ('refund','void') THEN -fp.amount
                            ELSE 0
                        END
                    )
                    FROM finance_payments fp
                    WHERE fp.clinic_id = f.clinic_id
                      AND fp.finance_id = f.id
                      AND fp.payment_date <= " . $this->db->escape($asOfDate) . "
                ), 0) AS paid_total
            ", false)
            ->join('patients p', 'p.id = f.patient_id AND p.clinic_id = f.clinic_id', 'left')
            ->where('f.clinic_id', $clinicId)
            ->where('f.transaction_type', 'invoice')
            ->where('f.created_at <=', $asOfDateTime)
            ->having('total_amount - paid_total >', 0, false)
            ->orderBy('f.due_date', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        foreach ($rows as &$row) {
            $totalAmount = floatval($row['total_amount'] ?? 0);
            $paidTotal = floatval($row['paid_total'] ?? 0);
            $balanceDue = max(0, $totalAmount - $paidTotal);
            $dueDate = !empty($row['due_date'])
                ? (string) $row['due_date']
                : (!empty($row['transaction_date']) ? (string) $row['transaction_date'] : substr((string) ($row['created_at'] ?? $asOfDate), 0, 10));
            $daysPastDue = (int) floor((strtotime($asOfDate) - strtotime($dueDate)) / 86400);
            $row['due_date'] = $dueDate;
            $row['balance_due'] = round($balanceDue, 2);
            $row['days_past_due'] = max(0, $daysPastDue);
            $row['aging_bucket'] = $this->mapAgingBucket($daysPastDue);
        }
        unset($row);

        return $rows;
    }

    private function summarizeAccountsReceivableBuckets(array $rows, string $asOfDate): array
    {
        $summary = [
            'current' => 0.0,
            'days_1_30' => 0.0,
            'days_31_60' => 0.0,
            'days_61_90' => 0.0,
            'days_91_plus' => 0.0,
            'total_balance_due' => 0.0,
            'invoice_count' => 0,
            'as_of_date' => $asOfDate,
        ];

        foreach ($rows as $row) {
            $balance = (float) ($row['balance_due'] ?? 0);
            $bucket = (string) ($row['aging_bucket'] ?? 'current');
            if (!array_key_exists($bucket, $summary)) {
                $bucket = 'current';
            }

            $summary[$bucket] += $balance;
            $summary['total_balance_due'] += $balance;
            $summary['invoice_count']++;
        }

        return $summary;
    }

    private function mapAgingBucket(int $daysPastDue): string
    {
        if ($daysPastDue <= 0) {
            return 'current';
        }
        if ($daysPastDue <= 30) {
            return 'days_1_30';
        }
        if ($daysPastDue <= 60) {
            return 'days_31_60';
        }
        if ($daysPastDue <= 90) {
            return 'days_61_90';
        }

        return 'days_91_plus';
    }

    public function getFinanceStats()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $startDate = $this->request->getGet('start_date');
        $endDate = $this->request->getGet('end_date');

        $startDate = $startDate ?: '2000-01-01';
        $endDate = $endDate ?: date('Y-m-d');

        $ledger = $this->buildFinancialLedger((int) $clinicId, $startDate, $endDate);
        $stats = $this->summarizeCashReport($ledger['rows']);
        $openInvoices = $this->getHistoricalAccountsReceivableAgingDetail((int) $clinicId, $endDate, 500);
        $openPayables = $this->financeModel->getAccountsPayableAgingDetailByClinic((int) $clinicId, $endDate, 500);
        $openInvoicesBalance = 0.0;
        foreach ($openInvoices as $invoice) {
            $openInvoicesBalance += floatval($invoice['balance_due'] ?? 0);
        }
        $openPayablesBalance = 0.0;
        foreach ($openPayables as $payable) {
            $openPayablesBalance += floatval($payable['balance_due'] ?? 0);
        }

        $openInvoiceCount = count($openInvoices);
        if ($this->financeModel->hasInvoiceCorrections((int) $clinicId)) {
            $arSummary = $this->financeModel->getAccountsReceivableAgingSummaryByClinic((int) $clinicId, $endDate);
            $openInvoicesBalance = (float) $arSummary['total_balance_due'];
            $openInvoiceCount = (int) $arSummary['invoice_count'];
        }

        $response = [
            'gross_collections' => $stats['gross_collections'],
            'gross_collections_formatted' => ($stats['gross_collections'] === null ? lang('Finance.providerCurrencyUnavailable') : formatCurrency($stats['gross_collections'])),
            'provider_paid_cash_total' => $stats['provider_paid_cash_total'],
            'provider_paid_cash_total_formatted' => \App\Services\ProviderCurrencySummary::format($stats['provider_cash_summary'], 'total_provider_paid_cash'),
            'provider_cash_currency_summary' => $stats['provider_cash_summary'],
            'expenses_paid' => $stats['expenses_paid'],
            'expenses_paid_formatted' => ($stats['expenses_paid'] === null ? lang('Finance.providerCurrencyUnavailable') : formatCurrency($stats['expenses_paid'])),
            'net_clinic_cash' => $stats['net_clinic_cash'],
            'net_clinic_cash_formatted' => ($stats['net_clinic_cash'] === null ? lang('Finance.providerCurrencyUnavailable') : formatCurrency($stats['net_clinic_cash'])),
            'outstanding_invoices' => $openInvoiceCount,
            'outstanding_invoices_balance' => round($openInvoicesBalance, 2),
            'outstanding_invoices_balance_formatted' => formatCurrency($openInvoicesBalance),
            'outstanding_payables' => count($openPayables),
            'outstanding_payables_balance' => round($openPayablesBalance, 2),
            'outstanding_payables_balance_formatted' => formatCurrency($openPayablesBalance),
            'total_transactions' => $stats['total_transactions'],
        ];

        return $this->response->setJSON($response);
    }

    public function getMonthlyRevenue()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $year = $this->request->getGet('year') ?? date('Y');

        $revenue = $this->financeModel->getMonthlyRevenueByClinic($clinicId, $year);

        return $this->response->setJSON($revenue);
    }

    public function providerPayouts()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $payoutStats = $this->providerPayoutModel->getStatsByClinic((int) $clinicId);
        $data = [
            'title' => 'Provider Payouts',
            'stats' => $payoutStats,
            'can_access_finance_reports' => $this->canAccessFinanceReports((int) $clinicId),
            'currency_symbol' => settings()->getCurrencySymbol(),
            'currency_position' => settings()->get('currency_position', 'before'),
        ];

        return $this->view('finance/payouts', $data);
    }

    public function getProviderPayoutsData()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $draw = intval($this->request->getPost('draw') ?? 1);
            $start = intval($this->request->getPost('start') ?? 0);
            $length = intval($this->request->getPost('length') ?? 10);
            $search = trim((string) (($this->request->getPost('search')['value'] ?? '')));
            $statusFilter = trim((string) ($this->request->getPost('status') ?? ''));

            $resultSet = $this->providerPayoutModel->getDataTableByClinic(
                (int) $clinicId,
                $start,
                $length,
                $search,
                $statusFilter
            );
            $recordsTotal = (int) ($resultSet['recordsTotal'] ?? 0);
            $recordsFiltered = (int) ($resultSet['recordsFiltered'] ?? 0);
            $rows = $resultSet['rows'] ?? [];

            $data = [];
            foreach ($rows as $row) {
                $providerName = trim((string) ($row['provider_first_name'] ?? '') . ' ' . (string) ($row['provider_last_name'] ?? ''));
                if ($providerName === '') {
                    $providerName = (string) ($row['provider_name_snapshot'] ?? 'Guest Provider');
                }
                $patientName = trim((string) ($row['patient_first_name'] ?? '') . ' ' . (string) ($row['patient_last_name'] ?? ''));

                $data[] = [
                    'id' => (int) $row['id'],
                    'finance_id' => (int) ($row['finance_id'] ?? 0),
                    'transaction_id' => $row['transaction_id'] ?? '-',
                    'transaction_type' => $row['transaction_type'] ?? null,
                    'patient_name' => $patientName,
                    'patient_gender' => $row['patient_gender'] ?? null,
                    'provider_name' => $providerName,
                    'provider_type' => $row['provider_type'],
                    'currency' => \App\Services\ProviderCurrencySummary::currency($row['currency'] ?? null),
                    'gross_amount' => floatval($row['gross_amount'] ?? 0),
                    'provider_share_amount' => floatval($row['provider_share_amount'] ?? 0),
                    'clinic_share_amount' => floatval($row['clinic_share_amount'] ?? 0),
                    'provider_paid_amount' => floatval($row['provider_paid_amount'] ?? 0),
                    'provider_balance_due' => floatval($row['provider_balance_due'] ?? 0),
                    'status' => $row['status'] ?? 'unpaid',
                    'created_at' => $row['created_at'] ?? null,
                    'created_at_formatted' => !empty($row['created_at']) ? formatDateTime($row['created_at']) : '-',
                ];
            }

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Provider payouts data error: ' . $e->getMessage());
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function addProviderPayoutPayment($id)
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Authentication required.', 'csrf_token' => csrf_hash()]);
            }

            if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)) {
                return $this->response->setJSON(['success' => false, 'message' => 'Provider payout not found.', 'csrf_token' => csrf_hash()]);
            }

            $rawAmount = $this->request->getPost('amount');
            if ($rawAmount === null || $rawAmount === '' || !is_numeric($rawAmount)) {
                return $this->response->setJSON(['success' => false, 'message' => 'Payment amount must be greater than 0.', 'csrf_token' => csrf_hash()]);
            }
            $amount = floatval($rawAmount);
            if (!is_finite($amount) || $amount <= 0 || round($amount, 2) <= 0) {
                return $this->response->setJSON(['success' => false, 'message' => 'Payment amount must be greater than 0.', 'csrf_token' => csrf_hash()]);
            }

            $method = (string) ($this->request->getPost('payment_method') ?? 'cash');
            $account = (string) ($this->request->getPost('liquidity_account') ?? '');
            $paidDate = (string) ($this->normalizePostedDateOnly('paid_date') ?: date('Y-m-d'));
            $notes = trim((string) ($this->request->getPost('notes') ?? ''));

            $result = $this->financeMutationService->recordPayout(
                (int) $clinicId,
                (int) $id,
                $actorId,
                $amount,
                $method,
                $account,
                $paidDate,
                $notes,
                $this->settlementInput()
            );

            return $this->response->setJSON([
                'success' => true,
                    'request_replayed'=>$result['request_replayed']??false,'settlement_result'=>$result['settlement_result']??null,
                'message' => 'Provider payout payment recorded successfully.',
                'csrf_token' => csrf_hash(),
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            return $this->settlementConflict($e);
        } catch (\DomainException $e) {
            return $this->response->setJSON([
                'success' => false,
                'message' => $e->getMessage(),
                'csrf_token' => csrf_hash(),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Provider payout payment error: ' . $e->getMessage());
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to record provider payout payment. Please try again.',
                'csrf_token' => csrf_hash(),
            ]);
        }
    }

    public function markProviderPayoutPaid($id)
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Authentication required.', 'csrf_token' => csrf_hash()]);
            }

            if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)) {
                return $this->response->setJSON(['success' => false, 'message' => 'Provider payout not found.', 'csrf_token' => csrf_hash()]);
            }

            $method = (string) ($this->request->getPost('payment_method') ?? 'cash');
            $account = (string) ($this->request->getPost('liquidity_account') ?? '');

            $result = $this->financeMutationService->recordPayout(
                (int) $clinicId,
                (int) $id,
                $actorId,
                null,
                $method,
                $account,
                date('Y-m-d'),
                'Marked fully paid',
                $this->settlementInput(), 'provider_mark_paid'
            );

            if ($result['already_paid']) {
                return $this->response->setJSON([
                    'success' => true,
                    'request_replayed'=>$result['request_replayed']??false,'settlement_result'=>$result['settlement_result']??null,
                    'message' => 'Provider payout is already fully paid.',
                    'csrf_token' => csrf_hash(),
                ]);
            }

            return $this->response->setJSON([
                'success' => true,
                    'request_replayed'=>$result['request_replayed']??false,'settlement_result'=>$result['settlement_result']??null,
                'message' => 'Provider payout marked as paid.',
                'csrf_token' => csrf_hash(),
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            return $this->settlementConflict($e);
        } catch (\DomainException $e) {
            return $this->response->setJSON([
                'success' => false,
                'message' => $e->getMessage(),
                'csrf_token' => csrf_hash(),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Mark provider payout paid error: ' . $e->getMessage());
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to record provider payout payment. Please try again.',
                'csrf_token' => csrf_hash(),
            ]);
        }
    }

    private function isTransactionContextSafe(): bool
    {
        return (int) $this->db->transDepth === 0 && $this->db->transStatus() !== false;
    }

    private function lockOwnedFinanceRow(int $clinicId, int $id): ?array
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('finances'));
        return $this->db->query(
            "SELECT * FROM {$table} WHERE clinic_id = ? AND id = ? FOR UPDATE",
            [(int) $clinicId, (int) $id]
        )->getRowArray();
    }

    public function markAsPaid($id)
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Authentication required.']);
            }

            if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Financial transaction not found',
                    'csrf_token' => csrf_hash(),
                ]);
            }

            $row = $this->financeModel->where('clinic_id', (int) $clinicId)->find((int) $id);
            if (!$row) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Financial transaction not found',
                    'csrf_token' => csrf_hash(),
                ]);
            }
            $isExpense = ($row['transaction_type'] ?? '') === 'expense';

            $result = $this->financeSettlementService->bulkSettle((int) $clinicId, [(int) $id], $actorId, [], $this->settlementInput(), 'mark_paid');

            if ($result['skipped_count'] > 0) {
                return $this->response->setJSON([
                    'success' => true,
                    'request_replayed'=>$result['request_replayed']??false,'settlement_result'=>$result['settlement_result']??null,
                    'message' => $isExpense ? 'Expense already fully paid.' : 'Invoice already fully paid.',
                    'csrf_token' => csrf_hash(),
                ]);
            }

            return $this->response->setJSON([
                'success' => true,
                    'request_replayed'=>$result['request_replayed']??false,'settlement_result'=>$result['settlement_result']??null,
                'message' => $isExpense ? 'Expense marked as paid.' : 'Invoice marked as paid.',
                'csrf_token' => csrf_hash(),
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            return $this->settlementConflict($e);
        } catch (\DomainException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'not found') || str_contains($msg, 'No valid transactions')) {
                $msg = 'Financial transaction not found';
            }
            return $this->response->setJSON([
                'success' => false,
                'message' => $msg,
                'csrf_token' => csrf_hash(),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Exception in markAsPaid - ID: ' . $id . ', Error: ' . $e->getMessage());
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to mark the transaction as paid. Please try again.',
                'csrf_token' => csrf_hash(),
            ]);
        }
    }

    /** The caller owns exactly one transaction and the locked finance parent. */
    private function recordLockedFinancePayment(int $clinicId, array $finance, array $settlement, int $actorId): int
    {
        if ((int) $this->db->transDepth !== 1 || $this->db->transStatus() === false || $actorId <= 0
            || (int) ($finance['clinic_id'] ?? 0) !== $clinicId) {
            throw new \DomainException('Payment requires an owned tenant transaction.');
        }
        $paymentData = [
            'clinic_id' => $clinicId,
            'finance_id' => (int) $finance['id'],
            'amount' => $settlement['amount_base'],
            'type' => 'payment',
            'payment_method' => $settlement['payment_method'],
            'liquidity_account' => $this->resolveSettlementLiquidityAccount($finance, 'payment'),
            'payment_date' => $settlement['payment_date'],
            'notes' => $settlement['notes'],
            'created_by' => $actorId,
        ];
        if ($this->supportsFinancePaymentExchangeFields()) {
            $paymentData['currency'] = $settlement['currency'];
            $paymentData['amount_original'] = $settlement['amount_original'];
            $paymentData['exchange_rate'] = $settlement['exchange_rate'];
        }
        if (!$this->financePaymentModel->insert($paymentData)) {
            throw new \RuntimeException('Failed to add payment.');
        }
        $paymentId = (int) $this->financePaymentModel->getInsertID();
        if ($paymentId <= 0) { throw new \RuntimeException('Unable to identify recorded payment.'); }
        if (!$this->syncFinanceSettlementStatus((int) $finance['id'], $clinicId, $finance)) {
            throw new \RuntimeException('Failed to update invoice settlement status.');
        }
        if (!$this->activityLogger->logFinanceActivity('payment', (int) $finance['id'],
            'Payment of ' . number_format((float) $settlement['amount_base'], 2) . ' added for ' . ($finance['transaction_id'] ?? $finance['id']))) {
            throw new \RuntimeException('Failed to record settlement audit.');
        }
        return $paymentId;
    }

    public function addInvoicePayment($id)
    {
        $transactionStarted = false;
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Authentication required.']);
            }

            if (!$this->isTransactionContextSafe()) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Unable to record the payment. Please try again.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start settlement transaction.');
            }
            $transactionStarted = true;

            $finance = $this->lockOwnedFinanceRow((int) $clinicId, (int) $id);
            if (!$finance || !in_array(($finance['transaction_type'] ?? ''), ['invoice', 'expense'], true)) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Transaction not found',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $requestClaim=$this->claimSettlement('payment',[(int)$id]);
            if($requestClaim['replayed']){ $transactionStarted=false;return $this->replaySettlement($requestClaim); }

            $state = $this->financeSettlementService->getLockedSettlementState((int) $clinicId, $finance);
            $remaining = $state['remaining_base'];

            if ($remaining <= 0.0) {
                $requestResult=$this->settlementRequests()->complete($requestClaim,['already_paid'=>true]);
                if(!$this->db->transStatus()||!$this->db->transCommit())throw new \RuntimeException('Unable to commit settlement outcome.');
                $transactionStarted=false;
                return $this->response->setJSON([
                    'success' => true,
                    'request_replayed'=>false,'settlement_result'=>$requestResult,
                    'message' => (($finance['transaction_type'] ?? '') === 'expense') ? 'Expense already fully paid.' : 'Invoice already fully paid.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $settlement = $this->normalizeFinanceSettlementInput($finance, $remaining);

            $this->recordLockedFinancePayment((int) $clinicId, $finance, $settlement, $actorId);

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Transaction failure during payment recording.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $requestResult=$this->settlementRequests()->complete($requestClaim);
            if (!$this->db->transCommit()) {
                throw new \RuntimeException('Failed to commit settlement transaction.');
            }
            $transactionStarted = false;

            return $this->response->setJSON([
                'success' => true,
                'request_replayed'=>false,'settlement_result'=>$requestResult,
                'message' => (($finance['transaction_type'] ?? '') === 'expense') ? 'Expense payment recorded successfully.' : 'Payment added successfully.',
                'csrf_token' => csrf_hash()
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            if($transactionStarted)$this->db->transRollback();
            return $this->settlementConflict($e);
        } catch (\DomainException $e) {
            if ($transactionStarted) {
                $this->db->transRollback();
            }
            return $this->response->setJSON([
                'success' => false,
                'message' => $e->getMessage(),
                'csrf_token' => csrf_hash()
            ]);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                $this->db->transRollback();
            }
            log_message('error', 'Invoice payment error: ' . $e->getMessage());
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to record the payment. Please try again.',
                'csrf_token' => csrf_hash()
            ]);
        }
    }

    public function refundInvoicePayment($id)
    {
        $transactionStarted = false;
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            if ((int) $this->db->transDepth !== 0 || $this->db->transStatus() === false) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Unable to record the refund. Please try again.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start settlement transaction.');
            }
            $transactionStarted = true;

            $table = $this->db->escapeIdentifiers($this->db->prefixTable('finances'));
            $finance = $this->db->query(
                "SELECT * FROM {$table} WHERE clinic_id = ? AND id = ? FOR UPDATE",
                [(int) $clinicId, (int) $id]
            )->getRowArray();

            if (!$finance || ($finance['transaction_type'] ?? '') !== 'invoice') {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Invoice not found',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $requestClaim=$this->claimSettlement('refund',[(int)$id]);
            if($requestClaim['replayed']){ $transactionStarted=false;return $this->replaySettlement($requestClaim); }

            $globalCashRemaining = $this->refundableInvoiceCash((int) $clinicId, $finance);
            if ($globalCashRemaining <= 0) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'No refundable cash balance remaining on this invoice.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $settlement = $this->normalizeInvoiceSettlementInput($finance, $globalCashRemaining);
            $amount = floatval($settlement['amount_base']);
            if ($amount <= 0 || $amount > $globalCashRemaining) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Refund amount exceeds remaining collected cash balance.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $relatedPaymentId = (int) ($this->request->getPost('related_payment_id') ?? 0);
            $payment = null;
            if ($relatedPaymentId !== 0) {
                $payment = $this->financePaymentModel
                    ->where('clinic_id', (int) $clinicId)
                    ->where('finance_id', (int) $finance['id'])
                    ->find($relatedPaymentId);

                if (!$payment || ($payment['type'] ?? 'payment') !== 'payment') {
                    $this->db->transRollback();
                    return $this->response->setJSON([
                        'success' => false,
                        'message' => 'Related payment not found.',
                        'csrf_token' => csrf_hash()
                    ]);
                }

                $refunded = $this->financePaymentModel->getRelatedAdjustmentsTotal((int) $clinicId, $relatedPaymentId);
                $receiptRemaining = max(0.0, floatval($payment['amount']) - $refunded);
                if ($amount > $receiptRemaining) {
                    $this->db->transRollback();
                    return $this->response->setJSON([
                        'success' => false,
                        'message' => 'Refund exceeds remaining amount for the selected payment.',
                        'csrf_token' => csrf_hash()
                    ]);
                }
            }

            $refundData = [
                'finance_id' => $finance['id'],
                'amount' => $amount,
                'type' => 'refund',
                'payment_method' => $settlement['payment_method'],
                'liquidity_account' => $this->resolveSettlementLiquidityAccount($finance, 'refund', $payment),
                'payment_date' => $settlement['payment_date'],
                'notes' => $settlement['notes'],
                'related_payment_id' => $relatedPaymentId ?: null,
                'created_by' => $this->resolveActorUserId()
            ];
            if ($this->supportsFinancePaymentExchangeFields()) {
                $refundData['currency'] = $settlement['currency'];
                $refundData['amount_original'] = $settlement['amount_original'];
                $refundData['exchange_rate'] = $settlement['exchange_rate'];
            }

            if (!$this->financePaymentModel->insert($refundData)) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Failed to record refund.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->syncFinanceSettlementStatus((int) $finance['id'], (int) $clinicId)) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Failed to update invoice settlement status.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->activityLogger->logFinanceActivity(
                'refund',
                (int) $finance['id'],
                "Refund of " . number_format($amount, 2) . " recorded for invoice {$finance['transaction_id']}"
            )) {
                throw new \RuntimeException('Failed to record settlement audit.');
            }

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Transaction failure during refund recording.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $requestResult=$this->settlementRequests()->complete($requestClaim);
            if (!$this->db->transCommit()) {
                throw new \RuntimeException('Failed to commit settlement transaction.');
            }
            $transactionStarted = false;

            return $this->response->setJSON([
                'success' => true,
                'request_replayed'=>false,'settlement_result'=>$requestResult,
                'message' => 'Refund recorded successfully.',
                'csrf_token' => csrf_hash()
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            if($transactionStarted)$this->db->transRollback();
            return $this->settlementConflict($e);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                $this->db->transRollback();
            }
            log_message('error', 'Invoice refund error: ' . $e->getMessage());
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to record the refund. Please try again.',
                'csrf_token' => csrf_hash()
            ]);
        }
    }

    public function voidInvoicePayment($id, $paymentId)
    {
        $transactionStarted = false;
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            if ((int) $this->db->transDepth !== 0 || $this->db->transStatus() === false) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Unable to void the payment. Please try again.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start settlement transaction.');
            }
            $transactionStarted = true;

            $table = $this->db->escapeIdentifiers($this->db->prefixTable('finances'));
            $finance = $this->db->query(
                "SELECT * FROM {$table} WHERE clinic_id = ? AND id = ? FOR UPDATE",
                [(int) $clinicId, (int) $id]
            )->getRowArray();

            if (!$finance || ($finance['transaction_type'] ?? '') !== 'invoice') {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Invoice not found',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $requestClaim=$this->claimSettlement('void',[(int)$id], ['void_payment_id'=>(int)$paymentId]);
            if($requestClaim['replayed']){ $transactionStarted=false;return $this->replaySettlement($requestClaim); }

            $payment = $this->financePaymentModel
                ->where('clinic_id', (int) $clinicId)
                ->where('finance_id', (int) $finance['id'])
                ->find($paymentId);

            if (!$payment || ($payment['type'] ?? 'payment') !== 'payment') {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Payment not found.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $refunded = $this->financePaymentModel->getRelatedAdjustmentsTotal((int) $clinicId, (int) $paymentId);
            $receiptRemaining = max(0.0, floatval($payment['amount']) - $refunded);
            if ($receiptRemaining <= 0) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Payment already refunded or voided.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            // Cap void by BOTH selected receipt un-reversed remainder AND invoice net actual cash remaining
            $globalCashRemaining = $this->refundableInvoiceCash((int) $clinicId, $finance);
            $voidAmount = min($receiptRemaining, $globalCashRemaining);
            if ($voidAmount <= 0) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'No remaining collected cash on invoice to void.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $voidData = [
                'finance_id' => $finance['id'],
                'amount' => round($voidAmount, 2),
                'type' => 'void',
                'payment_method' => $payment['payment_method'] ?? ($finance['payment_method'] ?? 'cash'),
                'liquidity_account' => $this->resolveSettlementLiquidityAccount($finance, 'void', $payment),
                'payment_date' => date('Y-m-d'),
                'notes' => $this->request->getPost('notes') ?? 'Payment voided',
                'related_payment_id' => (int) $paymentId,
                'created_by' => $this->resolveActorUserId()
            ];
            if ($this->supportsFinancePaymentExchangeFields()) {
                $voidRate = floatval($payment['exchange_rate'] ?? 1);
                $voidRate = $voidRate > 0 ? $voidRate : 1;
                $voidData['currency'] = $payment['currency'] ?? settings()->get('currency', 'ILS');
                $voidData['exchange_rate'] = $voidRate;
                $voidData['amount_original'] = round($voidAmount / $voidRate, 2);
            }

            if (!$this->financePaymentModel->insert($voidData)) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Failed to void payment.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->syncFinanceSettlementStatus((int) $finance['id'], (int) $clinicId)) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Failed to update invoice settlement status.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->activityLogger->logFinanceActivity(
                'void',
                (int) $finance['id'],
                "Payment {$paymentId} voided for amount " . number_format($voidAmount, 2) . " on invoice {$finance['transaction_id']}"
            )) {
                throw new \RuntimeException('Failed to record settlement audit.');
            }

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Transaction failure during payment void.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $requestResult=$this->settlementRequests()->complete($requestClaim);
            if (!$this->db->transCommit()) {
                throw new \RuntimeException('Failed to commit settlement transaction.');
            }
            $transactionStarted = false;

            return $this->response->setJSON([
                'success' => true,
                'request_replayed'=>false,'settlement_result'=>$requestResult,
                'message' => 'Payment voided successfully.',
                'csrf_token' => csrf_hash()
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            if($transactionStarted)$this->db->transRollback();
            return $this->settlementConflict($e);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                $this->db->transRollback();
            }
            log_message('error', 'Invoice void error: ' . $e->getMessage());
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to void the payment. Please try again.',
                'csrf_token' => csrf_hash()
            ]);
        }
    }

    public function closeInvoiceBalance($id)
    {
        $transactionStarted = false;
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            if (!$this->isTransactionContextSafe()) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Unable to close invoice balance. Please try again.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start settlement transaction.');
            }
            $transactionStarted = true;

            $finance = $this->lockOwnedFinanceRow((int) $clinicId, (int) $id);
            if (!$finance || ($finance['transaction_type'] ?? '') !== 'invoice') {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Invoice not found',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $requestClaim=$this->claimSettlement('close_balance',[(int)$id]);
            if($requestClaim['replayed']){ $transactionStarted=false;return $this->replaySettlement($requestClaim); }

            $state = $this->financeSettlementService->getLockedSettlementState((int) $clinicId, $finance);
            $remaining = (float) $state['remaining_base'];

            if ($remaining <= 0) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => true,
                    'message' => 'Invoice is already closed.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $reason = trim((string) $this->request->getPost('reason'));
            $notes = 'Balance closed via write-off/credit';
            if ($reason !== '') {
                $notes .= ': ' . $reason;
            }

            $adjustmentData = [
                'finance_id' => $finance['id'],
                'amount' => $remaining,
                'type' => 'adjustment',
                'payment_method' => $finance['payment_method'] ?? 'other',
                'liquidity_account' => null,
                'payment_date' => date('Y-m-d'),
                'notes' => $notes,
                'created_by' => $this->resolveActorUserId(),
            ];
            if ($this->supportsFinancePaymentExchangeFields()) {
                $adjustmentData['currency'] = settings()->get('currency', 'ILS');
                $adjustmentData['amount_original'] = $remaining;
                $adjustmentData['exchange_rate'] = 1;
            }

            if (!$this->financePaymentModel->insert($adjustmentData)) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Failed to close invoice balance.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->syncInvoicePaymentStatus((int) $finance['id'], (int) $clinicId)) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Failed to update invoice settlement status.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            if (!$this->activityLogger->logFinanceActivity(
                'write_off',
                (int) $finance['id'],
                "Invoice balance of " . number_format($remaining, 2) . " closed via write-off/credit for " . ($finance['transaction_id'] ?? $finance['id'])
            )) {
                throw new \RuntimeException('Failed to record settlement audit.');
            }

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'Transaction failure during balance close.',
                    'csrf_token' => csrf_hash()
                ]);
            }

            $requestResult=$this->settlementRequests()->complete($requestClaim);
            if (!$this->db->transCommit()) {
                throw new \RuntimeException('Failed to commit settlement transaction.');
            }
            $transactionStarted = false;

            return $this->response->setJSON([
                'success' => true,
                'request_replayed'=>false,'settlement_result'=>$requestResult,
                'message' => 'Invoice balance closed successfully.',
                'csrf_token' => csrf_hash()
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            if($transactionStarted)$this->db->transRollback();
            return $this->settlementConflict($e);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                $this->db->transRollback();
            }
            log_message('error', 'Invoice close-balance error: ' . $e->getMessage());
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to close invoice balance. Please try again.',
                'csrf_token' => csrf_hash()
            ]);
        }
    }

    /** Mutators retain locked=true; the detail presenter explicitly requests a nonlocking read. */
    private function refundableInvoiceCash(int $clinicId, array $finance, bool $locked = true): float
    {
        $service = new \App\Services\InvoiceCorrectionService($this->db);
        if ($service->supportsSchema()) {
            return (float) $service->position($clinicId, (int) $finance['id'], $locked)['refundable_base'];
        }
        return $this->financePaymentModel->getNetCashPaidTotal($clinicId, (int) $finance['id']);
    }

    private function syncFinanceSettlementStatus(int $financeId, int $clinicId, ?array $lockedFinance = null): bool
    {
        $finance = $lockedFinance ?? $this->lockOwnedFinanceRow($clinicId, $financeId);
        if (!$finance || !in_array(($finance['transaction_type'] ?? ''), ['invoice', 'expense'], true)) {
            return false;
        }

        $totalAmount = round((float) ($finance['total_amount'] ?? ($finance['amount'] - $finance['discount_amount'] + $finance['tax_amount'])), 2);
        $lockedPayments = $this->financeSettlementService->lockSettlementPayments($clinicId, $financeId);
        $settledTotal = 0.0;
        foreach ($lockedPayments as $p) {
            $amt = (float) ($p['amount'] ?? 0);
            $type = (string) ($p['type'] ?? 'payment');
            if ($type === 'payment' || $type === 'adjustment') {
                $settledTotal += $amt;
            } elseif ($type === 'refund' || $type === 'void') {
                $settledTotal -= $amt;
            }
        }
        $settledTotal = round($settledTotal, 2);
        $balanceDue = round(max(0.0, $totalAmount - $settledTotal), 2);
        if (($finance['transaction_type'] ?? '') === 'invoice') {
            $corrections = new \App\Services\InvoiceCorrectionService($this->db);
            if ($corrections->supportsSchema()) {
                $position = $corrections->position($clinicId, $financeId, true);
                $balanceDue = (float) $position['remaining_base'];
            }
        }

        $status = 'pending';
        if ($balanceDue <= 0.0) {
            $status = 'paid';
        } elseif (!empty($finance['due_date']) && strtotime($finance['due_date']) < strtotime(date('Y-m-d'))) {
            $status = 'overdue';
        } elseif ($settledTotal > 0.0 && $balanceDue > 0.0) {
            $status = 'partial';
        }

        // Cash reversals preserve cancellation; they do not revive the invoice.
        if (($finance['payment_status'] ?? '') === 'cancelled') { $status = 'cancelled'; }

        $updateData = [
            'amount_paid' => $settledTotal,
            'balance_due' => $balanceDue,
            'payment_status' => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($status === 'paid' && $settledTotal > 0.0 && empty($finance['paid_date'])) {
            $updateData['paid_date'] = date('Y-m-d');
        }

        return (bool) $this->db->table('finances')
            ->where('clinic_id', $clinicId)
            ->where('id', $financeId)
            ->update($updateData);
    }

    private function syncInvoicePaymentStatus($invoiceId, $clinicId): bool
    {
        return $this->syncFinanceSettlementStatus((int) $invoiceId, (int) $clinicId);
    }

    public function generateInvoice($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $finance = $this->financeModel->findByClinic($clinicId, $id);

        if (!$finance) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Financial transaction not found');
        }

        $patient = $this->patientModel->where('clinic_id', $clinicId)->find($finance['patient_id']);
        $examination = $finance['examination_id'] ? $this->examinationModel->where('clinic_id', $clinicId)->find($finance['examination_id']) : null;
        $payments = [];
        $paidTotal = 0;
        if ($finance['transaction_type'] === 'invoice') {
            $payments = $this->financePaymentModel
                ->select('finance_payments.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
                ->join('users', 'users.id = finance_payments.created_by', 'left')
                ->where('finance_payments.clinic_id', $clinicId)
                ->where('finance_payments.finance_id', $finance['id'])
                ->orderBy('payment_date', 'DESC')
                ->orderBy('finance_payments.id', 'DESC')
                ->findAll();
            $paidTotal = $this->financePaymentModel->getPaidTotalByInvoice($clinicId, $finance['id']);
        }

        $data = [
            'title' => 'Invoice - ' . $finance['transaction_id'],
            'finance' => $finance,
            'patient' => $patient,
            'examination' => $examination,
            'payments' => $payments,
            'paid_total' => $paidTotal,
            'clinic' => settings()->getClinicInfo(),
            'base_currency' => settings()->get('currency', 'ILS'),
            'check_attachment' => $this->attachmentModel
                ->where('clinic_id', $clinicId)
                ->where('entity_type', 'finance')
                ->where('entity_id', $finance['id'])
                ->where('purpose', 'check_scan')
                ->first()
        ];

        $html = view('finance/invoice', $data);
        
        // Persist artifact (best-effort; do not block invoice view on plan limits)
        $fileName = 'invoice_' . $finance['transaction_id'] . '.html';
        try {
            $this->storageService->storeExport(
                $html, 
                $fileName, 
                'text/html', 
                $clinicId, 
                'finance', 
                $id, 
                'invoice_print'
            );
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            log_message('warning', 'Finance invoice export blocked: ' . $e->getMessage());
        } catch (\Exception $e) {
            log_message('error', 'Finance invoice export failed: ' . $e->getMessage());
        }

        // Stream the response (standard print behavior)
        return $this->response
            ->setHeader('Content-Type', 'text/html')
            ->setHeader('Content-Disposition', 'inline; filename="' . $fileName . '"')
            ->setBody($html);
    }

    public function testFinancesData()
    {
        try {
            // S4-02c: Fail closed if clinic context is missing
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'TENANT_CONTEXT_REQUIRED'
                ]);
            }

            // Test database connection
            $financeCount = $this->financeModel->countFinancesByClinic($clinicId);

            // Get a sample finance record
            $sampleFinance = $this->financeModel->getFinancesByClinic($clinicId, 1);

            return $this->response->setJSON([
                'success' => true,
                'finance_count' => $financeCount,
                'sample_finance' => $sampleFinance,
                'message' => 'Database connection successful'
            ]);
        } catch (\Exception $e) {
            return $this->response->setJSON([
                'success' => false,
                'error' => $e->getMessage(),
                'message' => 'Database connection failed'
            ]);
        }
    }

    public function getFinancesData()
    {
        try {
            $request = $this->request;

            // S4-02c: Fail closed if clinic context is missing
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            // DataTables parameters with defaults
            $draw = intval($request->getPost('draw') ?? 1);
            $start = intval($request->getPost('start') ?? 0);
            $length = intval($request->getPost('length') ?? 10);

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
                'finances.id',
                'patients.first_name',
                'finances.transaction_type',
                'finances.total_amount',
                'finances.payment_status',
                'finances.created_at'
            ];

            $orderColumnName = $columns[$orderColumn] ?? 'finances.id';
            $orderDir = in_array(strtolower($orderDir), ['asc', 'desc']) ? strtolower($orderDir) : 'desc';

            // Get total records count (scoped)
            $totalRecords = $this->financeModel->countFinancesByClinic($clinicId);

            // If no finances exist, return empty result
            if ($totalRecords == 0) {
                return $this->response->setJSON([
                    'draw' => $draw,
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => []
                ]);
            }

            // Get filtered count
            $filteredRecords = $this->financeModel->countFinancesByClinic($clinicId, $searchValue);

            // Get data
            $finances = $this->financeModel->getFinancesByClinic($clinicId, $length, $start, $searchValue, $orderColumnName, $orderDir);

            // Format data
            $data = [];
            foreach ($finances as $finance) {
                $amount = floatval($finance['total_amount'] ?? ($finance['amount'] - ($finance['discount_amount'] ?? 0) + ($finance['tax_amount'] ?? 0)));
                $type = (string) ($finance['transaction_type'] ?? '');
                $isOutflow = in_array($type, ['refund', 'expense'], true);
                $signedAmount = $isOutflow ? -$amount : $amount;
                $originalCurrency = (string) ($finance['currency'] ?? settings()->get('currency', 'ILS'));
                $baseCurrency = (string) settings()->get('currency', 'ILS');
                $amountOriginal = floatval($finance['amount_original'] ?? $finance['amount'] ?? $amount);
                $exchangeRate = floatval($finance['exchange_rate'] ?? 1);
                $hasOriginalCurrencyDelta = strtoupper($originalCurrency) !== strtoupper($baseCurrency) || abs($exchangeRate - 1.0) > 0.000001;
                $displayName = trim(($finance['first_name'] ?? '') . ' ' . ($finance['last_name'] ?? ''));
                if ($displayName === '') {
                    $displayName = (string) ($finance['counterparty_name'] ?? 'General');
                }
                $data[] = [
                    'id' => intval($finance['id'] ?? 0),
                    'transaction_id' => $finance['transaction_id'] ?? ('TXN-' . str_pad($finance['id'], 6, '0', STR_PAD_LEFT)),
                    'patient_name' => $displayName,
                    'phone' => $finance['phone'] ?? '',
                    'transaction_type' => $finance['transaction_type'] ?? '',
                    'amount' => $signedAmount,
                    'amount_formatted' => ($signedAmount < 0 ? '-' : '') . formatCurrency(abs($signedAmount)),
                    'amount_original' => $amountOriginal,
                    'amount_original_currency' => $originalCurrency,
                    'amount_original_formatted' => number_format($amountOriginal, 2) . ' ' . $originalCurrency,
                    'exchange_rate' => $exchangeRate,
                    'has_original_currency_delta' => $hasOriginalCurrencyDelta,
                    'payment_status' => $finance['payment_status'] ?? '',
                    'description' => $finance['description'] ?? '',
                    'created_at' => $finance['created_at'] ?? '',
                    'created_at_formatted' => formatDateTime($finance['created_at'] ?? ''),
                    'patient_id' => intval($finance['patient_id'] ?? 0),
                    'patient_number' => $finance['patient_number'] ?? '',
                    'gender' => $finance['gender'] ?? 'other',
                    'counterparty_name' => $finance['counterparty_name'] ?? '',
                    'expense_category' => $finance['expense_category'] ?? '',
                    'subject_type' => ($type === 'expense') ? 'counterparty' : 'patient',
                ];
            }

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'data' => $data
            ]);

        } catch (\Exception $e) {
            log_message('error', 'Finance DataTables error: ' . $e->getMessage());
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'An error occurred while loading data: ' . $e->getMessage()
            ]);
        }
    }

    public function export()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return redirect()->to('/clinic/select');
            }
            $this->requireFinanceReportsFeature((int) $clinicId);

            $format = $this->request->getGet('format') ?? 'csv';
            $startDate = $this->request->getGet('start_date');
            $endDate = $this->request->getGet('end_date');
            $status = $this->request->getGet('status');
            $ids = $this->request->getGet('ids');
            $includeAllEvents = filter_var($this->request->getGet('include_all_events'), FILTER_VALIDATE_BOOLEAN);

            if ($includeAllEvents && $startDate && $endDate) {
                $ledger = $this->buildFinancialLedger((int) $clinicId, (string) $startDate, (string) $endDate);
                $content = $this->generateLedgerCSVContent($ledger['rows'], (string) $startDate, (string) $endDate);
                $mimeType = 'text/csv';
                $fileName = 'financial_cash_report_' . $startDate . '_to_' . $endDate . '_' . date('H-i-s') . '.csv';

                $attachment = $this->storageService->storeExport(
                    $content,
                    $fileName,
                    $mimeType,
                    $clinicId,
                    'finance',
                    0,
                    'finance_ledger_export'
                );

                return redirect()->to(base_url('file/download/' . $attachment['id']));
            }

            // Build query
            $query = $this->financeModel->forClinic($clinicId)
                ->select('finances.*, patients.first_name, patients.last_name')
                ->join('patients', 'patients.id = finances.patient_id AND patients.clinic_id = finances.clinic_id', 'left');

            if ($startDate && $endDate) {
                $query->where('finances.transaction_date >=', $startDate)
                    ->where('finances.transaction_date <=', $endDate);
            }

            if ($status) {
                $query->where('finances.payment_status', $status);
            }

            if ($ids) {
                $idArray = explode(',', $ids);
                $query->whereIn('finances.id', $idArray);
            }

            $data = $query->findAll();

            $content = '';
            $mimeType = 'text/csv';
              $fileName = 'finance_document_export_' . date('Y-m-d_H-i-s') . '.csv';

              if ($format === 'csv') {
                  $content = $this->generateCSVContent($data, (string) ($startDate ?? ''), (string) ($endDate ?? ''));
              } else {
                  $content = $this->generateCSVContent($data, (string) ($startDate ?? ''), (string) ($endDate ?? '')); // Fallback
              }

            // Persist artifact
            $attachment = $this->storageService->storeExport(
                $content, 
                $fileName, 
                $mimeType, 
                $clinicId, 
                'finance', 
                0, // Global export
                'finance_export'
            );

            return redirect()->to(base_url('file/download/' . $attachment['id']));

        } catch (\Exception $e) {
            log_message('error', 'Export error: ' . $e->getMessage());
            return redirect()->to(base_url('finance'))->with('error', 'Export failed: ' . $e->getMessage());
        }
    }

    private function generateCSVContent($data, string $startDate = '', string $endDate = '')
    {
        $output = fopen('php://temp', 'r+');
        $baseCurrency = settings()->get('currency', 'ILS');

        fputcsv($output, ['Export Type', 'Finance document export']);
        fputcsv($output, ['Report Basis', 'Document basis']);
        fputcsv($output, ['Business Date Rule', 'Transactions are grouped by transaction date. Paid and due dates are included as separate columns when available.']);
        if ($startDate !== '' || $endDate !== '') {
            fputcsv($output, ['Date Range', trim($startDate . ' to ' . $endDate)]);
        }
        fputcsv($output, []);

        // CSV headers
        fputcsv($output, [
            'ID',
            'Transaction ID',
            'Patient Name',
            'Counterparty',
            'Transaction Type',
            'Expense Category',
            'Original Amount',
            'Original Currency',
            'Exchange Rate',
            'Amount (' . $baseCurrency . ')',
            'Payment Method',
            'Liquidity Account',
            'Payment Status',
            'Transaction Date',
            'Due Date',
            'Paid Date',
            'Service Type',
            'Description',
            'Recorded At'
          ]);

        // CSV data
        foreach ($data as $row) {
            $amount = floatval($row['total_amount'] ?? ($row['amount'] - ($row['discount_amount'] ?? 0) + ($row['tax_amount'] ?? 0)));
            fputcsv($output, [
                $row['id'],
                $row['transaction_id'] ?? $row['id'],
                ($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''),
                $row['counterparty_name'] ?? '',
                $row['transaction_type'],
                $row['expense_category'] ?? '',
                $row['amount_original'] ?? $row['amount'],
                $row['currency'] ?? $baseCurrency,
                $row['exchange_rate'] ?? 1,
                $amount,
                $row['payment_method'],
                $row['liquidity_account'] ?? '',
                $row['payment_status'],
                $row['transaction_date'] ?? '',
                $row['due_date'] ?? '',
                $row['paid_date'] ?? '',
                $row['service_type'],
                $row['description'],
                $row['created_at']
            ]);
        }

        rewind($output);
        $content = stream_get_contents($output);
        fclose($output);

        return "\xEF\xBB\xBF" . $content;
    }

    private function generateLedgerCSVContent(array $rows, string $startDate = '', string $endDate = ''): string
    {
        $output = fopen('php://temp', 'r+');

        fputcsv($output, ['Export Type', 'Finance cash report']);
        fputcsv($output, ['Report Basis', 'Cash basis']);
        fputcsv($output, ['Business Date Rule', 'Payments, refunds, expenses, invoice settlements, and provider payouts are grouped by settlement date.']);
        if ($startDate !== '' || $endDate !== '') {
            fputcsv($output, ['Date Range', trim($startDate . ' to ' . $endDate)]);
        }
        fputcsv($output, []);

        fputcsv($output, [
            'Report Date',
            'Recorded At',
            'Source',
            'Type',
            'Reference',
            'Patient Name',
            'Patient Number',
            'Counterparty',
            'Payment Method',
            'Liquidity Account',
            'Payment Status',
            'Category',
            'Notes',
            'Currency',
            'Exchange Rate',
            'Original Amount',
            'Base Amount',
            'Signed Base Amount',
        ]);

        foreach ($rows as $row) {
            fputcsv($output, [
                $row['report_date'] ?? '',
                $row['created_at'] ?? '',
                $row['event_source'] ?? '',
                $row['event_type'] ?? '',
                $row['reference'] ?? '',
                $row['patient_label'] ?? '',
                $row['patient_number'] ?? '',
                $row['counterparty'] ?? '',
                $row['payment_method'] ?? '',
                $row['liquidity_account'] ?? '',
                $row['payment_status'] ?? '',
                $row['category'] ?? '',
                $row['notes'] ?? '',
                $row['currency'] ?? '',
                $row['exchange_rate'] ?? '',
                $row['amount_original'] ?? '',
                $row['amount_base'] ?? '',
                $row['signed_amount_base'] ?? '',
            ]);
        }

        rewind($output);
        $content = stream_get_contents($output);
        fclose($output);

        return "\xEF\xBB\xBF" . $content;
    }

    private function exportToCSV($data)
    {
        // Deprecated - using generateCSVContent + persistence
    }

    private function exportToExcel($data)
    {
        // Deprecated - using generateCSVContent + persistence
    }

    private function validateCheckScan($file): ?string
    {
        $allowedExts = ['pdf', 'jpg', 'jpeg', 'png'];
        $allowedMimes = [
            'application/pdf',
            'image/jpeg',
            'image/png',
        ];

        $extension = strtolower((string) $file->getExtension());
        if (!in_array($extension, $allowedExts, true)) {
            return 'Unsupported check scan file type.';
        }

        $mime = (string) $file->getMimeType();
        if (!in_array($mime, $allowedMimes, true)) {
            return 'Unsupported check scan file format.';
        }

        return null;
    }

    private function validateFinanceAttachment($file): ?string
    {
        $allowedExts = ['pdf', 'jpg', 'jpeg', 'png'];
        $allowedMimes = [
            'application/pdf',
            'image/jpeg',
            'image/png',
        ];

        $extension = strtolower((string) $file->getExtension());
        if (!in_array($extension, $allowedExts, true)) {
            return 'Unsupported attachment file type.';
        }

        $mime = (string) $file->getMimeType();
        if (!in_array($mime, $allowedMimes, true)) {
            return 'Unsupported attachment file format.';
        }

        return null;
    }

    public function bulkMarkAsPaid()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Authentication required.']);
            }

            $input = json_decode((string) $this->request->getBody(), true);
            $ids = $input['ids'] ?? [];

            if (empty($ids) || !is_array($ids)) {
                return $this->response->setJSON(['success' => false, 'message' => 'No transactions selected']);
            }

            $overrides = array_diff_key($input, ['ids' => true]);

            $result = $this->financeSettlementService->bulkSettle((int) $clinicId, $ids, $actorId, $overrides, $input);
            $updated = $result['settled_count'];
            $skipped = $result['skipped_count'];

            $message = $updated . ' transaction(s) marked as paid successfully';
            if ($skipped > 0) {
                $message .= ', ' . $skipped . ' already settled';
            }

            return $this->response->setJSON([
                'success' => true,
                    'request_replayed'=>$result['request_replayed']??false,'settlement_result'=>$result['settlement_result']??null,
                'message' => $message,
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            return $this->settlementConflict($e);
        } catch (\DomainException $e) {
            $message = $e->getMessage();
            if (str_contains($message, 'not found') || str_contains($message, 'No valid transactions')) {
                $message = 'No valid transactions found';
            }
            return $this->response->setJSON([
                'success' => false,
                'message' => $message,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Bulk mark as paid error: ' . $e->getMessage());
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to process bulk mark as paid. Please try again.',
            ]);
        }
    }

    public function bulkDelete()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Authentication required.']);
            }

            $input = json_decode((string) $this->request->getBody(), true);
            $ids = $input['ids'] ?? [];

            if (empty($ids) || !is_array($ids)) {
                return $this->response->setJSON(['success' => false, 'message' => 'No transactions selected']);
            }

            $deletedCount = $this->financeMutationService->deleteUnused((int) $clinicId, $ids, $actorId);

            return $this->response->setJSON([
                'success' => true,
                'message' => $deletedCount . ' transactions deleted successfully'
            ]);
        } catch (\DomainException $e) {
            $message = $e->getMessage();
            if (str_contains($message, 'not found')) {
                $message = 'Financial transaction not found';
            }
            return $this->response->setJSON(['success' => false, 'message' => $message]);
        } catch (\Throwable $e) {
            log_message('error', 'Bulk delete error: ' . $e->getMessage());
            return $this->response->setJSON(['success' => false, 'message' => 'Unable to process bulk delete. Please try again.']);
        }
    }

    private function resolveCreateTransactionTypePreset($rawType, ?int $patientId, array $selectedChargeLineIds, array $clinicalChargeLines): string
    {
        $preset = is_string($rawType) ? $rawType : '';
        if (!in_array($preset, ['payment', 'invoice', 'refund', 'adjustment'], true)) {
            $preset = '';
        }
        if ($preset === '' && $patientId && $selectedChargeLineIds !== []) {
            $invoiceableIds = array_map(static fn (array $line): int => (int) ($line['id'] ?? 0), $clinicalChargeLines);
            if (array_intersect($selectedChargeLineIds, $invoiceableIds) !== []) {
                $preset = 'invoice';
            }
        }
        return $preset;
    }

    private function hasActorPermission(string $module, string $action): bool
    {
        $actorUserId = $this->resolveActorUserId();
        if ($actorUserId <= 0) {
            return false;
        }

        try {
            $this->initPermissionService();
            return (bool) $this->permissionService->hasPermission($actorUserId, $module, $action);
        } catch (\Throwable $e) {
            log_message('warning', 'Permission lookup failed during finance navigation check: event=FINANCE_NAV_PERMISSION_CHECK_FAILED module={module} action={action} exception={exception}', [
                'module' => $module,
                'action' => $action,
                'exception' => get_class($e),
            ]);
            return false;
        }
    }

    private function resolvePostCommitFinanceFallback(int $financeId, ?int $patientId): string
    {
        if ($financeId > 0 && $this->hasActorPermission('finance', 'view')) {
            return 'finance/' . $financeId;
        }

        if ($patientId !== null && $patientId > 0 && $this->hasActorPermission('patients', 'view')) {
            return 'patient/' . $patientId;
        }

        if ($this->hasActorPermission('finance', 'view')) {
            return 'finance';
        }

        if ($this->hasActorPermission('patients', 'view')) {
            return 'patients';
        }

        if ($this->hasActorPermission('appointments', 'view')) {
            return 'appointments';
        }

        if ($this->hasActorPermission('dashboard', 'view')) {
            return 'dashboard';
        }

        return 'finance/create';
    }

    protected function redirectAfterFinanceStoreCommit(int $clinicId, int $financeId, ?int $patientId, string $successMessage)
    {
        $returnTo = null;
        try {
            $returnTo = $this->resolveTransactionReturnTo(
                $this->request->getPost('return_to'),
                $clinicId,
                $patientId
            );
        } catch (\Throwable $e) {
            log_message('warning', 'Post-commit return_to resolution failed: event=FINANCE_POST_COMMIT_RETURN_TO_FAILED finance_id={finance_id} exception={exception}', [
                'finance_id' => $financeId,
                'exception' => get_class($e),
            ]);
            $returnTo = null;
        }

        $destination = 'finance/create';
        try {
            $destination = $returnTo ?? $this->resolvePostCommitFinanceFallback($financeId, $patientId);
        } catch (\Throwable $e) {
            log_message('warning', 'Post-commit fallback resolution failed: event=FINANCE_POST_COMMIT_FALLBACK_FAILED finance_id={finance_id} exception={exception}', [
                'finance_id' => $financeId,
                'exception' => get_class($e),
            ]);
            $destination = 'finance/create';
        }

        return $this->redirectAfterWorkflow(
            $destination,
            ['patient', 'patients', 'finance', 'examination', 'examinations', 'treatment', 'treatments', 'appointment', 'appointments'],
            $destination,
            false
        )->with('success', $successMessage);
    }

    private function resolveTransactionReturnTo($rawReturnTo, int $clinicId, ?int $patientId): ?string
    {
        if (!is_string($rawReturnTo)) {
            return null;
        }

        $trimmedRaw = trim($rawReturnTo);
        if ($trimmedRaw === '' || str_starts_with($trimmedRaw, '//')) {
            return null;
        }

        $returnTo = $this->sanitizeInternalReturnTo(
            $trimmedRaw,
            ['patient', 'patients', 'finance', 'examination', 'examinations', 'treatment', 'treatments', 'appointment', 'appointments']
        );
        if ($returnTo === null) {
            return null;
        }

        [$path] = explode('?', $returnTo, 2);

        $detailRules = [
            'patients' => [
                'pattern' => '#^patients?/(\d+)$#',
                'permission' => ['patients', 'view'],
                'resolve' => fn (): object => $this->patientModel ?? new PatientModel(),
                'checkPatientOnColumn' => 'id',
            ],
            'appointments' => [
                'pattern' => '#^appointments?/(\d+)$#',
                'permission' => ['appointments', 'view'],
                'resolve' => fn (): object => $this->appointmentModel ?? new AppointmentModel(),
                'checkPatientOnColumn' => 'patient_id',
            ],
            'examinations' => [
                'pattern' => '#^examinations?/(\d+)$#',
                'permission' => ['examinations', 'view'],
                'resolve' => fn (): object => $this->examinationModel ?? new ExaminationModel(),
                'checkPatientOnColumn' => 'patient_id',
            ],
            'treatments' => [
                'pattern' => '#^treatments?/(\d+)$#',
                'permission' => ['treatments', 'view'],
                'resolve' => fn (): object => $this->treatmentModel ?? new \App\Models\TreatmentModel(),
                'checkPatientOnColumn' => 'patient_id',
            ],
            'finance' => [
                'pattern' => '#^finance/(\d+)$#',
                'permission' => ['finance', 'view'],
                'resolve' => fn (): object => $this->financeModel ?? new FinanceModel(),
                'checkPatientOnColumn' => 'patient_id',
            ],
        ];

        foreach ($detailRules as $rule) {
            if (preg_match($rule['pattern'], $path, $matches)) {
                $targetId = (int) $matches[1];
                if ($targetId <= 0) {
                    return null;
                }
                if (!$this->hasActorPermission($rule['permission'][0], $rule['permission'][1])) {
                    return null;
                }
                if ($rule['checkPatientOnColumn'] === 'id' && $patientId !== null && $patientId > 0 && $targetId !== $patientId) {
                    return null;
                }
                try {
                    $model = ($rule['resolve'])();
                    $record = $model->where('clinic_id', $clinicId)->find($targetId);
                } catch (\Throwable $e) {
                    log_message('warning', 'Return target lookup failed: event=FINANCE_RETURN_TARGET_LOOKUP_FAILED path={path} exception={exception}', [
                        'path' => $path,
                        'exception' => get_class($e),
                    ]);
                    return null;
                }
                if (!is_array($record) || (isset($record['clinic_id']) && (int) $record['clinic_id'] !== $clinicId)) {
                    return null;
                }
                if ($patientId !== null && $patientId > 0 && (int) ($record[$rule['checkPatientOnColumn']] ?? 0) !== $patientId) {
                    return null;
                }
                return $returnTo;
            }
        }

        $listRules = [
            '#^patients?$#' => ['patients', 'view'],
            '#^appointments?$#' => ['appointments', 'view'],
            '#^examinations?$#' => ['examinations', 'view'],
            '#^treatments?$#' => ['treatments', 'view'],
            '#^finance$#' => ['finance', 'view'],
        ];

        foreach ($listRules as $pattern => [$module, $action]) {
            if (preg_match($pattern, $path)) {
                return $this->hasActorPermission($module, $action) ? $returnTo : null;
            }
        }

        return null;
    }
}
