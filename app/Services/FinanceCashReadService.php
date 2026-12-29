<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Canonical treasury and external cash events for the Finance and Reports consumers. */
final class FinanceCashReadService
{
    public static function receiptDateSql(string $alias): string
    {
        return "COALESCE({$alias}.paid_date, {$alias}.transaction_date, DATE({$alias}.created_at))";
    }

    private readonly ?string $reportCurrency;

    /** A report spans several reads. Pin its verified unit to this request and clinic only. */
    public function __construct(private BaseConnection $db, private readonly ?int $reportClinic = null,
        private readonly bool $viewSupplierSalaries = true)
    {
        $this->reportCurrency = $reportClinic === null ? null
            : ((new FinanceBookedCurrency($db))->reportingUnit($reportClinic) ?? 'UNKNOWN');
    }

    private function ledgerUnit(int $clinic): string
    {
        if ($this->reportClinic !== null && $clinic !== $this->reportClinic) {
            throw new \LogicException('Report clinic changed.');
        }
        return $this->reportCurrency ?? (new FinanceBookedCurrency($this->db))->reportingUnit($clinic) ?? 'UNKNOWN';
    }

    public const DETAILS = [
        'gross_collections'=>'grossCollections', 'voided_receipts'=>'voidedReceipts',
        'refunds_total'=>'refunds', 'expenses_paid'=>'expensesPaid',
        'provider_paid_cash_total'=>'providerPaidCash', 'net_clinic_cash'=>'netClinicCash',
    ];

    public static function category(array $row): ?string
    {
        if (($row['event_source'] ?? '') === 'liquidity_transfer') return null;
        return match ($row['event_type'] ?? '') {
            'payment' => 'gross_collections',
            'void' => 'voided_receipts',
            'refund' => 'refunds_total',
            'expense', 'vendor_refund', 'supplier_refund' => 'expenses_paid',
            'adjustment', 'transfer_in', 'transfer_out' => null,
            default => ($row['event_source'] ?? '') === 'provider_payout_payment' ? 'provider_paid_cash_total' : null,
        };
    }

    public static function filterEvents(array $rows, string $query, string $direction, string $detail = ''): array
    {
        if ($query === '' && $direction === '' && $detail === '') {
            return $rows;
        }
        return array_values(array_filter($rows, static function (array $row) use ($query, $direction, $detail): bool {
            if ($detail !== '') {
                $category = self::category($row);
                if (!$category || ($detail !== 'net_clinic_cash' && $category !== $detail)) return false;
            }
            if ($direction !== '' && ($row['external_direction'] ?? null) !== $direction) {
                return false;
            }
            if ($query === '') {
                return true;
            }
            $fields = array_intersect_key($row, array_flip([
                'reference', 'patient_label', 'patient_number', 'counterparty',
                'event_type', 'source_label', 'payment_method', 'report_date', 'currency',
                'created_at', 'amount_original', 'signed_amount_base', 'liquidity_account',
            ]));
            $fields[] = lang('Finance.' . match ($row['event_type']) {
                'expense' => 'expenseTransaction',
                'provider_payout_payment' => 'providerPayout',
                'transfer_in' => 'transferIn',
                'transfer_out' => 'transferOut',
                'vendor_refund' => 'vendorRefund',
                default => $row['event_type'],
            });
            if (!empty($row['payment_method'])) {
                $fields[] = lang('Finance.' . $row['payment_method']);
            }
            return mb_stripos(implode(' ', $fields), $query) !== false;
        }));
    }

    public function accountEvents(int $clinicId, string $start, string $end, string $kind, int|string $accountId): array
    {
        $this->validateAccount($kind, $accountId);
        return $this->ledger($clinicId, $start, $end, [$kind, $accountId])['rows'];
    }

    private function validateAccount(string $kind, int|string $accountId): void
    {
        if ($kind === 'salary' ? !is_string($accountId) || trim($accountId) === ''
            : !in_array($kind, ['patient', 'supplier', 'provider', 'employee'], true) || !is_int($accountId) || $accountId <= 0) {
            throw new \DomainException('Invalid cash event account.');
        }
    }

    public function hasUndatedExpenseCash(int $clinicId, ?array $account = null, string $method = ''): bool
    {
        return $this->undatedExpenseAccounts($clinicId, $account, $method) !== [];
    }

    private function legacyExpenses(int $clinicId): \CodeIgniter\Database\BaseBuilder
    {
        $payments = $this->db->escapeIdentifiers($this->db->prefixTable('finance_payments'));
        return $this->db->table('finances f')->where('f.clinic_id', $clinicId)
            ->where('f.transaction_type', 'expense')
            ->where('f.amount_paid >', 0)
            ->where("NOT (BINARY f.source_entity_type <=> BINARY 'inventory_usage')", null, false)
            ->where("NOT EXISTS (SELECT 1 FROM {$payments} p WHERE p.clinic_id=f.clinic_id AND p.finance_id=f.id)", null, false);
    }

    /** Preserve unknown cash dates even when no dated payment falls in this window. */
    public function legacyExpenseTotal(int $clinicId, ?string $start, ?string $end): ?float
    {
        if ($clinicId <= 0) {
            throw new \DomainException('Invalid clinic.');
        }
        $query = $this->legacyExpenses($clinicId);
        $query->groupStart()->where('f.paid_date', null)->orGroupStart()->where('f.paid_date IS NOT NULL', null, false);
        if ($start) {
            $query->where('f.paid_date >=', $start);
        }
        if ($end) {
            $query->where('f.paid_date <=', $end);
        }
        $gross = $this->db->fieldExists('total_amount', 'finances')
            ? 'f.total_amount' : '(f.amount - f.discount_amount + f.tax_amount)';
        $row = $query->groupEnd()->groupEnd()
            ->select("MAX(f.paid_date IS NULL) undated, SUM(LEAST({$gross}, f.amount_paid)) paid", false)
            ->get()->getRowArray();
        return $row['undated'] ? null : (float) $row['paid'];
    }

    private function undatedExpenseAccounts(int $clinicId, ?array $account, string $method): array
    {
        if ($clinicId <= 0 || ($account && !in_array($account[0], ['supplier', 'salary', 'employee'], true))) {
            return [];
        }
        $query = $this->legacyExpenses($clinicId)->where('f.paid_date', null);
        if ($method !== '') {
            $query->where('f.payment_method', $method);
        }
        if (($account[0] ?? null) === 'supplier') {
            if (!$this->viewSupplierSalaries) $query->where(FinanceObligationReadService::NON_SALARY, null, false);
            $query->where('f.supplier_id', $account[1]);
        } elseif (($account[0] ?? null) === 'salary') {
            $query->where("LOWER(TRIM(f.expense_category))='salaries'", null, false)->where('f.supplier_id', null)
                ->where('BINARY f.counterparty_name = BINARY ' . $this->db->escape($account[1]), null, false);
        }
        if (in_array($account[0] ?? null, ['salary', 'employee'], true)) {
            $query->where((new FinanceEmployeePayees($this->db))->scope($clinicId, 'f.id',
                $account[0] === 'employee' ? (int) $account[1] : null), null, false);
        }
        return array_column($query->distinct()->select('f.liquidity_account')->get()->getResultArray(), 'liquidity_account');
    }

    private function sources(int $clinicId, ?string $startDate, string $endDate, ?array $account = null, bool $inflowsOnly = false): array
    {
        if ($clinicId <= 0) {
            throw new \DomainException('Invalid cash report clinic.');
        }
        $provenance = new FinanceBookedCurrency($this->db);
        $documentCurrency = $provenance->document($clinicId, 'f.id', 'f.created_at');
        $receiptCurrency = $provenance->receipt($clinicId, 'fp');
        $payoutCurrency = $provenance->at($clinicId, 'ppp.created_at');
        $hasDecisions = $this->db->fieldExists('commission_action','provider_payout_payments');
        if ($hasDecisions) {
            // A return was explicitly checked against the locked allocation and booking unit.
            $payoutCurrency = "IF(ppp.commission_action='repayment', pp.currency, {$payoutCurrency})";
        }
        $directReportDateExpr = self::receiptDateSql('f');
        $financeAmountExpr = $this->db->fieldExists('total_amount', 'finances')
            ? 'f.total_amount'
            : '(f.amount - COALESCE(f.discount_amount, 0) + COALESCE(f.tax_amount, 0))';
        [$kind, $accountId] = $account ?? [null, null];

        $financeRowsBuilder = $this->db->table('finances f')
            ->select("
                f.id,
                f.patient_id,
                f.transaction_id,
                f.transaction_type,
                f.payment_method,
                f.liquidity_account,
                f.payment_status,
                f.description,
                f.created_at,
                f.paid_date,
                {$directReportDateExpr} AS report_date,
                f.currency,
                f.exchange_rate,
                f.amount_original,
                f.amount_paid,
                {$documentCurrency} AS booked_currency,
                f.counterparty_name,
                f.expense_category,
                f.source_entity_type,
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
        if ($kind === 'salary') {
            $financeRowsBuilder->where('f.supplier_id', null)
                ->where("LOWER(TRIM(f.expense_category))='salaries'", null, false)->where('f.transaction_type', 'expense')
                ->where('BINARY f.counterparty_name = BINARY ' . $this->db->escape($accountId), null, false);
        } elseif ($kind === 'patient') {
            $financeRowsBuilder->where('f.patient_id', $accountId)->whereIn('f.transaction_type', ['payment', 'refund']);
        } elseif ($kind === 'supplier') {
            if (!$this->viewSupplierSalaries) $financeRowsBuilder->where(FinanceObligationReadService::NON_SALARY, null, false);
            $financeRowsBuilder->where('f.supplier_id', $accountId)->where('f.transaction_type', 'expense')
                ->where('f.paid_date IS NOT NULL', null, false);
        }
        if (in_array($kind, ['salary', 'employee'], true)) {
            $financeRowsBuilder->where('f.transaction_type', 'expense')
                ->where((new FinanceEmployeePayees($this->db))->scope($clinicId, 'f.id', $kind === 'employee' ? $accountId : null), null, false);
        }
        if ($startDate !== null && $startDate !== '') {
            $financeRowsBuilder = $financeRowsBuilder->where($directReportDateExpr . ' >= ' . $this->db->escape($startDate), null, false);
        }
        $financeRows = $kind === 'provider' ? null : $financeRowsBuilder
            ->where($directReportDateExpr . ' <= ' . $this->db->escape($endDate), null, false);

        $paymentFxSelect = \App\Models\FinancePaymentModel::supportsExchangeFields($this->db)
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
                f.patient_id,
                fp.created_at,
                fp.type,
                fp.payment_method,
                fp.liquidity_account,
                fp.payment_date,
                fp.notes,
                fp.amount,
                {$receiptCurrency} AS booked_currency,
                f.transaction_type AS finance_transaction_type,
                {$directReportDateExpr} AS direct_date,
                f.payment_method AS direct_method,
                f.liquidity_account AS direct_account,
                f.counterparty_name,
                {$paymentFxSelect}
                f.transaction_id AS invoice_transaction_id,
                p.first_name AS patient_first_name,
                p.last_name AS patient_last_name,
                p.patient_id AS patient_number
            ")
            ->join('finances f', 'f.id = fp.finance_id AND f.clinic_id = fp.clinic_id', 'inner')
            ->join('patients p', 'p.id = f.patient_id AND p.clinic_id = f.clinic_id', 'left')
            ->where('fp.clinic_id', $clinicId);
        if ($kind === 'salary') {
            $invoicePaymentRowsBuilder->where('f.supplier_id', null)
                ->where("LOWER(TRIM(f.expense_category))='salaries'", null, false)->where('f.transaction_type', 'expense')
                ->where('BINARY f.counterparty_name = BINARY ' . $this->db->escape($accountId), null, false);
        } elseif ($kind === 'patient') {
            $invoicePaymentRowsBuilder->where('f.patient_id', $accountId)->whereIn('f.transaction_type', ['invoice', 'payment']);
        } elseif ($kind === 'supplier') {
            if (!$this->viewSupplierSalaries) $invoicePaymentRowsBuilder->where(FinanceObligationReadService::NON_SALARY, null, false);
            $invoicePaymentRowsBuilder->where('f.supplier_id', $accountId)->where('f.transaction_type', 'expense');
        }
        if (in_array($kind, ['salary', 'employee'], true)) {
            $invoicePaymentRowsBuilder->where('f.transaction_type', 'expense')
                ->where((new FinanceEmployeePayees($this->db))->scope($clinicId, 'f.id', $kind === 'employee' ? $accountId : null), null, false);
        }
        if ($startDate !== null && $startDate !== '') {
            $invoicePaymentRowsBuilder = $invoicePaymentRowsBuilder->where('fp.payment_date >=', $startDate);
        }
        $invoicePaymentRowsBuilder->groupStart()->whereIn('f.transaction_type', ['invoice', 'expense']);
        // ReceiptAllocation writes exactly one compensating payment. A link is evidence, never a second cash row.
        if (!$inflowsOnly && ($kind === null || $kind === 'patient')) {
            ReceiptAllocation::includeVoids($this->db, $invoicePaymentRowsBuilder);
        }
        $invoicePaymentRows = $kind === 'provider' ? null : $invoicePaymentRowsBuilder->groupEnd()
            ->where(ExpenseCorrection::effectiveSql($this->db), null, false)
            ->where('fp.payment_date <=', $endDate)
            ->whereIn('fp.type', ['payment', 'refund', 'void', 'adjustment']);

        $payoutPaymentRowsBuilder = $this->db->table('provider_payout_payments ppp')
            ->select("
                ppp.id,
                ppp.provider_payout_id,
                pp.finance_id,
                pp.patient_id,
                ppp.created_at,
                ppp.amount,
                {$payoutCurrency} AS booked_currency,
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
            ->join('users u', \App\Models\ProviderPayoutModel::CLINIC_PROVIDER_JOIN, 'left', false)
            ->where('ppp.clinic_id', $clinicId);
        ProviderDifference::cashOnly($payoutPaymentRowsBuilder,$this->db);
        if ($hasDecisions) {
            $payoutPaymentRowsBuilder->select('ppp.commission_action');
        }
        if ($kind === 'provider') {
            $payoutPaymentRowsBuilder->where('pp.provider_user_id', $accountId);
        }
        if ($startDate !== null && $startDate !== '') {
            $payoutPaymentRowsBuilder = $payoutPaymentRowsBuilder->where('ppp.paid_date >=', $startDate);
        }
        $payoutPaymentRows = $account !== null && $kind !== 'provider' ? null : $payoutPaymentRowsBuilder
            ->where('ppp.paid_date <=', $endDate);

        return [$financeRows, $invoicePaymentRows, $payoutPaymentRows];
    }

    /** Net patient receipts. A month with incomplete or mixed booking evidence has no reliable total. */
    public function netReceipts(int $clinic, ?string $start, ?string $end): ?float
    {
        $months = $this->monthlyReceipts($clinic, $start, $end ?: '9999-12-31');
        return in_array(null, $months, true) ? null : round(array_sum($months), 2);
    }

    /** Net patient receipts by booking unit and collection month. */
    public function monthlyReceipts(int $clinic, ?string $start, string $end): array
    {
        [$direct, $linked] = $this->sources($clinic, $start, $end);
        $documents = $this->db->newQuery()->fromSubquery($direct, 'd')
            ->select("report_date, booked_currency, IF(transaction_type='refund', -amount_base, amount_base) net", false)
            ->whereIn('transaction_type', ['payment', 'refund']);
        $settlements = $this->db->newQuery()->fromSubquery($linked, 's')
            ->select("payment_date, booked_currency, IF(type='payment', amount, -amount)", false)
            ->where('finance_transaction_type !=', 'expense')->whereIn('type', ['payment', 'refund', 'void']);
        $unit = $this->db->escape($this->ledgerUnit($clinic));
        $rows = $this->db->newQuery()->fromSubquery($documents->unionAll($settlements), 'cash')
            ->select("DATE_FORMAT(report_date, '%Y-%m') month_key,
                IF(COUNT(*)=SUM(IF(net IS NOT NULL AND BINARY booked_currency={$unit} AND {$unit}<>'UNKNOWN',1,0)),
                    SUM(net), NULL) total", false)
            ->groupBy('month_key')->orderBy('month_key')->get()->getResultArray();
        $totals = [];
        foreach ($rows as $row) {
            $totals[$row['month_key']] = $row['total'] === null ? null : (float) $row['total'];
        }
        return $totals;
    }

    private function positiveEvents(int $clinic, ?string $start, string $end, bool $cashEvidence = false, bool $patientsOnly = false): \CodeIgniter\Database\BaseBuilder
    {
        [$direct, $payments] = $this->sources($clinic, $start, $end, inflowsOnly: true);
        $normalized = FinanceBookedCurrency::normalizedUnit('booked_currency');
        $documents = $this->db->newQuery()->fromSubquery($direct, 'd')
            ->select("id, 0 AS source_rank, report_date, created_at, patient_id, CONVERT(payment_method USING utf8mb4) AS payment_method,
                payment_status, CONVERT(COALESCE(transaction_id, CONCAT('F-',id)) USING utf8mb4) AS transaction_id,
                IF(transaction_type='refund',-amount_base,amount_base) AS total_amount, {$normalized} AS booked_currency", false)
            ->whereIn('transaction_type', ['payment','refund']);
        $settlements = $this->db->newQuery()->fromSubquery($payments, 's')
            ->select("id, 1 AS source_rank, payment_date, created_at, patient_id, CONVERT(payment_method USING utf8mb4) AS payment_method, NULL,
                CONVERT(CASE WHEN finance_transaction_type='expense'
                     THEN CONCAT(COALESCE(invoice_transaction_id,'Expense'),' / EXP-',id)
                     ELSE CONCAT(COALESCE(invoice_transaction_id,'Invoice'),' / PMT-',id) END USING utf8mb4),
                CASE WHEN (finance_transaction_type='expense') = (type IN ('refund','void'))
                     THEN amount ELSE -amount END, {$normalized}", false)
            ->where('type !=', 'adjustment');
        if ($patientsOnly) {
            $documents->where('transaction_type', 'payment')->where('patient_id >', 0);
            $settlements->where('finance_transaction_type', 'invoice')->where('patient_id >', 0);
        }
        if ($cashEvidence) {
            // Keep receipts.* unchanged for report consumers. A converted base
            // amount alone cannot establish which banknotes were received.
            $documents->select('BINARY liquidity_account AS custody, BINARY currency AS received_unit, exchange_rate AS rate', false);
            $settlements->select('BINARY liquidity_account, BINARY settlement_currency, settlement_exchange_rate', false);
        }
        return $this->db->newQuery()->fromSubquery($documents->unionAll($settlements), 'receipts')
            ->where('total_amount >', 0);
    }

    /** A single receipt snapshot for lifetime totals, monthly points and the previous period. */
    public function receiptOverview(int $clinic, string $start, string $end, ?array $previous = null): array
    {
        $unit = $this->ledgerUnit($clinic);
        $known = "booked_currency <> 'UNKNOWN' AND booked_currency = " . $this->db->escape($unit);
        $from = $this->db->escape($start);
        if ($previous && (empty($previous['start_date']) || empty($previous['end_date'])
            || $previous['start_date'] > $previous['end_date'] || $previous['end_date'] >= $start)) {
            throw new \InvalidArgumentException('Comparison must precede the reporting period.');
        }
        $prior = $previous ? 'WHEN report_date BETWEEN ' . $this->db->escape($previous['start_date'])
            . ' AND ' . $this->db->escape($previous['end_date']) . " THEN 'prior'" : '';
        $rows = $this->positiveEvents($clinic, null, $end)
            ->select("CASE WHEN report_date >= {$from} THEN DATE_FORMAT(report_date,'%Y-%m-01')
                       {$prior} ELSE 'older' END period,
                SUM(CASE WHEN {$known} THEN total_amount ELSE 0 END) amount,
                COUNT(CASE WHEN {$known} THEN NULL ELSE 1 END) excluded", false)
            ->groupBy('period')->orderBy('period')->get()->getResultArray();

        $monthly = [];
        $excluded = 0;
        $comparison = $unit === 'UNKNOWN' || !$previous ? null : 0.0;
        foreach ($rows as $row) {
            if ($row['period'] === 'prior') {
                $comparison = $row['excluded'] || $unit === 'UNKNOWN' ? null : round((float) $row['amount'], 2);
            } elseif ($row['period'] !== 'older') {
                $excluded += (int) $row['excluded'];
                if ($row['amount'] > 0) {
                    $monthly[] = ['period' => $row['period'], 'total_amount' => (float) $row['amount']];
                }
            }
        }
        return [
            'currency' => $unit,
            'amount' => $unit === 'UNKNOWN' ? null : round(array_sum(array_column($rows, 'amount')), 2),
            'excluded' => array_sum(array_column($rows, 'excluded')),
            'excluded_period' => $excluded,
            'monthly' => $monthly,
            'comparison' => $comparison,
        ];
    }

    public function receiptKeys(int $clinic, ?string $start, string $end): \CodeIgniter\Database\BaseBuilder
    {
        $unit = $this->ledgerUnit($clinic);
        return $this->positiveEvents($clinic, $start, $end)
            ->where('booked_currency', $unit)
            ->where('booked_currency !=', 'UNKNOWN');
    }

    /** Like ledger()['summary']['inflow_total'], an unresolved positive event makes the comparison unknown. */
    public function comparisonInflow(int $clinic, string $start, string $end): ?float
    {
        $unit = $this->ledgerUnit($clinic);
        return $this->inflowForUnit($clinic, $start, $end, $unit);
    }

    /** Empty months are zero. An unresolved payment makes just that month's collections unavailable. */
    public static function monthlyCollections(array $rows, string $start, string $end): array
    {
        $first = new \DateTimeImmutable(substr($start, 0, 7) . '-01');
        $last = new \DateTimeImmutable(substr($end, 0, 7) . '-01');
        $months = [];
        for ($month = $first; $month <= $last; $month = $month->modify('+1 month')) {
            $months[$month->format('Y-m')] = 0;
        }
        foreach ($rows as $row) {
            $key = substr((string) ($row['report_date'] ?? ''), 0, 7);
            if (self::category($row) !== 'gross_collections' || !isset($months[$key])
                || $row['report_date'] < $start || $row['report_date'] > $end) continue;
            $amount = $row['amount_base'] ?? null;
            $months[$key] = is_numeric($amount) ? $months[$key] + (float) $amount : null;
        }
        return array_map(static fn(?float $total): ?float => $total === null ? null : round($total, 2), $months);
    }

    /** Gross external receipts on one clinic day. Never subtract outflows or include transfers. */
    public function dailyInflow(int $clinic, string $date, bool $cashOnly = false): ?array
    {
        $unit = $this->reportingDayUnit($clinic, $date);
        if ($unit === null) return null;
        $amount = $cashOnly
            ? $this->dailyBreakdown($clinic, $date, $unit)['cash']
            : $this->inflowForUnit($clinic, $date, $date, $unit);
        return $amount === null ? null : ['amount' => $amount, 'currency' => $unit];
    }

    /** One grouped read for all methods. An unavailable split does not erase verified gross receipts. */
    public function dailyReceipts(int $clinic, string $date): ?array
    {
        $unit = $this->reportingDayUnit($clinic, $date);
        return $unit === null ? null : $this->dailyBreakdown($clinic, $date, $unit);
    }

    /** Finance home only. Keep the existing gross contract for reports and messaging. */
    public function dailyOwnerReceipts(int $clinic, string $date, int $page = 0, bool $withCount = false, int $drawer = 0): ?array
    {
        if ($this->reportClinic !== null && $clinic !== $this->reportClinic) {
            throw new \LogicException('Report clinic changed.');
        }
        return ReportSnapshot::read($this->db, function () use ($clinic, $date, $page, $withCount, $drawer) {
            $receipts = $this->ownerDay($clinic, $date, $page, $drawer);
            if ($withCount && isset($receipts['day'])) {
                try {
                    $receipts['last_count'] = (new CashCount($this->db))->latest($clinic, $date, $drawer);
                } catch (\Throwable) {
                    log_message('warning', 'Cash count history unavailable.');
                }
            }
            return $receipts;
        });
    }

    public function drawerSnapshot(int $clinic, string $date): array
    {
        return ReportSnapshot::read($this->db, function () use ($clinic, $date) {
            $reader = new self($this->db, $clinic);
            return [$reader->closingBalances($clinic, $date), $reader->ownerDay($clinic, $date, 0), $reader->ledgerUnit($clinic)];
        });
    }

    /** Re-read after the clinic lock, using the writer's transaction. */
    public function cashForCount(int $clinic, string $date, int $drawer = 0): ?array
    {
        if ($this->db->transDepth !== 1) throw new \LogicException('Cash count requires its own transaction.');
        return $this->ownerDay($clinic, $date, 0, $drawer);
    }

    private function ownerDay(int $clinic, string $date, int $page, int $drawer = 0): ?array
    {
        $gross = $this->dailyReceipts($clinic, $date);
        if ($gross !== null) {
            $ledger = $this->readLedger($clinic, $date, $date, null, null, $gross['currency']);
            if ($ledger !== null) {
                if ($drawer > 0) {
                    $collectors = ReceiptReplacement::collectors($this->db, $clinic, array_column($ledger['rows'], 'finance_id'));
                    foreach ($ledger['rows'] as &$event) {
                        if ($event['event_source']==='expense_settlement' && $event['event_type']==='expense') {
                            $event['operator'] = $collectors[$event['finance_id']][$event['id']] ?? $event['operator'];
                            continue;
                        }
                        if (!in_array($event['event_source'], ['direct_transaction','invoice_settlement'], true)
                            || !in_array($event['event_type'], ['payment','void'], true)) continue;
                        $key = $event['event_source'] === 'direct_transaction' ? 0
                            : ($event['event_type'] === 'void' ? ($event['original_id'] ?? -1) : $event['id']);
                        $event['operator'] = $collectors[$event['finance_id']][$key] ?? $event['operator'];
                    }
                    unset($event);
                }
                $gross['day'] = FinanceDaySummary::project($ledger, $date, $page, $drawer);
            } else {
                $gross['day_limit'] = true;
            }
        }
        return $gross;
    }

    private function reportingDayUnit(int $clinic, string $date): ?string
    {
        if ($clinic <= 0 || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }
        return (new FinanceBookedCurrency($this->db))->reportingUnit($clinic);
    }

    /** Gross patient payments only. Expense reversals belong to external inflow. */
    public function dailyPatientReceipts(int $clinic, string $date): ?array
    {
        return $this->patientReceiptsBetween($clinic, $date, $date);
    }

    public function patientReceiptsBetween(int $clinic, string $start, string $end): ?array
    {
        if (!ClinicSchedulingSettings::validDate($start) || $start > $end) return null;
        $unit = $this->reportingDayUnit($clinic, $end);
        return $unit === null ? null : $this->dailyBreakdown($clinic, $end, $unit, true, $start);
    }

    private function dailyBreakdown(int $clinic, string $date, string $unit, bool $patientsOnly = false, ?string $start = null): array
    {
        return self::receiptTotals($this->receiptGroups($clinic, $start ?? $date, $date, $patientsOnly), $unit);
    }

    /** One bounded aggregate per requested window, including days with no patient receipts. */
    public function patientReceiptDays(int $clinic, string $start, string $end): array
    {
        if (!ClinicSchedulingSettings::validDate($start) || $start > $end) return [];
        $unit = $this->reportingDayUnit($clinic, $end);
        $first = new \DateTimeImmutable($start);
        if (!$unit || $first->modify('+6 days')->format('Y-m-d') < $end) return [];
        $days = [];
        for ($day = $first; $day->format('Y-m-d') <= $end; $day = $day->modify('+1 day')) {
            $days[$day->format('Y-m-d')] = [];
        }
        foreach ($this->receiptGroups($clinic, $start, $end, true, true) as $row) {
            $days[$row['report_date']][] = $row;
        }
        return array_map(static fn(array $groups) => self::receiptTotals($groups, $unit), $days);
    }

    private function receiptGroups(int $clinic, string $start, string $end, bool $patientsOnly, bool $byDay = false): array
    {
        $events = $this->positiveEvents($clinic, $start, $end, true, $patientsOnly);
        if ($byDay) $events->select('report_date')->groupBy('report_date');
        return $events->select('booked_currency, BINARY payment_method AS method, custody, received_unit, rate, COUNT(*) AS entries', false)
            ->selectSum('total_amount')->groupBy('booked_currency, method, custody, received_unit, rate')
            ->get()->getResultArray();
    }

    /** Gross booked receipts and physical cash use different evidence, even when the amounts match. */
    public static function receiptTotals(array $groups, string $unit): array
    {
        $all = self::totalForUnit($groups, $unit);
        $treasury = new FinanceTreasuryService();
        $cash = $all === null ? null : 0.0;
        $methods = $all === null ? null : [];
        $count = 0;
        foreach ($groups as $row) {
            $count += (int) $row['entries'];
            if ($methods === null) continue;
            $method = strtolower(trim((string) $row['method']));
            $account = $treasury->defaultLiquidityAccount($method, 'in');
            // Legacy receipts may lack custody. Never infer a method from custody.
            if ($account === null || ($row['custody'] !== null && $row['custody'] !== '' && $row['custody'] !== $account)) {
                $methods = $cash = null;
                continue;
            }
            if ($method === 'cash') {
                if ($row['received_unit'] !== $unit || ($row['rate'] !== null && (float) $row['rate'] !== 1.0)) {
                    $cash = null;
                } elseif ($cash !== null) {
                    $cash = round($cash + (float) $row['total_amount'], 2);
                }
            } else {
                $methods[$method] = round(($methods[$method] ?? 0.0) + (float) $row['total_amount'], 2);
            }
        }
        if ($methods !== null) ksort($methods);
        return ['currency' => $unit, 'total' => $all, 'cash' => $cash, 'methods' => $methods, 'count' => $count];
    }

    private function inflowForUnit(int $clinic, string $start, string $end, string $unit): ?float
    {
        $groups = $this->positiveEvents($clinic, $start, $end)
            ->select('booked_currency')->selectSum('total_amount')->groupBy('booked_currency')->get()->getResultArray();
        return self::totalForUnit($groups, $unit);
    }

    private static function totalForUnit(array $groups, string $unit): ?float
    {
        if (ProviderCurrencySummary::currency($unit) === 'UNKNOWN') return null;
        $total = 0.0;
        foreach ($groups as $row) {
            if (ProviderCurrencySummary::currency($row['booked_currency']) !== $unit) {
                return null;
            }
            $total += (float) $row['total_amount'];
        }
        return round($total, 2);
    }

    /** Same scope as ledger(), before any LIMIT. Direct transactions precede receipts on ties. */
    public function statementKeys(int $clinic, string $start, string $end, array $account): string
    {
        $this->validateAccount(...$account);
        [$direct, $receipts, $payouts] = $this->sources($clinic, $start, $end, $account);
        if ($payouts) {
            return "SELECT id, provider_payout_id document_id, paid_date event_date, 2 source_rank,
                    provider_currency unit FROM ({$payouts->getCompiledSelect()}) payout";
        }

        // Legacy direct expenses count only when no receipt supersedes their dated cash.
        return "SELECT id, id document_id, report_date event_date, 0 source_rank, CONVERT(currency USING utf8mb4) unit
                FROM ({$direct->getCompiledSelect()}) direct_cash
                WHERE transaction_type <> 'expense' OR (
                    NOT (BINARY source_entity_type <=> BINARY 'inventory_usage')
                    AND settlement_count=0 AND ROUND(amount_paid,2)>0 AND paid_date IS NOT NULL)
                UNION ALL SELECT id, finance_id, payment_date, 1, CONVERT(settlement_currency USING utf8mb4)
                FROM ({$receipts->getCompiledSelect()}) receipt";
    }

    public function ledger(int $clinicId, ?string $startDate, string $endDate, ?array $account = null, ?array $keys = null): array
    {
        return $this->readLedger($clinicId, $startDate, $endDate, $account, $keys);
    }

    /** Closing needs only three totals. Consume the same postings without retaining or sorting the ledger. */
    public function closingBalances(int $clinic, string $end): array
    {
        $unit = $this->ledgerUnit($clinic);
        return (new FinanceTreasuryService())->summarizeClosingBalances(
            $this->events($clinic, null, $end, null, null, null),
            $this->undatedExpenseAccounts($clinic, null, ''), $unit
        );
    }

    private static function records($builder, ?int $limit): iterable
    {
        // Bounded day reads count each source before returning any figures.
        if ($limit !== null) return $builder->get()->getResultArray();
        return self::stream($builder);
    }

    private static function stream($builder): \Generator
    {
        $result = $builder->get();
        try {
            while ($row = $result->getUnbufferedRow('array')) yield $row;
        } finally {
            $result->freeResult();
        }
    }

    private function events(int $clinicId, ?string $startDate, string $endDate, ?array $account,
        ?array $keys, ?int $limit): \Generator
    {
        $transferCurrency = (new FinanceBookedCurrency($this->db))->transfer($clinicId, 'ft');
        $sources = $this->sources($clinicId, $startDate, $endDate, $account);
        if ($limit !== null) {
            $sources[0]->select('f.created_by');
            $sources[1]->select('fp.created_by, f.created_by AS direct_operator');
            $sources[2]->select('ppp.created_by');
        }
        if ($limit !== null && $this->db->fieldExists('related_payment_id', 'finance_payments')) {
            // Only the linked payment on this exact document can establish a void's original day.
            $sources[1]->select('original.id AS original_id, original.payment_date AS original_date, original.created_by AS original_operator,
                    original.payment_method AS original_method, original.liquidity_account AS original_account')
                ->join('finance_payments original', new \CodeIgniter\Database\RawSql(
                    "original.clinic_id = fp.clinic_id AND original.finance_id = fp.finance_id
                    AND original.id = fp.related_payment_id AND original.type = 'payment' AND fp.type = 'void'"
                ), 'left');
        }
        $ids = [];
        foreach ($keys ?? [] as $key) {
            $ids[$key['source_rank']][] = (int) $key['id'];
        }
        $read = static function (int $rank, string $column, string $date) use ($sources, $ids, $keys, $limit): iterable {
            $builder = $sources[$rank];
            if (!$builder || ($keys !== null && empty($ids[$rank]))) {
                return [];
            }
            if ($keys !== null) {
                $builder->whereIn($column, $ids[$rank]);
            }
            if ($limit !== null) {
                $builder->limit($limit + 1);
            }
            return self::records($builder->orderBy($date, 'DESC', false)->orderBy($column, 'DESC'), $limit);
        };
        $financeRows = $read(0, 'f.id', 'report_date');
        $invoicePaymentRows = $read(1, 'fp.id', 'fp.payment_date');
        $payoutPaymentRows = $read(2, 'ppp.id', 'ppp.paid_date');
        if ($limit !== null && max(count($financeRows), count($invoicePaymentRows), count($payoutPaymentRows)) > $limit) {
            return false;
        }

        foreach ($financeRows as $row) {
            $amountBase = isset($row['amount_base']) ? floatval($row['amount_base']) : 0.0;
            $type = (string) ($row['transaction_type'] ?? '');
            if ($type === 'expense') {
                if ($row['source_entity_type'] === 'inventory_usage') {
                    continue;
                }
                $settlementCount = (int) ($row['settlement_count'] ?? 0);
                $legacyPaidAmount = round(floatval($row['amount_paid'] ?? 0), 2);
                if ($settlementCount > 0 || $legacyPaidAmount <= 0 || empty($row['paid_date'])) {
                    continue;
                }
                $amountBase = min($amountBase, $legacyPaidAmount);
            }
            $signedAmount = in_array($type, ['refund', 'expense'], true) ? -$amountBase : $amountBase;
            $patientName = trim((string) (($row['patient_first_name'] ?? '') . ' ' . ($row['patient_last_name'] ?? '')));
            $reportDate = (string) $row['report_date'];

            yield [
                'finance_id' => (int) ($row['id'] ?? 0),
                'provider_payout_id' => null,
                'id' => (int) $row['id'],
                'patient_id' => (int) ($row['patient_id'] ?? 0),
                ...($limit === null ? [] : ['operator'=>(int)($row['created_by'] ?? 0)]),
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
                'currency' => ProviderCurrencySummary::currency($row['currency']),
                'base_currency' => ProviderCurrencySummary::currency($row['booked_currency']),
                'exchange_rate' => isset($row['exchange_rate']) ? (float) $row['exchange_rate'] : null,
                'amount_original' => isset($row['amount_original']) && ($type !== 'expense' || $amountBase === (float) $row['amount_base'])
                    ? (float) $row['amount_original'] : null,
                'amount_base' => $amountBase,
                'signed_amount_base' => $signedAmount,
            ];
        }

        foreach ($invoicePaymentRows as $row) {
            $event = self::settlementEvent($row);
            // Keep distinct receipt IDs on statements, print and export. Standalone
            // transactions still use their own recorded reference.
            if (($account[0] ?? null) === 'patient' && $event['event_source'] !== 'invoice_settlement') {
                $event['reference'] = $row['invoice_transaction_id'] ?: lang('Finance.unknown');
            }
            if ($limit !== null) $event['operator'] = (int)($row['created_by'] ?? 0);
            if ($limit !== null && $row['type'] === 'void') {
                // A void removes the original entry. Only actual refunds use the returning operator.
                $event['operator'] = (int)($row[$event['event_source'] === 'direct_transaction' ? 'direct_operator' : 'original_operator'] ?? 0);
                // The gross ledger groups supplier voids with incoming supplier refunds.
                $event['event_type'] = 'void';
                $event += array_intersect_key($row, array_flip(['original_id', 'original_date', 'original_method', 'original_account']));
            }
            yield $event;
        }

        foreach ($payoutPaymentRows as $row) {
            $providerLabel = trim((string) (($row['provider_first_name'] ?? '') . ' ' . ($row['provider_last_name'] ?? '')));
            if ($providerLabel === '') {
                $providerLabel = (string) ($row['provider_name_snapshot'] ?? ('Provider #' . (string) ($row['provider_user_id'] ?? '0')));
            }
            $patientName = trim((string) (($row['patient_first_name'] ?? '') . ' ' . ($row['patient_last_name'] ?? '')));
            $returned = ($row['commission_action'] ?? null) === 'repayment';
            $nativeAmount = ($returned ? -1 : 1) * floatval($row['amount'] ?? 0);
            $nativeCurrency = \App\Services\ProviderCurrencySummary::currency($row['provider_currency'] ?? null);
            $bookedCurrency = ProviderCurrencySummary::currency($row['booked_currency']);
            $amountBase = $nativeCurrency !== 'UNKNOWN' && $nativeCurrency === $bookedCurrency ? $nativeAmount : null;

            yield [
                'finance_id' => (int) ($row['finance_id'] ?? 0),
                'provider_payout_id' => (int) ($row['provider_payout_id'] ?? 0),
                'id' => (int) $row['id'],
                'patient_id' => (int) ($row['patient_id'] ?? 0),
                ...($limit === null ? [] : ['operator'=>(int)($row['created_by'] ?? 0)]),
                'event_source' => 'provider_payout_payment',
                'source_label' => $returned ? 'Provider repayment' : 'Provider payout',
                'event_type' => $returned ? 'providerRepayment' : 'provider_payout_payment',
                'event_at' => ((string) ($row['paid_date'] ?? '')) . ' 00:00:00',
                'report_date' => (string) ($row['paid_date'] ?? ''),
                'created_at' => $row['created_at'] ?? null,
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
                'base_currency' => $bookedCurrency,
                'exchange_rate' => $amountBase !== null ? 1.0 : null,
                'amount_original' => $nativeAmount,
                'amount_base' => $amountBase,
                'signed_amount_base' => $amountBase !== null ? ($returned ? $amountBase : -$amountBase) : null,
            ];
        }

        $transferRowsBuilder = $this->db->table('finance_liquidity_transfers ft')
            ->select("ft.*, {$transferCurrency} AS booked_currency", false)
            ->where('ft.clinic_id', $clinicId);
        if ($startDate !== null && $startDate !== '') {
            $transferRowsBuilder = $transferRowsBuilder->where('ft.transfer_date >=', $startDate);
        }
        if ($limit !== null) {
            $transferRowsBuilder->limit($limit + 1);
        }
        $transferRows = $account !== null || $keys !== null ? [] : self::records($transferRowsBuilder
            ->where('ft.transfer_date <=', $endDate)
            ->orderBy('ft.transfer_date', 'DESC')
            ->orderBy('ft.id', 'DESC'), $limit);

        if ($limit !== null && count($transferRows) > $limit) {
            return false;
        }
        foreach ($transferRows as $row) {
            $amountBase = floatval($row['amount'] ?? 0);
            $transferDate = (string) ($row['transfer_date'] ?? '');
            $reference = 'TRF-' . (string) ($row['id'] ?? '0');
            $routeReference = strtoupper((string) ($row['from_account'] ?? '')) . ' -> ' . strtoupper((string) ($row['to_account'] ?? ''));
            $label = ucfirst(str_replace('_', ' ', (string) ($row['transfer_type'] ?? 'internal_transfer')));

            yield [
                'finance_id' => !empty($row['related_finance_id']) ? (int) $row['related_finance_id'] : 0,
                'provider_payout_id' => null,
                ...($limit === null ? [] : ['operator'=>(int)($row['created_by'] ?? 0)]),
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
                'currency' => ProviderCurrencySummary::currency($row['booked_currency']),
                'base_currency' => ProviderCurrencySummary::currency($row['booked_currency']),
                'exchange_rate' => 1.0,
                'amount_original' => $amountBase,
                'amount_base' => $amountBase,
                'signed_amount_base' => -$amountBase,
            ];

            yield [
                'finance_id' => !empty($row['related_finance_id']) ? (int) $row['related_finance_id'] : 0,
                'provider_payout_id' => null,
                ...($limit === null ? [] : ['operator'=>(int)($row['created_by'] ?? 0)]),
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
                'currency' => ProviderCurrencySummary::currency($row['booked_currency']),
                'base_currency' => ProviderCurrencySummary::currency($row['booked_currency']),
                'exchange_rate' => 1.0,
                'amount_original' => $amountBase,
                'amount_base' => $amountBase,
                'signed_amount_base' => $amountBase,
            ];
        }
    }

    /** A busy day must never produce a partial total. Leave the complete gross report available. */
    private function readLedger(int $clinicId, ?string $startDate, string $endDate, ?array $account,
        ?array $keys, ?string $dayUnit = null): ?array
    {
        $baseCurrency = $dayUnit ?? $this->ledgerUnit($clinicId);
        $events = $this->events($clinicId, $startDate, $endDate, $account, $keys,
            $dayUnit === null ? null : FinanceDaySummary::SOURCE_LIMIT);
        $rows = iterator_to_array($events, false);
        if ($events->getReturn() === false) return null;
        usort($rows, static function (array $a, array $b): int {
            return strcmp((string) ($b['event_at'] ?? ''), (string) ($a['event_at'] ?? ''));
        });

        $inflow = 0.0;
        $outflow = 0.0;
        $net = 0.0;
        $operatingCount = 0;
        $netBySide = ['in'=>0, 'out'=>0];
        $unknownIn = $unknownOut = false;
        foreach ($rows as &$row) {
            $sign = $row['signed_amount_base'];
            // Conversion can be unknown even when the cash movement is certain.
            $external = $row['event_source'] !== 'liquidity_transfer' && $row['event_type'] !== 'adjustment';
            $payout = $row['event_source'] === 'provider_payout_payment';
            $directionSign = $payout ? ($row['event_type'] === 'providerRepayment' ? 1 : ($row['amount_original'] > 0 ? -1 : 0)) : $sign;
            // A void corrects the original side. It is not a second movement of money.
            if (!empty($row['is_void'])) $directionSign *= -1;
            $row['external_direction'] = !$external || !$directionSign ? null : ($directionSign > 0 ? 'in' : 'out');
            if ($row['base_currency'] === 'UNKNOWN' || ($account === null && $row['base_currency'] !== $baseCurrency)) {
                $row['amount_base'] = $row['signed_amount_base'] = null;
            }
            // Keep the gross statement intact. A correction can reverse a prior period,
            // so the net for one side can be negative even with no new money moving.
            $side = $row['external_direction'];
            if ($side !== null && $netBySide[$side] !== null) {
                $netBySide[$side] = $row['signed_amount_base'] === null ? null :
                    $netBySide[$side] + (int) round($row['signed_amount_base'] * ($side === 'in' ? 100 : -100));
            }
            if ($row['signed_amount_base'] === null && $external) {
                $unknownIn = $unknownIn || ($payout ? $directionSign : $sign) > 0;
                $unknownOut = $unknownOut || ($payout ? $directionSign : $sign) < 0;
            }
        }
        unset($row);
        if ($keys !== null) {
            if (count($rows) !== count($keys)) {
                throw new \RuntimeException('Statement event count changed.');
            }
            return ['rows' => $rows];
        }
        [$nativeCash, $unconverted] = \App\Services\ProviderCurrencySummary::cash($rows);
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

        $undatedAccounts = $this->undatedExpenseAccounts($clinicId, $account, '');

        return [
            'rows' => $rows,
            'treasury_rows' => $treasuryRows,
            'reporting_currency' => $baseCurrency,
            'summary' => [
                'count' => $operatingCount,
                'net_received' => $netBySide['in'] === null ? null : $netBySide['in'] / 100,
                'net_paid' => $netBySide['out'] === null || $undatedAccounts ? null : $netBySide['out'] / 100,
                'inflow_total' => $unknownIn ? null : $inflow,
                'outflow_total' => $unknownOut || $undatedAccounts ? null : $outflow,
                'booked_currency_unavailable' => $unknownIn || $unknownOut,
                'undated_expense_cash' => $undatedAccounts !== [],
                'undated_expense_accounts' => $undatedAccounts,
                'provider_currency_unavailable' => (bool) $unconverted,
                'provider_cash_currency_buckets' => $nativeCash['currency_buckets'],
                'net_total' => $unknownIn || $unknownOut || $undatedAccounts ? null : $net,
            ],
        ];
    }

    /** One persisted payment, reversal or adjustment, before report currency checks. */
    public static function settlementEvent(array $row): array
    {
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
            $direct = $financeTransactionType === 'payment' && in_array($type, ['void', 'refund'], true);
            $eventSource = $direct ? 'direct_transaction' : 'invoice_settlement';
            $document = $row['invoice_transaction_id'] ?? ($direct ? 'F-' . $row['finance_id'] : 'Invoice');
            $reference = $document . ' / PMT-' . ($row['id'] ?? '');
            $counterparty = null;
            $patientLabel = $patientName !== '' ? $patientName : null;
            $patientNumber = $row['patient_number'] ?? null;
            $sourceLabel = $direct ? 'Direct transaction' : 'Invoice settlement';
        }

        return [
            'finance_id' => (int) ($row['finance_id'] ?? 0),
            'provider_payout_id' => null,
            'id' => (int) $row['id'],
            'patient_id' => (int) ($row['patient_id'] ?? 0),
            'event_source' => $eventSource,
            'source_label' => $sourceLabel,
            'event_type' => $normalizedType,
            'is_void' => $type === 'void',
            'event_at' => ((string) ($row['payment_date'] ?? '')) . ' 00:00:00',
            'report_date' => (string) ($row['payment_date'] ?? ''),
            'created_at' => $row['created_at'] ?? null,
            'reference' => $reference,
            'patient_label' => $patientLabel,
            'patient_number' => $patientNumber,
            'counterparty' => $counterparty,
            // A write-off may inherit the invoice method but moves no money.
            'payment_method' => $type === 'adjustment' ? null : ($row['payment_method'] ?? null),
            'liquidity_account' => $type === 'adjustment' ? null : ($row['liquidity_account'] ?? null),
            'payment_status' => null,
            'notes' => $row['notes'] ?? null,
            'category' => null,
            'currency' => ProviderCurrencySummary::currency($row['settlement_currency']),
            'base_currency' => ProviderCurrencySummary::currency($row['booked_currency']),
            'exchange_rate' => isset($row['settlement_exchange_rate']) ? (float) $row['settlement_exchange_rate'] : null,
            'amount_original' => isset($row['settlement_amount_original']) ? floatval($row['settlement_amount_original']) : null,
            'amount_base' => $amountBase,
            'signed_amount_base' => $signedAmount,
        ] + ($eventSource === 'direct_transaction' ? [
            'original_id' => (int) $row['finance_id'],
            'original_date' => $row['direct_date'] ?? null,
            'original_method' => $row['direct_method'] ?? null,
            'original_account' => $row['direct_account'] ?? null,
        ] : []);
    }
}
