<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

final class TreasuryWriteGuard
{
    public function __construct(private BaseConnection $db) {}

    public function lockClinicAndAuthorize(int $clinic, int $actor, string $action, bool $definitions = false): void
    {
        $clinicRow = $this->db->query('SELECT id, status FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRowArray();
        if (!$clinicRow || ($clinicRow['status'] ?? '') !== 'active') {
            throw new FinanceSettlementConflict('TRANSFER_UNAUTHORIZED', 403);
        }
        SchedulingAuthorityLocks::acquire($this->db, $clinic, [$actor], platform: session('is_impersonating') === true, definitions: $definitions);
        $this->assertAuthorized($clinic, $actor, $action);
    }

    public function lockedNow(int $clinic): \DateTimeImmutable
    {
        $rows = $this->db->query(
            'SELECT setting_key, setting_value FROM settings WHERE clinic_id = ? AND setting_key IN (?, ?, ?) FOR UPDATE',
            [$clinic, 'date_format', 'time_format', 'timezone']
        )->getResultArray();
        try {
            $formatter = new ClinicWorkflowFormatter(array_column($rows, 'setting_value', 'setting_key'));
            return new \DateTimeImmutable('now', $formatter->timezone);
        } catch (\DomainException) {
            throw new FinanceSettlementConflict('TRANSFER_DATE_INVALID', 409);
        }
    }

    private function assertAuthorized(int $clinic, int $actor, string $action): void
    {
        $access = new PermissionService($this->db);
        if (!$access->allowsClinicWork($actor, $clinic)
            || !$access->hasPermission($actor, 'finance', 'view')
            || !$access->hasPermission($actor, 'finance', $action)) {
            throw new FinanceSettlementConflict('TRANSFER_UNAUTHORIZED', 403);
        }
        $subscription = (new \App\Models\ClinicSubscriptionModel($this->db))
            ->withoutTenantScope()
            ->lockCurrentSubscription($clinic);
        if (!\App\Models\ClinicSubscriptionModel::evaluateStanding($subscription)['is_valid']) {
            throw new FinanceSettlementConflict('TRANSFER_SUBSCRIPTION_INACTIVE', 403);
        }
    }

    public static function requestIp(): ?string
    {
        try {
            $ip = service('request')->getIPAddress();
            return (!is_string($ip) || $ip === '' || $ip === '0.0.0.0') ? null : $ip;
        } catch (\Throwable) {
            return null;
        }
    }
}
