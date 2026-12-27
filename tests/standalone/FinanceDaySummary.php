<?php
// php -n tests/standalone/FinanceDaySummary.php. No framework, network, sessions or database.
use App\Services\FinanceCashReadService;
use App\Services\FinanceDaySummary;

if (PHP_SAPI !== 'cli') exit(2);
$root = dirname(__DIR__, 2);
foreach (['FinanceCashReadService', 'ProviderCurrencySummary', 'FinanceTreasuryService', 'FinanceDocumentSummary', 'InvoiceCorrectionMoney', 'StandaloneReceiptProjection', 'FinanceDaySummary'] as $service) {
    require "$root/app/Services/$service.php";
}
$checks = 0;
function same($expected, $actual): void
{
    global $checks;
    ++$checks;
    if ($expected !== $actual) {
        throw new RuntimeException("Check $checks failed: " . var_export([$expected, $actual], true));
    }
}
$day = '2026-12-22';
$project = static fn(array $rows, array $undated = [], int $page = 0, string $currency = 'ILS', int $drawer = 0): array =>
    FinanceDaySummary::project(['reporting_currency' => $currency, 'rows' => $rows,
        'summary' => ['undated_expense_accounts' => $undated]], $day, $page, $drawer);
$event = static function (int $id, string $type, string $value, string $kind = 'invoice') use ($day): array {
    $row = FinanceCashReadService::settlementEvent([
        'id'=>$id, 'finance_transaction_type'=>$kind, 'finance_id'=>99, 'patient_id'=>5,
        'patient_first_name'=>'<Test>', 'amount'=>$value, 'type'=>$type, 'payment_date'=>$day,
        'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'booked_currency'=>'ILS',
        'settlement_currency'=>'ILS', 'settlement_amount_original'=>$value, 'settlement_exchange_rate'=>'1.000000',
    ]);
    $row['external_direction'] = $row['signed_amount_base'] > 0 ? 'in' : 'out';
    if ($type === 'void') {
        $row['event_type'] = 'void';
        $row += ['original_date'=>$day, 'original_id'=>1, 'original_method'=>'cash', 'original_account'=>'safe_cash'];
    }
    return $row;
};
$payment = $event(1, 'payment', '200.00');
$void = $event(2, 'void', '200.00');
$card = ['payment_method'=>'card', 'liquidity_account'=>'bank', 'event_source'=>'direct_transaction'] + $event(3, 'payment', '800.00');
$supplier = $event(4, 'refund', '100.00', 'expense');
$refund = $event(5, 'refund', '50.25');
$adjustment = $event(6, 'adjustment', '300.00');
$expense = $event(7, 'payment', '10.10', 'expense');
$example = $project([$payment, $card, $void, $supplier, $adjustment]);
same(100000, $example['totals']['gross']);
same(20000, $example['totals']['corrections']);
same(0, $example['totals']['refunds']);
same(80000, $example['totals']['net']);
same(10000, $example['totals']['supplier']);
same(10000, array_sum($example['cash']));
same(4, $example['count']);
same(0, $project([$payment, $void])['totals']['net']);
$direct = ['event_source'=>'direct_transaction', 'id'=>99] + $payment;
$directVoid = FinanceCashReadService::settlementEvent([
    'type'=>'void', 'finance_transaction_type'=>'payment', 'direct_method'=>'cash', 'direct_account'=>'safe_cash',
    'id'=>42, 'finance_id'=>99, 'invoice_transaction_id'=>'PAY-099', 'patient_id'=>5, 'amount'=>'200.00',
    'direct_date'=>$day, 'payment_date'=>$day, 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash',
    'booked_currency'=>'ILS', 'settlement_currency'=>'ILS', 'settlement_amount_original'=>'200.00',
    'settlement_exchange_rate'=>'1.000000',
]);
same('PAY-099 / PMT-42', $directVoid['reference']);
same(0, $project([$direct, $directVoid])['totals']['net']);
same(0, array_sum($project([$direct, $directVoid])['cash']));
same(0, $project([$direct, $directVoid])['totals']['refunds']);
same(20000, $project([['original_date'=>'2026-12-21'] + $directVoid])['totals']['earlier']);
$prior = ['original_date'=>'2026-12-21'] + $void;
$previous = $project([$prior, $payment, $refund]);
same(14975, $previous['totals']['net']);
same(20000, $previous['totals']['earlier']);
same(5025, $previous['totals']['refunds']);
same(14975, array_sum($previous['cash']));
same(0, $previous['rows'][0]['movement']);
same(-5025, $project([$refund])['totals']['net']);
$transfer = ['event_source'=>'liquidity_transfer', 'payment_method'=>null] + $payment;
$out = ['event_type'=>'transfer_out', 'signed_amount_base'=>-200.00] + $transfer;
$in = ['event_type'=>'transfer_in', 'liquidity_account'=>'bank'] + $transfer;
$other = ['event_source'=>'direct_transaction', 'patient_id'=>0] + $payment;
$summary = $project([$payment, $expense, $other, $out, $in, $refund]);
$byOperator = [['operator'=>1] + $payment, ['operator'=>2] + $expense, ['operator'=>1] + $other,
    ['operator'=>1] + $out, ['operator'=>1] + $in, ['operator'=>2] + $refund];
$personal = $project($byOperator, drawer: 1);
same($summary['totals'], $personal['totals']);
same(20000, array_sum($personal['cash']));
same(-6035, array_sum($project($byOperator, drawer: 2)['cash']));
same(null, $project([$payment], drawer: 1)['cash']);
same(0, array_sum($project([$card], drawer: 1)['cash']));
same(20000, $summary['totals']['other']);
same(14975, $summary['totals']['net']);
same(20000, $summary['totals']['transfersIn']);
same(20000, $summary['totals']['transfersOut']);
same(['cashIn'=>40000, 'cashOut'=>-6035, 'cashTransfers'=>-20000, 'cashCorrections'=>0], $summary['cash']);
$vendorVoid = $project([$expense, $event(8, 'void', '10.10', 'expense')]);
same(0, $vendorVoid['totals']['supplier']);
same(1010, $vendorVoid['totals']['supplierCorrections']);
same(0, array_sum($vendorVoid['cash']));
foreach (['2026-12-23', '2026-02-30', null] as $badDate) {
    $bad = $project([['original_date'=>$badDate] + $void, $payment]);
    same(null, $bad['totals']['net']);
    same(null, $bad['cash']);
    same(1, $bad['excluded']);
}
foreach ([['liquidity_account'=>null], ['liquidity_account'=>'bank'], ['currency'=>'USD'], ['currency'=>'UNKNOWN'],
    ['amount_original'=>205.00], ['exchange_rate'=>1.01]] as $problem) {
    $bad = $project([$problem + $payment]);
    same(20000, $bad['totals']['net']);
    same(null, $bad['cash']);
    same(1, $bad['excluded']);
}
foreach ([['signed_amount_base'=>null], ['base_currency'=>'USD'], ['signed_amount_base'=>0.0]] as $problem) {
    $bad = $project([$problem + $payment, $card]);
    same(null, $bad['totals']['net']);
    same(null, $bad['cash']);
}
same(null, $project([], [], 1, 'UNKNOWN')['totals']['net']);
same(null, $project([$payment], ['safe_cash'])['cash']);
same(null, $project([$payment], ['bank'])['totals']['outgoings']);
same(20000, array_sum($project([$payment], ['bank'])['cash']));
same(0, $project([])['totals']['net']);
$paged = $project(array_fill(0, 101, $payment), [], 2);
same(2020000, $paged['totals']['net']);
same(1, count($paged['rows']));
same(2, $paged['pages']);
same(false, $example['showRows']);
same(true, $project([$payment], [], 1)['showRows']);
same(null, $project([['original_method'=>'card'] + $void])['cash']);
same(null, $project([['original_account'=>'bank'] + $void])['cash']);
same(null, $project([['original_id'=>null] + $void])['totals']['net']);
same(0, $project([['original_date'=>'2026-12-21'] + $event(9, 'void', '10.10', 'expense')])['cash']['cashCorrections']);
same(0, $project([['event_source'=>'provider_payout_payment', 'patient_id'=>5] + $expense])['totals']['net']);
same(-1010, $project([['event_source'=>'provider_payout_payment', 'event_type'=>'provider_payout_payment'] + $expense])['cash']['cashOut']);

function lang($key, $args = []) {
    global $labels;
    [$file, $name] = explode('.', $key, 2);
    if (!isset($labels[$file][$name])) throw new RuntimeException("Missing translation $key");
    return str_replace('{0}', $args[0] ?? '', $labels[$file][$name]);
}
function formatDate($day) { return $day; }
function esc($text, $context = null) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function site_url($path) { return '/' . $path; }
function workflow_context_url($target, $returnTo = null) {
    $url = site_url($target);
    if ($returnTo !== null && $returnTo !== '') {
        $url .= (str_contains($url, '?') ? '&' : '?') . 'return_to=' . rawurlencode($returnTo);
    }
    return $url;
}
function renderDay($receipts, bool $canCorrect = false) {
    global $day, $root;
    ob_start();
    include "$root/app/Views/finance/partials/receipts_today.php";
    return ob_get_clean();
}
$crossPageVoided = ['event_source' => 'direct_transaction', 'finance_id' => 77, 'id' => 77, 'reference' => 'PAY-77'] + $payment;
$crossPageActive = ['event_source' => 'direct_transaction', 'finance_id' => 78, 'id' => 78, 'reference' => 'PAY-78'] + $payment;
$crossPageRows = [$crossPageVoided, $crossPageActive, ...array_fill(0, 99, $payment)];
$crossPageRows[] = ['finance_id' => 77, 'original_id' => 77, 'reference' => 'PAY-77 / PMT-1'] + $directVoid;
// Invoice payment void on page 2 with original_id matching standalone 78 (different finance_id) must NOT suppress receipt 78.
$crossPageRows[] = ['finance_id' => 999, 'original_id' => 78, 'reference' => 'INV-999 / PMT-78'] + $void;
$crossPageSummary = $project($crossPageRows, [], 1);
same(2, $crossPageSummary['pages']);
same(100, count($crossPageSummary['rows']));
same(true, !empty($crossPageSummary['voided_finance_ids'][77]));
same(false, !empty($crossPageSummary['voided_finance_ids'][78]));

// Authoritative batched projection marks cross-day/link-voided/exhausted/clinical receipts while keeping partial-refunded ones eligible.
$projectedDay = FinanceDaySummary::withAuthoritativeVoidStatus($project([
    ['event_source' => 'direct_transaction', 'finance_id' => 81, 'id' => 81, 'reference' => 'PAY-81'] + $payment,
    ['event_source' => 'direct_transaction', 'finance_id' => 82, 'id' => 82, 'reference' => 'PAY-82'] + $payment,
    ['event_source' => 'direct_transaction', 'finance_id' => 83, 'id' => 83, 'reference' => 'PAY-83'] + $payment,
    ['event_source' => 'direct_transaction', 'finance_id' => 84, 'id' => 84, 'reference' => 'PAY-84'] + $payment,
], [], 1), [
    ['id' => 81, 'patient_id' => 5, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'standalone_receipt' => ['original_base' => '200.00', 'void_base' => '200.00', 'refund_base' => '0.00', 'net_base' => '0.00']],
    ['id' => 82, 'patient_id' => 5, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'standalone_receipt' => ['original_base' => '200.00', 'void_base' => '0.00', 'refund_base' => '50.00', 'net_base' => '150.00']],
    ['id' => 83, 'patient_id' => 5, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'examination_id' => 12],
    // 84 intentionally omitted (e.g. missing/other clinic) -> fails closed
]);
same(true, !empty($projectedDay['voided_finance_ids'][81]));
same(false, !empty($projectedDay['voided_finance_ids'][82]));
same(true, !empty($projectedDay['voided_finance_ids'][83]));
same(true, !empty($projectedDay['voided_finance_ids'][84]));

$keys = null;
foreach (['en', 'ar'] as $locale) {
    foreach (['FinanceDay', 'Finance', 'ReceiptLink'] as $dictionary) {
        $labels[$dictionary] = require "$root/app/Language/$locale/$dictionary.php";
    }
    $keys ??= array_keys($labels['FinanceDay']);
    same($keys, array_keys($labels['FinanceDay']));
    $gross = ['currency'=>'ILS', 'total'=>1100.00, 'cash'=>300.00, 'methods'=>['card'=>800.00], 'count'=>3];
    $html = renderDay(['day'=>$example] + $gross);
    same(true, str_contains($html, '800.00 ILS') && str_contains($html, '1,100.00 ILS'));
    same(true, str_contains($html, '&lt;Test&gt;') && !str_contains($html, '<Test>'));
    same(true, str_contains($html, 'event_direction=in') && str_contains($html, '/finance/99'));
    same(true, str_contains($html, 'data-day-count="10000"') && !str_contains($html, '<form'));
    same(true, str_contains(renderDay(['day'=>$previous] + $gross), lang('FinanceDay.priorHelp')));
    same(true, str_contains(renderDay(['day'=>$paged] + $gross), 'day_page=1'));
    same(false, str_contains(renderDay(['day'=>$bad] + $gross), 'data-day-count='));
    same(false, str_contains(renderDay(null), '0.00'));

    $crossPageHtml = html_entity_decode(renderDay(['day' => $crossPageSummary] + $gross, true), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    same(false, str_contains($crossPageHtml, 'finance/77?return_to=finance%3F&correct=1#receipt-links'));
    same(true, str_contains($crossPageHtml, 'finance/78?return_to=finance%3F&correct=1#receipt-links'));
    $laterPage = renderDay(['day' => ['page' => 2] + $crossPageSummary] + $gross, true);
    same(true, str_contains($laterPage, 'finance/78?return_to=finance%3Fday_page%3D2'));
}
echo "Finance day summary passed $checks checks\n";
