<?php

namespace App\Services;

use App\Models\PlanModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\PlanUsageModel;
use App\Models\PlanAuditModel;
use App\Models\PatientModel;
use App\Models\ClinicUserModel;
use App\Models\FileAttachmentModel;

class PlanGuard
{
    protected \CodeIgniter\Database\BaseConnection $db;
    protected $planModel;
    protected $subscriptionModel;
    protected $usageModel;
    protected $auditModel;
    protected $patientModel;
    protected $clinicUserModel;
    protected $fileAttachmentModel;

    const PLAN_MISSING_SUBSCRIPTION = 'PLAN_MISSING_SUBSCRIPTION';
    const PLAN_SUBSCRIPTION_INACTIVE = 'PLAN_SUBSCRIPTION_INACTIVE';
    const PLAN_FEATURE_DISABLED = 'PLAN_FEATURE_DISABLED';
    const PLAN_QUOTA_EXCEEDED = 'PLAN_QUOTA_EXCEEDED';

    public function __construct(?\CodeIgniter\Database\BaseConnection $db = null)
    {
        $this->db = $db ?? \Config\Database::connect();
        $this->planModel = new PlanModel($this->db);
        $this->subscriptionModel = new ClinicSubscriptionModel($this->db);
        $this->usageModel = new PlanUsageModel($this->db);
        $this->auditModel = new PlanAuditModel($this->db);
        $this->patientModel = new PatientModel($this->db);
        $this->clinicUserModel = new ClinicUserModel($this->db);
        $this->fileAttachmentModel = new FileAttachmentModel($this->db);
    }

    /**
     * Helper to determine if current execution is a web request.
     */
    private function isWebRequest(): bool
    {
        return is_cli() === false;
    }

    /**
     * Helper to determine if we are in API v1 scope (via RuntimeContext).
     */
    private function isApiScope(): bool
    {
        return !is_null(\App\Libraries\ApiRuntimeContext::getUserId());
    }

    /** Web routes and API entry points enforce standing in their filters. */
    private function checkJobStanding(int $clinicId, ?string $metric = null): void
    {
        if ($this->isWebRequest() || $this->isApiScope()) return;
        // Routed CLI requests can still read records and produce permission-checked exports.
        if (in_array($metric, [null, 'storage_gb', 'exports'], true)
            && \App\Filters\SubscriptionFilter::readOnly($clinicId)) return;
        $this->assertSubscriptionActive($clinicId);
    }

    private function resolveActorUserId(): int
    {
        $apiUserId = \App\Libraries\ApiRuntimeContext::getUserId();
        if ($apiUserId) {
            return $apiUserId;
        }

        if ($this->isWebRequest()) {
            $session = session();
            return (int)($session->get('user_id') ?: 0);
        }

        return 0;
    }

    /**
     * Assert that the clinic has an active subscription.
     */
    public function assertSubscriptionActive(int $clinicId)
    {
        $subModel = new ClinicSubscriptionModel($this->db);
        $sub = $subModel->withoutTenantScope()->getCurrentSubscription($clinicId);
        if ($sub) {
            $sub = $subModel->markExpiredIfNeeded($sub);
        }

        $standing = ClinicSubscriptionModel::evaluateStanding($sub);
        $isValid = $standing['is_valid'];
        $reason = $standing['reason'];

        if (!$isValid) {
            $this->audit($clinicId, 'subscription_check', self::PLAN_SUBSCRIPTION_INACTIVE, ['status' => ($sub['status'] ?? 'none'), 'reason' => $reason]);
            log_message('error', "PLAN_SUBSCRIPTION_INACTIVE: clinic_id={$clinicId} reason={$reason} status=" . ($sub['status'] ?? 'none') . " start_at=" . ($sub['start_at'] ?? 'null') . " end_at=" . ($sub['end_at'] ?? 'null'));
            
            if ($this->isApiScope()) {
                return ['allowed' => false, 'code' => 'subscription_inactive', 'message' => 'Subscription required or expired.'];
            }
            
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Subscription required.");
        }
        
        return ['allowed' => true];
    }

    /**
     * Assert that a feature is enabled in the plan.
     */
    public function assertFeature(int $clinicId, string $featureKey, array $meta = [])
    {
        // 1. Invariant: Require valid clinicId in web context
        if ($this->isWebRequest() && !$this->isApiScope() && !$clinicId) {
            $req = service('request');
            $method = $req ? $req->getMethod() : 'N/A';
            $path = $req ? $req->getUri()->getPath() : 'N/A';
            $userId = $this->resolveActorUserId() ?: 'N/A';
            log_message('error', "PLAN_GUARD_CONTEXT_MISSING: clinic_id=null method={$method} route={$path} user_id={$userId}");
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Context missing.");
        }

        $this->checkJobStanding($clinicId);
        
        $plan = $this->getClinicPlan($clinicId);
        if (!$plan && $this->isApiScope()) {
             return ['allowed' => false, 'code' => 'subscription_inactive', 'message' => 'Subscription required or expired.'];
        }

        $features = json_decode($plan['features_json'] ?? '{}', true) ?? [];

        if (!$this->checkNestedKey($features, $featureKey)) {
            $this->auditDisabledFeature($clinicId, $featureKey, $meta);
            
            if ($this->isApiScope()) {
                return ['allowed' => false, 'code' => 'feature_disabled', 'message' => 'Feature not available in current plan.', 'details' => ['feature' => $featureKey]];
            }

            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Feature not in plan.");
        }
        
        return ['allowed' => true];
    }

    /**
     * Assert quota limits (incrementing usage if passed).
     */
    public function assertQuota(int $clinicId, string $metricKey, int $delta = 1, array $meta = [])
    {
        // 1. Invariant: Require valid clinicId in web context
        if ($this->isWebRequest() && !$this->isApiScope() && !$clinicId) {
            $req = service('request');
            $method = $req ? $req->getMethod() : 'N/A';
            $path = $req ? $req->getUri()->getPath() : 'N/A';
            $userId = $this->resolveActorUserId() ?: 'N/A';
            log_message('error', "PLAN_GUARD_CONTEXT_MISSING: clinic_id=null method={$method} route={$path} user_id={$userId}");
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Context missing.");
        }

        $this->checkJobStanding($clinicId, $metricKey);
        
        $plan = $this->getClinicPlan($clinicId);
        if (!$plan && $this->isApiScope()) {
             return ['allowed' => false, 'code' => 'subscription_inactive', 'message' => 'Subscription required or expired.'];
        }

        $limits = json_decode($plan['limits_json'] ?? '{}', true) ?? [];
        
        // Canonical map
        $canonicalKey = $metricKey;
        if ($metricKey === 'patients') {
            $canonicalKey = 'patients_active_max';
        }

        $limit = $limits[$canonicalKey] ?? $limits[$metricKey] ?? 0;
        
        if ($canonicalKey === 'notifications_whatsapp') {
            $limit = self::whatsAppLimit($limit) ?? 0;
        }
        if ($limit == -1) {
            return; // Unlimited
        }

        // Live Count Quota (Snapshot) - Patients
        if ($canonicalKey === 'patients_active_max') {
             $current = $this->patientModel->countActivePatientsByClinic($clinicId);
             if ($current + $delta > $limit) {
                 $this->audit($clinicId, 'quota_check', self::PLAN_QUOTA_EXCEEDED, array_merge($meta, ['metric' => $canonicalKey, 'limit' => $limit, 'current' => $current]));
                 log_message('error', "PLAN_QUOTA_BLOCK: clinic_id={$clinicId} metric={$canonicalKey} limit={$limit} usage={$current}");
                 
                 if ($this->isApiScope()) {
                     helper('api');
                     // Note: Contract says 429 for quotas
                     return ['allowed' => false, 'code' => 'plan_quota_exceeded', 'message' => 'Plan limit reached.', 'status_code' => 429, 'details' => ['metric' => $canonicalKey, 'limit' => $limit, 'usage' => $current]];
                 }

                 throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Plan limit reached.");
             }
             return;
        }

        // Live Count Quota (Snapshot) - Users
        if ($canonicalKey === 'users_max') {
            $current = $this->clinicUserModel->countActiveByClinic($clinicId);
            if ($current + $delta > $limit) {
                $this->audit($clinicId, 'quota_check', self::PLAN_QUOTA_EXCEEDED, array_merge($meta, ['metric' => $canonicalKey, 'limit' => $limit, 'current' => $current]));
                log_message('error', "PLAN_QUOTA_BLOCK: clinic_id={$clinicId} metric={$canonicalKey} limit={$limit} usage={$current}");

                if ($this->isApiScope()) {
                    return ['allowed' => false, 'code' => 'plan_quota_exceeded', 'message' => 'Plan user limit reached.', 'status_code' => 429, 'details' => ['metric' => $canonicalKey, 'limit' => $limit, 'usage' => $current]];
                }

                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Plan user limit reached.");
            }
            return;
        }

        // Storage Quota (Snapshot)
        if ($canonicalKey === 'storage_gb') {
            $currentBytes = $this->fileAttachmentModel->getTotalSizeByClinic($clinicId);
            $limitBytes = $limit > 0 ? (int) ($limit * 1024 * 1024 * 1024) : 0;

            if ($limitBytes > 0 && ($currentBytes + $delta) > $limitBytes) {
                $details = [
                    'metric' => $canonicalKey,
                    'limit_gb' => $limit,
                    'usage_gb' => round($currentBytes / (1024 * 1024 * 1024), 3),
                ];
                $this->audit($clinicId, 'quota_check', self::PLAN_QUOTA_EXCEEDED, array_merge($meta, $details));
                log_message('error', "PLAN_QUOTA_BLOCK: clinic_id={$clinicId} metric={$canonicalKey} limit_gb={$limit} usage_bytes={$currentBytes}");

                if ($this->isApiScope()) {
                    return ['allowed' => false, 'code' => 'plan_quota_exceeded', 'message' => 'Plan storage limit reached.', 'status_code' => 429, 'details' => $details];
                }

                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Plan storage limit reached.");
            }
            return;
        }

        // Monthly Usage Quota
        $periodStart = date('Y-m-01');
        $usage = $this->monthlyUsage($clinicId, $canonicalKey, $periodStart);
        $currentUsage = $usage ? (int)$usage['metric_value'] : 0;

        if ($currentUsage + $delta > $limit) {
            $this->audit($clinicId, 'quota_check', self::PLAN_QUOTA_EXCEEDED, array_merge($meta, ['metric' => $canonicalKey, 'limit' => $limit, 'current' => $currentUsage]));
            log_message('error', "PLAN_QUOTA_BLOCK: clinic_id={$clinicId} metric={$canonicalKey} limit={$limit} usage={$currentUsage}");
            
            if ($this->isApiScope()) {
                 return ['allowed' => false, 'code' => 'plan_quota_exceeded', 'message' => 'Plan usage limit reached.', 'status_code' => 429, 'details' => ['metric' => $canonicalKey, 'limit' => $limit, 'usage' => $currentUsage]];
            }

            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Plan usage limit reached.");
        }

        // Increment
        if ($usage) {
            // Another enqueue may have claimed the last slot since the consistent read.
            if ($canonicalKey === 'notifications_whatsapp') {
                $this->usageModel->where('clinic_id', $clinicId)->where('metric_value <=', $limit - $delta);
            }
            $written = $this->usageModel->where('id', $usage['id'])->increment('metric_value', $delta);
        } else {
            $written = $this->usageModel->insert([
                'clinic_id' => $clinicId,
                'metric_key' => $canonicalKey,
                'metric_value' => $delta,
                'period_start' => $periodStart,
                'period_end' => date('Y-m-t')
            ]);
        }
        if ($canonicalKey === 'notifications_whatsapp' && (!$written || $this->db->affectedRows() !== 1)) {
            throw new \RuntimeException('WhatsApp usage charge unconfirmed.');
        }
        if ($canonicalKey === 'exports' && (!$written || $this->db->affectedRows() !== 1)) {
            throw new \RuntimeException('Export usage charge unconfirmed.');
        }
        if ($canonicalKey === 'exports') {
            return ['allowed'=>true, 'usage_id'=>(int)($usage['id'] ?? $written), 'period_start'=>$periodStart];
        }
        
        return ['allowed' => true];
    }

    private function monthlyUsage(int $clinicId, string $metric, string $period): ?array
    {
        return $this->usageModel->where('clinic_id', $clinicId)
            ->where('metric_key', $metric)->where('period_start', $period)->first();
    }

    /** Configuration only. Usage and remaining capacity belong to admission. */
    public function allowsWhatsAppSetup(int $clinicId): bool
    {
        try {
            $plan = $this->getClinicPlan($clinicId);
            $features = json_decode($plan['features_json'] ?? '{}', true);
            $limits = json_decode($plan['limits_json'] ?? '{}', true);
            $limit = self::whatsAppLimit($limits['notifications_whatsapp'] ?? null);
            return ($features['notifications']['whatsapp']['enabled'] ?? null) === true
                && ($limit === -1 || $limit > 0);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function whatsAppLimit(mixed $limit): ?int
    {
        return is_int($limit) || (is_string($limit) && preg_match('/^(-1|[0-9]+)$/D', $limit))
            ? (int) $limit : null;
    }

    /** Enqueue already charged this recipient. Recheck the current ceiling without charging twice. */
    public function allowsQueuedWhatsApp(int $clinicId): bool
    {
        $metric = 'notifications_whatsapp';
        $limit = self::whatsAppLimit($this->getLimitValue($clinicId, $metric, 0));
        if ($limit === null) {
            return false;
        }
        if ((int) $limit === -1) {
            return true;
        }
        $usage = $this->monthlyUsage($clinicId, $metric, date('Y-m-01'));
        return (int) $limit > 0 && (int) ($usage['metric_value'] ?? 0) <= (int) $limit;
    }

    private function getClinicPlan(int $clinicId)
    {
        $subModel = new ClinicSubscriptionModel($this->db);
        $sub = $subModel->withoutTenantScope()->getCurrentSubscription($clinicId);

        if (!$sub) {
             log_message('error', "PLAN_SUBSCRIPTION_INACTIVE: clinic_id={$clinicId} reason=no_valid_subscription status=none");
             
             if ($this->isApiScope()) {
                 return null;
             }

             throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound("Access Denied: Subscription required.");
        }
        return $this->planModel->find($sub['plan_id']);
    }

    /** Caller holds the clinic lock. Return a private denial code for a new administrator seat. */
    public function administratorSeatDenial(int $clinicId, ?array $candidate = null, ?string $supportVisit = null): ?string
    {
        try {
            return $this->lockedAdministratorSeatDenial($clinicId, $candidate, $supportVisit);
        } catch (\Throwable $failure) {
            // MariaDB ER_CHECKREAD can reject a locking read after a concurrent
            // change to the snapshot. Standing is unverified. Roll back without replay.
            if ((int) $this->db->error()['code'] === 1020) {
                return 'subscription_inactive';
            }
            throw $failure;
        }
    }

    private function lockedAdministratorSeatDenial(int $clinicId, ?array $candidate, ?string $supportVisit): ?string
    {
        // The ordinary read only selects a lock candidate. Revalidate after both waits.
        $subscriptions = $this->subscriptionModel->withoutTenantScope();
        // An empty prefetch means no candidate. Never refresh it from a snapshot.
        $candidate ??= $subscriptions->getCurrentSubscription($clinicId);
        $plan = $candidate ? $this->db->query(
            'SELECT id, limits_json FROM plans WHERE id = ? FOR UPDATE', [$candidate['plan_id']]
        )->getRowArray() : null;
        $current = $subscriptions->lockCurrentSubscription($clinicId);
        if (!$plan || !$current || $current['id'] !== $candidate['id']
            || $current['plan_id'] !== $plan['id']) {
            return 'subscription_inactive';
        }

        $limits = json_decode($plan['limits_json'] ?? '{}', true);
        $limit = $limits['users_max'] ?? 0;
        $unlimited = in_array($limit, [-1, '-1'], true);
        $used = $unlimited ? 0 : $this->clinicUserModel->countActiveByClinic($clinicId, forUpdate: true);
        $standing = ClinicSubscriptionModel::evaluateStanding($current);
        if (!$standing['is_valid']) {
            // Only a designated administrator repair may use a current support visit.
            // A cancelled, suspended, missing or malformed term never qualifies.
            if ($standing['reason'] !== 'EXPIRED' || $supportVisit === null
                || !ClinicAdminLifecycleService::supportMatches($clinicId, (int)session('user_id'), $supportVisit)) {
                return 'subscription_inactive';
            }
        }
        return $unlimited || (is_numeric($limit) && $used + 1 <= $limit) ? null : 'plan_quota_exceeded';
    }

    /**
     * Read a plan limit value without enforcing or incrementing usage.
     */
    public function getLimitValue(int $clinicId, string $metricKey, $default = null)
    {
        $plan = $this->getClinicPlan($clinicId);
        $limits = $this->planLimits($plan);
        if ($limits === null) {
            // A malformed plan must not turn into a default file allowance on upload.
            throw new \UnexpectedValueException('Invalid plan limits.');
        }
        return $this->readLimit($limits, $metricKey, $default);
    }

    private function planLimits(?array $plan): ?array
    {
        $limits = json_decode($plan['limits_json'] ?? '{}', true);
        return is_array($limits) ? $limits : null;
    }

    private function readLimit(array $limits, string $metricKey, $default)
    {
        $canonicalKey = $metricKey;
        if ($metricKey === 'patients') {
            $canonicalKey = 'patients_active_max';
        }

        if (array_key_exists($canonicalKey, $limits)) {
            return $limits[$canonicalKey];
        }

        if (array_key_exists($metricKey, $limits)) {
            return $limits[$metricKey];
        }

        return $default;
    }

    /**
     * Check if a feature is enabled without emitting audits or throwing.
     */
    public function isFeatureEnabled(int $clinicId, string $featureKey, bool $default = false): bool
    {
        $features = $this->planFeatures($clinicId);
        return $features !== null && $this->featureEnabled($features, $featureKey, $default);
    }

    private function planFeatures(int $clinicId): ?array
    {
        try {
            $plan = $this->getClinicPlan($clinicId);
        } catch (\Throwable $e) {
            log_message('error', 'PLAN_FEATURE_LOOKUP_FAILED');
            return null;
        }

        return $this->decodeFeatures($plan, $clinicId);
    }

    private function decodeFeatures(?array $plan, int $clinicId): ?array
    {
        if (!$plan) {
            return null;
        }

        $features = json_decode($plan['features_json'] ?? '{}', true);
        if (!is_array($features)) {
            log_message('error', "PlanGuard::isFeatureEnabled malformed features JSON for clinic {$clinicId}");
            return null;
        }

        return $features;
    }

    /** One fresh plan for this page only. Upload, signing and download use their own admission checks. */
    public function patientDocumentOptions(int $clinicId): array
    {
        $plan = $this->getClinicPlan($clinicId);
        $features = $this->decodeFeatures($plan, $clinicId) ?? [];
        $limits = $this->planLimits($plan);
        // Existing plans may encode enabled as 1. Do not grant on arbitrary truthy strings.
        $enabled = static fn(string $key): bool => in_array($features[$key]['enabled'] ?? null, [true, 1, '1'], true);
        return [
            'attachments' => $limits !== null && $enabled('attachments'),
            'contracts' => $enabled('contracts'),
            'storage_gb' => $this->readLimit($limits ?? [], 'storage_gb', 0),
            'attachments_max_file_mb' => $this->readLimit($limits ?? [], 'attachments_max_file_mb', 5),
        ];
    }

    private function featureEnabled(array $features, string $featureKey, bool $default = false): bool
    {
        $keys = explode('.', $featureKey);
        $current = $features;
        foreach ($keys as $k) {
            if (!is_array($current) || !array_key_exists($k, $current)) {
                return $default;
            }
            $current = $current[$k];
        }

        return (bool) $current;
    }

    public function canAccessFinanceReports(int $clinicId, bool $requireExplicit = false): bool
    {
        // Retain the optional argument for existing callers. All finance report paths require a boolean grant.
        return $this->reportGrants($clinicId)['finance'];
    }

    private function explicitReportGrant(array $features): bool
    {
        return ($features['finance_reports']['enabled'] ?? null) === true || ($features['reports'] ?? null) === true;
    }

    /** Both decisions must come from the same plan. Only JSON boolean true is a grant. */
    public function reportGrants(int $clinicId): array
    {
        $grants = $this->financePageGrants($clinicId);
        return ['finance' => $grants['finance'], 'export' => $grants['export']];
    }

    /** Report and export grants remain independent on money pages. */
    public function financePageGrants(int $clinicId): array
    {
        $features = $clinicId > 0 ? ($this->planFeatures($clinicId) ?? []) : [];
        return [
            'attachments' => in_array($features['attachments']['enabled'] ?? null, [true, 1, '1'], true),
            'finance' => $this->explicitReportGrant($features),
            'export' => ($features['exports']['enabled'] ?? null) === true,
        ];
    }

    public function canExportFinanceCsv(int $clinicId): bool
    {
        return $this->canExportReport($clinicId, true);
    }

    public function canExportReport(int $clinicId, bool $includesFinance): bool
    {
        if ($clinicId <= 0) {
            return false;
        }
        $this->checkJobStanding($clinicId);

        $grants = $this->reportGrants($clinicId);
        if ($includesFinance && !$grants['finance']) {
            return false;
        }
        if (!$grants['export']) {
            $this->auditDisabledFeature($clinicId, 'exports.enabled', []);
            return false;
        }
        return true;
    }

    private function checkNestedKey($array, $key)
    {
        $keys = explode('.', $key);
        $current = $array;
        foreach ($keys as $k) {
            if (!isset($current[$k])) {
                return false;
            }
            $current = $current[$k];
        }
        return (bool)$current;
    }

    private function auditDisabledFeature(int $clinicId, string $featureKey, array $meta): void
    {
        $this->audit($clinicId, 'feature_check', self::PLAN_FEATURE_DISABLED, array_merge($meta, ['feature' => $featureKey]));
        log_message('error', "PLAN_FEATURE_BLOCK: clinic_id={$clinicId} feature={$featureKey}");
    }

    private function audit($clinicId, $action, $reason, $meta = [])
    {
        $userId = $this->resolveActorUserId();
        $this->auditModel->insert([
            'clinic_id' => $clinicId,
            'actor_user_id' => $userId,
            'action_key' => $action,
            'reason_code' => $reason,
            'meta_json' => json_encode($meta),
            'created_at' => date('Y-m-d H:i:s')
        ]);
    }
}
