<?php

declare(strict_types=1);

namespace App\Libraries;

/** Canonical platform destinations for both the toolbar and the search dialog. */
final class PlatformNavigation
{
    private const GROUPS = [
        'primary' => [
            'dashboard' => ['Studio.deskOverview', 'home', 'overview metrics home الرئيسية نظرة'],
            'clinics' => ['UI.cpClinics', 'clinic', 'tenants customers care العيادات'],
            'users' => ['UI.cpUsers', 'people', 'accounts people المستخدمون المستخدمين حسابات'],
            'whatsapp' => ['Studio.deskWhatsApp', 'message', 'messages delivery واتساب واتس آب الرسائل'],
        ],
        'Studio.deskAccess' => [
            'onboarding/clinic/create' => ['UI.cpOnboarding', 'plus', 'new clinic تهيئة إضافة عيادة'],
            'roles' => ['UI.menuRoleManagement', 'shield', 'access permissions صلاحيات الأدوار'],
        ],
        'Studio.deskBilling' => [
            'plans' => ['UI.cpPlans', 'chart', 'catalog pricing offers الباقات الخطط'],
            'plan-requests' => ['UI.cpRequests', 'report', 'queue approve change طلبات الاشتراك'],
            'invoices' => ['UI.cpInvoices', 'wallet', 'billing الفواتير الفوترة'],
        ],
        'Studio.deskAdmin' => [
            'settings' => ['UI.cpSettings', 'settings', 'configuration policy إعدادات اعدادات'],
            'operations' => ['UI.cpOperations', 'chart', 'audit activity logs العمليات'],
            'activity-log' => ['UI.cpSystemActivity', 'clock', 'audit logs history سجل النشاط'],
        ],
    ];

    public static function menu(string $current): array
    {
        if ($current === 'rbac/setup') $current = 'controlplane/roles';
        $groups = [];
        foreach (self::GROUPS as $group => $items) {
            foreach ($items as $path => [$label, $icon]) {
                $url = 'controlplane/' . $path;
                $groups[$group][] = [$url, $label, $icon, $current === $url || str_starts_with($current, $url . '/')];
            }
        }
        $primary = array_shift($groups);
        return [$primary, $groups];
    }

    public static function search(string $query): array
    {
        $links = [];
        foreach (self::GROUPS as $items) {
            foreach ($items as $path => [$label, , $keywords]) {
                $title = lang($label);
                $terms = $title . ' ' . str_replace('-', ' ', $path) . ' ' . $keywords;
                if (mb_stripos($terms, $query) !== false) {
                    $links[] = ['title' => $title, 'url' => 'controlplane/' . $path];
                    if (count($links) >= 5) {
                        return $links;
                    }
                }
            }
        }
        return $links;
    }
}
