<?php

declare(strict_types=1);

use App\Services\ReleaseAccountRevocation;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    exit(1);
}
require_once 'app/Services/ReleaseAccountRevocation.php';

function expect(bool $result): void
{
    if (!$result) {
        throw new RuntimeException('Revocation assertion failed');
    }
}

function rejected(callable $attempt): void
{
    try {
        $attempt();
    } catch (RuntimeException | JsonException $e) {
        return;
    }
    throw new RuntimeException('Unsafe transition accepted');
}

umask(0077);
$directory = sys_get_temp_dir() . '/release-account-' . bin2hex(random_bytes(12));
$policy = new ReleaseAccountRevocation($directory);
$demo = ['user_id' => '17', 'identity' => 'fixture', 'active_clinic_id' => 42, 'role' => 'admin'];
$other = array_replace($demo, ['user_id' => 18]);
$first = hash('sha256', 'synthetic interrupted verification');
$second = hash('sha256', 'synthetic repeat');
$unchanged = $demo;
$policy->enforce($unchanged);
expect($unchanged === $demo);
mkdir($directory, 0700);
try {
    rejected(fn () => $policy->revoke(17, $first, null));
    file_put_contents($directory . '.principal', '17');
    rejected(fn () => $policy->loginClaims(17));
    rejected(fn () => $policy->revoke(18, $first, null));
    $generation = $policy->revoke(17, $first, null);
    expect($generation === $policy->revoke(17, $first, null));
    $prior = $rotated = $demo;
    $rotated['__ci_last_regenerate'] = 428;
    $peer = $other;
    $policy->enforce($prior);
    $policy->enforce($rotated);
    $policy->enforce($peer);
    expect($prior === [] && $rotated === [] && $peer === $other && $policy->loginClaims(18) === []);
    $fresh = $demo + $policy->loginClaims(17);
    $accepted = $fresh;
    $policy->enforce($accepted);
    expect($accepted === $fresh);
    rejected(fn () => $policy->revoke(17, $second, null));
    rejected(fn () => $policy->revoke(18, $second, $generation));
    expect($generation !== $policy->revoke(17, $second, $generation));
    rejected(fn () => $policy->revoke(17, $first, null));
    $policy->enforce($fresh);
    expect($fresh === []);
    file_put_contents($directory . '/generation.json', '{}');
    rejected(fn () => $policy->loginClaims(17));
    $policy->enforce($peer);
    expect($peer === $other && $policy->loginClaims(18) === []);
    rename($directory, $directory . '.offline');
    try {
        rejected(fn () => $policy->loginClaims(17));
        $policy->enforce($peer);
        expect($peer === $other);
    } finally {
        rename($directory . '.offline', $directory);
    }
    echo "PASS scoped revocation, isolation, fresh login, retry, stale decision and damaged policy\n";
} finally {
    foreach ([$directory . '/generation.json', $directory . '.principal'] as $name) {
        if (is_file($name)) {
            unlink($name);
        }
    }
    rmdir($directory);
}
