<?php

namespace App\Services;

use CodeIgniter\HTTP\DownloadResponse;

/** Stage one snapshot before rendering its totals, documents and events in that order. */
final class FinanceStatementPrint
{
    private $detail;

    public function __construct()
    {
        $this->detail = tmpfile() ?: throw new \RuntimeException('Statement storage unavailable.');
    }

    public function append(string $section, array $batch): void
    {
        self::write($this->detail, json_encode([$section, $batch], JSON_THROW_ON_ERROR) . "\n");
    }

    private static function write($file, string $bytes): void
    {
        if (fwrite($file, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('Incomplete statement write.');
        }
    }

    private function records(string $section, int $remaining, $html): \Generator
    {
        while ($remaining > 0) {
            $line = fgets($this->detail);
            if ($line === false || !str_ends_with($line, "\n")) {
                throw new \RuntimeException('Incomplete statement batch.');
            }
            [$type, $batch] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($type !== $section || !$batch || count($batch) > $remaining) {
                throw new \RuntimeException('Unexpected statement batch.');
            }
            yield from $batch;
            $remaining -= count($batch);
            self::write($html, ob_get_contents());
            ob_clean();
        }
    }

    public function render(array $data): DownloadResponse
    {
        $html = tmpfile();
        if (!$html || !rewind($this->detail)) {
            throw new \RuntimeException('Statement storage unavailable.');
        }
        extract($data, EXTR_SKIP);
        $interactive = false;
        $rows = $statement['rows_count'] ? $this->records('rows', $statement['rows_count'], $html) : [];
        $events = $statement['events_count'] ? $this->records('events', $statement['events_count'], $html) : [];
        // CI's normal view renderer would retain the entire HTML string.
        ob_start();
        try {
            require APPPATH . 'Views/finance/statement_print.php';
            self::write($html, ob_get_contents());
        } finally {
            ob_end_clean();
        }
        if (!fflush($html)) {
            throw new \RuntimeException('Incomplete statement print.');
        }
        $response = new DownloadResponse('account-statement.html', false);
        $response->setFilePath(stream_get_meta_data($html)['uri']);
        $response->setContentType('text/html')->noCache()->inline();
        // CI sends the file after controller and filter completion.
        register_shutdown_function(static fn() => fclose($html));
        return $response;
    }
}
