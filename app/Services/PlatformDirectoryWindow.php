<?php

declare(strict_types=1);

namespace App\Services;

/**
 * For PHP-only sorts retain keys and IDs from the nearer end, never whole directory rows.
 * Creation time follows the original stable sort. The ID breaks exact creation-time ties.
 */
final class PlatformDirectoryWindow extends \SplHeap
{
    private bool $fromEnd;
    private int $capacity;

    public function __construct(int $total, int $offset, private int $length, private bool $ascending)
    {
        $this->length = min($length, max(0, $total - $offset));
        $remaining = max(0, $total - $offset);
        $this->fromEnd = $remaining < $offset + $this->length;
        $this->capacity = $this->fromEnd ? $remaining : $offset + $this->length;
    }

    protected function compare(mixed $a, mixed $b): int
    {
        $order = ($a[0] <=> $b[0]) * ($this->ascending ? 1 : -1)
            ?: $b[1] <=> $a[1]
            ?: $b[2] <=> $a[2];
        return $this->fromEnd ? -$order : $order;
    }

    public function consider(int $id, mixed $created, mixed $key): void
    {
        $candidate = [$key, $created, $id];
        if ($this->count() >= $this->capacity) {
            if (!$this->capacity || $this->compare($candidate, $this->top()) >= 0) return;
            $this->extract();
        }
        $this->insert($candidate);
    }

    public function pageIds(): array
    {
        $ids = [];
        while (!$this->isEmpty() && count($ids) < $this->length) {
            $ids[] = $this->extract()[2];
        }
        return $this->fromEnd ? $ids : array_reverse($ids);
    }
}
