<?php

namespace App\Services;

use App\Models\ClinicNotificationChannelModel;
use App\Models\NotificationModel;
use App\Models\NotificationAttemptModel;
use App\Models\ClinicUserModel;
use App\Models\PatientModel;
use App\Services\PlanGuard;
use App\Services\DispatchService;

class NotificationService
{
    protected $channelModel;
    protected $notificationModel;
    protected $clinicUserModel;
    protected $patientModel;
    protected $planGuard;

    public function __construct()
    {
        $this->channelModel = new ClinicNotificationChannelModel();
        $this->notificationModel = new NotificationModel();
        $this->clinicUserModel = new ClinicUserModel();
        $this->patientModel = new PatientModel();
        $this->planGuard = new PlanGuard();
    }

    public function retryNotification(int $notificationId, int $actorUserId, int $clinicId): array
    {
        $original = $this->notificationModel->find($notificationId);
        if (!$original || (int) $original['clinic_id'] !== $clinicId) {
            throw new \RuntimeException('Notification not found.');
        }
        $channel = $original['channel_type'];

        // Serialize retries of this parent. A later failure is retried from its own ledger row.
        $db = \Config\Database::connect();
        if ($db->transDepth !== 0 || !$db->transStatus() || !$db->transBegin()) {
            throw new \RuntimeException('Cannot start notification retry.');
        }
        try {
            $table = $db->escapeIdentifiers($db->prefixTable('notifications'));
            $original = $db->query("SELECT * FROM $table WHERE clinic_id = ? AND id = ? AND channel_type = ? FOR UPDATE",
                [$clinicId, $notificationId, $channel])->getRowArray();
            if (!$original || $db->table('notifications')->where([
                'clinic_id' => $clinicId, 'parent_notification_id' => $notificationId,
            ])->countAllResults()) {
                throw new \RuntimeException('Notification unavailable or already retried.');
            }
            $history = (new NotificationAttemptModel())->deliveryHistory($clinicId, [$notificationId])[$notificationId][$channel] ?? [];
            $nextRetry = $history[0]['next_retry_at'] ?? null;
            if ($channel === 'whatsapp' && ($original['recipient_type'] ?? null) === 'patient' && !WhatsAppClient::PATIENT_TRANSPORT_ENABLED) {
                throw new \RuntimeException('Patient messaging is unavailable.');
            }
            if (self::requiresDeliveryCheck($original, $history)) {
                throw new \RuntimeException('Check delivery before sending again.');
            }
            if ($nextRetry !== null && $nextRetry > gmdate('Y-m-d H:i:s')) {
                throw new \RuntimeException('Retry is not due yet.');
            }
            $this->assertRetryStatus($original);
            if (!self::supportsTenantRetry($original, $history)) {
                throw new \RuntimeException('This notification cannot be retried from the clinic ledger.');
            }
            try {
                $this->reserve($clinicId, $channel, 1);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $denial) {
                // PlanGuard records standing, feature and quota denials before any charge or insert.
                if ($db->transStatus() && $db->transCommit()) {
                    throw $denial;
                }
                throw new \RuntimeException('Unable to persist notification denial.', 0, $denial);
            }
            $result = $this->recordRecipients(...$this->retryArguments($original, $actorUserId));
            if ($result['pending'] !== 1) {
                throw new \RuntimeException('Retry blocked. Check the channel and recipient.');
            }
            if (count($result['notification_ids']) !== 1 || !$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Unable to record notification retry.');
            }
            return $result;
        } catch (\Throwable $error) {
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
            throw $error;
        }
    }

    /** A later failure does not cancel a prior send or settle an unknown outcome. */
    public static function requiresDeliveryCheck(array $notification, array $history = []): bool
    {
        $email = ($notification['channel_type'] ?? '') === 'email';
        $reason = (string) ($notification['failure_reason'] ?? '');
        $uncertain = static fn(string $code): bool =>
            ($email && in_array(explode(':', $code, 2)[0], ['SMTP_EXCEPTION', 'SMTP_SEND_FAILED', 'SMTP_OUTCOME_UNKNOWN'], true))
            || in_array($code, ['WA_OUTCOME_UNKNOWN', 'WA_NETWORK_EXCEPTION', 'DISPATCH_OUTCOME_UNKNOWN'], true);
        if ($uncertain(str_starts_with($reason, 'WA_SEND_FAILED:') ? substr($reason, strlen('WA_SEND_FAILED:')) : $reason)) {
            return true;
        }
        foreach ($history as $attempt) {
            $status = $attempt['status'] ?? '';
            if ($status === 'sending' || $uncertain((string) ($attempt['error_code'] ?? ''))) {
                return true;
            }
            if (in_array($status, ['sent', 'delivered', 'read'], true)
                && !in_array($notification['status'] ?? '', ['sent', 'delivered', 'read'], true)) {
                return true;
            }
        }
        return false;
    }

    /** A platform test requires its own operator review. SMS has no dispatcher. */
    public static function supportsTenantRetry(array $notification, array $history = []): bool
    {
        if (!self::retryableStatus($notification) || self::requiresDeliveryCheck($notification, $history)) {
            return false;
        }
        $channel = $notification['channel_type'] ?? '';
        $type = $notification['recipient_type'] ?? '';
        // The WhatsApp driver has no staff directory. Operator tests require
        // a new platform review and cannot be sent from the clinic ledger.
        return ($channel === 'email' && in_array($type, ['user', 'patient'], true))
            || ($channel === 'whatsapp' && $type === 'patient' && WhatsAppClient::PATIENT_TRANSPORT_ENABLED);
    }

    private static function retryableStatus(array $notification): bool
    {
        return in_array($notification['status'] ?? '', ['failed', 'blocked'], true);
    }

    private function assertRetryStatus(array $original): void
    {
        if (!self::retryableStatus($original)) {
            throw new \RuntimeException('Cannot retry notification with status: ' . $original['status']);
        }
    }

    private function retryArguments(array $original, int $actorUserId): array
    {
        return [
            (int) $original['clinic_id'],
            $original['channel_type'],
            [[
                'type' => $original['recipient_type'],
                'id' => $original['recipient_id'],
                'address' => $original['recipient_address'],
            ]],
            json_decode($original['payload_json'], true, flags: JSON_THROW_ON_ERROR),
            $actorUserId,
            null,
            (int) $original['id'],
        ];
    }

    private function reserve(int $clinicId, string $channelType, int $count): void
    {
        if ($clinicId <= 0) {
            throw new \InvalidArgumentException('NotificationService: clinicId is required.');
        }
        $this->planGuard->assertFeature($clinicId, "notifications.{$channelType}.enabled");
        // Monthly usage is charged once per recipient when enqueued, including manual retries.
        $this->planGuard->assertQuota($clinicId, "notifications_{$channelType}", $count);
    }

    public function enqueue(
        int $clinicId,
        string $channelType,
        array $recipients,
        array $payload,
        ?int $initiatedByUserId = null,
        ?int $jobAuditId = null,
        ?int $parentNotificationId = null
    ): array {
        if ($channelType === 'whatsapp' && !WhatsAppClient::PATIENT_TRANSPORT_ENABLED
            && in_array('patient', array_column($recipients, 'type'), true)) {
            throw new \RuntimeException('Patient messaging is unavailable.');
        }
        $this->reserve($clinicId, $channelType, count($recipients));
        return $this->recordRecipients(
            $clinicId, $channelType, $recipients, $payload, $initiatedByUserId, $jobAuditId, $parentNotificationId
        );
    }

    private function recordRecipients(
        int $clinicId,
        string $channelType,
        array $recipients,
        array $payload,
        ?int $initiatedByUserId,
        ?int $jobAuditId,
        ?int $parentNotificationId
    ): array {
        $result = [
            'total' => 0,
            'pending' => 0,
            'blocked' => 0,
            'failed' => 0,
            'notification_ids' => []
        ];

        // 2. Load Channel Registry
        $channel = $this->channelModel->withoutTenantScope()->where('clinic_id', $clinicId)
                                      ->where('channel_type', $channelType)
                                      ->first();

        $channelStatus = 'active';
        $blockReason = null;

        if (!$channel) {
            $channelStatus = 'blocked';
            $blockReason = 'CHANNEL_NOT_REGISTERED';
        } elseif (!$channel['enabled_by_superadmin']) {
            $channelStatus = 'blocked';
            $blockReason = 'CHANNEL_DISABLED_BY_SUPERADMIN';
        } elseif (!$channel['configured_by_clinic']) {
            $channelStatus = 'blocked';
            $blockReason = 'CHANNEL_NOT_CONFIGURED';
        } elseif (!$channel['validated']) {
            $channelStatus = 'blocked';
            $blockReason = 'CHANNEL_NOT_VALIDATED';
        }

        // 3. Process Recipients
        foreach ($recipients as $recipient) {
            $result['total']++;
            $status = $channelStatus === 'blocked' ? 'blocked' : 'pending';
            $reason = $blockReason;

            // Recipient Ownership Validation (only if channel is ostensibly active)
            if ($status === 'pending') {
                $type = $recipient['type'] ?? 'unknown';
                $id = $recipient['id'] ?? null;

                if ($type === 'user') {
                    if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
                        || !$this->clinicUserModel->notificationRecipient($clinicId, (int) $id)) {
                        $status = 'blocked';
                        $reason = 'RECIPIENT_USER_NOT_IN_CLINIC';
                    }
                } elseif ($type === 'patient') {
                    // Check if patient belongs to clinic
                    $patient = (is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]*$/D', (string) $id)
                        ? $this->patientModel->withoutTenantScope()->where('clinic_id', $clinicId)->find($id) : null;
                    if (!$patient) {
                        $status = 'blocked';
                        $reason = 'RECIPIENT_PATIENT_NOT_FOUND';
                    }
                } elseif ($type === 'external') {
                    $status = 'blocked';
                    $reason = 'EXTERNAL_RECIPIENTS_DISABLED';
                } else {
                    $status = 'failed';
                    $reason = 'INVALID_RECIPIENT_TYPE';
                }
            }

            // 4. Ledger Write
            $ledgerData = [
                'clinic_id' => $clinicId,
                'channel_type' => $channelType,
                'recipient_type' => $recipient['type'] ?? 'unknown',
                'recipient_id' => $recipient['id'] ?? null,
                'recipient_address' => $recipient['address'] ?? null,
                'payload_json' => json_encode($payload),
                'status' => $status,
                'failure_reason' => $reason,
                'initiated_by_user_id' => $initiatedByUserId,
                'job_audit_id' => $jobAuditId,
                'parent_notification_id' => $parentNotificationId
            ];

            $notificationId = $this->notificationModel->insert($ledgerData);
            
            if ($notificationId) {
                $result['notification_ids'][] = $notificationId;
                $result[$status]++;
            } else {
                $result['failed']++;
                log_message('error', 'NOTIFICATION_LEDGER_INSERT_FAILED');
            }
        }

        return $result;
    }

    /**
     * Dispatch pending email notifications for a specific clinic via SMTP.
     * (P5-09b Implementation)
     * 
     * @param int $clinicId
     * @return array Summary of dispatch results
     */
    public function dispatchPendingEmails(int $clinicId): array
    {
        $dispatcher = new DispatchService();
        $summary = $dispatcher->dispatchPendingForClinic($clinicId, 'email');

        return [
            'processed' => $summary['processed'],
            'sent' => $summary['sent'],
            'failed' => $summary['failed'],
            'blocked' => $summary['blocked'],
        ];
    }
}
