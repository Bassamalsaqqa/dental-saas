<?php

declare(strict_types=1);

namespace App\Libraries;

/** Read-only appointment evidence; never resolves a room by name or queries its current name. */
final class AppointmentRoomLabel
{
    public static function forAppointment(array $appointment): string
    {
        $id = (int) ($appointment['room_id'] ?? 0);
        $snapshot = trim((string) ($appointment['room_name_snapshot'] ?? ''));
        return $id > 0 ? '#' . $id . ($snapshot !== '' ? ' - ' . $snapshot : '') : $snapshot;
    }
}
