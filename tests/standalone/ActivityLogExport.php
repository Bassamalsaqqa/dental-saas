<?php

declare(strict_types=1);

// Fresh CLI process only. No framework bootstrap, database or persisted export.
namespace App\Controllers {
    class BaseController
    {
        public object $request;
        public object $response;
        public function view(string $view, array $data): string { return $view; }
    }
}

namespace App\Models {
    class ActivityLogModel
    {
        public static int $reads = 0;
        public static int $availabilityCalls = 0;
        public static int $paymentEnrichCalls = 0;
        public static int $maxBatch = 0;
        public function getFiltersByClinic(int $clinic): array
        {
            self::$reads++;
            return [];
        }
        public function availableRecords(int $clinic, array $rows, array $links): array
        {
            self::$availabilityCalls++;
            self::$maxBatch = max(self::$maxBatch, count($rows));
            check($clinic === 17 && !isset($links['appointment']), 'no unauthorized record lookup');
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
            check($clinic === 17, 'payment enrichment clinic scoped');
            foreach ($rows as &$row) {
                if (($row['entity_type'] ?? '') === 'finance' && ($row['action'] ?? '') === 'payment'
                    && (int) ($row['entity_id'] ?? 0) === 91) {
                    $row['receipt_amount'] = '45.00';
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
            check(!$this->group && ($this->conditions['activity_logs.clinic_id'] ?? null) === 17, 'session clinic');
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
        public bool $patients = false;
        public bool $finance = false;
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
    function session(): Exchange { return $GLOBALS['exchange']; }
    function redirect(): Exchange { return session(); }
    function has_permission($resource, $verb): bool
    {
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
    $all = csvRows(runExport(['clinic_id'=>18]));
    check(array_column($all, 0) === ['5','4','3','2','1'], 'scope');
    check($all[2][2] === lang('ActivityLog.patientKiosk') && $all[3][2] === lang('ActivityLog.unknownActor'), 'actor attribution');
    $filters = ['entity_type'=>'patient', 'action'=>'update'];
    foreach ([['user'=>'تجربة'], ['user_id'=>'9'], ['user'=>'staff@'], ['user'=>'Test']] as $actor) {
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
    foreach ([false, true] as $canFinance) {
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
        session()->finance = $canFinance;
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
    // Verify export processes >100 rows in bounded batches (<=100 rows per availability/enrichment call).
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
    check(ActivityLogModel::$availabilityCalls === 2 && ActivityLogModel::$paymentEnrichCalls === 2, 'bounded export batches');
    check(ActivityLogModel::$maxBatch === 100, 'export batch capped at 100');
    check(str_contains($batchedCsv, '45.00 ILS'), 'batched legacy payment enriched');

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
    foreach ([false, true] as $canFinance) {
        session()->finance = $canFinance;
        session()->financeRows = $classifyRows;
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, ['format'=>'readable']);
        session()->finance = $canFinance;
        session()->financeRows = $classifyRows;
        $json = $controller->api()->json;
        $readableCsv = $controller->export()->body;
        $controller->request = $controller->response = $GLOBALS['exchange'] =
            new Exchange(['user_id'=>7,'active_clinic_id'=>17], true, []);
        session()->finance = $canFinance;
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
    echo "Tenant activity export passed ($locale)\n";
}
