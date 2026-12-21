<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Serialize a global section even when there are no setting rows to lock yet. */
final class PlatformSettingsLock
{
    private function __construct(private readonly BaseConnection $db, private readonly string $name)
    {
    }

    public static function acquire(BaseConnection $db, string $section): ?self
    {
        $name = 'denta.settings.' . $section . '.' . substr(hash('sha256', $db->getDatabase()), 0, 32);
        $row = $db->query('SELECT GET_LOCK(?, 5) AS acquired', [$name])->getRowArray();
        return (int) ($row['acquired'] ?? 0) === 1 ? new self($db, $name) : null;
    }

    public function release(): void
    {
        try {
            $row = $this->db->query('SELECT RELEASE_LOCK(?) AS released', [$this->name])->getRowArray();
            if ((int) ($row['released'] ?? 0) === 1) return;
        } catch (\Throwable) {
            // Closing the owning session releases a lock when explicit release fails.
        }
        $this->db->close();
    }
}
