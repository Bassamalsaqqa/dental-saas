<?php
declare(strict_types=1);

// Isolated controller, filter and view checks. No application bootstrap, database or real session.
namespace CodeIgniter\Filters { interface FilterInterface {} }
namespace CodeIgniter\HTTP {
    interface RequestInterface {}
    interface ResponseInterface {}
    class IncomingRequest implements RequestInterface {
        public string $path = 'dashboard', $method = 'GET', $accept = 'text/html';
        public bool $ajax = false;
        public array $post = [];
        public function getUri() { return $this; }
        public function getPath() { return $this->path; }
        public function getMethod() { return $this->method; }
        public function isAJAX() { return $this->ajax; }
        public function getPost($key) { return $this->post[$key] ?? null; }
        public function getGet($key) { return null; }
        public function hasHeader($key) { return $key === 'Accept'; }
        public function getHeaderLine($key) { return $this->accept; }
        public function setLocale($locale) { $GLOBALS['locale'] = $locale; }
    }
}
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound($message = '') { return new self($message); }
    }
}
namespace Config {
    class Database {
        private string $table;
        public static function connect() { return new self(); }
        public function table($table) { $this->table = $table; return $this; }
        public function where($key, $value) { return $this; }
        public function get() { return $this; }
        public function getRowArray() {
            return match ($this->table) {
                'users' => ['active' => 1],
                'clinics' => $GLOBALS['clinic']['status'] === 'active' ? $GLOBALS['clinic'] : null,
            };
        }
    }
}
namespace App\Models {
    class UserModel { public function find($id) { return ['active' => 1]; } }
    class EmptyRows {
        public function withoutTenantScope() { return $this; }
        public function select(...$args) { return $this; }
        public function whereIn(...$args) { return $this; }
        public function where(...$args) { return $this; }
        public function orderBy(...$args) { return $this; }
        public function findAll() { return []; }
    }
    class TenantAwareModel extends EmptyRows {
        public function where(...$args) { check($args === ['clinic_id', 23], 'Subscription target'); return $this; }
        public function first() { return $GLOBALS['sub']; }
    }
    class ClinicModel extends EmptyRows {
        public function find($id) { return $id === 23 ? $GLOBALS['clinic'] : null; }
        public function findAll() { return [$GLOBALS['clinic']]; }
    }
    class ClinicUserModel extends EmptyRows {}
    class PlanModel extends EmptyRows {}
    class SettingsModel extends EmptyRows {}
    class ControlPlaneInvoiceModel extends EmptyRows {}
    class WhatsAppTenantPolicyModel { public function getByClinicForControlPlane($id) { return []; } }
}
namespace App\Libraries {
    class IonAuth {
        public function loggedIn() { return session('user_id') !== null; }
        public function getUserId() { return session('user_id'); }
    }
}
namespace App\Services {
    class ControlPlaneAuditService {
        public function logEvent($name, $context) { $GLOBALS['events'][] = [$name, $context]; }
    }
    class PermissionService { public function isSuperAdmin($id) { return $id === 7 && $GLOBALS['authorized']; } }
    class ClinicService {}
    class ControlPlaneSubscriptionService {}
    class ClinicAdminLifecycleService {
        public const STATE_UNASSIGNED = 'unassigned';
        public function getClinicAdministrators($ids) { return []; }
        public function getClinicAdministrator($id) { return ['admin_user' => null]; }
        public function getEligibleUsersForClinic($id) { return []; }
    }
    class WhatsAppTemplateRegistryService { public function getGlobalConfig() { return []; } }
    class WhatsAppTriggerCatalog {
        public function defaultTriggerToggles() { return []; }
        public function all() { return []; }
    }
    class PlanGuard { public function isFeatureEnabled(...$args) { return false; } }
}
namespace App\Controllers {
    class BaseController {
        public $request;
        protected $permissionService;
        protected function initPermissionService() { $this->permissionService = service('permission'); }
    }
}
namespace {
    use App\Controllers\ControlPlane;
    use App\Controllers\ControlPlane\Clinics;
    use App\Filters\{AuthFilter, TenantFilter, SubscriptionFilter};
    use CodeIgniter\Exceptions\PageNotFoundException;
    use CodeIgniter\HTTP\{IncomingRequest, ResponseInterface};

    if (PHP_SAPI !== 'cli') exit(2);
    set_error_handler(static function (int $level, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $level, $file, $line);
    });
    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    foreach (['Models/ClinicSubscriptionModel', 'Services/LocaleResolverService', 'Controllers/ControlPlane/Clinics',
        'Controllers/ControlPlane', 'Filters/AuthFilter', 'Filters/TenantFilter', 'Filters/SubscriptionFilter'] as $file) {
        require APPPATH . $file . '.php';
    }
    function check(bool $value, string $message): void {
        if (!$value) throw new RuntimeException($message);
    }
    function concealed(callable $action): void {
        try { $action(); } catch (PageNotFoundException $e) { return; }
        throw new RuntimeException('Expected a concealed denial');
    }
    class FakeSession {
        public array $data = [];
        public int $rotations = 0;
        public function get($key) { return $this->data[$key] ?? null; }
        public function set($key, $value = null) {
            $this->data = (is_array($key) ? $key : [$key => $value]) + $this->data;
        }
        public function remove($keys) { foreach ((array) $keys as $key) unset($this->data[$key]); }
        public function regenerate($destroy) { check($destroy === true, 'Rotation'); ++$this->rotations; }
    }
    class FakeResponse implements ResponseInterface {
        public int $status;
        public string $url, $body;
        public bool $private = false;
        public function setStatusCode($status) { $this->status = $status; return $this; }
        public function noCache() { $this->private = true; return $this; }
        public function setBody($value) { $this->body = $value; return $this; }
        public function setJSON($value) { return $this->setBody(json_encode($value)); }
        public function to($url) { $this->url = $url; return $this; }
        public function with(...$args) { return $this; }
    }
    class Renderer {
        private string $content;
        public function extend($name) { $GLOBALS['layout'] = $name; }
        public function section($name) {}
        public function endSection() {}
        public function renderSection($name) { return $name === 'content' ? $this->content : ''; }
        public function render($name, $vars) {
            extract($vars, EXTR_SKIP);
            ob_start();
            require APPPATH . "Views/$name.php";
            if (!empty($impersonation_exit_only)) {
                $this->content = ob_get_clean();
                ob_start();
                require APPPATH . 'Views/layouts/studio_access.php';
            }
            return ob_get_clean();
        }
    }
    function view($name, $vars = [], $options = []) { return (new Renderer())->render($name, $vars); }
    function session($key = null) { return $key === null ? $GLOBALS['session'] : $GLOBALS['session']->get($key); }
    function service($name) {
        return match ($name) {
            'permission' => new App\Services\PermissionService(), 'response' => new FakeResponse(),
            'localeResolver' => new App\Services\LocaleResolverService(), 'session' => session(),
            'language' => $GLOBALS['request'],
        };
    }
    function config($name) {
        return match ($name) {
            'App' => (object) ['defaultLocale' => 'en', 'supportedLocales' => ['en', 'ar']],
            'StudioThemes' => (object) ['enabled' => false],
        };
    }
    function helper($names) {}
    function log_message(...$args) {}
    function redirect() { return new FakeResponse(); }
    function csrf_field() { return '<input type="hidden" name="csrf" value="fixture">'; }
    function asset_version($file) { return 'fixture'; }
    function base_url($path) { return '/' . $path; }
    function clinic_review_label($id, $name) { return "#$id $name"; }
    function esc($value, $context = 'html') { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function lang($key, $args = []) {
        [$group, $label] = explode('.', $key, 2);
        return $GLOBALS['messages'][$GLOBALS['locale']][$group][$label] ?? $key;
    }
    function expectExit(FakeResponse $response): void {
        check($response->status === 404 && $response->private, 'Denied, uncached exit page');
        check($GLOBALS['layout'] === 'layouts/studio_access', 'Public shell only');
        $arabic = session('cp_ui_locale') === 'ar';
        check(str_contains($response->body, $arabic ? 'lang="ar" dir="rtl"' : 'lang="en" dir="ltr"'), 'Reading direction');
        check(str_contains($response->body, $arabic ? 'href="?lang=en"' : 'href="?lang=ar"'), 'Local language switch');
        foreach (['action="/controlplane/impersonation/exit"', 'method="post"', csrf_field(), lang('Studio.returnControlPlane')] as $text) {
            check(str_contains($response->body, $text), 'Missing return action ' . $text);
        }
        foreach (['name="clinic_id"', '/controlplane/enter', 'platform-directory', 'Fixture Clinic'] as $text) {
            check(!str_contains($response->body, $text), 'Unexpected authority or tenant data');
        }
        check(session('global_mode') === false && session('is_impersonating') === true, 'No implicit exit');
    }

    $session = new FakeSession();
    $request = new IncomingRequest();
    $controller = new Clinics();
    $controller->request = $request;
    $directory = new ReflectionMethod($controller, 'buildClinicRows');
    $authorized = true;
    $global = ['user_id' => 7, 'global_mode' => true, 'controlplane_return_clinic_id' => 88];
    $valid = ['id' => 5, 'clinic_id' => 23, 'status' => 'active', 'start_at' => null, 'end_at' => null, 'updated_at' => null];
    $clinic = ['id' => 23, 'name' => 'Fixture Clinic', 'status' => 'active'];
    foreach (['en', 'ar'] as $locale) {
        foreach (['Studio', 'UI'] as $group) $messages[$locale][$group] = require APPPATH . "Language/$locale/$group.php";
        $session->data = $global + ['cp_ui_locale' => $locale];
        $request->post = ['clinic_id' => '23', 'can_impersonate' => true, 'status' => 'active', 'user_id' => 7];
        $request->method = 'POST';
        foreach ([
            ['active', $valid, true], ['suspended', $valid, false], ['inactive', $valid, false],
            ['active', null, false], ['active', ['status' => 'paused'] + $valid, false],
            ['active', ['status' => 'canceled'] + $valid, false], ['active', ['clinic_id' => 42] + $valid, false],
            ['active', ['start_at' => '2999-01-01 00:00:00'] + $valid, false],
            ['active', ['end_at' => '2001-01-01 00:00:00'] + $valid, false],
            ['active', ['end_at' => 'invalid'] + $valid, false],
        ] as [$status, $sub, $allowed]) {
            $clinic['status'] = $status;
            $rows = $directory->invoke($controller, '', 0, '');
            check($rows[0]['can_impersonate'] === $allowed, 'Directory decision');
            $detail = $controller->show(23);
            check(str_contains($detail, 'action="/controlplane/impersonate"') === $allowed, 'Detail decision');
            if ($allowed) continue;
            check(str_contains($detail, esc(lang('UI.settingsUnavailable'))), 'Unavailable entry label');
            $before = [$session->data, $session->rotations, $events];
            concealed(fn() => $controller->impersonate());
            check($before === [$session->data, $session->rotations, $events], 'Denied entry mutated the session or audited success');
        }

        $sub = $valid;
        foreach ([null, 0, -1, '23abc', [23], 99] as $badTarget) {
            $request->post['clinic_id'] = $badTarget;
            concealed(fn() => $controller->impersonate());
        }
        $request->post['clinic_id'] = 23;
        $authorized = false;
        concealed(fn() => $controller->impersonate());
        $authorized = true;
        $session->set('global_mode', 1);
        concealed(fn() => $controller->impersonate());
        $session->set('global_mode', true);

        $events = [];
        $start = $session->rotations;
        check($controller->impersonate()->url === '/dashboard', 'Valid target');
        $entered = $session->data;
        check(session('active_clinic_id') === 23 && session('impersonated_clinic_id') === 23
            && session('is_impersonating') === true && session('global_mode') === false, 'Entered target');
        check($session->rotations === $start + 1 && $events[0][0] === 'clinic_impersonate'
            && $events[0][1]['metadata']['clinic_id'] === 23, 'Entry audit and rotation');

        $request->method = 'GET';
        $tenant = new TenantFilter();
        $standing = new SubscriptionFilter();
        check($tenant->before($request) === null && $standing->before($request) === null, 'Valid entry reaches tenant filters');
        $sub['status'] = 'paused';
        expectExit($standing->before($request));
        $authorized = false;
        concealed(fn() => $standing->before($request));
        $authorized = true;
        $session->set('impersonated_clinic_id', 24);
        concealed(fn() => $standing->before($request));
        $session->set('is_impersonating', false);
        concealed(fn() => $standing->before($request));
        $session->data = $entered;
        $request->accept = 'application/json';
        concealed(fn() => $standing->before($request));
        $request->accept = 'text/html';
        $request->path = '/api/search/patients';
        check(AuthFilter::impersonationExitPage($request) === null, 'No API exit UI');
        $request->path = 'dashboard';

        $clinic['status'] = 'suspended';
        $request->ajax = true;
        $denied = $tenant->before($request);
        check($denied->status === 403 && str_contains($denied->body, 'tenant_context_forbidden'), 'Existing AJAX denial');
        $request->ajax = false;
        expectExit((new AuthFilter())->before($request));
        $session->data = $entered;
        expectExit($tenant->before($request));
        check(session('active_clinic_id') === null, 'Inactive clinic identity removed');
        $authorized = false;
        concealed(fn() => (new AuthFilter())->before($request));
        concealed(fn() => (new ControlPlane())->exitImpersonation());
        $authorized = true;
        check($session->rotations === $start + 1 && count($events) === 1, 'Denied pages never change mode or audit success');
        check((new ControlPlane())->exitImpersonation()->url === '/controlplane/dashboard', 'Audited return route');
        check(session('global_mode') === true && session('active_clinic_id') === null && session('is_impersonating') === null
            && session('impersonated_clinic_id') === null && session('controlplane_return_clinic_id') === 88
            && $session->rotations === $start + 2 && $events[1][0] === 'impersonation_end', 'Exit and return context');
        $session->data = ['user_id' => 5, 'global_mode' => false, 'active_clinic_id' => 23];
        check($tenant->before($request)->url === '/clinic/select', 'Normal membership still uses selector');
    }
    echo "Control Plane clinic entry, denial and audited exit EN/AR passed\n";
}
