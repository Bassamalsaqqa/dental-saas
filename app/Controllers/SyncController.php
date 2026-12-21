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
        if (!$this->checkPlatformAccess()) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        return view('rbac/setup', [
            'title' => lang('Studio.maintenanceTitle'),
            'comparison' => $this->comparison(),
        ]);
    }

    public function sync()
    {
        if (!$this->canChangeAccess()) {
            return $this->response->setStatusCode(403);
        }

        try {
            $result = (new PermissionSyncService())->fullSync();
            return redirect()->to('/rbac/setup')->with('success', lang('Studio.maintenanceSyncDone', [
                $result['permissions_synced'], $result['roles_synced'], $result['missing_defaults'],
            ]));
        } catch (\Exception $e) {
            log_message('error', 'PERMISSION_SYNC_FAILED');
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

        $status = $this->comparison();
        if ($status === null) {
            return $this->response->setStatusCode(500)->setJSON(['error' => lang('Studio.maintenanceFailed')]);
        }
        return $this->response->setJSON(['success' => true, 'status' => $status]);
    }

    private function comparison(): ?array
    {
        try {
            return (new PermissionSyncService())->getSyncStatus();
        } catch (\Throwable $error) {
            log_message('error', 'PERMISSION_STATUS_FAILED');
            return null;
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
            $roles = $syncService->syncRoles($missingDefaults);
            return redirect()->to('/rbac/setup')->with('success', lang('Studio.maintenanceInitDone', [$permissions, $roles, $missingDefaults]));
        } catch (\Exception $e) {
            log_message('error', 'RBAC_INITIALIZATION_FAILED');
            return redirect()->to('/rbac/setup')->with('error', lang('Studio.maintenanceWriteFailed'));
        }
    }
}
