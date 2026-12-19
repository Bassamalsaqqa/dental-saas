<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/** Staged InnoDB tables only. Supply a dedicated connection with no outer transaction. */
final class WhatsAppStaffStore
{
    private const LINKS = 'whatsapp_staff_links';
    private const JOBS = 'whatsapp_staff_commands';

    public function __construct(private readonly BaseConnection $db) {}

    public function atomic(\Closure $work): mixed
    {
        // CI nests by incrementing depth. A driver-level BEGIN instead commits a raw outer transaction.
        if ($this->db->transDepth !== 0 || !$this->db->transStatus()) {
            throw new RuntimeException('Staff transaction unavailable');
        }
        $session = $this->db->query('SELECT @@session.in_transaction AS active_tx, @@session.autocommit AS auto_commit');
        $state = $session ? $session->getRowArray() : null;
        if ((string) ($state['active_tx'] ?? '') !== '0' || (string) ($state['auto_commit'] ?? '') !== '1'
            || !$this->db->transBegin()) {
            throw new RuntimeException('Staff transaction unavailable');
        }
        try {
            $result = $work();
            if ($this->db->transDepth !== 1 || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Staff transaction failed');
            }
            return $result;
        } catch (\Throwable $error) {
            // We started at depth zero. Unwind any unbalanced nested CI scopes too.
            while ($this->db->transDepth > 0) {
                if (!$this->db->transRollback()) {
                    throw new RuntimeException('Staff rollback failed', 0, $error);
                }
            }
            throw $error;
        }
    }

    // Keep the locked claim while undoing any incomplete local queue and quota writes.
    public function startHandoff(): void
    {
        if ($this->db->transDepth !== 1 || !$this->db->query('SAVEPOINT staff_handoff')) {
            throw new RuntimeException('Cannot isolate staff handoff');
        }
    }

    public function undoHandoff(): void
    {
        if ($this->db->transDepth !== 1 || !$this->db->query('ROLLBACK TO SAVEPOINT staff_handoff')) {
            throw new RuntimeException('Cannot roll back staff handoff');
        }
    }

    private function lock(string $table, string $predicate, array $values): ?array
    {
        $result = $this->db->query("SELECT * FROM $table WHERE $predicate FOR UPDATE", $values);
        if (!$result) {
            throw new RuntimeException('Staff lookup failed');
        }
        return $result->getRowArray();
    }

    public function journal(int $event): ?array
    {
        return $this->lock('whatsapp_delivery_events', 'id = ?', [$event]);
    }

    public function link(int $clinic, string $sender): ?array
    {
        return $this->lock(self::LINKS, 'clinic_id = ? AND sender_digest = UNHEX(?)', [$clinic, bin2hex($sender)]);
    }

    public function job(int $event): ?array
    {
        return $this->lock(self::JOBS, 'event_id = ?', [$event]);
    }

    public function seen(string $message): bool
    {
        return $this->lock(self::JOBS, 'message_digest = UNHEX(?)', [bin2hex($message)]) !== null;
    }

    public function saveLink(int $clinic, string $sender, int $previous, array $fields): void
    {
        if (!$previous) {
            $this->write(self::LINKS, ['clinic_id' => $clinic, 'sender_digest' => $sender] + $fields);
            return;
        }
        $this->write(self::LINKS, $fields, 'clinic_id = ? AND sender_digest = UNHEX(?) AND revision = ?',
            [$clinic, bin2hex($sender), $previous]);
    }

    public function enqueue(array $job): void
    {
        $this->write(self::JOBS, $job);
    }

    public function update(int $event, array $fields): void
    {
        $this->write(self::JOBS, $fields, 'event_id = ?', [$event]);
    }

    /** Hex binds keep random binary bytes out of CI's text escaping path. */
    private function write(string $table, array $fields, string $where = '', array $keys = []): void
    {
        $assignments = $values = [];
        foreach ($fields as $name => $value) {
            if (!preg_match('/^[a-z_]+$/D', $name)) {
                throw new \InvalidArgumentException('Invalid staff column');
            }
            $binary = $value !== null && (str_ends_with($name, '_digest') || $name === 'claim_token');
            $assignments[] = $name . ($binary ? ' = UNHEX(?)' : ' = ?');
            $values[] = $binary ? bin2hex($value) : $value;
        }
        $sql = ($where ? 'UPDATE ' : 'INSERT INTO ') . $table . ' SET ' . implode(', ', $assignments);
        if (!$this->db->query($sql . ($where ? " WHERE $where" : ''), array_merge($values, $keys))
            || $this->db->affectedRows() !== 1) {
            throw new RuntimeException('Staff write failed');
        }
    }
}
