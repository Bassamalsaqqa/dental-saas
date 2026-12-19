<?php

declare(strict_types=1);

namespace App\Services;

final class PermissionService
{
    public bool $active = true;
    public function getActionCandidates($action): array
    {
        return $action === 'view' ? ['view', 'read'] : [$action];
    }
    public function getTenantRoleId(int $actor, int $clinic): ?int
    {
        return $this->active && in_array($actor, [42, 43], true) && $clinic === 7 ? 19 : null;
    }
}

final class PlanGuard
{
    public bool $whatsApp = true;
    public bool $reports = true;
    public function allowsWhatsAppSetup(int $clinic): bool { return $clinic === 7 && $this->whatsApp; }
    public function canAccessFinanceReports(int $clinic): bool { return $clinic === 7 && $this->reports; }
}

namespace App\Models;

final class RoleModel
{
    public array $grants = ['appointments.view' => true, 'appointments.create' => true, 'finance.reports' => true];
    public function hasPermission(int $role, string $module, string $action): bool
    {
        return $role === 19 && ($this->grants["$module.$action"] ?? false);
    }
}
