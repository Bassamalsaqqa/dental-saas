<?php

namespace App\Services;

use App\Models\ProviderPayoutModel;
use CodeIgniter\Database\BaseConnection;

/** Composes two dated positions over the same obligations used by Finance reports. */
final class FinanceStatementReadService
{
    public const PAGE_SIZE = 100;

    public function __construct(private BaseConnection $db)
    {
    }

    private function salaryAccounts(int $clinic, ?string $asOf)
    {
        $employees = new FinanceEmployeePayees($this->db);
        if ($asOf === null) {
            $builder = $this->db->table('finances')->where('clinic_id', $clinic)->where('transaction_type', 'expense');
        } else {
            $projection = (new FinanceObligationReadService($this->db))->projection($clinic, $asOf, false);
            $builder = $this->db->query("SELECT id, counterparty_name FROM ({$projection}) historical
                WHERE expense_category='salaries' AND supplier_id IS NULL AND " . $employees->scope($clinic, 'historical.id', null));
            return $builder->getResultArray();
        }
        return $builder->where('expense_category', 'salaries')
            ->where('supplier_id', null)->where($employees->scope($clinic, 'finances.id', null), null, false)
            ->where("TRIM(COALESCE(counterparty_name, '')) <> ''", null, false);
    }

    public function accounts(int $clinic, string $kind, string $query, ?int $id = null, ?string $asOf = null,
        int $offset = 0, int $limit = self::PAGE_SIZE): array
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
                $found = [];
                foreach ($this->salaryAccounts($clinic, $asOf) as $row) {
                    $name = (string) $row['counterparty_name'];
                    if (trim($name) === '' || ($id !== null && (int) $row['id'] !== $id)
                        || ($query !== '' && mb_stripos($name, $query) === false)) {
                        continue;
                    }
                    $entry = ['id' => (int) $row['id'], 'name' => $name];
                    if (!isset($found[$name]) || $entry['id'] < $found[$name]['id']) {
                        $found[$name] = $entry;
                    }
                }
                ksort($found, SORT_STRING);
                if ($found) {
                    return array_slice(array_values($found), $offset, $limit);
                }
                // A later salary can be the selected account even when its period has no documents.
            }
            $builder = $this->salaryAccounts($clinic, null);
            if ($id !== null) {
                return $builder->select('id, counterparty_name name')->where('id', $id)->get()->getResultArray();
            }
            if ($query !== '') {
                $builder->like('counterparty_name', $query);
            }
            return $builder->select('MIN(id) id, MIN(counterparty_name) name', false)
                ->groupBy('BINARY counterparty_name', false)->orderBy('name')->orderBy('id')
                ->limit($limit, $offset)->get()->getResultArray();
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
        $sql = $obligations->projection($clinic, $date, $kind === 'patient');
        $scope = $kind === 'patient' ? 'patient_id' : 'supplier_id';
        $employees = new FinanceEmployeePayees($this->db);
        $value = $this->db->escape($account);
        $condition = match ($kind) {
            'employee' => "expense_category='salaries' AND " . $employees->scope($clinic, 'positions.id', (int) $account),
            'salary' => "expense_category='salaries' AND supplier_id IS NULL AND BINARY counterparty_name = BINARY {$value} AND "
                . $employees->scope($clinic, 'positions.id', null),
            default => "{$scope}={$value}",
        };
        $rows = "SELECT id, id finance_id, transaction_id,
                COALESCE(transaction_date,DATE(created_at)) document_date,
                CASE WHEN payment_status='cancelled' THEN 0 ELSE remaining END remaining,
                history_unknown, booked_currency currency
            FROM ({$sql}) positions WHERE {$condition}";
        return [$rows, !in_array($kind, ['patient', 'employee'], true) && $obligations->missingPayableHistory($clinic, $date, $kind, $account) > 0];
    }

    private function settlementAmounts(array $rows, string $kind, string $baseCurrency): array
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
        if ($this->db->transDepth !== 0 || !$this->db->transStatus()) {
            throw new \RuntimeException('Statement requires its own consistent read transaction.');
        }
        if (!$this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') || !$this->db->transBegin()) {
            throw new \RuntimeException('Unable to start statement snapshot.');
        }
        try {
            $result = $this->readStatement($clinic, $kind, $account, $start, $end, $baseCurrency, $withSettlements, $page, $eventPage, $currency, $emit);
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
        ?int $page = null, int $eventPage = 1, string $currency = '', ?callable $emit = null): array
    {
        if ($emit && $page !== null) {
            throw new \InvalidArgumentException('Export requires complete statement scope.');
        }
        $cash = new FinanceCashReadService($this->db);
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
        $unit = self::unit('currency');
        $before = $openingGap ? 'NULL' : "IF(currency='UNKNOWN' OR opening_unknown, NULL, opening_amount)";
        $after = $closingGap ? 'NULL' : "IF(currency='UNKNOWN' OR closing_unknown, NULL, closing_amount)";
        $balances = "SELECT id, finance_id, transaction_id, document_date, currency,
                {$before} opening, {$after} closing FROM (
            SELECT id, MAX(finance_id) finance_id,
                IF(MAX(final_position),MAX(IF(final_position,transaction_id,NULL)),MAX(transaction_id)) transaction_id,
                IF(MAX(final_position),MAX(IF(final_position,document_date,NULL)),MAX(document_date)) document_date,
                IF(MAX(final_position),MAX(IF(final_position,{$unit},NULL)),MAX({$unit})) currency,
                MAX(IF(final_position,0,history_unknown)) opening_unknown,
                MAX(IF(final_position,history_unknown,0)) closing_unknown,
                SUM(IF(final_position,0,ROUND(COALESCE(remaining,0),2))) opening_amount,
                SUM(IF(final_position,ROUND(COALESCE(remaining,0),2),0)) closing_amount
            FROM ({$positions}) dated GROUP BY id) paired";
        $visible = '1';
        if ($start !== '1000-01-01') {
            $day = $this->db->escape($start);
            $visible = "(document_date >= {$day} OR opening IS NULL OR closing IS NULL OR opening<>0 OR closing<>0
                OR id IN (SELECT document_id FROM ({$keys}) activity))";
        }
        $totals = $counts = [];
        $summary = "SELECT currency, SUM({$visible}) visible_count,
                IF(COUNT(opening)=COUNT(*),SUM(opening),NULL) opening,
                IF(COUNT(closing)=COUNT(*),SUM(closing),NULL) closing,
                IF(COUNT(closing-opening)=COUNT(*),SUM(closing-opening),NULL) movement
            FROM ({$balances}) balances GROUP BY currency";
        foreach ($this->db->query($summary)->getResultArray() as $row) {
            $counts[$row['currency']] = (int) $row['visible_count'];
            $totals[$row['currency']] = self::amounts($row);
        }
        if (!$totals && ($openingGap || $closingGap)) {
            $totals['UNKNOWN'] = ['opening' => $openingGap ? null : 0.0, 'movement' => null, 'closing' => $closingGap ? null : 0.0];
        } elseif (!$totals && $kind !== 'provider') {
            $totals[$baseCurrency] = ['opening' => 0.0, 'movement' => 0.0, 'closing' => 0.0];
        }
        ksort($totals);
        $unit = self::unit('unit');
        $eventCounts = [];
        foreach ($this->db->query("SELECT {$unit} code, COUNT(*) n FROM ({$keys}) cash GROUP BY code")->getResultArray() as $row) {
            $eventCounts[$row['code']] = (int) $row['n'];
        }
        $currencies = array_keys($totals + $eventCounts);
        $filter = '';
        if ($currency !== '') {
            $totals = array_intersect_key($totals, [$currency => true]);
            $filter = ' AND currency=' . $this->db->escape($currency);
        }
        $documents = "SELECT *, closing-opening movement FROM ({$balances}) balances WHERE {$visible}{$filter}
            ORDER BY document_date DESC, id DESC";
        $eventSql = "SELECT id, source_rank FROM ({$keys}) cash WHERE 1"
            . ($currency === '' ? '' : " AND {$unit}=" . $this->db->escape($currency))
            . ' ORDER BY event_date DESC, source_rank ASC, id DESC';
        $result = compact('totals', 'currencies');
        $result['undated_expense_cash'] = $cash->hasUndatedExpenseCash($clinic, $scope);
        foreach (['rows' => [$documents, $counts, $page], 'events' => [$eventSql, $eventCounts, $eventPage]] as $section => [$sql, $sizes, $requested]) {
            $count = $currency === '' ? array_sum($sizes) : ($sizes[$currency] ?? 0);
            $number = max(1, min((int) ceil($count / self::PAGE_SIZE), (int) $requested));
            $result[$section . '_count'] = $count;
            $result[$section . '_page'] = $number;
            $result[$section] = [];
            $offset = $page === null ? 0 : ($number - 1) * self::PAGE_SIZE;
            $limit = $page === null ? 500 : self::PAGE_SIZE;
            $batches = $section === 'rows' && $page === null
                ? $this->streamDocuments($sql, $limit)
                : $this->pages($sql, $offset, $limit, $count, $page !== null);
            foreach ($batches as $batch) {
                $batch = $section === 'events'
                    ? $cash->ledger($clinic, $start, $end, $scope, $batch)['rows']
                    : array_map(static fn(array $row): array => self::amounts($row) + [
                        'id' => (int) $row['id'], 'finance_id' => (int) $row['finance_id'],
                        'reference' => $row['transaction_id'], 'document_date' => $row['document_date'],
                        'currency' => $row['currency'],
                    ], $batch);
                if ($emit) {
                    $emit($section, $batch);
                } else {
                    array_push($result[$section], ...$batch);
                }
                $offset += count($batch);
            }
            if ($page === null && $offset !== $count) {
                throw new \RuntimeException('Incomplete statement export.');
            }
        }

        $result['current_settlements'] = [];
        if ($withSettlements && $end === '9999-12-31' && !$closingGap) {
            $current = array_map(static fn(array $row): array => $row + [
                'history_unknown' => $row['closing'] === null, 'remaining' => $row['closing'],
            ], $result['rows']);
            $result['current_settlements'] = $this->settlementAmounts($current, $kind, $baseCurrency);
        } elseif ($withSettlements && $result['rows']) {
            [$posted] = $end === '9999-12-31' ? [$closing] : $this->positions($clinic, $kind, $account, '9999-12-31');
            $ids = implode(',', array_column($result['rows'], 'id'));
            $current = $this->db->query("SELECT * FROM ({$posted}) posted WHERE id IN ({$ids})")->getResultArray();
            $result['current_settlements'] = $this->settlementAmounts($current, $kind, $baseCurrency);
        }
        return $result;
    }

    private function pages(string $sql, int $offset, int $limit, int $count, bool $single): \Generator
    {
        while ($offset < $count) {
            $batch = $this->db->query("{$sql} LIMIT {$limit} OFFSET {$offset}")->getResultArray();
            if (count($batch) !== min($limit, $count - $offset)) {
                throw new \RuntimeException('Incomplete statement batch.');
            }
            yield $batch;
            if ($single) {
                break;
            }
            $offset += $limit;
        }
    }

    /** No nested queries while the MySQLi cursor is active. Restore buffering even on a failed write. */
    private function streamDocuments(string $sql, int $limit): \Generator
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

    private static function unit(string $column): string
    {
        return "IF(BINARY UPPER(TRIM({$column})) REGEXP '^[A-Z]{3}$', UPPER(TRIM({$column})), 'UNKNOWN')";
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
