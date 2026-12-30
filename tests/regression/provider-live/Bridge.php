<?php
declare(strict_types=1);
namespace Tests\unit;

final class ProviderBridge
{
    private static function ready($pipe, bool $writing, int $deadline): void
    {
        while (hrtime(true) < $deadline) {
            $read = $writing ? [] : [$pipe];
            $write = $writing ? [$pipe] : [];
            $except = [];
            $count = stream_select($read, $write, $except, 0, 100000);
            if ($count === false) throw new \RuntimeException('Pipe select failed');
            if ($count) return;
        }
        throw new \RuntimeException('Browser deadline exceeded');
    }

    private static function wait($process, int $until): ?int
    {
        do {
            $status = proc_get_status($process);
            if (!$status['running']) return $status['exitcode'];
            usleep(20000);
        } while (hrtime(true) < $until);
        return null;
    }

    public static function run(array $cmd, string $cwd, array $initial, array $steps, callable $verify, int $seconds = 330): void
    {
        $deadline = hrtime(true) + $seconds * 1000000000;
        $process = proc_open($cmd, [['pipe','r'],['pipe','w'],STDERR], $pipes, $cwd,
            array_intersect_key(getenv(), array_flip(['HOME','TMPDIR','PATH','NODE_PATH','CHROMIUM','PLAYWRIGHT_BROWSERS_PATH','DENTA_LIVE'])));
        if (!is_resource($process)) throw new \RuntimeException('Browser launch failed');
        $exit = null;
        try {
            foreach ($pipes as $pipe) {
                if (!stream_set_blocking($pipe, false)) throw new \RuntimeException('Nonblocking pipes required');
            }
            $reply = $initial;
            foreach ([...$steps, 'done'] as $step) {
                $data = json_encode($reply, JSON_THROW_ON_ERROR)."\n";
                while ($data !== '') {
                    self::ready($pipes[0], true, $deadline);
                    $n = fwrite($pipes[0], $data, 4096);
                    if (!$n) throw new \RuntimeException('Browser pipe closed');
                    $data = substr($data, $n);
                }
                $line = '';
                while (!str_ends_with($line, "\n")) {
                    self::ready($pipes[1], false, $deadline);
                    $chunk = fgets($pipes[1], 128);
                    if ($chunk === false || strlen($line.$chunk) > 128) throw new \RuntimeException('Incomplete browser protocol');
                    $line .= $chunk;
                }
                if ($line !== $step."\n") throw new \RuntimeException("Expected $step");
                if ($step !== 'done') $reply = $verify($step);
            }
            fclose($pipes[0]);
            self::ready($pipes[1], false, $deadline);
            if (fread($pipes[1], 1) !== '' || !feof($pipes[1])) throw new \RuntimeException('Unexpected browser output');
            $exit = self::wait($process, $deadline);
            if ($exit !== 0) throw new \RuntimeException('Browser exit '.($exit ?? 'timeout'));
        } finally {
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            // Playwright handles SIGTERM. The launcher adopts detached descendants.
            if ($exit === null && self::wait($process, hrtime(true)+500000000) === null) {
                proc_terminate($process);
                if (self::wait($process, hrtime(true)+3000000000) === null) {
                    proc_terminate($process, 9);
                    if (self::wait($process, hrtime(true)+2000000000) === null) {
                        throw new \RuntimeException('Browser reap failed');
                    }
                }
            }
            proc_close($process);
        }
    }
}
