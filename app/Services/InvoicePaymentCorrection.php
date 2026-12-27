<?php

namespace App\Services;

use App\Services\InvoiceCorrectionMoney as Money;
use CodeIgniter\Database\BaseConnection;

/** A direct invoice receipt either stays on its invoice or becomes another patient's advance. */
final class InvoicePaymentCorrection
{
    public static function eligible(array $payment, mixed $reversible, string $unit): bool
    {
        return isset($payment['amount'], $payment['amount_original']) && ($payment['type'] ?? '') === 'payment' && empty($payment['related_payment_id'])
            && in_array($payment['payment_method'] ?? '', ['cash','card','bank_transfer'], true)
            && ClinicSchedulingSettings::validDate($payment['payment_date'] ?? null)
            && ($payment['currency'] ?? '') === $unit && $unit !== 'UNKNOWN'
            && preg_match('/^1(?:\.0+)?$/D', (string) ($payment['exchange_rate'] ?? ''))
            && Money::nonNegative($payment['amount']) > 0
            && Money::cents($payment['amount']) === Money::cents($payment['amount_original'])
            && Money::cents($payment['amount']) === Money::cents($reversible);
    }

    public static function balances(array $position, int $original, int $applied, array $payouts = [], ?string $unit = null): array
    {
        // Check capacity before adding the replacement to other payments. Even a valid
        // individual amount can overflow the supported settlement range.
        $maximum = min(Money::MAX_CENTS, $original + $position['outstanding_cents'],
            Money::MAX_CENTS - $position['cash_net_cents'] - $position['noncash_adjustments_cents'] + $original);
        if ($applied > $maximum) {
            if ($position['noncash_surplus_cents'] > 0) {
                throw new FinanceSettlementConflict('RECEIPT_NONCASH_SURPLUS');
            }
            throw new FinanceSettlementConflict('RECEIPT_DUE_EXCEEDED', replacementMaximum:
                $unit === null ? null : Money::decimal($maximum) . ' ' . $unit);
        }
        $after = InvoiceCorrectionPosition::calculate(
            $position['gross_cents'], $position['credits_cents'], $position['cash_net_cents'] - $original + $applied,
            $position['noncash_adjustments_cents'], $position['outgoing_allocations_cents'], $position['incoming_allocations_cents']
        );
        if ($after['noncash_surplus_cents'] > 0) {
            throw new FinanceSettlementConflict('RECEIPT_NONCASH_SURPLUS');
        }
        if ($after['patient_credit_cents'] > $position['patient_credit_cents']) {
            throw new FinanceSettlementConflict('RECEIPT_DUE_EXCEEDED');
        }
        $impact = [];
        foreach ($payouts as $row) {
            $change = ProviderEarnings::projection($row, $after);
            if (!$change || Money::cents($row['provider_share_amount']) === Money::cents($change['revised_share'])) continue;
            $impact[] = $change + [
                'name'=>$row['provider_name_snapshot'] ?? '', 'currency'=>$row['currency'],
                'earned'=>Money::decimal(Money::nonNegative($row['provider_share_amount'])),
                'paid'=>Money::decimal(Money::nonNegative($row['provider_paid_amount'])),
            ];
        }
        return ['earnings'=>$impact, 'due_before'=>$position['outstanding'], 'due_after'=>$after['outstanding'],
            'credit_before'=>$position['patient_credit'], 'credit_after'=>$after['patient_credit']];
    }

    public static function review(BaseConnection $db, array $invoice, array $payment, array $void, string $unit,
        array $input, int $actor, string $today, array $payouts): array
    {
        $clinic = (int) $invoice['clinic_id'];
        $patient = (int) $invoice['patient_id'];
        if (!ReceiptAllocation::writesEnabled()) throw new FinanceSettlementConflict('RECEIPT_LINKS_DISABLED', 403);
        (new ReceiptAllocation($db))->requireWriteSchema();
        if (!$patient || !self::eligible($payment, $void['amount'], $unit) || $payment['payment_date'] > $today
            || !in_array($input['operation'] ?? null, ['replace','transfer'], true)) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED');
        }
        if ($input['operation'] === 'replace' && !FinanceWebMoney::valid($input['new_amount'] ?? null)) {
            throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT');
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
        $access = new PermissionService($db);
        $visible = $access->maySeeTeamEarnings($actor) && $access->maySeeTeamEarnings($actor, 'edit');
        $collectors = ReceiptReplacement::collectors($db, $clinic, [(int)$invoice['id']], true);
        $preview = self::balances($position, Money::cents($payment['amount']), $applied,
            $payouts && (new ProviderEarnings($db))->enabled() ? $payouts : [], $unit) + [
            'collection_operator'=>$collectors[$invoice['id']][$payment['id']] ?? (int)$payment['created_by'],
            'show_earnings'=>$visible,
            'source'=>[$person['patient_id'], $person['first_name'], $person['last_name']],
            'invoice'=>$invoice['transaction_id'], 'receipt'=>(int) $payment['id'], 'unit'=>$unit, 'today'=>$today,
            'amount'=>Money::decimal(Money::cents($payment['amount'])), 'date'=>$payment['payment_date'],
            'method'=>$payment['payment_method'], 'new'=>$new, 'reason'=>$void['notes'],
        ];
        return [$source, $preview];
    }

    /** Only expose authorized figures after binding the complete projection to the confirmation. */
    public static function visibleReview(array $preview): array
    {
        if (!$preview['show_earnings']) {
            unset($preview['earnings']);
        } else {
            foreach ($preview['earnings'] as &$change) {
                if (Money::cents($change['overpayment']) > 0) {
                    $change['warning'] = ProviderDifference::label($change['overpayment'], $change['currency']);
                }
            }
        }
        unset($preview['show_earnings'], $preview['collection_operator']);
        return $preview;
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
