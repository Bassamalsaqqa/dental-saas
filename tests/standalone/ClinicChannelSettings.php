<?php

declare(strict_types=1);

use App\Services\ClinicChannelSettings as Channel;

if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../../app/Services/ClinicChannelSettings.php';

$count = 0;
function check(bool $ok): void
{
    global $count;
    if (!$ok) throw new RuntimeException('Channel assertion ' . ($count + 1) . ' failed.');
    $count++;
}

function rejected(callable $attempt, string $error): void
{
    try {
        $attempt();
        check(false);
    } catch (DomainException | InvalidArgumentException $e) {
        check($error === $e->getMessage());
    }
}

foreach (['email' => 'smtp_pass', 'sms' => 'api_key'] as $type => $secret) {
    $host = $type === 'sms' ? 'base_url' : 'smtp_host';
    $url = $type === 'sms' ? 'https://gateway.invalid' : 'gateway.invalid';
    $config = [$secret => 'placeholder', 'unknown' => ['legacy' => 1], $host => $url];
    check(Channel::visible($type, $config) === [$host => $url]);
    check(Channel::merge($type, $config, [$secret => '']) === $config);
    check(Channel::merge($type, $config, [$host => $url]) === $config);
    check(Channel::merge($type, $config, [$secret => 'new', $host => 'other.invalid'])[$secret] === 'new');
    $masked = $config;
    $masked[$host] = 'https://gateway.invalid/path?token=private';
    check(Channel::visible($type, $masked) === []);
    $draft = Channel::draft($type, $masked, 'version');
    check($draft === ['fields'=>[$host=>''], 'revision'=>'version', 'reenter'=>true]);
    check(Channel::draft($type, $config, 'version') === [
        'fields'=>[$host=>$url], 'revision'=>'version', 'reenter'=>false
    ]);
    $legacy = $type === 'sms' ? ['provider'=>'previous_gateway'] : ['smtp_crypto'=>''];
    check(Channel::merge($type, $legacy + $config, [$secret=>'rotated']) === array_replace($legacy + $config, [$secret=>'rotated']));
    check(Channel::visible($type, [$host => 'https://gateway.invalid/private']) === []);
    check(!Channel::destinationChanged($type, $config, $config));
    check(Channel::destinationChanged($type, $config, [$host => 'other.invalid']));
    if ($type === 'sms') {
        rejected(fn() => Channel::merge('sms', $masked, ['base_url'=>'','provider'=>'new','api_key'=>'new']), 'address');
    }
    check(Channel::merge($type, $masked, [$host => '']) === $masked);
    foreach (($type === 'sms' ? [$host, 'provider'] : [$host, 'smtp_port', 'smtp_user', 'smtp_crypto']) as $key) {
        rejected(fn() => Channel::merge($type, $config, [$key => 'changed']), 'destination');
    }
    foreach ([[], ['enabled_by_superadmin'=>'1'], [$secret=>['array']], ['clinic_id'=>'2']] as $invalid) {
        rejected(fn() => Channel::merge($type, $config, $invalid), '');
    }
    $row = ['id'=>5, 'config_encrypted'=>'opaque'];
    $revision = Channel::revision(5, $type, $row);
    check(Channel::revision(5, $type, $row) === $revision);
    check(Channel::revision(6, $type, $row) !== $revision);
    check(Channel::revision(5, $type, null) !== $revision);
    check(Channel::revision(5, $type, ['id'=>5,'config_encrypted'=>'different']) !== $revision);
}
rejected(fn() => Channel::merge('whatsapp', [], ['sender_id'=>'x']), '');
echo $count . " channel checks passed.\n";
