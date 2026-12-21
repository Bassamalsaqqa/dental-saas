<?php

namespace App\Services;

use App\Models\PatientWhatsAppModel;
use App\Models\WhatsAppOptoutModel;
use CodeIgniter\Database\BaseConnection;

final class PatientWhatsAppContact
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public static function normalize(string $value): ?string
    {
        $value = trim(SettingsService::normalizeToLatinDigits($value));
        if (!preg_match('/^\+?[0-9\s().-]+$/uD', $value)) {
            return null;
        }
        $digits = preg_replace('/[^0-9]/', '', $value);
        return strlen($digits) >= 8 && strlen($digits) <= 15 ? '+'.$digits : null;
    }

    public static function revision(array $patient, ?array $contact): string
    {
        // The workspace also selects two labels from the creating user's record.
        unset($patient['creator_first_name'], $patient['creator_last_name']);
        ksort($patient, SORT_STRING);
        if ($contact !== null) {
            ksort($contact, SORT_STRING);
        }
        return hash('sha256', serialize(['patient-whatsapp', $patient, $contact]));
    }

    public static function changes(?array $current, string $number): array
    {
        $changes = [
            'wa_number' => $number,
            'resolution_status' => 'pending',
            'verified_at' => null,
            'last_error_code' => null,
        ];
        // Provider identifiers belong to the old destination, even on a numberless contact.
        if ($current && self::normalize((string) ($current['wa_number'] ?? '')) !== $number) {
            $changes += ['bsuid' => null, 'parent_bsuid' => null, 'username' => null];
        }
        return $changes;
    }

    public function save(int $clinic, int $id, string $number, string $revision): array
    {
        $db = $this->db;
        $model = new PatientWhatsAppModel($db);
        return $model->withIdentityLock($clinic, static function () use ($model, $db, $clinic, $id, $number, $revision): array {
            // Serialize first registration too, when there is no contact row to lock yet.
            $patients = $db->escapeIdentifiers($db->prefixTable('patients'));
            $contacts = $db->escapeIdentifiers($db->prefixTable('patient_whatsapp'));
            $patient = $db->query("SELECT * FROM $patients WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE",
                [$clinic, $id])->getRowArray();
            $current = $db->query("SELECT * FROM $contacts WHERE clinic_id = ? AND patient_id = ? FOR UPDATE",
                [$clinic, $id])->getRowArray();
            if (!$patient || !hash_equals(self::revision($patient, $current), $revision)) {
                throw new ClinicalRecordChanged();
            }

            $changes = self::changes($current, $number);
            $ok = $current
                ? $model->where('patient_id', $id)->update((int) $current['id'], $changes)
                : $model->insert(['clinic_id' => $clinic, 'patient_id' => $id] + $changes);
            $saved = $ok ? $model->findByPatient($clinic, $id) : null;
            if (!$saved || $saved['wa_number'] !== $number) {
                throw new \RuntimeException('Patient contact could not be saved.');
            }
            // The patient and either address can have independent withdrawal records.
            return [
                'wa_number' => $saved['wa_number'],
                'stopped' => (new WhatsAppOptoutModel($db))->blocksRecipient($clinic, $id, $saved),
                'record_revision' => self::revision($patient, $saved),
            ];
        }, true);
    }
}
