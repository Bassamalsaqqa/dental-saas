<?php

namespace App\Services;

/** Read-side guidance only. The write services recheck permissions and evidence under lock. */
final class PatientLedgerActions
{
    public function __construct(
        private bool $canEdit,
        private bool $writesEnabled,
        private bool $sessionRestricted,
        private bool $invoiceRestricted,
        private int $actor = 0,
        private string $today = '',
        private bool $manager = false,
        private bool $invoiceCorrections = false,
        private bool $canCreate = false
    ) {}

    public static function balanceLabel(int $net): string
    {
        return lang($net === 0 ? 'Finance.noNetBalance' : ($net < 0 ? 'Finance.patientHasCredit' : 'Finance.patientOwes'));
    }

    public static function label(?string $value, string $fallback = 'UI.patientNa'): string
    {
        $value = trim((string)$value);
        if ($value === '') return lang($fallback);
        $key = 'Finance.' . ($value === 'bank_transfer' ? 'bankTransfer' : $value);
        $label = lang($key);
        return $label === $key ? ucfirst(str_replace('_', ' ', $value)) : $label;
    }

    /** Keep only reconciled cancellations out of ordinary rows. Never change the balances or the underlying history. */
    private static function cancelledReceipts(array $parent, array $invoice, array $entries, ?array $projection): array
    {
        $unit = $parent['booked_currency'] ?? null;
        if (ProviderCurrencySummary::currency($unit) === 'UNKNOWN') return [];
        foreach ($entries as $entry) {
            try {
                if (($entry['booked_unit'] ?? null) !== $unit || InvoiceCorrectionMoney::cents($entry['amount'] ?? null) <= 0) return [];
            } catch (\DomainException) {
                return [];
            }
        }
        if (($parent['transaction_type'] ?? '') === 'payment') {
            return empty($parent['standalone_receipt_ambiguous']) && !empty($projection['effective'])
                && !$projection['unknown'] && $projection['key'] === 'void' && count($entries) === 1
                && $entries[0]['type'] === 'void' && InvoiceCorrectionMoney::cents($entries[0]['amount']) === InvoiceCorrectionMoney::cents($projection['void_base'])
                ? [0=>true] : [];
        }
        if (!isset($invoice['due'])) return [];
        $voided = \App\Models\FinancePaymentModel::receiptReversalPreview($entries, 0)['fully_voided'];
        // A refund followed by a partial cancellation must still explain the returned cash.
        foreach ($entries as $entry) {
            if ($entry['type'] === 'refund') unset($voided[(int)($entry['related_payment_id'] ?? 0)]);
        }
        return $voided;
    }

    public function rows(array $documents, array $settlements, array $account, array $restrictions,
        array $eligible, array $sources, array $payouts): array
    {
        $rows = $history = $byDocument = $hasVoid = [];
        foreach ($settlements as $payment) {
            $byDocument[$payment['finance_id']][] = $payment;
            if ($payment['type'] === 'void') $hasVoid[$payment['finance_id']] = true;
        }
        foreach ($documents as $document) {
            $id = (int)$document['id'];
            $type = strtolower($document['transaction_type'] ?? 'invoice');
            $invoice = $account['invoices'][$id] ?? [];
            $status = strtolower($invoice['status'] ?? $document['payment_status'] ?? '');
            $amount = $invoice['charge'] ?? $document['total_amount'] ?? (($document['amount'] ?? 0)
                - ($document['discount_amount'] ?? 0) + ($document['tax_amount'] ?? 0));
            $direct = $type === 'payment';
            $projection = $direct ? StandaloneReceiptProjection::status($document, $document['booked_currency'] ?? null) : null;
            $entries = $byDocument[$id] ?? [];
            $voided = isset($hasVoid[$id]) ? self::cancelledReceipts($document, $invoice, $entries, $projection) : [];
            if (($projection['key'] ?? '') === 'void' && !isset($voided[0])) {
                $projection = ['effective'=>true, 'unknown'=>true, 'key'=>'unknown',
                    'label_key'=>'Finance.historicalBalanceUnavailable'];
            }
            $base = [
                'finance_id'=>$id, 'reference'=>$document['transaction_id'] ?? lang('Finance.unknown'),
                'clinical_sources'=>$sources[$id] ?? [], 'provider_payouts'=>$payouts[$id] ?? [],
            ];
            $date = MoneyTrailService::ledgerDate($document);
            $reviewSource = !empty($document['entered_in_error']) || array_filter(array_column($base['clinical_sources'], 'entered_in_error'));
            $service = $document['service_type'] ?? '';
            $row = $base + [
                'row_kind'=>'finance', 'row_id'=>'finance-'.$id, 'payment_id'=>0,
                'collection_date'=>$direct ? ($document['paid_date'] ?? null) : null,
                'posting_date'=>$direct ? ($document['transaction_date'] ?? null) : null,
                'record_label'=>self::label($type, 'UI.patientUnknown'),
                'record_note'=>$reviewSource ? lang('Finance.sourceReviewRequired') : implode(' - ', array_filter([trim($document['description'] ?? ''),
                    $service && $service !== 'other' ? self::label($service) : ''])),
                'amount'=>(float)$amount * (in_array($type, ['refund','expense'], true) ? -1 : 1),
                'booked_unit'=>$document['booked_currency'] ?? null,
                'method_label'=>self::label($document['settlement_method'] ?? $document['payment_method'] ?? null),
                'status_label'=>!empty($projection['effective']) ? lang($projection['label_key']) : self::label($status),
                'receipt_status'=>!empty($projection['effective']) ? $projection : null,
            ] + self::date($date);
            if (isset($voided[0])) {
                $history[] = $row;
                continue;
            }
            $rows[] = $row + $this->document($document, $status, $projection, $restrictions[$id] ?? null,
                $account['receipt_credits'][$id] ?? null, $direct ? ($account['allocation_targets'] ?? []) : $eligible);
            foreach ($entries as $payment) {
                $kind = $payment['type'];
                $paymentId = (int)$payment['id'];
                if ($kind === 'void' && isset($voided[$payment['related_payment_id'] ?? 0])) continue;
                [, $label] = FinanceDocumentSummary::receipt($kind, false);
                $by = trim(($payment['creator_first_name'] ?? '').' '.($payment['creator_last_name'] ?? ''));
                $entry = $base + [
                    'row_kind'=>'settlement', 'parent_type'=>$type, 'row_id'=>'settlement-'.$paymentId, 'payment_id'=>$paymentId,
                    'record_label'=>lang('Finance.'.$label), 'record_note'=>implode(' - ', array_filter([$reviewSource ? '' : trim($payment['notes'] ?? ''), $by])),
                    'amount'=>max(0, (float)($payment['amount'] ?? 0)) * (in_array($kind, ['refund','void'], true) ? -1 : 1),
                    'booked_unit'=>$payment['booked_unit'] ?? null,
                    'method_label'=>$kind === 'adjustment' ? '—' : self::label($payment['payment_method'] ?? null),
                    'status_label'=>lang('Finance.'.$label),
                ] + self::date($payment['payment_date'] ?? null);
                if ($kind === 'payment' && isset($voided[$paymentId])) $history[] = ['status_label'=>lang('Finance.receiptVoided')] + $entry;
                else $rows[] = $entry + $this->settlement($payment, $document, $invoice);
            }
        }
        $latest = static fn($a, $b) => ($b['timestamp'] <=> $a['timestamp']) ?: strcmp($b['row_id'], $a['row_id']);
        usort($rows, $latest);
        usort($history, $latest);
        return [$rows, $history];
    }

    private static function date(?string $date): array
    {
        return ['document_date'=>$date, 'document_date_iso'=>substr((string)$date, 0, 10),
            'timestamp'=>$date ? (strtotime($date) ?: 0) : 0];
    }

    public function canAllocate(): bool
    {
        return $this->canEdit && $this->writesEnabled && !$this->sessionRestricted;
    }

    public function document(array $row, string $status, ?array $projection, ?string $restriction, ?int $free, array $invoices): array
    {
        $type = strtolower((string) ($row['transaction_type'] ?? 'invoice'));
        if ($type !== 'payment') {
            $reason = $type === 'invoice' ? match ($status) {
                'unknown' => 'invoiceBalanceUnavailableReason',
                'cancelled' => 'reasonCancelled',
                default => null,
            } : null;
            return [
                'can_review_invoice' => $type === 'invoice' && !$reason && $this->canEdit
                    && $this->invoiceCorrections && !$this->invoiceRestricted && !$this->sessionRestricted,
                'can_pay' => $type === 'invoice' && !$reason && $this->canEdit && isset($invoices[$row['id'] ?? 0]),
                'restriction_reason' => $reason ? lang('ReceiptLink.' . $reason) : null,
            ];
        }

        $reason = $restriction !== null
            ? ReceiptAllocation::restrictionReasonKey($restriction, $row)
            : ReceiptAllocation::ledgerPaymentRestriction($row, $projection, true, $this->canEdit, $this->writesEnabled, $this->sessionRestricted);
        if ($reason !== null || $restriction !== null) {
            return ['restriction_reason' => lang('ReceiptLink.' . ($reason ?? 'restricted'))];
        }

        $receipt = $row['standalone_receipt'] ?? [];
        $allocated = isset($receipt['allocated_base']) && $receipt['allocated_base'] !== '0.00';
        $void = ($receipt['refund_base'] ?? '0.00') === '0.00' && ($free > 0 || ($free === 0 && $allocated));
        $void = $void && $this->actor && ReceiptReplacement::permitted($row, $this->actor, $this->today, $this->manager);
        $replace = $void && $this->canCreate;
        return [
            'can_correct' => true,
            'operations' => array_keys(array_filter([
                'apply' => $free > 0 && $invoices,
                'move' => $allocated && StandaloneReceiptProjection::canMove($receipt['allocated_invoices'] ?? [], $invoices),
                'release' => $allocated,
                'refund' => $free > 0 || $allocated,
                'replace' => $replace,
                'transfer' => $replace,
                'void' => $void,
            ])),
        ];
    }

    public function settlement(array $settlement, array $parent, array $invoice): array
    {
        $type = strtolower((string) ($settlement['type'] ?? 'payment'));
        $paymentId = (int) ($settlement['id'] ?? 0);
        $eligible = $type === 'payment' && $paymentId > 0
            && strtolower((string) ($parent['transaction_type'] ?? $settlement['transaction_type'] ?? '')) === 'invoice';
        $reason = match ($type) {
            'adjustment' => lang('ReceiptLink.reasonNoncashAdjustment'),
            'refund' => lang('ReceiptLink.reasonPriorRefundEvent'),
            'void' => lang('ReceiptLink.reasonPriorVoidEvent'),
            default => $eligible ? $this->settlementRestriction($settlement, $parent, $invoice, $paymentId) : null,
        };
        return [
            'can_correct_settlement' => $eligible && $reason === null,
            'can_void_settlement' => $eligible && $reason === null
                && ($this->manager || ReceiptReplacement::ownsPaymentToday($settlement, $this->actor, $this->today)),
            'restriction_reason' => $reason,
        ];
    }

    private function settlementRestriction(array $settlement, array $parent, array $invoice, int $paymentId): ?string
    {
        $parentStatus = strtolower((string) ($invoice['status'] ?? $parent['payment_status'] ?? ''));
        $parentBookedUnit = (string) ($parent['booked_currency'] ?? '');
        if (!$this->canEdit) {
            return lang('ReceiptLink.reasonViewOnly');
        }
        if ($this->invoiceRestricted) {
            return lang('ReceiptLink.reasonSessionRestricted');
        }
        if ($parentStatus === 'unknown') {
            return lang('ReceiptLink.invoiceBalanceUnavailableReason');
        }
        if ($parentStatus === 'cancelled') {
            return lang('ReceiptLink.reasonCancelled');
        }
        if (\App\Services\ProviderCurrencySummary::currency($settlement['booked_unit'] ?? null) === 'UNKNOWN'
            || ($parentBookedUnit !== '' && \App\Services\ProviderCurrencySummary::currency($parentBookedUnit) !== \App\Services\ProviderCurrencySummary::currency($settlement['booked_unit'] ?? null))) {
            return lang('ReceiptLink.reasonCurrencyUnverified');
        }
        if (empty($invoice['booking_compatible'])) {
            return lang('Finance.bookingConflict');
        }
        if (($evidenceIssue = \App\Models\FinancePaymentModel::reversalEvidenceIssue(
            $settlement,
            array_key_exists('currency', $settlement) && array_key_exists('amount_original', $settlement) && array_key_exists('exchange_rate', $settlement),
            \App\Services\FinanceTransferService::SUPPORTED_CURRENCIES,
            null,
            $parentBookedUnit
        )) !== null) {
            return lang('ReceiptLink.' . $evidenceIssue);
        }
        return isset($invoice['reversible'][$paymentId]) ? null : lang('ReceiptLink.reasonAlreadyReversedOrUnavailable');
    }
}
