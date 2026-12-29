<?php
[$totalAmount, $taxPercent] = \App\Services\FinanceWebMoney::documentTerms($finance);
$baseCurrency = $booked_unit ?? lang('Finance.providerCurrencyUnknown');
$documentMoney = static fn($amount) => number_format((float) $amount, 2) . ' ' . $baseCurrency;
[$amountOriginal, $originalCurrency, $exchangeRate, $isConverted]
    = \App\Services\FinanceWebMoney::original($finance, (float) $totalAmount, $baseCurrency);
$settlementRows = $finance['transaction_type'] === 'invoice'
    ? \App\Services\FinanceDocumentSummary::settlement($finance, $payments ?? [], $baseCurrency)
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
$hasReversalLinkWithoutProjection = $isPayment && $sr === null && (bool) array_filter(
    is_array($receipt_links ?? null) ? $receipt_links : [],
    static fn(mixed $link): bool => is_array($link) && in_array($link['operation'] ?? '', ['void', 'refund'], true)
);
$srStatus = $isPayment
    ? \App\Services\StandaloneReceiptProjection::status(
        $finance + ['total_amount' => $totalAmount, 'standalone_receipt' => $sr],
        $baseCurrency,
        $hasReversalLinkWithoutProjection
    )
    : ['effective' => false];
$statusText = $srStatus['effective']
    ? lang($srStatus['label_key'])
    : $labelFor((string) ($currentInvoice['status'] ?? $finance['payment_status']));

$sections = [];
if ($isPayment) {
    $collected = $finance['paid_date'] ?? null;
    $posted = $finance['transaction_date'] ?? null;
    $day = static fn($date) => \App\Services\ClinicSchedulingSettings::validDate($date)
        ? formatDate($date) : lang('Finance.unknown');
    $details = $collected === $posted && \App\Services\ClinicSchedulingSettings::validDate($collected)
        ? ['Finance.collectedAndPostedOn' => formatDate($collected)]
        : ['Finance.collectedOn' => $day($collected), 'Finance.postedOn' => $day($posted)];
    $details['Finance.recordedAt'] = !empty($finance['created_at'])
        ? formatDateTime($finance['created_at']) : lang('Finance.unknown');
} else {
    $details = [
        'Finance.transactionDate' => !empty($finance['transaction_date']) ? formatDate($finance['transaction_date']) : null,
        'Finance.printCreatedAt' => !empty($finance['created_at']) ? formatDateTime($finance['created_at']) : null,
    ];
}
if (!empty($finance['due_date'])) {
    $details['Finance.dueDate'] = formatDate($finance['due_date']);
}
$details += [
    'Finance.status' => $statusText,
    'Finance.createdByLabel' => $creatorName ?: lang('Finance.unknown'),
    ($isInvoice ? 'Finance.invoicePaymentMethod' : 'Finance.paymentMethodLabel') => $labelFor((string) ($finance['settlement_method'] ?? $finance['payment_method'])),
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
if (trim((string)($finance['description'] ?? '')) !== '') $details['Finance.description'] = $finance['description'];
[$notes, $items] = \App\Services\FinanceDocumentSummary::clinicalDetails($finance, $billed_clinical_charge_lines ?? []);
if ($notes !== '') $details['Finance.printDetails'] = $notes;
if ($isInvoice && !empty($sourceReviewRequired)) {
    $details['Finance.source'] = lang('Finance.sourceReviewRequired');
} elseif ($isInvoice && $items === '' && !empty($finance['service_type'])) {
    $details['Finance.serviceTypeLabel'] = $labelFor($finance['service_type']);
}
$sections[] = [lang('Finance.transactionDetails'), $details];
if ($patient) {
    $sections[] = [lang($isInvoice ? 'Finance.billTo' : 'Finance.patient'), array_filter([
        'Finance.patient' => trim($patient['first_name'] . ' ' . $patient['last_name']),
        'Finance.patientId' => $patient['patient_id'],
        'Finance.phone' => $patient['phone'] ?? null,
        'Finance.email' => $patient['email'] ?? null,
    ], static fn($value) => trim((string)$value) !== '')];
}
if ($items !== '') {
    $sections[] = [lang(isset($settlementRows['correctedCharge']) ? 'Finance.originalTreatmentPrices' : 'Finance.clinicalWorkBilled'), [
        'Finance.description' => $items,
        'Finance.totalAmount' => \App\Services\FinanceDocumentSummary::totals($billed_clinical_charge_lines, 'invoice_price', 'currency'),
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
if (isset($currentInvoice['recordedDue'])) {
    $sections[] = [lang('Finance.recordedInvoice'), ['Finance.balanceDueLabel'=>$currentInvoice['recordedDue']]];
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
    $fields = [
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
    if ($isReceiptDoc || $isInvoice) {
        $reference = $positiveInt($payment['id'] ?? null);
        $fields['Finance.paymentRecordReference'] = $reference ? '#'.$reference : lang('Finance.unknown');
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
