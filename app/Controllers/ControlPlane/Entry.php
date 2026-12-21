<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Libraries\ImpersonationVisit;
use App\Services\ControlPlaneAuditService;
use App\Services\PlatformClinicPreview;

class Entry extends BaseController
{
    protected $auditService;

    public function __construct()
    {
        $this->auditService = new ControlPlaneAuditService();
    }
    /**
     * Canonical Control Plane Entry
     * GET /controlplane
     */
    public function index()
    {
        $ionAuth = new \App\Libraries\IonAuth();

        // 1. Auth Check
        if (!$ionAuth->loggedIn()) {
            return redirect()->to('/auth/login');
        }

        // 2. Super Admin Check (Fail Closed 404)
        $permissionService = service('permission');
        $userId = $ionAuth->getUserId();
        
        // Handle potential service null (defensive)
        if (!$permissionService) {
             $permissionService = new \App\Services\PermissionService();
        }

        $isSuperAdmin = $permissionService->isSuperAdmin($userId);
        if (!$isSuperAdmin) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $this->auditService->logEvent('surface_get', ['route' => '/controlplane']);
        if (session()->get('global_mode') === true) {
            return redirect()->to('/controlplane/dashboard');
        }

        $visiting = session()->get('is_impersonating') === true;
        if ($visiting && session()->get('active_clinic_id') === null) {
            return \App\Filters\AuthFilter::impersonationExitPage($this->request)
                ?? throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        // Bind older visits before any optional clinic lookup.
        $visitId = $visiting ? ImpersonationVisit::forForm() : null;
        return view('control_plane/entry', [
            'title' => lang($visiting ? 'Studio.returnControlPlane' : 'Studio.platformEnterTitle'),
            'returnFromClinic' => $visiting,
            'switchClinic' => PlatformClinicPreview::forSession($visitId),
            'localLanguageSwitch' => true,
            'hide_nav' => true
        ]);
    }
}
