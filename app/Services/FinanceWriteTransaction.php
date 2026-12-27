<?php

namespace App\Services;

/** Ledger writers own the transaction. Each operation handles its own replay and rollback. */
trait FinanceWriteTransaction
{
    private array $tableExistsCache = [];

    private function table(string $name): string
    {
        return $this->db->escapeIdentifiers($this->db->prefixTable($name));
    }

    private function hasTable(string $table): bool
    {
        return $this->tableExistsCache[$table] ??= $this->db->tableExists($table);
    }

    private function begin(): void
    {
        if ((int) $this->db->transDepth !== 0 || $this->db->transStatus() === false || !$this->db->transBegin()) {
            throw new \RuntimeException('Unable to start finance transaction.');
        }
    }

    private function commit(): void
    {
        if ($this->db->transStatus() === false || !$this->db->transCommit()) {
            throw new \RuntimeException('Unable to commit finance transaction.');
        }
    }

    protected function audit(int $clinicId, int $actorId, string $action, int $financeId, string $description, array $metadata): void
    {
        if ($actorId <= 0 || !$this->db->table('activity_logs')->insert([
            'clinic_id' => $clinicId,
            'user_id' => $actorId,
            'action' => $action,
            'ip_address' => TreasuryWriteGuard::requestIp(),
            'entity_type' => 'finance',
            'entity_id' => $financeId,
            'description' => $description,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => date('Y-m-d H:i:s'),
        ])) {
            throw new \RuntimeException('Unable to record finance audit.');
        }
    }

    public function lockFinance(int $clinicId, int $financeId): ?array
    {
        return $this->db->query('SELECT * FROM ' . $this->table('finances') . ' WHERE clinic_id = ? AND id = ? FOR UPDATE', [$clinicId, $financeId])->getRowArray();
    }
}
