<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Exceptions\PageNotFoundException;

/** Use the same short-lived, per-tab redirect mechanism in platform mode, outside any tenant. */
final class PlatformFormResult extends FormRetry
{
    protected static function prefix(object $session): string
    {
        $actor = (int) $session->get('user_id');
        if ($actor < 1 || $session->get('global_mode') !== true || $session->get('is_impersonating')
            || $session->get('active_clinic_id')) {
            throw new PageNotFoundException();
        }
        return "platform_form_{$actor}_";
    }
}
