<?php

declare(strict_types=1);

namespace Tests\Support;

/** Only handles returned by this queue's proc_open calls may be supplied. */
final class SchedulingWorkerCleanup
{
    public static function rollback(object $db): void
    {
        while (($depth = $db->transDepth) > 0) {
            if (!$db->transRollback() || $db->transDepth >= $depth) {
                throw new \RuntimeException("Rollback failed at depth $depth.");
            }
        }
    }

    public static function finish(array &$workers, object $db, callable $remove,
        ?callable $status = null, ?callable $signal = null, ?callable $close = null, int $polls = 50): array
    {
        $status ??= proc_get_status(...);
        $signal ??= proc_terminate(...);
        $close ??= proc_close(...);
        $errors = [];
        foreach ($workers as $i => $worker) {
            try {
                $running = self::running($status($worker));
                foreach ([15, 9] as $number) {
                    if (!$running) break;
                    try {
                        if (!$signal($worker, $number)) {
                            $errors[] = "Worker $i rejected signal $number.";
                        }
                    } catch (\Throwable $error) {
                        $errors[] = "Worker $i signal $number: " . $error->getMessage();
                    }
                    for ($attempt = 0; $attempt < $polls; ++$attempt) {
                        $running = self::running($status($worker));
                        if (!$running) break;
                        usleep(10000);
                    }
                }
                if ($running) {
                    $errors[] = "Worker $i still running.";
                    continue;
                }
                unset($workers[$i]);
                $close($worker);
            } catch (\Throwable $error) {
                $errors[] = "Worker $i cleanup: " . $error->getMessage();
            }
        }

        // An unknown or live writer could still acquire the parent lock.
        if ($workers) return $errors;
        try {
            self::rollback($db);
        } catch (\Throwable $error) {
            $errors[] = $error->getMessage();
        }
        try {
            $remove();
        } catch (\Throwable $error) {
            $errors[] = $error->getMessage();
        }
        return $errors;
    }

    public static function running(mixed $status): bool
    {
        if (!is_bool($status['running'] ?? null)) {
            throw new \RuntimeException('Unable to check process status.');
        }
        return $status['running'];
    }
}
