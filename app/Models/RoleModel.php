<?php

namespace App\Models;

use App\Libraries\PersonNameSearch;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Libraries\RoleLabels;
use App\Services\PermissionService;
use CodeIgniter\Model;

class RoleModel extends Model
{
    protected $table = 'roles';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'name',
        'slug',
        'description',
        'is_active',
        'is_system',
        'is_medical',
        'is_doctor',
        'clinic_id',
        'created_by'
    ];

    // Dates
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    // Validation
    protected $validationRules = [
        'name' => 'required|max_length[100]',
        'slug' => 'required|max_length[100]',
        'description' => 'permit_empty',
        'is_active' => 'permit_empty|in_list[0,1]',
        'is_system' => 'permit_empty|in_list[0,1]',
        'is_medical' => 'permit_empty|in_list[0,1]',
        'is_doctor' => 'permit_empty|in_list[0,1]',
        'created_by' => 'required|integer',
        'clinic_id' => 'permit_empty|is_natural'
    ];

    protected $validationMessages = [
        'name' => [
            'required' => 'Role name is required',
            'max_length' => 'Role name cannot exceed 100 characters'
        ],
        'slug' => [
            'required' => 'Role slug is required',
            'max_length' => 'Role slug cannot exceed 100 characters'
        ],
        'created_by' => [
            'required' => 'Creator is required',
            'integer' => 'Creator must be a valid user ID'
        ]
    ];

    /**
     * Get role by slug
     */
    public function getBySlug($slug, $clinicId = null)
    {
        $builder = $this->builder()->where('slug', $slug);
        if ($clinicId === null) {
            $builder->where('clinic_id', null);
        } else {
            $builder->where('clinic_id', $clinicId);
        }
        return $builder->get()->getRowArray();
    }

    /**
     * Get active roles only
     */
    public function getActiveRoles($clinicId = null, $includeGlobal = true)
    {
        $builder = $this->builder()->where('is_active', 1);
        $this->applyClinicScope($builder, $clinicId, $includeGlobal);
        return $builder->orderBy('name', 'ASC')
                       ->get()
                       ->getResultArray();
    }

    /**
     * Get system roles (cannot be deleted)
     */
    public function getSystemRoles()
    {
        return $this->builder()
                   ->where('is_system', 1)
                   ->where('clinic_id', null)
                   ->orderBy('name', 'ASC')
                   ->get()
                   ->getResultArray();
    }

    /**
     * Get custom roles (can be deleted)
     */
    public function getCustomRoles()
    {
        return $this->builder()
                   ->where('is_system', 0)
                   ->orderBy('name', 'ASC')
                   ->get()
                   ->getResultArray();
    }

    /**
     * Get roles tied to a specific clinic
     */
    public function getClinicRoles($clinicId, $activeOnly = true)
    {
        $builder = $this->builder();
        if ($activeOnly) {
            $builder->where('is_active', 1);
        }
        $this->applyClinicScope($builder, $clinicId, false);
        return $builder->orderBy('name', 'ASC')->get()->getResultArray();
    }

    /**
     * Get roles available for selection (global + clinic)
     */
    public function getSelectableRoles($clinicId = null)
    {
        return $this->getActiveRoles($clinicId, true);
    }

    /**
     * Get roles assignable in tenant user flows.
     * Super admin is excluded by default to prevent tenant-side privilege escalation.
     */
    public function getAssignableRolesForClinic($clinicId = null, $excludeSuperAdmin = true)
    {
        $roles = $this->getActiveRoles($clinicId, true);

        if (!$excludeSuperAdmin) {
            return $roles;
        }

        return array_values(array_filter($roles, static function ($role) {
            return ($role['slug'] ?? '') !== 'super_admin';
        }));
    }

    /** Include inactive names for existing memberships, without offering inactive choices. */
    public function staffRoleDirectory(int $clinic): array
    {
        if ($clinic <= 0) return ['roles' => [], 'names' => []];
        $rows = $this->applyClinicScope($this->builder(), $clinic)
            ->orderBy('name')->get()->getResultArray();
        $rows = array_filter($rows, static fn($role) => $role['slug'] !== 'super_admin');
        $labels = new RoleLabels($rows);
        $names = $roles = [];
        foreach ($rows as $role) {
            $names[$role['id']] = $labels->name($role);
            if ((int) $role['is_active'] === 1) $roles[] = $role;
        }
        return compact('roles', 'names');
    }

    /** Resolve collisions outside the search result or page in one scoped lookup. */
    public function pageLabels(array $rows, ?int $clinic): RoleLabels
    {
        if (!$rows || ($clinic !== null && $clinic <= 0)) return new RoleLabels($rows);
        $query = $this->applyClinicScope($this->builder(), $clinic);
        if ($clinic !== null) $query->where('slug !=', 'super_admin');
        $names = array_map(RoleLabels::displayName(...), $rows);
        $matches = $query->select('id, name, clinic_id, slug, is_system')
            ->groupStart()->whereIn('name', array_unique($names))
            ->orGroupStart()->where('clinic_id', null)->where('is_system', 1)->groupEnd()->groupEnd()
            ->get()->getResultArray();
        return new RoleLabels(array_column($rows, null, 'id') + array_column($matches, null, 'id'));
    }

    /** Platform account detail. Fetch role labels and choices in one read across the active clinics. */
    public function platformMembershipRoles(array $clinics, array $current): array
    {
        if (!$clinics) return ['roles' => [], 'choices' => [], 'assignable' => [], 'labels' => new RoleLabels([])];
        $rows = $this->builder()
            ->groupStart()->where('clinic_id', null)->orWhereIn('clinic_id', $clinics)->groupEnd()
            ->orderBy('name')->orderBy('id')->get()->getResultArray();
        $choices = $assignable = [];
        $current = array_fill_keys(array_intersect($current, $clinics), true);
        $labels = new RoleLabels($rows);
        $addLabels = new RoleLabels(array_filter($rows, static fn($role) => !isset($current[$role['clinic_id']])));
        foreach ($rows as $role) {
            if (!(int) $role['is_active'] || $role['slug'] === 'super_admin') continue;
            $id = (int) $role['id'];
            $scope = $role['clinic_id'] === null ? null : (int) $role['clinic_id'];
            if ($scope === null || !isset($current[$scope])) {
                // Send common choices once, even when there are hundreds of clinics.
                $assignable[] = ['id' => $id, 'name' => $addLabels->name($role), 'clinic' => $scope];
            }
            if ($scope === null) {
                foreach ($current as $clinic => $_) {
                    $choices[$clinic][] = ['id' => $id, 'name' => $labels->name($role, $clinic)];
                }
            } elseif (isset($current[$scope])) {
                $choices[$scope][] = ['id' => $id, 'name' => $labels->name($role)];
            }
        }
        return ['roles' => array_column($rows, null, 'id'), 'choices' => $choices, 'assignable' => $assignable, 'labels' => $labels];
    }

    /**
     * Find a single assignable role by ID for a clinic scope.
     */
    public function findAssignableRoleById($roleId, $clinicId = null, $excludeSuperAdmin = true)
    {
        $role = $this->builder()
            ->where('id', $roleId)
            ->where('is_active', 1)
            ->get()
            ->getRowArray();

        if (!$role) {
            return null;
        }

        // Tenant scope: role must be global or belong to the active clinic.
        if ($clinicId !== null) {
            $roleClinicId = $role['clinic_id'] ?? null;
            if ($roleClinicId !== null && (int) $roleClinicId !== (int) $clinicId) {
                return null;
            }
        }

        if ($excludeSuperAdmin && ($role['slug'] ?? '') === 'super_admin') {
            return null;
        }

        return $role;
    }

    /** Two clinics can use the same role. Reserve protected platform identities in both. */
    public function identityErrors(array $data, ?int $clinicId, ?int $ignoreId): array
    {
        // Read protection and retained values from the role in the authorized scope.
        $owner = $ignoreId && (isset($data['name']) || isset($data['slug']))
            ? $this->db->table('roles')->select('name,slug,is_system')
                ->where('clinic_id', $clinicId)->where('id', $ignoreId)->get()->getRowArray()
            : null;
        $protected = $clinicId === null && (int) ($owner['is_system'] ?? 0) === 1;
        $errors = [];
        foreach (['name' => 'roleNameTaken', 'slug' => 'roleIdentifierTaken'] as $field => $message) {
            if (!isset($data[$field])) continue;
            if ($field === 'slug' && strtolower(trim($data[$field])) === 'super_admin') {
                $errors[$field] = $message;
                continue;
            }
            // A legacy collision must not prevent unrelated edits to either role.
            if ($owner && $owner[$field] === $data[$field]) continue;
            $check = $this->db->table('roles')->where($field, $data[$field]);
            // Global slug locks require exact spelling. A collation alias of the owner is taken.
            if ($ignoreId && ($clinicId !== null || $field !== 'slug')) $check->where('id !=', $ignoreId);
            if ($clinicId === null) {
                if (!$protected) $check->where('clinic_id', null);
            } else {
                $check->groupStart()->where('clinic_id', $clinicId)
                    ->orGroupStart()->where('clinic_id', null)
                        ->groupStart()->where('is_system', 1)->orWhere('slug', 'super_admin')->groupEnd()
                    ->groupEnd()->groupEnd();
            }
            if ($check->countAllResults() > 0) {
                $errors[$field] = $message;
            }
        }
        return $errors;
    }

    /** Map each recorded permission ID to its decision. Explicit denials also protect the edit. */
    public function decisions(int $roleId, bool $lock = false): array
    {
        $suffix = $lock && $this->db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';
        $rows = $this->db->query(
            'SELECT permission_id, granted FROM role_permissions WHERE role_id = ? ORDER BY permission_id'.$suffix,
            [$roleId]
        )->getResultArray();
        return array_map('intval', array_column($rows, 'granted', 'permission_id'));
    }

    public static function revision(array $role, array $decisions): string
    {
        return RecordRevision::of('role', array_intersect_key($role, array_flip([
            'id', 'clinic_id', 'name', 'slug', 'description', 'is_medical', 'is_doctor',
            'is_active', 'is_system', 'created_by', 'created_at', 'updated_at',
        ])), array_map('intval', $decisions));
    }

    private function verifyGrants(array $locked, string $revision): void
    {
        RecordRevision::check($revision, self::revision($locked, $this->decisions((int) $locked['id'], true)));
    }

    /**
     * Apply clinic scoping to builders
     */
    protected function applyClinicScope($builder, $clinicId, $includeGlobal = true)
    {
        if ($clinicId === null) {
            $builder->where('clinic_id', null);
        } else {
            if ($includeGlobal) {
                $builder->groupStart()
                        ->where('clinic_id', null)
                        ->orWhere('clinic_id', $clinicId)
                      ->groupEnd();
            } else {
                $builder->where('clinic_id', $clinicId);
            }
        }

        return $builder;
    }

    /**
     * Get role with permissions
     */
    public function getWithPermissions($roleId)
    {
        $role = $this->find($roleId);
        if (!$role) {
            return null;
        }

        $role['permissions'] = $this->grantedPermissions($roleId);
        return $role;
    }

    /** Read the saved grants after the caller has scoped the role. */
    public function grantedPermissions(int $roleId): array
    {
        return $this->db->table('role_permissions rp')
            ->select('p.*, rp.granted')
            ->join('permissions p', 'p.id = rp.permission_id')
            ->where('rp.role_id', $roleId)->where('rp.granted', 1)
            ->orderBy('p.module')->orderBy('p.sort_order')->orderBy('p.id')
            ->get()->getResultArray();
    }

    /** Scope role inspection before loading permission assignments. */
    public function findReadableRole($roleId, $clinicId, bool $globalMode = false)
    {
        $builder = $this->builder()->where('id', $roleId);
        if ($globalMode) {
            $builder->where('clinic_id', null);
        } elseif (filter_var($clinicId, FILTER_VALIDATE_INT) && (int) $clinicId > 0) {
            $builder->groupStart()->where('clinic_id', $clinicId)
                ->orWhere('clinic_id', null)->groupEnd()->where('slug !=', 'super_admin');
        } else {
            return null;
        }
        return $builder->get()->getRowArray();
    }

    /** A denial is an existing decision too. */
    public function assignedPermissionIds(int $roleId): array
    {
        $result = $this->db->table('role_permissions')->where(['role_id' => $roleId])->get();
        if (!$result) {
            throw new \RuntimeException('Could not read role permissions.');
        }
        return array_column($result->getResultArray(), 'permission_id');
    }

    // A nullable clinic_id does not make global slugs unique. Serialize even empty bootstrap
    // on the writing connection, before opening a transaction or taking a read snapshot.
    public function withGlobalRole(string $slug, callable $write)
    {
        $db = $this->db;
        if ($db->DBDriver !== 'MySQLi' || $db->transDepth !== 0) {
            throw new \RuntimeException('Global role writes require an independent MySQL transaction.');
        }
        $lock = 'denta.global-role-writes';
        try {
            $result = $db->query('SELECT GET_LOCK(?, 5) AS acquired', [$lock]);
            if (!$result || (int) $result->getRowArray()['acquired'] !== 1) {
                throw new \RuntimeException('Could not lock global roles.');
            }
        } catch (\Throwable $error) {
            $this->discardRoleConnection();
            throw $error;
        }

        $primary = null;
        $cancelling = false;
        try {
            if (!$db->transBegin()) {
                throw new \RuntimeException('Could not start role transaction.');
            }
            $value = $write($this->lockedGlobalRole($slug));
            if ($value === false) {
                $cancelling = true;
                if (!$db->transRollback()) {
                    throw new \RuntimeException('Could not cancel role write.');
                }
                return false;
            }
            if ($db->transDepth !== 1 || !$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Could not commit role write.');
            }
            return $value;
        } catch (\Throwable $error) {
            $primary = $error;
            if (!$cancelling && $db->transDepth > 0) {
                try {
                    $db->transRollback();
                } catch (\Throwable) {
                    // Outstanding depth below requires discarding the socket.
                }
            }
            throw $error;
        } finally {
            if ($db->transDepth !== 0) {
                $this->discardRoleConnection();
            } else {
                try {
                    $result = $db->query('SELECT RELEASE_LOCK(?) AS released', [$lock]);
                    if (!$result || (int) $result->getRowArray()['released'] !== 1) {
                        throw new \RuntimeException('Could not release global role lock.');
                    }
                } catch (\Throwable $error) {
                    $this->discardRoleConnection();
                    if ($primary === null) {
                        throw $error;
                    }
                }
            }
        }
    }

    private function discardRoleConnection(): void
    {
        try {
            $this->db->close();
            if ($this->db->transDepth > 0) {
                // CI close retains depth. Reconnect abandons the lost transaction
                // and marks it failed before attempting to open another socket.
                $this->db->reconnect();
            }
        } catch (\Throwable) {
            // Preserve the original lock, write or release failure.
        }
    }

    private function lockedGlobalRole(string $slug): ?array
    {
        $result = $this->db->query(
            'SELECT * FROM roles WHERE clinic_id IS NULL AND slug = ? LIMIT 2 FOR UPDATE', [$slug]
        );
        if (!$result) {
            throw new \RuntimeException('Could not read global role.');
        }
        $rows = $result->getResultArray();
        if (count($rows) > 1 || ($rows && $rows[0]['slug'] !== $slug)) {
            throw new \RuntimeException('Ambiguous global role identifier.');
        }
        return $rows[0] ?? null;
    }

    private function insertGlobalRole(array $role)
    {
        $id = $this->insert($role);
        if (!$id) {
            return false;
        }
        if ((int) ($this->lockedGlobalRole($role['slug'])['id'] ?? 0) !== (int) $id) {
            throw new \RuntimeException("Could not create role {$role['slug']}.");
        }
        return $id;
    }

    /** Null means created. Existing roles report omissions without filling them. */
    public function syncGlobalRole(array $role, array $ids): ?int
    {
        $role['clinic_id'] = null;
        return $this->withGlobalRole($role['slug'], function ($existing) use ($role, $ids) {
            if ($existing) {
                $metadata = ['is_system' => $role['is_system'], 'is_medical' => $role['is_medical']];
                $changes = array_diff_assoc($metadata, $existing);
                if ($changes && !$this->update($existing['id'], $changes)) {
                    throw new \RuntimeException('Could not update role metadata.');
                }
                return count(array_diff($ids, $this->assignedPermissionIds($existing['id'])));
            }

            // A unique composite index permits NULL clinic IDs. Check names under the global write lock.
            if ($this->identityErrors(['name'=>$role['name']], null, null)) {
                throw new \RuntimeException('Global role name already exists under another identifier.');
            }
            $roleId = $this->insertGlobalRole($role);
            if (!$roleId) {
                throw new \RuntimeException("Could not create role {$role['slug']}.");
            }
            foreach ($ids as $id) {
                if (!$this->ensureDefaultPermission($roleId, $id)) {
                    throw new \RuntimeException("Could not assign permission {$id} to role {$roleId}.");
                }
            }
            return null;
        });
    }

    /** Only used when initializing a new role. Explicit edits use assignPermission(). */
    public function ensureDefaultPermission(int $roleId, int $permissionId): bool
    {
        $key = ['role_id' => $roleId, 'permission_id' => $permissionId];
        $exists = function () use ($key): bool {
            $result = $this->db->table('role_permissions')->where($key)->get();
            if (!$result) {
                throw new \RuntimeException('Could not read role permission.');
            }
            return $result->getRowArray() !== null;
        };

        if ($exists()) {
            return true;
        }

        // unique_role_permission arbitrates concurrent inserts. Never retry as an update.
        try {
            if ($this->db->table('role_permissions')->insert($key + ['granted' => 1])) {
                return true;
            }
            $code = (int) $this->db->error()['code'];
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            if ($e->getCode() !== 1062) {
                throw $e;
            }
            $code = $e->getCode();
        }

        return $code === 1062 && $exists();
    }

    /**
     * Assign permission to role
     */
    public function assignPermission($roleId, $permissionId, $granted = 1)
    {
        $db = $this->db;
        
        // Check if already exists
        $exists = $db->table('role_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->countAllResults();

        if ($exists > 0) {
            // Update existing
            return $db->table('role_permissions')
                     ->where('role_id', $roleId)
                     ->where('permission_id', $permissionId)
                     ->update(['granted' => $granted]);
        } else {
            // Insert new
            return $db->table('role_permissions')
                     ->insert([
                         'role_id' => $roleId,
                         'permission_id' => $permissionId,
                         'granted' => $granted
                     ]);
        }
    }

    /**
     * Remove permission from role
     */
    public function removePermission($roleId, $permissionId)
    {
        $db = $this->db;
        return $db->table('role_permissions')
                 ->where('role_id', $roleId)
                 ->where('permission_id', $permissionId)
                 ->delete();
    }

    /** Replace grants, retaining unselected denials. Return the grant count or true for an empty set. */
    public function assignPermissions($roleId, $permissions)
    {
        $wanted = array_fill_keys(array_map('intval', $permissions), 1);
        $current = $this->decisions((int) $roleId, true);
        $remove = [];
        $grant = [];
        $rows = [];
        foreach ($current as $id => $decision) {
            if ($decision === 1 && !isset($wanted[$id])) $remove[] = $id;
            if ($decision !== 1 && isset($wanted[$id])) $grant[] = $id;
        }
        foreach (array_diff_key($wanted, $current) as $id => $decision) {
            $rows[] = ['role_id' => $roleId, 'permission_id' => $id, 'granted' => $decision];
        }

        if ($remove && !$this->db->table('role_permissions')->where('role_id', $roleId)
            ->whereIn('permission_id', $remove)->delete()) return false;
        if ($grant && !$this->db->table('role_permissions')->where('role_id', $roleId)
            ->whereIn('permission_id', $grant)->update(['granted' => 1])) return false;
        if ($rows && $this->db->table('role_permissions')->insertBatch($rows) !== count($rows)) return false;
        return $wanted ? count($wanted) : true;
    }

    /**
     * Get role permissions grouped by module
     */
    public function getPermissionsGrouped($roleId)
    {
        $db = $this->db;
        $permissions = $db->table('role_permissions rp')
                         ->select('p.*, rp.granted')
                         ->join('permissions p', 'p.id = rp.permission_id')
                         ->where('rp.role_id', $roleId)
                         ->where('rp.granted', 1)
                         ->orderBy('p.module', 'ASC')
                         ->orderBy('p.sort_order', 'ASC')
                         ->get()
                         ->getResultArray();

        $grouped = [];
        foreach ($permissions as $permission) {
            $grouped[$permission['module']][] = $permission;
        }

        return $grouped;
    }

    /**
     * Check if role has permission
     */
    public function hasPermission($roleId, $module, $action)
    {
        $db = $this->db;
        $result = $db->table('role_permissions rp')
                    ->select('rp.granted')
                    ->join('permissions p', 'p.id = rp.permission_id')
                    ->where('rp.role_id', $roleId)
                    ->where('p.module', $module)
                    ->where('p.action', $action)
                    ->where('rp.granted', 1)
                    ->get()
                    ->getRow();

        return $result ? true : false;
    }

    /** Discovery ignores unavailable duties. Deletion still checks every link. */
    public function extraRoleIds(array $roles, ?array $grants = null): array
    {
        if (!$roles) return [];
        $grants ??= $this->db->table('role_permissions rp')->join('permissions p', 'p.id=rp.permission_id')
            ->select('rp.role_id, rp.granted, p.module, p.action')->where('rp.granted', 1)
            ->whereIn('rp.role_id', array_column($roles, 'id'))->get()->getResultArray();
        $raw = $eligible = [];
        foreach ($grants as $row) {
            if ((int)$row['granted'] === 1 && isset($row['module'])) {
                $raw[$row['role_id']][$row['module']][$row['action']] = true;
            }
        }
        foreach ($roles as $role) {
            if (PermissionService::supplementary($role, $raw[$role['id']] ?? [])) $eligible[] = (int)$role['id'];
        }
        return $eligible;
    }

    /** Match a clinic assignment without multiplying users in counts or paged lists. */
    public function assignmentCondition(string $alias, int $role, int $clinic): string
    {
        if (!in_array($alias, ['m','cu','clinic_users'], true)) throw new \InvalidArgumentException('Unknown membership alias.');
        $row = $this->findReadableRole($role, $clinic);
        if (!$row) return '1=0';
        $primary = "$alias.role_id = $role";
        if (!$this->db->tableExists('clinic_membership_roles')) return $primary;
        if (!$this->extraRoleIds([$row])) return $primary;
        $links = $this->db->prefixTable('clinic_membership_roles');
        $roles = $this->db->prefixTable('roles');
        $users = $this->db->prefixTable('users');
        return "($primary OR EXISTS (SELECT 1 FROM $links x JOIN $roles xr ON xr.id=x.role_id
            WHERE x.membership_id=$alias.id AND $alias.status='active' AND x.role_id=$role AND xr.is_active=1 AND xr.slug <> 'super_admin'
            AND EXISTS (SELECT 1 FROM $users account WHERE account.id=$alias.user_id AND account.active=1)
            AND EXISTS (SELECT 1 FROM $roles pr WHERE pr.id=$alias.role_id AND pr.is_active=1 AND pr.slug <> 'super_admin'
                AND (pr.clinic_id IS NULL OR pr.clinic_id=$alias.clinic_id))
            AND (xr.clinic_id IS NULL OR xr.clinic_id=$alias.clinic_id)))";
    }

    private function assignmentTables(): array
    {
        $tables = ['clinic_users', 'user_roles'];
        if ($this->db->tableExists('clinic_membership_roles')) $tables[] = 'clinic_membership_roles';
        return $tables;
    }

    /**
     * Get users assigned to role (scoped to clinic if provided)
     */
    public function getUsers($roleId, $clinicId = null)
    {
        if ($clinicId !== null) {
            if ((int) $clinicId <= 0) {
                return [];
            }
            return $this->db->table('clinic_users cu')
                ->select('u.*, cu.created_at AS assigned_at, cu.status AS membership_status')
                ->join('users u', 'u.id = cu.user_id')
                ->where('cu.clinic_id', $clinicId)->where($this->assignmentCondition('cu', (int)$roleId, (int)$clinicId), null, false)
                ->where('cu.status', 'active')->get()->getResultArray();
        }
        return $this->db->table('user_roles ur')
            ->select('u.*, ur.assigned_at, ur.expires_at, ur.is_active')
            ->join('users u', 'u.id = ur.user_id')->where('ur.role_id', $roleId)
            ->where('ur.is_active', 1)->get()->getResultArray();
    }

    /** Add only canonical system roles inside an existing search group. */
    public static function includeLocalizedNames(\CodeIgniter\Database\BaseBuilder $query, string $term, string $prefix = ''): void
    {
        $matches = RoleLabels::matchingDefaults($term);
        if (!$matches) return;
        $column = PersonNameSearch::normalizedColumn($query, $prefix.'name');
        $exact = $query->db()->DBDriver === 'SQLite3' ? "LOWER($column)" : "BINARY LOWER($column)";
        foreach ($matches as $slug=>$name) {
            $query->orGroupStart()->where($prefix.'clinic_id', null)->where($prefix.'is_system', 1)
                ->where($prefix.'slug', $slug)
                ->where($exact.' = '.$query->db()->escape(strtolower($name)), null, false)
                ->groupEnd();
        }
    }

    /** Only count assignments and grants for this authorized page. */
    public function directory(?int $clinic, bool $platform, array $filters = [], int $page = 1): array
    {
        if ($platform ? $clinic !== null : $clinic <= 0) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }
        $query = $this->db->table('roles');
        if ($platform) {
            $query->where('clinic_id', null);
        } else {
            $query->groupStart()->where('clinic_id', null)->orWhere('clinic_id', $clinic)->groupEnd()
                ->where('slug !=', 'super_admin');
        }
        $search = PersonNameSearch::normalize($filters['search'] ?? '');
        if ($search !== '') {
            // The builder binds the value and supplies ESCAPE. Treat the typed query as literal text.
            $term = $search;
            $escape = $this->db->likeEscapeChar;
            $search = strtr($search, [$escape => $escape . $escape, '%' => $escape . '%', '_' => $escape . '_']);
            $query->groupStart()->like('name', $search)->orLike('slug', $search)
                ->orLike('description', $search);
            self::includeLocalizedNames($query, $term);
            $query->groupEnd();
        }
        if (in_array($filters['status'] ?? '', ['active', 'inactive'], true)) {
            $query->where('is_active', $filters['status'] === 'active' ? 1 : 0);
        }
        $size = 100;
        $total = $query->countAllResults(false);
        $pages = max(1, (int) ceil($total / $size));
        $page = min($pages, max(1, $page));
        $roles = $total ? $query->orderBy('name')->orderBy('id')->get($size, ($page - 1) * $size)->getResultArray() : [];
        $rows = $roles ? $this->directoryCounts($roles, $clinic, $platform) : [];
        return compact('rows', 'total', 'page', 'pages');
    }

    /** Same active assignments as the clinic directory, including eligible extra duties. */
    public function clinicAssignmentCount(array $role, int $clinic): ?int
    {
        if ($clinic < 1 || (int) ($role['clinic_id'] ?? 0) !== $clinic) return null;
        return $this->directoryCounts([$role], $clinic, false)[0]['user_count'] ?? null;
    }

    private function directoryCounts(array $roles, ?int $clinic, bool $platform): array
    {
        $ids = array_column($roles, 'id');
        try {
            $members = $platform
                ? $this->db->table('user_roles')->where('is_active', 1)
                : $this->db->table('clinic_users')->where('clinic_id', $clinic)->where('status', 'active');
            $assigned = $members->select('role_id, COUNT(*) AS n', false)->whereIn('role_id', $ids)
                ->groupBy('role_id')->get()->getResultArray();
            $multi = !$platform && $this->db->tableExists('clinic_membership_roles');
            $grants = $this->db->table('role_permissions rp')->join('permissions p', 'p.id = rp.permission_id', 'left')
                ->select('rp.role_id, rp.permission_id, rp.granted, p.id AS permission_exists'.($multi ? ', p.module, p.action' : ''))->whereIn('rp.role_id', $ids)
                ->get()->getResultArray();
            $users = array_column($assigned, 'n', 'role_id');
            $eligible = $multi ? $this->extraRoleIds($roles, $grants) : [];
            if ($eligible) {
                $extra = $this->db->table('clinic_membership_roles x')->join('clinic_users m','m.id = x.membership_id')
                    ->join('users account', 'account.id=m.user_id')->where('account.active',1)
                    ->join('roles pr', 'pr.id=m.role_id')->where('pr.is_active',1)->where('pr.slug !=','super_admin')
                    ->where('(pr.clinic_id IS NULL OR pr.clinic_id=m.clinic_id)', null, false)
                    ->select('x.role_id, COUNT(*) AS n', false)->whereIn('x.role_id', $eligible)
                    ->where(['m.clinic_id'=>$clinic,'m.status'=>'active'])->where('m.role_id <> x.role_id', null, false)
                    ->groupBy('x.role_id')->get()->getResultArray();
                foreach ($extra as $row) $users[$row['role_id']] = ($users[$row['role_id']] ?? 0) + $row['n'];
            }
            $permissions = $visible = [];
            foreach ($grants as $grant) {
                $id = (int) $grant['role_id'];
                $permissions[$id][$grant['permission_id']] = (int) $grant['granted'];
                if ((int) $grant['granted'] === 1 && $grant['permission_exists'] !== null) {
                    $visible[$id] = ($visible[$id] ?? 0) + 1;
                }
            }
        } catch (\Throwable $error) {
            // Missing counts cannot be presented as an unused role with no access.
            log_message('error', 'ROLE_DIRECTORY_COUNTS_UNAVAILABLE');
            return $roles;
        }
        // The visible count is active and local. Deletion also requires no historical references.
        $eligible = [];
        foreach ($roles as $offset => $role) {
            $id = (int) $role['id'];
            $roles[$offset]['user_count'] = (int) ($users[$id] ?? 0);
            $roles[$offset]['permission_count'] = $visible[$id] ?? 0;
            $roles[$offset]['revision'] = self::revision($role, $permissions[$id] ?? []);
            $owner = $platform ? $role['clinic_id'] === null : (int) $role['clinic_id'] === $clinic;
            if ($owner && empty($role['is_system']) && $role['slug'] !== 'super_admin' && empty($users[$id])) {
                $eligible[$id] = true;
            }
        }
        try {
            foreach ($this->assignmentTables() as $table) {
                if (!$eligible) break;
                $references = $this->db->table($table)->select('role_id')->distinct()
                    ->whereIn('role_id', array_keys($eligible))->get()->getResultArray();
                foreach ($references as $reference) unset($eligible[$reference['role_id']]);
            }
        } catch (\Throwable) {
            $eligible = [];
            log_message('error', 'ROLE_DIRECTORY_REFERENCES_UNAVAILABLE');
        }
        foreach ($roles as $offset => $role) $roles[$offset]['can_delete'] = isset($eligible[$role['id']]);
        return $roles;
    }

    public function getUserCount($roleId, $clinicId = null)
    {
        if ($clinicId !== null) {
            if ((int) $clinicId <= 0) {
                return 0;
            }
            return $this->db->table('clinic_users cu')->where('clinic_id', $clinicId)
                ->where($this->assignmentCondition('cu', (int)$roleId, (int)$clinicId), null, false)->where('status', 'active')->countAllResults();
        }
        return $this->db->table('user_roles')->where('role_id', $roleId)
            ->where('is_active', 1)->countAllResults();
    }

    /** Lock the same clinic/role rows used by ClinicMembershipService. */
    protected function lockDeletionRole($id, $clinicId)
    {
        // Unsupported engines fail closed; SQLite tests override this lock seam explicitly.
        if ($this->db->DBDriver !== 'MySQLi') {
            throw new \RuntimeException('Role deletion requires MySQL row locks.');
        }
        if ($clinicId !== null) {
            $clinic = $this->db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinicId])->getRowArray();
            if (!$clinic) {
                return null;
            }
        }
        return $this->db->query('SELECT * FROM roles WHERE id = ? FOR UPDATE', [$id])->getRowArray();
    }

    /** Refuse every membership or legacy assignment reference, including inactive history. */
    public function deleteRole($id, string $revision)
    {
        if ($this->db->transDepth !== 0) {
            return false;
        }
        $role = $this->find($id);
        if (!$role) {
            return false;
        }
        try {
            if (!$this->db->transBegin()) {
                return false;
            }
            $locked = $this->lockDeletionRole($id, $role['clinic_id']);
            if (!$locked || $locked['clinic_id'] !== $role['clinic_id']
                || $locked['slug'] === 'super_admin' || (int) $locked['is_system'] === 1) {
                $this->db->transRollback();
                return false;
            }
            $this->verifyGrants($locked, $revision);
            // Never wait for a membership writer that may itself need this role.
            // Shared current reads protect even empty reference ranges until deletion.
            $suffix = $this->db->DBDriver === 'MySQLi' ? ' LOCK IN SHARE MODE NOWAIT' : '';
            foreach ($this->assignmentTables() as $table) {
                if ($this->db->query('SELECT id FROM ' . $table . ' WHERE role_id = ?' . $suffix, [$id])->getRowArray()) {
                    $this->db->transRollback();
                    return false;
                }
            }
            if (!$this->delete($id) || !$this->db->transStatus() || !$this->db->transCommit()) {
                if ($this->db->transDepth > 0) {
                    $this->db->transRollback();
                }
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            if ($this->db->transDepth > 0) {
                $this->db->transRollback();
            }
            if ($e instanceof RecordChanged) throw $e;
            return false;
        }
    }

    /** Serialize local names on the clinic row. Global names use the existing platform lock. */
    private function withRoleWrite(?int $clinicId, string $targetSlug, callable $write)
    {
        if ($clinicId === null) return $this->withGlobalRole($targetSlug, $write);
        $db = $this->db;
        if ($clinicId < 1 || $db->DBDriver !== 'MySQLi' || $db->transDepth !== 0 || !$db->transBegin()) {
            return false;
        }
        try {
            $clinic = $db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinicId])->getRowArray();
            $result = $clinic ? $write(null) : false;
            if (!$result || !$db->transStatus() || !$db->transCommit()) {
                if ($db->transDepth > 0) $db->transRollback();
                return false;
            }
            return $result;
        } catch (\Throwable $e) {
            if ($db->transDepth > 0) $db->transRollback();
            throw $e;
        }
    }

    private function canWriteIdentity(array $data, ?int $clinic, ?array $current): bool
    {
        $changed = array_diff_assoc(array_intersect_key($data, ['name'=>true, 'slug'=>true]), $current ?? []);
        if (!$changed) return true;

        // A platform rename exclusively locks its role before checking clinic identities.
        // Keep that role stable through a local create or rename, before the first snapshot read.
        if ($clinic !== null && !$this->db->query(
            "SELECT id FROM roles WHERE clinic_id IS NULL AND (is_system = 1 OR slug = 'super_admin') LOCK IN SHARE MODE"
        )) return false;
        return !$this->identityErrors($changed, $clinic, $current['id'] ?? null);
    }

    public function createWithPermissions($roleData, $permissions = [])
    {
        $clinic = $roleData['clinic_id'];
        return $this->withRoleWrite($clinic, $roleData['slug'], function ($target) use ($clinic, $roleData, $permissions) {
            if ($target || !$this->canWriteIdentity($roleData, $clinic, null)) return false;
            $id = $clinic === null ? $this->insertGlobalRole($roleData) : $this->insert($roleData);
            if (!$id || ($permissions && !$this->assignPermissions($id, $permissions))) return false;
            return $id;
        });
    }

    public function hasSupplementalAssignments(int $id, bool $lock = false): bool
    {
        if (!$this->db->tableExists('clinic_membership_roles')) return false;
        $suffix = $lock ? ' LOCK IN SHARE MODE' : '';
        return (bool)$this->db->query('SELECT id FROM clinic_membership_roles WHERE role_id=? LIMIT 1'.$suffix, [$id])->getRowArray();
    }

    public function updateWithPermissions($id, $roleData, $permissions, array $expected, string $revision, ?bool &$restricted = null, ?bool &$roster = null)
    {
        $restricted = $roster = false;
        $clinic = $expected['clinic_id'];
        $slug = $roleData['slug'] ?? $expected['slug'];
        return $this->withRoleWrite($clinic, $slug, function ($target) use ($id, $roleData, $permissions, $expected, $clinic, $revision, &$restricted, &$roster) {
            $current = $clinic === null
                ? $this->lockedGlobalRole($expected['slug'])
                : $this->db->query('SELECT * FROM roles WHERE clinic_id = ? AND id = ? FOR UPDATE', [$clinic, $id])->getRowArray();
            if (!$current || (int) $current['id'] !== (int) $id || $current['slug'] === 'super_admin'
                || ($target && (int) $target['id'] !== (int) $id)) {
                return false;
            }
            $this->verifyGrants($current, $revision);
            if (!$this->canWriteIdentity($roleData, $clinic, $current)) return false;
            if ($this->hasSupplementalAssignments((int)$id, true)) {
                $ids = $permissions ?: array_keys(array_filter($this->decisions((int)$id, true)));
                $grants = [];
                if ($ids) {
                    $rows = $this->db->query('SELECT module, action FROM permissions WHERE id IN ? ORDER BY id LOCK IN SHARE MODE',
                        [array_values($ids)])->getResultArray();
                    foreach ($rows as $row) $grants[$row['module']][$row['action']] = true;
                }
                if (!PermissionService::supplementary($roleData + $current, $grants)) {
                    $restricted = true;
                    return false;
                }
            }
            if ((new \App\Services\ClinicDutyImpact($this->db))->removesRoster($current, $roleData + $current)) {
                $roster = true;
                return false;
            }
            // Edit forms keep the current grants when no boxes are selected.
            return $this->update($id, $roleData) && (!$permissions || $this->assignPermissions($id, $permissions));
        });
    }

    public function getAllRolePermissions(): array
    {
        $db = $this->db;
        return $db->table('role_permissions')->get()->getResultArray();
    }
}
