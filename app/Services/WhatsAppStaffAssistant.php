<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RoleModel;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Isolated candidate. All callbacks are trusted server adapters, never request fields.
 * session() loads verified app selection. route(journal) authenticates signed provenance,
 * resolves a unique clinic and canonical sender, and checks patient overlap.
 * directory(clinic, binary sender digest) returns ALL current owner matches with fresh
 * access and clinicNow. Revoke under the binding lock on every directory reassignment.
 * Times are UTC. Policy durations (seconds) come from the caller, not chat.
 */
final class WhatsAppStaffAssistant
{
    public function __construct(
        private readonly WhatsAppStaffStore $store,
        private readonly PermissionService $permissions,
        private readonly RoleModel $roles,
        private readonly PlanGuard $plan,
        private readonly string $key,
        private readonly Closure $session,
        private readonly Closure $route,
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

    private function access(int $clinic, string $sender, int $actor): ?array
    {
        $rows = ($this->directory)($clinic, $sender);
        if ($clinic < 1 || $actor < 1 || !is_array($rows) || count($rows) !== 1) {
            return null;
        }
        $row = $rows[0] ?? null;
        if (!is_array($row) || ($row['actor'] ?? null) !== $actor || ($row['clinic'] ?? null) !== $clinic
            || ($row['sender_digest'] ?? null) !== $sender || ($row['patientMatches'] ?? null) !== 0
            || !(($row['clinicNow'] ?? null) instanceof DateTimeImmutable) || !WhatsAppStaffText::eligible($row)) {
            return null;
        }
        // Never consult ambient global mode or the worker's web session.
        $role = $this->permissions->getTenantRoleId($actor, $clinic);
        if (!$role || !$this->plan->allowsWhatsAppSetup($clinic)) {
            return null;
        }
        $canView = false;
        foreach ($this->permissions->getActionCandidates('view') as $action) {
            if ($this->roles->hasPermission($role, 'appointments', $action)) {
                $canView = true;
                break;
            }
        }
        return [
            'appointments.view' => $canView,
            'appointments.create' => $this->roles->hasPermission($role, 'appointments', 'create'),
            'finance.reports' => $this->roles->hasPermission($role, 'finance', 'reports'),
            'reportsEntitled' => $this->plan->canAccessFinanceReports($clinic),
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
            'revision' => $revision + 1, 'user_id' => $actor, 'state' => $state,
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

    /** Called only for a newly accepted signed journal event. Patient opt-out stays independent. */
    public function inbound(int $event): string
    {
        return $this->store->atomic(function () use ($event) {
            $row = $this->store->journal($event);
            if ($event < 1 || ($row['event_type'] ?? null) !== 'message:text' || (int) $row['id'] !== $event) {
                return 'silent';
            }
            $route = ($this->route)($row);
            $clinic = $route['clinic'] ?? null;
            $number = $route['sender'] ?? null;
            $message = json_decode($row['payload_json'], true)['message'] ?? null;
            $body = $message['text']['body'] ?? null;
            if (($route['signed'] ?? null) !== true || !is_int($clinic) || $clinic < 1
                || !is_string($number) || !preg_match('/^[0-9]+$/D', $number)
                || ($message['type'] ?? null) !== 'text' || !is_string($body)) {
                return 'silent';
            }
            $id = $message['id'] ?? null;
            if (($message['from'] ?? null) !== $number
                || !is_string($id) || trim($id) === '' || trim($id) !== $id || $id !== $row['provider_event_id']) {
                return 'silent';
            }
            $sender = $this->senderDigest($number);
            if (WhatsAppStaffText::isOptOut($body)) {
                $link = $this->store->link($clinic, $sender);
                if (($link['state'] ?? null) !== 'suppressed') {
                    $this->change($clinic, $sender, $link, 'suppressed', null);
                }
                return 'opt_out';
            }
            if (($route['staffOnly'] ?? null) !== true) {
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
            $access = $this->access($clinic, $sender, $actor);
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
            $parsed = WhatsAppStaffText::parse($body);
            if (!$parsed || str_starts_with(trim($body), 'LINK-') || !self::reply($parsed, $access)) {
                return 'silent';
            }
            $this->store->enqueue($parsed + [
                'event_id' => $event, 'message_digest' => $digest, 'clinic_id' => $clinic, 'sender_digest' => $sender,
                'user_id' => $actor, 'link_revision' => $link['revision'], 'target_date' => self::target($parsed, $access),
                'created_at' => self::stamp($now), 'available_at' => self::stamp($now),
                'expires_at' => self::stamp($now, $this->jobLifetime),
            ]);
            return 'queued';
        });
    }

    private static function target(array $job, array $access): ?string
    {
        return match ($job['intent']) {
            'schedule', 'cash' => $access['clinicNow']->format('Y-m-d'),
            'slots' => $access['clinicNow']->modify('+1 day')->format('Y-m-d'),
            default => null,
        };
    }

    private static function reply(array $job, array $access): ?array
    {
        $reply = WhatsAppStaffText::render($job['intent'], $job['locale'], ['connected' => true] + $access);
        return in_array($reply['status'], ['handoff', 'help', 'clarify', 'unsupported'], true) ? $reply : null;
    }

    private function refresh(array $job): ?array
    {
        $clinic = (int) $job['clinic_id'];
        $actor = (int) $job['user_id'];
        $link = $this->store->link($clinic, $job['sender_digest']);
        if (($link['state'] ?? null) !== 'linked' || (int) $link['user_id'] !== $actor
            || (int) $link['revision'] !== (int) $job['link_revision']) {
            return null;
        }
        $access = $this->access($clinic, $job['sender_digest'], $actor);
        return $access && self::target($job, $access) === $job['target_date'] ? self::reply($job, $access) : null;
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
            return $this->refresh($job)['path'] ?? null;
        });
    }

    private function finish(int $event, string $status, ?int $notification = null): string
    {
        $this->store->update($event, ['status' => $status, 'finished_at' => self::stamp($this->now()),
            'claim_token' => null, 'claim_until' => null, 'notification_id' => $notification]);
        return $status;
    }

    public function claim(int $event): ?string
    {
        return $this->store->atomic(function () use ($event) {
            $job = $this->store->job($event);
            $now = $this->now();
            $stamp = self::stamp($now);
            if (!$job || !in_array($job['status'], ['queued', 'processing'], true)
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
