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
        private bool $invoiceCorrections = false
    ) {}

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
        $void = ($receipt['refund_base'] ?? '0.00') === '0.00' && (isset($receipt['allocated_base']) || $free !== 0);
        $replace = $void && $this->actor && ReceiptReplacement::permitted($row, $this->actor, $this->today, $this->manager);
        $allocated = isset($receipt['allocated_base']) && $receipt['allocated_base'] !== '0.00';
        return [
            'can_correct' => true,
            'operations' => array_keys(array_filter([
                'apply' => $free > 0 && $invoices,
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
        return ['can_correct_settlement' => $eligible && $reason === null, 'restriction_reason' => $reason];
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
