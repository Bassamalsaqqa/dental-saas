<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Tenant Filter
 * 
 * Enforces tenant context for Tenant Plane routes.
 * 
 * S2 Implementation:
 * - Checks active_clinic_id
 * - Redirects to /clinic/select if missing (HTML)
 * - Returns 403 JSON if missing (API)
 * - Validates membership against DB
 * - Enforces role_id truth from DB
 */
class TenantFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $session = service('session');
        $path = $request->getUri()->getPath();
        $pathOnly = trim($path, '/');
        $isControlPlane = str_starts_with($pathOnly, 'controlplane');

        $isApi = strpos($path, '/api/') !== false 
            || str_starts_with($path, 'api/') 
            || ($request->hasHeader('Accept') && str_contains($request->getHeaderLine('Accept'), 'application/json'));

        // CP-03: Airlock routing - requests in global_mode fail-closed for ALL tenant resources
        if ($session->get('global_mode') === true) {
            if ($isControlPlane) {
                return null;
            }

            $isApiOrAjax = $request->isAJAX() || $isApi;
            if ($isApiOrAjax) {
                return service('response')->setStatusCode(403)->setJSON([
                    'error' => [
                        'code' => 'forbidden',
                        'message' => 'Global mode cannot access tenant resources.',
                    ],
                ]);
            }

            // UX: Redirect common tenant routes to their control plane equivalents if available
            if ($pathOnly === 'roles') {
                return redirect()->to('/controlplane/roles');
            }

            if ($pathOnly === '') {
                return redirect()->to('/controlplane/dashboard');
            }
            $userId = (int) ($session->get('user_id') ?? 0);
            $canRecoverGlobal = false;
            if ($userId > 0) {
                try {
                    $permissionService = service('permission') ?? new \App\Services\PermissionService();
                    $canRecoverGlobal = $permissionService->isSuperAdmin($userId);
                } catch (\Throwable) {
                    $canRecoverGlobal = false;
                }
            }
            if ($canRecoverGlobal) {
                $this->applyStatusLocale($request, 'cp_ui_locale');
                return service('response')->setStatusCode(404)->noCache()->setBody(view('errors/html/studio_status', [
                    'statusPageCode' => 404,
                    'statusContextReason' => 'global_mode_active',
                    'statusRequestMethod' => strtoupper($request->getMethod()),
                ], ['saveData' => false]));
            }
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $activeClinicId = $session->get('active_clinic_id');

        // 1. Missing Context
        if (!$activeClinicId || (int) $activeClinicId <= 0) {
            // Detect API/AJAX
            if ($request->isAJAX() || $isApi) {
                 return service('response')->setStatusCode(422)->setJSON([
                     'error' => [
                         'code' => 'tenant_context_missing',
                         'message' => 'Tenant context required.'
                     ]
                 ]);
            }
            return redirect()->to('/clinic/select');
        }

        $activeClinicId = (int) $activeClinicId;

        // 2. Validate Membership
        $db = \Config\Database::connect();
        // Use IonAuth strictly for user ID
        $ionAuth = new \App\Libraries\IonAuth();
        $userId = $ionAuth->getUserId();

        if (!$userId) {
            if ($request->isAJAX() || $isApi) {
                return service('response')->setStatusCode(401)->setJSON([
                    'error' => [
                        'code' => 'unauthenticated',
                        'message' => 'Authentication required.'
                    ]
                ]);
            }
             return redirect()->to('/auth/login');
        }

        $userId = (int) $userId;

        // Validate active global user
        $userRow = $db->table('users')->where('id', $userId)->where('active', 1)->get()->getRowArray();
        if (!$userRow) {
            $session->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
            if ($request->isAJAX() || $isApi) {
                return service('response')->setStatusCode(401)->setJSON([
                    'error' => [
                        'code' => 'unauthenticated',
                        'message' => 'User account is inactive or disabled.'
                    ]
                ]);
            }
            return redirect()->to('/auth/login');
        }

        // Validate active clinic
        $clinicRow = $db->table('clinics')->where('id', $activeClinicId)->where('status', 'active')->get()->getRowArray();
        if (!$clinicRow) {
            $exit = AuthFilter::impersonationExitPage($request);
            $session->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);
            if ($request->isAJAX() || $isApi) {
                return service('response')->setStatusCode(403)->setJSON([
                    'error' => [
                        'code' => 'tenant_context_forbidden',
                        'message' => 'Clinic is suspended or inactive.'
                    ]
                ]);
            }
            return $exit ?? redirect()->to('/clinic/select');
        }

        $permissionService = service('permission');
        if (!$permissionService) {
            $permissionService = new \App\Services\PermissionService();
        }

        $visiting = $session->get('is_impersonating') === true;
        $verified = $visiting && $session->get('global_mode') === false
            && (int) $session->get('impersonated_clinic_id') === $activeClinicId
            && $permissionService->isSuperAdmin($userId);
        // Upgrade an existing authorized visit on navigation only. Never mint a visit for a write.
        if ($verified && $session->get('impersonation_visit') === null && !$isApi && !$request->isAJAX()
            && strtoupper($request->getMethod()) === 'GET') {
            \App\Libraries\ImpersonationVisit::forForm();
        }
        if (\App\Libraries\StudioContext::stale($request)
            || ($visiting && !$verified && strtoupper($request->getMethod()) !== 'GET')
            || ($verified && !\App\Libraries\ImpersonationVisit::allowsClinicWork(true))) {
            // An expired visit must not reveal whether a payout review exists.
            if ($visiting && in_array(service('router')->methodName(), ['validatePayoutReviewScope', 'payoutReview'], true)) {
                return service('response')->noCache()->setStatusCode(404)->setJSON(['success' => false]);
            }
            if ($request->isAJAX() || $isApi) {
                return service('response')->setStatusCode(403)->setJSON([
                    'error' => ['code' => 'tenant_context_changed', 'message' => lang('Studio.contextChanged')],
                ]);
            }
            $this->applyStatusLocale($request, $session->get('is_impersonating') ? 'cp_ui_locale' : 'ui_locale');
            return service('response')->setStatusCode(403)->noCache()->setBody(view('errors/html/studio_status', [
                'statusPageCode' => 403,
                'statusContextReason' => 'stale_context',
                'statusRequestMethod' => strtoupper($request->getMethod()),
            ], ['saveData' => false]));
        }

        if ($verified) {
            $session->remove('active_clinic_role_id');
            log_message('info', 'Impersonation bypass for user_id={userId} clinic_id={clinicId}', [
                'userId' => $userId,
                'clinicId' => $activeClinicId,
            ]);
            return null;
        }

        // 3. Ordinary Membership Context - Canonical PermissionService verification
        $tenantRoleId = $permissionService->getTenantRoleId($userId, $activeClinicId);
        if ($tenantRoleId === null) {
            $session->remove(['active_clinic_id', 'active_clinic_role_id', 'active_clinic_membership_id']);

            if ($request->isAJAX() || $isApi) {
                return service('response')->setStatusCode(403)->setJSON([
                    'error' => [
                        'code' => 'tenant_context_forbidden',
                        'message' => 'Access denied to this clinic.'
                    ]
                ]);
            }

            // HTML fallback
            $this->applyStatusLocale($request, 'ui_locale');
            $session->setFlashdata('error', lang('Studio.chooseClinicAgain'));
            return redirect()->to('/clinic/select');
        }

        // 4. Enforce Role Consistency
        // We trust canonical tenant role ID over session
        if ($session->get('active_clinic_role_id') !== $tenantRoleId) {
            $session->set('active_clinic_role_id', $tenantRoleId);
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Do nothing
    }

    private function applyStatusLocale(RequestInterface $request, string $sessionKey): void
    {
        try {
            $resolver = service('localeResolver');
            $app = config('App');
            if (!$resolver || !$app) {
                return;
            }
            $locale = $resolver->resolve($request, [
                'supported' => $app->supportedLocales,
                'session_key' => $sessionKey,
                'default' => $app->defaultLocale,
            ]);
            $resolver->apply($request, $locale);
        } catch (\Throwable) {
            // Keep default request locale on error-page fallback.
        }
    }
}
