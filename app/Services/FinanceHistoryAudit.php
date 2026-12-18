<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Extract accounting evidence from both versions of the finance update audit. */
final class FinanceHistoryAudit
{
    public const DOCUMENT_FIELDS = [
        'transaction_type', 'patient_id', 'supplier_id', 'counterparty_name', 'expense_category',
        'transaction_date', 'due_date', 'amount', 'total_amount', 'discount_amount', 'tax_amount',
        'amount_original', 'currency', 'exchange_rate', 'paid_date', 'amount_paid', 'payment_status',
        'created_at', 'updated_at', 'source_entity_type',
    ];

    private const RECEIVABLE_FIELDS = [
        'transaction_type', 'patient_id', 'transaction_date', 'due_date', 'amount', 'total_amount',
        'discount_amount', 'tax_amount', 'amount_original', 'currency', 'exchange_rate',
        'payment_status', 'amount_paid', 'balance_due', 'paid_date',
    ];

    /** Initial expense payments start with booked cash. The original amount is derived. */
    public static function initialExpense(array $payment, string $baseCurrency, array $document): array
    {
        $entered = (float) $payment['amount'];
        $rate = (float) $document['exchange_rate'];
        $original = $payment['amount_original'] ?? round($entered / $rate, 2);
        $reconverted = \App\Models\FinanceModel::convertedAmount($original, $rate);
        $differenceCents = (int) round($reconverted * 100) - (int) round($entered * 100);

        return ['initial_expense_payment' => [
            'entered_base_amount' => FinanceWebMoney::amount($entered),
            'base_currency' => $baseCurrency,
            'derived_original_amount' => FinanceWebMoney::amount($original),
            'original_currency' => $document['currency'],
            'exchange_rate' => number_format($rate, 6, '.', ''),
            'reconverted_base_amount' => FinanceWebMoney::amount($reconverted),
            'reconverted_minus_entered_base' => FinanceWebMoney::amount($differenceCents / 100),
        ]];
    }

    public static function value(string $alias, string $side, string $field): string
    {
        $json = "JSON_EXTRACT(IF(JSON_VALID({$alias}.metadata), {$alias}.metadata, NULL), '$.finance_{$side}.{$field}')";
        return "CASE WHEN JSON_TYPE({$json}) <> 'NULL' THEN JSON_UNQUOTE({$json}) END";
    }

    public static function hasSnapshot(string $alias, string $side): string
    {
        return '(' . self::value($alias, $side, 'transaction_type') . ' IS NOT NULL)';
    }

    public static function receivableChanged(string $alias): string
    {
        $changes = [];
        foreach (self::RECEIVABLE_FIELDS as $field) {
            $before = self::value($alias, 'before', $field);
            $after = self::value($alias, 'after', $field);
            $changes[] = "NOT (BINARY {$before} <=> BINARY {$after})";
        }
        return 'NOT ' . self::hasSnapshot($alias, 'before')
            . ' OR NOT ' . self::hasSnapshot($alias, 'after') . ' OR ' . implode(' OR ', $changes);
    }

    public static function creation(BaseConnection $db, int $clinicId, int $financeId): ?array
    {
        $rows = $db->table('activity_logs')->select('metadata, user_id')
            ->where('clinic_id', $clinicId)->where('entity_type', 'finance')
            ->where('action', 'create')->where('entity_id', $financeId)->limit(2)->get()->getResultArray();
        return count($rows) === 1 ? $rows[0] : null;
    }
}
