<?php

namespace App\Services;

use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Libraries\StudioContext;
use CodeIgniter\Database\BaseConnection;

final class FinanceEmployeePayees
{
    private const PAGE_SIZE = 100;
    private const SEARCH_PREFIX = 'finance_employee_search_';

    public function __construct(private BaseConnection $db)
    {
    }

    public function ready(): bool
    {
        $schema = new StagedEvidenceSchema($this->db);
        if (!$schema->ready(StagedEvidenceSchema::PAYEES)) {
            return false;
        }
        if (!$schema->ready(StagedEvidenceSchema::EMPLOYEES)) {
            throw new \RuntimeException('Employee association has no directory.');
        }
        return true;
    }

    public function writable(): bool
    {
        return config('ClinicOperations')->employeeSalaryPayees && $this->ready();
    }

    public function directory(int $clinicId, bool $activeOnly = false)
    {
        $query = $this->db->table('clinic_employees')->where('clinic_id', $clinicId);
        return $activeOnly ? $query->where('is_active', 1) : $query;
    }

    /** Only opaque, short-lived references travel in navigation and return URLs. */
    public static function rememberSearch(object $session, string $term): string
    {
        $keys = array_filter($session->getTempKeys(), static fn($key) => str_starts_with($key, self::SEARCH_PREFIX));
        foreach (array_slice($keys, 0, -15) as $key) {
            $session->removeTempdata($key);
        }
        $ref = bin2hex(random_bytes(16));
        $session->setTempdata(self::SEARCH_PREFIX . $ref, [
            'context' => StudioContext::marker($session), 'term' => $term,
        ], 600);
        return $ref;
    }

    public static function directoryQuery(array $input): array
    {
        $ref = $input['search_ref'] ?? null;
        $page = $input['page'] ?? null;
        return array_filter([
            'search_ref' => is_string($ref) && preg_match('/^[a-f0-9]{32}$/D', $ref) ? $ref : null,
            'page' => is_string($page) && preg_match('/^[1-9][0-9]{0,8}$/D', $page) && (int) $page > 1 ? $page : null,
        ]);
    }

    public function directoryPage(int $clinicId, array $query): array
    {
        $term = '';
        if (isset($query['search_ref'])) {
            $saved = session()->getTempdata(self::SEARCH_PREFIX . $query['search_ref']);
            if (($saved['context'] ?? null) !== StudioContext::marker()) {
                return ['expired' => true];
            }
            $term = $saved['term'];
        }
        $rows = $this->directory($clinicId);
        if ($term !== '') {
            $rows->groupStart()->like('display_name', $term)->orLike('reference_code', $term)->groupEnd();
        }
        $total = (clone $rows)->countAllResults();
        $page = min((int) ($query['page'] ?? 1), max(1, (int) ceil($total / self::PAGE_SIZE)));
        $employees = $rows->orderBy('is_active', 'DESC')->orderBy('display_name')->orderBy('employee_id')
            ->get(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE)->getResultArray();
        foreach ($employees as $i => $row) {
            $employees[$i]['record_revision'] = RecordRevision::of('employee-status', $row);
        }
        $more = $page * self::PAGE_SIZE < $total;
        return compact('term', 'employees', 'page', 'more') + ['search_ref' => $query['search_ref'] ?? null];
    }

    /** Return false for a missing or foreign employee. Compare all reviewed fields under the payroll row lock. */
    public function changeStatus(int $clinicId, int $id, int $active, string $revision): bool
    {
        if ($this->db->transDepth || !$this->db->transBegin()) {
            throw new \RuntimeException('Unable to start employee update.');
        }
        try {
            $scope = $this->directory($clinicId)->where('employee_id', $id);
            $row = $this->db->query((clone $scope)->getCompiledSelect() . ' FOR UPDATE')->getRowArray();
            if ($row) {
                RecordRevision::check($revision, RecordRevision::of('employee-status', $row));
                if ((int) $row['is_active'] === $active) {
                    throw new RecordChanged();
                }
                if (!$scope->update(['is_active' => $active]) || $this->db->affectedRows() !== 1) {
                    throw new \RuntimeException('Unable to change employee status.');
                }
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Unable to confirm employee update.');
            }
            return (bool) $row;
        } catch (\Throwable $e) {
            if ($this->db->transDepth) {
                $this->db->transRollback();
            }
            throw $e;
        }
    }

    public function create(int $clinicId, int $actorId, string $name): bool
    {
        return $this->db->table('clinic_employees')->insert([
            'clinic_id' => $clinicId, 'display_name' => $name,
            'reference_code' => strtoupper(bin2hex(random_bytes(5))), 'created_by' => $actorId,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** All posted payroll bills, using the statement's settlement, currency and cancellation rules. */
    public function salarySummary(int $clinic, int $employee): array
    {
        $positions = (new FinanceObligationReadService($this->db))->projection($clinic, '9999-12-31', false);
        $scope = $this->scope($clinic, 'b.id', $employee);
        $unit = FinanceBookedCurrency::normalizedUnit('booked_currency');
        return $this->db->query("SELECT {$unit} currency,
            IF({$unit}='UNKNOWN' OR MAX(history_unknown), NULL, SUM(settled_total)) paid,
            IF({$unit}='UNKNOWN' OR MAX(history_unknown), NULL, SUM(remaining)) outstanding
            FROM ($positions) b WHERE LOWER(TRIM(expense_category))='salaries' AND $scope
            AND COALESCE(payment_status,'') <> 'cancelled'
            GROUP BY currency ORDER BY currency")->getResultArray();
    }

    public function hasAssociations(int $clinicId): bool
    {
        return $this->db->table('finance_employee_payees')->where('clinic_id', $clinicId)->countAllResults() > 0;
    }

    public function claim(int $clinicId, int $actorId, int $employeeId, string $key, string $fingerprint): array
    {
        if (!$this->writable() || $clinicId <= 0 || $actorId <= 0 || $employeeId <= 0
            || $this->db->transDepth !== 1 || !preg_match('/^[0-9a-f]{32}$/D', $key)) {
            throw new \DomainException(lang('Finance.employeeSelectionUnavailable'));
        }
        $employeeQuery = $this->directory($clinicId)->where('employee_id', $employeeId)->getCompiledSelect();
        $employee = $this->db->query($employeeQuery . ' FOR UPDATE')->getRowArray();
        $claimQuery = $this->db->table('finance_employee_payees')->where('clinic_id', $clinicId)
            ->where('recorded_by', $actorId)->where('request_key', $key)->getCompiledSelect();
        $claim = $this->db->query($claimQuery . ' FOR UPDATE')->getRowArray();
        if ($claim) {
            if ((int) $claim['employee_id'] !== $employeeId || !hash_equals($claim['request_fingerprint'], $fingerprint)) {
                throw new FinanceSettlementConflict('EMPLOYEE_PAYEE_REQUEST_CONFLICT');
            }
            return ['replayed' => true, 'finance_id' => (int) $claim['finance_id']];
        }
        if (!$employee || (int) $employee['is_active'] !== 1) {
            throw new \DomainException(lang('Finance.employeeSelectionUnavailable'));
        }
        return ['replayed' => false, 'record' => [
            'clinic_id' => $clinicId, 'recorded_by' => $actorId, 'employee_id' => $employeeId,
            'display_name_snapshot' => $employee['display_name'], 'request_key' => $key,
            'request_fingerprint' => $fingerprint, 'recorded_at' => gmdate('Y-m-d H:i:s'),
        ]];
    }

    public function attach(int $financeId, array $claim): void
    {
        if ($this->db->transDepth !== 1 || !$this->db->table('finance_employee_payees')
            ->insert(['finance_id' => $financeId] + $claim['record'])) {
            throw new \RuntimeException('Unable to save employee association.');
        }
    }

    public function bill(int $clinicId, int $financeId): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        return $this->db->table('finance_employee_payees')->where('clinic_id', $clinicId)
            ->where('finance_id', $financeId)->get()->getRowArray();
    }

    public function scope(int $clinicId, string $financeId, ?int $employeeId): string
    {
        if (!$this->ready()) {
            return $employeeId === null ? '1=1' : '1=0';
        }
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('finance_employee_payees'));
        $exists = "EXISTS (SELECT 1 FROM {$table} ep WHERE ep.clinic_id={$clinicId} AND ep.finance_id={$financeId}";
        return $employeeId === null ? "NOT {$exists})" : "{$exists} AND ep.employee_id={$employeeId})";
    }
}
