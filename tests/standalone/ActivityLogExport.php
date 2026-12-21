<?php

declare(strict_types=1);

// Fresh CLI process only. No framework bootstrap, database or persisted export.
namespace App\Controllers {
    class BaseController
    {
        public object $request;
        public object $response;
    }
}

namespace App\Models {
    class ActivityLogModel
    {
        public static int $reads = 0;

        public function builder(): object
        {
            self::$reads++;
            return new \ActivityQuery();
        }
    }
}

namespace {
    use App\Controllers\ActivityLog;
    use App\Models\ActivityLogModel;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    const APPPATH = __DIR__ . '/../../app/';
    require APPPATH . 'Controllers/ActivityLog.php';
    $locale = ($argv[1] ?? '') === 'ar' ? 'ar' : 'en';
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
    if (($argv[2] ?? '') === 'workspace') {
        $activity_plane = 'tenant';
        $filters = ['entity_types' => ['patient'], 'actions' => ['update']];
        require APPPATH . 'Views/components/studio_activity_workspace.php';
        exit;
    }

    function check(bool $ok, string $case): void
    {
        if (!$ok) {
            throw new RuntimeException($case);
        }
    }

    const DESCRIPTION = "Edit, تعديل " . '\"note"' . "\nsecond line";
    final class ActivityQuery
    {
        private array $conditions = [];
        private array $likes = [];
        private bool $group = false;
        private array $order = [];
        public function select($fields): self { return $this; }
        public function join($table, $on, $type): self
        {
            check([$table, $on, $type] === ['users', 'users.id = activity_logs.user_id', 'left'], 'actor join');
            return $this;
        }
        public function where($key, $value): self
        {
            $this->conditions[$key] = $value;
            return $this;
        }
        public function orderBy($key, $direction): self
        {
            $this->order[] = [$key, $direction];
            return $this;
        }
        public function groupStart(): self { $this->group = true; return $this; }
        public function groupEnd(): self { $this->group = false; return $this; }
        public function like($key, $value): self
        {
            check($this->group, 'actor search grouped');
            $this->likes[$key] = $value;
            return $this;
        }
        public function orLike($key, $value): self { return $this->like($key, $value); }
        public function get(): self { return $this; }
        public function getResultArray(): array
        {
            check($this->order === [['activity_logs.created_at', 'DESC'], ['activity_logs.id', 'DESC']], 'stable audit order');
            check(!$this->group && ($this->conditions['activity_logs.clinic_id'] ?? null) === 17, 'session clinic');
            $base = [
                'clinic_id'=>17, 'user_id'=>9, 'first_name'=>'Test', 'last_name'=>'تجربة',
                'email'=>'staff@example.invalid', 'action'=>'update', 'entity_type'=>'patient',
                'entity_id'=>33, 'created_at'=>'2026-01-02 03:04:05', 'description'=>DESCRIPTION,
                'ip_address'=>'192.0.2.1', 'user_agent'=>'Synthetic',
            ];
            $system = ['user_id'=>null, 'first_name'=>null, 'last_name'=>null, 'email'=>null];
            $rows = [
                ['id'=>6, 'clinic_id'=>18], ['id'=>5, 'entity_type'=>'appointment'],
                ['id'=>4, 'action'=>'create'], ['id'=>3, 'action'=>'contract_sign',
                    'metadata'=>'{"actor_type":"kiosk","staff_user_id":null}'] + $system,
                ['id'=>2] + $system, ['id'=>1],
            ];
            $result = [];
            foreach ($rows as $row) {
                $row += $base;
                foreach ($this->conditions as $key => $value) {
                    if ($row[explode('.', $key)[1]] !== $value) {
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

    final class Exchange
    {
        public array $headers = [];
        public string $body = '';
        public string $location = '';
        public function __construct(public array $context, public bool $allowed, public array $query) {}
        public function get($key) { return $this->context[$key] ?? null; }
        public function getGet($key) { return $this->query[$key] ?? null; }
        public function to($url): self { $this->location = $url; return $this; }
        public function with($key, $value): self { return $this; }
        public function setHeader($key, $value): self { $this->headers[$key] = $value; return $this; }
        public function setBody($value): self { $this->body = $value; return $this; }
    }
    function session(): Exchange { return $GLOBALS['exchange']; }
    function redirect(): Exchange { return session(); }
    function has_permission($resource, $verb): bool
    {
        check([$resource, $verb] === ['activity_log', 'view'], 'permission');
        return session()->allowed;
    }
    function runExport(array $query, bool $allowed = true, ?int $user = 7, ?int $clinic = 17): Exchange
    {
        $controller = new ActivityLog();
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>$user, 'active_clinic_id'=>$clinic], $allowed, $query);
        return $controller->export();
    }
    foreach ([
        '/auth/login'=>runExport([], true, null),
        '/dashboard'=>runExport([], false),
        '/clinic/select'=>runExport([], true, 7, null),
    ] as $target => $response) {
        check($response->location === $target && !$response->headers && $response->body === '', $target);
    }
    check(ActivityLogModel::$reads === 0, 'no reads on denial');

    function csvRows(Exchange $response): array
    {
        check($response->headers['Content-Type'] === 'text/csv; charset=UTF-8', 'type');
        check((bool) preg_match('/^attachment; filename="activity_log_\d{8}_\d{6}\.csv"$/', $response->headers['Content-Disposition']), 'filename');
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $response->body);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);
        check(array_shift($rows) === ['ID','Date','User','Email','Action','Entity Type','Entity ID','Description','IP Address','User Agent'], 'columns');
        foreach ($rows as $row) {
            check(count($row) === 10 && $row[7] === DESCRIPTION, 'CSV round trip');
        }
        return $rows;
    }
    $all = csvRows(runExport(['clinic_id'=>18]));
    check(array_column($all, 0) === ['5','4','3','2','1'], 'scope');
    check($all[2][2] === lang('ActivityLog.patientKiosk') && $all[3][2] === 'System', 'actor attribution');
    $filters = ['entity_type'=>'patient', 'action'=>'update'];
    foreach ([['user'=>'تجربة'], ['user_id'=>'9'], ['user'=>'staff@'], ['user'=>'Test']] as $actor) {
        check(csvRows(runExport($filters + $actor)) === [$all[4]], 'filtered rows');
    }
    check(csvRows(runExport(['user'=>'absent'])) === [], 'empty');
    if (isset($argv[2])) {
        parse_str($argv[2], $query);
        $response = runExport($query);
        check(csvRows($response) === [$all[4]], 'workspace filters');
        echo $response->body;
        exit;
    }
    echo "Tenant activity export passed ($locale)\n";
}
