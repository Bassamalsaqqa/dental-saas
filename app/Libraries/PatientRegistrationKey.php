<?php

declare(strict_types=1);

namespace App\Libraries;

/** Only a form issued to this operator can start a keyed registration. */
final class PatientRegistrationKey
{
    private const PREFIX = 'patient_intake_key_';

    public static function issue(): string
    {
        $session = session();
        $pending = array_filter($session->getTempKeys(), static fn($key) => str_starts_with($key, self::PREFIX));
        foreach (array_slice($pending, 0, -63) as $old) {
            $session->removeTempdata($old);
        }
        $key = bin2hex(random_bytes(16));
        $session->setTempdata(self::PREFIX . $key, StudioContext::marker(), config('Session')->expiration);
        return $key;
    }

    public static function pending(string $key): bool
    {
        return session()->getTempdata(self::PREFIX . $key) === StudioContext::marker();
    }

    public static function consume(string $key): void
    {
        session()->removeTempdata(self::PREFIX . $key);
    }
}
