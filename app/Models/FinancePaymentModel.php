<?php

namespace App\Models;

class FinancePaymentModel extends TenantAwareModel
{
    protected $table = 'finance_payments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'finance_id',
        'amount',
        'currency',
        'amount_original',
        'exchange_rate',
        'type',
        'payment_method',
        'liquidity_account',
        'payment_date',
        'notes',
        'related_payment_id',
        'created_by',
        'created_at',
        'updated_at'
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $beforeInsert = ['setClinicId', 'checkPeriod'];

    protected function checkPeriod(array $event): array
    {
        $row = $event['data'];
        \App\Services\FinancePeriod::requireOpen($this->db, (int)$row['clinic_id'], $row['payment_date'] ?? null);
        return $event;
    }

    /** The three receipt fields were installed together. Partial schemas use the base amount. */
    public static function supportsExchangeFields(\CodeIgniter\Database\BaseConnection $db): bool
    {
        return $db->fieldExists('currency', 'finance_payments')
            && $db->fieldExists('amount_original', 'finance_payments')
            && $db->fieldExists('exchange_rate', 'finance_payments');
    }

    public function getSettlementEntries(int $clinicId, int $financeId): array
    {
        return $this->where('clinic_id', $clinicId)
            ->where('finance_id', $financeId)
            ->orderBy('payment_date', 'DESC')
            ->orderBy('id', 'DESC')
            ->findAll();
    }

    public function getPaymentsByInvoice($clinicId, $financeId)
    {
        return $this->getSettlementEntries((int) $clinicId, (int) $financeId);
    }

    public function getNetSettledAmount(int $clinicId, int $financeId): float
    {
        $row = $this->select("SUM(CASE WHEN type IN ('payment','adjustment') THEN amount WHEN type IN ('refund','void') THEN -amount ELSE 0 END) AS total_amount", false)
            ->where('clinic_id', $clinicId)
            ->where('finance_id', $financeId)
            ->get()
            ->getRow();

        return $row ? floatval($row->total_amount ?? 0) : 0.0;
    }

    public function getPaidTotalByInvoice($clinicId, $financeId)
    {
        return $this->getNetSettledAmount((int) $clinicId, (int) $financeId);
    }

    public function getNetCashPaidTotal(int $clinicId, int $financeId): float
    {
        $row = $this->select("SUM(CASE WHEN type = 'payment' THEN amount WHEN type IN ('refund','void') THEN -amount ELSE 0 END) AS total_amount", false)
            ->where('clinic_id', $clinicId)
            ->where('finance_id', $financeId)
            ->get()
            ->getRow();

        return $row ? max(0.0, floatval($row->total_amount ?? 0)) : 0.0;
    }

    public function hasSettlementEntries(int $clinicId, int $financeId): bool
    {
        return $this->where('clinic_id', $clinicId)
            ->where('finance_id', $financeId)
            ->countAllResults() > 0;
    }

    public static function receiptRemaining(float $paid, float $reversed): float
    {
        // Both inputs are posted two-decimal amounts. Subtract whole cents before comparing caps.
        return max(0, (int) round($paid * 100) - (int) round($reversed * 100)) / 100;
    }

    /**
     * Verify original receipt evidence before allowing void/refund without fabricating missing terms.
     * Advisory callers with projected booking evidence also verify the current clinic unit.
     */
    public static function reversalEvidenceIssue(
        array $payment,
        bool $requiresExchangeFields,
        array $allowedCurrencies = [],
        ?\App\Services\FinanceTreasuryService $treasury = null,
        string $bookedCurrency = '',
        ?bool $bookingCompatible = null
    ): ?string {
        if (($payment['type'] ?? '') !== 'payment') {
            return 'reasonNoncashAdjustment';
        }
        if ($bookingCompatible !== null) {
            if (\App\Services\ProviderCurrencySummary::currency($bookedCurrency) === 'UNKNOWN'
                || ($payment['booked_unit'] ?? null) !== $bookedCurrency) {
                return 'reasonCurrencyUnverified';
            }
            if (!$bookingCompatible) {
                return 'bookingConflict';
            }
        }
        $method = (string) ($payment['payment_method'] ?? '');
        $account = (string) ($payment['liquidity_account'] ?? '');
        $treasury ??= new \App\Services\FinanceTreasuryService();
        if ($method === '' || $account === '' || !$treasury->isCompatibleLiquidityAccount($method, 'in', $account, 'invoice')) {
            return 'reasonUnsupportedMethod';
        }
        if (!$requiresExchangeFields) {
            return null;
        }
        return self::exchangeEvidenceIssue($payment, $bookedCurrency, $allowedCurrencies);
    }

    public static function exchangeEvidenceIssue(array $payment, string $bookedCurrency, ?array $allowedCurrencies = null): ?string
    {
        $currency = $payment['currency'] ?? null;
        $normalized = \App\Services\ProviderCurrencySummary::currency(is_string($currency) ? $currency : null);
        if ($normalized === 'UNKNOWN' || ($allowedCurrencies && !in_array($normalized, $allowedCurrencies, true))) {
            return 'reasonCurrencyUnverified';
        }
        $original = $payment['amount_original'] ?? null;
        if (!\App\Services\FinanceWebMoney::valid($original) || (float) $original <= 0) {
            return 'reasonReversalEvidenceMissing';
        }
        $rate = $payment['exchange_rate'] ?? null;
        if (!is_numeric($rate) || !is_finite((float) $rate) || (float) $rate <= 0) {
            return 'reasonReversalEvidenceMissing';
        }
        $bookedAmount = $payment['amount'] ?? null;
        if (!is_numeric($bookedAmount) || !is_finite((float) $bookedAmount) || (float) $bookedAmount <= 0) {
            return 'reasonReversalEvidenceMissing';
        }
        $origFloat = (float) $original;
        $rateFloat = (float) $rate;
        $bookedFloat = (float) $bookedAmount;
        $effectiveBooked = $bookedCurrency !== ''
            ? \App\Services\ProviderCurrencySummary::currency($bookedCurrency)
            : 'UNKNOWN';
        if ($effectiveBooked !== 'UNKNOWN' && $normalized === $effectiveBooked) {
            if ($rateFloat !== 1.0 || (int) round($origFloat * 100) !== (int) round($bookedFloat * 100)) {
                return 'reasonReversalEvidenceMissing';
            }
        } elseif (!\App\Services\FinanceSettlementService::withinRoundingTolerance($origFloat, $rateFloat, $bookedFloat)) {
            return 'reasonReversalEvidenceMissing';
        }
        return null;
    }

    /** Preview from the scoped ledger. The writer rechecks both caps under lock. */
    public static function reversibleReceipts(array $entries, float $cash): array
    {
        if ($cash <= 0) {
            return [];
        }
        return self::receiptReversalPreview($entries, $cash)['reversible'];
    }

    /**
     * Only a reconciled receipt can explain a completed void. The invoice cash cap limits
     * further actions, but cannot establish how much was reversed on a particular receipt.
     *
     * @return array{reversible: array, fully_voided: array<int, true>}
     */
    public static function receiptReversalPreview(array $entries, float $cash): array
    {
        $unverified = ['reversible' => [], 'fully_voided' => []];
        $originals = [];
        foreach ($entries as $entry) {
            if ($entry['type'] === 'payment') $originals[(int)$entry['id']] = (int)round($entry['amount'] * 100);
        }
        $adjustments = $voids = [];
        foreach ($entries as $entry) {
            if (in_array($entry['type'], ['refund', 'void'], true)) {
                $id = (int) ($entry['related_payment_id'] ?? 0);
                if (!isset($originals[$id])) return $unverified;
                $cents = (int) round($entry['amount'] * 100);
                $adjustments[$id] = ($adjustments[$id] ?? 0) + $cents;
                if ($adjustments[$id] > $originals[$id]) return $unverified;
                if ($entry['type'] === 'void' && $cents > 0) $voids[$id] = true;
            }
        }
        $receipts = $fullyVoided = [];
        foreach ($entries as $entry) {
            if ($entry['type'] !== 'payment') {
                continue;
            }
            $id = (int) $entry['id'];
            if (isset($voids[$id]) && $adjustments[$id] === $originals[$id]) {
                $fullyVoided[$id] = true;
            }
            $amount = min($cash, self::receiptRemaining((float) $entry['amount'], ($adjustments[$id] ?? 0) / 100));
            if ($amount > 0) {
                $receipts[$id] = ['amount' => number_format($amount, 2, '.', ''), 'date' => $entry['payment_date']];
            }
        }
        return ['reversible' => $receipts, 'fully_voided' => $fullyVoided];
    }

    public function getRelatedAdjustmentsTotal(int $clinicId, int $paymentId): float
    {
        $row = $this->selectSum('amount', 'total_amount')
            ->where('clinic_id', $clinicId)
            ->where('related_payment_id', $paymentId)
            ->whereIn('type', ['refund', 'void'])
            ->get()
            ->getRow();

        return $row ? floatval($row->total_amount ?? 0) : 0.0;
    }
}
