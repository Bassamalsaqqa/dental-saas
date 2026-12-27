<?php

declare(strict_types=1);

namespace App\Services;

final class PermissionService
{
    public array $members = [7 => [42, 43]];
    public bool $active = true;
    public array $grants = ['appointments.view'=>true, 'appointments.create'=>true, 'finance.reports'=>true];
    public function tenantGrants(int $actor, int $clinic): array
    {
        if (!$this->getTenantRoleId($actor, $clinic)) return [];
        $rows = [];
        foreach (array_filter($this->grants) as $key=>$grant) {
            [$module,$action] = explode('.', $key);
            $rows[$module][$action] = $grant;
        }
        return $rows;
    }
    public function getActionCandidates($action): array
    {
        return $action === 'view' ? ['view', 'read'] : [$action];
    }
    public function getTenantRoleId(int $actor, int $clinic): ?int
    {
        return $this->active && in_array($actor, $this->members[$clinic] ?? [], true) ? 19 : null;
    }
}

final class PlanGuard
{
    public int $clinic = 7;
    public bool $whatsApp = true;
    public bool $reports = true;
    public function allowsWhatsAppSetup(int $clinic): bool { return $clinic === $this->clinic && $this->whatsApp; }
    public function canAccessFinanceReports(int $clinic): bool { return $clinic === $this->clinic && $this->reports; }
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

namespace App\Libraries;

final class IonAuth
{
    public bool $authenticated = true;
    public mixed $actor = '42';
    public function loggedIn(): bool { return $this->authenticated; }
    public function getUserId(): mixed { return $this->actor; }
}

namespace CodeIgniter\Session;

interface SessionInterface
{
    public function get(string $key): mixed;
}

namespace App\Models;

final class ClinicUserModel
{
    public ?array $row = ['id' => '51', 'user_id' => '42', 'clinic_id' => '7', 'role_id' => '19', 'status' => 'active'];
    public function getMembership(int $actor, int $clinic): ?array
    {
        return $this->row;
    }
}
