<?php

namespace Tests\Unit;

use App\Libraries\PlatformFormResult;
use App\Models\ClinicNotificationChannelModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\PatientModel;
use App\Models\PlatformSecretModel;
use App\Models\SettingsModel;
use App\Models\WhatsAppTenantPolicyModel;
use App\Services\PatientWhatsAppContact;
use App\Services\PermissionService;
use App\Services\PlanGuard;
use App\Services\WhatsAppPolicyEditor;
use App\Services\WhatsAppTemplateRegistryService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

final class WhatsAppPhase5EndpointsTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testSettingsTestWhatsAppChannelRequiresAjax(): void
    {
        $response = $this->postWithCsrf(
            '/settings/testWhatsAppChannel',
            [],
            $this->tenantSession('settings')
        );

        $response->assertStatus(400);
        $response->assertJSONFragment([
            'success' => false,
            'message' => 'Invalid request.',
        ]);
    }

    public function testSettingsTestWhatsAppChannelReturnsNotConfiguredWhenChannelMissing(): void
    {
        $tenant = $this->tenantSession('settings', missingChannel: true);
        $response = $this->postWithCsrf(
            '/settings/testWhatsAppChannel',
            ['rendered_clinic_id' => (string) $tenant['active_clinic_id']],
            $tenant,
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertStatus(200);
        $response->assertJSONFragment([
            'success' => false,
            'message' => lang('Studio.wa_setup') . ' ' . lang('Studio.wa_local'),
        ]);
    }

    public function testSettingsTestWhatsAppChannelRejectsMissingClinic(): void
    {
        $tenant = $this->tenantSession('settings');
        $missing = (int) $this->db->table('clinics')->selectMax('id')->get()->getRow('id') + 1;
        $tenant['active_clinic_id'] = $missing;
        $response = $this->postWithCsrf(
            '/settings/testWhatsAppChannel',
            ['rendered_clinic_id' => (string) $missing],
            $tenant,
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertStatus(403);
        $response->assertJSONFragment(['error' => ['code' => 'tenant_context_forbidden']]);
        $response->assertSessionMissing('active_clinic_id');
    }

    public function testSettingsGetChannelConfigReturnsOnlyClinicWhatsAppStatus(): void
    {
        $tenant = $this->tenantSession('settings');
        $clinicId = $tenant['active_clinic_id'];
        $operator = $this->operatorSession();
        $channelModel = new ClinicNotificationChannelModel();
        $secretModel = new PlatformSecretModel();
        $settingsModel = new SettingsModel();

        // Roll back the entire fixture, including previously absent rows and validation flags.
        $this->assertTrue($this->db->transBegin());
        try {
            $this->assertNotFalse($channelModel->setConfig($clinicId, 'whatsapp', [
                'api_version' => 'v22.0',
                'phone_number_id' => '1234567890',
            ], true));
            $this->assertNotFalse($secretModel->setSecret('wa_phone_number_id', '1234567890', $operator['user_id'], 'phpunit'));
            $this->assertTrue($settingsModel->setGlobalSetting(WhatsAppTemplateRegistryService::SETTINGS_KEY_TRIGGER_TEMPLATES, [
                'appointment_reminder' => [
                    'name' => 'appointment_reminder_ar_v1',
                    'language' => 'ar',
                    'header_param_key' => 'clinic_name',
                    'body_param_keys' => ['patient_name', 'appointment_date', 'appointment_time', 'clinic_name'],
                    'button_type' => '',
                    'button_index' => '0',
                    'button_param_key' => '',
                ],
            ], 'json', 'phpunit'));
            $this->assertTrue($settingsModel->setGlobalSetting(WhatsAppTemplateRegistryService::SETTINGS_KEY_FALLBACK_TEMPLATE, [
                'name' => 'general_reengagement_ar',
                'language' => 'ar',
                'components' => [],
            ], 'json', 'phpunit'));
            $this->assertTrue($settingsModel->setGlobalSetting(WhatsAppTemplateRegistryService::SETTINGS_KEY_TRIGGER_TOGGLES, [
                'appointment_reminder' => 1,
                'appointment_confirmation' => 0,
                'follow_up' => 1,
                'no_show_follow_up' => 1,
                'payment_reminder' => 1,
            ], 'json', 'phpunit'));

            $response = $this->postWithCsrf(
                '/settings/getChannelConfig',
                ['channel_type' => 'whatsapp'],
                $tenant,
                ['X-Requested-With' => 'XMLHttpRequest']
            );

            $response->assertStatus(200);
            $response->assertJSONFragment(['success' => true]);

            $json = json_decode((string) $response->getJSON(), true);
            $this->assertIsArray($json);
            $this->assertSame(['sender', 'configured', 'validated', 'state', 'workflows', 'inactive'], array_keys($json['config']));
            $this->assertSame('platform', $json['config']['sender']);
            $this->assertFalse($json['config']['validated']);
            $this->assertTrue($json['config']['inactive']);
            $this->assertFalse($json['config']['workflows']['appointment_confirmation']['available']);
            foreach (['1234567890', 'appointment_reminder_ar_v1', 'general_reengagement_ar', 'v22.0'] as $private) {
                $this->assertStringNotContainsString($private, $response->getJSON());
            }
        } finally {
            $this->assertTrue($this->db->transRollback());
        }
    }

    public function testSettingsUpdateChannelConfigRejectsWhatsAppTenantTemplateMutation(): void
    {
        $tenant = $this->tenantSession('settings');
        $response = $this->postWithCsrf(
            '/settings/updateChannelConfig',
            [
                'channel_type' => 'whatsapp',
                'action' => 'save_config',
                'rendered_clinic_id' => (string) $tenant['active_clinic_id'],
                'config_json' => json_encode(['template_name' => 'tenant_owned'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            $tenant,
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertStatus(200);
        $response->assertJSONFragment([
            'success' => false,
            'message' => 'WhatsApp template configuration is managed from control plane. Clinics can only manage trigger enable/disable settings.',
        ]);
    }

    public function testPatientWhatsAppIdentityRequiresAjax(): void
    {
        $tenant = $this->tenantSession('patients');
        $clinicId = $tenant['active_clinic_id'];
        $patientId = $this->createTemporaryPatient($clinicId);
        try {
            $response = $this->postWithCsrf(
                '/patient/' . $patientId . '/whatsapp-identity',
                ['wa_number' => '+970599123456', 'record_revision' => $this->patientRevision($clinicId, $patientId)],
                $tenant
            );

            $response->assertStatus(400);
            $response->assertJSONFragment([
                'success' => false,
                'message' => 'Invalid request.',
            ]);
        } finally {
            $this->deleteTemporaryPatient($clinicId, $patientId);
        }
    }

    public function testWhatsAppTenantPolicyPersistsTriggerToggles(): void
    {
        $clinicId = $this->findAnyClinicId();
        if ($clinicId <= 0) {
            $this->markTestSkipped('No clinic row found for WhatsApp trigger toggle test.');
        }

        $policyModel = new WhatsAppTenantPolicyModel();
        $this->assertTrue($this->db->transBegin());
        try {
            $saved = $policyModel->upsertForControlPlane((int) $clinicId, [
                'trigger_toggles_json' => json_encode([
                    'appointment_reminder' => 1,
                    'appointment_confirmation' => 0,
                    'follow_up' => 0,
                    'no_show_follow_up' => 1,
                    'payment_reminder' => 1,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $this->assertNotFalse($saved);

            $updated = $policyModel->getByClinicForControlPlane((int) $clinicId);
            $this->assertIsArray($updated);

            $toggles = $updated['trigger_toggles_json'] ?? [];
            if (is_string($toggles)) {
                $toggles = json_decode($toggles, true);
            }

            $this->assertSame(1, (int) ($toggles['appointment_reminder'] ?? 0));
            $this->assertSame(0, (int) ($toggles['appointment_confirmation'] ?? 1));
            $this->assertSame(0, (int) ($toggles['follow_up'] ?? 1));
            $this->assertSame(1, (int) ($toggles['no_show_follow_up'] ?? 0));
            $this->assertSame(1, (int) ($toggles['payment_reminder'] ?? 0));
        } finally {
            $this->assertTrue($this->db->transRollback());
        }
    }

    public function testPatientWhatsAppIdentityRejectsInvalidNumber(): void
    {
        $tenant = $this->tenantSession('patients');
        $clinicId = $tenant['active_clinic_id'];
        $patientId = $this->createTemporaryPatient($clinicId);
        try {
            $response = $this->postWithCsrf(
                '/patient/' . $patientId . '/whatsapp-identity',
                ['wa_number' => '123', 'record_revision' => $this->patientRevision($clinicId, $patientId)],
                $tenant,
                ['X-Requested-With' => 'XMLHttpRequest']
            );

            $response->assertStatus(200);
            $response->assertJSONFragment([
                'success' => false,
            ]);
            $response->assertJSONFragment([
                'message' => lang('UI.patientWaInvalid'),
            ]);
            $this->assertSame(0, $this->db->table('patient_whatsapp')
                ->where(['clinic_id' => $clinicId, 'patient_id' => $patientId])->countAllResults());
        } finally {
            $this->deleteTemporaryPatient($clinicId, $patientId);
        }
    }

    public function testPatientWhatsAppIdentityNormalizesAndSavesValidNumber(): void
    {
        $tenant = $this->tenantSession('patients');
        $clinicId = $tenant['active_clinic_id'];
        $patientId = $this->createTemporaryPatient($clinicId);
        try {
            $response = $this->postWithCsrf(
                '/patient/' . $patientId . '/whatsapp-identity',
                [
                    'wa_number' => '(970) 599-350-450',
                    'record_revision' => $this->patientRevision($clinicId, $patientId),
                ],
                $tenant,
                ['X-Requested-With' => 'XMLHttpRequest']
            );

            $response->assertStatus(200);
            $response->assertJSONFragment([
                'success' => true,
                'wa_number' => '+970599350450',
            ]);
            $saved = $this->db->table('patient_whatsapp')
                ->where(['clinic_id' => $clinicId, 'patient_id' => $patientId])->get()->getRowArray();
            $this->assertSame('+970599350450', $saved['wa_number']);
            $this->assertSame('pending', $saved['resolution_status']);
            $response->assertJSONFragment(['record_revision' => $this->patientRevision($clinicId, $patientId)]);
        } finally {
            $this->deleteTemporaryPatient($clinicId, $patientId);
        }
    }

    public function testPatientWhatsAppIdentityRejectsMissingRevision(): void
    {
        $tenant = $this->tenantSession('patients');
        $clinicId = $tenant['active_clinic_id'];
        $patientId = $this->createTemporaryPatient($clinicId);
        try {
            $response = $this->postWithCsrf(
                '/patient/' . $patientId . '/whatsapp-identity',
                ['wa_number' => '+970599350450'],
                $tenant,
                ['X-Requested-With' => 'XMLHttpRequest']
            );
            $response->assertStatus(409);
            $response->assertJSONFragment(['success' => false, 'requires_review' => true]);
            $this->assertSame(0, $this->db->table('patient_whatsapp')
                ->where(['clinic_id' => $clinicId, 'patient_id' => $patientId])->countAllResults());
        } finally {
            $this->deleteTemporaryPatient($clinicId, $patientId);
        }
    }

    public function testControlPlaneRotateSecretRejectsKeyOutsideAllowlist(): void
    {
        $response = $this->postWithCsrf(
            '/controlplane/whatsapp/rotate-secret',
            [
                'secret_key' => 'invalid_key',
                'new_value' => 'x',
                'rotation_note' => 'phpunit',
            ],
            $this->operatorSession()
        );

        $result = $this->credentialResult($response);
        $this->assertSame('Studio.psCredentialInvalid', $result['error']);
        $this->assertNull($result['credential']);
    }

    public function testControlPlaneRotateSecretAllowsAllowlistedKey(): void
    {
        $secretModel = new PlatformSecretModel();
        $key = 'wa_verify_token';
        $newValue = 'phpunit-verify-token-' . substr(bin2hex(random_bytes(4)), 0, 8);

        $this->assertTrue($this->db->transBegin());
        try {
            $response = $this->postWithCsrf(
                '/controlplane/whatsapp/rotate-secret',
                [
                    'secret_key' => $key,
                    'new_value' => $newValue,
                    'rotation_note' => 'phpunit',
                ],
                $this->operatorSession()
            );

            $result = $this->credentialResult($response);
            $this->assertSame('Studio.psCredentialUpdated', $result['saved']);
            $this->assertSame($newValue, $secretModel->getSecret($key));
        } finally {
            $this->assertTrue($this->db->transRollback());
        }
    }

    public function testControlPlanePolicyAndEmergencyPauseUpsertTenantPolicy(): void
    {
        $clinicId = $this->findAnyClinicId();
        if ($clinicId <= 0) {
            $this->markTestSkipped('No clinic row found for control-plane policy test.');
        }

        $policyModel = new WhatsAppTenantPolicyModel();
        $original = $policyModel->getByClinicForControlPlane((int) $clinicId);

        $operator = $this->operatorSession();
        $editor = WhatsAppPolicyEditor::forClinic(
            $clinicId, $original ?? [], (new WhatsAppTemplateRegistryService())->getGlobalTriggerToggles()
        );
        $expected = [];
        $checked = [];
        foreach ($editor['choices'] as $key => $choice) {
            if ($choice['editable']) {
                $checked[$key] = in_array($key, ['follow_up', 'no_show_follow_up'], true) ? '0' : '1';
            }
            $expected[$key] = (int) ($checked[$key] ?? $choice['selected']);
        }
        $this->assertTrue($this->db->transBegin());
        try {
            $updateResponse = $this->postWithCsrf(
                '/controlplane/whatsapp/policy',
                [
                    'clinic_id' => $clinicId,
                    'daily_limit' => 55,
                    'monthly_limit' => 1111,
                    'per_patient_daily_limit' => 4,
                    'per_hour_limit' => 22,
                    'reminder_lead_time_minutes' => 60,
                    'policy_revision' => $editor['revision'],
                    'trigger_toggles' => $checked,
                ],
                $operator
            );

            $this->assertPolicyResult($updateResponse, $clinicId, 'Studio.psPolicySaved');

            $afterUpdate = $policyModel->getByClinicForControlPlane((int) $clinicId);
            $this->assertIsArray($afterUpdate);
            $this->assertSame(55, (int) $afterUpdate['daily_limit']);
            $this->assertSame(1111, (int) $afterUpdate['monthly_limit']);
            $this->assertSame((int) ($original['suspended'] ?? 0), (int) $afterUpdate['suspended']);
            $this->assertSame($original['suspended_reason'] ?? null, $afterUpdate['suspended_reason']);
            $updated = WhatsAppPolicyEditor::forClinic(
                $clinicId, $afterUpdate, (new WhatsAppTemplateRegistryService())->getGlobalTriggerToggles()
            );
            $this->assertTrue($updated['readable']);
            $expectedStored = array_replace($editor['stored'], array_map('intval', $checked));
            $actualStored = $updated['stored'];
            ksort($expectedStored);
            ksort($actualStored);
            $this->assertSame($expectedStored, $actualStored);
            foreach ($updated['choices'] as $key => $choice) {
                $this->assertSame($expected[$key], (int) $choice['selected']);
            }

            $pauseResponse = $this->postWithCsrf(
                '/controlplane/whatsapp/emergency-pause',
                [
                    'clinic_id' => $clinicId,
                    'policy_revision' => $updated['revision'],
                    'suspend' => 1,
                    'suspended_reason' => 'phpunit pause',
                ],
                $operator
            );

            $this->assertPolicyResult($pauseResponse, $clinicId, 'Studio.psPauseOn');

            $afterPause = $policyModel->getByClinicForControlPlane((int) $clinicId);
            $this->assertIsArray($afterPause);
            $this->assertSame(1, (int) $afterPause['suspended']);
            $this->assertSame('phpunit pause', (string) $afterPause['suspended_reason']);
        } finally {
            $this->assertTrue($this->db->transRollback());
        }
    }

    public function testPlatformWhatsAppCountsDistinguishQuietFailureFromNoEvents(): void
    {
        $config = config('Database')->tests;
        $config['DBDebug'] = false;
        $quiet = \Config\Database::connect($config, false);
        self::assertSame($this->db->getDatabase(), $quiet->getDatabase());
        try {
            foreach ([
                \App\Models\WhatsAppDeliveryEventModel::class => 'countSinceProcessed',
                \App\Models\WhatsAppOptoutModel::class => 'countSince',
            ] as $model => $method) {
                $since = '2037-12-31 23:59:59';
                self::assertSame(0, (new $model($quiet))->$method($since));
                try {
                    (new $model($quiet))->setTable('missing_studio_count_fixture')->$method($since);
                    self::fail('An unavailable count must not appear as zero.');
                } catch (\CodeIgniter\Database\Exceptions\DatabaseException $error) {
                    self::assertSame('WhatsApp count unavailable', $error->getMessage());
                }
            }
        } finally {
            $quiet->close();
        }
    }

    public function testPlatformWhatsAppStatusOnSeparateChannelCollations(): void
    {
        $clinic = $this->findAnyClinicId();
        $actor = $this->operatorSession()['user_id'];
        self::assertTrue($this->db->transBegin());
        try {
            self::assertTrue($this->db->table('notifications')->insert([
                'clinic_id' => $clinic, 'channel_type' => 'whatsapp', 'recipient_type' => 'external',
                'initiated_by_user_id' => $actor, 'payload_json' => '{"control_plane_test":true}',
                'status' => 'failed', 'created_at' => date('Y-m-d H:i:s'),
            ]));
            $id = (int) $this->db->insertID();
            self::assertTrue($this->db->table('notification_attempts')->insert([
                'notification_id' => $id, 'clinic_id' => $clinic, 'channel_type' => 'whatsapp',
                'idempotency_key' => bin2hex(random_bytes(16)), 'status' => 'failed',
                'error_code' => '131047', 'created_at' => date('Y-m-d H:i:s'),
            ]));
            $attempt = (int) $this->db->insertID();
            $status = \App\Services\PlatformWhatsAppActivity::testStatus($clinic, $actor, $id);
            self::assertSame($attempt, $status['attempt']);
            self::assertSame('Outside', $status['failure']);
            self::assertNull(\App\Services\PlatformWhatsAppActivity::testStatus($clinic, $actor + 1, $id));
            self::assertNull(\App\Services\PlatformWhatsAppActivity::testStatus($clinic + 1, $actor, $id));
        } finally {
            self::assertTrue($this->db->transRollback());
        }
    }

    public function testControlPlaneReviewRequiresGlobalMode(): void
    {
        $operator = $this->operatorSession();
        $operator['global_mode'] = false;
        $response = $this->postWithCsrf('/controlplane/whatsapp/review-test', [], $operator);
        $response->assertStatus(302);
        $response->assertRedirectTo('/controlplane');
        $this->assertEmpty(session('platform_whatsapp_reviews'));
    }

    public function testControlPlaneSendTestRejectsInvalidClinicId(): void
    {
        $input = [
            'clinic_id' => 0,
            'target_number' => '00000111',
            'send_mode' => 'text',
            'message' => 'phpunit text',
        ];
        $this->assertEditorRejection('review-test', $input, 'CheckField', 'clinic_id');
        $this->assertEditorRejection('send-test', $input, 'Changed', null);
    }

    public function testControlPlaneSendTestRejectsInvalidTemplateComponentsJsonBeforeEnqueue(): void
    {
        $this->assertEditorRejection('send-test', $this->invalidTemplate($this->findAnyClinicId()), 'Changed', null);
    }

    public function testControlPlaneReviewRejectsInvalidTemplateComponentsJsonBeforeEnqueue(): void
    {
        // The editor checks channel readiness and plan entitlement before parsing components.
        // Never provision or enable a channel to reach this branch.
        $channels = $this->db->table('clinic_notification_channels')
            ->select('clinic_id')
            ->where([
                'channel_type' => 'whatsapp',
                'enabled_by_superadmin' => 1,
                'configured_by_clinic' => 1,
                'validated' => 1,
            ])->orderBy('clinic_id')->get()->getResultArray();
        $plans = new PlanGuard();
        foreach ($channels as $channel) {
            $clinicId = (int) $channel['clinic_id'];
            if ($plans->isFeatureEnabled($clinicId, 'notifications.whatsapp.enabled', false)) {
                $this->assertEditorRejection('review-test', $this->invalidTemplate($clinicId), 'JsonInvalid', 'template_components_json');
                return;
            }
        }
        $this->markTestSkipped('Requires an existing eligible synthetic WhatsApp channel and plan.');
    }

    private function invalidTemplate(int $clinicId): array
    {
        $this->assertGreaterThan(0, $clinicId);
        return [
            'clinic_id' => $clinicId,
            'target_number' => '00000111',
            'send_mode' => 'template',
            'template_source' => 'explicit',
            'template_name' => 'approved_template',
            'template_language' => 'en_US',
            'template_components_json' => '{"bad-json"',
        ];
    }

    private function assertEditorRejection(string $action, array $input, string $error, ?string $field): void
    {
        $count = fn () => $this->db->table('notifications')->where('channel_type', 'whatsapp')->countAllResults();
        $before = $count();
        // Fresh session, no review token. Neither a rejected review nor a direct POST may enqueue.
        $response = $this->postWithCsrf('/controlplane/whatsapp/' . $action, $input, $this->operatorSession());
        $this->assertSame($before, $count());
        $path = 'controlplane/whatsapp?tab=send' . ($input['clinic_id'] ? '&clinic_id=' . $input['clinic_id'] : '');
        $result = $this->platformResult($response, $path . '&result=%s', $path);
        $this->assertSame($error, $result['error']);
        $this->assertSame($field, $result['field']);
        $this->assertSame($input['clinic_id'], $result['input']['clinic_id']);
        if ($field !== null) {
            $this->assertSame($input[$field], $result['input'][$field]);
        }
        $this->assertEmpty(session('platform_whatsapp_reviews'));
    }

    private function credentialResult(TestResponse $response): array
    {
        return $this->platformResult(
            $response,
            'controlplane/settings?tab=whatsapp-templates&wa_tab=credentials&result=%s',
            'settings/whatsapp/credentials'
        );
    }

    private function assertPolicyResult(TestResponse $response, int $clinicId, string $label): void
    {
        $result = $this->platformResult(
            $response,
            "controlplane/clinics/$clinicId?section=whatsapp&result=%s#clinic-whatsapp",
            "controlplane/clinics/$clinicId#clinic-whatsapp"
        );
        $this->assertTrue($result['success']);
        $this->assertSame($label, $result['label']);
    }

    private function platformResult(TestResponse $response, string $destination, string $scope): array
    {
        $response->assertStatus(302);
        $location = $response->getRedirectUrl();
        $this->assertIsString($location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $token = $query['result'] ?? null;
        $this->assertIsString($token);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $token);
        $this->assertSame(base_url(sprintf($destination, $token)), $location);
        $result = PlatformFormResult::take(session(), $scope, $token, false);
        $this->assertIsArray($result);
        return $result;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', ENVIRONMENT);
        $this->db = \Config\Database::connect('tests');
        $this->assertTrue($this->db === db_connect(), 'Endpoint and fixture must share the tests connection.');
    }

    private function operatorSession(): array
    {
        $actor = $this->db->table('users u')->select('u.id, u.email')
            ->join('user_roles ur', 'ur.user_id = u.id')
            ->join('roles r', 'r.id = ur.role_id')
            ->where(['u.active' => 1, 'ur.is_active' => 1, 'r.is_active' => 1, 'r.slug' => 'super_admin', 'r.clinic_id' => null])
            ->where('(ur.expires_at IS NULL OR ur.expires_at > CURRENT_TIMESTAMP)', null, false)
            ->orderBy('u.id')->get(1)->getRowArray();
        $this->assertNotEmpty($actor, 'An active platform operator is required.');
        return [
            'user_id' => (int) $actor['id'], 'identity' => $actor['email'], 'email' => $actor['email'],
            'last_check' => time(), 'logged_in' => true, 'global_mode' => true,
            'active_clinic_id' => null, 'is_impersonating' => false,
        ];
    }

    private function tenantSession(string $module, bool $missingChannel = false): array
    {
        $members = $this->db->table('clinic_users cu')
            ->select('cu.id, cu.clinic_id, cu.role_id, cu.user_id, u.email')
            ->join('users u', 'u.id = cu.user_id')
            ->join('clinics c', 'c.id = cu.clinic_id')
            ->where(['cu.status' => 'active', 'c.status' => 'active', 'u.active' => 1]);
        if ($missingChannel) {
            $members->join('clinic_notification_channels ch', "ch.clinic_id = c.id AND ch.channel_type = 'whatsapp'", 'left')
                ->where('ch.id', null);
        }
        $permissions = new PermissionService($this->db);
        $subscriptions = (new ClinicSubscriptionModel($this->db))->withoutTenantScope();
        foreach ($members->orderBy('cu.id')->get()->getResultArray() as $member) {
            $clinic = (int) $member['clinic_id'];
            $tenant = [
                'user_id' => (int) $member['user_id'], 'identity' => $member['email'], 'email' => $member['email'],
                'last_check' => time(), 'logged_in' => true, 'global_mode' => false, 'is_impersonating' => false,
                'active_clinic_id' => $clinic, 'active_clinic_role_id' => (int) $member['role_id'],
                'active_clinic_membership_id' => (int) $member['id'],
            ];
            session()->set($tenant);
            if ($permissions->hasPermission($tenant['user_id'], $module, 'edit')
                && ClinicSubscriptionModel::evaluateStanding($subscriptions->getCurrentSubscription($clinic))['is_valid']) {
                return $tenant;
            }
        }
        $this->fail("Requires an active subscribed clinic with $module edit permission"
            . ($missingChannel ? ' and no WhatsApp channel.' : '.'));
    }

    private function findAnyClinicId(): int
    {
        $row = $this->db->table('clinics')->select('id')->orderBy('id', 'ASC')->get(1)->getRowArray();
        return (int) ($row['id'] ?? 0);
    }

    private function createTemporaryPatient(int $clinicId): int
    {
        $this->assertSame($clinicId, session('active_clinic_id'));
        $patientModel = new PatientModel($this->db);
        $id = $patientModel->insert([
            'first_name' => 'PHPUnit',
            'last_name' => 'WhatsApp',
            'email' => null,
            'phone' => '0599123456',
            'date_of_birth' => '1990-01-01',
            'gender' => 'male',
            'city' => null,
            'status' => 'active',
        ]);
        $this->assertNotFalse($id, 'Failed to create temporary patient: ' . json_encode($patientModel->errors()));
        $this->assertGreaterThan(0, (int) $id);
        return (int) $id;
    }

    private function patientRevision(int $clinicId, int $patientId): string
    {
        $patient = $this->db->table('patients')
            ->where(['clinic_id' => $clinicId, 'id' => $patientId])->get()->getRowArray();
        $contact = $this->db->table('patient_whatsapp')
            ->where(['clinic_id' => $clinicId, 'patient_id' => $patientId])->get()->getRowArray();
        return PatientWhatsAppContact::revision($patient, $contact);
    }

    private function deleteTemporaryPatient(int $clinicId, int $patientId): void
    {
        $this->db->table('patient_whatsapp')->where(['clinic_id' => $clinicId, 'patient_id' => $patientId])->delete();
        $this->db->table('patients')->where(['clinic_id' => $clinicId, 'id' => $patientId])->delete();
    }

    private function postWithCsrf(string $path, array $data, array $session, array $headers = []): TestResponse
    {
        $security = service('security');
        $securityConfig = config('Security');
        $tokenName = (string) $securityConfig->tokenName;
        $tokenHash = (string) $security->getHash();
        $cookieName = (string) $securityConfig->cookieName;

        $mergedData = array_merge($data, [$tokenName => $tokenHash]);
        $mergedHeaders = array_merge($headers, [
            'Cookie' => $cookieName . '=' . $tokenHash,
            'X-CSRF-TOKEN' => $tokenHash,
        ]);

        return $this
            ->withSession($session)
            ->withHeaders($mergedHeaders)
            ->post($path, $mergedData);
    }
}
