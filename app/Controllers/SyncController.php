<?php

namespace App\Controllers;

use App\Services\PermissionSyncService;

class SyncController extends BaseController
{
    private function checkPlatformAccess(): bool
    {
        if (!$this->isLoggedIn()) {
            return false;
        }

        $user = $this->getCurrentUser();
        if (!$user) {
            return false;
        }

        $this->initPermissionService();
        if (!$this->permissionService || !$this->permissionService->isSuperAdmin($user->id)) {
            return false;
        }

        return session()->get('global_mode') === true;
    }

    private function canChangeAccess(): bool
    {
        // Browser context checks supplement the global CSRF filter.
        $origin = $this->request->getHeaderLine('Origin');
        $site = $this->request->getHeaderLine('Sec-Fetch-Site');
        $uri = $this->request->getUri();

        return $this->request->is('post')
            && ($site === '' || $site === 'same-origin')
            && ($origin === '' || $origin === $uri->getScheme() . '://' . $uri->getAuthority())
            && $this->checkPlatformAccess();
    }

    public function setup()
    {
        return view('rbac/setup');
    }

    public function sync()
    {
        if (!$this->canChangeAccess()) {
            return $this->response->setStatusCode(403);
        }

        try {
            $result = (new PermissionSyncService())->fullSync();
            return redirect()->to('/rbac/setup')->with('success', lang('Studio.maintenanceSyncDone', [
                $result['permissions_synced'], $result['roles_synced'],
            ]));
        } catch (\Exception $e) {
            log_message('error', 'Permission sync failed: ' . $e->getMessage());
            return redirect()->to('/rbac/setup')->with('error', lang('Studio.maintenanceWriteFailed'));
        }
    }

    /**
     * Get sync status
     */
    public function status()
    {
        if (!$this->checkPlatformAccess()) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'Permission denied']);
        }

        try {
            $syncService = new PermissionSyncService();
            $status = $syncService->getSyncStatus();

            return $this->response->setJSON([
                'success' => true,
                'status' => $status
            ]);
            
        } catch (\Exception $e) {
            log_message('error', 'Permission status failed: ' . $e->getMessage());
            return $this->response->setStatusCode(500)->setJSON([
                'error' => lang('Studio.maintenanceFailed')
            ]);
        }
    }

    /**
     * Initialize RBAC system (first time setup)
     */
    public function init()
    {
        if (!$this->canChangeAccess()) {
            return $this->response->setStatusCode(403);
        }

        try {
            $syncService = new PermissionSyncService();
            $permissions = $syncService->syncPermissions();
            $roles = $syncService->syncRoles();
            return redirect()->to('/rbac/setup')->with('success', lang('Studio.maintenanceInitDone', [$permissions, $roles]));
        } catch (\Exception $e) {
            log_message('error', 'RBAC initialization failed: ' . $e->getMessage());
            return redirect()->to('/rbac/setup')->with('error', lang('Studio.maintenanceWriteFailed'));
        }
    }
}
