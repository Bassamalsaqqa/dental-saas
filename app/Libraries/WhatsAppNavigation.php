<?php
declare(strict_types=1);

namespace App\Libraries;

/** Carry a bounded platform destination, never a caller-provided URL. */
final class WhatsAppNavigation
{
    public const POLICIES = 'controlplane/settings?tab=whatsapp-templates&wa_tab=policies';
    public const AREAS = ['overview', 'activity', 'webhooks', 'optouts', 'send', 'reference'];

    public static function origin(mixed $from, mixed $search = null, mixed $page = null): array
    {
        if ($from === 'policies') {
            $number = is_scalar($page) ? max(1, (int) $page) : 1;
            return ['from'=>'policies', 'q'=>is_string($search) ? mb_substr(trim($search), 0, 100) : '', 'page'=>$number];
        }
        return in_array($from, self::AREAS, true) ? ['from'=>$from] : [];
    }

    public static function clinic(int $id, array $origin): string
    {
        return 'controlplane/clinics/' . $id . ($origin ? '?' . http_build_query($origin) : '') . '#clinic-whatsapp';
    }

    public static function back(int $clinic, array $origin): string
    {
        $from = $origin['from'] ?? 'policies';
        if ($from !== 'policies') {
            return 'controlplane/whatsapp?tab=' . $from . '&clinic_id=' . $clinic;
        }
        unset($origin['from']);
        return self::POLICIES . ($origin ? '&' . http_build_query($origin) : '') . '#policy-' . $clinic;
    }
}
