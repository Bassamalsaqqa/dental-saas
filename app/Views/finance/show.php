<?php
use App\Services\FinanceDocumentSummary;
use App\Services\ProviderCurrencySummary;

helper('asset');
include APPPATH . 'Views/layouts/partials/view_permissions.php';
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-finance-record.css') ?>?v=<?= esc(asset_version('assets/css/studio-finance-record.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
    [$totalAmount, $taxPercent] = \App\Services\FinanceWebMoney::documentTerms($finance);
    $baseCurrency = $base_currency ?? ($finance['currency'] ?? 'ILS');
    $documentUnit = $booked_unit ?? lang('Finance.providerCurrencyUnknown');
    [$amountOriginal, $originalCurrency, $exchangeRate, $isConverted]
        = \App\Services\FinanceWebMoney::original($finance, (float) $totalAmount, $documentUnit);
    $reviewCurrency = ProviderCurrencySummary::currency($documentUnit) === 'UNKNOWN';
    $settlementRows = $finance['transaction_type'] === 'invoice'
        ? \App\Services\FinanceDocumentSummary::settlement($finance, $payments ?? [], $documentUnit)
        : [];
    $creatorName = trim(($finance['creator_first_name'] ?? '') . ' ' . ($finance['creator_last_name'] ?? ''));
    $isExpense = (($finance['transaction_type'] ?? '') === 'expense');
    $isInvoice = (($finance['transaction_type'] ?? '') === 'invoice');
    $supportsPaymentExchangeFields = !empty($supports_payment_exchange_fields);
    $paymentStatusKey = $currentInvoice['status'] ?? $finance['payment_status'] ?? 'pending';
    $isPayment = ($finance['transaction_type'] ?? '') === 'payment';
    $receiptStatus = null;
    if ($isPayment && \App\Services\StandaloneReceiptProjection::hasUnlinkedReversal($receipt_panel ?? [], $payments ?? [])) {
        // An empty link ledger cannot establish the remaining funds after a legacy reversal.
        $receiptStatus = \App\Services\StandaloneReceiptProjection::status($finance, $documentUnit, true);
        $receipt_panel = is_array($receipt_panel ?? null) ? $receipt_panel : [];
        unset($receipt_panel['funds'], $receipt_panel['recorded_remainder_cents'], $receipt_panel['usable_now_cents']);
        $receipt_panel['restricted'] = true;
        $receipt_panel['restricted_reason'] = 'reasonUnlinkedPayments';
        $receipt_panel['evidence_needed'] = 'manager_reconciliation';
        $receipt_panel['reviewer_role'] = 'clinic_manager';
        $receipt_panel['history'] = $receipt_panel['history'] ?? [];
        $receipt_panel['writes_enabled'] = $receipt_panel['writes_enabled'] ?? false;
        $receipt_panel['can_edit'] = $receipt_panel['can_edit'] ?? $v4Can('finance', 'edit');
    } elseif ($isPayment && !empty($receipt_panel)) {
        if (!empty($receipt_panel['funds']) && is_array($receipt_panel['funds']) && isset($receipt_panel['total'])) {
            $rf = $receipt_panel['funds'];
            $rTotal = (int) $receipt_panel['total'];
            $rUnit = $receipt_panel['unit'] ?? $documentUnit;
            $srForStatus = [
                'currency' => $rUnit,
                'original_base' => \App\Services\InvoiceCorrectionMoney::decimal($rTotal),
                'void_base' => \App\Services\InvoiceCorrectionMoney::decimal(!empty($rf['void']) ? $rTotal : 0),
                'refund_base' => \App\Services\InvoiceCorrectionMoney::decimal((int) ($rf['refunded'] ?? 0)),
                'net_base' => \App\Services\InvoiceCorrectionMoney::decimal((int) ($rf['net'] ?? max(0, $rTotal - (!empty($rf['void']) ? $rTotal : (int) ($rf['refunded'] ?? 0))))),
                'available_base' => \App\Services\InvoiceCorrectionMoney::decimal((int) ($rf['free'] ?? 0)),
            ];
            $receiptStatus = \App\Services\StandaloneReceiptProjection::status(
                $finance + ['total_amount' => $totalAmount, 'standalone_receipt' => $srForStatus],
                $documentUnit
            );
        } elseif (!empty($receipt_panel['history']) || ($receipt_panel['classification']['reason_code'] ?? '') === 'has_unlinked_payments') {
            $hasUnlinkedPayments = ($receipt_panel['classification']['reason_code'] ?? '') === 'has_unlinked_payments';
            $hasReversalWithoutFunds = $hasUnlinkedPayments || (bool) array_filter(
                $receipt_panel['history'] ?? [],
                static fn($link): bool => is_array($link) && in_array($link['operation'] ?? '', ['void', 'refund'], true)
            );
            if ($hasReversalWithoutFunds) {
                $receiptStatus = \App\Services\StandaloneReceiptProjection::status(
                    $finance + ['total_amount' => $totalAmount],
                    $documentUnit,
                    true
                );
            }
        }
    }
    // An unverified booking currency does not by itself reverse the recorded payment.
    $recordedOnly = !empty($receiptStatus['unknown']) && ($receipt_panel['restricted_reason'] ?? '') === 'reasonCurrencyUnverified';
    $paymentStatusLabel = ($receiptStatus && $receiptStatus['effective'] && !$recordedOnly)
        ? lang($receiptStatus['label_key'])
        : (!empty($receipt_panel['void']) ? lang('ReceiptLink.voided') : lang('Finance.' . $paymentStatusKey));
    if ($paymentStatusLabel === 'Finance.' . $paymentStatusKey) {
        $paymentStatusLabel = ucfirst($paymentStatusKey);
    }
    $transactionTypeKey = $finance['transaction_type'] ?? 'transaction';
    $transactionTypeLabel = lang('Finance.' . $transactionTypeKey);
    if ($transactionTypeLabel === 'Finance.' . $transactionTypeKey) {
        $transactionTypeLabel = ucfirst(str_replace('_', ' ', $transactionTypeKey));
    }
    $serviceTypeKey = $finance['service_type'] ?? 'other';
    $serviceTypeLabel = lang('Finance.' . $serviceTypeKey);
    if ($serviceTypeLabel === 'Finance.' . $serviceTypeKey) {
        $serviceTypeLabel = ucfirst(str_replace('_', ' ', $serviceTypeKey));
    }
    $expenseCategoryKey = strtolower(trim((string) ($finance['expense_category'] ?? 'miscellaneous')));
    $expenseCategoryLabel = $expense_category_options[$expenseCategoryKey] ?? ucfirst(str_replace('_', ' ', $expenseCategoryKey));
    $paidSoFar = floatval($finance['amount_paid'] ?? 0);
    $balanceDue = floatval($finance['correction_position']['remaining_base'] ?? $finance['balance_due'] ?? max(0, $totalAmount - $paidSoFar));
    if (isset($currentInvoice)) {
        $balanceDue = $currentInvoice['due'];
    }
    $expense = $isExpense ? \App\Services\FinanceDocumentSummary::expense($finance, $payments ?? [], $totalAmount, $documentUnit) : [];
    $missingLinkedMethod = $isExpense && \App\Services\ExpenseHistoryGuard::missingLinkedMethod($finance);
    $expenseRows = $expense['rows'] ?? [];
    if ($isExpense) {
        $paidSoFar = $expense['paid'] ?? null;
        $balanceDue = $expense['due'] ?? null;
    }
    $showSettlementSummary = $isInvoice || $expenseRows;
    $dueText = $isExpense ? ($expenseRows['balanceDueLabel'] ?? lang('Finance.inventoryNoncash'))
        : ($balanceDue === null ? lang('Finance.currentBalanceUnavailable') : number_format($balanceDue, 2) . ' ' . $documentUnit);
    $needsReconciliation = $isExpense && $expenseRows && empty($payments)
        && ($finance['payment_status'] ?? '') !== 'cancelled' && $balanceDue !== 0 && $balanceDue !== 0.0
        && !\App\Services\FinanceSettlementService::openWithoutReceipts($finance);
    $canEditEntry = $v4Can('finance', 'edit')
        && (!$isExpense || strtolower(trim($expenseCategoryKey)) !== 'salaries' || !empty($canEditTeamFinance));
    $showFinanceForms = $canEditEntry && $showSettlementSummary && $balanceDue !== null
        && (!$isExpense || (!empty($expense_payable) && !$needsReconciliation && $balanceDue > 0 && ($finance['payment_status'] ?? '') !== 'cancelled'));
    $canRecordPayment = $showFinanceForms && ($finance['payment_status'] ?? '') !== 'cancelled'
        && ($currentInvoice['eligible'] ?? ($balanceDue > 0));
    $showProviderPayoutForms = !empty($canEditTeamFinance) && $v4Can('finance', 'edit') && !empty($provider_payouts);
    $billedClinicalChargeLines = $billed_clinical_charge_lines ?? [];
    [$serviceNotes] = \App\Services\FinanceDocumentSummary::clinicalDetails($finance, $billedClinicalChargeLines);
    $billedInventoryUsageRows = $billed_inventory_usage_rows ?? [];
    $billedInventoryUsageByTreatmentId = [];
    foreach ($billedInventoryUsageRows as $usageRow) {
        $usageTreatmentId = (int) ($usageRow['treatment_id'] ?? 0);
        if ($usageTreatmentId > 0) {
            $billedInventoryUsageByTreatmentId[$usageTreatmentId][] = $usageRow;
        }
    }
    $summarizeInventoryUsage = inventory_usage_summary(...);
    $settlementCardTitle = $isExpense ? lang('Finance.expenseSettlementOverview') : lang($isInvoice ? 'Finance.invoiceSettlementOverview' : 'Finance.transactionSummary');
    $recordPaymentTitle = $isExpense ? lang('Finance.recordExpensePayment') : lang('Finance.recordInvoicePayment');
    $markFullyPaidLabel = $isExpense ? lang('Finance.markExpenseAsFullyPaid') : lang('Finance.markInvoiceAsFullyPaid');
    $deleteLedgerLabel = lang('Finance.deleteLedger');
    if ($deleteLedgerLabel === 'Finance.deleteLedger') {
        $deleteLedgerLabel = service('request')->getLocale() === 'ar' ? 'حذف السجل' : 'Delete Ledger';
    }
    $isRtl = in_array(service('request')->getLocale(), ['ar', 'he', 'fa', 'ur'], true);
    $statusTone = match ($paymentStatusKey) {
        'paid' => ['pill' => 'bg-emerald-100 text-emerald-700', 'dot' => 'bg-emerald-500', 'text' => 'text-emerald-700', 'hero_bg' => 'rgba(16,185,129,0.22)', 'hero_border' => 'rgba(167,243,208,0.4)'],
        'partial' => ['pill' => 'bg-blue-100 text-blue-700', 'dot' => 'bg-blue-500', 'text' => 'text-blue-700', 'hero_bg' => 'rgba(96,165,250,0.22)', 'hero_border' => 'rgba(191,219,254,0.4)'],
        'pending' => ['pill' => 'bg-amber-100 text-amber-700', 'dot' => 'bg-amber-500', 'text' => 'text-amber-700', 'hero_bg' => 'rgba(251,191,36,0.22)', 'hero_border' => 'rgba(253,230,138,0.4)'],
        'overdue' => ['pill' => 'bg-rose-100 text-rose-700', 'dot' => 'bg-rose-500', 'text' => 'text-rose-700', 'hero_bg' => 'rgba(244,63,94,0.22)', 'hero_border' => 'rgba(254,205,211,0.4)'],
        default => ['pill' => 'bg-gray-100 text-gray-700', 'dot' => 'bg-gray-400', 'text' => 'text-gray-700', 'hero_bg' => 'rgba(255,255,255,0.12)', 'hero_border' => 'rgba(255,255,255,0.2)'],
    };
    $typeTone = $isExpense
        ? ['icon' => 'fa-receipt', 'bg' => 'bg-amber-600', 'soft' => 'bg-amber-100 text-amber-800']
        : ['icon' => 'fa-file-invoice-dollar', 'bg' => 'bg-blue-600', 'soft' => 'bg-blue-100 text-blue-800'];
    $counterpartyName = trim((string) ($finance['counterparty_name'] ?? ''));
    $relatedPartyTitle = $isExpense ? lang('Finance.payeeVendor') : lang('Finance.patient');
    $relatedPartyValue = $isExpense ? $counterpartyName : trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
    $relatedPartyMeta = $isExpense
        ? ($counterpartyName !== '' ? $expenseCategoryLabel : lang('Finance.unknown'))
        : (!empty($patient['patient_id']) ? lang('Finance.idLabel') . ': ' . $patient['patient_id'] : lang('Finance.unknown'));
    $descriptionPreview = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($finance['description'] ?? ''))));
    $ui = $isRtl
        ? [
            'pageTitle' => $isInvoice ? 'الفاتورة' : ($isExpense ? 'المصروف' : 'المعاملة'),
            'recordPayment' => $isInvoice ? lang('Finance.receiveInvoicePayment') : 'إضافة دفعة',
            'recordRefund' => 'إضافة استرداد',
            'back' => 'رجوع',
            'edit' => 'تعديل',
            'details' => 'التفاصيل',
            'patient' => 'المريض',
            'paymentInfo' => 'بيانات الدفع',
            'openProfile' => 'فتح الملف',
            'history' => 'سجل الحركة',
            'historyHelp' => 'كل الدفعات والاستردادات والتعديلات',
            'paymentKicker' => 'دفعة',
            'refundKicker' => 'استرداد',
            'paymentNotice' => 'أدخل بيانات الدفعة. يبقى الرصيد المتبقي محسوباً بعملة العيادة الأساسية.',
            'refundNotice' => 'أدخل بيانات الاسترداد. يبقى الرصيد المتبقي محسوباً بعملة العيادة الأساسية.',
            'savePayment' => 'حفظ الدفعة',
            'saveRefund' => 'حفظ الاسترداد',
            'type' => 'النوع',
            'enteredAmount' => 'المبلغ المسجل',
            'baseAmount' => 'المبلغ الأساسي',
            'method' => 'طريقة الدفع',
            'date' => 'التاريخ',
            'updated' => 'آخر تحديث',
            'amountRequired' => 'المبلغ *',
            'methodRequired' => 'طريقة الدفع *',
            'optionalNote' => 'ملاحظة اختيارية...',
            'refundNote' => 'ملاحظة الاسترداد',
        ]
        : [
            'pageTitle' => $isInvoice ? 'Invoice' : ($isExpense ? 'Expense' : 'Transaction'),
            'recordPayment' => $isInvoice ? lang('Finance.receiveInvoicePayment') : 'Add Payment',
            'recordRefund' => 'Add Refund',
            'back' => 'Back',
            'edit' => 'Edit',
            'details' => 'Details',
            'patient' => 'Patient',
            'paymentInfo' => 'Payment Info',
            'openProfile' => 'Open Profile',
            'history' => 'Payment History',
            'historyHelp' => 'All payments, refunds, and adjustments',
            'paymentKicker' => 'Payment',
            'refundKicker' => 'Refund',
            'paymentNotice' => 'Enter the payment details. Remaining balance stays in the clinic currency.',
            'refundNotice' => 'Enter the refund details. Remaining balance stays in the clinic currency.',
            'savePayment' => 'Save Payment',
            'saveRefund' => 'Save Refund',
            'type' => 'Type',
            'enteredAmount' => 'Entered Amount',
            'baseAmount' => 'Base Amount',
            'method' => 'Payment Method',
            'date' => 'Date',
            'updated' => 'Updated',
            'amountRequired' => 'Amount *',
            'methodRequired' => 'Payment Method *',
            'optionalNote' => 'Optional note...',
            'refundNote' => 'Refund Note',
        ];
    $providerPayoutUi = $isRtl
        ? [
            'sectionTitle' => 'دفعات مقدم الخدمة',
            'sectionStatusOpen' => 'يوجد مبلغ متبق',
            'sectionStatusClear' => 'مكتمل',
            'originalGross' => 'المبلغ الإجمالي الأصلي',
            'doctorShare' => 'حصة مقدم الخدمة',
            'paid' => 'تم دفعه',
            'left' => 'المتبقي',
            'clinicKeeps' => 'حصة العيادة',
            'rule' => 'طريقة الحساب',
            'history' => 'سجل الدفعات',
            'historyHelp' => 'آخر الدفعات المسجلة لمقدم الخدمة هذا',
            'historyEmpty' => 'لا توجد دفعات مسجلة بعد.',
            'historyDate' => 'التاريخ',
            'historyMethod' => 'الطريقة',
            'historyAmount' => 'المبلغ',
            'historyNotes' => 'ملاحظة',
            'action' => 'دفع لمقدم الخدمة',
            'kicker' => 'دفعة مقدم خدمة',
            'notice' => 'أدخل بيانات دفعة مقدم الخدمة. يتم تحديث الرصيد بعد الحفظ.',
            'save' => 'حفظ الدفعة',
            'balanceReady' => 'مبلغ جاهز للدفع',
        ]
        : [
            'sectionTitle' => 'Provider Pay',
            'sectionStatusOpen' => 'Amount left',
            'sectionStatusClear' => 'Done',
            'originalGross' => 'Original gross amount',
            'doctorShare' => 'Provider Share',
            'paid' => 'Paid',
            'left' => 'Left to Pay',
            'clinicKeeps' => 'Clinic Share',
            'rule' => 'Rule',
            'history' => 'Payment History',
            'historyHelp' => 'Recent payments recorded for this provider',
            'historyEmpty' => 'No provider payments recorded yet.',
            'historyDate' => 'Date',
            'historyMethod' => 'Method',
            'historyAmount' => 'Amount',
            'historyNotes' => 'Note',
            'action' => 'Pay Provider',
            'kicker' => 'Provider Payment',
            'notice' => 'Enter the provider payment details. The balance updates after saving.',
            'save' => 'Save Payment',
            'balanceReady' => 'Amount ready to pay',
        ];
    $reviewPayments = service('request')->getGet('review') === 'payments';
    $providerPayoutPaymentHistory = $provider_payout_payment_history ?? [];
    $receiptUrl = static fn(int $id): string => esc(base_url('finance/' . (int) $finance['id'] . '/invoice?receipt=' . $id), 'attr');
    $entryRows = array_column($payments ?? [], null, 'id');
    $selectedReceiptId = $isInvoice ? (int) ($selected_receipt_id ?? 0) : 0;
    $selectedReceipt = $entryRows[$selectedReceiptId] ?? null;
    $priorRefund = $settlementReview['refund'] ?? null;
    $refundAvailable = !empty($can_reverse) && ($refundable_cash ?? 0) > 0 && (!$priorRefund || isset($priorRefund['token']));
    $canReverseSelected = $selectedReceipt && $showFinanceForms && !empty($can_reverse)
        && isset($reversible[$selectedReceiptId]) && (isset($voidable[$selectedReceiptId]) || $refundAvailable);
    $selectedVoid = false;
    if ($showFinanceForms && ($selectedReceipt['type'] ?? '') === 'payment' && !empty($fully_voided_receipts[$selectedReceiptId])
        && !isset($reversal_issues[$selectedReceiptId]) && isset($refundable_cash)) {
        foreach ($entryRows as $entry) {
            if ($entry['type'] === 'void' && (int) ($entry['related_payment_id'] ?? 0) === $selectedReceiptId
                && ($entry['booked_unit'] ?? null) === $documentUnit && (float) $entry['amount'] > 0) {
                $selectedVoid = true;
                break;
            }
        }
    }
    $reversalReason = static fn(string $reason): string => lang($reason === 'bookingConflict'
        ? 'Finance.bookingConflict' : 'ReceiptLink.' . $reason);
    $receiptDetails = $isInvoice && !empty($patient) ? $entryRows : [];
    $receipt_balances ??= [];
    $receiptAmounts = static function (array $entry): array {
        $unit = $entry['booked_unit'] ?? null;
        $received = is_numeric($entry['amount_original'] ?? null)
            ? ProviderCurrencySummary::native($entry['amount_original'], $entry['currency'] ?? null)
            : lang('Finance.unknown');
        $booked = is_numeric($entry['amount'] ?? null)
            ? ProviderCurrencySummary::native($entry['amount'], $unit)
            : lang('Finance.unknown');
        return [$received, $booked, $received !== $booked || ProviderCurrencySummary::currency($unit) === 'UNKNOWN'];
    };
    $receiptSummary = static function (array $entry, bool $fresh = false) use ($receiptAmounts, $receipt_balances, $relatedPartyValue, $patient, $finance, $dueText): void {
        [$received, $booked, $showBooked] = $receiptAmounts($entry);
        $unit = $entry['booked_unit'] ?? null;
        $after = isset($receipt_balances[$entry['id']])
            ? ProviderCurrencySummary::native($receipt_balances[$entry['id']], $unit)
            : lang('Finance.historicalBalanceUnavailable');
        ?>
        <div>
            <div><bdi><?= esc($relatedPartyValue !== '' ? $relatedPartyValue : lang('Finance.unknown')) ?></bdi>
                <?php if (!empty($patient['patient_id'])): ?> · <bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi><?php endif ?>
                · <bdi dir="ltr"><?= esc($finance['transaction_id']) ?></bdi></div>
            <div><?= esc(lang('Finance.paymentRecordReference')) ?> <bdi dir="ltr">#<?= (int)$entry['id'] ?></bdi></div>
            <div><?= esc(lang('Finance.receiptAmountReceived')) ?> <b><bdi dir="ltr"><?= esc($received) ?></bdi></b>
                · <?= esc(FinanceDocumentSummary::method($entry['payment_method'] ?? null)) ?></div>
            <?php if ($showBooked): ?>
                <div><?= esc(lang('Finance.receiptBaseEquivalent')) ?> <bdi dir="ltr"><?= esc($booked) ?></bdi></div>
            <?php endif ?>
            <?php if ($after !== $dueText && (!$fresh || isset($receipt_balances[$entry['id']]))): ?>
                <div><?= esc(lang('Finance.dueAfterPayment')) ?> <bdi dir="ltr"><?= esc($after) ?></bdi></div>
            <?php endif ?>
            <div><?= esc(lang('Finance.remainingNow')) ?> <b><bdi dir="ltr"><?= esc($dueText) ?></bdi></b></div>
        </div>
        <?php
    };
    $receiptAction = static function (int $id) use ($receiptUrl, $receiptDetails): void {
        if (($receiptDetails[$id]['type'] ?? '') !== 'payment') return;
        ?>
        <a class="button secondary receipt-copy" href="<?= $receiptUrl($id) ?>" target="_blank" rel="noopener">
            <?= esc(lang('Finance.openReceipt')) ?>
        </a>
        <?php
    };
    $voidable ??= [];
    $correctable = $showFinanceForms && !empty($can_reverse) ? ($correctable ?? []) : [];
    $return_to ??= '';
    $paymentActions = static function (int $id) use ($voidable, $correctable, $refundAvailable, $priorRefund, $isInvoice, $selectedReceiptId, $finance, $return_to): void {
        ?>
        <div class="rl-actions">
            <?php if ($row = $correctable[$id] ?? null): ?>
                <?php foreach (['replace','transfer'] as $action): ?>
                    <button type="button" class="button <?= $action === 'replace' ? 'primary' : 'secondary' ?>"
                        data-correct-payment="<?= $id ?>" data-kind="<?= $action ?>" aria-controls="invoice-correction"
                        data-amount="<?= esc($row['amount'], 'attr') ?>" data-date="<?= esc($row['payment_date'], 'attr') ?>"
                        data-method="<?= esc($row['payment_method'], 'attr') ?>"><?= esc(lang('ReceiptLink.'.$action)) ?></button>
                <?php endforeach ?>
            <?php endif ?>
            <?php if ($isInvoice && $refundAvailable): ?>
                <?php if ($selectedReceiptId && $selectedReceiptId !== $id): ?>
                    <?php $url = workflow_context_url('finance/'.(int)$finance['id'].'?receipt_action=refund&correct_receipt='.$id, $return_to); ?>
                    <a class="button secondary" href="<?= esc($url.'#receipt-'.$id, 'attr') ?>"><?= esc(lang('ReceiptLink.refund')) ?></a>
                <?php else: ?>
                    <button type="button" class="button secondary" data-finance-open="refundModal" data-preselect-receipt="<?= $id ?>"
                        <?php if ($priorRefund): ?>data-settlement-review="<?= esc($priorRefund['token'], 'attr') ?>"<?php endif ?>>
                        <?= esc(lang($priorRefund ? 'Finance.anotherRefund' : 'ReceiptLink.refund')) ?>
                    </button>
                <?php endif ?>
            <?php endif ?>
            <?php if (isset($voidable[$id])): ?>
                <button type="button" class="button secondary" data-finance-void-payment="<?= $id ?>"><?= esc(lang('ReceiptLink.void')) ?></button>
            <?php endif ?>
        </div>
        <?php
    };
    $entryActions = [
        'payment' => [$canRecordPayment, 'paymentModal', 'recordPayment', 'anotherPayment'],
        'refund' => [$showFinanceForms && $isInvoice && !empty($reversible) && !empty($can_reverse) && ($refundable_cash ?? 0) > 0, 'refundModal', 'recordRefund', 'anotherRefund'],
    ];
    $settlementReview ??= [];
    $creditOffer ??= null;
    if ($creditOffer) $ui['recordPayment'] = lang('ReceiptLink.receiveNewPayment');
    $renderEntryAction = static function (string $operation) use (
        $entryActions, $settlementReview, $creditOffer, $entryRows, $isInvoice, $receiptSummary, $relatedPartyValue, $patient, $ui, $selectedReceiptId
    ): void {
        [$enabled, $modalId, $usualLabel, $nextLabel] = $entryActions[$operation];
        if (!$enabled) return;
        $review = $settlementReview[$operation] ?? null;
        $previous = $entryRows[$review['receipt'] ?? 0] ?? null;
        ?>
        <?php if ($review): ?>
            <div class="settlement-review" data-review-entry tabindex="-1">
                <?php if ($previous): ?>
                    <strong><?= esc(lang('Finance.' . $operation)) ?> · <?= esc(lang('Finance.reviewBeforeNext')) ?></strong>
                    <?php if ($isInvoice && $operation === 'payment'): ?>
                        <?php $receiptSummary($previous); ?>
                    <?php else: ?>
                        <span><bdi><?= esc($relatedPartyValue) ?></bdi>
                            <?php if ($isInvoice && !empty($patient['patient_id'])): ?> · <bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi><?php endif ?>
                        </span>
                        <span><bdi dir="ltr"><?= esc(ProviderCurrencySummary::native($previous['amount'], $previous['booked_unit'] ?? null)) ?></bdi>
                            · <?= esc(FinanceDocumentSummary::method($previous['payment_method'] ?? null)) ?></span>
                    <?php endif ?>
                    <span><a href="#receipt-<?= (int) $previous['id'] ?>"><bdi dir="ltr"><?= esc(!empty($previous['payment_date']) ? formatDate($previous['payment_date']) : lang('Finance.unknown')) ?></bdi></a></span>
                <?php else: ?>
                    <p><?= esc(lang('Finance.' . $review['message'])) ?></p>
                <?php endif ?>
        <?php endif ?>
        <?php if (($operation !== 'refund' || !$selectedReceiptId) && (!$review || isset($review['token']))): ?>
            <?php if ($operation === 'payment' && $creditOffer): ?>
                <?= view('finance/partials/credit_offer', ['offer'=>$creditOffer]) ?>
            <?php endif ?>
            <button type="button" <?= $operation === 'payment' ? 'id="record-payment"' : '' ?>
                    class="button <?= $operation === 'payment' && !$creditOffer ? 'primary' : 'secondary' ?>" data-finance-open="<?= $modalId ?>"
                    <?php if ($review): ?>data-settlement-review="<?= esc($review['token'], 'attr') ?>"<?php endif ?>>
                <?= esc($previous ? lang('Finance.' . $nextLabel) : $ui[$usualLabel]) ?>
            </button>
        <?php endif ?>
        <?php if ($review): ?></div><?php endif ?>
        <?php
    };
?>
<div class="finance-record"<?= $isExpense ? ' data-bill' : '' ?>>
<header class="fr-heading">
    <div>
        <h1><?= esc($isExpense && !empty($finance['counterparty_name']) ? $finance['counterparty_name'] : $transactionTypeLabel) ?></h1>
        <?php if ($isInvoice): ?><small><bdi dir="ltr"><?= esc($finance['transaction_id']) ?></bdi></small><?php endif ?>
        <?php if (!empty($stock_receipt)): ?>
            <strong><bdi><?= esc($stock_receipt['item_name']) ?></bdi> · <?= esc(lang('Inventory.receivedQty')) ?> <bdi><?= (int) $stock_receipt['quantity_change'] ?> <?= !empty($stock_receipt['unit']) ? esc(lang('Inventory.unit' . ucfirst($stock_receipt['unit']))) : '' ?></bdi></strong>
        <?php endif ?>
        <?php if (($isInvoice || !empty($receipt_panel)) && !empty($patient)): ?>
            <strong><bdi><?= esc($relatedPartyValue !== '' ? $relatedPartyValue : lang('Finance.unknown')) ?></bdi></strong>
            <?php if (!empty($patient['patient_id'])): ?>
                · <?= esc(lang('Finance.invoiceFileNumber')) ?> <bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi>
            <?php endif ?>
        <?php endif ?>
    </div>
    <div class="fr-actions">
        <?php if ($isInvoice && !empty($patient['id'])): ?>
            <a class="button secondary" href="<?= esc(workflow_context_url('patient/' . (int) $patient['id'], $return_to ?? null), 'attr') ?>"><?= esc(lang('Finance.openPatientProfile')) ?></a>
        <?php endif ?>
        <a class="button secondary" href="<?= esc(workflow_back('finance',$return_to??null)) ?>"><?= esc($ui['back']) ?></a>
    </div>
</header>
<?php if ($isPayment): ?>
    <?php foreach ($payments ?? [] as $entry):
        if (ProviderCurrencySummary::currency($entry['booked_unit'] ?? null) !== 'UNKNOWN') continue;
        [$received, $booked] = $receiptAmounts($entry);
        [, $kind] = FinanceDocumentSummary::receipt($entry['type'] ?? 'payment', false); ?>
        <section id="receipt-<?= (int)$entry['id'] ?>" tabindex="-1" class="form-notice">
            <strong><?= esc(lang('Finance.'.$kind)) ?> <bdi dir="ltr">#<?= (int)$entry['id'] ?></bdi></strong>
            <p><?= esc(lang('Finance.originalAmount')) ?> <bdi dir="ltr"><?= esc($received) ?></bdi>
                · <?= esc(lang('Finance.recordedRate')) ?> <bdi dir="ltr"><?= esc(\App\Services\FinanceWebMoney::historicalRate($entry['exchange_rate'] ?? null)) ?></bdi>
                · <?= esc(lang('Finance.receiptBaseEquivalent')) ?> <bdi dir="ltr"><?= esc($booked) ?></bdi></p>
            <?= esc(lang('Finance.currencyEvidenceHelp')) ?>
        </section>
    <?php endforeach ?>
<?php endif ?>
<?php if ($reviewCurrency || !empty($needsEvidence) || !empty($evidenceNotice)): ?>
    <section id="currency-review" tabindex="-1" class="form-notice">
        <?php if (!empty($evidenceNotice) && !($selectedReceipt && $evidenceNotice === 'evidenceSaved')): ?><p role="status"><?= esc(lang('ReceiptLink.'.$evidenceNotice)) ?></p><?php endif ?>
        <?php if ($reviewCurrency || !empty($needsEvidence)): ?>
        <?php include APPPATH.'Views/finance/partials/booking_evidence.php'; ?>
        <?php if ($reviewCurrency): ?>
        <?= esc(lang('Finance.originalAmount')) ?> <bdi dir="ltr"><?= esc($amountOriginal !== null
            ? ProviderCurrencySummary::native($amountOriginal, $originalCurrency) : lang('Finance.unknown')) ?></bdi>
        · <?= esc(lang('Finance.recordedRate')) ?> <bdi dir="ltr"><?= esc(\App\Services\FinanceWebMoney::historicalRate($amountOriginal === null ? null : $exchangeRate)) ?></bdi>
        <?php endif ?>
        <?php endif ?>
    </section>
<?php endif ?>
<?php if ($isExpense && !empty($sourceReviewRequired)): ?>
    <p class="form-notice form-notice--error" role="status"><?= esc(lang('Finance.expenseSourceReview')) ?></p>
<?php elseif ($missingLinkedMethod && $canEditEntry): ?>
    <p class="form-notice" role="status"><?= esc(lang('Finance.expenseMethodReview')) ?></p>
<?php elseif ($isInvoice && !empty($sourceReviewRequired)): ?>
    <div class="form-notice form-notice--error" role="status">
        <?= esc(lang('Finance.sourceReviewRequired')) ?>
        <p><?= esc(lang('Finance.clinicalDebtReview')) ?></p>
        <?php foreach ($billedClinicalChargeLines as $charge):
            if (empty($charge['entered_in_error'])) continue;
            $chargeId = (int)$charge['id'];
            $target = $chargeReview['targets'][$chargeId] ?? null; ?>
            <div><?= esc(lang('Finance.affectedCharge')) ?> <bdi dir="ltr">#<?= $chargeId ?> · <?= esc(ProviderCurrencySummary::native(
                $charge['invoice_price'] ?? $charge['net_production_amount'] ?? null, $charge['currency'] ?? null)) ?></bdi>
                <?php if ($target): ?>
                    <a class="button secondary" href="<?= esc(site_url('finance/'.(int)$finance['id'].'/corrections').'?charge='.rawurlencode($target).'#ic-line', 'attr') ?>"><?= esc(lang('Finance.reviewChargeCorrection')) ?></a>
                <?php endif ?>
            </div>
        <?php endforeach ?>
        <?php if (!empty($chargeReview['history'])): ?>
            <a class="button secondary" href="<?= esc(site_url('finance/'.(int)$finance['id'].'/corrections').'#issued-history', 'attr') ?>"><?= esc(lang('InvoiceCorrections.history')) ?></a>
        <?php endif ?>
        <a class="button secondary" href="#payment-history"><?= esc(lang('Studio.financeCheckHistory')) ?></a>
    </div>
<?php endif ?>
<?php if (!empty($receiptDraft['back']) && !$canRecordPayment): ?>
    <a class="button secondary" href="<?= esc($receiptDraft['back'],'attr') ?>"><?= esc(lang('ReceiptHandoff.back')) ?></a>
<?php endif ?>
<?php if (!empty($receipt_panel)): ?>
    <?= view('finance/partials/receipt_link', [
        'panel' => $receipt_panel,
        'requestedOperation' => service('request')->getGet('receipt_action'),
        'record' => $finance,
        'can_edit' => $v4Can('finance', 'edit'),
        'clinic_today' => $clinic_today ?? null,
        'liquidity_account_options' => $liquidity_account_options ?? [],
    ]) ?>
<?php endif ?>
<?php if (!empty($expenseReview)) include APPPATH.'Views/finance/partials/expense_correction.php'; ?>
<?php if (!empty($settlementNotice)): ?>
    <?php
    $receipt = (int) $settlementNotice['receipt'];
    $posted = $isInvoice ? ($entryRows[$receipt] ?? null) : null;
    ?>
    <section id="settlement-result" class="fr-panel fr-confirmation" role="status" tabindex="-1"<?= $reviewPayments ? '' : ' autofocus' ?>>
        <div>
            <h2><?= esc(lang('Finance.' . $settlementNotice['key'])) ?></h2>
            <?php if ($posted && $posted['type'] === 'payment'): ?>
                <?php $receiptSummary($posted, $settlementNotice['key'] === 'paymentRecordedNotice'); ?>
            <?php else: ?>
                <p><?= esc(lang($isInvoice ? 'Finance.remainingNow' : 'Finance.balanceDue')) ?> <strong><bdi dir="ltr"><?= esc($dueText) ?></bdi></strong></p>
            <?php endif ?>
        </div>
        <?php $receiptAction($receipt); ?>
        <a class="button secondary" href="<?= $receipt ? '#receipt-'.$receipt : '#payment-history' ?>">
            <?= esc(lang('Studio.financeCheckHistory')) ?>
        </a>
    </section>
<?php endif ?>
<?php if ($isInvoice && ($currentInvoice['status'] ?? '') === 'unknown'): ?>
    <p class="form-notice form-notice--error" role="status"><?= esc(lang('ReceiptLink.invoiceBalanceUnavailableReason')) ?></p>
<?php endif ?>
<?php if ($isInvoice): ?>
    <section id="finance-settlement" class="fr-panel fr-invoice-summary" aria-labelledby="invoice-settlement-title" tabindex="-1">
        <h2 id="invoice-settlement-title"><?= esc($settlementCardTitle) ?></h2>
        <div class="fr-invoice-balance">
            <dl>
                <dt><?= esc(lang('Finance.balanceDue')) ?></dt>
                <dd><bdi dir="ltr"><?= esc($dueText) ?></bdi></dd>
            </dl>
            <?php if ($balanceDue === null): ?>
                <p class="form-notice"><?= esc(lang('Finance.reconcileInvoice')) ?></p>
            <?php endif ?>
            <?php $renderEntryAction('payment'); ?>
            <?php if ($canRecordPayment && $balanceDue > 0): ?>
                <button type="button" class="button secondary" data-finance-close-balance="<?= (int) $finance['id'] ?>"><?= esc(lang('ReceiptLink.waive')) ?></button>
            <?php endif ?>
        </div>
        <dl class="fr-invoice-totals">
            <?php if (isset($currentInvoice['recordedDue'])): ?>
                <div><dt><?= esc(lang('Finance.recordedInvoice').' · '.lang('Finance.balanceDue')) ?></dt><dd><bdi dir="ltr"><?= esc($currentInvoice['recordedDue']) ?></bdi></dd></div>
            <?php endif ?>
            <div><dt><?= esc(lang('Finance.totalAmount')) ?></dt><dd><bdi dir="ltr"><?= number_format($totalAmount,2) ?> <?= esc($documentUnit) ?></bdi></dd></div>
            <?php foreach ($settlementRows as $label => $value): ?>
                <div<?= $label === 'remainingPatientCredit' ? ' class="fr-remaining-credit"' : '' ?>><dt><?= esc(lang('Finance.' . $label)) ?></dt><dd><bdi dir="ltr"><?= esc($value) ?></bdi></dd></div>
            <?php endforeach ?>
        </dl>
    </section>
<?php endif ?>
<div class="fr-layout">
    <div class="fr-main">
        <section class="fr-panel">
            <h2><?= esc($ui['details']) ?><?php if (!$isInvoice || empty($sourceReviewRequired)): ?> · <?= esc($isExpense ? $expenseCategoryLabel : $serviceTypeLabel) ?><?php endif ?></h2>
            <?php if (!$isInvoice): ?><p><bdi dir="ltr"><?= esc($finance['transaction_id']) ?></bdi></p><?php endif ?>
<dl class="fr-context">
    <div><dt><?= esc(lang($recordedOnly ? 'ReceiptLink.recordedStatus' : 'Finance.status')) ?></dt><dd><?= esc($paymentStatusLabel) ?></dd></div>
    <?php if ($isPayment): ?>
        <?php foreach (['paid_date'=>'collectedOn', 'transaction_date'=>'postedOn', 'created_at'=>'recordedAt'] as $field=>$label): ?>
            <div><dt><?= esc(lang('Finance.' . $label)) ?></dt><dd><bdi dir="ltr"><?= esc(empty($finance[$field])
                ? lang('Finance.unknown') : ($field === 'created_at' ? formatDateTime($finance[$field]) : formatDate($finance[$field]))) ?></bdi></dd></div>
        <?php endforeach ?>
    <?php else: ?>
        <div><dt><?= esc($ui['date']) ?></dt><dd><?= !empty($finance['transaction_date']) ? formatDate($finance['transaction_date']) : esc(lang('Finance.unknown')) ?></dd></div>
    <?php endif ?>
    <div>
        <dt><?= esc($isInvoice ? lang('Finance.invoicePaymentMethod') : $ui['method']) ?></dt>
        <dd><?= esc($isExpense && !$expenseRows ? lang('Finance.inventoryNoncash') : FinanceDocumentSummary::method($finance['settlement_method'] ?? (($finance['payment_method'] ?? '') ?: 'unknown'))) ?></dd>
    </div>
    <div><dt><?= esc(lang('Finance.currency')) ?></dt><dd><?= esc($documentUnit) ?></dd></div>
</dl>
                    <div class="fr-panel-body">
                        <div >
                            <div class="fr-field-grid">
                                <?php if (!empty($finance['description'])): ?>
                                <div class="fr-fact">
                                    <span class="fr-label"><?= esc(lang($isExpense ? 'Finance.expenseDescription' : 'Finance.serviceDescription')) ?></span>
                                    <div><?= nl2br(esc($finance['description'])) ?></div>
                                </div>
                                <?php endif ?>
                                <div class="fr-fact">
                                    <label class="fr-label"><?= lang('Finance.createdByLabel') ?></label>
                                    <div >
                                        <?= $creatorName !== '' ? esc($creatorName) : lang('Finance.unknown') ?>
                                    </div>
                                </div>
                                <?php if ($isExpense && !empty($finance['counterparty_name'])): ?>
                                <div class="fr-fact">
                                    <label class="fr-label"><?= lang('Finance.payeeVendor') ?></label>
                                    <div >
                                        <?php if (!empty($supplier['id'])): ?>
                                            <a href="<?= base_url('inventory/suppliers/' . (int) $supplier['id']) ?>" >

                                                <span><?= esc($finance['counterparty_name']) ?></span>
                                            </a>
                                        <?php else: ?>
                                            <?= esc($finance['counterparty_name']) ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php endif; ?>
                                <?php if ($serviceNotes !== ''): ?>
                                <div class="fr-fact">
                                    <label class="fr-label"><?= lang('Finance.technicalDetails') ?></label>
                                    <div >
                                        <?= nl2br(esc($serviceNotes)) ?>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>

                            <?php if ($isConverted || (float) ($finance['discount_amount'] ?? 0) > 0 || (float) ($finance['tax_amount'] ?? 0) > 0 || (!$showSettlementSummary && !$isInvoice)): ?>
                            <div class="fr-breakdown">
                                <div class="fr-lines">
                                    <div >
                                        <span ><?= lang('Finance.subtotal') ?></span>
                                        <span dir="ltr"><?= number_format($finance['amount'], 2) ?> <?= esc($documentUnit) ?></span>
                                    </div>
                                    <?php if ($isConverted && !$reviewCurrency): ?>
                                    <div >
                                        <span ><?= lang('Finance.original') ?></span>
                                        <span dir="ltr">
                                            <?= number_format($amountOriginal, 2) ?> <?= esc($originalCurrency) ?>
                                            @ <?= esc(\App\Services\FinanceWebMoney::historicalRate($exchangeRate)) ?>
                                        </span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($finance['discount_amount'] > 0): ?>
                                    <div >
                                        <span ><?= lang('Finance.discount') ?></span>
                                        <span dir="ltr">-<?= number_format($finance['discount_amount'], 2) ?> <?= esc($documentUnit) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($finance['tax_amount'] > 0): ?>
                                    <div >
                                        <span ><?= lang('Finance.taxPercent') ?> (<?= number_format($taxPercent, 2) ?>%)</span>
                                        <span dir="ltr">+<?= number_format($finance['tax_amount'], 2) ?> <?= esc($documentUnit) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!$isInvoice): ?>
                                    <div >
                                        <span ><?= lang('Finance.total') ?></span>
                                        <span dir="ltr"><?= number_format($totalAmount, 2) ?> <span ><?= esc($documentUnit) ?></span></span>
                                    </div>
                                    <?php endif ?>

                                </div>
                            </div>
                        <?php endif ?>
                        </div>
                    </div>
        </section>

                <?php if ($billedClinicalChargeLines):
                    $showTreatments = $v4Can('treatments', 'view');
                    $showExams = $v4Can('examinations', 'view');
                ?>
                <section id="clinical-work" class="fr-panel">
                    <div class="fr-panel-heading">
                        <h2><?= esc(lang(isset($settlementRows['correctedCharge']) ? 'Finance.originalTreatmentPrices' : 'Finance.clinicalWorkBilled')) ?></h2>
                        <bdi dir="ltr"><?= esc(\App\Services\FinanceDocumentSummary::totals($billedClinicalChargeLines, 'invoice_price', 'currency')) ?></bdi>
                    </div>
                    <div class="fr-panel-body">
                        <?php if ($billedInventoryUsageRows): ?>
                            <p><?= esc(lang('UI.moneyTrailInventoryCost')) ?> <bdi dir="ltr"><?= esc(\App\Services\FinanceDocumentSummary::totals($billedInventoryUsageRows, 'total_cost', 'cost_unit')) ?></bdi></p>
                        <?php endif ?>
                        <table data-stack-records class="studio-grid fr-table">
                            <thead><tr>
                                <th><?= esc(lang('Finance.procedure')) ?></th>
                                <th><?= esc(lang('Finance.provider')) ?></th>
                                <th><?= esc(lang('Finance.serviceDate')) ?></th>
                                <?php if ($billedInventoryUsageRows): ?><th><?= esc(lang('UI.moneyTrailInventoryCost')) ?></th><?php endif ?>
                                <th><?= esc(lang('Finance.amount')) ?></th>
                            </tr></thead>
                            <tbody class="fr-lines">
                                        <?php foreach ($billedClinicalChargeLines as $line): ?>
                                            <?php
                                                $providerDisplay = trim((string) (($line['provider_first_name'] ?? '') . ' ' . ($line['provider_last_name'] ?? '')));
                                                if ($providerDisplay === '') {
                                                    $providerDisplay = trim((string) ($line['provider_name_snapshot'] ?? ''));
                                                }
                                                if ($providerDisplay === '') {
                                                    $providerDisplay = lang('Finance.unknown');
                                                }
                                                $treatmentId = (int)($line['linked_treatment'] ?? 0);
                                                $examinationId = (int)($line['linked_examination'] ?? 0);
                                                $lineInventoryRows = $billedInventoryUsageByTreatmentId[(int)($line['treatment_id'] ?? 0)] ?? [];
                                            ?>
                                            <tr >
                                                <td>
                                                    <?php $procedure = !empty($line['entered_in_error']) ? lang('Finance.affectedCharge').' #'.(int)$line['id']
                                                        : (($line['procedure_name'] ?? '') ?: lang('Finance.clinicalChargeLine')); ?>
                                                    <?php if ($treatmentId && $showTreatments): ?>
                                                        <a href="<?= esc(workflow_context_url('treatment/'.$treatmentId, $return_to ?? null), 'attr') ?>"><?= esc($procedure) ?></a>
                                                    <?php else: ?><?= esc($procedure) ?><?php endif ?>
                                                    <?php if (!empty($line['tooth_numbers'])): ?>
                                                        <bdi dir="ltr"><?= esc($line['tooth_numbers']) ?></bdi>
                                                    <?php endif ?>
                                                    <?php if ($examinationId && $showExams): ?>
                                                        <div><a href="<?= esc(workflow_context_url('examination/'.$examinationId, $return_to ?? null), 'attr') ?>"><?= esc(lang('UI.patientClinicalExamination')) ?></a></div>
                                                    <?php endif ?>
                                                </td>
                                                <td ><?= esc($providerDisplay) ?></td>
                                                <td ><?= !empty($line['service_date']) ? esc(formatDate($line['service_date'])) : esc(lang('Finance.notAvailable')) ?></td>
                                                <?php if ($billedInventoryUsageRows): ?>
                                                <td >
                                                    <?php if ($lineInventoryRows): ?>
                                                        <div  dir="ltr"><?= esc(\App\Services\FinanceDocumentSummary::totals($lineInventoryRows, 'total_cost', 'cost_unit')) ?></div>
                                                        <div >
                                                            <?php foreach (array_slice($lineInventoryRows, 0, 2) as $usageRow): ?>
                                                                <?php $usageFinanceId = (int) ($usageRow['finance_entry_id'] ?? 0); ?>
                                                                <?php if ($usageFinanceId > 0): ?>
                                                                    <a href="<?= esc(workflow_context_url('finance/' . $usageFinanceId, $return_to ?? null)) ?>" >

                                                                        <span><?= esc($summarizeInventoryUsage($usageRow)) ?></span>
                                                                    </a>
                                                                <?php else: ?>
                                                                    <span >

                                                                        <span><?= esc($summarizeInventoryUsage($usageRow)) ?></span>
                                                                    </span>
                                                                <?php endif; ?>
                                                            <?php endforeach; ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <span ><?= esc(lang('Finance.notAvailable')) ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <?php endif ?>
                                                <td  dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($line['invoice_price'] ?? $line['net_production_amount'] ?? null, $line['currency'] ?? null)) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
                <?php endif ?>

                <?php if (!empty($provider_payouts)): ?>
                <div id="provider-payouts" tabindex="-1" class="fr-panel">
                    <div class="fr-panel-heading">
                        <div >
                            <div >

                            </div>
                            <h2 ><?= esc($providerPayoutUi['sectionTitle']) ?></h2>
                        </div>
                        <span >
                            <?= (bool) array_filter($provider_payout_summary['currency_buckets'] ?? [], static fn(array $b): bool => ($b['provider_balance_due'] ?? 0) > 0) ? esc($providerPayoutUi['sectionStatusOpen']) : esc($providerPayoutUi['sectionStatusClear']) ?>
                        </span>
                    </div>
                    <div class="fr-panel-body">
                        <p ><?= esc(lang('Finance.providerVoidBalanceHelp')) ?></p>
                        <div class="fr-field-grid">
                            <div class="fr-provider-stat">
                                <p ><?= esc($providerPayoutUi['originalGross']) ?></p>
                                <p ><?= esc(\App\Services\ProviderCurrencySummary::format($provider_payout_summary, 'gross_amount')) ?></p>
                            </div>
                            <div class="fr-provider-stat">
                                <p ><?= esc($providerPayoutUi['doctorShare']) ?></p>
                                <p ><?= esc(\App\Services\ProviderCurrencySummary::format($provider_payout_summary, 'provider_share_amount')) ?></p>
                            </div>
                            <div class="fr-provider-stat">
                                <p ><?= esc($providerPayoutUi['paid']) ?></p>
                                <p ><?= esc(\App\Services\ProviderCurrencySummary::format($provider_payout_summary, 'provider_paid_amount')) ?></p>
                            </div>
                            <div class="fr-provider-stat">
                                <p ><?= esc($providerPayoutUi['left']) ?></p>
                                <p ><?= esc(\App\Services\ProviderCurrencySummary::format($provider_payout_summary, 'provider_balance_due')) ?></p>
                            </div>
                            <div class="fr-provider-stat">
                                <p ><?= esc($providerPayoutUi['clinicKeeps']) ?></p>
                                <p ><?= esc(\App\Services\ProviderCurrencySummary::format($provider_payout_summary, 'clinic_share_amount')) ?></p>
                            </div>
                        </div>

                        <div >
                            <?php foreach ($provider_payouts as $providerPayout): ?>
                                <?php
                                    $providerDisplayName = trim(($providerPayout['provider_first_name'] ?? '') . ' ' . ($providerPayout['provider_last_name'] ?? ''));
                                    if ($providerDisplayName === '') {
                                        $providerDisplayName = $providerPayout['provider_name_snapshot'] ?? lang('Finance.guestProvider');
                                    }
                                    $providerPayoutPayments = $providerPayoutPaymentHistory[(int) ($providerPayout['id'] ?? 0)] ?? [];
                                    $providerStatusKey = $providerPayout['status'] ?? 'unpaid';
                                    $providerStatusLabel = lang('Finance.' . $providerStatusKey);
                                    if ($providerStatusLabel === 'Finance.' . $providerStatusKey) {
                                        $providerStatusLabel = ucfirst($providerStatusKey);
                                    }
                                    $providerStatusClass = $providerStatusKey === 'paid'
                                        ? 'bg-emerald-100 text-emerald-700'
                                        : ($providerStatusKey === 'partial' ? 'bg-amber-100 text-amber-700' : 'bg-rose-100 text-rose-700');
                                    $providerTypeKey = (string) ($providerPayout['provider_type'] ?? 'guest');
                                    $providerTypeLabel = $providerTypeKey === 'user' ? lang('Finance.clinicUser') : lang('Finance.guestProvider');
                                    $providerUserId = (int) ($providerPayout['provider_user_id'] ?? 0);
                                ?>
                                <div class="fr-provider-record" id="provider-allocation-<?= (int) $providerPayout['id'] ?>" tabindex="-1">
                                    <div >
                                        <div>
                                            <div >
                                                <h3><bdi><?= esc($providerDisplayName) ?></bdi></h3>
                                                <span><?= esc(lang('Studio.reviewAllocation')) ?> <?= (int) $providerPayout['id'] ?></span>
                                                <span >
                                                    <?= esc($providerTypeLabel) ?>
                                                </span>
                                                <span >
                                                    <?= esc($providerStatusLabel) ?>
                                                </span>
                                            </div>
                                            <p >
                                                <?= esc($providerPayoutUi['rule']) ?>:
                                                <?= esc(lang('Finance.' . (($providerPayout['split_mode'] ?? '') === 'percent' ? 'percentage' : (($providerPayout['split_mode'] ?? '') === 'fixed' ? 'fixedAmount' : ($providerPayout['split_mode'] ?? 'percentage'))))) ?>
                                                <?= esc($providerPayout['split_value'] ?? 0) ?><?= ($providerPayout['split_mode'] ?? '') === 'percent' ? '%' : '' ?>
                                            </p>
                                            <?php if (!empty($providerPayout['notes'])): ?>
                                                <p ><?= esc($providerPayout['notes']) ?></p>
                                            <?php endif; ?>
                                            <?php if ($providerTypeKey === 'user' && $providerUserId > 0 && $v4Can('users', 'view')): ?>
                                                <a href="<?= esc(workflow_context_url('users/' . $providerUserId, $return_to ?? null)) ?>" >

                                                    <span><?= esc(lang('Finance.openProviderProfile')) ?></span>
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                        <div class="fr-field-grid">
                                            <div class="fr-provider-stat">
                                                <p ><?= esc($providerPayoutUi['doctorShare']) ?>
                                                    <?php if (!empty($providerPayout['earning_basis'])): ?>
                                                        · <?= esc(lang('Finance.'.$providerPayout['earning_basis'])) ?>
                                                    <?php endif ?>
                                                </p>
                                                <p ><?= esc(\App\Services\ProviderCurrencySummary::native($providerPayout['provider_share_amount'] ?? 0, $providerPayout['currency'] ?? null)) ?></p>
                                            </div>
                                            <div class="fr-provider-stat">
                                                <p ><?= esc($providerPayoutUi['paid']) ?></p>
                                                <p ><?= esc(\App\Services\ProviderCurrencySummary::native($providerPayout['provider_paid_amount'] ?? 0, $providerPayout['currency'] ?? null)) ?></p>
                                            </div>
                                            <div class="fr-provider-stat">
                                                <p ><?= esc($providerPayoutUi['left']) ?></p>
                                                <p ><?= esc(\App\Services\ProviderCurrencySummary::native(\App\Services\ProviderCurrencySummary::outstanding($providerPayout), $providerPayout['currency'] ?? null)) ?></p>
                                            </div>
                                        </div>
                                    </div>

                                    <?php if (($providerPayout['absorbed_amount'] ?? 0) > 0): ?>
                                        <p><?= esc(lang('Finance.absorbed', [$providerPayout['absorbed_amount'], $providerPayout['currency']])) ?></p>
                                    <?php endif ?>
                                    <?php if (!empty($providerPayout['reviewLink'])): ?>
                                        <a class="button secondary" href="<?= esc(site_url('finance/payouts').'#difference-'.(int)$providerPayout['id'],'attr') ?>">
                                            <?= esc($providerPayout['reviewLink']) ?>
                                        </a>
                                    <?php endif ?>
                                    <div class="fr-provider-history">
                                        <div >
                                            <div>
                                                <h4 ><?= esc($providerPayoutUi['history']) ?></h4>
                                                <p ><?= esc($providerPayoutUi['historyHelp']) ?></p>
                                            </div>
                                            <span >
                                                <?= count($providerPayoutPayments) ?>
                                            </span>
                                        </div>
                                        <?php if (!empty($providerPayoutPayments)): ?>
                                            <div >
                                                <table data-stack-records class="studio-grid fr-table" data-grid-widths="24,24,22,30">
                                                    <thead >
                                                        <tr >
                                                            <th ><?= esc($providerPayoutUi['historyDate']) ?></th>
                                                            <th ><?= esc($providerPayoutUi['historyMethod']) ?></th>
                                                            <th ><?= esc($providerPayoutUi['historyAmount']) ?></th>
                                                            <th ><?= esc($providerPayoutUi['historyNotes']) ?></th>
                                                        </tr>
                                                    </thead>
                                                    <tbody class="fr-lines">
                                                        <?php foreach ($providerPayoutPayments as $paymentRow): ?>
                                                            <tr >
                                                                <td ><?= !empty($paymentRow['paid_date']) ? esc(formatDate($paymentRow['paid_date'])) : '-' ?></td>
                                                                <td ><?= esc(lang('Finance.' . (!empty($paymentRow['commission_action']) ? 'difference_'.$paymentRow['commission_action'] : ($paymentRow['payment_method'] ?? '')))) ?>
                                                                    <?php if (($paymentRow['commission_action'] ?? '') === 'repayment'): ?> · <?= esc(lang('Finance.'.$paymentRow['payment_method'])) ?><?php endif ?>
                                                                </td>
                                                                <td ><?= esc(\App\Services\ProviderCurrencySummary::native($paymentRow['amount'] ?? 0, $providerPayout['currency'] ?? null)) ?></td>
                                                                <td ><?= !empty($paymentRow['notes']) ? esc($paymentRow['notes']) : '-' ?></td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        <?php else: ?>
                                            <div ><?= esc($providerPayoutUi['historyEmpty']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                    <?php if (($providerPayout['status'] ?? '') !== 'void' && floatval($providerPayout['provider_balance_due'] ?? 0) > 0 && $showProviderPayoutForms): ?>
                                        <?php $providerPayoutModalId = 'providerPayoutModal' . (int) $providerPayout['id']; ?>
                                        <div class="fr-provider-cta">
                                            <div >
                                                <p ><?= esc($providerPayoutUi['balanceReady']) ?></p>
                                                <p ><?= esc(\App\Services\ProviderCurrencySummary::native($providerPayout['provider_balance_due'] ?? 0, $providerPayout['currency'] ?? null)) ?></p>
                                            </div>
                                            <button type="button" id="record-provider-payment-<?= (int) $providerPayout['id'] ?>" data-finance-open="<?= esc($providerPayoutModalId) ?>" class="button secondary">
                                                <?php if ($isRtl): ?>
                                                    <span><?= esc($providerPayoutUi['action']) ?></span>
                                                <?php else: ?>
                                                    <span><?= esc($providerPayoutUi['action']) ?></span>
                                                <?php endif; ?>
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!empty($finance['notes'])): ?>
                <!-- Additional Notes -->
                <div class="fr-panel">
                    <h2 >
                        <?= lang('Finance.administrativeNotes') ?>
                    </h2>
                    <div class="fr-notes">
                        <?= nl2br(htmlspecialchars($finance['notes'])) ?>
                    </div>
                </div>
                <?php endif; ?>
</div><aside class="fr-side">
<?php if ($isInvoice): ?>
    <section class="fr-panel">
        <h2><?= esc(lang('Finance.actions')) ?></h2>
<?php else: ?>
    <section id="finance-settlement" class="fr-panel fr-settlement" tabindex="-1">
        <h2><?= esc($isExpense && !$expenseRows ? lang('Finance.inventoryNoncash') : $settlementCardTitle) ?></h2>
        <dl class="fr-position">
            <?php if ($receiptStatus && $receiptStatus['effective']): ?>
                <div><dt><?= esc(lang('Finance.originalAmount')) ?></dt><dd dir="ltr"><?= number_format((float) $totalAmount, 2) ?> <?= esc($documentUnit) ?></dd></div>
                <?php if (!$receiptStatus['unknown'] && $receiptStatus['void_base'] !== '0.00'): ?>
                    <div><dt><?= esc(lang('Finance.linkedVoid')) ?></dt><dd dir="ltr"><?= esc(ProviderCurrencySummary::native($receiptStatus['void_base'], $receiptStatus['currency'])) ?></dd></div>
                <?php endif ?>
                <?php if (!$receiptStatus['unknown'] && $receiptStatus['refund_base'] !== '0.00'): ?>
                    <div><dt><?= esc(lang('Finance.linkedRefund')) ?></dt><dd dir="ltr"><?= esc(ProviderCurrencySummary::native($receiptStatus['refund_base'], $receiptStatus['currency'])) ?></dd></div>
                <?php endif ?>
                <div><dt><?= esc(lang('ReceiptLink.netBacked')) ?></dt><dd dir="ltr"><?= esc($receiptStatus['unknown'] ? lang('Finance.historicalBalanceUnavailable') : ProviderCurrencySummary::native($receiptStatus['net_base'], $receiptStatus['currency'])) ?></dd></div>
            <?php else: ?>
                <div><dt><?= esc(lang('Finance.totalAmount')) ?></dt><dd dir="ltr"><?= number_format($totalAmount,2) ?> <?= esc($documentUnit) ?></dd></div>
                <?php if ($isExpense): ?>
                    <?php foreach ($expenseRows as $label => $value): ?>
                        <div><dt><?= esc(lang('Finance.' . $label)) ?></dt><dd dir="ltr"><?= esc($value) ?></dd></div>
                    <?php endforeach ?>
                <?php else: ?>
                    <div><dt><?= esc(lang('Finance.paidToDate')) ?></dt><dd dir="ltr"><?= number_format(!empty($receipt_panel['void']) ? 0 : $paidSoFar,2) ?> <?= esc($documentUnit) ?></dd></div>
                    <div><dt><?= esc(lang('Finance.balanceDue')) ?></dt><dd dir="ltr"><?= esc($dueText) ?></dd></div>
                <?php endif ?>
            <?php endif ?>
        </dl>
<?php endif ?>
<div class="fr-actions fr-actions--stack">
<?php if ($needsReconciliation): ?><p class="form-notice"><?= esc(lang('Finance.reconcileExpense')) ?></p><?php endif ?>
<?php $canEditDocument = $canEditEntry && !$missingLinkedMethod && (!$isExpense || empty($sourceReviewRequired)) && ($edit_mode ?? null) !== 'locked'
    && ($isInvoice || empty($receipt_panel['history'])); ?>
<?php if (in_array($finance['transaction_type'], ['refund', 'adjustment'], true)): ?>
    <p class="form-notice"><?= esc(lang($canEditDocument ? 'ReceiptLink.directHistoryLocked' : 'ReceiptLink.directHistoryHandoff')) ?></p>
<?php endif ?>
<?php $renderEntryAction($isInvoice ? 'refund' : 'payment'); ?>
<?php if ($canEditDocument): ?>
<?php $editActionLabel = $isInvoice ? lang('Finance.internalNote')
    : (($edit_mode ?? null) === 'details' ? lang('ReceiptLink.editDetailsOnly') : $ui['edit']); ?>
<a class="button secondary" href="<?= workflow_context_url('finance/'.$finance['id'].'/edit',$return_to??null) ?>"><?= esc($editActionLabel) ?></a>
<?php endif ?>
<?php if($isInvoice && empty($sourceReviewRequired) && config('InvoiceCorrections')->enabled===true): ?><a class="button secondary" href="<?= esc(site_url('finance/'.(int)$finance['id'].'/corrections'),'attr') ?>"><?= esc(lang('InvoiceCorrections.title')) ?></a><?php endif; ?>
<?php if (!empty($stock_receipt)): ?>
<a class="button secondary" href="<?= esc(site_url('inventory/' . (int) $stock_receipt['inventory_id'] . '?received=' . (int) $stock_receipt['id']), 'attr') ?>"><?= esc(lang('Finance.viewReceiptMovement')) ?></a>
<?php endif ?>
<?= view('components/clinical_print', ['printPath' => 'finance/' . (int) $finance['id'] . '/invoice']) ?></div></section>
                    <?php if (!$isInvoice && $patient): ?>
                    <div class="fr-panel">
                        <h2 >

                            <?= esc($ui['patient']) ?>
                        </h2>
                        <div class="fr-person">
                            <div class="fr-avatar">
                                <?= esc(ui_initials($patient['first_name'] ?? '', $patient['last_name'] ?? '', 'P')) ?>
                            </div>
                            <div >
                                <div >
                                    <?= esc(trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''))) ?>
                                </div>
                                <div ><?= lang('Finance.idLabel') ?>: <?= esc($patient['patient_id']) ?></div>
                            </div>
                        </div>
                        <div class="fr-actions">
                            <a href="<?= workflow_context_url('patient/' . $patient['id'], $return_to ?? null) ?>" class="button secondary">

                                <span><?= esc(lang('Finance.openPatientProfile')) ?></span>
                            </a>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($check_attachment) || !empty($finance_attachment)): ?>
                    <div class="fr-panel">
                        <h2 >

                            <?= $isRtl ? 'المرفقات' : 'Attachments' ?>
                        </h2>
                        <dl class="fr-documents">
                            <?php if (!empty($check_attachment)): ?>
                            <div class="fr-document">
                                <dt ><?= lang('Finance.checkScanLabel') ?></dt>
                                <div class="fr-actions">
                                    <a  href="<?= base_url('file/download/' . $check_attachment['id']) ?>" target="_blank" rel="noopener">
                                        <?= lang('Finance.download') ?>
                                    </a>
                                    <a  href="<?= base_url('file/download/' . $check_attachment['id']) ?>" target="_blank" rel="noopener">
                                        <?= lang('Finance.view') ?>
                                    </a>
                                </div>
                                <?php $isImage = !empty($check_attachment['mime_type']) && strpos($check_attachment['mime_type'], 'image/') === 0; ?>
                                <?php if ($isImage): ?>
                                    <div >
                                        <img loading="lazy" src="<?= base_url('file/download/' . $check_attachment['id']) ?>" alt="<?= esc(lang('Finance.checkScanPreview')) ?>" >
                                    </div>
                                <?php else: ?>
                                    <p ><?= lang('Finance.imagePreviewOnly') ?></p>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($finance_attachment)): ?>
                            <div class="fr-document">
                                <dt ><?= lang('Finance.attachmentLabel') ?></dt>
                                <div class="fr-actions">
                                    <a  href="<?= base_url('file/download/' . $finance_attachment['id']) ?>" target="_blank" rel="noopener">
                                        <?= lang('Finance.download') ?>
                                    </a>
                                    <a  href="<?= base_url('file/download/' . $finance_attachment['id']) ?>" target="_blank" rel="noopener">
                                        <?= lang('Finance.view') ?>
                                    </a>
                                    <span ><?= esc($finance_attachment['original_name'] ?? '') ?></span>
                                </div>
                                <?php $isFinanceAttachmentImage = !empty($finance_attachment['mime_type']) && strpos($finance_attachment['mime_type'], 'image/') === 0; ?>
                                <?php if ($isFinanceAttachmentImage): ?>
                                    <div >
                                        <img loading="lazy" src="<?= base_url('file/download/' . $finance_attachment['id']) ?>" alt="<?= esc(lang('Finance.attachmentPreview')) ?>" >
                                    </div>
                                <?php else: ?>
                                    <p ><?= lang('Finance.imagePreviewOnly') ?></p>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </dl>
                    </div>
                    <?php endif; ?>

                    <?php if ($examination && empty($receipt_panel['clinical_source_url'])): ?>
                    <div class="fr-panel">
                        <h2 >

                            <?= lang('Finance.clinicalLink') ?>
                        </h2>
                        <div >
                            <div >

                            </div>
                            <div >
                                <div >
                                    <?= formatDate($examination['examination_date']) ?>
                                </div>
                                <div >
                                    <?= lang('Finance.status') ?>: <?= ucfirst($examination['status']) ?>
                                </div>
                            </div>
                        </div>
                        <a href="<?= workflow_context_url('examination/' . $examination['id'], $return_to ?? null) ?>" class="button secondary">
                            <?= lang('Finance.viewClinicalRecord') ?>
                        </a>
                    </div>
                    <?php endif; ?>
</aside></div>        <?php if ($showSettlementSummary): ?>
        <div class="fr-panel">
            <div class="fr-panel-heading">
                <div >
                    <span ></span>
                    <div>
                        <h3 id="payment-history" tabindex="-1"<?= $reviewPayments ? ' autofocus' : '' ?>><?= esc($ui['history']) ?></h3>
                        <?php if ($reviewPayments && !empty($settlementReview)): ?>
                            <?php foreach ($settlementReview as $operation => $review): ?>
                            <p class="settlement-review" role="status">
                                <strong><?= esc(lang('Finance.' . $operation)) ?></strong>
                                <?= esc(lang('Finance.' . $review['message'])) ?>
                                <?php $reviewEntry = $entryRows[$review['receipt'] ?? 0] ?? null; ?>
                                <?php if ($reviewEntry): ?>
                                    <?php [$received, $booked, $showBooked] = $receiptAmounts($reviewEntry); ?>
                                    <span class="settlement-review-facts">
                                        <bdi dir="ltr"><?= esc($received) ?></bdi>
                                        <bdi><?= esc(FinanceDocumentSummary::method($reviewEntry['payment_method'] ?? null)) ?></bdi>
                                        <?php if ($showBooked): ?>
                                            <span><?= esc(lang('Finance.receiptBaseEquivalent')) ?> <bdi dir="ltr"><?= esc($booked) ?></bdi></span>
                                        <?php endif ?>
                                    </span>
                                    <a href="#receipt-<?= (int) $reviewEntry['id'] ?>"><?= esc(lang('Finance.paymentRecordReference')) ?> <bdi dir="ltr">#<?= (int) $reviewEntry['id'] ?></bdi></a>
                                <?php endif ?>
                            </p>
                            <?php endforeach ?>
                        <?php endif ?>
                        <?php if ($showFinanceForms): ?>
                        <div id="void-task">
                            <div class="finance-task-feedback" role="status" aria-live="polite" hidden>
                                <p></p>
                                <a class="button secondary" hidden href="<?= esc(workflow_context_url('finance/'.(int)$finance['id'].'?review=payments', $return_to ?? '').'#payment-history','attr') ?>"><?= esc(lang('Studio.financeCheckHistory')) ?></a>
                            </div>
                        </div>
                        <?php endif ?>
                    </div>
                </div>
            </div>
            <?php if ($correctable) include APPPATH.'Views/finance/partials/invoice_correction.php'; ?>
            <?php if ($selectedReceiptId > 0): ?>
                <div class="receipt-links">
                    <section class="rl-notice <?= $canReverseSelected ? 'rl-notice--status' : 'rl-notice--restricted' ?>"
                        id="selected-receipt-actions" aria-labelledby="selected-receipt-title" tabindex="-1">
                        <strong id="selected-receipt-title"><?= esc(lang('ReceiptLink.selectedReceipt')) ?> <bdi dir="ltr"><?= esc($finance['transaction_id']) ?></bdi></strong>
                        <?php if ($selectedReceipt): ?>
                            <?php if (($evidenceNotice ?? null) === 'evidenceSaved'): ?>
                                <p role="status"><?= esc(lang('ReceiptLink.evidenceSaved')) ?></p>
                            <?php endif ?>
                            <?php
                            [$received, $booked, $showBooked] = $receiptAmounts($selectedReceipt);
                            $remaining = $reversible[$selectedReceiptId]['amount'] ?? null;
                            ?>
                            <div class="fr-selected-facts">
                                <span><?= esc(lang('Finance.paymentRecordReference')) ?> <bdi dir="ltr">#<?= $selectedReceiptId ?></bdi></span>
                                <bdi dir="ltr"><?= esc(!empty($selectedReceipt['payment_date']) ? formatDate($selectedReceipt['payment_date']) : lang('Finance.unknown')) ?></bdi>
                                <span><?= esc(FinanceDocumentSummary::method($selectedReceipt['payment_method'] ?? null)) ?></span>
                                <span><?= esc(lang('Finance.originalAmount')) ?> <bdi dir="ltr"><?= esc($received) ?></bdi></span>
                                <?php if ($showBooked): ?>
                                    <span><?= esc(lang('Finance.receiptBaseEquivalent')) ?> <bdi dir="ltr"><?= esc($booked) ?></bdi></span>
                                <?php endif ?>
                                <?php if (is_numeric($remaining)): ?>
                                    <span><?= esc(lang('ReceiptLink.reversibleAmount')) ?> <bdi dir="ltr"><?= esc(ProviderCurrencySummary::native($remaining, $selectedReceipt['booked_unit'] ?? null)) ?></bdi></span>
                                <?php endif ?>
                            </div>
                        <?php endif ?>
                        <?php if ($canReverseSelected): ?>
                            <?php $paymentActions($selectedReceiptId); ?>
                            <p class="rl-meta">
                                <?php if (isset($voidable[$selectedReceiptId])): ?><?= esc(lang('ReceiptLink.enteredByMistakeHelp')) ?><?php else: ?><?= esc(lang('ReceiptLink.ownDayOnly')) ?><?php endif ?>
                                <?php if ($refundAvailable): ?>
                                    <?= esc(lang('ReceiptLink.returnMoneyToPatientHelp')) ?>
                                <?php endif ?>
                            </p>
                            <?php if (isset($voidable[$selectedReceiptId]) && !isset($correctable[$selectedReceiptId])): ?><p class="rl-meta"><?= esc(lang('ReceiptLink.replacementHelp')) ?></p><?php endif ?>
                        <?php elseif ($selectedVoid && !empty($corrected)): ?>
                            <p><?= esc(lang('Finance.correct_paymentRecordedNotice')) ?></p>
                            <?php if (isset($corrected['payment'])): ?>
                                <a class="button secondary" href="#receipt-<?= (int)$corrected['payment'] ?>"><?= esc(lang('Finance.paymentRecordReference')) ?> #<?= (int)$corrected['payment'] ?></a>
                            <?php elseif ($v4Can('patients', 'view')): ?>
                                <a class="button secondary" href="<?= esc(workflow_context_url('finance/'.$corrected['advance'], $return_to), 'attr') ?>"><?= esc(lang('Finance.openReceipt')) ?></a>
                            <?php endif ?>
                        <?php elseif ($selectedVoid): ?>
                            <p><strong><?= esc(lang('ReceiptLink.reasonPriorVoidEvent')) ?></strong> <?= esc(lang('ReceiptLink.voidDuplicate')) ?></p>
                            <p><?= esc(lang('ReceiptLink.voidDetails')) ?></p>
                            <p><?= esc(lang('ReceiptLink.voidPatient')) ?></p>
                            <p><?= esc(lang($canRecordPayment && $balanceDue > 0 ? 'ReceiptLink.voidInvoice' : 'ReceiptLink.voidHandoff')) ?></p>
                            <div class="rl-actions">
                                <?php if ($v4Can('patients', 'view')): ?>
                                    <a class="button secondary" href="<?= esc(site_url('patient'), 'attr') ?>"><?= esc(lang('ReceiptLink.findPatient')) ?></a>
                                <?php endif ?>
                                <a class="button secondary" href="#finance-settlement"><?= esc(lang('ReceiptLink.checkInvoiceBalance')) ?></a>
                            </div>
                        <?php else: ?>
                            <p><?= esc($reversalReason($reversal_issues[$selectedReceiptId] ?? 'reasonSelectedReceiptUnavailable')) ?></p>
                        <?php endif ?>
                    </section>
                </div>
            <?php endif ?>
            <?php if (!empty($payments)): ?>
            <div>
                <div >
                <?php
                            $historyWidths = [13, 8, 8, 10, 10, 11, 11];
                            if ($isInvoice) $historyWidths[] = 11;
                            $showVoidActions = ($showFinanceForms && !empty($can_reverse) && ($refundAvailable || !empty($voidable))) || !empty($reversal_issues);
                            $historyWidths[] = 20 - ($isInvoice ? 11 : 0) + ($showVoidActions ? 0 : 9);
                            if ($showVoidActions) $historyWidths[] = 9;
                        ?>
                        <table class="studio-grid fr-table" data-stack-records data-grid-widths="<?= implode(',', $historyWidths) ?>">
                    <thead >
                        <tr>
                            <th scope="col"><?= lang('Finance.date') ?></th>
                            <th scope="col"><?= esc($ui['type']) ?></th>
                            <th scope="col"><?= lang('Finance.method') ?></th>
                            <th scope="col"><?= esc(lang('Finance.liquidityAccount')) ?></th>
                            <th scope="col"><?= lang('Finance.recordedBy') ?></th>
                            <th scope="col"><?= esc($ui['enteredAmount']) ?></th>
                            <th scope="col"><?= esc($ui['baseAmount']) ?></th>
                            <?php if ($isInvoice): ?><th scope="col"><?= esc(lang('Finance.dueAfterEntry')) ?></th><?php endif ?>
                                    <th scope="col"><?= lang('Finance.notes') ?></th>
                            <?php if ($showVoidActions): ?>
                            <th scope="col"><?= lang('Finance.actions') ?></th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody class="fr-lines">
                            <?php foreach ($payments as $payment): ?>
                            <?php
                                $type = $payment['type'] ?? 'payment';
                                [$prefix, $typeLabel] = \App\Services\FinanceDocumentSummary::receipt($type, $isExpense);
                            ?>
                            <tr id="receipt-<?= (int) $payment['id'] ?>" tabindex="-1"<?= ($selectedReceiptId ?? 0) === (int) $payment['id'] ? ' data-selected-receipt="1" aria-current="true"' : '' ?>>
                                <td >
                                    <bdi><?= esc(!empty($payment['payment_date']) ? formatDate($payment['payment_date']) : lang('Finance.unknown')) ?></bdi>
                                    <?php if (($selectedReceiptId ?? 0) === (int) $payment['id']): ?>
                                        <small class="rl-history-badge"><?= esc(lang('ReceiptLink.selectedReceipt')) ?></small>
                                    <?php endif ?>
                                    <bdi dir="ltr">#<?= (int)$payment['id'] ?></bdi>
                                    <?php $receiptAction((int)$payment['id']); ?>
                                </td>
                                <td >
                                    <span >
                                        <?= esc(lang('Finance.' . $typeLabel)) ?>
                                    </span>
                                </td>
                                <td >
                                    <?= $type === 'adjustment' ? '—' : esc(lang('Finance.' . $payment['payment_method'])) ?>
                                </td>
                                <td>
                                    <span><?= $type === 'adjustment' ? '—' : esc($liquidity_account_options[$payment['liquidity_account'] ?? ''] ?? lang('Finance.unknown')) ?></span>
                                </td>
                                <td >
                                    <?php $paymentCreator = trim(($payment['creator_first_name'] ?? '') . ' ' . ($payment['creator_last_name'] ?? '')); ?>
                                    <?= $paymentCreator !== '' ? esc($paymentCreator) : lang('Finance.unknown') ?>
                                </td>
                                <td >
                                    <?php if (ProviderCurrencySummary::currency($payment['booked_unit'] ?? null) === 'UNKNOWN'): ?>
                                        <bdi dir="ltr"><?= esc($prefix . $receiptAmounts($payment)[0]) ?></bdi>
                                        <?= esc(lang('Finance.recordedRate')) ?> <bdi dir="ltr"><?= esc(\App\Services\FinanceWebMoney::historicalRate($payment['exchange_rate'] ?? null)) ?></bdi>
                                        <p><?= esc(lang('Finance.currencyEvidenceHelp')) ?></p>
                                        <?php if ($isInvoice && !empty($needsEvidence)): ?>
                                            <a class="button secondary" href="<?= esc(workflow_context_url(
                                                'finance/'.(int)$finance['id'].'?correct_receipt='.(int)$payment['id'],
                                                $return_to ?? null
                                            ).'#currency-review', 'attr') ?>"><?= esc(lang('ReceiptLink.reviewEvidence')) ?></a>
                                        <?php endif ?>
                                    <?php elseif (isset($payment['amount_original'])): ?>
                                    <bdi dir="ltr"><?= esc($prefix . \App\Services\ProviderCurrencySummary::native($payment['amount_original'], $payment['currency'] ?? null)) ?></bdi>
                                    <?php if (isset($payment['exchange_rate']) && (($payment['currency'] ?? null) !== ($payment['booked_unit'] ?? null) || (float) $payment['exchange_rate'] !== 1.0)): ?>
                                        <?= esc(lang('Finance.rateShort')) ?> <bdi dir="ltr"><?= esc(\App\Services\FinanceWebMoney::rate($payment['exchange_rate'])) ?></bdi>
                                    <?php endif ?>
                                    <?php else: ?>
                                        —
                                    <?php endif ?>
                                </td>
                                <td >
                                    <bdi dir="ltr"><?= esc($prefix . \App\Services\ProviderCurrencySummary::native($payment['amount'], $payment['booked_unit'] ?? null)) ?></bdi>
                                </td>
                                <?php if ($isInvoice): ?>
                                        <td>
                                            <?php if (isset($receipt_balances[$payment['id']])): ?>
                                                <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($receipt_balances[$payment['id']], $payment['booked_unit'] ?? null)) ?></bdi>
                                            <?php else: ?>
                                                <?= esc(lang('Finance.historicalBalanceUnavailable')) ?>
                                            <?php endif ?>
                                        </td>
                                        <?php endif ?>
                                        <td >
                                    <?php if (!empty($payment['notes'])): ?>
                                        <?= esc($payment['notes']) ?>
                                    <?php else: ?>
                                        <span >&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($showVoidActions): ?>
                                <td >
                                    <?php if ($showFinanceForms && !empty($can_reverse) && isset($reversible[$payment['id']]) && (int) $payment['id'] !== $selectedReceiptId): ?>
                                        <?php $paymentActions((int)$payment['id']); ?>
                                    <?php elseif (!empty($reversal_issues[$payment['id']])): ?>
                                        <small class="rl-meta"><?= esc($reversalReason($reversal_issues[$payment['id']])) ?></small>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                            </tr>
                            <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <?php else: ?>
                <p><?= esc(lang('Finance.settlementHistoryEmpty')) ?></p>
            <?php endif ?>
        </div>
        <?php endif; ?>
</div>
<?php if ($showFinanceForms): ?>
    <?php if ($canRecordPayment) include APPPATH.'Views/finance/partials/modal_paymentModal.php'; ?>

    <?php if ($isInvoice && $refundAvailable): ?>
    <?php include APPPATH.'Views/finance/partials/modal_refundModal.php'; ?>
    <?php endif; ?>
<?php endif; ?>

<?php if ($showProviderPayoutForms): ?>
    <?php foreach ($provider_payouts as $providerPayout): ?>
        <?php if (($providerPayout['status'] ?? '') === 'void' || floatval($providerPayout['provider_balance_due'] ?? 0) <= 0): ?>
            <?php continue; ?>
        <?php endif; ?>
        <?php
            $providerPayoutModalId = 'providerPayoutModal' . (int) $providerPayout['id'];
            $providerDisplayName = trim(($providerPayout['provider_first_name'] ?? '') . ' ' . ($providerPayout['provider_last_name'] ?? ''));
            if ($providerDisplayName === '') {
                $providerDisplayName = $providerPayout['provider_name_snapshot'] ?? lang('Finance.guestProvider');
            }
            $providerBalanceDue = max(0, (float) ($providerPayout['provider_balance_due'] ?? 0));
            $providerPayoutAmountValue = number_format($providerBalanceDue, 2, '.', '');
        ?>
        <?php include APPPATH.'Views/finance/partials/modal_provider_payment.php'; ?>
    <?php endforeach; ?>
<?php endif; ?>

<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php include APPPATH.'Views/components/clinic_dates.php'; ?>
<?php if($showFinanceForms||$showProviderPayoutForms): ?><?= view('components/studio_finance_task_assets') ?><?php endif; ?>
<script src="<?= base_url('assets/js/finance-calc.js') ?>?v=<?= esc(asset_version('assets/js/finance-calc.js')) ?>"></script>
<?php include APPPATH.'Views/finance/partials/record_runtime.php'; ?>
<?php if ($isExpense && $showFinanceForms): ?>
<script src="<?= base_url('assets/js/studio-finance-entry.js') ?>?v=<?= esc(asset_version('assets/js/studio-finance-entry.js')) ?>" defer></script>
<?php endif ?>
<?php if ($correctable): ?>
<script src="<?= base_url('assets/js/studio-invoice-correction.js') ?>?v=<?= asset_version('assets/js/studio-invoice-correction.js') ?>" defer></script>
<?php endif ?>
<?php if ($correctable || !empty($receipt_panel['can_replace'])): ?>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= asset_version('assets/js/studio-patient-picker.js') ?>" defer></script>
<?php endif ?>
<script src="<?= base_url('assets/js/studio-finance-controls.js') ?>?v=<?= esc(asset_version('assets/js/studio-finance-controls.js')) ?>" defer></script>
<?= $this->endSection() ?>
