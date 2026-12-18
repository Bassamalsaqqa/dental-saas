<?php

namespace App\Services;

final class ClinicLogoReference
{
    /** Parse only the three stored setting formats. Attachment authorization remains clinic scoped. */
    public static function id(mixed $path): ?int
    {
        if (!is_string($path) || !preg_match('~^(?:file/(?:download|inline)/)?([1-9][0-9]*)$~D', $path, $match)
            || (string) (int) $match[1] !== $match[1]) {
            return null;
        }
        return (int) $match[1];
    }
}
