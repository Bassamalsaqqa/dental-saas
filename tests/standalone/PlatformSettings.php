<?php
declare(strict_types=1);

// No CI bootstrap, database or HTTP. Exercise the controller, native views and real per-tab retries.
namespace CodeIgniter\Database { class BaseConnection {} }
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound() { return new self(); }
    }
}
namespace App\Controllers {
    class BaseController {
        public $request;
        protected $validator;
        protected function validateData($values, $rules) {
            $this->validator = new class {
                public array $errors = [];
                public function getErrors() { return $this->errors; }
            };
            foreach ($rules as $key=>$rule) {
                if (str_contains($rule, 'required') && ($values[$key] ?? '') === '') $this->validator->errors[$key] = true;
            }
            return !$this->validator->errors;
        }
    }
}
namespace App\Services {
    class ControlPlaneAuditService {
        public function logEvent($name, $data) {
            if ($name !== 'surface_get') $GLOBALS['events'][] = $name;
        }
    }
    class WhatsAppTemplateRegistryService {}
}
namespace App\Models {
    class SettingsModel {
        public function usesConnection($db) { return $db === db_connect(); }
        public function globalValues($keys, $lock = false) {
            $db = db_connect();
            if ($lock) {
                check($db->locked && $db->transDepth === 1, 'Missing settings lock');
                $db->reviewed = true;
            }
            return array_intersect_key($db->settings, array_flip($keys));
        }
        public function setGlobalSetting($key, $value, $type) {
            $db = db_connect();
            check($db->reviewed && $db->transDepth === 1, 'Write before review');
            $db->settings[$key] = $value;
            return $db->fail !== $key;
        }
    }
    class EmailTemplateModel {
        public function __construct(private $db = null) {}
        public function __call($method, $args) { return $this; }
        public function findAll() { return [db_connect()->email]; }
        public function countAllResults() { return 1; }
        public function find($id) { return db_connect()->email; }
        public function findForUpdate($id) {
            check($this->db === db_connect() && $this->db->transDepth === 1, 'Missing email transaction');
            $this->db->reviewed = true;
            return $this->find($id);
        }
        public function first() { return db_connect()->fail === 'duplicate'; }
        public function update($id, $values) {
            check($this->db->reviewed && $this->db->transDepth === 1, 'Write before email review');
            if ($this->db->fail === 'email') return false;
            $this->db->email = $values + $this->db->email;
            return true;
        }
    }
}
namespace {
    use App\Controllers\ControlPlane\Settings;
    use App\Libraries\PlatformSettingsReview as Review;

    if (PHP_SAPI !== 'cli') exit;
    define('APPPATH', __DIR__ . '/../../app/');
    foreach (['RecordChanged', 'RecordRevision', 'FormRetry', 'PlatformFormResult', 'PlatformSettingsReview'] as $lib) {
        require APPPATH . "Libraries/$lib.php";
    }
    require APPPATH . 'Services/PlatformSettingsLock.php';
    require APPPATH . 'Controllers/ControlPlane/Settings.php';

    function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
    function db_connect() { return $GLOBALS['db']; }
    function session($key = null) { return $key ? null : $GLOBALS['session']; }
    function service($key) { return $GLOBALS['request']; }
    function redirect() { return new class { public function to($url) { return $url; } }; }
    function base_url($path) { return '/' . $path; }
    function view($path, $data) { return $data; }
    function helper($name) {}
    function csrf_field() { return ''; }
    function asset_version($path) { return 'test'; }
    function config($name) { return (object) ['enabled'=>false]; }
    function esc($text, $context = null) { return htmlspecialchars((string) $text, ENT_QUOTES); }
    function lang($key) { return $GLOBALS['strings'][$key] ?? $key; }
    function log_message(...$args) {}
    function screen($url) {
        parse_str(parse_url($url, PHP_URL_QUERY), $GLOBALS['request']->get);
        $data = $GLOBALS['controller']->index();
        $view = new class {
            public function extend($layout) {}
            public function section($name) {}
            public function endSection() {}
            public function render($values) {
                extract($values);
                ob_start();
                require APPPATH . 'Views/control_plane/settings.php';
                return ob_get_clean();
            }
        };
        $data['html'] = $view->render($data);
        return $data;
    }
    $db = new class extends CodeIgniter\Database\BaseConnection {
        public int $transDepth = 0;
        public bool $locked = false, $reviewed = false;
        public ?string $lockName = null;
        public int $closes = 0;
        public string $fail = '';
        public array $settings = [], $email = [], $before;
        public function getDatabase() { return 'memory'; }
        public function query($statement, $args) {
            check($this->transDepth === 0, 'Named lock outside transaction');
            if ($statement === 'SELECT GET_LOCK(?, 5) AS acquired') {
                check(!$this->locked, 'Previous lock still held');
                $this->locked = $this->fail !== 'busy';
                $this->lockName = $this->locked ? $args[0] : null;
            } else {
                check($statement === 'SELECT RELEASE_LOCK(?) AS released' && $this->locked
                    && $args === [$this->lockName], 'Release the acquired section lock');
                if ($this->fail === 'release') throw new RuntimeException('Release failed');
                $this->locked = false;
                $this->lockName = null;
            }
            return $this;
        }
        public function getRowArray() { return ['acquired'=>(int) $this->locked, 'released'=>1]; }
        public function close() {
            $this->closes++;
            if ($this->transDepth) {
                [$this->settings, $this->email] = $this->before;
                $this->transDepth = 0;
            }
            $this->locked = false;
            $this->lockName = null;
        }
        public function transStatus() { return true; }
        public function transBegin() {
            $this->before = [$this->settings, $this->email];
            $this->reviewed = false;
            $this->transDepth++;
            return true;
        }
        public function transRollback() {
            if ($this->fail === 'rollback') return false;
            [$this->settings, $this->email] = $this->before;
            $this->transDepth--;
            return true;
        }
        public function transCommit() {
            if ($this->fail === 'commit') return false;
            $this->transDepth--;
            return true;
        }
    };
    $request = new class {
        public array $post = [], $get = [];
        public function getPost($key) { return $this->post[$key] ?? null; }
        public function getGet($key) { return $this->get[$key] ?? null; }
    };
    $session = new class {
        private array $data = [];
        public function get($key) { return ['global_mode'=>true, 'user_id'=>7][$key] ?? null; }
        public function getTempKeys() { return array_keys($this->data); }
        public function setTempdata($key, $value, $ttl) { $this->data[$key] = $value; }
        public function getTempdata($key) { return $this->data[$key] ?? null; }
        public function removeTempdata($key) { unset($this->data[$key]); }
    };
    $controller = new Settings();
    $controller->request = $request;
    $events = [];
    foreach (['en', 'ar'] as $locale) {
        $strings = [];
        foreach (['Studio', 'PlatformSettings'] as $group) {
            foreach (require APPPATH . "Language/$locale/$group.php" as $key=>$value) $strings["$group.$key"] = $value;
        }
        $db->settings = [];
        foreach ([
            'Profile'=>['platform','updatePlatform','platform_name','One','Two'],
            'Defaults'=>['system-preferences','updateTenantDefaults','default_currency','USD','EUR'],
            'Hours'=>['working-hours','updateTenantDefaults','default_working_hours_start','08:15','08:45'],
            'Exports'=>['governance','updateRetention','retention_mode','keep_x_days','keep_last_n'],
            'Audits'=>['governance','updateAuditRetention','control_plane_audit_retention_days',90,60],
        ] as $section=>[$tab, $action, $key, $winner, $older]) {
            $page = screen("?tab=$tab");
            $token = $page['revisions'][$section];
            check(str_contains($page['html'], 'name="record_revision" value="' . $token . '"'), "$section revision");
            $request->post = ['redirect_tab'=>$tab, 'record_revision'=>$token, $key=>$winner] + Review::DEFAULTS[$section];
            $count = count($events);
            $before = $db->settings;
            $saved = screen($controller->$action());
            check($saved['platformOutcome']['success'] && $db->settings[$key] === $winner, "$section success");
            check(array_diff_key($db->settings, Review::DEFAULTS[$section]) === $before, "$section isolation");
            $request->post[$key] = $older;
            $stale = screen($controller->$action());
            check($stale['feedback']['problem'] === 'changed' && $db->settings[$key] === $winner, "$section stale");
            check(count($events) === $count + 1 && !$db->locked && !$db->transDepth, "$section completion");
        }

        $request->post = ['platform_name'=>'Missing'];
        check(screen($controller->updatePlatform())['feedback']['problem'] === 'changed', 'Missing revision denied');
        $db->settings['platform_support_email'] = null;
        $ambiguous = screen('?tab=platform');
        check($ambiguous['revisions']['Profile'] === '' && str_contains($ambiguous['html'], lang('PlatformSettings.unavailable')),
            'Ambiguous settings fail closed');
        $db->settings['platform_support_email'] = '';
        $request->post = ['record_revision'=>Review::revision('Defaults', $db->settings)] + Review::DEFAULTS['Defaults'] + Review::DEFAULTS['Hours'];
        check(screen($controller->updateTenantDefaults())['feedback']['problem'] === 'changed', 'Combined form rejected');
        $request->post['redirect_tab'] = 'working-hours';
        check(screen($controller->updateTenantDefaults())['feedback']['problem'] === 'changed', 'Wrong section rejected');
        $request->post = ['record_revision'=>Review::revision('Hours', $db->settings), 'redirect_tab'=>'working-hours',
            'default_working_hours_start'=>'', 'default_working_hours_end'=>'20:00', 'default_appointment_duration'=>30];
        $retry = screen($controller->updateTenantDefaults());
        check(str_contains($retry['html'], 'data-recovered') && $retry['settings']['default_working_days'] === []
            && $retry['settings']['default_working_hours_end'] === '20:00', 'Hours validation recovery');
        $request->post['default_working_hours_start'] = '20:00';
        check(screen($controller->updateTenantDefaults())['feedback']['problem'] === 'invalid', 'Empty working interval refused');
        $db->settings['default_working_hours_end'] = '18:00';
        $stale = screen('?tab=working-hours&result=' . $retry['platformOutcome']['token']);
        check($stale['settings']['default_working_hours_end'] === '18:00' && !str_contains($stale['html'], 'data-recovered'),
            'Language retry refused after edit');
        $db->fail = 'platform_support_email';
        $request->post = ['record_revision'=>Review::revision('Profile', $db->settings), 'platform_name'=>'Failed'];
        check(screen($controller->updatePlatform())['feedback']['problem'] === 'failed' && $db->settings['platform_name'] === 'One',
            'Partial update rolled back');
        $closes = $db->closes;
        $db->fail = 'busy';
        check(screen($controller->updatePlatform())['feedback']['problem'] === 'failed'
            && $db->settings['platform_name'] === 'One' && !$db->locked && $db->closes === $closes, 'Busy section rejected');
        $db->fail = 'release';
        check(screen($controller->updatePlatform())['platformOutcome']['success']
            && !$db->locked && !$db->transDepth && $db->closes === $closes + 1, 'Release error closes the owning session');
        $db->fail = 'rollback';
        check(screen($controller->updatePlatform())['feedback']['problem'] === 'changed'
            && !$db->locked && !$db->transDepth && $db->closes === $closes + 2, 'Failed stale rollback closes once');
        $db->fail = '';

        $db->email = ['id'=>5, 'name'=>'Recall', 'slug'=>'recall', 'subject'=>'Reminder',
            'body_html'=>'first', 'body_text'=>'first', 'status'=>'active', 'updated_at'=>'2026-12-20 10:00:00'];
        $page = screen('?tab=email-templates&template_id=5');
        $request->post = ['record_revision'=>$page['revisions']['EditTemplate'], 'subject'=>'', 'body_html'=>'<rejected>',
            'filter_q'=>'recall', 'filter_status'=>'active'] + $db->email;
        $retry = screen($controller->updateEmailTemplate(5));
        check(str_contains($retry['html'], '&lt;rejected&gt;') && str_contains($retry['html'], 'href="#email-subject"')
            && $retry['templateFilters'] === ['status'=>'active','q'=>'recall'], 'Email retry and navigation');
        $db->email['status'] = 'draft';
        $count = count($events);
        $stale = screen('?tab=email-templates&template_id=5&result=' . $retry['platformOutcome']['token']);
        check(str_contains($stale['html'], lang('PlatformSettings.changed')) && !str_contains($stale['html'], 'rejected')
            && str_contains($stale['html'], 'value="draft" selected'), 'Retry cannot reactivate a newer draft');
        $request->post['subject'] = 'Edited';
        check(screen($controller->updateEmailTemplate(5))['feedback']['problem'] === 'changed'
            && $db->email['status'] === 'draft', 'Stale email edit blocked');
        $request->post['record_revision'] = Review::email(['id'=>6] + $db->email);
        check(screen($controller->updateEmailTemplate(5))['feedback']['problem'] === 'changed', 'Different template rejected');
        $request->post['record_revision'] = Review::email($db->email);
        $db->fail = 'duplicate';
        $duplicate = screen($controller->updateEmailTemplate(5));
        check(str_contains($duplicate['html'], 'href="#email-slug"') && $duplicate['feedback']['problem'] === 'duplicate',
            'Duplicate template key remains editable');
        $db->fail = '';
        $db->email['body_text'] = 'Different within the same second';
        check(screen($controller->updateEmailTemplate(5))['feedback']['problem'] === 'changed', 'Body comparison');
        $request->post['record_revision'] = Review::email($db->email);
        foreach (['email', 'commit'] as $db->fail) {
            $failure = screen($controller->updateEmailTemplate(5));
            check($failure['feedback']['problem'] === 'failed' && !$failure['platformOutcome']['success']
                && $db->email['status'] === 'draft' && count($events) === $count, 'Failed email update or commit');
        }
        $db->fail = '';
        $saved = screen($controller->updateEmailTemplate(5));
        check($saved['platformOutcome']['success'] && $db->email['subject'] === 'Edited'
            && count($events) === $count + 1 && end($events) === 'email_template_update', 'Reviewed edit saved once');
        echo "$locale platform settings, email, stale saves, validation retries and rollback passed\n";
    }
}
