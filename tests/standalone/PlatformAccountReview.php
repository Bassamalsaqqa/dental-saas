<?php

declare(strict_types=1);

// Session-only checks. No framework bootstrap or database connection.
use App\Libraries\RecordChanged;
use App\Services\PlatformAccountReview as Review;

require __DIR__.'/../../app/Libraries/RecordChanged.php';
require __DIR__.'/../../app/Services/PlatformAccountReview.php';

function session(?string $key = null): mixed
{
    static $session;
    $session ??= new class {
        public array $values = ['user_id'=>7, 'global_mode'=>true];
        public function set(string $key, mixed $value): void { $this->values[$key] = $value; }
    };
    return $key === null ? $session : ($session->values[$key] ?? null);
}

function config(string $key): object
{
    if ($key !== 'IonAuth') throw new RuntimeException('Unexpected configuration lookup');
    return (object) ['identity'=>$GLOBALS['identity']];
}

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function stale(mixed $token, string $action = 'password', int $id = 11, int $clinic = 17): void
{
    try {
        Review::take($token, $action, $id, $clinic);
    } catch (RecordChanged) {
        return;
    }
    throw new RuntimeException('Accepted a stale or unrelated review.');
}

$identity = 'email';
$user = ['email'=>'account@example.test', 'username'=>null, 'password'=>'synthetic-stored-credential', 'active'=>'0'];
foreach ([['email'=>null, 'password'=>null], ['email'=>null], ['password'=>null], ['email'=>' '], ['password'=>'']] as $missing) {
    $without = ['user'=>$missing + $user];
    foreach ([['toggle', 0], ['password', 0], ['password', 17]] as [$action, $clinic]) {
        check(Review::issue($action, 11, $clinic, $without) === '', 'No review without an existing login');
    }
}
check(!session('platform_account_forms'), 'Ineligible actions do not consume review space');
check(Review::hasLogin($user), 'Disabled email login does not need a username');
$identity = 'username';
check(!Review::hasLogin($user), 'Missing configured identity');
check(Review::hasLogin(['username'=>'synthetic'] + $user), 'Configured username login');
$identity = 'email';
$snapshot = ['user'=>$user];
$issue = static fn() => Review::issue('password', 11, 17, $snapshot);
$first = $issue();
$second = $issue();
check($first !== $second && preg_match('/^[a-f0-9]{48}$/D', $first) === 1, 'Independent opaque handles');
check(!str_contains(serialize(session()->values), $user['password']), 'Stored credential copied into session');
$expected = hash('sha256', serialize($snapshot));
check(Review::take($first, 'password', 11, 17) === $expected, 'First tab');
stale($first);
check(Review::take($second, 'password', 11, 17) === $expected, 'Second tab');
foreach ([null, '', [], $expected, str_repeat('a', 48)] as $bad) stale($bad);
stale($issue(), 'toggle');
stale($issue(), 'password', 12);
stale($issue(), 'password', 11, 18);
stale($issue(), 'password', 11, 0);
foreach (['user_id'=>8, 'global_mode'=>false, 'is_impersonating'=>true] as $key=>$value) {
    $token = $issue();
    $old = session($key);
    session()->set($key, $value);
    stale($token);
    session()->set($key, $old);
}
$token = $issue();
session()->values['platform_account_forms'][$token]['expires'] = time() - 1;
stale($token);
$old = $issue();
for ($i = 0; $i < 32; ++$i) $last = $issue();
stale($old);
for ($i = 0; $i < 401; ++$i) Review::issue('toggle', 11, 0, $snapshot, true);
check(count(session('platform_account_directory')) === 400, 'Bounded directory');
check(Review::take($last, 'password', 11, 17) === $expected, 'Directory does not evict detail reviews');
echo "Platform account eligibility, review scope, opacity, expiry and replay passed\n";
