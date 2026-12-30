<?php

namespace App\Models;

use App\Libraries\RecordRevision;

class ClinicUserModel extends TenantAwareModel
{
    protected $table = 'clinic_users';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = ['clinic_id', 'user_id', 'role_id', 'status', 'created_at', 'updated_at'];
    protected $useTimestamps = true;

    public const ALERT_DEFAULTS = [
        'email_notifications' => 1,
        'sms_notifications' => 0,
        'appointment_created' => 1,
        'low_stock_alerts' => 1,
    ];

    public function activeAlerts(int $user, int $clinic, bool $requireStored = false): ?array
    {
        if ($user <= 0 || $clinic <= 0) {
            return null;
        }
        return self::alertSnapshot($user, $clinic, $this->getMembership($user, $clinic), $requireStored);
    }

    private static function alertSnapshot(int $user, int $clinic, ?array $row, bool $requireStored): ?array
    {
        if (!$row || !array_key_exists('preferences', $row)) {
            return null;
        }
        $stored = $row['preferences'] === null ? new \stdClass() : json_decode($row['preferences']);
        if (!is_object($stored)) {
            return null;
        }
        $values = self::ALERT_DEFAULTS;
        foreach ($values as $key => $default) {
            if (!property_exists($stored, $key)) {
                if ($requireStored) {
                    return null;
                }
                continue;
            }
            if (!in_array($stored->$key, [0, 1, '0', '1', false, true], true)) {
                return null;
            }
            $values[$key] = (int) $stored->$key;
        }
        $id = (int) $row['id'];
        $revision = RecordRevision::of('membership-alerts', compact('user', 'clinic', 'id'), $values);
        return compact('id', 'values', 'revision');
    }

    public function saveActiveAlerts(int $user, int $clinic, int $membership, array $values, string $revision): bool
    {
        if ($user <= 0 || $clinic <= 0 || $membership <= 0 || count($values) !== count(self::ALERT_DEFAULTS)) {
            return false;
        }
        // Patch only these paths atomically. Only fixed keys and integer bits enter the expression.
        $paths = [];
        foreach (self::ALERT_DEFAULTS as $key => $default) {
            if (!in_array($values[$key] ?? null, [0, 1], true)) {
                return false;
            }
            $paths[] = "'$." . $key . "', " . $values[$key];
        }
        $expression = 'JSON_SET(COALESCE(preferences, JSON_OBJECT()), ' . implode(', ', $paths) . ')';
        $db = $this->db;
        if ($db->transDepth !== 0 || !$db->transBegin()) {
            return false;
        }
        try {
            if (!$db->query("SELECT id FROM clinics WHERE id = ? AND status = 'active' FOR UPDATE", [$clinic])->getRowArray()) {
                throw new \RuntimeException('Clinic unavailable.');
            }
            $row = $db->query("SELECT id, preferences FROM clinic_users
                WHERE id = ? AND user_id = ? AND clinic_id = ? AND status = 'active' FOR UPDATE",
                [$membership, $user, $clinic])->getRowArray();
            $current = self::alertSnapshot($user, $clinic, $row, false);
            if (!$current || $current['id'] !== $membership) {
                throw new \RuntimeException('Membership unavailable.');
            }
            RecordRevision::check($revision, $current['revision']);
            $ok = $this->builder()
                ->where('id', $membership)->where('user_id', $user)->where('clinic_id', $clinic)
                ->where('status', 'active')
                ->where("EXISTS (SELECT 1 FROM clinics WHERE clinics.id = clinic_users.clinic_id AND clinics.status = 'active')", null, false)
                ->where("(preferences IS NULL OR JSON_TYPE(preferences) = 'OBJECT')", null, false)
                ->set('preferences', $expression, false)->update();
            $saved = $ok ? $this->activeAlerts($user, $clinic, true) : null;
            if (!$saved || $saved['id'] !== $membership || $saved['values'] !== $values
                || $db->transDepth !== 1 || !$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Alert preference save unconfirmed.');
            }
            return true;
        } catch (\Throwable $e) {
            if ($db->transDepth > 0) $db->transRollback();
            throw $e;
        }
    }

    /**
     * Get active memberships for a user
     */
    public function getMemberships($userId)
    {
        return $this->withoutTenantScope()
                    ->select('clinic_users.*, clinics.name as clinic_name, clinics.slug as clinic_slug')
                    ->join('clinics', 'clinics.id = clinic_users.clinic_id')
                    ->where('user_id', $userId)
                    ->where('clinic_users.status', 'active')
                    ->where('clinics.status', 'active')
                    ->findAll();
    }

    /**
     * Get specific active membership
     */
    public function getMembership($userId, $clinicId)
    {
        return $this->withoutTenantScope()
                    ->select('clinic_users.*, clinics.name as clinic_name')
                    ->join('clinics', 'clinics.id = clinic_users.clinic_id')
                    ->where('user_id', $userId)
                    ->where('clinic_id', $clinicId)
                    ->where('clinic_users.status', 'active')
                    ->where('clinics.status', 'active')
                    ->first();
    }

    /**
     * Check if a user belongs to a clinic
     */
    public function isUserInClinic($clinicId, $userId)
    {
        return $this->withoutTenantScope()
                    ->where('clinic_id', $clinicId)
                    ->where('user_id', $userId)
                    ->countAllResults() > 0;
    }

    /** Resolve the current account and membership together at enqueue and dispatch. */
    public function notificationRecipient(int $clinicId, int $userId): ?array
    {
        return $this->db->table('clinic_users')
            ->select('users.id, users.email')
            ->join('clinics', 'clinics.id = clinic_users.clinic_id')
            ->join('users', 'users.id = clinic_users.user_id')
            ->where([
                'clinic_users.clinic_id' => $clinicId,
                'clinic_users.user_id' => $userId,
                'clinic_users.status' => 'active',
                'clinics.status' => 'active',
                'users.active' => 1,
            ])->get(1)->getRowArray();
    }

    /**
     * Count active users for a clinic.
     */
    public function countActiveByClinic(int $clinicId, bool $forUpdate = false): int
    {
        $query = $this->withoutTenantScope()->where('clinic_id', $clinicId)->where('status', 'active');
        if ($forUpdate) {
            // Read current seats even if an earlier ordinary read established a snapshot.
            $sql = $query->builder()->selectCount('id', 'seats')->getCompiledSelect();
            return (int) $this->db->query($sql . ' FOR UPDATE')->getRowArray()['seats'];
        }
        return (int) $query->countAllResults();
    }

    public function findActiveMembershipByClinicAndUser(int $clinicId, int $userId): ?array
    {
        return $this->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->first();
    }

    public function findClinicAdminEmailForClinic(int $clinicId): ?array
    {
        return $this->withoutTenantScope()
            ->select('users.email')
            ->join('users', 'users.id = clinic_users.user_id', 'left')
            ->join('roles', 'roles.id = clinic_users.role_id', 'left')
            ->where('clinic_users.clinic_id', $clinicId)
            ->where('clinic_users.status', 'active')
            ->where('roles.slug', 'clinic_admin')
            ->orderBy('clinic_users.id', 'ASC')
            ->first();
    }

    public function getActiveUserDirectoryByClinic(int $clinicId, ?array $clinicDoctors = null): array
    {
        // Payee options include active staff and qualified doctors without login access.
        // A page can supply its already resolved clinic roster. A known empty roster is distinct from no lookup.
        if ($clinicDoctors === null) {
            $directory = new \App\Services\ProviderDirectoryService($this->db);
            $clinicDoctors = $directory->isSchemaReady() ? $directory->listForClinic($clinicId) : [];
        }
        $doctors = array_column($clinicDoctors, 'user_id');
        $query = $this->db->table('clinic_users')
            ->distinct()
            ->select('users.id, users.first_name, users.last_name, users.email')
            ->join('users', 'users.id = clinic_users.user_id', 'inner')
            ->where('clinic_users.clinic_id', $clinicId)
            ->where('clinic_users.status', 'active')
            ->groupStart()
                ->where('users.active', 1)
                ->orWhere('users.active IS NULL', null, false);
        if ($doctors) $query->orWhereIn('users.id', $doctors);
        if ((new \App\Services\ProviderEarnings($this->db))->enabled()) $query->select('clinic_users.earning_basis');
        return $query->groupEnd()
            ->orderBy('users.first_name', 'ASC')
            ->orderBy('users.last_name', 'ASC')
            ->get()
            ->getResultArray();
    }
    public function getMembershipStatsByClinic(int $clinicId): array
    {
        if ($clinicId <= 0) {
            throw new \InvalidArgumentException('A clinic is required for membership statistics.');
        }
        $total = $this->db->table('clinic_users')->where('clinic_id', $clinicId)->countAllResults();
        $active = $this->db->table('clinic_users')->where('clinic_id', $clinicId)->where('status', 'active')->countAllResults();
        $byRole = $this->db->table('clinic_users cu')->select('r.name, count(cu.id) as count')
            ->join('roles r', 'r.id = cu.role_id')->where('cu.clinic_id', $clinicId)
            ->groupBy('r.id, r.name')->get()->getResultArray();
        return ['total' => $total, 'active' => $active, 'inactive' => $total - $active, 'by_group' => $byRole];
    }
}
