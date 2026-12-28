<?php
declare(strict_types=1);

// Isolated controller, filter and view checks. No application bootstrap, database or real session.
namespace CodeIgniter\Filters { interface FilterInterface {} }
namespace CodeIgniter\Database\Exceptions { class DatabaseException extends \RuntimeException {} }
namespace CodeIgniter\HTTP {
    interface RequestInterface {}
    interface ResponseInterface {}
    class IncomingRequest implements RequestInterface {
        public string $path = 'dashboard', $method = 'GET', $accept = 'text/html';
        public bool $ajax = false;
        public array $post = [], $query = [];
        public function getUri() { return $this; }
        public function getPath() { return $this->path; }
        public function getMethod() { return $this->method; }
        public function isAJAX() { return $this->ajax; }
        public function getPost($key) { return $this->post[$key] ?? null; }
        public function getGet($key) { return $this->query[$key] ?? null; }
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
        public function where(...$args) {
            $winner = str_contains($args[0], 'candidate.clinic_id = clinic_subscriptions.clinic_id')
                && str_contains($args[0], "COALESCE(end_at, '9999-12-31') DESC, candidate.id DESC LIMIT 1");
            check($args === ['clinic_id', $GLOBALS['clinic']['id']] || $winner, 'Subscription target');
            return $this;
        }
        public function whereIn(...$args) { check($args === ['clinic_id', [23]], 'Directory scope'); return $this; }
        public function findAll() { return $GLOBALS['sub'] ? [$GLOBALS['sub']] : []; }
        public function first() {
            $GLOBALS['reads'][] = 'standing';
            if ($GLOBALS['sub'] instanceof \Throwable) throw $GLOBALS['sub'];
            return $GLOBALS['sub'];
        }
    }
    class ClinicModel extends EmptyRows {
        public function find($id) {
            $GLOBALS['reads'][] = 'clinic';
            return $id === $GLOBALS['clinic']['id'] ? $GLOBALS['clinic'] : null;
        }
        public function findAll() { return [$GLOBALS['clinic']]; }
    }
    class ClinicUserModel extends EmptyRows {
        public function getMembership($actor, $clinic) {
            $GLOBALS['reads'][] = 'membership';
            $GLOBALS['lookups'][] = [$actor, $clinic];
            if ($GLOBALS['member'] instanceof \Throwable) throw $GLOBALS['member'];
            return $GLOBALS['member'];
        }
    }
    class NotificationModel extends EmptyRows {
        private array $filters = [];
        public function select(...$args) {
            check($args === ['id, created_at, failure_reason'], 'No recipient or payload in support read');
            return $this;
        }
        public function where(...$args) { $this->filters[$args[0]] = $args[1]; return $this; }
        public function findAll($limit = null) {
            check($limit === 100 && $this->filters['clinic_id'] === 23 && $this->filters['status'] === 'failed', 'Bounded clinic failures');
            return array_values(array_filter($GLOBALS['queue'], fn($row) => !isset($this->filters['id']) || $this->filters['id'] === $row['id']));
        }
    }
    class PlanModel extends EmptyRows {}
    class SettingsModel extends EmptyRows {}
    class ControlPlaneInvoiceModel extends EmptyRows {
        public function getInvoicesWithClinic($filters) { check($filters === ['clinic_id'=>23], 'Invoice scope'); return []; }
    }
    class WhatsAppTenantPolicyModel { public function getByClinicForControlPlane($id) { return []; } }
}
namespace App\Libraries {
    class IonAuth {
        public function update(...$args) { throw new \RuntimeException('Unexpected account change'); }
        public function loggedIn() { return session('user_id') !== null; }
        public function getUserId() { return session('user_id'); }
    }
}
namespace App\Services {
    class ControlPlaneAuditService {
        public function logEvent($name, $context) { $GLOBALS['events'][] = [$name, $context]; }
    }
    class PermissionService {
        public function isSuperAdmin($id) { return in_array($id, [7, 8], true) && $GLOBALS['authorized']; }
        public function getTenantRoleId($actor, $clinic) {
            $GLOBALS['reads'][] = 'role';
            check([$actor, $clinic] === [7, 23], 'Only check the current membership');
            if ($GLOBALS['role'] instanceof \Throwable) throw $GLOBALS['role'];
            return $GLOBALS['role'];
        }
    }
    class ControlPlaneSubscriptionService {
        public static function positiveId($value): int {
            return is_int($value) || is_string($value)
                ? (filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0) : 0;
        }
        public function startSubscription(...$args) { return ['success'=>false, 'code'=>'stale_state']; }
        public function extendSubscription(...$args) { return ['success'=>true, 'code'=>'extended']; }
        public function cancelSubscription(...$args) { return ['success'=>false, 'code'=>'commit_uncertain']; }
        public function normalizeDateTime($date, $zone) {
            return $zone === 'UTC' && $date !== 'invalid' ? str_replace('T', ' ', $date) : null;
        }
        public function updateSubscriptionDates($clinic, $start, $end, $actor, ...$args) {
            check($clinic === 23 && $actor === 7 && $start > $end, 'Synthetic reversed UTC range');
            return ['success'=>false, 'code'=>'invalid_dates'];
        }
        public function replacementReview(int $id): array {
            return ['current' => (new \App\Models\ClinicSubscriptionModel())->getNormalizedSubscription($id),
                'replacements' => [], 'revision' => str_repeat('a', 64)];
        }
        public function clinicStatusReview(array $clinic, array $review): array {
            return array_fill_keys(['suspend', 'reactivate', 'terminate'], $review['revision']);
        }
    }
    class ClinicAdminLifecycleService {
        public const STATE_UNASSIGNED = 'unassigned';
        public function getClinicAdministrators($ids) { return []; }
        public function getClinicAdministrator($id) { return ['admin_user' => $GLOBALS['administrator'] ?? null]; }
        public function getEligibleUsersForClinic($id) { return []; }
        public function administratorReviews($admins, $candidates, $accounts) { return []; }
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
    use App\Services\PlatformClinicPreview;
    use CodeIgniter\Exceptions\PageNotFoundException;
    use CodeIgniter\HTTP\{IncomingRequest, ResponseInterface};

    if (PHP_SAPI !== 'cli') exit(2);
    set_error_handler(static function (int $level, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $level, $file, $line);
    });
    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    foreach (['Services/SettingsService', 'Libraries/PlatformSettingsReview', 'Services/PlatformPlanEditor', 'Libraries/ImpersonationVisit', 'Libraries/FormRetry', 'Libraries/PlatformFormResult', 'Services/PlatformAccountResult',
        'Libraries/RecordChanged', 'Services/PlatformAccountReview', 'Services/PlatformAccountActions', 'Libraries/WhatsAppNavigation', 'Services/WhatsAppWorkflowService', 'Services/WhatsAppPolicyEditor', 'Models/ClinicSubscriptionModel', 'Services/LocaleResolverService', 'Controllers/ControlPlane/Clinics',
        'Services/ClinicService', 'Services/PlatformClinicPreview', 'Controllers/ControlPlane/Entry', 'Controllers/ControlPlane',
        'Libraries/StudioContext', 'Libraries/PlatformNavigation',
        'Filters/AuthFilter', 'Filters/TenantFilter', 'Filters/SubscriptionFilter'] as $file) {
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
        private array $temporary = [];
        public function getTempKeys() { return array_keys($this->temporary); }
        public function setTempdata($key, $value, $ttl) { $this->temporary[$key] = $value; }
        public function getTempdata($key) { return $this->temporary[$key] ?? null; }
        public function removeTempdata($key) { unset($this->temporary[$key]); }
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
        public array $flash = [];
        public function with(...$args) { $this->flash[$args[0]] = $args[1]; return $this; }
    }
    class Renderer {
        private string $content = '';
        public function extend($name) { $GLOBALS['layout'] = $name; }
        public function section($name) {}
        public function endSection() {}
        public function renderSection($name) { return $name === 'content' ? $this->content : ''; }
        public function render($name, $vars) {
            if ($name === 'control_plane/clinic_detail') $GLOBALS['switchToken'] = $vars['platformOutcome']['token'] ?? null;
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
            'permission' => empty($GLOBALS['missingPermissionService']) ? new App\Services\PermissionService() : null,
            'response' => new FakeResponse(),
            'localeResolver' => new App\Services\LocaleResolverService(), 'session' => session(),
            'language' => $GLOBALS['request'],
        };
    }
    function withoutPermissionService(callable $render): string {
        $GLOBALS['missingPermissionService'] = true;
        try {
            return $render();
        } finally {
            unset($GLOBALS['missingPermissionService']);
        }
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
    function base_url($path = '') { return '/' . $path; }
    function csrf_token() { return 'csrf'; }
    function csrf_hash() { return 'fixture'; }
    function csrf_header() { return 'X-CSRF'; }
    function uri_string() { return 'controlplane/dashboard'; }
    function current_url() {
        return new class {
            public function addQuery($key, $value) { return base_url(uri_string()) . "?$key=$value"; }
        };
    }
    function clinic_review_label($id, $name) { return "#$id $name"; }
    function esc($value, $context = 'html') { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function lang($key, $args = []) {
        [$group, $label] = explode('.', $key, 2);
        return $GLOBALS['messages'][$GLOBALS['locale']][$group][$label] ?? $key;
    }
    function platformToolbar(bool $admin = true): string {
        return view('layouts/studio_control_plane', [
            'locale' => $GLOBALS['locale'], 'is_super_admin' => $admin,
            'user' => ['first_name' => 'Test', 'last_name' => 'Operator'],
        ]);
    }
    function switchForm(string $html, string $action): array {
        check(preg_match('~<form action="/controlplane/'.$action.'" method="post"[^>]*>(.*?)</form>~s', $html, $form)
            && str_contains($form[1], csrf_field())
            && preg_match('~name="rendered_context" value="([a-f0-9]{64})"~', $form[1], $field),
            'Expected CSRF and rendered context on platform '.$action);
        return ['rendered_context' => $field[1]];
    }
    function staleSwitch(ControlPlane $switch, string $action, array $fields): void {
        global $session, $events, $lookups;
        $before = [$session->data, $session->rotations, $events, $lookups];
        $switch->request->post = $fields;
        $response = $switch->$action();
        check($response->url === ($action === 'enter' ? '/controlplane' : '/controlplane/dashboard')
            && ($response->flash['platformSwitchChanged'] ?? false) === true
            && $before === [$session->data, $session->rotations, $events, $lookups],
            'Stale '.$action.' must request review without changing clinic, mode or audit');
    }
    function exitForm(string $html): array {
        check(preg_match('~<form action="/controlplane/impersonation/exit" method="post"[^>]*>(.*?)</form>~s', $html, $form)
            && str_contains($form[1], csrf_field()) && str_contains($form[1], lang('Studio.returnControlPlane'))
            && preg_match('~<input type="hidden" name="impersonation_visit" value="([a-f0-9]{32})"~', $form[1], $field),
            'Expected a visible return action with CSRF and visit identity');
        return ['impersonation_visit' => $field[1]];
    }
    function submitExit(array $fields): FakeResponse {
        $exit = new ControlPlane();
        $exit->request = new IncomingRequest();
        $exit->request->method = 'POST';
        $exit->request->post = $fields;
        return $exit->exitImpersonation();
    }
    function rejectExit(array $fields): void {
        global $session, $events;
        $before = [$session->data, $session->rotations, $events];
        concealed(fn() => submitExit($fields));
        check($before === [$session->data, $session->rotations, $events], 'Denied exit changed session or audit');
    }
    function expectExit(FakeResponse $response): array {
        check($response->status === 404 && $response->private, 'Denied, uncached exit page');
        check($GLOBALS['layout'] === 'layouts/studio_access', 'Public shell only');
        $arabic = session('cp_ui_locale') === 'ar';
        check(str_contains($response->body, $arabic ? 'lang="ar" dir="rtl"' : 'lang="en" dir="ltr"'), 'Reading direction');
        check(str_contains($response->body, $arabic ? 'href="?lang=en"' : 'href="?lang=ar"'), 'Local language switch');
        foreach (['name="clinic_id"', '/controlplane/enter', 'platform-directory', 'Fixture Clinic'] as $text) {
            check(!str_contains($response->body, $text), 'Unexpected authority or tenant data');
        }
        check(session('global_mode') === false && session('is_impersonating') === true, 'No implicit exit');
        return exitForm($response->body);
    }

    $session = new FakeSession();
    $request = new IncomingRequest();
    $controller = new Clinics();
    $controller->request = $request;
    $entry = new App\Controllers\ControlPlane\Entry();
    $entry->request = $request;
    $directory = new ReflectionMethod($controller, 'buildClinicRows');
    $authorized = true;
    $global = ['user_id' => 7, 'global_mode' => true, 'controlplane_return_clinic_id' => 88];
    $valid = ['id' => 5, 'clinic_id' => 23, 'status' => 'active', 'start_at' => null, 'end_at' => null, 'updated_at' => null];
    $clinic = ['id' => 23, 'name' => 'Fixture Clinic', 'status' => 'active'];
    foreach (['en', 'ar'] as $locale) {
        foreach (['Studio', 'UI', 'PlatformAccount', 'SubscriptionReview'] as $group) $messages[$locale][$group] = require APPPATH . "Language/$locale/$group.php";
    }
    foreach (['en', 'ar'] as $locale) {
        $session->data = $global;
        $setup = view('control_plane/onboarding/create_clinic', [
            'plans'=>[['id'=>4, 'name'=>'Starter', 'status'=>'active', 'limits_json'=>'{}', 'features_json'=>'{}']],
            'errors'=>[], 'problem'=>null, 'clinicDefaults'=>App\Libraries\PlatformSettingsReview::DEFAULTS['Defaults'],
            'draft'=>['default_currency'=>'JOD', 'default_timezone'=>'Asia/Amman'],
        ]);
        check(str_contains($setup, 'value="JOD" selected') && str_contains($setup, 'value="Asia/Amman" selected')
            && str_contains($setup, lang('Studio.pcSetupHelp')) && str_contains($setup, 'data-onboarding-review="default_currency"'),
            'Retain reviewed time zone and currency on retry');
        $clinic['status'] = 'active';
        $sub = ['end_at'=>'2020-01-01 00:00:00'] + $valid;
        $queue = [
            ['id'=>3, 'created_at'=>'2021-01-02', 'failure_reason'=>'CHANNEL_NOT_READY_AT_DISPATCH'],
            ['id'=>2, 'created_at'=>'2021-01-01', 'failure_reason'=>'PRIVATE DETAILS'],
        ];
        $snapshot = [$sub, $queue];
        $reads = $events = [];
        $request->post = ['action'=>'start'];
        $support = $controller->support(23);
        $visit = session('platform_review');
        check($visit['operator'] === 7 && $visit['clinic'] === 23 && $visit['expires'] > time()
            && session('global_mode') && !session('active_clinic_id') && !session('is_impersonating')
            && str_contains($support, lang('Studio.pcReviewChannel')) && !str_contains($support, 'PRIVATE DETAILS')
            && str_contains($support, csrf_field()), 'Expired review stays redacted and outside tenant mode');
        $request->post = ['action'=>'check','case'=>$locale === 'ar' ? '٣' : '3','visit'=>$visit['id']];
        $result = $controller->support(23);
        check(str_contains($result, '#3 ·') && !str_contains($result, '#2 ·'), 'Exact failed message');
        concealed(fn() => $controller->support(24));
        $session->set('user_id', 8);
        concealed(fn() => $controller->support(23));
        $session->set('user_id', 7);
        $authorized = false;
        concealed(fn() => $controller->support(23));
        $authorized = true;
        $clinic['status'] = 'suspended';
        concealed(fn() => $controller->support(23));
        $clinic['status'] = 'active';
        $session->set('platform_review', ['expires'=>time()] + $visit);
        concealed(fn() => $controller->support(23));
        $session->set('platform_review', $visit);
        $request->post['action'] = 'end';
        check($controller->support(23)->url === '/controlplane/clinics/23#clinic-access' && !session('platform_review')
            && array_column($events, 0) === ['clinic_support_start','clinic_support_check','clinic_support_end']
            && $events[2][1]['metadata']['visit_id'] === hash('sha256', $visit['id']) && [$sub, $queue] === $snapshot, 'Audited exit, unchanged standing and queue');
        concealed(fn() => $controller->support(23));
        $request->post = [];
        $session->data = ['user_id'=>7, 'global_mode'=>false, 'active_clinic_id'=>'23', 'active_clinic_membership_id'=>13];
        $sub = $valid;
        $role = 4;
        $member = ['id'=>13, 'user_id'=>7, 'clinic_id'=>23, 'role_id'=>$role, 'status'=>'active', 'clinic_name'=>'عيادة <Test>'];
        $reads = $lookups = $events = [];
        $before = $session->data;
        check(!str_contains(platformToolbar(), '&lt;Test&gt;') && !$reads, 'No global preview outside global mode');
        $page = withoutPermissionService(fn() => $entry->index());
        check($reads === ['membership', 'role', 'standing'], 'One scoped check per entry dependency');
        check(str_contains($page, '<bdi dir="ltr">#23</bdi> <bdi>عيادة &lt;Test&gt;</bdi>')
            && str_contains($page, lang('Studio.platformEnterHelp')) && str_contains($page, lang('Studio.deskStay'))
            && !str_contains($page, 'name="clinic_id"') && $session->data === $before
            && $lookups === [[7, 23]], 'Entry identifies only the verified clinic without changing context');
        $switch = new ControlPlane();
        $switch->request = new IncomingRequest();
        $switch->request->method = 'POST';
        $entryFields = switchForm($page, 'enter');
        $session->set('active_clinic_id', 24);
        staleSwitch($switch, 'enter', $entryFields);
        $session->data = $before;
        staleSwitch($switch, 'enter', []);
        $switch->request->post = $entryFields;
        check($switch->enter()->url === '/controlplane/dashboard', 'Switch to platform');
        $reads = [];
        check(!str_contains(platformToolbar(false), '&lt;Test&gt;') && !$reads, 'No preview without platform authority');
        $saved = $session->data;
        foreach ([['user_id' => null], ['controlplane_return_clinic_id' => null], ['is_impersonating' => 1],
            ['controlplane_return_clinic_id' => '23abc'], ['impersonated_clinic_id' => 23]] as $invalid) {
            $session->data = $invalid + $saved;
            $header = platformToolbar();
            check(!$reads && !str_contains($header, '#23') && !str_contains($header, '&lt;Test&gt;')
                && str_contains($header, 'action="/controlplane/exit"'), 'Unverified return context skips every read');
        }
        $session->data = $saved;
        $header = withoutPermissionService(fn() => platformToolbar());
        check($reads === ['membership', 'role', 'standing'], 'One scoped check per exit dependency');
        check(str_contains($header, '<span>'.lang('UI.cpExitControlPlane').'</span>')
            && str_contains($header, 'aria-describedby="platform-exit-target"')
            && str_contains($header, '<bdi dir="ltr">#23</bdi>') && str_contains($header, 'عيادة &lt;Test&gt;')
            && str_contains($header, 'action="/controlplane/exit" method="post"') && str_contains($header, csrf_field())
            && !str_contains($header, 'name="clinic_id"') && $lookups === [[7, 23], [7, 23]], 'Full exit label and current return destination');
        $exitFields = switchForm($header, 'exit');
        $session->set('controlplane_return_clinic_id', 24);
        staleSwitch($switch, 'exit', $exitFields);
        $session->data = $saved;
        staleSwitch($switch, 'exit', []);
        staleSwitch($switch, 'exit', ['rendered_context' => [$exitFields['rendered_context']]]);
        $switch->request->post = $exitFields;
        check($switch->exit()->url === '/dashboard' && session('active_clinic_id') === 23
            && session('active_clinic_membership_id') === 13 && session('controlplane_return_clinic_id') === null
            && array_column($events, 0) === ['surface_get', 'global_enter', 'global_exit'], 'Audited return to verified membership');
        $events = [];
        staleSwitch($switch, 'enter', $entryFields);
        $switch->request->post = switchForm($entry->index(), 'enter');
        check($switch->enter()->url === '/controlplane/dashboard', 'Fresh visit may reenter');
        $role = null;
        $reads = [];
        $header = platformToolbar();
        check($reads === ['membership', 'role'], 'Revoked role skips standing');
        check(str_contains($header, lang('Studio.platformClinicUnavailable')) && !str_contains($header, '#23')
            && !str_contains($header, '&lt;Test&gt;'), 'Revoked role hides the return clinic');
        $role = new Error('Call to a member function getRowArray() on bool');
        $header = platformToolbar();
        check(str_contains($header, lang('Studio.platformClinicUnconfirmed')) && !str_contains($header, '#23')
            && str_contains($header, 'action="/controlplane/exit"') && str_contains($header, csrf_field()),
            'Failed non-debug query preserves a usable exit');
        $role = 4;
        $sub['status'] = 'paused';
        $header = platformToolbar();
        check(!str_contains($header, '#23') && !str_contains($header, '&lt;Test&gt;')
            && str_contains($header, lang('Studio.platformClinicUnavailable')), 'No promise of selection or access for paused clinic');
        $sub = $valid;
        $member['user_id'] = 8;
        $reads = [];
        check(!str_contains(platformToolbar(), '&lt;Test&gt;') && $reads === ['membership'], 'Mismatched membership stops the preview');
        $member = new CodeIgniter\Database\Exceptions\DatabaseException('private details');
        $header = platformToolbar();
        check(str_contains($header, lang('Studio.platformClinicUnconfirmed')) && !str_contains($header, 'private details')
            && str_contains($header, 'action="/controlplane/exit"'), 'Read failure preserves exit without leaking details');
        $member = PageNotFoundException::forPageNotFound();
        concealed(fn() => PlatformClinicPreview::forSession());
        $member = null;
        $header = platformToolbar();
        check(!str_contains($header, '#23') && !str_contains($header, '&lt;Test&gt;')
            && str_contains($header, lang('Studio.platformClinicSelection')), 'Lost membership gives no saved clinic details');
        $switch->request->post = switchForm($header, 'exit');
        check($switch->exit()->url === '/clinic/select' && array_column($events, 0) === ['surface_get', 'global_enter', 'global_exit'],
            'Selector fallback and audited transitions');
        $lookups = [];
        foreach ([null, '23abc', [23], true, -1] as $candidate) {
            $session->set('active_clinic_id', $candidate);
            $page = $entry->index();
            $help = $candidate === null ? 'Studio.platformSelectHelp' : 'Studio.platformClinicUnconfirmed';
            check(!$lookups && !str_contains($page, '#23') && str_contains($page, lang($help))
                && str_contains($page, 'href="/clinic/select"'), 'No identity from malformed or absent context');
        }
        // A different tab left the operator without a clinic. Review, then retry both directions.
        $session->data = ['global_mode'=>false, 'user_id'=>7, 'controlplane_return_clinic_id'=>23,
            'controlplane_return_clinic_role_id'=>4, 'controlplane_return_membership_id'=>13];
        staleSwitch($switch, 'enter', $entryFields);
        $session->set('platformSwitchChanged', true);
        $page = $entry->index();
        check(str_contains($page, lang('Studio.submissionChanged')) && str_contains($page, 'role="alert"'),
            'Stale entry asks for review');
        $switch->request->post = switchForm($page, 'enter');
        $session->remove('platformSwitchChanged');
        check($switch->enter()->url === '/controlplane/dashboard' && session('controlplane_return_clinic_id') === null
            && session('controlplane_return_clinic_role_id') === null && session('controlplane_return_membership_id') === null,
            'No clinic entry clears the former return destination');
        staleSwitch($switch, 'exit', $exitFields);
        $session->set('platformSwitchChanged', true);
        $header = platformToolbar();
        check(str_contains($header, lang('Studio.submissionChanged')) && str_contains($header, 'role="alert"')
            && str_contains($header, lang('Studio.platformClinicSelection')), 'Stale exit keeps the current destination available');
        $switch->request->post = switchForm($header, 'exit');
        check($switch->exit()->url === '/clinic/select' && !$lookups, 'Reviewed exit without a clinic skips membership lookup');
        $session->data = $global + ['cp_ui_locale' => $locale];
        $administrator = ['id' => 97, 'email' => 'new@example.test'];
        foreach ([[], ['expected_admin_id'=>'84', 'expected_email'=>'new@example.test'],
            ['expected_admin_id'=>'97', 'expected_email'=>'previous@example.test']] as $stale) {
            $request->post = $stale + ['password'=>str_repeat('x', 15)];
            $denied = $controller->resetAdminPassword(23);
            check($denied->flash === [] && preg_match('~^/controlplane/clinics/23\?result=([a-f0-9]{32})$~D', $denied->url, $match),
                'Administrator feedback belongs to the submitting tab');
            $result = App\Services\PlatformAccountResult::take('controlplane/clinics/23', $match[1], 97);
            check($result['error'] === lang('PlatformAccount.administrator'), 'Revalidate the exact administrator');
        }
        $path = 'controlplane/clinics/23';
        $token = App\Services\PlatformAccountResult::issue($path, true, 'Studio.pcPasswordDone', ['new@example.test'], 97);
        $unavailable = lang('PlatformAccount.resultUnavailable');
        foreach (['controlplane/clinics/24', 'controlplane/users/97'] as $other) {
            check(App\Services\PlatformAccountResult::take($other, $token, 97)['error'] === $unavailable,
                'A different page cannot claim the clinic password result');
        }
        $result = App\Services\PlatformAccountResult::take($path, $token, 97);
        check($result['success'] === lang('Studio.pcPasswordDone'), 'The intended page receives the password result');
        check(App\Services\PlatformAccountResult::take($path, $token, 97)['error'] === $unavailable, 'No result replay');
        check(App\Services\PlatformAccountResult::take($path, $result['token'], 98)['error'] === $unavailable,
            'A language switch cannot attribute the previous reset to a new administrator');
        foreach ([$path, 'controlplane/users/97'] as $surface) {
            $feedback = App\Services\PlatformAccountResult::administratorChange($surface, 23, 97,
                ['success'=>false, 'code'=>'stale_state']);
            check(!$feedback->flash && preg_match('~^/'.$surface.'\?result=([a-f0-9]{32})$~D', $feedback->url, $match),
                'Administrator change returns to its record');
            $result = App\Services\PlatformAccountResult::take($surface, $match[1]);
            check(!$result['success'] && str_contains($result['error'], '#23') && str_contains($result['error'], '#97')
                && str_contains($result['error'], lang('UI.adminReviewChanged')), 'Stale administrator feedback identifies both records');
            check(App\Services\PlatformAccountResult::take($surface, $match[1])['error'] === $unavailable, 'Stale result is single use');
        }
        $feedback = App\Services\PlatformAccountResult::administratorChange($path, 23, 97,
            ['success'=>true, 'code'=>'admin_replaced']);
        check(App\Services\PlatformAccountResult::take($path, substr($feedback->url, -32), 98)['error'] === $unavailable,
            'A transfer result cannot describe a later administrator');
        unset($administrator);

        $sub = $valid;
        $request->post = ['start_at'=>'not-a-date'];
        $tabs = [];
        foreach (['startSubscription'=>'SubscriptionReview.retry', 'extendSubscription'=>'UI.subscriptionCode_extended',
            'cancelSubscription'=>'UI.subscriptionCode_commit_uncertain', 'updateSubscriptionDates'=>'UI.subscriptionCode_invalid_dates'] as $method=>$label) {
            $reply = $controller->$method(23);
            check(!$reply->flash && preg_match('~^/controlplane/clinics/23\?section=subscription&result=([a-f0-9]{32})#clinic-subscription$~D', $reply->url, $match),
                "$method returns to the subscription with a private result");
            $tabs[$label] = ['section'=>'subscription', 'result'=>$match[1]];
        }
        $request->query = ['section'=>'whatsapp'] + reset($tabs);
        check(str_contains($controller->show(23), esc(lang('Studio.commandUnknown'))), 'Policy cannot consume a subscription result');
        $session->set('user_id', 8);
        $request->query = reset($tabs);
        check(str_contains($controller->show(23), esc(lang('Studio.commandUnknown'))), 'Another operator cannot claim a result');
        $session->set('user_id', 7);
        foreach (array_reverse($tabs) as $label=>$query) {
            $request->query = $query;
            $detail = $controller->show(23);
            $role = $label === 'UI.subscriptionCode_extended' ? 'status' : 'alert';
            check(substr_count($detail, 'role="'.$role.'">'.esc(lang($label))) === 1, "$locale independent $label");
            $next = $switchToken;
            check(str_contains($controller->show(23), esc(lang('Studio.commandUnknown'))), 'A used URL cannot repeat an outcome');
            check($switchToken === null && $next && $next !== $query['result'], 'Only a valid result rotates the language link');
            $request->query['result'] = $next;
            $original = $locale;
            $request->setLocale($original === 'ar' ? 'en' : 'ar');
            check(str_contains($controller->show(23), esc(lang($label))), "$locale localized $label after switch");
            $request->setLocale($original);
        }
        $request->post = ['start_at'=>'2030-08-01T15:20:31', 'end_at'=>'2030-07-01T12:00:00',
            'time_basis'=>'UTC', 'expected_subscription_id'=>'5', 'expected_updated_at'=>'__NULL__',
            'expected_start_at'=>'__NULL__', 'expected_end_at'=>'__NULL__'];
        $reply = $controller->updateSubscriptionDates(23);
        check(preg_match('/result=([a-f0-9]{32})#/', $reply->url, $match) === 1, 'Date retry token');
        $request->query = ['section'=>'subscription', 'result'=>$match[1]];
        $detail = $controller->show(23);
        foreach (['start_at', 'end_at'] as $field) {
            check(substr_count($detail, 'value="'.$request->post[$field].'"') === 1
                && str_contains($detail, 'name="expected_'.$field.'" value="__NULL__"'), 'Only date inputs retain the rejected range');
        }
        $request->query['result'] = $switchToken;
        $sub['updated_at'] = '2026-12-27 12:34:56';
        $changed = $controller->show(23);
        check(!str_contains($changed, $request->post['start_at']) && str_contains($changed, esc(lang('UI.subscriptionCode_stale_state'))),
            'A stale date draft cannot move to a new revision');
        $sub = $valid;
        foreach (['start_at'=>'end_at', 'end_at'=>'start_at'] as $bad=>$good) {
            $saved = $request->post[$bad];
            $request->post[$bad] = 'invalid';
            $reply = $controller->updateSubscriptionDates(23);
            check(preg_match('/result=([a-f0-9]{32})#/', $reply->url, $match) === 1, 'Malformed endpoint token');
            $request->query = ['section'=>'subscription', 'result'=>$match[1]];
            $detail = $controller->show(23);
            check(substr_count($detail, 'value="'.$request->post[$good].'"') === 1 && !str_contains($detail, 'value="invalid"'),
                'Keep the other edited endpoint when a date cannot be normalized');
            $request->post[$bad] = $saved;
        }
        $request->query = [];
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
        rejectExit([]);
        $first = exitForm(view('components/studio_impersonation_banner', ['studioImpersonating' => true, 'clinic' => $clinic]));
        $reads = [];
        concealed(fn() => PlatformClinicPreview::forSession('wrong-visit'));
        check(!$reads && $session->data === $entered, 'Invalid visit binding denied before any read');
        $visitPage = $entry->index();
        check($reads === ['clinic', 'standing'], 'Visit uses only its own clinic and standing');
        check(exitForm($visitPage) === $first && str_contains($visitPage, 'Fixture Clinic') && str_contains($visitPage, '#23')
            && !str_contains($visitPage, '#88') && !str_contains($visitPage, lang('Studio.platformEnterHelp')) && !$lookups,
            'Entry identifies the bound visit separately from the return membership');
        check(array_pop($events)[0] === 'surface_get', 'Visit entry GET audit');
        $sub = new CodeIgniter\Database\Exceptions\DatabaseException('private details');
        $failedVisit = $entry->index();
        check(exitForm($failedVisit) === $first && !str_contains($failedVisit, 'private details')
            && !str_contains($failedVisit, 'Fixture Clinic') && !str_contains($failedVisit, '#23')
            && $session->data === $entered, 'Standing read failure keeps the bound exit only');
        check(array_pop($events)[0] === 'surface_get', 'Failed preview GET audit');
        $sub = $valid;
        rejectExit(['impersonation_visit' => [$first['impersonation_visit']]]);
        $session->set('user_id', 8);
        rejectExit($first);
        $session->set(['user_id' => 7, 'impersonated_clinic_id' => 24, 'active_clinic_id' => 24]);
        rejectExit($first);
        $session->data = $entered;

        $request->method = 'GET';
        $tenant = new TenantFilter();
        $standing = new SubscriptionFilter();
        check($tenant->before($request) === null && $standing->before($request) === null, 'Valid entry reaches tenant filters');
        $sub['status'] = 'paused';
        $paused = $entry->index();
        check(exitForm($paused) === $first && !str_contains($paused, 'Fixture Clinic') && !str_contains($paused, '#23')
            && !str_contains($paused, '#88') && !str_contains($paused, 'href="/clinic/select"'),
            'Paused visit keeps its bound exit without suggesting a clinic');
        check(array_pop($events)[0] === 'surface_get', 'Paused visit entry GET audit');
        check(expectExit($standing->before($request)) === $first, 'Paused subscription retains visit');
        $authorized = false;
        concealed(fn() => $standing->before($request));
        $authorized = true;
        $beforeMismatch = $session->data;
        concealed(fn() => (new ControlPlane())->enter());
        concealed(fn() => (new ControlPlane())->exit());
        check($session->data === $beforeMismatch && count($events) === 1, 'Wrong mode cannot overwrite return clinic or exit audit');
        $session->set('impersonated_clinic_id', 24);
        rejectExit($first);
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
        check(expectExit((new AuthFilter())->before($request)) === $first, 'Recovery after clinic was cleared');
        $session->data = $entered;
        $recovery = expectExit($tenant->before($request));
        check($recovery === $first, 'Suspension retains visit');
        check(session('active_clinic_id') === null, 'Inactive clinic identity removed');
        $authorized = false;
        concealed(fn() => (new AuthFilter())->before($request));
        rejectExit($recovery);
        $authorized = true;
        check($session->rotations === $start + 1 && count($events) === 1, 'Denied pages never change mode or audit success');
        rejectExit([]);
        check(submitExit($recovery)->url === '/controlplane/dashboard', 'Audited return route');
        check(session('global_mode') === true && session('active_clinic_id') === null && session('is_impersonating') === null
            && session('impersonated_clinic_id') === null && session('impersonation_visit') === null && session('controlplane_return_clinic_id') === 88
            && $session->rotations === $start + 2 && $events[1][0] === 'impersonation_end', 'Exit and return context');
        concealed(fn() => (new ControlPlane())->enter());
        rejectExit($first);
        check(count($events) === 2 && session('controlplane_return_clinic_id') === 88, 'Stale form cannot reenter or repeat exit');

        // Reuse the original A form against B, then against a fresh visit to A by the same operator.
        foreach ([24, 23] as $id) {
            $clinic['id'] = $id;
            $clinic['status'] = 'active';
            $sub = ['clinic_id' => $id] + $valid;
            $request->method = 'POST';
            $request->post = ['clinic_id' => $id];
            check($controller->impersonate()->url === '/dashboard', 'New visit');
            $current = exitForm(view('control_plane/entry', ['returnFromClinic' => true]));
            check($current !== $first, 'New visit must have its own exit');
            rejectExit($first);
            if ($id === 23) {
                $request->method = 'GET';
                $clinic['status'] = 'suspended';
                check(expectExit($tenant->before($request)) === $current, 'Current recovery form');
                rejectExit($first);
            }
            $count = count($events);
            check(submitExit($current)->url === '/controlplane/dashboard' && count($events) === $count + 1
                && $events[$count][0] === 'impersonation_end' && $events[$count][1]['metadata']['clinic_id'] === $id,
                'Only the current visit ended');
        }
        $clinic['status'] = 'active';
        $request->post = ['clinic_id'=>23, 'return_detail'=>'1'];
        $controller->impersonate();
        $trace = end($events)[1]['metadata']['visit_id'];
        $token = App\Libraries\ImpersonationVisit::forForm();
        check($trace !== $token && submitExit(['impersonation_visit'=>$token])->url === '/controlplane/clinics/23'
            && end($events)[1]['metadata']['visit_id'] === $trace, 'Return to the same clinic with linked audit events');
        $clinic['status'] = 'suspended';
        // A session opened before visit IDs existed can recover on a fresh authorized page.
        $session->data = $entered;
        $session->remove(['impersonation_visit', 'active_clinic_id']);
        rejectExit($first);
        $fresh = expectExit((new AuthFilter())->before($request));
        rejectExit($first);
        check(submitExit($fresh)->url === '/controlplane/dashboard', 'Existing visit can still exit');
        $session->data = ['user_id' => 5, 'global_mode' => false, 'active_clinic_id' => 23];
        check($tenant->before($request)->url === '/clinic/select', 'Normal membership still uses selector');
    }
    echo "Control Plane clinic entry, denial and audited exit EN/AR passed\n";
}
