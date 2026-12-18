<?php
// Synthetic session, redirects and query builder. Run directly without CI bootstrap.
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
    $io = new class {
        public array $post = [], $flash = [];
        function getPost($name) { return $this->post[$name] ?? null; }
        function getFlashdata($key) { return $this->flash[$key] ?? null; }
        function to($url) { check($url === '/settings?tab=alerts', 'redirect'); $this->flash = []; return $this; }
        function with($key, $value) { $this->flash[$key] = $value; return $this; }
    };
    $controller = (new ReflectionClass(App\Controllers\Settings::class))->newInstanceWithoutConstructor();
    $controller->request = $io;
    function render() {
        global $app, $edit, $controller;
        $renderedClinicId = session('active_clinic_id');
        $settingsEdit = $edit;
        extract((new ReflectionMethod($controller, 'communicationsContext'))->invoke($controller, $renderedClinicId, 'alerts'));
        ob_start();
        include $app . 'Views/settings/partials/communications/alerts.php';
        return ob_get_clean();
    }
    function fields($html, $checked = null) {
        preg_match_all('/<input[^>]+name="([^"]+)"\s+value="([01-9]+)"[^>]*>/', $html, $inputs, PREG_SET_ORDER);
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
        foreach (['Studio','UI'] as $group) $labels[$group] = require $app . "Language/$locale/$group.php";
        $state = ['user_id'=>1, 'active_clinic_id'=>7];
        $edit = true;
        $closed = false;
        $attempts = 0;
        $io->flash = [];
        $rows = [];
        foreach ([1,2] as $user) foreach ([7,8] as $clinic) {
            $id = $user * 10 + $clinic;
            $rows[$id] = ['id'=>$id,'user_id'=>$user,'clinic_id'=>$clinic,'status'=>'active','preferences'=>null];
        }
        $rows[17]['preferences'] = '{"other":{"keep":[7]}}';
        $original = $rows;
        if (isset($argv[1])) {
            $mode = $argv[2] ?? 'initial';
            $edit = $mode !== 'viewer';
            if (in_array($mode, ['save','false','reopen'], true)) {
                parse_str(stream_get_contents(STDIN), $io->post);
                $reopen = $mode === 'reopen';
                if ($reopen) $mode = 'save';
                $controller->updateNotifications();
                if ($reopen) $io->flash = [];
            }
            echo render();
            exit;
        }
        $initial = render();
        check(substr_count($initial, 'checked') === 3, 'defaults');
        $off = fields($initial, false);
        check(count($off['preferences']) === 4, 'explicit off');
        $io->post = $off;
        $mode = 'save';
        $controller->updateNotifications();
        check(str_contains(render(), lang('Studio.noticePreferencesSaved')), 'success');
        $io->flash = [];
        check(fields(render()) === $off && json_decode($rows[17]['preferences'])->other->keep === [7], 'reopen');
        $io->post = fields($initial, true);
        foreach (['throw','false','noop'] as $mode) {
            $controller->updateNotifications();
            $retry = render();
            check(str_contains($retry, lang('Studio.alertRetry')) && !str_contains($retry, 'private_marker')
                && fields($retry) === $io->post, 'retry draft');
        }
        $state['user_id'] = 2;
        check(!str_contains(render(), lang('Studio.alertRetry')) && substr_count(render(), 'checked') === 3, 'private retry');
        $state['user_id'] = 1;
        $mode = 'save';
        $controller->updateNotifications();
        check(substr_count(render(), 'checked') === 4, 'retry saved');
        $before = $attempts;
        foreach ([[2,7],[1,8],[2,8]] as [$user,$clinic]) {
            $state = ['user_id'=>$user,'active_clinic_id'=>$clinic];
            check(substr_count(render(), 'checked') === 3 && !str_contains(render(), lang('Studio.noticePreferencesSaved')), 'switch');
            $controller->updateNotifications();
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
            check(isset($io->flash['error']), 'invalid');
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
        $io->flash = [];
        check(fields(render()) === $io->post && substr_count(render(), 'checked') === 1, 'second membership mixed save');
        echo "$locale membership alerts passed\n";
    }
}
