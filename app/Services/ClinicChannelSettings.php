<?php

declare(strict_types=1);

namespace App\Services;

/** Only the listed public values may cross from an encrypted channel into a clinic form. */
final class ClinicChannelSettings
{
    private const FIELDS = [
        'email' => ['smtp_host', 'smtp_port', 'smtp_crypto', 'smtp_user'],
        'sms' => ['provider', 'sender_id', 'base_url'],
    ];
    private const CREDENTIAL = ['email' => 'smtp_pass', 'sms' => 'api_key'];

    public static function revision(int $clinic, string $type, ?array $row): string
    {
        return hash('sha256', implode(':', [
            $clinic, $type, $row['id'] ?? 0, $row['enabled_by_superadmin'] ?? 0, $row['validated'] ?? 0,
            $row['config_encrypted'] ?? '',
        ]));
    }

    public static function visible(string $type, array $config): array
    {
        $visible = [];
        foreach (self::FIELDS[$type] ?? [] as $key) {
            if (!isset($config[$key]) || !is_scalar($config[$key])) continue;
            $value = (string) $config[$key];
            // Legacy connection URLs can embed tokens in credentials, queries or fragments.
            if ($key === 'base_url' && $value !== '' && !preg_match('~^https?://[a-z0-9.-]+(?::[0-9]+)?/?$~iD', $value)) continue;
            if ($key === 'smtp_host' && $value !== '' && !preg_match('~^(?:(?:ssl|tls)://)?[a-z0-9.:-]+$~iD', $value)) continue;
            $visible[$key] = $value;
        }
        return $visible;
    }

    /** Only safe fields may survive the native redirect. Never flash a private address or credential. */
    public static function draft(string $type, array $input, string $revision): array
    {
        $visible = self::visible($type, $input);
        $address = $type === 'sms' ? 'base_url' : 'smtp_host';
        $reenter = !empty($input[$address]) && !isset($visible[$address]);
        if ($reenter) $visible[$address] = '';
        return ['fields'=>$visible, 'revision'=>$revision, 'reenter'=>$reenter];
    }

    public static function destinationChanged(string $type, array $stored, array $next): bool
    {
        $destination = $type === 'email'
            ? ['smtp_host'=>'', 'smtp_port'=>'587', 'smtp_crypto'=>'tls', 'smtp_user'=>'']
            : ['provider'=>'', 'base_url'=>''];
        foreach ($destination as $field => $default) {
            if ((string) ($stored[$field] ?? $default) !== (string) ($next[$field] ?? $default)) return true;
        }
        return false;
    }

    /** A stored credential belongs to its original destination. Do not send it to a replacement. */
    public static function merge(string $type, array $stored, array $input): array
    {
        $secret = self::CREDENTIAL[$type] ?? throw new \InvalidArgumentException();
        if (!$input || array_diff(array_keys($input), [...self::FIELDS[$type], $secret])) {
            throw new \InvalidArgumentException();
        }
        foreach ($input as $field => $value) {
            if (!is_string($value) && !($field === 'smtp_port' && is_int($value))) {
                throw new \InvalidArgumentException();
            }
        }
        $fields = array_intersect_key($input, array_flip(self::FIELDS[$type]));
        $host = $type === 'sms' ? 'base_url' : 'smtp_host';
        if (($fields[$host] ?? null) === '' && !isset(self::visible($type, $stored)[$host]) && !empty($stored[$host])) {
            if ($type === 'sms' && isset($fields['provider']) && $fields['provider'] !== ($stored['provider'] ?? '')) {
                throw new \DomainException('address');
            }
            unset($fields[$host]);
        }
        $next = array_replace($stored, array_map('strval', $fields));
        if (($input[$secret] ?? '') !== '') {
            $next[$secret] = $input[$secret];
        } elseif (($stored[$secret] ?? '') !== '' && self::destinationChanged($type, $stored, $next)) {
            throw new \DomainException('destination');
        }
        return $next;
    }
}
