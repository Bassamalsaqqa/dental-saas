<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

final class FinanceEmployeePayees
{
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
            FROM ($positions) b WHERE expense_category='salaries' AND $scope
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
