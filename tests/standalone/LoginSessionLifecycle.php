<?php

declare(strict_types=1);

namespace App\Models;

// Run as a standalone CLI process from the project root. No framework bootstrap or session.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    exit(1);
}
define('WRITEPATH', sys_get_temp_dir() . '/login-fixture-' . bin2hex(random_bytes(16)) . '/');
require_once 'app/Services/ReleaseAccountRevocation.php';
require_once 'app/Models/IonAuthModel.php';

function get_cookie(string $name): string
{
    if ($name !== 'fixture_remember') {
        throw new \LogicException('Unexpected cookie name');
    }
    return 'fixture.selectorValue';
}

final class LoginSessionSpy
{
    public array $values = [];
    public array $regenerations = [];

    public function set(array $values): void
    {
        $this->values = array_replace($this->values, $values);
    }

    public function regenerate(bool $destroy = false): void
    {
        $this->regenerations[] = $destroy;
    }
}

final class LoginFixtureQuery
{
    public function table(string $name): self { return $this; }
    public function select(string $columns): self { return $this; }
    public function where(string $column, mixed $value): self { return $this; }
    public function limit(int $limit): self { return $this; }
    public function orderBy(string $column, string $direction): self { return $this; }
    public function countAllResults(bool $reset): int { return 1; }
    public function get(): self { return $this; }

    public function getRow(): \stdClass
    {
        return (object) [
            'id'=>17, 'email'=>'operator@example.test', 'active'=>1, 'last_login'=>123,
            'password'=>'fixturePasswordResult', 'remember_code'=>'fixtureRememberResult',
        ];
    }
}

// Exercise the actual login, loginRememberedUser and setSession methods.
// Replace only external dependencies and work unrelated to session lifecycle.
final class LoginLifecycleFixture extends IonAuthModel
{
    public function __construct(LoginSessionSpy $session)
    {
        $this->session = $session;
        $this->db = new LoginFixtureQuery();
        $this->tables = ['users'=>'fixture_users'];
        $this->identityColumn = 'email';
        $this->config = (object) [
            'rememberUsers'=>true, 'rememberCookieName'=>'fixture_remember', 'userExtendonLogin'=>false,
        ];
    }

    public function verifyPassword(string $password, string $hashPasswordDb, string $identity = ''): bool
    {
        return $identity === 'operator@example.test' && in_array([$password, $hashPasswordDb], [
            ['fixtureInput', 'fixturePasswordResult'], ['selectorValue', 'fixtureRememberResult'],
        ], true);
    }

    public function isMaxLoginAttemptsExceeded(string $identity, $ipAddress = null): bool { return false; }
    public function updateLastLogin(int $id): bool { return true; }
    public function clearLoginAttempts(string $identity, int $oldAttemptsAxpirePeriod = 86400, $ipAddress = null): bool { return true; }
    public function clearForgottenPasswordCode(string $identity): bool { return true; }
    public function clearRememberCode(string $identity): bool { return true; }
    public function rehashPasswordIfNeeded(string $hash, string $identity, string $password): void {}
}

$failures = [];
foreach (['login', 'loginRememberedUser'] as $method) {
    $spy = new LoginSessionSpy();
    $model = new LoginLifecycleFixture($spy);
    $success = $method === 'login'
        ? $model->login('operator@example.test', 'fixtureInput')
        : $model->loginRememberedUser();
    if (!$success || ($spy->values['user_id'] ?? null) !== 17
        || ($spy->values['identity'] ?? null) !== 'operator@example.test') {
        $failures[] = "$method did not establish the expected authenticated identity";
    }
    if ($spy->regenerations !== [true]) {
        $failures[] = "$method must call regenerate(true) exactly once";
    }
}
if ($failures) {
    throw new \RuntimeException(implode(PHP_EOL, $failures));
}
echo "PASS login and remembered login each establish identity and retire the original session once.\n";
