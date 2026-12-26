<?php

declare(strict_types=1);

namespace App\Libraries;

/** Localized presentation only. Allowed transitions and booking choices remain server decisions. */
final class AppointmentLabels
{
    public const BOOKED = ['scheduled', 'confirmed'];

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

    /** Preserve exact historic states for audit and old links. Use one label at the desk. */
    public static function deskStages(): array
    {
        $booked = lang('UI.appointmentStageBooked');
        return array_map(static fn(string $name): string => match ($name) {
            'Scheduled', 'Confirmed' => $booked,
            default => lang('UI.appointmentStage' . $name),
        }, self::STAGES);
    }

    public static function filters(array $labels, string $selected = ''): array
    {
        $filters = ['booked'=>$labels['scheduled']];
        unset($labels['scheduled'], $labels['confirmed']);
        if (in_array($selected, self::BOOKED, true)) {
            $filters[$selected] = lang('UI.appointmentStatus' . ucfirst($selected));
        }
        return $filters + $labels;
    }

    public static function matches(string $stage, string $filter): bool
    {
        return $filter === 'booked' ? in_array($stage, self::BOOKED, true) : $stage === $filter;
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
