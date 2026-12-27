<?php
declare(strict_types=1);

// Fresh CLI process. No framework boot, database, or file delivery.
namespace CodeIgniter { class Controller { protected $response; } }
namespace CodeIgniter\Filters { interface FilterInterface {} }
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound(): self { return new self(); }
    }
}
namespace CodeIgniter\HTTP {
    interface RequestInterface {}
    class DownloadResponse {
        public string $body;
        public bool $private = false;
        public function setFilePath($path): void { $this->body = file_get_contents($path); }
        public function setContentType($type): self { check($type === (session()->path === 'finance/statements/export' ? 'text/csv' : 'text/html'), 'content type'); return $this; }
        public function setFileName($name): self { check($name === 'account-statement.csv', 'filename'); return $this; }
        public function noCache(): self { $this->private = true; return $this; }
        public function inline(): void { check($this->private, 'no cache'); }
    }
}
namespace App\Libraries {
    class ApiRuntimeContext { public static function getUserId() { return null; } }
    class IonAuth {
        public function loggedIn(): bool { return session()->actor > 0; }
        public function getUserId(): int { return session()->actor; }
    }
}
namespace App\Services {
    class FinanceEmployeePayees {
        public function ready(): bool { return false; }
        public function writable(): bool { return false; }
    }
    class FinanceStatementReadService {
        public const PAGE_SIZE = 100;
        public function accounts(...$args): array { session()->reads++; return []; }
        public function selectedStatement($clinic, $kind, $id, $anchor, $start, $end, $edit, $page,
            $eventPage, $currency, $emit, $tag = null, bool $receive = false, bool $distribute = false, bool $explicitEnd = false): array
        {
            session()->reads++;
            check($clinic === session()->clinic && !$edit && !$receive && !$distribute, 'session scope and read only');
            $directory = [31 => [42 => 'Synthetic & تجربة', 46 => 'Undated', 47 => 'Partial', 44 => 'Empty', 45 => 'Patient'], 99 => [43 => 'Other clinic']];
            if (!isset($directory[$clinic][$id])) return [];
            $account = ['id'=>$id, 'name'=>$directory[$clinic][$id]];
            $scope = $id;
            $base = 'ILS';
            if ($id === 45) {
                check($kind === 'patient' && $explicitEnd === !empty(session()->query['end_date']), 'explicit cutoff');
                $statement = ['currencies'=>['ILS'], 'totals'=>['ILS'=>['opening'=>0,'movement'=>8600,'closing'=>8600]],
                    'rows'=>[], 'events'=>[], 'rows_count'=>0, 'events_count'=>0, 'undated_expense_cash'=>false];
                $statement['patient_balance'] = FinanceDocumentSummary::statementBalance($statement,
                    $explicitEnd ? null : ['unit'=>'ILS','net_cents'=>691000,'available_cents'=>169000]);
                return compact('account','scope','base','statement');
            }
            if (in_array($id, [44,46,47], true)) {
                check([$kind,$start,$end,$currency] === ['patient','','9999-12-31',''], 'all history default');
                $statement = ['totals'=>['ILS'=>['opening'=>0.0,'movement'=>0.0,'closing'=>0.0]], 'currencies'=>['ILS'],
                    'invoice_complete'=>$id === 44, 'empty_projection'=>$id === 44, 'invoice_credit'=>[],
                    'rows'=>[], 'events'=>[], 'rows_count'=>0, 'events_count'=>0, 'undated_expense_cash'=>false];
                if ($id === 47) $statement['totals']['ILS']['closing'] = 123.45;
                $statement['patient_balance'] = FinanceDocumentSummary::statementBalance($statement,
                    FinanceDocumentSummary::statementAccount($statement, $base, []));
                return compact('account','scope','base','statement');
            }
            check([$kind,$start,$end,$currency] === ['provider','2026-01-01','2026-01-31','USD'], 'selection');
            $amounts = ['opening'=>15, 'movement'=>-5, 'closing'=>10];
            $rows = [
                ['id'=>1, 'finance_id'=>1, 'reference'=>'DOC-A', 'document_date'=>'2025-12-01', 'currency'=>'USD'] + $amounts,
                ['id'=>2, 'finance_id'=>2, 'reference'=>'DOC-B', 'document_date'=>'2026-01-02', 'currency'=>'USD',
                    'opening'=>0, 'movement'=>2.25, 'closing'=>2.25],
            ];
            $events = [['reference'=>'PAY-A', 'report_date'=>'2026-01-04', 'event_type'=>'provider_payout_payment',
                'signed_amount_base'=>-18, 'base_currency'=>$base, 'amount_original'=>5, 'currency'=>'USD',
                'finance_id'=>1, 'provider_payout_id'=>1, 'payment_method'=>'cash']];
            $statement = ['totals'=>['USD'=>['opening'=>15, 'movement'=>-2.75, 'closing'=>12.25]],
                'rows_count'=>2, 'events_count'=>1, 'undated_expense_cash'=>false];
            if (session()->eventsOnly) {
                $rows = [];
                $statement['rows_count'] = 0;
                $statement['totals'] = [];
            }
            if ($emit) {
                check($page === null, 'unpaged output');
                foreach ($rows as $row) $emit('rows', [$row]);
                $emit('events', $events);
            } else {
                $statement += compact('rows','events');
            }
            return compact('account','scope','base','statement');
        }
    }
}
namespace {
    use CodeIgniter\Exceptions\PageNotFoundException;
    if (PHP_SAPI !== 'cli') exit(1);
    const APPPATH = __DIR__ . '/../../app/';
    foreach (['Controllers/BaseController','Controllers/ClinicalPrint','Controllers/Finance',
        'Filters/PermissionFilter','Services/FinanceDocumentSummary','Services/FinanceStatementPrint',
        'Services/InvoiceCorrectionMoney','Services/ProviderCurrencySummary','Services/PatientLedgerActions'] as $file) require APPPATH . $file . '.php';
    function check(bool $ok, string $case): void { if (!$ok) throw new RuntimeException($case); }
    function session() { return $GLOBALS['fixture']; }
    function service($name) { return session(); }
    function redirect() { return session(); }
    function log_message($level, $message) { check($level !== 'error', 'unexpected error'); }
    function esc($s) { return htmlspecialchars((string)$s); }
    function site_url($path) { return '/' . $path; }
    function base_url($path) { return site_url($path); }
    function workflow_context_url($path, $return) { return site_url($path); }
    function helper($name) {}
    function asset_version($name) { return 1; }
    function lang($key) {
        [$group,$name] = explode('.', $key);
        return $GLOBALS['labels'][$group][$name];
    }
    function view($name, $data) {
        if ($name === 'components/studio_workflow_navigation') return '';
        check($name === 'finance/partials/statement_results', 'partial');
        extract($data);
        require APPPATH . 'Views/finance/partials/statement_results.php';
    }
    final class Fixture implements CodeIgniter\HTTP\RequestInterface {
        public int $actor = 7, $clinic = 31, $reads = 0;
        public string $permission = 'view', $path = 'finance/statements/print';
        public mixed $enabled = false;
        public bool $eventsOnly = false;
        public int $downloads = 0;
        public function setStatusCode($code) { check($code === 403, 'forbidden'); return $this; }
        public function download($path, $data) {
            check($data === null, 'file download');
            ++$this->downloads;
            $response = new CodeIgniter\HTTP\DownloadResponse();
            $response->setFilePath($path);
            return $response;
        }
        public array $query = [];
        public function getLocale() { return $GLOBALS['locale']; }
        public function get($key) { return ['active_clinic_id'=>$this->clinic,'user_id'=>$this->actor][$key]; }
        public function getGet($key) { return $this->query[$key] ?? null; }
        public function getFlashdata($key) { return null; }
        public function getUri() { return $this; }
        public function getPath() { return $this->path; }
        public function hasHeader($key) { return false; }
        public function to($path) { check($path === '/', 'denial destination'); return $this; }
        public function with($key,$message) { return $this; }
        public function hasPermission($actor,$module,$action) {
            return [$actor,$module] === [7,'finance'] && in_array($action, explode(',', $this->permission), true);
        }
        public function maySeeTeamEarnings($actor, $action): bool { return $actor === 7; }
        public function canAccessFinanceReports(int $clinicId): bool { return false; }
        public function reportGrants(int $clinic): array {
            return ['export'=>$clinic === $this->clinic ? $this->enabled : false];
        }
        public function isFeatureEnabled(...$args) {
            return $args === [$this->clinic, 'exports.enabled', false] && $this->enabled;
        }
    }
    final class Screen extends App\Controllers\Finance {
        private array $data;
        public function __construct() { $this->response = $this->request = $this->permissionService = $this->planGuard = session(); }
        public function extend($name) {}
        public function section($name) {}
        public function endSection() {}
        public function getData() { return $this->data; }
        protected function view(string $name, array $data = [], array $options = []): string {
            check($name === 'finance/statements', 'screen');
            $this->data = $data;
            extract($data);
            ob_start();
            require APPPATH . 'Views/finance/statements.php';
            return ob_get_clean();
        }
    }
    $locale = ($argv[1] ?? '') === 'ar' ? 'ar' : 'en';
    foreach (['Finance','Studio'] as $group) $labels[$group] = require APPPATH . "Language/$locale/$group.php";
    $fixture = new Fixture();
    $controller = new Screen();
    $filter = new App\Filters\PermissionFilter();
    $gate = fn() => $filter->before($fixture, ['finance','view']);
    $deny = function () use ($controller) {
        try {
            $controller->printStatement();
            throw new RuntimeException('expected concealment');
        } catch (PageNotFoundException) {}
    };
    $filters = ['kind'=>'provider','account'=>'42','q'=>'Test & تجربة','start_date'=>'2026-01-01',
        'end_date'=>'2026-01-31','currency'=>'USD'];
    $fixture->query = $filters + ['page'=>'2','event_page'=>'3','clinic_id'=>'99'];
    $fixture->permission = 'export';
    check($gate() === $fixture, 'export alone denied');
    $deny();
    $fixture->permission = 'view';
    $fixture->actor = 0;
    $deny();
    $fixture->actor = 7;
    $fixture->clinic = 0;
    $deny();
    check(!$fixture->reads, 'no reads before authorization');
    $fixture->clinic = 99;
    $deny();
    $fixture->clinic = 31;
    $fixture->query['account'] = '43';
    $deny();
    unset($fixture->query['account']);
    $deny();
    check(!str_contains($controller->statements(), '/statements/print'), 'no selection');
    $fixture->query['account'] = '42';
    check($gate() === null, 'view allowed');
    $screen = $controller->statements();
    check(!str_contains($screen, '/statements/export'), 'no export');
    check(preg_match('~href="/finance/statements/print\?([^"]+)"~', $screen, $match) === 1, 'print link');
    parse_str(html_entity_decode($match[1]), $fixture->query);
    check($fixture->query === $filters, 'link scope without page or clinic');
    $print = $controller->printStatement()->body;
    foreach ([$screen,$print] as $html) {
        foreach (['Synthetic &amp; تجربة','DOC-A','DOC-B','PAY-A','15.00','-2.75','12.25','-18.00 ILS','5.00','USD',
            '2026-01-01','2026-01-31',lang('Finance.statementTotals')] as $value) check(str_contains($html,$value), $value);
    }
    check(!preg_match('~<(a |form|button|script)~', $print), 'read-only print');
    $fixture->eventsOnly = true;
    foreach ([$controller->statements(), $controller->printStatement()->body] as $activity) {
        check(str_contains($activity, 'PAY-A') && !str_contains($activity, lang('Finance.statementEmpty'))
            && !str_contains($activity, lang('Finance.statementDocuments')), 'events without documents');
    }
    $fixture->eventsOnly = false;
    $fixture->query = ['account'=>'44'];
    $empty = $controller->printStatement()->body;
    $interactiveEmpty = $controller->statements();
    check(substr_count($interactiveEmpty, lang('Finance.statementEmptyAllHistory')) === 1
        && !str_contains($interactiveEmpty, lang('Finance.statementEmpty'))
        && !str_contains($empty, lang('Finance.statementEmpty'))
        && !str_contains($interactiveEmpty, lang('Finance.statementNoEvents'))
        && !str_contains($interactiveEmpty, lang('Finance.statementMovementHelp'))
        && !str_contains($interactiveEmpty, lang('Finance.invoiceOutstanding'))
        && !str_contains($interactiveEmpty, lang('Finance.statementTotals')), 'compact interactive empty account');
    foreach ([$interactiveEmpty, $empty] as $html) {
        check(str_contains($html, lang('Finance.noNetBalance')) && str_contains($html, '0.00 ILS')
            && !str_contains($html, lang('Finance.reviewAccount')), 'verified empty balance');
    }
    foreach (['allHistory','statementEmptyAllHistory','statementNoEvents','statementTotals','invoiceOutstanding','statementMovementHelp'] as $key) {
        check(str_contains($empty, lang('Finance.' . $key)), $key);
    }
    foreach ([46,47] as $id) {
        $fixture->query = ['account'=>(string)$id];
        foreach ([$controller->statements(), $controller->printStatement()->body] as $html) {
            foreach (['reviewAccount','statementPartialTotals','statementNoResults'] as $key) {
                check(str_contains($html, lang('Finance.' . $key)), $key);
            }
            foreach (['statementTotals','statementEmptyAllHistory','statementEmpty','noNetBalance'] as $key) {
                check(!str_contains($html, lang('Finance.' . $key)), 'unverified ' . $key);
            }
            if ($id === 47) check(str_contains($html, '123.45'), 'retain known dated amount');
        }
    }
    $fixture->query = $filters;
    $fixture->permission = '';
    $deny();
    $fixture->path = 'finance/statements/export';
    $exportGate = fn() => $filter->before($fixture, ['finance','export']);
    $fixture->query += ['page'=>'2','event_page'=>'3','clinic_id'=>'99'];
    $fixture->permission = 'view,export';
    check(!str_contains($controller->statements(), '/statements/export'), 'disabled plan');
    $fixture->enabled = 1;
    check(!str_contains($controller->statements(), '/statements/export'), 'nonboolean grant');
    $fixture->enabled = true;
    $authorized = $controller->statements();
    check(preg_match('~href="/finance/statements/export\?([^"]+)"~', $authorized, $match) === 1, 'CSV link');
    parse_str(html_entity_decode($match[1]), $fixture->query);
    check($fixture->query === $filters, 'CSV applied filters only');
    $reads = $fixture->reads;
    foreach ([
        ['view,export',false,7,31], ['view',true,7,31], ['export',true,7,31],
        ['view,export',true,0,31], ['view,export',true,7,0],
    ] as [$fixture->permission,$fixture->enabled,$fixture->actor,$fixture->clinic]) {
        if ($fixture->actor && $fixture->clinic) {
            check(($exportGate() === null) === ($fixture->permission !== 'view'), 'route export permission');
        }
        check($controller->exportStatement() === $fixture && $reads === $fixture->reads && !$fixture->downloads,
            'denied before reading or downloading');
    }
    $fixture->clinic = 31;
    foreach ([['account'=>'43'], ['account'=>''], ['start_date'=>'2026-02-01'], ['currency'=>'bad'],
        ['start_date'=>['2026-01-01']], ['end_date'=>['2026-01-31']], ['currency'=>['USD']], ['kind'=>'0'],
        ['end_date'=>"2026-01-31\0"],
    ] as $invalid) {
        $fixture->query = $invalid + $filters;
        try {
            $controller->exportStatement();
            throw new RuntimeException('expected invalid selection denial');
        } catch (PageNotFoundException) {}
    }
    check(!$fixture->downloads, 'no invalid attachment');
    $fixture->query = $filters + ['clinic_id'=>'99','page'=>'2','event_page'=>'3'];
    $csv = $controller->exportStatement()->body;
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $csv);
    rewind($stream);
    check(fread($stream, 3) === "\xEF\xBB\xBF", 'BOM');
    $records = [];
    while (($record = fgetcsv($stream, null, ',', '"', '')) !== false) $records[] = $record;
    fclose($stream);
    $balances = [lang('Finance.statementOpening'),lang('Finance.statementMovement'),lang('Finance.statementClosing')];
    check($records === [
        [lang('Finance.accountStatements'),'Synthetic & تجربة','2026-01-01','2026-01-31','USD'],
        [lang('Finance.currency'),...$balances],
        ['USD','15.00','-2.75','12.25'],
        [null],
        [lang('Finance.transactionId'),lang('Finance.transactionDate'),lang('Finance.currency'),...$balances],
        ['DOC-A','2025-12-01','USD','15.00','-5.00','10.00'],
        ['DOC-B','2026-01-02','USD','0.00','2.25','2.25'],
        [null],
        [lang('Finance.transactionId'),lang('Finance.date'),lang('Finance.type'),lang('Finance.statementBaseMovement'),
            lang('Finance.bookedCurrency'),lang('Finance.statementOriginalAmount'),lang('Finance.currency'),lang('Finance.method')],
        ['PAY-A','2026-01-04',lang('Finance.providerPayout'),'-18.00','ILS','5.00','USD',lang('Finance.cash')],
    ], 'localized statement CSV');
    $fixture->query = ['account'=>'44'];
    $emptyCsv = $controller->exportStatement()->body;
    check(str_contains($emptyCsv, lang('Finance.noNetBalance')) && str_contains($emptyCsv, 'ILS,0.00,0.00,0.00')
        && !str_contains($emptyCsv, lang('Finance.reviewAccount')), 'verified empty CSV');
    $fixture->query = ['account'=>'45', 'page'=>'2'];
    $patientCsv = $controller->exportStatement()->body;
    $summary = array_map(static fn($line)=>str_getcsv($line, ',', '"', ''), explode("\n", $patientCsv));
    check($summary[1] === [lang('Finance.currency'),lang('Finance.patientOwes'),lang('Finance.invoiceOutstanding'),lang('Finance.unappliedMoney')]
        && $summary[2] === ['ILS','6910.00','8600.00','1690.00'] && $summary[4] === ['ILS','0.00','8600.00','8600.00'], 'patient net then gross CSV');
    $fixture->path = 'finance/statements/print';
    $fixture->permission = 'view';
    $patientScreen = $controller->statements();
    $patientPrint = $controller->printStatement()->body;
    foreach ([$patientScreen, $patientPrint] as $html) {
        foreach ([lang('Finance.patientOwes'), '6,910.00 ILS', '8,600.00 ILS', '1,690.00 ILS', lang('Finance.statementInvoiceClosing')] as $value) {
            check(str_contains($html, $value), $value);
        }
        check(str_contains($html, lang('Finance.statementNoResults'))
            && !str_contains($html, lang('Finance.statementEmptyAllHistory'))
            && !str_contains($html, lang('Finance.statementEmpty')), 'no end date without proof of empty history');
        check(strpos($html, '6,910.00 ILS') < strpos($html, lang('Finance.statementTotals')), 'net first');
    }
    foreach (['2026-01-31','9999-12-31'] as $end) {
        $fixture->query['end_date'] = $end;
        $fixture->path = 'finance/statements/print';
        $outputs = [$controller->statements(), $controller->printStatement()->body];
        $fixture->path = 'finance/statements/export';
        $fixture->permission = 'view,export';
        foreach ($outputs as $html) {
            check(str_contains($html, lang('Finance.statementEmpty')), 'explicit end date retained');
        }
        $outputs[] = $controller->exportStatement()->body;
        foreach ($outputs as $output) {
            check(str_contains($output, lang('Finance.statementDatedCredit')) && !str_contains(str_replace(',', '', $output), '1690.00'), 'dated credit withheld');
        }
    }
    echo match ($argv[2] ?? '') {
        'patient-screen'=>$patientScreen, 'patient-print'=>$patientPrint, 'screen'=>$authorized, 'csv'=>$csv, 'print'=>$print, default=>"Statement print and CSV passed ($locale)\n",
    };
}
