<?php

declare(strict_types=1);

namespace App\Services;

final class WhatsAppOptOutText
{
    public const EVENT_TYPES = ['message:text', 'message:inbound'];

    public static function matches(mixed $body): bool
    {
        if (!is_string($body)) {
            return false;
        }

        // Match whole commands only. A conversation may mention cancellation.
        $text = preg_replace('/\s+/u', ' ', $body);
        return $text !== null && in_array(strtolower(trim($text)), [
            'stop', 'unsubscribe', 'توقف', 'إلغاء الاشتراك', 'الغاء الاشتراك',
        ], true);
    }
}
