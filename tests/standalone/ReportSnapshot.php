<?php
declare(strict_types=1);

// Run the actual export stream inside a synthetic transaction, without CI or a database.
namespace CodeIgniter\Database {
    final class BaseConnection
    {
        public int $transDepth = 0;
        public bool $commit = true;
        public int $rollbacks = 0;

        public function transStatus(): bool { return true; }
        public function query(string $sql): bool {
            return $sql === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY';
        }
        public function transBegin(): bool { return ++$this->transDepth === 1; }
        public function transCommit(): bool { return $this->commit && --$this->transDepth === 0; }
        public function transRollback(): void { ++$this->rollbacks; --$this->transDepth; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    require __DIR__ . '/../../app/Services/ReportSnapshot.php';
    require __DIR__ . '/../../app/Services/StorageService.php';

    $db = new CodeIgniter\Database\BaseConnection();
    $storage = (new ReflectionClass(App\Services\StorageService::class))->newInstanceWithoutConstructor();
    $write = new ReflectionMethod($storage, 'writeReportSnapshot');
    $stream = fopen('php://memory', 'w+');
    $rows = static function () use ($db): Generator {
        foreach (['Report', 'تقرير'] as $chunk) {
            if ($db->transDepth !== 1) throw new LogicException('Stream escaped snapshot');
            yield $chunk;
        }
    };
    $result = $write->invoke($storage, $db, $stream, $rows());
    rewind($stream);
    $expected = 'Reportتقرير';
    if ($result !== [strlen($expected), md5($expected), hash('sha256', $expected)]
        || stream_get_contents($stream) !== $expected || $db->transDepth !== 0) {
        throw new LogicException('Export mismatch');
    }
    $db->commit = false;
    foreach ([0, 1] as $outer) {
        $db->transDepth = $outer;
        try {
            $write->invoke($storage, $db, $stream, $rows());
            throw new LogicException('Unexpected success');
        } catch (RuntimeException $failure) {
            if ($db->transDepth !== $outer || $db->rollbacks !== 1) {
                throw new LogicException('Incorrect transaction ownership');
            }
        }
    }
    fclose($stream);
    echo "Export bytes, snapshot ownership and failed commit checks passed.\n";
}
