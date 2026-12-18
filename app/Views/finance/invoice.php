<?php
$totalAmount = $finance['total_amount'] ?? ($finance['amount'] - $finance['discount_amount'] + $finance['tax_amount']);
$taxPercent = $finance['tax_percentage'] ?? 0;
$taxableBase = max(0, floatval($finance['amount']) - floatval($finance['discount_amount'] ?? 0));
if (!$taxPercent && $taxableBase > 0 && !empty($finance['tax_amount'])) {
    $taxPercent = round((floatval($finance['tax_amount']) / $taxableBase) * 100, 2);
}
$baseCurrency = $booked_unit ?? lang('Finance.providerCurrencyUnknown');
$documentMoney = static fn($amount) => number_format((float) $amount, 2) . ' ' . $baseCurrency;
$amountOriginal = $finance['amount_original'] ?? null;
$exchangeRate = $finance['exchange_rate'] ?? null;
$isConverted = $amountOriginal !== null && !empty($finance['currency']) && $finance['currency'] !== $baseCurrency;
$settlementRows = $finance['transaction_type'] === 'invoice'
    ? \App\Services\FinanceDocumentSummary::settlement($finance, $payments ?? [], $net_cash ?? null, $paid_total ?? null, $baseCurrency)
    : [];
$creatorName = trim(($finance['creator_first_name'] ?? '') . ' ' . ($finance['creator_last_name'] ?? ''));
$paymentStatusLabel = lang('Finance.' . ($finance['payment_status'] ?? 'pending'));
if ($paymentStatusLabel === 'Finance.' . ($finance['payment_status'] ?? 'pending')) {
    $paymentStatusLabel = ucfirst((string) ($finance['payment_status'] ?? 'pending'));
}
$serviceTypeLabel = lang('Finance.' . ($finance['service_type'] ?? 'other'));
if ($serviceTypeLabel === 'Finance.' . ($finance['service_type'] ?? 'other')) {
    $serviceTypeLabel = ucfirst(str_replace('_', ' ', (string) ($finance['service_type'] ?? 'other')));
}
$paymentMethodLabel = lang('Finance.' . ($finance['payment_method'] ?? 'cash'));
if ($paymentMethodLabel === 'Finance.' . ($finance['payment_method'] ?? 'cash')) {
    $paymentMethodLabel = ucfirst(str_replace('_', ' ', (string) ($finance['payment_method'] ?? 'cash')));
}

$sections = [];
$details = [
    'Finance.date' => formatDate($finance['created_at']),
    'Finance.dueDate' => $finance['due_date'] ? formatDate($finance['due_date']) : lang('Finance.notAvailable'),
    'Finance.status' => $paymentStatusLabel,
    'Finance.createdByLabel' => $creatorName ?: lang('Finance.unknown'),
    'Finance.paymentMethodLabel' => $paymentMethodLabel,
    'Finance.currency' => $baseCurrency,
];
if ($isConverted) {
    $details['Finance.originalAmount'] = number_format($amountOriginal, 2) . ' ' . $finance['currency'];
    $details['Finance.exchangeRate'] = $exchangeRate === null ? lang('Finance.unknown') : \App\Services\FinanceWebMoney::rate($exchangeRate);
}
if (!empty($check_attachment)) {
    $details['Finance.checkScanLabel'] = base_url('file/download/' . (int) $check_attachment['id']);
}
$sections[] = [lang('Finance.transactionDetails'), $details];
if ($patient) {
    $sections[] = [lang('Finance.billTo'), [
        'Finance.patient' => trim($patient['first_name'] . ' ' . $patient['last_name']),
        'Finance.patientId' => $patient['patient_id'],
        'Finance.phone' => $patient['phone'],
        'Finance.email' => $patient['email'],
    ]];
} elseif (!empty($finance['counterparty_name'])) {
    $sections[] = [lang('Finance.billTo'), ['Finance.counterparty' => $finance['counterparty_name']]];
}
$sections[] = [lang('Finance.serviceDetailsUpper'), [
    'Finance.description' => ($finance['description'] ?: lang('Finance.defaultDentalServiceDescription'))
        . ($finance['service_details'] ? "\n" . $finance['service_details'] : ''),
    'Finance.serviceTypeLabel' => $serviceTypeLabel,
    'Finance.amount' => $documentMoney($finance['amount']),
]];
if (!empty($billed_clinical_charge_lines)) {
    foreach ($billed_clinical_charge_lines as $line) {
        $sections[] = [lang('Finance.clinicalWorkBilled'), [
            'Finance.description' => $line['procedure_name'] ?? lang('Finance.clinicalChargeLine'),
            'Finance.amount' => \App\Services\ProviderCurrencySummary::native($line['net_production_amount'] ?? null, $line['currency'] ?? null),
        ]];
    }
    $sections[] = [lang('Finance.clinicalWorkBilled'), [
        'Finance.totalAmount' => \App\Services\FinanceDocumentSummary::totals($billed_clinical_charge_lines, 'net_production_amount', 'currency'),
    ]];
}
if ($examination) {
    $sections[] = [lang('Finance.relatedExamination'), [
        'Finance.examinationId' => $examination['examination_id'] . ' (#' . $examination['id'] . ')',
        'Finance.date' => formatDate($examination['created_at']),
        'Finance.status' => $examination['status'],
        'Finance.notes' => $examination['examination_notes'] ?: lang('Finance.notAvailable'),
    ]];
}
$summary = ['Finance.serviceAmountLabel' => $documentMoney($finance['amount'])];
if ($finance['discount_amount'] > 0) {
    $summary['Finance.discountLabel'] = '-' . $documentMoney($finance['discount_amount']);
}
if ($finance['tax_amount'] > 0) {
    $summary['Finance.taxLabel'] = $documentMoney($finance['tax_amount']) . ' (' . number_format($taxPercent, 2) . '%)';
}
$summary['Finance.totalAmountUpper'] = $documentMoney($totalAmount);
foreach ($settlementRows as $label => $value) {
    $summary['Finance.' . $label] = $value;
}
if ($settlementRows) {
    $summary['Finance.balanceDueLabel'] = $documentMoney($finance['correction_position']['remaining_base'] ?? $finance['balance_due'] ?? $totalAmount);
}
$sections[] = [lang('Finance.paymentSummary'), $summary];
foreach ($payments ?? [] as $payment) {
    $type = $payment['type'] ?? 'payment';
    $sign = in_array($type, ['refund', 'void'], true) ? '-' : '+';
    $sections[] = [lang('Finance.paymentHistory'), [
        'Finance.date' => formatDate($payment['payment_date']),
        'Finance.type' => lang('Finance.' . ($type === 'adjustment' ? 'noncashWriteOff' : $type)),
        'Finance.method' => $type === 'adjustment' ? '—' : lang('Finance.' . $payment['payment_method']),
        'Finance.recordedBy' => trim(($payment['creator_first_name'] ?? '') . ' ' . ($payment['creator_last_name'] ?? '')) ?: lang('Finance.unknown'),
        'Finance.amount' => $sign . \App\Services\ProviderCurrencySummary::native($payment['amount'], $payment['booked_unit'] ?? null),
        'Finance.notes' => $payment['notes'],
    ]];
}
if ($finance['notes']) {
    $sections[] = [lang('Finance.notes'), ['Finance.description' => $finance['notes']]];
}
$sections[] = [lang('Finance.thankYouUpper'), [
    'Finance.paymentInstructions' => implode("\n", [lang('Finance.invoicePaymentInstruction1'), lang('Finance.invoicePaymentInstruction2'), lang('Finance.invoicePaymentInstruction3')]),
    'Finance.invoiceGeneratedOn' => formatDateTime(date('Y-m-d H:i:s')),
]];

echo view('layouts/clinical_print', [
    'locale' => $locale ?? service('request')->getLocale(),
    'is_rtl' => $is_rtl ?? service('request')->getLocale() === 'ar',
    'heading' => lang('Finance.invoiceUpper'),
    'reference' => $finance['transaction_id'],
    'clinic' => $clinic,
    'sections' => $sections,
]);
