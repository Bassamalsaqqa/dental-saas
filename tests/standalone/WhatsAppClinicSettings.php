<?php
// Run directly with PHP. Synthetic controller boundaries, no bootstrap, database or transport.
namespace CodeIgniter\HTTP {
    interface ResponseInterface { public function getStatusCode(); public function getBody(); }
}
namespace CodeIgniter\Database {
    class BaseConnection {
        public function affectedRows() { return $GLOBALS['affected']; }
    }
}
namespace CodeIgniter\Database\Exceptions {
    class DatabaseException extends \RuntimeException {}
}
namespace Config {
    class Database {
        public static function connect() { return new \CodeIgniter\Database\BaseConnection(); }
    }
}
namespace App\Models {
    class NotificationModel {
        private array $filters = [];
        public function select($fields) { check($fields === 'status, failure_reason', 'minimal test projection'); return $this; }
        public function forClinic($id) { $this->filters['clinic_id'] = $id; return $this; }
        public function where($key, $value, $escape = true) {
            if (!$escape) {
                check(str_contains($key, '$.control_plane_test') && str_contains($key, "'BOOLEAN'")
                    && str_contains($key, "= 'true'") && str_contains($key, 'JSON_VALID'), 'strict marker');
                $this->filters['marker'] = true;
            } else {
                $this->filters[$key] = $value;
            }
            return $this;
        }
        public function orderBy($key, $dir) { check([$key,$dir] === ['id','DESC'], 'latest test'); return $this; }
        public function first() {
            check($this->filters === ['clinic_id'=>7,'channel_type'=>'whatsapp','recipient_type'=>'external','marker'=>true], 'test scope');
            if ($GLOBALS['tests'] === false) throw new \RuntimeException('private_test');
            foreach (array_reverse($GLOBALS['tests']) as [$clinic,$channel,$recipient,$marker,$status]) {
                if ([$clinic,$channel,$recipient,$marker] === array_values($this->filters)) return ['status'=>$status, 'failure_reason'=>$GLOBALS['testFailure'] ?? null];
            }
            return null;
        }
    }
    class NotificationAttemptModel {
        private int $clinic;
        private string $channel;
        public function select($fields) { check($fields === 'status, error_code', 'minimal projection'); return $this; }
        public function forClinic($id) { $this->clinic = $id; return $this; }
        public function where($key, $value) { check($key === 'channel_type', 'channel'); $this->channel = $value; return $this; }
        public function orderBy($key, $dir) { check([$key,$dir] === ['id','DESC'], 'latest'); return $this; }
        public function first() {
            if ($GLOBALS['attempts'] === false) throw new \RuntimeException('private_error');
            foreach (array_reverse($GLOBALS['attempts']) as [$clinic,$channel,$status]) {
                if ($clinic === $this->clinic && $channel === $this->channel) return ['status'=>$status, 'error_code'=>$GLOBALS['attemptError'] ?? null];
            }
            return null;
        }
    }
    class PlanUsageModel {}
    class PlanAuditModel {}
    class PatientModel {}
    class ClinicUserModel {}
    class FileAttachmentModel {}
    class ClinicSubscriptionModel {
        public function withoutTenantScope() { return $this; }
        public function getCurrentSubscription($id) {
            check($id === 7, 'subscription scope');
            return ['plan_id' => 42];
        }
    }
    class PlanModel {
        public function find($id) {
            check($id === 42, 'plan');
            return ['features_json' => $GLOBALS['featureOverride'] ?? json_encode(['notifications'=>['whatsapp'=>['enabled'=>$GLOBALS['allowed']]]]),
                'limits_json' => json_encode($GLOBALS['limits'])];
        }
    }
    class SettingsModel {
        public function getGlobalSetting($key, $default) {
            return match ($key) {
                'whatsapp_global_trigger_templates' => [
                    'version' => 1, 'future' => ['language'=>'fr'],
                    'appointment_reminder' => ['name' => 'private_template'],
                    'appointment_confirmation' => ['name' => 'private_template'],
                ],
                'whatsapp_global_trigger_toggles' => $GLOBALS['globalToggles'] ?? ['appointment_confirmation' => 0],
                default => $GLOBALS['support'][$key] ?? $default,
            };
        }
    }
    class PlatformSecretModel {
        public function getSecret($key) { return $GLOBALS['secrets'][$key] ?? 'private_secret'; }
    }
    class ClinicNotificationChannelModel {
        public function where($key, $value) {
            if ($key === 'clinic_id') check($value === 7, 'clinic filter');
            return $this;
        }
        public function first() { return $GLOBALS['channel']; }
        public function getConfig($id, $type) {
            check($id === 7 && $type === 'whatsapp', 'config');
            return $GLOBALS['channel'] ? $GLOBALS['config'] : null;
        }
    }
    class TenantAwareModel {
        protected $db;
        private $conditions = [];
        public function __construct() { $this->db = \Config\Database::connect(); }
        public function where($key, $value) { $this->conditions[$key] = $value; return $this; }
        public function first() {
            check($this->conditions === ['clinic_id'=>7], 'policy scope');
            return $GLOBALS['policy'];
        }
        public function insert($payload) {
            check($payload['clinic_id'] === 7 && count($payload) === 2, 'initial scope');
            if ($GLOBALS['race']) throw new \CodeIgniter\Database\Exceptions\DatabaseException();
            $GLOBALS['write'] = json_decode($payload['trigger_toggles_json'], true);
            return 9;
        }
        public function update($id, $payload) {
            check($id === 9 && array_keys($payload) === ['trigger_toggles_json'], 'policy fields');
            check($this->conditions === ['clinic_id'=>7, 'trigger_toggles_json'=>$GLOBALS['policy']['trigger_toggles_json']], 'conditional update');
            $GLOBALS['affected'] = $GLOBALS['race'] ? 0 : 1;
            if ($GLOBALS['affected']) $GLOBALS['write'] = json_decode($payload['trigger_toggles_json'], true);
            return true;
        }
    }
}
namespace App\Controllers {
    class BaseController {
        public $request, $response;
        public function getPost($key = null) { return $key === null ? $GLOBALS['post'] : ($GLOBALS['post'][$key] ?? null); }
        public function hasPermission($module, $action) { return has_permission($module, $action); }
        public function set($key, $value) { $GLOBALS['practiceSession'][$key] = unserialize(serialize($value)); }
        public function isAJAX() { return true; }
        public function setStatusCode($code) { $GLOBALS['status'] = $code; return $this; }
        public function setJSON($data) { return $data; }
        public function to($path) { $GLOBALS['redirectPath'] = $path; return $this; }
        public function with($type, $message) { return $type; }
        public function get($key) { return session($key); }
        public function getTempKeys() { return []; }
        public function setTempdata($key, $data, $ttl) { $GLOBALS['retry'] = $data; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit;
    define('APPPATH', __DIR__ . '/../../app/');
    foreach (['WhatsAppCallQuota', 'WhatsAppTriggerCatalog', 'WhatsAppTemplateRegistryService', 'WhatsAppClient', 'ControlPlaneSubscriptionService'] as $class) {
        require APPPATH . "Services/$class.php";
    }
    require APPPATH . 'Models/WhatsAppTenantPolicyModel.php';
    require APPPATH . 'Libraries/RecordRevision.php';
    require APPPATH . 'Libraries/StudioContext.php';
    require APPPATH . 'Libraries/FormRetry.php';
    require APPPATH . 'Services/PlanGuard.php';
    require APPPATH . 'Services/WhatsAppDeliveryEvidence.php';
    function log_message(...$args) { $GLOBALS['logs'][] = $args; }
    require APPPATH . 'Controllers/Settings.php';
    function check($ok, $case) { if (!$ok) throw new RuntimeException($case); }
    function db_connect() {}
    function service($key) {
        if ($key === 'request') return new class {
            public function getLocale() { return $GLOBALS['locale']; }
        };
    }
    function session($key = null) {
        return match ($key) {
            null => $GLOBALS['controller'], 'active_clinic_id' => 7, 'user_id' => 5, default => $GLOBALS['practiceSession'][$key] ?? null,
        };
    }
    function redirect() { return $GLOBALS['controller']; }
    function lang($key, $args = [], $language = null) {
        [$file, $name] = explode('.', $key);
        if ($language !== null) {
            return (require APPPATH . "Language/$language/$file.php")[$name];
        }
        static $strings = [];
        $strings[$file] ??= require APPPATH . "Language/{$GLOBALS['locale']}/$file.php";
        return $strings[$file][$name] ?? $key;
    }
    function setup() { return $GLOBALS['controller']->getChannelConfig()['config']; }
    $locale = ($argv[1] ?? '') === 'ar' ? 'ar' : 'en';
    $registry = new App\Services\WhatsAppTemplateRegistryService();
    foreach (['appointment_confirmation', 'appointment_reminder', 'follow_up', 'no_show_follow_up', 'payment_reminder'] as $purpose) {
        check(!$registry->isGlobalTriggerEnabled($purpose), 'saved choice cannot authorize ' . $purpose);
    }
    $templates = $registry->getGlobalTriggerTemplates();
    check($templates['version'] === 1 && $templates['future'] === ['language'=>'fr'], 'registry metadata');
    foreach ((new App\Services\WhatsAppTriggerCatalog())->all() as $key=>$_) {
        $templates[$key]['name'] = 'offline_' . $key;
    }
    check($registry->validateTriggerTemplates($templates) === [], 'valid template mappings');
    foreach ([['body_param_keys'=>[]], ['body_param_keys'=>['clinic_name','']], ['button_type'=>'other'],
        ['button_index'=>''], ['button_index'=>'bad'], ['button_index'=>'-2']] as $bad) {
        $posted = $templates;
        $posted['follow_up'] = $bad + $posted['follow_up'];
        check(count($registry->validateTriggerTemplates($posted)) === 1, 'preserve mapping errors');
    }
    $controller = new App\Controllers\Settings();
    $controller->request = $controller->response = $controller;
    $post = ['channel_type' => 'WhatsApp', 'rendered_clinic_id' => '7'];
    $allowed = true;
    $race = false;
    $limits = ['notifications_whatsapp'=>10];
    $channel = ['configured_by_clinic'=>1, 'enabled_by_superadmin'=>1, 'validated'=>1];
    $config = ['wa_phone_number_id'=>'private_clinic', 'api_version'=>'private_version'];
    $policy = ['id'=>9, 'suspended'=>0, 'quota_history_verified_at'=>'2025-01-01 00:00:00.000000',
        'per_hour_limit'=>2, 'daily_limit'=>3, 'monthly_limit'=>4, 'per_patient_daily_limit'=>1,
        'trigger_toggles_json'=>'{"appointment_reminder":0,"appointment_confirmation":0,"follow_up":1}'];
    $secrets = ['wa_phone_number_id'=>'private_platform'];
    $reader = new App\Services\WhatsAppDeliveryEvidence();
    $tests = false;
    check($reader->latestTest(7) === 'unknown', 'test unavailable');
    $tests = [[7,'whatsapp','external',null,'sent']];
    check($reader->latestTest(7) === 'none', 'unmarked legacy');
    $tests[] = [7,'whatsapp','external',true,'read'];
    check($reader->latestTest(7) === 'delivered', 'marked delivery');
    $client = new ReflectionClass(App\Services\WhatsAppClient::class);
    $outcome = $client->getMethod('classifyResponse')->invoke($client->newInstanceWithoutConstructor(),
        new class implements CodeIgniter\HTTP\ResponseInterface {
            public function getStatusCode() { return 204; }
            public function getBody() { return ''; }
        });
    check($outcome['error_code'] === 'WA_OUTCOME_UNKNOWN' && !$outcome['retryable'] && $outcome['provider_message_id'] === null, '2xx without ID');
    foreach (['sent'=>'recorded','blocked'=>'blocked','failed'=>'failed','processing'=>'pending','delivered'=>'delivered'] as $raw=>$safe) {
        $tests[] = [7,'whatsapp','external',true,$raw];
        check($reader->latestTest(7) === $safe, 'marked test ' . $raw);
    }
    $tests[] = [7,'whatsapp','external',true,'pending'];
    $tests[] = [7,'whatsapp','external','true','sent'];
    $tests[] = [7,'whatsapp','patient',true,'sent'];
    $tests[] = [7,'email','external',true,'sent'];
    $tests[] = [8,'whatsapp','external',true,'sent'];
    check($reader->latestTest(7) === 'pending', 'pending test supersedes delivery');
    $attempts = [[8,'whatsapp','read'],[7,'email','delivered']];
    check($reader->latestAttempt(7) === 'none', 'no matching attempt');
    foreach (['delivered'=>'delivered','read'=>'delivered','failed'=>'failed','failed_permanent'=>'failed',
        'rate_limited'=>'failed','private_status'=>'unknown','sent'=>'recorded'] as $raw=>$safe) {
        $attempts[] = [7,'whatsapp',$raw];
        check($reader->latestAttempt(7) === $safe, 'attempt status');
    }
    $savedAttempts = $attempts;
    $attemptError = 'WA_OUTCOME_UNKNOWN';
    $testFailure = 'WA_SEND_FAILED:WA_OUTCOME_UNKNOWN';
    $attempts[] = [7, 'whatsapp', 'failed_permanent'];
    $tests[] = [7, 'whatsapp', 'external', true, 'failed'];
    check($reader->latestTest(7) === 'uncertain' && $reader->latestAttempt(7) === 'uncertain', 'uncertain transport');
    array_pop($tests);
    unset($attemptError, $testFailure);
    $attempts = false;
    check($reader->latestAttempt(0) === 'unknown' && $reader->latestAttempt(7) === 'unknown'
        && $logs === [['warning','WHATSAPP_TEST_LOOKUP_FAILED'], ['warning','WHATSAPP_ATTEMPT_LOOKUP_FAILED']], 'private lookup failure');
    $attempts = [...$savedAttempts,[8,'whatsapp','read'],[7,'email','delivered']];
    $contextForClinic = static fn () => (new ReflectionMethod($controller, 'communicationsContext'))
        ->invoke($controller, 7, 'whatsapp')['wa'];
    $wa = $contextForClinic();
    $post['workflow_revision'] = $wa['revision'];
    check($wa === setup() + ['revision'=>$wa['revision'], 'checkRevision'=>$wa['checkRevision'],
        'request'=>lang('Studio.wa_reviewRequest'), 'support'=>null, 'attempt'=>'recorded','test'=>'pending'], 'page-only evidence');
    foreach ([null, '8', '07', '7abc', ['7']] as $invalid) {
        $post['rendered_clinic_id'] = $invalid;
        $reply = $controller->testWhatsAppChannel();
        check($status === 409 && $reply === ['success'=>false, 'message'=>lang('UI.settingsClinicChanged')], 'stale check');
    }
    $post['rendered_clinic_id'] = '7';
    check($wa['state'] === 'off' && $wa['sender'] === 'clinic', 'local state');
    check(!str_contains(json_encode($wa), 'private_'), 'private data');
    check($wa['workflows']['appointment_reminder']['available'], 'available');
    check(!$wa['workflows']['appointment_confirmation']['available'], 'global restriction');
    check(!$wa['workflows']['follow_up']['available'], 'missing template');
    $post['setup_revision'] = $wa['checkRevision'];
    $attempts[] = [7,'whatsapp','read'];
    check($controller->testWhatsAppChannel()['success'], 'delivery history does not invalidate a setup check');
    array_pop($attempts);
    $expectReview = static function (string $case) use ($controller) {
        $GLOBALS['status'] = 200;
        $reply = $controller->testWhatsAppChannel();
        check($GLOBALS['status'] === 409 && $reply === ['success'=>false, 'message'=>lang('Studio.channelChanged')]
            && !isset($GLOBALS['write']), $case);
    };
    $initial = $policy;
    $policy['trigger_toggles_json'] = '{"appointment_reminder":0,"appointment_confirmation":0,"follow_up":0}';
    check(setup()['state'] === 'off', 'same heading after changing an unavailable choice');
    $expectReview('stale saved choice');
    $policy = $initial;
    $policy['id']++;
    $expectReview('replaced policy with identical choices');
    $policy = $initial;
    $globalToggles = ['appointment_confirmation'=>1];
    check(setup()['state'] === 'off', 'same heading after availability change');
    $expectReview('stale available workflows');
    unset($globalToggles);
    $channel['validated'] = 0;
    $expectReview('changed validation');
    $channel['validated'] = 1;
    $post['setup_revision'] = [$wa['checkRevision']];
    $expectReview('malformed setup revision');
    $post['setup_revision'] = $wa['checkRevision'];
    $post['trigger_toggles'] = ['appointment_reminder'=>'1'];
    check($controller->updateWhatsAppAutomationSettings() === 'success' && $write['appointment_reminder'] === 1 && $write['follow_up'] === 1, 'save');
    $originalToggles = $policy['trigger_toggles_json'];
    $policy['trigger_toggles_json'] = json_encode($write);
    $write = null;
    $expectReview('off to checked');
    if (($argv[2] ?? '') === 'stale-response') {
        exit(json_encode($controller->testWhatsAppChannel(), JSON_THROW_ON_ERROR));
    }
    $post['setup_revision'] = $contextForClinic()['checkRevision'];
    check(setup()['state'] === 'checked' && $controller->testWhatsAppChannel()['success'], 'selected');
    unset($post['setup_revision']);
    $policy['trigger_toggles_json'] = $originalToggles;
    $write = null;
    $initial = $policy;
    unset($post['workflow_revision']);
    check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'missing revision');
    $post['workflow_revision'] = $wa['revision'];
    $post['trigger_toggles'] = ['appointment_reminder'=>'1', 'follow_up'=>'1'];
    $policy['trigger_toggles_json'] = '{"appointment_reminder":0,"appointment_confirmation":0,"follow_up":0}';
    check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'stale checked preference');
    $policy = $initial;
    $race = true;
    check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'concurrent change');
    $post['trigger_toggles'] = ['appointment_reminder'=>'0'];
    check($controller->updateWhatsAppAutomationSettings() === 'success' && !$write, 'unchanged');
    $policy['trigger_toggles_json'] = null;
    $post['workflow_revision'] = (new ReflectionMethod($controller, 'communicationsContext'))->invoke($controller, 7, 'whatsapp')['wa']['revision'];
    $race = false;
    check($controller->updateWhatsAppAutomationSettings() === 'success' && $write['appointment_reminder'] === 0, 'null preferences');
    $write = null;
    $race = true;
    $policy = null;
    $post['workflow_revision'] = (new ReflectionMethod($controller, 'communicationsContext'))->invoke($controller, 7, 'whatsapp')['wa']['revision'];
    check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'concurrent first insert');
    $race = false;
    check($controller->updateWhatsAppAutomationSettings() === 'success' && $write['appointment_reminder'] === 0, 'first disable');
    $write = null;
    $policy = $initial;
    check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'absent row became present');
    $post['workflow_revision'] = $wa['revision'];
    foreach ([null, 0, '0', '-2', '1x', true, [], 0.5, -1, '-1', 1, '20'] as $value) {
        $limits = $value === null ? [] : ['notifications_whatsapp'=>$value];
        $eligible = in_array($value, [-1, '-1', 1, '20'], true);
        check(setup()['state'] === ($eligible ? 'off' : 'plan'), 'allowance');
        $post['trigger_toggles'] = ['appointment_reminder'=>'1'];
        check($controller->updateWhatsAppAutomationSettings() === ($eligible ? 'success' : 'error')
            && (bool) $write === $eligible, 'allowance opt-in');
        $write = null;
    }
    foreach (['{', '{}', '{"notifications":{"whatsapp":{}}}', ...array_map(
        fn ($flag) => json_encode(['notifications'=>['whatsapp'=>['enabled'=>$flag]]]),
        ['false','true',1,null,[true],false]
    )] as $featureOverride) {
        check(setup()['state'] === 'plan' && !$controller->testWhatsAppChannel()['success'], 'invalid feature');
        $post['trigger_toggles'] = ['appointment_reminder'=>'1'];
        check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'feature opt-in');
        $post['trigger_toggles'] = ['follow_up'=>'0'];
        check($controller->updateWhatsAppAutomationSettings() === 'success' && $write['follow_up'] === 0, 'feature disable');
        $write = null;
    }
    unset($featureOverride);
    foreach (['appointment_confirmation','unknown'] as $trigger) {
        $post['trigger_toggles'] = [$trigger=>'1'];
        check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'forged toggle');
    }
    $post['trigger_toggles'] = ['appointment_reminder'=>'1'];
    $post['rendered_clinic_id'] = '8';
    check($controller->updateWhatsAppAutomationSettings() === $controller && !$write
        && $retry['message'] === 'UI.settingsClinicChanged'
        && str_starts_with($redirectPath, base_url('settings?tab=communications&subtab=whatsapp&retry=')), 'stale');
    $post['rendered_clinic_id'] = '7';
    foreach (['plan','paused','validation','limits','setup'] as $state) {
        $saved = [$allowed,$policy,$channel,$secrets];
        match ($state) {
            'plan' => $allowed = false,
            'paused' => $policy['suspended'] = 1,
            'validation' => $channel['validated'] = 0,
            'limits' => $policy['quota_history_verified_at'] = null,
            'setup' => $secrets['wa_access_token'] = '',
        };
        check(setup()['state'] === $state && !$controller->testWhatsAppChannel()['success'], $state);
        check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'blocked ' . $state);
        $post['trigger_toggles'] = ['follow_up'=>'0'];
        check($controller->updateWhatsAppAutomationSettings() === 'success' && $write['follow_up'] === 0, 'disable');
        $write = null;
        $post['trigger_toggles'] = ['appointment_reminder'=>'1'];
        [$allowed,$policy,$channel,$secrets] = $saved;
    }
    $channel['enabled_by_superadmin'] = 0;
    check(setup()['state'] === 'paused' && $controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'platform pause');
    $channel['configured_by_clinic'] = 0;
    check(setup()['state'] === 'setup', 'unconfigured channel was never enabled');
    $channel['configured_by_clinic'] = 1;
    $channel['enabled_by_superadmin'] = 1;
    foreach ([true, 2.5, '1e2', [], null] as $invalid) {
        $policy['daily_limit'] = $invalid;
        check(setup()['state'] === 'limits', 'malformed policy limit');
    }
    $stamp = $policy['quota_history_verified_at'];
    foreach ([[], "invalid\0stamp", '2100-01-01 00:00:00.000000'] as $invalid) {
        $policy['quota_history_verified_at'] = $invalid;
        $policy['daily_limit'] = 3;
        check(setup()['state'] === 'limits', 'invalid history');
    }
    $policy['quota_history_verified_at'] = $stamp;
    $policy['daily_limit'] = 0;
    check(setup()['state'] === 'limits', 'invalid limit');
    $policy['daily_limit'] = 3;
    $secrets['wa_phone_number_id'] = 'private_clinic';
    check(setup()['sender'] === 'platform', 'same number');
    $secrets['wa_phone_number_id'] = '';
    check(setup()['sender'] === 'clinic', 'clinic only');
    $config = ['api_version'=>'private_version'];
    check(setup()['sender'] === 'missing', 'missing sender');
    $secrets['wa_phone_number_id'] = 'private_platform';
    check(setup()['sender'] === 'missing', 'platform cannot substitute for absent clinic sender');
    $routes = file_get_contents(APPPATH . 'Config/Routes.php');
    foreach (['getChannelConfig','testWhatsAppChannel','updateWhatsAppAutomationSettings'] as $action) {
        check(str_contains($routes, "post('$action', 'Settings::$action', ['filter' => 'permission:settings,edit']"), 'edit gate');
    }
    check(str_contains($routes, "get('whatsapp', 'Settings::whatsapp', ['filter' => 'permission:settings,view']"), 'view gate');
    check(str_contains($routes, "group('settings', ['filter' => ['auth', 'tenant', 'subscription']]"), 'tenant gate');
    check(str_contains(file_get_contents(APPPATH . 'Config/Filters.php'), "'csrf' => ['except' => ['api/*', 'api/v1/*', 'app-api/*', 'webhooks/*']]"), 'csrf gate');
    $policy = $initial;
    $policy['trigger_toggles_json'] = json_encode((new App\Services\WhatsAppTriggerCatalog())->defaultTriggerToggles());
    $configuredChannel = $channel;
    $channel = null;
    $blocked = $contextForClinic();
    $post['setup_revision'] = $blocked['checkRevision'];
    check($controller->testWhatsAppChannel() === ['success'=>false,
        'message'=>lang('Studio.wa_setup') . ' ' . lang('Studio.wa_local')], 'unchanged blocked setup');
    check($blocked['state'] === 'setup' && $blocked['sender'] === 'missing' && !$blocked['configured'] && !$blocked['validated']
        && array_sum(array_column($blocked['workflows'], 'selected')) === 5
        && !array_filter(array_column($blocked['workflows'], 'available')), 'five choices without a channel');
    $support = ['platform_support_whatsapp_primary'=>'+123456789?text=private_text',
        'platform_support_whatsapp_secondary'=>['private_value'], 'platform_support_phone'=>'12345678;ext=42',
        'platform_support_email'=>"user@example.invalid\r\nBcc:private@example.invalid"];
    foreach (['javascript:private_value','https://private_user@example.invalid','http://example.invalid'] as $url) {
        $support['platform_support_website'] = $url;
        check($contextForClinic()['support'] === null && !isset(setup()['support']), 'unsafe support details');
    }
    $support['platform_support_whatsapp_secondary'] = '+1 202-555-0147';
    check($contextForClinic()['support'] === ['action'=>'chat','url'=>'https://wa.me/12025550147?text='
        . rawurlencode(lang('Studio.wa_request'))], 'safe backup support number');
    $support = [];
    $post['workflow_revision'] = $blocked['revision'];
    $post['trigger_toggles'] = ['follow_up'=>'0'];
    check($controller->updateWhatsAppAutomationSettings() === 'success' && $write['follow_up'] === 0
        && array_sum($write) === 4, 'turn off one choice without changing the other four');
    $policy['trigger_toggles_json'] = json_encode($write);
    $write = null;
    $post['workflow_revision'] = $contextForClinic()['revision'];
    $post['trigger_toggles'] = ['follow_up'=>'1'];
    check($controller->updateWhatsAppAutomationSettings() === 'error' && !$write, 'cannot opt back in while blocked');
    if (!isset($argv[1])) exit("WhatsApp clinic settings passed\n");

    $channel = $configuredChannel;
    $config = ['phone_number_id'=>'private_clinic'];
    $policy = $initial;
    $subtab = ($argv[4] ?? '') === 'channels' ? 'channels' : 'whatsapp';
    $scenario = $subtab === 'channels' ? 'off' : ($argv[4] ?? 'off');
    if ($scenario !== 'off') {
        $policy['trigger_toggles_json'] = json_encode((new App\Services\WhatsAppTriggerCatalog())->defaultTriggerToggles());
        match ($scenario) {
            'setup' => $channel = null,
            'incomplete' => $channel['configured_by_clinic'] = 0,
            'webhook' => $secrets['wa_app_secret'] = '',
            'plan', 'inactivePlan' => $allowed = false,
            'paused' => $policy['suspended'] = 1,
            'validation' => $channel['validated'] = 0,
            'limits' => $policy['quota_history_verified_at'] = null,
            'restricted' => $globalToggles = ['appointment_confirmation'=>0,'appointment_reminder'=>0],
            'checked' => $globalToggles = ['appointment_confirmation'=>1],
        };
        if ($scenario === 'inactivePlan') $channel['validated'] = 0;
    }
    $support = match ($argv[5] ?? '') {
        'chat' => ['platform_support_whatsapp_primary'=>'+1 202-555-0147'],
        'email' => ['platform_support_email'=>'support+desk@example.invalid'],
        'phone' => ['platform_support_phone'=>'+1 202-555-0147'],
        'website' => ['platform_support_website'=>'https://example.invalid/support'],
        default => [],
    };
    $wa = $contextForClinic();
    $expectedState = match ($scenario) {
        'incomplete', 'webhook' => 'setup',
        'inactivePlan' => 'plan',
        default => $scenario,
    };
    check($wa['state'] === $expectedState, 'render state');
    if ($scenario === 'incomplete') {
        check($wa['inactive'] && !$wa['configured'] && $wa['sender'] === 'clinic', 'sender exists but setup is incomplete');
    }
    if ($scenario === 'inactivePlan') check($wa['inactive'], 'plan review with inactive channel');
    if ($scenario === 'webhook') {
        check(!$wa['inactive'] && !$wa['configured'] && $wa['validated'], 'webhook does not stop sending');
    }

    if (($argv[2] ?? '') === 'viewer') {
        $status = match ($argv[3]) {
            'empty' => null,
            'recorded' => 'sent',
            'blocked', 'failed', 'pending', 'delivered' => $argv[3],
        };
        $attempts = in_array($status, ['sent','delivered'], true) ? [[7,'whatsapp',$status]] : [];
        $wa['attempt'] = $reader->latestAttempt(7);
        $tests = $status ? [[7,'whatsapp','external',true,$status]] : [];
        $wa['test'] = $reader->latestTest(7);
    }
    if (isset($argv[6])) {
        define('ENVIRONMENT', 'testing');
        foreach (['ClinicWorkflowFormatter', 'ClinicWorkflowClaimService', 'WorkflowTemplatePayload',
            'WhatsAppWorkflowService', 'PatientWhatsAppSimulation', 'PatientWhatsAppRehearsal'] as $service) {
            require_once APPPATH . "Services/$service.php";
        }
        check(str_contains($routes, "post('rehearsePatientWhatsApp', 'Settings::rehearsePatientWhatsApp', ['filter' => 'permission:settings,edit']"), 'practice edit gate');
        foreach (json_decode($argv[6], true, flags: JSON_THROW_ON_ERROR) as $input) {
            check($input['rendered_clinic_id'] === '7' && $input['csrf'] === 'synthetic', 'practice scope');
            $post = $input;
            check($controller->rehearsePatientWhatsApp() === $controller && str_ends_with($redirectPath, '#wa-practice'), 'practice redirect');
        }
        $wa = $contextForClinic();
        check(isset($wa['practice']) === ($argv[2] === 'editor'), 'practice visibility');
    }
    function helper($key) {}
    function config($key) { return (object)['enabled'=>false]; }
    function asset_version($key) { return 'fixture'; }
    function esc($value, $context = null) { return htmlspecialchars($value, ENT_QUOTES); }
    function base_url($path) { return 'https://fixture.invalid/' . $path; }
    function csrf_field() { return '<input type="hidden" name="csrf" value="synthetic">'; }
    function has_permission($module, $action) { return ($GLOBALS['argv'][2] ?? '') !== 'viewer'; }
    function view($path, $data) { extract($data); require APPPATH . "Views/$path.php"; }
    class FixtureView {
        function getData() {
            return $GLOBALS['subtab'] === 'channels' ? ['channels'=>[]] : ['wa'=>$GLOBALS['wa'], 'renderedClinicId'=>7];
        }
        function extend($layout) {}
        function section($section) {
            if ($section === 'content') {
                echo '<link rel="stylesheet" href="'.base_url('assets/css/studio-controls.css').'"><body class="studio">';
            }
        }
        function endSection() {}
        function render() {
            $menu = new ReflectionClass(\App\Controllers\Settings::class);
            $settingsNav = $menu->getConstant('SECTIONS');
            $communicationLabels = $menu->getConstant('COMMUNICATIONS');
            $active_tab = 'communications';
            $active_subtab = $GLOBALS['subtab'];
            require APPPATH . 'Views/settings/index.php';
        }
    }
    echo '<!doctype html><html lang="'.$locale.'" dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"><meta charset="utf-8">
        <meta name="csrf-header" content="X-CSRF"><meta name="csrf-name" content="csrf"><meta name="csrf-token" content="synthetic">';
    foreach (['studio','studio-theme','studio-workspace','studio-scale'] as $css) {
        echo '<link rel="stylesheet" href="'.base_url("assets/css/$css.css").'">';
    }
    echo '<script src="'.base_url('assets/js/studio.js').'" defer></script>';
    (new FixtureView())->render();
}
