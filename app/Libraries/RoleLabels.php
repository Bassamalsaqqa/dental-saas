<?php

declare(strict_types=1);

namespace App\Libraries;

/** Presentation only. Pass the authorized roles, including inactive assignments, before filtering choices. */
final class RoleLabels
{
    private array $names = [];
    private array $keys = [];
    private array $counts = [];

    public function __construct(array $roles, bool $translateDoctor = false)
    {
        foreach ($roles as $role) {
            $id = (int) $role['id'];
            $name = (string) $role['name'];
            if ($translateDoctor && $role['slug'] === 'doctor' && strcasecmp(trim($name), 'Doctor') === 0) {
                $name = lang('UserRole.doctor');
            }
            $this->names[$id] = $name;
            $key = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
            $this->keys[$id] = $key;
            $scope = (int) $role['clinic_id'];
            $this->counts[$key][$scope] = ($this->counts[$key][$scope] ?? 0) + 1;
        }
    }

    /** A common platform option may serve several clinics. Local names in different clinics never compete. */
    public function name(array $role, ?int $clinic = null, bool $scopeVisible = false): string
    {
        $id = (int) $role['id'];
        $name = $this->names[$id];
        $counts = $this->counts[$this->keys[$id]];
        $scope = (int) $role['clinic_id'];
        $sameScope = $counts[$scope] > 1;
        $otherScope = $scope ? isset($counts[0]) : ($clinic ? isset($counts[$clinic]) : count($counts) > 1);
        if (!$sameScope && !$otherScope) return $name;

        // Keep the distinction visible even when a long name is clipped in a native select.
        $reference = $sameScope ? "\u{2066}#$id\u{2069} · " : '';
        if ($scopeVisible) return $reference . $name;
        $label = $scope ? 'UserRole.clinicScope' : (!empty($role['is_system']) ? 'Studio.roleSystemScope' : 'Studio.rolePlatformScope');
        return lang($label) . ' · ' . $reference . $name;
    }
}
