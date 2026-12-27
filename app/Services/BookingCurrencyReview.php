<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Offline evidence review. Input is one clinic's complete evidence for one record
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

        $rows = $counts = $totals = $groups = $blocked = [];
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
            if ($unit !== null && \App\Models\FinancePaymentModel::exchangeEvidenceIssue($record, $unit, FinanceBookedCurrency::UNITS)) {
                $status = 'unresolved';
                $unit = null;
            }
            // A receipt and its siblings must be recoverable together. A verified foreign
            // booking stays visible in its own unit, but cannot join an ILS repair.
            $group = array_key_exists('finance_id', $record) ? $record['finance_id'] : $id;
            if ((!is_int($group) && !is_string($group)) || !preg_match('/^[1-9][0-9]*$/D', (string)$group)) {
                throw new \InvalidArgumentException('Invalid currency review group.');
            }
            $groups[$id] = $group;
            if ($booked === 'UNKNOWN' || $status === 'contradictory' || (self::unit($booked) && $booked !== 'ILS')) {
                $blocked[$group] = 'contradictory';
            } elseif ($status === 'unresolved') {
                $blocked[$group] ??= 'unresolved';
            }
            $rows[$id] = ['status'=>$status, 'unit'=>$unit, 'sources'=>$sources, 'amount_cents'=>$amount];
        }
        foreach ($rows as $id => $row) {
            $status = $row['status'];
            $unit = $row['unit'];
            $amount = $row['amount_cents'];
            if ($status === 'inferable' && isset($blocked[$groups[$id]])) {
                $rows[$id]['status'] = $status = $blocked[$groups[$id]];
                $rows[$id]['unit'] = $unit = null;
            }
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($unit !== null) {
                $totals[$status][$unit] = InvoiceCorrectionMoney::sum($totals[$status][$unit] ?? 0, $amount);
            }
        }
        return ['rows'=>$rows, 'counts'=>$counts, 'totals_cents'=>$totals, 'blocked_groups'=>$blocked];
    }

    /** Rehearse an attested repair on an isolated fixture. No live entry point. */
    public static function recover(\CodeIgniter\Database\BaseConnection $db, int $clinic, int $actor, int $id,
        array $ranges, \DateTimeZone $storedZone, \DateTimeZone $clinicZone): string
    {
        if (PHP_SAPI !== 'cli' || ENVIRONMENT !== 'testing' || $actor < 1 || $id < 1) {
            throw new \LogicException('Offline test fixture required.');
        }
        self::preview($clinic, $ranges, []);
        return ClinicalWriteTransaction::run($db, static function () use ($db, $clinic, $actor, $id, $ranges, $storedZone, $clinicZone) {
            $locked = static function ($builder) use ($db): array {
                $result = $db->query($builder->getCompiledSelect().' FOR UPDATE');
                if (!$result) {
                    throw new \RuntimeException('Cannot lock currency evidence.');
                }
                return $result->getResultArray();
            };
            if (!$locked($db->table('clinic_users')->where(['clinic_id'=>$clinic,'user_id'=>$actor,'status'=>'active']))) {
                throw new \DomainException('Invalid clinic actor.');
            }
            $units = new FinanceBookedCurrency($db);
            $locked($db->table('settings')->where(['clinic_id'=>$clinic,'setting_key'=>'currency']));
            $locked($db->table('activity_logs')->select('id')->where(['clinic_id'=>$clinic,'entity_type'=>'finance','entity_id'=>$id]));
            $incomplete = false;
            $pending = [];
            foreach (['finances'=>'id', 'finance_payments'=>'finance_id'] as $table => $key) {
                $document = $key === 'id';
                $unit = $document ? $units->document($clinic, 'f.id', 'f.created_at') : $units->receipt($clinic, 'f');
                $entries = $locked($db->table($table.' f')->select("f.*, {$unit} AS booked_currency", false)
                    ->where(['f.clinic_id'=>$clinic,'f.'.$key=>$id])->orderBy('f.id'));
                if ($document && !$entries) {
                    throw new \DomainException('Missing clinic document.');
                }
                foreach ($entries as $entry) {
                    $stamp = (string) $entry['created_at'];
                    $booked = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $stamp, $storedZone);
                    $day = $booked && $booked->format('Y-m-d H:i:s') === $stamp
                        ? $booked->setTimezone($clinicZone)->format('Y-m-d') : null;
                    $row = ['id'=>(int) $entry['id'], 'clinic_id'=>$clinic, 'booking_day'=>$day,
                        'related_units'=>[], 'finance_id'=>$id] + $entry;
                    $review = self::preview($clinic, $ranges, [$row]);
                    $proposal = $review['rows'][$row['id']];
                    $block = $review['blocked_groups'][$id] ?? null;
                    if ($block === 'contradictory') {
                        return 'contradictory';
                    }
                    if ($block === 'unresolved') {
                        $incomplete = true;
                        continue;
                    }
                    if ($proposal['status'] === 'inferable') {
                        $pending[] = ['booking_day'=>$day, 'booked_currency'=>'ILS', 'sources'=>$proposal['sources'],
                            'stored_zone'=>$storedZone->getName(), 'clinic_zone'=>$clinicZone->getName()]
                            + ($document ? [] : ['receipt_id'=>$row['id']]);
                    }
                }
            }
            if ($incomplete) {
                return 'unresolved';
            }
            foreach ($pending as $proof) {
                if (!$db->table('activity_logs')->insert(['clinic_id'=>$clinic, 'user_id'=>$actor,
                    'entity_type'=>'finance', 'entity_id'=>$id, 'action'=>'currency_evidence',
                    'metadata'=>json_encode($proof, JSON_THROW_ON_ERROR), 'created_at'=>date('Y-m-d H:i:s')])) {
                    throw new \RuntimeException('Currency evidence not saved.');
                }
            }
            return $pending ? 'recovered' : 'verified';
        }, true);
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
