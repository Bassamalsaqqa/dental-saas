<?php

namespace App\Controllers;

use App\Controllers\BaseController;
use App\Services\ClinicService;

class ClinicSelector extends BaseController
{
    protected $ionAuth;
    protected $clinicService;

    public function __construct()
    {
        $this->ionAuth = new \App\Libraries\IonAuth();
        $this->clinicService = new ClinicService();
    }

    /**
     * GET /clinic/select
     * Show clinic selection without changing context
     */
    public function select()
    {
        if (!$this->ionAuth->loggedIn()) {
            return redirect()->to('/auth/login');
        }

        if (session('global_mode') === true) {
            return redirect()->to('/controlplane/dashboard');
        }
        if (session('is_impersonating') === true) {
            return redirect()->to('/dashboard');
        }

        $userId = $this->ionAuth->getUserId();

        // Query memberships via Service
        $memberships = $this->clinicService->getMemberships($userId);

        $count = count($memberships);

        if ($count === 0) {
            return redirect()->to('/clinic/no-clinic');
        }

        // Render selection view
        $data = [
            'title' => lang('Studio.chooseClinic'),
            'clinics' => $memberships
        ];
        
        return view('clinic/select', $data);
    }

    /**
     * POST /clinic/select
     * Process clinic selection
     */
    public function processSelect()
    {
        if (!$this->ionAuth->loggedIn()) {
            return redirect()->to('/auth/login');
        }

        if (!$this->isSameOriginPost() || session('is_impersonating') === true || session('global_mode') === true) {
            return $this->response->setStatusCode(403);
        }
        $clinicId = $this->request->getPost('clinic_id');
        $userId = $this->ionAuth->getUserId();

        if (!is_string($clinicId) || !ctype_digit($clinicId)) {
            return redirect()->to('/clinic/select')->with('error', lang('Studio.chooseClinic'));
        }

        // Validate membership
        $membership = $this->clinicService->getMembership($userId, $clinicId);

        if (!$membership) {
            return redirect()->to('/clinic/select')->with('error', lang('Studio.chooseClinicAgain'));
        }

        $this->enterMembership($membership);
        session_write_close();

        return redirect()->to('/dashboard');
    }

    /**
     * POST /clinic/switch
     * Switch active clinic
     */
    public function switchClinic(?string $routeId = null)
    {
        if (!$this->ionAuth->loggedIn()) {
            return redirect()->to('/auth/login');
        }

        if (!$this->isSameOriginPost() || session('is_impersonating') === true || session('global_mode') === true) {
            return $this->response->setStatusCode(403);
        }
        $clinicId = $routeId ?? $this->request->getPost('clinic_id');
        if (!is_string($clinicId) || !ctype_digit($clinicId)
            || !($membership = $this->clinicService->getMembership($this->ionAuth->getUserId(), $clinicId))) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException();
        }

        $this->enterMembership($membership, true);
        return redirect()->to('/dashboard')->with('success', lang('Studio.noticeClinicSwitched'));
    }

    private function enterMembership(array $membership, bool $switch = false): void
    {
        $session = session();
        $switch = $switch || (int) $session->get('active_clinic_id') > 0;
        // Rotate only at this explicit, validated web transition. Automatic
        // context hydration and first-party API selection have their own lifecycle.
        $session->regenerate(true);
        $session->remove('user_permissions');
        $this->clinicService->setContext($membership);
        if (!$switch) {
            return;
        }
        try {
            $recorded = (new \App\Services\ActivityLogger())->logCustomActivity(
                'clinic_switch', 'clinic', (int) $membership['clinic_id'], 'clinic.switch'
            );
            if (!$recorded) {
                throw new \RuntimeException('Unable to record clinic switch.');
            }
        } catch (\Throwable $error) {
            $this->clinicService->clearContext();
            throw $error;
        }
    }

    /**
     * GET /clinic/no-clinic
     * Wall page for users with no clinics
     */
    public function noClinic()
    {
        if (!$this->ionAuth->loggedIn()) {
            return redirect()->to('/auth/login');
        }
        
        if (session('global_mode') === true || session('is_impersonating') === true) {
            return redirect()->to('/controlplane');
        }
        return view('clinic/no_clinic', ['title' => lang('Studio.noClinicTitle')]);
    }
}
