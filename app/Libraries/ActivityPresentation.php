<?php

declare(strict_types=1);

namespace App\Libraries;

/** Only display text is translated. The original event codes and audit descriptions stay intact. */
final class ActivityPresentation
{
    public const FINANCE_REFERENCES = [
        'receipt_id'=>'receipt', 'approval_id'=>'approval',
        'correction_id'=>'correction', 'target_finance_id'=>'target', 'application_id'=>'application',
        'reversal_id'=>'reversal', 'related_payment_id'=>'originalReceipt', 'settlement_request_id'=>'request',
        'source_finance_id'=>'sourceReceipt', 'link_id'=>'receiptLink', 'replacement_link_id'=>'receiptLink',
    ];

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
        if ($notification && $name === 'appointment.status') $name = 'appointment.update';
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
        $fallback = lang($group === 'entity' ? 'ActivityLog.unknownEntity' : 'ActivityLog.unknownEvent');
        if (!preg_match('/^[a-z0-9_]+$/D', $code)) return $fallback;
        $key = 'ActivityLog.' . $group . '_' . $code;
        $label = lang($key);
        return $label === $key ? $fallback : $label;
    }

    public static function code(string $code): string
    {
        return preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,79}$/D', $code) ? $code : '';
    }

    public static function id(mixed $value): ?int
    {
        return (is_string($value) || is_int($value)) && (int) $value > 0 && (string) (int) $value === (string) $value
            ? (int) $value : null;
    }

    public static function metadata(array $row): array
    {
        $data = json_decode((string) ($row['metadata_json'] ?? $row['metadata'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    private static function result(string $event, array $meta): string
    {
        if ($event === 'controlplane_whatsapp_test_send') {
            $status = match ($meta['notification_status'] ?? null) {
                'sent', 'delivered', 'read' => $meta['notification_status'],
                'failed', 'failed_permanent' => 'failed',
                'blocked', 'rate_limited' => 'blocked',
                'processing', 'pending' => 'pending',
                default => 'attempt',
            };
        } elseif (preg_match('/(?:^|_)(?:denied|blocked|forbidden)$/', $event)) {
            $status = 'blocked';
        } elseif (preg_match('/(?:^|_)(?:fail|failed|failure)$/', $event)) {
            $status = 'failed';
        } else {
            $status = match ($meta['result'] ?? null) {
                'denied', 'blocked' => 'blocked',
                'failed', 'failure' => 'failed',
                'pending' => 'pending',
                default => in_array($event, ['onboarding_attempt','surface_get'], true) ? 'attempt' : 'recorded',
            };
        }
        return lang('ActivityLog.' . $status);
    }

    /** Only the exact historical clinic detail route identifies a clinic when a page request lacks metadata. */
    public static function platformClinic(array $row): ?int
    {
        $meta = self::metadata($row);
        if (array_key_exists('clinic_id', $meta)) return self::id($meta['clinic_id']);
        if ($row['event_type'] === 'surface_get' && preg_match('~^/controlplane/clinics/([1-9][0-9]*)$~D', $row['route'] ?? '', $matches)) {
            return self::id($matches[1]);
        }
        return null;
    }

    private static function surface(string $route): string
    {
        $key = match ($route) {
            '/controlplane/dashboard' => 'menuDashboard',
            '/controlplane/clinics' => 'cpClinics',
            '/controlplane/users' => 'cpUsers',
            '/controlplane/settings' => 'cpSettings',
            '/controlplane/plans' => 'cpPlans',
            '/controlplane/plan-requests' => 'cpRequests',
            '/controlplane/operations' => 'cpOperations',
            '/controlplane/whatsapp' => 'cpWhatsAppOps',
            '/controlplane/email-templates' => 'cpTemplates',
            '/controlplane/onboarding/clinic/create' => 'cpOnboarding',
            default => 'cpPlatform',
        };
        return lang('UI.' . $key);
    }

    /** Never pass the general audit payload, request path or stored prose to the client. */
    public static function present(array $row, bool $platform, bool $canInspect = false, array $clinics = [], ?\DateTimeZone $clinicZone = null): array
    {
        $meta = self::metadata($row);
        $type = self::code((string) ($platform ? $row['event_type'] : $row['entity_type']));
        $action = self::code((string) ($platform ? ($row['method'] ?? '') : $row['action']));
        $event = $platform ? $type : $action;
        $id = $platform ? null : self::id($row['entity_id'] ?? null);
        $actorId = $row[$platform ? 'actor_user_id' : 'user_id'] ?? null;
        $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $kiosk = !$platform && array_key_exists('user_id', $row) && $actorId === null
            && $type === 'patient' && $action === 'contract_sign' && ($meta['actor_type'] ?? '') === 'kiosk'
            && array_key_exists('staff_user_id', $meta) && $meta['staff_user_id'] === null;
        $system = $actorId === null && (($meta['actor_type'] ?? '') === 'system' || ($platform && $action === 'CLI')
            || ($meta['audit_context']['channel'] ?? '') === 'cli');
        $actor = match (true) {
            $kiosk => lang('ActivityLog.patientKiosk'),
            $system => lang('ActivityLog.system'),
            !$platform && $type === 'auth' && $action === 'password_reset_failed' => lang('ActivityLog.unknownActor'),
            $name !== '' => $name,
            default => lang('ActivityLog.unknownActor') . (self::id($actorId) ? ' #' . $actorId : ''),
        };
        $ip = (string) ($row[$platform ? 'ip' : 'ip_address'] ?? '');
        if (!filter_var($ip, FILTER_VALIDATE_IP) || trim((string) inet_pton($ip), "\0") === '') $ip = '';

        $config = $platform ? ['title'=>self::platform($type), 'icon'=>'fas fa-history', 'color'=>'gray']
            : self::describe($type, $action);
        $details = [];
        if ($platform) {
            $record = self::platformRecord($row, $event, $meta, $clinics, $details);
        } else {
            $record = ($type === 'inventory' && $action === 'usage' ? lang('ActivityLog.usageRecord') : self::entity($type))
                . ($id ? ' #' . $id : '');
            if ($type === 'finance' && $action === 'receipt_classify' && ($meta['origin'] ?? '') === 'creation') {
                $config['title'] = lang('ActivityLog.advanceRecorded');
            }
            if ($type === 'finance' && $action === 'payment' && self::id($meta['provider_payout_id'] ?? null)) {
                $config['title'] = lang('ActivityLog.providerPayment');
            }
            if ($type === 'auth' && $action === 'password_reset_failed') {
                $reason = match ($meta['reason'] ?? null) {
                    'MULTIPLE_CLINICS'=>'authMultiple', 'SMTP_NOT_CONFIGURED','SMTP_FROM_MISSING'=>'authSetup',
                    'SMTP_SEND_FAILED'=>'authSend', default=>null,
                };
                if ($reason) $details[lang('ActivityLog.reason')] = lang('ActivityLog.' . $reason);
            }
            if ($canInspect) {
                // Only exact, server-emitted templates for an already known event may supply a delta.
                $description = (string) ($row['description'] ?? '');
                if ($type === 'appointment' && $action === 'status'
                    && preg_match('/^Appointment visit stage changed from ([a-z_]+) to ([a-z_]+)(?:; checkout acknowledged \[|$)/D', $description, $stages)) {
                    $meta['stage_before'] = $stages[1];
                    $meta['stage_after'] = $stages[2];
                }
                if (in_array($type, ['treatment','examination','prescription'], true) && $action === 'update'
                    && preg_match('/^Treating doctor #([0-9]+) → #([0-9]+)$/Du', $description, $doctors)) {
                    $config['title'] = lang('ActivityLog.doctorCorrection');
                    self::references($details, $doctors, [1=>'before', 2=>'after']);
                }
                if ($type === 'finance' && $action === 'payment' && isset($row['receipt_amount'])) {
                    $meta['amount_base'] = $row['receipt_amount'];
                }
                self::clinicDetails($details, $type, $action, $meta);
            }
            if (isset($details[lang('ActivityLog.amount')])) {
                $config['title'] .= ' · ' . $details[lang('ActivityLog.amount')];
            }
        }
        $result = self::result($event, $meta);
        if (in_array($meta['result'] ?? null, ['failed','failure','blocked','denied'], true)) {
            $config['title'] = $result . ' · ' . $record;
        }
        $context = $meta['audit_context'] ?? [];
        $channel = match (true) {
            $kiosk => 'patientKiosk', $system => 'system',
            ($context['channel'] ?? null) === 'api' => 'api',
            ($context['channel'] ?? null) === 'cli' => 'system',
            ($context['channel'] ?? $meta['source'] ?? null) === 'web' => 'web',
            default => 'notAvailable',
        };
        $stamp = $row['created_at'] ?? '';
        $zoned = $context['at'] ?? '';
        $formatted = $stamp;
        $offset = '';
        // The SQL timestamp has no zone. Only a matching, valid audit instant proves one.
        if (!$platform && is_string($zoned)
            && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00)$/D', $zoned)
            && str_replace('T', ' ', substr($zoned, 0, 19)) === $stamp) {
            $instant = \DateTimeImmutable::createFromFormat(DATE_ATOM, $zoned);
            if ($instant && $instant->format(DATE_ATOM) === $zoned) {
                $local = $clinicZone ? $instant->setTimezone($clinicZone) : $instant;
                $formatted = $local->format('Y-m-d H:i:s');
                $offset = 'UTC'.$local->format('P');
            }
        }
        return $config + [
            'id'=>$row['id'], 'user_name'=>$actor, 'user_email'=>'', 'entity_id'=>$id, 'entity_type'=>$type,
            'action'=>$action, 'description'=>$config['title'], 'record'=>$record, 'result'=>$result,
            'ip_address'=>$ip, 'user_agent'=>'', 'metadata'=>null, 'details'=>$details,
            'channel'=>lang('ActivityLog.' . $channel), 'created_at'=>$stamp, 'zone'=>$offset,
            'formatted_time'=>$formatted,
        ];
    }

    private static function platformRecord(array $row, string $event, array $meta, array $clinics, array &$details): string
    {
        $clinic = self::platformClinic($row);
        $record = $clinic ? ($clinics[$clinic] ?? lang('ActivityLog.entity_clinic')) . ' #' . $clinic
            : ($event === 'surface_get' ? self::surface($row['route'] ?? '') : lang('ActivityLog.platform'));
        self::references($details, $meta, [
            'invoice_id'=>'invoice', 'payment_id'=>'platformPayment', 'subscription_id'=>'subscription',
            'requested_plan_id'=>'plan', 'admin_user_id'=>'entity_user', 'target_user_id'=>'entity_user', 'request_id'=>'request', 'plan_id'=>'plan', 'room_id'=>'room',
        ]);
        if ($details) $record .= ' · ' . array_key_first($details) . ' #' . reset($details);
        if ($event === 'clinic_member_role_update' || $event === 'membership_role_update') {
            self::references($details, $meta, ['previous_role_id'=>'before', 'new_role_id'=>'after']);
        }
        if ($event === 'subscription_grace') {
            foreach (['before','after'] as $key) {
                if (is_int($meta[$key] ?? null)) $details[lang('ActivityLog.'.$key)] = (string)$meta[$key];
            }
        }
        if ($event === 'subscription_dates_update') {
            foreach (['previous_start_at'=>'startBefore', 'previous_end_at'=>'endBefore',
                'start_at'=>'startAfter', 'end_at'=>'endAfter'] as $key=>$label) {
                if (!array_key_exists($key, $meta)) continue;
                $stamp = $meta[$key];
                if ($stamp === null) {
                    $details[lang('ActivityLog.'.$label)] = lang('ActivityLog.dateUnset');
                } elseif (is_string($stamp) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $stamp)) {
                    $details[lang('ActivityLog.'.$label)] = $stamp.' UTC';
                }
            }
        }
        if ($event === 'subscription_extend') {
            foreach (['previous_end_at'=>'before','new_end_at'=>'after'] as $key=>$label) {
                $stamp = $meta[$key] ?? null;
                if (is_string($stamp) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $stamp)) {
                    $details[lang('ActivityLog.'.$label)] = $stamp;
                }
            }
        }
        if ($event === 'clinic_admin_replaced') {
            self::references($details, $meta, ['previous_user_id'=>'before', 'new_user_id'=>'after']);
        }
        if (in_array($event, ['clinic_admin_replaced','clinic_admin_assigned','clinic_admin_restored','subscription_cancel'], true)) {
            $reason = $meta['reason'] ?? null;
            $generated = ['manual_cancel','Assigned by control-plane operator','Replaced by control-plane operator',
                'Restored by control-plane operator','Restored via control plane UI','Assigned via control plane UI',
                'Replaced via control plane UI','Restored via user profile UI','Designated via user profile UI'];
            if (is_string($reason) && $reason !== '' && !in_array($reason, $generated, true)) {
                $details[lang('ActivityLog.enteredReason')] = $reason;
            }
        }
        if ($event === 'clinic_room_rename') {
            foreach (['before'=>'before', 'changes'=>'after'] as $side=>$label) {
                $room = $meta[$side]['name'] ?? null;
                if (is_string($room)) $details[lang('ActivityLog.' . $label)] = $room;
            }
        }
        if ($event === 'onboarding_fail') {
            $key = match ($meta['reason_code'] ?? null) {
                'PLAN_CHANGED'=>'Studio.planChanged', 'INVALID_PLAN'=>'UI.onboardingInvalidPlan',
                'SUPERADMIN_FORBIDDEN'=>'UI.onboardingSuperadminForbidden', 'USER_INACTIVE'=>'UI.onboardingUserInactive',
                'ACCOUNT_CHANGED'=>'UI.onboardingAccountChanged', 'VALIDATION_FAILED'=>'UI.onboardingInvalidDetails',
                default => 'UI.onboardingFailed',
            };
            $details[lang('ActivityLog.reason')] = lang($key);
        }
        if (in_array($event, ['invoice_paid','invoice_payment'], true)) {
            self::amount($details, $meta['amount'] ?? null, $meta['currency'] ?? null);
        }
        return $record;
    }

    private static function references(array &$details, array $meta, array $labels): void
    {
        foreach ($labels as $field=>$key) {
            if ($id = self::id($meta[$field] ?? null)) $details[lang('ActivityLog.' . $key)] = (string) $id;
        }
    }

    private static function amount(array &$details, mixed $amount, mixed $unit, string $label = 'amount'): void
    {
        if (is_string($unit) && preg_match('/^[A-Z]{3}$/D', $unit) && is_numeric($amount) && is_finite((float) $amount)) {
            $details[lang('ActivityLog.' . $label)] = \App\Services\FinanceWebMoney::amount($amount) . ' ' . $unit;
        }
    }

    private static function clinicDetails(array &$details, string $type, string $action, array $meta): void
    {
        $accounts = ['safe_cash', 'bank', 'undeposited_checks'];
        if ($type === 'finance' && $action === 'commission_difference') {
            if (in_array($meta['choice'] ?? null, ['deduct', 'defer', 'absorb', 'cash', 'bank_transfer'], true)) {
                $details[lang('ActivityLog.action')] = lang('Finance.difference_' . $meta['choice']);
                self::amount($details, $meta['amount'] ?? null, $meta['currency'] ?? null);
                self::amount($details, $meta['difference_before'] ?? null, $meta['currency'] ?? null, 'differenceBefore');
                self::amount($details, $meta['difference_after'] ?? null, $meta['currency'] ?? null, 'differenceAfter');
                if ($meta['choice'] === 'deduct') {
                    self::amount($details, $meta['earnings_before'] ?? null, $meta['currency'] ?? null, 'earningsBefore');
                    self::amount($details, $meta['earnings_after'] ?? null, $meta['currency'] ?? null, 'earningsAfter');
                }
            }
            return;
        }
        if ($type === 'user' && $action === 'commission_basis') {
            foreach (['before','after'] as $key) {
                if (in_array($meta[$key] ?? null,['collected','completed'],true)) {
                    $details[lang('ActivityLog.'.$key)] = lang('Finance.'.$meta[$key]);
                }
            }
            return;
        }
        if ($type === 'finance_period' && in_array($action, ['close','reopen'], true)) {
            foreach (['before','after'] as $key) {
                if (!array_key_exists($key, $meta)) continue;
                if ($meta[$key] === null) $details[lang('ActivityLog.'.$key)] = lang('ActivityLog.allOpen');
                else self::date($details, $meta[$key], $key);
            }
            if ($action === 'reopen' && is_string($meta['reason'] ?? null)) {
                $details[lang('ActivityLog.reason')] = $meta['reason'];
            }
            return;
        }
        if ($type === 'cash_drawer' && $action === 'count') {
            $details[lang('FinanceDay.count')] = !array_key_exists('drawer', $meta) ? lang('FinanceDay.shared')
                : (is_int($meta['drawer']) && $meta['drawer'] > 0 ? lang('FinanceDay.individual') : lang('Finance.unknown'));
            foreach (['opening','expected','counted','difference'] as $key) {
                if (is_numeric($meta[$key] ?? null) && preg_match('/^[A-Z]{3}$/D', $meta['currency'] ?? '')) {
                    $details[lang('FinanceDay.'.$key)] = \App\Services\FinanceWebMoney::amount($meta[$key]).' '.$meta['currency'];
                }
            }
            return;
        }
        if ($type === 'finance_transfer') {
            if ($action === 'transfer_reverse') {
                self::references($details, $meta, [
                    'original_transfer_id' => 'originalTransfer',
                    'compensating_transfer_id' => 'compensatingTransfer',
                ]);
            }
            self::amount($details, $meta['amount'] ?? null, $meta['booked_currency'] ?? null);
            self::enumLabel($details, 'transferType', 'transferType_', $meta['transfer_type'] ?? null,
                ['cash_deposit_to_bank', 'bank_withdrawal_to_safe', 'check_deposit_to_bank', 'internal_transfer']);
            self::enumLabel($details, 'fromAccount', 'account_', $meta['from_account'] ?? null, $accounts);
            self::enumLabel($details, 'toAccount', 'account_', $meta['to_account'] ?? null, $accounts);
            if ($action === 'transfer_reverse') {
                self::date($details, $meta['original_transfer_date'] ?? null, 'originalDate');
            }
            self::date($details, $meta['transfer_date'] ?? null, 'effectiveDate');
            if ($action === 'transfer_reverse' && is_string($meta['reason'] ?? null) && trim($meta['reason']) !== '') {
                $details[lang('ActivityLog.enteredReason')] = $meta['reason'];
            }
            return;
        }
        if ($type === 'finance') {
            self::references($details, $meta, self::FINANCE_REFERENCES);
            $amount = $meta['amount_base'] ?? $meta['amount']
                ?? ($action === 'receipt_classify' ? ($meta['total_amount'] ?? null) : null);
            self::amount($details, $amount, $meta['booked_currency'] ?? null);
            if (in_array($action, ['invoice_credit_applied','invoice_credit_application_returned'], true)) {
                $reference = $meta['target_reference'] ?? null;
                if (is_string($reference) && trim($reference) !== '') {
                    $details[lang('ActivityLog.linkedReference')] = $reference;
                }
                self::amount($details, $meta['due_before'] ?? null, $meta['booked_currency'] ?? null, 'linkedDueBefore');
                self::amount($details, $meta['due_after'] ?? null, $meta['booked_currency'] ?? null, 'linkedDueAfter');
                if ($action === 'invoice_credit_application_returned' && is_string($meta['reason'] ?? null) && trim($meta['reason']) !== '') {
                    $details[lang('ActivityLog.enteredReason')] = $meta['reason'];
                }
            }
            if ($action === 'invoice_correction_issued') {
                foreach (['before','after'] as $side) {
                    self::amount($details, $meta['price_' . $side] ?? null, $meta['booked_currency'] ?? null, $side);
                }
                if (is_string($meta['reason'] ?? null)) $details[lang('ActivityLog.enteredReason')] = $meta['reason'];
            }
            if ($action === 'create' && is_array($meta['invoice_prices'] ?? null)) {
                foreach ($meta['invoice_prices'] as $id => $change) {
                    if (!self::id($id) || !is_array($change)) continue;
                    $prices = [];
                    foreach (['before', 'after'] as $side) {
                        self::amount($prices, $change[$side] ?? null, $meta['invoice_currency'] ?? null, $side);
                    }
                    if (count($prices) === 2) {
                        $details[lang('Finance.invoicePrice') . ' #' . $id] = implode(' · ', array_map(
                            static fn($label, $value) => $label . ' ' . $value, array_keys($prices), $prices
                        ));
                    }
                }
            }
            if ($action === 'create' && \App\Services\FinanceWebMoney::valid($meta['invoice_discount_amount'] ?? null)
                && (float) $meta['invoice_discount_amount'] > 0) {
                self::amount($details, $meta['invoice_discount_amount'], $meta['booked_currency'] ?? null, 'invoiceDiscount');
                $rate = $meta['invoice_discount_percent'] ?? null;
                if (isset($details[lang('ActivityLog.invoiceDiscount')]) && \App\Services\FinanceWebMoney::valid($rate)
                    && (float) $rate > 0 && (float) $rate <= 100) {
                    $details[lang('ActivityLog.invoiceDiscount')] .= ' (' . \App\Services\FinanceWebMoney::amount($rate) . '%)';
                }
            }
            if (in_array($action, ['receipt_apply','receipt_move','receipt_release','void','refund'], true) && is_array($meta['balances'] ?? null)) {
                foreach ($meta['balances'] as $id=>$balance) {
                    if (!self::id($id) || !is_array($balance)) continue;
                    $changes = [];
                    foreach (['before','after'] as $side) {
                        self::amount($changes, $balance[$side] ?? null, $meta['booked_currency'] ?? null, $side);
                    }
                    foreach ($changes as $label=>$value) {
                        $details[lang('ActivityLog.invoice') . ' #' . $id . ' · ' . $label] = $value;
                    }
                }
            }
            if (in_array($action, ['void','refund','write_off','receipt_apply','receipt_move','receipt_release','receipt_classify'], true)) {
                self::amount($details, $meta['due_before'] ?? null, $meta['booked_currency'] ?? null, 'dueBefore');
                self::amount($details, $meta['due_after'] ?? null, $meta['booked_currency'] ?? null, 'dueAfter');
                self::amount($details, $meta['available_before'] ?? null, $meta['booked_currency'] ?? null, 'availableBefore');
                self::amount($details, $meta['available_after'] ?? null, $meta['booked_currency'] ?? null, 'availableAfter');
                self::amount($details, $meta['refunded_after'] ?? null, $meta['booked_currency'] ?? null, 'refundedAfter');
                $classifications = ['patient_advance', 'separate_income'];
                $priorClassification = $action === 'receipt_classify' ? ($meta['previous_classification'] ?? null) : null;
                $hasPriorClassification = is_string($priorClassification) && in_array($priorClassification, $classifications, true);
                if ($hasPriorClassification) {
                    self::enumLabel($details, 'previousClassification', 'classification_', $priorClassification, $classifications);
                }
                self::enumLabel($details, $hasPriorClassification ? 'newClassification' : 'classification', 'classification_',
                    $meta['classification'] ?? null, $classifications);
                self::enumLabel($details, 'paymentMethod', 'paymentMethod_', $meta['payment_method'] ?? null,
                    ['cash', 'card', 'bank_transfer', 'check', 'insurance', 'other']);
                self::enumLabel($details, 'liquidityAccount', 'account_', $meta['liquidity_account'] ?? null, $accounts);
                $receiptDate = $meta['original_receipt_date'] ?? null;
                if (self::validDate($receiptDate)) {
                    $details[lang('ActivityLog.originalReceiptDate')] = $receiptDate;
                } elseif (self::validDate($meta['original_transaction_date'] ?? null)) {
                    $details[lang('ActivityLog.originalReceiptDate')] = $meta['original_transaction_date'];
                }
                self::date($details, $meta['business_date'] ?? $meta['payment_date'] ?? null, 'effectiveDate');
                if (is_array($meta['released_links'] ?? null)) {
                    $released = [];
                    $unit = $meta['booked_currency'] ?? null;
                    foreach ($meta['released_links'] as $link) {
                        if (!is_array($link)) continue;
                        $invId = self::id($link['invoice_id'] ?? null);
                        if (!$invId) continue;
                        $tmp = [];
                        self::amount($tmp, $link['amount'] ?? null, $unit);
                        $released[] = lang('ActivityLog.invoice') . ' #' . $invId
                            . (isset($tmp[lang('ActivityLog.amount')]) ? ' · ' . $tmp[lang('ActivityLog.amount')] : '');
                    }
                    if ($released) {
                        $details[lang('ActivityLog.releasedLinks')] = implode(', ', $released);
                    }
                }
                if (is_string($meta['reason'] ?? null) && trim($meta['reason']) !== '') {
                    $details[lang('ActivityLog.enteredReason')] = $meta['reason'];
                }
            }
            $before = $meta['finance_before'] ?? [];
            $after = $meta['finance_after'] ?? [];
            if (isset($before['amount_original'], $after['amount_original'])
                && ($before['amount_original'] !== $after['amount_original'] || ($before['currency'] ?? null) !== ($after['currency'] ?? null))) {
                foreach (['before'=>$before, 'after'=>$after] as $key=>$snapshot) {
                    self::amount($details, $snapshot['amount_original'], $snapshot['currency'] ?? null, $key);
                }
            }
        }
        if ($type === 'appointment') {
            if ($action === 'status') {
                foreach (['before','after'] as $side) {
                    $stage = $meta['stage_' . $side] ?? null;
                    if (is_string($stage) && ($key = AppointmentLabels::stageKey($stage))) {
                        $details[lang('ActivityLog.' . $side)] = lang($key);
                    }
                }
            }
            if ($action === 'create') self::references($details, $meta, ['rebooked_from'=>'originalVisit']);
            if (($action === 'status' && ($meta['checkout_override'] ?? false) === true || $action === 'schedule_amendment')
                && is_string($meta['reason'] ?? null)) {
                $details[lang('ActivityLog.enteredReason')] = $meta['reason'];
            }
            if (!in_array($action, ['update','reschedule','schedule_amendment'], true)) return;
            foreach (['before','after'] as $side) {
                $snapshot = $meta[$side] ?? [];
                $date = $snapshot['appointment_date'] ?? '';
                $time = $snapshot['appointment_time'] ?? '';
                $parts = [];
                if (is_string($date) && preg_match('/^\d{4}-\d\d-\d\d$/D', $date)) $parts[] = $date;
                if (is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $time)) $parts[] = $time;
                foreach (['duration'=>'duration','room_id'=>'room','provider_user_id'=>'doctor'] as $field=>$label) {
                    if ($id = self::id($snapshot[$field] ?? null)) $parts[] = lang('ActivityLog.' . $label) . ' ' . $id;
                }
                if ($parts) $details[lang('ActivityLog.' . $side)] = implode(' · ', $parts);
            }
        }
    }

    private static function enumLabel(array &$details, string $labelKey, string $prefix, mixed $value, array $allowed): void
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) return;
        $key = 'ActivityLog.' . $prefix . $value;
        $text = lang($key);
        if ($text !== $key) $details[lang('ActivityLog.' . $labelKey)] = $text;
    }

    private static function validDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/D', $value) === 1;
    }

    private static function date(array &$details, mixed $value, string $labelKey): void
    {
        if (self::validDate($value)) {
            $details[lang('ActivityLog.' . $labelKey)] = $value;
        }
    }

    /** Keep integration columns stable. Studio explicitly requests the localized version. */
    public static function csv($handle, array $cells): void
    {
        $safe = array_map(static function ($value): string {
            $text = (string) $value;
            return preg_match('/^[\p{Z}\p{C}]*[=+@\-＝＋＠－]/u', $text) ? "'" . $text : $text;
        }, $cells);
        if (fputcsv($handle, $safe, ',', '"', '') === false) throw new \RuntimeException('Activity export failed');
    }

    public static function readableCsv($handle, ?array $event = null): void
    {
        if (!$event) {
            fwrite($handle, "\xEF\xBB\xBF");
            self::csv($handle, array_map(static fn ($key) => lang('ActivityLog.' . $key),
                ['activityId','time','zone','user','activity','entity','result','ipAddress','channel','details']));
            return;
        }
        $details = [];
        foreach ($event['details'] ?? [] as $label => $value) {
            if (is_string($label) && is_scalar($value) && (string) $value !== '') {
                $details[] = $label . ': ' . $value;
            }
        }
        self::csv($handle, [$event['id'], $event['formatted_time'] ?? $event['created_at'], $event['zone'] ?: lang('ActivityLog.zoneUnknown'),
            $event['user_name'], $event['title'], $event['record'], $event['result'],
            $event['ip_address'] ?: lang('ActivityLog.notAvailable'), $event['channel'],
            implode(' | ', $details)]);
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
