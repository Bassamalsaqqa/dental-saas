<?php

declare(strict_types=1);

// Fresh CLI process only. No framework bootstrap, database or persisted export.
namespace App\Services {
    final class PlanGuard
    {
        public static bool $enabled = true;
        public function reportGrants(int $clinic): array { return ['export'=>self::$enabled]; }
        public function canExportReport(int $clinic, bool $finance): bool
        {
            check(!$finance && $clinic === session()->get('active_clinic_id'), 'tenant export scope');
            return self::$enabled;
        }
    }
    final class PermissionService
    {
        public function maySeeTeamEarnings(int $actor): bool { return session()->teamEarnings; }
    }
}

namespace App\Controllers {
    class BaseController
    {
        public object $request;
        public object $response;
        public function view(string $view, array $data): string { return $view; }
    }
}

namespace App\Models {
    require __DIR__ . '/../_support/fixtures/ActivitySearch.php';
    class ActivityLogModel
    {
        public static int $reads = 0;
        public static int $availabilityCalls = 0;
        public static int $paymentEnrichCalls = 0;
        public static int $maxBatch = 0;
        public static array $queriedIds = [];
        public function getFiltersByClinic(int $clinic): array
        {
            self::$reads++;
            return [];
        }
        public function availableRecords(int $clinic, array $rows, array $links): array
        {
            self::$availabilityCalls++;
            self::$maxBatch = max(self::$maxBatch, count($rows));
            $expectedClinic = session()->expectedClinic ?? 17;
            check($clinic === $expectedClinic, 'clinic scoped availability lookup');
            if (session()->customAvailable !== null) {
                $available = [];
                foreach ($rows as $row) {
                    $type = $row['entity_type'] ?? '';
                    $id = (int) ($row['entity_id'] ?? 0);
                    if ($id <= 0 || !isset($links[$type])) {
                        continue;
                    }
                    self::$queriedIds[$type][] = $id;
                    if (isset(session()->customAvailable[$clinic][$type][$id])) {
                        $available[$type][$id] = $id;
                    }
                }
                return $available;
            }
            check(!isset($links['appointment']), 'no unauthorized record lookup');
            $available = [];
            if (isset($links['patient'])) $available['patient'] = [33=>33];
            if (isset($links['finance'])) $available['finance'] = [91=>91];
            if (isset($links['finance_transfer'])) {
                check(session()->finance, 'transfer availability gated on finance:view');
                $available['finance_transfer'] = [89=>89];
            }
            return $available;
        }
        public function withPaymentAmounts(int $clinic, array $rows): array
        {
            self::$paymentEnrichCalls++;
            self::$maxBatch = max(self::$maxBatch, count($rows));
            $expectedClinic = session()->expectedClinic ?? 17;
            check($clinic === $expectedClinic, 'payment enrichment clinic scoped');
            foreach ($rows as &$row) {
                if (($row['entity_type'] ?? '') === 'finance' && ($row['action'] ?? '') === 'payment') {
                    $id = (int) ($row['entity_id'] ?? 0);
                    if (session()->customAvailable !== null) {
                        $meta = \App\Libraries\ActivityPresentation::metadata($row);
                        if (isset($meta['receipt_id']) && !isset($meta['amount']) && !isset($meta['amount_base'])
                            && isset(session()->customAvailable[$clinic]['finance'][$id])) {
                            $row['receipt_amount'] = '45.00';
                        }
                    } elseif ($id === 91) {
                        $row['receipt_amount'] = '45.00';
                    }
                }
            }
            return $rows;
        }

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
    require APPPATH . 'Libraries/AppointmentLabels.php';
    require APPPATH . 'Services/FinanceWebMoney.php';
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
        $canExport = true;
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
    final class ActivityQuery extends \CodeIgniter\Database\BaseBuilder
    {
        private array $conditions = [];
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
        public function countAllResults(): int { return count($this->getResultArray()); }
        public function limit(int $limit, int $offset): self
        {
            check($limit === 100 && $offset === 0, 'bounded activity list');
            return $this;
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
            check($this->order === [['activity_logs.created_at', 'DESC'], ['activity_logs.id', 'DESC']], 'stable audit order');
            $expectedClinic = session()->expectedClinic ?? 17;
            check(!$this->group && ($this->conditions['activity_logs.clinic_id'] ?? null) === $expectedClinic, 'session clinic');
            $base = [
                'clinic_id'=>17, 'user_id'=>9, 'first_name'=>'Test', 'last_name'=>'تجربة',
                'email'=>'staff@example.invalid', 'action'=>'update', 'entity_type'=>'patient',
                'entity_id'=>33, 'created_at'=>'2026-01-02 03:04:05', 'description'=>DESCRIPTION,
                'ip_address'=>'192.0.2.1', 'user_agent'=>'Synthetic',
            ];
            $system = ['user_id'=>null, 'first_name'=>null, 'last_name'=>null, 'email'=>null];
            $rows = $GLOBALS['exchange']->financeRows ?? [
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
                if ($this->matchesActor($row)) $result[] = $row;
            }
            return $result;
        }
    }

    final class Exchange
    {
        public bool $patients = false;
        public bool $finance = false;
        public bool $teamEarnings = true;
        public ?int $expectedClinic = null;
        public ?array $customAvailable = null;
        public ?array $customPermissions = null;
        public array $permissionCalls = [];
        public ?array $financeRows = null;
        public array $json = [];
        public function setJSON(array $data): self { $this->json = $data; return $this; }
        public function setStatusCode($code): self { return $this; }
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
    function settings(): object {
        return new class { public function get($name) { return 'Asia/Hebron'; } };
    }
    function session(): Exchange { return $GLOBALS['exchange']; }
    function redirect(): Exchange { return session(); }
    function has_permission($resource, $verb): bool
    {
        $key = $resource . ':' . $verb;
        session()->permissionCalls[$key] = (session()->permissionCalls[$key] ?? 0) + 1;
        if (session()->customPermissions !== null && $resource !== 'activity_log') {
            return (bool) (session()->customPermissions[$key] ?? false);
        }
        if ($verb === 'view' && in_array($resource, ['patients','appointments','finance'], true)) {
            return match ($resource) {
                'patients' => session()->patients,
                'finance' => session()->finance,
                default => false,
            };
        }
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
    $controller = new ActivityLog();
    foreach ([[null,17,true], [7,null,true], [7,17,false]] as [$user,$clinic,$allowed]) {
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>$user,'active_clinic_id'=>$clinic], $allowed, []);
        check($controller->index()->location !== '', 'page refused');
        check(empty($controller->api()->json['success']), 'JSON and details refused');
    }
    \App\Services\PlanGuard::$enabled = false;
    foreach ([[], ['format'=>'readable']] as $query) {
        $denied = runExport($query);
        check($denied->location === '/activity-log' && !$denied->headers && $denied->body === '', 'no export grant');
    }
    \App\Services\PlanGuard::$enabled = true;
    check(ActivityLogModel::$reads === 0, 'no reads on denial');
    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['limit'=>'9000']);
    check($controller->index() === 'activity_log/index', 'authorized page');
    foreach ([false,true] as $canOpen) {
        session()->patients = $canOpen;
        $data = $controller->api()->json;
        check($data['success'] && count($data['activities']) === 5, 'tenant page scoped');
        check(!str_contains(json_encode($data), 'second line') && !str_contains(json_encode($data), 'staff@'), 'JSON privacy');
        check(!isset($data['activities'][0]['entity_url']) && isset($data['activities'][1]['entity_url']) === $canOpen, 'record access');
        check($data['activities'][2]['user_name'] === lang('ActivityLog.patientKiosk'), 'kiosk details');
    }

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
            check(count($row) === 10 && $row[7] !== DESCRIPTION && $row[7] !== '' && $row[3] === '' && $row[9] === '', 'localized description and private columns withheld');
        }
        return $rows;
    }
    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, []);
    foreach (['2026-01-02T03:04:05+00:00'=>true, '2026-01-02T03:04:06+00:00'=>false,
        '2026-01-02T03:04:05+14:01'=>false, '2026-01-02T03:04:05+00:60'=>false, ''=>false] as $at=>$valid) {
        session()->financeRows = [['id'=>10,'metadata'=>json_encode(['audit_context'=>compact('at')])]];
        $row = $controller->api()->json['activities'][0];
        check($row['created_at'] === '2026-01-02 03:04:05' && $row['formatted_time'] === ($valid ? '2026-01-02 05:04:05' : $row['created_at'])
            && $row['zone'] === ($valid ? 'UTC+02:00' : ''), 'only verified instants use clinic time');
        session()->query = ['format'=>'readable'];
        check(str_contains($controller->export()->body, $row['formatted_time']), 'readable export uses display time');
        session()->query = [];
        check(csvRows($controller->export())[0][1] === $row['created_at'], 'standard export preserves timestamp');
    }
    $all = csvRows(runExport(['clinic_id'=>18]));
    check(array_column($all, 0) === ['5','4','3','2','1'], 'scope');
    check($all[2][2] === lang('ActivityLog.patientKiosk') && $all[3][2] === lang('ActivityLog.unknownActor'), 'actor attribution');
    $filters = ['entity_type'=>'patient', 'action'=>'update'];
    foreach ([['user'=>'Test  تجربة'], ['user'=>'تجربة'], ['user_id'=>'9'], ['user'=>'staff@'], ['user'=>'Test']] as $actor) {
        check(csvRows(runExport($filters + $actor)) === [$all[4]], 'filtered rows');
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
        check(($query['format'] ?? '') === 'readable' ? $response->body === $readable->body : csvRows($response) === [$all[4]], 'workspace filters');
        echo $response->body;
        exit;
    }
    // Verify finance_transfer & receipt_release enforce finance:view AND clinic-scoped existence
    // across API, readable CSV, and standard CSV, including legacy payment enrichment & bounded batching.
    $secretMeta = json_encode([
        'id'=>89, 'compensating_transfer_id'=>89, 'original_transfer_id'=>88,
        'original_transfer_date'=>'2026-12-20', 'transfer_date'=>'2026-12-22',
        'from_account'=>'bank', 'to_account'=>'safe_cash', 'amount'=>'300.00',
        'transfer_type'=>'internal_transfer', 'booked_currency'=>'ILS',
        'reason'=>'Wrong account selected', 'notes'=>'PRIVATE-NOTE',
        'request_key'=>'PRIVATE-KEY', 'input_hash'=>'PRIVATE-HASH',
    ]);
    $missingTransferMeta = json_encode([
        'id'=>999, 'compensating_transfer_id'=>999, 'original_transfer_id'=>997,
        'amount'=>'777.00', 'booked_currency'=>'ILS', 'from_account'=>'bank', 'to_account'=>'safe_cash',
        'reason'=>'FOREIGN-TRF-REASON', 'request_key'=>'PRIVATE-KEY',
    ]);
    $receiptMeta = json_encode([
        'source_finance_id'=>91, 'link_id'=>77, 'booked_currency'=>'ILS', 'amount'=>'120.00',
        'original_receipt_date'=>'2026-12-01', 'business_date'=>'2026-12-03',
        'available_before'=>'0.00', 'available_after'=>'120.00',
        'balances'=>[101=>['before'=>'30.00','after'=>'150.00']],
        'reason'=>'Unlinked receipt', 'request_key'=>'PRIVATE-KEY',
    ]);
    $missingFinanceMeta = json_encode([
        'source_finance_id'=>998, 'booked_currency'=>'ILS', 'amount'=>'888.00',
        'reason'=>'FOREIGN-FIN-REASON', 'request_key'=>'PRIVATE-KEY',
    ]);
    $legacyPaymentMeta = json_encode(['receipt_id'=>50, 'booked_currency'=>'ILS']);
    $finRows = [
        ['id'=>15, 'entity_type'=>'finance_transfer', 'entity_id'=>999, 'action'=>'transfer_reverse',
            'ip_address'=>'198.51.100.77', 'metadata'=>$missingTransferMeta],
        ['id'=>14, 'entity_type'=>'finance', 'entity_id'=>998, 'action'=>'receipt_release',
            'ip_address'=>'198.51.100.76', 'metadata'=>$missingFinanceMeta],
        ['id'=>13, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'payment',
            'ip_address'=>'198.51.100.75', 'metadata'=>$legacyPaymentMeta],
        ['id'=>12, 'entity_type'=>'finance_transfer', 'entity_id'=>89, 'action'=>'transfer_reverse',
            'ip_address'=>'2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd', 'metadata'=>$secretMeta],
        ['id'=>11, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'receipt_release',
            'ip_address'=>'0.0.0.0', 'metadata'=>$receiptMeta],
    ];
    foreach ([[false,true], [true,false], [true,true]] as [$view, $team]) {
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
        session()->finance = $view;
        session()->teamEarnings = $team;
        $canFinance = $view && $team;
        session()->financeRows = $finRows;
        $json = $controller->api()->json;
        check($json['success'] && count($json['activities']) === 5, 'finance activity API');
        $missingTrf = $json['activities'][0];
        $missingFin = $json['activities'][1];
        $legacyPay = $json['activities'][2];
        $trf = $json['activities'][3];
        $rel = $json['activities'][4];
        check($trf['ip_address'] === '2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd', 'full IPv6 preserved');
        check($rel['ip_address'] === '', 'invalid IP suppressed');
        $encoded = json_encode($json);
        check(!str_contains($encoded, 'PRIVATE-'), 'private transfer/receipt fields excluded');
        foreach (['777.00', '888.00', 'FOREIGN-TRF-REASON', 'FOREIGN-FIN-REASON'] as $foreignLeak) {
            check(!str_contains($encoded, $foreignLeak), "missing/foreign record leaked in API: $foreignLeak");
        }
        check($missingTrf['details'] === [] && !isset($missingTrf['entity_url']), 'missing transfer withheld in API');
        check($missingFin['details'] === [] && !isset($missingFin['entity_url']), 'missing finance withheld in API');
        $csvResp = $controller->export();
        $csvText = $csvResp->body;
        check(!str_contains($csvText, 'PRIVATE-'), 'private fields excluded from CSV');
        foreach (['777.00', '888.00', 'FOREIGN-TRF-REASON', 'FOREIGN-FIN-REASON'] as $foreignLeak) {
            check(!str_contains($csvText, $foreignLeak), "missing/foreign record leaked in CSV: $foreignLeak");
        }
        check(str_contains($csvText, '2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd'), 'full IPv6 in CSV');
        check(str_contains($csvText, lang('ActivityLog.notAvailable')), 'unknown IP in CSV');
        if (!$canFinance) {
            check($trf['details'] === [] && $rel['details'] === [], 'details withheld without finance:view');
            check(!isset($trf['entity_url']) && !isset($rel['entity_url']), 'links withheld without finance:view');
            foreach (['300.00', '120.00', '45.00', 'Wrong account', 'Unlinked receipt'] as $leak) {
                check(!str_contains($encoded, $leak) && !str_contains($csvText, $leak), "no leak: $leak");
            }
        } else {
            check(($trf['entity_url'] ?? '') === base_url('finance/transfers'), 'transfer links to transfers list');
            check(($rel['entity_url'] ?? '') === base_url('finance/91'), 'receipt links to finance record');
            check(str_contains($encoded, '300.00 ILS') && str_contains($encoded, '120.00 ILS'), 'amounts visible with finance:view');
            check(str_contains($legacyPay['title'], '45.00 ILS'), 'legacy payment enriched in API');
            check(str_contains($csvText, '45.00 ILS'), 'legacy payment enriched in readable CSV');
            check(str_contains($csvText, 'Wrong account selected') && str_contains($csvText, 'Unlinked receipt'), 'reasons in readable CSV');
            check(str_contains($csvText, '2026-12-20') && str_contains($csvText, '2026-12-01'), 'dates in readable CSV');
            check(str_contains($csvText, '150.00 ILS'), 'balances in readable CSV');
        }
    }
    foreach ([false, true] as $granted) {
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
        session()->finance = $granted;
        $sale = ['entity_type'=>'finance', 'action'=>'create', 'entity_id'=>91];
        $discount = ['invoice_discount_amount'=>'15.00', 'invoice_discount_percent'=>'12.50', 'booked_currency'=>'ILS'];
        session()->financeRows = [
            ['id'=>44, 'metadata'=>json_encode($discount)] + $sale,
            ['id'=>43, 'metadata'=>json_encode(['invoice_discount_amount'=>'5.00','booked_currency'=>'ILS'])] + $sale,
            ['id'=>42, 'entity_id'=>998, 'metadata'=>json_encode($discount)] + $sale,
            ['id'=>41, 'metadata'=>json_encode(['booked_currency'=>null] + $discount)] + $sale,
            ['id'=>40, 'metadata'=>json_encode(['invoice_discount_amount'=>'0.00'] + $discount)] + $sale,
            ['id'=>39, 'metadata'=>json_encode(['invoice_discount_percent'=>'100.01'] + $discount)] + $sale,
        ];
        $entries = $controller->api()->json['activities'];
        $key = lang('ActivityLog.invoiceDiscount');
        check($entries[0]['details'] === ($granted ? [$key=>'15.00 ILS (12.50%)'] : []), 'authorized invoice discount');
        check($entries[1]['details'] === ($granted ? [$key=>'5.00 ILS'] : []), 'fixed invoice discount');
        check(!$entries[2]['details'] && !$entries[3]['details'], 'unavailable record or missing unit');
        check(!$entries[4]['details'], 'zero discount omitted');
        check($entries[5]['details'] === ($granted ? [$key=>'15.00 ILS'] : []), 'invalid relative rate omitted');
        $csv = $controller->export()->body;
        check((bool) preg_match('/(?<![0-9])5[.]00 ILS/', $csv) === $granted && !str_contains($csv, '100.01%'), 'fixed discount and invalid rate in export');
        check(substr_count($csv, '15.00 ILS (12.50%)') === (int) $granted, 'authorized readable discount export');
    }
    // Verify export processes >100 rows in bounded batches (<=100 rows per enrichment call),
    // deduplicates repeated ID lookups across batches, and still resolves new IDs in later batches.
    $manyRows = [];
    for ($i = 1; $i <= 105; $i++) {
        $manyRows[] = ['id'=>100 + $i, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'payment', 'metadata'=>$legacyPaymentMeta];
    }
    ActivityLogModel::$availabilityCalls = 0;
    ActivityLogModel::$paymentEnrichCalls = 0;
    ActivityLogModel::$maxBatch = 0;
    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
    session()->finance = true;
    session()->financeRows = $manyRows;
    $batchedCsv = $controller->export()->body;
    check(ActivityLogModel::$availabilityCalls === 1 && ActivityLogModel::$paymentEnrichCalls === 2, 'repeated IDs deduplicated across export batches');
    check(ActivityLogModel::$maxBatch === 100, 'export batch capped at 100');
    check(str_contains($batchedCsv, '45.00 ILS'), 'batched legacy payment enriched');

    // Distinct missing ID in batch 2 must still be queried and fail closed without leaking.
    $distinctRows = $manyRows;
    $distinctRows[104] = ['id'=>905, 'entity_type'=>'finance', 'entity_id'=>998, 'action'=>'receipt_release', 'metadata'=>$missingFinanceMeta];
    ActivityLogModel::$availabilityCalls = 0;
    ActivityLogModel::$paymentEnrichCalls = 0;
    ActivityLogModel::$maxBatch = 0;
    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
    session()->finance = true;
    session()->financeRows = $distinctRows;
    $distinctCsv = $controller->export()->body;
    check(ActivityLogModel::$availabilityCalls === 2 && ActivityLogModel::$paymentEnrichCalls === 2, 'distinct ID in later batch checked');
    check(ActivityLogModel::$maxBatch === 100, 'distinct export batch capped at 100');
    check(!str_contains($distinctCsv, '888.00') && !str_contains($distinctCsv, 'FOREIGN-FIN-REASON'), 'later batch foreign record withheld');
    check((session()->permissionCalls['finance:view'] ?? 0) === 1, 'finance permission memoized across export batches');

    // Standard CSV skips non-title lookups (patient/appointment/inventory) and memoizes shared finance:view.
    ActivityLogModel::$availabilityCalls = 0;
    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, []);
    session()->patients = true;
    session()->finance = true;
    session()->financeRows = null;
    $plainRows = csvRows($controller->export());
    check(count($plainRows) === 5 && ActivityLogModel::$availabilityCalls === 0
        && !isset(session()->permissionCalls['patients:view']) && !isset(session()->permissionCalls['appointments:view']),
        'standard CSV skips non-title availability and permission lookups');

    ActivityLogModel::$availabilityCalls = 0;
    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, []);
    session()->finance = true;
    session()->financeRows = $finRows;
    $stdFinRows = csvRows($controller->export());
    check((session()->permissionCalls['finance:view'] ?? 0) === 1, 'finance permission memoized for finance and finance_transfer');
    check(str_contains($stdFinRows[3][7], '300.00 ILS') && str_contains($stdFinRows[2][7], '45.00 ILS')
        && !str_contains($stdFinRows[0][7], '777.00') && !str_contains($stdFinRows[1][7], '888.00'),
        'standard CSV enriches authorized financial titles and withholds missing/foreign');

    // Verify receipt_classify amount, prior/new classification, privacy, and standard/readable CSV compatibility.
    $classifyAvailableMeta = json_encode([
        'source_finance_id'=>91, 'patient_id'=>444, 'booked_currency'=>'ILS', 'total_amount'=>'250.00',
        'previous_classification'=>'separate_income', 'classification'=>'patient_advance',
        'previous_classification_log_id'=>77, 'receipt_terms_hash'=>'PRIVATE-TERMS-HASH',
        'original_receipt_date'=>'2026-11-20', 'business_date'=>'2026-12-22', 'reason'=>'Reclassified advance',
        'request_key'=>'PRIVATE-KEY', 'input_hash'=>'PRIVATE-HASH',
    ]);
    $classifyMissingMeta = json_encode([
        'source_finance_id'=>998, 'booked_currency'=>'ILS', 'total_amount'=>'666.00',
        'classification'=>'patient_advance', 'reason'=>'FOREIGN-CLASSIFY-REASON',
        'receipt_terms_hash'=>'PRIVATE-TERMS-HASH',
    ]);
    $classifyRows = [
        ['id'=>21, 'entity_type'=>'finance', 'entity_id'=>998, 'action'=>'receipt_classify',
            'ip_address'=>'198.51.100.88', 'metadata'=>$classifyMissingMeta],
        ['id'=>20, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'receipt_classify',
            'ip_address'=>'198.51.100.87', 'metadata'=>$classifyAvailableMeta],
    ];
    foreach ([[false,true], [true,false], [true,true]] as [$view, $team]) {
        $canFinance = $view && $team;
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
        session()->finance = $view;
        session()->teamEarnings = $team;
        session()->financeRows = $classifyRows;
        $json = $controller->api()->json;
        $readableCsv = $controller->export()->body;
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, []);
        session()->finance = $view;
        session()->teamEarnings = $team;
        session()->financeRows = $classifyRows;
        $standardRows = csvRows($controller->export());

        $encoded = json_encode($json);
        foreach ([$encoded, $readableCsv, json_encode($standardRows)] as $output) {
            check(!str_contains($output, 'PRIVATE-'), 'private classify fields excluded');
            check(!str_contains($output, '666.00') && !str_contains($output, 'FOREIGN-CLASSIFY-REASON'), 'missing finance classify withheld');
        }
        if (!$canFinance) {
            check($json['activities'][1]['details'] === [] && !isset($json['activities'][1]['entity_url']), 'classify withheld without finance:view');
            check(!str_contains($encoded, '250.00') && !str_contains($readableCsv, '250.00') && !str_contains($standardRows[1][7], '250.00'), 'classify amount withheld without finance:view');
        } else {
            check(($json['activities'][1]['entity_url'] ?? '') === base_url('finance/91'), 'classify links to finance record');
            check(str_contains($json['activities'][1]['title'], '250.00 ILS'), 'classify amount in API title');
            check(($json['activities'][1]['details'][lang('ActivityLog.previousClassification')] ?? '') === lang('ActivityLog.classification_separate_income'), 'prior classification in API');
            check(($json['activities'][1]['details'][lang('ActivityLog.newClassification')] ?? '') === lang('ActivityLog.classification_patient_advance'), 'new classification in API');
            check(str_contains($readableCsv, '250.00 ILS') && str_contains($readableCsv, lang('ActivityLog.previousClassification')) && str_contains($readableCsv, lang('ActivityLog.newClassification')), 'classify details in readable CSV');
            check(str_contains($standardRows[1][7], '250.00 ILS'), 'classify amount in standard CSV description');
        }
    }
    // Byte-for-byte CSV parity across all supported modules/actions (authorized vs restricted),
    // comparing optimized export() output directly against full ActivityPresentation::present().
    $parityRows = [
        ['id'=>501, 'entity_type'=>'patient', 'entity_id'=>33, 'action'=>'create', 'metadata'=>'{}'],
        ['id'=>502, 'entity_type'=>'patient', 'entity_id'=>33, 'action'=>'update', 'metadata'=>'{}'],
        ['id'=>503, 'entity_type'=>'patient', 'entity_id'=>33, 'action'=>'contract_sign', 'user_id'=>null, 'first_name'=>null, 'last_name'=>null, 'metadata'=>'{"actor_type":"kiosk","staff_user_id":null}'],
        ['id'=>504, 'entity_type'=>'patient', 'entity_id'=>33, 'action'=>'attachment_upload', 'metadata'=>'{}'],
        ['id'=>505, 'entity_type'=>'appointment', 'entity_id'=>44, 'action'=>'create', 'metadata'=>'{"rebooked_from":41}'],
        ['id'=>506, 'entity_type'=>'appointment', 'entity_id'=>44, 'action'=>'status', 'description'=>'Appointment visit stage changed from scheduled to arrived', 'metadata'=>'{"checkout_override":true,"reason":"Verified arrival"}'],
        ['id'=>507, 'entity_type'=>'appointment', 'entity_id'=>44, 'action'=>'reschedule', 'metadata'=>'{"before":{"appointment_date":"2026-12-01","appointment_time":"10:00:00"},"after":{"appointment_date":"2026-12-02","appointment_time":"11:00:00"}}'],
        ['id'=>508, 'entity_type'=>'appointment', 'entity_id'=>44, 'action'=>'schedule_amendment', 'metadata'=>'{"before":{"duration":30},"after":{"duration":45}}'],
        ['id'=>509, 'entity_type'=>'treatment', 'entity_id'=>55, 'action'=>'create', 'description'=>'Treating doctor #1 → #7', 'metadata'=>'{}'],
        ['id'=>510, 'entity_type'=>'treatment', 'entity_id'=>55, 'action'=>'update', 'description'=>'Treating doctor #1 → #7', 'metadata'=>'{}'],
        ['id'=>511, 'entity_type'=>'treatment', 'entity_id'=>55, 'action'=>'update', 'description'=>'Routine note edit', 'metadata'=>'{}'],
        ['id'=>512, 'entity_type'=>'examination', 'entity_id'=>66, 'action'=>'create', 'metadata'=>'{}'],
        ['id'=>513, 'entity_type'=>'examination', 'entity_id'=>66, 'action'=>'update', 'description'=>'Treating doctor #2 → #9', 'metadata'=>'{}'],
        ['id'=>514, 'entity_type'=>'examination', 'entity_id'=>66, 'action'=>'sign_note', 'metadata'=>'{}'],
        ['id'=>515, 'entity_type'=>'prescription', 'entity_id'=>77, 'action'=>'create', 'metadata'=>'{}'],
        ['id'=>516, 'entity_type'=>'prescription', 'entity_id'=>77, 'action'=>'update', 'description'=>'Treating doctor #3 → #8', 'metadata'=>'{}'],
        ['id'=>517, 'entity_type'=>'inventory', 'entity_id'=>88, 'action'=>'usage', 'metadata'=>'{}'],
        ['id'=>518, 'entity_type'=>'inventory', 'entity_id'=>88, 'action'=>'receive_stock', 'metadata'=>'{}'],
        ['id'=>519, 'entity_type'=>'supplier', 'entity_id'=>99, 'action'=>'update', 'metadata'=>'{}'],
        ['id'=>520, 'entity_type'=>'contract', 'entity_id'=>111, 'action'=>'create', 'metadata'=>'{}'],
        ['id'=>521, 'entity_type'=>'user', 'entity_id'=>122, 'action'=>'update', 'metadata'=>'{}'],
        ['id'=>522, 'entity_type'=>'auth', 'entity_id'=>null, 'action'=>'password_reset_failed', 'metadata'=>'{"reason":"SMTP_SEND_FAILED"}'],
        ['id'=>523, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'payment', 'metadata'=>$legacyPaymentMeta],
        ['id'=>524, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'void', 'metadata'=>'{"amount_base":"50.00","booked_currency":"ILS","reason":"Duplicate entry"}'],
        ['id'=>525, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'receipt_apply', 'metadata'=>'{"amount":"100.00","booked_currency":"ILS","balances":{"101":{"before":"200.00","after":"100.00"}}}'],
        ['id'=>526, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'receipt_move', 'metadata'=>'{"amount":"50.00","booked_currency":"ILS","balances":{"101":{"before":"100.00","after":"150.00"}}}'],
        ['id'=>527, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'receipt_release', 'metadata'=>$receiptMeta],
        ['id'=>528, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'receipt_classify', 'metadata'=>$classifyAvailableMeta],
        ['id'=>529, 'entity_type'=>'finance', 'entity_id'=>998, 'action'=>'receipt_classify', 'metadata'=>$classifyMissingMeta],
        ['id'=>530, 'entity_type'=>'finance_transfer', 'entity_id'=>89, 'action'=>'transfer_create', 'metadata'=>'{"amount":"180.00","booked_currency":"ILS","from_account":"safe_cash","to_account":"bank"}'],
        ['id'=>531, 'entity_type'=>'finance_transfer', 'entity_id'=>89, 'action'=>'transfer_reverse', 'metadata'=>$secretMeta],
        ['id'=>532, 'entity_type'=>'finance_transfer', 'entity_id'=>999, 'action'=>'transfer_reverse', 'metadata'=>$missingTransferMeta],
    ];
    $fullModules = [
        'patients:view'=>'patient', 'appointments:view'=>'appointment', 'treatments:view'=>'treatment',
        'examinations:view'=>'examination', 'prescriptions:view'=>'prescription', 'inventory:view'=>'inventory',
        'users:view'=>'user', 'finance:view'=>'finance',
    ];
    $parityAvailable = [
        17 => [
            'patient'=>[33=>33], 'appointment'=>[44=>44], 'treatment'=>[55=>55],
            'examination'=>[66=>66], 'prescription'=>[77=>77], 'inventory'=>[88=>88],
            'supplier'=>[99=>99], 'contract'=>[111=>111], 'user'=>[122=>122],
            'finance'=>[91=>91], 'finance_transfer'=>[89=>89],
        ],
    ];
    $refCsv = static function (array $rows, array $permMap, array $avail, bool $readable): string {
        $base = [
            'clinic_id'=>17, 'user_id'=>9, 'first_name'=>'Test', 'last_name'=>'تجربة',
            'email'=>'staff@example.invalid', 'action'=>'update', 'entity_type'=>'patient',
            'entity_id'=>33, 'created_at'=>'2026-01-02 03:04:05', 'description'=>DESCRIPTION,
            'ip_address'=>'192.0.2.1', 'user_agent'=>'Synthetic',
        ];
        $handle = fopen('php://temp', 'w+');
        if ($readable) {
            \App\Libraries\ActivityPresentation::readableCsv($handle);
        } else {
            \App\Libraries\ActivityPresentation::csv($handle, ['ID','Date','User','Email','Action','Entity Type','Entity ID','Description','IP Address','User Agent']);
        }
        $typeModules = [
            'patient'=>'patients:view', 'appointment'=>'appointments:view', 'treatment'=>'treatments:view',
            'examination'=>'examinations:view', 'prescription'=>'prescriptions:view', 'inventory'=>'inventory:view',
            'supplier'=>'inventory:view', 'contract'=>'patients:view', 'user'=>'users:view',
            'finance'=>'finance:view', 'finance_transfer'=>'finance:view',
        ];
        foreach ($rows as $row) {
            $row += $base;
            $type = $row['entity_type'];
            $id = (int) ($row['entity_id'] ?? 0);
            $allowed = isset($typeModules[$type]) && !empty($permMap[$typeModules[$type]]);
            $inspect = $allowed && $id > 0 && isset($avail[17][$type][$id]);
            if ($inspect && $type === 'finance' && $row['action'] === 'payment') {
                $row['receipt_amount'] = '45.00';
            }
            if ($inspect && $type === 'appointment' && $row['action'] === 'status' && empty($permMap['finance:view'])) {
                $row['metadata'] = null;
            }
            $activity = \App\Libraries\ActivityPresentation::present($row, false, $inspect);
            if ($readable) {
                \App\Libraries\ActivityPresentation::readableCsv($handle, $activity);
            } else {
                \App\Libraries\ActivityPresentation::csv($handle, [$activity['id'], $activity['created_at'], $activity['user_name'],
                    '', $activity['action'], $activity['entity_type'], $activity['entity_id'], $activity['title'],
                    $activity['ip_address'], '']);
            }
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv;
    };
    $restrictedPerms = array_fill_keys(array_keys($fullModules), false);
    $authorizedPerms = array_fill_keys(array_keys($fullModules), true);
    $clinicalNoFinancePerms = $authorizedPerms;
    $clinicalNoFinancePerms['finance:view'] = false;
    foreach ([$restrictedPerms, $clinicalNoFinancePerms, $authorizedPerms] as $permCase) {
        foreach ([false, true] as $isReadable) {
            $controller->request = $controller->response = $GLOBALS['exchange'] =
                new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, $isReadable ? ['format'=>'readable'] : []);
            session()->customPermissions = $permCase;
            session()->customAvailable = $parityAvailable;
            session()->financeRows = $parityRows;
            ActivityLogModel::$availabilityCalls = 0;
            $actual = $controller->export()->body;
            $expected = $refCsv($parityRows, $permCase, $parityAvailable, $isReadable);
            check($actual === $expected, 'byte-for-byte CSV parity mismatch (readable=' . ($isReadable ? '1' : '0') . ')');
            foreach ($permCase as $permKey => $flag) {
                check((session()->permissionCalls[$permKey] ?? 0) <= 1, "permission memoized: $permKey");
            }
        }
    }

    // Same controller instance must NOT reuse permissions or availability across requests or clinics.
    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
    session()->expectedClinic = 17;
    session()->customPermissions = $authorizedPerms;
    session()->customAvailable = [
        17 => ['finance'=>[91=>91], 'finance_transfer'=>[89=>89]],
        18 => ['finance'=>[200=>200]],
    ];
    session()->financeRows = [
        ['id'=>601, 'clinic_id'=>17, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'payment', 'metadata'=>$legacyPaymentMeta],
        ['id'=>602, 'clinic_id'=>17, 'entity_type'=>'finance_transfer', 'entity_id'=>89, 'action'=>'transfer_reverse', 'metadata'=>$secretMeta],
    ];
    $req1 = $controller->export()->body;
    check(str_contains($req1, '45.00 ILS') && str_contains($req1, '300.00 ILS'), 'request 1 clinic 17 authorized');

    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
    session()->expectedClinic = 17;
    session()->customPermissions = $restrictedPerms;
    session()->customAvailable = [17 => ['finance'=>[91=>91], 'finance_transfer'=>[89=>89]]];
    session()->financeRows = [
        ['id'=>601, 'clinic_id'=>17, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'payment', 'metadata'=>$legacyPaymentMeta],
        ['id'=>602, 'clinic_id'=>17, 'entity_type'=>'finance_transfer', 'entity_id'=>89, 'action'=>'transfer_reverse', 'metadata'=>$secretMeta],
    ];
    $req2 = $controller->export()->body;
    $api2 = json_encode($controller->api()->json);
    check(!str_contains($req2, '45.00') && !str_contains($req2, '300.00') && !str_contains($api2, '45.00') && !str_contains($api2, '300.00'),
        'revoked permission not reused on same controller');
    check((session()->permissionCalls['finance:view'] ?? 0) === 2, 'finance permission rechecked per request');

    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>18], true, ['format'=>'readable']);
    session()->expectedClinic = 18;
    session()->customPermissions = $authorizedPerms;
    session()->customAvailable = [
        17 => ['finance'=>[91=>91]],
        18 => ['finance'=>[200=>200]],
    ];
    session()->financeRows = [
        ['id'=>603, 'clinic_id'=>18, 'entity_type'=>'finance', 'entity_id'=>91, 'action'=>'payment', 'metadata'=>$legacyPaymentMeta],
        ['id'=>604, 'clinic_id'=>18, 'entity_type'=>'finance', 'entity_id'=>200, 'action'=>'payment', 'metadata'=>$legacyPaymentMeta],
    ];
    $req3Rows = [];
    $s3 = fopen('php://memory', 'w+');
    fwrite($s3, $controller->export()->body);
    rewind($s3);
    fgetcsv($s3, null, ',', '"', '');
    while (($r = fgetcsv($s3, null, ',', '"', '')) !== false) $req3Rows[$r[0]] = $r;
    fclose($s3);
    check(!str_contains(implode('|', $req3Rows['603']), '45.00') && str_contains(implode('|', $req3Rows['604']), '45.00 ILS'),
        'clinic 17 availability not reused for clinic 18');

    // 2,000-entry availability cache cap must NOT drop permitted results in later batches.
    $overflowAvailable = [17 => ['finance' => [1005=>1005, 3050=>3050, 3105=>3105]]];
    $overflowRows = [];
    for ($i = 1; $i <= 2105; $i++) {
        $eid = 1000 + $i; // 1001..3105 (2,105 distinct IDs across 22 batches)
        $overflowRows[] = [
            'id' => 10000 + $i,
            'clinic_id' => 17,
            'entity_type' => 'finance',
            'entity_id' => $eid,
            'action' => 'payment',
            'metadata' => json_encode(['booked_currency'=>'ILS', 'amount'=>sprintf('%d.00', $i)]),
        ];
    }
    // Repeat cached ID 1005 in the final batch to prove early cache entries remain deduplicated.
    $overflowRows[] = [
        'id' => 12106,
        'clinic_id' => 17,
        'entity_type' => 'finance',
        'entity_id' => 1005,
        'action' => 'payment',
        'metadata' => json_encode(['booked_currency'=>'ILS', 'amount'=>'5.00']),
    ];
    $controller->request = $controller->response = $GLOBALS['exchange'] =
        new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, []);
    session()->expectedClinic = 17;
    session()->customPermissions = $authorizedPerms;
    session()->customAvailable = $overflowAvailable;
    session()->financeRows = $overflowRows;
    ActivityLogModel::$availabilityCalls = 0;
    ActivityLogModel::$maxBatch = 0;
    ActivityLogModel::$queriedIds = [];
    $overflowById = [];
    foreach (csvRows($controller->export()) as $r) {
        $overflowById[$r[0]] = $r[7];
    }
    check(count($overflowById) === 2106, 'all 2106 overflow rows exported');
    check(str_contains($overflowById['10005'], '5.00 ILS'), 'cached permitted row enriched');
    check(str_contains($overflowById['12106'], '5.00 ILS'), 'repeated cached permitted row in batch 22 enriched');
    check(str_contains($overflowById['12050'], '2050.00 ILS'), 'overflow permitted row #2050 NOT dropped');
    check(str_contains($overflowById['12105'], '2105.00 ILS'), 'overflow permitted row #2105 on final batch NOT dropped');
    check(!str_contains($overflowById['12051'], '2051.00') && !str_contains($overflowById['12104'], '2104.00'),
        'overflow missing/foreign rows withheld');
    check(count(array_keys(ActivityLogModel::$queriedIds['finance'] ?? [], 1005, true)) === 1,
        'cached ID 1005 queried only once across 22 batches');
    check(ActivityLogModel::$maxBatch === 100 && (session()->permissionCalls['finance:view'] ?? 0) === 1,
        'bounded batch size and single permission check across 22 batches');

    // Reset stubs cleanly
    session()->expectedClinic = null;
    session()->customAvailable = null;
    session()->customPermissions = null;

    echo "Tenant activity export passed ($locale)\n";
}
