<?php

declare(strict_types=1);

namespace App\Libraries;

/** A validated registration held in the operator's session until a slot can be reserved. */
final class BookingPatient
{
    private const PREFIX = 'booking_patient_';
    private const REGISTERED = 'booking_registered_';

    /** A confirmed registration can be handed to booking without directory access. */
    public static function rememberRegistration(int $patientId): void
    {
        $session = session();
        $key = self::REGISTERED . $patientId;
        $entries = array_filter($session->getTempKeys(), static fn($k) =>
            $k !== $key && str_starts_with($k, self::REGISTERED));
        foreach (array_slice($entries, 0, -7) as $old) {
            $session->removeTempdata($old);
        }
        $session->setTempdata($key, StudioContext::marker(), 900);
    }

    public static function registeredHere(int $patientId): bool
    {
        return session()->getTempdata(self::REGISTERED . $patientId) === StudioContext::marker();
    }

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

    /** Only editable intake answers. A shared number must be confirmed again. */
    public function intakeFields(): array
    {
        return array_intersect_key($this->fields, array_flip([
            'phone', 'first_name', 'last_name', 'date_of_birth', 'gender', 'email', 'city',
            'insurance_provider', 'insurance_number', 'notes', 'alert_has_allergies', 'alert_allergies_details',
            'alert_taking_medications', 'alert_medications_details', 'alert_blood_thinners', 'alert_blood_thinners_details',
            'alert_diabetes', 'alert_diabetes_details', 'alert_high_blood_pressure', 'alert_blood_pressure_details',
            'alert_heart_condition', 'alert_heart_condition_details', 'alert_pregnant', 'alert_pregnancy_details',
            'alert_anesthesia_problem', 'alert_anesthesia_problem_details',
        ])) + ['no_phone'=>($this->fields['phone'] ?? null) === null];
    }

    public function consume(): void
    {
        session()->removeTempdata(self::PREFIX . $this->reference);
    }
}
