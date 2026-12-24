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

    protected $beforeInsert = ['setClinicId'];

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

    /** Preview from the scoped ledger. The writer rechecks both caps under lock. */
    public static function reversibleReceipts(array $entries, float $cash): array
    {
        if ($cash <= 0) {
            return [];
        }
        $originals = [];
        foreach ($entries as $entry) {
            if ($entry['type'] === 'payment') $originals[(int)$entry['id']] = (int)round($entry['amount'] * 100);
        }
        $adjustments = [];
        foreach ($entries as $entry) {
            if (in_array($entry['type'], ['refund', 'void'], true)) {
                if (!isset($originals[(int)($entry['related_payment_id'] ?? 0)])) return [];
                $id = (int) $entry['related_payment_id'];
                $adjustments[$id] = ($adjustments[$id] ?? 0) + (int) round($entry['amount'] * 100);
                if ($adjustments[$id] > $originals[$id]) return [];
            }
        }
        $receipts = [];
        foreach ($entries as $entry) {
            if ($entry['type'] !== 'payment') {
                continue;
            }
            $id = (int) $entry['id'];
            $amount = min($cash, self::receiptRemaining((float) $entry['amount'], ($adjustments[$id] ?? 0) / 100));
            if ($amount > 0) {
                $receipts[$id] = ['amount' => number_format($amount, 2, '.', ''), 'date' => $entry['payment_date']];
            }
        }
        return $receipts;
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
