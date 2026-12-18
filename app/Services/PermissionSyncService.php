<?php

namespace App\Services;

use App\Models\PermissionModel;
use App\Models\RoleModel;
use App\Config\Permissions;

class PermissionSyncService
{
    protected $permissionModel;
    protected $roleModel;
    
    public function __construct()
    {
        $this->permissionModel = new PermissionModel();
        $this->roleModel = new RoleModel();
    }
    
    /**
     * Sync permissions from config to database
     */
    public function syncPermissions()
    {
        $count = 0;
        foreach (Permissions::getDefaultPermissions() as $module => $actions) {
            $count += $this->createMissingPermissions($module, $actions, 1);
        }
        return $count;
    }

    /**
     * Sync roles from config to database
     */
    public function syncRoles()
    {
        $configRoles = Permissions::getDefaultRoles();
        $syncedCount = 0;
        
        $medicalRoles = ['senior_doctor', 'doctor', 'dental_assistant'];

        foreach ($configRoles as $slug => $roleData) {
            // Check if role exists
            $existingRole = $this->roleModel->getBySlug($slug, null);
            
            $isMedical = in_array($slug, $medicalRoles) ? 1 : 0;

            if (!$existingRole) {
                // Create new role
                $roleId = $this->roleModel->insert([
                    'name' => $roleData['name'],
                    'slug' => $slug,
                    'description' => $roleData['description'],
                    'is_system' => 1,
                    'is_medical' => $isMedical,
                    'is_active' => 1,
                    'clinic_id' => null,
                    'created_by' => 1 // Super admin
                ]);
                
                if (!$roleId) {
                    throw new \RuntimeException("Could not create role {$slug}.");
                }
                $syncedCount++;
            } else {
                $roleId = $existingRole['id'];
                $metadata = ['is_system' => 1, 'is_medical' => $isMedical];
                $changes = array_diff_assoc($metadata, $existingRole);
                if ($changes && !$this->roleModel->update($roleId, $changes)) {
                    throw new \RuntimeException("Could not update role {$slug}.");
                }
            }

            $this->assignPermissionsToRole($roleId, $roleData['permissions']);
        }

        return $syncedCount;
    }

    protected function assignPermissionsToRole($roleId, $permissions)
    {
        if ($permissions === '*') {
            foreach ($this->permissionModel->findAll() as $permission) {
                $this->ensureDefault($roleId, $permission['id']);
            }
            return;
        }

        $ids = [];
        foreach ($permissions as $module => $actions) {
            foreach ($actions as $action) {
                $permission = $this->exactPermission($module, $action);
                if (!$permission) {
                    throw new \RuntimeException("Missing permission {$module}.{$action}.");
                }
                $ids[] = $permission['id'];
            }
        }
        foreach ($ids as $id) {
            $this->ensureDefault($roleId, $id);
        }
    }

    // SQL collation can match a different identifier. Never use its ID for a named grant.
    private function exactPermission(string $module, string $action): ?array
    {
        $row = $this->permissionModel->getByModuleAction($module, $action);
        if ($row && (($row['module'] ?? null) !== $module || ($row['action'] ?? null) !== $action)) {
            throw new \RuntimeException("Permission identifier mismatch for {$module}.{$action}.");
        }
        return $row ?: null;
    }

    private function ensureDefault(int $roleId, int $permissionId): void
    {
        if (!$this->roleModel->ensureDefaultPermission($roleId, $permissionId)) {
            throw new \RuntimeException("Could not assign permission {$permissionId} to role {$roleId}.");
        }
    }

    /**
     * Run full sync (permissions + roles)
     */
    public function fullSync()
    {
        $permissionCount = $this->syncPermissions();
        $roleCount = $this->syncRoles();
        $adminAssigned = $this->assignAdminToSuperAdmin();
        
        return [
            'permissions_synced' => $permissionCount,
            'roles_synced' => $roleCount,
            'admin_assigned' => $adminAssigned
        ];
    }

    /**
     * Assign admin user to Super Admin role
     * Note: Runtime sync must not auto-promote group1 to platform, preserving schema with admin_assigned=0.
     */
    protected function assignAdminToSuperAdmin()
    {
        return 0;
    }

    /**
     * Sync permissions for a specific module
     */
    public function syncModulePermissions($module, $permissions)
    {
        return $this->createMissingPermissions($module, $permissions, 0);
    }

    private function createMissingPermissions(string $module, array $permissions, int $system): int
    {
        $count = 0;
        foreach ($permissions as $action => $name) {
            if ($this->exactPermission($module, $action)) {
                continue;
            }
            try {
                if ($this->permissionModel->createForSync($module, $action, $name, $system)) {
                    $count++;
                    continue;
                }
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
                if ($e->getCode() !== 1062) {
                    throw $e;
                }
            }

            // Another writer may have won between the initial check and the model's check or insert.
            $row = $this->permissionModel->getByModuleAction($module, $action);
            if (($row['module'] ?? null) !== $module || ($row['action'] ?? null) !== $action) {
                throw new \RuntimeException("Could not create permission {$module}.{$action}.");
            }
        }
        return $count;
    }

    /**
     * Update role permissions
     */
    public function updateRolePermissions($roleSlug, $permissions)
    {
        $role = $this->roleModel->getBySlug($roleSlug, null);
        
        if (!$role) {
            return false;
        }

        // Convert permissions to permission IDs
        $permissionIds = [];
        
        if ($permissions === '*') {
            // All permissions
            $allPermissions = $this->permissionModel->findAll();
            $permissionIds = array_column($allPermissions, 'id');
        } else {
            // Specific permissions
            foreach ($permissions as $module => $actions) {
                foreach ($actions as $action) {
                    $permission = $this->exactPermission($module, $action);
                    if ($permission) {
                        $permissionIds[] = $permission['id'];
                    }
                }
            }
        }

        // Update role permissions
        return $this->roleModel->assignPermissions($role['id'], $permissionIds);
    }

    /**
     * Get sync status
     */
    public function getSyncStatus()
    {
        $configPermissions = Permissions::getDefaultPermissions();
        $configRoles = Permissions::getDefaultRoles();
        
        $dbPermissions = $this->permissionModel->getSystemPermissions();
        $dbRoles = $this->roleModel->getSystemRoles();
        
        $configured = [];
        foreach ($configPermissions as $module => $actions) {
            foreach (array_keys($actions) as $action) {
                $configured[] = "{$module}.{$action}";
            }
        }
        $stored = array_map(static fn ($row) => $row['module'] . '.' . $row['action'], $dbPermissions);
        $roleSlugs = array_column($dbRoles, 'slug');
        $status = [];
        foreach (['permissions' => [$configured, $stored], 'roles' => [array_keys($configRoles), $roleSlugs]] as $type => [$expected, $actual]) {
            $missing = array_values(array_diff($expected, $actual));
            $extra = array_values(array_diff($actual, $expected));
            $status["config_{$type}"] = count($expected);
            $status["db_{$type}"] = count($actual);
            $status["missing_{$type}"] = $missing;
            $status["extra_{$type}"] = $extra;
            $status["{$type}_synced"] = !$missing && !$extra && count($expected) === count($actual);
        }
        return $status;
    }
}
