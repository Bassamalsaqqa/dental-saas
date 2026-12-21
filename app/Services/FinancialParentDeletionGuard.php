<?php

namespace App\Services;

use CodeIgniter\Database\ConnectionInterface;
use Config\Database;

class FinancialParentDeletionException extends \DomainException {}
class FinancialParentHasHistoryException extends FinancialParentDeletionException {}
class FinancialParentNotFoundException extends FinancialParentDeletionException {}

class FinancialParentDeletionGuard
{
    private ConnectionInterface $db;
    private array $tableExistsCache = [];
    private bool $ownsTransaction = false;

    public function __construct(?ConnectionInterface $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    /**
     * Rejects physical clinic deletion before transactions or destructive callbacks.
     */
    public function deleteClinic(int $clinicId, callable $operation): mixed
    {
        if ($clinicId <= 0) {
            throw new FinancialParentNotFoundException('Invalid clinic ID.');
        }
        // Never invoke destructive callbacks, even for apparently unused clinics.
        throw new FinancialParentDeletionException('Physical clinic deletion is disabled; suspend the clinic instead.');
    }

    /**
     * Executes guarded deletion for a patient.
     * Takes clinic lock then target patient lock with clinic_id FOR UPDATE.
     * Fails closed on any linked history or incomplete probe.
     * Rolls back all operations if any step fails or audit returns false.
     */
    public function deletePatient(int $clinicId, int $patientId, callable $operation): mixed
    {
        if ($clinicId <= 0 || $patientId <= 0) {
            throw new FinancialParentNotFoundException('Invalid clinic or patient ID.');
        }

        $this->begin();

        try {
            $patient = $this->assertPatientCanBeDeleted($clinicId, $patientId);
            $result = $operation($patient);
            if ($result === false) {
                throw new \RuntimeException('Patient deletion operation failed.');
            }

            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * Executes guarded deletion for an examination.
     * Takes clinic lock then target examination lock with clinic_id FOR UPDATE.
     * Fails closed if examination has direct finance records or clinical charge lines with finance_id IS NOT NULL.
     * Rolls back all operations if any step fails.
     */
    public function deleteExamination(int $clinicId, int $examinationId, callable $operation): mixed
    {
        if ($clinicId <= 0 || $examinationId <= 0) {
            throw new FinancialParentNotFoundException('Invalid clinic or examination ID.');
        }

        $this->begin();

        try {
            $examination = $this->assertExaminationCanBeDeleted($clinicId, $examinationId);
            $result = $operation($examination);
            if ($result === false) {
                throw new \RuntimeException('Examination deletion operation failed.');
            }

            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * Rejects physical clinic deletion until an approved offboarding contract exists.
     */
    public function assertClinicCanBeDeleted(int $clinicId): void
    {
        if ($clinicId <= 0) {
            throw new FinancialParentNotFoundException('Invalid clinic ID.');
        }
        throw new FinancialParentDeletionException('Physical clinic deletion is disabled; suspend the clinic instead.');
    }

    /**
     * Reject physical removal of a patient with retained history.
     * Lock ordering: clinic row FOR UPDATE -> target patient FOR UPDATE -> first nonlocking financial-history probe.
     */
    public function assertPatientCanBeDeleted(int $clinicId, int $patientId): array
    {
        $this->requireOwnedTransaction();
        if ($clinicId <= 0 || $patientId <= 0) {
            throw new FinancialParentNotFoundException('Invalid clinic or patient ID.');
        }

        // 1. Lock clinic row first
        $clinic = $this->db->query(
            'SELECT id FROM ' . $this->table('clinics') . ' WHERE id = ? FOR UPDATE',
            [$clinicId]
        )->getRowArray();

        if (!$clinic) {
            throw new FinancialParentNotFoundException("Clinic {$clinicId} not found.");
        }

        // 2. Lock target patient with clinic_id
        $patient = $this->db->query(
            'SELECT * FROM ' . $this->table('patients') . ' WHERE id = ? AND clinic_id = ? FOR UPDATE',
            [$patientId, $clinicId]
        )->getRowArray();

        if (!$patient || (int) ($patient['clinic_id'] ?? 0) !== $clinicId) {
            throw new FinancialParentNotFoundException("Patient {$patientId} not found in clinic {$clinicId}.");
        }

        // 3. Direct finances.patient_id
        $directFinance = $this->db->query(
            'SELECT id FROM ' . $this->table('finances') . ' WHERE clinic_id = ? AND patient_id = ? ORDER BY id LIMIT 1',
            [$clinicId, $patientId]
        )->getRowArray();

        if ($directFinance !== null) {
            throw new FinancialParentHasHistoryException("Cannot delete patient {$patientId} with linked financial records.");
        }

        foreach ($this->patientHistoryPredicates() as $table => $predicate) {
            $probe = $this->db->query(
                'SELECT 1 FROM ' . $this->table($table) . " WHERE clinic_id = ? AND {$predicate} LIMIT 1",
                [$clinicId, $patientId]
            );
            if (!$probe || !$this->db->transStatus()) {
                throw new \RuntimeException('Unable to verify patient history.');
            }
            if ($probe->getRowArray() !== null) {
                throw new FinancialParentHasHistoryException('Patient has linked records.');
            }
        }
        return $patient;
    }

    private function patientHistoryPredicates(): iterable
    {
        // Probe retained rows regardless of status, billing or soft deletion.
        // Exam/signature and contract roots also retain addenda and frozen consent.
        foreach ([
            ...($this->hasTable('patient_examination_summary') ? ['patient_examination_summary'] : []),
            'clinical_charge_lines', 'appointments', 'appointment_contact_notes',
            'examinations', 'examination_note_signatures', 'prescriptions', 'treatments',
            'clinical_procedures', 'odontograms', 'patient_odontogram_snapshots',
            'treatment_contracts', 'patient_whatsapp', 'whatsapp_optouts',
            'finance_checkout_requests', 'invoice_corrections', 'invoice_correction_approvals',
            'invoice_credit_applications', 'invoice_replacement_links', 'provider_payouts',
            'file_attachments', 'activity_logs',
        ] as $table) {
            yield $table => match ($table) {
                'file_attachments' => "entity_id = ? AND entity_type = 'patient'",
                'activity_logs' => "entity_id = ? AND entity_type = 'patient' AND action <> 'create'",
                default => 'patient_id = ?',
            };
        }
    }

    /**
     * Asserts that an examination can be physically deleted without violating financial history constraints.
     * Lock ordering: clinic row FOR UPDATE -> target examination FOR UPDATE -> first nonlocking financial-history probe.
     */
    public function assertExaminationCanBeDeleted(int $clinicId, int $examinationId): array
    {
        $this->requireOwnedTransaction();
        if ($clinicId <= 0 || $examinationId <= 0) {
            throw new FinancialParentNotFoundException('Invalid clinic or examination ID.');
        }

        // 1. Lock clinic row first
        $clinic = $this->db->query(
            'SELECT id FROM ' . $this->table('clinics') . ' WHERE id = ? FOR UPDATE',
            [$clinicId]
        )->getRowArray();

        if (!$clinic) {
            throw new FinancialParentNotFoundException("Clinic {$clinicId} not found.");
        }

        // 2. Lock target examination with clinic_id
        $examination = $this->db->query(
            'SELECT * FROM ' . $this->table('examinations') . ' WHERE id = ? AND clinic_id = ? FOR UPDATE',
            [$examinationId, $clinicId]
        )->getRowArray();

        if (!$examination || (int) ($examination['clinic_id'] ?? 0) !== $clinicId) {
            throw new FinancialParentNotFoundException("Examination {$examinationId} not found in clinic {$clinicId}.");
        }

        // 3. Direct finances.examination_id
        $directFinance = $this->db->query(
            'SELECT id FROM ' . $this->table('finances') . ' WHERE clinic_id = ? AND examination_id = ? ORDER BY id LIMIT 1',
            [$clinicId, $examinationId]
        )->getRowArray();

        if ($directFinance !== null) {
            throw new FinancialParentHasHistoryException("Cannot delete examination {$examinationId} with linked financial records.");
        }

        // 4. clinical_charge_lines.examination_id where finance_id IS NOT NULL (multi-exam invoice parent may have NULL examination_id)
        foreach ($this->examinationHistoryPredicates() as $table => $predicate) {
            $linkedCharge = $this->db->query(
                'SELECT id FROM ' . $this->table($table) . " WHERE clinic_id = ? AND {$predicate} ORDER BY id LIMIT 1",
                [$clinicId, $examinationId]
            )->getRowArray();

            if ($linkedCharge !== null) {
                throw new FinancialParentHasHistoryException("Cannot delete examination {$examinationId} with clinical charge lines linked to financial records.");
            }
        }
        return $examination;
    }

    private function examinationHistoryPredicates(): iterable
    {
        if ($this->hasTable('clinical_charge_lines')) {
            yield 'clinical_charge_lines' => 'examination_id = ? AND finance_id IS NOT NULL';
        }
    }

    /** Read-only hint for Details. Always repeat the authoritative probes under lock on DELETE. */
    public function canReviewRemoval(string $module, int $clinicId, int $id): bool
    {
        if ($clinicId <= 0 || $id <= 0) {
            return false;
        }
        $predicates = match ($module) {
            'patients' => ['finances' => 'patient_id = ?', ...$this->patientHistoryPredicates()],
            'examinations' => ['finances' => 'examination_id = ?', ...$this->examinationHistoryPredicates()],
        };
        // Use one round trip even when a patient has no history at all.
        $conditions = [];
        $binds = [];
        foreach ($predicates as $table => $predicate) {
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM ' . $this->table($table) . " WHERE clinic_id = ? AND {$predicate})";
            $binds[] = $clinicId;
            $binds[] = $id;
        }
        $result = $this->db->query('SELECT 1 AS eligible WHERE ' . implode(' AND ', $conditions), $binds);
        return $result && (int) ($result->getRowArray()['eligible'] ?? 0) === 1;
    }

    private function begin(): void
    {
        if ($this->ownsTransaction || (int) $this->db->transDepth !== 0 || $this->db->transStatus() === false) {
            throw new \RuntimeException('Financial parent deletion guard requires an independent, healthy transaction.');
        }

        if (!$this->db->transBegin()) {
            throw new \RuntimeException('Unable to begin transaction for financial parent deletion guard.');
        }
        $this->ownsTransaction = true;
    }

    private function commit(): void
    {
        $this->requireOwnedTransaction();
        if ((int) $this->db->transDepth !== 1 || $this->db->transStatus() === false || !$this->db->transCommit()) {
            $this->rollback();
            throw new \RuntimeException('Unable to commit transaction for financial parent deletion guard.');
        }
        $this->ownsTransaction = false;
    }

    private function rollback(): void
    {
        if ($this->ownsTransaction && (int) $this->db->transDepth > 0) {
            $this->db->transRollback();
        }
        $this->ownsTransaction = false;
    }

    private function requireOwnedTransaction(): void
    {
        if (!$this->ownsTransaction || (int) $this->db->transDepth !== 1 || $this->db->transStatus() === false) {
            throw new \RuntimeException('Deletion assertion requires the guard-owned healthy transaction.');
        }
    }

    public function table(string $name): string
    {
        return $this->db->escapeIdentifiers($this->db->prefixTable($name));
    }

    public function hasTable(string $table): bool
    {
        return $this->tableExistsCache[$table] ??= $this->db->tableExists($table);
    }
}
