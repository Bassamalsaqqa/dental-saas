<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\RecordChanged;

/** Only random handles leave the session. Keep directory paging separate from open detail forms. */
final class PlatformAccountReview
{
    private const TTL = 900;
    private const FORMS = 'platform_account_forms';
    private const DIRECTORY = 'platform_account_directory';

    /** An existing IonAuth login can be disabled. A roster-only person needs Grant login first. */
    public static function hasLogin(array $user): bool
    {
        $identity = $user[config('IonAuth')->identity] ?? null;
        return is_string($identity) && !empty(trim($identity))
            && is_string($user['password'] ?? null) && !empty(trim($user['password']));
    }

    public static function issue(string $action, int $target, int $clinic, array $snapshot, bool $directory = false): string
    {
        return self::issueBatch($action, $clinic, [$target => $snapshot], $directory)[$target] ?? '';
    }

    /** @param array<int, array> $accounts Eligible page snapshots keyed by account ID. */
    public static function issueDirectory(array $accounts): array
    {
        return self::issueBatch('toggle', 0, $accounts, true);
    }

    private static function issueBatch(string $action, int $clinic, array $accounts, bool $directory): array
    {
        if (!$accounts) return [];
        $actor = self::actor();
        $key = $directory ? self::DIRECTORY : self::FORMS;
        $reviews = session($key) ?? [];
        $expires = time() + self::TTL;
        $tokens = [];
        foreach ($accounts as $target => $snapshot) {
            if (!self::hasLogin($snapshot['user'] ?? [])) continue;
            $token = bin2hex(random_bytes(24));
            $reviews[$token] = [
                'scope' => [$actor, $action, $target, $clinic],
                'expires' => $expires,
                'digest' => hash('sha256', serialize($snapshot)),
            ];
            $tokens[$target] = $token;
        }
        // Two full 200-row directory pages or 16 two-action detail tabs.
        if ($tokens) session()->set($key, array_slice($reviews, $directory ? -400 : -32, null, true));
        return $tokens;
    }

    public static function take(mixed $token, string $action, int $target, int $clinic): string
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token)) {
            throw new RecordChanged();
        }
        $scope = [self::actor(), $action, $target, $clinic];
        foreach ([self::FORMS, self::DIRECTORY] as $key) {
            $reviews = session($key) ?? [];
            $review = $reviews[$token] ?? null;
            if (!$review) continue;
            unset($reviews[$token]);
            session()->set($key, $reviews);
            if ($review['scope'] === $scope && $review['expires'] > time()) {
                return $review['digest'];
            }
            break;
        }
        throw new RecordChanged();
    }

    private static function actor(): int
    {
        $actor = (int) session('user_id');
        if ($actor <= 0 || session('global_mode') !== true || session('is_impersonating')) {
            throw new RecordChanged();
        }
        return $actor;
    }
}
