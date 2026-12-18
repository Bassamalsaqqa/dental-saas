<?php

namespace App\Libraries;

use CodeIgniter\Log\Handlers\FileHandler;

/**
 * File log handler that summarizes framework and sensitive failure
 * diagnostics before writing to disk while preserving structured app logs.
 */
class SanitizingFileHandler extends FileHandler
{
    public function handle($level, $message): bool
    {
        $sanitized = $this->sanitizeDiagnostic((string) $level, (string) $message);

        return parent::handle($level, $sanitized);
    }

    private function sanitizeDiagnostic(string $level, string $message): string
    {
        $normalizedLevel = strtolower($level);

        if (in_array($normalizedLevel, ['error', 'critical', 'alert', 'emergency'], true)) {
            if (preg_match(
                '/\A(?:\[Caused by\]\s+)?(?P<exClass>(?:mysqli_sql_exception|CodeIgniter\\\\Database\\\\Exceptions\\\\DatabaseException)):\s.*?\r?\nin (?P<exFile>[^\r\n]+) on line (?P<exLine>[1-9][0-9]{0,6})\.(?:\r?\n(?:\s*1\s+(?P<trace>.*))?)?\z/s',
                $message,
                $exMatches
            ) === 1) {
                return sprintf(
                    'Database exception failed: event=FRAMEWORK_DB_EXCEPTION_FAILED exception=%s',
                    $exMatches['exClass']
                );
            }

            if ($normalizedLevel === 'error' && preg_match(
                '/\A(?:.*\r?\n)?in (?P<exFile>(?:SYSTEMPATH[\/\\\\]|[^\r\n]*?[\/\\\\]system[\/\\\\])Database[\/\\\\](?P<driver>MySQLi|Postgre|SQLite3|SQLSRV|OCI8)[\/\\\\](?P<classFile>Connection|PreparedQuery)\.php) on line (?P<exLine>[1-9][0-9]{0,6})\.\r?\n(?:\s*1\s+(?P<trace>.*))?\z/s',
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

            if (str_starts_with($message, 'Error connecting to the database: ')) {
                if (preg_match('/^Error connecting to the database:\s+(mysqli_sql_exception|PDOException|CodeIgniter\\\\Database\\\\Exceptions\\\\DatabaseException):/', $message, $connMatches) === 1) {
                    return sprintf(
                        'Database connection failed: event=FRAMEWORK_DB_CONNECTION_FAILED exception=%s',
                        $connMatches[1]
                    );
                }

                return 'Database connection failed: event=FRAMEWORK_DB_CONNECTION_FAILED';
            }

            // CI4 expands context before dispatch. Never reconstruct metadata
            // from route, message, file or trace (including forged frames).
            $cause = str_starts_with($message, '[Caused by]');
            if ($cause || strpbrk($message, "\r\n\0") !== false
                || preg_match('/\A\s*[\w\\\\]*(?:Exception|Error|Throwable)\s*:/i', $message) === 1) {
                $class = explode(':', $cause ? substr($message, 12) : $message, 2)[0];
                $known = ['RuntimeException', 'LogicException', 'InvalidArgumentException', 'TypeError', 'Error', 'ErrorException'];
                return 'event=FRAMEWORK_EXCEPTION_FAILED cause=' . (int) $cause
                    . ' exception=' . (in_array($class, $known, true) ? $class : 'other');
            }

            // Cover standalone GET, HTTPGET and camel-case or versioned keys. A
            // case-insensitive GET suffix alone also matches target and budget.
            if (preg_match('~://|(?:authorization|cookie|password|passwd|pwd|secret|token|api[_-]?key|session(?:[_-]?id)?|email|phone|patient(?:[_-]?name)?|diagnosis|request|payload|csrf|query|body|headers?|post|(?<![a-z0-9])get|httpget|(?-i:(?<=[a-z0-9])G(?:et|ET))|address|notes?)["\x27]?\s*[:=]|\bBearer\s+|Stack trace:|#\d+\s+~i', $message) !== 0) {
                return 'event=SENSITIVE_DIAGNOSTIC_SUPPRESSED';
            }
        }

        return $message;
    }
}
