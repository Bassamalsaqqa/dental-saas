<?php

namespace App\Libraries;

use CodeIgniter\Log\Handlers\FileHandler;

/**
 * File log handler that summarizes recognized framework database failure
 * diagnostics before writing to disk while preserving structured app logs.
 */
class SanitizingFileHandler extends FileHandler
{
    public function handle($level, $message): bool
    {
        $sanitized = $this->sanitizeFrameworkDatabaseDiagnostic((string) $level, (string) $message);

        return parent::handle($level, $sanitized);
    }

    private function sanitizeFrameworkDatabaseDiagnostic(string $level, string $message): string
    {
        $normalizedLevel = strtolower($level);

        if (in_array($normalizedLevel, ['error', 'critical'], true)) {
            if (preg_match(
                '/\A(?:\[Caused by\]\s+)?(?P<exClass>(?:mysqli_sql_exception|CodeIgniter\\\\Database\\\\Exceptions\\\\DatabaseException)):\s.*?\r?\nin (?P<exFile>[^\r\n]+) on line (?P<exLine>\d+)\.(?:\r?\n(?:\s*1\s+(?P<trace>.*))?)?\z/s',
                $message,
                $exMatches
            ) === 1) {
                return sprintf(
                    'Database exception failed: event=FRAMEWORK_DB_EXCEPTION_FAILED exception=%s',
                    $exMatches['exClass']
                );
            }

            if ($normalizedLevel === 'error' && preg_match(
                '/\A(?:.*\r?\n)?in (?P<exFile>(?:SYSTEMPATH[\/\\\\]|[^\r\n]*?[\/\\\\]system[\/\\\\])Database[\/\\\\](?P<driver>MySQLi|Postgre|SQLite3|SQLSRV|OCI8)[\/\\\\](?P<classFile>Connection|PreparedQuery)\.php) on line (?P<exLine>\d+)\.\r?\n(?:\s*1\s+(?P<trace>.*))?\z/s',
                $message,
                $matches
            ) === 1) {
                $driver = $matches['driver'];
                $classFile = $matches['classFile'];
                $exLine = $matches['exLine'];
                $source = sprintf('SYSTEMPATH/Database/%s/%s.php:%s', $driver, $classFile, $exLine);
                return sprintf(
                    'Database query failed: event=FRAMEWORK_DB_QUERY_FAILED driver=%s source=%s',
                    $driver,
                    $source
                );
            }

            if ($normalizedLevel === 'error' && str_starts_with($message, 'Error connecting to the database: ')) {
                if (preg_match('/^Error connecting to the database:\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*):/', $message, $connMatches) === 1) {
                    return sprintf(
                        'Database connection failed: event=FRAMEWORK_DB_CONNECTION_FAILED exception=%s',
                        $connMatches[1]
                    );
                }

                return 'Database connection failed: event=FRAMEWORK_DB_CONNECTION_FAILED';
            }
        }

        return $message;
    }

}
