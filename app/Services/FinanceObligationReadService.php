<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Dated balance reads over the existing document and settlement records. */
final class FinanceObligationReadService
{
    // Apply before aggregation and pagination, including null-category legacy bills.
    public const NON_SALARY = "LOWER(TRIM(COALESCE(f.expense_category,''))) <> 'salaries'";

    public const NON_SALARY_POSITION = "LOWER(TRIM(COALESCE(positions.expense_category,''))) <> 'salaries'";

    private const BUCKETS = [
        'current' => 'days <= 0',
        'days_1_30' => 'days BETWEEN 1 AND 30',
        'days_31_60' => 'days BETWEEN 31 AND 60',
        'days_61_90' => 'days BETWEEN 61 AND 90',
        'days_91_plus' => 'days > 90',
    ];

    public function __construct(private BaseConnection $db)
    {
    }

    private function table(string $name): string
    {
        return $this->db->escapeIdentifiers($this->db->prefixTable($name));
    }

    private function payableProjection(int $clinic, string $date, bool $current = false, array $ids = []): string
    {
        $finances = $this->table('finances');
        $payments = $this->table('finance_payments');
        $audit = $this->table('activity_logs');
        $keys = implode(',', array_map('intval', $ids));
        $paymentFilter = $ids ? " AND finance_id IN ({$keys})" : '';
        if ($current) {
            $documentFilter = $ids ? " AND d.id IN ({$keys})" : '';
            $datedTerms = "SELECT d.*, 0 audit_unknown FROM {$finances} d
                WHERE d.clinic_id={$clinic} AND d.transaction_type='expense'{$documentFilter}";
        } else {
            $known = FinanceHistoryAudit::hasSnapshot('a', 'before');
            $fields = ['supplier_id', 'counterparty_name', 'expense_category', 'due_date', 'transaction_date',
                'created_at', 'updated_at', 'payment_status', 'paid_date', 'amount_paid', 'amount',
                'total_amount', 'discount_amount', 'tax_amount', 'source_entity_type'];
            $terms = [];
            foreach ($fields as $field) {
                $before = FinanceHistoryAudit::value('a', 'before', $field);
                // Keep arithmetic and SUM operations in decimal units.
                if (in_array($field, ['amount_paid', 'amount', 'total_amount', 'discount_amount', 'tax_amount'], true)) {
                    $before = "CAST({$before} AS DECIMAL(18,2))";
                }
                $terms[] = "IF({$known}, {$before}, d.{$field}) {$field}";
            }
            $terms = implode(', ', $terms);
            $datedTerms = "SELECT d.id, d.transaction_id, {$terms}, (a.id IS NOT NULL AND NOT {$known}) audit_unknown
                FROM {$finances} d
                LEFT JOIN {$audit} a ON a.id=(
                    SELECT history.id FROM {$audit} history
                    WHERE history.clinic_id=d.clinic_id AND history.entity_type='finance'
                        AND history.entity_id=d.id AND history.action='update'
                        AND history.created_at>CONCAT({$date}, ' 23:59:59')
                    ORDER BY history.created_at, history.id LIMIT 1
                )
                WHERE d.clinic_id={$clinic} AND d.transaction_type='expense'";
        }
        $gross = 'COALESCE(f.total_amount, f.amount - COALESCE(f.discount_amount,0) + COALESCE(f.tax_amount,0))';
        $legacyPaid = "CASE WHEN p.n IS NULL AND f.paid_date <= {$date}
                            THEN COALESCE(f.amount_paid,0) ELSE 0 END";
        $settled = "COALESCE(p.settled,0) + {$legacyPaid}";
        $currency = new FinanceBookedCurrency($this->db);
        $bookedCurrency = $currency->document($clinic, 'f.id', 'f.created_at');
        $currencyGap = $currency->paymentGap($clinic, $date);
        return "SELECT f.id, f.transaction_id, f.supplier_id, f.counterparty_name, f.expense_category,
                    f.due_date, f.transaction_date, f.created_at, f.updated_at, f.payment_status, f.amount_paid, p.n receipt_count,
                    {$bookedCurrency} booked_currency,
                    {$gross} gross, ({$settled}) settled_total, p.last_activity, GREATEST(0, {$gross} - ({$settled})) remaining,
                    (f.audit_unknown OR {$currencyGap} OR COALESCE(p.invalid,0)>0 OR {$gross} IS NULL OR {$gross}<0 OR ({$settled})<0 OR ({$settled})>{$gross}
                        OR (p.n IS NULL AND {$gross}>0 AND (
                            (COALESCE(f.amount_paid,0)>0 AND f.paid_date IS NULL)
                            OR (COALESCE(f.payment_status,'') IN ('paid','partial') AND COALESCE(f.amount_paid,0)=0)
                        ))) invalid
                FROM ({$datedTerms}) f
                LEFT JOIN (
                    SELECT finance_id, COUNT(*) n, MAX(CASE WHEN payment_date <= {$date} THEN payment_date END) last_activity,
                        SUM(CASE WHEN payment_date <= {$date} THEN
                            CASE WHEN type IN ('payment','adjustment') THEN amount
                                 WHEN type IN ('refund','void') THEN -amount ELSE 0 END
                            ELSE 0 END) settled,
                        SUM(payment_date IS NULL OR (payment_date <= {$date} AND
                            (amount IS NULL OR amount < 0 OR type IS NULL OR type NOT IN ('payment','adjustment','refund','void')))) invalid
                    FROM {$payments} WHERE clinic_id={$clinic}{$paymentFilter} GROUP BY finance_id
                ) p ON p.finance_id=f.id
                WHERE COALESCE(f.transaction_date, DATE(f.created_at)) <= {$date}
                    AND COALESCE(f.source_entity_type, '') <> 'inventory_usage'";
    }

    public function projection(int $clinic, string $asOf, bool $receivable): string
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $asOf);
        if ($clinic <= 0 || !$day || $day->format('Y-m-d') !== $asOf) {
            throw new \DomainException('Invalid obligation report scope.');
        }
        $date = $this->db->escape($asOf);
        $sql = $receivable
            ? (new InvoiceCorrectionReadService($this->db))->datedReceivableProjection($clinic, $asOf)
            : $this->payableProjection($clinic, $date);
        return $this->withHistory($sql, $asOf);
    }

    /** Bound the all-history statement projection to invoices already shown in one patient file. */
    public function patientPositions(int $clinic, int $patient, ?array $ids = null): array
    {
        if ($clinic <= 0 || $patient <= 0 || $ids === []) return [];
        $projection = new InvoiceCorrectionReadService($this->db);
        $positions = [];
        foreach ($ids === null ? [[]] : array_chunk($ids, 500) as $batch) {
            $sql = $this->withHistory($projection->datedReceivableProjection($clinic, '9999-12-31', $batch, $patient), '9999-12-31');
            $rows = $this->db->query("SELECT id, patient_id, payment_status, all_payment_count, history_unknown, booked_currency currency,
                invalid, gross, cached_paid, cached_balance, payment_count, cash, outgoing, patient_credit,
                ledger_settled, credits, increases, gross - credits AS corrected_charge,
                CASE WHEN payment_status='cancelled' THEN 0 ELSE remaining END remaining
                FROM ({$sql}) p WHERE patient_id=?", [$patient])->getResultArray();
            $positions += array_column($rows, null, 'id');
        }
        return $positions;
    }

    /** Called only inside the statement's repeatable-read snapshot. */
    public function statementPayables(int $clinic, string $asOf, string $kind, int|string $account): array
    {
        if ($clinic > 0 && $asOf === '9999-12-31' && $this->db->transDepth > 0) {
            // Prove the absence of subsequent edits once instead of searching
            // for the earliest later audit record separately for every bill.
            $changes = $this->db->table('activity_logs')->select('id')
                ->where('clinic_id', $clinic)->where('entity_type', 'finance')
                ->whereIn('action', ['update', 'delete'])->where('created_at >', $asOf . ' 23:59:59')
                ->limit(1)->get()->getRowArray();
            if (!$changes) {
                $sql = $this->payableProjection($clinic, $this->db->escape($asOf), true);
                return [$this->withHistory($sql, $asOf), false];
            }
        }
        return [$this->projection($clinic, $asOf, false),
            $kind !== 'employee' && $this->missingPayableHistory($clinic, $asOf, $kind, $account) > 0];
    }

    private function withHistory(string $sql, string $asOf): string
    {
        $date = $this->db->escape($asOf);
        $cutoff = $this->db->escape($asOf . ' 23:59:59');
        $due = 'COALESCE(due_date, transaction_date, DATE(created_at))';
        return "SELECT q.*, {$due} effective_due, DATEDIFF({$date}, {$due}) days,
                    CASE WHEN payment_status='cancelled'
                        THEN updated_at IS NULL OR updated_at>{$cutoff}
                        ELSE COALESCE(invalid,1) END history_unknown
                FROM ({$sql}) q";
    }

    /** Current action eligibility is separate from dated reporting and legacy display. */
    public function payableActions(int $clinic, array $ids, bool $allowSalary = true): array
    {
        $actions = [];
        if (!$ids) {
            return $actions;
        }
        foreach (array_chunk($ids, 500) as $batch) {
            $positions = $this->payableProjection($clinic, "'9999-12-31'", true, $batch);
            $scope = $allowSalary ? '' : ' WHERE ' . self::NON_SALARY;
            $rows = $this->db->query("SELECT id, 'expense' AS transaction_type, created_at, payment_status, amount_paid, receipt_count, invalid, remaining
                FROM ({$positions}) f{$scope}")->getResultArray();
            $compatible = (new FinanceBookedCurrency($this->db))->compatibleActions(
                $clinic, $rows, (string) settings()->get('currency', 'ILS')
            );
            foreach ($rows as $row) {
                $actions[$row['id']] = !empty($compatible[$row['id']]) && !$row['invalid'] && $row['payment_status'] !== 'cancelled'
                    && $row['remaining'] > 0 && ($row['receipt_count'] || FinanceSettlementService::openWithoutReceipts($row));
            }
        }
        return $actions;
    }

    /** The SQL projection excludes noncash adjustments and counts reversals once. */
    public static function reversiblePayments(array $position, array $entries): array
    {
        if (($position['history_unknown'] ?? true) || (int) ($position['payment_count'] ?? -1) !== count($entries)) {
            return [];
        }
        try {
            $cash = InvoiceCorrectionMoney::nonNegative($position['cash'] ?? null);
            $outgoing = InvoiceCorrectionMoney::nonNegative($position['outgoing'] ?? null);
        } catch (\DomainException) {
            return [];
        }
        return \App\Models\FinancePaymentModel::reversibleReceipts($entries, ($cash - $outgoing) / 100);
    }

    /** Only the visible daily page. A receipt can have later reversals outside this day. */
    public function invoiceReceiptActions(int $clinic, array $rows, string $unit, int $actor = 0): array
    {
        $targets = [];
        foreach ($rows as $row) {
            if ($row['event_source'] === 'invoice_settlement' && $row['group'] === 'gross') {
                $targets[(int) $row['finance_id']][(int) $row['id']] = true;
            }
        }
        if (!$targets || $clinic <= 0) return [];

        $ids = array_keys($targets);
        $sql = (new InvoiceCorrectionReadService($this->db))->datedReceivableProjection($clinic, '9999-12-31', $ids);
        $history = $this->withHistory($sql, '9999-12-31');
        $parents = $this->db->query("SELECT id, patient_id, payment_status, created_at, booked_currency,
            cash, outgoing, payment_count, history_unknown FROM ({$history}) p")->getResultArray();
        $payments = [];
        foreach ((new MoneyTrailService($this->db))->paymentRows($clinic, $ids) as $row) {
            $payments[(int) $row['finance_id']][] = $row;
        }
        $compatible = (new FinanceBookedCurrency($this->db))->compatibleActions($clinic, $parents, $unit, $payments);
        $actions = [];
        foreach ($parents as $parent) {
            $id = (int) $parent['id'];
            $entries = $payments[$id] ?? [];
            $available = self::reversiblePayments($parent, $entries);
            foreach ($entries as $payment) {
                $receipt = (int) $payment['id'];
                if (!isset($targets[$id][$receipt]) || $payment['type'] !== 'payment') continue;
                $issue = \App\Models\FinancePaymentModel::reversalEvidenceIssue(
                    $payment, array_key_exists('currency', $payment) && array_key_exists('amount_original', $payment)
                        && array_key_exists('exchange_rate', $payment),
                    FinanceTransferService::SUPPORTED_CURRENCIES, null, (string) $parent['booked_currency'], !empty($compatible[$id])
                );
                $reason = match (true) {
                    $parent['payment_status'] === 'cancelled' => 'ReceiptLink.reasonCancelled',
                    $parent['history_unknown'] || empty($parent['patient_id'])
                        || (int) $parent['payment_count'] !== count($entries) => 'ReceiptLink.invoiceBalanceUnavailableReason',
                    $issue === 'bookingConflict' => 'Finance.bookingConflict',
                    $issue !== null => 'ReceiptLink.' . $issue,
                    !isset($available[$receipt]) => 'ReceiptLink.reasonAlreadyReversedOrUnavailable',
                    default => null,
                };
                $actions[$receipt] = ['can_correct' => $reason === null, 'reason' => $reason];
            }
        }
        $voidable = $actor > 0 ? ReceiptReplacement::voidablePayments($this->db, $clinic, $actor,
            array_merge([], ...array_values($payments)), array_filter($actions, static fn($row) => $row['can_correct'])) : [];
        foreach ($actions as $receipt => $action) {
            $actions[$receipt]['can_void'] = isset($voidable[$receipt]);
        }
        return $actions;
    }

    /** Batched verified invoice collection eligibility matching patient/detail. */
    public function invoiceActions(int $clinic, array $invoices, string $baseCurrency, string $today): array
    {
        $actions = [];
        if ($clinic <= 0 || !$invoices) {
            return $actions;
        }
        $byId = [];
        foreach ($invoices as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && ($row['transaction_type'] ?? '') === 'invoice') {
                $byId[$id] = $row;
                $actions[$id] = false;
            }
        }
        $byId = array_filter($byId, static fn(array $row): bool =>
            ($row['payment_status'] ?? '') !== 'cancelled' && !FinanceWebMoney::conflictingInvoiceTotal($row)
        );
        if (!$byId) {
            return $actions;
        }
        $projection = new InvoiceCorrectionReadService($this->db);
        $positions = [];
        foreach (array_chunk(array_keys($byId), 500) as $batch) {
            // The same projection counts all children independently of the dated ones.
            $sql = $this->withHistory($projection->datedReceivableProjection($clinic, '9999-12-31', $batch), '9999-12-31');
            $posRows = $this->db->query(
                "SELECT id, history_unknown, booked_currency currency, payment_count, all_payment_count, ledger_settled,
                    CASE WHEN payment_status='cancelled' THEN 0 ELSE remaining END remaining
                 FROM ({$sql}) p"
            )->getResultArray();
            foreach ($posRows as $pr) {
                $positions[(int) $pr['id']] = $pr;
            }
        }
        foreach ($byId as $id => $row) {
            $position = $positions[$id] ?? null;
            $unit = (string) ($position['currency'] ?? $row['booked_currency'] ?? 'UNKNOWN');
            $evaluated = FinanceDocumentSummary::invoicePosition(
                $row,
                $position,
                (int) ($position['all_payment_count'] ?? -1),
                $unit,
                $baseCurrency,
                $today
            );
            $actions[$id] = !empty($evaluated['eligible']);
        }
        return $actions;
    }

    /** All posted bills, using the same cutoff as statement settlement actions. */
    public function currentSupplierBills(int $clinic): string
    {
        if ($clinic <= 0) {
            throw new \DomainException('Invalid obligation report scope.');
        }
        // No audit timestamp can follow this cutoff. Using current terms keeps
        // supplier_id numeric so the grouped directory join can use a key.
        $asOf = '9999-12-31';
        $positions = $this->withHistory(
            $this->payableProjection($clinic, $this->db->escape($asOf), true),
            $asOf
        );
        $base = $this->db->escape(ProviderCurrencySummary::currency(settings()->get('currency', 'ILS')));
        return "SELECT p.*, (history_unknown OR NOT (booked_currency <=> {$base})) unavailable,
                    CASE WHEN payment_status='cancelled' THEN 0
                         WHEN history_unknown OR (remaining>0 AND NOT (booked_currency <=> {$base})) THEN NULL
                         ELSE remaining END open_balance
            FROM ({$positions}) p WHERE supplier_id IS NOT NULL";
    }

    public function missingPayableHistory(int $clinic, string $asOf, ?string $kind = null, int|string|null $account = null): int
    {
        // A legacy edit without prior terms can move a document out of the window
        // or to an entirely different account. Detect it independently of both filters.
        $known = FinanceHistoryAudit::hasSnapshot('a', 'before');
        $edits = $this->db->table('activity_logs a')
            ->join('finances f', 'f.clinic_id=a.clinic_id AND f.id=a.entity_id', 'inner')
            ->where('a.clinic_id', $clinic)->where('a.entity_type', 'finance')->where('a.action', 'update')
            ->where('a.created_at >', $asOf . ' 23:59:59')
            ->where('f.transaction_type', 'expense')->where("COALESCE(f.source_entity_type, '') <> 'inventory_usage'", null, false)
            ->where("NOT {$known}", null, false)->distinct()->select('a.entity_id')->get()->getResultArray();
        $rows = $this->db->table('activity_logs')->select('metadata')
            ->where('clinic_id', $clinic)->where('entity_type', 'finance')->where('action', 'delete')
            ->where('created_at >', $asOf . ' 23:59:59')->get()->getResultArray();
        $unknown = count($edits);
        foreach ($rows as $row) {
            $before = json_decode($row['metadata'] ?? '', true)['finance_before'] ?? [];
            if (!empty($before['transaction_type']) && $before['transaction_type'] !== 'expense') {
                continue;
            }
            $date = $before['transaction_date'] ?? substr($before['created_at'] ?? '', 0, 10);
            if (($date !== '' && $date > $asOf) || ($before['source_entity_type'] ?? '') === 'inventory_usage') {
                continue;
            }
            if ($before && ($kind === 'supplier' && (int) ($before['supplier_id'] ?? 0) !== $account
                || $kind === 'salary' && (strtolower(trim((string) ($before['expense_category'] ?? ''))) !== 'salaries'
                    || !empty($before['supplier_id']) || ($before['counterparty_name'] ?? '') !== $account))) {
                continue;
            }
            $unknown++;
        }
        return $unknown;
    }

    private function issuedSince(string $from, string $asOf): string
    {
        if (!ClinicSchedulingSettings::validDate($from) || $from > $asOf) {
            throw new \InvalidArgumentException('Invalid invoice period.');
        }
        return 'COALESCE(transaction_date, DATE(created_at)) >= ' . $this->db->escape($from);
    }

    /** Same corrected closing projection as billed, including fully settled invoices. */
    public function billedInvoices(int $clinic, string $from, string $asOf, int $limit, int $offset): array
    {
        $sql = $this->projection($clinic, $asOf, true);
        $issued = $this->issuedSince($from, $asOf);
        return $this->db->query("SELECT id, transaction_id, COALESCE(transaction_date, DATE(created_at)) issued_on,
                booked_currency, CASE WHEN history_unknown=0 AND payment_status IS NOT NULL THEN gross-credits END billed
            FROM ({$sql}) balances WHERE {$issued} AND (history_unknown OR COALESCE(payment_status,'')<>'cancelled')
            ORDER BY issued_on DESC, id DESC LIMIT {$limit} OFFSET {$offset}")->getResultArray();
    }

    public function summary(int $clinic, string $asOf, bool $receivable, ?string $billedFrom = null): array
    {
        $sql = $this->projection($clinic, $asOf, $receivable);
        $base = $this->db->escape(ProviderCurrencySummary::currency(settings()->get('currency', 'ILS')));
        $countKey = $receivable ? 'invoice_count' : 'expense_count';
        $open = "history_unknown=0 AND COALESCE(payment_status,'')<>'cancelled' AND remaining>0";
        $columns = [
            "COALESCE(SUM(history_unknown OR (remaining>0 AND NOT (booked_currency <=> {$base}))),0) unknown_count",
            "COALESCE(SUM({$open}),0) {$countKey}",
            "COALESCE(SUM({$open} AND days>0),0) overdue_count",
            "COALESCE(SUM(CASE WHEN {$open} AND days>0 THEN remaining ELSE 0 END),0) overdue_balance",
            "COALESCE(SUM(CASE WHEN {$open} THEN remaining ELSE 0 END),0) total_balance_due",
        ];
        // Count invoices issued in this period at their price on the closing date, even if fully paid.
        if ($receivable && $billedFrom !== null) {
            $issued = $this->issuedSince($billedFrom, $asOf);
            $columns[] = "COALESCE(SUM(CASE WHEN {$issued} AND payment_status<>'cancelled' THEN gross-credits ELSE 0 END),0) billed";
            $columns[] = "COALESCE(SUM({$issued} AND (payment_status IS NULL OR history_unknown OR (payment_status<>'cancelled' AND NOT (booked_currency <=> {$base})))),0) billing_gaps";
        }
        foreach (self::BUCKETS as $name => $condition) {
            $columns[] = "COALESCE(SUM(CASE WHEN {$open} AND {$condition} THEN remaining ELSE 0 END),0) {$name}";
        }
        // The maximum LIMIT prevents MariaDB from merging this projection, so buckets reuse computed balances.
        $billing = $receivable && $billedFrom !== null ? ', transaction_date, created_at, gross, credits' : '';
        $currency = 'booked_currency';
        if ($receivable) {
            $needed = $billedFrom === null ? 'remaining>0' : "remaining>0 OR {$issued}";
            $currency = "CASE WHEN {$needed} THEN booked_currency END AS booked_currency";
        }
        $sql = "SELECT history_unknown, payment_status, remaining, {$currency}, days{$billing}
                FROM ({$sql}) positions LIMIT 18446744073709551615";
        $row = $this->db->query('SELECT ' . implode(', ', $columns) . " FROM ({$sql}) balances")->getRowArray();
        if (isset($row['billing_gaps'])) {
            $row['billed'] = $row['billing_gaps'] ? null : (float)$row['billed'];
            unset($row['billing_gaps']);
        }
        $row['as_of_date'] = $asOf;
        $row['unknown_count'] = (int) $row['unknown_count']
            + ($receivable ? 0 : $this->missingPayableHistory($clinic, $asOf));
        $row[$countKey] = (int) $row[$countKey];
        $row['overdue_count'] = (int) $row['overdue_count'];
        foreach (array_keys(self::BUCKETS + ['total_balance_due' => '', 'overdue_balance' => '']) as $key) {
            $row[$key] = $row['unknown_count'] > 0 ? null : (float) $row[$key];
        }
        return $row;
    }

    public function patientSnapshot(int $clinic, string $asOf, ?int $patient): array
    {
        $sql = $this->projection($clinic, $asOf, true);
        $patients = $this->table('patients');
        $scope = $patient !== null ? 'WHERE a.patient_id=' . $patient : '';
        $base = $this->db->escape(ProviderCurrencySummary::currency(settings()->get('currency', 'ILS')));
        $open = "a.history_unknown=0 AND COALESCE(a.payment_status,'')<>'cancelled' AND a.remaining>0";
        $summary = $this->db->query("SELECT
                COALESCE(SUM(CASE WHEN {$open} THEN a.remaining ELSE 0 END),0) balance_due_total,
                COALESCE(SUM(CASE WHEN {$open} AND a.days>0 THEN a.remaining ELSE 0 END),0) overdue_balance_total,
                COALESCE(SUM({$open}),0) open_invoices,
                COUNT(DISTINCT CASE WHEN {$open} THEN p.id END) patients_with_balance,
                COALESCE(SUM(a.history_unknown OR (a.remaining>0 AND NOT (a.booked_currency <=> {$base}))),0) unknown_count
            FROM ({$sql}) a LEFT JOIN {$patients} p ON p.clinic_id={$clinic} AND p.id=a.patient_id {$scope}")->getRowArray();
        if ((int) $summary['unknown_count'] > 0) {
            $summary['balance_due_total'] = $summary['overdue_balance_total'] = null;
        }
        $selection = $patient !== null ? 'AND a.patient_id=' . $patient : '';
        $rows = $this->db->query("SELECT p.id patient_id, p.patient_id patient_number,
                TRIM(CONCAT_WS(' ',p.first_name,p.last_name)) full_name,
                COUNT(*) open_invoices, SUM(a.remaining) balance_due,
                SUM(CASE WHEN a.days>0 THEN a.remaining ELSE 0 END) overdue_balance,
                GREATEST(0,MAX(a.days)) max_days_past_due
            FROM ({$sql}) a JOIN {$patients} p ON p.clinic_id={$clinic} AND p.id=a.patient_id
            WHERE {$open} AND a.booked_currency={$base} {$selection}
            GROUP BY p.id,p.patient_id,p.first_name,p.last_name
            ORDER BY balance_due DESC,max_days_past_due DESC,p.id LIMIT 8")->getResultArray();
        return ['summary' => $summary, 'top' => $rows];
    }

    public function detail(int $clinic, string $asOf, bool $receivable, int $limit, int $offset = 0): array
    {
        $sql = $this->projection($clinic, $asOf, $receivable);
        $base = $this->db->escape(ProviderCurrencySummary::currency(settings()->get('currency', 'ILS')));
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        if ($receivable) {
            $select = 'a.id, a.patient_id, a.transaction_id, p.first_name, p.last_name, p.patient_id patient_number';
            $join = 'LEFT JOIN ' . $this->table('patients') . " p ON p.clinic_id={$clinic} AND p.id=a.patient_id";
        } else {
            $select = 'a.id, a.transaction_id, a.supplier_id, a.counterparty_name, a.expense_category,
                s.name supplier_name, s.contact_person supplier_contact_person, s.phone supplier_phone, s.email supplier_email';
            $join = 'LEFT JOIN ' . $this->table('suppliers') . " s ON s.clinic_id={$clinic} AND s.id=a.supplier_id";
        }
        // For invoices, skip historical evidence checks on settled balances before pagination.
        $eligible = $receivable
            ? "COALESCE(a.payment_status,'')<>'cancelled' AND CASE WHEN a.remaining>0 THEN a.history_unknown=0 AND a.booked_currency={$base} ELSE 0 END"
            : "a.history_unknown=0 AND COALESCE(a.payment_status,'')<>'cancelled' AND a.remaining>0 AND a.booked_currency={$base}";
        $rows = $this->db->query("SELECT {$select}, a.booked_currency, a.gross total_amount, a.remaining balance_due,
                    a.effective_due due_date, a.transaction_date, a.created_at, a.days,
                    CASE WHEN a.remaining<a.gross THEN 'partial'
                         WHEN a.days>0 THEN 'overdue' ELSE 'pending' END payment_status,
                    a.gross-a.remaining amount_paid
                FROM ({$sql}) a {$join}
                WHERE {$eligible}
                ORDER BY a.effective_due, a.id LIMIT {$limit} OFFSET {$offset}")->getResultArray();
        foreach ($rows as &$row) {
            $days = (int) $row['days'];
            $row['days_past_due'] = max(0, $days);
            $row['aging_bucket'] = match (true) {
                $days <= 0 => 'current',
                $days <= 30 => 'days_1_30',
                $days <= 60 => 'days_31_60',
                $days <= 90 => 'days_61_90',
                default => 'days_91_plus',
            };
            unset($row['days']);
        }
        unset($row);
        return $rows;
    }
}
