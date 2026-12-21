<?php
declare(strict_types=1);

use App\Controllers\Webhooks\WhatsAppWebhook;
use App\Models\PlatformSecretModel;
use App\Services\WhatsAppDeliveryEvidence;
use CodeIgniter\Test\CIUnitTestCase;

final class OfflineWhatsAppSql extends CIUnitTestCase
{
    use \CodeIgniter\Test\FeatureTestTrait;

    private function signIn($db): void
    {
        $actor = $db->table('users u')->select('u.id, u.email')
            ->join('user_roles r', 'r.user_id=u.id')->join('roles s','s.id=r.role_id')
            ->where('s.slug', 'super_admin')->where('u.active', 1)->get()->getRowArray();
        self::assertNotEmpty($actor);
        session()->set(['cp_ui_locale'=>'en', 'identity'=>$actor['email'], 'email'=>$actor['email'], 'user_id'=>(int)$actor['id'],
            'last_check'=>time(), 'logged_in'=>true, 'global_mode'=>true]);
    }

    private function submit(string $path, array $form): string
    {
        $token = service('security')->getHash();
        $result = $this->withSession()->withHeaders([
            'Cookie'=>config('Security')->cookieName . '=' . $token, 'X-CSRF-TOKEN'=>$token,
        ])->post($path, [config('Security')->tokenName=>$token] + $form);
        $result->assertStatus(302);
        $location = $result->response()->getHeaderLine('Location');
        self::assertMatchesRegularExpression('/[?&]result=[a-f0-9]{32}(?:#|$)/D', $location);
        return $location;
    }

    private function screen(string $url): DOMXPath
    {
        $path = parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        $screen = $this->withSession()->withHeaders([])->get($path . ($query ? '?' . $query : ''));
        $screen->assertStatus(200);
        $doc = new DOMDocument();
        self::assertTrue($doc->loadHTML($screen->response()->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        return new DOMXPath($doc);
    }

    private function languageUrl(DOMXPath $page, string $locale): string
    {
        $url = $page->evaluate("string(//a[@data-retry-language and @lang='$locale']/@href)");
        self::assertStringContainsString("lang=$locale", $url);
        self::assertStringContainsString('result=', $url);
        return $url;
    }

    public function testPlatformFormsUpdateOnlyTheSubmittedSection(): void
    {
        self::assertSame('1', getenv('OFFLINE_WHATSAPP'));
        verifyProviderCopy();
        $db = Config\Database::connect();
        $this->signIn($db);
        $registry = new \App\Services\WhatsAppTemplateRegistryService();
        $route = '/controlplane/settings/whatsapp-templates';
        $save = function (array $form, ?string $notice = null) use ($route): string {
            $location = $this->submit($route, $form);
            $pane = $form['wa_section'];
            self::assertStringContainsString('wa_tab=' . $pane, $location);
            if ($notice !== null) {
                $page = $this->screen($location);
                $selector = $notice === 'success' ? "//*[@class='studio-flash']" : "//*[@data-settings-error]";
                $label = $notice === 'success' ? ($pane === 'templates' ? 'psTemplatesSaved' : 'psRolloutSaved') : $notice;
                self::assertStringContainsString(lang('Studio.' . $label), $page->evaluate("string($selector)"));
            }
            return $location;
        };
        self::assertTrue($db->transBegin());
        try {
            $before = $registry->getGlobalConfig();
            $catalog = array_keys($before['trigger_templates']);
            self::assertCount(5, $catalog);
            $page = function (string $pane): DOMXPath {
                $xpath = $this->screen('/controlplane/settings?tab=whatsapp-templates&wa_tab=' . $pane);
                self::assertSame(1, $xpath->query("//*[starts-with(@id, 'wa-settings-pane-')]")->length);
                self::assertSame(1, $xpath->query("//*[@id='wa-settings-pane-$pane' and not(@hidden)]")->length);
                return $xpath;
            };
            // Reproduce PHP's input-name normalization and successful controls in DOM order.
            $form = static function (string $pane, ?string $selected = null) use ($page): array {
                $xpath = $page($pane);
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
            $templates['trigger_templates'][$catalog[0]]['body_param_keys'] = 'clinic_name، patient_name';
            $templates['trigger_templates'][$catalog[0]]['button_index'] = '٢';
            $save($templates, 'success');
            $stored = $registry->getGlobalConfig();
            self::assertSame($off, $stored['trigger_toggles']);
            self::assertSame(['clinic_name','patient_name'], $stored['trigger_templates'][$catalog[0]]['body_param_keys']);
            self::assertSame('2', $stored['trigger_templates'][$catalog[0]]['button_index']);
            self::assertSame('synthetic_fallback', $stored['fallback_template']['name']);
            foreach ($catalog as $key) {
                self::assertSame('synthetic_' . $key, $stored['trigger_templates'][$key]['name']);
                self::assertSame('ar', $stored['trigger_templates'][$key]['language']);
            }
            $save($form('rollout', $catalog[1]), 'success');
            $expected = array_replace($stored, ['trigger_toggles'=>array_replace($off, [$catalog[1]=>1])]);
            self::assertSame($expected, $registry->getGlobalConfig());
            $oldRollout = $form('rollout');
            $oldRollout['global_trigger_toggles'][$catalog[0]] = '1';
            $save($oldRollout, 'success');
            $conflict = $oldRollout;
            $conflict['global_trigger_toggles'][$catalog[0]] = '0';
            $save($conflict, 'psWaConflict');
            self::assertSame(1, $registry->getGlobalTriggerToggles()[$catalog[0]]);
            $save($form('rollout', $catalog[1]), 'success');
            self::assertSame($expected, $registry->getGlobalConfig());
            $save(array_diff_key($rollout, ['wa_revision'=>true]), 'psReloadWhatsApp');
            unset($rollout['global_trigger_toggles'][$catalog[1]]);
            $save($rollout, 'psReloadWhatsApp');
            self::assertSame($expected, $registry->getGlobalConfig());

            $concurrent = $form('templates');
            // A rejected edit must never turn unsaved names into reported readiness.
            $first = $catalog[0];
            $expected['trigger_templates'][$first]['name'] = '';
            self::assertTrue($registry->saveGlobalTemplates($expected['trigger_templates'], $expected['fallback_template']));
            $save($concurrent, 'psWaConflict');
            self::assertSame($expected, $registry->getGlobalConfig());
            $templates = $form('templates');
            $templates['fallback_template']['name'] = 'synthetic_fallback';
            $templates['trigger_templates'][$catalog[1]]['name'] = '';
            $templates['trigger_templates'][$first]['body_param_keys'] = '';
            $templates['trigger_templates'][$first]['button_index'] = 'bad';
            $retry = $save($templates);
            $templates['trigger_templates'][$first]['name'] = 'second_tab';
            $other = $save($templates);
            self::assertSame($expected, $registry->getGlobalConfig());
            self::assertSame('/controlplane/settings', parse_url($retry, PHP_URL_PATH));
            self::assertNotSame($retry, $other);
            self::assertStringNotContainsString('second_tab', $other);
            self::assertSame(0, $page('templates')->query('//*[@data-recovered]')->length);
            $wrong = $this->screen(str_replace('wa_tab=templates', 'wa_tab=rollout', $retry));
            self::assertSame(0, $wrong->query('//*[@data-recovered]')->length);
            self::assertStringContainsString(lang('PlatformSettings.expired'), $wrong->evaluate('string(//*[@data-settings-error])'));
            $xpath = $this->screen($retry);
            self::assertSame('synthetic_' . $first, $xpath->evaluate("string(//*[@id='wa-$first-name']/@value)"));
            foreach (['body_param_keys'=>'', 'button_index'=>'bad'] as $field=>$value) {
                $id = "wa-$first-$field";
                self::assertSame(1, $xpath->query("//input[@id='$id' and @aria-invalid='true' and @value='$value']")->length);
                self::assertSame(1, $xpath->query("//a[@href='#$id']")->length);
            }
            $language = $this->languageUrl($xpath, 'ar');
            self::assertSame(0, $this->screen($retry)->query('//*[@data-recovered]')->length);
            $second = $this->screen($other);
            self::assertSame('second_tab', $second->evaluate("string(//*[@id='wa-$first-name']/@value)"));
            $translated = $this->screen($language);
            self::assertSame('rtl', $translated->evaluate('string(/html/@dir)'));
            self::assertSame('synthetic_' . $first, $translated->evaluate("string(//*[@id='wa-$first-name']/@value)"));
            self::assertStringContainsString(lang('Studio.psMetaButtonIndex', [], 'ar'),
                $translated->evaluate("string(//*[@id='wa-$first-button_index-error'])"));
            $later = $this->languageUrl($translated, 'en');
            $toggle = "//*[@id='wa-settings-pane-rollout']//input[@type='checkbox' and @name='global_trigger_toggles[$first]']";
            self::assertStringContainsString(lang('Studio.psNeedsConfig'), $page('rollout')->evaluate("string($toggle/parent::label)"));
            self::assertSame(['4 / 5','1','4'], array_map(fn ($node) => trim($node->textContent),
                iterator_to_array($page('overview')->query("//*[@id='wa-settings-pane-overview']//strong"))));

            $expected['trigger_templates'][$first]['name'] = 'newer_saved_name';
            self::assertTrue($registry->saveGlobalTemplates($expected['trigger_templates'], $expected['fallback_template']));
            $stale = $this->screen($later);
            self::assertSame('newer_saved_name', $stale->evaluate("string(//*[@id='wa-$first-name']/@value)"));
            self::assertSame(0, $stale->query('//*[@data-recovered or @aria-invalid="true"]')->length);
            self::assertStringContainsString(lang('Studio.psWaConflict', [], 'en'), $stale->evaluate('string(//*[@data-settings-error])'));
        } finally {
            self::assertTrue($db->transRollback());
            session()->destroy();
        }
    }

    public function testRejectedReviewsStayWithOneTabAndClinic(): void
    {
        self::assertSame('1', getenv('OFFLINE_WHATSAPP'));
        verifyProviderCopy();
        $db = Config\Database::connect();
        $this->signIn($db);
        self::assertTrue($db->transBegin());
        try {
            $clinics = [];
            foreach (['one', 'two'] as $name) {
                self::assertTrue($db->table('clinics')->insert([
                    'name'=>"Review $name", 'slug'=>"offline-review-$name",
                    'uuid'=>bin2hex(random_bytes(16)), 'status'=>'active',
                ]));
                $clinic = $clinics[] = (int) $db->insertID();
                // Selector-only rows without a plan, provider or connection. Both posts fail local validation.
                self::assertTrue($db->table('clinic_notification_channels')->insert([
                    'clinic_id'=>$clinic, 'channel_type'=>'whatsapp',
                    'enabled_by_superadmin'=>1, 'configured_by_clinic'=>1, 'validated'=>1,
                ]));
            }
            [$first, $second] = $clinics;
            $review = '/controlplane/whatsapp/review-test';
            $a = $this->submit($review, [
                'clinic_id'=>(string) $first, 'target_number'=>'٠٠٠٠٠١١١', 'send_mode'=>'template',
                'template_source'=>'explicit', 'template_name'=>'offline_tab_a', 'template_button_index'=>'bad',
                'template_button_value'=>'first button',
            ]);
            $b = $this->submit($review, [
                'clinic_id'=>(string) $first, 'target_number'=>'00000222', 'send_mode'=>'text',
                'message'=>str_repeat('b', 2001),
            ]);
            self::assertNotSame($a, $b);
            foreach ([$a, $b] as $location) {
                self::assertMatchesRegularExpression("~^/controlplane/whatsapp\\?tab=send&clinic_id=$first&result=[a-f0-9]{32}$~D",
                    parse_url($location, PHP_URL_PATH) . '?' . parse_url($location, PHP_URL_QUERY));
            }
            $number = static fn(DOMXPath $page) => $page->evaluate("string(//*[@id='message-target_number']/@value)");
            self::assertSame('', $number($this->screen("/controlplane/whatsapp?tab=send&clinic_id=$first")));
            self::assertSame('', $number($this->screen(str_replace("clinic_id=$first", "clinic_id=$second", $a))));
            $firstPage = $this->screen($a);
            self::assertSame('00000111', $number($firstPage));
            self::assertSame('template', $firstPage->evaluate("string(//*[@id='message-send_mode']/option[@selected]/@value)"));
            self::assertSame('offline_tab_a', $firstPage->evaluate("string(//*[@id='message-template_name']/@value)"));
            $link = "//*[@id='messaging-error']/a[@href='#message-template_button_index']";
            self::assertStringContainsString(lang('Studio.woCheckField', [], 'en'), $firstPage->evaluate("string($link)"));
            $language = $this->languageUrl($firstPage, 'ar');
            self::assertStringContainsString("clinic_id=$first", $language);
            self::assertStringNotContainsString('00000111', $language);
            self::assertSame('', $number($this->screen($a)));
            $other = $this->screen($b);
            self::assertSame('00000222', $number($other));
            self::assertSame(1, $other->query("//*[@id='messaging-error']/a[@href='#message-message']")->length);
            $translated = $this->screen($language);
            self::assertSame('00000111', $number($translated));
            self::assertStringContainsString(lang('Studio.woCheckField', [], 'ar'), $translated->evaluate("string($link)"));
            self::assertSame('rtl', $translated->evaluate('string(/html/@dir)'));
            $next = $this->languageUrl($translated, 'en');
            self::assertTrue($db->table('clinic_notification_channels')->where('clinic_id', $first)->update(['validated'=>0]));
            self::assertSame('', $number($this->screen($next)));
            self::assertEmpty(session('platform_whatsapp_reviews'));
            self::assertSame(0, $db->table('notifications')->whereIn('clinic_id', $clinics)->countAllResults());
            self::assertSame(0, $db->table('notification_attempts')->whereIn('clinic_id', $clinics)->countAllResults());

            // Reject a malformed note before any credential operation. No secret or note in retry state.
            $credentials = $this->submit('/controlplane/whatsapp/rotate-secret', [
                'secret_key'=>'wa_app_secret', 'new_value'=>'synthetic-never-store', 'rotation_note'=>['rejected-note'],
            ]);
            foreach (['synthetic-never-store', 'rejected-note'] as $marker) {
                self::assertStringNotContainsString($marker, $credentials);
                self::assertFalse(str_contains(serialize($_SESSION), $marker), 'Rejected credential data entered the session');
            }
            $page = $this->screen($credentials);
            self::assertSame(1, $page->query("//details[@open]//input[@id='secret-wa_app_secret' and not(@value)]")->length);
            self::assertSame(1, $page->query("//*[@data-settings-error]/a[@href='#secret-wa_app_secret']")->length);
        } finally {
            self::assertTrue($db->transRollback());
            session()->destroy();
        }
    }

    public function testClinicPolicyPageKeepsOldPausesAndRefusesStaleEdits(): void
    {
        self::assertSame('1', getenv('OFFLINE_WHATSAPP'));
        verifyProviderCopy();
        $db = Config\Database::connect();
        $this->signIn($db);
        self::assertTrue($db->transBegin());
        try {
            $clinics = [];
            foreach (range(0, 501) as $number) {
                $slug = sprintf('policy-fixture-%03d', $number);
                $clinics[] = ['name'=>$slug, 'slug'=>$slug, 'uuid'=>bin2hex(random_bytes(16)), 'status'=>'active'];
            }
            self::assertSame(502, $db->table('clinics')->insertBatch($clinics));
            $ids = array_column($db->table('clinics')->like('slug', 'policy-fixture-', 'after')
                ->orderBy('slug')->get()->getResultArray(), 'id');
            self::assertCount(502, $ids);
            $rows = [];
            foreach (array_slice($ids, 0, 501) as $n=>$id) {
                $rows[] = ['clinic_id'=>$id, 'suspended'=>(int) ($n === 0),
                    'trigger_toggles_json'=>'{"payment_reminder":0,"other":1}', 'updated_at'=>sprintf('2025-01-%02d 00:00:00', $n ? 2 : 1)];
            }
            self::assertSame(501, $db->table('whatsapp_tenant_policies')->insertBatch($rows));
            $index = '/controlplane/settings?tab=whatsapp-templates&wa_tab=policies&q=policy-fixture-';
            $first = $this->screen($index . '&page=1');
            self::assertSame(25, $first->query("//a[starts-with(@id, 'policy-')]")->length);
            $clinic = (int) $ids[0];
            self::assertStringContainsString(lang('Studio.psPaused'), $first->evaluate("string(//*[@id='policy-$clinic'])"));
            $last = $this->screen($index . '&page=21');
            self::assertSame(2, $last->query("//a[starts-with(@id, 'policy-')]")->length);
            self::assertStringContainsString(lang('Studio.psPolicyMissing'), $last->evaluate("string(//*[@id='policy-{$ids[501]}'])"));
            $settings = new \App\Models\SettingsModel();
            $registry = new \App\Services\WhatsAppTemplateRegistryService();
            $metadata = ['version'=>1, 'future'=>['language'=>'fr']];
            $original = $registry->getGlobalTriggerTemplates();
            self::assertTrue($settings->setGlobalSetting($registry::SETTINGS_KEY_TRIGGER_TEMPLATES, $metadata + $original, 'json'));
            $detail = $this->screen("/controlplane/clinics/$clinic?from=policies&q=policy-fixture-&page=1");
            self::assertSame(1, $detail->query("//form[contains(@action,'/whatsapp/emergency-pause')]/input[@name='suspend' and @value='1']")->length);
            $editor = $registry->editor();
            self::assertTrue($registry->saveEditor('templates', $editor['templates'], [
                'trigger_templates'=>$original, 'fallback_template'=>$editor['config']['fallback_template'],
            ]));
            self::assertSame($metadata, array_intersect_key($registry->getGlobalTriggerTemplates(), $metadata));
            $revision = $detail->evaluate("string(//*[@name='policy_revision']/@value)");
            self::assertSame(64, strlen($revision));
            $post = fn(string $path, array $payload) => $this->submit('/controlplane/whatsapp/' . $path, $payload);
            $notice = static fn(DOMXPath $page) => $page->evaluate("string(//*[@id='clinic-whatsapp']/p[@autofocus])");
            $save = ['clinic_id'=>$clinic, 'policy_revision'=>$revision, 'from'=>'policies', 'q'=>'policy-fixture-',
                'page'=>'1', 'per_patient_daily_limit'=>'6'] + \App\Services\WhatsAppPolicyEditor::LIMITS;
            $get = fn() => $db->table('whatsapp_tenant_policies')->where('clinic_id', $clinic)->get()->getRowArray();
            $location = $post('policy', $save);
            self::assertMatchesRegularExpression("~/$clinic\?from=policies&q=policy-fixture-&page=1&section=whatsapp&result=[a-f0-9]{32}#clinic-whatsapp$~D", $location);
            self::assertNull(session()->getFlashdata('policy_saved'));
            $rejected = $post('policy', ['daily_limit'=>66] + $save);
            self::assertNotSame($location, $rejected);
            self::assertNull(session()->getFlashdata('policy_error'));
            foreach ([str_replace("/clinics/$clinic?", "/clinics/{$ids[1]}?", $location),
                str_replace('page=1', 'page=2', $location)] as $other) {
                self::assertSame(lang('Studio.commandUnknown'), $notice($this->screen($other)));
            }
            self::assertSame(lang('Studio.psPolicyStale'), $notice($this->screen($rejected)));
            $accepted = $this->screen($location);
            self::assertSame(lang('Studio.psPolicySaved'), $notice($accepted));
            self::assertSame(0, $accepted->query("//*[@class='studio-flash']")->length);
            self::assertSame(lang('Studio.commandUnknown'), $notice($this->screen($location)));
            $language = $this->languageUrl($accepted, 'ar');
            $translated = $this->screen($language);
            self::assertSame(lang('Studio.psPolicySaved', [], 'ar'), $notice($translated));
            self::assertStringContainsString("q=policy-fixture-&page=1#policy-$clinic",
                $translated->evaluate("string(//*[@id='clinic-whatsapp']/header/a/@href)"));
            self::assertSame(lang('Studio.psPolicySaved', [], 'en'),
                $notice($this->screen($this->languageUrl($translated, 'en'))));
            self::assertSame(6, (int) $get()['per_patient_daily_limit']);
            self::assertSame(1, (int) $get()['suspended'], 'Changing limits must not clear a pause');
            self::assertSame(['payment_reminder'=>0,'other'=>1], json_decode($get()['trigger_toggles_json'], true));
            $save['policy_revision'] = $this->screen("/controlplane/clinics/$clinic")->evaluate("string(//*[@name='policy_revision']/@value)");
            $resume = ['clinic_id'=>$clinic, 'suspend'=>'0', 'policy_revision'=>$save['policy_revision']];
            $resumed = $post('emergency-pause', $resume);
            self::assertSame(lang('Studio.psPauseOff'), $notice($this->screen($resumed)));
            self::assertSame(0, (int) $get()['suspended']);
            $pause = $post('emergency-pause', ['clinic_id'=>$clinic, 'suspend'=>'1', 'suspended_reason'=>'Synthetic pause']);
            self::assertSame(lang('Studio.psPauseOn'), $notice($this->screen($pause)));
            $paused = $get();
            self::assertSame(1, (int) $paused['suspended']);
            self::assertSame(6, (int) $paused['per_patient_daily_limit']);
            $post('emergency-pause', $resume);
            self::assertSame($paused, $get(), 'A stale resume cannot clear a newer pause');
            $post('emergency-pause', ['clinic_id'=>$clinic, 'suspend'=>'0']);
            self::assertSame($paused, $get(), 'Cannot remove a pause without reviewing it');
            $stale = $post('policy', ['daily_limit'=>66] + $save);
            self::assertSame($paused, $get());
            self::assertSame(lang('Studio.psPolicyStale'), $notice($this->screen($stale)));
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

            // The actor's exact ledger entry is available before the first attempt. Other scopes stay hidden.
            $operator = (int) $db->table('users')->select('id')->where('active', 1)->get()->getRow('id');
            self::assertGreaterThan(0, $operator);
            $record($first, 'pending');
            $testId = (int) $db->insertID();
            self::assertTrue($db->table('notifications')->where('id', $testId)->update(['initiated_by_user_id'=>$operator]));
            $result = \App\Services\PlatformWhatsAppActivity::testStatus($first, $operator, $testId);
            self::assertSame('pending', $result['status']);
            self::assertSame(0, $result['attempt']);
            self::assertNull(\App\Services\PlatformWhatsAppActivity::testStatus($first, $operator + 1, $testId));
            self::assertNull(\App\Services\PlatformWhatsAppActivity::testStatus($second, $operator, $testId));
            self::assertTrue($db->table('notifications')->where('id', $testId)->update([
                'status'=>'blocked', 'failure_reason'=>\App\Services\WhatsAppCallQuota::EXCEEDED,
            ]));
            self::assertSame('Quota', \App\Services\PlatformWhatsAppActivity::testStatus($first, $operator, $testId)['failure']);
            self::assertTrue($db->table('notifications')->where('id', $testId)->update(['payload_json'=>'{"control_plane_test":1}']));
            self::assertNull(\App\Services\PlatformWhatsAppActivity::testStatus($first, $operator, $testId));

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
            $this->checkIdentityUpdates($db, $first, $operator);
            self::assertTrue($db->table('platform_secrets')->where('secret_key', 'wa_phone_number_id')
                ->update(['secret_encrypted' => 'invalid!']));
            $stop('other', null);
        } finally {
            self::assertTrue($db->transRollback());
        }
        self::assertSame(0, $db->table('clinics')->whereIn('id', $clinics)->countAllResults());
    }

    private function checkIdentityUpdates($db, int $clinic, int $operator): void
    {
        $number = '0000000101';
        $other = '0000000102';
        foreach ([$number, $other] as $index => $address) {
            self::assertTrue($db->table('patients')->insert([
                'clinic_id' => $clinic, 'patient_id' => 'OfflineRotation' . $index, 'first_name' => 'Identity',
                'last_name' => 'Fixture', 'gender' => 'other', 'status' => 'active', 'created_by' => $operator,
            ]));
            $patient = (int) $db->insertID();
            self::assertTrue($db->table('patient_whatsapp')->insert([
                'clinic_id' => $clinic, 'patient_id' => $patient, 'wa_number' => '+' . $address,
                'bsuid' => 'subject_' . $index, 'parent_bsuid' => 'parent_' . $index,
            ]));
            if ($index === 0) {
                self::assertTrue($db->table('whatsapp_optouts')->insert([
                    'clinic_id' => $clinic, 'patient_id' => $patient, 'bsuid' => 'subject_0', 'source' => 'manual',
                ]));
            }
        }

        $hook = new WhatsAppWebhook();
        $extract = new ReflectionMethod($hook, 'extractEvents');
        $process = new ReflectionMethod($hook, 'processIdentityUpdateEvent');
        $apply = static function (array $value) use ($hook, $extract, $process): bool {
            $value['metadata'] = ['phone_number_id' => 'other'];
            $change = ['field' => 'user_id_update', 'value' => $value];
            $events = $extract->invoke($hook, ['entry' => [['changes' => [$change]]]]);
            self::assertCount(1, $events);
            return $process->invoke($hook, $events[0]);
        };
        $rows = static fn(string $table) => $db->table($table)->where('clinic_id', $clinic)
            ->orderBy('id')->get()->getResultArray();
        $before = $rows('patient_whatsapp');
        $withdrawals = $rows('whatsapp_optouts');
        $rotation = [
            'user_id' => ['previous' => 'subject_0', 'current' => 'subject_2'],
            'parent_user_id' => ['previous' => 'parent_0', 'current' => 'parent_2'],
        ];
        $nested = ['user_id_update' => $rotation];
        foreach ([
            'different owners' => ['wa_id' => $other] + $nested,
            'different registered number' => ['wa_id' => '0000000103'] + $nested,
            'stale subject' => ['wa_id' => $number, 'user_id_update' => [
                'user_id' => ['previous' => 'older', 'current' => 'subject_2'],
            ]],
            'stale parent' => ['wa_id' => $number, 'user_id_update' => [
                'parent_user_id' => ['previous' => 'older', 'current' => 'parent_2'],
            ] + $rotation],
            'different numbers' => ['wa_id' => '0000000103', 'user_id_update' => ['wa_id' => $number] + $rotation],
            'different subjects' => ['user_id' => ['current' => 'different']] + $nested,
            'invalid sibling' => ['wa_id' => 'bad' . $number] + $nested,
            'null sibling' => ['wa_id' => null] + $nested,
            'invalid nested number' => ['wa_id' => $number, 'user_id_update' => ['wa_id' => [$number]] + $rotation],
            'null object' => ['wa_id' => $number, 'user_id_update' => null],
            'invalid parent' => ['wa_id' => $number, 'user_id_update' => ['parent_user_id' => false] + $rotation],
            'invalid previous' => ['wa_id' => $number, 'user_id_update' => [
                'user_id' => ['previous' => [], 'current' => 'subject_2'],
            ]],
        ] as $case => $value) {
            self::assertFalse($apply($value), $case);
            self::assertSame($before, $rows('patient_whatsapp'), $case);
        }

        self::assertTrue($apply(['wa_id' => $number] + $nested));
        self::assertSame($number, $rows('patient_whatsapp')[0]['wa_number']);
        self::assertTrue($apply(['user_id_update' => ['wa_id' => $number] + $rotation]));
        self::assertTrue($apply(['wa_id' => '+' . $number, 'user_id_update' => [
            'wa_id' => $number, 'user_id' => ['previous' => 'subject_2', 'current' => 'subject_3'],
        ]]));
        self::assertTrue($apply(['wa_id' => $number, 'user_id' => ['previous' => 'subject_3', 'current' => 'subject_4']]));
        [$updated, $untouched] = $rows('patient_whatsapp');
        self::assertSame($before[1], $untouched);
        self::assertSame('subject_4', $updated['bsuid']);
        self::assertSame('parent_2', $updated['parent_bsuid']);
        self::assertSame('verified', $updated['resolution_status']);
        self::assertSame($withdrawals, $rows('whatsapp_optouts'));
    }
}
