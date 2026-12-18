<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Log\Logger;

/** Intercept CI4 diagnostics before context expansion, including request globals. */
final class SanitizingLogger extends Logger
{
    private const QUERY = "{message}\nin {exFile} on line {exLine}.\n{trace}";
    private const PRIMARY = ": {message}\n{routeInfo}\nin {exFile} on line {exLine}.\n{trace}";
    private const PREVIOUS = ": " . self::QUERY;
    private const CAUSE = '[Caused by] ';

    protected function interpolate($message, array $context = [])
    {
        if ($message instanceof \Throwable || ($context['exception'] ?? null) instanceof \Throwable) {
            $error = $message instanceof \Throwable ? $message : $context['exception'];

            return $this->summary($error::class, false, clean_path($error->getFile()), $error->getLine());
        }

        if (is_string($message)) {
            $cause = str_starts_with($message, self::CAUSE);
            $suffix = $cause ? self::PREVIOUS : self::PRIMARY;
            if (str_ends_with($message, $suffix)) {
                $class = substr($message, $cause ? strlen(self::CAUSE) : 0, -strlen($suffix));

                return $this->summary($class, $cause, $context['exFile'] ?? null, $context['exLine'] ?? null);
            }

            if ($message === self::QUERY) {
                $source = $this->source($context['exFile'] ?? null, $context['exLine'] ?? null);
                if (preg_match('~^SYSTEMPATH/Database/(MySQLi|Postgre|SQLite3|SQLSRV|OCI8)/(Connection|PreparedQuery)\.php:~', $source, $match)) {
                    return "Database query failed: event=FRAMEWORK_DB_QUERY_FAILED driver={$match[1]} source={$source}";
                }

                return 'event=FRAMEWORK_DB_QUERY_FAILED';
            }

            // A lone message can also be ordinary event data. Recognize the truncated
            // class prefix only for conventional diagnostic suffixes, including Failure.
            if (array_key_exists('message', $context)
                && preg_match('/\A[\w\\\\]*(?:Exception|Error|Throwable|Failure): \{message\}\z/', $message)) {
                return 'event=FRAMEWORK_EXCEPTION_FAILED cause=0 exception=other';
            }

            // Truncated templates and malformed context must never expand private fields.
            if ($cause || array_intersect_key($context, array_flip(['exFile', 'exLine', 'routeInfo', 'trace']))
                || preg_match('/\{(?:post_vars|get_vars|session_vars|env:[^}]+)\}/', $message)) {
                return 'event=FRAMEWORK_EXCEPTION_FAILED cause=' . (int) $cause . ' exception=other';
            }
        }

        $result = parent::interpolate($message, $context);
        if ($context !== [] && strpbrk($result, "\r\n\0") !== false) {
            return 'event=SENSITIVE_DIAGNOSTIC_SUPPRESSED';
        }

        return $result;
    }

    private function summary(string $class, bool $cause, mixed $file, mixed $line): string
    {
        $source = $this->source($file, $line);
        if (in_array($class, [\mysqli_sql_exception::class, DatabaseException::class], true)) {
            return "Database exception failed: event=FRAMEWORK_DB_EXCEPTION_FAILED exception={$class} cause="
                . (int) $cause . " source={$source}";
        }

        $known = ['RuntimeException', 'LogicException', 'InvalidArgumentException', 'TypeError', 'Error', 'ErrorException'];
        return 'event=FRAMEWORK_EXCEPTION_FAILED cause=' . (int) $cause
            . ' exception=' . (in_array($class, $known, true) ? $class : 'other') . " source={$source}";
    }

    private function source(mixed $file, mixed $line): string
    {
        if (!is_int($line) || $line < 1 || $line > 9999999 || !is_string($file) || strlen($file) > 192) {
            return 'unknown';
        }

        $file = str_replace('\\', '/', $file);
        if (!preg_match('~\A(APPPATH|SYSTEMPATH)/((?:[A-Za-z0-9_]+/)*[A-Za-z0-9_]+\.php)\z~', $file, $parts)) {
            return 'unknown';
        }

        $path = ($parts[1] === 'APPPATH' ? APPPATH : SYSTEMPATH) . str_replace('/', DIRECTORY_SEPARATOR, $parts[2]);
        return realpath($path) === $path && is_file($path) ? "{$file}:{$line}" : 'unknown';
    }
}
