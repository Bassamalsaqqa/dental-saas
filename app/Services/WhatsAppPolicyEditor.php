<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\WhatsAppTenantPolicyModel;

/** Platform policy form. Delivery and quota authorization stay with the existing services. */
final class WhatsAppPolicyEditor
{
    // Match the existing creation defaults. A policy alone never verifies quota history.
    public const LIMITS = [
        'daily_limit'=>50,
        'monthly_limit'=>1000,
        'per_hour_limit'=>20,
        'per_patient_daily_limit'=>3,
        'reminder_lead_time_minutes'=>WhatsAppWorkflowService::DEFAULT_REMINDER_MINUTES,
    ];

    public static function forClinic(int $clinic, array $policy, array $global): array
    {
        return self::state(
            $clinic, $policy, (new WhatsAppTriggerCatalog())->defaultTriggerToggles(),
            (new PlanGuard())->isFeatureEnabled($clinic, 'notifications.whatsapp.enabled', false),
            $global
        );
    }

    public static function state(int $clinic, array $policy, array $defaults, bool $entitled, array $global): array
    {
        $raw = $policy['trigger_toggles_json'] ?? [];
        $stored = is_string($raw) ? json_decode($raw, true) : $raw;
        $readable = is_array($stored);
        if (!$readable) $stored = [];
        $choices = [];
        foreach ($defaults as $key=>$default) {
            $enabled = (int) ($global[$key] ?? $default) === 1;
            $chosen = $stored[$key] ?? $default;
            if (!in_array($chosen, [0, 1, '0', '1', false, true], true)) $readable = false;
            $choices[$key] = [
                'selected'=>(int) $chosen === 1,
                'enabled'=>$enabled,
                'editable'=>$entitled && $enabled,
            ];
        }
        // Include pauses and quota changes, even when the DB timestamp is unchanged within a second.
        $snapshot = [];
        foreach (array_merge(array_keys(self::LIMITS), [
            'id', 'suspended', 'suspended_reason', 'quota_history_verified_at', 'updated_at',
        ]) as $key) {
            $snapshot[$key] = isset($policy[$key]) ? (string) $policy[$key] : null;
        }
        $revision = hash('sha256', serialize([$clinic, $snapshot, $raw, $entitled, $choices]));
        return compact('entitled', 'choices', 'revision', 'readable', 'stored');
    }

    public static function changes(array $state, array $existing, array $input): ?array
    {
        if (!$state['readable'] || ($input['policy_revision'] ?? null) !== $state['revision']) return null;
        $checks = $input['trigger_toggles'] ?? [];
        $editable = array_filter($state['choices'], static fn(array $choice) => $choice['editable']);
        if (!is_array($checks) || count($checks) !== count($editable)) return null;

        // Only explicit, currently editable choices can change. Keep unknown and locked keys intact.
        $values = $state['stored'];
        foreach ($editable as $key=>$_) {
            if (!in_array($checks[$key] ?? null, ['0', '1'], true)) return null;
            $values[$key] = (int) $checks[$key];
        }
        $changes = [];
        if ($values !== $state['stored']) {
            $changes['trigger_toggles_json'] = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        foreach (self::LIMITS as $key=>$default) {
            $number = $input[$key] ?? null;
            if ((!is_string($number) && !is_int($number)) || !ctype_digit((string) $number)
                || (int) $number <= 0 || (int) $number > 4294967295) return null;
            if ($key === 'reminder_lead_time_minutes') {
                $minutes = (int) $number;
                if ($minutes !== WhatsAppWorkflowService::reminderMinutes($minutes)) return null;
                // A legacy out-of-range setting remains stored until its effective time is actually edited.
                if (isset($existing[$key]) && $minutes === WhatsAppWorkflowService::reminderMinutes((int) $existing[$key])) {
                    continue;
                }
            }
            $changes[$key] = (int) $number;
        }
        // Ordinary edits never write the pause or its reason, even from an old page.
        if (array_key_exists('suspended', $input)
            && (!in_array($input['suspended'], ['0','1',0,1], true)
                || (int) $input['suspended'] !== (int) ($existing['suspended'] ?? 0))) return null;
        if (array_key_exists('suspended_reason', $input)
            && $input['suspended_reason'] !== ($existing['suspended_reason'] ?? '')) return null;
        return $changes;
    }

    public static function pauseChange(array $state, array $policy, array $input): ?array
    {
        $pause = $input['suspend'] ?? null;
        $reason = $input['suspended_reason'] ?? '';
        if (!in_array($pause, ['0', '1', 0, 1], true) || !is_string($reason) || mb_strlen($reason) > 255) return null;
        $paused = !empty($policy['suspended']);
        if ($paused && (!isset($state['revision']) || ($input['policy_revision'] ?? null) !== $state['revision'])) return null;
        if (!$pause) {
            if (!$paused || empty($state['readable'])) return null;
            return ['suspended'=>0, 'suspended_reason'=>null];
        }
        return [
            'suspended'=>1,
            'suspended_reason'=>trim($reason) ?: ($policy['suspended_reason'] ?? 'Emergency pause set by superadmin'),
        ];
    }

    /** Lock the clinic before a possible first insert and serialize with both pause and tenant edits. */
    public function save(int $clinic, array $input, bool $emergency = false): array
    {
        $db = db_connect();
        $failed = ['error'=>'psFailed'];
        if ($clinic < 1 || !$db->transStatus() || !$db->transBegin()) return $failed;
        try {
            $parent = $db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRowArray();
            if (!$parent) {
                $db->transRollback();
                return ['error'=>'psPolicyStale'];
            }
            $policy = $db->query('SELECT * FROM whatsapp_tenant_policies WHERE clinic_id = ? FOR UPDATE', [$clinic])
                ->getRowArray() ?? [];
            // A new emergency stop must work even if the trigger registry or entitlement cannot be read.
            $firstPause = $emergency && empty($policy['suspended']) && in_array($input['suspend'] ?? null, ['1', 1], true);
            $state = $firstPause ? [] : self::forClinic($clinic, $policy, (new WhatsAppTemplateRegistryService())->getGlobalTriggerToggles());
            $data = $emergency ? self::pauseChange($state, $policy, $input) : self::changes($state, $policy, $input);
            if (!$data) {
                $db->transRollback();
                $stale = !$firstPause && ($input['policy_revision'] ?? null) !== $state['revision'];
                return ['error'=>$stale ? 'psPolicyStale' : 'psPolicyInvalid'];
            }
            $model = new WhatsAppTenantPolicyModel($db);
            if (!$model->upsertForControlPlane($clinic, $data) || !$db->transStatus()) {
                $db->transRollback();
                return $failed;
            }
            $metadata = ['clinic_id'=>$clinic, 'suspended'=>(int) ($data['suspended'] ?? $policy['suspended'] ?? 0)];
            if (!$emergency) {
                $choices = $state['choices'];
                foreach ($input['trigger_toggles'] ?? [] as $key=>$value) $choices[$key]['selected'] = (bool) $value;
                $metadata['enabled_trigger_count'] = count(array_filter(array_column($choices, 'selected')));
            }
            if (!$db->transCommit()) {
                $db->transRollback();
                return $failed;
            }
            return ['metadata'=>$metadata];
        } catch (\Throwable $error) {
            $db->transRollback();
            log_message('error', 'PLATFORM_POLICY_SAVE_FAILED {type}', ['type'=>get_class($error)]);
            return $failed;
        }
    }
}
