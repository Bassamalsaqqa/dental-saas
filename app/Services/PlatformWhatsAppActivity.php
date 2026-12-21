<?php
declare(strict_types=1);

namespace App\Services;

/** A retry changes the notification. It must never rewrite earlier attempt outcomes. */
final class PlatformWhatsAppActivity
{
    /** Reconcile the operator's specific external test, even without an attempt or outside the recent window. */
    public static function testStatus(int $clinic, int $actor, int $id): ?array
    {
        if ($clinic < 1 || $actor < 1 || $id < 1) return null;
        $row = (new \App\Models\NotificationModel())->withoutTenantScope()
            ->select('notifications.status, notifications.payload_json, notifications.failure_reason,
                a.id AS attempt_id, a.status AS attempt_status, a.error_code')
            ->join('notification_attempts a', 'a.notification_id = notifications.id AND a.clinic_id = notifications.clinic_id
                AND a.channel_type = notifications.channel_type', 'left')
            ->where([
                'notifications.id'=>$id, 'notifications.clinic_id'=>$clinic, 'notifications.channel_type'=>'whatsapp',
                'notifications.recipient_type'=>'external', 'notifications.initiated_by_user_id'=>$actor,
            ])->orderBy('a.id', 'DESC')->first();
        if (!$row || (json_decode((string) $row['payload_json'], true)['control_plane_test'] ?? null) !== true) return null;

        $status = self::outcome($row['status']);
        $attempt = (int) ($row['attempt_id'] ?? 0);
        $attemptStatus = self::outcome($row['attempt_status'] ?? null);
        $failure = self::failure((string) ($row['error_code'] ?? $row['failure_reason'] ?? ''), $attempt ? $attemptStatus : $status);
        return compact('id', 'status', 'attempt', 'attemptStatus', 'failure');
    }

    public static function summarize(array $attempts): array
    {
        $rows = $issues = $counts = [];
        foreach ($attempts as $attempt) {
            $status = self::outcome($attempt['status'] ?? null);
            $current = self::outcome($attempt['notification_status'] ?? null);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $payload = json_decode((string) ($attempt['payload_json'] ?? ''), true);
            $payload = is_array($payload) ? $payload : [];
            $code = trim((string) ($attempt['error_code'] ?? ''));
            $failure = self::failure($code, $status);
            $row = [
                'id'=>(int) $attempt['id'],
                'clinic_id'=>(int) $attempt['clinic_id'],
                'clinic'=>$attempt['clinic_name'] ?? lang('Studio.woUnknownClinic'),
                'notification_id'=>(int) $attempt['notification_id'],
                'recipient'=>self::recipient($attempt),
                'content'=>self::content($payload),
                'status'=>$status,
                'current'=>$current,
                'provider_id'=>$attempt['provider_message_id'] ?? '',
                'time'=>$attempt['created_at'] ?? '',
                'code'=>$code,
                'failure'=>$failure,
                'detail'=>$attempt['error_message'] ?? '',
            ];
            $rows[] = $row;
            if ($failure !== '') $issues[] = $row;
        }
        return compact('rows', 'issues', 'counts');
    }

    public static function outcome(?string $status): string
    {
        $status = strtolower(trim($status ?? ''));
        return in_array($status, [
            'read', 'delivered', 'sent', 'pending', 'processing', 'blocked', 'failed', 'failed_permanent', 'rate_limited',
        ], true) ? $status : 'unknown';
    }

    private static function failure(string $code, string $status): string
    {
        return match (true) {
            // A later receipt can settle this attempt while its earlier diagnostic code remains.
            in_array($status, ['delivered', 'read'], true) => '',
            $code === '131047'=>'Outside',
            $code === 'WHATSAPP_RECIPIENT_OPTOUT'=>'OptedOut',
            $code === WhatsAppCallQuota::EXCEEDED=>'Quota',
            $code === WhatsAppCallQuota::UNAVAILABLE=>'QuotaMissing',
            $status === 'blocked', in_array($code, [
                'WHATSAPP_TENANT_SUSPENDED', 'WHATSAPP_RECIPIENT_UNAVAILABLE', 'WA_RECIPIENT_INVALID',
                'WA_PATIENT_NOT_CONFIGURED', 'WA_PATIENT_IDENTITY_MISSING', 'WA_USER_NOT_CONFIGURED',
                'WA_CHANNEL_CONFIG_MISSING', 'WA_RECIPIENT_MISSING',
            ], true)=>'BlockedLocal',
            ctype_digit($code)=>'ProviderError',
            $code !== '', in_array($status, ['failed', 'failed_permanent', 'rate_limited'], true)=>'Transport',
            default=>'',
        };
    }

    private static function recipient(array $row): array
    {
        $address = trim((string) ($row['recipient_address'] ?? ''));
        if (preg_match('/^\d{8,15}$/D', $address)) $address = '+' . $address;
        $type = $row['recipient_type'] ?? '';
        if ($type === 'patient') {
            $label = trim(($row['patient_first_name'] ?? '') . ' ' . ($row['patient_last_name'] ?? ''));
            if ($label === '') $label = lang('Studio.woPatient') . ' #' . (int) ($row['recipient_id'] ?? 0);
        } else {
            $label = $type === 'external' ? lang('Studio.woExternal') : ($type ?: lang('Studio.woUnknownRecipient'));
        }
        return compact('label', 'address');
    }

    private static function content(array $data): array
    {
        $name = self::text($data['template_name'] ?? null);
        if ($name === '') {
            $message = self::text($data['message'] ?? $data['body'] ?? null);
            return [
                'title'=>lang('Studio.woFreeText'),
                'detail'=>$message !== '' ? mb_strimwidth($message, 0, 120, '…') : lang('Studio.woNoContent'),
            ];
        }
        $source = match ($data['template_source'] ?? '') {
            'fallback'=>'Fallback',
            'trigger_template', 'workflow_trigger'=>'Trigger',
            default=>'Explicit',
        };
        $parts = [];
        $components = $data['template_components'] ?? [];
        foreach (is_array($components) ? $components : [] as $component) {
            if (!is_array($component['parameters'] ?? null)) continue;
            $values = [];
            foreach ($component['parameters'] as $value) {
                $text = self::text($value['text'] ?? $value['payload'] ?? '');
                if ($text !== '') $values[] = $text;
            }
            if ($values) $parts[] = self::text($component['type'] ?? '') . ' · ' . implode(' / ', $values);
        }
        return [
            'title'=>trim($name . ' ' . self::text($data['template_language'] ?? '') . ' · ' . lang('Studio.wo' . $source)),
            'detail'=>$parts ? implode(' | ', $parts) : lang('Studio.woNoParams'),
        ];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
