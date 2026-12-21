<?php

namespace App\Services;

use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;

final class OdontogramReview
{
    /** Use exactly the effective rows displayed, including the source of a visit finding. */
    public static function revisions(int $clinic, int $patient, ?int $visit, array $rows): array
    {
        if (!ChartEvidence::valid($rows)) {
            throw new \DomainException('Invalid chart.');
        }
        $byTooth = array_column($rows, null, 'tooth_number');
        $revisions = [];
        foreach (range(1, 32) as $tooth) {
            $revisions[$tooth] = RecordRevision::of('odontogram', compact('clinic', 'patient', 'visit', 'tooth'),
                $byTooth[$tooth] ?? []);
        }
        return $revisions;
    }

    /** A separate count prevents a truncated form from applying only part of a selection. */
    public static function selection(mixed $numbers, mixed $revisions, mixed $count): array
    {
        if (is_string($numbers) && $count === null) {
            $numbers = [$numbers];
            $revisions = [$revisions];
            $count = '1';
        }
        if (!is_array($numbers) || !array_is_list($numbers) || !$numbers || count($numbers) > 32
            || (string) count($numbers) !== $count || !is_array($revisions) || !array_is_list($revisions)
            || count($numbers) !== count($revisions)) {
            throw new RecordChanged();
        }
        $selection = [];
        foreach ($numbers as $i => $number) {
            if (!is_string($number) || !preg_match('/^[1-9][0-9]?$/D', $number) || $number > 32
                || array_key_exists($number, $selection)) {
                throw new RecordChanged();
            }
            $selection[$number] = $revisions[$i];
        }
        return $selection;
    }

    public static function check(array $selection, array $current): void
    {
        if (!$selection) {
            throw new RecordChanged();
        }
        foreach ($selection as $number => $reviewed) {
            RecordRevision::check($reviewed, $current[$number] ?? '');
        }
    }
}
