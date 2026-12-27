<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\RecordRevision;
use App\Models\RoleModel;
use CodeIgniter\Database\BaseConnection;

/** One page may have many candidates for one clinic or one candidate for many clinics. */
final class ClinicAdministratorReview
{
    public static function setting(?array $row): string
    {
        return RecordRevision::of('administrator_setting', [
            (int) ($row['id'] ?? 0), (string) ($row['setting_value'] ?? ''), (string) ($row['updated_at'] ?? ''),
        ]);
    }

    private static function identity(?array $user): array
    {
        return [(int) ($user['id'] ?? 0), (int) ($user['active'] ?? 0), $user['email'] ?? '',
            $user['username'] ?? '', $user['first_name'] ?? '', $user['last_name'] ?? ''];
    }

    /** Read the source roles and the destination choices together, before opening a roster snapshot. */
    public static function roles(BaseConnection $db, array $members, array $destinations, bool $lock): array
    {
        $ids = array_values(array_unique(array_map('intval', array_column($members, 'role_id'))));
        $suffix = $lock ? ' FOR UPDATE' : '';
        $rows = $lock
            ? $db->query('SELECT * FROM roles WHERE id IN ? ORDER BY id FOR UPDATE',
                [array_values(array_unique([...$ids, ...$destinations]))])->getResultArray()
            : $db->query('SELECT * FROM roles WHERE id IN ? OR (clinic_id IS NULL AND slug IN ?) ORDER BY id',
                [$ids ?: [0], $destinations])->getResultArray();
        if (!$rows) return [[], []];
        $permissions = $db->query("SELECT role_id, permission_id, granted FROM role_permissions
            WHERE role_id IN ? ORDER BY role_id, permission_id$suffix", [array_column($rows, 'id')])->getResultArray();
        $decisions = $roles = $global = [];
        foreach ($permissions as $permission) {
            $decisions[$permission['role_id']][$permission['permission_id']] = (int) $permission['granted'];
        }
        foreach ($rows as $role) {
            $id = (int) $role['id'];
            $roles[$id] = RoleModel::revision($role, $decisions[$id] ?? []);
            if ($role['clinic_id'] === null) $global[$role['slug']][$id] = $roles[$id];
        }
        return [$roles, $global];
    }

    /** The clinic lock serializes membership and designation audits, including same-second reversals. */
    public static function revisions(BaseConnection $db, array $admins, array $candidates, array $accounts, array $roleState,
        array $adminSlugs, array $staffSlugs): array
    {
        if (!$candidates) return [];
        [$roles, $global] = $roleState;
        $members = array_column($admins, 'membership');
        foreach ($candidates as $clinicMembers) {
            foreach ($clinicMembers as $member) $members[] = $member;
        }
        $events = MembershipReview::latest(array_column($members, 'id'), $db);
        $links = MembershipReview::links(array_column($members, 'id'), $db, $db->transDepth > 0);
        // The clinic lock serializes both streams. Either a transfer away and back or a
        // suspension followed by reactivation advances the latest committed event.
        $changes = $db->query("SELECT JSON_EXTRACT(metadata_json, '$.clinic_id') AS clinic, MAX(id) AS event_id
            FROM control_plane_audits
            WHERE event_type IN ('clinic_admin_assigned', 'clinic_admin_replaced', 'clinic_admin_restored',
                                 'clinic_suspend', 'clinic_reactivate', 'clinic_terminate')
              AND JSON_VALID(metadata_json) AND JSON_EXTRACT(metadata_json, '$.clinic_id') IN ?
            GROUP BY clinic", [array_keys($candidates)])->getResultArray();
        $clinicEvents = array_column($changes, 'event_id', 'clinic');
        $membership = static function (int $clinic, int $user, ?array $row) use ($roles, $events, $links): array {
            if (!$row) return [MembershipReview::absent($clinic, $user)];
            return [MembershipReview::of($row, $events[$row['id']] ?? 0, $links[$row['id']] ?? []), $roles[$row['role_id']] ?? null];
        };
        $reviews = [];
        foreach ($candidates as $clinic => $choices) {
            $admin = $admins[$clinic];
            $previous = (int) ($admin['admin_user']['id'] ?? 0);
            $incumbent = $membership($clinic, $previous, $admin['membership']);
            foreach ($choices as $user => $member) {
                $slugs = $previous && $previous !== $user && $admin['membership']
                    ? [...$adminSlugs, ...$staffSlugs] : $adminSlugs;
                $reviews[$clinic][$user] = RecordRevision::of('clinic_administrator', [
                    $clinic, $user, $previous, $admin['designation_source'], $admin['setting_revision'],
                    $admin['clinic_status'], (int) ($clinicEvents[$clinic] ?? 0), !empty($admin['roster_only']),
                    self::identity($accounts[$user] ?? null), self::identity($admin['admin_user']),
                ], $membership($clinic, $user, $member), $incumbent, array_intersect_key($global, array_flip($slugs)));
            }
        }
        return $reviews;
    }
}
