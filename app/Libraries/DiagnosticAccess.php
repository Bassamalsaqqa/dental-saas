<?php

namespace App\Libraries;

use CodeIgniter\Exceptions\PageNotFoundException;

final class DiagnosticAccess
{
    // Only direct CLI test fixtures may exercise legacy diagnostics.
    public static function requireTestProcess(): void
    {
        if (PHP_SAPI !== 'cli' || ! defined('ENVIRONMENT') || ENVIRONMENT !== 'testing') {
            throw PageNotFoundException::forPageNotFound();
        }
    }
}
