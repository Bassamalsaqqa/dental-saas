<?php
use App\Services\FinanceWebMoney;
use App\Services\ProviderCurrencySummary;

$id = (int) $receipt['id'];
$locale = service('request')->getLocale();
$unit = $receipt['booked_unit'] ?? null;
$fields = [
    'Finance.paymentRecordReference' => '#' . $id,
    'Finance.date' => !empty($receipt['payment_date']) ? formatDate($receipt['payment_date']) : lang('Finance.unknown'),
    'Finance.method' => \App\Services\FinanceDocumentSummary::method($receipt['payment_method'] ?? null),
    'Finance.amountOriginal' => isset($receipt['amount_original'])
        ? ProviderCurrencySummary::native($receipt['amount_original'], $receipt['currency'] ?? null)
        : lang('Finance.unknown'),
];
if (!empty($receipt['exchange_rate']) && (($receipt['currency'] ?? null) !== $unit || (float) $receipt['exchange_rate'] !== 1.0)) {
    $fields['Finance.exchangeRate'] = FinanceWebMoney::rate($receipt['exchange_rate']);
}
$fields['Finance.amountBase'] = ProviderCurrencySummary::native($receipt['amount'], $unit);
$fields['Finance.dueAfterPayment'] = isset($receipt_balances[$id])
    ? ProviderCurrencySummary::native($receipt_balances[$id], $unit)
    : lang('Finance.historicalBalanceUnavailable');

// Keep subsequent reversals distinct from the balance at posting. Only the
// explicit receipt link can attribute an invoice refund to this payment.
$changes = [];
foreach ($payments as $entry) {
    if ((int) ($entry['related_payment_id'] ?? 0) !== $id
        || !in_array($entry['type'], ['refund', 'void'], true)) {
        continue;
    }
    $fullVoid = $entry['type'] === 'void' && $unit !== null && $unit !== 'UNKNOWN'
        && $unit === ($entry['booked_unit'] ?? null) && $receipt['amount'] === $entry['amount'];
    $key = $entry['type'] === 'refund' ? 'Finance.linkedRefund'
        : ($fullVoid ? 'Finance.receiptVoided' : 'Finance.linkedVoid');
    $changes[$key][] = (!empty($entry['payment_date']) ? formatDate($entry['payment_date']) : lang('Finance.unknown')) . ' · '
        . \App\Services\FinanceDocumentSummary::method($entry['payment_method'] ?? null) . ' · '
        . '#' . (int) $entry['id'] . ' · ' . ProviderCurrencySummary::native($entry['amount'], $entry['booked_unit'] ?? null);
}
foreach ($changes as $key => $lines) {
    $fields[$key] = implode("\n", $lines);
}

echo view('layouts/clinical_print', [
    'locale' => $locale, 'is_rtl' => $locale === 'ar', 'clinic' => $clinic,
    'heading' => lang('Finance.receiptCopy'), 'reference' => $finance['transaction_id'], 'printCopy' => true,
    'sections' => [
        [lang('Finance.billTo'), [
            'Finance.patient' => trim($patient['first_name'] . ' ' . $patient['last_name']),
            'Finance.patientId' => $patient['patient_id'],
        ]],
        [lang('Finance.payment'), $fields],
    ],
]);
