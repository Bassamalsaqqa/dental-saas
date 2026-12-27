<?php
declare(strict_types=1);

namespace App\Services;

/** Single-patient, forward-only index for receipt batches in the statement snapshot. */
final class StatementRefundEvidence
{
    private array $latest = [];
    private $sources = null;
    private int $next = 0;
    private int $last = 0;

    public function __construct(private int $clinic, private int $patient, iterable $batches)
    {
        $previous = 0;
        foreach ($batches as $rows) {
            foreach ($rows as $row) {
                $source = (int)$row['source_entity_id'];
                if ($source > 0) {
                    if ($source < $previous) throw new \RuntimeException('Unsorted refund evidence.');
                    if ($source !== $previous) {
                        $this->sources ??= tmpfile();
                        $line = $source . "\n";
                        if (!$this->sources || fwrite($this->sources, $line) !== strlen($line)) {
                            throw new \RuntimeException('Cannot stage refund evidence.');
                        }
                        $previous = $source;
                    }
                    if (in_array($row['source_entity_type'], ['finance','receipt'], true)) continue;
                }
                // Every unlinked refund must precede a receipt on all four comparisons.
                // Keep actual counterexamples for invalid dates and maxima, never invented dates.
                if (!ClinicSchedulingSettings::validDate($row['paid_date'])
                    || !ClinicSchedulingSettings::validDate($row['transaction_date']) || !$row['created_at']) {
                    $this->latest['invalid'] = $row;
                }
                foreach (['id','paid_date','transaction_date','created_at'] as $field) {
                    if (!isset($this->latest[$field]) || $row[$field] > $this->latest[$field][$field]) {
                        $this->latest[$field] = $row;
                    }
                }
            }
        }
        if ($this->sources && (!fflush($this->sources) || !rewind($this->sources))) {
            throw new \RuntimeException('Cannot read refund evidence.');
        }
    }

    public function forCandidates(int $clinic, array $candidates, array &$reasons): array
    {
        ksort($candidates, SORT_NUMERIC);
        foreach ($candidates as $id => $receipt) {
            if ($clinic !== $this->clinic || (int)$receipt['patient_id'] !== $this->patient || $id <= $this->last) {
                throw new \LogicException('Unexpected statement receipt scope or order.');
            }
            $this->last = $id;
            while ($this->sources && $this->next < $id) {
                $line = fgets($this->sources);
                if ($line === false) {
                    if (!feof($this->sources)) throw new \RuntimeException('Incomplete refund evidence.');
                    fclose($this->sources);
                    $this->sources = null;
                    break;
                }
                $this->next = (int)$line;
            }
            if ($this->next === $id) $reasons[$id] = 'ambiguous_legacy_refund';
        }
        return [$this->patient=>$this->latest];
    }
}
