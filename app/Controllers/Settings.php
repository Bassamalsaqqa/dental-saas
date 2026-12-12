<?php

namespace App\Controllers;

use App\Models\ClinicModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\PlatformSecretModel;
use App\Models\PlanAuditModel;
use App\Models\PlanModel;
use App\Models\PlanRequestModel;
use App\Models\SettingsModel;
use App\Models\WhatsAppTenantPolicyModel;
use App\Services\SettingsService;
use App\Services\PlanGuard;
use App\Services\WhatsAppTemplateRegistryService;
use App\Services\WhatsAppTriggerCatalog;

class Settings extends BaseController
{
    protected $settingsModel;
    protected $settingsService;
    protected WhatsAppTriggerCatalog $whatsAppTriggerCatalog;
    protected WhatsAppTemplateRegistryService $whatsAppTemplateRegistry;

    public function __construct()
    {
        $this->settingsModel = new SettingsModel();
        $this->settingsService = service('settings');
        $this->whatsAppTriggerCatalog = new WhatsAppTriggerCatalog();
        $this->whatsAppTemplateRegistry = new WhatsAppTemplateRegistryService();
    }

    /**
     * Deep-link Aliases for Consolidated Settings (P5-09a-Tabs)
     */
    public function update()
    {
        return redirect()->to('/settings')->with('error', 'Use the section-specific settings forms to save changes.');
    }

    public function email() { return $this->index('email'); }
    public function sms() { return $this->index('sms'); }
    public function whatsapp() { return $this->index('whatsapp'); }
    public function channels() { return $this->index('channels'); }
    public function kiosk() { return $this->index('kiosk'); }
    public function backup()
    {
        return redirect()->to('/settings?tab=backup');
    }

    public function security()
    {
        return redirect()->to('/settings?tab=system');
    }

    /**
     * Main Settings Hub (Consolidated)
     */
    public function index($activeTab = 'clinic')
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) return redirect()->to('/dashboard');

        [$tab, $subtab] = self::resolveSection(
            $this->request->getGet('tab') ?? $activeTab,
            $this->request->getGet('subtab')
        );
        $settings = $this->getSettings();
        $data = match ($tab) {
            'hours' => [
                'max_booking_chair_count' => $this->getMaxBookingChairs(),
                'provider_settings' => $this->providerSettingsContext((int) $clinicId),
                'room_settings' => (new \App\Services\ClinicRoomLifecycleService())->context((int) $clinicId),
            ],
            'kiosk' => [
                'clinic_uuid' => (new ClinicModel())->find($clinicId)['uuid'] ?? '',
                'kiosk_pin_set' => !empty($settings['kiosk_pin_hash'] ?? ''),
                'kiosk_feature_enabled' => (new PlanGuard())->isFeatureEnabled($clinicId, 'kiosk.enabled', false),
            ],
            'subscription' => $this->subscriptionContext((int) $clinicId),
            'communications' => $this->communicationsContext((int) $clinicId, $subtab),
            default => [],
        };

        return $this->view('settings/index', $data + [
            'title' => 'System Settings',
            'settings' => $settings,
            'active_tab' => $tab,
            'active_subtab' => $subtab,
        ]);
    }

    private static function resolveSection(mixed $tab, mixed $subtab): array
    {
        // Legacy links and the settings navigation must select the same data and partial.
        $channels = ['channels', 'email', 'sms', 'whatsapp', 'alerts', 'notifications'];
        if (in_array($tab, $channels, true)) {
            $subtab = $tab;
            $tab = 'communications';
        }
        if (!in_array($subtab, $channels, true)) {
            $subtab = 'channels';
        }
        return [is_string($tab) ? $tab : 'clinic', $subtab === 'notifications' ? 'alerts' : $subtab];
    }

    private function subscriptionContext(int $clinicId): array
    {
        $plans = new PlanModel();
        $subscription = (new ClinicSubscriptionModel())->where('clinic_id', $clinicId)->where('status', 'active')->first();
        return [
            'subscription' => $subscription,
            'subscription_plan' => $subscription ? $plans->find($subscription['plan_id']) : null,
            'plans' => $plans->where('status', 'active')->orderBy('name', 'ASC')->findAll(),
            'latest_plan_request' => (new PlanRequestModel())->where('clinic_id', $clinicId)->orderBy('created_at', 'DESC')->first(),
        ];
    }

    private function communicationsContext(int $clinicId, string $subtab): array
    {
        if ($subtab === 'alerts') {
            return ['notification_settings' => $this->getNotificationSettings()];
        }

        $channelModel = new \App\Models\ClinicNotificationChannelModel();
        if ($subtab === 'email') {
            $config = $channelModel->getConfig($clinicId, 'email') ?? [];
            unset($config['smtp_pass']);
            return ['email_config' => $config];
        }
        if ($subtab === 'sms') {
            return ['sms_config' => $channelModel->getConfig($clinicId, 'sms') ?? []];
        }
        if ($subtab === 'whatsapp') {
            return [
                'wa_config' => $this->normalizeWhatsAppChannelConfig($channelModel->getConfig($clinicId, 'whatsapp') ?? []),
                'wa_policy' => $this->getWhatsAppPolicySettings($clinicId),
                'wa_trigger_catalog' => $this->whatsAppTriggerCatalog->all(),
            ];
        }

        $allChannels = $channelModel->where('clinic_id', $clinicId)->findAll();

        // Fill gaps for UI consistency
        $types = ['email', 'sms', 'whatsapp'];
        $existingTypes = array_column($allChannels, 'channel_type');
        foreach ($types as $type) {
            if (!in_array($type, $existingTypes)) {
                $allChannels[] = [
                    'clinic_id' => $clinicId,
                    'channel_type' => $type,
                    'enabled_by_superadmin' => 0,
                    'configured_by_clinic' => 0,
                    'validated' => 0,
                    'is_virtual' => true
                ];
            }
        }

        $clinics = [];
        $isGlobal = (bool) session()->get('global_mode');
        if ($isGlobal) {
            $clinics = (new ClinicModel())->findAll();
            foreach ($clinics as &$clinic) {
                $clinic['channels'] = $channelModel->where('clinic_id', $clinic['id'])->findAll();
            }
            unset($clinic);
        }
        return ['channels' => $allChannels, 'clinics' => $clinics, 'is_global' => $isGlobal];
    }

    public function requestPlan()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) return redirect()->back()->with('error', 'Clinic context required');

        $planId = $this->request->getPost('plan_id');
        $duration = $this->request->getPost('duration') ?: 'monthly';

        $requestModel = new PlanRequestModel();
        $requestModel->insert([
            'clinic_id' => $clinicId,
            'requested_plan_id' => $planId,
            'requested_duration' => $duration,
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Audit log
        $auditModel = new PlanAuditModel();
        $auditModel->saveAudit([
            'clinic_id' => $clinicId,
            'action' => 'plan_request',
            'details' => [
                'clinic_id' => $clinicId,
                'requested_plan_id' => $planId,
                'duration' => $duration,
            ],
        ]);

        return redirect()->to('/settings')->with('success', 'Plan request submitted.');
    }

    public function updateClinic()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->back()->with('error', 'Clinic context required');
        }

        $rules = [
            'clinic_name' => 'required|min_length[2]|max_length[100]',
            'clinic_address' => 'required|min_length[10]|max_length[500]',
            'clinic_phone' => 'required|min_length[10]|max_length[20]',
            'clinic_email' => 'required|valid_email|max_length[100]',
            'clinic_website' => 'permit_empty|valid_url|max_length[200]',
            'clinic_logo_path' => 'permit_empty|max_length[255]',
            'clinic_tagline' => 'permit_empty|max_length[100]',
            'clinic_logo' => 'permit_empty|is_image[clinic_logo]|mime_in[clinic_logo,image/png,image/jpg,image/jpeg,image/webp]|max_size[clinic_logo,512]|ext_in[clinic_logo,png,jpg,jpeg,webp]',
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $settingsData = [
            'clinic_name' => $this->request->getPost('clinic_name'),
            'clinic_address' => $this->request->getPost('clinic_address'),
            'clinic_phone' => $this->request->getPost('clinic_phone'),
            'clinic_email' => $this->request->getPost('clinic_email'),
            'clinic_website' => $this->request->getPost('clinic_website'),
            'clinic_tagline' => $this->request->getPost('clinic_tagline'),
        ];

        // Handle Secure Logo Upload via StorageService
        $logoFile = $this->request->getFile('clinic_logo');
        $removeLogo = $this->request->getPost('clinic_logo_remove');
        $storageService = service('storage');

        if ($logoFile && $logoFile->isValid() && !$logoFile->hasMoved()) {
            // Delete old logo if exists in file_attachments
            $oldLogoPath = $this->settingsService->get('clinic_logo_path');
            if (!empty($oldLogoPath) && strpos($oldLogoPath, 'file/download/') === 0) {
                $oldAttachmentId = str_replace('file/download/', '', $oldLogoPath);
                $storageService->delete($oldAttachmentId, $clinicId);
            }

            // Store new logo
            $attachment = $storageService->store($logoFile, $clinicId, 'logo');
            $settingsData['clinic_logo_path'] = 'file/download/' . $attachment['id'];
            
        } elseif ($removeLogo) {
            $oldLogoPath = $this->settingsService->get('clinic_logo_path');
            if (!empty($oldLogoPath) && strpos($oldLogoPath, 'file/download/') === 0) {
                $oldAttachmentId = str_replace('file/download/', '', $oldLogoPath);
                $storageService->delete($oldAttachmentId, $clinicId);
            }
            $settingsData['clinic_logo_path'] = '';
        }

        log_message('info', 'Saving clinic settings: event=SETTINGS_CLINIC_SAVE clinic_id={clinic_id} keys={keys}', ['clinic_id' => (int) $clinicId, 'keys' => implode(',', array_keys($settingsData))]);
        
        if ($this->saveSettings($settingsData)) {
            $this->settingsService->reloadSettings();
            return redirect()->to('/settings')->with('success', 'Clinic information updated successfully!');
        } else {
            return redirect()->back()->withInput()->with('error', 'Failed to update clinic information.');
        }
    }

    public function updateSystem()
    {
        $currentSettings = $this->getSettings();

        $rules = [
            'timezone' => 'required',
            'date_format' => 'required|in_list[Y-m-d,m/d/Y,d/m/Y]',
            'time_format' => 'required|in_list[24,12]',
            'ui_language' => 'required|in_list[en,ar]',
            'currency' => 'permit_empty|in_list[ILS,USD,JOD,EUR,GBP]',
            'currency_position' => 'permit_empty|in_list[before,after]',
            'finance_auto_post_inventory_cogs' => 'permit_empty|in_list[0,1]',
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $settingsData = [
            'timezone' => $this->request->getPost('timezone'),
            'date_format' => $this->request->getPost('date_format'),
            'time_format' => $this->request->getPost('time_format'),
            'ui_language' => $this->request->getPost('ui_language'),
            'currency' => (string) ($this->request->getPost('currency') ?: ($currentSettings['currency'] ?? 'ILS')),
            'currency_position' => (string) ($this->request->getPost('currency_position') ?: ($currentSettings['currency_position'] ?? 'before')),
            'finance_auto_post_inventory_cogs' => $this->request->getPost('finance_auto_post_inventory_cogs') !== null
                ? ($this->request->getPost('finance_auto_post_inventory_cogs') ? 1 : 0)
                : (int) ($currentSettings['finance_auto_post_inventory_cogs'] ?? 0),
        ];

        $result = (new \App\Services\ClinicSchedulingConfigurationService())->configureSystem(
            (int) (session()->get('active_clinic_id') ?? 0), $settingsData, (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0)
        );
        if ($result['success']) {
            $this->settingsService->reloadSettings();
            session()->set('ui_locale', (string) $settingsData['ui_language']);
            log_message('info', 'System settings saved successfully');
            $redirectTab = (string) ($this->request->getPost('redirect_tab') ?: 'system');
            $allowedTabs = ['clinic', 'subscription', 'system', 'hours', 'kiosk', 'backup', 'communications'];
            if (!in_array($redirectTab, $allowedTabs, true)) {
                $redirectTab = 'system';
            }
            return redirect()->to('/settings?tab=' . rawurlencode($redirectTab))->with('success', 'System preferences updated successfully!');
        } else {
            log_message('error', 'Failed to save system settings');
            return redirect()->back()->withInput()->with('error', $result['message']);
        }
    }

    /**
     * Quick language switch from header.
     * GET changes the personal session only; CSRF-protected authorized POST may persist the clinic default.
     */
    public function switchLanguage(?string $requestedLocale = null)
    {
        $locale = strtolower(trim((string) ($requestedLocale ?? $this->request->getPost('ui_language') ?? $this->request->getGet('ui_language'))));
        if (!in_array($locale, ['en', 'ar'], true)) {
            return redirect()->to(service('navigation')->localReturnUrl(null, 'settings'))->with('error', 'Invalid language selection.');
        }

        session()->set('ui_locale', $locale);

        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId > 0 && strtolower($this->request->getMethod()) === 'post'
            && $this->permissionService->hasPermission((int) session()->get('user_id'), 'settings', 'edit')) {
            if (!$this->saveSettings(['ui_language' => $locale])) {
                return redirect()->to(service('navigation')->localReturnUrl(null, 'settings'))->with('error', lang('UI.languagePreferenceSaveFailed'));
            }
            $this->settingsService->reloadSettings();
        }

        $returnTo = $this->request->getPost('return_to') ?? $this->request->getGet('return_to');
        return redirect()->to(service('navigation')->languageReturnUrl($returnTo, 'settings'));
    }

    public function updateWorkingHours()
    {
        $input = (array) $this->request->getPost();
        $token = $input['impact_proof_token'] ?? null;
        $impactProof = $token !== null ? [
            'token' => $token,
            'acknowledged' => ($input['acknowledged'] ?? null) === '1',
            'dispositions' => (array) ($input['dispositions'] ?? []),
        ] : null;

        $result = (new \App\Services\ClinicSchedulingConfigurationService())->configureHours(
            (int) (session()->get('active_clinic_id') ?? 0), $input, (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0), $impactProof
        );
        if (!$result['success']) {
            return redirect()->back()->withInput()->with('error', $result['message']);
        }
        $this->settingsService->reloadSettings();
        return redirect()->to(base_url('settings?tab=hours'))->with('success', $result['message']);
    }

    protected function persistSchedulingSettings(array $input): array
    {
        return (new \App\Services\ClinicSchedulingConfigurationService())->configureHours(
            (int) (session()->get('active_clinic_id') ?? 0), $input, (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0)
        );
    }

    public function scheduleImpactEntry()
    {
        return redirect()->to(base_url('settings?tab=hours'));
    }

    public function previewScheduleImpact()
    {
        return $this->reviewSchedule(false);
    }

    public function saveSchedule()
    {
        return $this->reviewSchedule(true);
    }

    private function reviewSchedule(bool $saveIfClear)
    {
        $clinicId = (int) session('active_clinic_id');
        $actorId = (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0);
        $input = (array) $this->request->getPost();
        $targetType = $input['target_type'] ?? null;
        $impact = new \App\Services\ScheduleImpactService();
        try {
            if (!$this->scheduleImpactSessionAllowed() || !is_string($targetType)
                || !in_array($targetType, ['clinic_hours', 'provider_profile', 'room_retirement'], true)) throw new \DomainException('invalidInput');
            if (($input['refresh_preview'] ?? null) === '1') {
                $frozen = $input['proposed_dto_json'] ?? null;
                if (!is_string($frozen)) throw new \DomainException('invalidInput');
                $frozen = json_decode($frozen, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($frozen)) throw new \DomainException('invalidInput');
                $input = $frozen + ($targetType === 'provider_profile' ? ['provider_user_id' => $input['target_id'] ?? null] : []);
            }
            unset($input['target_type'], $input[config('Security')->tokenName]);
            $targetId = null;
            $targetLabel = lang('UI.settingsOperations');
            if ($targetType === 'clinic_hours') {
                $dto = $impact->validateProposedHoursDto($input, $clinicId);
            } elseif ($targetType === 'room_retirement') {
                $dto = $impact->validateRoomRetirementDto($input, $clinicId);
                $targetId = $dto['room_id'];
                $targetLabel = lang('ClinicRooms.retire');
                foreach ((new \App\Services\ClinicRoomLifecycleService())->context($clinicId)['rooms'] as $room) {
                    if ((int) $room['id'] === $targetId) { $targetLabel = $room['name']; break; }
                }
            } else {
                $targetId = \App\Services\ClinicSchedulingSettings::positiveInt($input['provider_user_id'] ?? null);
                $member = null;
                foreach ($this->providerSettingsContext($clinicId)['members'] as $candidate) {
                    if ((int) $candidate['user_id'] === $targetId) { $member = $candidate; break; }
                }
                // Reuse the clinic-scoped active member directory; never reveal a foreign account label.
                if ($member === null) throw new \DomainException('invalidInput');
                $input['is_bookable'] = $input['is_bookable'] ?? '0';
                $input['is_clinician'] = $input['is_clinician'] ?? '0';
                unset($input['provider_user_id']);
                $dto = $impact->validateProposedProfileDto($input);
                $targetLabel = \App\Libraries\ProviderDisplayLabel::forOption($targetId, $member['name']);
            }
            $db=\Config\Database::connect();
            if ($db->transDepth!==0 || !$db->transBegin()) throw new \RuntimeException('Preview transaction failed.');
            $report = $impact->generateReport($db, $clinicId, $targetType, $dto, $targetId, true);
            if (!$db->transStatus() || !$db->transCommit()) throw new \RuntimeException('Preview transaction failed.');
            // The preview route never writes. For a normal save, both writers check again
            // under the clinic lock. A new conflict cannot be saved without its proof.
            $routine = $targetType === 'provider_profile'
                || ($targetType === 'clinic_hours' && ($dto['scheduling_mode'] ?? null)
                    === (new \App\Services\ClinicSchedulingSettings($db))->mode($clinicId));
            if ($saveIfClear && $routine && $report['after_conflicts_count'] === 0) {
                $result = $targetType === 'provider_profile'
                    ? (new \App\Services\ProviderScheduleService())->configureProfile($clinicId, $targetId, $dto, $actorId)
                    : (new \App\Services\ClinicSchedulingConfigurationService())->configureHours($clinicId, $dto, $actorId);
                $back = base_url('settings?tab=hours' . ($targetId ? '&provider_user_id=' . $targetId . '#provider-' . $targetId : ''));
                if (empty($result['success'])) {
                    return redirect()->to($back)->withInput()->with('error', $result['message'] ?? lang('DoctorScheduleSettings.saveFailed'));
                }
                $this->settingsService->reloadSettings();
                return redirect()->to($back)->with('success', lang('DoctorScheduleSettings.saved'));
            }
            $token = $impact->issueProof($clinicId, $actorId, $targetType, $dto, $report, $targetId);
            return $this->view('settings/schedule_impact_preview', [
                'title' => lang('DoctorScheduleSettings.impactReport'), 'report' => $report,
                'proof_token' => $token, 'target_type' => $targetType, 'target_id' => $targetId,
                'target_label' => $targetLabel, 'proposed_dto_json' => json_encode($dto, JSON_THROW_ON_ERROR),
                'is_rtl' => service('request')->getLocale() === 'ar',
            ]);
        } catch (\Throwable $e) {
            if (isset($db) && $db->transDepth>0) $db->transRollback();
            return redirect()->to(base_url('settings?tab=hours'))->withInput()->with('error', $this->scheduleImpactError($e));
        }
    }

    public function applyScheduleImpact()
    {
        $clinicId = (int) session('active_clinic_id');
        $actorId = (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0);
        $input = (array) $this->request->getPost();
        try {
            $targetType = $input['target_type'] ?? null;
            $token = $input['proof_token'] ?? null;
            $json = $input['proposed_dto_json'] ?? null;
            if (!$this->scheduleImpactSessionAllowed() || !is_string($targetType)
                || !is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1
                || !is_string($json) || !mb_check_encoding($json, 'UTF-8')) throw new \DomainException('invalidInput');
            $dto = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($dto)) throw new \DomainException('invalidInput');
            $dispositions = $input['dispositions'] ?? [];
            if (array_key_exists('dispositions_json', $input) && $input['dispositions_json'] !== '') {
                if (!is_string($input['dispositions_json']) || !mb_check_encoding($input['dispositions_json'], 'UTF-8')) throw new \DomainException('invalidInput');
                $dispositions = json_decode($input['dispositions_json'], true, 512, JSON_THROW_ON_ERROR);
            }
            if (!is_array($dispositions)) throw new \DomainException('invalidInput');
            $proof = ['token' => $token, 'acknowledged' => ($input['acknowledged'] ?? null) === '1', 'dispositions' => $dispositions];
            if ($targetType === 'clinic_hours') {
                $result = (new \App\Services\ClinicSchedulingConfigurationService())->configureHours($clinicId, $dto, $actorId, $proof);
            } elseif ($targetType === 'room_retirement') {
                $targetId = \App\Services\ClinicSchedulingSettings::positiveInt($input['target_id'] ?? null);
                if ($targetId === null || $targetId !== \App\Services\ClinicSchedulingSettings::positiveInt($dto['room_id'] ?? null)) throw new \DomainException('invalidInput');
                $result = (new \App\Services\ClinicRoomLifecycleService())->retire($clinicId, $actorId, $dto, $proof);
            } elseif ($targetType === 'provider_profile') {
                $targetId = \App\Services\ClinicSchedulingSettings::positiveInt($input['target_id'] ?? null);
                if ($targetId === null) throw new \DomainException('invalidInput');
                $result = (new \App\Services\ProviderScheduleService())->configureProfile($clinicId, $targetId, $dto, $actorId, $proof);
            } else {
                throw new \DomainException('invalidInput');
            }
            if (empty($result['success'])) return redirect()->to(base_url('settings?tab=hours'))->with('error', $result['message'] ?? lang('DoctorScheduleSettings.saveFailed'));
            $this->settingsService->reloadSettings();
            return redirect()->to(base_url('settings/schedule-impact-recheck'))->with('success', lang('DoctorScheduleSettings.saved'));
        } catch (\Throwable $e) {
            return redirect()->to(base_url('settings?tab=hours'))->with('error', $this->scheduleImpactError($e));
        }
    }

    public function scheduleImpactReport()
    {
        $clinicId = (int) session('active_clinic_id');
        try {
            if (!$this->scheduleImpactSessionAllowed()) throw new \DomainException('forbidden');
            $db = \Config\Database::connect();
            $impact = new \App\Services\ScheduleImpactService($db);
            $dto = $this->currentScheduleHours($clinicId);
            return $this->view('settings/schedule_impact_report', [
                'title' => lang('DoctorScheduleSettings.recheckReport'),
                'report' => $impact->generateReport($db, $clinicId, 'clinic_hours', $dto),
                'latest_audit' => $impact->getLatestAuditRecord($clinicId),
                'retained_exceptions' => $impact->getRetainedExceptions($clinicId),
                'current_dto' => $dto, 'is_rtl' => service('request')->getLocale() === 'ar',
            ]);
        } catch (\Throwable $e) {
            return redirect()->to(base_url('settings?tab=hours'))->with('error', $this->scheduleImpactError($e));
        }
    }

    private function currentScheduleHours(int $clinicId): array
    {
        $settings = new \App\Services\ClinicSchedulingSettings(\Config\Database::connect());
        $hours = $settings->hours($clinicId);
        $dto = ['scheduling_mode' => $settings->mode($clinicId), 'working_hours_start' => $hours['start'], 'working_hours_end' => $hours['end'], 'working_days' => $hours['days'],
            'appointment_duration' => (string) $settings->get($clinicId, 'appointment_duration', '30'),
            'dynamic_doctor_scheduling_enabled' => (new \App\Services\ProviderDirectoryService())->isEnabled($clinicId) ? '1' : '0'];
        if ($dto['dynamic_doctor_scheduling_enabled'] === '0') {
            $dto['booking_chair_names'] = $settings->chairs($clinicId);
            $dto['booking_chair_count'] = (string) count($dto['booking_chair_names']);
        }
        return $dto;
    }

    private function scheduleImpactSessionAllowed(): bool
    {
        return (int) session('active_clinic_id') > 0 && session('global_mode') !== true
            && session('is_impersonating') !== true && (int) session('impersonated_clinic_id') <= 0
            && \App\Libraries\ApiRuntimeContext::getUserId() === null && \App\Libraries\ApiRuntimeContext::getClinicId() === null;
    }

    private function scheduleImpactError(\Throwable $error): string
    {
        foreach (['forbidden', 'invalidInput', 'schemaMissing', 'doctorsMissing', 'roomsMissing', 'cannotDisable', 'saveFailed', 'missingProof', 'staleProof',
            'missingDisposition', 'foreignDisposition', 'invalidDisposition', 'reasonRequired', 'unacknowledgedImpact'] as $key) {
            $text = lang('DoctorScheduleSettings.' . $key);
            if ($error instanceof \DomainException && in_array($error->getMessage(), [$key, $text], true)) return $text;
        }
        log_message('error', 'Schedule impact workflow failed.');
        return lang('DoctorScheduleSettings.saveFailed');
    }

    public function updateRoom()
    {
        try {
            (new \App\Services\ClinicRoomLifecycleService())->save(
                (int) session('active_clinic_id'), (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0),
                $this->request->getPost('room_action'), $this->request->getPost('room_id'), $this->request->getPost('room_name')
            );
            return redirect()->to(base_url('settings?tab=hours#treatment-rooms'))->with('success', lang('ClinicRooms.saved'));
        } catch (\Throwable $e) {
            $key = $e instanceof \DomainException && in_array($e->getMessage(), ['invalidName', 'invalidInput', 'retirementUnavailable', 'schemaMissing', 'forbidden'], true)
                ? $e->getMessage() : 'saveFailed';
            $errors = [];
            if ($key === 'invalidName') {
                $id = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getPost('room_id'));
                $errors['room-name-' . ($id ?? 'new')] = lang('ClinicRooms.invalidName');
            }
            return redirect()->to(base_url('settings?tab=hours#treatment-rooms'))->withInput()
                ->with('errors', $errors)->with('error', lang('ClinicRooms.' . $key));
        }
    }

    public function updateProviderSchedule()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        $actorId = (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0);
        try {
            $userId = filter_var($this->request->getPost('provider_user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($userId === false || !preg_match('/^[1-9][0-9]*$/D', (string) $this->request->getPost('provider_user_id'))) throw new \DomainException('invalidInput');
            $dto = $this->providerScheduleInput((array) $this->request->getPost());
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', lang('DoctorScheduleSettings.invalidInput'));
        }
        try {
            $token = $this->request->getPost('impact_proof_token');
            $impactProof = $token !== null ? [
                'token' => $token,
                'acknowledged' => $this->request->getPost('acknowledged') === '1',
                'dispositions' => (array) ($this->request->getPost('dispositions') ?? []),
            ] : null;
            $result = (new \App\Services\ProviderScheduleService())->configureProfile($clinicId, $userId, $dto, $actorId, $impactProof);
            if (empty($result['success'])) throw new \DomainException('saveFailed');
            return redirect()->to(base_url('settings?tab=hours'))->with('success', lang('DoctorScheduleSettings.saved'));
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', ($e instanceof \DomainException ? $e->getMessage() : lang('DoctorScheduleSettings.saveFailed')));
        }
    }

    protected function providerScheduleInput(array $input): array
    {
        foreach(['is_bookable','is_clinician','weekly_override'] as $flag) {
            if(array_key_exists($flag,$input) && !in_array($input[$flag],['0','1'],true)) throw new \DomainException('invalidInput');
        }
        $windows = static function ($rows): array {
            if (!is_array($rows) || count($rows) > 12) throw new \DomainException('invalidInput');
            $out = [];
            foreach ($rows as $row) {
                if (!is_array($row)) throw new \DomainException('invalidInput');
                $start = $row['start'] ?? ''; $end = $row['end'] ?? '';
                if ($start === '' && $end === '') continue;
                if (!is_string($start) || !is_string($end) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $start)
                    || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $end) || $start >= $end) throw new \DomainException('invalidInput');
                $out[] = ['start' => $start, 'end' => $end];
            }
            usort($out, static fn($a, $b) => strcmp($a['start'], $b['start']));
            for ($i = 1; $i < count($out); $i++) if ($out[$i]['start'] < $out[$i - 1]['end']) throw new \DomainException('invalidInput');
            return $out;
        };
        $weekly = null;
        if (($input['weekly_override'] ?? '0') === '1') {
            $weekly = [];
            foreach (['monday','tuesday','wednesday','thursday','friday','saturday','sunday'] as $day) {
                $weekly[$day] = $windows($input['weekly'][$day] ?? []);
            }
        }
        $exceptions = [];
        $exceptionRows = $input['exceptions'] ?? [];
        if (!is_array($exceptionRows) || count($exceptionRows) > 366) throw new \DomainException('invalidInput');
        foreach ($exceptionRows as $row) {
            if (!is_array($row)) throw new \DomainException('invalidInput');
            if (($row['remove'] ?? '') === '1' || ($row['date'] ?? '') === '') continue;
            $date = $row['date'];
            if (!is_string($date)) throw new \DomainException('invalidInput');
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$dt || $dt->format('Y-m-d') !== $date || isset($exceptions[$date])) throw new \DomainException('invalidInput');
            $exceptions[$date] = ($row['leave'] ?? '') === '1' ? [] : $windows($row['windows'] ?? []);
        }
        return ['is_bookable' => ($input['is_bookable'] ?? '0') === '1', 'is_clinician' => ($input['is_clinician'] ?? '0') === '1',
            'weekly_hours' => $weekly, 'exceptions' => $exceptions];
    }

    private function providerSettingsContext(int $clinicId): array
    {
        $db = \Config\Database::connect();
        $ready = $db->tableExists('clinic_provider_profiles') && $db->fieldExists('provider_user_id', 'appointments');
        $rows = $db->table('clinic_users cu')->select('u.id AS user_id, u.first_name, u.last_name, u.email, r.slug AS role_slug')
            ->join('users u', 'u.id = cu.user_id')->join('roles r', 'r.id = cu.role_id')
            ->where('cu.clinic_id', $clinicId)->where('cu.status', 'active')->where('u.active', 1)->where('r.is_active', 1)->where('r.slug !=', 'super_admin')
            ->groupStart()->where('r.clinic_id', null)->orWhere('r.clinic_id', $clinicId)->groupEnd()->orderBy('u.first_name', 'ASC')->get()->getResultArray();
        $profiles = [];
        if ($ready) foreach ($db->table('clinic_provider_profiles')->where('clinic_id', $clinicId)->get()->getResultArray() as $profile) $profiles[(int) $profile['user_id']] = $profile;
        // Match the booking picker, including role defaults and explicit pauses.
        $providers = $ready ? (new \App\Services\ProviderDirectoryService($db))->listForClinic($clinicId) : [];
        $booking = array_column($providers, 'is_bookable', 'user_id');
        foreach ($rows as &$row) {
            $id = (int) $row['user_id'];
            $row['name'] = trim($row['first_name'] . ' ' . $row['last_name']) ?: $row['email'];
            $row['profile'] = $profiles[$id] ?? [];
            $row['bookable'] = $booking[$id] ?? null;
        }
        unset($row);

        return [
            'schema_ready' => $ready,
            'members' => $rows,
            'has_bookable_doctors' => in_array(true, $booking, true),
            'selected' => (int) service('request')->getGet('provider_user_id'),
        ];
    }

    public function updateKiosk()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->kioskErrorResponse('Clinic context required.');
        }

        $planGuard = new PlanGuard();
        try {
            $planGuard->assertFeature($clinicId, 'kiosk.enabled', ['route' => 'settings/updateKiosk']);
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException || $e instanceof \DomainException) {
                return $this->kioskErrorResponse($e->getMessage());
            }
            log_message('error', 'Kiosk feature check failed: event=SETTINGS_KIOSK_GUARD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->kioskErrorResponse('Unable to verify kiosk feature availability.');
        }

        $rules = [
            'kiosk_enabled' => 'permit_empty|in_list[0,1]',
            'kiosk_pin' => 'permit_empty|regex_match[/^[0-9]{4,8}$/]',
            'kiosk_pin_confirm' => 'permit_empty|regex_match[/^[0-9]{4,8}$/]',
        ];

        if (!$this->validate($rules)) {
            $message = implode(' ', $this->validator->getErrors());
            return $this->kioskErrorResponse($message ?: 'Invalid kiosk settings.');
        }

        $pin = trim((string) $this->request->getPost('kiosk_pin'));
        $pinConfirm = trim((string) $this->request->getPost('kiosk_pin_confirm'));
        if ($pin !== '' || $pinConfirm !== '') {
            if ($pin !== $pinConfirm) {
                return $this->kioskErrorResponse('Kiosk PIN confirmation does not match.');
            }
        }

        $current = $this->getSettings();
        $hasPin = !empty($current['kiosk_pin_hash'] ?? '');
        $enableRequested = $this->request->getPost('kiosk_enabled') ? true : false;

        if ($enableRequested && !$hasPin && $pin === '') {
            return $this->kioskErrorResponse('Set a kiosk PIN before enabling the kiosk.');
        }

        $settingsData = [
            'kiosk_enabled' => $enableRequested ? 1 : 0,
            'kiosk_default_language' => 'ar',
        ];

        if (!$this->saveSettings($settingsData)) {
            return $this->kioskErrorResponse('Failed to update kiosk settings.');
        }

        if ($pin !== '') {
            $pinHash = password_hash($pin, PASSWORD_DEFAULT);
            if (!$this->settingsModel->setSetting('kiosk_pin_hash', $pinHash, 'string')) {
                return $this->kioskErrorResponse('Failed to update kiosk PIN.');
            }
        }

        $this->settingsService->reloadSettings();
        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success' => true,
                'message' => 'Kiosk settings updated successfully.',
            ]);
        }

        return redirect()->to('/settings')->with('success', 'Kiosk settings updated successfully.');
    }

    private function kioskErrorResponse(string $message)
    {
        if ($this->request->isAJAX()) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => $message,
            ]);
        }

        return redirect()->back()->withInput()->with('error', $message);
    }

    public function updateChannelStatus()
    {
        if (!session()->get('global_mode')) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Unauthorized']);
        }

        $clinicId = $this->request->getPost('clinic_id');
        $channelType = $this->request->getPost('channel_type');
        $enabled = $this->request->getPost('enabled') == '1' ? 1 : 0;

        $channelModel = new \App\Models\ClinicNotificationChannelModel();
        
        $existing = $channelModel->where('clinic_id', $clinicId)
                                 ->where('channel_type', $channelType)
                                 ->first();

        if ($existing) {
            $channelModel->update($existing['id'], ['enabled_by_superadmin' => $enabled]);
        } else {
            $channelModel->insert([
                'clinic_id' => $clinicId,
                'channel_type' => $channelType,
                'enabled_by_superadmin' => $enabled,
                'configured_by_clinic' => 0,
                'validated' => 0
            ]);
        }

        return $this->response->setJSON(['success' => true]);
    }

    public function updateChannelConfig()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'No context']);
        }

        $channelType = $this->request->getPost('channel_type');
        $configJson = $this->request->getPost('config_json');
        $action = $this->request->getPost('action'); 

        $channelModel = new \App\Models\ClinicNotificationChannelModel();
        
        if ($action === 'save_config') {
            $config = json_decode($configJson, true);
            if (!$config && $configJson) {
                return $this->response->setJSON(['success' => false, 'message' => 'Invalid JSON']);
            }

            if ($channelType === 'whatsapp') {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => 'WhatsApp template configuration is managed from control plane. Clinics can only manage trigger enable/disable settings.',
                ]);
            }

            $channelModel->setConfig($clinicId, $channelType, $config ?? []);
            return $this->response->setJSON(['success' => true, 'message' => 'Configuration saved']);
        }

        return $this->response->setJSON(['success' => false, 'message' => 'Invalid action']);
    }

    public function getChannelConfig()
    {
        if (!$this->request->isAJAX()) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => 'Invalid request.']);
        }

        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        $channelType = trim((string) $this->request->getPost('channel_type'));
        
        $channelModel = new \App\Models\ClinicNotificationChannelModel();
        $config = $channelModel->getConfig($clinicId, $channelType) ?? [];

        if ($channelType === 'email') unset($config['smtp_pass']);
        if ($channelType === 'whatsapp') $config = $this->normalizeWhatsAppChannelConfig($config);

        return $this->response->setJSON(['success' => true, 'config' => $config]);
    }

    public function testWhatsAppChannel()
    {
        if (!$this->request->isAJAX()) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => 'Invalid request.']);
        }

        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Tenant context is required.']);
        }

        $channelModel = new \App\Models\ClinicNotificationChannelModel();
        $channel = $channelModel->where('clinic_id', $clinicId)->where('channel_type', 'whatsapp')->first();

        if (!$channel || empty($channel['configured_by_clinic'])) {
            return $this->response->setJSON(['success' => false, 'message' => 'WhatsApp channel is not configured for this clinic.']);
        }

        if (empty($channel['enabled_by_superadmin'])) {
            return $this->response->setJSON(['success' => false, 'message' => 'WhatsApp is disabled by the platform administrator.']);
        }

        if (empty($channel['validated'])) {
            return $this->response->setJSON(['success' => false, 'message' => 'WhatsApp channel is saved but not validated yet.']);
        }

        $phoneNumberId = trim((string) ((new PlatformSecretModel())->getSecret('wa_phone_number_id') ?? ''));
        if ($phoneNumberId === '') {
            return $this->response->setJSON(['success' => false, 'message' => 'Phone Number ID is missing from the platform WhatsApp configuration.']);
        }

        $planGuard = new \App\Services\PlanGuard();
        if (!$planGuard->isFeatureEnabled($clinicId, 'notifications.whatsapp.enabled', false)) {
            return $this->response->setJSON(['success' => false, 'message' => 'Your current plan does not allow WhatsApp notifications.']);
        }

        $secretModel = new \App\Models\PlatformSecretModel();
        $missingSecrets = [];
        foreach (['wa_access_token', 'wa_app_secret', 'wa_verify_token'] as $secretKey) {
            $value = $secretModel->getSecret($secretKey);
            if (!is_string($value) || trim($value) === '') {
                $missingSecrets[] = $secretKey;
            }
        }

        if (!empty($missingSecrets)) {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Platform secret configuration is incomplete: ' . implode(', ', $missingSecrets) . '.',
            ]);
        }

        return $this->response->setJSON(['success' => true, 'message' => 'WhatsApp channel is ready for dispatch and signed webhooks.']);
    }

    public function updateWhatsAppAutomationSettings()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return redirect()->back()->with('error', 'Clinic context required.');
        }

        $policyModel = new WhatsAppTenantPolicyModel();
        $existing = $policyModel->withoutTenantScope()->where('clinic_id', $clinicId)->first() ?? [];
        $defaults = $this->getDefaultWhatsAppTriggerToggles();
        $input = $this->request->getPost('trigger_toggles');
        $input = is_array($input) ? $input : [];

        $toggles = [];
        foreach (array_keys($defaults) as $key) {
            $toggles[$key] = !empty($input[$key]) ? 1 : 0;
        }

        $payload = [
            'clinic_id' => $clinicId,
            'daily_limit' => (int) ($existing['daily_limit'] ?? 50),
            'monthly_limit' => (int) ($existing['monthly_limit'] ?? 1000),
            'per_patient_daily_limit' => (int) ($existing['per_patient_daily_limit'] ?? 3),
            'per_hour_limit' => (int) ($existing['per_hour_limit'] ?? 20),
            'suspended' => (int) ($existing['suspended'] ?? 0),
            'suspended_reason' => $existing['suspended_reason'] ?? null,
            'reminder_lead_time_minutes' => (int) ($existing['reminder_lead_time_minutes'] ?? 1440),
            'trigger_toggles_json' => json_encode($toggles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];

        if (!empty($existing['id'])) {
            $saved = $policyModel->withoutTenantScope()->update((int) $existing['id'], $payload);
        } else {
            $saved = $policyModel->withoutTenantScope()->insert($payload);
        }

        if (!$saved) {
            return redirect()->to('/settings?tab=whatsapp')
                ->with('error', 'Failed to update WhatsApp automation settings.');
        }

        return redirect()->to('/settings?tab=whatsapp')
            ->with('success', 'WhatsApp automation settings updated.');
    }

    public function updateNotifications()
    {
        $userId = session()->get('user_id');
        $clinicId = session()->get('active_clinic_id');
        
        $prefs = $this->request->getPost('preferences');
        if (!is_array($prefs)) $prefs = [];

        $clinicUserModel = new \App\Models\ClinicUserModel();
        $membership = $clinicUserModel->where('user_id', $userId)
                                      ->where('clinic_id', $clinicId)
                                      ->first();
        
        if ($membership) {
            $clinicUserModel->update($membership['id'], ['preferences' => json_encode($prefs)]);
            return redirect()->to('/settings?tab=alerts')->with('success', 'Preferences updated');
        }

        return redirect()->back()->with('error', 'Membership not found');
    }

    public function createBackup()
    {
        throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
    }

    public function downloadBackup(string $filename)
    {
        throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
    }

    public function restore()
    {
        throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
    }

    public function updateRetention()
    {
        if (!session()->get('global_mode')) {
            return redirect()->to('/settings?tab=backup')->with('error', 'Export retention policy is managed by the platform administrator.');
        }

        $rules = [
            'retention_mode' => 'required|in_list[latest,keep_last_n,keep_x_days]',
            'retention_last_n' => 'permit_empty|is_natural_no_zero',
            'retention_days' => 'permit_empty|is_natural_no_zero',
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $mode = (string) $this->request->getPost('retention_mode');
        $lastN = (int) ($this->request->getPost('retention_last_n') ?: 5);
        $days = (int) ($this->request->getPost('retention_days') ?: 30);

        $saved = $this->settingsModel->setGlobalSetting('retention_mode', $mode, 'string')
            && $this->settingsModel->setGlobalSetting('retention_last_n', $lastN, 'number')
            && $this->settingsModel->setGlobalSetting('retention_days', $days, 'number');

        if (!$saved) {
            return redirect()->to('/settings?tab=backup')->with('error', 'Failed to update export retention policy.');
        }

        return redirect()->to('/settings?tab=backup')->with('success', 'Export retention policy updated successfully.');
    }

    public function updateSecurity()
    {
        return redirect()->to('/settings?tab=system')->with('error', 'Security settings are not managed from a dedicated tenant section yet.');
    }

    private function normalizeWhatsAppChannelConfig(array $config): array
    {
        $globalConfig = $this->whatsAppTemplateRegistry->getGlobalConfig();
        $platformPhoneNumberId = trim((string) ((new PlatformSecretModel())->getSecret('wa_phone_number_id') ?? ''));
        return [
            'phone_number_id' => $platformPhoneNumberId,
            'api_version' => trim((string) ($config['api_version'] ?? $config['graph_api_version'] ?? '')),
            'fallback_template' => $globalConfig['fallback_template'],
            'trigger_templates' => $globalConfig['trigger_templates'],
            'global_trigger_toggles' => $globalConfig['trigger_toggles'],
            'managed_by_control_plane' => true,
        ];
    }

    private function getSettings()
    {
        $settings = $this->settingsModel->getAllSettings();
        $defaults = $this->getDefaultSettings();
        return array_merge($defaults, $settings);
    }

    private function getDefaultSettings()
    {
        return [
            'clinic_name' => 'DentalCare Clinic',
            'clinic_address' => '123 Dental Street',
            'clinic_phone' => '+1 (555) 123-4567',
            'clinic_email' => 'info@dentalclinic.com',
            'timezone' => 'Asia/Jerusalem',
            'date_format' => 'd/m/Y',
            'time_format' => '12',
            'ui_language' => 'en',
            'currency' => 'ILS',
            'currency_position' => 'after',
            'finance_auto_post_inventory_cogs' => 1,
            'appointment_duration' => 30,
            'booking_chair_count' => 1,
            'booking_chair_names' => ['Doctor 1'],
            'working_hours_start' => '09:00',
            'working_hours_end' => '17:00',
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
        ];
    }

    private function getNotificationSettings()
    {
        $userId = session()->get('user_id');
        $clinicId = session()->get('active_clinic_id');
        
        $clinicUserModel = new \App\Models\ClinicUserModel();
        $membership = $clinicUserModel->where('user_id', $userId)
                                      ->where('clinic_id', $clinicId)
                                      ->first();
        
        $defaults = [
            'email_notifications' => 1,
            'sms_notifications' => 0,
            'appointment_created' => 1,
            'low_stock_alerts' => 1,
        ];

        if ($membership && !empty($membership['preferences'])) {
            return array_merge($defaults, json_decode($membership['preferences'], true));
        }
        return $defaults;
    }

    private function getDefaultWhatsAppTriggerToggles(): array
    {
        return $this->whatsAppTriggerCatalog->defaultTriggerToggles();
    }

    private function getWhatsAppPolicySettings(int $clinicId): array
    {
        $defaults = [
            'daily_limit' => 50,
            'monthly_limit' => 1000,
            'per_patient_daily_limit' => 3,
            'per_hour_limit' => 20,
            'suspended' => 0,
            'suspended_reason' => null,
            'reminder_lead_time_minutes' => 1440,
            'trigger_toggles_json' => $this->getDefaultWhatsAppTriggerToggles(),
        ];

        $policy = (new WhatsAppTenantPolicyModel())
            ->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->first();

        if (!is_array($policy)) {
            return $defaults;
        }

        $triggers = $policy['trigger_toggles_json'] ?? null;
        if (is_string($triggers)) {
            $triggers = json_decode($triggers, true);
        }
        if (!is_array($triggers)) {
            $triggers = [];
        }

        return array_merge($defaults, $policy, [
            'trigger_toggles_json' => array_merge($this->getDefaultWhatsAppTriggerToggles(), $triggers),
        ]);
    }

    private function getBackups(): array
    {
        return [];
    }

    private function getMaxBookingChairs()
    {
        return (new \App\Services\ClinicSchedulingConfigurationService())->legacyChairMax();
    }

    private function saveSettings($data)
    {
        foreach ($data as $key => $value) {
            $type = is_array($value) ? 'json' : 'string';
            if (!$this->settingsModel->setSetting($key, $value, $type)) return false;
        }
        return true;
    }

}

