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
            || !($locked = $db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic]))
            || !$locked->getRowArray()) {
            throw new DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
        sort($ids, SORT_NUMERIC);
        foreach (array_unique($ids) as $id) {
            if (!($patient = $db->query("SELECT id FROM patients WHERE clinic_id = ? AND id = ?
                AND status = 'active' AND deleted_at IS NULL FOR UPDATE", [$clinic, $id])) || !$patient->getRowArray()) {
                throw new DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
            }
        }
    }

    public static function run(BaseConnection $db, int $clinic, int $patient, callable $write, ?callable $onRollback = null)
    {
        if ($db->transDepth || !$db->transStatus() || !$db->transBegin()) {
            throw new DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
        $committing = false;
        $writing = false;
        try {
            self::acquire($db, $clinic, $patient);
            $writing = true;
            $result = $write();
            if (!$result || (int) $db->transDepth !== 1 || !$db->transStatus()) {
                throw new DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
            }
            $committing = true;
            if (!$db->transCommit()) {
                throw new DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
            }
            return $result;
        } catch (\Throwable $e) {
            try {
                $rolledBack = $db->transDepth === 1 && $db->transRollback() && $db->transDepth === 0;
            } catch (\Throwable) {
                $rolledBack = false;
            }
            if ($committing || ($writing && !$rolledBack)) {
                throw new PatientWriteUnconfirmed('Patient transaction outcome unknown.', 0, $e);
            }
            if ($rolledBack && $onRollback) {
                $onRollback();
            }
            throw $e;
        }
    }
}
