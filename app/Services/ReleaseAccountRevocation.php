<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * A release administrator binds one demo principal to a private generation.
 * No session identifier, cookie or session payload enters the control plane.
 */
final class ReleaseAccountRevocation
{
    private const FILE = 'generation.json';
    private const CLAIM = 'release_account_generation';

    public function __construct(private readonly string $directory)
    {
    }

    public static function installed(): self
    {
        return new self(WRITEPATH . 'recovery/release-account');
    }

    /** Only a successful authentication can issue the current generation. */
    public function loginClaims(int $userId): array
    {
        return $this->boundUser() === $userId
            ? [self::CLAIM => $this->policy()['generation']]
            : [];
    }

    /** Discard the entire stale request context, including clinic and role. */
    public function enforce(array &$context): void
    {
        if (!isset($context['user_id'])) {
            return;
        }

        if ((int) $context['user_id'] !== $this->boundUser()) {
            return;
        }

        if (($context[self::CLAIM] ?? null) !== $this->policy()['generation']) {
            $context = [];
        }
    }

    /**
     * Called only by the private deployment operator under a closed gate.
     * Repeating the same decision is idempotent. A stale decision cannot
     * overwrite a later generation or broaden the account scope.
     */
    public function revoke(int $userId, string $decision, ?string $expected): string
    {
        if (PHP_SAPI !== 'cli' || $userId < 1 || !preg_match('/\A[a-f0-9]{64}\z/', $decision)) {
            throw new RuntimeException('Invalid revocation decision');
        }
        if ($this->boundUser() !== $userId) {
            throw new RuntimeException('Principal is not the enrolled release account');
        }
        $this->checkDirectory();
        $lock = fopen($this->directory, 'r');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock revocation directory');
        }
        try {
            $current = $this->policy(initializing: $expected === null);
            if ($current !== null && $current['user'] !== $userId) {
                throw new RuntimeException('Release account mismatch');
            }
            if (($current['decision'] ?? null) === $decision) {
                return $current['generation'];
            }
            if (($current['generation'] ?? null) !== $expected) {
                throw new RuntimeException('Stale revocation');
            }

            $generation = bin2hex(random_bytes(32));
            $next = ['user' => $userId, 'decision' => $decision, 'generation' => $generation];
            $payload = json_encode($next, JSON_THROW_ON_ERROR);
            $tmp = $this->directory . '/.generation-' . bin2hex(random_bytes(12));
            $file = fopen($tmp, 'xb');
            if (!$file) {
                throw new RuntimeException('Cannot stage revocation');
            }
            try {
                if (!chmod($tmp, 0600) || fwrite($file, $payload) !== strlen($payload) || !fsync($file)) {
                    throw new RuntimeException('Cannot persist revocation');
                }
            } finally {
                fclose($file);
            }
            if (!rename($tmp, $this->path()) || !fsync($lock) || $this->policy() !== $next) {
                throw new RuntimeException('Revocation requires reconciliation');
            }
            return $generation;
        } finally {
            fclose($lock);
        }
    }

    private function checkDirectory(): void
    {
        if (realpath($this->directory) !== $this->directory || !is_dir($this->directory)
            || (fileperms($this->directory) & 0077) !== 0) {
            throw new RuntimeException('Private recovery directory required');
        }
    }

    // The deployment principal is pinned separately from mutable generations.
    private function boundUser(): ?int
    {
        $file = $this->directory . '.principal';
        clearstatcache(true, $file);
        if (!file_exists($file) && !is_link($file)) {
            $parent = dirname($file);
            if (is_dir($this->directory) || is_link($this->directory)
                || (is_dir($parent) && !is_executable($parent))) {
                throw new RuntimeException('Release principal missing');
            }
            return null;
        }
        if (is_link($file) || !is_file($file) || (fileperms($file) & 0777) !== 0600
            || stat($file)['nlink'] !== 1 || filesize($file) > 20) {
            throw new RuntimeException('Missing or invalid release principal');
        }
        $value = file_get_contents($file);
        if (!is_string($value) || (int) $value < 1 || (string) (int) $value !== $value) {
            throw new RuntimeException('Invalid release principal');
        }
        return (int) $value;
    }

    private function path(): string
    {
        return $this->directory . '/' . self::FILE;
    }

    private function policy(bool $initializing = false): ?array
    {
        $path = $this->path();
        clearstatcache(true, $path);
        $this->checkDirectory();
        $principal = $this->boundUser();
        if ($initializing && !file_exists($path) && !is_link($path)) {
            return null;
        }
        if (!is_file($path) || is_link($path) || (fileperms($path) & 0777) !== 0600
            || stat($path)['nlink'] !== 1 || filesize($path) > 512) {
            throw new RuntimeException('Invalid release policy storage');
        }
        $policy = json_decode(file_get_contents($path), true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($policy) || array_keys($policy) !== ['user', 'decision', 'generation']
            || $policy['user'] !== $principal
            || !preg_match('/\A[a-f0-9]{64}\z/', $policy['decision'])
            || !preg_match('/\A[a-f0-9]{64}\z/', $policy['generation'])) {
            throw new RuntimeException('Invalid release policy');
        }
        return $policy;
    }
}
