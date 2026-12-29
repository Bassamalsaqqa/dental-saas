<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Services\WhatsAppOptOutText;
use App\Services\SettingsService;
use App\Services\PlatformWhatsAppActivity;
use App\Services\WhatsAppTemplateRegistryService;
use App\Models\ClinicNotificationChannelModel;
use App\Models\NotificationAttemptModel;
use App\Models\PlatformSecretModel;
use App\Models\WhatsAppDeliveryEventModel;
use App\Models\WhatsAppOptoutModel;
use App\Libraries\PlatformFormResult;
use App\Libraries\WhatsAppNavigation;
use App\Services\WhatsAppPolicyEditor;
use App\Services\ControlPlaneSubscriptionService;
use App\Services\ControlPlaneAuditService;
use App\Services\ControlPlaneWhatsAppTestSendService;
use App\Services\WhatsAppTriggerCatalog;
use CodeIgniter\Exceptions\PageNotFoundException;

class WhatsApp extends BaseController
{
    private const ALLOWED_SECRET_KEYS = [
        'wa_access_token',
        'wa_app_secret',
        'wa_verify_token',
        'wa_phone_number_id',
    ];

    protected ControlPlaneAuditService $auditService;
    protected WhatsAppTriggerCatalog $triggerCatalog;

    public function __construct()
    {
        $this->auditService = new ControlPlaneAuditService();
        $this->triggerCatalog = new WhatsAppTriggerCatalog();
    }

    public function index(string $activeTab = 'overview')
    {
        $tab = $this->request->getGet('tab');
        $requestedTab = is_string($tab) ? strtolower($tab) : $activeTab;
        if (in_array($requestedTab, ['secrets', 'policies'], true)) {
            $pane = $requestedTab === 'policies' ? 'policies' : 'credentials';
            return redirect()->to(base_url('controlplane/settings?tab=whatsapp-templates&wa_tab=' . $pane));
        }
        if (!in_array($requestedTab, WhatsAppNavigation::AREAS, true)) {
            $requestedTab = 'overview';
        }

        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/whatsapp',
            'tab' => $requestedTab,
        ]);

        $selection = ControlPlaneSubscriptionService::positiveId($this->request->getGet('clinic_id'));
        $clinic = null;
        if ($selection && in_array($requestedTab, ['activity','optouts','send'], true)) {
            $clinic = (new \App\Models\ClinicModel())->select('id,name')->find($selection);
            if (!$clinic) {
                throw PageNotFoundException::forPageNotFound();
            }
        }
        if (in_array($requestedTab, ['activity','send'], true)) {
            $this->response->setHeader('Cache-Control', 'private, no-store');
        }
        $testId = ControlPlaneSubscriptionService::positiveId($this->request->getGet('test_id'));
        try {
            $data = match ($requestedTab) {
                'overview' => $this->overview(),
                'activity' => PlatformWhatsAppActivity::summarize(
                    (new NotificationAttemptModel())->getControlPlaneRecentWhatsAppAttempts(50, $clinic['id'] ?? null)
                ) + [
                    'test_id'=>$testId,
                    'test_status'=>PlatformWhatsAppActivity::testStatus($selection, (int) session('user_id'), $testId),
                ],
                'webhooks' => $this->buildWebhookConsole((new WhatsAppDeliveryEventModel())->getRecentEvents(50)),
                'optouts' => ['rows'=>(new WhatsAppOptoutModel())->getControlPlaneRecentOptouts(50, $clinic['id'] ?? null)],
                'send' => [
                    'test_send_clinics'=>$this->getTestSendClinics(),
                    'trigger_catalog'=>$this->triggerCatalog->all(),
                    'templates'=>(new WhatsAppTemplateRegistryService())->getGlobalConfig(),
                ],
                default => [],
            };
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException | \Error $error) {
            // A failed read cannot establish zero deliveries or a successful test.
            log_message('error', 'PLATFORM_WHATSAPP_READ_FAILED {area} {type}', [
                'area'=>$requestedTab, 'type'=>get_class($error),
            ]);
            // Preserve the original review without consuming it on the failed read.
            $retryPath = self::consolePath($requestedTab, $selection, $testId);
            $result = $this->request->getGet('result');
            if (is_string($result) && preg_match('/^[a-f0-9]{32}$/D', $result)) {
                $retryPath .= '&result=' . $result;
            }
            $this->response->setStatusCode(503)->noCache();
            return view('control_plane/whatsapp', [
                'title'=>lang('Studio.woTitle'), 'active_tab'=>$requestedTab,
                'selected_clinic'=>$clinic, 'retryPath'=>$retryPath, 'language_form'=>null,
            ]);
        }
        $feedback = $this->consoleFeedback($requestedTab, $selection, $testId, $data);
        return view('control_plane/whatsapp', $data + $feedback + [
            'language_form'=>null,
            'title'=>lang('Studio.woTitle'), 'active_tab'=>$requestedTab, 'selected_clinic'=>$clinic,
        ]);
    }

    private function overview(): array
    {
        $since = date('Y-m-d H:i:s', time() - 86400);
        $attempts = new NotificationAttemptModel();
        $counts = $attempts->getControlPlaneWhatsAppCountsSince($since);
        $summary = PlatformWhatsAppActivity::summarize($attempts->getControlPlaneRecentWhatsAppAttempts());
        $summary['rows'] = array_slice($summary['rows'], 0, 8);
        $summary['issues'] = array_slice($summary['issues'], 0, 8);

        return $summary + ['stats'=>[
            'Attempts24'=>$counts['total'],
            'Sent24'=>$counts['sentish'],
            'Failed24'=>$counts['failed'],
            'Read24'=>$counts['read'],
            'Events24'=>(new WhatsAppDeliveryEventModel())->countSinceProcessed($since),
            'Optouts24'=>(new WhatsAppOptoutModel())->countSince($since),
            'FailureRate'=>$counts['total'] ? number_format(100 * $counts['failed'] / $counts['total'], 1) . '%' : '—',
        ]];
    }

    private const REVIEWS = 'platform_whatsapp_reviews';

    private const TEST_LABELS = [
        'clinic_id'=>'Clinic', 'target_number'=>'Target', 'send_mode'=>'SendMode', 'message'=>'Message',
        'template_source'=>'TemplateSource', 'template_name'=>'TemplateName', 'template_language'=>'TemplateLanguage',
        'trigger_key'=>'Trigger', 'template_components_json'=>'Components', 'template_header_text'=>'Header',
        'template_body_params'=>'BodyParams', 'template_button_type'=>'ButtonType',
        'template_button_index'=>'ButtonIndex', 'template_button_value'=>'ButtonValue',
    ];

    /** Keep a bounded editor draft on validation failure. Never forward a truncated value for review. */
    private function testInput(): array
    {
        $rules = [
            'clinic_id' => 'required|is_natural_no_zero',
            'target_number' => 'required|max_length[32]',
            'send_mode' => 'required|in_list[text,template]',
            'message' => 'permit_empty|max_length[2000]',
            'template_source' => 'permit_empty|in_list[explicit,fallback,trigger_template]',
            'template_name' => 'permit_empty|max_length[120]',
            'template_language' => 'permit_empty|max_length[20]',
            'trigger_key' => 'permit_empty|max_length[64]',
            'template_components_json' => 'permit_empty|max_length[4000]',
            'template_header_text' => 'permit_empty|max_length[120]',
            'template_body_params' => 'permit_empty|max_length[2000]',
            'template_button_type' => 'permit_empty|in_list[quick_reply,url]',
            'template_button_index' => 'permit_empty|is_natural',
            'template_button_value' => 'permit_empty|max_length[512]',
        ];

        $post = $this->request->getPost();
        $input = [];
        $invalid = null;
        foreach (array_keys($rules) as $field) {
            $raw = $post[$field] ?? '';
            if (!is_string($raw) && !is_int($raw)) {
                $invalid ??= $field;
                $raw = '';
            }
            $value = trim(str_replace(["\r\n", "\r"], "\n", (string) $raw));
            if (mb_strlen($value) > 5000) $invalid ??= $field;
            $input[$field] = mb_substr($value, 0, 5000);
        }
        $input['target_number'] = SettingsService::normalizeToLatinDigits($input['target_number']);
        $input['clinic_id'] = ControlPlaneSubscriptionService::positiveId($input['clinic_id']);
        if (!$input['clinic_id']) $invalid ??= 'clinic_id';
        if (!$this->validateData($input, $rules)) $invalid ??= array_key_first($this->validator->getErrors()) ?? 'clinic_id';
        return [$input, $invalid];
    }

    private static function consolePath(string $tab, int $clinic, int $test): string
    {
        return 'controlplane/whatsapp?' . http_build_query(array_filter([
            'tab'=>$tab, 'clinic_id'=>$clinic, 'test_id'=>$test,
        ]));
    }

    private function consoleResult(string $tab, int $clinic, array $feedback, int $test = 0)
    {
        $path = self::consolePath($tab, $clinic, $test);
        $token = PlatformFormResult::issue(session(), $path, $feedback);
        return redirect()->to(base_url("$path&result=$token") . ($test ? '#message-result' : ''));
    }

    private function consoleFeedback(string $tab, int $clinic, int $test, array $data): array
    {
        $path = self::consolePath($tab, $clinic, $test);
        try {
            $result = PlatformFormResult::take(session(), $path, $this->request->getGet('result'),
                review: static function (array $result) use ($clinic, $data) {
                    // Never let a draft silently move to a different clinic when a channel disappears.
                    if (isset($result['input']) && $clinic && !in_array($clinic,
                        array_map('intval', array_column($data['test_send_clinics'], 'clinic_id')), true)) {
                        unset($result['input']);
                        $result['error'] = 'SettingError';
                        $result['field'] = 'clinic_id';
                    }
                    return $result;
                }) ?? [];
        } catch (PageNotFoundException) {
            $result = ['error'=>'Changed'];
        }

        $field = $result['field'] ?? null;
        $error = isset($result['error']) ? lang('Studio.wo' . $result['error']) : null;
        if (isset(self::TEST_LABELS[$field])) {
            $error = lang('Studio.wo' . self::TEST_LABELS[$field]) . ' · ' . $error;
        }
        $success = null;
        if (isset($result['outcome']) && !empty($data['test_status'])) {
            $success = lang('Studio.woTestRecorded', [$test, lang('Studio.woOutcome_' . $result['outcome'])]);
        }
        return [
            'input'=>$result['input'] ?? [],
            'invalid_field'=>!empty($data['test_send_clinics']) ? $field : null,
            'platformOutcome'=>['success'=>$success, 'error'=>$error, 'token'=>$result['languageRetry'] ?? null],
        ];
    }

    private function testEditor(array $input, ?string $error, ?string $field = null)
    {
        $field ??= match ($error) {
            'JsonInvalid'=>'template_components_json',
            'MessageRequired'=>'message',
            'BadNumber'=>'target_number',
            'MissingTemplate', 'TemplateProblem'=>match ($input['template_source']) {
                'fallback'=>'template_source', 'trigger_template'=>'trigger_key', default=>'template_name',
            },
            'SettingError'=>'clinic_id',
            default=>null,
        };
        if ($field) $error ??= 'CheckField';
        if ($error === 'SettingError' && !(new \App\Models\ClinicModel())->select('id')->find($input['clinic_id'])) {
            return $this->consoleResult('send', 0, compact('error', 'field'));
        }
        return $this->consoleResult('send', $input['clinic_id'], compact('input', 'field', 'error'));
    }

    /** Confirm, edit and language change consume the same one-use review. */
    private function takeReview(mixed $key): ?array
    {
        $reviews = session(self::REVIEWS) ?? [];
        $actor = (int) session('user_id');
        $review = is_string($key) ? ($reviews[$key] ?? null) : null;
        if ($actor <= 0 || ($review['user'] ?? null) !== $actor || !is_string($review['revision'] ?? null)) {
            return null;
        }
        unset($reviews[$key]);
        session()->set(self::REVIEWS, $reviews);
        return $review;
    }

    /** This endpoint can only prepare a review or return to the form. */
    public function reviewTest()
    {
        [$input, $invalid] = $this->testInput();
        $previous = $this->request->getPost('review');
        $prior = $previous !== null ? $this->takeReview($previous) : null;
        if (($previous !== null && !$prior) || (int) session('user_id') <= 0) {
            return $this->testEditor($input, 'Changed');
        }
        if ($invalid) return $this->testEditor($input, null, $invalid);
        if ($this->request->getPost('edit') === '1') return $this->testEditor($input, null);
        $prepared = (new ControlPlaneWhatsAppTestSendService())->review($input);
        if (!$prepared['ok']) return $this->testEditor($input, $prepared['reason']);

        if ($prior && !hash_equals($prior['revision'], $prepared['revision'])) {
            return $this->testEditor($input, 'Changed');
        }

        // One use in this session. Keep only the fingerprint, never the recipient or message.
        $reviews = session(self::REVIEWS) ?? [];
        $key = bin2hex(random_bytes(16));
        $reviews[$key] = ['user'=>(int) session('user_id'), 'revision'=>$prepared['revision']];
        session()->set(self::REVIEWS, array_slice($reviews, -8, null, true));
        $this->response->setHeader('Cache-Control', 'private, no-store');
        return view('control_plane/whatsapp/review', [
            'title'=>lang('Studio.woReviewed'), 'prepared'=>$prepared, 'input'=>$input, 'key'=>$key,
            'language_form'=>'messaging-review', 'platformOutcome'=>['success'=>null],
        ]);
    }

    public function sendTest()
    {
        [$input, $invalid] = $this->testInput();
        $review = $this->takeReview($this->request->getPost('review'));
        if (!$review) return $this->testEditor($input, 'Changed');
        $actor = $review['user'];
        if ($invalid) return $this->testEditor($input, null, $invalid);
        $result = (new ControlPlaneWhatsAppTestSendService())->send($input, $actor, $review['revision']);

        $auditMetadata = [
            'clinic_id' => $input['clinic_id'],
            'send_mode' => $input['send_mode'],
            'ok' => $result['ok'] ?? false,
        ];

        if (!$result['ok']) {
            $auditMetadata['reason'] = $result['reason'];
            $reference = (int) ($result['notification_id'] ?? 0);
            if ($reference > 0) $auditMetadata['notification_id'] = $reference;
            $this->auditService->logEvent('controlplane_whatsapp_test_send', [
                'route' => '/controlplane/whatsapp/send-test',
                'method' => 'POST',
                'metadata' => $auditMetadata,
            ]);

            if ($result['reason'] === 'TestUnknown') {
                return $this->consoleResult('activity', $input['clinic_id'], ['error'=>'TestUnknown'], $reference);
            }
            return $this->testEditor($input, $result['reason']);
        }

        $notification = $result['notification'];
        $attempt = $result['attempt'] ?? null;
        $auditMetadata['notification_id'] = (int) ($notification['id'] ?? 0);
        $auditMetadata['notification_status'] = (string) ($notification['status'] ?? 'unknown');
        $auditMetadata['attempt_id'] = (int) ($attempt['id'] ?? 0);
        $auditMetadata['attempt_status'] = (string) ($attempt['status'] ?? 'none');
        $auditMetadata['provider_message_id'] = (string) ($attempt['provider_message_id'] ?? '');

        $this->auditService->logEvent('controlplane_whatsapp_test_send', [
            'route' => '/controlplane/whatsapp/send-test',
            'method' => 'POST',
            'metadata' => $auditMetadata,
        ]);

        $status = PlatformWhatsAppActivity::outcome($notification['status'] ?? null);
        return $this->consoleResult('activity', $input['clinic_id'], ['outcome'=>$status], (int) $notification['id']);
    }

    private function settingsResult(string $pane, array $feedback)
    {
        $token = PlatformFormResult::issue(session(), "settings/whatsapp/$pane", $feedback);
        return redirect()->to(base_url("controlplane/settings?tab=whatsapp-templates&wa_tab=$pane&result=$token"));
    }

    public function rotateSecret()
    {
        $secretKey = $this->request->getPost('secret_key');
        $credential = in_array($secretKey, self::ALLOWED_SECRET_KEYS, true) ? $secretKey : null;
        $newValue = $this->request->getPost('new_value');
        $note = $this->request->getPost('rotation_note') ?? '';
        if ($credential === null
            || !is_string($newValue) || trim($newValue) === '' || !is_string($note)) {
            return $this->settingsResult('credentials', ['error'=>'Studio.psCredentialInvalid', 'credential'=>$credential]);
        }

        try {
            $saved = (new PlatformSecretModel())->setSecret(
                $secretKey, trim($newValue), (int) session()->get('user_id') ?: null, trim($note) !== '' ? trim($note) : null
            );
        } catch (\Throwable $error) {
            $saved = false;
            log_message('error', 'PLATFORM_CREDENTIAL_SAVE_FAILED {type}', ['type'=>get_class($error)]);
        }
        if (!$saved) return $this->settingsResult('credentials', ['error'=>'Studio.psFailed', 'credential'=>$credential]);

        $this->auditService->logEvent('controlplane_whatsapp_secret_rotated', [
            'route' => '/controlplane/whatsapp/rotate-secret',
            'method' => 'POST',
            'metadata' => [
                'secret_key' => $secretKey,
            ],
        ]);

        return $this->settingsResult('credentials', ['saved'=>'Studio.psCredentialUpdated']);
    }

    public function updatePolicy()
    {
        return $this->savePolicy(false);
    }

    public function setEmergencyPause()
    {
        return $this->savePolicy(true);
    }

    private function savePolicy(bool $emergency)
    {
        $input = $this->request->getPost();
        $clinic = ControlPlaneSubscriptionService::positiveId($input['clinic_id'] ?? null);
        $origin = WhatsAppNavigation::origin($input['from'] ?? null, $input['q'] ?? null, $input['page'] ?? null);
        if (!$clinic) {
            return $this->settingsResult('policies', ['error'=>'Studio.psPolicyStale']);
        }
        $result = (new WhatsAppPolicyEditor())->save($clinic, $input, $emergency);
        $success = !isset($result['error']);
        if ($success) {
            $this->auditService->logEvent($emergency ? 'controlplane_whatsapp_emergency_pause' : 'controlplane_whatsapp_policy_updated', [
                'route' => $emergency ? '/controlplane/whatsapp/emergency-pause' : '/controlplane/whatsapp/policy',
                'method' => 'POST',
                'metadata' => $result['metadata'],
            ]);
            $message = $emergency ? ($result['metadata']['suspended'] ? 'psPauseOn' : 'psPauseOff') : 'psPolicySaved';
        } else {
            $message = $result['error'];
        }
        $token = PlatformFormResult::issue(session(), WhatsAppNavigation::clinic($clinic, $origin), [
            'success'=>$success, 'label'=>'Studio.' . $message,
        ]);
        return redirect()->to(base_url(WhatsAppNavigation::clinic($clinic, $origin + ['section'=>'whatsapp', 'result'=>$token])));
    }

    private function getTestSendClinics(): array
    {
        $channelModel = new ClinicNotificationChannelModel();

        return $channelModel
            ->withoutTenantScope()
            ->select('clinic_notification_channels.clinic_id, clinics.name AS clinic_name, clinic_notification_channels.provider_type, clinic_notification_channels.last_tested_at')
            ->join('clinics', 'clinics.id = clinic_notification_channels.clinic_id', 'left')
            ->where('clinic_notification_channels.channel_type', 'whatsapp')
            ->where('clinic_notification_channels.enabled_by_superadmin', 1)
            ->where('clinic_notification_channels.configured_by_clinic', 1)
            ->where('clinic_notification_channels.validated', 1)
            ->orderBy('clinics.name', 'ASC')
            ->findAll();
    }

    private function buildWebhookConsole(array $rows): array
    {
        $items = [];

        foreach ($rows as $row) {
            $type = strtolower((string) ($row['event_type'] ?? ''));
            $kind = match (true) {
                str_starts_with($type, 'status:') => 'StatusEvent',
                str_starts_with($type, 'message:') => 'MessageEvent',
                in_array($type, ['identity:user_id_update', 'user_id_update'], true) => 'IdentityEvent',
                default => 'OtherEvent',
            };
            if (in_array($type, WhatsAppOptOutText::EVENT_TYPES, true)) {
                $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
                if (!is_array($payload)) $payload = [];
                // entry and change may also contain unrelated messages.
                $message = array_key_exists('message', $payload) ? $payload['message'] : $payload;
                $body = $message['text']['body'] ?? null;
                if (($payload['withdrawal_requested'] ?? false) === true || WhatsAppOptOutText::matches($body)) {
                    $kind = 'VerifyStop';
                }
            }

            $time = (string) ($row['processed_at'] ?? '');
            $items[] = [
                'id' => (int) ($row['id'] ?? 0),
                'kind' => $kind,
                'time' => preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $time) ? $time : null,
            ];
        }

        return ['rows' => $items];
    }
}
