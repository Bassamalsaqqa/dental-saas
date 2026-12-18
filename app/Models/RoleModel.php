<?php

namespace App\Models;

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
        'name' => 'required|max_length[100]|is_unique[roles.name,id,{id}]',
        'slug' => 'required|max_length[100]|is_unique[roles.slug,id,{id}]',
        'description' => 'permit_empty',
        'is_active' => 'permit_empty|in_list[0,1]',
        'is_system' => 'permit_empty|in_list[0,1]',
        'is_medical' => 'permit_empty|in_list[0,1]',
        'created_by' => 'required|integer',
        'clinic_id' => 'permit_empty|is_natural'
    ];

    protected $validationMessages = [
        'name' => [
            'required' => 'Role name is required',
            'max_length' => 'Role name cannot exceed 100 characters',
            'is_unique' => 'Role name already exists'
        ],
        'slug' => [
            'required' => 'Role slug is required',
            'max_length' => 'Role slug cannot exceed 100 characters',
            'is_unique' => 'Role slug already exists'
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

    /**
     * Check if a slug already exists within the same clinic scope
     */
    public function slugExists($slug, $clinicId, $ignoreId = null)
    {
        $builder = $this->builder()->where('slug', $slug);

        if ($clinicId === null) {
            $builder->where('clinic_id', null);
        } else {
            $builder->where('clinic_id', $clinicId);
        }

        if ($ignoreId) {
            $builder->where('id !=', $ignoreId);
        }

        return $builder->countAllResults() > 0;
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

        $db = $this->db;
        $permissions = $db->table('role_permissions rp')
                         ->select('p.*, rp.granted')
                         ->join('permissions p', 'p.id = rp.permission_id')
                         ->where('rp.role_id', $roleId)
                         ->where('rp.granted', 1)
                         ->get()
                         ->getResultArray();

        $role['permissions'] = $permissions;
        return $role;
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

    /**
     * Assign multiple permissions to role
     */
    public function assignPermissions($roleId, $permissions)
    {
        $db = $this->db;
        
        // Remove all existing permissions
        $db->table('role_permissions')
           ->where('role_id', $roleId)
           ->delete();

        // Insert new permissions
        if (!empty($permissions)) {
            $data = [];
            foreach ($permissions as $permissionId) {
                $data[] = [
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'granted' => 1
                ];
            }
            
            if (!empty($data)) {
                return $db->table('role_permissions')->insertBatch($data);
            }
        }
        
        return true;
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
                ->where('cu.clinic_id', $clinicId)->where('cu.role_id', $roleId)
                ->where('cu.status', 'active')->get()->getResultArray();
        }
        return $this->db->table('user_roles ur')
            ->select('u.*, ur.assigned_at, ur.expires_at, ur.is_active')
            ->join('users u', 'u.id = ur.user_id')->where('ur.role_id', $roleId)
            ->where('ur.is_active', 1)->get()->getResultArray();
    }

    public function getUserCount($roleId, $clinicId = null)
    {
        if ($clinicId !== null) {
            if ((int) $clinicId <= 0) {
                return 0;
            }
            return $this->db->table('clinic_users')->where('clinic_id', $clinicId)
                ->where('role_id', $roleId)->where('status', 'active')->countAllResults();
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
    public function deleteRole($id)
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
            // Locking reads see the latest committed references after the role lock is acquired.
            $suffix = $this->db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';
            foreach (['clinic_users', 'user_roles'] as $table) {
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
            return false;
        }
    }

    /**
     * Create role with permissions
     */
    public function createWithPermissions($roleData, $permissions = [])
    {
        if ($roleData['clinic_id'] === null) {
            return $this->withGlobalRole($roleData['slug'], function ($existing) use ($roleData, $permissions) {
                if ($existing) {
                    return false;
                }
                $id = $this->insertGlobalRole($roleData);
                if (!$id || ($permissions && !$this->assignPermissions($id, $permissions))) {
                    return false;
                }
                return $id;
            });
        }

        $this->db->transStart();

        // Create role
        $roleId = $this->insert($roleData);

        if ($roleId && !empty($permissions)) {
            // Assign permissions
            $this->assignPermissions($roleId, $permissions);
        }

        $this->db->transComplete();

        return $this->db->transStatus() ? $roleId : false;
    }

    /**
     * Update role with permissions
     */
    public function updateWithPermissions($id, $roleData, $permissions, array $expected)
    {
        if ($expected['clinic_id'] === null) {
            return $this->withGlobalRole($roleData['slug'], function ($target) use ($id, $roleData, $permissions, $expected) {
                $current = $this->lockedGlobalRole($expected['slug']);
                if (!$current || (int) $current['id'] !== (int) $id || $current['slug'] === 'super_admin'
                    || ($target && (int) $target['id'] !== (int) $id)) {
                    return false;
                }
                try {
                    $this->skipValidation(true);
                    return $this->update($id, $roleData) && (!$permissions || $this->assignPermissions($id, $permissions));
                } finally {
                    $this->skipValidation(false);
                }
            });
        }

        $role = $this->find($id);
        
        if (!$role || $role['clinic_id'] !== $expected['clinic_id']) {
            return false;
        }

        // Cannot update Super Admin role
        if ($role['slug'] === 'super_admin') {
            return false;
        }

        $this->db->transStart();

        // Update role (disable validation for updates)
        $this->skipValidation(true);
        $this->update($id, $roleData);
        $this->skipValidation(false);

        // Update permissions
        if (!empty($permissions)) {
            $this->assignPermissions($id, $permissions);
        }

        $this->db->transComplete();

        return $this->db->transStatus();
    }

    /**
     * Return all role-permission assignments for debug/inspection.
     */
    public function getAllRolePermissions(): array
    {
        $db = $this->db;
        return $db->table('role_permissions')->get()->getResultArray();
    }
}
