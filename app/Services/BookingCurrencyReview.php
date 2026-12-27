<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Offline evidence review. Ranges are independently attested inclusive clinic-local booking days.
 * Original tender and FX rate are never substituted for a historical base unit.
 */
final class BookingCurrencyReview
{
    private static function id(mixed $value): int
    {
        return ClinicSchedulingSettings::positiveInt($value, PHP_INT_MAX)
            ?? throw new \InvalidArgumentException('Invalid currency evidence identity.');
    }

    public static function preview(int $clinic, array $ranges, iterable $records): array
    {
        return self::classify($clinic, $ranges, $records, true);
    }

    private static function classify(int $clinic, array $ranges, iterable $records, bool $singleKind): array
    {
        if ($clinic < 1) throw new \InvalidArgumentException('Invalid clinic.');
        foreach ($ranges as $range) {
            if (self::id($range['clinic_id'] ?? null) !== $clinic
                || !self::day($range['from'] ?? null) || !self::day($range['through'] ?? null)
                || $range['from'] > $range['through'] || !is_string($range['source'] ?? null)
                || !preg_match('//u', $range['source']) || trim($range['source']) === '' || !self::unit($range['unit'] ?? null)) {
                throw new \InvalidArgumentException('Invalid clinic currency history.');
            }
        }

        $rows = $counts = $totals = $groups = $blocked = $groupUnits = [];
        $grouped = null;
        foreach ($records as $record) {
            $id = self::id($record['id'] ?? null);
            $grouped ??= array_key_exists('finance_id', $record);
            if (self::id($record['clinic_id'] ?? null) !== $clinic || isset($rows[$id])
                || $grouped !== array_key_exists('finance_id', $record)) {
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
            $reason = match ($status) {
                'verified' => 'recorded_booking',
                'inferable' => 'dated_ils_history',
                'contradictory' => 'conflicting_units',
                default => $incomplete || $amount === null ? 'invalid_evidence' : 'no_ils_history',
            };
            if ($unit !== null && !self::exactConversion($record, $unit, $amount)) {
                $reason = 'unverified_conversion';
                $status = 'unresolved';
                $unit = null;
            }
            $group = $grouped ? self::id($record['finance_id']) : $id;
            $groupUnits[$group] = ($groupUnits[$group] ?? []) + $units;
            $groups[$id] = $group;
            if ($status === 'contradictory') {
                $blocked[$group] = 'contradictory';
            } elseif ($status === 'unresolved') {
                if (($blocked[$group] ?? null) !== 'contradictory') $blocked[$group] = 'unresolved';
            } elseif ($status === 'verified' && $booked !== 'ILS') {
                $blocked[$group] ??= 'foreign';
            }
            $rows[$id] = ['status'=>$status, 'unit'=>$unit, 'sources'=>$sources, 'amount_cents'=>$amount, 'reason'=>$reason];
        }
        foreach ($rows as $id => $row) {
            $status = $row['status'];
            $unit = $row['unit'];
            $amount = $row['amount_cents'];
            if (count($groupUnits[$groups[$id]]) > 1) {
                $blocked[$groups[$id]] = $rows[$id]['status'] = $status = 'contradictory';
                $rows[$id]['reason'] = 'conflicting_units';
                $rows[$id]['unit'] = $unit = null;
            } elseif ($status === 'inferable' && isset($blocked[$groups[$id]])) {
                $rows[$id]['status'] = $status = $blocked[$groups[$id]] === 'foreign' ? 'contradictory' : $blocked[$groups[$id]];
                $rows[$id]['reason'] = 'blocked_by_sibling';
                $rows[$id]['unit'] = $unit = null;
            }
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if ($singleKind && $unit !== null) {
                $totals[$status][$unit] = InvoiceCorrectionMoney::sum($totals[$status][$unit] ?? 0, $amount);
            }
        }
        return ['rows'=>$rows, 'counts'=>$counts, 'totals_cents'=>$totals, 'blocked_groups'=>$blocked];
    }

    /** Exact half-up conversion at the stored six-place rate, independent of settlement tolerance. */
    private static function exactConversion(array $row, string $unit, int $amount): bool
    {
        $rate = $row['exchange_rate'] ?? null;
        if (!self::unit($row['currency'] ?? null) || (!is_string($rate) && !is_int($rate))
            || !preg_match('/^([0-9]{1,9})(?:\.([0-9]{1,6}))?$/D', (string)$rate, $parts)) return false;
        try {
            $original = InvoiceCorrectionMoney::nonNegative($row['amount_original'] ?? null);
        } catch (\DomainException) {
            return false;
        }
        $whole = (int)$parts[1];
        $fraction = (int)str_pad($parts[2] ?? '', 6, '0');
        if (!$original || !$amount || $whole > intdiv($amount, $original)) return false;
        if ($row['currency'] === $unit && ($whole !== 1 || $fraction !== 0)) return false;
        return $original * $whole + intdiv($original * $fraction + 500000, 1000000) === $amount;
    }

    private static function timestamp(mixed $stamp, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        if (!is_string($stamp) || strlen($stamp) !== 19 || !self::day(substr($stamp, 0, 10)) || str_contains($stamp, "\0")) return null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $stamp, $zone);
        if (!$date || $date->format('Y-m-d H:i:s') !== $stamp) return null;
        // A wall clock time during a backward transition can denote two instants.
        $instant = $date->getTimestamp();
        foreach ($zone->getTransitions($instant - 86400, $instant + 86400) ?: [] as $transition) {
            $candidate = $instant + $date->getOffset() - $transition['offset'];
            if ($candidate !== $instant && $date->setTimestamp($candidate)->format('Y-m-d H:i:s') === $stamp) return null;
        }
        return $date;
    }

    /** One complete synthetic document and all its settlements. No connection or writes. */
    public static function group(int $clinic, array $ranges, \DateTimeZone $storedZone, \DateTimeZone $clinicZone,
        array $parent, array $payments, array $settings, array $events): array
    {
        $id = self::id($parent['id'] ?? null);
        foreach ($settings as $setting) {
            if (self::id($setting['clinic_id'] ?? null) !== $clinic || $setting['setting_key'] !== 'currency') {
                throw new \InvalidArgumentException('Wrong currency setting scope.');
            }
        }
        $malformed = false;
        foreach ($events as $event) {
            if (self::id($event['clinic_id'] ?? null) !== $clinic || $event['entity_type'] !== 'finance'
                || self::id($event['entity_id'] ?? null) !== $id || !in_array($event['action'], FinanceBookedCurrency::BOOKING_EVENTS, true)) {
                throw new \InvalidArgumentException('Wrong booking event scope.');
            }
            $raw = $event['metadata'] ?? null;
            $metadata = is_string($raw) ? json_decode($raw) : null;
            if ($raw !== null && !is_object($metadata)) {
                $malformed = true;
                continue;
            }
            if (($event['action'] === 'currency_evidence' && !isset($metadata->booked_currency))
                || (isset($metadata->booked_currency) && (isset($metadata->receipt_id)
                    ? !ClinicSchedulingSettings::positiveInt($metadata->receipt_id, PHP_INT_MAX)
                    : !in_array($event['action'], ['create', 'currency_evidence'], true)))) {
                $malformed = true;
            }
        }
        $proof = $malformed ? [] : FinanceBookedCurrency::bookingProof($events);
        $setting = $settings[0] ?? [];
        $since = self::timestamp($setting['updated_at'] ?? $setting['created_at'] ?? null, $storedZone);
        $records = $details = $seen = $units = [];
        foreach (array_merge([$parent], array_values($payments)) as $index=>$entry) {
            $key = $index ? self::id($entry['id'] ?? null) : 0;
            if ($id < 1 || self::id($entry['clinic_id'] ?? null) !== $clinic || isset($seen[$key])
                || ($index && ($key < 1 || self::id($entry['finance_id'] ?? null) !== $id))) {
                throw new \InvalidArgumentException('Invalid document or receipt identity.');
            }
            $seen[$key] = true;
            $created = self::timestamp($entry['created_at'] ?? null, $storedZone);
            $day = $created?->setTimezone($clinicZone)->format('Y-m-d');
            $values = $proof[$key] ?? [];
            $source = 'none';
            if ($values) {
                $source = 'audit';
            } elseif ($settings && (count($settings) !== 1 || !$since)) {
                $values = ['UNKNOWN'];
                $source = 'invalid_setting';
            } elseif ($since && $created && $since < $created) {
                $values = [$setting['setting_value'] ?? null];
                $source = 'dated_setting';
            }
            $valid = array_filter($values, self::unit(...));
            foreach ($valid as $value) $units[$value] = true;
            $booked = $values ? (count($valid) === count($values) && count(array_unique($valid)) === 1 ? reset($valid) : 'UNKNOWN') : null;
            $type = $entry[$index ? 'type' : 'transaction_type'] ?? null;
            if (!is_string($type) || trim($type) === ''
                || ($index && !in_array($type, ['payment','refund','void','adjustment'], true))) {
                $malformed = true;
            }
            $kind = ($index ? 'receipt.' : 'document.') . (is_string($type) ? $type : 'unknown');
            $records[$index] = ['clinic_id'=>$clinic, 'id'=>$index+1, 'finance_id'=>$id, 'booking_day'=>$day,
                'booked_currency'=>$booked, 'related_units'=>$values] + $entry;
            $details[$index] = ['kind'=>$kind, 'id'=>self::id($entry['id'] ?? null), 'receipt_id'=>$key ?: null,
                'booking_day'=>$day, 'recorded_unit'=>$booked, 'evidence'=>$source, 'evidence_units'=>$values,
                'currency'=>$entry['currency'] ?? null, 'amount_original'=>$entry['amount_original'] ?? null,
                'exchange_rate'=>$entry['exchange_rate'] ?? null];
        }
        $malformed = $malformed || array_diff_key($proof, $seen);
        foreach ($records as $index=>$record) {
            $related = array_keys($units);
            if ($malformed) $related[] = null;
            $records[$index]['related_units'] = array_merge($record['related_units'], $related);
        }
        $review = self::classify($clinic, $ranges, $records, false);
        $rows = $totals = [];
        foreach ($details as $index=>$detail) {
            $row = $detail + $review['rows'][$index+1];
            if ($row['evidence'] === 'none' && $row['sources']) $row['evidence'] = 'attested_history';
            $rows[] = $row;
            if ($row['unit'] === null) continue;
            $kind = $row['kind'];
            $status = $row['status'];
            $unit = $row['unit'];
            $totals[$kind][$status][$unit] = InvoiceCorrectionMoney::sum($totals[$kind][$status][$unit] ?? 0, $row['amount_cents']);
        }
        return ['clinic_id'=>$clinic, 'finance_id'=>$id, 'stored_zone'=>$storedZone->getName(),
            'clinic_zone'=>$clinicZone->getName(), 'ranges'=>$ranges, 'rows'=>$rows, 'counts'=>$review['counts'],
            'totals_cents'=>$totals, 'decision'=>$review['blocked_groups'][$id] ?? (isset($review['counts']['inferable']) ? 'inferable' : 'verified')];
    }

    /** Test-only read and recovery use the same lock order and evidence snapshot. */
    public static function recover(\CodeIgniter\Database\BaseConnection $db, int $clinic, int $actor, int $id,
        array $ranges, \DateTimeZone $storedZone, \DateTimeZone $clinicZone, bool $previewOnly = false): string|array
    {
        if (PHP_SAPI !== 'cli' || ENVIRONMENT !== 'testing' || $actor < 1 || $id < 1 || $clinic < 1
            || !class_exists(\Scripts\TestDatabasePreflight::class, false)
            || \Scripts\TestDatabasePreflight::validateLiveConnection($db)
            || !$db->tableExists(\Scripts\TestDatabasePreflight::OWNERSHIP_MARKER_TABLE)
            || !\Scripts\TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']) {
            throw new \LogicException('Owned offline test fixture required.');
        }
        return ClinicalWriteTransaction::run($db, static function () use ($db, $clinic, $actor, $id, $ranges, $storedZone, $clinicZone, $previewOnly) {
            $locked = static function ($builder) use ($db): array {
                $result = $db->query($builder->getCompiledSelect().' FOR UPDATE');
                if (!$result) throw new \RuntimeException('Cannot lock currency evidence.');
                return $result->getResultArray();
            };
            if (!$locked($db->table('clinic_users')->where(['clinic_id'=>$clinic,'user_id'=>$actor,'status'=>'active']))) {
                throw new \DomainException('Invalid clinic actor.');
            }
            $parent = $locked($db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$id]))[0] ?? null;
            if (!$parent) throw new \DomainException('Missing clinic document.');
            $payments = $locked($db->table('finance_payments')->where(['clinic_id'=>$clinic,'finance_id'=>$id])->orderBy('id'));
            $settings = $locked($db->table('settings')->where(['clinic_id'=>$clinic,'setting_key'=>'currency']));
            $events = $locked($db->table('activity_logs')->where(['clinic_id'=>$clinic,'entity_type'=>'finance','entity_id'=>$id])
                ->whereIn('action', FinanceBookedCurrency::BOOKING_EVENTS)->orderBy('id'));
            $report = self::group($clinic, $ranges, $storedZone, $clinicZone, $parent, $payments, $settings, $events);
            if ($previewOnly) return $report;
            if ($report['decision'] !== 'inferable') return $report['decision'];
            foreach ($report['rows'] as $row) {
                if ($row['status'] !== 'inferable') continue;
                $proof = ['booking_day'=>$row['booking_day'], 'booked_currency'=>'ILS', 'sources'=>$row['sources'],
                    'stored_zone'=>$report['stored_zone'], 'clinic_zone'=>$report['clinic_zone']];
                if ($row['receipt_id']) $proof['receipt_id'] = $row['receipt_id'];
                if (!$db->table('activity_logs')->insert(['clinic_id'=>$clinic, 'user_id'=>$actor,
                    'entity_type'=>'finance', 'entity_id'=>$id, 'action'=>'currency_evidence',
                    'metadata'=>json_encode($proof, JSON_THROW_ON_ERROR), 'created_at'=>date('Y-m-d H:i:s')])) {
                    throw new \RuntimeException('Currency evidence not saved.');
                }
            }
            return 'recovered';
        }, true);
    }

    private static function day(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function unit(mixed $value): bool
    {
        return in_array($value, FinanceBookedCurrency::UNITS, true);
    }
}
