<?php

namespace App\Models;

class NotificationAttemptModel extends TenantAwareModel
{
    protected $table = 'notification_attempts';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'notification_id',
        'channel_type',
        'status',
        'provider_message_id',
        'error_code',
        'error_message',
        'idempotency_key',
        'retry_count',
        'max_retries',
        'next_retry_at',
        'created_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = '';

    protected $beforeInsert = ['setClinicId'];

    /** Fetch only delivery state for this page, never the provider's error text. */
    public function deliveryHistory(int $clinicId, array $ids): array
    {
        if (!$ids || $clinicId < 1) {
            return [];
        }
        $rows = $this->select('notification_id, channel_type, status, error_code, next_retry_at')
            ->where('clinic_id', $clinicId)->whereIn('notification_id', $ids)
            ->orderBy('id', 'DESC')->findAll();
        $history = [];
        foreach ($rows as $row) {
            $history[(int) $row['notification_id']][$row['channel_type']][] = $row;
        }
        return $history;
    }

    public function getControlPlaneRecentWhatsAppAttempts(int $limit = 50, ?int $clinic = null): array
    {
        $limit = max(1, min($limit, 200));

        $query = $this->withoutTenantScope();
        if ($clinic !== null) $query->where('notification_attempts.clinic_id', $clinic);
        return $query->select('notification_attempts.id, notification_attempts.clinic_id, notification_attempts.notification_id,
                notification_attempts.status, notification_attempts.created_at, notification_attempts.error_code,
                notification_attempts.error_message, notification_attempts.provider_message_id, clinics.name AS clinic_name,
                notifications.status AS notification_status, notifications.recipient_type, notifications.recipient_id,
                notifications.recipient_address, notifications.payload_json, patients.first_name AS patient_first_name,
                patients.last_name AS patient_last_name')
            ->join('clinics', 'clinics.id = notification_attempts.clinic_id', 'left')
            // Match each column to the same channel using its own table's collation.
            ->join('notifications', "notifications.id = notification_attempts.notification_id AND notifications.clinic_id = notification_attempts.clinic_id AND notifications.channel_type = 'whatsapp'", 'left')
            ->join('patients', "patients.id = notifications.recipient_id AND notifications.recipient_type = 'patient' AND patients.clinic_id = notifications.clinic_id", 'left')
            ->where('notification_attempts.channel_type', 'whatsapp')
            ->orderBy('notification_attempts.id', 'DESC')
            ->limit($limit)
            ->findAll();
    }

    public function getControlPlaneWhatsAppCountsSince(string $since): array
    {
        $row = $this->withoutTenantScope()->select("COUNT(*) AS total,
            SUM(CASE WHEN status IN ('failed', 'failed_permanent', 'rate_limited') THEN 1 ELSE 0 END) AS failed,
            SUM(CASE WHEN status IN ('sent', 'delivered', 'read') THEN 1 ELSE 0 END) AS sentish,
            SUM(CASE WHEN status = 'read' THEN 1 ELSE 0 END) AS read_count,
            SUM(CASE WHEN error_code = '131047' THEN 1 ELSE 0 END) AS session_restricted", false)
            ->where('channel_type', 'whatsapp')
            ->where('created_at >=', $since)
            ->first();
        return [
            'total'=>(int) $row['total'],
            'failed'=>(int) $row['failed'],
            'sentish'=>(int) $row['sentish'],
            'read'=>(int) $row['read_count'],
            'session_restricted'=>(int) $row['session_restricted'],
        ];
    }
}
