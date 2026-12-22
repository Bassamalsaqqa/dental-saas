<?php
// Verify Patient::show() retains standalone receipt 'refund' and 'void' rows for FinanceDocumentSummary::patientAccount.
if (PHP_SAPI !== 'cli') exit(2);

define('APPPATH', dirname(__DIR__, 2) . '/app/');
function lang(string $key, array $args = []): string { return $key; }
foreach ([
    'Services/ProviderCurrencySummary',
    'Services/InvoiceCorrectionMoney',
    'Services/FinanceStatementReadService',
    'Services/FinanceDocumentSummary',
] as $file) {
    require_once APPPATH . $file . '.php';
}

function checkStandaloneFilter(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$finances = [
    [
        'id' => 11,
        'clinic_id' => 1,
        'patient_id' => 5,
        'transaction_type' => 'payment',
        'payment_status' => 'paid',
        'total_amount' => '200.00',
        'booked_currency' => 'ILS',
        'standalone_receipt' => [
            'currency' => 'ILS',
            'original_base' => '200.00',
            'void_base' => '0.00',
            'refund_base' => '50.00',
            'net_base' => '150.00',
            'allocated_base' => '0.00',
            'available_base' => '150.00',
            'refundable_base' => '150.00',
        ],
    ],
    [
        'id' => 12,
        'clinic_id' => 1,
        'patient_id' => 5,
        'transaction_type' => 'payment',
        'payment_status' => 'paid',
        'total_amount' => '100.00',
        'booked_currency' => 'ILS',
        'standalone_receipt' => [
            'currency' => 'ILS',
            'original_base' => '100.00',
            'void_base' => '100.00',
            'refund_base' => '0.00',
            'net_base' => '0.00',
            'allocated_base' => '0.00',
            'available_base' => '0.00',
            'refundable_base' => '0.00',
        ],
    ],
];

$paymentRows = [
    ['id' => 201, 'finance_id' => 11, 'transaction_type' => 'payment', 'type' => 'refund', 'amount' => '50.00', 'booked_unit' => 'ILS'],
    ['id' => 202, 'finance_id' => 12, 'transaction_type' => 'payment', 'type' => 'void', 'amount' => '100.00', 'booked_unit' => 'ILS'],
    ['id' => 203, 'finance_id' => 11, 'transaction_type' => 'payment', 'type' => 'payment', 'amount' => '200.00', 'booked_unit' => 'ILS'],
];

// Verify Patient.php uses the exact ['void', 'refund'] predicate on standalone payments.
$patientSource = file_get_contents(APPPATH . 'Controllers/Patient.php');
checkStandaloneFilter(
    str_contains($patientSource, "isset(\$directIds[\$row['finance_id']]) && in_array(\$row['type'] ?? '', ['void', 'refund'], true)"),
    'Patient.php must include both void and refund rows for standalone receipts'
);

$directIds = array_fill_keys(array_column(array_filter($finances,
    static fn(array $row): bool => !empty($row['standalone_receipt'])
), 'id'), true);
$invoiceIds = [];

// Regression check: omitting 'refund' produces unavailable balances.
$voidOnly = array_values(array_filter($paymentRows,
    static fn(array $row): bool => isset($invoiceIds[$row['finance_id']])
        || (isset($directIds[$row['finance_id']]) && ($row['type'] ?? '') === 'void')
));
$brokenAccount = \App\Services\FinanceDocumentSummary::patientAccount($finances, $voidOnly, [], 'ILS', '2026-12-22');
checkStandaloneFilter($brokenAccount['amounts']['Finance.netCashReceived'] === 'Finance.historicalBalanceUnavailable', 'Void-only regression check failed');

// Fixed predicate: retains both 'void' and 'refund' rows.
$financeSettlements = array_values(array_filter($paymentRows,
    static fn(array $row): bool => isset($invoiceIds[$row['finance_id']])
        || (isset($directIds[$row['finance_id']]) && in_array($row['type'] ?? '', ['void', 'refund'], true))
));

checkStandaloneFilter(count($financeSettlements) === 2, 'Expected both refund (201) and void (202) rows');
checkStandaloneFilter(array_column($financeSettlements, 'id') === [201, 202], 'Unexpected settlement rows');

$account = \App\Services\FinanceDocumentSummary::patientAccount($finances, $financeSettlements, [], 'ILS', '2026-12-22');
checkStandaloneFilter($account['amounts']['Finance.moneyReceived'] === '300.00 ILS', 'Received mismatch: ' . json_encode($account['amounts']));
checkStandaloneFilter($account['amounts']['Finance.refundsAndVoids'] === '150.00 ILS', 'Returned mismatch: ' . json_encode($account['amounts']));
checkStandaloneFilter($account['amounts']['Finance.netCashReceived'] === '150.00 ILS', 'Net received mismatch: ' . json_encode($account['amounts']));

echo "Patient standalone void/refund settlement filter checks passed.\n";
