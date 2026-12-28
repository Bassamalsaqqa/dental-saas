<?php

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use App\Models\ClinicModel;
use App\Models\ClinicNotificationChannelModel;
use App\Models\NotificationAttemptModel;
use App\Models\NotificationModel;
use App\Models\PlatformSecretModel;
use App\Models\SettingsModel;
use App\Services\WhatsAppTriggerCatalog;

class ControlPlaneWhatsAppTestSendService
{
    protected ClinicModel $clinicModel;
    protected ClinicNotificationChannelModel $channelModel;
    protected PlatformSecretModel $platformSecretModel;
    protected NotificationModel $notificationModel;
    protected NotificationAttemptModel $attemptModel;
    protected DispatchService $dispatchService;
    protected PlanGuard $planGuard;
    protected WhatsAppTriggerCatalog $triggerCatalog;
    protected WhatsAppTemplateRegistryService $templateRegistry;
    protected SettingsModel $settingsModel;

    public function __construct()
    {
        $this->clinicModel = new ClinicModel();
        $this->channelModel = new ClinicNotificationChannelModel();
        $this->platformSecretModel = new PlatformSecretModel();
        $this->notificationModel = new NotificationModel();
        $this->attemptModel = new NotificationAttemptModel();
        $this->dispatchService = new DispatchService();
        $this->planGuard = new PlanGuard();
        $this->triggerCatalog = new WhatsAppTriggerCatalog();
        $this->templateRegistry = new WhatsAppTemplateRegistryService();
        $this->settingsModel = new SettingsModel();
    }

    /** Resolve the exact payload for a read-only review. No secrets, ledger entry, or driver call. */
    public function review(array $input): array
    {
        $clinicId = (int) ($input['clinic_id'] ?? 0);
        if ($clinicId <= 0) {
            return $this->fail('Clinic is required.');
        }

        $clinic = $this->clinicModel->find($clinicId);
        if (!$clinic) {
            return $this->fail('Selected clinic was not found.');
        }

        $channel = $this->channelModel
            ->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->where('channel_type', 'whatsapp')
            ->first();
        if (!$channel || empty($channel['configured_by_clinic'])) {
            return $this->fail('WhatsApp channel is not configured for the selected clinic.');
        }

        $config = $this->channelModel->decodeConfigRow($channel);
        $sender = WhatsAppClient::clinicSenderId($config ?? []);
        if ($sender === '') {
            return $this->fail('The selected clinic needs a sender number.');
        }

        if (empty($channel['enabled_by_superadmin'])) {
            return $this->fail('WhatsApp is disabled by the platform administrator for the selected clinic.');
        }

        if (empty($channel['validated'])) {
            return $this->fail('WhatsApp channel is saved but not validated yet for the selected clinic.');
        }

        if (!$this->planGuard->isFeatureEnabled($clinicId, 'notifications.whatsapp.enabled', false)) {
            return $this->fail('The selected clinic plan does not allow WhatsApp notifications.');
        }

        $recipient = $this->normalizeTargetNumber((string) ($input['target_number'] ?? ''));
        if ($recipient === null) {
            return $this->fail('Enter a valid WhatsApp number in international format (example: +970599999999) or a valid BSUID/parent BSUID.', 'BadNumber');
        }

        $payloadResult = $this->buildPayload($input, $clinicId);
        if (!$payloadResult['ok']) {
            return $payloadResult;
        }

        return [
            'ok'=>true,
            'clinic'=>$clinic,
            'sender'=>$sender,
            'recipient'=>$recipient,
            'mode'=>$payloadResult['mode'],
            'payload'=>$payloadResult['payload'],
            'revision'=>hash('sha256', serialize([$clinicId, $clinic['name'] ?? '', $sender, $recipient, $payloadResult['payload']])),
        ];
    }

    public function send(array $input, ?int $actorUserId = null, ?string $reviewedRevision = null): array
    {
        $prepared = $this->review($input);
        if (!$prepared['ok']) return $prepared;
        if ($reviewedRevision !== null && !hash_equals($reviewedRevision, $prepared['revision'])) {
            return $this->fail('The reviewed message has changed.', 'Changed');
        }
        $clinic = $prepared['clinic'];
        $clinicId = (int) $clinic['id'];
        $recipient = $prepared['recipient'];
        $secretErrors = $this->validatePlatformSecrets();
        if (!empty($secretErrors)) {
            return $this->fail(implode(' ', $secretErrors));
        }

        // Even the insert acknowledgement can be lost after the ledger accepted the message.
        $notificationId = null;
        try {
            $notificationId = $this->notificationModel->createLedgerEntry([
                'clinic_id' => $clinicId,
                'channel_type' => 'whatsapp',
                'recipient_type' => 'external',
                'recipient_id' => null,
                'recipient_address' => $recipient['address'],
                'payload_json' => json_encode($prepared['payload'] + ['control_plane_test' => true, 'reviewed_sender' => hash('sha256', $prepared['sender'])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => 'pending',
                'failure_reason' => null,
                'initiated_by_user_id' => $actorUserId,
            ]);

            if ((int) $notificationId <= 0) {
                return $this->fail('Failed to create the WhatsApp test notification ledger entry.', 'TestUnknown');
            }

            return $this->dispatchAndVerify($clinicId, (int) $notificationId, $actorUserId, $prepared);
        } catch (\Throwable $error) {
            log_message('error', 'PLATFORM_WA_TEST_UNCONFIRMED {type}', ['type'=>get_class($error)]);
            return (int) $notificationId > 0 ? $this->unconfirmed((int) $notificationId)
                : $this->fail('The test notification could not be confirmed.', 'TestUnknown');
        }
    }

    private function unconfirmed(int $notificationId): array
    {
        return ['notification_id'=>$notificationId] + $this->fail(
            "Test notification #{$notificationId} has no confirmed successful dispatch. Check its status before retrying.",
            'TestUnknown'
        );
    }

    private function dispatchAndVerify(int $clinicId, int $notificationId, ?int $actorUserId, array $prepared): array
    {
        $originalClinicId = ApiRuntimeContext::getClinicId();

        try {
            ApiRuntimeContext::setClinicId($clinicId);
            $summary = $this->dispatchService->dispatchWhatsAppNotification(
                $clinicId,
                (int) $notificationId,
                'cp-whatsapp-test:' . ($actorUserId ?? 'system')
            );
        } finally {
            if ($originalClinicId !== null) {
                ApiRuntimeContext::setClinicId($originalClinicId);
            } else {
                ApiRuntimeContext::clear();
            }
        }

        if ($summary['claimed'] !== 1) {
            return $this->unconfirmed($notificationId);
        }

        $notification = $this->notificationModel
            ->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->where('channel_type', 'whatsapp')
            ->where('id', (int) $notificationId)
            ->first();
        $attempt = $this->attemptModel
            ->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->where('channel_type', 'whatsapp')
            ->where('notification_id', (int) $notificationId)
            ->orderBy('id', 'DESC')
            ->first();

        if (!is_array($notification)) {
            return $this->unconfirmed($notificationId);
        }

        $accepted = ['sent', 'delivered', 'read'];
        if ($summary['sent'] !== 1 || !in_array($notification['status'] ?? null, $accepted, true)
            || !in_array($attempt['status'] ?? null, $accepted, true)) {
            return $this->unconfirmed($notificationId);
        }

        return [
            'ok' => true,
            'clinic' => $prepared['clinic'],
            'recipient' => $prepared['recipient'],
            'notification' => $notification,
            'attempt' => $attempt,
            'send_mode' => $prepared['mode'],
        ];
    }

    private function validatePlatformSecrets(): array
    {
        $errors = [];

        foreach (['wa_access_token', 'wa_app_secret', 'wa_verify_token'] as $secretKey) {
            $value = $this->platformSecretModel->getSecret($secretKey);
            if (!is_string($value) || trim($value) === '') {
                $errors[] = 'Platform secret ' . $secretKey . ' is missing.';
            }
        }

        return $errors;
    }

    private function normalizeTargetNumber(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/[A-Za-z_@]/', $raw)) {
            return [
                'address' => $raw,
                'display' => $raw,
            ];
        }

        $digits = preg_replace('/\D+/', '', $raw);
        if (!is_string($digits) || $digits === '' || strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return [
            'address' => $digits,
            'display' => '+' . $digits,
        ];
    }

    private function buildPayload(array $input, int $clinicId): array
    {
        $mode = strtolower(trim((string) ($input['send_mode'] ?? 'text')));
        if (!in_array($mode, ['text', 'template'], true)) {
            return $this->fail('Invalid send mode.', 'TemplateProblem');
        }

        if ($mode === 'text') {
            $message = trim((string) ($input['message'] ?? ''));
            if ($message === '') {
                return $this->fail('Message body is required for text test sends.', 'MessageRequired');
            }

            return [
                'ok' => true,
                'mode' => 'text',
                'payload' => [
                    'message' => $message,
                ],
            ];
        }

        $templateSource = strtolower(trim((string) ($input['template_source'] ?? 'explicit')));
        if (!in_array($templateSource, ['explicit', 'fallback', 'trigger_template'], true)) {
            return $this->fail('Template source is invalid.', 'TemplateProblem');
        }

        $templateName = trim((string) ($input['template_name'] ?? ''));
        $templateLanguage = trim((string) ($input['template_language'] ?? WhatsAppTemplateRegistryService::FORCED_LANGUAGE));

        if ($templateSource === 'fallback') {
            $fallback = $this->templateRegistry->getGlobalFallbackTemplate();
            $templateName = trim((string) ($fallback['name'] ?? ''));
            $templateLanguage = trim((string) ($fallback['language'] ?? WhatsAppTemplateRegistryService::FORCED_LANGUAGE));
            if ($templateName === '') {
                return $this->fail('The control plane does not have a fallback template configured.', 'MissingTemplate');
            }
        } elseif ($templateSource === 'trigger_template') {
            $triggerKey = trim((string) ($input['trigger_key'] ?? ''));
            $triggerTemplates = $this->templateRegistry->getGlobalTriggerTemplates();
            $triggerConfig = is_array($triggerTemplates[$triggerKey] ?? null) ? $triggerTemplates[$triggerKey] : null;
            if ($triggerConfig === null) {
                return $this->fail('Select a valid workflow trigger template.', 'TemplateProblem');
            }

            $templateName = trim((string) ($triggerConfig['name'] ?? ''));
            $templateLanguage = trim((string) ($triggerConfig['language'] ?? 'ar')) ?: 'ar';
            if ($templateName === '') {
                return $this->fail('The control plane does not have an approved template configured for that trigger.', 'MissingTemplate');
            }

            $templateVars = $this->buildTriggerTemplateVarsFromGuidedInput($clinicId, $triggerConfig, $input);
            $components = $this->buildTriggerTemplateComponents($triggerConfig, $templateVars);

            return [
                'ok' => true,
                'mode' => 'template',
                'payload' => [
                    'workflow_trigger' => $triggerKey,
                    'template_name' => $templateName,
                    'template_language' => $templateLanguage,
                    'template_components' => $components,
                    'template_source' => 'trigger_template',
                ],
            ];
        } elseif ($templateName === '') {
            return $this->fail('Template name is required for template test sends.', 'TemplateProblem');
        }

        if ($templateLanguage === '') {
            $templateLanguage = WhatsAppTemplateRegistryService::FORCED_LANGUAGE;
        }

        $componentsJson = trim((string) ($input['template_components_json'] ?? ''));
        $components = [];
        if ($componentsJson !== '') {
            try {
                $decoded = json_decode($componentsJson, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                return $this->fail('Template components must be valid JSON.', 'JsonInvalid');
            }

            if (!is_array($decoded)) {
                return $this->fail('Template components JSON must decode to an array.', 'JsonInvalid');
            }

            $components = $decoded;
        } else {
            $components = $this->buildGuidedTemplateComponents($input);
        }

        return [
            'ok' => true,
            'mode' => 'template',
            'payload' => [
                'template_name' => $templateName,
                'template_language' => $templateLanguage,
                'template_components' => $components,
                'template_source' => $templateSource,
            ],
        ];
    }

    private function buildTriggerTemplateVarsFromGuidedInput(int $clinicId, array $triggerConfig, array $input): array
    {
        $vars = $this->buildClinicTemplateVars($clinicId);

        $headerText = trim((string) ($input['template_header_text'] ?? ''));
        $headerParamKey = trim((string) ($triggerConfig['header_param_key'] ?? ''));
        if ($headerText !== '' && $headerParamKey !== '') {
            $vars[$headerParamKey] = $headerText;
        }

        $bodyParamsRaw = str_replace(["\r\n", "\r"], "\n", (string) ($input['template_body_params'] ?? ''));
        $bodyParams = array_values(array_filter(array_map(
            static fn(string $line): string => trim($line),
            explode("\n", $bodyParamsRaw)
        ), static fn(string $line): bool => $line !== ''));

        $bodyParamKeys = is_array($triggerConfig['body_param_keys'] ?? null) ? $triggerConfig['body_param_keys'] : [];
        foreach ($bodyParamKeys as $index => $key) {
            $cleanKey = trim((string) $key);
            if ($cleanKey === '' || !array_key_exists($index, $bodyParams)) {
                continue;
            }
            $vars[$cleanKey] = $bodyParams[$index];
        }

        $buttonValue = trim((string) ($input['template_button_value'] ?? ''));
        $buttonParamKey = trim((string) ($triggerConfig['button_param_key'] ?? ''));
        if ($buttonValue !== '' && $buttonParamKey !== '') {
            $vars[$buttonParamKey] = $buttonValue;
        }

        return $vars;
    }

    private function buildClinicTemplateVars(int $clinicId): array
    {
        $vars = [
            'clinic_name' => '',
            'clinic_phone' => '',
            'clinic_address' => '',
        ];

        if ($clinicId <= 0) {
            return $vars;
        }

        $settingsRows = $this->settingsModel
            ->withoutTenantScope()
            ->select('setting_key, setting_value')
            ->where('clinic_id', $clinicId)
            ->whereIn('setting_key', ['clinic_name', 'clinic_phone', 'clinic_address'])
            ->findAll();

        foreach ($settingsRows as $row) {
            $key = (string) ($row['setting_key'] ?? '');
            if (array_key_exists($key, $vars)) {
                $vars[$key] = trim((string) ($row['setting_value'] ?? ''));
            }
        }

        if ($vars['clinic_name'] === '') {
            $clinic = $this->clinicModel->find($clinicId);
            $vars['clinic_name'] = trim((string) ($clinic['name'] ?? ''));
        }

        return $vars;
    }

    private function buildTriggerTemplateComponents(array $triggerConfig, array $templateVars): array
    {
        $components = [];

        $headerParamKey = trim((string) ($triggerConfig['header_param_key'] ?? ''));
        if ($headerParamKey !== '' && array_key_exists($headerParamKey, $templateVars)) {
            $components[] = [
                'type' => 'header',
                'parameters' => [[
                    'type' => 'text',
                    'text' => (string) $templateVars[$headerParamKey],
                ]],
            ];
        }

        $bodyParameters = [];
        foreach (($triggerConfig['body_param_keys'] ?? []) as $key) {
            $cleanKey = trim((string) $key);
            if ($cleanKey === '' || !array_key_exists($cleanKey, $templateVars)) {
                continue;
            }

            $bodyParameters[] = [
                'type' => 'text',
                'text' => (string) $templateVars[$cleanKey],
            ];
        }

        if ($bodyParameters !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => $bodyParameters,
            ];
        }

        $buttonParamKey = trim((string) ($triggerConfig['button_param_key'] ?? ''));
        $buttonType = trim((string) ($triggerConfig['button_type'] ?? ''));
        if ($buttonParamKey !== '' && $buttonType !== '' && array_key_exists($buttonParamKey, $templateVars)) {
            $parameterType = $buttonType === 'url' ? 'text' : 'payload';
            $parameter = ['type' => $parameterType];
            $parameter[$parameterType === 'text' ? 'text' : 'payload'] = (string) $templateVars[$buttonParamKey];

            $components[] = [
                'type' => 'button',
                'sub_type' => $buttonType,
                'index' => ctype_digit((string) ($triggerConfig['button_index'] ?? '0')) ? (string) $triggerConfig['button_index'] : '0',
                'parameters' => [$parameter],
            ];
        }

        return $components;
    }

    private function buildGuidedTemplateComponents(array $input): array
    {
        $components = [];

        $headerText = trim((string) ($input['template_header_text'] ?? ''));
        if ($headerText !== '') {
            $components[] = [
                'type' => 'header',
                'parameters' => [[
                    'type' => 'text',
                    'text' => $headerText,
                ]],
            ];
        }

        $bodyParamsRaw = str_replace(["\r\n", "\r"], "\n", (string) ($input['template_body_params'] ?? ''));
        $bodyParams = array_values(array_filter(array_map(
            static fn(string $line): string => trim($line),
            explode("\n", $bodyParamsRaw)
        ), static fn(string $line): bool => $line !== ''));

        if (!empty($bodyParams)) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(static fn(string $value): array => [
                    'type' => 'text',
                    'text' => $value,
                ], $bodyParams),
            ];
        }

        $buttonValue = trim((string) ($input['template_button_value'] ?? ''));
        if ($buttonValue !== '') {
            $buttonType = strtolower(trim((string) ($input['template_button_type'] ?? 'quick_reply')));
            if (!in_array($buttonType, ['quick_reply', 'url'], true)) {
                $buttonType = 'quick_reply';
            }

            $buttonIndex = trim((string) ($input['template_button_index'] ?? '0'));
            if ($buttonIndex === '' || !ctype_digit($buttonIndex)) {
                $buttonIndex = '0';
            }

            $parameterType = $buttonType === 'url' ? 'text' : 'payload';
            $components[] = [
                'type' => 'button',
                'sub_type' => $buttonType,
                'index' => $buttonIndex,
                'parameters' => [[
                    'type' => $parameterType,
                    $parameterType === 'text' ? 'text' : 'payload' => $buttonValue,
                ]],
            ];
        }

        return $components;
    }

    private function fail(string $message, string $reason = 'SettingError'): array
    {
        return [
            'ok' => false,
            'reason' => $reason,
            'message' => $message,
        ];
    }
}
