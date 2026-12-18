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
$kind = $finance['transaction_type'];
$isInvoice = $kind === 'invoice';
$isExpense = $kind === 'expense';
$noncash = $isExpense && ($finance['source_entity_type'] ?? '') === 'inventory_usage';
$labelFor = static function (string $value, string $prefix = ''): string {
    $key = 'Finance.' . $prefix . $value;
    $label = lang($key);
    return $label === $key ? $value : $label;
};

$sections = [];
$details = [
    'Finance.transactionDate' => !empty($finance['transaction_date']) ? formatDate($finance['transaction_date']) : null,
    'Finance.printCreatedAt' => !empty($finance['created_at']) ? formatDateTime($finance['created_at']) : null,
];
if (!empty($finance['due_date'])) {
    $details['Finance.dueDate'] = formatDate($finance['due_date']);
}
$details += [
    'Finance.status' => $labelFor((string) $finance['payment_status']),
    'Finance.createdByLabel' => $creatorName ?: lang('Finance.unknown'),
    'Finance.paymentMethodLabel' => $labelFor((string) $finance['payment_method']),
    'Finance.currency' => $baseCurrency,
];
if ($noncash) {
    $details['Finance.paymentMethodLabel'] = lang('Finance.inventoryNoncash');
}
if ($kind === 'expense' && !empty($finance['expense_category'])) {
    $details['Finance.expenseCategoryRequired'] = $labelFor($finance['expense_category'], 'expenseCategory.');
}
if (trim((string) ($finance['counterparty_name'] ?? '')) !== '') {
    $internal = ($finance['source_entity_type'] ?? '') === 'inventory_usage';
    $details[$internal ? 'Finance.source' : 'Finance.printCounterparty'] = $finance['counterparty_name'];
}
if ($isConverted) {
    $details['Finance.originalAmount'] = number_format($amountOriginal, 2) . ' ' . $finance['currency'];
    $details['Finance.exchangeRate'] = $exchangeRate === null ? lang('Finance.unknown') : \App\Services\FinanceWebMoney::rate($exchangeRate);
}
if (!empty($scanId)) {
    $details['Finance.checkScanLabel'] = '#' . $scanId;
}
$details['Finance.description'] = $finance['description'];
if (trim((string) $finance['service_details']) !== '') {
    $details['Finance.printDetails'] = $finance['service_details'];
}
if ($isInvoice && !empty($finance['service_type'])) {
    $details['Finance.serviceTypeLabel'] = $labelFor($finance['service_type']);
}
$sections[] = [lang('Finance.transactionDetails'), $details];
if ($patient) {
    $sections[] = [lang($isInvoice ? 'Finance.billTo' : 'Finance.patient'), [
        'Finance.patient' => trim($patient['first_name'] . ' ' . $patient['last_name']),
        'Finance.patientId' => $patient['patient_id'],
        'Finance.phone' => $patient['phone'],
        'Finance.email' => $patient['email'],
    ]];
}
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
$summary = [($isInvoice ? 'Finance.serviceAmountLabel' : 'Finance.amount') => $documentMoney($finance['amount'])];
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
if ($isExpense && !$noncash) {
    $summary['Finance.paidToDate'] = isset($finance['amount_paid']) ? $documentMoney($finance['amount_paid']) : lang('Finance.unknown');
    $summary['Finance.balanceDueLabel'] = isset($finance['balance_due']) ? $documentMoney($finance['balance_due']) : lang('Finance.unknown');
    if (!$payments && ($finance['amount_paid'] ?? 0) > 0) {
        $summary['Finance.paidDate'] = !empty($finance['paid_date']) ? formatDate($finance['paid_date']) : lang('Finance.unknown');
    }
}
if ($settlementRows) {
    $summary['Finance.balanceDueLabel'] = $documentMoney($finance['correction_position']['remaining_base'] ?? $finance['balance_due'] ?? $totalAmount);
}
$sections[] = [lang($isInvoice ? 'Finance.paymentSummary' : 'Finance.transactionSummary'), $summary];
foreach ($payments ?? [] as $payment) {
    $type = $payment['type'] ?? 'payment';
    $reversal = in_array($type, ['refund', 'void'], true);
    $sign = $type === 'adjustment' ? '' : ($reversal === $isExpense ? '+' : '-');
    $typeLabel = match ($type) {
        'adjustment' => 'noncashWriteOff',
        'payment' => $isExpense ? 'expenseSettlement' : 'payment',
        'refund' => $isExpense ? 'vendorRefund' : 'refund',
        default => $type,
    };
    $sections[] = [lang('Finance.paymentHistory'), [
        'Finance.date' => !empty($payment['payment_date']) ? formatDate($payment['payment_date']) : lang('Finance.unknown'),
        'Finance.type' => lang('Finance.' . $typeLabel),
        'Finance.method' => $type === 'adjustment' ? '—' : lang('Finance.' . $payment['payment_method']),
        'Finance.recordedBy' => trim(($payment['creator_first_name'] ?? '') . ' ' . ($payment['creator_last_name'] ?? '')) ?: lang('Finance.unknown'),
        'Finance.amount' => $sign . \App\Services\ProviderCurrencySummary::native($payment['amount'], $payment['booked_unit'] ?? null),
        'Finance.notes' => $payment['notes'],
    ]];
}
if ($finance['notes']) {
    $sections[] = [lang('Finance.notes'), ['Finance.description' => $finance['notes']]];
}
echo view('layouts/clinical_print', [
    'locale' => $locale ?? service('request')->getLocale(),
    'is_rtl' => $is_rtl ?? service('request')->getLocale() === 'ar',
    'heading' => $labelFor($kind),
    'reference' => $finance['transaction_id'],
    'clinic' => $clinic,
    'sections' => $sections,
]);
