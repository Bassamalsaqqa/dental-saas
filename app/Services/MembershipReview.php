<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\RecordRevision;
use App\Models\RoleModel;
use CodeIgniter\Database\BaseConnection;

/** Compare a reviewed membership with the locked record, including same-second reversals. */
final class MembershipReview
{
    private const EVENTS = [
        'clinic_member_status_update', 'clinic_member_role_update', 'membership_add', 'membership_reactivate',
        'clinic_admin_assigned', 'clinic_admin_replaced', 'clinic_admin_restored',
    ];

    /** Use the original role rows behind the displayed choices, including explicit denials. */
    public static function roles(array $roles, ?BaseConnection $db = null): array
    {
        if (!$roles) return [];
        $rows = ($db ?? db_connect())->table('role_permissions')
            ->select('role_id, permission_id, granted')->whereIn('role_id', array_column($roles, 'id'))
            ->orderBy('role_id')->orderBy('permission_id')->get()->getResultArray();
        $decisions = $reviews = [];
        foreach ($rows as $row) {
            $decisions[$row['role_id']][$row['permission_id']] = (int) $row['granted'];
        }
        foreach ($roles as $role) {
            $reviews[$role['id']] = RoleModel::revision($role, $decisions[$role['id']] ?? []);
        }
        return $reviews;
    }

    public static function selected(mixed $reviews, int $role): string
    {
        $map = is_string($reviews) ? json_decode($reviews, true, 3) : null;
        return is_array($map) && is_string($map[$role] ?? null) ? $map[$role] : '';
    }

    /** Reactivation grants the stored role without showing a role picker. */
    public static function activation(string $membership, string $role): string
    {
        return RecordRevision::of('membership_activation', [$membership, $role]);
    }

    /** One read per page. Each of these actions commits its audit in the membership transaction. */
    public static function latest(array $membershipIds, ?BaseConnection $db = null): array
    {
        $ids = array_unique(array_filter(array_map('intval', $membershipIds)));
        if (!$ids) return [];
        $rows = ($db ?? db_connect())->query(
            "SELECT m.id, MAX(a.id) AS event_id
             FROM clinic_users m
             JOIN control_plane_audits a
               ON a.event_type IN ? AND JSON_VALID(a.metadata_json)
              AND m.clinic_id = JSON_EXTRACT(a.metadata_json, '$.clinic_id')
              AND m.user_id IN (JSON_EXTRACT(a.metadata_json, '$.target_user_id'),
                                JSON_EXTRACT(a.metadata_json, '$.new_user_id'),
                                JSON_EXTRACT(a.metadata_json, '$.previous_user_id'))
             WHERE m.id IN ?
             GROUP BY m.id",
            [self::EVENTS, array_values($ids)]
        )->getResultArray();
        return array_map('intval', array_column($rows, 'event_id', 'id'));
    }

    public static function absent(int $clinic, int $user): string
    {
        return RecordRevision::of('membership_absent', [$clinic, $user]);
    }

    public static function of(array $member, ?int $last = null): string
    {
        $id = (int) $member['id'];
        $last ??= self::latest([$id])[$id] ?? 0;
        return RecordRevision::of('clinic_membership', [
            (int) $member['clinic_id'], (int) $member['user_id'], $id, (int) $member['role_id'],
            (string) $member['status'], (string) ($member['updated_at'] ?? ''), $last,
        ]);
    }

    /** The clinic row is locked before the transaction's first read of the audit history. */
    public static function matches(BaseConnection $db, array $member, string $revision, ?int $repeatActor = null, ?string $activationRole = null): bool
    {
        $id = (int) $member['id'];
        $last = self::latest([$id], $db)[$id] ?? 0;
        $current = self::of($member, $last);
        if ($activationRole !== null) $current = self::activation($current, $activationRole);
        if (RecordRevision::matches($revision, $current)) return true;
        if (!$last || !$repeatActor) return false;

        // The caller has already verified that this repeat would change nothing.
        $event = $db->table('control_plane_audits')->select('metadata_json')->where([
            'id' => $last, 'event_type' => 'clinic_member_status_update', 'actor_user_id' => $repeatActor,
        ])->get()->getRowArray();
        $data = json_decode($event['metadata_json'] ?? '', true);
        return ($data['membership_id'] ?? null) === $id
            && ($data['role_id'] ?? null) === (int) $member['role_id']
            && ($data['new_status'] ?? null) === $member['status']
            && RecordRevision::matches($revision, $data['previous_revision'] ?? '');
    }
}
