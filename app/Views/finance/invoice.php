<?php
$totalAmount = $finance['total_amount'] ?? ($finance['amount'] - $finance['discount_amount'] + $finance['tax_amount']);
$taxPercent = $finance['tax_percentage'] ?? 0;
$taxableBase = max(0, floatval($finance['amount']) - floatval($finance['discount_amount'] ?? 0));
if (!$taxPercent && $taxableBase > 0 && !empty($finance['tax_amount'])) {
    $taxPercent = round((floatval($finance['tax_amount']) / $taxableBase) * 100, 2);
}
$baseCurrency = $booked_unit ?? lang('Finance.providerCurrencyUnknown');
$documentMoney = static fn($amount) => number_format((float) $amount, 2) . ' ' . $baseCurrency;
[$amountOriginal, $originalCurrency, $exchangeRate, $isConverted]
    = \App\Services\FinanceWebMoney::original($finance, (float) $totalAmount, $baseCurrency);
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

$isPayment = $kind === 'payment';
$sr = ($isPayment && is_array($standalone_receipt ?? null)) ? $standalone_receipt : null;
$srUnit = $sr['currency'] ?? null;
$srUnitOk = $sr !== null
    && \App\Services\ProviderCurrencySummary::currency($srUnit) !== 'UNKNOWN'
    && (\App\Services\ProviderCurrencySummary::currency($baseCurrency) === 'UNKNOWN' || $srUnit === $baseCurrency);
$srOrigOk = $sr !== null
    && (!array_key_exists('original_base', $sr)
        || (is_numeric($sr['original_base']) && is_numeric($totalAmount)
            && number_format((float) $sr['original_base'], 2, '.', '') === number_format((float) $totalAmount, 2, '.', '')));
$srRequiredKnown = $sr !== null && $srUnitOk && $srOrigOk
    && (!array_key_exists('void_base', $sr) || is_numeric($sr['void_base']))
    && (!array_key_exists('refund_base', $sr) || is_numeric($sr['refund_base']))
    && isset($sr['net_base']) && is_numeric($sr['net_base']);
$srProvenVoided = $srRequiredKnown
    && isset($sr['void_base']) && is_numeric($sr['void_base']) && (float) $sr['void_base'] > 0
    && is_numeric($totalAmount)
    && number_format((float) $sr['void_base'], 2, '.', '') === number_format((float) $totalAmount, 2, '.', '')
    && number_format((float) $sr['net_base'], 2, '.', '') === '0.00'
    && (!isset($sr['refund_base']) || number_format((float) $sr['refund_base'], 2, '.', '') === '0.00')
    && (!isset($sr['allocated_base']) || (is_numeric($sr['allocated_base']) && number_format((float) $sr['allocated_base'], 2, '.', '') === '0.00'))
    && (!isset($sr['available_base']) || (is_numeric($sr['available_base']) && number_format((float) $sr['available_base'], 2, '.', '') === '0.00'));
$hasVoidLinkWithoutProjection = $isPayment && $sr === null && (bool) array_filter(
    is_array($receipt_links ?? null) ? $receipt_links : [],
    static fn(mixed $link): bool => is_array($link) && ($link['operation'] ?? '') === 'void'
);
$statusText = match (true) {
    $srProvenVoided => lang('ReceiptLink.voided'),
    ($sr !== null && (!$srRequiredKnown || (isset($sr['void_base']) && is_numeric($sr['void_base']) && (float) $sr['void_base'] > 0)))
        || $hasVoidLinkWithoutProjection => lang('Finance.historicalBalanceUnavailable'),
    default => $labelFor((string) ($currentInvoice['status'] ?? $finance['payment_status'])),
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
    'Finance.status' => $statusText,
    'Finance.createdByLabel' => $creatorName ?: lang('Finance.unknown'),
    ($isInvoice ? 'Finance.invoicePaymentMethod' : 'Finance.paymentMethodLabel') => $labelFor((string) $finance['payment_method']),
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
    $details['Finance.originalAmount'] = number_format($amountOriginal, 2) . ' ' . $originalCurrency;
    $details['Finance.exchangeRate'] = \App\Services\FinanceWebMoney::historicalRate($exchangeRate);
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
        'Finance.status' => \App\Services\PatientWorkspaceTimelinePresenter::displayStatus([
            'type' => 'examination', 'status' => $examination['status'], 'status_label' => $examination['status'],
        ]),
        'Finance.notes' => $examination['examination_notes'] ?: lang('Finance.notAvailable'),
    ]];
}
$summary = [($isInvoice ? 'Finance.serviceAmountLabel' : 'Finance.amount') => is_numeric($finance['amount'] ?? null) ? $documentMoney($finance['amount']) : lang('Finance.historicalBalanceUnavailable')];
if (($finance['discount_amount'] ?? 0) > 0) {
    $summary['Finance.discountLabel'] = '-' . $documentMoney($finance['discount_amount']);
}
if (($finance['tax_amount'] ?? 0) > 0) {
    $summary['Finance.taxLabel'] = $documentMoney($finance['tax_amount']) . ' (' . number_format($taxPercent, 2) . '%)';
}
$summary['Finance.totalAmountUpper'] = is_numeric($totalAmount) ? $documentMoney($totalAmount) : lang('Finance.historicalBalanceUnavailable');
foreach ($settlementRows as $label => $value) {
    $summary['Finance.' . $label] = $value;
}
if ($isExpense && !$noncash) {
    foreach (\App\Services\FinanceDocumentSummary::expense($finance, $payments ?? [], $totalAmount, $baseCurrency)['rows'] as $label => $value) {
        $summary['Finance.' . $label] = $value;
    }
}
if ($sr !== null) {
    $srUnavailable = lang('Finance.historicalBalanceUnavailable');
    $srMoney = static fn(string $key) => $srRequiredKnown && isset($sr[$key]) && is_numeric($sr[$key])
        ? \App\Services\ProviderCurrencySummary::native($sr[$key], $srUnit) : $srUnavailable;
    if (!$srRequiredKnown) {
        $summary['ReceiptLink.netBacked'] = $srUnavailable;
        if (array_key_exists('available_base', $sr)) {
            $summary['ReceiptLink.recordedRemainder'] = $srUnavailable;
        }
    } else {
        if (isset($sr['void_base']) && (float) $sr['void_base'] > 0) {
            $summary['Finance.linkedVoid'] = $srMoney('void_base');
        }
        if (isset($sr['refund_base']) && (float) $sr['refund_base'] > 0) {
            $summary['Finance.linkedRefund'] = $srMoney('refund_base');
        }
        $summary['ReceiptLink.netBacked'] = $srMoney('net_base');
        if (array_key_exists('allocated_base', $sr)) {
            if (!is_numeric($sr['allocated_base'])) {
                $summary['ReceiptLink.alreadyLinked'] = $srUnavailable;
            } elseif ((float) $sr['allocated_base'] > 0) {
                $summary['ReceiptLink.alreadyLinked'] = $srMoney('allocated_base');
            }
        }
        if (array_key_exists('available_base', $sr)) {
            $summary['ReceiptLink.recordedRemainder'] = is_numeric($sr['available_base']) ? $srMoney('available_base') : $srUnavailable;
        }
    }
}
if ($settlementRows) {
    $due = isset($currentInvoice) ? $currentInvoice['due']
        : ($finance['correction_position']['remaining_base'] ?? $finance['balance_due'] ?? $totalAmount);
    $summary['Finance.balanceDueLabel'] = $due === null ? lang('Finance.historicalBalanceUnavailable') : $documentMoney($due);
}
$sections[] = [lang($isInvoice ? 'Finance.paymentSummary' : 'Finance.transactionSummary'), $summary];

$positiveInt = static fn(mixed $val): ?int => is_int($val)
    ? ($val > 0 ? $val : null)
    : (is_string($val) && preg_match('/^[1-9][0-9]*$/D', $val) ? (int) $val : null);
$docId = $positiveInt($finance['id'] ?? null);
$filteredPayments = [];
$seenPaymentIds = [];
foreach ($payments ?? [] as $payment) {
    if (!is_array($payment)) {
        continue;
    }
    if ($docId !== null && array_key_exists('finance_id', $payment) && $payment['finance_id'] !== null && $payment['finance_id'] !== '') {
        $pFinId = $positiveInt($payment['finance_id']);
        if ($pFinId === null || $pFinId !== $docId) {
            continue;
        }
    }
    $pid = $positiveInt($payment['id'] ?? null);
    if ($pid !== null) {
        if (isset($seenPaymentIds[$pid])) {
            continue;
        }
        $seenPaymentIds[$pid] = true;
    }
    $filteredPayments[] = $payment;
}

$filteredLinks = [];
$seenLinkIds = [];
$seenLinkVoidPayIds = [];
foreach ($receipt_links ?? [] as $link) {
    if (!is_array($link)) {
        continue;
    }
    if ($docId !== null) {
        if ($isInvoice) {
            $lInvId = $positiveInt($link['invoice_id'] ?? null);
            if ($lInvId === null || $lInvId !== $docId) {
                continue;
            }
        } elseif (array_key_exists('receipt_id', $link) && $link['receipt_id'] !== null && $link['receipt_id'] !== '') {
            $lRecId = $positiveInt($link['receipt_id']);
            if ($lRecId === null || $lRecId !== $docId) {
                continue;
            }
        }
    }
    $lid = $positiveInt($link['id'] ?? null);
    if ($lid !== null) {
        if (isset($seenLinkIds[$lid])) {
            continue;
        }
        $seenLinkIds[$lid] = true;
    }
    $vpid = $positiveInt($link['void_payment_id'] ?? null);
    if ($vpid !== null) {
        if (isset($seenLinkVoidPayIds[$vpid])) {
            continue;
        }
        $seenLinkVoidPayIds[$vpid] = true;
    }
    $filteredLinks[] = $link;
}

$receiptBalances = $receipt_balances ?? [];
$paymentEntryFields = static function (array $payment, bool $isReceiptDoc, ?string $overrideAmount = null) use ($isExpense, $isInvoice, $receiptBalances, $positiveInt): array {
    $type = (string) ($payment['type'] ?? 'payment');
    [$sign, $typeLabel] = \App\Services\FinanceDocumentSummary::receipt($type, $isExpense);
    $amountValid = isset($payment['amount']) && is_numeric($payment['amount']);
    $rawUnit = $payment['booked_unit'] ?? null;
    $unitKnown = \App\Services\ProviderCurrencySummary::currency($rawUnit) !== 'UNKNOWN';
    if ($overrideAmount !== null) {
        $amountText = $overrideAmount;
    } elseif (!$amountValid || ($isReceiptDoc && !$unitKnown)) {
        $amountText = lang('Finance.historicalBalanceUnavailable');
    } else {
        $amountText = $sign . \App\Services\ProviderCurrencySummary::native($payment['amount'], $rawUnit);
    }
    $fields = [];
    if ($isReceiptDoc) {
        $pid = $positiveInt($payment['id'] ?? null);
        $fields['Finance.receiptNumber'] = $pid !== null ? '#' . $pid : lang('Finance.unknown');
    }
    $fields += [
        'Finance.date' => !empty($payment['payment_date']) ? formatDate($payment['payment_date']) : lang('Finance.unknown'),
        'Finance.type' => lang('Finance.' . $typeLabel),
        'Finance.method' => $type === 'adjustment' ? '—' : \App\Services\FinanceDocumentSummary::method($payment['payment_method'] ?? null),
        'Finance.recordedBy' => trim(($payment['creator_first_name'] ?? '') . ' ' . ($payment['creator_last_name'] ?? '')) ?: lang('Finance.unknown'),
        'Finance.amount' => $amountText,
    ];
    if ($isInvoice) {
        $fields['Finance.dueAfterEntry'] = isset($payment['id'], $receiptBalances[$payment['id']]) && is_numeric($receiptBalances[$payment['id']])
            ? \App\Services\ProviderCurrencySummary::native($receiptBalances[$payment['id']], $rawUnit)
            : lang('Finance.historicalBalanceUnavailable');
    }
    if (!$isReceiptDoc) {
        $fields['Finance.notes'] = $payment['notes'] ?? null;
    }
    return $fields;
};

$receiptLinkLabels = ['void' => 'voided', 'apply' => 'applied', 'move' => 'moved', 'release' => 'released', 'refund' => 'refunded'];
$consumedPayments = [];
foreach ($filteredLinks as $link) {
    $opKey = (string) ($link['operation'] ?? '');
    $knownOp = isset($receiptLinkLabels[$opKey]);
    $matchedPaymentIdx = null;
    $linkVpid = $positiveInt($link['void_payment_id'] ?? null);
    if ($kind === 'payment' && empty($link['invoice_id']) && in_array($opKey, ['refund', 'void'], true) && $linkVpid !== null) {
        foreach ($filteredPayments as $pIdx => $payment) {
            if (isset($consumedPayments[$pIdx]) || ($payment['type'] ?? '') !== $opKey) {
                continue;
            }
            $payId = $positiveInt($payment['id'] ?? null);
            if ($payId !== null && $payId === $linkVpid) {
                $matchedPaymentIdx = $pIdx;
                break;
            }
        }
    }
    if ($matchedPaymentIdx !== null) {
        $consumedPayments[$matchedPaymentIdx] = true;
        $matchedPayment = $filteredPayments[$matchedPaymentIdx];
        $linkCurr = \App\Services\ProviderCurrencySummary::currency($link['currency'] ?? null);
        $payCurr = \App\Services\ProviderCurrencySummary::currency($matchedPayment['booked_unit'] ?? null);
        $amountsMatch = isset($link['amount_base'], $matchedPayment['amount'])
            && is_numeric($link['amount_base']) && is_numeric($matchedPayment['amount'])
            && number_format((float) $link['amount_base'], 2, '.', '') === number_format((float) $matchedPayment['amount'], 2, '.', '');
        $overrideAmount = ($linkCurr !== 'UNKNOWN' && $linkCurr === $payCurr && $amountsMatch)
            ? null
            : lang('Finance.historicalBalanceUnavailable');
        $linkFields = [
            'ReceiptLink.receipt' => $link['receipt_number'] ?? ($finance['transaction_id'] ?? lang('Finance.unknown')),
        ] + $paymentEntryFields($matchedPayment, true, $overrideAmount);
        $sections[] = [lang('ReceiptLink.' . $receiptLinkLabels[$opKey]), $linkFields];
        continue;
    }
    $linkUnit = \App\Services\ProviderCurrencySummary::currency($link['currency'] ?? null);
    $linkAmountText = ($linkUnit !== 'UNKNOWN' && isset($link['amount_base']) && is_numeric($link['amount_base']))
        ? ($kind === 'payment' && $opKey === 'refund' ? '-' : '') . \App\Services\ProviderCurrencySummary::native($link['amount_base'], $linkUnit)
        : lang('Finance.historicalBalanceUnavailable');
    $linkFields = [
        'ReceiptLink.receipt' => $link['receipt_number'] ?? lang('Finance.unknown'),
        'Finance.amount' => $linkAmountText,
        'Finance.paymentDate' => !empty($link['business_date']) ? formatDate($link['business_date']) : lang('Finance.unknown'),
    ] + (!empty($link['invoice_id']) ? ['ReceiptLink.invoice' => $link['invoice_number'] ?? lang('Finance.unknown')] : []);
    $sections[] = [$knownOp ? lang('ReceiptLink.' . $receiptLinkLabels[$opKey]) : lang('Finance.unknown'), $linkFields];
}
foreach ($filteredPayments as $pIdx => $payment) {
    if (isset($consumedPayments[$pIdx])) {
        continue;
    }
    $sections[] = [lang('Finance.paymentHistory'), $paymentEntryFields($payment, $kind === 'payment')];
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
