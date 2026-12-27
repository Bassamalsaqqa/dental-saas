<?php

namespace App\Services;

use App\Services\InvoiceCorrectionMoney as Money;
use CodeIgniter\Database\BaseConnection;

/** A direct invoice receipt either stays on its invoice or becomes another patient's advance. */
final class InvoicePaymentCorrection
{
    public static function eligible(array $payment, mixed $reversible, string $unit): bool
    {
        return ($payment['type'] ?? '') === 'payment' && empty($payment['related_payment_id'])
            && in_array($payment['payment_method'] ?? '', ['cash','card','bank_transfer'], true)
            && ClinicSchedulingSettings::validDate($payment['payment_date'] ?? null)
            && ($payment['currency'] ?? '') === $unit && $unit !== 'UNKNOWN'
            && preg_match('/^1(?:\.0+)?$/D', (string) ($payment['exchange_rate'] ?? ''))
            && Money::nonNegative($payment['amount']) > 0
            && Money::cents($payment['amount']) === Money::cents($payment['amount_original'])
            && Money::cents($payment['amount']) === Money::cents($reversible);
    }

    public static function balances(array $position, int $original, int $applied): array
    {
        $after = InvoiceCorrectionPosition::calculate(
            $position['gross_cents'], $position['credits_cents'], $position['cash_net_cents'] - $original + $applied,
            $position['noncash_adjustments_cents'], $position['outgoing_allocations_cents'], $position['incoming_allocations_cents']
        );
        if ($after['patient_credit_cents'] > $position['patient_credit_cents'] || $after['noncash_surplus_cents'] > 0) {
            throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT');
        }
        return ['due_before'=>$position['outstanding'], 'due_after'=>$after['outstanding'],
            'credit_before'=>$position['patient_credit'], 'credit_after'=>$after['patient_credit']];
    }

    public static function review(BaseConnection $db, array $invoice, array $payment, array $void, string $unit,
        array $input, int $actor, string $today): array
    {
        $clinic = (int) $invoice['clinic_id'];
        $patient = (int) $invoice['patient_id'];
        if (!ReceiptAllocation::writesEnabled()) throw new FinanceSettlementConflict('RECEIPT_LINKS_DISABLED', 403);
        (new ReceiptAllocation($db))->requireWriteSchema();
        if (!$patient || !self::eligible($payment, $void['amount'], $unit) || $payment['payment_date'] > $today
            || !in_array($input['operation'] ?? null, ['replace','transfer'], true)
            || ($input['operation'] === 'replace' && !FinanceWebMoney::valid($input['new_amount'] ?? null))) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED');
        }
        $terms = ReceiptReplacement::terms($input);
        $destination = $terms['patient_id'] ?? $patient;
        $people = ReceiptReplacement::lockPatients($db, $clinic, $patient, $destination);
        $person = $people[$patient] ?? null;
        if (!$person || !empty($person['deleted_at'])) throw new FinanceSettlementConflict('RECEIPT_RESTRICTED');
        // Ownership and collection date belong to the payment, never the invoice.
        $source = [
            'clinic_id'=>$clinic, 'patient_id'=>$patient, 'created_by'=>$payment['created_by'],
            'total_amount'=>$payment['amount'], 'currency'=>$unit, 'exchange_rate'=>$payment['exchange_rate'],
            'paid_date'=>$payment['payment_date'], 'transaction_date'=>$payment['payment_date'],
            'payment_method'=>$payment['payment_method'], 'liquidity_account'=>$payment['liquidity_account'],
        ];
        $new = ReceiptReplacement::review($db, $source, $terms, $people[$destination] ?? [], $actor, $today);
        FinancePeriod::requireOpen($db, $clinic, $today, $payment['payment_date'], $new['date']);
        $position = (new InvoiceCorrectionService($db))->position($clinic, (int) $invoice['id'], true);
        $applied = $destination === $patient ? Money::cents($new['amount']) : 0;
        $preview = self::balances($position, Money::cents($payment['amount']), $applied) + [
            'source'=>[$person['patient_id'], $person['first_name'], $person['last_name']],
            'invoice'=>$invoice['transaction_id'], 'receipt'=>(int) $payment['id'], 'unit'=>$unit, 'today'=>$today,
            'amount'=>Money::decimal(Money::cents($payment['amount'])), 'date'=>$payment['payment_date'],
            'method'=>$payment['payment_method'], 'new'=>$new, 'reason'=>$void['notes'],
        ];
        return [$source, $preview];
    }

    public static function replacement(BaseConnection $db, int $clinic, int $invoice, int $payment): ?array
    {
        $events = $db->table('activity_logs')->select('metadata')->where([
            'clinic_id'=>$clinic, 'entity_type'=>'finance', 'entity_id'=>$invoice,
        ])->whereIn('action', ['payment','void'])->get()->getResultArray();
        foreach ($events as $event) {
            $data = json_decode($event['metadata'] ?? '', true);
            if (($data['original_id'] ?? null) !== $payment || empty($data['void_id'])) continue;
            if (!empty($data['advance_id'])) return ['advance'=>(int) $data['advance_id']];
            if (($data['receipt_id'] ?? null) !== $data['void_id']) return ['payment'=>(int) $data['receipt_id']];
        }
        return null;
    }

    public static function proof(array $preview, string $key, string $revision): string
    {
        return hash('sha256', json_encode([$preview, $key, $revision], JSON_THROW_ON_ERROR));
    }
}
