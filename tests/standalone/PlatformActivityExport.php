<?php

declare(strict_types=1);

// CLI only. Real filter and controller with in-memory services and synthetic query results.
namespace CodeIgniter\HTTP {
    interface RequestInterface {}
    interface ResponseInterface {}
}
namespace CodeIgniter\Filters {
    interface FilterInterface {}
}
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \Exception
    {
        public static function forPageNotFound(): self { return new self(); }
    }
}
namespace App\Libraries {
    class IonAuth
    {
        public function loggedIn(): bool { return service('session')->loggedIn; }
        public function getUserId(): int { return 7; }
    }
}
namespace App\Controllers {
    class BaseController
    {
        public object $request;
        public object $response;
    }
}
namespace App\Services {
    class ClinicService { public function clearContext(): void {} }
    class ControlPlaneAuditService
    {
        public function logEvent($event, $data): void { session()->audit[] = $event; }
    }
}
namespace App\Models {
    class UserModel
    {
        public function find($id): array { return ['active'=>(int) service('session')->active]; }
    }

    class ControlPlaneAuditModel
    {
        private array $where = [];
        private array $likes = [];
        private bool $group = false;
        private array $order = [];

        public function select($fields): self
        {
            check($fields === 'control_plane_audits.*, users.first_name, users.last_name, users.email', 'platform fields');
            return $this;
        }
        public function join($table, $on, $type): self
        {
            check([$table, $on, $type] === ['users', 'users.id = control_plane_audits.actor_user_id', 'left'], 'actor join');
            return $this;
        }
        public function orderBy($field, $direction): self
        {
            $this->order[] = [$field, $direction];
            return $this;
        }
        public function where($field, $value): self { $this->where[$field] = $value; return $this; }
        public function groupStart(): self { $this->group = true; return $this; }
        public function groupEnd(): self { $this->group = false; return $this; }
        public function like($field, $value): self
        {
            check($this->group, 'grouped search');
            $this->likes[$field] = $value;
            return $this;
        }
        public function orLike($field, $value): self { return $this->like($field, $value); }
        public function get(): self { return $this; }
        public function getResultArray(): array
        {
            check($this->order === [['control_plane_audits.created_at', 'DESC'], ['control_plane_audits.id', 'DESC']], 'stable audit order');
            check(!$this->group, 'closed search');
            $base = [
                'created_at'=>'2026-01-02 03:04:05', 'actor_user_id'=>9, 'first_name'=>'Test',
                'last_name'=>'تجربة', 'email'=>'staff@example.invalid', 'event_type'=>'update',
                'method'=>'POST', 'route'=>'controlplane/example', 'ip'=>'192.0.2.1',
                'user_agent'=>AGENT, 'metadata_json'=>'{"private":"excluded"}',
            ];
            $rows = [
                ['id'=>3, 'event_type'=>'login'],
                ['id'=>2, 'actor_user_id'=>null, 'first_name'=>null, 'last_name'=>null, 'email'=>null],
                ['id'=>1],
            ];
            $result = [];
            foreach ($rows as $row) {
                $row += $base;
                foreach ($this->where as $key => $value) {
                    if ((string) $row[explode('.', $key)[1]] !== $value) {
                        continue 2;
                    }
                }
                foreach ($this->likes as $key => $term) {
                    if (str_contains((string) $row[explode('.', $key)[1]], $term)) {
                        $result[] = $row;
                        continue 2;
                    }
                }
                if (!$this->likes) {
                    $result[] = $row;
                }
            }
            return $result;
        }
    }
}
namespace {
    use App\Controllers\ControlPlane\ActivityLog;
    use App\Filters\ControlPlaneFilter;
    use CodeIgniter\Exceptions\PageNotFoundException;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    const APPPATH = __DIR__ . '/../../app/';
    const AGENT = "Synthetic, تجربة " . '\"note"' . "\nsecond line";
    require APPPATH . 'Controllers/ControlPlane.php';
    require APPPATH . 'Libraries/StudioContext.php';
    require APPPATH . 'Services/ControlPlaneSubscriptionService.php';
    require APPPATH . 'Services/PlatformClinicPreview.php';
    require APPPATH . 'Controllers/ControlPlane/Entry.php';
    require APPPATH . 'Filters/ControlPlaneFilter.php';
    require APPPATH . 'Controllers/ControlPlane/ActivityLog.php';
    $locale = ($argv[1] ?? '') === 'ar' ? 'ar' : 'en';
    function check(bool $ok, string $case): void
    {
        if (!$ok) {
            throw new RuntimeException($case);
        }
    }

    final class Exchange implements CodeIgniter\HTTP\RequestInterface
    {
        public array $headers = [];
        public array $post = [];
        public function getPost($key) { return $this->post[$key] ?? null; }
        public string $body = '';
        public string $location = '';
        public array $audit = [];
        public bool $rotated = false;
        public function regenerate(bool $destroy = false): void { $this->rotated = $destroy; }
        public function set($key, $value): void {
            check($key === 'global_mode', 'mode key');
            $this->mode = $value;
        }
        public bool $destroyed = false;
        public array $tenant = ['active_clinic_id','active_clinic_role_id','active_clinic_membership_id',
            'impersonated_clinic_id','is_impersonating'];
        public function __construct(public mixed $mode = true, public bool $admin = true,
            public bool $loggedIn = true, public bool $active = true, public array $query = []) {}
        public function get($key) { return $key === 'global_mode' ? $this->mode : null; }
        public function getGet($key) { return $this->query[$key] ?? null; }
        public function getUri(): self { return $this; }
        public function getPath(): string { return 'controlplane/activity-log/export'; }
        public function hasHeader($key): bool { return false; }
        public function destroy(): void { $this->destroyed = true; }
        public function remove($keys): void { $this->tenant = array_diff($this->tenant, (array) $keys); }
        public function isSuperAdmin($id): bool { return $id === 7 && $this->admin; }
        public function to($url): self { $this->location = $url; return $this; }
        public function setHeader($key, $value): self { $this->headers[$key] = $value; return $this; }
        public function setBody($value): self { $this->body = $value; return $this; }
    }
    function service($key): Exchange { return $GLOBALS['exchange']; }
    function redirect(): Exchange { return service('session'); }
    function log_message(...$args): void {}
    function gate(Exchange $request): ?Exchange
    {
        $GLOBALS['exchange'] = $request;
        return (new ControlPlaneFilter())->before($request);
    }
    check(gate(new Exchange(loggedIn:false))?->location === '/auth/login', 'anonymous');
    $inactive = new Exchange(active:false);
    check(gate($inactive)?->location === '/auth/login' && $inactive->destroyed, 'inactive');
    foreach ([false, true] as $mode) {
        try {
            gate(new Exchange($mode, false));
            throw new RuntimeException('non-admin not concealed');
        } catch (PageNotFoundException) {
        }
    }
    function runExport(array $query): Exchange
    {
        $request = new Exchange(query:$query);
        check(gate($request) === null && !$request->tenant, 'global access and tenant cleanup');
        $controller = new ActivityLog();
        $controller->request = $controller->response = $request;
        return $controller->export();
    }
    require APPPATH . 'Libraries/ActivityPresentation.php';
    $labels = [];
    foreach (['ActivityLog', 'Studio', 'UI'] as $file) {
        $labels[$file] = require APPPATH . "Language/$locale/$file.php";
    }
    function lang($key): string
    {
        [$file, $name] = explode('.', $key);
        return $GLOBALS['labels'][$file][$name] ?? $key;
    }
    function base_url($path = ''): string { return 'https://fixture.invalid/' . $path; }
    function esc($text): string { return htmlspecialchars($text); }
    function session(?string $key = null): mixed {
        return $key === null ? service('session') : service('session')->get($key);
    }
    function csrf_field(): string { return '<input type="hidden" name="fixture">'; }
    function view($name, $data): string {
        check($name === 'control_plane/entry', 'entry view');
        return (new class {
            public function extend($layout) {}
            public function section($section) {}
            public function endSection() {}
            public function render(): string {
                ob_start();
                require APPPATH . 'Views/control_plane/entry.php';
                return ob_get_clean();
            }
        })->render();
    }
    $entry = new App\Controllers\ControlPlane\Entry();
    foreach ([null, false, 'false', 1] as $mode) {
        $request = new Exchange($mode);
        check(gate($request)?->location === '/controlplane', 'global mode required');
        $page = $entry->index();
        check(is_string($page) && str_contains($page, 'controlplane/enter" method="post"')
            && str_contains($page, csrf_field()) && str_contains($page, lang('Studio.platformEnter')),
            'usable entry without dashboard loop');
        check($request->mode === $mode && !$request->rotated && $request->tenant, 'GET preserves context');
        $switch = new App\Controllers\ControlPlane();
        $switch->request = $request;
        check(preg_match('/name="rendered_context" value="([a-f0-9]{64})"/', $page, $marker) === 1, 'entry context');
        $request->post = ['rendered_context' => $marker[1]];
        check($switch->enter()->location === '/controlplane/dashboard'
            && $request->mode === true && $request->rotated && !$request->tenant
            && $request->audit === ['surface_get', 'global_enter'], 'explicit entry');
        check(gate($request) === null && $entry->index()->location === '/controlplane/dashboard', 'valid global mode');
        $request->rotated = false;
        $request->post = ['rendered_context' => App\Libraries\StudioContext::marker()];
        check($switch->exit()->location === '/clinic/select'
            && $request->mode === false && $request->rotated
            && end($request->audit) === 'global_exit', 'exit retires prior session');
    }
    gate(new Exchange(loggedIn:false));
    check($entry->index()->location === '/auth/login', 'anonymous entry');
    $GLOBALS['exchange'] = new Exchange(admin:false);
    foreach ([$entry->index(...), (new App\Controllers\ControlPlane())->enter(...)] as $action) {
        try {
            $action();
            throw new RuntimeException('non-admin entry');
        } catch (PageNotFoundException) {
        }
    }
    if (($argv[2] ?? '') === 'workspace') {
        $activity_plane = 'platform';
        $filters = ['event_types' => ['update']];
        require APPPATH . 'Views/components/studio_activity_workspace.php';
        exit;
    }

    function csvRows(Exchange $response): array
    {
        check($response->headers['Content-Type'] === 'text/csv; charset=UTF-8', 'type');
        check((bool) preg_match('/^attachment; filename="control_plane_activity_\d{8}_\d{6}\.csv"$/', $response->headers['Content-Disposition']), 'filename');
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $response->body);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);
        check(array_shift($rows) === ['ID','Date','User','Email','Event Type','Method','Route','IP Address','User Agent'], 'columns');
        foreach ($rows as $row) {
            check(count($row) === 9 && $row[8] === AGENT, 'CSV round trip');
        }
        return $rows;
    }
    $all = csvRows(runExport(['clinic_id'=>18]));
    check(array_column($all, 0) === ['3','2','1'], 'scope');
    check($all[1][2] === 'System' && $all[1][3] === '', 'actor attribution');
    check($all[2] === ['1','2026-01-02 03:04:05','Test تجربة','staff@example.invalid','update',
        'POST','controlplane/example','192.0.2.1',AGENT], 'column values');
    $filters = ['event_type'=>'update', 'limit'=>'1', 'offset'=>'4'];
    foreach ([['user'=>'تجربة'], ['user'=>'9'], ['user_id'=>'9'], ['user'=>'Test','user_id'=>'8'], ['user'=>'staff@'], ['user'=>'Test']] as $actor) {
        check(csvRows(runExport($filters + $actor)) === [$all[2]], 'filtered rows');
    }
    check(csvRows(runExport(['user'=>'absent'])) === [], 'empty');
    if (isset($argv[2])) {
        parse_str($argv[2], $query);
        $response = runExport($query);
        check(csvRows($response) === [$all[2]], 'workspace filters');
        echo $response->body;
        exit;
    }
    echo "Platform activity export passed ($locale)\n";
}
