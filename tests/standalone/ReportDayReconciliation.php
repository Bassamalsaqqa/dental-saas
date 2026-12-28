<?php
declare(strict_types=1);

// CLI only. Use the same events across the daily, method and analysis projections.
use App\Services\FinanceAnalysis;
use App\Services\FinanceCashReadService as Cash;
use App\Services\FinanceDaySummary;

if (PHP_SAPI !== 'cli') exit(2);
foreach (['FinanceAnalysis','FinanceCashReadService','FinanceDaySummary','FinanceTreasuryService',
    'InvoiceCorrectionMoney','ProviderCurrencySummary','FinanceDocumentSummary'] as $class) {
    require dirname(__DIR__, 2) . "/app/Services/$class.php";
}
$day = '2026-12-28';
$events = $groups = [];
foreach ([
    ['invoice', 'payment', 'cash', 'safe_cash', '100.00'],
    ['invoice', 'payment', 'card', 'bank', '200.00'],
    ['expense', 'refund', 'bank_transfer', 'bank', '40.00'],
    ['invoice', 'refund', 'cash', 'safe_cash', '20.00'],
] as $index => [$kind, $type, $method, $account, $amount]) {
    $event = Cash::settlementEvent([
        'id'=>$index + 1, 'finance_transaction_type'=>$kind, 'finance_id'=>$index + 100,
        'patient_id'=>$kind === 'invoice' ? 5 : null, 'amount'=>$amount, 'type'=>$type,
        'payment_date'=>$day, 'payment_method'=>$method, 'liquidity_account'=>$account,
        'booked_currency'=>'ILS', 'settlement_currency'=>'ILS', 'settlement_amount_original'=>$amount,
        'settlement_exchange_rate'=>'1.000000',
    ]);
    $event['external_direction'] = $event['signed_amount_base'] > 0 ? 'in' : 'out';
    $events[] = $event;
    if ($event['external_direction'] === 'in') {
        $groups[] = ['method'=>$method, 'custody'=>$account, 'received_unit'=>'ILS', 'rate'=>1,
            'entries'=>1, 'total_amount'=>$amount, 'booked_currency'=>'ILS'];
    }
}
$project = static fn(array $rows) => FinanceDaySummary::project(['rows'=>$rows, 'reporting_currency'=>'ILS',
    'summary'=>['undated_expense_accounts'=>[]]], $day);
$daily = $project($events);
$gross = Cash::receiptTotals($groups, 'ILS');
$analysis = FinanceAnalysis::summarize($events);
$actual = [$daily['totals']['gross'], $daily['totals']['net'], $gross['total'], $gross['cash'],
    array_sum($daily['cash']), $analysis['net_clinic_cash'], $analysis['safe_cash_net']];
if ($actual !== [30000, 28000, 340.0, 100.0, 8000, 320.0, 80.0]) throw new RuntimeException(json_encode($actual));
$events[0]['base_currency'] = 'UNKNOWN';
$events[0]['amount_base'] = $events[0]['signed_amount_base'] = null;
$unknown = $project($events);
if ($unknown['cash'] !== null || $unknown['totals']['net'] !== null
    || FinanceAnalysis::summarize($events)['net_clinic_cash'] !== null) throw new RuntimeException('Unknown currency');
echo "Daily and financial reporting reconcile across patient, supplier, cash and all methods.\n";
