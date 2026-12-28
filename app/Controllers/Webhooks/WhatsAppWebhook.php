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
            // Withdrawal and journal completion share one transaction. The optional
            // offline staff callback only runs after the patient's request is durable.
            $withdrawal = in_array($event['event_type'], WhatsAppOptOutText::EVENT_TYPES, true)
                && WhatsAppOptOutText::matches($event['payload']['message']['text']['body'] ?? null);
            $staffCommand = !$withdrawal && $this->staffStore !== null && $event['event_type'] === 'message:text';
            $afterWithdrawal = null;
            try {
                $insert = fn() => $this->journalEvent($event);
                $process = function () use ($event, &$summary, &$afterWithdrawal) {
                    $this->processEvent($event, $summary, $afterWithdrawal);
                };
                $inserted = match (true) {
                    $withdrawal => $this->eventModel->acceptWithdrawal($insert, $process),
                    $staffCommand => $this->staffStore->accept($this->eventModel->db, $insert, $process),
                    default => $insert(),
                };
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
                if (!$withdrawal && !$staffCommand) {
                    $process();
                }
                if ($afterWithdrawal) {
                    // The CLI-only staff harness validates a fresh, still-unprocessed journal row.
                    $afterWithdrawal();
                    $this->completeJournal($event);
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
                            'payload' => self::eventPayload($value, 'status', $status),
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
                            'payload' => self::eventPayload($value, 'message', $message),
                        ];
                    }
                }

                if ($field === 'user_id_update') {
                    $events[] = [
                        'provider_event_id' => $this->fallbackEventId($entryIndex, $changeIndex, 'user_id_update', $value),
                        'event_type' => 'identity:user_id_update',
                        'kind' => 'identity_update',
                        'payload' => ['metadata' => array_intersect_key($metadata, ['phone_number_id'=>true])]
                            + (self::identityUpdate($value) ?? []),
                    ];
                }
            }
        }

        return $events;
    }

    /** Keep duplicate matches so ambiguous identity still vetoes staff access. */
    private static function eventPayload(array $value, string $kind, array $item): array
    {
        $metadata = is_array($value['metadata'] ?? null) ? $value['metadata'] : [];
        $contacts = is_array($value['contacts'] ?? null) ? $value['contacts'] : [];
        $address = $kind === 'message' ? ($item['from'] ?? null) : ($item['recipient_id'] ?? null);
        $number = is_scalar($address) ? preg_replace('/\D+/', '', (string) $address) : '';
        $single = $kind === 'message' && $address === null && count($contacts) === 1
            && count($value['messages']) === 1 && empty($value['statuses']);
        $matches = [];
        foreach ($contacts as $contact) {
            $id = $contact['wa_id'] ?? null;
            if (!is_array($contact) || (!$single && ($number === '' || !is_scalar($id)
                || preg_replace('/\D+/', '', (string) $id) !== $number))) {
                continue;
            }
            $match = array_intersect_key($contact, array_flip(['wa_id', 'user_id', 'parent_user_id']));
            if (isset($contact['profile']['username'])) {
                $match['profile']['username'] = $contact['profile']['username'];
            }
            $matches[] = $match;
        }
        $event = array_intersect_key($item, array_flip(['id', 'timestamp', 'user_id', 'parent_user_id', 'username']));
        if ($kind === 'message') {
            $event += array_intersect_key($item, ['type'=>true, 'from'=>true]);
            // Retain only the disqualifying signal, never group IDs or quoted content.
            if (array_key_exists('group_id', $item) || (array_key_exists('context', $item)
                && (!is_array($item['context']) || !empty($item['context']['forwarded'])
                    || !empty($item['context']['frequently_forwarded'])))) {
                $event['staff_excluded'] = true;
            }
            if (isset($item['text']['body'])) {
                $event['text']['body'] = $item['text']['body'];
            }
        } else {
            $event += array_intersect_key($item, ['status'=>true, 'recipient_id'=>true]);
            if (isset($item['errors'][0]['code'])) {
                $event['errors'][0]['code'] = $item['errors'][0]['code'];
            }
        }
        return ['metadata'=>array_intersect_key($metadata, ['phone_number_id'=>true]),
            $kind=>$event, 'contacts'=>$matches, 'single_contact'=>$single];
    }

    private function fallbackEventId(int $entryIndex, int $changeIndex, string $kind, array $payload): string
    {
        return substr(hash('sha256', $kind . '|' . $entryIndex . '|' . $changeIndex . '|' . json_encode($payload)), 0, 40);
    }

    private function journalEvent(array $event): bool
    {
        // Only the isolated staff worker revalidates commands against their original text.
        // The operational console needs a withdrawal signal, never a copy of the conversation.
        if ($this->staffInbound === null && ($event['kind'] ?? '') === 'message') {
            $body = $event['payload']['message']['text']['body'] ?? null;
            unset($event['payload']['message']['text']);
            if (in_array($event['event_type'], WhatsAppOptOutText::EVENT_TYPES, true)
                && WhatsAppOptOutText::matches($body)) {
                $event['payload']['withdrawal_requested'] = true;
            }
        }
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

    private function processEvent(array $event, array &$summary, ?\Closure &$afterWithdrawal = null): void
    {
        if (($event['kind'] ?? '') === 'status') {
            $updated = $this->processStatusEvent($event);
            if ($updated) {
                $summary['status_updates']++;
            }
        }

        if (($event['kind'] ?? '') === 'message') {
            if ($this->processInboundMessageEvent($event, $afterWithdrawal)) {
                $summary['optouts_created']++;
            }
        }

        if (($event['kind'] ?? '') === 'identity_update') {
            if ($this->processIdentityUpdateEvent($event)) {
                $summary['identity_updates']++;
            }
        }

        if (!$afterWithdrawal) {
            $this->completeJournal($event);
        }
    }

    private function completeJournal(array $event): void
    {
        $processed = $this->eventModel
            ->where('provider_event_id', (string) $event['provider_event_id'])
            ->where('event_type', (string) $event['event_type'])
            ->set('processed_at', 'NOW()', false)
            ->update();
        if ($processed === false) {
            throw new \RuntimeException('Webhook journal completion failed');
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

        $current = $attempt['status'];
        // Preserve delivered and read evidence even when the parent still needs stale recovery.
        if ($notificationTargetStatus === 'failed' && in_array($current, ['delivered', 'read'], true)) {
            return true;
        }
        if (isset(self::RECEIPT_RANK[$status]) && (self::RECEIPT_RANK[$current] ?? 0) >= self::RECEIPT_RANK[$status]) {
            // A delayed success can still repair a parent left processing.
            $notificationTargetStatus = $current;
        } else {
            if (isset(self::RECEIPT_RANK[$status])) {
                $attemptModel->whereNotIn('status', self::receiptsAtOrAbove($status));
            } else {
                $attemptModel->whereNotIn('status', ['delivered', 'read']);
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
                $attemptId, $providerMessageId,
                $channelClinic === $clinicId ? $this->extractIdentitySnapshot($event['payload']) : null,
                (string) ($attempt['created_at'] ?? '')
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
        string $providerMessageId,
        ?array $receiptIdentity = null,
        string $attemptedAt = ''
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
            // Keep delivery evidence when a failure arrives late.
            if (!in_array($current, ['delivered', 'read'], true)) {
                // Zero changed rows can mean a duplicate or a lost race. Even a successful
                // failure write can be superseded before this parent UPDATE.
                $notificationModel->whereNotIn('status', ['delivered', 'read'])->whereIn('id', static function ($query) use (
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

        // Delivery evidence stands even when the optional identity lookup cannot acquire its lock.
        if ($receiptIdentity && ($notification['channel_type'] ?? '') === 'whatsapp'
            && ($notification['recipient_type'] ?? '') === 'patient' && (int) ($notification['recipient_id'] ?? 0) > 0) {
            try {
                $this->upsertPatientIdentityFromWebhookPayload($clinicId, $receiptIdentity,
                    receiptPatient: (int) $notification['recipient_id'], attemptedAt: $attemptedAt);
            } catch (\Throwable) {
                log_message('warning', 'WHATSAPP_RECEIPT_CONTACT_SKIPPED');
            }
        }
    }

    private function processInboundMessageEvent(array $event, ?\Closure &$afterWithdrawal = null): bool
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
            && empty($event['payload']['message']['staff_excluded'])
            && $patientMatched !== null && $identity['wa_number'] !== null) {
            $journalId = (int) $this->eventModel->getInsertID();
            $deliver = fn() => ($this->staffInbound)($journalId, $clinicId,
                $identity['wa_number'], $patientMatched, $event['payload']);
            if (WhatsAppOptOutText::matches($textBody)) {
                $afterWithdrawal = $deliver;
            } else {
                $deliver();
            }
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

        if ($waNumber === '' && empty($identity['bsuid']) && empty($identity['parent_bsuid'])) {
            return false;
        }

        $snapshot = [
            'clinic_id' => $clinicId,
            'patient_id' => $patientRow['patient_id'] ?? null,
            'wa_number' => $waNumber !== '' ? $waNumber : null,
            'bsuid' => $identity['bsuid'] ?? ($patientRow['bsuid'] ?? null),
            'parent_bsuid' => $identity['parent_bsuid'] ?? ($patientRow['parent_bsuid'] ?? null),
        ];

        // A new linked STOP must not be swallowed by an older address-only record.
        $optoutModel = $this->optoutModel->withoutTenantScope();
        $exists = $optoutModel->where($snapshot)->first();
        if ($exists) {
            return false;
        }

        if ($optoutModel->insert($snapshot + [
            'source' => 'webhook',
            'created_at' => date('Y-m-d H:i:s'),
        ]) === false) {
            throw new \RuntimeException('Withdrawal could not be recorded.');
        }
        return true;
    }

    /** Read the original change so a sibling wa_id participates in the same locked lookup. */
    private static function identityUpdate(array $value): ?array
    {
        $nested = array_key_exists('user_id_update', $value);
        $change = $nested ? $value['user_id_update'] : $value;
        if (!is_array($change) || (!isset($change['user_id']) && !isset($change['parent_user_id']))) {
            return null;
        }

        $identity = [];
        foreach ($nested ? [$change, $value] : [$change] as $source) {
            if (array_key_exists('wa_id', $source)) {
                $address = $source['wa_id'];
                if (!is_string($address) || !preg_match('/^\+?([0-9]{8,15})$/D', $address, $matches)
                    || (isset($identity['wa_id']) && $identity['wa_id'] !== $matches[1])) {
                    return null;
                }
                $identity['wa_id'] = $matches[1];
            }

            foreach (['user_id', 'parent_user_id'] as $field) {
                if (!array_key_exists($field, $source)) {
                    continue;
                }
                $pair = $source[$field];
                if (!is_array($pair) || !isset($pair['current'])) {
                    return null;
                }
                foreach (['previous', 'current'] as $key) {
                    if (!array_key_exists($key, $pair)) {
                        continue;
                    }
                    $id = $pair[$key];
                    if (!is_string($id) || !preg_match('/^[^\s\p{C}]{1,128}$/uD', $id)
                        || (isset($identity[$field][$key]) && $identity[$field][$key] !== $id)) {
                        return null;
                    }
                    $identity[$field][$key] = $id;
                }
            }
        }
        return $identity;
    }

    private function processIdentityUpdateEvent(array $event): bool
    {
        $value = $event['payload']['change']['value'] ?? $event['payload'] ?? [];
        $payload = is_array($value) ? self::identityUpdate($value) : null;
        if ($payload === null || !is_string($event['payload']['metadata']['phone_number_id'] ?? null)) {
            return false;
        }

        $clinicId = $this->resolveClinicIdByWebhookMetadata($event['payload']['metadata'] ?? []);
        if ($clinicId <= 0) {
            log_message('warning', 'WhatsApp identity update ignored: clinic could not be resolved for webhook metadata.');
            return false;
        }

        $previousBsuid = $payload['user_id']['previous'] ?? '';
        $currentBsuid = $payload['user_id']['current'] ?? '';
        $previousParentBsuid = $payload['parent_user_id']['previous'] ?? '';
        $currentParentBsuid = $payload['parent_user_id']['current'] ?? '';
        $waNumber = $payload['wa_id'] ?? '';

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

        return $this->updateUniqueWebhookPatient($clinicId, $waNumber,
            [$previousBsuid, $currentBsuid], [$previousParentBsuid, $currentParentBsuid], $update,
            previousIdentity: ['wa_number' => $waNumber, 'bsuid' => $previousBsuid, 'parent_bsuid' => $previousParentBsuid]
        ) !== null;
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
        $single = $address === null && $message && count($contacts) === 1 && is_array($contacts[0] ?? null)
            && ($payload['single_contact'] ?? false) === true;
        if ($single) {
            $address = $contacts[0]['wa_id'] ?? null;
        }
        $waNumber = is_scalar($address) ? preg_replace('/\D+/', '', (string) $address) : '';
        // Contacts belong to the whole change. Only enrich a uniquely matched sender.
        $contact = $single && $address === null ? $contacts[0] : [];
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

    /**
     * Both columns contain local wall times with no offset. Contact edits can run
     * in a clinic zone and attempts in a worker zone, even after the clinic moves.
     * Enrich only if the latest possible edit precedes the earliest possible send.
     */
    private static function registrationPrecedesAttempt(string $changed, string $attempt): bool
    {
        $format = 'Y-m-d H:i:s';
        $latestEdit = \DateTimeImmutable::createFromFormat('!'.$format, $changed, new \DateTimeZone('-12:00'));
        $firstSend = \DateTimeImmutable::createFromFormat('!'.$format, $attempt, new \DateTimeZone('+14:00'));
        return $latestEdit && $firstSend && $latestEdit->format($format) === $changed
            && $firstSend->format($format) === $attempt && $latestEdit < $firstSend;
    }

    // All supplied identifiers must resolve to at most one clinic row before any write.
    private function updateUniqueWebhookPatient(
        int $clinicId, string $number, array $subjects, array $parents, array $update,
        ?bool &$patientMatched = null, ?int $receiptPatient = null, string $attemptedAt = '',
        array $previousIdentity = []
    ): ?array
    {
        $keys = array_filter([
            'wa_number' => $number === '' ? [] : [$number, '+' . $number],
            'bsuid' => array_diff($subjects, ['']),
            'parent_bsuid' => array_diff($parents, ['']),
        ]);
        if ($clinicId <= 0 || !$keys) {
            return null;
        }

        $model = $this->patientWhatsAppModel->withoutTenantScope();
        return $model->withIdentityLock($clinicId, static function () use (
            $model, $clinicId, $keys, $number, $update, &$patientMatched, $receiptPatient, $attemptedAt, $previousIdentity
        ): ?array {
            $matches = $model->lockedIdentityMatches($clinicId, $keys);
            $patientMatched = $matches !== [];
            if (count($matches) !== 1) {
                return null;
            }
            $row = $matches[0];
            // An ID rotation cannot replace a registered number or undo a later rotation.
            foreach ($previousIdentity as $column => $previous) {
                if ($previous !== '' && ($row[$column] ?? '') !== ''
                    && !in_array($row[$column], $keys[$column], true)) {
                    return null;
                }
            }
            if ($receiptPatient !== null) {
                $changedAt = $row['updated_at'] ?? $row['created_at'] ?? '';
                if ((int) $row['patient_id'] !== $receiptPatient
                    || !self::registrationPrecedesAttempt($changedAt, $attemptedAt)) {
                    return null;
                }
                // A delayed receipt may confirm a destination, never replace it.
                if ($number !== '' && !in_array($row['wa_number'] ?? null, $keys['wa_number'], true)) {
                    return null;
                }
                foreach (['bsuid', 'parent_bsuid'] as $key) {
                    if (!empty($row[$key]) && isset($update[$key]) && $row[$key] !== $update[$key]) {
                        return null;
                    }
                }
            }
            return $model->updateMatchedIdentity($row, $update) ? $row : null;
        });
    }

    private function upsertPatientIdentityFromWebhookPayload(
        int $clinicId, array $identity, ?bool &$patientMatched = null, ?int $receiptPatient = null, string $attemptedAt = ''
    ): ?array {
        $waNumber = trim((string) ($identity['wa_number'] ?? ''));
        $bsuid = trim((string) ($identity['bsuid'] ?? ''));
        $parentBsuid = trim((string) ($identity['parent_bsuid'] ?? ''));
        $username = trim((string) ($identity['username'] ?? ''));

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

        return $this->updateUniqueWebhookPatient($clinicId, $waNumber, [$bsuid], [$parentBsuid], $update,
            $patientMatched, $receiptPatient, $attemptedAt);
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
        return $this->channelModel->whatsAppOwner($phoneNumberId, $isPlatform);
    }
}
