<?php

namespace App\Libraries;

use CodeIgniter\Exceptions\PageNotFoundException;

/** Keep rejected forms in this operator's session. Never mix two tabs' posted fields. */
class FormRetry
{
    public const TTL = 180;
    protected const SCOPE = 'form_retry';

    protected static function prefix(object $session): string
    {
        $clinic = (int) $session->get('active_clinic_id');
        $actor = (int) $session->get('user_id');
        if ($clinic <= 0 || $actor <= 0 || $session->get('global_mode')) {
            throw new PageNotFoundException();
        }
        return static::SCOPE . '_' . StudioContext::marker($session) . '_';
    }

    /** Capture only the visible, non-secret fields named by the caller. */
    public static function fields(object $request, array $names): array
    {
        $draft = [];
        foreach ($names as $name) {
            $value = $request->getPost($name);
            if (is_string($value) || is_int($value)) $draft[$name] = $value;
        }
        return $draft;
    }

    public static function issue(object $session, string $path, array $data, ?int $deadline = null): string
    {
        $prefix = static::prefix($session);
        $keys = array_filter($session->getTempKeys(), static fn($key) => str_starts_with($key, $prefix));
        foreach (array_slice($keys, 0, -15) as $key) {
            $session->removeTempdata($key);
        }
        $token = bin2hex(random_bytes(16));
        $now = time();
        $until = min($deadline ?? PHP_INT_MAX, $now + self::TTL);
        if ($until <= $now) throw new PageNotFoundException();
        $session->setTempdata($prefix . $token, ['path'=>$path, 'until'=>$until] + $data, $until - $now);
        return $token;
    }

    public static function discard(object $session, string $path): void
    {
        $prefix = static::prefix($session);
        foreach ($session->getTempKeys() as $key) {
            if (str_starts_with($key, $prefix) && ($session->getTempdata($key)['path'] ?? null) === $path) {
                $session->removeTempdata($key);
            }
        }
    }

    public static function take(object $session, string $path, mixed $token, bool $languageSwitch = true, ?callable $review = null): ?array
    {
        if ($token === null) {
            return null;
        }
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
            throw new PageNotFoundException();
        }
        $prefix = static::prefix($session);
        $data = $session->getTempdata($prefix . $token);
        if (($data['path'] ?? null) !== $path || ($ttl = $data['until'] - time()) <= 0) {
            throw new PageNotFoundException();
        }
        $session->removeTempdata($prefix . $token);
        if ($review !== null) {
            $data = $review($data);
        }
        if (!$languageSwitch) {
            return $data;
        }

        // The language switch needs a fresh single-use URL, with the original expiry.
        $next = bin2hex(random_bytes(16));
        $session->setTempdata($prefix . $next, $data, $ttl);
        return ['languageRetry'=>$next] + $data;
    }

    /** The shared form controls read old() and session errors. Supply only the current form. */
    public static function render(object $session, ?array $retry, callable $render)
    {
        $values = ['_ci_old_input'=>['post'=>$retry['draft'] ?? []], 'errors'=>$retry['errors'] ?? [], 'validation'=>null];
        if ($retry !== null) {
            $values['error'] = $retry['error'] ?? null;
        }
        $previous = [];
        foreach ($values as $key=>$value) {
            $old = $session->get($key);
            if ($old === $value || ($old === null && !$retry)) {
                continue;
            }
            $previous[$key] = $old;
            $session->set($key, $value);
        }
        try {
            return $render();
        } finally {
            foreach ($previous as $key=>$value) {
                if ($value === null) {
                    $session->remove($key);
                } else {
                    $session->set($key, $value);
                }
            }
        }
    }
}
