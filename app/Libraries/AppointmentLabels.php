<?php

declare(strict_types=1);

namespace App\Libraries;

/** Localized presentation only. Allowed transitions and booking choices remain server decisions. */
final class AppointmentLabels
{
    private const STAGES = [
        'scheduled' => 'Scheduled', 'confirmed' => 'Confirmed', 'arrived' => 'Arrived',
        'ready' => 'Ready', 'in_chair' => 'InChair', 'checkout' => 'Checkout',
        'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'NoShow',
    ];

    public static function stageKey(string $status): ?string
    {
        return isset(self::STAGES[$status]) ? 'UI.appointmentStage' . self::STAGES[$status] : null;
    }

    public static function stages(): array
    {
        return array_map(static fn(string $name): string => lang('UI.appointmentStage' . $name), self::STAGES);
    }

    public static function type(string $type): string
    {
        $key = 'Studio.type_' . $type;
        return match ($type) {
            '' => lang('UI.patientGeneral'),
            'consultation', 'treatment', 'follow_up', 'emergency', 'cleaning', 'checkup' =>
                ($label = lang($key)) === $key ? $type : $label,
            default => $type,
        };
    }
}
