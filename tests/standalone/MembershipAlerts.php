<?php
// Synthetic session, redirects and query builder. Run directly without CI bootstrap.
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}
namespace App\Controllers {
    class BaseController {
        public $request;
        protected function hasPermission($module, $action) {
            return [$module, $action] === ['settings', 'edit'] && $GLOBALS['edit'];
        }
    }
}
namespace App\Models {
    class TenantAwareModel {
        protected object $db;
        function __construct() { $this->db = $GLOBALS['db']; }
        private array $filters = [];
        private string $expression;
        function withoutTenantScope() { return $this; }
        function select($columns) { return $this; }
        function join(...$args) { return $this; }
        function builder() { return $this; }
        function where($key, $value = null, $escape = true) {
            $this->filters[$key] = $value;
            return $this;
        }
        function first() {
            global $rows, $closed;
            $filters = $this->filters;
            $this->filters = [];
            foreach ($rows as $row) {
                if ($filters === ['user_id'=>$row['user_id'], 'clinic_id'=>$row['clinic_id'],
                    'clinic_users.status'=>$row['status'], 'clinics.status'=>$closed ? 'closed' : 'active']) return $row;
            }
            return null;
        }
        function set($key, $sql, $escape) {
            check($key === 'preferences' && !$escape && str_starts_with($sql, 'JSON_SET(COALESCE(preferences, JSON_OBJECT()), '), 'patch');
            $this->expression = $sql;
            return $this;
        }
        function update() {
            global $rows, $mode, $attempts;
            check($this->db->transDepth === 1 && $this->db->locks === ['clinic', 'membership'], 'locked write');
            ++$attempts;
            $f = $this->filters;
            $this->filters = [];
            $row = &$rows[$f['id']];
            check(array_slice($f, 0, 4) === array_diff_key($row, ['preferences'=>true]), 'write scope');
            check(str_contains(implode(' ', array_keys($f)), "clinics.status = 'active'"), 'active clinic');
            if ($mode === 'throw') throw new \RuntimeException('private_marker');
            if ($mode !== 'save') return $mode === 'noop';
            $json = json_decode($row['preferences'] ?? '{}');
            preg_match_all("/'\\$.([a-z_]+)', ([01])/", $this->expression, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $key, $bit]) $json->$key = (int) $bit;
            $row['preferences'] = json_encode($json);
            return true;
        }
    }
}
namespace {
    use App\Models\ClinicUserModel;
    $app = dirname(__DIR__, 2) . '/app/';
    require $app . 'Libraries/StudioContext.php';
    require $app . 'Libraries/FormRetry.php';
    require $app . 'Libraries/RecordRevision.php';
    require $app . 'Libraries/RecordChanged.php';
    require $app . 'Models/ClinicUserModel.php';
    require $app . 'Services/ControlPlaneSubscriptionService.php';
    require $app . 'Controllers/Settings.php';
    function check($ok, $label) { if (!$ok) throw new RuntimeException($label); }
    function session($key = null) { return $key === null ? $GLOBALS['io'] : ($GLOBALS['state'][$key] ?? null); }
    function redirect() { return session(); }
    function csrf_field() { return '<input type="hidden" name="csrf" value="mock">'; }
    function base_url($url) { return $url; }
    function esc($value) { return htmlspecialchars($value); }
    function lang($key) {
        [$group,$name] = explode('.', $key);
        return $GLOBALS['labels'][$group][$name];
    }
    $db = new class {
        public int $transDepth = 0;
        public array $locks = [];
        public ?Closure $intervene = null;
        function transBegin() { $this->locks = []; ++$this->transDepth; return true; }
        function transCommit() { --$this->transDepth; return true; }
        function transRollback() { --$this->transDepth; return true; }
        function transStatus() { return true; }
        function query($sql, $params) {
            check($this->transDepth === 1 && str_ends_with($sql, 'FOR UPDATE'), 'lock');
            if (!$this->locks) {
                check(str_contains($sql, 'FROM clinics ') && $params === [session('active_clinic_id')], 'clinic first');
                $this->locks[] = 'clinic';
                if ($this->intervene) ($this->intervene)();
            } else {
                check(str_contains($sql, 'SELECT id, preferences FROM clinic_users') && $params === [
                    (int) $GLOBALS['io']->post['rendered_membership_id'], session('user_id'), session('active_clinic_id')
                ], 'membership second');
                $this->locks[] = 'membership';
            }
            return $this;
        }
        function getRowArray() {
            if ($this->locks === ['clinic']) return ['id' => session('active_clinic_id')];
            return $GLOBALS['rows'][(int) $GLOBALS['io']->post['rendered_membership_id']];
        }
    };
    $io = new class {
        public array $post = [], $query = [], $temp = [];
        public ?string $token = null, $language = null;
        function getPost($name) { return $this->post[$name] ?? null; }
        function getGet($name) { return $this->query[$name] ?? null; }
        function get($name) { return session($name); }
        function getTempKeys() { return array_keys($this->temp); }
        function setTempdata($key, $data, $ttl) { $this->temp[$key] = $data; }
        function getTempdata($key) { return $this->temp[$key] ?? null; }
        function removeTempdata($key) { unset($this->temp[$key]); }
        function to($url) {
            if (session('global_mode')) {
                check($url === '/settings?tab=alerts', 'global denial');
                $this->token = null;
            } else {
                check(preg_match('~^/settings\?tab=alerts&retry=([a-f0-9]{32})$~D', $url, $match), 'private redirect');
                $this->token = $match[1];
            }
            return $this;
        }
    };
    $controller = (new ReflectionClass(App\Controllers\Settings::class))->newInstanceWithoutConstructor();
    $controller->request = $io;
    function render(?string $token = null, string $tab = 'alerts', ?string $subtab = null) {
        global $app, $edit, $controller, $io;
        $io->query = ['tab'=>$tab, 'subtab'=>$subtab, 'retry'=>$token];
        $renderedClinicId = session('active_clinic_id');
        $settingsEdit = $edit;
        extract((new ReflectionMethod($controller, 'communicationsContext'))->invoke($controller, $renderedClinicId, 'alerts'));
        $io->language = $languageRetry;
        ob_start();
        include $app . 'Views/settings/partials/communications/alerts.php';
        return ob_get_clean();
    }
    function denied(string $token) {
        try {
            render($token);
        } catch (CodeIgniter\Exceptions\PageNotFoundException) {
            return;
        }
        throw new RuntimeException('wrong context or consumed token accepted');
    }
    function fields($html, $checked = null) {
        preg_match_all('/<input[^>]+name="([^"]+)"\s+value="([0-9a-f]+)"[^>]*>/', $html, $inputs, PREG_SET_ORDER);
        $pairs = [];
        foreach ($inputs as [$tag,$name,$value]) {
            if (str_contains($tag, 'checkbox') && !($checked ?? str_contains($tag, 'checked'))) continue;
            $pairs[] = "$name=$value";
        }
        parse_str(implode('&', $pairs), $post);
        return $post;
    }
    $props = (new ReflectionClass(ClinicUserModel::class))->getDefaultProperties();
    check($props['protectFields'] && !in_array('preferences', $props['allowedFields']), 'protected');
    foreach (['en','ar'] as $locale) {
        if (isset($argv[1]) && $argv[1] !== $locale) continue;
        foreach (['Studio','UI','Settings'] as $group) $labels[$group] = require $app . "Language/$locale/$group.php";
        $state = ['user_id'=>1, 'active_clinic_id'=>7];
        $edit = true;
        $closed = false;
        $attempts = 0;
        $io->temp = [];
        $rows = [];
        foreach ([1,2] as $user) foreach ([7,8] as $clinic) {
            $id = $user * 10 + $clinic;
            $rows[$id] = ['id'=>$id,'user_id'=>$user,'clinic_id'=>$clinic,'status'=>'active','preferences'=>null];
        }
        $rows[17]['preferences'] = '{"other":{"keep":[7]}}';
        $original = $rows;
        if (isset($argv[1])) {
            $page = $argv[2] ?? 'initial';
            // Each navigation starts a new process. Replay the original forms, including
            // their revisions, and consume each redirect before the next submission.
            $posts = $page === 'initial' ? [] : json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            check($page !== 'submit' || $posts !== [], 'missing submission');
            foreach ($posts as $index => $body) {
                $mode = $index === 0 ? 'false' : 'save';
                parse_str($body, $io->post);
                $controller->updateNotifications();
                $response = render($io->token);
            }
            $edit = $page !== 'viewer';
            echo $page === 'submit' ? $response : render();
            exit;
        }
        $initial = render();
        check(substr_count($initial, 'checked') === 3, 'defaults');
        $off = fields($initial, false);
        check(count($off['preferences']) === 4, 'explicit off');
        $io->post = $off;
        $mode = 'save';
        $controller->updateNotifications();
        $success = render($io->token);
        check(str_contains($success, lang('Studio.noticePreferencesSaved')) && str_contains($success, 'autofocus'), 'success');
        $savedLanguage = $io->language;
        denied($io->token);
        check(fields(render())['preferences'] === $off['preferences'] && json_decode($rows[17]['preferences'])->other->keep === [7], 'reopen');
        $before = $attempts;
        foreach ([$off['settings_revision'], null, [], ''] as $invalid) {
            $io->post = ['settings_revision' => $invalid] + fields($initial, true);
            $controller->updateNotifications();
            check($attempts === $before && $db->transDepth === 0 && str_contains(render($io->token), lang('Settings.changed')), 'stale or missing');
        }
        $io->post = fields(render(), true);
        $db->intervene = static function () use (&$rows) {
            $rows[17]['preferences'] = '{"email_notifications":1,"other":42,"appointment_created":0,"low_stock_alerts":0}';
        };
        $controller->updateNotifications();
        $db->intervene = null;
        check($attempts === $before && $db->transDepth === 0 && str_contains(render($io->token), lang('Settings.changed')), 'race before lock');
        check(str_contains(render($savedLanguage), lang('Settings.changed')), 'saved choices since superseded');
        $io->post = fields(render(), true);
        $mode = 'false';
        $controller->updateNotifications();
        $rows[17]['preferences'] = '{"email_notifications":0,"other":43,"appointment_created":0,"low_stock_alerts":0}';
        $changed = render($io->token);
        check(str_contains($changed, lang('Settings.changed')) && !str_contains($changed, 'data-recovered')
            && substr_count($changed, 'checked') === 0, 'no rebase after failure');
        $io->post = fields(render(), true);
        foreach (['throw','false','noop'] as $mode) {
            $controller->updateNotifications();
            $retry = render($io->token);
            check(str_contains($retry, lang('Studio.alertRetry')) && !str_contains($retry, 'private_marker')
                && str_contains($retry, 'autofocus') && fields($retry) === $io->post, 'retry draft');
        }
        $allOn = $io->post;
        $controller->updateNotifications();
        $first = $io->token;
        $io->post['preferences']['sms_notifications'] = '0';
        $controller->updateNotifications();
        $second = $io->token;
        check($first !== $second && !str_contains(render(), 'data-recovered'), 'ordinary tab has no draft');
        check(!str_contains(render($first, 'communications', 'alerts'), 'data-recovered')
            && !str_contains(render($first, 'alerts', 'email'), 'data-recovered'), 'only exact tab consumes');
        check(fields(render($second)) === $io->post, 'second tab');
        denied($second);
        foreach (['user_id'=>2, 'active_clinic_id'=>8, 'active_clinic_membership_id'=>99, 'is_impersonating'=>true] as $key=>$value) {
            $originalState = $state;
            $state[$key] = $value;
            denied($first);
            $state = $originalState;
        }
        $temp = $io->temp;
        $io->temp = [];
        denied($first);
        $io->temp = $temp;
        check(fields(render($first)) === $allOn && $io->language && $io->language !== $first, 'first tab and language rotation');
        $rotated = $io->language;
        denied($first);
        $other = $locale === 'en' ? 'ar' : 'en';
        $originalLabels = $labels;
        foreach (array_keys($labels) as $group) $labels[$group] = require $app . "Language/$other/$group.php";
        $translated = render($rotated);
        check(str_contains($translated, lang('Studio.alertRetry')) && fields($translated) === $allOn, 'translated retry');
        $labels = $originalLabels;
        $edit = false;
        $restricted = render($io->language);
        check(str_contains($restricted, lang('Studio.alertUnavailable')) && !str_contains($restricted, 'data-recovered')
            && substr_count($restricted, 'checked') === 0, 'permission lost');
        $edit = true;
        check(!str_contains(render($io->language), 'data-recovered'), 'discarded choices stay discarded');
        $io->post = $allOn;
        $controller->updateNotifications();
        $rows[17]['id'] = 117;
        check(str_contains(render($io->token), lang('Settings.changed')), 'new membership cannot restore old choices');
        $rows[17]['id'] = 17;
        $state['user_id'] = 2;
        check(!str_contains(render(), lang('Studio.alertRetry')) && substr_count(render(), 'checked') === 3, 'private retry');
        $state['user_id'] = 1;
        $mode = 'save';
        $rows[17]['preferences'] = str_replace('43', '44', $rows[17]['preferences']);
        $controller->updateNotifications();
        check(json_decode($rows[17]['preferences'])->other === 44, 'unrelated preference retained');
        check(substr_count(render(), 'checked') === 4, 'retry saved');
        $before = $attempts;
        foreach ([[2,7],[1,8],[2,8]] as [$user,$clinic]) {
            $state = ['user_id'=>$user,'active_clinic_id'=>$clinic];
            check(substr_count(render(), 'checked') === 3 && !str_contains(render(), lang('Studio.noticePreferencesSaved')), 'switch');
            $controller->updateNotifications();
            check(str_contains(render($io->token), lang($clinic === 7 ? 'Studio.alertUnavailable' : 'UI.settingsClinicChanged')), 'wrong membership or clinic');
        }
        $state = ['user_id'=>1,'active_clinic_id'=>7];
        $edit = false;
        check(substr_count(render(), 'disabled') === 4, 'reader');
        $controller->updateNotifications();
        $edit = true;
        foreach (['global_mode','is_impersonating','impersonated_clinic_id'] as $flag) {
            $state[$flag] = true;
            check(!str_contains(render(), '<form'), 'plane');
            $controller->updateNotifications();
            unset($state[$flag]);
        }
        $closed = true;
        $controller->updateNotifications();
        $closed = false;
        $rows[17]['status'] = 'inactive';
        $controller->updateNotifications();
        $rows[17]['status'] = 'active';
        foreach ([null, 'bad', [], ['extra'=>'1'] + $off['preferences'], ['appointment_created'=>[]] + $off['preferences'],
            ['low_stock_alerts'=>'2'] + $off['preferences']] as $bad) {
            $io->post['preferences'] = $bad;
            $controller->updateNotifications();
            $invalid = render($io->token);
            check(str_contains($invalid, lang('Studio.alertInvalid')) && !str_contains($invalid, 'data-recovered')
                && substr_count($invalid, 'checked') === 4, 'invalid');
        }
        $io->post = $off;
        foreach (['{','[]','{"sms_notifications":"wrong"}'] as $bad) {
            $rows[17]['preferences'] = $bad;
            check(!str_contains(render(), '<form'), 'invalid storage');
            $controller->updateNotifications();
        }
        check($attempts === $before && array_slice($rows, 1) === array_slice($original, 1), 'denials');
        $state = ['user_id'=>2,'active_clinic_id'=>8];
        $io->post = fields(render(), false);
        $io->post['preferences']['sms_notifications'] = '1';
        $controller->updateNotifications();
        check(fields(render())['preferences'] === $io->post['preferences'] && substr_count(render(), 'checked') === 1, 'second membership mixed save');
        echo "$locale membership alerts passed\n";
    }
}
