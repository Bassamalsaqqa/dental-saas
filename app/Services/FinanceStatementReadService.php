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

    private function positions(int $clinic, string $kind, int|string $account, string $date, string $baseCurrency): array
    {
        if ($kind === 'provider') {
            $providers = new ProviderPayoutModel($this->db);
            $sql = $providers->datedBalanceProjection($clinic, $date, $account);
            $rows = $this->db->query("SELECT *, unknown AS history_unknown FROM ({$sql}) positions")->getResultArray();

            // Older finance audit entries provide no previous provider ID when an allocation was removed.
            return [$rows, $providers->countPossibleHistoricalAllocationEdits($clinic, $date, $account) > 0];
        }

        $obligations = new FinanceObligationReadService($this->db);
        $sql = $obligations->projection($clinic, $date, $kind === 'patient');
        $scope = $kind === 'patient' ? 'patient_id' : 'supplier_id';
        $employees = new FinanceEmployeePayees($this->db);
        $condition = match ($kind) {
            'employee' => "expense_category='salaries' AND " . $employees->scope($clinic, 'positions.id', (int) $account),
            'salary' => "expense_category='salaries' AND supplier_id IS NULL AND BINARY counterparty_name = BINARY ? AND "
                . $employees->scope($clinic, 'positions.id', null),
            default => "{$scope}=?",
        };
        $rows = $this->db->query("SELECT id, id finance_id, transaction_id,
                COALESCE(transaction_date,DATE(created_at)) document_date,
                CASE WHEN payment_status='cancelled' THEN 0 ELSE remaining END remaining,
                history_unknown, booked_currency currency
            FROM ({$sql}) positions WHERE {$condition}", $kind === 'employee' ? [] : [$account])->getResultArray();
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

    public function statement(int $clinic, string $kind, int|string $account, string $start, string $end, string $baseCurrency, bool $withSettlements = false): array
    {
        if ($this->db->transDepth !== 0 || !$this->db->transStatus()) {
            throw new \RuntimeException('Statement requires its own consistent read transaction.');
        }
        if (!$this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') || !$this->db->transBegin()) {
            throw new \RuntimeException('Unable to start statement snapshot.');
        }
        try {
            $result = $this->readStatement($clinic, $kind, $account, $start, $end, $baseCurrency, $withSettlements);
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

    private function readStatement(int $clinic, string $kind, int|string $account, string $start, string $end, string $baseCurrency, bool $withSettlements = false): array
    {
        // Without a lower bound every document belongs to the statement, including settled ones.
        [$opening, $openingGap] = [[], false];
        if ($start === '' || $start === '1000-01-01') {
            $start = '1000-01-01';
        } else {
            $previous = (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
            [$opening, $openingGap] = $this->positions($clinic, $kind, $account, $previous, $baseCurrency);
        }
        [$closing, $closingGap] = $this->positions($clinic, $kind, $account, $end, $baseCurrency);
        // Current actions use all posted payments, even on a historical statement.
        $settlements = [];
        if ($withSettlements) {
            $posted = $end === '9999-12-31' ? $closing
                : $this->positions($clinic, $kind, $account, '9999-12-31', $baseCurrency)[0];
            $settlements = $this->settlementAmounts($posted, $kind, $baseCurrency);
        }
        $cash = new FinanceCashReadService($this->db);
        $events = $cash->accountEvents($clinic, $start, $end, $kind, $account);
        $eventDocuments = array_fill_keys(array_column($events, $kind === 'provider' ? 'provider_payout_id' : 'finance_id'), true);
        $before = array_column($opening, null, 'id');
        $after = array_column($closing, null, 'id');
        $rows = [];
        $totals = [];
        foreach ($after + $before as $id => $row) {
            $code = ProviderCurrencySummary::currency($row['currency']);
            $unknownCurrency = $code === 'UNKNOWN';
            $openingValue = $openingGap || $unknownCurrency || !empty($before[$id]['history_unknown'])
                ? null : round((float) ($before[$id]['remaining'] ?? 0), 2);
            $closingValue = $closingGap || $unknownCurrency || !empty($after[$id]['history_unknown'])
                ? null : round((float) ($after[$id]['remaining'] ?? 0), 2);
            $values = [
                'opening' => $openingValue,
                'movement' => $openingValue === null || $closingValue === null ? null : round($closingValue - $openingValue, 2),
                'closing' => $closingValue,
            ];
            $totals[$code] ??= ['opening' => 0.0, 'movement' => 0.0, 'closing' => 0.0];
            foreach ($values as $field => $value) {
                $total = $totals[$code][$field];
                $totals[$code][$field] = $total === null || $value === null ? null : round($total + $value, 2);
            }
            if ($row['document_date'] < $start && $openingValue === 0.0 && $closingValue === 0.0 && !isset($eventDocuments[$id])) {
                continue;
            }
            $rows[] = $values + [
                'id' => (int) $id,
                'finance_id' => (int) $row['finance_id'],
                'reference' => $row['transaction_id'],
                'document_date' => $row['document_date'],
                'currency' => $code,
            ];
        }
        if (!$totals && ($openingGap || $closingGap)) {
            $totals['UNKNOWN'] = ['opening' => $openingGap ? null : 0.0, 'movement' => null, 'closing' => $closingGap ? null : 0.0];
        } elseif (!$totals && $kind !== 'provider') {
            $totals[$baseCurrency] = ['opening' => 0.0, 'movement' => 0.0, 'closing' => 0.0];
        }
        ksort($totals);
        usort($rows, static fn(array $a, array $b): int => [$b['document_date'], $b['id']] <=> [$a['document_date'], $a['id']]);
        return ['current_settlements' => $settlements, 'totals' => $totals, 'rows' => $rows, 'events' => $events, 'undated_expense_cash' => $cash->hasUndatedExpenseCash($clinic, [$kind, $account])];
    }
}
