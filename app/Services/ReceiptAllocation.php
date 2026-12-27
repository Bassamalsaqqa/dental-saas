<?php
namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use App\Services\InvoiceCorrectionMoney as Money;

/** Standalone patient receipts across days. Links never post cash; only void/refund write finance_payments. */
final class ReceiptAllocation
{
    public const TABLE = 'finance_receipt_links';
    public const OPERATIONS = ['apply', 'move', 'release', 'refund', 'void'];
    public const REFUND_METHODS = ['cash', 'card', 'bank_transfer', 'check', 'other'];
    public const DIRECT_TYPES = ['payment', 'refund', 'adjustment'];
    public const EDITABLE_DETAILS = ['service_type', 'description', 'service_details', 'notes'];
    public const MAX_LEG_COUNT = 254;

    /** A blank optional selector leaves the posted service classification intact. */
    public static function preserveServiceType(array $fields): array
    {
        if (($fields['service_type'] ?? '') === '') {
            unset($fields['service_type']);
        }
        return $fields;
    }

    public function __construct(private BaseConnection $db) {}

    /** Separate write activation from table presence. Readers always honor posted history. */
    public static function writesEnabled(): bool
    {
        $config = function_exists('config') ? config('FinanceCheckout') : null;
        return is_object($config) && property_exists($config, 'receiptLinksEnabled')
            && $config->receiptLinksEnabled === true;
    }

    /** Guidance only. The writer checks schema compatibility and replay under its own rules. */
    public static function correctionsAvailable(BaseConnection $db): bool
    {
        return self::writesEnabled() && $db->tableExists(self::TABLE);
    }

    /** Reject early draft tables. Never change an existing ledger in a request. */
    public function requireWriteSchema(): void
    {
        // Without the ledger there can be no committed correction to replay.
        $installed = $this->db->tableExists(self::TABLE);
        if (!$installed && !self::writesEnabled()) {
            throw new FinanceSettlementConflict('RECEIPT_LINKS_DISABLED', 403);
        }
        if (!$installed || array_diff(['currency','amount_original','exchange_rate'], $this->db->getFieldNames('finance_payments'))) {
            throw new FinanceSettlementConflict('RECEIPT_LINKS_SCHEMA_REQUIRED', 503);
        }
        $table = $this->db->escapeIdentifiers($this->db->prefixTable(self::TABLE));
        $ddl = $this->db->query("SHOW CREATE TABLE {$table}")->getRowArray()['Create Table'] ?? '';
        if (!self::compatibleDefinition($ddl)) {
            throw new FinanceSettlementConflict('RECEIPT_LINKS_SCHEMA_REQUIRED', 503);
        }
    }

    /** Shared ReceiptLink language key for conflict reasons across web and API. */
    public static function conflictMessageKey(string $reason): string
    {
        return match ($reason) {
            'CREDIT_ROLLED_BACK' => 'creditRolledBack',
            'CREDIT_PERIOD_CLOSED' => 'creditPeriodClosed',
            'CREDIT_REVIEW_REQUIRED' => 'creditReviewRequired',
            'RECEIPT_LINKS_DISABLED' => 'writesDisabled',
            'RECEIPT_LINKS_SCHEMA_REQUIRED' => 'schemaRequired',
            'RECEIPT_ALREADY_VOIDED' => 'alreadyVoided',
            'RECEIPT_UNAUTHORIZED' => 'unauthorized',
            'RECEIPT_DATE_BACKDATE_FORBIDDEN' => 'date',
            'REFUND_PROOF_INCOMPLETE' => 'refundPatientRequired',
            'RECEIPT_EVIDENCE_MISMATCH' => 'evidenceMismatch',
            'SETTLEMENT_NOT_FOUND' => 'receiptNotFound',
            'RECEIPT_CLASSIFICATION_REQUIRED' => 'classifyNeeded',
            'RECEIPT_CLASSIFICATION_LOCKED' => 'classificationLocked',
            'RECEIPT_CLASSIFICATION_EDIT_LOCKED' => 'classificationEditLocked',
            'RECEIPT_CLASSIFIED_SEPARATE_INCOME' => 'class_classified_income',
            'RECEIPT_AMBIGUOUS_REFUND' => 'evidence_review_patient_refunds',
            'RECEIPT_RESTRICTED' => 'restricted',
            'RECEIPT_REVIEW_SPLIT' => 'reviewSplit',
            'RECEIPT_PARTIALLY_REFUNDED' => 'restrictedNoRefund',
            'RECEIPT_FUNDS_INSUFFICIENT' => 'amountExceedsFree',
            'RECEIPT_LINKED_INSUFFICIENT' => 'amountExceedsLinked',
            'RECEIPT_DUE_EXCEEDED' => 'amountExceedsDue',
            'RECEIPT_REFUND_EXCEEDED' => 'amountExceedsRefundable',
            'RECEIPT_REASON_REQUIRED' => 'reasonRequired',
            'RECEIPT_INVALID_AMOUNT' => 'invalidAmount',
            'RECEIPT_SAME_INVOICE' => 'sameInvoiceError',
            'RECEIPT_UNSUPPORTED_OPERATION' => 'unsupportedAction',
            'RECEIPT_INVALID_METHOD_ACCOUNT' => 'selectAccount',
            'SETTLEMENT_STALE' => 'staleReview',
            'SETTLEMENT_IDENTITY_CONFLICT' => 'identityConflict',
            'SETTLEMENT_CONTEXT_REQUIRED' => 'contextRequired',
            default => 'locked',
        };
    }

    /** Plain-language ReceiptLink key explaining why a receipt cannot be corrected automatically. */
    public static function restrictionReasonKey(?string $reasonCode, array $row = []): string
    {
        return match ($reasonCode) {
            'already_voided' => 'alreadyVoided',
            'receipt_links_disabled' => 'writesDisabled',
            'has_clinical_link' => $row ? self::sourceRestrictionKey($row) : 'reasonClinicalLink',
            'has_provider_payouts' => 'reasonProviderPayout',
            'has_unlinked_payments' => 'reasonUnlinkedPayments',
            'ambiguous_legacy_refund' => 'evidence_review_patient_refunds',
            'currency_unverified' => 'reasonCurrencyUnverified',
            'fx_converted' => 'reasonFxConverted',
            'has_discount_or_tax' => 'reasonDiscountOrTax',
            'unsupported_method' => 'reasonUnsupportedMethod',
            'invalid_receipt_date' => 'reasonInvalidDate',
            'future_receipt_date' => 'reasonFutureDate',
            'ledger_mismatch' => 'reasonLedgerMismatch',
            'invalid_status' => 'reasonInvalidStatus',
            'invalid_link_history' => 'reasonInvalidHistory',
            'classified_separate_income' => 'class_classified_income',
            'historical_unclassified' => 'class_unclassified_historical',
            'classification_terms_changed' => 'reasonClassificationChanged',
            default => 'restricted',
        };
    }

    private const CLINICAL_SOURCE_TYPES = [
        'examination',
        'treatment',
        'clinical_charge',
        'clinical_charge_line',
        'prescription',
        'appointment',
    ];

    /** Distinguish clinical links from non-clinical source records (e.g. contract, inventory). */
    public static function isClinicalSource(array $row): bool
    {
        if (!empty($row['examination_id'])) {
            return true;
        }
        $type = strtolower(trim((string) ($row['source_entity_type'] ?? '')));
        return $type !== '' && in_array($type, self::CLINICAL_SOURCE_TYPES, true);
    }

    /** Exact bilingual restriction key for a linked/non-clinical source record. */
    public static function sourceRestrictionKey(array $row): string
    {
        if (self::isClinicalSource($row)) {
            return 'reasonClinicalLink';
        }
        return strtolower(trim((string) ($row['source_entity_type'] ?? ''))) === 'contract'
            ? 'reasonContractLink'
            : 'reasonSourceLink';
    }

    /** Short ReceiptLink key explaining why Correct payment is omitted on a patient-ledger payment row, or null if eligible. */
    public static function ledgerPaymentRestriction(
        array $row,
        ?array $receiptStatus,
        bool $canCorrectStandalone,
        bool $canEditFinance,
        bool $writesEnabled,
        bool $sessionRestricted = false
    ): ?string {
        if (strtolower((string) ($row['transaction_type'] ?? '')) !== 'payment') {
            return null;
        }
        if ($receiptStatus && !empty($receiptStatus['unknown'])) {
            return !empty($row['standalone_receipt_ambiguous']) ? 'reasonUnlinkedPayments' : 'reasonInvalidHistory';
        }
        $sr = is_array($row['standalone_receipt'] ?? null) ? $row['standalone_receipt'] : [];
        if (!empty($sr['original_base'])) {
            if (($sr['void_base'] ?? null) === $sr['original_base']) {
                return 'alreadyVoided';
            }
            if (($sr['refund_base'] ?? null) === $sr['original_base'] || ($sr['net_base'] ?? null) === '0.00') {
                return 'restrictedNoRefund';
            }
        }
        if (strtolower((string) ($row['payment_status'] ?? '')) === 'cancelled') {
            return 'reasonCancelled';
        }
        if (!$canEditFinance) {
            return 'reasonViewOnly';
        }
        if ($sessionRestricted) {
            return 'reasonSessionRestricted';
        }
        if (!$writesEnabled) {
            return 'writesDisabled';
        }
        if (!empty($row['examination_id']) || !empty($row['source_entity_type'])) {
            return self::sourceRestrictionKey($row);
        }
        if (!$canCorrectStandalone) {
            return 'restricted';
        }
        return null;
    }

    /** Presentation only. Writers reacquire the history under the document lock. */
    public static function editMode(string $type, bool $linked): string
    {
        if (!in_array($type, self::DIRECT_TYPES, true)) {
            return 'full';
        }
        return $linked ? 'locked' : 'details';
    }

    /**
     * Authoritative edit lock classification for posted direct documents:
     * - 'direct_history': a standalone refund or adjustment (metadata only)
     * - 'linked': has finance_receipt_links history (no direct edits permitted)
     * - 'unlinked_payments': has finance_payments rows without receipt links (metadata-only edits permitted)
     * - 'classified': has recorded receipt_classify decision (metadata-only edits permitted)
     * - 'clinical_linked': linked to an examination or clinical source entity (metadata-only edits permitted)
     * - 'posted': ordinary posted payment (metadata-only edits permitted; financial fields locked)
     */
    public static function directEditLockReason(BaseConnection $db, int $clinic, array $finance, bool $lock = false): ?string
    {
        $id = (int) ($finance['id'] ?? 0);
        if ($clinic <= 0 || $id <= 0 || !in_array($finance['transaction_type'] ?? '', self::DIRECT_TYPES, true)) {
            return null;
        }
        if (self::history($db, $clinic, $id, $lock)) {
            return 'linked';
        }
        if ($finance['transaction_type'] !== 'payment') {
            return 'direct_history';
        }
        if ($db->tableExists('finance_payments')) {
            $sql = $db->table('finance_payments')->select('id')
                ->where('clinic_id', $clinic)->where('finance_id', $id)
                ->limit(1)->getCompiledSelect();
            if ($db->query($sql . ($lock ? ' FOR UPDATE' : ''))->getRowArray()) {
                return 'unlinked_payments';
            }
        }
        if (self::hasClassification($db, $clinic, $id, $lock)) {
            return 'classified';
        }
        if (!empty($finance['examination_id']) || !empty($finance['source_entity_type'])) {
            return self::isClinicalSource($finance) ? 'clinical_linked' : self::sourceRestrictionKey($finance);
        }
        return 'posted';
    }

    /** Exact ReceiptLink language key for metadata-only edit lock rejections. */
    public static function editLockMessageKey(string $lockReason): string
    {
        return match ($lockReason) {
            'linked' => 'locked',
            'unlinked_payments' => 'unlinkedEditLocked',
            'clinical_linked' => 'clinicalEditLocked',
            'reasonContractLink', 'reasonSourceLink' => $lockReason,
            'direct_history' => 'directHistoryLocked',
            'posted' => 'postedEditLocked',
            default => 'classificationEditLocked',
        };
    }

    /**
     * Batched advisory eligibility for payment rows on a patient ledger or finance list (O(1) queries, zero N+1).
     * When supplying payments, pass the complete clinic-scoped history grouped by parent
     * together with the rows projected by withBalances() from that same history.
     * Returns [financeId => reasonCode] for restricted payment rows; omits rows with no advisory restriction.
     */
    public function batchLedgerRestrictions(int $clinic, array $finances, string $today, ?array $paymentsByFinance = null,
        ?StatementRefundEvidence $refunds = null): array
    {
        if ($paymentsByFinance === null) {
            $projection = new StandaloneReceiptProjection($this->db);
            $paymentsByFinance = $projection->ledgerPayments($finances, $clinic);
            $finances = $projection->withBalances($finances, $clinic, $paymentsByFinance);
        }
        $reasons = [];
        $candidates = [];
        $units = [];
        $patientIds = [];
        foreach ($finances as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || strtolower((string) ($row['transaction_type'] ?? '')) !== 'payment'
                || (int) ($row['clinic_id'] ?? $clinic) !== $clinic) {
                continue;
            }
            if (!empty($row['standalone_receipt_ambiguous'])) {
                $reasons[$id] = 'has_unlinked_payments';
                continue;
            }
            $sr = is_array($row['standalone_receipt'] ?? null) ? $row['standalone_receipt'] : [];
            if (!empty($sr['original_base'])) {
                if (($sr['void_base'] ?? null) === $sr['original_base']) {
                    $reasons[$id] = 'already_voided';
                    continue;
                }
                if (($sr['refund_base'] ?? null) === $sr['original_base'] || ($sr['net_base'] ?? null) === '0.00') {
                    $reasons[$id] = 'restricted_no_refund';
                    continue;
                }
            }
            $baseReason = self::receiptBaseIneligibility($row, $today);
            if ($baseReason !== null) {
                $reasons[$id] = $baseReason;
                continue;
            }
            // A verified booking does not establish what was originally tendered.
            // Check this after the rate so converted receipts keep their FX guidance.
            $unit = $row['currency'] ?? null;
            if (!in_array($unit, FinanceTransferService::SUPPORTED_CURRENCIES, true)
                || ($row['booked_currency'] ?? null) !== $unit) {
                $reasons[$id] = 'currency_unverified';
                continue;
            }
            // Linked children were reconciled during projection. An unlinked receipt must have none.
            if (!isset($row['standalone_receipt']) && !empty($paymentsByFinance[$id])) {
                $reasons[$id] = 'has_unlinked_payments';
                continue;
            }
            if (isset($row['standalone_receipt']) && !isset($sr['net_base'])) {
                $reasons[$id] = 'invalid_link_history';
                continue;
            }
            $candidates[$id] = $row;
            $units[$unit][$id] = $row;
            $pid = (int) ($row['patient_id'] ?? 0);
            if ($pid > 0) {
                $patientIds[$pid] = true;
            }
        }
        if (!$candidates || $clinic <= 0) {
            return $reasons;
        }
        $candidateIds = array_keys($candidates);
        if ($this->db->tableExists('provider_payouts')) {
            foreach (array_chunk($candidateIds, 500) as $batch) {
                foreach ($this->db->table('provider_payouts')
                    ->select('finance_id')->distinct()
                    ->where('clinic_id', $clinic)
                    ->whereIn('finance_id', $batch)
                    ->get()->getResultArray() as $payout) {
                    $fid = (int) ($payout['finance_id'] ?? 0);
                    $reasons[$fid] = 'has_provider_payouts';
                    unset($candidates[$fid]);
                }
            }
        }
        foreach ($units as $unit => $unitRows) {
            foreach (array_chunk(array_intersect_key($unitRows, $candidates), 500, true) as $batch) {
                $compatible = (new FinanceBookedCurrency($this->db))->compatibleActions($clinic, $batch, $unit, $paymentsByFinance);
                foreach ($batch as $id => $row) {
                    if (empty($compatible[$id])) $reasons[$id] = 'currency_unverified';
                }
            }
        }
        $candidates = array_diff_key($candidates, $reasons);
        if (!$candidates) return $reasons;
        $batches = $refunds ? [$refunds->forCandidates($clinic, $candidates, $reasons)]
            : $this->refundBatches($clinic, array_keys($patientIds));
        foreach ($batches as $refundsByPatient) {
            foreach ($candidates as $fid => $receipt) {
                $pid = (int) ($receipt['patient_id'] ?? 0);
                if (empty($refundsByPatient[$pid])) {
                    continue;
                }
                $paidDate = $receipt['paid_date'] ?? null;
                $txnDate = $receipt['transaction_date'] ?? null;
                $receiptMinDate = ClinicSchedulingSettings::validDate($paidDate) && ClinicSchedulingSettings::validDate($txnDate)
                    ? min($paidDate, $txnDate) : null;
                $receiptCreated = (string) ($receipt['created_at'] ?? '');
                foreach ($refundsByPatient[$pid] as $ref) {
                    $srcType = (string) ($ref['source_entity_type'] ?? '');
                    $srcId = (int) ($ref['source_entity_id'] ?? 0);
                    if (in_array($srcType, ['finance', 'receipt'], true) && $srcId > 0) {
                        if ($srcId === $fid) {
                            $reasons[$fid] = 'ambiguous_legacy_refund';
                            break;
                        }
                        continue;
                    }
                    $refPaid = $ref['paid_date'] ?? null;
                    $refTxn = $ref['transaction_date'] ?? null;
                    $refCreated = (string) ($ref['created_at'] ?? '');
                    $strictlyPrior = $receiptMinDate !== null
                        && (int) $ref['id'] < $fid
                        && $srcId !== $fid
                        && ClinicSchedulingSettings::validDate($refPaid)
                        && ClinicSchedulingSettings::validDate($refTxn)
                        && $refPaid < $receiptMinDate
                        && $refTxn < $receiptMinDate
                        && $refCreated !== ''
                        && $receiptCreated !== ''
                        && $refCreated < $receiptCreated;
                    if (!$strictlyPrior) {
                        $reasons[$fid] = 'ambiguous_legacy_refund';
                        break;
                    }
                }
            }
        }
        return $reasons;
    }

    /** Legacy NULL status is unresolved evidence. Only explicit cancellation rules it out. */
    public static function legacyRefundQuery(BaseConnection $db, int $clinic, array $patients): \CodeIgniter\Database\BaseBuilder
    {
        return $db->table('finances')
            ->select('id, patient_id, source_entity_type, source_entity_id, paid_date, transaction_date, created_at')
            ->where('clinic_id', $clinic)
            ->whereIn('patient_id', $patients)
            ->where('transaction_type', 'refund')
            ->groupStart()->where('payment_status', null)->orWhere('payment_status !=', 'cancelled')->groupEnd();
    }

    /** Keep legacy refund evidence bounded even on a long-running patient account. */
    private function refundBatches(int $clinic, array $patients): \Generator
    {
        foreach (array_chunk($patients, 200) as $batch) {
            $last = 0;
            do {
                $rows = self::legacyRefundQuery($this->db, $clinic, $batch)
                    ->where('id >', $last)->orderBy('id')->get(500)->getResultArray();
                if (!$rows) break;
                $last = (int)end($rows)['id'];
                $grouped = [];
                foreach ($rows as $row) $grouped[(int)$row['patient_id']][] = $row;
                yield $grouped;
            } while (count($rows) === 500);
        }
    }

    /** Missing keys mean the receipt needs review. Zero means verified but no free funds. */
    public function patientCredits(int $clinic, array $rows, string $today, array $restrictions): array
    {
        $credits = $unlinked = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if (($row['transaction_type'] ?? '') !== 'payment' || $id <= 0
                || (int) ($row['clinic_id'] ?? 0) !== $clinic || !empty($row['standalone_receipt_ambiguous'])) {
                continue;
            }
            if (isset($row['standalone_receipt'])) {
                $free = $row['standalone_receipt']['available_base'] ?? null;
                $terminal = $free === '0.00' && in_array($restrictions[$id] ?? null, ['already_voided', 'restricted_no_refund'], true);
                if ($free !== null && (!isset($restrictions[$id]) || $terminal)) {
                    $credits[$id] = $free;
                }
            } elseif (!isset($restrictions[$id])) {
                $unlinked[$id] = $row;
            }
        }
        foreach (array_chunk($unlinked, 500, true) as $batch) {
            $latest = $this->db->table('activity_logs')->select('entity_id, MAX(id) AS id')
                ->where(['clinic_id'=>$clinic, 'entity_type'=>'finance', 'action'=>'receipt_classify'])
                ->whereIn('entity_id', array_keys($batch))->groupBy('entity_id');
            $events = $this->db->newQuery()->fromSubquery($latest, 'latest')->select('latest.entity_id, a.metadata')
                ->join('activity_logs a', 'a.id=latest.id')->get()->getResultArray();
            $byId = array_column($events, null, 'entity_id');
            foreach ($batch as $id => $row) {
                $event = $byId[$id] ?? null;
                $meta = json_decode((string) ($event['metadata'] ?? ''), true);
                $kind = self::receiptClassification($row, $today, false, $event ? (array) $meta : null);
                if ($kind === 'classified_income') {
                    $credits[$id] = 0;
                } elseif (in_array($kind, ['classified_advance', 'same_day_direct'], true)) {
                    $credits[$id] = $row['total_amount'] ?? null;
                }
            }
        }
        foreach ($credits as $id => $amount) {
            try {
                $credits[$id] = Money::nonNegative($amount);
            } catch (\DomainException) {
                unset($credits[$id]); // Keep independent rows usable and withhold the account net.
            }
        }
        return $credits;
    }

    public function patientCreditState(int $clinic, array $documents, string $today, array $payments,
        ?StatementRefundEvidence $refunds = null): array
    {
        $grouped = [];
        foreach ($payments as $row) $grouped[$row['finance_id']][] = $row;
        return $this->projectedCreditState($clinic, $documents, $today, $grouped, $refunds);
    }

    private function projectedCreditState(int $clinic, array $documents, string $today, array $grouped,
        ?StatementRefundEvidence $refunds = null): array
    {
        $restrictions = $this->batchLedgerRestrictions($clinic, $documents, $today, $grouped, $refunds);
        return [$this->patientCredits($clinic, $documents, $today, $restrictions), $restrictions, $grouped];
    }

    public static function creditSources(array $documents, array $credits, string $unit): array
    {
        $sources = [];
        foreach ($documents as $row) {
            $id = (int)$row['id'];
            if (($credits[$id] ?? 0) > 0 && $row['currency'] === $unit && $row['booked_currency'] === $unit) {
                $sources[$id] = ['number'=>$row['transaction_id'], 'date'=>$row['paid_date'], 'free'=>$credits[$id]];
            }
        }
        return $sources;
    }

    /** Read only receipts and their evidence. No clinical trail, invoice ledger or payout history. */
    public function availableSources(int $clinic, int $patient, string $unit, string $today, bool $checkout = false): array
    {
        $projection = new StandaloneReceiptProjection($this->db);
        $booking = (new FinanceBookedCurrency($this->db))->document($clinic, 'f.id', 'f.created_at');
        $last = 0;
        $sources = [];
        do {
            $rows = $this->db->table('finances f')->select('f.*')->select($booking.' AS booked_currency', false)
                ->where(['f.clinic_id'=>$clinic, 'f.patient_id'=>$patient, 'f.transaction_type'=>'payment',
                    'f.currency'=>$unit, 'f.payment_status'=>'paid', 'f.id >'=>$last])
                ->groupStart()->where('f.expense_category', null)->orWhere('f.expense_category !=', 'inventory_cogs')->groupEnd()
                ->orderBy('f.id')->limit(500)->get()->getResultArray();
            if (!$rows) break;
            $last = (int)end($rows)['id'];
            $children = $projection->ledgerPayments($rows, $clinic);
            $documents = $projection->withBalances($rows, $clinic, $children);
            [$credits] = $this->projectedCreditState($clinic, $documents, $today, $children);
            $batch = self::creditSources($documents, $credits, $unit);
            if ($checkout && $batch) {
                $latest = $this->db->table(self::TABLE)->select('receipt_id, MAX(id) AS last_link')
                    ->where('clinic_id', $clinic)->whereIn('receipt_id', array_keys($batch))->groupBy('receipt_id')->get()->getResultArray();
                $links = array_column($latest, 'last_link', 'receipt_id');
                foreach ($rows as $row) {
                    $id = (int)$row['id'];
                    if (!isset($batch[$id])) continue;
                    $batch[$id]['revision'] = self::sourceRevision($row, $today, $batch[$id]['free'], (int)($links[$id] ?? 0));
                }
            }
            $sources += $batch;
        } while (count($rows) === 500);
        uksort($sources, static fn($a, $b) => [$sources[$a]['date'], $a] <=> [$sources[$b]['date'], $b]);
        return $sources;
    }

    public static function suggestedAmounts(array $sources, int $due): array
    {
        $amounts = [];
        foreach ($sources as $id=>$source) {
            $use = min($due, $source['free']);
            $amounts[$id] = $use ? Money::decimal($use) : '';
            $due -= $use;
        }
        return $amounts;
    }

    /** Only finance viewers with edit authority reach these collection controls. */
    public function creditOffer(int $clinic, int $patient, array $invoiceIds, ?array $ledger = null, ?array $annotated = null, ?array $positions = null,
        ?array &$allocationTargets = null): ?array
    {
        if (!$invoiceIds || $patient <= 0 || !self::correctionsAvailable($this->db)
            || !$this->db->tableExists('finance_payments')) return null;
        $access = new PermissionService($this->db);
        $actor = (int)session('user_id');
        if (!$access->allowsClinicWork($actor, $clinic)) return null;
        $unit = (new FinanceBookedCurrency($this->db))->reportingUnit($clinic);
        if (!$unit) return null;
        $today = ClinicWorkflowFormatter::forClinic($this->db, $clinic)->currentDate();
        if (isset($ledger['children'])) {
            [$credits] = $this->projectedCreditState($clinic, $ledger['documents'], $today, $ledger['children']);
            $ledger = [$ledger['documents'], $credits];
        }
        $sources = $ledger ? self::creditSources($ledger[0], $ledger[1], $unit)
            : $this->availableSources($clinic, $patient, $unit, $today);
        // A fully allocated receipt can still move. Reuse the same batched checks for the ledger.
        if (!$sources && ($allocationTargets === null || !array_filter($ledger[0] ?? [],
            static fn($row) => !empty($row['standalone_receipt']['allocated_invoices'])))) return null;
        // Only reuse server-annotated choices from this patient's statement snapshot.
        $targets = [];
        $eligible = $annotated === null ? null : array_column($annotated, 'eligible', 'id');
        foreach (array_chunk($invoiceIds, 100) as $ids) {
            $flags = $eligible;
            if ($flags === null) {
                $rows = array_map(static fn($id) => ['id'=>$id], $ids);
                $choices = $this->annotateChoices($clinic, $patient, $unit, $today, compact('rows'), $positions);
                $flags = array_column($choices['rows'], 'eligible', 'id');
            }
            foreach ($ids as $id) {
                if (($flags[$id] ?? false) === true) $targets[] = (int)$id;
            }
        }
        if ($allocationTargets !== null) $allocationTargets = array_fill_keys($targets, true);
        if (!$sources || !$targets) return null;
        $available = array_sum(array_column($sources, 'free'));
        return compact('patient', 'targets', 'unit') + [
            'available'=>$available <= Money::MAX_CENTS ? Money::decimal($available) : null,
            'canApply'=>$access->hasPermission($actor, 'patients', 'view'),
        ];
    }

    /** Verify required engine, enum, unique keys and complete MariaDB CHECK clauses. */
    public static function compatibleDefinition(string $ddl): bool
    {
        $compact = static fn(string $s): string => (string) preg_replace(
            '/_(?:utf8mb4|utf8mb3|utf8|ascii|latin1)(?=\')/',
            '',
            strtolower((string) preg_replace('/[\s`]+/', '', $s))
        );
        $table = $compact($ddl);
        foreach ([
            "operationenum('apply','move','release','refund','void')",
            'engine=innodb',
            'uniquekeyuq_receipt_leg(clinic_id,request_key,leg)',
            'uniquekeyreceipt_void(clinic_id,void_payment_id)',
        ] as $required) {
            if (!str_contains($table, $required)) {
                return false;
            }
        }
        $checks = self::extractChecks($ddl);
        if ($checks === null || count($checks) < 4) {
            return false;
        }
        $z = '0(?:\.0+)?';
        $pos = "(?:amount_base>{$z}|{$z}<amount_base)";
        $neg = "(?:amount_base<{$z}|{$z}>amount_base)";
        $neq = '(?:<>|!=)';
        $vr = "operationin\\('(?:void','refund|refund','void)'\\)";
        $leg1 = "(?:(?:leg=1|1=leg)and{$neg}|{$neg}and(?:leg=1|1=leg))";
        $leg2 = "(?:(?:leg=2|2=leg)and{$pos}|{$pos}and(?:leg=2|2=leg))";
        $movePair = "(?:(?:\\({$leg1}\\)|{$leg1})or(?:\\({$leg2}\\)|{$leg2})|(?:\\({$leg2}\\)|{$leg2})or(?:\\({$leg1}\\)|{$leg1}))";
        $moveSigns = "\\({$movePair}\\)";
        $canon = static fn(string $e): string => self::stripOuterParens($compact($e));
        $patterns = [
            'void_payment' => "/^(?:(?:\\({$vr}\\)|{$vr})=(?:\\(void_payment_idisnotnull\\)|void_payment_idisnotnull)|(?:\\(void_payment_idisnotnull\\)|void_payment_idisnotnull)=(?:\\({$vr}\\)|{$vr}))$/D",
            'self_ref' => "/^(?:invoice_idisnullor(?:invoice_id{$neq}receipt_id|receipt_id{$neq}invoice_id)|(?:invoice_id{$neq}receipt_id|receipt_id{$neq}invoice_id)orinvoice_idisnull)$/D",
            'leg_nonzero' => "/^(?:(?:leg>=1|1<=leg)and(?:amount_base{$neq}{$z}|{$z}{$neq}amount_base)|(?:amount_base{$neq}{$z}|{$z}{$neq}amount_base)and(?:leg>=1|1<=leg))$/D",
        ];
        $matrix = [
            'vr' => "/^(?:{$vr}andinvoice_idisnulland{$pos}|invoice_idisnulland{$vr}and{$pos}|{$pos}andinvoice_idisnulland{$vr})$/D",
            'apply' => "/^(?:(?:operation='apply'|'apply'=operation)andinvoice_idisnotnulland{$pos})$/D",
            'release' => "/^(?:(?:operation='release'|'release'=operation)andinvoice_idisnotnulland{$neg})$/D",
            'move' => "/^(?:(?:operation='move'|'move'=operation)andinvoice_idisnotnullandlegin\\((?:1,2|2,1)\\)and{$moveSigns})$/D",
        ];
        $found = ['void_payment' => false, 'self_ref' => false, 'leg_nonzero' => false, 'matrix' => false];
        foreach ($checks as $raw) {
            $expr = $canon($raw);
            $matched = false;
            foreach ($patterns as $name => $regex) {
                if (preg_match($regex, $expr)) {
                    $found[$name] = true;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $branches = self::splitTopLevelOr($raw);
                if (count($branches) === 4) {
                    $seen = ['vr' => false, 'apply' => false, 'release' => false, 'move' => false];
                    $ok = true;
                    foreach ($branches as $branch) {
                        $b = $canon($branch);
                        $hit = false;
                        foreach ($matrix as $key => $regex) {
                            if (preg_match($regex, $b)) {
                                $seen[$key] = true;
                                $hit = true;
                                break;
                            }
                        }
                        if (!$hit) {
                            $ok = false;
                            break;
                        }
                    }
                    if ($ok && !in_array(false, $seen, true)) {
                        $found['matrix'] = true;
                        $matched = true;
                    }
                }
            }
            if (!$matched && preg_match('/\b(operation|void_payment_id|invoice_id|receipt_id|leg|amount_base)\b/i', $raw)) {
                return false;
            }
        }
        return !in_array(false, $found, true);
    }

    /** Single-pass quote/backtick-aware scanner for DDL CHECK extraction and top-level OR splitting. */
    private static function extractChecks(string $ddl): ?array
    {
        $checks = [];
        $len = strlen($ddl);
        $inSingle = $inBacktick = false;
        $depth = 0;
        $checkStart = $checkDepth = -1;
        for ($i = 0; $i < $len; $i++) {
            $ch = $ddl[$i];
            if ($inSingle) {
                if ($ch === '\\' && $i + 1 < $len) $i++;
                elseif ($ch === "'") { if ($i + 1 < $len && $ddl[$i + 1] === "'") $i++; else $inSingle = false; }
                continue;
            }
            if ($inBacktick) { if ($ch === '`') $inBacktick = false; continue; }
            if ($ch === "'") { $inSingle = true; continue; }
            if ($ch === '`') { $inBacktick = true; continue; }
            if ($ch === '(') { $depth++; continue; }
            if ($ch === ')') {
                $depth--;
                if ($depth < 0) return null;
                if ($checkStart !== -1 && $depth === $checkDepth - 1) {
                    $checks[] = substr($ddl, $checkStart, $i - $checkStart);
                    $checkStart = $checkDepth = -1;
                }
                continue;
            }
            if ($checkStart === -1 && $i + 5 <= $len && strncasecmp(substr($ddl, $i, 5), 'check', 5) === 0
                && ($i === 0 || (!ctype_alnum($ddl[$i - 1]) && $ddl[$i - 1] !== '_'))
                && ($i + 5 === $len || (!ctype_alnum($ddl[$i + 5]) && $ddl[$i + 5] !== '_'))) {
                $open = $i + 5;
                while ($open < $len && ctype_space($ddl[$open])) $open++;
                if ($open < $len && $ddl[$open] === '(') {
                    $depth++;
                    $checkStart = $open + 1;
                    $checkDepth = $depth;
                    $i = $open;
                }
            }
        }
        return ($inSingle || $inBacktick || $depth !== 0 || $checkStart !== -1) ? null : $checks;
    }

    private static function stripOuterParens(string $expr): string
    {
        $expr = trim($expr);
        while ($expr !== '' && $expr[0] === '(' && str_ends_with($expr, ')')) {
            $depth = 0;
            $len = strlen($expr);
            $inSingle = $inBacktick = false;
            for ($i = 0; $i < $len; $i++) {
                $ch = $expr[$i];
                if ($inSingle) {
                    if ($ch === '\\' && $i + 1 < $len) $i++;
                    elseif ($ch === "'") { if ($i + 1 < $len && $expr[$i + 1] === "'") $i++; else $inSingle = false; }
                    continue;
                }
                if ($inBacktick) { if ($ch === '`') $inBacktick = false; continue; }
                if ($ch === "'") $inSingle = true;
                elseif ($ch === '`') $inBacktick = true;
                elseif ($ch === '(') $depth++;
                elseif ($ch === ')' && --$depth === 0 && $i < $len - 1) return $expr;
            }
            if ($depth !== 0) return $expr;
            $expr = trim(substr($expr, 1, -1));
        }
        return $expr;
    }

    /** @return list<string> */
    private static function splitTopLevelOr(string $expr): array
    {
        $expr = self::stripOuterParens($expr);
        $parts = [];
        $start = $depth = 0;
        $len = strlen($expr);
        $inSingle = $inBacktick = false;
        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($inSingle) {
                if ($ch === '\\' && $i + 1 < $len) $i++;
                elseif ($ch === "'") { if ($i + 1 < $len && $expr[$i + 1] === "'") $i++; else $inSingle = false; }
                continue;
            }
            if ($inBacktick) { if ($ch === '`') $inBacktick = false; continue; }
            if ($ch === "'") $inSingle = true;
            elseif ($ch === '`') $inBacktick = true;
            elseif ($ch === '(') $depth++;
            elseif ($ch === ')') $depth--;
            elseif ($depth === 0 && $i + 2 <= $len && strncasecmp(substr($expr, $i, 2), 'or', 2) === 0
                && ($i === 0 || (!ctype_alnum($expr[$i - 1]) && $expr[$i - 1] !== '_'))
                && ($i + 2 === $len || (!ctype_alnum($expr[$i + 2]) && $expr[$i + 2] !== '_'))) {
                $parts[] = trim(substr($expr, $start, $i - $start));
                $i += 1;
                $start = $i + 1;
            }
        }
        $parts[] = trim(substr($expr, $start));
        return $parts;
    }

    /** Append only proven reversals/refunds of the same clinic's direct receipt, using f/fp aliases. */
    public static function includeVoids(BaseConnection $db, \CodeIgniter\Database\BaseBuilder $query): void
    {
        if (!$db->tableExists(self::TABLE)) return;
        $links = $db->escapeIdentifiers($db->prefixTable(self::TABLE));
        $query->orGroupStart()->where('f.transaction_type', 'payment')->whereIn('fp.type', ['void', 'refund'])
            ->where("EXISTS (SELECT 1 FROM {$links} l WHERE l.clinic_id=fp.clinic_id
                AND l.receipt_id=fp.finance_id
                AND ((l.operation='void' AND fp.type='void') OR (l.operation='refund' AND fp.type='refund'))
                AND l.void_payment_id=fp.id
                AND l.amount_base=fp.amount AND BINARY l.currency=BINARY fp.currency)", null, false)->groupEnd();
    }

    public static function history(BaseConnection $db, int $clinic, int $id, bool $lock = false, bool $required = false): array
    {
        if (!$db->tableExists(self::TABLE)) {
            if ($required) throw new FinanceSettlementConflict('RECEIPT_LINKS_SCHEMA_REQUIRED', 503);
            return [];
        }
        $sql = $db->table(self::TABLE)->where('clinic_id', $clinic)
            ->groupStart()->where('receipt_id', $id)->orWhere('invoice_id', $id)->groupEnd()
            ->orderBy('id')->getCompiledSelect();
        return $db->query($sql . ($lock ? ' FOR UPDATE' : ''))->getResultArray();
    }

    /** Keep display references out of the locked revision snapshot. */
    public static function displayHistory(BaseConnection $db, int $clinic, int $id): array
    {
        $rows = self::history($db, $clinic, $id);
        if (!$rows) return [];
        $ids = array_values(array_unique(array_filter([...array_column($rows, 'invoice_id'), ...array_column($rows, 'receipt_id')])));
        $records = $ids ? $db->table('finances')->select('id,transaction_id')->where('clinic_id', $clinic)
            ->whereIn('id', $ids)->get()->getResultArray() : [];
        $numbers = array_column($records, 'transaction_id', 'id');

        $actorIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'actor_id')))));
        $actors = [];
        if ($actorIds) {
            foreach ($db->table('users')->select('id,first_name,last_name')->whereIn('id', $actorIds)->get()->getResultArray() as $user) {
                $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                if ($name !== '') $actors[(int)$user['id']] = $name;
            }
        }

        $notesByLink = $replacements = [];
        $receiptIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'receipt_id')))));
        if ($receiptIds) {
            $logs = $db->table('activity_logs')->select('entity_id, action, description, metadata')
                ->where(['clinic_id' => $clinic, 'entity_type' => 'finance'])
                ->whereIn('entity_id', $receiptIds)
                ->whereIn('action', ['receipt_apply', 'receipt_move', 'receipt_release', 'void', 'refund', 'create'])
                ->orderBy('id', 'ASC')
                ->get()->getResultArray();
            foreach ($logs as $log) {
                $logReceiptId = (int)($log['entity_id'] ?? 0);
                $action = (string)($log['action'] ?? '');
                $meta = json_decode((string)($log['metadata'] ?? ''), true);
                if ($action === 'void' && ($meta['source_finance_id'] ?? null) === $logReceiptId
                    && isset($meta['link_id'], $meta['replacement_id'])) {
                    $replacements[$logReceiptId][(int) $meta['link_id']] = (int) $meta['replacement_id'];
                }
                if ($logReceiptId <= 0 || !is_array($meta) || !is_string($meta['note'] ?? null)) {
                    continue;
                }
                if ($action === 'create') {
                    if (($log['description'] ?? '') !== 'receipt_replacement'
                        || ($meta['replacement_id'] ?? null) !== $logReceiptId
                        || ($meta['source_finance_id'] ?? 0) <= 0) continue;
                    $action = 'receipt_apply';
                } elseif (array_key_exists('source_finance_id', $meta) && (int)$meta['source_finance_id'] !== $logReceiptId) {
                    continue;
                }
                $trimmedNote = trim($meta['note']);
                if ($trimmedNote === '') {
                    continue;
                }
                $matchedIds = [];
                if (isset($meta['link_ids']) && is_array($meta['link_ids'])) {
                    foreach ($meta['link_ids'] as $lid) {
                        if (is_int($lid) && $lid > 0) {
                            $matchedIds[] = $lid;
                        } elseif (is_string($lid) && preg_match('/^[1-9][0-9]*$/D', $lid)) {
                            $matchedIds[] = (int)$lid;
                        }
                    }
                }
                if (isset($meta['link_id'])) {
                    $legacyId = $meta['link_id'];
                    if (is_int($legacyId) && $legacyId > 0) {
                        $matchedIds[] = $legacyId;
                    } elseif (is_string($legacyId) && preg_match('/^[1-9][0-9]*$/D', $legacyId)) {
                        $matchedIds[] = (int)$legacyId;
                    }
                }
                foreach (array_unique($matchedIds) as $lid) {
                    $notesByLink[$logReceiptId][$action][$lid] = $trimmedNote;
                }
            }
        }

        $allowedActionsByOp = [
            'apply' => ['receipt_apply'],
            'move' => ['receipt_move'],
            'release' => ['receipt_release', 'void', 'refund'],
            'refund' => ['refund'],
            'void' => ['void'],
        ];
        foreach ($rows as &$row) {
            $row['invoice_number'] = $numbers[$row['invoice_id']] ?? null;
            $row['receipt_number'] = $numbers[$row['receipt_id']] ?? null;
            $row['actor_name'] = $actors[(int)($row['actor_id'] ?? 0)] ?? null;
            $rowReceiptId = (int)($row['receipt_id'] ?? 0);
            $rowLinkId = (int)($row['id'] ?? 0);
            $rowOp = (string)($row['operation'] ?? '');
            if ($rowOp === 'void' && isset($replacements[$rowReceiptId][$rowLinkId])) {
                $row['replacement_id'] = $replacements[$rowReceiptId][$rowLinkId];
            }
            $note = null;
            foreach ($allowedActionsByOp[$rowOp] ?? [] as $allowedAction) {
                if (isset($notesByLink[$rowReceiptId][$allowedAction][$rowLinkId])) {
                    $note = $notesByLink[$rowReceiptId][$allowedAction][$rowLinkId];
                    break;
                }
            }
            $row['note'] = $note;
        }
        unset($row);
        return $rows;
    }

    /** Patient-safe printout history: never expose internal reasons, notes, actor details or keys. */
    public static function printHistory(BaseConnection $db, int $clinic, int $id): array
    {
        $rows = self::history($db, $clinic, $id);
        if (!$rows) return [];
        $ids = array_values(array_unique(array_filter([...array_column($rows, 'invoice_id'), ...array_column($rows, 'receipt_id')])));
        $records = $ids ? $db->table('finances')->select('id,transaction_id')->where('clinic_id', $clinic)
            ->whereIn('id', $ids)->get()->getResultArray() : [];
        $numbers = array_column($records, 'transaction_id', 'id');
        $public = [];
        foreach ($rows as $row) {
            $public[] = [
                'id' => (int)$row['id'],
                'clinic_id' => $clinic,
                'receipt_id' => (int)$row['receipt_id'],
                'invoice_id' => $row['invoice_id'] !== null ? (int)$row['invoice_id'] : null,
                'void_payment_id' => isset($row['void_payment_id']) ? (int)$row['void_payment_id'] : null,
                'invoice_number' => $numbers[$row['invoice_id']] ?? null,
                'receipt_number' => $numbers[$row['receipt_id']] ?? null,
                'operation' => (string)$row['operation'],
                'amount_base' => (string)$row['amount_base'],
                'currency' => (string)$row['currency'],
                'business_date' => (string)$row['business_date'],
            ];
        }
        return $public;
    }

    private static function isSameDayReceipt(array $receipt, string $today): bool
    {
        return ($receipt['paid_date'] ?? null) === $today && ($receipt['transaction_date'] ?? null) === $today;
    }

    private static function receiptBaseIneligibility(array $receipt, string $today): ?string
    {
        $patient = (int)($receipt['patient_id'] ?? 0);
        if (!$patient || ($receipt['transaction_type'] ?? '') !== 'payment' || ($receipt['payment_status'] ?? '') !== 'paid') {
            return 'invalid_status';
        }
        $paidDate = $receipt['paid_date'] ?? null;
        $txnDate = $receipt['transaction_date'] ?? null;
        if (!ClinicSchedulingSettings::validDate($paidDate) || !ClinicSchedulingSettings::validDate($txnDate)) {
            return 'invalid_receipt_date';
        }
        if ($paidDate > $today || $txnDate > $today) {
            return 'future_receipt_date';
        }
        if (!empty($receipt['examination_id']) || !empty($receipt['source_entity_type'])) {
            return 'has_clinical_link';
        }
        if (!in_array($receipt['payment_method'] ?? '', ['cash', 'card', 'bank_transfer'], true)
            || !(new FinanceTreasuryService())->isCompatibleLiquidityAccount(
                (string)$receipt['payment_method'], 'in', (string)($receipt['liquidity_account'] ?? ''), 'payment'
            )) {
            return 'unsupported_method';
        }
        if (!preg_match('/^1(?:\.0+)?$/D', (string)($receipt['exchange_rate'] ?? ''))) {
            return 'fx_converted';
        }
        try {
            $total = Money::nonNegative($receipt['total_amount'] ?? null);
            if (!$total || Money::cents($receipt['amount_paid'] ?? null) !== $total
                || Money::cents($receipt['amount_original'] ?? null) !== $total
                || Money::cents($receipt['amount'] ?? null) !== $total
                || Money::cents($receipt['balance_due'] ?? null) !== 0) {
                return 'ledger_mismatch';
            }
            if (Money::cents($receipt['tax_amount'] ?? 0) || Money::cents($receipt['discount_amount'] ?? 0)) {
                return 'has_discount_or_tax';
            }
        } catch (\DomainException) {
            return 'ledger_mismatch';
        }
        return null;
    }

    /** Exact 1:1 bijection between finance_payments on a direct receipt and void/refund links. */
    public static function verifyReceiptPayments(int $clinic, int $source, string $unit, array $payments, array $history): bool
    {
        $expected = [];
        foreach ($history as $leg) {
            if ((int)($leg['clinic_id'] ?? 0) !== $clinic || (int)($leg['receipt_id'] ?? 0) !== $source
                || ($leg['currency'] ?? null) !== $unit) {
                return false;
            }
            if (!in_array($leg['operation'] ?? '', ['void', 'refund'], true)) {
                continue;
            }
            $pid = (int)($leg['void_payment_id'] ?? 0);
            if ($pid <= 0 || isset($expected[$pid])) {
                return false;
            }
            try {
                $expected[$pid] = [
                    'operation' => $leg['operation'],
                    'date' => $leg['business_date'],
                    'amount' => Money::nonNegative($leg['amount_base'] ?? null),
                ];
            } catch (\DomainException) {
                return false;
            }
        }
        foreach ($payments as $payment) {
            $pid = (int)($payment['id'] ?? 0);
            if ((int)($payment['clinic_id'] ?? 0) !== $clinic || (int)($payment['finance_id'] ?? 0) !== $source
                || !isset($expected[$pid]) || ($payment['type'] ?? '') !== $expected[$pid]['operation']) {
                return false;
            }
            try {
                if (Money::nonNegative($payment['amount'] ?? null) !== $expected[$pid]['amount']
                    || Money::nonNegative($payment['amount_original'] ?? null) !== $expected[$pid]['amount']
                    || ($payment['payment_date'] ?? null) !== $expected[$pid]['date']) {
                    return false;
                }
            } catch (\DomainException) {
                return false;
            }
            if (($payment['currency'] ?? null) !== $unit
                || (array_key_exists('booked_unit', $payment) && $payment['booked_unit'] !== $unit)
                || !preg_match('/^1(?:\.0+)?$/D', (string)($payment['exchange_rate'] ?? ''))) {
                return false;
            }
            unset($expected[$pid]);
        }
        return $expected === [];
    }

    /** Only provably unrelated refunds (explicitly linked elsewhere or strictly prior in id, date & created_at) are skipped. */
    private function ambiguousLegacyRefund(int $clinic, array $receipt, bool $lock = false): ?array
    {
        $patient = (int)($receipt['patient_id'] ?? 0);
        $receiptId = (int)($receipt['id'] ?? 0);
        $paidDate = $receipt['paid_date'] ?? null;
        $txnDate = $receipt['transaction_date'] ?? null;
        $receiptMinDate = ClinicSchedulingSettings::validDate($paidDate) && ClinicSchedulingSettings::validDate($txnDate)
            ? min($paidDate, $txnDate) : null;
        $receiptCreated = (string)($receipt['created_at'] ?? '');

        $sql = self::legacyRefundQuery($this->db, $clinic, [$patient])
            ->orderBy('id')->getCompiledSelect();
        $refunds = $this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->getResultArray();
        foreach ($refunds as $ref) {
            $srcType = (string)($ref['source_entity_type'] ?? '');
            $srcId = (int)($ref['source_entity_id'] ?? 0);
            if (in_array($srcType, ['finance', 'receipt'], true) && $srcId > 0) {
                if ($srcId !== $receiptId) {
                    continue;
                }
                return $ref;
            }
            $refPaid = $ref['paid_date'] ?? null;
            $refTxn = $ref['transaction_date'] ?? null;
            $refCreated = (string)($ref['created_at'] ?? '');
            // Same-day unlinked refunds need manager review. The legacy dates
            // are editable, and insertion order alone cannot identify backing.
            $strictlyPrior = $receiptMinDate !== null
                && (int)$ref['id'] < $receiptId
                && $srcId !== $receiptId
                && ClinicSchedulingSettings::validDate($refPaid)
                && ClinicSchedulingSettings::validDate($refTxn)
                && $refPaid < $receiptMinDate
                && $refTxn < $receiptMinDate
                && $refCreated !== ''
                && $receiptCreated !== ''
                && $refCreated < $receiptCreated;
            if ($strictlyPrior) {
                continue;
            }
            return $ref;
        }
        return null;
    }

    /** Material receipt ownership and financial terms bound to explicit classification evidence. */
    public static function classificationTerms(array $receipt): array
    {
        $normMoney = static function (mixed $v, bool $emptyAsZero = false): ?string {
            if ($v === null || $v === '') {
                return $emptyAsZero ? '0.00' : null;
            }
            try {
                return Money::decimal(Money::cents($v));
            } catch (\DomainException) {
                return (string)$v;
            }
        };
        $rate = $receipt['exchange_rate'] ?? null;
        $normRate = ($rate === null || $rate === '') ? null
            : (preg_match('/^1(?:\.0+)?$/D', (string)$rate) ? '1' : (string)$rate);
        return [
            'clinic_id' => (int)($receipt['clinic_id'] ?? 0),
            'patient_id' => (int)($receipt['patient_id'] ?? 0),
            'examination_id' => !empty($receipt['examination_id']) ? (int)$receipt['examination_id'] : null,
            'source_entity_type' => ($receipt['source_entity_type'] ?? '') !== '' ? (string)$receipt['source_entity_type'] : null,
            'source_entity_id' => !empty($receipt['source_entity_id']) ? (int)$receipt['source_entity_id'] : null,
            'transaction_type' => (string)($receipt['transaction_type'] ?? ''),
            'payment_status' => (string)($receipt['payment_status'] ?? ''),
            'currency' => (string)($receipt['currency'] ?? ''),
            'exchange_rate' => $normRate,
            'amount' => $normMoney($receipt['amount'] ?? null),
            'amount_original' => $normMoney($receipt['amount_original'] ?? null),
            'total_amount' => $normMoney($receipt['total_amount'] ?? null),
            'amount_paid' => $normMoney($receipt['amount_paid'] ?? null),
            'balance_due' => $normMoney($receipt['balance_due'] ?? null),
            'discount_amount' => $normMoney($receipt['discount_amount'] ?? 0, true),
            'tax_percentage' => $normMoney($receipt['tax_percentage'] ?? 0, true),
            'tax_amount' => $normMoney($receipt['tax_amount'] ?? 0, true),
            'payment_method' => (string)($receipt['payment_method'] ?? ''),
            'liquidity_account' => (string)($receipt['liquidity_account'] ?? ''),
            'paid_date' => ($receipt['paid_date'] ?? '') !== '' ? $receipt['paid_date'] : null,
            'transaction_date' => ($receipt['transaction_date'] ?? '') !== '' ? $receipt['transaction_date'] : null,
        ];
    }

    public static function classificationTermsHash(array $receipt): string
    {
        return hash('sha256', json_encode(self::classificationTerms($receipt), JSON_THROW_ON_ERROR));
    }

    public static function changesClassifiedTerms(array $before, array $after): bool
    {
        return self::classificationTermsHash($before) !== self::classificationTermsHash(array_merge($before, $after));
    }

    public static function latestClassificationId(BaseConnection $db, int $clinic, int $id, bool $lock = false): ?int
    {
        if ($clinic <= 0 || $id <= 0 || !$db->tableExists('activity_logs')) {
            return null;
        }
        $sql = $db->table('activity_logs')->select('id')
            ->where(['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $id, 'action' => 'receipt_classify'])
            ->orderBy('id', 'DESC')->limit(1)->getCompiledSelect();
        $row = $db->query($sql . ($lock ? ' FOR UPDATE' : ''))->getRowArray();
        return $row ? (int)$row['id'] : null;
    }

    public static function hasClassification(BaseConnection $db, int $clinic, int $id, bool $lock = false): bool
    {
        return self::latestClassificationId($db, $clinic, $id, $lock) !== null;
    }

    /** Require a verified 64-hex receipt_terms_hash binding; legacy partial metadata fails closed. */
    private static function classificationMatchesReceipt(array $stored, array $receipt): bool
    {
        $hash = $stored['receipt_terms_hash'] ?? null;
        return is_string($hash)
            && preg_match('/^[a-f0-9]{64}$/D', $hash) === 1
            && hash_equals($hash, self::classificationTermsHash($receipt));
    }

    /** Only called for a newly inserted patient payment in its creation transaction. */
    public function recordAdvance(array $receipt, int $actor, string $unit, string $today): bool
    {
        if (($receipt['currency'] ?? '') !== $unit || self::receiptBaseIneligibility($receipt, $today) !== null) {
            return false;
        }
        if ($this->db->transDepth !== 1 || $actor <= 0 || (int) $receipt['created_by'] !== $actor) {
            throw new \RuntimeException('Missing payment creation context.');
        }
        $this->writeClassification($receipt, $actor, $unit, $today, date(DATE_ATOM), ['origin' => 'creation']);
        return true;
    }

    private function writeClassification(array $receipt, int $actor, string $unit, string $day, string $at, array $details): void
    {
        $now = date('Y-m-d H:i:s');
        $meta = $details + [
            'audit_context' => ['channel' => $this->channel(), 'at' => $at],
            'classification' => 'patient_advance',
            'source_finance_id' => (int) $receipt['id'],
            'patient_id' => (int) $receipt['patient_id'],
            'total_amount' => Money::decimal(Money::nonNegative($receipt['total_amount'])),
            'receipt_terms_hash' => self::classificationTermsHash($receipt),
            'booked_currency' => $unit,
            'original_receipt_date' => $receipt['paid_date'],
            'original_transaction_date' => $receipt['transaction_date'],
            'business_date' => $day,
            'recorded_at' => $at,
        ];
        if (!$this->db->table('activity_logs')->insert([
            'clinic_id' => (int) $receipt['clinic_id'], 'user_id' => $actor, 'action' => 'receipt_classify',
            'entity_type' => 'finance', 'entity_id' => (int) $receipt['id'], 'description' => 'receipt_classify',
            'metadata' => json_encode($meta, JSON_THROW_ON_ERROR),
            'ip_address' => TreasuryWriteGuard::requestIp(), 'created_at' => $now, 'updated_at' => $now,
        ])) {
            throw new \RuntimeException('Unable to record payment purpose.');
        }
    }

    private function storedClassification(int $clinic, int $source, bool $lock = false): ?array
    {
        $sql = $this->db->table('activity_logs')->select('id, user_id, metadata, created_at')
            ->where(['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $source, 'action' => 'receipt_classify'])
            ->orderBy('id', 'DESC')->limit(1)->getCompiledSelect();
        $row = $this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->getRowArray();
        if (!$row) return null;
        $meta = json_decode((string)($row['metadata'] ?? ''), true);
        if (!is_array($meta) || !in_array($meta['classification'] ?? '', ['patient_advance', 'separate_income'], true)) {
            return null;
        }
        return [
            'id' => (int)($row['id'] ?? 0),
            'classification' => $meta['classification'],
            'actor_id' => (int)($row['user_id'] ?? 0),
            'reason' => is_string($meta['reason'] ?? null) ? $meta['reason'] : null,
            'recorded_at' => $row['created_at'] ?? null,
            'receipt_terms_hash' => is_string($meta['receipt_terms_hash'] ?? null) ? $meta['receipt_terms_hash'] : null,
            'patient_id' => isset($meta['patient_id']) ? (int)$meta['patient_id'] : null,
            'total_amount' => is_string($meta['total_amount'] ?? null) ? $meta['total_amount'] : null,
            'booked_currency' => is_string($meta['booked_currency'] ?? null) ? $meta['booked_currency'] : null,
            'original_receipt_date' => is_string($meta['original_receipt_date'] ?? null) ? $meta['original_receipt_date'] : null,
            'original_transaction_date' => is_string($meta['original_transaction_date'] ?? null) ? $meta['original_transaction_date'] : null,
        ];
    }

    private static function receiptClassification(array $receipt, string $today, bool $linked, ?array $stored): string
    {
        return match (true) {
            $linked => 'linked_funds',
            $stored !== null && !self::classificationMatchesReceipt($stored, $receipt) => 'unclassified_historical',
            ($stored['classification'] ?? null) === 'separate_income' => 'classified_income',
            ($stored['classification'] ?? null) === 'patient_advance' => 'classified_advance',
            $stored === null && self::isSameDayReceipt($receipt, $today) => 'same_day_direct',
            default => 'unclassified_historical',
        };
    }

    /** Single diagnostic source of truth for eligibility, classification, remainder vs usable funds, and valid actions. */
    public function inspect(int $clinic, array $receipt, string $today, ?array $history = null, ?array $payments = null): array
    {
        $source = (int)($receipt['id'] ?? 0);
        $unit = (string)($receipt['currency'] ?? '');
        $recordedAt = date(DATE_ATOM);
        $base = [
            'eligible' => false,
            'can_classify' => false,
            'requires_classification' => false,
            'classification' => 'restricted',
            'reason_code' => null,
            'restricted_reason' => null,
            'evidence_needed' => 'manager_reconciliation',
            'reviewer_role' => 'clinic_manager',
            'funds' => null,
            'recorded_remainder_cents' => null,
            'usable_now_cents' => null,
            'operations' => [],
            'original_receipt_date' => $receipt['paid_date'] ?? null,
            'original_transaction_date' => $receipt['transaction_date'] ?? null,
            'business_date' => $today,
            'recorded_at' => $recordedAt,
        ];
        if ((int)($receipt['clinic_id'] ?? 0) !== $clinic || $source <= 0) {
            return ['reason_code' => 'clinic_mismatch', 'restricted_reason' => 'restricted'] + $base;
        }
        $history ??= self::history($this->db, $clinic, $source);
        // Even read-only and voided receipts must reconcile before we can quote any funds.
        if ($history) {
            $payments ??= $this->db->table('finance_payments')->where(['clinic_id' => $clinic, 'finance_id' => $source])->get()->getResultArray();
            if (!self::verifyReceiptPayments($clinic, $source, $unit, $payments, $history)) {
                return ['reason_code' => 'has_unlinked_payments', 'restricted_reason' => self::restrictionReasonKey('has_unlinked_payments')] + $base;
            }
        }
        $funds = null;
        try {
            $total = Money::nonNegative($receipt['total_amount'] ?? null);
            if ($total > 0) {
                $funds = self::funds($total, $history);
            }
        } catch (\DomainException) {
            return ['reason_code' => 'invalid_link_history', 'restricted_reason' => 'restricted'] + $base;
        }
        if ($funds !== null) {
            if (!self::writesEnabled()) {
                // Never quote refundable amounts while link writes are paused.
                unset($funds['refundable'], $funds['refundable_with_release']);
            }
            $base['funds'] = $funds;
            $base['recorded_remainder_cents'] = $funds['free'];
            if ($funds['void']) {
                return [
                    'classification' => 'voided',
                    'reason_code' => 'already_voided',
                    'evidence_needed' => 'none',
                    'reviewer_role' => null,
                    'usable_now_cents' => 0,
                ] + $base;
            }
        }
        $ineligible = self::receiptBaseIneligibility($receipt, $today);
        if ($ineligible !== null) {
            $isClinical = $ineligible === 'has_clinical_link' && self::isClinicalSource($receipt);
            $restrictedKey = $ineligible === 'has_clinical_link'
                ? self::sourceRestrictionKey($receipt)
                : self::restrictionReasonKey($ineligible);
            $evidenceKey = $ineligible === 'has_clinical_link'
                ? ($isClinical ? 'review_clinical_source' : 'review_source_record')
                : 'manager_reconciliation';
            return [
                'reason_code' => $ineligible,
                'restricted_reason' => $restrictedKey,
                'evidence_needed' => $evidenceKey,
            ] + $base;
        }
        $stored = $history === [] ? $this->storedClassification($clinic, $source, false) : null;
        $classification = self::receiptClassification($receipt, $today, $history !== [], $stored);
        if (!self::writesEnabled()) {
            return [
                'classification' => $classification,
                'reason_code' => 'receipt_links_disabled',
                'restricted_reason' => 'writesDisabled',
                'evidence_needed' => 'none',
                'reviewer_role' => null,
                'usable_now_cents' => 0,
            ] + $base;
        }
        if ($this->db->table('provider_payouts')->where(['clinic_id' => $clinic, 'finance_id' => $source])->limit(1)->get()->getRowArray()) {
            return ['reason_code' => 'has_provider_payouts', 'restricted_reason' => self::restrictionReasonKey('has_provider_payouts')] + $base;
        }
        $payments ??= $this->db->table('finance_payments')->where(['clinic_id' => $clinic, 'finance_id' => $source])->orderBy('id')->get()->getResultArray();
        if (!$history && $payments) {
            return ['reason_code' => 'has_unlinked_payments', 'restricted_reason' => self::restrictionReasonKey('has_unlinked_payments')] + $base;
        }
        $compatible = (new FinanceBookedCurrency($this->db))->compatibleActions($clinic, [$receipt], $unit, [$source => $payments]);
        if (empty($compatible[$source])) {
            return ['reason_code'=>'currency_unverified', 'restricted_reason'=>self::restrictionReasonKey('currency_unverified')] + $base;
        }
        if ($this->ambiguousLegacyRefund($clinic, $receipt, false) !== null) {
            return [
                'reason_code' => 'ambiguous_legacy_refund',
                'restricted_reason' => self::restrictionReasonKey('ambiguous_legacy_refund'),
                'evidence_needed' => 'review_patient_refunds',
                'reviewer_role' => 'clinic_manager',
            ] + $base;
        }

        $hasLinked = !empty(array_filter($funds['linked'] ?? [], static fn(int $v): bool => $v > 0));
        $operations = [];
        if (($funds['free'] ?? 0) > 0) $operations[] = 'apply';
        if ($hasLinked) {
            $operations[] = 'move';
            $operations[] = 'release';
        }
        if (($funds['refundable_with_release'] ?? 0) > 0) $operations[] = 'refund';
        if (($funds['refunded'] ?? 0) === 0) $operations[] = 'void';

        $classifiable = !$history && in_array($classification,
            ['classified_income', 'unclassified_historical', 'classified_advance'], true);
        $base['classification_closed'] = $classifiable
            && (new FinancePeriod($this->db))->isClosed($clinic, $receipt['paid_date']);
        $base['can_classify'] = $classifiable && !$base['classification_closed'];
        if ($classification === 'classified_income') {
            return [
                'classification' => 'classified_income',
                'reason_code' => 'classified_separate_income',
                'restricted_reason' => 'class_classified_income',
                'evidence_needed' => 'none',
                'reviewer_role' => 'finance_editor',
                'usable_now_cents' => 0,
            ] + $base;
        }
        if ($classification === 'unclassified_historical') {
            return [
                'requires_classification' => true,
                'classification' => 'unclassified_historical',
                'reason_code' => $stored ? 'classification_terms_changed' : 'historical_unclassified',
                'restricted_reason' => null,
                'evidence_needed' => 'classify_or_verify_receipt',
                'reviewer_role' => 'finance_editor',
                'usable_now_cents' => null,
                'operations' => $operations,
            ] + $base;
        }

        return [
            'eligible' => true,
            'classification' => $classification,
            'evidence_needed' => 'none',
            'reviewer_role' => null,
            'usable_now_cents' => $funds['free'] ?? null,
            'operations' => $operations,
        ] + $base;
    }

    /** Advisory only. Confirmation independently rechecks all dependencies under lock. */
    public function canOffer(int $clinic, array $receipt, string $date): bool
    {
        if (!self::writesEnabled() || (int)($receipt['clinic_id'] ?? 0) !== $clinic) {
            return false;
        }
        return $this->inspect($clinic, $receipt, $date)['eligible'] === true;
    }

    /**
     * Annotate Apply/Move correction choices with batched, read-only destination eligibility
     * mirroring execute()'s lock-time checks. Keeps valid debt counts/totals intact.
     * Confirmation always rechecks under the write lock.
     */
    public function annotateChoices(int $clinic, int $patient, string $unit, string $today, array $choices, ?array $positions = null): array
    {
        $rows = is_array($choices['rows'] ?? null) ? $choices['rows'] : [];
        if (!$rows) {
            return $choices;
        }
        $markAllRestricted = static function (array $items) use ($choices): array {
            foreach ($items as &$item) {
                $item['eligible'] = false;
                $item['ineligible_reason'] = 'destRestricted';
            }
            unset($item);
            $choices['rows'] = $items;
            return $choices;
        };
        if ($clinic <= 0 || $patient <= 0 || !preg_match('/^[A-Z]{3}$/D', $unit)
            || !ClinicSchedulingSettings::validDate($today)) {
            return $markAllRestricted($rows);
        }

        $ids = [];
        foreach ($rows as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        $idList = array_keys($ids);
        if (!$idList) {
            return $markAllRestricted($rows);
        }

        $finances = [];
        foreach ($this->db->table('finances')
            ->select('id, clinic_id, patient_id, transaction_type, payment_status, currency, transaction_date, total_amount, amount, discount_amount, tax_amount, amount_paid, balance_due, created_at')
            ->where('clinic_id', $clinic)
            ->whereIn('id', $idList)
            ->get()->getResultArray() as $fin) {
            $finances[(int)$fin['id']] = $fin;
        }

        $hasPayout = [];
        if ($this->db->tableExists('provider_payouts')) {
            $columns = (new ProviderEarnings($this->db))->enabled() ? 'finance_id,split_mode,earning_basis' : 'finance_id';
            foreach ($this->db->table('provider_payouts')
                ->select($columns)->distinct()
                ->where('clinic_id', $clinic)
                ->whereIn('finance_id', $idList)
                ->get()->getResultArray() as $payout) {
                if (!ProviderEarnings::supportsAllocation([$payout])) $hasPayout[(int)$payout['finance_id']] = true;
            }
        }

        $hasCorrection = [];
        if ($this->db->tableExists('invoice_corrections')) {
            foreach ($this->db->table('invoice_corrections')
                ->select('finance_id')->distinct()
                ->where('clinic_id', $clinic)
                ->whereIn('finance_id', $idList)
                ->get()->getResultArray() as $corr) {
                $hasCorrection[(int)$corr['finance_id']] = true;
            }
        }
        if ($this->db->tableExists('invoice_credit_applications')) {
            foreach ($this->db->table('invoice_credit_applications')
                ->select('source_finance_id, target_finance_id')
                ->where('clinic_id', $clinic)
                ->groupStart()
                    ->whereIn('source_finance_id', $idList)
                    ->orWhereIn('target_finance_id', $idList)
                ->groupEnd()
                ->get()->getResultArray() as $app) {
                $src = (int)($app['source_finance_id'] ?? 0);
                $tgt = (int)($app['target_finance_id'] ?? 0);
                if (isset($ids[$src])) $hasCorrection[$src] = true;
                if (isset($ids[$tgt])) $hasCorrection[$tgt] = true;
            }
        }

        $reasons = [];
        $candidates = [];
        foreach ($idList as $id) {
            $fin = $finances[$id] ?? null;
            if (!$fin
                || (int)($fin['clinic_id'] ?? 0) !== $clinic
                || (int)($fin['patient_id'] ?? 0) !== $patient
                || ($fin['transaction_type'] ?? '') !== 'invoice'
                || ($fin['payment_status'] ?? '') === 'cancelled') {
                $reasons[$id] = 'destRestricted';
                continue;
            }
            if (!empty($hasPayout[$id])) {
                $reasons[$id] = 'destHasProviderPayout';
                continue;
            }
            if (!empty($hasCorrection[$id])) {
                $reasons[$id] = 'destHasInvoiceCorrection';
                continue;
            }
            if (($fin['currency'] ?? null) !== $unit) {
                $reasons[$id] = 'destCurrencyUnverified';
                continue;
            }
            $txnDate = $fin['transaction_date'] ?? null;
            if (!ClinicSchedulingSettings::validDate($txnDate)) {
                $reasons[$id] = 'destInvalidDate';
                continue;
            }
            if ($txnDate > $today) {
                $reasons[$id] = 'destFutureDate';
                continue;
            }
            $candidates[$id] = $fin;
        }

        if ($candidates) {
            $candidateIds = array_keys($candidates);
            $compatible = (new FinanceBookedCurrency($this->db))->compatibleActions($clinic, array_values($candidates), $unit);
            // A supplied patient snapshot is authoritative. Missing entries stay restricted.
            $positions ??= (new FinanceObligationReadService($this->db))->patientPositions($clinic, $patient, $candidateIds);
            foreach ($candidates as $id => $fin) {
                if (empty($compatible[$id])) {
                    $reasons[$id] = 'destCurrencyUnverified';
                    continue;
                }
                $proj = $positions[$id] ?? null;
                if (!$proj || (int)($proj['id'] ?? 0) !== $id || (int)($proj['patient_id'] ?? 0) !== $patient
                    || ($proj['currency'] ?? null) !== $unit || ($proj['payment_status'] ?? null) !== $fin['payment_status']
                    || (int)($proj['invalid'] ?? 1) !== 0) {
                    $reasons[$id] = 'destRestricted';
                    continue;
                }
                try {
                    $grossCents = Money::nonNegative($proj['gross'] ?? null);
                    $cachedPaidCents = Money::nonNegative($proj['cached_paid'] ?? null);
                    $cachedBalCents = Money::cents($proj['cached_balance'] ?? null);
                    $remainingCents = Money::cents($proj['remaining'] ?? null);
                    $creditCents = Money::cents($proj['patient_credit'] ?? null);
                    $settledCents = Money::cents($proj['ledger_settled'] ?? null);
                    $legacyUnproven = (int)($proj['all_payment_count'] ?? 0) === 0
                        && $cachedPaidCents > 0
                        && $cachedPaidCents >= $grossCents
                        && ($fin['payment_status'] ?? '') === 'paid';
                    if ($legacyUnproven
                        || $creditCents !== 0
                        || $cachedBalCents !== $remainingCents
                        || $cachedPaidCents !== $settledCents
                        || $remainingCents <= 0
                        || Money::cents($fin['balance_due'] ?? null) !== $remainingCents
                        || Money::cents($fin['amount_paid'] ?? null) !== $settledCents) {
                        $reasons[$id] = 'destRestricted';
                    }
                } catch (\DomainException) {
                    $reasons[$id] = 'destRestricted';
                }
            }
        }

        foreach ($rows as &$row) {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0 || isset($reasons[$id])) {
                $row['eligible'] = false;
                $row['ineligible_reason'] = $reasons[$id] ?? 'destRestricted';
            } else {
                $row['eligible'] = true;
                $row['ineligible_reason'] = null;
            }
        }
        unset($row);
        $choices['rows'] = $rows;
        return $choices;
    }

    public static function funds(int $total, array $history): array
    {
        if ($total < 0 || $total > Money::MAX_CENTS) {
            throw new \DomainException();
        }
        $free = $total;
        $linked = [];
        $refunded = 0;
        $void = false;
        foreach ($history as $leg) {
            $amount = Money::cents($leg['amount_base'] ?? null);
            $id = (int)($leg['invoice_id'] ?? 0);
            $op = (string)($leg['operation'] ?? '');
            if ($void || !$amount) throw new \DomainException();
            if ($op === 'void') {
                if ($id || $amount !== $total || $refunded !== 0 || $free !== $total) throw new \DomainException();
                $void = true;
                $free = 0;
            } elseif ($op === 'refund') {
                if ($id || $amount <= 0 || $amount > $free) throw new \DomainException();
                $refunded = Money::sum($refunded, $amount);
                $free = Money::sum($free, -$amount);
            } elseif (in_array($op, ['apply', 'move', 'release'], true)) {
                if ($id <= 0) throw new \DomainException();
                if ($op === 'apply' && $amount <= 0) throw new \DomainException();
                if ($op === 'release' && $amount >= 0) throw new \DomainException();
                $linked[$id] = Money::sum($linked[$id] ?? 0, $amount);
                if ($linked[$id] < 0) throw new \DomainException();
                $free = Money::sum($free, -$amount);
                if ($free < 0 || $free > Money::sum($total, -$refunded)) throw new \DomainException();
            } else {
                throw new \DomainException();
            }
        }
        $allocated = 0;
        foreach ($linked as $cents) {
            $allocated = Money::sum($allocated, $cents);
        }
        $net = $void ? 0 : Money::sum($total, -$refunded);
        if (!$void && Money::sum($allocated, $free) !== $net) {
            throw new \DomainException();
        }
        return [
            'free' => $free,
            'recorded_free' => $free,
            'linked' => $linked,
            'void' => $void,
            'refunded' => $refunded,
            'net' => $net,
            'refundable' => $void ? 0 : $free,
            'refundable_with_release' => $void ? 0 : Money::sum($free, $allocated),
        ];
    }

    private static function requestHash(array $terms, ?string $revision): string
    {
        return hash('sha256', json_encode([...$terms, $revision], JSON_THROW_ON_ERROR));
    }

    /** Read-only recovery for a server-held preview. Null leaves a genuinely unposted review retryable. */
    public function reviewOutcome(int $clinic, int $actor, int $source, string $key, array $review, array $history): ?string
    {
        $preview = $review['preview'];
        $operation = $preview['operation'];
        $hash = $preview['input_hash'] ?? '';
        if (($review['input']['key'] ?? null) !== $key || ($review['input']['operation'] ?? null) !== ($preview['replacement']['kind'] ?? $operation)) {
            return 'identityConflict';
        }
        if ($operation === 'classify') {
            // Explicit classification posts only an audit. The current label is not proof of this request.
            $logs = $this->db->table('activity_logs')->select('user_id, metadata')
                ->where(['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $source, 'action' => 'receipt_classify'])
                ->get()->getResultArray();
            foreach ($logs as $log) {
                $meta = json_decode((string) ($log['metadata'] ?? ''), true);
                if (($meta['request_key'] ?? null) !== $key) continue;
                return (int) $log['user_id'] === $actor && (int) ($meta['source_finance_id'] ?? 0) === $source
                    && ($meta['classification'] ?? null) === $preview['classification']
                    && strlen($hash) === 64 && hash_equals($hash, (string) ($meta['input_hash'] ?? ''))
                    ? 'saved' : 'identityConflict';
            }
            return null;
        }

        // History is ordered by insertion. A cash reversal follows any invoice releases in the same transaction.
        $cash = in_array($operation, ['refund', 'void'], true);
        $expected = count($preview['changes']) + (int) $cash;
        $leg = 0;
        foreach ($history as $row) {
            if (($row['request_key'] ?? null) !== $key) continue;
            ++$leg;
            if ((int) $row['clinic_id'] !== $clinic || (int) $row['receipt_id'] !== $source || (int) $row['actor_id'] !== $actor
                || (int) $row['leg'] !== $leg || $row['operation'] !== ($cash && $leg < $expected ? 'release' : $operation)
                || strlen($hash) !== 64 || !hash_equals($hash, (string) ($row['input_hash'] ?? ''))) {
                return 'identityConflict';
            }
        }
        if (!$leg) return null;
        return $leg === $expected ? 'saved' : 'identityConflict';
    }

    /** Explicit authorized classification of a clean historical unlinked receipt. */
    public function classify(int $clinic, int $actor, int $source, string $classification, string $reason, string $key, ?string $revision = null): array
    {
        $reason = trim($reason);
        if ($clinic < 1 || $actor < 1 || $source < 1
            || !in_array($classification, ['patient_advance', 'separate_income'], true)
            || !preg_match('/[^\s\p{C}]/u', $reason) || mb_strlen($reason) > 240
            || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new FinanceSettlementConflict('RECEIPT_REASON_REQUIRED', 400);
        }
        if (!self::writesEnabled() && $revision === null) {
            throw new FinanceSettlementConflict('RECEIPT_LINKS_DISABLED', 403);
        }
        $this->requireWriteSchema();
        if ($this->db->transDepth || !$this->db->transBegin()) {
            throw new \DomainException();
        }
        try {
            $this->db->query('SELECT id FROM clinics WHERE id=? FOR UPDATE', [$clinic]);
            SchedulingAuthorityLocks::acquire($this->db, $clinic, [$actor], platform: session('is_impersonating') === true);
            $this->assertAuthorized($clinic, $actor);
            $snapshot = (new FinanceSettlementRequestService($this->db))->receiptSnapshot($clinic, [$source]);
            $terms = [$actor, $source, 'classify', $classification, $reason];
            $hash = self::requestHash($terms, $revision);
            $priorSql = $this->db->table('activity_logs')->select('id, metadata')
                ->where(['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $source, 'action' => 'receipt_classify'])
                ->orderBy('id', 'DESC')->getCompiledSelect();
            $existingRows = $this->db->query($priorSql . ' FOR UPDATE')->getResultArray();
            foreach ($existingRows as $existingRow) {
                $meta = json_decode((string)($existingRow['metadata'] ?? ''), true);
                if (is_array($meta) && ($meta['request_key'] ?? null) === $key) {
                    if ($revision === null || !hash_equals((string)($meta['input_hash'] ?? ''), $hash)) {
                        throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
                    }
                    $this->db->transRollback();
                    return ['replayed' => true, 'id' => (int)$existingRow['id'], 'classification' => $meta['classification']];
                }
            }
            if (!self::writesEnabled()) {
                throw new FinanceSettlementConflict('RECEIPT_LINKS_DISABLED', 403);
            }
            $today = ClinicWorkflowFormatter::forClinic($this->db, $clinic)->currentDate();
            $entry = $snapshot['state'][0];
            $receipt = $entry['parent'];
            FinancePeriod::requireOpen($this->db, $clinic, $receipt['paid_date'] ?? null);
            if (self::receiptBaseIneligibility($receipt, $today) !== null || $entry['payouts']) {
                throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
            }
            $patient = (int)$receipt['patient_id'];
            // Legacy refund edits lock the finance row before its patient.
            if ($this->ambiguousLegacyRefund($clinic, $receipt, true) !== null) {
                throw new FinanceSettlementConflict('RECEIPT_AMBIGUOUS_REFUND', 409);
            }
            $patientSql = $this->db->table('patients')->where(['clinic_id' => $clinic, 'id' => $patient])->getCompiledSelect();
            $person = $this->db->query($patientSql . ' FOR UPDATE')->getRowArray();
            if (!$person || !empty($person['deleted_at'])) {
                throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
            }
            $history = self::lockedHistory($snapshot, $source);
            if ($history !== []) {
                throw new FinanceSettlementConflict('RECEIPT_CLASSIFICATION_LOCKED', 409);
            }
            if (!self::verifyReceiptPayments($clinic, $source, (string)$receipt['currency'], $entry['payments'], $history)) {
                throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
            }
            (new FinanceBookedCurrency($this->db))->requireCompatible($clinic, $source, (string)$receipt['currency']);
            $priorAuditId = $existingRows ? (int)$existingRows[0]['id'] : 0;
            $priorClassification = null;
            if ($existingRows) {
                $latest = json_decode((string)($existingRows[0]['metadata'] ?? ''), true);
                if (is_array($latest) && in_array($latest['classification'] ?? '', ['patient_advance', 'separate_income'], true)) {
                    $priorClassification = $latest['classification'];
                }
            }
            $current = hash('sha256', json_encode([
                $snapshot['revision'], $today, $actor, $clinic, $key, $source,
                'classify', $classification, $reason, $priorAuditId, $priorClassification,
            ], JSON_THROW_ON_ERROR));
            if ($revision !== null && !hash_equals($current, $revision)) {
                throw new FinanceSettlementConflict('SETTLEMENT_STALE', 409);
            }
            $recordedAt = date(DATE_ATOM);
            if ($revision === null) {
                $this->db->transRollback();
                return [
                    'current' => $current,
                    'input_hash' => self::requestHash($terms, $current),
                    'identity' => [$person['patient_id'], $person['first_name'], $person['last_name']],
                    'operation' => 'classify',
                    'classification' => $classification,
                    'previous_classification' => $priorClassification,
                    'reason' => $reason,
                    'amount' => Money::decimal(Money::nonNegative($receipt['total_amount'])),
                    'unit' => (string)$receipt['currency'],
                    'number' => $receipt['transaction_id'],
                    'receipt_date' => $receipt['paid_date'],
                    'original_receipt_date' => $receipt['paid_date'],
                    'original_transaction_date' => $receipt['transaction_date'],
                    'business_date' => $today,
                    'effective_date' => $today,
                    'recorded_at' => $recordedAt,
                    'changes' => [],
                    'available' => $classification === 'patient_advance' ? Money::decimal(Money::nonNegative($receipt['total_amount'])) : '0.00',
                    'released_links' => [],
                ];
            }
            $this->writeClassification($receipt, $actor, $receipt['currency'], $today, $recordedAt, [
                'request_key' => $key, 'input_hash' => $hash, 'classification' => $classification,
                'previous_classification' => $priorClassification, 'previous_classification_log_id' => $priorAuditId ?: null,
                'reason' => $reason,
            ]);
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException();
            }
            return ['id' => (int)$this->db->insertID(), 'replayed' => false, 'classification' => $classification];
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /** A preview and its confirmation both start with a fresh ordered lock set. */
    public function execute(int $clinic, int $actor, int $source, array $input, ?string $revision = null, bool $directConfirm = false, string $channel = 'web'): array
    {
        return $this->run($clinic, $actor, $source, $input, $revision, $directConfirm, $channel);
    }

    /** Creation owns the transaction and replay claim, including this exact distribution. */
    public function distributeCreated(int $clinic, int $actor, int $source, array $distribution): void
    {
        $rows = $distribution['rows'] ?? null;
        $credit = $distribution['credit'] ?? null;
        if ($this->db->transDepth !== 1 || \App\Libraries\ApiRuntimeContext::getUserId() !== null
            || !is_array($rows) || !$rows || count($rows) > FinanceStatementReadService::PAGE_SIZE
            || !is_string($credit) || !preg_match('/^[0-9]{1,10}\.[0-9]{2}$/D', $credit)) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
        }
        $legs = $due = [];
        foreach ($rows as $id => $row) {
            $id = self::id($id);
            if (!is_string($row['amount'] ?? null) || !is_string($row['due'] ?? null)) {
                throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT');
            }
            $legs[$id] = self::amount($row['amount']);
            $due[$id] = self::amount($row['due']);
        }
        ksort($legs, SORT_NUMERIC);
        $this->run($clinic, $actor, $source, [
            'operation'=>'apply', 'reason'=>lang('ReceiptHandoff.distribute'), 'key'=>bin2hex(random_bytes(16)),
        ], null, true, 'web', compact('legs', 'due', 'credit'));
    }

    private function run(int $clinic, int $actor, int $source, array $input, ?string $revision,
        bool $directConfirm, string $channel, ?array $creation = null): array
    {
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $note = $input['note'] ?? '';
        $key = $input['key'] ?? '';
        $operation = $input['operation'] ?? '';
        if ($clinic < 1 || $actor < 1 || $source < 1 || !is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
        }
        $replacement = null;
        if (in_array($operation, ['replace', 'transfer'], true)) {
            if ($channel !== 'web' || $directConfirm || \App\Libraries\ApiRuntimeContext::getUserId() !== null) {
                throw new FinanceSettlementConflict('RECEIPT_UNSUPPORTED_OPERATION', 400);
            }
            $replacement = ReceiptReplacement::terms($input);
            $operation = 'void';
        }
        if (!in_array($operation, self::OPERATIONS, true)) {
            throw new FinanceSettlementConflict('RECEIPT_UNSUPPORTED_OPERATION', 400);
        }
        if (!preg_match('/[^\s\p{C}]/u', $reason) || mb_strlen($reason) > 240) {
            throw new FinanceSettlementConflict('RECEIPT_REASON_REQUIRED', 400);
        }
        if (!is_string($note) || ($note !== '' && (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $note) || mb_strlen(trim($note)) > 160))) {
            throw new FinanceSettlementConflict('RECEIPT_REASON_REQUIRED', 400);
        }
        $note = trim($note);
        if (!in_array($channel, ['web', 'api'], true)) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
        }
        if (!self::writesEnabled() && $revision === null && !$directConfirm) {
            throw new FinanceSettlementConflict('RECEIPT_LINKS_DISABLED', 403);
        }
        $this->requireWriteSchema();

        $requestedClass = $input['classification'] ?? '';
        if ($requestedClass === null) $requestedClass = '';
        if (!is_string($requestedClass) || ($requestedClass !== '' && $requestedClass !== 'patient_advance')) {
            throw new FinanceSettlementConflict('RECEIPT_CLASSIFICATION_REQUIRED', 400);
        }
        $requestedDate = '';
        foreach (['business_date', 'payment_date', 'paid_date', 'transaction_date'] as $field) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') continue;
            if (!ClinicSchedulingSettings::validDate($value) || ($requestedDate !== '' && $value !== $requestedDate)) {
                throw new FinanceSettlementConflict('RECEIPT_DATE_BACKDATE_FORBIDDEN', 409);
            }
            $requestedDate = $value;
        }

        [$legs, $refundFrom, $refundAmount, $refundMethod, $refundAccount] = $creation === null
            ? self::parseInputs($operation, $source, $input) : [$creation['legs'], null, 0, null, null];
        $explicitInvoiceIds = array_keys($legs);
        if ($refundFrom !== null) $explicitInvoiceIds[] = $refundFrom;
        if (in_array($source, $explicitInvoiceIds, true)) {
            throw new FinanceSettlementConflict('RECEIPT_SAME_INVOICE', 400);
        }

        if ($creation === null && ($this->db->transDepth || !$this->db->transBegin())) {
            throw new \DomainException();
        }
        try {
            // Membership and role writers take the clinic mutex first. Exact query preserved for race observers.
            $this->db->query('SELECT id FROM clinics WHERE id=? FOR UPDATE', [$clinic]);
            SchedulingAuthorityLocks::acquire($this->db, $clinic, [$actor], platform: session('is_impersonating') === true);
            $this->assertAuthorized($clinic, $actor, $creation !== null || $replacement !== null || ($channel === 'api' && $operation === 'refund'));

            $terms = [
                $actor, $source, $operation, $reason, $note, $legs,
                $refundFrom, $refundAmount, $refundMethod, $refundAccount,
                $requestedDate, $requestedClass,
            ];
            if ($replacement) $terms[] = $replacement;
            $hash = self::requestHash($terms, $revision);

            $snapshotIds = [$source, ...$explicitInvoiceIds];
            if ($operation === 'void') {
                // Discover currently linked invoices under the clinic mutex before locking sorted parents.
                $amount = $this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $source])
                    ->get()->getRow('total_amount');
                if ($amount === null) {
                    throw new FinanceSettlementConflict('SETTLEMENT_NOT_FOUND', 404);
                }
                $discovery = self::funds(Money::nonNegative($amount), self::history($this->db, $clinic, $source));
                foreach ($discovery['linked'] as $invId => $linked) {
                    if ($linked > 0) $snapshotIds[] = $invId;
                    if (count($snapshotIds) > self::MAX_LEG_COUNT + 1) {
                        throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
                    }
                }
            }
            $snapshot = (new FinanceSettlementRequestService($this->db))->receiptSnapshot($clinic, $snapshotIds);

            if ($operation === 'refund') {
                self::verifyRefundEvidence($input, $snapshot['parents'][$source], $refundAmount);
            }

            $previous = $this->db->table(self::TABLE)->where(['clinic_id' => $clinic, 'request_key' => $key])->getCompiledSelect();
            $priorRows = $this->db->query($previous . ' ORDER BY leg FOR UPDATE')->getResultArray();
            if ($priorRows) {
                $matched = ($revision !== null || $directConfirm) && hash_equals((string)$priorRows[0]['input_hash'], $hash);
                if ($creation !== null || !$matched) {
                    throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
                }
                $resultRow = $priorRows[0];
                foreach ($priorRows as $row) {
                    if ($row['operation'] === $operation) {
                        $resultRow = $row;
                    }
                }
                $replacementId = $replacement ? ReceiptReplacement::replayId($this->db, $clinic, $source, (int) $resultRow['id']) : null;
                $this->db->transRollback();
                return [
                    'replayed' => true,
                    'replacement_id' => $replacementId,
                    'id' => (int)$resultRow['id'],
                    'payment_id' => $resultRow['void_payment_id'] !== null ? (int)$resultRow['void_payment_id'] : null,
                    'business_date' => (string)$resultRow['business_date'],
                    'operation' => (string)$resultRow['operation'],
                ];
            }

            if (!self::writesEnabled()) {
                throw new FinanceSettlementConflict('RECEIPT_LINKS_DISABLED', 403);
            }

            // Preserve completed retries from clients that omitted patient_id. For new API
            // refunds verifyRefundEvidence checks the supplied patient against the locked
            // parent above, or the operation-specific revision must match below.
            if ($channel === 'api' && $operation === 'refund' && $directConfirm && $revision === null && !isset($input['patient_id'])) {
                throw new FinanceSettlementConflict('REFUND_PROOF_INCOMPLETE', 400);
            }

            $date = ClinicWorkflowFormatter::forClinic($this->db, $clinic)->currentDate();
            if ($requestedDate !== '' && $requestedDate !== $date) {
                throw new FinanceSettlementConflict('RECEIPT_DATE_BACKDATE_FORBIDDEN', 409);
            }
            $receipt = $snapshot['parents'][$source];
            $patient = (int)$receipt['patient_id'];
            $unit = (string)$receipt['currency'];
            if (self::receiptBaseIneligibility($receipt, $date) !== null) {
                throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
            }
            $total = Money::nonNegative($receipt['total_amount']);

            // Legacy refund edits lock the finance row before its patient.
            if ($this->ambiguousLegacyRefund($clinic, $receipt, true) !== null) {
                throw new FinanceSettlementConflict('RECEIPT_AMBIGUOUS_REFUND', 409);
            }
            if ($operation === 'void' && !$replacement && !ReceiptReplacement::permitted($receipt, $actor, $date,
                ReceiptReplacement::mayCorrectOthers(new PermissionService($this->db), $actor))) {
                throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
            }
            $destination = $replacement['patient_id'] ?? $patient;
            $people = ReceiptReplacement::lockPatients($this->db, $clinic, $patient, $destination);
            $person = $people[$patient] ?? null;
            $new = $replacement ? ReceiptReplacement::review($this->db, $receipt, $replacement,
                $people[$destination] ?? [], $actor, $date) : null;
            if (!$person || !empty($person['deleted_at'])) {
                throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
            }

            [$state, $history, $storedClass, $classValid] = $this->lockedReceipt($clinic, $source, $unit, $snapshot, $total);
            $voidOnly = $operation === 'void' && !$new;
            $needsClassify = false;
            $classConflict = null;
            if ($history === []) {
                if ($storedClass !== null && !$classValid) {
                    if (!$voidOnly && $requestedClass !== 'patient_advance') {
                        $classConflict = 'RECEIPT_CLASSIFICATION_REQUIRED';
                    } else {
                        $needsClassify = !$voidOnly;
                    }
                } elseif ($classValid && $storedClass['classification'] === 'separate_income') {
                    throw new FinanceSettlementConflict('RECEIPT_CLASSIFIED_SEPARATE_INCOME', 409);
                } elseif (!$voidOnly && !self::isSameDayReceipt($receipt, $date) && (!$classValid || $storedClass['classification'] !== 'patient_advance')) {
                    if ($requestedClass !== 'patient_advance') {
                        $classConflict = 'RECEIPT_CLASSIFICATION_REQUIRED';
                    } else {
                        $needsClassify = true;
                    }
                }
            }
            // Fresh requests fail fast on missing/invalid classification; stale confirmations check revision first.
            if ($classConflict !== null && $revision === null) {
                throw new FinanceSettlementConflict($classConflict, 409);
            }
            $effectiveClassification = $history !== [] ? 'linked_funds'
                : ($classValid ? $storedClass['classification'] : ($voidOnly ? 'mistaken_entry' : ($needsClassify ? 'patient_advance' : 'same_day_direct')));

            if ($creation !== null && ($history || !$classValid || (int)$receipt['created_by'] !== $actor
                || $total !== array_sum($legs) + Money::nonNegative($creation['credit']))) {
                throw new FinanceSettlementConflict('SETTLEMENT_STALE');
            }
            $releaseLegs = [];
            if ($operation === 'apply') {
                if (array_sum($legs) > $state['free']) {
                    throw new FinanceSettlementConflict('RECEIPT_FUNDS_INSUFFICIENT', 409);
                }
            } elseif ($operation === 'move') {
                $fromId = array_key_first(array_filter($legs, static fn(int $v): bool => $v < 0));
                if (($state['linked'][$fromId] ?? 0) < -$legs[$fromId]) {
                    throw new FinanceSettlementConflict('RECEIPT_LINKED_INSUFFICIENT', 409);
                }
            } elseif ($operation === 'release') {
                $fromId = array_key_first($legs);
                if (($state['linked'][$fromId] ?? 0) < -$legs[$fromId]) {
                    throw new FinanceSettlementConflict('RECEIPT_LINKED_INSUFFICIENT', 409);
                }
            } elseif ($operation === 'refund') {
                if ($refundFrom !== null) {
                    if (($state['linked'][$refundFrom] ?? 0) < $refundAmount) {
                        throw new FinanceSettlementConflict('RECEIPT_LINKED_INSUFFICIENT', 409);
                    }
                    $releaseLegs[$refundFrom] = -$refundAmount;
                } elseif ($refundAmount > $state['free']) {
                    throw new FinanceSettlementConflict('RECEIPT_REFUND_EXCEEDED', 409);
                }
            } elseif ($operation === 'void') {
                if ($state['refunded'] > 0) {
                    throw new FinanceSettlementConflict('RECEIPT_PARTIALLY_REFUNDED', 409);
                }
                $activeLinked = array_filter($state['linked'], static fn(int $v): bool => $v > 0);
                ksort($activeLinked, SORT_NUMERIC);
                if (count($activeLinked) > self::MAX_LEG_COUNT) {
                    throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
                }
                foreach ($activeLinked as $invId => $cents) {
                    if (!isset($snapshot['parents'][$invId])) {
                        throw new FinanceSettlementConflict('SETTLEMENT_STALE', 409);
                    }
                    $releaseLegs[$invId] = -$cents;
                }
            }

            $invoiceDeltas = $legs;
            foreach ($releaseLegs as $invId => $delta) {
                $invoiceDeltas[$invId] = Money::sum($invoiceDeltas[$invId] ?? 0, $delta);
            }

            $identity = [$person['patient_id'], $person['first_name'], $person['last_name']];
            $priorClassEvidence = [$storedClass['id'] ?? 0, $storedClass['classification'] ?? null, $classValid];
            $current = hash('sha256', json_encode([
                $snapshot['revision'], $identity, $date, $actor, $clinic, $key, $source, $operation,
                $legs, $releaseLegs, $reason, $note, $refundFrom, $refundAmount, $refundMethod, $refundAccount,
                $effectiveClassification, $priorClassEvidence, ...($new ? [$new] : []),
            ], JSON_THROW_ON_ERROR));
            if ($revision !== null && !hash_equals($current, $revision)) {
                throw new FinanceSettlementConflict('SETTLEMENT_STALE', 409);
            }
            if ($classConflict !== null) {
                throw new FinanceSettlementConflict($classConflict, 409);
            }

            // The revision binds both the replacement terms and every active allocation (releaseLegs).
            if ($new) {
                $new += ReceiptReplacement::allocation($new, $activeLinked);
            }
            $changes = [];
            foreach ($snapshot['state'] as $entry) {
                $row = $entry['parent'];
                $id = (int)$row['id'];
                $this->validateAllocationParent($clinic, $patient, $unit, $date, $entry, $id === $source, $operation);
                if ($id === $source) {
                    continue;
                }
                $changes[$id] = $this->invoiceChange($clinic, $row, $invoiceDeltas[$id] ?? 0, $operation, $creation, $new);
            }

            $availableCents = match ($operation) {
                'apply' => Money::sum($state['free'], -array_sum($legs)),
                'move' => $state['free'],
                'release' => Money::sum($state['free'], -$legs[array_key_first($legs)]),
                'refund' => $refundFrom !== null ? $state['free'] : Money::sum($state['free'], -$refundAmount),
                'void' => 0,
            };
            $opAmountCents = match ($operation) {
                'apply' => array_sum($legs),
                'move', 'release' => array_sum(array_map('abs', array_filter($legs, static fn(int $v): bool => $v < 0))),
                'refund' => $refundAmount,
                'void' => $total,
            };
            $refundedAfterCents = $operation === 'refund' ? Money::sum($state['refunded'], $refundAmount) : $state['refunded'];
            $recordedAt = date(DATE_ATOM);
            $effectiveMethod = $operation === 'refund' ? $refundMethod : ($operation === 'void' ? (string)$receipt['payment_method'] : null);
            $effectiveAccount = $operation === 'refund' ? $refundAccount : ($operation === 'void' ? (string)$receipt['liquidity_account'] : null);
            $releasedSummary = [];
            foreach ($releaseLegs as $invId => $negCents) {
                $releasedSummary[] = [
                    'invoice_id' => $invId,
                    'invoice_number' => $snapshot['parents'][$invId]['transaction_id'] ?? null,
                    'amount' => Money::decimal(-$negCents),
                ];
            }

            // Reverse the mistaken collection on its original day. Audit time stays independent.
            $effectiveDate = $new ? $receipt['paid_date'] : $date;
            FinancePeriod::requireOpen($this->db, $clinic, $effectiveDate, $new['date'] ?? $date,
                $operation === 'void' ? ($receipt['paid_date'] ?? null) : $date,
                $operation === 'void' ? ($receipt['transaction_date'] ?? null) : $date);
            $preview = [
                'replacement' => $new,
                'identity' => $identity,
                'current' => $current,
                'changes' => $changes,
                'available' => Money::decimal($availableCents),
                'unit' => $unit,
                'operation' => $operation,
                'reason' => $reason,
                'note' => $note,
                'amount' => Money::decimal($opAmountCents),
                'number' => $receipt['transaction_id'],
                'business_date' => $effectiveDate,
                'effective_date' => $effectiveDate,
                'receipt_date' => $receipt['paid_date'],
                'original_receipt_date' => $receipt['paid_date'],
                'original_transaction_date' => $receipt['transaction_date'],
                'recorded_at' => $recordedAt,
                'payment_method' => $effectiveMethod,
                'liquidity_account' => $effectiveAccount,
                'classification' => $effectiveClassification,
                'refunded_after' => Money::decimal($refundedAfterCents),
                'refundable_after' => Money::decimal($operation === 'void' ? 0 : $availableCents),
                'released_links' => $releasedSummary,
            ];
            if ($revision === null && !$directConfirm) {
                $this->db->transRollback();
                $preview['input_hash'] = self::requestHash($terms, $current);
                return $preview;
            }

            $now = date('Y-m-d H:i:s');
            $ip = TreasuryWriteGuard::requestIp();

            if ($needsClassify) {
                $this->writeClassification($receipt, $actor, $unit, $date, $recordedAt, [
                    'request_key' => $key, 'input_hash' => $hash, 'reason' => $reason,
                    'audit_context' => ['channel' => $channel, 'at' => $recordedAt],
                ]);
            }

            $paymentId = null;
            if ($operation === 'void' || $operation === 'refund') {
                $payNote = $note !== '' ? ($reason . "\n" . $note) : $reason;
                $payment = [
                    'clinic_id' => $clinic,
                    'finance_id' => $source,
                    'amount' => Money::decimal($opAmountCents),
                    'type' => $operation,
                    'payment_method' => $effectiveMethod,
                    'liquidity_account' => $effectiveAccount,
                    'payment_date' => $effectiveDate,
                    'notes' => $payNote,
                    'created_by' => $actor,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (\App\Models\FinancePaymentModel::supportsExchangeFields($this->db)) {
                    $payment['currency'] = $unit;
                    $payment['amount_original'] = Money::decimal($opAmountCents);
                    $payment['exchange_rate'] = $receipt['exchange_rate'];
                }
                if (!$this->db->table('finance_payments')->insert($payment)) {
                    throw new \RuntimeException();
                }
                $paymentId = (int)$this->db->insertID();
            }

            $rowsToInsert = [];
            if ($operation === 'apply') {
                ksort($legs, SORT_NUMERIC);
                foreach ($legs as $invId => $cents) {
                    $rowsToInsert[] = [$invId, $cents, 'apply', null];
                }
            } elseif ($operation === 'move') {
                $fromId = array_key_first(array_filter($legs, static fn(int $v): bool => $v < 0));
                $toId = array_key_first(array_filter($legs, static fn(int $v): bool => $v > 0));
                $rowsToInsert[] = [$fromId, $legs[$fromId], 'move', null];
                $rowsToInsert[] = [$toId, $legs[$toId], 'move', null];
            } elseif ($operation === 'release') {
                $fromId = array_key_first($legs);
                $rowsToInsert[] = [$fromId, $legs[$fromId], 'release', null];
            } elseif ($operation === 'refund') {
                foreach ($releaseLegs as $invId => $negCents) {
                    $rowsToInsert[] = [$invId, $negCents, 'release', null];
                }
                $rowsToInsert[] = [null, $refundAmount, 'refund', $paymentId];
            } elseif ($operation === 'void') {
                foreach ($releaseLegs as $invId => $negCents) {
                    $rowsToInsert[] = [$invId, $negCents, 'release', null];
                }
                $rowsToInsert[] = [null, $total, 'void', $paymentId];
            }

            $insertLegs = function (int $receiptId, string $requestKey, array $rows) use (
                $clinic, $actor, $hash, $unit, $reason, $date, $effectiveDate, $now, $operation
            ): array {
                return $this->insertLegs($clinic, $actor, $hash, $unit, $reason, $date, $effectiveDate, $now, $operation,
                    $receiptId, $requestKey, $rows);
            };
            [$result, $linkIds] = $insertLegs($source, $key, $rowsToInsert);

            // Use 'void' and 'refund' for finance_payments rows so FinanceBookedCurrency proves booked_currency.
            $event = in_array($operation, ['void', 'refund'], true) ? $operation : 'receipt_' . $operation;
            $meta = [
                'audit_context' => ['channel' => $channel, 'at' => $recordedAt],
                'receipt_id' => $paymentId,
                'booked_currency' => $unit,
                'source_finance_id' => $source,
                'link_id' => $result,
                'link_ids' => $linkIds,
                'reason' => $reason,
                'note' => $note !== '' ? $note : null,
                'balances' => $changes,
                'amount' => Money::decimal($opAmountCents),
                'amount_base' => Money::decimal($opAmountCents),
                'original_receipt_date' => $receipt['paid_date'],
                'original_transaction_date' => $receipt['transaction_date'],
                'business_date' => $effectiveDate,
                'recorded_at' => $recordedAt,
                'available_before' => Money::decimal($state['free']),
                'available_after' => Money::decimal($availableCents),
                'refunded_after' => Money::decimal($refundedAfterCents),
                'classification' => $effectiveClassification,
                'payment_method' => $effectiveMethod,
                'liquidity_account' => $effectiveAccount,
                'released_links' => $releasedSummary,
            ];
            $audit = [
                'clinic_id'=>$clinic, 'user_id'=>$actor, 'entity_type'=>'finance',
                'ip_address'=>$ip, 'created_at'=>$now, 'updated_at'=>$now,
            ];
            if ($new) {
                $meta['replacement'] = array_diff_key($new, ['identity'=>true]);
                $meta['replacement_id'] = ReceiptReplacement::post($this->db, $receipt, $new, $actor, $date);
                $meta['replacement_link_ids'] = [];
                if ($new['retained_cents']) {
                    // The original request already owns up to 255 legs. Its void audit anchors replay.
                    $apply = [];
                    foreach ($new['retained_cents'] as $invoice => $cents) {
                        $apply[] = [$invoice, $cents, 'apply', null];
                    }
                    [, $meta['replacement_link_ids']] = $insertLegs($meta['replacement_id'], bin2hex(random_bytes(16)), $apply);
                }
                $created = [
                    'audit_context'=>$meta['audit_context'], 'source_finance_id'=>$source,
                    'replacement_id'=>$meta['replacement_id'], 'link_ids'=>$meta['replacement_link_ids'],
                    'collection_operator'=>ReceiptReplacement::collectors($this->db,$clinic,[$source],true)[$source][0] ?? (int)$receipt['created_by'],
                    'amount'=>$new['amount'], 'amount_base'=>$new['amount'], 'booked_currency'=>$unit,
                    'payment_method'=>$new['method'], 'liquidity_account'=>$new['account'],
                    'business_date'=>$new['date'], 'recorded_at'=>$recordedAt,
                    'available_after'=>$new['available'], 'retained_cents'=>$new['retained_cents'],
                    'reason'=>$reason, 'note'=>$meta['note'],
                ];
                if (!$this->db->table('activity_logs')->insert($audit + [
                    'action'=>'create', 'entity_id'=>$meta['replacement_id'], 'description'=>'receipt_replacement',
                    'metadata'=>json_encode($created, JSON_THROW_ON_ERROR),
                ])) {
                    throw new \RuntimeException('Replacement audit failed.');
                }
            }

            $this->updateInvoices($clinic, $changes, $snapshot, $date, $now);

            if (!$this->db->table('activity_logs')->insert($audit + [
                'action'=>$event, 'entity_id'=>$source, 'description'=>$event,
                'metadata'=>json_encode($meta, JSON_THROW_ON_ERROR),
            ]) || !$this->db->transStatus() || ($creation === null && !$this->db->transCommit())) {
                throw new \RuntimeException();
            }
            return [
                'id' => $result,
                'replayed' => false,
                'replacement_id' => $meta['replacement_id'] ?? null,
                'payment_id' => $paymentId,
                'business_date' => $effectiveDate,
                'operation' => $operation,
            ];
        } catch (\Throwable $e) {
            if ($creation === null) $this->db->transRollback();
            throw $e;
        }
    }

    /** A web review covers one invoice and every selected receipt. No cash payment is created. */
    public function applyCredit(int $clinic, int $actor, int $patient, array $input, ?string $revision = null): array
    {
        return $this->runCredit($clinic, $actor, $patient, $input, $revision);
    }

    public static function sourceRevision(array $row, string $date, int $free, int $lastLink): string
    {
        return self::requestHash([$row['transaction_id'], FinanceSettlementRequestService::parentVersion($row), $date, $free, $lastLink], null);
    }

    /** Only checkout owns commit/rollback. A completed claim may verify links but never recreate them. */
    public function checkoutCredit(array $request, int $invoice, array $credit, bool $replay): array
    {
        if ($this->db->transDepth !== 1 || !$this->db->transStatus() || !config('FinanceCheckout')->enabled
            || !self::writesEnabled() || ($credit['confirm'] ?? null) !== '1' || !is_array($credit['rows'] ?? null)
            || count($credit['rows']) > self::MAX_LEG_COUNT) {
            throw new FinanceSettlementConflict('CREDIT_REVIEW_REQUIRED');
        }
        $splits = [];
        foreach ($credit['rows'] as $id=>$row) {
            if (!is_string($row['amount'] ?? null)) throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT');
            $amount = $row['amount'];
            if ($amount !== '') $splits[] = ['receipt'=>$id, 'amount'=>str_starts_with($amount, '.') ? '0'.$amount : $amount];
        }
        $input = ['key'=>substr(hash('sha256', 'checkout:'.$request['request_key']), 0, 32),
            'unit'=>$credit['unit'] ?? null, 'invoice'=>$invoice, 'reason'=>'Invoice checkout', 'splits'=>$splits];
        return $this->runCredit((int)$request['clinic_id'], (int)$request['created_by'], (int)$request['patient_id'],
            $input, $request['request_hash'], $credit, $replay);
    }

    private function runCredit(int $clinic, int $actor, int $patient, array $input, ?string $revision,
        ?array $checkout = null, bool $replay = false): array
    {
        $key = $input['key'] ?? null;
        $unit = $input['unit'] ?? null;
        $invoice = self::id($input['invoice'] ?? null);
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $note = $input['note'] ?? '';
        if ($clinic < 1 || $actor < 1 || $patient < 1 || $this->channel() !== 'web'
            || !is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)
            || !in_array($unit, FinanceBookedCurrency::UNITS, true)) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
        }
        if (!preg_match('/[^\s\p{C}]/u', $reason) || mb_strlen($reason) > 240
            || !is_string($note) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $note) !== 0 || mb_strlen($note) > 160) {
            throw new FinanceSettlementConflict('RECEIPT_REASON_REQUIRED', 400);
        }
        $note = trim($note);
        $splits = $input['splits'] ?? [];
        if (!$splits || !is_array($splits) || count($splits) > self::MAX_LEG_COUNT) {
            throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT', 400);
        }
        $legs = [];
        foreach ($splits as $split) {
            $source = self::id($split['receipt'] ?? null);
            if ($source === $invoice || isset($legs[$source]) || !is_string($split['amount'] ?? null)) {
                throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT', 400);
            }
            $legs[$source] = self::amount($split['amount']);
        }
        ksort($legs, SORT_NUMERIC);
        $total = Money::sum(...array_values($legs));
        $terms = ['account_apply', $clinic, $actor, $patient, $invoice, $unit, $legs, $reason, $note];
        $hash = self::requestHash($terms, $revision);
        $this->requireWriteSchema();
        if ($checkout === null && ($this->db->transDepth || !$this->db->transStatus() || !$this->db->transBegin())) throw new \DomainException();
        try {
            try {
                (new TreasuryWriteGuard($this->db))->lockClinicAndAuthorize($clinic, $actor, 'edit', definitions: true);
            } catch (FinanceSettlementConflict) {
                throw new FinanceSettlementConflict('RECEIPT_UNAUTHORIZED', 403);
            }
            $access = new PermissionService($this->db);
            if (!$access->hasPermission($actor, 'patients', 'view')
                || ($checkout !== null && !$access->hasPermission($actor, 'finance', 'create'))) {
                throw new FinanceSettlementConflict('RECEIPT_UNAUTHORIZED', 403);
            }
            $snapshot = (new FinanceSettlementRequestService($this->db))->receiptSnapshot($clinic, [$invoice, ...array_keys($legs)]);
            $sql = $this->db->table(self::TABLE)->where(['clinic_id'=>$clinic, 'request_key'=>$key])->orderBy('leg')->getCompiledSelect();
            $prior = $this->db->query($sql.' FOR UPDATE')->getResultArray();
            if ($checkout !== null && (bool)$prior !== $replay) throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT');
            if ($prior) {
                if ($revision === null || count($prior) !== count($legs)) throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT');
                $index = 0;
                foreach ($legs as $source=>$amount) {
                    $row = $prior[$index++];
                    if ((int)$row['leg'] !== $index || (int)$row['actor_id'] !== $actor || !hash_equals($hash, $row['input_hash'])
                        || (int)$row['receipt_id'] !== $source || (int)$row['invoice_id'] !== $invoice
                        || $row['operation'] !== 'apply' || $row['currency'] !== $unit || $row['void_payment_id'] !== null
                        || Money::cents($row['amount_base']) !== $amount) {
                        throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT');
                    }
                }
                if ($checkout === null) $this->db->transRollback();
                return ['replayed'=>true];
            }
            $rollbackReason = 'CREDIT_REVIEW_REQUIRED';
            if (!self::writesEnabled()) throw new FinanceSettlementConflict('RECEIPT_LINKS_DISABLED', 403);
            (new FinanceBookedCurrency($this->db))->current($clinic, $unit);
            $date = ClinicWorkflowFormatter::forClinic($this->db, $clinic)->currentDate();
            foreach ($legs as $source=>$amount) {
                $row = $snapshot['parents'][$source];
                if ((int)$row['patient_id'] !== $patient || self::receiptBaseIneligibility($row, $date) !== null) {
                    throw new FinanceSettlementConflict('RECEIPT_RESTRICTED');
                }
                if ($this->ambiguousLegacyRefund($clinic, $row, true) !== null) {
                    throw new FinanceSettlementConflict('RECEIPT_AMBIGUOUS_REFUND');
                }
            }
            $sql = $this->db->table('patients')->where(['clinic_id'=>$clinic, 'id'=>$patient, 'deleted_at'=>null])->getCompiledSelect();
            $person = $this->db->query($sql.' FOR UPDATE')->getRowArray();
            if (!$person) throw new FinanceSettlementConflict('RECEIPT_RESTRICTED');
            $identity = [$person['patient_id'], $person['first_name'], $person['last_name'], $person['status']];
            $sources = $proof = [];
            foreach ($legs as $source=>$amount) {
                $row = $snapshot['parents'][$source];
                [$state, $history, $stored] = $this->lockedReceipt($clinic, $source, $unit, $snapshot, Money::nonNegative($row['total_amount']));
                $kind = self::receiptClassification($row, $date, (bool)$history, $stored);
                if ($kind === 'classified_income') throw new FinanceSettlementConflict('RECEIPT_CLASSIFIED_SEPARATE_INCOME');
                if ($kind === 'unclassified_historical' || (!$history && !$stored && self::hasClassification($this->db, $clinic, $source, true))) {
                    throw new FinanceSettlementConflict('RECEIPT_CLASSIFICATION_REQUIRED');
                }
                if ($checkout !== null && ($checkout['rows'][$source]['revision'] ?? null) !==
                    self::sourceRevision($row, $date, $state['free'], (int)(end($history)['id'] ?? 0))) {
                    throw new FinanceSettlementConflict('SETTLEMENT_STALE');
                }
                if ($amount > $state['free']) throw new FinanceSettlementConflict('RECEIPT_FUNDS_INSUFFICIENT');
                $linked = array_filter($state['linked']);
                $linked[$invoice] = true;
                if (count($linked) > self::MAX_LEG_COUNT) throw new FinanceSettlementConflict('RECEIPT_RESTRICTED');
                $proof[$source] = [$kind, $stored];
                $sources[$source] = ['number'=>$row['transaction_id'], 'classification'=>$kind,
                    'available_before'=>Money::decimal($state['free']), 'available_after'=>Money::decimal($state['free'] - $amount),
                    'original_receipt_date'=>$row['paid_date'], 'original_transaction_date'=>$row['transaction_date']];
            }
            $current = self::requestHash([$terms, $snapshot['revision'], $identity, $date, $proof, $key], null);
            if ($checkout === null && $revision !== null && !hash_equals($current, $revision)) throw new FinanceSettlementConflict('SETTLEMENT_STALE');
            foreach ($snapshot['entries'] as $id=>$entry) {
                $this->validateAllocationParent($clinic, $patient, $unit, $date, $entry, $id !== $invoice, 'apply');
            }
            $change = $this->invoiceChange($clinic, $snapshot['parents'][$invoice], $total, 'apply');
            if ($checkout !== null && (($checkout['total'] ?? null) !== $change['before']
                || ($checkout['used'] ?? null) !== Money::decimal($total))) {
                throw new FinanceSettlementConflict('SETTLEMENT_STALE');
            }
            $rollbackReason = 'CREDIT_PERIOD_CLOSED';
            FinancePeriod::requireOpen($this->db, $clinic, $date);
            $rollbackReason = 'CREDIT_REVIEW_REQUIRED';
            if (!$this->db->transStatus()) throw new \RuntimeException();
            if ($revision === null) {
                $this->db->transRollback();
                return compact('current', 'change', 'sources', 'total', 'identity', 'date');
            }
            $now = date('Y-m-d H:i:s');
            $context = ['channel'=>'web', 'at'=>date(DATE_ATOM)];
            $ip = TreasuryWriteGuard::requestIp();
            $leg = 0;
            foreach ($legs as $source=>$amount) {
                [$id] = $this->insertLegs($clinic, $actor, $hash, $unit, $reason, $date, $date, $now, 'apply',
                    $source, $key, [[$invoice, $amount, 'apply', null]], $leg++);
                $meta = $sources[$source] + ['audit_context'=>$context, 'source_finance_id'=>$source,
                    'link_id'=>$id, 'link_ids'=>[$id], 'request_key'=>$key, 'batch_total'=>Money::decimal($total),
                    'balances'=>[$invoice=>$change], 'amount'=>Money::decimal($amount), 'amount_base'=>Money::decimal($amount),
                    'booked_currency'=>$unit, 'business_date'=>$date, 'recorded_at'=>$context['at'],
                    'reason'=>$reason, 'note'=>$note !== '' ? $note : null];
                if (!$this->db->table('activity_logs')->insert(['clinic_id'=>$clinic, 'user_id'=>$actor,
                    'entity_type'=>'finance', 'entity_id'=>$source, 'action'=>'receipt_apply', 'description'=>'receipt_apply',
                    'ip_address'=>$ip, 'metadata'=>json_encode($meta, JSON_THROW_ON_ERROR), 'created_at'=>$now, 'updated_at'=>$now])) {
                    throw new \RuntimeException();
                }
            }
            $this->updateInvoices($clinic, [$invoice=>$change], $snapshot, $date, $now);
            if (!$this->db->transStatus()) throw new \RuntimeException();
            if ($checkout !== null) return $change;
            $rollbackReason = null; // From here the caller may only retry the exact confirmed request.
            if (!$this->db->transCommit()) throw new \RuntimeException();
            return ['replayed'=>false];
        } catch (FinanceSettlementConflict $error) {
            throw $error;
        } catch (\Throwable $error) {
            if ($checkout !== null) {
                if ($error instanceof \DomainException) throw new FinanceSettlementConflict($rollbackReason ?? 'CREDIT_REVIEW_REQUIRED');
                throw $error;
            }
            if (!isset($rollbackReason) || !$this->db->transDepth || !$this->db->transRollback()) {
                throw new \RuntimeException('Credit outcome unknown', 0, $error);
            }
            if (!$error instanceof \DomainException) {
                log_message('warning', 'Patient credit rolled back: {type}', ['type'=>get_class($error)]);
                $rollbackReason = 'CREDIT_ROLLED_BACK';
            }
            throw new FinanceSettlementConflict($rollbackReason);
        } finally {
            if ($checkout === null && $this->db->transDepth) $this->db->transRollback();
        }
    }

    private static function lockedHistory(array $snapshot, int $source): array
    {
        $history = $snapshot['entries'][$source]['corrections']['receipt_links'] ?? null;
        if (!is_array($history)) throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        return $history;
    }

    private function lockedReceipt(int $clinic, int $source, string $unit, array $snapshot, int $total): array
    {
        $receipt = $snapshot['parents'][$source];
        $history = self::lockedHistory($snapshot, $source);
        $state = self::funds($total, $history);
        if ($state['void']) {
            throw new FinanceSettlementConflict('RECEIPT_ALREADY_VOIDED', 409);
        }

        $sourceEntry = $snapshot['entries'][$source] ?? null;
        if (!$sourceEntry || $sourceEntry['payouts']
            || !self::verifyReceiptPayments($clinic, $source, $unit, $sourceEntry['payments'], $history)) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        }

        $storedClass = $this->storedClassification($clinic, $source, true);
        $classValid = $storedClass !== null && self::classificationMatchesReceipt($storedClass, $receipt);
        return [$state, $history, $storedClass, $classValid];
    }

    private function validateAllocationParent(int $clinic, int $patient, string $unit, string $date, array $entry,
        bool $isSource, string $operation): void
    {
        $row = $entry['parent'];
        $id = (int)$row['id'];
        if ((int)$row['patient_id'] !== $patient || ($entry['payouts'] && ($isSource
            || !(new ProviderEarnings($this->db))->enabled() || !ProviderEarnings::supportsAllocation($entry['payouts'])))
            || array_filter(array_diff_key($entry['corrections'], ['receipt_links' => true, 'invoice_corrections.finance_id' => true]))
            || (!empty($entry['corrections']['invoice_corrections.finance_id'])
                && ($isSource || !in_array($operation, ['release', 'refund'], true)))
            || $row['currency'] !== $unit || !ClinicSchedulingSettings::validDate($row['transaction_date'] ?? null)
            || $row['transaction_date'] > $date) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        }
        (new FinanceBookedCurrency($this->db))->requireCompatible($clinic, $id, $unit);
    }

    private function invoiceChange(int $clinic, array $row, int $delta, string $operation, ?array $creation = null,
        ?array $new = null): array
    {
        $id = (int)$row['id'];
        if ($delta === 0) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        }
        if ($row['transaction_type'] !== 'invoice' || $row['payment_status'] === 'cancelled') {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        }
        $position = (new InvoiceCorrectionService($this->db))->position($clinic, $id, true);
        $before = $position['outstanding_cents'];
        if ($creation !== null && $before !== $creation['due'][$id]) {
            throw new FinanceSettlementConflict('SETTLEMENT_STALE');
        }
        $credit = $position['patient_credit_cents'];
        $cached = Money::cents($row['balance_due']);
        // A price reduction preserves the original invoice. Release only its cash-backed excess.
        $excess = $position['credits_cents'] > 0 && $credit > 0 && $delta < 0 && -$delta <= $credit
            && !$position['noncash_adjustments_cents'] && !$position['incoming'] && !$position['outgoing']
            && in_array($operation, ['release', 'refund'], true)
            && in_array($cached, [$before, $position['gross_cents'] - $position['effective_settlement_cents']], true);
        $after = $excess ? $before : $before - $delta;
        if ($position['legacy_unproven_cash']
            || (!$excess && ($credit || $position['credits_cents'] || $cached !== $before))
            || Money::cents($row['amount_paid']) !== $position['ledger_settled_cents']) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        }
        if ($after < 0) {
            throw new FinanceSettlementConflict('RECEIPT_DUE_EXCEEDED', 409);
        }
        if ($after > $position['gross_cents']) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        }
        // Validate the full release above, even when reapplying it leaves no net change.
        $after -= $new['retained_cents'][$id] ?? 0;
        $change = ['number' => $row['transaction_id'], 'before' => Money::decimal($before), 'after' => Money::decimal($after)];
        if ($excess) {
            $change['credit_before'] = Money::decimal($credit);
            $change['credit_after'] = Money::decimal($credit + $delta);
        }
        return $change;
    }

    private function insertLegs(int $clinic, int $actor, string $hash, string $unit, string $reason, string $date,
        string $effectiveDate, string $now, string $operation, int $receiptId, string $requestKey, array $rows, int $leg = 0): array
    {
        $result = 0;
        $linkIds = [];
        foreach ($rows as [$invId, $cents, $legOp, $legPayId]) {
            if (!$this->db->table(self::TABLE)->insert([
                'clinic_id' => $clinic,
                'receipt_id' => $receiptId,
                'invoice_id' => $invId,
                'void_payment_id' => $legPayId,
                'actor_id' => $actor,
                'request_key' => $requestKey,
                'input_hash' => $hash,
                'leg' => ++$leg,
                'operation' => $legOp,
                'amount_base' => Money::decimal($cents),
                'currency' => $unit,
                'reason' => $reason,
                'business_date' => in_array($legOp, ['apply','release'], true) ? $date : $effectiveDate,
                'created_at' => $now,
            ])) {
                throw new \RuntimeException();
            }
            $insertedId = (int)$this->db->insertID();
            $linkIds[] = $insertedId;
            if ($leg === 1 || $legOp === $operation) {
                $result = $insertedId;
            }
        }
        return [$result, $linkIds];
    }

    private function updateInvoices(int $clinic, array $changes, array $snapshot, string $date, string $now): void
    {
        foreach ($changes as $invId => $change) {
            $row = $snapshot['parents'][$invId];
            $balance = $change['after'];
            $balanceCents = Money::cents($balance);
            $totalCents = Money::nonNegative($row['total_amount']);
            $status = $balance === '0.00' ? 'paid'
                : (!empty($row['due_date']) && $row['due_date'] < $date ? 'overdue'
                    : ($balanceCents < $totalCents ? 'partial' : 'pending'));
            if (!$this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $invId])
                ->update(['balance_due' => $balance, 'payment_status' => $status, 'updated_at' => $now])) {
                throw new \RuntimeException();
            }
            (new ProviderEarnings($this->db))->refresh($clinic, $invId);
        }
    }

    private function assertAuthorized(int $clinic, int $actor, bool $requireCreate = false): void
    {
        $access = new PermissionService($this->db);
        $apiActor = \App\Libraries\ApiRuntimeContext::getUserId();
        if ($apiActor !== null) {
            if (\App\Libraries\ApiRuntimeContext::getClinicId() !== $clinic || $apiActor !== $actor) {
                throw new FinanceSettlementConflict('RECEIPT_UNAUTHORIZED', 403);
            }
        } elseif (!$access->allowsClinicWork($actor, $clinic)) {
            throw new FinanceSettlementConflict('RECEIPT_UNAUTHORIZED', 403);
        }
        if (!$access->hasPermission($actor, 'finance', 'view')
            || !$access->hasPermission($actor, 'finance', 'edit')
            || ($requireCreate && !$access->hasPermission($actor, 'finance', 'create'))
            || !(new PlanGuard($this->db))->assertSubscriptionActive($clinic)['allowed']) {
            throw new FinanceSettlementConflict('RECEIPT_UNAUTHORIZED', 403);
        }
    }

    private function channel(): string
    {
        return \App\Libraries\ApiRuntimeContext::getUserId() !== null ? 'api' : 'web';
    }

    /** @return array{0: array<int,int>, 1: ?int, 2: int, 3: ?string, 4: ?string} */
    private static function parseInputs(string $operation, int $source, array $input): array
    {
        $legs = [];
        $refundFrom = null;
        $refundAmount = 0;
        $refundMethod = null;
        $refundAccount = null;

        if ($operation === 'void') {
            foreach (['target', 'from', 'second', 'split', 'targets', 'amount', 'payment_method', 'liquidity_account'] as $extra) {
                $val = $input[$extra] ?? null;
                if ($val !== null && $val !== '' && $val !== []) {
                    throw new FinanceSettlementConflict('RECEIPT_UNSUPPORTED_OPERATION', 400);
                }
            }
            return [$legs, $refundFrom, $refundAmount, $refundMethod, $refundAccount];
        }

        if ($operation === 'refund') {
            foreach (['target', 'second', 'split', 'targets'] as $extra) {
                $val = $input[$extra] ?? null;
                if ($val !== null && $val !== '' && $val !== []) {
                    throw new FinanceSettlementConflict('RECEIPT_UNSUPPORTED_OPERATION', 400);
                }
            }
            $refundAmount = self::amount($input['amount'] ?? null);
            if (($input['from'] ?? '') !== '' && $input['from'] !== null) {
                $refundFrom = self::id($input['from']);
                if ($refundFrom === $source) {
                    throw new FinanceSettlementConflict('RECEIPT_SAME_INVOICE', 400);
                }
            }
            $method = $input['payment_method'] ?? null;
            if (!is_string($method) || !in_array($method, self::REFUND_METHODS, true)) {
                throw new FinanceSettlementConflict('RECEIPT_INVALID_METHOD_ACCOUNT', 400);
            }
            $treasury = new FinanceTreasuryService();
            $accounts = array_values(array_filter(FinanceTreasuryService::ACCOUNTS,
                static fn(string $acc): bool => $treasury->isCompatibleLiquidityAccount($method, 'out', $acc, 'refund')));
            $account = $input['liquidity_account'] ?? null;
            if (($account === null || $account === '') && count($accounts) === 1) {
                $account = $accounts[0];
            }
            if (!is_string($account) || !in_array($account, $accounts, true)) {
                throw new FinanceSettlementConflict('RECEIPT_INVALID_METHOD_ACCOUNT', 400);
            }
            return [$legs, $refundFrom, $refundAmount, $method, $account];
        }

        foreach (['payment_method', 'liquidity_account'] as $extra) {
            if (($input[$extra] ?? '') !== '' && $input[$extra] !== null) {
                throw new FinanceSettlementConflict('RECEIPT_UNSUPPORTED_OPERATION', 400);
            }
        }

        if ($operation === 'apply') {
            foreach (['from', 'targets'] as $extra) {
                $val = $input[$extra] ?? null;
                if ($val !== null && $val !== '' && $val !== []) {
                    throw new FinanceSettlementConflict('RECEIPT_UNSUPPORTED_OPERATION', 400);
                }
            }
            $target = self::id($input['target'] ?? null);
            $legs[$target] = self::amount($input['amount'] ?? null);
            if (($input['second'] ?? '') !== '' && $input['second'] !== null) {
                $second = self::id($input['second']);
                if ($target === $second) {
                    throw new FinanceSettlementConflict('RECEIPT_SAME_INVOICE', 400);
                }
                $legs[$second] = self::amount($input['split'] ?? null);
            } elseif (($input['split'] ?? '') !== '' && $input['split'] !== null) {
                throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT', 400);
            }
            ksort($legs, SORT_NUMERIC);
            return [$legs, $refundFrom, $refundAmount, $refundMethod, $refundAccount];
        }

        if ($operation === 'release') {
            foreach (['target', 'second', 'split', 'targets'] as $extra) {
                $val = $input[$extra] ?? null;
                if ($val !== null && $val !== '' && $val !== []) {
                    throw new FinanceSettlementConflict('RECEIPT_UNSUPPORTED_OPERATION', 400);
                }
            }
            $from = self::id($input['from'] ?? null);
            $amount = self::amount($input['amount'] ?? null);
            $legs[$from] = -$amount;
            return [$legs, $refundFrom, $refundAmount, $refundMethod, $refundAccount];
        }

        // move
        foreach (['second', 'split', 'targets'] as $extra) {
            $val = $input[$extra] ?? null;
            if ($val !== null && $val !== '' && $val !== []) {
                throw new FinanceSettlementConflict('RECEIPT_UNSUPPORTED_OPERATION', 400);
            }
        }
        $from = self::id($input['from'] ?? null);
        $target = self::id($input['target'] ?? null);
        if ($from === $target) {
            throw new FinanceSettlementConflict('RECEIPT_SAME_INVOICE', 400);
        }
        $amount = self::amount($input['amount'] ?? null);
        $legs[$from] = -$amount;
        $legs[$target] = $amount;
        return [$legs, $refundFrom, $refundAmount, $refundMethod, $refundAccount];
    }

    private static function id(mixed $value): int
    {
        if (is_int($value) && $value >= 1 && $value <= 2147483647) {
            return $value;
        }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value) || (float)$value > 2147483647) {
            throw new FinanceSettlementConflict('RECEIPT_SAME_INVOICE', 400);
        }
        return (int)$value;
    }

    private static function verifyRefundEvidence(array $input, array $receipt, int $amount): void
    {
        if (array_key_exists('amount_original', $input) && self::amount($input['amount_original']) !== $amount) {
            throw new FinanceSettlementConflict('RECEIPT_EVIDENCE_MISMATCH', 409);
        }
        if ((array_key_exists('patient_id', $input)
                && ClinicSchedulingSettings::positiveInt($input['patient_id']) !== (int)$receipt['patient_id'])
            || (array_key_exists('currency', $input) && $input['currency'] !== $receipt['currency'])) {
            throw new FinanceSettlementConflict('RECEIPT_EVIDENCE_MISMATCH', 409);
        }
        // Direct receipt refunds support only proven base-unit bookings.
        foreach (['exchange_rate', 'rate'] as $name) {
            if (!array_key_exists($name, $input)) continue;
            $rate = $input[$name];
            if ((!is_string($rate) && !is_int($rate) && !is_float($rate))
                || !preg_match('/^1(?:\.0{1,6})?$/D', (string)$rate)
                || (is_float($rate) && $rate !== 1.0)
                || !preg_match('/^1(?:\.0+)?$/D', (string)$receipt['exchange_rate'])) {
                throw new FinanceSettlementConflict('RECEIPT_EVIDENCE_MISMATCH', 409);
            }
        }
    }

    private static function amount(mixed $value): int
    {
        if (is_int($value) || is_float($value)) {
            try {
                $value = Money::decimal(Money::nonNegative($value));
            } catch (\DomainException) {
                throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT', 400);
            }
        }
        if (is_string($value)) {
            $value = strtr(trim($value),
                array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫'), str_split('01234567890123456789.')));
        }
        if (!is_string($value) || !preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D', $value)) {
            throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT', 400);
        }
        $amount = Money::nonNegative($value);
        if (!$amount) {
            throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT', 400);
        }
        return $amount;
    }

    /** Explain rejected amounts using the same parser as the locked review. */
    public static function creditFieldErrors(array $sources, array $amounts, int $due): array
    {
        $errors = [];
        $total = 0;
        foreach ($sources as $id => $source) {
            $value = $amounts[$id] ?? '';
            if (trim($value) === '') continue;
            try {
                $amount = self::amount($value);
            } catch (FinanceSettlementConflict) {
                $errors[$id] = 'creditFieldLimit';
                continue;
            }
            if ($amount > $source['free']) $errors[$id] = 'creditFieldLimit';
            $total += $amount;
            if ($total > $due) $over ??= $id;
        }
        if ($errors) return $errors;
        if (!$total) return [array_key_first($sources) => 'creditChoose'];
        return isset($over) ? [$over => 'amountExceedsDue'] : [];
    }
}
