<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Offline proposal only. Input is one clinic's complete evidence for one record
 * type. Ranges are independently attested inclusive clinic-local booking days.
 * Original tender and FX rate are never substituted for a historical base unit.
 */
final class BookingCurrencyReview
{
    public static function preview(int $clinic, array $ranges, iterable $records): array
    {
        foreach ($ranges as $range) {
            if ($clinic < 1 || ($range['clinic_id'] ?? null) !== $clinic
                || !self::day($range['from'] ?? null) || !self::day($range['through'] ?? null)
                || $range['from'] > $range['through'] || !is_string($range['source'] ?? null)
                || trim($range['source']) === '' || !self::unit($range['unit'] ?? null)) {
                throw new \InvalidArgumentException('Invalid clinic currency history.');
            }
        }

        $rows = $counts = $totals = [];
        foreach ($records as $record) {
            $id = $record['id'] ?? null;
            if ($clinic < 1 || ($record['clinic_id'] ?? null) !== $clinic || !is_int($id)
                || $id < 1 || isset($rows[$id])) {
                throw new \InvalidArgumentException('Expected one row per clinic record.');
            }
            $day = $record['booking_day'] ?? null;
            $booked = $record['booked_currency'] ?? null;
            $units = $sources = [];
            $incomplete = !self::day($day) || !is_array($record['related_units'] ?? null);
            if (self::day($day)) {
                foreach ($ranges as $range) {
                    if ($range['from'] <= $day && $day <= $range['through']) {
                        $units[$range['unit']] = true;
                        $sources[] = $range['source'];
                    }
                }
            }
            $related = is_array($record['related_units'] ?? null) ? $record['related_units'] : [];
            if ($booked !== null && $booked !== '') {
                $related[] = $booked;
            }
            foreach ($related as $value) {
                if (self::unit($value)) {
                    $units[$value] = true;
                } else {
                    $incomplete = true;
                }
            }
            try {
                $amount = InvoiceCorrectionMoney::nonNegative($record['amount'] ?? null);
            } catch (\DomainException) {
                $amount = null;
            }
            $status = match (true) {
                count($units) > 1 => 'contradictory',
                $incomplete || $amount === null => 'unresolved',
                self::unit($booked) => 'verified',
                $sources && isset($units['ILS']) => 'inferable',
                default => 'unresolved',
            };
            $unit = match ($status) {
                'verified' => $booked,
                'inferable' => 'ILS',
                default => null,
            };
            $rows[$id] = ['status'=>$status, 'unit'=>$unit, 'sources'=>$sources, 'amount_cents'=>$amount];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($unit !== null) {
                $totals[$status][$unit] = InvoiceCorrectionMoney::sum($totals[$status][$unit] ?? 0, $amount);
            }
        }
        return ['rows'=>$rows, 'counts'=>$counts, 'totals_cents'=>$totals];
    }

    private static function day(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function unit(mixed $value): bool
    {
        return is_string($value) && $value === ProviderCurrencySummary::currency($value) && $value !== 'UNKNOWN';
    }
}
