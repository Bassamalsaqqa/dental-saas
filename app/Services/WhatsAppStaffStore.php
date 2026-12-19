<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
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

    /** Local queue adapter for process(). The locked command and ledger commit together. */
    public function queueReply(array $job, array $reply): array
    {
        // NotificationService and its models use the shared application connection.
        if ($this->db->transDepth !== 1 || $this->db !== \Config\Database::connect()) {
            throw new RuntimeException('Staff queue must share the command transaction');
        }
        $clinic = (int) $job['clinic_id'];
        $actor = (int) $job['user_id'];
        if (PHP_SAPI !== 'cli' || $clinic <= 0 || $actor <= 0
            || ApiRuntimeContext::getClinicId() !== null || ApiRuntimeContext::getUserId() !== null) {
            throw new RuntimeException('Staff queue requires an isolated worker');
        }
        $metric = 'notifications_whatsapp';
        $period = date('Y-m-01');
        $usage = fn() => (int) ($this->lock('plan_usage',
            'clinic_id = ? AND metric_key = ? AND period_start = ?', [$clinic, $metric, $period])['metric_value'] ?? 0);
        $before = $usage();
        $limit = (new PlanGuard($this->db))->getLimitValue($clinic, $metric);
        // Authorization can establish an older snapshot than this locking read.
        if ((int) $limit !== -1 && $before >= (int) $limit) {
            return ['status' => 'unconfirmed'];
        }
        $payload = ['text' => $reply['text'], 'staff_command_event' => (int) $job['event_id']];
        $session = session();
        $previous = $session->get('active_clinic_id');
        try {
            $session->set('active_clinic_id', $clinic);
            $result = (new NotificationService())->enqueue($clinic, 'whatsapp',
                [['type' => 'user', 'id' => $actor]], $payload, $actor);
        } finally {
            if ($previous === null) {
                $session->remove('active_clinic_id');
            } else {
                $session->set('active_clinic_id', $previous);
            }
        }
        $id = (int) ($result['notification_ids'][0] ?? 0);
        $row = $id ? $this->lock('notifications',
            'id = ? AND clinic_id = ? AND channel_type = ? AND recipient_type = ? AND recipient_id = ?',
            [$id, $clinic, 'whatsapp', 'user', $actor]) : null;
        if ($result['pending'] !== 1 || ($row['status'] ?? null) !== 'pending'
            || json_decode($row['payload_json'], true) !== $payload || date('Y-m-01') !== $period
            || $usage() !== $before + ((int) $limit === -1 ? 0 : 1)) {
            return ['status' => 'unconfirmed'];
        }
        return ['status' => 'queued', 'quotaConfirmed' => true, 'message_digest' => $job['message_digest'],
            'clinic_id' => $clinic, 'recipient_type' => 'user', 'recipient_id' => $actor, 'notification_id' => $id];
    }

    private function lock(string $table, string $predicate, array $values): ?array
    {
        $result = $this->db->query("SELECT * FROM $table WHERE $predicate FOR UPDATE", $values);
        if (!$result) {
            throw new RuntimeException('Staff lookup failed', (int) $this->db->error()['code']);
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
