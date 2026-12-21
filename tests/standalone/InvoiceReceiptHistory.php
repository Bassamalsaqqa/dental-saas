<?php
// php -n tests/standalone/InvoiceReceiptHistory.php. Pure, synthetic posting evidence.
use App\Services\InvoiceReceiptHistory;

if (PHP_SAPI !== 'cli') exit(2);
foreach (['InvoiceReceiptHistory', 'InvoiceCorrectionMoney', 'InvoiceCorrectionPosition', 'ProviderCurrencySummary'] as $class) {
    require dirname(__DIR__, 2) . "/app/Services/$class.php";
}
set_error_handler(static fn($level, $message) => throw new ErrorException($message));
$count = 0;
function compare(array $expected, array $invoice, array $rows, array $events, array $confirmed): void
{
    global $count;
    $actual = InvoiceReceiptHistory::project($invoice, $rows, 'ILS', $events, $confirmed);
    $count++;
    if ($expected !== $actual) {
        throw new RuntimeException("Receipt balance case $count: " . json_encode($actual));
    }
}

$invoice = [
    'id' => '50', 'clinic_id' => '3', 'patient_id' => '4', 'payment_status' => 'partial',
    'transaction_type' => 'invoice', 'amount' => '123.45', 'discount_amount' => '6.78', 'tax_amount' => '0.00',
    'total_amount' => '116.67', 'amount_original' => '123.45', 'exchange_rate' => '1.000000', 'currency' => 'ILS',
    'amount_paid' => '92.21', 'balance_due' => '24.46',
];
function posting(int $id, string $amount, string $type = 'payment', ?int $related = null): array
{
    return ['id' => $id, 'clinic_id' => '3', 'finance_id' => '50', 'type' => $type, 'amount' => $amount,
        'amount_original' => $amount, 'currency' => 'ILS', 'exchange_rate' => '1.000000', 'payment_method' => 'card',
        'liquidity_account' => 'bank', 'related_payment_id' => $related, 'created_by' => '2',
        'payment_date' => $id === 10 ? '2026-12-06' : '2026-12-04'];
}
function event(string $action, ?int $id, array $extra = []): array
{
    return ['user_id' => 2, 'action' => $action, 'metadata' => json_encode($extra + ['receipt_id' => $id, 'booked_currency' => 'ILS'])];
}
function readRows(array $confirmed): array
{
    return array_map(static fn($r) => $r + ['booked_unit' => 'ILS', 'creator_first_name' => 'Test'], array_reverse($confirmed));
}

$records = [10 => posting(10, '37.89'), 12 => posting(12, '54.32')];
$events = [event('create', null), event('payment', 10), event('payment', 12)];
$rows = readRows($records);
$proof = [10 => '78.78', 12 => '24.46'];
compare($proof, $invoice, $rows, $events, $records);
$provider = ['provider_payout_id'=>88, 'amount'=>15, 'paid_total'=>15, 'balance_due'=>5, 'status'=>'partial'];
$providerEvent = static fn ($meta) => ['user_id'=>2, 'action'=>'payment', 'metadata'=>json_encode($meta)];
compare($proof, $invoice, $rows, [$events[0], $events[1], $providerEvent($provider), $events[2]], $records);
compare([], $invoice, $rows, [...$events, $providerEvent(['provider_payout_id'=>88])], $records);
compare([], $invoice, $rows, [...$events, $providerEvent($provider + ['receipt_id'=>12])], $records);
$missing = $records;
unset($missing[10]['amount']);
compare([], $invoice, $rows, $events, $missing);
compare([], $invoice, $rows, $events, []);
compare([], $invoice, $rows, array_slice($events, 0, 2), $records);
compare([], $invoice, $rows, [$events[0], $events[2], $events[1]], $records);
compare([], $invoice, $rows, [...$events, $events[1]], $records);
compare([], $invoice, $rows, [...$events, ['action' => 'update', 'metadata' => 'bad']], $records);
foreach (['balance_due' => '12.34', 'original_balance_due' => '15.00', 'amount_paid' => '0.00',
    'payment_status' => 'cancelled', 'total_amount' => null, 'clinic_id' => '90'] as $key => $value) {
    compare([], [$key => $value] + $invoice, $rows, $events, $records);
}
foreach (['booked_unit' => 'USD', 'booked_unit_unknown' => 'UNKNOWN', 'created_by' => 4, 'amount' => '0.001',
    'amount_original' => '100', 'payment_method' => 'cash', 'related_payment_id' => 2] as $key => $value) {
    $changed = $rows;
    $changed[0][$key === 'booked_unit_unknown' ? 'booked_unit' : $key] = $value;
    compare([], $invoice, $changed, $events, $records);
}
foreach (['116.67' => $proof, '111.11' => []] as $gross => $expected) {
    $document = ['total_amount' => $gross] + $invoice;
    $update = event('update', null, ['finance_before' => $document, 'finance_after' => $document]);
    compare($expected, $invoice, $rows, [...$events, $update], $records);
}
$between = ['amount_paid' => '37.89', 'balance_due' => '78.78'] + $invoice;
foreach ([$between, $invoice, ['balance_due'=>'78.77'] + $between, ['amount_paid'=>'0.00'] + $between,
    ['payment_status'=>'paid'] + $between] as $snapshot) {
    $update = event('update', null, ['finance_before' => $snapshot, 'finance_after' => $snapshot]);
    compare($snapshot === $between ? $proof : [], $invoice, $rows, [$events[0], $events[1], $update, $events[2]], $records);
}
$changed = event('update', null, ['finance_before' => $between, 'finance_after' => ['balance_due' => '78.77'] + $between]);
compare([], $invoice, $rows, [$events[0], $events[1], $changed, $events[2]], $records);
$records[13] = posting(13, '10.00', 'refund', 10);
$records[14] = posting(14, '27.89', 'void', 10);
$records[15] = posting(15, '62.35', 'adjustment');
array_push($events, event('refund', 13), event('void', 14), event('write_off', 15));
$paid = ['payment_status' => 'paid', 'amount_paid' => '116.67', 'balance_due' => '0.00'] + $invoice;
compare($proof + [13 => '34.46', 14 => '62.35', 15 => '0.00'], $paid, readRows($records), $events, $records);
$records[14]['related_payment_id'] = 999;
compare([], $paid, readRows($records), $events, $records);

// A bulk settlement stores a derived original amount. The booked amount remains authoritative.
$bulk = [16 => ['currency' => 'USD', 'amount_original' => '3.33', 'exchange_rate' => '3.000000'] + posting(16, '10.00')];
$meta = ['payment_method' => 'card', 'liquidity_account' => 'bank', 'currency' => 'USD', 'amount' => 10,
    'amount_original' => 3.33, 'exchange_rate' => 3, 'paid_total' => 10, 'balance_due' => 0];
$document = ['total_amount' => '10.00', 'amount_paid' => '10.00', 'balance_due' => '0.00'] + $invoice;
compare([16 => '0.00'], $document, readRows($bulk), [$events[0], event('payment', 16, $meta)], []);
unset($meta['amount']);
compare([], $document, readRows($bulk), [$events[0], event('payment', 16, $meta)], []);
echo "Receipt history passed $count checks\n";
