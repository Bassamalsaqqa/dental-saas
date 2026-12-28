<?php

namespace App\Services;

use App\Models\SettingsModel;

class WhatsAppTemplateRegistryService
{
    public const SETTINGS_KEY_TRIGGER_TEMPLATES = 'whatsapp_global_trigger_templates';
    public const SETTINGS_KEY_FALLBACK_TEMPLATE = 'whatsapp_global_fallback_template';
    public const SETTINGS_KEY_TRIGGER_TOGGLES = 'whatsapp_global_trigger_toggles';
    public const FORCED_LANGUAGE = 'ar';
    public const SUGGESTED_FALLBACK_TEMPLATE = 'general_reengagement_ar_v1';
    public const SUGGESTED_FALLBACK_BODY = "مرحباً {{patient_name}}\nيسعدنا تواصلكم مع {{clinic_name}}.\nللحجز أو الاستفسار يرجى التواصل معنا على {{clinic_phone}}.";

    protected SettingsModel $settingsModel;
    protected WhatsAppTriggerCatalog $triggerCatalog;

    public function __construct()
    {
        $this->settingsModel = new SettingsModel();
        $this->triggerCatalog = new WhatsAppTriggerCatalog();
    }

    public function getGlobalConfig(): array
    {
        return [
            'trigger_templates' => $this->getGlobalTriggerTemplates(),
            'fallback_template' => $this->getGlobalFallbackTemplate(),
            'trigger_toggles' => $this->getGlobalTriggerToggles(),
        ];
    }

    private const SECTIONS = [
        'rollout'=>[self::SETTINGS_KEY_TRIGGER_TOGGLES],
        'templates'=>[self::SETTINGS_KEY_TRIGGER_TEMPLATES, self::SETTINGS_KEY_FALLBACK_TEMPLATE],
    ];

    private static function revision(string $section, array $values): string
    {
        $state = [];
        foreach (self::SECTIONS[$section] as $key) {
            if (array_key_exists($key, $values)) {
                if (!is_array($values[$key])) return '';
                $state[$key] = $values[$key];
            }
        }
        return hash('sha256', serialize([$section, $state]));
    }

    /** Pair the form with the exact stored values from one read. */
    public function editor(): array
    {
        $values = $this->settingsModel->globalValues(array_merge(...array_values(self::SECTIONS)));
        return [
            'config'=>[
                'trigger_templates'=>$this->templates($values[self::SETTINGS_KEY_TRIGGER_TEMPLATES] ?? []),
                'fallback_template'=>$this->fallback($values[self::SETTINGS_KEY_FALLBACK_TEMPLATE] ?? []),
                'trigger_toggles'=>$this->toggles($values[self::SETTINGS_KEY_TRIGGER_TOGGLES] ?? []),
            ],
            'templates'=>self::revision('templates', $values),
            'rollout'=>self::revision('rollout', $values),
        ];
    }

    /** Null indicates a stale form. Both template settings commit together or neither does. */
    public function saveEditor(string $section, string $revision, array $changes): ?bool
    {
        if (!isset(self::SECTIONS[$section]) || $revision === '') return null;
        $db = \Config\Database::connect();
        if (!$this->settingsModel->usesConnection($db) || !$db->transStatus() || !$db->transBegin()) return false;
        try {
            $values = $this->settingsModel->globalValues(self::SECTIONS[$section], true);
            if (!hash_equals(self::revision($section, $values), $revision)) {
                $db->transRollback();
                return null;
            }
            if ($section === 'rollout') {
                $ok = $this->saveGlobalTriggerToggles($changes, $values[self::SETTINGS_KEY_TRIGGER_TOGGLES] ?? []);
            } else {
                $fallback = array_intersect_key($changes['fallback_template'], ['name'=>1, 'reference_body_text'=>1])
                    + ($values[self::SETTINGS_KEY_FALLBACK_TEMPLATE] ?? []);
                $ok = $this->storeTemplates($changes['trigger_templates'], $fallback, $values);
            }
            if ($ok && $db->transStatus() && $db->transCommit()) return true;
        } catch (\Throwable $error) {
            log_message('error', 'PLATFORM_TEMPLATE_SAVE_FAILED {type}', ['type'=>get_class($error)]);
        }
        $db->transRollback();
        return false;
    }

    public function getTriggerReadiness(?array $config = null): array
    {
        $config = $config ?? $this->getGlobalConfig();
        $triggerTemplates = is_array($config['trigger_templates'] ?? null) ? $config['trigger_templates'] : [];
        $triggerToggles = is_array($config['trigger_toggles'] ?? null) ? $config['trigger_toggles'] : [];

        $readiness = [];
        foreach ($this->triggerCatalog->all() as $triggerKey => $meta) {
            $triggerConfig = is_array($triggerTemplates[$triggerKey] ?? null) ? $triggerTemplates[$triggerKey] : [];
            $errors = $this->triggerCatalog->validateTriggerTemplateConfig($triggerKey, $triggerConfig);
            $readiness[$triggerKey] = [
                'enabled' => (int) ($triggerToggles[$triggerKey] ?? ($meta['default_enabled'] ?? 1)) === 1,
                'configured' => trim((string) ($triggerConfig['name'] ?? '')) !== '',
                'valid' => $errors === [],
                'ready' => trim((string) ($triggerConfig['name'] ?? '')) !== '' && $errors === [],
                'errors' => $errors,
            ];
        }

        return $readiness;
    }

    public function validateTriggerTemplates(array $triggerTemplates): array
    {
        $errors = [];

        foreach ($this->triggerCatalog->all() as $triggerKey => $meta) {
            $validationErrors = $this->triggerCatalog->validateTriggerTemplateConfig(
                $triggerKey,
                is_array($triggerTemplates[$triggerKey] ?? null) ? $triggerTemplates[$triggerKey] : []
            );

            if ($validationErrors === []) {
                continue;
            }

            foreach ($validationErrors as $message) {
                $label = service('request')->getLocale() === 'ar' ? lang('Studio.psTrigger_' . $triggerKey) : $meta['label'];
                $errors[] = sprintf('%s: %s', $label, $message);
            }
        }

        return $errors;
    }

    public function getGlobalTriggerToggles(): array
    {
        return $this->toggles($this->settingsModel->getGlobalSetting(self::SETTINGS_KEY_TRIGGER_TOGGLES, []));
    }

    private function toggles(mixed $stored): array
    {
        $defaults = $this->triggerCatalog->defaultTriggerToggles();
        $stored = is_array($stored) ? $stored : [];

        $toggles = [];
        foreach ($defaults as $triggerKey => $default) {
            $toggles[$triggerKey] = (int) ($stored[$triggerKey] ?? $default) === 1 ? 1 : 0;
        }

        return $toggles;
    }

    public function isGlobalTriggerEnabled(string $triggerKey): bool
    {
        // A locally saved choice cannot start a patient workflow by itself.
        return WhatsAppClient::PATIENT_TRANSPORT_ENABLED
            && (int) ($this->getGlobalTriggerToggles()[$triggerKey] ?? 0) === 1;
    }

    public function getGlobalTriggerTemplates(): array
    {
        return $this->templates($this->settingsModel->getGlobalSetting(self::SETTINGS_KEY_TRIGGER_TEMPLATES, []));
    }

    private function templates(mixed $stored): array
    {
        $normalized = $this->triggerCatalog->normalizeTriggerTemplateConfig(is_array($stored) ? $stored : []);

        foreach ($this->triggerCatalog->all() as $triggerKey => $_) {
            $normalized[$triggerKey]['language'] = self::FORCED_LANGUAGE;
        }

        return $normalized;
    }

    public function getGlobalFallbackTemplate(): array
    {
        return $this->fallback($this->settingsModel->getGlobalSetting(self::SETTINGS_KEY_FALLBACK_TEMPLATE, []));
    }

    private function fallback(mixed $stored): array
    {
        $stored = is_array($stored) ? $stored : [];

        return [
            'name' => trim((string) ($stored['name'] ?? '')),
            'language' => self::FORCED_LANGUAGE,
            'components' => is_array($stored['components'] ?? null) ? $stored['components'] : [],
            'suggested_name' => self::SUGGESTED_FALLBACK_TEMPLATE,
            'reference_body_text' => trim((string) ($stored['reference_body_text'] ?? self::SUGGESTED_FALLBACK_BODY)),
        ];
    }

    public function saveGlobalConfig(array $triggerTemplates, array $fallbackTemplate, array $triggerToggles = []): bool
    {
        return $this->saveGlobalTemplates($triggerTemplates, $fallbackTemplate, $triggerToggles);
    }

    public function saveGlobalTemplates(array $triggerTemplates, array $fallbackTemplate, ?array $triggerToggles = null): bool
    {
        $db = \Config\Database::connect();
        if (!$db->transBegin()) {
            return false;
        }
        try {
            $ok = $this->storeTemplates($triggerTemplates, $fallbackTemplate)
                && ($triggerToggles === null || $this->saveGlobalTriggerToggles($triggerToggles));
            if ($ok && $db->transStatus() && $db->transCommit()) {
                return true;
            }
        } catch (\Throwable $error) {
            $db->transRollback();
            throw $error;
        }
        $db->transRollback();
        return false;
    }

    private function storeTemplates(array $triggerTemplates, array $fallbackTemplate, array $existing = []): bool
    {
        $normalizedTriggers = $this->templates($triggerTemplates);
        $normalizedFallback = [
            'name' => trim((string) ($fallbackTemplate['name'] ?? '')),
            'language' => self::FORCED_LANGUAGE,
            'components' => is_array($fallbackTemplate['components'] ?? null) ? $fallbackTemplate['components'] : [],
            'reference_body_text' => trim((string) ($fallbackTemplate['reference_body_text'] ?? self::SUGGESTED_FALLBACK_BODY)),
        ];

        // The editor only owns the catalog fields it renders. Retain additional keys and provider components.
        $prior = $existing[self::SETTINGS_KEY_TRIGGER_TEMPLATES] ?? [];
        foreach ($this->triggerCatalog->all() as $key=>$_) {
            if (is_array($prior[$key] ?? null)) $normalizedTriggers[$key] += $prior[$key];
        }
        $normalizedTriggers += $prior;
        $normalizedFallback += $existing[self::SETTINGS_KEY_FALLBACK_TEMPLATE] ?? [];

        return $this->settingsModel->setGlobalSetting(
            self::SETTINGS_KEY_TRIGGER_TEMPLATES,
            $normalizedTriggers,
            'json',
            'Global WhatsApp trigger templates managed by control plane.'
        ) && $this->settingsModel->setGlobalSetting(
            self::SETTINGS_KEY_FALLBACK_TEMPLATE,
            $normalizedFallback,
            'json',
            'Global WhatsApp fallback template managed by control plane.'
        );
    }

    public function saveGlobalTriggerToggles(array $triggerToggles, array $existing = []): bool
    {
        $normalizedToggles = [];
        foreach ($this->triggerCatalog->defaultTriggerToggles() as $triggerKey => $default) {
            $normalizedToggles[$triggerKey] = (int) ($triggerToggles[$triggerKey] ?? $default) === 1 ? 1 : 0;
        }

        return $this->settingsModel->setGlobalSetting(
            self::SETTINGS_KEY_TRIGGER_TOGGLES,
            $normalizedToggles + $existing,
            'json',
            'Global WhatsApp trigger master switches managed by control plane.'
        );
    }
}
