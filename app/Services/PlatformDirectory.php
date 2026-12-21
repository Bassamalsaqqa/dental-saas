<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClinicSubscriptionModel;
use App\Models\ClinicUserModel;
use App\Models\PlanModel;
use CodeIgniter\Database\BaseBuilder;

/** Page filtered Control Plane records before loading detail and action evidence. */
final class PlatformDirectory
{
    public int $filtered;
    private const BATCH = 200;

    public function __construct(
        private string $column,
        private string $direction,
        private int $start,
        private int $length,
    ) {
        $this->direction = $direction === 'asc' ? 'asc' : 'desc';
        $this->start = max(0, $start);
        $this->length = max(1, min(200, $length));
    }

    /** LIKE sets the driver's ESCAPE clause. Leave SQL quoting to its parameter binding. */
    public static function literalSearch(string $text): string
    {
        $escape = db_connect()->likeEscapeChar;
        return strtr($text, [$escape => $escape . $escape, '%' => $escape . '%', '_' => $escape . '_']);
    }

    public function users(BaseBuilder $query): array
    {
        $text = match ($this->column) {
            'name' => "TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,'')))",
            'email' => "COALESCE(email,'')",
            default => null,
        };
        $order = match ($this->column) {
            'id' => 'users.id',
            'status' => "CASE WHEN active = 1 THEN 'active' ELSE 'inactive' END",
            'clinic_count' => "(SELECT COUNT(*) FROM clinic_users m WHERE m.user_id = users.id AND m.status = 'active')",
            default => null,
        };
        return $this->page($query, 'users', 'created_on', $order, $text, function (array $batch): array {
            $ids = array_column($batch, 'id');
            if ($this->column === 'clinic_names') return self::memberships($ids);
            if ($this->column === 'role') {
                $staff = (new ClinicUserModel())->withoutTenantScope()->select('user_id')->distinct()
                    ->whereIn('user_id', $ids)->where('status', 'active')->findAll();
                return self::roles($ids, array_flip(array_column($staff, 'user_id')));
            }
            $keys = [];
            foreach ($batch as $user) {
                $keys[$user['id']] = match ($this->column) {
                    'created_on' => date('Y-m-d', isset($user['created_on']) ? (int) $user['created_on'] : null),
                    'name' => trim($user['first_name'] . ' ' . $user['last_name']),
                    'avatar' => ui_initials($user['first_name'] ?? '', $user['last_name'] ?? '', 'U'),
                    default => $user['email'] ?? '',
                };
            }
            return $keys;
        });
    }

    public static function memberships(array $ids): array
    {
        $rows = (new ClinicUserModel())->withoutTenantScope()
            ->select('clinic_users.user_id, clinics.name as clinic_name')
            ->whereIn('clinic_users.user_id', $ids)
            ->join('clinics', 'clinics.id = clinic_users.clinic_id', 'left')
            ->where('clinic_users.status', 'active')
            ->orderBy('clinic_users.id', 'ASC')->findAll();
        $names = array_fill_keys($ids, []);
        foreach ($rows as $row) {
            $label = trim((string) ($row['clinic_name'] ?? ''));
            $names[$row['user_id']][] = $label === '' ? 'Clinic' : $label;
        }
        return $names;
    }

    public static function roles(array $ids, array $staff): array
    {
        $admins = array_flip((new PermissionService())->platformAdministratorIds($ids));
        $roles = [];
        foreach ($ids as $id) {
            $roles[$id] = isset($admins[$id]) ? 'Super Admin' : (isset($staff[$id]) ? 'Clinic Staff' : 'User');
        }
        return $roles;
    }

    public function clinics(BaseBuilder $query, int $plan, callable $clinicKeys): array
    {
        $byPlan = in_array($this->column, ['plan_name', 'has_plan', 'mrr'], true);
        if ($plan > 0 || $byPlan) {
            ClinicSubscriptionModel::joinDirectoryWinner($query);
            if ($plan > 0) $query->where('winner.plan_id', $plan);
        }
        if ($byPlan) {
            $query->join('plans', 'plans.id = winner.plan_id', 'left');
        }
        $text = match ($this->column) {
            'name' => "COALESCE(clinics.name,'')",
            'slug' => "COALESCE(clinics.slug,'')",
            'plan_name' => "COALESCE(plans.name,'Unassigned')",
            default => null,
        };
        $order = match ($this->column) {
            'id' => 'clinics.id',
            'status' => "BINARY COALESCE(clinics.status,'inactive')",
            'has_plan' => '(plans.name IS NOT NULL)',
            default => null,
        };
        return $this->page($query, 'clinics', 'created_at', $order, $text, function (array $batch) use ($clinicKeys): array {
            if (in_array($this->column, ['name', 'slug', 'plan_name', 'mrr'], true)) {
                $keys = [];
                foreach ($batch as $row) {
                    $keys[$row['id']] = match ($this->column) {
                        'mrr' => PlanModel::monthlyProjection($row),
                        'plan_name' => $row['plan_name'] ?? 'Unassigned',
                        default => $row[$this->column] ?? '',
                    };
                }
                return $keys;
            }
            return $clinicKeys($batch, $this->column);
        });
    }

    private function page(BaseBuilder $query, string $table, string $created, ?string $order, ?string $text, callable $keys): array
    {
        $id = "$table.id";
        $timestamp = "$table.$created";
        if ($text !== null) {
            // PHP compares strings bytewise except two numeric strings. TRIM also misses PHP control whitespace.
            $special = "$text REGEXP '^[[:space:]]*[-+.0-9][0-9eE.+-]*[[:space:]]*$|[[:cntrl:]]'";
            $stats = (clone $query)->select("COUNT(*) AS total, MAX($special) AS special", false)->get()->getRowArray();
            $this->filtered = (int) $stats['total'];
            if (empty($stats['special'])) $order = "BINARY $text";
        } else {
            $this->filtered = (clone $query)->countAllResults();
        }
        if ($this->start >= $this->filtered) return [];

        $fields = $table === 'users' ? 'id,first_name,last_name,email,active,created_on'
            : 'clinics.id,clinics.uuid,clinics.name,clinics.slug,clinics.status';
        $derived = $table === 'users' ? ['clinic_names','role','created_on','avatar']
            : ['admin_email','admin_name','admin_state','admin_state_label','admin_is_healthy','admin_is_designated',
                'admin_is_fallback','admin_source_label','admin_designation_source','can_impersonate','mrr'];
        if ($order !== null || ($text === null && !in_array($this->column, $derived, true))) {
            if ($order !== null) $query->orderBy($order, $this->direction, false);
            return $query->select($fields)->orderBy($timestamp, 'DESC')->orderBy($id, 'DESC')
                ->get($this->length, $this->start)->getResultArray();
        }

        // Keep PHP's array comparison, local dates and service-owned decisions. No per-record queries.
        $scan = (clone $query)->select("$id,$timestamp");
        $extra = match ($this->column) {
            'name', 'avatar' => $table === 'users' ? 'first_name,last_name' : 'clinics.name',
            'email' => 'users.email',
            'slug' => 'clinics.slug',
            'mrr' => 'plans.limits_json',
            'plan_name' => 'plans.name AS plan_name',
            'can_impersonate' => 'clinics.status',
            default => null,
        };
        if ($extra !== null) $scan->select($extra);
        $window = new PlatformDirectoryWindow($this->filtered, $this->start, $this->length, $this->direction === 'asc');
        $last = null;
        $remaining = $this->filtered;
        do {
            $chunk = clone $scan;
            if ($last !== null) $chunk->where("$id >", $last);
            $batch = $chunk->orderBy($id)->get(min(self::BATCH, $remaining))->getResultArray();
            if (!$batch) break;
            $values = $keys($batch);
            foreach ($batch as $row) {
                $last = (int) $row['id'];
                $window->consider($last, $row[$created], $values[$last]);
            }
            $remaining -= count($batch);
        } while ($remaining > 0 && count($batch) === self::BATCH);

        $ids = $window->pageIds();
        if (!$ids) return [];
        $rows = array_column($query->select($fields)->whereIn($id, $ids)->get()->getResultArray(), null, 'id');
        $page = [];
        foreach ($ids as $key) {
            if (isset($rows[$key])) $page[] = $rows[$key];
        }
        return $page;
    }
}
