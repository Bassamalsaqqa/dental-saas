<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchedulingWorkerCleanup;

final class SchedulingWorkerCleanupTest extends TestCase
{
    public function testUnconfirmedWritersKeepLockAndScratchWhileOthersAreReaped(): void
    {
        $workers = ['ignores', 'unknown', 'throws', 'stopped'];
        $db = new class {
            public int $transDepth = 1;
            public function transRollback(): bool { --$this->transDepth; return true; }
        };
        $closed = $signals = [];
        $removed = false;
        $errors = SchedulingWorkerCleanup::finish($workers, $db,
            static function () use (&$removed) { $removed = true; },
            static fn ($worker) => $worker === 'unknown' ? false : ['running'=>$worker === 'ignores'],
            static function ($worker, $number) use (&$signals) { $signals[] = $number; return true; },
            static function ($worker) use (&$closed) {
                $closed[] = $worker;
                if ($worker === 'throws') throw new \RuntimeException('Simulated close failure');
            }, 1);
        self::assertSame([15,9], $signals);
        self::assertSame(['ignores','unknown'], $workers);
        self::assertSame(['throws','stopped'], $closed);
        self::assertCount(3, $errors);
        self::assertSame(1, $db->transDepth);
        self::assertFalse($removed);
    }

    public function testFailedAndNonProgressingRollbacksAreBounded(): void
    {
        foreach ([true,false] as $result) {
            $db = new class($result) {
                public int $transDepth = 2;
                public int $calls = 0;
                public function __construct(private bool $result) {}
                public function transRollback(): bool { ++$this->calls; return $this->result; }
            };
            $workers = [];
            $removed = false;
            $errors = SchedulingWorkerCleanup::finish($workers, $db, static function () use (&$removed) { $removed = true; });
            self::assertSame(['Rollback failed at depth 2.'], $errors);
            self::assertSame(1, $db->calls);
            self::assertTrue($removed);
        }
    }
}
