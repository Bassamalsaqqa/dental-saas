<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\RequestInterface;

/** A validator is only evaluated after authorization and a scoped, locked lookup. */
final class ApiEntityTag
{
    public static function of(string $resource, array ...$state): string
    {
        return '"' . RecordRevision::of('api:' . $resource, ...$state) . '"';
    }

    /** Absent and present-but-empty If-Match have different semantics. */
    public static function condition(RequestInterface $request, callable $tag): ?\Closure
    {
        $header = $request->header('If-Match');
        if ($header === null) {
            return null;
        }
        $line = is_array($header)
            ? implode(',', array_map(static fn ($value) => $value->getValueLine(), $header))
            : $header->getValueLine();

        return static fn (array $locked): bool => self::matches($line, $tag($locked));
    }

    /** Strong comparison. A quoted opaque tag can itself contain commas. */
    public static function matches(string $line, string $current): bool
    {
        $line = trim($line, " \t");
        if ($line === '*') {
            return true;
        }
        $found = false;
        $offset = 0;
        while ($offset < strlen($line)) {
            if (!preg_match('/\G[ \t]*((?:W\/)?"[\x21\x23-\x7E\x80-\xFF]*")[ \t]*(?:,|\z)/', $line, $match, 0, $offset)) {
                return false;
            }
            $found = $found || hash_equals($current, $match[1]);
            $offset += strlen($match[0]);
        }
        return $found;
    }
}
