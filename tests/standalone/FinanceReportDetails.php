<?php
// Exercise the Studio report and export contract with synthetic rows, no framework or database.
namespace App\Services {
    class FinanceObligationReadService {
        public function billedInvoices(): array {
            return [
                ['transaction_id'=>'INV-2','issued_on'=>'2024-02-20','booked_currency'=>' ils ','billed'=>'12.50'],
                ['transaction_id'=>'INV-3','issued_on'=>'2024-02-21','booked_currency'=>'?','billed'=>null],
            ];
        }
    }
}
namespace App\Controllers {
    class BaseController { protected $request; }
    trait ClinicalPrint {}
}
namespace {
    use App\Services\FinanceAnalysis;
    use App\Services\FinanceCashReadService as Cash;
    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    foreach (['Services/FinanceAnalysis','Services/FinanceCashReadService','Services/ProviderCurrencySummary','Controllers/Finance'] as $file) {
        require APPPATH . $file . '.php';
    }
    function check($ok, $case) { if (!$ok) throw new RuntimeException($case); }
    function lang($key) {
        [$group,$name] = explode('.', $key, 2);
        return $GLOBALS['labels'][$group][$name] ?? $key;
    }
    function helper($key) {}
    function csrf_token() { return 'csrf'; }
    function csrf_field() { return ''; }
    function asset_version($key) { return '1'; }
    function formatDate($date) { return $date; }
    function has_permission($module,$action) { return $action === 'export'; }
    function base_url($path) { return '/' . $path; }
    function esc($text) { return htmlspecialchars((string)$text); }
    function view($name, $data = []) {
        if ($name !== 'finance/partials/studio_analysis_ledger') return '';
        extract($data);
        ob_start();
        require APPPATH . 'Views/' . $name . '.php';
        return ob_get_clean();
    }
    $report = new class extends App\Controllers\Finance {
        public function __construct() { $this->request = $this; }
        public function getBody() { return ''; }
        public function getHeaderLine($name) { return ''; }
        public function section($key) {}
        public function endSection() {}
        public function extend($key) {}
        public function getData() { return $this->data; }
        public array $data;
        public function render($detail, $export, $billed = '24.00', $voids = 2.0) {
            $invoice = ['transaction_id'=>'INV-1','issued_on'=>'2024-02-21','booked_currency'=>'ILS','billed'=>$billed];
            $this->data = ['detail'=>$detail,'can_export_finance'=>$export,'start_date'=>'2024-02-15','end_date'=>'2024-03-10',
                'monthly_periods'=>['2024-02','2024-03'],'monthly_revenue_labels'=>['Feb','Mar'],'monthly_revenue_values'=>[25,0],
                'stats'=>['voided_receipts'=>$voids],'reporting_currency'=>'ILS','event_size'=>25,'event_count'=>26,
                'ledger_rows'=>$detail === 'billed' ? array_fill(0,26,$invoice) : []];
            extract($this->data);
            ob_start();
            require APPPATH . 'Views/finance/reports.php';
            return html_entity_decode(ob_get_clean());
        }
    };
    $valid = new ReflectionMethod($report, 'validExport');
    $input = ['export_request'=>str_repeat('a',32),'start_date'=>'2024-02-15','end_date'=>'2024-03-10'];
    $rows = [];
    foreach (['payment','void','refund','expense','vendor_refund','providerRepayment','adjustment','transfer_in'] as $type) {
        $rows[] = ['event_type'=>$type,'event_source'=>$type === 'providerRepayment' ? 'provider_payout_payment' : 'direct_transaction',
            'report_date'=>'2024-02-15','amount_base'=>25];
    }
    foreach (array_keys(Cash::DETAILS) as $i=>$detail) {
        $events = Cash::filterEvents($rows, '', '', $detail);
        check(array_column($events,'event_type') === array_column(array_map(fn($id)=>$rows[$id],
            [[0],[1],[2],[3,4],[5],range(0,5)][$i]),'event_type'), $detail);
        check($valid->invoke($report,$input+['include_all_events'=>'1','detail'=>$detail]), 'cash export');
    }
    $rows[] = ['report_date'=>'2024-02-14'] + $rows[0];
    check(Cash::monthlyCollections($rows,'2024-02-15','2024-03-10') === ['2024-02'=>25.0,'2024-03'=>0.0], 'partial months');
    $billing = $input+['include_all_events'=>'0','detail'=>'billed'];
    check($valid->invoke($report,$billing), 'billing export');
    foreach ([['status'=>'paid'],['all_history'=>'1'],['detail'=>'gross_collections'],['include_all_events'=>'1'],
        ['detail'=>[]],['detail'=>'unknown'],['end_date'=>'2024-02-30']] as $bad) {
        check(!$valid->invoke($report,$bad+$billing), 'mixed filters');
    }
    $expense = ['event_type'=>'expense', 'amount_base'=>null];
    $void = ['event_type'=>'void', 'amount_base'=>2.0];
    $emptyVoids = FinanceAnalysis::summarize([$expense, ['event_type'=>'vendor_refund', 'is_void'=>true, 'amount_base'=>1.0]]);
    check($emptyVoids['voided_receipts'] === 0.0 && $emptyVoids['net_clinic_cash'] === null, 'No receipt voids with unknown expenses');
    check(FinanceAnalysis::summarize([$void])['voided_receipts'] === 2.0, 'Known receipt void');
    $uncertainVoids = FinanceAnalysis::summarize([$expense, $void]);
    check($uncertainVoids['voided_receipts'] === null
        && FinanceAnalysis::summarize([['amount_base'=>null] + $void])['voided_receipts'] === null, 'Preserve unavailable receipt voids');
    foreach (['en','ar'] as $locale) {
        foreach (['Finance','Studio'] as $group) $labels[$group] = require APPPATH . "Language/$locale/$group.php";
        foreach ([$emptyVoids, $uncertainVoids] as $stats) {
            $html = $report->render('gross_collections', true, voids: $stats['voided_receipts']);
            check(str_contains($html, 'detail=voided_receipts') === ($stats['voided_receipts'] === null), 'Receipt void detail visibility');
        }
        foreach ([0, 1, 2] as $count) {
            $ledger = view('finance/partials/studio_analysis_ledger', ['event_count'=>$count,
                'start_date'=>'2024-02-15', 'end_date'=>'2024-03-10']);
            $label = $count === 1 ? ($locale === 'en' ? 'external cash movement' : 'حركة نقدية خارجية')
                : lang('Finance.externalCashEvents');
            check(str_contains($ledger, "<span>$count $label</span>"), 'Localized cash event count');
        }
        $csv = (new ReflectionMethod($report, 'billingExport'))->invoke($report, 1, '2024-02-15', '2024-03-10');
        $lines = iterator_to_array($csv);
        check(str_getcsv($lines[3])[3] === 'ILS', 'Normalized billed currency');
        check(array_slice(str_getcsv(trim($lines[4])), 2) === [lang('Finance.historicalBalanceUnavailable'),
            lang('Finance.providerCurrencyUnknown')], 'Unavailable billed evidence');
        $unknown = strstr($report->render('billed', true, null), 'record-panel analysis-ledger');
        check(substr_count($unknown, '<td><bdi>'.lang('Finance.historicalBalanceUnavailable').'</bdi></td>') === 25
            && !str_contains($unknown, lang('Finance.providerCurrencyUnavailable')), 'Unknown history with known ILS');
        foreach (['billed','gross_collections'] as $detail) {
            $html = $report->render($detail,true);
            preg_match_all('/href="([^"]+)"/', $html, $links);
            $seen = [];
            foreach ($links[1] as $url) {
                parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $params);
                if (empty($params['detail'])) continue;
                $key = $params['detail'];
                check($key === 'billed' || isset(Cash::DETAILS[$key]), 'Unsupported detail ' . $key);
                $seen[] = $key;
            }
            check(!array_diff(['billed', ...array_keys(Cash::DETAILS)], $seen), 'Missing report detail');
            foreach (['2024-02-15&end_date=2024-02-29','2024-03-01&end_date=2024-03-10'] as $range) {
                check(str_contains($html,$range.'&detail=gross_collections#analysis-events'), 'month range');
            }
            check(str_contains($html,'detail='.$detail.'&start_date=') && str_contains($html,'event_page=2'), 'pagination');
            check(str_contains($html,'name="detail" value="'.$detail.'"') && str_contains($html,lang('Finance.profitCostGap')), 'export and profit');
            check(substr_count($html,'INV-1') === ($detail === 'billed' ? 25 : 0), 'invoice page size');
            check(!str_contains($report->render($detail,false),'/finance/export'), 'denied');
        }
    }
    echo "Finance details, filters, EN/AR pagination and CSV contract passed.\n";
}
