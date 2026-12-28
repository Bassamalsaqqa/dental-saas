<?php

declare(strict_types=1);

namespace CodeIgniter\Database;

/** CLI-only transaction double. No driver, environment, or database connection. */
final class BaseConnection
{
    public int $transDepth = 0;
    public array $events = [];
    public array $journal = [];
    public array $links = [];
    public array $jobs = [];
    public array $notifications = [];
    public array $attempts = [];
    private array $handoff = [];
    private ?array $snapshot = null;

    public function transBegin(): bool
    {
        \check($this->snapshot === null, 'no nested transaction');
        $this->transDepth++;
        $this->snapshot = [$this->events, $this->journal, $this->links, $this->jobs];
        return true;
    }

    public bool $valid = true;
    public function transStatus(): bool { return $this->valid; }
    public function resetTransStatus(): void { $this->valid = true; }
    public function error(): array { return ['code' => 1062]; }
    public function transCommit(): bool { $this->transDepth = 0; $this->snapshot = null; return true; }
    public function transRollback(): bool
    {
        [$this->events, $this->journal, $this->links, $this->jobs] = $this->snapshot;
        $this->transDepth = 0;
        $this->snapshot = null;
        return true;
    }
    public function affectedRows(): int { return 1; }

    public function query(string $sql, array $args = []): object|bool
    {
        if ($sql === 'SAVEPOINT staff_handoff') {
            $this->handoff = [$this->links, $this->jobs];
            return true;
        }
        if ($sql === 'ROLLBACK TO SAVEPOINT staff_handoff') {
            [$this->links, $this->jobs] = $this->handoff;
            return true;
        }
        if ($sql === 'SELECT @@session.in_transaction AS active_tx, @@session.autocommit AS auto_commit') {
            return new class {
                public function getRowArray(): array { return ['active_tx' => 0, 'auto_commit' => 1]; }
            };
        }
        \check($this->transDepth === 1 && substr_count($sql, '?') === count($args), 'transaction and bind count');
        if (str_starts_with($sql, 'SELECT')) {
            if (str_contains($sql, "WHERE event_id = ? AND status = 'completed' AND delivered = 1")) {
                $job = $this->jobs[$args[0]] ?? null;
                $row = !empty($job['delivered']) && $job['status'] === 'completed' ? $job : null;
                return new class($row) {
                    public function __construct(private ?array $row) {}
                    public function getRowArray(): ?array { return $this->row; }
                };
            }
            \check(str_ends_with($sql, ' FOR UPDATE'), 'locked read');
            if (str_contains($sql, 'notification_attempts')) {
                return new class($this->attempts[$args[1]] ?? []) {
                    public function __construct(private array $rows) {}
                    public function getNumRows(): int { return count($this->rows); }
                    public function getRowArray(): ?array { return $this->rows[0] ?? null; }
                };
            }
            $row = match (true) {
                str_contains($sql, 'notifications') => $this->notifications[$args[0]] ?? null,
                str_contains($sql, 'whatsapp_delivery_events') => $this->journal[$args[0]] ?? null,
                str_contains($sql, 'whatsapp_staff_links') => $this->links[$args[0]][$args[1]] ?? null,
                str_contains($sql, 'continuation_digest') => array_values(array_filter($this->jobs,
                    fn ($job) => bin2hex($job['continuation_digest'] ?? '') === $args[0]))[0] ?? null,
                str_contains($sql, 'message_digest') => array_values(array_filter($this->jobs,
                    fn ($job) => bin2hex($job['message_digest']) === $args[0]))[0] ?? null,
                str_contains($sql, 'event_id') => $this->jobs[$args[0]] ?? null,
            };
            return new class($row) {
                public function __construct(private ?array $row) {}
                public function getRowArray(): ?array { return $this->row; }
            };
        }
        $fields = [];
        foreach (explode(', ', explode(' WHERE ', explode(' SET ', $sql)[1])[0]) as $assignment) {
            [$field, $bind] = explode(' = ', $assignment);
            $value = array_shift($args);
            $fields[$field] = $bind === 'UNHEX(?)' ? hex2bin($value) : $value;
        }
        if (str_contains($sql, 'whatsapp_staff_links')) {
            if (!$args) {
                $this->links[$fields['clinic_id']][bin2hex($fields['sender_digest'])] = $fields;
            } else {
                [$clinic, $sender, $revision] = $args;
                $old = $this->links[$clinic][$sender];
                \check($old['revision'] === $revision, 'locked revision');
                $this->links[$clinic][$sender] = $fields + $old;
            }
        } elseif (!$args) {
            $this->jobs[$fields['event_id']] = $fields + ['attempts' => 0, 'status' => 'queued'];
        } else {
            $this->jobs[$args[0]] = $fields + $this->jobs[$args[0]];
        }
        return true;
    }
}

require __DIR__ . '/WhatsAppStaffAccess.php';
