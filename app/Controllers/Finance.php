<?php

namespace App\Controllers;

use App\Services\{FinanceCashReadService, FinanceObligationReadService, FinanceStatementReadService, FinanceWebMoney, FinanceSettlementRequestService, FinanceHistoryAudit};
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
use App\Services\{InvoicePaymentCorrection, ReceiptReplacement, ReceiptAllocation, FinanceSettlementConflict};
use App\Services\PlanGuard;
use App\Services\WhatsAppWorkflowService;
use App\Libraries\ApiRuntimeContext;
use App\Libraries\FormRetry;
use App\Libraries\FinanceCreateRetry;
use App\Libraries\FinanceEditRetry;
use App\Libraries\RecordChanged;
use App\Libraries\StudioContext;
use App\Services\FinanceEmployeePayees;

class Finance extends BaseController
{
    use ClinicalPrint;

    private bool $retryingCredit = false;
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

    private function claimSettlement(string $operation,array $targets,array $extra=[],bool $recordReview=true):array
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
        $claim = $this->settlementRequests()->claim((int) session('active_clinic_id'), $this->resolveActorUserId(),
            $operation, $targets, $input, array_merge($input, $extra));
        if ($recordReview && !$claim['replayed'] && in_array($operation, ['payment', 'refund'], true)) {
            \App\Libraries\SettlementReview::submitted((int) $targets[0], $operation, $input,
                $this->request->getHeaderLine('X-Studio-Settlement') === 'document');
        }
        return $claim;
    }

    private function rememberSettlement(array $result, bool $replayed = false): void
    {
        $operation = $result['operation'] ?? '';
        if (!in_array($operation, ['payment', 'refund', 'void', 'correct_payment'], true)) {
            return;
        }
        $key = !empty($result['outcome']['already_paid']) ? 'alreadyPaidNotice'
            : ($replayed ? 'replayNotice' : $operation . 'RecordedNotice');
        session()->setFlashdata('settlement_' . session('active_clinic_id') . '_' . (int) $result['targets'][0], [
            'key' => $key,
            'receipt' => (int) ($result['outcome']['payment_id'] ?? $result['receipts']['finance'][0]['id'] ?? 0),
        ]);
    }

    private function replaySettlement(array $claim)
    {
        $this->db->transRollback();
        $this->rememberSettlement($claim['result'], true);
        return $this->response->setHeader('Cache-Control','no-store, private')->setJSON(['success'=>true,'request_replayed'=>true,'settlement_result'=>$claim['result'],'csrf_token'=>csrf_hash()]);
    }

    private function settlementConflict(\App\Services\FinanceSettlementConflict $error)
    {
        $message = match ($error->reason) {
            'SETTLEMENT_STALE' => 'Finance.staleBalance',
            'RECEIPT_NONCASH_SURPLUS' => 'ReceiptLink.noncashSurplus',
            'RECEIPT_DUE_EXCEEDED' => $error->replacementMaximum !== null
                ? 'ReceiptLink.replacementMaximum' : 'ReceiptLink.amountExceedsDue',
            'RECEIPT_INVALID_AMOUNT' => 'ReceiptLink.' . \App\Services\ReceiptAllocation::conflictMessageKey($error->reason),
            default => 'Finance.settlementConflictHelp',
        };
        return $this->response->setHeader('Cache-Control','no-store, private')->setStatusCode($error->httpStatus)
            ->setJSON(['success'=>false,'error'=>$error->reason,'message'=>lang($message, $error->replacementMaximum === null ? [] : [$error->replacementMaximum]),'csrf_token'=>csrf_hash()]);
    }

    public function settlementContext()
    {
        try {
            $clinic=(int)session('active_clinic_id');$actor=$this->resolveActorUserId();
            if($clinic<=0||$actor<=0)return $this->response->setStatusCode(403)->setJSON(['success'=>false,'error'=>'TENANT_CONTEXT_REQUIRED']);
            if (in_array($this->request->getGet('operation'), ['provider_mark_paid', 'provider_payment'], true)
                && (!$this->clinicWorkAllowed() || !$this->canEditTeamFinance())) {
                return $this->response->setHeader('Cache-Control', 'private, no-store')->setStatusCode(403)->setJSON(['success'=>false]);
            }
            $targets=explode(',',(string)$this->request->getGet('targets'));
            $operation = (string) $this->request->getGet('operation');
            if ($operation === 'correct_payment' || in_array($operation, ['void', 'refund'], true) && (!$this->clinicWorkAllowed()
                || !$this->hasActorPermission('finance', 'view') || !$this->hasActorPermission('finance', 'edit'))) {
                return $this->response->setHeader('Cache-Control', 'private, no-store')->setStatusCode(403)->setJSON(['success'=>false]);
            }
            $document = $this->request->getHeaderLine('X-Studio-Settlement') === 'document'
                && in_array($operation, ['payment', 'refund'], true) && count($targets) === 1
                && preg_match('/^[1-9]\d*$/D', $targets[0]) && (string) (int) $targets[0] === $targets[0];
            $targetReceiptId = null;
            if ($document && $operation === 'refund') {
                $rawTarget = $this->request->getHeaderLine('X-Studio-Target-Receipt');
                if ($rawTarget === '') {
                    $rawTarget = (string) ($this->request->getGet('target_receipt_id') ?? '');
                }
                if ($rawTarget !== '') {
                    $targetReceiptId = \App\Services\ClinicSchedulingSettings::positiveInt($rawTarget, PHP_INT_MAX);
                    if ($targetReceiptId === null) {
                        throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
                    }
                }
            }
            $context = $document
                ? \App\Libraries\SettlementReview::issue($this->settlementRequests(), $clinic, $actor, $operation,
                    (int) $targets[0], $this->request->getHeaderLine('X-Studio-Review'), $targetReceiptId)
                : $this->settlementRequests()->issue($clinic, $actor, $operation, $targets);
            if (!$document && $operation === 'refund' && count($targets) === 1
                && preg_match('/^[1-9]\d*$/D', $targets[0]) && !empty($context['request_key'])) {
                \App\Libraries\SettlementReview::rememberNonDocumentRefund((int) $targets[0], (string) $context['request_key']);
            }
            return $this->response->setHeader('Cache-Control','no-store, private')->setJSON(['success'=>true,'context'=>$context]);
        } catch(\App\Services\FinanceSettlementConflict $e){return $this->settlementConflict($e);}
          catch(\Throwable $e){log_message('error','Settlement context unavailable.');return $this->response->setStatusCode(503)->setJSON(['success'=>false,'error'=>'SETTLEMENT_CONTEXT_UNAVAILABLE','message'=>lang('Finance.settlementConflictHelp')]);}
    }

    private function canAccessFinanceReports(int $clinicId): bool
    {
        // Stored CSV downloads must use the same report entitlement as generation.
        return $this->planGuard->canAccessFinanceReports($clinicId);
    }

    private function requireFinanceReportsFeature(int $clinicId): array
    {
        $grants = $this->planGuard->reportGrants($clinicId);
        if (($grants['finance'] ?? null) !== true) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Access Denied: Finance reports are not available in the current plan.');
        }
        return $grants;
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

    private function getExpenseCategoryOptions(bool $allowSalaries): array
    {
        $options = [];
        foreach (explode(',', FinanceModel::EXPENSE_CATEGORY_LIST) as $key) {
            if ($key === 'salaries' && !$allowSalaries) continue;
            $options[$key] = lang('Finance.expenseCategory.' . $key);
        }
        return $options;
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
        return $preferredDate ?: ($paidDate ?: $this->clinicToday()->format('Y-m-d'));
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

    private function validateWebAmounts(): void
    {
        foreach (['amount_original', 'discount_amount', 'tax_percentage'] as $field) {
            $raw = $this->request->getPost($field);
            if ($raw !== null && $raw !== '' && !FinanceWebMoney::valid($raw)) {
                throw new \DomainException(lang('Finance.twoDecimalAmount'));
            }
        }
    }

    /** Use the stored document basis for payments, allocations and the model callbacks. */
    private function documentTotals(float $original, bool $baseCurrency, ?array $invoiceLines = null): array
    {
        $rawRate = $this->request->getPost('exchange_rate');
        if ($baseCurrency && ($rawRate === null || $rawRate === '')) {
            $rawRate = 1;
        }
        if ($baseCurrency && (!is_numeric($rawRate) || (float) $rawRate !== 1.0)) {
            throw new \DomainException(lang('Finance.checkoutBaseRate'));
        }
        $this->validateWebAmounts();
        $rate = FinanceWebMoney::valid($rawRate) ? (float) $rawRate : 0.0;
        if (!is_finite($rate) || $rate <= 0 || $rate > 999999.999999) {
            throw new \DomainException(lang('Finance.invalidDocumentRate'));
        }
        $original = round($original, 2);
        $converted = $original > 0 && $original <= 9999999999.99
            ? FinanceModel::convertedAmount($original, $rate) : 0.0;
        if (!is_finite($original) || $original <= 0 || $original > 9999999999.99
            || $converted > 99999999.99 || $converted <= 0) {
            throw new \DomainException(lang('Finance.invalidDocumentAmount'));
        }
        $discount = $this->request->getPost('discount_amount') ?? 0;
        $mode = $this->request->getPost('discount_mode');
        if ($invoiceLines !== null) {
            $discount = FinanceWebMoney::invoiceDiscount($converted, $discount, $mode, $invoiceLines);
        } elseif ($mode !== null && $mode !== 'amount') {
            throw new \DomainException(lang('Finance.invalidDiscount'));
        }
        $tax = $this->request->getPost('tax_percentage') ?? 0;
        $totals = $this->financeModel->computeGuardedTotals(
            $converted, $discount === '' ? 0 : $discount, $tax === '' ? 0 : $tax
        );
        return [$original, $rate, ...$totals];
    }

    /** Use booking evidence for display only. Fresh writes still lock the current setting. */
    private function editBaseCurrency(int $clinic, array $row): string
    {
        $unit = (new \App\Services\FinanceBookedCurrency($this->db))->documentUnit($clinic, (int) $row['id']);
        return $unit ?: lang('Finance.providerCurrencyUnknown');
    }

    private function editFailureMessage(\Throwable $error): string
    {
        return lang($this->editFailureKey($error) ?? 'Finance.saveUnconfirmed');
    }

    private function editFailureKey(\Throwable $error): ?string
    {
        if ($error instanceof \InvalidArgumentException && $error->getMessage() === lang('Finance.discountExceedsAmount')) {
            return 'Finance.discountExceedsAmount';
        }
        $safe = ['periodClosed', 'bookingConflict', 'settlementConflictHelp', 'billPaymentDetailsRequired',
            'invalidDocumentAmount', 'invalidDocumentRate', 'checkoutBaseRate', 'twoDecimalAmount'];
        foreach ($safe as $key) {
            if ($error instanceof \DomainException && $error->getMessage() === lang('Finance.' . $key)) {
                return 'Finance.' . $key;
            }
        }
        foreach (['locked', 'classificationEditLocked', 'unlinkedEditLocked', 'clinicalEditLocked', 'postedEditLocked', 'directHistoryLocked', 'reasonContractLink', 'reasonSourceLink'] as $key) {
            if ($error instanceof \DomainException && $error->getMessage() === lang('ReceiptLink.' . $key)) {
                return 'ReceiptLink.' . $key;
            }
        }
        return null;
    }

    private function requireBookingCurrency(int $clinic, int $id, string $base): string
    {
        try {
            return (new \App\Services\FinanceBookedCurrency($this->db))->requireCompatible($clinic, $id, $base);
        } catch (\DomainException $e) {
            throw new \DomainException(lang('Finance.bookingConflict'), 0, $e);
        }
    }

    private function editedTotals(array $row, float $original, string $currency, string $base): array
    {
        $this->validateWebAmounts();
        $rate = $this->request->getPost('exchange_rate');
        // A blank replacement preserves the locked booking only for an unchanged document.
        $retain = $rate === '' && FinanceWebMoney::precise($row['exchange_rate']);
        if ($currency === $row['currency'] && $original === (float) $row['amount_original']
            && ($retain || (is_numeric($rate) && (float) $rate === (float) $row['exchange_rate']))
            && (float) $this->request->getPost('discount_amount') === (float) $row['discount_amount']
            && (float) $this->request->getPost('tax_percentage') === (float) $row['tax_percentage']) {
            return array_map('floatval', [$row['amount_original'], $row['exchange_rate'], $row['amount'],
                $row['discount_amount'], $row['tax_percentage'], $row['tax_amount'], $row['total_amount']]);
        }
        if ($retain) {
            throw new \DomainException(lang('Finance.invalidDocumentRate'));
        }
        if ($currency === $base && $currency === $row['currency']
            && (float) $row['exchange_rate'] !== 1.0 && (float) $rate === (float) $row['exchange_rate']) {
            throw new \DomainException(lang('Finance.bookingConflict'));
        }
        return $this->documentTotals($original, $currency === $base);
    }

    private static function settlementRate(float $rate): float
    {
        // Match the receipt column and the existing replay fingerprint before converting money.
        $rate = round($rate, 6);
        if ($rate <= 0 || $rate > 999999999.999999) {
            throw new \DomainException('Exchange rate out of allowable range.');
        }
        return $rate;
    }

    private function settlementDate(string $field): string
    {
        $value = $this->request->getPost($field);
        // Older callers can omit the date. Never silently replace a submitted date.
        return $value === null ? $this->dbClinicToday((int) session('active_clinic_id')) : ($this->strictDateOnly($value)
            ?? throw new \DomainException(lang('Finance.invalidSettlementDate')));
    }

    private function normalizeFinanceSettlementInput(array $finance, ?float $maxBaseAmount = null, ?array $input = null): array
    {
        $rawAmountOriginal = ($input !== null ? ($input['amount_original'] ?? null) : $this->request->getPost('amount_original'));
        if ($rawAmountOriginal === null || $rawAmountOriginal === '') {
            $rawAmountOriginal = ($input !== null ? ($input['amount'] ?? null) : $this->request->getPost('amount'));
        }
        if (!is_numeric($rawAmountOriginal) || !is_finite((float) $rawAmountOriginal) || (float) $rawAmountOriginal <= 0) {
            throw new \DomainException('Settlement amount must be a finite number.');
        }
        if (!FinanceWebMoney::valid($rawAmountOriginal)) {
            throw new \DomainException(lang('Finance.twoDecimalAmount'));
        }
        $amountOriginal = (float) $rawAmountOriginal;
        if ($amountOriginal <= 0 || $amountOriginal > 9999999999999.99) {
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

        if ($rawExchangeRate !== null && $rawExchangeRate !== '' && !FinanceWebMoney::valid($rawExchangeRate)) {
            throw new \DomainException(lang('Finance.invalidDocumentRate'));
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

        $exchangeRate = self::settlementRate($exchangeRate);
        try {
            $amountBase = FinanceModel::convertedAmount($amountOriginal, $exchangeRate);
        } catch (\InvalidArgumentException $e) {
            throw new \DomainException('Settlement amount exceeds storage range.', 0, $e);
        }
        if (!is_finite($amountBase) || $amountBase <= 0 || $amountBase > 999999999999.99) {
            throw new \DomainException('Settlement amount must be a finite number greater than 0.');
        }

        if ($maxBaseAmount !== null && $amountBase - $maxBaseAmount > 0.0001) {
            throw new \DomainException(lang('Finance.invalidPaymentAmount'));
        }

        return [
            'currency' => $currency,
            'base_currency' => $baseCurrency,
            'amount_original' => $amountOriginal,
            'exchange_rate' => $exchangeRate,
            'amount_base' => $amountBase,
            'payment_method' => $paymentMethod,
            'payment_date' => $input !== null ? $input['payment_date'] : $this->settlementDate('payment_date'),
            'notes' => ($input !== null ? ($input['notes'] ?? null) : $this->request->getPost('notes')),
        ];
    }

    private function buildExpensePaymentState(float $totalAmount, float $rate, array $before = [], ?float $settled = null, bool $quick = false): array
    {
        $today = $this->dbClinicToday((int) session('active_clinic_id'));
        $oldPaid = round((float) ($before['amount_paid'] ?? 0), 2);
        $locked = $settled !== null || $oldPaid > 0;
        $status = $this->request->getPost('payment_status');
        $raw = $this->request->getPost('amount_paid');
        $paidDate = $this->normalizePostedDateOnly('paid_date');
        $dueDate = $this->request->getPost('due_date') === null
            ? ($before['due_date'] ?? null) : $this->normalizePostedDateOnly('due_date');
        if ($quick) {
            if ($before || $settled !== null || $status !== 'paid' || $rate !== 1.0 || $raw !== null
                || $paidDate || $dueDate || in_array($this->request->getPost('expense_category'), FinanceWebMoney::FULL_EXPENSE_ONLY, true)
                || $this->request->getPost('discount_amount') !== null || $this->request->getPost('tax_percentage') !== null) {
                throw new \DomainException(lang('Finance.billPaymentDetailsRequired'));
            }
            $raw = $this->request->getPost('amount_original');
            $paidDate = $this->normalizePostedDateOnly('transaction_date');
        }
        if ($raw !== null && $raw !== '' && !FinanceWebMoney::valid($raw)) {
            throw new \DomainException(lang('Finance.twoDecimalAmount'));
        }
        $amountPaid = ($raw === null || $raw === '') ? $oldPaid : round((float) $raw, 2);
        $expected = $amountPaid <= 0 ? 'pending' : ($amountPaid < $totalAmount ? 'partial' : 'paid');

        if ($amountPaid < 0 || $amountPaid > $totalAmount
            || ($status !== null && $status !== $expected)
            || ($status === null && $amountPaid !== $oldPaid)
            || ($locked && ($amountPaid !== round($settled ?? $oldPaid, 2)
                || ($paidDate && $paidDate !== $before['paid_date'])))
            || (!$locked && $amountPaid > 0 && (!$paidDate || !$this->request->getPost('payment_method')))
            || ($before && !$amountPaid && $paidDate)) {
            throw new \DomainException(lang('Finance.billPaymentDetailsRequired'));
        }
        if (!$locked && $amountPaid > 0) {
            $receiptOriginal = round($amountPaid / $rate, 2);
            if ($receiptOriginal <= 0 || $receiptOriginal > 9999999999999.99) {
                throw new \DomainException(lang('Finance.invalidDocumentAmount'));
            }
        }
        $paidDate = $amountPaid > 0 ? ($paidDate ?: $before['paid_date'] ?? null) : null;

        $balanceDue = round(max(0, $totalAmount - $amountPaid), 2);
        if ($balanceDue <= 0.0001) {
            return [
                'payment_status' => 'paid',
                'amount_paid' => round($totalAmount, 2),
                'balance_due' => 0.0,
                'due_date' => $locked ? $dueDate : null,
                'paid_date' => $paidDate,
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

    private function expenseChoices(int $clinicId, ?array $finance = null, ?bool $canCreateEarnings = null): array
    {
        $suppliers = $clinicId > 0 ? $this->supplierModel->getActiveOptionsByClinic($clinicId) : [];
        $existing = (int) ($finance['supplier_id'] ?? 0);
        if ($existing && !in_array($existing, array_column($suppliers, 'id'))) {
            $suppliers[] = ['id'=>$existing, 'name'=>$finance['counterparty_name']];
        }
        return [
            'teamEarnings' => $this->teamEarningsAllowed(),
            'expense_category_options' => $this->getExpenseCategoryOptions(
                $finance ? $this->teamEarningsAllowed('edit') : ($canCreateEarnings ?? $this->teamEarningsAllowed('create'))
            ),
            'supplier_directory' => $suppliers,
            'selected_supplier_id' => (int) ($this->request->getGet('supplier_id') ?? $this->request->getPost('supplier_id') ?? ($finance['supplier_id'] ?? 0)),
        ];
    }

    private function buildExpenseViewData(?array $finance = null, ?array $patient = null): array
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        $employees = !$finance && $clinicId > 0 && config('ClinicOperations')->employeeSalaryPayees && $this->teamEarningsAllowed('create')
            ? new \App\Services\FinanceEmployeePayees($this->db) : null;
        $hasSettlementEntries = ($clinicId > 0 && !empty($finance['id']))
            ? $this->financePaymentModel->hasSettlementEntries($clinicId, (int) $finance['id'])
            : false;
        $settledTotal = ($clinicId > 0 && !empty($finance['id']))
            ? $this->financePaymentModel->getNetSettledAmount($clinicId, (int) $finance['id'])
            : 0.0;

        return $this->expenseChoices($clinicId, $finance) + [
            'canAttachBill' => $this->planGuard->financePageGrants($clinicId)['attachments'] ?? false,
            'title' => $finance ? ('Edit Expense - ' . ($finance['transaction_id'] ?? '')) : 'New Expense',
            'finance' => $finance,
            'validation' => $finance ? \Config\Services::validation() : null,
            'base_currency' => $finance ? $this->editBaseCurrency((int) $clinicId, $finance) : settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'employee_options' => $employees?->writable()
                ? $employees->directory($clinicId, true)->orderBy('display_name')->orderBy('employee_id')->get()->getResultArray()
                : [],
            'employee_request_key' => $employees?->writable() ? bin2hex(random_bytes(16)) : '',
            'expense_attachment' => $finance ? $this->documentAttachment($clinicId, $finance, $patient, 'attachment') : null,
            'expense_has_settlement_entries' => $hasSettlementEntries,
            'expense_settled_total' => $settledTotal,
            'legacy_paid_expense' => !$hasSettlementEntries && (float) ($finance['amount_paid'] ?? 0) > 0,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to') ?? $this->request->getPost('return_to'), ['finance', 'finance/payables', 'inventory/suppliers']),
        ];
    }

    private function resolveExpenseSupplierSelection(int $clinicId, ?array $before = null): array
    {
        $supplierIdRaw = $this->request->getPost('supplier_id');
        $supplierId = is_numeric($supplierIdRaw) && (int) $supplierIdRaw > 0 ? (int) $supplierIdRaw : null;
        $counterpartyName = trim((string) $this->request->getPost('counterparty_name'));

        if (!$supplierId) {
            return [null, $counterpartyName];
        }

        if ($supplierId === (int) ($before['supplier_id'] ?? 0)) {
            return [$supplierId, $before['counterparty_name']];
        }
        $supplier = $this->supplierModel->lockActiveForBill($clinicId, $supplierId);
        if (!$supplier) {
            throw new \RuntimeException(lang('Finance.creationFields.supplier_id'));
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

    private function providerPaymentDate(string $value): string
    {
        $value = trim($value);
        if (preg_match('~^(\d{4})-(\d{2})-(\d{2})$~D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return $value;
        }
        if (preg_match('~^\d{1,2}/\d{1,2}/\d{4}$~D', $value)
            && in_array($this->getClinicDateFormat(), ['d/m/Y', 'm/d/Y'], true)) {
            $date = $this->normalizeDateOnly($value);
            if ($date !== null) {
                return $date;
            }
        }
        throw new \DomainException(lang('Finance.providerPaymentDateInvalid'));
    }

    private function normalizeProviderSplitPayloads(int $clinicId, float $grossAmount, array $locked = [], ?float $received = null, array $charges = []): array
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
        $totalProviderShare = $fullCommitment = 0.0;
        $agreements = $received === null ? null : new \App\Services\ProviderEarnings($this->db);
        $snapshot = $agreements?->enabled();

        foreach ($types as $index => $providerTypeRaw) {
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
                $membership = $snapshot ? $agreements->lockMember($clinicId,$providerUserId)
                    : $this->clinicUserModel->findActiveMembershipByClinicAndUser($clinicId, $providerUserId);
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

            $rawSplit = $this->requestArrayValue('provider_split_value', $index);
            $id = (int) $this->requestArrayValue('provider_payout_id', $index, 0);
            $prior = $locked[$id] ?? null;
            $split = $splitMode === 'percent' ? \App\Services\ProviderAllocationRoundtripPolicy::decimal($rawSplit) : $rawSplit;
            if (!FinanceWebMoney::valid($split)) {
                throw new \DomainException(lang('Finance.twoDecimalAmount'));
            }
            $splitValue = (float) $split;
            if ($splitMode === 'percent' && $splitValue > 100) {
                throw new \RuntimeException('Provider split percentage cannot exceed 100.');
            }
            // Never recalculate historical void cents. The complete original terms are checked before any write.
            $providerShareAmount = ($prior['status'] ?? '') === 'void' ? (float) $prior['provider_share_amount']
                : ($splitMode === 'percent' ? (float) FinanceWebMoney::percentage($grossAmount, $split) : min($splitValue, $grossAmount));
            $fullCommitment += $providerShareAmount;
            $basis = null;
            if ($snapshot && !$prior && $splitMode === 'percent') {
                $basis = $providerType === 'user'
                    ? $agreements::percentageBasis($providerUserId, $membership['earning_basis'], $charges)
                    : 'collected';
                // Earlier clients omitted the entire column for manual entries.
                $legacy = !$charges && $this->request->getPost('commission_review') === null
                    && $this->request->getPost('provider_earning_basis') === null;
                $reviewed = $this->requestArrayValue('provider_earning_basis', $index,
                    $legacy || $providerType !== 'user' ? $basis : null);
                if ($reviewed !== $basis) {
                    throw new \DomainException(lang('Finance.basisChanged'));
                }
                if ($basis === 'collected') $providerShareAmount = (float)FinanceWebMoney::percentage($received, $split);
            }
            $totalProviderShare += $providerShareAmount;

            $markPaidNow = ((string) $this->requestArrayValue('provider_mark_paid_now', $index, '0')) === '1';
            $providerPaidAmount = 0.0;
            $providerPaymentMethod = null;
            $providerPaidDate = null;
            if ($markPaidNow && $basis && ($providerShareAmount <= 0
                || (float)$this->requestArrayValue('provider_paid_amount',$index,0) > $providerShareAmount)) {
                throw new \DomainException(lang('Finance.aboveEarnings'));
            }
            if ($markPaidNow && $providerShareAmount > 0) {
                $rawPaid = $this->requestArrayValue('provider_paid_amount', $index, $providerShareAmount);
                if (!FinanceWebMoney::valid($rawPaid)) {
                    throw new \DomainException(lang('Finance.twoDecimalAmount'));
                }
                $providerPaidAmount = floatval($rawPaid);
                $providerPaidAmount = max(0, min(round($providerPaidAmount, 2), $providerShareAmount));
                if ($providerPaidAmount > 0) {
                    $providerPaymentMethod = (string) ($this->requestArrayValue('provider_paid_method', $index, 'cash') ?: 'cash');
                    if (!in_array($providerPaymentMethod, ['cash', 'card', 'bank_transfer', 'check', 'other'], true)) {
                        $providerPaymentMethod = 'cash';
                    }
                    $postedDate = $this->requestArrayValue('provider_paid_date', $index, null);
                    $providerPaidDate = $postedDate === null ? $this->dbClinicToday($clinicId) : $this->providerPaymentDate((string) $postedDate);
                }
            }

            $payloads[] = [
                'id' => $id ?: null,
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
            ] + ($basis ? ['earning_basis'=>$basis] : []);
        }

        if ($fullCommitment - round($grossAmount, 2) > 0.0001) {
            throw new \RuntimeException('Total clinical provider compensation cannot exceed the collected amount.');
        }

        $clinicShareAmount = round(max(0, $grossAmount - $totalProviderShare), 2);
        foreach ($payloads as &$payload) {
            $payload['clinic_share_amount'] = $clinicShareAmount;
        }
        unset($payload);

        return $payloads;
    }

    private function upsertProviderPayouts(int $clinicId, int $financeId, int $patientId, float $grossAmount, ?array $lockedRows = null, ?float $received = null, array $charges = []): void
    {
        $remaining = array_column($lockedRows ?? $this->financeMutationService->lockPayouts($clinicId, $financeId), null, 'id');
        $payloads = $this->normalizeProviderSplitPayloads($clinicId, $grossAmount, $remaining, $received, $charges);
        foreach ($payloads as $payload) {
            $id = $payload['id'];
            $paidNow = $payload['provider_paid_amount'];
            // Closing reports correlate the allocation and its inline payment by event time.
            $now = date('Y-m-d H:i:s');
            $data = $payload + ['finance_id'=>$financeId, 'patient_id'=>$patientId, 'updated_at'=>$now];
            unset($data['id'], $data['split_value_input'], $data['provider_payment_method'], $data['provider_paid_date']);
            if ($id) {
                $prior = $remaining[$id] ?? throw new \RuntimeException('A provider allocation could not be matched for update.');
                unset($remaining[$id]);
                if ($prior['status'] === 'void') {
                    \App\Services\ProviderAllocationRoundtripPolicy::assertEquivalent($prior, $data, $payload['split_value_input']);
                    continue;
                }
                $payments = $this->financeMutationService->payoutPayments($clinicId, $id);
                $paid = FinanceMutationService::providerPosition(['provider_share_amount'=>$data['provider_share_amount']] + $prior, $payments)['paid'];
                if ($payments || $paid > 0) {
                    if ((int) $prior['patient_id'] !== $patientId || $prior['provider_type'] !== $data['provider_type']
                        || (int) $prior['provider_user_id'] !== (int) $data['provider_user_id']
                        || ($prior['provider_type'] === 'guest' && trim((string)$prior['provider_name_snapshot']) !== $data['provider_name_snapshot'])) {
                        throw new \RuntimeException('Cannot reassign provider allocation after payout payments are recorded.');
                    }
                    if ($prior['currency'] !== $data['currency']) {
                        throw new \RuntimeException('Cannot change currency of a provider allocation after payout payments are recorded.');
                    }
                }
                $data['provider_paid_amount'] = round($paid + $paidNow, 2);
                $data['provider_balance_due'] = round($data['provider_share_amount'] - $data['provider_paid_amount'], 2);
                if ($data['provider_balance_due'] < 0) {
                    throw new \RuntimeException('Provider payment cannot exceed the remaining provider balance.');
                }
                $data['status'] = $data['provider_balance_due'] == 0 ? 'paid' : ($data['provider_paid_amount'] > 0 ? 'partial' : 'unpaid');
                if (!$this->providerPayoutModel->update($id, $data)) {
                    throw new \RuntimeException('Failed to update provider allocation.');
                }
            } else {
                $data['created_by'] = $this->resolveActorUserId();
                $data['created_at'] = $now;
                if (!$this->providerPayoutModel->insert($data) || ($id = (int)$this->providerPayoutModel->getInsertID()) <= 0) {
                    throw new \RuntimeException('Failed to insert provider allocation.');
                }
            }

            if ($paidNow > 0) {
                $method = $payload['provider_payment_method'];
                \App\Services\FinancePeriod::requireOpen($this->db, (int)$clinicId, $payload['provider_paid_date']);
                if (!$this->providerPayoutPaymentModel->insert([
                    'clinic_id'=>$clinicId, 'provider_payout_id'=>$id, 'amount'=>$paidNow, 'payment_method'=>$method,
                    'liquidity_account'=>$this->normalizeLiquidityAccountInput($method, 'out', 'provider_payout'),
                    'paid_date'=>$payload['provider_paid_date'], 'created_by'=>$this->resolveActorUserId(),
                    'created_at'=>$now, 'updated_at'=>$now,
                    'notes'=>$payload['id'] ? 'Paid while updating transaction' : 'Paid at transaction creation',
                ])) {
                    throw new \RuntimeException('Failed to record provider payout payment.');
                }
            }
        }

        foreach ($remaining as $id => $prior) {
            if ($prior['status'] === 'void') {
                throw new \DomainException(lang('Finance.voidProviderAllocationProtected'));
            }
            if ($this->financeMutationService->payoutPayments($clinicId, $id) || (float)$prior['provider_paid_amount'] > 0) {
                throw new \RuntimeException('Cannot remove a provider allocation after payout payments are recorded.');
            }
            if (!$this->providerPayoutModel->delete($id)) {
                throw new \RuntimeException('Failed to delete provider allocation.');
            }
        }
    }

    public function changePeriod()
    {
        $back = redirect()->to(base_url('finance').'#period');
        try {
            (new \App\Services\FinancePeriod($this->db))->change((int)session('active_clinic_id'),
                $this->resolveActorUserId(), $this->request->getPost());
            return $back->with('period_result', 'periodSaved');
        } catch (\App\Services\FinanceSettlementConflict $error) {
            return $this->response->setStatusCode($error->httpStatus)->setBody(esc(lang('Finance.periodUnavailable')));
        } catch (\Throwable $error) {
            log_message('warning', 'Period change failed: {type}', ['type'=>get_class($error)]);
            return $back->with('period_result', 'periodUnavailable');
        }
    }

    public function cashCount()
    {
        $back = redirect()->to(base_url('finance').($this->request->getPost('drawer') === 'mine' ? '?drawer=mine' : '').'#cash-count');
        try {
            $message = (new \App\Services\CashCount($this->db))->record((int)session('active_clinic_id'),
                $this->resolveActorUserId(), $this->request->getPost());
            return $back->with('drawer_message', $message);
        } catch (\InvalidArgumentException) {
            return $back->with('drawer_message', 'invalid');
        } catch (\UnexpectedValueException) {
            return $back->with('drawer_message', 'changed');
        } catch (\Throwable $error) {
            log_message('warning', 'Cash count not saved: {type}', ['type'=>get_class($error)]);
            return $back->with('drawer_message', 'notSaved');
        }
    }

    public function index()
    {
        $clinicId = session()->get('active_clinic_id');
        [$startDate, $endDate] = $this->financeOverviewPeriod();
        $grants = $this->planGuard->financePageGrants((int) $clinicId);
        $reports = ($grants['finance'] ?? null) === true;
        $receiptDay = null;
        $receipts = null;
        if ($reports && $this->hasActorPermission('finance', 'reports')) {
            try {
                $receiptDay = $this->dbClinicToday((int) $clinicId);
                $receipts = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts(
                    (int) $clinicId, $receiptDay, (int) $this->request->getGet('day_page'), withCount: true,
                    drawer: $this->request->getGet('drawer') === 'mine' ? $this->resolveActorUserId() : 0
                );
                if (!empty($receipts['day']['rows']) && !session('global_mode')
                    && $this->hasActorPermission('finance', 'edit')) {
                    $receipts['day']['invoice_receipts'] = (new \App\Services\FinanceObligationReadService($this->db))
                        ->invoiceReceiptActions((int) $clinicId, $receipts['day']['rows'], (string) $receipts['currency'], $this->resolveActorUserId());
                }
                if ($ids = \App\Services\FinanceDaySummary::visibleDirectFinanceIds($receipts['day'] ?? [])) {
                    $recs = $this->financeModel->select('id,clinic_id,patient_id,transaction_type,payment_status,amount,total_amount,amount_original,amount_paid,balance_due,liquidity_account,currency,exchange_rate,discount_amount,tax_amount,payment_method,paid_date,transaction_date,examination_id,source_entity_type,source_entity_id,created_at')->select((new \App\Services\FinanceBookedCurrency($this->db))->document((int) $clinicId, 'finances.id', 'finances.created_at') . ' AS booked_currency', false)->where('clinic_id', (int) $clinicId)->whereIn('id', $ids)->findAll();
                    $projection = new \App\Services\StandaloneReceiptProjection($this->db);
                    $children = $projection->ledgerPayments($recs, (int) $clinicId);
                    $projectedRecs = $projection->withBalances($recs, (int) $clinicId, $children);
                    $dayRestrictions = (new \App\Services\ReceiptAllocation($this->db))
                        ->batchLedgerRestrictions((int) $clinicId, $projectedRecs, $receiptDay, $children);
                    $receipts['day'] = \App\Services\FinanceDaySummary::withAuthoritativeVoidStatus($receipts['day'], $projectedRecs, $dayRestrictions);
                }
            } catch (\Throwable $e) {
                $receipts = null;
                $receiptDay ??= $this->clinicToday()->format('Y-m-d');
                log_message('warning', 'Daily finance receipts unavailable.');
            }
        }

        $canCreateEarnings = $this->teamEarningsAllowed('create');
        $data = $this->expenseChoices((int) $clinicId, canCreateEarnings: $canCreateEarnings) + [
            'canAttachBill' => $grants['attachments'] ?? false,
            'title' => 'Finance Management',
            'ledger_return' => \App\Libraries\PatientHistoryReturn::restoreFinance(session(), $this->request->getGet('ledger_ref')),
            'clinic_today' => $this->clinicToday()->format('Y-m-d'),
            'overview_start' => $startDate,
            'overview_end' => $endDate,
            'canAllocateProvider' => $canCreateEarnings,
            'can_access_finance_reports' => $reports,
            'periodControl' => (new \App\Services\FinancePeriod($this->db))->controls((int)$clinicId, $this->resolveActorUserId()),
            'receipt_day' => $receiptDay,
            'commission_review' => (new \App\Services\ProviderEarnings($this->db))->enabled(),
            'can_checkout_credit' => $this->canCheckoutCredit(),
            'receipt_corrections_enabled' => \App\Services\ReceiptAllocation::correctionsAvailable($this->db),
            'daily_receipts' => $receipts,
            // Studio handles current-page CSV and print in studio-money.js.
            'can_export_finance' => ($grants['export'] ?? null) === true,
            'currency_position' => settings()->get('currency_position', 'before'),
            'currency_symbol' => settings()->getCurrencySymbol(),
            'patients' => [],
            'clinic_providers' => $clinicId ? $this->getClinicProviders((int) $clinicId) : [],
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
        ];

        $retry = FormRetry::take(session(), 'finance', $this->request->getGet('retry'));
        if ($retry) {
            if (!$this->hasActorPermission('finance', 'create')) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            if (isset($retry['draft']['patient_id'])) {
                $data = $this->incomeRetryChoices((int) $clinicId, $retry) + $data;
            }
        }
        return $this->renderCreation('finance/index', $data, $retry);
    }

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to create a transaction.');
        }

        $income = trim($this->request->getUri()->getRoutePath(), '/') === 'finance/income/create';
        try {
            $retry = FormRetry::take(session(), $income ? 'finance/income/create' : 'finance/create', $this->request->getGet('retry'));
            if (!empty($retry['receipt_return']) && !\App\Services\ReceiptDraft::validReturn($this->db, (int)$clinicId, $retry)) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            if (!$income && FinanceCreateRetry::expiredCredit(session(), $this->request->getGet('retry'))) {
                return $this->expiredCreditHistory();
            }
            if ($income || $this->request->getGet('receipt_return') !== '1') throw $e;
            return redirect()->to(site_url('finance/create?transaction_type=payment'))->with('error', lang('ReceiptHandoff.expired'));
        }
        if (isset($retry['creditRequest'])) {
            FinanceCreateRetry::trackCredit(session(), $this->request->getGet('retry'), null);
            if (!$this->canCheckoutCredit()) throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            $patient = $this->patientModel->where('clinic_id', $clinicId)->find((int)$retry['creditRequest']['patient_id']);
            if (!$patient) throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            FinanceCreateRetry::trackCredit(session(), $retry['languageRetry'], $retry['until']);
            return $this->renderCreation('finance/credit_retry', [
                'scanMismatch'=>!empty($retry['scanMismatch']),
                'patient'=>$patient,
                'title'=>lang('ReceiptLink.creditRetry'),
                'reattach'=>isset($retry['creditRequest']['_check_scan_sha256']),
            ], $retry);
        }
        $input = $retry['draft'] ?? $this->request->getGet();
        if (($input['transaction_type'] ?? null) === 'refund') {
            return $this->refundSource();
        }
        $patientId = $input['patient_id'] ?? null;
        $patientId = is_numeric($patientId) ? (int) $patientId : null;
        $choices = $this->incomeRetryChoices((int) $clinicId, $retry, $patientId);
        $returnTo = $this->resolveTransactionReturnTo(
            $retry ? $retry['return_to'] : $this->request->getGet('return_to'),
            (int) $clinicId,
            $patientId
        );
        if (!$returnTo && $patientId && $this->hasActorPermission('patients', 'view')) {
            $returnTo = 'patient/' . $patientId;
        }
        $selectedChargeLineIds = $this->selectedClinicalChargeLineIds($input);
        if ($selectedChargeLineIds === null) {
            return $this->response->setStatusCode(422)->setBody(esc(lang('Finance.checkoutInvalid')));
        }
        $transactionTypePreset = $this->resolveCreateTransactionTypePreset(
            $input['transaction_type'] ?? null, $patientId, $selectedChargeLineIds, $choices['clinical_charge_lines']
        );

        $data = $choices + [
            'commission_review' => (new \App\Services\ProviderEarnings($this->db))->enabled(),
            'can_checkout_credit' => $this->canCheckoutCredit(),
            'receipt_corrections_enabled' => \App\Services\ReceiptAllocation::correctionsAvailable($this->db),
            'teamEarnings' => $this->teamEarningsAllowed(),
            'incomeRoute' => $income,
            'title' => 'New Financial Transaction',
            'can_initial_receipt' => config('FinanceCheckout')->enabled && $this->hasActorPermission('finance', 'edit'),
            'checkout_request_key' => bin2hex(random_bytes(24)),
            'canAllocateProvider' => $this->teamEarningsAllowed('create'),
            'clinic_providers' => $this->getClinicProviders((int) $clinicId),
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'selected_clinical_charge_line_ids' => $selectedChargeLineIds,
            'transaction_type_preset' => $transactionTypePreset,
            'selected_patient_id' => $patientId,
            'return_to' => $returnTo
        ];

        return $this->renderCreation('finance/create', $data, $retry);
    }

    private function expenseStockReceipt(int $clinicId, mixed $id): ?array
    {
        if ($id === null || $id === '') {
            return null;
        }
        $receipt = is_string($id) && ctype_digit($id) && $this->hasActorPermission('inventory', 'view')
            ? (new \App\Models\InventoryStockMovementModel($this->db))->findReceipt($clinicId, (int) $id)
            : null;
        if ($receipt === null) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        return $receipt;
    }

    private function existingReceiptBillResponse(array $receipt, array $bill)
    {
        if ($this->hasActorPermission('finance', 'view')) {
            $return = 'inventory/' . (int) $receipt['inventory_id'] . '?received=' . (int) $receipt['id'];
            return redirect()->to(workflow_context_url('finance/' . (int) $bill['id'], $return));
        }
        return $this->response->setStatusCode(409)->setBody(lang('Finance.receiptBillExists'));
    }

    private function purchaseItemId(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $id = \App\Services\ClinicSchedulingSettings::positiveInt($value);
        if (!$id || !$this->hasActorPermission('inventory', 'view') || !$this->hasActorPermission('inventory', 'edit')) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        return $id;
    }

    public function createExpense()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to create an expense.');
        }

        $retry = FormRetry::take(session(), 'finance/expenses/create', $this->request->getGet('retry'));
        $receipt = $this->expenseStockReceipt((int) $clinicId, $retry ? $retry['receipt'] : $this->request->getGet('stock_receipt'));
        $data = $this->buildExpenseViewData();
        $item = $this->purchaseItemId($retry ? ($retry['draft']['purchase_item'] ?? null) : $this->request->getGet('purchase_item'));
        if ($item) {
            $row = (new \App\Models\InventoryModel($this->db))->forReview((int) $clinicId, $item);
            if (!$row || $receipt || (!$retry && $row['status'] !== 'active')) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            $links = (new \App\Models\InventorySupplierLinkModel($this->db))->getByInventory((int) $clinicId, $item);
            $data['purchase'] = $row;
            $data['purchase_revision'] = $retry['draft']['purchase_revision'] ?? \App\Services\InventoryItemReview::revision($row, $links);
            $data['expense_category_preset'] = 'inventory_purchase';
            $data['employee_request_key'] = '';
        }
        $employee = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getGet('employee_id'), PHP_INT_MAX);
        if ($retry) {
            $data['selected_supplier_id'] = null;
            $data['return_to'] = \App\Services\DoctorWorkspace::returnTarget($retry['return_to'], 'finance')
                ?? $this->sanitizeInternalReturnTo($retry['return_to'], ['finance', 'finance/payables', 'inventory/suppliers']);
            $selected = $retry['draft']['employee_id'] ?? null;
            if ($selected && !in_array((int) $selected, array_map('intval', array_column($data['employee_options'], 'employee_id')), true)) {
                $retry['errors']['employee_id'] = lang('Finance.employeeSelectionUnavailable');
            }
        } elseif (!$receipt && $this->request->getGet('category') === 'salaries' && $employee) {
            if (empty($data['employee_request_key']) || !in_array($employee, array_map('intval', array_column($data['employee_options'], 'employee_id')), true)) {
                return redirect()->back()->with('error', lang('Finance.employeeSelectionUnavailable'));
            }
            $data['selected_employee'] = $employee;
            $data['return_to'] = \App\Services\DoctorWorkspace::returnTarget($this->request->getGet('return_to'), 'finance') ?? $data['return_to'];
        }
        if ($receipt) {
            $bills = $this->financeModel->stockReceiptBills((int) $clinicId, (int) $receipt['id']);
            if (count($bills) > 1) {
                return $this->response->setStatusCode(409)->setBody(esc(lang('Finance.receiptBillConflict')));
            }
            if ($bills) {
                return $this->existingReceiptBillResponse($receipt, $bills[0]);
            }
            $data['stock_receipt'] = $receipt;
            $data['return_to'] = 'inventory/' . (int) $receipt['inventory_id'] . '?received=' . (int) $receipt['id'];
        }
        return $this->renderCreation('finance/expense_create', $data, $retry);
    }

    public function storeExpense()
    {
        if (!$this->expenseAllowed($this->request->getPost('expense_category'), 'create')) {
            return $this->response->setStatusCode(403);
        }
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $receipt = $this->expenseStockReceipt((int) $clinicId, $this->request->getPost('stock_receipt'));
        $item = $this->purchaseItemId($this->request->getPost('purchase_item'));
        $employee = $this->request->getPost('employee_id');
        $hasEmployee = $employee !== null && $employee !== '';
        $employeeKey = $this->request->getPost('employee_request_key');
        $employees = new \App\Services\FinanceEmployeePayees($this->db);
        if ($hasEmployee && (!$employees->writable() || $receipt || !is_string($employee) || !ctype_digit($employee)
            || (int) $employee <= 0 || !is_string($employeeKey) || $this->request->getPost('expense_category') !== 'salaries'
            || !in_array($this->request->getPost('supplier_id'), ['', null], true))) {
            return $this->retryCreateExpense($receipt, lang('Finance.employeeSelectionUnavailable'));
        }
        $attachmentFile = $this->request->getFile('attachment');
        if ($attachmentFile && $attachmentFile->getError() !== UPLOAD_ERR_NO_FILE) {
            $validation = $attachmentFile->isValid() ? $this->validateFinanceAttachment($attachmentFile) : lang('Finance.expenseSaveFailed');
            if ($validation !== null) {
                return $this->retryCreateExpense($receipt, $validation);
            }
        }
        $receiptFingerprint = null;
        $quick = $this->request->getPost('quick_expense') === '1';
        if ($quick && ($receipt || $hasEmployee || $this->request->getPost('source_modal') !== 'studio_finance_expense')) {
            return $this->retryCreateExpense($receipt, lang('Finance.billPaymentDetailsRequired'));
        }
        if (!$item && ($this->request->getPost('purchase_quantity') !== null || $this->request->getPost('purchase_revision') !== null)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if ($item && ($quick || $receipt || $hasEmployee || $this->request->getPost('expense_category') !== 'inventory_purchase'
            || !\App\Services\FinanceSettlementRequestService::validCreationKey($this->request->getPost('request_key')))) {
            return $this->response->setStatusCode(409)->setBody(esc(lang('Finance.settlementConflictHelp')));
        }
        $ordinary = !$receipt && !$hasEmployee;
        $identified = $ordinary && ($quick || $this->request->getPost('creation_identity') !== null
            || $this->request->getPost('request_key') !== null);
        if (!$ordinary || $identified) {
            $terms = $ordinary ? $this->request->getPost() : $this->settlementInput();
            if ($attachmentFile && $attachmentFile->isValid()) {
                $digest = hash_file('sha256', $attachmentFile->getTempName());
                if ($digest === false) {
                    return $this->retryCreateExpense($receipt, lang('Finance.expenseSaveFailed'));
                }
                $terms['uploaded_files']['attachment'] = [
                    'name' => $attachmentFile->getClientName(),
                    'bytes' => $attachmentFile->getSize(),
                    'sha256' => $digest,
                ];
            }
            if (!$ordinary) {
                $receiptFingerprint = hash('sha256', json_encode($this->settlementRequests()->terms($terms), JSON_THROW_ON_ERROR));
            }
        }
        $transactionStarted = false;
        $commitAttempted = false;
        try {
            if (!$this->isTransactionContextSafe() || $this->resolveActorUserId() <= 0) {
                throw new \RuntimeException('Expense creation requires its own authenticated transaction.');
            }
            $transactionStarted = $this->db->transBegin();
            if (!$transactionStarted) {
                throw new \RuntimeException('Unable to start expense creation transaction.');
            }

            $this->storageService->lockUploadClinic($this->db, (int) $clinicId);
            if ($identified) {
                unset($terms[config('Security')->tokenName], $terms['return_to'], $terms['source_modal']);
                $terms['transaction_type'] = 'expense';
                $terms['creation_identity'] = '1';
                unset($terms['patient_id'], $terms['examination_id'], $terms['employee_request_key']);
                $claim = $this->settlementRequests()->claimCreation((int)$clinicId, $this->resolveActorUserId(), $terms);
                if ($claim['replayed']) {
                    $this->db->transRollback();
                    $target = !$quick && $this->hasActorPermission('finance', 'view') ? 'finance/' . $claim['finance']['id'] : 'finance';
                    return $this->redirectAfterWorkflow($target, ['finance', 'finance/payables', 'inventory/suppliers'])
                        ->with('success', lang('Finance.settlementReplay'));
                }
            }
            $employeeClaim = null;
            if ($hasEmployee) {
                $employeeClaim = $employees->claim((int) $clinicId, $this->resolveActorUserId(), (int) $employee, $employeeKey, $receiptFingerprint);
                if ($employeeClaim['replayed']) {
                    $this->db->transRollback();
                    return $this->redirectAfterWorkflow('finance/' . $employeeClaim['finance_id'], ['finance'])
                        ->with('success', lang('Finance.settlementReplay'));
                }
            }
            if ($receipt) {
                $receiptId = (int) $receipt['id'];
                $movements = new \App\Models\InventoryStockMovementModel($this->db);
                if (!$movements->lockReceipt((int) $clinicId, $receiptId)) {
                    throw new \RuntimeException('Stock receipt is unavailable.');
                }
                $bills = $this->financeModel->stockReceiptBills((int) $clinicId, $receiptId, true);
                if ($bills) {
                    $bill = $bills[0];
                    $proof = \App\Services\FinanceHistoryAudit::creation($this->db, (int) $clinicId, (int) $bill['id']);
                    $metadata = json_decode($proof['metadata'] ?? '', true);
                    $original = $metadata['stock_receipt_request'] ?? [];
                    $exact = count($bills) === 1
                        && (int) ($proof['user_id'] ?? 0) === $this->resolveActorUserId()
                        && ($original['receipt_id'] ?? null) === $receiptId
                        && hash_equals((string) ($original['fingerprint'] ?? ''), $receiptFingerprint);
                    $this->db->transRollback();
                    $transactionStarted = false;
                    return $exact
                        ? $this->existingReceiptBillResponse($receipt, $bill)
                        : $this->response->setStatusCode(409)->setBody(esc(lang('Finance.receiptBillConflict')));
                }
            }

            $rules = [
                'counterparty_name' => ($hasEmployee || $quick || $item ? 'permit_empty' : 'required') . '|max_length[150]',
                'supplier_id' => 'permit_empty|integer',
                'expense_category' => 'required|in_list[' . FinanceModel::EXPENSE_CATEGORY_LIST . ']',
                'amount_original' => 'required|decimal|greater_than[0]',
                'currency' => 'required|in_list[ILS,USD,JOD,EUR,GBP]',
                'payment_method' => 'permit_empty|in_list[cash,card,bank_transfer,check,insurance,other]',
                'payment_status' => 'permit_empty|in_list[pending,partial,paid]',
                'amount_paid' => 'permit_empty|decimal|greater_than_equal_to[0]',
                'discount_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
                'tax_percentage' => 'permit_empty|decimal|greater_than_equal_to[0]|less_than_equal_to[100]',
                'transaction_date' => 'permit_empty|valid_date',
                'paid_date' => 'permit_empty|valid_date',
                'due_date' => 'permit_empty|valid_date',
            ];
            if (!$this->validate($rules)) {
                $this->db->transRollback();
                return $this->retryCreateExpense($receipt, errors: $this->creationErrors());
            }

            $amountOriginal = floatval($this->request->getPost('amount_original'));
            try {
                [$supplierId, $counterpartyName] = $this->resolveExpenseSupplierSelection((int) $clinicId);
            } catch (\RuntimeException $e) {
                $this->db->transRollback();
                return $this->retryCreateExpense($receipt, $e->getMessage());
            }
            if (($receipt || $item) && (!$supplierId || $this->request->getPost('expense_category') === 'salaries')) {
                $this->db->transRollback();
                return $this->retryCreateExpense($receipt, lang('Finance.receiptSupplierRequired'));
            }
            if ($item && str_starts_with($terms['request_key'], 'stockdoc_')) {
                \App\Services\ClinicPurchaseDraft::checkLocked($this->db, (int)$clinicId, (int)$supplierId,
                    $this->request->getPost('description'), $terms['request_key']);
            }
            if ($employeeClaim) {
                $counterpartyName = $employeeClaim['record']['display_name_snapshot'];
            }
            $currency = $this->request->getPost('currency') ?: settings()->get('currency', 'ILS');
            $baseCurrency = (new \App\Services\FinanceBookedCurrency($this->db))->current((int) $clinicId, settings()->get('currency', 'ILS'));
            try {
                if ($quick && $currency !== $baseCurrency) {
                    throw new \DomainException(lang('Finance.quickCurrencyChanged'));
                }
                [$amountOriginal, $exchangeRate, $amount, $discountAmount, $taxPercentage, $taxAmount, $totalAmount]
                    = $this->documentTotals($amountOriginal, $currency === $baseCurrency);
            } catch (\DomainException | \InvalidArgumentException $e) {
                $this->db->transRollback();
                return $this->retryCreateExpense($receipt, $e->getMessage());
            }
            $paymentMethod = $this->request->getPost('payment_method');
            try {
                $expensePaymentState = $this->buildExpensePaymentState($totalAmount, $exchangeRate, quick: $quick);
            } catch (\DomainException $e) {
                $this->db->transRollback();
                return $this->retryCreateExpense($receipt, $e->getMessage());
            }
            $clinicToday = $this->dbClinicToday((int) $clinicId);
            $transactionDate = $this->resolveFinanceTransactionDate(
                $this->normalizePostedDateOnly('transaction_date'),
                $expensePaymentState['paid_date'] ?: $clinicToday
            );

            $financeData = [
                'patient_id' => null,
                'examination_id' => null,
                'transaction_type' => 'expense',
                'amount' => $amount,
                'currency' => $currency,
                'amount_original' => $amountOriginal,
                'exchange_rate' => $exchangeRate,
                'payment_method' => $paymentMethod ?: 'other',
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

            if ($item) {
                $stock = new \App\Services\InventoryStockService($this->db);
                $quantity = $stock::integer($this->request->getPost('purchase_quantity'));
                $cents = \App\Services\InvoiceCorrectionMoney::nonNegative($totalAmount);
                $delivery = $stock->receive((int) $clinicId, $item, $quantity, null,
                    $this->request->getPost('purchase_revision'), $counterpartyName, $baseCurrency, purchaseCents: $cents);
            }
            if ($receipt || $item) {
                $financeData['source_entity_type'] = 'inventory_receive';
                $financeData['source_entity_id'] = (int) ($delivery['movement_id'] ?? $receipt['id']);
            }

            if (!$this->financeModel->insert($financeData)) {
                $this->db->transRollback();
                $transactionStarted = false;
                log_message('error', 'EXPENSE_INSERT_FAILED');
                return $this->retryCreateExpense($receipt, lang('Finance.expenseSaveFailed'));
            }

            $financeId = (int) $this->financeModel->getInsertID();
            if ($employeeClaim) {
                $employees->attach($financeId, $employeeClaim);
            }
            $initialReceiptId = null;
            if (($expensePaymentState['amount_paid'] ?? 0) > 0) {
                $paymentData = [
                    'finance_id' => $financeId,
                    'amount' => (float) $expensePaymentState['amount_paid'],
                    'type' => 'payment',
                    'payment_method' => $financeData['payment_method'],
                    'liquidity_account' => $this->resolveExpenseOutgoingLiquidityAccount((string) $financeData['payment_method']),
                    'payment_date' => $expensePaymentState['paid_date'] ?: $clinicToday,
                    'notes' => 'Initial expense settlement',
                    'created_by' => $this->resolveActorUserId(),
                ];
                if (FinancePaymentModel::supportsExchangeFields($this->db)) {
                    $paymentData['currency'] = $financeData['currency'];
                    $paymentData['amount_original'] = round(((float) $expensePaymentState['amount_paid']) / (float) $financeData['exchange_rate'], 2);
                    $paymentData['exchange_rate'] = $financeData['exchange_rate'];
                }
                if (!$this->financePaymentModel->insert($paymentData)) {
                    $this->db->transRollback();
                    $transactionStarted = false;
                    return $this->retryCreateExpense($receipt, lang('Finance.expenseSaveFailed'));
                }
                $initialReceiptId = $this->insertedReceiptId();
            }

            if ($attachmentFile && $attachmentFile->getError() !== UPLOAD_ERR_NO_FILE) {
                $financeRecord = $this->financeModel->find($financeId) ?: ['id' => $financeId, 'paid_date' => ($expensePaymentState['paid_date'] ?: $clinicToday)];
                $archiveName = $this->generateFinanceArchiveName($financeRecord, (int) $clinicId, 'attachment', $attachmentFile);
                $this->attachmentModel->supersedePrevious($clinicId, 'finance', $financeId, 'attachment');
                $attachment = $this->storageService->storeInTransaction($this->db, $attachmentFile, $clinicId, 'finance', $financeId, 'attachment', [
                    'display_name' => $archiveName,
                ], $undoUpload);
                if (!$attachment) {
                    throw new \RuntimeException('Expense attachment record could not be saved.');
                }
            }
            if (!$this->syncFinanceSettlementStatus($financeId, (int) $clinicId)) {
                throw new \RuntimeException('Unable to synchronize expense settlement.');
            }
            $audit = ['booked_currency' => $baseCurrency, 'receipt_id' => $initialReceiptId]
                + ($initialReceiptId ? FinanceHistoryAudit::initialExpense($paymentData, $baseCurrency, $financeData) : []);
            if ($receipt) {
                $audit['stock_receipt_request'] = ['receipt_id' => $receiptId, 'fingerprint' => $receiptFingerprint];
            }
            if (!$this->activityLogger->logFinanceActivity(
                'create',
                $financeId,
                "New expense of " . settings()->getCurrencySymbol() . number_format($totalAmount, 2) . " recorded for " . ($financeData['counterparty_name'] ?: 'counterparty'),
                $audit
            )) {
                throw new \RuntimeException('Unable to record expense creation audit.');
            }

            if ($this->db->transStatus() === false) {
                $this->rollbackFinanceUpload($undoUpload ?? null);
                $transactionStarted = false;
                return $this->retryCreateExpense($receipt, lang('Finance.expenseSaveFailed'));
            }
            if ($identified) {
                $this->settlementRequests()->completeCreation($claim, $financeId);
            }
            $undoUpload = null;
            $commitAttempted = true;
            if (!$this->commitExpenseCreation()) {
                throw new \RuntimeException('Unable to commit expense creation.');
            }
            $transactionStarted = false;

            if ($receipt && $this->hasActorPermission('finance', 'view')) {
                return redirect()->to(site_url('finance/' . $financeId))->with('success', lang('Finance.recordBillSaved'));
            }
            $profile = $employee ? \App\Services\DoctorWorkspace::returnTarget($this->request->getPost('return_to'), 'finance') : null;
            if ($profile) {
                return $this->redirectAfterWorkflow($profile, [], $profile)->with('success', lang('Finance.salaryExpenseSaved'));
            }
            $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['finance', 'finance/payables', 'inventory/suppliers']);
            return $this->redirectAfterWorkflow($returnTo ?: 'finance/' . $financeId, ['finance', 'finance/payables', 'inventory/suppliers'])
                ->with('success', lang('Studio.noticeExpenseCreated'));
        } catch (\Throwable $e) {
            if ($transactionStarted && (int) $this->db->transDepth > 0) {
                $this->rollbackFinanceUpload($undoUpload ?? null);
            }
            log_message('error', 'Expense create failed: ' . $e::class);
            if ($item && $e instanceof \App\Libraries\RecordChanged) {
                return redirect()->to(site_url('inventory/'.$item))->with('error', lang('Inventory.itemChanged'));
            }
            if ($commitAttempted && $receipt) {
                return $this->retryCreateExpense($receipt, lang('Finance.receiptBillUnconfirmed'));
            }
            if ($hasEmployee && $commitAttempted) {
                return $this->retryCreateExpense($receipt, lang('Finance.employeeBillUnconfirmed'));
            }
            if ($commitAttempted) {
                return $this->retryCreateExpense($receipt, lang('Finance.saveUnconfirmed'));
            }
            if ($e instanceof \App\Services\FinanceSettlementConflict) {
                return $this->response->setStatusCode(409)->setBody(esc(lang('Finance.settlementConflictHelp')));
            }
            if ($e instanceof \DomainException) {
                return $this->retryCreateExpense($receipt, $e->getMessage());
            }
            return $this->retryCreateExpense($receipt, lang('Finance.expenseSaveFailed'));
        }
    }

    private function rollbackFinanceUpload(?\Closure $undo): void
    {
        if ($this->db->transDepth === 1 && $this->db->transRollback() && $undo) {
            $undo();
        }
    }

    protected function commitExpenseCreation(): bool
    {
        return $this->db->transCommit();
    }

    public function employees()
    {
        if (!$this->teamEarningsAllowed('edit')) return $this->response->setStatusCode(403);
        $store = new FinanceEmployeePayees($this->db);
        if (!$store->writable()) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $retry = FormRetry::take(session(), 'finance/employees', $this->request->getGet('retry'));
        $query = $retry['directory'] ?? FinanceEmployeePayees::directoryQuery($this->request->getGet());
        return $this->renderCreation('finance/employees', [
            'title' => lang('Finance.employees'),
            'employeePage' => $store->directoryPage((int) session('active_clinic_id'), $query),
        ], $retry);
    }

    public function createEmployee()
    {
        if (!$this->teamEarningsAllowed('edit')) return $this->response->setStatusCode(403);
        $store = new FinanceEmployeePayees($this->db);
        if (!$store->writable()) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $path = site_url('finance/employees');
        if ($this->request->getPost('intent') === 'search') {
            $term = $this->request->getPost('search');
            if (!is_string($term) || !mb_check_encoding($term, 'UTF-8') || mb_strlen($term) > 150) {
                return redirect()->to($path, 303)->with('error', lang('Finance.employeeSearchInvalid'));
            }
            $term = trim($term);
            return redirect()->to($term === '' ? $path : $path . '?search_ref=' . FinanceEmployeePayees::rememberSearch(session(), $term), 303);
        }
        $query = FinanceEmployeePayees::directoryQuery($this->request->getPost());
        $name = $this->request->getPost('display_name');
        if (!is_string($name) || preg_match('//u', $name) !== 1 || trim($name) === '' || mb_strlen(trim($name)) > 150) {
            return $this->rejectCreation([
                'path' => 'finance/employees',
                'directory' => $query,
                'draft' => FormRetry::fields($this->request, ['display_name']),
                'errors' => ['display_name' => lang('Finance.employeeNameRequired')],
            ]);
        }
        if (!$store->create((int) session('active_clinic_id'), $this->resolveActorUserId(), trim($name))) {
            throw new \RuntimeException('Unable to create employee.');
        }
        return redirect()->to($path . ($query ? '?' . http_build_query($query) : ''))->with('success', lang('Finance.employeeSaved'));
    }

    public function setEmployeeStatus(int $id)
    {
        if (!$this->teamEarningsAllowed('edit')) return $this->response->setStatusCode(403);
        $store = new FinanceEmployeePayees($this->db);
        $active = $this->request->getPost('is_active');
        if (!$store->writable() || !in_array($active, ['0', '1'], true)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $path = site_url('finance/employees');
        if (!StudioContext::matchesSubmission($this->request)) {
            return redirect()->to($path, 303)->with('error', lang('Studio.submissionChanged'));
        }
        $query = FinanceEmployeePayees::directoryQuery($this->request->getPost());
        $return = $path . ($query ? '?' . http_build_query($query) : '');
        try {
            if (!$store->changeStatus((int) session('active_clinic_id'), $id, (int) $active, $this->reviewedRecordRevision())) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
        } catch (RecordChanged) {
            return redirect()->to($return, 303)->with('error', lang('Finance.employeeChanged'));
        }
        return redirect()->to($return, 303)->with('success', lang('Finance.employeeSaved'));
    }

    private function canCheckoutCredit(): bool
    {
        return config('FinanceCheckout')->enabled && \App\Services\ReceiptAllocation::correctionsAvailable($this->db)
            && $this->db->tableExists('finance_checkout_requests') && $this->db->tableExists('finance_settlement_requests')
            && $this->clinicWorkAllowed() && $this->hasActorPermission('finance', 'view')
            && $this->hasActorPermission('finance', 'edit') && $this->hasActorPermission('patients', 'view');
    }

    private function expiredCreditHistory()
    {
        if (!$this->canCheckoutCredit()) throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        return redirect()->to(site_url('finance'), 303)->with('error', lang('ReceiptLink.creditExpired'));
    }

    public function checkoutCredit($id)
    {
        $clinic = (int)session('active_clinic_id');
        $patient = \App\Services\ClinicSchedulingSettings::positiveInt($id);
        $this->response->noCache();
        try {
            if (!$patient || !$this->canCheckoutCredit() || !$this->patientModel->where('clinic_id', $clinic)->find($patient)) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            $receipts = new \App\Services\ReceiptAllocation($this->db);
            $receipts->requireWriteSchema();
            $this->settlementRequests()->requireSchema();
            $unit = (new \App\Services\FinanceBookedCurrency($this->db))->reportingUnit($clinic);
            $sources = $unit ? $receipts->availableSources($clinic, $patient, $unit, $this->dbClinicToday($clinic), true) : [];
        } catch (\App\Services\FinanceSettlementConflict $error) {
            return $this->settlementConflict($error);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $denied) {
            throw $denied;
        } catch (\Throwable) {
            log_message('error', 'Checkout credit unavailable.');
            return $this->response->setStatusCode(503)->setJSON(['success'=>false,
                'error'=>'SETTLEMENT_CONTEXT_UNAVAILABLE', 'message'=>lang('Finance.settlementConflictHelp')]);
        }
        $limit = $receipts::MAX_LEG_COUNT;
        $rows = [];
        foreach (array_slice($sources, 0, $limit, true) as $source=>$row) $rows[] = ['id'=>$source] + $row;
        return $this->response->setJSON(compact('rows', 'unit') + ['limited'=>count($sources) > $limit]);
    }

    public function store()
    {
        $token = $this->request->getPost('credit_retry');
        if ($token !== null) {
            try {
                $retry = FormRetry::take(session(), 'finance/create', $token, false);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $denied) {
                if (!FinanceCreateRetry::expiredCredit(session(), $token)) throw $denied;
                return $this->expiredCreditHistory();
            }
            $original = $retry['creditRequest'] ?? null;
            if ($original) FinanceCreateRetry::trackCredit(session(), $token, null);
            if (!$original || !$this->canCheckoutCredit()) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            $digest = FinanceCreateRetry::scanDigest($this->request->getFile('check_scan'));
            if ($digest === false || $digest !== $original['_check_scan_sha256']) {
                return $this->rejectCreation(['scanMismatch'=>true] + $retry);
            }
            unset($original['_check_scan_sha256']);
            // The session owns all terms. Ignore extra browser fields and re-run store's normal guards.
            $this->retryingCredit = true;
            $this->request->setGlobal('post', $original + ['return_to'=>$retry['return_to'] ?? null]);
        }
        if (!$this->expenseAllowed($this->request->getPost('expense_category'), 'create')) {
            return $this->response->setStatusCode(403);
        }
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $intent = $this->request->getPost('after_payment');
        $distribution = $this->request->getPost('distribution');
        $preview = $this->request->getPost('payment_preview');
        $payment = $this->request->getPost('transaction_type') === 'payment';
        if (!in_array($preview, [null, '1'], true)
            || ($preview && $payment && (!in_array($intent, ['credit', 'distribute'], true)
                || !\App\Services\FinanceSettlementRequestService::validCreationKey($this->request->getPost('request_key'))))
            || !in_array($intent, [null, 'allocate', 'credit', 'distribute'], true)
            || ($intent !== null && !$payment)
            || ($intent === 'distribute' ? !is_array($distribution) || !isset($distribution['rows'])
                || !\App\Services\FinanceSettlementRequestService::validCreationKey($this->request->getPost('request_key'))
                : $distribution !== null)) {
            return $this->retryCreate(lang('ReceiptHandoff.changedSplit'));
        }

        $credit = $this->request->getPost('initial_credit');
        $usingCredit = $credit !== null;
        $rawCheckout = $this->request->getPost('initial_receipt');
        $checkoutRequested = $usingCredit || $rawCheckout === '1';
        if ($usingCredit && (!is_array($credit) || $rawCheckout !== null
            || $this->request->getPost('initial_payment_amount') !== null || ($credit['confirm'] ?? null) !== '1')) {
            return $this->retryCreate(lang('ReceiptLink.creditReviewRequired'));
        }
        if ($rawCheckout !== null && $rawCheckout !== '' && $rawCheckout !== '0' && $rawCheckout !== '1') {
            return $this->response->setStatusCode(422)->setBody(esc(lang('Finance.checkoutInvalid')));
        }
        if ($checkoutRequested && (!config('FinanceCheckout')->enabled || ($usingCredit && !$this->canCheckoutCredit())
            || !$this->permissionService->hasPermission($this->resolveActorUserId(), 'finance', 'edit')
            || $this->request->getPost('transaction_type') !== 'invoice')) {
            return $this->response->setStatusCode(403)->setBody(esc(lang('Finance.checkoutUnavailable')));
        }

        if (!$checkoutRequested && array_key_exists('provider_recovery_pending', $this->request->getPost())) {
            return $this->retryCreate();
        }
        if (!$checkoutRequested && !\App\Services\ProviderAllocationInput::validShape($this->request->getPost())) {
            return $this->retryCreate(lang('Finance.settlementConflictHelp'));
        }
        $selectedChargeLineIds = $this->selectedClinicalChargeLineIds($this->request->getPost());
        if ($selectedChargeLineIds === null) {
            return $this->response->setStatusCode(422)->setBody(esc(lang('Finance.checkoutInvalid')));
        }
        if ($this->request->getPost('transaction_type') === 'invoice' && !$selectedChargeLineIds
            && in_array($this->request->getPost('source_modal'), ['finance_create_reselect', 'patientChargeDrawer_reselect', 'studio_finance_transaction_reselect'], true)) {
            return $this->retryCreate(lang('Finance.chargeSelectionUnavailable'));
        }
        if ($this->request->getPost('transaction_type') === 'refund') {
            return $this->refundSource();
        }
        $usingClinicalChargeLines = $this->request->getPost('transaction_type') === 'invoice' && $selectedChargeLineIds !== [];
        $rules = [
            'patient_id' => 'required|integer',
            'transaction_type' => 'required|in_list[payment,invoice,adjustment]',
            'amount_original' => ($usingClinicalChargeLines ? 'permit_empty' : 'required|decimal|greater_than[0]'),
            'currency' => ($usingClinicalChargeLines ? 'permit_empty|in_list[ILS,USD,JOD,EUR,GBP]' : 'required|in_list[ILS,USD,JOD,EUR,GBP]'),
            'payment_method' => 'required|in_list[cash,card,bank_transfer,check,insurance,other]',
            'service_type' => 'required|in_list[consultation,treatment,medication,procedure,other]',
            'discount_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
            'tax_percentage' => 'permit_empty|decimal|greater_than_equal_to[0]|less_than_equal_to[100]',
            'transaction_date' => 'permit_empty|valid_date',
        ];

        $valid = $this->retryingCredit ? $this->validateData($original, $rules) : $this->validate($rules);
        if (!$valid) {
            return $this->retryCreate(errors: $this->creationErrors());
        }

        $patientId = intval($this->request->getPost('patient_id') ?? 0);
        $examId = intval($this->request->getPost('examination_id') ?? 0);
        $ownershipError = $this->validateOwnedFinanceReferences((int) $clinicId, $patientId ?: null, $examId ?: null);
        if ($ownershipError !== null) {
            return $this->retryCreate($ownershipError);
        }

        $commitAttempted = false;
        $transactionStarted = false;
        $checkoutClaim = null;
        $creationClaim = null;
        $checkoutService = null;
        $committedFinanceId = 0;
        $committedPatientId = null;
        $committedBalanceDue = 0.0;
        $committedTransactionType = '';
        $allocationTarget = null;
        try {
            $payload = $this->request->getPost();
            if ($checkoutRequested || array_key_exists('request_key', $payload) || array_key_exists('creation_identity', $payload)) {
                if (!$this->isTransactionContextSafe() || !$this->db->transBegin()) {
                    throw new \RuntimeException('Unable to start finance creation.');
                }
                $transactionStarted = true;
                $this->storageService->lockUploadClinic($this->db, (int) $clinicId);
                unset($payload[config('Security')->tokenName], $payload['checkout_request_key'], $payload['return_to'], $payload['source_modal']);
                $payload['_check_scan_sha256'] = $this->retryingCredit
                    ? $digest : FinanceCreateRetry::scanDigest($this->request->getFile('check_scan'));
                if ($payload['_check_scan_sha256'] === false) {
                    throw new \RuntimeException('Unable to verify the uploaded check.');
                }
            }
            if ($checkoutRequested) {
                unset($payload['request_key'], $payload['creation_identity']);
                $checkoutService = new \App\Services\FinanceCheckoutRequestService($this->db);
                $checkoutClaim = $checkoutService->claim((int) $clinicId, $this->resolveActorUserId(),
                    (string) ($this->request->getPost('checkout_request_key') ?? ''), $payload, $patientId, $examId ?: null);
                // Parent locks are held; permissions are checked again before any invoice/receipt writes.
                if (!$this->permissionService->hasPermission($this->resolveActorUserId(), 'finance', 'create')
                    || !$this->permissionService->hasPermission($this->resolveActorUserId(), 'finance', 'edit')) {
                    throw new \DomainException(lang('Finance.checkoutUnavailable'));
                }
                if ($checkoutClaim['idempotent']) {
                    $commitAttempted = true;
                    if (!$this->db->transCommit()) { throw new \RuntimeException('Unable to confirm prior checkout.'); }
                    $transactionStarted = false;
                    return $this->redirectAfterFinanceStoreCommit(
                        (int) $clinicId,
                        (int) $checkoutClaim['finance_id'],
                        $patientId > 0 ? $patientId : null,
                        lang($usingCredit ? 'ReceiptLink.creditReplayed' : 'Finance.checkoutAlreadyRecorded')
                    );
                }
                if (!\App\Services\ProviderAllocationInput::validShape($this->request->getPost())) {
                    throw new \DomainException(lang('Finance.checkoutInvalid'));
                }
                $lockedOwnershipError = $this->validateOwnedFinanceReferences((int) $clinicId, $patientId ?: null, $examId ?: null);
                if ($lockedOwnershipError !== null) { throw new \DomainException($lockedOwnershipError); }
            } elseif ($transactionStarted) {
                unset($payload['rendered_context']);
                $creationClaim = $this->settlementRequests()->claimCreation((int) $clinicId, $this->resolveActorUserId(), $payload);
                if ($creationClaim['replayed']) {
                    if (!$this->db->transCommit()) { throw new \RuntimeException('Unable to confirm prior transaction.'); }
                    $transactionStarted = false;
                    return $this->redirectAfterFinanceStoreCommit(
                        (int) $clinicId, (int) $creationClaim['finance']['id'], $patientId, lang('Finance.settlementReplay')
                    );
                }
            }

        $clinicalChargeSelection = ['success' => true, 'rows' => [], 'total' => 0.0, 'currency' => null, 'service_details' => '', 'examination_id' => null];
        if (!$usingClinicalChargeLines && $this->request->getPost('line_prices') !== null) {
            return $this->retryCreate(lang('Finance.chargeSelectionUnavailable'));
        }
        if ($usingClinicalChargeLines) {
            $clinicalChargeSelection = $this->chargeLineService->prepareInvoiceSelection(
                (int) $clinicId, $patientId, $selectedChargeLineIds, $this->request->getPost('line_prices') ?? []
            );
            if (!$clinicalChargeSelection['success']) {
                return $this->retryCreate($clinicalChargeSelection['message']);
            }
            // Completed checkout retries have already returned above. A fresh
            // quote is valid only for the currency the operator reviewed.
            if ($this->request->getPost('currency') !== $clinicalChargeSelection['currency']) {
                return $this->retryCreate(lang('Finance.chargeCurrencyMismatch'));
            }
        }

        $transactionType = $this->request->getPost('transaction_type');
        // Calculate total amount
        $amountOriginal = $usingClinicalChargeLines
            ? (float) $clinicalChargeSelection['total']
            : floatval($this->request->getPost('amount_original'));
        $currency = $usingClinicalChargeLines
            ? (string) $clinicalChargeSelection['currency']
            : ($this->request->getPost('currency') ?: settings()->get('currency', 'ILS'));
        $baseCurrency = settings()->get('currency', 'ILS');
        try {
            [$amountOriginal, $exchangeRate, $amount, $discountAmount, $taxPercentage, $taxAmount, $totalAmount]
                = $this->documentTotals($amountOriginal, $currency === $baseCurrency,
                    $transactionType === 'invoice' ? $clinicalChargeSelection['rows'] : null);
        } catch (\DomainException | \InvalidArgumentException $e) {
            return $this->retryCreate($e->getMessage());
        }
        $dueDate = $this->normalizePostedDateOnly('due_date');
        $paidDate = $checkoutRequested ? null : $this->normalizePostedDateOnly('paid_date');
        $today = $this->dbClinicToday((int) $clinicId);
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
            'examination_id' => $usingClinicalChargeLines
                ? $clinicalChargeSelection['examination_id']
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
            if (!$transactionStarted) {
                $transactionStarted = $this->db->transBegin();
                if ($transactionStarted) {
                    $this->storageService->lockUploadClinic($this->db, (int) $clinicId);
                }
            }
            if (!$transactionStarted) {
                throw new \RuntimeException($transactionType === 'invoice'
                    ? 'Unable to start invoice creation.'
                    : 'Unable to start finance creation.');
            }

            (new \App\Services\FinanceBookedCurrency($this->db))->current((int) $clinicId, $baseCurrency);
            if (filter_var($this->request->getPost('provider_split_enabled'), FILTER_VALIDATE_BOOLEAN)) {
                if (!$this->clinicWorkAllowed() || !$this->teamEarningsAllowed('create')) {
                    throw new \DomainException(lang('Finance.settlementConflictHelp'));
                }
                if ($usingCredit && !(new \App\Services\ProviderEarnings($this->db))->enabled()) {
                    throw new \DomainException(lang('ReceiptLink.creditReviewRequired'));
                }
            }
            if ($this->financeModel->insert($financeData)) {
            $financeId = $this->financeModel->getInsertID();

            $checkFile = $this->request->getFile('check_scan');
            if ($checkFile && $checkFile->isValid() && ($this->request->getPost('payment_method') === 'check')) {
                $validation = $this->validateCheckScan($checkFile);
                if ($validation !== null) {
                    $this->db->transRollback();
                    $transactionStarted = false;
                    return $this->retryCreate($validation);
                }
                $financeRecord = $this->financeModel->find($financeId) ?: ['id' => $financeId, 'paid_date' => $paidDate];
                $archiveName = $this->generateFinanceArchiveName($financeRecord, (int) $clinicId, 'check_scan', $checkFile);
                $this->attachmentModel->supersedePrevious($clinicId, 'finance', $financeId, 'check_scan');
                $this->storageService->storeInTransaction($this->db, $checkFile, $clinicId, 'finance', $financeId, 'check_scan', [
                    'display_name' => $archiveName,
                ], $undoUpload);
            }

            if ($transactionType === 'invoice') {
                if (!$this->syncFinanceSettlementStatus($financeId, session()->get('active_clinic_id'))) {
                    throw new \RuntimeException('Unable to initialize invoice settlement status.');
                }
            }

            if ($checkoutRequested && !$usingCredit) {
                $finance = $this->lockOwnedFinanceRow((int) $clinicId, (int) $financeId);
                $state = $this->financeSettlementService->getLockedSettlementState((int) $clinicId, $finance);
                $settlement = $this->normalizeFinanceSettlementInput($finance, (float) $state['remaining_base'], [
                    'amount_original' => $this->request->getPost('initial_payment_amount'),
                    'currency' => $currency,
                    'exchange_rate' => $exchangeRate,
                    'payment_method' => $financeData['payment_method'],
                    'payment_date' => $this->settlementDate('paid_date'),
                    'notes' => $this->request->getPost('notes'),
                ]);
                $paymentId = $this->recordLockedFinancePayment((int) $clinicId, $finance, $settlement, $this->resolveActorUserId());
                $checkoutService->finalize((int) $clinicId, (int) $checkoutClaim['request_id'], (int) $financeId, $paymentId);
                $balanceDue = $this->financeSettlementService->getLockedSettlementState((int) $clinicId, $finance)['remaining_base'];
            }

            if ($usingClinicalChargeLines && !$this->chargeLineService->markInvoiced(
                (int) $clinicId, $selectedChargeLineIds, (int) $financeId, $clinicalChargeSelection['rows'], $clinicalChargeSelection['changes'] ?? []
            )) {
                $this->rollbackFinanceUpload($undoUpload ?? null);
                $transactionStarted = false;
                return $this->retryCreate(lang('Finance.chargeSelectionUnavailable'));
            }

            // Get patient name for the activity log
            $patient = $this->patientModel->find($financeData['patient_id']);
            $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';

            if ($transactionType === 'payment') {
                $receipts = new \App\Services\ReceiptAllocation($this->db);
                $advance = $receipts->recordAdvance(
                    $this->lockOwnedFinanceRow((int) $clinicId, (int) $financeId), $this->resolveActorUserId(), $baseCurrency, $today
                );
                if ($intent === 'allocate' || $intent === 'distribute') {
                    if (!$advance || filter_var($this->request->getPost('provider_split_enabled'), FILTER_VALIDATE_BOOLEAN)
                        || !\App\Services\ReceiptAllocation::writesEnabled() || !$this->clinicWorkAllowed()
                        || !$this->hasActorPermission('finance', 'view') || !$this->hasActorPermission('finance', 'edit')) {
                        throw new \DomainException(lang('ReceiptHandoff.limited'));
                    }
                    if ($intent === 'allocate') {
                        $allocationTarget = 'finance/' . $financeId . '?' . http_build_query([
                            'correct' => 1, 'receipt_action' => 'apply',
                            'return_to' => $this->resolveTransactionReturnTo($this->request->getPost('return_to'), (int) $clinicId, (int) $financeData['patient_id']),
                        ]) . '#receipt-links';
                    }
                }
            }
            $audit = ['booked_currency' => $baseCurrency];
            if (!empty($clinicalChargeSelection['changes'])) {
                $audit['invoice_prices'] = $clinicalChargeSelection['changes'];
                $audit['invoice_currency'] = $currency;
            }
            if ($transactionType === 'invoice' && $discountAmount > 0) {
                $audit['invoice_discount_amount'] = FinanceWebMoney::amount($discountAmount);
                if ($this->request->getPost('discount_mode') === 'percent') {
                    $audit['invoice_discount_percent'] = FinanceWebMoney::amount($this->request->getPost('discount_amount'));
                }
            }
            $createdAudit = $this->activityLogger->logFinanceActivity(
                'create',
                $financeId,
                "New {$financeData['transaction_type']} of " . settings()->getCurrencySymbol() . number_format($totalAmount, 2) . " created for {$patientName}",
                $audit
            );

            if (!$createdAudit) { throw new \RuntimeException('Unable to audit finance creation.'); }
            // The new invoice needs booking evidence before allocation. Commission uses the resulting balance.
            if ($usingCredit) {
                $change = $checkoutService->finalize((int)$clinicId, (int)$checkoutClaim['request_id'], (int)$financeId, null, $payload);
                $balanceDue = $change['after'];
            }
            $this->upsertProviderPayouts(
                (int) $clinicId,
                (int) $financeId,
                (int) $financeData['patient_id'],
                (float) $totalAmount,
                lockedRows: [], received: round($totalAmount - $balanceDue, 2),
                charges: $usingClinicalChargeLines ? $clinicalChargeSelection['rows'] : []
            );

            if ($intent === 'distribute') {
                $receipts->distributeCreated((int)$clinicId, $this->resolveActorUserId(), (int)$financeId, $distribution);
            }
            if ($creationClaim) {
                $this->settlementRequests()->completeCreation($creationClaim, (int) $financeId,
                    billedExam: $usingClinicalChargeLines ? (int)$financeData['examination_id'] : null);
            }

            if ($this->db->transStatus() === false) {
                $this->rollbackFinanceUpload($undoUpload ?? null);
                $transactionStarted = false;
                return $this->retryCreate(lang('Finance.saveUnconfirmed'));
            }
            $undoUpload = null;
            $commitAttempted = true;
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
                    $this->rollbackFinanceUpload($undoUpload ?? null);
                    $transactionStarted = false;
                }
                // Validation details can echo submitted values. Keep one fixed event
                // for this rejection, including when the transaction type is invalid.
                log_message('error', 'FINANCE_INSERT_FAILED');
                return $this->retryCreate(lang('Finance.saveUnconfirmed'));
            }
        } catch (\Throwable $e) {
            if ($transactionStarted && (int) $this->db->transDepth > 0) {
                $this->rollbackFinanceUpload($undoUpload ?? null);
            }
            if ($usingCredit && ($commitAttempted || !($e instanceof \DomainException))) {
                log_message('error', 'FINANCE_CREDIT_CHECKOUT_UNCONFIRMED');
                if (!$checkoutService || !is_string($this->request->getPost('checkout_request_key'))) {
                    return redirect()->to(site_url('finance'))->with('error', lang('Finance.settlementConflictHelp'));
                }
                // Preserve the exact claim, including consumed sources and now-billed charges.
                $claim = FinanceCreateRetry::creditRequest($payload, $this->request->getPost('checkout_request_key'));
                $claim['return_to'] = $this->transactionReturnOrNull((int) $clinicId, $patientId, $committedFinanceId);
                if ($this->retryingCredit) $claim['until'] = $retry['until'];
                return $this->rejectCreation($claim);
            }
            if ($usingCredit && $checkoutService && !$checkoutClaim) {
                // A conflicting key or unverifiable prior result may already identify an invoice.
                return redirect()->to(site_url('finance'))->with('error', lang('Finance.settlementConflictHelp'));
            }
            if ($e instanceof \App\Services\FinanceSettlementConflict) {
                if ($e->reason === 'RECEIPT_INVALID_AMOUNT') return $this->retryCreate(lang('ReceiptLink.invalidAmount'));
                if ($usingCredit) return $this->retryCreate(lang($e->reason === 'CREDIT_PERIOD_CLOSED'
                    ? 'ReceiptLink.creditPeriodClosed' : 'ReceiptLink.creditReviewRequired'));
                return $this->retryCreate(lang($intent === 'distribute' && $e->reason === 'SETTLEMENT_STALE'
                    ? 'ReceiptHandoff.changedSplit' : 'Finance.settlementConflictHelp'));
            }
            log_message('error', 'FINANCE_CREATE_WITH_SPLIT_FAILED');
            return $this->retryCreate($e instanceof \DomainException ? $e->getMessage()
                : lang($checkoutRequested ? 'Finance.checkoutFailed' : 'Finance.saveUnconfirmed'));
        } finally {
            if ($transactionStarted && (int) $this->db->transDepth > 0) {
                $this->rollbackFinanceUpload($undoUpload ?? null);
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

        // A payment is already saved. Only the separate, reviewed allocation can change invoices.
        if ($allocationTarget !== null) {
            return redirect()->to(site_url($allocationTarget))->with('success', lang('Studio.noticeTransactionCreated'));
        }

        return $this->redirectAfterFinanceStoreCommit(
            (int) $clinicId,
            $committedFinanceId,
            $committedPatientId,
            $usingCredit ? lang('Finance.creditAtIssue', [
                \App\Services\ProviderCurrencySummary::native($credit['used'], $baseCurrency),
                \App\Services\ProviderCurrencySummary::native($committedBalanceDue, $baseCurrency),
            ]) : ($checkoutRequested ? lang('Finance.collectedAtIssue', [
                \App\Services\ProviderCurrencySummary::native($totalAmount, $baseCurrency),
                \App\Services\ProviderCurrencySummary::native($settlement['amount_base'], $baseCurrency)
                    . ($settlement['currency'] === $baseCurrency ? '' : ' ('.\App\Services\ProviderCurrencySummary::native($settlement['amount_original'], $settlement['currency']).')'),
                \App\Services\ProviderCurrencySummary::native($committedBalanceDue, $baseCurrency),
            ]) : lang('Studio.noticeTransactionCreated'))
        );
    }

    // Only an absent field means manual entry. Keep the original request untouched
    // so checkout replay compares the submitted order and duplicate values.
    private function selectedClinicalChargeLineIds(array $input): ?array
    {
        if (!array_key_exists('clinical_charge_line_ids', $input)) {
            return [];
        }
        return ClinicalChargeLineService::selectionIds($input['clinical_charge_line_ids']) ?: null;
    }

    private function currentInvoice(int $clinicId, array $finance, array $payments, string $unit): ?array
    {
        if ($finance['transaction_type'] !== 'invoice' || empty($finance['patient_id'])
            || ($finance['payment_status'] ?? null) === 'cancelled') return null;

        $id = (int) $finance['id'];
        $positions = (new \App\Services\FinanceObligationReadService($this->db))
            ->patientPositions($clinicId, (int) $finance['patient_id'], [$id]);
        return \App\Services\FinanceDocumentSummary::invoicePosition(
            $finance, $positions[$id] ?? null, count($payments), $unit,
            (string) settings()->get('currency', 'ILS'), $this->clinicToday()->format('Y-m-d')
        );
    }

    private function visibleDocument(int $clinicId, $id): array
    {
        $finance = $this->financeModel->visibleDocuments($this->teamEarningsAllowed())
            ->select('finances.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('users', 'users.id = finances.created_by', 'left')
            ->where('finances.clinic_id', $clinicId)
            ->where('finances.id', $id)
            ->first();

        if (!$finance) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Financial transaction not found');
        }
        return $finance;
    }

    private function documentContext(int $clinicId, array $finance): array
    {
        // The original document remains readable while the shared projection declines settlement.
        if (!\App\Services\FinanceWebMoney::conflictingInvoiceTotal($finance)) {
            $finance = $this->financeModel->withInvoiceCorrectionBalances([$finance], $clinicId)[0];
        }
        $patient = !empty($finance['patient_id'])
            ? $this->patientModel->where('clinic_id', $clinicId)->find($finance['patient_id'])
            : null;
        $examination = !empty($finance['examination_id']) && $patient && $this->hasActorPermission('examinations', 'view')
            ? $this->examinationModel->where('clinic_id', $clinicId)->where('patient_id', $patient['id'])->find($finance['examination_id'])
            : null;
        $finance = (new \App\Services\ExpenseCorrection($this->db))->withSettlementSources($clinicId, [$finance])[0];
        return [$finance, $patient, $examination];
    }

    private function documentAttachment(int $clinicId, array $finance, ?array $patient, string $purpose = 'check_scan'): ?array
    {
        $invalidPatient = !empty($finance['patient_id']) && (!$patient || (int) $patient['id'] !== (int) $finance['patient_id']
            || (int) $patient['clinic_id'] !== $clinicId || $patient['deleted_at'] !== null);
        if ($clinicId <= 0 || (int) $finance['clinic_id'] !== $clinicId || $finance['deleted_at'] !== null
            || $invalidPatient || !$this->hasActorPermission('finance', 'view')) {
            return null;
        }
        return $this->attachmentModel->where('clinic_id', $clinicId)
            ->where('entity_type', 'finance')->where('entity_id', $finance['id'])
            ->where('purpose', $purpose)->orderBy('id', 'DESC')->first();
    }

    public function receiptDraft()
    {
        $clinic = (int)session('active_clinic_id');
        if (!$clinic || !$this->hasActorPermission('finance','view') || !$this->hasActorPermission('finance','create')
            || !$this->hasActorPermission('finance','edit') || !StudioContext::matchesSubmission($this->request)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        return $this->response->noCache()->setJSON((new \App\Services\ReceiptDraft($this->db))->issue($clinic, $this->request, session()));
    }

    public function receiptLink($id)
    {
        return $this->handleReceiptLink($id);
    }

    private function expensePreview(string $scope, mixed $token): ?array
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) return null;
        $plan = session()->getTempdata($scope.$token);
        return ($plan['expires'] ?? 0) > time() ? $plan : null;
    }

    public function expenseCorrection($id)
    {
        $clinic = (int)session('active_clinic_id');
        $actor = $this->resolveActorUserId();
        $post = $this->request->getPost();
        $service = new \App\Services\ExpenseCorrection($this->db);
        if (($post['rendered_clinic_id'] ?? null)!==(string)$clinic || !StudioContext::matchesSubmission($this->request)
            || !$service->allowed($clinic,$actor,$this->visibleDocument($clinic,$id))) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $scope = $this->receiptReviewScope($clinic,$actor,(int)$id).'expense';
        $target = site_url('finance/'.(int)$id).'?expense_review=';
        try {
            if (isset($post['confirm']) || isset($post['cancel'])) {
                $token = $post['preview'] ?? null;
                $plan = $this->expensePreview($scope, $token);
                if (!$plan) return redirect()->to($target.'expired#expense-correction');
                if (!is_string($post['confirm'] ?? null) || !hash_equals($plan['revision'],$post['confirm'])) {
                    throw new \DomainException();
                }
                if (!isset($plan['outcome'])) {
                    $cancel = isset($post['cancel']);
                    if (!$cancel) $service->review($clinic,$actor,(int)$id,$plan['input'],$plan['revision']);
                    // Retain only this tab's outcome. A retry can never execute the discarded plan.
                    session()->setTempdata($scope.$token, [
                        'outcome'=>$cancel ? 'cancelled' : ($plan['after'] ? 'saved' : 'reversed'),
                        'revision'=>$plan['revision'], 'expires'=>$plan['expires'],
                    ], max(1, $plan['expires'] - time()));
                }
                return redirect()->to($target.$token.'#expense-correction');
            }
            $input = [];
            foreach (['operation','receipt','method','account','amount','day','reason'] as $field) {
                $input[$field] = is_string($post[$field] ?? null) ? $post[$field] : '';
            }
            $plan = $service->review($clinic,$actor,(int)$id,$input);
            $token = bin2hex(random_bytes(16));
            session()->setTempdata($scope.$token, $plan + ['expires'=>time()+900], 900);
            return redirect()->to($target.$token.'#expense-correction');
        } catch (\Throwable $e) {
            if (!$e instanceof \DomainException) log_message('error','Expense review failed for {id}', ['id'=>(int)$id]);
            return redirect()->to($target.'changed#expense-correction');
        }
    }

    public function confirmBookingEvidence($id)
    {
        $clinic = (int)session('active_clinic_id');
        $actor = $this->resolveActorUserId();
        $input = $this->request->getPost();
        $review = new \App\Services\BookingEvidence($this->db);
        if (($input['rendered_clinic_id'] ?? null) !== (string)$clinic || !StudioContext::matchesSubmission($this->request)
            || !$review->authorized($clinic, $actor)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $document = $this->visibleDocument($clinic, $id);
        $scope = $this->receiptReviewScope($clinic, $actor, (int)$id).'evidence';
        $success = false;
        try {
            $review->confirm($clinic, $actor, (int)$id,
                is_string($input['revision'] ?? null) ? $input['revision'] : '',
                is_string($input['reason'] ?? null) ? $input['reason'] : '');
            $success = true;
        } catch (\DomainException $e) {
            // A refresh must re-evaluate the evidence and current authority.
        } catch (\Throwable $e) {
            log_message('error', 'Booking evidence confirmation unavailable for document {id}', ['id'=>(int)$id]);
        }
        $receipt = \App\Services\ClinicSchedulingSettings::positiveInt($input['correct_receipt'] ?? null, PHP_INT_MAX);
        $params = ['return_to'=>$this->transactionReturnOrNull($clinic, (int)($document['patient_id'] ?? 0), (int)$id),
            'correct_receipt'=>$receipt];
        $url = site_url('finance/'.(int)$id);
        if ($query = http_build_query(array_filter($params))) $url .= '?'.$query;
        return redirect()->to($url.($success && $receipt ? '#receipt-'.$receipt : '#currency-review'))
            ->with($scope, $success ? 'evidenceSaved' : 'evidenceChanged');
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $finance = $this->visibleDocument((int)$clinicId, $id);
        $salaryTag = $this->request->getGet('salary_group');
        if ($salaryTag !== null && (!is_string($salaryTag)
            || strtolower(trim((string) ($finance['expense_category'] ?? ''))) !== 'salaries'
            || !hash_equals(FinanceStatementReadService::salaryTag((int) $clinicId, (string) $finance['counterparty_name']), $salaryTag)
            || !(new FinanceStatementReadService($this->db))->accounts((int) $clinicId, 'salary', '', (int) $id))) {
            return $this->reselectSalary();
        }

        $receiptSource = $finance;
        [$finance, $patient, $examination] = $this->documentContext((int)$clinicId, $finance);
        $supplier = !empty($finance['supplier_id'])
            ? $this->supplierModel->where('clinic_id', $clinicId)->find((int) $finance['supplier_id'])
            : null;
        $payments = [];
        $bookedUnit = $this->editBaseCurrency((int) $clinicId, $finance);
        $providerPayouts = $this->teamEarningsAllowed()
            ? $this->providerPayoutModel->getFinanceDetailRows((int)$clinicId, (int)$id) : [];
        $providerPayoutSummary = \App\Services\ProviderCurrencySummary::summarize($providerPayouts, invoiceDetail:true);
        $paymentsByPayout = [];
        if ($providerPayouts !== []) {
            $payoutPayments = $this->providerPayoutPaymentModel
                ->where('clinic_id', $clinicId)
                ->whereIn('provider_payout_id', array_column($providerPayouts, 'id'))
                ->orderBy('paid_date', 'DESC')
                ->orderBy('id', 'DESC')
                ->findAll();
            foreach ($payoutPayments as $payment) {
                $paymentsByPayout[$payment['provider_payout_id']][] = $payment;
            }
        }
        $differences = new \App\Services\ProviderDifference($this->db);
        foreach ($providerPayouts as &$providerPayout) {
            $providerPayout['reviewLink'] = $differences->reviewLink((int)$clinicId, $this->resolveActorUserId(), $providerPayout);
        }
        unset($providerPayout);

        if (in_array($finance['transaction_type'] ?? '', ['invoice', 'expense', 'payment'], true)) {
            $payments = (new \App\Services\MoneyTrailService($this->db))->documentPayments((int)$clinicId, (int)$finance['id']);
        }
        $billedClinicalChargeLines = $this->chargeLineService->getRowsForFinance((int) $clinicId, (int) $finance['id']);
        $sourceReviewRequired = $this->reviewInvoiceSource($finance, $examination, $billedClinicalChargeLines);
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
            $billedInventoryUsageRows = \App\Models\InventoryUsageModel::attachCostUnit(
                $this->db->table('inventory_usage iu')
                    ->select('iu.*, t.treatment_id AS treatment_number, t.treatment_name, cogs.id AS finance_entry_id, cogs.transaction_id AS finance_transaction_id')
                    ->join('treatments t', 't.id = iu.treatment_id AND t.clinic_id = iu.clinic_id', 'left'),
                $this->db->escapeIdentifiers($this->db->prefixTable('finances')),
                $this->db->fieldExists('deleted_at', 'finances')
            )
                ->where('iu.clinic_id', (int) $clinicId)
                ->whereIn('iu.treatment_id', $billedTreatmentIds)
                ->orderBy('iu.usage_date', 'DESC')
                ->orderBy('iu.id', 'DESC')
                ->get()
                ->getResultArray();
        }

        $notice = session()->getFlashdata('settlement_' . $clinicId . '_' . $finance['id']);
        $reviewPayments = $this->request->getGet('review') === 'payments';
        $origin = $this->request->getGet('return_to');
        $returnTo = $this->sanitizeInternalReturnTo(
            is_string($origin) && !str_starts_with(trim($origin), '//') ? $origin : null,
            ['patient', 'patients', 'finance', 'inventory/suppliers']
        );
        $patientOrigin = null;
        if ($returnTo && preg_match('#^patients?/#', $returnTo)) {
            if ($patient && $this->hasActorPermission('patients', 'view')
                && \App\Libraries\PatientHistoryReturn::isDestination((int) $patient['id'], $returnTo)) {
                $patientOrigin = $returnTo;
            } else {
                $returnTo = 'finance';
            }
        }
        $receiptPanel = $this->buildReceiptPanel((int) $clinicId, $finance, $patient, $bookedUnit, $returnTo, $payments);
        $editMode = \App\Services\ReceiptAllocation::editMode($finance['transaction_type'], !empty($receiptPanel['history']));
        if (($finance['transaction_type'] ?? '') === 'payment' && $examination
            && ($receiptPanel['restricted_reason'] ?? '') === 'reasonClinicalLink') {
            $receiptPanel['clinical_source_url'] = workflow_context_url(
                'examination/' . (int) $examination['id'],
                $returnTo
            );
        }
        if (($receiptPanel['restricted_reason'] ?? '') === 'reasonContractLink' && $patient
            && !empty($finance['source_entity_id']) && $this->hasActorPermission('patients', 'view')
            && !empty($this->planGuard->patientDocumentOptions((int) $clinicId)['contracts'])) {
            $contract = (new \App\Models\TreatmentContractModel($this->db))->select('id')
                ->where('clinic_id', $clinicId)->where('patient_id', $patient['id'])->find((int) $finance['source_entity_id']);
            if ($contract) {
                $receiptPanel['contract_url'] = workflow_context_url('contracts/' . (int) $contract['id'], $patientOrigin ?? '');
            }
        }
        if ($providerPayouts && ($receiptPanel['restricted_reason'] ?? '') === 'reasonProviderPayout') {
            $receiptPanel['payout_link'] = true;
        }
        $selectedReceiptParam = $this->request->getGet('correct_receipt');
        $selectedReceiptId = ($finance['transaction_type'] ?? '') === 'invoice'
            ? (\App\Services\ClinicSchedulingSettings::positiveInt($selectedReceiptParam, PHP_INT_MAX) ?? 0) : 0;
        $currentInvoice = $this->currentInvoice((int) $clinicId, $finance, $payments, $bookedUnit);
        $reversalIssues = $reversible = [];
        $refundableCash = null;
        if ($payments && $finance['transaction_type'] === 'invoice') {
            try {
                $refundableCash = $this->refundableInvoiceCash((int) $clinicId, $finance, false);
            } catch (\DomainException $e) {
                // An unverified legacy capacity is unavailable, never inferred as cash or zero.
                log_message('warning', 'Finance display: refundable capacity requires reconciliation.');
            }
            $receiptPreview = FinancePaymentModel::receiptReversalPreview($payments, (float) $refundableCash);
            $reversible = $receiptPreview['reversible'];
            $compatible = (new \App\Services\FinanceBookedCurrency($this->db))->compatibleActions(
                (int) $clinicId, [$finance], (string) settings()->get('currency', 'ILS'), [(int) $finance['id'] => $payments]
            );
            $supportsFx = FinancePaymentModel::supportsExchangeFields($this->db);
            $allowedCurrencies = $this->getFinanceCurrencyOptions();
            foreach ($payments as $pRow) {
                $pid = (int) ($pRow['id'] ?? 0);
                if ($pid <= 0 || ($pRow['type'] ?? '') !== 'payment') {
                    continue;
                }
                $issue = FinancePaymentModel::reversalEvidenceIssue(
                    $pRow, $supportsFx, $allowedCurrencies, $this->financeTreasuryService, $bookedUnit,
                    !empty($compatible[$finance['id']])
                );
                if (($finance['payment_status'] ?? '') === 'cancelled') {
                    $issue = 'reasonCancelled';
                } elseif (!$issue && ($currentInvoice['status'] ?? 'unknown') === 'unknown') {
                    $issue = 'invoiceBalanceUnavailableReason';
                }
                if ($issue !== null) {
                    $reversalIssues[$pid] = $issue;
                    unset($reversible[$pid]);
                }
            }
        }
        $actor = $this->resolveActorUserId();
        $voidable = ReceiptReplacement::voidablePayments($this->db, (int) $clinicId, $actor, $payments, $reversible);
        $correctable = [];
        if ($voidable && $patient && $this->clinicWorkAllowed() && $this->hasActorPermission('finance', 'edit')
            && $this->hasActorPermission('finance', 'create') && $this->hasActorPermission('patients', 'view')
            && ReceiptAllocation::correctionsAvailable($this->db)) {
            foreach ($payments as $payment) {
                $pid = (int) $payment['id'];
                if (isset($voidable[$pid]) && InvoicePaymentCorrection::eligible($payment, $voidable[$pid]['amount'], $bookedUnit)) {
                    $correctable[$pid] = $payment;
                }
            }
        }
        $corrected = null;
        if ($selectedReceiptId && isset($receiptPreview['fully_voided'][$selectedReceiptId])) {
            $corrected = InvoicePaymentCorrection::replacement($this->db, (int) $clinicId, (int) $id, $selectedReceiptId);
        }
        $canEditTeamFinance = ($providerPayouts || strtolower(trim((string)($finance['expense_category'] ?? ''))) === 'salaries')
            && $this->canEditTeamFinance();
        $evidence = [];
        $actor = $this->resolveActorUserId();
        $evidenceNotice = session()->getFlashdata($this->receiptReviewScope((int)$clinicId, $actor, (int)$id).'evidence');
        $needsEvidence = !in_array($bookedUnit, \App\Services\FinanceBookedCurrency::UNITS, true)
            || ($receiptPanel['restricted_reason'] ?? '') === 'reasonCurrencyUnverified'
            || array_filter($payments, static fn($row) => !in_array($row['booked_unit'] ?? null, \App\Services\FinanceBookedCurrency::UNITS, true));
        if ($needsEvidence && in_array($finance['transaction_type'], ['invoice','payment','expense'], true)) {
            $review = new \App\Services\BookingEvidence($this->db);
            if ($review->authorized((int)$clinicId, $actor)) {
                $evidence = ['manager'=>true];
                try {
                    $proposal = $review->preview((int)$clinicId, $actor, (int)$id);
                    if (($proposal['decision'] ?? '') === 'inferable') {
                        $first = min([...$proposal['days'], $this->dbClinicToday((int)$clinicId)]);
                        if ((new \App\Services\FinancePeriod($this->db))->isClosed((int)$clinicId, $first)) {
                            $proposal['decision'] = 'closed';
                        }
                    }
                    $evidence += $proposal;
                } catch (\Throwable $e) {
                    log_message('warning', 'Booking evidence review unavailable for document {id}', ['id'=>(int)$id]);
                }
            }
        }
        $expenseReview = [];
        $correction = new \App\Services\ExpenseCorrection($this->db);
        if ($payments && !$sourceReviewRequired && !$needsEvidence
            && $correction->allowed((int)$clinicId,$actor,$finance)) {
            $scope = $this->receiptReviewScope((int)$clinicId,$actor,(int)$id).'expense';
            $this->response->noCache();
            $token = $this->request->getGet('expense_review');
            $plan = $this->expensePreview($scope, $token);
            $expenseNotice = $plan['outcome'] ?? ($token !== null && !$plan ? ($token === 'changed' ? 'changed' : 'expired') : null);
            if ($expenseNotice) $plan = null;
            $history = $correction->history((int)$clinicId,(int)$id);
            $expenseReview = ['items'=>\App\Services\ExpenseCorrection::candidates($payments),
                'operators'=>ReceiptReplacement::collectors($this->db,(int)$clinicId,[(int)$id])[(int)$id] ?? [],
                'notice'=>$expenseNotice,'plan'=>$plan,'token'=>$token,'history'=>$history];
        }
        $data = [
            'expenseReview'=>$expenseReview,
            'bookingEvidence'=>$evidence, 'evidenceNotice'=>$evidenceNotice, 'needsEvidence'=>(bool)$needsEvidence,
            'title' => 'Financial Transaction Details - ' . $finance['transaction_id'],
            'receipt_panel' => $receiptPanel,
            'edit_mode' => $editMode,
            'selected_receipt_id' => $selectedReceiptId,
            'salaryGroup' => $salaryTag,
            'clinic_today' => $this->clinicToday()->format('Y-m-d'),
            'finance' => $finance,
            'patient' => $patient,
            'supplier' => $supplier,
            'stock_receipt' => ($finance['source_entity_type'] ?? '') === 'inventory_receive' && $this->hasActorPermission('inventory', 'view')
                ? (new \App\Models\InventoryStockMovementModel($this->db))->findReceipt((int) $clinicId, (int) $finance['source_entity_id'])
                : null,
            'examination' => $examination,
            'payments' => $payments,
            'refundable_cash' => $refundableCash,
            'can_reverse' => $reversible && $this->clinicWorkAllowed() && $this->hasActorPermission('finance', 'edit'),
            'reversible' => $reversible,
            'voidable'=>$voidable, 'correctable'=>$correctable, 'corrected'=>$corrected,
            'can_backdate_correction'=>$correctable && ReceiptReplacement::mayCorrectOthers($this->permissionService, $actor),
            'fully_voided_receipts' => $receiptPreview['fully_voided'] ?? [],
            'reversal_issues' => $reversalIssues,
            'settlementNotice' => $notice,
            'settlementReview' => session('studio_settlement_reviews') && $this->hasActorPermission('finance', 'edit')
                ? \App\Libraries\SettlementReview::history($this->settlementRequests(), (int) $clinicId,
                    $this->resolveActorUserId(), (int) $id, $payments, null, $reviewPayments)
                : [],
            'sourceReviewRequired' => $sourceReviewRequired,
            'chargeReview' => $sourceReviewRequired
                ? $this->chargeReviewTargets((int)$clinicId, $finance, $billedClinicalChargeLines, $bookedUnit) : [],
            'billed_clinical_charge_lines' => $billedClinicalChargeLines,
            'billed_inventory_usage_rows' => $billedInventoryUsageRows,
            'canEditTeamFinance' => $canEditTeamFinance,
            'provider_payouts' => $providerPayouts,
            'provider_payout_summary' => $providerPayoutSummary,
            'provider_payout_payment_history' => $paymentsByPayout,
            'expense_payable' => $finance['transaction_type'] === 'expense' && !empty(
                (new \App\Services\FinanceObligationReadService($this->db))->payableActions((int) $clinicId, [$finance['id']], $canEditTeamFinance)[$finance['id']]
            ),
            'booked_unit' => $bookedUnit,
            'currentInvoice' => $currentInvoice,
            'receipt_balances' => (new \App\Services\InvoiceReceiptHistory($this->db))
                ->balances((int) $clinicId, $finance, $payments, $bookedUnit),
            'base_currency' => settings()->get('currency', 'ILS'),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'supports_payment_exchange_fields' => FinancePaymentModel::supportsExchangeFields($this->db),
            'check_attachment' => $this->documentAttachment((int) $clinicId, $finance, $patient),
            'finance_attachment' => $this->documentAttachment((int) $clinicId, $finance, $patient, 'attachment'),
            'return_to' => $receiptPanel['patient_ledger_return'] ?? $returnTo
        ];

        if ($this->request->getGet('receipt_draft') !== null && $this->hasActorPermission('finance','create')
            && $this->hasActorPermission('finance','edit') && $this->hasActorPermission('finance','view')) {
            $this->response->noCache();
            $data['receiptDraft'] = \App\Services\ReceiptDraft::take(session(), $receiptSource, $this->request->getGet('receipt_draft'));
        }
        if ($finance['transaction_type'] === 'invoice' && !empty($currentInvoice['eligible'])
            && !$notice && !$reviewPayments && !$data['settlementReview'] && $this->hasActorPermission('finance', 'edit')) {
            $data['creditOffer'] = (new \App\Services\ReceiptAllocation($this->db))->creditOffer(
                (int)$clinicId, (int)$finance['patient_id'], [(int)$id]);
        }
        $data['expense_category_options'] = $this->getExpenseCategoryOptions($this->teamEarningsAllowed());
        return $this->view('finance/show', $data);
    }

    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to edit transactions.');
        }

        $finance = $this->visibleDocument((int)$clinicId, $id);
        // S4-02f: Enforce clinic ownership
        if ($finance['clinic_id'] != $clinicId || !$this->expenseAllowed($finance['expense_category'] ?? null)) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Financial transaction not found in current clinic');
        }

        $patient = !empty($finance['patient_id']) ? $this->patientModel->where('clinic_id', $clinicId)->find($finance['patient_id']) : null;
        $needsReview = (new \App\Services\MoneyTrailService($this->db))->documentNeedsReview($finance);
        if ($needsReview && $finance['transaction_type'] !== 'invoice') {
            return redirect()->to(base_url('finance/'.(int)$id))->with('error', lang('Finance.sourceReviewRequired'));
        }
        if (($finance['transaction_type'] ?? '') === 'expense') {
            return $this->editExpense($finance, $patient);
        }

        $this->response->setHeader('Cache-Control', 'private, no-store');
        $path = 'finance/' . (int) $finance['id'] . '/edit';
        $retry = FormRetry::take(session(), $path, $this->request->getGet('retry'), review:
            static fn(array $retry) => FinanceEditRetry::review($retry, $finance));
        $return = $retry ? ($retry['return_to'] ?? null) : $this->request->getGet('return_to');
        $paymentEditLock = \App\Services\ReceiptAllocation::directEditLockReason($this->db, (int) $clinicId, $finance);
        $allocations = $paymentEditLock === null && $this->teamEarningsAllowed('edit')
            ? $this->providerPayoutModel->getRowsByFinanceId((int) $clinicId, (int) $id) : [];
        $examination = !empty($finance['examination_id']) && $patient && $this->hasActorPermission('examinations', 'view')
            ? $this->examinationModel->where('clinic_id', $clinicId)->where('patient_id', $patient['id'])->find($finance['examination_id'])
            : null;
        if (isset($retry['message'])) {
            $retry['error'] = lang($retry['message']);
        }

        $data = [
            'title' => lang($finance['transaction_type'] === 'invoice' ? 'Finance.internalNote' : 'Finance.editTransaction') . ' - ' . $finance['transaction_id'],
            'finance' => $finance,
            'patients' => $patient ? [$patient] : [],
            'examinations' => $examination ? [$examination] : [],
            'teamEarnings' => $this->teamEarningsAllowed(),
            'canAllocateProvider' => $this->teamEarningsAllowed('edit'),
            'clinic_providers' => $paymentEditLock === null ? $this->getClinicProviders((int) $clinicId) : [],
            'directDraft' => $retry['draft'] ?? [],
            'directRetry' => $retry,
            'languageRetry' => $retry['languageRetry'] ?? null,
            'languageRetryPath' => $path,
            'provider_payouts' => $allocations,
            'base_currency' => $this->editBaseCurrency((int) $clinicId, $finance),
            'currency_options' => $this->getFinanceCurrencyOptions(),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'check_outgoing_liquidity_options' => $this->getCheckOutgoingLiquidityOptions(),
            'check_attachment' => $paymentEditLock === null ? $this->documentAttachment((int) $clinicId, $finance, $patient) : null,
            'payment_edit_lock' => $paymentEditLock,
            'return_to' => $this->sanitizeInternalReturnTo(is_string($return) ? $return : null, ['patient', 'patients', 'finance'])
        ];

        // Retry identity and note-only writes always use the original document.
        if ($needsReview) {
            $data['finance'] = \App\Services\MoneyTrailService::concealDocument($finance);
            $data['examinations'] = [];
        }
        return FormRetry::render(session(), $retry, fn() => $this->view('finance/edit', $data));
    }

    private function renderCreation(string $view, array $data, ?array $retry): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $data['financeRetry'] = $retry;
        $data['languageRetry'] = $retry['languageRetry'] ?? null;
        return FormRetry::render(session(), $retry, fn() => $this->view($view, $data));
    }

    private function incomeRetryChoices(int $clinic, ?array &$retry, ?int $patientId = null): array
    {
        $patientId ??= (int) ($retry['draft']['patient_id'] ?? 0);
        $patient = $patientId ? $this->patientModel->where('clinic_id', $clinic)->find($patientId) : null;
        if ($patientId && !$patient) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $exam = $retry['draft']['examination_id'] ?? null;
        if ($exam && ($this->validateOwnedFinanceReferences($clinic, $patientId, (int) $exam)
            || \App\Services\ExaminationError::blocked($this->db, $clinic, (int)$exam, false))) {
            unset($retry['draft']['examination_id']);
            $retry['errors']['examination_id'] = lang('Finance.selectExaminationOptional');
        }
        return [
            'patients' => $patient ? [$patient] : [],
            'examinations' => [],
            'clinical_charge_lines' => $patient ? $this->chargeLineService->getInvoiceableForPatient($clinic, $patientId) : [],
        ];
    }

    // Keep field names, never interpolated validator messages or submitted values.
    // Resolve the instructions in the language selected when the form reopens.
    private function creationErrors(): array
    {
        $errors = [];
        foreach (array_keys($this->validator->getErrors()) as $field) {
            $errors[$field] = 'Finance.creationFields.' . $field;
        }
        return $errors;
    }

    private function rejectCreation(array $retry, ?string $upload = null)
    {
        $path = $retry['path'];
        if ($upload) {
            $file = $this->request->getFile($upload);
            $retry['reattach'] = $file && $file->getError() !== UPLOAD_ERR_NO_FILE;
        }
        $destination = $path;
        $query = isset($retry['receipt']) ? ['stock_receipt' => $retry['receipt']] : [];
        if (str_starts_with($path, 'patient/')) {
            $destination = dirname($path);
            $return = $retry['return_to'] ?? '';
            if (\App\Libraries\PatientHistoryReturn::isDestination((int) $retry['draft']['patient_id'], $return)) {
                parse_str((string) parse_url($return, PHP_URL_QUERY), $query);
            } elseif (str_starts_with($return, $destination . '?tab=finances&')) {
                // Never copy a private ledger search into a new URL.
                $query['tab'] = 'finances';
            }
        }
        if (isset($retry['creditRequest'])) {
            $until = $retry['until'] ?? time() + FormRetry::TTL;
            if ($until <= time()) return $this->expiredCreditHistory();
            $query['retry'] = FormRetry::issue(session(), $path, $retry, $until);
            FinanceCreateRetry::trackCredit(session(), $query['retry'], $until);
        } else {
            $query['retry'] = FormRetry::issue(session(), $path, $retry);
        }
        return redirect()->to(site_url($destination) . '?' . http_build_query($query));
    }

    private function retryCreateExpense(?array $receipt, ?string $error = null, array $errors = [])
    {
        $retry = FinanceCreateRetry::expense($this->request, $receipt);
        $return = $this->request->getPost('return_to');
        $return_to = \App\Services\DoctorWorkspace::returnTarget($return, 'finance')
            ?? $this->sanitizeInternalReturnTo(is_string($return) ? $return : null, ['finance', 'finance/payables', 'inventory/suppliers']);
        return $this->rejectCreation($retry + compact('error', 'errors', 'return_to'), 'attachment');
    }

    private function retryCreate(?string $error = null, array $errors = [])
    {
        $clinic = (int) session('active_clinic_id');
        if ($this->retryingCredit) {
            // A failed replay cannot be turned into a second, ordinary invoice.
            return redirect()->to(site_url('finance'))->with('error', lang('Finance.settlementConflictHelp'));
        }
        $retry = FinanceCreateRetry::income($this->request, $clinic, $this->resolveActorUserId());
        if (array_key_exists('provider_recovery_pending', $this->request->getPost())) {
            $error = lang('Finance.providerRecovery');
        }
        $patient = (int) $retry['draft']['patient_id'];
        if (str_starts_with($retry['path'], 'patient/') && isset($retry['draft']['examination_id'])
            && ($this->validateOwnedFinanceReferences($clinic, $patient, (int) $retry['draft']['examination_id'])
                || \App\Services\ExaminationError::blocked($this->db, $clinic, (int)$retry['draft']['examination_id'], false))) {
            unset($retry['draft']['examination_id']);
            $errors['examination_id'] = lang('Finance.selectExaminationOptional');
        }
        // Keep navigation separate from the draft. Full-page targets are rechecked on GET.
        $return = $this->request->getPost('return_to');
        $return_to = $this->sanitizeInternalReturnTo(is_string($return) ? $return : null,
            ['patient', 'patients', 'finance', 'examination', 'examinations', 'treatment', 'treatments', 'appointment', 'appointments']);
        return $this->rejectCreation($retry + compact('error', 'errors', 'return_to'), 'check_scan');
    }

    private function retryTransfer(array $errors)
    {
        return $this->rejectCreation([
            'path' => 'finance/transfers',
            'draft' => FormRetry::fields($this->request, [
                'from_account', 'to_account', 'amount', 'transfer_date', 'transfer_type', 'notes', 'request_key', 'expected_currency',
            ]),
            'errors' => $errors,
        ]);
    }

    private function retryDirectEdit(array $finance, ?string $message, array $errors = [])
    {
        $path = 'finance/' . (int) $finance['id'] . '/edit';
        if ($message === 'Finance.saveUnconfirmed') {
            // A previous language handoff could otherwise reopen the same unconfirmed payment or note.
            FormRetry::discard(session(), $path);
        }
        $return = $this->request->getPost('return_to');
        $retry = FinanceEditRetry::rejected($this->request, $finance, $message, $errors);
        $retry['return_to'] = $this->sanitizeInternalReturnTo(is_string($return) ? $return : null, ['patient', 'patients', 'finance']);
        $token = FormRetry::issue(session(), $path, $retry);
        return redirect()->to(base_url($path . '?retry=' . $token));
    }

    public function update($id)
    {
        if (!$this->expenseAllowed($this->request->getPost('expense_category'))) {
            return $this->response->setStatusCode(403);
        }
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $finance = $this->financeModel->visibleDocuments($this->teamEarningsAllowed('edit'))->where('clinic_id', $clinicId)->find($id);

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
            } catch (\DomainException|\InvalidArgumentException $e) {
                return $this->retryDirectEdit($finance, 'Finance.invoiceChangeRejected');
            } catch (\Throwable $e) {
                log_message('error', 'INVOICE_ADDENDUM_FAILED');
                return $this->retryDirectEdit($finance, 'Finance.saveUnconfirmed');
            }
            return $this->redirectAfterWorkflow('finance/' . $id, ['patient', 'patients', 'finance'])
                ->with('success', lang('Finance.internalNoteSaved'));
        }

        if (($finance['transaction_type'] ?? '') === 'expense') {
            return $this->updateExpense((int) $id, (int) $clinicId);
        }

        // Never attach fresh versions to an unversioned or stale draft on redirect.
        $post = $this->request->getPost();
        $splitVersion = $post['provider_split_version'] ?? null;
        $providerFields = array_filter(array_keys($post), static fn ($key) => str_starts_with((string) $key, 'provider_'));
        if ($providerFields && !$this->teamEarningsAllowed('edit')) return $this->response->setStatusCode(403);
        $currentAllocations = $providerFields
            ? $this->providerPayoutModel->getRowsByFinanceId((int) $clinicId, (int) $id) : [];
        if (($post['parent_version'] ?? null) !== FinanceSettlementRequestService::parentVersion($finance)
            || ($providerFields && $splitVersion !== FinanceMutationService::allocationVersion($currentAllocations))
            || !\App\Services\ProviderAllocationInput::validEdit($post, $currentAllocations)) {
            return $this->retryDirectEdit($finance, 'Finance.settlementConflictHelp');
        }
        unset($post[config('Security')->tokenName]);

        if (!in_array($finance['transaction_type'] ?? '', \App\Services\ReceiptAllocation::DIRECT_TYPES, true)) {
            return $this->retryDirectEdit($finance, 'Finance.editRejected');
        }
        if (!$this->validate(['service_type' => 'permit_empty|in_list[consultation,treatment,medication,procedure,other]'])) {
            return $this->retryDirectEdit($finance, null, $this->creationErrors());
        }

        $commitAttempted = false;
        try {
            if (!$this->isTransactionContextSafe() || !$this->db->transBegin()) {
                return $this->retryDirectEdit($finance, 'Finance.editRejected');
            }

            (new \App\Services\FinanceCreationGuard($this->db))->lockParents((int)$clinicId);
            $before = $this->lockOwnedFinanceRow((int) $clinicId, (int) $id);
            $editLockReason = \App\Services\ReceiptAllocation::directEditLockReason($this->db, (int) $clinicId, $before ?: $finance, true);
            if ($editLockReason === 'linked') {
                throw new \DomainException(lang('ReceiptLink.locked'));
            }
            $version = FinanceSettlementRequestService::parentVersion($finance);
            if (!$before || $version !== FinanceSettlementRequestService::parentVersion($before)
                || $this->request->getPost('parent_version') !== $version) {
                throw new \DomainException(lang('Finance.settlementConflictHelp'));
            }

            if ((new \App\Services\MoneyTrailService($this->db))->documentNeedsReview($before, true)) {
                throw new \DomainException(lang('Finance.sourceReviewRequired'));
            }

            // No financial reconstruction fallback. Only descriptive fields can reach the model.
            $metadata = \App\Services\ReceiptAllocation::EDITABLE_DETAILS;
            $transport = ['parent_version', 'return_to', 'rendered_context', 'request_key'];
            $submittedTerms = array_diff_key($post, array_flip(array_merge($metadata, $transport, $providerFields)));
            if ($editLockReason === null) {
                throw new \DomainException(lang('Finance.editRejected'));
            }
            $lockedMessage = lang('ReceiptLink.' . \App\Services\ReceiptAllocation::editLockMessageKey($editLockReason));
            foreach ($submittedTerms as $key => $value) {
                if (!array_key_exists($key, $before) || !is_scalar($value)
                    || !\App\Services\InvoiceLifecyclePolicy::sameValue($key, $value, $before[$key])) {
                    throw new \DomainException($lockedMessage);
                }
            }
            $checkFile = $this->request->getFile('check_scan');
            if ($checkFile && $checkFile->getError() !== UPLOAD_ERR_NO_FILE) {
                throw new \DomainException($lockedMessage);
            }
            if ($providerFields) {
                $allocations = $this->financeMutationService->lockPayouts((int) $clinicId, (int) $id);
                if ($splitVersion !== FinanceMutationService::allocationVersion($allocations)
                    || !\App\Services\ProviderAllocationRoundtripPolicy::unchanged($allocations, $post, (int) ($before['patient_id'] ?? 0))) {
                    throw new \DomainException($lockedMessage);
                }
            }
            $financeData = \App\Services\ReceiptAllocation::preserveServiceType(array_intersect_key($post, array_flip($metadata)));
            if (!$financeData || array_filter($financeData, 'is_array')) {
                throw new \DomainException(lang('Finance.editRejected'));
            }
            if ($this->financeModel->update($id, $financeData)) {
                // Use the locked original record for audit identity, never stripped metadata fields.
                $auditPatientId = (int) ($before['patient_id'] ?? 0);
                $auditType = (string) ($before['transaction_type']);
                $auditAmount = \App\Services\ProviderCurrencySummary::native(
                    $before['amount'] ?? null,
                    (new \App\Services\FinanceBookedCurrency($this->db))->documentUnit((int) $clinicId, (int) $id)
                );
                $patient = $auditPatientId > 0 ? $this->patientModel->where('clinic_id', $clinicId)->find($auditPatientId) : null;
                $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : 'Unknown Patient';

                // Log the finance update activity
                if (!$this->activityLogger->logFinanceActivity(
                    'update',
                    $id,
                    "Financial transaction updated for {$patientName} - {$auditType} of {$auditAmount}",
                    ['details_before' => array_intersect_key($before, $financeData), 'details_after' => $financeData]
                )) {
                    throw new \RuntimeException('Finance update audit failed.');
                }

                if ($this->db->transStatus() === false) {
                    $this->rollbackFinanceUpload(null);
                    return $this->retryDirectEdit($finance, $this->db->transDepth === 0 ? 'Finance.editRejected' : 'Finance.saveUnconfirmed');
                }
                $commitAttempted = true;
                if (!$this->db->transCommit()) {
                    throw new \RuntimeException('Finance update commit failed.');
                }

                $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['patient', 'patients', 'finance']);
                if ($returnTo) {
                    return $this->redirectAfterWorkflow($returnTo, ['patient', 'patients', 'finance'])
                        ->with('success', lang('Studio.noticeTransactionUpdated'));
                }

                return $this->redirectAfterWorkflow('finance/' . $id, ['patient', 'patients', 'finance'])
                    ->with('success', lang('Studio.noticeTransactionUpdated'));
            }

            $this->rollbackFinanceUpload(null);
            return $this->retryDirectEdit($finance, $this->db->transDepth === 0 ? 'Finance.editRejected' : 'Finance.saveUnconfirmed');
        } catch (\Throwable $e) {
            $canConfirmRollback = !$commitAttempted && $this->db->transDepth === 1;
            $this->rollbackFinanceUpload(null);
            log_message('error', 'FINANCE_DETAILS_UPDATE_FAILED');
            if (!$canConfirmRollback || $this->db->transDepth !== 0) {
                return $this->retryDirectEdit($finance, 'Finance.saveUnconfirmed');
            }
            return $this->retryDirectEdit($finance, $this->editFailureKey($e) ?? 'Finance.editRejected');
        }
    }

    private function editExpense(array $finance, ?array $patient)
    {
        $id = (int) $finance['id'];
        $path = "finance/$id/edit";
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $context = $this->settlementRequests()->issue((int) $finance['clinic_id'], $this->resolveActorUserId(), 'update', [$id]);
            if ($context['parent_version'] !== FinanceSettlementRequestService::parentVersion($finance)) {
                throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_STALE');
            }
        } catch (\Throwable $e) {
            log_message('error', 'EXPENSE_EDIT_CONTEXT_UNAVAILABLE');
            $context = null;
        }

        // Check before rotating the language link. Never put a new revision next to an old draft.
        $retry = FormRetry::take(session(), $path, $this->request->getGet('retry'), review:
            static function (array $retry) use ($context): array {
                if (isset($retry['attempt']) && (!$context
                    || ($retry['attempt']['settlement_revision'] ?? null) !== $context['settlement_revision'])) {
                    unset($retry['attempt'], $retry['draft'], $retry['errors'], $retry['error']);
                    $retry['reviewRequired'] = true;
                }
                return $retry;
            });
        $finance = (new \App\Services\ExpenseCorrection($this->db))->withSettlementSources((int)$finance['clinic_id'], [$finance])[0];
        $data = $this->buildExpenseViewData($finance, $patient);
        if (!empty($retry['reviewRequired'])) {
            $retry['error'] = lang('Studio.recordNeedsReview');
        }
        $data['expenseContext'] = $context ? ($retry['attempt'] ?? []) + $context : null;
        $data['expenseDraft'] = $retry['draft'] ?? [];
        $data['selected_supplier_id'] = $finance['supplier_id'] ?? null;
        $data['languageRetry'] = $retry['languageRetry'] ?? null;
        $data['return_to'] = $retry['return_to'] ?? $data['return_to'];
        return FormRetry::render(session(), $retry, fn() => $this->view('finance/expense_edit', $data));
    }

    private function retryExpense(int $id, ?array $attempt, ?string $error = null, array $errors = [])
    {
        $path = "finance/$id/edit";
        $draft = $attempt ? FormRetry::fields($this->request, [
            'expense_category', 'supplier_id', 'counterparty_name', 'amount_original', 'currency', 'exchange_rate',
            'discount_amount', 'tax_percentage', 'payment_method', 'payment_status', 'amount_paid', 'liquidity_account',
            'transaction_date', 'paid_date', 'due_date', 'description', 'service_details', 'notes',
        ]) : [];
        $return_to = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['finance', 'finance/payables', 'inventory/suppliers']);
        $token = FormRetry::issue(session(), $path, compact('attempt', 'draft', 'error', 'errors', 'return_to'));
        return redirect()->to(base_url($path . '?retry=' . $token));
    }

    private function updateExpense(int $id, int $clinicId)
    {
        $attempt = null;
        if (!$this->isTransactionContextSafe() || !$this->db->transBegin()) {
            return $this->retryExpense($id, null, lang('Finance.settlementConflictHelp'));
        }
        try {
            $this->storageService->lockUploadClinic($this->db, (int) $clinicId);
            $requestClaim=$this->claimSettlement('update',[$id]);
            if($requestClaim['replayed']){ $this->db->transRollback();return redirect()->to(base_url('finance/'.$id))->with('success',lang('Finance.settlementReplay')); }
            $before = $this->lockOwnedFinanceRow($clinicId, $id);
            if (!$before || $before['transaction_type'] !== 'expense') {
                throw new \RuntimeException('Expense is unavailable for update.');
            }
            if ((new \App\Services\MoneyTrailService($this->db))->documentNeedsReview($before, true)) {
                $this->db->transRollback();
                return redirect()->to(base_url('finance/'.$id))->with('error', lang('Finance.sourceReviewRequired'));
            }
            // Only retain a draft after the locked claim accepted this exact request.
            $attempt = [
                'request_key' => $this->settlementInput()['request_key'],
                'settlement_revision' => $requestClaim['snapshot']['revision'],
            ];
            $initialReceiptId = null;
            $notesOnly = $this->request->getPost('expense_notes_only') === '1';
            if ($notesOnly) {
                // The claim already locked this expense and its receipts. Never round-trip booked terms as inputs.
                $allowed = [config('Security')->tokenName, 'rendered_context', 'return_to', 'request_key',
                    'settlement_revision', 'expense_notes_only', 'notes'];
                $hasSettlementEntries = $requestClaim['snapshot']['state'][0]['payments'] !== [];
                if ((!$hasSettlementEntries && (float) $before['amount_paid'] <= 0)
                    || !is_string($this->request->getPost('notes'))
                    || array_diff(array_keys($this->request->getPost()), $allowed)) {
                    $this->db->transRollback();
                    return $this->retryExpense($id, $attempt, lang('Finance.editRejected'));
                }
                if ($hasSettlementEntries) {
                    $position = $this->financeSettlementService->getLockedSettlementState($clinicId, $before);
                    if ($position['ledger_settled'] !== (float) $before['amount_paid']) {
                        throw new \DomainException(lang('Finance.settlementConflictHelp'));
                    }
                }
                $update = ['notes' => $this->request->getPost('notes')];
                $newReceipt = false;
            } else {
                $rules = [
                    'counterparty_name' => (trim((string)($before['counterparty_name'] ?? '')) === ''
                        && $this->request->getPost('expense_category') !== 'salaries' ? 'permit_empty' : 'required') . '|max_length[150]',
                    'supplier_id' => 'permit_empty|integer',
                    'expense_category' => 'required|in_list[' . FinanceModel::EXPENSE_CATEGORY_LIST . ']',
                    'amount_original' => 'required|decimal|greater_than[0]',
                    'currency' => 'required|in_list[ILS,USD,JOD,EUR,GBP]',
                    'payment_method' => 'permit_empty|in_list[cash,card,bank_transfer,check,insurance,other]',
                    'payment_status' => 'permit_empty|in_list[pending,partial,paid]',
                    'amount_paid' => 'permit_empty|decimal|greater_than_equal_to[0]',
                    'discount_amount' => 'permit_empty|decimal|greater_than_equal_to[0]',
                    'tax_percentage' => 'permit_empty|decimal|greater_than_equal_to[0]|less_than_equal_to[100]',
                    'transaction_date' => 'permit_empty|valid_date',
                    'paid_date' => 'permit_empty|valid_date',
                    'due_date' => 'permit_empty|valid_date',
                ];
                if (!$this->validate($rules)) {
                    $this->db->transRollback();
                    return $this->retryExpense($id, $attempt, errors: $this->validator->getErrors());
                }

                $amountOriginal = floatval($this->request->getPost('amount_original'));
                try {
                    [$supplierId, $counterpartyName] = $this->resolveExpenseSupplierSelection($clinicId, $before);
                } catch (\RuntimeException $e) {
                    $this->db->transRollback();
                    return $this->retryExpense($id, $attempt, $e->getMessage());
                }
                if (($before['source_entity_type'] ?? '') === 'inventory_receive'
                    && (!$supplierId || $this->request->getPost('expense_category') === 'salaries')) {
                    $this->db->transRollback();
                    return $this->retryExpense($id, $attempt, lang('Finance.receiptSupplierRequired'));
                }
                $currency = $this->request->getPost('currency') ?: settings()->get('currency', 'ILS');
                $baseCurrency = settings()->get('currency', 'ILS');
                [$amountOriginal, $exchangeRate, $amount, $discountAmount, $taxPercentage, $taxAmount, $totalAmount]
                    = $this->editedTotals($before, $amountOriginal, $currency, $baseCurrency);
                $update = [
                    'patient_id' => $before['patient_id'] ?? null,
                    'examination_id' => $before['examination_id'] ?? null,
                    'transaction_type' => 'expense',
                    'amount' => $amount,
                    'currency' => $currency,
                    'amount_original' => $amountOriginal,
                    'exchange_rate' => $exchangeRate,
                    'payment_method' => $this->request->getPost('payment_method') ?: $before['payment_method'],
                    'liquidity_account' => $before['liquidity_account'] ?? null,
                    'description' => $this->request->getPost('description'),
                    'service_type' => $before['service_type'] ?? 'other',
                    'expense_category' => $this->request->getPost('expense_category'),
                    'counterparty_name' => $counterpartyName,
                    'supplier_id' => $supplierId,
                    'service_details' => $this->request->getPost('service_details'),
                    'discount_amount' => $discountAmount,
                    'tax_percentage' => $taxPercentage,
                    'tax_amount' => $taxAmount,
                    'notes' => $this->request->getPost('notes'),
                ];

                $payments = $this->financeSettlementService->lockSettlementPayments($clinicId, $id);
                $hasSettlementEntries = $payments !== [];
                $settled = 0.0;
                foreach ($payments as $payment) {
                    $settled += in_array($payment['type'], ['refund', 'void'], true)
                        ? -(float) $payment['amount'] : (float) $payment['amount'];
                }
                $expensePaymentState = $this->buildExpensePaymentState(
                    $totalAmount, $exchangeRate, $before, $hasSettlementEntries ? $settled : null
                );
                if (!$hasSettlementEntries && (float) $before['amount_paid'] > 0) {
                    // Legacy payment history has no receipt ledger to reconstruct it from.
                    if (\App\Services\FinanceBookedCurrency::changesMoney($before, $update)
                        || $expensePaymentState['due_date'] !== $before['due_date']) {
                        throw new \DomainException(lang('Finance.settlementConflictHelp'));
                    }
                } else {
                    $update += $expensePaymentState;
                }
                $newReceipt = !$hasSettlementEntries && !(float) $before['amount_paid'] && $expensePaymentState['amount_paid'] > 0;
                $update['transaction_date'] = $this->resolveFinanceTransactionDate(
                    $this->normalizePostedDateOnly('transaction_date') ?: $before['transaction_date'], $before['paid_date']
                );
                if (\App\Services\FinanceBookedCurrency::changesMoney($before, $update)
                    || $newReceipt) {
                    $this->requireBookingCurrency($clinicId, $id, $baseCurrency);
                }
            }
            if (!$this->financeModel->update($id, $update)) {
                $this->db->transRollback();
                return $this->retryExpense($id, $attempt, implode(', ', $this->financeModel->errors()));
            }

            if ($newReceipt) {
                $clinicToday = $this->dbClinicToday((int) $clinicId);
                $paymentData = [
                    'finance_id' => $id,
                    'amount' => (float) $expensePaymentState['amount_paid'],
                    'type' => 'payment',
                    'payment_method' => $update['payment_method'],
                    'liquidity_account' => $this->resolveExpenseOutgoingLiquidityAccount((string) $update['payment_method']),
                    'payment_date' => $expensePaymentState['paid_date'] ?: $clinicToday,
                    'notes' => 'Initial expense settlement',
                    'created_by' => $this->resolveActorUserId(),
                ];
                if (FinancePaymentModel::supportsExchangeFields($this->db)) {
                    $paymentData['currency'] = $update['currency'];
                    $paymentData['amount_original'] = round(((float) $expensePaymentState['amount_paid']) / (float) $update['exchange_rate'], 2);
                    $paymentData['exchange_rate'] = $update['exchange_rate'];
                }
                if (!$this->financePaymentModel->insert($paymentData)) {
                    $this->db->transRollback();
                    return $this->retryExpense($id, $attempt, lang('Finance.expenseSaveFailed'));
                }
                $initialReceiptId = $this->insertedReceiptId();
            }

            $attachmentFile = $this->request->getFile('attachment');
            if ($attachmentFile && $attachmentFile->isValid() && $attachmentFile->getName() !== '') {
                $validation = $this->validateFinanceAttachment($attachmentFile);
                if ($validation !== null) {
                    $this->db->transRollback();
                    return $this->retryExpense($id, $attempt, $validation);
                }
                $financeRecord = $this->financeModel->find($id) ?: [
                    'id' => $id, 'paid_date' => ($update['paid_date'] ?? $before['paid_date']) ?: $this->dbClinicToday($clinicId),
                ];
                $archiveName = $this->generateFinanceArchiveName($financeRecord, (int) $clinicId, 'attachment', $attachmentFile);
                $this->attachmentModel->supersedePrevious($clinicId, 'finance', $id, 'attachment');
                $this->storageService->storeInTransaction($this->db, $attachmentFile, $clinicId, 'finance', $id, 'attachment', [
                    'display_name' => $archiveName,
                ], $undoUpload);
            }

            if (!$notesOnly && ($hasSettlementEntries || $newReceipt) && !$this->syncFinanceSettlementStatus($id, $clinicId)) {
                throw new \RuntimeException('Unable to synchronize expense settlement.');
            }

            $after = $this->lockOwnedFinanceRow($clinicId, $id);
            $fields = array_flip(FinanceHistoryAudit::DOCUMENT_FIELDS);
            if (!$this->activityLogger->logFinanceActivity(
                'update',
                $id,
                "Expense transaction updated for " . ($after['counterparty_name'] ?: 'counterparty'),
                ['receipt_id' => $initialReceiptId, 'booked_currency' => $initialReceiptId ? $baseCurrency : null,
                    'finance_before' => array_intersect_key($before, $fields),
                    'finance_after' => array_intersect_key($after ?? [], $fields)]
                    + ($initialReceiptId ? FinanceHistoryAudit::initialExpense($paymentData, $baseCurrency, $update) : [])
            )) { throw new \RuntimeException('Failed to record expense update audit.'); }

            if ($this->db->transStatus() === false) {
                $this->rollbackFinanceUpload($undoUpload ?? null);
                return $this->retryExpense($id, $attempt, lang('Finance.expenseSaveFailed'));
            }
            $this->settlementRequests()->complete($requestClaim);
            $undoUpload = null;
            if(!$this->db->transCommit())throw new \RuntimeException('Failed to commit expense update.');

            $returnTo = $this->sanitizeInternalReturnTo($this->request->getPost('return_to'), ['finance', 'finance/payables', 'inventory/suppliers']);
            return $this->redirectAfterWorkflow($returnTo ?: 'finance/' . $id, ['finance', 'finance/payables', 'inventory/suppliers'])
                ->with('success', lang('Studio.noticeExpenseUpdated'));
        } catch (\App\Services\FinanceSettlementConflict $e) {
            $this->rollbackFinanceUpload($undoUpload ?? null);
            if($this->request->isAJAX())return $this->settlementConflict($e);
            return $this->retryExpense($id, null, lang('Finance.settlementConflictHelp'));
        } catch (\Throwable $e) {
            $this->rollbackFinanceUpload($undoUpload ?? null);
            log_message('error', 'EXPENSE_UPDATE_FAILED');
            $message = $this->editFailureMessage($e);
            return $this->retryExpense($id, $attempt, $message);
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
                    return redirect()->to(base_url($returnTo))->with('success', lang('Studio.noticeTransactionDeleted'));
                }
                return redirect()->to(base_url('finance'))->with('success', lang('Studio.noticeTransactionDeleted'));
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
            log_message('error', 'FINANCE_DELETE_FAILED');
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Failed to delete transaction. Please try again.']);
            } else {
                return redirect()->back()->with('error', 'Failed to delete transaction. Please try again.');
            }
        }
    }

    public function reports()
    {
        if (!$this->teamEarningsAllowed('reports')) return $this->response->setStatusCode(403);
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }
        $grants = $this->requireFinanceReportsFeature((int) $clinicId);

        [$startDate, $endDate] = $this->financeOverviewPeriod();

        $detail = $this->request->getGet('detail') ?? '';
        if (!is_string($detail) || ($detail !== '' && $detail !== 'billed' && !isset(FinanceCashReadService::DETAILS[$detail]))) {
            return $this->response->setStatusCode(400);
        }
        $overview = (new \App\Services\FinanceAnalysis($this->db))->read((int)$clinicId, $startDate, $endDate);
        $ledger = $overview['ledger'];
        $stats = $overview['stats'];
        $eventQuery = $this->cashEventQuery();
        $eventDirection = $this->cashEventDirection();
        $eventSize = (int) $this->request->getGet('event_size');
        $eventSize = in_array($eventSize, [25, 50, 100], true) ? $eventSize : 100;
        $eventPage = max(1, min(1000000, (int) $this->request->getGet('event_page')));
        if ($detail === 'billed') {
            $eventQuery = $eventDirection = '';
            $events = (new FinanceObligationReadService($this->db))->billedInvoices(
                (int) $clinicId, $startDate, $endDate, $eventSize + 1, ($eventPage - 1) * $eventSize
            );
            $eventCount = count($events);
        } else {
            $events = FinanceCashReadService::filterEvents($ledger['rows'], $eventQuery, $eventDirection, $detail);
            $eventCount = count($events);
            $eventPage = max(1, min((int) ceil($eventCount / $eventSize), $eventPage));
            $events = array_slice($events, ($eventPage - 1) * $eventSize, $eventSize);
        }
        $monthlyRevenue = \App\Services\FinanceCashReadService::monthlyCollections($ledger['rows'], $startDate, $endDate);
        $arPage = max(1, min(1000000, (int) $this->request->getGet('ar_page')));
        $apPage = max(1, min(1000000, (int) $this->request->getGet('ap_page')));
        // Open counts include every possible detail row, even before filtering by currency.
        $arOffset = ($arPage - 1) * 100;
        $apOffset = ($apPage - 1) * 100;
        $arAgingDetail = ($overview['receivable']['invoice_count'] ?? PHP_INT_MAX) <= $arOffset ? []
            : $this->financeModel->getAccountsReceivableAgingDetailByClinic((int) $clinicId, $endDate, 100, $arOffset);
        $apAgingDetail = ($overview['payable']['expense_count'] ?? PHP_INT_MAX) <= $apOffset ? []
            : $this->financeModel->getAccountsPayableAgingDetailByClinic((int) $clinicId, $endDate, 100, $apOffset);
        $treasuryMovement = $this->financeTreasuryService->summarizeMovement(
            $ledger['treasury_rows'], $ledger['summary']['undated_expense_accounts']
        );

        $treasuryMovement = \App\Services\ProviderCurrencySummary::guardBaseSummary($treasuryMovement, $ledger['treasury_rows']);

        $data = [
            'title' => 'Financial Reports',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'stats' => $stats,
            'treasury_movement' => $treasuryMovement,
            'treasury_closing' => $overview['treasury_closing'],
            'liquidity_account_labels' => $this->getLiquidityAccountOptions(),
            'reporting_currency' => $ledger['reporting_currency'],
            'monthly_revenue_labels' => array_map(
                fn(string $period) => \App\Services\FinanceDocumentSummary::monthLabel($period, $this->request->getLocale()),
                array_keys($monthlyRevenue)
            ),
            'monthly_revenue_values' => array_values($monthlyRevenue),
            'monthly_periods' => array_keys($monthlyRevenue),
            'detail' => $detail,
            'ledger_rows' => $events,
            'event_query' => $eventQuery,
            'event_direction' => $eventDirection,
            'event_count' => $eventCount,
            'event_page' => $eventPage,
            'event_size' => $eventSize,
            'ledger_summary' => $ledger['summary'],
            'can_export_finance' => ($grants['finance'] ?? null) === true && ($grants['export'] ?? null) === true
                && $this->teamEarningsAllowed('export'),
            'aging_pages' => ['ar' => $arPage, 'ap' => $apPage],
            'ar_aging_summary' => $overview['receivable'],
            'ar_aging_detail' => $arAgingDetail,
            'ap_aging_summary' => $overview['payable'],
            'ap_aging_detail' => $apAgingDetail,
            'owner_summary' => $overview['owner_summary'],
            'currency_position' => settings()->get('currency_position', 'before'),
            'currency_symbol' => settings()->getCurrencySymbol()
        ];

        return $this->view('finance/reports', $data);
    }

    private function statementData(bool $lookup = false, bool $interactive = false, ?callable $emit = null): array
    {
        $clinic = (int) session()->get('active_clinic_id');
        if ($clinic <= 0 || !$this->hasActorPermission('finance', 'view')) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $read = function (string $key): string {
            $value = $this->request->getGet($key);
            if ($value !== null && (!is_string($value) || str_contains($value, "\0"))) {
                throw new \CodeIgniter\Exceptions\PageNotFoundException(lang('Finance.statementInvalidFilters'));
            }
            return $value ?? '';
        };
        $kind = $read('kind');
        if ($kind === '') {
            $kind = 'patient';
        }
        $teamEarnings = $this->teamEarningsAllowed();
        if (in_array($kind, ['provider','salary','employee'], true) && !$teamEarnings) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $accountId = $read('account');
        $currency = $read('currency');
        $query = mb_substr(trim($read('q')), 0, 100);
        $start = $read('start_date');
        $end = $read('end_date');
        $through = $end !== '' ? $end : '9999-12-31';
        $accountPage = max(1, min(1000000, (int) $this->request->getGet('account_page')));
        $pageSize = FinanceStatementReadService::PAGE_SIZE;
        $validDate = static function (string $date): bool {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            return $day && $day->format('Y-m-d') === $date;
        };
        $salaryKey = $kind === 'salary'
            && preg_match('/^salary-(\d{4}-\d{2}-\d{2})-([1-9]\d*)(?:-([a-f0-9]{64}))?$/D', $accountId, $anchor)
            && $validDate($anchor[1]) && $anchor[1] >= '1000-01-01';
        $employeeDirectory = new \App\Services\FinanceEmployeePayees($this->db);
        if (!in_array($kind, ['patient', 'supplier', 'provider', 'salary', 'employee'], true)
            || ($kind === 'employee' && !$employeeDirectory->ready())
            || ($accountId !== '' && !$salaryKey && !ctype_digit($accountId))
            || ($currency !== '' && ($kind !== 'provider' || !preg_match('/^(?:[A-Z]{3}|UNKNOWN)$/D', $currency)))
            || ($start !== '' && (!$validDate($start) || $start < '1000-01-01'))
            || !$validDate($through) || $through < '1000-01-01' || $start > $through) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException(lang('Finance.statementInvalidFilters'));
        }
        $service = new FinanceStatementReadService($this->db, $teamEarnings,
            $kind === 'supplier' && $interactive && $teamEarnings && $this->canEditTeamFinance());
        $opening = $kind === 'salary' && $start > '1000-01-01'
            ? (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d') : null;
        if ($lookup) {
            $size = 5;
            $page = max(1, min(1000000, (int) $this->request->getGet('page')));
            $matches = $service->accounts($clinic, $kind, $query, asOf: $through,
                offset: ($page - 1) * $size, limit: $size + 1, opening: $opening);
            return [
                'results' => array_map(static fn(array $row): array => [
                    'id' => $row['key'] ?? (int) $row['id'],
                    'text' => $row['name'] . ' · ' . ($row['code'] ?? '#' . $row['id']),
                ], array_slice($matches, 0, $size)),
                'pagination' => ['more' => count($matches) > $size],
            ];
        }
        $account = $statement = null;
        $scope = $kind === 'salary' ? '' : 0;
        $base = null;
        if ($accountId !== '') {
            $selection = $service->selectedStatement($clinic, $kind, $salaryKey ? (int) $anchor[2] : (int) $accountId,
                $salaryKey ? $anchor[1] : null, $start, $through, $interactive && $this->hasActorPermission('finance', 'edit')
                    && (!in_array($kind, ['provider','salary','employee'], true) || $this->teamEarningsAllowed('edit')),
                $interactive ? (int) $read('page') : null, (int) $read('event_page'), $currency, $emit, $anchor[3] ?? null,
                receive: $interactive && $kind === 'patient' && $this->request->getGet('task') === 'receive'
                    && $start === '' && $end === '' && $this->hasActorPermission('finance','edit'),
                distribute: $read('lookup') === 'invoices' && $read('distribute') === '1'
                    && $this->clinicWorkAllowed() && $this->hasActorPermission('finance', 'create'),
                explicitEnd: $end !== '');
            if (!$selection && isset($anchor[3])) {
                return ['stale_salary' => true];
            }
            if (!$selection) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            ['account' => $account, 'scope' => $scope, 'base' => $base, 'statement' => $statement] = $selection;
            $accountId = $account['key'] ?? $accountId;
        }
        $statementCurrencies = $statement['currencies'] ?? [];

        $accounts = $account ? [] : $service->accounts($clinic, $kind, $query, asOf: $through,
            offset: ($accountPage - 1) * $pageSize, limit: $pageSize + 1, opening: $opening);
        return [
            'page_size' => $pageSize,
            'account_page' => $accountPage,
            'has_more_accounts' => count($accounts) > $pageSize,
            'title' => lang('Finance.accountStatements'),
            'statement_currency' => $currency,
            'statement_currencies' => $statementCurrencies,
            'kind' => $kind,
            'q' => $query,
            'start' => $start,
            'end' => $end,
            'account' => $account,
            'account_scope' => $scope,
            'accounts' => array_slice($accounts, 0, $pageSize),
            'filters' => ['kind' => $kind, 'account' => $accountId, 'q' => $query, 'start_date' => $start, 'end_date' => $end, 'currency' => $currency],
            'statement' => $statement,
            'base_currency' => $base,
            'can_export_statement' => $this->hasActorPermission('finance', 'export')
                && ($this->planGuard->reportGrants($clinic)['export'] ?? null) === true,
            'can_access_finance_reports' => $this->canAccessFinanceReports($clinic),
            'teamEarnings' => $teamEarnings,
            'has_employee_statements' => $teamEarnings && $employeeDirectory->ready()
                && ($employeeDirectory->writable() || $employeeDirectory->hasAssociations($clinic)),
            'can_manage_employees' => $teamEarnings && $this->teamEarningsAllowed('edit') && $employeeDirectory->writable() && $this->hasActorPermission('finance', 'edit'),
        ];
    }

    private function reselectSalary()
    {
        return redirect()->to('finance/statements?kind=salary')->with('salary_reselect', lang('Finance.statementSalaryReselect'));
    }

    public function statements()
    {
        if ($this->request->getGet('lookup') === 'accounts') {
            return $this->response->noCache()->setJSON($this->statementData(true));
        }
        $data = $this->statementData(interactive: true);
        if (!empty($data['stale_salary'])) { return $this->reselectSalary(); }
        $data['page'] = $data['statement']['rows_page'] ?? 1;
        $data['event_page'] = $data['statement']['events_page'] ?? 1;
        $data['current_settlements'] = $data['statement']['current_settlements'] ?? [];
        $data['receive'] = $data['kind'] === 'patient' && $this->request->getGet('task') === 'receive'
            && $data['start'] === '' && $data['end'] === '' && $this->hasActorPermission('finance', 'edit');
        if ($data['kind'] === 'patient' && $data['account'] && $this->hasActorPermission('finance', 'edit')) {
            $rows = $data['receive'] ? ($data['statement']['open_invoices']['rows'] ?? []) : [];
            $ids = $data['receive'] ? array_column($rows, 'id') : array_keys($data['current_settlements']);
            $data['creditOffer'] = (new \App\Services\ReceiptAllocation($this->db))->creditOffer(
                (int)session('active_clinic_id'), (int)$data['account']['id'], $ids, annotated: isset($rows[0]['eligible']) ? $rows : null);
        }
        if ($this->request->getGet('lookup') === 'invoices') {
            if (!$data['receive'] || !$data['account'] || !isset($data['statement']['open_invoices'])) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            return $this->response->noCache()->setJSON($data['statement']['open_invoices']
                + ['patient'=>(int)$data['account']['id'], 'creditOffer'=>$data['creditOffer'] ?? null]);
        }
        if ($data['receive']) {
            $data['filters']['task'] = 'receive';
            $data['title'] = lang('Finance.receiveInvoicePayment');
            $data['patient_search'] = $this->hasActorPermission('patients', 'view');
        }
        return $this->view('finance/statements', $data);
    }

    public function printStatement()
    {
        $print = new \App\Services\FinanceStatementPrint();
        $data = $this->statementData(emit: $print->append(...));
        if (!empty($data['stale_salary'])) { return $this->reselectSalary(); }
        if (!$data['account']) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        return $print->render($data);
    }

    public function exportStatement()
    {
        $clinic = (int) session()->get('active_clinic_id');
        if ($clinic <= 0 || !$this->hasActorPermission('finance', 'view') || !$this->hasActorPermission('finance', 'export')
            || ($this->planGuard->reportGrants($clinic)['export'] ?? null) !== true) {
            return $this->response->setStatusCode(403);
        }
        $safe = static fn(string $text): string => preg_match('/^\s*[=+\-@]|^[\t\r\n]/u', $text) ? "'" . $text : $text;
        $amount = static fn(?float $value): string => $value === null
            ? lang('Finance.historicalBalanceUnavailable') : number_format($value, 2, '.', '');
        // Stage in private temporary files. No response is sent until every batch,
        // the snapshot commit and the final write have all succeeded.
        $csv = tmpfile();
        $detail = tmpfile();
        $line = fopen('php://memory', 'w+');
        if (!$csv || !$detail || !$line) {
            throw new \RuntimeException('Statement export storage unavailable.');
        }
        $write = static function ($stream, array $fields) use ($line): void {
            if (!rewind($line) || !ftruncate($line, 0)
                || ($length = fputcsv($line, $fields, ',', '"', '')) === false
                || !rewind($line) || stream_copy_to_stream($line, $stream) !== $length) {
                throw new \RuntimeException('Statement export write failed.');
            }
        };
        $eventsStarted = false;
        $emit = static function (string $section, array $batch) use ($detail, $write, $safe, $amount, &$eventsStarted): void {
            if ($section === 'rows') {
                foreach ($batch as $row) {
                    $write($detail, [$safe($row['reference'] ?? ''), $row['document_date'], $row['currency'] === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $row['currency'],
                        $amount($row['opening']), $amount($row['movement']), $amount($row['closing'])]);
                }
                return;
            }
            if (!$eventsStarted) {
                $eventsStarted = true;
                $write($detail, []);
                $write($detail, [
                    lang('Finance.transactionId'), lang('Finance.date'), lang('Finance.type'),
                    lang('Finance.statementBaseMovement'), lang('Finance.bookedCurrency'),
                    lang('Finance.statementOriginalAmount'), lang('Finance.currency'), lang('Finance.method'),
                ]);
            }
            foreach ($batch as $event) {
                $write($detail, [
                    $safe($event['reference']),
                    $event['report_date'],
                    lang('Finance.' . ($event['event_type'] === 'provider_payout_payment' ? 'providerPayout' : $event['event_type'])),
                    $amount($event['signed_amount_base']),
                    $event['base_currency'] === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $event['base_currency'],
                    $amount($event['amount_original']),
                    $event['currency'] === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $event['currency'],
                    $safe(\App\Services\FinanceDocumentSummary::method($event['payment_method'] ?? null)),
                ]);
            }
        };
        $data = $this->statementData(emit: $emit);
        if (!empty($data['stale_salary'])) { return $this->reselectSalary(); }
        if (!$data['account']) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $emit('events', []);
        if (fwrite($csv, "\xEF\xBB\xBF") !== 3) {
            throw new \RuntimeException('Statement export header failed.');
        }
        $write($csv, [lang('Finance.accountStatements'), $safe($data['account']['name']), $data['start'], $data['end'], $data['statement_currency']]);
        if ($data['statement']['undated_expense_cash']) {
            $write($csv, [lang('Finance.undatedExpenseCash')]);
        }
        $balance = $data['statement']['patient_balance'] ?? null;
        if (isset($balance['notice'])) {
            $write($csv, [$balance['notice'], '', '', '']);
            foreach ($balance['verified_receipts'] ?? [] as $unit => $subtotal) {
                $write($csv, [$unit, lang('Finance.verifiedReceiptCredit'), $subtotal, '']);
            }
        } elseif ($balance) {
            $write($csv, [lang('Finance.currency'), $balance['label'], lang('Finance.invoiceOutstanding'), lang('Finance.unappliedMoney')]);
            $write($csv, [$balance['unit'], $balance['net'], $balance['gross'], $balance['credit']]);
        }
        $balanceLabels = array_map(static fn(string $key): string => lang('Finance.statement' . $key), ['Opening', 'Movement', $balance ? 'InvoiceClosing' : 'Closing']);
        $write($csv, [lang('Finance.currency'), ...$balanceLabels]);
        foreach ($data['statement']['totals'] as $currency => $values) {
            $write($csv, [$currency === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $currency, ...array_map($amount, array_values($values))]);
        }
        $write($csv, []);
        $write($csv, [lang('Finance.transactionId'), lang('Finance.transactionDate'), lang('Finance.currency'), ...$balanceLabels]);
        $size = ftell($detail);
        if ($size === false || !rewind($detail) || stream_copy_to_stream($detail, $csv) !== $size || !fflush($csv)) {
            throw new \RuntimeException('Statement export incomplete.');
        }
        // CI sends file downloads after the controller returns. Retain the handle until shutdown.
        register_shutdown_function(static fn() => fclose($csv));
        return $this->response->download(stream_get_meta_data($csv)['uri'], null)
            ->setFileName('account-statement.csv')->setContentType('text/csv');
    }

    public function transfers()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }
        $clinicId = (int) $clinicId;
        $actorId = $this->resolveActorUserId();
        $clinicToday = $this->dbClinicToday($clinicId);

        $transfers = $this->financeLiquidityTransferModel->recentWithCurrency($clinicId);

        $retry = FormRetry::take(session(), 'finance/transfers', $this->request->getGet('retry'));
        if ($retry && !$this->hasActorPermission('finance', 'create')) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $draftKey = $retry['draft']['request_key'] ?? null;
        $transferRequestKey = !isset($retry['errors']['request_key']) && \App\Services\FinanceTransferService::isClientKey($draftKey)
            ? $draftKey
            : bin2hex(random_bytes(16));

        $transferService = new \App\Services\FinanceTransferService($this->db);
        $reversalMap = $transferService->reversalMap($clinicId, $transfers);
        $canReverseTransfer = $reversalMap['available']
            && $this->hasActorPermission('finance', 'edit')
            && $this->clinicWorkAllowed();
        $reviewKey = $this->request->getGet('review_transfer');
        $transferReview = null;
        if ($canReverseTransfer && \App\Services\FinanceTransferService::isClientKey($reviewKey)) {
            $scope = 'transfer_review_' . StudioContext::marker() . '_';
            $transferReview = session()->getTempdata($scope . $reviewKey) ?: null;
        }

        $treasuryClosing = null;
        $drawerDay = null;
        $drawerDayLimit = false;
        $reportingCurrency = (new \App\Services\FinanceBookedCurrency($this->db))->reportingUnit($clinicId) ?? 'UNKNOWN';
        $canViewDrawer = $this->hasActorPermission('finance', 'reports')
            && ($this->planGuard->reportGrants($clinicId)['finance'] ?? false) === true;
        if ($canViewDrawer) {
            try {
                [$treasuryClosing, $dailyOwner, $reportingCurrency] = (new \App\Services\FinanceCashReadService($this->db))
                    ->drawerSnapshot($clinicId, $clinicToday);
                $drawerDay = $dailyOwner['day'] ?? null;
                $drawerDayLimit = !empty($dailyOwner['day_limit']);
            } catch (\Throwable $e) {
                log_message('warning', 'Transfer drawer summary unavailable: {type}', ['type' => get_class($e)]);
            }
        }

        return $this->renderCreation('finance/transfers', [
            'title' => 'Treasury Transfers',
            'transfers' => $transfers,
            'clinic_today' => $clinicToday,
            'transfer_request_key' => $transferRequestKey,
            'reversal_map' => $reversalMap,
            'can_reverse_transfer' => $canReverseTransfer,
            'transfer_review' => $transferReview,
            'treasury_closing' => $treasuryClosing,
            'can_view_drawer' => $canViewDrawer,
            'drawer_day' => $drawerDay,
            'drawer_day_limit' => $drawerDayLimit,
            'reporting_currency' => $reportingCurrency,
            'teamEarnings' => $this->teamEarningsAllowed(),
            'can_access_finance_reports' => $this->canAccessFinanceReports($clinicId),
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['finance', 'finance/reports', 'finance/payables']),
        ], $retry);
    }

    public function payables()
    {
        if (!$this->teamEarningsAllowed()) return $this->response->setStatusCode(403);
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }
        $clinicToday = $this->dbClinicToday((int) $clinicId);

        $asOfDate = $this->normalizeDateOnly($this->request->getGet('as_of')) ?? $clinicToday;
        $rows = $this->financeModel->getAccountsPayableAgingDetailByClinic((int) $clinicId, $asOfDate, 500);
        $actions = (new \App\Services\FinanceObligationReadService($this->db))->payableActions((int) $clinicId, array_column($rows, 'id'), $this->canEditTeamFinance());
        foreach ($rows as $key => $row) {
            $rows[$key]['can_record_payment'] = $actions[$row['id']] ?? false;
        }
        $agingSummary = $this->financeModel->getAccountsPayableAgingSummaryByClinic((int) $clinicId, $asOfDate);

        $summary = [
            'open_count' => $agingSummary['expense_count'],
            'open_balance' => $agingSummary['total_balance_due'],
            'overdue_count' => $agingSummary['overdue_count'],
            'overdue_balance' => $agingSummary['overdue_balance'],
        ];

        $grants = $this->planGuard->financePageGrants((int) $clinicId);
        return $this->view('finance/payables', [
            'title' => 'Supplier Payables',
            'as_of_date' => $asOfDate,
            'historical_date' => $asOfDate !== $clinicToday,
            'rows' => $rows,
            'summary' => $summary,
            'aging_summary' => $agingSummary,
            'can_access_finance_reports' => ($grants['finance'] ?? null) === true,
            'can_export_finance' => ($grants['export'] ?? null) === true,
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

        $transferDate = $this->request->getPost('transfer_date');
        if (!\App\Services\ClinicSchedulingSettings::validDate($transferDate)) {
            return $this->retryTransfer(['transfer_date' => 'FinanceTransfer.dateInvalid']);
        }
        $rules = [
            'from_account' => 'required|in_list[safe_cash,bank,undeposited_checks]',
            'to_account' => 'required|in_list[safe_cash,bank,undeposited_checks]',
            'amount' => 'required|decimal|greater_than[0]',
            'transfer_date' => 'required|valid_date',
            'transfer_type' => 'required|in_list[cash_deposit_to_bank,bank_withdrawal_to_safe,check_deposit_to_bank,internal_transfer]',
        ];
        if (!$this->validate($rules)) {
            return $this->retryTransfer($this->creationErrors());
        }

        if (!FinanceWebMoney::valid($this->request->getPost('amount'))) {
            return $this->retryTransfer(['amount' => 'Finance.twoDecimalAmount']);
        }
        $from = (string) $this->request->getPost('from_account');
        $to = (string) $this->request->getPost('to_account');
        if ($from === $to) {
            return $this->retryTransfer(['to_account' => 'Finance.transferAccountsDiffer']);
        }

        $rawKey = $this->request->getPost('request_key');
        $clientKey = is_string($rawKey) && $rawKey !== '' ? trim($rawKey) : null;
        if ($rawKey !== null && !\App\Services\FinanceTransferService::isClientKey($rawKey)) {
            return $this->retryTransfer(['request_key' => 'FinanceTransfer.conflict']);
        }

        $payload = [
            'expected_currency' => $this->request->getPost('expected_currency'),
            'from_account' => $from,
            'to_account' => $to,
            'amount' => (string) $this->request->getPost('amount'),
            'transfer_date' => $transferDate,
            'transfer_type' => (string) $this->request->getPost('transfer_type'),
            'notes' => trim((string) ($this->request->getPost('notes') ?? '')),
        ];

        try {
            $result = (new \App\Services\FinanceTransferService($this->db))
                ->create((int) $clinicId, $this->resolveActorUserId(), $payload, $clientKey);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            return $this->retryTransfer([$e->reason === 'SETTLEMENT_IDENTITY_CONFLICT' ? 'request_key' : 'amount' => match ($e->reason) {
                'SETTLEMENT_IDENTITY_CONFLICT', 'SETTLEMENT_CONTEXT_REQUIRED' => 'FinanceTransfer.conflict',
                'TRANSFER_ACCOUNTS_INVALID' => 'Finance.transferAccountsDiffer',
                'TRANSFER_INVALID_AMOUNT' => 'Finance.twoDecimalAmount',
                'TRANSFER_CURRENCY_CHANGED' => 'FinanceTransfer.currencyChanged',
                'TRANSFER_CURRENCY_UNAVAILABLE' => 'FinanceTransfer.createCurrencyUnavailable',
                'TRANSFER_TYPE_INVALID' => 'FinanceTransfer.typeInvalid',
                'TRANSFER_DATE_INVALID' => 'FinanceTransfer.dateInvalid',
                'TRANSFER_SUBSCRIPTION_INACTIVE' => 'FinanceTransfer.subscriptionInactive',
                'TRANSFER_FUTURE_DATE' => 'FinanceTransfer.futureDateBlocked',
                'TRANSFER_UNAUTHORIZED' => 'FinanceTransfer.unauthorized',
                'SETTLEMENT_SCHEMA_REQUIRED' => 'FinanceTransfer.schemaUnavailable',
                default => 'FinanceTransfer.createUnconfirmed',
            }]);
        } catch (\DomainException $e) {
            return $this->retryTransfer(['amount' => $e->getMessage()]);
        } catch (\Throwable $e) {
            log_message('error', 'TRANSFER_STORE_FAILED: {type}', ['type' => get_class($e)]);
            return $this->retryTransfer(['amount' => 'FinanceTransfer.createUnconfirmed']);
        }

        $notice = !empty($result['replayed'])
            ? lang('FinanceTransfer.replayed')
            : lang('Studio.noticeTransferRecorded');
        return redirect()->to(base_url('finance/transfers'))->with('success', $notice);
    }

    private function cashEventQuery(): string
    {
        $query = $this->request->getGet('event_q');
        return is_string($query) ? mb_substr(trim($query), 0, 120) : '';
    }

    private function cashEventDirection(): string
    {
        $direction = $this->request->getGet('event_direction');
        return in_array($direction, ['in', 'out'], true) ? $direction : '';
    }

    private function buildFinancialLedger(int $clinicId, ?string $startDate, string $endDate): array
    {
        return (new \App\Services\FinanceCashReadService($this->db, $clinicId))->ledger($clinicId, $startDate, $endDate);
    }

    private function clinicToday(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(settings()->get('timezone', 'Asia/Jerusalem')));
    }

    private function financeOverviewPeriod(): array
    {
        $today = $this->clinicToday();
        $start = $this->normalizeDateOnly($this->request->getGet('start_date')) ?? $today->format('Y-m-01');
        $end = $this->normalizeDateOnly($this->request->getGet('end_date')) ?? $today->format('Y-m-d');
        return $start <= $end ? [$start, $end] : [$end, $start];
    }

    /** Reports and the landing endpoint must apply the same missing-date rule. */
    public function getFinanceStats()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId || !$this->teamEarningsAllowed()) {
            return $this->response->setStatusCode(403)->setJSON(['error' => $clinicId ? 'TEAM_SUMMARY_FORBIDDEN' : 'TENANT_CONTEXT_REQUIRED']);
        }

        [$startDate, $endDate] = $this->financeOverviewPeriod();

        $overview = (new \App\Services\FinanceAnalysis($this->db))->read((int)$clinicId, $startDate, $endDate);
        $ledger = $overview['ledger'];
        $stats = $overview['stats'];
        $owner = $overview['owner_summary'];
        $openInvoicesBalance = $owner['customers_owe_us'];
        $openPayablesBalance = $owner['expense_payables'];
        $base = $ledger['reporting_currency'];
        $money = static fn($value) => $value === null || $base === 'UNKNOWN' ? lang('Finance.historicalBalanceUnavailable') : \App\Services\ProviderCurrencySummary::native($value, $base);
        $owed = $owner['clinic_owes_by_currency'];
        $owedLabel = $owed === null ? lang('Finance.historicalBalanceUnavailable') : implode(' / ', array_map(
            static fn($currency, $amount) => \App\Services\ProviderCurrencySummary::native($amount, $currency),
            array_keys($owed), array_values($owed)
        ));

        $response = [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'billed' => $owner['billed'],
            'money_received' => $owner['money_in'],
            'money_received_formatted' => $money($owner['money_in']),
            'money_paid' => $owner['money_out'],
            'money_paid_formatted' => $money($owner['money_out']),
            'patients_owe' => $owner['customers_owe_us'],
            'patients_owe_formatted' => $money($owner['customers_owe_us']),
            'recorded_funds' => $overview['treasury_closing']['total_liquid_funds'],
            'recorded_funds_formatted' => $money($overview['treasury_closing']['total_liquid_funds']),
            'clinic_owes' => $owner['we_owe_others'],
            'clinic_owes_by_currency' => $owed,
            'clinic_owes_formatted' => $owedLabel,
            'gross_collections' => $stats['gross_collections'],
            'gross_collections_formatted' => ($stats['gross_collections'] === null ? lang('Finance.providerCurrencyUnavailable') : $money($stats['gross_collections'])),
            'provider_paid_cash_total' => $stats['provider_paid_cash_total'],
            'provider_paid_cash_total_formatted' => \App\Services\ProviderCurrencySummary::format($stats['provider_cash_summary'], 'total_provider_paid_cash'),
            'provider_cash_currency_summary' => $stats['provider_cash_summary'],
            'expenses_paid' => $stats['expenses_paid'],
            'expenses_paid_formatted' => ($stats['expenses_paid'] === null ? lang('Finance.providerCurrencyUnavailable') : $money($stats['expenses_paid'])),
            'net_clinic_cash' => $stats['net_clinic_cash'],
            'net_clinic_cash_formatted' => ($stats['net_clinic_cash'] === null ? lang('Finance.providerCurrencyUnavailable') : $money($stats['net_clinic_cash'])),
            'outstanding_invoices' => $overview['receivable']['invoice_count'],
            'outstanding_invoices_balance' => $openInvoicesBalance,
            'outstanding_invoices_balance_formatted' => $money($openInvoicesBalance),
            'outstanding_payables' => $overview['payable']['expense_count'],
            'outstanding_payables_balance' => $openPayablesBalance,
            'outstanding_payables_balance_formatted' => $money($openPayablesBalance),
            'total_transactions' => $stats['total_transactions'],
        ];

        return $this->response->setJSON($response);
    }

    public function getMonthlyRevenue()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId || !$this->teamEarningsAllowed()) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $year = $this->request->getGet('year') ?? substr($this->dbClinicToday((int) $clinicId), 0, 4);

        if (!is_string($year) || !preg_match('/^[1-9][0-9]{3}$/D', $year)) {
            return $this->response->noCache()->setStatusCode(400)->setJSON(['error'=>'INVALID_YEAR']);
        }
        $revenue = $this->financeModel->getMonthlyRevenueByClinic($clinicId, $year);

        if ($revenue === null) {
            return $this->response->noCache()->setStatusCode(503)->setJSON(['error'=>lang('Studio.dashboardChartUnavailable')]);
        }
        return $this->response->setJSON($revenue);
    }

    public function resolveCommission(int $id)
    {
        if (!$this->canEditTeamFinance() || $this->payoutReviewScope() === null) return $this->response->setStatusCode(403);
        $back = redirect()->to(site_url('finance/payouts'));
        try {
            (new \App\Services\ProviderDifference($this->db))->resolve((int)session('active_clinic_id'),
                $this->resolveActorUserId(),$id,$this->request->getPost());
            return $back->with('success',lang('Finance.differenceSaved'));
        } catch (\Throwable $error) {
            log_message('warning','Commission resolution rejected: {type}', ['type'=>get_class($error)]);
            return $back->with('error',lang('Finance.differenceRetry'));
        }
    }

    public function providerPayouts()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$this->clinicWorkAllowed() || !$this->teamEarningsAllowed()) {
            return $this->response->setHeader('Cache-Control', 'private, no-store')->setStatusCode(403);
        }
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $this->response->setHeader('Cache-Control', 'private, no-store');
        $scope = $this->payoutReviewScope();
        if ($scope === null) {
            return $this->response->setStatusCode(403);
        }
        $payoutStats = $this->providerPayoutModel->getStatsByClinic((int) $clinicId);
        $canEdit = $this->canEditTeamFinance();
        $data = [
            'canEditTeamFinance' => $canEdit,
            'differences' => $canEdit ? (new \App\Services\ProviderDifference($this->db))->reviews((int)$clinicId,$this->resolveActorUserId()) : [],
            'title' => 'Provider Payouts',
            'reviewScope' => $scope,
            'outstandingReviews' => $canEdit ? $this->payoutReviews($scope) : [],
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
            if (!$clinicId || (!$this->clinicWorkAllowed() || !$this->teamEarningsAllowed())) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $pageScope = $this->request->getPost('scope');
            if (!is_string($pageScope) || $pageScope !== $this->payoutReviewScope()) {
                return $this->response->setStatusCode(403)->setJSON(['success' => false]);
            }

            $draw = intval($this->request->getPost('draw') ?? 1);
            $start = intval($this->request->getPost('start') ?? 0);
            $length = max(1, min(200, (int) ($this->request->getPost('length') ?? 100)));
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
                    'allocation_reference' => \App\Services\FinanceSettlementRequestService::allocationReference($row),
                    'currency' => \App\Services\ProviderCurrencySummary::currency($row['currency'] ?? null),
                    'gross_amount' => floatval($row['gross_amount'] ?? 0),
                    'provider_share_amount' => floatval($row['provider_share_amount'] ?? 0),
                    'clinic_share_amount' => floatval($row['clinic_share_amount'] ?? 0),
                    'provider_paid_amount' => floatval($row['provider_paid_amount'] ?? 0),
                    'provider_balance_due' => \App\Services\ProviderCurrencySummary::outstanding($row),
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
            log_message('error', 'PROVIDER_PAYOUT_LIST_FAILED');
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
        return $this->payProvider($id, false);
    }

    public function markProviderPayoutPaid($id)
    {
        return $this->payProvider($id, true);
    }

    private function payProvider($id, bool $full)
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId || (!$this->clinicWorkAllowed() || !$this->canEditTeamFinance())) {
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Authentication required.', 'csrf_token' => csrf_hash()]);
            }

            if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)) {
                return $this->settlementRejected('Studio.recordUnavailable');
            }
            $amount = $rawDate = null;
            if ($full) {
                // Older clients have no review attempt. A supplied attempt must still match this visit.
                $attempt = $this->request->getPost('attempt');
                if ($attempt !== null) {
                    $scope = $this->payoutReviewScope();
                    $entry = is_string($attempt) ? (session('payout_reviews')[$attempt] ?? null) : null;
                    if (!$scope || !$entry || $entry['scope'] !== $scope || $entry['record'] !== $this->payoutReviewRecord((int) $id)) {
                        return $this->response->setStatusCode(404)->setJSON(['success' => false]);
                    }
                }
            } else {
                $rawAmount = $this->request->getPost('amount');
                $amount = is_numeric($rawAmount) ? (float)$rawAmount : 0;
                if (!is_finite($amount) || round($amount, 2) <= 0) {
                    return $this->settlementRejected('Finance.invalidPaymentAmount');
                }
                $rawDate = $this->request->getPost('paid_date');
                if ($rawDate !== null && !is_string($rawDate)) {
                    return $this->settlementRejected('Finance.invalidSettlementDate');
                }
            }

            // Only an omitted date defaults to today. Old timestamp requests may replay but never write.
            $paidDate = $rawDate === null ? $this->dbClinicToday((int)$clinicId) : $this->strictDateOnly($rawDate);
            $dateValidForWrite = $paidDate !== null;
            if (!$dateValidForWrite) {
                if (!preg_match('/^(\d{4}-\d{2}-\d{2}) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $rawDate, $parts)
                    || !($paidDate = $this->strictDateOnly($parts[1]))) {
                    return $this->settlementRejected('Finance.invalidSettlementDate');
                }
            }
            $result = $this->financeMutationService->recordPayout(
                (int)$clinicId, (int)$id, $actorId, $amount,
                (string)($this->request->getPost('payment_method') ?? 'cash'),
                (string)($this->request->getPost('liquidity_account') ?? ''),
                $paidDate, $full ? 'Marked fully paid' : trim((string)($this->request->getPost('notes') ?? '')),
                $this->settlementInput(), $full ? 'provider_mark_paid' : 'provider_payment',
                dateValidForWrite: $dateValidForWrite
            );

            $notice = $full ? 'providerPayoutMarkedPaid' : 'providerPayoutPaymentRecorded';
            return $this->response->setJSON([
                'success' => true,
                'request_replayed' => $result['request_replayed'] ?? false,
                'settlement_result' => $result['settlement_result'] ?? null,
                'message' => lang('Finance.'.(!empty($result['already_paid']) ? 'alreadyPaidNotice' : $notice)),
                'csrf_token' => csrf_hash(),
            ]);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            return $this->settlementConflict($e);
        } catch (\DomainException $e) {
            return $this->response->setJSON(['success'=>false, 'message'=>$e->getMessage(), 'csrf_token'=>csrf_hash()]);
        } catch (\Throwable $e) {
            return $this->settlementFailure($e, $full ? 'provider_mark_paid' : 'provider_payment');
        }
    }

    private function isTransactionContextSafe(): bool
    {
        return (int) $this->db->transDepth === 0 && $this->db->transStatus() !== false;
    }

    private function lockOwnedFinanceRow(int $clinicId, int $id): ?array
    {
        $row = $this->financeMutationService->lockFinance($clinicId, $id);
        return $this->expenseAllowed($row['expense_category'] ?? null) ? $row : null;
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

            $row = $this->financeModel->visibleDocuments($this->teamEarningsAllowed('edit'))->where('clinic_id', (int) $clinicId)->find((int) $id);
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
            log_message('error', 'FINANCE_MARK_PAID_FAILED');
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Unable to mark the transaction as paid. Please try again.',
                'csrf_token' => csrf_hash(),
            ]);
        }
    }

    private function insertedReceiptId(): int
    {
        $id = (int) $this->financePaymentModel->getInsertID();
        if ($id <= 0) {
            throw new \RuntimeException('Missing finance receipt ID.');
        }
        return $id;
    }

    /** The caller owns exactly one transaction and the locked finance parent. */
    private function recordLockedFinancePayment(int $clinicId, array $finance, array $settlement, int $actorId, array $correction = []): int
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
            'liquidity_account' => $settlement['account'] ?? $this->resolveSettlementLiquidityAccount($finance, 'payment'),
            'payment_date' => $settlement['payment_date'],
            'notes' => $settlement['notes'],
            'created_by' => $actorId,
        ];
        if (FinancePaymentModel::supportsExchangeFields($this->db)) {
            $paymentData['currency'] = $settlement['currency'];
            $paymentData['amount_original'] = $settlement['amount_original'];
            $paymentData['exchange_rate'] = $settlement['exchange_rate'];
        }
        if (!$this->financePaymentModel->insert($paymentData)) {
            throw new \RuntimeException('Failed to add payment.');
        }
        $paymentId = (int) $this->financePaymentModel->getInsertID();
        if ($paymentId <= 0) { throw new \RuntimeException('Unable to identify recorded payment.'); }
        if (!$this->syncFinanceSettlementStatus((int) $finance['id'], $clinicId, $finance, $settlement['payment_date'])) {
            throw new \RuntimeException('Failed to update invoice settlement status.');
        }
        if (!$this->activityLogger->logFinanceActivity('payment', (int) $finance['id'],
            'Payment of ' . number_format((float) $settlement['amount_base'], 2) . ' added for ' . ($finance['transaction_id'] ?? $finance['id']),
            ['receipt_id' => $paymentId, 'booked_currency' => $settlement['base_currency']] + $correction)) {
            throw new \RuntimeException('Failed to record settlement audit.');
        }
        return $paymentId;
    }

    private function settlementFailure(\Throwable $error, string $operation)
    {
        if (!$error instanceof \DomainException) {
            log_message('error', 'Unable to confirm finance ' . $operation . '.');
            return $this->response->setStatusCode(503)->setJSON([
                'success' => false, 'message' => lang('Studio.financeUnconfirmed'), 'csrf_token' => csrf_hash(),
            ]);
        }
        if ($error->getMessage() === lang('Finance.bookingConflict')) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false, 'error' => 'SETTLEMENT_CURRENCY', 'message' => lang('Finance.bookingConflict'),
                'csrf_token' => csrf_hash(),
            ]);
        }
        $key = 'checkSettlement';
        foreach (['invalidPaymentAmount', 'invalidDocumentAmount', 'invalidDocumentRate', 'twoDecimalAmount', 'invalidSettlementDate'] as $candidate) {
            if ($error->getMessage() === lang('Finance.' . $candidate)) {
                $key = $candidate === 'invalidPaymentAmount' && $operation === 'refund' ? 'invalidRefundAmount' : $candidate;
                break;
            }
        }
        return $this->response->setJSON([
            'success' => false, 'message' => lang('Finance.' . $key), 'csrf_token' => csrf_hash(),
        ]);
    }

    private function settlementRejected(string $key)
    {
        return $this->response->setJSON(['success'=>false, 'message'=>lang($key), 'csrf_token'=>csrf_hash()]);
    }

    private function commitSettlement(array $claim, bool &$transactionStarted, string $notice, bool $hasReceipt = true, array $outcome = [], ?array $assistantDraft = null)
    {
        $result = $this->settlementRequests()->complete($claim, $outcome);
        // Only a commit of uncertain outcome needs recovery. Validation failures may be retried immediately.
        if ($assistantDraft !== null) {
            \App\Services\ClinicAssistantSession::rememberAttempt($assistantDraft['invoice']['invoice'], $assistantDraft);
        }
        if (!$this->db->transCommit()) {
            throw new \RuntimeException('Failed to commit settlement transaction.');
        }
        $transactionStarted = false;
        if ($hasReceipt) {
            $this->rememberSettlement($result);
        }
        return $this->response->setJSON([
            'success'=>true, 'request_replayed'=>false, 'settlement_result'=>$result,
            'message'=>lang($notice), 'csrf_token'=>csrf_hash(),
        ]);
    }

    public function addInvoicePayment($id)
    {
        return $this->settleInvoicePayment((int)$id);
    }

    public function confirmAssistantPayment()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $context = \App\Services\ClinicAssistantSession::current();
        $marker = $this->request->getPost('marker');
        $token = $this->request->getPost('token');
        if ($context && is_string($marker) && hash_equals($context['marker'], $marker)
            && \App\Services\ClinicAssistantSession::allows($context['grants'], 'payment')) {
            $draft = \App\Services\ClinicAssistantSession::read($context, $this->dbClinicToday($context['clinic']));
            if (isset($draft['wire']) && is_string($token) && hash_equals($draft['token'], $token)) {
                return $this->settleInvoicePayment($draft['invoice']['invoice'], $draft);
            }
        }
        return $this->response->setStatusCode(409)->setJSON(['success'=>false,
            'message'=>lang('Assistant.expired'), 'csrf_token'=>csrf_hash()]);
    }

    /** Both entry points use the same lock, request claim, settlement, audit and replay. */
    private function settleInvoicePayment(int $id, ?array $draft = null)
    {
        $transactionStarted = false;
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $actorId = $this->resolveActorUserId();
            if ($actorId <= 0) {
                return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => lang('Studio.financeDenied')]);
            }

            if (!$this->isTransactionContextSafe()) {
                return $this->settlementRejected('Finance.settlementConflictHelp');
            }

            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start settlement transaction.');
            }
            $transactionStarted = true;
            (new \App\Services\FinanceCreationGuard($this->db))->lockParents((int)$clinicId, $draft['invoice']['patient'] ?? null);
            $finance = $this->lockOwnedFinanceRow((int) $clinicId, (int) $id);
            if (!$finance || !in_array(($finance['transaction_type'] ?? ''), ['invoice', 'expense'], true)) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.settlementConflictHelp');
            }

            $wire = $draft['wire'] ?? null;
            if ($wire !== null) {
                $grants = (new \App\Services\PermissionService($this->db))->tenantGrants($actorId, (int)$clinicId, true, true);
                $patient = $this->patientModel->lockLivePatient((int)$clinicId, $draft['invoice']['patient']);
                if (($patient['status'] ?? null) !== 'active'
                    || trim($patient['first_name'].' '.$patient['last_name']).' · '.$patient['patient_id'] !== $draft['invoice']['label']
                    || !\App\Services\ClinicAssistantSession::allows($grants, 'payment')
                    || $finance['transaction_type'] !== 'invoice' || (int)$finance['patient_id'] !== $draft['invoice']['patient']
                    || $wire['payment_date'] !== $this->dbClinicToday((int)$clinicId) || $draft['expires'] <= time()) {
                    throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_STALE');
                }
                $requestClaim = $this->settlementRequests()->claim((int)$clinicId, $actorId, 'payment', [$id], $wire, $wire);
                if (!$requestClaim['replayed']) {
                    \App\Libraries\SettlementReview::submitted($id, 'payment', $wire);
                }
            } else {
                $requestClaim=$this->claimSettlement('payment',[(int)$id]);
            }
            if($requestClaim['replayed']){ $transactionStarted=false;return $this->replaySettlement($requestClaim); }

            $state = $this->financeSettlementService->getLockedSettlementState((int) $clinicId, $finance);
            $remaining = $state['remaining_base'];

            if ($remaining <= 0.0) {
                $requestResult=$this->settlementRequests()->complete($requestClaim,['already_paid'=>true]);
                if (!$this->db->transStatus()) throw new \RuntimeException('Unable to complete settlement outcome.');
                if ($draft !== null) \App\Services\ClinicAssistantSession::rememberAttempt($id, $draft);
                if(!$this->db->transCommit())throw new \RuntimeException('Unable to commit settlement outcome.');
                $transactionStarted=false;
                $this->rememberSettlement($requestResult);
                return $this->response->setJSON([
                    'success' => true,
                    'request_replayed'=>false,'settlement_result'=>$requestResult,
                    'message' => lang('Finance.alreadyPaidNotice'),
                    'csrf_token' => csrf_hash()
                ]);
            }

            $this->requireBookingCurrency((int) $clinicId, (int) $id, (string) settings()->get('currency', 'ILS'));
            $settlement = $this->normalizeFinanceSettlementInput($finance, $remaining, $wire);
            if ($wire !== null) {
                $account = $this->financeTreasuryService->defaultLiquidityAccount($settlement['payment_method'], 'in');
                if (!$account || $account !== $wire['liquidity_account'] || $settlement['base_currency'] !== $wire['currency']) {
                    throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_STALE');
                }
                $settlement['account'] = $account;
            }

            $this->recordLockedFinancePayment((int) $clinicId, $finance, $settlement, $actorId);

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.settlementConflictHelp');
            }

            return $this->commitSettlement($requestClaim, $transactionStarted, 'Finance.paymentRecordedNotice', assistantDraft: $draft);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            if($transactionStarted)$this->db->transRollback();
            return $this->settlementConflict($e);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                $this->db->transRollback();
            }
            return $this->settlementFailure($e, 'payment');
        }
    }

    public function refundInvoicePayment($id)
    {
        return $this->reverseInvoicePayment((int) $id, 'refund');
    }

    public function voidInvoicePayment($id, $paymentId)
    {
        return $this->reverseInvoicePayment((int) $id, 'void', (int) $paymentId);
    }

    public function correctInvoicePayment($id, $paymentId)
    {
        return $this->reverseInvoicePayment((int) $id, 'correct_payment', (int) $paymentId);
    }

    /** Refunds, cancellations and reviewed replacements share the same lock and audit boundary. */
    private function reverseInvoicePayment(int $id, string $operation, int $paymentId = 0)
    {
        $transactionStarted = false;
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            if ((int) $this->db->transDepth !== 0 || $this->db->transStatus() === false) {
                return $this->settlementRejected('Finance.settlementConflictHelp');
            }

            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start settlement transaction.');
            }
            $transactionStarted = true;
            try {
                (new \App\Services\TreasuryWriteGuard($this->db))->lockClinicAndAuthorize(
                    (int)$clinicId, $this->resolveActorUserId(), 'edit', definitions: true);
            } catch (\App\Services\FinanceSettlementConflict) {
                $this->db->transRollback();
                return $this->settlementRejected('ReceiptLink.unauthorized')->setStatusCode(403);
            }
            $finance = $this->lockOwnedFinanceRow((int) $clinicId, (int) $id);

            if (!$finance || ($finance['transaction_type'] ?? '') !== 'invoice') {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.settlementConflictHelp');
            }

            $correct = $operation === 'correct_payment';
            $actor = $this->resolveActorUserId();
            $input = $this->request->getPost();
            $review = $correct && ($input['stage'] ?? '') === 'review';
            if ($correct) {
                $access = new \App\Services\PermissionService($this->db);
                if (!$access->hasPermission($actor, 'finance', 'create') || !$access->hasPermission($actor, 'patients', 'view')) {
                    throw new FinanceSettlementConflict('RECEIPT_UNAUTHORIZED', 403);
                }
                if (!$review && ($input['stage'] ?? '') !== 'confirm') throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
            }
            $requestClaim = match (true) {
                $review => $this->settlementRequests()->correctionReview((int) $clinicId, $actor, $id),
                $operation === 'refund' => $this->claimSettlement('refund', [$id], [], false),
                default => $this->claimSettlement($operation, [$id], ['void_payment_id'=>$paymentId]),
            };
            if (!empty($requestClaim['replayed'])) {
                $transactionStarted = false;
                return $this->replaySettlement($requestClaim);
            }
            $reason = $this->request->getPost('notes');
            if (!is_string($reason) || !preg_match('/[^\s\p{C}]/u', $reason) || mb_strlen($reason) > 2000) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.correctionReasonRequired');
            }
            $reason = trim($reason);

            $payments = $requestClaim['snapshot']['state'][0]['payments'];
            $prepared = $operation === 'refund'
                ? $this->prepareRefund((int) $clinicId, $finance, $payments, $reason)
                : $this->prepareVoid((int) $clinicId, $finance, $payments, $reason, $paymentId);
            if (is_string($prepared)) {
                $this->db->transRollback();
                return $this->settlementRejected($prepared);
            }
            [$entry, $before, $bookedCurrency] = $prepared;
            $outcome = [];
            $new = null;
            if ($operation !== 'refund') {
                $source = array_column($payments, null, 'id')[$paymentId] ?? [];
                \App\Services\FinancePeriod::requireOpen($this->db, (int)$clinicId, $source['payment_date'] ?? null);
                if ($correct) {
                    [$original, $preview] = InvoicePaymentCorrection::review($this->db, $finance, $source, $entry,
                        $bookedCurrency, $input, $actor, $entry['payment_date'], $requestClaim['snapshot']['state'][0]['payouts']);
                    $wire = array_intersect_key($review ? $requestClaim : $input, array_flip(['request_key','settlement_revision']));
                    $proof = InvoicePaymentCorrection::proof($preview, $wire['request_key'], $wire['settlement_revision']);
                    if ($review) {
                        if (!$this->db->transStatus() || !$this->db->transRollback()) throw new \RuntimeException('Review failed.');
                        $transactionStarted = false;
                        return $this->response->setHeader('Cache-Control','no-store, private')->setJSON([
                            'success'=>true, 'preview'=>InvoicePaymentCorrection::visibleReview($preview), 'wire'=>$wire + ['proof'=>$proof], 'csrf_token'=>csrf_hash(),
                        ]);
                    }
                    if (!is_string($input['proof'] ?? null) || !hash_equals($proof, $input['proof'])) {
                        throw new FinanceSettlementConflict('SETTLEMENT_STALE');
                    }
                    $new = $preview['new'];
                    // Cancel the collection on its original day. Keep the audit and posting clock independent.
                    $entry['payment_date'] = $source['payment_date'];
                }
            }
            $display = number_format($entry['amount'], 2);
            if (!$this->financePaymentModel->insert($entry)) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.settlementConflictHelp');
            }

            $receiptId = $this->insertedReceiptId();
            if ($new) {
                $outcome = ['original_id'=>$paymentId, 'void_id'=>$receiptId, 'correction_date'=>$preview['today']];
            }
            $replaceOnInvoice = ($new['kind'] ?? '') === 'replace';
            if (!$replaceOnInvoice && !$this->syncFinanceSettlementStatus($id, (int) $clinicId, $finance)) {
                throw new \RuntimeException('Failed to refresh settlement.');
            }
            $after = $replaceOnInvoice ? ['balance_due'=>$preview['due_after']] : $this->lockOwnedFinanceRow((int) $clinicId, $id);
            if (!isset($after['balance_due'])) throw new \RuntimeException('Missing updated invoice balance.');
            if (($new['kind'] ?? '') === 'transfer') {
                $advance = ReceiptReplacement::post($this->db, $original, $new, $actor, $preview['today']);
                $outcome['advance_id'] = $advance;
                if (!$this->activityLogger->logFinanceActivity('create', $advance, 'Transferred payment', [
                    'source_finance_id'=>$id, 'settlement_request_id'=>$requestClaim['id'], 'booked_currency'=>$bookedCurrency,
                    'collection_operator'=>$preview['collection_operator'],
                ] + $outcome)) throw new \RuntimeException('Missing advance audit.');
            }
            if (!$this->activityLogger->logFinanceActivity(
                $correct ? 'void' : $operation,
                (int) $finance['id'],
                $operation === 'refund'
                    ? "Refund of $display recorded for invoice {$finance['transaction_id']}"
                    : "Payment {$paymentId} voided for amount $display on invoice {$finance['transaction_id']}",
                [
                    'receipt_id' => $receiptId, 'booked_currency' => $bookedCurrency,
                    'settlement_request_id' => $requestClaim['id'],
                    'audit_context' => ['channel' => 'web', 'at' => date(DATE_ATOM)],
                    'reason' => $reason, 'amount_base' => FinanceWebMoney::amount($entry['amount']),
                    'payment_date' => $entry['payment_date'],
                    'due_before' => FinanceWebMoney::amount($before['remaining_base']),
                    'due_after' => FinanceWebMoney::amount($after['balance_due']),
                    'related_payment_id' => $entry['related_payment_id'],
                    'payment_method' => $entry['payment_method'], 'liquidity_account' => $entry['liquidity_account'],
                ] + $outcome
            )) {
                throw new \RuntimeException('Failed to record settlement audit.');
            }

            if ($replaceOnInvoice) {
                $outcome['payment_id'] = $this->recordLockedFinancePayment((int) $clinicId, $finance, [
                    'amount_base'=>$new['amount'], 'amount_original'=>$new['amount'], 'exchange_rate'=>$source['exchange_rate'],
                    'currency'=>$bookedCurrency, 'base_currency'=>$bookedCurrency, 'payment_method'=>$new['method'],
                    'account'=>$new['account'], 'payment_date'=>$new['date'], 'notes'=>$reason,
                ], $actor, $outcome + ['settlement_request_id'=>$requestClaim['id'], 'collection_operator'=>$preview['collection_operator']]);
            }
            if ($new) {
                $saved = (new \App\Services\InvoiceCorrectionService($this->db))->position((int) $clinicId, $id, true);
                if ($saved['outstanding'] !== $preview['due_after'] || $saved['patient_credit'] !== $preview['credit_after']
                    || FinanceWebMoney::amount($saved['original']['balance_due']) !== $preview['due_after']) {
                    throw new \RuntimeException('Correction did not match the review.');
                }
            }
            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.settlementConflictHelp');
            }

            return $this->commitSettlement($requestClaim, $transactionStarted, 'Finance.' . $operation . 'RecordedNotice', outcome: $outcome);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            if($transactionStarted)$this->db->transRollback();
            return $this->settlementConflict($e);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                $this->db->transRollback();
            }
            return $this->settlementFailure($e, $operation);
        }
    }

    private function prepareRefund(int $clinicId, array $finance, array $payments, string $reason): array|string
    {
        $globalCashRemaining = $this->refundableInvoiceCash($clinicId, $finance);
        if ($globalCashRemaining <= 0) {
            return 'Finance.nothingToReverse';
        }

        $bookedCurrency = $this->requireBookingCurrency($clinicId, (int) $finance['id'], (string) settings()->get('currency', 'ILS'));
        // The claim already locked this invoice's full ledger. Never infer a receipt from an amount.
        $eligible = FinancePaymentModel::reversibleReceipts($payments, $globalCashRemaining);
        $isDocumentRefund = $this->request->getHeaderLine('X-Studio-Settlement') === 'document';
        $settlementInput = $this->settlementInput();
        $requestKey = (string) ($settlementInput['request_key'] ?? '');
        $refundBinding = \App\Libraries\SettlementReview::refundBinding((int) $finance['id'], $requestKey);
        if (in_array($refundBinding['status'], ['missing', 'expired'], true)
            || ($isDocumentRefund && $refundBinding['status'] === 'non_document')) {
            return 'ReceiptLink.selectedReceiptStale';
        }
        $serverBoundTarget = $refundBinding['status'] === 'targeted' ? $refundBinding['target_receipt_id'] : null;
        $rawExpected = $this->request->getPost('expected_receipt_id');
        $hasExpected = $rawExpected !== null && $rawExpected !== '';
        $expectedReceiptId = $hasExpected
            ? \App\Services\ClinicSchedulingSettings::positiveInt($rawExpected, PHP_INT_MAX)
            : null;
        $selected = $this->request->getPost('related_payment_id');
        if ($serverBoundTarget === null && !$hasExpected && ($selected === null || $selected === '') && count($eligible) === 1) {
            $selected = array_key_first($eligible);
        }
        $selectedId = is_scalar($selected)
            ? \App\Services\ClinicSchedulingSettings::positiveInt($selected, PHP_INT_MAX)
            : null;
        if ($serverBoundTarget !== null && (
            $selectedId !== $serverBoundTarget
            || ($hasExpected && $expectedReceiptId !== $serverBoundTarget)
            || !isset($eligible[$serverBoundTarget])
        )) {
            return 'ReceiptLink.selectedReceiptStale';
        }
        if ($hasExpected && ($expectedReceiptId === null || $selectedId !== $expectedReceiptId || !isset($eligible[$expectedReceiptId]))) {
            return 'ReceiptLink.selectedReceiptStale';
        }
        if ($selectedId === null || !isset($eligible[$selectedId])) {
            return 'Finance.selectRefundReceipt';
        }
        $relatedPaymentId = $selectedId;
        $selectedPaymentRow = null;
        foreach ($payments as $paymentCandidate) {
            if ((int) ($paymentCandidate['id'] ?? 0) === $relatedPaymentId) {
                $selectedPaymentRow = $paymentCandidate;
                break;
            }
        }
        $refundEvidenceIssue = $selectedPaymentRow === null
            ? 'reasonReversalEvidenceMissing'
            : FinancePaymentModel::reversalEvidenceIssue(
                $selectedPaymentRow,
                FinancePaymentModel::supportsExchangeFields($this->db),
                $this->getFinanceCurrencyOptions(),
                $this->financeTreasuryService,
                $bookedCurrency
            );
        if ($refundEvidenceIssue !== null) {
            return 'ReceiptLink.' . $refundEvidenceIssue;
        }
        $settlement = $this->normalizeFinanceSettlementInput($finance, (float) $eligible[$selected]['amount']);
        $amount = (float) $settlement['amount_base'];

        $today = $this->dbClinicToday($clinicId);
        $returnDate = $this->request->getPost('payment_date') === null ? $today : $settlement['payment_date'];
        $receiptDate = $eligible[$selected]['date'];
        if (!\App\Services\ClinicSchedulingSettings::validDate($receiptDate)
            || $returnDate < $receiptDate || $returnDate > $today) {
            return 'ReceiptLink.date';
        }

        // The outgoing method can differ from how the original funds arrived.
        $method = $this->request->getPost('payment_method');
        $account = $this->request->getPost('liquidity_account');
        $accounts = is_string($method) ? array_filter(FinanceTreasuryService::ACCOUNTS,
            fn (string $candidate): bool => $this->financeTreasuryService->isCompatibleLiquidityAccount(
                $method, 'out', $candidate, 'refund'
            )) : [];
        if (($account === null || $account === '') && count($accounts) === 1) {
            $account = reset($accounts);
        }
        if (!in_array($account, $accounts, true)) {
            return 'Finance.selectRefundAccount';
        }

        $before = $this->financeSettlementService->getLockedSettlementState($clinicId, $finance);
        $refundData = [
            'finance_id' => $finance['id'],
            'amount' => $amount,
            'type' => 'refund',
            'payment_method' => $settlement['payment_method'],
            'liquidity_account' => $account,
            'payment_date' => $returnDate,
            'notes' => $reason,
            'related_payment_id' => $relatedPaymentId,
            'created_by' => $this->resolveActorUserId()
        ];
        if (FinancePaymentModel::supportsExchangeFields($this->db)) {
            $refundData['currency'] = $settlement['currency'];
            $refundData['amount_original'] = $settlement['amount_original'];
            $refundData['exchange_rate'] = $settlement['exchange_rate'];
        }

        \App\Libraries\SettlementReview::submitted((int) $finance['id'], 'refund', $settlementInput, $isDocumentRefund);
        return [$refundData, $before, $bookedCurrency];
    }

    private function prepareVoid(int $clinicId, array $finance, array $payments, string $reason, int $paymentId): array|string
    {
        $this->initPermissionService();
        $actor = $this->resolveActorUserId();
        $today = $this->dbClinicToday($clinicId);
        $payment = array_column($payments, null, 'id')[$paymentId] ?? null;
        if (!$payment || ($payment['type'] ?? 'payment') !== 'payment') {
            return 'Finance.settlementConflictHelp';
        }
        if (!\App\Services\ReceiptReplacement::ownsPaymentToday($payment, $actor, $today)
            && !\App\Services\ReceiptReplacement::mayCorrectOthers($this->permissionService, $actor)) {
            return 'ReceiptLink.ownDayOnly';
        }

        $refunded = $this->financePaymentModel->getRelatedAdjustmentsTotal($clinicId, (int) $paymentId);
        $receiptRemaining = FinancePaymentModel::receiptRemaining((float) $payment['amount'], $refunded);
        if ($receiptRemaining <= 0) {
            return 'Finance.nothingToReverse';
        }

        // Cap void by BOTH selected receipt un-reversed remainder AND invoice net actual cash remaining
        $globalCashRemaining = $this->refundableInvoiceCash($clinicId, $finance);
        $eligible = FinancePaymentModel::reversibleReceipts($payments, $globalCashRemaining);
        $voidAmount = (float)($eligible[(int)$paymentId]['amount'] ?? 0);
        if ($voidAmount <= 0) {
            return 'Finance.nothingToReverse';
        }

        $bookedCurrency = $this->requireBookingCurrency($clinicId, (int) $finance['id'], (string) settings()->get('currency', 'ILS'));
        $supportsFx = FinancePaymentModel::supportsExchangeFields($this->db);
        $allowedCurrencies = $this->getFinanceCurrencyOptions();
        $voidEvidenceIssue = FinancePaymentModel::reversalEvidenceIssue(
            $payment,
            $supportsFx,
            $allowedCurrencies,
            $this->financeTreasuryService,
            $bookedCurrency
        );
        if ($voidEvidenceIssue !== null) {
            return 'ReceiptLink.' . $voidEvidenceIssue;
        }
        $before = $this->financeSettlementService->getLockedSettlementState($clinicId, $finance);
        $voidData = [
            'finance_id' => $finance['id'],
            'amount' => round($voidAmount, 2),
            'type' => 'void',
            'payment_method' => $payment['payment_method'],
            'liquidity_account' => $payment['liquidity_account'],
            'payment_date' => $today,
            'notes' => $reason,
            'related_payment_id' => (int) $paymentId,
            'created_by' => $actor
        ];
        if ($supportsFx) {
            $voidRate = self::settlementRate((float) $payment['exchange_rate']);
            $voidData['currency'] = \App\Services\ProviderCurrencySummary::currency((string) $payment['currency']);
            // A rounded booking cannot recover the original cents. Only an untouched
            // receipt reversed in full carries its original amount across unchanged.
            $original = $payment['amount_original'];
            $fullFxVoid = $refunded === 0.0 && $voidData['amount'] === (float) $payment['amount']
                && $voidData['currency'] !== $bookedCurrency;
            $voidData['exchange_rate'] = $fullFxVoid ? $payment['exchange_rate'] : $voidRate;
            $voidData['amount_original'] = $fullFxVoid ? $original : round($voidAmount / $voidRate, 2);
            if ($voidData['amount_original'] <= 0 || $voidData['amount_original'] > 9999999999999.99) {
                throw new \DomainException(lang('Finance.invalidDocumentAmount'));
            }
        }
        return [$voidData, $before, $bookedCurrency];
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
                return $this->settlementRejected('Finance.errorClosingBalance');
            }

            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Unable to start settlement transaction.');
            }
            $transactionStarted = true;
            (new \App\Services\FinanceCreationGuard($this->db))->lockParents((int)$clinicId);
            $finance = $this->lockOwnedFinanceRow((int) $clinicId, (int) $id);
            if (!$finance || ($finance['transaction_type'] ?? '') !== 'invoice') {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.settlementConflictHelp');
            }

            $requestClaim=$this->claimSettlement('close_balance',[(int)$id]);
            if($requestClaim['replayed']){ $transactionStarted=false;return $this->replaySettlement($requestClaim); }
            $reason = $this->request->getPost('reason');
            if (!is_string($reason) || !preg_match('/[^\s\p{C}]/u', $reason) || mb_strlen($reason) > 2000) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.correctionReasonRequired');
            }
            $reason = trim($reason);

            $state = $this->financeSettlementService->getLockedSettlementState((int) $clinicId, $finance);
            $remaining = (float) $state['remaining_base'];

            if ($remaining <= 0) {
                $this->db->transRollback();
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Finance.noBalanceToWaive'),
                    'csrf_token' => csrf_hash()
                ]);
            }
            $bookedCurrency = (new \App\Services\FinanceBookedCurrency($this->db))->requireCompatible((int) $clinicId, (int) $id, (string) settings()->get('currency', 'ILS'));

            $adjustmentData = [
                'finance_id' => $finance['id'],
                'amount' => $remaining,
                'type' => 'adjustment',
                'payment_method' => $finance['payment_method'] ?? 'other',
                'liquidity_account' => null,
                'payment_date' => $this->dbClinicToday((int) $clinicId),
                'notes' => $reason,
                'created_by' => $this->resolveActorUserId(),
            ];
            if (FinancePaymentModel::supportsExchangeFields($this->db)) {
                $adjustmentData['currency'] = settings()->get('currency', 'ILS');
                $adjustmentData['amount_original'] = $remaining;
                $adjustmentData['exchange_rate'] = 1;
            }

            if (!$this->financePaymentModel->insert($adjustmentData)) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.errorClosingBalance');
            }

            $receiptId = $this->insertedReceiptId();
            $written = $this->financePaymentModel->where([
                'clinic_id' => $clinicId, 'finance_id' => $finance['id'], 'id' => $receiptId,
            ])->first();
            if (($written['type'] ?? null) !== 'adjustment') {
                throw new \RuntimeException('The payment schema cannot record an adjustment.');
            }
            if (!$this->syncFinanceSettlementStatus((int) $finance['id'], (int) $clinicId)) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.errorClosingBalance');
            }

            $after = $this->lockOwnedFinanceRow((int) $clinicId, (int) $id);
            if (!isset($after['balance_due'])) {
                throw new \RuntimeException('Missing updated invoice balance.');
            }
            if (!$this->activityLogger->logFinanceActivity(
                'write_off',
                (int) $finance['id'],
                "Invoice balance of " . number_format($remaining, 2) . " closed via write-off/credit for " . ($finance['transaction_id'] ?? $finance['id']),
                [
                    'receipt_id' => $receiptId, 'booked_currency' => $bookedCurrency,
                    'settlement_request_id' => $requestClaim['id'],
                    'audit_context' => ['channel' => 'web', 'at' => date(DATE_ATOM)],
                    'reason' => $reason, 'amount_base' => FinanceWebMoney::amount($remaining),
                    'payment_date' => $adjustmentData['payment_date'],
                    'due_before' => FinanceWebMoney::amount($state['remaining_base']),
                    'due_after' => FinanceWebMoney::amount($after['balance_due']),
                ]
            )) {
                throw new \RuntimeException('Failed to record settlement audit.');
            }

            if ($this->db->transStatus() === false) {
                $this->db->transRollback();
                return $this->settlementRejected('Finance.errorClosingBalance');
            }

            return $this->commitSettlement($requestClaim, $transactionStarted, 'Finance.balanceWaived', false);
        } catch (\App\Services\FinanceSettlementConflict $e) {
            if($transactionStarted)$this->db->transRollback();
            return $this->settlementConflict($e);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                $this->db->transRollback();
            }
            log_message('error', 'INVOICE_CLOSE_BALANCE_FAILED');
            return $this->settlementRejected('Finance.errorClosingBalance');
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

    private function syncFinanceSettlementStatus(int $financeId, int $clinicId, ?array $lockedFinance = null, ?string $settledOn = null): bool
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
            if ($corrections->supportsSchema() || $corrections->hasEffects($clinicId, $financeId, true)) {
                $position = $corrections->position($clinicId, $financeId, true);
                $balanceDue = (float) $position['remaining_base'];
            }
            (new \App\Services\ProviderEarnings($this->db))->refresh($clinicId, $financeId, $position ?? null);
        }

        $status = 'pending';
        if ($balanceDue <= 0.0) {
            $status = 'paid';
        } elseif (!empty($finance['due_date']) && strtotime($finance['due_date']) < strtotime($this->dbClinicToday($clinicId))) {
            $status = 'overdue';
        } elseif (($settledTotal > 0.0 || ($position['incoming_base'] ?? 0) > 0) && $balanceDue > 0.0) {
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
            $updateData['paid_date'] = $settledOn ?? $this->dbClinicToday($clinicId);
        }

        return (bool) $this->db->table('finances')
            ->where('clinic_id', $clinicId)
            ->where('id', $financeId)
            ->update($updateData);
    }

    /** Only offer a line already selectable in the authorized correction form. */
    private function chargeReviewTargets(int $clinic, array $invoice, array $lines, string $unit): array
    {
        $config = config('InvoiceCorrections');
        $affected = array_column(array_filter($lines, static fn($line) => !empty($line['entered_in_error'])), 'id');
        if (!$config->enabled || $config->documentMode !== 'operational' || !$this->clinicWorkAllowed()
            || !$this->hasActorPermission('finance', 'view')) return [];

        $service = new \App\Services\InvoiceCorrectionService($this->db);
        if (!$service->supportsSchema()) return [];
        $id = (int)$invoice['id'];
        try {
            $position = $service->position($clinic, $id);
            $review = ['history'=>!empty($position['corrections'])];
            if (!$affected || $invoice['payment_status'] === 'cancelled' || !$service->mayChangePrice($position['original'], $this->resolveActorUserId())
                || !$this->hasActorPermission('finance', 'edit') || !$this->hasActorPermission('finance', 'create')
                || empty((new \App\Services\FinanceBookedCurrency($this->db))->compatibleActions($clinic, [$invoice], $unit)[$id])) {
                return $review;
            }
            $targets = [];
            foreach ($service->priceLines($position, $unit) as $key => $line) {
                if (in_array((int)$key, $affected) && (float)$line['price'] > 0) $targets[(int)$key] = $key;
            }
            return $review + ['targets'=>$targets];
        } catch (\DomainException) {
            return [];
        }
    }

    /** Legacy free text can contain copied chart labels. Redact the display copy only. */
    private function reviewInvoiceSource(array &$finance, ?array &$examination, array $lines): bool
    {
        if ((!array_filter(array_column($lines, 'entered_in_error'))
            && !(new \App\Services\MoneyTrailService($this->db))->documentNeedsReview($finance))) {
            return false;
        }
        $examination = null;
        $finance = \App\Services\MoneyTrailService::concealDocument($finance);
        return true;
    }

    public function generateInvoice($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $finance = $this->visibleDocument((int)$clinicId, $id);
        [$finance, $patient, $examination] = $this->documentContext((int)$clinicId, $finance);
        $payments = [];
        $bookedUnit = $this->editBaseCurrency((int) $clinicId, $finance);
        if ($finance['transaction_type'] === 'invoice'
            || ($finance['transaction_type'] === 'expense' && ($finance['source_entity_type'] ?? '') !== 'inventory_usage')) {
            $payments = (new \App\Services\MoneyTrailService($this->db))->documentPayments((int) $clinicId, (int) $finance['id']);
        }

        $receiptLinks = \App\Services\ReceiptAllocation::printHistory($this->db, (int)$clinicId, (int)$id);
        $standaloneReceipt = null;
        if ($finance['transaction_type'] === 'payment') {
            if ($receiptLinks) {
                $payments = array_map(static function (array $row): array {
                    // Keep internal correction reasons/notes off patient-facing printouts.
                    $row['notes'] = null;
                    return $row;
                }, (new \App\Services\MoneyTrailService($this->db))->documentPayments((int)$clinicId, (int)$finance['id']));
                $standaloneReceipt = \App\Services\StandaloneReceiptProjection::withHistory(
                    (int) $clinicId, $finance + ['booked_currency' => $bookedUnit], $receiptLinks, $payments
                )['standalone_receipt'];
            } else {
                $finance = (new \App\Services\StandaloneReceiptProjection($this->db))
                    ->withBalances([$finance + ['booked_currency' => $bookedUnit]], (int) $clinicId)[0];
            }
        }
        $billedClinicalChargeLines = $this->chargeLineService->getRowsForFinance((int) $clinicId, (int) $finance['id']);
        $sourceReviewRequired = $this->reviewInvoiceSource($finance, $examination, $billedClinicalChargeLines);
        $data = [
            'sourceReviewRequired' => $sourceReviewRequired,
            'receipt_links' => $receiptLinks,
            'standalone_receipt' => $standaloneReceipt,
            'billed_clinical_charge_lines' => $billedClinicalChargeLines,
            'finance' => $finance,
            'patient' => $patient,
            'examination' => $examination,
            'payments' => $payments,
            'clinic' => settings()->getClinicInfo(),
            'booked_unit' => $bookedUnit,
            'currentInvoice' => $this->currentInvoice((int) $clinicId, $finance, $payments, $bookedUnit),
            'receipt_balances' => (new \App\Services\InvoiceReceiptHistory($this->db))
                ->balances((int) $clinicId, $finance, $payments, $bookedUnit),
            'base_currency' => settings()->get('currency', 'ILS'),
        ];
        // A single receipt is a passive copy of one posted payment. Keep the existing
        // full invoice print, archive and request identity independent of this GET.
        $receiptId = $this->request->getGet('receipt');
        if ($receiptId !== null) {
            $receipt = is_string($receiptId) && preg_match('/^[1-9][0-9]*$/D', $receiptId)
                ? (array_column($payments, null, 'id')[$receiptId] ?? null) : null;
            if ($this->request->is('post') || $finance['transaction_type'] !== 'invoice'
                || ($receipt['type'] ?? null) !== 'payment' || !$patient) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            return $this->response->noCache()->setContentType('text/html')
                ->setBody(view('finance/receipt', ['receipt_links' => []] + $data + ['receipt' => $receipt]));
        }
        $scan = $this->documentAttachment((int) $clinicId, $finance, $patient);
        $data['scanId'] = (int) ($scan['id'] ?? 0);
        $action = $data['scanId'] > 0
            ? '<a class="print-download" href="' . esc(base_url('file/download/' . $data['scanId']), 'attr')
                . '">' . esc(lang('Finance.downloadCheckScan')) . '</a>'
            : '';

        $reference = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $finance['transaction_id']);
        return $this->printDocument(view('finance/invoice', $data), "invoice_{$reference}.html",
            (int) $clinicId, 'finance', (int) $finance['id'], 'invoice_print', $action);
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
            $start = max(0, (int) $request->getPost('start'));
            $length = max(1, min(100, (int) ($request->getPost('length') ?? 100)));

            // Handle search parameter
            $searchParam = $request->getPost('search');
            $searchValue = '';
            if (is_array($searchParam) && is_string($searchParam['value'] ?? null)) {
                $searchValue = mb_substr(\App\Libraries\PersonNameSearch::normalize($searchParam['value']), 0, 120);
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
            $team = $this->teamEarningsAllowed();
            $totalRecords = $this->financeModel->visibleDocuments($team)->countFinancesByClinic($clinicId);

            // If no finances exist, return empty result
            if ($totalRecords == 0) {
                return $this->response->setJSON([
                    'draw' => $draw,
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => []
                ]);
            }

            // Match FinanceModel::applyDirectorySearch(): strict empty check so '0' stays a search term.
            $filteredRecords = $searchValue === ''
                ? $totalRecords
                : $this->financeModel->visibleDocuments($team)->countFinancesByClinic($clinicId, $searchValue);

            // Get data
            $finances = $this->financeModel->visibleDocuments($team)->getFinancesByClinic($clinicId, $length, $start, $searchValue, $orderColumnName, $orderDir);
            $canEdit = $this->hasActorPermission('finance', 'edit');
            $salaryEdit = $canEdit && $team && $this->teamEarningsAllowed('edit');
            $canCorrectList = $canEdit
                && $this->clinicWorkAllowed()
                && \App\Services\ReceiptAllocation::writesEnabled();
            $projection = new \App\Services\StandaloneReceiptProjection($this->db);
            $children = $canCorrectList ? $projection->ledgerPayments($finances, (int) $clinicId) : null;
            $finances = $projection->withBalances($finances, (int) $clinicId, $children);
            $today = $canCorrectList ? $this->dbClinicToday((int) $clinicId) : null;
            $advisoryReasons = $canCorrectList
                ? (new \App\Services\ReceiptAllocation($this->db))->batchLedgerRestrictions((int) $clinicId, $finances, $today, $children)
                : [];

            $expenses = array_filter($finances, static fn($row) => $row['transaction_type'] === 'expense');
            $invoices = array_filter($finances, static fn($row) => $row['transaction_type'] === 'invoice');
            $obligationRead = new \App\Services\FinanceObligationReadService($this->db);
            $actions = $canEdit ? $obligationRead->payableActions((int) $clinicId, array_column($expenses, 'id'), $salaryEdit) : [];
            $invoiceActions = $invoices
                ? $obligationRead->invoiceActions(
                    (int) $clinicId,
                    $invoices,
                    (string) settings()->get('currency', 'ILS'),
                    $today ?? $this->dbClinicToday((int) $clinicId)
                )
                : [];
            $data = [];
            foreach ($finances as $finance) {
                $amount = floatval($finance['correction_position']['corrected_charge'] ?? $finance['total_amount'] ?? ($finance['amount'] - ($finance['discount_amount'] ?? 0) + ($finance['tax_amount'] ?? 0)));
                $type = (string) ($finance['transaction_type'] ?? '');
                $isOutflow = in_array($type, ['refund', 'expense'], true);
                $signedAmount = $isOutflow ? -$amount : $amount;
                $booked = \App\Services\ProviderCurrencySummary::currency($finance['booked_currency'] ?? null);
                $receiptStatus = \App\Services\StandaloneReceiptProjection::status($finance, $booked);
                $effectiveStatus = $receiptStatus['effective'] ? $receiptStatus['key'] : ($finance['payment_status'] ?? '');
                [$amountOriginal, $originalCurrency, $exchangeRate, $hasOriginalCurrencyDelta]
                    = FinanceWebMoney::original($finance, $amount, $booked);
                $displayName = trim(($finance['first_name'] ?? '') . ' ' . ($finance['last_name'] ?? ''));
                if ($displayName === '') {
                    $displayName = (string) ($finance['counterparty_name'] ?? 'General');
                }
                $rowData = [
                    'id' => intval($finance['id'] ?? 0),
                    'transaction_id' => $finance['transaction_id'] ?? ('TXN-' . str_pad($finance['id'], 6, '0', STR_PAD_LEFT)),
                    'patient_name' => $displayName,
                    'phone' => $finance['phone'] ?? '',
                    'transaction_type' => $finance['transaction_type'] ?? '',
                    'amount' => $signedAmount,
                    'amount_formatted' => \App\Services\ProviderCurrencySummary::native($signedAmount, $booked),
                    'amount_original' => $amountOriginal,
                    'amount_original_currency' => $originalCurrency,
                    'amount_original_formatted' => $hasOriginalCurrencyDelta ? number_format($amountOriginal, 2) . ' ' . $originalCurrency : null,
                    'exchange_rate' => $exchangeRate,
                    'rate_display' => FinanceWebMoney::historicalRate($exchangeRate),
                    'has_original_currency_delta' => $hasOriginalCurrencyDelta,
                    'can_record_payment' => $type === 'expense' ? ($actions[$finance['id']] ?? false)
                        : ($type === 'invoice' ? ($invoiceActions[$finance['id']] ?? false) : false),
                    'balance_due' => isset($finance['balance_due']) ? (float) $finance['balance_due'] : null,
                    'payment_status' => $effectiveStatus,
                    'description' => $finance['description'] ?? '',
                    'created_at' => $finance['created_at'] ?? '',
                    'created_at_formatted' => formatDateTime($finance['created_at'] ?? ''),
                    'patient_id' => intval($finance['patient_id'] ?? 0),
                    'patient_number' => $finance['patient_number'] ?? '',
                    'gender' => $finance['gender'] ?? 'other',
                    'counterparty_name' => $finance['counterparty_name'] ?? '',
                    'expense_category' => strtolower(trim((string) ($finance['expense_category'] ?? ''))),
                    'subject_type' => ($type === 'expense') ? 'counterparty' : 'patient',
                    'edit_mode' => !$salaryEdit && strtolower(trim((string) ($finance['expense_category'] ?? ''))) === 'salaries'
                        ? 'locked' : \App\Services\ReceiptAllocation::editMode($type, !empty($finance['standalone_receipt'])),
                    'can_correct_receipt' => $canCorrectList && $type === 'payment'
                        && empty($advisoryReasons[(int) ($finance['id'] ?? 0)])
                        && empty($finance['standalone_receipt_ambiguous'])
                        && strtolower((string) ($finance['payment_status'] ?? '')) !== 'cancelled',
                    'correct_url' => site_url('finance/' . (int) ($finance['id'] ?? 0)) . '?correct=1#receipt-links',
                ];
                if ($receiptStatus['effective']) {
                    $rowData['payment_status_label'] = lang($receiptStatus['label_key']);
                    $rowData['receipt_net_formatted'] = $receiptStatus['unknown']
                        ? lang('Finance.historicalBalanceUnavailable')
                        : \App\Services\ProviderCurrencySummary::native($receiptStatus['net_base'], $receiptStatus['currency']);
                    if (!$receiptStatus['unknown'] && $receiptStatus['void_base'] !== '0.00') {
                        $rowData['receipt_voided_formatted'] = \App\Services\ProviderCurrencySummary::native($receiptStatus['void_base'], $receiptStatus['currency']);
                    }
                    if (!$receiptStatus['unknown'] && $receiptStatus['refund_base'] !== '0.00') {
                        $rowData['receipt_refunded_formatted'] = \App\Services\ProviderCurrencySummary::native($receiptStatus['refund_base'], $receiptStatus['currency']);
                    }
                }
                $data[] = $rowData;
            }

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'ledger_ref' => \App\Libraries\PatientHistoryReturn::rememberFinance(session(), $searchValue, $start, $length, $orderColumn . ':' . $orderDir),
                'data' => $data
            ]);

        } catch (\Exception $e) {
            log_message('error', 'FINANCE_TABLE_FAILED');
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'An error occurred while loading data: ' . $e->getMessage()
            ]);
        }
    }

    private function validExport(array $input): bool
    {
        // PHP normally collapses repeated form keys to the last value.
        $body = (string) $this->request->getBody();
        $media = strtolower(trim(explode(';', $this->request->getHeaderLine('Content-Type'))[0]));
        if ($media !== '' && $media !== 'application/x-www-form-urlencoded') {
            return false;
        }
        if ($body !== '') {
            $seen = [];
            foreach (explode('&', $body) as $pair) {
                $key = urldecode(explode('=', $pair, 2)[0]);
                if (isset($seen[$key]) || !preg_match('/^[a-zA-Z0-9_]+$/D', $key)) {
                    return false;
                }
                $seen[$key] = true;
            }
        }
        $cash = ($input['include_all_events'] ?? '') === '1';
        $fields = ['detail', 'format', 'export_request', 'start_date', 'end_date', 'include_all_events', csrf_token()];
        $allowed = array_merge($fields, $cash ? ['event_direction', 'event_q'] : ['status', 'ids', 'all_history']);
        if (array_diff(array_keys($input), $allowed) || array_filter($input, static fn($v) => !is_string($v))
            || (isset($input['detail']) && ($cash ? !isset(FinanceCashReadService::DETAILS[$input['detail']])
                : ($input['detail'] !== 'billed' || array_intersect_key($input, array_flip(['status','ids','all_history'])))))
            || ($input['format'] ?? 'csv') !== 'csv'
            || !preg_match('/^[a-f0-9]{32}$/D', $input['export_request'] ?? '')
            || !in_array($input['include_all_events'] ?? '', ['0','1'], true)
            || !in_array($input['event_direction'] ?? '', ['', 'in', 'out'], true)
            || !mb_check_encoding($input['event_q'] ?? '', 'UTF-8') || mb_strlen($input['event_q'] ?? '') > 120
            || (isset($input['status']) && !in_array($input['status'], ['pending','paid','partial','overdue','cancelled'], true))) {
            return false;
        }
        if (isset($input['ids']) && !\App\Services\FinanceExportSelection::valid($input['ids'])) {
            return false;
        }
        if (isset($input['all_history'])) {
            return $input['all_history'] === '1' && !isset($input['start_date']) && !isset($input['end_date']);
        }
        foreach (['start_date', 'end_date'] as $field) {
            if (!preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $input[$field] ?? '', $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return false;
            }
        }
        return $input['start_date'] <= $input['end_date'];
    }

    public function export()
    {
        $clinic = (int) session()->get('active_clinic_id');
        $actor = $this->resolveActorUserId();
        if (!$clinic || !$actor || !$this->teamEarningsAllowed('export') || !$this->hasActorPermission('finance', 'export')) {
            return $this->response->setStatusCode(403);
        }
        if (!$this->planGuard->canExportFinanceCsv($clinic)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $input = $this->request->getPost();
        if ($this->request->getGet() || !$this->validExport($input)) {
            return $this->response->setStatusCode(400)->setBody(lang('Finance.exportFailed'));
        }
        $cash = $input['include_all_events'] === '1';
        $purpose = $cash ? 'finance_ledger_export' : 'finance_export';
        $start = $input['start_date'] ?? '';
        $end = $input['end_date'] ?? '';
        $query = trim($input['event_q'] ?? '');
        $direction = $input['event_direction'] ?? '';
        $detail = $input['detail'] ?? '';
        $identity = hash('sha256', serialize([$clinic, $actor, $purpose, $start, $end, $query, $direction,
            $input['status'] ?? '', $input['ids'] ?? '', $input['export_request'], ...($detail === '' ? [] : [$detail])]));
        // Session locking serializes retries. Never retry an ambiguous storage failure.
        $claims = session()->get('finance_exports') ?? [];
        if (array_key_exists($identity, $claims)) {
            $claim = $claims[$identity];
            if ($claim === 'denied') {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            return is_int($claim) && $claim > 0 ? redirect()->to(base_url('file/download/' . $claim))
                : $this->response->setStatusCode(409)->setBody(lang('Finance.exportFailed'));
        }

        try {
            $claims[$identity] = 0;
            session()->set('finance_exports', $claims);
            $name = $cash
                ? "financial_cash_report_{$start}_to_{$end}_" . date('H-i-s') . '.csv'
                : 'finance_document_export_' . date('Y-m-d_H-i-s') . '.csv';
            $chunks = match (true) {
                $cash => $this->cashExport($clinic, $start, $end, $query, $direction, $detail),
                $detail === 'billed' => $this->billingExport($clinic, $start, $end),
                default => $this->generateCSVContent($this->exportDocuments($clinic, $start, $end, $input), $start, $end),
            };
            $file = $this->storageService->storeFinanceCsv($chunks, $name, $clinic, $purpose);
            $claims[$identity] = (int) $file['id'];
            session()->set('finance_exports', $claims);
            return redirect()->to(base_url('file/download/' . $file['id']));
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $denied) {
            $claims[$identity] = 'denied';
            session()->set('finance_exports', $claims);
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        } catch (\Throwable) {
            log_message('error', 'FINANCE_EXPORT_FAILED');
            return $this->response->setStatusCode(409)->setBody(lang('Finance.exportFailed'));
        }
    }

    /** Deferred until StorageService opens its read-only repeatable-read snapshot. */
    private function exportDocuments(int $clinic, string $start, string $end, array $input): \Generator
    {
        $unit = (new \App\Services\FinanceBookedCurrency($this->db))->document($clinic, 'finances.id', 'finances.created_at');
        $before = null;
        $batchSize = 100;
        $selection = isset($input['ids']) ? \App\Services\FinanceExportSelection::batches($input['ids'], $batchSize) : null;
        do {
            $documents = $this->financeModel->forClinic($clinic)
                ->select('finances.*, patients.first_name, patients.last_name')
                ->select("$unit AS booked_currency", false)
                ->join('patients', 'patients.id = finances.patient_id AND patients.clinic_id = finances.clinic_id', 'left');
            if ($start !== '') {
                $documents->where('finances.transaction_date >=', $start)->where('finances.transaction_date <=', $end);
            }
            if (isset($input['status'])) {
                $documents->where('finances.payment_status', $input['status']);
            }
            if ($selection) {
                $documents->whereIn('finances.id', $selection->current());
                $selection->next();
            }
            if ($before !== null) {
                $documents->where('finances.id <', $before);
            }
            $batch = $documents->orderBy('finances.id', 'DESC')->findAll($batchSize);
            foreach ((new \App\Services\MoneyTrailService($this->db))->displayDocuments($clinic, $batch) as $row) {
                $before = $row['id'];
                yield $row;
            }
            $full = $selection ? $selection->valid() : count($batch) === $batchSize;
            unset($batch);
        } while ($full);
    }

    private function billingExport(int $clinic, string $start, string $end): \Generator
    {
        yield "\xEF\xBB\xBF";
        yield $this->csvRow([lang('Finance.billedThisPeriod'), $start, $end]);
        yield $this->csvRow([lang('Finance.invoice'), lang('Finance.transactionDate'), lang('Finance.amount'), lang('Finance.bookedCurrency')]);
        $reader = new FinanceObligationReadService($this->db);
        for ($offset = 0; ; $offset += 100) {
            $rows = $reader->billedInvoices($clinic, $start, $end, 100, $offset);
            foreach ($rows as $row) {
                $unit = \App\Services\ProviderCurrencySummary::currency($row['booked_currency'] ?? null);
                yield $this->csvRow([$row['transaction_id'], $row['issued_on'], $row['billed'] ?? lang('Finance.historicalBalanceUnavailable'),
                    $unit === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $unit], [2]);
            }
            if (count($rows) < 100) break;
        }
    }

    private function cashExport(int $clinic, string $start, string $end, string $query, string $direction, string $detail): \Generator
    {
        // The shared cash reader still materializes the whole window before filtering.
        $ledger = $this->buildFinancialLedger($clinic, $start, $end);
        $events = FinanceCashReadService::filterEvents($ledger['rows'], $query, $direction, $detail);
        yield from $this->generateLedgerCSVContent($events, $start, $end, $ledger['summary']['undated_expense_cash']);
    }

    private function csvRow(array $cells, array $numeric = []): string
    {
        foreach ($cells as $index => $cell) {
            if (is_string($cell) && !(in_array($index, $numeric, true) && is_numeric($cell))
                && preg_match('/^[\p{Z}\p{C}\s]*[=+@-]/u', $cell)) {
                $cells[$index] = "'" . $cell;
            }
        }
        $stream = fopen('php://memory', 'w+b');
        if (!$stream) {
            throw new \RuntimeException('CSV buffer unavailable.');
        }
        try {
            $size = fputcsv($stream, $cells, ',', '"', '');
            if (!$size || !rewind($stream) || ($line = stream_get_contents($stream)) === false || strlen($line) !== $size) {
                throw new \RuntimeException('CSV encoding failed.');
            }
            return $line;
        } finally {
            fclose($stream);
        }
    }

    private function generateCSVContent(iterable $data, string $startDate = '', string $endDate = ''): \Generator
    {
        yield "\xEF\xBB\xBF";

        yield $this->csvRow(['Export Type', 'Finance document export']);
        yield $this->csvRow(['Report Basis', 'Document basis']);
        yield $this->csvRow(['Business Date Rule', 'Transactions are grouped by transaction date. Paid and due dates are included as separate columns when available.']);
        if ($startDate !== '' || $endDate !== '') {
            yield $this->csvRow(['Date Range', trim($startDate . ' to ' . $endDate)]);
        }
        yield $this->csvRow([]);

        // CSV headers
        yield $this->csvRow([
            'ID',
            'Transaction ID',
            'Patient Name',
            'Counterparty',
            'Transaction Type',
            'Expense Category',
            'Original Amount',
            'Original Currency',
            'Exchange Rate',
            'Amount (booked base)',
            'Payment Method',
            'Liquidity Account',
            'Payment Status',
            'Transaction Date',
            'Due Date',
            'Paid Date',
            'Service Type',
            'Description',
            'Recorded At', 'Booked Currency'
          ]);

        // CSV data
        foreach ($data as $row) {
            $amount = floatval($row['total_amount'] ?? ($row['amount'] - ($row['discount_amount'] ?? 0) + ($row['tax_amount'] ?? 0)));
            yield $this->csvRow([
                $row['id'],
                $row['transaction_id'] ?? $row['id'],
                ($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''),
                $row['counterparty_name'] ?? '',
                $row['transaction_type'],
                $row['expense_category'] ?? '',
                FinanceWebMoney::amount($row['amount_original'] ?? null),
                $row['currency'] ?? 'UNKNOWN',
                FinanceWebMoney::rate($row['exchange_rate'] ?? null),
                FinanceWebMoney::amount($amount),
                $row['settlement_method'] ?? $row['payment_method'],
                $row['settlement_account'] ?? $row['liquidity_account'] ?? '',
                $row['payment_status'],
                $row['transaction_date'] ?? '',
                $row['due_date'] ?? '',
                $row['paid_date'] ?? '',
                $row['service_type'],
                $row['description'],
                $row['created_at'], \App\Services\ProviderCurrencySummary::currency($row['booked_currency'] ?? null),
            ], [6,8,9]);
        }
    }

    private function generateLedgerCSVContent(array $rows, string $startDate, string $endDate, bool $undated): \Generator
    {
        yield "\xEF\xBB\xBF";

        yield $this->csvRow(['Export Type', 'Finance cash report']);
        yield $this->csvRow(['Report Basis', 'Cash basis']);
        yield $this->csvRow(['Business Date Rule', 'Payments, refunds, expenses, invoice settlements, and provider payouts are grouped by settlement date.']);
        if ($startDate !== '' || $endDate !== '') {
            yield $this->csvRow(['Date Range', trim($startDate . ' to ' . $endDate)]);
        }
        if ($undated) {
            yield $this->csvRow([lang('Finance.undatedExpenseCash')]);
        }
        yield $this->csvRow([]);

        yield $this->csvRow([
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
            'Signed Base Amount', 'Booked Currency',
        ]);

        foreach ($rows as $row) {
            yield $this->csvRow([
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
                FinanceWebMoney::rate($row['exchange_rate'] ?? null),
                FinanceWebMoney::amount($row['amount_original'] ?? null),
                FinanceWebMoney::amount($row['amount_base'] ?? null),
                FinanceWebMoney::amount($row['signed_amount_base'] ?? null),
                $row['base_currency'] ?? 'UNKNOWN',
            ], [14,15,16,17]);
        }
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
            log_message('error', 'FINANCE_BULK_MARK_PAID_FAILED');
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
            log_message('error', 'FINANCE_BULK_DELETE_FAILED');
            return $this->response->setJSON(['success' => false, 'message' => 'Unable to process bulk delete. Please try again.']);
        }
    }

    private function refundSource()
    {
        if (!$this->hasActorPermission('finance', 'view') || !$this->hasActorPermission('finance', 'edit')
            || !$this->clinicWorkAllowed()) {
            return $this->response->setStatusCode(403)->setBody(esc(lang('ReceiptLink.unauthorized')));
        }
        return redirect()->to(site_url('finance') . '#refund-source', 303);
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

    private function transactionReturnOrNull(int $clinicId, ?int $patientId, ?int $financeId): ?string
    {
        try {
            return $this->resolveTransactionReturnTo(
                $this->request->getPost('return_to'),
                $clinicId,
                $patientId
            );
        } catch (\Throwable $e) {
            log_message('warning', 'Post-commit return_to resolution failed: event=FINANCE_POST_COMMIT_RETURN_TO_FAILED finance_id={finance_id} exception={exception}', [
                'finance_id' => $financeId,
                'exception' => get_class($e),
            ]);
            return null;
        }
    }

    protected function redirectAfterFinanceStoreCommit(int $clinicId, int $financeId, ?int $patientId, string $successMessage)
    {
        $returnTo = $this->transactionReturnOrNull($clinicId, $patientId, $financeId);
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

    private function canEditTeamFinance(): bool
    {
        return $this->hasActorPermission('finance', 'edit') && $this->teamEarningsAllowed('edit');
    }

    private function payoutReviewScope(): ?string
    {
        $actor = $this->resolveActorUserId();
        $clinic = (int) session('active_clinic_id');
        $impersonating = session('is_impersonating') === true;
        if (!$actor || !$clinic || (!$this->clinicWorkAllowed() || !$this->teamEarningsAllowed())
            || !$this->hasActorPermission('finance', 'view')) {
            return null;
        }
        $membership = (int) session('active_clinic_membership_id');
        if (!$impersonating) {
            $current = $this->clinicUserModel->findActiveMembershipByClinicAndUser($clinic, $actor);
            if (!$membership || $membership !== (int) ($current['id'] ?? 0)) {
                return null;
            }
        }
        // Opaque page binding prevents an old tab preparing under a different session.
        $seed = session('payout_review_seed') ?? bin2hex(random_bytes(32));
        session()->set('payout_review_seed', $seed);
        // Preserve existing editor reminders, but invalidate that page on permission loss.
        $binding = StudioContext::marker();
        return hash_hmac('sha256', $binding . ($this->canEditTeamFinance() ? '' : '/view'), $seed);
    }

    public function validatePayoutReviewScope()
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $scope = $this->payoutReviewScope();
        $valid = $scope !== null && $scope === $this->request->getPost('scope');
        return $this->response->setStatusCode($valid ? 200 : 404)->setJSON(['success' => $valid]);
    }

    private function payoutReviewRecord(int $id): ?array
    {
        $clinic = (int) session('active_clinic_id');
        $row = $this->providerPayoutModel->findByClinic($clinic, $id);
        $finance = $row ? $this->financeModel->findByClinic($clinic, $row['finance_id']) : null;
        return $finance ? ['payout' => (int) $row['id'], 'finance' => (int) $finance['id']] : null;
    }

    private function payoutReviews(?string $scope): array
    {
        $reviews = [];
        foreach (session('payout_reviews') ?? [] as $attempt => $entry) {
            if ($scope && $entry['scope'] === $scope && $this->payoutReviewRecord($entry['record']['payout']) === $entry['record']) {
                $reviews[] = ['attempt' => $attempt] + $entry['record'];
            }
        }
        return $reviews;
    }

    public function payoutReview($id, string $action)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $scope = $this->canEditTeamFinance() ? $this->payoutReviewScope() : null;
        $entries = session('payout_reviews') ?? [];
        $attempt = $this->request->getPost('attempt');
        $record = $scope && (string) (int) $id === $id && (int) $id > 0 ? $this->payoutReviewRecord((int) $id) : null;
        if (!$record || $scope !== $this->request->getPost('scope')) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false]);
        }
        $entry = compact('scope', 'record');
        if ($action === 'prepare') {
            // Never evict an unresolved attempt to admit a new one.
            if (count($entries) >= 64) {
                return $this->response->setStatusCode(409)->setJSON(['success' => false]);
            }
            $attempt = bin2hex(random_bytes(16));
            $entries[$attempt] = $entry;
            session()->set('payout_reviews', $entries);
        } elseif (!is_string($attempt) || ($entries[$attempt] ?? null) !== $entry) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false]);
        } elseif ($action === 'reviewed') {
            unset($entries[$attempt]);
            session()->set('payout_reviews', $entries);
        }
        return $this->response->setJSON(['success' => true, 'attempt' => $attempt, 'csrf_token' => csrf_hash()] + $record);
    }

    /** Drafts carry no confirmation credentials, dates or advance attestation. */
    private function storeCorrectionDraft(string $scope, array $terms, int $page, ?string $message = null): string
    {
        $draft = [];
        foreach (['operation','destination_patient','new_amount','new_date','new_method','target','second','from','amount','split','reason','payment_method','liquidity_account'] as $field) {
            $value = $terms[$field] ?? null;
            if (is_string($value) && mb_strlen($value) <= ($field === 'reason' ? 240 : 32)
                && !preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $draft[$field] = $value;
            }
        }
        $ref = bin2hex(random_bytes(16));
        session()->setTempdata($scope . 'draft_' . $ref, compact('draft', 'page', 'message'), 600);
        return $ref;
    }

    private function receiptLinkUrl(string $baseUrl, array $params = [], ?string $returnTo = null): string
    {
        if ($returnTo !== null && $returnTo !== '') {
            $params['return_to'] = $returnTo;
        }
        $query = http_build_query(array_filter($params, static fn($v): bool => $v !== null && $v !== ''));
        return $baseUrl . ($query !== '' ? '?' . $query : '') . '#receipt-links';
    }

    private function expenseAllowed(mixed $category, string $action = 'edit'): bool
    {
        $this->initPermissionService();
        return $this->permissionService->permitsExpense($this->resolveActorUserId(), $category, $action);
    }

    private function teamEarningsAllowed(string $action = 'view'): bool
    {
        $this->initPermissionService();
        return $this->permissionService->maySeeTeamEarnings($this->resolveActorUserId(), $action);
    }

    private function clinicWorkAllowed(): bool
    {
        $this->initPermissionService();
        return $this->permissionService->allowsClinicWork($this->resolveActorUserId(), (int) session('active_clinic_id'));
    }

    private function receiptReviewScope(int $clinic, int $actor, int $id): string
    {
        return "receipt_review_{$clinic}_{$actor}_{$id}_" . StudioContext::marker() . '_';
    }

    private function handleReceiptLink($id)
    {
        $clinic = (int)session('active_clinic_id');
        $actor = $this->resolveActorUserId();
        $id = (int)$id;
        $input = $this->request->getPost();
        if (!$clinic || !$actor || !$this->hasActorPermission('finance', 'view') || !$this->hasActorPermission('finance', 'edit')
            || ($input['rendered_clinic_id'] ?? null) !== (string)$clinic || !$this->clinicWorkAllowed()
            || !StudioContext::matchesSubmission($this->request)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $service = new \App\Services\ReceiptAllocation($this->db);
        $url = site_url('finance/' . $id);
        $scope = $this->receiptReviewScope($clinic, $actor, $id);
        $returnTo = $this->sanitizeInternalReturnTo(
            is_string($input['return_to'] ?? null) ? $input['return_to'] : null,
            ['patient', 'patients', 'finance', 'inventory/suppliers']
        );
        $key = $input['key'] ?? null;
        $terms = [];
        $page = \App\Services\ClinicSchedulingSettings::positiveInt($input['page'] ?? null, 100000) ?? 1;
        $confirm = ($input['confirm'] ?? '') === '1';
        try {
            if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
                throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
            }
            if ($confirm) {
                $review = session()->getTempdata($scope . $key);
                if (!$review) {
                    throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_STALE', 409);
                }
                $terms = $review['input'];
                $page = $review['page'] ?? 1;
                $returnTo = $returnTo ?? ($review['return_to'] ?? null);
                $draftScope = $scope;
                if (($terms['operation'] ?? '') === 'classify') {
                    $service->classify(
                        $clinic,
                        $actor,
                        $id,
                        (string)($terms['classification'] ?? ''),
                        (string)($terms['reason'] ?? ''),
                        $key,
                        (string)($review['preview']['current'] ?? '')
                    );
                } else {
                    // Only the server-held terms can be posted. Keep the same identity for lost acknowledgements.
                    $result = $service->execute($clinic, $actor, $id, $review['input'], $review['preview']['current']);
                    if (!empty($result['replacement_id'])) {
                        $url = site_url('finance/' . $result['replacement_id']);
                        $scope = $this->receiptReviewScope($clinic, $actor, (int) $result['replacement_id']);
                    }
                }
                if (isset($review['draft_ref'])) {
                    session()->removeTempdata($draftScope . 'draft_' . $review['draft_ref']);
                }
                return redirect()->to($this->receiptLinkUrl($url, [], $returnTo))->with($scope . 'message', 'saved');
            }
            $allowed = ['operation', 'key', 'new_amount', 'new_method', 'new_date', 'destination_patient', 'amount', 'target', 'from', 'second', 'split', 'reason', 'note',
                'payment_method', 'liquidity_account', 'payment_date', 'business_date', 'classification'];
            $terms = array_intersect_key($input, array_flip($allowed));
            if (($terms['operation'] ?? '') === 'classify') {
                $preview = $service->classify(
                    $clinic,
                    $actor,
                    $id,
                    (string)($terms['classification'] ?? ''),
                    (string)($terms['reason'] ?? ''),
                    $key
                );
            } else {
                $preview = $service->execute($clinic, $actor, $id, $terms);
            }
            $previous = session()->getTempdata($scope . $key);
            if ($previous && ($previous['input'] !== $terms || $previous['preview']['current'] !== $preview['current'])) {
                throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
            }
            $draftRef = $this->storeCorrectionDraft($scope, $terms, $page);
            session()->setTempdata($scope . $key, ['input' => $terms, 'preview' => $preview, 'page'=>$page, 'draft_ref'=>$draftRef, 'return_to'=>$returnTo], 600);
            return redirect()->to($this->receiptLinkUrl($url, ['review_link' => $key], $returnTo));
        } catch (\App\Services\FinanceSettlementConflict $e) {
            if ($e->reason === 'RECEIPT_LINKS_DISABLED') {
                return $this->response->setStatusCode(403)->setBody(esc(lang('ReceiptLink.writesDisabled')));
            }
            $message = \App\Services\ReceiptAllocation::conflictMessageKey($e->reason);
            if ($confirm && isset($review['input'])) {
                session()->removeTempdata($scope . $key);
            }
        } catch (\Throwable $e) {
            if (!$e instanceof \DomainException) {
                log_message('warning', 'Receipt review interrupted: {type}', ['type' => get_class($e)]);
            }
            // An uncertain commit must first be reconciled, never re-keyed as a draft.
            if ($confirm) {
                return redirect()->to($this->receiptLinkUrl($url, [], $returnTo))->with($scope . 'message', 'locked');
            }
            $message = 'locked';
        }
        $draft = $this->storeCorrectionDraft($scope, $terms, $page, $message);
        return redirect()->to($this->receiptLinkUrl($url, ['correct' => 1, 'page' => $page, 'draft' => $draft], $returnTo));
    }

    private function buildReceiptPanel(int $clinic, array $record, ?array $patient, ?string $unit, ?string $returnTo, array $payments): array
    {
        if (!in_array($record['transaction_type'], ['payment', 'invoice'], true)
            || !$this->db->tableExists(\App\Services\ReceiptAllocation::TABLE)) {
            return [];
        }
        $id = (int)$record['id'];
        $actor = $this->resolveActorUserId();
        $scope = $this->receiptReviewScope($clinic, $actor, $id);
        $writesEnabled = \App\Services\ReceiptAllocation::writesEnabled();
        $canEdit = $this->hasActorPermission('finance', 'edit') && $this->clinicWorkAllowed();
        $today = $this->dbClinicToday($clinic);
        $history = \App\Services\ReceiptAllocation::displayHistory($this->db, $clinic, $id);
        $panel = [
            'history' => $history,
            'message' => session()->getFlashdata($scope . 'message'),
            'writes_enabled' => $writesEnabled,
            'can_edit' => $canEdit,
            'clinic_today' => $today,
            'operations' => [],
            'liquidity_account_options' => $this->getLiquidityAccountOptions(),
            'return_to' => $returnTo,
        ];
        if ($record['transaction_type'] !== 'payment') {
            return $history ? $panel : [];
        }
        try {
            $service = new \App\Services\ReceiptAllocation($this->db);
            $info = $service->inspect($clinic, $record, $today, $history, $payments);
            $panel['void'] = !empty($info['funds']['void']);
            $canVoid = !$panel['void'] && $canEdit && $writesEnabled
                && \App\Services\ReceiptReplacement::permitted($record, $actor, $today,
                    $panel['manager'] = \App\Services\ReceiptReplacement::mayCorrectOthers($this->permissionService, $actor));
            $panel['own_day_only'] = !$canVoid && $canEdit && $writesEnabled && in_array('void', $info['operations'], true);
            $panel['can_replace'] = $canVoid && $this->hasActorPermission('patients', 'view')
                && $this->hasActorPermission('finance', 'create');
            $panel['classification'] = [
                'status' => $info['classification'],
                'requires_classification' => $info['requires_classification'],
                'can_classify' => $info['can_classify'],
                'closed' => !empty($info['classification_closed']),
                'reason_code' => $info['reason_code'],
                'evidence_needed' => $info['evidence_needed'],
                'reviewer_role' => $info['reviewer_role'],
                'original_receipt_date' => $info['original_receipt_date'],
                'original_transaction_date' => $info['original_transaction_date'],
                'business_date' => $info['business_date'],
                'recorded_at' => $info['recorded_at'],
            ];
            $panel['recorded_remainder_cents'] = $info['recorded_remainder_cents'];
            $panel['usable_now_cents'] = $info['usable_now_cents'];
            if ($info['funds'] !== null) {
                $panel['funds'] = $info['funds'];
                $panel['total'] = \App\Services\InvoiceCorrectionMoney::nonNegative($record['total_amount']);
                $panel['unit'] = $unit ?: (string)($record['currency'] ?? '');
            }
            $key = $this->request->getGet('review_link');
            $review = null;
            $outcome = null;
            if (is_string($key) && preg_match('/^[a-f0-9]{32}$/D', $key) && $canEdit && $writesEnabled) {
                // A receipt-wide flash may belong to a different tab. Keep the held review for exact POST replay.
                if ($panel['message'] === 'saved') $panel['message'] = null;
                $review = $info['funds'] !== null ? session()->getTempdata($scope . $key) : null;
                if ($review) {
                    if (empty($panel['return_to']) && !empty($review['return_to'])) {
                        $panel['return_to'] = $this->sanitizeInternalReturnTo($review['return_to'], ['patient', 'patients', 'finance', 'inventory/suppliers']);
                    }
                    $outcome = $service->reviewOutcome($clinic, $actor, $id, $key, $review, $history);
                    if ($outcome !== null) $panel['message'] = $outcome;
                } else {
                    $panel['message'] = 'locked';
                }
            }
            if ($panel['void']) {
                $panel['replacement_id'] = array_column($history, 'replacement_id')[0] ?? null;
                $panel['can_find_patient'] = $canEdit && $writesEnabled && $this->hasActorPermission('patients', 'view');
                $panel['can_create_payment'] = $panel['can_find_patient'] && $patient && $unit
                    && ($record['currency'] ?? '') === $unit && $this->hasActorPermission('finance', 'create');
                // Save and Cancel return to this receipt. Only its current patient can supply the ledger path.
                if ($this->request->getGet('return_to') === null && $this->request->getGet('tab') === 'finances') {
                    $patientId = (int) ($patient['id'] ?? 0);
                    $ledger = 'patient/' . $patientId . '?' . $this->request->getUri()->getQuery();
                    $panel['patient_ledger_return'] = $panel['can_find_patient']
                        && \App\Libraries\PatientHistoryReturn::isDestination($patientId, $ledger) ? $ledger : 'finance';
                    $panel['return_to'] = $panel['patient_ledger_return'];
                }
                return $panel;
            }
            if (!$canEdit) {
                $reasonCode = $info['reason_code'] ?? null;
                $reasonKey = $reasonCode !== null && $reasonCode !== 'receipt_links_disabled'
                    ? \App\Services\ReceiptAllocation::restrictionReasonKey($reasonCode, $record)
                    : 'reasonViewOnly';
                return $panel + [
                    'restricted' => true,
                    'restricted_reason' => $reasonKey,
                    'evidence_needed' => $info['evidence_needed'] ?? 'none',
                    'reviewer_role' => $info['reviewer_role'] ?? 'finance_editor',
                ];
            }
            if (!$writesEnabled) {
                $reasonCode = $info['reason_code'] ?? null;
                if ($reasonCode !== null && $reasonCode !== 'receipt_links_disabled' && $reasonCode !== 'already_voided') {
                    return $panel + [
                        'restricted' => true,
                        'restricted_reason' => \App\Services\ReceiptAllocation::restrictionReasonKey($reasonCode, $record),
                        'evidence_needed' => $info['evidence_needed'],
                        'reviewer_role' => $info['reviewer_role'],
                    ];
                }
                return $panel;
            }
            // A closed original period blocks classification independently of today's other operations.
            $classificationPanel = $info['can_classify'] || !empty($info['classification_closed']);
            if (!$patient || !$unit || ($record['currency'] ?? '') !== $unit || (!$info['eligible'] && !$classificationPanel)) {
                $reasonKey = \App\Services\ReceiptAllocation::restrictionReasonKey($info['reason_code'] ?? null, $record);
                if ($reasonKey === 'restricted' && !empty($info['restricted_reason']) && $info['restricted_reason'] !== 'restricted') {
                    $reasonKey = $info['restricted_reason'];
                }
                return $panel + [
                    'restricted' => true,
                    'restricted_reason' => $reasonKey,
                    'evidence_needed' => $info['evidence_needed'],
                    'reviewer_role' => $info['reviewer_role'],
                ];
            }
            $isClassifiedIncome = $info['classification'] === 'classified_income';
            if ($isClassifiedIncome) {
                $panel['restricted'] = true;
                $panel['restricted_reason'] = 'class_classified_income';
                $panel['evidence_needed'] = $info['evidence_needed'];
                $panel['reviewer_role'] = $info['reviewer_role'];
            } else {
                $panel['operations'] = $canVoid ? $info['operations'] : array_diff($info['operations'], ['void']);
            }
            if ($review) {
                if ($outcome !== null) return $panel;
                $draftRef = $review['draft_ref'] ?? '';
                $preserved = $draftRef !== '' && session()->getTempdata($scope . 'draft_' . $draftRef) !== null;
                $affected = (new \App\Services\MoneyTrailService($this->db))->affectedIds(
                    $clinic, array_keys($review['preview']['changes'] ?? [])
                );
                return $panel + ['review' => $review, 'draft_preserved'=>$preserved, 'affected_invoices'=>$affected];
            }
            if ($this->request->getGet('correct') === '1') {
                $page = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getGet('page'), 100000) ?? 1;
                $ref = $this->request->getGet('draft');
                if ($ref !== null) {
                    $saved = is_string($ref) && preg_match('/^[a-f0-9]{32}$/D', $ref)
                        ? session()->getTempdata($scope . 'draft_' . $ref) : null;
                    if ($saved) {
                        $panel['draft'] = $saved['draft'];
                        if ($panel['can_replace'] && !empty($panel['draft']['destination_patient'])) {
                            $panel['destination'] = $this->patientModel->select('id,patient_id,first_name,last_name')
                                ->where(['clinic_id'=>$clinic, 'status'=>'active', 'deleted_at'=>null])
                                ->find((int)$panel['draft']['destination_patient']);
                        }
                        if ($saved['message'] !== null && $saved['message'] !== '') {
                            $panel['message'] = $saved['message'];
                        }
                        $page = $saved['page'];
                    } else {
                        $panel['message'] = 'locked';
                    }
                }
                if (!$isClassifiedIncome) {
                    $choices = (new FinanceStatementReadService($this->db))->openInvoices(
                        $clinic, (int)$patient['id'], $unit, $page, oldestFirst: true
                    );
                    $panel['choices'] = $service->annotateChoices($clinic, (int)$patient['id'], $unit, $today, $choices);
                }
            }
            return $panel;
        } catch (\Throwable $e) {
            log_message('warning', 'Receipt options unavailable: {type}', ['type' => get_class($e)]);
            return $panel + ['restricted' => true, 'restricted_reason' => 'restricted'];
        }
    }

    private function dbClinicToday(int $clinicId): string
    {
        if ($clinicId > 0 && isset($this->db)) {
            return \App\Services\ClinicWorkflowFormatter::forClinic($this->db, $clinicId)->currentDate();
        }
        return $this->clinicToday()->format('Y-m-d');
    }

    public function reverseTransfer($id)
    {
        $clinicId = (int) session('active_clinic_id');
        $actorId = $this->resolveActorUserId();
        $transferId = is_scalar($id) && preg_match('/^[1-9][0-9]*$/D', (string) $id) ? (int) $id : 0;
        if (!$clinicId || !$actorId || !$transferId
            || !$this->hasActorPermission('finance', 'view')
            || !$this->hasActorPermission('finance', 'edit')
            || !$this->clinicWorkAllowed()) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $input = $this->request->getPost();
        $key = $input['key'] ?? null;
        $returnTo = $this->sanitizeInternalReturnTo(
            is_string($input['return_to'] ?? null) ? $input['return_to'] : null,
            ['finance', 'finance/reports', 'finance/payables']
        );
        $transferUrl = static function (array $params = [], ?string $hash = null) use ($returnTo): string {
            if ($returnTo !== null) {
                $params['return_to'] = $returnTo;
            }
            $query = http_build_query(array_filter($params, static fn($v): bool => $v !== null && $v !== ''));
            return base_url('finance/transfers' . ($query !== '' ? '?' . $query : '') . ($hash ? '#' . $hash : ''));
        };
        $scope = 'transfer_review_' . StudioContext::marker() . '_';
        $service = new \App\Services\FinanceTransferService($this->db);
        try {
            if (!\App\Services\FinanceTransferService::isClientKey($key)) {
                throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
            }
            if (($input['confirm'] ?? '') === '1') {
                $review = session()->getTempdata($scope . $key);
                if (!$review || (int) ($review['preview']['original_transfer_id'] ?? 0) !== $transferId) {
                    throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_STALE', 409);
                }
                if ($returnTo === null && !empty($review['return_to'])) {
                    $returnTo = $this->sanitizeInternalReturnTo($review['return_to'], ['finance', 'finance/reports', 'finance/payables']);
                }
                $result = $service->reverse($clinicId, $actorId, $transferId, $review['input'], $review['preview']['current']);
                // Keep tempdata until expiry so a lost-acknowledgement retry replays idempotently.
                $message = !empty($result['replayed'])
                    ? lang('FinanceTransfer.reverseReplayed')
                    : lang('FinanceTransfer.saved', ['id' => (int) $result['id']]);
                return redirect()->to($transferUrl())->with('success', $message);
            }
            $reason = \App\Services\FinanceTransferService::normalizeReason($input['reason'] ?? null);
            $terms = ['key' => (string) $key, 'reason' => $reason];
            $preview = $service->reverse($clinicId, $actorId, $transferId, $terms);
            $previous = session()->getTempdata($scope . $key);
            if ($previous && ($previous['input'] !== $terms || ($previous['preview']['current'] ?? null) !== $preview['current']
                || (int) ($previous['preview']['original_transfer_id'] ?? 0) !== $transferId)) {
                throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
            }
            session()->setTempdata($scope . $key, ['input' => $terms, 'preview' => $preview, 'return_to' => $returnTo], 600);
            return redirect()->to($transferUrl(['review_transfer' => $key], 'transfer-review'));
        } catch (\App\Services\FinanceSettlementConflict $e) {
            $errorKey = match ($e->reason) {
                'TRANSFER_REASON_REQUIRED' => 'FinanceTransfer.reasonRequired',
                'TRANSFER_ALREADY_REVERSED' => 'FinanceTransfer.alreadyReversed',
                'TRANSFER_IS_REVERSAL' => 'FinanceTransfer.isReversal',
                'TRANSFER_FINANCE_LINKED' => 'FinanceTransfer.financeLinkedReview',
                'TRANSFER_CURRENCY_UNAVAILABLE' => 'FinanceTransfer.currencyUnavailable',
                'TRANSFER_DATE_INVALID' => 'FinanceTransfer.dateInvalid',
                'TRANSFER_SUBSCRIPTION_INACTIVE' => 'FinanceTransfer.subscriptionInactive',
                'TRANSFER_FUTURE_DATE' => 'FinanceTransfer.futureDateBlocked',
                'TRANSFER_UNAUTHORIZED' => 'FinanceTransfer.unauthorized',
                'TRANSFER_NOT_FOUND' => 'FinanceTransfer.notFound',
                'TRANSFER_INVALID_AMOUNT' => 'FinanceTransfer.invalidAmount',
                'TRANSFER_ACCOUNTS_INVALID' => 'FinanceTransfer.accountsInvalid',
                'SETTLEMENT_STALE' => 'FinanceTransfer.stale',
                'SETTLEMENT_IDENTITY_CONFLICT', 'SETTLEMENT_CONTEXT_REQUIRED' => 'FinanceTransfer.conflict',
                'SETTLEMENT_SCHEMA_REQUIRED' => 'FinanceTransfer.schemaUnavailable',
                default => 'FinanceTransfer.unavailable',
            };
            return redirect()->to(base_url('finance/transfers'))->with('error', lang($errorKey));
        } catch (\Throwable $e) {
            log_message('error', 'TRANSFER_REVERSE_FAILED: {type}', ['type' => get_class($e)]);
            return redirect()->to(base_url('finance/transfers'))->with('error', lang('FinanceTransfer.unavailable'));
        }
    }
}
