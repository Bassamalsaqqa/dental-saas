<?php

namespace App\Services;

use App\Models\ProviderPayoutModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

class MoneyTrailService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null, private bool $includePayouts = true)
    {
        $this->db = $db ?? Database::connect();
    }

    public function forPatient(int $clinicId, int $patientId, bool $balanceOnly = false): array
    {
        $financeRows = $this->financeRows($clinicId, ['f.patient_id' => $patientId]);
        $financeIds = $this->ids($financeRows);
        if ($balanceOnly) {
            $payments = $this->paymentRows($clinicId, $financeIds);
            return ['finance_rows'=>$this->projectDocuments($financeRows, $payments), 'payment_rows'=>$payments];
        }

        return $this->buildTrail(
            $this->chargeLineRows($clinicId, ['ccl.patient_id' => $patientId]),
            $financeRows,
            $this->paymentRows($clinicId, $financeIds, withCreator: true),
            $this->providerPayoutRows($clinicId, ['pp.patient_id' => $patientId], $financeIds),
            $this->inventoryUsage($clinicId, $patientId),
            'patient'
        );
    }

    /** Keep timeline facts and links without building the ledger, totals or edit controls. */
    public function forPatientTimeline(int $clinic, int $patient, array $events, bool $complete = false): array
    {
        $ids = [];
        foreach ($events as $event) {
            $ids[$event['event_type']][] = (int) $event['id'];
        }
        $documents = empty($ids['finance']) ? []
            : $this->financeRows($clinic, ['f.patient_id' => $patient, 'f.id' => $ids['finance']]);
        $payments = empty($ids['finance_payment']) ? []
            : $this->payments($clinic)->where('f.patient_id', $patient)
                ->whereIn('fp.id', $ids['finance_payment'])->get()->getResultArray();
        $related = array_unique([...array_column($documents, 'id'), ...array_column($payments, 'finance_id')]);
        $inventory = isset($ids['inventory_usage']) || isset($ids['examination']) || isset($ids['treatment']);
        // Payment events page independently. Always project receipts with their full reversal history.
        $projection = new StandaloneReceiptProjection($this->db);
        $children = $this->db->tableExists('finance_payments') ? $projection->ledgerPayments($documents, $clinic) : null;
        return [
            'finance_rows' => $projection->withBalances($documents, $clinic, $children),
            'receipt_children' => $complete && count($documents) === count($ids['finance'] ?? []) ? $children : null,
            'payment_rows' => $payments,
            'charge_lines' => $related ? $this->chargeLineRows($clinic, ['ccl.patient_id'=>$patient, 'ccl.finance_id'=>$related]) : [],
            'provider_payouts' => $related || isset($ids['provider_payout'])
                ? $this->providerPayoutRows($clinic, ['pp.patient_id'=>$patient], isset($ids['provider_payout']) ? [] : $related) : [],
            'inventory_usage_rows' => $inventory ? $this->inventoryUsage($clinic, $patient) : [],
        ];
    }

    public static function ledgerDate(array $row): ?string
    {
        return in_array($row['transaction_type'] ?? '', ['payment', 'refund'], true)
            ? ($row['paid_date'] ?? $row['transaction_date'] ?? $row['created_at'] ?? null)
            : ($row['transaction_date'] ?? $row['paid_date'] ?? $row['created_at'] ?? null);
    }

    /** Existing patient finance-tab projection, reusing already projected trail rows. */
    public static function patientFinanceRows(array $trail): array
    {
        $rows = array_values(array_filter($trail['finance_rows'] ?? [], static fn (array $row): bool => ($row['expense_category'] ?? null) !== 'inventory_cogs'));
        usort($rows, static function (array $left, array $right): int {
            foreach ([[self::ledgerDate($left), self::ledgerDate($right)], [$left['created_at'] ?? null, $right['created_at'] ?? null]] as [$a, $b]) {
                if ($a === $b) { continue; }
                if ($a === null) { return 1; }
                if ($b === null) { return -1; }
                $order = strcmp((string) $b, (string) $a);
                if ($order !== 0) { return $order; }
            }
            // Stable identity only resolves formerly unspecified database ties.
            return (int) ($right['id'] ?? 0) <=> (int) ($left['id'] ?? 0);
        });
        return $rows;
    }

    public static function patientLedgerRows(array $moneyTrail): array
    {
        $finances = self::patientFinanceRows($moneyTrail);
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
        return [$finances, $invoiceIds, $financeSettlements];
    }

    /** Current statement credit needs complete children per receipt but no invoice or clinical trail. */
    public function statementReceipts(int $clinic, int $patient, string $base, string $today, StatementRefundEvidence $refunds): \Generator
    {
        $booking = (new FinanceBookedCurrency($this->db))->document($clinic, 'f.id', 'f.created_at');
        $projection = new StandaloneReceiptProjection($this->db);
        $last = 0;
        do {
            $rows = $this->db->table('finances f')->select('f.*')->select($booking.' AS booked_currency', false)
                ->where(['f.clinic_id'=>$clinic, 'f.patient_id'=>$patient, 'f.id >'=>$last])
                ->whereIn('f.transaction_type', ['payment', 'refund'])
                ->groupStart()->where('f.payment_status', null)->orWhere('f.payment_status !=', 'cancelled')->groupEnd()
                ->groupStart()->where('f.expense_category', null)->orWhere('f.expense_category !=', 'inventory_cogs')->groupEnd()
                ->orderBy('f.id')->limit(FinanceStatementReadService::PAGE_SIZE)->get()->getResultArray();
            if (!$rows) break;
            $last = (int)end($rows)['id'];
            $children = $projection->ledgerPayments($rows, $clinic);
            $documents = $projection->withBalances($rows, $clinic, $children);
            $payments = [];
            foreach ($children as $group) {
                foreach ($group as $child) $payments[] = $child + ['transaction_type'=>'payment'];
            }
            $batch = $this->patientLedgerAccount($clinic, $patient, $base, $today,
                ['finance_rows'=>$documents, 'payment_rows'=>$payments], $refunds)['patientAccount'];
            // A batch of refunds alone has no balance. Its units still constrain the account.
            yield [$batch, array_unique(array_column($rows, 'booked_currency')), in_array('payment', array_column($rows, 'transaction_type'), true)];
        } while (count($rows) === FinanceStatementReadService::PAGE_SIZE);
    }

    /** Complete ledger or balance-only trail. Never pass a timeline page. */
    public function patientLedgerAccount(int $clinic, int $patient, string $base, string $today, array $trail,
        ?StatementRefundEvidence $refunds = null): array
    {
        [$finances, $invoiceIds, $financeSettlements] = self::patientLedgerRows($trail);
        $positions = $invoiceIds
            ? (new FinanceObligationReadService($this->db))->patientPositions($clinic, $patient, array_keys($invoiceIds)) : [];
        [$receiptCredits, $receiptRestrictions, $paymentsByFinance] = (new ReceiptAllocation($this->db))
            ->patientCreditState($clinic, $finances, $today, $trail['payment_rows'] ?? [], $refunds);
        $patientAccount = FinanceDocumentSummary::patientAccount(
            $finances, $financeSettlements, $positions, $base, $today, $receiptCredits
        );
        // A verified receipt subtotal is not the account's available credit.
        if ($patientAccount['net_cents'] === null && $receiptCredits && ProviderCurrencySummary::currency($base) !== 'UNKNOWN') {
            $sources = ReceiptAllocation::creditSources($finances, $receiptCredits, $base);
            $subtotal = array_sum(array_column($sources, 'free'));
            if ($subtotal > 0 && $subtotal <= InvoiceCorrectionMoney::MAX_CENTS) {
                $patientAccount['verified_receipts'][$base] = InvoiceCorrectionMoney::decimal($subtotal);
            }
        }
        return compact('finances', 'invoiceIds', 'financeSettlements', 'patientAccount', 'positions',
            'receiptCredits', 'receiptRestrictions', 'paymentsByFinance');
    }

    public function forExamination(int $clinicId, int $examinationId, ?array $review = null): array
    {
        $review ??= ExaminationError::review($this->db, $clinicId, $examinationId, '');
        $financeRows = $review['document_ids'] ? $this->financeRows($clinicId, [
            'f.patient_id'=>$review['patient_id'], 'f.id'=>$review['document_ids'],
        ]) : [];
        $financeIds = $this->ids($financeRows);

        return $this->buildTrail(
            $review['charge_ids'] ? $this->chargeLineRows($clinicId, [
                'ccl.patient_id'=>$review['patient_id'], 'ccl.id'=>$review['charge_ids'],
            ]) : [],
            $financeRows,
            $this->paymentRows($clinicId, $financeIds),
            $this->providerPayoutRows($clinicId, [], $financeIds),
            $this->inventoryUsage($clinicId, (int)($review['patient_id'] ?? 0), examination: $examinationId),
            'examination'
        );
    }

    public function forTreatment(int $clinicId, int $treatmentId): array
    {
        $treatment = $this->db->table('treatments')
            ->where('clinic_id', $clinicId)
            ->where('id', $treatmentId)
            ->get()
            ->getRowArray();

        $financeRows = [];
        $chargeLineRows = $this->chargeLineRows($clinicId, ['ccl.treatment_id' => $treatmentId, 'ccl.patient_id' => $treatment['patient_id'] ?? 0]);

        if (!empty($treatment['examination_id'])) {
            $financeRows = $this->financeRows($clinicId, ['f.examination_id' => (int) $treatment['examination_id'], 'f.patient_id' => $treatment['patient_id']]);
            foreach ($financeRows as &$row) {
                $row['context_note'] = 'examination';
            }
            unset($row);
        }

        $chargeLineFinanceIds = [];
        foreach ($chargeLineRows as $row) {
            $financeId = (int) ($row['matched_invoice'] ?? 0);
            if ($financeId > 0) {
                $chargeLineFinanceIds[] = $financeId;
            }
        }

        foreach ($chargeLineFinanceIds ? $this->financeRows($clinicId, ['f.id'=>$chargeLineFinanceIds, 'f.patient_id'=>$treatment['patient_id']]) : [] as $row) {
            $row['context_note'] = 'clinical_charge_line';
            $financeRows[] = $row;
        }

        $financeRows = $this->uniqueRowsById($financeRows);

        $financeIds = $this->ids($financeRows);

        return $this->buildTrail(
            $chargeLineRows,
            $financeRows,
            $this->paymentRows($clinicId, $financeIds),
            $this->providerPayoutRows($clinicId, [], $financeIds),
            $this->inventoryUsage($clinicId, (int)($treatment['patient_id'] ?? 0), [$treatmentId]),
            'treatment'
        );
    }

    public function forChargeLines(int $clinicId, array $chargeLineIds, string $context = 'clinical_context', ?int $patientId = null): array
    {
        $chargeLineIds = array_values(array_unique(array_filter(array_map('intval', $chargeLineIds))));
        if ($clinicId <= 0 || $chargeLineIds === []) {
            return $this->buildTrail([], [], [], [], [], $context);
        }

        $where = ['ccl.id' => $chargeLineIds];
        if ($patientId !== null) $where['ccl.patient_id'] = $patientId;
        $chargeLineRows = $this->chargeLineRows($clinicId, $where);
        $patients = array_unique(array_column($chargeLineRows, 'patient_id'));
        $patientId ??= count($patients) === 1 ? (int)reset($patients) : 0;
        $owners = [];
        foreach ($chargeLineRows as $line) {
            if (!empty($line['matched_invoice'])) $owners[$line['matched_invoice']] = (int)$line['patient_id'];
        }
        $treatmentIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['treatment_id'] ?? 0),
            $chargeLineRows
        ))));
        $financeRows = $owners ? array_values(array_filter(
            $this->financeRows($clinicId, ['f.id'=>array_keys($owners)]),
            static fn(array $row): bool => $owners[$row['id']] === (int)$row['patient_id']
        )) : [];
        $financeIds = $this->ids($financeRows);

        return $this->buildTrail(
            $chargeLineRows,
            $financeRows,
            $this->paymentRows($clinicId, $financeIds),
            $this->providerPayoutRows($clinicId, [], $financeIds),
            $this->inventoryUsage($clinicId, $patientId, $treatmentIds),
            $context
        );
    }

    private function chargeError(bool $lock = false, bool $identities = false): string
    {
        $treatments = $this->db->escapeIdentifiers($this->db->prefixTable('treatments'));
        return ExaminationError::predicate($this->db, 'ccl.clinic_id',
            "ccl.examination_id,t.examination_id,CASE WHEN ccl.source_entity_type='examination' THEN ccl.source_entity_id END,
             (SELECT src.examination_id FROM $treatments src WHERE ccl.source_entity_type='treatment'
                AND src.id=ccl.source_entity_id AND src.clinic_id=ccl.clinic_id AND src.patient_id=ccl.patient_id" . ($lock ? ' FOR UPDATE' : '') . ')', $lock, $identities);
    }

    private function documentSources(bool $onlyAffected = false, bool $lock = false, bool $identities = false): \CodeIgniter\Database\BaseBuilder
    {
        $lineError = '';
        // A trace can contain only a subset of the invoice's lines.
        if (!$identities && ExaminationError::predicate($this->db, 'f.clinic_id', 'f.examination_id') !== '0' && $this->db->tableExists('clinical_charge_lines')) {
            $lines = $this->db->table('clinical_charge_lines ccl')->select('1', false)
                ->join('treatments t', 't.id=ccl.treatment_id AND t.clinic_id=ccl.clinic_id AND t.patient_id=ccl.patient_id', 'left')
                ->where('ccl.clinic_id=f.clinic_id AND ccl.finance_id=f.id', null, false)
                ->where($this->chargeError($lock), null, false);
            $lineError = ' OR EXISTS (' . $lines->getCompiledSelect() . ($lock ? ' FOR UPDATE' : '') . ')';
        }
        $builder = $this->db->table('finances f');
        $exams = 'f.examination_id';
        // Older invoices can retain a copied description without any charge lines.
        if ($this->db->fieldExists('source_entity_type', 'finances') && $this->db->fieldExists('source_entity_id', 'finances')) {
            $builder->join('treatments ft', "ft.id = f.source_entity_id AND f.source_entity_type = 'treatment'"
                . ' AND ft.clinic_id = f.clinic_id AND ft.patient_id = f.patient_id', 'left');
            $exams .= ", CASE WHEN f.source_entity_type = 'examination' THEN f.source_entity_id END, ft.examination_id";
        }
        $error = ExaminationError::predicate($this->db, 'f.clinic_id', $exams, $lock, $identities);
        $error = "($error$lineError)";
        return $onlyAffected ? $builder->select('f.id')->where($error . ' = 1', null, false)
            : $builder->select($error . ' AS entered_in_error', false);
    }

    public function affectedDocuments(int $clinic): \CodeIgniter\Database\BaseBuilder
    {
        return $this->documentSources(true)->where('f.clinic_id', $clinic);
    }

    /** Preserve direct document status separately, even if another line is already affected. */
    public function correctionReview(array $invoice, bool $lock = false): array
    {
        if ($lock && !$this->db->transDepth) throw new \LogicException('A locked review requires a transaction.');
        $query = $this->documentSources(lock:$lock, identities:true)
            ->where(['f.clinic_id'=>$invoice['clinic_id'], 'f.id'=>$invoice['id'], 'f.patient_id'=>$invoice['patient_id']]);
        $hasLines = $this->db->tableExists('clinical_charge_lines');
        if ($hasLines) {
            $query->join('clinical_charge_lines ccl', 'ccl.clinic_id=f.clinic_id AND ccl.finance_id=f.id', 'left')
                ->join('treatments t', 't.id=ccl.treatment_id AND t.clinic_id=ccl.clinic_id AND t.patient_id=ccl.patient_id', 'left')
                ->select('ccl.id AS charge_id')->select($this->chargeError($lock, true).' AS affected', false)
                ->orderBy('ccl.id');
        }
        $rows = $this->db->query($query->getCompiledSelect().($lock ? ' FOR UPDATE NOWAIT' : ''))->getResultArray();
        if (!$rows) throw new \DomainException('Invoice unavailable.');
        return self::reviewSummary($rows);
    }

    private static function reviewSummary(array $rows): array
    {
        // One legacy source can reference multiple exams. Bind all matches without exposing their IDs.
        $matches = static function (string $list): array {
            $ids = array_map('intval', explode(',', $list));
            sort($ids, SORT_NUMERIC);
            return $ids;
        };
        $direct = !empty($rows[0]['entered_in_error']);
        $sources = $direct ? ['document'=>$matches($rows[0]['entered_in_error'])] : [];
        $charges = [];
        foreach ($rows as $row) {
            if (empty($row['affected'])) continue;
            $charges[] = $id = (int)$row['charge_id'];
            $sources[$id] = $matches($row['affected']);
        }
        $summary = compact('direct', 'charges');
        if ($sources) $summary['revision'] = hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR));
        return $summary;
    }

    public function affectedIds(int $clinic, array $ids): array
    {
        if (!$ids) return [];
        $affected = $this->affectedDocuments($clinic)->whereIn('f.id', $ids)->get()->getResultArray();
        return array_fill_keys(array_column($affected, 'id'), true);
    }

    public function displayDocuments(int $clinic, array $rows): array
    {
        if (!$rows) return [];
        $ids = $this->affectedIds($clinic, array_column($rows, 'id'));
        foreach ($rows as $key=>$row) {
            if (isset($ids[$row['id']])) $rows[$key] = self::concealDocument($row);
        }
        return (new ExpenseCorrection($this->db))->withSettlementSources($clinic, $rows);
    }

    public static function concealDocument(array $row): array
    {
        $row['description'] = lang('Finance.affectedCharge');
        $row['notes'] = $row['service_details'] = $row['service_type'] = '';
        return $row;
    }

    public function documentNeedsReview(array $invoice, bool $lock = false): bool
    {
        if ($lock && !$this->db->transDepth) throw new \LogicException('A locked document requires a transaction.');
        $query = $this->documentSources(lock: $lock)->where(['f.clinic_id'=>$invoice['clinic_id'], 'f.id'=>$invoice['id']]);
        $row = $this->db->query($query->getCompiledSelect() . ($lock ? ' FOR UPDATE' : ''))->getRowArray();
        if (!$row) throw new \DomainException('Document unavailable.');
        return (bool)$row['entered_in_error'];
    }

    /** An API client may send the display copy back. It never replaces the stored evidence. */
    public static function preserveConcealedDetails(array $payload): array
    {
        foreach (ReceiptAllocation::EDITABLE_DETAILS as $field) {
            if (!array_key_exists($field, $payload)) continue;
            $placeholders = $field === 'description'
                ? [lang('Finance.affectedCharge', [], 'en'), lang('Finance.affectedCharge', [], 'ar')]
                : [''];
            if (!in_array($payload[$field], $placeholders, true)) {
                throw new \DomainException(lang('Finance.sourceReviewRequired'));
            }
            unset($payload[$field]);
        }
        return $payload;
    }

    private function financeRows(int $clinicId, array $where): array
    {
        $builder = $this->documentSources()
            ->select('f.*, p.patient_id AS patient_number, p.first_name, p.last_name, e.examination_id AS examination_number')
            ->select((new FinanceBookedCurrency($this->db))->document($clinicId, 'f.id', 'f.created_at') . ' AS booked_currency', false)
            ->join('patients p', 'p.id = f.patient_id AND p.clinic_id = f.clinic_id', 'left')
            ->join('examinations e', 'e.id = f.examination_id AND e.clinic_id = f.clinic_id AND e.patient_id = f.patient_id', 'left')
            ->where('f.clinic_id', $clinicId);

        foreach ($where as $field => $value) {
            is_array($value) ? $builder->whereIn($field, $value) : $builder->where($field, $value);
        }

        $rows = $builder
            ->orderBy('COALESCE(f.transaction_date, f.paid_date, DATE(f.created_at))', 'DESC', false)
            ->orderBy('f.id', 'DESC')
            ->get()
            ->getResultArray();
        foreach ($rows as $key=>$row) {
            if (!empty($row['entered_in_error'])) $rows[$key] = self::concealDocument($row);
        }
        return $rows;
    }

    public function correctionSources(array $invoice, bool $treatments, bool $exams): array
    {
        $clinic = (int)$invoice['clinic_id'];
        $patient = (int)$invoice['patient_id'];
        $id = (int)$invoice['id'];
        if (!$patient || (!$treatments && !$exams)) return [];
        $lines = $this->invoiceLines($clinic, $id);
        if (!$lines) {
            foreach (['treatment'=>$treatments, 'examination'=>$exams] as $kind=>$allowed) {
                $source = ($invoice['source_entity_type'] ?? '') === $kind
                    ? (int)$invoice['source_entity_id'] : (int)($invoice[$kind.'_id'] ?? 0);
                if (!$allowed || !$source) continue;
                $record = $this->db->table($kind.'s src')
                    ->join('patients p', "p.id = src.patient_id AND p.clinic_id = src.clinic_id AND p.deleted_at IS NULL")
                    ->where(['p.clinic_id'=>$clinic, 'p.id'=>$patient, 'src.id'=>$source]);
                if ($this->db->fieldExists('deleted_at', $kind.'s')) $record->where('src.deleted_at', null);
                $exam = $kind === 'examination' ? 'src.id' : 'src.examination_id';
                $record->where(ExaminationError::predicate($this->db, 'src.clinic_id', $exam).' = 0', null, false);
                if (!$record->countAllResults()) continue;
                $lines[] = ['finance_id'=>$id, 'linked_'.$kind=>$source];
            }
        }
        if ($exams && $treatments) {
            foreach ($lines as $line) {
                if (empty($line['entered_in_error']) && !empty($line['linked_treatment']) && !empty($line['linked_examination'])) {
                    $lines[] = ['finance_id'=>$id,'linked_examination'=>$line['linked_examination']];
                }
            }
        }
        $links = FinanceDocumentSummary::sources($lines, $treatments, $exams)[$id] ?? [];
        return array_column(array_filter($links, static fn($link)=>$link['url']), 'label', 'url');
    }

    public function invoiceLines(int $clinicId, int $invoice): array
    {
        return $this->chargeLineRows($clinicId, ['ccl.finance_id'=>$invoice], true);
    }

    private function chargeLineRows(int $clinicId, array $where, bool $invoice = false): array
    {
        if (!$this->db->tableExists('clinical_charge_lines')) {
            return [];
        }

        $liveExam = $this->db->fieldExists('deleted_at', 'examinations') ? ' AND e.deleted_at IS NULL' : '';
        $builder = $this->db->table('clinical_charge_lines ccl')
            ->select('ccl.*, f.id AS matched_invoice, p.patient_id AS patient_number, p.first_name, p.last_name, e.examination_id AS examination_number, f.transaction_id')
            ->select('CASE WHEN t.deleted_at IS NULL THEN t.treatment_id END AS treatment_number,
                CASE WHEN t.deleted_at IS NULL THEN t.treatment_name END AS treatment_name,
                CASE WHEN t.deleted_at IS NULL THEN t.status END AS treatment_status', false)
            ->select('CASE WHEN p.deleted_at IS NULL AND f.id IS NOT NULL THEN e.id END AS linked_examination,
                CASE WHEN p.deleted_at IS NULL AND f.id IS NOT NULL AND t.deleted_at IS NULL THEN t.id END AS linked_treatment', false)
            ->join('patients p', 'p.id = ccl.patient_id AND p.clinic_id = ccl.clinic_id', 'left')
            ->join('examinations e', 'e.id = ccl.examination_id AND e.clinic_id = ccl.clinic_id AND e.patient_id = p.id'.$liveExam, 'left')
            ->join('treatments t', 't.id = ccl.treatment_id AND t.clinic_id = ccl.clinic_id AND t.patient_id = p.id', 'left')
            ->join('finances f', 'f.id = ccl.finance_id AND f.clinic_id = ccl.clinic_id AND f.patient_id = ccl.patient_id', 'left')
            ->where('ccl.clinic_id', $clinicId);

        foreach ($where as $field => $value) {
            is_array($value) ? $builder->whereIn($field, $value) : $builder->where($field, $value);
        }

        $builder->select($this->chargeError() . ' AS entered_in_error', false);
        if ($invoice) {
            $rows = $builder->select('u.first_name AS provider_first_name, u.last_name AS provider_last_name')
                ->join($this->db->escapeIdentifiers($this->db->prefixTable('users')).' u', 'u.id = ccl.provider_user_id AND EXISTS (
                    SELECT 1 FROM '.$this->db->escapeIdentifiers($this->db->prefixTable('clinic_users')).' cu WHERE cu.clinic_id = ccl.clinic_id AND cu.user_id = u.id
                )', 'left', false)
                ->orderBy('ccl.service_date')->orderBy('ccl.id')->get()->getResultArray();
            // Retain billed values even when old patient references disagree. Never expose another chart.
            foreach ($rows as $key=>$row) {
                if (!$row['matched_invoice'] || !empty($row['entered_in_error'])) {
                    $rows[$key] = array_intersect_key($row, array_flip(['id','finance_id','net_production_amount','invoice_price','currency','service_date','entered_in_error']));
                }
            }
            return $rows;
        }

        $builder->select(\App\Models\ClinicalChargeLineModel::conflictProjection($this->db) . ' AS charge_conflict', false);
        $rows = $builder
            ->orderBy('ccl.charge_date', 'DESC')
            ->orderBy('ccl.id', 'DESC')
            ->get()
            ->getResultArray();
        foreach ($rows as $key=>$row) {
            if (empty($row['entered_in_error'])) continue;
            $rows[$key]['procedure_name'] = lang('Finance.affectedCharge');
            unset($rows[$key]['linked_treatment'], $rows[$key]['linked_examination'], $rows[$key]['treatment_name'],
                $rows[$key]['treatment_number'], $rows[$key]['examination_number']);
        }
        return $rows;
    }

    public function paymentRows(int $clinicId, array $financeIds, bool $withCreator = false): array
    {
        if (!$financeIds) return [];
        $payments = $this->payments($clinicId, $withCreator)->whereIn('fp.finance_id', $financeIds);
        return $payments->get()->getResultArray();
    }

    /** Use only the stored payment fields and display metadata when matching historical evidence. */
    public function documentPayments(int $clinicId, int $invoice): array
    {
        return $this->payments($clinicId, true, false)->where('fp.finance_id', $invoice)->get()->getResultArray();
    }

    private function payments(int $clinicId, bool $withCreator = false, bool $withDocument = true): \CodeIgniter\Database\BaseBuilder
    {
        $payments = $this->db->table('finance_payments fp')->select('fp.*')
            ->select((new FinanceBookedCurrency($this->db))->receipt($clinicId, 'fp') . ' AS booked_unit', false)
            ->where('fp.clinic_id', $clinicId)
            ->orderBy('fp.payment_date', 'DESC')
            ->orderBy('fp.id', 'DESC');
        if ($withDocument) {
            $payments->select('f.transaction_id, f.transaction_type')
                ->join('finances f', 'f.id = fp.finance_id AND f.clinic_id = fp.clinic_id');
        }
        if ($withCreator) {
            $payments->select('u.first_name AS creator_first_name, u.last_name AS creator_last_name')
                ->join('users u', 'u.id = fp.created_by', 'left');
        }
        return $payments;
    }

    private function providerPayoutRows(int $clinicId, array $where, array $financeIds = []): array
    {
        if (!$this->includePayouts) return [];
        $builder = $this->db->table('provider_payouts pp')
            ->select('pp.*, f.transaction_id, f.transaction_type, u.first_name AS provider_first_name, u.last_name AS provider_last_name')
            ->join('finances f', 'f.id = pp.finance_id AND f.clinic_id = pp.clinic_id AND f.patient_id = pp.patient_id', 'inner')
            ->join('users u', ProviderPayoutModel::CLINIC_PROVIDER_JOIN, 'left', false)
            ->where('pp.clinic_id', $clinicId);

        foreach ($where as $field => $value) {
            $builder->where($field, $value);
        }

        if ($financeIds !== []) {
            $builder->whereIn('pp.finance_id', $financeIds);
        } elseif ($where === []) {
            return [];
        }

        return $builder
            ->orderBy('pp.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    /** Recheck ownership when reading usage, even if earlier source IDs looked valid. */
    private function inventoryUsage(int $clinicId, int $patientId, ?array $treatments = null, ?int $examination = null): array
    {
        if ($clinicId <= 0 || $patientId <= 0 || $treatments === [] || ($examination !== null && $examination <= 0)) {
            return [];
        }
        if (!TreatmentStock::historyAvailable($this->db)) return [];
        $query = $this->db->table('inventory_usage iu')
            ->select(ExaminationError::predicate($this->db, 't.clinic_id', 't.examination_id').' AS entered_in_error', false)
            ->select('iu.*, t.treatment_id AS treatment_number, t.treatment_name, e.id AS examination_id, e.examination_id AS examination_number')
            ->join('treatments t', 't.id = iu.treatment_id AND t.clinic_id = iu.clinic_id')
            ->join('patients p', 'p.id = t.patient_id AND p.clinic_id = t.clinic_id')
            ->join('examinations e', 'e.id = t.examination_id AND e.clinic_id = t.clinic_id AND e.patient_id = t.patient_id', 'left')
            ->where('iu.clinic_id', $clinicId)
            ->where('t.patient_id', $patientId);
        if ($examination !== null) $query->where('e.id', $examination);
        if ($treatments !== null) $query->whereIn('t.id', $treatments);
        $rows = \App\Models\InventoryUsageModel::attachCostUnit(
            $query,
            $this->db->escapeIdentifiers($this->db->prefixTable('finances')),
            $this->db->fieldExists('deleted_at', 'finances')
        )->orderBy('iu.usage_date', 'DESC')->orderBy('iu.id', 'DESC')->get()->getResultArray();
        foreach ($rows as $key=>$row) {
            if (empty($row['entered_in_error'])) continue;
            $rows[$key]['treatment_name'] = lang('Finance.affectedCharge');
            unset($rows[$key]['treatment_id'], $rows[$key]['treatment_number'], $rows[$key]['examination_id'],
                $rows[$key]['examination_number'], $rows[$key]['notes']);
        }
        return $rows;
    }

    private function projectDocuments(array $financeRows, array $paymentRows, bool $ledger = false): array
    {
        if ($financeRows !== []) {
            $clinicId = (int) ($financeRows[0]['clinic_id'] ?? 0);
            $model = new \App\Models\FinanceModel($this->db);
            $financeRows = $model->withInvoiceCorrectionBalances($financeRows, $clinicId);
            if ($clinicId > 0) {
                $financeRows = (new ExpenseCorrection($this->db))->withSettlementSources($clinicId, $financeRows);
                $children = [];
                foreach ($paymentRows as $payment) {
                    $children[$payment['finance_id']][] = $payment;
                }
                $financeRows = (new StandaloneReceiptProjection($this->db))->withBalances($financeRows, $clinicId, $children, $ledger);
            }
        }
        return $financeRows;
    }

    private function buildTrail(array $chargeLineRows, array $financeRows, array $paymentRows, array $payoutRows, array $inventoryUsageRows, string $context): array
    {
        $summary = [
            'captured_charges' => 0.0,
            'open_charge_lines' => 0,
            'open_charge_amount' => 0.0,
            'charged' => 0.0,
            'paid' => 0.0,
            'refunded' => 0.0,
            'balance_due' => 0.0,
            'provider_share' => 0.0,
            'provider_paid' => 0.0,
            'provider_remaining' => 0.0,
            'inventory_cost' => 0.0,
        ];

        $captured = $open = [];
        foreach ($chargeLineRows as $row) {
            $status = strtolower((string) ($row['status'] ?? 'planned'));
            if ($status !== 'voided') {
                $captured[] = $row;
            }
            if (\App\Models\ClinicalChargeLineModel::isInvoiceable($row)) {
                $summary['open_charge_lines']++;
                $open[] = $row;
            }
        }

        foreach (['captured_charges' => $captured, 'open_charge_amount' => $open] as $key => $charges) {
            $total = FinanceDocumentSummary::nativeTotals($charges, 'invoice_price');
            $summary[$key] = $total['amount'];
            $summary[$key . '_display'] = $total['display'];
        }

        // Display current receivables and credits without altering original charge
        // values, payment history, or provider obligations.
        $financeRows = $this->projectDocuments($financeRows, $paymentRows, $context === 'patient');
        $summary['credited'] = 0.0;
        $summary['patient_credit'] = 0.0;
        $summary['credit_applied_in'] = 0.0;
        $summary['credit_applied_out'] = 0.0;

        $invoiceUnits = $directReceipts = [];
        foreach ($financeRows as $row) {
            if (strtolower((string) ($row['transaction_type'] ?? '')) === 'invoice' && (int) ($row['id'] ?? 0) > 0) {
                $invoiceUnits[(int) $row['id']] = ProviderCurrencySummary::currency($row['booked_currency'] ?? null);
            } elseif (($row['transaction_type'] ?? '') === 'payment' && isset($row['id'])) {
                $directReceipts[(int) $row['id']] = true;
            }
        }
        $mismatchedFinanceIds = [];
        $unverifiedPaymentFinanceIds = [];
        $cashEntries = [];
        $adjustmentEntries = [];
        $paidEntries = [];
        $refundedEntries = [];
        foreach ($paymentRows as &$row) {
            $type = strtolower(trim((string) ($row['type'] ?? '')));
            $rawAmount = $row['amount'] ?? null;
            $validAmount = is_numeric($rawAmount) && is_finite((float) $rawAmount) ? max(0, (float) $rawAmount) : null;
            $unit = ProviderCurrencySummary::currency($row['booked_unit'] ?? null);
            $financeId = (int) ($row['finance_id'] ?? 0);
            $tenderUnit = ProviderCurrencySummary::currency($row['currency'] ?? null);
            $fxUnverified = false;
            if ($tenderUnit !== 'UNKNOWN' && $unit !== 'UNKNOWN' && $tenderUnit !== $unit) {
                $origAmt = is_numeric($row['amount_original'] ?? null) && is_finite((float) $row['amount_original']) ? (float) $row['amount_original'] : null;
                $fxRate = is_numeric($row['exchange_rate'] ?? null) && is_finite((float) $row['exchange_rate']) ? (float) $row['exchange_rate'] : null;
                if ($origAmt === null || $origAmt <= 0 || $fxRate === null || $fxRate <= 0 || $validAmount === null
                    || !FinanceSettlementService::withinRoundingTolerance($origAmt, $fxRate, $validAmount)) {
                    $fxUnverified = true;
                    $row['fx_unverified'] = true;
                    if ($financeId > 0) {
                        $mismatchedFinanceIds[$financeId] = $financeId;
                    }
                }
            }
            if ($financeId > 0 && isset($invoiceUnits[$financeId])) {
                if ($unit === 'UNKNOWN' || $invoiceUnits[$financeId] === 'UNKNOWN') {
                    $unverifiedPaymentFinanceIds[$financeId] = $financeId;
                } elseif ($unit !== $invoiceUnits[$financeId]) {
                    $mismatchedFinanceIds[$financeId] = $financeId;
                }
            }
            if ($validAmount === null && $financeId > 0) {
                $unverifiedPaymentFinanceIds[$financeId] = $financeId;
            }
            $entry = [
                'value' => $fxUnverified ? null : $validAmount,
                'unit' => $fxUnverified ? 'UNKNOWN' : $unit,
                'invoice_id' => isset($invoiceUnits[$financeId]) ? $financeId : null,
            ];
            // A direct receipt is itself the collection. Preserve anomalous children as evidence only.
            if (isset($directReceipts[$financeId]) && in_array($type, ['payment', 'adjustment'], true)) {
                continue;
            }
            if ($type === 'payment') {
                $cashEntries[] = $entry;
                $paidEntries[] = $entry;
            } elseif ($type === 'adjustment') {
                $adjustmentEntries[] = $entry;
                $paidEntries[] = $entry;
            } elseif (in_array($type, ['refund', 'void'], true)) {
                $refundedEntries[] = $entry;
            } else {
                // Unknown or blank finance_payments.type must fail closed, never be dropped or guessed.
                if ($financeId > 0) {
                    $unverifiedPaymentFinanceIds[$financeId] = $financeId;
                }
                $paidEntries[] = ['value' => null, 'unit' => $unit, 'invoice_id' => $entry['invoice_id']];
            }
        }
        unset($row);

        $chargedEntries = [];
        $balanceDueEntries = [];
        $appliedEntries = [];
        $unappliedEntries = [];
        $hasAmbiguousReversal = false;
        $creditEntries = ['credited' => [], 'patient_credit' => [], 'credit_applied_in' => [], 'credit_applied_out' => []];
        $hasPositiveInvoiceBalance = false;
        $hasUnverifiedInvoiceBalance = false;
        $hasUnverifiedInvoiceTotal = false;
        $hasPositiveInvoiceTotal = false;
        foreach ($financeRows as $row) {
            $type = strtolower(trim((string) ($row['transaction_type'] ?? '')));
            $unit = ProviderCurrencySummary::currency($row['booked_currency'] ?? null);
            $amount = self::financeTotal($row, true);
            if ($type === 'invoice') {
                $fid = (int) ($row['id'] ?? 0);
                $chargedEntries[] = ['value' => $amount, 'unit' => $unit];
                if ($amount === null) {
                    $hasUnverifiedInvoiceTotal = true;
                } elseif ($amount > 0.009) {
                    $hasPositiveInvoiceTotal = true;
                }
                $pos = $row['correction_position'] ?? [];
                foreach ([
                    'credited' => 'credited_base',
                    'patient_credit' => 'patient_credit_base',
                    'credit_applied_in' => 'incoming_base',
                    'credit_applied_out' => 'outgoing_base',
                ] as $bucket => $posKey) {
                    $val = (float) ($pos[$posKey] ?? 0);
                    if ($val != 0.0) {
                        $creditEntries[$bucket][] = ['value' => $val, 'unit' => $unit];
                    }
                }
                if (($row['payment_status'] ?? '') !== 'cancelled') {
                    $rawDue = $row['balance_due'] ?? null;
                    $numericDue = is_numeric($rawDue) && is_finite((float) $rawDue) ? max(0, (float) $rawDue) : null;
                    if ($numericDue !== null && $numericDue > 0.009) {
                        $hasPositiveInvoiceBalance = true;
                    }
                    if ($numericDue === null || isset($mismatchedFinanceIds[$fid])) {
                        $hasUnverifiedInvoiceBalance = true;
                    }
                    $due = isset($mismatchedFinanceIds[$fid]) || isset($unverifiedPaymentFinanceIds[$fid]) ? null : $numericDue;
                    $balanceDueEntries[] = ['value' => $due, 'unit' => $unit];
                }
            } elseif ($type === 'payment') {
                // An unlinked receipt has no proven allocation. Use only the existing linked projection.
                $receipt = $row['standalone_receipt'] ?? null;
                $ambiguous = !empty($row['standalone_receipt_ambiguous']);
                if ($receipt !== null || $ambiguous) {
                    $status = StandaloneReceiptProjection::status($row, $unit);
                    $hasAmbiguousReversal = $hasAmbiguousReversal || $status['unknown'];
                    $verified = !$status['unknown'] && $unit !== 'UNKNOWN'
                        && isset($receipt['allocated_base'], $receipt['available_base'])
                        && InvoiceCorrectionMoney::cents($receipt['allocated_base']) + InvoiceCorrectionMoney::cents($receipt['available_base'])
                            === InvoiceCorrectionMoney::cents($status['net_base']);
                    $appliedEntries[] = ['value' => $verified ? $receipt['allocated_base'] : null, 'unit' => $unit];
                    $unappliedEntries[] = ['value' => $verified ? $receipt['available_base'] : null, 'unit' => $unit];
                }
                $entry = ['value' => $amount, 'unit' => $unit];
                $cashEntries[] = $entry;
                $paidEntries[] = $entry;
            } elseif ($type === 'adjustment') {
                $entry = ['value' => $amount, 'unit' => $unit];
                $adjustmentEntries[] = $entry;
                $paidEntries[] = $entry;
            } elseif ($type === 'refund') {
                $refundedEntries[] = ['value' => $amount, 'unit' => $unit];
            }
        }

        $inventoryEntries = [];
        foreach ($inventoryUsageRows as $row) {
            $rawCost = $row['total_cost'] ?? null;
            $inventoryEntries[] = [
                'value' => is_numeric($rawCost) && is_finite((float) $rawCost) ? max(0, (float) $rawCost) : null,
                'unit' => ProviderCurrencySummary::currency($row['cost_unit'] ?? null),
            ];
        }

        $netSettledEntries = $paidEntries;
        foreach ($refundedEntries as $reversal) {
            $reversal['value'] = $reversal['value'] === null ? null : -$reversal['value'];
            $netSettledEntries[] = $reversal;
        }

        // Reuse the signed ledger entries. Refunds on standalone receipts do not reverse invoice payments.
        $directEntries = [];
        if ($appliedEntries || $creditEntries['credit_applied_in']) {
            foreach ($netSettledEntries as $entry) {
                if (!isset($entry['invoice_id'])) {
                    continue;
                }
                if (isset($mismatchedFinanceIds[$entry['invoice_id']]) || isset($unverifiedPaymentFinanceIds[$entry['invoice_id']])) {
                    $entry['value'] = null;
                }
                $directEntries[] = $entry;
            }
        }
        $hasCurrencyMismatch = $mismatchedFinanceIds !== [];
        foreach ([
            'charged' => $chargedEntries,
            'cash_received' => $cashEntries,
            'direct_settlement' => $directEntries,
            'receipt_applied' => $appliedEntries,
            'receipt_unapplied' => $unappliedEntries,
            'noncash_adjustments' => $adjustmentEntries,
            'gross_settled' => $paidEntries,
            'paid' => $paidEntries,
            'refunded' => $refundedEntries,
            'net_settled' => $netSettledEntries,
            'balance_due' => $balanceDueEntries,
            'credited' => $creditEntries['credited'],
            'patient_credit' => $creditEntries['patient_credit'],
            'credit_applied_in' => $creditEntries['credit_applied_in'],
            'credit_applied_out' => $creditEntries['credit_applied_out'],
            'inventory_cost' => $inventoryEntries,
        ] as $key => $entries) {
            $total = FinanceDocumentSummary::nativeTotals($entries, 'value', 'unit');
            $summary[$key] = $total['amount'];
            $summary[$key . '_display'] = $total['display'];
            if ($entries !== [] && $total['amount'] === null) {
                if ($this->singleKnownUnit($entries) === null) {
                    $hasCurrencyMismatch = true;
                }
                // A missing amount does not by itself establish conflicting units.
                $unknownHistory = in_array($key, ['receipt_applied', 'receipt_unapplied'], true)
                    || ($unverifiedPaymentFinanceIds && !in_array($key, ['charged', 'inventory_cost'], true))
                    || ($key === 'balance_due' && !$mismatchedFinanceIds);
                if ($unknownHistory && in_array(null, array_column($entries, 'value'), true)) {
                    $summary[$key . '_display'] = lang('Finance.historicalBalanceUnavailable');
                }
            }
        }

        // Preserve the recorded events and independent currency checks. Only reconciled reversals establish net receipts.
        if ($hasAmbiguousReversal) {
            $summary['refunded'] = $summary['net_settled'] = null;
            $summary['refunded_display'] = $summary['net_settled_display'] = lang('Finance.historicalBalanceUnavailable');
        }

        $chargedUnit = $chargedEntries ? $this->singleKnownUnit($chargedEntries) : null;
        $creditedUnit = $creditEntries['credited'] ? $this->singleKnownUnit($creditEntries['credited']) : null;
        if ($summary['charged'] === null || $summary['credited'] === null
            || ($chargedEntries && $chargedUnit === null)
            || ($creditEntries['credited'] && $creditedUnit === null)
            || ($chargedUnit !== null && $creditedUnit !== null && $chargedUnit !== $creditedUnit)) {
            $summary['net_charged'] = null;
            $summary['net_charged_display'] = lang('Finance.providerCurrencyUnavailable');
        } else {
            $net = round((float) $summary['charged'] - (float) $summary['credited'], 2);
            $netUnit = $chargedUnit ?? $creditedUnit;
            $summary['net_charged'] = $net;
            $summary['net_charged_display'] = $netUnit !== null ? ProviderCurrencySummary::native($net, $netUnit) : '—';
        }
        $summary['currency_mismatch'] = $hasCurrencyMismatch;
        $summary['mismatched_finance_ids'] = array_values($mismatchedFinanceIds);
        $summary['unverified_finance_ids'] = array_values(array_unique(array_merge(
            array_values($mismatchedFinanceIds),
            array_values($unverifiedPaymentFinanceIds)
        )));
        $summary['has_positive_invoice_balance'] = $hasPositiveInvoiceBalance;
        $summary['has_unverified_invoice_balance'] = $hasUnverifiedInvoiceBalance || $unverifiedPaymentFinanceIds !== [];
        $summary['has_unverified_invoice_total'] = $hasUnverifiedInvoiceTotal;
        $summary['has_positive_invoice_total'] = $hasPositiveInvoiceTotal;
        $summary['invoice_currency_mismatch'] = $mismatchedFinanceIds !== [] || $hasUnverifiedInvoiceBalance || $hasUnverifiedInvoiceTotal;

        $providerSummary = ProviderCurrencySummary::summarize($payoutRows);
        foreach (['provider_share', 'provider_paid', 'provider_remaining'] as $key) { $summary[$key] = $providerSummary[$key]; }
        $summary['provider_currency_summary'] = $providerSummary;

        return [
            'context' => $context,
            'summary' => $summary,
            'charge_lines' => $chargeLineRows,
            'finance_rows' => $financeRows,
            'payment_rows' => $paymentRows,
            'provider_payouts' => $payoutRows,
            'inventory_usage_rows' => $inventoryUsageRows,
            'has_records' => $chargeLineRows !== [] || $financeRows !== [] || $paymentRows !== [] || $payoutRows !== [] || $inventoryUsageRows !== [],
        ];
    }

    private function ids(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function uniqueRowsById(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $unique[$id] = $row;
        }

        return array_values($unique);
    }

    private function singleKnownUnit(array $entries): ?string
    {
        $units = [];
        foreach ($entries as $entry) {
            $unit = ProviderCurrencySummary::currency($entry['unit'] ?? null);
            if ($unit === 'UNKNOWN') {
                return null;
            }
            $units[$unit] = true;
        }
        return count($units) === 1 ? (string) array_key_first($units) : null;
    }

    /** Gross includes price increases. The summary subtracts credits separately. */
    public static function financeTotal(array $row, bool $gross = false): ?float
    {
        $current = $row['correction_position'][$gross ? 'gross' : 'corrected_charge'] ?? null;
        if ($current !== null) return is_numeric($current) ? (float)$current : null;
        if (array_key_exists('total_amount', $row) && $row['total_amount'] !== null && $row['total_amount'] !== '') {
            return is_numeric($row['total_amount']) && is_finite((float) $row['total_amount'])
                ? max(0, (float) $row['total_amount'])
                : null;
        }
        if (!array_key_exists('amount', $row) || $row['amount'] === null || $row['amount'] === ''
            || !is_numeric($row['amount']) || !is_finite((float) $row['amount'])) {
            return null;
        }
        $discount = $row['discount_amount'] ?? 0;
        $tax = $row['tax_amount'] ?? 0;
        if (!is_numeric($discount) || !is_finite((float) $discount) || !is_numeric($tax) || !is_finite((float) $tax)) {
            return null;
        }

        return max(0, (float) $row['amount'] - (float) $discount + (float) $tax);
    }
}
