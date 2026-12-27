<?php
// php -n tests/standalone/FinanceDayReceipts.php. No framework, storage or messaging.
use App\Services\FinanceCashReadService;

if (PHP_SAPI !== 'cli') exit(2);
function lang($key) { return $key; }
foreach (['FinanceWebMoney', 'FinanceCashReadService', 'ProviderCurrencySummary', 'FinanceTreasuryService', 'FinanceStatementReadService', 'FinanceDocumentSummary', 'StandaloneReceiptProjection', 'FinanceDaySummary', 'InvoiceCorrectionMoney'] as $name) {
    require dirname(__DIR__, 2) . "/app/Services/$name.php";
}
$cash = ['booked_currency' => 'ILS', 'method' => 'cash', 'total_amount' => '100.00',
    'entries' => 1, 'custody' => 'safe_cash', 'received_unit' => 'ILS', 'rate' => '1.000000'];
$card = ['method' => 'card', 'custody' => 'bank', 'total_amount' => '200.00'] + $cash;
$partial = ['total_amount' => '75.50'] + $card;
$first = [$cash, $card, $partial];
$checks = 0;
foreach (['invoice','expense'] as $kind) {
    $entry = ['finance_transaction_type'=>$kind,'id'=>9,'payment_method'=>'cash','liquidity_account'=>'safe_cash',
        'amount'=>'5.00','booked_currency'=>'ILS','settlement_currency'=>'ILS'];
    $writeOff = FinanceCashReadService::settlementEvent(['type'=>'adjustment'] + $entry);
    $payment = FinanceCashReadService::settlementEvent(['type'=>'payment'] + $entry);
    if ($writeOff['event_type'] !== 'adjustment' || $writeOff['signed_amount_base'] !== 0.0 ||
        $writeOff['payment_method'] !== null || $writeOff['liquidity_account'] !== null ||
        $payment['payment_method'] !== 'cash' || $payment['liquidity_account'] !== 'safe_cash' ||
        $payment['signed_amount_base'] !== ($kind === 'invoice' ? 5.0 : -5.0)) {
        throw new RuntimeException('A write-off is not a cash payment');
    }
    $checks++;
}
function totals(array $rows, ?float $total, ?float $cash, ?array $methods, int $count): void
{
    global $checks;
    $currency = 'ILS';
    $expected = compact('currency', 'total', 'cash', 'methods', 'count');
    $checks++;
    if ($expected !== FinanceCashReadService::receiptTotals($rows, $currency)) {
        throw new RuntimeException("Wrong daily results in case $checks");
    }
}
totals([], 0, 0, [], 0);
totals($first, 375.50, 100, ['card' => 275.50], 3);
totals(array_reverse($first), 375.50, 100, ['card' => 275.50], 3);
totals([['entries'=>75] + $cash, $card], 300, 100, ['card' => 200.0], 76);
totals([['method'=>'bank_transfer'] + $card, $partial], 275.50, 0, ['bank_transfer'=>200.0, 'card'=>75.50], 2);
totals([['received_unit'=>'USD','rate'=>'3.50'] + $card, $cash], 300, 100, ['card'=>200.0], 2);
totals([['received_unit'=>'USD','rate'=>'3.50'] + $cash, $card], 300, null, ['card'=>200.0], 2);
totals([['custody'=>null] + $cash], 100, 100, [], 1);
totals([['method'=>null] + $card], 200, null, null, 1);
totals([['custody'=>'safe_cash'] + $card], 200, null, null, 1);
totals([['rate'=>'1.10'] + $cash], 100, null, [], 1);
totals([['booked_currency'=>'UNKNOWN'] + $card, $cash], null, null, null, 2);
totals([['booked_currency'=>'USD'] + $card, $cash], null, null, null, 2);
echo "Daily receipts passed $checks checks\n";

$invoice = ['id'=>1, 'transaction_type'=>'invoice', 'total_amount'=>100, 'amount_paid'=>40,
    'balance_due'=>60, 'booked_currency'=>'ILS', 'payment_status'=>'partial'];
$position = ['id'=>1, 'ledger_settled'=>'40.00', 'payment_count'=>1, 'remaining'=>'60.00', 'currency'=>'ILS','history_unknown'=>0];
$payment = ['finance_id'=>1, 'type'=>'payment', 'amount'=>40, 'booked_unit'=>'ILS', 'transaction_type'=>'invoice'];
$check = static function (bool $pass): void {
    if (!$pass) throw new RuntimeException('Unreconciled patient account');
};
$conflict = ['amount'=>100, 'amount_original'=>0, 'discount_amount'=>10, 'tax_amount'=>9,
    'total_amount'=>0, 'amount_paid'=>0, 'balance_due'=>99, 'payment_status'=>'pending'] + $invoice;
$check(App\Services\FinanceWebMoney::documentTerms($conflict)[0] === 99.0);
$check(App\Services\FinanceDocumentSummary::invoicePosition($conflict, ['remaining'=>0] + $position, 1, 'ILS', 'ILS', '2026-12-01')
    === ['due'=>null, 'eligible'=>false, 'status'=>'unknown']);
foreach ([['balance_due'=>98], ['total_amount'=>null], ['amount_original'=>100], ['discount_amount'=>109],
          ['payment_status'=>'paid'], ['amount_paid'=>1], ['transaction_type'=>'expense']] as $other) {
    App\Services\FinanceWebMoney::requireConsistentInvoiceTotal($other + $conflict);
}
try {
    App\Services\FinanceWebMoney::requireConsistentInvoiceTotal($conflict);
    throw new RuntimeException('Conflicting total accepted');
} catch (DomainException $expected) {}
foreach ([[], [1=>$position], [1=>['history_unknown'=>1,'payment_count'=>0] + $position]] as $positions) {
    $unknown = App\Services\FinanceDocumentSummary::patientAccount([$invoice], [], $positions, 'ILS', '2026-12-01');
    $check($unknown['open'] === null && !$unknown['eligible']
        && $unknown['amounts']['Finance.balanceDue'] === 'Finance.historicalBalanceUnavailable'
        && $unknown['amounts']['Finance.moneyReceived'] === '—');
}
// Cash history is independent of invoice reconciliation. Empty, zero and unverified differ.
foreach ([
    [['amount'=>0] + $payment, '0.00 ILS'],
    [['amount'=>null] + $payment, 'Finance.historicalBalanceUnavailable'],
    [['booked_unit'=>null] + $payment, 'Finance.historicalBalanceUnavailable'],
    [$payment, '40.00 ILS'],
] as [$entry, $expected]) {
    $cashOnly = App\Services\FinanceDocumentSummary::patientAccount([$invoice], [$entry], [], 'ILS', '2026-12-01');
    $check($cashOnly['amounts']['Finance.moneyReceived'] === $expected && $cashOnly['net_cents'] === null);
}
$known = App\Services\FinanceDocumentSummary::patientAccount([['balance_due'=>99] + $invoice], [$payment], [1=>$position], 'ILS', '2026-12-01');
$check($known['open'] === 1 && $known['eligible'] === [1=>'60.00 ILS']
    && $known['amounts']['Finance.balanceDue'] === '60.00 ILS'
    && $known['amounts']['Finance.moneyReceived'] === '40.00 ILS');
$other = App\Services\FinanceDocumentSummary::patientAccount([$invoice], [$payment], [1=>$position], 'USD', '2026-12-01');
$check($other['open'] === 1 && !$other['eligible']);
$stale = ['balance_due'=>0, 'amount_paid'=>100, 'payment_status'=>'paid'] + $invoice;
$display = static fn($pos, $base='ILS') => App\Services\FinanceDocumentSummary::invoicePosition(
    $stale, $pos, 1, 'ILS', $base, '2026-12-01'
);
$account = App\Services\FinanceDocumentSummary::patientAccount([$stale], [$payment], [1=>$position], 'ILS', '2026-12-01');
$detail = $display($position);
$check($detail['due'] === 60.0 && $detail['eligible'] && $detail['status'] === 'partial'
    && $account['eligible'] === [1=>'60.00 ILS'] && $stale['balance_due'] === 0);
$check($account['invoices'][1] === $detail + ['settled'=>40.0]);
$check($unknown['invoices'][1] === ['due'=>null, 'eligible'=>false, 'status'=>'unknown', 'settled'=>null]);
$check(!$display($position, 'USD')['eligible'] && $display($position, 'USD')['due'] === 60.0);
foreach ([null, ['id'=>2] + $position, ['history_unknown'=>1] + $position,
    ['payment_count'=>2] + $position, ['currency'=>'USD'] + $position] as $unverified) {
    $check(!$display($unverified)['eligible'] && $display($unverified)['due'] === null);
}
$mixed = App\Services\FinanceDocumentSummary::patientAccount([$invoice, ['id'=>2] + $invoice], [$payment],
    [1=>$position, 2=>['id'=>2, 'history_unknown'=>1] + $position], 'ILS', '2026-12-01');
$check($mixed['open'] === null && $mixed['amounts']['Finance.balanceDue'] === 'Finance.historicalBalanceUnavailable');
$check($mixed['eligible'] === [1=>'60.00 ILS'] && !$mixed['invoices'][2]['eligible']);
echo "Patient account and destination projections passed\n";

$posted = ['event_type'=>'payment', 'report_date'=>'2026-01-10', 'amount_base'=>40.00];
$gap = ['amount_base'=>null] + $posted;
$february = ['report_date'=>'2026-02-02'] + $posted;
$refund = ['event_type'=>'refund'] + $gap;
foreach ([[$posted, $gap], [$gap, $posted]] as $pair) {
    $rows = [...$pair, $february, $refund, ['report_date'=>'2026-02-09'] + $refund];
    $actual = FinanceCashReadService::monthlyCollections($rows, '2026-01-02', '2026-03-31');
    $check($actual === ['2026-01'=>null,'2026-02'=>40.0,'2026-03'=>0.0]);
}
echo "Monthly collections preserve missing evidence in either order\n";

$baseLedger = [
    'reporting_currency' => 'ILS',
    'summary' => ['undated_expense_accounts' => []],
    'rows' => [
        // Cash collection: +100.00
        [
            'event_type' => 'payment', 'event_source' => 'invoice_settlement', 'patient_id' => 1,
            'liquidity_account' => 'safe_cash', 'payment_method' => 'cash', 'external_direction' => 'in',
            'currency' => 'ILS', 'base_currency' => 'ILS', 'exchange_rate' => 1.0,
            'amount_original' => '100.00', 'signed_amount_base' => '100.00', 'reference' => 'P-1',
        ],
        // Original transfer: safe_cash -> bank (-60.25 out, +60.25 in)
        [
            'event_type' => 'transfer_out', 'event_source' => 'liquidity_transfer',
            'liquidity_account' => 'safe_cash', 'payment_method' => null, 'external_direction' => null,
            'currency' => 'ILS', 'base_currency' => 'ILS', 'exchange_rate' => 1.0,
            'amount_original' => '60.25', 'signed_amount_base' => '-60.25', 'reference' => 'TRF-1',
        ],
        [
            'event_type' => 'transfer_in', 'event_source' => 'liquidity_transfer',
            'liquidity_account' => 'bank', 'payment_method' => null, 'external_direction' => null,
            'currency' => 'ILS', 'base_currency' => 'ILS', 'exchange_rate' => 1.0,
            'amount_original' => '60.25', 'signed_amount_base' => '60.25', 'reference' => 'TRF-1',
        ],
        // Compensating reversal: bank -> safe_cash (-60.25 out, +60.25 in)
        [
            'event_type' => 'transfer_out', 'event_source' => 'liquidity_transfer',
            'liquidity_account' => 'bank', 'payment_method' => null, 'external_direction' => null,
            'currency' => 'ILS', 'base_currency' => 'ILS', 'exchange_rate' => 1.0,
            'amount_original' => '60.25', 'signed_amount_base' => '-60.25', 'reference' => 'TRF-2',
        ],
        [
            'event_type' => 'transfer_in', 'event_source' => 'liquidity_transfer',
            'liquidity_account' => 'safe_cash', 'payment_method' => null, 'external_direction' => null,
            'currency' => 'ILS', 'base_currency' => 'ILS', 'exchange_rate' => 1.0,
            'amount_original' => '60.25', 'signed_amount_base' => '60.25', 'reference' => 'TRF-2',
        ],
        // Prior-day cash void: movement must stay 0 in today's drawer
        [
            'event_type' => 'void', 'event_source' => 'invoice_settlement', 'patient_id' => 1,
            'original_id' => 9, 'original_date' => '2026-11-30',
            'original_method' => 'cash', 'original_account' => 'safe_cash',
            'liquidity_account' => 'safe_cash', 'payment_method' => 'cash', 'external_direction' => 'out',
            'currency' => 'ILS', 'base_currency' => 'ILS', 'exchange_rate' => 1.0,
            'amount_original' => '25.00', 'signed_amount_base' => '-25.00', 'reference' => 'V-1',
        ],
    ],
];
$day = App\Services\FinanceDaySummary::project($baseLedger, '2026-12-01');
$check($day['cash'] === ['cashIn' => 10000, 'cashOut' => 0, 'cashTransfers' => 0, 'cashCorrections' => 0]);
$check($day['totals']['transfersIn'] === 12050 && $day['totals']['transfersOut'] === 12050);
$check($day['totals']['earlier'] === 2500 && $day['earlier'] === 1);
$check($day['totals']['gross'] === 10000 && $day['totals']['net'] === 10000);
$check($day['excluded'] === 0);

// Unlinked void forces cashGap (cash === null) and nulls corrections/earlier/net
$unlinkedLedger = $baseLedger;
$unlinkedLedger['rows'][] = [
    'event_type' => 'void', 'event_source' => 'invoice_settlement', 'patient_id' => 1,
    'original_id' => null, 'original_date' => null,
    'liquidity_account' => 'safe_cash', 'payment_method' => 'cash', 'external_direction' => 'out',
    'currency' => 'ILS', 'base_currency' => 'ILS', 'exchange_rate' => 1.0,
    'amount_original' => '15.00', 'signed_amount_base' => '-15.00', 'reference' => 'V-ORPHAN',
];
$unlinkedDay = App\Services\FinanceDaySummary::project($unlinkedLedger, '2026-12-01');
$check($unlinkedDay['cash'] === null && $unlinkedDay['totals']['net'] === null && $unlinkedDay['excluded'] === 1);

// FX-mismatched cash payment forces cashGap (cash === null)
$fxLedger = $baseLedger;
$fxLedger['rows'][] = [
    'event_type' => 'payment', 'event_source' => 'invoice_settlement', 'patient_id' => 1,
    'liquidity_account' => 'safe_cash', 'payment_method' => 'cash', 'external_direction' => 'in',
    'currency' => 'USD', 'base_currency' => 'ILS', 'exchange_rate' => 3.5,
    'amount_original' => '10.00', 'signed_amount_base' => '35.00', 'reference' => 'P-FX',
];
$fxDay = App\Services\FinanceDaySummary::project($fxLedger, '2026-12-01');
$check($fxDay['cash'] === null && $fxDay['excluded'] === 1);
echo "Day summary drawer transfers, prior-day cash voids and cashGap passed\n";
