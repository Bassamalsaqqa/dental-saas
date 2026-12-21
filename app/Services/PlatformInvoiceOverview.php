<?php

namespace App\Services;

/** One status-based invoice projection for a clinic or for any filtered platform list. */
final class PlatformInvoiceOverview
{
    /** Platform invoices and their payments use DECIMAL(14,2). Never parse a float or round input. */
    public static function cents(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) return null;
        if (!preg_match('/^(-?)([0-9]{1,12})(?:\.([0-9]{1,2}))?$/D', (string) $value, $parts)) return null;
        $amount = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');
        return $parts[1] === '-' ? -$amount : $amount;
    }

    /** Older documents may have a fractional quantity. Show its original line, never recalculate the invoice. */
    public static function lineAmount(mixed $quantity, ?int $unitPrice): ?int
    {
        if ($unitPrice === null || !is_numeric($quantity)
            || !preg_match('/^(-?)([0-9]{1,15})(?:\.([0-9]{1,15}))?$/D', (string) $quantity, $match)) return null;
        $fraction = rtrim($match[3] ?? '', '0');
        $digits = (int) ltrim($match[2], '0');
        $whole = $digits * $unitPrice;
        if (!is_int($whole)) return null;
        $part = 0;
        if ($fraction !== '') {
            // Fold from the least significant decimal digit so even a long fraction cannot overflow.
            $carry = 0;
            for ($index = strlen($fraction) - 1; $index >= 0; --$index) {
                $value = (int) $fraction[$index] * abs($unitPrice) + $carry;
                $carry = intdiv($value, 10);
            }
            $part = ($carry + ($value % 10 >= 5 ? 1 : 0)) * ($unitPrice <=> 0);
        }
        $amount = ($whole + $part) * ($match[1] === '-' ? -1 : 1);
        return is_int($amount) ? $amount : null;
    }

    /** The current version includes the payment rows, even when the invoice timestamp has not changed. */
    public static function revision(array $invoice, array $payments, int $actor): string
    {
        $facts = static function (array $row): array {
            ksort($row);
            return array_map(static fn($value) => $value === null ? null : (string) $value, $row);
        };
        $evidence = [];
        foreach ($payments as $payment) $evidence[(int) $payment['id']] = $facts($payment);
        ksort($evidence);
        return hash('sha256', serialize(['platform-invoice', $actor, $facts($invoice), $evidence]));
    }

    /** Use the same status and balance rules for grouped lists, invoice detail and locked posting. */
    public static function position(array $invoice, ?array $payments = null): array
    {
        $total = self::cents($invoice['total_amount'] ?? null);
        $unit = ProviderCurrencySummary::currency($invoice['currency'] ?? null);
        $status = $invoice['status'] ?? '';
        $cancelled = in_array($status, ['void','cancelled'], true);
        $open = in_array($status, ['sent','overdue','draft'], true);
        if ($payments === null) {
            $count = (int) ($invoice['payment_count'] ?? 0);
            $paid = self::cents($invoice['payment_total'] ?? '0');
            $uncertain = !empty($invoice['payment_issues']);
        } else {
            $count = count($payments);
            $paid = 0;
            $uncertain = false;
            foreach ($payments as $payment) {
                if (($payment['status'] ?? '') === 'failed') continue;
                $amount = self::cents($payment['amount'] ?? null);
                if (($payment['status'] ?? '') !== 'completed' || $amount === null || $amount <= 0) {
                    $uncertain = true;
                } elseif ($paid !== null) {
                    $paid = $paid + $amount > 99999999999999 ? null : $paid + $amount;
                }
            }
        }

        // A historical paid row may predate payment tracking. Never reopen it or invent its balance.
        $review = $uncertain || $total === null || $paid === null || $paid > $total
            || ($status === 'paid' && $total !== $paid)
            || ($open && (!empty($invoice['paid_at']) || ($paid > 0 && $total === $paid)))
            || ($cancelled && $paid > 0) || (!$cancelled && !$open && $status !== 'paid');
        $due = $review || $cancelled || $unit === 'UNKNOWN' ? null : $total - $paid;
        $payable = $open && $due !== null && $due > 0;
        $partial = $payable && $paid > 0;
        $deletable = !$count && ($cancelled || $status === 'draft') && empty($invoice['paid_at']);
        return compact('total','unit','paid','due','payable','partial','deletable','review');
    }

    /** Paid invoices belong to their issue month. Non-paid status includes drafts, voids and cancellations. */
    public static function summarize(array $invoices, string $month, ?int $take = null): array
    {
        $rows = [];
        $stats = ['by_currency'=>[], 'unknown_currency'=>0, 'overdue'=>0, 'remaining'=>[], 'review'=>0];
        foreach ($invoices as $invoice) {
            $position = self::position($invoice);
            $unit = $position['unit'];
            $status = $invoice['status'] ?? '';
            $cents = $position['total'];
            if ($cents === null) throw new \UnexpectedValueException('Invalid platform invoice amount.');
            if ($position['review']) ++$stats['review'];
            if ($position['due'] !== null && ($position['due'] > 0 || $status === 'paid')) {
                $balance = ($stats['remaining'][$unit] ?? 0) + $position['due'];
                if (!is_int($balance)) throw new \OverflowException('Platform balance exceeds integer precision.');
                $stats['remaining'][$unit] = $balance;
            }
            if ($take === null || count($rows) < $take) {
                $invoice['position'] = $position;
                $invoice['display_currency'] = $unit;
                $invoice['total_cents'] = $cents;
                $rows[] = $invoice;
            }
            if ($status === 'overdue') {
                ++$stats['overdue'];
            }
            if ($unit === 'UNKNOWN') {
                // Two invoices with missing units need not share a currency.
                ++$stats['unknown_currency'];
                continue;
            }

            $stats['by_currency'][$unit] ??= ['outstanding' => 0, 'revenue_month' => 0];
            if ($status === 'paid' && !str_starts_with($invoice['issue_date'] ?? '', $month)) {
                continue;
            }
            $metric = $status === 'paid' ? 'revenue_month' : 'outstanding';
            $sum = $stats['by_currency'][$unit][$metric] + $cents;
            if (!is_int($sum)) {
                throw new \OverflowException('Platform invoice total exceeds integer precision.');
            }
            $stats['by_currency'][$unit][$metric] = $sum;
        }

        return [$rows, $stats];
    }

    public static function amount(int $cents): string
    {
        // Group whole digits without converting a potentially large aggregate to a float.
        $whole = preg_replace('/\B(?=(?:[0-9]{3})+$)/', ',', (string) abs(intdiv($cents, 100)));
        return ($cents < 0 ? '-' : '') . $whole . '.' . str_pad((string) abs($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
