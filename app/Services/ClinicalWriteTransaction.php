<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use Throwable;

/** Join a single caller transaction without changing its depth, or own the entire write. */
final class ClinicalWriteTransaction
{
    public static function run(BaseConnection $db, callable $write, bool $requireOwner = false): mixed
    {
        $owner = (int) $db->transDepth === 0;
        if (!$db->transStatus() || (!$owner && ($requireOwner || (int) $db->transDepth !== 1))) {
            throw new RuntimeException('Invalid transaction context.');
        }
        $writing = $committing = false;
        try {
            if ($owner && !$db->transBegin()) {
                throw new RuntimeException('Cannot start transaction.');
            }
            self::check($db);
            $writing = true;
            $result = $write();
            self::check($db);
            if ($owner) {
                $committing = true;
                if (!$db->transCommit() || (int) $db->transDepth !== 0 || !$db->transStatus()) {
                    throw new RuntimeException('Commit not confirmed.');
                }
            }
            return $result;
        } catch (Throwable $e) {
            if (!$owner) {
                throw $e;
            }
            try {
                $rolledBack = (int) $db->transDepth === 1 && $db->transRollback() && (int) $db->transDepth === 0;
            } catch (Throwable) {
                $rolledBack = false;
            }
            if ($committing || (!$rolledBack && ($writing || $db->transDepth))) {
                throw new PatientWriteUnconfirmed(lang('Inventory.saveUnconfirmed'), 0, $e);
            }
            throw $e;
        }
    }

    private static function check(BaseConnection $db): void
    {
        if ((int) $db->transDepth !== 1 || !$db->transStatus()) {
            throw new RuntimeException('Clinical transaction failed.');
        }
    }

    public static function lockParents(BaseConnection $db, int $clinic, mixed $patient, mixed $exam, ?int $previous = null): ?array
    {
        $patient = ClinicSchedulingSettings::positiveInt($patient);
        if (!$patient || ($exam !== null && !ClinicSchedulingSettings::positiveInt($exam))) {
            throw new \DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
        $guard = new FinanceCreationGuard($db);
        $guard->lockParents($clinic);
        $ids = [$previous ?? $patient, $patient];
        sort($ids, SORT_NUMERIC);
        foreach (array_unique($ids) as $id) {
            self::lockLive($db, 'patients', $clinic, $id);
        }
        if ($exam === null) {
            return null;
        }
        $row = self::reviewedRow($db, 'examinations', $clinic, (int) $exam);
        if (!$row || (int) $row['patient_id'] !== $patient) {
            throw new \DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
        return $row;
    }

    public static function lockPrescriptionForDelete(BaseConnection $db, int $clinic, int $id): ?array
    {
        return self::reviewedRow($db, 'prescriptions', $clinic, $id);
    }

    public static function lockTreatmentForReview(BaseConnection $db, int $clinic, int $id): ?array
    {
        return self::reviewedRow($db, 'treatments', $clinic, $id);
    }

    /** The revision covers the full persisted record, including edits made within one second. */
    private static function reviewedRow(BaseConnection $db, string $table, int $clinic, int $id): ?array
    {
        self::check($db);
        if ($clinic < 1 || $id < 1) {
            throw new \DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
        $name = $db->escapeIdentifiers($db->prefixTable($table));
        $query = $db->query(
            "SELECT * FROM $name WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE NOWAIT",
            [$clinic, $id]
        );
        if ($query === false) {
            throw new RuntimeException('Clinical record lock failed.');
        }
        return $query->getRowArray();
    }

    private static function lockLive(BaseConnection $db, string $table, int $clinic, int $id): void
    {
        $name = $db->escapeIdentifiers($db->prefixTable($table));
        if ($id < 1) {
            throw new \DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
        $query = $db->query("SELECT id FROM $name WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE NOWAIT", [$clinic, $id]);
        if (!$query || !$query->getRowArray()) {
            throw new \DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
    }
}
