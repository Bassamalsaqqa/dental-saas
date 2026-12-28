<?php

namespace App\Controllers;

use App\Libraries\BookingDraft;
use App\Libraries\ClinicSettingsReview;
use App\Libraries\FormRetry;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Models\ClinicModel;
use App\Models\ClinicNotificationChannelModel;
use App\Models\ClinicUserModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\PlatformSecretModel;
use App\Services\ControlPlaneSubscriptionService;
use App\Models\PlanModel;
use App\Models\PlanRequestModel;
use App\Models\SettingsModel;
use App\Models\WhatsAppTenantPolicyModel;
use App\Services\SettingsService;
use App\Services\PlanGuard;
use App\Services\WhatsAppTemplateRegistryService;
use App\Services\WhatsAppTriggerCatalog;
use App\Services\WhatsAppClient;
use App\Services\WhatsAppCallQuota;

class Settings extends BaseController
{
    private const ALERTS_PATH = 'settings?tab=alerts';
    private const SECTIONS = [
        'clinic' => 'UI.settingsClinicProfile',
        'hours' => 'UI.settingsOperations',
        'kiosk' => 'Studio.settingsKioskName',
        'communications' => 'UI.settingsCommunications',
        'system' => 'Studio.settingsLanguageTime',
        'subscription' => 'UI.settingsSubscription',
        'backup' => 'Studio.settingsBackups',
    ];
    private const COMMUNICATIONS = [
        'channels' => 'Studio.settingsDelivery',
        'whatsapp' => 'UI.settingsWhatsApp',
        'email' => 'UI.settingsEmailSettings',
        'sms' => 'UI.settingsSmsGateway',
        'alerts' => 'UI.settingsPersonalAlerts',
    ];

    protected $settingsModel;
    protected $profileDb;
    protected $settingsService;
    protected WhatsAppTriggerCatalog $whatsAppTriggerCatalog;
    protected WhatsAppTemplateRegistryService $whatsAppTemplateRegistry;

    public function __construct(private ?ControlPlaneSubscriptionService $subscriptionService = null)
    {
        $this->profileDb = db_connect();
        $this->settingsModel = new SettingsModel($this->profileDb);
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
        $clinicId = ControlPlaneSubscriptionService::positiveId(session()->get('active_clinic_id'));
        if (!$clinicId) return redirect()->to('/dashboard');

        [$tab, $subtab] = self::resolveSection(
            $this->request->getGet('tab') ?? $activeTab,
            $this->request->getGet('subtab')
        );
        $resume = $tab === 'hours' ? $this->request->getGet('resume_booking') : null;
        if ($resume !== null && !$this->roomBookingKey($resume)) {
            return $this->settingsResult('hours', ['message'=>'DoctorScheduleSettings.bookingExpired']);
        }
        $settings = $this->getSettings();
        $data = match ($tab) {
            'clinic' => ['currentLogo' => $this->currentLogo((int) $clinicId, $settings['clinic_logo_path'] ?? '')],
            'hours' => [
                'roomResume' => $resume,
                'scheduleEditAllowed' => $this->scheduleImpactSessionAllowed(),
                'provider_settings' => $resume === null ? $this->providerSettingsContext((int) $clinicId) : [],
                'room_settings' => (new \App\Services\ClinicRoomLifecycleService())->context((int) $clinicId),
            ],
            'kiosk' => [
                'clinic_uuid' => (new ClinicModel())->find($clinicId)['uuid'] ?? '',
                'kiosk_revision' => SettingsModel::kioskRevision($clinicId, $settings),
                'kiosk_pin_set' => !empty($settings['kiosk_pin_hash'] ?? ''),
                'kiosk_feature_enabled' => (new PlanGuard())->isFeatureEnabled($clinicId, 'kiosk.enabled', false),
            ],
            'subscription' => $this->subscriptionContext((int) $clinicId),
            'communications' => $this->communicationsContext((int) $clinicId, $subtab),
            default => [],
        };

        if (in_array($tab, ['clinic', 'system', 'hours'], true)) {
            if ($tab === 'clinic') {
                $settings['clinic_name'] ??= $this->profileDb->query('SELECT name FROM clinics WHERE id = ?', [$clinicId])->getRow('name');
            }
            $data['settingsRevision'] = ClinicSettingsReview::revision($tab, $clinicId, $settings);
        }

        $section = $tab === 'communications' ? $subtab : $tab;
        $settingsRecovery = [];
        if ($section !== 'alerts') {
            $settingsRecovery = $this->settingsFeedback($section, $clinicId, $data, $resume) ?? [];
            $data['languageRetry'] = $settingsRecovery['languageRetry'] ?? null;
            if (isset($settingsRecovery['message'])) {
                $settingsRecovery['message'] = lang($settingsRecovery['message']);
            }
            if (isset($settingsRecovery['errors'])) {
                $settingsRecovery['errors'] = array_map(static fn ($key) => lang($key), $settingsRecovery['errors']);
            }
            if (isset($settingsRecovery['connection'])) {
                $data['editor']['retry'] = $settingsRecovery['connection'];
            }
        }

        $page = $tab === 'communications' ? self::COMMUNICATIONS[$subtab] : self::SECTIONS[$tab];
        return $this->view('settings/index', $data + [
            'title' => lang($page) . ' · ' . lang('UI.menuSettings'),
            'settingsNav' => self::SECTIONS,
            'communicationLabels' => self::COMMUNICATIONS,
            'renderedClinicId' => $clinicId,
            'settingsRecovery' => $settingsRecovery,
            'settings' => $settings,
            'active_tab' => $tab,
            'active_subtab' => $subtab,
        ]);
    }

    private static function resolveSection(mixed $tab, mixed $subtab): array
    {
        // Legacy links and the settings navigation must select the same data and partial.
        $channels = [...array_keys(self::COMMUNICATIONS), 'notifications'];
        if (in_array($tab, $channels, true)) {
            $subtab = $tab;
            $tab = 'communications';
        }
        if (!in_array($subtab, $channels, true)) {
            $subtab = 'channels';
        }
        return [is_string($tab) && isset(self::SECTIONS[$tab]) ? $tab : 'clinic', $subtab === 'notifications' ? 'alerts' : $subtab];
    }

    private function subscriptionContext(int $clinicId): array
    {
        $plans = new PlanModel();
        $subscription = (new ClinicSubscriptionModel())->getNormalizedSubscription($clinicId);
        $latest = (new PlanRequestModel())->where('clinic_id', $clinicId)
            ->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->first();
        if ($latest) {
            // Inactive plans remain part of the request record, outside the active picker.
            $latest['target_name'] = $plans->find((int) $latest['requested_plan_id'])['name'] ?? null;
        }
        return [
            'subscription' => $subscription,
            'subscription_plan' => $subscription ? $plans->find($subscription['plan_id']) : null,
            'plans' => $plans->where('status', 'active')->orderBy('name', 'ASC')->findAll(),
            'latest_plan_request' => $latest,
        ];
    }

    private function communicationsContext(int $clinicId, string $subtab): array
    {
        if ($subtab === 'whatsapp') {
            $evidence = new \App\Services\WhatsAppDeliveryEvidence();
            $setup = $this->reviewedWhatsAppSetup($clinicId);
            $request = lang($setup['inactive'] ? 'Studio.wa_request' : 'Studio.wa_reviewRequest');
            $practice = $this->patientRehearsal($clinicId);
            return ['wa' => $setup + ($practice ? ['practice'=>$practice->view()] : []) + [
                'request' => $request,
                'support' => in_array($setup['state'], ['checked', 'off'], true) ? null : $this->whatsAppSupport($request),
                'attempt' => $evidence->latestAttempt($clinicId),
                'test' => $evidence->latestTest($clinicId),
            ]];
        }
        if ($subtab === 'alerts') {
            $alerts = $this->activeAlerts();
            // Legacy aliases can display the form, but only the exact redirect receives its result.
            $token = $this->request->getGet('tab') === 'alerts' && $this->request->getGet('subtab') === null
                ? $this->request->getGet('retry') : null;
            $alertFeedback = FormRetry::take(session(), self::ALERTS_PATH, $token,
                review: function (array $result) use ($alerts): array {
                    $scope = ['path'=>$result['path'], 'until'=>$result['until']];
                    if (!$alerts || !$this->hasPermission('settings', 'edit')) {
                        return $scope + ['message'=>'Studio.alertUnavailable'];
                    }
                    $matches = match ($result['message']) {
                        'Studio.noticePreferencesSaved' => $result['values'] === $alerts['values'],
                        'Studio.alertRetry' => RecordRevision::matches($result['revision'], $alerts['revision']),
                        default => true,
                    };
                    if (!$matches || (isset($result['membership']) && $result['membership'] !== $alerts['id'])) {
                        // Remove the old choices from the language link as well.
                        return $scope + ['message'=>'Settings.changed'];
                    }
                    return $result;
                });
            return compact('alerts', 'alertFeedback') + ['languageRetry'=>$alertFeedback['languageRetry'] ?? null];
        }

        $channelModel = new ClinicNotificationChannelModel();
        if (in_array($subtab, ['email', 'sms'], true)) {
            return ['editor' => $channelModel->editor($clinicId, $subtab)];
        }

        // Only report the platform gate and saved configuration here. Actual
        // messaging status is resolved on the selected channel's own page.
        $rows = $channelModel->select('channel_type, enabled_by_superadmin, configured_by_clinic, validated')
            ->where('clinic_id', $clinicId)->findAll();
        return ['channels' => array_column($rows, null, 'channel_type')];
    }

    private static function settingsPath(string $section, ?string $resume): string
    {
        $path = isset(self::COMMUNICATIONS[$section])
            ? 'settings?tab=communications&subtab=' . $section
            : 'settings?tab=' . $section;
        return $resume === null ? $path : $path . '&resume_booking=' . $resume;
    }

    private function settingsResult(string $section, array $result, ?string $resume = null, string $fragment = '')
    {
        $path = self::settingsPath($section, $resume);
        if (session('global_mode') || !ControlPlaneSubscriptionService::positiveId(session('active_clinic_id'))
            || !ControlPlaneSubscriptionService::positiveId(session('user_id'))) {
            return redirect()->to(base_url($path));
        }
        $token = FormRetry::issue(session(), $path, $result);
        return redirect()->to(base_url($path . '&retry=' . $token . $fragment));
    }

    private function settingsFeedback(string $section, int $clinic, array $data, ?string $resume): ?array
    {
        $token = $this->request->getGet('retry');
        if ($token === null) return null;

        // A deep-link alias can open the form, but cannot claim a different redirect or booking.
        $path = self::settingsPath($section, $resume);
        parse_str(parse_url($path, PHP_URL_QUERY), $expected);
        $query = $this->request->getGet();
        unset($query['retry'], $query['lang']);
        ksort($query);
        ksort($expected);
        if (uri_string() !== 'settings' || $query !== $expected) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException();
        }

        return FormRetry::take(session(), $path, $token,
            review: function (array $result) use ($section, $clinic, $data, $resume): array {
                // Rotate only the notice when access or the reviewed values have changed.
                $scope = ['path'=>$result['path'], 'until'=>$result['until']];
                if (!has_permission('settings', 'edit')) {
                    return $scope + ['message'=>'Studio.channelNoAccess'];
                }
                if ($section === 'hours' && !$this->scheduleImpactSessionAllowed()) {
                    return $scope + ['message'=>'DoctorScheduleSettings.forbidden'];
                }
                if ($section === 'kiosk' && !$data['kiosk_feature_enabled']) {
                    return $scope + ['message'=>'UI.settingsKioskDisabledByPlan'];
                }
                if (isset($result['connection'])) {
                    if (!$data['editor']['readable'] || !RecordRevision::matches(
                        $result['connection']['revision'], $data['editor']['revision']
                    )) {
                        return $scope + ['message'=>'Studio.channelChanged'];
                    }
                } elseif (isset($result['enabled'])) {
                    if (!RecordRevision::matches($result['revision'], $data['kiosk_revision'])) {
                        return $scope + ['message'=>'Studio.kioskChanged'];
                    }
                } elseif (isset($result['draft']) || isset($result['room_action'])) {
                    $rooms = $data['room_settings']['rooms'] ?? [];
                    if (!ClinicSettingsReview::canRestore($result, $data['settingsRevision'], $clinic, $rooms)
                        || (isset($result['room_action']) && empty($data['room_settings']['ready']))
                        || ($resume !== null && array_filter($rooms, static fn ($room) => (int) $room['is_active'] === 1))) {
                        return $scope + ['message'=>'Settings.changed'];
                    }
                }
                return $result;
            });
    }

    private function staleForm(string $tab)
    {
        $clinic = ControlPlaneSubscriptionService::positiveId(session('active_clinic_id'));
        $rendered = $this->request->getPost('rendered_clinic_id');
        if ($clinic > 0 && $rendered === (string) $clinic) {
            return null;
        }
        if ($tab === 'alerts') {
            return $this->alertResult('UI.settingsClinicChanged');
        }
        if ($tab === 'subscription') {
            return redirect()->to('/settings?tab=' . $tab)->with('error', lang('UI.settingsClinicChanged'));
        }
        return $this->settingsResult($tab, ['message'=>'UI.settingsClinicChanged']);
    }

    private function submittedRevision(): string
    {
        $revision = $this->request->getPost('settings_revision');
        return is_string($revision) && preg_match('/^[a-f0-9]{64}$/D', $revision) ? $revision : '';
    }

    private function recoverForm(string $tab, array $errors, ?string $message = null)
    {
        $fields = match ($tab) {
            'clinic' => array_diff_key(ClinicSettingsReview::PROFILE, ['clinic_logo_path' => true]),
            'system' => ClinicSettingsReview::SYSTEM,
            'hours' => ClinicSettingsReview::HOURS,
        };
        $revision = $this->submittedRevision();
        $draft = FormRetry::fields($this->request, array_keys($fields));
        if ($tab === 'hours') {
            $draft['working_days'] = array_values(array_filter((array) $this->request->getPost('working_days'), 'is_string'));
        }
        // Never retain raw validator text (including upload details). Link to the localized field.
        $errors = array_intersect_key([
            'clinic_name'=>'UI.settingsClinicName', 'clinic_phone'=>'UI.settingsClinicPhone',
            'clinic_email'=>'UI.settingsClinicEmail', 'clinic_address'=>'UI.settingsClinicAddress',
            'clinic_website'=>'UI.settingsClinicWebsite', 'clinic_tagline'=>'UI.settingsClinicTagline',
            'clinic_logo'=>'UI.settingsClinicLogoHelp', 'clinic_logo_path'=>'UI.settingsClinicLogoHelp',
            'timezone'=>'TenantMisc.timezone', 'date_format'=>'TenantMisc.dateFormat',
            'time_format'=>'TenantMisc.timeFormat', 'ui_language'=>'Studio.interfaceLanguage',
        ], $errors);
        return $this->settingsResult($tab, compact('draft', 'errors', 'message', 'revision'));
    }

    public function requestPlan()
    {
        if ($redirect = $this->staleForm('subscription')) {
            return $redirect;
        }
        $result = ($this->subscriptionService ?? new ControlPlaneSubscriptionService())->requestTenantPlan(
            $this->request->getPost('plan_id'),
            $this->request->getPost('duration') ?? 'monthly',
            $this->request->getPost('reason')
        );
        if (!$result['success'] && in_array($result['code'], ['invalid_plan', 'invalid_duration', 'system_error'], true)) {
            return $this->settingsResult('subscription', [
                'message' => 'UI.subscriptionCode_' . $result['code'],
                'planRequest' => FormRetry::fields($this->request, ['plan_id', 'duration', 'reason']),
            ]);
        }
        if ($result['success'] || $result['code'] === 'commit_uncertain') {
            // Retire earlier drafts, including the language switch, when a request may have landed.
            FormRetry::discard(session(), self::settingsPath('subscription', null));
        }
        if (!$result['success']) {
            $message = $result['code'] === 'commit_uncertain'
                ? lang('UI.settingsPlanRequestUncertain')
                : lang('UI.subscriptionCode_' . $result['code']);
            return redirect()->to('/settings?tab=subscription')->with('error', $message);
        }
        return redirect()->to('/settings?tab=subscription')->with('success', lang('Studio.noticePlanRequested'));
    }

    public function updateClinic()
    {
        if ($redirect = $this->staleForm('clinic')) {
            return $redirect;
        }
        $clinicId = session()->get('active_clinic_id');

        $rules = [
            'clinic_name' => 'required|min_length[2]|max_length[100]',
            'clinic_address' => 'required|min_length[10]|max_length[500]',
            'clinic_phone' => 'required|min_length[10]|max_length[20]',
            'clinic_email' => 'required|valid_email|max_length[100]',
            'clinic_website' => 'permit_empty|valid_url|max_length[200]',
            'clinic_logo_path' => 'permit_empty|max_length[255]',
            'clinic_tagline' => 'permit_empty|max_length[100]',
        ];

        // permit_empty checks POST values, so it skips validation for multipart files.
        $logo = $this->request->getFile('clinic_logo');
        $upload = $logo && $logo->getError() !== UPLOAD_ERR_NO_FILE ? $logo : null;
        if ($upload) {
            $rules['clinic_logo'] = 'uploaded[clinic_logo]|is_image[clinic_logo]|mime_in[clinic_logo,image/png,image/jpg,image/jpeg,image/webp]|max_size[clinic_logo,512]|ext_in[clinic_logo,png,jpg,jpeg,webp]';
        }

        if (!$this->validate($rules)) {
            return $this->recoverForm('clinic', $this->validator->getErrors());
        }

        $settingsData = [
            'clinic_name' => $this->request->getPost('clinic_name'),
            'clinic_address' => $this->request->getPost('clinic_address'),
            'clinic_phone' => $this->request->getPost('clinic_phone'),
            'clinic_email' => $this->request->getPost('clinic_email'),
            'clinic_website' => $this->request->getPost('clinic_website'),
            'clinic_tagline' => $this->request->getPost('clinic_tagline'),
        ];

        log_message('info', 'Saving clinic settings: event=SETTINGS_CLINIC_SAVE clinic_id={clinic_id} keys={keys}', [
            'clinic_id' => (int) $clinicId, 'keys' => implode(',', array_keys($settingsData)),
        ]);

        try {
            $profile = new \App\Services\ClinicProfileSave($this->profileDb, $this->settingsModel, new \App\Services\StorageService($this->profileDb));
            $saved = $profile->save((int) $clinicId, $settingsData, $upload, (bool) $this->request->getPost('clinic_logo_remove'), $this->submittedRevision());
            if ($saved) {
                $this->settingsService->reloadSettings();
                return $this->settingsResult('clinic', ['success'=>'Studio.noticeClinicSaved']);
            }
        } catch (RecordChanged) {
            return $this->settingsResult('clinic', ['message'=>'Settings.changed']);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $denied) {
            throw $denied;
        } catch (\Throwable) {
            // A failed acknowledgement or reload cannot establish whether the save committed.
        }
        log_message('error', 'event=SETTINGS_CLINIC_UNCONFIRMED clinic_id={clinic_id}', ['clinic_id' => (int) $clinicId]);
        return $this->settingsResult('clinic', ['message'=>'Studio.noticeClinicUnconfirmed']);
    }

    public function updateSystem()
    {
        if ($redirect = $this->staleForm('system')) {
            return $redirect;
        }
        $rules = [
            'timezone' => 'required',
            'date_format' => 'required|in_list[Y-m-d,m/d/Y,d/m/Y]',
            'time_format' => 'required|in_list[24,12]',
            'ui_language' => 'required|in_list[en,ar]',
        ];

        if (!$this->validate($rules)) {
            return $this->recoverForm('system', $this->validator->getErrors());
        }

        $settingsData = [
            'timezone' => $this->request->getPost('timezone'),
            'date_format' => $this->request->getPost('date_format'),
            'time_format' => $this->request->getPost('time_format'),
            'ui_language' => $this->request->getPost('ui_language'),
        ];

        $result = (new \App\Services\ClinicSchedulingConfigurationService())->configureSystem(
            (int) (session()->get('active_clinic_id') ?? 0), $settingsData, (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0), $this->submittedRevision()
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
            return $this->settingsResult($redirectTab === 'communications' ? 'channels' : $redirectTab, ['success'=>'Studio.noticeSystemSaved']);
        }
        if (!empty($result['changed'])) {
            return $this->settingsResult('system', ['message'=>'Settings.changed']);
        }
        log_message('error', 'Failed to save system settings');
        return $this->recoverForm('system', [], $this->scheduleImpactError($result['message']));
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

        session()->set(session('is_impersonating') === true ? 'cp_ui_locale' : 'ui_locale', $locale);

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
        if ($redirect = $this->staleForm('hours')) {
            return $redirect;
        }
        $input = (array) $this->request->getPost();
        $revision = $this->submittedRevision();
        unset($input['rendered_clinic_id'], $input['settings_revision']);
        $token = $input['impact_proof_token'] ?? null;
        $impactProof = $token !== null ? [
            'token' => $token,
            'acknowledged' => ($input['acknowledged'] ?? null) === '1',
            'dispositions' => (array) ($input['dispositions'] ?? []),
        ] : null;

        $result = (new \App\Services\ClinicSchedulingConfigurationService())->configureHours(
            (int) (session()->get('active_clinic_id') ?? 0), $input, (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0), $impactProof, $revision
        );
        if (!$result['success']) {
            return !empty($result['changed'])
                ? $this->settingsResult('hours', ['message'=>'Settings.changed'])
                : $this->recoverForm('hours', [], $this->scheduleImpactError($result['message']));
        }
        $this->settingsService->reloadSettings();
        return $this->settingsResult('hours', ['success'=>'DoctorScheduleSettings.saved']);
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
        if ($redirect = $this->staleForm('hours')) {
            return $redirect;
        }
        $clinicId = (int) session('active_clinic_id');
        $actorId = (int) ((new \App\Libraries\IonAuth())->getUserId() ?: 0);
        $input = (array) $this->request->getPost();
        $revision = $this->submittedRevision();
        unset($input['rendered_clinic_id'], $input['settings_revision']);
        $targetType = $input['target_type'] ?? null;
        $impact = new \App\Services\ScheduleImpactService();
        $ownsPreview = false;
        try {
            if (!$this->scheduleImpactSessionAllowed() || !is_string($targetType)
                || !in_array($targetType, ['clinic_hours', 'room_retirement'], true)) throw new \DomainException('invalidInput');
            if (($input['refresh_preview'] ?? null) === '1') {
                $frozen = $input['proposed_dto_json'] ?? null;
                if (!is_string($frozen)) throw new \DomainException('invalidInput');
                $frozen = json_decode($frozen, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($frozen)) throw new \DomainException('invalidInput');
                $input = $frozen;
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
            }
            $db=\Config\Database::connect();
            if ($db->transDepth!==0 || !$db->transBegin()) throw new \RuntimeException('Preview transaction failed.');
            $ownsPreview = true;
            $impact->lockState($clinicId, null, $actorId);
            if ($targetType === 'clinic_hours') {
                RecordRevision::check($revision, ClinicSettingsReview::revision('hours', $clinicId, $this->currentScheduleHours($clinicId)));
            }
            $report = $impact->generateReport($db, $clinicId, $targetType, $dto, $targetId);
            if (!$db->transStatus() || !$db->transCommit()) throw new \RuntimeException('Preview transaction failed.');
            $ownsPreview = false;
            // The preview route never writes. For a normal save, both writers check again
            // under the clinic lock. A new conflict cannot be saved without its proof.
            if ($saveIfClear && $targetType === 'clinic_hours' && $report['after_conflicts_count'] === 0) {
                $result = (new \App\Services\ClinicSchedulingConfigurationService())->configureHours($clinicId, $dto, $actorId, null, $revision);
                if (empty($result['success'])) {
                    return !empty($result['changed'])
                        ? $this->settingsResult('hours', ['message'=>'Settings.changed'])
                        : $this->recoverForm('hours', [], $this->scheduleImpactError($result['message']));
                }
                $this->settingsService->reloadSettings();
                return $this->settingsResult('hours', ['success'=>'DoctorScheduleSettings.saved']);
            }
            $token = $impact->issueProof($clinicId, $actorId, $targetType, $dto, $report, $targetId);
            return $this->view('settings/schedule_impact_preview', [
                'title' => lang('DoctorScheduleSettings.impactReport'), 'report' => $report,
                'settingsRevision' => $revision,
                'proof_token' => $token, 'target_type' => $targetType, 'target_id' => $targetId,
                'target_label' => $targetLabel, 'proposed_dto_json' => json_encode($dto, JSON_THROW_ON_ERROR),
                'is_rtl' => service('request')->getLocale() === 'ar',
            ]);
        } catch (\Throwable $e) {
            if ($ownsPreview && $db->transDepth > 0) $db->transRollback();
            if ($e instanceof RecordChanged) {
                return $this->settingsResult('hours', ['message'=>'Settings.changed']);
            }
            if ($targetType === 'clinic_hours' && $this->request->getPost('refresh_preview') !== '1' && $this->scheduleImpactSessionAllowed()) {
                return $this->recoverForm('hours', [], $this->scheduleImpactError($e));
            }
            return $this->settingsResult('hours', ['message'=>$this->scheduleImpactError($e)]);
        }
    }

    public function applyScheduleImpact()
    {
        if ($redirect = $this->staleForm('hours')) {
            return $redirect;
        }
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
                $result = (new \App\Services\ClinicSchedulingConfigurationService())->configureHours($clinicId, $dto, $actorId, $proof, $this->submittedRevision());
            } elseif ($targetType === 'room_retirement') {
                $targetId = \App\Services\ClinicSchedulingSettings::positiveInt($input['target_id'] ?? null);
                if ($targetId === null || $targetId !== \App\Services\ClinicSchedulingSettings::positiveInt($dto['room_id'] ?? null)) throw new \DomainException('invalidInput');
                $result = (new \App\Services\ClinicRoomLifecycleService())->retire($clinicId, $actorId, $dto, $proof);
            } else {
                throw new \DomainException('invalidInput');
            }
            if (empty($result['success'])) {
                return $this->settingsResult('hours', ['message'=>!empty($result['changed'])
                    ? 'Settings.changed' : $this->scheduleImpactError($result['message'] ?? 'saveFailed')]);
            }
            $this->settingsService->reloadSettings();
            return redirect()->to(base_url('settings/schedule-impact-recheck'))->with('success', lang('DoctorScheduleSettings.saved'));
        } catch (\Throwable $e) {
            return $this->settingsResult('hours', ['message'=>$this->scheduleImpactError($e)]);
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
                'settingsRevision' => ClinicSettingsReview::revision('hours', $clinicId, $dto),
                'current_dto' => $dto, 'is_rtl' => service('request')->getLocale() === 'ar',
            ]);
        } catch (\Throwable $e) {
            return $this->settingsResult('hours', ['message'=>$this->scheduleImpactError($e)]);
        }
    }

    private function currentScheduleHours(int $clinicId): array
    {
        $settings = new \App\Services\ClinicSchedulingSettings(\Config\Database::connect());
        $hours = $settings->hours($clinicId);
        return ['working_hours_start' => $hours['start'], 'working_hours_end' => $hours['end'],
            'working_days' => $hours['days'], 'appointment_duration' => (string) $settings->get($clinicId, 'appointment_duration', '30')];
    }

    private function scheduleImpactSessionAllowed(): bool
    {
        $this->initPermissionService();
        return $this->permissionService->schedulingActor((int) session('active_clinic_id'), true) !== null;
    }

    private function scheduleImpactError(\Throwable|string $error): string
    {
        // Scheduling services return localized messages. Keep only a known key across a language switch.
        $reason = $error instanceof \DomainException ? $error->getMessage() : $error;
        foreach (['timezoneHasVisits', 'forbidden', 'invalidInput', 'schemaMissing', 'doctorsMissing', 'roomsMissing', 'cannotDisable', 'saveFailed', 'missingProof', 'staleProof',
            'missingDisposition', 'foreignDisposition', 'invalidDisposition', 'reasonRequired', 'unacknowledgedImpact'] as $key) {
            $text = lang('DoctorScheduleSettings.' . $key);
            if ($reason === $key || $reason === $text) return 'DoctorScheduleSettings.' . $key;
        }
        log_message('error', 'Schedule impact workflow failed.');
        return 'DoctorScheduleSettings.saveFailed';
    }

    private function roomBookingKey(mixed $token): ?string
    {
        return has_permission('settings', 'view') && has_permission('settings', 'edit')
            ? BookingDraft::pendingKey($token, (int) session('user_id'))
            : null;
    }

    public function updateRoom()
    {
        if ($redirect = $this->staleForm('hours')) {
            return $redirect;
        }
        $action = $this->request->getPost('room_action');
        $resume = $this->request->getPost('resume_booking');
        $bookingKey = $resume !== null ? $this->roomBookingKey($resume) : null;
        if ($resume !== null && (!$bookingKey || !in_array($action, ['create', 'reactivate'], true))) {
            return $this->settingsResult('hours', ['message'=>'DoctorScheduleSettings.bookingExpired']);
        }

        $actor = (int) (new \App\Libraries\IonAuth())->getUserId();
        try {
            if ($action === 'preference') {
                (new \App\Services\ClinicRoomLifecycleService())->prefer(
                    (int) session('active_clinic_id'), $actor, $this->request->getPost('doctor_id'),
                    $this->request->getPost('room_id'), $this->submittedRevision()
                );
                return $this->settingsResult('hours', ['success'=>'ClinicRooms.preferenceSaved'], fragment: '#clinic-doctors');
            }
            (new \App\Services\ClinicRoomLifecycleService())->save(
                (int) session('active_clinic_id'), $actor, $action,
                $this->request->getPost('room_id'), $this->request->getPost('room_name'),
                firstRoomOnly: $bookingKey !== null, revision: $this->submittedRevision()
            );
        } catch (\Throwable $e) {
            if ($bookingKey && $e instanceof \DomainException && $e->getMessage() === 'roomAlreadyReady') {
                return redirect()->to(base_url('appointment/create?resume_booking=' . $resume))
                    ->with('error', lang('Studio.roomAlreadyReady'));
            }
            $key = $e instanceof \DomainException && in_array($e->getMessage(), ['invalidName', 'invalidInput', 'retirementUnavailable', 'schemaMissing', 'forbidden'], true)
                ? $e->getMessage() : 'saveFailed';
            $errors = [];
            if ($key === 'invalidName') {
                $id = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getPost('room_id'));
                $errors['room-name-' . ($id ?? 'new')] = 'ClinicRooms.invalidName';
            }
            if ($e instanceof RecordChanged) {
                return $this->settingsResult('hours', ['message'=>'Settings.changed'], $resume);
            }
            $fragment = $resume === null ? '#treatment-rooms' : '#setting-room-name-new';
            $name = $this->request->getPost('room_name');
            if ($errors && is_string($name) && in_array($action, ['create', 'rename'], true)) {
                return $this->settingsResult('hours', [
                    'room_action' => $action, 'room_id' => $id, 'name' => $name,
                    'revision' => $this->submittedRevision(), 'errors' => $errors,
                ], $resume, $fragment);
            }
            return $this->settingsResult('hours', ['message'=>'ClinicRooms.' . $key], $resume, $fragment);
        }

        if ($bookingKey) {
            // Retire the submitted setup form. The booking will reread availability
            // and still require a choice when more than one room is bookable.
            $draft = session()->getTempdata($bookingKey);
            session()->removeTempdata($bookingKey);
            $next = BookingDraft::issue($draft, $actor);
            $destination = 'appointment/create' . ($next ? '?resume_booking=' . $next : '');
            return redirect()->to(base_url($destination))->with('success', lang('ClinicRooms.saved'));
        }
        return $this->settingsResult('hours', ['success'=>'ClinicRooms.saved'], fragment: '#treatment-rooms');
    }

    public function updateProviderSchedule()
    {
        if (!$this->scheduleImpactSessionAllowed()) return $this->response->setStatusCode(403);
        return $this->settingsResult('hours', ['message'=>'DoctorScheduleSettings.clinicHoursApply']);
    }

    private function providerSettingsContext(int $clinicId): array
    {
        $directory = new \App\Services\ProviderDirectoryService();
        $ready = $directory->isSchemaReady();
        $doctors = $ready ? $directory->listForClinic($clinicId) : [];
        return ['schema_ready' => $ready, 'members' => $doctors, 'has_bookable_doctors' => $doctors !== []];
    }

    public function updateKiosk()
    {
        $clinic = (int) session('active_clinic_id');
        if ($clinic <= 0 || session('global_mode') || $this->request->getPost('rendered_clinic_id') !== (string) $clinic) {
            return $this->kioskErrorResponse('UI.settingsClinicChanged', 409);
        }
        try {
            (new PlanGuard())->assertFeature($clinic, 'kiosk.enabled', ['route' => 'settings/updateKiosk']);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException | \DomainException) {
            return $this->kioskErrorResponse('UI.settingsKioskDisabledByPlan');
        } catch (\Throwable $error) {
            log_message('error', 'SETTINGS_KIOSK_GUARD_FAILED {exception}', ['exception' => get_class($error)]);
            return $this->kioskErrorResponse('Studio.kioskSaveUnknown', 503);
        }

        $pin = $this->request->getPost('kiosk_pin') ?? '';
        $confirm = $this->request->getPost('kiosk_pin_confirm') ?? '';
        $enable = $this->request->getPost('kiosk_enabled') ?? '0';
        if (!is_string($pin) || !is_string($confirm) || !in_array($enable, ['0', '1'], true)) {
            return $this->kioskErrorResponse('Studio.checkFields');
        }
        $pin = SettingsService::normalizeToLatinDigits($pin);
        $confirm = SettingsService::normalizeToLatinDigits($confirm);
        if ($pin !== $confirm) return $this->kioskErrorResponse('Studio.kioskPinMismatch', 400, $enable === '1');
        if ($pin !== '' && !preg_match('/^[0-9]{4,8}$/D', $pin)) {
            return $this->kioskErrorResponse('Studio.kioskPinLength', 400, $enable === '1');
        }
        if ($enable === '1' && $pin === '' && empty($this->getSettings()['kiosk_pin_hash'])) {
            return $this->kioskErrorResponse('Studio.kioskPinNeeded', 400, $enable === '1');
        }

        try {
            $revision = $this->request->getPost('kiosk_revision');
            if (!is_string($revision) || !$this->settingsModel->saveKiosk(
                $clinic, $revision, $enable === '1', $pin === '' ? null : password_hash($pin, PASSWORD_DEFAULT)
            )) {
                return $this->kioskErrorResponse('Studio.kioskChanged', 409);
            }
            $this->settingsService->reloadSettings();
        } catch (\Throwable $error) {
            log_message('error', 'SETTINGS_KIOSK_SAVE_FAILED {exception}', ['exception' => get_class($error)]);
            return $this->kioskErrorResponse('Studio.kioskSaveUnknown', 503);
        }
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => true, 'message' => lang('Studio.noticeKioskSaved')]);
        }
        return $this->settingsResult('kiosk', ['success'=>'Studio.noticeKioskSaved']);
    }

    private function kioskErrorResponse(string $message, int $status = 400, ?bool $enable = null)
    {
        if ($this->request->isAJAX()) {
            return $this->response->setStatusCode($status)->setJSON(['success' => false, 'message' => lang($message)]);
        }
        // Never flash a PIN or its confirmation back into the session.
        $revision = $this->request->getPost('kiosk_revision');
        if ($enable !== null && is_string($revision) && preg_match('/^[a-f0-9]{64}$/D', $revision)) {
            return $this->settingsResult('kiosk', [
                'revision'=>$revision, 'enabled'=>$enable, 'errors'=>['kiosk_pin'=>$message],
            ]);
        }
        return $this->settingsResult('kiosk', ['message'=>$message]);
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
        $clinic = (int) session('active_clinic_id');
        $type = $this->request->getPost('channel_type');
        if ($clinic <= 0 || session('global_mode')) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false]);
        }
        if ($type === 'whatsapp') {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'WhatsApp template configuration is managed from control plane. Clinics can only manage trigger enable/disable settings.',
            ]);
        }
        if (!in_array($type, ['email', 'sms'], true) || $this->request->getPost('action') !== 'save_config') {
            return $this->response->setStatusCode(400)->setJSON(['success' => false]);
        }
        if ($this->request->getPost('rendered_clinic_id') !== (string) $clinic) {
            return $this->channelFeedback($type, 'UI.settingsClinicChanged', 409);
        }

        try {
            $revision = $this->request->getPost('channel_revision');
            $json = $this->request->getPost('config_json');
            $data = is_string($json) ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : $this->request->getPost('config');
            if (!is_string($revision) || !is_array($data)) throw new \InvalidArgumentException();
            $next = (new ClinicNotificationChannelModel())->saveFromEditor(
                $clinic, $type, $data, $revision, $this->request->getPost('confirm_change') === '1'
            );
        } catch (\DomainException $error) {
            [$label, $status] = match ($error->getMessage()) {
                'address' => ['Studio.channelAddressNeeded', 422],
                'confirm' => ['Studio.channelConfirmChange', 422],
                'destination' => ['Studio.channelCredentialNeeded', 422],
                'unreadable' => ['Studio.channelUnreadable', 409],
                'revision' => ['Studio.channelChanged', 409],
                default => ['Studio.channelSaveFailed', 503],
            };
            if ($status === 422 && !$this->request->isAJAX()) {
                $draft = \App\Services\ClinicChannelSettings::draft($type, $data, $revision);
                return $this->settingsResult($type, ['message'=>$label, 'connection'=>$draft]);
            }
            return $this->channelFeedback($type, $label, $status);
        } catch (\InvalidArgumentException | \JsonException) {
            return $this->channelFeedback($type, 'Studio.checkFields', 422);
        } catch (\Throwable $error) {
            log_message('error', 'Channel settings write could not be confirmed: {type}', ['type' => get_class($error)]);
            return $this->channelFeedback($type, 'Studio.channelSaveFailed', 503);
        }
        return $this->channelFeedback($type, $next['replaced'] ? 'Studio.channelReplaced' : 'UI.toastSaved', 200, $next);
    }

    private function channelFeedback(string $type, string $key, int $status, array $connection = [])
    {
        if ($this->request->isAJAX()) {
            return $this->response->setHeader('Cache-Control', 'private, no-store')->setStatusCode($status)->setJSON([
                'success' => $status === 200, 'message' => lang($key), 'csrf_token' => csrf_hash(),
            ] + $connection);
        }
        // Never flash an SMTP password, API key or raw configuration on a redirect.
        return $this->settingsResult($type, [($status === 200 ? 'success' : 'message') => $key]);
    }

    public function getChannelConfig()
    {
        if (!$this->request->isAJAX()) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => 'Invalid request.']);
        }

        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        $channelType = strtolower(trim((string) $this->request->getPost('channel_type')));
        if ($clinicId <= 0 || !in_array($channelType, ['email', 'sms', 'whatsapp'], true)) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false]);
        }
        if ($channelType === 'whatsapp') {
            return $this->response->setJSON(['success' => true, 'config' => $this->whatsAppSetup($clinicId)]);
        }

        $editor = (new ClinicNotificationChannelModel())->editor($clinicId, $channelType);
        return $this->response->setHeader('Cache-Control', 'private, no-store')
            ->setJSON(['success' => $editor['readable']] + $editor);
    }

    public function testWhatsAppChannel()
    {
        if (!$this->request->isAJAX()) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => 'Invalid request.']);
        }

        $clinicId = ControlPlaneSubscriptionService::positiveId(session('active_clinic_id'));
        if ($clinicId <= 0 || $this->request->getPost('rendered_clinic_id') !== (string) $clinicId) {
            return $this->response->setStatusCode($clinicId <= 0 ? 403 : 409)->setJSON([
                'success' => false, 'message' => lang('UI.settingsClinicChanged'),
            ]);
        }

        $setup = $this->reviewedWhatsAppSetup($clinicId);
        $rendered = $this->request->getPost('setup_revision');
        // Older read-only callers request the current status without a rendered form.
        if ($rendered !== null && !RecordRevision::matches($rendered, $setup['checkRevision'])) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false, 'message' => lang('Studio.channelChanged'),
            ]);
        }
        return $this->response->setJSON([
            'success' => in_array($setup['state'], ['checked', 'off'], true),
            'message' => lang('Studio.wa_' . $setup['state']) . ' ' . lang('Studio.wa_local'),
        ]);
    }

    private function patientRehearsal(int $clinic): ?\App\Services\PatientWhatsAppRehearsal
    {
        if (!defined('ENVIRONMENT') || ENVIRONMENT !== 'testing' || $clinic <= 0 || session('global_mode')
            || session('is_impersonating') || session('impersonated_clinic_id') || !$this->hasPermission('settings', 'edit')) {
            return null;
        }
        $actor = (int) session('user_id');
        if ($actor <= 0 || $clinic !== (int) session('active_clinic_id')) {
            return null;
        }
        return session("wa_practice_{$clinic}_{$actor}") ?? new \App\Services\PatientWhatsAppRehearsal($clinic, $actor);
    }

    public function rehearsePatientWhatsApp()
    {
        $clinic = (int) session('active_clinic_id');
        $practice = $this->patientRehearsal($clinic);
        if (!$practice) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if ($stale = $this->staleForm('whatsapp')) {
            return $stale;
        }
        $actor = (int) session('user_id');
        $back = redirect()->to('/settings?tab=communications&subtab=whatsapp#wa-practice');
        try {
            $practice->act($clinic, $actor, $this->request->getPost());
        } catch (\DomainException) {
            return $back->with('error', lang('Studio.wa_review'));
        }
        session()->set("wa_practice_{$clinic}_{$actor}", $practice);
        return $back;
    }

    public function updateWhatsAppAutomationSettings()
    {
        if ($stale = $this->staleForm('whatsapp')) {
            return $stale;
        }
        $clinicId = (int) session('active_clinic_id');
        $policyModel = new WhatsAppTenantPolicyModel();
        $policy = $this->getWhatsAppPolicySettings($clinicId);
        $input = $this->request->getPost('trigger_toggles');
        $toggles = $policy['trigger_toggles_json'];
        $defaults = $this->getDefaultWhatsAppTriggerToggles();
        $blocked = static fn () => redirect()->to('/settings?tab=whatsapp')->with('error', lang('Studio.wa_review'));
        if ($this->request->getPost('workflow_revision') !== $policy['revision']
            || !is_array($input) || !$input || array_diff_key($input, $defaults)) {
            return $blocked();
        }

        // Recheck only new opt-ins. A manager can always turn off a saved preference.
        $setup = null;
        foreach ($input as $key => $value) {
            if (!in_array($value, ['0', '1'], true)) {
                return $blocked();
            }
            if ($value === '1' && (int) $toggles[$key] !== 1) {
                $setup ??= $this->whatsAppSetup($clinicId, $policy);
                if (empty($setup['workflows'][$key]['available'])) {
                    return $blocked();
                }
            }
            $toggles[$key] = (int) $value;
        }

        if ($toggles !== $policy['trigger_toggles_json']) {
            $payload = ['trigger_toggles_json' => json_encode($toggles, JSON_THROW_ON_ERROR)];
            try {
                // A concurrent first insert loses on the unique clinic key. Never upsert over it.
                $saved = empty($policy['id'])
                    ? $policyModel->insert(['clinic_id' => $clinicId] + $payload)
                    : $policyModel->replaceTriggersIfCurrent($clinicId, (int) $policy['id'],
                        $policy['originalTriggers'], $payload['trigger_toggles_json']);
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
                return $blocked();
            }
            if (!$saved) {
                return $blocked();
            }
        }

        return redirect()->to('/settings?tab=whatsapp')
            ->with('success', lang('Studio.noticeWhatsAppSaved'));
    }

    private function alertResult(string $message, ?int $membership = null, array $values = [], ?string $revision = null)
    {
        if (session('global_mode') || !ControlPlaneSubscriptionService::positiveId(session('active_clinic_id'))
            || !ControlPlaneSubscriptionService::positiveId(session('user_id'))) {
            return redirect()->to('/' . self::ALERTS_PATH);
        }
        $token = FormRetry::issue(session(), self::ALERTS_PATH, compact('message', 'membership', 'values', 'revision'));
        return redirect()->to('/' . self::ALERTS_PATH . '&retry=' . $token);
    }

    public function updateNotifications()
    {
        if ($redirect = $this->staleForm('alerts')) {
            return $redirect;
        }
        $user = ControlPlaneSubscriptionService::positiveId(session('user_id'));
        $clinic = ControlPlaneSubscriptionService::positiveId(session('active_clinic_id'));
        $alerts = $this->activeAlerts();
        if (!$alerts || $this->request->getPost('rendered_membership_id') !== (string) $alerts['id']
            || !$this->hasPermission('settings', 'edit')) {
            return $this->alertResult('Studio.alertUnavailable');
        }

        $input = $this->request->getPost('preferences');
        if (!is_array($input) || count($input) !== count(ClinicUserModel::ALERT_DEFAULTS)) {
            return $this->alertResult('Studio.alertInvalid', $alerts['id']);
        }
        $values = [];
        foreach (ClinicUserModel::ALERT_DEFAULTS as $key => $default) {
            if (!in_array($input[$key] ?? null, ['0', '1'], true)) {
                return $this->alertResult('Studio.alertInvalid', $alerts['id']);
            }
            $values[$key] = (int) $input[$key];
        }
        $revision = $this->submittedRevision();
        try {
            $saved = (new ClinicUserModel())->saveActiveAlerts($user, $clinic, $alerts['id'], $values, $revision);
        } catch (RecordChanged) {
            return $this->alertResult('Settings.changed', $alerts['id']);
        } catch (\Throwable) {
            $saved = false;
        }
        return $this->alertResult($saved ? 'Studio.noticePreferencesSaved' : 'Studio.alertRetry',
            $alerts['id'], $values, $revision);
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

        return redirect()->to('/settings?tab=backup')->with('success', lang('Studio.noticeRetentionSaved'));
    }

    public function updateSecurity()
    {
        return redirect()->to('/settings?tab=system')->with('error', 'Security settings are not managed from a dedicated tenant section yet.');
    }

    private function whatsAppSupport(string $request): ?array
    {
        // Only use platform support fields. Never route requests to a clinic or sender number.
        $platform = new SettingsModel();
        $read = static function (string $field) use ($platform): string {
            $value = $platform->getGlobalSetting('platform_support_' . $field, '');
            return is_string($value) ? trim($value) : '';
        };
        $request = rawurlencode($request);
        foreach (['whatsapp_primary', 'whatsapp_secondary'] as $field) {
            $number = str_replace([' ', '-'], '', $read($field));
            if (preg_match('/^\+?([1-9][0-9]{7,14})$/D', $number, $match)) {
                return ['action' => 'chat', 'url' => 'https://wa.me/' . $match[1] . '?text=' . $request];
            }
        }
        $email = $read('email');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) && preg_match('/^[a-z0-9._+-]+@/i', $email)) {
            return ['action' => 'email', 'url' => 'mailto:' . $email . '?body=' . $request];
        }
        $phone = str_replace([' ', '-'], '', $read('phone'));
        if (preg_match('/^\+?[0-9]{8,15}$/D', $phone)) {
            return ['action' => 'call', 'url' => 'tel:' . $phone];
        }
        $website = $read('website');
        if (filter_var($website, FILTER_VALIDATE_URL) && parse_url($website, PHP_URL_SCHEME) === 'https'
            && parse_url($website, PHP_URL_USER) === null) {
            return ['action' => 'website', 'url' => $website];
        }
        return null;
    }

    private function reviewedWhatsAppSetup(int $clinicId): array
    {
        $policy = $this->getWhatsAppPolicySettings($clinicId);
        $setup = $this->whatsAppSetup($clinicId, $policy);
        // Compare the saved choices and the setup shown to the clinic, independent of delivery history.
        return $setup + [
            'revision' => $policy['revision'],
            'checkRevision' => RecordRevision::of('whatsapp-setup', ['policy' => $policy['revision']], $setup),
        ];
    }

    /** Local evidence only. Never return provider values, template details or policy records. */
    private function whatsAppSetup(int $clinicId, ?array $policy = null): array
    {
        $policy ??= $this->getWhatsAppPolicySettings($clinicId);
        $channels = new \App\Models\ClinicNotificationChannelModel();
        $channel = $channels->where('clinic_id', $clinicId)->where('channel_type', 'whatsapp')->first();
        $config = $channels->getConfig($clinicId, 'whatsapp');
        $secrets = new PlatformSecretModel();
        $clinic = WhatsAppClient::clinicSenderId(is_array($config) ? $config : []);
        $platform = trim((string) $secrets->getSecret('wa_phone_number_id'));
        $sender = match (true) {
            !is_array($config) || !$config => 'missing',
            $clinic === '' => 'missing',
            $platform === $clinic => 'platform',
            default => 'clinic',
        };
        $configured = (string) ($channel['configured_by_clinic'] ?? '') === '1' && $sender !== 'missing';
        foreach (['wa_access_token', 'wa_app_secret', 'wa_verify_token'] as $key) {
            $configured = $configured && trim((string) $secrets->getSecret($key)) !== '';
        }
        $validated = (string) ($channel['validated'] ?? '') === '1';
        $state = match (true) {
            !$channel => 'setup',
            !empty($policy['suspended']) => 'paused',
            (string) ($channel['enabled_by_superadmin'] ?? '') !== '1' => $configured ? 'paused' : 'setup',
            !(new PlanGuard())->allowsWhatsAppSetup($clinicId) => 'plan',
            !$configured => 'setup',
            !$validated => 'validation',
            !WhatsAppCallQuota::hasPolicy($policy, new \DateTimeImmutable()) => 'limits',
            default => 'checked',
        };

        $workflows = [];
        foreach ($this->whatsAppTemplateRegistry->getTriggerReadiness() as $key => $check) {
            $workflows[$key] = [
                'selected' => (int) $policy['trigger_toggles_json'][$key] === 1,
                'available' => $state === 'checked' && $check['enabled'] && $check['ready'],
            ];
        }
        if ($state === 'checked') {
            $available = array_filter($workflows, static fn ($workflow) => $workflow['available']);
            if (!$available) {
                $state = 'restricted';
            } elseif (!in_array(true, array_column($available, 'selected'), true)) {
                $state = 'off';
            }
        }
        // Missing webhook credentials alone do not stop outbound delivery.
        $inactive = empty($channel['enabled_by_superadmin']) || empty($channel['configured_by_clinic'])
            || empty($channel['validated']) || !empty($policy['suspended']);
        return compact('sender', 'configured', 'validated', 'state', 'workflows', 'inactive');
    }

    private function getSettings()
    {
        $settings = $this->settingsModel->getAllSettings();
        $defaults = $this->getDefaultSettings();
        return array_merge($defaults, $settings);
    }

    private function getDefaultSettings()
    {
        return ClinicSettingsReview::SYSTEM + ClinicSettingsReview::HOURS + [
            'currency' => 'ILS',
            'currency_position' => 'after',
            'finance_auto_post_inventory_cogs' => 1,
        ];
    }

    private function activeAlerts(): ?array
    {
        if (session('global_mode') || session('is_impersonating') || session('impersonated_clinic_id')) {
            return null;
        }
        try {
            return (new ClinicUserModel())->activeAlerts(
                ControlPlaneSubscriptionService::positiveId(session('user_id')),
                ControlPlaneSubscriptionService::positiveId(session('active_clinic_id'))
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private function getDefaultWhatsAppTriggerToggles(): array
    {
        return $this->whatsAppTriggerCatalog->defaultTriggerToggles();
    }

    private function getWhatsAppPolicySettings(int $clinicId): array
    {
        $policy = (new WhatsAppTenantPolicyModel())
            ->where('clinic_id', $clinicId)
            ->first();

        if (!is_array($policy)) {
            $policy = [];
        }

        $triggers = $policy['trigger_toggles_json'] ?? null;
        $policy['originalTriggers'] = $triggers;
        $policy['revision'] = hash('sha256', serialize([$clinicId, $policy['id'] ?? null, $triggers]));
        if (is_string($triggers)) {
            $triggers = json_decode($triggers, true);
        }
        if (!is_array($triggers)) {
            $triggers = [];
        }

        return array_merge($policy, [
            'trigger_toggles_json' => array_merge($this->getDefaultWhatsAppTriggerToggles(), $triggers),
        ]);
    }

    private function getBackups(): array
    {
        return [];
    }

    private function saveSettings($data)
    {
        foreach ($data as $key => $value) {
            $type = is_array($value) ? 'json' : 'string';
            if (!$this->settingsModel->setSetting($key, $value, $type)) return false;
        }
        return true;
    }


    private function currentLogo(int $clinic, mixed $path): ?string
    {
        $id = \App\Services\ClinicLogoReference::id($path);
        if ($id === null) {
            return null;
        }
        $attachment = (new \App\Models\FileAttachmentModel($this->profileDb))->findByClinic($clinic, $id);
        return ($attachment['entity_type'] ?? '') === 'logo' ? site_url('file/inline/' . $id) : null;
    }
}
