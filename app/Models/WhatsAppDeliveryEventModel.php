<?php

namespace App\Models;

use CodeIgniter\Model;

class WhatsAppDeliveryEventModel extends Model
{
    protected $table = 'whatsapp_delivery_events';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'provider_event_id',
        'event_type',
        'payload_json',
        'processed_at',
    ];

    protected $useTimestamps = false;

    /** False is reserved for a duplicate provider ID and event type. */
    public function insertOnce(array $row): bool
    {
        try {
            if ($this->insert($row, false) === true) {
                return true;
            }
        } catch (\Throwable $error) {
            if ($error->getCode() === 1062 || stripos($error->getMessage(), 'Duplicate entry ') === 0) {
                return false;
            }
            throw $error;
        }

        // MySQLi with DBDebug disabled reports duplicate keys without throwing.
        if ((int) ($this->db->error()['code'] ?? 0) === 1062) {
            return false;
        }
        throw new \RuntimeException('WHATSAPP_WEBHOOK_JOURNAL_FAILED');
    }

    public function getRecentEvents(int $limit = 50): array
    {
        $limit = max(1, min($limit, 200));

        return $this->orderBy('id', 'DESC')
            ->limit($limit)
            ->findAll();
    }

    public function countSinceProcessed(string $since): int
    {
        return (int) $this->where('processed_at >=', $since)->countAllResults();
    }
}
