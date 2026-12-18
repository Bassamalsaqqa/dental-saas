<?php

namespace App\Services;

/** Leave the original request intact for admission and replay. */
final class FinanceExportSelection
{
    private static function parse(string $raw): \Generator
    {
        $offset = 0;
        do {
            $end = strpos($raw, ',', $offset);
            $length = ($end === false ? strlen($raw) : $end) - $offset;
            if (!$length || $length > strlen((string) PHP_INT_MAX)) {
                throw new \InvalidArgumentException();
            }
            $token = substr($raw, $offset, $length);
            $id = (int) $token;
            if ($id <= 0 || (string) $id !== $token) {
                throw new \InvalidArgumentException();
            }
            yield $id;
            $offset = $end + 1;
        } while ($end !== false);
    }

    public static function valid(string $raw): bool
    {
        try {
            foreach (self::parse($raw) as $id) {
                // Exhaust every token before admission.
            }
            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** Merge sorted runs like a binary counter, keeping only one file per level. */
    public static function batches(string $raw, int $size): \Generator
    {
        $runs = $chunk = [];
        foreach (self::parse($raw) as $id) {
            $chunk[$id] = $id;
            if (count($chunk) === 4096) {
                krsort($chunk);
                $run = self::save($chunk);
                for ($level = 0; isset($runs[$level]); ++$level) {
                    $run = self::save(self::merge(self::read($runs[$level]), self::read($run)));
                    unset($runs[$level]);
                }
                $runs[$level] = $run;
                $chunk = [];
            }
        }
        krsort($chunk);
        $sorted = new \ArrayIterator($chunk);
        foreach ($runs as $run) {
            $sorted = self::merge($sorted, self::read($run));
        }
        $batch = [];
        foreach ($sorted as $id) {
            $batch[] = $id;
            if (count($batch) === $size) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch) {
            yield $batch;
        }
    }

    private static function merge(\Iterator $left, \Iterator $right): \Generator
    {
        while ($left->valid() || $right->valid()) {
            $id = max($left->current(), $right->current());
            yield $id;
            if ($left->current() === $id) $left->next();
            if ($right->current() === $id) $right->next();
        }
    }

    private static function save(iterable $ids): array
    {
        $file = tmpfile();
        if (!$file) throw new \RuntimeException('Selection storage unavailable.');
        $count = 0;
        foreach ($ids as $id) {
            if (fwrite($file, pack('J', $id)) !== 8) throw new \RuntimeException('Incomplete selection write.');
            ++$count;
        }
        if (!fflush($file) || !rewind($file)) throw new \RuntimeException('Selection rewind failed.');
        return [$file, $count];
    }

    private static function read(array $run): \Generator
    {
        [$file, $count] = $run;
        for ($i = 0; $i < $count; ++$i) {
            $bytes = fread($file, 8);
            if (strlen($bytes) !== 8) throw new \RuntimeException('Incomplete selection read.');
            yield unpack('J', $bytes)[1];
        }
    }
}
