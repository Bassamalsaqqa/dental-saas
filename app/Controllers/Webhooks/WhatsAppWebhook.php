<?php

namespace App\Controllers\Webhooks;

use App\Controllers\BaseController;
use App\Services\WhatsAppOptOutText;
use App\Models\ClinicNotificationChannelModel;
use App\Models\NotificationAttemptModel;
use App\Models\NotificationModel;
use App\Models\PatientWhatsAppModel;
use App\Models\PlatformSecretModel;
use App\Models\WhatsAppDeliveryEventModel;
use App\Models\WhatsAppOptoutModel;
use App\Services\WhatsAppClient;
use App\Services\WhatsAppStaffStore;

class WhatsAppWebhook extends BaseController
{
    private const RECEIPT_RANK = ['sent' => 2, 'delivered' => 3, 'read' => 4];

    protected PlatformSecretModel $platformSecretModel;
    protected WhatsAppDeliveryEventModel $eventModel;
    protected NotificationAttemptModel $attemptModel;
    protected NotificationModel $notificationModel;
    protected PatientWhatsAppModel $patientWhatsAppModel;
    protected WhatsAppOptoutModel $optoutModel;
    protected ClinicNotificationChannelModel $channelModel;

    /** Only an isolated CLI harness can attach the staff candidate. */
    public function __construct(
        private readonly ?\Closure $staffInbound = null,
        private readonly ?WhatsAppStaffStore $staffStore = null,
    ) {
        if (($staffInbound === null) !== ($staffStore === null) || ($staffInbound !== null && PHP_SAPI !== 'cli')) {
            throw new \LogicException('Staff routing is offline only');
        }
        $this->platformSecretModel = new PlatformSecretModel();
        $this->eventModel = new WhatsAppDeliveryEventModel();
        $this->attemptModel = new NotificationAttemptModel();
        $this->notificationModel = new NotificationModel();
        $this->patientWhatsAppModel = new PatientWhatsAppModel();
        $this->optoutModel = new WhatsAppOptoutModel();
        $this->channelModel = new ClinicNotificationChannelModel();
    }

    /**
     * Meta webhook challenge endpoint.
     * GET /webhooks/whatsapp
     */
    public function challenge()
    {
        $mode = (string) $this->request->getGet('hub_mode');
        if ($mode === '') {
            $mode = (string) $this->request->getGet('hub.mode');
        }

        $token = (string) $this->request->getGet('hub_verify_token');
        if ($token === '') {
            $token = (string) $this->request->getGet('hub.verify_token');
        }

        $challenge = (string) $this->request->getGet('hub_challenge');
        if ($challenge === '') {
            $challenge = (string) $this->request->getGet('hub.challenge');
        }

        if ($mode !== 'subscribe' || $challenge === '') {
            return $this->response->setStatusCode(400)->setJSON(['error' => 'INVALID_CHALLENGE_REQUEST']);
        }

        $verifyToken = $this->platformSecretModel->getSecret('wa_verify_token');
        if ($verifyToken === null || $verifyToken === '') {
            log_message('error', 'WhatsApp webhook challenge failed: wa_verify_token missing');
            return $this->response->setStatusCode(503)->setJSON(['error' => 'WEBHOOK_VERIFY_TOKEN_NOT_CONFIGURED']);
        }

        if (!hash_equals((string) $verifyToken, $token)) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'INVALID_VERIFY_TOKEN']);
        }

        return $this->response
            ->setStatusCode(200)
            ->setHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->setBody($challenge);
    }

    /**
     * Meta webhook event receiver.
     * POST /webhooks/whatsapp
     */
    public function events()
    {
        $rawBody = (string) $this->request->getBody();
        $signature = trim((string) $this->request->getHeaderLine('X-Hub-Signature-256'));

        $appSecret = $this->platformSecretModel->getSecret('wa_app_secret');
        if ($appSecret === null || $appSecret === '') {
            log_message('error', 'WhatsApp webhook rejected: wa_app_secret missing');
            return $this->response->setStatusCode(503)->setJSON(['error' => 'WEBHOOK_SECRET_NOT_CONFIGURED']);
        }

        if ($signature === '') {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'MISSING_SIGNATURE']);
        }

        if (!$this->isValidWebhookSignature($rawBody, $signature, (string) $appSecret)) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'INVALID_SIGNATURE']);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return $this->response->setStatusCode(400)->setJSON(['error' => 'INVALID_JSON']);
        }

        $summary = [
            'journaled' => 0,
            'duplicates' => 0,
            'processed' => 0,
            'status_updates' => 0,
            'optouts_created' => 0,
            'identity_updates' => 0,
            'errors' => 0,
        ];

        $journalFailed = false;
        foreach ($this->extractEvents($payload) as $event) {
            // In the isolated harness, a failed command must be retryable with
            // a fresh signature. Keep patient withdrawals independent of staff.
            $atomic = $this->staffStore !== null && $event['event_type'] === 'message:text'
                && !WhatsAppOptOutText::matches($event['payload']['message']['text']['body'] ?? null);
            try {
                $inserted = $atomic ? $this->staffStore->accept(
                    $this->eventModel->db,
                    fn() => $this->journalEvent($event),
                    function () use ($event, &$summary) { $this->processEvent($event, $summary); }
                ) : $this->journalEvent($event);
            } catch (\Throwable) {
                log_message('error', 'WHATSAPP_WEBHOOK_JOURNAL_FAILED');
                $journalFailed = true;
                if ($this->staffStore === null) {
                    break;
                }
                // Later patient messages may identify the sender of a following STOP.
                continue;
            }
            if (!$inserted) {
                $summary['duplicates']++;
                continue;
            }
            $summary['journaled']++;

            try {
                if (!$atomic) {
                    $this->processEvent($event, $summary);
                }
                $summary['processed']++;
            } catch (\Throwable $e) {
                $summary['errors']++;
                log_message('error', 'WHATSAPP_WEBHOOK_EVENT_FAILED');
            }
        }

        if ($journalFailed) {
            return $this->response->setStatusCode(503)->setJSON(['error' => 'WEBHOOK_JOURNAL_UNAVAILABLE']);
        }
        return $this->response->setStatusCode(200)->setJSON([
            'success' => true,
            'summary' => $summary,
        ]);
    }

    private function extractEvents(array $payload): array
    {
        $events = [];
        $entries = $payload['entry'] ?? [];
        if (!is_array($entries)) {
            return $events;
        }

        foreach ($entries as $entryIndex => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $changes = $entry['changes'] ?? [];
            if (!is_array($changes)) {
                continue;
            }

            foreach ($changes as $changeIndex => $change) {
                if (!is_array($change)) {
                    continue;
                }

                $field = (string) ($change['field'] ?? '');
                $value = $change['value'] ?? [];
                if (!is_array($value)) {
                    continue;
                }

                $metadata = is_array($value['metadata'] ?? null) ? $value['metadata'] : [];

                if ($field === 'messages') {
                    foreach (($value['statuses'] ?? []) as $status) {
                        if (!is_array($status)) {
                            continue;
                        }
                        $providerMessageId = (string) ($status['id'] ?? '');
                        $statusType = strtolower((string) ($status['status'] ?? 'unknown'));
                        $events[] = [
                            'provider_event_id' => $providerMessageId !== '' ? $providerMessageId : $this->fallbackEventId($entryIndex, $changeIndex, 'status', $status),
                            'event_type' => 'status:' . $statusType,
                            'kind' => 'status',
                            'payload' => [
                                'entry' => $entry,
                                'change' => $change,
                                'metadata' => $metadata,
                                'status' => $status,
                                'contacts' => is_array($value['contacts'] ?? null) ? $value['contacts'] : [],
                            ],
                        ];
                    }

                    foreach (($value['messages'] ?? []) as $message) {
                        if (!is_array($message)) {
                            continue;
                        }
                        $messageId = (string) ($message['id'] ?? '');
                        $messageType = strtolower((string) ($message['type'] ?? 'unknown'));
                        $events[] = [
                            'provider_event_id' => $messageId !== '' ? $messageId : $this->fallbackEventId($entryIndex, $changeIndex, 'message', $message),
                            'event_type' => 'message:' . $messageType,
                            'kind' => 'message',
                            'payload' => [
                                'entry' => $entry,
                                'change' => $change,
                                'metadata' => $metadata,
                                'message' => $message,
                                'contacts' => is_array($value['contacts'] ?? null) ? $value['contacts'] : [],
                            ],
                        ];
                    }
                }

                if ($field === 'user_id_update') {
                    $events[] = [
                        'provider_event_id' => $this->fallbackEventId($entryIndex, $changeIndex, 'user_id_update', $value),
                        'event_type' => 'identity:user_id_update',
                        'kind' => 'identity_update',
                        'payload' => [
                            'entry' => $entry,
                            'change' => $change,
                            'metadata' => $metadata,
                            'user_id_update' => $value['user_id_update'] ?? $value,
                        ],
                    ];
                }
            }
        }

        return $events;
    }

    private function fallbackEventId(int $entryIndex, int $changeIndex, string $kind, array $payload): string
    {
        return substr(hash('sha256', $kind . '|' . $entryIndex . '|' . $changeIndex . '|' . json_encode($payload)), 0, 40);
    }

    private function journalEvent(array $event): bool
    {
        return $this->eventModel->insertOnce([
            'provider_event_id' => (string) $event['provider_event_id'],
            'event_type' => (string) $event['event_type'],
            'payload_json' => json_encode($event['payload'], JSON_THROW_ON_ERROR),
            'processed_at' => null,
        ]);
    }

    private function isValidWebhookSignature(string $rawBody, string $signature, string $appSecret): bool
    {
        if ($signature === '' || $appSecret === '') {
            return false;
        }

        $expectedSignature = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);

        return hash_equals($expectedSignature, trim($signature));
    }

    private function processEvent(array $event, array &$summary): void
    {
        if (($event['kind'] ?? '') === 'status') {
            $updated = $this->processStatusEvent($event);
            if ($updated) {
                $summary['status_updates']++;
            }
        }

        if (($event['kind'] ?? '') === 'message') {
            if ($this->processInboundMessageEvent($event)) {
                $summary['optouts_created']++;
            }
        }

        if (($event['kind'] ?? '') === 'identity_update') {
            if ($this->processIdentityUpdateEvent($event)) {
                $summary['identity_updates']++;
            }
        }

        $processed = $this->eventModel
            ->where('provider_event_id', (string) $event['provider_event_id'])
            ->where('event_type', (string) $event['event_type'])
            ->set('processed_at', 'NOW()', false)
            ->update();
        if ($this->staffStore !== null && $processed === false) {
            throw new \RuntimeException('Staff journal completion failed');
        }
    }

    private function processStatusEvent(array $event): bool
    {
        $statusPayload = $event['payload']['status'] ?? [];
        if (!is_array($statusPayload)) {
            return false;
        }

        $providerMessageId = (string) ($statusPayload['id'] ?? '');
        $status = strtolower((string) ($statusPayload['status'] ?? ''));
        if ($providerMessageId === '' || $status === '') {
            return false;
        }

        $metadata = $event['payload']['metadata'] ?? [];
        $channelClinic = $this->resolveClinicIdByWebhookMetadata($metadata);
        if (!is_array($metadata) || (array_key_exists('phone_number_id', $metadata) && $channelClinic <= 0)) {
            return false;
        }

        // Older callbacks may omit metadata. Never choose between ambiguous receipts.
        $attemptModel = $this->attemptModel->withoutTenantScope();
        if ($channelClinic > 0) {
            $attemptModel->where('clinic_id', $channelClinic);
        }
        $matches = $attemptModel->where('channel_type', 'whatsapp')
            ->where('provider_message_id', $providerMessageId)->findAll(2);
        if (count($matches) !== 1 || $matches[0]['provider_message_id'] !== $providerMessageId) {
            return false;
        }
        $attempt = $matches[0];

        $attemptId = (int) $attempt['id'];
        $clinicId = (int) ($attempt['clinic_id'] ?? 0);
        $notificationId = (int) ($attempt['notification_id'] ?? 0);

        $attemptUpdate = [];
        $notificationTargetStatus = null;

        switch ($status) {
            case 'sent':
                $attemptUpdate['status'] = 'sent';
                $notificationTargetStatus = 'sent';
                break;
            case 'delivered':
                $attemptUpdate['status'] = 'delivered';
                $notificationTargetStatus = 'delivered';
                break;
            case 'read':
                $attemptUpdate['status'] = 'read';
                $notificationTargetStatus = 'read';
                break;
            case 'failed':
            case 'undelivered':
                $attemptUpdate['status'] = 'failed_permanent';
                $errorCode = (string) ($statusPayload['errors'][0]['code'] ?? 'WA_WEBHOOK_DELIVERY_FAILED');
                $errorMessage = (string) ($statusPayload['errors'][0]['title'] ?? $statusPayload['errors'][0]['message'] ?? 'WhatsApp delivery failed');
                $attemptUpdate['error_code'] = substr($errorCode, 0, 64);
                $attemptUpdate['error_message'] = substr($errorMessage, 0, 65535);
                $notificationTargetStatus = 'failed';
                break;
            default:
                return false;
        }

        $this->upsertPatientIdentityFromWebhookPayload($channelClinic, $this->extractIdentitySnapshot($event['payload']));
        $current = $attempt['status'];
        // Preserve terminal read evidence even when the parent still needs stale recovery.
        if ($notificationTargetStatus === 'failed' && $current === 'read') {
            return true;
        }
        if (isset(self::RECEIPT_RANK[$status]) && (self::RECEIPT_RANK[$current] ?? 0) >= self::RECEIPT_RANK[$status]) {
            // A delayed success can still repair a parent left processing.
            $notificationTargetStatus = $current;
        } else {
            if (isset(self::RECEIPT_RANK[$status])) {
                $attemptModel->whereNotIn('status', self::receiptsAtOrAbove($status));
            } else {
                $attemptModel->where('status !=', 'read');
            }
            $saved = $attemptModel->where('clinic_id', $clinicId)->where('notification_id', $notificationId)
                ->where('channel_type', 'whatsapp')->where('provider_message_id', $providerMessageId)
                ->update($attemptId, $attemptUpdate);
            if (!$saved) {
                return false;
            }
        }

        if ($notificationId > 0 && $clinicId > 0) {
            $this->applyParentNotificationWebhookStatus(
                $clinicId, $notificationId, $notificationTargetStatus, $attemptUpdate['error_code'] ?? null,
                $attemptId, $providerMessageId
            );
        }

        return true;
    }

    private static function receiptsAtOrAbove(string $status): array
    {
        return array_keys(array_filter(self::RECEIPT_RANK, static fn(int $rank): bool => $rank >= self::RECEIPT_RANK[$status]));
    }

    private function applyParentNotificationWebhookStatus(
        int $clinicId,
        int $notificationId,
        ?string $targetStatus,
        ?string $errorCode,
        int $attemptId,
        string $providerMessageId
    ): void {
        if ($targetStatus === null || $targetStatus === '') {
            return;
        }

        $notificationModel = $this->notificationModel->withoutTenantScope();
        $notification = $notificationModel
            ->where('id', $notificationId)
            ->where('clinic_id', $clinicId)
            ->first();

        if (!$notification) {
            return;
        }

        $current = (string) ($notification['status'] ?? '');
        $update = null;

        if (isset(self::RECEIPT_RANK[$targetStatus])) {
            if (self::RECEIPT_RANK[$targetStatus] > (self::RECEIPT_RANK[$current] ?? 0)) {
                $notificationModel->whereNotIn('status', self::receiptsAtOrAbove($targetStatus));
                $update = ['status' => $targetStatus, 'locked_at' => null, 'locked_by' => null];
            }
        } elseif ($targetStatus === 'failed') {
            // Do not downgrade a read notification.
            if ($current !== 'read') {
                // Zero changed rows can mean a duplicate or a lost race. Even a successful
                // failure write can be superseded before this parent UPDATE.
                $notificationModel->where('status !=', 'read')->whereIn('id', static function ($query) use (
                    $clinicId, $notificationId, $attemptId, $providerMessageId
                ) {
                    return $query->select('notification_id')->from('notification_attempts')->where([
                        'id' => $attemptId,
                        'clinic_id' => $clinicId,
                        'notification_id' => $notificationId,
                        'channel_type' => 'whatsapp',
                        'provider_message_id' => $providerMessageId,
                        'status' => 'failed_permanent',
                    ]);
                });
                $update = [
                    'status' => 'failed',
                    'failure_reason' => substr('WA_WEBHOOK_FAILED:' . ($errorCode ?: 'UNKNOWN'), 0, 100),
                ];
            }
        }

        if ($update !== null) {
            // Dispatch may have released the observed claim with a weaker success.
            // Keep the rank and tenant predicates outside both ownership branches.
            $allowReleased = $current === 'processing' && isset(self::RECEIPT_RANK[$targetStatus]);
            if ($allowReleased) {
                $notificationModel->groupStart()->groupStart();
            }
            $notificationModel->where('locked_at', $notification['locked_at'] ?? null)
                ->where('locked_by', $notification['locked_by'] ?? null);
            if ($allowReleased) {
                $notificationModel->groupEnd()->orGroupStart()
                    ->where('locked_at', null)->where('locked_by', null)
                    ->whereIn('status', array_keys(self::RECEIPT_RANK))
                    ->groupEnd()->groupEnd();
            }
            $notificationModel->where('channel_type', 'whatsapp')
                ->where('clinic_id', $clinicId)->update($notificationId, $update);
        }
    }

    private function processInboundMessageEvent(array $event): bool
    {
        $message = $event['payload']['message'] ?? [];
        if (!is_array($message)) {
            return false;
        }

        $textBody = $message['text']['body'] ?? null;
        $metadata = $event['payload']['metadata'] ?? [];
        $clinicId = $this->resolveClinicIdByWebhookMetadata($metadata);
        if ($clinicId <= 0) {
            log_message('warning', 'WhatsApp inbound message ignored: clinic could not be resolved for webhook metadata.');
            return false;
        }

        $identity = $this->extractIdentitySnapshot($event['payload']);
        $patientRow = $this->upsertPatientIdentityFromWebhookPayload($clinicId, $identity, $patientMatched);
        $withdrawn = $this->recordPatientWithdrawal($event, $clinicId, $identity, $patientRow, $textBody);

        // Only reached for a fresh, signature-verified event. An ambiguous match
        // vetoes staff access just as a unique patient does. Keep STOP independent.
        if ($this->staffInbound !== null && ($event['event_type'] ?? null) === 'message:text'
            && $patientMatched !== null && $identity['wa_number'] !== null) {
            ($this->staffInbound)((int) $this->eventModel->getInsertID(), $clinicId,
                $identity['wa_number'], $patientMatched, $event['payload']);
        }
        return $withdrawn;
    }

    private function recordPatientWithdrawal(array $event, int $clinicId, array $identity, ?array $patientRow, mixed $textBody): bool
    {
        if (!in_array($event['event_type'] ?? 'message:inbound', WhatsAppOptOutText::EVENT_TYPES, true)
            || !WhatsAppOptOutText::matches($textBody)) {
            return false;
        }

        $waNumber = trim((string) ($identity['wa_number'] ?? ''));

        if ($waNumber === '') {
            return false;
        }

        $snapshot = [
            'clinic_id' => $clinicId,
            'patient_id' => $patientRow['patient_id'] ?? null,
            'wa_number' => $waNumber,
            'bsuid' => $identity['bsuid'] ?? ($patientRow['bsuid'] ?? null),
            'parent_bsuid' => $identity['parent_bsuid'] ?? ($patientRow['parent_bsuid'] ?? null),
        ];

        // A new linked STOP must not be swallowed by an older address-only record.
        $optoutModel = $this->optoutModel->withoutTenantScope();
        $exists = $optoutModel->where($snapshot)->first();
        if ($exists) {
            return false;
        }

        return $optoutModel->insert($snapshot + [
            'source' => 'webhook',
            'created_at' => date('Y-m-d H:i:s'),
        ]) !== false;
    }

    private function processIdentityUpdateEvent(array $event): bool
    {
        $clinicId = $this->resolveClinicIdByWebhookMetadata($event['payload']['metadata'] ?? []);
        if ($clinicId <= 0) {
            log_message('warning', 'WhatsApp identity update ignored: clinic could not be resolved for webhook metadata.');
            return false;
        }

        $payload = $event['payload']['user_id_update'] ?? [];
        if (!is_array($payload)) {
            return false;
        }

        $previousBsuid = trim((string) ($payload['user_id']['previous'] ?? ''));
        $currentBsuid = trim((string) ($payload['user_id']['current'] ?? ''));
        $previousParentBsuid = trim((string) ($payload['parent_user_id']['previous'] ?? ''));
        $currentParentBsuid = trim((string) ($payload['parent_user_id']['current'] ?? ''));
        $waNumber = preg_replace('/\D+/', '', (string) ($payload['wa_id'] ?? ''));
        $waNumber = is_string($waNumber) ? $waNumber : '';

        if ($previousBsuid === '' && $currentBsuid === '' && $previousParentBsuid === '' && $currentParentBsuid === '' && $waNumber === '') {
            return false;
        }

        $row = $this->uniqueWebhookPatient($clinicId, $waNumber,
            [$previousBsuid, $currentBsuid], [$previousParentBsuid, $currentParentBsuid]);
        if (!$row) {
            return false;
        }

        $update = [];
        if ($waNumber !== '') {
            $update['wa_number'] = $waNumber;
        }
        if ($currentBsuid !== '') {
            $update['bsuid'] = $currentBsuid;
        }
        if ($currentParentBsuid !== '') {
            $update['parent_bsuid'] = $currentParentBsuid;
        }
        $update['resolution_status'] = 'verified';
        $update['verified_at'] = date('Y-m-d H:i:s');
        $update['last_error_code'] = null;

        return (bool) $this->patientWhatsAppModel->withoutTenantScope()->update((int) $row['id'], $update);
    }

    private function resolveClinicIdByWebhookMetadata($metadata): int
    {
        if (!is_array($metadata)) {
            return 0;
        }

        return $this->resolveClinicIdByPhoneNumberId(trim((string) ($metadata['phone_number_id'] ?? '')));
    }

    private function extractIdentitySnapshot(array $payload): array
    {
        $message = is_array($payload['message'] ?? null) ? $payload['message'] : [];
        $status = is_array($payload['status'] ?? null) ? $payload['status'] : [];
        $contacts = is_array($payload['contacts'] ?? null) ? $payload['contacts'] : [];
        $address = $message['from'] ?? $status['recipient_id'] ?? null;
        // Retain the contact-only fallback for a single inbound message.
        $change = $payload['change']['value'] ?? [];
        if ($address === null && $message && count($contacts) === 1
            && is_array($change['messages'] ?? null) && count($change['messages']) === 1
            && empty($change['statuses'])) {
            $address = $contacts[0]['wa_id'] ?? null;
        }
        $waNumber = is_scalar($address) ? preg_replace('/\D+/', '', (string) $address) : '';
        // Contacts belong to the whole change. Only enrich a uniquely matched sender.
        $contact = [];
        foreach ($contacts as $candidate) {
            $id = $candidate['wa_id'] ?? null;
            if ($waNumber === '' || !is_scalar($id) || preg_replace('/\D+/', '', (string) $id) !== $waNumber) {
                continue;
            }
            if ($contact) {
                $contact = [];
                break;
            }
            $contact = $candidate;
        }

        $username = trim((string) (
            $message['username']
            ?? $status['username']
            ?? $contact['profile']['username']
            ?? ''
        ));

        return [
            'wa_number' => $waNumber !== '' ? $waNumber : null,
            'bsuid' => $this->normalizeIdentifier(
                (string) ($message['user_id'] ?? $status['user_id'] ?? $contact['user_id'] ?? '')
            ),
            'parent_bsuid' => $this->normalizeIdentifier(
                (string) ($message['parent_user_id'] ?? $status['parent_user_id'] ?? $contact['parent_user_id'] ?? '')
            ),
            'username' => $username !== '' ? $username : null,
        ];
    }

    // All supplied identifiers must resolve to at most one clinic row before any write.
    private function uniqueWebhookPatient(int $clinicId, string $number, array $subjects, array $parents, ?bool &$patientMatched = null): ?array
    {
        $keys = array_filter([
            'wa_number' => $number === '' ? [] : [$number, '+' . $number],
            'bsuid' => array_diff($subjects, ['']),
            'parent_bsuid' => array_diff($parents, ['']),
        ]);
        if ($clinicId <= 0 || !$keys) {
            return null;
        }

        $builder = $this->patientWhatsAppModel->withoutTenantScope()->where('clinic_id', $clinicId)->groupStart();
        foreach ($keys as $column => $values) {
            $builder->orWhereIn($column, $values);
        }
        $matches = $builder->groupEnd()->findAll(2);
        $patientMatched = $matches !== [];
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function upsertPatientIdentityFromWebhookPayload(int $clinicId, array $identity, ?bool &$patientMatched = null): ?array
    {
        $waNumber = trim((string) ($identity['wa_number'] ?? ''));
        $bsuid = trim((string) ($identity['bsuid'] ?? ''));
        $parentBsuid = trim((string) ($identity['parent_bsuid'] ?? ''));
        $username = trim((string) ($identity['username'] ?? ''));

        $row = $this->uniqueWebhookPatient($clinicId, $waNumber, [$bsuid], [$parentBsuid], $patientMatched);
        if (!$row) {
            return null;
        }

        $update = [
            'resolution_status' => 'verified',
            'verified_at' => date('Y-m-d H:i:s'),
            'last_error_code' => null,
        ];
        if ($waNumber !== '') {
            $update['wa_number'] = $waNumber;
        }
        if ($bsuid !== '') {
            $update['bsuid'] = $bsuid;
        }
        if ($parentBsuid !== '') {
            $update['parent_bsuid'] = $parentBsuid;
        }
        if ($username !== '') {
            $update['username'] = $username;
        }

        $this->patientWhatsAppModel->withoutTenantScope()->update((int) $row['id'], $update);
        return $row;
    }

    private function normalizeIdentifier(string $value): ?string
    {
        $value = trim($value);
        return $value !== '' ? $value : null;
    }

    private function resolveClinicIdByPhoneNumberId(string $phoneNumberId): int
    {
        if ($phoneNumberId === '') {
            return 0;
        }

        try {
            $platform = trim((string) $this->platformSecretModel->webhookSenderId());
        } catch (\Throwable) {
            return 0;
        }
        $isPlatform = hash_equals($platform, $phoneNumberId);
        $rows = $this->channelModel
            ->withoutTenantScope()
            ->where('channel_type', 'whatsapp')
            ->findAll();

        $owner = 0;
        $platformCandidate = 0;
        foreach ($rows as $row) {
            $clinicId = (int) ($row['clinic_id'] ?? 0);
            if ($clinicId <= 0) {
                continue;
            }

            $encoded = $row['config_encrypted'] ?? null;
            if ($encoded === null || $encoded === '') {
                continue;
            }

            // An unreadable channel could be a second owner of this sender.
            $config = $this->channelModel->decodeConfigRow($row);
            if ($config === null) {
                return 0;
            }

            // Missing sender and error-100 retries can both use the platform sender.
            // A potential fallback is a veto only, never evidence of ownership.
            if ($isPlatform && $config !== []) {
                if ($platformCandidate !== 0 && $platformCandidate !== $clinicId) {
                    return 0;
                }
                $platformCandidate = $clinicId;
            }
            $configured = WhatsAppClient::clinicSenderId($config);
            if ($configured !== '' && hash_equals($configured, $phoneNumberId)) {
                if ($owner !== 0 && $owner !== $clinicId) {
                    return 0;
                }
                $owner = $clinicId;
            }
        }

        return $owner;
    }
}
