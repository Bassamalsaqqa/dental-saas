<?php

declare(strict_types=1);
namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/** Ordered global authority locks after the caller acquires the clinic mutex. */
final class SchedulingAuthorityLocks
{
    public static function acquire(BaseConnection $db, int $clinicId, ?array $userIds = null, array $extraUsers = [], bool $platform = false, bool $definitions = false): void
    {
        if ($clinicId <= 0 || $db->transDepth !== 1) {
            throw new RuntimeException('Owned clinic-first scheduling transaction required.');
        }
        $bindings = [$clinicId];
        $sql = 'SELECT id, user_id, role_id FROM clinic_users WHERE clinic_id = ?';
        if ($userIds !== null) {
            $userIds = self::ids($userIds);
            if ($userIds === []) return;
            $sql .= ' AND user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')';
            $bindings = array_merge($bindings, $userIds);
        }
        // Current clinic-owned reads do not establish an RR snapshot before global locks.
        // Assignment readers share locks with global role checks, which start at
        // the role. Revocation still needs an exclusive lock and must wait.
        $members = $db->query($sql . ' ORDER BY user_id LOCK IN SHARE MODE', $bindings)->getResultArray();
        $users = self::ids(array_merge($userIds ?? array_column($members, 'user_id'), $extraUsers));
        foreach ($users as $id) {
            $db->query('SELECT id FROM users WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        }
        $roles = array_column($members, 'role_id');
        if ($members && $db->tableExists('clinic_membership_roles')) {
            $extra = $db->query('SELECT role_id FROM clinic_membership_roles WHERE membership_id IN ?
                ORDER BY membership_id, role_id LOCK IN SHARE MODE', [array_column($members, 'id')])->getResultArray();
            $roles = array_merge($roles, array_column($extra, 'role_id'));
        }
        if ($platform) {
            foreach ($users as $id) {
                $assignments = $db->query('SELECT id, role_id FROM user_roles WHERE user_id = ? ORDER BY id LOCK IN SHARE MODE', [$id])->getResultArray();
                $roles = array_merge($roles, array_column($assignments, 'role_id'));
            }
        }
        $roles = self::ids($roles);
        // Point reads guarantee acquisition order without relying on join/IN optimization.
        foreach ($roles as $id) {
            $db->query('SELECT id FROM roles WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        }
        $permissions = [];
        foreach ($roles as $id) {
            $rows = $db->query('SELECT id, permission_id FROM role_permissions WHERE role_id = ? ORDER BY id FOR UPDATE', [$id])->getResultArray();
            if ($definitions) {
                $permissions = array_merge($permissions, array_column($rows, 'permission_id'));
            }
        }
        foreach (self::ids($permissions) as $id) {
            $db->query('SELECT id FROM permissions WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        }
    }

    private static function ids(array $values): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $values), static fn(int $id): bool => $id > 0)));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
