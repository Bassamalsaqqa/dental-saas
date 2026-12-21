<?php

namespace App\Services;

use App\Models\PatientWhatsAppModel;
use App\Models\WhatsAppOptoutModel;
use App\Services\NotificationDrivers\WhatsAppDriver;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class WhatsAppCallQuota
{
    public const UNAVAILABLE = 'WA_QUOTA_UNAVAILABLE';
    public const EXCEEDED = 'WA_CLINIC_QUOTA_EXCEEDED';

    private const LIMITS = ['per_hour_limit', 'daily_limit', 'monthly_limit', 'per_patient_daily_limit'];

    /** Quota-only callers have no transport payload. The client pins one destination per send. */
    public function __construct(private readonly ?array $recipient = null)
    {
    }

    /** Setup checks prerequisites. Admission rechecks against the locked policy and database clock. */
    public static function hasPolicy(array $policy, DateTimeImmutable $now, bool $patient = true): bool
    {
        $stamp = $policy['quota_history_verified_at'] ?? null;
        if (!is_string($stamp) || str_contains($stamp, "\0")) {
            return false;
        }
        $verified = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $stamp, new DateTimeZone('UTC'));
        if (!$verified || $verified->format('Y-m-d H:i:s.u') !== $stamp || $verified > $now) {
            return false;
        }
        foreach (self::LIMITS as $key) {
            if (!$patient && $key === 'per_patient_daily_limit') {
                continue;
            }
            $limit = $policy[$key] ?? null;
            if ((!is_int($limit) && !is_string($limit)) || !ctype_digit((string) $limit) || (int) $limit < 1) {
                return false;
            }
        }
        return true;
    }

    /** Null means one durable admission. The caller must issue exactly one POST immediately. */
    public function admit(int $clinicId, ?int $patientId): ?string
    {
        if ($clinicId <= 0 || ($patientId !== null && $patientId <= 0)) {
            return self::UNAVAILABLE;
        }

        try {
            $caller = db_connect();
            if ($caller->transDepth !== 0 || !$caller->transStatus()) {
                return self::UNAVAILABLE;
            }

            // Strict CI4 failures survive rollback. Never lend admission the batch connection.
            $db = db_connect(null, false);
            if ($db === $caller) {
                return self::UNAVAILABLE;
            }
            try {
                return $this->reserve($db, $clinicId, $patientId);
            } finally {
                $db->close();
            }
        } catch (Throwable) {
            // Includes uncertain commit or cleanup. Never replay the admission here.
            return self::UNAVAILABLE;
        }
    }

    private function reserve(object $db, int $clinicId, ?int $patientId): ?string
    {
        $owned = false;
        try {
            if ($db->transDepth !== 0 || !$db->transStatus() || !$db->transBegin()) {
                return self::UNAVAILABLE;
            }
            $owned = true;
            // Match policy editors' lock order. The identity lock joins this transaction
            // and remains held through reservation, never through the HTTP request.
            $lockPolicy = static fn() => $db->query('SELECT suspended, quota_history_verified_at, per_hour_limit,
                daily_limit, monthly_limit, per_patient_daily_limit
                FROM whatsapp_tenant_policies WHERE clinic_id = ? FOR UPDATE', [$clinicId])->getRowArray();
            $contacts = $this->recipient === null ? null : new PatientWhatsAppModel($db);
            $policy = $contacts ? $contacts->withIdentityLock($clinicId, $lockPolicy) : $lockPolicy();
            if (!$policy || empty($policy['quota_history_verified_at'])) {
                return self::UNAVAILABLE;
            }
            if ((string) $policy['suspended'] !== '0') {
                return 'WHATSAPP_TENANT_SUSPENDED';
            }

            // Establish the read snapshot only after both locks, even on sender fallback.
            if ($contacts) {
                if ($patientId !== null) {
                    $current = WhatsAppDriver::patientRecipient($contacts->findByPatient($clinicId, $patientId));
                    if (!$current['ok']) {
                        return 'WHATSAPP_RECIPIENT_CHANGED';
                    }
                    foreach (['wa_number', 'bsuid', 'parent_bsuid'] as $key) {
                        if ((string) $current[$key] !== trim((string) ($this->recipient[$key] ?? ''))) {
                            return 'WHATSAPP_RECIPIENT_CHANGED';
                        }
                    }
                }
                if ((new WhatsAppOptoutModel($db))->blocksRecipient($clinicId, $patientId, $this->recipient)) {
                    return 'WHATSAPP_RECIPIENT_OPTOUT';
                }
            }

            // Read the clock after any lock wait.
            $stamp = $db->query('SELECT UTC_TIMESTAMP(6) AS admitted_at')->getRowArray()['admitted_at'];
            $utc = new DateTimeZone('UTC');
            $now = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $stamp, $utc);
            if (!$now || $now->format('Y-m-d H:i:s.u') !== $stamp || !self::hasPolicy($policy, $now, $patientId !== null)) {
                return self::UNAVAILABLE;
            }
            $cutoff = static fn (string $delta) => $now->modify($delta)->format('Y-m-d H:i:s.u');
            $day = $cutoff('-24 hours');
            $counts = $db->query('SELECT
                COUNT(CASE WHEN admitted_at > ? THEN 1 END) AS per_hour_limit,
                COUNT(CASE WHEN admitted_at > ? THEN 1 END) AS daily_limit,
                COUNT(*) AS monthly_limit,
                COUNT(CASE WHEN admitted_at > ? AND patient_id = ? THEN 1 END) AS per_patient_daily_limit
                FROM whatsapp_provider_calls WHERE clinic_id = ? AND admitted_at > ?',
                [$cutoff('-1 hour'), $day, $day, $patientId, $clinicId, $cutoff('-30 days')])->getRowArray();
            foreach (self::LIMITS as $key) {
                if ($key === 'per_patient_daily_limit' && $patientId === null) {
                    continue;
                }
                if (!ctype_digit((string) ($counts[$key] ?? ''))) {
                    return self::UNAVAILABLE;
                }
                if ((int) $counts[$key] >= (int) $policy[$key]) {
                    return self::EXCEEDED;
                }
            }

            if (!$db->query('INSERT INTO whatsapp_provider_calls (clinic_id, patient_id, admitted_at) VALUES (?, ?, ?)',
                [$clinicId, $patientId, $stamp]) || $db->affectedRows() !== 1
                || $db->transDepth !== 1 || !$db->transStatus() || !$db->transCommit()) {
                return self::UNAVAILABLE;
            }
            $owned = false;
            return $db->transDepth === 0 && $db->transStatus() ? null : self::UNAVAILABLE;
        } finally {
            if ($owned && $db->transDepth > 0 && (!$db->transRollback() || $db->transDepth !== 0)) {
                throw new \RuntimeException('WA_QUOTA_ROLLBACK_FAILED');
            }
        }
    }
}
