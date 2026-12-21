<?php

declare(strict_types=1);

namespace App\Libraries;

/** Only display text is translated. The original event codes and audit descriptions stay intact. */
final class ActivityPresentation
{
    // A financial document can be unpaid or an expense. Only a payment event records a payment.
    private const EVENTS = [
        'patient.create' => ['UI.notificationTitlePatientCreate', 'user-plus', 'green'],
        'patient.update' => ['UI.notificationTitlePatientUpdate', 'user-edit', 'blue'],
        'patient.delete' => ['UI.notificationTitlePatientDelete', 'user-times', 'red'],
        'appointment.create' => ['UI.notificationTitleAppointmentCreate', 'calendar-plus', 'blue'],
        'appointment.update' => ['UI.notificationTitleAppointmentUpdate', 'calendar-check', 'purple'],
        'appointment.delete' => ['UI.notificationTitleAppointmentDelete', 'calendar-times', 'red'],
        'appointment.cancel' => ['UI.notificationTitleAppointmentCancel', 'calendar-times', 'red'],
        'examination.create' => ['UI.notificationTitleExaminationCreate', 'stethoscope', 'green'],
        'examination.update' => ['UI.notificationTitleExaminationUpdate', 'clipboard-check', 'blue'],
        'treatment.create' => ['UI.notificationTitleTreatmentCreate', 'tooth', 'green'],
        'treatment.update' => ['UI.notificationTitleTreatmentUpdate', 'edit', 'blue'],
        'treatment.complete' => ['UI.notificationTitleTreatmentComplete', 'check-circle', 'green'],
        'inventory.create' => ['UI.notificationTitleInventoryCreate', 'box', 'green'],
        'inventory.update' => ['UI.notificationTitleInventoryUpdate', 'edit', 'blue'],
        'inventory.low_stock' => ['UI.notificationTitleInventoryLowStock', 'exclamation-triangle', 'yellow'],
        'finance.create' => ['UI.notificationTitleFinanceCreate', 'dollar-sign', 'green'],
        'finance.update' => ['UI.notificationTitleFinanceUpdate', 'edit', 'blue'],
        'finance.delete' => ['UI.notificationTitleFinanceDelete', 'trash-alt', 'red'],
        'finance.payment' => ['Finance.paymentRecorded', 'receipt', 'green'],
        'finance.refund' => ['ActivityLog.refundRecorded', 'undo', 'red'],
        'prescription.create' => ['ActivityLog.prescriptionCreated', 'prescription-bottle-alt', 'indigo'],
        'prescription.update' => ['ActivityLog.prescriptionUpdated', 'edit', 'blue'],
        'prescription.delete' => ['ActivityLog.prescriptionDeleted', 'trash', 'red'],
        'user.create' => ['ActivityLog.userCreated', 'user-plus', 'green'],
        'user.update' => ['ActivityLog.userUpdated', 'user-edit', 'blue'],
        'user.delete' => ['ActivityLog.userDeleted', 'user-times', 'red'],
        'auth.password_reset_failed' => ['UI.notificationTitleAuthPasswordResetFailed', 'unlock-alt', 'red'],
    ];

    private const RECORDS = [
        'patient' => ['patients', 'patient'],
        'appointment' => ['appointments', 'appointment'],
        'treatment' => ['treatments', 'treatment'],
        'examination' => ['examinations', 'examination'],
        'prescription' => ['prescriptions', 'prescription'],
        'inventory' => ['inventory', 'inventory'],
        'supplier' => ['inventory', 'inventory/suppliers'],
        'contract' => ['patients', 'contracts'],
        'finance' => ['finance', 'finance'],
        'user' => ['users', 'users'],
    ];

    /** Maps record types to real detail routes. Only test modules represented on this screen. */
    public static function links(callable $can, ?array $types = null): array
    {
        $links = [];
        foreach (self::RECORDS as $type => [$module, $path]) {
            if (($types === null || in_array($type, $types, true)) && $can($module, 'view')) {
                $links[$type] = base_url($path . '/');
            }
        }
        return $links;
    }

    public static function describe(string $type, string $action, bool $notification = false): array
    {
        $name = $type . '.' . $action;
        if ($name === 'appointment.status') $name = 'appointment.update';
        if (isset(self::EVENTS[$name])) {
            [$key,$icon,$color] = self::EVENTS[$name];
            return ['title'=>lang($key), 'icon'=>'fas fa-' . $icon, 'color'=>$color];
        }
        return [
            'title'=>$notification ? lang('UI.notificationTitleSystemActivity')
                : self::action($action) . ' · ' . self::entity($type),
            'icon'=>'fas fa-cog', 'color'=>'gray',
        ];
    }

    public static function entity(string $type): string
    {
        return match ($type) {
            'appointment', 'patient', 'examination', 'finance', 'treatment', 'inventory' => lang('UI.notificationType' . ucfirst($type)),
            'auth' => lang('UI.notificationTypeSystem'),
            default => self::label('entity', $type),
        };
    }

    public static function action(string $action): string
    {
        return self::label('action', $action);
    }

    public static function platform(string $event): string
    {
        return self::label('event', $event);
    }

    private static function label(string $group, string $code): string
    {
        if (!preg_match('/^[a-z0-9_]+$/D', $code)) return $code;
        $key = 'ActivityLog.' . $group . '_' . $code;
        $label = lang($key);
        return $label === $key ? ucfirst(str_replace('_', ' ', $code)) : $label;
    }

    public static function relativeTime(?string $value): string
    {
        $time = $value ? strtotime($value) : false;
        if ($time === false) return '';
        $elapsed = time() - $time;
        if ($elapsed < 0 || $elapsed >= 86400) return '';
        if ($elapsed < 60) return lang('UI.notificationJustNow');
        $minutes = $elapsed < 3600;
        $count = intdiv($elapsed, $minutes ? 60 : 3600);
        $key = 'UI.notification' . ($minutes ? 'Minute' : 'Hour') . ($count === 1 ? '' : 's') . 'Ago';
        return lang($key, ['count'=>$count]);
    }
}
