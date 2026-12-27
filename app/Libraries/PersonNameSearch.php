<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\RawSql;
use CodeIgniter\Model;

/**
 * Shared safe EN/AR full-name search helper for query builders and in-memory matchers.
 *
 * Normalizes whitespace in both the search phrase and stored name parts, validates
 * SQL column identifiers strictly, and escapes LIKE wildcards using the connection's
 * configured escape character.
 */
final class PersonNameSearch
{
    private const COLUMN_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D';

    public static function normalize(string $term): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', $term);
        return trim($collapsed ?? $term);
    }

    public static function literal(BaseBuilder|BaseConnection|Model $target, string $term): string
    {
        $normalized = self::normalize($term);
        if ($normalized === '') {
            return '';
        }

        $escape = self::connection($target)->likeEscapeChar;
        if ($escape === '') {
            return $normalized;
        }

        return strtr($normalized, [
            $escape => $escape . $escape,
            '%'     => $escape . '%',
            '_'     => $escape . '_',
        ]);
    }

    public static function fullNameExpression(
        BaseBuilder|BaseConnection|Model $target,
        string $firstColumn,
        string $lastColumn,
        bool $collapseInternalWhitespace = true
    ): RawSql {
        $first = self::assertColumn($firstColumn);
        $last = self::assertColumn($lastColumn);

        $sqlite = self::connection($target)->DBDriver === 'SQLite3';
        $base = $sqlite ? "COALESCE({$first}, '') || ' ' || COALESCE({$last}, '')" : "CONCAT_WS(' ', {$first}, {$last})";
        return $collapseInternalWhitespace ? self::collapse($base, $sqlite) : new RawSql("TRIM({$base})");
    }

    public static function normalizedColumn(BaseBuilder $query, string $column): RawSql
    {
        return self::collapse(self::assertColumn($column), self::connection($query)->DBDriver === 'SQLite3');
    }

    private static function collapse(string $base, bool $sqlite): RawSql
    {
        if ($sqlite) {
            $sql = "TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$base},"
                . " char(160), ' '), char(9), ' '), char(10), ' '), char(13), ' '),"
                . " '  ', ' '), '  ', ' '), '  ', ' '))";
            return new RawSql($sql);
        }

        // Portable across MySQL 5.7/8.0+ and MariaDB 10.0-12.3+ without regex engine overhead.
        // UNHEX('C2A0') coerces to the column's own utf8mb4 collation (avoids Illegal mix of collations).
        $sql = "TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$base},"
            . " UNHEX('C2A0'), ' '), '\t', ' '), '\n', ' '), '\r', ' '),"
            . " '  ', ' '), '  ', ' '), '  ', ' '))";
        return new RawSql($sql);
    }

    public static function whereFullName(
        BaseBuilder|Model $target,
        string $firstColumn,
        string $lastColumn,
        string $term
    ): BaseBuilder|Model {
        $literal = self::literal($target, $term);
        if ($literal === '') {
            return $target;
        }

        $needsCollapse = str_contains(self::normalize($term), ' ');
        return $target->like(self::fullNameExpression($target, $firstColumn, $lastColumn, $needsCollapse), $literal, 'both', true);
    }

    public static function orWhereFullName(
        BaseBuilder|Model $target,
        string $firstColumn,
        string $lastColumn,
        string $term
    ): BaseBuilder|Model {
        $literal = self::literal($target, $term);
        if ($literal === '') {
            return $target;
        }

        $needsCollapse = str_contains(self::normalize($term), ' ');
        return $target->orLike(self::fullNameExpression($target, $firstColumn, $lastColumn, $needsCollapse), $literal, 'both', true);
    }

    /**
     * Multibyte-safe, whitespace-normalized substring match for in-memory directories.
     *
     * @param list<string|null> $parts
     */
    public static function matches(array $parts, string $term): bool
    {
        $needle = self::normalize($term);
        if ($needle === '') {
            return true;
        }

        $clean = [];
        foreach ($parts as $part) {
            $normalized = self::normalize((string) ($part ?? ''));
            if ($normalized !== '') {
                $clean[] = $normalized;
            }
        }

        if ($clean === []) {
            return false;
        }

        return mb_stripos(implode(' ', $clean), $needle, 0, 'UTF-8') !== false;
    }

    private static function assertColumn(string $column): string
    {
        if (!preg_match(self::COLUMN_PATTERN, $column)) {
            throw new \InvalidArgumentException('Invalid SQL column identifier for person name search.');
        }

        return $column;
    }

    private static function connection(BaseBuilder|BaseConnection|Model $target): BaseConnection
    {
        if ($target instanceof BaseConnection) {
            return $target;
        }

        if ($target instanceof Model) {
            return $target->db;
        }

        /** @var BaseConnection */
        return $target->db();
    }
}
