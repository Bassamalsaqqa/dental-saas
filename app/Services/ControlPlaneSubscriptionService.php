<?php

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use App\Libraries\RecordRevision;
use App\Models\ClinicModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\ControlPlaneAuditModel;
use App\Models\PlanAuditModel;
use App\Models\PlanModel;
use App\Models\PlanRequestModel;
use CodeIgniter\Database\ConnectionInterface;
use Config\Database;

class ControlPlaneSubscriptionService
{
    protected ConnectionInterface $db;
    protected ClinicSubscriptionModel $subscriptionModel;
    protected ClinicModel $clinicModel;
    protected PlanModel $planModel;
    protected PlanRequestModel $planRequestModel;
    protected ControlPlaneAuditService $auditService;

    /**
     * Optional hook invoked right before commit during an active transaction.
     * Useful for deterministic testing of broken transStatus or simulated SQL errors.
     */
    public ?\Closure $beforeCommitHook = null;

    public const TOKEN_NULL = '__NULL__';

    /**
     * Compare a nullable database timestamp string against an expected concurrency token.
     *
     * @param string|null $actualDbValue Database value, or null
     * @param string|null $token Submitted token: '__NULL__' or 'NULL' represents explicit SQL NULL
     * @return bool True if token matches actualDbValue, false if mismatch
     */
    public static function matchesNullableToken(?string $actualDbValue, ?string $token): bool
    {
        if ($token === null) {
            return false;
        }

        $trimmedToken = trim($token);
        if ($trimmedToken === self::TOKEN_NULL || strtoupper($trimmedToken) === 'NULL') {
            return $actualDbValue === null;
        }

        if ($actualDbValue === null) {
            return false;
        }

        return trim($actualDbValue) === $trimmedToken;
    }

    public function __construct(
        ?ConnectionInterface $db = null,
        ?ControlPlaneAuditService $auditService = null,
        ?ClinicSubscriptionModel $subscriptionModel = null,
        ?PlanModel $planModel = null,
        ?PlanRequestModel $planRequestModel = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->subscriptionModel = $subscriptionModel ?? (new ClinicSubscriptionModel($this->db))->withoutTenantScope();
        $this->clinicModel = new ClinicModel($this->db);
        $this->planModel = $planModel ?? new PlanModel($this->db);
        $this->planRequestModel = $planRequestModel ?? (new PlanRequestModel($this->db))->withoutTenantScope();
        $this->auditService = $auditService ?? new ControlPlaneAuditService(new ControlPlaneAuditModel($this->db));
    }

    /** The displayed winner may be closed, and more than one term may be superseded. */
    public function replacementReview(int $clinic): array
    {
        return SubscriptionReplacementReview::fromRows(
            $this->subscriptionModel,
            $clinic,
            $this->subscriptionModel->getCurrentSubscription($clinic),
            $this->replacementRows($clinic, false)
        );
    }

    /** Direct changes require the operator's review. Approval has its own request preconditions. */
    public function startSubscription(
        int $clinicId,
        int $planId,
        string $duration,
        int $actorUserId,
        ?string $route = '/controlplane/clinics/subscription/start',
        mixed $expectedReview = null
    ): array {
        // Pre-validation (outside transaction, zero writes)
        if ($clinicId <= 0 || $planId <= 0 || $actorUserId <= 0) {
            return ['success' => false, 'code' => 'invalid_plan'];
        }

        return $this->requestTransaction($actorUserId, true, function () use (
            $clinicId, $planId, $duration, $actorUserId, $route, $expectedReview
        ) {
            $this->lockRequestTarget($planId, $clinicId, $duration);
            $activeSubs = $this->replacementRows($clinicId, true);
            $current = $this->subscriptionModel->lockCurrentSubscription($clinicId);
            $this->authorizeLocked($clinicId, $actorUserId, true);
            if (!is_string($expectedReview) || !preg_match('/^[a-f0-9]{64}$/D', $expectedReview)) {
                throw new \RuntimeException('MISSING_CONCURRENCY_TOKEN');
            }
            $review = SubscriptionReplacementReview::fromRows($this->subscriptionModel, $clinicId, $current, $activeSubs);
            if (!RecordRevision::matches($expectedReview, $review['revision'])) {
                throw new \RuntimeException('STALE_STATE');
            }
            $startAt = ClinicSubscriptionModel::nowUtc();
            $endAt = ClinicSubscriptionModel::resolveEndAt($duration, $startAt);
            if ($endAt === false) {
                throw new \RuntimeException('INVALID_DURATION');
            }

            foreach ($activeSubs as $currentSub) {
                $canceled = $this->subscriptionModel->update($currentSub['id'], [
                    'status' => 'canceled',
                    'canceled_at' => $startAt,
                    'end_at' => self::cancellationEnd($currentSub['end_at'], $startAt),
                    'canceled_reason' => 'superseded_by_new_subscription',
                ]);
                if ($canceled === false) {
                    throw new \RuntimeException('SUBSCRIPTION_UPDATE_FAILED: Failed to cancel existing subscription.');
                }
            }

            $newSubId = $this->subscriptionModel->insert([
                'clinic_id' => $clinicId,
                'plan_id' => $planId,
                'status' => 'active',
                'start_at' => $startAt,
                'end_at' => $endAt,
            ]);
            if (!$newSubId) {
                throw new \RuntimeException('SUBSCRIPTION_INSERT_FAILED: Failed to create new subscription.');
            }

            // Required fail-closed audit logging
            if (!$this->auditService->logEvent('subscription_start', [
                'actor_user_id' => $actorUserId,
                'route' => $route,
                'method' => 'POST',
                'metadata' => [
                    'clinic_id' => $clinicId,
                    'plan_id' => $planId,
                    'duration' => $duration,
                    'subscription_id' => (int) $newSubId,
                ],
            ], true)) {
                throw new \RuntimeException('AUDIT_LOG_FAILED: Failed to record subscription audit.');
            }

            return ['success' => true, 'code' => 'started', 'subscription_id' => (int) $newSubId];
        });
    }

    public function changeGrace(int $clinic, int $actor, array $post): array
    {
        $days = filter_var($post['grace_days'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>65535]]);
        if ($days === false || !is_string($post['grace_days'] ?? null)) {
            return ['success'=>false,'code'=>'invalid_grace'];
        }
        return $this->requestTransaction($actor, true, function () use ($clinic, $actor, $days, $post) {
            $this->lockClinic($clinic);
            $row = $this->subscriptionModel->lockCurrentSubscription($clinic);
            $this->authorizeLocked($clinic, $actor, true);
            if (!isset($row['grace_days'], $row['end_at']) || $row['status'] !== 'active'
                || (int) $row['id'] !== self::positiveId($post['expected_subscription_id'] ?? null)
                || (string) $row['grace_days'] !== ($post['expected_grace_days'] ?? null)
                || ($row['end_at'] ?? '__NULL__') !== ($post['expected_end_at'] ?? null)
                || ($row['updated_at'] ?? '__NULL__') !== ($post['expected_updated_at'] ?? null)) {
                throw new \RuntimeException('STALE_STATE: Subscription changed.');
            }
            if (!$this->subscriptionModel->update($row['id'], ['grace_days'=>$days])) {
                throw new \RuntimeException('Unable to set grace period.');
            }
            if (!$this->auditService->logEvent('subscription_grace', [
                'actor_user_id'=>$actor, 'route'=>"/controlplane/clinics/$clinic/subscription/grace", 'method'=>'POST',
                'metadata'=>['clinic_id'=>$clinic,'subscription_id'=>$row['id'],'before'=>(int)$row['grace_days'],'after'=>$days],
            ], true)) throw new \RuntimeException('AUDIT_LOG_FAILED');
            return ['success'=>true, 'code'=>'grace_saved'];
        });
    }

    /**
     * Extend an active subscription by duration, computing end date strictly from the locked row.
     */
    public function extendSubscription(
        int $clinicId,
        string $duration,
        int $actorUserId,
        ?string $expectedEndAt = null,
        ?string $expectedUpdatedAt = null,
        ?string $route = '/controlplane/clinics/subscription/extend',
        int $expectedSubscriptionId = 0,
        bool $renewToday = false
    ): array {
        if ($expectedSubscriptionId <= 0) {
            return ['success' => false, 'code' => 'missing_concurrency_token'];
        }
        if (!in_array($duration, ['monthly', 'yearly'], true)) {
            return ['success' => false, 'code' => 'invalid_duration'];
        }

        // Mandatory concurrency tokens
        if ($expectedEndAt === null || trim($expectedEndAt) === '' || $expectedUpdatedAt === null || trim($expectedUpdatedAt) === '') {
            return ['success' => false, 'code' => 'missing_concurrency_token'];
        }

        return $this->requestTransaction($actorUserId, true, function () use (
            $clinicId, $actorUserId, $duration, $expectedEndAt,
            $expectedUpdatedAt, $expectedSubscriptionId, $route, $renewToday
        ) {
            $this->lockClinic($clinicId);
            $lockedSub = $this->subscriptionModel->lockCurrentSubscription($clinicId);
            $this->authorizeLocked($clinicId, $actorUserId, true);
            if (!$lockedSub || ($lockedSub['status'] ?? '') !== 'active') {
                throw new \RuntimeException('NO_ACTIVE_SUBSCRIPTION: No active subscription to extend.');
            }

            // Mandatory concurrency token verification against locked row
            if (!self::matchesNullableToken($lockedSub['end_at'] ?? null, $expectedEndAt)) {
                throw new \RuntimeException('STALE_STATE: Subscription end date has changed.');
            }
            if ((int) $lockedSub['id'] !== $expectedSubscriptionId
                || !self::matchesNullableToken($lockedSub['updated_at'] ?? null, $expectedUpdatedAt)) {
                throw new \RuntimeException('STALE_STATE: Subscription was updated concurrently.');
            }

            // Recompute end_at strictly from locked row
            $base = $lockedSub['end_at'] ?? ClinicSubscriptionModel::nowUtc();
            if ($renewToday) {
                $now = time();
                if (!in_array(ClinicSubscriptionModel::evaluateStanding($lockedSub, $now)['reason'], ['EXPIRED','GRACE'], true)) {
                    throw new \RuntimeException('STALE_STATE: Review the current term.');
                }
                $base = gmdate('Y-m-d H:i:s', $now);
            }
            $newEndAt = ClinicSubscriptionModel::resolveEndAt($duration, $base);
            if ($newEndAt === false) {
                throw new \RuntimeException('INVALID_DURATION: Failed to resolve extended subscription end date.');
            }

            $updated = $this->subscriptionModel->update($lockedSub['id'], [
                'end_at' => $newEndAt,
            ]);
            if ($updated === false) {
                throw new \RuntimeException('SUBSCRIPTION_UPDATE_FAILED: Failed to update subscription end date.');
            }

            if (!$this->auditService->logEvent('subscription_extend', [
                'actor_user_id' => $actorUserId,
                'route' => $route,
                'method' => 'POST',
                'metadata' => [
                    'clinic_id' => $clinicId,
                    'subscription_id' => (int) $lockedSub['id'],
                    'duration' => $duration,
                    'previous_end_at'=>$lockedSub['end_at'], 'extended_from'=>$base,
                    'new_end_at' => $newEndAt,
                ],
            ], true)) {
                throw new \RuntimeException('AUDIT_LOG_FAILED: Failed to record extension audit.');
            }

            return [
                'success' => true,
                'code' => 'extended',
                'new_end_at' => $newEndAt,
            ];
        });
    }

    /**
     * Cancel an active or paused subscription.
     */
    public function cancelSubscription(
        int $clinicId,
        int $actorUserId,
        ?string $reason = 'manual_cancel',
        ?string $expectedUpdatedAt = null,
        ?string $route = '/controlplane/clinics/subscription/cancel',
        int $expectedSubscriptionId = 0
    ): array {
        if ($expectedSubscriptionId <= 0) {
            return ['success' => false, 'code' => 'missing_concurrency_token'];
        }
        // Mandatory concurrency token
        if ($expectedUpdatedAt === null || trim($expectedUpdatedAt) === '') {
            return ['success' => false, 'code' => 'missing_concurrency_token'];
        }

        return $this->requestTransaction($actorUserId, true, function () use ($actorUserId, $clinicId, $expectedUpdatedAt, $expectedSubscriptionId, $reason, $route) {
            $this->lockClinic($clinicId);
            $lockedSub = $this->db->query(
                "SELECT id, clinic_id, status, start_at, end_at, updated_at FROM clinic_subscriptions WHERE clinic_id = ? AND status IN ('active', 'paused') ORDER BY id DESC LIMIT 1 FOR UPDATE",
                [$clinicId]
            )->getRowArray();

            if (!$lockedSub || !in_array(($lockedSub['status'] ?? ''), ['active', 'paused'], true)) {
                throw new \RuntimeException('NO_CANCELLABLE_SUBSCRIPTION: No active or paused subscription to cancel.');
            }

            if ((int) $lockedSub['id'] !== $expectedSubscriptionId
                || !self::matchesNullableToken($lockedSub['updated_at'] ?? null, $expectedUpdatedAt)) {
                throw new \RuntimeException('STALE_STATE: Subscription was updated concurrently.');
            }

            $this->authorizeLocked($clinicId, $actorUserId, true);
            $now = ClinicSubscriptionModel::nowUtc();
            $updated = $this->subscriptionModel->update($lockedSub['id'], [
                'status' => 'canceled',
                'canceled_at' => $now,
                'end_at' => self::cancellationEnd($lockedSub['end_at'], $now),
                'canceled_reason' => $reason ?? 'manual_cancel',
            ]);
            if ($updated === false) {
                throw new \RuntimeException('SUBSCRIPTION_UPDATE_FAILED: Failed to cancel subscription.');
            }

            if (!$this->auditService->logEvent('subscription_cancel', [
                'actor_user_id' => $actorUserId,
                'route' => $route,
                'method' => 'POST',
                'metadata' => [
                    'clinic_id' => $clinicId,
                    'subscription_id' => (int) $lockedSub['id'],
                    'reason' => $reason ?? 'manual_cancel',
                ],
            ], true)) {
                throw new \RuntimeException('AUDIT_LOG_FAILED: Failed to record cancel audit.');
            }

            return ['success' => true, 'code' => 'canceled'];
        });
    }

    /** Reuse the directory's selected winner. Fetch all other open terms only for the displayed page. */
    public function directoryStatusReviews(array $page): array
    {
        if (!$page) return [];
        $ids = array_keys($page);
        $events = $this->latestClinicEvents($ids);
        $terms = [];
        foreach ($this->replacementRows($ids, false) as $row) {
            $terms[(int) $row['clinic_id']][] = $row;
        }
        $reviews = [];
        foreach ($page as $id => [$clinic, $winner]) {
            if ($winner) {
                $winner['status'] = $winner['stored_status'];
            }
            $review = SubscriptionReplacementReview::fromRows($this->subscriptionModel, $id, $winner, $terms[$id] ?? []);
            $reviews[$id] = self::statusActions($clinic, $review, $events[$id] ?? 0);
        }
        return $reviews;
    }

    public function clinicStatusReview(array $clinic, array $review): array
    {
        $id = (int) $clinic['id'];
        return self::statusActions($clinic, $review, $this->latestClinicEvents([$id])[$id] ?? 0);
    }

    /** Even a same-second reversal without a subscription leaves a distinct committed event. */
    private function latestClinicEvents(array $ids): array
    {
        $routes = [];
        foreach ($ids as $id) {
            foreach (['suspend', 'reactivate', 'terminate', 'subscription/update-dates', 'subscription/extend', 'subscription/grace'] as $path) {
                $routes["/controlplane/clinics/$id/$path"] = $id;
            }
        }
        $rows = $this->db->table('control_plane_audits')->select('route, MAX(id) AS event_id')
            ->whereIn('route', array_keys($routes))
            ->whereIn('event_type', ['clinic_suspend', 'clinic_reactivate', 'clinic_terminate',
                'subscription_dates_update', 'subscription_extend', 'subscription_grace'])
            ->groupBy('route')->get()->getResultArray();
        $events = [];
        foreach ($rows as $row) {
            $id = $routes[$row['route']];
            $events[$id] = max($events[$id] ?? 0, (int) $row['event_id']);
        }
        return $events;
    }

    private static function statusActions(array $clinic, array $review, int $event): array
    {
        $actions = [];
        foreach ([$clinic['status'] === 'active' ? 'suspend' : 'reactivate', 'terminate'] as $action) {
            $actions[$action] = RecordRevision::of('clinic_status', [
                $action, (int) $clinic['id'], $clinic['uuid'], $clinic['name'], $clinic['slug'],
                $clinic['status'], $review['revision'], $event,
            ]);
        }
        return $actions;
    }

    private function reviewedStatusTarget(int $clinic, int $actor, string $action, mixed $expected): ?array
    {
        $this->lockClinic($clinic);
        $this->lockSubscriptionHistory($clinic);
        $this->authorizeLocked($clinic, $actor, true);
        $review = $this->replacementReview($clinic);
        $actions = $this->clinicStatusReview($this->clinicModel->find($clinic), $review);
        if (!isset($actions[$action]) || !RecordRevision::matches($expected, $actions[$action])) {
            throw new \RuntimeException('STALE_STATE');
        }
        return $review['current'];
    }

    public function terminateClinic(int $clinic, int $actor, mixed $expectedReview): array
    {
        return $this->requestTransaction($actor, true, function () use ($clinic, $actor, $expectedReview) {
            $current = $this->reviewedStatusTarget($clinic, $actor, 'terminate', $expectedReview);
            if ($current && in_array($current['status'], ['active', 'paused'], true)) {
                $now = ClinicSubscriptionModel::nowUtc();
                if (!$this->subscriptionModel->update($current['id'], [
                    'status' => 'canceled',
                    'canceled_at' => $now,
                    'end_at' => self::cancellationEnd($current['end_at'], $now),
                    'canceled_reason' => 'clinic_terminated',
                ]) || $this->db->affectedRows() !== 1) {
                    throw new \RuntimeException('SUBSCRIPTION_UPDATE_FAILED');
                }
            }
            if (!$this->clinicModel->update($clinic, ['status' => 'inactive'])
                || !$this->auditService->logEvent('clinic_terminate', [
                    'actor_user_id' => $actor,
                    'route' => '/controlplane/clinics/' . $clinic . '/terminate',
                    'method' => 'POST',
                    'metadata' => ['clinic_id' => $clinic, 'reason' => 'clinic_terminated'],
                ], true)) {
                throw new \RuntimeException('CLINIC_TERMINATION_FAILED');
            }
            return ['success' => true, 'code' => 'terminated'];
        });
    }

    public function suspendClinic(int $clinic, int $actor, mixed $expectedReview): array
    {
        return $this->changeSuspension($clinic, $actor, true, $expectedReview);
    }

    public function reactivateClinic(int $clinic, int $actor, mixed $expectedReview): array
    {
        return $this->changeSuspension($clinic, $actor, false, $expectedReview);
    }

    private function changeSuspension(int $clinic, int $actor, bool $suspend, mixed $expectedReview): array
    {
        return $this->requestTransaction($actor, true, function () use ($clinic, $actor, $suspend, $expectedReview) {
            $action = $suspend ? 'suspend' : 'reactivate';
            $current = $this->reviewedStatusTarget($clinic, $actor, $action, $expectedReview);
            if ($current && $current['status'] === ($suspend ? 'active' : 'paused')) {
                if (!$this->subscriptionModel->update($current['id'], [
                    'status' => $suspend ? 'paused' : 'active',
                    'paused_at' => $suspend ? ClinicSubscriptionModel::nowUtc() : null,
                    'paused_reason' => $suspend ? 'clinic_suspended' : null,
                ]) || $this->db->affectedRows() !== 1) {
                    throw new \RuntimeException('SUBSCRIPTION_UPDATE_FAILED');
                }
            }
            $metadata = ['clinic_id' => $clinic];
            if ($suspend) {
                $metadata['reason'] = 'clinic_suspended';
            }
            if (!$this->clinicModel->update($clinic, ['status' => $suspend ? 'suspended' : 'active'])
                || !$this->auditService->logEvent('clinic_' . $action, [
                    'actor_user_id' => $actor,
                    'route' => '/controlplane/clinics/' . $clinic . '/' . $action,
                    'method' => 'POST',
                    'metadata' => $metadata,
                ], true)) {
                throw new \RuntimeException('CLINIC_STATUS_CHANGE_FAILED');
            }
            return ['success' => true, 'code' => $suspend ? 'suspended' : 'reactivated'];
        });
    }

    private function lockSubscriptionHistory(int $clinic): void
    {
        $this->db->query('SELECT id, end_at FROM clinic_subscriptions WHERE clinic_id = ? ORDER BY id FOR UPDATE', [$clinic])->getResultArray();
    }

    private static function cancellationEnd(?string $end, string $event): string
    {
        if ($end === null) {
            return $event;
        }
        $timestamp = ClinicSubscriptionModel::parseUtcTimestamp($end);
        if (!is_int($timestamp) || gmdate('Y-m-d H:i:s', $timestamp) !== $end) {
            throw new \RuntimeException('INVALID_DATES');
        }
        return min($end, $event);
    }

    /**
     * Update start and end dates of an active or paused subscription.
     */
    public function updateSubscriptionDates(
        int $clinicId,
        ?string $startAt,
        ?string $endAt,
        int $actorUserId,
        ?string $expectedStartAt = null,
        ?string $expectedEndAt = null,
        ?string $expectedUpdatedAt = null,
        ?string $route = '/controlplane/clinics/subscription/update-dates',
        int $expectedSubscriptionId = 0
    ): array {
        if ($expectedSubscriptionId <= 0) {
            return ['success' => false, 'code' => 'missing_concurrency_token'];
        }
        // Mandatory concurrency tokens
        if (
            $expectedStartAt === null || trim($expectedStartAt) === ''
            || $expectedEndAt === null || trim($expectedEndAt) === ''
            || $expectedUpdatedAt === null || trim($expectedUpdatedAt) === ''
        ) {
            return ['success' => false, 'code' => 'missing_concurrency_token'];
        }

        $startTs = $startAt ? ClinicSubscriptionModel::parseUtcTimestamp($startAt) : null;
        $endTs = $endAt ? ClinicSubscriptionModel::parseUtcTimestamp($endAt) : null;

        if ($startAt !== null && $startTs === false) {
            return ['success' => false, 'code' => 'invalid_dates'];
        }
        if ($endAt !== null && $endTs === false) {
            return ['success' => false, 'code' => 'invalid_dates'];
        }
        if ($startTs !== null && $endTs !== null && $endTs <= $startTs) {
            return ['success' => false, 'code' => 'invalid_dates'];
        }

        return $this->requestTransaction($actorUserId, true, function () use (
            $clinicId, $actorUserId, $startAt, $endAt, $expectedStartAt, $expectedEndAt,
            $expectedUpdatedAt, $expectedSubscriptionId, $route
        ) {
            $this->lockClinic($clinicId);
            $lockedSub = $this->db->query(
                "SELECT id, clinic_id, status, start_at, end_at, updated_at FROM clinic_subscriptions WHERE clinic_id = ? AND status IN ('active', 'paused') ORDER BY id DESC LIMIT 1 FOR UPDATE",
                [$clinicId]
            )->getRowArray();

            $this->authorizeLocked($clinicId, $actorUserId, true);
            if (!$lockedSub || !in_array(($lockedSub['status'] ?? ''), ['active', 'paused'], true)) {
                throw new \RuntimeException('NO_UPDATABLE_SUBSCRIPTION: No active or paused subscription to update.');
            }

            // Concurrency checks
            if (!self::matchesNullableToken($lockedSub['start_at'] ?? null, $expectedStartAt)) {
                throw new \RuntimeException('STALE_STATE: Subscription start date has changed.');
            }
            if (!self::matchesNullableToken($lockedSub['end_at'] ?? null, $expectedEndAt)) {
                throw new \RuntimeException('STALE_STATE: Subscription end date has changed.');
            }
            if ((int) $lockedSub['id'] !== $expectedSubscriptionId
                || !self::matchesNullableToken($lockedSub['updated_at'] ?? null, $expectedUpdatedAt)) {
                throw new \RuntimeException('STALE_STATE: Subscription was updated concurrently.');
            }

            $finalStartAt = $startAt !== null ? $startAt : $lockedSub['start_at'];
            $finalEndAt = $endAt !== null ? $endAt : $lockedSub['end_at'];

            $finalStartTs = $finalStartAt ? ClinicSubscriptionModel::parseUtcTimestamp($finalStartAt) : null;
            $finalEndTs = $finalEndAt ? ClinicSubscriptionModel::parseUtcTimestamp($finalEndAt) : null;
            if ($finalStartTs !== null && $finalEndTs !== null && $finalEndTs <= $finalStartTs) {
                throw new \RuntimeException('INVALID_DATES: End date must be after start date.');
            }

            $updated = $this->subscriptionModel->update($lockedSub['id'], [
                'start_at' => $finalStartAt,
                'end_at' => $finalEndAt,
            ]);
            if ($updated === false) {
                throw new \RuntimeException('SUBSCRIPTION_UPDATE_FAILED: Failed to update subscription dates.');
            }

            if (!$this->auditService->logEvent('subscription_dates_update', [
                'actor_user_id' => $actorUserId,
                'route' => $route,
                'method' => 'POST',
                'metadata' => [
                    'clinic_id' => $clinicId,
                    'subscription_id' => (int) $lockedSub['id'],
                    'previous_start_at' => $lockedSub['start_at'],
                    'previous_end_at' => $lockedSub['end_at'],
                    'start_at' => $finalStartAt,
                    'end_at' => $finalEndAt,
                ],
            ], true)) {
                throw new \RuntimeException('AUDIT_LOG_FAILED: Failed to record dates update audit.');
            }

            return [
                'success' => true,
                'code' => 'dates_updated',
            ];
        });
    }

    /**
     * Approve a pending plan request atomically, validating locked request and plan.
     */
    public function approvePlanRequest(
        int $requestId,
        int $actorUserId,
        ?int $expectedPlanId = null,
        ?string $expectedDuration = null,
        ?string $route = '/controlplane/plan-requests/approve'
    ): array {
        // Mandatory concurrency tokens
        if ($expectedPlanId === null || $expectedPlanId <= 0 || $expectedDuration === null || trim($expectedDuration) === '') {
            return ['success' => false, 'code' => 'missing_concurrency_token'];
        }

        return $this->requestTransaction($actorUserId, true, function () use ($requestId, $actorUserId, $expectedPlanId, $expectedDuration, $route) {
            $lockedReq = $this->lockRequest($requestId, ['pending']);

            if ((int) $lockedReq['requested_plan_id'] !== $expectedPlanId) {
                throw new \RuntimeException('STALE_STATE: Plan request plan changed concurrently.');
            }
            if (trim((string) ($lockedReq['requested_duration'] ?? '')) !== trim($expectedDuration)) {
                throw new \RuntimeException('STALE_STATE: Plan request duration changed concurrently.');
            }

            $duration = $lockedReq['requested_duration'];
            $clinicId = (int) $lockedReq['clinic_id'];
            $activeSubs = $this->lockReplacement($clinicId, $expectedPlanId, $duration, $actorUserId);

            $startAt = ClinicSubscriptionModel::nowUtc();
            $endAt = ClinicSubscriptionModel::resolveEndAt($duration, $startAt);
            if ($endAt === false) {
                throw new \RuntimeException('INVALID_DURATION: Failed to resolve end date.');
            }

            foreach ($activeSubs as $currentSub) {
                $canceled = $this->subscriptionModel->update($currentSub['id'], [
                    'status' => 'canceled',
                    'canceled_at' => $startAt,
                    'end_at' => self::cancellationEnd($currentSub['end_at'], $startAt),
                    'canceled_reason' => 'plan_change',
                ]);
                if (!$canceled || $this->db->affectedRows() !== 1) {
                    throw new \RuntimeException('SUBSCRIPTION_UPDATE_FAILED: Failed to cancel existing subscription.');
                }
            }

            $newSubId = $this->subscriptionModel->insert([
                'clinic_id' => $clinicId,
                'plan_id' => (int) $lockedReq['requested_plan_id'],
                'status' => 'active',
                'start_at' => $startAt,
                'end_at' => $endAt,
            ]);
            if (!$newSubId || $this->db->affectedRows() !== 1) {
                throw new \RuntimeException('SUBSCRIPTION_INSERT_FAILED: Failed to insert approved subscription.');
            }

            $reqUpdated = $this->planRequestModel->where('status', 'pending')->update($requestId, [
                'status' => 'approved',
                'reviewed_by' => $actorUserId,
                'reviewed_at' => $startAt,
            ]);
            if (!$reqUpdated || $this->db->affectedRows() !== 1) {
                throw new \RuntimeException('REQUEST_UPDATE_FAILED: Failed to update plan request status.');
            }

            if (!$this->auditService->logEvent('plan_request_approve', [
                'actor_user_id' => $actorUserId,
                'route' => $route,
                'method' => 'POST',
                'metadata' => [
                    'request_id' => $requestId,
                    'clinic_id' => $clinicId,
                    'subscription_id' => (int) $newSubId,
                    'duration' => $duration,
                ],
            ], true)) {
                throw new \RuntimeException('AUDIT_LOG_FAILED: Failed to record approval audit.');
            }

            return ['success' => true, 'code' => 'plan_request_approved', 'subscription_id' => (int) $newSubId];
        });
    }

    public static function positiveId(mixed $value): int
    {
        if (!is_int($value) && !is_string($value)) {
            return 0;
        }
        $id = (int) $value;
        return $id > 0 && (string) $id === (string) $value ? $id : 0;
    }

    public function createPlanRequest(mixed $clinic, mixed $plan, mixed $duration): array
    {
        return $this->queueRequest(true, self::positiveId($clinic), self::positiveId($plan), $duration, null);
    }

    public function requestTenantPlan(mixed $plan, mixed $duration, mixed $reason): array
    {
        $clinic = self::positiveId(session()->get('active_clinic_id'));
        return $this->queueRequest(false, $clinic, self::positiveId($plan), $duration, $reason);
    }

    private function queueRequest(bool $global, int $clinic, int $plan, mixed $duration, mixed $reason): array
    {
        $actor = self::positiveId(session()->get('user_id'));
        return $this->requestTransaction($actor, $global, function () use ($global, $clinic, $plan, $duration, $reason, $actor) {
            $this->lockRequestTarget($plan, $clinic, $duration);
            $this->lockSubscriptionHistory($clinic);
            $this->authorizeLocked($clinic, $actor, $global);
            $subscriptions = $global ? $this->subscriptionModel : new ClinicSubscriptionModel($this->db);
            $current = $subscriptions->getCurrentSubscription($clinic);
            if (!$global && !ClinicSubscriptionModel::evaluateStanding($current)['is_valid']) {
                throw new \RuntimeException('NO_ACTIVE_SUBSCRIPTION');
            }
            $requests = $global ? $this->planRequestModel : new PlanRequestModel($this->db);
            $id = $requests->insert([
                'clinic_id' => $clinic, 'current_plan_id' => $current['plan_id'] ?? null,
                'requested_plan_id' => $plan, 'requested_duration' => $duration,
                'status' => 'pending', 'requested_by' => $actor,
            ]);
            if (!$id || $this->db->affectedRows() !== 1) {
                throw new \RuntimeException('REQUEST_INSERT_FAILED');
            }
            $metadata = ['request_id' => (int) $id, 'clinic_id' => $clinic, 'requested_plan_id' => $plan, 'duration' => $duration];
            if ($global) {
                $this->auditRequest('create', $actor, $metadata);
            } else {
                if ($reason !== null && !is_string($reason)) {
                    throw new \RuntimeException('INVALID_REASON');
                }
                $metadata['reason'] = trim($reason ?? '');
                $audit = (new PlanAuditModel($this->db))->insert([
                    'clinic_id' => $clinic, 'actor_user_id' => $actor, 'action_key' => 'plan_request',
                    'reason_code' => 'PLAN_REQUEST', 'created_at' => ClinicSubscriptionModel::nowUtc(),
                    'meta_json' => json_encode($metadata, JSON_THROW_ON_ERROR),
                ]);
                if (!$audit || $this->db->affectedRows() !== 1) {
                    throw new \RuntimeException('AUDIT_LOG_FAILED');
                }
            }
            return ['success' => true, 'code' => 'plan_request_created', 'request_id' => (int) $id];
        });
    }

    public function rejectPlanRequest(int $id, mixed $reason): array
    {
        $actor = self::positiveId(session()->get('user_id'));
        return $this->requestTransaction($actor, true, function () use ($id, $actor, $reason) {
            if (!is_string($reason) || trim($reason) === '' || mb_strlen(trim($reason)) > 255) {
                throw new \RuntimeException('INVALID_DECISION_REASON');
            }
            $request = $this->lockRequest($id, ['pending']);
            $clinic = (int) $request['clinic_id'];
            $this->lockClinic($clinic);
            $this->authorizeLocked($clinic, $actor, true);
            if (!$this->planRequestModel->where('status', 'pending')->update($id, [
                'status' => 'rejected', 'reviewed_by' => $actor,
                'reviewed_at' => ClinicSubscriptionModel::nowUtc(), 'decision_reason' => trim($reason),
            ]) || $this->db->affectedRows() !== 1) {
                throw new \RuntimeException('REQUEST_UPDATE_FAILED');
            }
            $this->auditRequest('reject', $actor, ['request_id' => $id, 'clinic_id' => $request['clinic_id']]);
            return ['success' => true, 'code' => 'plan_request_rejected'];
        });
    }

    public function deletePlanRequest(int $id): array
    {
        $actor = self::positiveId(session()->get('user_id'));
        return $this->requestTransaction($actor, true, function () use ($id, $actor) {
            $request = $this->lockRequest($id, ['approved', 'rejected']);
            $clinic = (int) $request['clinic_id'];
            $this->lockClinic($clinic);
            $this->authorizeLocked($clinic, $actor, true);
            if (!$this->planRequestModel->where('status', $request['status'])->delete($id)
                || $this->db->affectedRows() !== 1) {
                throw new \RuntimeException('REQUEST_DELETE_FAILED');
            }
            $this->auditRequest('delete', $actor, ['request_id' => $id, 'clinic_id' => $request['clinic_id'], 'status' => $request['status']]);
            return ['success' => true, 'code' => 'plan_request_deleted'];
        });
    }

    private function auditRequest(string $action, int $actor, array $metadata): void
    {
        $suffix = $action === 'create' ? '' : '/' . $metadata['request_id'] . '/' . $action;
        if (!$this->auditService->logEvent('plan_request_' . $action, [
            'actor_user_id' => $actor, 'route' => '/controlplane/plan-requests' . $suffix,
            'method' => 'POST', 'metadata' => $metadata,
        ], true)) {
            throw new \RuntimeException('AUDIT_LOG_FAILED');
        }
    }

    private function lockRequest(int $id, array $allowed): array
    {
        $row = $this->db->query('SELECT id, status, clinic_id, requested_plan_id, requested_duration FROM plan_requests WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        if (!$row || !in_array($row['status'], $allowed, true)) {
            throw new \RuntimeException('REQUEST_NOT_PENDING');
        }
        return $row;
    }

    private function lockRequestTarget(int $plan, int $clinic, mixed $duration): void
    {
        if (!in_array($duration, ['monthly', 'yearly', 'lifetime'], true)) {
            throw new \RuntimeException('INVALID_DURATION');
        }
        $this->lockClinic($clinic);
        $row = $this->db->query('SELECT status FROM plans WHERE id = ? FOR UPDATE', [$plan])->getRowArray();
        if ($plan <= 0 || ($row['status'] ?? null) !== 'active') {
            throw new \RuntimeException('INVALID_PLAN');
        }
    }

    private function lockReplacement(int $clinic, int $plan, string $duration, int $actor): array
    {
        $this->lockRequestTarget($plan, $clinic, $duration);
        $rows = $this->replacementRows($clinic, true);
        $this->authorizeLocked($clinic, $actor, true);
        return $rows;
    }

    private function replacementRows(int|array $clinic, bool $lock): array
    {
        return $this->db->query(
            "SELECT * FROM clinic_subscriptions WHERE clinic_id IN ? AND status IN ('active', 'paused') ORDER BY id"
            . ($lock ? ' FOR UPDATE' : ''),
            [(array) $clinic]
        )->getResultArray();
    }

    private function authorizeLocked(int $clinic, int $actor, bool $global): void
    {
        // No consistent reads inside the transaction until every authority row is locked.
        SchedulingAuthorityLocks::acquire($this->db, $clinic, [$actor], platform: true, definitions: !$global);
        if ((!$global && self::positiveId(session()->get('active_clinic_id')) !== $clinic)
            || !$this->mayWriteRequest($actor, $global)) {
            throw new \RuntimeException('AUTHORITY_CHANGED');
        }
    }

    private function lockClinic(int $clinic): void
    {
        if ($clinic <= 0 || !$this->db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRowArray()) {
            throw new \RuntimeException('CLINIC_NOT_FOUND');
        }
    }

    private function mayWriteRequest(int $actor, bool $global): bool
    {
        if (ApiRuntimeContext::getUserId() !== null || ApiRuntimeContext::getClinicId() !== null
            || $actor <= 0 || self::positiveId(session()->get('user_id')) !== $actor
            || session()->get('global_mode') !== $global) {
            return false;
        }

        $permissions = new PermissionService($this->db);
        $impersonating = session()->get('is_impersonating') ?? false;
        $target = session()->get('impersonated_clinic_id');
        $clinic = session()->get('active_clinic_id');
        if ($impersonating === true) {
            return !$global && self::positiveId($clinic) > 0
                && self::positiveId($target) === self::positiveId($clinic)
                && $permissions->isSuperAdmin($actor)
                && $permissions->hasPermission($actor, 'settings', 'edit');
        }
        if ($impersonating !== false || $target !== null) {
            return false;
        }
        if (!$global) {
            return self::positiveId($clinic) > 0
                && $permissions->hasPermission($actor, 'settings', 'edit');
        }

        return $clinic === null
            && session()->get('active_clinic_role_id') === null
            && session()->get('active_clinic_membership_id') === null
            && $permissions->isSuperAdmin($actor)
            && $this->planRequestModel->db === $this->db
            && $this->subscriptionModel->db === $this->db
            && $this->auditService->getAuditModel()->db === $this->db;
    }

    private function requestTransaction(int $actor, bool $global, callable $write): array
    {
        $owned = $committing = false;
        try {
            if ($this->db->transDepth !== 0 || !$this->db->transStatus()
                || !$this->mayWriteRequest($actor, $global) || !$this->db->transBegin()) {
                return ['success' => false, 'code' => 'system_error'];
            }
            $owned = true;
            $result = $write();
            if ($this->beforeCommitHook !== null) {
                ($this->beforeCommitHook)($this->db);
            }
            if (!$this->db->transStatus() || $this->db->transDepth !== 1) {
                throw new \RuntimeException('TRANSACTION_FAILED');
            }
            // A failed acknowledgement cannot tell us whether the server committed.
            $committing = true;
            if (!$this->commitPlanRequest()) {
                throw new \RuntimeException('COMMIT_FAILED');
            }
            return $result;
        } catch (\Throwable $e) {
            if ($owned && $this->db->transDepth > 0) {
                try {
                    if (!$this->db->transRollback() || $this->db->transDepth !== 0) {
                        $this->db->close();
                    }
                } catch (\Throwable) {
                    $this->db->close();
                }
            }
            log_message('error', $committing ? 'PLAN_REQUEST_COMMIT_UNCERTAIN' : 'PLAN_REQUEST_FAILED');
            return ['success' => false, 'code' => $committing ? 'commit_uncertain' : $this->resolveErrorCode($e)];
        }
    }

    protected function commitPlanRequest(): bool
    {
        return $this->db->transCommit();
    }

    /**
     * Map internal exception message prefixes to user-safe machine outcome codes.
     */
    protected function resolveErrorCode(\Throwable $e): string
    {
        $msg = $e->getMessage();
        if (str_starts_with($msg, 'MISSING_CONCURRENCY_TOKEN')) {
            return 'missing_concurrency_token';
        }
        if (str_starts_with($msg, 'STALE_STATE')) {
            return 'stale_state';
        }
        if ($msg === 'AUTHORITY_CHANGED') {
            return 'authority_changed';
        }
        if ($msg === 'INVALID_DECISION_REASON') {
            return 'invalid_decision_reason';
        }
        if (str_starts_with($msg, 'INVALID_PLAN')) {
            return 'invalid_plan';
        }
        if (str_starts_with($msg, 'INVALID_DURATION')) {
            return 'invalid_duration';
        }
        if (str_starts_with($msg, 'INVALID_DATES')) {
            return 'invalid_dates';
        }
        if (
            str_starts_with($msg, 'CLINIC_NOT_FOUND')
            || str_starts_with($msg, 'NO_ACTIVE_SUBSCRIPTION')
            || str_starts_with($msg, 'NO_CANCELLABLE_SUBSCRIPTION')
            || str_starts_with($msg, 'NO_UPDATABLE_SUBSCRIPTION')
            || str_starts_with($msg, 'REQUEST_NOT_PENDING')
        ) {
            return 'not_found';
        }

        return 'system_error';
    }

    /**
     * Normalize date inputs from UI into canonical UTC strings with fail-closed DST gap and fold policies.
     */
    public function normalizeDateTime(?string $input, ?string $sourceTimezone = null): ?string
    {
        if ($input === null) {
            return null;
        }

        $input = trim($input);
        if ($input === '') {
            return null;
        }

        $tzName = $sourceTimezone ?: date_default_timezone_get();
        try {
            $sourceTz = new \DateTimeZone($tzName);
        } catch (\Throwable $e) {
            return null;
        }
        $utcTz = new \DateTimeZone('UTC');

        $formats = [
            '!Y-m-d\\TH:i:s',
            '!Y-m-d\\TH:i',
            '!Y-m-d H:i:s',
            '!Y-m-d H:i',
            '!Y-m-d',
            '!Y-m-d\\TH:i:s\\Z',
            '!Y-m-d\\TH:i:sP',
            '!Y-m-d H:i:sP',
        ];

        foreach ($formats as $fmt) {
            $isExplicitTz = str_contains($fmt, 'Z') || str_contains($fmt, 'P');
            $parseTz = $isExplicitTz ? $utcTz : $sourceTz;

            $dt = \DateTimeImmutable::createFromFormat($fmt, $input, $parseTz);
            if ($dt === false) {
                continue;
            }

            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }

            $testFmt = str_replace('!', '', $fmt);
            $formatted = $dt->format($testFmt);
            if ($formatted !== $input && strcasecmp($formatted, $input) !== 0) {
                continue;
            }

            // Ambiguous DST fold check
            if (!$isExplicitTz && $this->isAmbiguousDstFold($dt, $sourceTz)) {
                return null;
            }

            $year = (int) $dt->format('Y');
            if ($year < 1000 || $year > 9999) {
                return null;
            }

            return $dt->setTimezone($utcTz)->format('Y-m-d H:i:s');
        }

        return null;
    }

    public function isAmbiguousDstFold(\DateTimeImmutable $dt, \DateTimeZone $tz): bool
    {
        $ts = $dt->getTimestamp();
        $transitions = $tz->getTransitions($ts - 86400, $ts + 86400);
        if (empty($transitions)) {
            return false;
        }

        $localStr = $dt->format('Y-m-d H:i:s');
        foreach ([-7200, -3600, -1800, 1800, 3600, 7200] as $delta) {
            $altTs = $ts + $delta;
            $altDt = (new \DateTimeImmutable('@' . $altTs))->setTimezone($tz);
            if ($altDt->format('Y-m-d H:i:s') === $localStr) {
                return true;
            }
        }

        return false;
    }

    public function getDb(): ConnectionInterface
    {
        return $this->db;
    }

    public function getAuditService(): ControlPlaneAuditService
    {
        return $this->auditService;
    }
}
