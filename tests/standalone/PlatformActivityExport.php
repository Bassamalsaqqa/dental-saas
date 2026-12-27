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
    require __DIR__ . '/../_support/fixtures/ActivitySearch.php';
    class UserModel
    {
        public function find($id): array { return ['active'=>(int) service('session')->active]; }
    }

    class ControlPlaneAuditModel extends \CodeIgniter\Database\BaseBuilder
    {
        private array $where = [];
        private array $order = [];

        public function select($fields): self
        {
            check(str_contains($fields, 'control_plane_audits.ip') && !str_contains($fields, 'user_agent')
                && !str_contains($fields, 'users.email') && !str_contains($fields, '*'), 'restricted platform fields');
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
        public function countAllResults(bool $reset): int { return count($this->getResultArray()); }
        public function findAll(int $limit, int $offset): array
        {
            check($limit === 100 && $offset === 0, 'bounded platform page');
            return $this->getResultArray();
        }
        public function get(): self { return $this; }
        private ?array $results = null;
        public function getUnbufferedRow(string $type): ?array
        {
            check($type === 'array', 'array output');
            $this->results ??= $this->getResultArray();
            return array_shift($this->results);
        }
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
                if ($this->matchesActor($row)) $result[] = $row;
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
        public array $json = [];
        public string $path = 'controlplane/activity-log/export';
        public function setJSON(array $data): self { $this->json = $data; return $this; }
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
        public function getPath(): string { return $this->path; }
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

    foreach (['', '/api', '/export'] as $suffix) {
        foreach ([new Exchange(loggedIn:false), new Exchange(false), new Exchange(admin:false), new Exchange()] as $request) {
            $request->path = 'controlplane/activity-log' . $suffix;
            try {
                $response = gate($request);
                check($request->admin && (($response === null) === ($request->loggedIn && $request->mode)), 'platform access');
            } catch (PageNotFoundException) {
                check(!$request->admin, 'platform concealment');
            }
        }
    }
    $request = new Exchange(query:['limit'=>'9999']);
    $request->path = 'controlplane/activity-log/api';
    check(gate($request) === null, 'platform API gate');
    $controller = new ActivityLog();
    $controller->request = $controller->response = $request;
    $data = $controller->api()->json;
    check($data['success'] && $data['activities'][0]['ip_address'] === '192.0.2.1', 'platform JSON');
    foreach (['excluded','controlplane','second line','staff@'] as $secret) {
        check(!str_contains(json_encode($data), $secret), 'platform details privacy');
    }

    $dates = App\Libraries\ActivityPresentation::present([
        'id'=>17, 'actor_user_id'=>7, 'first_name'=>'Admin', 'event_type'=>'subscription_dates_update',
        'method'=>'POST', 'ip'=>'192.0.2.1', 'metadata_json'=>json_encode([
            'subscription_id'=>9, 'previous_start_at'=>null, 'previous_end_at'=>'2029-02-01 01:02:03',
            'start_at'=>'2029-01-01 11:22:33', 'end_at'=>'2030-01-01 00:00:00', 'private'=>'excluded',
        ]),
    ], true);
    check($dates['user_name']==='Admin' && $dates['ip_address']==='192.0.2.1' && $dates['metadata']===null
        && !str_contains(json_encode($dates), 'excluded'), 'Date audit privacy and actor');
    foreach (['startBefore'=>lang('ActivityLog.dateUnset'), 'endBefore'=>'2029-02-01 01:02:03 UTC',
        'startAfter'=>'2029-01-01 11:22:33 UTC', 'endAfter'=>'2030-01-01 00:00:00 UTC'] as $label=>$value) {
        check(($dates['details'][lang('ActivityLog.'.$label)] ?? null) === $value, 'Subscription audit '.$label);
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
            check(count($row) === 9 && $row[8] === '' && $row[6] === '' && $row[3] === '', 'private columns withheld');
        }
        return $rows;
    }
    $all = csvRows(runExport(['clinic_id'=>18]));
    check(array_column($all, 0) === ['3','2','1'], 'scope');
    check($all[1][2] === lang('ActivityLog.unknownActor') && $all[1][3] === '', 'actor attribution');
    check($all[2] === ['1','2026-01-02 03:04:05','Test تجربة','','update',
        'POST','','192.0.2.1',''], 'column values');
    $filters = ['event_type'=>'update', 'limit'=>'1', 'offset'=>'4'];
    foreach ([['user'=>'Test  تجربة'], ['user'=>'تجربة'], ['user'=>'9'], ['user_id'=>'9'], ['user'=>'Test','user_id'=>'8'], ['user'=>'staff@'], ['user'=>'Test']] as $actor) {
        check(csvRows(runExport($filters + $actor)) === [$all[2]], 'filtered rows');
    }
    check(csvRows(runExport(['user'=>'absent'])) === [], 'empty');
    $readable = runExport(['format'=>'readable'] + $filters + ['user'=>'تجربة']);
    check(str_starts_with($readable->body, "\xEF\xBB\xBF") && str_contains($readable->body, lang('ActivityLog.ipAddress'))
        && str_contains($readable->body, 'Test تجربة') && str_contains($readable->body, '192.0.2.1')
        && !str_contains($readable->body, 'staff@') && !str_contains($readable->body, 'second line')
        && !str_contains($readable->body, 'controlplane/example'), 'localized, safe export');
    if (isset($argv[2])) {
        parse_str($argv[2], $query);
        $response = runExport($query);
        check(($query['format'] ?? '') === 'readable' ? $response->body === $readable->body : csvRows($response) === [$all[2]], 'workspace filters');
        echo $response->body;
        exit;
    }
    echo "Platform activity export passed ($locale)\n";
}
