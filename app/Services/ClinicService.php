<?php

namespace App\Services;

use App\Models\ClinicUserModel;

class ClinicService
{
    protected $clinicUserModel;
    protected $session;

    public function __construct()
    {
        $this->clinicUserModel = new ClinicUserModel();
        $this->session = service('session');
    }

    /**
     * Get active memberships for a user
     */
    public function getMemberships($userId)
    {
        return $this->clinicUserModel->getMemberships($userId);
    }

    /**
     * Get lightweight list of clinics for switcher
     */
    public function getUserClinics($userId)
    {
        $memberships = $this->getMemberships($userId);
        $list = [];
        foreach ($memberships as $m) {
            $list[] = [
                'id'   => $m['clinic_id'],
                'name' => $m['clinic_name']
            ];
        }
        return $list;
    }

    /**
     * Get specific membership
     */
    public function getMembership($userId, $clinicId)
    {
        return $this->clinicUserModel->getMembership($userId, $clinicId);
    }

    /**
     * Set Tenant Context Session
     */
    public function setContext(array $membership)
    {
        // Clear old context
        $this->clearContext();

        // Re-selecting the same membership must not revive an earlier Studio review.
        $this->session->set('clinic_visit_id', bin2hex(random_bytes(16)));
        $this->session->set('active_clinic_id', $membership['clinic_id']);
        $this->session->set('active_clinic_role_id', $membership['role_id']);
        $this->session->set('active_clinic_membership_id', $membership['id']); // Recommendation #3
        
        // Regenerate ID for security
        // $this->session->regenerate(); // Commented out to prevent session race conditions causing login loops
    }

    /**
     * Clear Tenant Context Session
     */
    public function clearContext()
    {
        $this->session->remove([
            'active_clinic_id', 
            'active_clinic_role_id',
            'active_clinic_membership_id',
            'clinic_visit_id'
        ]);
        $this->session->set('global_mode', false);
    }
}
