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
        'doctor_disable', 'doctor_resume', 'doctor_grant',
        'clinic_admin_assigned', 'clinic_admin_replaced', 'clinic_admin_restored',
    ];

    /** Use the original role rows behind the displayed choices, including explicit denials. */
    public static function roles(array $roles, ?BaseConnection $db = null, ?array &$duties = null, ?array &$choices = null, bool $lock = false): array
    {
        if (!$roles) return [];
        $query = ($db ?? db_connect())->table('role_permissions rp')
            ->select('rp.role_id, rp.permission_id, rp.granted')->whereIn('rp.role_id', array_column($roles, 'id'));
        if ($duties !== null || $choices !== null) {
            $query->select('p.module, p.action')->join('permissions p', 'p.id = rp.permission_id', 'left');
        }
        $query->orderBy('rp.role_id')->orderBy('rp.permission_id');
        $rows = $lock ? $db->query($query->getCompiledSelect().' LOCK IN SHARE MODE')->getResultArray()
            : $query->get()->getResultArray();
        $decisions = $reviews = $grants = [];
        foreach ($rows as $row) {
            $decisions[$row['role_id']][$row['permission_id']] = (int) $row['granted'];
            if ((int)$row['granted'] === 1 && isset($row['module'])) {
                $grants[$row['role_id']][$row['module']][$row['action']] = $row;
            }
        }
        foreach ($roles as $role) {
            $reviews[$role['id']] = RoleModel::revision($role, $decisions[$role['id']] ?? []);
            if ($choices !== null) {
                $id = (int)$role['id'];
                $doctor = ProviderDirectoryService::isDoctorRole($role['slug'], (int)($role['is_doctor'] ?? 0));
                $raw = $grants[$id] ?? [];
                $extra = PermissionService::supplementary($role, $raw);
                $choices[$id] = [
                    'extra'=>$extra,
                    'doctor'=>$doctor,
                    'access'=>self::labels(PermissionService::combineGrants($doctor, $raw, []),
                        PermissionService::teamFinance($doctor, $raw['finance'] ?? [])),
                    'forStaff'=>$extra ? self::labels($raw) : [],
                    'forDoctor'=>$extra ? self::labels(PermissionService::combineGrants(true, [], [$raw])) : [],
                ];
            }
            if ($duties !== null && ProviderDirectoryService::isDoctorRole($role['slug'], (int)($role['is_doctor'] ?? 0))) {
                $duties[$role['id']] = self::doctorDuties($grants[$role['id']] ?? []);
            }
        }
        return $reviews;
    }

    public static function labels(array $grants, array $teamFinance = []): array
    {
        $modules = \App\Config\Permissions::getCategories();
        $actions = \App\Config\Permissions::getActionLabels();
        $actions += ['read'=>$actions['view'], 'update'=>$actions['edit']];
        $labels = [];
        foreach ($grants as $module=>$rows) {
            foreach ($rows as $action=>$row) {
                if (PermissionService::blockedDuringArchive($action)) continue;
                $duty = $module === 'finance' ? match ($action) {
                    'view', 'read'=>'ledgerDuty', 'create'=>'entryDuty', 'edit', 'update'=>'editDuty',
                    'patient_balance'=>'balanceDuty', 'reports'=>'earningsDuty', default=>null,
                } : null;
                $labels[$module.'.'.$action] = $duty ? lang('UserRole.'.$duty)
                    : ($modules[$module] ?? $module).' · '.($actions[$action] ?? $action);
                if ($module === 'finance' && isset($teamFinance[$action])
                    && in_array($action, ['view','read','create','edit','update'], true)) {
                    $labels['team.'.$action] = lang('UserRole.teamEarnings').' · '.$actions[$action];
                }
            }
        }
        return $labels;
    }

    /** Include every link and its grant revision, even for a role that became inactive. */
    public static function links(array $ids, ?BaseConnection $db = null, bool $lock = false): array
    {
        $db ??= db_connect();
        if (!$ids || !$db->tableExists('clinic_membership_roles')) return [];
        // Membership ownership is already exclusive. Role edits inspect links
        // under a shared lock, so neither reader waits on the other for a link.
        $suffix = $lock ? ' LOCK IN SHARE MODE' : '';
        $rows = $db->query('SELECT membership_id, role_id FROM clinic_membership_roles
            WHERE membership_id IN ? ORDER BY membership_id, role_id'.$suffix, [array_values($ids)])->getResultArray();
        if (!$rows) return [];
        $roles = $db->query('SELECT * FROM roles WHERE id IN ? ORDER BY id'.$suffix,
            [array_values(array_unique(array_column($rows,'role_id')))])->getResultArray();
        $reviews = self::roles($roles, $db, lock: $lock);
        $result = [];
        foreach ($rows as $row) $result[$row['membership_id']][$row['role_id']] = $reviews[$row['role_id']] ?? '';
        return $result;
    }

    /** Call only after locking the membership. Lifecycle transitions return to primary access. */
    public static function clearLinks(BaseConnection $db, int $membership): array
    {
        if (!$db->tableExists('clinic_membership_roles')) return [];
        $before = array_map('intval', array_column($db->query(
            'SELECT role_id FROM clinic_membership_roles WHERE membership_id=? ORDER BY role_id FOR UPDATE',
            [$membership])->getResultArray(), 'role_id'));
        if ($before && !$db->table('clinic_membership_roles')->where('membership_id',$membership)->delete()) {
            throw new \RuntimeException('Could not revoke additional roles.');
        }
        return $before;
    }

    private static function doctorDuties(array $grants): string
    {
        $finance = PermissionService::combineGrants(true, $grants, [])['finance'] ?? [];
        $labels = [];
        foreach ([
            'balanceDuty'=>['patient_balance'], 'ledgerDuty'=>['view','read'], 'entryDuty'=>['create'],
            'editDuty'=>['edit','update'], 'earningsDuty'=>['reports'], 'exportDuty'=>['export'],
        ] as $label=>$actions) {
            if (array_intersect_key($finance, array_flip($actions))) $labels[] = lang('UserRole.'.$label);
        }
        foreach (self::labels(['finance'=>$finance], PermissionService::teamFinance(true, $finance)) as $key=>$label) {
            if (str_starts_with($key, 'team.')) $labels[] = $label;
        }
        if (isset($grants['reports']['view']) || isset($grants['reports']['read'])) $labels[] = lang('UserRole.reportsDuty');
        if (!empty($grants['inventory'])) $labels[] = lang('UserRole.inventoryDuty');
        return implode(' · ', $labels);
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

    public static function of(array $member, ?int $last = null, ?array $links = null): string
    {
        $id = (int) $member['id'];
        $last ??= self::latest([$id])[$id] ?? 0;
        $links ??= self::links([$id])[$id] ?? [];
        return RecordRevision::of('clinic_membership', [
            (int) $member['clinic_id'], (int) $member['user_id'], $id, (int) $member['role_id'],
            (string) $member['status'], (string) ($member['updated_at'] ?? ''), $last, $links,
        ]);
    }

    /** The clinic row is locked before the transaction's first read of the audit history. */
    public static function matches(BaseConnection $db, array $member, string $revision, ?int $repeatActor = null, ?string $activationRole = null, ?array &$links = null): bool
    {
        $id = (int) $member['id'];
        $last = self::latest([$id], $db)[$id] ?? 0;
        $links = self::links([$id], $db, true)[$id] ?? [];
        $current = self::of($member, $last, $links);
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
