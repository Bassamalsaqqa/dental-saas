<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RoleModel;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Isolated candidate. All callbacks are trusted server adapters, never request fields.
 * session() loads verified app selection. Only the signed webhook calls inbound().
 * directory(clinic, binary sender digest, signed identifiers) returns current matches with fresh
 * access and clinicNow. Revoke under the binding lock on every directory reassignment.
 * Times are UTC. Policy durations (seconds) come from the caller, not chat.
 */
final class WhatsAppStaffAssistant
{
    public function __construct(
        private readonly WhatsAppStaffStore $store,
        private readonly PermissionService $permissions,
        RoleModel $roles, // Retain positional and named callers. PermissionService owns all grant reads.
        private readonly PlanGuard $plan,
        private readonly string $key,
        private readonly Closure $session,
        private readonly Closure $directory,
        private readonly Closure $clock,
        private readonly int $proofLifetime,
        private readonly int $jobLifetime,
        private readonly int $lease,
        private readonly int $retryDelay,
        private readonly int $maxAttempts,
    ) {
        if (strlen($key) < 32 || min($proofLifetime, $jobLifetime, $lease, $retryDelay, $maxAttempts) < 1
            || $maxAttempts > 65535) {
            throw new \InvalidArgumentException('Invalid staff policy');
        }
    }

    /** Reconstruct only from admitted journal entries. No copied message, patient name or amount. */
    private function turn(array $job, int $depth = 0): ?array
    {
        if ($depth >= 12 || empty($job['journal_digest']) || $job['expires_at'] <= self::stamp($this->now())) return null;
        $row = $this->store->journal((int)$job['event_id']);
        if (!$row || !hash_equals($job['journal_digest'], hash('sha256', $row['payload_json'], true))) return null;
        $body = json_decode($row['payload_json'], true)['message']['text']['body'] ?? null;
        if (!is_string($body)) return null;
        $previous = [];
        if (!empty($job['prior_event'])) {
            $parent = $this->store->deliveredTurn((int)$job['prior_event']);
            if (!$parent) return null;
            foreach (['clinic_id','sender_digest','user_id','link_revision','turn_date'] as $field) {
                if ($parent[$field] !== $job[$field]) return null;
            }
            $previous = $this->turn($parent, $depth + 1)['query'] ?? null;
            if (!$previous) return null;
        }
        $query = ClinicAssistantLanguage::parse($body, $previous);
        return $query['intent'] === 'clarify' ? null : compact('query', 'previous');
    }

    private function currentTurn(array $job): ?array
    {
        $link = $this->store->link((int)$job['clinic_id'], $job['sender_digest']);
        if ((int)($link['current_event'] ?? 0) !== (int)$job['event_id']
            || (int)$link['revision'] !== (int)$job['link_revision'] || $link['state'] !== 'linked'
            || (int)$link['user_id'] !== (int)$job['user_id']) return null;
        return $this->turn($job);
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
    }

    private static function stamp(DateTimeImmutable $now, int $seconds = 0): string
    {
        return $now->modify("+$seconds seconds")->format('Y-m-d H:i:s.u');
    }

    public function senderDigest(string $number): string
    {
        if (!preg_match('/^[0-9]+$/D', $number)) {
            throw new \InvalidArgumentException('Expected canonical sender');
        }
        return hash_hmac('sha256', 'sender:' . $number, $this->key, true);
    }

    private function access(int $clinic, string $sender, int $actor, array $identity = []): ?array
    {
        $rows = ($this->directory)($clinic, $sender, $identity);
        if ($clinic < 1 || $actor < 1 || !is_array($rows) || count($rows) !== 1) {
            return null;
        }
        $row = $rows[0] ?? null;
        if (!is_array($row) || ($row['actor'] ?? null) !== $actor || ($row['clinic'] ?? null) !== $clinic
            || ($row['sender_digest'] ?? null) !== $sender || ($row['patientMatches'] ?? null) !== 0
            || (isset($row['number']) && $this->senderDigest($row['number']) !== $sender)
            || !(($row['clinicNow'] ?? null) instanceof DateTimeImmutable) || !WhatsAppStaffText::eligible($row)) {
            return null;
        }
        // Never consult ambient global mode or the worker's web session.
        $grants = $this->permissions->tenantGrants($actor, $clinic);
        if (!$grants || !$this->plan->allowsWhatsAppSetup($clinic)) return null;
        $canView = isset($grants['appointments']['view']) || isset($grants['appointments']['read']);
        $canReport = isset($grants['finance']['reports']);
        $reportsEntitled = $this->plan->canAccessFinanceReports($clinic, true);
        if (!$canView && !($canReport && $reportsEntitled)) {
            return null;
        }
        return [
            'appointments.view' => $canView,
            'patients.view' => isset($grants['patients']['view']),
            'paymentDraft' => isset($grants['patients']['view'], $grants['finance']['edit'], $grants['finance']['view']),
            'appointments.create' => isset($grants['appointments']['create']),
            'finance.reports' => $canReport,
            'reportsEntitled' => $reportsEntitled,
        ] + $row;
    }

    private function selected(): ?array
    {
        $app = ($this->session)();
        if (($app['verified'] ?? null) !== true || !is_int($app['actor'] ?? null) || $app['actor'] < 1
            || !is_int($app['clinic'] ?? null) || $app['clinic'] < 1) {
            return null;
        }
        return $app;
    }

    private function change(int $clinic, string $sender, ?array $old, string $state, ?int $actor, ?string $code = null): void
    {
        $now = $this->now();
        $revision = (int) ($old['revision'] ?? 0);
        $this->store->saveLink($clinic, $sender, $revision, [
            'current_event'=>null, 'revision' => $revision + 1, 'user_id' => $actor, 'state' => $state,
            'changed_at' => self::stamp($now),
            'challenge_digest' => $code === null ? null : hash_hmac('sha256', 'proof:' . $code, $this->key, true),
            'challenge_expires_at' => $code === null ? null : self::stamp($now, $this->proofLifetime),
        ]);
    }

    public function begin(string $number): ?string
    {
        $sender = $this->senderDigest($number);
        return $this->store->atomic(function () use ($sender) {
            $app = $this->selected();
            if (!$app) {
                return null;
            }
            $clinic = $app['clinic'];
            $old = $this->store->link($clinic, $sender);
            if (in_array($old['state'] ?? null, ['linked', 'suppressed'], true)
                || !$this->access($clinic, $sender, $app['actor'])) {
                return null;
            }
            $code = 'LINK-' . bin2hex(random_bytes(16));
            $this->change($clinic, $sender, $old, 'pending', $app['actor'], $code);
            return $code;
        });
    }

    public function disconnect(string $number): bool
    {
        $app = $this->selected();
        return $app && $this->revoke($app['clinic'], $number, $app['actor']);
    }

    /** Trusted membership/number change hook, including when the old user is inactive. */
    public function revoke(int $clinic, string $number, int $formerActor): bool
    {
        $sender = $this->senderDigest($number);
        return $this->store->atomic(function () use ($clinic, $sender, $formerActor) {
            $old = $this->store->link($clinic, $sender);
            if (!$old || (int) $old['user_id'] !== $formerActor || !in_array($old['state'], ['pending', 'linked'], true)) {
                return false;
            }
            $this->change($clinic, $sender, $old, 'revoked', $formerActor);
            return true;
        });
    }

    /** The patient snapshot can omit ambiguous evidence. Staff must reject it instead. */
    private static function staffIdentity(array $payload, string $number): ?array
    {
        $message = $payload['message'] ?? [];
        if (!empty($message['staff_excluded']) || isset($message['group_id']) || !empty($message['context']['forwarded'])
            || !empty($message['context']['frequently_forwarded'])) return null;
        $contact = null;
        foreach ($payload['contacts'] ?? [] as $candidate) {
            $id = $candidate['wa_id'] ?? null;
            if (!is_scalar($id) || preg_replace('/\D+/', '', (string) $id) !== $number) {
                continue;
            }
            if ($contact !== null) {
                return null;
            }
            $contact = $candidate;
        }
        $identity = [];
        foreach (['user_id' => 'bsuid', 'parent_user_id' => 'parent_bsuid'] as $source => $field) {
            foreach ([$payload['message'][$source] ?? null, $contact[$source] ?? null] as $value) {
                if ($value === null) {
                    continue;
                }
                if (!is_string($value) || trim($value) === ''
                    || (isset($identity[$field]) && $identity[$field] !== trim($value))) {
                    return null;
                }
                $identity[$field] = trim($value);
            }
        }
        return $identity;
    }

    /** Bound to WhatsAppWebhook's CLI callback. Never reconstruct a route from a stored message alone. */
    public function inbound(int $event, int $clinic, string $number, bool $patientMatched, array $payload): string
    {
        if (PHP_SAPI !== 'cli' || $event < 1 || $clinic < 1 || !preg_match('/^[0-9]+$/D', $number)) {
            return 'silent';
        }
        return $this->store->inbound(function () use ($event, $clinic, $number, $patientMatched, $payload) {
            $row = $this->store->journal($event);
            if (($row['event_type'] ?? null) !== 'message:text' || (int) $row['id'] !== $event
                || ($row['processed_at'] ?? null) !== null || json_decode($row['payload_json'], true) !== $payload) {
                return 'silent';
            }
            $message = $payload['message'] ?? null;
            $body = $message['text']['body'] ?? null;
            if (($message['type'] ?? null) !== 'text' || !is_string($body)) {
                return 'silent';
            }
            $id = $message['id'] ?? null;
            $from = $message['from'] ?? null;
            if (($id !== null && $id !== '' && $id !== $row['provider_event_id'])
                || ($from !== null && (!is_scalar($from) || preg_replace('/\D+/', '', (string) $from) !== $number))) {
                return 'silent';
            }
            $sender = $this->senderDigest($number);
            // Honor the webhook's canonical STOP address even for a contact-only
            // withdrawal or fallback journal ID. Neither can authorize a command.
            if (WhatsAppStaffText::isOptOut($body)) {
                $link = $this->store->link($clinic, $sender);
                if (($link['state'] ?? null) !== 'suppressed') {
                    $this->change($clinic, $sender, $link, 'suppressed', null);
                }
                return 'opt_out';
            }
            if ($patientMatched || $from !== $number
                || !is_string($id) || trim($id) === '' || trim($id) !== $id
                || ($identity = self::staffIdentity($payload, $number)) === null) {
                return 'silent';
            }
            $digest = hash('sha256', $id, true);
            // Match worker lock order: command before binding.
            if ($this->store->job($event) || $this->store->seen($digest)) {
                return 'silent';
            }
            $link = $this->store->link($clinic, $sender);
            if (!$link || !in_array($link['state'], ['pending', 'linked'], true)) {
                return 'silent';
            }
            $actor = (int) $link['user_id'];
            $access = $this->access($clinic, $sender, $actor, $identity);
            if (!$access) {
                if ($link['state'] === 'pending') {
                    $this->change($clinic, $sender, $link, 'revoked', $actor);
                }
                return 'silent';
            }
            $now = $this->now();
            if ($link['state'] === 'pending') {
                if ($link['challenge_expires_at'] <= self::stamp($now)
                    || !hash_equals($link['challenge_digest'], hash_hmac('sha256', 'proof:' . $body, $this->key, true))) {
                    return 'silent';
                }
                $this->change($clinic, $sender, $link, 'linked', $actor);
                return 'linked';
            }
            $day = $access['clinicNow']->format('Y-m-d');
            $revision = (int)$link['revision'];
            $prior = empty($link['current_event']) ? null : $this->store->deliveredTurn((int)$link['current_event']);
            $previous = $prior && $prior['turn_date'] === $day ? ($this->currentTurn($prior)['query'] ?? []) : [];
            if (!empty($link['current_event'])) {
                $this->store->saveLink($clinic, $sender, $revision, ['current_event'=>null]);
            }
            $parsed = WhatsAppStaffText::parse($body, $previous);
            if (!$parsed || str_starts_with(trim($body), 'LINK-') || !self::reply($parsed, $access)) {
                return 'silent';
            }
            $this->store->enqueue([
                'intent' => self::storedIntent($parsed), 'locale' => $parsed['locale'],
                'event_id' => $event, 'message_digest' => $digest, 'clinic_id' => $clinic, 'sender_digest' => $sender,
                'user_id' => $actor, 'link_revision' => $link['revision'], 'target_date' => self::target($parsed, $access),
                'created_at' => self::stamp($now), 'available_at' => self::stamp($now),
                'expires_at' => self::stamp($now, $this->jobLifetime),
            ]);
            if (in_array($parsed['intent'], ['tomorrow','report','payment','book'], true)) {
                $query = ClinicAssistantLanguage::parse($body, $previous);
                $this->store->update($event, [
                    'journal_digest'=>hash('sha256', $row['payload_json'], true), 'turn_date'=>$day,
                    'prior_event'=>ClinicAssistantLanguage::parse($body) === $query ? null : $link['current_event'],
                ]);
                $this->store->saveLink($clinic, $sender, $revision, ['current_event'=>$event]);
            }
            return 'queued';
        });
    }

    // The staged enum has one dated finance category. The original signed journal
    // retains the exact request. Keep the provider ID digest solely for replay.
    private static function storedIntent(array $parsed): string
    {
        return match ($parsed['intent']) {
            'clarifyPayment' => 'clarify',
            'received', 'report', 'payment' => 'cash',
            'book' => 'slots',
            'remaining', 'tomorrow' => 'schedule',
            default => $parsed['intent'],
        };
    }

    private static function target(array $parsed, array $access): ?string
    {
        return match ($parsed['intent']) {
            'schedule', 'remaining', 'cash', 'received', 'payment', 'report' => $access['clinicNow']->format('Y-m-d'),
            'slots', 'tomorrow', 'book' => $access['clinicNow']->modify('+1 day')->format('Y-m-d'),
            default => null,
        };
    }

    private static function reply(array $job, array $access): ?array
    {
        $reply = WhatsAppStaffText::render($job['intent'], $job['locale'], ['connected' => true] + $access);
        return in_array($reply['status'], ['handoff', 'help', 'clarify', 'unsupported'], true) ? $reply : null;
    }

    private function refresh(array $job, ?string $claimedText = null): ?array
    {
        $clinic = (int) $job['clinic_id'];
        $actor = (int) $job['user_id'];
        // Only a previously admitted command may use its original journal for
        // revalidation. Never copy the address or provider identities into a job.
        $turn = empty($job['journal_digest']) ? null : $this->currentTurn($job);
        if (!empty($job['journal_digest']) && !$turn) return null;
        $row = $this->store->journal((int) $job['event_id']);
        $payload = json_decode($row['payload_json'] ?? '', true);
        $message = $payload['message'] ?? null;
        $number = $message['from'] ?? null;
        $id = $message['id'] ?? null;
        $body = $message['text']['body'] ?? null;
        if (($row['event_type'] ?? null) !== 'message:text' || ($message['type'] ?? null) !== 'text'
            || !is_string($id) || $id !== $row['provider_event_id'] || hash('sha256', $id, true) !== $job['message_digest']
            || !is_string($number) || !preg_match('/^[0-9]+$/D', $number) || $this->senderDigest($number) !== $job['sender_digest']
            || ($identity = self::staffIdentity($payload, $number)) === null
            || !is_string($body) || !($parsed = WhatsAppStaffText::parse($body, $turn['previous'] ?? []))
            || self::storedIntent($parsed) !== $job['intent'] || $parsed['locale'] !== $job['locale']) {
            return null;
        }
        $link = $this->store->link($clinic, $job['sender_digest']);
        if (($link['state'] ?? null) !== 'linked' || (int) $link['user_id'] !== $actor
            || (int) $link['revision'] !== (int) $job['link_revision']) {
            return null;
        }
        $access = $this->access($clinic, $job['sender_digest'], $actor, $identity);
        if (!$access || self::target($parsed, $access) !== $job['target_date']) {
            return null;
        }
        if (in_array($parsed['intent'], ['payment','book','report'], true)
            && (!$turn || $turn['query'] !== ClinicAssistantLanguage::parse($body, $turn['previous']))) return null;
        $reply = self::reply($parsed, $access);
        if (!$reply || ($claimedText !== null && $reply['text'] !== $claimedText)) {
            return null;
        }
        // Keep amounts and appointment counts out of the notification and the webhook.
        if ($claimedText !== null && isset($reply['path'])) {
            if (isset($access['dailySummary']) && in_array($parsed['intent'], ['schedule', 'remaining', 'tomorrow', 'received', 'cash'], true)) {
                $reply['summary'] = ($access['dailySummary'])($parsed['intent'], $parsed['locale']);
            }
            $access['clinicNow'] = $this->now()->setTimezone($access['clinicNow']->getTimezone());
            if (self::target($parsed, $access) !== $job['target_date']) {
                return null;
            }
        }
        return $reply;
    }

    /**
     * CLI recording driver only. DispatchService owns attempts and receipts.
     * Keep the binding locked through the local recording. No address, provider
     * client or network operation belongs in this callback.
     */
    public function recordReply(int $clinic, int $notification, int $event, string $dispatcher, Closure $record): bool
    {
        if (PHP_SAPI !== 'cli' || $clinic < 1 || $notification < 1 || $event < 1 || $dispatcher === '') {
            return false;
        }
        return $this->store->atomic(function () use ($clinic, $notification, $event, $dispatcher, $record) {
            $job = $this->store->job($event);
            if (($job['status'] ?? null) !== 'completed' || (int) $job['clinic_id'] !== $clinic
                || (int) $job['notification_id'] !== $notification) {
                return false;
            }
            // Wait for the ledger locks before establishing a read snapshot for
            // current ownership, authority, clinic date and the allowed text.
            $text = $this->store->claimedText($job, $dispatcher);
            $reply = $text === null ? null : $this->refresh($job, $text);
            if (!$reply || $job['expires_at'] <= self::stamp($this->now())) {
                return false;
            }
            $handle = null;
            if (($reply['path'] ?? null) === '/assistant') {
                if (!empty($job['delivered'])) return false;
                $handle = bin2hex(random_bytes(24));
            }
            $accepted = $record([
                'clinic_id' => $clinic, 'user_id' => (int) $job['user_id'], 'sender_digest' => $job['sender_digest'],
                'text' => isset($reply['summary']) ? $reply['summary'] . "\n" . $text : $text,
                'open_event' => $handle === null && isset($reply['path']) ? $event : null,
            ] + ($handle === null ? [] : ['continuation'=>$handle])) === true;
            if (!$accepted) return false;
            if (!empty($job['journal_digest'])) {
                $this->store->update($event, ['delivered'=>1,
                    'continuation_digest'=>$handle === null ? null : hash('sha256', $handle, true)]);
            }
            return $accepted;
        });
    }

    /** Consume the opaque handle under the command lock, even when authority has expired. */
    public function resume(string $handle): ?array
    {
        if (PHP_SAPI !== 'cli' || !preg_match('/^[a-f0-9]{48}$/D', $handle)) return null;
        return $this->store->atomic(function () use ($handle) {
            $job = $this->store->continuation($handle);
            if (!$job) return null;
            $this->store->update((int)$job['event_id'], ['continuation_digest'=>null]);
            $clinic = (int)$job['clinic_id'];
            $sender = $job['sender_digest'];
            $link = $this->store->link($clinic, $sender);
            if ((int)($link['current_event'] ?? 0) !== (int)$job['event_id']) return null;
            $app = $this->selected();
            $query = null;
            if ($app && $job['status'] === 'completed' && (int)$job['user_id'] === $app['actor']
                && $clinic === $app['clinic'] && ($this->refresh($job)['path'] ?? null) === '/assistant') {
                $query = $this->turn($job)['query'] ?? null;
            }
            if (($query['intent'] ?? null) !== 'report') {
                $this->store->saveLink($clinic, $sender, (int)$link['revision'], ['current_event'=>null]);
            }
            return $query;
        });
    }

    /** Revalidate the selected app actor before resolving a completed shortcut. */
    public function open(int $event): ?string
    {
        return $this->store->atomic(function () use ($event) {
            $job = $this->store->job($event);
            $app = $this->selected();
            if (!$app || ($job['status'] ?? null) !== 'completed' || (int) $job['user_id'] !== $app['actor']
                || (int) $job['clinic_id'] !== $app['clinic']) {
                return null;
            }
            $path = $this->refresh($job)['path'] ?? null;
            return $path === '/assistant' ? null : $path;
        });
    }

    private function finish(int $event, string $status, ?int $notification = null): string
    {
        $this->store->update($event, ['status' => $status, 'finished_at' => self::stamp($this->now()),
            'claim_token' => null, 'claim_until' => null, 'notification_id' => $notification]);
        return $status;
    }

    /** One isolated worker tick. The webhook never has to retain or forward a job ID. */
    public function workNext(int $clinic): ?array
    {
        if (PHP_SAPI !== 'cli' || $clinic < 1) {
            throw new \InvalidArgumentException('An isolated worker and clinic are required');
        }
        $event = $this->store->nextDue($clinic, self::stamp($this->now()));
        if (!$event || !($token = $this->claim($event, $clinic))) {
            return null;
        }
        return ['event_id' => $event, 'status' => $this->process($event, $token, $this->store->queueReply(...))];
    }

    public function claim(int $event, ?int $clinic = null): ?string
    {
        return $this->store->atomic(function () use ($event, $clinic) {
            $job = $this->store->job($event);
            $now = $this->now();
            $stamp = self::stamp($now);
            if (!$job || ($clinic !== null && (int) $job['clinic_id'] !== $clinic)
                || !in_array($job['status'], ['queued', 'processing'], true)
                || ($job['claim_until'] ?? $job['available_at']) > $stamp) {
                return null;
            }
            if ($job['expires_at'] <= $stamp || (int) $job['attempts'] >= $this->maxAttempts) {
                $this->finish($event, 'failed');
                return null;
            }
            if (!$this->refresh($job)) {
                $this->finish($event, 'cancelled');
                return null;
            }
            $now = $this->now();
            if ($job['expires_at'] <= self::stamp($now)) {
                $this->finish($event, 'failed');
                return null;
            }
            $token = random_bytes(16);
            $this->store->update($event, ['status' => 'processing', 'claim_token' => $token,
                'claim_until' => min($job['expires_at'], self::stamp($now, $this->lease)),
                'attempts' => (int) $job['attempts'] + 1]);
            return $token;
        });
    }

    /**
     * Local transactional adapter only. Reconcile by message digest before reserving
     * quota/enqueuing a user notification on this same connection. Never dispatch.
     * Return null for retry, or confirmed queue evidence. Exceptions roll back.
     */
    public function process(int $event, string $token, Closure $handoff): string
    {
        return $this->store->atomic(function () use ($event, $token, $handoff) {
            $job = $this->store->job($event);
            if (($job['status'] ?? null) !== 'processing' || !hash_equals($job['claim_token'], $token)
                || $job['claim_until'] <= self::stamp($this->now())) {
                return 'stale';
            }
            $reply = $this->refresh($job);
            if (!$reply) {
                return $this->finish($event, 'cancelled');
            }
            if ($job['claim_until'] <= self::stamp($this->now())) {
                return 'stale';
            }
            $this->store->startHandoff();
            $receipt = $handoff($job, $reply);
            // Queue writes can wait on locks. Discard them if the reply or claim went stale.
            $currentReply = $this->refresh($job);
            if ($job['claim_until'] <= self::stamp($this->now())) {
                $this->store->undoHandoff();
                return 'stale';
            }
            if ($currentReply !== $reply) {
                $this->store->undoHandoff();
                return $this->finish($event, 'cancelled');
            }
            if ($receipt === null) {
                $this->store->undoHandoff();
                $retry = self::stamp($this->now(), $this->retryDelay);
                if ($retry >= $job['expires_at'] || (int) $job['attempts'] >= $this->maxAttempts) {
                    return $this->finish($event, 'failed');
                }
                $this->store->update($event, ['status' => 'queued', 'available_at' => $retry,
                    'claim_token' => null, 'claim_until' => null]);
                return 'queued';
            }
            if (($receipt['status'] ?? null) !== 'queued' || ($receipt['quotaConfirmed'] ?? null) !== true
                || ($receipt['message_digest'] ?? null) !== $job['message_digest']
                || ($receipt['clinic_id'] ?? null) !== (int) $job['clinic_id']
                || ($receipt['recipient_type'] ?? null) !== 'user' || ($receipt['recipient_id'] ?? null) !== (int) $job['user_id']
                || !is_int($receipt['notification_id'] ?? null) || $receipt['notification_id'] < 1
                || $receipt['notification_id'] > 4294967295) {
                $this->store->undoHandoff();
                return $this->finish($event, 'failed');
            }
            return $this->finish($event, 'completed', $receipt['notification_id']);
        });
    }
}
