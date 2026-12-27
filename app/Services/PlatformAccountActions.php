<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\IonAuth;
use App\Libraries\RecordChanged;
use CodeIgniter\Database\BaseConnection;

final class PlatformAccountActions
{
    public function __construct(private IonAuth $auth, private ControlPlaneAuditService $audit)
    {
    }

    /** Only the page being displayed needs reviews. Never add account data to the response. */
    public function directory(array $rows): array
    {
        if (!$rows) return [];
        $accounts = $this->snapshots(db_connect(), array_column($rows, 'id'));
        $eligible = [];
        $positions = [];
        $actor = (int) session('user_id');
        foreach ($rows as $index => &$row) {
            $id = (int) $row['id'];
            $account = $accounts[$id] ?? null;
            $user = $account['user'] ?? null;
            $row['account_review'] = '';
            if (!$user
                || $row['name'] !== trim($user['first_name'] . ' ' . $user['last_name'])
                || $row['email'] !== $user['email']
                || $row['status'] !== ((int) $user['active'] ? 'active' : 'inactive')) continue;
            $row = $this->access($account) + $row;
            if (!$row['has_login'] || $id === $actor
                || ($row['role'] === 'Super Admin') !== $row['platform_access']) continue;
            $eligible[$id] = $account;
            $positions[$id] = $index;
        }
        unset($row);
        foreach (PlatformAccountReview::issueDirectory($eligible) as $id => $token) {
            $rows[$positions[$id]]['account_review'] = $token;
        }
        return $rows;
    }

    public function profile(array $user): array
    {
        $id = (int) $user['id'];
        $roleNames = [];
        $account = $this->snapshots(db_connect(), [$id], roleNames: $roleNames)[$id] ?? null;
        if (!isset($account['user'])) return [];
        foreach ($account['user'] as $field => $value) {
            if (!array_key_exists($field, $user) || $user[$field] !== $value) return [];
        }
        $access = $this->access($account);
        $roles = array_filter($account['roles'], static fn($role) =>
            $role['clinic_id'] === null && $role['role_active'] && $role['is_active'] && $role['unexpired']);
        $access['global_roles'] = array_values(array_intersect_key($roleNames, array_flip(array_column($roles, 'id'))));
        sort($access['global_roles'], SORT_NATURAL | SORT_FLAG_CASE);
        if (!$access['has_login']) return $access;
        return $access + [
            'password' => PlatformAccountReview::issue('password', $id, 0, $account),
            'toggle' => $id === (int) session('user_id') ? '' : PlatformAccountReview::issue('toggle', $id, 0, $account),
        ];
    }

    public function administrator(int $clinic, array $info): string
    {
        $id = (int) $info['admin_user']['id'];
        $account = $this->snapshots(db_connect(), [$id])[$id] ?? null;
        if (!isset($account['user']) || !PlatformAccountReview::hasLogin($account['user'])) return '';
        foreach (['email', 'username', 'first_name', 'last_name', 'phone', 'active'] as $field) {
            if ((string) $info['admin_user'][$field] !== (string) $account['user'][$field]) return '';
        }
        return PlatformAccountReview::issue('password', $id, $clinic, $account + $this->designation($info));
    }

    private function access(array $account): array
    {
        $active = (int) $account['user']['active'] === 1;
        $login = PlatformAccountReview::hasLogin($account['user']);
        return [
            'has_login'=>$login,
            'platform_access'=>$active && $account['platform_grant'],
            'restores_platform_access'=>!$active && $login && $account['platform_grant'],
        ];
    }

    private function designation(array $info): array
    {
        $membership = (int) ($info['membership']['id'] ?? 0);
        return [
            'designation_source'=>$info['designation_source'], 'membership'=>$info['membership'],
            'role'=>$info['role'], 'state'=>$info['state'],
            'membership_event'=>$membership ? (MembershipReview::latest([$membership])[$membership] ?? 0) : 0,
        ];
    }

    /** A reset also invalidates a pending toggle. Login activity alone does not. */
    private function snapshots(BaseConnection $db, array $ids, ?int $lockActor = null, ?array &$roleNames = null): array
    {
        $suffix = $lockActor === null ? '' : ' FOR UPDATE';
        $targets = $lockActor === null ? $ids : [...$ids, $lockActor];
        $users = $db->query("SELECT id, first_name, last_name, username, email, phone, active, created_on, password
            FROM users WHERE id IN ? ORDER BY id$suffix", [$targets])->getResultArray();
        $accounts = [];
        foreach ($users as $user) {
            $accounts[$user['id']] = ['user'=>$user, 'roles'=>[], 'memberships'=>[], 'status_event'=>0];
        }
        $roles = $db->query("SELECT ur.user_id, ur.id, ur.role_id, ur.is_active, ur.expires_at,
                (ur.expires_at IS NULL OR ur.expires_at > CURRENT_TIMESTAMP) AS unexpired,
                r.slug, r.name, r.clinic_id, r.is_system, r.is_active AS role_active
            FROM user_roles ur JOIN roles r ON r.id = ur.role_id
            WHERE ur.user_id IN ? ORDER BY ur.id$suffix", [$targets])->getResultArray();
        $labels = $roleNames === null ? null : new \App\Libraries\RoleLabels($roles);
        foreach ($roles as $role) {
            if ($labels) $roleNames[$role['id']] = $labels->name($role);
            unset($role['is_system']); // Keep the raw review digest compatible across this presentation change.
            $accounts[$role['user_id']]['roles'][] = $role;
        }
        $members = $db->query("SELECT m.user_id, m.id, m.clinic_id, m.role_id, m.status, m.updated_at,
                r.slug, r.is_active AS role_active
            FROM clinic_users m LEFT JOIN roles r ON r.id = m.role_id
            WHERE m.user_id IN ? ORDER BY m.id$suffix", [$ids])->getResultArray();
        $linked = MembershipReview::links(array_column($members, 'id'), $db, $lockActor !== null);
        foreach ($members as $member) {
            $member['additional_roles'] = $linked[$member['id']] ?? [];
            $accounts[$member['user_id']]['memberships'][] = $member;
        }
        // Establish the consistent read only after locking users, assignments and memberships.
        $grants = array_flip((new PermissionService($db))->platformAdministratorGrantIds($ids));
        foreach ($ids as $id) {
            if (isset($accounts[$id])) $accounts[$id]['platform_grant'] = isset($grants[$id]);
        }
        // Include the last committed override even when two changes restored the same active bit.
        $routes = [];
        foreach ($ids as $id) {
            $routes["/users/$id/doctor"] = $routes["/controlplane/users/$id/toggle-status"] = $id;
        }
        $events = $db->table('control_plane_audits')->select('route, MAX(id) AS event_id')
            ->whereIn('route', array_keys($routes))->whereIn('event_type', ['doctor_disable','doctor_resume','user_status_toggle'])
            ->groupBy('route')->get()->getResultArray();
        foreach ($events as $event) {
            $id = $routes[$event['route']] ?? null;
            if (!isset($accounts[$id])) continue;
            $accounts[$id]['status_event'] = max($accounts[$id]['status_event'], (int) $event['event_id']);
        }
        return $accounts;
    }

    /** Return the committed account email and status, or null on a write/audit failure. */
    public function apply(int $id, mixed $token, ?string $password = null, mixed $expectedActive = null,
        int $clinic = 0, mixed $expectedEmail = null): ?array
    {
        $toggle = $password === null;
        $actor = (int) $this->auth->getUserId();
        $digest = PlatformAccountReview::take($token, $toggle ? 'toggle' : 'password', $id, $clinic);
        if ($toggle && ($actor === $id || $clinic || !in_array($expectedActive, ['0', '1'], true))) {
            throw new RecordChanged();
        }
        $db = $this->audit->getAuditModel()->db;
        if ($db !== db_connect() || $db !== $this->auth->db() || $db->transDepth !== 0
            || !$db->transStatus() || !$db->transBegin()) return null;
        try {
            if ($clinic) {
                // Use the lifecycle writer's order. Legacy fallback depends on the full manager roster.
                if (!$db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRowArray()) {
                    throw new RecordChanged();
                }
                $settings = $db->query('SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = ? FOR UPDATE',
                    [$clinic, ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN])->getResultArray();
                if (count($settings) > 1) throw new RecordChanged();
                if ((int) ($settings[0]['setting_value'] ?? 0) <= 0) {
                    $db->query('SELECT m.id FROM clinic_users m JOIN roles r ON r.id = m.role_id
                        JOIN users u ON u.id = m.user_id WHERE m.clinic_id = ? FOR UPDATE', [$clinic])->getResultArray();
                }
            }
            $account = $this->snapshots($db, [$id], $actor)[$id] ?? null;
            $user = $account['user'] ?? null;
            if (!$user || !PlatformAccountReview::hasLogin($user) || !(new PermissionService($db))->isSuperAdmin($actor)) throw new RecordChanged();
            if ($clinic) {
                $info = (new ClinicAdminLifecycleService())->getClinicAdministrator($clinic);
                if ((int) ($info['admin_user']['id'] ?? 0) !== $id || $expectedEmail !== $user['email']) {
                    throw new RecordChanged();
                }
                $account += $this->designation($info);
            }
            if (!hash_equals($digest, hash('sha256', serialize($account)))
                || ($toggle && $expectedActive !== (string) $user['active'])) throw new RecordChanged();

            $email = $user['email'];
            $active = (int) $user['active'];
            if ($toggle) {
                $active = 1 - $active;
                $saved = $db->table('users')->where(['id'=>$id, 'active'=>1 - $active])->update(['active'=>$active])
                    && $db->affectedRows() === 1;
                $event = 'user_status_toggle';
                $route = "/controlplane/users/$id/toggle-status";
                $metadata = ['target_user_id'=>$id, 'new_status'=>$active ? 'activated' : 'deactivated'];
            } else {
                // IonAuth nests its own transaction. The outer commit owns both the update and audit.
                $saved = $this->auth->update($id, ['password'=>$password]);
                $event = $clinic ? 'admin_password_reset' : 'user_password_reset';
                $route = $clinic ? "/controlplane/clinics/$clinic/reset-admin-password" : "/controlplane/users/$id/reset-password";
                $metadata = $clinic ? ['clinic_id'=>$clinic, 'admin_user_id'=>$id, 'admin_email'=>$email]
                    : ['target_user_id'=>$id, 'target_email'=>$email];
            }
            if ($saved && $db->transDepth === 1 && $this->audit->logEvent($event,
                ['actor_user_id'=>$actor, 'route'=>$route, 'method'=>'POST', 'metadata'=>$metadata], true)
                && $db->transStatus() && $db->transCommit()) {
                return compact('email', 'active');
            }
        } catch (RecordChanged $error) {
            throw $error;
        } catch (\Throwable $error) {
            log_message('error', 'Platform account change failed.');
        } finally {
            while ($db->transDepth > 0 && $db->transRollback()) {
                // Unwind an interrupted nested IonAuth update as well.
            }
        }
        return null;
    }
}
