<?php

namespace App\Controllers;

use App\Controllers\BaseController;
use App\Libraries\StudioContext;
use App\Services\ControlPlaneAuditService;
use App\Services\ControlPlaneSubscriptionService;

class ControlPlane extends BaseController
{
    private const RETURN_CONTEXT = [
        'controlplane_return_clinic_id',
        'controlplane_return_clinic_role_id',
        'controlplane_return_membership_id',
    ];

    protected $permissionService;
    protected $ionAuth;
    protected $auditService;
    protected $clinicService;

    public function __construct()
    {
        $this->permissionService = service('permission');
        $this->ionAuth = new \App\Libraries\IonAuth();
        $this->auditService = new ControlPlaneAuditService();
        $this->clinicService = new \App\Services\ClinicService();
    }

    /**
     * Enter Control Plane (Global Mode)
     * POST /controlplane/enter
     */
    public function enter()
    {
        if (!$this->ionAuth->loggedIn()) {
            return redirect()->to('/auth/login');
        }

        $userId = $this->ionAuth->getUserId();

        // Strict Super Admin Check (genuine platform super_admin)
        $isSuperAdmin = $this->permissionService && $this->permissionService->isSuperAdmin($userId);
        if (!$isSuperAdmin) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        // A stale airlock form must never turn an impersonated clinic into the return clinic.
        if (session()->get('global_mode') === true || session()->get('is_impersonating') === true
            || (int) session()->get('impersonated_clinic_id') > 0) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!StudioContext::matchesSubmission($this->request)) {
            return redirect()->to('/controlplane')->with('platformSwitchChanged', true);
        }

        $activeClinicId = ControlPlaneSubscriptionService::positiveId(session()->get('active_clinic_id'));
        if ($activeClinicId) {
            session()->set('controlplane_return_clinic_id', $activeClinicId);
            session()->set('controlplane_return_clinic_role_id', session()->get('active_clinic_role_id'));
            session()->set('controlplane_return_membership_id', session()->get('active_clinic_membership_id'));
        } else {
            session()->remove(self::RETURN_CONTEXT);
        }

        // Set Global Mode
        session()->set('global_mode', true);
        
        // Clear Tenant Context
        session()->remove([
            'active_clinic_id',
            'active_clinic_role_id',
            'active_clinic_membership_id',
            'impersonated_clinic_id',
            'is_impersonating',
        ]);

        // Regenerate Session ID for security
        session()->regenerate(true);

        $this->auditService->logEvent('global_enter', [
            'route' => '/controlplane/enter'
        ]);

        return redirect()->to('/controlplane/dashboard');
    }

    /**
     * Exit Control Plane
     * POST /controlplane/exit
     */
    public function exit()
    {
        if (!$this->ionAuth->loggedIn()) {
            return redirect()->to('/auth/login');
        }

        $userId = $this->ionAuth->getUserId();

        if (session()->get('global_mode') !== true || session()->get('is_impersonating') === true) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        if (!StudioContext::matchesSubmission($this->request)) {
            return redirect()->to('/controlplane/dashboard')->with('platformSwitchChanged', true);
        }

        // Disable Global Mode
        session()->set('global_mode', false);
        session()->remove('impersonated_clinic_id');
        session()->remove('is_impersonating');
        session()->remove('platform_review');

        $returnClinicId = ControlPlaneSubscriptionService::positiveId(session()->get('controlplane_return_clinic_id'));
        $returnMembership = $returnClinicId > 0
            ? $this->clinicService->getMembership($userId, $returnClinicId)
            : null;

        if ($returnMembership) {
            $this->clinicService->setContext($returnMembership);
        } else {
            $this->clinicService->clearContext();
        }

        session()->remove(self::RETURN_CONTEXT);
        
        // Regenerate Session ID
        session()->regenerate(true);

        $this->auditService->logEvent('global_exit', [
            'route' => '/controlplane/exit'
        ]);

        if ($returnMembership) {
            return redirect()->to('/dashboard');
        }

        return redirect()->to('/clinic/select');
    }

    /**
     * Exit impersonation and return to Control Plane
     * POST /controlplane/impersonation/exit
     */
    public function exitImpersonation()
    {
        if (!$this->ionAuth->loggedIn()) {
            return redirect()->to('/auth/login');
        }

        $userId = $this->ionAuth->getUserId();
        $isSuperAdmin = $this->permissionService && $this->permissionService->isSuperAdmin($userId);
        $target = (int) session()->get('impersonated_clinic_id');
        $active = session()->get('active_clinic_id');
        // Losing standing can clear the active clinic. The impersonation identity remains for exit.
        if (!$isSuperAdmin || session()->get('global_mode') !== false || session()->get('is_impersonating') !== true
            || $target <= 0 || ($active !== null && (int) $active !== $target)
            || !\App\Libraries\ImpersonationVisit::matches($this->request->getPost('impersonation_visit'))) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $visit = session('impersonation_visit');
        session()->set('global_mode', true);
        session()->remove([
            'active_clinic_id',
            'active_clinic_role_id',
            'active_clinic_membership_id',
            'impersonated_clinic_id',
            'is_impersonating',
            'impersonation_visit',
        ]);
        session()->regenerate(true);

        $this->auditService->logEvent('impersonation_end', [
            'route' => '/controlplane/impersonation/exit',
            'metadata' => ['clinic_id' => $target, 'visit_id'=>hash('sha256', $visit['id'])],
        ]);

        $return = !empty($visit['return_detail']) ? '/controlplane/clinics/'.$target : '/controlplane/dashboard';
        return redirect()->to($return)->with('success', lang('Studio.impersonationEnded'));
    }
}
