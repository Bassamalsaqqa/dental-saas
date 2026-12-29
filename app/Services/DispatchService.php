<?php

namespace App\Services;

use App\Models\ClinicNotificationChannelModel;
use App\Models\NotificationAttemptModel;
use App\Models\NotificationModel;
use App\Services\NotificationDrivers\EmailDriver;
use App\Services\NotificationDrivers\WhatsAppDriver;
use CodeIgniter\Database\BaseConnection;

class DispatchService
{
    protected BaseConnection $db;
    protected NotificationModel $notificationModel;
    protected NotificationAttemptModel $attemptModel;
    protected ClinicNotificationChannelModel $channelModel;
    protected PlanGuard $planGuard;
    protected EmailDriver $emailDriver;
    protected WhatsAppDriver $whatsAppDriver;
    protected int $staleLockMinutes;
    private array $claimedReminderRows = [];

    public function __construct()
    {
        $this->db = \Config\Database::connect();
        $this->notificationModel = new NotificationModel();
        $this->attemptModel = new NotificationAttemptModel();
        $this->channelModel = new ClinicNotificationChannelModel();
        $this->planGuard = new PlanGuard();
        $this->emailDriver = new EmailDriver();
        $this->whatsAppDriver = new WhatsAppDriver();
        $this->staleLockMinutes = $this->resolveStaleLockMinutes();
    }

    public function dispatchPendingForClinic(int $clinicId, ?string $channelType = null, int $limit = 100, ?string $dispatcherId = null): array
    {
        return $this->dispatchCandidates($clinicId, $channelType, $limit, $dispatcherId, null);
    }

    public function dispatchWhatsAppNotification(int $clinicId, int $notificationId, string $dispatcherId): array
    {
        if ($notificationId <= 0) {
            throw new \InvalidArgumentException('DispatchService: notificationId is required.');
        }

        return $this->dispatchCandidates($clinicId, 'whatsapp', 1, $dispatcherId, $notificationId);
    }

    private function dispatchCandidates(int $clinicId, ?string $channelType, int $limit, ?string $dispatcherId, ?int $notificationId): array
    {
        if ($clinicId <= 0) {
            throw new \InvalidArgumentException('DispatchService: clinicId is required.');
        }

        $dispatcherId = $dispatcherId ?: ('dispatch:' . gethostname() . ':' . getmypid());
        $limit = max(1, min($limit, 500));

        $summary = [
            'clinic_id' => $clinicId,
            'dispatcher_id' => $dispatcherId,
            'processed' => 0,
            'claimed' => 0,
            'skipped_claim' => 0,
            'sent' => 0,
            'failed' => 0,
            'blocked' => 0,
            'attempts_created' => 0,
            'channels' => [],
        ];

        $query = $this->notificationModel
            ->where('clinic_id', $clinicId)
            ->groupStart()
                ->where('status', 'pending')
                ->orGroupStart()
                    ->where('status', 'processing')
                    ->where(
                        'locked_at < DATE_SUB(NOW(), INTERVAL ' . $this->staleLockMinutes . ' MINUTE)',
                        null,
                        false
                    )
                ->groupEnd()
            ->groupEnd();

        if ($channelType) {
            $query->where('channel_type', $channelType);
        }

        if ($notificationId !== null) {
            $query->where('id', $notificationId);
        }

        $candidates = $query
            ->orderBy('id', 'ASC')
            ->findAll($limit);

        if (empty($candidates)) {
            return $summary;
        }

        $channelContexts = [];

        foreach ($candidates as $note) {
            $summary['processed']++;
            $noteChannel = (string) ($note['channel_type'] ?? '');

            if (!isset($summary['channels'][$noteChannel])) {
                $summary['channels'][$noteChannel] = [
                    'processed' => 0,
                    'sent' => 0,
                    'failed' => 0,
                    'blocked' => 0,
                ];
            }
            $summary['channels'][$noteChannel]['processed']++;

            if (!$this->claimNotification((int) $note['id'], $clinicId, $dispatcherId, $noteChannel)) {
                $summary['skipped_claim']++;
                continue;
            }

            if (isset($this->claimedReminderRows[(int) $note['id']])) {
                $note = $this->claimedReminderRows[(int) $note['id']];
                unset($this->claimedReminderRows[(int) $note['id']]);
            }
            $summary['claimed']++;

            $finalized = false;

            try {
                $context = $channelContexts[$noteChannel] ?? $this->loadChannelContext($clinicId, $noteChannel);
                $channelContexts[$noteChannel] = $context;

                if (!$context['feature_enabled']) {
                    $this->finalizeNotification((int) $note['id'], 'blocked', 'PLAN_FEATURE_DISABLED_AT_DISPATCH');
                    $finalized = true;
                    $summary['blocked']++;
                    $summary['channels'][$noteChannel]['blocked']++;
                    continue;
                }

                if (!$context['channel_ready']) {
                    $this->finalizeNotification((int) $note['id'], 'failed', 'CHANNEL_NOT_READY_AT_DISPATCH');
                    $finalized = true;
                    $summary['failed']++;
                    $summary['channels'][$noteChannel]['failed']++;
                    continue;
                }

                if ($noteChannel === 'whatsapp' && !$this->planGuard->allowsQueuedWhatsApp($clinicId)) {
                    $this->finalizeNotification((int) $note['id'], 'blocked', 'PLAN_QUOTA_EXCEEDED_AT_DISPATCH');
                    $finalized = true;
                    $summary['blocked']++;
                    $summary['channels'][$noteChannel]['blocked']++;
                    continue;
                }

                $attemptId = $this->createAttemptRecord($note, $clinicId);
                if ($attemptId === null) {
                    $this->finalizeNotification((int) $note['id'], 'failed', 'NOTIFICATION_ATTEMPT_INSERT_FAILED');
                    $finalized = true;
                    $summary['failed']++;
                    $summary['channels'][$noteChannel]['failed']++;
                    continue;
                }
                $summary['attempts_created']++;

                $driverResult = $this->dispatchViaDriver($note, $clinicId, $context);
                if (($driverResult['notification_status'] ?? null) === 'sent') {
                    // A receipt must never enter the retryable runtime-failure path.
                    $finalized = true;
                    $scope = ['clinic_id' => $clinicId, 'channel_type' => $noteChannel];
                    $notificationId = (int) $note['id'];
                    $this->persistReceipt($this->attemptModel, $attemptId, $this->attemptData($driverResult),
                        $scope + ['notification_id' => $notificationId, 'status' => 'sending']);
                    $this->persistReceipt($this->notificationModel, $notificationId, [
                        'status' => 'sent', 'failure_reason' => null, 'locked_at' => null, 'locked_by' => null,
                    ], $scope + ['status' => 'processing', 'locked_by' => $dispatcherId]);
                    $summary['sent']++;
                    $summary['channels'][$noteChannel]['sent']++;
                    continue;
                }
                $this->attemptModel->update($attemptId, $this->attemptData($driverResult));

                $this->finalizeNotification(
                    (int) $note['id'],
                    (string) ($driverResult['notification_status'] ?? 'failed'),
                    $driverResult['failure_reason'] ?? null
                );
                $finalized = true;

                $bucket = $driverResult['notification_status'] ?? 'failed';
                if (!in_array($bucket, ['sent', 'failed', 'blocked'], true)) {
                    $bucket = 'failed';
                }

                $summary[$bucket]++;
                $summary['channels'][$noteChannel][$bucket]++;
            } catch (\Throwable $e) {
                log_message('error', 'NOTIFICATION_DISPATCH_FAILED');

                if (!$finalized) {
                    try {
                        $this->finalizeNotification((int) $note['id'], 'failed', 'DISPATCH_RUNTIME_EXCEPTION');
                    } catch (\Throwable $finalizeError) {
                        log_message('critical', 'NOTIFICATION_LOCK_RELEASE_FAILED');
                    }
                }

                $summary['failed']++;
                $summary['channels'][$noteChannel]['failed']++;
            }
        }

        return $summary;
    }

    /**
     * Atomic claim using a single UPDATE ... WHERE statement.
     * If affectedRows() === 0, another dispatcher claimed it or it is no longer eligible.
     */
    public function claimNotification(int $notificationId, int $clinicId, string $dispatcherId, string $channelType): bool
    {
        $candidate = $this->db->table('notifications')->where('id', $notificationId)->where('clinic_id', $clinicId)->where('channel_type', $channelType)->get()->getRowArray();
        if (!$candidate) { return false; }
        // A stale claim can outlive the parent write. Reconcile an existing
        // receipt before workflow validation or another transport invocation.
        if ($candidate['status'] === 'processing') {
            $scope = ['clinic_id' => $clinicId, 'channel_type' => $channelType];
            $history = (new NotificationAttemptModel())->deliveryHistory($clinicId, [$notificationId])[$notificationId][$channelType] ?? [];
            $receipt = null;
            foreach ($history as $attempt) {
                if (in_array($attempt['status'], ['sent', 'delivered', 'read'], true)) {
                    $receipt = $attempt;
                    break;
                }
            }
            // A worker can disappear between handing off a message and saving its receipt.
            // Retire a stale claim for review before another transport invocation.
            if ($receipt || NotificationService::requiresDeliveryCheck($candidate, $history)) {
                $updated = (new NotificationModel())->where($scope + [
                    'status' => 'processing', 'locked_at' => $candidate['locked_at'], 'locked_by' => $candidate['locked_by'],
                ])->where('locked_at < DATE_SUB(NOW(), INTERVAL ' . $this->staleLockMinutes . ' MINUTE)', null, false)
                    ->update($notificationId, [
                        'status' => $receipt['status'] ?? 'failed',
                        'failure_reason' => $receipt ? null : 'DISPATCH_OUTCOME_UNKNOWN',
                        'locked_at' => null, 'locked_by' => null,
                    ]);
                if (!$updated) {
                    log_message('critical', 'NOTIFICATION_RECEIPT_WRITE_UNCONFIRMED');
                }
                return false;
            }
        }
        $reminders = new InvoiceReminderService($this->db);
        if ($reminders->isPaymentReminder($candidate)) {
            $claimed = $reminders->claim($candidate, $clinicId, $dispatcherId, $channelType, $this->staleLockMinutes);
            if ($claimed === false) { return false; }
            $this->claimedReminderRows[$notificationId] = $claimed;
            return true;
        }
        $workflows = new ClinicWorkflowClaimService($this->db);
        if ($workflows->handles($candidate)) {
            $claimed = $workflows->claim($candidate, $clinicId, $dispatcherId, $channelType, $this->staleLockMinutes);
            if ($claimed === false) { return false; }
            $this->claimedReminderRows[$notificationId] = $claimed;
            return true;
        }
        $builder = $this->db->table('notifications');

        $builder->set('status', 'processing');
        $builder->set('locked_at', 'NOW()', false);
        $builder->set('locked_by', $dispatcherId);
        $builder->where('id', $notificationId);
        $builder->where('clinic_id', $clinicId);
        $builder->where('channel_type', $channelType);
        $builder->groupStart()
            ->groupStart()
                ->where('status', 'pending')
                ->groupStart()
                    ->where('locked_at', null)
                    ->orWhere(
                        'locked_at < DATE_SUB(NOW(), INTERVAL ' . $this->staleLockMinutes . ' MINUTE)',
                        null,
                        false
                    )
                ->groupEnd()
            ->groupEnd()
            ->orGroupStart()
                ->where('status', 'processing')
                ->where(
                    'locked_at < DATE_SUB(NOW(), INTERVAL ' . $this->staleLockMinutes . ' MINUTE)',
                    null,
                    false
                )
            ->groupEnd()
        ->groupEnd();

        $builder->update();

        return $this->db->affectedRows() === 1;
    }

    private function loadChannelContext(int $clinicId, string $channelType): array
    {
        $featureEnabled = true;
        try {
            $this->planGuard->assertFeature($clinicId, "notifications.{$channelType}.enabled");
        } catch (\Throwable $e) {
            $featureEnabled = false;
        }

        $channelRow = $this->channelModel->where('clinic_id', $clinicId)
            ->where('channel_type', $channelType)
            ->first();

        // The connection and its validation must come from the same read.
        $config = $channelRow ? $this->channelModel->decodeConfigRow($channelRow) : null;

        $channelReady = false;
        if ($channelRow) {
            $channelReady = (bool) (
                ($channelRow['enabled_by_superadmin'] ?? 0)
                && ($channelRow['configured_by_clinic'] ?? 0)
                && ($channelRow['validated'] ?? 0)
            );
        }

        if (in_array($channelType, ['email', 'whatsapp'], true)) {
            $channelReady = $channelReady && is_array($config);
        }

        return [
            'channel_type' => $channelType,
            'feature_enabled' => $featureEnabled,
            'channel_ready' => $channelReady,
            'channel' => $channelRow,
            'config' => $config,
        ];
    }

    private function createAttemptRecord(array $note, int $clinicId): ?int
    {
        $idempotencyKey = $this->generateIdempotencyKey((int) $note['id'], $clinicId, (string) $note['channel_type']);

        $attempt = [
            'clinic_id' => $clinicId,
            'notification_id' => (int) $note['id'],
            'channel_type' => (string) $note['channel_type'],
            'status' => 'sending',
            'idempotency_key' => $idempotencyKey,
            'retry_count' => 0,
            'max_retries' => 3,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        try {
            $attemptId = $this->attemptModel->insert($attempt);
        } catch (\Throwable) {
            $attemptId = false;
        }
        if ((int) $attemptId <= 0) {
            log_message('error', 'NOTIFICATION_ATTEMPT_INSERT_FAILED');
            return null;
        }

        return (int) $attemptId;
    }

    private function persistReceipt(NotificationAttemptModel|NotificationModel $model, int $id, array $data, array $scope): void
    {
        try {
            if ($model->where($scope)->update($id, $data) && $this->db->affectedRows() === 1) {
                return;
            }
        } catch (\Throwable) {
            // A lost acknowledgement may already have committed. Never overwrite newer evidence.
        } finally {
            $model->builder()->resetQuery();
        }

        log_message('error', 'NOTIFICATION_RECEIPT_WRITE_RETRY');
        try {
            $retry = $model instanceof NotificationAttemptModel ? new NotificationAttemptModel() : new NotificationModel();
            if ($retry->where($scope)->update($id, $data)
                && $this->db->affectedRows() === 1) {
                return;
            }
        } catch (\Throwable) {
            // Still try the other ledger write even if this one is unavailable.
        }
        log_message('critical', 'NOTIFICATION_RECEIPT_WRITE_UNCONFIRMED');
    }

    private function attemptData(array $driverResult): array
    {
        $status = (string) ($driverResult['attempt_status'] ?? 'failed');
        $data = [
            'status' => $status,
            'provider_message_id' => $driverResult['provider_message_id'] ?? null,
            'error_code' => $driverResult['error_code'] ?? null,
            'error_message' => $driverResult['error_message'] ?? null,
        ];

        if (!empty($driverResult['retryable']) && !empty($driverResult['next_retry_at'])) {
            $data['next_retry_at'] = $driverResult['next_retry_at'];
            $data['status'] = $driverResult['attempt_status'] ?? 'failed';
        }

        return $data;
    }

    private function dispatchViaDriver(array $note, int $clinicId, array $context): array
    {
        $channelType = (string) ($note['channel_type'] ?? '');

        if ($channelType === 'email') {
            return $this->emailDriver->send($note, $clinicId, $context['config'] ?? []);
        }

        if ($channelType === 'whatsapp') {
            return $this->whatsAppDriver->send($note, $clinicId, $context);
        }

        return [
            'notification_status' => 'failed',
            'failure_reason' => 'UNSUPPORTED_CHANNEL_AT_DISPATCH',
            'attempt_status' => 'failed_permanent',
            'error_code' => 'UNSUPPORTED_CHANNEL',
            'error_message' => 'No dispatcher driver exists for channel: ' . $channelType,
            'retryable' => false,
        ];
    }

    private function finalizeNotification(int $notificationId, string $status, ?string $failureReason): void
    {
        $data = [
            'status' => $status,
            'locked_at' => null,
            'locked_by' => null,
        ];

        if ($failureReason !== null) {
            $data['failure_reason'] = substr($failureReason, 0, 100);
        } elseif ($status === 'sent') {
            $data['failure_reason'] = null;
        }

        $this->notificationModel->update($notificationId, $data);
    }

    private function generateIdempotencyKey(int $notificationId, int $clinicId, string $channelType): string
    {
        try {
            $rand = bin2hex(random_bytes(8));
        } catch (\Throwable $e) {
            $rand = uniqid('', true);
        }

        return substr(hash('sha256', $clinicId . '|' . $notificationId . '|' . $channelType . '|' . microtime(true) . '|' . $rand), 0, 64);
    }

    private function resolveStaleLockMinutes(): int
    {
        $value = env('notifications.dispatch_lock_stale_minutes');
        $minutes = is_numeric($value) ? (int) $value : 5;
        return max(1, min($minutes, 60));
    }
}
