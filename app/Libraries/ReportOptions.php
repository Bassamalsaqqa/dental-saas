<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\AppointmentVisitStageService;

/** The same stored keys drive validation, the correction form and applied scope. */
final class ReportOptions
{
    public const EXAM_TYPES = ['initial', 'periodic', 'emergency', 'follow_up'];
    public const VISIT_TYPES = ['consultation', 'treatment', 'follow_up', 'emergency', 'cleaning', 'checkup'];
    // Treatment records have their own lifecycle, separate from chart and procedure states.
    public const TREATMENT_STATUSES = ['active', 'completed', 'cancelled', 'on_hold'];

    public static function fields(string $report): array
    {
        return match ($report) {
            'examinations' => [
                'examination_type' => ['examinationType', self::EXAM_TYPES],
            ],
            'appointments' => [
                'appointment_status' => ['appointmentStatus', AppointmentVisitStageService::STAGES],
                'appointment_type' => ['appointmentType', self::VISIT_TYPES],
            ],
            'treatments' => [
                'treatment_status' => ['treatmentStatus', self::TREATMENT_STATUSES],
                'treatment_type' => ['treatmentType', array_keys(TreatmentCatalog::all())],
            ],
            default => [],
        };
    }

    public static function labels(string $report): array
    {
        $values = [];
        if ($report === 'overview' || $report === 'appointments') {
            $values['status'] = AppointmentLabels::stages();
            foreach (self::VISIT_TYPES as $key) {
                $values['appointment_type'][$key] = AppointmentLabels::type($key);
            }
        }
        if ($report === 'overview' || $report === 'examinations') {
            foreach (self::EXAM_TYPES as $key) {
                $values['examination_type'][$key] = lang('Examination.type_' . $key);
            }
        }
        if ($report === 'treatments') {
            $values['status'] = lang('Treatment.status_values');
            $values['treatment_type'] = lang('Treatment.procedures') + TreatmentCatalog::all();
        }
        return $values;
    }

    public static function patient(array $patient): string
    {
        $name = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
        $code = trim((string) ($patient['patient_number'] ?? ''));
        return ($name === '' ? '' : $name . ' · ')
            . ($code !== '' ? $code : lang('Studio.patientNumber', ['id'=>$patient['id']]));
    }

    public static function scope(array $filters, ?array $patient, array $labels): array
    {
        if ($filters['report_type'] === 'overview') {
            return $filters['compare_mode'] === 'previous_period'
                ? [lang('TenantMisc.compareMode') => lang('TenantMisc.previousPeriodLabel')] : [];
        }
        $scope = [lang('TenantMisc.patientScope') => $patient ? self::patient($patient) : lang('TenantMisc.allPatients')];
        foreach (self::fields($filters['report_type']) as $field => [$label]) {
            if (($filters[$field] ?? '') === '') continue;
            $key = str_ends_with($field, '_status') ? 'status' : $field;
            $scope[lang('TenantMisc.' . $label)] = $labels[$key][$filters[$field]] ?? $filters[$field];
        }
        return $scope;
    }
}
