<?php

namespace App\Filters;

use App\Models\ClinicSubscriptionModel;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;

class AppApiSubscription implements FilterInterface
{
    use AppApiFilterResponse;

    public function before(RequestInterface $request, $arguments = null)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return $this->error('tenant_context_missing', 'Select a clinic before continuing.', 422);
        }

        $subscriptionModel = new ClinicSubscriptionModel();
        $subscription = $subscriptionModel->withoutTenantScope()->getCurrentSubscription($clinicId);
        if ($subscription) {
            $subscription = $subscriptionModel->withoutTenantScope()->markExpiredIfNeeded($subscription);
        }

        $standing = ClinicSubscriptionModel::evaluateStanding($subscription);
        $valid = $standing['is_valid'];

        if (! $valid) {
            return $this->error('subscription_inactive', 'Subscription required or expired.', 403);
        }

        return null;
    }
}
