<?php

namespace App\Services;

use App\Models\ProviderPayoutModel;
use CodeIgniter\Database\BaseConnection;

/** Composes two dated positions over the same obligations used by Finance reports. */
final class FinanceStatementReadService
{
    public const PAGE_SIZE = 100;

    public function __construct(
        private BaseConnection $db,
        private bool $viewSupplierSalaries = true,
        private bool $editSupplierSalaries = true,
    ) {
    }

    /** Keep exact legacy payee bytes private, including for low-entropy names.
     * A new session requires reselection. Numeric and old dated links can still
     * establish a selection, but every generated continuation carries this tag.
     */
    public static function salaryTag(int $clinic, string $name): string
    {
        $key = session('statement_salary_secret');
        if (!is_string($key) || $key === '') {
            $key = bin2hex(random_bytes(32));
            session()->set('statement_salary_secret', $key);
        }
        return hash_hmac('sha256', $clinic . ':' . $name, $key);
    }

    private function bindSalaryGroups(int $clinic, array $groups): array
    {
        foreach ($groups as &$group) {
            $group['key'] .= '-' . self::salaryTag($clinic, $group['name']);
        }
        return $groups;
    }

    /** A renamed bill can represent two distinct legacy groups in one period. */
    private function salaryGroups(int $clinic, string $through, ?string $opening, ?int $id,
        string $query, int $offset, int $limit): ?array
    {
        $employees = new FinanceEmployeePayees($this->db);
        $unlinked = $employees->scope($clinic, 'historical.id', null);
        $sources = [];
        foreach (array_filter([$through, $opening]) as $date) {
            $projection = (new FinanceObligationReadService($this->db))->projection($clinic, $date, false);
            $sources[] = "SELECT id, counterparty_name name, " . $this->db->escape($date) . " cutoff
                FROM ({$projection}) historical
                WHERE LOWER(TRIM(expense_category))='salaries' AND supplier_id IS NULL AND {$unlinked}"
                . ($id === null ? '' : " AND historical.id={$id}");
        }
        $sql = implode(' UNION ALL ', $sources);
        // Order by the exact stored bytes, prefer the closing representative,
        // and keep PHP's existing Unicode search and whitespace semantics.
        $sql = "SELECT id, name, cutoff FROM (
            SELECT candidates.*, ROW_NUMBER() OVER (PARTITION BY BINARY name ORDER BY cutoff DESC, id) rn
            FROM ({$sql}) candidates
            ) groups_by_name WHERE rn=1 ORDER BY BINARY name";
        $found = [];
        $initialOffset = $offset;
        foreach ($this->stream($sql, self::PAGE_SIZE) as $batch) {
            foreach ($batch as $row) {
                $name = (string) $row['name'];
                if (trim($name) === '' || ($query !== '' && mb_stripos($name, $query) === false) || $offset-- > 0) {
                    continue;
                }
                $found[] = ['id' => (int) $row['id'], 'name' => $name,
                    'key' => 'salary-' . $row['cutoff'] . '-' . $row['id']];
                if (count($found) >= $limit) {
                    return $found;
                }
            }
        }
        // Null means no matching history. An empty page still belongs to the historical set.
        return $initialOffset === $offset ? null : $found;
    }

    public function accounts(int $clinic, string $kind, string $query, ?int $id = null, ?string $asOf = null,
        int $offset = 0, int $limit = self::PAGE_SIZE, ?string $opening = null, bool $exactDate = false): array
    {
        if ($kind === 'employee') {
            if (!(new FinanceEmployeePayees($this->db))->ready()) {
                return [];
            }
            $builder = $this->db->table('clinic_employees e')
                ->select('e.employee_id id, e.display_name name, e.reference_code code')
                ->where('e.clinic_id', $clinic)
                ->whereIn('e.employee_id', $this->db->table('finance_employee_payees')->select('employee_id')->where('clinic_id', $clinic));
            if ($id !== null) {
                return $builder->where('e.employee_id', $id)->get()->getResultArray();
            }
            if ($query !== '') {
                $builder->groupStart()->like('e.display_name', $query)->orLike('e.reference_code', $query)->groupEnd();
            }
            return $builder->orderBy('e.display_name')->orderBy('e.employee_id')->limit($limit, $offset)->get()->getResultArray();
        }
        if ($kind === 'salary') {
            if ($asOf !== null) {
                $found = $this->salaryGroups($clinic, $asOf, $opening, $id, $query, $offset, $limit);
                if ($found !== null || $exactDate) {
                    return $this->bindSalaryGroups($clinic, $found ?? []);
                }
                // A later salary can be the selected account even when its period has no documents.
            }
            $employees = new FinanceEmployeePayees($this->db);
            $builder = $this->db->table('finances')->where('clinic_id', $clinic)->where('transaction_type', 'expense')
                ->where("LOWER(TRIM(expense_category))='salaries'", null, false)->where('supplier_id', null)
                ->where($employees->scope($clinic, 'finances.id', null), null, false)
                ->where("TRIM(COALESCE(counterparty_name, '')) <> ''", null, false);
            if ($id !== null) {
                return $this->bindSalaryGroups($clinic, $builder->select("id, counterparty_name name, CONCAT('salary-9999-12-31-',id) AS `key`", false)->where('id', $id)->get()->getResultArray());
            }
            if ($query !== '') {
                $builder->like('counterparty_name', $query);
            }
            return $this->bindSalaryGroups($clinic, $builder->select("MIN(id) id, MIN(counterparty_name) name, CONCAT('salary-9999-12-31-',MIN(id)) AS `key`", false)
                ->groupBy('BINARY counterparty_name', false)->orderBy('name')->orderBy('id')
                ->limit($limit, $offset)->get()->getResultArray());
        }

        $name = "TRIM(CONCAT_WS(' ', first_name, last_name))";
        $builder = match ($kind) {
            'patient' => $this->db->table('patients')->select("id, {$name} name, patient_id code", false)
                ->where('clinic_id', $clinic),
            'supplier' => $this->db->table('suppliers')->select('id, name')->where('clinic_id', $clinic),
            'provider' => $this->db->table('users')->select("users.id, {$name} name", false)
                ->groupStart()
                ->whereIn('users.id', $this->db->table('clinic_users')->select('user_id')
                    ->where('clinic_id', $clinic)->where('status', 'active'))
                ->orWhereIn('users.id', $this->db->table('provider_payouts')->select('provider_user_id')
                    ->where('clinic_id', $clinic))
                ->groupEnd(),
        };
        if ($id !== null) {
            return $builder->where($kind === 'provider' ? 'users.id' : 'id', $id)->get()->getResultArray();
        }
        if ($query !== '') {
            if ($kind === 'supplier') {
                $builder->like('name', $query);
            } else {
                $builder->groupStart()->like($name, $query, 'both', null, true);
                if ($kind === 'patient') {
                    $builder->orLike('patient_id', $query);
                }
                $builder->groupEnd();
            }
        }
        return $builder->orderBy('name')->orderBy($kind === 'provider' ? 'users.id' : 'id')
            ->limit($limit, $offset)->get()->getResultArray();
    }

    private function positions(int $clinic, string $kind, int|string $account, string $date): array
    {
        if ($kind === 'provider') {
            $providers = new ProviderPayoutModel($this->db);
            $sql = $providers->datedBalanceProjection($clinic, $date, $account);
            $rows = "SELECT id, finance_id, transaction_id, document_date, remaining, unknown AS history_unknown, currency FROM ({$sql}) positions";

            // Older finance audit entries provide no previous provider ID when an allocation was removed.
            return [$rows, $providers->countPossibleHistoricalAllocationEdits($clinic, $date, $account) > 0];
        }

        $obligations = new FinanceObligationReadService($this->db);
        [$sql, $gap] = $kind === 'patient'
            ? [$obligations->projection($clinic, $date, true), false]
            : $obligations->statementPayables($clinic, $date, $kind, $account);
        $scope = $kind === 'patient' ? 'patient_id' : 'supplier_id';
        $employees = new FinanceEmployeePayees($this->db);
        $value = $this->db->escape($account);
        $condition = match ($kind) {
            'employee' => "LOWER(TRIM(expense_category))='salaries' AND " . $employees->scope($clinic, 'positions.id', (int) $account),
            'salary' => "LOWER(TRIM(expense_category))='salaries' AND supplier_id IS NULL AND BINARY counterparty_name = BINARY {$value} AND "
                . $employees->scope($clinic, 'positions.id', null),
            default => "{$scope}={$value}",
        };
        if ($kind === 'supplier' && !$this->viewSupplierSalaries) {
            // Check both dated terms and the document that would open from the statement.
            $table = $this->db->escapeIdentifiers($this->db->prefixTable('finances'));
            $condition .= ' AND ' . FinanceObligationReadService::NON_SALARY_POSITION
                . " AND EXISTS (SELECT 1 FROM {$table} f WHERE f.clinic_id={$clinic} AND f.id=positions.id AND "
                . FinanceObligationReadService::NON_SALARY . ')';
        }
        // Closing correction credit comes from the same dated position as gross debt.
        $credit = $kind === 'patient' ? ", CASE WHEN payment_status='cancelled' THEN 0
            WHEN history_unknown OR payment_count<>all_payment_count THEN NULL ELSE patient_credit END invoice_credit,
            IF(payment_status='cancelled',0,1) active_invoice" : '';
        $rows = "SELECT id, id finance_id, transaction_id,
                COALESCE(transaction_date,DATE(created_at)) document_date,
                CASE WHEN payment_status='cancelled' THEN 0 ELSE remaining END remaining,
                history_unknown, booked_currency currency{$credit}
            FROM ({$sql}) positions WHERE {$condition}";
        return [$rows, $gap];
    }

    /**
     * Page open invoices, independently of statement document and cash pages.
     * Use the dated projection so receipts, corrections and links count exactly once.
     * The payment writer rechecks the chosen invoice and currency under lock.
     */
    public function openInvoices(int $clinic, int $patient, string $unit, int $page = 1, bool $oldestFirst = false, ?int $target = null): array
    {
        if ($clinic <= 0 || $patient <= 0) {
            throw new \InvalidArgumentException('Missing receipt scope.');
        }
        $empty = ['rows' => [], 'count' => 0, 'total' => '0.00', 'page' => 1, 'pages' => 1,
            'currency' => $unit, 'uncertain' => false, 'incompatible' => false];
        if (!preg_match('/^[A-Z]{3}$/D', $unit)) {
            return ['uncertain' => true, 'currency' => 'UNKNOWN'] + $empty;
        }

        $projection = (new InvoiceCorrectionReadService($this->db))
            ->datedReceivableProjection($clinic, '9999-12-31', patient: $patient);
        $base = $this->db->escape($unit);
        $size = self::PAGE_SIZE;
        $index = max(1, $page) - 1;
        // Materialize the scoped evidence once before using it in several windows.
        $positions = "SELECT id, transaction_id, COALESCE(transaction_date, DATE(created_at)) document_date,
                CAST(remaining AS DECIMAL(18,2)) due, booked_currency,
                (COALESCE(invalid,1) OR payment_count<>all_payment_count OR remaining IS NULL
                    OR (remaining>0 AND payment_count=0 AND affected=0
                        AND COALESCE(payment_status,'pending') NOT IN ('pending','overdue','unpaid'))
                    OR (remaining>0 AND (booked_currency IS NULL OR booked_currency NOT REGEXP '^[A-Z]{3}$'
                        OR BINARY booked_currency<>UPPER(booked_currency)))) uncertain
            FROM ({$projection}) p WHERE patient_id={$patient} AND COALESCE(payment_status,'')<>'cancelled'
            LIMIT 18446744073709551615";
        $classified = "SELECT positions.*,
                IF(NOT uncertain AND due>0 AND BINARY booked_currency={$base},1,0) eligible,
                IF(NOT uncertain AND due>0 AND BINARY booked_currency<>{$base},1,0) incompatible
            FROM ({$positions}) positions";
        // Receipt allocation starts with the oldest dated debt. Keep statement navigation unchanged.
        $order = $oldestFirst ? 'document_date IS NULL, document_date ASC, id ASC' : 'document_date DESC, id DESC';
        // Retain one summary row for a patient with only uncertain or incompatible invoices.
        // Find the requested invoice in the same ranked snapshot, even beyond page one.
        $pageIndex = "LEAST({$index},FLOOR((eligible_count-1)/{$size}))";
        $ranked = "SELECT c.*, ROW_NUMBER() OVER (ORDER BY eligible DESC, {$order}) seq,
                    SUM(eligible) OVER () eligible_count,
                    SUM(IF(eligible,due,0)) OVER () eligible_total,
                    MAX(uncertain) OVER () has_uncertain, MAX(incompatible) OVER () has_incompatible
                FROM ({$classified}) c";
        if ($target !== null) {
            $ranked = "SELECT r.*, MAX(IF(eligible AND id={$target},seq,NULL)) OVER () target_seq FROM ({$ranked}) r";
            $pageIndex = "FLOOR((target_seq-1)/{$size})";
        }
        $sql = "SELECT * FROM ({$ranked}) ranked WHERE (eligible AND FLOOR((seq-1)/{$size})={$pageIndex})
                OR (eligible_count=0 AND seq=1) ORDER BY seq LIMIT {$size}";
        $batch = $this->db->query($sql)->getResultArray();
        if (!$batch) {
            return $empty;
        }
        $summary = $batch[0];
        $count = (int) $summary['eligible_count'];
        $pages = max(1, (int) ceil($count / $size));
        $page = 1 + intdiv((int)$summary['seq'] - 1, $size);
        $rows = [];
        foreach ($batch as $row) {
            if ($row['eligible']) {
                $rows[] = ['id' => (int) $row['id'], 'number' => (string) ($row['transaction_id'] ?: '#' . $row['id']),
                    'date' => $row['document_date'], 'due' => (string) $row['due']];
            }
        }
        $affected = (new MoneyTrailService($this->db))->affectedIds($clinic, array_column($rows, 'id'));
        foreach ($rows as $key=>$row) {
            if (isset($affected[$row['id']])) $rows[$key]['source_review'] = true;
        }
        return compact('rows', 'count', 'page', 'pages') + [
            'currency' => $unit, 'total' => (string) $summary['eligible_total'],
            'uncertain' => (bool) $summary['has_uncertain'], 'incompatible' => (bool) $summary['has_incompatible'],
        ];
    }

    public static function settlementAmounts(array $rows, string $kind, string $baseCurrency): array
    {
        $amounts = [];
        foreach ($rows as $row) {
            $currency = ProviderCurrencySummary::currency($row['currency']);
            if (!$row['history_unknown'] && $currency !== 'UNKNOWN'
                && ($kind === 'provider' || $currency === $baseCurrency) && (float) $row['remaining'] > 0) {
                $amounts[(int) $row['id']] = ProviderCurrencySummary::native($row['remaining'], $currency);
            }
        }
        return $amounts;
    }

    public function statement(int $clinic, string $kind, int|string $account, string $start, string $end, string $baseCurrency, bool $withSettlements = false,
        ?int $page = null, int $eventPage = 1, string $currency = '', ?callable $emit = null): array
    {
        return $this->snapshot(fn() => $this->readStatement($clinic, $kind, $account, $start, $end,
            $baseCurrency, $withSettlements, $page, $eventPage, $currency, $emit));
    }

    /** Resolve the heading, historical payee and current action currency in the detail snapshot. */
    public function selectedStatement(int $clinic, string $kind, int $id, ?string $anchor, string $start,
        string $end, bool $withSettlements, ?int $page, int $eventPage, string $currency, ?callable $emit,
        ?string $salaryTag = null, bool $receive = false, bool $distribute = false, bool $explicitEnd = false): array
    {
        return $this->snapshot(function () use ($clinic, $kind, $id, $anchor, $salaryTag, $start, $end, $withSettlements,
            $page, $eventPage, $currency, $emit, $receive, $distribute, $explicitEnd) {
            $account = $this->accounts($clinic, $kind, '', $id, $anchor ?? $end, exactDate: $anchor !== null)[0] ?? null;
            if (!$account || ($kind === 'salary' && $salaryTag !== null
                && !hash_equals(self::salaryTag($clinic, $account['name']), $salaryTag))) {
                return [];
            }
            $scope = $kind === 'salary' ? $account['name'] : (int) $account['id'];
            if ($receive && $kind === 'patient' && $withSettlements && $page !== null && !$emit
                && $start === '' && $end === '9999-12-31') {
                $base = (new FinanceBookedCurrency($this->db))->reportingUnit($clinic) ?? 'UNKNOWN';
                $distribute = $distribute && ReceiptAllocation::correctionsAvailable($this->db);
                $open = $this->openInvoices($clinic, $scope, $base, $page, $distribute);
                if ($distribute) {
                    $open = (new ReceiptAllocation($this->db))->annotateChoices($clinic, $scope, $base,
                        ClinicWorkflowFormatter::forClinic($this->db, $clinic)->currentDate(), $open);
                }
                $statement = ['open_invoices' => $open, 'rows_count' => $open['count'], 'rows_page' => $open['page']];
                return compact('account', 'scope', 'base', 'statement');
            }
            $currentPatient = $kind === 'patient' && !$explicitEnd && $end === '9999-12-31';
            $base = $currentPatient
                ? ((new FinanceBookedCurrency($this->db))->reportingUnit($clinic) ?? 'UNKNOWN')
                : ProviderCurrencySummary::currency((new ClinicSchedulingSettings($this->db))->get($clinic, 'currency'));
            $statement = $this->readStatement($clinic, $kind, $scope, $start, $end, $base,
                $withSettlements, $page, $eventPage, $currency, $emit, $currentPatient);
            if ($kind === 'patient') {
                // An explicit cutoff, even the sentinel date, cannot use today's free funds.
                $current = null;
                if ($currentPatient) {
                    $trail = new MoneyTrailService($this->db, false);
                    $today = ClinicWorkflowFormatter::forClinic($this->db, $clinic)->currentDate();
                    $refunds = ReceiptAllocation::legacyRefundQuery($this->db, $clinic, [$scope])
                        ->orderBy('source_entity_id')->getCompiledSelect();
                    $evidence = new StatementRefundEvidence($clinic, $scope, $this->stream($refunds, self::PAGE_SIZE));
                    $current = FinanceDocumentSummary::statementAccount($statement, $base,
                        $trail->statementReceipts($clinic, $scope, $base, $today, $evidence));
                }
                $statement['patient_balance'] = FinanceDocumentSummary::statementBalance($statement, $current);
                unset($statement['invoice_credit'], $statement['invoice_complete'], $statement['empty_projection']);
            }
            return compact('account', 'scope', 'base', 'statement');
        });
    }

    private function snapshot(callable $read): array
    {
        if ($this->db->transDepth !== 0 || !$this->db->transStatus()) {
            throw new \RuntimeException('Statement requires its own consistent read transaction.');
        }
        if (!$this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') || !$this->db->transBegin()) {
            throw new \RuntimeException('Unable to start statement snapshot.');
        }
        try {
            $result = $read();
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Unable to finish statement snapshot.');
            }
            return $result;
        } finally {
            if ($this->db->transDepth > 0) {
                $this->db->transRollback();
            }
        }
    }

    private function readStatement(int $clinic, string $kind, int|string $account, string $start, string $end, string $baseCurrency, bool $withSettlements = false,
        ?int $page = null, int $eventPage = 1, string $currency = '', ?callable $emit = null, bool $currentPatient = false): array
    {
        if ($emit && $page !== null) {
            throw new \InvalidArgumentException('Export requires complete statement scope.');
        }
        $cash = new FinanceCashReadService($this->db, viewSupplierSalaries: $this->viewSupplierSalaries);
        $scope = [$kind, $account];
        $start = $start ?: '1000-01-01';
        $keys = $cash->statementKeys($clinic, $start, $end, $scope);
        [$closing, $closingGap] = $this->positions($clinic, $kind, $account, $end);
        $positions = "SELECT 1 final_position, c.* FROM ({$closing}) c";
        $openingGap = false;
        if ($start !== '1000-01-01') {
            $previous = (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
            [$opening, $openingGap] = $this->positions($clinic, $kind, $account, $previous);
            $positions .= " UNION ALL SELECT 0, o.* FROM ({$opening}) o";
        }

        // A historical edit can leave an opening-only obligation. Prefer the closing
        // identity when both exist, and propagate missing evidence before summing.
        $unit = FinanceBookedCurrency::normalizedUnit('currency');
        $before = $openingGap ? 'NULL' : "IF(currency='UNKNOWN' OR opening_unknown, NULL, opening_amount)";
        $after = $closingGap ? 'NULL' : "IF(currency='UNKNOWN' OR closing_unknown, NULL, closing_amount)";
        $creditColumn = $currentPatient ? ', invoice_credit, active_invoice' : '';
        $closingCredit = $currentPatient ? ', MAX(IF(final_position, invoice_credit, NULL)) invoice_credit, MAX(IF(final_position,active_invoice,0)) active_invoice' : '';
        $creditTotal = $currentPatient ? 'IF(COUNT(invoice_credit) OVER bucket=COUNT(*) OVER bucket,
            SUM(invoice_credit) OVER bucket,NULL) total_credit, SUM(active_invoice) OVER () active_count,' : '';
        $balances = "SELECT id, finance_id, transaction_id, document_date, currency,
                {$before} opening, {$after} closing{$creditColumn} FROM (
            SELECT id, MAX(finance_id) finance_id,
                IF(MAX(final_position),MAX(IF(final_position,transaction_id,NULL)),MAX(transaction_id)) transaction_id,
                IF(MAX(final_position),MAX(IF(final_position,document_date,NULL)),MAX(document_date)) document_date,
                IF(MAX(final_position),MAX(IF(final_position,{$unit},NULL)),MAX({$unit})) currency,
                MAX(IF(final_position,0,history_unknown)) opening_unknown,
                MAX(IF(final_position,history_unknown,0)) closing_unknown,
                SUM(IF(final_position,0,ROUND(COALESCE(remaining,0),2))) opening_amount,
                SUM(IF(final_position,ROUND(COALESCE(remaining,0),2),0)) closing_amount{$closingCredit}
            FROM ({$positions}) dated GROUP BY id) paired";
        // With no opening cutoff each ID occurs once. Keep the expensive
        // evidence expressions behind a non-mergeable derived table.
        if ($start === '1000-01-01') {
            $balances = "SELECT id, finance_id, transaction_id, document_date, currency,
                    {$before} opening, {$after} closing{$creditColumn} FROM (
                SELECT id, finance_id, transaction_id, document_date, {$unit} currency,
                    0 opening_unknown, history_unknown closing_unknown, 0 opening_amount,
                    ROUND(COALESCE(remaining,0),2) closing_amount{$creditColumn}
                FROM ({$closing}) dated LIMIT 18446744073709551615) unpaired";
        }
        $visible = '1';
        if ($start !== '1000-01-01') {
            $day = $this->db->escape($start);
            $visible = "(document_date >= {$day} OR opening IS NULL OR closing IS NULL OR opening<>0 OR closing<>0
                OR id IN (SELECT document_id FROM ({$keys}) activity))";
        }
        // Rank eligible documents first. Keep one summary row per currency even
        // when the requested page contains none of that currency's documents.
        $eligible = $currency === '' ? $visible : "({$visible}) AND currency=" . $this->db->escape($currency);
        $size = self::PAGE_SIZE;
        $requested = max(1, (int) $page);
        $range = $page === null ? 'eligible' :
            "eligible AND FLOOR((seq-1)/{$size})=LEAST({$requested}-1,FLOOR((eligible_count-1)/{$size}))";
        $documents = "SELECT *, ({$range}) include_detail FROM (
            SELECT scoped.*, ROW_NUMBER() OVER (ORDER BY eligible DESC, document_date DESC, id DESC) seq,
                SUM(eligible) OVER () eligible_count,
                ROW_NUMBER() OVER bucket currency_row,
                {$creditTotal}
                IF(COUNT(opening) OVER bucket=COUNT(*) OVER bucket,SUM(opening) OVER bucket,NULL) total_opening,
                IF(COUNT(closing) OVER bucket=COUNT(*) OVER bucket,SUM(closing) OVER bucket,NULL) total_closing,
                IF(COUNT(movement) OVER bucket=COUNT(*) OVER bucket,SUM(movement) OVER bucket,NULL) total_movement
            FROM (SELECT balances.*, closing-opening movement, IF({$eligible},1,0) eligible
                FROM ({$balances}) balances) scoped WINDOW bucket AS (PARTITION BY currency)
            ) ranked WHERE currency_row=1 OR ({$range}) ORDER BY seq";
        $totals = $rows = [];
        $invoiceCredit = [];
        $activeCount = 0;
        $count = $delivered = 0;
        foreach ($this->stream($documents, $page === null ? 150 : $size) as $batch) {
            $detail = [];
            foreach ($batch as $row) {
                $count = (int) $row['eligible_count'];
                if ($row['currency_row'] == 1) {
                    if ($currentPatient) {
                        $invoiceCredit[$row['currency']] = $row['total_credit'];
                        $activeCount = (int)$row['active_count'];
                    }
                    $totals[$row['currency']] = self::amounts([
                        'opening' => $row['total_opening'], 'movement' => $row['total_movement'], 'closing' => $row['total_closing'],
                    ]);
                }
                if ($row['include_detail']) {
                    $detail[] = self::amounts($row) + [
                        'id' => (int) $row['id'], 'finance_id' => (int) $row['finance_id'],
                        'reference' => $row['transaction_id'], 'document_date' => $row['document_date'],
                        'currency' => $row['currency'],
                    ];
                }
            }
            $delivered += count($detail);
            if ($emit && $detail) {
                $emit('rows', $detail);
            } else {
                array_push($rows, ...$detail);
            }
        }
        $number = min($requested, max(1, (int) ceil($count / $size)));
        if ($delivered !== ($page === null ? $count : min($size, $count - ($number - 1) * $size))) {
            throw new \RuntimeException('Incomplete statement documents.');
        }
        unset($batch, $detail);
        if (!$totals && ($openingGap || $closingGap)) {
            $totals['UNKNOWN'] = ['opening' => $openingGap ? null : 0.0, 'movement' => null, 'closing' => $closingGap ? null : 0.0];
        } elseif (!$totals && $kind !== 'provider') {
            $totals[$baseCurrency] = ['opening' => 0.0, 'movement' => 0.0, 'closing' => 0.0];
        }
        ksort($totals);
        $unit = FinanceBookedCurrency::normalizedUnit('unit');
        $eventCounts = [];
        foreach ($this->db->query("SELECT {$unit} code, COUNT(*) n FROM ({$keys}) cash GROUP BY code")->getResultArray() as $row) {
            $eventCounts[$row['code']] = (int) $row['n'];
        }
        $currencies = array_keys($totals + $eventCounts);
        if ($currency !== '') {
            $totals = array_intersect_key($totals, [$currency => true]);
        }
        $eventSql = "SELECT id, source_rank FROM ({$keys}) cash WHERE 1"
            . ($currency === '' ? '' : " AND {$unit}=" . $this->db->escape($currency))
            . ' ORDER BY event_date DESC, source_rank ASC, id DESC';
        $result = compact('totals', 'currencies');
        if ($currentPatient) {
            // A legacy invoice can lack both issuance and creation dates. Never infer a date or alter
            // the dated rows. Compare aggregate coverage, including authoritative transfer dates.
            $sourceCount = $this->db->table('finances')
                ->where(['clinic_id'=>$clinic, 'patient_id'=>$account, 'transaction_type'=>'invoice'])
                ->groupStart()->where('payment_status', null)->orWhere('payment_status !=', 'cancelled')->groupEnd()
                ->countAllResults();
            $result['invoice_credit'] = $invoiceCredit;
            $result['invoice_complete'] = $sourceCount === $activeCount;
            // Use unfiltered counts. An empty page or currency selection proves nothing about the account.
            $result['empty_projection'] = $sourceCount === 0 && $activeCount === 0 && !$invoiceCredit
                && !$openingGap && !$closingGap && !$eventCounts && $count === 0;
        }
        $result['undated_expense_cash'] = $cash->hasUndatedExpenseCash($clinic, $scope);
        $result += ['rows' => $rows, 'rows_count' => $count, 'rows_page' => $number, 'events' => []];
        $count = $currency === '' ? array_sum($eventCounts) : ($eventCounts[$currency] ?? 0);
        $number = max(1, min((int) ceil($count / $size), $eventPage));
        $result['events_count'] = $count;
        $result['events_page'] = $number;
        $offset = $page === null ? 0 : ($number - 1) * $size;
        $batches = $page === null ? $this->eventBatches($eventSql, $count)
            : ($count ? [$this->db->query("{$eventSql} LIMIT {$size} OFFSET {$offset}")->getResultArray()] : []);
        foreach ($batches as $batch) {
            $events = $cash->ledger($clinic, $start, $end, $scope, $batch)['rows'];
            if (count($events) !== count($batch)) {
                throw new \RuntimeException('Incomplete statement events.');
            }
            if ($emit) {
                $emit('events', $events);
            } else {
                array_push($result['events'], ...$events);
            }
            $offset += count($events);
            unset($events, $batch);
        }
        if ($offset !== ($page === null ? $count : min($count, $number * $size))) {
            throw new \RuntimeException('Incomplete statement export.');
        }

        $result['current_settlements'] = [];
        if ($withSettlements && $end === '9999-12-31' && !$closingGap) {
            $current = array_map(static fn(array $row): array => $row + [
                'history_unknown' => $row['closing'] === null, 'remaining' => $row['closing'],
            ], $result['rows']);
            $result['current_settlements'] = self::settlementAmounts($current, $kind, $baseCurrency);
        } elseif ($withSettlements && $result['rows']) {
            [$posted] = $end === '9999-12-31' ? [$closing] : $this->positions($clinic, $kind, $account, '9999-12-31');
            $ids = implode(',', array_column($result['rows'], 'id'));
            $current = $this->db->query("SELECT * FROM ({$posted}) posted WHERE id IN ({$ids})")->getResultArray();
            $result['current_settlements'] = self::settlementAmounts($current, $kind, $baseCurrency);
        }
        if ($result['current_settlements'] && !in_array($kind, ['provider', 'patient'], true)) {
            $actions = (new FinanceObligationReadService($this->db))->payableActions(
                $clinic, array_keys($result['current_settlements']), $kind !== 'supplier' || $this->editSupplierSalaries
            );
            $result['current_settlements'] = array_intersect_key($result['current_settlements'], array_filter($actions));
        }
        return $result;
    }

    /** Sort once and close the cursor before hydrating on the same snapshot. */
    private function eventBatches(string $sql, int $count): \Generator
    {
        if (!$count) {
            return;
        }
        $keys = tmpfile();
        if (!$keys) {
            throw new \RuntimeException('Statement key storage unavailable.');
        }
        try {
            $written = 0;
            foreach ($this->stream($sql, 500) as $batch) {
                $line = json_encode($batch, JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($keys, $line) !== strlen($line)) {
                    throw new \RuntimeException('Statement key write failed.');
                }
                $written += count($batch);
            }
            if ($written !== $count || !fflush($keys) || !rewind($keys)) {
                throw new \RuntimeException('Incomplete statement keys.');
            }
            unset($batch, $line);
            while (($line = fgets($keys)) !== false) {
                yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($keys);
        }
    }

    /** No nested queries while the MySQLi cursor is active. Restore buffering even on a failed write. */
    private function stream(string $sql, int $limit): \Generator
    {
        $mode = $this->db->resultMode;
        $this->db->resultMode = MYSQLI_USE_RESULT;
        try {
            $cursor = $this->db->query($sql);
            $batch = [];
            while ($row = $cursor->getUnbufferedRow('array')) {
                $batch[] = $row;
                if (count($batch) === $limit) {
                    yield $batch;
                    $batch = [];
                }
            }
            if ($this->db->connID->errno !== 0) {
                throw new \RuntimeException('Statement cursor failed.');
            }
            if ($batch) {
                yield $batch;
            }
        } finally {
            $this->db->resultMode = $mode;
            if (!empty($cursor)) {
                $cursor->freeResult();
            }
        }
    }

    private static function amounts(array $row): array
    {
        $values = [];
        foreach (['opening', 'movement', 'closing'] as $field) {
            $values[$field] = $row[$field] === null ? null : round((float) $row[$field], 2);
        }
        return $values;
    }
}
