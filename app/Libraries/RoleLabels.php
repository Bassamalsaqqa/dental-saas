<?php

declare(strict_types=1);

namespace App\Libraries;

/** Presentation only. Pass the authorized roles, including inactive assignments, before filtering choices. */
final class RoleLabels
{
    private array $names = [];
    private array $keys = [];
    private array $counts = [];

    /** Stored names and review identities stay untouched. */
    public static function displayName(array $role): string
    {
        $name = (string)$role['name'];
        if (!array_key_exists('clinic_id', $role) || $role['clinic_id'] !== null || (int)($role['is_system'] ?? 0) !== 1) return $name;
        $slug = $role['slug'] ?? '';
        $canonical = \App\Config\Permissions::getDefaultRoles()[$slug]['name'] ?? null;
        return $canonical && strcasecmp(PersonNameSearch::normalize($name), $canonical) === 0 ? lang('UserRole.builtIn_'.$slug) : $name;
    }

    /** Slug and unmodified stored name, for scoped directory searches. */
    public static function matchingDefaults(string $term): array
    {
        $term = PersonNameSearch::normalize($term);
        if ($term === '') return [];
        $matches = [];
        foreach (\App\Config\Permissions::getDefaultRoles() as $slug=>$role) {
            if (mb_stripos(lang('UserRole.builtIn_'.$slug), $term) !== false || mb_stripos($role['name'], $term) !== false) {
                $matches[$slug] = $role['name'];
            }
        }
        return $matches;
    }

    public function __construct(array $roles)
    {
        foreach ($roles as $role) {
            $id = (int) $role['id'];
            $name = self::displayName($role);
            $this->names[$id] = $name;
            $key = mb_strtolower(PersonNameSearch::normalize($name));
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
