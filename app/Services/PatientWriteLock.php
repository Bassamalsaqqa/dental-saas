<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use DomainException;

final class PatientWriteLock
{
    /** Serialize child creation and reassignment with physical patient removal. */
    public static function acquire(BaseConnection $db, int $clinic, int ...$ids): void
    {
        if (!$db->transDepth || !$ids || $clinic < 1 || min($ids) < 1
            || !$db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRowArray()) {
            throw new DomainException(lang('DoctorScheduleSettings.saveFailed'));
        }
        sort($ids, SORT_NUMERIC);
        foreach (array_unique($ids) as $id) {
            if (!$db->query("SELECT id FROM patients WHERE clinic_id = ? AND id = ?
                AND status = 'active' AND deleted_at IS NULL FOR UPDATE", [$clinic, $id])->getRowArray()) {
                throw new DomainException(lang('DoctorScheduleSettings.linkedPatient'));
            }
        }
    }

    public static function run(BaseConnection $db, int $clinic, int $patient, callable $write, ?callable $onRollback = null)
    {
        if ($db->transDepth || !$db->transStatus() || !$db->transBegin()) {
            throw new DomainException(lang('DoctorScheduleSettings.saveFailed'));
        }
        $committing = false;
        try {
            self::acquire($db, $clinic, $patient);
            $result = $write();
            if (!$result || (int) $db->transDepth !== 1 || !$db->transStatus()) {
                throw new DomainException(lang('DoctorScheduleSettings.saveFailed'));
            }
            $committing = true;
            if (!$db->transCommit()) {
                throw new DomainException(lang('DoctorScheduleSettings.saveFailed'));
            }
            return $result;
        } catch (\Throwable $e) {
            if ($db->transDepth && $db->transRollback() && !$committing && $onRollback) {
                $onRollback();
            }
            throw $e;
        }
    }
}
