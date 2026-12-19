<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use App\Libraries\IonAuth;
use App\Models\PatientModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

final class PatientMedicalAlerts
{
    private const FIELDS = [
        'alert_has_allergies' => ['alert_allergies_details', 'UI.patientAllergies'],
        'alert_taking_medications' => ['alert_medications_details', 'UI.patientTakingMedications'],
        'alert_blood_thinners' => ['alert_blood_thinners_details', 'UI.patientTakingBloodThinners'],
        'alert_diabetes' => ['alert_diabetes_details', 'UI.patientDiabetes'],
        'alert_high_blood_pressure' => ['alert_blood_pressure_details', 'UI.patientHighBloodPressure'],
        'alert_heart_condition' => ['alert_heart_condition_details', 'UI.patientHeartCondition'],
        'alert_pregnant' => ['alert_pregnancy_details', 'UI.patientPregnant'],
        'alert_anesthesia_problem' => ['alert_anesthesia_problem_details', 'UI.patientAnesthesiaProblem'],
    ];

    public function __construct(private ?BaseConnection $db = null)
    {
    }

    /** Format an already authorized patient row for the workspace or clinical read. */
    public static function active(array $patient): array
    {
        $alerts = [];
        foreach (self::FIELDS as $flag => [$detail, $label]) {
            if (!empty($patient[$flag])) {
                $alerts[] = ['label' => lang($label), 'details' => $patient[$detail] ?? ''];
            }
        }
        return $alerts;
    }

    public function canRead(): bool
    {
        return $this->authorizedClinicId() !== null;
    }

    private function authorizedClinicId(): ?int
    {
        try {
            $session = session();
            if ($session->get('global_mode') !== false
                || !in_array($session->get('is_impersonating'), [null, false], true)
                || $session->get('impersonated_clinic_id') !== null
                || ApiRuntimeContext::getUserId() !== null || ApiRuntimeContext::getClinicId() !== null) {
                return null;
            }

            $auth = new IonAuth();
            $actor = $auth->loggedIn() ? ClinicSchedulingSettings::positiveInt($auth->getUserId()) : null;
            $clinic = ClinicSchedulingSettings::positiveInt($session->get('active_clinic_id'));
            if (!$actor || !$clinic) {
                return null;
            }

            // One fresh active-membership and grant lookup per decision, including action aliases.
            $this->db ??= Database::connect();
            $permissions = new PermissionService($this->db);
            $grants = $permissions->getUserPermissions($actor);
            $has = static fn (string $module, string $action): bool =>
                (bool) array_intersect($permissions->getActionCandidates($action), array_keys($grants[$module] ?? []));
            if (!$has('patients', 'view')) {
                return null;
            }
            foreach (['examinations', 'prescriptions', 'treatments'] as $module) {
                if ($has($module, 'view') || $has($module, 'create') || $has($module, 'edit')) {
                    return (new ProviderDirectoryService($this->db))->findBookable($clinic, $actor) ? $clinic : null;
                }
            }
        } catch (\Throwable $e) {
            log_message('error', 'Clinical alert authorization unavailable: exception={exception}', ['exception' => get_class($e)]);
        }
        return null;
    }

    /** Empty answers do not establish that a medical assessment took place. */
    public function read(int $patientId): ?array
    {
        if ($patientId <= 0 || ($clinic = $this->authorizedClinicId()) === null) {
            return null;
        }
        return $this->patient($clinic, $patientId);
    }

    /** Null hides the whole panel. An authorized view can also have no selection or no readable assessment. */
    public function forView(?int $patientId): ?array
    {
        $clinic = $this->authorizedClinicId();
        if (!$clinic) return null;
        return ['patient' => $patientId ? $this->patient($clinic, $patientId) : null];
    }

    private function patient(int $clinic, int $patientId): ?array
    {
        try {
            $flags = array_keys(self::FIELDS);
            $texts = ['medical_history', 'allergies', ...array_column(self::FIELDS, 0)];
            $patient = (new PatientModel($this->db))->select([...$flags, ...$texts])
                ->forClinic($clinic)->where('id', $patientId)
                ->where('status', 'active')->where('deleted_at', null)->first();
            if (!$patient) {
                return null;
            }
            foreach ($flags as $flag) {
                if (!in_array($patient[$flag] ?? null, [0, 1, '0', '1'], true)) {
                    return null;
                }
            }
            foreach ($texts as $field) {
                $text = $patient[$field] ?? '';
                if (!array_key_exists($field, $patient) || !is_string($text) || !preg_match('//u', $text)) {
                    return null;
                }
            }

            return [
                'patient_id' => $patientId,
                'alerts' => self::active($patient),
                'medical_history' => $patient['medical_history'] ?? '',
                'allergies' => $patient['allergies'] ?? '',
            ];
        } catch (\Throwable $e) {
            log_message('error', 'Clinical alerts unavailable: exception={exception}', ['exception' => get_class($e)]);
            return null;
        }
    }
}
