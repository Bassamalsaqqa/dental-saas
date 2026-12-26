<?php

declare(strict_types=1);

namespace App\Libraries;

/** A validated registration held in the operator's session until a slot can be reserved. */
final class BookingPatient
{
    private const PREFIX = 'booking_patient_';

    private function __construct(
        public readonly string $reference,
        public readonly array $fields,
        public readonly bool $sharedPhoneConfirmed,
    ) {}

    public static function stage(array $fields, bool $confirmed): string
    {
        $session = session();
        $keys = array_filter($session->getTempKeys(), static fn($key) => str_starts_with($key, self::PREFIX));
        foreach (array_slice($keys, 0, -7) as $old) {
            $session->removeTempdata($old);
        }
        $ref = 'new-' . bin2hex(random_bytes(16));
        $session->setTempdata(self::PREFIX . $ref, [
            'context'=>StudioContext::marker(), 'fields'=>$fields, 'confirmed'=>$confirmed,
        ], 900);
        return $ref;
    }

    public static function fromSession(mixed $ref): ?self
    {
        if (!is_string($ref) || !preg_match('/^new-[a-f0-9]{32}$/D', $ref)) {
            return null;
        }
        $entry = session()->getTempdata(self::PREFIX . $ref);
        if (!is_array($entry) || ($entry['context'] ?? null) !== StudioContext::marker()
            || !is_array($entry['fields'] ?? null) || !is_bool($entry['confirmed'] ?? null)) {
            return null;
        }
        return new self($ref, $entry['fields'], $entry['confirmed']);
    }

    public function consume(): void
    {
        session()->removeTempdata(self::PREFIX . $this->reference);
    }
}
