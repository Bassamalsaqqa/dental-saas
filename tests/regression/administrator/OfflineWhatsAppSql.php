<?php
declare(strict_types=1);

use App\Controllers\Webhooks\WhatsAppWebhook;
use App\Models\PlatformSecretModel;
use App\Services\WhatsAppDeliveryEvidence;
use CodeIgniter\Test\CIUnitTestCase;

final class OfflineWhatsAppSql extends CIUnitTestCase
{
    use \CodeIgniter\Test\FeatureTestTrait;

    public function testPlatformFormsUpdateOnlyTheSubmittedSection(): void
    {
        self::assertSame('1', getenv('OFFLINE_WHATSAPP'));
        verifyProviderCopy();
        $db = Config\Database::connect();
        $actor = $db->table('users u')->select('u.id, u.email')
            ->join('user_roles r', 'r.user_id=u.id')->join('roles s','s.id=r.role_id')
            ->where('s.slug', 'super_admin')->where('u.active', 1)->get()->getRowArray();
        self::assertNotEmpty($actor);
        $operator = ['identity'=>$actor['email'], 'email'=>$actor['email'], 'user_id'=>(int)$actor['id'],
            'last_check'=>time(), 'logged_in'=>true, 'global_mode'=>true];
        $registry = new \App\Services\WhatsAppTemplateRegistryService();
        $route = '/controlplane/settings/whatsapp-templates';
        $save = function ($form, $expected) use ($operator, $route) {
            $token = service('security')->getHash();
            $result = $this->withSession($operator)->withHeaders([
                'Cookie'=>config('Security')->cookieName . '=' . $token, 'X-CSRF-TOKEN'=>$token,
            ])->post($route, [config('Security')->tokenName=>$token] + $form);
            $result->assertStatus(302);
            self::assertStringContainsString('wa_tab=' . $form['wa_section'], $result->response()->getHeaderLine('Location'));
            self::assertNotEmpty(session()->getFlashdata($expected));
            return $result->response()->getHeaderLine('Location');
        };
        self::assertTrue($db->transBegin());
        try {
            $before = $registry->getGlobalConfig();
            $catalog = array_keys($before['trigger_templates']);
            self::assertCount(5, $catalog);
            $screen = $this->withSession($operator)->get('/controlplane/settings?tab=whatsapp-templates');
            $screen->assertStatus(200);
            $doc = new DOMDocument();
            self::assertTrue($doc->loadHTML($screen->response()->getBody(), LIBXML_NONET | LIBXML_NOERROR));
            $xpath = new DOMXPath($doc);
            // Reproduce PHP's input-name normalization and successful controls in DOM order.
            $form = static function (string $pane, ?string $selected = null) use ($xpath): array {
                $fields = [];
                foreach ($xpath->query("//*[@id='wa-settings-pane-$pane']//form//*[@name]") as $control) {
                    $name = $control->getAttribute('name');
                    if ($control->getAttribute('type') === 'checkbox' && $name !== "global_trigger_toggles[$selected]") continue;
                    $value = match ($control->tagName) {
                        'select' => $xpath->evaluate('string((option[@selected] | option[1][not(../option[@selected])])[1]/@value)', $control),
                        'textarea' => $control->textContent,
                        default => $control->getAttribute('value'),
                    };
                    if (preg_match('/^trigger_templates\[(\w+)\]\[name\]$/D', $name, $match)) {
                        $value = 'synthetic_' . $match[1];
                    }
                    $fields[] = urlencode($name) . '=' . urlencode($value);
                }
                parse_str(implode('&', $fields), $post);
                return $post;
            };
            $templates = $form('templates');
            $rollout = $form('rollout');
            self::assertArrayNotHasKey('global_trigger_toggles', $templates);
            self::assertArrayNotHasKey('trigger_templates', $rollout);
            self::assertSame($catalog, array_keys($templates['trigger_templates']));
            $off = array_fill_keys($catalog, 0);
            $save($rollout, 'success');
            self::assertSame(array_replace($before, ['trigger_toggles'=>$off]), $registry->getGlobalConfig());
            $templates['fallback_template']['name'] = 'synthetic_fallback';
            $save($templates, 'success');
            $stored = $registry->getGlobalConfig();
            self::assertSame($off, $stored['trigger_toggles']);
            self::assertSame('synthetic_fallback', $stored['fallback_template']['name']);
            foreach ($catalog as $key) {
                self::assertSame('synthetic_' . $key, $stored['trigger_templates'][$key]['name']);
                self::assertSame('ar', $stored['trigger_templates'][$key]['language']);
            }
            $save($form('rollout', $catalog[1]), 'success');
            $expected = array_replace($stored, ['trigger_toggles'=>array_replace($off, [$catalog[1]=>1])]);
            self::assertSame($expected, $registry->getGlobalConfig());
            unset($rollout['global_trigger_toggles'][$catalog[1]]);
            $save($rollout, 'error');
            self::assertSame($expected, $registry->getGlobalConfig());

            // A rejected edit must never turn unsaved names into reported readiness.
            $first = $catalog[0];
            $expected['trigger_templates'][$first]['name'] = '';
            self::assertTrue($registry->saveGlobalTemplates($expected['trigger_templates'], $expected['fallback_template']));
            $templates['trigger_templates'][$catalog[1]]['name'] = '';
            $retry = $save($templates, 'errors');
            self::assertSame($expected, $registry->getGlobalConfig());
            self::assertSame('/controlplane/settings', parse_url($retry, PHP_URL_PATH));
            $reopened = $this->withSession()->withHeaders([])->get('/controlplane/settings?' . parse_url($retry, PHP_URL_QUERY));
            $reopened->assertStatus(200);
            self::assertTrue($doc->loadHTML($reopened->response()->getBody(), LIBXML_NONET | LIBXML_NOERROR));
            $xpath = new DOMXPath($doc);
            self::assertSame('synthetic_' . $first, $xpath->evaluate("string(//*[@id='wa-$first-name']/@value)"));
            $toggle = "//*[@id='wa-settings-pane-rollout']//input[@type='checkbox' and @name='global_trigger_toggles[$first]']";
            self::assertStringContainsString(lang('Studio.psNeedsConfig'), $xpath->evaluate("string($toggle/parent::label)"));
            self::assertSame(['4 / 5','1','4'], array_map(fn ($node) => trim($node->textContent),
                iterator_to_array($xpath->query("//*[@id='wa-settings-pane-overview']//strong"))));
        } finally {
            self::assertTrue($db->transRollback());
            session()->destroy();
        }
    }

    public function testFailedFallbackDoesNotPublishNewTemplateNames(): void
    {
        self::assertSame('1', getenv('OFFLINE_WHATSAPP'));
        verifyProviderCopy();
        $registry = new class extends \App\Services\WhatsAppTemplateRegistryService {
            public function __construct()
            {
                parent::__construct();
                $this->settingsModel = new class extends \App\Models\SettingsModel {
                    public function setGlobalSetting($key, $value, $type = 'string', $description = null)
                    {
                        return $key !== \App\Services\WhatsAppTemplateRegistryService::SETTINGS_KEY_FALLBACK_TEMPLATE
                            && parent::setGlobalSetting($key, $value, $type, $description);
                    }
                };
            }
        };
        $before = $registry->getGlobalConfig();
        $templates = $before['trigger_templates'];
        $templates['appointment_reminder']['name'] = 'synthetic_uncommitted';
        self::assertFalse($registry->saveGlobalTemplates($templates, $before['fallback_template']));
        self::assertSame($before, $registry->getGlobalConfig());
    }

    public function testHistoryAndInboundOwnership(): void
    {
        self::assertSame('1', getenv('OFFLINE_WHATSAPP'));
        verifyProviderCopy();
        $db = Config\Database::connect();
        config('Encryption')->key = bin2hex(random_bytes(16));
        self::assertTrue($db->transBegin());
        try {
            $clinics = [];
            foreach (['first', 'second'] as $slug) {
                self::assertTrue($db->table('clinics')->insert([
                    'name' => "Offline $slug", 'slug' => "offline-$slug",
                    'uuid' => bin2hex(random_bytes(16)), 'status' => 'active',
                ]));
                $clinics[] = (int) $db->insertID();
            }
            [$first, $second] = $clinics;
            session()->set('active_clinic_id', $first);
            $history = new WhatsAppDeliveryEvidence();
            $record = static function (int $clinic, string $status, mixed $marker = true,
                string $channel = 'whatsapp', string $recipient = 'external') use ($db): void {
                self::assertTrue($db->table('notifications')->insert([
                    'clinic_id' => $clinic, 'channel_type' => $channel, 'recipient_type' => $recipient,
                    'payload_json' => json_encode(['control_plane_test' => $marker], JSON_THROW_ON_ERROR),
                    'status' => $status, 'created_at' => date('Y-m-d H:i:s'),
                ]));
            };
            self::assertSame('none', $history->latestTest($first));
            $record($first, 'sent');
            foreach (['true', 1, false, null, [true]] as $marker) {
                $record($first, 'failed', $marker);
            }
            $record($first, 'failed', channel: 'email');
            $record($first, 'failed', recipient: 'patient');
            $record($second, 'blocked');
            self::assertSame('recorded', $history->latestTest($first));
            self::assertSame('none', $history->latestTest($second));
            session()->set('active_clinic_id', $second);
            self::assertSame('blocked', $history->latestTest($second));
            session()->set('active_clinic_id', $first);
            foreach (['pending' => 'pending', 'failed' => 'failed', 'delivered' => 'delivered', 'read' => 'delivered'] as $status => $expected) {
                $record($first, $status);
                self::assertSame($expected, $history->latestTest($first));
            }

            // Neutralize donor ciphertext on the copy before any configuration reads.
            self::assertTrue($db->table('clinic_notification_channels')->where('channel_type', 'whatsapp')
                ->update(['config_encrypted' => null]));
            session()->remove('active_clinic_id');
            $platform = new PlatformSecretModel();
            self::assertNotFalse($platform->setSecret('wa_phone_number_id', 'shared'));
            foreach ($clinics as $clinic) {
                self::assertTrue($db->table('clinic_notification_channels')->insert([
                    'clinic_id' => $clinic, 'channel_type' => 'whatsapp',
                ]));
            }
            $configure = static function (int $clinic, ?array $config) use ($db): void {
                $encoded = $config === null ? 'invalid!' : base64_encode(
                    Config\Services::encrypter()->encrypt(json_encode($config, JSON_THROW_ON_ERROR))
                );
                self::assertTrue($db->table('clinic_notification_channels')->where('clinic_id', $clinic)
                    ->where('channel_type', 'whatsapp')->update(['config_encrypted' => $encoded]));
            };
            $handler = new ReflectionMethod(WhatsAppWebhook::class, 'processInboundMessageEvent');
            $stop = static function (string $sender, ?int $owner) use ($db, $handler): void {
                static $sequence = 0;
                $number = '00000000' . ++$sequence;
                $applied = $handler->invoke(new WhatsAppWebhook(), ['payload' => [
                    'metadata' => ['phone_number_id' => $sender],
                    'message' => ['from' => $number, 'text' => ['body' => 'STOP']],
                ]]);
                self::assertSame($owner !== null, $applied);
                $rows = $db->table('whatsapp_optouts')->where('wa_number', $number)->get()->getResultArray();
                self::assertSame($owner === null ? [] : [$owner], array_map('intval', array_column($rows, 'clinic_id')));
            };
            $explicit = ['phone_number_id' => ' ', 'wa_phone_number_id' => 'shared'];
            $configure($first, $explicit);
            $stop('shared', $first);
            $configure($second, ['api_version' => 'offline']);
            $stop('shared', null);
            $configure($second, ['phone_number_id' => 'other']);
            $stop('shared', null);
            $stop('other', $second);
            $configure($first, null);
            $stop('other', null);
            $configure($first, ['phone_number_id' => 'other']);
            $configure($second, $explicit);
            $stop('shared', null);
            $stop('other', $first);
            self::assertTrue($db->table('platform_secrets')->where('secret_key', 'wa_phone_number_id')
                ->update(['secret_encrypted' => 'invalid!']));
            $stop('other', null);
        } finally {
            self::assertTrue($db->transRollback());
        }
        self::assertSame(0, $db->table('clinics')->whereIn('id', $clinics)->countAllResults());
    }
}
